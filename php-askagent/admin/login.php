<?php
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';
if (!admin_exists()) { header('Location: install.php'); exit; }
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $ip = client_ip();
    $u = trim((string)($_POST['username'] ?? ''));
    $ipOk = rate_hit('loginfail-check:' . $ip, 1000, 900) && (int)q('SELECT COUNT(*) FROM rate_hits WHERE bucket=? AND ts>?', ['loginfail:' . $ip, time() - 900])->fetchColumn() < 8
         && (int)q('SELECT COUNT(*) FROM rate_hits WHERE bucket=? AND ts>?', ['loginfail:all', time() - 900])->fetchColumn() < 60;
    if (!$ipOk) $err = 'Too many failed attempts. Try again in 15 minutes.';
    else {
        $a = row('SELECT * FROM admins WHERE username=?', [$u]);
        $hash = $a['password_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuK0XnqGZ4gH0pQnqk3m4s6d0v8Xb6u9K'; // constant-time-ish when user is unknown
        if ($a && password_verify((string)($_POST['password'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = (int)$a['id']; $_SESSION['last'] = time(); $_SESSION['csrf'] = bin2hex(random_bytes(16));
            if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) q('UPDATE admins SET password_hash=? WHERE id=?', [password_hash((string)$_POST['password'], PASSWORD_DEFAULT), $a['id']]);
            header('Location: index.php'); exit;
        }
        q('INSERT INTO rate_hits (bucket, ts) VALUES (?,?),(?,?)', ['loginfail:' . $ip, time(), 'loginfail:all', time()]);
        $err = 'Wrong username or password.';
    }
}
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Login</title></head>
<body style="font:16px system-ui;max-width:320px;margin:80px auto"><h2>ASK CRM</h2>
<?php if ($err) echo '<p style="color:#b00">' . h($err) . '</p>'; ?>
<form method="post"><?= csrf_field() ?><input name="username" placeholder="Username" autofocus style="width:100%;padding:8px"><br><br>
<input type="password" name="password" placeholder="Password" style="width:100%;padding:8px"><br><br><button style="padding:8px 16px">Log in</button></form></body></html>
