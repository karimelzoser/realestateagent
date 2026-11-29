<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/* =====================================================================
 * Extraction: uploaded file -> UTF-8 text with light markdown structure
 * ===================================================================== */
function to_utf8(string $s): string {
    if (strncmp($s, "\xEF\xBB\xBF", 3) === 0) $s = substr($s, 3);
    if (mb_check_encoding($s, 'UTF-8')) return $s;
    $c = @mb_convert_encoding($s, 'UTF-8', 'Windows-1256');
    return is_string($c) && $c !== '' ? $c : (string)mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
}

function extract_text(string $filename, string $bytes): array {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, ['txt', 'md', 'csv', 'tsv', 'json', 'html', 'htm', 'docx', 'pdf'], true)) throw new RuntimeException("Unsupported file type .$ext. Use txt, md, csv, html, docx or pdf, or paste the text.");
    if (strlen($bytes) > 8 * 1024 * 1024) throw new RuntimeException('File is larger than 8 MB.');
    switch ($ext) {
        case 'docx': return ['text' => extract_docx($bytes), 'kind' => 'docx'];
        case 'pdf': return ['text' => extract_pdf($bytes), 'kind' => 'pdf'];
        case 'html': case 'htm':
            $t = to_utf8($bytes);
            $t = preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $t) ?? $t;
            $t = preg_replace('#<h([1-6])[^>]*>(.*?)</h\1>#is', "\n\n# $2\n\n", $t) ?? $t;
            $t = preg_replace('#</(p|div|li|tr|br|h\d)>|<br\s*/?>#i', "\n", $t) ?? $t;
            return ['text' => trim(html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'kind' => 'html'];
        case 'json':
            $j = json_decode(to_utf8($bytes), true);
            return ['text' => is_array($j) ? json_to_text($j) : to_utf8($bytes), 'kind' => 'json'];
        case 'csv': case 'tsv': return ['text' => to_utf8($bytes), 'kind' => $ext];
        default: return ['text' => to_utf8($bytes), 'kind' => 'text'];
    }
}

function json_to_text($j, string $prefix = ''): string {
    $out = '';
    if (!is_array($j)) return $prefix . ': ' . (string)$j . "\n";
    $isList = array_keys($j) === range(0, count($j) - 1);
    foreach ($j as $k => $v) {
        $label = $isList ? '' : (string)$k;
        if (is_array($v)) { $out .= ($isList ? "\n" : "\n## $label\n") . json_to_text($v, $label); }
        else $out .= ($label !== '' ? "$label: " : '') . (string)$v . "\n";
    }
    return $out;
}

function extract_docx(string $bytes): string {
    if (!class_exists('ZipArchive')) throw new RuntimeException('The PHP zip extension is not available; export the document as .txt instead.');
    $tmp = tempnam(sys_get_temp_dir(), 'dx');
    file_put_contents($tmp, $bytes);
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) { @unlink($tmp); throw new RuntimeException('Not a valid .docx file.'); }
    $xml = $zip->getFromName('word/document.xml'); $zip->close(); @unlink($tmp);
    if (!$xml) throw new RuntimeException('Empty .docx.');
    $out = '';
    if (!preg_match_all('#<w:p[ >].*?</w:p>#s', $xml, $paras)) return '';
    foreach ($paras[0] as $p) {
        $text = '';
        if (preg_match_all('#<w:t[^>]*>(.*?)</w:t>|<w:tab/>|<w:br/>#s', $p, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) $text .= isset($x[1]) ? html_entity_decode($x[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : ' ';
        }
        $text = trim($text);
        if ($text === '') { $out .= "\n"; continue; }
        if (preg_match('#<w:pStyle w:val="(?:Heading|heading|Title)(\d?)"#', $p, $hm)) $text = str_repeat('#', max(1, min(4, (int)($hm[1] ?: 1)))) . ' ' . $text;
        elseif (strpos($p, '<w:tc') !== false || strpos($p, '<w:tbl') !== false) { /* table cell paragraph */ }
        $out .= $text . "\n";
    }
    return trim($out);
}

function ascii85_decode(string $s): string {
    $s = preg_replace('/\s+/', '', $s) ?? $s; $s = preg_replace('/^<~/', '', $s); $s = substr($s, 0, strrpos($s, '~>') ?: strlen($s));
    $out = ''; $tuple = []; 
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $c = $s[$i];
        if ($c === 'z' && !$tuple) { $out .= "\0\0\0\0"; continue; }
        $tuple[] = ord($c) - 33;
        if (count($tuple) === 5) { $v = 0; foreach ($tuple as $t) $v = $v * 85 + $t; $out .= pack('N', $v & 0xFFFFFFFF); $tuple = []; }
    }
    if ($tuple) { $k = count($tuple); while (count($tuple) < 5) $tuple[] = 84; $v = 0; foreach ($tuple as $t) $v = $v * 85 + $t; $out .= substr(pack('N', $v & 0xFFFFFFFF), 0, $k - 1); }
    return $out;
}

/** Best-effort PDF text: handles Flate streams and simple (non-CID) fonts. Scanned or Arabic-encoded PDFs usually fail. */
function extract_pdf(string $bytes): string {
    if (strncmp($bytes, '%PDF', 4) !== 0) throw new RuntimeException('Not a valid PDF.');
    $text = '';
    if (preg_match_all('#stream\r?\n(.*?)\r?\n?endstream#s', $bytes, $m)) {
        foreach ($m[1] as $s) {
            if (substr(rtrim($s), -2) === '~>') $s = ascii85_decode($s);
            $d = @gzuncompress($s);
            if ($d === false) $d = @gzinflate(substr($s, 2));
            if ($d === false) $d = $s;
            if (strpos($d, 'BT') === false) continue;
            if (!preg_match_all('#BT(.*?)ET#s', $d, $bt)) continue;
            foreach ($bt[1] as $blk) {
                $line = '';
                if (preg_match_all('#\[(.*?)\]\s*TJ|\((.*?)(?<!\\\\)\)\s*Tj|(T\*|Td|TD|\'|")#s', $blk, $ops, PREG_SET_ORDER)) {
                    foreach ($ops as $o) {
                        if (!empty($o[3])) { $line .= "\n"; continue; }
                        if (!empty($o[1])) { preg_match_all('#\((.*?)(?<!\\\\)\)#s', $o[1], $parts); $line .= implode('', $parts[1]); }
                        elseif (isset($o[2]) && $o[2] !== '') $line .= $o[2];
                    }
                }
                $line = preg_replace_callback('#\\\\([0-7]{3}|.)#s', fn($x) => strlen($x[1]) === 3 ? chr(octdec($x[1])) : (['n' => "\n", 'r' => '', 't' => ' '][$x[1]] ?? $x[1]), $line) ?? $line;
                $text .= $line . "\n";
            }
        }
    }
    $text = trim(to_utf8($text));
    $letters = preg_match_all('/\p{L}/u', $text);
    if ($letters < 40) throw new RuntimeException('Could not read text from this PDF (scanned or custom-encoded). Export it as .docx or .txt, or paste the text.');
    $odd = preg_match_all('/[^\p{L}\p{N}\p{P}\p{Z}\n]/u', $text);
    if ($odd > $letters * 0.3) throw new RuntimeException('The PDF text is garbled (custom font encoding). Export it as .docx or .txt, or paste the text.');
    return $text;
}

/* =====================================================================
 * Structure-aware chunking
 * ===================================================================== */
function is_heading_line(string $l, ?string $next): ?array {
    $t = trim($l);
    if ($t === '' || mb_strlen($t) > 90) return null;
    if (preg_match('/^(#{1,4})\s+(.+)$/u', $t, $m)) return [strlen($m[1]), trim($m[2])];
    if (preg_match('/^(\d+(\.\d+)*)[\.\)]\s+\S.{0,70}$/u', $t, $m) && !preg_match('/[\.!\?؟]$/u', $t) && ($next === null || trim($next) === '' || mb_strlen(trim($next)) > mb_strlen($t))) return [2, $t];
    if (preg_match('/^[A-Z0-9][A-Z0-9 &\-\/]{3,60}$/', $t) && preg_match('/[A-Z]{3}/', $t)) return [2, $t];
    if (preg_match('/[:：]$/u', $t) && mb_strlen($t) < 60 && !preg_match('/^(q|س)\s*[:\.\)]/iu', $t)) return [3, rtrim($t, ":：")];
    if (preg_match('/\p{Arabic}/u', $t) && mb_strlen($t) < 45 && !preg_match('/[\.!\?؟,،:;]$/u', $t) && ($next === null || trim($next) === '') && !preg_match('/^(q|س)\s*[:\.\)]/iu', $t)) return [3, $t];
    return null;
}

/**
 * Returns [['heading'=>..., 'content'=>..., 'kind'=>...], ...]. Keeps FAQ pairs, table rows and CSV rows intact.
 */
function chunk_document(string $text, string $kind = 'text', int $target = 850, int $max = 1200): array {
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    if ($kind === 'csv' || $kind === 'tsv') return chunk_csv($text, $kind === 'tsv' ? "\t" : null);
    $lines = explode("\n", $text);
    $chunks = []; $heads = [1 => '', 2 => '', 3 => '', 4 => ''];
    $buf = []; $bufHeading = '';
    $headingPath = function () use (&$heads): string { return implode(' > ', array_filter($heads, fn($x) => $x !== '')); };
    $flush = function () use (&$buf, &$bufHeading, &$chunks, $target, $max) {
        $body = trim(implode("\n", $buf)); $buf = [];
        if ($body === '') return;
        foreach (split_long($body, $target, $max) as $piece) $chunks[] = ['heading' => $bufHeading, 'content' => $piece, 'kind' => 'text'];
    };
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $l = $lines[$i];
        $h = is_heading_line($l, $lines[$i + 1] ?? null);
        if ($h) {
            $flush();
            [$lvl, $title] = $h;
            for ($k = $lvl; $k <= 4; $k++) $heads[$k] = '';
            $heads[$lvl] = $title; $bufHeading = $headingPath();
            continue;
        }
        // FAQ pair: question line followed by answer lines until next question / blank-blank
        if (preg_match('/^\s*(?:q|س|question|السؤال)\s*[\.\):：\-]\s*(.+)$/iu', $l, $qm) || (preg_match('/[\?؟]\s*$/u', trim($l)) && mb_strlen(trim($l)) < 160 && trim($l) !== '' && isset($lines[$i + 1]) && trim($lines[$i + 1]) !== '' && !preg_match('/[\?؟]\s*$/u', trim($lines[$i + 1])))) {
            $flush();
            $q = isset($qm[1]) ? trim($qm[1]) : trim($l); $ans = [];
            $j = $i + 1;
            while ($j < $n) {
                $nl = $lines[$j];
                if (preg_match('/^\s*(?:q|س|question|السؤال)\s*[\.\):：\-]/iu', $nl)) break;
                if (trim($nl) === '' && isset($lines[$j + 1]) && trim($lines[$j + 1]) === '') break;
                if (trim($nl) === '' && isset($lines[$j + 1]) && preg_match('/[\?؟]\s*$/u', trim($lines[$j + 1]))) break;
                if (is_heading_line($nl, $lines[$j + 1] ?? null)) break;
                $ans[] = preg_replace('/^\s*(?:a|ج|answer|الجواب|الاجابة|الإجابة)\s*[\.\):：\-]\s*/iu', '', $nl);
                $j++;
            }
            $a = trim(implode("\n", $ans));
            if ($a !== '') { $chunks[] = ['heading' => $headingPath(), 'content' => "Q: $q\nA: $a", 'kind' => 'faq']; $i = $j - 1; continue; }
        }
        // table block: consecutive lines with pipes or tabs
        if (preg_match('/\|.*\||\t.*\t/u', $l)) {
            $flush();
            $tbl = []; $j = $i;
            while ($j < $n && preg_match('/\|.*\||\t.*\t/u', $lines[$j])) { if (!preg_match('/^\s*\|?[\s\-:\|]+\|?\s*$/', $lines[$j])) $tbl[] = trim($lines[$j]); $j++; }
            $i = $j - 1;
            $header = $tbl[0] ?? ''; $cur = [$header]; $len = mb_strlen($header);
            foreach (array_slice($tbl, 1) as $r) {
                if ($len + mb_strlen($r) > $max && count($cur) > 1) { $chunks[] = ['heading' => $headingPath(), 'content' => implode("\n", $cur), 'kind' => 'table']; $cur = [$header]; $len = mb_strlen($header); }
                $cur[] = $r; $len += mb_strlen($r);
            }
            if (count($cur) > 1 || $header !== '') $chunks[] = ['heading' => $headingPath(), 'content' => implode("\n", $cur), 'kind' => 'table'];
            continue;
        }
        if ($buf === [] ) $bufHeading = $headingPath();
        $buf[] = $l;
    }
    $flush();
    return $chunks;
}

function split_long(string $body, int $target, int $max): array {
    if (mb_strlen($body) <= $max) return [$body];
    $paras = preg_split("/\n{2,}/u", $body) ?: [$body];
    $out = []; $cur = '';
    foreach ($paras as $p) {
        $p = trim($p); if ($p === '') continue;
        while (mb_strlen($p) > $max) {   // split a giant paragraph on sentence ends
            $sents = preg_split('/(?<=[\.\!\?؟])\s+/u', $p) ?: [$p];
            $acc = ''; $rest = [];
            foreach ($sents as $k => $s) {
                if (mb_strlen($acc) + mb_strlen($s) > $target && $acc !== '') { $rest = array_slice($sents, $k); break; }
                $acc .= ($acc === '' ? '' : ' ') . $s;
            }
            if ($acc === '' || !$rest) { $acc = mb_substr($p, 0, $target); $rest = [mb_substr($p, $target)]; }
            if ($cur !== '') { $out[] = $cur; $cur = ''; }
            $out[] = $acc; $p = trim(implode(' ', $rest));
        }
        if (mb_strlen($cur) + mb_strlen($p) + 2 > $target && $cur !== '') {
            $out[] = $cur;
            // overlap: carry the last sentence of the previous chunk
            $s = preg_split('/(?<=[\.\!\?؟])\s+/u', $cur) ?: [];
            $last = $s ? end($s) : '';
            $cur = (mb_strlen($last) < 200 && $last !== '' ? $last . "\n\n" : '') . $p;
        } else $cur = $cur === '' ? $p : $cur . "\n\n" . $p;
    }
    if (trim($cur) !== '') $out[] = $cur;
    return $out;
}

function chunk_csv(string $text, ?string $delim): array {
    $text = to_utf8($text);
    $first = strtok($text, "\n") ?: '';
    $delim = $delim ?? (substr_count($first, ';') > substr_count($first, ',') ? ';' : ',');
    $fh = fopen('php://memory', 'r+'); fwrite($fh, $text); rewind($fh);
    $header = fgetcsv($fh, 0, $delim, '"', '\\');
    $chunks = [];
    if (!$header) return [];
    $header = array_map(fn($h) => trim((string)$h), $header);
    while (($r = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
        if (count($r) === 1 && trim((string)$r[0]) === '') continue;
        $parts = [];
        foreach ($header as $i => $h) { $v = trim((string)($r[$i] ?? '')); if ($v !== '') $parts[] = ($h !== '' ? "$h: " : '') . $v; }
        if ($parts) $chunks[] = ['heading' => '', 'content' => implode("\n", $parts), 'kind' => 'row'];
    }
    return $chunks;
}

/* =====================================================================
 * Embeddings (packed float32 in LONGBLOB) and vector math
 * ===================================================================== */
function brokerage_openai_key(array $b): ?string { return dec_secret($b['openai_key_enc'] ?? null); }
function openai_base(): string { return rtrim((string)cfg('openai_base_url', 'https://api.openai.com/v1'), '/'); }

function embed_texts(array $b, array $texts): ?array {
    $key = brokerage_openai_key($b);
    if (!$key || !$texts) return null;
    $out = [];
    foreach (array_chunk(array_values($texts), 64) as $batch) {
        $body = ['model' => $b['embedding_model'], 'input' => array_map(fn($t) => mb_substr($t, 0, 6000), $batch)];
        if (strpos((string)$b['embedding_model'], 'text-embedding-3') === 0 && (int)$b['embedding_dims'] > 0) $body['dimensions'] = (int)$b['embedding_dims'];
        $r = http_json('POST', openai_base() . '/embeddings', ['Authorization: Bearer ' . $key], $body, 60);
        if ($r['code'] !== 200 || !isset($r['json']['data'])) { log_event((int)$b['id'], 'error', 'Embeddings failed: HTTP ' . $r['code'] . ' ' . mb_substr($r['raw'], 0, 160)); return null; }
        $tmp = [];
        foreach ($r['json']['data'] as $d) $tmp[(int)$d['index']] = $d['embedding'];
        ksort($tmp);
        foreach ($tmp as $e) $out[] = $e;
    }
    return $out;
}
function pack_vec(array $v): string { return pack('g*', ...array_map('floatval', $v)); }
function unpack_vec(string $b): array { $a = unpack('g*', $b); return $a ? array_values($a) : []; }
function cosine(array $a, array $b): float {
    $dot = 0.0; $na = 0.0; $nb = 0.0; $n = min(count($a), count($b));
    for ($i = 0; $i < $n; $i++) { $x = $a[$i]; $y = $b[$i]; $dot += $x * $y; $na += $x * $x; $nb += $y * $y; }
    return ($na > 0 && $nb > 0) ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
}

/* =====================================================================
 * Indexing
 * ===================================================================== */
function detect_projects_in(int $bid, string $text, ?array $projects = null): array {
    $projects = $projects ?? rows('SELECT id, name, developer_id FROM projects WHERE brokerage_id=?', [$bid]);
    $found = [];
    $nt = ' ' . ar_normalize($text) . ' ';
    foreach ($projects as $p) { $n = ar_normalize($p['name']); if ($n !== '' && strpos($nt, ' ' . $n . ' ') !== false) $found[] = $p; }
    return $found;
}

function index_document(array $b, int $docId): int {
    $bid = (int)$b['id'];
    $doc = row('SELECT * FROM kb_docs WHERE id=? AND brokerage_id=?', [$docId, $bid]);
    if (!$doc) throw new RuntimeException('Document not found.');
    $ext = strtolower(pathinfo((string)$doc['source_name'], PATHINFO_EXTENSION));
    $projList = rows('SELECT id, name, developer_id FROM projects WHERE brokerage_id=?', [$bid]);
    $chunks = chunk_document($doc['raw_text'], in_array($ext, ['csv', 'tsv'], true) ? $ext : 'text');
    q('DELETE FROM kb_chunks WHERE doc_id=? AND brokerage_id=?', [$docId, $bid]);
    $prepared = [];
    foreach ($chunks as $i => $c) {
        $prefix = '[' . $doc['title'] . ($c['heading'] ? ' > ' . $c['heading'] : '') . "]\n";
        $embedText = $prefix . $c['content'];
        $projectId = $doc['project_id'] ? (int)$doc['project_id'] : null; $devId = $doc['developer_id'] ? (int)$doc['developer_id'] : null;
        if (!$projectId) {
            $det = detect_projects_in($bid, $c['content'] . ' ' . $c['heading'], $projList);
            if (count($det) === 1) { $projectId = (int)$det[0]['id']; $devId = $devId ?: ($det[0]['developer_id'] ? (int)$det[0]['developer_id'] : null); }
        }
        $prepared[] = ['ord' => $i, 'heading' => $c['heading'], 'content' => $c['content'], 'embedText' => $embedText,
                       'norm' => implode(' ', tokenize_rag($c['heading'] . ' ' . $c['content'] . ' ' . $doc['title'])),
                       'lang' => detect_language($c['content']), 'types' => detect_unit_types($c['content'] . ' ' . $c['heading']),
                       'price' => has_price($c['content']) ? 1 : 0, 'project' => $projectId, 'dev' => $devId];
    }
    $embs = $prepared ? embed_texts($b, array_column($prepared, 'embedText')) : null;
    foreach ($prepared as $i => $p) {
        q('INSERT INTO kb_chunks (brokerage_id, doc_id, ord, developer_id, project_id, heading, content, norm_text, language, unit_types, contains_price, embedding, emb_model) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
          [$bid, $docId, $p['ord'], $p['dev'], $p['project'], $p['heading'] ? mb_substr($p['heading'], 0, 300) : null, $p['content'], $p['norm'], $p['lang'], $p['types'] ?: null, $p['price'],
           $embs ? pack_vec($embs[$i]) : null, $embs ? $b['embedding_model'] . ':' . $b['embedding_dims'] : null]);
    }
    q('UPDATE kb_docs SET chunk_count=?, language=? WHERE id=? AND brokerage_id=?', [count($prepared), detect_language($doc['raw_text']), $docId, $bid]);
    return count($prepared);
}

function add_document(array $b, array $meta, string $text): array {
    $bid = (int)$b['id'];
    $text = trim($text);
    if (mb_strlen($text) < 20) throw new RuntimeException('The document is empty or too short.');
    if (mb_strlen($text) > 2000000) throw new RuntimeException('The document is too large (over 2 million characters).');
    $total = (int)q('SELECT COALESCE(SUM(chunk_count),0) FROM kb_docs WHERE brokerage_id=?', [$bid])->fetchColumn();
    if ($total > (int)cfg('max_chunks_per_brokerage', 5000)) throw new RuntimeException('This brokerage reached its chunk limit.');
    $pid = !empty($meta['project_id']) && row('SELECT id FROM projects WHERE id=? AND brokerage_id=?', [(int)$meta['project_id'], $bid]) ? (int)$meta['project_id'] : null;
    $did = !empty($meta['developer_id']) && row('SELECT id FROM developers WHERE id=? AND brokerage_id=?', [(int)$meta['developer_id'], $bid]) ? (int)$meta['developer_id'] : null;
    if ($pid && !$did) { $x = row('SELECT developer_id FROM projects WHERE id=? AND brokerage_id=?', [$pid, $bid]); $did = $x['developer_id'] ? (int)$x['developer_id'] : null; }
    $type = in_array($meta['doc_type'] ?? '', ['brochure', 'faq', 'policy', 'location', 'script', 'other'], true) ? $meta['doc_type'] : 'brochure';
    $asOf = !empty($meta['as_of_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$meta['as_of_date']) ? $meta['as_of_date'] : date('Y-m-d');
    q('INSERT INTO kb_docs (brokerage_id, developer_id, project_id, title, doc_type, source_name, as_of_date, raw_text) VALUES (?,?,?,?,?,?,?,?)',
      [$bid, $did, $pid, mb_substr(trim((string)($meta['title'] ?? '')) ?: 'Untitled', 0, 190), $type, mb_substr((string)($meta['source_name'] ?? ''), 0, 190) ?: null, $asOf, $text]);
    $docId = (int)db()->lastInsertId();
    $n = index_document($b, $docId);
    return ['doc_id' => $docId, 'chunks' => $n, 'embedded' => (bool)row('SELECT 1 AS x FROM kb_chunks WHERE doc_id=? AND brokerage_id=? AND embedding IS NOT NULL LIMIT 1', [$docId, $bid])];
}

/** Re-chunk and re-embed every document of one brokerage (e.g. after changing the embedding model or projects). */
function reindex_brokerage(array $b, int $offsetDoc = 0, int $limit = 5): array {
    $bid = (int)$b['id'];
    $docs = rows('SELECT id FROM kb_docs WHERE brokerage_id=? ORDER BY id LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offsetDoc, [$bid]);
    $n = 0;
    foreach ($docs as $d) $n += index_document($b, (int)$d['id']);
    $total = (int)q('SELECT COUNT(*) FROM kb_docs WHERE brokerage_id=?', [$bid])->fetchColumn();
    return ['processed' => count($docs), 'chunks' => $n, 'next' => $offsetDoc + count($docs), 'total' => $total, 'done' => $offsetDoc + count($docs) >= $total];
}

/* =====================================================================
 * Hybrid retrieval: BM25 (normalized + concept tokens) + vectors -> RRF -> heuristic rerank -> MMR dedupe
 * ===================================================================== */
function kb_search(array $b, string $query, array $opt = []): array {
    $bid = (int)$b['id'];
    $k = max(1, min(8, (int)($opt['k'] ?? 4)));
    $sql = 'SELECT c.id, c.doc_id, c.ord, c.heading, c.content, c.norm_text, c.language, c.unit_types, c.contains_price, c.project_id, c.developer_id, c.embedding, d.title, d.doc_type, d.as_of_date, d.source_name
            FROM kb_chunks c JOIN kb_docs d ON d.id=c.doc_id AND d.brokerage_id=c.brokerage_id WHERE c.brokerage_id=?';
    $params = [$bid];
    if (!empty($opt['project_id'])) { $sql .= ' AND (c.project_id=? OR c.project_id IS NULL)'; $params[] = (int)$opt['project_id']; }
    if (!empty($opt['doc_type'])) { $sql .= ' AND d.doc_type=?'; $params[] = $opt['doc_type']; }
    if (!empty($opt['language']) && in_array($opt['language'], ['ar', 'en'], true)) { $sql .= " AND (c.language=? OR c.language='mixed' OR c.language='other')"; $params[] = $opt['language']; }
    if (!empty($opt['unit_type'])) { $sql .= ' AND (c.unit_types IS NULL OR FIND_IN_SET(?, c.unit_types))'; $params[] = $opt['unit_type']; }
    $sql .= ' LIMIT ' . (int)cfg('max_chunks_per_brokerage', 5000);
    $chunks = rows($sql, $params);
    if (!$chunks) return ['results' => [], 'mode' => 'empty', 'query_tokens' => []];

    $qTokens = array_values(array_unique(tokenize_rag($query)));
    // --- BM25
    $N = count($chunks); $df = []; $lens = []; $tfs = [];
    foreach ($chunks as $i => $c) {
        $toks = explode(' ', $c['norm_text']); $lens[$i] = count($toks);
        $cnt = array_count_values($toks); $tfs[$i] = [];
        foreach ($qTokens as $t) if (isset($cnt[$t])) { $tfs[$i][$t] = $cnt[$t]; $df[$t] = ($df[$t] ?? 0) + 1; }
    }
    $avg = max(1.0, array_sum($lens) / max(1, $N)); $bm = [];
    foreach ($chunks as $i => $c) {
        $s = 0.0;
        foreach ($tfs[$i] as $t => $tf) {
            $idf = log(1 + ($N - $df[$t] + 0.5) / ($df[$t] + 0.5));
            $s += $idf * ($tf * 2.2) / ($tf + 1.2 * (0.25 + 0.75 * $lens[$i] / $avg));
        }
        if ($s > 0) $bm[$i] = $s;
    }
    arsort($bm);
    // --- vectors
    $vec = []; $mode = 'keyword';
    $hasEmb = false; foreach ($chunks as $c) if ($c['embedding'] !== null) { $hasEmb = true; break; }
    if ($hasEmb && ($qe = embed_texts($b, [$query])) !== null) {
        $mode = 'hybrid';
        foreach ($chunks as $i => $c) if ($c['embedding'] !== null) { $s = cosine($qe[0], unpack_vec($c['embedding'])); if ($s > 0.15) $vec[$i] = $s; }
        arsort($vec);
    }
    // --- reciprocal rank fusion
    $rrf = []; $rb = 0; $rv = 0;
    foreach ($bm as $i => $s) { $rrf[$i] = ($rrf[$i] ?? 0) + 1 / (60 + ++$rb); }
    foreach ($vec as $i => $s) { $rrf[$i] = ($rrf[$i] ?? 0) + 1 / (60 + ++$rv); }
    if (!$rrf) return ['results' => [], 'mode' => $mode, 'query_tokens' => $qTokens];
    $maxRrf = max($rrf);
    // --- heuristic reranker
    $qSet = array_flip($qTokens); $qBigrams = [];
    for ($i = 0; $i < count($qTokens) - 1; $i++) $qBigrams[] = $qTokens[$i] . ' ' . $qTokens[$i + 1];
    $mentioned = array_map(fn($p) => (int)$p['id'], detect_projects_in($bid, $query));
    $scored = [];
    foreach ($rrf as $i => $r) {
        $c = $chunks[$i];
        $toks = array_flip(explode(' ', $c['norm_text']));
        $overlap = $qSet ? count(array_intersect_key($qSet, $toks)) / count($qSet) : 0;
        $headT = array_flip(tokenize_rag((string)$c['heading']));
        $hOverlap = $qSet && $headT ? count(array_intersect_key($qSet, $headT)) / count($qSet) : 0;
        $bigram = 0; foreach ($qBigrams as $bg) if (strpos(' ' . $c['norm_text'] . ' ', ' ' . $bg . ' ') !== false) { $bigram = 1; break; }
        $score = 0.55 * ($r / $maxRrf) + 0.25 * $overlap + 0.10 * $hOverlap + 0.05 * $bigram;
        if ($c['project_id'] && in_array((int)$c['project_id'], $mentioned, true)) $score += 0.12;
        if ($c['doc_type'] === 'faq' && preg_match('/\?|؟|^(is|does|can|how|what|هل|كام|ايه|إيه|ازاي)/iu', $query)) $score += 0.04;
        $scored[$i] = $score;
    }
    arsort($scored);
    // --- MMR-style near-duplicate removal
    $picked = [];
    foreach ($scored as $i => $s) {
        $toksI = array_flip(explode(' ', $chunks[$i]['norm_text'])); $dup = false;
        foreach ($picked as $j) {
            $toksJ = array_flip(explode(' ', $chunks[$j]['norm_text']));
            $inter = count(array_intersect_key($toksI, $toksJ)); $uni = count($toksI) + count($toksJ) - $inter;
            if ($uni > 0 && $inter / $uni > 0.8) { $dup = true; break; }
        }
        if (!$dup) $picked[] = $i;
        if (count($picked) >= $k) break;
    }
    $results = []; $n = 0;
    foreach ($picked as $i) {
        $c = $chunks[$i]; $n++;
        [$safe, $removed] = redact_prices($c['content']);
        $results[] = ['cite' => 'S' . $n, 'chunk_id' => (int)$c['id'], 'doc_id' => (int)$c['doc_id'], 'source' => $c['title'], 'section' => $c['heading'], 'doc_type' => $c['doc_type'],
                      'as_of' => $c['as_of_date'], 'language' => $c['language'], 'project_id' => $c['project_id'] ? (int)$c['project_id'] : null,
                      'text' => $safe, 'prices_omitted' => $removed, 'original_has_price' => (bool)$c['contains_price'],
                      'score' => round($scored[$i], 4), 'bm25' => round($bm[$i] ?? 0, 3), 'vector' => round($vec[$i] ?? 0, 3)];
    }
    return ['results' => $results, 'mode' => $mode, 'query_tokens' => $qTokens];
}
