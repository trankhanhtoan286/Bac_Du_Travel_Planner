<?php
/**
 * Bilingual i18n Engine for Bắc Du Travel Planner (Vietnamese 'vi' & American English 'en-US').
 * - Persists user choice in $_SESSION['bacdu_lang'] and cookie 'bacdu_lang'.
 * - Handles safe GET ?lang=en|vi PRG redirects without open-redirect vulnerabilities.
 * - Provides safe HTML-aware en-US translation for output buffering (skips script/style/code/pre/CSRF/URLs).
 */

if (!function_exists('bacdu_init_i18n')) {
    function bacdu_init_i18n(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        // Handle explicit GET language switch (?lang=en or ?lang=vi)
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['lang'])) {
            $raw = strtolower(trim((string)$_GET['lang']));
            $chosen = in_array($raw, ['en', 'en-us', 'us'], true) ? 'en' : 'vi';

            $_SESSION['bacdu_lang'] = $chosen;

            $isHttps = (
                (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
                || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443)
            );
            if (!headers_sent()) {
                setcookie('bacdu_lang', $chosen, [
                    'expires'  => time() + 86400 * 180,
                    'path'     => '/',
                    'secure'   => $isHttps,
                    'httponly' => false,
                    'samesite' => 'Lax',
                ]);

                // Clean PRG redirect preserving safe relative page & remaining query parameters
                $script = basename($_SERVER['PHP_SELF'] ?? 'index.php');
                if (!preg_match('/^[a-zA-Z0-9_\-]+\.php$/', $script)) {
                    $script = 'index.php';
                }
                $params = $_GET;
                unset($params['lang']);
                $qs = http_build_query($params);
                $dest = $script . ($qs !== '' ? '?' . $qs : '');
                header('Location: ' . $dest, true, 302);
                exit;
            }
        }
    }
}

function current_lang(): string
{
    if (!empty($_SESSION['bacdu_lang']) && in_array($_SESSION['bacdu_lang'], ['vi', 'en'], true)) {
        return $_SESSION['bacdu_lang'];
    }
    if (!empty($_COOKIE['bacdu_lang']) && in_array($_COOKIE['bacdu_lang'], ['vi', 'en'], true)) {
        return $_COOKIE['bacdu_lang'];
    }
    return 'vi';
}

function is_en(): bool
{
    return current_lang() === 'en';
}

function html_lang_attr(): string
{
    return is_en() ? 'en-US' : 'vi';
}

function t(string $vi, string $en): string
{
    return is_en() ? $en : $vi;
}

function lang_switch_url(string $targetLang): string
{
    $lang = $targetLang === 'en' ? 'en' : 'vi';
    $script = basename($_SERVER['PHP_SELF'] ?? 'index.php');
    if (!preg_match('/^[a-zA-Z0-9_\-]+\.php$/', $script)) {
        $script = 'index.php';
    }
    $params = $_GET ?? [];
    $params['lang'] = $lang;
    return $script . '?' . http_build_query($params);
}

function bacdu_t_db(string $text): string
{
    return is_en() ? bacdu_translate_text_en($text) : $text;
}

/**
 * Translate a plain text string (no HTML tags) from Vietnamese to American English.
 */
function bacdu_translate_text_en(string $text): string
{
    if ($text === '' || !preg_match('/[À-ỹà-ỹđĐ]|(?:\d+\s*N\s*\d+\s*Đ)|\bT\d{1,2}\b|\b(?:Tham quan|THAM QUAN|Xem ngay|MK:\s*\d+|\d+\s+Sao)\b|^\s*Xem\s*$/u', $text)) {
        return $text;
    }

    static $dict = null;
    if ($dict === null) {
        $loaded = require __DIR__ . '/lang_en_us.php';
        $extraFiles = glob(__DIR__ . '/lang_en_us_*.php') ?: [];
        sort($extraFiles);
        foreach ($extraFiles as $extraFile) {
            if (is_file($extraFile)) {
                $chunk = require $extraFile;
                if (is_array($chunk)) {
                    $loaded = array_merge($loaded, $chunk);
                }
            }
        }
        // Sort longest keys first for clear precedence (strtr already prefers longer keys)
        uksort($loaded, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });
        $dict = $loaded;
    }

    $out = strtr(str_replace('&#039;', "'", $text), $dict);

    // Dynamic aria-label & title attribute translations (with already-translated place/trip names)
    $out = preg_replace('/^(?:Xem|View)\s+(.+?)\s+trên Google Maps$/u', 'View $1 on Google Maps', $out) ?? $out;
    $out = preg_replace('/^(?:Chỉ đường|Directions)\s+tới\s+(.+)$/u', 'Directions to $1', $out) ?? $out;
    $out = preg_replace('/^(?:Xóa|Delete)\s+ngày\s+(\d+)$/iu', 'Delete Day $1', $out) ?? $out;
    $out = preg_replace('/^(?:Xóa vĩnh viễn|Delete Permanently)\s+bài viết\s+#(\d+)$/iu', 'Permanently delete post #$1', $out) ?? $out;
    $out = preg_replace('/^Lý do từ chối bài viết\s+#(\d+)$/iu', 'Rejection reason for post #$1', $out) ?? $out;
    $out = preg_replace('/^(?:Chọn|Select)\s+ngày chuyến đi để chèn\s+(.+)$/iu', 'Choose a trip day to insert $1', $out) ?? $out;
    $out = preg_replace('/^(?:Bỏ lưu yêu thích|Remove Favorite)\s+(.+)$/iu', 'Remove favorite $1', $out) ?? $out;
    $out = preg_replace('/^(?:Bỏ yêu thích|Remove from favorites)\s+(.+)$/iu', 'Remove favorite $1', $out) ?? $out;
    $out = preg_replace('/^(?:Lưu yêu thích|Save to favorites)\s+(.+)$/iu', 'Save $1 to favorites', $out) ?? $out;
    $out = preg_replace('/^(?:Mở Google Maps|Open Google Maps)\s+(.+)$/iu', 'Open $1 on Google Maps', $out) ?? $out;
    $out = preg_replace('/^(?:Xóa chuyến đi|Delete trip)\s+(.+)$/iu', 'Delete trip $1', $out) ?? $out;
    $out = preg_replace('/^(?:Xóa nơi lưu trú|Delete lodging)\s+(.+)$/iu', 'Delete lodging $1', $out) ?? $out;
    $out = preg_replace('/^(?:Xóa phương tiện|Delete transport)\s+(.+)$/iu', 'Delete transport $1', $out) ?? $out;
    $out = preg_replace('/^(?:Xóa mục|Delete item)\s+(.+)$/iu', 'Delete item $1', $out) ?? $out;
    $out = preg_replace('/^(?:Đánh dấu hoàn thành:|Mark complete:)\s*(.+)$/iu', 'Mark complete: $1', $out) ?? $out;

    // Dynamic numeric/date/count patterns (American English conventions)
    static $monthNames = [
        1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
        5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
        9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
    ];
    static $monthShort = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
        9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec',
    ];

    $out = preg_replace('/(\d+)\s*N\s*·\s*(\d+)\s*Đ\b/u', '$1D · $2N', $out) ?? $out;
    $out = preg_replace('/(\d+)\s*N\s*(\d+)\s*Đ\b/u', '$1D$2N', $out) ?? $out;
    $out = preg_replace_callback('/(\d+)\s+Ngày\s+(\d+)\s+Đêm/u', static function (array $m): string {
        $d = (int)$m[1];
        $n = (int)$m[2];
        return $d . ' ' . ($d === 1 ? 'Day' : 'Days') . ' ' . $n . ' ' . ($n === 1 ? 'Night' : 'Nights');
    }, $out) ?? $out;
    $out = preg_replace_callback('/(\d+)\s+ngày\s+(\d+)\s+đêm/u', static function (array $m): string {
        $d = (int)$m[1];
        $n = (int)$m[2];
        return $d . ' ' . ($d === 1 ? 'day' : 'days') . ' ' . $n . ' ' . ($n === 1 ? 'night' : 'nights');
    }, $out) ?? $out;
    $out = preg_replace_callback('/\b[Tt]háng\s+(1[0-2]|[1-9])\/(\d{4})\b/u', static function (array $m) use ($monthShort): string {
        return ($monthShort[(int)$m[1]] ?? ('M' . $m[1])) . ' ' . $m[2];
    }, $out) ?? $out;
    $out = preg_replace_callback('/\b[Tt]háng\s+(1[0-2]|[1-9])\b/u', static function (array $m) use ($monthNames): string {
        return $monthNames[(int)$m[1]] ?? $m[0];
    }, $out) ?? $out;
    $out = preg_replace_callback('/\bTHÁNG\s+(1[0-2]|[1-9])\b/u', static function (array $m) use ($monthNames): string {
        return strtoupper($monthNames[(int)$m[1]] ?? $m[0]);
    }, $out) ?? $out;
    $out = preg_replace_callback('/(?<![A-Za-z0-9])T(1[0-2]|[1-9])(?=\s*\/|\s*$|\s|[·,)])/u', static function (array $m) use ($monthShort): string {
        return $monthShort[(int)$m[1]] ?? $m[0];
    }, $out) ?? $out;

    $out = preg_replace('/\bNGÀY\s+0?(\d+)\b/u', 'DAY $1', $out) ?? $out;
    $out = preg_replace('/\bĐÊM\s+0?(\d+)\b/u', 'NIGHT $1', $out) ?? $out;
    $out = preg_replace('/\bNgày\s+(\d+)\b/u', 'Day $1', $out) ?? $out;
    $out = preg_replace('/\bNHÓM\s+(\d+)\s+(?:NGƯỜI|TRAVELERS)\b/u', 'GROUP OF $1', $out) ?? $out;
    $out = preg_replace('/\(cơ sở\s+(\d+)\s+(?:người|person|travelers)\)/u', '(based on $1 travelers)', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+MẪU\b/u', '$1 TEMPLATES', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+NHẬT KÝ THỰC ĐỊA\b/u', '$1 FIELD REPORTS', $out) ?? $out;
    $out = preg_replace('/Hệ thống tự tính\s+(\d+)\s+(?:ngày|days)\s+cụ thể\./u', 'Auto-calculates all $1 specific trip dates.', $out) ?? $out;
    $out = preg_replace('/(\d+\/\d+)\s+mục\b/u', '$1 items', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+dùng\b/u', '$1 uses', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+NGÀY\b/u', '$1 DAYS', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+ĐÊM\b/u', '$1 NIGHTS', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+NGƯỜI\b/u', '$1 TRAVELERS', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+Ngày\b/u', '$1 Days', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+Đêm\b/u', '$1 Nights', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+ĐỊA ĐIỂM ĐÃ LƯU\b/u', '$1 SAVED SPOTS', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+lưu trú\s*·\s*(\d+)\s+xe\b/u', '$1 stays · $2 transports', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+sắp tới\b/u', '$1 upcoming', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+đang đi\b/u', '$1 ongoing', $out) ?? $out;
    $out = preg_replace('/\b(\d+(?:\.\d+)?)\s*-\s*(\d+(?:\.\d+)?)\s*giờ\b/u', '$1–$2 hrs', $out) ?? $out;
    $out = preg_replace('/\b(\d+(?:\.\d+)?)\s+giờ\b/u', '$1 hrs', $out) ?? $out;
    $out = preg_replace('/\(từ\s+/u', '(from ', $out) ?? $out;
    $out = preg_replace('/·\s*Đi\s+/u', '· Visited ', $out) ?? $out;
    $out = preg_replace('/\bCHUYẾN ĐI\s+/u', 'TRIP ', $out) ?? $out;
    $out = preg_replace('/\bCHI PHÍ:/u', 'COST:', $out) ?? $out;
    $out = preg_replace('/\bMẪU\s*#(\d+)/u', 'TEMPLATE #$1', $out) ?? $out;
    $out = preg_replace('/\bHồ sơ mẫu\s*#(\d+)/u', 'Template #$1', $out) ?? $out;
    $out = preg_replace('/\bHồ sơ\s*#(\d+)/u', 'Trip #$1', $out) ?? $out;
    $out = preg_replace('/\bDưới\s+([\d\.]+)\s*đ\b/u', 'Under $1 VND', $out) ?? $out;
    $out = preg_replace('/\bcòn\s+(\d+)\s+ngày\b/u', 'in $1 days', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+ngày\b/u', '$1 days', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+đêm\b/u', '$1 nights', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+người\b/u', '$1 travelers', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+điểm dừng\b/u', '$1 stops', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+điểm\b/u', '$1 spots', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+quán\b/u', '$1 eateries', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+nghỉ\b/u', '$1 stays', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+phòng\b/u', '$1 rooms', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+hoạt động\b/u', '$1 activities', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+mẫu\b/u', '$1 templates', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+bài\b/u', '$1 posts', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+chuyến đi\b/u', '$1 trips', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+lượt xem\b/u', '$1 views', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+lượt sao chép\b/u', '$1 clones', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+lượt dùng\b/u', '$1 uses', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+nhân chứng đã duyệt\b/u', '$1 verified reviews', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s+tọa độ\b/u', '$1 locations', $out) ?? $out;
    $out = preg_replace('/\b(\d+)\s*%\s*hoàn tất\b/u', '$1% complete', $out) ?? $out;
    $out = preg_replace('/phòng\/đêm/iu', 'room/night', $out) ?? $out;
    $out = preg_replace('/người\/đêm/iu', 'person/night', $out) ?? $out;
    $out = preg_replace('/người\/ngày/iu', 'person/day', $out) ?? $out;
    $out = preg_replace('/\/\s*người\b/iu', '/person', $out) ?? $out;
    $out = preg_replace('/\/\s*đêm\b/iu', '/night', $out) ?? $out;
    $out = preg_replace('/\/\s*phòng\b/iu', '/room', $out) ?? $out;
    $out = preg_replace('/^\s*người\s*$/iu', 'person', $out) ?? $out;
    $out = preg_replace('/^\s*phòng\s*$/iu', 'room', $out) ?? $out;
    $out = preg_replace('/^\s*đêm\s*$/iu', 'night', $out) ?? $out;
    $out = preg_replace('/^\s*lượt\s*$/iu', 'trip', $out) ?? $out;
    $out = preg_replace('/^\s*suất\s*$/iu', 'serving', $out) ?? $out;
    $out = preg_replace('/^\s*bữa\s*$/iu', 'meal', $out) ?? $out;
    $out = preg_replace('/^\s*vé\s*$/iu', 'ticket', $out) ?? $out;
    $out = preg_replace('/^\s*khách\s*$/iu', 'guest', $out) ?? $out;
    $out = preg_replace('/^\s*ngày\s*$/iu', 'day', $out) ?? $out;
    $out = preg_replace('/^(\s*)Xem(\s*)$/u', '$1View$2', $out) ?? $out;

    return $out;
}

/**
 * Output-buffer callback: safely translates HTML text nodes and UI-only attributes
 * without ever modifying <script>, <style>, <code>, <pre>, comments, URLs, or form values.
 */
function bacdu_translate_html_to_en(string $html): string
{
    if (!is_en() || $html === '') {
        return $html;
    }

    // Do not touch JSON/non-HTML responses if headers indicate non-HTML
    if (function_exists('headers_list')) {
        foreach (headers_list() as $h) {
            if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'text/html') === false) {
                return $html;
            }
        }
    }

    $pattern = '/(<(?:script|style|code|pre)\b[^>]*>.*?<\/(?:script|style|code|pre)>|<!--.*?-->|<[^>]+>)/is';
    $parts = preg_split($pattern, $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) {
        return $html;
    }

    foreach ($parts as $idx => $part) {
        if ($part === '') {
            continue;
        }
        // Odd indices are captured tags / protected blocks
        if ($idx % 2 === 1) {
            if (preg_match('/^<(?:script|style|code|pre|!--|\/)/i', $part)) {
                continue;
            }
            // Only translate safe UI attributes inside opening HTML tags
            $parts[$idx] = preg_replace_callback(
                '/\b(placeholder|title|aria-label|alt|data-palette-label)="([^"]*)"/u',
                static function (array $m): string {
                    $decoded = strtr($m[2], ['&amp;' => '&', '&quot;' => '"', '&#039;' => "'"]);
                    $translated = bacdu_translate_text_en($decoded);
                    $escaped = preg_replace('/&(?!(?:[a-zA-Z]+|#\d+|#x[0-9a-fA-F]+);)/', '&amp;', $translated) ?? $translated;
                    $escaped = str_replace('"', '&quot;', $escaped);
                    return $m[1] . '="' . $escaped . '"';
                },
                $part
            ) ?? $part;
        } else {
            // Plain text node between tags
            $decoded = strtr($part, ['&amp;' => '&', '&quot;' => '"', '&#039;' => "'"]);
            $translated = bacdu_translate_text_en($decoded);
            $parts[$idx] = preg_replace('/&(?!(?:[a-zA-Z]+|#\d+|#x[0-9a-fA-F]+);)/', '&amp;', $translated) ?? $translated;
        }
    }

    return implode('', $parts);
}

bacdu_init_i18n();
