<?php
declare(strict_types=1);
/** In-app database backup (pure PHP, no mysqldump needed) and failure alerts. Backups live outside the web folder when media_dir is. */
require_once __DIR__ . '/channels.php';

function backup_dir(): string {
    $d = media_root() . '/backups';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}

function backup_list(): array {
    $out = [];
    foreach (glob(backup_dir() . '/ask-backup-*.sql.gz') ?: [] as $f) $out[] = ['name' => basename($f), 'size' => (int)filesize($f), 'time' => (int)filemtime($f)];
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/** Writes a gzip SQL dump of every table. Returns ['ok'=>bool,'file'=>name,'size'=>bytes,'tables'=>n,'error'=>?]. */
function backup_run(int $keep = 7): array {
    try {
        $name = 'ask-backup-' . date('Ymd-His') . '.sql.gz';
        $path = backup_dir() . '/' . $name;
        $gz = gzopen($path, 'wb6');
        if (!$gz) return ['ok' => false, 'error' => 'cannot write to ' . backup_dir()];
        gzwrite($gz, "-- ASK backup " . date('c') . " version " . ASK_VERSION . "\nSET FOREIGN_KEY_CHECKS=0;\nSET NAMES utf8mb4;\n");
        $tables = array_map(fn($r) => (string)array_values($r)[0], rows('SHOW TABLES'));
        foreach ($tables as $t) {
            $cr = row('SHOW CREATE TABLE `' . str_replace('`', '', $t) . '`');
            gzwrite($gz, "\nDROP TABLE IF EXISTS `$t`;\n" . array_values($cr)[1] . ";\n");
            $st = db()->query('SELECT * FROM `' . str_replace('`', '', $t) . '`');
            $batch = [];
            while ($r = $st->fetch(PDO::FETCH_NUM)) {
                $vals = array_map(fn($v) => $v === null ? 'NULL' : db()->quote((string)$v), $r);
                $batch[] = '(' . implode(',', $vals) . ')';
                if (count($batch) >= 200) { gzwrite($gz, "INSERT INTO `$t` VALUES " . implode(',', $batch) . ";\n"); $batch = []; }
            }
            if ($batch) gzwrite($gz, "INSERT INTO `$t` VALUES " . implode(',', $batch) . ";\n");
        }
        gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n-- end\n");
        gzclose($gz);
        @chmod($path, 0600);
        $all = backup_list();
        foreach (array_slice($all, max(1, $keep)) as $old) @unlink(backup_dir() . '/' . $old['name']);
        return ['ok' => true, 'file' => $name, 'size' => (int)filesize($path), 'tables' => count($tables)];
    } catch (Throwable $e) {
        log_event(null, 'error', 'backup failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/** Called by cron: one backup per ~24 hours. */
function backup_if_due(): ?array {
    $l = backup_list();
    if ($l && $l[0]['time'] > time() - 23 * 3600) return null;
    $r = backup_run();
    if (!$r['ok']) alert_raise(null, 'backup_failed', 'The daily database backup failed: ' . ($r['error'] ?? ''));
    return $r;
}

/** Records an alert (once per 6 hours per key) and emails cfg(alert_email) when set. Email delivery depends on the host's mail(). */
function alert_raise(?int $bid, string $key, string $msg): bool {
    $tag = '[alert:' . $key . '] ';
    $recent = (int)val("SELECT COUNT(*) FROM system_events WHERE level='alert' AND message LIKE ? AND created_at > DATE_SUB(NOW(), INTERVAL 6 HOUR)" . ($bid ? ' AND brokerage_id=?' : ' AND brokerage_id IS NULL'), $bid ? [$tag . '%', $bid] : [$tag . '%'], 0);
    if ($recent) return false;
    log_event($bid, 'alert', $tag . $msg);
    $via = alert_whatsapp($bid, $msg);
    if ($via !== 'sent') log_event($bid, 'alert', '[alert-delivery] WhatsApp: ' . $via);
    $to = trim((string)cfg('alert_email', ''));
    if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $name = $bid ? (string)val('SELECT name FROM brokerages WHERE id=?', [$bid], '') : 'ASK';
        @mail($to, '=?UTF-8?B?' . base64_encode("ASK alert: $name") . '?=', $msg, "Content-Type: text/plain; charset=UTF-8\r\n");
    }
    return true;
}

/** Cheap health checks for one brokerage, run from cron. Returns the alert keys raised. */
function alerts_check(array $b): array {
    $bid = (int)$b['id']; $raised = [];
    $stuck = (int)val("SELECT COUNT(*) FROM outbox WHERE brokerage_id=? AND state='queued' AND send_after < DATE_SUB(NOW(), INTERVAL 10 MINUTE)", [$bid], 0);
    if ($stuck > 0 && alert_raise($bid, 'stuck_queue', "$stuck message(s) have waited more than 10 minutes to send. Check the cron job and the WhatsApp token.")) $raised[] = 'stuck_queue';
    $fs = (int)val("SELECT COUNT(*) FROM outbox WHERE brokerage_id=? AND state='failed' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)", [$bid], 0);
    if ($fs >= 3 && alert_raise($bid, 'failed_sends', "$fs messages failed to send in the last hour. The WhatsApp token may have expired.")) $raised[] = 'failed_sends';
    $ai = row("SELECT COUNT(*) n, SUM(ok=0) bad FROM ai_runs WHERE brokerage_id=? AND source='live' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)", [$bid]);
    if ((int)$ai['n'] >= 3 && (int)$ai['bad'] * 2 >= (int)$ai['n'] && alert_raise($bid, 'ai_failing', (int)$ai['bad'] . ' of ' . (int)$ai['n'] . ' AI answers failed in the last hour. Check the OpenAI key and balance.')) $raised[] = 'ai_failing';
    $usdCap = (float)cfg('daily_usd_cap', 5.0);
    if ($usdCap > 0) {
        $u = ai_spend_today($bid);
        if ($u['usd'] >= $usdCap && alert_raise($bid, 'usd_cap', 'Estimated AI spend today is about USD ' . number_format($u['usd'], 2) . ' (cap ' . number_format($usdCap, 2) . '). This is an estimate from token counts.')) $raised[] = 'usd_cap';
        elseif ($u['usd'] >= 0.8 * $usdCap && alert_raise($bid, 'usd_80', 'Estimated AI spend today is about USD ' . number_format($u['usd'], 2) . ', 80% of the cap (' . number_format($usdCap, 2) . ').')) $raised[] = 'usd_80';
    }
    $cap = (int)cfg('daily_token_cap', 0);
    if ($cap > 0) {
        $tok = (int)val("SELECT COALESCE(SUM(tokens_in+tokens_out),0) FROM ai_runs WHERE brokerage_id=? AND created_at >= CURDATE()", [$bid], 0);
        if ($tok >= $cap && alert_raise($bid, 'token_cap', "AI usage today reached " . number_format($tok) . " tokens (cap " . number_format($cap) . ").")) $raised[] = 'token_cap';
    }
    return $raised;
}

/** Rough cost today from token counts. Prices per 1M tokens come from the config (usd_per_1m_in / usd_per_1m_out), defaults are assumptions, not a bill. */
function ai_spend_today(int $bid): array {
    $r = row("SELECT COALESCE(SUM(tokens_in),0) ti, COALESCE(SUM(tokens_out),0) toc FROM ai_runs WHERE brokerage_id=? AND created_at >= CURDATE()", [$bid]);
    $usd = ((int)$r['ti'] / 1e6) * (float)cfg('usd_per_1m_in', 1.0) + ((int)$r['toc'] / 1e6) * (float)cfg('usd_per_1m_out', 4.0);
    return ['tokens_in' => (int)$r['ti'], 'tokens_out' => (int)$r['toc'], 'usd' => $usd];
}

/** Sends the alert to cfg(alert_whatsapp): free text when that person's 24h window is open, else an approved template named cfg(alert_template, default ask_alert) with the text as {{1}}. Returns "sent" or a reason. */
function alert_whatsapp(?int $bid, string $msg): string {
    $to = normalize_phone((string)cfg('alert_whatsapp', ''));
    if ($to === '') return 'no alert_whatsapp in the config file';
    try {
        $acc = $bid ? channel_account($bid, 'whatsapp') : row("SELECT * FROM channel_accounts WHERE channel='whatsapp' AND active=1 ORDER BY id LIMIT 1");
        if (!$acc) $acc = row("SELECT * FROM channel_accounts WHERE channel='whatsapp' AND active=1 ORDER BY id LIMIT 1");
        if (!$acc) return 'no WhatsApp number connected';
        $b = row('SELECT * FROM brokerages WHERE id=?', [(int)$acc['brokerage_id']]);
        $open = (bool)val("SELECT COUNT(*) FROM conversations c JOIN leads l ON l.id=c.lead_id AND l.brokerage_id=c.brokerage_id WHERE c.brokerage_id=? AND l.phone=? AND c.window_expires_at > NOW()", [(int)$acc['brokerage_id'], $to], 0);
        $conv = ['id' => 0, 'brokerage_id' => (int)$acc['brokerage_id'], 'channel' => 'whatsapp'];
        if ($open) { $r = ch_send_text($b, $acc, $conv, $to, 'ASK alert: ' . $msg); return $r['ok'] ? 'sent' : 'text failed: ' . ($r['error'] ?? ''); }
        $tpl = row("SELECT * FROM templates WHERE brokerage_id=? AND name=? AND status='approved' LIMIT 1", [(int)$acc['brokerage_id'], (string)cfg('alert_template', 'ask_alert')]);
        if (!$tpl) return 'the 24h window is closed and no approved template named ' . cfg('alert_template', 'ask_alert') . ' exists (email fallback used if alert_email is set)';
        $r = ch_send_template($b, $acc, $conv, $to, $tpl, [mb_substr($msg, 0, 400)]);
        return $r['ok'] ? 'sent' : 'template failed: ' . ($r['error'] ?? '');
    } catch (Throwable $e) { return 'error: ' . $e->getMessage(); }
}
