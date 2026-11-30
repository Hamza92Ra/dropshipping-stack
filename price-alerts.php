<?php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Please log in.']);
    exit;
}
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data) || !csrf_valid($data['csrf_token'] ?? null)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'invalid_csrf']);
    exit;
}
$toolId = filter_var($data['tool_id'] ?? null, FILTER_VALIDATE_INT);
$enable = $data['enable'] ?? null;
if (!$toolId || $toolId <= 0 || !is_bool($enable)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'invalid_parameters']);
    exit;
}
$tool = $pdo->prepare('SELECT id FROM tools WHERE id = ? AND is_active = 1');
$tool->execute([$toolId]);
if (!$tool->fetch()) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Tool not found.']);
    exit;
}
if ($enable) {
    $pdo->prepare('INSERT INTO price_alerts (user_id, tool_id, is_active) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE is_active = 1')
        ->execute([(int)$_SESSION['user_id'], $toolId]);
} else {
    $pdo->prepare('UPDATE price_alerts SET is_active = 0 WHERE user_id = ? AND tool_id = ?')
        ->execute([(int)$_SESSION['user_id'], $toolId]);
}
echo json_encode(['success' => true, 'enabled' => $enable]);
