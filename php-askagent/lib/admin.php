<?php
declare(strict_types=1);
/**
 * Admin session, CSRF, login gate and the brokerage the admin is currently working in.
 */
require_once __DIR__ . '/agent.php';
require_once __DIR__ . '/ui.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store');

function admin_boot(): void {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('askcrm');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
    session_start();
    if (!empty($_SESSION['admin']) && (time() - (int)($_SESSION['last'] ?? 0)) > 8 * 3600) { $_SESSION = []; }
    $_SESSION['last'] = time();
    if (!empty($_GET['lang']) && in_array($_GET['lang'], ['ar', 'en'], true)) {
        $_SESSION['lang'] = $_GET['lang'];
        if (!empty($_SESSION['admin'])) { try { q('UPDATE admins SET locale=? WHERE id=?', [$_GET['lang'], (int)$_SESSION['admin']]); } catch (Throwable $e) {} }
        $q = $_GET; unset($q['lang']);
        $to = strtok((string)($_SERVER['REQUEST_URI'] ?? 'index.php'), '?');
        $qs = http_build_query($q);
        header('Location: ' . $to . ($qs ? '?' . $qs : ''));
        exit;
    }
    if (!empty($_GET['theme']) && in_array($_GET['theme'], ['light', 'dark'], true)) {
        $_SESSION['theme'] = $_GET['theme'];
        if (!empty($_SESSION['admin'])) { try { q('UPDATE admins SET theme=? WHERE id=?', [$_GET['theme'], (int)$_SESSION['admin']]); } catch (Throwable $e) {} }
    }
    if (empty($_SESSION['theme']) && !empty($_SESSION['admin'])) {
        $th = (string)val('SELECT theme FROM admins WHERE id=?', [(int)$_SESSION['admin']], 'light');
        $_SESSION['theme'] = in_array($th, ['light', 'dark'], true) ? $th : 'light';
    }
}

function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16)); return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function check_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400); exit(t('csrf'));
    }
}
function admin_exists(): bool { try { return (bool)val('SELECT id FROM admins LIMIT 1'); } catch (Throwable $e) { return false; } }
function require_login(): void {
    if (!admin_exists()) { header('Location: install.php'); exit; }
    if (empty($_SESSION['admin'])) { header('Location: login.php'); exit; }
    check_csrf();
}
function admin_user(): ?array {
    static $u = null;
    if ($u !== null) return $u;
    if (empty($_SESSION['admin'])) return null;
    return $u = row('SELECT id, username, display_name, email, role, locale, theme FROM admins WHERE id=?', [(int)$_SESSION['admin']]);
}
function require_role(array $roles): void {
    $u = admin_user();
    if (!$u || !in_array($u['role'], $roles, true)) { http_response_code(403); exit(t('not_allowed')); }
}
function brokerages_for_admin(): array {
    $u = admin_user();
    if (!$u) return [];
    if ($u['role'] === 'owner') return rows('SELECT id, name, active FROM brokerages ORDER BY name');
    $ids = array_map('intval', array_column(rows('SELECT brokerage_id FROM admin_brokerages WHERE admin_id=?', [(int)$u['id']]), 'brokerage_id'));
    if (!$ids) return rows('SELECT id, name, active FROM brokerages ORDER BY name');
    return rows('SELECT id, name, active FROM brokerages WHERE id IN (' . implode(',', $ids) . ') ORDER BY name');
}
function cur_brokerage(): ?array {
    static $b = null;
    if ($b !== null) return $b;
    $id = (int)($_SESSION['bid'] ?? 0);
    if ($id) {
        $b = get_brokerage($id);
        if ($b) return $b;
    }
    $list = brokerages_for_admin();
    if ($list) { $_SESSION['bid'] = (int)$list[0]['id']; return $b = get_brokerage((int)$list[0]['id']); }
    return null;
}
function need_brokerage(): array {
    $b = cur_brokerage();
    if (!$b) { set_flash(t('select_brokerage_first'), 'err'); header('Location: index.php'); exit; }
    return $b;
}
function set_flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'] = [$msg, $type]; }
/** flash() kept from v2: flash('text') sets, flash() renders. */
function flash(?string $msg = null, string $type = 'ok'): string {
    if ($msg !== null) { set_flash($msg, $type); return ''; }
    return flash_html();
}
function post(string $k, string $default = ''): string { return trim((string)($_POST[$k] ?? $default)); }
function get(string $k, string $default = ''): string { return trim((string)($_GET[$k] ?? $default)); }
function sel(string $a, string $b): string { return $a === $b ? ' selected' : ''; }
function checked(bool $b): string { return $b ? ' checked' : ''; }
