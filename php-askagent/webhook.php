<?php
declare(strict_types=1);
/**
 * Meta WhatsApp Cloud API webhook. Point Meta (or the optional n8n relay) at https://YOURDOMAIN/askagent/webhook.php
 * One URL serves every brokerage: the brokerage is found from the phone_number_id inside the payload,
 * and the payload signature is checked with that brokerage's own app secret.
 */
require __DIR__ . '/lib/agent.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Meta verification handshake: match the verify token against a brokerage.
    $mode = $_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '';
    $tok = (string)($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '');
    $ch = (string)($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '');
    if (!rate_hit('whverify:' . client_ip(), 30, 600)) { http_response_code(429); exit('slow down'); }
    if ($mode === 'subscribe' && $tok !== '' && row('SELECT id FROM brokerages WHERE wa_verify_token=? AND active=1', [$tok])) { echo $ch; exit; }
    http_response_code(403); exit('forbidden');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 1_000_000) { http_response_code(413); exit; }
$j = json_decode($raw, true);
$pid = is_array($j) ? ($j['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? null) : null;
if (!is_string($pid) || $pid === '') { http_response_code(400); exit('bad payload'); }
$b = row('SELECT * FROM brokerages WHERE wa_phone_number_id=? AND active=1', [$pid]);
if (!$b) { http_response_code(404); exit('unknown number'); }
$secret = dec_secret($b['wa_app_secret_enc'] ?? null);
$sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if (!$secret) { log_event((int)$b['id'], 'error', 'Webhook rejected: no app secret saved, so the signature cannot be checked.'); http_response_code(401); exit('app secret not configured'); }
$expected = 'sha256=' . hash_hmac('sha256', $raw, $secret);
if ($sig === '' || !hash_equals($expected, $sig)) { log_event((int)$b['id'], 'warn', 'Webhook rejected: bad signature from ' . client_ip()); http_response_code(401); exit('bad signature'); }

// Collect messages first, answer Meta immediately, then do the slow work.
$todo = [];
foreach (($j['entry'] ?? []) as $e) foreach (($e['changes'] ?? []) as $c) {
    $v = $c['value'] ?? [];
    if (($v['metadata']['phone_number_id'] ?? '') !== $pid) continue;           // never process another number's events with this brokerage
    $names = [];
    foreach (($v['contacts'] ?? []) as $ct) $names[$ct['wa_id'] ?? ''] = $ct['profile']['name'] ?? null;
    foreach (($v['messages'] ?? []) as $m) {
        $type = $m['type'] ?? '';
        if ($type === 'text') $text = (string)($m['text']['body'] ?? '');
        elseif ($type === 'button') $text = (string)($m['button']['text'] ?? '');
        elseif ($type === 'interactive') $text = (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '');
        else $text = '[the lead sent a ' . $type . ' message that the assistant cannot read; ask them to type it]';
        $todo[] = [(string)($m['from'] ?? ''), $names[$m['from'] ?? ''] ?? null, $text, (string)($m['id'] ?? '')];
    }
}
http_response_code(200);
if (function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request')) {
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); else litespeed_finish_request();
} else { header('Connection: close'); header('Content-Length: 2'); echo 'ok'; @ob_end_flush(); @flush(); }
ignore_user_abort(true);
set_time_limit(120);
foreach ($todo as [$from, $name, $text, $wid]) {
    try { handle_inbound($b, $from, $name, $text, $wid !== '' ? $wid : null); }
    catch (Throwable $e) { log_event((int)$b['id'], 'error', 'Inbound handling crashed: ' . $e->getMessage()); }
}
