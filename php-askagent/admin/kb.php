<?php
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';
require_login();
$b = need_brokerage(); $bid = (int)$b['id'];
$test = null; $testQ = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    try {
        set_time_limit(300);
        if ($a === 'add') {
            $meta = ['title' => $_POST['title'] ?? '', 'doc_type' => $_POST['doc_type'] ?? 'brochure', 'project_id' => $_POST['project_id'] ?? null, 'developer_id' => $_POST['developer_id'] ?? null, 'as_of_date' => $_POST['as_of_date'] ?? ''];
            $msgs = [];
            $files = $_FILES['files'] ?? null;
            if ($files && is_array($files['name'])) {
                foreach ($files['name'] as $i => $nm) {
                    if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                    if ($files['error'][$i] !== UPLOAD_ERR_OK) { $msgs[] = "$nm: upload failed (code {$files['error'][$i]}; the server upload limit may be smaller than the file)."; continue; }
                    try {
                        $x = extract_text(basename($nm), (string)file_get_contents($files['tmp_name'][$i]));
                        $m = $meta; $m['title'] = (trim((string)$meta['title']) !== '' && count($files['name']) === 1) ? $meta['title'] : pathinfo(basename($nm), PATHINFO_FILENAME); $m['source_name'] = basename($nm);
                        $r = add_document($b, $m, $x['text']);
                        $msgs[] = "$nm: {$r['chunks']} chunks" . ($r['embedded'] ? ', embedded' : ', keyword search only (no OpenAI key or embedding failed)') . '.';
                    } catch (Throwable $e) { $msgs[] = "$nm: " . $e->getMessage(); }
                }
            }
            if (trim((string)($_POST['text'] ?? '')) !== '') {
                $m = $meta; $m['source_name'] = 'pasted.txt';
                $r = add_document($b, $m, (string)$_POST['text']);
                $msgs[] = "Pasted text: {$r['chunks']} chunks" . ($r['embedded'] ? ', embedded' : ', keyword search only') . '.';
            }
            flash($msgs ? implode("\n", $msgs) : 'Nothing to add: choose a file or paste text.', $msgs ? 'ok' : 'err');
        } elseif ($a === 'del') {
            q('DELETE FROM kb_docs WHERE id=? AND brokerage_id=?', [(int)$_POST['id'], $bid]); flash('Document deleted.');
        } elseif ($a === 'reindex_doc') {
            $n = index_document($b, (int)$_POST['id']); flash("Reindexed: $n chunks.");
        } elseif ($a === 'reindex_all') {
            $off = 0; $tot = 0;
            do { $r = reindex_brokerage($b, $off, 5); $off = $r['next']; $tot += $r['chunks']; } while (!$r['done'] && $r['processed'] > 0);
            flash("Reindexed all documents of this brokerage: $tot chunks.");
        } elseif ($a === 'test') {
            $testQ = (string)$_POST['query'];
            $test = kb_search($b, $testQ, ['k' => 6, 'project_id' => $_POST['project_id'] ?: null, 'unit_type' => trim((string)($_POST['unit_type'] ?? '')) ?: null, 'language' => $_POST['language'] ?: null, 'doc_type' => $_POST['doc_type_f'] ?: null]);
        }
    } catch (Throwable $e) { flash('Error: ' . $e->getMessage(), 'err'); }
    if ($a !== 'test') { header('Location: kb.php'); exit; }
}

page_head('Knowledge base');
$projs = rows('SELECT id, name FROM projects WHERE brokerage_id=? ORDER BY name', [$bid]);
$devs = rows('SELECT id, name FROM developers WHERE brokerage_id=? ORDER BY name', [$bid]);
$popt = '<option value="">(all projects)</option>'; foreach ($projs as $p) $popt .= '<option value="' . (int)$p['id'] . '">' . h($p['name']) . '</option>';
$dopt = '<option value="">(none)</option>'; foreach ($devs as $d) $dopt .= '<option value="' . (int)$d['id'] . '">' . h($d['name']) . '</option>';
echo '<h2>Knowledge base</h2><p class="muted">Brochures, FAQs, location guides, policies, call scripts. <b>Prices do not belong here</b>: the agent only quotes prices from the Catalog (CSV import), and any price sentence found in a document is removed before the agent sees it. Supported: txt, md, csv, html, docx, pdf (text PDFs only), or paste text.</p>';

$docs = rows('SELECT d.*, p.name AS project, v.name AS developer, (SELECT COUNT(*) FROM kb_chunks c WHERE c.doc_id=d.id AND c.embedding IS NOT NULL) AS emb FROM kb_docs d LEFT JOIN projects p ON p.id=d.project_id LEFT JOIN developers v ON v.id=d.developer_id WHERE d.brokerage_id=? ORDER BY d.id DESC', [$bid]);
echo '<table><tr><th>Title</th><th>Type</th><th>Project</th><th>Lang</th><th>As of</th><th>Chunks</th><th>Embedded</th><th></th></tr>';
foreach ($docs as $d) {
    echo '<tr><td>' . h($d['title']) . '<br><span class="muted">' . h($d['source_name']) . '</span></td><td>' . h($d['doc_type']) . '</td><td>' . h($d['project']) . '</td><td>' . h($d['language']) . '</td><td>' . h($d['as_of_date']) . '</td><td>' . (int)$d['chunk_count'] . '</td><td>' . (int)$d['emb'] . '</td><td>
    <a href="kb.php?view=' . (int)$d['id'] . '">chunks</a>
    <form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="reindex_doc"><input type="hidden" name="id" value="' . (int)$d['id'] . '"><button>Reindex</button></form>
    <form method="post" style="display:inline" onsubmit="return confirm(\'Delete?\')">' . csrf_field() . '<input type="hidden" name="action" value="del"><input type="hidden" name="id" value="' . (int)$d['id'] . '"><button>x</button></form></td></tr>';
}
echo '</table>';
if ($docs) echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="reindex_all"><button>Reindex everything</button> <span class="muted">Re-chunks and re-embeds all documents of this brokerage (use after changing the embedding model, or after adding projects so chunks get tagged).</span></form>';

if (isset($_GET['view'])) {
    $doc = row('SELECT * FROM kb_docs WHERE id=? AND brokerage_id=?', [(int)$_GET['view'], $bid]);
    if ($doc) {
        echo '<div class="card"><h3>Chunks of ' . h($doc['title']) . '</h3>';
        foreach (rows('SELECT ord, heading, content, language, unit_types, contains_price, project_id FROM kb_chunks WHERE doc_id=? AND brokerage_id=? ORDER BY ord LIMIT 200', [$doc['id'], $bid]) as $c)
            echo '<p><b>#' . (int)$c['ord'] . '</b> <span class="muted">' . h($c['heading']) . ' | ' . h($c['language']) . ' | types: ' . h($c['unit_types']) . ($c['project_id'] ? ' | project ' . (int)$c['project_id'] : '') . ($c['contains_price'] ? ' | <span class="warn">contains price (hidden from agent)</span>' : '') . '</span><br>' . nl2br(h(mb_substr($c['content'], 0, 600))) . '</p>';
        echo '</div>';
    }
}

echo '<div class="card"><h3>Add documents</h3><form method="post" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="action" value="add">
<label>Title (single file / paste)</label><input name="title" maxlength="190"><br>
<label>Type</label><select name="doc_type"><option value="brochure">Brochure / project info</option><option value="faq">FAQ</option><option value="policy">Policy / terms</option><option value="location">Location guide</option><option value="script">Sales script</option><option value="other">Other</option></select><br>
<label>Project</label><select name="project_id">' . $popt . '</select> <span class="muted">(blank: auto-detected from project names in the text)</span><br>
<label>Developer</label><select name="developer_id">' . $dopt . '</select><br>
<label>Document date</label><input name="as_of_date" value="' . date('Y-m-d') . '" size="10"><br>
<label>Files (several allowed)</label><input type="file" name="files[]" multiple accept=".txt,.md,.csv,.tsv,.html,.htm,.docx,.pdf,.json"><br>
Or paste text<br><textarea name="text"></textarea><br><button>Add and index</button></form></div>';

$pt = $_POST['project_id'] ?? '';
echo '<div class="card"><h3>Retrieval test console</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="test">
<input name="query" size="60" value="' . h($testQ) . '" placeholder="e.g. 3ayez sha2a fi tagamo3 fiha nady?"> <button>Search</button><br>
Project <select name="project_id">' . $popt . '</select> Unit type <input name="unit_type" size="10" placeholder="villa"> Language <select name="language"><option value="">any</option><option>ar</option><option>en</option></select>
Doc type <select name="doc_type_f"><option value="">any</option><option>brochure</option><option>faq</option><option>policy</option><option>location</option><option>script</option><option>other</option></select></form>';
if ($test !== null) {
    echo '<p class="muted">Mode: ' . h($test['mode']) . ' | query concepts: ' . h(implode(' ', $test['query_tokens'])) . '</p>';
    if (!$test['results']) echo '<p>No results.</p>';
    foreach ($test['results'] as $r)
        echo '<p><b>[' . h($r['cite']) . '] ' . h($r['source']) . '</b>' . ($r['section'] ? ' &gt; ' . h($r['section']) : '') . ' <span class="muted">score ' . h($r['score']) . ' (keyword ' . h($r['bm25']) . ', vector ' . h($r['vector']) . ') | ' . h($r['doc_type']) . ' | as of ' . h($r['as_of']) . '</span>' .
             ($r['prices_omitted'] ? ' <span class="warn">' . (int)$r['prices_omitted'] . ' price sentence(s) removed</span>' : '') . '<br>' . nl2br(h(mb_substr($r['text'], 0, 700))) . '</p>';
}
echo '</div>';
page_foot();
