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
$tab = get('tab', 'units');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    if ($a === 'developer') {
        $name = post('name');
        if ($name !== '') q('INSERT INTO developers (brokerage_id, name, notes) VALUES (?,?,?) ON DUPLICATE KEY UPDATE notes=VALUES(notes)', [$bid, mb_substr($name, 0, 190), post('notes') ?: null]);
        set_flash(t('saved'));
    } elseif ($a === 'project') {
        $id = (int)post('id');
        $dev = (int)post('developer_id') ?: null;
        if ($dev && !val('SELECT 1 FROM developers WHERE id=? AND brokerage_id=?', [$dev, $bid])) $dev = null;
        $data = [mb_substr(post('name'), 0, 190), post('area') ?: null, post('delivery_date') ?: null, post('description') ?: null, post('location_url') ?: null, post('brochure_url') ?: null];
        if (post('name') !== '') {
            if ($id && val('SELECT 1 FROM projects WHERE id=? AND brokerage_id=?', [$id, $bid])) {
                q('UPDATE projects SET name=?, area=?, delivery_date=?, description=?, location_url=?, brochure_url=?, developer_id=? WHERE id=? AND brokerage_id=?',
                  array_merge($data, [$dev, $id, $bid]));
            } else {
                q('INSERT INTO projects (brokerage_id, developer_id, name, area, delivery_date, description, location_url, brochure_url) VALUES (?,?,?,?,?,?,?,?)',
                  array_merge([$bid, $dev], $data));
            }
            set_flash(t('saved'));
        }
    } elseif ($a === 'unit') {
        $id = (int)post('id');
        $pid = (int)post('project_id');
        if (!val('SELECT 1 FROM projects WHERE id=? AND brokerage_id=?', [$pid, $bid])) { set_flash('Pick a project of this brokerage.', 'err'); header('Location: catalog.php?tab=units'); exit; }
        $price = (int)preg_replace('/\D/', '', post('price_egp'));
        $date = post('price_date') ?: date('Y-m-d');
        if ($price <= 0) { set_flash('Price is required.', 'err'); header('Location: catalog.php?tab=units'); exit; }
        $vals = [mb_substr(post('code'), 0, 80), post('type') ?: 'apartment', post('bedrooms') !== '' ? (int)post('bedrooms') : null,
                 post('size_sqm') !== '' ? (float)post('size_sqm') : null, $price, $date, in_array(post('status'), ['available', 'reserved', 'sold'], true) ? post('status') : 'available'];
        if ($id && val('SELECT 1 FROM units WHERE id=? AND brokerage_id=?', [$id, $bid])) {
            q('UPDATE units SET code=?, type=?, bedrooms=?, size_sqm=?, price_egp=?, price_date=?, status=?, project_id=? WHERE id=? AND brokerage_id=?', array_merge($vals, [$pid, $id, $bid]));
        } else {
            q('INSERT INTO units (brokerage_id, project_id, code, type, bedrooms, size_sqm, price_egp, price_date, status) VALUES (?,?,?,?,?,?,?,?,?)
               ON DUPLICATE KEY UPDATE type=VALUES(type), bedrooms=VALUES(bedrooms), size_sqm=VALUES(size_sqm), price_egp=VALUES(price_egp), price_date=VALUES(price_date), status=VALUES(status)',
              array_merge([$bid, $pid], $vals));
        }
        activity($bid, null, (int)$me['id'], 'catalog', 'Unit ' . post('code') . ' saved');
        set_flash(t('saved'));
    } elseif ($a === 'plan') {
        $pid = (int)post('project_id');
        if (val('SELECT 1 FROM projects WHERE id=? AND brokerage_id=?', [$pid, $bid])) {
            q('INSERT INTO payment_plans (brokerage_id, project_id, name, down_payment_pct, years, installment_freq, notes, price_date) VALUES (?,?,?,?,?,?,?,?)',
              [$bid, $pid, mb_substr(post('name') ?: 'Plan', 0, 190), post('down_payment_pct') !== '' ? (float)post('down_payment_pct') : null,
               post('years') !== '' ? (int)post('years') : null, post('installment_freq') ?: null, post('notes') ?: null, post('price_date') ?: date('Y-m-d')]);
            set_flash(t('saved'));
        }
    } elseif ($a === 'del') {
        $table = post('table');
        $id = (int)post('id');
        $map = ['units' => 'units', 'projects' => 'projects', 'developers' => 'developers', 'plans' => 'payment_plans'];
        if (isset($map[$table])) {
            q('DELETE FROM ' . $map[$table] . ' WHERE id=? AND brokerage_id=?', [$id, $bid]);
            set_flash(t('deleted'));
        }
    }
    header('Location: catalog.php?tab=' . urlencode($tab)); exit;
}

$projects = rows('SELECT p.*, d.name AS developer FROM projects p LEFT JOIN developers d ON d.id=p.developer_id WHERE p.brokerage_id=? ORDER BY p.name', [$bid]);
$devs = rows('SELECT * FROM developers WHERE brokerage_id=? ORDER BY name', [$bid]);
$editUnit = (int)get('edit') ? row('SELECT * FROM units WHERE id=? AND brokerage_id=?', [(int)get('edit'), $bid]) : null;
$editProj = (int)get('edit_project') ? row('SELECT * FROM projects WHERE id=? AND brokerage_id=?', [(int)get('edit_project'), $bid]) : null;
$units = rows('SELECT u.*, p.name AS project FROM units u JOIN projects p ON p.id=u.project_id WHERE u.brokerage_id=? ORDER BY u.price_egp LIMIT 500', [$bid]);
$plans = rows('SELECT pp.*, p.name AS project FROM payment_plans pp JOIN projects p ON p.id=pp.project_id WHERE pp.brokerage_id=? ORDER BY p.name, pp.id', [$bid]);

ui_head(t('catalog'), ['subtitle' => count($units) . ' ' . t('units') . ' · ' . count($projects) . ' ' . t('projects'),
    'actions' => '<a class="btn btn-primary" href="import.php">' . icon('upload', 15) . ' ' . h(t('import_csv')) . '</a>']);
?>
<div class="tabs">
  <?php foreach (['units' => t('units'), 'projects' => t('projects'), 'developers' => t('developers'), 'plans' => t('plans')] as $k => $lbl): ?>
    <a href="?tab=<?= h($k) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= h($lbl) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'units'): ?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 330px">
  <div class="card">
    <div class="card-head"><h2><?= h(t('units')) ?></h2><span class="muted"><?= count($units) ?></span></div>
    <?php if (!$units): ?><div class="card-body"><?= empty_state('no_units', 'no_units_hint', 'catalog', '<a class="btn btn-primary btn-sm" href="import.php">' . h(t('import_csv')) . '</a>') ?></div>
    <?php else: ?>
    <div style="overflow:auto;max-height:64vh">
      <table class="table">
        <thead><tr><th><?= h(t('code')) ?></th><th><?= h(t('project')) ?></th><th><?= h(t('unit_type')) ?></th><th><?= h(t('size')) ?></th><th class="num"><?= h(t('price')) ?></th><th><?= h(t('price_as_of')) ?></th><th><?= h(t('status')) ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($units as $u): ?>
          <tr>
            <td><b><?= h($u['code']) ?></b></td>
            <td><?= h($u['project']) ?></td>
            <td><?= h($u['type']) ?><?= $u['bedrooms'] ? ' · ' . (int)$u['bedrooms'] . 'BR' : '' ?></td>
            <td><?= $u['size_sqm'] ? h($u['size_sqm']) . ' m²' : '—' ?></td>
            <td class="num"><?= number_format((float)$u['price_egp']) ?></td>
            <td class="nowrap"><?= h($u['price_date']) ?><?= is_stale((string)$u['price_date']) ? ' ' . badge(t('stale'), 'warn') : '' ?></td>
            <td><?= badge($u['status'], $u['status'] === 'available' ? 'ok' : ($u['status'] === 'sold' ? 'neutral' : 'warn')) ?></td>
            <td class="nowrap"><a class="btn btn-sm btn-ghost" href="?tab=units&edit=<?= (int)$u['id'] ?>"><?= icon('edit', 13) ?></a>
              <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="table" value="units"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                <button class="btn btn-sm btn-ghost" data-confirm="<?= h(t('confirm_delete')) ?>"><?= icon('trash', 13) ?></button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
  <form class="card" method="post">
    <div class="card-head"><h2><?= h($editUnit ? t('edit') : t('add_unit')) ?></h2></div>
    <div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="unit"><input type="hidden" name="id" value="<?= (int)($editUnit['id'] ?? 0) ?>">
      <div class="field"><label><?= h(t('project')) ?></label><select class="select" name="project_id" required>
        <?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>"<?= sel((string)($editUnit['project_id'] ?? ''), (string)$p['id']) ?>><?= h($p['name']) ?></option><?php endforeach; ?>
      </select></div>
      <div class="field"><label><?= h(t('code')) ?></label><input class="input" name="code" required value="<?= h($editUnit['code'] ?? '') ?>"></div>
      <div class="field"><label><?= h(t('unit_type')) ?></label><input class="input" name="type" value="<?= h($editUnit['type'] ?? 'apartment') ?>"></div>
      <div class="row" style="gap:8px">
        <div class="field" style="flex:1"><label><?= h(t('bedrooms')) ?></label><input class="input" name="bedrooms" inputmode="numeric" value="<?= h($editUnit['bedrooms'] ?? '') ?>"></div>
        <div class="field" style="flex:1"><label><?= h(t('size')) ?> m²</label><input class="input" name="size_sqm" inputmode="decimal" value="<?= h($editUnit['size_sqm'] ?? '') ?>"></div>
      </div>
      <div class="field"><label><?= h(t('price')) ?> (EGP)</label><input class="input" name="price_egp" inputmode="numeric" required value="<?= h($editUnit['price_egp'] ?? '') ?>"></div>
      <div class="field"><label><?= h(t('price_as_of')) ?></label><input class="input" type="date" name="price_date" value="<?= h($editUnit['price_date'] ?? date('Y-m-d')) ?>"></div>
      <div class="field"><label><?= h(t('status')) ?></label><select class="select" name="status">
        <?php foreach (['available', 'reserved', 'sold'] as $st): ?><option value="<?= h($st) ?>"<?= sel((string)($editUnit['status'] ?? 'available'), $st) ?>><?= h(t($st)) ?></option><?php endforeach; ?>
      </select></div>
      <button class="btn btn-primary btn-block"><?= h(t('save')) ?></button>
      <?php if ($editUnit): ?><a class="btn btn-ghost btn-block" style="margin-top:6px" href="?tab=units"><?= h(t('cancel')) ?></a><?php endif; ?>
    </div>
  </form>
</div>

<?php elseif ($tab === 'projects'): ?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 330px">
  <div class="card">
    <div class="card-head"><h2><?= h(t('projects')) ?></h2></div>
    <table class="table">
      <thead><tr><th><?= h(t('project')) ?></th><th><?= h(t('developer')) ?></th><th><?= h(t('area')) ?></th><th>Delivery</th><th>Links</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($projects as $p): ?>
        <tr><td><b><?= h($p['name']) ?></b></td><td><?= h($p['developer'] ?: '—') ?></td><td><?= h($p['area'] ?: '—') ?></td><td><?= h($p['delivery_date'] ?: '—') ?></td>
          <td class="nowrap"><?= $p['location_url'] ? '<a class="link" href="' . h($p['location_url']) . '" target="_blank" rel="noopener">' . icon('pin', 13) . '</a> ' : '' ?>
            <?= $p['brochure_url'] ? '<a class="link" href="' . h($p['brochure_url']) . '" target="_blank" rel="noopener">' . icon('file', 13) . '</a>' : '' ?></td>
          <td class="nowrap"><a class="btn btn-sm btn-ghost" href="?tab=projects&edit_project=<?= (int)$p['id'] ?>"><?= icon('edit', 13) ?></a>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="table" value="projects"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
              <button class="btn btn-sm btn-ghost" data-confirm="<?= h(t('confirm_delete')) ?>"><?= icon('trash', 13) ?></button></form></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <form class="card" method="post">
    <div class="card-head"><h2><?= h($editProj ? t('edit') : t('add')) ?></h2></div>
    <div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="project"><input type="hidden" name="id" value="<?= (int)($editProj['id'] ?? 0) ?>">
      <div class="field"><label><?= h(t('project')) ?></label><input class="input" name="name" required value="<?= h($editProj['name'] ?? '') ?>"></div>
      <div class="field"><label><?= h(t('developer')) ?></label><select class="select" name="developer_id"><option value="">—</option>
        <?php foreach ($devs as $d): ?><option value="<?= (int)$d['id'] ?>"<?= sel((string)($editProj['developer_id'] ?? ''), (string)$d['id']) ?>><?= h($d['name']) ?></option><?php endforeach; ?>
      </select></div>
      <div class="field"><label><?= h(t('area')) ?></label><input class="input" name="area" value="<?= h($editProj['area'] ?? '') ?>"></div>
      <div class="field"><label>Delivery</label><input class="input" name="delivery_date" value="<?= h($editProj['delivery_date'] ?? '') ?>" placeholder="2029"></div>
      <div class="field"><label>Location link</label><input class="input" name="location_url" value="<?= h($editProj['location_url'] ?? '') ?>" placeholder="https://maps.google.com/..."></div>
      <div class="field"><label>Brochure link</label><input class="input" name="brochure_url" value="<?= h($editProj['brochure_url'] ?? '') ?>" placeholder="https://...pdf"></div>
      <button class="btn btn-primary btn-block"><?= h(t('save')) ?></button>
      <p class="hint muted" style="margin-top:8px">Location and brochure links are what the assistant sends when a lead asks for them.</p>
    </div>
  </form>
</div>

<?php elseif ($tab === 'developers'): ?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 330px">
  <div class="card"><div class="card-head"><h2><?= h(t('developers')) ?></h2></div>
    <table class="table"><thead><tr><th>Name</th><th>Notes</th><th></th></tr></thead><tbody>
    <?php foreach ($devs as $d): ?>
      <tr><td><b><?= h($d['name']) ?></b></td><td class="muted"><?= h($d['notes'] ?: '') ?></td>
        <td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="table" value="developers"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
          <button class="btn btn-sm btn-ghost" data-confirm="<?= h(t('confirm_delete')) ?>"><?= icon('trash', 13) ?></button></form></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  </div>
  <form class="card" method="post"><div class="card-head"><h2><?= h(t('add')) ?></h2></div><div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="developer">
    <div class="field"><label>Name</label><input class="input" name="name" required></div>
    <div class="field"><label>Notes</label><textarea class="textarea" name="notes"></textarea></div>
    <button class="btn btn-primary btn-block"><?= h(t('save')) ?></button>
  </div></form>
</div>

<?php else: ?>
<div class="grid" style="grid-template-columns:minmax(0,1fr) 330px">
  <div class="card"><div class="card-head"><h2><?= h(t('plans')) ?></h2></div>
    <table class="table"><thead><tr><th><?= h(t('project')) ?></th><th>Plan</th><th>Down %</th><th>Years</th><th>Frequency</th><th><?= h(t('price_as_of')) ?></th><th></th></tr></thead><tbody>
    <?php foreach ($plans as $p): ?>
      <tr><td><?= h($p['project']) ?></td><td><?= h($p['name']) ?></td><td><?= h($p['down_payment_pct']) ?></td><td><?= h($p['years']) ?></td><td><?= h($p['installment_freq']) ?></td>
        <td><?= h($p['price_date']) ?><?= is_stale((string)$p['price_date']) ? ' ' . badge(t('stale'), 'warn') : '' ?></td>
        <td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="table" value="plans"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
          <button class="btn btn-sm btn-ghost" data-confirm="<?= h(t('confirm_delete')) ?>"><?= icon('trash', 13) ?></button></form></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  </div>
  <form class="card" method="post"><div class="card-head"><h2><?= h(t('add')) ?></h2></div><div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="plan">
    <div class="field"><label><?= h(t('project')) ?></label><select class="select" name="project_id"><?php foreach ($projects as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Plan name</label><input class="input" name="name" placeholder="10% down, 8 years"></div>
    <div class="row" style="gap:8px"><div class="field" style="flex:1"><label>Down %</label><input class="input" name="down_payment_pct" inputmode="decimal"></div>
      <div class="field" style="flex:1"><label>Years</label><input class="input" name="years" inputmode="numeric"></div></div>
    <div class="field"><label>Frequency</label><input class="input" name="installment_freq" placeholder="quarterly"></div>
    <div class="field"><label><?= h(t('price_as_of')) ?></label><input class="input" type="date" name="price_date" value="<?= date('Y-m-d') ?>"></div>
    <button class="btn btn-primary btn-block"><?= h(t('save')) ?></button>
  </div></form>
</div>
<?php endif; ?>
<?php ui_foot(['csrf' => csrf()]); ?>
