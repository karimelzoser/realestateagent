<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/admin.php';

admin_boot();
$done = false; $err = '';
$installed = false;
try { $installed = admin_exists(); } catch (Throwable $e) { $installed = false; }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$installed) {
    check_csrf();
    $setupKey = (string)cfg('setup_key', '');
    $given = post('setup_key');
    $user = post('username'); $pass = (string)($_POST['password'] ?? ''); $name = post('display_name');
    $bizName = post('brokerage_name'); $agentName = post('agent_name') ?: 'Salma';
    if (strlen($setupKey) < 16) $err = 'Set a setup_key of 16+ characters in the config file first.';
    elseif (!hash_equals($setupKey, $given)) $err = 'Wrong setup key.';
    elseif (!preg_match('/^[a-zA-Z0-9._-]{3,60}$/', $user)) $err = 'Username: 3-60 letters, digits, dot, dash or underscore.';
    elseif (strlen($pass) < 12) $err = 'Password must be at least 12 characters.';
    elseif (mb_strlen($bizName) < 2) $err = 'Enter the brokerage name.';
    else {
        try {
            $res = run_schema();
            q('INSERT INTO admins (username, password_hash, display_name, role, locale, theme) VALUES (?,?,?,?,?,?)',
              [$user, password_hash($pass, PASSWORD_DEFAULT), $name ?: $user, 'owner', ui_lang(), 'light']);
            $adminId = (int)db()->lastInsertId();
            q('INSERT INTO brokerages (name, agent_name, language_default) VALUES (?,?,?)', [mb_substr($bizName, 0, 190), mb_substr($agentName, 0, 100), ui_lang()]);
            $bid = (int)db()->lastInsertId();
            ensure_stages($bid);
            $_SESSION['admin'] = $adminId;
            $_SESSION['bid'] = $bid;
            $done = true;
            $doneTables = $res['statements'];
        } catch (Throwable $e) {
            $err = 'Database error: ' . $e->getMessage();
        }
    }
}
?><!doctype html>
<html lang="<?= h(ui_lang()) ?>" dir="<?= h(ui_dir()) ?>" data-theme="light">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= h(t('setup')) ?> · ASK CRM</title>
<link rel="stylesheet" href="../assets/app.css?v=<?= h(ASK_VERSION) ?>"><style>.auth{min-height:100vh;display:grid;place-items:center;padding:24px;background:
radial-gradient(1200px 600px at 20% -10%, color-mix(in srgb, var(--brand) 18%, transparent), transparent), var(--bg)}.auth-card{width:min(520px,100%);background:var(--surface);border:1px solid var(--border);border-radius:18px;box-shadow:var(--shadow-lg);padding:26px}</style>
</head><body>
<div class="auth"><div class="auth-card">
<?php if ($done): ?>
  <h1 style="margin-bottom:6px"><?= h(t('installed')) ?> ✓</h1>
  <p class="muted" style="margin-bottom:18px">Tables created (<?= (int)$doneTables ?> statements). You are logged in as the owner.</p>
  <div class="stack">
    <a class="btn btn-primary btn-block btn-lg" href="settings.php"><?= h(t('settings')) ?>: <?= h(t('channels_tab')) ?> + <?= h(t('ai_tab')) ?></a>
    <a class="btn btn-block" href="index.php"><?= h(t('dashboard')) ?></a>
    <p class="hint muted">Next: connect WhatsApp, Instagram or Messenger, add the OpenAI key, then import your inventory CSV.</p>
  </div>
<?php elseif ($installed): ?>
  <h1>Already installed</h1>
  <p class="muted" style="margin:10px 0 18px">This CRM already has an admin. Sign in instead.</p>
  <a class="btn btn-primary" href="login.php"><?= h(t('sign_in')) ?></a>
<?php else: ?>
  <div class="row" style="gap:10px;margin-bottom:16px"><span class="brand-mark"><?= icon('building', 18) ?></span>
    <div><h1><?= h(t('setup')) ?></h1><p class="muted" style="font-size:12.5px">ASK CRM <?= h(ASK_VERSION) ?> · PHP <?= h(PHP_VERSION) ?></p></div></div>
  <?php if ($err !== ''): ?><div class="toast toast-err"><?= icon('alert', 18) ?><div><?= h($err) ?></div></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <div class="field"><label><?= h(t('setup_key')) ?></label><input class="input" type="password" name="setup_key" required autocomplete="off"></div>
    <div class="form-grid">
      <div class="field"><label><?= h(t('username')) ?></label><input class="input" name="username" required autocomplete="username" value="<?= h(post('username')) ?>"></div>
      <div class="field"><label><?= h(t('password')) ?></label><input class="input" type="password" name="password" required minlength="12" autocomplete="new-password"></div>
      <div class="field"><label>Your name <span class="hint"><?= h(t('optional')) ?></span></label><input class="input" name="display_name" value="<?= h(post('display_name')) ?>"></div>
      <div class="field"><label>Brokerage name</label><input class="input" name="brokerage_name" required value="<?= h(post('brokerage_name')) ?>" placeholder="AI PRENEURA Realty"></div>
      <div class="field"><label><?= h(t('agent_name')) ?></label><input class="input" name="agent_name" value="<?= h(post('agent_name') ?: 'Salma') ?>"></div>
    </div>
    <button class="btn btn-primary btn-block btn-lg" type="submit"><?= h(t('install_now')) ?></button>
    <p class="hint muted" style="margin-top:12px">Creates the tables in the database from config.php. Safe to re-run if a table is missing.</p>
  </form>
<?php endif; ?>
</div></div></body></html>
