<?php
@define('APP', true);
require_once __DIR__ . '/../config.php';

header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}
if (!csrf_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'invalid_csrf']);
    exit;
}
if (!rate_limit('newsletter:' . request_client_ip(), 5, 3600)) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Too many requests. Please try again later.']);
    exit;
}

$email = trim(post_string('email'));
if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Please enter a valid email address.']);
    exit;
}

try {
    $stmt = $pdo->prepare("INSERT IGNORE INTO newsletter_subscribers (email, ip_address) VALUES (?, ?)");
    $stmt->execute([$email, $_SERVER['REMOTE_ADDR'] ?? '']);
    echo json_encode(['success' => true, 'message' => 'You are subscribed to updates.']);
} catch (\Throwable $e) {
    error_log("Newsletter error: " . $e->getMessage());
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'Subscription is unavailable. Please try again later.']);
}
