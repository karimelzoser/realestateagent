<?php
/**
 * Local stand-in for OpenAI and the Meta Graph API. Used by tests/run.php only.
 * Started as:  php -S 127.0.0.1:8082 tests/mock_services.php
 */
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$rawBody = (string)file_get_contents('php://input');
$body = json_decode($rawBody, true) ?: [];
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$log = getenv('MOCK_LOG') ?: '/tmp/mock.log';
header('Content-Type: application/json');

function logit(string $k, array $v): void { global $log; @file_put_contents($log, json_encode([$k => $v], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND); }
function jout(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function envelope(array $bubbles, string $intent = 'support_only', array $extra = []): void {
    jout(['choices' => [['message' => ['role' => 'assistant', 'content' => json_encode(array_merge(
        ['intent' => $intent, 'bubbles' => $bubbles, 'reaction' => null, 'facts' => [], 'stage' => null], $extra), JSON_UNESCAPED_UNICODE)]]],
        'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 40]]);
}
function toolcall(string $name, array $args): void {
    jout(['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
        ['id' => 'call_' . $name . '_' . substr(md5(json_encode($args)), 0, 4), 'type' => 'function',
         'function' => ['name' => $name, 'arguments' => json_encode($args, JSON_UNESCAPED_UNICODE)]]]]]],
        'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20]]);
}
function emb(string $t): array {
    $v = array_fill(0, 128, 0.0);
    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($t)) ?: [] as $w) { if ($w === '') continue; $v[crc32($w) % 128] += 1; }
    $n = sqrt(array_sum(array_map(fn($x) => $x * $x, $v))) ?: 1;
    return array_map(fn($x) => $x / $n, $v);
}
$failAll = is_file('/tmp/mock.fail');
$failWa = is_file('/tmp/mock.wafail');

/* ------------------------------------------------------------------ OpenAI */
if (preg_match('#/openai/embeddings$#', $path)) {
    logit('embed', ['auth' => $auth, 'n' => count($body['input'] ?? [])]);
    if ($failAll) jout(['error' => ['message' => 'boom']], 500);
    $data = [];
    foreach (($body['input'] ?? []) as $i => $t) $data[] = ['index' => $i, 'embedding' => emb((string)$t)];
    jout(['data' => $data]);
}
if (preg_match('#/openai/audio/transcriptions$#', $path)) {
    logit('transcribe', ['auth' => $auth, 'bytes' => strlen($rawBody)]);
    if ($failAll) jout(['error' => ['message' => 'boom']], 500);
    $text = 'أنا عايز شقة في التجمع';
    if (preg_match('/TRANSCRIPT\[(.*?)\]/su', $rawBody, $m)) $text = $m[1];
    jout(['text' => $text]);
}
if (preg_match('#/openai/audio/speech$#', $path)) {
    logit('tts', ['auth' => $auth, 'voice' => $body['voice'] ?? null, 'len' => mb_strlen((string)($body['input'] ?? ''))]);
    if ($failAll) jout(['error' => ['message' => 'boom']], 500);
    header('Content-Type: audio/ogg');
    echo 'OggS-mock-voice-reply';
    exit;
}
if (preg_match('#/openai/chat/completions$#', $path)) {
    $msgs = $body['messages'] ?? [];
    if (strpos($rawBody, 'image_url') !== false) {
        jout(['choices' => [['message' => ['role' => 'assistant', 'content' => 'A floor plan: 2 bedrooms, 2 bathrooms, 120 sqm, with a terrace.']]]]);
    }
    $system = is_string($msgs[0]['content'] ?? '') ? (string)$msgs[0]['content'] : '';
    logit('chat', ['auth' => $auth, 'model' => $body['model'] ?? '', 'n' => count($msgs), 'tools' => count($body['tools'] ?? []),
                   'json_mode' => $body['response_format']['type'] ?? null, 'system_len' => strlen($system)]);
    if ($failAll) jout(['error' => ['message' => 'boom']], 500);
    // vision request (image_url content part)
    if (strpos($rawBody, 'image_url') !== false) {
        jout(['choices' => [['message' => ['role' => 'assistant', 'content' => 'A floor plan: 2 bedrooms, 2 bathrooms, 120 sqm, with a terrace.']]]]);
    }
    $last = end($msgs) ?: [];
    $userText = '';
    foreach (array_reverse($msgs) as $m) if (($m['role'] ?? '') === 'user') { $userText = is_array($m['content']) ? json_encode($m['content'], JSON_UNESCAPED_UNICODE) : (string)$m['content']; break; }
    $lc = mb_strtolower($userText);
    $isVoice = strpos($userText, '[voice note]') === 0;
    $isImage = strpos($userText, '[image') === 0;

    // follow-up prompt from run_followups()
    if (strpos($system, 'follow-up') !== false || strpos($system, 'FOLLOW-UP') !== false || strpos(json_encode($msgs), 'quiet for') !== false) {
        envelope(['لسه في دماغي حضرتك 👋 تحب أبعتلك اختيارات تناسب ميزانيتك؟'], 'support_only');
    }

    if (($last['role'] ?? '') === 'tool') {
        $res = json_decode((string)($last['content'] ?? '{}'), true) ?: [];
        $tn = (string)($last['tool_call_id'] ?? '');
        if (strpos($tn, 'search_inventory') !== false) {
            $u = $res['units'][0] ?? null;
            if (!$u) envelope(['مفيش وحدة مطابقة دلوقتي بالظبط.', 'أقدر أخلي المستشار يدورلك على حاجة قريبة، تحب؟']);
            envelope(['لقيتلك وحدة في ' . $u['project'] . ' — ' . $u['unit_code'], 'السعر ' . number_format((float)$u['price_egp']) . ' جنيه (سعر ' . $u['price_as_of'] . ')'], 'hot_lead',
                ['facts' => ['budget_max' => (int)$u['price_egp']]]);
        }
        if (strpos($tn, 'search_knowledge') !== false) {
            $r = $res['results'][0] ?? null;
            envelope([$r ? ('من ' . $r['source'] . ': ' . mb_substr((string)$r['text'], 0, 200)) : 'الحاجة دي مش عندي في الملفات، هسأل المستشار.']);
        }
        if (strpos($tn, 'get_payment_plans') !== false) {
            $p = $res['plans'][0] ?? null;
            envelope([$p ? ('الخطة: مقدم ' . $p['down_payment_pct'] . '% وتقسيط ' . $p['years'] . ' سنة.') : 'مفيش خطة سداد مسجلة للمشروع ده.']);
        }
        if (strpos($tn, 'save_lead_facts') !== false) envelope(['تمام، سجلت ده ✅'], 'lead_captured');
        if (strpos($tn, 'book_viewing') !== false) envelope(['تمام، حجزتلك معاينة والمستشار هيأكدلك الميعاد.'], 'booking_created',
            ['handoff' => ['reason' => 'viewing', 'summary' => 'Lead agreed to a viewing.']]);
        if (strpos($tn, 'request_handoff') !== false) envelope(['هحولك لمستشار من فريقنا دلوقتي.'], 'human_handoff',
            ['handoff' => ['reason' => 'asked for a human', 'summary' => 'Lead asked to speak to a person.']]);
        if (strpos($tn, 'send_location') !== false) envelope(['تحت أمرك، اللوكيشن أهو 👇'], 'support_only');
        if (strpos($tn, 'send_brochure') !== false) envelope(['البروشور أهو 👇'], 'support_only');
        if (strpos($tn, 'set_stage') !== false) envelope(['تمام 👍'], 'support_only');
        if (strpos($tn, 'opt_out') !== false) envelope(['تمام، مش هبعتلك تاني.']);
        envelope(['تمام 👍']);
    }

    if ($isVoice) envelope(['سامعك 👌', 'عايز شقة في التجمع، صح؟ قولي الميزانية وأنا أرشحلك.'], 'lead_captured',
        ['facts' => ['areas' => 'Tagamoa'], 'reaction' => '👌']);
    if ($isImage) envelope(['شفت الصورة 👀', 'دي ٢ غرف و٢ حمام و١٢٠ متر، تحب أقولك على وحدات بنفس المساحة؟']);
    if (preg_match('/^(السلام عليكم|سلام عليكم|hi|hello|اهلا|أهلا)[\s!.؟?]*$/u', trim($userText))) {
        envelope(['وعليكم السلام ورحمة الله 🌿', 'أنا سارة من الفريق، أقدر أساعدك في إيه؟']);
    }
    if (strpos($lc, 'show units') !== false || strpos($lc, 'عايز شقة') !== false) toolcall('search_inventory', ['area' => 'Tagamoa', 'max_price_egp' => 6000000]);
    if (strpos($lc, 'payment plan') !== false || strpos($lc, 'تقسيط') !== false) toolcall('get_payment_plans', ['project_id' => 1]);
    if (strpos($lc, 'clubhouse') !== false || strpos($lc, 'amenities') !== false || strpos($lc, 'نادي') !== false) toolcall('search_knowledge', ['query' => $userText]);
    if (strpos($lc, 'my budget is') !== false) toolcall('save_lead_facts', ['budget_max' => 6000000, 'areas' => 'Tagamoa', 'purpose' => 'live']);
    if (strpos($lc, 'book a visit') !== false || strpos($lc, 'معاينة') !== false) toolcall('book_viewing', ['when' => 'Friday 5pm', 'summary' => 'Wants a Friday viewing']);
    if (strpos($lc, 'human') !== false || strpos($lc, 'مستشار') !== false) toolcall('request_handoff', ['reason' => 'asked for a person', 'summary' => 'Lead asked to speak to a human consultant.']);
    if (strpos($lc, 'where is') !== false || strpos($lc, 'لوكيشن') !== false) toolcall('send_location', ['project' => 'Palm']);
    if (strpos($lc, 'brochure') !== false) toolcall('send_brochure', ['project' => 'Palm']);
    if (strpos($lc, 'stop') !== false || strpos($lc, 'unsubscribe') !== false) toolcall('opt_out', []);
    envelope(['تمام، وصلني كلامك 🙏', 'تحب أقولك على الوحدات المتاحة في التجمع؟'], 'support_only');
}

/* ------------------------------------------------------------------ Graph: media */
if (preg_match('#^/cdn/(.+)$#', $path, $m)) {
    logit('cdn', ['id' => $m[1]]);
    $id = $m[1];
    if (strpos($id, 'voice') !== false) {
        header('Content-Type: audio/ogg');
        echo "OggS\0\0TRANSCRIPT[أنا عايز شقة في التجمع الجديدة، ميزانيتي ٦ مليون]";
        exit;
    }
    header('Content-Type: image/jpeg');
    echo "JPEGMOCK" . str_repeat('x', 64);
    exit;
}
if (preg_match('#/graph/([^/]+)/media$#', $path, $mm)) {
    logit('upload', ['id' => $mm[1], 'auth' => $auth, 'bytes' => strlen($rawBody)]);
    if ($failAll) jout(['error' => ['message' => 'upload failed']], 500);
    jout(['id' => 'media-' . bin2hex(random_bytes(4))]);
}
if (preg_match('#/graph/([^/]+)$#', $path, $m) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = $m[1];
    logit('graph_get', ['id' => $id, 'auth' => $auth]);
    if (strpos($id, 'media-') === 0) {
        $isImg = strpos($id, 'img') !== false;
        jout(['url' => 'http://127.0.0.1:8082/cdn/' . ($isImg ? 'image-' : 'voice-') . $id, 'mime_type' => $isImg ? 'image/jpeg' : 'audio/ogg', 'file_size' => 120]);
    }
    // token check for a phone number id / page id
    if ($auth !== 'Bearer wa-token-' . $id && $auth !== 'Bearer ig-token-' . $id) jout(['error' => ['message' => 'Invalid OAuth access token']], 401);
    jout(['display_phone_number' => '+20 100 000 0000', 'verified_name' => 'Mock Brokerage', 'id' => $id, 'username' => 'mock_brokerage']);
}

/* ------------------------------------------------------------------ Graph: send */
if (preg_match('#/graph/([^/]+)/messages$#', $path, $m)) {
    $id = $m[1];
    $isIg = isset($body['recipient']);
    $expected = ($isIg ? 'Bearer ig-token-' : 'Bearer wa-token-') . $id;
    $okAuth = $auth === $expected || ($id === 'me' && (strpos($auth, 'Bearer ig-token-') === 0 || strpos($auth, 'Bearer wa-token-') === 0));
    $kind = isset($body['template']) ? 'template' : (isset($body['reaction']) ? 'reaction' : (isset($body['type']) && $body['type'] !== 'text' ? (string)$body['type'] : (isset($body['text']) ? 'text' : (isset($body['audio']) ? 'audio' : 'other'))));
    if (isset($body['status'])) $kind = 'status:' . $body['status'];
    if (isset($body['typing_indicator']) || isset($body['sender_action'])) $kind = 'typing';
    logit('send', ['id' => $id, 'ig' => $isIg, 'auth' => $auth, 'kind' => $kind,
        'to' => $body['to'] ?? ($body['recipient']['id'] ?? ''), 'text' => $body['text']['body'] ?? ($body['template']['name'] ?? ''),
        'media' => $body['image']['link'] ?? ($body['audio']['link'] ?? ($body['document']['link'] ?? ''))]);
    if (!$okAuth) jout(['error' => ['message' => 'Invalid OAuth access token']], 401);
    if ($failWa) jout(['error' => ['message' => 'Re-engagement message']], 400);
    jout(['messages' => [['id' => ($isIg ? 'mid.' : 'wamid.') . bin2hex(random_bytes(6))]], 'success' => true]);
}

http_response_code(404);
echo '{"error":"mock: no route ' . $path . '"}';
