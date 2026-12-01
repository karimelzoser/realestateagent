<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
require_once __DIR__ . '/../lib/agent.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner', 'manager']);
$me = admin_user();
$b = need_brokerage();
$bid = (int)$b['id'];
$tab = get('tab', 'actions');
if (!in_array($tab, ['actions', 'test', 'eval', 'runs', 'approvals'], true)) $tab = 'actions';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    if ($act === 'save_modes') {
        $modes = [];
        foreach (action_defs() as $k => [$l, $d, $allowed, $def]) {
            $v = post('mode_' . $k, $def);
            $modes[$k] = in_array($v, $allowed, true) ? $v : $def;
        }
        q('UPDATE brokerages SET action_modes=? WHERE id=?', [json_encode($modes), $bid]);
        set_flash(t('saved'));
        header('Location: ai.php?tab=actions'); exit;
    }
    if ($act === 'approve' || $act === 'reject') {
        [$ok, $msg] = pending_decide($b, (int)post('id'), $act === 'approve', (int)$me['id']);
        set_flash($msg, $ok ? 'ok' : 'err');
        header('Location: ai.php?tab=approvals'); exit;
    }
    header('Location: ai.php'); exit;
}

$b = get_brokerage($bid);
$modes = action_modes($b);
$pend = pending_count($bid);
ui_head(t('ai_control'), ['subtitle' => $b['name']]);
$tabs = ['actions' => 'What it may do', 'test' => 'Test chat', 'eval' => 'Eval', 'runs' => 'AI runs', 'approvals' => 'Approvals' . ($pend ? " ($pend)" : '')];
?>
<div class="tabs">
  <?php foreach ($tabs as $k => $lbl): ?><a href="?tab=<?= h($k) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= h($lbl) ?></a><?php endforeach; ?>
</div>

<?php if ($tab === 'actions'): ?>
<form class="card" method="post" style="max-width:820px">
  <div class="card-head"><h2>What the assistant is allowed to do</h2></div>
  <div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_modes">
    <p class="muted" style="margin-top:0">The server enforces these, not the AI. <b>Off</b> removes the action completely. <b>Ask first</b> holds it in Approvals until you press approve.</p>
    <?php foreach (action_defs() as $k => [$label, $desc, $allowed]): $cur = $modes[$k]; ?>
      <div class="row" style="justify-content:space-between;gap:12px;padding:10px 0;border-top:1px solid var(--border);align-items:center">
        <div style="min-width:0"><b><?= h($label) ?></b><div class="muted" style="font-size:12.5px"><?= h($desc) ?></div></div>
        <?php if (count($allowed) === 1): ?>
          <span class="badge">Always on</span>
        <?php else: ?>
          <select class="select" name="mode_<?= h($k) ?>" style="max-width:150px">
            <?php foreach ($allowed as $m): ?><option value="<?= h($m) ?>"<?= sel($cur, $m) ?>><?= h(['on' => 'On', 'ask' => 'Ask first', 'off' => 'Off'][$m]) ?></option><?php endforeach; ?>
          </select>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <div style="margin-top:14px"><button class="btn btn-primary"><?= h(t('save_changes')) ?></button></div>
  </div>
</form>

<?php elseif ($tab === 'test'): ?>
<div class="card" style="max-width:820px">
  <div class="card-head"><h2>Test chat (nothing is sent, nothing is saved)</h2></div>
  <div class="card-body">
    <p class="muted" style="margin-top:0">This runs the real assistant with your real catalog, knowledge and settings on a pretend lead. No WhatsApp message is sent and no lead, viewing or stage is changed. Under each answer you see exactly which tools it used.</p>
    <div class="row" style="gap:8px;flex-wrap:wrap;margin-bottom:10px">
      <input class="input" id="t-name" placeholder="Pretend lead name (optional)" style="max-width:220px">
      <input class="input" id="t-model" placeholder="Model for this test only (e.g. gpt-4o)" style="max-width:260px">
      <button class="btn btn-ghost btn-sm" id="t-reset" type="button">Start over</button>
    </div>
    <div id="t-log" style="display:flex;flex-direction:column;gap:8px;min-height:140px;padding:10px;border:1px solid var(--border);border-radius:10px;max-height:60vh;overflow:auto"></div>
    <div class="row" style="gap:8px;margin-top:10px">
      <input class="input" id="t-text" placeholder="Write as the lead, in Arabic or English" style="flex:1" autocomplete="off">
      <button class="btn btn-primary" id="t-send" type="button">Send</button>
    </div>
  </div>
</div>
<script type="application/json" id="t-boot"><?= json_encode(['csrf' => csrf()]) ?></script>
<script src="../assets/aitest.js?v=<?= h(ASK_VERSION) ?>" defer></script>

<?php elseif ($tab === 'eval'): ?>
<?php require_once __DIR__ . '/../lib/eval.php';
$evRuns = rows('SELECT * FROM eval_runs WHERE brokerage_id=? ORDER BY id DESC LIMIT 12', [$bid]);
$evShow = (int)get('run', $evRuns ? (string)$evRuns[0]['id'] : '0');
$evQ = eval_questions(); ?>
<div class="card" style="max-width:900px;margin-bottom:12px">
  <div class="card-head"><h2>Egyptian Arabic eval (<?= count($evQ) ?> questions)</h2></div>
  <div class="card-body">
    <p class="muted" style="margin-top:0">Runs every question through the real assistant with your catalog and knowledge, nothing is sent or saved to leads. Each answer is scored on grounding (prices come from the catalog), refusal (says it does not know, never promises discounts or holds) and dialect (Egyptian Arabic, short bubbles, no robotic phrases). Run it once per model to compare. A full run makes about <?= count($evQ) ?> model calls and costs real money.</p>
    <div class="row" style="gap:8px;flex-wrap:wrap">
      <input class="input" id="e-model" placeholder="Model (blank = current: <?= h(model_for($b, 'chat')) ?>)" style="max-width:300px">
      <input class="input" id="e-judge" placeholder="Judge model for naturalness (optional)" style="max-width:300px">
      <button class="btn btn-primary" id="e-go" type="button">Run eval</button>
    </div>
    <div id="e-status" class="muted" style="margin-top:10px"></div>
  </div>
</div>
<script type="application/json" id="e-boot"><?= json_encode(['csrf' => csrf()]) ?></script>
<script src="../assets/eval.js?v=<?= h(ASK_VERSION) ?>" defer></script>
<?php if ($evRuns): ?>
<div class="card" style="max-width:900px;margin-bottom:12px"><div class="card-head"><h2>Runs</h2></div><div class="card-body" style="overflow:auto">
  <table class="table"><tr><th>Run</th><th>Model</th><th>Answered</th><th>Pass</th><th>Grounding</th><th>Refusal</th><th>Dialect</th><th>Judge</th><th>Avg ms</th></tr>
  <?php foreach ($evRuns as $er): $t = eval_summary((int)$er['id'])['total']; $n = (int)$t['n']; $pc = fn($x) => $n ? round(100 * (int)$x / $n) . '%' : '-'; ?>
    <tr><td><a href="?tab=eval&run=<?= (int)$er['id'] ?>">#<?= (int)$er['id'] ?></a> <span class="muted"><?= h($er['created_at']) ?></span></td><td><?= h($er['model']) ?></td><td><?= $n ?>/<?= (int)$er['total'] ?></td>
    <td><b><?= $pc($t['p']) ?></b></td><td><?= $pc($t['g']) ?></td><td><?= $pc($t['r']) ?></td><td><?= $pc($t['d']) ?></td><td><?= $t['j'] !== null ? number_format((float)$t['j'], 1) : '-' ?></td><td><?= (int)$t['ms'] ?></td></tr>
  <?php endforeach; ?></table>
</div></div>
<?php $sel = row('SELECT * FROM eval_runs WHERE id=? AND brokerage_id=?', [$evShow, $bid]); if ($sel): $sm2 = eval_summary((int)$sel['id']); ?>
<div class="card" style="max-width:900px"><div class="card-head"><h2>Run #<?= (int)$sel['id'] ?> by category (<?= h($sel['model']) ?>)</h2></div><div class="card-body" style="overflow:auto">
  <table class="table"><tr><th>Category</th><th>Pass</th><th>Grounding</th><th>Refusal</th><th>Dialect</th></tr>
  <?php foreach ($sm2['cats'] as $c): ?><tr><td><?= h($c['category']) ?></td><td><?= (int)$c['p'] ?>/<?= (int)$c['n'] ?></td><td><?= (int)$c['g'] ?></td><td><?= (int)$c['r'] ?></td><td><?= (int)$c['d'] ?></td></tr><?php endforeach; ?></table>
  <h3 style="margin-top:16px">Failures</h3>
  <?php foreach (rows('SELECT * FROM eval_results WHERE run_id=? AND pass=0 ORDER BY qid LIMIT 80', [(int)$sel['id']]) as $f): ?>
    <details style="margin:6px 0"><summary><?= h($f['qid']) ?> <?= h($f['question']) ?> <span class="muted">(<?= h($f['notes']) ?>)</span></summary><pre style="white-space:pre-wrap"><?= h($f['answer']) ?>

tools: <?= h($f['tools']) ?></pre></details>
  <?php endforeach; ?>
</div></div>
<?php endif; endif; ?>

<?php elseif ($tab === 'runs'): ?>
<?php $runs = rows('SELECT * FROM ai_runs WHERE brokerage_id=? ORDER BY id DESC LIMIT 60', [$bid]); ?>
<?php $sm = row("SELECT COUNT(*) n, SUM(ok=0) bad, ROUND(AVG(latency_ms)) lat, SUM(tokens_in) ti, SUM(tokens_out) toc FROM ai_runs WHERE brokerage_id=? AND source='live' AND created_at > DATE_SUB(NOW(), INTERVAL 7 DAY)", [$bid]); ?>
<div class="card" style="margin-bottom:12px"><div class="card-body" style="font-size:13.5px">
  Last 7 days, live chats: <b><?= (int)$sm['n'] ?></b> answers, <b><?= (int)$sm['bad'] ?></b> failed, average <b><?= (int)$sm['lat'] ?> ms</b>, <b><?= number_format((int)$sm['ti']) ?></b> tokens in / <b><?= number_format((int)$sm['toc']) ?></b> out. Multiply tokens by your model's price to see the real cost.
</div></div>
<div class="card">
  <div class="card-head"><h2>Latest AI runs</h2></div>
  <div class="card-body">
    <?php if (!$runs): ?><p class="muted">Nothing yet. Runs appear here after the first real or test answer.</p><?php endif; ?>
    <?php foreach ($runs as $r): $d = json_decode((string)$r['detail'], true) ?: []; ?>
      <details style="border-top:1px solid var(--border);padding:8px 0">
        <summary style="cursor:pointer">
          <?= $r['ok'] ? '' : '⚠ ' ?><b><?= h($r['intent'] ?: ($r['ok'] ? 'answer' : 'failed')) ?></b>
          · <?= h($r['source'] === 'test' ? 'test' : 'live') ?> · <?= h($r['model']) ?>
          · tools: <?= h($r['tools_used'] ?: 'none') ?> · <?= (int)$r['bubbles'] ?> bubbles · <?= (int)$r['latency_ms'] ?> ms · <?= (int)$r['tokens_in'] + (int)$r['tokens_out'] ?> tokens · <?= h(ago($r['created_at'])) ?>
          <?php if ($r['conversation_id']): ?> · <a href="inbox.php?conv=<?= (int)$r['conversation_id'] ?>">chat</a><?php endif; ?>
        </summary>
        <div style="font-size:13px;margin-top:8px">
          <?php if (!empty($d['user'])): ?><p><b>Lead said:</b> <?= h($d['user']) ?></p><?php endif; ?>
          <?php if (!empty($d['error'])): ?><p><b>Error:</b> <?= h($d['error']) ?></p><?php endif; ?>
          <?php foreach (($d['calls'] ?? []) as $c): ?>
            <p><b>Tool <?= h($c['tool']) ?></b> <code><?= h(json_encode($c['args'], JSON_UNESCAPED_UNICODE)) ?></code><br><span class="muted"><?= h(mb_substr((string)$c['result'], 0, 400)) ?></span></p>
          <?php endforeach; ?>
          <?php foreach (($d['bubbles'] ?? []) as $x): ?><p style="background:var(--surface-2,#f3f4f6);padding:6px 10px;border-radius:10px;display:inline-block;margin:2px 0"><?= h($x) ?></p><br><?php endforeach; ?>
          <?php if (!empty($d['handoff'])): ?><p><b>Handoff:</b> <?= h(json_encode($d['handoff'], JSON_UNESCAPED_UNICODE)) ?></p><?php endif; ?>
        </div>
      </details>
    <?php endforeach; ?>
  </div>
</div>

<?php else: ?>
<?php $items = rows("SELECT p.*, l.name lead_name, l.phone FROM pending_actions p JOIN leads l ON l.id=p.lead_id WHERE p.brokerage_id=? ORDER BY (p.status='pending') DESC, p.id DESC LIMIT 60", [$bid]); ?>
<div class="card">
  <div class="card-head"><h2>Waiting for your approval</h2></div>
  <div class="card-body">
    <?php if (!$items): ?><p class="muted">Nothing is waiting. When an action is set to "Ask first", the assistant's attempt shows up here.</p><?php endif; ?>
    <?php foreach ($items as $it): $pl = json_decode((string)$it['payload'], true) ?: []; ?>
      <div style="border-top:1px solid var(--border);padding:10px 0">
        <div class="row" style="justify-content:space-between;gap:10px;align-items:flex-start">
          <div style="min-width:0">
            <b><?= h(['reply' => 'Reply', 'send_location' => 'Location link', 'send_brochure' => 'Brochure link', 'book_viewing' => 'Viewing request'][$it['kind']] ?? $it['kind']) ?></b>
            for <a href="lead.php?id=<?= (int)$it['lead_id'] ?>"><?= h($it['lead_name'] ?: $it['phone']) ?></a>
            <span class="muted">· <?= h(ago($it['created_at'])) ?> · <?= h($it['status']) ?></span>
            <div style="margin-top:6px;font-size:13.5px">
              <?php if ($it['kind'] === 'reply'): foreach (($pl['bubbles'] ?? []) as $x): ?><div style="background:var(--surface-2,#f3f4f6);padding:6px 10px;border-radius:10px;display:inline-block;margin:2px 0"><?= h($x) ?></div><br><?php endforeach;
              elseif ($it['kind'] === 'book_viewing'): ?>When: <?= h($pl['when'] ?? '') ?><br><?= h($pl['summary'] ?? '');
              else: echo nl2br(h($pl['text'] ?? '')); endif; ?>
            </div>
            <?php if ($it['status'] !== 'pending' && $it['note']): ?><div class="muted" style="font-size:12.5px"><?= h($it['note']) ?></div><?php endif; ?>
          </div>
          <?php if ($it['status'] === 'pending'): ?>
          <form method="post" class="row" style="gap:6px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
            <button class="btn btn-primary btn-sm" name="action" value="approve">Approve</button>
            <button class="btn btn-ghost btn-sm" name="action" value="reject">Reject</button></form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
<?php ui_foot(['csrf' => csrf()]); ?>
