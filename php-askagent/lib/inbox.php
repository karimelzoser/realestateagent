<?php
declare(strict_types=1);
/**
 * Conversations, messages, the 24h window and the paced outbox.
 * Everything here is scoped by brokerage_id: no function accepts a brokerage from the caller's data.
 */
require_once __DIR__ . '/team.php';
require_once __DIR__ . '/bootstrap.php';

/* ---------------- leads ---------------- */
function find_or_create_lead(int $bid, string $phone, ?string $name = null, ?string $consentSource = null, string $source = 'inbound'): array {
    $lead = row('SELECT * FROM leads WHERE brokerage_id=? AND phone=?', [$bid, $phone]);
    if (!$lead) {
        q('INSERT INTO leads (brokerage_id, phone, name, source, consent_at, consent_source, stage_key, status) VALUES (?,?,?,?,?,?,?,?)',
          [$bid, $phone, $name ? mb_substr($name, 0, 190) : null, mb_substr($source, 0, 60), $consentSource ? now() : null, $consentSource, 'new', 'new']);
        $lead = row('SELECT * FROM leads WHERE brokerage_id=? AND phone=?', [$bid, $phone]);
        if ($lead && in_array($source, ['whatsapp', 'instagram', 'messenger'], true)) { q('UPDATE leads SET speed_tracked=1 WHERE id=?', [(int)$lead['id']]); $lead['speed_tracked'] = 1; }
        if ($lead) activity($bid, (int)$lead['id'], null, 'lead_created', 'Lead created from ' . $source);
        if ($lead && $source !== 'import') { $rt = route_lead($bid, (int)$lead['id']); if ($rt) $lead['assigned_admin_id'] = $rt; }
        return $lead;
    }
    if ($name && !$lead['name']) { q('UPDATE leads SET name=? WHERE id=? AND brokerage_id=?', [mb_substr($name, 0, 190), $lead['id'], $bid]); $lead['name'] = $name; }
    if ($consentSource && !$lead['consent_at']) { q('UPDATE leads SET consent_at=NOW(), consent_source=? WHERE id=? AND brokerage_id=?', [$consentSource, $lead['id'], $bid]); }
    return row('SELECT * FROM leads WHERE id=? AND brokerage_id=?', [$lead['id'], $bid]);
}

function apply_lead_updates(int $bid, int $leadId, array $u): void {
    $allowed = ['name' => 's', 'email' => 's', 'budget_min' => 'i', 'budget_max' => 'i', 'payment_mode' => 's', 'down_payment' => 'i',
                'areas' => 's', 'unit_type' => 's', 'purpose' => 's', 'timeline' => 's', 'notes' => 's', 'source' => 's', 'stage_key' => 's'];
    $set = []; $vals = [];
    foreach ($allowed as $k => $type) {
        if (!array_key_exists($k, $u) || $u[$k] === null || $u[$k] === '') continue;
        $v = $u[$k];
        if (is_array($v)) $v = implode(', ', array_map('strval', $v));
        if ($type === 'i') { $v = (int)preg_replace('/[^0-9]/', '', (string)$v); if ($v <= 0) continue; }
        else $v = mb_substr((string)$v, 0, $k === 'notes' ? 1500 : 480);
        if ($k === 'payment_mode' && !in_array($v, ['cash', 'installments'], true)) continue;
        if ($k === 'purpose' && !in_array($v, ['live', 'invest'], true)) continue;
        if ($k === 'stage_key') {
            $ok = val('SELECT 1 FROM pipeline_stages WHERE brokerage_id=? AND stage_key=?', [$bid, $v]);
            if (!$ok) continue;
        }
        if ($k === 'notes') $set[] = "notes=SUBSTRING(TRIM(CONCAT(COALESCE(notes,''), CHAR(10), ?)), -3000)"; else $set[] = "$k=?";
        $vals[] = $v;
    }
    if (!$set) return;
    $vals[] = $leadId; $vals[] = $bid;
    q('UPDATE leads SET ' . implode(',', $set) . ' WHERE id=? AND brokerage_id=?', $vals);
}

/* ---------------- conversations ---------------- */
function conversation_for(int $bid, int $leadId, string $channel, string $threadId, ?int $accountId = null): array {
    $channel = in_array($channel, ['whatsapp', 'instagram', 'messenger'], true) ? $channel : 'whatsapp';
    $threadId = mb_substr($threadId, 0, 190);
    $c = row('SELECT * FROM conversations WHERE brokerage_id=? AND channel=? AND external_thread_id=?', [$bid, $channel, $threadId]);
    if ($c) {
        if ($accountId && !$c['channel_account_id']) q('UPDATE conversations SET channel_account_id=? WHERE id=? AND brokerage_id=?', [$accountId, $c['id'], $bid]);
        return $c;
    }
    q('INSERT INTO conversations (brokerage_id, lead_id, channel, channel_account_id, external_thread_id, mode) VALUES (?,?,?,?,?,?)',
      [$bid, $leadId, $channel, $accountId, $threadId, 'ai']);
    return row('SELECT * FROM conversations WHERE brokerage_id=? AND channel=? AND external_thread_id=?', [$bid, $channel, $threadId]);
}

function conv_get(int $bid, int $convId): ?array {
    $cv = row('SELECT c.*, l.name AS lead_name, l.phone, l.opted_out, l.budget_min, l.budget_max, l.stage_key, l.purpose, l.areas, l.unit_type,
                       l.payment_mode, l.down_payment, l.timeline, l.score, l.handoff_reason, l.assigned_admin_id AS lead_owner, l.email
                FROM conversations c JOIN leads l ON l.id=c.lead_id AND l.brokerage_id=c.brokerage_id
                WHERE c.id=? AND c.brokerage_id=?', [$convId, $bid]);
    if ($cv && ($ag = agent_scope_id()) && !empty($cv['lead_owner']) && (int)$cv['lead_owner'] !== $ag) return null;
    return $cv;
}

/** Inbox list. $f: mode (ai|human|paused), q, assigned ('me'), unread, channel, stage, label. */
function conv_list(int $bid, array $f = [], int $limit = 60): array {
    $sql = "SELECT c.id, c.channel, c.mode, c.unread_count, c.last_message_at, c.last_inbound_at, c.window_expires_at, c.priority, c.labels,
                   c.assigned_admin_id, l.id AS lead_id, l.name AS lead_name, l.phone, l.stage_key, l.opted_out, l.budget_max, l.score,
                   (SELECT m.body FROM messages m WHERE m.conversation_id=c.id AND m.brokerage_id=c.brokerage_id ORDER BY m.id DESC LIMIT 1) AS last_body,
                   (SELECT m.kind FROM messages m WHERE m.conversation_id=c.id AND m.brokerage_id=c.brokerage_id ORDER BY m.id DESC LIMIT 1) AS last_kind,
                   (SELECT m.direction FROM messages m WHERE m.conversation_id=c.id AND m.brokerage_id=c.brokerage_id ORDER BY m.id DESC LIMIT 1) AS last_dir
            FROM conversations c JOIN leads l ON l.id=c.lead_id AND l.brokerage_id=c.brokerage_id
            WHERE c.brokerage_id=?";
    $p = [$bid];
    if (!empty($f['mode']) && in_array($f['mode'], ['ai', 'human', 'paused'], true)) { $sql .= ' AND c.mode=?'; $p[] = $f['mode']; }
    if (!empty($f['channel'])) { $sql .= ' AND c.channel=?'; $p[] = $f['channel']; }
    if (!empty($f['stage'])) { $sql .= ' AND l.stage_key=?'; $p[] = $f['stage']; }
    if (!empty($f['unread'])) $sql .= ' AND c.unread_count>0';
    if (!empty($f['assigned'])) { $sql .= ' AND c.assigned_admin_id=?'; $p[] = (int)$f['assigned']; }
    if ($ag = agent_scope_id()) { $sql .= ' AND (l.assigned_admin_id IS NULL OR l.assigned_admin_id=?)'; $p[] = $ag; }
    if (!empty($f['q'])) {
        $sql .= ' AND (l.name LIKE ? OR l.phone LIKE ? OR c.external_thread_id LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], (string)$f['q']) . '%';
        array_push($p, $like, $like, $like);
    }
    $sql .= ' ORDER BY COALESCE(c.last_message_at, c.created_at) DESC LIMIT ' . max(1, min(200, $limit));
    return rows($sql, $p);
}

function conv_touch(int $bid, int $convId, string $dir, ?string $at = null): void {
    $at = $at ?: now();
    if ($dir === 'in') {
        q('UPDATE conversations SET last_message_at=?, last_inbound_at=?, unread_count=unread_count+1, window_expires_at=DATE_ADD(?, INTERVAL 24 HOUR) WHERE id=? AND brokerage_id=?', [$at, $at, $at, $convId, $bid]);
    } else {
        q('UPDATE conversations SET last_message_at=?, last_outbound_at=? WHERE id=? AND brokerage_id=?', [$at, $at, $convId, $bid]);
    }
}
function conv_mark_read(int $bid, int $convId, ?int $adminId = null): void {
    q('UPDATE conversations SET unread_count=0, last_read_at=NOW() WHERE id=? AND brokerage_id=?', [$convId, $bid]);
}
function conv_set_mode(int $bid, int $convId, string $mode, string $reason = '', ?int $adminId = null): void {
    if (!in_array($mode, ['ai', 'human', 'paused'], true)) return;
    q('UPDATE conversations SET mode=?, mode_reason=?, assigned_admin_id=COALESCE(?, assigned_admin_id) WHERE id=? AND brokerage_id=?',
      [$mode, mb_substr($reason, 0, 190), $mode === 'ai' ? null : $adminId, $convId, $bid]);
    $c = row('SELECT lead_id FROM conversations WHERE id=? AND brokerage_id=?', [$convId, $bid]);
    if ($c) q('UPDATE leads SET human_active=? WHERE id=? AND brokerage_id=?', [$mode === 'human' ? 1 : 0, (int)$c['lead_id'], $bid]);
    activity($bid, $c ? (int)$c['lead_id'] : null, $adminId, 'mode', 'Chat mode set to ' . $mode . ($reason ? ': ' . $reason : ''));
}
/** WhatsApp 24h customer service window. Other channels have no such limit. */
function window_open(array $conv): bool {
    if (($conv['channel'] ?? 'whatsapp') !== 'whatsapp') return true;
    $exp = dt($conv['window_expires_at'] ?? null);
    return $exp !== null && strtotime($exp) > time();
}

/* ---------------- messages ---------------- */
/** Adds a message. Returns [id, duplicate?]. Duplicate external_id (provider retry) returns the existing id. */
function msg_add(int $bid, array $conv, array $m): array {
    $dir = ($m['direction'] ?? 'in') === 'out' ? 'out' : 'in';
    $sender = in_array($m['sender'] ?? '', ['lead', 'agent', 'human', 'system'], true) ? $m['sender'] : ($dir === 'in' ? 'lead' : 'agent');
    $kind = in_array($m['kind'] ?? 'text', ['text', 'voice', 'image', 'document', 'video', 'location', 'template', 'reaction', 'system', 'sticker', 'audio'], true) ? $m['kind'] : 'text';
    $ext = $m['external_id'] ?? null;
    if ($ext) {
        $dup = row('SELECT id FROM messages WHERE brokerage_id=? AND external_id=?', [$bid, $ext]);
        if ($dup) return ['id' => (int)$dup['id'], 'duplicate' => true];
    }
    try {
        q('INSERT INTO messages (brokerage_id, lead_id, conversation_id, direction, sender, sender_admin_id, channel, kind, body, transcript, caption,
                                  media_id, media_mime, media_path, template_name, external_id, status, error, meta)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
          [$bid, (int)$conv['lead_id'], (int)$conv['id'], $dir, $sender, $m['sender_admin_id'] ?? null, $conv['channel'] ?? 'whatsapp', $kind,
           (string)($m['body'] ?? ''), $m['transcript'] ?? null, $m['caption'] ?? null, $m['media_id'] ?? null, $m['media_mime'] ?? null,
           $m['media_path'] ?? null, $m['template_name'] ?? null, $ext, $m['status'] ?? ($dir === 'in' ? 'received' : 'sent'),
           isset($m['error']) ? mb_substr((string)$m['error'], 0, 300) : null,
           isset($m['meta']) ? (is_string($m['meta']) ? $m['meta'] : json_encode($m['meta'], JSON_UNESCAPED_UNICODE)) : null]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000' && $ext) { $dup = row('SELECT id FROM messages WHERE brokerage_id=? AND external_id=?', [$bid, $ext]); if ($dup) return ['id' => (int)$dup['id'], 'duplicate' => true]; }
        throw $e;
    }
    $id = (int)db()->lastInsertId();
    conv_touch($bid, (int)$conv['id'], $dir);
    if ($dir === 'in') q('UPDATE leads SET last_inbound_at=NOW(), followups_sent=0 WHERE id=? AND brokerage_id=?', [(int)$conv['lead_id'], $bid]);
    elseif (($m['status'] ?? 'sent') !== 'failed') q('UPDATE leads SET last_outbound_at=NOW() WHERE id=? AND brokerage_id=?', [(int)$conv['lead_id'], $bid]);
    return ['id' => $id, 'duplicate' => false];
}

function msg_list(int $bid, int $convId, int $afterId = 0, int $limit = 60, int $beforeId = 0): array {
    $sql = 'SELECT * FROM messages WHERE brokerage_id=? AND conversation_id=?';
    $p = [$bid, $convId];
    if ($afterId > 0) { $sql .= ' AND id>?'; $p[] = $afterId; $sql .= ' ORDER BY id ASC LIMIT ' . max(1, min(200, $limit)); }
    elseif ($beforeId > 0) { $sql .= ' AND id<?'; $p[] = $beforeId; $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)); }
    else $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit));
    $r = rows($sql, $p);
    if ($afterId <= 0) $r = array_reverse($r);
    return $r;
}

function msg_set_status(int $bid, ?string $externalId, string $status, ?string $error = null): void {
    if (!$externalId) return;
    $m = row('SELECT id, conversation_id FROM messages WHERE brokerage_id=? AND external_id=?', [$bid, $externalId]);
    if (!$m) return;
    q('UPDATE messages SET status=?, error=COALESCE(?, error) WHERE id=? AND brokerage_id=?', [$status, $error ? mb_substr($error, 0, 300) : null, (int)$m['id'], $bid]);
}

/** Last N messages as chat turns for the model, with media rendered as readable text. */
function history_messages(int $bid, int $convId, int $limit = 18): array {
    $r = rows('SELECT direction, sender, kind, body, transcript, caption FROM (
                  SELECT id, direction, sender, kind, body, transcript, caption FROM messages
                  WHERE brokerage_id=? AND conversation_id=? AND kind<>"reaction" AND kind<>"system" ORDER BY id DESC LIMIT ' . (int)$limit . '
                ) t ORDER BY id ASC', [$bid, $convId]);
    $out = [];
    foreach ($r as $m) {
        $text = $m['body'];
        if ($m['kind'] === 'voice') $text = '[voice note] ' . ($m['transcript'] ?: '(not transcribed)');
        elseif (in_array($m['kind'], ['image', 'sticker'], true)) $text = '[image' . ($m['transcript'] ? ' - what it shows: ' . $m['transcript'] : ' - could not be analysed') . '] ' . trim((string)($m['caption'] ?? ''));
        elseif ($m['kind'] === 'document') $text = '[document] ' . $m['body'];
        if ($m['sender'] === 'human' && $m['direction'] === 'out') $text = '[consultant] ' . $text;
        if (trim((string)$text) === '') continue;
        $out[] = ['role' => $m['direction'] === 'in' ? 'user' : 'assistant', 'content' => mb_substr($text, 0, 2000)];
    }
    return $out;
}

/* ---------------- outbox: paced, retried, drained by cron ---------------- */
function outbox_enqueue(int $bid, array $conv, string $kind, array $payload, int $delaySec = 0, ?int $messageId = null): int {
    $when = date('Y-m-d H:i:s', time() + max(0, $delaySec));
    q('INSERT INTO outbox (brokerage_id, conversation_id, lead_id, channel, account_id, kind, payload, send_after, message_id)
       VALUES (?,?,?,?,?,?,?,?,?)',
      [$bid, (int)$conv['id'], (int)$conv['lead_id'], $conv['channel'] ?? 'whatsapp', $conv['channel_account_id'] ?? null, $kind,
       json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $when, $messageId]);
    return (int)db()->lastInsertId();
}

/** Seconds of "human" pause before a bubble: depends on length and the brokerage pacing setting. */
function pacing_delay(array $b, string $text, int $bubbleIndex): int {
    if (($b['reply_speed'] ?? 'human') === 'instant') return $bubbleIndex * 1;
    $len = mb_strlen($text);
    $base = 2 + (int)min(6, $len / 45);        // 2s for a short line, up to 8s for a long one
    return $bubbleIndex === 0 ? min(3, $base) : $base;
}

function outbox_due(int $limit = 20): array {
    return rows("SELECT * FROM outbox WHERE state='queued' AND send_after<=NOW() ORDER BY send_after, id LIMIT " . max(1, min(50, $limit)));
}
function outbox_claim(int $id): bool {
    $st = q("UPDATE outbox SET state='sending', attempts=attempts+1 WHERE id=? AND state='queued'", [$id]);
    return $st->rowCount() === 1;
}
function outbox_finish(int $id, bool $ok, ?string $externalId, ?string $error, ?int $messageId = null): void {
    q('UPDATE outbox SET state=?, external_id=?, last_error=?, message_id=COALESCE(?, message_id) WHERE id=?',
      [$ok ? 'sent' : 'failed', $externalId, $error ? mb_substr($error, 0, 300) : null, $messageId, $id]);
}

/** Queue an AI or human reply as one or more paced bubbles. */
function queue_reply(int $bid, array $b, array $conv, array $bubbles, string $sender = 'agent', ?int $adminId = null, ?string $templateName = null, array $meta = []): array {
    $ids = [];
    $t = 0;
    foreach ($bubbles as $i => $text) {
        $text = trim((string)$text);
        if ($text === '') continue;
        $mid = msg_add($bid, $conv, ['direction' => 'out', 'sender' => $sender, 'sender_admin_id' => $adminId, 'kind' => $templateName ? 'template' : 'text',
                                     'body' => $text, 'template_name' => $templateName, 'status' => 'queued', 'meta' => $i === 0 ? $meta : null]);
        $delay = $t + ($i === 0 ? 0 : pacing_delay($b, $text, $i));
        $t = $delay;
        $ids[] = outbox_enqueue($bid, $conv, $templateName ? 'template' : 'text', ['text' => $text, 'template' => $templateName], $delay, $mid['id']);
    }
    return $ids;
}

function unread_total(int $bid, ?int $adminId = null): int {
    return (int)val('SELECT COALESCE(SUM(unread_count),0) FROM conversations WHERE brokerage_id=?' . ($adminId ? ' AND assigned_admin_id=?' : ''),
                    $adminId ? [$bid, $adminId] : [$bid], 0);
}
