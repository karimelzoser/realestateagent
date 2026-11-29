<?php
require __DIR__ . '/../lib/admin.php';
require_login();
$b = need_brokerage(); $bid = (int)$b['id'];

$specs = [
  'developers' => ['cols' => ['name', 'notes'], 'req' => ['name'], 'sample' => ["Palm Hills,Premium developer", "Emaar Misr,"]],
  'projects'   => ['cols' => ['developer', 'name', 'area', 'delivery_date', 'description'], 'req' => ['name'], 'sample' => ["Palm Hills,Badya,6 October,2029,Mixed-use compound"]],
  'units'      => ['cols' => ['project', 'code', 'type', 'bedrooms', 'size_sqm', 'price_egp', 'price_date', 'status'], 'req' => ['project', 'code', 'price_egp', 'price_date'], 'sample' => ["Badya,A-101,apartment,2,120,6500000,2026-11-29,available"]],
  'plans'      => ['cols' => ['project', 'name', 'down_payment_pct', 'years', 'installment_freq', 'notes', 'price_date'], 'req' => ['project', 'name', 'price_date'], 'sample' => ["Badya,10% down 8 years,10,8,quarterly,,2026-11-29"]],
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
    $type = $_POST['type'] ?? '';
    if (!isset($specs[$type])) { flash('Pick a type.', 'err'); header('Location: import.php'); exit; }
    $spec = $specs[$type];
    $errors = []; $ok = 0;
    $fh = isset($_FILES['file']) && is_uploaded_file($_FILES['file']['tmp_name']) ? fopen($_FILES['file']['tmp_name'], 'r') : false;
    if (!$fh) { flash('No file uploaded.', 'err'); header('Location: import.php'); exit; }
    $first = fgets($fh); rewind($fh);
    if (strncmp((string)$first, "\xEF\xBB\xBF", 3) === 0) fread($fh, 3);
    $header = fgetcsv($fh);
    $header = array_map(fn($c) => strtolower(trim((string)$c)), $header ?: []);
    $missing = array_diff($spec['req'], $header);
    if ($missing) { $errors[] = 'Header is missing columns: ' . implode(', ', $missing); }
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
                if (in_array('project', $spec['cols'], true)) {
                    $project = lookup_project($bid, $d['project'] ?? '');
                    if (!$project && ($d['project'] ?? '') !== '') $errors[] = "Line $line: project '" . $d['project'] . "' not found. Import projects first.";
                }
                if ($type === 'units') {
                    if (!ctype_digit($d['price_egp'] ?? '')) $errors[] = "Line $line: price_egp must be a whole number (no commas).";
                    if (!valid_date($d['price_date'] ?? '')) $errors[] = "Line $line: price_date must be YYYY-MM-DD.";
                    if (($d['status'] ?? '') !== '' && !in_array($d['status'], ['available', 'reserved', 'sold'], true)) $errors[] = "Line $line: status must be available, reserved or sold.";
                }
                if ($type === 'plans' && !valid_date($d['price_date'] ?? '')) $errors[] = "Line $line: price_date must be YYYY-MM-DD.";
                if (count($errors) > $n) continue;
                if ($type === 'developers') {
                    q('INSERT INTO developers (brokerage_id, name, notes) VALUES (?,?,?) ON DUPLICATE KEY UPDATE notes=VALUES(notes)', [$bid, $d['name'], $d['notes'] ?? null ?: null]);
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
                $ok++;
            }
            if ($errors) { db()->rollBack(); } else { db()->commit(); }
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            $errors[] = 'Database error: ' . $e->getMessage();
        }
    }
    fclose($fh);
    $report = $errors ? ['err', "Nothing was imported (all-or-nothing). Fix these and upload again:\n" . implode("\n", array_slice($errors, 0, 100))]
                      : ['ok', "Imported $ok rows into $type."];
}

page_head('CSV import');
echo '<h2>CSV import</h2>';
if ($report) echo '<div class="flash ' . $report[0] . '">' . nl2br(h($report[1])) . '</div>';
echo '<p>Order: developers, projects, units, plans. All-or-nothing: any bad line cancels the whole file. UTF-8 CSV, header row required. Re-importing a unit code or project name updates it.</p><table><tr><th>Type</th><th>Columns</th><th>Template</th></tr>';
foreach ($specs as $t => $s) echo '<tr><td>' . $t . '</td><td>' . h(implode(', ', $s['cols'])) . '<br><span class="muted">required: ' . h(implode(', ', $s['req'])) . '</span></td><td><a href="?template=' . $t . '">download</a></td></tr>';
echo '</table><form method="post" enctype="multipart/form-data">' . csrf_field() . '<select name="type">';
foreach ($specs as $t => $s) echo '<option>' . $t . '</option>';
echo '</select> <input type="file" name="file" accept=".csv" required> <button>Import</button></form>';
page_foot();
