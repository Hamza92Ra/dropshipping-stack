<?php
use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/phpmailer/src/Exception.php';
require_once __DIR__ . '/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/phpmailer/src/SMTP.php';

function smtp_mailer(): ?PHPMailer
{
    if (getenv('APP_DISABLE_OUTBOUND_EMAIL') === '1' || MAIL_HOST === ''
        || MAIL_PORT < 1 || MAIL_PORT > 65535 || MAIL_USERNAME === ''
        || MAIL_PASSWORD === '' || !filter_var(MAIL_FROM, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = MAIL_HOST;
    $mail->Port = MAIL_PORT;
    $mail->SMTPAuth = true;
    $mail->Username = MAIL_USERNAME;
    $mail->Password = MAIL_PASSWORD;
    $mail->SMTPSecure = getenv('SMTP_ENCRYPTION') === 'smtps'
        ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Timeout = 8;
    $mail->SMTPDebug = 0;
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->setFrom(MAIL_FROM, MAIL_NAME);
    return $mail;
}
