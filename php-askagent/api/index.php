<?php
declare(strict_types=1);
require __DIR__ . '/../lib/agent.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function bearer(): string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) foreach (getallheaders() as $k => $v) if (strtolower($k) === 'authorization') $h = $v;
    return preg_match('/^Bearer\s+(\S+)$/', $h, $m) ? $m[1] : (string)($_SERVER['HTTP_X_API_TOKEN'] ?? '');
}

$route = (string)($_GET['r'] ?? '');
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];

try {
    if (!rate_hit('apiip:' . client_ip(), 600, 60)) out(['error' => 'rate limited'], 429);

    /* Cron: called by n8n (or Hostinger cron) with the shared cron key from the config file. Handles every brokerage. */
    if ($route === 'cron') {
        $key = (string)cfg('cron_key', '');
        $given = (string)($_SERVER['HTTP_X_CRON_KEY'] ?? bearer());
        if (strlen($key) < 20 || $given === '' || !hash_equals($key, $given)) out(['error' => 'invalid cron key'], 401);
        $report = [];
        foreach (rows('SELECT * FROM brokerages WHERE active=1') as $b) $report[$b['name']] = run_followups($b);
        out(['ok' => true, 'followups' => $report]);
    }

    $tok = bearer();
    if ($tok === '') out(['error' => 'missing token'], 401);
    $b = row('SELECT * FROM brokerages WHERE api_token_hash=? AND active=1', [hash('sha256', $tok)]);
    if (!$b) { rate_hit('badtoken:' . client_ip(), 1000, 600); out(['error' => 'invalid token'], 401); }
    $bid = (int)$b['id'];
    if (!rate_hit("apitok:$bid", 300, 60)) out(['error' => 'rate limited'], 429);

    switch ($route) {
    case 'ping': out(['ok' => true, 'brokerage' => $b['name']]);

    /** Create or update a lead from a web form or ad. A consent_source is required to record consent. */
    case 'lead': {
        $phone = normalize_phone((string)($in['phone'] ?? ''));
        if (strlen($phone) < 8 || strlen($phone) > 15) out(['error' => 'valid phone required'], 400);
        $src = trim((string)($in['consent_source'] ?? ''));
        $lead = find_or_create_lead($bid, $phone, ($in['name'] ?? null) ?: null, $src !== '' ? mb_substr($src, 0, 190) : null);
        if (is_array($in['lead_updates'] ?? null)) apply_lead_updates($bid, (int)$lead['id'], $in['lead_updates']);
        out(['ok' => true, 'lead_id' => (int)$lead['id'], 'has_consent_record' => (bool)$lead['consent_at'] || $src !== '']);
    }

    case 'handoff': {
        $lead = row('SELECT id FROM leads WHERE brokerage_id=? AND phone=?', [$bid, normalize_phone((string)($in['phone'] ?? ''))]);
        if (!$lead) out(['error' => 'unknown lead'], 404);
        q("UPDATE leads SET human_active=1, status='handoff', handoff_reason=?, handoff_summary=? WHERE id=? AND brokerage_id=?",
          [mb_substr((string)($in['reason'] ?? ''), 0, 480), mb_substr((string)($in['summary'] ?? ''), 0, 1500), $lead['id'], $bid]);
        out(['ok' => true]);
    }

    case 'handback': {
        $lead = row('SELECT id FROM leads WHERE brokerage_id=? AND phone=?', [$bid, normalize_phone((string)($in['phone'] ?? ''))]);
        if (!$lead) out(['error' => 'unknown lead'], 404);
        q("UPDATE leads SET human_active=0, status='active' WHERE id=? AND brokerage_id=?", [$lead['id'], $bid]);
        out(['ok' => true]);
    }

    /** Log a message sent or received outside the bot (e.g. a human reply). */
    case 'message': {
        $phone = normalize_phone((string)($in['phone'] ?? ''));
        if ($phone === '') out(['error' => 'phone required'], 400);
        $lead = find_or_create_lead($bid, $phone);
        $dir = ($in['direction'] ?? '') === 'in' ? 'in' : 'out';
        log_message($bid, (int)$lead['id'], $dir, $dir === 'in' ? 'lead' : (($in['sender'] ?? '') === 'agent' ? 'agent' : 'human'), mb_substr((string)($in['text'] ?? ''), 0, 4000));
        out(['ok' => true]);
    }

    /** Retrieval API (same engine the agent uses). Prices in results are always removed. */
    case 'kb_search': {
        $r = kb_search($b, (string)($in['query'] ?? ''), ['k' => (int)($in['k'] ?? 4), 'project_id' => $in['project_id'] ?? null, 'unit_type' => $in['unit_type'] ?? null, 'language' => $in['language'] ?? null]);
        out($r);
    }

    case 'inventory': out(['units' => array_map(fn($u) => $u + ['stale' => is_stale($u['price_date'])], search_units($bid, $in, 10))]);

    default: out(['error' => 'unknown route'], 404);
    }
} catch (Throwable $e) {
    error_log('ASK API error: ' . $e->getMessage());
    out(['error' => 'server error'], 500);
}
