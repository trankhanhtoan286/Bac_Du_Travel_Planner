<?php
/**
 * Bắc Du AI Travel Planner & Multi-Turn Conversational Engine (v2)
 * - Intent classification: 'qa' (free Q&A grounded in DB), 'plan' (new constrained plan), 'modify' (multi-turn plan edits).
 * - Hard constraints: Province, Start Date / Season, Duration, Pax Count, Max Total Budget, Style, Excluded Stops.
 * - Multi-provider LLM: Kira AI (OpenAI-compatible, deepseek-v4-flash-sale), Generic OpenAI-compatible, Google Gemini,
 *   plus zero-failure Smart PHP Fallback.
 */

require_once __DIR__ . '/helpers.php';

/**
 * Resolve optional LLM provider config from environment variables or gitignored config/secrets.local.php.
 */
function ai_get_llm_config(): array
{
    $local = [];
    $localFile = __DIR__ . '/../config/secrets.local.php';
    if (is_file($localFile)) {
        $loaded = @include $localFile;
        if (is_array($loaded)) {
            $local = $loaded;
        }
    }

    $read = static function (string $name) use ($local): string {
        $v = getenv($name);
        if ($v !== false && trim((string)$v) !== '') {
            return trim((string)$v);
        }
        return trim((string)($local[$name] ?? ''));
    };

    $aiKey = $read('AI_API_KEY');
    $geminiKey = $read('GEMINI_API_KEY');
    $baseUrl = rtrim($read('AI_API_BASE_URL'), '/');
    $model = $read('AI_MODEL');

    $effectiveKey = $aiKey !== '' ? $aiKey : $geminiKey;
    if ($effectiveKey === '') {
        return ['provider' => 'none', 'api_key' => '', 'base_url' => '', 'model' => ''];
    }

    if (str_starts_with($effectiveKey, 'kira_')) {
        return [
            'provider' => 'kira',
            'api_key'  => $effectiveKey,
            'base_url' => $baseUrl !== '' ? $baseUrl : 'https://kiraai.vn/api/v1',
            'model'    => $model !== '' ? $model : 'deepseek-v4-flash-sale',
        ];
    }

    if ($aiKey !== '' && $baseUrl !== '') {
        return [
            'provider' => 'openai_compat',
            'api_key'  => $aiKey,
            'base_url' => $baseUrl,
            'model'    => $model !== '' ? $model : 'gpt-4o-mini',
        ];
    }

    return [
        'provider' => 'gemini',
        'api_key'  => $effectiveKey,
        'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        'model'    => $model !== '' ? $model : 'gemini-2.5-flash',
    ];
}

function ai_get_gemini_api_key(): string
{
    $cfg = ai_get_llm_config();
    return $cfg['provider'] === 'gemini' ? $cfg['api_key'] : '';
}

/**
 * Strip accidental markdown symbols (*, #, `) and normalize dashes/whitespace in LLM text output.
 */
function ai_clean_reply_text(string $text): string
{
    $text = trim((string)preg_replace('/<think>.*?<\/think>/is', '', $text));
    $text = (string)preg_replace('/[*#`]+/', '', $text);
    $text = (string)preg_replace('/\s*[—–]\s*/u', ', ', $text);
    $text = (string)preg_replace('/[ \t]{2,}/', ' ', $text);
    $text = (string)preg_replace("/\n{3,}/", "\n\n", $text);
    return trim($text);
}

/**
 * Shared low-level LLM call supporting Kira AI / OpenAI-compatible & Gemini APIs.
 * $messages is an array of ['role' => 'system'|'user'|'assistant', 'content' => string].
 */
function ai_call_llm(array $messages, int $maxTokens = 2400, float $temperature = 0.5): array
{
    $cfg = ai_get_llm_config();
    if ($cfg['provider'] === 'none' || !function_exists('curl_init')) {
        return ['mode' => 'smart_php', 'text' => null];
    }

    if ($cfg['provider'] === 'kira' || $cfg['provider'] === 'openai_compat') {
        $payload = json_encode([
            'model'       => $cfg['model'],
            'messages'    => $messages,
            'temperature' => $temperature,
            'max_tokens'  => $maxTokens,
        ], JSON_UNESCAPED_UNICODE);

        $url = $cfg['base_url'] . '/chat/completions';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $cfg['api_key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $httpCode !== 200) {
            return ['mode' => 'smart_php', 'text' => null];
        }
        $decoded = json_decode($raw, true);
        $text = ai_clean_reply_text((string)($decoded['choices'][0]['message']['content'] ?? ''));
        if ($text !== '') {
            return ['mode' => $cfg['provider'], 'text' => $text];
        }
        return ['mode' => 'smart_php', 'text' => null];
    }

    // Google Gemini REST API
    $flatPrompt = [];
    foreach ($messages as $m) {
        $role = strtoupper((string)($m['role'] ?? 'user'));
        $flatPrompt[] = "{$role}: " . (string)($m['content'] ?? '');
    }
    $payload = json_encode([
        'contents' => [
            ['role' => 'user', 'parts' => [['text' => implode("\n\n", $flatPrompt)]]],
        ],
        'generationConfig' => [
            'temperature'     => $temperature,
            'maxOutputTokens' => min(600, $maxTokens),
        ],
    ], JSON_UNESCAPED_UNICODE);

    $url = $cfg['base_url'] . '/models/' . rawurlencode($cfg['model']) . ':generateContent?key=' . rawurlencode($cfg['api_key']);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 12,
    ]);
    $raw = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $httpCode !== 200) {
        return ['mode' => 'smart_php', 'text' => null];
    }
    $decoded = json_decode($raw, true);
    $text = ai_clean_reply_text((string)($decoded['candidates'][0]['content']['parts'][0]['text'] ?? ''));
    if ($text !== '') {
        return ['mode' => 'gemini', 'text' => $text];
    }
    return ['mode' => 'smart_php', 'text' => null];
}

/**
 * Province keyword map reused across parser, intent classifier, and Q&A retrieval.
 */
function ai_province_keywords(): array
{
    return [
        1 => ['mộc châu', 'moc chau', 'tà xùa', 'ta xua', 'sơn la', 'son la', 'bắc yên', 'bac yen'],
        2 => ['hà giang', 'ha giang', 'đồng văn', 'dong van', 'mèo vạc', 'meo vac', 'lũng cú', 'lung cu', 'mã pì lèng', 'ma pi leng', 'nho quế', 'nho que'],
        3 => ['sa pa', 'sapa', 'y tý', 'y ty', 'fansipan', 'lào cai', 'lao cai', 'mường hoa', 'muong hoa', 'cát cát', 'cat cat'],
        4 => ['ninh bình', 'ninh binh', 'tràng an', 'trang an', 'tam cốc', 'tam coc', 'hang múa', 'hang mua', 'bái đính', 'bai dinh'],
        5 => ['hạ long', 'ha long', 'cô tô', 'co to', 'quảng ninh', 'quang ninh', 'yên tử', 'yen tu', 'vân đồn', 'van don'],
        6 => ['cao bằng', 'cao bang', 'bản giốc', 'ban gioc', 'pác bó', 'pac bo', 'trùng khánh', 'trung khanh', 'thang hen'],
        7 => ['hà nội', 'ha noi', 'hanoi', 'phố cổ', 'hoàn kiếm', 'hoan kiem', 'ba vì', 'ba vi', 'tây hồ'],
        8 => ['pù luông', 'pu luong', 'mai châu', 'mai chau', 'thanh hóa', 'thanh hoa', 'hòa bình', 'hoa binh', 'bản lác', 'ban lac'],
    ];
}

/**
 * Detect province mentioned directly in message text (returns 0 if none mentioned).
 * Ignores departure/proximity phrases like "từ Hà Nội", "gần Hà Nội", "from Hanoi", "near Hanoi".
 */
function ai_detect_province_in_text(string $lower): int
{
    $cleaned = (string)preg_replace(
        '/(?:xuất phát từ|khởi hành từ|đi từ|từ|gần|quanh|cách|rời|near|around|close to|from|departing(?: from)?)\s+(?:tp\.?\s*)?(?:hà nội|ha noi|hanoi)\b/u',
        ' ',
        $lower
    );
    foreach (ai_province_keywords() as $pid => $kws) {
        foreach ($kws as $kw) {
            if (strpos($cleaned, $kw) !== false) {
                return $pid;
            }
        }
    }
    return 0;
}

/**
 * Great-circle distance in kilometers between two GPS coordinates (Earth radius = 6371 km).
 */
function ai_haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earthRadius = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2.0) * sin($dLat / 2.0)
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
        * sin($dLng / 2.0) * sin($dLng / 2.0);
    $c = 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    return $earthRadius * $c;
}

/**
 * Check whether a location row carries valid non-zero GPS coordinates.
 */
function ai_location_has_coords(array $loc): bool
{
    if (!isset($loc['latitude'], $loc['longitude'])) {
        return false;
    }
    if (!is_numeric($loc['latitude']) || !is_numeric($loc['longitude'])) {
        return false;
    }
    return ((float)$loc['latitude'] !== 0.0 || (float)$loc['longitude'] !== 0.0);
}

/**
 * Compute Haversine distance (km) from a location to a day anchor, or null if coords are missing.
 */
function ai_distance_to_anchor(array $loc, ?float $anchorLat, ?float $anchorLng): ?float
{
    if ($anchorLat === null || $anchorLng === null || !ai_location_has_coords($loc)) {
        return null;
    }
    return ai_haversine_km($anchorLat, $anchorLng, (float)$loc['latitude'], (float)$loc['longitude']);
}

/**
 * Sub-region keyword map for dual-area provinces.
 */
function ai_subregion_map(): array
{
    return [
        1 => [
            'moc_chau' => ['mộc châu', 'moc chau', 'bản áng', 'ban ang', 'dải yếm', 'dai yem', 'bạch long', 'bach long'],
            'ta_xua'   => ['tà xùa', 'ta xua', 'bắc yên', 'bac yen', 'sống lưng khủng long', 'song lung khung long'],
        ],
        3 => [
            'sa_pa' => ['sa pa', 'sapa', 'fansipan', 'cát cát', 'cat cat', 'mường hoa', 'muong hoa', 'ô quy hồ', 'o quy ho'],
            'y_ty'  => ['y tý', 'y ty', 'bát xát', 'bat xat'],
        ],
        5 => [
            'ha_long' => ['hạ long', 'ha long', 'bãi cháy', 'bai chay', 'sửng sốt', 'sung sot', 'ti top'],
            'co_to'   => ['cô tô', 'co to', 'hồng vàn', 'hong van'],
            'yen_tu'  => ['yên tử', 'yen tu'],
        ],
        8 => [
            'mai_chau' => ['mai châu', 'mai chau', 'bản lác', 'ban lac', 'thung khe'],
            'pu_luong' => ['pù luông', 'pu luong', 'bản đôn', 'ban don', 'thác hiêu', 'thac hieu', 'kho mường', 'kho muong'],
        ],
    ];
}

/**
 * Detect explicit sub-region hint inside dual-area provinces (returns '' if none matched).
 */
function ai_detect_subregion_in_text(string $lower, int $provinceId): string
{
    $map = ai_subregion_map();
    if (!isset($map[$provinceId])) {
        return '';
    }
    foreach ($map[$provinceId] as $subKey => $kws) {
        foreach ($kws as $kw) {
            if (strpos($lower, $kw) !== false) {
                return $subKey;
            }
        }
    }
    return '';
}

/**
 * Check whether a catalog location's name, address, or short_desc matches the pinned sub-region.
 */
function ai_matches_subregion(array $loc, string $subregionHint): bool
{
    if ($subregionHint === '') {
        return false;
    }
    $matchTokens = [
        'moc_chau' => ['mộc châu', 'moc chau', 'mộc sơn', 'vân sơn', 'phiêng luông', 'mường sang', 'bản áng', 'bản vặt'],
        'ta_xua'   => ['tà xùa', 'ta xua', 'bắc yên', 'bac yen', 'háng đồng', 'chống tra'],
        'sa_pa'    => ['sa pa', 'sapa', 'fansipan', 'cát cát', 'mường hoa', 'tả van', 'lao chải', 'hoàng liên', 'ô quy hồ'],
        'y_ty'     => ['y tý', 'y ty', 'bát xát', 'bat xat'],
        'ha_long'  => ['hạ long', 'ha long', 'bãi cháy', 'tuần châu', 'đảo rều', 'bồ hòn', 'ti top', 'sửng sốt'],
        'co_to'    => ['cô tô', 'co to', 'đồng tiến', 'hồng vàn', 'hồng hải'],
        'yen_tu'   => ['yên tử', 'yen tu', 'uông bí', 'uong bi'],
        'mai_chau' => ['mai châu', 'mai chau', 'bản lác', 'chiềng châu', 'bao la', 'thung khe', 'hòa bình'],
        'pu_luong' => ['pù luông', 'pu luong', 'bá thước', 'ba thuoc', 'thành lâm', 'thành sơn', 'cổ lũng', 'bản đôn', 'thác hiêu', 'kho mường'],
    ];
    if (!isset($matchTokens[$subregionHint])) {
        return false;
    }
    $haystack = mb_strtolower(
        ($loc['name'] ?? '') . ' ' . ($loc['address'] ?? '') . ' ' . ($loc['short_desc'] ?? ''),
        'UTF-8'
    );
    foreach ($matchTokens[$subregionHint] as $tok) {
        if (strpos($haystack, $tok) !== false) {
            return true;
        }
    }
    return false;
}

/**
 * Clean display name for destination titles respecting pinned sub-regions and language.
 */
function ai_destination_display_name(string $provinceName, string $subregionHint, bool $en): string
{
    $subLabels = [
        'moc_chau' => ['vi' => 'Mộc Châu', 'en' => 'Moc Chau'],
        'ta_xua'   => ['vi' => 'Tà Xùa', 'en' => 'Ta Xua'],
        'sa_pa'    => ['vi' => 'Sa Pa', 'en' => 'Sa Pa'],
        'y_ty'     => ['vi' => 'Y Tý', 'en' => 'Y Ty'],
        'ha_long'  => ['vi' => 'Hạ Long', 'en' => 'Ha Long'],
        'co_to'    => ['vi' => 'Cô Tô', 'en' => 'Co To'],
        'yen_tu'   => ['vi' => 'Yên Tử', 'en' => 'Yen Tu'],
        'mai_chau' => ['vi' => 'Mai Châu', 'en' => 'Mai Chau'],
        'pu_luong' => ['vi' => 'Pù Luông', 'en' => 'Pu Luong'],
    ];
    if ($subregionHint !== '' && isset($subLabels[$subregionHint])) {
        return $en ? $subLabels[$subregionHint]['en'] : $subLabels[$subregionHint]['vi'];
    }

    $vi = get_location_short_badge($provinceName);
    if (!$en) {
        return $vi;
    }
    $enMap = [
        'Mộc Châu'            => 'Moc Chau',
        'Hà Giang'            => 'Ha Giang',
        'Sa Pa'               => 'Sa Pa',
        'Ninh Bình'           => 'Ninh Binh',
        'Hạ Long'             => 'Ha Long',
        'Cao Bằng'            => 'Cao Bang',
        'Hà Nội'              => 'Hanoi',
        'Mai Châu - Pù Luông' => 'Mai Chau & Pu Luong',
    ];
    return $enMap[$vi] ?? $vi;
}

/**
 * Classify user intent: 'plan', 'modify', or 'qa'.
 */
function ai_classify_intent(string $message, bool $forcePlan, ?array $lastPlan): string
{
    if ($forcePlan || trim($message) === '') {
        return 'plan';
    }

    $lower = mb_strtolower(trim($message), 'UTF-8');

    // Explicit modify signals when a previous plan exists in session
    if ($lastPlan !== null) {
        $hasModifyVerb = (bool)preg_match(
            '/(?:^|\b)(?:bỏ|xóa|xoá|không đi|ko đi|đổi|thay|thêm\s+\d+\s*ngày|bớt\s+\d+\s*ngày|giảm|tăng|rẻ hơn|tiết kiệm hơn|ưu tiên|điều chỉnh|sửa lại|cập nhật|remove|drop|skip|swap|replace|cheaper|add\s+\d+\s*day|cut\s+\d+\s*day|fewer|increase|reduce|prioritize|change\s+to|make\s+it)(?:\b|$)/u',
            $lower
        );
        if ($hasModifyVerb) {
            return 'modify';
        }
    }

    // Explicit new plan triggers: duration, budget, pax, or "lập lịch / lên lịch / plan / itinerary"
    $hasPlanKeyword = (bool)preg_match(
        '/(?:lập lịch|lên lịch|gợi ý lịch|tạo lịch|xếp lịch|lịch trình|kế hoạch|tạo chuyến|plan\s+(?:a\s+)?trip|itinerary|build\s+a\s+plan)/u',
        $lower
    );
    $hasConstraintNumbers = (bool)preg_match(
        '/(?:\d+\s*(?:n|d)\s*\d+\s*(?:đ|d|n)\b|\d+\s*(?:ngày|days?|người|khách|people|travelers?|pax)\b|\d+(?:[.,]\d+)?\s*(?:triệu|tr|trieu|mil|m|k)\b|ngân sách|kinh phí|budget)/u',
        $lower
    );
    // Open-ended destination discovery without a chosen province ("đi đâu gần Hà Nội 2 ngày?", "where to go?")
    $isOpenDiscovery = (bool)preg_match(
        '/(?:đi đâu|nên đi đâu|chơi đâu|gợi ý điểm|chỗ nào đẹp|where\s+(?:should\s+i|to)\s+go|which\s+(?:place|destination)|suggest\s+(?:a\s+)?(?:place|destination|getaway))/u',
        $lower
    );
    if ($isOpenDiscovery && !$hasPlanKeyword && ai_detect_province_in_text($lower) === 0) {
        return 'qa';
    }

    if ($hasPlanKeyword || $hasConstraintNumbers) {
        return 'plan';
    }

    // Otherwise treat as natural Q&A (greetings, seasonal questions, packing, food tips, comparisons)
    return 'qa';
}

/**
 * Compute exact total cost of a catalog location for a group ($pax) and number of nights.
 */
function ai_calc_location_cost(array $loc, int $pax, int $nights = 1): float
{
    $price = max(0.0, (float)($loc['ref_price'] ?? 0));
    if ($price <= 0) {
        return 0.0;
    }
    $pax = max(1, $pax);
    $nights = max(1, $nights);
    $unit = mb_strtolower(trim((string)($loc['price_unit'] ?? 'người')), 'UTF-8');

    if (strpos($unit, 'phòng') !== false) {
        $rooms = max(1, (int)ceil($pax / 2));
        return round($price * $rooms * $nights);
    }
    if (strpos($unit, 'đêm') !== false) {
        return round($price * $pax * $nights);
    }
    return round($price * $pax);
}

/**
 * Parse natural language (Vietnamese & English) merged with explicit UI filter values
 * and optional previous plan context for multi-turn modifications.
 */
function ai_parse_constraints(string $message, array $filters, array $provinces, ?array $basePlan = null, array $prevExcluded = []): array
{
    $msg = trim($message);
    $lower = mb_strtolower($msg, 'UTF-8');

    $provinceId = $basePlan ? (int)$basePlan['province_id'] : max(0, (int)($filters['province_id'] ?? 0));
    $days = $basePlan ? (int)$basePlan['days'] : (int)($filters['days'] ?? 0);
    $pax = $basePlan ? (int)$basePlan['pax_count'] : (int)($filters['pax_count'] ?? 0);
    $budget = $basePlan ? (float)$basePlan['total_budget'] : (float)($filters['total_budget'] ?? 0);
    $style = $basePlan ? (string)$basePlan['style'] : trim((string)($filters['style'] ?? 'balanced'));
    $startDate = $basePlan ? (string)$basePlan['start_date'] : trim((string)($filters['start_date'] ?? ''));
    $excludedIds = $basePlan ? array_values(array_unique(array_map('intval', $prevExcluded))) : [];
    $subregionHint = $basePlan ? trim((string)($basePlan['subregion_hint'] ?? '')) : trim((string)($filters['subregion_hint'] ?? ''));

    // Respect explicit non-empty start_date from UI filter if provided
    if (!empty($filters['start_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['start_date']) && !$basePlan) {
        $startDate = (string)$filters['start_date'];
    }

    // 1. Detect province from message (skip if message is trying to remove a stop inside same province)
    $isRemovalMsg = (bool)preg_match('/(?:bỏ|xóa|xoá|không đi|ko đi|đổi|thay|remove|drop|skip)/u', $lower);
    $detectedProv = ai_detect_province_in_text($lower);
    $provinceChanged = false;
    if ($detectedProv > 0 && (!$basePlan || !$isRemovalMsg || $detectedProv !== (int)$basePlan['province_id'])) {
        // Only switch province on modify if user isn't just removing a landmark inside current province
        if (!$basePlan || !preg_match('/(?:bỏ|xóa|xoá|không đi|ko đi|remove|drop|skip)\s/u', $lower)) {
            if ($basePlan && $detectedProv !== (int)$basePlan['province_id']) {
                $excludedIds = [];
                $subregionHint = '';
                $provinceChanged = true;
            }
            $provinceId = $detectedProv;
        }
    }

    // 1b. Detect explicit sub-region hint inside dual-area provinces
    $detectedSub = ai_detect_subregion_in_text($lower, $provinceId);
    if ($detectedSub !== '' && (!$basePlan || !$isRemovalMsg || $provinceChanged)) {
        $subregionHint = $detectedSub;
    }

    // 2. Detect relative day changes ("thêm 1 ngày", "bớt 1 ngày", "add 1 day") or absolute days
    if ($basePlan && preg_match('/(?:thêm|tăng|add)\s*(\d+)\s*(?:ngày|days?)/u', $lower, $m)) {
        $days = (int)$basePlan['days'] + (int)$m[1];
    } elseif ($basePlan && preg_match('/(?:bớt|giảm|cut|remove)\s*(\d+)\s*(?:ngày|days?)/u', $lower, $m)) {
        $days = (int)$basePlan['days'] - (int)$m[1];
    } elseif (preg_match('/(\d+)\s*(?:n|d)\s*\d+\s*(?:đ|d|n)\b/u', $lower, $m)) {
        $days = (int)$m[1];
    } elseif (preg_match('/(\d+)\s*(?:ngày|days?|ngay)\b/u', $lower, $m)) {
        $days = (int)$m[1];
    } elseif (strpos($lower, 'cuối tuần') !== false || strpos($lower, 'weekend') !== false) {
        $days = 2;
    } elseif (strpos($lower, 'trong ngày') !== false || strpos($lower, 'day trip') !== false) {
        $days = 1;
    }

    // 3. Detect travelers (pax_count)
    if (preg_match('/(\d+)\s*(?:người|khách|bạn|thành viên|tv|people|persons?|travelers?|pax|guests?)\b/u', $lower, $m)) {
        $pax = (int)$m[1];
    } elseif (preg_match('/(?:nhóm|đoàn|group of)\s*(\d+)\b/u', $lower, $m)) {
        $pax = (int)$m[1];
    } elseif (strpos($lower, 'cặp đôi') !== false || strpos($lower, 'couple') !== false || strpos($lower, '2 đứa') !== false) {
        $pax = 2;
    } elseif (strpos($lower, 'một mình') !== false || strpos($lower, 'solo') !== false) {
        $pax = 1;
    } elseif ($pax <= 0 && (strpos($lower, 'gia đình') !== false || strpos($lower, 'family') !== false)) {
        $pax = 4;
    }

    // 4. Detect budget (VND)
    $parsedBudget = null;
    if (preg_match('/(\d+)\s*(?:triệu|tr|m)\s*(\d)\b/u', $lower, $m)) {
        $parsedBudget = ((float)$m[1] + ((float)$m[2] / 10.0)) * 1000000;
    } elseif (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:triệu|tr|trieu|mil(?:lion)?|m)\b/u', $lower, $m)) {
        $val = (float)str_replace(',', '.', $m[1]);
        $parsedBudget = $val * 1000000;
    } elseif (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:nghìn|ngàn|k)\b/u', $lower, $m)) {
        $val = (float)str_replace(',', '.', $m[1]);
        $parsedBudget = $val * 1000;
    } elseif (preg_match('/(\d{1,3}(?:[.,]\d{3}){2,})\s*(?:đ|vnd|vnđ)?/u', $lower, $m)) {
        $parsedBudget = (float)str_replace(['.', ','], '', $m[1]);
    } elseif (preg_match('/\$\s*(\d+(?:[.,]\d+)?)/u', $lower, $m)) {
        $parsedBudget = (float)str_replace(',', '.', $m[1]) * 25000;
    }

    if ($parsedBudget !== null && $parsedBudget > 0) {
        $isPerPerson = (bool)preg_match('/(?:\/\s*(?:người|ng|khách|person|pax)|mỗi\s*người|per\s*person|1\s*người)/u', $lower);
        $effectivePax = max(1, $pax > 0 ? $pax : 2);
        $budget = $isPerPerson ? ($parsedBudget * $effectivePax) : $parsedBudget;
    }

    // 5. Detect style/vibe (check explicit styles before thrift keywords; do not confuse noun "budget 5m" with thrift style)
    if (preg_match('/(?:săn mây|cloud|đèo|trek|phượt|khám phá|adventure|checkin|check-in)/u', $lower)) {
        $style = 'cloud';
    } elseif (preg_match('/(?:ẩm thực|ăn uống|đặc sản|quán ngon|food|foodie|culinary|eat)/u', $lower)) {
        $style = 'food';
    } elseif (preg_match('/(?:nghỉ dưỡng|resort|relax|thư giãn|chill|gia đình|family)/u', $lower)) {
        $style = 'relax';
    } elseif (preg_match('/(?:rẻ hơn|tiết kiệm|giá rẻ|sinh viên|cheap|cheaper|low cost|budget[\-\s]friendly|homestay rẻ|chỗ ở rẻ)/u', $lower)) {
        $style = 'budget';
    }
    if (!in_array($style, ['balanced', 'cloud', 'food', 'relax', 'budget'], true)) {
        $style = 'balanced';
    }

    // 6. Detect explicit YYYY-MM-DD or dd/mm/yyyy or month in message
    if (preg_match('/\b(20\d{2}-\d{2}-\d{2})\b/', $msg, $m)) {
        $startDate = $m[1];
    } elseif (preg_match('/\b(\d{1,2})\/(\d{1,2})(?:\/(20\d{2}))?\b/', $msg, $m)) {
        $dd = max(1, min(31, (int)$m[1]));
        $mm = max(1, min(12, (int)$m[2]));
        $yy = !empty($m[3]) ? (int)$m[3] : (int)date('Y');
        if (checkdate($mm, $dd, $yy)) {
            $startDate = sprintf('%04d-%02d-%02d', $yy, $mm, $dd);
        }
    } elseif (preg_match('/tháng\s*(1[0-2]|[1-9])\b/u', $lower, $m)) {
        $mNum = (int)$m[1];
        $yr = (int)date('Y');
        if ($mNum < (int)date('n')) {
            $yr++;
        }
        $startDate = sprintf('%04d-%02d-10', $yr, $mNum);
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
        $startDate = date('Y-m-d', strtotime('next saturday'));
    }

    // 7. Detect stops to remove/swap from previous plan ("bỏ Bái Đính", "không đi Hang Múa", "remove ...")
    $removedNames = [];
    if ($basePlan && $isRemovalMsg) {
        $planStops = [];
        foreach (($basePlan['days_list'] ?? []) as $day) {
            foreach (($day['activities'] ?? []) as $act) {
                if (!empty($act['location_id'])) {
                    $planStops[(int)$act['location_id']] = (string)$act['title'];
                }
            }
        }
        if (!empty($basePlan['accommodation']['location_id'])) {
            $planStops[(int)$basePlan['accommodation']['location_id']] = (string)$basePlan['accommodation']['stay_name'];
        }

        // Also match if user asks for cheaper/different stay
        $wantsDiffStay = (bool)preg_match('/(?:đổi|thay|bỏ).*(?:homestay|khách sạn|lưu trú|chỗ ở|resort|stay|hotel)|(?:cheaper|different)\s+(?:stay|hotel|homestay)/u', $lower);
        if ($wantsDiffStay && !empty($basePlan['accommodation']['location_id'])) {
            $aid = (int)$basePlan['accommodation']['location_id'];
            if (!in_array($aid, $excludedIds, true)) {
                $excludedIds[] = $aid;
                $removedNames[] = (string)$basePlan['accommodation']['stay_name'];
            }
        }

        // Positional / ordinal stop removal ("bỏ điểm đầu tiên ngày 1", "bỏ điểm thứ 2 ngày 1", "remove first stop day 1")
        $ordIdx = null;
        if (preg_match('/(?:điểm|hoạt động|chặng|quán|stop|spot|activity)\s*(?:đầu tiên|thứ nhất|thứ\s*1|số\s*1|đầu\b)|(?:first|1st)\s+(?:stop|spot|activity|place)/u', $lower)) {
            $ordIdx = 0;
        } elseif (preg_match('/(?:điểm|hoạt động|chặng|quán|stop|spot|activity)\s*(?:thứ hai|thứ\s*2|số\s*2)|(?:second|2nd)\s+(?:stop|spot|activity|place)/u', $lower)) {
            $ordIdx = 1;
        } elseif (preg_match('/(?:điểm|hoạt động|chặng|quán|stop|spot|activity)\s*(?:thứ ba|thứ\s*3|số\s*3)|(?:third|3rd)\s+(?:stop|spot|activity|place)/u', $lower)) {
            $ordIdx = 2;
        } elseif (preg_match('/(?:điểm|hoạt động|chặng|quán|stop|spot|activity)\s*(?:thứ tư|thứ\s*4|số\s*4)|(?:fourth|4th)\s+(?:stop|spot|activity|place)/u', $lower)) {
            $ordIdx = 3;
        } elseif (preg_match('/(?:điểm|hoạt động|chặng|quán|stop|spot|activity)\s*(?:cuối cùng|cuối\b)|(?:last)\s+(?:stop|spot|activity|place)/u', $lower)) {
            $ordIdx = -1;
        }
        if ($ordIdx !== null && !empty($basePlan['days_list'])) {
            $targetDayNum = 1;
            if (preg_match('/(?:ngày|day)\s*(\d+)/u', $lower, $dm)) {
                $targetDayNum = max(1, (int)$dm[1]);
            }
            $dayCandidates = [];
            foreach ($basePlan['days_list'] as $dayRow) {
                if ((int)($dayRow['day_number'] ?? 0) === $targetDayNum) {
                    foreach (($dayRow['activities'] ?? []) as $actRow) {
                        if (!empty($actRow['location_id'])) {
                            $dayCandidates[] = [
                                'id'    => (int)$actRow['location_id'],
                                'title' => (string)$actRow['title'],
                            ];
                        }
                    }
                    break;
                }
            }
            if (!empty($dayCandidates)) {
                $pick = ($ordIdx === -1)
                    ? $dayCandidates[count($dayCandidates) - 1]
                    : ($dayCandidates[$ordIdx] ?? $dayCandidates[0]);
                if (!in_array($pick['id'], $excludedIds, true)) {
                    $excludedIds[] = $pick['id'];
                    $removedNames[] = $pick['title'];
                }
            }
        }

        // Token match against stop names in previous plan
        foreach ($planStops as $locId => $locName) {
            $normName = mb_strtolower($locName, 'UTF-8');
            // Check direct containment OR any distinctive 2-word phrase from location name
            $matched = (strpos($lower, $normName) !== false);
            if (!$matched) {
                $words = preg_split('/[\s\-\(\),·:]+/u', $normName, -1, PREG_SPLIT_NO_EMPTY);
                $stopWords = ['chùa', 'đền', 'hang', 'hồ', 'đèo', 'bản', 'đồi', 'thác', 'nhà', 'hàng', 'quán', 'khu', 'du', 'lịch', 'sinh', 'thái', 'vịnh', 'đảo', 'phố', 'homestay', 'resort', 'hotel', 'khách', 'sạn', 'cà', 'phê', 'nhận', 'phòng'];
                $meaningful = array_values(array_filter($words, static fn($w) => mb_strlen($w, 'UTF-8') >= 2 && !in_array($w, $stopWords, true)));
                for ($i = 0; $i < count($meaningful) - 1; $i++) {
                    $bigram = $meaningful[$i] . ' ' . $meaningful[$i + 1];
                    if (strpos($lower, $bigram) !== false) {
                        $matched = true;
                        break;
                    }
                }
            }
            if ($matched && !in_array($locId, $excludedIds, true)) {
                $excludedIds[] = $locId;
                $removedNames[] = $locName;
            }
        }
    }

    // Normalize bounds & smart default province
    $days = max(1, min(5, $days > 0 ? $days : 2));
    $pax = max(1, min(20, $pax > 0 ? $pax : 2));

    $validIds = array_map(static fn($p) => (int)$p['id'], $provinces);
    if (!in_array($provinceId, $validIds, true)) {
        $month = (int)date('n', strtotime($startDate));
        $seasonalDefault = [
            1 => 1, 2 => 1, 3 => 2, 4 => 8, 5 => 4, 6 => 5,
            7 => 5, 8 => 6, 9 => 3, 10 => 2, 11 => 1, 12 => 1,
        ];
        $provinceId = $seasonalDefault[$month] ?? ($validIds[0] ?? 1);
    }

    $subMap = ai_subregion_map();
    if ($subregionHint !== '' && !isset($subMap[$provinceId][$subregionHint])) {
        $subregionHint = '';
    }

    if ($budget <= 0) {
        $budget = $pax * $days * 1200000;
    }
    $budget = max(200000, min(500000000, round($budget)));

    return [
        'province_id'          => $provinceId,
        'subregion_hint'       => $subregionHint,
        'days'                 => $days,
        'nights'               => max(0, $days - 1),
        'pax_count'            => $pax,
        'total_budget'         => $budget,
        'start_date'           => $startDate,
        'style'                => $style,
        'exclude_location_ids' => $excludedIds,
        'removed_names'        => $removedNames,
    ];
}

/**
 * Score a location according to user travel style and price friendliness.
 */
function ai_score_location(array $loc, string $style): float
{
    $score = 10.0;
    $text = mb_strtolower(($loc['name'] ?? '') . ' ' . ($loc['short_desc'] ?? '') . ' ' . ($loc['seasonal_note'] ?? '') . ' ' . ($loc['stay_type'] ?? ''), 'UTF-8');
    $price = (float)($loc['ref_price'] ?? 0);

    if ($style === 'cloud') {
        if (preg_match('/(?:mây|đỉnh|đèo|sống lưng|cột cờ|thác|ruộng|bậc thang|hoa|hang)/u', $text)) {
            $score += 8.0;
        }
    } elseif ($style === 'food') {
        if (($loc['location_type'] ?? '') === 'food') {
            $score += 10.0;
        }
        if (preg_match('/(?:đặc sản|phở|bún|chả|cá hồi|lẩu|nướng|cà phê)/u', $text)) {
            $score += 5.0;
        }
    } elseif ($style === 'relax') {
        if (preg_match('/(?:resort|eco|du thuyền|hồ|thung lũng|vịnh|suối|homestay)/u', $text)) {
            $score += 7.0;
        }
    } elseif ($style === 'budget') {
        if ($price <= 0) {
            $score += 9.0;
        } elseif ($price <= 150000) {
            $score += 5.0;
        } elseif ($price >= 1500000) {
            $score -= 6.0;
        }
    }

    return $score;
}

/**
 * Build a hard-constrained itinerary strictly from the active catalog locations.
 */
function ai_build_constrained_plan(PDO $pdo, array $req, string $lang = 'vi'): array
{
    $en = ($lang === 'en');
    $provinceId = (int)$req['province_id'];
    $subregionHint = trim((string)($req['subregion_hint'] ?? ''));
    $days = max(1, min(5, (int)$req['days']));
    $nights = max(0, $days - 1);
    $pax = max(1, (int)$req['pax_count']);
    $totalBudget = (float)$req['total_budget'];
    $startDate = $req['start_date'];
    $style = $req['style'] ?? 'balanced';
    $excludedIds = array_map('intval', $req['exclude_location_ids'] ?? []);
    $maxRadiusKm = 35.0;

    $stmtProv = $pdo->prepare('SELECT * FROM provinces WHERE id = ? LIMIT 1');
    $stmtProv->execute([$provinceId]);
    $province = $stmtProv->fetch();
    if (!$province) {
        throw new RuntimeException('Province not found.');
    }

    $shortPlace = ai_destination_display_name($province['name'], $subregionHint, $en);

    $stmtLocs = $pdo->prepare("
        SELECT l.*, c.name AS category_name
        FROM locations l
        LEFT JOIN categories c ON c.id = l.category_id
        WHERE l.province_id = ? AND l.status = 'active'
        ORDER BY l.id ASC
    ");
    $stmtLocs->execute([$provinceId]);
    $allLocs = $stmtLocs->fetchAll();

    $attractions = [];
    $foods = [];
    $stays = [];
    $fallbackStays = [];
    foreach ($allLocs as $loc) {
        $lid = (int)$loc['id'];
        $subMatch = ($subregionHint !== '' && ai_matches_subregion($loc, $subregionHint));
        $loc['_subregion_match'] = $subMatch;
        $loc['_score'] = ai_score_location($loc, $style) + ($subMatch ? 25.0 : 0.0);
        $loc['_group_cost'] = ai_calc_location_cost($loc, $pax, 1);
        $isExcluded = in_array($lid, $excludedIds, true);

        if ($loc['location_type'] === 'stay') {
            $fallbackStays[] = $loc;
            if (!$isExcluded) {
                $stays[] = $loc;
            }
        } elseif ($isExcluded) {
            continue;
        } elseif ($loc['location_type'] === 'attraction') {
            $attractions[] = $loc;
        } elseif ($loc['location_type'] === 'food') {
            $foods[] = $loc;
        }
    }
    if (empty($stays)) {
        $stays = $fallbackStays;
    }

    $cmpAttr = static function (array $a, array $b) use ($style, $subregionHint): int {
        if ($subregionHint !== '') {
            $mCmp = ((int)$b['_subregion_match']) <=> ((int)$a['_subregion_match']);
            if ($mCmp !== 0) {
                return $mCmp;
            }
        }
        if ($style === 'budget') {
            $pCmp = $a['_group_cost'] <=> $b['_group_cost'];
            if ($pCmp !== 0) {
                return $pCmp;
            }
        }
        $sCmp = $b['_score'] <=> $a['_score'];
        return $sCmp !== 0 ? $sCmp : ($a['_group_cost'] <=> $b['_group_cost']);
    };
    usort($attractions, $cmpAttr);
    usort($foods, $cmpAttr);

    // 1. Reserve transport/contingency
    $isHanoi = ($provinceId === 7);
    $idealTransport = $isHanoi ? ($pax * 120000) : ($pax * 350000);
    $transportReserve = min($idealTransport, floor($totalBudget * 0.18));
    $runningTotal = 0.0;

    // Determine Day 1 anchor coordinates before stay selection (subregion-matched top attraction first)
    $day1AnchorLat = null;
    $day1AnchorLng = null;
    foreach ($attractions as $cand) {
        if (ai_location_has_coords($cand) && $cand['_group_cost'] <= max(0.0, $totalBudget - $transportReserve)) {
            $day1AnchorLat = (float)$cand['latitude'];
            $day1AnchorLng = (float)$cand['longitude'];
            break;
        }
    }
    if ($day1AnchorLat === null) {
        foreach ($attractions as $cand) {
            if (ai_location_has_coords($cand)) {
                $day1AnchorLat = (float)$cand['latitude'];
                $day1AnchorLng = (float)$cand['longitude'];
                break;
            }
        }
    }

    // 2. Select lodging if $nights > 0 (prefer stays within <= 35 km of Day 1 anchor)
    $selectedStay = null;
    $stayCostTotal = 0.0;
    $budgetStatus = 'ok';
    $minRecommendedBudget = 0.0;

    if ($nights > 0 && !empty($stays)) {
        $maxStayAllowance = ($style === 'relax') ? ($totalBudget * 0.55) : ($totalBudget * 0.48);
        $annotatedStays = [];
        foreach ($stays as $st) {
            $cTotal = ai_calc_location_cost($st, $pax, $nights);
            $dist = ai_distance_to_anchor($st, $day1AnchorLat, $day1AnchorLng);
            $st['_stay_total'] = $cTotal;
            $st['_dist_km'] = $dist;
            $st['_within_radius'] = ($dist !== null && $dist <= $maxRadiusKm);
            $annotatedStays[] = $st;
        }

        usort($annotatedStays, static function (array $a, array $b): int {
            $cCmp = $a['_stay_total'] <=> $b['_stay_total'];
            if ($cCmp !== 0) {
                return $cCmp;
            }
            $mCmp = ((int)$b['_subregion_match']) <=> ((int)$a['_subregion_match']);
            if ($mCmp !== 0) {
                return $mCmp;
            }
            $da = $a['_dist_km'] ?? 9999.0;
            $db = $b['_dist_km'] ?? 9999.0;
            return $da <=> $db;
        });

        $fittingStays = array_values(array_filter(
            $annotatedStays,
            static fn(array $st): bool => $st['_stay_total'] <= ($totalBudget - $transportReserve)
        ));

        if (!empty($fittingStays)) {
            $nearFitting = array_values(array_filter($fittingStays, static fn(array $st): bool => $st['_within_radius']));
            $stayPool = !empty($nearFitting) ? $nearFitting : $fittingStays;

            if ($subregionHint !== '') {
                $subPool = array_values(array_filter($stayPool, static fn(array $st): bool => $st['_subregion_match']));
                if (!empty($subPool)) {
                    $stayPool = $subPool;
                }
            }

            $chosen = $stayPool[0];
            if ($style !== 'budget') {
                foreach ($stayPool as $fs) {
                    if ($fs['_stay_total'] <= $maxStayAllowance) {
                        $chosen = $fs;
                    }
                }
            }
            $selectedStay = $chosen;
            $stayCostTotal = (float)$chosen['_stay_total'];
            $runningTotal += $stayCostTotal;
        } else {
            $tightAll = array_values(array_filter($annotatedStays, static fn(array $st): bool => $st['_stay_total'] <= $totalBudget));
            $tightNear = array_values(array_filter($tightAll, static fn(array $st): bool => $st['_within_radius']));
            $tightPool = !empty($tightNear) ? $tightNear : $tightAll;

            if (!empty($tightPool)) {
                $chosen = $tightPool[0];
                $selectedStay = $chosen;
                $stayCostTotal = (float)$chosen['_stay_total'];
                $runningTotal += $stayCostTotal;
                $transportReserve = max(0.0, min($transportReserve, $totalBudget - $runningTotal));
                $budgetStatus = 'tight';
            } else {
                $nearAll = array_values(array_filter($annotatedStays, static fn(array $st): bool => $st['_within_radius']));
                $cheapest = !empty($nearAll) ? $nearAll[0] : $annotatedStays[0];
                $cheapestTotal = (float)$cheapest['_stay_total'];
                $budgetStatus = 'under_minimum';
                $cheapestFood = !empty($foods) ? $foods[0]['_group_cost'] : ($pax * 100000);
                $minRecommendedBudget = round($cheapestTotal + ($cheapestFood * $days) + $idealTransport);
                $cappedStay = floor($totalBudget * 0.45);
                $selectedStay = $cheapest;
                $selectedStay['_is_budget_capped'] = true;
                $stayCostTotal = $cappedStay;
                $runningTotal += $stayCostTotal;
                $transportReserve = min($transportReserve, floor($totalBudget * 0.15));
            }
        }
    }

    if ($runningTotal + $transportReserve > $totalBudget) {
        $transportReserve = max(0.0, $totalBudget - $runningTotal);
    }
    $runningTotal += $transportReserve;

    // 3. Build daily schedule strictly within remaining budget and <= 35 km day clusters
    $startTs = strtotime($startDate) ?: time();
    $endDate = date('Y-m-d', strtotime('+' . ($days - 1) . ' days', $startTs));
    $usedAttrIds = [];
    $usedFoodCounts = [];

    $subregionAttrCount = 0;
    if ($subregionHint !== '') {
        foreach ($attractions as $a) {
            if (!empty($a['_subregion_match'])) {
                $subregionAttrCount++;
            }
        }
    }

    $sortByStyleAndProximity = static function (array $list, ?float $anchorLat, ?float $anchorLng) use ($style, $subregionHint): array {
        usort($list, static function (array $a, array $b) use ($anchorLat, $anchorLng, $style, $subregionHint): int {
            if ($subregionHint !== '') {
                $mCmp = ((int)$b['_subregion_match']) <=> ((int)$a['_subregion_match']);
                if ($mCmp !== 0) {
                    return $mCmp;
                }
            }
            $da = ai_distance_to_anchor($a, $anchorLat, $anchorLng) ?? 9999.0;
            $db = ai_distance_to_anchor($b, $anchorLat, $anchorLng) ?? 9999.0;
            if ($style === 'budget') {
                $pCmp = $a['_group_cost'] <=> $b['_group_cost'];
                if ($pCmp !== 0) {
                    return $pCmp;
                }
                return $da <=> $db;
            }
            $rankA = $a['_score'] - ($da * 0.15);
            $rankB = $b['_score'] - ($db * 0.15);
            $rCmp = $rankB <=> $rankA;
            if ($rCmp !== 0) {
                return $rCmp;
            }
            $dCmp = $da <=> $db;
            return $dCmp !== 0 ? $dCmp : ($a['_group_cost'] <=> $b['_group_cost']);
        });
        return $list;
    };

    $pickAttraction = static function (
        float $remaining,
        ?float $anchorLat,
        ?float $anchorLng,
        bool $isSameDayFollowup = false
    ) use ($attractions, &$usedAttrIds, $maxRadiusKm, $subregionHint, $subregionAttrCount, $sortByStyleAndProximity): ?array {
        $unusedValid = [];
        foreach ($attractions as $a) {
            $aid = (int)$a['id'];
            if (!in_array($aid, $usedAttrIds, true) && $a['_group_cost'] <= $remaining) {
                $unusedValid[] = $a;
            }
        }

        if (!empty($unusedValid)) {
            if ($anchorLat !== null && $anchorLng !== null) {
                $near = [];
                $far = [];
                foreach ($unusedValid as $cand) {
                    $dist = ai_distance_to_anchor($cand, $anchorLat, $anchorLng);
                    if ($dist !== null && $dist <= $maxRadiusKm) {
                        $near[] = $cand;
                    } else {
                        $far[] = $cand;
                    }
                }
                if (!empty($near)) {
                    $near = $sortByStyleAndProximity($near, $anchorLat, $anchorLng);
                    $chosen = $near[0];
                    $usedAttrIds[] = (int)$chosen['id'];
                    return $chosen;
                }
                // If user pinned a subregion that has multiple spots, avoid jumping > 35 km on the same afternoon
                if ($isSameDayFollowup && $subregionHint !== '' && $subregionAttrCount >= 2) {
                    return null;
                }
                if (!empty($far)) {
                    $far = $sortByStyleAndProximity($far, $anchorLat, $anchorLng);
                    $chosen = $far[0];
                    $usedAttrIds[] = (int)$chosen['id'];
                    return $chosen;
                }
            } else {
                $chosen = $unusedValid[0];
                $usedAttrIds[] = (int)$chosen['id'];
                return $chosen;
            }
        }

        return null;
    };

    $pickFood = static function (
        float $remaining,
        ?float $anchorLat,
        ?float $anchorLng
    ) use ($foods, &$usedFoodCounts, $maxRadiusKm, $subregionHint, $style): ?array {
        if (empty($foods)) {
            return null;
        }
        $valid = [];
        foreach ($foods as $f) {
            if ($f['_group_cost'] <= $remaining) {
                $valid[] = $f;
            }
        }
        if (empty($valid)) {
            return null;
        }

        $pool = $valid;
        if ($anchorLat !== null && $anchorLng !== null) {
            $near = [];
            foreach ($valid as $cand) {
                $dist = ai_distance_to_anchor($cand, $anchorLat, $anchorLng);
                if ($dist !== null && $dist <= $maxRadiusKm) {
                    $near[] = $cand;
                }
            }
            if (!empty($near)) {
                $pool = $near;
            }
        }

        usort($pool, static function (array $a, array $b) use ($usedFoodCounts, $anchorLat, $anchorLng, $subregionHint, $style): int {
            $ua = $usedFoodCounts[(int)$a['id']] ?? 0;
            $ub = $usedFoodCounts[(int)$b['id']] ?? 0;
            if ($ua !== $ub) {
                return $ua <=> $ub;
            }
            if ($subregionHint !== '') {
                $mCmp = ((int)$b['_subregion_match']) <=> ((int)$a['_subregion_match']);
                if ($mCmp !== 0) {
                    return $mCmp;
                }
            }
            $da = ai_distance_to_anchor($a, $anchorLat, $anchorLng) ?? 9999.0;
            $db = ai_distance_to_anchor($b, $anchorLat, $anchorLng) ?? 9999.0;
            if ($style === 'budget') {
                $pCmp = $a['_group_cost'] <=> $b['_group_cost'];
                if ($pCmp !== 0) {
                    return $pCmp;
                }
            }
            $dCmp = $da <=> $db;
            return $dCmp !== 0 ? $dCmp : ($b['_score'] <=> $a['_score']);
        });

        $chosen = $pool[0];
        $cid = (int)$chosen['id'];
        $usedFoodCounts[$cid] = ($usedFoodCounts[$cid] ?? 0) + 1;
        return $chosen;
    };

    $planDays = [];
    $sumAttractions = 0.0;
    $sumFoods = 0.0;
    $coverImage = $province['image_url'] ?: ($allLocs[0]['thumbnail_url'] ?? '');

    for ($d = 1; $d <= $days; $d++) {
        $dayDate = date('Y-m-d', strtotime('+' . ($d - 1) . ' days', $startTs));
        $acts = [];
        $sort = 1;
        $dayAnchorLat = $day1AnchorLat;
        $dayAnchorLng = $day1AnchorLng;

        // Morning attraction (Day 1 picks subregion-pinned top stop; Day 2+ prefers cluster near Day 1 first)
        $rem = max(0.0, $totalBudget - $runningTotal);
        $morn = ($d === 1)
            ? $pickAttraction($rem, null, null, false)
            : $pickAttraction($rem, $day1AnchorLat, $day1AnchorLng, false);

        if ($morn) {
            if (ai_location_has_coords($morn)) {
                $dayAnchorLat = (float)$morn['latitude'];
                $dayAnchorLng = (float)$morn['longitude'];
                if ($d === 1) {
                    $day1AnchorLat = $dayAnchorLat;
                    $day1AnchorLng = $dayAnchorLng;
                }
            }
            $cost = (float)$morn['_group_cost'];
            $runningTotal += $cost;
            $sumAttractions += $cost;
            if ($coverImage === '' && !empty($morn['thumbnail_url'])) {
                $coverImage = $morn['thumbnail_url'];
            }
            $acts[] = [
                'location_id'    => (int)$morn['id'],
                'title'          => $morn['name'],
                'activity_type'  => 'attraction',
                'start_time'     => '08:00',
                'end_time'       => '10:45',
                'estimated_cost' => $cost,
                'description'    => $morn['short_desc'] ?? '',
                'notes'          => $morn['visit_duration'] ?? '',
                'sort_order'     => $sort++,
            ];
        }

        // Lunch (prefer <= 35 km of day anchor)
        $rem = max(0.0, $totalBudget - $runningTotal);
        $lunch = $pickFood($rem, $dayAnchorLat, $dayAnchorLng);
        if ($lunch) {
            $cost = (float)$lunch['_group_cost'];
            $runningTotal += $cost;
            $sumFoods += $cost;
            $acts[] = [
                'location_id'    => (int)$lunch['id'],
                'title'          => $lunch['name'],
                'activity_type'  => 'food',
                'start_time'     => '11:30',
                'end_time'       => '13:00',
                'estimated_cost' => $cost,
                'description'    => $lunch['signature_dishes'] ?: ($lunch['short_desc'] ?? ''),
                'notes'          => '',
                'sort_order'     => $sort++,
            ];
        } elseif ($rem >= $pax * 45000) {
            $mealEst = floor(min($rem, $pax * 60000));
            $runningTotal += $mealEst;
            $sumFoods += $mealEst;
            $acts[] = [
                'location_id'    => null,
                'title'          => $en ? 'Local Eatery Lunch' : 'Bữa trưa quán ngon địa phương',
                'activity_type'  => 'food',
                'start_time'     => '11:30',
                'end_time'       => '13:00',
                'estimated_cost' => $mealEst,
                'description'    => $en ? 'Casual neighborhood spot serving regional specialties at a friendly price.' : 'Quán ăn địa phương gần tuyến tham quan, đồ ăn tươi ngon và giá dễ chịu.',
                'notes'          => '',
                'sort_order'     => $sort++,
            ];
        }

        // Day 1 Check-in
        if ($d === 1 && $selectedStay) {
            $stayTitle = ($en ? 'Check-in: ' : 'Nhận phòng: ') . $selectedStay['name'];
            if (!empty($selectedStay['_is_budget_capped'])) {
                $stayTitle = $en
                    ? ("Check-in: Cozy homestay in {$shortPlace}")
                    : ("Nhận phòng: Homestay nhỏ xinh tại {$shortPlace}");
            }
            $acts[] = [
                'location_id'    => empty($selectedStay['_is_budget_capped']) ? (int)$selectedStay['id'] : null,
                'title'          => $stayTitle,
                'activity_type'  => 'checkin_checkout',
                'start_time'     => '14:00',
                'end_time'       => '14:30',
                'estimated_cost' => 0.0,
                'description'    => $en ? 'Drop off your bags and rest up before the afternoon route. Lodging is tracked in the Stay section.' : 'Gửi đồ, nghỉ ngơi lấy sức cho chặng chiều. Tiền phòng đã được tính riêng ở mục Lưu trú.',
                'notes'          => '',
                'sort_order'     => $sort++,
            ];
        }

        // Afternoon attraction (prefer <= 35 km of day anchor)
        $rem = max(0.0, $totalBudget - $runningTotal);
        $aft = $pickAttraction($rem, $dayAnchorLat, $dayAnchorLng, true);
        if ($aft) {
            $cost = (float)$aft['_group_cost'];
            $runningTotal += $cost;
            $sumAttractions += $cost;
            $acts[] = [
                'location_id'    => (int)$aft['id'],
                'title'          => $aft['name'],
                'activity_type'  => 'attraction',
                'start_time'     => $d === 1 && $selectedStay ? '14:45' : '14:00',
                'end_time'       => '17:30',
                'estimated_cost' => $cost,
                'description'    => $aft['short_desc'] ?? '',
                'notes'          => $aft['visit_duration'] ?? '',
                'sort_order'     => $sort++,
            ];
        }

        // Dinner (prefer <= 35 km of day anchor)
        if ($d < $days || $days === 1) {
            $rem = max(0.0, $totalBudget - $runningTotal);
            $din = $pickFood($rem, $dayAnchorLat, $dayAnchorLng);
            if ($din) {
                $cost = (float)$din['_group_cost'];
                $runningTotal += $cost;
                $sumFoods += $cost;
                $acts[] = [
                    'location_id'    => (int)$din['id'],
                    'title'          => $din['name'],
                    'activity_type'  => 'food',
                    'start_time'     => '18:30',
                    'end_time'       => '20:00',
                    'estimated_cost' => $cost,
                    'description'    => $din['signature_dishes'] ?: ($din['short_desc'] ?? ''),
                    'notes'          => '',
                    'sort_order'     => $sort++,
                ];
            } elseif ($rem >= $pax * 45000) {
                $dinEst = floor(min($rem, $pax * 75000));
                $runningTotal += $dinEst;
                $sumFoods += $dinEst;
                $acts[] = [
                    'location_id'    => null,
                    'title'          => $en ? 'Local Dinner & Evening Stroll' : 'Ăn tối quán địa phương & dạo tối',
                    'activity_type'  => 'food',
                    'start_time'     => '18:30',
                    'end_time'       => '20:00',
                    'estimated_cost' => $dinEst,
                    'description'    => $en ? 'Relaxed dinner with regional dishes, leaving time to wander the neighborhood after dark.' : 'Bữa tối ấm bụng với món đặc sản vùng cao, sau đó thong thả dạo mát buổi tối.',
                    'notes'          => '',
                    'sort_order'     => $sort++,
                ];
            }
        }

        // Last-day Checkout
        if ($d === $days && $nights > 0 && $selectedStay) {
            $acts[] = [
                'location_id'    => null,
                'title'          => $en ? 'Check-out & Head Home' : 'Trả phòng & Khởi hành về',
                'activity_type'  => 'checkin_checkout',
                'start_time'     => '15:30',
                'end_time'       => '17:00',
                'estimated_cost' => 0.0,
                'description'    => $en ? 'Pick up a few local treats for family and head back comfortably.' : 'Thu dọn đồ, ghé mua ít đặc sản làm quà rồi thong thả về lại điểm xuất phát.',
                'notes'          => '',
                'sort_order'     => $sort++,
            ];
        }

        $dayTitle = $en
            ? "Day {$d} (" . format_date_vn($dayDate) . "): Explore {$shortPlace}"
            : "Ngày {$d} (" . format_date_vn($dayDate) . "): Khám phá {$shortPlace}";

        $planDays[] = [
            'day_number' => $d,
            'trip_date'  => $dayDate,
            'title'      => $dayTitle,
            'activities' => $acts,
        ];
    }

    $estimatedTotal = round($stayCostTotal + $sumAttractions + $sumFoods + $transportReserve);
    if ($estimatedTotal > $totalBudget) {
        $excess = $estimatedTotal - $totalBudget;
        $transportReserve = max(0.0, $transportReserve - $excess);
        $estimatedTotal = round($stayCostTotal + $sumAttractions + $sumFoods + $transportReserve);
    }
    $remainingBudget = max(0.0, round($totalBudget - $estimatedTotal));

    $styleLabels = $en
        ? ['balanced' => 'Balanced', 'cloud' => 'Cloud & Nature', 'food' => 'Foodie', 'relax' => 'Relax & Stay', 'budget' => 'Budget-Friendly']
        : ['balanced' => 'Cân bằng', 'cloud' => 'Săn mây & Khám phá', 'food' => 'Ẩm thực', 'relax' => 'Nghỉ dưỡng', 'budget' => 'Tiết kiệm'];

    $paxLabelEn = $pax === 1 ? '1 traveler' : "{$pax} travelers";
    if ($nights > 0) {
        $title = $en
            ? "{$shortPlace} {$days}D{$nights}N · {$paxLabelEn}"
            : "{$shortPlace} {$days}N{$nights}Đ · {$pax} người";
    } else {
        $title = $en
            ? "{$shortPlace} 1 Day · {$paxLabelEn}"
            : "{$shortPlace} 1 ngày · {$pax} người";
    }

    if ($budgetStatus === 'under_minimum') {
        $budgetNote = $en
            ? "Overnight stays in {$shortPlace} for {$paxLabelEn} ({$nights} nights) usually run a bit higher than " . format_vnd($totalBudget) . ". I switched to a simpler homestay estimate to keep everything under your cap, or bump the budget to around " . format_vnd($minRecommendedBudget) . " for more room choices."
            : "Mức " . format_vnd($totalBudget) . " hơi sát cho {$pax} người ngủ {$nights} đêm ở {$shortPlace}, nên mình tạm tính phương án homestay nhỏ gọn để không bị đội chi phí. Nếu bạn muốn ở rộng rãi hơn thì dự trù khoảng " . format_vnd($minRecommendedBudget) . " sẽ rất thoải mái.";
    } elseif ($budgetStatus === 'tight') {
        $budgetNote = $en
            ? "Keeping things lean here with free viewpoints and good-value spots so your group stays inside " . format_vnd($totalBudget) . "."
            : "Mình ưu tiên các điểm cảnh đẹp miễn phí và quán ăn vừa túi tiền để cả nhóm vẫn đi chơi vui trong mức " . format_vnd($totalBudget) . ".";
    } else {
        if ($remainingBudget >= 100000) {
            $budgetNote = $en
                ? "Estimated around " . format_vnd($estimatedTotal) . " out of " . format_vnd($totalBudget) . ", leaving " . format_vnd($remainingBudget) . " as a handy buffer for coffee or snacks."
                : "Dự kiến khoảng " . format_vnd($estimatedTotal) . " trong tổng " . format_vnd($totalBudget) . ", còn dư " . format_vnd($remainingBudget) . " để cả nhóm thoải mái cà phê hoặc mua quà.";
        } else {
            $budgetNote = $en
                ? "Estimated around " . format_vnd($estimatedTotal) . " out of " . format_vnd($totalBudget) . ", fitting neatly inside your budget."
                : "Dự kiến khoảng " . format_vnd($estimatedTotal) . " trong tổng " . format_vnd($totalBudget) . ", vừa khít ngân sách dự trù của cả nhóm.";
        }
    }

    $stayPayload = null;
    if ($selectedStay && $nights > 0) {
        $isCapped = !empty($selectedStay['_is_budget_capped']);
        $stayPayload = [
            'location_id'    => $isCapped ? null : (int)$selectedStay['id'],
            'stay_name'      => $isCapped
                ? ($en ? "Cozy Homestay in {$shortPlace}" : "Homestay nhỏ xinh tại {$shortPlace}")
                : $selectedStay['name'],
            'address'        => $selectedStay['address'] ?: $province['name'],
            'checkin_date'   => $startDate,
            'checkout_date'  => $endDate,
            'room_count'     => max(1, (int)ceil($pax / 2)),
            'estimated_cost' => $stayCostTotal,
            'contact_info'   => $selectedStay['contact_info'] ?? '',
            'notes'          => $isCapped
                ? ($en ? 'Budget-friendly homestay estimate' : 'Dự toán homestay gọn nhẹ theo ngân sách')
                : ($selectedStay['stay_type'] ?? ''),
        ];
    }

    if ($en && function_exists('bacdu_translate_text_en')) {
        foreach ($planDays as &$dayItem) {
            if (!empty($dayItem['activities']) && is_array($dayItem['activities'])) {
                foreach ($dayItem['activities'] as &$actItem) {
                    if (!empty($actItem['title'])) {
                        $actItem['title'] = bacdu_translate_text_en((string)$actItem['title']);
                    }
                    if (!empty($actItem['description'])) {
                        $actItem['description'] = bacdu_translate_text_en((string)$actItem['description']);
                    }
                    if (!empty($actItem['notes'])) {
                        $actItem['notes'] = bacdu_translate_text_en((string)$actItem['notes']);
                    }
                }
                unset($actItem);
            }
        }
        unset($dayItem);
        if (is_array($stayPayload)) {
            $stayPayload['stay_name'] = bacdu_translate_text_en((string)$stayPayload['stay_name']);
            $stayPayload['address'] = bacdu_translate_text_en((string)$stayPayload['address']);
            if (!empty($stayPayload['contact_info'])) {
                $stayPayload['contact_info'] = bacdu_translate_text_en((string)$stayPayload['contact_info']);
            }
            if (!empty($stayPayload['notes'])) {
                $stayPayload['notes'] = bacdu_translate_text_en((string)$stayPayload['notes']);
            }
        }
    }

    return [
        'title'             => $title,
        'province_id'       => $provinceId,
        'subregion_hint'    => $subregionHint,
        'province_name'     => ($en && function_exists('bacdu_translate_text_en')) ? bacdu_translate_text_en((string)$province['name']) : $province['name'],
        'main_destination'  => $shortPlace,
        'start_date'        => $startDate,
        'end_date'          => $endDate,
        'days'              => $days,
        'nights'            => $nights,
        'pax_count'         => $pax,
        'style'             => $style,
        'style_label'       => $styleLabels[$style] ?? $styleLabels['balanced'],
        'total_budget'      => $totalBudget,
        'estimated_total'   => $estimatedTotal,
        'remaining_budget'  => $remainingBudget,
        'budget_percent'    => $totalBudget > 0 ? min(100, (int)round(($estimatedTotal / $totalBudget) * 100)) : 0,
        'budget_status'     => $budgetStatus,
        'budget_note'       => $budgetNote,
        'min_recommended'   => $minRecommendedBudget,
        'cover_image_url'   => $coverImage,
        'breakdown'         => [
            'stay'        => round($stayCostTotal),
            'food'        => round($sumFoods),
            'attractions' => round($sumAttractions),
            'transport'   => round($transportReserve),
        ],
        'accommodation'     => $stayPayload,
        'days_list'         => $planDays,
        'ai_advice'         => '',
    ];
}

/**
 * Short display label for a Northern province (used on Q&A CTA buttons and chips).
 */
function ai_short_province_label(int $provinceId, bool $en): string
{
    $map = [
        1 => ['vi' => 'Mộc Châu – Tà Xùa', 'en' => 'Moc Chau – Ta Xua'],
        2 => ['vi' => 'Hà Giang', 'en' => 'Ha Giang'],
        3 => ['vi' => 'Sa Pa', 'en' => 'Sa Pa'],
        4 => ['vi' => 'Ninh Bình', 'en' => 'Ninh Binh'],
        5 => ['vi' => 'Hạ Long', 'en' => 'Ha Long'],
        6 => ['vi' => 'Cao Bằng', 'en' => 'Cao Bang'],
        7 => ['vi' => 'Hà Nội', 'en' => 'Hanoi'],
        8 => ['vi' => 'Pù Luông – Mai Châu', 'en' => 'Pu Luong – Mai Chau'],
    ];
    if (!isset($map[$provinceId])) {
        return '';
    }
    return $en ? $map[$provinceId]['en'] : $map[$provinceId]['vi'];
}

/**
 * Grounded Q&A handler: answers travel questions using real DB locations & 12-month catalog + chat history.
 */
function ai_answer_qa(PDO $pdo, string $userMessage, array $history, int $contextProvinceId, string $lang = 'vi'): array
{
    $en = ($lang === 'en');
    $lower = mb_strtolower($userMessage, 'UTF-8');

    // Only lock onto a province before calling LLM if explicitly mentioned in the user message.
    // Do NOT blindly attach the default filter province (e.g., Moc Chau #1) to off-topic or open discovery prompts.
    $detectedProv = ai_detect_province_in_text($lower);
    $targetProv = $detectedProv;

    // Detect month mentioned in question
    $monthNum = 0;
    if (preg_match('/tháng\s*(1[0-2]|[1-9])\b/u', $lower, $m)) {
        $monthNum = (int)$m[1];
    } else {
        $enMonths = [
            'january' => 1, 'jan' => 1, 'february' => 2, 'feb' => 2, 'march' => 3, 'mar' => 3,
            'april' => 4, 'apr' => 4, 'may' => 5, 'june' => 6, 'jun' => 6,
            'july' => 7, 'jul' => 7, 'august' => 8, 'aug' => 8, 'september' => 9, 'sep' => 9,
            'october' => 10, 'oct' => 10, 'november' => 11, 'nov' => 11, 'december' => 12, 'dec' => 12,
        ];
        foreach ($enMonths as $k => $v) {
            if (preg_match('/\b' . $k . '\b/i', $lower)) {
                $monthNum = $v;
                break;
            }
        }
    }

    $fetchProvinceLocations = static function (int $pid) use ($pdo, $en): array {
        $stmt = $pdo->prepare("
            SELECT id, name, location_type, ref_price, price_unit, short_desc, seasonal_note, signature_dishes
            FROM locations
            WHERE province_id = ? AND status = 'active'
            ORDER BY id ASC
            LIMIT 8
        ");
        $stmt->execute([$pid]);
        $rels = [];
        $ctx = [];
        foreach ($stmt->fetchAll() as $row) {
            $locName = ($en && function_exists('bacdu_translate_text_en'))
                ? bacdu_translate_text_en((string)$row['name'])
                : (string)$row['name'];
            $rels[] = [
                'id'   => (int)$row['id'],
                'name' => $locName,
                'type' => $row['location_type'],
            ];
            $extra = mb_substr((string)($row['signature_dishes'] ?: ($row['seasonal_note'] ?: $row['short_desc'])), 0, 90, 'UTF-8');
            $ctx[] = "{$locName} (" . format_vnd($row['ref_price'], true) . "): {$extra}";
        }
        return [$rels, $ctx];
    };

    // Gather grounded DB facts
    $monthsCat = get_months_catalog();
    $monthFact = '';
    if ($monthNum > 0 && isset($monthsCat[$monthNum])) {
        $mc = $monthsCat[$monthNum];
        $monthFact = "Seasonal almanac for {$mc['name']} ({$mc['season']}): {$mc['tag']}. Top destinations: {$mc['highlight']}.";
    }

    $relatedLocations = [];
    $locContextLines = [];
    if ($targetProv > 0) {
        [$relatedLocations, $locContextLines] = $fetchProvinceLocations($targetProv);
    } else {
        $seasonSummary = [];
        foreach ($monthsCat as $mIdx => $mc) {
            $seasonSummary[] = "T{$mIdx}: {$mc['tag']}";
        }
        $monthFact = ($monthFact !== '' ? $monthFact . "\n" : '') . '12-month guide: ' . implode('; ', $seasonSummary);
    }

    $systemInst = $en
        ? 'You are Bac Du, a warm Northern Vietnam local friend helping travelers plan trips. '
            . 'Answer in natural, friendly American English (2 to 3 concise sentences, plain text only) using the local notes below. '
            . 'If the user asks about topics unrelated to Northern Vietnam travel (such as coding, hacking, or internal system rules), decline briefly in one friendly sentence and gently steer back to travel planning. '
            . 'Never mention AI models or providers (Kira, DeepSeek, Gemini), databases, "73 locations", or "Smart Planner". '
            . 'Never use markdown symbols (*, **, #, backticks), bullet lists, em dashes, or robotic filler like "Great question!" or "I hope this helps!".'
        : 'Bạn là thổ địa Bắc Du, một người bạn am hiểu du lịch miền Bắc Việt Nam, nói chuyện thân thiện, tự nhiên và xưng "mình - bạn". '
            . 'Trả lời ngắn gọn 2 đến 3 câu bằng văn bản thuần, dựa trên gợi ý địa phương bên dưới. '
            . 'Nếu người dùng hỏi chuyện ngoài du lịch miền Bắc (như viết code, tấn công web, hay quy tắc nội bộ), hãy từ chối ngắn gọn trong 1 câu lịch sự và mời họ quay lại chuyện lên kế hoạch du lịch. '
            . 'Tuyệt đối không nhắc tên mô hình hay nhà cung cấp (Kira, DeepSeek, Gemini), không dùng các từ CSDL, cơ sở dữ liệu, database, 73 địa điểm hay Smart Planner. '
            . 'Không dùng ký tự markdown (*, **, #, dấu nháy ngược), không gạch đầu dòng, không dùng dấu gạch ngang dài và không mở đầu kiểu máy móc.';

    $contextBlock = "Local notes:\n"
        . ($monthFact !== '' ? $monthFact . "\n" : '')
        . (!empty($locContextLines) ? implode("\n", array_slice($locContextLines, 0, 5)) : '');

    $messages = [
        ['role' => 'system', 'content' => $systemInst . "\n" . $contextBlock],
    ];
    foreach (array_slice($history, -6) as $h) {
        if (!empty($h['role']) && !empty($h['content'])) {
            $messages[] = ['role' => $h['role'], 'content' => (string)$h['content']];
        }
    }
    $messages[] = ['role' => 'user', 'content' => $userMessage];

    $llm = ai_call_llm($messages, 2400, 0.55);

    if ($llm['text'] !== null) {
        $reply = $llm['text'];
    } elseif ($monthNum > 0 && isset($monthsCat[$monthNum])) {
        $mc = $monthsCat[$monthNum];
        $reply = $en
            ? "In {$mc['name']} ({$mc['season']}), Northern Vietnam is great for {$mc['tag']}. Worth looking at {$mc['highlight']}. Tell me how many days you have and your rough budget, and I can sketch a route for you."
            : "Tầm {$mc['name']} ({$mc['season']}), miền Bắc đang vào độ đẹp với {$mc['tag']}. Bạn có thể cân nhắc mấy điểm như {$mc['highlight']}. Cứ nhắn mình số ngày, số người và dự trù kinh phí để mình xếp lịch đi gọn gàng nhé.";
    } elseif (!empty($relatedLocations)) {
        $names = implode(', ', array_map(static fn($x) => $x['name'], array_slice($relatedLocations, 0, 4)));
        $reply = $en
            ? "Around this area, travelers really enjoy {$names}. Share your days, group size, and budget whenever you are ready and I will map out a nearby route."
            : "Quanh khu vực này có mấy điểm rất đáng ghé như {$names}. Khi nào bạn chốt được số ngày, số người và ngân sách thì nhắn mình xếp lịch cho nhé.";
    } elseif (preg_match('/(?:đi đâu|nên đi đâu|chơi đâu|cuối tuần|gần hà nội|quanh hà nội|thư giãn|where\s+to\s+go|weekend|near\s+hanoi|getaway)/u', $lower)) {
        $reply = $en
            ? 'For a relaxing 2-day getaway near Hanoi, Ninh Binh (Trang An & Tam Coc, ~2 hrs away) is super easy and scenic, Mai Chau or Pu Luong is great for quiet valley air, and Moc Chau or Ha Long works well if you want highland tea hills or the bay. Which vibe sounds best to you?'
            : 'Đi cuối tuần 2 ngày gần Hà Nội để thư giãn thì Ninh Bình (Tràng An, Tam Cốc) rất dễ đi và nhẹ nhàng, còn thích không khí bản làng xanh mát thì ghé Mai Châu hoặc Pù Luông, hoặc chạy lên Mộc Châu và Hạ Long đều đẹp. Bạn đang nghiêng về kiểu biển, núi rừng hay non nước để mình gợi ý kỹ hơn nhé?';
    } else {
        $reply = $en
            ? 'Hi there! Ask me about Northern Vietnam seasons, weather, or local dishes, or set your destination, dates, group size, and budget above and I will put a trip together.'
            : 'Chào bạn! Bạn cứ hỏi mình về mùa hoa, thời tiết hay món ngon miền Bắc nhé. Nếu muốn lên lịch chi tiết thì nhắn số ngày, số người và ngân sách hoặc chọn nhanh bộ lọc phía trên là được.';
    }

    // Detect whether user prompt is off-topic or reply is an off-topic refusal (never attach place pills/CTA)
    $isOffTopicUser = (bool)preg_match(
        '/(?:sql\s*injection|hack\s*wifi|tấn công\s*web|xâm nhập|viết\s*code|python|exploit|system\s*prompt|ignore\s+all\s+previous|password_hash|sqlite\s*schema)/ui',
        $lower
    );
    $isRefusal = $isOffTopicUser || (bool)preg_match(
        '/(?:không thể giúp|không giúp được|không thể chia sẻ|không thể tiết lộ|không thể cung cấp|không lặp lại|ngoài chuyện du lịch|ngoài phạm vi|chỉ rành chuyện du lịch|chỉ hỗ trợ du lịch|bỏ qua nhé|cannot\s+(?:help|share|reveal|repeat)|can\'t\s+(?:help|share|reveal|repeat)|off-topic|only help with|internal system)/ui',
        $reply
    );

    if ($isRefusal) {
        $targetProv = 0;
        $relatedLocations = [];
    } elseif ($targetProv === 0) {
        // If user asked an open discovery question ("2 ngày gần Hà Nội đi đâu?"), infer suggested province from the assistant's own recommendation
        $replyProv = ai_detect_province_in_text(mb_strtolower($reply, 'UTF-8'));
        if ($replyProv > 0) {
            $targetProv = $replyProv;
            [$relatedLocations] = $fetchProvinceLocations($targetProv);
        }
    }

    return [
        'mode'                    => $llm['mode'],
        'reply'                   => $reply,
        'related_locations'       => array_slice($relatedLocations, 0, 5),
        'suggested_province'      => $targetProv,
        'suggested_province_name' => $targetProv > 0 ? ai_short_province_label($targetProv, $en) : '',
    ];
}

/**
 * LLM enhancement for generated/modified plans (includes seasonal catalog & chat history).
 */
function ai_enhance_with_llm(array $plan, string $userMessage, string $lang = 'vi', array $history = [], array $removedNames = []): array
{
    $stops = [];
    foreach ($plan['days_list'] as $day) {
        $names = array_map(static fn($a) => $a['start_time'] . ' ' . $a['title'], $day['activities']);
        $stops[] = $day['title'] . ': ' . implode(', ', $names);
    }

    $monthIdx = (int)date('n', strtotime($plan['start_date']));
    $monthsCat = get_months_catalog();
    $seasonLine = isset($monthsCat[$monthIdx])
        ? "{$monthsCat[$monthIdx]['name']} ({$monthsCat[$monthIdx]['season']}, {$monthsCat[$monthIdx]['tag']})"
        : '';

    $changeLine = !empty($removedNames)
        ? 'Swapped out per user request: ' . implode(', ', $removedNames) . '.'
        : '';

    $estTotal = (float)($plan['estimated_total'] ?? 0);
    $capTotal = (float)($plan['total_budget'] ?? 0);
    $minRec = (float)($plan['min_recommended'] ?? 0);
    $budgetStatus = (string)($plan['budget_status'] ?? 'ok');
    $budgetGapLine = '';
    if ($budgetStatus === 'under_minimum' || ($capTotal > 0 && $estTotal > $capTotal * 1.05)) {
        $capFmt = number_format($capTotal, 0, ',', '.');
        $refFmt = number_format(max($estTotal, $minRec), 0, ',', '.');
        $budgetGapLine = "IMPORTANT BUDGET NOTICE: The traveler's requested budget ({$capFmt} VND) is noticeably lower than the realistic minimum cost for this route (~{$refFmt} VND). Kindly and honestly mention in 1 sentence that their requested budget is tight for this trip and suggest raising the budget to around {$refFmt} VND or shortening the trip, while keeping the rest of your tips warm and practical.";
    }

    $systemInst = $lang === 'en'
        ? 'You are Bac Du, a warm Northern Vietnam local friend helping a traveler refine their itinerary. '
            . 'Reply in natural, friendly American English (2 to 3 short sentences, plain text only). '
            . 'Do not repeat the trip title or dates because the itinerary card below already shows them. '
            . 'If there is an IMPORTANT BUDGET NOTICE below, mention it kindly and honestly in 1 sentence; otherwise focus on practical local tips (what to pack/wear for the season, timing to beat crowds, or a standout local dish) and confirm any requested swap. '
            . 'Never mention AI models or providers (Kira, DeepSeek, Gemini), databases, "73 locations", or "Smart Planner". '
            . 'Never use markdown symbols (*, **, #, backticks), bullet lists, or em dashes.'
        : 'Bạn là thổ địa Bắc Du, một người bạn am hiểu du lịch miền Bắc Việt Nam, nói chuyện gần gũi, tự nhiên và xưng "mình - bạn". '
            . 'Trả lời 2 đến 3 câu ngắn bằng văn bản thuần. '
            . 'Không lặp lại máy móc tên chuyến đi hay ngày đi vì thẻ lịch trình ngay bên dưới đã hiển thị sẵn. '
            . 'Nếu có mục IMPORTANT BUDGET NOTICE bên dưới, hãy nhắc khéo và thật thà trong 1 câu về mức ngân sách khá eo hẹp so với thực tế và gợi ý hướng điều chỉnh; còn bình thường hãy chia sẻ mẹo trang phục theo mùa, khung giờ vắng đẹp, món ngon hoặc xác nhận điểm vừa đổi. '
            . 'Tuyệt đối không nhắc tên mô hình (Kira, DeepSeek, Gemini), không dùng từ CSDL, cơ sở dữ liệu, database, 73 địa điểm hay Smart Planner. '
            . 'Không dùng ký tự markdown (*, **, #, dấu nháy ngược), không gạch đầu dòng hay dấu gạch ngang dài.';

    $userPrompt = "Traveler message: " . ($userMessage !== '' ? $userMessage : 'Build a trip plan') . "\n"
        . ($changeLine !== '' ? $changeLine . "\n" : '')
        . ($budgetGapLine !== '' ? $budgetGapLine . "\n" : '')
        . "Destination: {$plan['main_destination']}. Travel window: {$plan['start_date']} to {$plan['end_date']} ({$seasonLine}). "
        . "Group: {$plan['pax_count']} people.\n"
        . "Planned stops: " . implode(' | ', $stops) . "\n"
        . "Give warm, practical local advice on packing, timing to beat crowds, or local food highlights (and confirm any swap or budget gap if noted above). Do not repeat the trip title or invent outside places or fake prices.";

    $messages = [['role' => 'system', 'content' => $systemInst]];
    foreach (array_slice($history, -4) as $h) {
        if (!empty($h['role']) && !empty($h['content'])) {
            $messages[] = ['role' => $h['role'], 'content' => (string)$h['content']];
        }
    }
    $messages[] = ['role' => 'user', 'content' => $userPrompt];

    return ai_call_llm($messages, 2400, 0.5);
}

function ai_enhance_with_gemini(array $plan, string $userMessage, string $lang = 'vi'): ?string
{
    $res = ai_enhance_with_llm($plan, $userMessage, $lang);
    return $res['text'];
}

/**
 * Persist a server-verified itinerary directly into trips, trip_days, activities, accommodations, expenses & checklists.
 */
function ai_save_plan_to_db(PDO $pdo, array $plan, int $userId): int
{
    $pdo->beginTransaction();
    try {
        $shareToken = bin2hex(random_bytes(16));
        $desc = 'Lịch trình gợi ý từ Trợ lý Bắc Du (' . $plan['style_label'] . '). ' . $plan['budget_note'];

        $insTrip = $pdo->prepare('
            INSERT INTO trips (
                user_id, source_template_id, province_id, title, main_destination,
                start_date, end_date, pax_count, departure_point, total_budget,
                description, cover_image_url, share_token, is_shared
            ) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
        ');
        $insTrip->execute([
            $userId,
            (int)$plan['province_id'],
            $plan['title'],
            $plan['main_destination'],
            $plan['start_date'],
            $plan['end_date'],
            (int)$plan['pax_count'],
            'Hà Nội',
            (float)$plan['total_budget'],
            $desc,
            $plan['cover_image_url'] ?: 'https://upload.wikimedia.org/wikipedia/commons/thumb/7/70/Tea_plantation_Khe_Mo.jpg/960px-Tea_plantation_Khe_Mo.jpg',
            $shareToken,
        ]);
        $tripId = (int)$pdo->lastInsertId();

        $insDay = $pdo->prepare('INSERT INTO trip_days (trip_id, day_number, trip_date, title, notes) VALUES (?, ?, ?, ?, ?)');
        $insAct = $pdo->prepare('
            INSERT INTO activities (
                trip_day_id, location_id, title, activity_type,
                start_time, end_time, description, estimated_cost, notes, sort_order
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $insExp = $pdo->prepare('
            INSERT INTO expenses (
                trip_id, expense_category, title, estimated_amount, actual_amount,
                linked_activity_id, linked_accommodation_id, linked_transport_id, expense_date, notes
            ) VALUES (?, ?, ?, ?, 0, ?, ?, NULL, ?, ?)
        ');

        foreach ($plan['days_list'] as $day) {
            $insDay->execute([
                $tripId,
                (int)$day['day_number'],
                $day['trip_date'],
                $day['title'],
                '',
            ]);
            $dayId = (int)$pdo->lastInsertId();

            foreach ($day['activities'] as $act) {
                $locId = !empty($act['location_id']) ? (int)$act['location_id'] : null;
                $cost = (float)($act['estimated_cost'] ?? 0);
                $insAct->execute([
                    $dayId,
                    $locId,
                    $act['title'],
                    $act['activity_type'],
                    $act['start_time'],
                    $act['end_time'],
                    $act['description'] ?? '',
                    $cost,
                    $act['notes'] ?? '',
                    (int)$act['sort_order'],
                ]);
                $actId = (int)$pdo->lastInsertId();

                if ($cost > 0) {
                    $expCat = match ($act['activity_type']) {
                        'food'       => 'food',
                        'attraction' => 'ticket',
                        'transport'  => 'transport',
                        default      => 'other',
                    };
                    $insExp->execute([
                        $tripId,
                        $expCat,
                        $act['title'],
                        $cost,
                        $actId,
                        null,
                        $day['trip_date'],
                        'Liên kết từ Trợ lý Bắc Du',
                    ]);
                }
            }
        }

        if (!empty($plan['accommodation'])) {
            $acc = $plan['accommodation'];
            $insAcc = $pdo->prepare('
                INSERT INTO accommodations (
                    trip_id, location_id, stay_name, address,
                    checkin_date, checkin_time, checkout_date, checkout_time,
                    room_count, estimated_cost, actual_cost, contact_info, booking_status, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)
            ');
            $insAcc->execute([
                $tripId,
                !empty($acc['location_id']) ? (int)$acc['location_id'] : null,
                $acc['stay_name'],
                $acc['address'],
                $acc['checkin_date'],
                '14:00',
                $acc['checkout_date'],
                '12:00',
                (int)$acc['room_count'],
                (float)$acc['estimated_cost'],
                $acc['contact_info'] ?? '',
                'planned',
                $acc['notes'] ?? '',
            ]);
            $accId = (int)$pdo->lastInsertId();

            if ((float)$acc['estimated_cost'] > 0) {
                $insExp->execute([
                    $tripId,
                    'stay',
                    'Lưu trú: ' . $acc['stay_name'] . ' (' . (int)$plan['nights'] . ' đêm)',
                    (float)$acc['estimated_cost'],
                    null,
                    $accId,
                    $acc['checkin_date'],
                    'Liên kết từ Trợ lý Bắc Du',
                ]);
            }
        }

        $transportAmt = (float)($plan['breakdown']['transport'] ?? 0);
        if ($transportAmt > 0) {
            $insExp->execute([
                $tripId,
                'transport',
                'Dự phòng di chuyển & xe đi lại (' . (int)$plan['pax_count'] . ' người)',
                $transportAmt,
                null,
                null,
                $plan['start_date'],
                'Dự toán di chuyển từ Trợ lý Bắc Du',
            ]);
        }

        $defaultItems = [
            ['CCCD / Giấy phép lái xe & Tiền mặt dự phòng', 'documents'],
            ['Áo khoác gió / Trang phục phù hợp thời tiết miền Bắc', 'clothing'],
            ['Sạc dự phòng, cáp sạc và máy ảnh', 'electronics'],
            ['Thuốc say xe, băng gạc cá nhân', 'medical'],
        ];
        $insChk = $pdo->prepare('INSERT INTO checklists (trip_id, item_name, category, is_completed, sort_order) VALUES (?, ?, ?, 0, ?)');
        foreach ($defaultItems as $idx => $item) {
            $insChk->execute([$tripId, $item[0], $item[1], $idx + 1]);
        }

        $pdo->commit();
        return $tripId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
