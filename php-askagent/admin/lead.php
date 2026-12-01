<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];

/* create / update a lead */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    $leadId = (int)post('id');
    if ($action === 'save') {
        $phone = normalize_phone(post('phone'));
        if (strlen($phone) < 8 || strlen($phone) > 15) { set_flash('Enter a valid phone number.', 'err'); header('Location: lead.php?new=1'); exit; }
        if ($leadId && !lead_get($bid, $leadId)) { http_response_code(404); exit(t('not_allowed')); }
        if (!$leadId) {
            $lead = find_or_create_lead($bid, $phone, post('name') ?: null, 'Added by ' . ($me['display_name'] ?: $me['username']), 'manual');
            $leadId = (int)$lead['id'];
            $conv = conversation_for($bid, $leadId, 'whatsapp', $phone);
        } else {
            $other = row('SELECT id FROM leads WHERE brokerage_id=? AND phone=? AND id<>?', [$bid, $phone, $leadId]);
            if ($other) { set_flash('Another lead already has this phone.', 'err'); header('Location: lead.php?id=' . $leadId); exit; }
            q('UPDATE leads SET phone=? WHERE id=? AND brokerage_id=?', [$phone, $leadId, $bid]);
        }
        apply_lead_updates($bid, $leadId, [
            'name' => post('name'), 'email' => post('email'), 'budget_min' => post('budget_min'), 'budget_max' => post('budget_max'),
            'areas' => post('areas'), 'unit_type' => post('unit_type'), 'payment_mode' => post('payment_mode'), 'down_payment' => post('down_payment'),
            'purpose' => post('purpose'), 'timeline' => post('timeline'), 'stage_key' => post('stage_key'),
        ]);
        if (post('notes') !== '') apply_lead_updates($bid, $leadId, ['notes' => post('notes')]);
        activity($bid, $leadId, (int)$me['id'], 'update', 'Lead details updated');
        set_flash(t('lead_saved'));
        header('Location: lead.php?id=' . $leadId); exit;
    }
    if ($action === 'delete' && $leadId) {
        require_role(['owner', 'manager']);
        q('DELETE FROM leads WHERE id=? AND brokerage_id=?', [$leadId, $bid]);
        set_flash(t('deleted'));
        header('Location: leads.php'); exit;
    }
    if ($action === 'viewing' && $leadId) {
        $ts = strtotime(post('when'));
        if ($ts) {
            q('INSERT INTO viewings (brokerage_id, lead_id, scheduled_at, status, notes) VALUES (?,?,?,?,?)',
              [$bid, $leadId, date('Y-m-d H:i:s', $ts), post('status') ?: 'confirmed', mb_substr(post('notes'), 0, 500)]);
            activity($bid, $leadId, (int)$me['id'], 'viewing', 'Viewing set for ' . date('j M H:i', $ts));
            set_flash(t('saved'));
        }
        header('Location: lead.php?id=' . $leadId); exit;
    }
    if ($action === 'mode' && $leadId) {
        foreach (lead_conversations($bid, $leadId) as $c) conv_set_mode($bid, (int)$c['id'], post('mode'), 'Changed from lead page', (int)$me['id']);
        set_flash(t('saved'));
        header('Location: lead.php?id=' . $leadId); exit;
    }
}

$isNew = isset($_GET['new']);
$leadId = (int)get('id');
$lead = $leadId ? lead_get($bid, $leadId) : null;
if ($leadId && !$lead) { http_response_code(404); ui_head(t('leads')); echo '<div class="card"><div class="card-body">' . empty_state('not_allowed', 'empty', 'alert') . '</div></div>'; ui_foot(['csrf' => csrf()]); exit; }

if (!$isNew && !$lead) { header('Location: leads.php'); exit; }

$stagesList = stages($bid);
$convs = $lead ? lead_conversations($bid, $lead['id']) : [];
$facts = $lead ? facts_get($bid, (int)$lead['id']) : [];
$acts = $lead ? activities_for($bid, (int)$lead['id'], 20) : [];
$views = $lead ? rows('SELECT * FROM viewings WHERE brokerage_id=? AND lead_id=? ORDER BY scheduled_at DESC LIMIT 10', [$bid, (int)$lead['id']]) : [];
$msgs = $lead && $convs ? rows('SELECT * FROM messages WHERE brokerage_id=? AND conversation_id=? ORDER BY id DESC LIMIT 12', [$bid, (int)$convs[0]['id']]) : [];

ui_head($isNew ? t('new_lead') : (string)($lead['name'] ?: '+' . $lead['phone']), ['subtitle' => $lead ? $lead['phone'] : '', 'actions' =>
    '<a class="btn btn-ghost" href="leads.php">' . icon(is_rtl() ? 'chevron-right' : 'chevron-left', 15) . ' ' . h(t('back')) . '</a>'
    . ($convs ? '<a class="btn btn-primary" href="inbox.php?conv=' . (int)$convs[0]['id'] . '">' . icon('inbox', 15) . ' ' . h(t('open_in_inbox')) . '</a>' : '')]);
?>
<div class="grid" style="grid-template-columns:minmax(0,1.5fr) minmax(0,1fr)">
  <div class="stack">
    <form class="card" method="post">
      <div class="card-head"><h2><?= h($isNew ? t('new_lead') : t('lead_details')) ?></h2><span class="spacer"></span>
        <?php if ($lead): ?><?= mode_badge((string)($convs[0]['mode'] ?? 'ai')) ?><?php endif; ?></div>
      <div class="card-body">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int)($lead['id'] ?? 0) ?>">
        <div class="form-grid">
          <div class="field"><label><?= h(t('contact')) ?> · phone</label><input class="input" name="phone" required value="<?= h($lead['phone'] ?? '') ?>" placeholder="201001234567"></div>
          <div class="field"><label><?= h(t('leads')) ?> · name</label><input class="input" name="name" value="<?= h($lead['name'] ?? '') ?>"></div>
          <div class="field"><label>Email <span class="hint"><?= h(t('optional')) ?></span></label><input class="input" type="email" name="email" value="<?= h($lead['email'] ?? '') ?>"></div>
          <div class="field"><label><?= h(t('by_stage')) ?></label><select class="select" name="stage_key">
            <?php foreach ($stagesList as $st): ?><option value="<?= h($st['stage_key']) ?>"<?= sel((string)($lead['stage_key'] ?? 'new'), (string)$st['stage_key']) ?>><?= h(pick($st, 'name_en', 'name_ar')) ?></option><?php endforeach; ?>
          </select></div>
          <div class="field"><label><?= h(t('budget')) ?> min (EGP)</label><input class="input" name="budget_min" inputmode="numeric" value="<?= h($lead['budget_min'] ?? '') ?>"></div>
          <div class="field"><label><?= h(t('budget')) ?> max (EGP)</label><input class="input" name="budget_max" inputmode="numeric" value="<?= h($lead['budget_max'] ?? '') ?>"></div>
          <div class="field"><label><?= h(t('area')) ?></label><input class="input" name="areas" value="<?= h($lead['areas'] ?? '') ?>" placeholder="New Cairo, Sheikh Zayed"></div>
          <div class="field"><label><?= h(t('unit_type')) ?></label><input class="input" name="unit_type" value="<?= h($lead['unit_type'] ?? '') ?>" placeholder="apartment"></div>
          <div class="field"><label><?= h(t('purpose')) ?></label><select class="select" name="purpose">
            <option value="">—</option><option value="live"<?= sel((string)($lead['purpose'] ?? ''), 'live') ?>>live</option><option value="invest"<?= sel((string)($lead['purpose'] ?? ''), 'invest') ?>>invest</option>
          </select></div>
          <div class="field"><label><?= h(t('payment')) ?></label><select class="select" name="payment_mode">
            <option value="">—</option><option value="cash"<?= sel((string)($lead['payment_mode'] ?? ''), 'cash') ?>>cash</option><option value="installments"<?= sel((string)($lead['payment_mode'] ?? ''), 'installments') ?>>installments</option>
          </select></div>
          <div class="field"><label><?= h(t('down_payment')) ?> (EGP)</label><input class="input" name="down_payment" inputmode="numeric" value="<?= h($lead['down_payment'] ?? '') ?>"></div>
          <div class="field"><label><?= h(t('timeline')) ?></label><input class="input" name="timeline" value="<?= h($lead['timeline'] ?? '') ?>" placeholder="within 3 months"></div>
          <div class="field full"><label><?= h(t('notes')) ?></label><textarea class="textarea" name="notes" placeholder="<?= h(t('add_note')) ?>"></textarea></div>
        </div>
        <div class="row"><button class="btn btn-primary"><?= h(t('save_changes')) ?></button>
          <?php if ($lead): ?><span class="spacer"></span>
            <button class="btn btn-danger btn-sm" name="action" value="delete" data-confirm="<?= h(t('confirm_delete')) ?>"><?= h(t('delete')) ?></button>
          <?php endif; ?>
        </div>
      </div>
    </form>

    <?php if ($lead && $msgs): ?>
    <div class="card">
      <div class="card-head"><h2><?= h(t('history')) ?></h2><span class="spacer"></span>
        <?php if ($convs): ?><a class="btn btn-sm btn-ghost" href="inbox.php?conv=<?= (int)$convs[0]['id'] ?>"><?= h(t('open_in_inbox')) ?></a><?php endif; ?></div>
      <div class="card-body" style="display:flex;flex-direction:column;gap:8px;max-height:420px;overflow:auto">
        <?php foreach (array_reverse($msgs) as $m) echo msg_bubble_html($m, $convs[0], $me); ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="stack">
    <?php if ($lead): ?>
    <div class="card">
      <div class="card-head"><h2><?= h(t('facts')) ?></h2></div>
      <div class="card-body">
        <?php if (!$facts): ?><p class="muted" style="font-size:12.5px"><?= h(t('empty')) ?></p>
        <?php else: foreach ($facts as $k => $v): ?>
          <div class="fact"><span class="k"><?= h($k) ?></span><span class="v"><?= h($v) ?></span></div>
        <?php endforeach; endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2><?= h(t('filter_ai')) ?> / <?= h(t('filter_human')) ?></h2></div>
      <div class="card-body">
        <form method="post" class="row" style="gap:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$lead['id'] ?>">
          <input type="hidden" name="action" value="mode">
          <button class="btn btn-sm" name="mode" value="ai"><?= icon('sparkles', 13) ?> <?= h(t('give_to_ai')) ?></button>
          <button class="btn btn-sm" name="mode" value="human"><?= icon('user', 13) ?> <?= h(t('take_over')) ?></button>
          <button class="btn btn-sm btn-ghost" name="mode" value="paused"><?= icon('clock', 13) ?> <?= h(t('pause_ai')) ?></button>
        </form>
        <?php if ($lead['handoff_reason']): ?><p class="muted" style="font-size:12.5px;margin-top:10px"><b><?= h(t('handoff_reason')) ?>:</b> <?= h($lead['handoff_reason']) ?></p><?php endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2><?= h(t('book_viewing')) ?></h2></div>
      <div class="card-body">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="viewing"><input type="hidden" name="id" value="<?= (int)$lead['id'] ?>">
          <div class="field"><label>When</label><input class="input" type="datetime-local" name="when" required></div>
          <div class="field"><label>Status</label><select class="select" name="status"><option value="confirmed">confirmed</option><option value="requested">requested</option></select></div>
          <button class="btn btn-primary btn-sm"><?= h(t('save')) ?></button>
        </form>
        <?php foreach ($views as $v): ?>
          <div class="row" style="gap:8px;padding:6px 0;border-bottom:1px solid var(--border);font-size:12.5px">
            <?= icon('calendar', 13) ?><span><?= h(date('j M H:i', strtotime((string)$v['scheduled_at']))) ?></span><span class="spacer"></span><?= badge($v['status'], $v['status'] === 'confirmed' ? 'ok' : 'neutral') ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2>Tasks</h2></div>
      <div class="card-body">
        <form method="post" action="tasks.php" class="row" style="gap:6px;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="action" value="add"><input type="hidden" name="lead_id" value="<?= (int)$lead['id'] ?>"><input type="hidden" name="back" value="lead">
          <input class="input" name="title" placeholder="Call back, send brochure..." required style="flex:1;min-width:140px"><input class="input" type="datetime-local" name="due" style="max-width:190px"><button class="btn btn-sm btn-primary">Add</button></form>
        <?php foreach (rows('SELECT t.*, a.display_name AS who FROM tasks t LEFT JOIN admins a ON a.id=t.admin_id WHERE t.brokerage_id=? AND t.lead_id=? AND t.done_at IS NULL ORDER BY t.due_at', [$bid, (int)$lead['id']]) as $tk): ?>
          <div style="font-size:12.5px;padding:5px 0"><?= h($tk['title']) ?> <span class="muted">· <?= h($tk['who'] ?: 'unassigned') ?><?= $tk['due_at'] ? ' · ' . h(date('j M H:i', strtotime((string)$tk['due_at']))) : '' ?></span></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2><?= h(t('recent_activity')) ?></h2></div>
      <div class="card-body"><div class="timeline">
        <?php foreach ($acts as $a): ?>
          <div class="item"><span class="when"><?= h(ago($a['created_at'])) ?></span><span class="what"><?= h($a['body']) ?></span></div>
        <?php endforeach; ?>
        <?php if (!$acts): ?><p class="muted" style="font-size:12.5px"><?= h(t('empty')) ?></p><?php endif; ?>
      </div></div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
