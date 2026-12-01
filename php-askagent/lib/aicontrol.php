<?php
declare(strict_types=1);
/**
 * Owner controls over what the assistant may do: per-action switches (on / ask first / off), the approval queue,
 * and the run log. Every decision here is made by the server, never by the model.
 */
require_once __DIR__ . '/inbox.php';

/** key => [label, plain description, allowed modes, default mode]. Locked actions are always on. */
function action_defs(): array {
    return [
        'search_inventory' => ['Look up units and prices', 'Reads your catalog. Always on: without it the assistant would guess prices.', ['on'], 'on'],
        'get_payment_plans' => ['Read payment plans', 'Reads your plans. Always on.', ['on'], 'on'],
        'search_knowledge' => ['Search knowledge files', 'Reads your documents. Always on.', ['on'], 'on'],
        'request_handoff' => ['Hand over to a human', 'Stops the AI and alerts the consultant. Always on, for safety.', ['on'], 'on'],
        'opt_out' => ['Stop messaging someone who asked', 'Always on, for safety.', ['on'], 'on'],
        'save_lead_facts' => ['Save what the lead tells it', 'Budget, area, timeline and similar facts on the lead card.', ['on', 'off'], 'on'],
        'set_stage' => ['Move the lead in the pipeline', 'Changes the stage on the board.', ['on', 'off'], 'on'],
        'send_location' => ['Send a project location link', 'Sends the saved map link to the lead.', ['on', 'ask', 'off'], 'on'],
        'send_brochure' => ['Send a project brochure link', 'Sends the saved brochure link to the lead.', ['on', 'ask', 'off'], 'on'],
        'book_viewing' => ['Record a viewing request', 'Saves a viewing for a consultant to confirm and alerts them.', ['on', 'ask', 'off'], 'on'],
        '_replies' => ['Every reply to the lead', '"Ask first" holds each AI reply until you approve it. The lead waits, so use it for testing or high-value chats.', ['on', 'ask'], 'on'],
    ];
}
function action_modes(array $b): array {
    $saved = json_decode((string)($b['action_modes'] ?? ''), true);
    $out = [];
    foreach (action_defs() as $k => [$l, $d, $allowed, $def]) {
        $m = is_array($saved) && isset($saved[$k]) ? (string)$saved[$k] : $def;
        $out[$k] = in_array($m, $allowed, true) ? $m : $def;
    }
    return $out;
}
function tool_mode(array $b, string $tool): string { return action_modes($b)[$tool] ?? 'on'; }

function pending_add(array $b, array $conv, string $kind, array $payload, string $note = ''): int {
    q('INSERT INTO pending_actions (brokerage_id, conversation_id, lead_id, kind, payload, note) VALUES (?,?,?,?,?,?)',
      [(int)$b['id'], (int)$conv['id'], (int)$conv['lead_id'], $kind, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), mb_substr($note, 0, 300) ?: null]);
    $id = (int)db()->lastInsertId();
    activity((int)$b['id'], (int)$conv['lead_id'], null, 'approval', 'Waiting for approval: ' . $kind);
    return $id;
}

/** Approve or reject one pending action. Returns [ok, message]. */
function pending_decide(array $b, int $id, bool $approve, int $adminId): array {
    $bid = (int)$b['id'];
    $p = row('SELECT * FROM pending_actions WHERE id=? AND brokerage_id=?', [$id, $bid]);
    if (!$p || $p['status'] !== 'pending') return [false, 'Already decided or not found.'];
    $msg = 'Rejected.';
    if ($approve) {
        $conv = conv_get($bid, (int)$p['conversation_id']);
        $pl = json_decode((string)$p['payload'], true) ?: [];
        if (!$conv) { $msg = 'Conversation not found.'; $approve = false; }
        elseif ($conv['opted_out'] ?? false) { $msg = 'The lead opted out, nothing was sent.'; $approve = false; }
        elseif ($p['kind'] === 'reply') {
            if (($conv['mode'] ?? '') !== 'ai') { $msg = 'A human already took over this chat, so the held reply was dropped.'; $approve = false; }
            elseif (($conv['channel'] ?? 'whatsapp') === 'whatsapp' && !window_open($conv)) { $msg = 'The 24-hour WhatsApp window is closed, so a free reply cannot be sent. Use a template from the Inbox.'; $approve = false; }
            else { queue_reply($bid, $b, $conv, array_map('strval', $pl['bubbles'] ?? []), 'agent', null, null, ['intent' => $pl['intent'] ?? null, 'approved_by' => $adminId]); $msg = 'Approved. The reply is being sent.'; }
        } elseif (in_array($p['kind'], ['send_location', 'send_brochure'], true)) {
            if (($conv['channel'] ?? 'whatsapp') === 'whatsapp' && !window_open($conv)) { $msg = 'The 24-hour WhatsApp window is closed, so the link was not sent.'; $approve = false; }
            else {
                $text = (string)($pl['text'] ?? '');
                $m = msg_add($bid, $conv, ['direction' => 'out', 'sender' => 'agent', 'kind' => 'text', 'body' => $text, 'status' => 'queued', 'meta' => ['tool' => 'link', 'approved_by' => $adminId]]);
                outbox_enqueue($bid, $conv, 'text', ['text' => $text], 0, $m['id']);
                $msg = 'Approved. The link is being sent.';
            }
        } elseif ($p['kind'] === 'book_viewing') {
            q('INSERT INTO viewings (brokerage_id, lead_id, project_id, scheduled_at, status, notes) VALUES (?,?,?,?,?,?)',
              [$bid, (int)$p['lead_id'], $pl['project_id'] ?? null, (string)($pl['scheduled_at'] ?? date('Y-m-d H:i:s', time() + 86400)), 'requested', mb_substr((string)($pl['summary'] ?? ''), 0, 500)]);
            activity($bid, (int)$p['lead_id'], $adminId, 'viewing', 'Viewing request approved for ' . ($pl['when'] ?? ''));
            $msg = 'Approved. The viewing is saved as requested.';
        } else { $msg = 'Unknown action.'; $approve = false; }
    }
    q('UPDATE pending_actions SET status=?, decided_at=NOW(), decided_by=?, note=COALESCE(NULLIF(?,""), note) WHERE id=? AND brokerage_id=?',
      [$approve ? 'approved' : 'rejected', $adminId, $approve ? '' : ($msg === 'Rejected.' ? '' : $msg), $id, $bid]);
    return [$approve || $msg === 'Rejected.', $msg];
}
function pending_count(int $bid): int { return (int)val("SELECT COUNT(*) FROM pending_actions WHERE brokerage_id=? AND status='pending'", [$bid], 0); }
