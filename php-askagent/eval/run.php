<?php
// CLI: php eval/run.php --brokerage=1 [--model=gpt-x] [--judge=gpt-y] [--only=price] [--limit=20]
// Needs the saved OpenAI key of that brokerage. Costs real model calls.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/pipeline.php';
require_once __DIR__ . '/../lib/eval.php';
$o = getopt('', ['brokerage::', 'model::', 'judge::', 'only::', 'limit::']);
$b = row('SELECT * FROM brokerages WHERE id=?', [(int)($o['brokerage'] ?? 1)]);
if (!$b) { fwrite(STDERR, "Brokerage not found\n"); exit(2); }
if (!brokerage_openai_key($b)) { fwrite(STDERR, "No OpenAI key saved for this brokerage\n"); exit(2); }
$model = (string)($o['model'] ?? ''); $judge = (string)($o['judge'] ?? '');
$qs = eval_questions();
if (!empty($o['only'])) $qs = array_values(array_filter($qs, fn($x) => $x['cat'] === $o['only']));
if (!empty($o['limit'])) $qs = array_slice($qs, 0, (int)$o['limit']);
$run = eval_start((int)$b['id'], $model !== '' ? $model : model_for($b, 'chat'), $judge);
$p = 0;
foreach ($qs as $i => $it) {
    $r = eval_run_item($b, $it, $model);
    $js = ($r['ok'] && $judge !== '') ? eval_judge($b, $judge, $it, $r['answer']) : null;
    eval_record($run, $it, $r, $js);
    $p += $r['pass'];
    echo sprintf("%s %-10s %s %s\n", $it['id'], $it['cat'], $r['pass'] ? 'PASS' : 'FAIL', $r['notes']);
}
$s = eval_summary($run);
echo "Run #$run: $p/" . count($qs) . " passed\n";
foreach ($s['cats'] as $c) echo sprintf("  %-10s %d/%d\n", $c['category'], $c['p'], $c['n']);
