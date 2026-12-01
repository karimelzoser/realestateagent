<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();

$me = admin_user();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');
    if ($action === 'select') {
        $id = (int)post('bid');
        $allowed = array_map(fn($b) => (int)$b['id'], brokerages_for_admin());
        if (in_array($id, $allowed, true)) $_SESSION['bid'] = $id;
        header('Location: ' . (post('next') ?: 'index.php')); exit;
    }
    if ($action === 'create' && $me['role'] === 'owner') {
        $name = post('name');
        if (mb_strlen($name) >= 2) {
            q('INSERT INTO brokerages (name, agent_name, language_default) VALUES (?,?,?)', [mb_substr($name, 0, 190), post('agent_name') ?: 'Salma', ui_lang()]);
            $bid = (int)db()->lastInsertId();
            ensure_stages($bid);
            $_SESSION['bid'] = $bid;
            set_flash(t('saved'));
            header('Location: settings.php'); exit;
        }
        set_flash('Brokerage name is required', 'err');
    }
    header('Location: index.php'); exit;
}

$b = cur_brokerage();
ui_head(t('dashboard'), ['subtitle' => $b ? $b['name'] : '']);

if (!$b) {
    echo '<div class="card"><div class="card-body">' . empty_state('empty', 'select_brokerage_first', 'building');
    if ($me['role'] === 'owner') {
        echo '<form method="post" class="row" style="justify-content:center;gap:8px;margin-top:8px">' . csrf_field()
           . '<input type="hidden" name="action" value="create"><input class="input" name="name" placeholder="Brokerage name" style="max-width:260px" required>'
           . '<input class="input" name="agent_name" placeholder="Assistant name" style="max-width:180px" value="Salma">'
           . '<button class="btn btn-primary">' . h(t('create')) . '</button></form>';
    }
    echo '</div></div>';
    ui_foot(['csrf' => csrf()]); exit;
}

$bid = (int)$b['id'];
$s = dashboard_stats($bid);
$vol = volume_series($bid, 14);
$mix = channel_mix($bid);
$att = needs_attention($bid, 6);
$acts = activities_for($bid, null, 8);
$views = upcoming_viewings($bid, 4);
$board = stage_board($bid);
$top = top_projects($bid, 4);
$channelsOn = rows('SELECT channel, COUNT(*) c FROM channel_accounts WHERE brokerage_id=? AND active=1 GROUP BY channel', [$bid]);
$setup = [
    'channels' => (bool)$channelsOn,
    'ai' => (bool)brokerage_openai_key($b),
    'inventory' => (int)val('SELECT COUNT(*) FROM units WHERE brokerage_id=?', [$bid], 0) > 0,
    'kb' => (int)val('SELECT COUNT(*) FROM kb_docs WHERE brokerage_id=?', [$bid], 0) > 0,
];
$setupLeft = count(array_filter($setup, fn($v) => !$v));

$maxV = 1;
foreach ($vol as $d) $maxV = max($maxV, $d['in'] + $d['out']);
$mixTotal = array_sum($mix) ?: 1;
$mixColors = ['whatsapp' => '#25d366', 'instagram' => '#d6249f', 'messenger' => '#0084ff'];
$median = $s['median_reply_sec'] === null ? '—' : ($s['median_reply_sec'] < 90 ? round($s['median_reply_sec']) . 's' : round($s['median_reply_sec'] / 60) . 'm');
?>

<div data-live>
<?php if ($setupLeft > 0): ?>
<div class="card" style="margin-bottom:16px;border-color:color-mix(in srgb, var(--warn) 30%, var(--border))">
  <div class="card-body row wrap" style="gap:14px">
    <span class="kpi-icon" style="background:var(--warn-bg);color:var(--warn)"><?= icon('zap', 16) ?></span>
    <div style="flex:1;min-width:200px"><b>Finish setup (<?= $setupLeft ?> left)</b>
      <p class="muted" style="font-size:12.5px">The assistant answers once channels, the OpenAI key, inventory and documents are in place.</p></div>
    <div class="row wrap" style="gap:6px">
      <a class="btn btn-sm <?= $setup['channels'] ? 'btn-ghost' : 'btn-primary' ?>" href="settings.php#channels"><?= $setup['channels'] ? '✓ ' : '' ?><?= h(t('channels_tab')) ?></a>
      <a class="btn btn-sm <?= $setup['ai'] ? 'btn-ghost' : 'btn-primary' ?>" href="settings.php#ai"><?= $setup['ai'] ? '✓ ' : '' ?>OpenAI</a>
      <a class="btn btn-sm <?= $setup['inventory'] ? 'btn-ghost' : 'btn-primary' ?>" href="import.php"><?= $setup['inventory'] ? '✓ ' : '' ?><?= h(t('import_csv')) ?></a>
      <a class="btn btn-sm <?= $setup['kb'] ? 'btn-ghost' : 'btn-primary' ?>" href="kb.php"><?= $setup['kb'] ? '✓ ' : '' ?><?= h(t('knowledge')) ?></a>
    </div>
  </div>
</div>
<?php endif; ?>

<?php $tOver = tasks_overdue_count($bid, agent_scope_id()); ?>
<?php if ($tOver): ?><div class="card" style="margin-bottom:12px"><div class="card-body" style="font-size:14px"><a href="tasks.php"><b style="color:#b91c1c"><?= (int)$tOver ?> overdue task<?= $tOver > 1 ? 's' : '' ?></b></a></div></div><?php endif; ?>
<?php $sp = speed_stats($bid, 7); ?>
<div class="card" style="margin-bottom:16px"><div class="card-body" style="display:flex;gap:18px;flex-wrap:wrap;align-items:center">
  <div><div class="muted" style="font-size:12px">First reply within 60 seconds (7 days)</div>
    <div style="font-size:28px;font-weight:700"><?= $sp['within60_pct'] === null ? '-' : (int)$sp['within60_pct'] . '%' ?></div></div>
  <div style="font-size:13px"><?= $sp['median'] === null ? 'No tracked leads yet.' : 'Median <b>' . (int)$sp['median'] . ' s</b> · slowest 10%: <b>' . (int)$sp['p90'] . ' s</b> · ' . (int)$sp['answered'] . ' answered of ' . (int)$sp['tracked'] . ' new leads' ?>
    <?= $sp['unanswered_over_60s'] ? ' · <b style="color:#b45309">' . (int)$sp['unanswered_over_60s'] . ' still waiting over 60 s</b>' : '' ?>
    <div class="muted" style="font-size:12px">Counts leads who wrote in, and intake leads contacted automatically. Held-for-approval replies and imported lists are not counted as fast.</div></div>
</div></div>

<div class="grid grid-4" style="margin-bottom:16px">
  <?= kpi(t('kpi_open_chats'), (string)$s['open_chats'], $s['unread'] . ' ' . t('filter_unread'), 'inbox', '') ?>
  <?= kpi(t('kpi_new_leads_today'), (string)$s['new_leads_today'], $s['ai_today'] . ' ' . t('kpi_ai_replies'), 'users') ?>
  <?= kpi(t('kpi_handoffs'), (string)$s['handoffs'], t('kpi_viewings') . ': ' . $s['viewings'], 'flag', $s['handoffs'] > 0 ? 'alert' : '') ?>
  <?= kpi(t('pipeline_value'), money_egp($s['pipeline_value']) . ' EGP', $s['won'] . ' ' . t('won'), 'pipeline') ?>
</div>

<div class="grid" style="grid-template-columns:minmax(0,1.6fr) minmax(0,1fr);margin-bottom:16px">
  <div class="card">
    <div class="card-head"><h2><?= h(t('volume')) ?></h2><span class="muted"><?= h(t('kpi_response')) ?>: <?= h($median) ?></span>
      <span class="spacer"></span><span class="pill"><?= icon('activity', 12) ?> <?= (int)$s['inbound_week'] ?> <?= h(t('inbound_week')) ?></span></div>
    <div class="card-body">
      <div class="bars">
        <?php foreach ($vol as $day => $d): $hIn = (int)round(($d['in'] / $maxV) * 120); $hOut = (int)round(($d['out'] / $maxV) * 120); ?>
          <div class="b" title="<?= h($day) ?>: <?= (int)$d['in'] ?> in / <?= (int)$d['out'] ?> out">
            <i class="in" style="height:<?= max(2, $hIn) ?>px"></i><i style="height:<?= max(2, $hOut) ?>px"></i>
            <span><?= h(date('j', strtotime($day))) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="row muted" style="gap:16px;margin-top:6px;font-size:12px">
        <span class="row" style="gap:6px"><i style="width:10px;height:10px;border-radius:3px;background:color-mix(in srgb,var(--brand) 35%,transparent);display:inline-block"></i> in</span>
        <span class="row" style="gap:6px"><i style="width:10px;height:10px;border-radius:3px;background:var(--brand);display:inline-block"></i> out</span>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= h(t('channels')) ?></h2></div>
    <div class="card-body">
      <?php
      $segments = []; $off = 0; $r = 52; $c = 2 * M_PI * $r;
      foreach ($mix as $ch => $n) { if ($n <= 0) continue; $len = ($n / $mixTotal) * $c; $segments[] = ['ch' => $ch, 'len' => $len, 'off' => $off, 'n' => $n]; $off += $len; }
      ?>
      <div class="donut">
        <svg width="130" height="130" viewBox="0 0 130 130" role="img" aria-label="channel mix">
          <circle cx="65" cy="65" r="<?= $r ?>" fill="none" stroke="var(--surface-3)" stroke-width="16"/>
          <?php foreach ($segments as $sg): ?>
            <circle cx="65" cy="65" r="<?= $r ?>" fill="none" stroke="<?= h($mixColors[$sg['ch']] ?? '#94a3b8') ?>" stroke-width="16"
              stroke-dasharray="<?= round($sg['len'], 2) ?> <?= round($c, 2) ?>" stroke-dashoffset="<?= round(-$sg['off'], 2) ?>"
              transform="rotate(-90 65 65)" stroke-linecap="butt"/>
          <?php endforeach; ?>
          <text x="65" y="62" text-anchor="middle" font-size="18" font-weight="700" fill="var(--text)"><?= (int)$mixTotal ?></text>
          <text x="65" y="78" text-anchor="middle" font-size="9" fill="var(--muted)">chats</text>
        </svg>
        <div class="legend" style="flex:1">
          <?php foreach (['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'messenger' => 'Messenger'] as $ch => $lbl): ?>
            <div class="k"><?= channel_icon($ch, 14) ?><span><?= h($lbl) ?></span><span class="v"><?= (int)$mix[$ch] ?></span></div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="grid" style="grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);margin-bottom:16px">
  <div class="card">
    <div class="card-head"><h2><?= h(t('needs_attention')) ?></h2><span class="spacer"></span>
      <a class="btn btn-sm btn-ghost" href="inbox.php?filter=human"><?= h(t('inbox')) ?> →</a></div>
    <div class="card-body" style="padding:0">
      <?php if (!$att): ?><div class="empty" style="padding:26px"><p class="muted"><?= h(t('no_activity')) ?></p></div>
      <?php else: foreach ($att as $a): ?>
        <a class="conv" style="border-radius:0" href="inbox.php?conv=<?= (int)$a['id'] ?>">
          <?= avatar((string)($a['lead_name'] ?: $a['phone']), (string)$a['phone'], 34) ?>
          <div class="conv-main">
            <div class="conv-top"><span class="conv-name"><?= h($a['lead_name'] ?: '+' . $a['phone']) ?></span>
              <span class="conv-time"><?= h(ago($a['last_inbound_at'])) ?></span></div>
            <div class="conv-snippet"><?= channel_icon((string)$a['channel'], 12) ?>
              <?= h($a['mode'] === 'human' ? ($a['handoff_reason'] ?: t('filter_human')) : t('unanswered')) ?>
              <?php if ((int)$a['mins'] > 0): ?><span class="badge badge-warn"><?= (int)$a['mins'] ?>m</span><?php endif; ?></div>
          </div>
        </a>
      <?php endforeach; endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h2><?= h(t('by_stage')) ?></h2><span class="spacer"></span><a class="btn btn-sm btn-ghost" href="pipeline.php"><?= h(t('pipeline')) ?> →</a></div>
    <div class="card-body stack" style="gap:8px">
      <?php foreach ($board as $st): ?>
        <div class="row" style="gap:10px;font-size:13px">
          <span style="width:9px;height:9px;border-radius:3px;background:<?= h($st['color']) ?>"></span>
          <span style="flex:1"><?= h(pick($st, 'name_en', 'name_ar')) ?></span>
          <span class="muted"><?= (int)$st['count'] ?></span>
          <span style="width:74px;text-align:end;font-variant-numeric:tabular-nums"><?= h(money_egp($st['value'])) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="grid" style="grid-template-columns:minmax(0,1fr) minmax(0,1fr)">
  <div class="card">
    <div class="card-head"><h2><?= h(t('recent_activity')) ?></h2></div>
    <div class="card-body">
      <?php if (!$acts): ?><p class="muted" style="font-size:13px"><?= h(t('no_activity')) ?></p>
      <?php else: ?>
        <div class="timeline">
          <?php foreach ($acts as $a): ?>
            <div class="item">
              <span class="when"><?= h(ago($a['created_at'])) ?></span>
              <span class="what"><b><?= h($a['lead_name'] ?: '—') ?></b> · <?= h($a['body']) ?><?= $a['who'] ? ' <span class="muted">(' . h($a['who']) . ')</span>' : '' ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= h(t('viewings')) ?></h2><span class="spacer"></span><a class="btn btn-sm btn-ghost" href="pipeline.php"><?= h(t('pipeline')) ?> →</a></div>
    <div class="card-body">
      <?php if (!$views): ?><p class="muted" style="font-size:13px"><?= h(t('empty')) ?></p>
      <?php else: foreach ($views as $v): ?>
        <div class="row" style="gap:10px;padding:6px 0;border-bottom:1px solid var(--border)">
          <?= icon('calendar', 15) ?>
          <div style="flex:1;min-width:0"><b style="font-size:13px"><?= h($v['lead_name'] ?: '+' . $v['phone']) ?></b>
            <div class="muted" style="font-size:12px"><?= h(date('D j M H:i', strtotime((string)$v['scheduled_at']))) ?><?= $v['project'] ? ' · ' . h($v['project']) : '' ?></div></div>
          <?= badge($v['status'], $v['status'] === 'confirmed' ? 'ok' : 'neutral') ?>
        </div>
      <?php endforeach; endif; ?>
      <?php if ($top): ?>
        <h3 style="margin:14px 0 8px;font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted)"><?= h(t('top_projects')) ?></h3>
        <?php foreach ($top as $tp): ?>
          <div class="row" style="gap:8px;font-size:13px;padding:3px 0"><span style="flex:1"><?= h($tp['name']) ?></span><span class="muted"><?= (int)$tp['hits'] ?></span></div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php if ($me['role'] === 'owner'): ?>
<details class="card" style="margin-top:14px">
  <summary style="cursor:pointer;padding:12px 16px;font-weight:600;font-size:13.5px"><?= icon('building', 15) ?> <?= h(t('add_brokerage')) ?></summary>
  <form method="post" class="row" style="gap:8px;flex-wrap:wrap;padding:0 16px 16px">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <input class="input" name="name" placeholder="<?= h(t('brokerage_name')) ?>" style="flex:1;min-width:200px" required>
    <input class="input" name="agent_name" placeholder="<?= h(t('assistant_name')) ?>" style="max-width:180px" value="<?= h($b['agent_name'] ?? 'Salma') ?>">
    <button class="btn btn-primary"><?= h(t('create')) ?></button>
  </form>
</details>
<?php endif; ?>
<?php ui_foot(['csrf' => csrf()]); ?>
