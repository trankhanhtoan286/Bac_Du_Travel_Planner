<?php
/**
 * API Endpoint: POST api/ai_chat.php (v2)
 * Supports:
 *  - action='reset': clears multi-turn session history & active edit state
 *  - intent='qa': grounded Northern Vietnam travel Q&A with clickable DB spot links
 *  - intent='plan': new hard-constrained itinerary (province, start_date, days, pax, max budget, style)
 *  - intent='modify': multi-turn refinement of active itinerary (exclude/swap stops, cheaper stay, change pax/days/budget)
 */
require_once __DIR__ . '/../includes/ai_planner.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method Not Allowed']);
    exit;
}

if (!verify_csrf()) {
    http_response_code(403);
    echo json_encode([
        'ok'      => false,
        'message' => t('Phiên làm việc không hợp lệ, vui lòng tải lại trang.', 'Invalid session token. Please reload the page.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode([
        'ok'            => false,
        'require_login' => true,
        'login_url'     => 'auth.php?tab=login',
        'message'       => t('Vui lòng đăng nhập để trò chuyện cùng Trợ lý Bắc Du.', 'Please sign in to chat with the Bac Du Travel Assistant.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = file_get_contents('php://input');
$input = [];
if ($rawBody !== false && trim($rawBody) !== '' && str_starts_with(trim($rawBody), '{')) {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}
if (empty($input)) {
    $input = $_POST;
}

$action = trim((string)($input['action'] ?? 'chat'));
if ($action === 'reset') {
    unset($_SESSION['ai_chat_history'], $_SESSION['ai_last_plan_token'], $_SESSION['ai_excluded_ids']);
    $_SESSION['ai_reset_ts'] = microtime(true);
    echo json_encode([
        'ok'      => true,
        'reset'   => true,
        'message' => t('Đã làm mới cuộc trò chuyện rồi nhé.', 'Started a fresh conversation.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$message = mb_substr(trim((string)($input['message'] ?? '')), 0, 500, 'UTF-8');
$forcePlan = ((string)($input['force_plan'] ?? '') === '1');
$lang = is_en() ? 'en' : 'vi';

if (!isset($_SESSION['ai_chat_history']) || !is_array($_SESSION['ai_chat_history'])) {
    $_SESSION['ai_chat_history'] = [];
}
$history = $_SESSION['ai_chat_history'];

$lastPlanToken = (string)($_SESSION['ai_last_plan_token'] ?? '');
$lastPlan = ($lastPlanToken !== '' && isset($_SESSION['ai_planner_plans'][$lastPlanToken]))
    ? $_SESSION['ai_planner_plans'][$lastPlanToken]
    : null;
$prevExcluded = isset($_SESSION['ai_excluded_ids']) && is_array($_SESSION['ai_excluded_ids'])
    ? $_SESSION['ai_excluded_ids']
    : [];

$intent = ai_classify_intent($message, $forcePlan, $lastPlan);

$loggedInSnap = is_logged_in();

try {
    $pdo = get_db();
    $provinces = $pdo->query('SELECT id, name FROM provinces WHERE is_active = 1 ORDER BY id ASC')->fetchAll();

    if ($intent === 'qa') {
        $ctxProv = $lastPlan ? (int)($lastPlan['province_id'] ?? 0) : max(0, (int)($input['province_id'] ?? 0));
        $ctxSub = $lastPlan ? (string)($lastPlan['subregion_hint'] ?? '') : trim((string)($input['subregion_hint'] ?? ''));
        $reqTs = microtime(true);
        $reopenSession = (session_status() === PHP_SESSION_ACTIVE);
        if ($reopenSession) {
            session_write_close();
        }
        $qa = ai_answer_qa($pdo, $message, $history, $ctxProv, $lang, $ctxSub, $lastPlan !== null);
        if ($reopenSession && session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        if ((float)($_SESSION['ai_reset_ts'] ?? 0) < $reqTs) {
            // Append turn to multi-turn session memory
            $_SESSION['ai_chat_history'][] = ['role' => 'user', 'content' => $message];
            $_SESSION['ai_chat_history'][] = ['role' => 'assistant', 'content' => $qa['reply']];
            if (count($_SESSION['ai_chat_history']) > 12) {
                $_SESSION['ai_chat_history'] = array_slice($_SESSION['ai_chat_history'], -12);
            }
        }

        echo json_encode([
            'ok'                       => true,
            'intent'                   => 'qa',
            'mode'                     => $qa['mode'],
            'reply'                    => $qa['reply'],
            'related_locations'        => $qa['related_locations'],
            'suggested_province'       => $qa['suggested_province'],
            'suggested_province_name'  => $qa['suggested_province_name'] ?? '',
            'suggested_subregion'      => $qa['suggested_subregion'] ?? '',
            'suggested_subregion_name' => $qa['suggested_subregion_name'] ?? '',
            'plan'                     => null,
            'plan_token'               => null,
            'is_logged_in'             => $loggedInSnap,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 'plan' or 'modify'
    $basePlan = ($intent === 'modify') ? $lastPlan : null;
    if ($intent === 'plan') {
        $prevExcluded = [];
    }

    $parsed = ai_parse_constraints($message, $input, $provinces, $basePlan, $prevExcluded);
    $plan = ai_build_constrained_plan($pdo, $parsed, $lang);
    $parsed['total_budget'] = $plan['total_budget'];
    $parsed['budget_mode'] = $plan['budget_mode'];
    $parsed['budget_explicit'] = $plan['budget_explicit'];

    $reqTs = microtime(true);
    $reopenSession = (session_status() === PHP_SESSION_ACTIVE);
    if ($reopenSession) {
        session_write_close();
    }
    $llm = ai_enhance_with_llm($plan, $message, $lang, $history, $parsed['removed_names'] ?? []);
    if ($reopenSession && session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $mode = $llm['mode'];

    if ($llm['text'] !== null) {
        $replyText = ai_sanitize_llm_reply((string)$llm['text'], $lang === 'en');
        $plan['ai_advice'] = $replyText;
    } else {
        $fmtAdviceMoney = static fn(float $v): string => $lang === 'en'
            ? (number_format(round($v), 0, '.', ',') . ' VND')
            : (number_format(round($v), 0, ',', '.') . 'đ');
        $budgetStatus = (string)($plan['budget_status'] ?? 'ok');
        $minRec = (float)($plan['min_recommended'] ?? 0);

        $parts = [];
        if (!empty($parsed['removed_names'])) {
            $swapped = implode(', ', $parsed['removed_names']);
            $parts[] = $lang === 'en'
                ? "All set, I swapped out {$swapped} and adjusted the route below so your stops stay close together."
                : "Mình đã đổi {$swapped} sang điểm khác thuận đường hơn rồi nhé.";
        } else {
            $parts[] = $lang === 'en'
                ? "Your route around {$plan['main_destination']} is ready below, grouped by nearby stops so you spend less time on the road."
                : "Mình đã xếp lịch đi {$plan['main_destination']} bên dưới theo cụm điểm gần nhau để cả nhóm đỡ di chuyển nhiều.";
        }

        if (!empty($parsed['budget_capped_max'])) {
            $parts[] = $lang === 'en'
                ? 'Note that trip budgets are capped at ' . $fmtAdviceMoney(BACDU_MAX_TRIP_BUDGET) . ' maximum, which easily covers a luxury itinerary here.'
                : 'Lưu ý trần ngân sách tối đa mỗi chuyến là ' . $fmtAdviceMoney(BACDU_MAX_TRIP_BUDGET) . ', dư sức đi theo phong cách thoải mái nhất rồi nhé.';
        } elseif ($budgetStatus === 'under_minimum' && $minRec > 0) {
            $parts[] = $lang === 'en'
                ? 'Because ' . $fmtAdviceMoney((float)$plan['total_budget']) . ' is quite tight for overnight stays here, I used a lean homestay estimate, or consider raising the budget to ~' . $fmtAdviceMoney($minRec) . ' for more comfort.'
                : 'Vì mức ' . $fmtAdviceMoney((float)$plan['total_budget']) . ' hơi sát cho chuyến qua đêm nên mình tạm tính phương án homestay nhỏ gọn để không vượt trần, hoặc bạn cân nhắc nâng lên tầm ' . $fmtAdviceMoney($minRec) . ' sẽ thoải mái hơn.';
        } elseif ($budgetStatus === 'tight') {
            $parts[] = $lang === 'en'
                ? 'I prioritized free viewpoints and value eateries so everything stays neatly within your budget.'
                : 'Mình đã ưu tiên các điểm cảnh đẹp miễn phí và quán ăn vừa túi tiền để không vượt mức dự trù.';
        } else {
            $parts[] = $lang === 'en'
                ? 'Pack comfortable walking shoes and a light jacket for the evening, and try hitting the morning stop early to beat the crowds.'
                : 'Bạn nhớ chuẩn bị giày đi bộ êm chân, thêm áo khoác mỏng cho buổi tối và đi sớm điểm buổi sáng một chút sẽ vắng và mát mẻ hơn nhé.';
        }

        $replyText = implode(' ', $parts);
        $plan['ai_advice'] = $replyText;
    }

    $planToken = bin2hex(random_bytes(12));
    if ((float)($_SESSION['ai_reset_ts'] ?? 0) < $reqTs) {
        if (!isset($_SESSION['ai_planner_plans']) || !is_array($_SESSION['ai_planner_plans'])) {
            $_SESSION['ai_planner_plans'] = [];
        }
        $_SESSION['ai_planner_plans'][$planToken] = $plan;
        if (count($_SESSION['ai_planner_plans']) > 10) {
            $_SESSION['ai_planner_plans'] = array_slice($_SESSION['ai_planner_plans'], -10, 10, true);
        }
        $_SESSION['ai_last_plan_token'] = $planToken;
        $_SESSION['ai_excluded_ids'] = $parsed['exclude_location_ids'] ?? [];

        // Record compact multi-turn memory
        $userMem = $message !== '' ? $message : "Plan {$plan['main_destination']} {$plan['days']}D {$plan['pax_count']} pax {$plan['total_budget']} VND";
        $_SESSION['ai_chat_history'][] = ['role' => 'user', 'content' => $userMem];
        $_SESSION['ai_chat_history'][] = ['role' => 'assistant', 'content' => $replyText];
        if (count($_SESSION['ai_chat_history']) > 12) {
            $_SESSION['ai_chat_history'] = array_slice($_SESSION['ai_chat_history'], -12);
        }
    }

    echo json_encode([
        'ok'             => true,
        'intent'         => $intent,
        'mode'           => $mode,
        'plan_token'     => $planToken,
        'reply'          => $replyText,
        'parsed_filters' => $parsed,
        'plan'           => $plan,
        'is_logged_in'   => $loggedInSnap,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $err) {
    error_log('api/ai_chat error: ' . $err->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => t('Kết nối đang hơi trục trặc một chút, bạn thử gửi lại giúp mình nhé.', 'Something hiccuped on our end. Please try sending that again.'),
    ], JSON_UNESCAPED_UNICODE);
}
