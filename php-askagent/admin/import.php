<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner', 'manager']);
$b = need_brokerage();
$bid = (int)$b['id'];

$specs = [
    'catalog'    => ['cols' => ['developer', 'project', 'area', 'delivery_date', 'code', 'type', 'bedrooms', 'size_sqm', 'price_egp', 'price_date', 'status'], 'req' => ['developer', 'project', 'code', 'price_egp', 'price_date'], 'sample' => ["Mountain View,iCity Central,New Cairo,2030,A-101,apartment,2,120,6500000," . date('Y-m-d') . ",available"]],
    'developers' => ['cols' => ['name', 'notes'], 'req' => ['name'], 'sample' => ["Palm Hills,Premium developer", "Emaar Misr,"]],
    'projects'   => ['cols' => ['developer', 'name', 'area', 'delivery_date', 'description'], 'req' => ['name'], 'sample' => ["Palm Hills,Badya,6 October,2029,Mixed-use compound"]],
    'units'      => ['cols' => ['project', 'code', 'type', 'bedrooms', 'size_sqm', 'price_egp', 'price_date', 'status'], 'req' => ['project', 'code', 'price_egp', 'price_date'], 'sample' => ["Badya,A-101,apartment,2,120,6500000," . date('Y-m-d') . ",available"]],
    'plans'      => ['cols' => ['project', 'name', 'down_payment_pct', 'years', 'installment_freq', 'notes', 'price_date'], 'req' => ['project', 'name', 'price_date'], 'sample' => ["Badya,10% down 8 years,10,8,quarterly,, " . date('Y-m-d')]],
];
if (isset($_GET['template']) && isset($specs[$_GET['template']])) {
    $t = $_GET['template'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="template_' . $t . '.csv"');
    echo "\xEF\xBB\xBF" . implode(',', $specs[$t]['cols']) . "\n" . implode("\n", $specs[$t]['sample']) . "\n";
    exit;
}
function lookup_project(int $bid, string $name): ?int {
    $r = row('SELECT id FROM projects WHERE brokerage_id=? AND name=?', [$bid, $name]);
    return $r ? (int)$r['id'] : null;
}
function valid_date(string $d): bool { $x = DateTime::createFromFormat('Y-m-d', $d); return $x && $x->format('Y-m-d') === $d; }

$report = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $type = post('type');
    if (!isset($specs[$type])) { set_flash('Pick a type.', 'err'); header('Location: import.php'); exit; }
    $spec = $specs[$type];
    $errors = []; $ok = 0;
    $fh = isset($_FILES['file']) && is_uploaded_file($_FILES['file']['tmp_name']) ? fopen($_FILES['file']['tmp_name'], 'r') : false;
    if (!$fh) { set_flash('No file uploaded.', 'err'); header('Location: import.php'); exit; }
    $first = fgets($fh); rewind($fh);
    if (strncmp((string)$first, "\xEF\xBB\xBF", 3) === 0) fread($fh, 3);
    $header = fgetcsv($fh);
    $header = array_map(fn($c) => strtolower(trim((string)$c)), $header ?: []);
    $missing = array_diff($spec['req'], $header);
    if ($missing) $errors[] = 'Header is missing columns: ' . implode(', ', $missing);
    else {
        db()->beginTransaction();
        try {
            $line = 1;
            while (($r = fgetcsv($fh)) !== false) {
                $line++;
                if (count($r) === 1 && trim((string)$r[0]) === '') continue;
                $d = [];
                foreach ($header as $i => $col) $d[$col] = trim((string)($r[$i] ?? ''));
                foreach ($spec['req'] as $c) if (($d[$c] ?? '') === '') $errors[] = "Line $line: '$c' is required.";
                if (count($errors) > 100) break;
                $n = count($errors);
                $project = null;
                if ($type !== 'catalog' && in_array('project', $spec['cols'], true) && ($d['project'] ?? '') !== '') {
                    $project = lookup_project($bid, $d['project']);
                    if (!$project) $errors[] = "Line $line: project '" . $d['project'] . "' not found. Import projects first.";
                }
                if ($type === 'units' || $type === 'catalog') {
                    if (!ctype_digit($d['price_egp'] ?? '')) $errors[] = "Line $line: price_egp must be a whole number (no commas).";
                    if (!valid_date($d['price_date'] ?? '')) $errors[] = "Line $line: price_date must be YYYY-MM-DD.";
                    if (($d['status'] ?? '') !== '' && !in_array($d['status'], ['available', 'reserved', 'sold'], true)) $errors[] = "Line $line: status must be available, reserved or sold.";
                }
                if ($type === 'plans' && !valid_date($d['price_date'] ?? '')) $errors[] = "Line $line: price_date must be YYYY-MM-DD.";
                if (count($errors) > $n) continue;
                if ($type === 'catalog') {
                    q('INSERT INTO developers (brokerage_id, name) VALUES (?,?) ON DUPLICATE KEY UPDATE name=name', [$bid, $d['developer']]);
                    $devId = (int)val('SELECT id FROM developers WHERE brokerage_id=? AND name=?', [$bid, $d['developer']]);
                    q('INSERT INTO projects (brokerage_id, developer_id, name, area, delivery_date) VALUES (?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE developer_id=VALUES(developer_id), area=COALESCE(VALUES(area), area), delivery_date=COALESCE(VALUES(delivery_date), delivery_date)',
                      [$bid, $devId, $d['project'], ($d['area'] ?? '') ?: null, ($d['delivery_date'] ?? '') ?: null]);
                    $project = lookup_project($bid, $d['project']);
                    $type = 'units';
                    $isCat = true;
                }
                if ($type === 'developers') {
                    q('INSERT INTO developers (brokerage_id, name, notes) VALUES (?,?,?) ON DUPLICATE KEY UPDATE notes=VALUES(notes)', [$bid, $d['name'], ($d['notes'] ?? '') ?: null]);
                } elseif ($type === 'projects') {
                    $dev = null;
                    if (($d['developer'] ?? '') !== '') {
                        $x = row('SELECT id FROM developers WHERE brokerage_id=? AND name=?', [$bid, $d['developer']]);
                        if (!$x) { $errors[] = "Line $line: developer '" . $d['developer'] . "' not found. Import developers first."; continue; }
                        $dev = (int)$x['id'];
                    }
                    q('INSERT INTO projects (brokerage_id, developer_id, name, area, delivery_date, description) VALUES (?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE developer_id=VALUES(developer_id), area=VALUES(area), delivery_date=VALUES(delivery_date), description=VALUES(description)',
                      [$bid, $dev, $d['name'], ($d['area'] ?? '') ?: null, ($d['delivery_date'] ?? '') ?: null, ($d['description'] ?? '') ?: null]);
                } elseif ($type === 'units') {
                    q('INSERT INTO units (brokerage_id, project_id, code, type, bedrooms, size_sqm, price_egp, price_date, status) VALUES (?,?,?,?,?,?,?,?,?)
                       ON DUPLICATE KEY UPDATE type=VALUES(type), bedrooms=VALUES(bedrooms), size_sqm=VALUES(size_sqm), price_egp=VALUES(price_egp), price_date=VALUES(price_date), status=VALUES(status)',
                      [$bid, $project, $d['code'], ($d['type'] ?? '') ?: 'apartment', ($d['bedrooms'] ?? '') !== '' ? (int)$d['bedrooms'] : null,
                       ($d['size_sqm'] ?? '') !== '' ? (float)$d['size_sqm'] : null, (int)$d['price_egp'], $d['price_date'], ($d['status'] ?? '') ?: 'available']);
                } else {
                    q('INSERT INTO payment_plans (brokerage_id, project_id, name, down_payment_pct, years, installment_freq, notes, price_date) VALUES (?,?,?,?,?,?,?,?)',
                      [$bid, $project, $d['name'], ($d['down_payment_pct'] ?? '') !== '' ? (float)$d['down_payment_pct'] : null, ($d['years'] ?? '') !== '' ? (int)$d['years'] : null,
                       ($d['installment_freq'] ?? '') ?: null, ($d['notes'] ?? '') ?: null, $d['price_date']]);
                }
                if (!empty($isCat)) { $type = 'catalog'; $isCat = false; }
                $ok++;
            }
            if ($errors) db()->rollBack(); else db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $errors[] = 'Database error: ' . $e->getMessage();
        }
    }
    fclose($fh);
    if ($errors) set_flash("Nothing was imported (all-or-nothing). Fix these and upload again:\n" . implode("\n", array_slice($errors, 0, 60)), 'err');
    else { set_flash("Imported $ok rows into $type."); activity($bid, null, (int)admin_user()['id'], 'import', "Imported $ok $type rows"); }
    header('Location: import.php'); exit;
}

ui_head(t('import_csv'), ['subtitle' => $b['name'], 'actions' => '<a class="btn btn-ghost" href="catalog.php">' . icon('catalog', 15) . ' ' . h(t('catalog')) . '</a>']);
?>
<div class="grid" style="grid-template-columns:minmax(0,1.2fr) minmax(0,1fr)">
  <div class="card">
    <div class="card-head"><h2><?= h(t('import_csv')) ?></h2></div>
    <div class="card-body">
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="field"><label>What are you importing?</label>
          <select class="select" name="type">
            <?php foreach ($specs as $t => $s): ?><option value="<?= h($t) ?>"><?= h($t) ?></option><?php endforeach; ?>
          </select></div>
        <div class="drop" id="drop" style="margin-bottom:14px">
          <?= icon('upload', 24) ?>
          <p style="margin:8px 0 4px"><label class="link" for="file" style="cursor:pointer">Choose a CSV file</label> or drop it here</p>
          <p class="muted" style="font-size:12px" id="file-label" data-empty="UTF-8, header row, comma separated"></p>
          <input id="file" type="file" name="file" accept=".csv,text/csv" required style="display:none" data-file-label="file-label">
        </div>
        <button class="btn btn-primary btn-block"><?= h(t('import_csv')) ?></button>
      </form>
      <p class="hint muted" style="margin-top:12px">One-file option: choose <b>catalog</b> and upload one CSV with developer, project and unit on every row: developers and projects are created for you. Or order matters: developers → projects → units → plans. All-or-nothing: one bad line cancels the whole file. Re-importing a unit code or project name updates it.</p>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2>Columns</h2></div>
    <div class="card-body">
      <table class="table">
        <thead><tr><th>Type</th><th>Columns</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($specs as $t => $s): ?>
          <tr><td><b><?= h($t) ?></b></td>
            <td style="font-size:12.5px"><?= h(implode(', ', $s['cols'])) ?><div class="muted">required: <?= h(implode(', ', $s['req'])) ?></div></td>
            <td><a class="btn btn-sm btn-ghost" href="?template=<?= h($t) ?>"><?= icon('download', 13) ?></a></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="hint muted" style="margin-top:10px">Prices and availability come only from these tables. Keep <b>price_date</b> current: older than <?= (int)cfg('stale_after_hours', 48) ?>h is flagged to the assistant as stale.</p>
    </div>
  </div>
</div>

<?php ui_foot(['csrf' => csrf()]); ?>
