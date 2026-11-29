<?php
declare(strict_types=1);
/** Serves an inbound/outbound attachment to a logged-in admin of the same brokerage only. */
require_once __DIR__ . '/../lib/admin.php';
admin_boot();
if (empty($_SESSION['admin'])) { http_response_code(403); exit; }
$b = cur_brokerage();
if (!$b) { http_response_code(403); exit; }
$m = row('SELECT * FROM messages WHERE id=? AND brokerage_id=?', [(int)($_GET['m'] ?? 0), (int)$b['id']]);
if (!$m || empty($m['media_path'])) { http_response_code(404); exit('not found'); }
$bytes = media_read((int)$b['id'], (string)$m['media_path']);
if ($bytes === null) { http_response_code(404); exit('missing'); }
$mime = (string)($m['media_mime'] ?: 'application/octet-stream');
header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($bytes));
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string)$m['media_path'])) . '"');
header('Cache-Control: private, max-age=86400');
echo $bytes;
