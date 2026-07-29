<?php
/**
 * ============================================================
 * File     : config/config.php
 * Project  : ClassAide - Academic Performance Monitoring and
 *            Prediction System
 * Purpose  : Central configuration file.
 *            - Starts the PHP session for authentication state.
 *            - Opens a shared PDO connection to MySQL.
 *            - Enforces UTF-8 and consistent error handling.
 * ============================================================
 */

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
    );

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

define('DISPLAY_ERRORS', false);

if (DISPLAY_ERRORS) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
}

// Derive the URL base from the actual project folder so renaming the directory
// to ClassAide does not require a code change.
$projectRoot = str_replace('\\', '/', dirname(__DIR__));
$documentRoot = '';

if (!empty($_SERVER['DOCUMENT_ROOT'])) {
    $resolvedDocumentRoot = realpath((string) $_SERVER['DOCUMENT_ROOT']);
    $documentRoot = str_replace('\\', '/', (string) ($resolvedDocumentRoot ?: $_SERVER['DOCUMENT_ROOT']));
}

$documentRoot = rtrim($documentRoot, '/');
$basePath = '';

if ($documentRoot !== '' && strncmp(strtolower($projectRoot), strtolower($documentRoot), strlen($documentRoot)) === 0) {
    $basePath = substr($projectRoot, strlen($documentRoot));
} else {
    $basePath = '/' . basename($projectRoot);
}

$basePath = '/' . trim($basePath, '/');
define('APP_BASE_PATH', $basePath === '/' ? '' : $basePath);

// DB credentials are NOT committed to git. Each environment (local XAMPP,
// the live Hostinger server) keeps its own config/db.local.php — gitignored,
// never deployed, never pushed. See config/db.local.example.php for the
// expected format. Local dev falls back to XAMPP's well-known root/no-password
// default when that file doesn't exist, so a fresh checkout still runs locally
// with zero setup.
$dbLocalFile = __DIR__ . '/db.local.php';

if (is_file($dbLocalFile)) {
    require $dbLocalFile;
} else {
    define('DB_HOST', 'localhost');
    define('DB_NAME', 'classaide_db');
    define('DB_USER', 'root');
    define('DB_PASS', '');
}

define('DB_CHARSET', 'utf8mb4');

$dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    die("Database Error: " . $e->getMessage());
}

date_default_timezone_set('Asia/Manila');
