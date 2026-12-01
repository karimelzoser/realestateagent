<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];
$q = get('q'); $stage = get('stage'); $only = get('only');
$f = [];
if ($q !== '') $f['q'] = $q;
if ($stage !== '') $f['stage'] = $stage;
if ($only === 'human') $f['human'] = 1;
if ($only === 'opted') $f['opted'] = 1;
$leads = leads_query($bid, $f, 300);
$stagesList = stages($bid);
$names = [];
foreach ($stagesList as $st) $names[$st['stage_key']] = pick($st, 'name_en', 'name_ar');

ui_head(t('leads'), ['subtitle' => count($leads) . ' ' . t('leads'), 'actions' =>
    '<form class="row" method="get" style="gap:8px"><div class="search-wrap">' . icon('search', 15)
    . '<input class="input" name="q" value="' . h($q) . '" placeholder="' . h(t('search')) . '"></div>'
    . '<select class="select" name="stage" data-autosubmit style="max-width:170px"><option value="">' . h(t('all')) . '</option>'
    . implode('', array_map(fn($st) => '<option value="' . h($st['stage_key']) . '"' . sel($stage, (string)$st['stage_key']) . '>' . h(pick($st, 'name_en', 'name_ar')) . '</option>', $stagesList))
    . '</select><button class="btn">' . h(t('search')) . '</button>'
    . '<a class="btn btn-ghost" href="lead_import.php">' . h('Import CSV') . '</a><a class="btn btn-primary" href="lead.php?new=1">' . icon('plus', 15) . ' ' . h(t('new_lead')) . '</a></form>']);
?>
<div class="card">
  <?php if (!$leads): ?>
    <div class="card-body"><?= empty_state('empty', 'no_chats_hint', 'users', '<a class="btn btn-primary btn-sm" href="lead.php?new=1">' . h(t('new_lead')) . '</a>') ?></div>
  <?php else: ?>
  <div style="overflow:auto">
    <table class="table">
      <thead><tr><th><?= h(t('leads')) ?></th><th><?= h(t('by_stage')) ?></th><th><?= h(t('budget')) ?></th><th><?= h(t('area')) ?></th>
        <th><?= h(t('filter_ai')) ?></th><th><?= h(t('recent_activity')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($leads as $l): ?>
        <tr>
          <td><div class="row" style="gap:8px"><?= avatar((string)($l['name'] ?: $l['phone']), (string)$l['phone'], 28) ?>
            <div><a class="link" href="lead.php?id=<?= (int)$l['id'] ?>"><?= h($l['name'] ?: '+' . $l['phone']) ?></a>
            <div class="muted" style="font-size:11.5px">+<?= h($l['phone']) ?></div></div></div></td>
          <td><?= badge($names[$l['stage_key']] ?? $l['stage_key'], $l['stage_key'] === 'won' ? 'ok' : ($l['stage_key'] === 'lost' ? 'neutral' : 'info')) ?></td>
          <td class="nowrap"><?= $l['budget_max'] || $l['budget_min'] ? h(money_egp($l['budget_max'] ?: $l['budget_min'])) . ' EGP' : '—' ?></td>
          <td class="truncate" style="max-width:170px"><?= h($l['areas'] ?: '—') ?></td>
          <td><?= $l['human_active'] ? mode_badge('human') : mode_badge('ai') ?></td>
          <td class="muted nowrap"><?= h(ago($l['last_msg'] ?: $l['updated_at'])) ?></td>
          <td><a class="btn btn-sm btn-ghost" href="lead.php?id=<?= (int)$l['id'] ?>"><?= icon('chevron-right', 14) ?></a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
