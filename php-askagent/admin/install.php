<?php
declare(strict_types=1);
/** First-run installer: creates the tables and the first admin. Locked as soon as an admin exists. */
require __DIR__ . '/../lib/admin.php';
$err = ''; $done = false;
if (admin_exists()) { echo 'Already installed. <a href="login.php">Log in</a>.'; exit; }
$setupKey = (string)cfg('setup_key', '');
if (strlen($setupKey) < 16) { echo 'Set setup_key (16+ characters) in your config file first.'; exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $u = trim((string)($_POST['username'] ?? '')); $p = (string)($_POST['password'] ?? '');
    if (!rate_hit_safe('install:' . client_ip(), 10, 900)) $err = 'Too many attempts. Wait 15 minutes.';
    elseif (!hash_equals($setupKey, (string)($_POST['setup_key'] ?? ''))) $err = 'Wrong setup key.';
    elseif (!preg_match('/^[A-Za-z0-9_.-]{3,40}$/', $u)) $err = 'Username: 3-40 letters, digits, . _ -';
    elseif (strlen($p) < 12) $err = 'Password must be at least 12 characters.';
    else {
        try {
            $sql = file_get_contents(ASK_ROOT . '/schema.sql');
            foreach (array_filter(array_map('trim', explode(";\n", (string)$sql)), fn($x) => $x !== '' ) as $stmt) {
                $stmt = trim(preg_replace('/^--.*$/m', '', $stmt) ?? $stmt);
                if ($stmt !== '') db()->exec($stmt);
            }
            q('INSERT INTO admins (username, password_hash) VALUES (?,?)', [$u, password_hash($p, PASSWORD_DEFAULT)]);
            q("INSERT INTO schema_info (k, v) VALUES ('version','2') ON DUPLICATE KEY UPDATE v='2'");
            $done = true;
        } catch (Throwable $e) { $err = 'Install failed: ' . $e->getMessage(); }
    }
}
function rate_hit_safe(string $b, int $l, int $w): bool { try { return rate_hit($b, $l, $w); } catch (Throwable $e) { return true; } } // table may not exist yet
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Install</title></head>
<body style="font:16px system-ui;max-width:420px;margin:60px auto"><h2>ASK CRM setup</h2>
<?php if ($done) { echo '<p>Installed. <a href="login.php">Log in</a></p>'; exit; }
if ($err) echo '<p style="color:#b00">' . h($err) . '</p>'; ?>
<p>Creates the database tables and your admin account. Needs the <code>setup_key</code> from your config file.</p>
<form method="post"><?= csrf_field() ?>
Setup key<br><input type="password" name="setup_key" style="width:100%;padding:8px"><br><br>
Admin username<br><input name="username" style="width:100%;padding:8px"><br><br>
Admin password (12+ characters)<br><input type="password" name="password" style="width:100%;padding:8px"><br><br>
<button style="padding:8px 16px">Install</button></form></body></html>
