<?php
declare(strict_types=1);

define('ASK_ROOT', dirname(__DIR__));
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
    if (!$f) { http_response_code(500); header('Content-Type: text/plain'); exit('Configuration file not found. See INSTALL.md.'); }
    $c = require $f;
    return is_array($c) ? $c : [];
})();
date_default_timezone_set(cfg('timezone', 'Africa/Cairo'));
if (!cfg('debug')) { ini_set('display_errors', '0'); }

function cfg(string $k, $default = null) { return $GLOBALS['ASK_CFG'][$k] ?? $default; }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $host = (string)cfg('db_host', 'localhost');
    $dsn = 'mysql:' . (cfg('db_port') ? 'port=' . (int)cfg('db_port') . ';' : '') . 'host=' . $host . ';dbname=' . cfg('db_name') . ';charset=utf8mb4';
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
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function normalize_phone(string $p): string { return preg_replace('/[^0-9]/', '', $p) ?? ''; }

function log_event(?int $bid, string $level, string $msg): void {
    try { q('INSERT INTO system_events (brokerage_id, level, message) VALUES (?,?,?)', [$bid, $level, mb_substr($msg, 0, 500)]); } catch (Throwable $e) { error_log('ASK event failed: ' . $e->getMessage()); }
}

/* ---------- secrets at rest: AES-256-GCM, key derived from app_key in the config file ---------- */
function enc_key(): string {
    $k = (string)cfg('app_key', '');
    if (strlen($k) < 32) throw new RuntimeException('app_key in the config file must be at least 32 characters.');
    return hash('sha256', 'ask-v1|' . $k, true);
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
    $now = time();
    if (random_int(1, 50) === 1) q('DELETE FROM rate_hits WHERE ts < ?', [$now - 7200]);
    $n = (int)q('SELECT COUNT(*) FROM rate_hits WHERE bucket=? AND ts>?', [$bucket, $now - $windowSec])->fetchColumn();
    if ($n >= $limit) return false;
    q('INSERT INTO rate_hits (bucket, ts) VALUES (?,?)', [$bucket, $now]);
    return true;
}
function client_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }

/* ---------- opt-out ---------- */
function is_opt_out(string $text): bool {
    $t = ar_normalize($text);
    $exact = ['stop', 'unsubscribe', 'cancel', 'لا شكرا', 'وقف', 'ايقاف', 'الغاء الاشتراك', 'الغاء', 'stop messaging', 'stop texting', 'unsubscribe me', 'do not contact', 'مش عايز رسايل', 'بطلو ترسلو', 'بطل ترسل', 'متبعتش تاني'];
    foreach ($exact as $e) if ($t === ar_normalize($e)) return true;
    return (bool)preg_match('/^(stop|وقف|ايقاف)\b/u', $t) && mb_strlen($t) < 25;
}

/* ---------- leads and messages (always scoped by brokerage) ---------- */
function find_or_create_lead(int $bid, string $phone, ?string $name = null, ?string $consentSource = null): array {
    $lead = row('SELECT * FROM leads WHERE brokerage_id=? AND phone=?', [$bid, $phone]);
    if (!$lead) {
        q('INSERT INTO leads (brokerage_id, phone, name, consent_at, consent_source) VALUES (?,?,?,?,?)',
          [$bid, $phone, $name ? mb_substr($name, 0, 190) : null, $consentSource ? date('Y-m-d H:i:s') : null, $consentSource]);
        return row('SELECT * FROM leads WHERE brokerage_id=? AND phone=?', [$bid, $phone]);
    }
    if ($name && !$lead['name']) q('UPDATE leads SET name=? WHERE id=? AND brokerage_id=?', [mb_substr($name, 0, 190), $lead['id'], $bid]);
    if ($consentSource && !$lead['consent_at']) q('UPDATE leads SET consent_at=NOW(), consent_source=? WHERE id=? AND brokerage_id=?', [$consentSource, $lead['id'], $bid]);
    return row('SELECT * FROM leads WHERE id=? AND brokerage_id=?', [$lead['id'], $bid]);
}

/** Returns false for a duplicate wa_message_id. */
function log_message(int $bid, int $leadId, string $dir, string $sender, string $body, ?string $waId = null, ?string $delivery = null, ?string $err = null): bool {
    try {
        q('INSERT INTO messages (brokerage_id, lead_id, direction, sender, body, wa_message_id, delivery, delivery_error) VALUES (?,?,?,?,?,?,?,?)',
          [$bid, $leadId, $dir, $sender, $body, $waId, $delivery, $err ? mb_substr($err, 0, 300) : null]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') return false;
        throw $e;
    }
    if ($dir === 'in') q('UPDATE leads SET last_inbound_at=NOW(), followups_sent=0 WHERE id=? AND brokerage_id=?', [$leadId, $bid]);
    elseif ($delivery !== 'failed') q('UPDATE leads SET last_outbound_at=NOW() WHERE id=? AND brokerage_id=?', [$leadId, $bid]);
    return true;
}

function apply_lead_updates(int $bid, int $leadId, array $u): void {
    $allowed = ['name' => 's', 'budget_min' => 'i', 'budget_max' => 'i', 'payment_mode' => 's', 'down_payment' => 'i', 'areas' => 's', 'unit_type' => 's', 'purpose' => 's', 'timeline' => 's', 'notes' => 's'];
    $set = []; $vals = [];
    foreach ($allowed as $k => $type) {
        if (!array_key_exists($k, $u) || $u[$k] === null || $u[$k] === '') continue;
        $v = $u[$k];
        if (is_array($v)) $v = implode(', ', array_map('strval', $v));
        if ($type === 'i') { $v = (int)preg_replace('/[^0-9]/', '', (string)$v); if ($v <= 0) continue; }
        else $v = mb_substr((string)$v, 0, $k === 'notes' ? 1500 : 480);
        if ($k === 'payment_mode' && !in_array($v, ['cash', 'installments'], true)) continue;
        if ($k === 'purpose' && !in_array($v, ['live', 'invest'], true)) continue;
        if ($k === 'notes') $set[] = "notes=SUBSTRING(TRIM(CONCAT(COALESCE(notes,''), CHAR(10), ?)), -3000)"; else $set[] = "$k=?";
        $vals[] = $v;
    }
    if (!$set) return;
    $vals[] = $leadId; $vals[] = $bid;
    q('UPDATE leads SET ' . implode(',', $set) . ' WHERE id=? AND brokerage_id=?', $vals);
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

function history_messages(int $bid, int $leadId, int $limit = 14): array {
    $r = rows('SELECT direction, body FROM (SELECT id, direction, body FROM messages WHERE brokerage_id=? AND lead_id=? ORDER BY id DESC LIMIT ' . (int)$limit . ') t ORDER BY id ASC', [$bid, $leadId]);
    return array_map(fn($m) => ['role' => $m['direction'] === 'in' ? 'user' : 'assistant', 'content' => $m['body']], $r);
}

function get_brokerage(int $id): ?array { return row('SELECT * FROM brokerages WHERE id=?', [$id]); }

/* ---------- outbound HTTP (OpenAI, WhatsApp Graph) ---------- */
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
require_once __DIR__ . '/text.php';
