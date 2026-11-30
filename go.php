<?php
@define('APP', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';

$slug = $_GET['slug'] ?? '';
if (!is_string($slug) || !preg_match('/^[a-z0-9-]{1,191}$/D', $slug)) redirect('/');

$tool = $pdo->prepare("SELECT id, name, affiliate_link, website_url FROM tools WHERE slug = ? AND is_active = 1");
$tool->execute([$slug]);
$tool = $tool->fetch();

$url = external_web_url($tool['affiliate_link'] ?? null) ?? external_web_url($tool['website_url'] ?? null);
if ($url === null) {
    redirect('/');
}

// Log the click (hash IP for privacy)
$ip_hash = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
$pdo->prepare("INSERT INTO clicks (tool_id, ip_hash) VALUES (?,?)")->execute([$tool['id'], $ip_hash]);

// Increment counter
$pdo->prepare("UPDATE tools SET clicks = clicks + 1 WHERE id = ?")->execute([$tool['id']]);

// Redirect to affiliate link (prefer affiliate_link over website_url)
header("X-Robots-Tag: noindex, nofollow", true);
header("Location: $url");
exit;
