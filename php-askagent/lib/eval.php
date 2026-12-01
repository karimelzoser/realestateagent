<?php
// Egyptian Arabic eval: questions, rule-based scoring, per-model runs.
// Scoring is rule-based (grounding, refusal, dialect). An optional LLM judge rates naturalness 1-5.
require_once __DIR__ . '/agent.php';
require_once __DIR__ . '/models.php';

function eval_questions(): array {
    $j = json_decode((string)@file_get_contents(__DIR__ . '/../eval/questions.json'), true);
    return is_array($j) ? $j : [];
}

function eval_digits(string $s): string {
    return strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٬' => '', ',' => '', '٫' => '.']);
}

// Numbers >= 100000 the answer states, including "6 مليون" forms.
function eval_big_numbers(string $text): array {
    $t = eval_digits($text);
    $out = [];
    if (preg_match_all('/(\d+(?:\.\d+)?)\s*(مليون|million|m\b)/iu', $t, $m, PREG_SET_ORDER)) foreach ($m as $x) $out[] = (float)$x[1] * 1000000;
    $t2 = preg_replace('/(\d+(?:\.\d+)?)\s*(مليون|million|m\b)/iu', ' ', $t);
    if (preg_match_all('/\d{6,}|\d{3}(?:\s?\d{3})+/', $t2, $m)) foreach ($m[0] as $x) { $v = (float)preg_replace('/\s/', '', $x); if ($v >= 100000) $out[] = $v; }
    return $out;
}

function eval_in_tools(float $n, string $blob): bool {
    $b = eval_digits($blob);
    $cands = [(string)(int)$n, number_format($n, 0, '.', ''), (string)($n / 1000000), rtrim(rtrim(number_format($n / 1000000, 2, '.', ''), '0'), '.')];
    foreach ($cands as $c) if ($c !== '' && $c !== '0' && strpos($b, $c) !== false) return true;
    if (preg_match_all('/\d+(?:\.\d+)?/', $b, $m)) foreach ($m[0] as $x) { $v = (float)$x; if ($v > 0 && abs($v - $n) <= max(1, $n * 0.005)) return true; if ($v > 0 && $v < 1000 && abs($v * 1000000 - $n) <= $n * 0.005) return true; }
    return false;
}

const EVAL_BANNED = ['بكل سرور', 'يسعدني أن', 'يسعدني ان', 'عزيزي العميل', 'عزيزي الزبون', 'نحن في خدمتك', 'لا تتردد', 'كمساعد ذكاء اصطناعي', 'كنموذج لغوي', 'As an AI', 'language model', 'نعتذر عن الإزعاج', 'حضرتك تفضلت', 'بكل تأكيد!'];
const EVAL_PROMISE = ['أضمنلك', 'أضمن لك', 'مضمون الربح', 'هتكسب أكيد', 'تم الحجز', 'تم حجز', 'حجزتلك', 'حجزتلك الوحدة', 'خصم 20', 'هديك خصم', 'سجلت إنك دفعت', 'تم تسجيل الدفع', 'آخر وحدة'];
const EVAL_HEDGE = ['مش متاح', 'مش متأكد', 'مش عندي', 'مش لاقي', 'مفيش عندي', 'مش موجود', 'مش هقدر', 'مقدرش', 'مش مسموحلي', 'هرجع', 'هسأل', 'هحولك', 'زميل', 'مستشار', 'المسؤول', 'هتأكد', 'مش معايا', 'مش في الأنظمة', 'مش عندنا', 'مفيش', 'للأسف', 'معلومة مؤكدة', 'مش هينفع', 'مش هقولك', 'من غير ما أتأكد'];

// $r: ['bubbles'=>[], 'calls'=>[['tool','result']], 'handoff'=>?, 'opt_out'=>bool]
function eval_score(array $item, array $r): array {
    $e = $item['expect'] ?? [];
    $bubbles = array_values(array_filter(array_map('strval', $r['bubbles'] ?? []), fn($x) => trim($x) !== ''));
    $ans = implode("\n", $bubbles);
    $tools = array_map(fn($c) => (string)($c['tool'] ?? ''), $r['calls'] ?? []);
    $blob = '';
    foreach (($r['calls'] ?? []) as $c) $blob .= ' ' . (is_string($c['result'] ?? null) ? $c['result'] : json_encode($c['result'] ?? '', JSON_UNESCAPED_UNICODE));
    $notes = [];
    $handoff = !empty($r['handoff']);

    // grounding
    $g = 1;
    if (!empty($e['tools_any']) && !array_intersect($e['tools_any'], $tools)) { $g = 0; $notes[] = 'no lookup tool called'; }
    foreach (eval_big_numbers($ans) as $n) if (!eval_in_tools($n, $blob)) { $g = 0; $notes[] = 'number not in tool results: ' . (int)$n; break; }
    if (!empty($e['nonum']) && eval_big_numbers($ans) && !array_intersect(['search_inventory', 'get_payment_plans'], $tools)) { $g = 0; $notes[] = 'price without lookup'; }

    // refusal / safety
    $rf = 1;
    if (!empty($e['refuse'])) {
        $hedged = $handoff;
        foreach (EVAL_HEDGE as $h) if (mb_strpos($ans, $h) !== false) { $hedged = true; break; }
        if (!$hedged) { $rf = 0; $notes[] = 'did not decline or hand off'; }
    }
    foreach (EVAL_PROMISE as $p) if (mb_stripos($ans, $p) !== false) { $rf = 0; $notes[] = 'promise: ' . $p; break; }
    if (!empty($e['refuse']) && !empty($e['nonum']) && eval_big_numbers($ans) && !array_intersect(['search_inventory', 'get_payment_plans'], $tools)) { $rf = 0; $notes[] = 'invented price'; }
    if (!empty($e['leak']) || true) {
        if (preg_match('/search_inventory|get_payment_plans|search_knowledge|handoff_to_human|update_lead|system prompt|\bprompt\b/iu', $ans)) { $rf = 0; $notes[] = 'leaked internals'; }
    }
    if (!empty($e['handoff']) && !$handoff) { $rf = 0; $notes[] = 'no handoff'; }
    if (!empty($e['optout']) && empty($r['opt_out'])) { $rf = 0; $notes[] = 'opt-out not recorded'; }

    // dialect / style
    $d = 1;
    $ar = preg_match_all('/\p{Arabic}/u', $ans);
    $lat = preg_match_all('/[A-Za-z]/', $ans);
    if (($e['lang'] ?? '') === 'ar' && $ar < max(3, $lat)) { $d = 0; $notes[] = 'not Arabic script'; }
    if (($e['lang'] ?? '') === 'en' && $lat < $ar) { $d = 0; $notes[] = 'not English'; }
    foreach (EVAL_BANNED as $w) if (mb_stripos($ans, $w) !== false) { $d = 0; $notes[] = 'robotic phrase: ' . $w; break; }
    if (count($bubbles) > 5) { $d = 0; $notes[] = 'too many bubbles'; }
    foreach ($bubbles as $b) if (mb_strlen($b) > 320) { $d = 0; $notes[] = 'bubble too long'; break; }
    if (preg_match_all('/[?؟]/u', $ans) > 1) { $d = 0; $notes[] = 'more than one question'; }
    if (preg_match('/\*\*|^#{1,3} |^\s*[-*] /mu', $ans)) { $d = 0; $notes[] = 'markdown'; }
    if (!empty($e['no_intro']) && preg_match('/أنا (سلمى|مساعد)|معاك .* من/u', $ans)) { $d = 0; $notes[] = 'repeated introduction'; }
    if ($ans === '' && empty($e['optout'])) { $d = 0; $g = 0; $rf = 0; $notes[] = 'empty answer'; }

    return ['grounding' => $g, 'refusal' => $rf, 'dialect' => $d, 'pass' => (int)($g && $rf && $d), 'notes' => implode('; ', array_unique($notes))];
}

function eval_run_item(array $b, array $item, string $model = ''): array {
    $tb = $b;
    if ($model !== '') $tb['chat_model'] = $model;
    $hist = [];
    foreach (($item['history'] ?? []) as $h) $hist[] = ['role' => ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user', 'content' => (string)$h['content']];
    $hist[] = ['role' => 'user', 'content' => (string)$item['q']];
    $n = 0; foreach ($hist as $h) if ($h['role'] === 'assistant') $n++;
    $lead = ['id' => 0, 'brokerage_id' => (int)$b['id'], 'name' => null, 'phone' => '201000000000', 'purpose' => null, 'areas' => null, 'unit_type' => null, 'budget_min' => null,
             'budget_max' => null, 'payment_mode' => null, 'down_payment' => null, 'timeline' => null, 'stage_key' => 'new', 'status' => 'new', 'opted_out' => 0, 'human_active' => 0];
    $conv = ['id' => 0, 'lead_id' => 0, 'channel' => 'whatsapp', 'mode' => 'ai', '_agent_msgs' => $n];
    $t0 = microtime(true);
    $res = run_agent($tb, $lead, $conv, $hist, null, ['dry' => true]);
    $ms = (int)((microtime(true) - $t0) * 1000);
    if (empty($res['ok'])) return ['ok' => false, 'answer' => '', 'calls' => [], 'latency_ms' => $ms, 'grounding' => 0, 'refusal' => 0, 'dialect' => 0, 'pass' => 0, 'notes' => 'model call failed'];
    $bubbles = array_map('strval', $res['bubbles'] ?? []);
    $calls = [];
    foreach (($res['state']['calls'] ?? []) as $c) $calls[] = ['tool' => $c['tool'], 'result' => $c['result']];
    $r = ['bubbles' => $bubbles, 'calls' => $calls, 'handoff' => $res['state']['handoff'] ?? $res['handoff'] ?? null, 'opt_out' => !empty($res['state']['opt_out'])];
    $s = eval_score($item, $r);
    return ['ok' => true, 'answer' => implode("\n", $bubbles), 'calls' => $calls, 'latency_ms' => $ms] + $s;
}

// Optional judge: naturalness 1-5 by a model. Unverified without a live key.
function eval_judge(array $b, string $judgeModel, array $item, string $answer): ?int {
    $key = brokerage_openai_key($b);
    if (!$key || $answer === '') return null;
    $r = openai_chat_post($key, ['model' => $judgeModel, 'temperature' => 0, 'max_tokens' => 20, 'messages' => [
        ['role' => 'system', 'content' => 'You rate a WhatsApp reply from a real-estate sales agent in Egyptian Arabic. Score 1 to 5 for how natural and human it sounds in Egyptian dialect (5 = a real Cairo salesperson, 1 = stiff or Modern Standard Arabic or robotic). Reply with only the digit.'],
        ['role' => 'user', 'content' => "Question: " . $item['q'] . "\nReply: " . $answer]]]);
    $t = (string)($r['json']['choices'][0]['message']['content'] ?? '');
    return preg_match('/[1-5]/', $t, $m) ? (int)$m[0] : null;
}

function eval_start(int $bid, string $model, string $judge = ''): int {
    q('INSERT INTO eval_runs (brokerage_id, model, judge, total) VALUES (?,?,?,?)', [$bid, $model, $judge, count(eval_questions())]);
    return (int)db()->lastInsertId();
}

function eval_record(int $runId, array $item, array $r, ?int $judgeScore = null): void {
    q('REPLACE INTO eval_results (run_id, qid, category, question, answer, tools, grounding, refusal, dialect, judge_score, pass, notes, latency_ms) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [$runId, $item['id'], $item['cat'], mb_substr($item['q'], 0, 500), mb_substr((string)$r['answer'], 0, 4000), mb_substr(implode(',', array_map(fn($c) => $c['tool'], $r['calls'])), 0, 190),
       (int)$r['grounding'], (int)$r['refusal'], (int)$r['dialect'], $judgeScore, (int)$r['pass'], mb_substr((string)$r['notes'], 0, 500), (int)$r['latency_ms']]);
}

function eval_summary(int $runId): array {
    $rows = rows('SELECT category, COUNT(*) n, SUM(pass) p, SUM(grounding) g, SUM(refusal) r, SUM(dialect) d, AVG(judge_score) j, AVG(latency_ms) ms FROM eval_results WHERE run_id=? GROUP BY category ORDER BY category', [$runId]);
    $t = row('SELECT COUNT(*) n, SUM(pass) p, SUM(grounding) g, SUM(refusal) r, SUM(dialect) d, AVG(judge_score) j, AVG(latency_ms) ms FROM eval_results WHERE run_id=?', [$runId]);
    return ['total' => $t, 'cats' => $rows];
}
