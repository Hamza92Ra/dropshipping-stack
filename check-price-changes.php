<?php
// Run from a private CLI scheduler. Never expose this mail-sending job over HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';

$tools = $pdo->query('SELECT id, name, slug, price_from FROM tools WHERE is_active = 1')->fetchAll();
foreach ($tools as $tool) {
    $toolId = (int)$tool['id'];
    $price = (float)$tool['price_from'];
    $previous = $pdo->prepare('SELECT last_price FROM price_history WHERE tool_id = ?');
    $previous->execute([$toolId]);
    $old = $previous->fetchColumn();
    if ($old === false) {
        $pdo->prepare('INSERT IGNORE INTO price_history (tool_id, last_price) VALUES (?, ?)')->execute([$toolId, $price]);
        continue;
    }
    if (abs((float)$old - $price) < 0.005) continue;

    $subscribers = $pdo->prepare('SELECT u.email FROM price_alerts pa JOIN users u ON u.id = pa.user_id WHERE pa.tool_id = ? AND pa.is_active = 1 AND u.is_verified = 1 AND u.email_verified = 1');
    $subscribers->execute([$toolId]);
    $sent = true;
    foreach ($subscribers->fetchAll(PDO::FETCH_COLUMN) as $email) {
        try {
            $mail = smtp_mailer();
            if (!$mail) {
                $sent = false;
                break;
            }
            $mail->addAddress($email);
            $mail->Subject = 'Price change: ' . $tool['name'];
            $mail->Body = sprintf("%s changed from $%.2f to $%.2f.\n\n%s/tool/%s\n\nYou receive this because you enabled price alerts.",
                $tool['name'], (float)$old, $price, rtrim(SITE_URL, '/'), rawurlencode($tool['slug']));
            $mail->send();
        } catch (Throwable $e) {
            error_log('Price alert email delivery failed.');
            $sent = false;
        }
    }
    if ($sent) {
        $pdo->prepare('UPDATE price_history SET last_price = ? WHERE tool_id = ?')->execute([$price, $toolId]);
    }
}
echo "Price check complete.\n";
