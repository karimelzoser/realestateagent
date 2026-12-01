<?php
declare(strict_types=1);
/** Team roles, lead routing, tasks and reminders. Roles: owner (everything), manager (day-to-day setup, no backups/team), agent (own leads, inbox, tasks). */

const ROLE_PAGES_AGENT = ['index.php', 'inbox.php', 'pipeline.php', 'leads.php', 'lead.php', 'tasks.php', 'logout.php', 'api.php', 'media.php', 'login.php'];

function role_of(?array $u = null): string { $u = $u ?? admin_user(); return (string)($u['role'] ?? 'agent'); }

function agent_can_see_lead(array $lead, ?array $u = null): bool {
    $u = $u ?? admin_user();
    if (role_of($u) !== 'agent') return true;
    return empty($lead['assigned_admin_id']) || (int)$lead['assigned_admin_id'] === (int)$u['id'];
}

function team_members(int $bid): array {
    return rows("SELECT a.id, a.username, a.display_name, a.email, a.role FROM admins a
                 WHERE a.role='owner' OR a.id IN (SELECT admin_id FROM admin_brokerages WHERE brokerage_id=?) ORDER BY a.role, a.username", [$bid]);
}

/** Round-robin among agents and managers of the brokerage. Returns the admin id or null (routing off or nobody to assign). */
function route_lead(int $bid, int $leadId): ?int {
    $b = row('SELECT routing_mode, routing_last_admin FROM brokerages WHERE id=?', [$bid]);
    if (!$b || ($b['routing_mode'] ?? 'off') !== 'round_robin') return null;
    $pool = array_values(array_filter(team_members($bid), fn($m) => in_array($m['role'], ['agent', 'manager'], true)));
    if (!$pool) return null;
    $ids = array_map(fn($m) => (int)$m['id'], $pool);
    sort($ids);
    $next = $ids[0];
    foreach ($ids as $i) if ($i > (int)$b['routing_last_admin']) { $next = $i; break; }
    q('UPDATE leads SET assigned_admin_id=? WHERE id=? AND brokerage_id=? AND assigned_admin_id IS NULL', [$next, $leadId, $bid]);
    q('UPDATE brokerages SET routing_last_admin=? WHERE id=?', [$next, $bid]);
    q('UPDATE conversations SET assigned_admin_id=? WHERE lead_id=? AND brokerage_id=? AND assigned_admin_id IS NULL', [$next, $leadId, $bid]);
    activity($bid, $leadId, null, 'routed', 'Assigned to ' . (string)val('SELECT COALESCE(display_name, username) FROM admins WHERE id=?', [$next], '#' . $next));
    task_add($bid, $leadId, $next, 'Follow up with new lead', date('Y-m-d H:i:s', time() + 3600), null);
    return $next;
}

function task_add(int $bid, ?int $leadId, ?int $adminId, string $title, ?string $due, ?int $createdBy): int {
    q('INSERT INTO tasks (brokerage_id, lead_id, admin_id, title, due_at, created_by) VALUES (?,?,?,?,?,?)',
      [$bid, $leadId ?: null, $adminId ?: null, mb_substr(trim($title), 0, 190), $due ?: null, $createdBy]);
    return (int)db()->lastInsertId();
}

function tasks_open(int $bid, ?int $adminId = null, int $limit = 200): array {
    $sql = 'SELECT t.*, l.name AS lead_name, l.phone AS lead_phone, a.display_name AS who FROM tasks t LEFT JOIN leads l ON l.id=t.lead_id AND l.brokerage_id=t.brokerage_id
            LEFT JOIN admins a ON a.id=t.admin_id WHERE t.brokerage_id=? AND t.done_at IS NULL';
    $p = [$bid];
    if ($adminId) { $sql .= ' AND t.admin_id=?'; $p[] = $adminId; }
    return rows($sql . ' ORDER BY (t.due_at IS NULL), t.due_at LIMIT ' . (int)$limit, $p);
}

function tasks_overdue_count(int $bid, ?int $adminId = null): int {
    return (int)val('SELECT COUNT(*) FROM tasks WHERE brokerage_id=? AND done_at IS NULL AND due_at IS NOT NULL AND due_at < NOW()' . ($adminId ? ' AND admin_id=?' : ''), $adminId ? [$bid, $adminId] : [$bid], 0);
}

/** Cron: one reminder per due task. Email to the assignee when they have an address (host mail(), unverified); always an activity line. */
function tasks_send_reminders(): int {
    $n = 0;
    foreach (rows('SELECT t.*, a.email, a.display_name FROM tasks t LEFT JOIN admins a ON a.id=t.admin_id WHERE t.done_at IS NULL AND t.reminded_at IS NULL AND t.due_at IS NOT NULL AND t.due_at <= NOW() LIMIT 50') as $t) {
        q('UPDATE tasks SET reminded_at=NOW() WHERE id=? AND reminded_at IS NULL', [(int)$t['id']]);
        activity((int)$t['brokerage_id'], $t['lead_id'] ? (int)$t['lead_id'] : null, $t['admin_id'] ? (int)$t['admin_id'] : null, 'task_due', 'Task due: ' . $t['title']);
        if (!empty($t['email']) && filter_var($t['email'], FILTER_VALIDATE_EMAIL))
            @mail($t['email'], '=?UTF-8?B?' . base64_encode('ASK task due: ' . $t['title']) . '?=', 'Task due: ' . $t['title'], "Content-Type: text/plain; charset=UTF-8\r\n");
        $n++;
    }
    return $n;
}

/** Admin id when the signed-in web user is an agent (limited to own and unassigned leads), else null. Cron, API and webhooks are never limited. */
function agent_scope_id(): ?int {
    if (PHP_SAPI === 'cli' || empty($_SESSION['admin'])) return null;
    $u = admin_user();
    return $u && role_of($u) === 'agent' ? (int)$u['id'] : null;
}
