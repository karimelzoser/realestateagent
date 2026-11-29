<?php
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';
require_login();
$b = need_brokerage(); $bid = (int)$b['id'];

function site_base(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/askagent/admin/brokerage.php'))), '/');
    return ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'YOURDOMAIN') . $dir;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['action'] ?? '';
    try {
        if ($a === 'general') {
            $cp = normalize_phone((string)($_POST['consultant_phone'] ?? ''));
            q('UPDATE brokerages SET name=?, agent_name=?, language_default=?, handoff_value_egp=?, extra_instructions=?, consultant_phone=?, active=? WHERE id=?',
              [mb_substr(trim((string)$_POST['name']), 0, 190) ?: $b['name'], mb_substr(trim((string)$_POST['agent_name']), 0, 100) ?: 'Assistant', ($_POST['language_default'] ?? 'ar') === 'en' ? 'en' : 'ar',
               max(0, (int)preg_replace('/\D/', '', (string)$_POST['handoff_value_egp'])), mb_substr(trim((string)$_POST['extra_instructions']), 0, 4000) ?: null, $cp ?: null, !empty($_POST['active']) ? 1 : 0, $bid]);
            flash('Saved.');
        } elseif ($a === 'whatsapp') {
            $pid = trim((string)$_POST['wa_phone_number_id']);
            if ($pid !== '' && !preg_match('/^\d{5,25}$/', $pid)) throw new RuntimeException('Phone number ID must be digits only (from Meta WhatsApp > API setup).');
            q('UPDATE brokerages SET wa_phone_number_id=? WHERE id=?', [$pid ?: null, $bid]);
            if (trim((string)$_POST['wa_token']) !== '') q('UPDATE brokerages SET wa_token_enc=? WHERE id=?', [enc_secret(trim((string)$_POST['wa_token'])), $bid]);
            if (trim((string)$_POST['wa_app_secret']) !== '') q('UPDATE brokerages SET wa_app_secret_enc=? WHERE id=?', [enc_secret(trim((string)$_POST['wa_app_secret'])), $bid]);
            flash('WhatsApp settings saved.');
        } elseif ($a === 'new_verify') {
            q('UPDATE brokerages SET wa_verify_token=? WHERE id=?', [bin2hex(random_bytes(16)), $bid]); flash('New verify token generated. Update it in Meta.');
        } elseif ($a === 'openai') {
            $dims = max(64, min(3072, (int)$_POST['embedding_dims']));
            $model = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)$_POST['chat_model']) ?: 'gpt-4o-mini';
            $emodel = preg_replace('/[^A-Za-z0-9._:-]/', '', (string)$_POST['embedding_model']) ?: 'text-embedding-3-small';
            $changed = $emodel !== $b['embedding_model'] || $dims !== (int)$b['embedding_dims'];
            q('UPDATE brokerages SET chat_model=?, embedding_model=?, embedding_dims=? WHERE id=?', [$model, $emodel, $dims, $bid]);
            if (trim((string)$_POST['openai_key']) !== '') q('UPDATE brokerages SET openai_key_enc=? WHERE id=?', [enc_secret(trim((string)$_POST['openai_key'])), $bid]);
            flash('OpenAI settings saved.' . ($changed ? ' The embedding model changed: go to Knowledge base and press "Reindex everything".' : ''));
        } elseif ($a === 'clear') {
            $col = ['wa_token' => 'wa_token_enc', 'wa_app_secret' => 'wa_app_secret_enc', 'openai_key' => 'openai_key_enc'][$_POST['which'] ?? ''] ?? null;
            if ($col) { q("UPDATE brokerages SET $col=NULL WHERE id=?", [$bid]); flash('Removed.'); }
        } elseif ($a === 'token') {
            $t = bin2hex(random_bytes(24));
            q('UPDATE brokerages SET api_token_hash=? WHERE id=?', [hash('sha256', $t), $bid]);
            flash("New API token (shown ONCE, copy it now; the old one stopped working):\n$t");
        } elseif ($a === 'test_openai') {
            $r = embed_texts(get_brokerage($bid), ['connection test']);
            flash($r ? 'OpenAI works: got an embedding of ' . count($r[0]) . ' numbers.' : 'OpenAI test failed. Check the key, the model names and your OpenAI billing. Details are in Recent system events on the Brokerages page.', $r ? 'ok' : 'err');
        } elseif ($a === 'test_wa') {
            $bb = get_brokerage($bid); $tok = dec_secret($bb['wa_token_enc']);
            if (!$tok || !$bb['wa_phone_number_id']) throw new RuntimeException('Save the phone number ID and token first.');
            $r = http_json('GET', graph_base() . '/' . rawurlencode($bb['wa_phone_number_id']) . '?fields=display_phone_number,verified_name', ['Authorization: Bearer ' . $tok], null, 20);
            flash($r['code'] === 200 ? 'WhatsApp token works for number ' . ($r['json']['display_phone_number'] ?? $bb['wa_phone_number_id']) . '.' : 'WhatsApp test failed: HTTP ' . $r['code'] . ' ' . ($r['json']['error']['message'] ?? ''), $r['code'] === 200 ? 'ok' : 'err');
        }
    } catch (PDOException $e) {
        flash($e->getCode() === '23000' ? 'That value is already used by another brokerage (phone number ID or token must be unique).' : 'Database error.', 'err');
    } catch (Throwable $e) { flash($e->getMessage(), 'err'); }
    header('Location: brokerage.php'); exit;
}

page_head('Settings');
$b = get_brokerage($bid);
$base = site_base();
echo '<h2>Settings: ' . h($b['name']) . '</h2>';
echo '<div class="card"><h3>General</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="general">
<label>Company name</label><input name="name" value="' . h($b['name']) . '" maxlength="190"><br>
<label>Agent name</label><input name="agent_name" value="' . h($b['agent_name']) . '" maxlength="100"><br>
<label>Default language</label><select name="language_default"><option value="ar"' . ($b['language_default'] === 'ar' ? ' selected' : '') . '>Egyptian Arabic</option><option value="en"' . ($b['language_default'] === 'en' ? ' selected' : '') . '>English</option></select><br>
<label>Hand off above (EGP)</label><input name="handoff_value_egp" value="' . (int)$b['handoff_value_egp'] . '"><br>
<label>Consultant WhatsApp (alerts)</label><input name="consultant_phone" value="' . h($b['consultant_phone']) . '" placeholder="201001234567"><br>
<label>Active</label><input type="checkbox" name="active" value="1"' . ($b['active'] ? ' checked' : '') . '> bot answers messages<br>
<label>Extra instructions</label><br><textarea name="extra_instructions" placeholder="Brokerage-specific tone, offers to mention, areas not to discuss... They never override the safety rules.">' . h($b['extra_instructions']) . '</textarea><br><button>Save</button></form></div>';

echo '<div class="card"><h3>WhatsApp Cloud API (this brokerage\'s own number)</h3>
<p class="muted">Secrets are encrypted in the database with the app_key from your config file. They are never shown again, only replaced.</p>
<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="whatsapp">
<label>Phone number ID</label><input name="wa_phone_number_id" value="' . h($b['wa_phone_number_id']) . '"><br>
<label>Access token</label><input type="password" name="wa_token" autocomplete="off" placeholder="leave empty to keep"> <span class="muted">' . h(mask_secret($b['wa_token_enc'])) . '</span><br>
<label>App secret (for signature check)</label><input type="password" name="wa_app_secret" autocomplete="off" placeholder="leave empty to keep"> <span class="muted">' . h(mask_secret($b['wa_app_secret_enc'])) . '</span><br><button>Save WhatsApp</button></form>
<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="test_wa"><button>Test token</button></form>
<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="action" value="new_verify"><button>New verify token</button></form>
<p><b>Callback URL for Meta:</b> <code>' . h($base) . '/webhook.php</code><br><b>Verify token:</b> <code>' . h($b['wa_verify_token']) . '</code><br>
<span class="muted">Same callback URL for every brokerage; Meta app: Webhooks > WhatsApp Business Account > subscribe to "messages".</span></p></div>';

echo '<div class="card"><h3>OpenAI (this brokerage\'s own key)</h3><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="openai">
<label>API key</label><input type="password" name="openai_key" autocomplete="off" placeholder="leave empty to keep"> <span class="muted">' . h(mask_secret($b['openai_key_enc'])) . '</span><br>
<label>Chat model</label><input name="chat_model" value="' . h($b['chat_model']) . '"><br>
<label>Embedding model</label><input name="embedding_model" value="' . h($b['embedding_model']) . '"> dimensions <input name="embedding_dims" value="' . (int)$b['embedding_dims'] . '" size="5"><br><button>Save OpenAI</button></form>
<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="test_openai"><button>Test OpenAI</button></form></div>';

echo '<div class="card"><h3>API token (for web forms, n8n or other systems)</h3><p>' . ($b['api_token_hash'] ? 'A token is set. It is stored only as a hash, so it cannot be shown again.' : '<span class="warn">No token yet.</span>') . '</p>
<form method="post" onsubmit="return confirm(\'Any system using the old token stops working. Continue?\')">' . csrf_field() . '<input type="hidden" name="action" value="token"><button>' . ($b['api_token_hash'] ? 'Generate new token' : 'Generate token') . '</button></form>
<p class="muted">API base: <code>' . h($base) . '/api/index.php?r=...</code> with header <code>Authorization: Bearer TOKEN</code>. Routes: ping, lead, handoff, handback, message, kb_search, inventory.</p></div>';
echo '<div class="card"><h3>Scheduler (follow-ups)</h3><p>The n8n workflow "ASK - Scheduler" calls <code>' . h($base) . '/api/index.php?r=cron</code> hourly with the cron_key from your config file. It serves all brokerages.</p></div>';
page_foot();
