<?php
require __DIR__ . '/../lib/admin.php';
require_login();
$b = need_brokerage(); $bid = (int)$b['id'];
page_head('Leads');
$rowsL = rows('SELECT * FROM leads WHERE brokerage_id=? ORDER BY COALESCE(last_inbound_at, created_at) DESC LIMIT 300', [$bid]);
echo '<h2>Leads</h2><p><a href="export.php">Export CSV</a></p><table><tr><th>Phone</th><th>Name</th><th>Budget</th><th>Areas</th><th>Status</th><th>Last message</th><th></th></tr>';
foreach ($rowsL as $l) {
    $st = $l['opted_out'] ? 'opted out' : ($l['human_active'] ? 'human has it' : $l['status']);
    echo '<tr><td>' . h($l['phone']) . '</td><td>' . h($l['name']) . '</td><td>' . h($l['budget_min']) . ' - ' . h($l['budget_max']) . '</td><td>' . h($l['areas']) . '</td><td>' . h($st) . '</td><td>' . h($l['last_inbound_at']) . '</td><td><a href="lead.php?id=' . (int)$l['id'] . '">open</a></td></tr>';
}
echo '</table>'; page_foot();
