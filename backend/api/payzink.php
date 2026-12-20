<?php
/**
 * Payzink Checkout & Status API Endpoint
 *
 * Routes (via .htaccess -> backend/api/payzink.php):
 *   POST /api/payzink/create  -> Create a Payzink Hosted Checkout session (returns redirect_url)
 *   GET  /api/payzink/status  -> Independently verify and return order status (?ref=...&order=...)
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../services/PayzinkService.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$pathParts = array_values(array_filter(explode('/', trim($requestPath, '/'))));
$action = strtolower((string)end($pathParts));

// Allow action query param fallback when invoked directly as payzink.php?action=status
if (($action === 'payzink' || $action === 'payzink.php') && !empty($_GET['action'])) {
    $action = strtolower(trim((string)$_GET['action']));
}

try {
    $db = Database::getInstance();
    $security = SecurityManager::getInstance();
    $payzink = new PayzinkService($db, $security);
    if ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $ref = trim((string)($_GET['ref'] ?? ($_GET['reference'] ?? '')));
        $orderRef = trim((string)($_GET['order'] ?? ($_GET['order_id'] ?? '')));

        if ($ref === '' && $orderRef === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Transaction reference or order ID is required.']);
            exit();
        }

        // Strict input validation against unexpected characters
        if ($ref !== '' && !preg_match('/^[a-zA-Z0-9\-_]{8,128}$/', $ref)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid reference format.']);
            exit();
        }
        if ($orderRef !== '' && !preg_match('/^[a-zA-Z0-9\-_]{4,80}$/', $orderRef)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid order reference format.']);
            exit();
        }

        $result = $payzink->reconcileTransactionStatus($ref, $orderRef);
        http_response_code(!empty($result['success']) ? 200 : 404);
        echo json_encode($result);
        exit();
    }

    if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid JSON input.']);
            exit();
        }

        $clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        if (!$security->checkRateLimit("payzink_create_{$clientIp}", 15, 3600)) {
            http_response_code(429);
            echo json_encode(['error' => 'Too many payment attempts. Please try again later.']);
            exit();
        }

        if (!$payzink->isEnabled()) {
            http_response_code(503);
            echo json_encode(['error' => 'Payzink payment gateway is currently disabled.']);
            exit();
        }

        $sourceFlow = $security->sanitizeInput($input['source_flow'] ?? 'private_checkout');
        $email = $security->sanitizeInput($input['email'] ?? '', 'email');
        $fullName = $security->sanitizeInput($input['fullName'] ?? ($input['name'] ?? ''));
        $phone = $security->sanitizeInput($input['phone'] ?? '');
        $currency = PayzinkService::normalizeCurrency($input['currency'] ?? 'USD');
        $amount = (float)($input['amount'] ?? ($input['price'] ?? 0));
        $userId = null;
        $planId = null;
        $billingCycle = null;

        // If this is an authenticated SaaS plan checkout, derive price strictly server-side from plans table
        if ($sourceFlow === 'checkout') {
            $user = authenticateUser();
            if (!$user) {
                http_response_code(401);
                echo json_encode(['error' => 'Unauthorized']);
                exit();
            }
            $userId = (int)$user['id'];
            $email = $user['email'];
            $fullName = $fullName !== '' ? $fullName : ($user['name'] ?? '');
            $planId = (int)($input['plan_id'] ?? 0);
            $billingCycle = ($input['billing_cycle'] ?? 'monthly') === 'annual' ? 'annual' : 'monthly';

            $planStmt = $db->query("SELECT * FROM plans WHERE id = ? AND is_active = 1", [$planId]);
            $plan = $planStmt->fetch();
            if (!$plan) {
                http_response_code(404);
                echo json_encode(['error' => 'Plan not found.']);
                exit();
            }
            $amount = $billingCycle === 'annual' ? (float)$plan['price_annual'] : (float)$plan['price_monthly'];
            $currency = 'USD';
        }

        if (!$security->validateInput($email, 'email')) {
            http_response_code(400);
            echo json_encode(['error' => 'Valid email address is required.']);
            exit();
        }

        if ($amount <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid payment amount.']);
            exit();
        }

        $merchantOrderRef = PayzinkService::generateMerchantOrderRef('PZ');
        if (!empty($input['merchant_order_ref']) && preg_match('/^[a-zA-Z0-9\-_]{6,64}$/', $input['merchant_order_ref'])) {
            $merchantOrderRef = $input['merchant_order_ref'];
        }

        $result = $payzink->createHostedPayment([
            'internal_order_id'  => $merchantOrderRef,
            'merchant_order_ref' => $merchantOrderRef,
            'source_flow'        => $sourceFlow,
            'user_id'            => $userId,
            'plan_id'            => $planId,
            'billing_cycle'      => $billingCycle,
            'amount'             => $amount,
            'currency'           => $currency,
            'customer_email'     => $email,
            'customer_name'      => $fullName,
            'customer_phone'     => $phone,
            'customer_country'   => $input['country'] ?? '',
            'customer_city'      => $input['city'] ?? '',
            'customer_address'   => $input['address'] ?? '',
            'customer_zip'       => $input['postalCode'] ?? ($input['zipCode'] ?? ''),
            'customer_ip'        => filter_var($clientIp, FILTER_VALIDATE_IP) ? $clientIp : '',
            'extra'              => [
                'product' => substr($security->sanitizeInput($input['product'] ?? 'Order'), 0, 120),
            ],
        ]);

        if (!$result['success']) {
            http_response_code(400);
            echo json_encode(['error' => $result['error'] ?? 'Failed to initialize Payzink payment.']);
            exit();
        }

        echo json_encode($result);
        exit();
    }

    http_response_code(404);
    echo json_encode(['error' => 'Endpoint not found.']);
} catch (Exception $e) {
    error_log('Payzink API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
