<?php
declare(strict_types=1);
/**
 * Token API for brokerages + cron endpoint.
 *
 *   POST/GET api/?r=cron          X-Cron-Key: <cron_key>       (drains the outbox, runs follow-ups for every brokerage)
 *   POST     api/?r=ping          Bearer <token>
 *   POST     api/?r=lead          create/update a lead from a form or ad
 *   POST     api/?r=handoff       pause the AI for one lead and flag a human
 *   POST     api/?r=handback      give the conversation back to the AI
 *   POST     api/?r=message       log a message sent outside the CRM (or send one through it)
 *   GET      api/?r=inbox_message new inbound messages since an id (for an external workflow)
 *   POST     api/?r=chats_mode    read or set the AI/human mode of a chat
 *   POST     api/?r=kb_search     the same retrieval the assistant uses (prices removed)
 *   POST     api/?r=inventory     search the catalog
 *   POST     api/?r=outbox_sent   delivery status of queued/sent messages
 */
require __DIR__ . '/../lib/agent.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function bearer(): string {
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) foreach (getallheaders() as $k => $v) if (strtolower($k) === 'authorization') $h = $v;
    if (preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) return $m[1];
    return (string)($_SERVER['HTTP_X_API_TOKEN'] ?? '');
}

$route = (string)($_GET['r'] ?? $_POST['r'] ?? '');
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
if (!$in) $in = $_POST;

try {
    if (!rate_hit('apiip:' . client_ip(), 900, 60)) out(['error' => 'rate limited'], 429);

    /* ---------------- cron: no brokerage token, one shared key ---------------- */
    if ($route === 'cron') {
        $key = (string)cfg('cron_key', '');
        $given = (string)($_SERVER['HTTP_X_CRON_KEY'] ?? bearer());
        if (strlen($key) < 20 || $given === '' || !hash_equals($key, $given)) out(['error' => 'invalid cron key'], 401);
        if (!rate_hit('cron', 60, 60)) out(['error' => 'rate limited'], 429);
        out(['ok' => true, 'ran_at' => now(), 'report' => cron_all()]);
    }

    /* ---------------- brokerage token ---------------- */
    $tok = bearer();
    if ($tok === '') out(['error' => 'missing token'], 401);
    $b = row('SELECT * FROM brokerages WHERE api_token_hash=? AND active=1', [hash('sha256', $tok)]);
    if (!$b) { rate_hit('badtoken:' . client_ip(), 1000, 600); out(['error' => 'invalid token'], 401); }
    $bid = (int)$b['id'];
    if (!rate_hit("apitok:$bid", 400, 60)) out(['error' => 'rate limited'], 429);

    switch ($route) {
        case 'ping':
            out(['ok' => true, 'brokerage' => $b['name'], 'version' => ASK_VERSION, 'time' => now()]);

        /* Create or update a lead from a web form, ad or external workflow. */
        case 'lead': {
            $phone = normalize_phone((string)($in['phone'] ?? ''));
            if (strlen($phone) < 8 || strlen($phone) > 15) out(['error' => 'valid phone required'], 400);
            $src = trim((string)($in['consent_source'] ?? ''));
            $lead = find_or_create_lead($bid, $phone, ($in['name'] ?? null) ?: null, $src !== '' ? mb_substr($src, 0, 190) : null, (string)($in['source'] ?? 'inbound'));
            if (is_array($in['lead_updates'] ?? null)) apply_lead_updates($bid, (int)$lead['id'], $in['lead_updates']);
            out(['ok' => true, 'lead_id' => (int)$lead['id'], 'has_consent_record' => (bool)$lead['consent_at'] || $src !== '']);
        }

        /* A consultant takes over: the AI stops answering this lead on every channel. */
        case 'handoff': {
            $conv = api_conv($bid, $in);
            $leadId = (int)$conv['lead_id'];
            q("UPDATE leads SET human_active=1, status='handoff', handoff_reason=?, handoff_summary=? WHERE id=? AND brokerage_id=?",
              [mb_substr((string)($in['reason'] ?? ''), 0, 480), mb_substr((string)($in['summary'] ?? ''), 0, 1500), $leadId, $bid]);
            foreach (rows('SELECT id FROM conversations WHERE brokerage_id=? AND lead_id=?', [$bid, $leadId]) as $c) {
                conv_set_mode($bid, (int)$c['id'], 'human', mb_substr((string)($in['reason'] ?? 'Handed to a human'), 0, 180));
            }
            out(['ok' => true, 'lead_id' => $leadId]);
        }

        case 'handback': {
            $conv = api_conv($bid, $in);
            $leadId = (int)$conv['lead_id'];
            q("UPDATE leads SET human_active=0, status='active' WHERE id=? AND brokerage_id=?", [$leadId, $bid]);
            foreach (rows('SELECT id FROM conversations WHERE brokerage_id=? AND lead_id=?', [$bid, $leadId]) as $c) {
                conv_set_mode($bid, (int)$c['id'], 'ai', 'Given back to the assistant');
            }
            out(['ok' => true, 'lead_id' => $leadId]);
        }

        /* Log a message that happened outside the CRM, or send one through it. */
        case 'message': {
            $conv = api_conv($bid, $in);
            $dir = ($in['direction'] ?? '') === 'in' ? 'in' : 'out';
            $text = mb_substr(trim((string)($in['text'] ?? '')), 0, 4000);
            if ($text === '') out(['error' => 'text required'], 400);
            $sender = $dir === 'in' ? 'lead' : (($in['sender'] ?? '') === 'agent' ? 'agent' : 'human');
            if (!empty($in['send']) && $dir === 'out') {
                if (!window_open($conv) && $conv['channel'] === 'whatsapp') out(['error' => 'window closed: use a template'], 409);
                $ids = queue_reply($bid, $b, $conv, [$text], $sender, null, null, ['api' => true]);
                out(['ok' => true, 'queued' => $ids]);
            }
            $m = msg_add($bid, $conv, ['direction' => $dir, 'sender' => $sender, 'kind' => 'text', 'body' => $text,
                'external_id' => ($in['external_id'] ?? null) ?: null, 'status' => $dir === 'in' ? 'received' : 'sent']);
            out(['ok' => true, 'message_id' => $m['id'], 'duplicate' => (bool)($m['duplicate'] ?? false)]);
        }

        /* Let an external automation (ManyChat, a custom bot) hand a message to the assistant and get the reply back.
           The reply is also sent through the channel and stored in the inbox, so nothing is answered twice. */
        case 'agent_reply': {
            $channel = in_array((string)($in['channel'] ?? 'whatsapp'), ['whatsapp', 'instagram', 'messenger'], true) ? (string)($in['channel'] ?? 'whatsapp') : 'whatsapp';
            $acc = channel_account($bid, $channel, !empty($in['channel_account_id']) ? (int)$in['channel_account_id'] : null);
            if (!$acc) out(['error' => 'no active ' . $channel . ' account for this brokerage'], 409);
            $thread = trim((string)($in['thread'] ?? $in['phone'] ?? ''));
            $text = trim((string)($in['text'] ?? ''));
            if ($thread === '' || $text === '') out(['error' => 'thread and text required'], 400);
            $res = handle_inbound($b, $acc, ['thread' => $thread, 'phone' => (string)($in['phone'] ?? $thread), 'name' => $in['name'] ?? null,
                'text' => $text, 'kind' => 'text', 'external_id' => ($in['external_id'] ?? null) ?: null]);
            out(['ok' => true, 'result' => $res]);
        }

        /* New inbound messages since a cursor, for an external automation. */
        case 'inbox_message': {
            $since = (int)($in['since_id'] ?? $_GET['since_id'] ?? 0);
            $limit = max(1, min(100, (int)($in['limit'] ?? $_GET['limit'] ?? 30)));
            $msgs = rows('SELECT m.id, m.lead_id, m.conversation_id, m.channel, m.kind, m.body, m.transcript, m.caption, m.media_mime,
                                 m.external_id, m.created_at, l.name AS lead_name, l.phone, c.external_thread_id, c.mode
                          FROM messages m JOIN leads l ON l.id=m.lead_id LEFT JOIN conversations c ON c.id=m.conversation_id
                          WHERE m.brokerage_id=? AND m.direction="in" AND m.id>? ORDER BY m.id ASC LIMIT ' . $limit, [$bid, $since]);
            out(['ok' => true, 'count' => count($msgs), 'cursor' => $msgs ? (int)end($msgs)['id'] : $since, 'messages' => $msgs]);
        }

        /* Read or set the AI/human mode of a chat. */
        case 'chats_mode': {
            $conv = api_conv($bid, $in);
            $set = (string)($in['mode'] ?? '');
            if ($set !== '') {
                if (!in_array($set, ['ai', 'human', 'paused'], true)) out(['error' => 'mode must be ai, human or paused'], 400);
                conv_set_mode($bid, (int)$conv['id'], $set, mb_substr((string)($in['reason'] ?? 'Set through the API'), 0, 180));
                $conv = conv_get($bid, (int)$conv['id']) ?: $conv;
            }
            out(['ok' => true, 'conversation_id' => (int)$conv['id'], 'mode' => $conv['mode'], 'window_open' => window_open($conv)]);
        }

        /* Retrieval exactly as the assistant sees it (document prices are always removed). */
        case 'kb_search': {
            $q = trim((string)($in['query'] ?? ''));
            if ($q === '') out(['error' => 'query required'], 400);
            out(kb_search($b, $q, ['k' => (int)($in['k'] ?? 4), 'project_id' => $in['project_id'] ?? null,
                'unit_type' => $in['unit_type'] ?? null, 'language' => $in['language'] ?? null]));
        }

        case 'inventory': {
            $units = search_units($bid, $in, max(1, min(20, (int)($in['limit'] ?? 10))));
            out(['units' => array_map(fn($u) => $u + ['stale' => is_stale((string)($u['price_date'] ?? date('Y-m-d')))], $units)]);
        }

        case 'outbox_sent': {
            $ids = array_values(array_filter(array_map('intval', (array)($in['message_ids'] ?? []))));
            if (!$ids) out(['ok' => true, 'items' => []]);
            $inList = implode(',', $ids);
            $items = rows("SELECT m.id, m.status, m.external_id, m.error, m.created_at FROM messages m WHERE m.brokerage_id=? AND m.id IN ($inList)", [$bid]);
            out(['ok' => true, 'items' => $items]);
        }

        default:
            out(['error' => 'unknown route'], 404);
    }
} catch (Throwable $e) {
    error_log('ASK API error: ' . $e->getMessage());
    out(['error' => 'server error', 'detail' => cfg('debug') ? $e->getMessage() : null], 500);
}

/** Resolve the conversation a call is about: by conversation_id, or by phone/thread + channel. */
function api_conv(int $bid, array $in): array {
    if (!empty($in['conversation_id'])) {
        $c = conv_get($bid, (int)$in['conversation_id']);
        if ($c) return $c;
    }
    $channel = in_array((string)($in['channel'] ?? 'whatsapp'), ['whatsapp', 'instagram', 'messenger'], true) ? (string)($in['channel'] ?? 'whatsapp') : 'whatsapp';
    $thread = normalize_phone((string)($in['phone'] ?? $in['thread'] ?? ''));
    if ($thread === '') $thread = (string)($in['thread'] ?? '');
    if ($thread === '') out(['error' => 'conversation_id or phone required'], 400);
    $leadKey = $channel === 'whatsapp' ? $thread : 'ig_' . preg_replace('/[^0-9A-Za-z_]/', '', $thread);
    $lead = find_or_create_lead($bid, $leadKey);
    return conversation_for($bid, (int)$lead['id'], $channel, $thread, null);
}
