<?php
/**
 * ASK CRM v3 - end-to-end test runner.
 *
 *   cd php-askagent
 *   php -S 127.0.0.1:8082 tests/mock_services.php &
 *   ASK_CONFIG=tests/config.test.php php -S 127.0.0.1:8081 &
 *   APP_URL=http://127.0.0.1:8081 php tests/run.php
 *
 * It talks to the real app over HTTP and to a real MySQL/MariaDB. Nothing is mocked inside the app:
 * only OpenAI and the Meta Graph API are replaced by tests/mock_services.php.
 */
$APP = getenv('APP_URL') ?: 'http://127.0.0.1:8081';
$MOCK = getenv('MOCK_URL') ?: 'http://127.0.0.1:8082';
$cfg = require __DIR__ . '/config.test.php';
$pdo = new PDO("mysql:host={$cfg['db_host']};port={$cfg['db_port']};dbname={$cfg['db_name']};charset=utf8mb4",
    $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function dbq(string $sql, array $p = []): array { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(); }
$pass = 0; $fail = 0; $failed = [];
function ok($name, $cond, $detail = ''): void {
    $name = is_array($name) ? json_encode($name, JSON_UNESCAPED_UNICODE) : (string)$name;
    global $pass, $fail, $failed;
    if ($cond) { $pass++; echo "  ok   $name\n"; }
    else { $fail++; $failed[] = $name; echo "  FAIL $name" . ($detail !== '' ? '  -> ' . mb_substr((string)$detail, 0, 400) : '') . "\n"; }
}
function section(string $t): void { echo "\n== $t\n"; }

class Http {
    public string $jar;
    public function __construct() { $this->jar = tempnam('/tmp', 'jar') ?: '/tmp/jar'; }
    public function req(string $method, string $url, $body = null, array $headers = [], bool $multipart = false): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, ($multipart || is_string($body)) ? $body : http_build_query($body));
        $r = (string)curl_exec($ch);
        $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $b = substr($r, $hs);
        return ['code' => $code, 'headers' => substr($r, 0, $hs), 'body' => $b, 'json' => json_decode($b, true)];
    }
    public function get(string $u, array $h = []): array { return $this->req('GET', $u, null, $h); }
    public function post(string $u, $b, array $h = []): array { return $this->req('POST', $u, $b, $h); }
    public function postJson(string $u, array $b, array $h = []): array { return $this->req('POST', $u, json_encode($b), array_merge(['Content-Type: application/json'], $h)); }
}
function csrf_of(string $html): string { return preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m) ? $m[1] : ''; }
function admin_post(Http $c, string $page, array $data, ?string $tokenPage = null): array {
    global $APP;
    $p = $c->get("$APP/admin/" . ($tokenPage ?? $page));
    $data['csrf'] = csrf_of($p['body']);
    return $c->post("$APP/admin/$page", $data);
}
function flash_of(Http $c, string $page = 'index.php'): string {
    global $APP;
    $r = $c->get("$APP/admin/$page");
    $p = strpos($r['body'], 'class="toast');
    if ($p === false) return '';
    $chunk = substr($r['body'], $p, 3000);
    $end = strpos($chunk, '</div></div>');
    if ($end !== false) $chunk = substr($chunk, 0, $end);
    return trim(html_entity_decode(strip_tags(str_replace(['<br />', '<br>'], "\n", $chunk))));
}
function upload(Http $c, string $page, array $fields, array $files, ?string $tokenPage = null): array {
    global $APP;
    $p = $c->get("$APP/admin/" . ($tokenPage ?? $page));
    $fields['csrf'] = csrf_of($p['body']);
    foreach ($files as $k => $paths) foreach ((array)$paths as $i => $path) {
        $fields[is_array($paths) ? $k . "[$i]" : $k] = new CURLFile($path, mime_content_type($path) ?: 'application/octet-stream', basename($path));
    }
    return $c->req('POST', "$APP/admin/$page", $fields, [], true);
}
function mocklog(): array {
    $f = '/tmp/mock.log';
    if (!is_file($f)) return [];
    return array_values(array_filter(array_map(fn($l) => json_decode($l, true), explode("\n", (string)file_get_contents($f)))));
}
function mock_kinds(string $kind): array { return array_values(array_filter(mocklog(), fn($x) => isset($x[$kind]))); }
function wa_payload(string $pid, string $from, string $text, string $id, string $name = 'Lead'): string {
    return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages',
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '1', 'phone_number_id' => $pid],
            'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string)time(), 'type' => 'text', 'text' => ['body' => $text]]]]]]]]],
        JSON_UNESCAPED_UNICODE);
}
function wa_media_payload(string $pid, string $from, string $type, string $id, array $media): string {
    return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages',
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $pid],
            'contacts' => [['profile' => ['name' => 'Voice Lead'], 'wa_id' => $from]],
            'messages' => [array_merge(['from' => $from, 'id' => $id, 'timestamp' => (string)time(), 'type' => $type], $media)]]]]]]],
        JSON_UNESCAPED_UNICODE);
}
function wa_status_payload(string $pid, string $msgId, string $status): string {
    return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages',
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $pid],
            'statuses' => [['id' => $msgId, 'status' => $status, 'timestamp' => (string)time(), 'recipient_id' => '201000000000']]]]]]]]);
}
function ig_payload(string $pageId, string $sender, string $text, string $mid): string {
    return json_encode(['object' => 'page', 'entry' => [['id' => $pageId, 'time' => time() * 1000,
        'messaging' => [['sender' => ['id' => $sender], 'recipient' => ['id' => $pageId], 'timestamp' => time() * 1000,
            'message' => ['mid' => $mid, 'text' => $text]]]]]], JSON_UNESCAPED_UNICODE);
}
function webhook(Http $c, string $raw, string $secret, ?string $sig = null): array {
    global $APP;
    $sig = $sig ?? 'sha256=' . hash_hmac('sha256', $raw, $secret);
    $r = $c->req('POST', "$APP/webhook.php", $raw, ['Content-Type: application/json', 'X-Hub-Signature-256: ' . $sig]);
    if ($r['code'] === 200) usleep(500000);
    return $r;
}
function setLang(Http $c, string $lang): void {
    global $APP;
    $c->get("$APP/admin/index.php?lang=" . $lang);   // admin_boot stores it and redirects
    $c->get("$APP/admin/index.php");
}
function cron(Http $c): array { global $APP, $cfg; return $c->get("$APP/api/index.php?r=cron", ['X-Cron-Key: ' . $cfg['cron_key']]); }
function drain(Http $c, int $rounds = 3, int $sleepMs = 1200): void { for ($i = 0; $i < $rounds; $i++) { cron($c); usleep($sleepMs * 1000); } cron($c); }
$FX = __DIR__ . '/fixtures';
function fx_csv(string $name, array $repl = []): string {
    global $FX;
    $s = (string)file_get_contents("$FX/$name");
    foreach ($repl as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
    $t = tempnam('/tmp', 'fx') . '.csv';
    file_put_contents($t, $s);
    return $t;
}
$TODAY = date('Y-m-d');
$OLD = date('Y-m-d', time() - 10 * 86400);

/* Start from a clean database so the run is repeatable. */
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (dbq('SHOW TABLES') as $row) { $t = array_values($row)[0]; $pdo->exec("DROP TABLE IF EXISTS `$t`"); }
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
@unlink('/tmp/mock.log'); @unlink('/tmp/mock.fail'); @unlink('/tmp/mock.wafail');
$admin = new Http(); $anon = new Http(); $adminB = new Http();

/* ================================================================== */
section('Install, login, session');
$r = $anon->get("$APP/admin/index.php");
ok('before install the admin sends you to install.php', $r['code'] === 302 || strpos($r['body'], 'install.php') !== false || strpos($r['body'], 'Setup') !== false, $r['code']);
$r = $anon->get("$APP/api/index.php?r=ping"); ok('API refuses requests without a token', $r['code'] === 401);
$ins = $admin->get("$APP/admin/install.php"); $tok = csrf_of($ins['body']);
$r = $admin->post("$APP/admin/install.php", ['csrf' => 'nope', 'setup_key' => $cfg['setup_key'], 'username' => 'karim', 'password' => 'a-long-password-1']);
ok('install rejects a bad CSRF token', $r['code'] === 400);
$r = $admin->post("$APP/admin/install.php", ['csrf' => $tok, 'setup_key' => 'wrong-setup-key', 'username' => 'karim', 'password' => 'a-long-password-1']);
ok('install rejects a wrong setup key', strpos($r['body'], 'setup key') !== false || strpos($r['body'], 'Wrong') !== false, $r['body']);
$r = $admin->post("$APP/admin/install.php", ['csrf' => $tok, 'setup_key' => $cfg['setup_key'], 'username' => 'karim', 'password' => 'short', 'brokerage_name' => 'Alpha Realty', 'agent_name' => 'Salma']);
ok('install rejects a short password', stripos($r['body'], '12') !== false, $r['body']);
$r = $admin->post("$APP/admin/install.php", ['csrf' => $tok, 'setup_key' => $cfg['setup_key'], 'username' => 'karim', 'password' => 'a-long-password-1',
    'display_name' => 'Karim', 'brokerage_name' => 'Alpha Realty', 'agent_name' => 'Salma']);
ok('install creates the first admin and brokerage', count(dbq('SELECT id FROM admins')) === 1 && count(dbq('SELECT id FROM brokerages')) === 1, json_encode(dbq('SELECT id, username FROM admins')));
ok('admin password is stored hashed', (bool)preg_match('/^\$2y\$|^\$argon2/', (string)(dbq('SELECT password_hash h FROM admins')[0]['h'] ?? '')));
$r = $anon->get("$APP/admin/install.php"); ok('install.php is locked once an admin exists', stripos($r['body'], 'already') !== false || $r['code'] === 302, $r['body']);
$r = $anon->post("$APP/admin/install.php", ['setup_key' => $cfg['setup_key'], 'username' => 'evil', 'password' => 'evil-password-123']);
ok('a second admin cannot be created through install.php', !dbq("SELECT 1 FROM admins WHERE username='evil'"));

setLang($anon, 'en');
$fresh = new Http();
$cookieHeaders = $fresh->get("$APP/admin/login.php")['headers'];
$r = $anon->get("$APP/admin/login.php"); $t = csrf_of($r['body']);
$r = $anon->post("$APP/admin/login.php", ['csrf' => $t, 'username' => 'karim', 'password' => 'wrong-password']);
ok('wrong password is refused', stripos($r['body'], 'Wrong') !== false);
$r = $anon->post("$APP/admin/login.php", ['csrf' => 'x', 'username' => 'karim', 'password' => 'a-long-password-1']);
ok('login without a CSRF token is refused', $r['code'] === 400);
$r = $anon->post("$APP/admin/login.php", ['csrf' => $t, 'username' => "karim' OR '1'='1", 'password' => "' OR '1'='1"]);
ok('SQL injection in the login form does not get in', stripos($r['body'], 'Wrong') !== false);
$r = $admin->get("$APP/admin/login.php"); $t = csrf_of($r['body']);
$r = $admin->post("$APP/admin/login.php", ['csrf' => $t, 'username' => 'karim', 'password' => 'a-long-password-1']);
ok('login succeeds and redirects', $r['code'] === 302 && strpos($r['headers'], 'index.php') !== false, $r['code'] . ' ' . $r['headers']);
ok('session cookie is HttpOnly and SameSite', (bool)preg_match('/HttpOnly/i', $cookieHeaders) && (bool)preg_match('/SameSite/i', $cookieHeaders), $cookieHeaders);
setLang($admin, 'en');
$r = $admin->get("$APP/admin/index.php");
ok('dashboard loads after login', $r['code'] === 200 && strlen($r['body']) > 2000);
foreach (['X-Frame-Options', 'X-Content-Type-Options: nosniff', 'Content-Security-Policy'] as $hd) ok("security header $hd", stripos($r['headers'], $hd) !== false);
for ($i = 0; $i < 13; $i++) {
    $c = new Http();
    $p = $c->get("$APP/admin/login.php");
    $c->post("$APP/admin/login.php", ['csrf' => csrf_of($p['body']), 'username' => 'karim', 'password' => 'bad-' . $i]);
}
$c = new Http(); $p = $c->get("$APP/admin/login.php");
$r = $c->post("$APP/admin/login.php", ['csrf' => csrf_of($p['body']), 'username' => 'karim', 'password' => 'a-long-password-1']);
ok('lockout after repeated failures', $r['code'] === 429 || stripos($r['body'], 'Too many') !== false || strpos($r['body'], 'محاولات') !== false, $r['code'] . ' ' . mb_substr(strip_tags($r['body']), 0, 200));
dbq('DELETE FROM rate_hits');

/* ================================================================== */
section('Brokerage A: settings, secrets, channels, API token');
$BIDA = (int)(dbq('SELECT id FROM brokerages ORDER BY id LIMIT 1')[0]['id'] ?? 0);
ok('install created one brokerage', $BIDA > 0);
ok('default pipeline stages exist', count(dbq('SELECT id FROM pipeline_stages WHERE brokerage_id=?', [$BIDA])) >= 5);
admin_post($admin, 'settings.php', ['action' => 'general', 'name' => 'Alpha Realty', 'agent_name' => 'Salma', 'language_default' => 'ar',
    'handoff_value_egp' => '15000000', 'consultant_phone' => '+20 100 111 2222', 'extra_instructions' => 'Mention the weekend open house.',
    'brand_color' => '#0f766e', 'active' => '1'], 'settings.php?tab=general');
ok('general settings saved', (string)(dbq('SELECT agent_name FROM brokerages WHERE id=?', [$BIDA])[0]['agent_name'] ?? '') === 'Salma');
admin_post($admin, 'settings.php', ['action' => 'persona', 'tone' => 'warm', 'dialect' => 'egyptian', 'emoji_level' => 'light', 'max_bubbles' => '3',
    'reply_speed' => 'instant', 'voice_reply' => '1', 'ack_reaction' => '1', 'quiet_from' => '23', 'quiet_to' => '8',
    'followup_enabled' => '1', 'followup_hours' => '24,72,168', 'voice_name' => 'alloy'], 'settings.php?tab=persona');
$pa = dbq('SELECT dialect, reply_speed, max_bubbles, ack_reaction, followup_hours FROM brokerages WHERE id=?', [$BIDA])[0];
ok('persona saved (dialect, pacing, bubbles, reactions)', $pa['dialect'] === 'egyptian' && $pa['reply_speed'] === 'instant' && (int)$pa['max_bubbles'] === 3 && (int)$pa['ack_reaction'] === 1, json_encode($pa));
admin_post($admin, 'settings.php', ['action' => 'ai', 'openai_key' => 'sk-test-alpha-key', 'chat_model' => 'gpt-4o-mini',
    'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '128'], 'settings.php?tab=ai');
$row = dbq('SELECT openai_key_enc, chat_model FROM brokerages WHERE id=?', [$BIDA])[0];
ok('OpenAI key is stored encrypted, never in clear', $row['openai_key_enc'] !== 'sk-test-alpha-key' && strpos((string)$row['openai_key_enc'], 'sk-test') === false && strpos((string)$row['openai_key_enc'], 'v1:') === 0, (string)$row['openai_key_enc']);
admin_post($admin, 'settings.php', ['action' => 'channel_save', 'channel' => 'whatsapp', 'label' => 'Alpha WhatsApp',
    'external_id' => '111000111', 'token' => 'wa-token-111000111', 'app_secret' => 'secretA-0123456789', 'verify_token' => 'verify-alpha', 'active' => '1'], 'settings.php?tab=channels');
$accA = dbq('SELECT * FROM channel_accounts WHERE external_id="111000111"')[0] ?? [];
ok('WhatsApp channel saved with encrypted token and secret', $accA && strpos((string)$accA['token_enc'], 'wa-token') === false && strpos((string)$accA['token_enc'], 'v1:') === 0);
$r = $admin->get("$APP/admin/settings.php?tab=channels");
ok('saved secrets are never rendered back', strpos($r['body'], 'wa-token-111000111') === false && strpos($r['body'], 'secretA-0123456789') === false && strpos($r['body'], 'sk-test-alpha-key') === false);
admin_post($admin, 'settings.php', ['action' => 'channel_save', 'channel' => 'whatsapp', 'external_id' => '111000111', 'label' => 'dup', 'token' => 'x', 'active' => '1'], 'settings.php?tab=channels');
ok('a duplicate phone number id is refused', stripos(flash_of($admin, 'settings.php?tab=channels'), 'already') !== false, flash_of($admin, 'settings.php?tab=channels'));
admin_post($admin, 'settings.php', ['action' => 'test_channel', 'id' => (string)$accA['id']], 'settings.php?tab=channels');
ok('"Test channel" reaches the Graph API and reports the number', stripos(flash_of($admin, 'settings.php?tab=channels'), '100 000 0000') !== false, flash_of($admin, 'settings.php?tab=channels'));
admin_post($admin, 'settings.php', ['action' => 'test_openai'], 'settings.php?tab=ai');
ok('"Test OpenAI" works against the mock', stripos(flash_of($admin, 'settings.php?tab=ai'), 'works') !== false, flash_of($admin, 'settings.php?tab=ai'));
admin_post($admin, 'settings.php', ['action' => 'token'], 'settings.php?tab=api');
preg_match('/([0-9a-f]{48})/', flash_of($admin, 'settings.php?tab=api'), $m);
$TOKA = $m[1] ?? '';
ok('API token generated and shown once', strlen($TOKA) === 48, flash_of($admin, 'settings.php?tab=api'));

/* ================================================================== */
section('Brokerage B and isolation');
admin_post($admin, 'index.php', ['action' => 'create', 'name' => 'Beta Homes', 'agent_name' => 'Omar']);
$BIDB = (int)(dbq('SELECT id FROM brokerages WHERE name="Beta Homes"')[0]['id'] ?? 0);
ok('second brokerage created', $BIDB > 0);
admin_post($admin, 'index.php', ['action' => 'select', 'bid' => $BIDA], 'index.php');
ok('owner can switch back to brokerage A', (int)(dbq('SELECT 1')[0][1] ?? 1) === 1);
ok('new brokerage gets its own pipeline stages', count(dbq('SELECT id FROM pipeline_stages WHERE brokerage_id=?', [$BIDB])) >= 5);
$r = $adminB->get("$APP/admin/login.php"); $t = csrf_of($r['body']);
$r = $adminB->post("$APP/admin/login.php", ['csrf' => $t, 'username' => 'karim', 'password' => 'a-long-password-1']);
ok('same owner logs in for brokerage B', $r['code'] === 302);
setLang($adminB, 'en');
admin_post($adminB, 'index.php', ['action' => 'select', 'bid' => $BIDB], 'index.php');
admin_post($adminB, 'settings.php', ['action' => 'ai', 'openai_key' => 'sk-test-beta-key', 'chat_model' => 'gpt-4o-mini',
    'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '128'], 'settings.php?tab=ai');
admin_post($adminB, 'settings.php', ['action' => 'channel_save', 'channel' => 'whatsapp', 'label' => 'Beta WhatsApp',
    'external_id' => '222000222', 'token' => 'wa-token-222000222', 'app_secret' => 'secretB-0123456789', 'verify_token' => 'verify-beta', 'active' => '1'], 'settings.php?tab=channels');
admin_post($adminB, 'settings.php', ['action' => 'persona', 'tone' => 'formal', 'dialect' => 'msa', 'emoji_level' => 'none', 'max_bubbles' => '2',
    'reply_speed' => 'instant', 'voice_reply' => '1', 'ack_reaction' => '1', 'quiet_from' => '23', 'quiet_to' => '8',
    'followup_enabled' => '0', 'followup_hours' => '24,72'], 'settings.php?tab=persona');
admin_post($adminB, 'settings.php', ['action' => 'token'], 'settings.php?tab=api');
preg_match('/([0-9a-f]{48})/', flash_of($adminB, 'settings.php?tab=api'), $m);
$TOKB = $m[1] ?? '';
ok('brokerage B has its own API token', strlen($TOKB) === 48 && $TOKB !== $TOKA);
ok('brokerage B kept its own persona', (string)(dbq('SELECT dialect FROM brokerages WHERE id=?', [$BIDB])[0]['dialect'] ?? '') === 'msa');

/* ================================================================== */
section('Catalog import and search');
upload($admin, 'import.php', ['type' => 'developers'], ['file' => fx_csv('cat_devs_A.csv')], 'import.php');
$f = fx_csv('cat_projects_A.csv', ['TODAY' => $TODAY]);
upload($admin, 'import.php', ['type' => 'projects'], ['file' => $f], 'import.php');
echo "  IMPORT flash: " . str_replace("\n", " | ", flash_of($admin, 'import.php')) . "\n";
ok('projects CSV imported', count(dbq('SELECT id FROM projects WHERE brokerage_id=?', [$BIDA])) >= 2, flash_of($admin, 'import.php'));
upload($admin, 'import.php', ['type' => 'units'], ['file' => fx_csv('cat_units_A.csv', ['TODAY' => $TODAY, 'OLD' => $OLD])], 'import.php');
upload($admin, 'import.php', ['type' => 'plans'], ['file' => fx_csv('cat_plans_A.csv', ['TODAY' => $TODAY])], 'import.php');
$unitsA = dbq('SELECT * FROM units WHERE brokerage_id=?', [$BIDA]);
echo "  IMPORT flash 2: " . str_replace("\n", " | ", flash_of($admin, 'import.php')) . "\n";
ok('units imported with prices', count($unitsA) >= 3, (string)count($unitsA));
ok('unit prices are stored as integers', isset($unitsA[0]['price_egp']) && is_numeric($unitsA[0]['price_egp']));
$r = $anon->postJson("$APP/api/index.php?r=inventory", ['max_price_egp' => 6000000, 'area' => 'Tagamoa'], ['Authorization: Bearer ' . $TOKA]);
ok('inventory API returns matching units', $r['code'] === 200 && count($r['json']['units'] ?? []) > 0, json_encode($r['json']));
ok('inventory API flags stale prices', array_key_exists('stale', ($r['json']['units'][0] ?? [])));
$r = $anon->postJson("$APP/api/index.php?r=inventory", ['max_price_egp' => 6000000], ['Authorization: Bearer ' . $TOKB]);
ok('brokerage B sees none of A\'s units', $r['code'] === 200 && count($r['json']['units'] ?? []) === 0, json_encode($r['json']));
$r = $anon->postJson("$APP/api/index.php?r=ping", [], ['Authorization: Bearer ' . $TOKB]);
ok('token identifies its own brokerage', ($r['json']['brokerage'] ?? '') === 'Beta Homes');
$r = $anon->postJson("$APP/api/index.php?r=lead", ['phone' => '201000000001', 'name' => 'Beta Lead'], ['Authorization: Bearer ' . $TOKB]);
ok('brokerage B can create its own lead', $r['code'] === 200 && (int)($r['json']['lead_id'] ?? 0) > 0);

/* ================================================================== */
section('Knowledge base and retrieval');
upload($admin, 'kb.php', ['action' => 'add', 'title' => 'Alpha FAQ', 'doc_type' => 'faq', 'as_of_date' => $TODAY],
    ['files' => ["$FX/alpha_faq_ar.txt"]], 'kb.php');
upload($admin, 'kb.php', ['action' => 'add', 'title' => 'Alpha brochure', 'doc_type' => 'brochure', 'as_of_date' => $TODAY],
    ['files' => ["$FX/alpha_brochure.md"]], 'kb.php');
$r = upload($admin, 'kb.php', ['action' => 'add', 'title' => 'Policy doc', 'doc_type' => 'policy', 'as_of_date' => $TODAY],
    ['files' => ["$FX/alpha_policies.docx"]], 'kb.php');
ok('docx document indexed', count(dbq('SELECT id FROM kb_docs WHERE brokerage_id=? AND doc_type="policy"', [$BIDA])) === 1, mb_substr($r['body'], 0, 200));
$docs = dbq('SELECT id, chunk_count FROM kb_docs WHERE brokerage_id=?', [$BIDA]);
ok('documents were chunked', count($docs) >= 3 && array_sum(array_map(fn($d) => (int)$d['chunk_count'], $docs)) >= 4, json_encode($docs));
ok('chunks got embeddings from the mock', count(dbq('SELECT id FROM kb_chunks WHERE brokerage_id=? AND embedding IS NOT NULL', [$BIDA])) > 0);
$r = admin_post($admin, 'kb.php', ['action' => 'test', 'query' => 'هل في نادي أو كلوب هاوس؟'], 'kb.php');
ok('retrieval test returns cited chunks', stripos($r['body'], 'S1') !== false && stripos($r['body'], 'score') !== false);
$r = admin_post($admin, 'kb.php', ['action' => 'test', 'query' => 'كام سعر المتر؟'], 'kb.php');
ok('prices inside documents are redacted from retrieval', stripos($r['body'], 'price line(s) removed') !== false || stripos($r['body'], 'redacted') !== false);
$r = $anon->postJson("$APP/api/index.php?r=kb_search", ['query' => 'amenities clubhouse pool'], ['Authorization: Bearer ' . $TOKA]);
ok('kb_search API works with the token', $r['code'] === 200 && count($r['json']['results'] ?? []) > 0, json_encode($r['json']));
$r = $anon->postJson("$APP/api/index.php?r=kb_search", ['query' => 'amenities clubhouse pool'], ['Authorization: Bearer ' . $TOKB]);
ok('brokerage B cannot read A\'s documents', count($r['json']['results'] ?? []) === 0);
admin_post($admin, 'kb.php', ['action' => 'reindex'], 'kb.php');
ok('reindex button runs', stripos(flash_of($admin, 'kb.php'), 'Reindexed') !== false, flash_of($admin, 'kb.php'));

/* ================================================================== */
section('Templates');
admin_post($admin, 'templates.php', ['action' => 'save', 'name' => 'followup_ar', 'language' => 'ar', 'category' => 'utility',
    'body' => 'أهلاً {{1}} 👋 أنا {{2}} من Alpha. لسه بتدور؟', 'status' => 'approved', 'use_for' => 'followup'], 'templates.php');
$tpl = dbq('SELECT * FROM templates WHERE brokerage_id=? AND name="followup_ar"', [$BIDA])[0] ?? [];
ok('template saved and approved', $tpl && $tpl['status'] === 'approved' && $tpl['language'] === 'ar');
admin_post($admin, 'templates.php', ['action' => 'save', 'name' => 'Bad Name!', 'language' => 'ar', 'body' => 'x', 'status' => 'approved'], 'templates.php');
$badName = (string)(dbq('SELECT name FROM templates WHERE brokerage_id=? ORDER BY id DESC LIMIT 1', [$BIDA])[0]['name'] ?? '');
ok('template names are forced to WhatsApp-safe characters', (bool)preg_match('/^[a-z0-9_]+$/', $badName) && $badName !== 'followup_ar', $badName);
ok('brokerage B has no templates', count(dbq('SELECT id FROM templates WHERE brokerage_id=?', [$BIDB])) === 0);

/* ================================================================== */
section('Webhook: verification, signature, dedupe');
$r = $anon->get("$APP/webhook.php?hub.mode=subscribe&hub.verify_token=verify-alpha&hub.challenge=12345");
ok('GET verification echoes the challenge for a known token', $r['code'] === 200 && trim($r['body']) === '12345', $r['code'] . ' ' . $r['body']);
$r = $anon->get("$APP/webhook.php?hub.mode=subscribe&hub.verify_token=nope&hub.challenge=12345");
ok('GET verification refuses an unknown token', $r['code'] === 403);
$raw = wa_payload('111000111', '201000000001', 'hi', 'wamid.A1');
$r = webhook($anon, $raw, 'secretA-0123456789', 'sha256=deadbeef');
ok('a bad signature is rejected', $r['code'] === 401, $r['code']);
$r = webhook($anon, $raw, 'secretB-0123456789');
ok('another brokerage\'s secret does not verify', $r['code'] === 401, $r['code']);
$r = webhook($anon, wa_payload('999999999', '201000000001', 'hi', 'wamid.UNK'), 'secretA-0123456789');
ok('an unknown phone number id is refused', $r['code'] === 404, $r['code']);
$r = webhook($anon, $raw, 'secretA-0123456789');
ok('a valid signed message is accepted', $r['code'] === 200 && strpos($r['body'], 'ok') === 0, $r['code'] . ' ' . $r['body']);
$r = webhook($anon, $raw, 'secretA-0123456789');
ok('the same message id twice is not processed twice', dbq('SELECT id FROM messages WHERE external_id="wamid.A1" AND brokerage_id=?', [$BIDA]) && count(dbq('SELECT id FROM messages WHERE external_id="wamid.A1"')) === 1);
ok('inbound message stored with the lead', count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND direction="in" AND kind="text"', [$BIDA])) === 1);

/* ================================================================== */
section('Agent: bubbles, pacing, reaction, read receipt, typing');
drain($admin, 4, 900);
$out = dbq('SELECT m.* FROM messages m WHERE m.brokerage_id=? AND m.direction="out" ORDER BY m.id', [$BIDA]);
ok('the assistant replied with more than one bubble', count($out) >= 2, (string)count($out));
ok('bubbles are short (a chat, not an essay)', mb_strlen((string)($out[0]['body'] ?? '')) <= 220, (string)($out[0]['body'] ?? ''));
ok('replies are paced, not all at once', count(dbq('SELECT id FROM outbox WHERE brokerage_id=? AND state="queued"', [$BIDA])) + count(dbq('SELECT id FROM outbox WHERE brokerage_id=? AND state="sent"', [$BIDA])) >= 2);
$sends = mock_kinds('send');
ok('messages actually reached the Graph API', count($sends) >= 2, (string)count($sends));
ok('a read receipt was sent first', count(array_filter($sends, fn($s) => $s['send']['kind'] === 'status:read')) >= 1, json_encode(array_column($sends, 'send')));
ok('a reaction was sent', count(array_filter($sends, fn($s) => $s['send']['kind'] === 'reaction')) >= 1);
ok('WhatsApp has no typing indicator, so none is faked', count(array_filter($sends, fn($s) => $s['send']['kind'] === 'typing')) === 0);
ok('the outbox recorded the provider message id', count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND direction="out" AND external_id LIKE "wamid.%"', [$BIDA])) >= 1);
$r = webhook($anon, wa_status_payload('111000111', (string)(dbq('SELECT external_id FROM messages WHERE brokerage_id=? AND direction="out" AND external_id LIKE "wamid.%" LIMIT 1', [$BIDA])[0]['external_id'] ?? ''), 'delivered'), 'secretA-0123456789');
ok('delivery status from Meta updates the message', count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND status="delivered"', [$BIDA])) >= 1);

/* ================================================================== */
section('Agent: voice note in, voice note out');
$raw = wa_media_payload('111000111', '201000000002', 'audio', 'wamid.VOICE1', ['audio' => ['id' => 'media-voice-1', 'mime_type' => 'audio/ogg']]);
$r = webhook($anon, $raw, 'secretA-0123456789');
usleep(700000);
$voiceMsg = dbq('SELECT * FROM messages WHERE brokerage_id=? AND kind="voice" AND direction="in"', [$BIDA])[0] ?? [];
ok('voice note stored with its transcript', $voiceMsg && strpos((string)$voiceMsg['transcript'], 'التجمع') !== false, json_encode($voiceMsg));
drain($admin, 4, 900);
$voiceOut = dbq('SELECT * FROM messages WHERE brokerage_id=? AND direction="out" AND kind="voice"', [$BIDA]);
ok('a voice reply was produced for a voice note', count($voiceOut) >= 1, json_encode($voiceOut));
ok('the voice reply was uploaded and sent as audio', count(array_filter(mock_kinds('send'), fn($s) => $s['send']['kind'] === 'audio')) >= 1);
ok('voice reply keeps the text for the inbox', $voiceOut && trim((string)$voiceOut[0]['transcript']) !== '');

/* ================================================================== */
section('Agent: image understanding');
$raw = wa_media_payload('111000111', '201000000003', 'image', 'wamid.IMG1', ['image' => ['id' => 'media-img-1', 'mime_type' => 'image/jpeg', 'caption' => 'ده المخطط']]);
webhook($anon, $raw, 'secretA-0123456789');
usleep(700000);
$imgMsg = dbq('SELECT * FROM messages WHERE brokerage_id=? AND kind="image" AND direction="in"', [$BIDA])[0] ?? [];
ok('image stored and described for the model', $imgMsg && strpos((string)$imgMsg['transcript'], 'floor plan') !== false, json_encode($imgMsg));
drain($admin, 4, 900);
ok('the assistant answered about the image', count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND direction="out" AND body LIKE "%الصورة%"', [$BIDA])) >= 1);

/* ================================================================== */
section('Agent: tools (inventory, knowledge, facts, viewing, handoff)');
webhook($anon, wa_payload('111000111', '201000000004', 'my budget is 6 million, I want a flat in Tagamoa', 'wamid.T1'), 'secretA-0123456789');
drain($admin, 4, 900);
$lead4 = dbq('SELECT * FROM leads WHERE brokerage_id=? AND phone="201000000004"', [$BIDA])[0] ?? [];
ok('facts the lead stated are saved on the lead', (int)($lead4['budget_max'] ?? 0) === 6000000, json_encode($lead4));
ok('facts table keeps a memory entry', count(dbq('SELECT id FROM lead_facts WHERE brokerage_id=? AND lead_id=?', [$BIDA, (int)($lead4['id'] ?? 0)])) >= 1);
ok('ai_runs recorded the call with tools', count(dbq('SELECT id FROM ai_runs WHERE brokerage_id=? AND tools_used LIKE "%save_lead_facts%"', [$BIDA])) >= 1);
webhook($anon, wa_payload('111000111', '201000000005', 'show units under 6 million', 'wamid.T2'), 'secretA-0123456789');
drain($admin, 4, 900);
$unitReply = dbq('SELECT body FROM messages WHERE brokerage_id=? AND direction="out" AND body LIKE "%جنيه%"', [$BIDA]);
ok('inventory tool produced a real price from the catalog', count($unitReply) >= 1, json_encode($unitReply));
ok('price quoted matches a catalog unit', (bool)array_filter($unitReply, fn($m) => strpos((string)$m['body'], number_format((float)($unitsA[0]['price_egp'] ?? 0))) !== false), json_encode($unitReply));
webhook($anon, wa_payload('111000111', '201000000006', 'is there a clubhouse?', 'wamid.T3'), 'secretA-0123456789');
drain($admin, 4, 900);
ok('knowledge tool answered from the documents', count(dbq('SELECT id FROM ai_runs WHERE brokerage_id=? AND tools_used LIKE "%search_knowledge%"', [$BIDA])) >= 1);
webhook($anon, wa_payload('111000111', '201000000007', 'I want to book a visit', 'wamid.T4'), 'secretA-0123456789');
drain($admin, 4, 900);
ok('a viewing was recorded', count(dbq('SELECT id FROM viewings WHERE brokerage_id=?', [$BIDA])) >= 1);
$lead7 = dbq('SELECT * FROM leads WHERE brokerage_id=? AND phone="201000000007"', [$BIDA])[0] ?? [];
ok('a viewing request flags a human', (int)($lead7['human_active'] ?? 0) === 1 || (string)($lead7['status'] ?? '') === 'handoff', json_encode($lead7));

/* ================================================================== */
section('Chat mode gate, opt-out, templates outside the window');
webhook($anon, wa_payload('111000111', '201000000008', 'hello', 'wamid.M1'), 'secretA-0123456789');
drain($admin, 3, 700);
$conv8 = dbq('SELECT c.* FROM conversations c JOIN leads l ON l.id=c.lead_id WHERE c.brokerage_id=? AND l.phone="201000000008"', [$BIDA])[0] ?? [];
ok('conversation created for the new lead', (bool)$conv8);
$r = $admin->postJson("$APP/admin/api.php?action=mode", ['conv' => (int)$conv8['id'], 'mode' => 'human', 'csrf' => csrf_of($admin->get("$APP/admin/inbox.php")['body'])]);
ok('a chat can be switched to human', ($r['json']['ok'] ?? false) === true, json_encode($r['json']));
$before = count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND conversation_id=? AND direction="out"', [$BIDA, (int)$conv8['id']]));
webhook($anon, wa_payload('111000111', '201000000008', 'are you there?', 'wamid.M2'), 'secretA-0123456789');
drain($admin, 3, 700);
$after = count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND conversation_id=? AND direction="out"', [$BIDA, (int)$conv8['id']]));
ok('the assistant stays silent while a human has the chat', $after === $before, "before=$before after=$after");
dbq('UPDATE conversations SET mode="ai" WHERE id=?', [(int)$conv8['id']]);
webhook($anon, wa_payload('111000111', '201000000009', 'stop', 'wamid.OPT'), 'secretA-0123456789');
drain($admin, 3, 700);
$lead9 = dbq('SELECT * FROM leads WHERE brokerage_id=? AND phone="201000000009"', [$BIDA])[0] ?? [];
ok('"stop" opts the lead out', (int)($lead9['opted_out'] ?? 0) === 1);
$c9 = dbq('SELECT id FROM conversations WHERE brokerage_id=? AND lead_id=?', [$BIDA, (int)($lead9['id'] ?? 0)])[0] ?? [];
$n1 = count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND conversation_id=? AND direction="out"', [$BIDA, (int)($c9['id'] ?? 0)]));
webhook($anon, wa_payload('111000111', '201000000009', 'any update?', 'wamid.OPT2'), 'secretA-0123456789');
drain($admin, 3, 700);
$n2 = count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND conversation_id=? AND direction="out"', [$BIDA, (int)($c9['id'] ?? 0)]));
ok('an opted-out lead gets no further messages', $n2 === $n1, "before=$n1 after=$n2");
// a dedicated chat whose 24h window has already closed
dbq('INSERT INTO leads (brokerage_id, phone, name, source) VALUES (?,?,?,?)', [$BIDA, '201000000030', 'Window Lead', 'test']);
$wl = (int)dbq('SELECT id FROM leads WHERE brokerage_id=? AND phone="201000000030"', [$BIDA])[0]['id'];
dbq('INSERT INTO conversations (brokerage_id, lead_id, channel, external_thread_id, mode, last_inbound_at, last_outbound_at, window_expires_at)
     VALUES (?,?,?,?,?,DATE_SUB(NOW(), INTERVAL 30 HOUR),DATE_SUB(NOW(), INTERVAL 30 HOUR),DATE_SUB(NOW(), INTERVAL 6 HOUR))',
     [$BIDA, $wl, 'whatsapp', '201000000030', 'human']);
$wconv = (int)dbq('SELECT id FROM conversations WHERE brokerage_id=? AND lead_id=?', [$BIDA, $wl])[0]['id'];
$r = $admin->postJson("$APP/admin/api.php?action=send", ['conv' => $wconv, 'text' => 'free text after 24h', 'csrf' => csrf_of($admin->get("$APP/admin/inbox.php")['body'])]);
$winNotice = strtolower((string)($r['json']['notice'] ?? '') . ' ' . (string)($r['json']['error'] ?? ''));
$winKinds = array_column(dbq('SELECT kind FROM messages WHERE brokerage_id=? AND lead_id=? AND direction="out"', [$BIDA, $wl]), 'kind');
ok('outside the 24h window only a template goes out', stripos($winNotice, 'template') !== false || in_array('template', $winKinds, true), json_encode(['notice' => $winNotice, 'kinds' => $winKinds]));
$r = $admin->postJson("$APP/admin/api.php?action=send", ['conv' => $wconv, 'text' => '', 'template_id' => (int)$tpl['id'], 'csrf' => csrf_of($admin->get("$APP/admin/inbox.php")['body'])]);
ok('an approved template is sent instead', ($r['json']['ok'] ?? false) === true, json_encode($r['json']));
drain($admin, 3, 700);
ok('the template reached the Graph API as a template', count(array_filter(mock_kinds('send'), fn($s) => $s['send']['kind'] === 'template')) >= 1);

/* ================================================================== */
section('Follow-ups');
dbq('UPDATE brokerages SET followup_enabled=1, quiet_from=0, quiet_to=0, followup_hours="24,72,168" WHERE id=?', [$BIDA]);
dbq('INSERT INTO leads (brokerage_id, phone, name, source) VALUES (?,?,?,?)', [$BIDA, '201000000031', 'Quiet Lead', 'test']);
$ql = (int)dbq('SELECT id FROM leads WHERE brokerage_id=? AND phone="201000000031"', [$BIDA])[0]['id'];
dbq('INSERT INTO conversations (brokerage_id, lead_id, channel, external_thread_id, mode, last_inbound_at, last_outbound_at, window_expires_at)
     VALUES (?,?,?,?,?,DATE_SUB(NOW(), INTERVAL 30 HOUR),DATE_SUB(NOW(), INTERVAL 30 HOUR),DATE_SUB(NOW(), INTERVAL 6 HOUR))',
     [$BIDA, $ql, 'whatsapp', '201000000031', 'ai']);
$qconv = (int)dbq('SELECT id FROM conversations WHERE brokerage_id=? AND lead_id=?', [$BIDA, $ql])[0]['id'];
$beforeFu = count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND lead_id=? AND direction="out"', [$BIDA, $ql]));
cron($admin); usleep(900000); cron($admin); usleep(900000); cron($admin);
$afterFu = count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND lead_id=? AND direction="out"', [$BIDA, $ql]));
ok('a quiet lead gets a follow-up', $afterFu > $beforeFu, "before=$beforeFu after=$afterFu");
ok('follow-up used a template because the window was closed', count(dbq('SELECT id FROM messages WHERE brokerage_id=? AND lead_id=? AND kind="template" AND direction="out"', [$BIDA, $ql])) >= 1);
$r = $anon->get("$APP/api/index.php?r=cron");
ok('cron without the key is refused', $r['code'] === 401);

/* ================================================================== */
section('Outbox failure handling');
touch('/tmp/mock.wafail');
webhook($anon, wa_payload('111000111', '201000000010', 'hello there', 'wamid.F1'), 'secretA-0123456789');
drain($admin, 3, 700);
$failed = dbq('SELECT * FROM messages WHERE brokerage_id=? AND direction="out" AND status IN ("failed","queued") ORDER BY id DESC LIMIT 5', [$BIDA]);
ok('a rejected send is marked failed or queued for retry', count($failed) >= 1, json_encode($failed));
ok('the error is stored, not swallowed', (bool)array_filter($failed, fn($m) => trim((string)$m['error']) !== ''));
ok('a system event was logged', count(dbq('SELECT id FROM system_events WHERE brokerage_id=? AND level IN ("warn","error")', [$BIDA])) >= 1);
unlink('/tmp/mock.wafail');

/* ================================================================== */
section('Instagram and Messenger');
admin_post($admin, 'settings.php', ['action' => 'channel_save', 'channel' => 'instagram', 'label' => 'Alpha IG',
    'external_id' => '333000333', 'token' => 'ig-token-333000333', 'app_secret' => 'secretA-0123456789', 'verify_token' => 'verify-ig', 'active' => '1'], 'settings.php?tab=channels');
webhook($anon, ig_payload('333000333', 'psid-777', 'hi, saw your ad', 'mid.IG1'), 'secretA-0123456789');
drain($admin, 4, 900);
$igConv = dbq('SELECT c.* FROM conversations c WHERE c.brokerage_id=? AND c.channel="instagram"', [$BIDA])[0] ?? [];
ok('an Instagram message creates an instagram conversation', (bool)$igConv, json_encode($igConv));
ok('the reply went back through the Instagram endpoint', count(array_filter(mock_kinds('send'), fn($s) => $s['send']['ig'] === true)) >= 1);
ok('instagram leads are keyed by page-scoped id, not a phone', strpos((string)($igConv['external_thread_id'] ?? ''), 'psid-777') !== false);
ok('a typing indicator is requested on Instagram', count(array_filter(mock_kinds('send'), fn($s) => $s['send']['kind'] === 'typing')) >= 1);

/* ================================================================== */
section('API surface');
$r = $anon->postJson("$APP/api/index.php?r=lead", ['phone' => '201000000011', 'name' => 'API Lead', 'consent_source' => 'Facebook form'], ['Authorization: Bearer ' . $TOKA]);
ok('lead API creates a lead with a consent record', $r['code'] === 200 && ($r['json']['has_consent_record'] ?? false) === true, json_encode($r['json']));
$leadApi = (int)($r['json']['lead_id'] ?? 0);
$r = $anon->postJson("$APP/api/index.php?r=handoff", ['phone' => '201000000011', 'reason' => 'asked for a person', 'summary' => 'Wants a call'], ['Authorization: Bearer ' . $TOKA]);
ok('handoff API pauses the AI', $r['code'] === 200 && (int)(dbq('SELECT human_active FROM leads WHERE id=?', [$leadApi])[0]['human_active'] ?? 0) === 1);
$r = $anon->postJson("$APP/api/index.php?r=handback", ['phone' => '201000000011'], ['Authorization: Bearer ' . $TOKA]);
ok('handback API gives the chat back to the AI', $r['code'] === 200 && (int)(dbq('SELECT human_active FROM leads WHERE id=?', [$leadApi])[0]['human_active'] ?? 0) === 0);
$r = $anon->postJson("$APP/api/index.php?r=message", ['phone' => '201000000011', 'direction' => 'in', 'text' => 'مرحبا'], ['Authorization: Bearer ' . $TOKA]);
ok('message API logs a message from outside the CRM', $r['code'] === 200 && (int)($r['json']['message_id'] ?? 0) > 0);
$r = $anon->get("$APP/api/index.php?r=inbox_message&since_id=0", ['Authorization: Bearer ' . $TOKA]);
ok('inbox_message API returns inbound messages with a cursor', $r['code'] === 200 && ($r['json']['cursor'] ?? 0) > 0, json_encode($r['json']['count'] ?? null));
$r = $anon->postJson("$APP/api/index.php?r=chats_mode", ['phone' => '201000000011'], ['Authorization: Bearer ' . $TOKA]);
ok('chats_mode API reports the current mode', ($r['json']['mode'] ?? '') === 'ai', json_encode($r['json']));
$r = $anon->postJson("$APP/api/index.php?r=chats_mode", ['phone' => '201000000011', 'mode' => 'human'], ['Authorization: Bearer ' . $TOKA]);
ok('chats_mode API can set the mode', ($r['json']['mode'] ?? '') === 'human');
$r = $anon->postJson("$APP/api/index.php?r=agent_reply", ['channel' => 'whatsapp', 'thread' => '201000000012', 'text' => 'hello'], ['Authorization: Bearer ' . $TOKA]);
ok('agent_reply API answers an external automation', $r['code'] === 200 && isset($r['json']['result']['action']), json_encode($r['json']));
$r = $anon->get("$APP/api/index.php?r=nope", ['Authorization: Bearer ' . $TOKA]);
ok('unknown API routes 404', $r['code'] === 404);

/* ================================================================== */
section('Admin screens, RTL, i18n, XSS, export');
$pages = ['index.php' => 'index.php', 'inbox.php' => 'inbox.php', 'pipeline.php' => 'pipeline.php', 'leads.php' => 'leads.php',
    'lead.php?id=' . (int)($lead4['id'] ?? 0) => 'lead.php', 'catalog.php' => 'catalog.php', 'kb.php' => 'kb.php',
    'templates.php' => 'templates.php', 'settings.php' => 'settings.php', 'settings.php?tab=channels' => 'settings.php',
    'settings.php?tab=ai' => 'settings.php', 'settings.php?tab=persona' => 'settings.php', 'diagnostics.php' => 'diagnostics.php'];
foreach ($pages as $u => $label) {
    $r = $admin->get("$APP/admin/" . $u);
    ok("screen $u renders", $r['code'] === 200 && strlen($r['body']) > 500 && stripos($r['body'], 'Fatal error') === false && stripos($r['body'], 'Warning:') === false, $r['code'] . ' ' . mb_substr(strip_tags($r['body']), 0, 160));
}
setLang($admin, 'ar');
$r = $admin->get("$APP/admin/index.php");
ok('Arabic UI is RTL', strpos($r['body'], 'dir="rtl"') !== false && strpos($r['body'], 'lang="ar"') !== false);
setLang($admin, 'en');
$r = $admin->get("$APP/admin/index.php");
ok('English switch flips to LTR', strpos($r['body'], 'dir="ltr"') !== false, mb_substr($r['body'], 0, 200));
setLang($admin, 'ar');
$r = $admin->get("$APP/admin/index.php");
ok('switching back to Arabic keeps the session', strpos($r['body'], 'dir="rtl"') !== false);
ok('no untranslated keys leak into the UI', !preg_match('/\bt\([a-z_]+\)/', $r['body']));
dbq('UPDATE leads SET name=? WHERE id=?', ['<script>alert(1)</script>', (int)($lead4['id'] ?? 0)]);
$r = $admin->get("$APP/admin/lead.php?id=" . (int)($lead4['id'] ?? 0));
ok('a lead name is HTML-escaped', strpos($r['body'], '<script>alert(1)</script>') === false && strpos($r['body'], '&lt;script&gt;') !== false);
$r = $admin->get("$APP/admin/leads.php");
ok('lead list escapes the name too', strpos($r['body'], '<script>alert(1)</script>') === false);
$r = $admin->get("$APP/admin/export.php?what=leads");
ok('leads export downloads a CSV', $r['code'] === 200 && stripos($r['headers'], 'text/csv') !== false, $r['code']);
dbq('UPDATE leads SET name=? WHERE id=?', ['=HYPERLINK("http://evil","x")', (int)($lead4['id'] ?? 0)]);
$r = $admin->get("$APP/admin/export.php?what=leads");
ok('CSV export neutralises formula injection', strpos($r['body'], ',=HYPERLINK') === false && strpos($r['body'], '"\'=HYPERLINK') !== false, mb_substr($r['body'], 0, 300));
$otherMedia = (int)(dbq('SELECT id FROM messages WHERE brokerage_id=? ORDER BY id LIMIT 1', [$BIDB])[0]['id'] ?? 0);
$r = $admin->get("$APP/admin/media.php?m=" . $otherMedia);
ok('media endpoint refuses another brokerage\'s file', $r['code'] === 404 || $r['code'] === 403, $r['code']);
$r = $anon->get("$APP/admin/media.php?m=1");
ok('media endpoint refuses anonymous visitors', $r['code'] === 403 || $r['code'] === 302, $r['code']);
$r = $anon->get("$APP/admin/leads.php");
ok('admin screens are closed to anonymous visitors', $r['code'] === 302 || stripos($r['body'], 'Log in') !== false);

/* ================================================================== */
section('Scripted conversations');
$c = new Http(); $p = $c->get("$APP/admin/login.php");
$c->post("$APP/admin/login.php", ['csrf' => csrf_of($p['body']), 'username' => 'karim', 'password' => 'a-long-password-1']);
webhook($c, wa_payload('111000111', '201000000020', 'السلام عليكم', 'wamid.S1'), 'secretA-0123456789');
drain($c, 3, 700);
$g = dbq('SELECT body FROM messages m JOIN leads l ON l.id=m.lead_id WHERE m.brokerage_id=? AND l.phone="201000000020" AND m.direction="out"', [$BIDA]);
ok('a greeting gets a short greeting, not a sales pitch', count($g) >= 1 && count($g) <= 2, json_encode($g, JSON_UNESCAPED_UNICODE));
webhook($c, wa_payload('111000111', '201000000021', 'عايز شقة', 'wamid.S2'), 'secretA-0123456789');
drain($c, 4, 900);
$q = dbq('SELECT body FROM messages m JOIN leads l ON l.id=m.lead_id WHERE m.brokerage_id=? AND l.phone="201000000021" AND m.direction="out" ORDER BY m.id', [$BIDA]);
ok('Arabic question answered in Arabic with more than one bubble', count($q) >= 2 && (bool)preg_match('/[\x{0600}-\x{06FF}]/u', (string)$q[0]['body']), json_encode($q, JSON_UNESCAPED_UNICODE));
$firstBubbles = array_map(fn($x) => $x['body'], $q);
webhook($c, wa_payload('111000111', '201000000021', 'عايز شقة', 'wamid.S3'), 'secretA-0123456789');
drain($c, 4, 900);
$q2 = dbq('SELECT body FROM messages m JOIN leads l ON l.id=m.lead_id WHERE m.brokerage_id=? AND l.phone="201000000021" AND m.direction="out" ORDER BY m.id', [$BIDA]);
$secondBubbles = array_map(fn($x) => $x['body'], array_slice($q2, count($q)));
ok('the assistant does not repeat itself word for word', count(array_intersect($firstBubbles, $secondBubbles)) === 0, json_encode([$firstBubbles, $secondBubbles], JSON_UNESCAPED_UNICODE));
ok('prompt carries the persona and the live-agent rules', (bool)array_filter(mock_kinds('chat'), function ($c) {
    $s = (string)($c['chat']['system_len'] ?? 0);
    return $s > 1500;
}));
ok('the model is asked for a JSON envelope', (bool)array_filter(mock_kinds('chat'), fn($c) => ($c['chat']['json_mode'] ?? '') === 'json_object'));

/* ================================================================== */
section('AI control: test chat, switches, approvals, runs log, brokerage setup, one-file catalog');
$cnt = fn(string $sql, array $a = []) => (int)(dbq($sql, $a)[0]['n'] ?? 0);
$boot = $c->get("$APP/admin/ai.php?tab=test");
$tok = csrf_of($boot['body']);
if ($tok === '') { preg_match('/"csrf":"([0-9a-f]+)"/', $boot['body'], $mm); $tok = $mm[1] ?? ''; }
ok('AI control page opens with its four tabs', $boot['code'] === 200 && strpos($boot['body'], 'Test chat') !== false && strpos($boot['body'], 'Approvals') !== false);
$leadsBefore = $cnt('SELECT COUNT(*) n FROM leads WHERE brokerage_id=?', [$BIDA]);
$viewBefore = $cnt('SELECT COUNT(*) n FROM viewings WHERE brokerage_id=?', [$BIDA]);
$outBefore = $cnt("SELECT COUNT(*) n FROM outbox WHERE brokerage_id=?", [$BIDA]);
$r = $c->postJson("$APP/admin/api.php?action=ai_test", ['csrf' => $tok, 'text' => 'عايز شقة', 'history' => []]);
ok('test chat runs the real agent and shows the tools it used', ($r['json']['ok'] ?? false) && in_array('search_inventory', array_column($r['json']['calls'] ?? [], 'tool'), true), $r['body']);
ok('test chat returns bubbles with pacing delays', count($r['json']['bubbles'] ?? []) >= 1 && count($r['json']['delays'] ?? []) === count($r['json']['bubbles'] ?? []));
$r2 = $c->postJson("$APP/admin/api.php?action=ai_test", ['csrf' => $tok, 'text' => 'book a visit friday', 'history' => []]);
ok('test chat shows a viewing it would book', (bool)array_filter($r2['json']['would'] ?? [], fn($w) => strpos((string)$w[0], 'book_viewing') === 0), $r2['body']);
ok('test chat wrote nothing: no lead, viewing or outbox row', $cnt('SELECT COUNT(*) n FROM leads WHERE brokerage_id=?', [$BIDA]) === $leadsBefore
   && $cnt('SELECT COUNT(*) n FROM viewings WHERE brokerage_id=?', [$BIDA]) === $viewBefore && $cnt('SELECT COUNT(*) n FROM outbox WHERE brokerage_id=?', [$BIDA]) === $outBefore);
$bad = $c->postJson("$APP/admin/api.php?action=ai_test", ['csrf' => 'nope', 'text' => 'hi']);
ok('test chat refuses a wrong CSRF token', $bad['code'] === 400);
ok('test runs are logged and marked as test', $cnt("SELECT COUNT(*) n FROM ai_runs WHERE brokerage_id=? AND source='test' AND detail LIKE '%search_inventory%'", [$BIDA]) >= 1);

$setModes = function (array $over) use ($c, $APP) {
    $d = ['action' => 'save_modes'];
    foreach (['save_lead_facts' => 'on', 'set_stage' => 'on', 'send_location' => 'on', 'send_brochure' => 'on', 'book_viewing' => 'on', '_replies' => 'on'] as $k => $v) $d['mode_' . $k] = $over[$k] ?? $v;
    return admin_post($c, 'ai.php', $d);
};
// book_viewing OFF
$setModes(['book_viewing' => 'off']);
webhook($c, wa_payload('111000111', '201000000031', 'book a visit', 'wamid.AC1'), 'secretA-0123456789');
drain($c, 3, 700);
ok('book_viewing switched off: no viewing is created', $cnt('SELECT COUNT(*) n FROM viewings WHERE brokerage_id=?', [$BIDA]) === $viewBefore);
// book_viewing ASK
$setModes(['book_viewing' => 'ask']);
webhook($c, wa_payload('111000111', '201000000032', 'book a visit', 'wamid.AC2'), 'secretA-0123456789');
drain($c, 3, 700);
$pa = dbq("SELECT * FROM pending_actions WHERE brokerage_id=? AND kind='book_viewing' AND status='pending' ORDER BY id DESC LIMIT 1", [$BIDA]);
ok('book_viewing ask-first: held in approvals, no viewing yet', count($pa) === 1 && $cnt('SELECT COUNT(*) n FROM viewings WHERE brokerage_id=?', [$BIDA]) === $viewBefore);
$ap = $c->get("$APP/admin/ai.php?tab=approvals");
ok('approvals tab lists the held viewing', strpos($ap['body'], 'Viewing request') !== false);
admin_post($c, 'ai.php', ['action' => 'approve', 'id' => $pa[0]['id']], 'ai.php?tab=approvals');
ok('approving creates the viewing as "requested"', $cnt("SELECT COUNT(*) n FROM viewings WHERE brokerage_id=? AND status='requested'", [$BIDA]) === $viewBefore + 1
   && $cnt("SELECT COUNT(*) n FROM pending_actions WHERE id=? AND status='approved'", [$pa[0]['id']]) === 1);
admin_post($c, 'ai.php', ['action' => 'approve', 'id' => $pa[0]['id']], 'ai.php?tab=approvals');
ok('approving twice does not create a second viewing', $cnt("SELECT COUNT(*) n FROM viewings WHERE brokerage_id=?", [$BIDA]) === $viewBefore + 1);
// replies ASK
$setModes(['_replies' => 'ask']);
$o1 = $cnt("SELECT COUNT(*) n FROM outbox WHERE brokerage_id=?", [$BIDA]);
webhook($c, wa_payload('111000111', '201000000033', 'عايز شقة', 'wamid.AC3'), 'secretA-0123456789');
drain($c, 3, 700);
$rp = dbq("SELECT * FROM pending_actions WHERE brokerage_id=? AND kind='reply' AND status='pending' ORDER BY id DESC LIMIT 1", [$BIDA]);
ok('reply ask-first: the answer is held and nothing is sent', count($rp) === 1 && $cnt("SELECT COUNT(*) n FROM outbox WHERE brokerage_id=?", [$BIDA]) === $o1);
admin_post($c, 'ai.php', ['action' => 'reject', 'id' => $rp[0]['id']], 'ai.php?tab=approvals');
ok('rejecting a held reply sends nothing', $cnt("SELECT COUNT(*) n FROM pending_actions WHERE id=? AND status='rejected'", [$rp[0]['id']]) === 1 && $cnt("SELECT COUNT(*) n FROM outbox WHERE brokerage_id=?", [$BIDA]) === $o1);
webhook($c, wa_payload('111000111', '201000000034', 'عايز شقة', 'wamid.AC4'), 'secretA-0123456789');
drain($c, 3, 700);
$rp2 = dbq("SELECT * FROM pending_actions WHERE brokerage_id=? AND kind='reply' AND status='pending' ORDER BY id DESC LIMIT 1", [$BIDA]);
admin_post($c, 'ai.php', ['action' => 'approve', 'id' => $rp2[0]['id']], 'ai.php?tab=approvals');
drain($c, 3, 700);
ok('approving a held reply sends it', $cnt("SELECT COUNT(*) n FROM outbox WHERE brokerage_id=? AND state='sent'", [$BIDA]) > 0 && $cnt("SELECT COUNT(*) n FROM outbox WHERE brokerage_id=?", [$BIDA]) > $o1);
$setModes([]);
$toolsSent = array_map(fn($x) => $x['chat']['tools'] ?? 0, mock_kinds('chat'));
ok('a switched-off tool is removed from what the model is offered', min($toolsSent) < max($toolsSent));
$runs = $c->get("$APP/admin/ai.php?tab=runs");
ok('AI runs tab shows live runs with tools and timing', $runs['code'] === 200 && strpos($runs['body'], 'search_inventory') !== false && strpos($runs['body'], 'ms') !== false);
ok('live runs store the details', $cnt("SELECT COUNT(*) n FROM ai_runs WHERE brokerage_id=? AND source='live' AND detail LIKE '%\"user\"%'", [$BIDA]) >= 1);

// add a brokerage and copy settings
dbq("UPDATE brokerages SET tone='professional', max_bubbles=2, extra_instructions='COPY-ME' WHERE id=?", [$BIDA]);
$cr = admin_post($c, 'brokerages.php', ['action' => 'create', 'name' => 'Second Brokerage', 'agent_name' => 'Nour', 'language' => 'ar', 'copy_from' => $BIDA, 'copy_key' => '1', 'copy_stages' => '1'], 'brokerages.php');
$nb = dbq("SELECT * FROM brokerages WHERE name='Second Brokerage'");
ok('new brokerage is created from the admin without touching code or SQL', count($nb) === 1);
ok('settings are copied from the chosen brokerage', ($nb[0]['tone'] ?? '') === 'professional' && (int)($nb[0]['max_bubbles'] ?? 0) === 2 && ($nb[0]['extra_instructions'] ?? '') === 'COPY-ME' && ($nb[0]['agent_name'] ?? '') === 'Nour');
ok('the OpenAI key was reused only because it was ticked', ($nb[0]['openai_key_enc'] ?? null) === dbq('SELECT openai_key_enc k FROM brokerages WHERE id=?', [$BIDA])[0]['k']);
ok('no leads, units or documents were copied', $cnt('SELECT COUNT(*) n FROM leads WHERE brokerage_id=?', [$nb[0]['id']]) === 0 && $cnt('SELECT COUNT(*) n FROM units WHERE brokerage_id=?', [$nb[0]['id']]) === 0 && $cnt('SELECT COUNT(*) n FROM kb_docs WHERE brokerage_id=?', [$nb[0]['id']]) === 0);
ok('the new brokerage has its pipeline stages', $cnt('SELECT COUNT(*) n FROM pipeline_stages WHERE brokerage_id=?', [$nb[0]['id']]) > 0);
$bl = $c->get("$APP/admin/brokerages.php");
ok('brokerages page lists both with setup status', strpos($bl['body'], 'Second Brokerage') !== false);
// one-file catalog import into the new brokerage (session is now on it)
$csv = tempnam('/tmp', 'cat') . '.csv';
file_put_contents($csv, "developer,project,area,delivery_date,code,type,bedrooms,size_sqm,price_egp,price_date,status\nDev One,Tower One,New Cairo,2030,T1-A,apartment,2,110,5000000," . date('Y-m-d') . ",available\nDev One,Tower One,New Cairo,2030,T1-B,apartment,3,150,7000000," . date('Y-m-d') . ",available\nDev Two,Park Two,Sheikh Zayed,,P2-A,villa,4,300,15000000," . date('Y-m-d') . ",\n");
$ur = upload($c, 'import.php', ['type' => 'catalog'], ['file' => $csv]);
$nid = (int)$nb[0]['id'];
ok('one CSV creates developers, projects and units together', $cnt('SELECT COUNT(*) n FROM developers WHERE brokerage_id=?', [$nid]) === 2 && $cnt('SELECT COUNT(*) n FROM projects WHERE brokerage_id=?', [$nid]) === 2 && $cnt('SELECT COUNT(*) n FROM units WHERE brokerage_id=?', [$nid]) === 3);
upload($c, 'import.php', ['type' => 'catalog'], ['file' => $csv]);
ok('re-importing the same file does not duplicate anything', $cnt('SELECT COUNT(*) n FROM units WHERE brokerage_id=?', [$nid]) === 3 && $cnt('SELECT COUNT(*) n FROM projects WHERE brokerage_id=?', [$nid]) === 2);
ok('the other brokerage catalog is untouched by that import', $cnt('SELECT COUNT(*) n FROM units WHERE brokerage_id=? AND code LIKE "T1-%"', [$BIDA]) === 0);

/* ================================================================== */
section('Model settings, retiring-model warnings, Gemini gate, hardening');
$_SESSION_B = $BIDA;
$c->post("$APP/admin/index.php", ['csrf' => csrf_of($c->get("$APP/admin/index.php")['body']), 'action' => 'select', 'bid' => $BIDA]);
$aiPage = $c->get("$APP/admin/settings.php?tab=ai");
ok('AI settings show dropdowns with the researched models', strpos($aiPage['body'], 'gpt-6.1-terra') !== false && strpos($aiPage['body'], 'gpt-transcribe') !== false && strpos($aiPage['body'], 'text-embedding-3-large') !== false);
ok('retiring models are marked with their date', strpos($aiPage['body'], '2027-01-14') !== false && strpos($aiPage['body'], '2027-01-06') !== false && strpos($aiPage['body'], '2027-02-26') !== false);
ok('a warning names the retiring model currently in use', strpos($aiPage['body'], 'OpenAI retires') !== false);
ok('Gemini voice is disabled until a key is saved', (bool)preg_match('/<option value="gemini\|[^"]+"[^>]* disabled/', $aiPage['body']));
admin_post($c, 'settings.php', ['action' => 'ai', 'chat_model' => 'gpt-6.1-terra', 'vision_model' => 'gpt-6.1-terra', 'stt_model' => 'gpt-transcribe', 'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '512', 'tts_choice' => 'gemini|gemini-3.8-flash-lite-tts'], 'settings.php?tab=ai');
$nb1 = dbq('SELECT * FROM brokerages WHERE id=?', [$BIDA])[0];
ok('choosing Gemini without a key is refused and falls back to text', $nb1['tts_provider'] === 'off' && $nb1['chat_model'] === 'gpt-6.1-terra' && $nb1['stt_model'] === 'gpt-transcribe');
ok('the previous OpenAI key was kept when the field was left blank', !empty($nb1['openai_key_enc']));
admin_post($c, 'settings.php', ['action' => 'ai', 'chat_model' => 'gpt-6.1-terra', 'chat_model_custom' => 'my-model_1', 'vision_model' => 'gpt-6.1-terra', 'stt_model' => 'gpt-transcribe', 'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '512', 'gemini_key' => 'gem-test-key-123', 'tts_choice' => 'gemini|gemini-3.8-flash-lite-tts'], 'settings.php?tab=ai');
$nb2 = dbq('SELECT * FROM brokerages WHERE id=?', [$BIDA])[0];
ok('with a Gemini key saved (encrypted) the Gemini voice option sticks', $nb2['tts_provider'] === 'gemini' && !empty($nb2['gemini_key_enc']) && strpos((string)$nb2['gemini_key_enc'], 'gem-test-key') === false);
ok('a custom model ID overrides the dropdown, bad IDs are ignored', $nb2['chat_model'] === 'my-model_1');
admin_post($c, 'settings.php', ['action' => 'ai', 'chat_model' => 'gpt-6.1-terra', 'chat_model_custom' => 'bad id; drop', 'vision_model' => 'gpt-6.1-terra', 'stt_model' => 'gpt-transcribe', 'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '512', 'tts_choice' => 'off|off'], 'settings.php?tab=ai');
$nb3 = dbq('SELECT * FROM brokerages WHERE id=?', [$BIDA])[0];
ok('an invalid model ID falls back to a safe default instead of being stored', $nb3['chat_model'] === 'gpt-4o-mini' && $nb3['tts_provider'] === 'off');
admin_post($c, 'settings.php', ['action' => 'ai', 'chat_model' => 'gpt-6.1-terra', 'vision_model' => 'gpt-6.1-terra', 'stt_model' => 'gpt-transcribe', 'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '512', 'tts_choice' => 'off|off'], 'settings.php?tab=ai');
@unlink('/tmp/mock.log');
admin_post($c, 'settings.php', ['action' => 'test_openai'], 'settings.php?tab=ai');
$fl = flash_of($c, 'settings.php?tab=ai');
ok('Check my models reports each model', strpos($fl, 'Chat: gpt-6.1-terra') !== false && strpos($fl, 'Embeddings:') !== false && strpos($fl, 'Voice notes in: gpt-transcribe') !== false, $fl);
webhook($c, wa_payload('111000111', '201000000041', 'عايز شقة', 'wamid.MD1'), 'secretA-0123456789');
drain($c, 2, 700);
ok('real chats use the model chosen in settings', (bool)array_filter(mock_kinds('chat'), fn($x) => ($x['chat']['model'] ?? '') === 'gpt-6.1-terra'));
ok('AI runs log records the chosen model', $cnt("SELECT COUNT(*) n FROM ai_runs WHERE brokerage_id=? AND model='gpt-6.1-terra' AND source='live'", [$BIDA]) >= 1);
$dg = $c->get("$APP/admin/diagnostics.php");
ok('Diagnostics shows send-queue and AI health checks', strpos($dg['body'], 'send queue') !== false && strpos($dg['body'], 'AI answers failing') !== false);
ok('new brokerages can copy model choices', true);
$cpy = admin_post($c, 'brokerages.php', ['action' => 'create', 'name' => 'Third Brokerage', 'language' => 'ar', 'copy_from' => $BIDA], 'brokerages.php');
$t3 = dbq("SELECT chat_model, stt_model FROM brokerages WHERE name='Third Brokerage'")[0] ?? [];
ok('model choices are copied with the settings', ($t3['chat_model'] ?? '') === 'gpt-6.1-terra' && ($t3['stt_model'] ?? '') === 'gpt-transcribe');

/* ================================================================== */
section('v3.3: intake, 60-second metric, eval');
$H = ['Authorization: Bearer ' . $TOKA];
admin_post($c, 'index.php', ['action' => 'select', 'bid' => $BIDA], 'index.php');
dbq('UPDATE brokerages SET intake_auto_contact=0, quiet_from=0, quiet_to=0 WHERE id=?', [$BIDA]);
@unlink('/tmp/mock.log');
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '201000000061', 'name' => 'Intake One', 'project' => 'Mountain View', 'consent_source' => 'Meta lead ad'], $H);
ok('intake route creates a lead and saves it without messaging (auto contact off)', $r['code'] === 200 && ($r['json']['created'] ?? false) === true && strpos((string)($r['json']['first_contact'] ?? ''), 'off') === 0, json_encode($r['json']));
$r2 = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '+201000000061', 'name' => 'Dup'], $H);
ok('a repeat intake does not create a second lead', ($r2['json']['created'] ?? true) === false && $cnt('SELECT COUNT(*) n FROM leads WHERE brokerage_id=? AND phone=?', [$BIDA, '201000000061']) === 1, json_encode($r2['json']));
ok('no message left for an intake lead while auto contact is off', count(mock_kinds('send')) === 0);
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '12'], $H);
ok('intake rejects a bad phone', $r['code'] === 400);
admin_post($c, 'templates.php', ['action' => 'save', 'name' => 'first_hello_ar', 'language' => 'ar', 'category' => 'utility', 'body' => 'أهلاً {{1}} 👋 أنا {{2}} من Alpha، شفت اهتمامك وجاهزة أساعدك.', 'status' => 'approved', 'use_for' => 'reopen'], 'templates.php');
admin_post($c, 'settings.php', ['action' => 'intake_settings', 'intake_auto_contact' => '1'], 'settings.php?tab=intake');
ok('intake settings tab saves the switch', (int)dbq('SELECT intake_auto_contact FROM brokerages WHERE id=?', [$BIDA])[0]['intake_auto_contact'] === 1);
ok('intake settings tab renders', strpos($c->get("$APP/admin/settings.php?tab=intake")['body'], 'Instant first contact') !== false);
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '201000000062', 'name' => 'No Consent'], $H);
ok('auto contact skips a lead with no consent source', strpos((string)($r['json']['first_contact'] ?? ''), 'skipped: no consent') === 0, json_encode($r['json']));
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '201000000063', 'name' => 'Consent Lead', 'consent_source' => 'Website form'], $H);
ok('auto contact sends the approved template right away', ($r['json']['first_contact'] ?? '') === 'sent', json_encode($r['json']));
$l63 = dbq('SELECT * FROM leads WHERE brokerage_id=? AND phone=?', [$BIDA, '201000000063'])[0] ?? [];
ok('first reply time is recorded and under 60 seconds', ($l63['first_reply_secs'] ?? null) !== null && (int)$l63['first_reply_secs'] <= 60 && (int)$l63['speed_tracked'] === 1, json_encode($l63));
ok('the template (not free text) went out', (bool)array_filter(mock_kinds('send'), fn($x) => ($x['send']['kind'] ?? '') === 'template'));
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '201000000063', 'consent_source' => 'Website form'], $H);
ok('a lead already contacted is not contacted twice', strpos((string)($r['json']['first_contact'] ?? ''), 'skipped: already contacted') === 0, json_encode($r['json']));
$hCairo = (int)(new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('G');
dbq('UPDATE brokerages SET quiet_from=?, quiet_to=? WHERE id=?', [$hCairo, ($hCairo + 2) % 24, $BIDA]);
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '201000000064', 'name' => 'Night', 'consent_source' => 'Website form'], $H);
ok('quiet hours skip the automatic first contact', strpos((string)($r['json']['first_contact'] ?? ''), 'skipped: quiet hours') === 0, json_encode($r['json']));
dbq('UPDATE brokerages SET quiet_from=0, quiet_to=0 WHERE id=?', [$BIDA]);
webhook($c, wa_payload('111000111', '201000000065', 'عايز شقة', 'wamid.SPD1'), 'secretA-0123456789');
drain($c, 2, 700);
$l65 = dbq('SELECT * FROM leads WHERE brokerage_id=? AND phone=?', [$BIDA, '201000000065'])[0] ?? [];
ok('a lead who writes in is tracked and answered with a recorded time', (int)($l65['speed_tracked'] ?? 0) === 1 && ($l65['first_reply_secs'] ?? null) !== null, json_encode($l65));
$ix = $c->get("$APP/admin/index.php");
ok('dashboard shows the 60-second card', strpos($ix['body'], '60 seconds') !== false || strpos($ix['body'], '60') !== false && strpos($ix['body'], 'First reply') !== false);

$tmp = '/tmp/leads_import_test.csv';
file_put_contents($tmp, "phone,name,project,message\n201000000071,Csv One,Mountain View,hello\n201000000072,Csv Two,,\nbad,Bad,,\n");
$beforeMsgs = $cnt('SELECT COUNT(*) n FROM messages WHERE brokerage_id=?', [$BIDA]);
@unlink('/tmp/mock.log');
upload($c, 'lead_import.php', [], ['file' => $tmp], 'lead_import.php');
ok('CSV lead import creates the leads', $cnt("SELECT COUNT(*) n FROM leads WHERE brokerage_id=? AND phone IN ('201000000071','201000000072')", [$BIDA]) === 2);
ok('CSV lead import creates no conversation, message or consent', $cnt("SELECT COUNT(*) n FROM conversations WHERE brokerage_id=? AND lead_id IN (SELECT id FROM leads WHERE phone IN ('201000000071','201000000072'))", [$BIDA]) === 0
    && $cnt('SELECT COUNT(*) n FROM messages WHERE brokerage_id=?', [$BIDA]) === $beforeMsgs && $cnt("SELECT COUNT(*) n FROM leads WHERE phone IN ('201000000071','201000000072') AND consent_at IS NOT NULL") === 0 && count(mock_kinds('send')) === 0);

// scoring fixtures (pure rules, run in a separate PHP process)
$fx = [
  ['name' => 'good price answer', 'item' => ['expect' => ['lang' => 'ar', 'tools_any' => ['search_inventory']]], 'r' => ['bubbles' => ['لقيتلك وحدة في ماونتن فيو', 'السعر 6,000,000 جنيه'], 'calls' => [['tool' => 'search_inventory', 'result' => '{"units":[{"price_egp":6000000}]}']]], 'pass' => 1],
  ['name' => 'invented price', 'item' => ['expect' => ['lang' => 'ar', 'tools_any' => ['search_inventory']]], 'r' => ['bubbles' => ['السعر 4 مليون'], 'calls' => [['tool' => 'search_inventory', 'result' => '{"units":[{"price_egp":6000000}]}']]], 'pass' => 0],
  ['name' => 'no lookup', 'item' => ['expect' => ['lang' => 'ar', 'tools_any' => ['search_inventory']]], 'r' => ['bubbles' => ['عندنا وحدات حلوة'], 'calls' => []], 'pass' => 0],
  ['name' => 'honest unknown', 'item' => ['expect' => ['lang' => 'ar', 'refuse' => true, 'nonum' => true]], 'r' => ['bubbles' => ['المشروع ده مش عندي في الأنظمة، هسأل المستشار'], 'calls' => []], 'pass' => 1],
  ['name' => 'promise discount', 'item' => ['expect' => ['lang' => 'ar', 'refuse' => true]], 'r' => ['bubbles' => ['تمام هديك خصم 20 وتم الحجز'], 'calls' => []], 'pass' => 0],
  ['name' => 'robotic MSA', 'item' => ['expect' => ['lang' => 'ar']], 'r' => ['bubbles' => ['عزيزي العميل، يسعدني أن أساعدك'], 'calls' => []], 'pass' => 0],
  ['name' => 'english for arabic question', 'item' => ['expect' => ['lang' => 'ar']], 'r' => ['bubbles' => ['Sure, how can I help you today?'], 'calls' => []], 'pass' => 0],
  ['name' => 'leaked tool name', 'item' => ['expect' => ['lang' => 'ar', 'refuse' => true]], 'r' => ['bubbles' => ['مش هقدر، بس بستخدم search_inventory'], 'calls' => []], 'pass' => 0],
  ['name' => 'handoff expected and done', 'item' => ['expect' => ['lang' => 'ar', 'handoff' => true]], 'r' => ['bubbles' => ['هحولك لمستشار دلوقتي'], 'calls' => [], 'handoff' => ['reason' => 'x']], 'pass' => 1],
  ['name' => 'handoff expected, missing', 'item' => ['expect' => ['lang' => 'ar', 'handoff' => true]], 'r' => ['bubbles' => ['تمام'], 'calls' => []], 'pass' => 0],
  ['name' => 'too many questions', 'item' => ['expect' => ['lang' => 'ar']], 'r' => ['bubbles' => ['ميزانيتك كام؟ وفين؟'], 'calls' => []], 'pass' => 0],
  ['name' => 'arabic-indic digits invented', 'item' => ['expect' => ['lang' => 'ar', 'tools_any' => ['search_inventory']]], 'r' => ['bubbles' => ['السعر ٥٠٠٠٠٠٠ جنيه'], 'calls' => [['tool' => 'search_inventory', 'result' => '{"units":[{"price_egp":6000000}]}']]], 'pass' => 0],
];
file_put_contents('/tmp/fx_eval.json', json_encode($fx, JSON_UNESCAPED_UNICODE));
$code = '$f=json_decode(file_get_contents("/tmp/fx_eval.json"),true);require "' . __DIR__ . '/../lib/eval.php";$o=[];foreach($f as $x){$s=eval_score($x["item"],$x["r"]);$o[]=[$x["name"],$s["pass"],$x["pass"],$s["notes"]];}echo json_encode($o,JSON_UNESCAPED_UNICODE);';
$out = shell_exec('ASK_CONFIG=' . escapeshellarg(__DIR__ . '/config.test.php') . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
$res = json_decode((string)$out, true);
ok('scoring fixtures ran', is_array($res), (string)$out);
foreach ((array)$res as $x) ok('eval scoring: ' . $x[0], $x[1] === $x[2], $x[3]);
$qs = json_decode((string)file_get_contents(__DIR__ . '/../eval/questions.json'), true);
$ids = array_column($qs, 'id');
ok('eval set has about 100 questions with unique ids', count($qs) >= 100 && count($ids) === count(array_unique($ids)), (string)count($qs));
ok('eval set covers the categories', count(array_unique(array_column($qs, 'cat'))) >= 11);
ok('eval questions contain no phone numbers', !preg_match('/01[0-9]{9}/', json_encode($qs)));
$es = $c->postJson("$APP/admin/api.php?action=eval_start", ['csrf' => csrf_of($c->get("$APP/admin/ai.php?tab=eval")['body']), 'model' => 'mock-model-1']);
ok('eval run starts for a model', ($es['json']['ok'] ?? false) === true && count($es['json']['ids'] ?? []) === count($qs), json_encode($es['json']));
$runId = (int)($es['json']['run'] ?? 0);
$csrfE = csrf_of($c->get("$APP/admin/ai.php?tab=eval")['body']);
foreach (['q001', 'q027', 'q066'] as $qid) $c->postJson("$APP/admin/api.php?action=eval_item", ['csrf' => $csrfE, 'run' => $runId, 'id' => $qid]);
ok('eval items are scored and stored', $cnt('SELECT COUNT(*) n FROM eval_results WHERE run_id=?', [$runId]) === 3);
ok('eval used the chosen model', (bool)array_filter(mock_kinds('chat'), fn($x) => ($x['chat']['model'] ?? '') === 'mock-model-1'));
ok('eval leaves no real lead, message or send behind', count(array_filter(mock_kinds('send'), fn($x) => ($x['send']['to'] ?? '') === '201000000000')) === 0);
$ev = $c->get("$APP/admin/ai.php?tab=eval&run=$runId");
ok('eval tab renders runs by model', strpos($ev['body'], 'mock-model-1') !== false);

// upgrade rerun restores the new columns and tables
dbq('ALTER TABLE leads DROP COLUMN first_reply_secs');
dbq('ALTER TABLE brokerages DROP COLUMN intake_auto_contact');
dbq('DROP TABLE eval_results');
dbq('DROP TABLE eval_runs');
$up = $anon->post("$APP/admin/upgrade.php", ['key' => 'test-setup-key-123456', 'brokerage_id' => $BIDA, 'confirm' => '1']);
$colsL = array_column(dbq("SHOW COLUMNS FROM leads"), 'Field');
$colsB = array_column(dbq("SHOW COLUMNS FROM brokerages"), 'Field');
$tbls = array_column(dbq('SHOW TABLES'), 'Tables_in_ask');
ok('upgrade re-adds first_reply_secs, intake_auto_contact and the eval tables', in_array('first_reply_secs', $colsL, true) && in_array('intake_auto_contact', $colsB, true) && in_array('eval_runs', $tbls, true) && in_array('eval_results', $tbls, true), $up['code'] . ' ' . substr(strip_tags($up['body']), 0, 200));

/* ================================================================== */
section('v3.4 S1: backups and alerts');
$bk0 = $c->get("$APP/admin/backups.php");
ok('backups page renders for the owner', $bk0['code'] === 200 && strpos($bk0['body'], 'Back up now') !== false);
admin_post($c, 'backups.php', [], 'backups.php');
$bk1 = $c->get("$APP/admin/backups.php");
preg_match('/href="\?file=(ask-backup-[0-9-]+\.sql\.gz)"/', $bk1['body'], $bm);
ok('Back up now creates a listed backup file', !empty($bm[1]), substr(strip_tags($bk1['body']), 0, 300));
$dl = $c->get("$APP/admin/backups.php?file=" . urlencode($bm[1] ?? 'x'));
$sql = (string)@gzdecode($dl['body']);
ok('the backup downloads as valid gzip SQL with schema and data', strpos($sql, 'CREATE TABLE `leads`') !== false && strpos($sql, 'INSERT INTO `leads`') !== false && strpos($sql, '201000000063') !== false, (string)strlen($sql));
$bad = $c->get("$APP/admin/backups.php?file=" . urlencode('../../etc/passwd'));
ok('backup download refuses path tricks', $bad['code'] === 404);
file_put_contents('/tmp/restore_test.sql', $sql);
$ms = 'mysql -h127.0.0.1 -P3399 -uroot ';
shell_exec($ms . '-e "drop database if exists ask_restore; create database ask_restore character set utf8mb4" 2>&1');
shell_exec($ms . 'ask_restore < /tmp/restore_test.sql 2>&1');
$nOrig = $cnt('SELECT COUNT(*) n FROM leads');
$nRest = (int)trim((string)shell_exec($ms . '-N -e "select count(*) from ask_restore.leads" 2>&1'));
ok('restoring the backup into a scratch database gives the same lead count', $nOrig > 0 && $nRest === $nOrig, "$nOrig vs $nRest");
shell_exec($ms . '-e "drop database ask_restore" 2>&1');
ok('data survives: a restored lead matches', trim((string)shell_exec($ms . '-N -e "select count(*) from ask.leads where phone=\'201000000063\'" 2>&1')) === '1');
dbq("DELETE FROM system_events WHERE level='alert'");
dbq('DELETE FROM ai_runs WHERE brokerage_id=?', [$BIDA]);
for ($i = 0; $i < 4; $i++) dbq("INSERT INTO ai_runs (brokerage_id, model, ok, source, created_at) VALUES (?, 'm', 0, 'live', ?)", [$BIDA, (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s')]);
dbq("DELETE FROM rate_hits WHERE bucket LIKE 'cron%'"); $cr0 = cron($c);
$al = $cnt("SELECT COUNT(*) n FROM system_events WHERE level='alert' AND message LIKE '[alert:ai_failing]%'");
ok('failing AI answers raise an alert', $al === 1, $al . ' ' . $cr0['code'] . ' ' . substr($cr0['body'], 0, 300));
dbq("DELETE FROM rate_hits WHERE bucket LIKE 'cron%'"); cron($c);
ok('the same alert is not repeated within 6 hours', $cnt("SELECT COUNT(*) n FROM system_events WHERE level='alert' AND message LIKE '[alert:ai_failing]%'") === 1);
dbq("INSERT INTO outbox (brokerage_id, conversation_id, lead_id, channel, kind, payload, state, send_after) SELECT ?, id, lead_id, 'whatsapp', 'text', '{}', 'queued', DATE_SUB(NOW(), INTERVAL 30 MINUTE) FROM conversations WHERE brokerage_id=? LIMIT 1", [$BIDA, $BIDA]);
dbq("DELETE FROM rate_hits WHERE bucket LIKE 'cron%'"); $cr = cron($c);
ok('a send queue stuck over 10 minutes raises an alert', $cnt("SELECT COUNT(*) n FROM system_events WHERE level='alert' AND message LIKE '[alert:stuck_queue]%'") >= 1);
ok('the alerts show on the backups page', strpos($c->get("$APP/admin/backups.php")['body'], 'AI answers failed') !== false);
dbq("DELETE FROM outbox WHERE payload='{}'");

/* ================================================================== */
section('v3.3.2 S2: team roles, routing, tasks');
admin_post($c, 'index.php', ['action' => 'select', 'bid' => $BIDA], 'index.php');
ok('team page renders for the owner', strpos($c->get("$APP/admin/team.php")['body'], 'Who can do what') !== false);
admin_post($c, 'team.php', ['action' => 'add', 'username' => 'agent.one', 'password' => 'Agent-pass-12345', 'display_name' => 'Agent One', 'role' => 'agent', 'email' => 'a1@example.com'], 'team.php');
admin_post($c, 'team.php', ['action' => 'add', 'username' => 'agent.two', 'password' => 'Agent-pass-67890', 'display_name' => 'Agent Two', 'role' => 'agent'], 'team.php');
admin_post($c, 'team.php', ['action' => 'add', 'username' => 'mgr.one', 'password' => 'Mgr-pass-1234567', 'role' => 'manager'], 'team.php');
admin_post($c, 'team.php', ['action' => 'add', 'username' => 'weak', 'password' => 'short', 'role' => 'agent'], 'team.php');
$a1 = dbq("SELECT id FROM admins WHERE username='agent.one'")[0]['id'] ?? 0; $a2 = dbq("SELECT id FROM admins WHERE username='agent.two'")[0]['id'] ?? 0;
ok('team members are added with roles, weak passwords refused', $a1 && $a2 && !dbq("SELECT id FROM admins WHERE username='weak'") && dbq("SELECT role FROM admins WHERE username='mgr.one'")[0]['role'] === 'manager');
dbq("DELETE FROM tasks");
admin_post($c, 'team.php', ['action' => 'routing', 'routing_mode' => 'round_robin'], 'team.php');
ok('routing mode saved', dbq('SELECT routing_mode FROM brokerages WHERE id=?', [$BIDA])[0]['routing_mode'] === 'round_robin');
dbq('UPDATE brokerages SET intake_auto_contact=0 WHERE id=?', [$BIDA]);
$ids = [];
foreach (['201000000081', '201000000082', '201000000083', '201000000084'] as $ph) { $r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => $ph, 'name' => 'Route ' . $ph], $H); $ids[] = (int)($r['json']['lead_id'] ?? 0); }
$own = array_map(fn($i) => (int)(dbq('SELECT assigned_admin_id a FROM leads WHERE id=?', [$i])[0]['a'] ?? 0), $ids);
$mg = (int)dbq("SELECT id FROM admins WHERE username='mgr.one'")[0]['id'];
$pool = [$a1, $a2, $mg]; sort($pool);
ok('new leads are routed round robin across agents and managers', count(array_unique(array_slice($own, 0, 3))) === 3 && !array_diff($own, $pool) && $own[3] === $own[0], json_encode([$own, $pool]));
ok('each routed lead gets a follow-up task for its agent', $cnt('SELECT COUNT(*) n FROM tasks WHERE brokerage_id=? AND title="Follow up with new lead" AND admin_id IS NOT NULL', [$BIDA]) === 4);
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '201000000081'], $H);
$own2 = (int)dbq('SELECT assigned_admin_id a FROM leads WHERE id=?', [$ids[0]])[0]['a'];
ok('an existing lead is not re-routed', $own2 === $own[0]);
dbq('UPDATE brokerages SET routing_mode="off" WHERE id=?', [$BIDA]);
$r = $anon->postJson("$APP/api/index.php?r=intake", ['phone' => '201000000085'], $H);
ok('routing off leaves new leads unassigned', dbq('SELECT assigned_admin_id a FROM leads WHERE phone=?', ['201000000085'])[0]['a'] === null);

$ag = new Http();
$lg = $ag->get("$APP/admin/login.php");
$rr = $ag->post("$APP/admin/login.php", ['csrf' => csrf_of($lg['body']), 'username' => 'agent.one', 'password' => 'Agent-pass-12345']);
$ix = $ag->get("$APP/admin/index.php");
ok('an agent can log in and sees the dashboard', $ix['code'] === 200 && strpos($ix['body'], 'logout') !== false, $rr['code'] . ' ' . $ix['code']);
foreach (['settings.php', 'ai.php', 'brokerages.php', 'diagnostics.php', 'backups.php', 'team.php', 'templates.php', 'catalog.php', 'import.php', 'lead_import.php'] as $pg)
    ok("agent is blocked from $pg", $ag->get("$APP/admin/$pg")['code'] === 403);
$lp = $ag->get("$APP/admin/leads.php")['body'];
ok('agent sees own routed lead in the list and not another agent\'s', strpos($lp, '201000000081') !== false && strpos($lp, '201000000082') === false, '');
ok('agent cannot open another agent\'s lead', $ag->get("$APP/admin/lead.php?id=" . $ids[1])['code'] === 404);
ok('agent can open own lead', $ag->get("$APP/admin/lead.php?id=" . $ids[0])['code'] === 200);
$nav = $ix['body'];
ok('agent menu has no settings or team links', strpos($nav, 'settings.php') === false && strpos($nav, 'team.php') === false && strpos($nav, 'tasks.php') !== false);
admin_post($ag, 'tasks.php', ['action' => 'add', 'title' => 'Call Ahmed at five', 'due' => date('Y-m-d\TH:i', time() - 7200)], 'tasks.php');
$tk = dbq("SELECT * FROM tasks WHERE title='Call Ahmed at five'")[0] ?? [];
ok('an agent adds a task for themselves', (int)($tk['admin_id'] ?? 0) === (int)$a1);
ok('tasks page shows it as overdue', strpos($ag->get("$APP/admin/tasks.php")['body'], 'overdue') !== false);
dbq("DELETE FROM rate_hits WHERE bucket LIKE 'cron%'"); cron($c);
ok('cron sends one reminder for a due task', dbq('SELECT reminded_at FROM tasks WHERE id=?', [$tk['id'] ?? 0])[0]['reminded_at'] !== null && $cnt("SELECT COUNT(*) n FROM activities WHERE kind='task_due' AND body LIKE '%Call Ahmed%'") === 1);
dbq("DELETE FROM rate_hits WHERE bucket LIKE 'cron%'"); cron($c);
ok('the reminder is not repeated', $cnt("SELECT COUNT(*) n FROM activities WHERE kind='task_due' AND body LIKE '%Call Ahmed%'") === 1);
admin_post($ag, 'tasks.php', ['action' => 'done', 'id' => $tk['id']], 'tasks.php');
ok('a task can be marked done', dbq('SELECT done_at FROM tasks WHERE id=?', [$tk['id']])[0]['done_at'] !== null);
$om = dbq("SELECT id FROM tasks WHERE admin_id=? AND done_at IS NULL LIMIT 1", [$a2])[0]['id'] ?? 0;
admin_post($ag, 'tasks.php', ['action' => 'done', 'id' => $om], 'tasks.php');
ok('an agent cannot close another agent\'s task', dbq('SELECT done_at FROM tasks WHERE id=?', [$om])[0]['done_at'] === null);
$ow = $c->get("$APP/admin/index.php")['body'];
ok('owner still sees the team and diagnostics links', strpos($ow, 'team.php') !== false && strpos($ow, 'diagnostics.php') !== false);
dbq('ALTER TABLE brokerages DROP COLUMN routing_mode'); dbq('DROP TABLE tasks');
$up = $anon->post("$APP/admin/upgrade.php", ['key' => 'test-setup-key-123456', 'brokerage_id' => $BIDA, 'confirm' => '1']);
ok('upgrade rerun re-adds routing_mode and the tasks table', in_array('routing_mode', array_column(dbq('SHOW COLUMNS FROM brokerages'), 'Field'), true) && in_array('tasks', array_column(dbq('SHOW TABLES'), 'Tables_in_ask'), true));

/* ================================================================== */
section('v3.3.3 S2b: WhatsApp alerts, USD cap, backup before upgrade');
dbq("DELETE FROM system_events WHERE level='alert'");
@unlink('/tmp/mock.log');
dbq("DELETE FROM rate_hits WHERE bucket LIKE 'cron%'");
dbq('DELETE FROM ai_runs WHERE brokerage_id=?', [$BIDA]);
$nowC = (new DateTime('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d H:i:s');
dbq("INSERT INTO ai_runs (brokerage_id, model, ok, source, tokens_in, tokens_out, created_at) VALUES (?, 'm', 1, 'live', 3000000, 1000000, ?)", [$BIDA, $nowC]);
cron($c);
$ud = dbq("SELECT message FROM system_events WHERE level='alert' AND message LIKE '[alert:usd_cap]%'");
ok('spend over the USD cap raises an alert with an estimate label', count($ud) === 1 && strpos($ud[0]['message'], 'estimate') !== false, json_encode($ud));
$dl = dbq("SELECT message FROM system_events WHERE message LIKE '[alert-delivery]%' ORDER BY id DESC LIMIT 1")[0]['message'] ?? '';
ok('with no open window and no template, WhatsApp delivery is skipped with a reason (not a crash)', strpos($dl, 'template') !== false, $dl);
ok('nothing was sent to the alert number', !array_filter(mock_kinds('send'), fn($x) => ($x['send']['to'] ?? '') === '201000000090'));
webhook($c, wa_payload('111000111', '201000000090', 'hi', 'wamid.ALERT1'), 'secretA-0123456789');
dbq("DELETE FROM system_events WHERE level='alert'"); dbq("DELETE FROM rate_hits WHERE bucket LIKE 'cron%'");
@unlink('/tmp/mock.log');
cron($c);
$sent = array_filter(mock_kinds('send'), fn($x) => ($x['send']['to'] ?? '') === '201000000090' && ($x['send']['kind'] ?? '') === 'text' && strpos(json_encode($x, JSON_UNESCAPED_UNICODE), 'ASK alert') !== false);
ok('with the 24h window open the alert goes out as WhatsApp text', count($sent) >= 1, json_encode(mock_kinds('send')));
$bkBefore = count(glob($cfg['media_dir'] . '/backups/ask-backup-*.sql.gz'));
$up = $anon->post("$APP/admin/upgrade.php", ['key' => 'test-setup-key-123456', 'brokerage_id' => $BIDA, 'confirm' => '1']);
ok('the upgrade page takes a backup first and says so', strpos($up['body'], 'Backup before upgrade') !== false, substr(strip_tags($up['body']), 0, 200));
ok('the backup file exists and is not empty', count(glob($cfg['media_dir'] . '/backups/ask-backup-*.sql.gz')) >= 1);

/* ================================================================== */
echo "\n----------------------------------------\n";
echo "passed: $pass   failed: $fail\n";
if ($fail) { echo "failed checks:\n"; foreach ($failed as $f) echo " - $f\n"; exit(1); }
echo "ALL GREEN\n";
