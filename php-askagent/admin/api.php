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

    if ($action === 'ai_test') {
        require_once __DIR__ . '/../lib/aicontrol.php';
        $hist = [];
        foreach ((array)($in['history'] ?? []) as $h) {
            $role = ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $c = mb_substr(trim((string)($h['content'] ?? '')), 0, 2000);
            if ($c !== '') $hist[] = ['role' => $role, 'content' => $c];
        }
        $hist = array_slice($hist, -18);
        $text = mb_substr(trim((string)($in['text'] ?? '')), 0, 2000);
        if ($text === '') jout(['ok' => false, 'error' => 'Write a message first.'], 400);
        $hist[] = ['role' => 'user', 'content' => $text];
        $tb = $b;
        $mdl = trim((string)($in['model'] ?? ''));
        if ($mdl !== '' && preg_match('/^[A-Za-z0-9._:-]{2,60}$/', $mdl)) $tb['chat_model'] = $mdl;
        $lead = ['id' => 0, 'brokerage_id' => $bid, 'name' => mb_substr(trim((string)($in['name'] ?? '')), 0, 80) ?: null, 'phone' => '201000000000', 'purpose' => null, 'areas' => null,
                 'unit_type' => null, 'budget_min' => null, 'budget_max' => null, 'payment_mode' => null, 'down_payment' => null, 'timeline' => null,
                 'stage_key' => 'new', 'status' => 'new', 'opted_out' => 0, 'human_active' => 0];
        $nAgent = 0; foreach ($hist as $h) if ($h['role'] === 'assistant') $nAgent++;
        $conv = ['id' => 0, 'lead_id' => 0, 'channel' => 'whatsapp', 'mode' => 'ai', '_agent_msgs' => $nAgent];
        $res = run_agent($tb, $lead, $conv, $hist, null, ['dry' => true]);
        if (!$res['ok']) jout(['ok' => false, 'error' => brokerage_openai_key($tb) ? 'The model call failed. See the Runs tab and Diagnostics.' : 'No OpenAI key is saved for this brokerage (Settings, AI).'], 200);
        $bubbles = dedupe_bubbles($res['bubbles'], array_map(fn($h) => ['direction' => $h['role'] === 'assistant' ? 'out' : 'in', 'body' => $h['content']], $hist), max(1, min(5, (int)$b['max_bubbles'])));
        $delays = []; $t = 0;
        foreach ($bubbles as $i => $bt) { $t += $i === 0 ? 0 : pacing_delay($b, $bt, $i); $delays[] = $t; }
        $calls = [];
        foreach (($res['state']['calls'] ?? []) as $c) $calls[] = ['tool' => $c['tool'], 'args' => $c['args'], 'result' => $c['result'], 'mode' => tool_mode($b, $c['tool'])];
        jout(['ok' => true, 'bubbles' => $bubbles, 'delays' => $delays, 'intent' => $res['intent'], 'calls' => $calls, 'would' => $res['state']['would'] ?? [],
              'facts' => $res['facts'] ?? [], 'stage' => $res['stage'] ?? '', 'handoff' => $res['state']['handoff'] ?? $res['handoff'] ?? null, 'opt_out' => !empty($res['state']['opt_out']),
              'sends' => $res['state']['sends'] ?? [], 'model' => $tb['chat_model'], 'tokens_in' => $res['meta']['tokens_in'] ?? 0, 'tokens_out' => $res['meta']['tokens_out'] ?? 0,
              'latency_ms' => $res['meta']['latency_ms'] ?? 0, 'reply_mode' => tool_mode($b, '_replies')]);
    }

    if ($action === 'eval_start') {
        require_once __DIR__ . '/../lib/eval.php';
        $mdl = trim((string)($in['model'] ?? ''));
        if ($mdl !== '' && !preg_match('/^[A-Za-z0-9._:-]{2,60}$/', $mdl)) jout(['ok' => false, 'error' => 'Model name looks wrong.'], 400);
        $jm = trim((string)($in['judge'] ?? ''));
        if ($jm !== '' && !preg_match('/^[A-Za-z0-9._:-]{2,60}$/', $jm)) jout(['ok' => false, 'error' => 'Judge model name looks wrong.'], 400);
        if (!brokerage_openai_key($b)) jout(['ok' => false, 'error' => 'No OpenAI key is saved for this brokerage (Settings, AI).'], 200);
        $qs = eval_questions();
        $run = eval_start($bid, $mdl !== '' ? $mdl : model_for($b, 'chat'), $jm);
        jout(['ok' => true, 'run' => $run, 'ids' => array_column($qs, 'id')]);
    }
    if ($action === 'eval_item') {
        require_once __DIR__ . '/../lib/eval.php';
        $run = (int)($in['run'] ?? 0);
        $er = row('SELECT * FROM eval_runs WHERE id=? AND brokerage_id=?', [$run, $bid]);
        if (!$er) jout(['ok' => false, 'error' => 'run not found'], 404);
        $item = null;
        foreach (eval_questions() as $qq) if ($qq['id'] === (string)($in['id'] ?? '')) { $item = $qq; break; }
        if (!$item) jout(['ok' => false, 'error' => 'question not found'], 404);
        @set_time_limit(120);
        $r = eval_run_item($b, $item, (string)$er['model']);
        $js = ($r['ok'] && $er['judge'] !== '') ? eval_judge($b, (string)$er['judge'], $item, $r['answer']) : null;
        eval_record($run, $item, $r, $js);
        jout(['ok' => true, 'pass' => (int)$r['pass'], 'notes' => $r['notes']]);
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
