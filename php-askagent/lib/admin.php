<?php
declare(strict_types=1);
require_once __DIR__ . '/agent.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('askcrm');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
if (!empty($_SESSION['admin']) && (time() - (int)($_SESSION['last'] ?? 0)) > 4 * 3600) { $_SESSION = []; }
$_SESSION['last'] = time();

function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16)); return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function check_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Bad or missing CSRF token. Go back, reload the page and try again.'); }
}
function admin_exists(): bool { try { return (bool)row('SELECT id FROM admins LIMIT 1'); } catch (Throwable $e) { return false; } }
function require_login(): void {
    if (!admin_exists()) { header('Location: install.php'); exit; }
    if (empty($_SESSION['admin'])) { header('Location: login.php'); exit; }
    check_csrf();
}
function flash(?string $msg = null, string $type = 'ok'): string {
    if ($msg !== null) { $_SESSION['flash'] = [$msg, $type]; return ''; }
    if (empty($_SESSION['flash'])) return '';
    [$m, $t] = $_SESSION['flash']; unset($_SESSION['flash']);
    return '<div class="flash ' . h($t) . '">' . nl2br(h($m)) . '</div>';
}
function cur_brokerage(): ?array { $id = (int)($_SESSION['bid'] ?? 0); return $id ? get_brokerage($id) : null; }
function need_brokerage(): array {
    $b = cur_brokerage();
    if (!$b) { flash('Select or create a brokerage first.', 'err'); header('Location: index.php'); exit; }
    return $b;
}
function page_head(string $title): void {
    $b = cur_brokerage();
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . h($title) . ' - ASK CRM</title>
<style>body{font:15px system-ui,sans-serif;margin:0;background:#f5f6f8;color:#1b1f24}header{background:#14213d;color:#fff;padding:10px 20px}header a{color:#fff;margin-right:14px;text-decoration:none}
main{max-width:1150px;margin:20px auto;padding:0 16px}table{border-collapse:collapse;width:100%;background:#fff;margin:10px 0}th,td{border:1px solid #dde;padding:6px 8px;text-align:left;vertical-align:top}th{background:#eef}
input,select,textarea{padding:6px;margin:3px 0;max-width:100%}textarea{width:100%;min-height:120px}button{padding:7px 14px;background:#14213d;color:#fff;border:0;border-radius:4px;cursor:pointer}
.flash{padding:10px;margin:10px 0;border-radius:4px;word-break:break-all}.ok{background:#e3f6e8}.err{background:#fde4e4}.card{background:#fff;padding:12px 16px;margin:12px 0;border-radius:6px}
.in{background:#fff;border-left:4px solid #888;padding:6px 10px;margin:6px 0}.out{background:#e8f0ff;border-left:4px solid #14213d;padding:6px 10px;margin:6px 0}.muted{color:#667}.warn{color:#a15c00}label{display:inline-block;min-width:170px}</style></head><body>
<header><a href="index.php"><b>ASK CRM</b></a>' . ($b ? '<span>' . h($b['name']) . '</span> &nbsp; ' : '') .
    '<a href="brokerage.php">Settings</a><a href="catalog.php">Catalog</a><a href="import.php">CSV import</a><a href="kb.php">Knowledge base</a><a href="leads.php">Leads</a><a href="diagnostics.php">Diagnostics</a><a href="logout.php" style="float:right">Log out</a></header><main>' . flash();
}
function page_foot(): void { echo '</main></body></html>'; }
