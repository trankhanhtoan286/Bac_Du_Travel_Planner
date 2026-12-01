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
    echo json_encode([
        'ok'      => true,
        'reset'   => true,
        'message' => t('Đã làm mới hội thoại.', 'Conversation reset.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!check_rate_limit('ai_chat', 30, 300)) {
    http_response_code(429);
    echo json_encode([
        'ok'      => false,
        'message' => t('Bạn đang gửi yêu cầu quá nhanh. Vui lòng thử lại sau ít phút.', 'Too many requests. Please wait a moment and try again.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
record_rate_limit_failure('ai_chat', 300);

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

try {
    $pdo = get_db();
    $provinces = $pdo->query('SELECT id, name FROM provinces WHERE is_active = 1 ORDER BY id ASC')->fetchAll();

    if ($intent === 'qa') {
        $ctxProv = max(0, (int)($input['province_id'] ?? 0));
        $qa = ai_answer_qa($pdo, $message, $history, $ctxProv, $lang);

        // Append turn to multi-turn session memory
        $_SESSION['ai_chat_history'][] = ['role' => 'user', 'content' => $message];
        $_SESSION['ai_chat_history'][] = ['role' => 'assistant', 'content' => $qa['reply']];
        if (count($_SESSION['ai_chat_history']) > 12) {
            $_SESSION['ai_chat_history'] = array_slice($_SESSION['ai_chat_history'], -12);
        }

        echo json_encode([
            'ok'                 => true,
            'intent'             => 'qa',
            'mode'               => $qa['mode'],
            'reply'              => $qa['reply'],
            'related_locations'  => $qa['related_locations'],
            'suggested_province' => $qa['suggested_province'],
            'plan'               => null,
            'plan_token'         => null,
            'is_logged_in'       => is_logged_in(),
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

    $llm = ai_enhance_with_llm($plan, $message, $lang, $history, $parsed['removed_names'] ?? []);
    $mode = $llm['mode'];

    if ($llm['text'] !== null) {
        $plan['ai_advice'] = $llm['text'];
        $replyText = $llm['text'];
    } else {
        $removedNote = '';
        if (!empty($parsed['removed_names'])) {
            $removedNote = $lang === 'en'
                ? (' (replaced: ' . implode(', ', $parsed['removed_names']) . ')')
                : (' (đã thay thế: ' . implode(', ', $parsed['removed_names']) . ')');
        }
        $replyText = $lang === 'en'
            ? "Here is your {$plan['days']}D{$plan['nights']}N {$plan['main_destination']} plan for {$plan['pax_count']} travelers starting " . format_date_vn($plan['start_date']) . " within " . format_vnd($plan['total_budget']) . "{$removedNote}."
            : "Mình đã cập nhật lịch trình {$plan['main_destination']} {$plan['days']}N{$plan['nights']}Đ cho {$plan['pax_count']} người khởi hành " . format_date_vn($plan['start_date']) . " trong trần " . format_vnd($plan['total_budget']) . "{$removedNote}.";
        $plan['ai_advice'] = $replyText;
    }

    $planToken = bin2hex(random_bytes(12));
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

    echo json_encode([
        'ok'             => true,
        'intent'         => $intent,
        'mode'           => $mode,
        'plan_token'     => $planToken,
        'reply'          => $replyText,
        'parsed_filters' => $parsed,
        'plan'           => $plan,
        'is_logged_in'   => is_logged_in(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $err) {
    error_log('api/ai_chat error: ' . $err->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => t('Không thể xử lý yêu cầu AI lúc này. Vui lòng thử lại.', 'Unable to process your AI request right now. Please try again.'),
    ], JSON_UNESCAPED_UNICODE);
}
