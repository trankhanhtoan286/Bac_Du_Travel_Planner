<?php
/**
 * Bắc Du AI Travel Planner & Constraint Engine
 * - Parses Vietnamese & English chat messages + 4-filter inputs (Province, Duration, Pax, Total Budget, Style).
 * - Builds realistic day-by-day itineraries grounded strictly in the 73 active catalog locations.
 * - Enforces hard budget (<= total_budget), group-size cost scaling, and non-overlapping schedules.
 * - Optionally enhances tips via Gemini API (GEMINI_API_KEY) with zero-failure Smart PHP Fallback.
 */

require_once __DIR__ . '/helpers.php';

/**
 * Resolve optional LLM provider config (Kira AI / OpenAI-compatible / Gemini)
 * from environment variables or local gitignored config/secrets.local.php.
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

    // Auto-detect Kira AI keys (kira_...) even if pasted into GEMINI_API_KEY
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
 * Parse natural language (Vietnamese & English) merged with explicit UI filter values.
 */
function ai_parse_constraints(string $message, array $filters, array $provinces): array
{
    $msg = trim($message);
    $lower = mb_strtolower($msg, 'UTF-8');

    $provinceId = max(0, (int)($filters['province_id'] ?? 0));
    $days = (int)($filters['days'] ?? 0);
    $pax = (int)($filters['pax_count'] ?? 0);
    $budget = (float)($filters['total_budget'] ?? 0);
    $style = trim((string)($filters['style'] ?? 'balanced'));
    $startDate = trim((string)($filters['start_date'] ?? ''));

    // 1. Detect province from message (overrides filter if explicitly mentioned)
    $provKeywords = [
        1 => ['mộc châu', 'moc chau', 'tà xùa', 'ta xua', 'sơn la', 'son la', 'bắc yên', 'bac yen'],
        2 => ['hà giang', 'ha giang', 'đồng văn', 'dong van', 'mèo vạc', 'meo vac', 'lũng cú', 'lung cu', 'mã pì lèng', 'ma pi leng', 'nho quế', 'nho que'],
        3 => ['sa pa', 'sapa', 'y tý', 'y ty', 'fansipan', 'lào cai', 'lao cai', 'mường hoa', 'muong hoa', 'cát cát', 'cat cat'],
        4 => ['ninh bình', 'ninh binh', 'tràng an', 'trang an', 'tam cốc', 'tam coc', 'hang múa', 'hang mua', 'bái đính', 'bai dinh'],
        5 => ['hạ long', 'ha long', 'cô tô', 'co to', 'quảng ninh', 'quang ninh', 'yên tử', 'yen tu', 'vân đồn', 'van don'],
        6 => ['cao bằng', 'cao bang', 'bản giốc', 'ban gioc', 'pác bó', 'pac bo', 'trùng khánh', 'trung khanh', 'thang hen'],
        7 => ['hà nội', 'ha noi', 'hanoi', 'phố cổ', 'hoàn kiếm', 'hoan kiem', 'ba vì', 'ba vi', 'tây hồ'],
        8 => ['pù luông', 'pu luong', 'mai châu', 'mai chau', 'thanh hóa', 'thanh hoa', 'hòa bình', 'hoa binh', 'bản lác', 'ban lac'],
    ];
    foreach ($provKeywords as $pid => $kws) {
        foreach ($kws as $kw) {
            if (strpos($lower, $kw) !== false) {
                $provinceId = $pid;
                break 2;
            }
        }
    }

    // 2. Detect duration (days)
    if (preg_match('/(\d+)\s*(?:n|d)\s*\d+\s*(?:đ|d|n)\b/u', $lower, $m)) {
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

    // 4. Detect budget (VND) - supports "5tr", "4tr5", "5.5 triệu", "5 triệu 5", "5000k", "5.000.000", "$200"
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

    // 5. Detect style/vibe
    if (preg_match('/(?:săn mây|cloud|đèo|trek|phượt|khám phá|adventure|checkin|check-in)/u', $lower)) {
        $style = 'cloud';
    } elseif (preg_match('/(?:ẩm thực|ăn uống|đặc sản|quán ngon|food|culinary|eat)/u', $lower)) {
        $style = 'food';
    } elseif (preg_match('/(?:nghỉ dưỡng|resort|relax|thư giãn|chill|gia đình|family)/u', $lower)) {
        $style = 'relax';
    } elseif (preg_match('/(?:tiết kiệm|giá rẻ|sinh viên|budget|cheap|low cost)/u', $lower)) {
        $style = 'budget';
    }
    if (!in_array($style, ['balanced', 'cloud', 'food', 'relax', 'budget'], true)) {
        $style = 'balanced';
    }

    // 6. Detect month or explicit start_date
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
        if (preg_match('/tháng\s*(1[0-2]|[1-9])\b/u', $lower, $m)) {
            $mNum = (int)$m[1];
            $yr = (int)date('Y');
            if ($mNum < (int)date('n')) {
                $yr++;
            }
            $startDate = sprintf('%04d-%02d-10', $yr, $mNum);
        } else {
            // Default to upcoming Saturday
            $startDate = date('Y-m-d', strtotime('next saturday'));
        }
    }

    // Normalize bounds & pick smart default province if none specified
    $days = max(1, min(5, $days > 0 ? $days : 2));
    $pax = max(1, min(20, $pax > 0 ? $pax : 2));

    $validIds = array_map(static fn($p) => (int)$p['id'], $provinces);
    if (!in_array($provinceId, $validIds, true)) {
        // Choose seasonal province based on start month
        $month = (int)date('n', strtotime($startDate));
        $seasonalDefault = [
            1 => 1, 2 => 1, 3 => 2, 4 => 8, 5 => 4, 6 => 5,
            7 => 5, 8 => 6, 9 => 3, 10 => 2, 11 => 1, 12 => 1,
        ];
        $provinceId = $seasonalDefault[$month] ?? ($validIds[0] ?? 1);
    }

    // Default sensible budget if user left budget at 0
    if ($budget <= 0) {
        $budget = $pax * $days * 1200000;
    }
    $budget = max(200000, min(500000000, round($budget)));

    return [
        'province_id'  => $provinceId,
        'days'         => $days,
        'nights'       => max(0, $days - 1),
        'pax_count'    => $pax,
        'total_budget' => $budget,
        'start_date'   => $startDate,
        'style'        => $style,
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
    $days = max(1, min(5, (int)$req['days']));
    $nights = max(0, $days - 1);
    $pax = max(1, (int)$req['pax_count']);
    $totalBudget = (float)$req['total_budget'];
    $startDate = $req['start_date'];
    $style = $req['style'] ?? 'balanced';

    $stmtProv = $pdo->prepare('SELECT * FROM provinces WHERE id = ? LIMIT 1');
    $stmtProv->execute([$provinceId]);
    $province = $stmtProv->fetch();
    if (!$province) {
        throw new RuntimeException('Province not found.');
    }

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
    foreach ($allLocs as $loc) {
        $loc['_score'] = ai_score_location($loc, $style);
        $loc['_group_cost'] = ai_calc_location_cost($loc, $pax, 1);
        if ($loc['location_type'] === 'attraction') {
            $attractions[] = $loc;
        } elseif ($loc['location_type'] === 'food') {
            $foods[] = $loc;
        } elseif ($loc['location_type'] === 'stay') {
            $stays[] = $loc;
        }
    }

    // Sort attractions/foods by style score (tie-break: cheaper first for tight budgets)
    $cmpAttr = static function (array $a, array $b) use ($style): int {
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

    // Sort stays cheapest-first so we can pick the highest quality that still fits budget
    usort($stays, static fn(array $a, array $b): int => $a['_group_cost'] <=> $b['_group_cost']);

    // 1. Reserve transport/contingency (Hanoi local = smaller; mountain/island = realistic estimate)
    $isHanoi = ($provinceId === 7);
    $idealTransport = $isHanoi ? ($pax * 120000) : ($pax * 350000);
    $transportReserve = min($idealTransport, round($totalBudget * 0.18));
    $runningTotal = 0.0;

    // 2. Select lodging if $nights > 0
    $selectedStay = null;
    $stayCostTotal = 0.0;
    $budgetStatus = 'ok';
    $budgetNote = '';
    $minRecommendedBudget = 0.0;

    if ($nights > 0 && !empty($stays)) {
        $maxStayAllowance = ($style === 'relax') ? ($totalBudget * 0.55) : ($totalBudget * 0.48);
        $fittingStays = [];
        foreach ($stays as $st) {
            $cTotal = ai_calc_location_cost($st, $pax, $nights);
            $st['_stay_total'] = $cTotal;
            if ($cTotal <= ($totalBudget - $transportReserve)) {
                $fittingStays[] = $st;
            }
        }

        if (!empty($fittingStays)) {
            // Pick best stay within allowance (or cheapest fitting stay if allowance is tighter)
            $chosen = $fittingStays[0];
            foreach ($fittingStays as $fs) {
                if ($style === 'budget') {
                    $chosen = $fittingStays[0];
                    break;
                }
                if ($fs['_stay_total'] <= $maxStayAllowance) {
                    $chosen = $fs;
                }
            }
            $selectedStay = $chosen;
            $stayCostTotal = (float)$chosen['_stay_total'];
            $runningTotal += $stayCostTotal;
        } else {
            // Even the cheapest catalog stay exceeds budget -> check without transport reserve
            $cheapest = $stays[0];
            $cheapestTotal = ai_calc_location_cost($cheapest, $pax, $nights);
            if ($cheapestTotal <= $totalBudget) {
                $selectedStay = $cheapest;
                $stayCostTotal = $cheapestTotal;
                $runningTotal += $stayCostTotal;
                $transportReserve = max(0.0, min($transportReserve, $totalBudget - $runningTotal));
                $budgetStatus = 'tight';
            } else {
                // Catalog stay exceeds total budget: use budget-capped homestay allowance & warn clearly
                $budgetStatus = 'under_minimum';
                $cheapestFood = !empty($foods) ? $foods[0]['_group_cost'] : ($pax * 100000);
                $minRecommendedBudget = round($cheapestTotal + ($cheapestFood * $days) + $idealTransport);
                $cappedStay = round($totalBudget * 0.45);
                $selectedStay = $cheapest;
                $selectedStay['_is_budget_capped'] = true;
                $stayCostTotal = $cappedStay;
                $runningTotal += $stayCostTotal;
                $transportReserve = min($transportReserve, round($totalBudget * 0.15));
            }
        }
    }

    // Reserve transport inside running total so activities cannot push grand total over budget
    if ($runningTotal + $transportReserve > $totalBudget) {
        $transportReserve = max(0.0, $totalBudget - $runningTotal);
    }
    $runningTotal += $transportReserve;

    // 3. Build daily schedule strictly within remaining budget
    $startTs = strtotime($startDate) ?: time();
    $endDate = date('Y-m-d', strtotime('+' . ($days - 1) . ' days', $startTs));
    $usedAttrIds = [];
    $usedFoodIdx = 0;

    $pickAttraction = static function (float $remaining) use ($attractions, &$usedAttrIds): ?array {
        // First pass: unused attraction that fits remaining budget
        foreach ($attractions as $a) {
            $aid = (int)$a['id'];
            if (!in_array($aid, $usedAttrIds, true) && $a['_group_cost'] <= $remaining) {
                $usedAttrIds[] = $aid;
                return $a;
            }
        }
        // Second pass: unused free attraction
        foreach ($attractions as $a) {
            $aid = (int)$a['id'];
            if (!in_array($aid, $usedAttrIds, true) && $a['_group_cost'] <= 0) {
                $usedAttrIds[] = $aid;
                return $a;
            }
        }
        // Third pass: revisit a free attraction if multi-day exceeds catalog count
        foreach ($attractions as $a) {
            if ($a['_group_cost'] <= 0) {
                return $a;
            }
        }
        return null;
    };

    $pickFood = static function (float $remaining) use ($foods, &$usedFoodIdx): ?array {
        if (empty($foods)) {
            return null;
        }
        $n = count($foods);
        for ($i = 0; $i < $n; $i++) {
            $cand = $foods[($usedFoodIdx + $i) % $n];
            if ($cand['_group_cost'] <= $remaining) {
                $usedFoodIdx = ($usedFoodIdx + $i + 1) % $n;
                return $cand;
            }
        }
        return null;
    };

    $planDays = [];
    $sumAttractions = 0.0;
    $sumFoods = 0.0;
    $coverImage = $province['image_url'] ?: ($allLocs[0]['thumbnail_url'] ?? '');

    for ($d = 1; $d <= $days; $d++) {
        $dayDate = date('Y-m-d', strtotime('+' . ($d - 1) . ' days', $startTs));
        $acts = [];
        $sort = 1;

        // Morning attraction (08:00 - 10:45)
        $rem = max(0.0, $totalBudget - $runningTotal);
        $morn = $pickAttraction($rem);
        if ($morn) {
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

        // Lunch (11:30 - 13:00)
        $rem = max(0.0, $totalBudget - $runningTotal);
        $lunch = $pickFood($rem);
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
            $mealEst = min($rem, $pax * 60000);
            $runningTotal += $mealEst;
            $sumFoods += $mealEst;
            $acts[] = [
                'location_id'    => null,
                'title'          => $en ? 'Local Budget Lunch' : 'Bữa trưa đặc sản bình dân địa phương',
                'activity_type'  => 'food',
                'start_time'     => '11:30',
                'end_time'       => '13:00',
                'estimated_cost' => $mealEst,
                'description'    => $en ? 'Affordable local eateries calibrated to keep your total under budget.' : 'Quán địa phương giá hợp lý để đảm bảo tổng chi nằm gọn trong ngân sách trần.',
                'notes'          => '',
                'sort_order'     => $sort++,
            ];
        }

        // Day 1 Check-in (14:00 - 14:30, cost 0 here because stay is in accommodations)
        if ($d === 1 && $selectedStay) {
            $stayTitle = ($en ? 'Check-in: ' : 'Nhận phòng: ') . $selectedStay['name'];
            if (!empty($selectedStay['_is_budget_capped'])) {
                $stayTitle = $en
                    ? ('Check-in budget homestay near ' . get_location_short_badge($province['name']))
                    : ('Nhận phòng homestay tiết kiệm khu vực ' . get_location_short_badge($province['name']));
            }
            $acts[] = [
                'location_id'    => empty($selectedStay['_is_budget_capped']) ? (int)$selectedStay['id'] : null,
                'title'          => $stayTitle,
                'activity_type'  => 'checkin_checkout',
                'start_time'     => '14:00',
                'end_time'       => '14:30',
                'estimated_cost' => 0.0,
                'description'    => $en ? 'Lodging cost is linked separately in Accommodations to prevent double-counting.' : 'Chi phí lưu trú đã tách riêng vào mục Lưu trú & Ngân sách để tránh tính trùng.',
                'notes'          => '',
                'sort_order'     => $sort++,
            ];
        }

        // Afternoon attraction (14:45 - 17:30)
        $rem = max(0.0, $totalBudget - $runningTotal);
        $aft = $pickAttraction($rem);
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

        // Dinner (18:30 - 20:00) on overnight nights
        if ($d < $days || $days === 1) {
            $rem = max(0.0, $totalBudget - $runningTotal);
            $din = $pickFood($rem);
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
                $dinEst = min($rem, $pax * 75000);
                $runningTotal += $dinEst;
                $sumFoods += $dinEst;
                $acts[] = [
                    'location_id'    => null,
                    'title'          => $en ? 'Evening Street Food & Local Stroll' : 'Ăn tối quán địa phương & dạo phố đêm',
                    'activity_type'  => 'food',
                    'start_time'     => '18:30',
                    'end_time'       => '20:00',
                    'estimated_cost' => $dinEst,
                    'description'    => $en ? 'Flexible dinner tailored to stay comfortably inside your budget.' : 'Bữa tối linh hoạt giúp tổng chi phí vẫn nằm trong hạn mức ngân sách.',
                    'notes'          => '',
                    'sort_order'     => $sort++,
                ];
            }
        }

        // Last-day Checkout
        if ($d === $days && $nights > 0 && $selectedStay) {
            $acts[] = [
                'location_id'    => null,
                'title'          => $en ? 'Check-out & Return Trip' : 'Trả phòng & Khởi hành về điểm xuất phát',
                'activity_type'  => 'checkin_checkout',
                'start_time'     => '15:30',
                'end_time'       => '17:00',
                'estimated_cost' => 0.0,
                'description'    => $en ? 'Wrap up local souvenirs and head back safely.' : 'Thu dọn hành lý, mua đặc sản làm quà và di chuyển về.',
                'notes'          => '',
                'sort_order'     => $sort++,
            ];
        }

        $shortDest = get_location_short_badge($province['name']);
        $dayTitle = $en
            ? "Day {$d}: Explore {$shortDest}"
            : "Ngày {$d}: Khám phá {$shortDest}";

        $planDays[] = [
            'day_number' => $d,
            'trip_date'  => $dayDate,
            'title'      => $dayTitle,
            'activities' => $acts,
        ];
    }

    $estimatedTotal = round($stayCostTotal + $sumAttractions + $sumFoods + $transportReserve);
    $remainingBudget = max(0.0, round($totalBudget - $estimatedTotal));
    $shortPlace = get_location_short_badge($province['name']);

    $styleLabels = $en
        ? ['balanced' => 'Balanced', 'cloud' => 'Cloud & Nature', 'food' => 'Foodie', 'relax' => 'Relax & Stay', 'budget' => 'Budget-Friendly']
        : ['balanced' => 'Cân bằng', 'cloud' => 'Săn mây & Khám phá', 'food' => 'Ẩm thực', 'relax' => 'Nghỉ dưỡng', 'budget' => 'Tiết kiệm'];

    $title = $en
        ? "{$shortPlace} {$days}D{$nights}N ({$pax} travelers · AI Budget Plan)"
        : "{$shortPlace} {$days}N{$nights}Đ ({$pax} người · Gợi ý AI theo ngân sách)";

    if ($budgetStatus === 'under_minimum') {
        $budgetNote = $en
            ? "Note: Catalog overnight stays in {$shortPlace} typically start higher for {$pax} travelers ({$nights} nights). We capped lodging to keep your plan within " . format_vnd($totalBudget) . ", or consider ~" . format_vnd($minRecommendedBudget) . " for listed stays."
            : "Lưu ý: Mức ngân sách " . format_vnd($totalBudget) . " khá sát với giá lưu trú niêm yết tại {$shortPlace} cho {$pax} người ({$nights} đêm). Hệ thống đã tự tối ưu về mức homestay tiết kiệm để không vượt trần; mức thoải mái gợi ý từ " . format_vnd($minRecommendedBudget) . ".";
    } elseif ($budgetStatus === 'tight') {
        $budgetNote = $en
            ? "Tight budget mode applied: prioritized free viewpoints and high-value stays so total spending stays within " . format_vnd($totalBudget) . "."
            : "Đã bật chế độ tối ưu ngân sách chặt: ưu tiên điểm tham quan miễn phí và lưu trú tối ưu để tổng dự kiến không vượt " . format_vnd($totalBudget) . ".";
    } else {
        $budgetNote = $en
            ? "Budget verified: estimated " . format_vnd($estimatedTotal) . " / " . format_vnd($totalBudget) . " (buffer remaining: " . format_vnd($remainingBudget) . ")."
            : "Ngân sách tối ưu đạt chuẩn: dự kiến " . format_vnd($estimatedTotal) . " / trần " . format_vnd($totalBudget) . " (còn dư dự phòng " . format_vnd($remainingBudget) . ").";
    }

    $stayPayload = null;
    if ($selectedStay && $nights > 0) {
        $isCapped = !empty($selectedStay['_is_budget_capped']);
        $stayPayload = [
            'location_id'    => $isCapped ? null : (int)$selectedStay['id'],
            'stay_name'      => $isCapped
                ? ($en ? "Budget Homestay in {$shortPlace}" : "Homestay tiết kiệm tại {$shortPlace}")
                : $selectedStay['name'],
            'address'        => $selectedStay['address'] ?: $province['name'],
            'checkin_date'   => $startDate,
            'checkout_date'  => $endDate,
            'room_count'     => max(1, (int)ceil($pax / 2)),
            'estimated_cost' => $stayCostTotal,
            'contact_info'   => $selectedStay['contact_info'] ?? '',
            'notes'          => $isCapped
                ? ($en ? 'Budget-capped lodging estimate' : 'Mức dự toán lưu trú tối ưu theo ngân sách trần')
                : ($selectedStay['stay_type'] ?? ''),
        ];
    }

    return [
        'title'             => $title,
        'province_id'       => $provinceId,
        'province_name'     => $province['name'],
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
 * Optional LLM advice grounded strictly in the PHP-constrained plan.
 * Supports Kira AI / OpenAI-compatible chat completions and Google Gemini REST API.
 */
function ai_enhance_with_llm(array $plan, string $userMessage, string $lang = 'vi'): array
{
    $cfg = ai_get_llm_config();
    if ($cfg['provider'] === 'none' || !function_exists('curl_init')) {
        return ['mode' => 'smart_php', 'text' => null];
    }

    $stops = [];
    foreach ($plan['days_list'] as $day) {
        $names = array_map(static fn($a) => $a['start_time'] . ' ' . $a['title'], $day['activities']);
        $stops[] = $day['title'] . ': ' . implode(', ', $names);
    }

    $systemInst = $lang === 'en'
        ? 'You are Bac Du, a Northern Vietnam travel planner assistant. Reply in natural, concise American English (2-3 sentences max, plain text, no markdown bullets).'
        : 'Bạn là trợ lý du lịch miền Bắc Việt Nam Bắc Du. Trả lời bằng tiếng Việt tự nhiên, ngắn gọn (tối đa 2-3 câu, văn bản thuần, không dùng markdown hay ký tự *).';

    $userPrompt = "User request: " . ($userMessage !== '' ? $userMessage : 'Build a budget trip plan') . "\n"
        . "Verified plan: {$plan['title']}. Dates: {$plan['start_date']} to {$plan['end_date']}. "
        . "Travelers: {$plan['pax_count']}. Budget cap: {$plan['total_budget']} VND. Estimated total: {$plan['estimated_total']} VND.\n"
        . "Itinerary: " . implode(' | ', $stops) . "\n"
        . "Give practical clothing, timing, transport, or local food advice for this exact plan without inventing fake prices or outside places.";

    if ($cfg['provider'] === 'kira' || $cfg['provider'] === 'openai_compat') {
        $payload = json_encode([
            'model'       => $cfg['model'],
            'messages'    => [
                ['role' => 'system', 'content' => $systemInst],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'temperature' => 0.5,
            'max_tokens'  => 1200,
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
            CURLOPT_TIMEOUT        => 18,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $httpCode !== 200) {
            return ['mode' => 'smart_php', 'text' => null];
        }
        $decoded = json_decode($raw, true);
        $text = trim((string)($decoded['choices'][0]['message']['content'] ?? ''));
        $text = trim((string)preg_replace('/<think>.*?<\/think>/is', '', $text));
        if ($text !== '') {
            return ['mode' => $cfg['provider'], 'text' => $text];
        }
        return ['mode' => 'smart_php', 'text' => null];
    }

    // Google Gemini REST API
    $payload = json_encode([
        'contents' => [
            ['role' => 'user', 'parts' => [['text' => $systemInst . "\n" . $userPrompt]]],
        ],
        'generationConfig' => [
            'temperature'     => 0.5,
            'maxOutputTokens' => 260,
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
    $text = trim((string)($decoded['candidates'][0]['content']['parts'][0]['text'] ?? ''));
    if ($text !== '') {
        return ['mode' => 'gemini', 'text' => $text];
    }
    return ['mode' => 'smart_php', 'text' => null];
}

function ai_enhance_with_gemini(array $plan, string $userMessage, string $lang = 'vi'): ?string
{
    $res = ai_enhance_with_llm($plan, $userMessage, $lang);
    return $res['text'];
}

/**
 * Persist a server-verified AI plan directly into trips, trip_days, activities, accommodations, expenses & checklists.
 */
function ai_save_plan_to_db(PDO $pdo, array $plan, int $userId): int
{
    $pdo->beginTransaction();
    try {
        $shareToken = bin2hex(random_bytes(16));
        $desc = 'Kế hoạch được tạo tự động từ Trợ lý Bắc Du AI (' . $plan['style_label'] . '). ' . $plan['budget_note'];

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

        // Insert days, activities & linked expenses (zero double-counting)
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
                        'Tự động liên kết từ Trợ lý AI',
                    ]);
                }
            }
        }

        // Insert lodging & linked accommodation expense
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
                    'Tự động liên kết từ Trợ lý AI',
                ]);
            }
        }

        // Insert transport/contingency reserve expense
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
                'Dự toán di chuyển từ Trợ lý AI',
            ]);
        }

        // Starter checklist tailored to Northern Vietnam trip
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
