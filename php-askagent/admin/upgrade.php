<?php
declare(strict_types=1);
/**
 * ASK CRM v3 - one-time upgrade of an existing v2 database (same DB, v3 files already uploaded).
 *
 *   1. Upload this file to  askagent/admin/upgrade.php
 *   2. Open  https://YOURDOMAIN/askagent/admin/upgrade.php
 *   3. Type the setup_key (or cron_key) from your config file, press Upgrade.
 *   4. DELETE this file afterwards.
 *
 * It only adds tables, columns, indexes and rows. It never drops or deletes anything.
 * Safe to run twice.
 */
require_once __DIR__ . '/../lib/bootstrap.php';

$log = [];
function step(string $name, bool $ok, string $detail = ''): void { $GLOBALS['log'][] = [$name, $ok, $detail]; }
function has_table(string $t): bool { return (bool)val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$t], 0); }
function has_col(string $t, string $c): bool { return (bool)val('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$t, $c], 0); }
function has_index(string $t, string $i): bool { return (bool)val('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?', [$t, $i], 0); }

/* ---- v2 secrets were encrypted with a different key derivation ('ask-v1|'), v3 uses 'ask-v3|' ---- */
function v1_dec(?string $blob): ?string {
    if ($blob === null || $blob === '' || strpos($blob, 'v1:') !== 0) return null;
    $raw = base64_decode(substr($blob, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $key = hash('sha256', 'ask-v1|' . (string)cfg('app_key', ''), true);
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}
/** Returns the blob re-encrypted for v3, the blob unchanged if it is already v3, or null if it cannot be read. */
function reencrypt(?string $blob): ?string {
    if ($blob === null || $blob === '') return null;
    if (dec_secret($blob) !== null) return $blob;          // already v3
    $plain = v1_dec($blob);
    if ($plain === null) return null;                       // unreadable (app_key changed?)
    return enc_secret($plain);
}

$gate = [];
foreach (['setup_key', 'cron_key'] as $k) { $v = (string)cfg($k, ''); if (strlen($v) >= 16) $gate[$k] = $v; }
$given = (string)($_POST['key'] ?? '');
$authorized = false;
foreach ($gate as $v) { if ($given !== '' && hash_equals($v, $given)) $authorized = true; }
$ran = false;
$preview = false; $brokerageList = []; $leadsText = null; $targetBid = 0; $leadsNote = '';
$confirmed = $authorized && !empty($_POST['confirm']) && ctype_digit((string)($_POST['brokerage_id'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $authorized && !$confirmed) {
    /* stage 1: the key is right, show which brokerage will receive the data and ask for confirmation */
    try {
        db();
        $brokerageList = rows('SELECT b.id, b.name, (SELECT COUNT(*) FROM leads l WHERE l.brokerage_id=b.id) AS leads_n, (SELECT COUNT(*) FROM units u WHERE u.brokerage_id=b.id) AS units_n FROM brokerages b ORDER BY b.id');
        $preview = true;
    } catch (Throwable $e) { step('Database connection', false, $e->getMessage()); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $confirmed) {
    $ran = true;
    $targetBid = (int)$_POST['brokerage_id'];
    /* the client list is read from PHP's temporary upload into memory only. It is never moved or saved under the web folder. */
    if (!empty($_FILES['leads']) && is_array($_FILES['leads']) && ($_FILES['leads']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string)$_FILES['leads']['tmp_name'])) {
        if ((int)$_FILES['leads']['size'] <= 2000000) $leadsText = (string)file_get_contents($_FILES['leads']['tmp_name']);
        else $leadsNote = 'The client list file is over 2 MB, so it was not imported.';
    }
    try {
        db();
        step('Database connection', true, (string)val('SELECT VERSION()', [], '?'));
    } catch (Throwable $e) {
        step('Database connection', false, $e->getMessage());
        $ran = false;
    }
}
if ($ran) {
    try {
        $installed = (bool)val('SELECT id FROM admins LIMIT 1');
        step('Existing install found', $installed, $installed ? 'an admin account exists' : 'no admin account: this is a fresh install, use admin/install.php instead');
        if ($installed) {
            /* 0. safety copy of the whole database before anything is changed */
            require_once ASK_ROOT . '/lib/backup.php';
            $bkp = backup_run(14);
            step('Backup before upgrade', (bool)$bkp['ok'], $bkp['ok'] ? $bkp['file'] . ' (' . round($bkp['size'] / 1024) . ' KB, kept in the backups folder, download it from Diagnostics > Backups)' : 'backup failed: ' . ($bkp['error'] ?? '') . '. Nothing was changed.');
            if (!$bkp['ok']) $installed = false;
        }
        if ($installed) {
            /* 1. create the v3 tables that do not exist yet (CREATE TABLE IF NOT EXISTS, touches nothing else) */
            $sql = (string)file_get_contents(ASK_ROOT . '/schema.sql');
            $made = 0; $errs = [];
            foreach (preg_split('/;\s*\n/', $sql) ?: [] as $s) {
                $s = trim(preg_replace('/^\s*--.*$/m', '', $s) ?? '');
                if ($s === '') continue;
                try { db()->exec($s); $made++; } catch (Throwable $e) { $errs[] = $e->getMessage(); }
            }
            step('Tables created / verified', $errs === [], $made . ' statements' . ($errs ? ' - errors: ' . implode(' | ', array_slice($errs, 0, 3)) : ''));

            /* 2. columns v3 needs on tables that already existed in v2 */
            $add = [
                'brokerages' => [
                    'tone' => "ENUM('warm','professional','concise') NOT NULL DEFAULT 'warm'",
                    'dialect' => "VARCHAR(20) NOT NULL DEFAULT 'egyptian'",
                    'emoji_level' => 'TINYINT UNSIGNED NOT NULL DEFAULT 1',
                    'reply_speed' => "ENUM('instant','human') NOT NULL DEFAULT 'human'",
                    'max_bubbles' => 'TINYINT UNSIGNED NOT NULL DEFAULT 3',
                    'voice_reply' => 'TINYINT(1) NOT NULL DEFAULT 1',
                    'voice_name' => "VARCHAR(20) NOT NULL DEFAULT 'alloy'",
                    'ack_reaction' => 'TINYINT(1) NOT NULL DEFAULT 1',
                    'followup_enabled' => 'TINYINT(1) NOT NULL DEFAULT 1',
                    'followup_hours' => "VARCHAR(60) NOT NULL DEFAULT '20,72'",
                    'quiet_from' => 'TINYINT UNSIGNED NOT NULL DEFAULT 22',
                    'quiet_to' => 'TINYINT UNSIGNED NOT NULL DEFAULT 9',
                    'brand_color' => "VARCHAR(9) NOT NULL DEFAULT '#0f766e'",
                    'logo_url' => 'VARCHAR(300) NULL',
                    'dispatch_url' => 'VARCHAR(300) NULL',
                    'action_modes' => 'TEXT NULL', 'intake_auto_contact' => 'TINYINT(1) NOT NULL DEFAULT 0', 'routing_mode' => "VARCHAR(12) NOT NULL DEFAULT 'off'", 'routing_last_admin' => 'INT UNSIGNED NULL',
                    'vision_model' => 'VARCHAR(60) NULL', 'stt_model' => 'VARCHAR(60) NULL', 'tts_model' => 'VARCHAR(60) NULL',
                    'tts_provider' => 'VARCHAR(10) NULL', 'gemini_key_enc' => 'TEXT NULL',
                ],
                'ai_runs' => ['source' => "VARCHAR(10) NOT NULL DEFAULT 'live'", 'detail' => 'MEDIUMTEXT NULL'],
                'admins' => [
                    'display_name' => 'VARCHAR(100) NULL', 'email' => 'VARCHAR(190) NULL',
                    'role' => "ENUM('owner','manager','agent') NOT NULL DEFAULT 'owner'",
                    'locale' => "VARCHAR(5) NOT NULL DEFAULT 'en'", 'theme' => "VARCHAR(10) NOT NULL DEFAULT 'light'",
                    'last_login_at' => 'DATETIME NULL',
                ],
                'leads' => [
                    'email' => 'VARCHAR(190) NULL', 'source' => 'VARCHAR(60) NULL',
                    'score' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
                    'stage_key' => "VARCHAR(40) NOT NULL DEFAULT 'new'",
                    'assigned_admin_id' => 'INT UNSIGNED NULL', 'next_action_at' => 'DATETIME NULL',
                    'speed_tracked' => 'TINYINT(1) NOT NULL DEFAULT 0', 'first_reply_secs' => 'INT UNSIGNED NULL',
                    'updated_at' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
                ],
                'messages' => [
                    'conversation_id' => 'INT UNSIGNED NULL', 'sender_admin_id' => 'INT UNSIGNED NULL',
                    'channel' => "ENUM('whatsapp','instagram','messenger') NOT NULL DEFAULT 'whatsapp'",
                    'kind' => "ENUM('text','voice','image','document','video','location','template','reaction','system','sticker','audio') NOT NULL DEFAULT 'text'",
                    'transcript' => 'TEXT NULL', 'caption' => 'TEXT NULL',
                    'media_id' => 'VARCHAR(190) NULL', 'media_mime' => 'VARCHAR(100) NULL', 'media_path' => 'VARCHAR(300) NULL',
                    'template_name' => 'VARCHAR(120) NULL', 'external_id' => 'VARCHAR(190) NULL',
                    'status' => "ENUM('received','queued','sent','delivered','read','failed') NOT NULL DEFAULT 'sent'",
                    'error' => 'VARCHAR(300) NULL', 'meta' => 'TEXT NULL',
                ],
                'projects' => ['location_url' => 'VARCHAR(300) NULL', 'brochure_url' => 'VARCHAR(300) NULL'],
            ];
            $added = []; $failed = [];
            foreach ($add as $table => $cols) {
                if (!has_table($table)) continue;
                foreach ($cols as $name => $def) {
                    if (has_col($table, $name)) continue;
                    try { db()->exec("ALTER TABLE `$table` ADD COLUMN `$name` $def"); $added[] = "$table.$name"; }
                    catch (Throwable $e) { $failed[] = "$table.$name: " . $e->getMessage(); }
                }
            }
            step('Columns added', $failed === [], $added ? count($added) . ' added: ' . implode(', ', $added) : 'none missing' . ($failed ? ' - failed: ' . implode(' | ', $failed) : ''));

            /* 3. the v2 'sender' enum needs the 'system' value */
            try {
                $t = (string)val("SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='messages' AND column_name='sender'", [], '');
                if ($t !== '' && strpos($t, "'system'") === false) {
                    db()->exec("ALTER TABLE `messages` MODIFY COLUMN `sender` ENUM('lead','agent','human','system') NOT NULL");
                    step('messages.sender accepts system', true, $t . ' -> with system');
                } else {
                    step('messages.sender accepts system', true, 'already fine');
                }
            } catch (Throwable $e) { step('messages.sender accepts system', false, $e->getMessage()); }

            /* 4. indexes v3 queries rely on */
            $idx = [
                ['messages', 'idx_conv', 'ALTER TABLE `messages` ADD KEY `idx_conv` (`brokerage_id`,`conversation_id`,`id`)'],
                ['messages', 'uq_ext', 'ALTER TABLE `messages` ADD UNIQUE KEY `uq_ext` (`brokerage_id`,`external_id`)'],
                ['leads', 'idx_stage', 'ALTER TABLE `leads` ADD KEY `idx_stage` (`brokerage_id`,`stage_key`)'],
                ['leads', 'idx_assign', 'ALTER TABLE `leads` ADD KEY `idx_assign` (`brokerage_id`,`assigned_admin_id`)'],
            ];
            $idxs = []; $ierr = [];
            foreach ($idx as [$tbl, $name, $sql]) {
                if (!has_table($tbl) || has_index($tbl, $name)) continue;
                try { db()->exec($sql); $idxs[] = "$tbl.$name"; } catch (Throwable $e) { $ierr[] = "$tbl.$name: " . $e->getMessage(); }
            }
            step('Indexes added', $ierr === [], $idxs ? implode(', ', $idxs) : 'none missing' . ($ierr ? ' - failed: ' . implode(' | ', $ierr) : ''));

            /* 5. old WhatsApp message ids become external_id (used for de-duplication) */
            try {
                $n = 0;
                if (has_col('messages', 'wa_message_id')) {
                    q('UPDATE messages SET external_id = wa_message_id WHERE (external_id IS NULL OR external_id = "") AND wa_message_id IS NOT NULL AND wa_message_id <> ""');
                    $n = (int)val('SELECT COUNT(*) FROM messages WHERE external_id IS NOT NULL AND external_id <> ""', [], 0);
                }
                step('Old message ids copied to external_id', true, $n . ' messages now carry their WhatsApp id');
            } catch (Throwable $e) { step('Old message ids copied to external_id', false, $e->getMessage()); }

            /* 6. WhatsApp credentials move from brokerages to channel_accounts, re-encrypted for v3 */
            try {
                if (has_table('channel_accounts') && has_col('brokerages', 'wa_phone_number_id')) {
                    $moved = 0; $bad = [];
                    foreach (rows("SELECT id, name, wa_phone_number_id, wa_token_enc, wa_app_secret_enc, wa_verify_token FROM brokerages
                                   WHERE wa_phone_number_id IS NOT NULL AND wa_phone_number_id <> ''") as $b) {
                        $ext = (string)$b['wa_phone_number_id'];
                        $tok = reencrypt($b['wa_token_enc'] ?? null);
                        $sec = reencrypt($b['wa_app_secret_enc'] ?? null);
                        if (($b['wa_token_enc'] ?? '') !== '' && $tok === null) $bad[] = $b['name'] . ': access token';
                        if (($b['wa_app_secret_enc'] ?? '') !== '' && $sec === null) $bad[] = $b['name'] . ': app secret';
                        $vt = (string)($b['wa_verify_token'] ?? '');
                        if ($vt !== '' && val('SELECT id FROM channel_accounts WHERE verify_token=?', [$vt])) $vt = '';   // keep the unique index happy
                        $exists = row('SELECT id FROM channel_accounts WHERE channel=? AND external_id=?', ['whatsapp', $ext]);
                        if ($exists) {
                            q('UPDATE channel_accounts SET token_enc=?, app_secret_enc=?, verify_token=COALESCE(NULLIF(?,""), verify_token) WHERE id=?',
                              [$tok, $sec, $vt, (int)$exists['id']]);
                        } else {
                            q('INSERT INTO channel_accounts (brokerage_id, channel, label, external_id, token_enc, app_secret_enc, verify_token) VALUES (?,?,?,?,?,?,?)',
                              [(int)$b['id'], 'whatsapp', 'WhatsApp', $ext, $tok, $sec, $vt !== '' ? $vt : bin2hex(random_bytes(16))]);
                        }
                        $moved++;
                    }
                    step('WhatsApp credentials moved to channel_accounts', $bad === [], $moved . ' account(s) moved' . ($bad ? ' - could not decrypt: ' . implode(', ', $bad) . ' (paste them again in Settings > Channels)' : ''));
                } else {
                    step('WhatsApp credentials moved to channel_accounts', true, 'nothing to move');
                }
            } catch (Throwable $e) { step('WhatsApp credentials moved to channel_accounts', false, $e->getMessage()); }

            /* 7. the OpenAI key stays on the brokerage row but must be re-encrypted */
            try {
                $n = 0; $bad = [];
                foreach (rows('SELECT id, name, openai_key_enc FROM brokerages WHERE openai_key_enc IS NOT NULL AND openai_key_enc <> ""') as $b) {
                    $enc = reencrypt($b['openai_key_enc']);
                    if ($enc === null) { $bad[] = $b['name']; continue; }
                    if ($enc !== $b['openai_key_enc']) { q('UPDATE brokerages SET openai_key_enc=? WHERE id=?', [$enc, (int)$b['id']]); $n++; }
                }
                step('OpenAI key re-encrypted for v3', $bad === [], $n . ' key(s) rewritten' . ($bad ? ' - could not decrypt: ' . implode(', ', $bad) . ' (paste it again in Settings > AI)' : ''));
            } catch (Throwable $e) { step('OpenAI key re-encrypted for v3', false, $e->getMessage()); }

            /* 8. one conversation per existing lead, old messages attached to it */
            try {
                $convs = 0; $linked = 0;
                for ($round = 0; $round < 20; $round++) {
                    $batch = rows('SELECT id, brokerage_id, phone FROM leads WHERE id NOT IN (SELECT lead_id FROM conversations) AND id IN (SELECT lead_id FROM messages WHERE lead_id IS NOT NULL) LIMIT 2000');
                    if (!$batch) break;
                    foreach ($batch as $l) {
                        q('INSERT IGNORE INTO conversations (brokerage_id, lead_id, channel, external_thread_id, mode) VALUES (?,?,?,?,?)',
                          [(int)$l['brokerage_id'], (int)$l['id'], 'whatsapp', (string)$l['phone'], 'ai']);
                        $convs++;
                    }
                }
                foreach (rows('SELECT c.id, c.brokerage_id, c.lead_id FROM conversations c') as $c) {
                    q("UPDATE messages SET conversation_id=?
                       WHERE brokerage_id=? AND lead_id=? AND conversation_id IS NULL", [(int)$c['id'], (int)$c['brokerage_id'], (int)$c['lead_id']]);
                }
                $linked = (int)val('SELECT COUNT(*) FROM messages WHERE conversation_id IS NOT NULL', [], 0);
                step('Conversations created for old leads', true, $convs . ' created, ' . $linked . ' messages linked');
            } catch (Throwable $e) { step('Conversations created for old leads', false, $e->getMessage()); }

            /* 9. message status + conversation timestamps for the inbox */
            try {
                if (has_col('messages', 'delivery')) {
                    q("UPDATE messages SET status = CASE WHEN delivery='failed' THEN 'failed' WHEN direction='in' THEN 'received' ELSE 'sent' END
                       WHERE status='sent' AND conversation_id IS NOT NULL");
                }
                q("UPDATE conversations c SET
                     last_message_at = (SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id=c.id),
                     last_inbound_at = (SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id=c.id AND m.direction='in'),
                     last_outbound_at = (SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id=c.id AND m.direction='out')");
                step('Inbox timestamps and message status', true, 'done');
            } catch (Throwable $e) { step('Inbox timestamps and message status', false, $e->getMessage()); }

            /* 10. pipeline stages for every brokerage */
            try {
                $n = 0;
                foreach (rows('SELECT id FROM brokerages') as $b) { ensure_stages((int)$b['id']); $n++; }
                step('Pipeline stages ready', true, $n . ' brokerage(s)');
            } catch (Throwable $e) { step('Pipeline stages ready', false, $e->getMessage()); }

            /* 11. mark the schema version */
            try {
                q("INSERT INTO schema_info (k, v) VALUES ('version', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)", [ASK_VERSION]);
                step('Schema version set to ' . ASK_VERSION, true, schema_version());
            } catch (Throwable $e) { step('Schema version set to ' . ASK_VERSION, false, $e->getMessage()); }
            /* 12. Mountain View iCity starter data (catalog, plans, knowledge, client list as leads). Sends nothing. */
            try {
                require_once ASK_ROOT . '/lib/mountainview.php';
                foreach (mv_seed_all($targetBid, $leadsText, $leadsNote) as [$n, $ok, $d]) step($n, $ok, $d);
            } catch (Throwable $e) { step('Mountain View data', false, $e->getMessage()); }
        }
    } catch (Throwable $e) {
        step('Upgrade stopped', false, $e->getMessage());
    }
}
$fails = array_filter($log, fn($r) => !$r[1]);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ASK CRM v3 upgrade</title>
<style>
body{font:15px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;margin:0;padding:18px;background:#f6f7f9;color:#111}
.card{max-width:760px;margin:0 auto;background:#fff;border:1px solid #e3e6ea;border-radius:14px;padding:18px}
h1{font-size:19px;margin:0 0 4px}h2{font-size:15px;margin:18px 0 8px}
p.muted{color:#666;font-size:13px;margin:0 0 14px}
table{width:100%;border-collapse:collapse;font-size:13.5px}
td{padding:7px 6px;border-bottom:1px solid #eef0f3;vertical-align:top}
td.s{width:26px;font-weight:700}
.ok{color:#0a7d43}.bad{color:#b3261e}
input{width:100%;padding:11px;border:1px solid #ccd2d9;border-radius:9px;font-size:15px;box-sizing:border-box}
button{margin-top:10px;width:100%;padding:13px;border:0;border-radius:10px;background:#0f766e;color:#fff;font-size:16px;font-weight:600}
.warn{background:#fff8e6;border:1px solid #f0d48a;border-radius:10px;padding:11px;font-size:13.5px;margin-top:14px}
code{background:#f2f4f7;padding:1px 5px;border-radius:5px}
</style></head><body><div class="card">
<h1>ASK CRM v3 upgrade</h1>
<p class="muted">Same database, v2 data kept. Nothing is dropped or deleted.</p>
<?php if (!$ran): ?>
  <?php if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$authorized): ?>
    <div class="warn bad">Wrong key. Use the <code>setup_key</code> or <code>cron_key</code> from your config file.</div>
  <?php endif; ?>
  <?php if ($preview): ?>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="key" value="<?= h($given) ?>">
    <h2>1. Which brokerage gets the Mountain View data?</h2>
    <?php if (!$brokerageList): ?>
      <div class="warn bad">No brokerage exists yet. Create it in the admin first, then come back.</div>
    <?php else: foreach ($brokerageList as $i => $bk): ?>
      <label style="display:block;padding:8px 0;font-size:14px"><input type="radio" name="brokerage_id" value="<?= (int)$bk['id'] ?>" <?= $i === 0 ? 'checked' : '' ?> style="width:auto"> <strong>#<?= (int)$bk['id'] ?> <?= h($bk['name']) ?></strong>
        <span class="muted">(<?= (int)$bk['units_n'] ?> units, <?= (int)$bk['leads_n'] ?> leads already in it)</span></label>
    <?php endforeach; endif; ?>
    <h2>2. What will happen</h2>
    <ul style="font-size:13.5px;margin:0 0 6px 18px;padding:0">
      <li>The database is upgraded to v3. Nothing is dropped or deleted.</li>
      <li>Added or updated in that brokerage: developer Mountain View, 5 projects (<code>Mountain View iCity - ...</code>), 38 unit models, 6 knowledge files. Projects and units with the same names are updated, everything else you have stays.</li>
      <li><strong>Payment plans of those 5 Mountain View projects are replaced</strong> by 3 plans each (any plan you edited by hand in those 5 projects is lost). Plans of every other project are not touched.</li>
      <li>Leads: nobody is messaged. No conversation, consent record or message is created for them.</li>
    </ul>
    <h2>3. Client list (optional)</h2>
    <p class="muted" style="margin:0 0 8px">Choose <code>leads.csv</code> from your phone or computer. It goes straight into the database and is not saved on the server. Phones already in the brokerage are skipped.</p>
    <input type="file" name="leads" accept=".csv,.txt,text/csv,text/plain">
    <label style="display:block;margin-top:14px;font-size:14px"><input type="checkbox" name="confirm" value="1" required style="width:auto"> I exported the database and this is the right brokerage.</label>
    <button type="submit" <?= $brokerageList ? '' : 'disabled' ?>>Upgrade and load Mountain View data</button>
  </form>
  <?php else: ?>
  <form method="post">
    <label style="font-size:13.5px;font-weight:600">Key from the config file</label>
    <input type="password" name="key" autocomplete="off" placeholder="setup_key or cron_key">
    <button type="submit">Continue</button>
  </form>
  <p class="muted" style="margin-top:12px">Export the database in phpMyAdmin first. Nothing changes until you confirm on the next screen.</p>
  <?php endif; ?>
<?php else: ?>
  <h2><?= $fails ? 'Finished with problems' : 'Upgrade finished' ?></h2>
  <table>
    <?php foreach ($log as [$name, $ok, $detail]): ?>
      <tr><td class="s <?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? '&#10003;' : '!' ?></td>
      <td><strong><?= h($name) ?></strong><?= $detail !== '' ? '<br><span class="muted">' . h($detail) . '</span>' : '' ?></td></tr>
    <?php endforeach; ?>
  </table>
  <div class="warn">
    <strong>Next:</strong> delete <code>admin/upgrade.php</code> and <code>admin/install.php</code>, then open
    <a href="diagnostics.php">Diagnostics</a> and <a href="index.php">the dashboard</a>.
    <?php if ($fails): ?><br><br>One or more steps failed: send the red lines above before using the CRM.<?php endif; ?>
  </div>
<?php endif; ?>
</div></body></html>
