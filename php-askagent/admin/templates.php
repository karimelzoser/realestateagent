<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner', 'manager']);
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    if ($a === 'save') {
        $id = (int)post('id');
        $name = preg_replace('/[^a-z0-9_]/', '_', mb_strtolower(post('name'))) ?: '';
        if ($name === '') { set_flash('Template name must be lowercase letters, digits and underscores (WhatsApp requirement).', 'err'); header('Location: templates.php'); exit; }
        $data = [$name, in_array(post('language'), ['ar', 'en'], true) ? post('language') : 'ar',
                 in_array(post('category'), ['marketing', 'utility', 'authentication'], true) ? post('category') : 'utility',
                 mb_substr(post('body'), 0, 1000), mb_substr(post('footer'), 0, 120) ?: null,
                 in_array(post('status'), ['approved', 'pending', 'rejected'], true) ? post('status') : 'approved',
                 in_array(post('use_for'), ['followup', 'reopen', 'handoff', 'any'], true) ? post('use_for') : 'any'];
        if ($id && val('SELECT 1 FROM templates WHERE id=? AND brokerage_id=?', [$id, $bid])) {
            q('UPDATE templates SET name=?, language=?, category=?, body=?, footer=?, status=?, use_for=? WHERE id=? AND brokerage_id=?', array_merge($data, [$id, $bid]));
        } else {
            q('INSERT INTO templates (brokerage_id, channel, name, language, category, body, footer, status, use_for) VALUES (?,?,?,?,?,?,?,?,?)
               ON DUPLICATE KEY UPDATE body=VALUES(body), footer=VALUES(footer), status=VALUES(status), use_for=VALUES(use_for), category=VALUES(category)',
              array_merge([$bid, 'whatsapp'], $data));
        }
        set_flash(t('saved'));
    } elseif ($a === 'del') {
        q('DELETE FROM templates WHERE id=? AND brokerage_id=?', [(int)post('id'), $bid]);
        set_flash(t('deleted'));
    } elseif ($a === 'seed') {
        $existing = (int)val('SELECT COUNT(*) FROM templates WHERE brokerage_id=?', [$bid], 0);
        if ($existing === 0) {
            $rows = [
                ['followup_ar', 'ar', 'utility', 'أهلاً {{1}} 👋 أنا {{2}} من ' . $b['name'] . '. حبيت أطمن: لسه بتدور على وحدة في نفس الميزانية؟ عندي اختيارات جديدة أقدر أبعتهالك.', 'followup'],
                ['followup_en', 'en', 'utility', 'Hi {{1}} 👋 {{2}} from ' . $b['name'] . '. Just checking whether you are still looking — I have new options that fit your budget.', 'followup'],
                ['reopen_ar', 'ar', 'marketing', 'أهلاً {{1}}، في معرضنا الأسبوع ده وحدات جديدة بخطط سداد مرنة. تحب أحجزلك معاينة؟', 'reopen'],
            ];
            foreach ($rows as [$n, $lang, $cat, $body, $use]) {
                q('INSERT INTO templates (brokerage_id, channel, name, language, category, body, status, use_for) VALUES (?,?,?,?,?,?,?,?)',
                  [$bid, 'whatsapp', $n . '_' . $bid, $lang, $cat, $body, 'pending', $use]);
            }
            set_flash('Draft templates added. Rename them to match what you submitted to Meta, then mark them approved.');
        }
    }
    header('Location: templates.php'); exit;
}

$edit = (int)get('edit') ? row('SELECT * FROM templates WHERE id=? AND brokerage_id=?', [(int)get('edit'), $bid]) : null;
$tpls = rows('SELECT * FROM templates WHERE brokerage_id=? ORDER BY use_for, name', [$bid]);
ui_head(t('templates'), ['subtitle' => $b['name'], 'actions' => '<form method="post" style="display:inline">' . csrf_field()
    . '<input type="hidden" name="action" value="seed"><button class="btn btn-ghost">' . icon('sparkles', 15) . ' Add starter templates</button></form>']);
?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 360px">
  <div class="card">
    <div class="card-head"><h2><?= h(t('templates')) ?></h2><span class="muted"><?= count($tpls) ?></span></div>
    <?php if (!$tpls): ?>
      <div class="card-body"><?= empty_state('no_templates', 'no_templates_hint', 'template') ?></div>
    <?php else: ?>
    <div style="overflow:auto">
      <table class="table">
        <thead><tr><th><?= h(t('template_name')) ?></th><th><?= h(t('language')) ?></th><th><?= h(t('use_for')) ?></th><th><?= h(t('status')) ?></th><th><?= h(t('template_body')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($tpls as $tp): ?>
          <tr>
            <td class="mono"><?= h($tp['name']) ?></td>
            <td><?= badge($tp['language'] === 'ar' ? 'AR' : 'EN', 'neutral') ?></td>
            <td><?= badge($tp['use_for'], 'info') ?></td>
            <td><?= badge($tp['status'], $tp['status'] === 'approved' ? 'ok' : ($tp['status'] === 'pending' ? 'warn' : 'danger')) ?></td>
            <td style="max-width:320px"><div class="truncate"><?= h($tp['body']) ?></div></td>
            <td class="nowrap"><a class="btn btn-sm btn-ghost" href="?edit=<?= (int)$tp['id'] ?>"><?= icon('edit', 13) ?></a>
              <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="id" value="<?= (int)$tp['id'] ?>">
                <button class="btn btn-sm btn-ghost" data-confirm="<?= h(t('confirm_delete')) ?>"><?= icon('trash', 13) ?></button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
  <form class="card" method="post">
    <div class="card-head"><h2><?= h($edit ? t('edit') : t('add')) ?></h2></div>
    <div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
      <div class="field"><label><?= h(t('template_name')) ?></label><input class="input mono" name="name" value="<?= h($edit['name'] ?? '') ?>" placeholder="followup_ar" required>
        <span class="hint">Must match the name you submitted in Meta exactly.</span></div>
      <div class="row" style="gap:8px">
        <div class="field" style="flex:1"><label><?= h(t('language')) ?></label><select class="select" name="language">
          <option value="ar"<?= sel((string)($edit['language'] ?? 'ar'), 'ar') ?>>العربية</option><option value="en"<?= sel((string)($edit['language'] ?? ''), 'en') ?>>English</option></select></div>
        <div class="field" style="flex:1"><label><?= h(t('category')) ?></label><select class="select" name="category">
          <?php foreach (['utility', 'marketing', 'authentication'] as $c): ?><option value="<?= $c ?>"<?= sel((string)($edit['category'] ?? 'utility'), $c) ?>><?= $c ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field"><label><?= h(t('template_body')) ?></label><textarea class="textarea" name="body" required placeholder="أهلاً {{1}} 👋"><?= h($edit['body'] ?? '') ?></textarea>
        <span class="hint"><?= h(t('vars_hint')) ?></span></div>
      <div class="field"><label>Footer <span class="hint"><?= h(t('optional')) ?></span></label><input class="input" name="footer" value="<?= h($edit['footer'] ?? '') ?>"></div>
      <div class="row" style="gap:8px">
        <div class="field" style="flex:1"><label><?= h(t('status')) ?></label><select class="select" name="status">
          <?php foreach (['approved', 'pending', 'rejected'] as $s): ?><option value="<?= $s ?>"<?= sel((string)($edit['status'] ?? 'approved'), $s) ?>><?= h(t($s)) ?></option><?php endforeach; ?></select></div>
        <div class="field" style="flex:1"><label><?= h(t('use_for')) ?></label><select class="select" name="use_for">
          <?php foreach (['followup', 'reopen', 'handoff', 'any'] as $u): ?><option value="<?= $u ?>"<?= sel((string)($edit['use_for'] ?? 'any'), $u) ?>><?= h($u) ?></option><?php endforeach; ?></select></div>
      </div>
      <button class="btn btn-primary btn-block"><?= h(t('save')) ?></button>
      <?php if ($edit): ?><a class="btn btn-ghost btn-block" style="margin-top:6px" href="templates.php"><?= h(t('cancel')) ?></a><?php endif; ?>
      <p class="hint muted" style="margin-top:10px">Only <b>approved</b> templates are used by follow-ups and by the inbox outside the 24h window.</p>
    </div>
  </form>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
