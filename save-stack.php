<?php
@define('APP', true);
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'login_required']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    http_response_code(403);
    echo json_encode(['error' => 'invalid_csrf']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$allowed = [
    'experience' => ['beginner', 'intermediate', 'advanced', 'pro'],
    'budget' => ['free', 'low', 'mid', 'high'],
    'niche' => ['general', 'fashion', 'home', 'tech'],
];
$quiz = [];
if (is_array($data)) {
    foreach ($allowed as $field => $values) {
        if (in_array($data[$field] ?? null, $values, true)) $quiz[$field] = $data[$field];
    }
}
if (!isset($quiz['experience'], $quiz['budget']) || (isset($data['niche']) && !isset($quiz['niche']))) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_data']);
    exit;
}

$stmt = $pdo->prepare(
    "
INSERT INTO user_stack
(user_id, tools_json)
VALUES(?,?)
ON DUPLICATE KEY UPDATE
tools_json=?,
updated_at=NOW()
"
);

$json = json_encode($quiz);

$stmt->execute([
    $_SESSION['user_id'],
    $json,
    $json
]);

echo json_encode([
    'success' => true
]);
