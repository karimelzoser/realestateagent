<?php
// End-to-end test runner. Usage: see tests/README.md. Talks to a real app over HTTP and a real MySQL/MariaDB.
$APP = getenv('APP_URL') ?: 'http://127.0.0.1:8081'; $MOCK = 'http://127.0.0.1:8082';
$cfg = require __DIR__ . '/config.test.php';
$pdo = new PDO("mysql:host={$cfg['db_host']};port={$cfg['db_port']};dbname={$cfg['db_name']};charset=utf8mb4", $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
function dbq($sql, $p = []) { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(); }
$pass = 0; $fail = 0; $failed = [];
function ok($name, $cond, $detail = '') { global $pass, $fail, $failed; if ($cond) { $pass++; echo "  ok   $name\n"; } else { $fail++; $failed[] = $name; echo "  FAIL $name" . ($detail !== '' ? "  -> " . substr((string)$detail, 0, 300) : '') . "\n"; } }
function section($t) { echo "\n== $t\n"; }
class Http {
    public $jar; function __construct() { $this->jar = tempnam('/tmp', 'jar'); }
    function req($method, $url, $body = null, $headers = [], $multipart = false) {
        $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_HEADER => 1, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart || is_string($body) ? $body : http_build_query($body));
        $r = curl_exec($ch); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        return ['code' => $code, 'headers' => substr((string)$r, 0, $hs), 'body' => substr((string)$r, $hs), 'json' => json_decode(substr((string)$r, $hs), true)];
    }
    function get($u, $h = []) { return $this->req('GET', $u, null, $h); }
    function post($u, $b, $h = []) { return $this->req('POST', $u, $b, $h); }
    function postJson($u, $b, $h = []) { return $this->req('POST', $u, json_encode($b), array_merge(['Content-Type: application/json'], $h)); }
}
function csrf_of($html) { return preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m) ? $m[1] : ''; }
function admin_post(Http $c, $page, $data, $tokenPage = null) { global $APP; $p = $c->get("$APP/admin/" . ($tokenPage ?? $page)); $data['csrf'] = csrf_of($p['body']); return $c->post("$APP/admin/$page", $data); }
function flash_of($c) { global $APP; $r = $c->get("$APP/admin/index.php"); return preg_match('/class="flash [a-z]+">(.*?)<\/div>/s', $r['body'], $m) ? html_entity_decode(strip_tags($m[1])) : ''; }
function upload(Http $c, $page, $fields, $files, $tokenPage = null) {
    global $APP; $p = $c->get("$APP/admin/" . ($tokenPage ?? $page)); $fields['csrf'] = csrf_of($p['body']);
    foreach ($files as $k => $paths) { foreach ((array)$paths as $i => $path) $fields[(is_array($paths) ? $k . "[$i]" : $k)] = new CURLFile($path, null, basename($path)); }
    return $c->req('POST', "$APP/admin/$page", $fields, [], true);
}
function mocklog() { $f = '/tmp/mock.log'; return is_file($f) ? array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", file_get_contents($f)))) : []; }
function wa_payload($pid, $from, $text, $id, $name = 'Lead') { return json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '1', 'phone_number_id' => $pid], 'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]], 'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string)time(), 'type' => 'text', 'text' => ['body' => $text]]]]]]]]], JSON_UNESCAPED_UNICODE); }
function webhook($c, $raw, $secret, $sigOverride = null) { global $APP; $sig = $sigOverride ?? 'sha256=' . hash_hmac('sha256', $raw, $secret); $r = $c->req('POST', "$APP/webhook.php", $raw, ['Content-Type: application/json', 'X-Hub-Signature-256: ' . $sig]); if ($r['code'] === 200) usleep(700000); return $r; }
$FX = __DIR__ . '/fixtures';
function fx_csv($name, $repl = []) { global $FX; $s = file_get_contents("$FX/$name"); foreach ($repl as $k => $v) $s = str_replace('{' . $k . '}', $v, $s); $t = tempnam('/tmp', 'fx') . '.csv'; file_put_contents($t, $s); return $t; }
$TODAY = date('Y-m-d'); $OLD = date('Y-m-d', time() - 10 * 86400);
$admin = new Http(); $anon = new Http();

section('Exposure and install gating');
$r = $anon->get("$APP/admin/index.php"); ok('before install, admin redirects to install', in_array($r['code'], [302, 200]) && (strpos($r['headers'], 'install.php') !== false || strpos($r['body'], 'Setup') !== false), $r['code']);
$r = $anon->get("$APP/api/index.php?r=ping"); ok('API without token refused', $r['code'] >= 400);
$ins = $admin->get("$APP/admin/install.php"); $tok = csrf_of($ins['body']);
$r = $admin->post("$APP/admin/install.php", ['csrf' => 'bad', 'setup_key' => $cfg['setup_key'], 'username' => 'karim', 'password' => 'a-long-password-1']); ok('install rejects bad CSRF', $r['code'] === 400);
$r = $admin->post("$APP/admin/install.php", ['csrf' => $tok, 'setup_key' => 'wrong-key-wrong-key', 'username' => 'karim', 'password' => 'a-long-password-1']); ok('install rejects wrong setup key', strpos($r['body'], 'Wrong setup key') !== false);
$r = $admin->post("$APP/admin/install.php", ['csrf' => $tok, 'setup_key' => $cfg['setup_key'], 'username' => 'karim', 'password' => 'short']); ok('install rejects short password', strpos($r['body'], '12 characters') !== false);
$r = $admin->post("$APP/admin/install.php", ['csrf' => $tok, 'setup_key' => $cfg['setup_key'], 'username' => 'karim', 'password' => 'a-long-password-1']); ok('install succeeds', strpos($r['body'], 'Installed') !== false, $r['body']);
$r = $anon->get("$APP/admin/install.php"); ok('install is locked after first admin', strpos($r['body'], 'Already installed') !== false);
$r = $anon->post("$APP/admin/install.php", ['setup_key' => $cfg['setup_key'], 'username' => 'evil', 'password' => 'evil-password-123']); ok('cannot create second admin via install', strpos($r['body'], 'Already installed') !== false && !dbq("SELECT 1 FROM admins WHERE username='evil'"));
ok('admin password stored hashed', (bool)preg_match('/^\$2y\$|^\$argon2/', dbq('SELECT password_hash h FROM admins')[0]['h']));

section('Login, lockout, session, CSRF');
$r = $anon->get("$APP/admin/index.php"); ok('admin pages redirect anonymous to login', $r['code'] === 302 || strpos($r['body'], 'Log in') !== false);
$r = $anon->get("$APP/admin/login.php"); $t = csrf_of($r['body']);
$r = $anon->post("$APP/admin/login.php", ['csrf' => $t, 'username' => 'karim', 'password' => 'wrong-password']); ok('wrong password refused', strpos($r['body'], 'Wrong username') !== false);
$r = $anon->post("$APP/admin/login.php", ['csrf' => 'x', 'username' => 'karim', 'password' => 'a-long-password-1']); ok('login without CSRF token refused', $r['code'] === 400);
$r = $anon->post("$APP/admin/login.php", ['csrf' => $t, 'username' => "karim' OR '1'='1", 'password' => "' OR '1'='1"]); ok('SQL injection in login refused', strpos($r['body'], 'Wrong username') !== false);
$r = $admin->get("$APP/admin/login.php"); $t = csrf_of($r['body']);
$r = $admin->post("$APP/admin/login.php", ['csrf' => $t, 'username' => 'karim', 'password' => 'a-long-password-1']); ok('login succeeds', $r['code'] === 302 && strpos($r['headers'], 'index.php') !== false, $r['code']);
ok('session cookie is HttpOnly + SameSite', (bool)preg_match('/Set-Cookie: askcrm=.*HttpOnly/i', $r['headers']) && (bool)preg_match('/SameSite=Strict/i', $r['headers']), $r['headers']);
$r = $admin->get("$APP/admin/index.php"); ok('logged-in admin sees dashboard', strpos($r['body'], 'Brokerage companies') !== false);
foreach (['X-Frame-Options: DENY', 'X-Content-Type-Options: nosniff', 'Content-Security-Policy'] as $hd) ok("security header $hd", stripos($r['headers'], $hd) !== false);
$r = $admin->post("$APP/admin/index.php", ['action' => 'create', 'name' => 'NoCsrf']); ok('state-changing POST without CSRF rejected', $r['code'] === 400 && !dbq("SELECT 1 FROM brokerages WHERE name='NoCsrf'"));
// lockout (separate client so the admin session stays valid)
$bad = new Http(); for ($i = 0; $i < 9; $i++) { $p = $bad->get("$APP/admin/login.php"); $r = $bad->post("$APP/admin/login.php", ['csrf' => csrf_of($p['body']), 'username' => 'karim', 'password' => 'nope-nope-nope' . $i]); }
$p = $bad->get("$APP/admin/login.php"); $r = $bad->post("$APP/admin/login.php", ['csrf' => csrf_of($p['body']), 'username' => 'karim', 'password' => 'a-long-password-1']);
ok('login locked after repeated failures (even with right password)', strpos($r['body'], 'Too many failed') !== false);
dbq("DELETE FROM rate_hits");

section('Brokerages and settings (A and B)');
admin_post($admin, 'index.php', ['action' => 'create', 'name' => 'Alpha <script>alert(1)</script> Realty', 'agent_name' => 'Salma']);
$A = dbq("SELECT * FROM brokerages WHERE name LIKE 'Alpha%'")[0] ?? null; ok('brokerage A created', (bool)$A);
$r = $admin->get("$APP/admin/brokerage.php"); ok('brokerage name is HTML-escaped (XSS)', strpos($r['body'], '<script>alert(1)</script>') === false && strpos($r['body'], '&lt;script&gt;') !== false);
admin_post($admin, 'brokerage.php', ['action' => 'general', 'name' => 'Alpha Realty', 'agent_name' => 'Salma', 'language_default' => 'ar', 'handoff_value_egp' => '15,000,000', 'consultant_phone' => '+20 100 111 2222', 'extra_instructions' => 'Mention the weekend open house.', 'active' => '1']);
$A = dbq('SELECT * FROM brokerages WHERE id=?', [$A['id']])[0]; ok('general settings saved + phone normalised', $A['consultant_phone'] === '201001112222' && (int)$A['handoff_value_egp'] === 15000000, json_encode($A));
admin_post($admin, 'brokerage.php', ['action' => 'whatsapp', 'wa_phone_number_id' => '111000111', 'wa_token' => 'wa-token-111000111', 'wa_app_secret' => 'secretA-0123456789']);
admin_post($admin, 'brokerage.php', ['action' => 'openai', 'openai_key' => 'sk-test-alpha-key', 'chat_model' => 'gpt-4o-mini', 'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '128']);
$A = dbq('SELECT * FROM brokerages WHERE id=?', [$A['id']])[0];
ok('secrets encrypted at rest (no plaintext)', strpos($A['wa_token_enc'], 'wa-token') === false && strpos($A['wa_app_secret_enc'], 'secretA') === false && strpos($A['openai_key_enc'], 'sk-test') === false && strpos($A['openai_key_enc'], 'v1:') === 0);
$r = $admin->get("$APP/admin/brokerage.php"); ok('secrets never rendered back', strpos($r['body'], 'wa-token-111') === false && strpos($r['body'], 'secretA') === false && strpos($r['body'], 'sk-test-alpha') === false);
admin_post($admin, 'brokerage.php', ['action' => 'whatsapp', 'wa_phone_number_id' => '111000111', 'wa_token' => '', 'wa_app_secret' => '']);
$A2 = dbq('SELECT wa_token_enc FROM brokerages WHERE id=?', [$A['id']])[0]; ok('empty secret field keeps existing secret', $A2['wa_token_enc'] === $A['wa_token_enc']);
admin_post($admin, 'brokerage.php', ['action' => 'whatsapp', 'wa_phone_number_id' => 'abc; DROP TABLE x']); ok('bad phone number id rejected', strpos(flash_of($admin), 'digits only') !== false);
admin_post($admin, 'brokerage.php', ['action' => 'test_openai']); ok('"Test OpenAI" button works against mock', strpos(flash_of($admin), 'OpenAI works') !== false);
admin_post($admin, 'brokerage.php', ['action' => 'test_wa']); ok('"Test WhatsApp" button works against mock', strpos(flash_of($admin), 'WhatsApp token works') !== false);
admin_post($admin, 'brokerage.php', ['action' => 'token']); $f = flash_of($admin); preg_match('/([0-9a-f]{48})/', $f, $m); $TOKA = $m[1] ?? '';
ok('API token generated, shown once', strlen($TOKA) === 48);
$A = dbq('SELECT * FROM brokerages WHERE id=?', [$A['id']])[0]; ok('API token stored only as hash', $A['api_token_hash'] === hash('sha256', $TOKA) && $A['api_token_hash'] !== $TOKA);
ok('token not shown again on reload', strpos(flash_of($admin), $TOKA) === false && strpos($admin->get("$APP/admin/brokerage.php")['body'], $TOKA) === false);
// brokerage B
admin_post($admin, 'index.php', ['action' => 'create', 'name' => 'Beta Properties', 'agent_name' => 'Omar']);
$B = dbq("SELECT * FROM brokerages WHERE name='Beta Properties'")[0]; ok('brokerage B created', (bool)$B);
admin_post($admin, 'brokerage.php', ['action' => 'general', 'name' => 'Beta Properties', 'agent_name' => 'Omar', 'language_default' => 'en', 'handoff_value_egp' => '0', 'consultant_phone' => '201002223333', 'extra_instructions' => '', 'active' => '1']);
admin_post($admin, 'brokerage.php', ['action' => 'whatsapp', 'wa_phone_number_id' => '111000111', 'wa_token' => 'x', 'wa_app_secret' => 'y']); ok('duplicate phone number ID across brokerages refused', strpos(flash_of($admin), 'already used') !== false);
admin_post($admin, 'brokerage.php', ['action' => 'whatsapp', 'wa_phone_number_id' => '222000222', 'wa_token' => 'wa-token-222000222', 'wa_app_secret' => 'secretB-9876543210']);
admin_post($admin, 'brokerage.php', ['action' => 'openai', 'openai_key' => 'sk-test-beta-key', 'chat_model' => 'gpt-4o-mini', 'embedding_model' => 'text-embedding-3-small', 'embedding_dims' => '128']);
admin_post($admin, 'brokerage.php', ['action' => 'token']); preg_match('/([0-9a-f]{48})/', flash_of($admin), $m); $TOKB = $m[1] ?? '';
$B = dbq('SELECT * FROM brokerages WHERE id=?', [$B['id']])[0];
ok('two different API tokens', $TOKA !== $TOKB && $TOKB !== '');
$bid = [$A['id'], $B['id']];
$admin->post("$APP/admin/index.php", ['action' => 'select', 'id' => $A['id'], 'csrf' => csrf_of($admin->get("$APP/admin/index.php")['body'])]);

section('CSV import, catalog');
$sel = function ($id) use ($admin, $APP) { $admin->post("$APP/admin/index.php", ['action' => 'select', 'id' => $id, 'csrf' => csrf_of($admin->get("$APP/admin/index.php")['body'])]); };
$imp = function ($type, $file) use ($admin) { $r = upload($admin, 'import.php', ['type' => $type], ['file' => $file]); return html_entity_decode(strip_tags(preg_replace('/<style.*?<\/style>/s', '', $r['body']))); };
$sel($A['id']);
$imp('developers', "$FX/cat_devs_A.csv"); $imp('projects', "$FX/cat_projects_A.csv");
$out = $imp('units', fx_csv('cat_units_A.csv', ['TODAY' => $TODAY, 'OLD' => $OLD])); ok('units CSV imported', strpos($out, 'Imported 5 rows') !== false, $out);
$imp('plans', fx_csv('cat_plans_A.csv', ['TODAY' => $TODAY]));
ok('A has 5 units, 2 projects, 1 plan', (int)dbq('SELECT COUNT(*) c FROM units WHERE brokerage_id=?', [$A['id']])[0]['c'] === 5 && (int)dbq('SELECT COUNT(*) c FROM projects WHERE brokerage_id=?', [$A['id']])[0]['c'] === 2 && (int)dbq('SELECT COUNT(*) c FROM payment_plans WHERE brokerage_id=?', [$A['id']])[0]['c'] === 1);
$before = (int)dbq('SELECT COUNT(*) c FROM units')[0]['c'];
$out = $imp('units', "$FX/cat_units_bad.csv"); ok('bad CSV rejected with line errors', stripos($out, 'Nothing was imported') !== false && strpos($out, 'Line 2') !== false && strpos($out, 'Line 3') !== false, $out);
ok('bad CSV imported nothing (all-or-nothing)', (int)dbq('SELECT COUNT(*) c FROM units')[0]['c'] === $before);
$out = $imp('units', fx_csv('cat_units_A.csv', ['TODAY' => $TODAY, 'OLD' => $OLD])); ok('re-import updates, not duplicates', (int)dbq('SELECT COUNT(*) c FROM units WHERE brokerage_id=?', [$A['id']])[0]['c'] === 5);
$out = $imp('units', "$FX/malware.exe"); ok('binary file as CSV rejected cleanly', stripos($out, 'Nothing was imported') !== false || stripos($out, 'missing') !== false, $out);
$sel($B['id']); $imp('projects', "$FX/cat_projects_B.csv"); $imp('units', fx_csv('cat_units_B.csv', ['TODAY' => $TODAY]));
$out = $imp('units', fx_csv('cat_units_A.csv', ['TODAY' => $TODAY, 'OLD' => $OLD])); ok('B cannot import units into A\'s projects (project lookup is per brokerage)', stripos($out, 'not found') !== false && (int)dbq('SELECT COUNT(*) c FROM units WHERE brokerage_id=?', [$B['id']])[0]['c'] === 1, $out);
// manual catalog add and cross-brokerage ids
$pidA = (int)dbq("SELECT id FROM projects WHERE brokerage_id=? AND name='Badya'", [$A['id']])[0]['id'];
admin_post($admin, 'catalog.php', ['action' => 'unit', 'project_id' => $pidA, 'code' => 'X', 'type' => 'villa', 'bedrooms' => '4', 'size_sqm' => '300', 'price_egp' => '1', 'price_date' => $TODAY, 'status' => 'available']);
ok('brokerage B cannot attach a unit to A\'s project via catalog form', !dbq("SELECT 1 FROM units WHERE code='X'"));
$uidA = (int)dbq("SELECT id FROM units WHERE brokerage_id=? LIMIT 1", [$A['id']])[0]['id']; $pbefore = dbq('SELECT price_egp FROM units WHERE id=?', [$uidA])[0]['price_egp'];
admin_post($admin, 'catalog.php', ['action' => 'unit_update', 'id' => $uidA, 'price_egp' => '1', 'price_date' => $TODAY, 'status' => 'sold']);
ok('B cannot update A\'s unit by id', dbq('SELECT price_egp FROM units WHERE id=?', [$uidA])[0]['price_egp'] === $pbefore);
admin_post($admin, 'catalog.php', ['action' => 'del', 'table' => 'units', 'id' => $uidA]); ok('B cannot delete A\'s unit by id', (bool)dbq('SELECT 1 FROM units WHERE id=?', [$uidA]));
$r = $admin->get("$APP/admin/lead.php?id=999999"); ok('lead page for unknown/foreign id does not leak', strpos($r['body'], 'Phone:') === false);
$sel($A['id']);

section('Knowledge base upload, chunking, retrieval (brokerage A)');
$r = upload($admin, 'kb.php', ['action' => 'add', 'doc_type' => 'brochure', 'as_of_date' => $TODAY, 'title' => ''], ['files' => ["$FX/alpha_brochure.md", "$FX/alpha_faq_ar.txt", "$FX/alpha_policies.docx", "$FX/alpha_locations.pdf", "$FX/alpha_amenities.csv"]]);
$f = flash_of($admin); echo "     " . str_replace("\n", "\n     ", $f) . "\n";
ok('five files uploaded (md, txt, docx, pdf, csv)', (int)dbq('SELECT COUNT(*) c FROM kb_docs WHERE brokerage_id=?', [$A['id']])[0]['c'] === 5);
ok('all chunks embedded via brokerage A\'s OpenAI key', (int)dbq('SELECT COUNT(*) c FROM kb_chunks WHERE brokerage_id=? AND embedding IS NULL', [$A['id']])[0]['c'] === 0 && (int)dbq('SELECT COUNT(*) c FROM kb_chunks WHERE brokerage_id=?', [$A['id']])[0]['c'] >= 8);
ok('embedding calls used A\'s key', count(array_filter(mocklog(), fn($e) => isset($e['embed']) && $e['embed']['auth'] === 'Bearer sk-test-alpha-key')) > 0);
$out = upload($admin, 'kb.php', ['action' => 'add'], ['files' => ["$FX/malware.exe"]]); ok('unsupported file type rejected', stripos(flash_of($admin), 'malware.exe') !== false);
$docs = dbq('SELECT title, doc_type, language, project_id FROM kb_docs WHERE brokerage_id=?', [$A['id']]);
ok('Arabic doc language detected', (bool)array_filter($docs, fn($d) => $d['language'] === 'ar'));
ok('project auto-tagged from text', (int)dbq('SELECT COUNT(*) c FROM kb_chunks WHERE brokerage_id=? AND project_id IS NOT NULL', [$A['id']])[0]['c'] > 0);
ok('price sentences flagged contains_price', (int)dbq('SELECT COUNT(*) c FROM kb_chunks WHERE brokerage_id=? AND contains_price=1', [$A['id']])[0]['c'] > 0);
$kb = function ($tok, $q, $extra = []) use ($anon, $APP) { $r = $anon->postJson("$APP/api/index.php?r=kb_search", ['query' => $q] + $extra, ["Authorization: Bearer $tok"]); $r['body'] = json_encode($r['json']['results'] ?? [], JSON_UNESCAPED_UNICODE); return $r; };
$r = $kb($TOKA, 'is there a clubhouse and swimming pool'); $top = $r['json']['results'][0] ?? null;
ok('English query finds amenities chunk', $top && stripos($top['text'], 'clubhouse') !== false, $r['body']);
ok('result has citation + source + as_of', $top && !empty($top['cite']) && !empty($top['source']) && isset($top['as_of']));
$r = $kb($TOKA, 'في نادي في الكمبوند؟'); ok('Arabic query finds Arabic FAQ', stripos(json_encode($r['json'], JSON_UNESCAPED_UNICODE), 'كلوب هاوس') !== false, $r['body']);
$r = $kb($TOKA, 'fi nady fel compound'); ok('Arabizi query (nady) finds club chunk', stripos(json_encode($r['json'], JSON_UNESCAPED_UNICODE), 'كلوب') !== false || stripos($r['body'], 'clubhouse') !== false, $r['body']);
$r = $kb($TOKA, 'كام سعر المتر؟'); ok('retrieval never leaks KB prices', !preg_match('/55000|55,000|4,500,000/', json_encode($r['json'], JSON_UNESCAPED_UNICODE)), $r['body']);
$r = $kb($TOKA, 'Sheikh Zayed Dahshur location'); ok('PDF text is searchable', stripos($r['body'], 'Zayed') !== false, $r['body']);
$r = $kb($TOKA, 'cancellation deposit reservation'); ok('DOCX text is searchable', stripos($r['body'], 'deposit') !== false, $r['body']);
$r = $kb($TOKA, 'rooftop observatory ski slope'); ok('B\'s KB not visible to A (isolation)', stripos($r['body'], 'observatory') === false);
$r = $kb($TOKA, 'amenities', ['project_id' => $pidA]); ok('project filter accepted', $r['code'] === 200);
$cn = $admin->post("$APP/admin/kb.php", ['csrf' => csrf_of($admin->get("$APP/admin/kb.php")['body']), 'action' => 'test', 'query' => 'nady fel tagamo3']); ok('retrieval console page renders', $cn['code'] === 200 && strpos($cn['body'], 'Retrieval test console') !== false && strpos($cn['body'], 'Mode:') !== false);
$r = $admin->post("$APP/admin/kb.php", ['csrf' => csrf_of($admin->get("$APP/admin/kb.php")['body']), 'action' => 'add', 'title' => 'XSS doc', 'doc_type' => 'faq', 'text' => "<script>alert(1)</script>\n\n## Q\nWhat about the <img src=x onerror=alert(1)> gym?\nThe gym is open daily."]);
$page = $admin->get("$APP/admin/kb.php"); $did = dbq("SELECT id FROM kb_docs WHERE title='XSS doc'")[0]['id'] ?? 0; $view = $admin->get("$APP/admin/kb.php?view=$did");
ok('pasted text added', (bool)$did); ok('KB chunks view escapes HTML', strpos($view['body'], '<script>alert(1)</script>') === false && strpos($view['body'], '<img src=x') === false);
// reindex
admin_post($admin, 'kb.php', ['action' => 'reindex_all']); ok('reindex everything works', strpos(flash_of($admin), 'Reindexed all') !== false);
// embeddings failing => keyword-only fallback still answers
touch('/tmp/mock.fail'); $r = $kb($TOKA, 'swimming pool clubhouse'); unlink('/tmp/mock.fail');
ok('OpenAI outage: retrieval degrades to keyword search', $r['code'] === 200 && stripos($r['body'], 'clubhouse') !== false, $r['body']);
// B's KB
$sel($B['id']); upload($admin, 'kb.php', ['action' => 'add', 'doc_type' => 'brochure', 'as_of_date' => $TODAY], ['files' => ["$FX/beta_brochure.md"]]); $sel($A['id']);
$r = $kb($TOKB, 'rooftop observatory'); ok('B finds its own doc', stripos($r['body'], 'observatory') !== false);
$r = $kb($TOKB, 'clubhouse swimming pools'); ok('B cannot see A\'s docs', stripos($r['body'], 'clubhouse') === false);
$aDoc = dbq('SELECT id FROM kb_docs WHERE brokerage_id=? LIMIT 1', [$A['id']])[0]['id'];
$sel($B['id']); admin_post($admin, 'kb.php', ['action' => 'del', 'id' => $aDoc]); $sel($A['id']); ok('B cannot delete A\'s KB doc by id', (bool)dbq('SELECT 1 FROM kb_docs WHERE id=?', [$aDoc]));

section('Token-protected API and isolation');
$api = fn($tok, $route, $body = [], $m = 'POST') => $anon->req($m, "$APP/api/index.php?r=$route", json_encode($body), ['Content-Type: application/json', "Authorization: Bearer $tok"]);
ok('ping with A token names A', ($api($TOKA, 'ping')['json']['brokerage'] ?? '') === 'Alpha Realty');
ok('ping with B token names B', ($api($TOKB, 'ping')['json']['brokerage'] ?? '') === 'Beta Properties');
ok('wrong token 401', $api('0' . substr($TOKA, 1), 'ping')['code'] === 401);
ok('token in query string is not accepted', $anon->get("$APP/api/index.php?r=ping&token=$TOKA")['code'] === 401);
ok('SQL injection in token header is just an invalid token', $api("' OR 1=1 --", 'ping')['code'] === 401);
ok('unknown route 404', $api($TOKA, 'nope')['code'] === 404);
$inv = $api($TOKA, 'inventory', ['area' => 'Tagamoa'])['json']; $codes = array_column($inv['units'] ?? [], 'code');
ok('inventory returns A units, available only', in_array('HP-101', $codes) && !in_array('HP-104', $codes), json_encode($inv));
$invB = $api($TOKB, 'inventory', [])['json']; ok('inventory for B contains only B units', array_column($invB['units'] ?? [], 'code') === ['MV-1'], json_encode($invB));
$invS = $api($TOKA, 'inventory', ['project' => 'Badya'])['json']; $bd = array_values(array_filter($invS['units'] ?? [], fn($u) => $u['code'] === 'BD-201'));
ok('stale price flagged (price_date 10 days old)', $bd && $bd[0]['stale'] === true, json_encode($invS)); 
$hp = array_values(array_filter($inv['units'] ?? [], fn($u) => $u['code'] === 'HP-101')); ok('fresh price not flagged', $hp && $hp[0]['stale'] === false);
$r = $api($TOKA, 'lead', ['phone' => '+20 111 000 0001', 'name' => 'Same Phone', 'consent_source' => 'web form']); $lidA = $r['json']['lead_id'] ?? 0; ok('lead created via API with consent', $r['code'] === 200 && $r['json']['has_consent_record']);
$r = $api($TOKB, 'lead', ['phone' => '201110000001', 'name' => 'Other Brokerage']); $lidB = $r['json']['lead_id'] ?? 0; ok('same phone in brokerage B is a different lead', $lidB && $lidB != $lidA);
ok('invalid phone rejected', $api($TOKA, 'lead', ['phone' => '12'])['code'] === 400);
$api($TOKA, 'handoff', ['phone' => '201110000001', 'reason' => 'x', 'summary' => 'y']); ok('handoff via A does not touch B\'s lead', dbq('SELECT human_active h FROM leads WHERE id=?', [$lidB])[0]['h'] == 0 && dbq('SELECT human_active h FROM leads WHERE id=?', [$lidA])[0]['h'] == 1);
ok('handoff for unknown lead 404', $api($TOKB, 'handoff', ['phone' => '201999999999'])['code'] === 404);
$api($TOKA, 'handback', ['phone' => '201110000001']); ok('handback works', dbq('SELECT human_active h FROM leads WHERE id=?', [$lidA])[0]['h'] == 0);
$api($TOKA, 'message', ['phone' => '201110000001', 'direction' => 'out', 'sender' => 'human', 'text' => 'Hello from consultant']); ok('human message logged', (bool)dbq("SELECT 1 FROM messages WHERE brokerage_id=? AND body='Hello from consultant'", [$A['id']]));
$big = $api($TOKA, 'message', ['phone' => '201110000001', 'text' => str_repeat('a', 100000)]); ok('oversized message truncated, no crash', $big['code'] === 200 && (int)dbq('SELECT MAX(LENGTH(body)) l FROM messages WHERE brokerage_id=?', [$A['id']])[0]['l'] <= 4000 * 4);
$sel($B['id']); ok('admin B cannot open A lead', strpos($admin->get("$APP/admin/lead.php?id=$lidA")['body'], 'Phone:') === false); $sel($A['id']);
$exp = $admin->get("$APP/admin/export.php"); ok('lead CSV export is scoped to A', strpos($exp['body'], '201110000001') !== false && strpos($exp['body'], 'Other Brokerage') === false);
$api($TOKA, 'lead', ['phone' => '201110000009', 'name' => '=HYPERLINK("http://evil","x")']); ok('CSV export neutralises formula injection', strpos($admin->get("$APP/admin/export.php")['body'], "'=HYPERLINK") !== false);

section('WhatsApp webhook');
$secA = 'secretA-0123456789'; $secB = 'secretB-9876543210';
$r = $anon->get("$APP/webhook.php?hub.mode=subscribe&hub.verify_token={$A['wa_verify_token']}&hub.challenge=CH123"); ok('Meta verify handshake works (A token)', trim($r['body']) === 'CH123', $r['body']);
$r = $anon->get("$APP/webhook.php?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=CH123"); ok('wrong verify token 403', $r['code'] === 403);
$raw = wa_payload('111000111', '201220000001', 'hello there', 'wamid.T1');
$r = webhook($anon, $raw, 'not-the-secret'); ok('bad signature rejected 401', $r['code'] === 401);
$r = $anon->req('POST', "$APP/webhook.php", $raw, ['Content-Type: application/json']); ok('missing signature rejected 401', $r['code'] === 401);
$r = webhook($anon, $raw, $secB); ok('signature from B\'s secret rejected for A\'s number', $r['code'] === 401);
$r = webhook($anon, wa_payload('999999999', '201220000001', 'hi', 'wamid.U1'), $secA); ok('unknown phone number id 404', $r['code'] === 404);
ok('nothing stored for rejected requests', !dbq("SELECT 1 FROM messages WHERE wa_message_id IN ('wamid.T1','wamid.U1')"));
file_put_contents('/tmp/mock.log', '');
$r = webhook($anon, $raw, $secA); ok('valid signature accepted 200', $r['code'] === 200 && trim($r['body']) === 'ok', $r['code'] . $r['body']);
$wa = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); ok('agent replied via WhatsApp using A\'s token', count($wa) === 1 && $wa[0]['wa']['to'] === '201220000001' && $wa[0]['wa']['id'] === '111000111' && $wa[0]['wa']['auth'] === 'Bearer wa-token-111000111', json_encode($wa));
$chat = array_values(array_filter(mocklog(), fn($e) => isset($e['chat']))); ok('chat call used A\'s OpenAI key', $chat && $chat[0]['chat']['auth'] === 'Bearer sk-test-alpha-key');
ok('system prompt contains brokerage-specific instructions + agent name', $chat && strpos($chat[0]['chat']['system'], 'weekend open house') !== false && strpos($chat[0]['chat']['system'], 'Salma') !== false && strpos($chat[0]['chat']['system'], 'Beta') === false);
$r = webhook($anon, $raw, $secA); sleep(1); ok('duplicate delivery of same WhatsApp message id is ignored', count(array_filter(mocklog(), fn($e) => isset($e['wa']))) === 1 && (int)dbq("SELECT COUNT(*) c FROM messages WHERE wa_message_id='wamid.T1'")[0]['c'] === 1);
// inventory through the agent: stale + fresh
file_put_contents('/tmp/mock.log', '');
webhook($anon, wa_payload('111000111', '201220000002', 'show units please', 'wamid.T2'), $secA);
$wa = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); $txt = $wa[0]['wa']['text'] ?? '';
ok('agent quotes price from SQL (HP-101 4,500,000)', strpos($txt, '4,500,000') !== false && strpos($txt, 'HP-101') !== false, $txt);
ok('agent never quotes a sold unit', strpos($txt, 'HP-104') === false);
webhook($anon, wa_payload('111000111', '201220000003', 'show cheap units', 'wamid.T3'), $secA);
$wa = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); ok('stale-price unit is marked stale to the agent', stripos(end($wa)['wa']['text'], 'STALE') !== false, end($wa)['wa']['text']);
// KB through the agent
webhook($anon, wa_payload('111000111', '201220000004', 'what amenities does it have, clubhouse?', 'wamid.T4'), $secA);
$wa = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); ok('agent answers from knowledge base with source', stripos(end($wa)['wa']['text'], 'clubhouse') !== false && stripos(end($wa)['wa']['text'], 'According to') !== false, end($wa)['wa']['text']);
// B cannot hear about A's KB through the agent
file_put_contents('/tmp/mock.log', '');
webhook($anon, wa_payload('222000222', '201220000004', 'what amenities does it have, clubhouse?', 'wamid.T5'), $secB);
$wa = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); ok('B\'s agent answers from B\'s KB only', $wa && stripos($wa[0]['wa']['text'], 'clubhouse') === false && $wa[0]['wa']['auth'] === 'Bearer wa-token-222000222', json_encode($wa));
ok('same phone talks to both brokerages as separate leads', (int)dbq("SELECT COUNT(DISTINCT brokerage_id) c FROM leads WHERE phone='201220000004'")[0]['c'] === 2);
// lead update tool
webhook($anon, wa_payload('111000111', '201220000005', 'my budget is around 6m', 'wamid.T6'), $secA);
$L = dbq("SELECT * FROM leads WHERE phone='201220000005' AND brokerage_id=?", [$A['id']])[0]; ok('lead qualification saved by agent tool', (int)$L['budget_max'] === 6000000 && stripos((string)$L['areas'], 'Tagamoa') !== false, json_encode($L));
// handoff
file_put_contents('/tmp/mock.log', '');
webhook($anon, wa_payload('111000111', '201220000006', 'I want a human please', 'wamid.T7'), $secA);
$L = dbq("SELECT * FROM leads WHERE phone='201220000006' AND brokerage_id=?", [$A['id']])[0]; ok('handoff sets human_active and summary', $L['human_active'] == 1 && $L['status'] === 'handoff' && $L['handoff_summary'] !== null, json_encode($L));
$wa = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); $tos = array_column(array_column($wa, 'wa'), 'to'); ok('consultant alerted on WhatsApp at handoff', in_array('201001112222', $tos), json_encode($tos));
file_put_contents('/tmp/mock.log', '');
webhook($anon, wa_payload('111000111', '201220000006', 'hello? anyone?', 'wamid.T8'), $secA);
ok('bot stays silent while human has the lead (inbound still logged)', count(array_filter(mocklog(), fn($e) => isset($e['wa']))) === 0 && (bool)dbq("SELECT 1 FROM messages WHERE wa_message_id='wamid.T8'") && count(array_filter(mocklog(), fn($e) => isset($e['chat']))) === 0);
$api($TOKA, 'handback', ['phone' => '201220000006']); webhook($anon, wa_payload('111000111', '201220000006', 'thanks, one more question', 'wamid.T9'), $secA);
ok('after handback the bot answers again', count(array_filter(mocklog(), fn($e) => isset($e['wa']))) === 1);
// opt-out
file_put_contents('/tmp/mock.log', '');
webhook($anon, wa_payload('111000111', '201220000007', 'hi', 'wamid.T10'), $secA); file_put_contents('/tmp/mock.log', '');
webhook($anon, wa_payload('111000111', '201220000007', 'STOP', 'wamid.T11'), $secA);
$L = dbq("SELECT * FROM leads WHERE phone='201220000007' AND brokerage_id=?", [$A['id']])[0]; ok('STOP opts the lead out', $L['opted_out'] == 1);
webhook($anon, wa_payload('111000111', '201220000007', 'show units', 'wamid.T12'), $secA); $n = count(array_filter(mocklog(), fn($e) => isset($e['chat'])));
ok('opted-out lead gets no further bot replies', $n === 0);
webhook($anon, wa_payload('111000111', '201220000008', 'ايقاف', 'wamid.T13'), $secA); ok('Arabic opt-out word works', dbq("SELECT opted_out o FROM leads WHERE phone='201220000008' AND brokerage_id=?", [$A['id']])[0]['o'] == 1);
// injection / weird payloads
$r = webhook($anon, wa_payload('111000111', "201220000009", "'; DROP TABLE leads; -- <script>alert(1)</script>", 'wamid.T14'), $secA); ok('SQLi/XSS text in a message is handled safely', $r['code'] === 200 && (bool)dbq('SELECT 1 FROM leads LIMIT 1'));
$page = $admin->get("$APP/admin/lead.php?id=" . dbq("SELECT id FROM leads WHERE phone='201220000009' AND brokerage_id=?", [$A['id']])[0]['id']); ok('lead page escapes hostile message text', strpos($page['body'], '<script>alert(1)</script>') === false);
$r = $anon->req('POST', "$APP/webhook.php", '{not json', ['X-Hub-Signature-256: sha256=00']); ok('malformed JSON rejected 400', $r['code'] === 400);
// WhatsApp send failure is recorded
touch('/tmp/mock.wafail'); webhook($anon, wa_payload('111000111', '201220000010', 'hello', 'wamid.T15'), $secA); unlink('/tmp/mock.wafail');
$m = dbq("SELECT delivery, delivery_error FROM messages WHERE direction='out' AND lead_id=(SELECT id FROM leads WHERE phone='201220000010' AND brokerage_id=?) ORDER BY id DESC LIMIT 1", [$A['id']]);
ok('failed WhatsApp send is recorded as failed with reason', $m && $m[0]['delivery'] === 'failed' && $m[0]['delivery_error'] !== null, json_encode($m));
// OpenAI outage
touch('/tmp/mock.fail'); file_put_contents('/tmp/mock.log', ''); $r = webhook($anon, wa_payload('111000111', '201220000011', 'hello', 'wamid.T16'), $secA); unlink('/tmp/mock.fail');
ok('OpenAI outage: webhook still 200, error event logged, no crash', $r['code'] === 200 && (bool)dbq("SELECT 1 FROM system_events WHERE brokerage_id=? AND level IN ('error','warn') ORDER BY id DESC LIMIT 1", [$A['id']]));
// paused brokerage
$sel($B['id']); admin_post($admin, 'brokerage.php', ['action' => 'general', 'name' => 'Beta Properties', 'agent_name' => 'Omar', 'language_default' => 'en', 'handoff_value_egp' => '0', 'consultant_phone' => '', 'extra_instructions' => '']);
$r = webhook($anon, wa_payload('222000222', '201220000020', 'hello', 'wamid.P1'), $secB); ok('paused brokerage: webhook not processed', $r['code'] === 404); ok('paused brokerage: API token refused', $api($TOKB, 'ping')['code'] === 401);
admin_post($admin, 'brokerage.php', ['action' => 'general', 'name' => 'Beta Properties', 'agent_name' => 'Omar', 'language_default' => 'en', 'handoff_value_egp' => '0', 'consultant_phone' => '', 'extra_instructions' => '', 'active' => '1']); $sel($A['id']);

section('Follow-ups and cron');
$r = $anon->post("$APP/api/index.php?r=cron", []); ok('cron without key 401', $r['code'] === 401);
$r = $anon->post("$APP/api/index.php?r=cron", [], ['X-Cron-Key: wrong-wrong-wrong-wrong-wrong']); ok('cron with wrong key 401', $r['code'] === 401);
ok('brokerage API token cannot run cron', $anon->post("$APP/api/index.php?r=cron", [], ["X-Cron-Key: $TOKA"])['code'] === 401);
$L1 = dbq("SELECT id FROM leads WHERE phone='201220000002' AND brokerage_id=?", [$A['id']])[0]['id'];
dbq('UPDATE leads SET last_inbound_at=?, followups_sent=0 WHERE id=?', [date('Y-m-d H:i:s', time() - 21 * 3600), $L1]);
$L2 = dbq("SELECT id FROM leads WHERE phone='201220000003' AND brokerage_id=?", [$A['id']])[0]['id'];
dbq('UPDATE leads SET last_inbound_at=?, followups_sent=0 WHERE id=?', [date('Y-m-d H:i:s', time() - 5 * 3600), $L2]);
$L3 = dbq("SELECT id FROM leads WHERE phone='201220000004' AND brokerage_id=?", [$A['id']])[0]['id'];
dbq('UPDATE leads SET last_inbound_at=?, followups_sent=0 WHERE id=?', [date('Y-m-d H:i:s', time() - 25 * 3600), $L3]);
$L4 = dbq("SELECT id FROM leads WHERE phone='201220000007' AND brokerage_id=?", [$A['id']])[0]['id'];
dbq('UPDATE leads SET last_inbound_at=?, followups_sent=0 WHERE id=?', [date('Y-m-d H:i:s', time() - 21 * 3600), $L4]);
$L5 = dbq("SELECT id FROM leads WHERE phone='201220000006' AND brokerage_id=?", [$A['id']])[0]['id'];
dbq("UPDATE leads SET last_inbound_at=?, followups_sent=0, human_active=1 WHERE id=?", [date('Y-m-d H:i:s', time() - 21 * 3600), $L5]);
file_put_contents('/tmp/mock.log', '');
$r = $anon->post("$APP/api/index.php?r=cron", [], ['X-Cron-Key: ' . $cfg['cron_key']]); ok('cron with key runs', $r['code'] === 200 && ($r['json']['ok'] ?? false), $r['body']);
$wa = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); $tos = array_column(array_column($wa, 'wa'), 'to');
ok('follow-up sent to lead quiet ~21h', in_array('201220000002', $tos), json_encode($tos));
ok('no follow-up to lead quiet only 5h', !in_array('201220000003', $tos));
ok('no follow-up outside the 24h WhatsApp window (25h)', !in_array('201220000004', $tos));
ok('no follow-up to opted-out lead', !in_array('201220000007', $tos));
ok('no follow-up while a human has the lead', !in_array('201220000006', $tos));
$r = $anon->post("$APP/api/index.php?r=cron", [], ['X-Cron-Key: ' . $cfg['cron_key']]); $wa2 = array_values(array_filter(mocklog(), fn($e) => isset($e['wa']))); ok('follow-up is sent once per quiet spell (second cron run sends nothing new)', count($wa2) === count($wa));
$r = $anon->post("$APP/api/index.php?r=cron", [], ['X-Cron-Key: ' . $cfg['cron_key']]);

section('Rate limiting');
$n429 = 0; for ($i = 0; $i < 40; $i++) { $r = $anon->get("$APP/webhook.php?hub.mode=subscribe&hub.verify_token=bad$i&hub.challenge=1"); if ($r['code'] === 429) $n429++; }
ok('webhook verify endpoint is rate limited', $n429 > 0, $n429);

section('Diagnostics page');
$d = $admin->get("$APP/admin/diagnostics.php"); $t = strip_tags($d['body']);
ok('diagnostics renders', strpos($t, 'Diagnostics') !== false);
foreach (['config.php', 'schema.sql', 'lib/bootstrap.php'] as $p) { $r = $anon->get("$APP/$p"); echo "     (info) GET /$p -> HTTP {$r['code']} (php -S has no .htaccess; on Apache these are blocked, see htaccess test)\n"; }

section('Static checks');
$root = dirname(__DIR__);
foreach (['', '/lib', '/tests', '/workflows', '/api', '/admin'] as $d) ok("htaccess present in " . ($d ?: '/'), is_file("$root$d/.htaccess"));
$sqlHits = []; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/admin')) as $f) { if ($f->isFile() && substr($f, -4) === '.php') { $s = file_get_contents($f); if (preg_match('/q\(\s*"[^"]*\$_(POST|GET)/', $s) || preg_match('/(rows|row|q)\(\s*\'[^\']*\'\s*\.\s*\$_(POST|GET|REQUEST)/', $s)) $sqlHits[] = $f->getFilename(); } }
ok('no admin query concatenates request input into SQL', !$sqlHits, implode(',', $sqlHits));
$unesc = []; foreach (glob("$root/admin/*.php") as $f) { foreach (file($f) as $n => $line) { if (preg_match('/echo[^;]*\$_(GET|POST)\[/', $line) && strpos($line, 'h(') === false && strpos($line, '(int)') === false) $unesc[] = basename($f) . ':' . ($n + 1); } }
ok('no raw request value echoed without escaping', !$unesc, implode(',', $unesc));
echo "\n=====\nPASSED $pass   FAILED $fail\n"; if ($failed) { echo "Failed:\n - " . implode("\n - ", $failed) . "\n"; }
exit($fail ? 1 : 0);
