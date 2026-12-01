<?php
declare(strict_types=1);
/**
 * Meta webhook for WhatsApp Cloud API, Instagram and Messenger.
 * Point Meta at https://YOURDOMAIN/askagent/webhook.php
 *
 * One URL serves every brokerage and every channel account: the account is found from the
 * phone_number_id / page id inside the payload, and the payload signature is checked with
 * that account's own app secret (falling back to the global meta_app_secret in config.php).
 */
require __DIR__ . '/lib/channels.php';
require __DIR__ . '/lib/agent.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/* ------------------------------------------------------------------ GET: verification handshake */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode = (string)($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '');
    $tok = (string)($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '');
    $challenge = (string)($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '');
    if (!rate_hit('whverify:' . client_ip(), 40, 600)) { http_response_code(429); exit('slow down'); }
    if ($mode === 'subscribe' && $tok !== '' && row('SELECT id FROM channel_accounts WHERE verify_token=? AND active=1', [$tok])) {
        echo $challenge; exit;
    }
    http_response_code(403); exit('forbidden');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

/* ------------------------------------------------------------------ POST: events */
$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 1_500_000) { http_response_code(413); exit; }
$j = json_decode($raw, true);
if (!is_array($j)) { http_response_code(400); exit('bad payload'); }

// Which channel accounts could this payload belong to?
$candidates = [];
foreach (($j['entry'] ?? []) as $e) {
    if (!is_array($e)) continue;
    $eid = (string)($e['id'] ?? '');
    if ($eid !== '') { $candidates[] = ['instagram', $eid]; $candidates[] = ['messenger', $eid]; }
    foreach (($e['changes'] ?? []) as $c) {
        $v = $c['value'] ?? [];
        $pid = (string)($v['metadata']['phone_number_id'] ?? '');
        if ($pid !== '') $candidates[] = ['whatsapp', $pid];
        $rid = (string)($v['metadata']['display_phone_number'] ?? '');
        if ($rid !== '' && $pid === '') $candidates[] = ['whatsapp', $rid];
    }
    foreach (($e['messaging'] ?? []) as $mm) {
        $rid = (string)($mm['recipient']['id'] ?? '');
        if ($rid !== '') { $candidates[] = ['instagram', $rid]; $candidates[] = ['messenger', $rid]; }
    }
}
$accounts = []; $seen = [];
foreach ($candidates as [$chan, $ext]) {
    $k = $chan . ':' . $ext;
    if (isset($seen[$k])) continue;
    $seen[$k] = 1;
    $acc = account_by_external($chan, $ext);
    if ($acc) $accounts[(int)$acc['id']] = $acc;
}
if (!$accounts) { http_response_code(404); exit('unknown account'); }

// Signature: accept if it matches any account that this payload touches.
$sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$globalSecret = (string)cfg('meta_app_secret', '');
$verified = [];
foreach ($accounts as $id => $acc) {
    $secret = account_secret($acc) ?: ($globalSecret !== '' ? $globalSecret : null);
    if ($secret && signature_ok($raw, $secret, $sig)) $verified[$id] = $acc;
}
if (!$verified) {
    $first = reset($accounts);
    $hasSecret = false;
    foreach ($accounts as $acc) if (account_secret($acc) || $globalSecret !== '') { $hasSecret = true; break; }
    log_event((int)$first['brokerage_id'], $hasSecret ? 'warn' : 'error', $hasSecret
        ? 'Webhook rejected: bad signature from ' . client_ip()
        : 'Webhook rejected: no app secret saved for this channel account, so the signature cannot be checked.');
    http_response_code(401); exit('bad signature');
}

/* ------------------------------------------------------------------ normalise into work items */
$items = [];   // ['acc'=>..., 'in'=>[...]]
$statuses = []; // [account_id, external_message_id, status, error]
$skipTypes = [];

foreach (($j['entry'] ?? []) as $e) {
    if (!is_array($e)) continue;
    // ---------- WhatsApp Cloud API
    foreach (($e['changes'] ?? []) as $c) {
        $v = $c['value'] ?? [];
        $pid = (string)($v['metadata']['phone_number_id'] ?? '');
        $acc = null;
        foreach ($verified as $a) if ($a['channel'] === 'whatsapp' && $a['external_id'] === $pid) { $acc = $a; break; }
        if (!$acc) continue;
        $bid = (int)$acc['brokerage_id'];
        $names = [];
        foreach (($v['contacts'] ?? []) as $ct) $names[(string)($ct['wa_id'] ?? '')] = $ct['profile']['name'] ?? null;

        foreach (($v['statuses'] ?? []) as $st) {
            $ext = (string)($st['id'] ?? '');
            $state = (string)($st['status'] ?? '');
            if ($ext === '' || $state === '') continue;
            $err = '';
            if (!empty($st['errors'][0]['title'])) $err = mb_substr((string)$st['errors'][0]['title'] . ' ' . (string)($st['errors'][0]['error_data']['details'] ?? ''), 0, 290);
            $statuses[] = [$bid, $ext, $state, $err];
        }

        foreach (($v['messages'] ?? []) as $m) {
            $from = (string)($m['from'] ?? '');
            $wid = (string)($m['id'] ?? '');
            if ($from === '' || $wid === '') continue;
            if (!event_once('wa:' . $wid, $bid, 'message')) continue;
            $type = (string)($m['type'] ?? 'text');
            $in = ['thread' => $from, 'phone' => $from, 'name' => $names[$from] ?? null, 'external_id' => $wid, 'kind' => 'text', 'text' => ''];
            switch ($type) {
                case 'text':
                    $in['text'] = (string)($m['text']['body'] ?? '');
                    break;
                case 'button':
                    $in['text'] = (string)($m['button']['text'] ?? '');
                    break;
                case 'interactive':
                    $in['text'] = (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '');
                    break;
                case 'reaction':
                    continue 2;   // reactions carry no request; nothing to answer
                case 'location':
                    $loc = $m['location'] ?? [];
                    $in['kind'] = 'location';
                    $in['text'] = trim((string)($loc['name'] ?? '') . ' ' . (string)($loc['address'] ?? '')
                        . ' ' . ($loc['latitude'] ?? '') . ',' . ($loc['longitude'] ?? ''));
                    break;
                case 'audio':
                case 'voice':
                    $in['kind'] = 'voice';
                    $in = attach_wa_media($acc, $in, (string)($m[$type]['id'] ?? ''), (string)($m[$type]['mime_type'] ?? 'audio/ogg'), 'voice.ogg');
                    break;
                case 'image':
                case 'sticker':
                    $in['kind'] = 'image';
                    $in['caption'] = (string)($m[$type]['caption'] ?? '');
                    $in = attach_wa_media($acc, $in, (string)($m[$type]['id'] ?? ''), (string)($m[$type]['mime_type'] ?? 'image/jpeg'), 'image.jpg');
                    break;
                case 'document':
                    $in['kind'] = 'document';
                    $in['filename'] = (string)($m['document']['filename'] ?? 'document');
                    $in['caption'] = (string)($m['document']['caption'] ?? '');
                    $in = attach_wa_media($acc, $in, (string)($m['document']['id'] ?? ''), (string)($m['document']['mime_type'] ?? 'application/pdf'), $in['filename']);
                    break;
                case 'video':
                    $in['kind'] = 'video';
                    $in = attach_wa_media($acc, $in, (string)($m['video']['id'] ?? ''), (string)($m['video']['mime_type'] ?? 'video/mp4'), 'video.mp4');
                    break;
                default:
                    $skipTypes[$type] = true;
                    $in['kind'] = 'system';
                    $in['text'] = '';
                    break;
            }
            $items[] = ['acc' => $acc, 'in' => $in];
        }
    }

    // ---------- Instagram / Messenger
    foreach (($e['messaging'] ?? []) as $mm) {
        $sender = (string)($mm['sender']['id'] ?? '');
        $recip = (string)($mm['recipient']['id'] ?? '');
        $msg = $mm['message'] ?? null;
        $acc = null;
        foreach ($verified as $a) {
            if (($a['channel'] === 'instagram' || $a['channel'] === 'messenger') && ($a['external_id'] === $recip || $a['external_id'] === $sender)) { $acc = $a; break; }
        }
        if (!$acc || $sender === '' || $sender === $acc['external_id']) continue;   // ignore our own page echoes
        if (is_array($msg) && !empty($msg['is_echo'])) continue;
        $bid = (int)$acc['brokerage_id'];
        $mid = is_array($msg) ? (string)($msg['mid'] ?? '') : (string)($mm['postback']['mid'] ?? '');
        $key = 'ig:' . ($mid !== '' ? $mid : hash('sha256', json_encode($mm)));
        if (!event_once($key, $bid, 'message')) continue;

        $in = ['thread' => $sender, 'phone' => '', 'name' => null, 'external_id' => $mid ?: null, 'kind' => 'text', 'text' => ''];
        if (is_array($msg)) {
            if (!empty($msg['text'])) $in['text'] = (string)$msg['text'];
            elseif (!empty($msg['quick_reply']['payload'])) $in['text'] = (string)$msg['quick_reply']['payload'];
            if (!empty($msg['attachments'][0])) {
                $att = $msg['attachments'][0];
                $at = (string)($att['type'] ?? '');
                $url = (string)($att['payload']['url'] ?? '');
                $in['kind'] = $at === 'audio' ? 'voice' : ($at === 'image' ? 'image' : ($at === 'file' ? 'document' : ($at === 'video' ? 'video' : 'text')));
                if ($url !== '') $in = attach_url_media($acc, $in, $url, (string)($att['payload']['mime_type'] ?? ''), $in['kind']);
            }
        } elseif (!empty($mm['postback']['title'])) {
            $in['text'] = (string)$mm['postback']['title'];
        } elseif (!empty($mm['reaction'])) {
            continue;
        }
        if ($in['text'] === '' && empty($in['transcript']) && empty($in['media_rel'])) $in['text'] = '';
        $items[] = ['acc' => $acc, 'in' => $in];
    }
}

/* ------------------------------------------------------------------ answer Meta fast, then work */
http_response_code(200);
echo 'ok';
if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
elseif (function_exists('litespeed_finish_request')) { @litespeed_finish_request(); }
else { header('Connection: close'); header('Content-Length: 2'); @ob_end_flush(); @flush(); }
ignore_user_abort(true);
@set_time_limit(180);

foreach ($statuses as [$sbid, $ext, $state, $err]) {
    try {
        $map = ['sent' => 'sent', 'delivered' => 'delivered', 'read' => 'read', 'failed' => 'failed', 'deleted' => 'failed'];
        msg_set_status((int)$sbid, $ext, $map[$state] ?? 'sent', $err !== '' ? $err : null);
    } catch (Throwable $e) { /* status updates are best effort */ }
}

foreach ($items as $item) {
    $acc = $item['acc']; $in = $item['in'];
    $b = row('SELECT * FROM brokerages WHERE id=? AND active=1', [(int)$acc['brokerage_id']]);
    if (!$b) continue;
    try {
        handle_inbound($b, $acc, $in);
    } catch (Throwable $e) {
        log_event((int)$b['id'], 'error', 'Inbound handling crashed (' . $acc['channel'] . '): ' . $e->getMessage());
    }
}

$liveDrain = (int)cfg('live_drain_seconds', 25);
if ($liveDrain > 0 && $items) { try { drain_until($liveDrain); } catch (Throwable $e) { log_event(null, 'error', 'Live send failed: ' . $e->getMessage()); } }

if ($skipTypes) log_event(null, 'warn', 'Unsupported WhatsApp message type(s) received: ' . implode(', ', array_keys($skipTypes)));

/* ------------------------------------------------------------------ helpers */
function event_once(string $key, ?int $bid, string $kind): bool {
    $key = mb_substr($key, 0, 190);
    try {
        q('INSERT INTO webhook_events (brokerage_id, external_id, kind) VALUES (?,?,?)', [$bid, $key, $kind]);
        return true;
    } catch (Throwable $e) {
        return false;   // unique key: already handled
    }
}

/** Download a WhatsApp media object, store it, and fill transcript/description for the agent. */
function attach_wa_media(array $acc, array $in, string $mediaId, string $mime, string $name): array {
    if ($mediaId === '') return $in;
    $in['media_id'] = $mediaId;
    $in['mime'] = $mime;
    $dl = ch_download_media($acc, $mediaId);
    if (!$dl['ok']) { log_event((int)$acc['brokerage_id'], 'warn', 'Media download failed: ' . (string)$dl['error']); return $in; }
    $mime = $dl['mime'] ?: $mime;
    $in['mime'] = $mime;
    $rel = media_store((int)$acc['brokerage_id'], (string)$dl['bytes'], $mime, $name);
    $in['media_rel'] = $rel;
    $b = row('SELECT * FROM brokerages WHERE id=?', [(int)$acc['brokerage_id']]);
    if ($b && $rel) {
        if ($in['kind'] === 'voice') {
            $t = transcribe_voice($b, (string)$dl['bytes'], $mime, $name);
            if ($t) $in['transcript'] = $t;
        } elseif ($in['kind'] === 'image' && strlen((string)$dl['bytes']) <= 8 * 1024 * 1024) {
            $d = describe_image($b, (string)$dl['bytes'], $mime);
            if ($d) $in['transcript'] = $d;
        } elseif ($in['kind'] === 'document' && str_contains(strtolower($mime), 'pdf')) {
            require_once __DIR__ . '/lib/rag.php';
            try { $ex = extract_text($name, (string)$dl['bytes']); if (!empty($ex['text'])) $in['transcript'] = mb_substr((string)$ex['text'], 0, 4000); } catch (Throwable $e) {}
        }
    }
    return $in;
}

/** Instagram/Messenger attachments arrive as a CDN url. */
function attach_url_media(array $acc, array $in, string $url, string $mime, string $kind): array {
    $dl = http_download($url, [], 45);
    if (empty($dl['ok'])) { log_event((int)$acc['brokerage_id'], 'warn', 'IG media download failed: ' . (string)($dl['error'] ?? '')); return $in; }
    $mime = $mime ?: (string)($dl['mime'] ?? 'application/octet-stream');
    $in['mime'] = $mime;
    $name = $kind === 'voice' ? 'voice.mp4' : ($kind === 'image' ? 'image.jpg' : 'file.bin');
    $rel = media_store((int)$acc['brokerage_id'], (string)$dl['bytes'], $mime, $name);
    $in['media_rel'] = $rel;
    $b = row('SELECT * FROM brokerages WHERE id=?', [(int)$acc['brokerage_id']]);
    if ($b && $rel) {
        if ($kind === 'voice') {
            $t = transcribe_voice($b, (string)$dl['bytes'], $mime, $name);
            if ($t) $in['transcript'] = $t;
        } elseif ($kind === 'image' && strlen((string)$dl['bytes']) <= 8 * 1024 * 1024) {
            $d = describe_image($b, (string)$dl['bytes'], $mime);
            if ($d) $in['transcript'] = $d;
        }
    }
    return $in;
}
