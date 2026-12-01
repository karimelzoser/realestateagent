<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner', 'manager']);
$me = admin_user();
$isOwner = ($me['role'] ?? '') === 'owner';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isOwner && post('action') === 'create') {
    $name = mb_substr(post('name'), 0, 190);
    if (mb_strlen($name) < 2) { set_flash('Brokerage name is required.', 'err'); header('Location: brokerages.php'); exit; }
    $lang = in_array(post('language'), ['ar', 'en'], true) ? post('language') : 'ar';
    $phone = preg_replace('/\D+/', '', post('consultant_phone'));
    $src = (int)post('copy_from') ? get_brokerage((int)post('copy_from')) : null;
    q('INSERT INTO brokerages (name, agent_name, language_default, consultant_phone) VALUES (?,?,?,?)',
      [$name, mb_substr(post('agent_name'), 0, 100) ?: 'Salma', $lang, $phone ?: null]);
    $new = (int)db()->lastInsertId();
    ensure_stages($new);
    $copied = [];
    if ($src) {
        $cols = ['tone', 'dialect', 'emoji_level', 'reply_speed', 'max_bubbles', 'voice_reply', 'voice_name', 'ack_reaction', 'followup_enabled', 'followup_hours',
                 'quiet_from', 'quiet_to', 'extra_instructions', 'handoff_value_egp', 'chat_model', 'vision_model', 'stt_model', 'tts_model', 'tts_provider', 'embedding_model', 'embedding_dims', 'action_modes', 'brand_color', 'logo_url'];
        if (post('copy_key') === '1') { $cols[] = 'openai_key_enc'; $cols[] = 'gemini_key_enc'; }
        $set = implode(',', array_map(fn($c) => "$c=?", $cols));
        q("UPDATE brokerages SET $set WHERE id=?", array_merge(array_map(fn($c) => $src[$c], $cols), [$new]));
        $copied[] = 'persona, pacing, AI switches, models' . (post('copy_key') === '1' ? ', OpenAI key' : '');
        if (post('copy_templates') === '1') {
            foreach (rows('SELECT * FROM templates WHERE brokerage_id=?', [(int)$src['id']]) as $t) {
                q("INSERT IGNORE INTO templates (brokerage_id, channel, name, language, category, body, footer, buttons, status, use_for) VALUES (?,?,?,?,?,?,?,?,'pending',?)",
                  [$new, $t['channel'], $t['name'], $t['language'], $t['category'], $t['body'], $t['footer'], $t['buttons'], $t['use_for']]);
            }
            $copied[] = 'message templates (marked pending: confirm them against the new WhatsApp account)';
        }
        if (post('copy_stages') === '1') {
            q('DELETE FROM pipeline_stages WHERE brokerage_id=?', [$new]);
            q('INSERT INTO pipeline_stages (brokerage_id, stage_key, name_en, name_ar, position, kind, color) SELECT ?, stage_key, name_en, name_ar, position, kind, color FROM pipeline_stages WHERE brokerage_id=?', [$new, (int)$src['id']]);
            $copied[] = 'pipeline stages';
        }
    }
    activity($new, null, (int)$me['id'], 'setup', 'Brokerage created' . ($src ? ' (settings copied from ' . $src['name'] . ')' : ''));
    $_SESSION['bid'] = $new;
    set_flash('Created ' . $name . '. ' . ($copied ? 'Copied: ' . implode('; ', $copied) . '. ' : '') . 'Next: connect its WhatsApp number, then add its catalog.');
    header('Location: brokerages.php'); exit;
}

$cur = cur_brokerage();
$list = brokerages_for_admin();
ui_head(t('brokerages'), ['subtitle' => count($list) . ' total']);
?>
<div class="card" style="margin-bottom:16px">
  <div class="card-head"><h2>Your brokerages</h2></div>
  <div class="card-body" style="overflow-x:auto">
    <table class="table">
      <thead><tr><th>Name</th><th>WhatsApp</th><th>AI key</th><th>Units</th><th>Knowledge</th><th>Leads</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($list as $br): $id = (int)$br['id']; $bb = get_brokerage($id); ?>
        <tr>
          <td><b><?= h($br['name']) ?></b><?= $cur && (int)$cur['id'] === $id ? ' ' . badge('current', 'ok') : '' ?><?= $br['active'] ? '' : ' ' . badge('paused', 'warn') ?></td>
          <td><?= (int)val("SELECT COUNT(*) FROM channel_accounts WHERE brokerage_id=? AND active=1", [$id], 0) ? '✓' : '—' ?></td>
          <td><?= brokerage_openai_key($bb) ? '✓' : '—' ?></td>
          <td><?= (int)val('SELECT COUNT(*) FROM units WHERE brokerage_id=?', [$id], 0) ?></td>
          <td><?= (int)val('SELECT COUNT(*) FROM kb_docs WHERE brokerage_id=?', [$id], 0) ?></td>
          <td><?= (int)val('SELECT COUNT(*) FROM leads WHERE brokerage_id=?', [$id], 0) ?></td>
          <td><form method="post" action="index.php"><?= csrf_field() ?><input type="hidden" name="action" value="select"><input type="hidden" name="bid" value="<?= $id ?>"><input type="hidden" name="next" value="settings.php"><button class="btn btn-ghost btn-sm">Open</button></form></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($isOwner): ?>
<form class="card" method="post" style="max-width:820px">
  <div class="card-head"><h2>Add a brokerage</h2></div>
  <div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <p class="muted" style="margin-top:0">Each brokerage has its own leads, catalog, documents, WhatsApp number and assistant. Nothing is shared between them. After you create it, connect its WhatsApp in Settings, Channels, then import its catalog (one CSV with developer, project and unit per row works).</p>
    <div class="form-grid">
      <div class="field"><label>Brokerage name</label><input class="input" name="name" required></div>
      <div class="field"><label>Assistant name</label><input class="input" name="agent_name" value="Salma"></div>
      <div class="field"><label>Language</label><select class="select" name="language"><option value="ar">العربية</option><option value="en">English</option></select></div>
      <div class="field"><label>Consultant phone (gets handoff alerts)</label><input class="input" name="consultant_phone" placeholder="201001234567"></div>
      <div class="field full"><label>Copy settings from</label>
        <select class="select" name="copy_from"><option value="0">Start empty</option>
          <?php foreach ($list as $br): ?><option value="<?= (int)$br['id'] ?>"><?= h($br['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field full">
        <label class="switch"><input type="checkbox" name="copy_key" value="1"><span class="track"></span>Also reuse its OpenAI key</label>
        <label class="switch"><input type="checkbox" name="copy_templates" value="1"><span class="track"></span>Also copy message templates (saved as pending)</label>
        <label class="switch"><input type="checkbox" name="copy_stages" value="1"><span class="track"></span>Also copy pipeline stages</label>
        <p class="muted" style="font-size:12.5px">Copying never includes leads, messages, catalog, documents or the WhatsApp connection. Persona, pacing, AI switches and model choice are always copied when you pick a source.</p>
      </div>
    </div>
    <button class="btn btn-primary">Create brokerage</button>
  </div>
</form>
<?php endif; ?>
<?php ui_foot(['csrf' => csrf()]); ?>
