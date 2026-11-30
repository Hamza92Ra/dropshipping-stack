<?php
require_once __DIR__ . '/security.php';

@define('APP', true);
// ── Database ──────────────────────────────
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_USER', getenv('DB_USER') ?: '');
define('DB_NAME', getenv('DB_NAME') ?: 'dropshipping_stack');
define('DB_PASS', getenv('DB_PASSWORD') ?: '');
@define('DB_CHARSET', 'utf8mb4');

// ── Site Settings ─────────────────────────
@define('SITE_NAME', 'DropshippingStack');
@define('SITE_TAGLINE', 'Every tool you need to start and scale your dropshipping store');
define('SITE_URL', getenv('SITE_URL') ?: 'https://hdropshipping.com');
@define('SITE_EMAIL', 'contact@hdropshipping.com');
// ── Mail Settings ─────────────────────────
define('MAIL_HOST', getenv('SMTP_HOST') ?: '');
define('MAIL_PORT', (int)(getenv('SMTP_PORT') ?: 587));
define('MAIL_USERNAME', getenv('SMTP_USERNAME') ?: '');
define('MAIL_PASSWORD', getenv('SMTP_PASSWORD') ?: '');
define('MAIL_FROM', getenv('SMTP_FROM') ?: '');
define('MAIL_NAME', getenv('SMTP_FROM_NAME') ?: SITE_NAME);

// ── Database Connection ───────────────────
try {
    $socket = getenv('DB_SOCKET');
    $connection = $socket ? 'unix_socket=' . $socket : 'host=' . DB_HOST;
    $dsn = "mysql:" . $connection . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    // Never show real error to users in production
    error_log("Database connection failed.");
    http_response_code(503);
    die("Service temporarily unavailable. Please try again later.");
}

validate_auth_session($pdo);

// ── Helper Functions ─────────────────────

/**
 * Safely output escaped HTML
 */
function e(?string $str): string
{
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Generate CSRF token
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verify CSRF token
 */
function csrf_verify(): bool
{
    return csrf_valid($_POST['csrf_token'] ?? null);
}

/**
 * Redirect to URL
 */
function redirect(string $url): void
{
    header("Location: $url");
    exit;
}

/**
 * Check if admin is logged in
 */
function is_admin(): bool
{
    return !empty($_SESSION['admin_id']);
}

/**
 * Require admin or redirect
 */
function require_admin(): void
{
    if (!is_admin()) {
        redirect('/admin/login.php');
    }
}


function make_slug(string $str): string
{
    $str = strtolower(trim($str));
    $str = preg_replace('/[^a-z0-9-]/', '-', $str);
    $str = preg_replace('/-+/', '-', $str);
    return trim($str, '-');
}
