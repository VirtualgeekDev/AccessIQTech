<?php
/**
 * Payzink Production Webhook Endpoint
 * Route: POST https://accessiqtech.net/api/webhooks/payzink
 *
 * Signature Verification (https://docs.payzink.com/webhooks/security):
 *   HMAC-SHA256(X-Payzink-Timestamp + rawBody, secretKey)
 *   Must match X-Payzink-Signature (timing-safe), with timestamp within 300s.
 */

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/security.php';
require_once __DIR__ . '/../../services/PayzinkService.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit();
}

/**
 * Retrieve HTTP request headers reliably across Apache, Nginx, and PHP-FPM/CGI.
 */
function payzinkGetRequestHeaders() {
    $headers = [];
    if (function_exists('getallheaders')) {
        $all = getallheaders();
        if (is_array($all)) {
            foreach ($all as $k => $v) {
                $headers[$k] = $v;
            }
        }
    }
    foreach ($_SERVER as $key => $value) {
        if (strpos($key, 'HTTP_') === 0) {
            $headerName = str_replace('_', '-', substr($key, 5));
            if (!isset($headers[$headerName])) {
                $headers[$headerName] = $value;
            }
        }
    }
    return $headers;
}

try {
    // 1. Capture raw request body BEFORE any JSON decoding
    $rawPayload = @file_get_contents('php://input');
    if ($rawPayload === false || $rawPayload === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Empty webhook payload']);
        exit();
    }

    $headers = payzinkGetRequestHeaders();

    $db = Database::getInstance();
    $security = SecurityManager::getInstance();
    $payzink = new PayzinkService($db, $security);

    // 2. Verify cryptographic signature + optional digest + timestamp freshness
    $verification = $payzink->verifyWebhookSignature($rawPayload, $headers);
    if (!$verification['valid']) {
        error_log('Payzink webhook rejected: ' . $verification['reason']);
        try {
            $security->logSecurityEvent('payzink_webhook_invalid_signature', [
                'reason' => $verification['reason'],
                'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            ], 'warning');
        } catch (Exception $logEx) {
            // Never fail response due to security log table error
        }
        http_response_code(401);
        echo json_encode(['error' => 'Invalid signature']);
        exit();
    }

    // 3. Parse JSON payload after signature verification
    $payload = json_decode($rawPayload, true);
    if (!is_array($payload) || json_last_error() !== JSON_ERROR_NONE) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload']);
        exit();
    }

    // 4. Process idempotently with amount/currency/order-reference validation
    $result = $payzink->processWebhookEvent($rawPayload, $payload);
    http_response_code((int)($result['http_code'] ?? 200));

    if (!empty($result['ok'])) {
        echo json_encode([
            'status' => $result['status'] ?? 'ok',
            'event_id' => $result['event_id'] ?? null,
        ]);
    } else {
        echo json_encode([
            'error' => $result['error'] ?? 'Webhook processing failed',
        ]);
    }
} catch (Exception $e) {
    error_log('Payzink webhook fatal error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
