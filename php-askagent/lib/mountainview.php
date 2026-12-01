<?php
declare(strict_types=1);
/**
 * Mountain View iCity starter data: developer, five phases, unit models, payment plans, knowledge files and
 * (optionally) the client list as leads. Called by admin/upgrade.php. Safe to run twice.
 *
 * It never sends anything. Leads are created WITHOUT a conversation, a consent record or a message,
 * so the follow-up job has nothing to act on and nobody is contacted.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/rag.php';

function mv_read_csv(string $file): array {
    $fh = @fopen($file, 'r');
    if (!$fh) throw new RuntimeException('Missing file: ' . basename($file));
    $first = fgets($fh); rewind($fh);
    if (strncmp((string)$first, "\xEF\xBB\xBF", 3) === 0) fread($fh, 3);
    $hdr = array_map(fn($c) => strtolower(trim((string)$c)), fgetcsv($fh) ?: []);
    $out = [];
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) === 1 && trim((string)$r[0]) === '') continue;
        $d = [];
        foreach ($hdr as $i => $c) $d[$c] = trim((string)($r[$i] ?? ''));
        $out[] = $d;
    }
    fclose($fh);
    return $out;
}

/** @return array<int,array{0:string,1:bool,2:string}> steps for the upgrade log */
function mv_seed_all(): array {
    $log = [];
    $dir = ASK_ROOT . '/mountainview';
    if (!is_dir($dir)) return [['Mountain View data', true, 'folder "mountainview" not uploaded, skipped']];
    $b = row('SELECT * FROM brokerages ORDER BY id LIMIT 1');
    if (!$b) return [['Mountain View data', false, 'no brokerage exists yet. Create it in Admin, then open this page again.']];
    $bid = (int)$b['id'];
    $log[] = ['Loading into brokerage', true, '#' . $bid . ' ' . $b['name'] . ' (the first brokerage). Existing data is kept.'];

    try {
        db()->beginTransaction();
        $nd = 0; $np = 0; $nu = 0; $nplan = 0;
        foreach (mv_read_csv($dir . '/01_developers.csv') as $d) {
            q('INSERT INTO developers (brokerage_id, name, notes) VALUES (?,?,?) ON DUPLICATE KEY UPDATE notes=VALUES(notes)', [$bid, $d['name'], $d['notes'] ?: null]);
            $nd++;
        }
        foreach (mv_read_csv($dir . '/02_projects.csv') as $d) {
            $x = row('SELECT id FROM developers WHERE brokerage_id=? AND name=?', [$bid, $d['developer']]);
            if (!$x) throw new RuntimeException("developer '{$d['developer']}' not found");
            q('INSERT INTO projects (brokerage_id, developer_id, name, area, delivery_date, description) VALUES (?,?,?,?,?,?)
               ON DUPLICATE KEY UPDATE developer_id=VALUES(developer_id), area=VALUES(area), delivery_date=VALUES(delivery_date), description=VALUES(description)',
              [$bid, (int)$x['id'], $d['name'], $d['area'] ?: null, $d['delivery_date'] ?: null, $d['description'] ?: null]);
            $np++;
        }
        $projIds = [];
        foreach (mv_read_csv($dir . '/03_units.csv') as $d) {
            $p = row('SELECT id FROM projects WHERE brokerage_id=? AND name=?', [$bid, $d['project']]);
            if (!$p) throw new RuntimeException("project '{$d['project']}' not found");
            $projIds[(int)$p['id']] = true;
            q('INSERT INTO units (brokerage_id, project_id, code, type, bedrooms, size_sqm, price_egp, price_date, status) VALUES (?,?,?,?,?,?,?,?,?)
               ON DUPLICATE KEY UPDATE type=VALUES(type), bedrooms=VALUES(bedrooms), size_sqm=VALUES(size_sqm), price_egp=VALUES(price_egp), price_date=VALUES(price_date), status=VALUES(status)',
              [$bid, (int)$p['id'], $d['code'], $d['type'] ?: 'apartment', $d['bedrooms'] !== '' ? (int)$d['bedrooms'] : null,
               $d['size_sqm'] !== '' ? (float)$d['size_sqm'] : null, (int)$d['price_egp'], $d['price_date'], $d['status'] ?: 'available']);
            $nu++;
        }
        foreach (array_keys($projIds) as $pid) q('DELETE FROM payment_plans WHERE brokerage_id=? AND project_id=?', [$bid, $pid]);   // only Mountain View projects
        foreach (mv_read_csv($dir . '/04_plans.csv') as $d) {
            $p = row('SELECT id FROM projects WHERE brokerage_id=? AND name=?', [$bid, $d['project']]);
            if (!$p) throw new RuntimeException("project '{$d['project']}' not found");
            q('INSERT INTO payment_plans (brokerage_id, project_id, name, down_payment_pct, years, installment_freq, notes, price_date) VALUES (?,?,?,?,?,?,?,?)',
              [$bid, (int)$p['id'], $d['name'], $d['down_payment_pct'] !== '' ? (float)$d['down_payment_pct'] : null, $d['years'] !== '' ? (int)$d['years'] : null,
               $d['installment_freq'] ?: null, $d['notes'] ?: null, $d['price_date']]);
            $nplan++;
        }
        db()->commit();
        activity($bid, null, null, 'import', "Mountain View iCity catalog: $nd developer, $np projects, $nu unit models, $nplan plans");
        $log[] = ['Catalog loaded', true, "$nd developer, $np projects, $nu unit models, $nplan payment plans"];
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        $log[] = ['Catalog loaded', false, $e->getMessage() . ' (nothing was changed)'];
        return $log;
    }

    /* knowledge files */
    try {
        $types = json_decode((string)@file_get_contents($dir . '/kb/_types.json'), true) ?: [];
        $added = 0; $skipped = 0; $chunks = 0; $embedded = 0; $errs = [];
        foreach (glob($dir . '/kb/*.md') ?: [] as $f) {
            $name = basename($f);
            $title = preg_replace('/\.md$/', '', $name);
            if (row('SELECT id FROM kb_docs WHERE brokerage_id=? AND title=?', [$bid, $title])) { $skipped++; continue; }
            try {
                $r = add_document($b, ['title' => $title, 'doc_type' => $types[$name] ?? 'brochure', 'source_name' => $name, 'as_of_date' => '2026-12-01'], (string)file_get_contents($f));
                $added++; $chunks += (int)$r['chunks']; if (!empty($r['embedded'])) $embedded++;
            } catch (Throwable $e) { $errs[] = $name . ': ' . $e->getMessage(); }
        }
        $d = "$added added, $skipped already there, $chunks chunks";
        if ($added && $embedded < $added) $d .= '. Not embedded yet (no OpenAI key saved, or the call failed): add the key in Settings > AI and press Reindex in Knowledge.';
        $log[] = ['Knowledge files', $errs === [], $d . ($errs ? ' - ' . implode(' | ', $errs) : '')];
    } catch (Throwable $e) { $log[] = ['Knowledge files', false, $e->getMessage()]; }

    /* client list -> leads, only if the private file was uploaded */
    $lf = $dir . '/leads.csv';
    if (!is_file($lf)) { $log[] = ['Client list', true, 'leads.csv not in the folder, skipped']; return $log; }
    try {
        ensure_stages($bid);
        $n = 0; $dup = 0;
        foreach (mv_read_csv($lf) as $d) {
            $phone = normalize_phone($d['phone'] ?? '');
            if (strlen($phone) < 8) continue;
            if (row('SELECT id FROM leads WHERE brokerage_id=? AND phone=?', [$bid, $phone])) { $dup++; continue; }
            q('INSERT INTO leads (brokerage_id, phone, name, source, notes, stage_key, status) VALUES (?,?,?,?,?,?,?)',
              [$bid, $phone, mb_substr($d['name'] ?? '', 0, 190) ?: null, 'Client list (printed)', ($d['notes'] ?? '') ?: null, 'new', 'new']);
            $lid = (int)db()->lastInsertId();
            activity($bid, $lid, null, 'lead_created', 'Imported from the client list. Not contacted.');
            $n++;
        }
        $gone = @unlink($lf);   // personal data: do not leave the file on the web server
        $log[] = ['Client list imported as leads', true, "$n leads added, $dup already existed. No conversation, no message and no consent record was created, so nothing is sent to them. "
            . ($gone ? 'leads.csv was deleted from the server.' : 'Delete mountainview/leads.csv from the server yourself (could not delete it).')];
    } catch (Throwable $e) { $log[] = ['Client list imported as leads', false, $e->getMessage()]; }
    return $log;
}
