<?php
declare(strict_types=1);
/**
 * Lead intake (webhook, Google Sheets script, forms) and the "first reply in 60 seconds" measurement.
 * First contact is sent automatically only when ALL of these hold: the brokerage switched it on, the lead came with a consent
 * source, WhatsApp is connected, an approved template exists, it is not quiet hours. Otherwise the lead is just saved.
 */
require_once __DIR__ . '/channels.php';

function intake_lead(array $b, array $in): array {
    $bid = (int)$b['id'];
    $phone = normalize_phone((string)($in['phone'] ?? ''));
    if (strlen($phone) < 8 || strlen($phone) > 15) return ['ok' => false, 'error' => 'valid phone required', 'code' => 400];
    $consent = trim((string)($in['consent_source'] ?? ''));
    $existed = (bool)row('SELECT id FROM leads WHERE brokerage_id=? AND phone=?', [$bid, $phone]);
    $src = preg_replace('/[^A-Za-z0-9 _.:-]/', '', (string)($in['source'] ?? 'intake')) ?: 'intake';
    $lead = find_or_create_lead($bid, $phone, ($in['name'] ?? null) ?: null, $consent !== '' ? mb_substr($consent, 0, 190) : null, mb_substr($src, 0, 60));
    $lid = (int)$lead['id'];
    if (is_array($in['lead_updates'] ?? null)) apply_lead_updates($bid, $lid, $in['lead_updates']);
    if (!empty($in['email']) && empty($lead['email'])) apply_lead_updates($bid, $lid, ['email' => (string)$in['email']]);
    $bits = [];
    foreach (['project' => 'Interested in', 'campaign' => 'Campaign', 'message' => 'Message'] as $k => $lbl) {
        $v = trim((string)($in[$k] ?? ''));
        if ($v !== '') $bits[] = $lbl . ': ' . mb_substr($v, 0, 300);
    }
    if ($bits && !$existed) apply_lead_updates($bid, $lid, ['notes' => implode(' | ', $bits)]);
    if ($bits) activity($bid, $lid, null, 'intake', mb_substr(implode(' | ', $bits), 0, 480));
    $out = ['ok' => true, 'lead_id' => $lid, 'created' => !$existed, 'has_consent_record' => $consent !== '' || (bool)$lead['consent_at'], 'first_contact' => 'not_requested'];
    if (empty($b['intake_auto_contact'])) { $out['first_contact'] = 'off (turn on in Settings > Lead intake)'; return $out; }
    $out['first_contact'] = intake_first_contact($b, $lead, trim((string)($in['project'] ?? '')), $consent !== '');
    return $out;
}

/** Sends the approved first-contact template right now. Returns "sent", "queued" or "skipped: reason". */
function intake_first_contact(array $b, array $lead, string $project, bool $hasConsentNow): string {
    $bid = (int)$b['id']; $lid = (int)$lead['id'];
    if (!$hasConsentNow && empty($lead['consent_at'])) return 'skipped: no consent source';
    if (!empty($lead['opted_out'])) return 'skipped: opted out';
    if (!empty($lead['last_outbound_at']) || (int)val("SELECT COUNT(*) FROM messages WHERE brokerage_id=? AND lead_id=? AND direction='out'", [$bid, $lid], 0) > 0) return 'skipped: already contacted';
    $acc = channel_account($bid, 'whatsapp');
    if (!$acc) return 'skipped: WhatsApp not connected';
    if (in_quiet_hours($b)) return 'skipped: quiet hours (' . (int)$b['quiet_from'] . ':00 to ' . (int)$b['quiet_to'] . ':00)';
    $tpl = row("SELECT * FROM templates WHERE brokerage_id=? AND channel='whatsapp' AND status='approved' AND use_for IN ('reopen','any') ORDER BY (use_for='reopen') DESC, (language=?) DESC, id LIMIT 1", [$bid, (string)$b['language_default']]);
    if (!$tpl) return 'skipped: no approved first-contact template';
    $conv = conversation_for($bid, $lid, 'whatsapp', (string)$lead['phone'], (int)$acc['id']);
    $vars = [$lead['name'] ?: ($b['language_default'] === 'en' ? 'there' : 'بيك'), (string)$b['agent_name']];
    q('UPDATE leads SET speed_tracked=1 WHERE id=? AND brokerage_id=?', [$lid, $bid]);
    $m = msg_add($bid, $conv, ['direction' => 'out', 'sender' => 'agent', 'kind' => 'template', 'body' => render_template((string)$tpl['body'], $vars),
        'template_name' => $tpl['name'], 'status' => 'queued', 'meta' => ['first_contact' => true]]);
    outbox_enqueue($bid, $conv, 'template', ['template' => $tpl['name'], 'vars' => $vars], 0, $m['id']);
    activity($bid, $lid, null, 'first_contact', 'First-contact template queued: ' . $tpl['name']);
    $r = drain_outbox(5);
    return $r['sent'] > 0 ? 'sent' : 'queued';
}

/** First-reply speed for leads that were meant to get an instant answer (they wrote in, or were intake leads contacted automatically). */
function speed_stats(int $bid, int $days = 7): array {
    $rows = rows("SELECT first_reply_secs s, created_at FROM leads WHERE brokerage_id=? AND speed_tracked=1 AND created_at >= DATE_SUB(NOW(), INTERVAL " . max(1, $days) . " DAY)", [$bid]);
    $secs = []; $waiting = 0;
    foreach ($rows as $r) {
        if ($r['s'] !== null) $secs[] = (int)$r['s'];
        elseif (strtotime((string)$r['created_at']) < time() - 60) $waiting++;
    }
    sort($secs);
    $n = count($secs);
    $pct = fn(float $p) => $n ? $secs[(int)min($n - 1, floor($p * ($n - 1) + 0.5))] : null;
    $within = count(array_filter($secs, fn($s) => $s <= 60));
    $total = count($rows);
    return ['tracked' => $total, 'answered' => $n, 'unanswered_over_60s' => $waiting, 'median' => $pct(0.5), 'p90' => $pct(0.9),
            'within60' => $within, 'within60_pct' => ($n + $waiting) > 0 ? (int)round(100 * $within / ($n + $waiting)) : null];
}
