<?php
/**
 * Database Configuration
 */

// Load environment variables if .env file exists (do not overwrite real server env vars)
foreach ([__DIR__ . '/../../.env', __DIR__ . '/../../../.env'] as $envFilePath) {
    if (!is_readable($envFilePath)) {
        continue;
    }
    $lines = file($envFilePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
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
        if ($key !== '' && !isset($_ENV[$key]) && getenv($key) === false) {
            $_ENV[$key] = $value;
        }
    }
    break;
}

if (!function_exists('dbEnvValue')) {
    function dbEnvValue($key, $default = null) {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];
        }
        if (function_exists('apache_getenv')) {
            $aval = @apache_getenv($key);
            if ($aval !== false && $aval !== '') {
                return $aval;
            }
        }
        return $default;
    }
}

class Database {
    private static $instance = null;
    private $connection;
    
    private function __construct() {
        $host = dbEnvValue('DB_HOST');
        $port = dbEnvValue('DB_PORT');
        $dbname = dbEnvValue('DB_NAME');
        $username = dbEnvValue('DB_USER');
        $password = dbEnvValue('DB_PASS');
        $charset = dbEnvValue('DB_CHARSET', 'utf8mb4');
        
        // Support DATABASE_URL (e.g. mysql://user:pass@host:3306/dbname)
        // Handles both percent-encoded and unencoded '@' inside password.
        $databaseUrl = dbEnvValue('DATABASE_URL');
        if ($databaseUrl) {
            $parsed = null;
            if (preg_match('/^mysql:\/\/(.+)@([^@\/:?#]+)(?::(\d+))?(?:\/([^?#]*))?/i', $databaseUrl, $m)) {
                $userInfo = $m[1];
                $colonPos = strpos($userInfo, ':');
                $parsed = [
                    'user' => $colonPos !== false ? substr($userInfo, 0, $colonPos) : $userInfo,
                    'pass' => $colonPos !== false ? substr($userInfo, $colonPos + 1) : '',
                    'host' => $m[2],
                    'port' => $m[3] ?? '',
                    'path' => $m[4] ?? '',
                ];
            } else {
                $parts = parse_url($databaseUrl);
                if ($parts !== false) {
                    $parsed = [
                        'user' => $parts['user'] ?? '',
                        'pass' => $parts['pass'] ?? '',
                        'host' => $parts['host'] ?? '',
                        'port' => isset($parts['port']) ? (string)$parts['port'] : '',
                        'path' => isset($parts['path']) ? ltrim($parts['path'], '/') : '',
                    ];
                }
            }
            if ($parsed !== null) {
                if ($host === null && $parsed['host'] !== '') {
                    $host = $parsed['host'];
                }
                if ($port === null && $parsed['port'] !== '') {
                    $port = $parsed['port'];
                }
                if ($dbname === null && $parsed['path'] !== '') {
                    $dbname = $parsed['path'];
                }
                if ($username === null && $parsed['user'] !== '') {
                    $username = rawurldecode($parsed['user']);
                }
                if ($password === null && $parsed['pass'] !== '') {
                    $password = rawurldecode($parsed['pass']);
                }
            }
        }
        
        $host = $host ?: 'localhost';
        $dbname = $dbname ?: 'accessiq_tech';
        $username = $username ?: 'root';
        $password = $password !== null ? $password : '';
        
        $dsn = "mysql:host={$host}";
        if (!empty($port) && ctype_digit((string)$port)) {
            $dsn .= ";port={$port}";
        }
        $dsn .= ";dbname={$dbname};charset={$charset}";
        
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset}"
        ];
        
        try {
            $this->connection = new PDO($dsn, $username, $password, $options);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            throw new Exception("Database connection failed");
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
    
    public function query($sql, $params = []) {
        try {
            $stmt = $this->connection->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            error_log("Database query failed: " . $e->getMessage());
            throw new Exception("Database query failed");
        }
    }
    
    public function lastInsertId() {
        return $this->connection->lastInsertId();
    }
    
    public function beginTransaction() {
        return $this->connection->beginTransaction();
    }
    
    public function commit() {
        return $this->connection->commit();
    }
    
    public function rollback() {
        return $this->connection->rollback();
    }
}