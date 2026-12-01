<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner', 'manager']);
$b = cur_brokerage();
$bid = $b ? (int)$b['id'] : 0;
$checks = [];
$add = function (string $name, bool $ok, string $detail = '', bool $warnOnly = false) use (&$checks) {
    $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail, 'warn' => $warnOnly];
};
require_once __DIR__ . '/../lib/models.php';
$add('PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1', '>='), PHP_VERSION);
foreach (['curl', 'mbstring', 'openssl', 'pdo_mysql', 'zip', 'fileinfo', 'json'] as $ext) $add('Extension: ' . $ext, extension_loaded($ext));
$cfgFile = config_path() ?: '';
$add('Config file found', $cfgFile !== '', $cfgFile);
$outside = $cfgFile !== '' && strpos(realpath($cfgFile) ?: $cfgFile, realpath(ASK_ROOT) ?: ASK_ROOT) !== 0;
$add('Config file is outside the web folder', $outside, $outside ? 'good: web requests cannot reach it' : 'move ask-config.php one level above public_html if you can', true);
$add('app_key is 40+ characters', strlen((string)cfg('app_key', '')) >= 40, strlen((string)cfg('app_key', '')) . ' chars');
$add('cron_key is 20+ characters', strlen((string)cfg('cron_key', '')) >= 20);
$add('setup_key removed after install', (string)cfg('setup_key', '') === '', 'delete setup_key from the config file now that the admin exists', true);
$add('lib/.htaccess present', is_file(ASK_ROOT . '/lib/.htaccess'), 'blocks direct requests to PHP libraries');
$add('.htaccess present in the app root', is_file(ASK_ROOT . '/.htaccess'));
$media = media_root();
$add('Media folder writable', is_dir($media) && is_writable($media), $media);
$add('Media folder outside the web folder', strpos(realpath($media) ?: $media, realpath(ASK_ROOT) ?: ASK_ROOT) !== 0, $media, true);
$add('Upload limit 20 MB or more', (int)preg_replace('/\D/', '', (string)ini_get('upload_max_filesize')) >= 20 || strpos((string)ini_get('upload_max_filesize'), 'M') !== false, ini_get('upload_max_filesize') . ' / ' . ini_get('post_max_size'));
try {
    $ver = (string)val('SELECT VERSION()', [], '?');
    $add('Database connection', true, $ver);
    $missing = [];
    foreach (['brokerages', 'channel_accounts', 'leads', 'conversations', 'messages', 'outbox', 'templates', 'kb_docs', 'kb_chunks', 'units', 'pipeline_stages', 'viewings', 'lead_facts', 'lead_memory', 'activities', 'ai_runs', 'admin_brokerages'] as $t) {
        if (!val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$t], 0)) $missing[] = $t;
    }
    $add('Schema up to date (v' . ASK_VERSION . ')', !$missing, $missing ? 'missing tables: ' . implode(', ', $missing) . ' — run admin/install.php' : 'version ' . schema_version());
} catch (Throwable $e) {
    $add('Database connection', false, $e->getMessage());
}
if ($b) {
    foreach (model_warnings($b) as $w) $add('Model retiring: ' . $w['label'] . ' (' . $w['model'] . ')', false, $w['expired'] ? 'retired on ' . $w['date'] . ', switch it in Settings, AI' : 'retires ' . $w['date'] . ' (' . $w['days'] . ' days), switch it in Settings, AI', true);
    $runs7 = row("SELECT COUNT(*) n, SUM(ok=0) bad FROM ai_runs WHERE brokerage_id=? AND source='live' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)", [$bid]);
    $add('AI answers failing (last 24h)', (int)($runs7['bad'] ?? 0) === 0, (int)($runs7['bad'] ?? 0) . ' failed of ' . (int)($runs7['n'] ?? 0) . ' live runs. See AI control > AI runs.', true);
    $stuck = (int)val("SELECT COUNT(*) FROM outbox WHERE brokerage_id=? AND state='queued' AND send_after < DATE_SUB(NOW(), INTERVAL 10 MINUTE)", [$bid], 0);
    $add('No messages stuck in the send queue', $stuck === 0, $stuck . ' waiting more than 10 minutes: cron may not be running');
    $failedSends = (int)val("SELECT COUNT(*) FROM outbox WHERE brokerage_id=? AND state='failed' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)", [$bid], 0);
    $add('Failed sends (last 24h)', $failedSends === 0, $failedSends . ' failed', true);
    $held = pending_count($bid);
    $add('Nothing waiting for approval', $held === 0, $held . ' held in AI control > Approvals', true);
    $accs = rows('SELECT channel, external_id, token_enc, app_secret_enc, verify_token FROM channel_accounts WHERE brokerage_id=? AND active=1', [$bid]);
    $add('Channel connected', (bool)$accs, $accs ? implode(', ', array_column($accs, 'channel')) : 'add WhatsApp, Instagram or Messenger in Settings');
    foreach ($accs as $a) {
        $add(ucfirst($a['channel']) . ': access token saved', dec_secret($a['token_enc'] ?? null) !== null);
        $add(ucfirst($a['channel']) . ': app secret saved (webhook signatures)', dec_secret($a['app_secret_enc'] ?? null) !== null, '', true);
    }
    $add('OpenAI key saved', dec_secret($b['openai_key_enc'] ?? null) !== null, 'needed for replies, transcription, image reading and voice');
    $add('Inventory has units', (int)val('SELECT COUNT(*) FROM units WHERE brokerage_id=?', [$bid], 0) > 0, (int)val('SELECT COUNT(*) FROM units WHERE brokerage_id=?', [$bid], 0) . ' units');
    $add('Knowledge base has documents', (int)val('SELECT COUNT(*) FROM kb_docs WHERE brokerage_id=?', [$bid], 0) > 0);
    $add('Approved WhatsApp templates', (int)val('SELECT COUNT(*) FROM templates WHERE brokerage_id=? AND status="approved"', [$bid], 0) > 0, 'needed for follow-ups after 24 hours', true);
    $stale = (int)val('SELECT COUNT(*) FROM units WHERE brokerage_id=? AND price_date < CURDATE() - INTERVAL ? DAY', [$bid, (int)cfg('stale_after_hours', 48) / 24], 0);
    $add('Prices fresh', $stale === 0, $stale . ' units have prices older than ' . (int)cfg('stale_after_hours', 48) . 'h', true);
}
$bad = array_filter($checks, fn($c) => !$c['ok'] && !$c['warn']);
$warns = array_filter($checks, fn($c) => !$c['ok'] && $c['warn']);
$events = $bid ? rows('SELECT level, message, created_at FROM system_events WHERE brokerage_id=? ORDER BY id DESC LIMIT 12', [$bid]) : [];
$baseDir = preg_replace('#/admin$#', '', dirname((string)$_SERVER['SCRIPT_NAME']));
$webhook = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-domain') . $baseDir . '/webhook.php';
ui_head(t('diagnostics'), ['subtitle' => $b ? $b['name'] : '']);
?>
<div class="grid grid-3" style="margin-bottom:16px">
  <?= kpi(t('checks'), (string)count($checks), count($bad) . ' ' . t('problems'), 'shield', $bad ? 'alert' : '') ?>
  <?= kpi(t('version'), ASK_VERSION, 'schema ' . schema_version(), 'zap') ?>
  <?= kpi(t('problems'), (string)count($warns), 'warnings', 'alert') ?>
</div>
<div class="card" style="margin-bottom:16px">
  <div class="card-head"><h2><?= h($bad ? t('problems') : t('all_ok')) ?></h2><span class="spacer"></span>
    <a class="btn btn-sm" href="diagnostics.php"><?= icon('refresh', 14) ?> <?= h(t('run_checks')) ?></a></div>
  <div class="card-body"><div class="check-list">
    <?php foreach ($checks as $c): ?>
      <div class="line <?= $c['ok'] ? 'ok' : ($c['warn'] ? '' : 'bad') ?>">
        <span><?= icon($c['ok'] ? 'check' : 'alert', 15) ?></span>
        <span class="what"><?= h($c['name']) ?><?= $c['detail'] !== '' ? ' <span class="muted" style="font-size:12px">— ' . h($c['detail']) . '</span>' : '' ?></span>
        <span class="badge <?= $c['ok'] ? 'badge-ok' : ($c['warn'] ? 'badge-warn' : 'badge-danger') ?>"><?= $c['ok'] ? 'OK' : ($c['warn'] ? 'check' : 'fix') ?></span>
      </div>
    <?php endforeach; ?>
  </div></div>
</div>
<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2>Endpoints</h2></div>
    <div class="card-body stack">
      <div><label class="muted" style="font-size:12px">Meta webhook URL</label><div class="code"><?= h($webhook) ?></div></div>
      <div><label class="muted" style="font-size:12px">Cron (every minute)</label>
        <div class="code">curl -s -X POST -H "X-Cron-Key: YOUR_CRON_KEY" "<?= h(dirname($webhook)) ?>/api/index.php?r=cron"</div></div>
      <p><a class="btn btn-sm" href="backups.php">Backups and alerts</a></p>
      <p class="hint muted">Hostinger: hPanel › Advanced › Cron Jobs, or import <b>workflows/ask-scheduler.json</b> into n8n.</p>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2>Recent errors</h2></div>
    <div class="card-body">
      <?php if (!$events): ?><p class="muted" style="font-size:13px"><?= h(t('empty')) ?></p>
      <?php else: foreach ($events as $e): ?>
        <div class="row" style="gap:8px;font-size:12.5px;padding:5px 0;border-bottom:1px solid var(--border)">
          <?= badge($e['level'], $e['level'] === 'error' ? 'danger' : ($e['level'] === 'warn' ? 'warn' : 'neutral')) ?>
          <span style="flex:1"><?= h($e['message']) ?></span><span class="muted"><?= h(ago($e['created_at'])) ?></span>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
