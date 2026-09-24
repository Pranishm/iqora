<?php
/**
 * PDO connection factory - single shared handle per request.
 */
declare(strict_types=1);
require_once __DIR__ . '/config.php';

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    
    // Check if the guide's DB_PASSWORD is set, otherwise fallback to DB_PASS
    $dbPass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : DB_PASS;
    $useSsl = filter_var(getenv('DB_SSL'), FILTER_VALIDATE_BOOLEAN);

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    if ($useSsl) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = '/etc/ssl/certs/ca-certificates.crt';
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }

    try {
        $pdo = new PDO($dsn, DB_USER, $dbPass, $options);
        // Aiven enables strict ANSI SQL modes by default, which breaks double-quoted string literals in the existing codebase.
        $pdo->exec("SET SESSION sql_mode = REPLACE(@@sql_mode, 'ANSI_QUOTES', '')");
    } catch (PDOException $e) {
        error_log('IQORA database connection failed: ' . $e->getMessage());
        http_response_code(503);
        die('<h2 style="font-family:system-ui;padding:2rem">IQORA cannot reach the database.</h2>'
          . '<p style="font-family:system-ui;padding:0 2rem">Start MySQL in the XAMPP control panel, then import '
          . '<code>sql/schema.sql</code> and <code>sql/seed.sql</code>.</p>'
          . '<p style="font-family:system-ui;padding:0 2rem">If setup is complete, contact your administrator.</p>');
    }
    return $pdo;
}

/** Fetch-all helper. */
function q(string $sql, array $params = []): array {
    $st = db()->prepare($sql); $st->execute($params); return $st->fetchAll();
}
/** Fetch-one helper. */
function q1(string $sql, array $params = []): ?array {
    $st = db()->prepare($sql); $st->execute($params); $r = $st->fetch(); return $r === false ? null : $r;
}
/** Scalar helper. */
function qv(string $sql, array $params = [], $default = null) {
    $st = db()->prepare($sql); $st->execute($params); $v = $st->fetchColumn(); return $v === false ? $default : $v;
}
/** Execute and return affected row count. */
function qx(string $sql, array $params = []): int {
    $st = db()->prepare($sql); $st->execute($params); return $st->rowCount();
}
