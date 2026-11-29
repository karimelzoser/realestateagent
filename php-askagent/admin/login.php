<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/admin.php';

admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
if (!empty($_SESSION['admin'])) { header('Location: index.php'); exit; }

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $ip = client_ip();
    $failsRecent = (int)val('SELECT COUNT(*) FROM rate_hits WHERE bucket=? AND ts>?', ['login:' . $ip, time() - 600], 0);
    if ($failsRecent >= 12) {
        $err = t('too_many');
    } else {
        $u = post('username'); $p = (string)($_POST['password'] ?? '');
        $a = row('SELECT * FROM admins WHERE username=?', [$u]);
        if ($a && password_verify($p, (string)$a['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin'] = (int)$a['id'];
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            $_SESSION['lang'] = in_array((string)$a['locale'], ['ar', 'en'], true) ? $a['locale'] : ui_lang();
            $_SESSION['theme'] = in_array((string)$a['theme'], ['light', 'dark'], true) ? $a['theme'] : 'light';
            q('UPDATE admins SET last_login_at=NOW() WHERE id=?', [(int)$a['id']]);
            $b = row('SELECT id FROM brokerages ORDER BY id LIMIT 1');
            if ($b) $_SESSION['bid'] = (int)$b['id'];
            header('Location: index.php');
            exit;
        }
        rate_hit('login:' . $ip, 1000, 600);   // only failed attempts count towards the lockout
        $err = t('wrong_login');
        usleep(300000);
    }
}
?><!doctype html>
<html lang="<?= h(ui_lang()) ?>" dir="<?= h(ui_dir()) ?>" data-theme="light">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= h(t('login')) ?> · ASK CRM</title>
<link rel="stylesheet" href="../assets/app.css?v=<?= h(ASK_VERSION) ?>">
<style>.auth{min-height:100vh;display:grid;place-items:center;padding:24px;background:radial-gradient(1100px 600px at 15% -10%, color-mix(in srgb, var(--brand) 20%, transparent), transparent), var(--bg)}
.auth-card{width:min(400px,100%);background:var(--surface);border:1px solid var(--border);border-radius:18px;box-shadow:var(--shadow-lg);padding:26px}</style>
</head><body>
<div class="auth"><div class="auth-card">
  <div class="row" style="gap:10px;margin-bottom:20px">
    <span class="brand-mark"><?= icon('building', 18) ?></span>
    <div><h1 style="font-size:17px">ASK CRM</h1><p class="muted" style="font-size:12px"><?= h(t('app_tagline')) ?></p></div>
  </div>
  <?php if ($err !== ''): ?><div class="toast toast-err"><?= icon('alert', 18) ?><div><?= h($err) ?></div></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <div class="field"><label for="u"><?= h(t('username')) ?></label><input class="input" id="u" name="username" required autofocus autocomplete="username"></div>
    <div class="field"><label for="p"><?= h(t('password')) ?></label><input class="input" id="p" type="password" name="password" required autocomplete="current-password"></div>
    <button class="btn btn-primary btn-block btn-lg" type="submit"><?= h(t('sign_in')) ?></button>
  </form>
  <p class="hint muted" style="margin-top:14px;text-align:center"><a class="link" href="?lang=<?= ui_lang() === 'ar' ? 'en' : 'ar' ?>"><?= ui_lang() === 'ar' ? 'English' : 'العربية' ?></a></p>
</div></div></body></html>
