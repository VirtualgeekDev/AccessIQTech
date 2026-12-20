<?php
/**
 * Payzink Payment Gateway Configuration
 *
 * Official docs: https://docs.payzink.com/
 * - Sandbox API:    https://merchant-dev.payzink.com
 * - Production API: https://merchant.payzink.com
 * - Sandbox HPP:    https://payment-dev.payzink.com
 * - Production HPP: https://payment.payzink.com
 *
 * Credentials are loaded strictly from environment variables / .env.
 * Never hardcode API keys or webhook secrets in this file.
 */

if (!function_exists('payzinkLoadEnvFile')) {
    function payzinkLoadEnvFile($envPath) {
        if (!is_readable($envPath)) {
            return;
        }
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || strpos($trimmed, '#') === 0 || strpos($trimmed, '=') === false) {
                continue;
            }
            list($key, $value) = explode('=', $trimmed, 2);
            $key = trim($key);
            $value = trim($value);
            if (
                (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') ||
                (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'")
            ) {
                $value = substr($value, 1, -1);
            }
            if ($key !== '') {
                $_ENV[$key] = $value;
            }
        }
    }
}

if (!function_exists('payzinkEnv')) {
    function payzinkEnv($key, $default = '') {
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return $_ENV[$key];
        }
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];
        }
        return $default;
    }
}

// Load project root .env if present
payzinkLoadEnvFile(__DIR__ . '/../../.env');

class PayzinkConfig {
    const SANDBOX_API_BASE = 'https://merchant-dev.payzink.com';
    const PRODUCTION_API_BASE = 'https://merchant.payzink.com';
    const SANDBOX_PAYMENT_BASE = 'https://payment-dev.payzink.com';
    const PRODUCTION_PAYMENT_BASE = 'https://payment.payzink.com';

    /**
     * Load resolved Payzink configuration.
     * Env variables take precedence; database settings table is used only for
     * non-secret runtime toggles (payzink_enabled / payzink_mode) when env is absent.
     *
     * @param Database|null $db
     * @param SecurityManager|null $security
     * @return array
     */
    public static function load($db = null, $security = null) {
        $dbSettings = [];
        if ($db !== null) {
            try {
                $stmt = $db->query(
                    "SELECT setting_key, setting_value, is_encrypted
                     FROM settings
                     WHERE setting_key IN (
                         'payzink_enabled',
                         'payzink_mode',
                         'payzink_publishable_key',
                         'payzink_secret_key',
                         'payzink_webhook_secret'
                     )"
                );
                while ($row = $stmt->fetch()) {
                    $val = $row['setting_value'];
                    if (!empty($row['is_encrypted']) && !empty($val) && $security !== null) {
                        $val = $security->decrypt($val);
                    }
                    $dbSettings[$row['setting_key']] = $val;
                }
            } catch (Exception $e) {
                // Settings rows may not exist before migration; continue with env config.
                error_log('PayzinkConfig: unable to read settings table: ' . $e->getMessage());
            }
        }

        // Determine whether credentials were explicitly saved via Admin Panel DB settings
        $dbPk = trim((string)($dbSettings['payzink_publishable_key'] ?? ''));
        $dbSk = trim((string)($dbSettings['payzink_secret_key'] ?? ''));
        $dbWh = trim((string)($dbSettings['payzink_webhook_secret'] ?? ''));
        $useDbCredentials = ($dbPk !== '' && $dbSk !== '');

        // Resolve mode (default sandbox for safety)
        if ($useDbCredentials && isset($dbSettings['payzink_mode']) && trim((string)$dbSettings['payzink_mode']) !== '') {
            $modeRaw = strtolower(trim((string)$dbSettings['payzink_mode']));
        } else {
            $modeRaw = strtolower(trim((string)payzinkEnv('PAYZINK_MODE', $dbSettings['payzink_mode'] ?? 'sandbox')));
        }
        $mode = ($modeRaw === 'production' || $modeRaw === 'live') ? 'production' : 'sandbox';

        // Resolve enabled flag (default false so live payments are never activated silently)
        if ($useDbCredentials && isset($dbSettings['payzink_enabled'])) {
            $enabled = filter_var($dbSettings['payzink_enabled'], FILTER_VALIDATE_BOOLEAN);
        } else {
            $enabledEnv = payzinkEnv('PAYZINK_ENABLED', null);
            if ($enabledEnv !== null && $enabledEnv !== '') {
                $enabled = filter_var($enabledEnv, FILTER_VALIDATE_BOOLEAN);
            } elseif (isset($dbSettings['payzink_enabled'])) {
                $enabled = filter_var($dbSettings['payzink_enabled'], FILTER_VALIDATE_BOOLEAN);
            } else {
                $enabled = false;
            }
        }

        // Select separate sandbox vs production credentials
        if ($useDbCredentials) {
            $publishableKey = $dbPk;
            $secretKey = $dbSk;
            $webhookSecret = $dbWh;
            $defaultApiBase = ($mode === 'production') ? self::PRODUCTION_API_BASE : self::SANDBOX_API_BASE;
            $defaultPaymentBase = ($mode === 'production') ? self::PRODUCTION_PAYMENT_BASE : self::SANDBOX_PAYMENT_BASE;
        } elseif ($mode === 'sandbox') {
            $publishableKey = payzinkEnv('PAYZINK_SANDBOX_PUBLISHABLE_KEY', '');
            $secretKey = payzinkEnv('PAYZINK_SANDBOX_SECRET_KEY', '');
            $webhookSecret = payzinkEnv('PAYZINK_SANDBOX_WEBHOOK_SECRET', '');

            // Allow generic env vars ONLY when key prefix matches sandbox (pk_test_ / sk_test_)
            if ($publishableKey === '') {
                $genericPk = payzinkEnv('PAYZINK_PUBLISHABLE_KEY', $dbPk);
                if (strpos($genericPk, 'pk_test_') === 0) {
                    $publishableKey = $genericPk;
                }
            }
            if ($secretKey === '') {
                $genericSk = payzinkEnv('PAYZINK_SECRET_KEY', $dbSk);
                if (strpos($genericSk, 'sk_test_') === 0) {
                    $secretKey = $genericSk;
                }
            }
            if ($webhookSecret === '') {
                $genericWh = payzinkEnv('PAYZINK_WEBHOOK_SECRET', $dbWh);
                if ($genericWh !== '') {
                    $webhookSecret = $genericWh;
                }
            }
            $defaultApiBase = self::SANDBOX_API_BASE;
            $defaultPaymentBase = self::SANDBOX_PAYMENT_BASE;
        } else {
            $publishableKey = payzinkEnv('PAYZINK_PUBLISHABLE_KEY', $dbPk);
            $secretKey = payzinkEnv('PAYZINK_SECRET_KEY', $dbSk);
            $webhookSecret = payzinkEnv('PAYZINK_WEBHOOK_SECRET', $dbWh);
            $defaultApiBase = self::PRODUCTION_API_BASE;
            $defaultPaymentBase = self::PRODUCTION_PAYMENT_BASE;
        }

        $apiBaseUrl = rtrim((string)payzinkEnv('PAYZINK_API_BASE_URL', $defaultApiBase), '/');
        $paymentBaseUrl = rtrim((string)payzinkEnv('PAYZINK_PAYMENT_BASE_URL', $defaultPaymentBase), '/');

        // Per official Payzink Webhook Security docs, webhooks are signed with Secret Key.
        // If an explicit PAYZINK_WEBHOOK_SECRET is configured, prefer it; otherwise fall back to Secret Key.
        $effectiveWebhookSecret = $webhookSecret !== '' ? $webhookSecret : $secretKey;

        $actionRaw = strtoupper(trim((string)payzinkEnv('PAYZINK_ORDER_ACTION', 'PURCHASE')));
        $orderAction = in_array($actionRaw, ['PURCHASE', 'AUTH'], true) ? $actionRaw : 'PURCHASE';

        $callbackUrl = (string)payzinkEnv(
            'PAYZINK_CALLBACK_URL',
            'https://accessiqtech.net/payment/payzink/callback'
        );
        $notificationUrl = (string)payzinkEnv(
            'PAYZINK_NOTIFICATION_URL',
            'https://accessiqtech.net/api/webhooks/payzink'
        );

        $maxAge = (int)payzinkEnv('PAYZINK_WEBHOOK_MAX_AGE', 300);
        if ($maxAge < 30 || $maxAge > 3600) {
            $maxAge = 300;
        }

        $keyModeMismatch = false;
        if ($mode === 'sandbox' && (strpos($publishableKey, 'pk_live_') === 0 || strpos($secretKey, 'sk_live_') === 0)) {
            $keyModeMismatch = true;
        }
        if ($mode === 'production' && (strpos($publishableKey, 'pk_test_') === 0 || strpos($secretKey, 'sk_test_') === 0)) {
            $keyModeMismatch = true;
        }

        $configured = ($publishableKey !== '' && $secretKey !== '' && !$keyModeMismatch);

        return [
            'enabled' => $enabled,
            'configured' => $configured,
            'mode' => $mode,
            'key_mode_mismatch' => $keyModeMismatch,
            'api_base_url' => $apiBaseUrl,
            'payment_base_url' => $paymentBaseUrl,
            'publishable_key' => $publishableKey,
            'secret_key' => $secretKey,
            'webhook_secret' => $effectiveWebhookSecret,
            'has_separate_webhook_secret' => ($webhookSecret !== ''),
            'order_action' => $orderAction,
            'callback_url' => $callbackUrl,
            'notification_url' => $notificationUrl,
            'webhook_max_age' => $maxAge,
            'http_timeout' => 25,
            'token_cache_dir' => (string)payzinkEnv('PAYZINK_TOKEN_CACHE_DIR', sys_get_temp_dir()),
        ];
    }
}
