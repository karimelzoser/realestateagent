<?php
require __DIR__ . '/../lib/admin.php';
require_login();
$b = need_brokerage(); $bid = (int)$b['id'];
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="leads.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
$cols = ['phone', 'name', 'budget_min', 'budget_max', 'payment_mode', 'down_payment', 'areas', 'unit_type', 'purpose', 'timeline', 'status', 'opted_out', 'human_active', 'consent_at', 'consent_source', 'handoff_reason', 'handoff_summary', 'notes', 'last_inbound_at', 'created_at'];
fputcsv($out, $cols);
foreach (rows('SELECT * FROM leads WHERE brokerage_id=? ORDER BY id', [$bid]) as $l) {
    $line = [];
    foreach ($cols as $c) { $v = (string)($l[$c] ?? ''); if ($v !== '' && strpbrk($v[0], "=+-@") !== false) $v = "'" . $v; $line[] = $v; }
    fputcsv($out, $line);
}
