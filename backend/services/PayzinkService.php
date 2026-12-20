<?php
/**
 * Payzink Hosted Checkout & Webhook Service
 *
 * Implements the official Payzink Merchant API specifications:
 *   - Auth:     POST /api/v1/auth/access-token (JWT, expiresIn 300s)
 *   - HPP:      POST /api/v1/payment/hosted
 *   - Info:     GET  /api/v1/payment/transaction/{reference}/info
 *   - Webhooks: HMAC-SHA256(timestamp + rawPayload, secretKey)
 *               Headers: X-Payzink-Timestamp, X-Payzink-Signature,
 *                        X-Payzink-Signature-Version, X-Payzink-Signature-Algorithm,
 *                        X-Payzink-Signature-Digest
 *
 * Documentation: https://docs.payzink.com/
 */

require_once __DIR__ . '/../config/payzink.php';

class PayzinkService {
    /** @var array */
    private $config;
    /** @var Database|null */
    private $db;
    /** @var SecurityManager|null */
    private $security;
    /** @var string|null */
    private $cachedToken = null;
    /** @var int */
    private $cachedTokenExpiresAt = 0;

    /** Zero-decimal ISO 4217 currencies (factor = 1) */
    private static $ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'
    ];

    /** Three-decimal ISO 4217 currencies (factor = 1000) */
    private static $THREE_DECIMAL_CURRENCIES = [
        'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'
    ];

    /** Supported webhook events mapped to internal payment status actions */
    private static $EVENT_MAP = [
        'PAYMENT.AUTHORISED'              => ['status' => 'authorised',         'state' => 'AUTHORISED',         'update_status' => true,  'fulfill' => false],
        'PAYMENT.AUTHORISATION.FAILED'    => ['status' => 'failed',             'state' => 'FAILED',             'update_status' => true,  'fulfill' => false],
        'PAYMENT.DECLINED'                => ['status' => 'failed',             'state' => 'FAILED',             'update_status' => true,  'fulfill' => false],
        'PAYMENT.PURCHASED'               => ['status' => 'completed',          'state' => 'PURCHASED',          'update_status' => true,  'fulfill' => true],
        'PAYMENT.PURCHASE.FAILED'         => ['status' => 'failed',             'state' => 'FAILED',             'update_status' => true,  'fulfill' => false],
        'PAYMENT.CAPTURED'                => ['status' => 'completed',          'state' => 'CAPTURED',           'update_status' => true,  'fulfill' => true],
        'PAYMENT.CAPTURE.FAILED'          => ['status' => null,                 'state' => 'AUTHORISED',         'update_status' => false, 'fulfill' => false],
        'PAYMENT.CAPTURE.VOIDED'          => ['status' => 'cancelled',          'state' => 'VOIDED',             'update_status' => true,  'fulfill' => false],
        'PAYMENT.CAPTURE.VOID.FAILED'     => ['status' => null,                 'state' => null,                 'update_status' => false, 'fulfill' => false],
        'PAYMENT.REFUNDED'                => ['status' => 'refunded',           'state' => 'REFUNDED',           'update_status' => true,  'fulfill' => false],
        // Support both official doc variant (underscore) and dot variant
        'PAYMENT.REFUND_FAILED'           => ['status' => null,                 'state' => null,                 'update_status' => false, 'fulfill' => false],
        'PAYMENT.REFUND.FAILED'           => ['status' => null,                 'state' => null,                 'update_status' => false, 'fulfill' => false],
        'PAYMENT.PARTIALLY.REFUNDED'      => ['status' => 'partially_refunded', 'state' => 'PARTIALLY_REFUNDED', 'update_status' => true,  'fulfill' => false],
        'PAYMENT.PARTIALLY.REFUND.FAILED' => ['status' => null,                 'state' => null,                 'update_status' => false, 'fulfill' => false],
        // Reversal events from official Payzink documentation
        'PAYMENT.REVERSED'                => ['status' => 'reversed',           'state' => 'REVERSED',           'update_status' => true,  'fulfill' => false],
        'PAYMENT.REVERSAL.FAILED'         => ['status' => null,                 'state' => null,                 'update_status' => false, 'fulfill' => false],
    ];

    /**
     * Allowed forward transitions to guard against out-of-order webhooks.
     */
    private static $STATUS_PRIORITY = [
        'pending'            => 10,
        'failed'             => 20,
        'cancelled'          => 25,
        'authorised'         => 30,
        'completed'          => 40,
        'partially_refunded' => 50,
        'refunded'           => 60,
        'reversed'           => 60,
    ];

    public function __construct($db = null, $security = null, $configOverride = null) {
        $this->db = $db;
        $this->security = $security;
        $this->config = $configOverride !== null ? $configOverride : PayzinkConfig::load($db, $security);
    }

    public function getConfig() {
        $safe = $this->config;
        unset($safe['secret_key'], $safe['webhook_secret']);
        return $safe;
    }

    public function isEnabled() {
        return !empty($this->config['enabled']);
    }

    public function isConfigured() {
        return !empty($this->config['configured']);
    }

    public function getMode() {
        return $this->config['mode'];
    }

    /**
     * Ensure payzink_transactions table exists (safe fallback if migration wasn't run manually).
     */
    public function ensureSchema() {
        if ($this->db === null) {
            return;
        }
        $this->db->query("
            CREATE TABLE IF NOT EXISTS payzink_transactions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                internal_order_id VARCHAR(64) NOT NULL,
                merchant_order_ref VARCHAR(80) NOT NULL,
                payzink_reference VARCHAR(100) NULL,
                source_flow VARCHAR(32) NOT NULL DEFAULT 'private_checkout',
                user_id INT NULL,
                plan_id INT NULL,
                billing_cycle VARCHAR(20) NULL,
                subscription_id INT NULL,
                action_type VARCHAR(20) NOT NULL DEFAULT 'PURCHASE',
                amount_major DECIMAL(10,2) NOT NULL,
                amount_minor BIGINT UNSIGNED NOT NULL,
                currency CHAR(3) NOT NULL,
                status ENUM('pending','authorised','completed','failed','cancelled','partially_refunded','refunded','reversed') NOT NULL DEFAULT 'pending',
                payzink_state VARCHAR(40) NOT NULL DEFAULT 'STARTED',
                last_event_id VARCHAR(255) NULL,
                last_event_type VARCHAR(100) NULL,
                last_event_at DATETIME NULL,
                checkout_url TEXT NULL,
                checkout_expires_at DATETIME NULL,
                status_code VARCHAR(32) NULL,
                status_message VARCHAR(255) NULL,
                customer_email VARCHAR(255) NULL,
                metadata LONGTEXT NULL,
                fulfilled_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_payzink_merchant_order_ref (merchant_order_ref),
                UNIQUE KEY uniq_payzink_reference (payzink_reference),
                INDEX idx_pz_internal_order_id (internal_order_id),
                INDEX idx_pz_status (status),
                INDEX idx_pz_user_id (user_id),
                INDEX idx_pz_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS webhook_events (
                id INT AUTO_INCREMENT PRIMARY KEY,
                event_id VARCHAR(255) UNIQUE NOT NULL,
                provider ENUM('stripe', 'paypal', 'payzink') NOT NULL,
                event_type VARCHAR(100) NOT NULL,
                payload LONGTEXT NOT NULL,
                processed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_event_id (event_id),
                INDEX idx_provider (provider),
                INDEX idx_event_type (event_type),
                INDEX idx_processed_at (processed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Normalize currency symbol or lowercase code to uppercase ISO 4217 code.
     */
    public static function normalizeCurrency($currency) {
        $raw = strtoupper(trim((string)$currency));
        $symbolMap = [
            '€'   => 'EUR',
            'EURO' => 'EUR',
            '$'   => 'USD',
            'US$' => 'USD',
            '£'   => 'GBP',
            'CA$' => 'CAD',
            'C$'  => 'CAD',
            'AED' => 'AED',
        ];
        if (isset($symbolMap[$raw])) {
            return $symbolMap[$raw];
        }
        if (preg_match('/^[A-Z]{3}$/', $raw)) {
            return $raw;
        }
        return 'USD';
    }

    /**
     * Convert decimal major amount (e.g. 25.99) to ISO 4217 integer minor units (e.g. 2599).
     */
    public static function toMinorUnits($amountMajor, $currencyCode) {
        $currency = self::normalizeCurrency($currencyCode);
        if (in_array($currency, self::$ZERO_DECIMAL_CURRENCIES, true)) {
            $exponent = 0;
        } elseif (in_array($currency, self::$THREE_DECIMAL_CURRENCIES, true)) {
            $exponent = 3;
        } else {
            $exponent = 2;
        }
        $factor = pow(10, $exponent);
        return (int)round(((float)$amountMajor) * $factor);
    }

    /**
     * Generate a unique merchant order reference (idempotency-friendly).
     */
    public static function generateMerchantOrderRef($prefix = 'PZ') {
        $cleanPrefix = preg_replace('/[^A-Z0-9]/', '', strtoupper($prefix));
        if ($cleanPrefix === '') {
            $cleanPrefix = 'PZ';
        }
        return $cleanPrefix . '-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(5)));
    }

    /**
     * Obtain (and cache) a short-lived Payzink JWT access token.
     * Endpoint: POST /api/v1/auth/access-token
     */
    public function getAccessToken($forceRefresh = false) {
        if (!$this->isConfigured()) {
            if (!empty($this->config['key_mode_mismatch'])) {
                throw new Exception('Payzink API key prefix does not match PAYZINK_MODE (' . $this->config['mode'] . ').');
            }
            throw new Exception('Payzink credentials are not configured.');
        }

        $now = time();
        if (!$forceRefresh && $this->cachedToken !== null && $now < ($this->cachedTokenExpiresAt - 30)) {
            return $this->cachedToken;
        }

        $cacheFile = $this->getTokenCachePath();
        if (!$forceRefresh && is_readable($cacheFile)) {
            $rawCache = @file_get_contents($cacheFile);
            $decoded = $rawCache ? json_decode($rawCache, true) : null;
            if (is_array($decoded) && !empty($decoded['accessToken']) && isset($decoded['expiresAt']) && $now < ((int)$decoded['expiresAt'] - 30)) {
                $this->cachedToken = $decoded['accessToken'];
                $this->cachedTokenExpiresAt = (int)$decoded['expiresAt'];
                return $this->cachedToken;
            }
        }

        $url = $this->config['api_base_url'] . '/api/v1/auth/access-token';
        $response = $this->httpRequest('POST', $url, [
            'publishableKey' => $this->config['publishable_key'],
            'secretKey'      => $this->config['secret_key'],
        ], [
            'Content-Type: application/json',
            'Accept: application/json',
        ]);

        if ($response['http_code'] < 200 || $response['http_code'] >= 300) {
            $errMsg = $this->extractApiError($response['body'], 'Authentication failed');
            error_log('Payzink auth failed (HTTP ' . $response['http_code'] . ', mode=' . $this->config['mode'] . '): ' . $errMsg);
            throw new Exception('Payzink authentication failed: ' . $errMsg);
        }

        $data = json_decode($response['body'], true);
        $accessToken = $data['result']['accessToken'] ?? '';
        $expiresIn = (int)($data['result']['expiresIn'] ?? 300);

        if ($accessToken === '') {
            throw new Exception('Payzink authentication response missing accessToken.');
        }

        $expiresAt = $now + max(60, $expiresIn);
        $this->cachedToken = $accessToken;
        $this->cachedTokenExpiresAt = $expiresAt;

        // Persist cache atomically with restricted permissions
        $tmpFile = $cacheFile . '.' . getmypid() . '.tmp';
        $cachePayload = json_encode(['accessToken' => $accessToken, 'expiresAt' => $expiresAt]);
        if (@file_put_contents($tmpFile, $cachePayload, LOCK_EX) !== false) {
            @chmod($tmpFile, 0600);
            @rename($tmpFile, $cacheFile);
        }

        return $accessToken;
    }

    /**
     * Create a Payzink Hosted Payment session.
     * Endpoint: POST /api/v1/payment/hosted
     *
     * @param array $params Required keys: merchant_order_ref, amount, currency, customer_email.
     *                      Optional: internal_order_id, source_flow, action, customer_name,
     *                      customer_phone, customer_country, customer_city, customer_address,
     *                      customer_zip, customer_language, customer_ip, user_id, plan_id,
     *                      billing_cycle, subscription_id, extra, callback_url, notification_url.
     * @return array
     */
    public function createHostedPayment($params) {
        if (!$this->isEnabled()) {
            return ['success' => false, 'error' => 'Payzink payment gateway is currently disabled.'];
        }
        if (!$this->isConfigured()) {
            return ['success' => false, 'error' => 'Payzink payment gateway is not properly configured.'];
        }

        $this->ensureSchema();

        $currency = self::normalizeCurrency($params['currency'] ?? 'USD');
        $amountMajor = round((float)($params['amount'] ?? 0), 2);
        $amountMinor = self::toMinorUnits($amountMajor, $currency);

        if ($amountMinor <= 0) {
            return ['success' => false, 'error' => 'Payment amount must be greater than zero.'];
        }

        $customerEmail = trim((string)($params['customer_email'] ?? ''));
        if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'A valid customer email address is required.'];
        }

        $merchantOrderRef = trim((string)($params['merchant_order_ref'] ?? ''));
        if ($merchantOrderRef === '') {
            $merchantOrderRef = self::generateMerchantOrderRef('PZ');
        }
        $internalOrderId = trim((string)($params['internal_order_id'] ?? $merchantOrderRef));
        $sourceFlow = trim((string)($params['source_flow'] ?? 'private_checkout'));

        // Duplicate payment guard: reuse an existing valid pending session for the same merchant_order_ref
        if ($this->db !== null) {
            $existingStmt = $this->db->query(
                "SELECT * FROM payzink_transactions
                 WHERE merchant_order_ref = ?
                 LIMIT 1",
                [$merchantOrderRef]
            );
            $existing = $existingStmt->fetch();
            if ($existing) {
                if (in_array($existing['status'], ['completed', 'authorised'], true)) {
                    return [
                        'success' => false,
                        'error' => 'This order has already been paid or authorised.',
                        'status' => $existing['status'],
                        'reference' => $existing['payzink_reference'],
                    ];
                }
                if (
                    $existing['status'] === 'pending' &&
                    !empty($existing['checkout_url']) &&
                    !empty($existing['checkout_expires_at']) &&
                    strtotime($existing['checkout_expires_at']) > (time() + 60)
                ) {
                    return [
                        'success' => true,
                        'duplicate_reused' => true,
                        'order_id' => $existing['internal_order_id'],
                        'merchant_order_ref' => $existing['merchant_order_ref'],
                        'reference' => $existing['payzink_reference'],
                        'state' => $existing['payzink_state'],
                        'checkout_url' => $existing['checkout_url'],
                        'redirect_url' => $existing['checkout_url'],
                        'expires_at' => $existing['checkout_expires_at'],
                        'requires_redirect' => true,
                    ];
                }
            }
        }

        $actionRaw = strtoupper(trim((string)($params['action'] ?? $this->config['order_action'])));
        $action = in_array($actionRaw, ['PURCHASE', 'AUTH'], true) ? $actionRaw : 'PURCHASE';

        // Build customer object using only documented optional fields when present
        $customer = ['email' => $customerEmail];
        $fullName = trim((string)($params['customer_name'] ?? ''));
        if ($fullName !== '') {
            $parts = preg_split('/\s+/', $fullName, 2);
            if (!empty($parts[0])) {
                $customer['firstName'] = $parts[0];
            }
            if (!empty($parts[1])) {
                $customer['lastName'] = $parts[1];
            }
        }
        $optionalCustomerMap = [
            'customer_phone'    => 'phoneNumber',
            'customer_country'  => 'country',
            'customer_city'     => 'city',
            'customer_address'  => 'address',
            'customer_zip'      => 'zipCode',
            'customer_language' => 'language',
            'customer_ip'       => 'ip',
        ];
        foreach ($optionalCustomerMap as $inKey => $apiKey) {
            $val = trim((string)($params[$inKey] ?? ''));
            if ($val !== '') {
                if ($apiKey === 'country') {
                    $val = strtoupper(substr($val, 0, 2));
                } elseif ($apiKey === 'language') {
                    $val = strtolower(substr($val, 0, 2));
                }
                $customer[$apiKey] = $val;
            }
        }

        // Build extra metadata so webhooks can always correlate to our internal order
        $extra = is_array($params['extra'] ?? null) ? $params['extra'] : [];
        $extra['orderId'] = $merchantOrderRef;
        $extra['internalOrderId'] = $internalOrderId;
        $extra['sourceFlow'] = $sourceFlow;

        $baseCallback = trim((string)($params['callback_url'] ?? $this->config['callback_url']));
        $sep = (strpos($baseCallback, '?') !== false) ? '&' : '?';
        $callbackUrl = $baseCallback . $sep . 'order=' . rawurlencode($merchantOrderRef);
        $notificationUrl = trim((string)($params['notification_url'] ?? $this->config['notification_url']));

        $payload = [
            'order' => [
                'action' => $action,
                'amount' => [
                    'currencyCode' => $currency,
                    'value' => $amountMinor,
                ],
            ],
            'customer' => $customer,
            'extra' => $extra,
            '_links' => [
                'notificationUrl' => $notificationUrl,
                'callbackUrl' => $callbackUrl,
            ],
        ];

        $url = $this->config['api_base_url'] . '/api/v1/payment/hosted';

        try {
            $response = $this->authenticatedRequest('POST', $url, $payload);
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        if ($response['http_code'] < 200 || $response['http_code'] >= 300) {
            $errMsg = $this->extractApiError($response['body'], 'Failed to create Payzink payment session');
            error_log('Payzink createHostedPayment error (HTTP ' . $response['http_code'] . ', order=' . $merchantOrderRef . '): ' . $errMsg);
            return ['success' => false, 'error' => $errMsg, 'http_code' => $response['http_code']];
        }

        $data = json_decode($response['body'], true);
        $result = $data['result'] ?? [];
        $reference = (string)($result['reference'] ?? '');
        $state = (string)($result['state'] ?? 'STARTED');
        $checkoutUrl = (string)($result['_links']['payment']['href'] ?? '');

        if ($reference === '' || $checkoutUrl === '') {
            error_log('Payzink createHostedPayment missing reference or checkout URL for order ' . $merchantOrderRef);
            return ['success' => false, 'error' => 'Invalid response from Payzink payment gateway.'];
        }

        if (!$this->isAllowedCheckoutUrl($checkoutUrl)) {
            error_log('Payzink blocked unexpected checkout URL host for order ' . $merchantOrderRef);
            return ['success' => false, 'error' => 'Payzink returned an untrusted checkout URL.'];
        }

        // Per Payzink docs: Hosted checkout URL expires 30 minutes after creation
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 1800);

        if ($this->db !== null) {
            $metadataJson = json_encode($this->sanitizeForLog([
                'request_id' => $data['meta']['requestId'] ?? null,
                'source_flow' => $sourceFlow,
                'mode' => $this->config['mode'],
                'extra' => $extra,
            ]));

            $this->db->query(
                "INSERT INTO payzink_transactions (
                    internal_order_id, merchant_order_ref, payzink_reference, source_flow,
                    user_id, plan_id, billing_cycle, subscription_id, action_type,
                    amount_major, amount_minor, currency, status, payzink_state,
                    checkout_url, checkout_expires_at, customer_email, metadata
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    payzink_reference = VALUES(payzink_reference),
                    payzink_state = VALUES(payzink_state),
                    checkout_url = VALUES(checkout_url),
                    checkout_expires_at = VALUES(checkout_expires_at),
                    metadata = VALUES(metadata),
                    updated_at = NOW()",
                [
                    $internalOrderId,
                    $merchantOrderRef,
                    $reference,
                    $sourceFlow,
                    !empty($params['user_id']) ? (int)$params['user_id'] : null,
                    !empty($params['plan_id']) ? (int)$params['plan_id'] : null,
                    !empty($params['billing_cycle']) ? $params['billing_cycle'] : null,
                    !empty($params['subscription_id']) ? (int)$params['subscription_id'] : null,
                    $action,
                    $amountMajor,
                    $amountMinor,
                    $currency,
                    $state,
                    $checkoutUrl,
                    $expiresAt,
                    $customerEmail,
                    $metadataJson,
                ]
            );
        }

        return [
            'success' => true,
            'order_id' => $internalOrderId,
            'merchant_order_ref' => $merchantOrderRef,
            'reference' => $reference,
            'transaction_id' => $reference,
            'state' => $state,
            'checkout_url' => $checkoutUrl,
            'redirect_url' => $checkoutUrl,
            'expires_at' => $expiresAt,
            'requires_redirect' => true,
            'mode' => $this->config['mode'],
        ];
    }

    /**
     * Retrieve transaction details directly from Payzink API.
     * Endpoint: GET /api/v1/payment/transaction/{reference}/info
     */
    public function getTransactionInfo($reference) {
        $ref = trim((string)$reference);
        if (!preg_match('/^[a-zA-Z0-9\-_]{8,128}$/', $ref)) {
            return ['success' => false, 'error' => 'Invalid transaction reference format.'];
        }

        $url = $this->config['api_base_url'] . '/api/v1/payment/transaction/' . rawurlencode($ref) . '/info';
        try {
            $response = $this->authenticatedRequest('GET', $url, null);
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        if ($response['http_code'] < 200 || $response['http_code'] >= 300) {
            $errMsg = $this->extractApiError($response['body'], 'Failed to retrieve transaction info');
            return ['success' => false, 'error' => $errMsg, 'http_code' => $response['http_code']];
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data) || !isset($data['result'])) {
            return ['success' => false, 'error' => 'Malformed response from Payzink transaction info endpoint.'];
        }

        return [
            'success' => true,
            'meta' => $data['meta'] ?? [],
            'result' => $data['result'],
        ];
    }

    /**
     * Verify Payzink webhook cryptographic signature and timestamp freshness.
     * Official spec (https://docs.payzink.com/webhooks/security):
     *   expected = HMAC-SHA256(timestamp + rawPayload, secretKey)
     *   timestamp must be Unix seconds within PAYZINK_WEBHOOK_MAX_AGE (default 300s).
     */
    public function verifyWebhookSignature($rawPayload, $headers, $secretOverride = null) {
        $secret = $secretOverride !== null ? $secretOverride : $this->config['webhook_secret'];
        if (empty($secret)) {
            return ['valid' => false, 'reason' => 'Webhook signing secret is not configured.'];
        }

        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower($k)] = is_array($v) ? (string)reset($v) : (string)$v;
        }

        $timestamp = trim($normalized['x-payzink-timestamp'] ?? '');
        $signature = strtolower(trim($normalized['x-payzink-signature'] ?? ''));
        $version = strtolower(trim($normalized['x-payzink-signature-version'] ?? ''));
        $algorithm = strtolower(trim($normalized['x-payzink-signature-algorithm'] ?? ''));
        $digest = strtolower(trim($normalized['x-payzink-signature-digest'] ?? ''));

        if ($timestamp === '' || $signature === '') {
            return ['valid' => false, 'reason' => 'Missing required X-Payzink-Timestamp or X-Payzink-Signature header.'];
        }

        if (!ctype_digit($timestamp)) {
            return ['valid' => false, 'reason' => 'Invalid X-Payzink-Timestamp header format.'];
        }

        if ($version !== '' && $version !== 'v1') {
            return ['valid' => false, 'reason' => 'Unsupported X-Payzink-Signature-Version: ' . $version];
        }

        if ($algorithm !== '' && $algorithm !== 'sha256') {
            return ['valid' => false, 'reason' => 'Unsupported X-Payzink-Signature-Algorithm: ' . $algorithm];
        }

        // Verify optional payload SHA-256 digest header when present
        if ($digest !== '') {
            $computedDigest = hash('sha256', $rawPayload);
            if (!hash_equals($computedDigest, $digest)) {
                return ['valid' => false, 'reason' => 'X-Payzink-Signature-Digest mismatch.'];
            }
        }

        // Verify HMAC-SHA256(timestamp + rawPayload, secretKey)
        $expected = hash_hmac('sha256', $timestamp . $rawPayload, $secret);
        if (!hash_equals($expected, $signature)) {
            return ['valid' => false, 'reason' => 'Invalid HMAC-SHA256 signature.'];
        }

        // Replay attack protection (default 5 minutes)
        $maxAge = (int)($this->config['webhook_max_age'] ?? 300);
        if (abs(time() - (int)$timestamp) > $maxAge) {
            return ['valid' => false, 'reason' => 'Webhook timestamp outside allowed window.'];
        }

        return ['valid' => true, 'reason' => 'ok', 'timestamp' => (int)$timestamp];
    }

    /**
     * Map Payzink event name to internal status action.
     */
    public static function getEventMapping($eventType) {
        $key = strtoupper(trim((string)$eventType));
        return self::$EVENT_MAP[$key] ?? null;
    }

    /**
     * Map Payzink transaction state (from GET /transaction/{ref}/info) to internal payment status.
     */
    public static function mapPayzinkStateToStatus($state) {
        switch (strtoupper(trim((string)$state))) {
            case 'PURCHASED':
            case 'CAPTURED':
                return 'completed';
            case 'AUTHORISED':
                return 'authorised';
            case 'PARTIALLY_CAPTURED':
                return 'completed';
            case 'PARTIALLY_REFUNDED':
                return 'partially_refunded';
            case 'REFUNDED':
                return 'refunded';
            case 'REVERSED':
                return 'reversed';
            case 'VOIDED':
            case 'CANCELED':
            case 'CANCELLED':
                return 'cancelled';
            case 'FAILED':
            case 'DECLINED':
                return 'failed';
            case 'STARTED':
            case 'AWAIT_KYC':
            default:
                return 'pending';
        }
    }

    /**
     * Process a verified Payzink webhook payload idempotently with amount/currency validation.
     *
     * @param string $rawPayload
     * @param array $payload Decoded JSON payload
     * @return array Result summary for HTTP response
     */
    public function processWebhookEvent($rawPayload, $payload) {
        if ($this->db === null) {
            throw new Exception('Database instance is required to process webhooks.');
        }

        $this->ensureSchema();

        $eventType = strtoupper(trim((string)($payload['event'] ?? '')));
        $data = $payload['data'] ?? [];
        $meta = $payload['meta'] ?? [];

        if ($eventType === '' || !is_array($data)) {
            return ['ok' => false, 'http_code' => 400, 'error' => 'Invalid webhook event payload.'];
        }

        $reference = trim((string)($data['reference'] ?? ''));
        $extraOrderId = trim((string)($data['extra']['orderId'] ?? ($data['extra']['internalOrderId'] ?? '')));
        $eventId = trim((string)($meta['eventId'] ?? ''));
        $triggeredAtRaw = trim((string)($meta['triggeredAt'] ?? ''));
        $triggeredAt = $triggeredAtRaw !== '' ? gmdate('Y-m-d H:i:s', strtotime($triggeredAtRaw) ?: time()) : gmdate('Y-m-d H:i:s');

        if ($eventId === '') {
            // Deterministic fallback ID for deduplication if meta.eventId is omitted
            $eventId = 'pz_hash_' . hash('sha256', $eventType . '|' . $reference . '|' . $rawPayload);
        }

        // Check idempotency BEFORE mutating any order
        $dupStmt = $this->db->query(
            "SELECT id FROM webhook_events WHERE event_id = ? AND provider = 'payzink' LIMIT 1",
            [$eventId]
        );
        if ($dupStmt->fetch()) {
            return ['ok' => true, 'http_code' => 200, 'status' => 'already_processed', 'event_id' => $eventId];
        }

        $mapping = self::getEventMapping($eventType);

        // Log event in webhook_events atomically
        $safeStoredPayload = json_encode($this->sanitizeForLog($payload));
        if ($safeStoredPayload === false) {
            $safeStoredPayload = '{}';
        }

        $this->db->beginTransaction();
        try {
            $this->db->query(
                "INSERT INTO webhook_events (event_id, provider, event_type, payload, processed_at)
                 VALUES (?, 'payzink', ?, ?, NOW())",
                [$eventId, $eventType, $safeStoredPayload]
            );

            // Unknown event: safely record and acknowledge without altering orders
            if ($mapping === null) {
                $this->db->commit();
                error_log("Payzink webhook: unknown event safely logged: {$eventType} (eventId={$eventId})");
                return ['ok' => true, 'http_code' => 200, 'status' => 'ignored_unknown_event', 'event' => $eventType];
            }

            // Locate local Payzink transaction row with row lock
            $tx = null;
            if ($reference !== '') {
                $txStmt = $this->db->query(
                    "SELECT * FROM payzink_transactions WHERE payzink_reference = ? LIMIT 1 FOR UPDATE",
                    [$reference]
                );
                $tx = $txStmt->fetch();
            }
            if (!$tx && $extraOrderId !== '') {
                $txStmt = $this->db->query(
                    "SELECT * FROM payzink_transactions WHERE merchant_order_ref = ? OR internal_order_id = ? LIMIT 1 FOR UPDATE",
                    [$extraOrderId, $extraOrderId]
                );
                $tx = $txStmt->fetch();
            }

            if (!$tx) {
                $this->db->commit();
                error_log("Payzink webhook: no matching local transaction for event={$eventType}, ref={$reference}, order={$extraOrderId}");
                return ['ok' => true, 'http_code' => 200, 'status' => 'unmatched_transaction', 'event_id' => $eventId];
            }

            // Verify merchant order reference match if both are present
            if ($extraOrderId !== '' && $extraOrderId !== $tx['merchant_order_ref'] && $extraOrderId !== $tx['internal_order_id']) {
                $this->db->commit();
                error_log("Payzink webhook: order reference mismatch for tx_id={$tx['id']}");
                return ['ok' => false, 'http_code' => 400, 'error' => 'Merchant order reference mismatch.'];
            }

            // Verify amount (minor units) and currency when provided in webhook payload
            $webhookAmount = $data['order']['amount'] ?? null;
            $webhookCurrency = strtoupper(trim((string)($data['order']['currency'] ?? '')));
            if (is_array($webhookAmount)) {
                $webhookAmountVal = isset($webhookAmount['value']) ? (int)$webhookAmount['value'] : null;
                if ($webhookCurrency === '' && !empty($webhookAmount['currencyCode'])) {
                    $webhookCurrency = strtoupper(trim((string)$webhookAmount['currencyCode']));
                }
            } else {
                $webhookAmountVal = ($webhookAmount !== null && is_numeric($webhookAmount)) ? (int)$webhookAmount : null;
            }

            // Allow partial refund amounts <= original amount; require exact match for purchase/auth/capture/full refund
            $isPartialRefund = ($eventType === 'PAYMENT.PARTIALLY.REFUNDED' || $eventType === 'PAYMENT.PARTIALLY.REFUND.FAILED');
            if ($webhookCurrency !== '' && $webhookCurrency !== strtoupper($tx['currency'])) {
                $this->db->commit();
                error_log("Payzink webhook: currency mismatch for tx_id={$tx['id']} (expected={$tx['currency']}, got={$webhookCurrency})");
                return ['ok' => false, 'http_code' => 400, 'error' => 'Currency mismatch.'];
            }
            if ($webhookAmountVal !== null) {
                $expectedMinor = (int)$tx['amount_minor'];
                if ($isPartialRefund) {
                    if ($webhookAmountVal <= 0 || $webhookAmountVal > $expectedMinor) {
                        $this->db->commit();
                        error_log("Payzink webhook: invalid partial refund amount for tx_id={$tx['id']}");
                        return ['ok' => false, 'http_code' => 400, 'error' => 'Invalid partial refund amount.'];
                    }
                } elseif ($webhookAmountVal !== $expectedMinor) {
                    $this->db->commit();
                    error_log("Payzink webhook: amount mismatch for tx_id={$tx['id']} (expected={$expectedMinor}, got={$webhookAmountVal})");
                    return ['ok' => false, 'http_code' => 400, 'error' => 'Amount mismatch.'];
                }
            }

            $currentStatus = $tx['status'];
            $newStatus = $currentStatus;
            $newState = $tx['payzink_state'];

            // Guard against out-of-order status downgrades
            $eventIsOlder = (!empty($tx['last_event_at']) && strtotime($triggeredAt) < strtotime($tx['last_event_at']));
            if (!empty($mapping['update_status']) && $mapping['status'] !== null) {
                $candidateStatus = $mapping['status'];
                $canApply = $this->canTransitionStatus($currentStatus, $candidateStatus, $eventIsOlder);
                if ($canApply) {
                    $newStatus = $candidateStatus;
                    if (!empty($data['state'])) {
                        $newState = strtoupper(trim((string)$data['state']));
                    } elseif (!empty($mapping['state'])) {
                        $newState = $mapping['state'];
                    }
                } else {
                    error_log("Payzink webhook: skipped out-of-order transition {$currentStatus} -> {$candidateStatus} (event={$eventType}, tx_id={$tx['id']})");
                }
            }

            $statusCode = isset($data['statusCode']) ? substr((string)$data['statusCode'], 0, 32) : $tx['status_code'];
            $statusMessage = isset($data['statusMessage']) ? substr((string)$data['statusMessage'], 0, 255) : $tx['status_message'];
            $effectiveRef = $reference !== '' ? $reference : $tx['payzink_reference'];

            $shouldFulfill = (!empty($mapping['fulfill']) && $newStatus === 'completed' && empty($tx['fulfilled_at']));

            $this->db->query(
                "UPDATE payzink_transactions SET
                    payzink_reference = ?,
                    status = ?,
                    payzink_state = ?,
                    last_event_id = ?,
                    last_event_type = ?,
                    last_event_at = ?,
                    status_code = ?,
                    status_message = ?,
                    fulfilled_at = IF(?, COALESCE(fulfilled_at, NOW()), fulfilled_at),
                    updated_at = NOW()
                 WHERE id = ?",
                [
                    $effectiveRef,
                    $newStatus,
                    $newState,
                    $eventId,
                    $eventType,
                    $triggeredAt,
                    $statusCode,
                    $statusMessage,
                    $shouldFulfill ? 1 : 0,
                    $tx['id'],
                ]
            );

            // Sync legacy payments table if a record exists for this order
            $this->syncPaymentsTable($tx['internal_order_id'], $newStatus, $effectiveRef, $eventType, $data);

            // Activate linked SaaS subscription only once on verified PAYMENT.PURCHASED / PAYMENT.CAPTURED
            if ($shouldFulfill) {
                $this->fulfillOrderInTransaction($tx);
            }

            $this->db->commit();

            // Send notification emails outside DB transaction so SMTP latency never blocks commit
            if ($shouldFulfill) {
                $this->sendPostFulfillmentEmail($tx, true);
            } elseif ($newStatus === 'failed' && $currentStatus !== 'failed') {
                $this->sendPostFulfillmentEmail($tx, false);
            }

            if ($this->security !== null) {
                $this->security->logSecurityEvent('payzink_webhook_processed', [
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'reference' => $effectiveRef,
                    'merchant_order_ref' => $tx['merchant_order_ref'],
                    'status' => $newStatus,
                    'fulfilled' => $shouldFulfill,
                ]);
            }

            return [
                'ok' => true,
                'http_code' => 200,
                'status' => 'processed',
                'event_id' => $eventId,
                'order_status' => $newStatus,
            ];
        } catch (Exception $e) {
            if ($this->db->getConnection()->inTransaction()) {
                $this->db->rollback();
            }
            // Handle race-condition duplicate key gracefully
            if (stripos($e->getMessage(), 'Duplicate') !== false || stripos($e->getMessage(), '1062') !== false) {
                return ['ok' => true, 'http_code' => 200, 'status' => 'already_processed', 'event_id' => $eventId];
            }
            error_log('Payzink webhook processing error: ' . $e->getMessage());
            return ['ok' => false, 'http_code' => 500, 'error' => 'Failed to process webhook event.'];
        }
    }

    /**
     * Reconcile a transaction's status by calling Payzink's server-to-server Info API.
     * Used on callback return pages so returning from Payzink NEVER blindly marks an order paid.
     */
    public function reconcileTransactionStatus($reference = '', $merchantOrderRef = '') {
        if ($this->db === null) {
            return ['success' => false, 'error' => 'Database unavailable.'];
        }

        $this->ensureSchema();

        $tx = null;
        if ($reference !== '') {
            $stmt = $this->db->query(
                "SELECT * FROM payzink_transactions WHERE payzink_reference = ? LIMIT 1",
                [$reference]
            );
            $tx = $stmt->fetch();
        }
        if (!$tx && $merchantOrderRef !== '') {
            $stmt = $this->db->query(
                "SELECT * FROM payzink_transactions WHERE merchant_order_ref = ? OR internal_order_id = ? LIMIT 1",
                [$merchantOrderRef, $merchantOrderRef]
            );
            $tx = $stmt->fetch();
        }

        if (!$tx) {
            return ['success' => false, 'error' => 'Order not found.', 'status' => 'not_found'];
        }

        // If still pending/authorised and we have a Payzink reference, independently verify via Payzink API
        $effectiveRef = $tx['payzink_reference'] ?: $reference;
        if (
            $effectiveRef !== '' &&
            in_array($tx['status'], ['pending', 'authorised'], true) &&
            $this->isConfigured()
        ) {
            $info = $this->getTransactionInfo($effectiveRef);
            if ($info['success']) {
                $result = $info['result'];
                $remoteState = strtoupper(trim((string)($result['state'] ?? 'STARTED')));
                $remoteStatus = self::mapPayzinkStateToStatus($remoteState);
                $remoteAmountMinor = isset($result['order']['amount']['value']) ? (int)$result['order']['amount']['value'] : null;
                $remoteCurrency = strtoupper(trim((string)($result['order']['amount']['currencyCode'] ?? '')));

                // Verify amount & currency match before trusting status update
                $amountMatches = ($remoteAmountMinor === null || $remoteAmountMinor === (int)$tx['amount_minor']);
                $currencyMatches = ($remoteCurrency === '' || $remoteCurrency === strtoupper($tx['currency']));

                if ($amountMatches && $currencyMatches && $this->canTransitionStatus($tx['status'], $remoteStatus, false)) {
                    $shouldFulfill = ($remoteStatus === 'completed' && empty($tx['fulfilled_at']));

                    $this->db->beginTransaction();
                    try {
                        $lockStmt = $this->db->query(
                            "SELECT status, fulfilled_at FROM payzink_transactions WHERE id = ? FOR UPDATE",
                            [$tx['id']]
                        );
                        $locked = $lockStmt->fetch();
                        if ($locked && $this->canTransitionStatus($locked['status'], $remoteStatus, false)) {
                            $shouldFulfill = ($remoteStatus === 'completed' && empty($locked['fulfilled_at']));
                            $this->db->query(
                                "UPDATE payzink_transactions SET
                                    status = ?,
                                    payzink_state = ?,
                                    status_code = ?,
                                    status_message = ?,
                                    fulfilled_at = IF(?, COALESCE(fulfilled_at, NOW()), fulfilled_at),
                                    updated_at = NOW()
                                 WHERE id = ?",
                                [
                                    $remoteStatus,
                                    $remoteState,
                                    isset($result['statusCode']) ? substr((string)$result['statusCode'], 0, 32) : $tx['status_code'],
                                    isset($result['statusMessage']) ? substr((string)$result['statusMessage'], 0, 255) : $tx['status_message'],
                                    $shouldFulfill ? 1 : 0,
                                    $tx['id'],
                                ]
                            );
                            $this->syncPaymentsTable($tx['internal_order_id'], $remoteStatus, $effectiveRef, 'API_RECONCILE', $result);
                            if ($shouldFulfill) {
                                $this->fulfillOrderInTransaction($tx);
                            }
                            $tx['status'] = $remoteStatus;
                            $tx['payzink_state'] = $remoteState;
                        }
                        $this->db->commit();
                    } catch (Exception $e) {
                        if ($this->db->getConnection()->inTransaction()) {
                            $this->db->rollback();
                        }
                        error_log('Payzink reconcile error: ' . $e->getMessage());
                    }

                    if ($shouldFulfill) {
                        $this->sendPostFulfillmentEmail($tx, true);
                    }
                }
            }
        }

        // Return public-safe status summary (no secrets or full card details)
        return [
            'success' => true,
            'order_id' => $tx['internal_order_id'],
            'merchant_order_ref' => $tx['merchant_order_ref'],
            'reference' => $tx['payzink_reference'],
            'status' => $tx['status'],
            'state' => $tx['payzink_state'],
            'amount' => (float)$tx['amount_major'],
            'currency' => $tx['currency'],
            'source_flow' => $tx['source_flow'],
            'status_message' => $tx['status_message'],
            'updated_at' => $tx['updated_at'],
        ];
    }

    /**
     * Check whether transitioning from $current to $candidate is safe.
     */
    public function canTransitionStatus($current, $candidate, $eventIsOlder = false) {
        if ($current === $candidate) {
            return true;
        }
        $curPrio = self::$STATUS_PRIORITY[$current] ?? 0;
        $newPrio = self::$STATUS_PRIORITY[$candidate] ?? 0;

        // Never overwrite completed / refunded / reversed with pending or failed
        if ($curPrio >= 40 && $newPrio < 40) {
            return false;
        }
        // Do not apply strictly older events that move backwards
        if ($eventIsOlder && $newPrio < $curPrio) {
            return false;
        }
        return true;
    }

    private function syncPaymentsTable($internalOrderId, $status, $reference, $eventType, $eventData) {
        try {
            $safeResp = json_encode($this->sanitizeForLog([
                'provider' => 'payzink',
                'event' => $eventType,
                'reference' => $reference,
                'state' => $eventData['state'] ?? null,
                'statusCode' => $eventData['statusCode'] ?? null,
                'statusMessage' => $eventData['statusMessage'] ?? null,
            ]));
            $this->db->query(
                "UPDATE payments SET
                    payment_status = ?,
                    transaction_id = COALESCE(?, transaction_id),
                    gateway_response = ?,
                    updated_at = NOW()
                 WHERE order_id = ?",
                [$status, $reference, $safeResp, $internalOrderId]
            );
        } catch (Exception $e) {
            // Do not break webhook commit if payments table has not yet been altered
            error_log('Payzink syncPaymentsTable warning: ' . $e->getMessage());
        }
    }

    private function fulfillOrderInTransaction($tx) {
        // Activate SaaS subscription if this transaction originated from authenticated /checkout
        if (($tx['source_flow'] ?? '') === 'checkout' && !empty($tx['user_id']) && !empty($tx['plan_id'])) {
            $billingCycle = ($tx['billing_cycle'] === 'annual') ? 'annual' : 'monthly';
            $currentPeriodEnd = ($billingCycle === 'annual')
                ? date('Y-m-d H:i:s', strtotime('+1 year'))
                : date('Y-m-d H:i:s', strtotime('+1 month'));

            if (!empty($tx['subscription_id'])) {
                $this->db->query(
                    "UPDATE subscriptions SET
                        status = 'active',
                        current_period_start = NOW(),
                        current_period_end = ?,
                        updated_at = NOW()
                     WHERE id = ?",
                    [$currentPeriodEnd, (int)$tx['subscription_id']]
                );
            } else {
                // Only create subscription if user does not already have an active one
                $existsStmt = $this->db->query(
                    "SELECT id FROM subscriptions WHERE user_id = ? AND status = 'active' LIMIT 1",
                    [(int)$tx['user_id']]
                );
                if (!$existsStmt->fetch()) {
                    $this->db->query(
                        "INSERT INTO subscriptions (
                            user_id, plan_id, status, billing_cycle,
                            current_period_start, current_period_end
                        ) VALUES (?, ?, 'active', ?, NOW(), ?)",
                        [(int)$tx['user_id'], (int)$tx['plan_id'], $billingCycle, $currentPeriodEnd]
                    );
                    $subId = $this->db->lastInsertId();
                    $this->db->query(
                        "UPDATE payzink_transactions SET subscription_id = ? WHERE id = ?",
                        [$subId, $tx['id']]
                    );
                }
            }
        }
    }

    private function sendPostFulfillmentEmail($tx, $succeeded) {
        if (empty($tx['customer_email'])) {
            return;
        }
        try {
            $emailConfigPath = __DIR__ . '/../config/email.php';
            if (!file_exists($emailConfigPath)) {
                return;
            }
            require_once $emailConfigPath;
            if (!class_exists('EmailService')) {
                return;
            }
            $emailService = new EmailService();
            $userPayload = ['id' => $tx['user_id'] ?? 0, 'name' => 'Customer', 'email' => $tx['customer_email']];
            $invoicePayload = (object)[
                'amount_paid' => (int)$tx['amount_minor'],
                'amount_due' => (int)$tx['amount_minor'],
                'currency' => strtolower($tx['currency']),
                'id' => $tx['payzink_reference'] ?: $tx['merchant_order_ref'],
            ];
            if ($succeeded && method_exists($emailService, 'sendPaymentConfirmationEmail')) {
                $emailService->sendPaymentConfirmationEmail($userPayload, $invoicePayload);
            } elseif (!$succeeded && method_exists($emailService, 'sendPaymentFailedEmail')) {
                $emailService->sendPaymentFailedEmail($userPayload, $invoicePayload);
            }
        } catch (Exception $e) {
            error_log('Payzink email notification error: ' . $e->getMessage());
        }
    }

    private function authenticatedRequest($method, $url, $body = null, $retried = false) {
        $token = $this->getAccessToken($retried);
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $response = $this->httpRequest($method, $url, $body, $headers);

        // Handle short-lived token expiry automatically with one retry
        if ($response['http_code'] === 401 && !$retried) {
            $this->cachedToken = null;
            $this->cachedTokenExpiresAt = 0;
            $cacheFile = $this->getTokenCachePath();
            if (file_exists($cacheFile)) {
                @unlink($cacheFile);
            }
            return $this->authenticatedRequest($method, $url, $body, true);
        }

        return $response;
    }

    private function httpRequest($method, $url, $body = null, $headers = []) {
        $ch = curl_init();
        $opts = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => (int)($this->config['http_timeout'] ?? 25),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = is_string($body) ? $body : json_encode($body);
        }
        curl_setopt_array($ch, $opts);

        $responseBody = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($responseBody === false) {
            throw new Exception('Network error communicating with Payzink: ' . $curlError);
        }

        return [
            'http_code' => $httpCode,
            'body' => $responseBody,
        ];
    }

    private function getTokenCachePath() {
        $dir = rtrim($this->config['token_cache_dir'] ?: sys_get_temp_dir(), '/');
        $key = hash('sha256', $this->config['api_base_url'] . '|' . $this->config['publishable_key']);
        return $dir . '/payzink_tok_' . $key . '.json';
    }

    private function isAllowedCheckoutUrl($url) {
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        $expectedHost = strtolower((string)parse_url($this->config['payment_base_url'], PHP_URL_HOST));
        $allowedHosts = array_filter([
            $expectedHost,
            $this->config['mode'] === 'sandbox' ? 'payment-dev.payzink.com' : 'payment.payzink.com',
        ]);
        return in_array($host, $allowedHosts, true);
    }

    private function extractApiError($body, $fallback) {
        $decoded = json_decode((string)$body, true);
        if (is_array($decoded)) {
            if (!empty($decoded['error']['message'])) {
                $code = !empty($decoded['error']['code']) ? '[' . $decoded['error']['code'] . '] ' : '';
                return $code . $decoded['error']['message'];
            }
            if (!empty($decoded['message'])) {
                return (string)$decoded['message'];
            }
        }
        return $fallback;
    }

    /**
     * Strip secrets, tokens, card numbers, and sensitive headers before logging/storing.
     */
    public function sanitizeForLog($data) {
        $sensitiveKeys = ['secretkey', 'secret_key', 'webhooksecret', 'accesstoken', 'password', 'cvv', 'pan', 'cardnumber'];
        if (is_array($data)) {
            $clean = [];
            foreach ($data as $k => $v) {
                $lk = strtolower((string)$k);
                if (in_array($lk, $sensitiveKeys, true)) {
                    $clean[$k] = '[REDACTED]';
                } elseif (is_array($v)) {
                    $clean[$k] = $this->sanitizeForLog($v);
                } else {
                    $clean[$k] = $v;
                }
            }
            return $clean;
        }
        return $data;
    }
}
