<?php
/**
 * Database Connection Test
 * Access this file to verify database connectivity
 */

// Load environment variables if .env file exists
if (file_exists(__DIR__ . '/../../.env')) {
    $lines = file(__DIR__ . '/../../.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos($line, '=') !== false && strpos($line, '#') !== 0) {
            list($key, $value) = explode('=', $line, 2);
            $_ENV[trim($key)] = trim($value, '"\'');
        }
    }
}

require_once __DIR__ . '/../../vendor/autoload.php';

require_once '../config/database.php';

header('Content-Type: application/json');

try {
    // Test database connection
    $db = Database::getInstance();
    
    // Test basic query
    $stmt = $db->query("SELECT 1 as test");
    $result = $stmt->fetch();
    
    // Test if tables exist
    $tables = [];
    $stmt = $db->query("SHOW TABLES");
    while ($row = $stmt->fetch()) {
        $tables[] = array_values($row)[0];
    }
    
    // Test users table specifically
    $userCount = 0;
    if (in_array('users', $tables)) {
        $stmt = $db->query("SELECT COUNT(*) as count FROM users");
        $userResult = $stmt->fetch();
        $userCount = $userResult['count'];
    }
    
    // Test plans table
    $planCount = 0;
    if (in_array('plans', $tables)) {
        $stmt = $db->query("SELECT COUNT(*) as count FROM plans");
        $planResult = $stmt->fetch();
        $planCount = $planResult['count'];
    }
    
    echo json_encode([
        'success' => true,
        'message' => 'Database connection successful!',
        'database_info' => [
            'host' => $_ENV['DB_HOST'] ?? 'localhost',
            'database' => $_ENV['DB_NAME'] ?? 'accessiq_tech',
            'connection_test' => $result ? 'PASSED' : 'FAILED',
            'tables_found' => count($tables),
            'table_list' => $tables,
            'users_count' => $userCount,
            'plans_count' => $planCount
        ],
        'timestamp' => date('Y-m-d H:i:s')
    ], JSON_PRETTY_PRINT);
    
} catch (Exception $e) {
    $diag = [
        'php_version' => phpversion(),
        'pdo_loaded' => extension_loaded('pdo'),
        'pdo_mysql_loaded' => extension_loaded('pdo_mysql'),
        'password_set' => isset($_ENV['DB_PASS']) && $_ENV['DB_PASS'] !== '',
        'db_port' => $_ENV['DB_PORT'] ?? '',
        'db_charset' => $_ENV['DB_CHARSET'] ?? 'utf8mb4',
        'has_database_url' => !empty($_ENV['DATABASE_URL']),
    ];

    $host = $_ENV['DB_HOST'] ?? 'localhost';
    $port = $_ENV['DB_PORT'] ?? '';
    $dbname = $_ENV['DB_NAME'] ?? 'accessiq_tech';
    $user = $_ENV['DB_USER'] ?? 'root';
    $pass = $_ENV['DB_PASS'] ?? '';
    $charset = $_ENV['DB_CHARSET'] ?? 'utf8mb4';

    $sources = [];
    foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET', 'DATABASE_URL'] as $k) {
        $gv = getenv($k);
        $sv = $_SERVER[$k] ?? null;
        $ev = $_ENV[$k] ?? null;
        $sources[$k] = [
            'in_env' => $ev !== null && $ev !== '',
            'in_getenv' => $gv !== false && $gv !== '',
            'in_server' => $sv !== null && $sv !== '',
            'getenv_matches_env' => ($gv !== false && $gv !== '' && $ev !== null && $ev !== '') ? ($gv === $ev) : null,
            'server_matches_env' => ($sv !== null && $sv !== '' && $ev !== null && $ev !== '') ? ($sv === $ev) : null,
        ];
    }

    $diag['database_last_error'] = Database::$lastError;
    $diag['env_sources'] = $sources;

    if (extension_loaded('pdo_mysql')) {
        $dsn = "mysql:host={$host}" . ($port && ctype_digit((string)$port) ? ";port={$port}" : '') . ";dbname={$dbname};charset={$charset}";
        try {
            new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $diag['direct_connect'] = 'passed';
        } catch (PDOException $pe) {
            $msg = $pe->getMessage();
            if ($pass !== '') {
                $msg = str_replace($pass, '[REDACTED]', $msg);
            }
            $diag['sqlstate'] = $pe->getCode();
            $diag['driver_code'] = $pe->errorInfo[1] ?? null;
            $diag['pdo_error'] = $msg;
        }
        try {
            $opts = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
                $opts[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES {$charset}";
            }
            new PDO($dsn, $user, $pass, $opts);
            $diag['pdo_with_db_options'] = 'passed';
        } catch (PDOException $peOpt) {
            $msgOpt = $peOpt->getMessage();
            if ($pass !== '') {
                $msgOpt = str_replace($pass, '[REDACTED]', $msgOpt);
            }
            $diag['pdo_with_db_options'] = $msgOpt;
        }
        if ($host === 'localhost') {
            $tcpDsn = "mysql:host=127.0.0.1" . ($port && ctype_digit((string)$port) ? ";port={$port}" : '') . ";dbname={$dbname};charset={$charset}";
            try {
                new PDO($tcpDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $diag['tcp_127_0_0_1'] = 'passed';
            } catch (PDOException $pe2) {
                $msg2 = $pe2->getMessage();
                if ($pass !== '') {
                    $msg2 = str_replace($pass, '[REDACTED]', $msg2);
                }
                $diag['tcp_127_0_0_1'] = $msg2;
            }
        }
    }

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'database_config' => [
            'host' => $host,
            'database' => $dbname,
            'user' => $user
        ],
        'diagnostics' => $diag,
        'timestamp' => date('Y-m-d H:i:s')
    ], JSON_PRETTY_PRINT);
}
?>