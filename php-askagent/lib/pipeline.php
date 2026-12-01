<?php
declare(strict_types=1);
/**
 * Pipeline board, lead lists, dashboard numbers.
 */
require_once __DIR__ . '/aicontrol.php';
require_once __DIR__ . '/intake.php';
require_once __DIR__ . '/team.php';
require_once __DIR__ . '/admin.php';

function stage_board(int $bid): array {
    $stages = stages($bid);
    $leads = rows('SELECT l.id, l.name, l.phone, l.stage_key, l.budget_max, l.budget_min, l.purpose, l.areas, l.unit_type, l.score,
                          l.next_action_at, l.last_inbound_at, l.updated_at, l.opted_out, l.human_active,
                          (SELECT COUNT(*) FROM conversations c WHERE c.lead_id=l.id AND c.brokerage_id=l.brokerage_id AND c.unread_count>0) AS unread
                   FROM leads l WHERE l.brokerage_id=? AND l.opted_out=0 ORDER BY l.updated_at DESC LIMIT 500', [$bid]);
    $by = [];
    foreach ($stages as $s) $by[$s['stage_key']] = [];
    foreach ($leads as $l) {
        $k = isset($by[$l['stage_key']]) ? $l['stage_key'] : $stages[0]['stage_key'];
        $by[$k][] = $l;
    }
    foreach ($stages as &$s) {
        $s['leads'] = $by[$s['stage_key']] ?? [];
        $s['count'] = count($s['leads']);
        $s['value'] = array_sum(array_map(fn($l) => (int)($l['budget_max'] ?: $l['budget_min'] ?: 0), $s['leads']));
    }
    unset($s);
    return $stages;
}

function move_lead(int $bid, int $leadId, string $stageKey, ?int $adminId = null): bool {
    $st = row('SELECT * FROM pipeline_stages WHERE brokerage_id=? AND stage_key=?', [$bid, $stageKey]);
    $lead = row('SELECT id FROM leads WHERE id=? AND brokerage_id=?', [$leadId, $bid]);
    if (!$st || !$lead) return false;
    q('UPDATE leads SET stage_key=? WHERE id=? AND brokerage_id=?', [$stageKey, $leadId, $bid]);
    activity($bid, $leadId, $adminId, 'stage', 'Moved to ' . $st['name_en']);
    return true;
}

function leads_query(int $bid, array $f = [], int $limit = 100): array {
    $sql = 'SELECT l.*, (SELECT COUNT(*) FROM conversations c WHERE c.lead_id=l.id AND c.brokerage_id=l.brokerage_id) AS convs,
                   (SELECT MAX(m.created_at) FROM messages m WHERE m.lead_id=l.id AND m.brokerage_id=l.brokerage_id) AS last_msg
            FROM leads l WHERE l.brokerage_id=?';
    $p = [$bid];
    if (!empty($f['q'])) {
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $f['q']) . '%';
        $sql .= ' AND (l.name LIKE ? OR l.phone LIKE ? OR l.email LIKE ?)';
        array_push($p, $like, $like, $like);
    }
    if (!empty($f['stage'])) { $sql .= ' AND l.stage_key=?'; $p[] = $f['stage']; }
    if (!empty($f['human'])) $sql .= ' AND l.human_active=1';
    if (!empty($f['opted'])) $sql .= ' AND l.opted_out=1';
    if ($ag = agent_scope_id()) { $sql .= ' AND (l.assigned_admin_id IS NULL OR l.assigned_admin_id=?)'; $p[] = $ag; }
    $sql .= ' ORDER BY COALESCE(l.updated_at, l.created_at) DESC LIMIT ' . max(1, min(500, $limit));
    return rows($sql, $p);
}

function lead_get(int $bid, int $leadId): ?array {
    $l = row('SELECT * FROM leads WHERE id=? AND brokerage_id=?', [$leadId, $bid]);
    if ($l && ($ag = agent_scope_id()) && !empty($l['assigned_admin_id']) && (int)$l['assigned_admin_id'] !== $ag) return null;
    return $l;
}

function lead_conversations(int $bid, int $leadId): array {
    return rows('SELECT * FROM conversations WHERE brokerage_id=? AND lead_id=? ORDER BY last_message_at DESC', [$bid, $leadId]);
}

function activities_for(int $bid, ?int $leadId = null, int $limit = 30): array {
    if ($leadId) return rows('SELECT a.*, ad.display_name AS who FROM activities a LEFT JOIN admins ad ON ad.id=a.admin_id
                              WHERE a.brokerage_id=? AND a.lead_id=? ORDER BY a.id DESC LIMIT ' . (int)$limit, [$bid, $leadId]);
    return rows('SELECT a.*, ad.display_name AS who, l.name AS lead_name FROM activities a LEFT JOIN admins ad ON ad.id=a.admin_id
                 LEFT JOIN leads l ON l.id=a.lead_id AND l.brokerage_id=a.brokerage_id
                 WHERE a.brokerage_id=? ORDER BY a.id DESC LIMIT ' . (int)$limit, [$bid]);
}

function dashboard_stats(int $bid): array {
    $s = [];
    $s['open_chats'] = (int)val("SELECT COUNT(*) FROM conversations WHERE brokerage_id=? AND last_message_at >= NOW() - INTERVAL 30 DAY", [$bid], 0);
    $s['unread'] = unread_total($bid);
    $s['new_leads_today'] = (int)val('SELECT COUNT(*) FROM leads WHERE brokerage_id=? AND created_at >= CURDATE()', [$bid], 0);
    $s['ai_today'] = (int)val("SELECT COUNT(*) FROM messages WHERE brokerage_id=? AND sender='agent' AND direction='out' AND created_at >= CURDATE()", [$bid], 0);
    $s['human_today'] = (int)val("SELECT COUNT(*) FROM messages WHERE brokerage_id=? AND sender='human' AND direction='out' AND created_at >= CURDATE()", [$bid], 0);
    $s['handoffs'] = (int)val("SELECT COUNT(*) FROM conversations WHERE brokerage_id=? AND mode='human'", [$bid], 0);
    $s['viewings'] = (int)val('SELECT COUNT(*) FROM viewings WHERE brokerage_id=? AND scheduled_at >= CURDATE() AND scheduled_at < CURDATE() + INTERVAL 7 DAY', [$bid], 0);
    $s['pipeline_value'] = (int)val("SELECT COALESCE(SUM(COALESCE(budget_max,budget_min,0)),0) FROM leads WHERE brokerage_id=? AND opted_out=0 AND stage_key NOT IN ('won','lost')", [$bid], 0);
    $s['won'] = (int)val("SELECT COUNT(*) FROM leads WHERE brokerage_id=? AND stage_key='won'", [$bid], 0);
    $s['inbound_week'] = (int)val("SELECT COUNT(*) FROM messages WHERE brokerage_id=? AND direction='in' AND created_at >= NOW() - INTERVAL 7 DAY", [$bid], 0);
    // median first response (minutes) over the last 200 inbound messages that got a reply
    $rows = rows("SELECT TIMESTAMPDIFF(SECOND, i.created_at, (SELECT MIN(o.created_at) FROM messages o WHERE o.conversation_id=i.conversation_id AND o.brokerage_id=i.brokerage_id AND o.direction='out' AND o.id>i.id)) AS gap
                  FROM messages i WHERE i.brokerage_id=? AND i.direction='in' ORDER BY i.id DESC LIMIT 200", [$bid]);
    $gaps = array_values(array_filter(array_map(fn($r) => $r['gap'] === null ? null : (int)$r['gap'], $rows), fn($v) => $v !== null && $v >= 0));
    sort($gaps);
    $s['median_reply_sec'] = $gaps ? $gaps[(int)floor(count($gaps) / 2)] : null;
    return $s;
}

/** Messages per day for the last N days, split inbound/outbound. */
function volume_series(int $bid, int $days = 14): array {
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) $out[date('Y-m-d', strtotime("-$i days"))] = ['in' => 0, 'out' => 0];
    $rows = rows("SELECT DATE(created_at) d, direction, COUNT(*) c FROM messages
                  WHERE brokerage_id=? AND created_at >= CURDATE() - INTERVAL " . (int)$days . " DAY GROUP BY d, direction", [$bid]);
    foreach ($rows as $r) if (isset($out[$r['d']])) $out[$r['d']][$r['direction'] === 'in' ? 'in' : 'out'] = (int)$r['c'];
    return $out;
}

function channel_mix(int $bid): array {
    $rows = rows("SELECT channel, COUNT(*) c FROM conversations WHERE brokerage_id=? AND last_message_at >= NOW() - INTERVAL 30 DAY GROUP BY channel", [$bid]);
    $out = ['whatsapp' => 0, 'instagram' => 0, 'messenger' => 0];
    foreach ($rows as $r) $out[$r['channel']] = (int)$r['c'];
    return $out;
}

/** Conversations that need a human now: unanswered inbound older than 30 minutes, or a handoff waiting. */
function needs_attention(int $bid, int $limit = 6): array {
    return rows("SELECT c.id, c.channel, c.mode, c.last_inbound_at, l.name AS lead_name, l.phone, l.handoff_reason,
                        TIMESTAMPDIFF(MINUTE, c.last_inbound_at, NOW()) AS mins
                 FROM conversations c JOIN leads l ON l.id=c.lead_id AND l.brokerage_id=c.brokerage_id
                 WHERE c.brokerage_id=? AND l.opted_out=0
                   AND ((c.mode='ai' AND c.last_inbound_at > c.last_outbound_at AND c.last_inbound_at <= NOW() - INTERVAL 30 MINUTE)
                     OR c.mode='human')
                 ORDER BY c.last_inbound_at DESC LIMIT " . (int)$limit, [$bid]);
}

function upcoming_viewings(int $bid, int $limit = 5): array {
    return rows('SELECT v.*, l.name AS lead_name, l.phone, p.name AS project FROM viewings v
                 JOIN leads l ON l.id=v.lead_id AND l.brokerage_id=v.brokerage_id
                 LEFT JOIN projects p ON p.id=v.project_id AND p.brokerage_id=v.brokerage_id
                 WHERE v.brokerage_id=? AND v.scheduled_at >= NOW() - INTERVAL 1 DAY ORDER BY v.scheduled_at LIMIT ' . (int)$limit, [$bid]);
}

function top_projects(int $bid, int $limit = 5): array {
    return rows("SELECT p.name, COUNT(m.id) hits FROM messages m
                 JOIN projects p ON p.brokerage_id=m.brokerage_id AND m.body LIKE CONCAT('%', p.name, '%')
                 WHERE m.brokerage_id=? AND m.direction='in' AND m.created_at >= NOW() - INTERVAL 30 DAY
                 GROUP BY p.id, p.name ORDER BY hits DESC LIMIT " . (int)$limit, [$bid]);
}
