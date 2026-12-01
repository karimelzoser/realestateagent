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
    <p class="muted" style="margin-top:0">Raised by the scheduler: messages stuck in the queue, repeated failed sends, AI answers failing, daily token cap, failed backup. Add <code>'alert_email' => 'you@example.com'</code> (and optionally <code>'daily_token_cap' => 2000000</code>) to the config file to be emailed. Email depends on your host's mail function.</p>
    <?php foreach ($alerts as $a): ?><div style="margin:6px 0"><span class="muted"><?= h($a['created_at']) ?></span> <?= h($a['message']) ?></div><?php endforeach; ?>
    <?php if (!$alerts): ?><div class="muted">No alerts so far.</div><?php endif; ?>
  </div>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
