<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
$b = need_brokerage();
$bid = (int)$b['id'];
$q = get('q');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'stage') {
    move_lead($bid, (int)post('lead'), post('stage'), (int)admin_user()['id']);
    set_flash(t('stage_moved'));
    header('Location: pipeline.php'); exit;
}

$board = stage_board($bid);
if ($q !== '') {
    foreach ($board as &$st) {
        $st['leads'] = array_values(array_filter($st['leads'], fn($l) => mb_stripos((string)$l['name'], $q) !== false || strpos((string)$l['phone'], $q) !== false));
        $st['count'] = count($st['leads']);
    }
    unset($st);
}
$total = array_sum(array_column($board, 'count'));
$value = array_sum(array_column($board, 'value'));

ui_head(t('pipeline'), ['subtitle' => $total . ' ' . t('leads') . ' · ' . money_egp($value) . ' EGP', 'actions' =>
    '<form class="row" method="get" style="gap:8px"><div class="search-wrap">' . icon('search', 15)
    . '<input class="input" name="q" value="' . h($q) . '" placeholder="' . h(t('search')) . '"></div>'
    . '<a class="btn btn-primary" href="lead.php?new=1">' . icon('plus', 15) . ' ' . h(t('new_lead')) . '</a></form>']);
?>
<p class="muted" style="font-size:12.5px;margin-bottom:12px"><?= icon('pipeline', 13) ?> <?= h(t('drag_hint')) ?></p>
<div class="kanban" id="board">
  <?php foreach ($board as $st): ?>
    <div class="kan-col" data-stage="<?= h($st['stage_key']) ?>">
      <div class="kan-head">
        <span class="name"><span class="sw" style="background:<?= h($st['color']) ?>"></span><?= h(pick($st, 'name_en', 'name_ar')) ?></span>
        <span class="count"><?= (int)$st['count'] ?></span>
      </div>
      <div class="kan-value"><?= $st['value'] ? h(money_egp($st['value'])) . ' EGP' : '&nbsp;' ?></div>
      <div class="kan-body">
        <?php if (!$st['leads']): ?>
          <div class="muted" style="font-size:12px;text-align:center;padding:14px 6px;border:1px dashed var(--border-strong);border-radius:10px"><?= h(t('no_leads_stage')) ?></div>
        <?php endif; ?>
        <?php foreach ($st['leads'] as $l): ?>
          <a class="lead-card" href="lead.php?id=<?= (int)$l['id'] ?>" data-lead="<?= (int)$l['id'] ?>">
            <div class="top">
              <?= avatar((string)($l['name'] ?: $l['phone']), (string)$l['phone'], 30) ?>
              <span class="nm"><?= h($l['name'] ?: '+' . $l['phone']) ?></span>
              <?php if ((int)$l['unread'] > 0): ?><span class="unread-dot"><?= (int)$l['unread'] ?></span><?php endif; ?>
            </div>
            <?php if ($l['budget_max'] || $l['budget_min']): ?>
              <div class="budget"><?= h(money_egp($l['budget_max'] ?: $l['budget_min'])) ?> EGP</div>
            <?php endif; ?>
            <div class="tags">
              <?php if ($l['purpose']): ?><span class="pill"><?= h($l['purpose'] === 'live' ? 'live' : 'invest') ?></span><?php endif; ?>
              <?php if ($l['areas']): ?><span class="pill"><?= h(mb_substr((string)$l['areas'], 0, 18)) ?></span><?php endif; ?>
              <?php if ($l['unit_type']): ?><span class="pill"><?= h($l['unit_type']) ?></span><?php endif; ?>
            </div>
            <div class="foot">
              <?= icon('clock', 11) ?><?= h(ago($l['last_inbound_at'] ?: $l['updated_at'])) ?>
              <?php if ($l['human_active']): ?><span class="badge badge-human"><?= h(t('filter_human')) ?></span><?php endif; ?>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
