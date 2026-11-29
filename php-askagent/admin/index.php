<?php
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    if ($a === 'create') {
        $name = trim((string)$_POST['name']);
        if ($name === '' || mb_strlen($name) > 190) flash('Name is required (max 190 characters).', 'err');
        else {
            q('INSERT INTO brokerages (name, agent_name, wa_verify_token) VALUES (?,?,?)', [$name, trim((string)($_POST['agent_name'] ?? '')) ?: 'Assistant', bin2hex(random_bytes(16))]);
            $_SESSION['bid'] = (int)db()->lastInsertId();
            flash('Brokerage created. Now set its WhatsApp, OpenAI and API token on this Settings page.');
            header('Location: brokerage.php'); exit;
        }
    } elseif ($a === 'select') {
        if (row('SELECT id FROM brokerages WHERE id=?', [(int)$_POST['id']])) $_SESSION['bid'] = (int)$_POST['id'];
        header('Location: ' . (($_POST['to'] ?? '') === 'settings' ? 'brokerage.php' : 'index.php')); exit;
    } elseif ($a === 'delete') {
        $id = (int)$_POST['id'];
        $b = get_brokerage($id);
        if ($b && hash_equals($b['name'], trim((string)$_POST['confirm_name']))) { q('DELETE FROM brokerages WHERE id=?', [$id]); if (($_SESSION['bid'] ?? 0) == $id) unset($_SESSION['bid']); flash('Brokerage and all its data deleted.'); }
        else flash('Type the exact brokerage name to confirm deletion.', 'err');
    }
    header('Location: index.php'); exit;
}
page_head('Brokerages');
$all = rows('SELECT b.id, b.name, b.active, b.wa_phone_number_id, b.openai_key_enc IS NOT NULL AS has_ai, b.wa_token_enc IS NOT NULL AS has_wa,
  (SELECT COUNT(*) FROM leads l WHERE l.brokerage_id=b.id) AS leads, (SELECT COUNT(*) FROM leads l WHERE l.brokerage_id=b.id AND l.status=\'handoff\') AS handoffs,
  (SELECT COUNT(*) FROM kb_docs d WHERE d.brokerage_id=b.id) AS docs, (SELECT COUNT(*) FROM units u WHERE u.brokerage_id=b.id) AS units FROM brokerages b ORDER BY b.name');
echo '<h2>Brokerage companies</h2><table><tr><th>Name</th><th>WhatsApp</th><th>OpenAI</th><th>Units</th><th>KB docs</th><th>Leads</th><th>Waiting for human</th><th></th></tr>';
foreach ($all as $r) {
    echo '<tr><td>' . h($r['name']) . ($r['active'] ? '' : ' <span class="warn">(paused)</span>') . '</td><td>' . ($r['has_wa'] && $r['wa_phone_number_id'] ? 'connected' : '<span class="warn">not set</span>') . '</td><td>' . ($r['has_ai'] ? 'set' : '<span class="warn">not set</span>') . '</td><td>' . (int)$r['units'] . '</td><td>' . (int)$r['docs'] . '</td><td>' . (int)$r['leads'] . '</td><td>' . (int)$r['handoffs'] . '</td><td>
    <form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="select"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button>' . (($_SESSION['bid'] ?? 0) == $r['id'] ? 'Selected' : 'Select') . '</button></form>
    <form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="select"><input type="hidden" name="to" value="settings"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button>Settings</button></form></td></tr>';
}
echo '</table><div class="card"><h3>Add brokerage company</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="create">
<label>Company name</label><input name="name" required maxlength="190"><br><label>Agent name (shown to leads)</label><input name="agent_name" placeholder="e.g. Salma" maxlength="100"><br><button>Create</button></form></div>';
$ev = rows('SELECT e.*, b.name AS bname FROM system_events e LEFT JOIN brokerages b ON b.id=e.brokerage_id ORDER BY e.id DESC LIMIT 15');
echo '<h3>Recent system events</h3><table><tr><th>Time</th><th>Brokerage</th><th>Level</th><th>Message</th></tr>';
foreach ($ev as $e) echo '<tr><td>' . h($e['created_at']) . '</td><td>' . h($e['bname']) . '</td><td>' . h($e['level']) . '</td><td>' . h($e['message']) . '</td></tr>';
echo '</table>';
if ($all) echo '<div class="card"><h3>Delete a brokerage</h3><p class="muted">Deletes the brokerage with its catalog, knowledge base, leads and conversations. Cannot be undone.</p><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete"><select name="id">';
foreach ($all as $r) echo '<option value="' . (int)$r['id'] . '">' . h($r['name']) . '</option>';
if ($all) echo '</select> type its name to confirm: <input name="confirm_name"> <button>Delete</button></form></div>';
page_foot();
