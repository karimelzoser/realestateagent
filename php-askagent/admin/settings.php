<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
require_once __DIR__ . '/../lib/rag.php';
require_once __DIR__ . '/../lib/channels.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner', 'manager']);
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];
$tab = get('tab', 'general');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    try {
        if ($a === 'general') {
            $hv = (int)preg_replace('/\D/', '', post('handoff_value_egp'));
            q('UPDATE brokerages SET name=?, agent_name=?, language_default=?, consultant_phone=?, handoff_value_egp=?, brand_color=?, active=? WHERE id=?',
              [mb_substr(post('name') ?: $b['name'], 0, 190), mb_substr(post('agent_name') ?: 'Assistant', 0, 100),
               in_array(post('language_default'), ['ar', 'en'], true) ? post('language_default') : 'ar',
               normalize_phone(post('consultant_phone')) ?: null, $hv, preg_match('/^#[0-9a-fA-F]{6}$/', post('brand_color')) ? post('brand_color') : '#0f766e',
               post('active') === '1' ? 1 : 0, $bid]);
            set_flash(t('saved'));
            header('Location: settings.php?tab=general'); exit;
        }
        if ($a === 'persona') {
            q('UPDATE brokerages SET tone=?, dialect=?, emoji_level=?, reply_speed=?, max_bubbles=?, voice_reply=?, voice_name=?, ack_reaction=?,
                    followup_enabled=?, followup_hours=?, quiet_from=?, quiet_to=?, extra_instructions=? WHERE id=?',
              [in_array(post('tone'), ['warm', 'professional', 'concise'], true) ? post('tone') : 'warm',
               in_array(post('dialect'), ['egyptian', 'gulf', 'msa'], true) ? post('dialect') : 'egyptian',
               max(0, min(2, (int)post('emoji_level'))),
               post('reply_speed') === 'instant' ? 'instant' : 'human',
               max(1, min(5, (int)post('max_bubbles'))),
               post('voice_reply') === '1' ? 1 : 0,
               in_array(post('voice_name'), ['alloy', 'echo', 'fable', 'onyx', 'nova', 'shimmer'], true) ? post('voice_name') : 'alloy',
               post('ack_reaction') === '1' ? 1 : 0,
               post('followup_enabled') === '1' ? 1 : 0,
               mb_substr(preg_replace('/[^0-9,]/', '', post('followup_hours')) ?: '20,72', 0, 60),
               max(0, min(23, (int)post('quiet_from'))), max(0, min(23, (int)post('quiet_to'))),
               mb_substr(post('extra_instructions'), 0, 4000), $bid]);
            set_flash(t('saved'));
            header('Location: settings.php?tab=persona'); exit;
        }
        if ($a === 'ai') {
            $cur = get_brokerage($bid);
            $pick = function (string $kind, string $field) {
                $custom = trim(post($field . '_custom'));
                $v = $custom !== '' ? $custom : post($field);
                return preg_match('/^[A-Za-z0-9._:-]{2,60}$/', $v) ? $v : model_defaults()[$kind];
            };
            $sets = 'chat_model=?, vision_model=?, stt_model=?, embedding_model=?, embedding_dims=?, tts_provider=?, tts_model=?';
            $tts = explode('|', post('tts_choice') ?: (tts_provider($cur) . '|' . ($cur['tts_model'] ?: 'tts-1')), 2);
            $prov = in_array($tts[0], ['off', 'openai', 'gemini'], true) ? $tts[0] : 'off';
            $ttsModel = preg_match('/^[A-Za-z0-9._:-]{2,60}$/', (string)($tts[1] ?? '')) ? $tts[1] : 'off';
            $gk = post('gemini_key');
            $hasGemini = $gk !== '' || !empty($cur['gemini_key_enc']);
            $note = '';
            if ($prov === 'gemini' && !$hasGemini) { $prov = 'off'; $ttsModel = 'off'; $note = ' Gemini voice stays off until you save a Gemini key.'; }
            $vals = [$pick('chat', 'chat_model'), $pick('vision', 'vision_model'), $pick('stt', 'stt_model'), $pick('embedding', 'embedding_model'),
                     max(64, min(3072, (int)post('embedding_dims') ?: 512)), $prov, $ttsModel];
            if (post('openai_key') !== '') { $sets .= ', openai_key_enc=?'; $vals[] = enc_secret(post('openai_key')); }
            if ($gk !== '') { $sets .= ', gemini_key_enc=?'; $vals[] = enc_secret($gk); }
            $vals[] = $bid;
            q('UPDATE brokerages SET ' . $sets . ' WHERE id=?', $vals);
            set_flash(t('saved') . $note . ' Press "Check my models" to confirm they work with your key.');
            header('Location: settings.php?tab=ai'); exit;
        }
        if ($a === 'test_openai') {
            $bb = get_brokerage($bid);
            $rep = check_models($bb);
            $lines = [];
            $allOk = true;
            foreach ($rep as $lbl => [$okk, $det]) { $lines[] = ($okk === true ? 'OK ' : ($okk === false ? 'FAIL ' : 'NOTE ')) . $lbl . ': ' . $det; if ($okk === false) $allOk = false; }
            set_flash(implode("\n", $lines), $allOk ? 'ok' : 'err');
            header('Location: settings.php?tab=ai'); exit;
        }
        if ($a === 'channel_save') {
            $id = (int)post('id');
            $channel = in_array(post('channel'), ['whatsapp', 'instagram', 'messenger'], true) ? post('channel') : 'whatsapp';
            $ext = preg_replace('/[^0-9]/', '', post('external_id'));
            if ($ext === '') { set_flash('The ' . ($channel === 'whatsapp' ? 'phone number ID' : 'account ID') . ' must be digits only.', 'err'); header('Location: settings.php?tab=channels'); exit; }
            $dupe = row('SELECT id, brokerage_id FROM channel_accounts WHERE channel=? AND external_id=?', [$channel, $ext]);
            if ($dupe && (int)$dupe['id'] !== $id) { set_flash('That account is already used by another brokerage.', 'err'); header('Location: settings.php?tab=channels'); exit; }
            $tok = post('token'); $sec = post('app_secret'); $mc = post('manychat_key');
            $verify = post('verify_token') ?: bin2hex(random_bytes(12));
            if ($id && val('SELECT 1 FROM channel_accounts WHERE id=? AND brokerage_id=?', [$id, $bid])) {
                q('UPDATE channel_accounts SET label=?, external_id=?, verify_token=?, active=? WHERE id=? AND brokerage_id=?',
                  [mb_substr(post('label'), 0, 100), $ext, $verify, post('active') === '1' ? 1 : 0, $id, $bid]);
                if ($tok !== '') q('UPDATE channel_accounts SET token_enc=? WHERE id=? AND brokerage_id=?', [enc_secret($tok), $id, $bid]);
                if ($sec !== '') q('UPDATE channel_accounts SET app_secret_enc=? WHERE id=? AND brokerage_id=?', [enc_secret($sec), $id, $bid]);
                if ($mc !== '') q('UPDATE channel_accounts SET manychat_key_enc=? WHERE id=? AND brokerage_id=?', [enc_secret($mc), $id, $bid]);
            } else {
                if ($tok === '') { set_flash('An access token is required for a new channel.', 'err'); header('Location: settings.php?tab=channels'); exit; }
                q('INSERT INTO channel_accounts (brokerage_id, channel, label, external_id, token_enc, app_secret_enc, verify_token, manychat_key_enc, active) VALUES (?,?,?,?,?,?,?,?,?)',
                  [$bid, $channel, mb_substr(post('label') ?: ucfirst($channel), 0, 100), $ext, enc_secret($tok),
                   $sec !== '' ? enc_secret($sec) : null, $verify, $mc !== '' ? enc_secret($mc) : null, post('active') === '1' ? 1 : 0]);
            }
            set_flash(t('saved'));
            header('Location: settings.php?tab=channels'); exit;
        }
        if ($a === 'channel_del') {
            q('DELETE FROM channel_accounts WHERE id=? AND brokerage_id=?', [(int)post('id'), $bid]);
            set_flash(t('deleted'));
            header('Location: settings.php?tab=channels'); exit;
        }
        if ($a === 'test_channel') {
            $acc = row('SELECT * FROM channel_accounts WHERE id=? AND brokerage_id=?', [(int)post('id'), $bid]);
            if (!$acc) { set_flash('Channel not found', 'err'); }
            else {
                $tok = account_token($acc);
                $r = $tok ? http_json('GET', graph_url(rawurlencode($acc['external_id'])), ['Authorization: Bearer ' . $tok], null, 25) : ['code' => 0, 'json' => null, 'raw' => 'no token'];
                set_flash($r['code'] === 200 ? 'Token works: ' . ($r['json']['display_phone_number'] ?? $r['json']['name'] ?? $acc['external_id'])
                    : 'Token test failed: HTTP ' . $r['code'] . ' ' . mb_substr((string)($r['json']['error']['message'] ?? $r['raw']), 0, 160), $r['code'] === 200 ? 'ok' : 'err');
            }
            header('Location: settings.php?tab=channels'); exit;
        }
        if ($a === 'token') {
            $tok = bin2hex(random_bytes(24));
            q('UPDATE brokerages SET api_token_hash=? WHERE id=?', [hash('sha256', $tok), $bid]);
            set_flash("New API token (copy it now, it is shown once):\n" . $tok);
            header('Location: settings.php?tab=api'); exit;
        }
        if ($a === 'intake_settings') {
            q('UPDATE brokerages SET intake_auto_contact=? WHERE id=?', [post('intake_auto_contact') === '1' ? 1 : 0, $bid]);
            set_flash(t('saved'));
            header('Location: settings.php?tab=intake'); exit;
        }
        if ($a === 'dispatch') {
            $u = post('dispatch_url');
            if ($u !== '' && !preg_match('#^https://#i', $u)) { set_flash('Dispatch URL must start with https://', 'err'); }
            else { q('UPDATE brokerages SET dispatch_url=? WHERE id=?', [$u ?: null, $bid]); set_flash(t('saved')); }
            header('Location: settings.php?tab=api'); exit;
        }
    } catch (Throwable $e) {
        log_event($bid, 'error', 'settings: ' . $e->getMessage());
        set_flash('Error: ' . $e->getMessage(), 'err');
        header('Location: settings.php?tab=' . urlencode($tab)); exit;
    }
}

$b = get_brokerage($bid);
$accounts = rows('SELECT * FROM channel_accounts WHERE brokerage_id=? ORDER BY channel, id', [$bid]);
$editAcc = (int)get('acc') ? row('SELECT * FROM channel_accounts WHERE id=? AND brokerage_id=?', [(int)get('acc'), $bid]) : null;
$baseDir = preg_replace('#/admin$#', '', dirname((string)$_SERVER['SCRIPT_NAME']));
$hook = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-domain') . $baseDir . '/webhook.php';
$used = (bool)$b['api_token_hash'];
ui_head(t('settings'), ['subtitle' => $b['name'], 'actions' => '<a class="btn btn-ghost" href="diagnostics.php">' . icon('shield', 15) . ' ' . h(t('diagnostics')) . '</a>']);
?>
<div class="tabs">
  <?php foreach (['general' => t('general'), 'persona' => t('persona'), 'channels' => t('channels_tab'), 'ai' => t('ai_tab'), 'intake' => 'Lead intake', 'api' => t('api_tab')] as $k => $lbl): ?>
    <a href="?tab=<?= h($k) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= h($lbl) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'general'): ?>
<form class="card" method="post" style="max-width:760px">
  <div class="card-head"><h2><?= h(t('general')) ?></h2></div>
  <div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="general">
    <div class="form-grid">
      <div class="field"><label>Brokerage name</label><input class="input" name="name" value="<?= h($b['name']) ?>" required></div>
      <div class="field"><label><?= h(t('agent_name')) ?></label><input class="input" name="agent_name" value="<?= h($b['agent_name']) ?>"></div>
      <div class="field"><label>Default language</label><select class="select" name="language_default">
        <option value="ar"<?= sel($b['language_default'], 'ar') ?>>العربية</option><option value="en"<?= sel($b['language_default'], 'en') ?>>English</option></select></div>
      <div class="field"><label><?= h(t('consultant_phone')) ?></label><input class="input" name="consultant_phone" value="<?= h($b['consultant_phone'] ?? '') ?>" placeholder="201001234567"></div>
      <div class="field"><label><?= h(t('handoff_value')) ?></label><input class="input" name="handoff_value_egp" inputmode="numeric" value="<?= h($b['handoff_value_egp']) ?>"></div>
      <div class="field"><label><?= h(t('brand_color')) ?></label><input class="input" type="color" name="brand_color" value="<?= h($b['brand_color']) ?>" style="max-width:90px;padding:3px"></div>
      <div class="field full"><label class="switch"><input type="checkbox" name="active" value="1"<?= checked((bool)$b['active']) ?>><span class="track"></span>Active (the assistant answers incoming messages)</label></div>
    </div>
    <button class="btn btn-primary"><?= h(t('save_changes')) ?></button>
  </div>
</form>

<?php elseif ($tab === 'persona'): ?>
<form class="card" method="post" style="max-width:820px">
  <div class="card-head"><h2><?= h(t('persona')) ?></h2><span class="muted">how the assistant feels to the lead</span></div>
  <div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="persona">
    <div class="form-grid">
      <div class="field"><label><?= h(t('tone')) ?></label><select class="select" name="tone">
        <?php foreach (['warm' => t('tone_warm'), 'professional' => t('tone_professional'), 'concise' => t('tone_concise')] as $k => $lbl): ?>
          <option value="<?= $k ?>"<?= sel($b['tone'], $k) ?>><?= h($lbl) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label><?= h(t('dialect')) ?></label><select class="select" name="dialect">
        <?php foreach (['egyptian' => t('dialect_egyptian'), 'gulf' => t('dialect_gulf'), 'msa' => t('dialect_msa')] as $k => $lbl): ?>
          <option value="<?= $k ?>"<?= sel($b['dialect'], $k) ?>><?= h($lbl) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label><?= h(t('reply_speed')) ?></label><select class="select" name="reply_speed">
        <option value="human"<?= sel($b['reply_speed'], 'human') ?>><?= h(t('speed_human')) ?></option>
        <option value="instant"<?= sel($b['reply_speed'], 'instant') ?>><?= h(t('speed_instant')) ?></option></select></div>
      <div class="field"><label><?= h(t('max_bubbles')) ?></label><input class="input" type="number" min="1" max="5" name="max_bubbles" value="<?= (int)$b['max_bubbles'] ?>"></div>
      <div class="field"><label><?= h(t('emoji_level')) ?></label><select class="select" name="emoji_level">
        <?php foreach ([0 => t('emoji_0'), 1 => t('emoji_1'), 2 => t('emoji_2')] as $k => $lbl): ?>
          <option value="<?= $k ?>"<?= sel((string)$b['emoji_level'], (string)$k) ?>><?= h($lbl) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label><?= h(t('voice_name')) ?></label><select class="select" name="voice_name">
        <?php foreach (['alloy', 'echo', 'fable', 'onyx', 'nova', 'shimmer'] as $v): ?><option value="<?= $v ?>"<?= sel($b['voice_name'], $v) ?>><?= $v ?></option><?php endforeach; ?></select></div>
      <div class="field full"><label class="switch"><input type="checkbox" name="voice_reply" value="1"<?= checked((bool)$b['voice_reply']) ?>><span class="track"></span><?= h(t('voice_reply')) ?></label></div>
      <div class="field full"><label class="switch"><input type="checkbox" name="ack_reaction" value="1"<?= checked((bool)$b['ack_reaction']) ?>><span class="track"></span><?= h(t('ack_reaction')) ?></label>
        <span class="hint">A quick emoji reaction lands before the reply, like a person who saw your message. WhatsApp and Messenger support it; Instagram does not.</span></div>
    </div>
    <fieldset style="margin-top:10px">
      <legend><?= h(t('followups')) ?></legend>
      <div class="field"><label class="switch"><input type="checkbox" name="followup_enabled" value="1"<?= checked((bool)$b['followup_enabled']) ?>><span class="track"></span><?= h(t('followup_enabled')) ?></label></div>
      <div class="form-grid">
        <div class="field"><label><?= h(t('followup_hours')) ?></label><input class="input" name="followup_hours" value="<?= h($b['followup_hours']) ?>" placeholder="20,72">
          <span class="hint">Hours of silence before each follow-up (e.g. 24,72,168 = after 1 day, 3 days, 7 days). Outside the 24h window an approved template is used.</span></div>
        <div class="field"><label><?= h(t('quiet_hours')) ?></label>
          <div class="row" style="gap:6px"><input class="input" type="number" min="0" max="23" name="quiet_from" value="<?= (int)$b['quiet_from'] ?>" style="max-width:80px">
            <span class="muted">→</span><input class="input" type="number" min="0" max="23" name="quiet_to" value="<?= (int)$b['quiet_to'] ?>" style="max-width:80px"></div>
          <span class="hint">No follow-ups are sent inside quiet hours.</span></div>
      </div>
    </fieldset>
    <div class="field"><label><?= h(t('extra_instructions')) ?></label>
      <textarea class="textarea" name="extra_instructions" style="min-height:120px" placeholder="Example: always mention the 5% open-house discount this month. Never discuss competitors."><?= h($b['extra_instructions'] ?? '') ?></textarea>
      <span class="hint">Added to the assistant's brief. It cannot override the price and safety rules.</span></div>
    <button class="btn btn-primary"><?= h(t('save_changes')) ?></button>
  </div>
</form>

<?php elseif ($tab === 'channels'): ?>
<div id="channels" class="stack">
  <div class="card">
    <div class="card-head"><h2><?= h(t('channels_tab')) ?></h2><span class="spacer"></span>
      <span class="muted" style="font-size:12px"><?= h(t('callback_url')) ?>: <span class="code" style="display:inline-block;padding:2px 6px"><?= h($hook) ?></span></span></div>
    <div class="card-body" style="padding:0">
      <?php if (!$accounts): ?><div class="empty" style="padding:30px"><?= empty_state('not_connected', 'add_channel', 'phone') ?></div>
      <?php else: foreach ($accounts as $a): ?>
        <div class="row" style="gap:12px;padding:14px 16px;border-bottom:1px solid var(--border)">
          <span class="kpi-icon" style="color:var(--text)"><?= channel_icon((string)$a['channel'], 18) ?></span>
          <div style="flex:1;min-width:0">
            <b><?= h($a['label'] ?: ucfirst($a['channel'])) ?></b> <?= badge($a['active'] ? t('connected') : 'off', $a['active'] ? 'ok' : 'neutral') ?>
            <div class="muted" style="font-size:12.5px"><?= h($a['channel']) ?> · ID <?= h($a['external_id']) ?> · token <?= h(mask_secret($a['token_enc'])) ?> · app secret <?= h(mask_secret($a['app_secret_enc'])) ?></div>
            <?php if ($a['channel'] === 'whatsapp'): ?><div class="muted" style="font-size:12px">verify token: <span class="mono"><?= h((string)$a['verify_token']) ?></span></div><?php endif; ?>
          </div>
          <a class="btn btn-sm" href="?tab=channels&acc=<?= (int)$a['id'] ?>"><?= h(t('edit')) ?></a>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="test_channel"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <button class="btn btn-sm"><?= h(t('test_connection')) ?></button></form>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="channel_del"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
            <button class="btn btn-sm btn-ghost" data-confirm="<?= h(t('confirm_delete')) ?>"><?= icon('trash', 14) ?></button></form>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </div>

  <form class="card" method="post" style="max-width:820px">
    <div class="card-head"><h2><?= h($editAcc ? t('edit') : t('add_channel')) ?></h2></div>
    <div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="channel_save"><input type="hidden" name="id" value="<?= (int)($editAcc['id'] ?? 0) ?>">
      <div class="form-grid">
        <div class="field"><label>Channel</label><select class="select" name="channel">
          <?php foreach (['whatsapp' => t('channel_whatsapp'), 'instagram' => t('channel_instagram'), 'messenger' => t('channel_messenger')] as $k => $lbl): ?>
            <option value="<?= $k ?>"<?= sel((string)($editAcc['channel'] ?? 'whatsapp'), $k) ?>><?= h($lbl) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Label</label><input class="input" name="label" value="<?= h($editAcc['label'] ?? '') ?>" placeholder="Main number"></div>
        <div class="field"><label>Phone number ID / account ID</label><input class="input" name="external_id" value="<?= h($editAcc['external_id'] ?? '') ?>" placeholder="1098...">
          <span class="hint">WhatsApp: Meta › WhatsApp › API setup. Instagram/Messenger: the IG user id or Page id.</span></div>
        <div class="field"><label><?= h(t('token')) ?></label><input class="input" type="password" name="token" autocomplete="off" placeholder="<?= $editAcc ? h(t('leave_blank')) : 'EAAG...' ?>"></div>
        <div class="field"><label><?= h(t('app_secret')) ?></label><input class="input" type="password" name="app_secret" autocomplete="off" placeholder="<?= $editAcc ? h(t('leave_blank')) : 'App settings › Basic' ?>">
          <span class="hint">Checks the webhook signature. Without it the webhook refuses every call.</span></div>
        <div class="field"><label><?= h(t('verify_token')) ?></label><input class="input" name="verify_token" value="<?= h($editAcc['verify_token'] ?? '') ?>" placeholder="auto-generated if empty"></div>
        <div class="field"><label>ManyChat API key <span class="hint"><?= h(t('optional')) ?></span></label><input class="input" type="password" name="manychat_key" autocomplete="off" placeholder="<?= h(t('leave_blank')) ?>">
          <span class="hint">Only if Instagram/Messenger go through ManyChat instead of the Meta API.</span></div>
        <div class="field"><label class="switch" style="margin-top:26px"><input type="checkbox" name="active" value="1"<?= checked((bool)($editAcc['active'] ?? 1)) ?>><span class="track"></span>Active</label></div>
      </div>
      <button class="btn btn-primary"><?= h(t('save_changes')) ?></button>
      <?php if ($editAcc): ?><a class="btn btn-ghost" href="?tab=channels"><?= h(t('cancel')) ?></a><?php endif; ?>
      <p class="hint muted" style="margin-top:12px"><?= h(t('secrets_note')) ?></p>
    </div>
  </form>
</div>

<?php elseif ($tab === 'ai'): ?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 340px">
  <form class="card" method="post">
    <div class="card-head"><h2><?= h(t('ai_tab')) ?></h2></div>
    <div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="ai">
      <div class="field"><label><?= h(t('openai_key')) ?></label><input class="input" type="password" name="openai_key" autocomplete="off" placeholder="<?= h(mask_secret($b['openai_key_enc'] ?? null)) ?>">
        <span class="hint">Used for replies, embeddings, voice transcription, image reading and voice replies. <?= h(t('leave_blank')) ?></span></div>
      <?php
      $sel = function (string $kind, string $field, string $label, string $hint = '') use ($b) {
          $curId = model_for($b, $kind); $known = false;
          echo '<div class="field"><label>' . h($label) . '</label><select class="select" name="' . h($field) . '">';
          foreach (model_catalog()[$kind] as $m) {
              if ($m['id'] === $curId) $known = true;
              $txt = $m['label'] . ($m['retire'] ? ' - retires ' . $m['retire'] : '') . ($m['note'] && !$m['retire'] ? ' - ' . $m['note'] : '');
              echo '<option value="' . h($m['id']) . '"' . sel($curId, $m['id']) . '>' . h($txt) . '</option>';
          }
          if (!$known) echo '<option value="' . h($curId) . '" selected>' . h($curId) . ' (custom)</option>';
          echo '</select><input class="input" name="' . h($field) . '_custom" placeholder="or type another model ID" style="margin-top:6px">';
          if ($hint) echo '<span class="hint">' . h($hint) . '</span>';
          echo '</div>';
      };
      $warn = model_warnings($b);
      if ($warn): ?>
        <div class="warn" style="margin-bottom:12px;padding:10px 12px;border-radius:10px;background:#fef3c7;color:#78350f;font-size:13px">
          <?php foreach ($warn as $w): ?><div><b><?= h($w['label']) ?></b> uses <code><?= h($w['model']) ?></code>, which OpenAI retires on <?= h($w['date']) ?> (<?= $w['expired'] ? 'already past' : (int)$w['days'] . ' days left' ?>). Pick a newer model below.</div><?php endforeach; ?>
        </div>
      <?php endif; ?>
      <div class="form-grid">
        <?php $sel('chat', 'chat_model', t('chat_model'), 'Writes the replies. Try the same 10 chats on two models in AI control > Test chat.');
              $sel('vision', 'vision_model', 'Image reading', 'Describes photos and floor plans the lead sends.');
              $sel('stt', 'stt_model', 'Voice notes in', 'Turns the lead\'s voice notes into text.'); ?>
        <div class="field"><label>Voice replies</label><select class="select" name="tts_choice">
          <?php $curT = tts_provider($b) . '|' . ($b['tts_model'] ?: (tts_provider($b) === 'off' ? 'off' : model_for($b, 'tts'))); $hasG = (bool)gemini_key($b);
          foreach (model_catalog()['tts'] as $m): $v = $m['provider'] . '|' . $m['id']; $dis = $m['provider'] === 'gemini' && !$hasG; ?>
            <option value="<?= h($v) ?>"<?= sel($curT, $v) ?><?= $dis ? ' disabled' : '' ?>><?= h($m['label'] . ($m['retire'] ? ' - retires ' . $m['retire'] : '') . ($dis ? ' (add a Gemini key first)' : '')) ?></option>
          <?php endforeach; ?></select>
          <span class="hint">OpenAI ends its simple voice API on 2027-01-06. If voice fails, replies go out as text, nothing breaks.</span></div>
        <div class="field"><label>Gemini API key (optional, for voice replies)</label><input class="input" type="password" name="gemini_key" autocomplete="off" placeholder="<?= h(mask_secret($b['gemini_key_enc'] ?? null)) ?>">
          <span class="hint">Stays disabled until saved. Needs ffmpeg on the server to make WhatsApp voice notes. <?= h(t('leave_blank')) ?></span></div>
        <?php $sel('embedding', 'embedding_model', t('embedding_model'), 'Used for knowledge search.'); ?>
        <div class="field"><label>Embedding dimensions</label><input class="input" name="embedding_dims" inputmode="numeric" value="<?= (int)$b['embedding_dims'] ?>">
          <span class="hint">Changing the embedding model or this number needs "Reindex everything" in Knowledge.</span></div>
      </div>
      <p class="muted" style="font-size:12px">Model names and prices were researched on 2026-12-01 and are marked "recheck". The app cannot know a model exists until you press Check my models.</p>
      <button class="btn btn-primary"><?= h(t('save_changes')) ?></button>
    </div>
  </form>
  <div class="card">
    <div class="card-head"><h2>Check my models</h2></div>
    <div class="card-body stack">
      <p class="muted" style="font-size:13px">Sends one tiny request per model with the saved key and tells you which ones work.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="test_openai">
        <button class="btn btn-block"><?= icon('zap', 15) ?> Check my models</button></form>
      <div class="kv" style="font-size:12.5px"><dt>Key</dt><dd><?= h(mask_secret($b['openai_key_enc'] ?? null)) ?></dd>
        <dt>Model</dt><dd><?= h(model_for($b, 'chat')) ?></dd><dt>Embeddings</dt><dd><?= h(model_for($b, 'embedding')) ?> · <?= (int)$b['embedding_dims'] ?>d</dd></div>
    </div>
  </div>
</div>

<?php elseif ($tab === 'intake'): ?>
<?php
$hasWa = (bool)row("SELECT id FROM channel_accounts WHERE brokerage_id=? AND channel='whatsapp' AND active=1", [$bid]);
$hasTpl = (bool)row("SELECT id FROM templates WHERE brokerage_id=? AND channel='whatsapp' AND status='approved' AND use_for IN ('reopen','any')", [$bid]);
$intakeUrl = preg_replace('#/webhook\.php$#', '/api/index.php?r=intake', $hook);
?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 380px">
  <form class="card" method="post">
    <div class="card-head"><h2>Instant first contact</h2></div>
    <div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="intake_settings">
      <p class="muted" style="margin-top:0">When a new lead arrives from a form, Meta lead ad, Google Sheet or your CRM, the assistant can send the approved WhatsApp template within seconds. It only does this when <b>all</b> of these are true: this switch is on, the lead came with a <code>consent_source</code>, WhatsApp is connected, an approved template exists (use: "reopen" or "any"), and it is not quiet hours. Otherwise the lead is only saved. When the lead replies, the assistant answers from your live catalog.</p>
      <label class="switch"><input type="checkbox" name="intake_auto_contact" value="1"<?= checked((bool)$b['intake_auto_contact']) ?>><span class="track"></span>Send the first-contact template to new intake leads automatically</label>
      <ul style="font-size:13px;margin:12px 0">
        <li><?= $hasWa ? '✓' : '✗' ?> WhatsApp connected</li>
        <li><?= $hasTpl ? '✓' : '✗' ?> Approved template for first contact (Templates page)</li>
        <li><?= (bool)$b['api_token_hash'] ? '✓' : '✗' ?> API token created (API tab)</li>
      </ul>
      <button class="btn btn-primary"><?= h(t('save_changes')) ?></button>
    </div>
  </form>
  <div class="card">
    <div class="card-head"><h2>Send leads in</h2></div>
    <div class="card-body stack" style="font-size:13px">
      <div><b>Webhook (forms, Meta lead ads via Make or n8n, your CRM)</b>
        <pre style="white-space:pre-wrap;font-size:11.5px;direction:ltr;text-align:left">POST <?= h($intakeUrl) ?>
Authorization: Bearer YOUR_API_TOKEN
{"phone":"2010...","name":"...","project":"...","message":"...","campaign":"...","source":"meta-ad","consent_source":"Meta lead form 2026-12"}</pre></div>
      <div><b>Google Sheets</b>: paste <code>GOOGLE_SHEETS_INTAKE.gs</code> from the app folder into Extensions > Apps Script, set the URL and token, add an "on change" trigger. Each new row becomes a lead.</div>
      <div><b>CSV</b>: <a href="lead_import.php">Leads > Import CSV</a>. Imported leads are saved only. Nobody is messaged.</div>
      <div class="muted">No consent_source means the lead is saved but never contacted first.</div>
    </div>
  </div>
</div>

<?php else: ?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 340px">
  <div class="card">
    <div class="card-head"><h2><?= h(t('api_tab')) ?></h2></div>
    <div class="card-body stack">
      <div>
        <h3 style="margin-bottom:6px">Token</h3>
        <p class="muted" style="font-size:13px"><?= $used ? 'A token exists. Generating a new one replaces it immediately.' : 'No token yet.' ?></p>
        <form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="action" value="token">
          <button class="btn btn-primary"><?= icon('refresh', 15) ?> <?= h(t('generate_token')) ?></button></form>
      </div>
      <div>
        <h3 style="margin-bottom:6px">Endpoints</h3>
        <div class="code">POST <?= h($baseDir) ?>/api/index.php?r=lead
Authorization: Bearer TOKEN
{"phone":"201001234567","name":"Ahmed","consent_source":"web form","lead_updates":{"budget_max":6000000,"areas":"New Cairo"}}</div>
        <p class="hint muted" style="margin-top:8px">Routes: ping, lead, handoff, handback, message, inbox_message, chats_mode, kb_search, inventory, cron.</p>
      </div>
      <div>
        <h3 style="margin-bottom:6px">n8n dispatch (optional)</h3>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="dispatch">
          <div class="field"><label>Dispatch URL</label><input class="input" name="dispatch_url" value="<?= h($b['dispatch_url'] ?? '') ?>" placeholder="https://n8n.example.com/webhook/ask-dispatch">
            <span class="hint">If set, human replies and templates are handed to n8n instead of going straight to Meta. Leave empty to send directly.</span></div>
          <button class="btn"><?= h(t('save')) ?></button></form>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= h(t('templates')) ?></h2></div>
    <div class="card-body">
      <p class="muted" style="font-size:13px">Templates are what reopen a WhatsApp chat after 24 hours. Manage them on the templates page.</p>
      <a class="btn btn-block" href="templates.php"><?= icon('template', 15) ?> <?= h(t('templates')) ?></a>
      <hr style="border:0;border-top:1px solid var(--border);margin:14px 0">
      <h3 style="margin-bottom:8px"><?= h(t('danger_zone')) ?></h3>
      <p class="muted" style="font-size:12.5px">Deleting a brokerage removes its leads, chats, catalog and documents. There is no undo.</p>
    </div>
  </div>
</div>
<?php endif; ?>
<?php ui_foot(['csrf' => csrf()]); ?>
