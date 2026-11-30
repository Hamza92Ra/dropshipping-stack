<?php
/** Shared request security helpers. Load before opening the session. */
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => filter_var(getenv('APP_HTTPS_ONLY'), FILTER_VALIDATE_BOOLEAN)
            || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

function csrf_valid($token): bool
{
    return is_string($token) && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function post_string(string $key): string
{
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}

function password_policy_error(string $password): string
{
    if (strlen($password) > 72 || str_contains($password, "\0")) return 'Choose a password of at most 72 bytes.';
    if (strlen($password) < 8) return 'Password must be at least 8 characters.';
    if (!preg_match('/[A-Z]/', $password)) return 'Password must contain an uppercase letter.';
    if (!preg_match('/[a-z]/', $password)) return 'Password must contain a lowercase letter.';
    if (!preg_match('/[0-9]/', $password)) return 'Password must contain a number.';
    if (!preg_match('/[\W_]/', $password)) return 'Password must contain a special character.';
    return '';
}

function login_session(int $id, string $name, bool $admin = false, ?string $passwordHash = null): void
{
    if (!session_regenerate_id(true)) {
        http_response_code(503);
        exit('Unable to start a new session. Please try again.');
    }
    unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['admin_id'], $_SESSION['admin_username']);
    $_SESSION[$admin ? 'admin_id' : 'user_id'] = $id;
    $_SESSION[$admin ? 'admin_username' : 'username'] = $name;
    $_SESSION['auth_hash'] = hash('sha256', (string)$passwordHash);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function logout_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $params);
    }
    session_destroy();
}

function validate_auth_session(PDO $pdo): void
{
    if (empty($_SESSION['user_id']) && empty($_SESSION['admin_id'])) return;
    $admin = !empty($_SESSION['admin_id']);
    $table = $admin ? 'admins' : 'users';
    $id = (int)$_SESSION[$admin ? 'admin_id' : 'user_id'];
    $stmt = $pdo->prepare('SELECT password' . ($admin ? '' : ', is_verified, email_verified') . " FROM {$table} WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row || !hash_equals(hash('sha256', $row['password']), (string)($_SESSION['auth_hash'] ?? ''))
        || (!$admin && (!$row['is_verified'] || !$row['email_verified']))) {
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['auth_hash']);
        session_regenerate_id(true);
    }
}

/** Small cross-session limiter for public forms and the chat API. */
function rate_limit(string $key, int $limit, int $window): bool
{
    $directory = getenv('APP_RATE_DIR') ?: sys_get_temp_dir() . '/dropshipping-rate-' . substr(hash('sha256', __DIR__), 0, 16);
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) return false;
    $path = $directory . '/' . hash('sha256', (getenv('APP_RATE_NAMESPACE') ?: 'default') . ':' . $key);
    $fp = @fopen($path, 'c+');
    if (!$fp || !flock($fp, LOCK_EX)) {
        if ($fp) fclose($fp);
        return false;
    }
    $raw = stream_get_contents($fp);
    $state = json_decode($raw ?: '', true);
    $now = time();
    if (!is_array($state) || ($state['until'] ?? 0) <= $now) {
        $state = ['until' => $now + $window, 'count' => 0];
    }
    $allowed = $state['count'] < $limit;
    if ($allowed) ++$state['count'];
    rewind($fp);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($state));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $allowed;
}

/** The container only trusts the forwarding header on requests from its local Nginx gateway. */
function request_client_ip(): string
{
    $peer = $_SERVER['REMOTE_ADDR'] ?? '';
    $trusted = array_map('trim', explode(',', getenv('TRUSTED_REVERSE_PROXY_IPS') ?: ''));
    $realIp = $_SERVER['HTTP_X_REAL_IP'] ?? '';
    if (in_array($peer, $trusted, true) && filter_var($realIp, FILTER_VALIDATE_IP)) {
        return $realIp;
    }
    return filter_var($peer, FILTER_VALIDATE_IP) ? $peer : 'unknown';
}
