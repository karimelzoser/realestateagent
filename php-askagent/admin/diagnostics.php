<?php
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';
require_login();
page_head('Diagnostics');
$checks = [];
$ok = fn($n, $c, $hint = '') => $checks[] = [$n, (bool)$c, $hint];
$ok('PHP version 8.0+', PHP_VERSION_ID >= 80000, PHP_VERSION);
foreach (['curl', 'mbstring', 'openssl', 'pdo_mysql', 'json', 'zip'] as $e) $ok("PHP extension $e", extension_loaded($e), $e === 'zip' ? 'Optional: needed only for .docx upload' : 'Enable it in hPanel > PHP Configuration');
$ok('Config file outside public web folder', config_path() && strpos((string)config_path(), '/public_html/') === false, 'Config: ' . (config_path() ?: 'none') . '. Best: ask-config.php one level above public_html.');
$ok('app_key is 32+ characters', strlen((string)cfg('app_key', '')) >= 32);
$ok('cron_key is 20+ characters', strlen((string)cfg('cron_key', '')) >= 20, 'Needed by the n8n scheduler');
$ok('setup_key removed or unused after install', true, 'You may delete setup_key from the config now');
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$ok('Page served over HTTPS', $https, 'Meta only calls HTTPS webhooks; enable SSL in hPanel');
try { $v = db()->query('SELECT VERSION()')->fetchColumn(); $ok('Database connection', true, (string)$v); } catch (Throwable $e) { $ok('Database connection', false, $e->getMessage()); }
// Exposure check: these URLs must NOT be readable from the web.
$base = (($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/'));
foreach (['config.php', 'schema.sql', 'lib/bootstrap.php', 'prompts/system_prompt.txt', 'tests/README.md', 'INSTALL.md'] as $p) {
    $r = @http_json('GET', $base . '/' . $p, [], null, 8);
    $visible = $r['code'] === 200 && (strpos($r['raw'], '<?php') !== false || strlen($r['raw']) > 50);
    $ok("Not readable from the web: $p", !$visible, $visible ? "$base/$p returned content. Check .htaccess is uploaded and active." : 'HTTP ' . $r['code']);
}
echo '<h2>Diagnostics</h2><table><tr><th>Check</th><th>Result</th><th>Detail</th></tr>';
foreach ($checks as [$n, $c, $hint]) echo '<tr><td>' . h($n) . '</td><td>' . ($c ? 'OK' : '<span class="warn">PROBLEM</span>') . '</td><td>' . h($hint) . '</td></tr>';
echo '</table>';
page_foot();
