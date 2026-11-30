<?php
@define('APP', true);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';

require_once __DIR__ . '/mailer.php';
header('Referrer-Policy: no-referrer');

// Always initialize these so the template never sees undefined variables
$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $error = 'Security check failed. Please refresh and try again.';
    } elseif (!rate_limit('reset-request:' . request_client_ip(), 5, 3600)) {
        $error = 'Too many requests. Please try again later.';
    } elseif (!filter_var(trim(post_string('email')), FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    } else {
        $email = trim(post_string('email'));

        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Always show success (prevents email enumeration attacks)
        $success = "If that email exists and mail delivery is available, a reset link will arrive shortly.";

        if ($user && rate_limit('password-reset-user:' . (int)$user['id'], 3, 3600)) {
            try {
                $mail = smtp_mailer();
                $testDelivery = PHP_SAPI === 'cli-server' && getenv('APP_DISABLE_OUTBOUND_EMAIL') === '1';
                if ($mail || $testDelivery) {
                    $token = bin2hex(random_bytes(32));
                    $storedToken = hash('sha256', $token);
                    $pdo->prepare("UPDATE users SET reset_token = ?, reset_token_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = ?")
                        ->execute([$storedToken, $user['id']]);
                    if ($mail) {
                        $link = rtrim(SITE_URL, '/') . '/reset-password.php?token=' . urlencode($token);
                        $mail->addAddress($email);
                        $mail->Subject = 'Reset your DropshippingStack password';
                        $mail->Body = "Your password reset link is valid for one hour.\n\n$link\n\nIgnore this email if you did not request it.";
                        if (!$mail->send()) throw new RuntimeException('Delivery failed');
                    }
                }
            } catch (Throwable $e) {
                if (isset($storedToken)) {
                    $pdo->prepare('UPDATE users SET reset_token=NULL, reset_token_expires=NULL WHERE id=? AND reset_token=?')
                        ->execute([$user['id'], $storedToken]);
                }
                error_log('Password reset email delivery failed.');
            }
        }
    }
}

$page_title = 'Forgot Password';
$noindex    = true;
include __DIR__ . '/header.php';
?>

<div style="min-height:70vh;display:flex;align-items:center;justify-content:center;padding:40px 20px;background:var(--bg);font-family:var(--font)">
    <div style="width:100%;max-width:420px">
        <div style="background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-2xl);padding:40px;box-shadow:var(--shadow-sm)">
            <div style="text-align:center;margin-bottom:28px">
                <div style="color:var(--text);margin-bottom:12px;display:flex;justify-content:center;"><?= icon('key', '', 36) ?></div>
                <h1 style="font-size:26px;font-weight:700;letter-spacing:-0.01em;color:var(--text);margin:0 0 8px">Forgot Password</h1>
                <p style="color:var(--muted);font-size:14px;margin:0">Enter your email and we'll send you a reset link</p>
            </div>

            <?php if ($error): ?>
                <div class="profile-alert profile-alert-error" style="margin-bottom:20px;">
                    <?= icon('alert-circle', '', 15) ?> <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="profile-alert profile-alert-success" style="margin-bottom:20px;">
                    <?= icon('check-circle', '', 15) ?> <?= htmlspecialchars($success) ?>
                </div>
            <?php endif; ?>

            <?php if (!$success): ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                    <div style="margin-bottom:20px">
                        <label for="email" style="display:block;font-size:13px;font-weight:600;color:var(--body-c);margin-bottom:6px">Email address</label>
                        <input type="email" id="email" name="email" value="<?= e(post_string('email')) ?>"
                            placeholder="you@example.com" class="auth-input" autocomplete="email" required
                            style="width:100%;padding:12px 16px;border-radius:var(--radius-sm);font-size:14px;box-sizing:border-box;outline:none;font-family:var(--font)">
                    </div>
                    <button type="submit" class="btn-primary"
                        style="width:100%;padding:13px;font-size:14px;font-weight:700;box-sizing:border-box">
                        Send Reset Link →
                    </button>
                </form>
            <?php endif; ?>

            <div style="text-align:center;margin-top:24px;font-size:13px;color:var(--muted)">
                Remember it? &nbsp;<a href="/login.php" style="color:var(--accent-h);font-weight:600;text-decoration:none">Back to login</a>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/footer.php'; ?>
