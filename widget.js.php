<?php
/**
 * Widget JS Endpoint với Full Anti-Cheat
 * Captcha chạy trong iframe từ domain shortlink
 */

// ============================================================================
// ADBLOCK PROBE SHORT-CIRCUIT — page-unlock.php gọi widget.js.php?probe=1 (HEAD)
// CHỈ để kiểm tra adblocker có chặn URL widget hay không. Trả 200 rỗng NGAY,
// TRƯỚC mọi logic chống spam/DDoS + wp-load. Probe có cache-buster (&t=Date.now())
// → luôn uncached → luôn hit PHP; không nên boot WordPress + không nên tính vào
// rate-limit cho 1 HEAD probe. Adblock chặn URL → XHR fail → banner; server 200 →
// không banner. (Trước đây probe từng trip burst-block làm nút mất.)
// ============================================================================
if (isset($_GET['probe'])) {
    http_response_code(200);
    header('Content-Type: application/javascript; charset=UTF-8');
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo '(function(){})();';
    exit;
}

// ============================================================================
// REFERRER SPAM BLOCK - CHẶN NGAY TỪ ĐẦU (KHÔNG TỐN CPU)
// + IP BLOCKING: Khi phát hiện spam referrer, block IP luôn
// ============================================================================

// Get real IP sớm nhất có thể (replicate taskify_get_real_ip logic vì WP chưa load)
// SECURITY: Chỉ trust CF-Connecting-IP nếu REMOTE_ADDR thuộc Cloudflare IP range
// Không blindly trust X-Forwarded-For vì attacker có thể spoof header để bypass IP blocking
$_wjs_remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
$_wjs_cf_ranges = ['173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22','141.101.64.0/18','108.162.192.0/18','190.93.240.0/20','188.114.96.0/20','197.234.240.0/22','198.41.128.0/17','162.158.0.0/15','104.16.0.0/13','104.24.0.0/14','172.64.0.0/13','131.0.72.0/22'];
$_wjs_is_cf = false;
if (!empty($_wjs_remote_addr)) {
    $remote_long = ip2long($_wjs_remote_addr);
    if ($remote_long !== false) {
        foreach ($_wjs_cf_ranges as $range) {
            list($subnet, $bits) = explode('/', $range);
            $subnet_long = ip2long($subnet);
            $mask = -1 << (32 - intval($bits));
            if (($remote_long & $mask) === ($subnet_long & $mask)) {
                $_wjs_is_cf = true;
                break;
            }
        }
    }
}
if ($_wjs_is_cf && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
    $spam_client_ip = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
} else {
    $spam_client_ip = $_wjs_remote_addr;
}
$spam_ip_hash = md5($spam_client_ip);

// Tính IPv6 prefix (4 phần đầu) để block cả mạng con
$spam_ipv6_prefix = '';
$spam_ipv6_prefix_hash = '';
if (filter_var($spam_client_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
    $ip_parts = explode(':', $spam_client_ip);
    if (count($ip_parts) >= 4) {
        $spam_ipv6_prefix = $ip_parts[0] . ':' . $ip_parts[1] . ':' . $ip_parts[2] . ':' . $ip_parts[3];
        $spam_ipv6_prefix_hash = md5($spam_ipv6_prefix);
    }
}

// Thư mục lưu IP bị block do spam referrer
$spam_block_dir = sys_get_temp_dir() . '/taskify_spam_block/';
if (!is_dir($spam_block_dir)) {
    @mkdir($spam_block_dir, 0755, true);
}

// CHECK 1A: Kiểm tra IPv6 prefix đã bị block chưa (ưu tiên cao nhất)
if (!empty($spam_ipv6_prefix_hash)) {
    $spam_prefix_block_file = $spam_block_dir . 'prefix_' . $spam_ipv6_prefix_hash . '.dat';
    if (file_exists($spam_prefix_block_file)) {
        $spam_block_until = intval(@file_get_contents($spam_prefix_block_file));
        if (time() < $spam_block_until) {
            // IPv6 prefix đang bị block - từ chối ngay
            http_response_code(403);
            header('Content-Type: application/javascript');
            header('X-Blocked-Reason: ipv6-prefix-spam-blocked');
            header('X-Block-Remaining: ' . ($spam_block_until - time()));
            header('Cache-Control: no-store');
            echo '(function(){})();';
            exit;
        } else {
            @unlink($spam_prefix_block_file);
        }
    }
}

// CHECK 1B: Kiểm tra IP đã bị block chưa (trước khi làm bất cứ điều gì)
$spam_block_file = $spam_block_dir . 'ip_' . $spam_ip_hash . '.dat';
if (file_exists($spam_block_file)) {
    $spam_block_until = intval(@file_get_contents($spam_block_file));
    if (time() < $spam_block_until) {
        // IP đang bị block - từ chối ngay
        http_response_code(403);
        header('Content-Type: application/javascript');
        header('X-Blocked-Reason: ip-spam-blocked');
        header('X-Block-Remaining: ' . ($spam_block_until - time()));
        header('Cache-Control: no-store');
        echo '(function(){})();';
        exit;
    } else {
        @unlink($spam_block_file); // Hết hạn, xóa file
    }
}

// Danh sách domain mặc định (hardcoded để chặn nhanh khi chưa có cache)
$blocked_referrers = array(
    'lu88.pro',
    'lu88.net',
    'lu88.com',
);

// Đọc thêm danh sách từ file cache (được cập nhật từ admin dashboard)
$cache_file = __DIR__ . '/cache/blocked-referrers.php';
if (file_exists($cache_file)) {
    $cached_referrers = @include($cache_file);
    if (is_array($cached_referrers)) {
        $blocked_referrers = array_unique(array_merge($blocked_referrers, $cached_referrers));
    }
}

$referer = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
if (!empty($referer)) {
    foreach ($blocked_referrers as $blocked_domain) {
        if (empty($blocked_domain)) continue;
        if (stripos($referer, $blocked_domain) !== false) {
            // SPAM REFERRER DETECTED!
            // Block IP này trong 60 phút (3600 giây)
            $spam_block_duration = 3600;
            @file_put_contents($spam_block_file, time() + $spam_block_duration);

            // Nếu là IPv6, block cả prefix (4 phần đầu) trong 30 phút
            // Để chặn cả botnet gửi từ cùng mạng con
            if (!empty($spam_ipv6_prefix_hash)) {
                $spam_prefix_block_duration = 1800; // 30 phút
                $spam_prefix_block_file = $spam_block_dir . 'prefix_' . $spam_ipv6_prefix_hash . '.dat';
                @file_put_contents($spam_prefix_block_file, time() + $spam_prefix_block_duration);
                error_log("Widget SPAM BLOCKED IPv6 PREFIX: $spam_ipv6_prefix:*, referrer=$referer, blocked for {$spam_prefix_block_duration}s");
            }

            // Log để theo dõi
            error_log("Widget SPAM BLOCKED: IP=$spam_client_ip, referrer=$referer, blocked for {$spam_block_duration}s");

            // Chặn ngay lập tức
            http_response_code(403);
            header('Content-Type: application/javascript');
            header('X-Blocked-Reason: referrer-spam');
            header('X-IP-Blocked-For: ' . $spam_block_duration);
            header('Cache-Control: no-store');
            echo '(function(){})();';
            exit;
        }
    }
}

// ============================================================================
// ANTI-DDOS PROTECTION - ULTRA FAST (NO DATABASE)
// ============================================================================

// Get real IP (reuse logic from spam block above)
// SECURITY: Chỉ trust CF header nếu REMOTE_ADDR thuộc Cloudflare range (đã check ở trên)
if ($_wjs_is_cf && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
    $client_ip = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
} else {
    $client_ip = $_wjs_remote_addr;
}

// Validate IP
if (!filter_var($client_ip, FILTER_VALIDATE_IP)) {
    http_response_code(403);
    header('Content-Type: application/javascript');
    echo '(function(){console.error("Invalid request");})();';
    exit;
}

// ============================================================================
// GLOBAL RATE LIMITING - Protect against distributed attacks (botnet)
// ============================================================================

$rate_dir = sys_get_temp_dir() . '/taskify_rate/';
if (!is_dir($rate_dir)) {
    @mkdir($rate_dir, 0755, true);
}

// Global config
$global_config = array(
    'max_per_second' => 100,      // Max 100 requests/second TOÀN BỘ
    'max_per_10sec' => 500,       // Max 500 requests/10 seconds
    'emergency_threshold' => 200, // Bật emergency mode khi > 200 req/s
    'emergency_duration' => 60,   // Emergency mode kéo dài 60s
);

$global_rate_file = $rate_dir . 'global_rate.dat';
$emergency_file = $rate_dir . 'emergency_mode.dat';
$challenge_file = $rate_dir . 'challenge_mode.dat';

// ============================================================================
// CHALLENGE MODE - Yêu cầu Captcha thay vì block tất cả
// Cho phép user thật đi qua, chỉ chặn bot
// ============================================================================
$challenge_mode = false;
if (file_exists($challenge_file)) {
    $challenge_until = intval(@file_get_contents($challenge_file));
    if (time() < $challenge_until) {
        $challenge_mode = true;
        
        // Kiểm tra xem user đã có challenge token chưa
        $challenge_token = $_GET['ct'] ?? $_COOKIE['sitetop_ct'] ?? '';
        $challenge_valid = false;
        
        if (!empty($challenge_token)) {
            // Verify token (format: md5(ip + secret + hour))
            // FIX: Dùng wp_salt thay vì hardcoded secret
            $challenge_secret = defined('AUTH_SALT') ? AUTH_SALT : 'taskify_challenge_fallback';
            $expected_token = md5($client_ip . $challenge_secret . date('YmdH'));
            $expected_token_prev = md5($client_ip . $challenge_secret . date('YmdH', strtotime('-1 hour')));
            
            if ($challenge_token === $expected_token || $challenge_token === $expected_token_prev) {
                $challenge_valid = true;
            }
        }
        
        if (!$challenge_valid) {
            // Chưa có token hoặc token không hợp lệ → Trả về JS yêu cầu challenge
            http_response_code(200);
            header('Content-Type: application/javascript');
            header('X-DDoS-Protection: challenge-required');
            
            // Tạo challenge token cho IP này
            $new_token = md5($client_ip . $challenge_secret . date('YmdH'));
            
            echo "(function(){
'use strict';
console.warn('[Widget] Challenge mode active - verification required');

// Hiển thị Challenge UI
var overlay = document.createElement('div');
overlay.id = 'taskify-challenge';
overlay.innerHTML = '<div style=\"position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.8);display:flex;align-items:center;justify-content:center;z-index:999999;font-family:-apple-system,sans-serif;\"><div style=\"background:white;padding:30px;border-radius:16px;text-align:center;max-width:400px;box-shadow:0 20px 60px rgba(0,0,0,0.3);\"><div style=\"font-size:3rem;margin-bottom:15px;\">🛡️</div><h2 style=\"margin:0 0 10px;color:#1e293b;font-size:1.3rem;\">Xác minh bạn là người thật</h2><p style=\"color:#64748b;margin:0 0 20px;font-size:0.9rem;\">Hệ thống đang được bảo vệ. Vui lòng xác minh để tiếp tục.</p><div id=\"cf-turnstile-challenge\" style=\"display:flex;justify-content:center;margin-bottom:15px;\"></div><p style=\"color:#94a3b8;font-size:0.75rem;margin:0;\">Powered by Cloudflare Turnstile</p></div></div>';
document.body.appendChild(overlay);

// Load Turnstile
var script = document.createElement('script');
script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=onTurnstileLoad';
script.async = true;
document.head.appendChild(script);

window.onTurnstileLoad = function() {
    turnstile.render('#cf-turnstile-challenge', {
        sitekey: '" . esc_js(get_option('sitetop_turnstile_site_key', '')) . "',
        callback: function(token) {
            // Xác minh thành công → Set cookie và reload
            document.cookie = 'sitetop_ct=" . $new_token . ";path=/;max-age=3600;SameSite=Lax';
            setTimeout(function() {
                overlay.innerHTML = '<div style=\"position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.8);display:flex;align-items:center;justify-content:center;z-index:999999;\"><div style=\"background:white;padding:30px;border-radius:16px;text-align:center;\"><div style=\"font-size:3rem;margin-bottom:10px;\">✅</div><p style=\"color:#10b981;font-weight:600;\">Xác minh thành công!</p></div></div>';
                setTimeout(function() { location.reload(); }, 1000);
            }, 500);
        },
        'error-callback': function() {
            console.error('Turnstile error');
        }
    });
};
})();";
            exit;
        }
        // Token hợp lệ → Tiếp tục xử lý bình thường
    } else {
        @unlink($challenge_file);
    }
}

// ============================================================================
// EMERGENCY MODE - Block ALL (chỉ dùng khi cực kỳ nghiêm trọng)
// ============================================================================
$emergency_mode = false;
if (file_exists($emergency_file)) {
    $emergency_until = intval(@file_get_contents($emergency_file));
    if (time() < $emergency_until) {
        $emergency_mode = true;
        // Return cached/minimal JS in emergency mode
        http_response_code(503);
        header('Content-Type: application/javascript');
        header('Retry-After: 30');
        header('X-DDoS-Protection: emergency');
        echo '(function(){console.warn("Server is under heavy load. Please try again later.");})();';
        exit;
    } else {
        @unlink($emergency_file);
    }
}

// Global rate check
$now = time();
$now_micro = microtime(true);
$global_data = array('requests' => array(), 'last_cleanup' => $now);

if (file_exists($global_rate_file)) {
    $content = @file_get_contents($global_rate_file);
    if ($content) {
        $global_data = @json_decode($content, true);
        if (!is_array($global_data)) {
            $global_data = array('requests' => array(), 'last_cleanup' => $now);
        }
    }
}

// Cleanup old requests (keep last 10 seconds only for performance)
if ($now - ($global_data['last_cleanup'] ?? 0) >= 5) {
    $global_data['requests'] = array_filter($global_data['requests'], function($ts) use ($now_micro) {
        return ($now_micro - $ts) < 10;
    });
    $global_data['last_cleanup'] = $now;
}

// Count global requests
$global_requests = $global_data['requests'];
$global_count_1s = count(array_filter($global_requests, function($ts) use ($now_micro) { 
    return ($now_micro - $ts) < 1; 
}));
$global_count_10s = count($global_requests);

// Check for emergency mode trigger
if ($global_count_1s >= $global_config['emergency_threshold']) {
    // ACTIVATE EMERGENCY MODE
    @file_put_contents($emergency_file, $now + $global_config['emergency_duration']);
    error_log("Widget DDoS EMERGENCY MODE ACTIVATED: {$global_count_1s} req/s from multiple IPs!");
    
    http_response_code(503);
    header('Content-Type: application/javascript');
    header('Retry-After: 60');
    header('X-DDoS-Protection: emergency-activated');
    echo '(function(){console.warn("Server protection activated. Please wait...");})();';
    exit;
}

// Check global limits
if ($global_count_1s >= $global_config['max_per_second'] || $global_count_10s >= $global_config['max_per_10sec']) {
    // Global rate exceeded - random drop to reduce load
    // Drop 80% of requests when overloaded
    if (mt_rand(1, 100) <= 80) {
        http_response_code(503);
        header('Content-Type: application/javascript');
        header('Retry-After: 5');
        header('X-DDoS-Protection: global-limit');
        echo '(function(){})();';
        exit;
    }
}

// Add to global counter
$global_data['requests'][] = $now_micro;
@file_put_contents($global_rate_file, json_encode($global_data), LOCK_EX);

// ============================================================================
// CPU LOAD PROTECTION - Skip processing if server overloaded
// ============================================================================

// Check CPU load (Linux only, skip if functions disabled)
if (function_exists('sys_getloadavg')) {
    $load = @sys_getloadavg();
    if ($load !== false && isset($load[0])) {
        // Try to get CPU cores safely (default to 2 if can't detect)
        $cpu_cores = 2;
        if (is_readable('/proc/cpuinfo')) {
            $cpuinfo = @file_get_contents('/proc/cpuinfo');
            if ($cpuinfo) {
                $cpu_cores = max(1, substr_count($cpuinfo, 'processor'));
            }
        }
        
        $load_threshold = $cpu_cores * 0.9; // 90% of CPU cores
        
        if ($load[0] > $load_threshold) {
            // Server overloaded - return minimal response
            http_response_code(503);
            header('Content-Type: application/javascript');
            header('Retry-After: 10');
            header('X-DDoS-Protection: cpu-overload');
            echo '(function(){console.warn("Server busy. Retrying...");setTimeout(function(){location.reload();},5000);})();';
            exit;
        }
    }
}

// ============================================================================
// PER-IP RATE LIMITING (existing logic)
// ============================================================================

// Rate limit config per IP
$rate_config = array(
    'per_second' => 5,      // Max 5 requests/second per IP
    'per_10sec' => 20,      // Max 20 requests/10 seconds
    'per_minute' => 60,     // Max 60 requests/minute
    'block_duration' => 300 // Block 5 minutes after violations
);

$ip_hash = md5($client_ip);
$rate_file = $rate_dir . 'widget_' . $ip_hash . '.dat';
$block_file = $rate_dir . 'block_' . $ip_hash . '.dat';

// Check if blocked
if (file_exists($block_file)) {
    $block_data = @file_get_contents($block_file);
    if ($block_data) {
        $block_until = intval($block_data);
        if (time() < $block_until) {
            http_response_code(429);
            header('Content-Type: application/javascript');
            header('Retry-After: ' . ($block_until - time()));
            header('X-DDoS-Protection: blocked');
            echo '(function(){console.warn("Rate limited. Try again later.");})();';
            exit;
        } else {
            @unlink($block_file); // Expired, remove
        }
    }
}

// Rate limiting check
$violations = 0;

// Read current rate data
$rate_data = array('requests' => array(), 'violations' => 0);
if (file_exists($rate_file)) {
    $content = @file_get_contents($rate_file);
    if ($content) {
        $rate_data = @json_decode($content, true);
        if (!is_array($rate_data)) {
            $rate_data = array('requests' => array(), 'violations' => 0);
        }
    }
}

// Clean old requests (keep last 60 seconds only)
$rate_data['requests'] = array_filter($rate_data['requests'], function($ts) use ($now) {
    return ($now - $ts) < 60;
});

// Count requests in different windows
$requests = $rate_data['requests'];
$count_1s = count(array_filter($requests, function($ts) use ($now) { return ($now - $ts) < 1; }));
$count_10s = count(array_filter($requests, function($ts) use ($now) { return ($now - $ts) < 10; }));
$count_60s = count($requests);

// Check limits
$is_violation = false;
if ($count_1s >= $rate_config['per_second']) {
    $is_violation = true;
}
if ($count_10s >= $rate_config['per_10sec']) {
    $is_violation = true;
}
if ($count_60s >= $rate_config['per_minute']) {
    $is_violation = true;
}

if ($is_violation) {
    $rate_data['violations']++;
    
    // Block after 3 violations
    if ($rate_data['violations'] >= 3) {
        // Progressive blocking: 5min, 10min, 20min, ...
        $block_multiplier = min($rate_data['violations'] - 2, 6); // Max 6x
        $block_time = $rate_config['block_duration'] * $block_multiplier;
        @file_put_contents($block_file, $now + $block_time);
        
        // Log attack
        error_log("Widget DDoS BLOCKED: IP=$client_ip, violations={$rate_data['violations']}, block={$block_time}s");
    }
    
    // Save violations count
    @file_put_contents($rate_file, json_encode($rate_data));
    
    http_response_code(429);
    header('Content-Type: application/javascript');
    header('Retry-After: 10');
    header('X-RateLimit-Remaining: 0');
    echo '(function(){console.warn("Too many requests. Please slow down.");})();';
    exit;
}

// Add current request
$rate_data['requests'][] = $now;
// Reset violations if behaving well
if ($rate_data['violations'] > 0 && $count_60s < ($rate_config['per_minute'] / 2)) {
    $rate_data['violations'] = max(0, $rate_data['violations'] - 1);
}
@file_put_contents($rate_file, json_encode($rate_data));

// ============================================================================
// LOAD WORDPRESS (only after rate limit check passed)
// ============================================================================

if (!defined('ABSPATH')) {
    require_once(dirname(__FILE__) . '/../../../wp-load.php');
}

header('Content-Type: application/javascript; charset=utf-8');
// nocache_headers() (như 3 site nguồn): kèm chỉ thị `private` → Cloudflare không
// cache file .js. Header tay thiếu `private` từng để CF giữ bản widget cũ.
nocache_headers();
header('X-Content-Type-Options: nosniff');
header('X-RateLimit-Remaining: ' . ($rate_config['per_minute'] - $count_60s - 1));
header('X-DDoS-Status: passed');
header('X-Global-Rate: ' . $global_count_1s . '/s, ' . $global_count_10s . '/10s');


$site_url = home_url();
$default_countdown = intval(get_option('sitetop_widget_default_countdown', 30));
$widget_color = get_option('sitetop_widget_color', '#1E5EFF');
$widget_text_color = get_option('sitetop_widget_text_color', '#ffffff');
$widget_icon = get_option('sitetop_widget_icon', '');
$widget_icon_set = function_exists('sitetop_widget_icon_srcset') ? sitetop_widget_icon_srcset($widget_icon) : '';   // ảnh đúng cỡ theo DPR (14/10/2026)
$widget_btn_text = get_option('sitetop_widget_button_text', 'LẤY MÃ');
/* Captcha trong widget LẤY MÃ dùng công tắc RIÊNG, không ăn theo turnstile_enabled.
   turnstile_enabled bật lên là để bảo vệ trang đăng nhập/đăng ký của sitetop.net; nó
   vô tình bật luôn bước captcha giữa luồng lấy mã trên web khách: bấm nút là nút đổi
   thành "Đang tải...", tự tắt pointer-events rồi chờ iframe captcha — đồng hồ KHÔNG
   bao giờ chạy nếu iframe không hiện được trong footer web khách.
   Mặc định TẮT: luồng lấy mã phải chạy thẳng. Muốn thêm captcha vào widget thì bật
   riêng ở Cài đặt (sitetop_widget_captcha_enabled). */
// Mặc định BẬT: chủ site yêu cầu xác minh Cloudflare ngay tại bước bấm lấy mã, áp dụng
// cho cả camp từ khoá lẫn camp direct (cổng này nằm chung ở _stWidgetClick nên không
// phân biệt loại camp). Tắt được ở Cài đặt → Turnstile nếu cần.
$ts_enabled  = get_option('sitetop_widget_captcha_enabled', '1');
$ts_site_key = get_option('sitetop_turnstile_site_key', '');
$ts_key = ($ts_enabled === '1' && !empty($ts_site_key)) ? $ts_site_key : '';
?>
(function(){'use strict';
/* API origin: suy từ src của chính thẻ script (để domain alias chạy cùng WordPress vẫn
   gọi đúng nhà), NHƯNG KHÔNG được tin src khi file đã bị copy sang máy chủ web khách.

   WP Rocket / LiteSpeed / Autoptimize có tính năng gộp-nén JS: chúng TẢI file này về rồi
   phục vụ lại từ domain của khách, ví dụ
       https://khach.com/wp-content/cache/min/1/top.js?ver=...
   Khi đó src trỏ về khach.com → mọi lệnh gọi AJAX bắn vào WordPress của KHÁCH thay vì
   sitetop.net → không bao giờ gắn được phiên, user bấm nút chỉ thấy báo lỗi.

   Quy tắc: src cùng nhà với bản gốc thì dùng src. Khác nhà nhưng vẫn là tải chéo domain
   (alias/CDN thật) thì cũng dùng src. Còn src trùng domain của trang đang xem mà lại khác
   bản gốc → chắc chắn file đã bị copy về máy khách → quay về bản gốc. */
var _canonical='<?php echo esc_js($site_url); ?>';
var _cs=document.currentScript;
var _csrc=_cs?_cs.src:'';
var _apiOrigin='';
if(_csrc){var _m=_csrc.match(/^(https?:\/\/[^\/]+)/);if(_m)_apiOrigin=_m[1];}
if(_apiOrigin&&_apiOrigin!==_canonical&&_apiOrigin===location.origin){_apiOrigin='';}
var C={
    api:_apiOrigin||_canonical,
    cd:<?php echo $default_countdown; ?>,
    clr:'<?php echo esc_js($widget_color); ?>',
    txtClr:'<?php echo esc_js($widget_text_color); ?>',
    icon:'<?php echo esc_js($widget_icon); ?>',
    iconSet:'<?php echo esc_js($widget_icon_set); ?>',
    tsKey:'<?php echo esc_js($ts_key); ?>',
    btnText:'<?php echo esc_js($widget_btn_text); ?>'
};
var state={sessionId:'',countdown:C.cd,onsiteTime:70,trafficType:'1step',remaining:C.cd,codeReady:false,code:null,sessionReady:false,countdownStarted:false,captchaToken:null,isIncognito:false,googleRequired:false,googleVerified:true,urlPathMatched:true,step2Done:false,step2Mode:false,step2Image:null,wantStart:false,failReason:'',wantUrl:'',wantList:[],campId:0,khongCD:false};

/* Trạng thái cho việc xáo chỗ nút. Khai báo NGAY ĐÂY, cạnh state, vì cả createWidget lẫn
   _xaoChoNut đều dùng tới. Đặt ở cuối file như trước là sai: chỗ gán trong createWidget
   không với tới được khai báo đó, trình duyệt ném "ReferenceError: _xaoDuoc is not
   defined" và toàn bộ việc xáo ngang im lặng không chạy. */
var _lechNgang = null;   // độ lệch ngang đã bốc, giữ để kẹp lại khi nút nở thành pill
var _xaoDuoc   = false;  // chỉ bật khi widget TỰ tìm chỗ đậu (khách chỉ định thì đứng yên)
var _lanCho    = 0;      // số lần chờ layout trước khi đo bề ngang khung
var timers={countdown:null,heartbeat:null,behavior:null,presence:null};
// HTML gốc của nút, chụp lại ngay lúc dựng widget. Cần để trả nút về nguyên trạng khi
// bước captcha hỏng — các chỗ khác dựng lại bằng tay đều làm rụng mất logo của khách.
var _btnHtml0='';
// Hai đồng hồ canh chừng bước captcha (xem _stCaptchaAbort).
var _tsT1=null,_tsT2=null;
var bdata={mouse:0,scroll:0,time:0,tabs:0,clicks:0};

// Detect incognito/private browsing (based on detectIncognito v1.6.2 by Joe Rutkowski)
function detectIncognito(cb){
    // Engine detection via toFixed error message length
    var feid=0;try{parseInt('-1').toFixed(-1)}catch(e){feid=e.message.length;}
    var isSafari=(feid===44||feid===43);
    var isChrome=(feid===51);
    var isFirefox=(feid===25);

    // Safari
    if(isSafari){
        if(navigator.storage&&navigator.storage.getDirectory){
            navigator.storage.getDirectory().then(function(){cb(false);}).catch(function(e){
                cb(typeof e.message==='string'&&e.message.indexOf('unknown transient reason')!==-1);
            });
        }else if(navigator.maxTouchPoints!==undefined){
            // Safari 13-18: IndexedDB Blob test
            var tmp='_st'+Math.random();
            try{
                var dbReq=indexedDB.open(tmp,1);
                dbReq.onupgradeneeded=function(ev){
                    var db=ev.target.result;
                    try{db.createObjectStore('t',{autoIncrement:true}).put(new Blob());cb(false);}
                    catch(err){cb(typeof err.message==='string'&&err.message.indexOf('are not yet supported')!==-1);}
                    finally{db.close();indexedDB.deleteDatabase(tmp);}
                };
                dbReq.onerror=function(){cb(false);};
            }catch(e){cb(false);}
        }else{
            if(typeof window.openDatabase==='function'){
                try{window.openDatabase(null,null,null,null);cb(false);}catch(e){cb(true);return;}
            }
            cb(false);
        }
        return;
    }

    // Firefox
    if(isFirefox){
        if(navigator.storage&&navigator.storage.getDirectory){
            navigator.storage.getDirectory().then(function(){cb(false);}).catch(function(e){
                cb(typeof e.message==='string'&&e.message.indexOf('Security error')!==-1);
            });
        }else{
            var req=indexedDB.open('inPrivate');
            req.onerror=function(){cb(true);};
            req.onsuccess=function(){indexedDB.deleteDatabase('inPrivate');cb(false);};
        }
        return;
    }

    // Chrome/Chromium: webkitTemporaryStorage quota vs jsHeapSizeLimit
    if(isChrome&&navigator.webkitTemporaryStorage&&navigator.webkitTemporaryStorage.queryUsageAndQuota){
        navigator.webkitTemporaryStorage.queryUsageAndQuota(function(_,quota){
            // 06/12/2026: bản cũ so hạn mức với 2× bộ nhớ JS (máy tính ~8 GB) — Chrome THƯỜNG
            // cấp hạn mức theo dung lượng ĐĨA CÒN TRỐNG, nên máy/điện thoại sắp đầy bộ nhớ
            // (còn vài GB) bị coi là ẩn danh oan. Dùng cùng ngưỡng 240 MB với trang nhiệm vụ.
            var quotaMib=Math.round(quota/(1024*1024));
            cb(quotaMib>0&&quotaMib<240);
        },function(){cb(false);});
        return;
    }

    // Fallback: old Chrome (50-75) FileSystem API
    if(window.webkitRequestFileSystem){
        window.webkitRequestFileSystem(0,1,function(){cb(false);},function(){cb(true);});
        return;
    }

    cb(false);
}

// ================================================================
// INIT: Verify access via server (match IP + URL)
// ================================================================
function init(){
    // Widget LUÔN HIỆN khi embed
    createWidget();
    trackBehavior();
    detectAdblock();
    detectIncognito(function(yes){state.isIncognito=yes;});

    // Check if returning from step2 (clicked internal link and came back)
    var _step2Return=false;
    var _step2SavedSession='';
    try{
        var _s2w=localStorage.getItem('tn_step2_waiting');
        var _s2c=localStorage.getItem('tn_link_clicked');
        var _s2t=parseInt(localStorage.getItem('tn_step2_time')||'0');
        var _s2from=localStorage.getItem('tn_step2_from')||'';
        _step2SavedSession=localStorage.getItem('tn_session_id')||'';
        // Cờ bước 2 nằm trong localStorage của WEB KHÁCH nên sống dai qua mọi lần tải
        // trang. Thiếu điều kiện "đã sang trang khác", một lượt nhiệm vụ MỚI dán lại
        // đúng URL đích sẽ bị nhận nhầm là "quay lại từ bước 2": init() thoát sớm,
        // KHÔNG gọi verify_access, phiên không bao giờ gắn → bấm nút không chạy đồng hồ.
        var _movedPage=(!_s2from||_s2from!==location.href);
        // Cờ bước 2 phải thuộc ĐÚNG phiên đang chạy, không thì là rác của nhiệm vụ trước.
        var _s2sid=localStorage.getItem('tn_step2_sid')||'';
        var _s2same=(_s2sid!==''&&_s2sid===_step2SavedSession);
        if(_s2w==='1'&&_s2c==='1'&&_s2same&&_movedPage&&_step2SavedSession&&(Date.now()-_s2t)<600000){
            _step2Return=true;
        }else{
            localStorage.removeItem('tn_step2_waiting');localStorage.removeItem('tn_step2_sid');
            localStorage.removeItem('tn_step2_time');
            localStorage.removeItem('tn_link_clicked');
            localStorage.removeItem('tn_step2_from');
        }
    }catch(e){}

    if(_step2Return){
        initStep2Return(_step2SavedSession,'co');
        return;
    }

    // Try to find active session via server
    var unlockSession='',unlockTime='',unlockActive='',campaignType='';
    try{
        unlockSession=localStorage.getItem('tn_unlock_session')||'';
        unlockTime=localStorage.getItem('tn_unlock_time')||'';
        campaignType=localStorage.getItem('tn_campaign_type')||'';
        unlockActive=sessionStorage.getItem('tn_unlock_active')||'';
    }catch(e){}

    sendVerifyAccess(unlockSession,unlockTime,unlockActive,campaignType);
}

// Verify phiên với server — tách khỏi init() để click retry gọi lại được
// (giữ nguyên cấu trúc cũ). Chỉ DI CHUYỂN nguyên khối từ init, không đổi logic.
function sendVerifyAccess(unlockSession, unlockTime, unlockActive, campaignType, _lan){
    var x=new XMLHttpRequest();
    x.open('POST',C.api+'/wp-admin/admin-ajax.php',true);
    x.withCredentials=true;
    x.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
    x.onreadystatechange=function(){
        if(x.readyState!==4)return;
        if(x.status!==200){
            // Lỗi tạm thời → gửi lại (11/10/2026, xem _stLoiTamThoi). Trước đây bỏ qua im lặng: widget không bao giờ
            // nhận phiên, bấm nút chỉ ra "Vui lòng truy cập link nhiệm vụ" dù user đi đúng đường.
            _lan=_lan||0;
            if(_stLoiTamThoi(x.status)&&_lan<3){setTimeout(function(){sendVerifyAccess(unlockSession,unlockTime,unlockActive,campaignType,_lan+1);},_stGiayChoLai(_lan));}
            return;
        }
        try{
            var d=JSON.parse(x.responseText);
            // Giữ lý do server từ chối để _stNoTask() nói đúng việc user phải làm,
            // thay vì đổ chung một câu "sai URL" cho cả 4 nguyên nhân khác nhau.
            if(d&&d.data&&d.data.reason){
                state.failReason=d.data.reason;
                state.wantUrl=d.data.want_url||'';
                state.wantList=d.data.want_list||[];
                state.campId=d.data.camp_id||0;
            }
            if(!d.success||!d.data||!d.data.session_valid||!d.data.url_valid)return;
            if(d.data.hide_code_widget)return;

            state.sessionId=d.data.session_id||'';
            if(!state.sessionId)return;

            /* Server xác nhận đang ở trang thứ hai của camp 2 bước (bước 1 đã xong, URL
               cùng tên miền với URL đích). Chạy thẳng nhánh 15 giây.
               Cần chốt này vì cờ tn_link_clicked trong localStorage phụ thuộc việc bắt
               được cú click nên thỉnh thoảng trượt — trượt là rơi xuống đây và báo nhầm
               "sai URL" giữa lúc user đang làm đúng. */
            state.khongCD=!!(d.data.khong_cd);   // 02/12/2026: nhận cờ TRƯỚC nhánh bước 2 (nhánh này return sớm)
        if(d.data.step2_return&&!state.countdownStarted){
                try{ localStorage.setItem('tn_session_id',state.sessionId); }catch(e){}
                initStep2Return(state.sessionId,'maychu');
                return;
            }

            if(d.data.countdown)state.countdown=parseInt(d.data.countdown);
            if(d.data.traffic_type)state.trafficType=d.data.traffic_type;
            if(d.data.onsite_time)state.onsiteTime=parseInt(d.data.onsite_time);
            /* Camp "Không yêu cầu chuyển động" (04/10/2026) — máy chủ quyết, widget chỉ nghe.
               Bật thì tắt kịch bản chốt thao tác + chốt "bỏ máy"; đồng hồ, mã, bước 2, captcha,
               mọi thứ khác giữ nguyên. */
            state.khongCD=!!(d.data.khong_cd);
            /* 02/12/2026: nhớ cờ theo phiên cho trang bước 2 — trang đó nhận ra bước 2 bằng localStorage và
               KHÔNG hỏi lại máy chủ, nên không có cờ trong tay. */
            try{ if(state.khongCD) localStorage.setItem('tn_kcd',state.sessionId); else localStorage.removeItem('tn_kcd'); }catch(e){}

            // Save session
            try{
                localStorage.setItem('tn_session_id',state.sessionId);
                localStorage.setItem('tn_traffic_type',state.trafficType);
            }catch(e){}

                /* Nối tiếp đồng hồ của MÁY CHỦ, đừng đặt lại trọn 70 giây.
               Giờ giấc tính từ created_at của lượt nên chuyển URL không hề reset;
               dòng cũ lấy onsite_time (trọn thời lượng) khiến user đứng đủ 55 giây
               mà nhìn thấy đồng hồ nhảy về đầu, tưởng phải làm lại. */
            var _con = parseInt(d.data.remaining);
            state.remaining = isNaN(_con) ? (parseInt(d.data.onsite_time)||70) : _con;
            state.sessionReady=true;
        startPresence();

            state.codeIsReady=false;
            state.googleRequired=d.data.google_required||false;
            state.googleVerified=d.data.google_verified!==false;
            state.quaNhanh=!!d.data.qua_nhanh;
            state.urlPathMatched=d.data.url_path_matched!==false;
            state.step2Image=d.data.step2_image||null;
            state.targetUrl=d.data.target_url||'';
            state.targetPath=d.data.target_path||'';
            state.currentPath=d.data.current_path||'';
            state.refererReceived=d.data.referer_received||'(empty)';
            state.refererHost=d.data.referer_host||'(empty)';

        /* CHUYỂN URL NỘI BỘ GIỮA CHỪNG → TỰ CHẠY TIẾP.
           Đồng hồ không tự chạy khi tải trang: phải bấm nút, mà cú bấm đó gọi
           start_timer và ĐẶT LẠI created_at — user đứng đủ 55 giây vẫn về đủ gói
           thời gian của camp. Cờ resume_countdown do server bật cho lượt ĐANG DỞ
           (đã từng bấm chạy, chưa hết giờ, chưa có mã) cho phép chạy tiếp thẳng,
           KHÔNG gọi start_timer nên không reset.

           PHẢI đặt SAU toàn bộ khối gán state ở trên: startCountdown() kéo theo
           _bhInit() và chốt hành vi, chúng đọc urlPathMatched / targetPath /
           step2Image / googleRequired. Đặt trước là chạy với trạng thái rỗng. */
        if(d.data.resume_countdown&&!state.countdownStarted&&!state.codeReady){
            state.countdownStarted=true;
            var _rb=document.getElementById('tn-btn');
            if(_rb){_rb.innerHTML='<span id="tn-btn-text">Vui lòng đợi</span><span id="tn-cd"></span>';}
            startCountdown();
            startHeartbeat();
        }

            // Register captcha message listener early (but don't load iframe yet)
            if(C.tsKey){
                window.addEventListener('message',function(e){
                    // Cap2: only trust messages from our own captcha iframe origin (defense-in-depth;
                    // server-side transient is the real gate). Blocks the embedding site forging captcha_success.
                    if(e.origin!==C.api)return;
                    if(!e.data||!e.data.type)return;
                    if(e.data.type==='captcha_success'){
                        state.captchaToken=e.data.token;
                        // Giải xong → tắt hai đồng hồ canh chừng, nếu không cái 40s sẽ
                        // nổ giữa chừng và kéo nút về trạng thái bấm lại.
                        if(_tsT1){clearTimeout(_tsT1);_tsT1=null;}
                        if(_tsT2){clearTimeout(_tsT2);_tsT2=null;}
                        // Belt thứ 2: gửi lại token qua kênh AJAX của widget (kênh này chạy tốt
                        // trên mọi domain nhúng — cùng kênh verify_access). Nếu fetch bên trong
                        // iframe fail (cross-origin/mạng) thì kênh này verify token + set transient
                        // captcha_ok; nếu iframe đã verify rồi thì server trả duplicate, vô hại vì
                        // transient đã set. Fire-and-forget, không đụng UI.
                        if(e.data.token){ajax('sitetop_widget_captcha',{session_id:state.sessionId,token:e.data.token},function(){});}
                        // Show "Thành công!" for 1.5s before transitioning to countdown
                        setTimeout(function(){
                            var cap=document.getElementById('tn-captcha');
                            var btn=document.getElementById('tn-btn');
                            if(cap){cap.style.display='none';cap.onload=null;}
                    var _n2=document.getElementById('tn-cap-note'); if(_n2){_n2.style.display='none';_n2.textContent='';}
                            // pointer-events phải mở lại: lúc bấm đã đặt 'none' để chặn bấm
                            // đúp trong khi chờ captcha. Không mở lại thì nút chỉ còn bấm được
                            // sau khi showCode() chạy — mà trước đó user không thể bấm gì.
                            if(btn){btn.style.display='inline-flex';btn.style.pointerEvents='auto';btn.innerHTML='<span id="tn-btn-text">Vui lòng đợi</span><span id="tn-cd"></span>';}
                            if(state.countdownStarted&&!state.codeReady){
                                // Xác minh Cloudflare xong MỚI đặt mốc giờ —
                                // đây là điểm chuẩn của cả hệ thống.
                                _stBatDauGio();
                            }
                        },1500);
                    }else if(e.data.type==='captcha_error'||e.data.type==='captcha_expired'){
                        // Dùng chung lối gỡ kẹt: bản cũ ở đây quên mở lại pointer-events nên
                        // nút hiện ra mà bấm không ăn, và quên dựng lại logo trong nút.
                        window._stCaptchaAbort('Xác minh thất bại, vui lòng bấm lại');
                    }
                });
            }
            // KHÔNG tự bắt đầu khi user chưa bấm — NHƯNG nếu user ĐÃ bấm trong lúc
            // verify chạy (wantStart, cơ chế source hoclaixe/dethito) → tự chạy luôn,
            // không cần bấm lần 2. _stWidgetClick tự re-check gate (Google/URL/ẩn danh).
            if(state.wantStart){state.wantStart=false;window._stWidgetClick();}
        }catch(e){console.log('LN widget parse error:',e);}
    };
    x.send('action=sitetop_widget_verify_access&gt='+_tnGiaLap()+'&referer='+encodeURIComponent(document.referrer||'')+'&current_url='+encodeURIComponent(window.location.href)+'&unlock_session='+encodeURIComponent(unlockSession)+'&unlock_time='+encodeURIComponent(unlockTime)+'&unlock_active='+encodeURIComponent(unlockActive)+'&campaign_type='+encodeURIComponent(campaignType)+'&nav_type='+encodeURIComponent(_navType())+'&kf='+_khungChinh()+'&vis='+encodeURIComponent(document.visibilityState||''));
}

// Widget đang chạy ở cửa sổ TRÊN CÙNG (tab người dùng thấy) hay trong IFRAME?
// Công cụ bypass tải trang đích trong iframe/tab nền để widget thật chạy hộ; widget thật
// của người dùng luôn nhúng trực tiếp -> ở khung trên cùng. 1 = khung chính, 0 = trong iframe.
function _khungChinh(){ try{ return (window.top===window.self)?1:0; }catch(e){ return 0; } }

// Kiểu điều hướng của lần tải trang này: navigate | reload | back_forward.
// Cần vì document.referrer KHÔNG đổi khi F5 — user đến A.com từ Google cho nhiệm vụ 1,
// xong mở shortlink 2 rồi F5 lại A.com thì referrer vẫn là Google. Chỉ xét referrer là
// bị qua mặt; kiểu điều hướng mới phân biệt được "đến mới" với "tải lại".
function _navType(){
    try{
        var e=performance.getEntriesByType('navigation');
        if(e&&e.length&&e[0].type)return e[0].type;
        if(performance.navigation){   // API cũ, Safari đời thấp
            var t=performance.navigation.type;
            return t===1?'reload':(t===2?'back_forward':'navigate');
        }
    }catch(e){}
    return '';
}

// ================================================================
// CREATE WIDGET UI - Inline tại vị trí <script> tag
// ================================================================
function createWidget(){
    if(document.getElementById('tn-w'))return;

    // Find the script tag to insert widget AFTER it. Prefer document.currentScript (_cs) — the EXACT
    // <script> being executed — so the widget appears right where the embed code is pasted. The old
    // src*="sitetop" selector missed alias domains (any <alias>/widget.js), leaving anchor=null
    // → widget fell back to document.body and appeared stuck at the page bottom/footer regardless of
    // where the script was placed. _cs is captured synchronously at IIFE start, so it's reliable.
    var scripts=document.querySelectorAll('script[src*="widget.js"],script[src*="top.js"]'); // top.js = alias mã nhúng mới
    var anchor=_cs||(scripts.length?scripts[scripts.length-1]:null);

    // Optional placement — does NOT change show/hide logic, only WHERE the widget mounts:
    //   1. data-target="#selector" on the <script> tag → mount inside the matched element
    //   2. an empty <div id="sitetop-widget"></div> anywhere → mount inside it
    //   3. data-position="bottom-right|bottom-left|top-right|top-left" → fixed floating corner
    //   4. (default, unchanged) inline right after the <script> tag
    var cfgEl=_cs||anchor, mountEl=null, floatPos='', inlineHere=false;
    try{
        if(cfgEl){
            var tsel=cfgEl.getAttribute('data-target');
            if(tsel){
                var sel=(tsel.charAt(0)==='#'||tsel.charAt(0)==='.')?tsel:'#'+tsel;
                mountEl=document.querySelector(sel);
            }
            floatPos=(cfgEl.getAttribute('data-position')||'').toLowerCase().replace('fixed-','');
            // data-inline: "để yên tại chỗ dán thẻ script", không kéo xuống footer.
            // Chấp nhận cả data-inline (không giá trị), ="1", ="true".
            if(cfgEl.hasAttribute('data-inline')){
                var _di=(cfgEl.getAttribute('data-inline')||'').toLowerCase();
                inlineHere=(_di===''||_di==='1'||_di==='true'||_di==='yes');
            }
        }
    }catch(e){}
    if(!mountEl)mountEl=document.getElementById('sitetop-widget');

    // data-offset="-60" trên thẻ <script>: dịch nút LÊN 60px (số dương thì dịch xuống).
    // Cần vì nhiều theme chèn mã nhúng qua ô "script cuối trang", vốn luôn nằm ngay trước
    // </body> — tức là SAU footer. Nút rơi xuống dải trắng dưới cùng, trông rời rạc.
    // Đây là cách chỉnh nhanh; muốn nút nằm ĐÚNG trong footer thì dùng data-target.
    var _off=0;
    try{ if(cfgEl) _off=parseInt(cfgEl.getAttribute('data-offset')||'0',10)||0; }catch(e){}
    if(_off<-400)_off=-400; if(_off>400)_off=400;
    // Lề trên nhỏ hơn lề dưới 16px để nút nhích LÊN cho cân mắt. Lề đối xứng 22/22
    // nhìn bị thấp: khối nội dung phía trên thường có lề dưới riêng của trang đích,
    // cộng dồn thành khoảng trống phía trên lớn hơn. Tổng chiều cao giữ nguyên 44px.
    var _mt=14+_off;

    /* KHÁCH CÀI ĐÂU NẰM ĐẤY: khi khách chủ động chỉ định chỗ đặt — data-target /
       <div id="sitetop-widget"> / data-position / data-inline — thì TUYỆT ĐỐI giữ nguyên
       vị trí đó, không xáo gì cả. Chỉ kiểu nhúng trần (nút tự rơi xuống footer) mới xáo. */
    var _khachChiDinh = !!( mountEl || floatPos || inlineHere );
    /* Được phép xáo chỗ khi widget TỰ tìm chỗ đậu — dù là vào footer (nhánh 4) hay
       rơi về dự phòng "ngay sau thẻ script" (nhánh 5). Trước đây chỉ bật ở nhánh 4, mà
       _findFooter() thường trả null khi thẻ script đã nằm sẵn trong footer, nên thực tế
       nút gần như không bao giờ xáo ngang. Khách CHỦ ĐỘNG chỉ định chỗ thì vẫn đứng yên. */
    _xaoDuoc = ! _khachChiDinh;

    /* XÁO VỊ TRÍ NÚT MỖI LẦN TẢI TRANG (chống công cụ dò sẵn toạ độ nút).
       Trục DỌC: chia lại lề trên/dưới nhưng GIỮ NGUYÊN TỔNG (_mt + 30) — khung chiếm đúng
       chừng ấy chỗ như trước, nên layout trang đích không hề xê dịch. Chừa 4px hai đầu để
       nút không dính sát mép. Trục NGANG xử lý ở _xaoChoNut() sau khi gắn vào DOM. */
    var _tongDoc = _mt + 30;
    var _leTren  = _khachChiDinh ? _mt : ( 4 + Math.floor( Math.random() * Math.max( 1, _tongDoc - 8 ) ) );
    var _leDuoi  = _khachChiDinh ? 30  : Math.max( 4, _tongDoc - _leTren );

    var s=document.createElement('style');
    // Nút nằm TRONG luồng trang, ở khối footer — KHÔNG position:fixed, không dính màn hình.
    // User phải cuộn xuống cuối trang mới thấy nút (đúng bước 1 của kịch bản nhiệm vụ).
    // position:relative để #tn-toast (absolute) neo theo nút. Đếm ngược hiện SỐ trong vòng
    // tròn (tn-counting), mã hiện dạng pill (tn-pill). KHÔNG đụng logic đếm ngược/sinh mã/verify.
    // Ep trong suot: #tn-w khong tu ve nen, nhung nhieu theme khach co luat quet chung
    // kieu 'footer div{background:#fff}' to trung khung nay, tao ra dai trang quanh nut.
    // !important de thang luat cua theme. Ket qua: nen that cua trang dich lo ra.
    s.textContent='#tn-w{background:transparent!important;background-image:none!important;border:none!important;box-shadow:none!important;position:relative;display:block;width:100%;margin:'+_leTren+'px auto '+_leDuoi+'px;padding:0;text-align:center;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;z-index:2147483000}'+
    '#tn-btn{display:inline-flex!important;flex-direction:column;align-items:center;justify-content:center;gap:2px;background:'+C.clr+';color:'+C.txtClr+';width:50px!important;height:50px!important;min-width:50px!important;max-width:50px!important;min-height:50px!important;border-radius:50%!important;box-sizing:border-box!important;padding:0!important;margin:0!important;aspect-ratio:1/1!important;flex:none!important;overflow:hidden;font-size:9.5px;font-weight:800;cursor:pointer;border:none!important;box-shadow:0 3px 10px rgba(0,0,0,.2);transition:transform .15s;letter-spacing:.4px;line-height:1.05;text-align:center}'+
    '#tn-btn:hover{transform:scale(1.03)}'+
    '#tn-btn svg,#tn-btn img{width:16px!important;height:16px!important;display:block}'+
    // Icon tùy chỉnh (tn-logo): logo phủ KÍN mặt nút tròn (thay cho icon 22px + chữ). Chỉ trạng thái
    // ban đầu có img — đếm ngược/pill/đợi giữ nguyên (ẩn theo .tn-counting hoặc innerHTML đã thay).
    '#tn-btn.tn-logo img{width:100%!important;height:100%!important;object-fit:cover;border-radius:50%}'+
    // Logo PNG la hinh tron trang hoi thut vao so voi khung nut, nen vien ngoai de lot
    // mau nen C.clr ra thanh mot vong xanh. Cho nen trong suot o TRANG THAI LOGO.
    // :not() de KHONG dung hai trang thai sau: dem nguoc can dia mau moi doc duoc so,
    // ma can nen pill. Giu box-shadow de logo van noi khoi trang dich.
    // 14/10/2026 (chu site: "vien ngoai bi nhoe"): VIEN trang 2px + KHE 1px lo nen + DIA trang ve bang CSS (vector, net o moi
    // DPR); anh chi con dau ST nen trong suot (srcset 44/88/132/176 dung co phan noi dung 44px). background-clip:content-box
    // de khe (padding) trong suot, nen web khach lo ra → vien trang noi tren nen toi/mau.
    '#tn-btn.tn-logo:not(.tn-counting):not(.tn-pill){background:#fff!important;background-clip:content-box!important;border:2px solid #fff!important;padding:1px!important;gap:0!important}'+
    '#tn-btn-text:empty{display:none}'+
    '#tn-cd{font-size:24px;font-weight:600;color:#fff;line-height:1;text-align:center;display:none}'+
    '#tn-btn.tn-counting>*{display:none!important}'+
    '#tn-btn.tn-counting>#tn-cd{display:block!important}'+
    '#tn-btn.tn-pill{width:auto!important;height:auto!important;min-width:0!important;max-width:none!important;min-height:0!important;border-radius:20px!important;padding:9px 15px!important;aspect-ratio:auto!important;flex-direction:row;gap:7px;overflow:visible;font-size:12px}'+
    '#tn-btn.tn-pill,#tn-btn.tn-pill *{-webkit-user-select:text!important;user-select:text!important;-webkit-touch-callout:default!important}'+
    '#tn-toast{position:absolute;bottom:calc(100% + 10px);left:50%;right:auto;top:auto;transform:translateX(-50%);background:#1a7a3a;color:#fff;padding:8px 13px;border-radius:9px;font-size:12px;font-weight:600;line-height:1.35;z-index:9999999;opacity:0;transition:opacity .25s;pointer-events:none;white-space:normal;width:190px;text-align:center;box-shadow:0 5px 16px rgba(0,0,0,.24)}'+
    '#tn-toast.warn{background:#d9534f}'+
    '#tn-toast.show{opacity:1}'+
    // Placement tuỳ chọn cũ (data-position) → vô hiệu, mọi trang đích đặt nút trong footer như nhau.
    '#tn-w.tn-float,#tn-w.tn-float-br,#tn-w.tn-float-bl,#tn-w.tn-float-tr,#tn-w.tn-float-tl{position:relative;left:auto;right:auto;top:auto;bottom:auto;transform:none}'+
    // Popup chốt hành vi: LUÔN giữa màn hình, overlay mờ. pointer-events:none để user vẫn
    // cuộn/chạm được trang bên dưới — chính thao tác đó mới là điều kiện qua chốt.
    '#tn-ov,#tn-ov *{box-sizing:border-box}'+   // không để CSS reset của trang đích đổi kích thước thẻ
    '#tn-ov{position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(10,22,51,.26);z-index:2147483100;display:none;align-items:center;justify-content:center;padding:20px;pointer-events:none}'+
    '#tn-ov.show{display:flex}'+
    '#tn-pop{background:#fff;border-radius:18px;padding:20px 18px;max-width:290px;width:100%;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,.42);font-family:inherit;animation:tnPopIn .22s ease}'+
    '@keyframes tnPopIn{from{opacity:0;transform:scale(.94)}to{opacity:1;transform:scale(1)}}'+
    // Mũi tên chỉ hướng. Trước đây ô này bị display:none nên mũi tên có trong code mà
    // không bao giờ hiện — user chỉ thấy chữ, phải tự đoán lên hay xuống.
    '#tn-pop-ic{display:flex;align-items:center;justify-content:center;width:46px;height:46px;margin:0 auto 9px;border-radius:50%;background:#EEF3FF;color:#1E5EFF}'+
    '#tn-pop-ic svg{width:28px;height:28px;display:block}'+
    '#tn-pop.warn #tn-pop-ic{background:#FDECEC;color:#D9534F}'+
    // Nhún theo đúng hướng cần cuộn — nhìn là biết ngay lên hay xuống.
    '#tn-pop-ic svg.tn-ar-up{animation:tnArUp 1s ease-in-out infinite}'+
    '#tn-pop-ic svg.tn-ar-dn{animation:tnArDn 1s ease-in-out infinite}'+
    '@keyframes tnArUp{0%,100%{transform:translateY(3px)}50%{transform:translateY(-3px)}}'+
    '@keyframes tnArDn{0%,100%{transform:translateY(-3px)}50%{transform:translateY(3px)}}'+
    // Vòng sóng của biểu tượng nhấn: lan ra rồi mờ dần, vòng ngoài chậm hơn nửa nhịp.
    '#tn-pop-ic svg.tn-ic-tap circle.tn-rip{transform-origin:12px 12px;animation:tnRip 1.6s ease-out infinite}'+
    '#tn-pop-ic svg.tn-ic-tap circle.tn-rip2{animation-delay:.5s}'+
    '@keyframes tnRip{0%{transform:scale(.45);opacity:.9}70%{transform:scale(1.05);opacity:0}100%{opacity:0}}'+
    '@media (prefers-reduced-motion:reduce){#tn-pop-ic svg{animation:none!important}#tn-pop-ic svg circle{animation:none!important;opacity:1}}'+
    '#tn-pop-msg{font-size:14.5px;font-weight:700;color:#111827;line-height:1.45;margin:0 0 13px}'+
    '#tn-pop-msg:empty{display:none}'+                                 // không có việc gì → chỉ còn vòng đếm
    '#tn-pop-sub{display:none}'+                                       // mẫu mới: bỏ dòng phụ
    // Đồng hồ = vòng tròn viền mảnh chỉ chứa SỐ (bỏ chữ "Thời gian còn lại")
    '#tn-pop-timer{width:56px;height:56px;margin:0 auto;padding:0;border-radius:50%;border:1.5px solid #E3E8F2;background:#fff;display:flex;align-items:center;justify-content:center}'+
    '#tn-pop-timer b{font-size:18px;font-weight:700;color:#111827;font-variant-numeric:tabular-nums}'+
    '#tn-pop.warn #tn-pop-msg{color:#B45309}'+
    '#tn-pop.warn #tn-pop-timer{border-color:#FBBF24}'+
    // Chế độ MINI: sau popup đầu tiên, thu thành chip mờ nổi GIỮA màn hình (không phải trên
    // đầu trang), KHÔNG overlay, không chặn thao tác, không cần tắt — ở đó suốt phiên.
    // Lúc không có việc gì thì chỉ còn đồng hồ đếm ngược.
    '#tn-ov.mini{background:transparent;align-items:center;justify-content:center;padding:0}'+
    '#tn-ov.mini #tn-pop{max-width:248px;padding:16px 16px;opacity:1;box-shadow:0 14px 36px -14px rgba(0,0,0,.4);animation:none}'+
    '#tn-ov.mini #tn-pop-msg{font-size:13.5px;margin:0 0 11px}'+
    '#tn-ov.mini #tn-pop-timer{width:50px;height:50px}'+
    '#tn-ov.mini #tn-pop-timer b{font-size:17px}'+
    // Mobile: khung nhỏ lại rõ rệt (cả popup lần đầu lẫn chip mini)
    '@media(max-width:600px){'+
    // Nut lay ma: 50px ca desktop lan mobile (14/10/2026, chu site: mobile 40 → 50 roi "nang len 50px
    // desktop"; truoc do 46/40px) — luat goc o tren da la 50px nen khong con phai ghi de o day.
    '#tn-btn.tn-pill{padding:8px 13px!important;font-size:11.5px}'+
    // Mobile: thu gọn cả cụm. Mũi tên mới thêm chiếm 46px nên không thu thì thẻ cao
    // hơn hẳn bản cũ, che mất nội dung trang đích.
    '#tn-pop{max-width:206px;padding:12px 11px;border-radius:14px}'+
    // Thẻ thu nhỏ nhưng mũi tên KHÔNG thu theo tỷ lệ — nó là thứ user cần nhìn thấy
    // đầu tiên. Giữ gần cỡ desktop, chỉ bớt một chút cho cân với thẻ hẹp hơn.
    '#tn-pop-ic{width:42px;height:42px;margin:0 auto 7px}'+
    '#tn-pop-ic svg{width:26px;height:26px}'+
    '#tn-pop-msg{font-size:12.5px;margin:0 0 8px}'+
    '#tn-pop-sub{font-size:11px;line-height:1.45}'+
    '#tn-pop-timer{width:42px;height:42px}#tn-pop-timer b{font-size:14.5px}'+
    '#tn-ov.mini #tn-pop{max-width:52vw;padding:9px 9px;border-radius:12px}'+
    '#tn-ov.mini #tn-pop-ic{width:34px;height:34px;margin:0 auto 6px}'+
    '#tn-ov.mini #tn-pop-ic svg{width:22px;height:22px}'+
    '#tn-ov.mini #tn-pop-msg{font-size:11.5px;margin:0 0 7px}'+
    '#tn-ov.mini #tn-pop-timer{width:36px;height:36px}#tn-ov.mini #tn-pop-timer b{font-size:13px}}';
    document.head.appendChild(s);

    var w=document.createElement('div');
    w.id='tn-w';
    // srcset theo DPR (14/10/2026): nút 50px → ảnh 50/100/150/200px đúng cỡ, trình duyệt không phải thu ảnh 256 → nét.
    var iconHtml=C.icon?'<img src="'+C.icon+'"'+(C.iconSet?' srcset="'+C.iconSet+'"':'')+' style="width:16px;height:16px">':'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="8" width="18" height="14" rx="2"/><path d="M12 8V5a3 3 0 0 0-3-3h0a3 3 0 0 0-3 3v0"/><path d="M18 8V5a3 3 0 0 0-3-3h0a3 3 0 0 0-3 3v0"/><line x1="12" y1="8" x2="12" y2="22"/></svg>';
    // Icon tùy chỉnh → class tn-logo (logo phủ kín nút) + chữ RỖNG (logo tự mang brand; :empty tự ẩn).
    // Chữ phải rỗng từ đầu chứ KHÔNG ẩn bằng CSS theo class — các trạng thái "Vui lòng đợi"/"Đang tải..."
    // thay innerHTML bằng text thuần, ẩn theo class sẽ làm nút trống trơn.
    w.innerHTML='<div id="tn-btn"'+(C.icon?' class="tn-logo"':'')+' onclick="window._stWidgetClick()">'+iconHtml+'<span id="tn-btn-text">'+(C.icon?'':C.btnText)+'</span><span id="tn-cd"></span></div><iframe id="tn-captcha" style="display:none;border:none;width:220px;height:45px;margin-top:4px;overflow:hidden"></iframe><div id="tn-cap-note" style="display:none;max-width:220px;margin-top:3px;font:11px/1.45 -apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#6b7280;text-align:center"></div><div id="tn-toast"></div>';

    /* Chốt an toàn: dù nút nằm ở đâu trong trang khách cũng KHÔNG được phép kích hoạt link
       bao ngoài. Khách có thể dán thẻ <script> nằm trong một <a>, hoặc điểm gắn tự động rơi
       vào đó — click nút khi ấy sẽ nổi bọt lên và trình duyệt chuyển trang.

       GẮN VÀO ĐÚNG CÁI NÚT, KHÔNG gắn vào cả #tn-w. Bản đầu gắn lên #tn-w với giả định
       "bên trong widget không có gì cần hành vi click mặc định" — giả định đó SAI ngay khi
       _showStep2() nhét khối hướng dẫn bước 2 (có thẻ <a> thật: ảnh bước 2 và danh sách link
       nội bộ) vào trong #tn-w. Hậu quả: bấm link bước 2 bị chặn điều hướng, user kẹt lại
       trang cũ và không bao giờ hoàn tất được bước 2.
       Phần tử nút không bao giờ bị thay, chỉ đổi innerHTML, nên listener này sống suốt. */
    var _btn0=w.querySelector('#tn-btn');
    if(_btn0){
        _btn0.addEventListener('click',function(e){ e.preventDefault(); },true);
        _btnHtml0=_btn0.innerHTML;
    }

    // Nút nằm trong luồng trang → gắn vào FOOTER của trang đích. Dò theo thứ tự phổ biến nhất,
    // không thấy footer nào thì rơi về cuối <body> (vẫn là cuối trang, đúng tinh thần).
    // Không còn dùng position:fixed nên ancestor có transform/filter cũng không nuốt mất nút.
    function _findFooter(){
        // Danh sách phủ các theme WordPress phổ biến. Bộ cũ chỉ có 7 selector nên trượt
        // nhiều theme (Flatsome dùng .footer-wrapper, nhiều theme dùng .footer-area...),
        // trượt là nút rơi ra ngoài khối footer, nằm chỏng chơ trên nền trắng cuối trang.
        var sel=['footer','.footer','#footer','.site-footer','.footer-wrapper','.footer-area',
                 '.footer-container','.main-footer','#colophon','.page-footer','.site-info',
                 '[role=contentinfo]'];
        function _ok(el){
            if(!el)return false;
            var cs=window.getComputedStyle(el);
            if(cs.display==='none'||cs.visibility==='hidden')return false;
            // offsetParent null với position:fixed → kiểm thêm bằng kích thước thật
            return el.offsetParent!==null||el.getBoundingClientRect().height>0;
        }
        for(var i=0;i<sel.length;i++){
            var els=document.querySelectorAll(sel[i]);
            for(var j=els.length-1;j>=0;j--){          // lấy footer CUỐI cùng nếu trang có nhiều
                if(_ok(els[j]))return els[j];
            }
        }
        // Vét cạn: bất kỳ thẻ nào có class chứa "footer" và cao trên 60px. Ngưỡng chiều cao
        // để không dính mấy cái như <div class="footer-toggle"> chỉ vài chục pixel.
        var all=document.querySelectorAll('[class*="footer"],[id*="footer"]');
        for(var k=all.length-1;k>=0;k--){
            if(_ok(all[k])&&all[k].getBoundingClientRect().height>60)return all[k];
        }
        return null;
    }
    // Lấy màu nền THẬT của footer rồi tô cho khung widget.
    //
    // Nhiều theme (Flatsome, Astra, Salient...) để <footer> bao ngoài KHÔNG có nền,
    // màu nằm ở các khối con bên trong. appendChild dán widget vào cuối <footer>, tức
    // nằm dưới mọi khối màu → khung widget ăn nền trắng của body, tạo ra dải trắng
    // cắt ngang footer.
    // Không di chuyển widget (dễ phá bố cục của khách), chỉ tô cho nó đúng màu đang
    // dùng ở đó.
    // "Co nen that" = alpha > 0. Bo loc cu so chuoi voi DUY NHAT 'rgba(0, 0, 0, 0)' nen lot
    // moi kieu trong suot khac: Flatsome bien dich ra 'a{background-color:#fff0}', trinh duyet
    // tra ve 'rgba(255, 255, 255, 0)' — trong suot hoan toan nhung bo loc cu coi la CO nen.
    // Doc thang alpha, ho tro ca cu phap 'rgba(r, g, b, a)' lan 'rgb(r g b / a)'.
    function _isSolid(c){
        if(!c||c==='transparent') return false;
        var m=c.match(/rgba?\(([^)]+)\)/i);
        if(m){
            var p=m[1].replace(/\//g,' ').trim().split(/[\s,]+/);
            if(p.length>3&&!(parseFloat(p[3])>0.05)) return false;
        }
        return true;
    }
    // Khong bao gio gan nut VAO TRONG mot the co the click. Nut la <div onclick>, click se noi
    // bot len the bao ngoai; neu the do la <a> thi trinh duyet dieu huong di mat.
    function _clickableHost(el){
        try{ return !!(el&&el.closest&&el.closest('a,button,label,summary,[onclick],[role="button"]')); }
        catch(e){ return false; }
    }
    function _bgHost(f){
        // Tim khoi CO NEN THAT trong footer de gan nut VAO TRONG do.
        //
        // Nhieu theme de <footer> bao ngoai khong co nen, mau nam o cac khoi con.
        // appendChild vao cuoi <footer> dat nut DUOI moi khoi mau -> nut noi tren nen
        // trang cua body, thanh mot dai trang cat ngang footer.
        // Gan VAO TRONG khoi mau thi nut nam thang tren nen that: khong dai nen nao,
        // chi con moi cai logo tron.
        try{
            if(!f) return null;
            if(!_clickableHost(f)&&_isSolid(getComputedStyle(f).backgroundColor)) return f;
            var all=f.querySelectorAll('*');
            /* Chặn trần số phần tử xét. Mỗi vòng gọi getComputedStyle + getBoundingClientRect,
               hai thứ ép trình duyệt tính lại bố cục — footer vài trăm thẻ là treo vài trăm mili
               giây TRƯỚC khi nút kịp hiện. Khối có nền thật gần như luôn nằm ở mấy tầng cuối
               (quét từ dưới lên), nên 80 phần tử là thừa sức mà không phải trả giá cho footer to. */
            var _scanned=0;
            for(var i=all.length-1;i>=0&&_scanned<80;i--){
                var c=all[i];
                if(c===w||w.contains(c)||c.contains(w)) continue;
                _scanned++;
                if(_clickableHost(c)) continue;               // link/nut cua theme khach — gan vao la mat trang
                var r=c.getBoundingClientRect();
                if(r.height<8||r.width<40) continue;          // duong ke, icon — khong phai dai nen
                if(_isSolid(getComputedStyle(c).backgroundColor)) return c;
            }
        }catch(e){}
        return null;
    }

    function _mount(){
        // LỖI CŨ: hàm này bỏ qua hoàn toàn mountEl / floatPos / anchor đã tính ở trên,
        // luôn nhét nút vào footer tự dò. Nên 4 kiểu đặt vị trí ghi trong chú thích
        // (data-target, #sitetop-widget, data-position, ngay sau thẻ script) đều VÔ TÁC
        // DỤNG — khách dán mã ở đâu nút cũng rơi xuống cuối trang.

        // 1. Chỉ định rõ ràng: data-target="#..." hoặc <div id="sitetop-widget">
        if(mountEl){ mountEl.appendChild(w); return; }

        // 2. data-position: nổi cố định ở góc màn hình
        if(floatPos){
            var m={'bottom-right':'bottom:18px;right:18px','bottom-left':'bottom:18px;left:18px',
                   'top-right':'top:18px;right:18px','top-left':'top:18px;left:18px'}[floatPos];
            if(m){ w.style.cssText+=';position:fixed;width:auto;margin:0;'+m+';';
                   document.body.appendChild(w); return; }
        }

        // 3. data-inline: ép nút mọc ĐÚNG chỗ dán thẻ <script>, không kéo xuống footer.
        //    Đây là cách để khách "cài đâu nằm đấy" mà không phải thêm div hay data-target.
        if(inlineHere&&anchor&&anchor.parentNode&&!/^(head|html)$/i.test(anchor.parentNode.tagName)){
            anchor.parentNode.insertBefore(w,anchor.nextSibling); return;
        }

        // 4. MẶC ĐỊNH: mã nhúng trần <script src=".../top.js"></script> → vào trong FOOTER
        //    của trang đích. Đây là hành vi mong muốn: khách dán mã ở đâu cũng không phải
        //    bận tâm, nút luôn nằm cuối trang và user phải cuộn xuống mới thấy.
        var f=_findFooter();
        if(f){ (_bgHost(f)||f).appendChild(w); return; }

        // 5. Không tìm được footer → vẫn đặt ngay sau thẻ <script>.
        //    Bỏ qua nếu thẻ nằm trong <head> (không render được) hoặc đã bị gỡ khỏi DOM.
        if(anchor&&anchor.parentNode&&!/^(head|html)$/i.test(anchor.parentNode.tagName)){
            anchor.parentNode.insertBefore(w,anchor.nextSibling); return;
        }

        // 6. Bí lắm mới rơi về cuối body
        document.body.appendChild(w);
    }
    var ov=document.createElement('div');
    ov.id='tn-ov';
    ov.innerHTML='<div id="tn-pop"><div id="tn-pop-ic"></div><p id="tn-pop-msg"></p><p id="tn-pop-sub"></p><span id="tn-pop-timer">Thời gian còn lại <b>--</b>s</span></div>';
    if(document.body)document.body.appendChild(ov);

    if(document.body){
        _mount(); _xaoChoNut();
    }else{
        document.addEventListener('DOMContentLoaded',function(){ _mount(); _xaoChoNut(); });
    }
}

/* Trục NGANG: dịch nút sang trái/phải ngẫu nhiên trong khung, mỗi lần tải trang một chỗ.
   - Biên tính theo bề rộng THẬT của nút lúc đó (nút tròn 50px) nên toả rộng gần hết
     chiều ngang footer, không bó hẹp.
   - position:relative nên nút KHÔNG rời khỏi luồng: mọi thứ khác giữ nguyên chỗ cũ.
   - Nhớ độ lệch gốc vào _lechNgang rồi KẸP lại mỗi khi bề rộng nút đổi (nở thành pill lúc
     hiện mã) hoặc khi xoay/đổi cỡ màn hình -> pill vẫn nằm trọn trong khung, không bị cắt.
   - Khung quá hẹp thì để nút ở giữa như cũ.
   - KHÔNG đổi kích thước, màu, nội dung hay hành vi bấm của nút. */
function _bienNgang(khung,nut){
    var rong=khung.clientWidth||khung.offsetWidth||0;
    var rn=nut.offsetWidth||46;
    /* Chừa mép mỗi bên: 7% bề ngang, nhưng không dưới 24px. Thụt vào chừng này thì nút
       không đè lên mấy thứ trang khách hay để ở góc footer (logo, nút chat, back-to-top)
       — trên cả PC lẫn mobile. Sàn 24px là để màn hẹp cũng không dí sát mép. */
    var chua = Math.max( 24, Math.round( rong * 0.07 ) );
    return Math.floor((rong-rn)/2)-chua;
}
/* Dải ngang mà các nút NỔI của trang khách đang chiếm (Zalo, gọi điện, back-to-top,
   nút chat...). Chúng gần như luôn là position fixed/sticky và cỡ nhỏ. Trả danh sách
   [trái, phải] để chọn chỗ cho nút Code khỏi đè lên. Bỏ qua khối to (rộng > 260 hoặc
   cao > 400) vì đó là header/sidebar chứ không phải nút. */
function _daiNutNoi(){
    var ds=[];
    try{
        var all=document.body?document.body.getElementsByTagName('*'):[];
        var n=Math.min(all.length,2000);
        for(var i=0;i<n;i++){
            var e=all[i];
            if(!e||e.id==='tn-w'||e.id==='tn-btn')continue;
            try{ if(e.closest&&e.closest('#tn-w'))continue; }catch(_e){}
            var cs=window.getComputedStyle(e);
            if(!cs)continue;
            if(cs.position!=='fixed'&&cs.position!=='sticky')continue;
            if(cs.display==='none'||cs.visibility==='hidden'||parseFloat(cs.opacity||'1')===0)continue;
            var r=e.getBoundingClientRect();
            if(r.width<=0||r.height<=0)continue;
            if(r.width>260||r.height>400)continue;
            ds.push([r.left,r.right]);
        }
    }catch(e){}
    return ds;
}
function _xaoChoNut(){
    var chay=function(){
        try{
            if(!_xaoDuoc)return;                    // khách chỉ định chỗ -> đứng yên
            var khung=document.getElementById('tn-w'), nut=document.getElementById('tn-btn');
            if(!khung||!nut)return;
            var bien=_bienNgang(khung,nut);
            if(!(bien>0))return;                // hẹp thật -> giữ giữa, khỏi cắt
            /* Mỗi lần tải bốc 1 trong 5 chỗ đứng cố định — khác nhau rõ ràng, dễ nhận ra:
               trái hẳn / lệch trái nhẹ / giữa / lệch phải nhẹ / phải hẳn.
               Trộn thứ tự rồi lấy chỗ ĐẦU TIÊN không đè lên nút nổi nào của trang khách
               (Zalo, gọi điện, back-to-top...). Chỗ nào cũng vướng thì đứng giữa. */
            var _mocs=[-1,-0.45,0,0.45,1];
            for(var _i=_mocs.length-1;_i>0;_i--){                      // trộn Fisher-Yates
                var _j=Math.floor(Math.random()*(_i+1)), _t=_mocs[_i]; _mocs[_i]=_mocs[_j]; _mocs[_j]=_t;
            }
            var _dai=_daiNutNoi();
            var _rk=khung.getBoundingClientRect(), _giua=_rk.left+_rk.width/2;
            var _rn=nut.offsetWidth||46, _chon=0;
            for(var _k=0;_k<_mocs.length;_k++){
                var _x=Math.round(_mocs[_k]*bien);
                var _l=_giua+_x-_rn/2-6, _r=_giua+_x+_rn/2+6;          // chừa 6px đệm hai bên
                var _vuong=false;
                for(var _m=0;_m<_dai.length;_m++){
                    if(!(_r<_dai[_m][0]||_l>_dai[_m][1])){_vuong=true;break;}
                }
                if(!_vuong){_chon=_x;break;}
            }
            _lechNgang=_chon;
            nut.style.position='relative';
            nut.style.left=_lechNgang+'px';
        }catch(e){}
    };
    /* Gọi ở NHIỀU mốc, không chỉ một lần trong requestAnimationFrame. Đo thực tế: có lần
       tải khung #tn-w chưa có bề ngang tại thời điểm rAF (và cả sau 2 giây thử lại), nên
       việc xáo im lặng bị bỏ — nút trông như đứng yên. Mốc nào chạy được trước thì đặt
       _lechNgang, các mốc sau thấy đã đặt thì tự bỏ qua. */
    var thu=function(){ if(_lechNgang===null) chay(); };
    if(window.requestAnimationFrame)requestAnimationFrame(thu); else setTimeout(thu,60);
    setTimeout(thu,300); setTimeout(thu,1000); setTimeout(thu,2500);
    if(document.readyState!=='complete') window.addEventListener('load',thu);
}
/* Kẹp độ lệch vào biên HIỆN TẠI — gọi khi nút nở thành pill hoặc màn hình đổi cỡ. */
function _kepChoNut(){
    try{
        var khung=document.getElementById('tn-w'), nut=document.getElementById('tn-btn');
        if(!khung||!nut||_lechNgang===null)return;
        var bien=_bienNgang(khung,nut);
        if(!(bien>0)){nut.style.left='0px';return;}
        nut.style.left=Math.max(-bien,Math.min(bien,_lechNgang))+'px';
    }catch(e){}
}
var _hkTimer=null;
window.addEventListener('resize',function(){
    if(_hkTimer)clearTimeout(_hkTimer);
    _hkTimer=setTimeout(_kepChoNut,150);
});


// ================================================================
// COUNTDOWN (with visibility + mouse activity checks)
// ================================================================
var _cdPaused=false;
var _lastMouseMove=0;
var _mouseIdleLimit=30000; // 30 giây không di chuyển chuột → dừng countdown (nới từ 20s: đồng bộ "gọn lại" — user đọc trang đích lâu không bị ngắt sớm)
var _mouseCheckTimer=null;
var _visListenerAdded=false;
// Đo tốc độ cuộn — thứ DUY NHẤT còn lại của máy đọc-cuộn cũ. Không còn dùng để chặn đếm,
// chỉ để kịch bản hành vi biết user đang lướt quá nhanh mà nhắc "chậm lại".
var _tooFastUntil=0,_fastDist=99999,_rWin=[],_readListenerAdded=false;
function _vh(){ return window.innerHeight||document.documentElement.clientHeight||600; }
function _scrollY(){ return window.pageYOffset||document.documentElement.scrollTop||0; }
// Vị trí cuộn lần trước, để biết lần này user cuộn LÊN hay XUỐNG. Chốt đầu tiên chỉ
// đòi "có cuộn lên", không đòi tới đúng vị trí 1/3 trang nữa.
var _prevScrollY=0;
function _scrollPct(){ var h=Math.max(document.documentElement.scrollHeight||0,(document.body||{}).scrollHeight||0)-_vh(); return h<=0?1:Math.min(1,_scrollY()/h); }
function _onReadScroll(){
    if(!state.countdownStarted||state.codeReady)return;
    var now=Date.now(),y=_scrollY();
    _rWin.push({t:now,y:y}); while(_rWin.length&&now-_rWin[0].t>2000)_rWin.shift();
    var dist=0; for(var i=1;i<_rWin.length;i++)dist+=Math.abs(_rWin[i].y-_rWin[i-1].y);
    if(dist>_fastDist){ _tooFastUntil=now+1600; }
}

function _onVisChange(){
    if(document.hidden){
        _pauseCountdown('tab_hidden');
    }else{
        _lastMouseMove=_mocGio();
        _resumeCountdown();
    }
}
/* CHẶN TOOL TỰ CUỘN / TỰ CHẠM (24/10/2026, chủ site gửi video tool "hỗ trợ sitetop" tự lướt qua các chốt hành vi).
   Trình duyệt đánh dấu e.isTrusted=true CHỈ cho thao tác thật của người (ngón tay, con lăn, chuột, phím); cuộn bằng
   script (scrollBy/scrollTo) không sinh sự kiện chạm/lăn thật nào, sự kiện giả dispatchEvent thì isTrusted=false.
   Chốt cuộn chỉ tính khi có thao tác thật trong 3 giây gần nhất (đủ cho quán tính vuốt sau khi nhấc tay). */
/* CHỐNG GIẢ LẬP TRONG TRANG (14/11/2026). Tool "SiteTop Bypass" (userscript chạy bằng Stay trên
   Safari) chạy NGAY TRONG trang đích: ghi đè document.referrer thành google.com để qua chốt
   "đến từ Google", gọi thẳng hàm bấm nút widget bằng script, và gắn bảng điều khiển của nó vào
   trang. Widget báo máy chủ qua tham số gt (bit): 1 = referrer bị ghi đè, 2 = có bảng công cụ.
   Máy chủ CHỈ chặn bit 2 (sitetop_gialap_muc); bit 1 bật nhầm trên web Kubet nên chỉ ghi vết.
   Chốt "nút chỉ chạy bằng cú bấm thật" đã gỡ cùng ngày theo ý chủ site: không được ảnh hưởng
   tới user không dùng tool. */
function _tnRefGhiDe(){
    try{
        // Bình thường 'referrer' CHỈ nằm ở Document.prototype với getter gốc của trình duyệt.
        for(var o=document;o;o=Object.getPrototypeOf(o)){
            var d=Object.getOwnPropertyDescriptor(o,'referrer');
            if(!d) continue;
            if(o!==Document.prototype||typeof d.get!=='function') return true;
            return !/\{\s*\[native code\]\s*\}/.test(Function.prototype.toString.call(d.get));
        }
    }catch(e){}
    return false;
}
function _tnCoBangCongCu(){
    var re=/SiteTop\s*Bypass|robuxvien/i;
    try{
        if(re.test(document.documentElement.textContent||'')) return true;
        var a=document.querySelectorAll('*');
        for(var i=0;i<a.length&&i<20000;i++){ var s=a[i].shadowRoot; if(s&&re.test(s.textContent||'')) return true; }
    }catch(e){}
    return false;
}
function _tnGiaLap(){ return (_tnRefGhiDe()?1:0)|(_tnCoBangCongCu()?2:0); }
var _tnThatLuc=-1e9, _tnGiaLuc=-1e9;
function _tnBaoThat(e){ if(e&&e.isTrusted) _tnThatLuc=_mocGio(); }
function _tnCoThat(){ return (_mocGio()-_tnThatLuc)<3000; }
['touchstart','touchmove','touchend','wheel','mousedown','pointerdown','keydown'].forEach(function(t){
    try{ document.addEventListener(t,_tnBaoThat,{capture:true,passive:true}); }catch(e){}
});
try{ document.addEventListener('scroll',function(){ if(!_tnCoThat()) _tnGiaLuc=_mocGio(); },{capture:true,passive:true}); }catch(e){}
function _onMouseMove(e){
    // Hoạt động "không bỏ máy" chỉ tính thao tác thật; scroll thì phải có thao tác thật đi kèm.
    if(e && (e.isTrusted===false || (e.type==='scroll' && !_tnCoThat()))) return;
    _lastMouseMove=_mocGio();
    if(_cdPaused)_resumeCountdown();
}
function _checkMouseIdle(){
    /* Camp không yêu cầu chuyển động: KHÔNG được dừng đồng hồ vì user ngồi yên — dừng là
       đồng hồ không bao giờ về 0, user không bao giờ có mã, tức phá đúng thứ cờ này hứa. */
    if(state.khongCD)return;
    if(!state.countdownStarted||_cdPaused||state.remaining<=0)return;
    if(_mocGio()-_lastMouseMove>_mouseIdleLimit){
        _pauseCountdown('mouse_idle');
    }
}
function _pauseCountdown(reason){
    /* 02/12/2026: chỉ đồng hồ BƯỚC 1 ĐÃ CHẠY mới có gì để dừng. Trước đây trang bước 2 (hoặc bước 1 chưa bấm)
       ẩn tab là _cdPaused bật, hiện lại là _resumeCountdown dựng đồng hồ bước 1 với số mặc định (70) và ghi
       đè lên số 15 giây của bước 2 — chủ site thấy "click link nội bộ lại đếm 70". */
    if(state.step2Mode||!state.countdownStarted)return;
    if(_cdPaused)return;
    _cdPaused=true;
    if(timers.countdown){clearInterval(timers.countdown);timers.countdown=null;}
    if(reason==='behavior')return;   // popup chốt đã tự hiện, không chồng thêm
    // Mọi hướng dẫn đi qua MỘT kênh duy nhất là popup giữa màn hình (bỏ toast cũ).
    if(reason==='tab_hidden')return; // tab bị ẩn thì popup cũng không ai thấy
    _bhShowIdle();
}
function _resumeCountdown(){
    if(state.step2Mode||!state.countdownStarted)return;   // 02/12/2026: xem _pauseCountdown
    if(_bh.gate)return;              // đang chờ user qua chốt → chỉ _bhPass mới được resume
    if(!_cdPaused||state.remaining<=0)return;
    if(_bh.idle){_bh.idle=false;_bhHide();}
    _cdPaused=false;
    _startCountdownInterval();
    updateCountdownUI();
}
/* ================= CHỐNG TUA ĐỒNG HỒ BẰNG CONSOLE (27/09/2026) =================
   Có script đang lan trên mạng, dán vào console là ghi đè window.Date + setTimeout +
   setInterval để nhân tốc độ lên 50 lần. Mọi bộ đếm theo NHỊP (mỗi tick trừ 1 giây) vì
   thế chạy vèo: 70 giây đốt xong trong hơn một giây.

   performance.now() là đồng hồ đơn điệu của trình duyệt, KHÔNG đi qua Date và không bị
   script đó đụng tới. Nên ở đây chỉ trừ giây khi đời thật đã trôi đủ ~1 giây; nhịp tới
   sớm bị bỏ qua. Đồng hồ tua bao nhiêu cũng vô nghĩa — mà vẫn không phiền người dùng
   thật, vì setInterval của trình duyệt không bao giờ bắn SỚM hơn hạn.
   Trình duyệt cổ không có performance.now() thì giữ nguyên cách cũ (hỏng về phía an
   toàn cho người thật, đằng nào server vẫn đếm giờ bằng đồng hồ của nó). */
var _cdMocThat=null, _cdNo=0, _cdTuaDem=0, _bhMocThat=null, _bhNo=0, _dhBao=false;
/* ĐỒNG HỒ THẬT — LẤY TỪ PROTOTYPE, KHÔNG LẤY TỪ OBJECT (28/09/2026).
   Script tua đời 3 vá performance.now bằng:
       Object.defineProperty(performance, 'now', { value: ... })
   tức chỉ đặt thuộc tính RIÊNG trên object `performance`; `Performance.prototype.now` vẫn là
   hàm gốc của trình duyệt. Gọi qua prototype là lấy được giờ thật, dù object đã bị vá.
   Dự phòng thứ hai: document.timeline.currentTime (đồng hồ của Animation API) — script đó
   cũng không đụng tới. Không có cả hai thì đành dùng performance.now như cũ, hỏng về phía an
   toàn cho người thật (đằng nào máy chủ vẫn đếm giờ bằng đồng hồ của nó). */
function _dongHoThat(){
    try{
        if(window.Performance && Performance.prototype && typeof Performance.prototype.now==='function')
            return Performance.prototype.now.call(window.performance);
    }catch(e){}
    try{
        if(document.timeline && typeof document.timeline.currentTime==='number')
            return document.timeline.currentTime;
    }catch(e){}
    return (window.performance && typeof window.performance.now==='function')
        ? window.performance.now() : null;
}
/* Bắt quả tang: đồng hồ ĐÃ BỊ VÁ (performance.now trên object) chạy nhanh hơn đồng hồ gốc
   (trên prototype). Hai thứ này của một trình duyệt bình thường luôn bằng nhau. Lệch quá
   1,5 giây là có người chèn tay vào giữa — báo server một lần. */
function _dhSoiVa(){
    if(_dhBao) return;
    var goc=null, va=null;
    try{ goc = Performance.prototype.now.call(window.performance); }catch(e){ return; }
    try{ va  = window.performance.now(); }catch(e){ return; }
    if(goc===null||va===null) return;
    if(Math.abs(va-goc) > 1500){
        _dhBao=true; state.tuaGio=1;
        _tuaGioBaoServer();
    }
}
/* BAO NHIÊU GIÂY ĐỜI THẬT ĐÃ TRÔI kể từ lần gọi trước — cộng dồn cả phần lẻ.
   Vì sao không dùng ngưỡng "nhịp cách nhau >= X ms" như bản đầu: với script tua 50x, nhịp
   tới mỗi 20ms nên mỗi lần trừ giây phải đợi đủ ngưỡng, thành ra 70 giây đếm ngược chạy hết
   trong 67 giây thật — vẫn hụt 3 giây. Cộng dồn thì KHÔNG hụt giây nào: đúng 70 giây đời
   thật mới hết 70 giây đếm ngược, dù nhịp có dồn dập tới đâu.
   Với người dùng thật (nhịp 1000ms) thì mỗi nhịp trả về đúng 1 — y như cũ, không đổi gì.
   Trần 3 giây mỗi nhịp để máy treo lâu rồi tỉnh lại không làm đồng hồ nhảy một phát quá xa.
   Không có đồng hồ thật (trình duyệt quá cũ) thì trả 1 — giữ nếp cũ, hỏng về phía an toàn. */
/* Mốc thời gian dùng cho chốt "bỏ máy". PHẢI là đồng hồ thật: script tua làm Date.now()
   nhảy vọt, khiến widget tưởng user bỏ máy rồi tự TẠM DỪNG đồng hồ — thử trên Chrome thật
   28/09 thấy đúng thế, countdown đứng im ở 61 suốt 20 giây và lớp soi tua cũng không chạy
   được vì nó nằm trong vòng đếm đã dừng. */
function _mocGio(){
    var t=_dongHoThat();
    return t===null ? Date.now() : t;
}
function _giayThat(oMoc){
    var t=_dongHoThat();
    if(t===null)return 1;
    if(oMoc==='cd'){
        if(_cdMocThat===null){ _cdMocThat=t; return 1; }
        _cdNo += (t-_cdMocThat); _cdMocThat=t;
        var n=0; while(_cdNo>=1000 && n<3){ _cdNo-=1000; n++; }
        return n;
    }
    if(_bhMocThat===null){ _bhMocThat=t; return 1; }
    _bhNo += (t-_bhMocThat); _bhMocThat=t;
    var m=0; while(_bhNo>=1000 && m<3){ _bhNo-=1000; m++; }
    return m;
}
/* Nhịp tới sớm là chuyện trình duyệt thật KHÔNG làm được — chỉ có đồng hồ bị ghi đè mới
   tạo ra. Đếm đủ nhiều thì báo server một lần để bên đó ghi nhận và không trả thưởng. */
function _tuaGioGhiNhan(){
    _cdTuaDem++;
    /* 5 nhịp là đủ chắc: trình duyệt KHÔNG bao giờ bắn setInterval sớm hơn hạn, nên một nhịp
       tới sớm đã là bất thường. Để 25 như bản đầu thì với script tua 50x vẫn bắt trong nửa
       giây, nhưng hạ xuống 5 thì bắt trong 1/10 giây — kẻ gian chưa kịp thấy đồng hồ nhảy.
       Báo đúng MỘT lần, khỏi dội cổng. */
    if(_cdTuaDem!==5)return;
    state.tuaGio=1;
    _tuaGioBaoServer();
}
/* Báo qua HAI đường: ajax thường, và sendBeacon (trình duyệt tự gửi, không qua fetch/XHR
   nên script chặn mạng kiểu thông thường không cắt được). */
function _tuaGioBaoServer(){
    try{ reportBehavior(); }catch(e){}
    try{
        if(navigator.sendBeacon && state.sessionId){
            var fd=new FormData();
            fd.append('action','sitetop_report_behavior');
            fd.append('session_id',state.sessionId);
            fd.append('tua_gio','1');
            navigator.sendBeacon(C.api+'/wp-admin/admin-ajax.php', fd);
        }
    }catch(e){}
}
function _startCountdownInterval(){
    if(timers.countdown)clearInterval(timers.countdown);
    _cdMocThat=_dongHoThat();
    timers.countdown=setInterval(function(){
        if(document.hidden){_pauseCountdown('tab_hidden');return;}
        _dhSoiVa();
        var _cdGiay=_giayThat('cd');
        if(_cdGiay<=0){_tuaGioGhiNhan();return;}   // nhịp tới khi đời thật chưa nhích đủ 1 giây
        var _now=Date.now();
        // Cổng đọc-cuộn cũ đã bỏ: nó bắt cuộn xuống liên tục nên mâu thuẫn với chốt hành vi
        // (chốt bảo lên đầu trang, cổng cũ lại nhắc kéo xuống). Việc ép tương tác thật giờ do
        // 5 chốt đảm nhiệm. Ở đây chỉ giữ chống-bỏ-máy: không đụng gì quá lâu → tạm dừng.
        // 02/12/2026: camp "Không yêu cầu chuyển động" — còn ở trên trang là đồng hồ cứ chạy dù ngồi yên (rời trang/ẩn tab vẫn dừng).
        if(!state.khongCD&&_mocGio()-_lastMouseMove>_mouseIdleLimit){_pauseCountdown('mouse_idle');return;}
        state.remaining -= _cdGiay;
        updateCountdownUI();
        _bhTick();
        // 4 giây cuối là khoảng ĐUÔI cố ý chừa ra sau chặng cuối (budget = remaining-4),
        // không chốt nào chạy nên màn hình trống. Nhắc user xuống đáy trang cho kịp
        // thấy nút lấy mã, thay vì để họ đứng nhìn đồng hồ chạy hết.
        if(!_bh.finalShown&&state.remaining<=4&&state.remaining>1&&!state.codeReady){
            _bh.finalShown=true;
            _bh.firstDone=false;   // ép hiện thẻ đầy đủ, không rút về chip mini
            _bhShow('Lướt xuống cuối để lấy mã','',false,false,'bottom');
        }
        // Còn 1 giây thì dọn thẻ nổi trước, để bước 2 hiện ra trên màn hình sạch.
        if(state.remaining<=1)_bhForceHide();
        if(state.remaining<=0){
            clearInterval(timers.countdown);timers.countdown=null;
            if(_mouseCheckTimer){clearInterval(_mouseCheckTimer);_mouseCheckTimer=null;}
            if(state.trafficType==='2step'&&!state.step2Done){
                showStep2Guide();
            }else{
                getCode();
            }
        }
    },1000);
}
// ================================================================
// KỊCH BẢN HÀNH VI (các chốt tương tác rải dọc countdown)
// Mục tiêu: phiên không thể chạy trôi tự động — mỗi chốt bắt user thao tác thật
// (chạm màn hình / lên đầu trang / xuống cuối trang) mới cho đếm tiếp.
// Countdown vẫn là NGUỒN SỰ THẬT cấp mã; chốt chỉ pause/resume nó, không tự cấp mã.
// Mọi delay random trong khoảng min–max để nhịp không đều đặn như máy.
// ================================================================
var _bhResume=0;   // chặng TUYỆT ĐỐI cần vào lại sau khi chuyển URL
var _bh={on:false,i:-1,left:0,gate:null,finalShown:false,stages:[],warnUntil:0,idle:false,firstDone:false,pre:null,satisfied:false};
function _bhRnd(a,b){ return a+Math.floor(Math.random()*(b-a+1)); }
function _bhMinTotal(){ var t=0; for(var i=0;i<_bh.stages.length;i++)t+=_bh.stages[i].dur; return t; }
function _bhInit(){
    /* CAMP KHÔNG YÊU CẦU CHUYỂN ĐỘNG: không dựng chặng nào cả. _bh.on=false nên _bhTick()
       thoát ngay, không chặng nào đóng chốt, đồng hồ chạy một mạch hết onsite của camp rồi
       xin mã đúng như luồng cũ. */
    if(state.khongCD){ _bh.on=false; _bh.stages=[]; _bh.gate=null; _bh.i=-1; _bhForceHide(); return; }
    // Nhịp CHUẨN của kịch bản (tổng trung bình 60s). Delay thật sẽ được giãn/co theo
    // onsite của chiến dịch bên dưới, nên bảng này chỉ đóng vai trò TỶ LỆ giữa các chặng.
    var base=[
        // lead = số giây báo trước khi chốt đóng. Không khai thì mặc định 3.
        {min:5, max:8,  gate:'third',  msg:'Lướt trang lên để tiếp tục',    sub:'Chỉ cần cuộn trang lên một chút.'},
        {min:8, max:10, gate:'tap',    msg:'Chạm vào màn hình để tiếp tục', sub:'Giữ nhịp tự nhiên, không thao tác quá nhanh.'},
        {min:6, max:8,  gate:'third',  msg:'Lướt trang lên để tiếp tục',    sub:'Cuộn trang lên thêm một chút nữa.'},
        {min:8, max:10, gate:'top',    msg:'Lướt lên đầu trang',            sub:'Lên tới đầu trang là đếm tiếp ngay.', lead:5},
        {min:5, max:8,  gate:'half',   msg:'Lướt trang xuống để tiếp tục',  sub:'Chỉ cần cuộn trang xuống một chút.'},
        {min:8, max:10, gate:'tap',    msg:'Chạm vào màn hình để tiếp tục', sub:'Chạm bất kỳ đâu trên trang để đếm tiếp.'},
        {min:6, max:8,  gate:'half',   msg:'Lướt trang xuống để tiếp tục',  sub:'Cuộn trang xuống thêm một chút nữa.'},
        {min:10,max:15, gate:'bottom', msg:'Cuộn xuống cuối trang',         sub:'Mã sẽ hiện ngay khi bạn xuống tới cuối trang.'}
    ];
    /* KHÔI PHỤC TIẾN ĐỘ THAO TÁC SAU KHI CHUYỂN URL NỘI BỘ.
       _bh vốn là object thuần trong bộ nhớ nên tải lại trang là mất sạch: user đã
       lướt/chạm xong chặng 1-2-3 ở trang A, sang trang B phải làm lại từ chặng 1.
       Lưu chặng đang dở vào localStorage — cùng origin nên đi theo được trong site —
       rồi dựng danh sách chặng TỪ ĐÓ TRỞ ĐI, phần đã xong không lặp lại.

       Hai chốt chống lợi dụng: phải CÙNG phiên nhiệm vụ, và tiến độ phải còn mới
       trong 2 phút. Nhiệm vụ khác hoặc phiên cũ không kế thừa được gì. */
    _bhResume = 0;
    try{
        var _bhSaved = JSON.parse(localStorage.getItem('tn_bh')||'null');
        if(_bhSaved && _bhSaved.s === state.sessionId
           && (Date.now()-_bhSaved.t) < 120000 && _bhSaved.i > 0){
            _bhResume = Math.min(_bhSaved.i, base.length-1);
        }
    }catch(e){}
    if(_bhResume>0) base = base.slice(_bhResume);

    // Phân bổ theo onsite của chiến dịch (70–150s). Bốc ngẫu nhiên TRƯỚC rồi chuẩn hoá cho
    // tổng khớp ĐÚNG ngân sách — nếu chỉ nhân hệ số theo trung bình thì nhánh max vẫn vượt
    // onsite, chặng cuối chưa xong mã đã hiện. Chừa 4s đuôi để user kịp xuống tới đáy.
    var raw=base.map(function(st){ return _bhRnd(st.min,st.max); });
    var sum=0; for(var _i=0;_i<raw.length;_i++) sum+=raw[_i];
    var budget=Math.max(0,state.remaining-4);
    var k=sum>0 ? budget/sum : 1;
    var acc=0;
    _bh.stages=base.map(function(st,idx){
        // Sàn thời lượng phải LỚN HƠN độ trễ báo trước, không thì chặng vừa bắt đầu
        // đã bung luôn thông báo "Sắp tới", user không kịp phản ứng.
        var lead=st.lead||3;
        var d=Math.max(lead+1,Math.round(raw[idx]*k));
        acc+=d;
        return { gate:st.gate, msg:st.msg, sub:st.sub, dur:d, lead:lead };
    });
    // Bù sai số làm tròn vào chặng cuối → tổng đúng bằng ngân sách.
    if(_bh.stages.length){
        var last=_bh.stages[_bh.stages.length-1];
        last.dur=Math.max(4,last.dur+(budget-acc));
    }
    // Lưới an toàn: ngân sách vẫn không đủ cho mọi chặng (gói lạ, quá ngắn) → cắt bớt chặng cuối.
    while(_bh.stages.length>1 && _bhMinTotal()>state.remaining) _bh.stages.pop();
    _bh.finalShown=false;
    _bh.on=_bh.stages.length>0; _bh.i=-1; _bh.gate=null; _bh.warnUntil=0; _bh.firstDone=false; _bh.pre=null; _bh.satisfied=false;
    if(!_bhListenerAdded){
        _bhListenerAdded=true;
        document.addEventListener('touchstart',_bhOnAct,{passive:true});
        document.addEventListener('mousedown',_bhOnAct,{passive:true});
        document.addEventListener('scroll',_bhOnScroll,{passive:true});
    }
    if(_bh.on)_bhNext();

    /* VÀO LẠI GIỮA CHỪNG THÌ BUNG BẢNG NGAY.
       Mỗi chặng có một quãng chờ im lặng rồi mới hiện yêu cầu. Với người mới vào
       trang thì hợp lý — họ cần thời gian đọc. Nhưng user vừa CHUYỂN URL đang làm
       dở mà phải ngồi nhìn màn hình trống thêm cả chục giây thì tưởng hỏng.
       Rút quãng chờ của chặng đầu về đúng độ trễ báo trước, và hiện bảng luôn chứ
       không đợi nhịp đồng hồ kế tiếp. Các chặng sau giữ nhịp bình thường. */
    if(_bhResume>0 && _bh.on && _bh.stages[_bh.i]){
        _bh.left = _bh.stages[_bh.i].lead || 3;
        _bhPreArm();
    }
}
var _bhListenerAdded=false;
function _bhNext(){
    _bh.pre=null; _bh.satisfied=false;
    _bh.i++;
    if(_bh.i>=_bh.stages.length){ _bh.on=false; _bhHide();
        try{ localStorage.removeItem('tn_bh'); }catch(e){}   // xong hết, khỏi để rác
        return; }   // _bhHide sẽ rút về chip đồng hồ
    _bh.left=_bh.stages[_bh.i].dur;
    /* Ghi chặng TUYỆT ĐỐI đang vào, để lỡ chuyển URL thì vào lại đúng đây. */
    try{ localStorage.setItem('tn_bh', JSON.stringify({s:state.sessionId,i:_bhResume+_bh.i,t:Date.now()})); }catch(e){}
}
// Gọi mỗi khi countdown TIÊU THỤ 1 giây thật → chốt cũng pause/resume theo countdown.
function _bhTick(){
    if(!_bh.on||_bh.gate)return;
    var st=_bh.stages[_bh.i];
    if(_bh.left>0){
        _bh.left--;
        // Độ trễ báo trước lấy theo từng chặng (st.lead), không còn cố định 3 giây.
        if(st&&_bh.left<=(st.lead||3)&&!_bh.pre) _bhPreArm();
        return;
    }
    if(!st)return;
    // Đã làm đúng thao tác ngay trong 3 giây báo trước → đi tiếp, KHÔNG dừng đồng hồ.
    if(_bh.satisfied){ _bhHide(); _bhNext(); return; }
    _bh.gate=st.gate;
    _bhShow(st.msg,st.sub,false);
    _pauseCountdown('behavior');
    // Đã đứng sẵn ở vị trí yêu cầu → không có sự kiện cuộn nào phát ra, sẽ kẹt.
    // Cho qua sau 1.5s để user kịp đọc thông báo.
    if(st.gate==='third'||st.gate==='top'||st.gate==='half'||st.gate==='bottom'){
        // 'third' giờ đòi CÓ CUỘN LÊN chứ không đòi vị trí. Nếu user đã ở sát đầu trang
        // thì không còn chỗ để cuộn lên → sẽ kẹt vĩnh viễn. Coi như đã đạt, cho qua.
        var _ok=function(){ return st.gate==='third' ? _scrollY()<=5
                                 : st.gate==='top'   ? _scrollY()<=120
                                 : st.gate==='half'  ? _scrollPct()>=0.99
                                 : _scrollPct()>=0.92; };
        if(_ok()) setTimeout(function(){ if(_bh.gate===st.gate&&_ok()&&(_mocGio()-_tnGiaLuc)>10000) _bhPass(); },1500);
    }
}
// Báo trước 3 giây: hiện thông báo nhưng KHÔNG dừng đồng hồ. Làm đúng trong 3 giây này
// thì qua chặng êm; lơ là để hết 3 giây thì chốt mới mở và đồng hồ mới đứng.
function _bhPreArm(){
    var st=_bh.stages[_bh.i]; if(!st)return;
    _bh.pre = st.gate;
    var m = st.gate==='third'  ? 'Sắp tới: lướt trang lên'
          : st.gate==='top'    ? 'Sắp tới: lướt lên đầu trang'
          : st.gate==='half'   ? 'Sắp tới: lướt trang xuống'
          : st.gate==='bottom' ? 'Sắp tới: cuộn xuống cuối trang'
          : 'Sắp tới: chạm vào màn hình';
    _bhShow(m,'',false,false,st.gate);   // truyền chốt sắp tới để icon đúng hướng
}
function _bhEarly(){
    if(_bh.satisfied)return;
    _bh.satisfied=true;
    _bhShow('Đã ghi nhận','',false,true);   // true = không hiện icon
}
function _bhPass(){
    if(!_bh.gate)return;
    _bh.gate=null; _bh.firstDone=true; _bhHide(); _bhNext();
    _lastMouseMove=_mocGio();
    _resumeCountdown();
}
function _bhOnAct(e){
    if(!e||!e.isTrusted) return;   // chạm giả bằng script không tính
    if(_bh.pre==='tap'&&!_bh.gate){ _bhEarly(); return; }   // làm sớm trong 3 giây báo trước
    if(!_bh.gate)return;
    // Chốt 'top' và 'bottom' qua bằng CUỘN (xem _bhOnScroll), không cần chạm màn hình.
    if(_bh.gate==='tap'){ _bhPass(); return; }
}
function _bhOnScroll(){
    // Tính MỘT lần cho cả hàm — gọi nhiều lần sẽ làm hỏng mốc so sánh.
    var _y=_scrollY(), _up=_y<_prevScrollY-2, _down=_y>_prevScrollY+2;   // ngưỡng 2px chống rung/nảy
    _prevScrollY=_y;
    if(!_tnCoThat()) return;   // cuộn do script (tool tự lướt) → không qua chốt

    if(!_bh.gate){                                          // làm sớm trong 3 giây báo trước
        if(_bh.pre==='third'  && _up)                _bhEarly();
        if(_bh.pre==='top'    && _scrollY()<=120)    _bhEarly();
        if(_bh.pre==='half'   && _down)              _bhEarly();
        if(_bh.pre==='bottom' && _scrollPct()>=0.92) _bhEarly();
        return;
    }
    // Chốt 'top' xét TRƯỚC chốt chống lướt nhanh và không xét tốc độ: cuộn lên đầu
    // trang vốn là một cú vuốt nhanh, bắt 'lướt chậm' ở đây làm user kẹt dù đã làm
    // đúng yêu cầu. Tới nơi là qua ngay.
    if(_bh.gate==='top' && _scrollY()<=120){ _bhPass(); return; }
    if(Date.now()<_tooFastUntil){ _bhNagPop('Bạn lướt quá nhanh — chậm lại'); return; }
    if(_bh.gate==='third'  && _up)   _bhPass();                // chỉ cần CÓ cuộn lên
    if(_bh.gate==='half'   && _down) _bhPass();                // chỉ cần CÓ cuộn xuống
    if(_bh.gate==='bottom' && _scrollPct()>=0.92) _bhPass();
}
function _bhNagPop(msg){
    var n=Date.now(); if(n<_bh.warnUntil)return; _bh.warnUntil=n+2200;
    var p=document.getElementById('tn-pop'),m=document.getElementById('tn-pop-sub');
    if(!p||!m)return;
    var old=m.textContent; p.classList.add('warn'); m.textContent=msg;
    setTimeout(function(){ if(_bh.gate){ p.classList.remove('warn'); m.textContent=old; } },2000);
}
function _bhIcon(gate){
    if(gate==='top'||gate==='third') return '<svg class="tn-ar-up" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20V4"/><path d="M4 12l8-8 8 8"/></svg>';
    if(gate==='bottom'||gate==='half') return '<svg class="tn-ar-dn" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v16"/><path d="M20 12l-8 8-8-8"/></svg>';
    // Biểu tượng NHẤN: chấm đặc ở giữa, hai vòng sóng lan ra. Thay bàn tay 5 ngón cũ —
    // ở cỡ 26px bàn tay rối, khó nhận ra. Vòng tròn thì nhìn phát hiểu ngay là chạm vào.
    return '<svg class="tn-ic-tap" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
        + '<circle class="tn-rip tn-rip2" cx="12" cy="12" r="10"/>'
        + '<circle class="tn-rip" cx="12" cy="12" r="6.5"/>'
        + '<circle cx="12" cy="12" r="3.2" fill="currentColor" stroke="none"/></svg>';
}
function _bhShowIdle(){
    if(state.codeReady||state.remaining<=1)return;
    _bh.idle=true;
    if(_bh.firstDone){ _bhMini('Đã tạm dừng — chạm để tiếp tục',true); return; }
    var ov=document.getElementById('tn-ov'),p=document.getElementById('tn-pop'),ic=document.getElementById('tn-pop-ic');
    if(!ov||!p)return;
    if(ic){ic.style.display='';ic.innerHTML=_bhIcon('tap');}
    var m=document.getElementById('tn-pop-msg'); if(m)m.textContent='Đã tạm dừng đếm';
    var sb=document.getElementById('tn-pop-sub'); if(sb)sb.textContent='Chạm vào màn hình để tiếp tục.';
    p.classList.add('warn');
    ov.classList.remove('mini');
    _bhTimerUI();
    ov.classList.add('show');
}
function _bhShow(msg,sub,warn,noIcon,gate){
    // Đếm ngược đã xong hoặc mã đã hiện → không dựng thẻ nữa. _bhEarly() có thể bắn
    // muộn (user thoả chốt hành vi sau khi hết giờ) và sẽ nổi đè lên mã / khối bước 2.
    if(state.codeReady||state.remaining<=1)return;
    var ov=document.getElementById('tn-ov'),p=document.getElementById('tn-pop');
    if(!ov||!p)return;
    var ic=document.getElementById('tn-pop-ic');
    if(ic){
        // 'Đã ghi nhận' xác nhận việc ĐÃ xong — mũi tên chỉ hướng lúc này vô nghĩa. User
        // vừa làm xong mà vẫn thấy mũi tên nhún thì tưởng còn phải làm tiếp.
        ic.style.display=noIcon?'none':'';
        // gate truyền vào có ưu tiên: lúc BÁO TRƯỚC thì _bh.gate còn null (chốt chưa
        // đóng), lấy _bh.gate sẽ rơi vào nhánh mặc định và hiện nhầm icon chấm.
        if(!noIcon)ic.innerHTML=_bhIcon(gate||_bh.gate);
    }
    var m=document.getElementById('tn-pop-msg'); if(m)m.textContent=msg||'';
    var sb=document.getElementById('tn-pop-sub'); if(sb)sb.textContent=sub||'';
    p.classList.toggle('warn',!!warn);
    // Chỉ LẦN ĐẦU mới bung popup to + overlay để giải thích; từ lần 2 dùng chip mini
    // (không overlay, không chặn thao tác, không cần tắt).
    ov.classList.toggle('mini',_bh.firstDone);
    _bhTimerUI();
    ov.classList.add('show');
    _bh.firstDone=true;   // từ thông báo thứ 2 trở đi dùng thẻ mini
}
// Chip mini: giữ NGUYÊN trên màn hình suốt phiên. Không truyền msg → chỉ còn đồng hồ.
function _bhMini(msg,warn){
    var ov=document.getElementById('tn-ov'),p=document.getElementById('tn-pop');
    // remaining<=1: chặn mọi đường hiện lại chip ở giây cuối, dù _bhHide có gọi tới.
    if(!ov||!p||state.codeReady||state.remaining<=1)return;
    // Chip đếm giây: bỏ icon đồng hồ — vòng số bên dưới đã nói rõ đang đếm.
    var ic=document.getElementById('tn-pop-ic'); if(ic){ic.style.display='none';ic.innerHTML='';}
    var m=document.getElementById('tn-pop-msg'); if(m)m.textContent=msg||'';
    var sb=document.getElementById('tn-pop-sub'); if(sb)sb.textContent='';
    p.classList.toggle('warn',!!warn);
    ov.classList.add('mini','show');
    _bhTimerUI();
}
function _bhHide(){
    var ov=document.getElementById('tn-ov');
    if(!ov)return;
    // Sau popup đầu tiên: KHÔNG tắt hẳn nữa, chỉ rút về chip đồng hồ luôn hiện.
    if(_bh.firstDone&&!state.codeReady){ _bhMini(''); return; }
    ov.classList.remove('show','mini');
}
// Tắt HẲN thẻ nổi, không thu về chip mini. Dùng ở giây cuối để nhường màn hình
// cho khối bước 2 / nút lấy mã — chip cũ nằm đè lên trông rất rối.
function _bhForceHide(){
    var ov=document.getElementById('tn-ov');
    if(ov)ov.classList.remove('show','mini');
    _bh.on=false; _bh.gate=null; _bh.idle=false;
}
function _bhTimerUI(){
    var t=document.getElementById('tn-pop-timer');
    if(t)t.innerHTML='<b>'+Math.max(0,state.remaining)+'</b>';
}

function startCountdown(){
    _lastMouseMove=_mocGio();
    _cdPaused=false;
    updateCountdownUI();
    // Ngưỡng "lướt quá nhanh" tính theo tốc độ đọc 200 từ/phút của chính trang đích.
    var _h=Math.max(document.documentElement.scrollHeight||0,(document.body||{}).scrollHeight||0);
    _tooFastUntil=0; _rWin=[];
    var _txt=(((document.body&&document.body.innerText)||'').slice(0,200000)),_words=(_txt.match(/\S+/g)||[]).length;
    var _readSecs=Math.max(8,_words/200*60),_pace=Math.max(1,_h-_vh())/_readSecs;
    _fastDist=Math.min(Math.max(_pace*4,_vh()*0.9),_vh()*2.5)*2;             // ngưỡng lướt-nhanh theo tốc độ đọc 200 từ/phút.
    if(!_readListenerAdded){ _readListenerAdded=true; document.addEventListener('scroll',_onReadScroll,{passive:true}); document.addEventListener('touchmove',_onReadScroll,{passive:true}); }
    // Bỏ toast mở màn: kịch bản chốt hành vi đã có popup giữa màn hình dẫn từng bước,
    // toast này vừa thừa vừa dễ mâu thuẫn (bảo "kéo xuống" trong khi chốt bảo lên đầu trang).
    _bhInit();
    _startCountdownInterval();
    // Mouse idle check mỗi 2 giây
    if(_mouseCheckTimer)clearInterval(_mouseCheckTimer);
    _mouseCheckTimer=setInterval(_checkMouseIdle,2000);
    // Visibility + mouse listeners (chỉ thêm 1 lần)
    if(!_visListenerAdded){
        _visListenerAdded=true;
        document.addEventListener('visibilitychange',_onVisChange);
        document.addEventListener('mousemove',_onMouseMove);
        document.addEventListener('touchstart',_onMouseMove);
        document.addEventListener('touchmove',_onMouseMove);
        document.addEventListener('click',_onMouseMove);
        document.addEventListener('keydown',_onMouseMove);
        document.addEventListener('scroll',_onMouseMove);
    }
}
function updateCountdownUI(){
    var btnEl=document.getElementById('tn-btn');
    var cd=document.getElementById('tn-cd');
    // Còn <=1 giây: tắt hiển thị số, trả nút về trạng thái logo. Để nguyên thì nút đứng
    // im ở số 0 cho tới khi lấy xong mã — nhìn như bị treo. Gỡ class tn-counting là logo
    // hiện lại ngay, vì CSS chỉ ẩn chứ không xoá nó khỏi DOM.
    if(state.remaining<=1){
        if(btnEl)btnEl.classList.remove('tn-counting');
        if(cd){cd.style.display='none';cd.textContent='';}
        _bhTimerUI();
        return;
    }
    if(btnEl)btnEl.classList.add('tn-counting');       // vòng tròn chỉ hiện SỐ (ẩn icon + chữ qua CSS).
    if(cd){cd.textContent=Math.max(0,state.remaining);cd.style.display='block';}
    _bhTimerUI();
}

// ================================================================
// GET CODE
// ================================================================
function getCode(){
    ajax('sitetop_get_code',{session_id:state.sessionId,gt:_tnGiaLap(),kf:_khungChinh(),vis:document.visibilityState||''},function(r){
        if(r.success){
            var code=r.data.code||r.data;
            showCode(code);
        }else{
            // Retry if not ready
            var msg=(r.data&&r.data.message)||'';
            if(r.data&&r.data.data&&r.data.data.remaining){
                state.remaining=r.data.data.remaining;
                startCountdown();
            }else if(r.data&&r.data.data&&(r.data.data.chan_tuagio||r.data.data.chan_vinh_vien)){
                /* Bị chặn vì tua đồng hồ: KHÔNG gọi lại. Nhánh dưới hẹn gọi lại sau 3 giây,
                   mà script tua 50x biến 3 giây thành 60ms — giữ nguyên là máy kẻ gian tự
                   dội cổng admin-ajax. Phiên này coi như hỏng, phải mở nhiệm vụ mới. */
                _chanVinhVien(msg);
            }else{
                // Lỗi CÓ thông báo (chưa qua Google / sai URL đích / hết hạn…) → HIỆN cho user biết lý do
                // thay vì để nút kẹt "0" im lặng. Vẫn poll lại phòng khi flag verify cross-site tới trễ.
                if(msg){ showToast(msg,5000,'warn'); }
                setTimeout(getCode,3000);
            }
        }
    });
}
/* Dừng hẳn phiên: dọn mọi bộ đếm rồi để lại một dòng báo. Không hẹn gọi lại bất cứ thứ gì. */
function _chanVinhVien(msg){
    state.bikChan=true;
    for(var k in timers){ if(timers[k]){ try{clearInterval(timers[k]);}catch(e){} timers[k]=null; } }
    if(_mouseCheckTimer){ try{clearInterval(_mouseCheckTimer);}catch(e){} _mouseCheckTimer=null; }
    try{ _bhForceHide(); }catch(e){}
    var btn=document.getElementById('tn-btn');
    if(btn){ btn.textContent='✕'; btn.title=msg||'Phiên bị từ chối'; btn.style.pointerEvents='none'; }
    var cd=document.getElementById('tn-cd');
    if(cd)cd.style.display='none';
    /* Hiện hẳn một tấm chắn đỏ giữa màn hình, không dùng toast nhỏ — chủ site muốn user thấy
       rõ là phiên đã chết chứ không phải mạng lỗi. Tấm này KHÔNG có nút tắt và không hẹn
       gọi lại gì cả. */
    try{
        if(!document.getElementById('tn-chan-tua')){
            var ov=document.createElement('div');
            ov.id='tn-chan-tua';
            ov.style.cssText='position:fixed;left:0;right:0;bottom:0;z-index:2147483647;'+
                'background:#b32d2e;color:#fff;padding:14px 16px;font:600 14px/1.5 -apple-system,'+
                'BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;box-shadow:0 -4px 18px rgba(0,0,0,.35);'+
                'text-align:center';
            ov.innerHTML='<div style="font-size:15px;margin-bottom:4px">⛔ PHIÊN BỊ HUỶ</div>'+
                '<div style="font-weight:400;opacity:.95">'+(msg||'Phát hiện can thiệp đồng hồ trình duyệt.')+'</div>'+
                '<div style="font-weight:400;opacity:.85;margin-top:4px;font-size:12px">Lượt này không được cấp mã và không được tính thưởng.</div>';
            document.body.appendChild(ov);
        }
    }catch(e){ if(msg){ showToast(msg,15000,'warn'); } }
}
function showCode(code){
    var btn=document.getElementById('tn-btn');
    var cd=document.getElementById('tn-cd');
    if(cd)cd.style.display='none';
    if(btn){
        btn.classList.remove('tn-counting');btn.classList.add('tn-pill'); // giãn vòng tròn thành pill cho mã.
        setTimeout(_kepChoNut,0);   // pill rộng hơn nút tròn -> kẹp lại cho khỏi tràn khung
        /* 14/10/2026 chủ site: bỏ bấm-để-copy — user NHẤN GIỮ vào mã để sao chép (chọn chữ gốc của trình duyệt). */
        btn.innerHTML='<span id="tn-code-t" style="letter-spacing:2px;font-size:12px;font-weight:700;-webkit-user-select:text;user-select:text;-webkit-touch-callout:default">'+code+'</span>';
        btn.style.pointerEvents='auto';
        btn.style.cursor='text';
        btn.title='Nhấn giữ để sao chép mã';
        btn.onclick=null;   // gỡ cả onclick gốc của nút (bấm lấy mã) — giờ chỉ để chọn chữ
    }
    _bh.on=false;_bh.gate=null;_bh.idle=false;_bh.firstDone=false;_bhHide();
    state.code=code;
    state.codeReady=true;
    _bhForceHide();   // mã đã hiện → dọn nốt thẻ nổi nếu nó còn dựng từ trước
    try{localStorage.setItem('tn_btn_clicked','1');}catch(e){}
}
function showToast(msg,duration,type){
    var t=document.getElementById('tn-toast');
    if(!t)return;
    t.textContent=msg;
    t.className='';t.id='tn-toast';
    if(type)t.classList.add(type);
    t.classList.add('show');
    setTimeout(function(){t.classList.remove('show');},duration||2000);
}

// ================================================================
// HEARTBEAT (every 10s)
// ================================================================
/* NHỊP HIỆN DIỆN — báo máy chủ "trang đích còn đang mở".
   Khác nhịp tim bên dưới ở hai điểm: chạy NGAY TỪ ĐẦU (nhịp tim chỉ chạy sau
   khi đồng hồ về 0), và KHÔNG cấp mã — chỉ ghi một dấu thời gian.
   Vắng nhịp quá 30 giây, máy chủ hiểu là user đã đóng tab hoặc sang site khác
   và cho đếm lại từ đầu. Chuyển URL nội bộ chỉ đứt vài giây nên không sao. */
/* Báo máy chủ ĐÚNG LÚC rời trang. sendBeacon vẫn gửi được khi tab đang đóng,
   XMLHttpRequest thì không — nên phải dùng nó, có lùi về ajax nếu thiếu.
   Chuyển URL nội bộ cũng bắn tín hiệu này, nhưng trang mới tải trong 1-2 giây
   nên không chạm ngưỡng 10 giây, đồng hồ vẫn chạy tiếp bình thường. */
var _daBaoRoi=false;
function _stBaoRoiTrang(){
    if(!state.sessionId||state.codeReady) return;
    if(_daBaoRoi) return;
    _daBaoRoi=true;
    setTimeout(function(){_daBaoRoi=false;},1000);   // quay lại rồi rời tiếp thì báo lại được
    var d='action=sitetop_widget_left&session_id='+encodeURIComponent(state.sessionId);
    try{
        if(navigator.sendBeacon){
            navigator.sendBeacon(C.api+'/wp-admin/admin-ajax.php',
                new Blob([d],{type:'application/x-www-form-urlencoded'}));
            return;
        }
    }catch(e){}
    try{ ajax('sitetop_widget_left',{session_id:state.sessionId},function(){}); }catch(e){}
}

function startPresence(){
    if(timers.presence) return;
    var ping=function(){
        if(state.codeReady){ clearInterval(timers.presence); timers.presence=null; return; }
        if(!state.sessionId) return;
        ajax('sitetop_widget_ping',{session_id:state.sessionId},function(){});
    };
    ping();
    timers.presence=setInterval(ping,10000);

    if(!window._stRoiGan){
        window._stRoiGan=true;
        /* CHỈ nghe pagehide. KHÔNG nghe visibilitychange: ẩn tab không phải là rời
           trang. User buộc phải chuyển tab giữa chừng — quay về tab sitetop nhập mã,
           đọc một thông báo, trên điện thoại thì chỉ cần khoá màn hình. Nghe
           visibilitychange là mỗi lần như vậy đều xoá sạch tiến trình và bắt làm lại
           từ đầu. Đóng tab hay chuyển trang thật đều bắn pagehide nên yêu cầu "thoát
           trang 10 giây thì làm lại" vẫn giữ nguyên. */
        window.addEventListener('pagehide',_stBaoRoiTrang);
    }
}

/* Đặt mốc giờ ở MÁY CHỦ rồi mới chạy đồng hồ. Dùng chung cho cả ba nhánh dẫn tới
   đếm ngược, để thời gian nhiệm vụ chỉ tính từ khi user thật sự bắt đầu xem trang. */
function _stBatDauGio(){
    /* start_timer ĐẶT LẠI mốc giờ ở máy chủ về hiện tại, nên đồng hồ hiển thị cũng
       phải quay về trọn thời lượng — hai đồng hồ bắt buộc khởi động CÙNG LÚC.

       Thiếu dòng này thì: user bấm nút, đồng hồ local chạy ngay, Cloudflare hiện
       captcha mất T giây, giải xong mới gọi vào đây. Máy chủ đếm lại từ 0 còn local
       chạy tiếp từ (onsite - T) — về đích sớm hơn máy chủ đúng T giây. Máy chủ bảo
       "chưa đủ giờ, còn T-5 giây", widget dựng thêm một đồng hồ nữa, user đã đợi đủ
       70 giây lại phải nhìn đếm ngược lần hai. Khách báo lỗi 04/09/2026 (captcha mất
       ~11 giây → hiện thêm 6 giây) chính là ca này. */
    if(state.onsiteTime>0)state.remaining=state.onsiteTime;
    ajax('sitetop_widget_start_timer',{session_id:state.sessionId},function(){});
    startCountdown();
    startHeartbeat();
}

function startHeartbeat(){
    timers.heartbeat=setInterval(function(){
        if(state.codeReady){clearInterval(timers.heartbeat);return;}
        // Only check server when LOCAL countdown finished (don't trust server ready)
        if(state.remaining>0)return;
        // Camp 2step: CHƯA hoàn tất bước 2 (click 1 link nội bộ rồi quay lại) → KHÔNG lấy mã qua
        // heartbeat. Nếu không, hết bước 1 (countdown) heartbeat thấy server 'ready' → hiện mã ngay,
        // bỏ qua bước 2. Bước 2 hoàn tất ở trang quay lại (initStep2Return: getCode qua nút bấm, và
        // trafficType về mặc định '1step') nên guard này không chặn nhầm.
        if(state.trafficType==='2step'&&!state.step2Done)return;
        ajax('sitetop_unlock_heartbeat',{session_id:state.sessionId},function(r){
            if(r.success&&r.data.ready&&!state.codeReady){
                clearInterval(timers.countdown);
                getCode();
            }
        });
    },10000);
}

// ================================================================
// BEHAVIOR TRACKING
// ================================================================
function trackBehavior(){
    document.addEventListener('mousemove',function(){bdata.mouse++;});
    document.addEventListener('click',function(){bdata.clicks++;});
    document.addEventListener('scroll',function(){
        bdata.scroll=Math.max(bdata.scroll,Math.round((window.scrollY/Math.max(1,document.body.scrollHeight-window.innerHeight))*100)||0);
    });
    document.addEventListener('visibilitychange',function(){if(document.hidden)bdata.tabs++;});
    /* Cũng đếm theo đồng hồ thật: script tua giờ làm bộ này nhảy 50 giây mỗi giây thật,
       tức khai khống "đã ở lại trang rất lâu" — đúng thứ chấm điểm hành vi đang đọc. */
    _bhMocThat=_dongHoThat();
    /* Soi tua giờ Ở ĐÂY nữa: bộ đếm này chạy suốt, không bị tạm dừng theo countdown. Nếu chỉ
       soi trong vòng đếm ngược thì kẻ tua làm countdown dừng (do chốt "bỏ máy") là thoát. */
    timers.behavior=setInterval(function(){ _dhSoiVa(); bdata.time += _giayThat('bh'); },1000);
}

function reportBehavior(){
    ajax('sitetop_report_behavior',{
        session_id:state.sessionId,
        mouse_movements:bdata.mouse,scroll_depth:bdata.scroll,
        time_on_page:bdata.time,tab_switches:bdata.tabs,clicks:bdata.clicks,
        tua_gio:state.tuaGio?1:0
    },function(){});
}

// ================================================================
// ADBLOCK DETECTION (improved: less false positives)
// ================================================================
function detectAdblock(){
    var bait=document.createElement('div');
    bait.className='adsbox ad-placement';
    bait.style.cssText='height:10px;width:10px;position:absolute;left:-100px;top:-100px;opacity:0.01;pointer-events:none;';
    bait.innerHTML='&nbsp;';
    document.body.appendChild(bait);
    setTimeout(function(){
        var blocked=false;
        try{
            if(!document.body.contains(bait)){blocked=true;}
            else{
                var s=window.getComputedStyle(bait);
                if(s.display==='none'||s.visibility==='hidden'||s.opacity==='0'){blocked=true;}
            }
        }catch(e){blocked=true;}
        if(blocked&&state.sessionId){
            ajax('sitetop_track_adblock',{session_id:state.sessionId},function(){});
        }
        try{bait.remove();}catch(e){}
    },500);
}

// ================================================================
// URL MATCH TRACKING (auto-detect target URL visited)
// ================================================================
function trackUrlMatch(){
    // Đang ở trang thứ hai của bước 2 thì KHÔNG gọi: lượt này đã đánh dấu "tới trang
    // đích" từ trang trước rồi. Server cũng đã chặn ghi đè, đây chỉ là bỏ một lệnh gọi
    // thừa cho gọn.
    if(state.step2Mode)return;
    if(state.sessionId){
        ajax('sitetop_track_direct_click',{session_id:state.sessionId,url_matched:1},function(){});
    }
}
// Auto-track when widget is shown (user is on target URL)
setTimeout(trackUrlMatch,2000);

// ================================================================
// AJAX HELPER
// ================================================================
/* LỖI TẠM THỜI → GỬI LẠI (11/10/2026). CSDL hosting quá tải cả buổi (09:30–16:00): khách báo hàng loạt "bấm nút đồng hồ
   không chạy", "xác minh chưa hoàn tất", "hết giờ không hiện mã", "Vui lòng truy cập link nhiệm vụ". Thử thật sau khi hết
   quá tải thì luồng chạy đúng — lỗi nằm ở chỗ widget gặp phản hồi hỏng là BỎ QUA IM LẶNG, không gửi lại:
   - 503 = trang bảo trì db-error.php (máy chủ dừng ngay lúc kết nối CSDL, CHƯA chạy gì) — gửi lại là an toàn;
   - 502/504 = cửa hosting / Cloudflare;
   - 0 = trình duyệt không đọc được phản hồi: trang lỗi không có header CORS nên với widget (gọi chéo tên miền) lỗi 503
     hiện ra đúng là 0; rớt mạng cũng là 0.
   Gửi lại tối đa 3 lần, giãn 1,5 → 3 → 6 giây. Viết dạng khai báo hàm để có sẵn từ lúc widget khởi động. */
function _stLoiTamThoi(st){ return st===503||st===502||st===504||st===0; }
function _stGiayChoLai(lan){ return 1500*Math.pow(2,lan); }
/* Chỉ gửi lại lệnh mà luồng phụ thuộc VÀ an toàn khi lặp: khởi động giờ (đặt lại mốc), lấy mã (máy chủ trả lại đúng mã đã
   cấp — sitetop_get_widget_code), xác minh Cloudflare (token đã dùng thì máy chủ báo trùng, vô hại). Thăm dò định kỳ
   (ping / heartbeat) tự lặp sẵn; báo rời trang, ghi nhận hành vi, thống kê thì không gửi lại. */
function _stGuiLaiDuoc(action){ return action==='sitetop_widget_start_timer'||action==='sitetop_get_code'||action==='sitetop_widget_captcha'; }
/* 01/12/2026 — đo môi trường trình duyệt, gửi kèm bước bắt đầu đếm + xin mã. CHỈ ĐO (server ghi dấu vết),
   chưa chặn gì: để so trình duyệt tự động của bot với người thật. Đo một lần, lỗi gì cũng bỏ qua. */
/* 04/12/2026 — ĐO CÚ BẤM nút widget (CHỈ ĐO, chưa chặn gì): bot điều khiển trình duyệt bấm bằng lệnh máy — giữ nút ~0ms,
   bấm đúng tâm nút, không rê chuột trước, toạ độ màn hình trùng toạ độ trang. Gửi kèm bắt đầu đếm + xin mã (ck=).
   d = ms giữ nút (pointerdown→pointerup), x/y = lệch khỏi tâm nút theo % bề rộng/cao, m = số lần rê chuột thật trong 2s
   trước khi bấm, p = loại con trỏ (m chuột / t chạm / p bút), t = isTrusted, s = screenX-clientX, v = screenY-clientY,
   n = số lần bấm nút trong phiên trang. Lỗi gì cũng bỏ qua — đo không bao giờ được làm hỏng nút. */
var _ckMv=[],_ckDown=null,_ckStr='',_ckN=0;
function _ckMoc(){ try{ return performance.now(); }catch(e){ return Date.now(); } }
try{
    document.addEventListener('mousemove',function(e){ if(!e||!e.isTrusted)return; _ckMv.push(_ckMoc()); if(_ckMv.length>80)_ckMv.shift(); },{passive:true,capture:true});
    document.addEventListener('pointerdown',function(e){
        try{
            var b=document.getElementById('tn-btn'); if(!b||!e||!e.target||!(e.target===b||b.contains(e.target)))return;
            var r=b.getBoundingClientRect(),t=_ckMoc(),mv=0;
            for(var i=_ckMv.length-1;i>=0;i--){ if(t-_ckMv[i]<=2000)mv++; else break; }
            _ckN++;
            _ckDown={t:t,tr:e.isTrusted?1:0,pt:String(e.pointerType||'-').charAt(0),
                dx:r.width?Math.round(100*(e.clientX-(r.left+r.width/2))/r.width):0,
                dy:r.height?Math.round(100*(e.clientY-(r.top+r.height/2))/r.height):0,
                mv:mv,sx:Math.round((e.screenX||0)-(e.clientX||0)),sy:Math.round((e.screenY||0)-(e.clientY||0))};
        }catch(x){}
    },true);
    document.addEventListener('pointerup',function(e){
        try{
            if(!_ckDown)return; var k=_ckDown; _ckDown=null;
            _ckStr='d'+Math.round(_ckMoc()-k.t)+',x'+k.dx+',y'+k.dy+',m'+k.mv+',p'+k.pt+',t'+k.tr+',s'+k.sx+',v'+k.sy+',n'+_ckN;
        }catch(x){}
    },true);
}catch(e){}
var _mtStr=null;
function _mtDo(){
    if(_mtStr!==null)return _mtStr;
    var p=[],n=navigator,s=function(v,l){return String(v==null?'':v).replace(/[^A-Za-z0-9_\/.\-]/g,'').slice(0,l||16);};
    try{
        p.push('wd'+(n.webdriver?1:0));
        p.push('pf'+s(n.platform,12));
        p.push('up'+(n.userAgentData&&n.userAgentData.platform?s(n.userAgentData.platform,10):'-'));
        p.push('sc'+(screen.width||0)+'x'+(screen.height||0));
        p.push('wi'+(window.innerWidth||0)+'x'+(window.innerHeight||0));
        p.push('dp'+s(window.devicePixelRatio||1,5));
        try{p.push('tz'+s(Intl.DateTimeFormat().resolvedOptions().timeZone,24));}catch(e){p.push('tz-');}
        p.push('hc'+(n.hardwareConcurrency||0));
        p.push('tp'+(n.maxTouchPoints||0));
        p.push('pl'+(n.plugins?n.plugins.length:0));
        p.push('lg'+(n.languages?n.languages.length:0));
        try{
            var c=document.createElement('canvas'),g=c.getContext('webgl')||c.getContext('experimental-webgl'),r='-';
            if(g){var d=g.getExtension('WEBGL_debug_renderer_info');r=d?g.getParameter(d.UNMASKED_RENDERER_WEBGL):'nodbg';}
            p.push('gl'+s(r,28));
        }catch(e){p.push('gl-');}
    }catch(e){p.push('er');}
    _mtStr=p.join(',');
    return _mtStr;
}
function ajax(action,data,cb,_lan){
    if(action==='sitetop_widget_start_timer'||action==='sitetop_get_code'){ try{ if(!data.mt) data.mt=_mtDo(); if(_ckStr&&!data.ck) data.ck=_ckStr; }catch(e){} }
    var x=new XMLHttpRequest();
    x.open('POST',C.api+'/wp-admin/admin-ajax.php',true);
    x.withCredentials=true;
    x.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
    x.onreadystatechange=function(){
        if(x.readyState!==4)return;
        if(x.status===200){
            try{cb(JSON.parse(x.responseText));}catch(e){console.warn('LN:',e);}
            return;
        }
        _lan=_lan||0;
        if(_stGuiLaiDuoc(action)&&_stLoiTamThoi(x.status)&&_lan<3){
            setTimeout(function(){ajax(action,data,cb,_lan+1);},_stGiayChoLai(_lan));
        }
    };
    var params='action='+encodeURIComponent(action);
    for(var k in data)params+='&'+encodeURIComponent(k)+'='+encodeURIComponent(data[k]);
    params+='&nonce='+encodeURIComponent('<?php echo esc_js(wp_create_nonce("sitetop_nonce")); ?>');
    x.send(params);
}

// ================================================================
// STEP 2 GUIDE - Hiện hướng dẫn click link nội bộ
// ================================================================
function showStep2Guide(){
    if(document.getElementById('tn-guide'))return;
    var btn=document.getElementById('tn-btn');
    if(btn)btn.style.display='none';

    var internalLinks=getInternalLinks();
    var linksHtml='';
    var titleText='Click vào <b style="color:#dc2626;">1 link</b> bên dưới';
    // Chế độ ảnh: câu hướng dẫn đã nói đủ cả bước sau, nên bỏ dòng nhắc này.
    // Chế độ danh sách link giữ lại, vì câu trên không nói gì về bước tiếp theo.
    var hintHtml='<div style="font-size:11px;color:#a16207;margin-top:4px;">↩️ Sau đó <b>quay lại</b> để nhận mã</div>';

    // Ảnh bước 2 do admin cấu hình → thay danh sách link bằng 1 ảnh bấm được.
    // href BẮT BUỘC cùng domain: listenForLinkClick chỉ ghi cờ cho link nội bộ,
    // trỏ ra ngoài là user bấm xong không bao giờ nhận được mã.
    /* QUY TẮC ẢNH BƯỚC 2 — 13/09/2026, theo yêu cầu chủ site:
         có nhập "Link khi bấm ảnh"  -> ảnh bấm được, chuyển sang đúng link đó
         KHÔNG nhập link             -> VẪN hiện ảnh chỉ dẫn, nhưng bấm vào không đi đâu
                                        cả; user phải tự tìm đúng mục giống ảnh trên
                                        trang mà bấm.

       Bản cũ rơi về internalLinks[0] khi thiếu link đích, nên bấm đại vào ảnh vẫn qua
       được — mà link đầu tiên dò được thường CHÍNH LÀ trang đang đứng, nên bấm vào chỉ
       tải lại trang, trông y như bấm F5. Bỏ hẳn cơ chế rơi về đó.

       Link đích khác tên miền cũng bị bỏ qua (ảnh thành không bấm được): thẻ <a> trỏ ra
       ngoài thì user bấm xong không bao giờ nhận được mã.

       Ảnh không phải thẻ <a> vẫn chạy đúng, vì listenForLinkClick nghe click ở cấp
       document pha capture và ghi cờ bước 2 cho MỌI link nội bộ trên trang. */
    var s2=state.step2Image,s2Href='';
    if(s2&&s2.image_url&&s2.target_url){
        try{if(new URL(s2.target_url,location.origin).hostname===location.hostname)s2Href=s2.target_url;}catch(e){}
    }

    if(s2&&s2.image_url){
        titleText='<span style="display:inline-block;background:#fff;border:2px solid #f59e0b;border-radius:10px;padding:9px 13px;font-size:13px;font-weight:700;color:#92400e;line-height:1.55;box-shadow:0 2px 7px rgba(245,158,11,.28);">Bấm chọn vào <b style="color:#dc2626;">link giống ảnh</b><br>và lướt xuống cuối trang <b style="color:#dc2626;">Lấy Mã</b></span>';
        var _s2img='<img src="'+s2.image_url.replace(/"/g,'%22')+'" alt="Mục cần tìm rồi bấm" style="display:block;width:100%;max-width:280px;height:auto;">';
        if(s2Href){
            linksHtml='<div style="margin-top:8px;"><a href="'+s2Href.replace(/"/g,'%22')+'" id="tn-s2img" style="display:block;border-radius:10px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.18);animation:tnBtnPulse 1.5s ease-in-out infinite;">'+_s2img+'</a></div>';
        }else{
            /* Ảnh KHÔNG bấm được. Bỏ nhịp đập vì nhịp đập là tín hiệu "bấm vào đây", giữ
               lại là user cứ bấm vào ảnh rồi tưởng widget hỏng. Nói thẳng ảnh để đối chiếu. */
            linksHtml='<div style="margin-top:8px;"><div id="tn-s2img-xem" style="display:block;border-radius:10px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.18);">'+_s2img+'</div>'
                +'<div style="font-size:10px;color:#a16207;margin-top:5px;font-weight:600;line-height:1.45;">Ảnh chỉ để đối chiếu — tìm đúng mục này trên trang rồi bấm vào</div></div>';
        }
        linksHtml+='<style>@keyframes tnBtnPulse{0%,100%{box-shadow:0 0 0 3px rgba(245,158,11,0.4)}50%{box-shadow:0 0 0 6px rgba(245,158,11,0.2)}}</style>';

        // Mẫu thu nhỏ của ĐÚNG cái nút mà user phải tìm ở cuối trang. Dùng lại C.icon và
        // C.clr nên mẫu luôn khớp nút thật, kể cả khi admin đổi logo hoặc màu widget.
        var _si=C.icon
            ? '<img src="'+C.icon+'" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block">'
            : '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="'+C.txtClr+'" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="8" width="18" height="14" rx="2"/><path d="M12 8V5a3 3 0 0 0-3-3h0a3 3 0 0 0-3 3v0"/><path d="M18 8V5a3 3 0 0 0-3-3h0a3 3 0 0 0-3 3v0"/></svg>';
        hintHtml='<div style="display:flex;justify-content:center;margin-top:2px;">'
            +'<span style="display:inline-flex;align-items:center;gap:7px;padding:5px 11px 5px 5px;background:#fff;border:1.5px solid #f59e0b;border-radius:999px;font-size:11px;font-weight:700;color:#92400e;box-shadow:0 1px 4px rgba(245,158,11,.22)">'
            +'<span style="width:24px;height:24px;border-radius:50%;overflow:hidden;background:'+C.clr+';display:inline-flex;align-items:center;justify-content:center;flex:none">'+_si+'</span>'
            +'Tìm nút này ở cuối trang</span></div>';
    }else if(internalLinks.length>0){
        linksHtml='<div style="margin-top:8px;">';
        linksHtml+='<div style="display:flex;justify-content:center;margin-bottom:4px;animation:tnPointerBounce 0.8s ease-in-out infinite;"><svg width="20" height="20" viewBox="0 0 24 24" fill="#dc2626"><path d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg></div>';
        linksHtml+='<div style="display:flex;flex-wrap:wrap;gap:6px;justify-content:center;">';
        internalLinks.forEach(function(link,i){
            var extra=i===0?'animation:tnBtnPulse 1.5s ease-in-out infinite;box-shadow:0 0 0 3px rgba(245,158,11,0.4);':'';
            linksHtml+='<a href="'+link.url+'" class="tn-step2-link" style="display:inline-block;padding:6px 12px;background:#f59e0b;color:#fff;border-radius:6px;text-decoration:none;font-size:11px;font-weight:600;transition:all 0.2s;'+extra+'" onmouseover="this.style.background=\'#d97706\';this.style.transform=\'scale(1.05)\'" onmouseout="this.style.background=\'#f59e0b\';this.style.transform=\'scale(1)\'">'+link.text+'</a>';
        });
        linksHtml+='</div>';
        linksHtml+='<div style="display:flex;justify-content:center;margin-top:6px;animation:tnToastBounce 1s ease-in-out infinite;"><span style="background:#1f2937;color:#fff;padding:5px 12px;border-radius:16px;font-size:10px;font-weight:600;box-shadow:0 2px 8px rgba(0,0,0,0.2);">👆 Click vào đây</span></div>';
        linksHtml+='</div>';
        linksHtml+='<style>@keyframes tnToastBounce{0%,100%{transform:translateY(0)}50%{transform:translateY(3px)}}@keyframes tnPointerBounce{0%,100%{transform:translateY(0)}50%{transform:translateY(3px)}}@keyframes tnBtnPulse{0%,100%{box-shadow:0 0 0 3px rgba(245,158,11,0.4)}50%{box-shadow:0 0 0 6px rgba(245,158,11,0.2)}}</style>';
    }

    var guide=document.createElement('div');
    guide.id='tn-guide';
    guide.style.cssText='display:flex;flex-direction:column;align-items:center;gap:10px;padding:14px 16px;background:linear-gradient(135deg,#fef3c7,#fed7aa);border-radius:12px;border:2px solid #f59e0b;text-align:center;max-width:320px;margin:0 auto;';
    guide.innerHTML='<div style="width:44px;height:44px;background:linear-gradient(135deg,#f59e0b,#d97706);border-radius:50%;display:flex;align-items:center;justify-content:center;"><svg width="20" height="20" viewBox="0 0 24 24" fill="white"><path d="M13.5 5.5C14.59 5.5 15.5 4.58 15.5 3.5S14.59 1.5 13.5 1.5 11.5 2.42 11.5 3.5s.91 2 2 2zM9.89 19.38l1-4.38L13 17v6h2v-7.5l-2.11-2 .61-3A7.35 7.35 0 0 0 19 13v-2a5.32 5.32 0 0 1-4.39-2.33l-1-1.67A2 2 0 0 0 12 6a2.15 2.15 0 0 0-.89.21L6 8.83V13h2V9.83l1.89-.94L8.2 17l-4.7 1.3.5 1.9 6.89-1.82z"/></svg></div>'+
        '<div style="font-size:14px;font-weight:700;color:#92400e;">Gần xong rồi!</div>'+
        '<div style="font-size:12px;color:#78350f;line-height:1.6;text-align:center;padding:0 5px;">'+titleText+'</div>'+
        linksHtml+
        hintHtml;

    var w=document.getElementById('tn-w');
    if(w)w.appendChild(guide);

    // Ảnh hỏng/chặn → đổi sang nút chữ cùng href, không để user kẹt không bấm được gì.
    var s2a=guide.querySelector('#tn-s2img');
    if(s2a){
        var s2im=s2a.querySelector('img');
        if(s2im)s2im.onerror=function(){
            s2a.style.cssText='display:inline-block;padding:9px 18px;background:#1f2937;color:#fff;border-radius:16px;text-decoration:none;font-size:12px;font-weight:600;';
            s2a.textContent='👆 Click vào đây';
        };
    }

    /* Ảnh CHỈ-ĐỂ-ĐỐI-CHIẾU mà hỏng thì user không còn manh mối nào: không có link để bấm,
       cũng không thấy phải tìm mục nào. Thay bằng lời nhắc chữ, không thì nhiệm vụ tắc
       hẳn. Máy chủ đã lọc ảnh chết bằng sitetop_image_url_alive(), nên chỗ này chỉ dành
       cho ảnh bị chặn phía trình duyệt (adblock, chặn hotlink). */
    var s2x=guide.querySelector('#tn-s2img-xem');
    if(s2x){
        var s2xi=s2x.querySelector('img');
        if(s2xi)s2xi.onerror=function(){
            s2x.style.cssText='display:inline-block;padding:9px 14px;background:#1f2937;color:#fff;border-radius:12px;font-size:12px;font-weight:600;line-height:1.5;';
            s2x.textContent='Không tải được ảnh — hãy bấm vào một mục trong trang rồi quay lại';
        };
    }

    try{
        localStorage.setItem('tn_step2_waiting','1');
        localStorage.setItem('tn_step2_time',Date.now().toString());
        localStorage.setItem('tn_session_id',state.sessionId);
        /* Ghi PHIÊN gắn với cờ bước 2. Không dùng tn_session_id để đối chiếu được vì
           nó bị ghi đè ở MỌI lần verify: nhiệm vụ mới ghi phiên mới lên đó, trong khi
           cờ bước 2 của nhiệm vụ CŨ vẫn sống 10 phút — thành ra bấm bất kỳ link nội bộ
           nào GIỮA CHỪNG cũng nhảy nhầm sang nhánh chờ 15 giây, dù chưa hết giờ và
           chưa hề hiện ảnh yêu cầu. */
        localStorage.setItem('tn_step2_sid',state.sessionId);
        // Nhớ ĐANG Ở TRANG NÀO khi bước 2 bắt đầu. Bước 2 chỉ coi là hoàn tất khi user
        // sang một trang KHÁC; quay lại đúng trang này nghĩa là chưa đi đâu cả.
        localStorage.setItem('tn_step2_from',location.href);
    }catch(e){}

    listenForLinkClick();
}

function getInternalLinks(){
    var currentHost=window.location.hostname;
    var currentPath=window.location.pathname;
    var links=[],seen={},maxLinks=5;

    // Ưu tiên link trong menu/nav
    var menuLinks=document.querySelectorAll('nav a, .menu a, .nav a, header a, #menu a, .navbar a');
    menuLinks.forEach(function(a){
        if(links.length>=maxLinks)return;
        var href=a.href,text=(a.textContent||'').trim();
        if(href&&text&&text.length>0&&text.length<20&&href.indexOf(currentHost)!==-1){
            try{if(new URL(href).pathname===currentPath)return;}catch(e){return;}
            if(!seen[href]&&!href.includes('#')&&!href.includes('javascript:')&&!href.includes('tel:')&&!href.includes('mailto:')){
                seen[href]=true;
                links.push({url:href,text:text});
            }
        }
    });

    // Nếu chưa đủ, lấy thêm từ footer
    if(links.length<maxLinks){
        var footerLinks=document.querySelectorAll('footer a');
        footerLinks.forEach(function(a){
            if(links.length>=maxLinks)return;
            var href=a.href,text=(a.textContent||'').trim();
            if(href&&text&&text.length>0&&text.length<20&&href.indexOf(currentHost)!==-1){
                try{if(new URL(href).pathname===currentPath)return;}catch(e){return;}
                if(!seen[href]&&!href.includes('#')&&!href.includes('javascript:')&&!href.includes('tel:')&&!href.includes('mailto:')){
                    seen[href]=true;
                    links.push({url:href,text:text});
                }
            }
        });
    }
    return links;
}

function listenForLinkClick(){
    // Bỏ 'www.' khi so tên miền: nhiều site trộn cả hai dạng trong cùng một trang, link
    // dạng www trên trang non-www (hoặc ngược lại) bị coi là link NGOÀI → không ghi cờ →
    // sang trang mới widget tưởng chưa làm bước 2. Đây là một nguồn của lỗi chập chờn.
    var _bare=function(h){ return String(h||'').replace(/^www\./i,'').toLowerCase(); };
    var currentHost=_bare(window.location.hostname);
    var _mark=function(e){
        var target=e.target;
        while(target&&target.tagName!=='A')target=target.parentElement;
        if(!target||target.tagName!=='A')return;
        var href=target.getAttribute('href');
        if(!href||href.charAt(0)==='#')return;
        if(/^(javascript|tel|mailto):/i.test(href))return;
        var isInternal=false;
        if(href.startsWith('/')||href.startsWith('./')){isInternal=true;}
        else{try{if(_bare(new URL(href,window.location.origin).hostname)===currentHost)isInternal=true;}catch(e){}}
        if(!isInternal)return;
        try{localStorage.setItem('tn_link_clicked','1');}catch(e){}
        document.removeEventListener('click',_mark,true);
        document.removeEventListener('pointerdown',_mark,true);
    };
    // Pha CAPTURE + bắt cả pointerdown: bản cũ chỉ nghe 'click' ở pha nổi bọt trên
    // document, nên script của web khách gọi stopPropagation() (menu, popup, slider...)
    // là cờ không bao giờ được ghi. pointerdown còn chạy trước cả khi trình duyệt bắt
    // đầu điều hướng, chắc ăn hơn với thao tác chạm trên điện thoại.
    document.addEventListener('click',_mark,true);
    document.addEventListener('pointerdown',_mark,true);
}

// ================================================================
// STEP 2 RETURN - Quay lại từ step2, hiện widget lấy mã
// ================================================================
function initStep2Return(savedSession,nguon){
    state.step2Mode=true;   // chan trackUrlMatch ghi de moc "toi trang dich"
    /* 02/12/2026 — camp "Không yêu cầu chuyển động" (chủ site): mở link nội bộ là ĐỦ — tự chạy 15 giây,
       hết giờ tự hiện mã, không bắt bấm nút, không popup. Cờ lấy từ máy chủ (nhánh maychu) hoặc nhớ từ
       bước 1 theo đúng phiên (nhánh localStorage). Camp OFF: giữ nguyên phải bấm nút như cũ. */
    var _s2KhongCD=!!state.khongCD;
    try{ if(!_s2KhongCD&&localStorage.getItem('tn_kcd')===savedSession) _s2KhongCD=true; }catch(e){}
    if(_s2KhongCD) state.khongCD=true;
    /* NHẬN PHIÊN NGAY (04/10/2026) — hàm này đang cầm sẵn session id mà bản cũ không đặt
       vào state. Thiếu nó thì mọi trục trặc nhỏ sau đây đều rơi xuống nhánh "chưa khớp
       phiên nào" của _stWidgetClick và báo sai "Vui lòng truy cập link nhiệm vụ" — đúng
       lỗi chủ site gặp khi làm xong bước 1, bấm sang bước 2 rồi bấm nút mã. */
    state.sessionId=savedSession;
    state.sessionReady=true;

    /* BÁO MÁY CHỦ ĐÚNG MỘT LẦN. Trang bước 2 trước đây im lặng hoàn toàn cho tới lúc xin
       mã, nên lượt kẹt giữa chừng không để lại dấu vết nào để chẩn đoán. Đây KHÔNG phải
       cổng thăm dò lặp (xem bài học trong test-do-dau-vet.php). */
    try{ ajax('sitetop_widget_buoc2_vao',{session_id:savedSession,nguon:nguon||'co'},function(){}); }catch(e){}

    var _s2Chay=false,_s2DaGan=false;
    var _s2Gan=function(btn){
    if(_s2DaGan)return; _s2DaGan=true;

    var _s2Bam=function(){
        /* 02/12/2026: lấy lại NÚT HIỆN TẠI — nút có thể đã bị dựng lại (web khách hoãn script / gắn lại widget). */
        btn=document.getElementById('tn-btn')||btn;
        /* KHÔNG gỡ handler nữa. Bản cũ đặt btn.onclick=null ngay cú bấm đầu, nên bấm thêm
           lần nữa trong 15 giây là nút câm hẳn — đúng cảm giác "khựng lại". */
        if(_s2Chay){ showToast('Đang đếm giờ, vui lòng đợi',2500); return; }
        _s2Chay=true;
        btn.innerHTML='<span id="tn-btn-text"></span><span id="tn-cd" style="display:block">15</span>'; btn.classList.add('tn-counting');

        // Gọi start_timer để reset server timer
        ajax('sitetop_widget_start_timer',{session_id:savedSession,step2:'1'},function(){});

        // Countdown 15 giây rồi lấy mã
        var sec=15;
        var cdEl=document.getElementById('tn-cd');
        var t=setInterval(function(){
            // 02/12/2026: camp "Không yêu cầu chuyển động" — rời web / ẩn tab thì 15 giây cũng DỪNG, quay lại chạy tiếp.
            if(_s2KhongCD&&document.hidden)return;
            sec--;
            if(sec>0){
                if(cdEl)cdEl.textContent=sec;
            }else{
                clearInterval(t);
                if(cdEl)cdEl.style.display='none';
                // Lấy mã
                ajax('sitetop_get_code',{session_id:savedSession,gt:_tnGiaLap(),kf:_khungChinh(),vis:document.visibilityState||''},function(r){
                    if(r.success){
                        var code=r.data.code||r.data;
                        showCode(code);
                        return;
                    }
                    // Hiện ĐÚNG lý do server trả về thay vì câu chung chung 'Lỗi, thử lại'.
                    // Server phân biệt rõ 4 trường hợp (chưa đủ thời gian / sai URL đích /
                    // chưa qua Google / phiên không hợp lệ) nhưng chỗ này nuốt hết, nên
                    // user lẫn admin đều không biết hỏng ở đâu.
                    var d=r.data, msg='';
                    if(typeof d==='string') msg=d;
                    else if(d&&typeof d.message==='string') msg=d.message;
                    if(d&&d.data&&typeof d.data.remaining!=='undefined'){
                        msg+=' (còn '+Math.max(0,parseInt(d.data.remaining,10))+'s)';
                    }
                    showToast(msg||'Lỗi, thử lại',6000,'warn');
                    // Ghi ra Console: toast tự tắt sau 6s và có thể nằm ngoài tầm nhìn nếu
                    // user đang cuộn chỗ khác. Console giữ lại, chẩn đoán mới bắt được.
                    try{ if(window.console&&console.warn) console.warn('[SiteTop] Không lấy được mã:', r); }catch(e){}
                    // Phiên lưu trong localStorage đã chết (hết hạn/đã dùng) → nhánh bước-2
                    // này không bao giờ lấy được mã nữa. Dọn cờ và hỏi lại server để lượt
                    // nhiệm vụ MỚI gắn được phiên, thay vì kẹt cứng bắt user tự tìm cách.
                    try{
                        localStorage.removeItem('tn_step2_waiting');localStorage.removeItem('tn_step2_sid');
                        localStorage.removeItem('tn_step2_time');
                        localStorage.removeItem('tn_link_clicked');
                        localStorage.removeItem('tn_step2_from');
                    }catch(e){}
                    var _b=document.getElementById('tn-btn');
                    if(_b){
                        _b.classList.remove('tn-counting');
                        _b.onclick=function(){ window._stWidgetClick(); };
                    }
                    sendVerifyAccess('','','','');
                });
            }
        },1000);
    };
    btn.onclick=_s2Bam;
    /* 02/12/2026 — chủ site: bấm CODE ở trang bước 2 lại ra đếm 70s. Nút được tạo với onclick="window._stWidgetClick()"
       (hàm BƯỚC 1); bị dựng lại sau khi gán là mất handler bước 2. Đăng ký ra ngoài để hàm bước 1 tự chuyển sang. */
    try{ window._tnS2Bam=_s2Bam; }catch(e){}

    /* XOÁ CỜ BƯỚC 2 SAU KHI ĐÃ GẮN ĐƯỢC NÚT. Bản cũ xoá ngay đầu hàm rồi mới `if(!btn)
       return` — nút chưa kịp vào DOM là phiên mất sạch đường cứu, tải lại trang cũng
       không còn nhận ra bước 2 nữa. */
    try{
        localStorage.removeItem('tn_step2_waiting');localStorage.removeItem('tn_step2_sid');
        localStorage.removeItem('tn_step2_time');
        localStorage.removeItem('tn_link_clicked');
        localStorage.removeItem('tn_step2_from');
    }catch(e){}
    /* 02/12/2026 (chủ site, chốt lại): sang link nội bộ CHƯA tính giờ — phải bấm nút CODE thì 15 giây mới chạy,
       kể cả camp "Không yêu cầu chuyển động". (Bản tự chạy ngay khi mở trang đã bỏ.) */
    };

    var _s2Btn=document.getElementById('tn-btn');
    if(_s2Btn){ _s2Gan(_s2Btn); return; }
    /* Nút chưa nằm trong DOM thì CHỜ, đừng bỏ cuộc: widget có thể gắn nút muộn hơn (web
       khách dựng lại giao diện, hoặc mount dời sang DOMContentLoaded). */
    var _s2Lan=0;
    var _s2Cho=setInterval(function(){
        var b=document.getElementById('tn-btn');
        if(b){ clearInterval(_s2Cho); _s2Gan(b); return; }
        if(++_s2Lan>40) clearInterval(_s2Cho);        // 40 x 250ms = 10 giây
    },250);
    try{ document.addEventListener('DOMContentLoaded',function(){
        var b=document.getElementById('tn-btn');
        if(b){ clearInterval(_s2Cho); _s2Gan(b); }
    }); }catch(e){}
}

/* Gỡ kẹt bước captcha — TRẢ NÚT VỀ BẤM ĐƯỢC.
   Bắt buộc phải có: khung captcha là iframe nằm trong footer web khách, rất dễ không
   tải nổi (mạng chập, tracker-blocker, CSP của khách, theme cắt mất thẻ). Bản trước
   không có lối thoát nào: nút đã bị đặt pointer-events:none và countdownStarted=true,
   nên hỏng một cái là chết cứng ở "Đang tải...", user không còn cách nào lấy mã.
   Gọi khi: quá giờ chờ iframe, quá giờ chờ giải, hoặc Turnstile báo lỗi. */
window._stCaptchaAbort=function(msg){
    if(_tsT1){clearTimeout(_tsT1);_tsT1=null;}
    if(_tsT2){clearTimeout(_tsT2);_tsT2=null;}
    if(state.captchaToken||state.codeReady)return;   // đã qua được rồi thì thôi
    var cap=document.getElementById('tn-captcha');
    var btn=document.getElementById('tn-btn');
    if(cap){cap.onload=null;cap.style.display='none';try{cap.src='about:blank';}catch(e){}}
    var _n=document.getElementById('tn-cap-note'); if(_n){_n.style.display='none';_n.textContent='';}
    if(btn){
        btn.style.display='inline-flex';
        btn.style.pointerEvents='auto';
        if(_btnHtml0)btn.innerHTML=_btnHtml0;        // giữ nguyên logo/chữ khách đã cấu hình
    }
    state.countdownStarted=false;                     // cho bấm lại từ đầu
    showToast(msg||'Không tải được xác minh, vui lòng bấm lại',5000,'warn');
};

// Global functions for onclick
window._stWidgetClick=function(){
    // 02/12/2026: đang ở trang bước 2 → bấm nút là chạy 15 giây của bước 2 (nút có thể đã bị dựng lại mất handler riêng).
    if(state.step2Mode&&typeof window._tnS2Bam==='function'){ window._tnS2Bam(); return; }
    // Block incognito/private browsing
    if(state.isIncognito){
        showToast('Bạn đang sử dụng trình duyệt ẩn danh, vui lòng tắt đi và thử lại!',4000,'warn');
        return;
    }
    // Block if keyword campaign but didn't come from Google
    if(state.googleRequired&&!state.googleVerified){
        // KHÔNG hiện referer ở đây nữa: sau khi chặn F5, referer vẫn có thể là google.com
        // (trình duyệt giữ nguyên qua lần tải lại) nên câu cũ tự mâu thuẫn — bảo "cần tìm
        // Google" trong khi đang khoe referer là Google. Nói thẳng việc user phải làm.
        showToast(state.quaNhanh?'Bạn vào web quá nhanh. Hãy quay lại Google, tự tìm từ khoá và bấm vào kết quả':'Vui lòng truy cập link nhiệm vụ',6000,'warn');
        return;
    }
    // Block if URL path doesn't match target — hiện URL đúng để user copy/navigate
    if(!state.urlPathMatched){
        var expectPath=state.targetPath||state.targetUrl||'URL đích';
        var msg='Sai trang! Cần truy cập: '+expectPath;
        showToast(msg,6000,'warn');
        return;
    }
    // Code ready → click to copy
    if(state.codeReady&&state.code){
        if(navigator.clipboard){
            navigator.clipboard.writeText(state.code).then(function(){showToast('Đã sao chép!');});
        }else{
            var t=document.createElement('textarea');t.value=state.code;document.body.appendChild(t);t.select();document.execCommand('copy');t.remove();
            showToast('Đã sao chép!');
        }
        return;
    }
    // First click: captcha (if needed) → then countdown
    if(state.sessionReady&&!state.countdownStarted){
        state.countdownStarted=true;
        var btnEl=document.getElementById('tn-btn');

        /* Ghi DẤU "đã bấm bắt đầu" ngay, nhưng KHÔNG bấm đồng hồ.
           Dấu này là thứ cho phép tự chạy tiếp khi chuyển URL nội bộ. Thiếu nó là
           user đang làm dở mà đổi trang sẽ phải bấm lại và xác minh lại từ đầu. */
        ajax('sitetop_widget_start_timer',{session_id:state.sessionId,mark:'1'},function(){});

        /* KHÔNG đặt mốc giờ ở đây nữa (sửa 03/09/2026). Trước đây gọi start_timer
           ngay khi bấm, tức mốc giờ nằm TRƯỚC captcha — đồng hồ chạy suốt lúc iframe
           tải (tối đa 12 giây) và lúc user giải captcha (tối đa 40 giây). Camp 70 giây
           có thể bị đốt hơn nửa thời lượng trước khi user kịp nhìn trang.
           Giờ mốc được đặt ở ĐÚNG lúc đồng hồ bắt đầu chạy — cả ba nhánh bên dưới
           đều đi qua _stBatDauGio(). */

        // If no Turnstile OR already solved → start countdown directly
        /* 02/12/2026 (chủ site): CHỈ xác minh ở bước 1. Trang bước 2 (khách bấm link nội bộ sang) không bắt
           giải lại — server đã ghi cờ captcha_ok cho CẢ PHIÊN từ bước 1 (TTL 2 giờ), cổng xin mã vẫn kiểm cờ đó.
           Trước đây bước 2 hiện khung xác minh lần nữa và có lúc kẹt "Đang mở xác minh…" dù Cloudflare báo
           Thành công. */
        if(!C.tsKey||state.captchaToken||state.step2Mode){
            if(btnEl){btnEl.innerHTML='<span id="tn-btn-text">Vui lòng đợi</span><span id="tn-cd"></span>';}
            _stBatDauGio();
            return;
        }

        // Load + show captcha iframe NOW (on click)
        var captcha=document.getElementById('tn-captcha');
        // Không có khung captcha (theme khách cắt mất thẻ) → KHÔNG được treo nút:
        // chạy thẳng đồng hồ. Mã vẫn phải qua kiểm tra ở server trước khi trả.
        if(!captcha){
            if(btnEl){btnEl.innerHTML='<span id="tn-btn-text">Vui lòng đợi</span><span id="tn-cd"></span>';}
            _stBatDauGio();
            return;
        }

        if(btnEl){btnEl.innerHTML='<span id="tn-btn-text">Đang tải...</span>';btnEl.style.pointerEvents='none';}
        captcha.src=C.api+'/widget-captcha/?session_id='+encodeURIComponent(state.sessionId)+'&origin='+encodeURIComponent(location.origin);
        captcha.onload=function(){
            captcha.onload=null; // Only fire once
            if(_tsT1){clearTimeout(_tsT1);_tsT1=null;}
            if(btnEl)btnEl.style.display='none';
            captcha.style.display='inline-block';
            /* Nút vừa bị ẩn để nhường chỗ cho khung xác minh. Nếu khung hiện ra mà bên
               trong trống (mạng chặn Cloudflare, tiện ích chặn quảng cáo, theme khách cắt
               mất khung) thì user nhìn vào một khoảng TRỐNG HOÀN TOÀN — tưởng widget hỏng
               hoặc tự biến mất. Một dòng chữ ở đây cho họ biết hệ thống đang làm việc và
               phải làm gì nếu chờ lâu. */
            var _note=document.getElementById('tn-cap-note');
            if(_note){_note.textContent='Đang mở xác minh… chờ lâu quá thì bấm lại nút.';_note.style.display='block';}
            /* 15 giây, KHÔNG phải 40. Bốn mươi giây nhìn vào khoảng trống là quá dài —
               user bỏ đi hoặc đi báo lỗi trước khi nút kịp quay lại. */
            _tsT2=setTimeout(function(){ window._stCaptchaAbort('Xác minh chưa hoàn tất, vui lòng bấm lại'); },15000);
        };
        // Iframe không tải nổi trong 12s (mạng chập, tracker-blocker, CSP web khách) → trả nút về.
        _tsT1=setTimeout(function(){ window._stCaptchaAbort('Không tải được xác minh, vui lòng bấm lại'); },12000);
        return;
    }
    // Chưa khớp phiên nào = KHÔNG đi qua link nhiệm vụ (vào thẳng trang đích, hoặc phiên
    // đã hết/đã dùng). Không được chạy đếm ngược — server cũng chặn (start_timer đòi visit
    // + khớp IP, get_code đòi session_id) nên đây chỉ là báo cho user biết phải làm gì.
    // Thử khớp phiên thêm 1 lần trước khi kết luận: widget có thể load TRƯỚC khi trang
    // nhiệm vụ kịp tạo visit ở tab kia. Khớp được thì wantStart tự chạy, khỏi bấm lại.
    if(!state.sessionReady){
        if(!window._stRetried){
            window._stRetried=true;
            state.wantStart=true;
            showToast('Đang xác minh nhiệm vụ...',2500);
            sendVerifyAccess('','','','');
            setTimeout(function(){ if(!state.sessionReady)_stNoTask(); },2600);
            return;
        }
        _stNoTask();
    }
};

// Không khớp được phiên nhiệm vụ nào — vào thẳng trang đích, hoặc vào SAI URL đích.
// Chỉ user về xem lại ảnh hướng dẫn trên trang nhiệm vụ, thay cho "Chưa hợp lệ!" chung
// chung. KHÔNG xoá wantStart: nếu lát nữa verify khớp được phiên thì vẫn tự chạy đếm
// ngược, user không phải bấm lại.
function _stNoTask(){
    /* Bấm nút ở đây nghĩa là CHƯA gắn được phiên cho web đang đứng. Kể cả khi phiên tìm
       thấy thuộc camp của một web KHÁC (wrong_url) thì với web này user vẫn là người
       chưa đi qua link nhiệm vụ — báo "sai Web" ở đây làm người đang đọc web bình thường
       tưởng mình vào nhầm chỗ. Nên mọi lý do đều quy về một việc: về trang nhiệm vụ.
       Câu "Truy cập sai Web" vẫn dùng, nhưng ở bước LẤY MÃ (sitetop_get_widget_code) —
       lúc đó user đã có phiên nên nói vậy mới đúng.
       Lý do chi tiết vẫn nằm ở console.warn và Telegram để chẩn đoán. */
    var msg;
    switch(state.failReason){
        case 'handoff_expired':
            msg='Phiên đã hết hạn. Vui lòng truy cập lại link nhiệm vụ'; break;
        default:
            /* Lấy tên miền từ chính site đang phục vụ widget, không gắn cứng — để bản
               clone trên tên miền khác không đi quảng cáo hộ sitetop.net. */
            msg='Vui lòng truy cập link nhiệm vụ ' + (C.api||'').replace(/^https?:\/\//,'').replace(/\/$/,'');
    }
    showToast(msg,6000,'warn');
    // In ĐỦ dữ liệu để tự chẩn đoán, khỏi phải đoán qua lại: danh sách URL server đang
    // chờ, URL trình duyệt đang đứng, và cả hai dạng đã chuẩn hoá (bỏ www, bỏ '/' cuối,
    // bỏ query) — chính là hai chuỗi mà server đem so bằng nhau.
    try{
        // Server chot chan theo TEN MIEN (bo www), KHONG so duong dan — noi long
        // 08/09/2026. Ham nay phai in dung thu server dem ra so, khong thi doc log
        // se tuong bi chan vi lech duong dan.
        var _norm=function(u){ try{var a=document.createElement('a');a.href=u;
            return a.hostname.replace(/^www\./,'').toLowerCase();
        }catch(e){return '(loi)';} };
        var _list=state.wantList&&state.wantList.length?state.wantList:(state.wantUrl?[state.wantUrl]:[]);
        console.warn('[SiteTop] Không gắn được phiên — lý do:',state.failReason||'(không rõ)',
                     state.campId?('| camp #'+state.campId):'');
        if(_list.length){
            console.warn('[SiteTop] URL server đang chờ:',_list,
                         '→ dạng so khớp:',_list.map(_norm));
        }
        console.warn('[SiteTop] URL đang đứng:',location.href,'→ dạng so khớp:',_norm(location.href));
    }catch(e){}
}

// Cleanup on page unload
window.addEventListener('beforeunload',function(){
    reportBehavior();
    clearInterval(timers.countdown);
    clearInterval(timers.heartbeat);
    clearInterval(timers.behavior);
    clearInterval(timers.presence);
});

// ================================================================
// START
// ================================================================
/* Dựng nút SỚM NHẤT CÓ THỂ.
   Bản cũ luôn chờ DOMContentLoaded. Trên web WordPress nặng (nhiều CSS/JS đồng bộ ở
   <head>) mốc đó tới muộn vài giây, trong khi bản thân đoạn mã này chỉ chạy mất ~3ms —
   đo thực tế trên trang giả lập 6.800 thẻ. Nút vì thế hiện chậm hơn hẳn mức cần thiết.

   Điều kiện duy nhất để dựng sớm: FOOTER ĐÃ CÓ trong DOM. Mã nhúng thường dán ngay
   trước </body> nên lúc script chạy footer đã sẵn sàng — dựng luôn, không chờ gì.
   Nếu mã nhúng nằm ở <head> (footer chưa tồn tại) thì vẫn chờ DOMContentLoaded như cũ,
   không thì _findFooter() trượt và nút rơi xuống cuối <body> sai chỗ. */
if(document.readyState==='loading'){
    if(document.querySelector('footer,.footer,#footer,.site-footer,.footer-wrapper,.footer-area,#colophon,[role=contentinfo]')) init();
    else document.addEventListener('DOMContentLoaded',init);
}else{
    init();
}
})();
