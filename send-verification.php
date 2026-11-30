<?php
// Shared helper for sending verification emails

require_once __DIR__ . '/mailer.php';

function sendVerificationEmail(string $email, string $token): bool
{
    if (PHP_SAPI === 'cli-server' && getenv('APP_TEST_MAIL_SINK') === '1') return true;
    try {
        $mail = smtp_mailer();
        if (!$mail) return false;
        $mail->addAddress($email);

        $link = SITE_URL . '/verify-email.php?token=' . urlencode($token);

        $mail->isHTML(true);
        $mail->Subject = 'Verify your ' . SITE_NAME . ' email';
        $mail->AltBody = "Verify your email: $link";
        $mail->Body    = '
<!DOCTYPE html>
<html>
<body style="margin:0;padding:0;background:#f4f4f4;font-family:Arial,sans-serif">
  <table width="100%" cellpadding="0" cellspacing="0">
    <tr><td align="center" style="padding:40px 20px">
      <table width="500" cellpadding="0" cellspacing="0"
             style="background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,0.08)">
        <tr><td style="background:#121814;padding:32px;text-align:center">
          <h1 style="color:#fff;margin:0;font-size:24px;font-weight:800;letter-spacing:-0.02em;">' . SITE_NAME . '</h1>
        </td></tr>
        <tr><td style="padding:40px 32px;text-align:center">
          <h2 style="color:#121814;font-size:20px;font-weight:700;margin:0 0 12px">Verify your email address</h2>
          <p style="color:#666;font-size:14px;line-height:1.6;margin:0 0 28px">
            Thanks for signing up! Click the button below to verify your email.<br>
            This link is valid for 24 hours.
          </p>
          <a href="' . $link . '"
             style="display:inline-block;padding:14px 36px;background:#121814;
                    color:#fff;font-size:15px;font-weight:700;border-radius:99px;text-decoration:none">
            Verify Email →
          </a>
          <p style="color:#aaa;font-size:12px;margin:24px 0 0">
            Or copy this link:<br>
            <a href="' . $link . '" style="color:#6c63ff;word-break:break-all">' . $link . '</a>
          </p>
        </td></tr>
        <tr><td style="background:#f7f8fa;padding:20px 32px;text-align:center">
          <p style="color:#bbb;font-size:12px;margin:0">
            If you didn\'t create an account, you can safely ignore this email.
          </p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>';

        $mail->send();
        return true;

    } catch (Throwable $e) {
        error_log('Verification email delivery failed.');
        return false;
    }
}
