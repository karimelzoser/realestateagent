<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
require_once __DIR__ . '/../lib/backup.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner']);
$me = admin_user();
$b = need_brokerage();
if (($me['role'] ?? '') !== 'owner') { http_response_code(403); exit('Owners only.'); }
if (isset($_GET['file'])) {
    $f = basename((string)$_GET['file']);
    $p = backup_dir() . '/' . $f;
    if (!preg_match('/^ask-backup-[0-9-]+\.sql\.gz$/', $f) || !is_file($p)) { http_response_code(404); exit('Not found'); }
    header('Content-Type: application/gzip'); header('Content-Length: ' . filesize($p)); header('Content-Disposition: attachment; filename="' . $f . '"');
    readfile($p); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $r = backup_run();
    set_flash($r['ok'] ? 'Backup saved: ' . $r['file'] . ' (' . round($r['size'] / 1024) . ' KB, ' . $r['tables'] . ' tables)' : 'Backup failed: ' . $r['error'], $r['ok'] ? 'ok' : 'err');
    header('Location: backups.php'); exit;
}
$list = backup_list();
$alerts = rows("SELECT message, created_at FROM system_events WHERE level='alert' ORDER BY id DESC LIMIT 15");
ui_head('Backups and alerts', ['subtitle' => $b['name']]);
?>
<div class="card" style="max-width:820px;margin-bottom:14px">
  <div class="card-head"><h2>Database backups</h2></div>
  <div class="card-body">
    <p class="muted" style="margin-top:0">A full backup of the database (leads, chats, catalog, settings) is made automatically about once a day by the scheduler and the last 7 are kept. Keys are stored encrypted, but the file contains client data: keep downloads private. Uploaded media files are not in the database backup.</p>
    <form method="post"><?= csrf_field() ?><button class="btn btn-primary">Back up now</button></form>
    <table class="table" style="margin-top:12px"><tr><th>File</th><th>Size</th><th>When</th></tr>
    <?php foreach ($list as $f): ?><tr><td><a href="?file=<?= h(urlencode($f['name'])) ?>"><?= h($f['name']) ?></a></td><td><?= round($f['size'] / 1024) ?> KB</td><td><?= h(date('Y-m-d H:i', $f['time'])) ?></td></tr><?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="3" class="muted">No backup yet.</td></tr><?php endif; ?></table>
    <p class="muted" style="font-size:12.5px">Restore: in phpMyAdmin choose Import and upload the .sql.gz file (it drops and recreates the tables). Test a restore on a copy first.</p>
  </div>
</div>
<div class="card" style="max-width:820px">
  <div class="card-head"><h2>Alerts</h2></div>
  <div class="card-body">
    <p class="muted" style="margin-top:0">Raised by the scheduler: messages stuck in the queue, repeated failed sends, AI answers failing, daily token cap, failed backup. Config file keys: <code>alert_whatsapp</code> (a phone number, sends free text while that person's 24h chat window is open, otherwise the approved template <code>ask_alert</code> with one variable), <code>alert_email</code> (fallback, uses the host's mail function), <code>daily_usd_cap</code> (default 5).</p>
    <?php $sp = ai_spend_today((int)$b['id']); $cap = (float)cfg('daily_usd_cap', 5.0); ?><p style="font-size:13.5px">AI usage today: <b><?= number_format($sp['tokens_in'] + $sp['tokens_out']) ?></b> tokens, about <b>USD <?= number_format($sp['usd'], 2) ?></b> (estimate, cap <?= $cap > 0 ? number_format($cap, 2) : 'off' ?>). Set <code>daily_usd_cap</code>, <code>usd_per_1m_in</code> and <code>usd_per_1m_out</code> in the config file.</p>
    <?php foreach ($alerts as $a): ?><div style="margin:6px 0"><span class="muted"><?= h($a['created_at']) ?></span> <?= h($a['message']) ?></div><?php endforeach; ?>
    <?php if (!$alerts): ?><div class="muted">No alerts so far.</div><?php endif; ?>
  </div>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
