<?php
/**
 * API Endpoint: POST api/ai_chat.php
 * Accepts chat message + 4 filter constraints, enforces CSRF & rate limits,
 * builds a budget/time/pax-constrained itinerary from the real DB, and caches it in session.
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

if (!check_rate_limit('ai_chat', 25, 300)) {
    http_response_code(429);
    echo json_encode([
        'ok'      => false,
        'message' => t('Bạn đang gửi yêu cầu quá nhanh. Vui lòng thử lại sau ít phút.', 'Too many requests. Please wait a moment and try again.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
record_rate_limit_failure('ai_chat', 300);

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

$message = mb_substr(trim((string)($input['message'] ?? '')), 0, 400, 'UTF-8');
$lang = is_en() ? 'en' : 'vi';

try {
    $pdo = get_db();
    $provinces = $pdo->query('SELECT id, name FROM provinces WHERE is_active = 1 ORDER BY id ASC')->fetchAll();

    $parsed = ai_parse_constraints($message, $input, $provinces);
    $plan = ai_build_constrained_plan($pdo, $parsed, $lang);

    $geminiAdvice = ai_enhance_with_gemini($plan, $message, $lang);
    $mode = $geminiAdvice !== null ? 'gemini' : 'smart_php';

    if ($geminiAdvice !== null) {
        $plan['ai_advice'] = $geminiAdvice;
        $replyText = $geminiAdvice;
    } else {
        $replyText = $lang === 'en'
            ? "Here is an optimized {$plan['days']}D{$plan['nights']}N {$plan['main_destination']} itinerary for {$plan['pax_count']} travelers tailored to your " . format_vnd($plan['total_budget']) . " budget ({$plan['style_label']} style)."
            : "Mình đã thiết kế lịch trình {$plan['main_destination']} {$plan['days']}N{$plan['nights']}Đ cho {$plan['pax_count']} người phù hợp với trần ngân sách " . format_vnd($plan['total_budget']) . " (gu {$plan['style_label']}).";
        $plan['ai_advice'] = $replyText;
    }

    // Store server-verified plan in session so client cannot tamper with costs/location_ids
    $planToken = bin2hex(random_bytes(12));
    if (!isset($_SESSION['ai_planner_plans']) || !is_array($_SESSION['ai_planner_plans'])) {
        $_SESSION['ai_planner_plans'] = [];
    }
    $_SESSION['ai_planner_plans'][$planToken] = $plan;
    if (count($_SESSION['ai_planner_plans']) > 10) {
        $_SESSION['ai_planner_plans'] = array_slice($_SESSION['ai_planner_plans'], -10, 10, true);
    }

    echo json_encode([
        'ok'             => true,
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
        'message' => t('Không thể tạo gợi ý lịch trình lúc này. Vui lòng thử lại.', 'Unable to generate itinerary right now. Please try again.'),
    ], JSON_UNESCAPED_UNICODE);
}
