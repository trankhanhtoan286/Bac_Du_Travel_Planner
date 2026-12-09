<?php
/**
 * API Endpoint: POST api/ai_save_trip.php
 * Saves a server-verified session AI plan into the authenticated user's trips workspace.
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
    $pendingTok = trim((string)($_POST['plan_token'] ?? ''));
    if ($pendingTok !== '') {
        $_SESSION['pending_ai_plan_token'] = $pendingTok;
    }
    set_flash('warning', t('Vui lòng đăng nhập để lưu lịch trình AI vào Chuyến đi của tôi.', 'Please sign in to save this AI itinerary to My Trips.'));
    $redirTarget = $pendingTok !== '' ? ('trips.php?apply_ai_plan=' . $pendingTok) : 'trips.php';
    echo json_encode([
        'ok'            => false,
        'require_login' => true,
        'login_url'     => 'auth.php?tab=login&redirect=' . urlencode($redirTarget),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$planToken = trim((string)($_POST['plan_token'] ?? ''));

$plans = $_SESSION['ai_planner_plans'] ?? [];
if ($planToken === '' || !isset($plans[$planToken]) || !is_array($plans[$planToken])) {
    http_response_code(404);
    echo json_encode([
        'ok'      => false,
        'message' => t('Bản nháp lịch trình AI đã hết hạn. Vui lòng bấm gợi ý lại.', 'This AI itinerary draft has expired. Please generate a new suggestion.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $user = current_user();
    $pdo = get_db();
    $tripId = ai_save_plan_to_db($pdo, $plans[$planToken], (int)$user['id']);
    unset($_SESSION['pending_ai_plan_token']);

    set_flash(
        'success',
        t(
            'Đã lưu lịch trình AI thành chuyến đi cá nhân thành công! Bạn có thể tiếp tục tùy chỉnh bên dưới.',
            'Saved your AI itinerary to My Trips! You can customize every stop and expense below.'
        )
    );

    echo json_encode([
        'ok'           => true,
        'trip_id'      => $tripId,
        'redirect_url' => 'trip_detail.php?id=' . $tripId,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $err) {
    error_log('api/ai_save_trip error: ' . $err->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => t('Không thể lưu chuyến đi lúc này. Vui lòng thử lại.', 'Unable to save this trip right now. Please try again.'),
    ], JSON_UNESCAPED_UNICODE);
}
