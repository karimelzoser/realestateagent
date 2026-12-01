<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/pipeline.php';
admin_boot();
if (!admin_exists()) { header('Location: install.php'); exit; }
require_login();
require_role(['owner', 'manager']);
$b = need_brokerage();
$bid = (int)$b['id'];
if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="template_leads.csv"');
    echo "\xEF\xBB\xBFphone,name,email,project,message,source,consent_source\n201001234567,Example Name,,Project name,Asked about 3 bedrooms,csv,\n";
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $fh = isset($_FILES['file']) && is_uploaded_file($_FILES['file']['tmp_name']) && (int)$_FILES['file']['size'] <= 3000000 ? fopen($_FILES['file']['tmp_name'], 'r') : false;
    if (!$fh) { set_flash('Upload a CSV file under 3 MB.', 'err'); header('Location: lead_import.php'); exit; }
    $first = (string)fgets($fh); rewind($fh);
    if (strncmp($first, "\xEF\xBB\xBF", 3) === 0) fread($fh, 3);
    $header = array_map(fn($c) => strtolower(trim((string)$c)), fgetcsv($fh) ?: []);
    if (!in_array('phone', $header, true)) { set_flash('The first row must have a "phone" column.', 'err'); header('Location: lead_import.php'); exit; }
    $made = 0; $existing = 0; $bad = []; $line = 1;
    while (($r = fgetcsv($fh)) !== false) {
        $line++;
        if (count($r) === 1 && trim((string)$r[0]) === '') continue;
        $d = [];
        foreach ($header as $i => $col) $d[$col] = trim((string)($r[$i] ?? ''));
        $phone = normalize_phone($d['phone'] ?? '');
        if (strlen($phone) < 8 || strlen($phone) > 15) { $bad[] = "Line $line: invalid phone"; continue; }
        $had = (bool)row('SELECT id FROM leads WHERE brokerage_id=? AND phone=?', [$bid, $phone]);
        // saved only: no conversation, no message, no consent record is invented
        $lead = find_or_create_lead($bid, $phone, ($d['name'] ?? '') ?: null, ($d['consent_source'] ?? '') ?: null, 'import');
        if (!empty($d['email'])) apply_lead_updates($bid, (int)$lead['id'], ['email' => $d['email']]);
        $bits = [];
        if (!empty($d['project'])) $bits[] = 'Interested in: ' . mb_substr($d['project'], 0, 200);
        if (!empty($d['message'])) $bits[] = mb_substr($d['message'], 0, 300);
        if ($bits && !$had) apply_lead_updates($bid, (int)$lead['id'], ['notes' => implode(' | ', $bits)]);
        $had ? $existing++ : $made++;
    }
    fclose($fh);
    activity($bid, null, (int)admin_user()['id'], 'import', "Imported leads: $made new, $existing already existed");
    set_flash("Leads imported: $made new, $existing already existed (not changed), " . count($bad) . ' skipped. Nobody was messaged.' . ($bad ? "\n" . implode("\n", array_slice($bad, 0, 20)) : ''));
    header('Location: lead_import.php'); exit;
}
ui_head('Import leads', ['subtitle' => $b['name'], 'actions' => '<a class="btn btn-ghost" href="leads.php">' . h(t('leads')) . '</a>']);
?>
<div class="card" style="max-width:720px">
  <div class="card-head"><h2>Import leads from CSV</h2></div>
  <div class="card-body">
    <form method="post" enctype="multipart/form-data"><?= csrf_field() ?>
      <p class="muted" style="margin-top:0">Columns: <code>phone</code> (required), name, email, project, message, source, consent_source. Existing phones are not changed. Imported leads are <b>saved only</b>: no conversation, no message, and no consent is assumed. To message a lead, they write to you first, or send them in through the intake webhook with a consent_source.</p>
      <input type="file" name="file" accept=".csv,text/csv" required class="input">
      <div style="margin-top:12px"><button class="btn btn-primary">Import</button> <a class="btn btn-ghost" href="?template=1">Download template</a></div>
    </form>
  </div>
</div>
<?php ui_foot(['csrf' => csrf()]); ?>
