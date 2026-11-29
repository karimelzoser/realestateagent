<?php
require __DIR__ . '/../lib/admin.php';
require_login();
$b = need_brokerage(); $bid = (int)$b['id'];
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$lead = row('SELECT * FROM leads WHERE id=? AND brokerage_id=?', [$id, $bid]);
if (!$lead) { flash('Lead not found.', 'err'); header('Location: leads.php'); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    if ($a === 'takeover') { q("UPDATE leads SET human_active=1, status='human' WHERE id=? AND brokerage_id=?", [$id, $bid]); flash('The bot will stay silent for this lead.'); }
    elseif ($a === 'handback') { q("UPDATE leads SET human_active=0, status='active' WHERE id=? AND brokerage_id=?", [$id, $bid]); flash('Handed back to the bot.'); }
    elseif ($a === 'note' && trim((string)$_POST['body']) !== '') { log_message($bid, $id, 'out', 'human', trim((string)$_POST['body'])); flash('Logged. This only records what you sent by hand; it does not send a WhatsApp message.'); }
    header('Location: lead.php?id=' . $id); exit;
}
page_head('Lead');
echo '<h2>' . h($lead['name'] ?: $lead['phone']) . '</h2><div class="card">Phone: ' . h($lead['phone']) . ' | Status: ' . h($lead['status']) . ($lead['opted_out'] ? ' | OPTED OUT' : '') . ($lead['human_active'] ? ' | human has it' : '') .
  '<br>Budget: ' . h($lead['budget_min']) . ' - ' . h($lead['budget_max']) . ' | ' . h($lead['payment_mode']) . ' | down: ' . h($lead['down_payment']) . ' | areas: ' . h($lead['areas']) . ' | type: ' . h($lead['unit_type']) . ' | purpose: ' . h($lead['purpose']) . ' | timeline: ' . h($lead['timeline']) .
  '<br>Consent: ' . h($lead['consent_at'] ?: 'not recorded') . ' ' . h($lead['consent_source']) .
  ($lead['handoff_reason'] ? '<br><b>Handoff:</b> ' . h($lead['handoff_reason']) . '<br>' . nl2br(h($lead['handoff_summary'])) : '') . '<br>Notes: ' . nl2br(h($lead['notes'])) . '</div>';
echo '<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">' .
     ($lead['human_active'] ? '<input type="hidden" name="action" value="handback"><button>Hand back to bot</button>' : '<input type="hidden" name="action" value="takeover"><button>I took over</button>') . '</form>';
echo '<h3>Conversation</h3>';
foreach (rows('SELECT * FROM messages WHERE brokerage_id=? AND lead_id=? ORDER BY id', [$bid, $id]) as $m)
    echo '<div class="' . h($m['direction']) . '"><span class="muted">' . h($m['created_at']) . ' ' . h($m['sender']) . '</span><br>' . nl2br(h($m['body'])) . '</div>';
echo '<form method="post">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="note"><textarea name="body" placeholder="Log a message you sent by hand"></textarea><button>Log</button></form>';
page_foot();
