<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner']);
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    if ($a === 'add') {
        $u = strtolower(trim(post('username'))); $pw = post('password'); $role = post('role');
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $u)) set_flash('Username: 3 to 40 letters, digits, dot, dash.', 'err');
        elseif (strlen($pw) < 10) set_flash('Password must be at least 10 characters.', 'err');
        elseif (!in_array($role, ['manager', 'agent'], true)) set_flash('Pick a role.', 'err');
        elseif (row('SELECT id FROM admins WHERE username=?', [$u])) set_flash('That username exists.', 'err');
        else {
            q('INSERT INTO admins (username, password_hash, display_name, email, role, locale, theme) VALUES (?,?,?,?,?,?,?)',
              [$u, password_hash($pw, PASSWORD_DEFAULT), mb_substr(trim(post('display_name')) ?: $u, 0, 100), filter_var(post('email'), FILTER_VALIDATE_EMAIL) ?: null, $role, ui_lang(), 'light']);
            q('INSERT IGNORE INTO admin_brokerages (admin_id, brokerage_id) VALUES (?,?)', [(int)db()->lastInsertId(), $bid]);
            set_flash(t('saved'));
        }
    } elseif ($a === 'role') {
        $id = (int)post('id'); $role = post('role');
        if ($id !== (int)$me['id'] && in_array($role, ['manager', 'agent'], true) && row("SELECT id FROM admins WHERE id=? AND role<>'owner'", [$id])) { q('UPDATE admins SET role=? WHERE id=?', [$role, $id]); set_flash(t('saved')); }
    } elseif ($a === 'remove') {
        $id = (int)post('id');
        if ($id !== (int)$me['id'] && row("SELECT id FROM admins WHERE id=? AND role<>'owner'", [$id])) {
            q('DELETE FROM admin_brokerages WHERE admin_id=? AND brokerage_id=?', [$id, $bid]);
            if (!val('SELECT COUNT(*) FROM admin_brokerages WHERE admin_id=?', [$id], 0)) q('DELETE FROM admins WHERE id=?', [$id]);
            q('UPDATE leads SET assigned_admin_id=NULL WHERE brokerage_id=? AND assigned_admin_id=?', [$bid, $id]);
            q('UPDATE tasks SET admin_id=NULL WHERE brokerage_id=? AND admin_id=?', [$bid, $id]);
            set_flash(t('saved'));
        }
    } elseif ($a === 'routing') {
        q('UPDATE brokerages SET routing_mode=? WHERE id=?', [post('routing_mode') === 'round_robin' ? 'round_robin' : 'off', $bid]);
        set_flash(t('saved'));
    }
    header('Location: team.php'); exit;
}
$members = team_members($bid);
$b = get_brokerage($bid);
ui_head('Team', ['subtitle' => $b['name']]);
?>
<div class="card" style="max-width:860px;margin-bottom:14px"><div class="card-head"><h2>Who can do what</h2></div><div class="card-body">
  <p class="muted" style="margin-top:0"><b>Owner</b>: everything, including backups, team and settings. <b>Manager</b>: leads, inbox, catalog, templates, AI control, settings. <b>Agent</b>: dashboard, inbox, pipeline, leads and tasks, and only leads assigned to them or still unassigned.</p>
  <table class="table"><tr><th>Name</th><th>Login</th><th>Role</th><th></th></tr>
  <?php foreach ($members as $m): ?><tr><td><?= h($m['display_name'] ?: $m['username']) ?></td><td><?= h($m['username']) ?></td>
    <td><?php if ($m['role'] === 'owner'): ?>owner<?php else: ?><form method="post" class="row" style="gap:6px"><?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
      <select class="select" name="role" data-autosubmit><option<?= $m['role'] === 'manager' ? ' selected' : '' ?>>manager</option><option<?= $m['role'] === 'agent' ? ' selected' : '' ?>>agent</option></select></form><?php endif; ?></td>
    <td><?php if ($m['role'] !== 'owner'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn btn-sm btn-danger" data-confirm="Remove this person?">Remove</button></form><?php endif; ?></td></tr><?php endforeach; ?></table>
</div></div>
<div class="card" style="max-width:860px;margin-bottom:14px"><div class="card-head"><h2>Add a team member</h2></div><div class="card-body">
  <form method="post" class="row" style="gap:8px;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <input class="input" name="display_name" placeholder="Name" style="max-width:160px"><input class="input" name="username" placeholder="login" style="max-width:140px" required>
    <input class="input" name="email" type="email" placeholder="email (task reminders)" style="max-width:200px"><input class="input" name="password" type="password" placeholder="password (10+)" style="max-width:160px" required autocomplete="new-password">
    <select class="select" name="role" style="max-width:130px"><option>agent</option><option>manager</option></select><button class="btn btn-primary">Add</button>
  </form>
</div></div>
<div class="card" style="max-width:860px"><div class="card-head"><h2>Lead routing</h2></div><div class="card-body">
  <form method="post" class="row" style="gap:8px"><?= csrf_field() ?><input type="hidden" name="action" value="routing">
    <select class="select" name="routing_mode" style="max-width:260px"><option value="off"<?= $b['routing_mode'] === 'off' ? ' selected' : '' ?>>Off, leads stay unassigned</option><option value="round_robin"<?= $b['routing_mode'] === 'round_robin' ? ' selected' : '' ?>>Round robin, new leads go to agents in turn</option></select>
    <button class="btn btn-primary"><?= h(t('save_changes')) ?></button></form>
  <p class="muted" style="font-size:12.5px">Each routed lead also gets a "Follow up" task due in one hour for its agent.</p>
</div></div>
<?php ui_foot(['csrf' => csrf()]); ?>
