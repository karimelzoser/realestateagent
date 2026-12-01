<?php
declare(strict_types=1);
/**
 * ASK CRM v3 - bootstrap: config, database, helpers, secrets, rate limiting, schema install.
 */
define('ASK_ROOT', dirname(__DIR__));
define('ASK_VERSION', '3.3.3');
mb_internal_encoding('UTF-8');

/** Config lives outside the web root when possible: <site>/ask-config.php, else askagent/config.php. */
function config_path(): ?string {
    $env = getenv('ASK_CONFIG');
    if ($env && is_file($env)) return $env;
    foreach ([dirname(ASK_ROOT, 2) . '/ask-config.php', ASK_ROOT . '/config.php'] as $p) if (is_file($p)) return $p;
    return null;
}
$GLOBALS['ASK_CFG'] = (function () {
    $f = config_path();
    if (!$f) { http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); exit('Configuration file not found. See INSTALL.md.'); }
    $c = require $f;
    return is_array($c) ? $c : [];
})();
date_default_timezone_set((string)cfg('timezone', 'Africa/Cairo'));
if (!cfg('debug')) ini_set('display_errors', '0');

function cfg(string $k, $default = null) { return $GLOBALS['ASK_CFG'][$k] ?? $default; }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $host = (string)cfg('db_host', 'localhost');
    $dsn = 'mysql:' . (cfg('db_port') ? 'port=' . (int)cfg('db_port') . ';' : '') . 'host=' . $host . ';dbname=' . cfg('db_name') . ';charset=utf8mb4';
    if (cfg('db_socket')) $dsn = 'mysql:unix_socket=' . cfg('db_socket') . ';dbname=' . cfg('db_name') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, (string)cfg('db_user'), (string)cfg('db_pass'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '" . date('P') . "'");
    return $pdo;
}
function q(string $sql, array $params = []): PDOStatement { $st = db()->prepare($sql); $st->execute($params); return $st; }
function rows(string $sql, array $params = []): array { return q($sql, $params)->fetchAll(); }
function row(string $sql, array $params = []): ?array { $r = q($sql, $params)->fetch(); return $r === false ? null : $r; }
function val(string $sql, array $params = [], $default = null) { $v = q($sql, $params)->fetchColumn(); return $v === false ? $default : $v; }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
/** JSON for a data attribute or <script type="application/json"> block. */
function jattr($v): string { return h(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
function jdec(?string $s, $default = []) { if ($s === null || $s === '') return $default; $j = json_decode($s, true); return is_array($j) ? $j : $default; }
function normalize_phone(string $p): string { return preg_replace('/[^0-9]/', '', $p) ?? ''; }
function now(): string { return date('Y-m-d H:i:s'); }
function dt(?string $s): ?string { if (!$s || $s === '0000-00-00 00:00:00') return null; return $s; }

function log_event(?int $bid, string $level, string $msg): void {
    try { q('INSERT INTO system_events (brokerage_id, level, message) VALUES (?,?,?)', [$bid, $level, mb_substr($msg, 0, 500)]); }
    catch (Throwable $e) { error_log('ASK event failed: ' . $e->getMessage()); }
}
function activity(int $bid, ?int $leadId, ?int $adminId, string $kind, string $body): void {
    try { q('INSERT INTO activities (brokerage_id, lead_id, admin_id, kind, body) VALUES (?,?,?,?,?)', [$bid, $leadId, $adminId, mb_substr($kind, 0, 40), mb_substr($body, 0, 500)]); }
    catch (Throwable $e) { error_log('ASK activity failed: ' . $e->getMessage()); }
}

/* ---------- secrets at rest: AES-256-GCM, key derived from app_key in the config file ---------- */
function enc_key(): string {
    $k = (string)cfg('app_key', '');
    if (strlen($k) < 32) throw new RuntimeException('app_key in the config file must be at least 32 characters.');
    return hash('sha256', 'ask-v3|' . $k, true);
}
function enc_secret(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('encryption failed');
    return 'v1:' . base64_encode($iv . $tag . $ct);
}
function dec_secret(?string $blob): ?string {
    if ($blob === null || $blob === '') return null;
    if (strpos($blob, 'v1:') !== 0) return null;
    $raw = base64_decode(substr($blob, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}
function mask_secret(?string $enc): string {
    $p = dec_secret($enc);
    if ($p === null) return $enc ? 'saved but cannot be decrypted (app_key changed?)' : 'not set';
    return 'set (ends ' . substr($p, -4) . ')';
}

/* ---------- rate limiting (DB backed, works without shell) ---------- */
function rate_hit(string $bucket, int $limit, int $windowSec): bool {
    try {
        $now = time();
        if (random_int(1, 50) === 1) q('DELETE FROM rate_hits WHERE ts < ?', [$now - 7200]);
        $n = (int)val('SELECT COUNT(*) FROM rate_hits WHERE bucket=? AND ts>?', [$bucket, $now - $windowSec], 0);
        if ($n >= $limit) return false;
        q('INSERT INTO rate_hits (bucket, ts) VALUES (?,?)', [$bucket, $now]);
        return true;
    } catch (Throwable $e) {
        return true;   // not installed yet, or the table is gone: never block on the guard itself
    }
}
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }

/* ---------- opt-out ---------- */
function is_opt_out(string $text): bool {
    $t = ar_normalize($text);
    $exact = ['stop', 'unsubscribe', 'cancel', 'لا شكرا', 'وقف', 'ايقاف', 'الغاء الاشتراك', 'الغاء', 'stop messaging', 'stop texting', 'unsubscribe me', 'do not contact', 'مش عايز رسايل', 'بطلو ترسلو', 'بطل ترسل', 'متبعتش تاني', 'مش مهتم'];
    foreach ($exact as $e) if ($t === ar_normalize($e)) return true;
    return (bool)preg_match('/^(stop|وقف|ايقاف)\b/u', $t) && mb_strlen($t) < 25;
}

/* ---------- catalog ---------- */
function is_stale(string $date): bool { return (time() - strtotime($date . ' 23:59:59')) > (int)cfg('stale_after_hours', 48) * 3600; }

function search_units(int $bid, array $f, int $limit = 5): array {
    $sql = "SELECT u.id, u.code, u.type, u.bedrooms, u.size_sqm, u.price_egp, u.price_date, p.id AS project_id, p.name AS project, p.area, p.delivery_date, d.name AS developer
            FROM units u JOIN projects p ON p.id=u.project_id AND p.brokerage_id=u.brokerage_id
            LEFT JOIN developers d ON d.id=p.developer_id AND d.brokerage_id=p.brokerage_id
            WHERE u.brokerage_id=? AND u.status='available'";
    $params = [$bid];
    $like = function (string $col, $val) use (&$sql, &$params) {
        $parts = [];
        foreach (preg_split('/\s*[,،]\s*/u', (string)$val) ?: [] as $a) { if ($a === '') continue; $parts[] = "$col LIKE ?"; $params[] = '%' . str_replace(['%', '_'], ['\%', '\_'], $a) . '%'; }
        if ($parts) $sql .= ' AND (' . implode(' OR ', $parts) . ')';
    };
    if (!empty($f['project_id'])) { $sql .= ' AND p.id=?'; $params[] = (int)$f['project_id']; }
    if (!empty($f['project'])) $like('p.name', $f['project']);
    if (!empty($f['developer'])) $like('d.name', $f['developer']);
    if (!empty($f['area'])) $like('p.area', $f['area']);
    if (!empty($f['type'])) { $sql .= ' AND u.type LIKE ?'; $params[] = '%' . $f['type'] . '%'; }
    if (!empty($f['bedrooms'])) { $sql .= ' AND u.bedrooms=?'; $params[] = (int)$f['bedrooms']; }
    if (!empty($f['max_price_egp'])) { $sql .= ' AND u.price_egp<=?'; $params[] = (int)$f['max_price_egp']; }
    if (!empty($f['min_price_egp'])) { $sql .= ' AND u.price_egp>=?'; $params[] = (int)$f['min_price_egp']; }
    $sql .= ' ORDER BY u.price_egp ASC LIMIT ' . max(1, min(10, $limit));
    return rows($sql, $params);
}

function get_brokerage(int $id): ?array { return row('SELECT * FROM brokerages WHERE id=?', [$id]); }

function brokerage_openai_key(array $b): ?string { return dec_secret($b['openai_key_enc'] ?? null); }
function openai_base(): string { return rtrim((string)cfg('openai_base_url', 'https://api.openai.com/v1'), '/'); }
function graph_base(): string { return rtrim((string)cfg('graph_base_url', 'https://graph.facebook.com/' . cfg('graph_version', 'v21.0')), '/'); }

/* ---------- outbound HTTP ---------- */
function http_json(string $method, string $url, array $headers, ?array $body, int $timeout = 40): array {
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method,
             CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers), CURLOPT_FOLLOWLOCATION => false];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
    curl_close($ch);
    $j = is_string($res) ? json_decode($res, true) : null;
    return ['code' => $code, 'json' => is_array($j) ? $j : null, 'raw' => is_string($res) ? $res : '', 'error' => $err];
}
/** Multipart POST (media upload to Meta). $files = ['file' => ['name'=>, 'mime'=>, 'bytes'=>]]. */
function http_multipart(string $url, array $headers, array $fields, array $files, int $timeout = 60): array {
    $ch = curl_init($url);
    $body = $fields;
    foreach ($files as $k => $f) $body[$k] = new CURLStringFile($f['bytes'], $f['name'], $f['mime']);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false]);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
    curl_close($ch);
    $j = is_string($res) ? json_decode($res, true) : null;
    return ['code' => $code, 'json' => is_array($j) ? $j : null, 'raw' => is_string($res) ? $res : '', 'error' => $err];
}
/** GET binary (downloads WhatsApp/Instagram media). Returns ['ok','bytes','mime','error']. */
function http_download(string $url, array $headers = [], int $timeout = 45): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_HTTPHEADER => $headers]);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $mime = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); $err = curl_error($ch);
    curl_close($ch);
    if ($code < 200 || $code >= 300 || !is_string($res)) return ['ok' => false, 'bytes' => '', 'mime' => $mime, 'error' => $err ?: 'HTTP ' . $code];
    return ['ok' => true, 'bytes' => $res, 'mime' => $mime, 'error' => null];
}

/* ---------- pipeline stages ---------- */
function default_stages(): array {
    return [
        ['new', 'New', 'جديد', 'open', '#64748b'],
        ['contacted', 'Contacted', 'تم التواصل', 'open', '#0ea5e9'],
        ['qualified', 'Qualified', 'مؤهل', 'open', '#8b5cf6'],
        ['viewing', 'Viewing', 'معاينة', 'open', '#f59e0b'],
        ['negotiation', 'Negotiation', 'تفاوض', 'open', '#ec4899'],
        ['won', 'Won', 'تم البيع', 'won', '#10b981'],
        ['lost', 'Lost', 'خسرناه', 'lost', '#94a3b8'],
    ];
}
function ensure_stages(int $bid): void {
    if ((int)val('SELECT COUNT(*) FROM pipeline_stages WHERE brokerage_id=?', [$bid], 0) > 0) return;
    foreach (default_stages() as $i => [$k, $en, $ar, $kind, $color]) {
        q('INSERT IGNORE INTO pipeline_stages (brokerage_id, stage_key, name_en, name_ar, position, kind, color) VALUES (?,?,?,?,?,?,?)',
          [$bid, $k, $en, $ar, $i, $kind, $color]);
    }
}
function stages(int $bid): array {
    ensure_stages($bid);
    return rows('SELECT * FROM pipeline_stages WHERE brokerage_id=? ORDER BY position, id', [$bid]);
}

/* ---------- schema install / migration ---------- */
function schema_statements(string $sql): array {
    $out = [];
    foreach (preg_split('/;\s*\n/', $sql) ?: [] as $s) {
        $s = trim(preg_replace('/^\s*--.*$/m', '', $s) ?? '');
        if ($s !== '') $out[] = $s;
    }
    return $out;
}
function run_schema(): array {
    $file = ASK_ROOT . '/schema.sql';
    $sql = (string)file_get_contents($file);
    $done = 0;
    foreach (schema_statements($sql) as $s) { db()->exec($s); $done++; }
    q("INSERT INTO schema_info (k, v) VALUES ('version', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)", [ASK_VERSION]);
    return ['statements' => $done];
}
function schema_version(): string { try { return (string)val("SELECT v FROM schema_info WHERE k='version'", [], '0'); } catch (Throwable $e) { return '0'; } }

/**
 * Upgrade a v2 database in place: adds v3 tables/columns, moves WhatsApp settings into channel_accounts,
 * creates conversations for existing leads and links old messages. Safe to run twice.
 */
function migrate_v2(): array {
    $log = [];
    $has = function (string $table) { return (bool)val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$table], 0); };
    $col = function (string $table, string $name) { return (bool)val('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$table, $name], 0); };
    run_schema(); $log[] = 'base tables ensured';
    $add = [
        'brokerages' => [
            'tone' => "ENUM('warm','professional','concise') NOT NULL DEFAULT 'warm'",
            'dialect' => "VARCHAR(20) NOT NULL DEFAULT 'egyptian'",
            'emoji_level' => "TINYINT UNSIGNED NOT NULL DEFAULT 1",
            'reply_speed' => "ENUM('instant','human') NOT NULL DEFAULT 'human'",
            'max_bubbles' => "TINYINT UNSIGNED NOT NULL DEFAULT 3",
            'voice_reply' => "TINYINT(1) NOT NULL DEFAULT 1",
            'voice_name' => "VARCHAR(20) NOT NULL DEFAULT 'alloy'",
            'ack_reaction' => "TINYINT(1) NOT NULL DEFAULT 1",
            'followup_enabled' => "TINYINT(1) NOT NULL DEFAULT 1",
            'followup_hours' => "VARCHAR(60) NOT NULL DEFAULT '20,72'",
            'quiet_from' => "TINYINT UNSIGNED NOT NULL DEFAULT 22",
            'quiet_to' => "TINYINT UNSIGNED NOT NULL DEFAULT 9",
            'brand_color' => "VARCHAR(9) NOT NULL DEFAULT '#0f766e'",
            'logo_url' => 'VARCHAR(300) NULL',
            'dispatch_url' => 'VARCHAR(300) NULL',
        ],
        'leads' => [
            'email' => 'VARCHAR(190) NULL',
            'source' => 'VARCHAR(60) NULL',
            'score' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'stage_key' => "VARCHAR(40) NOT NULL DEFAULT 'new'",
            'assigned_admin_id' => 'INT UNSIGNED NULL',
            'next_action_at' => 'DATETIME NULL',
            'updated_at' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        ],
        'messages' => [
            'conversation_id' => 'INT UNSIGNED NULL',
            'sender_admin_id' => 'INT UNSIGNED NULL',
            'channel' => "ENUM('whatsapp','instagram','messenger') NOT NULL DEFAULT 'whatsapp'",
            'kind' => "ENUM('text','voice','image','document','video','location','template','reaction','system','sticker','audio') NOT NULL DEFAULT 'text'",
            'transcript' => 'TEXT NULL',
            'caption' => 'TEXT NULL',
            'media_id' => 'VARCHAR(190) NULL',
            'media_mime' => 'VARCHAR(100) NULL',
            'media_path' => 'VARCHAR(300) NULL',
            'template_name' => 'VARCHAR(120) NULL',
            'status' => "ENUM('received','queued','sent','delivered','read','failed') NOT NULL DEFAULT 'sent'",
            'error' => 'VARCHAR(300) NULL',
            'meta' => 'TEXT NULL',
        ],
        'admins' => [
            'display_name' => 'VARCHAR(100) NULL', 'email' => 'VARCHAR(190) NULL',
            'role' => "ENUM('owner','manager','agent') NOT NULL DEFAULT 'owner'",
            'locale' => "VARCHAR(5) NOT NULL DEFAULT 'en'", 'theme' => "VARCHAR(10) NOT NULL DEFAULT 'light'", 'last_login_at' => 'DATETIME NULL',
        ],
        'projects' => ['location_url' => 'VARCHAR(300) NULL', 'brochure_url' => 'VARCHAR(300) NULL'],
        'templates' => ['use_for' => "ENUM('followup','reopen','handoff','any') NOT NULL DEFAULT 'any'"],
    ];
    foreach ($add as $table => $cols) {
        if (!$has($table)) continue;
        foreach ($cols as $name => $def) {
            if ($col($table, $name)) continue;
            try { db()->exec("ALTER TABLE `$table` ADD COLUMN `$name` $def"); $log[] = "added $table.$name"; } catch (Throwable $e) { $log[] = "skip $table.$name: " . $e->getMessage(); }
        }
    }
    // v2 kept WhatsApp credentials on the brokerage row: move them into channel_accounts once.
    if ($has('brokerages') && $col('brokerages', 'wa_phone_number_id')) {
        foreach (rows("SELECT id, wa_phone_number_id, wa_token_enc, wa_app_secret_enc, wa_verify_token FROM brokerages WHERE wa_phone_number_id IS NOT NULL AND wa_phone_number_id<>''") as $b) {
            $exists = val('SELECT id FROM channel_accounts WHERE channel=? AND external_id=?', ['whatsapp', $b['wa_phone_number_id']]);
            if ($exists) continue;
            q('INSERT INTO channel_accounts (brokerage_id, channel, label, external_id, token_enc, app_secret_enc, verify_token) VALUES (?,?,?,?,?,?,?)',
              [(int)$b['id'], 'whatsapp', 'WhatsApp', $b['wa_phone_number_id'], $b['wa_token_enc'], $b['wa_app_secret_enc'], $b['wa_verify_token']]);
            $log[] = 'moved WhatsApp credentials of brokerage #' . $b['id'];
        }
    }
    // one conversation per existing lead, and link its messages
    foreach (rows('SELECT id, brokerage_id, phone FROM leads WHERE id NOT IN (SELECT lead_id FROM conversations) LIMIT 2000') as $l) {
        q('INSERT IGNORE INTO conversations (brokerage_id, lead_id, channel, external_thread_id, mode, last_message_at, last_inbound_at, last_outbound_at)
           VALUES (?,?,?,?,?,?,?,?)',
          [(int)$l['brokerage_id'], (int)$l['id'], 'whatsapp', $l['phone'], 'ai', null, null, null]);
        $cid = (int)val('SELECT id FROM conversations WHERE brokerage_id=? AND channel=? AND external_thread_id=?', [(int)$l['brokerage_id'], 'whatsapp', $l['phone']], 0);
        if ($cid) {
            q('UPDATE messages SET conversation_id=? WHERE lead_id=? AND brokerage_id=? AND conversation_id IS NULL', [$cid, (int)$l['id'], (int)$l['brokerage_id']]);
            q("UPDATE messages SET status = CASE WHEN delivery='failed' THEN 'failed' WHEN direction='in' THEN 'received' ELSE 'sent' END WHERE conversation_id=? AND status='sent'", [$cid]);
            $agg = row('SELECT MAX(CASE WHEN direction="in" THEN created_at END) li, MAX(CASE WHEN direction="out" THEN created_at END) lo, MAX(created_at) lm, COUNT(*) n FROM messages WHERE conversation_id=?', [$cid]);
            if ($agg && (int)$agg['n'] > 0) q('UPDATE conversations SET last_message_at=?, last_inbound_at=?, last_outbound_at=? WHERE id=?', [$agg['lm'], $agg['li'], $agg['lo'], $cid]);
        }
        $log[] = 'conversation for lead #' . $l['id'];
    }
    foreach (rows('SELECT id FROM brokerages') as $b) ensure_stages((int)$b['id']);
    q("INSERT INTO schema_info (k, v) VALUES ('version', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)", [ASK_VERSION]);
    return $log;
}

require_once __DIR__ . '/text.php';
