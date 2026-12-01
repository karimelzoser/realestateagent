<?php
declare(strict_types=1);
/**
 * Which AI model does what, per brokerage. Options below come from the owner's research on 2026-12-01 and are marked
 * "recheck": the app cannot verify a model ID exists until you press "Check my models" with a real key.
 * Retire dates come from OpenAI's deprecation page as read on that day.
 */
function model_catalog(): array {
    $r = fn($id, $label, $note = '', $retire = null, $extra = []) => $extra + ['id' => $id, 'label' => $label, 'note' => $note, 'retire' => $retire];
    $chat = [
        $r('gpt-6.1-terra', 'gpt-6.1-terra (recommended default)', '$1 in / $5 out per 1M tokens, recheck'),
        $r('gpt-6-luna', 'gpt-6-luna (budget)', '$0.10 / $0.50 per 1M tokens, recheck'),
        $r('gpt-6.2-sol', 'gpt-6.2-sol (premium)', '$2 / $10 per 1M tokens, recheck'),
        $r('gpt-4o-mini', 'gpt-4o-mini', 'retiring', '2027-01-14'),
        $r('gpt-4o', 'gpt-4o', 'retiring', '2027-01-14'),
        $r('gpt-4.1-mini', 'gpt-4.1-mini', 'retiring', '2027-01-14'),
        $r('gpt-4.1', 'gpt-4.1', 'retiring', '2027-01-14'),
    ];
    return [
        'chat' => $chat,
        'vision' => $chat,
        'stt' => [
            $r('gpt-transcribe', 'gpt-transcribe (recommended)', '$0.0045/min, recheck on real Egyptian voice notes'),
            $r('whisper-1', 'whisper-1', 'retiring', '2027-02-26'),
            $r('gpt-4o-transcribe', 'gpt-4o-transcribe', 'retiring', '2027-02-26'),
            $r('gpt-4o-mini-transcribe', 'gpt-4o-mini-transcribe', 'retiring', '2027-02-26'),
        ],
        'tts' => [
            $r('off', 'Text only (no voice replies)', 'safe choice, works with every provider', null, ['provider' => 'off']),
            $r('gemini-3.8-flash-lite-tts', 'Gemini gemini-3.8-flash-lite-tts', 'needs a Gemini key and ffmpeg on the server, experimental, recheck', null, ['provider' => 'gemini']),
            $r('tts-1', 'OpenAI tts-1', 'retiring', '2027-01-06', ['provider' => 'openai']),
            $r('gpt-4o-mini-tts', 'OpenAI gpt-4o-mini-tts', 'retiring', '2027-01-06', ['provider' => 'openai']),
        ],
        'embedding' => [
            $r('text-embedding-3-small', 'text-embedding-3-small (default)', '$0.02 per 1M tokens'),
            $r('text-embedding-3-large', 'text-embedding-3-large', 'better recall, costs more; needs "Reindex everything"'),
        ],
    ];
}
function model_defaults(): array {
    return ['chat' => 'gpt-4o-mini', 'vision' => 'gpt-4o-mini', 'stt' => 'whisper-1', 'tts' => 'tts-1', 'embedding' => 'text-embedding-3-small'];
}
/** The model ID in use for a purpose. Brokerage setting first, then config.php, then the built-in default. */
function model_for(array $b, string $kind): string {
    $col = ['chat' => 'chat_model', 'vision' => 'vision_model', 'stt' => 'stt_model', 'tts' => 'tts_model', 'embedding' => 'embedding_model'][$kind] ?? '';
    $v = $col !== '' ? trim((string)($b[$col] ?? '')) : '';
    if ($v !== '') return $v;
    $cfgKey = ['vision' => 'vision_model', 'stt' => 'transcribe_model', 'tts' => 'tts_model'][$kind] ?? '';
    return ($cfgKey !== '' ? (string)cfg($cfgKey, '') : '') ?: model_defaults()[$kind];
}
function tts_provider(array $b): string {
    $p = (string)($b['tts_provider'] ?? '');
    if (in_array($p, ['off', 'openai', 'gemini'], true)) return $p;
    return 'openai';
}
function model_retire_date(string $kind, string $id): ?string {
    foreach (model_catalog()[$kind] ?? [] as $m) if ($m['id'] === $id) return $m['retire'];
    return null;
}
/** Warnings for the dashboard and Diagnostics: retiring or soon-to-retire models still in use. */
function model_warnings(array $b): array {
    $out = [];
    foreach (['chat' => 'Chat', 'vision' => 'Image reading', 'stt' => 'Voice notes in', 'embedding' => 'Knowledge search'] as $k => $label) {
        $id = model_for($b, $k);
        if ($d = model_retire_date($k, $id)) {
            $days = (int)floor((strtotime($d) - time()) / 86400);
            $out[] = ['kind' => $k, 'label' => $label, 'model' => $id, 'date' => $d, 'days' => $days, 'expired' => $days < 0];
        }
    }
    if (tts_provider($b) === 'openai' && !empty($b['voice_reply'])) {
        $id = model_for($b, 'tts');
        if ($d = model_retire_date('tts', $id)) {
            $days = (int)floor((strtotime($d) - time()) / 86400);
            $out[] = ['kind' => 'tts', 'label' => 'Voice replies', 'model' => $id, 'date' => $d, 'days' => $days, 'expired' => $days < 0];
        }
    }
    return $out;
}
function gemini_key(array $b): ?string { return dec_secret($b['gemini_key_enc'] ?? null); }
function gemini_base(): string { return rtrim((string)cfg('gemini_base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/'); }

/** Live check of each configured model with one tiny request. Returns [label => [ok, detail]]. */
function check_models(array $b): array {
    $key = brokerage_openai_key($b);
    $res = [];
    if (!$key) return ['OpenAI key' => [false, 'No key saved']];
    $short = fn($r) => 'HTTP ' . $r['code'] . ' ' . mb_substr((string)($r['json']['error']['message'] ?? $r['error'] ?? ''), 0, 140);
    $r = http_json('POST', openai_base() . '/chat/completions', ['Authorization: Bearer ' . $key], ['model' => model_for($b, 'chat'), 'messages' => [['role' => 'user', 'content' => 'Reply with: ok']], 'max_tokens' => 5], 30);
    $res['Chat: ' . model_for($b, 'chat')] = [$r['code'] === 200, $r['code'] === 200 ? 'works' : $short($r)];
    if (model_for($b, 'vision') !== model_for($b, 'chat')) {
        $r = http_json('POST', openai_base() . '/chat/completions', ['Authorization: Bearer ' . $key], ['model' => model_for($b, 'vision'), 'messages' => [['role' => 'user', 'content' => 'Reply with: ok']], 'max_tokens' => 5], 30);
        $res['Images: ' . model_for($b, 'vision')] = [$r['code'] === 200, $r['code'] === 200 ? 'works' : $short($r)];
    }
    $r = http_json('POST', openai_base() . '/embeddings', ['Authorization: Bearer ' . $key], ['model' => model_for($b, 'embedding'), 'input' => 'ok'], 30);
    $res['Embeddings: ' . model_for($b, 'embedding')] = [$r['code'] === 200, $r['code'] === 200 ? 'works' : $short($r)];
    $res['Voice notes in: ' . model_for($b, 'stt')] = [null, 'Cannot be tested without an audio file. Send yourself a voice note on WhatsApp and check Diagnostics events.'];
    if (tts_provider($b) === 'gemini') $res['Voice replies: Gemini'] = [null, gemini_key($b) ? 'Test by sending a voice note to the number.' : 'No Gemini key saved, so voice replies fall back to text.'];
    return $res;
}
