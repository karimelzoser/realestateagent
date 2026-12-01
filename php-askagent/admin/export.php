<?php
declare(strict_types=1);
/** Leads as CSV. Formula-injection safe: values starting with = + - @ are prefixed with a quote. */
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { http_response_code(403); exit; }
require_login();
require_role(['owner', 'manager']);
$b = need_brokerage();
$bid = (int)$b['id'];
$rows = leads_query($bid, [], 5000);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="leads-' . date('Y-m-d') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['phone', 'name', 'email', 'stage', 'status', 'budget_min', 'budget_max', 'areas', 'unit_type', 'purpose', 'payment_mode', 'down_payment', 'timeline', 'source', 'consent_source', 'opted_out', 'handoff_reason', 'created_at', 'last_inbound_at']);
$safe = function ($v) { $v = (string)$v; return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; };
foreach ($rows as $l) {
    fputcsv($out, array_map($safe, [$l['phone'], $l['name'], $l['email'], $l['stage_key'], $l['status'], $l['budget_min'], $l['budget_max'],
        $l['areas'], $l['unit_type'], $l['purpose'], $l['payment_mode'], $l['down_payment'], $l['timeline'], $l['source'], $l['consent_source'],
        $l['opted_out'], $l['handoff_reason'], $l['created_at'], $l['last_inbound_at']]));
}
fclose($out);
