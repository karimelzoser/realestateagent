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
$testResults = null; $testQuery = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    try {
        if ($a === 'add') {
            $files = $_FILES['files'] ?? null;
            $added = 0; $errors = [];
            $projectId = (int)post('project_id') ?: null;
            $devId = (int)post('developer_id') ?: null;
            if ($files && is_array($files['name'])) {
                foreach ($files['name'] as $i => $nm) {
                    if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                    try {
                        if (($files['error'][$i] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException("Upload failed ($nm)");
                        $bytes = (string)file_get_contents($files['tmp_name'][$i]);
                        $ex = extract_text((string)$nm, $bytes);
                        add_document($b, ['title' => post('title') ?: pathinfo((string)$nm, PATHINFO_FILENAME), 'doc_type' => post('doc_type') ?: 'brochure',
                            'source_name' => $nm, 'as_of_date' => post('as_of_date') ?: date('Y-m-d'), 'project_id' => $projectId, 'developer_id' => $devId], $ex['text']);
                        $added++;
                    } catch (Throwable $e) { $errors[] = $nm . ': ' . $e->getMessage(); }
                }
            }
            $text = trim((string)($_POST['text'] ?? ''));
            if ($text !== '') {
                try {
                    add_document($b, ['title' => post('title') ?: 'Pasted note', 'doc_type' => post('doc_type') ?: 'faq', 'source_name' => 'paste',
                        'as_of_date' => post('as_of_date') ?: date('Y-m-d'), 'project_id' => $projectId, 'developer_id' => $devId], $text);
                    $added++;
                } catch (Throwable $e) { $errors[] = 'text: ' . $e->getMessage(); }
            }
            set_flash(($added ? "Indexed $added document(s). " : '') . ($errors ? "Problems:\n" . implode("\n", $errors) : ''), $errors ? 'err' : 'ok');
            activity($bid, null, (int)$me['id'], 'kb', "Added $added documents");
        } elseif ($a === 'del') {
            q('DELETE FROM kb_docs WHERE id=? AND brokerage_id=?', [(int)post('id'), $bid]);
            set_flash(t('deleted'));
        } elseif ($a === 'reindex') {
            $all = ['chunks' => 0, 'processed' => 0, 'done' => false];
            for ($i = 0; $i < 40; $i++) {
                $r = reindex_brokerage($b, $all['processed'], 5);
                $all['chunks'] += $r['chunks']; $all['processed'] += $r['processed'];
                if ($r['done'] || $r['processed'] === 0) { $all['done'] = true; break; }
            }
            set_flash('Reindexed ' . $all['processed'] . ' documents into ' . $all['chunks'] . ' chunks.');
        } elseif ($a === 'test') {
            $testQuery = (string)($_POST['query'] ?? '');
            $testResults = kb_search($b, $testQuery, ['k' => 5, 'project_id' => (int)post('project_id') ?: null]);
        }
    } catch (Throwable $e) {
        set_flash('Error: ' . $e->getMessage(), 'err');
    }
    if ($a !== 'test') { header('Location: kb.php'); exit; }
}

$docs = rows('SELECT d.*, p.name AS project, (SELECT COUNT(*) FROM kb_chunks c WHERE c.doc_id=d.id) AS chunks FROM kb_docs d
              LEFT JOIN projects p ON p.id=d.project_id WHERE d.brokerage_id=? ORDER BY d.id DESC', [$bid]);
$projects = rows('SELECT id, name FROM projects WHERE brokerage_id=? ORDER BY name', [$bid]);
$devs = rows('SELECT id, name FROM developers WHERE brokerage_id=? ORDER BY name', [$bid]);
$view = (int)get('view') ? row('SELECT * FROM kb_docs WHERE id=? AND brokerage_id=?', [(int)get('view'), $bid]) : null;
$chunks = $view ? rows('SELECT * FROM kb_chunks WHERE brokerage_id=? AND doc_id=? ORDER BY ord LIMIT 60', [$bid, (int)$view['id']]) : [];
$totalChunks = (int)val('SELECT COUNT(*) FROM kb_chunks WHERE brokerage_id=?', [$bid], 0);
$embedded = (int)val('SELECT COUNT(*) FROM kb_chunks WHERE brokerage_id=? AND embedding IS NOT NULL', [$bid], 0);

ui_head(t('knowledge'), ['subtitle' => count($docs) . ' documents · ' . $totalChunks . ' chunks · ' . $embedded . ' embedded',
    'actions' => '<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="reindex">'
        . '<button class="btn">' . icon('refresh', 15) . ' ' . h(t('reindex')) . '</button></form>']);
?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 360px">
  <div class="stack">
    <div class="card">
      <div class="card-head"><h2><?= h(t('knowledge')) ?></h2><span class="spacer"></span><span class="muted" style="font-size:12px"><?= h(t('kb_hint')) ?></span></div>
      <?php if (!$docs): ?><div class="card-body"><?= empty_state('no_docs', 'no_docs_hint', 'book') ?></div>
      <?php else: ?>
      <div style="overflow:auto">
        <table class="table">
          <thead><tr><th><?= h(t('knowledge')) ?></th><th><?= h(t('project')) ?></th><th><?= h(t('chunks')) ?></th><th><?= h(t('language')) ?></th><th><?= h(t('price_as_of')) ?></th><th></th></tr></thead>
          <tbody>
          <?php foreach ($docs as $d): ?>
            <tr>
              <td><a class="link" href="?view=<?= (int)$d['id'] ?>"><?= h($d['title']) ?></a>
                <div class="muted" style="font-size:11.5px"><?= h($d['doc_type']) ?> · <?= h($d['source_name'] ?: '') ?></div></td>
              <td><?= h($d['project'] ?: '—') ?></td>
              <td><?= (int)$d['chunks'] ?></td>
              <td><?= badge((string)($d['language'] ?: '—'), 'neutral') ?></td>
              <td class="nowrap"><?= h($d['as_of_date']) ?></td>
              <td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                <button class="btn btn-sm btn-ghost" data-confirm="<?= h(t('confirm_delete')) ?>"><?= icon('trash', 13) ?></button></form></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>

    <?php if ($view): ?>
    <div class="card">
      <div class="card-head"><h2><?= h($view['title']) ?></h2><span class="spacer"></span><a class="btn btn-sm btn-ghost" href="kb.php"><?= h(t('close')) ?></a></div>
      <div class="card-body stack">
        <?php foreach ($chunks as $c): ?>
          <div style="border:1px solid var(--border);border-radius:10px;padding:10px 12px">
            <div class="row" style="gap:8px;margin-bottom:6px">
              <?= badge('#' . (int)$c['ord'], 'neutral') ?>
              <?php if ($c['heading']): ?><b style="font-size:12.5px"><?= h($c['heading']) ?></b><?php endif; ?>
              <?php if ((int)$c['contains_price']): ?><?= badge('price redacted', 'warn') ?><?php endif; ?>
              <span class="spacer"></span><span class="muted" style="font-size:11px"><?= h((string)$c['language']) ?></span>
            </div>
            <div style="font-size:12.8px;color:var(--text-2);white-space:pre-wrap;max-height:220px;overflow:auto"><?= h(mb_substr((string)$c['content'], 0, 1200)) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-head"><h2><?= h(t('retrieval_test')) ?></h2><span class="muted">exactly what the assistant would find</span></div>
      <div class="card-body">
        <form method="post" class="row" style="gap:8px;flex-wrap:wrap">
          <?= csrf_field() ?><input type="hidden" name="action" value="test">
          <input class="input" name="query" value="<?= h($testQuery) ?>" placeholder="<?= h(t('ask_question')) ?>" style="flex:1;min-width:220px" required>
          <select class="select" name="project_id" style="max-width:190px"><option value=""><?= h(t('all')) ?></option>
            <?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?></option><?php endforeach; ?></select>
          <button class="btn btn-primary"><?= icon('search', 15) ?> <?= h(t('search')) ?></button>
        </form>
        <?php if ($testResults !== null): ?>
          <p class="muted" style="font-size:12.5px;margin:12px 0 8px">mode: <b><?= h($testResults['mode']) ?></b> · tokens: <?= h(implode(' ', array_slice($testResults['query_tokens'], 0, 12))) ?></p>
          <?php if (!$testResults['results']): ?><p class="muted"><?= h(t('empty')) ?></p>
          <?php else: foreach ($testResults['results'] as $r): ?>
            <div style="border:1px solid var(--border);border-radius:10px;padding:10px 12px;margin-bottom:8px">
              <div class="row" style="gap:8px;margin-bottom:4px"><?= badge((string)$r['cite'], 'info') ?><b style="font-size:12.5px"><?= h($r['source']) ?></b>
                <?php if ($r['section']): ?><span class="muted" style="font-size:11.5px">› <?= h($r['section']) ?></span><?php endif; ?>
                <span class="spacer"></span><span class="muted" style="font-size:11px">score <?= h((string)$r['score']) ?><?= $r['prices_omitted'] ? ' · ' . (int)$r['prices_omitted'] . ' price line(s) removed' : '' ?></span></div>
              <div style="font-size:12.8px;color:var(--text-2);white-space:pre-wrap"><?= h(mb_substr((string)$r['text'], 0, 600)) ?></div>
            </div>
          <?php endforeach; endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <form class="card" method="post" enctype="multipart/form-data">
    <div class="card-head"><h2><?= h(t('upload_docs')) ?></h2></div>
    <div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="add">
      <div class="drop" id="drop" style="margin-bottom:12px">
        <?= icon('upload', 22) ?>
        <p style="margin:8px 0 4px"><label class="link" for="file" style="cursor:pointer">Choose files</label></p>
        <p class="muted" style="font-size:11.5px" id="file-label" data-empty="txt, md, csv, html, docx, text PDF · up to 8 MB each"></p>
        <input id="file" type="file" name="files[]" multiple accept=".txt,.md,.csv,.html,.htm,.docx,.pdf" style="display:none" data-file-label="file-label">
      </div>
      <div class="field"><label>Title <span class="hint"><?= h(t('optional')) ?></span></label><input class="input" name="title" placeholder="Palm Hills brochure"></div>
      <div class="row" style="gap:8px">
        <div class="field" style="flex:1"><label><?= h(t('project')) ?></label><select class="select" name="project_id"><option value="">auto-detect</option>
          <?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field" style="flex:1"><label><?= h(t('developer')) ?></label><select class="select" name="developer_id"><option value="">—</option>
          <?php foreach ($devs as $d): ?><option value="<?= (int)$d['id'] ?>"><?= h($d['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="row" style="gap:8px">
        <div class="field" style="flex:1"><label>Type</label><select class="select" name="doc_type">
          <?php foreach (['brochure', 'faq', 'policy', 'location', 'script', 'other'] as $t): ?><option value="<?= $t ?>"><?= $t ?></option><?php endforeach; ?></select></div>
        <div class="field" style="flex:1"><label><?= h(t('price_as_of')) ?></label><input class="input" type="date" name="as_of_date" value="<?= date('Y-m-d') ?>"></div>
      </div>
      <div class="field"><label>…or paste text</label><textarea class="textarea" name="text" placeholder="Q: Is there a clubhouse?&#10;A: Yes, 2000 m² with a pool."></textarea></div>
      <button class="btn btn-primary btn-block"><?= h(t('upload_docs')) ?></button>
      <p class="hint muted" style="margin-top:10px">Prices inside documents are hidden from the assistant on purpose. Prices come only from the catalog.</p>
    </div>
  </form>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
