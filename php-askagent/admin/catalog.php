<?php
require __DIR__ . '/../lib/admin.php';
require_login();
$b = need_brokerage(); $bid = (int)$b['id'];

function own_project(int $bid, int $id): bool { return (bool)row('SELECT id FROM projects WHERE id=? AND brokerage_id=?', [$id, $bid]); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    try {
        if ($a === 'dev') {
            q('INSERT INTO developers (brokerage_id, name, notes) VALUES (?,?,?)', [$bid, trim($_POST['name']), $_POST['notes'] ?: null]);
        } elseif ($a === 'proj') {
            $dev = (int)$_POST['developer_id'] ?: null;
            if ($dev && !row('SELECT id FROM developers WHERE id=? AND brokerage_id=?', [$dev, $bid])) $dev = null;
            q('INSERT INTO projects (brokerage_id, developer_id, name, area, delivery_date, description) VALUES (?,?,?,?,?,?)',
              [$bid, $dev, trim($_POST['name']), $_POST['area'] ?: null, $_POST['delivery_date'] ?: null, $_POST['description'] ?: null]);
        } elseif ($a === 'unit') {
            if (!own_project($bid, (int)$_POST['project_id'])) throw new RuntimeException('Pick a project.');
            q('INSERT INTO units (brokerage_id, project_id, code, type, bedrooms, size_sqm, price_egp, price_date, status) VALUES (?,?,?,?,?,?,?,?,?)',
              [$bid, (int)$_POST['project_id'], trim($_POST['code']), $_POST['type'] ?: 'apartment', $_POST['bedrooms'] !== '' ? (int)$_POST['bedrooms'] : null,
               $_POST['size_sqm'] !== '' ? (float)$_POST['size_sqm'] : null, (int)$_POST['price_egp'], $_POST['price_date'] ?: date('Y-m-d'), $_POST['status']]);
        } elseif ($a === 'unit_update') {
            q('UPDATE units SET price_egp=?, price_date=?, status=? WHERE id=? AND brokerage_id=?',
              [(int)$_POST['price_egp'], $_POST['price_date'] ?: date('Y-m-d'), $_POST['status'], (int)$_POST['id'], $bid]);
        } elseif ($a === 'plan') {
            if (!own_project($bid, (int)$_POST['project_id'])) throw new RuntimeException('Pick a project.');
            q('INSERT INTO payment_plans (brokerage_id, project_id, name, down_payment_pct, years, installment_freq, notes, price_date) VALUES (?,?,?,?,?,?,?,?)',
              [$bid, (int)$_POST['project_id'], trim($_POST['name']), $_POST['down_payment_pct'] !== '' ? (float)$_POST['down_payment_pct'] : null,
               $_POST['years'] !== '' ? (int)$_POST['years'] : null, $_POST['installment_freq'] ?: null, $_POST['notes'] ?: null, $_POST['price_date'] ?: date('Y-m-d')]);
        } elseif ($a === 'del') {
            $tbl = ['developers' => 'developers', 'projects' => 'projects', 'units' => 'units', 'payment_plans' => 'payment_plans'][$_POST['table'] ?? ''] ?? null;
            if ($tbl) q("DELETE FROM $tbl WHERE id=? AND brokerage_id=?", [(int)$_POST['id'], $bid]);
        }
        flash('Saved.');
    } catch (Throwable $e) {
        flash('Error: ' . ($e instanceof PDOException && $e->getCode() === '23000' ? 'duplicate or invalid reference.' : $e->getMessage()), 'err');
    }
    header('Location: catalog.php'); exit;
}

page_head('Catalog');
$devs = rows('SELECT * FROM developers WHERE brokerage_id=? ORDER BY name', [$bid]);
$projs = rows('SELECT p.*, d.name AS dev FROM projects p LEFT JOIN developers d ON d.id=p.developer_id WHERE p.brokerage_id=? ORDER BY p.name', [$bid]);
$del = function (string $t, int $id) { return '<form method="post" style="display:inline" onsubmit="return confirm(\'Delete?\')">' . csrf_field() . '<input type="hidden" name="action" value="del"><input type="hidden" name="table" value="' . $t . '"><input type="hidden" name="id" value="' . $id . '"><button>x</button></form>'; };
$projOpts = ''; foreach ($projs as $p) $projOpts .= '<option value="' . (int)$p['id'] . '">' . h($p['name']) . '</option>';
$devOpts = '<option value="">-</option>'; foreach ($devs as $d) $devOpts .= '<option value="' . (int)$d['id'] . '">' . h($d['name']) . '</option>';

echo '<h2>Developers</h2><table><tr><th>Name</th><th>Notes</th><th></th></tr>';
foreach ($devs as $d) echo '<tr><td>' . h($d['name']) . '</td><td>' . h($d['notes']) . '</td><td>' . $del('developers', (int)$d['id']) . '</td></tr>';
echo '</table><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="dev">Name <input name="name" required> Notes <input name="notes"> <button>Add developer</button></form>';

echo '<h2>Projects</h2><table><tr><th>Name</th><th>Developer</th><th>Area</th><th>Delivery</th><th></th></tr>';
foreach ($projs as $p) echo '<tr><td>' . h($p['name']) . '</td><td>' . h($p['dev']) . '</td><td>' . h($p['area']) . '</td><td>' . h($p['delivery_date']) . '</td><td>' . $del('projects', (int)$p['id']) . '</td></tr>';
echo '</table><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="proj">Name <input name="name" required> Developer <select name="developer_id">' . $devOpts . '</select> Area <input name="area"> Delivery <input name="delivery_date" placeholder="2029 Q4"> <br>Description <input name="description" size="60"> <button>Add project</button></form>';

echo '<h2>Units</h2>';
$units = rows('SELECT u.*, p.name AS project FROM units u JOIN projects p ON p.id=u.project_id AND p.brokerage_id=u.brokerage_id WHERE u.brokerage_id=? ORDER BY p.name, u.code LIMIT 500', [$bid]);
echo '<table><tr><th>Project</th><th>Code</th><th>Type</th><th>Bd</th><th>Sqm</th><th>Price EGP</th><th>Price date</th><th>Status</th><th></th></tr>';
foreach ($units as $u) {
    $f = 'uf' . (int)$u['id'];
    echo '<tr><td>' . h($u['project']) . '</td><td>' . h($u['code']) . '</td><td>' . h($u['type']) . '</td><td>' . h($u['bedrooms']) . '</td><td>' . h($u['size_sqm']) . '</td>
    <td><input form="' . $f . '" name="price_egp" value="' . (int)$u['price_egp'] . '" size="12"></td><td><input form="' . $f . '" name="price_date" value="' . h($u['price_date']) . '" size="10"></td>
    <td><select form="' . $f . '" name="status">';
    foreach (['available', 'reserved', 'sold'] as $s2) echo '<option' . ($u['status'] === $s2 ? ' selected' : '') . '>' . $s2 . '</option>';
    echo '</select></td><td><form id="' . $f . '" method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="unit_update"><input type="hidden" name="id" value="' . (int)$u['id'] . '"><button>Save</button></form> ' . $del('units', (int)$u['id']) . '</td></tr>';
}
echo '</table><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="unit">Project <select name="project_id">' . $projOpts . '</select> Code <input name="code" size="8" required>
Type <input name="type" value="apartment" size="9"> Bedrooms <input name="bedrooms" size="3"> Sqm <input name="size_sqm" size="5"> Price EGP <input name="price_egp" size="11" required>
Price date <input name="price_date" value="' . date('Y-m-d') . '" size="10"> <select name="status"><option>available</option><option>reserved</option><option>sold</option></select> <button>Add unit</button></form>';

echo '<h2>Payment plans</h2>';
$plans = rows('SELECT pp.*, p.name AS project FROM payment_plans pp JOIN projects p ON p.id=pp.project_id AND p.brokerage_id=pp.brokerage_id WHERE pp.brokerage_id=? ORDER BY p.name LIMIT 300', [$bid]);
echo '<table><tr><th>Project</th><th>Plan</th><th>Down %</th><th>Years</th><th>Frequency</th><th>Notes</th><th>As of</th><th></th></tr>';
foreach ($plans as $pl) echo '<tr><td>' . h($pl['project']) . '</td><td>' . h($pl['name']) . '</td><td>' . h($pl['down_payment_pct']) . '</td><td>' . h($pl['years']) . '</td><td>' . h($pl['installment_freq']) . '</td><td>' . h($pl['notes']) . '</td><td>' . h($pl['price_date']) . '</td><td>' . $del('payment_plans', (int)$pl['id']) . '</td></tr>';
echo '</table><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="plan">Project <select name="project_id">' . $projOpts . '</select> Name <input name="name" required>
Down % <input name="down_payment_pct" size="4"> Years <input name="years" size="3"> Frequency <input name="installment_freq" placeholder="quarterly" size="9"> Notes <input name="notes"> As of <input name="price_date" value="' . date('Y-m-d') . '" size="10"> <button>Add plan</button></form>';
page_foot();
