<?php
declare(strict_types=1);
/**
 * Persistent lead memory: structured facts plus a rolling summary.
 * This is what makes the assistant feel continuous across sessions, channel switches and handoffs,
 * and it lives in MySQL so shared hosting needs no Redis.
 */
require_once __DIR__ . '/models.php';
require_once __DIR__ . '/inbox.php';

function fact_set(int $bid, int $leadId, string $k, string $v, string $source = 'ai', int $confidence = 80): void {
    $k = mb_substr(preg_replace('/[^a-z0-9_]/', '_', mb_strtolower($k)) ?? '', 0, 60);
    $v = mb_substr(trim($v), 0, 500);
    if ($k === '' || $v === '') return;
    q('INSERT INTO lead_facts (brokerage_id, lead_id, k, v, source, confidence) VALUES (?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE v=VALUES(v), source=VALUES(source), confidence=GREATEST(confidence, VALUES(confidence))',
      [$bid, $leadId, $k, $v, $source, max(0, min(100, $confidence))]);
}

function facts_get(int $bid, int $leadId): array {
    $out = [];
    foreach (rows('SELECT k, v FROM lead_facts WHERE brokerage_id=? AND lead_id=? ORDER BY updated_at DESC', [$bid, $leadId]) as $r) $out[$r['k']] = $r['v'];
    return $out;
}

function memory_get(int $bid, int $leadId): array {
    $m = row('SELECT * FROM lead_memory WHERE lead_id=? AND brokerage_id=?', [$leadId, $bid]);
    return $m ?: ['lead_id' => $leadId, 'summary' => null, 'msg_count' => 0, 'updated_at' => null];
}

/** One compact block for the prompt: facts + summary. */
function memory_block(int $bid, array $lead): string {
    $facts = facts_get($bid, (int)$lead['id']);
    $mem = memory_get($bid, (int)$lead['id']);
    $known = array_filter([
        'name' => $lead['name'], 'purpose' => $lead['purpose'], 'areas' => $lead['areas'], 'unit_type' => $lead['unit_type'],
        'budget_min' => $lead['budget_min'], 'budget_max' => $lead['budget_max'], 'payment_mode' => $lead['payment_mode'],
        'down_payment' => $lead['down_payment'], 'timeline' => $lead['timeline'],
    ], fn($v) => $v !== null && $v !== '');
    $parts = [];
    if ($known) $parts[] = 'Profile: ' . json_encode($known, JSON_UNESCAPED_UNICODE);
    if ($facts) $parts[] = 'Facts learned: ' . json_encode($facts, JSON_UNESCAPED_UNICODE);
    if (!empty($mem['summary'])) $parts[] = 'Earlier conversation summary: ' . $mem['summary'];
    return $parts ? implode("\n", $parts) : 'No stored profile yet.';
}

/**
 * Refresh the summary and facts from the conversation so far.
 * Runs on the cheap model, only every few messages, so it stays affordable on shared hosting.
 */
function memory_refresh(array $b, array $lead, array $conv, bool $force = false): void {
    $bid = (int)$b['id']; $lid = (int)$lead['id'];
    $mem = memory_get($bid, $lid);
    $count = (int)val('SELECT COUNT(*) FROM messages WHERE brokerage_id=? AND conversation_id=? AND kind<>"reaction"', [$bid, (int)$conv['id']], 0);
    if (!$force && $count - (int)$mem['msg_count'] < 6) return;
    $key = brokerage_openai_key($b);
    if (!$key) return;
    $msgs = rows('SELECT direction, sender, kind, body, transcript FROM messages WHERE brokerage_id=? AND conversation_id=? AND kind NOT IN ("reaction","system") ORDER BY id DESC LIMIT 40', [$bid, (int)$conv['id']]);
    if (count($msgs) < 4) return;
    $msgs = array_reverse($msgs);
    $lines = [];
    foreach ($msgs as $m) {
        $who = $m['direction'] === 'in' ? 'Lead' : ($m['sender'] === 'human' ? 'Consultant' : 'Assistant');
        $t = $m['kind'] === 'voice' ? '[voice] ' . ($m['transcript'] ?: '') : $m['body'];
        $lines[] = $who . ': ' . mb_substr((string)$t, 0, 400);
    }
    $facts = facts_get($bid, $lid);
    $prompt = "Summarise this real-estate sales conversation for the next agent who reads it.\n"
        . "Return JSON only: {\"summary\":\"<=60 words, what the lead wants, budget, area, stage, objections, next step\",\"facts\":{\"key\":\"value\"}}\n"
        . "Facts must be only what the lead actually said (budget, area, unit type, purpose, timeline, family size, employer, objections, preferred contact time). Never invent.\n\n"
        . 'Known facts: ' . json_encode($facts, JSON_UNESCAPED_UNICODE) . "\n\n" . implode("\n", $lines);
    $r = http_json('POST', openai_base() . '/chat/completions', ['Authorization: Bearer ' . $key],
        ['model' => model_for($b, 'chat'), 'temperature' => 0.2, 'max_tokens' => 400,
         'messages' => [['role' => 'system', 'content' => 'You compress sales conversations into structured memory. Output JSON only.'],
                        ['role' => 'user', 'content' => $prompt]]], 45);
    if ($r['code'] !== 200) return;
    $txt = trim((string)($r['json']['choices'][0]['message']['content'] ?? ''));
    $txt = preg_replace('/^```(?:json)?|```$/m', '', $txt) ?? $txt;
    $j = json_decode(trim($txt), true);
    if (!is_array($j)) return;
    $summary = mb_substr((string)($j['summary'] ?? ''), 0, 1200);
    if ($summary !== '') {
        q('INSERT INTO lead_memory (lead_id, brokerage_id, summary, msg_count) VALUES (?,?,?,?)
           ON DUPLICATE KEY UPDATE summary=VALUES(summary), msg_count=VALUES(msg_count)', [$lid, $bid, $summary, $count]);
    }
    foreach (($j['facts'] ?? []) as $k => $v) {
        if (!is_scalar($v) || (string)$v === '') continue;
        fact_set($bid, $lid, (string)$k, (string)$v, 'ai', 70);
    }
    $mem = memory_get($bid, $lid);
    if ($summary !== '' && $mem['summary'] !== $summary) activity($bid, $lid, null, 'memory', 'Conversation memory updated');
}
