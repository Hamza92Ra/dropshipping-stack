<?php

/**
 * /api/chat-api.php
 *
 * Same in/out shape as before ({ message, history } -> { reply }), so
 * chat-widget.js mostly doesn't need to change — EXCEPT it must now send
 * cookies with the request (credentials: 'include') so this script can
 * see the user's login session. See notes at the bottom of this file.
 *
 * Two changes from your original version:
 *   1. AUTH GATE — only logged-in users get a response.
 *   2. GENERAL FALLBACK — instead of a canned "I'm not sure" message,
 *      unmatched questions can be sent to Groq, along with a summary
 *      of your live tool catalog so it stays grounded in real data.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

$allowedOrigins = [
    'https://hdropshipping.com',
    'https://www.hdropshipping.com'
];

header('Vary: Origin', false);

if ($origin !== '') {
    if (!in_array($origin, $allowedOrigins, true)) {
        http_response_code(403);
        exit;
    }

    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
    http_response_code(204);
    exit;
}
if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');
    http_response_code(405);
    echo json_encode(['error' => 'Use POST to send a message.']);
    exit;
}

require_once __DIR__ . '/../config.php';
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([
        'reply' => "Please log in to chat with our assistant.",
        'auth_required' => true,
    ]);
    exit;
}
$userId = (int) $_SESSION['user_id'];
$validCsrf = csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
session_write_close();
if (!$validCsrf) {
    http_response_code(403);
    echo json_encode(['reply' => 'Please refresh the page and try again.']);
    exit;
}
if (!rate_limit('chat-user:' . $userId, 10, 60)) {
    http_response_code(429);
    echo json_encode(['reply' => 'Too many messages. Please try again in a minute.']);
    exit;
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    http_response_code(415);
    echo json_encode(['reply' => 'Send the request as JSON.']);
    exit;
}

$maxBodyBytes = 32768;
$rawInput = false;
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) <= $maxBodyBytes) {
    $inputStream = fopen('php://input', 'rb');
    if ($inputStream !== false) {
        $rawInput = stream_get_contents($inputStream, $maxBodyBytes + 1);
        fclose($inputStream);
    }
}
if ($rawInput === false || strlen($rawInput) > $maxBodyBytes) {
    http_response_code(413);
    echo json_encode(['error' => 'The request is too large.']);
    exit;
}
$input = json_decode($rawInput, true);
if (!is_array($input) || (isset($input['message']) && !is_string($input['message']))) {
    http_response_code(400);
    echo json_encode(['error' => 'Send a JSON object with a text message.']);
    exit;
}
$message = trim($input['message'] ?? '');
$history = is_array($input['history'] ?? null) ? $input['history'] : [];

if (strlen($message) > 4000) {
    http_response_code(400);
    echo json_encode(['error' => 'The message is too long.']);
    exit;
}

if ($message === '') {
    echo json_encode(['reply' => "What would you like to know about dropshipping tools?"]);
    exit;
}

// ---------------------------------------------------------------
// load tools live from the database (active ones only)
// ---------------------------------------------------------------
try {
    $stmt = $pdo->query("
        SELECT t.name, t.slug, t.tagline, t.description, t.pros, t.cons,
               t.commission, t.price_type, t.price_from, t.rating, t.review_count,
               t.affiliate_link, t.website_url, t.is_featured,
               c.name AS category_name
        FROM tools t
        LEFT JOIN categories c ON t.category_id = c.id
        WHERE t.is_active = 1
    ");
    $tools = $stmt->fetchAll();
} catch (Throwable $e) {
    error_log('Chat catalog request failed: ' . get_class($e));
    http_response_code(503);
    echo json_encode(['reply' => "I'm having trouble reaching the tool database right now — please try again shortly."]);
    exit;
}

$categories = array_values(array_unique(array_filter(array_column($tools, 'category_name'))));

// ---------------------------------------------------------------
// helpers
// ---------------------------------------------------------------
function priceLabel($t)
{
    if ($t['price_type'] === 'free') return 'Free';
    if ($t['price_type'] === 'freemium') return 'Freemium';
    $from = floatval($t['price_from']);
    return $from > 0 ? 'From $' . rtrim(rtrim(number_format($from, 2), '0'), '.') . '/mo' : 'Paid';
}

function findToolsInMessage($msg, $tools)
{
    $found = [];
    foreach ($tools as $t) {
        if (stripos($msg, $t['name']) !== false) $found[] = $t;
    }
    return $found;
}

function toolLine($t)
{
    $tagline = $t['tagline'] ?: $t['description'];
    return "**{$t['name']}** ({$t['category_name']}, " . priceLabel($t) . ") — {$tagline}";
}

function describeTool($t)
{
    $desc = $t['description'] ?: $t['tagline'];
    $line = "{$t['name']} is in our {$t['category_name']} category, priced " . priceLabel($t) . ". {$desc}";
    if (!empty($t['rating']) && floatval($t['rating']) > 0) {
        $line .= " Rated {$t['rating']}/5";
        if (!empty($t['review_count'])) $line .= " ({$t['review_count']} reviews)";
        $line .= ".";
    }
    if (!empty($t['commission'])) $line .= " Affiliate commission: {$t['commission']}.";
    return $line;
}

function prosConsLine($t)
{
    $reply = "{$t['name']}:\n";
    if (!empty($t['pros'])) $reply .= "• Pros: {$t['pros']}\n";
    if (!empty($t['cons'])) $reply .= "• Cons: {$t['cons']}\n";
    if (empty($t['pros']) && empty($t['cons'])) $reply .= "I don't have pros/cons listed for this one yet — check its review page for more detail.";
    return trim($reply);
}

function compareTools($a, $b)
{
    $reply = "Here's a quick comparison:\n\n";
    $reply .= "• {$a['name']}: " . priceLabel($a) . " — " . ($a['tagline'] ?: $a['description']) . "\n";
    $reply .= "• {$b['name']}: " . priceLabel($b) . " — " . ($b['tagline'] ?: $b['description']) . "\n\n";
    if ($a['category_name'] === $b['category_name']) {
        $reply .= "Since they're both {$a['category_name']} tools, it mostly comes down to budget and which features matter most. Check the Compare page for a full side-by-side.";
    } else {
        $reply .= "These serve different purposes ({$a['category_name']} vs {$b['category_name']}), so you may want both rather than choosing one.";
    }
    return $reply;
}

function buildCatalogSummary($tools)
{
    $lines = [];
    foreach ($tools as $t) {
        $tagline = $t['tagline'] ?: $t['description'];
        $lines[] = "- {$t['name']} ({$t['category_name']}, " . priceLabel($t) . "): {$tagline}";
    }
    return implode("\n", $lines);
}

/**
 * Sends the question to a free-tier LLM (Groq, running Llama 3.3 70B),
 * grounded with the live tool catalog and recent conversation history,
 * and returns the reply text. Groq's free tier needs no credit card —
 * just an API key from console.groq.com/keys — and is rate-limited
 * (roughly 30 requests/min, ~1,000 requests/day) rather than billed.
 */
function askLLM($message, $history, $tools)
{
    $apiKey = getenv('GROQ_API_KEY');
    if (!$apiKey || !function_exists('curl_init')) {
        return "I can help with tools in our directory. General questions are unavailable right now.";
    }

    $catalog = buildCatalogSummary($tools);

    $systemPrompt = "You are the assistant embedded on a dropshipping tools comparison website. "
        . "Answer questions directly and conversationally, in a few short paragraphs at most. "
        . "You can answer general questions about dropshipping, e-commerce, and running an "
        . "online store, not just questions about the tools below. Only claim a tool is "
        . "offered on this site if it appears in the list; for anything else, answer from "
        . "general knowledge and make clear it isn't one this site lists.\n\n"
        . "TOOLS LISTED ON THIS SITE:\n{$catalog}";

    // Keep only the last few turns to stay well within the free rate limit.
    $recentHistory = array_slice($history, -6);
    $messages = [['role' => 'system', 'content' => $systemPrompt]];
    foreach ($recentHistory as $turn) {
        if (!is_array($turn)) continue;
        $role = $turn['role'] ?? '';
        $content = $turn['content'] ?? '';
        if (in_array($role, ['user', 'assistant'], true) && is_string($content)
            && $content !== '' && strlen($content) <= 4000) {
            $messages[] = ['role' => $role, 'content' => $content];
        }
    }
    $messages[] = ['role' => 'user', 'content' => $message];

    $payload = json_encode([
        'model' => 'llama-3.3-70b-versatile',
        'max_tokens' => 600,
        'messages' => $messages,
    ]);

    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 25,
    ]);
    $response = curl_exec($ch);
    $curlErr = curl_errno($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode === 429) {
        return "I'm getting a lot of questions right now and hit my free-tier limit — please try again in a minute.";
    }
    if ($curlErr || $httpCode !== 200 || !$response) {
        error_log('Groq request failed: HTTP ' . $httpCode . ', curl error ' . $curlErr);
        return "I'm having trouble reaching my brain right now — please try again in a moment.";
    }

    $data = json_decode($response, true);
    if (!empty($data['choices'][0]['message']['content'])) {
        return trim($data['choices'][0]['message']['content']);
    }
    return "Sorry, I couldn't come up with an answer to that — could you rephrase it?";
}

$lower = strtolower($message);

// ---------------------------------------------------------------
// 1. greetings
// ---------------------------------------------------------------
if (preg_match('/^(hi|hello|hey|yo|sup)\b/i', trim($message))) {
    echo json_encode(['reply' => "Hey! I can help you find a tool, compare options, or answer general dropshipping questions. Try asking something like \"compare Shopify vs Zendrop\" or \"how do I pick a supplier?\""]);
    exit;
}

// ---------------------------------------------------------------
// 2. "what is a stack"
// ---------------------------------------------------------------
$mentioned = findToolsInMessage($message, $tools);
if (preg_match('/\bstack\b/i', $lower) && count($mentioned) === 0) {
    echo json_encode(['reply' => "A \"stack\" is just the combination of tools you use to run your store — e.g. a store builder, a supplier, and a marketing tool. Use our Stack Builder page to put one together and see the total monthly cost."]);
    exit;
}

// ---------------------------------------------------------------
// 3. pros / cons of a specific tool
// ---------------------------------------------------------------
if (count($mentioned) === 1 && preg_match('/\b(pros|cons|good|bad|downsides?|drawbacks?)\b/i', $lower)) {
    echo json_encode(['reply' => prosConsLine($mentioned[0])]);
    exit;
}

// ---------------------------------------------------------------
// 4. compare two tools
// ---------------------------------------------------------------
$isCompareIntent = preg_match('/\b(vs|versus|compare|or)\b/i', $lower);
if ($isCompareIntent && count($mentioned) >= 2) {
    echo json_encode(['reply' => compareTools($mentioned[0], $mentioned[1])]);
    exit;
}

// ---------------------------------------------------------------
// 5. asking about specific tool(s)
// ---------------------------------------------------------------
if (count($mentioned) === 1) {
    echo json_encode(['reply' => describeTool($mentioned[0])]);
    exit;
}
if (count($mentioned) >= 2) {
    $reply = "Here's what I have on those:\n\n" . implode("\n", array_map('toolLine', $mentioned));
    echo json_encode(['reply' => $reply]);
    exit;
}

// ---------------------------------------------------------------
// 6. top rated / best tools
// ---------------------------------------------------------------
if (preg_match('/\b(best|top|highest rated|top.?rated)\b/i', $lower)) {
    $rated = array_filter($tools, fn($t) => !empty($t['rating']) && floatval($t['rating']) > 0);
    usort($rated, fn($a, $b) => floatval($b['rating']) <=> floatval($a['rating']));
    $top = array_slice($rated, 0, 3);
    $reply = $top
        ? "Top rated tools right now:\n\n" . implode("\n", array_map('toolLine', $top))
        : "We don't have enough reviews yet to rank tools by rating — check the Compare page in the meantime.";
    echo json_encode(['reply' => $reply]);
    exit;
}

// ---------------------------------------------------------------
// 7. budget / price questions ("under $50", "cheap", "free")
// ---------------------------------------------------------------
if (preg_match('/\$?(\d+)\s*\/?\s*(mo|month)?/i', $lower, $m) && preg_match('/\b(under|below|less than|cheaper than)\b/i', $lower)) {
    $budget = (int)$m[1];
    $matches = array_filter($tools, function ($t) use ($budget) {
        if ($t['price_type'] === 'free' || $t['price_type'] === 'freemium') return true;
        return floatval($t['price_from']) <= $budget;
    });
    $reply = $matches
        ? "Tools under \${$budget}/mo:\n\n" . implode("\n", array_map('toolLine', $matches))
        : "I don't have anything listed under \${$budget}/mo right now — try the Calculator page to explore options.";
    echo json_encode(['reply' => $reply]);
    exit;
}
if (preg_match('/\b(free|cheap|cheapest|budget)\b/i', $lower)) {
    $matches = array_filter($tools, fn($t) => in_array($t['price_type'], ['free', 'freemium']));
    $reply = $matches
        ? "These are free / freemium to start:\n\n" . implode("\n", array_map('toolLine', $matches))
        : "Nothing fully free right now, but check the Calculator page to compare costs.";
    echo json_encode(['reply' => $reply]);
    exit;
}

// ---------------------------------------------------------------
// 8. category questions ("marketing tools", "any suppliers?")
// ---------------------------------------------------------------
foreach ($categories as $cat) {
    $catLower = strtolower($cat);
    if (stripos($lower, $catLower) !== false || stripos($lower, rtrim($catLower, 's')) !== false) {
        $matches = array_filter($tools, fn($t) => $t['category_name'] === $cat);
        $reply = $matches
            ? "{$cat} tools we have listed:\n\n" . implode("\n", array_map('toolLine', $matches))
            : "I don't have any {$cat} tools listed yet.";
        echo json_encode(['reply' => $reply]);
        exit;
    }
}

// ---------------------------------------------------------------
// 9. commission / affiliate questions
// ---------------------------------------------------------------
if (preg_match('/\b(commission|affiliate|earn)\b/i', $lower)) {
    $withCommission = array_filter($tools, fn($t) => !empty($t['commission']));
    if ($withCommission) {
        $reply = "Some tools have affiliate commissions if you sign up through us:\n\n";
        foreach ($withCommission as $t) $reply .= "• {$t['name']}: {$t['commission']}\n";
        $reply = trim($reply);
    } else {
        $reply = "I don't see commission info listed yet — check each tool's page for details.";
    }
    echo json_encode(['reply' => $reply]);
    exit;
}

// ---------------------------------------------------------------
// 10. general fallback — anything else goes to Groq, grounded in
//     the live tool catalog above.
// ---------------------------------------------------------------
echo json_encode(['reply' => askLLM($message, $history, $tools)]);
