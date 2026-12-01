<?php
declare(strict_types=1);
/**
 * Channel adapters: WhatsApp Cloud API, Instagram, Messenger.
 * All sending goes through one place so delivery status, templates, media and the 24h window
 * are handled the same way for every brokerage. Credentials are per channel account.
 */
require_once __DIR__ . '/inbox.php';
require_once __DIR__ . '/models.php';

function channel_account(int $bid, string $channel, ?int $accountId = null): ?array {
    if ($accountId) {
        $a = row('SELECT * FROM channel_accounts WHERE id=? AND brokerage_id=? AND active=1', [$accountId, $bid]);
        if ($a) return $a;
    }
    return row('SELECT * FROM channel_accounts WHERE brokerage_id=? AND channel=? AND active=1 ORDER BY id LIMIT 1', [$bid, $channel]);
}
function account_by_external(string $channel, string $externalId): ?array {
    return row('SELECT a.*, b.name AS brokerage_name, b.active AS brokerage_active FROM channel_accounts a JOIN brokerages b ON b.id=a.brokerage_id
                WHERE a.channel=? AND a.external_id=? AND a.active=1', [$channel, $externalId]);
}
function account_token(array $acc): ?string { return dec_secret($acc['token_enc'] ?? null); }
function account_secret(array $acc): ?string { return dec_secret($acc['app_secret_enc'] ?? null); }

/* ---------------- media storage (private, outside the web root) ---------------- */
function media_root(): string {
    $r = (string)cfg('media_dir', ASK_ROOT . '/../ask-media');
    if (!is_dir($r)) @mkdir($r, 0700, true);
    return $r;
}
function media_store(int $bid, string $bytes, string $mime, string $name = ''): ?string {
    $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a',
            'audio/aac' => 'aac', 'audio/amr' => 'amr', 'video/mp4' => 'mp4', 'application/pdf' => 'pdf', 'text/plain' => 'txt'];
    $ext = $map[strtolower(explode(';', $mime)[0])] ?? (pathinfo($name, PATHINFO_EXTENSION) ?: 'bin');
    $rel = $bid . '/' . date('Y-m') . '/' . bin2hex(random_bytes(10)) . '.' . preg_replace('/[^a-z0-9]/i', '', $ext);
    $full = media_root() . '/' . $rel;
    if (!is_dir(dirname($full))) @mkdir(dirname($full), 0700, true);
    if (strlen($bytes) > 20 * 1024 * 1024) return null;
    return file_put_contents($full, $bytes) === false ? null : $rel;
}
function media_read(int $bid, ?string $rel): ?string {
    if (!$rel) return null;
    $rel = str_replace(['..', '\\'], '', $rel);
    if (strpos($rel, $bid . '/') !== 0) return null;   // never read another brokerage's file
    $full = media_root() . '/' . $rel;
    return is_file($full) ? (string)file_get_contents($full) : null;
}

/* ---------------- signature checks ---------------- */
function signature_ok(string $raw, ?string $secret, ?string $header): bool {
    if (!$secret || !$header) return false;
    $header = trim($header);
    if (strpos($header, 'sha256=') === 0) $header = substr($header, 7);
    return hash_equals(hash_hmac('sha256', $raw, $secret), $header);
}

/* ---------------- provider calls ---------------- */
function graph_url(string $path): string { return graph_base() . '/' . ltrim($path, '/'); }

/** Send a plain text message on any channel. Returns ['ok','id','error']. */
function ch_send_text(array $b, array $acc, array $conv, string $to, string $text): array {
    $tok = account_token($acc);
    if (!$tok) return ['ok' => false, 'id' => null, 'error' => 'No access token saved for this channel'];
    $text = mb_substr($text, 0, 4000);
    if ($acc['channel'] === 'whatsapp') {
        $r = http_json('POST', graph_url(rawurlencode($acc['external_id']) . '/messages'), ['Authorization: Bearer ' . $tok],
            ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => $text]], 30);
        return graph_result($r);
    }
    // Instagram / Messenger: same Send API shape
    $r = http_json('POST', graph_url('me/messages'), ['Authorization: Bearer ' . $tok],
        ['recipient' => ['id' => $to], 'messaging_type' => 'RESPONSE', 'message' => ['text' => $text]], 30);
    return graph_result($r);
}

function graph_result(array $r): array {
    if ($r['code'] >= 200 && $r['code'] < 300) {
        $id = $r['json']['messages'][0]['id'] ?? $r['json']['message_id'] ?? null;
        return ['ok' => true, 'id' => $id, 'error' => null];
    }
    $msg = (string)($r['json']['error']['message'] ?? $r['raw'] ?: $r['error']);
    return ['ok' => false, 'id' => null, 'error' => 'HTTP ' . $r['code'] . ' ' . mb_substr($msg, 0, 240)];
}

/** WhatsApp template message (works outside the 24h window). $vars replace {{1}}, {{2}}... */
function ch_send_template(array $b, array $acc, array $conv, string $to, array $tpl, array $vars = []): array {
    $tok = account_token($acc);
    if (!$tok) return ['ok' => false, 'id' => null, 'error' => 'No access token saved'];
    if ($acc['channel'] !== 'whatsapp') return ch_send_text($b, $acc, $conv, $to, render_template($tpl['body'] ?? '', $vars));
    $params = [];
    foreach (array_values($vars) as $v) $params[] = ['type' => 'text', 'text' => mb_substr((string)$v, 0, 300)];
    $body = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template',
             'template' => ['name' => $tpl['name'], 'language' => ['code' => $tpl['language'] === 'ar' ? 'ar' : 'en_US']]];
    if ($params) $body['template']['components'] = [['type' => 'body', 'parameters' => $params]];
    $r = http_json('POST', graph_url(rawurlencode($acc['external_id']) . '/messages'), ['Authorization: Bearer ' . $tok], $body, 30);
    return graph_result($r);
}

function render_template(string $body, array $vars): string {
    foreach (array_values($vars) as $i => $v) $body = str_replace('{{' . ($i + 1) . '}}', (string)$v, $body);
    return $body;
}

/** Send media. $media = ['link'=>url] or ['bytes'=>, 'mime'=>, 'name'=>]. */
function ch_send_media(array $b, array $acc, array $conv, string $to, string $kind, array $media, string $caption = ''): array {
    $tok = account_token($acc);
    if (!$tok) return ['ok' => false, 'id' => null, 'error' => 'No access token saved'];
    $waKind = ['image' => 'image', 'document' => 'document', 'voice' => 'audio', 'audio' => 'audio', 'video' => 'video'][$kind] ?? 'document';
    if (!empty($media['bytes'])) {
        $up = ch_upload_media($acc, (string)$media['bytes'], (string)($media['mime'] ?? 'application/octet-stream'), (string)($media['name'] ?? 'file'));
        if (!$up['ok']) return $up;
        $obj = [$waKind => ['id' => $up['id']]];
    } else {
        $obj = [$waKind => ['link' => (string)$media['link']]];
    }
    if ($caption !== '' && in_array($waKind, ['image', 'document', 'video'], true)) $obj[$waKind]['caption'] = mb_substr($caption, 0, 900);
    if ($waKind === 'document' && !empty($media['name'])) $obj['document']['filename'] = mb_substr((string)$media['name'], 0, 120);
    if ($acc['channel'] === 'whatsapp') {
        $r = http_json('POST', graph_url(rawurlencode($acc['external_id']) . '/messages'), ['Authorization: Bearer ' . $tok],
            ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => $waKind] + $obj, 45);
        return graph_result($r);
    }
    $link = $media['link'] ?? null;
    if (!$link) return ['ok' => false, 'id' => null, 'error' => 'Instagram/Messenger need a public URL for media'];
    $r = http_json('POST', graph_url('me/messages'), ['Authorization: Bearer ' . $tok],
        ['recipient' => ['id' => $to], 'messaging_type' => 'RESPONSE', 'message' => ['attachment' => ['type' => $waKind, 'payload' => ['url' => $link]]]], 45);
    return graph_result($r);
}

function ch_upload_media(array $acc, string $bytes, string $mime, string $name): array {
    $tok = account_token($acc);
    if (!$tok) return ['ok' => false, 'id' => null, 'error' => 'No access token saved'];
    $r = http_multipart(graph_url(rawurlencode($acc['external_id']) . '/media'), ['Authorization: Bearer ' . $tok],
        ['messaging_product' => 'whatsapp', 'type' => $mime], ['file' => ['bytes' => $bytes, 'mime' => $mime, 'name' => $name]], 60);
    if ($r['code'] >= 200 && $r['code'] < 300 && !empty($r['json']['id'])) return ['ok' => true, 'id' => (string)$r['json']['id'], 'error' => null];
    return ['ok' => false, 'id' => null, 'error' => 'upload HTTP ' . $r['code'] . ' ' . mb_substr((string)($r['json']['error']['message'] ?? $r['raw']), 0, 200)];
}

/** Blue ticks: mark the lead's message as read. WhatsApp and Messenger/IG both support it. */
function ch_mark_read(array $b, array $acc, string $externalMessageId): array {
    $tok = account_token($acc);
    if (!$tok || $externalMessageId === '') return ['ok' => false, 'error' => 'not configured'];
    if ($acc['channel'] === 'whatsapp') {
        $r = http_json('POST', graph_url(rawurlencode($acc['external_id']) . '/messages'), ['Authorization: Bearer ' . $tok],
            ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $externalMessageId], 20);
        return ['ok' => $r['code'] < 300, 'error' => $r['code'] < 300 ? null : 'HTTP ' . $r['code']];
    }
    $r = http_json('POST', graph_url('me/messages'), ['Authorization: Bearer ' . $tok],
        ['recipient' => ['id' => $externalMessageId], 'sender_action' => 'mark_seen'], 20);
    return ['ok' => $r['code'] < 300, 'error' => $r['code'] < 300 ? null : 'HTTP ' . $r['code']];
}

/** Typing indicator: Messenger and Instagram support it; WhatsApp Cloud API does not (documented). */
function ch_typing(array $b, array $acc, string $to): array {
    if ($acc['channel'] === 'whatsapp') return ['ok' => false, 'error' => 'WhatsApp Cloud API has no typing indicator'];
    $tok = account_token($acc);
    if (!$tok) return ['ok' => false, 'error' => 'No access token saved'];
    $r = http_json('POST', graph_url('me/messages'), ['Authorization: Bearer ' . $tok],
        ['recipient' => ['id' => $to], 'sender_action' => 'typing_on'], 15);
    return ['ok' => $r['code'] < 300, 'error' => $r['code'] < 300 ? null : 'HTTP ' . $r['code']];
}

/** A quick emoji reaction on the lead's last message (WhatsApp + Messenger). */
function ch_reaction(array $b, array $acc, string $to, string $externalMessageId, string $emoji): array {
    $tok = account_token($acc);
    if (!$tok) return ['ok' => false, 'error' => 'No access token saved'];
    if ($acc['channel'] === 'whatsapp') {
        $r = http_json('POST', graph_url(rawurlencode($acc['external_id']) . '/messages'), ['Authorization: Bearer ' . $tok],
            ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'reaction',
             'reaction' => ['message_id' => $externalMessageId, 'emoji' => $emoji]], 20);
        return ['ok' => $r['code'] < 300, 'error' => $r['code'] < 300 ? null : 'HTTP ' . $r['code']];
    }
    $r = http_json('POST', graph_url('me/messages'), ['Authorization: Bearer ' . $tok],
        ['recipient' => ['id' => $to], 'sender_action' => 'react', 'payload' => ['message_id' => $externalMessageId, 'reaction' => $emoji]], 20);
    return ['ok' => $r['code'] < 300, 'error' => $r['code'] < 300 ? null : 'HTTP ' . $r['code']];
}

/** Download inbound media (voice notes, images, documents) using the account token. */
function ch_download_media(array $acc, string $mediaId): array {
    $tok = account_token($acc);
    if (!$tok) return ['ok' => false, 'bytes' => '', 'mime' => '', 'error' => 'No access token saved'];
    $info = http_json('GET', graph_url(rawurlencode($mediaId)), ['Authorization: Bearer ' . $tok], null, 25);
    $url = $info['json']['url'] ?? null;
    $mime = (string)($info['json']['mime_type'] ?? '');
    if (!$url) return ['ok' => false, 'bytes' => '', 'mime' => $mime, 'error' => 'media url lookup failed: HTTP ' . $info['code']];
    $dl = http_download((string)$url, ['Authorization: Bearer ' . $tok], 60);
    if (!$dl['ok']) return ['ok' => false, 'bytes' => '', 'mime' => $mime, 'error' => $dl['error']];
    return ['ok' => true, 'bytes' => $dl['bytes'], 'mime' => $mime ?: $dl['mime'], 'error' => null];
}

/** Whisper transcription for voice notes. Returns text or null. */
function transcribe_voice(array $b, string $bytes, string $mime, string $name = 'voice.ogg'): ?string {
    $key = brokerage_openai_key($b);
    if (!$key) { log_event((int)$b['id'], 'error', 'Voice note received but no OpenAI key is saved.'); return null; }
    $model = model_for($b, 'stt');
    $r = http_multipart(openai_base() . '/audio/transcriptions', ['Authorization: Bearer ' . $key],
        ['model' => $model, 'language' => 'ar'], ['file' => ['bytes' => $bytes, 'mime' => $mime ?: 'audio/ogg', 'name' => $name]], 90);
    if ($r['code'] >= 200 && $r['code'] < 300 && !empty($r['json']['text'])) return trim((string)$r['json']['text']);
    log_event((int)$b['id'], 'error', 'Transcription failed: HTTP ' . $r['code'] . ' ' . mb_substr((string)$r['raw'], 0, 160));
    return null;
}

/** Text to speech for voice replies. Returns ['ok','bytes','mime'] or ['ok'=>false,'error']. */
function tts_say(array $b, string $text): array {
    $prov = tts_provider($b);
    if ($prov === 'off') return ['ok' => false, 'error' => 'voice replies off', 'bytes' => '', 'mime' => ''];
    if ($prov === 'gemini') return tts_gemini($b, $text);
    $key = brokerage_openai_key($b);
    if (!$key) return ['ok' => false, 'error' => 'no key', 'bytes' => '', 'mime' => ''];
    $voice = in_array((string)($b['voice_name'] ?? ''), ['alloy', 'echo', 'fable', 'onyx', 'nova', 'shimmer'], true) ? $b['voice_name'] : 'alloy';
    $ch = curl_init(openai_base() . '/audio/speech');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['model' => model_for($b, 'tts'), 'voice' => $voice, 'input' => mb_substr($text, 0, 1200), 'response_format' => 'opus'], JSON_UNESCAPED_UNICODE)]);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($code < 200 || $code >= 300 || !is_string($res) || $res === '') {
        log_event((int)$b['id'], 'warn', 'Voice reply failed (' . model_for($b, 'tts') . '): HTTP ' . $code . ' ' . $err . ' - sent as text instead.');
        return ['ok' => false, 'error' => 'HTTP ' . $code, 'bytes' => '', 'mime' => ''];
    }
    return ['ok' => true, 'bytes' => $res, 'mime' => 'audio/ogg', 'error' => null];
}

/** Gemini speech: returns raw PCM; WhatsApp needs ogg/opus, so ffmpeg must exist on the server. Falls back to text otherwise. */
function tts_gemini(array $b, string $text): array {
    $fail = function (string $why) use ($b): array { log_event((int)$b['id'], 'warn', 'Gemini voice reply failed: ' . $why . ' - sent as text instead.'); return ['ok' => false, 'error' => $why, 'bytes' => '', 'mime' => '']; };
    $key = gemini_key($b);
    if (!$key) return $fail('no Gemini key saved');
    if (!function_exists('exec') || !preg_match('/ffmpeg/', (string)@shell_exec('command -v ffmpeg 2>/dev/null'))) return $fail('ffmpeg is not installed on this server');
    $r = http_json('POST', gemini_base() . '/models/' . rawurlencode(model_for($b, 'tts')) . ':generateContent', ['x-goog-api-key: ' . $key], [
        'contents' => [['parts' => [['text' => mb_substr($text, 0, 1200)]]]],
        'generationConfig' => ['responseModalities' => ['AUDIO'], 'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => (string)cfg('gemini_voice', 'Kore')]]]]], 60);
    $b64 = $r['json']['candidates'][0]['content']['parts'][0]['inlineData']['data'] ?? '';
    if ($r['code'] !== 200 || $b64 === '') return $fail('HTTP ' . $r['code']);
    $pcm = base64_decode((string)$b64, true);
    if ($pcm === false || $pcm === '') return $fail('empty audio');
    $in = tempnam(sys_get_temp_dir(), 'gm') ?: ''; $out = $in . '.ogg';
    file_put_contents($in, $pcm);
    @exec('ffmpeg -y -loglevel error -f s16le -ar 24000 -ac 1 -i ' . escapeshellarg($in) . ' -c:a libopus -b:a 32k ' . escapeshellarg($out) . ' 2>&1', $o, $rc);
    $bytes = is_file($out) ? (string)file_get_contents($out) : '';
    @unlink($in); @unlink($out);
    if ($rc !== 0 || $bytes === '') return $fail('audio conversion failed');
    return ['ok' => true, 'bytes' => $bytes, 'mime' => 'audio/ogg', 'error' => null];
}

/** Vision: describe an inbound image so the model can talk about it. */
function describe_image(array $b, string $bytes, string $mime): ?string {
    $key = brokerage_openai_key($b);
    if (!$key) return null;
    $dataUrl = 'data:' . ($mime ?: 'image/jpeg') . ';base64,' . base64_encode($bytes);
    $r = http_json('POST', openai_base() . '/chat/completions', ['Authorization: Bearer ' . $key],
        ['model' => model_for($b, 'vision'), 'max_tokens' => 220, 'messages' => [[
            'role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Describe this image for a real estate sales assistant in 2-3 short factual sentences. If it is a floor plan, list rooms and areas. If it shows text (an ad, a price list, a screenshot), transcribe the important text. Do not guess.'],
                ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
            ]]]], 60);
    if ($r['code'] !== 200) { log_event((int)$b['id'], 'warn', 'Image analysis failed: HTTP ' . $r['code']); return null; }
    return trim((string)($r['json']['choices'][0]['message']['content'] ?? '')) ?: null;
}
