<?php
// Local stand-in for OpenAI and the WhatsApp Graph API, used by tests/run.php only.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$log = getenv('MOCK_LOG') ?: '/tmp/mock.log';
$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
header('Content-Type: application/json');
function logit($k, $v) { global $log; file_put_contents($log, json_encode([$k => $v], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND); }
function emb(string $t): array {
    $v = array_fill(0, 128, 0.0);
    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($t)) ?: [] as $w) { if ($w === '') continue; $v[crc32($w) % 128] += 1; }
    $n = sqrt(array_sum(array_map(fn($x) => $x * $x, $v))) ?: 1;
    return array_map(fn($x) => $x / $n, $v);
}
if (preg_match('#/openai/embeddings$#', $path)) {
    logit('embed', ['auth' => $auth, 'n' => count($body['input'] ?? []), 'dims' => $body['dimensions'] ?? null]);
    if (is_file('/tmp/mock.fail')) { http_response_code(500); echo '{"error":"boom"}'; exit; }
    $data = []; foreach (($body['input'] ?? []) as $i => $t) $data[] = ['index' => $i, 'embedding' => emb((string)$t)];
    echo json_encode(['data' => $data]); exit;
}
if (preg_match('#/openai/chat/completions$#', $path)) {
    $msgs = $body['messages'] ?? [];
    logit('chat', ['auth' => $auth, 'system' => $msgs[0]['content'] ?? '', 'n_msgs' => count($msgs), 'tools' => count($body['tools'] ?? [])]);
    if (is_file('/tmp/mock.fail')) { http_response_code(500); echo '{"error":"boom"}'; exit; }
    $last = end($msgs);
    $userText = '';
    foreach (array_reverse($msgs) as $m) if ($m['role'] === 'user') { $userText = (string)$m['content']; break; }
    $reply = function ($c) { echo json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => $c]]]], JSON_UNESCAPED_UNICODE); exit; };
    $call = function ($name, $args) { echo json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_' . $name, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args)]]]]]]]); exit; };
    $lc = mb_strtolower($userText);
    if ($last['role'] === 'tool') {
        $res = json_decode($last['content'], true);
        $tn = str_replace('call_', '', $last['tool_call_id']);
        if ($tn === 'search_inventory') {
            $u = $res['units'][0] ?? null;
            $reply($u ? "Option: {$u['project']} unit {$u['unit_code']} at " . number_format($u['price_egp']) . " EGP, price as of {$u['price_as_of']}" . ($u['stale'] ? ' (STALE, will confirm)' : '') : 'No unit matches, I will check with the consultant.');
        }
        if ($tn === 'search_knowledge') { $r = $res['results'][0] ?? null; $reply($r ? 'According to ' . $r['source'] . ': ' . mb_substr($r['text'], 0, 300) : 'Not in my notes.'); }
        if ($tn === 'handoff' || $tn === 'book_visit') $reply('A consultant will contact you shortly.');
        if ($tn === 'opt_out') $reply('Done, no more messages.');
        $reply('ok');
    }
    if (strpos($lc, 'show units') !== false) $call('search_inventory', ['area' => 'Tagamoa']);
    if (strpos($lc, 'show cheap units') !== false) $call('search_inventory', ['max_price_egp' => 5000000]);
    if (strpos($lc, 'amenities') !== false || strpos($lc, 'clubhouse') !== false) $call('search_knowledge', ['query' => $userText]);
    if (strpos($lc, 'human') !== false) $call('handoff', ['reason' => 'asked for a person', 'summary' => 'Lead wants a human.']);
    if (strpos($lc, 'book a visit') !== false) $call('book_visit', ['slot' => 'Friday 5pm', 'summary' => 'Wants Friday visit']);
    if (strpos($lc, 'budget is') !== false) { $call('update_lead', ['budget_max' => 6000000, 'areas' => 'Tagamoa', 'purpose' => 'live', 'name' => 'Test']); }
    if (strpos($lc, 'followup-check') !== false || strpos(json_encode($msgs), 'quiet for about a day') !== false) $reply('Just checking in: any questions about the units?');
    $reply('Mock reply to: ' . mb_substr($userText, 0, 80));
}
if (preg_match('#/graph/(\d+)/messages$#', $path, $m)) {
    logit('wa', ['id' => $m[1], 'auth' => $auth, 'to' => $body['to'] ?? '', 'text' => $body['text']['body'] ?? '']);
    if ($auth !== 'Bearer wa-token-' . $m[1]) { http_response_code(401); echo '{"error":{"message":"Invalid OAuth access token"}}'; exit; }
    if (is_file('/tmp/mock.wafail')) { http_response_code(400); echo '{"error":{"message":"Re-engagement message"}}'; exit; }
    echo json_encode(['messages' => [['id' => 'wamid.' . bin2hex(random_bytes(6))]]]); exit;
}
if (preg_match('#/graph/(\d+)$#', $path, $m)) {
    if ($auth !== 'Bearer wa-token-' . $m[1]) { http_response_code(401); echo '{"error":{"message":"bad token"}}'; exit; }
    echo json_encode(['display_phone_number' => '+20 100 000 0000', 'id' => $m[1]]); exit;
}
http_response_code(404); echo '{"error":"mock: no route"}';
