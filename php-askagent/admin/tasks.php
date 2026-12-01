<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];
$isAgent = role_of($me) === 'agent';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    if ($a === 'add') {
        $title = trim(post('title'));
        $leadId = (int)post('lead_id') ?: null;
        if ($leadId) { $L = lead_get($bid, $leadId); if (!$L || !agent_can_see_lead($L, $me)) { http_response_code(404); exit('Not found'); } }
        $who = $isAgent ? (int)$me['id'] : ((int)post('admin_id') ?: (int)$me['id']);
        $due = post('due') !== '' ? date('Y-m-d H:i:s', (int)strtotime(post('due'))) : null;
        if ($title === '') set_flash('Write what needs doing.', 'err');
        else { task_add($bid, $leadId, $who, $title, $due, (int)$me['id']); set_flash(t('saved')); }
        header('Location: ' . ($leadId && post('back') === 'lead' ? 'lead.php?id=' . $leadId : 'tasks.php')); exit;
    }
    if ($a === 'done') {
        $t = row('SELECT * FROM tasks WHERE id=? AND brokerage_id=?', [(int)post('id'), $bid]);
        if ($t && (!$isAgent || (int)$t['admin_id'] === (int)$me['id'])) q('UPDATE tasks SET done_at=NOW() WHERE id=?', [(int)$t['id']]);
        header('Location: ' . (post('back') ?: 'tasks.php')); exit;
    }
}
$mine = $isAgent || get('mine') === '1';
$tasks = tasks_open($bid, $mine ? (int)$me['id'] : null);
$members = team_members($bid);
ui_head('Tasks', ['subtitle' => count($tasks) . ' open · ' . tasks_overdue_count($bid, $mine ? (int)$me['id'] : null) . ' overdue']);
?>
<div class="card" style="max-width:900px;margin-bottom:14px"><div class="card-body">
  <form method="post" class="row" style="gap:8px;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <input class="input" name="title" placeholder="What needs doing (call back, send brochure...)" style="flex:1;min-width:220px" required>
    <input class="input" type="datetime-local" name="due" style="max-width:210px">
    <?php if (!$isAgent): ?><select class="select" name="admin_id" style="max-width:180px"><?php foreach ($members as $m): ?><option value="<?= (int)$m['id'] ?>"<?= (int)$m['id'] === (int)$me['id'] ? ' selected' : '' ?>><?= h($m['display_name'] ?: $m['username']) ?></option><?php endforeach; ?></select><?php endif; ?>
    <button class="btn btn-primary">Add task</button>
    <?php if (!$isAgent): ?><a class="btn btn-ghost" href="?mine=<?= $mine ? '0' : '1' ?>"><?= $mine ? 'Show everyone' : 'Only mine' ?></a><?php endif; ?>
  </form>
</div></div>
<div class="card" style="max-width:900px"><div class="card-body">
  <?php if (!$tasks): ?><p class="muted">Nothing open.</p><?php endif; ?>
  <?php foreach ($tasks as $t): $late = $t['due_at'] && strtotime((string)$t['due_at']) < time(); ?>
    <form method="post" class="row" style="gap:10px;padding:8px 0;border-bottom:1px solid var(--border);align-items:center"><?= csrf_field() ?><input type="hidden" name="action" value="done"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
      <button class="btn btn-sm" title="Mark done">✓</button>
      <span style="flex:1"><?= h($t['title']) ?><?php if ($t['lead_id']): ?> · <a href="lead.php?id=<?= (int)$t['lead_id'] ?>"><?= h($t['lead_name'] ?: $t['lead_phone']) ?></a><?php endif; ?>
        <span class="muted" style="font-size:12px"> · <?= h($t['who'] ?: 'unassigned') ?></span></span>
      <span style="font-size:12.5px;<?= $late ? 'color:#b91c1c;font-weight:600' : '' ?>"><?= $t['due_at'] ? h(date('j M H:i', strtotime((string)$t['due_at']))) . ($late ? ' (overdue)' : '') : 'no date' ?></span>
    </form>
  <?php endforeach; ?>
</div></div>
<?php ui_foot(['csrf' => csrf()]); ?>
