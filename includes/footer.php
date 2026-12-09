<footer class="footer-bacdu">
  <div class="container">
    <div class="row g-4 pb-4 border-bottom border-secondary border-opacity-25">
      <div class="col-lg-4">
        <div class="mb-3">
          <p class="h5 mb-1 text-white fw-bold font-sans-title"><?= e(APP_NAME) ?> — Travel Planner</p>
          <small class="text-white-50">Nền tảng lịch trình 12 tháng và kế hoạch du lịch miền Bắc</small>
        </div>
        <p class="small text-white-50 mb-3">
          Giúp bạn trả lời trọn vẹn: Tháng này nên đi đâu ở miền Bắc? Đi mấy ngày, tham quan đâu, ăn ở đâu, nghỉ ở đâu và biến gợi ý của Ban biên tập thành kế hoạch cá nhân độc lập.
        </p>
        <div class="d-flex flex-wrap gap-2 small">
          <span class="slip-tag slip-tag-jade">
            <i class="bi bi-database-check me-1"></i>DB: <?= strtoupper(defined('ACTIVE_DB_DRIVER') ? ACTIVE_DB_DRIVER : 'MYSQL') ?>
          </span>
          <span class="slip-tag slip-tag-amber">
            <i class="bi bi-map me-1"></i>OpenStreetMap + Leaflet
          </span>
        </div>
      </div>

      <div class="col-6 col-lg-2 offset-lg-1">
        <p class="h6 text-white fw-bold font-sans-title mb-3">Khám phá theo mùa</p>
        <ul class="list-unstyled small d-flex flex-column gap-2">
          <li><a href="templates.php?month=2">Tháng 2: Hoa mận Mộc Châu</a></li>
          <li><a href="templates.php?month=3">Tháng 3: Hoa lê Hà Giang</a></li>
          <li><a href="templates.php?month=5">Tháng 5: Lúa vàng Ninh Bình</a></li>
          <li><a href="templates.php?month=7">Tháng 7: Vịnh Hạ Long</a></li>
          <li><a href="templates.php?month=9">Tháng 9: Mùa vàng Sa Pa</a></li>
          <li><a href="templates.php?month=12">Tháng 12: Săn mây Tà Xùa</a></li>
        </ul>
      </div>

      <div class="col-6 col-lg-2">
        <p class="h6 text-white fw-bold font-sans-title mb-3">Công cụ lập kế hoạch</p>
        <ul class="list-unstyled small d-flex flex-column gap-2">
          <li><a href="templates.php">Lịch trình mẫu 12 tháng</a></li>
          <li><a href="locations.php">Điểm tham quan, Ăn uống, Lưu trú</a></li>
          <li><a href="trips.php">Tạo và quản lý chuyến đi</a></li>
          <li><a href="experiences.php">Trải nghiệm cộng đồng</a></li>
          <li><a href="favorites.php">Địa điểm đã lưu</a></li>
        </ul>
      </div>

      <div class="col-lg-3">
        <p class="h6 text-white fw-bold font-sans-title mb-3">Tài khoản Demo nhanh</p>
        <div class="p-3 rounded-3 bg-white bg-opacity-10 border border-secondary border-opacity-25 small" style="font-size: 0.78rem; line-height: 1.65;">
          <div class="mb-2 pb-1 border-bottom border-secondary border-opacity-25">
            <span class="badge bg-warning text-dark me-1">Admin</span>
            <code class="text-white">admin|123456</code>
          </div>
          <div class="text-white-50 font-monospace">
            <div><code class="text-white">kien|123456</code> (Ngô Xuân Kiên)</div>
            <div><code class="text-white">anh|123456</code> (Lê Thị Ngọc Ánh)</div>
            <div><code class="text-white">tram|123456</code> (Lò Thị Trâm)</div>
            <div><code class="text-white">van|123456</code> (Nguyễn Thị Vân)</div>
            <div><code class="text-white">toan|123456</code> (Trần Khánh Toàn)</div>
          </div>
        </div>
      </div>
    </div>

    <div class="d-flex flex-column flex-md-row justify-content-between align-items-center pt-3 small text-white-50">
      <div>&copy; <?= date('Y') ?> <strong><?= e(APP_NAME) ?> (Travel Planner)</strong> — Đồ án Hệ thống Tham khảo Lịch trình và Lập kế hoạch Du lịch Miền Bắc.</div>
      <div class="mt-2 mt-md-0">Giá cả, giờ mở cửa và mùa cảnh quan là thông tin tham khảo có ngày cập nhật bởi Ban biên tập.</div>
    </div>
  </div>
</footer>

<?php
$aiCurrentUser = current_user();
$aiProvincesRaw = [];
try {
    $aiPdo = get_db();
    $aiProvincesRaw = $aiPdo->query('SELECT id, name FROM provinces WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
} catch (Throwable $ignore) {
    $aiProvincesRaw = [];
}
$aiProvincesOut = array_map(static function (array $p): array {
    return [
        'id'   => (int)$p['id'],
        'name' => is_en() ? bacdu_translate_text_en((string)$p['name']) : (string)$p['name'],
    ];
}, $aiProvincesRaw);
$aiDefaultProv = (int)($_GET['province_id'] ?? ($location['province_id'] ?? ($template['province_id'] ?? ($trip['province_id'] ?? 0))));
$aiRawMonth = (int)($_GET['month'] ?? ($selectedMonth ?? 0));
$aiCurrentMonth = ($aiRawMonth >= 1 && $aiRawMonth <= 12) ? $aiRawMonth : (int)date('n');
$aiCurrentScript = basename($_SERVER['PHP_SELF'] ?? 'index.php');
$aiRawCurrentUrl = $aiCurrentScript === 'auth.php'
    ? 'index.php'
    : $aiCurrentScript . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
$aiConfigPayload = [
    'csrfToken'         => csrf_token(),
    'isLoggedIn'        => is_logged_in(),
    'userId'            => $aiCurrentUser ? (int)$aiCurrentUser['id'] : 0,
    'userName'          => $aiCurrentUser ? (string)$aiCurrentUser['full_name'] : '',
    'currentUrl'        => safe_redirect_path($aiRawCurrentUrl, 'index.php'),
    'defaultProvinceId' => $aiDefaultProv,
    'currentMonth'      => $aiCurrentMonth,
    'provinces'         => $aiProvincesOut,
];
?>
<script>window.BACDU_AI_CONFIG = <?= json_script($aiConfigPayload) ?>;</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (!empty($needsMap)): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<?php endif; ?>
<script src="assets/js/app.js?v=20"></script>
<script src="assets/js/cinematic-app.js?v=17"></script>
<?php if ($aiCurrentScript !== 'auth.php'): ?>
<script src="assets/js/ai-chatbot.js?v=20"></script>
<?php endif; ?>
</body>
</html>
