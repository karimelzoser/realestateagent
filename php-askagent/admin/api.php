<?php
declare(strict_types=1);
/** Small JSON endpoints for the admin screens (polling, sending, drag/drop, notes). */
require_once __DIR__ . '/../lib/pipeline.php';

admin_boot();
header('Content-Type: application/json; charset=utf-8');

function jout(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
if (!admin_exists()) jout(['ok' => false, 'error' => 'not installed'], 400);
if (empty($_SESSION['admin'])) jout(['ok' => false, 'error' => 'not logged in'], 401);
$b = cur_brokerage();
if (!$b) jout(['ok' => false, 'error' => 'no brokerage'], 400);
$bid = (int)$b['id'];
$action = (string)($_GET['action'] ?? '');
$in = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = (string)file_get_contents('php://input');
    $in = json_decode($raw, true) ?: [];
    if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($in['csrf'] ?? ''))) jout(['ok' => false, 'error' => t('csrf')], 400);
}
$me = admin_user();

try {
    if ($action === 'poll') {
        $convId = (int)($_GET['conv'] ?? 0);
        $after = (int)($_GET['after'] ?? 0);
        $conv = conv_get($bid, $convId);
        if (!$conv) jout(['ok' => false, 'error' => 'not found'], 404);
        $msgs = msg_list($bid, $convId, $after, 40);
        $html = [];
        foreach ($msgs as $m) { if ((int)$m['id'] <= $after) continue; $html[] = msg_bubble_html($m, $conv, $me); }
        $statuses = [];
        foreach (rows('SELECT id, status, created_at FROM messages WHERE brokerage_id=? AND conversation_id=? AND direction="out" ORDER BY id DESC LIMIT 25', [$bid, $convId]) as $m) {
            $statuses[] = ['id' => (int)$m['id'], 'html' => h(date('H:i', strtotime((string)$m['created_at']))) . status_icon((string)$m['status'])];
        }
        jout(['ok' => true, 'messages' => $html, 'last_id' => $msgs ? (int)end($msgs)['id'] : $after,
              'statuses' => $statuses, 'window_open' => window_open($conv),
              'can_template' => (bool)val('SELECT 1 FROM templates WHERE brokerage_id=? AND status="approved" LIMIT 1', [$bid]),
              'unread_total' => unread_total($bid), 'typing' => false]);
    }

    if ($action === 'summary') {
        $s = dashboard_stats($bid);
        jout(['ok' => true, 'values' => [
            'open_chats' => $s['open_chats'], 'new_leads_today' => $s['new_leads_today'], 'ai_today' => $s['ai_today'],
            'handoffs' => $s['handoffs'], 'viewings' => $s['viewings'], 'unread' => $s['unread'],
        ]]);
    }

    if ($action === 'send') {
        $conv = conv_get($bid, (int)($in['conv'] ?? 0));
        if (!$conv) jout(['ok' => false, 'error' => 'not found'], 404);
        $text = trim((string)($in['text'] ?? ''));
        $tplId = (int)($in['template_id'] ?? 0);
        if ($text === '' && !$tplId) jout(['ok' => false, 'error' => 'empty message'], 400);
        if ($conv['opted_out']) jout(['ok' => false, 'error' => 'This lead opted out.'], 400);
        $notice = '';
        if (!window_open($conv) && $conv['channel'] === 'whatsapp') {
            $tpl = $tplId ? row('SELECT * FROM templates WHERE id=? AND brokerage_id=? AND status="approved"', [$tplId, $bid])
                          : row('SELECT * FROM templates WHERE brokerage_id=? AND channel="whatsapp" AND status="approved" ORDER BY id LIMIT 1', [$bid]);
            if (!$tpl) jout(['ok' => false, 'error' => t('out_of_window')], 400);
            $vars = [$conv['lead_name'] ?: $conv['phone'], (string)$b['agent_name']];
            $m = msg_add($bid, $conv, ['direction' => 'out', 'sender' => 'human', 'sender_admin_id' => (int)$me['id'], 'kind' => 'template',
                'body' => render_template((string)$tpl['body'], $vars), 'template_name' => $tpl['name'], 'status' => 'queued']);
            outbox_enqueue($bid, $conv, 'template', ['template' => $tpl['name'], 'vars' => $vars], 0, $m['id']);
            conv_set_mode($bid, (int)$conv['id'], 'human', 'Template sent from CRM', (int)$me['id']);
            activity($bid, (int)$conv['lead_id'], (int)$me['id'], 'message', 'Template sent: ' . $tpl['name']);
            jout(['ok' => true, 'message_html' => msg_bubble_html(row('SELECT * FROM messages WHERE id=?', [$m['id']]), $conv, $me),
                  'last_id' => (int)$m['id'], 'notice' => 'Template queued (outside the 24h window)']);
        }
        $m = msg_add($bid, $conv, ['direction' => 'out', 'sender' => 'human', 'sender_admin_id' => (int)$me['id'], 'kind' => 'text', 'body' => mb_substr($text, 0, 4000), 'status' => 'queued']);
        outbox_enqueue($bid, $conv, 'text', ['text' => mb_substr($text, 0, 4000)], 0, $m['id']);
        if ($conv['mode'] === 'ai') conv_set_mode($bid, (int)$conv['id'], 'human', 'Consultant replied', (int)$me['id']);
        activity($bid, (int)$conv['lead_id'], (int)$me['id'], 'message', 'Consultant replied');
        jout(['ok' => true, 'message_html' => msg_bubble_html(row('SELECT * FROM messages WHERE id=?', [$m['id']]), $conv, $me), 'last_id' => (int)$m['id'], 'notice' => 'Queued, sending now']);
    }

    if ($action === 'mode') {
        $conv = conv_get($bid, (int)($in['conv'] ?? 0));
        if (!$conv) jout(['ok' => false, 'error' => 'not found'], 404);
        $mode = (string)($in['mode'] ?? '');
        if (!in_array($mode, ['ai', 'human', 'paused'], true)) jout(['ok' => false, 'error' => 'bad mode'], 400);
        conv_set_mode($bid, (int)$conv['id'], $mode, 'Changed by ' . ($me['display_name'] ?: $me['username']), (int)$me['id']);
        jout(['ok' => true, 'mode' => $mode]);
    }

    if ($action === 'assign') {
        $conv = conv_get($bid, (int)($in['conv'] ?? 0));
        if (!$conv) jout(['ok' => false, 'error' => 'not found'], 404);
        $admin = (int)($in['admin'] ?? 0);
        if ($admin && !val('SELECT 1 FROM admins WHERE id=?', [$admin])) jout(['ok' => false, 'error' => 'unknown admin'], 400);
        q('UPDATE conversations SET assigned_admin_id=? WHERE id=? AND brokerage_id=?', [$admin ?: null, (int)$conv['id'], $bid]);
        jout(['ok' => true]);
    }

    if ($action === 'stage') {
        $ok = move_lead($bid, (int)($in['lead'] ?? 0), (string)($in['stage'] ?? ''), (int)$me['id']);
        jout(['ok' => $ok, 'error' => $ok ? null : 'unknown lead or stage']);
    }

    if ($action === 'note') {
        $leadId = (int)($in['lead'] ?? 0);
        if (!lead_get($bid, $leadId)) jout(['ok' => false, 'error' => 'not found'], 404);
        $text = trim((string)($in['text'] ?? ''));
        if ($text === '') jout(['ok' => false, 'error' => 'empty'], 400);
        apply_lead_updates($bid, $leadId, ['notes' => $text]);
        activity($bid, $leadId, (int)$me['id'], 'note', $text);
        jout(['ok' => true]);
    }

    if ($action === 'fact') {
        $leadId = (int)($in['lead'] ?? 0);
        if (!lead_get($bid, $leadId)) jout(['ok' => false, 'error' => 'not found'], 404);
        $k = (string)($in['k'] ?? ''); $v = trim((string)($in['v'] ?? ''));
        if ($k === '' || $v === '') jout(['ok' => false, 'error' => 'empty'], 400);
        fact_set($bid, $leadId, $k, $v, 'admin', 100);
        jout(['ok' => true]);
    }

    if ($action === 'viewing') {
        $leadId = (int)($in['lead'] ?? 0);
        if (!lead_get($bid, $leadId)) jout(['ok' => false, 'error' => 'not found'], 404);
        $when = (string)($in['when'] ?? '');
        $ts = strtotime($when);
        if (!$ts) jout(['ok' => false, 'error' => 'bad date'], 400);
        q('INSERT INTO viewings (brokerage_id, lead_id, scheduled_at, status, notes) VALUES (?,?,?,?,?)', [$bid, $leadId, date('Y-m-d H:i:s', $ts), 'confirmed', mb_substr((string)($in['notes'] ?? ''), 0, 500)]);
        activity($bid, $leadId, (int)$me['id'], 'viewing', 'Viewing booked for ' . date('j M H:i', $ts));
        jout(['ok' => true]);
    }

    if ($action === 'markread') {
        conv_mark_read($bid, (int)($in['conv'] ?? 0));
        jout(['ok' => true]);
    }

    jout(['ok' => false, 'error' => 'unknown action'], 404);
} catch (Throwable $e) {
    log_event($bid, 'error', 'admin api: ' . $e->getMessage());
    jout(['ok' => false, 'error' => 'server error'], 500);
}
