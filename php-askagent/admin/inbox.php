<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];

$filter = get('filter');
$q = get('q');
$convId = (int)get('conv');
$f = [];
if ($filter === 'human') $f['mode'] = 'human';
elseif ($filter === 'ai') $f['mode'] = 'ai';
elseif ($filter === 'unread') $f['unread'] = 1;
elseif ($filter === 'mine') $f['assigned'] = (int)$me['id'];
if ($q !== '') $f['q'] = $q;
$convs = conv_list($bid, $f, 80);

$conv = $convId ? conv_get($bid, $convId) : null;
$msgs = [];
if ($conv) {
    conv_mark_read($bid, $convId);
    $msgs = msg_list($bid, $convId, 0, 60);
}
$admins = rows('SELECT id, username, display_name FROM admins ORDER BY username');
$tpls = rows('SELECT id, name, body, language FROM templates WHERE brokerage_id=? AND status="approved" ORDER BY name', [$bid]);
$facts = $conv ? facts_get($bid, (int)$conv['lead_id']) : [];
$mem = $conv ? memory_get($bid, (int)$conv['lead_id']) : null;
$acts = $conv ? activities_for($bid, (int)$conv['lead_id'], 12) : [];
$lastId = $msgs ? (int)end($msgs)['id'] : 0;
$wOpen = $conv ? window_open($conv) : true;

ui_head(t('inbox'), ['body_class' => 'inbox-page']);
?>
<div class="inbox<?= $conv ? ' view-thread' : '' ?>" id="inbox" data-conv="<?= (int)($conv['id'] ?? 0) ?>">
  <section class="conv-pane">
    <div class="conv-tools">
      <form class="search-wrap" method="get">
        <?= icon('search', 15) ?>
        <input class="input" id="list-filter" name="q" value="<?= h($q) ?>" placeholder="<?= h(t('search_chats')) ?>" autocomplete="off">
        <?php if ($filter !== '') : ?><input type="hidden" name="filter" value="<?= h($filter) ?>"><?php endif; ?>
      </form>
      <div class="segmented" role="tablist">
        <?php foreach (['' => t('filter_all'), 'unread' => t('filter_unread'), 'human' => t('filter_human'), 'ai' => t('filter_ai'), 'mine' => t('filter_mine')] as $k => $lbl): ?>
          <a href="?<?= $k !== '' ? 'filter=' . $k : '' ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>" class="<?= $filter === $k ? 'on' : '' ?>"><?= h($lbl) ?></a>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="conv-list" id="conv-list">
      <?php if (!$convs): ?>
        <div class="empty" style="padding:34px 18px"><?= empty_state('no_chats', 'no_chats_hint', 'inbox', '<a class="btn btn-sm" href="settings.php#channels">' . h(t('add_channel')) . '</a>') ?></div>
      <?php else: foreach ($convs as $c):
        $nm = $c['lead_name'] ?: '+' . $c['phone'];
        $snippet = (string)($c['last_body'] ?? '');
        if ($c['last_kind'] === 'voice') $snippet = t('voice_note');
        if ($c['last_kind'] === 'image') $snippet = t('image');
        if ($c['last_kind'] === 'document') $snippet = t('document');
      ?>
        <a class="conv<?= (int)$c['id'] === (int)($conv['id'] ?? 0) ? ' active' : '' ?><?= (int)$c['unread_count'] > 0 ? ' unread' : '' ?>"
           href="?conv=<?= (int)$c['id'] ?><?= $filter !== '' ? '&filter=' . h($filter) : '' ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>"
           data-href="?conv=<?= (int)$c['id'] ?><?= $filter !== '' ? '&filter=' . h($filter) : '' ?>"
           data-search="<?= h($nm . ' ' . $c['phone']) ?>">
          <?= avatar($nm, (string)$c['phone'], 38) ?>
          <div class="conv-main">
            <div class="conv-top">
              <span class="conv-name"><?= h($nm) ?></span>
              <span class="conv-time"><?= h(ago($c['last_message_at'])) ?></span>
            </div>
            <div class="conv-snippet">
              <?= channel_icon((string)$c['channel'], 12) ?>
              <?php if ($c['last_dir'] === 'out'): ?><span class="muted"><?= icon('check-double', 12) ?></span><?php endif; ?>
              <span class="truncate" style="flex:1"><?= h(mb_substr($snippet, 0, 80)) ?></span>
              <?php if ((int)$c['unread_count'] > 0): ?><span class="unread-dot"><?= (int)$c['unread_count'] ?></span><?php endif; ?>
            </div>
            <div class="row" style="gap:5px;margin-top:5px">
              <?= mode_badge((string)$c['mode']) ?>
              <?php if (!empty($c['budget_max'])): ?><span class="pill"><?= h(money_egp($c['budget_max'])) ?></span><?php endif; ?>
              <?php if ($c['stage_key'] !== 'new'): ?><span class="pill"><?= h($c['stage_key']) ?></span><?php endif; ?>
            </div>
          </div>
        </a>
      <?php endforeach; endif; ?>
    </div>
  </section>

  <section class="thread-pane">
    <?php if (!$conv): ?>
      <div class="empty" style="margin:auto"><?= empty_state('pick_chat', 'pick_chat_hint', 'inbox') ?></div>
    <?php else:
      $nm = $conv['lead_name'] ?: '+' . $conv['phone'];
    ?>
      <div class="thread-head">
        <button class="icon-btn mobile-back" data-mobile-back aria-label="<?= h(t('back')) ?>"><?= icon(is_rtl() ? 'chevron-right' : 'chevron-left', 18) ?></button>
        <?= avatar($nm, (string)$conv['phone'], 36) ?>
        <div class="who">
          <b><?= h($nm) ?></b>
          <span><?= channel_icon((string)$conv['channel'], 12) ?> <?= h($conv['channel'] === 'whatsapp' ? '+' . $conv['phone'] : $conv['channel']) ?>
            · <?= h($conv['channel'] === 'whatsapp' ? t('ai_on') : '') ?></span>
        </div>
        <div class="actions">
          <span id="typing" class="hidden typing-indicator"><i></i><i></i><i></i></span>
          <?= mode_badge((string)$conv['mode']) ?>
          <button class="btn btn-sm" data-mode="ai" title="<?= h(t('give_to_ai')) ?>"><?= icon('sparkles', 14) ?> <?= h(t('filter_ai')) ?></button>
          <button class="btn btn-sm" data-mode="human" title="<?= h(t('take_over')) ?>"><?= icon('user', 14) ?> <?= h(t('take_over')) ?></button>
          <button class="btn btn-sm btn-ghost" data-mode="paused" title="<?= h(t('pause_ai')) ?>"><?= icon('clock', 14) ?></button>
          <a class="icon-btn hide-sm" href="lead.php?id=<?= (int)$conv['lead_id'] ?>" title="<?= h(t('lead_details')) ?>"><?= icon('external', 16) ?></a>
        </div>
      </div>

      <div class="thread" id="thread" data-last="<?= $lastId ?>">
        <?php $lastDay = '';
        foreach ($msgs as $m):
          $day = date('Y-m-d', strtotime((string)$m['created_at']));
          if ($day !== $lastDay) {
            $lastDay = $day;
            echo '<div class="day">' . h($day === date('Y-m-d') ? t('today') : date('D j M', strtotime($day))) . '</div>';
          }
          echo msg_bubble_html($m, $conv, $me);
        endforeach; ?>
      </div>

      <div class="composer">
        <div id="window-note" class="window-note<?= $wOpen ? ' hidden' : '' ?>"><?= icon('alert', 15) ?><div><?= h(t('window_closed')) ?></div></div>
        <form id="composer-form">
          <div class="tools">
            <?php foreach ([['تمام، ثانية واحدة 🙏', t('quick_replies')]] as $qr): ?>
              <button type="button" class="btn btn-sm btn-ghost" data-quick="<?= h($qr[0]) ?>"><?= h($qr[1]) ?></button>
            <?php endforeach; ?>
            <button type="button" class="btn btn-sm btn-ghost" data-quick="أهلاً بيك 👋 تحب أساعدك في إيه بالظبط؟">👋 Greeting</button>
            <button type="button" class="btn btn-sm btn-ghost" data-quick="أقدر أعملك معاينة الأسبوع ده، تحب يوم إيه؟"><?= icon('calendar', 13) ?> <?= h(t('book_viewing')) ?></button>
            <span class="spacer"></span>
            <?php if ($tpls): ?>
              <select class="select btn-sm" id="tpl-pick" style="max-width:220px;min-height:30px;padding:3px 8px;font-size:12.5px">
                <option value=""><?= h(t('use_template')) ?>…</option>
                <?php foreach ($tpls as $tp): ?>
                  <option value="<?= (int)$tp['id'] ?>" data-body="<?= h($tp['body']) ?>"><?= h($tp['name']) ?> · <?= h($tp['language']) ?></option>
                <?php endforeach; ?>
              </select>
            <?php endif; ?>
          </div>
          <textarea id="composer-text" placeholder="<?= h(t('write_message')) ?>" rows="1"></textarea>
          <div class="send-row">
            <span class="hint"><?= $wOpen ? h(t('window_open')) : h(t('window_closed')) ?></span>
            <span class="spacer"></span>
            <span class="hint hide-sm">Enter ↵</span>
            <button class="btn btn-primary" type="submit" id="send-btn"<?= (!$wOpen && !$tpls) ? ' disabled' : '' ?>><?= icon('send', 15) ?> <?= h(t('send')) ?></button>
          </div>
        </form>
      </div>
    <?php endif; ?>
  </section>

  <?php if ($conv): ?>
  <aside class="lead-pane">
    <div class="pane-block">
      <div class="row between"><h3 style="margin:0"><?= h(t('qualification')) ?></h3>
        <a class="link" style="font-size:12px" href="lead.php?id=<?= (int)$conv['lead_id'] ?>"><?= h(t('open')) ?></a></div>
      <dl class="kv" style="margin-top:10px">
        <dt><?= h(t('budget')) ?></dt><dd><?= $conv['budget_max'] || $conv['budget_min'] ? h(money_egp($conv['budget_max'] ?: $conv['budget_min'])) . ' EGP' : '—' ?></dd>
        <dt><?= h(t('area')) ?></dt><dd><?= h($conv['areas'] ?: '—') ?></dd>
        <dt><?= h(t('unit_type')) ?></dt><dd><?= h($conv['unit_type'] ?: '—') ?></dd>
        <dt><?= h(t('purpose')) ?></dt><dd><?= h($conv['purpose'] ?: '—') ?></dd>
        <dt><?= h(t('payment')) ?></dt><dd><?= h($conv['payment_mode'] ?: '—') ?></dd>
        <dt><?= h(t('timeline')) ?></dt><dd><?= h($conv['timeline'] ?: '—') ?></dd>
        <dt><?= h(t('assign')) ?></dt><dd>
          <select class="select" data-assign style="min-height:30px;padding:3px 8px;font-size:12.5px">
            <option value="0"><?= h(t('unassigned')) ?></option>
            <?php foreach ($admins as $a): ?>
              <option value="<?= (int)$a['id'] ?>"<?= (int)$conv['assigned_admin_id'] === (int)$a['id'] ? ' selected' : '' ?>><?= h($a['display_name'] ?: $a['username']) ?></option>
            <?php endforeach; ?>
          </select></dd>
      </dl>
    </div>
    <div class="pane-block">
      <h3><?= h(t('facts')) ?></h3>
      <?php if (!$facts): ?><p class="muted" style="font-size:12.5px"><?= h(t('empty')) ?></p>
      <?php else: foreach ($facts as $k => $v): ?>
        <div class="fact"><span class="k"><?= h($k) ?></span><span class="v"><?= h(mb_substr((string)$v, 0, 90)) ?></span></div>
      <?php endforeach; endif; ?>
      <form id="fact-form" data-lead="<?= (int)$conv['lead_id'] ?>" class="row" style="gap:6px;margin-top:10px">
        <input class="input" name="k" placeholder="key" style="max-width:84px;min-height:30px;padding:4px 8px;font-size:12px">
        <input class="input" name="v" placeholder="value" style="min-height:30px;padding:4px 8px;font-size:12px">
        <button class="btn btn-sm"><?= icon('plus', 13) ?></button>
      </form>
    </div>
    <?php if (!empty($mem['summary'])): ?>
    <div class="pane-block">
      <h3><?= h(t('memory_summary')) ?></h3>
      <p style="font-size:12.8px;color:var(--text-2)"><?= h($mem['summary']) ?></p>
    </div>
    <?php endif; ?>
    <div class="pane-block">
      <h3><?= h(t('internal_note')) ?></h3>
      <form id="note-form" data-lead="<?= (int)$conv['lead_id'] ?>">
        <textarea class="textarea" style="min-height:64px" placeholder="<?= h(t('add_note')) ?>"></textarea>
        <button class="btn btn-sm" style="margin-top:6px"><?= h(t('add_note')) ?></button>
      </form>
    </div>
    <div class="pane-block">
      <h3><?= h(t('recent_activity')) ?></h3>
      <div class="timeline">
        <?php foreach ($acts as $a): ?>
          <div class="item"><span class="when"><?= h(ago($a['created_at'])) ?></span><span class="what"><?= h($a['body']) ?></span></div>
        <?php endforeach; ?>
        <?php if (!$acts): ?><p class="muted" style="font-size:12.5px"><?= h(t('empty')) ?></p><?php endif; ?>
      </div>
    </div>
  </aside>
  <?php endif; ?>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
