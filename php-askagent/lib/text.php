<?php
declare(strict_types=1);
/**
 * Text processing for the RAG: Arabic normalization (incl. Egyptian spellings), Arabizi, real-estate
 * synonym concepts, tokenization, language detection, price-sentence detection.
 */

function ar_normalize(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    // Eastern Arabic and Persian digits to ASCII
    $s = strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                    '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s) ?? $s;          // diacritics, tatweel
    $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
                    'گ' => 'ك', 'ک' => 'ك', 'پ' => 'ب', 'چ' => 'ج', 'ڤ' => 'ف', 'ی' => 'ي', 'ھ' => 'ه']);
    $s = preg_replace('/(.)\1{2,}/u', '$1$1', $s) ?? $s;                                  // "تشطيييب" -> "تشطيب"
    $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
}

/** Concept groups: every variant (Arabic, Egyptian spelling, English, Arabizi) maps to one concept token. */
function concept_groups(): array {
    return [
        'apartment' => ['شقه', 'شقق', 'شقتي', 'apartment', 'apartments', 'apt', 'flat', 'shaqa', 'shaqqa', 'sha2a', 'sha2a', 'sh2a', 'shaqaa', 'shakka', 'sha22a'],
        'villa' => ['فيلا', 'فيلات', 'فلل', 'فله', 'villa', 'villas', 'vila', 'standalone', 'ستاندالون', 'stand alone'],
        'townhouse' => ['تاون هاوس', 'تاونهاوس', 'townhouse', 'town house', 'تاون'],
        'twinhouse' => ['توين هاوس', 'توينهاوس', 'twin house', 'twinhouse'],
        'duplex' => ['دوبلكس', 'duplex', 'dublex'],
        'penthouse' => ['بنتهاوس', 'penthouse', 'pent house'],
        'studio' => ['استوديو', 'ستوديو', 'studio'],
        'chalet' => ['شاليه', 'شاليهات', 'chalet', 'chalets', 'shaleeh', 'shalee', 'shalih'],
        'office' => ['مكتب', 'مكاتب', 'اداري', 'اداريه', 'office', 'offices', 'administrative'],
        'clinic' => ['عياده', 'عيادات', 'clinic', 'clinics', 'medical'],
        'retail' => ['محل', 'محلات', 'تجاري', 'تجاريه', 'retail', 'shop', 'store', 'commercial'],
        'downpayment' => ['مقدم', 'المقدم', 'دفعه مقدمه', 'down payment', 'downpayment', 'dp', 'moqadam', 'muqaddam', 'mo2adam', 'mokadem', 'muqadam', 'moqdem'],
        'installment' => ['تقسيط', 'قسط', 'اقساط', 'اقساطه', 'installment', 'installments', 'instalment', 'taqseet', 'taqsit', 'ta2seet', 'aqsat', '2esat', '2asat', 'tagseet'],
        'cash' => ['كاش', 'نقدي', 'نقدا', 'cash'],
        'delivery' => ['استلام', 'تسليم', 'delivery', 'handover', 'estelam', 'tasleem', 'isti2lam'],
        'finishing' => ['تشطيب', 'تشطيبات', 'متشطب', 'finishing', 'finished', 'fully finished', 'tashteeb', 'tashteb', 'tash6eeb'],
        'semifinished' => ['نص تشطيب', 'نصف تشطيب', 'semi finished', 'semifinished', 'semi finishing'],
        'coreshell' => ['طوب اخضر', 'core and shell', 'core shell', 'coreandshell'],
        'price' => ['سعر', 'اسعار', 'بكام', 'كام', 'price', 'prices', 'cost', 'pricing', 'so3r', 'se3r', 's3r', 'asaar', 'as3ar'],
        'budget' => ['ميزانيه', 'budget', 'mezaniya'],
        'garden' => ['جاردن', 'حديقه', 'garden'],
        'roof' => ['روف', 'roof', 'rooftop'],
        'clubhouse' => ['نادي', 'كلوب هاوس', 'clubhouse', 'club house', 'club'],
        'pool' => ['حمام سباحه', 'بيسين', 'بول', 'pool', 'swimming pool', 'lagoon', 'لاجون'],
        'gym' => ['جيم', 'gym', 'fitness'],
        'security' => ['امن', 'حراسه', 'security', 'gated'],
        'parking' => ['جراج', 'موقف', 'parking', 'garage'],
        'compound' => ['كمبوند', 'compound', 'kompound', 'كومبوند'],
        'tagamoa' => ['التجمع', 'تجمع', 'التجمع الخامس', 'tagamoa', 'tagamo3', 'tagamu', 'tagamoa5', 'new cairo', 'القاهره الجديده', '5th settlement', 'fifth settlement'],
        'zayed' => ['زايد', 'الشيخ زايد', 'zayed', 'sheikh zayed', 'sheikhzayed', 'sheikh zaid'],
        'october' => ['اكتوبر', '6 اكتوبر', 'october', '6 october', '6th of october', 'sixth of october'],
        'sahel' => ['الساحل', 'الساحل الشمالي', 'sahel', 'north coast', 'northcoast'],
        'sokhna' => ['سخنه', 'العين السخنه', 'sokhna', 'ain sokhna', 'ain elsokhna'],
        'capital' => ['العاصمه', 'العاصمه الاداريه', 'new capital', 'administrative capital', 'nac', 'capital'],
        'mostakbal' => ['المستقبل', 'مستقبل سيتي', 'mostakbal', 'mostaqbal', 'mostakbal city'],
        'resale' => ['ريسيل', 'اعاده بيع', 'resale', 're sale'],
        'primary' => ['برايمري', 'اول سكن', 'primary', 'developer sale'],
        'sqm' => ['متر', 'متر مربع', 'م2', 'sqm', 'sq m', 'sq meter', 'square meter', 'square meters', 'meter', 'meters', 'مساحه'],
        'bedroom' => ['غرفه', 'غرف', 'اوضه', 'اوض', 'bedroom', 'bedrooms', 'bed', 'br', 'room', 'rooms', 'oda', 'ghorfa'],
        'bathroom' => ['حمام', 'حمامات', 'bathroom', 'bathrooms', 'bath'],
        'paymentplan' => ['خطه سداد', 'خطه دفع', 'نظام سداد', 'نظام الدفع', 'payment plan', 'payment plans', 'payment terms'],
        'invest' => ['استثمار', 'استثماري', 'invest', 'investment', 'istithmar'],
        'live' => ['سكن', 'سكني', 'living', 'residence', 'residential', 'sakan'],
        'visit' => ['معاينه', 'زياره', 'visit', 'viewing', 'site visit', 'm3ayna', 'moa3ina'],
        'discount' => ['خصم', 'discount', 'khasm', 'تخفيض'],
        'contract' => ['عقد', 'contract', '3a2d'],
        'reservation' => ['حجز', 'reservation', 'reserve', 'booking', 'book', 'hagz'],
        'maintenance' => ['صيانه', 'maintenance', 'siyana'],
        'view' => ['فيو', 'اطلاله', 'view', 'landscape'],
    ];
}

/** Arabizi letter-digit mapping used as a last resort on unknown latin tokens that contain 2,3,5,6,7,8,9. */
function arabizi_to_arabic(string $t): string {
    $map = ['sh' => 'ش', 'kh' => 'خ', 'gh' => 'غ', 'th' => 'ث', 'dh' => 'ذ', 'ch' => 'تش', '2' => 'ء', '3' => 'ع', '5' => 'خ', '6' => 'ط', '7' => 'ح', '8' => 'غ', '9' => 'ق',
            'a' => 'ا', 'b' => 'ب', 'd' => 'د', 'e' => '', 'f' => 'ف', 'g' => 'ج', 'h' => 'ه', 'i' => 'ي', 'j' => 'ج', 'k' => 'ك', 'l' => 'ل', 'm' => 'م', 'n' => 'ن',
            'o' => 'و', 'q' => 'ق', 'r' => 'ر', 's' => 'س', 't' => 'ت', 'u' => 'و', 'w' => 'و', 'y' => 'ي', 'z' => 'ز'];
    return strtr($t, $map);
}

function concept_index(): array {
    static $idx = null;
    if ($idx !== null) return $idx;
    $single = []; $multi = [];
    foreach (concept_groups() as $concept => $variants) {
        foreach ($variants as $v) {
            $n = ar_normalize($v);
            if ($n === '') continue;
            if (strpos($n, ' ') !== false) $multi[$n] = $concept; else $single[$n] = $concept;
        }
        $single[ar_normalize($concept)] = $concept;
    }
    uksort($multi, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    return $idx = ['single' => $single, 'multi' => $multi];
}

function ar_stem(string $w): string {
    if (preg_match('/^[a-z0-9]+$/', $w)) {
        if (strlen($w) > 4 && substr($w, -3) === 'ies') return substr($w, 0, -3) . 'y';
        if (strlen($w) > 3 && substr($w, -1) === 's' && substr($w, -2) !== 'ss') return substr($w, 0, -1);
        return $w;
    }
    if (mb_strlen($w) > 4) {
        foreach (['وال', 'بال', 'كال', 'فال', 'لل', 'ال'] as $p) {
            if (mb_strpos($w, $p) === 0 && mb_strlen($w) - mb_strlen($p) >= 3) { $w = mb_substr($w, mb_strlen($p)); break; }
        }
    }
    if (mb_strlen($w) > 4) {
        foreach (['ات', 'ين', 'ون', 'ها', 'يه'] as $sfx) {
            if (mb_substr($w, -mb_strlen($sfx)) === $sfx && mb_strlen($w) - mb_strlen($sfx) >= 3) { $w = mb_substr($w, 0, -mb_strlen($sfx)); break; }
        }
    }
    return $w;
}

/** Normalized token list with concept tokens ("c_apartment") substituted for synonyms. */
function tokenize_rag(string $s, bool $arabizi = true): array {
    $n = ' ' . ar_normalize($s) . ' ';
    $idx = concept_index();
    foreach ($idx['multi'] as $phrase => $concept) {
        if (strpos($n, ' ' . $phrase . ' ') !== false) $n = str_replace(' ' . $phrase . ' ', ' c_' . $concept . ' ', $n);
    }
    $out = [];
    foreach (preg_split('/\s+/u', trim($n)) ?: [] as $t) {
        if ($t === '') continue;
        if (strpos($t, 'c_') === 0) { $out[] = $t; continue; }
        $w = $t;
        if (isset($idx['single'][$w])) { $out[] = 'c_' . $idx['single'][$w]; continue; }
        if ($arabizi && preg_match('/^[a-z0-9]+$/', $w) && preg_match('/[a-z]/', $w) && preg_match('/[235679]/', $w) && strlen($w) >= 3) {
            $ar = ar_normalize(arabizi_to_arabic($w));
            if (isset($idx['single'][$ar])) { $out[] = 'c_' . $idx['single'][$ar]; continue; }
        }
        $st = ar_stem($w);
        if (isset($idx['single'][$st])) { $out[] = 'c_' . $idx['single'][$st]; continue; }
        if (mb_strlen($st) < 2 && !ctype_digit($st)) continue;
        if (in_array($st, stopwords(), true)) continue;
        $out[] = $st;
    }
    return $out;
}

function stopwords(): array {
    static $s = null;
    if ($s) return $s;
    return $s = ['the', 'a', 'an', 'doe', 'up', 'is', 'are', 'of', 'in', 'on', 'at', 'to', 'for', 'and', 'or', 'it', 'this', 'that', 'with', 'do', 'does', 'you', 'we', 'i', 'me', 'my', 'be', 'can', 'any', 'have', 'has', 'what', 'how', 'there',
                 'في', 'من', 'على', 'الي', 'الى', 'عن', 'ده', 'دي', 'ديه', 'هل', 'ما', 'ماذا', 'انا', 'انت', 'هو', 'هي', 'ان', 'او', 'و', 'يا', 'فيه', 'عايز', 'عاوز', 'اريد', 'ممكن', 'لو', 'مع', 'هذا', 'هذه', 'ايه', 'اي'];
}

/** 'ar', 'en' or 'mixed' from the share of Arabic letters. */
function detect_language(string $s): string {
    $ar = preg_match_all('/\p{Arabic}/u', $s); $lat = preg_match_all('/[A-Za-z]/', $s);
    $tot = $ar + $lat;
    if ($tot === 0) return 'other';
    $r = $ar / $tot;
    return $r > 0.65 ? 'ar' : ($r < 0.15 ? 'en' : 'mixed');
}

/** Concept tokens for unit types found in a text, as a comma list. */
function detect_unit_types(string $s): string {
    $types = ['apartment', 'villa', 'townhouse', 'twinhouse', 'duplex', 'penthouse', 'studio', 'chalet', 'office', 'clinic', 'retail'];
    $toks = array_flip(tokenize_rag($s, false));
    $found = [];
    foreach ($types as $t) if (isset($toks['c_' . $t])) $found[] = $t;
    return implode(',', $found);
}

const PRICE_RE = '/(\d[\d,\.\s]*\s*(?:جنيه|جنيها|ج\.?م|egp|e\.?g\.?p|l\.?e\b|مليون|million|الف|ألف|\bk\b)|(?:egp|le|ج\.?م)\s*\d|(?:سعر|اسعار|أسعار|يبدأ من|تبدأ من|starting from|starts from|price[sd]?|بسعر|مقدم|down payment)\s*[:\-]?\s*\d)/iu';

function has_price(string $s): bool { return (bool)preg_match(PRICE_RE, ar_digits($s)); }

function ar_digits(string $s): string {
    return strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
}

/** Replace sentences that carry a price with a marker. Prices must come from the units table only. */
function redact_prices(string $s): array {
    $parts = preg_split('/(?<=[\.\!\?؟\n])\s+/u', $s) ?: [$s];
    $removed = 0; $out = [];
    foreach ($parts as $p) {
        if (has_price($p)) { $out[] = '[price omitted: use search_inventory]'; $removed++; } else $out[] = $p;
    }
    return [implode(' ', $out), $removed];
}
