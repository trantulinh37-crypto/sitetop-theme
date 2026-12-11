<?php
/**
 * SiteTop.net V2 - Theme Functions
 * Hệ thống rút gọn link kiếm tiền
 * 
 * Mapped from CLAUDE.md: prefix taskify_ → sitetop_
 * Traffic: keyword (1step/2step/nocode) + direct (bỏ social)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'SITETOP_VERSION', '2.6.6' );
define( 'SITETOP_DIR', get_template_directory() );
define( 'SITETOP_URL', get_template_directory_uri() );
define( 'SITETOP_PREFIX', 'sitetop_' );
// Cầu nối .net ⇄ .one (07/10/2026): site này là NGUỒN (có camp, có widget) — xem includes/cau-noi-net-one.php
define( 'SITETOP_CN_VAI_TRO', 'nguon' );
// Đổi mỗi lần thay file logo. Ảnh logo bị Cloudflare cache 7 ngày (max-age=604800)
// nên ghi đè file thôi là user vẫn thấy logo cũ — ?v= đổi cache key để ăn ngay.
define( 'SITETOP_LOGO_VER', '20260808' );
// Bàn giao nhiệm vụ (bấm Copy URL đích) có hiệu lực bao lâu. User đọc trang nhiệm vụ
// rồi mở tab mới dán URL — 15 phút là thoải mái, onsite chỉ 70–150s.
define( 'SITETOP_HANDOFF_TTL', 15 * MINUTE_IN_SECONDS );
/* Vắng nhịp hiện diện quá ngần này giây = user đã rời hẳn website → đếm lại từ
   đầu. Nhịp gửi 10 giây/lần, nên 30 giây là bỏ lỡ 3 nhịp — đủ rộng để chuyển
   URL nội bộ hay mạng chập chờn không bị tính oan. */
/* 90 giây, KHÔNG phải 30. Nhịp gửi 10 giây/lần, nhưng trình duyệt bóp nhịp của
   tab đang ẩn xuống còn khoảng 1 lần/phút — để ngưỡng 30 giây thì mọi tab bị ẩn
   một lát đều bị tính là bỏ đi và xoá sạch tiến trình, dù user vẫn đang làm.
   Tín hiệu chính xác là pagehide (SITETOP_AWAY_GAP), mốc này chỉ là lưới đỡ. */
define( 'SITETOP_PRESENCE_GAP', 90 );
/* Rời trang quá ngần này giây thì coi như đã đi hẳn — đếm lại và bắt xác minh.
   Mốc này dùng tín hiệu pagehide của trình duyệt nên chính xác tới từng giây,
   khác SITETOP_PRESENCE_GAP vốn phải nới rộng vì nhịp chỉ gửi 10 giây/lần. */
define( 'SITETOP_AWAY_GAP', 10 );
/* Mỗi IP chỉ được bấm "Báo lỗi mã" một lần trong ngần này giây. Khoá theo IP,
   không theo nhiệm vụ hay từ khoá — đổi camp hay tải lại trang không gỡ được. */
define( 'SITETOP_REPORT_GAP', 5 * MINUTE_IN_SECONDS );

/* Khoá vì dùng trình duyệt ẨN DANH — 30 phút, nhẹ hơn hẳn 12 giờ của proxy/VPN.
   Ẩn danh chỉ là lách luật, không phải gian lận có tổ chức; và bộ nhận diện ẩn danh
   là suy đoán nên có thể bắt nhầm — phạt nặng người bị nhầm là không đáng.
   Proxy, fake IP, 1.1.1.1 dùng SITETOP_IP_KHOA_GIO bên dưới, KHÔNG dùng hằng số này. */
define( 'SITETOP_ANDANH_BLOCK_MINUTES', 30 );

/* Khoá IP tự động — 12 giờ cho MỌI khoá ghi vào ip_reputation (chủ site rút từ 24
   xuống 12 ngày 19/09/2026, cả hai loại):
   - gian lận hành vi lặp lại (behavior-analytics.php) → trang "IP của bạn đang bị tạm
     khoá". Trang đó in số giờ từ CHÍNH hằng số này — bản cũ ghi cứng "24" ở hai nơi
     riêng rẽ, sửa sót một nơi là trang hứa một đằng, khoá chạy một nẻo.
   - VPN / proxy / 1.1.1.1 (ip-fraud.php) → trang VPN/Proxy (trang này không hứa số giờ).
     Ở đây hằng số còn quyết định thời gian nhớ kết quả ip-api BỊ GẮN CỜ — xem chú thích
     trong sitetop_check_ip_api(), thiếu vế đó thì khoá 12 giờ vẫn chặn 24 giờ. */
define( 'SITETOP_IP_KHOA_GIO', 12 );

// Disable external wp-cron.php hits (prevents DDoS abuse via cron endpoint)
// WordPress will run cron internally on page loads instead
if ( ! defined( 'DISABLE_WP_CRON' ) ) {
    define( 'DISABLE_WP_CRON', true );
}

/* ============================================================
   WIDGET.JS - Serve widget khi request match
   Cách 1: /?sitetop_widget=js (luôn hoạt động)
   Cách 2: /widget.js (cần .htaccess rewrite)
   ============================================================ */
/* Phục vụ widget SỚM ─ 22/08/2026
   ------------------------------------------------------------------
   /top.js và /widget.js chỉ cần: option của theme, $wpdb, và các hàm trong
   includes/ (đã nạp xong ở cuối functions.php). Chúng KHÔNG cần gì từ chuỗi
   hook 'init' — nơi WordPress core và mọi plugin đăng ký post type, taxonomy,
   rewrite, widget... Chạy ở 'after_setup_theme' cắt được toàn bộ phần đó khỏi
   đường phục vụ widget, tức nút trên web khách hiện sớm hơn.

   Bản xử lý ở 'init' bên dưới GIỮ NGUYÊN làm lưới an toàn: nếu vì lý do nào đó
   hàm chưa sẵn sàng ở đây, request vẫn đi tiếp và được phục vụ như cũ. */
add_action( 'after_setup_theme', function() {
    if ( ! function_exists( 'sitetop_serve_widget_js' ) ) return;
    $uri = trim( parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
    $is_widget = ( $uri === 'widget.js' || $uri === 'top.js' )
        || ( isset( $_GET['sitetop_widget'] ) && $_GET['sitetop_widget'] === 'js' );
    if ( $is_widget ) {
        sitetop_serve_widget_js(); // hàm này tự exit sau khi xuất JS
    }
}, 99 );

/* ============================================================
   FULL PAGE SCRIPT — /js/full-page-script.js
   Đoạn mã Cách 3 trong tab API. Không có nội dung động (mọi cấu hình
   do TRANG NHÚNG khai báo), nên chỉ là file .js tĩnh trong theme được
   phục vụ ở đường dẫn /js/ — docroot production không sửa được từ đây,
   deploy chỉ đẩy thư mục theme.

   Phục vụ SỚM ở after_setup_theme vì file không cần gì từ chuỗi 'init'.
   ============================================================ */
function sitetop_serve_full_page_script() {
    $file = SITETOP_DIR . '/assets/js/full-page-script.js';
    if ( ! is_readable( $file ) ) {
        status_header( 404 );
        header( 'Content-Type: application/javascript; charset=UTF-8' );
        echo '/* SiteTop: thiếu full-page-script.js */';
        exit;
    }

    $js   = file_get_contents( $file );
    $etag = '"' . md5( $js ) . '"';

    header( 'Content-Type: application/javascript; charset=UTF-8' );
    header( 'Access-Control-Allow-Origin: *' );
    /* `private` BẮT BUỘC — giống widget.js: bỏ ra là Cloudflare tự áp Browser Cache
       TTL của nó và web khách ôm bản cũ hàng giờ. `no-cache` vẫn cho trình duyệt giữ
       bản sao nhưng bắt hỏi lại server mỗi lần → nhận 304 vài trăm byte nếu không đổi. */
    header( 'Cache-Control: private, no-cache, must-revalidate' );
    header( 'ETag: ' . $etag );

    /* So ETag phải bỏ tiền tố W/ (ETag yếu): LiteSpeed/Cloudflare nén xong là đổi ETag
       mạnh thành yếu, trình duyệt gửi lại đúng bản yếu đó — so thẳng chuỗi thì không bao
       giờ khớp. (Đo 01/09/2026: widget.js đang dính đúng lỗi này, trả về nguyên 93KB mỗi
       lần thay vì 304.) */
    $inm = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( $_SERVER['HTTP_IF_NONE_MATCH'] ) : '';
    if ( strpos( $inm, 'W/' ) === 0 ) $inm = substr( $inm, 2 );
    if ( $inm !== '' && $inm === $etag ) {
        status_header( 304 );
        exit;
    }

    echo $js;
    exit;
}

add_action( 'after_setup_theme', function() {
    $uri = trim( parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
    if ( $uri === 'js/full-page-script.js' ) {
        sitetop_serve_full_page_script();
    }
}, 99 );


add_action( 'init', function() {
    // Query param: /?sitetop_widget=js
    if ( isset( $_GET['sitetop_widget'] ) && $_GET['sitetop_widget'] === 'js' ) {
        sitetop_serve_widget_js();
    }
    // Direct URI: /widget.js (when .htaccess passes to WP)
    $uri = trim( parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
    if ( $uri === 'widget.js' || $uri === 'top.js' ) { // /top.js: alias NGẮN cho mã nhúng camp mới; /widget.js giữ nguyên cho mã cũ.
        sitetop_serve_widget_js();
    }
    // /widget-captcha/ → serve captcha iframe
    if ( $uri === 'widget-captcha' || strpos( $uri, 'widget-captcha' ) === 0 ) {
        include SITETOP_DIR . '/page-widget-captcha.php';
    }
    // /widget-bridge/ → cấp session_id (localStorage + cookie sitetop_sid) cho widget của
    // SITE NGUỒN nhúng trên trang đích — thiếu endpoint này thì widget nguồn không bao giờ khớp
    // được phiên sitetop bằng session (chỉ còn IP) → mã dễ bị hệ thống khác cấp nhầm.
    if ( $uri === 'widget-bridge' || strpos( $uri, 'widget-bridge' ) === 0 ) {
        include SITETOP_DIR . '/page-widget-bridge.php';
        exit;
    }
}, 0 );

/* ============================================================
   LOGO - One-time migration: trỏ logo widget/brand sang ảnh
   trong theme. Đổi $ver nếu thay ảnh lần nữa (giữ nguyên $ver thì
   admin vẫn đổi được logo qua Cài đặt TT → Icon URL bình thường).
   ============================================================ */
add_action( 'init', function() {
    $ver = 'sitetop-logo-20261014g';   // 14/10/2026: icon nút lấy mã theo ảnh chủ site gửi; bản b = viền mảnh sắc cạnh thay bóng mờ
    if ( get_option( 'sitetop_logo_version' ) !== $ver ) {
        update_option( 'sitetop_widget_icon', sitetop_logo_url( 'sitetop-logo.png' ) );
        update_option( 'sitetop_logo_version', $ver );
    }
} );

/* Mốc bật chốt bàn giao nhiệm vụ. Ghi 1 lần ở request đầu sau khi deploy; visit tạo
   TRƯỚC mốc này được miễn chốt để không cắt ngang người đang làm dở. */
add_action( 'init', function() {
    if ( ! get_option( 'sitetop_handoff_gate_since' ) ) {
        update_option( 'sitetop_handoff_gate_since', time() );
    }
} );

/* ============================================================
   CAMPAIGN — NHIỀU URL ĐÍCH
   destination_urls lưu JSON mảng: ["https://a.com/x","https://b.com/y"].
   URL đầu tiên đồng thời ghi vào target_url để mọi chỗ hiển thị/thống kê/email
   đang đọc target_url vẫn chạy như cũ, không phải sửa 78 chỗ.
   Xác thực: URL hiện tại phải TRÙNG một trong các URL đã thêm (so cả domain lẫn
   đường dẫn, bỏ qua www / '/' cuối / query). Vào trang khác cùng domain vẫn báo lỗi.
   ============================================================ */

/**
 * Referer này có đúng là GOOGLE.COM không.
 *
 * Chủ site chốt (15/08/2026): camp từ khoá chỉ nhận google.com và google.com.vn — tức
 * tìm từ khoá thẳng trên Google Chrome. Ngoài ra không nhận:
 *   - công cụ khác: Cốc Cốc, Bing, Yahoo, DuckDuckGo, Yandex, Brave, Baidu…
 *   - tên miền Google của nước khác: google.co.uk, google.de, google.co.jp…
 * Chrome gõ từ khoá ở thanh địa chỉ đi tới www.google.com/search nên vẫn tính.
 *
 * So khớp THEO ĐUÔI với dấu chấm phía trước, nên "google.com.evil.net" không qua mặt
 * được — ai cũng mua được evil.net rồi tạo tên miền con đó để giả làm Google.
 *
 * @param string $host Host của referer.
 * @return bool
 */
function sitetop_is_google_referer( $host ) {
    $host = strtolower( trim( (string) $host ) );
    if ( $host === '' ) return false;

    /* Thanh tìm kiếm của Chrome / ứng dụng Google trên Android không cho referer là
       trang web, mà là địa chỉ ứng dụng dạng android-app://<tên gói>. Gõ từ khoá ở
       thanh đó rồi bấm kết quả là đi đúng đường Google, nên phải tính. */
    $apps = array(
        'com.google.android.googlequicksearchbox', // ứng dụng Google / ô tìm kiếm màn hình chính
        'com.android.chrome',                      // Chrome
        'com.chrome.beta', 'com.chrome.dev', 'com.chrome.canary',
    );
    if ( in_array( $host, $apps, true ) ) return true;

    foreach ( array( 'google.com', 'google.com.vn' ) as $g ) {
        if ( $host === $g || substr( $host, - ( strlen( $g ) + 1 ) ) === '.' . $g ) return true;
    }
    return false;
}

/**
 * Thêm https:// khi chuỗi THIẾU giao thức — CHỈ để phân tích, KHÔNG để lưu hay hiển thị.
 *
 * Camp Direct được khai URL gọn "tm68.top" (chủ site chốt 21/09/2026) và chuỗi đó được lưu
 * NGUYÊN VĂN để chỗ nhập lẫn trang nhiệm vụ hiện đúng như khách gõ. Nhưng parse_url() gặp
 * chuỗi không có giao thức thì coi cả chuỗi là ĐƯỜNG DẪN và trả host RỖNG — mà host rỗng
 * nghĩa là cổng so khớp trượt hết, user làm đúng vẫn không được cấp mã. Nên mọi phép phân
 * tích URL đều đi qua đây trước.
 *
 * Chuỗi đã có dấu ':' thì trả nguyên: "https://a.com" giữ nguyên, còn "javascript:..." phải
 * để y vậy cho chốt kiểm giao thức bên dưới chặn — thêm https:// vào là biến nó thành URL
 * hợp lệ trỏ tới host khác.
 */
function sitetop_them_scheme( $url ) {
    $u = trim( (string) $url );
    if ( $u === '' ) return '';
    if ( strpos( $u, '//' ) === 0 ) return 'https:' . $u;   // //a.com (protocol-relative)
    if ( strpos( $u, ':' ) !== false ) return $u;
    /* Phần tên miền PHẢI có dấu chấm mới thêm giao thức. Thiếu chốt này thì một chuỗi gõ
       nhầm ("khong-phai-url") cũng thành host hợp lệ, trong khi trước nay nó cho host RỖNG
       — nới rộng hơn mức cần, và làm camp có URL hỏng bị coi như có thêm một tên miền. */
    if ( ! preg_match( '#^[^/?\#]*\.[^/?\#]#', $u ) ) return $u;
    return 'https://' . $u;
}

/** Host của URL, bỏ www, hạ chữ thường. Hiểu cả URL khai gọn (xem sitetop_them_scheme). */
function sitetop_host_of( $url ) {
    $host = parse_url( sitetop_them_scheme( $url ), PHP_URL_HOST );
    return $host ? preg_replace( '/^www\./', '', strtolower( $host ) ) : '';
}

/** Danh sách URL đích của camp. Camp cũ chưa có mảng thì rơi về target_url. */
function sitetop_campaign_destinations( $campaign ) {
    $raw = is_object( $campaign ) ? ( $campaign->destination_urls ?? '' ) : '';
    $list = array();
    if ( $raw ) {
        $decoded = json_decode( (string) $raw, true );
        if ( is_array( $decoded ) ) {
            foreach ( $decoded as $u ) {
                $u = trim( (string) $u );
                if ( $u !== '' ) $list[] = $u;
            }
        }
    }
    if ( ! $list ) {
        $main = trim( (string) ( $campaign->target_url ?? '' ) );
        if ( $main !== '' ) $list[] = $main;
    }
    return $list;
}

/** Chuẩn hoá URL để so khớp: host (bỏ www) + path (bỏ '/' cuối). Bỏ qua query/hash. */
function sitetop_url_key( $url ) {
    $url = sitetop_clean_url_text( $url );
    $host = sitetop_host_of( $url );
    if ( $host === '' ) return '';
    $path = (string) parse_url( sitetop_them_scheme( $url ), PHP_URL_PATH );
    // Chỉ gọt ĐUÔI path: khoảng trắng thật, %20 (dấu cách đã mã hoá) và dấu '/'.
    // URL trong DB dính dấu cách/xuống dòng thừa làm khoá lệch đúng 1 ký tự VÔ HÌNH —
    // nhìn hai URL y hệt nhau mà so vẫn false, user bị báo "sai URL" không hiểu vì sao.
    // KHÔNG đụng %20 nằm giữa đường dẫn: đó là ký tự có nghĩa của URL.
    $path = preg_replace( '/(?:%20|\s|\/)+$/i', '', $path );
    if ( $path === '' ) $path = '/';
    return $host . strtolower( $path );
}

/**
 * Bỏ ký tự vô hình quanh URL trước khi phân tích.
 *
 * Dán URL từ Word/Zalo/Excel hay kéo theo khoảng trắng không ngắt (U+00A0), ký tự
 * rộng-0 (U+200B–U+200D, U+FEFF) hoặc xuống dòng. parse_url() gặp chúng thì trả host
 * rỗng hoặc dính vào path, khiến so khớp hỏng mà nhìn bằng mắt không thấy gì sai.
 *
 * @param string $url
 * @return string
 */
function sitetop_clean_url_text( $url ) {
    $url = (string) $url;
    $url = str_replace( array( "\xC2\xA0", "\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xEF\xBB\xBF" ), ' ', $url );
    return trim( $url );
}

/**
 * URL hiện tại có thuộc một trong các TÊN MIỀN đích đã thêm không.
 *
 * NỚI LỎNG 08/09/2026 (chủ site chốt, đã chạy thử trên sitetop.one từ 05/09):
 * chỉ so TÊN MIỀN, bỏ qua đường dẫn. Camp đặt https://khach.com/ thì user đứng ở
 * https://khach.com/abc hay /vi-vn/ đều hợp lệ; khác tên miền vẫn chặn.
 *
 * Vì sao nới: bản cũ so cả đường dẫn nên mâu thuẫn với chính luồng 2 bước — camp
 * 2 bước BẮT BUỘC user rời trang đích sang trang khác cùng site, trang đó không nằm
 * trong danh sách nên bị kêu "sai URL" ngay giữa lúc user đang làm đúng. Và nhiều web
 * khách tự chuyển hướng (sang /vi-vn/, sang bản mobile) làm người làm đúng bị chặn oan.
 *
 * TÊN MIỀN CON: KHÔNG mở. Lịch sử quyết định bên sitetop.one, ghi lại để đừng ai
 * "mở lại cho tiện": mở mọi cấp → siết còn một cấp → ĐÓNG HẲN. Cần nhận một tên miền
 * con nào thì khai THẲNG tên miền đó vào danh sách URL đích của chiến dịch.
 *
 * 'www.' KHÔNG tính là tên miền con: sitetop_host_of() gột nó ở CẢ HAI VẾ nên
 * www.khach.com và khach.com là MỘT. Đừng gỡ chỗ gột đó — gỡ là chặn oan gần như
 * mọi khách vào bằng www.
 */
function sitetop_campaign_allows_url( $campaign, $current_url ) {
    $host = sitetop_host_of( sitetop_clean_url_text( $current_url ) );
    if ( $host === '' ) return false;
    foreach ( sitetop_campaign_destinations( $campaign ) as $u ) {
        $dest = sitetop_host_of( sitetop_clean_url_text( $u ) );
        if ( $dest === '' ) continue;
        // So ĐÚNG BẰNG tên miền. Không có nhánh hậu tố nào — mọi tên miền con đều
        // rơi xuống return false. Nhờ vậy khach.com.evil.net và notkhach.com bị chặn
        // đơn giản vì khác chuỗi, không cần luật chống giả mạo riêng.
        if ( $host === $dest ) return true;
    }
    return false;
}

/**
 * CAMP 2 BƯỚC CHÉO TÊN MIỀN — user đã xong bước 1 ở Web A, nay đứng ở Web B.
 *
 * Chạy trên sitetop.one từ 18/09/2026, chủ site test đạt rồi mới chuyển sang .net.
 * Luồng chủ site yêu cầu:
 *   Web A → đủ 70s → hiện ảnh hướng dẫn → bấm sang Web B → CHỈ 15s → hiện mã.
 * Trước đây sang Web B là phải chạy lại trọn 70s.
 *
 * VÌ SAO TRƯỚC ĐÂY WEB B CHẠY LẠI 70s (đã lần đủ, không đoán):
 *   - Cờ "đang ở bước 2" của widget nằm trong localStorage, mà localStorage RIÊNG
 *     từng tên miền — ghi ở Web A thì sang Web B đọc không thấy.
 *   - Chốt dự phòng phía máy chủ đòi CÙNG tên miền với URL đích đầu tiên.
 *   → widget ở Web B tưởng là lượt mới, hiện nút, bấm là start_timer đặt lại
 *     created_at → đếm lại 70s.
 *   Mọi khâu PHÍA SAU đã sẵn sàng cho chéo tên miền: target_visited_at chỉ ghi lần
 *   đầu (COALESCE) nên start_timer(step2) vẫn tính đủ công bước 1, get_code cấp mã
 *   bình thường. Chỉ thiếu đúng việc máy chủ NHẬN RA user đang ở bước 2 — hàm này.
 *
 * Định nghĩa (đúng theo lời chủ site):
 *   Web A = tên miền của URL đích ĐẦU TIÊN (target_url) — nơi chạy 70s.
 *   Web B = một tên miền KHÁC Web A, nằm trong danh sách "+ Thêm URL đích".
 *
 * Trả true khi và chỉ khi ĐỦ CẢ SÁU điều kiện:
 *   1. camp 2 bước;
 *   2. lượt đã từng đứng đúng web đích (url_matched);
 *   3. bước 1 được làm ở Web A ($host_buoc1 === Web A);
 *   4. đang đứng ở web KHÁC Web A;
 *   5. web đó có trong danh sách URL đích (tức là một Web B);
 *   6. đã đủ giờ bước 1.
 *
 * ĐIỀU KIỆN 3 LÀ CHỐT GIỮ LOGIC CŨ. Web B cũng là URL đích nên ai vào thẳng Web B
 * làm bước 1 ở đó vẫn hợp lệ như xưa. Không có điều kiện này, người đó đủ 70s ở B
 * là tự nhảy sang nhánh 15s mà không cần bấm link bước 2 — đổi luồng cũ của họ.
 * Có nó thì họ chạy y nguyên như trước.
 *
 * Hỏng mềm: $host_buoc1 rỗng (transient bị xoá cache) → trả false → rơi về đúng
 * luồng cũ. Không bao giờ vì thiếu dữ liệu mà cấp nhầm.
 *
 * @param object $visit      Lượt truy cập (cần traffic_type, url_matched, target_url,
 *                           destination_urls, onsite_time).
 * @param string $client_url URL user đang đứng.
 * @param string $host_buoc1 Tên miền nơi làm bước 1 (ghi lúc url_matched bật lần đầu).
 * @param int    $troi_giay  Số giây đã trôi của bước 1 (tính từ created_at).
 * @return bool
 */
function sitetop_buoc2_cheo_web( $visit, $client_url, $host_buoc1, $troi_giay ) {
    if ( ! is_object( $visit ) ) return false;
    if ( ( $visit->traffic_type ?? '' ) !== '2step' ) return false;               // (1)
    if ( empty( $visit->url_matched ) ) return false;                             // (2)
    $host_a   = sitetop_host_of( sitetop_clean_url_text( $visit->target_url ?? '' ) );
    $host_now = sitetop_host_of( sitetop_clean_url_text( $client_url ) );
    if ( $host_a === '' || $host_now === '' ) return false;
    if ( (string) $host_buoc1 !== $host_a ) return false;                         // (3)
    if ( $host_now === $host_a ) return false;                                    // (4)
    $la_web_b = false;                                                            // (5)
    foreach ( sitetop_campaign_destinations( $visit ) as $d ) {
        if ( sitetop_host_of( sitetop_clean_url_text( $d ) ) === $host_now ) { $la_web_b = true; break; }
    }
    if ( ! $la_web_b ) return false;
    // (6) Cùng ngưỡng với khối nhận diện bước 2 sẵn có: onsite_time - 5, tối thiểu 10.
    $req = max( (int) ( $visit->onsite_time ?? 70 ) - 5, 10 );
    return (int) $troi_giay >= $req;
}

/**
 * Camp 2 bước có URL đích ở TỪ HAI tên miền trở lên — chỉ những camp này mới có Web B.
 *
 * Riêng .net (18/09/2026): site đông (~40.000 lượt/ngày) và không có object cache, mỗi
 * transient là hai hàng trong wp_options. Chỉ camp có Web B mới cần dấu "nơi làm bước 1"
 * (sitetop_s1host_), nên đọc/ghi dấu đó CHỈ cho những camp này — camp một tên miền, tức
 * gần như toàn bộ traffic, không phải trả thêm truy vấn nào.
 * Không đổi quyết định: camp một tên miền thì sitetop_buoc2_cheo_web() vốn luôn false
 * (điều kiện 5 cần một tên miền đích KHÁC Web A).
 *
 * @param object $visit
 * @return bool
 */
function sitetop_camp_co_web_b( $visit ) {
    if ( ! is_object( $visit ) || ( $visit->traffic_type ?? '' ) !== '2step' ) return false;
    $hosts = array();
    foreach ( sitetop_campaign_destinations( $visit ) as $u ) {
        $h = sitetop_host_of( sitetop_clean_url_text( $u ) );
        if ( $h !== '' ) $hosts[ $h ] = true;
    }
    return count( $hosts ) > 1;
}

/** Path của URL đích thuộc domain đang xét — dùng để hiển thị/ghi log, không dùng để chặn. */
function sitetop_normalize_dest_path( $campaign, $domain ) {
    foreach ( sitetop_campaign_destinations( $campaign ) as $u ) {
        if ( sitetop_host_of( $u ) === $domain ) {
            return rtrim( parse_url( sitetop_them_scheme( $u ), PHP_URL_PATH ) ?: '/', '/' );
        }
    }
    return '/';
}

/**
 * Chuẩn hoá danh sách URL người dùng nhập → mảng sạch để lưu.
 * Bỏ dòng rỗng, bỏ URL sai định dạng, bỏ trùng (so theo cả URL đầy đủ).
 * Trả array('urls'=>[], 'error'=>'') — error khác rỗng thì đừng lưu.
 *
 * @param mixed $input
 * @param bool  $giu_khai_gon CHỈ camp Direct bật (chủ site chốt 21/09/2026): khách khai gọn
 *                            "tm68.top" thì LƯU ĐÚNG như vậy — chỗ nhập và trang nhiệm vụ
 *                            phải hiện y như khách gõ, không tự độn https:// vào.
 *                            Mặc định false = y nguyên hành vi cũ cho Search/Social.
 */
function sitetop_sanitize_destination_urls( $input, $giu_khai_gon = false ) {
    if ( ! is_array( $input ) ) $input = array( $input );
    $urls = array(); $da_co = array();
    foreach ( $input as $raw ) {
        $goc = trim( (string) $raw );
        if ( $goc === '' ) continue;                     // dòng để trống thì bỏ qua, không báo lỗi
        /* KIỂM trên bản đầy đủ (tự thêm https:// nếu thiếu), còn LƯU thì có thể là bản gọn
           — xem $luu bên dưới. Không giao việc thêm giao thức cho esc_url_raw() vì nó thêm
           HTTP://, trong khi khách Direct gõ trống giao thức thì gần như luôn là https. */
        $u = esc_url_raw( $giu_khai_gon ? sitetop_them_scheme( $goc ) : $goc );
        $scheme = $u ? strtolower( (string) parse_url( $u, PHP_URL_SCHEME ) ) : '';
        $host   = sitetop_host_of( $u );
        // esc_url_raw tự thêm http:// nên "abcxyz" thành "http://abcxyz" và lọt qua
        // FILTER_VALIDATE_URL. Bắt buộc host phải có dấu chấm (domain thật) mới nhận,
        // không thì một lỗi gõ phím trở thành domain được chấp nhận lấy mã.
        if ( ! $u || ! filter_var( $u, FILTER_VALIDATE_URL )
             || ! in_array( $scheme, array( 'http', 'https' ), true )
             || $host === '' || strpos( $host, '.' ) === false
             || ! preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/i', $host ) ) {
            return array( 'urls' => array(), 'error' => 'URL không hợp lệ: ' . esc_html( substr( (string) $raw, 0, 80 ) ) );
        }
        /* Bản LƯU. Camp Direct khai gọn thì cắt đúng phần giao thức vừa thêm ra khỏi URL ĐÃ
           KIỂM (không lưu chuỗi thô của khách), và chỉ nhận khi bản gọn vẫn cho ra ĐÚNG tên
           miền đó — cổng so khớp không bao giờ được hỏng vì chuyện hiển thị. */
        $luu = $u;
        if ( $giu_khai_gon && strpos( $goc, ':' ) === false && strpos( $goc, '//' ) !== 0 ) {
            $gon = preg_replace( '#^https?://#i', '', $u );
            if ( $gon !== '' && sitetop_host_of( $gon ) === $host ) $luu = $gon;
        }
        // Bỏ trùng so theo bản ĐẦY ĐỦ: khai "tm68.top" và "https://tm68.top" là một.
        $khoa = strtolower( $u );
        if ( ! in_array( $khoa, $da_co, true ) ) { $da_co[] = $khoa; $urls[] = $luu; }
    }
    if ( ! $urls ) return array( 'urls' => array(), 'error' => 'Vui lòng nhập ít nhất 1 URL đích' );
    if ( count( $urls ) > 20 ) return array( 'urls' => array(), 'error' => 'Tối đa 20 URL đích' );
    return array( 'urls' => $urls, 'error' => '' );
}

/** URL ảnh logo kèm ?v= chống cache CDN. Dùng cho mọi chỗ trỏ tới assets/img logo. */
/* ============================================================
   CHỐT KỲ CHO LỆNH RÚT TIỀN (31/08/2026)
   Thêm period_start / period_end vào bảng withdrawals.

   VÌ SAO CẦN: trước đây kỳ được SUY RA lúc xem chi tiết, lấy lệnh rút liền trước
   theo status IN ('completed','approved','pending','cancelled'). Nhưng còn hai
   trạng thái nữa là 'rejected' và 'refunded' KHÔNG nằm trong danh sách đó. Nên mỗi
   lần admin từ chối một lệnh, kỳ của lệnh KẾ TIẾP tự nới rộng ra, nuốt luôn các lượt
   vốn thuộc lệnh bị từ chối — số liệu soi gian lận của lệnh sau bị thổi phồng và
   mức rủi ro chấm sai theo.

   Chốt cứng hai mốc lúc tạo lệnh thì kỳ không đổi nữa dù trạng thái về sau ra sao.
   Bù dữ liệu cũ bằng đúng phép suy ra hiện hành để các lệnh đã có vẫn xem được.
   ============================================================ */
add_action( 'init', function() {
    if ( get_option( 'sitetop_migration_wd_period_v1' ) ) return;

    global $wpdb;
    $p     = $wpdb->prefix . 'sitetop_';
    $table = $p . 'withdrawals';

    $exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) );
    if ( ! $exists ) { update_option( 'sitetop_migration_wd_period_v1', time() ); return; }

    $wpdb->hide_errors();
    $co = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
    if ( ! in_array( 'period_start', $co, true ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN period_start DATETIME NULL DEFAULT NULL" );
    }
    if ( ! in_array( 'period_end', $co, true ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN period_end DATETIME NULL DEFAULT NULL" );
    }
    $co = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
    if ( ! in_array( 'period_start', $co, true ) || ! in_array( 'period_end', $co, true ) ) {
        $wpdb->show_errors();
        return; // ALTER hỏng (thiếu quyền) — KHÔNG đặt cờ, lần sau thử lại
    }

    /* Bù dữ liệu cũ. period_end = created_at. period_start = created_at của lệnh liền
       trước CÙNG USER (mọi trạng thái), không có thì lấy lượt truy cập đầu tiên. */
    $wpdb->query( "UPDATE {$table} SET period_end = created_at WHERE period_end IS NULL" );
    $wpdb->query(
        "UPDATE {$table} w SET w.period_start = COALESCE(
            (SELECT MAX(p.created_at) FROM (SELECT id,user_id,created_at FROM {$table}) p
              WHERE p.user_id = w.user_id AND p.id < w.id),
            (SELECT MIN(v.created_at) FROM {$p}shortlink_visits v WHERE v.user_id = w.user_id)
         ) WHERE w.period_start IS NULL"
    );
    $wpdb->show_errors();
    update_option( 'sitetop_migration_wd_period_v1', time() );
}, 21 );

/* ============================================================
   MIGRATION — dấu vết xoá link của user  (01/09/2026)
   ------------------------------------------------------------
   User được tự xoá link của mình, nhưng xoá MỀM: bản ghi ở lại
   nguyên vẹn cùng toàn bộ lượt truy cập và tiền đã kiếm, vì đó là
   chứng từ đối soát của admin. Chỉ đổi status thành 'deleted' —
   đúng giá trị admin vẫn dùng sẵn ở tab Shortlink.

   Hai cột này để admin phân biệt được AI xoá và xoá LÚC NÀO; thiếu
   chúng thì link user tự xoá lẫn với link admin xoá, không truy ra được.
   ============================================================ */
add_action( 'init', function() {
    if ( get_option( 'sitetop_migration_sl_deleted_v1' ) ) return;

    global $wpdb;
    $table = $wpdb->prefix . 'sitetop_user_shortlinks';

    $exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) );
    if ( ! $exists ) { update_option( 'sitetop_migration_sl_deleted_v1', time() ); return; }

    $wpdb->hide_errors();
    $co = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
    if ( ! in_array( 'deleted_at', $co, true ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL" );
    }
    if ( ! in_array( 'deleted_by', $co, true ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN deleted_by BIGINT(20) UNSIGNED NULL DEFAULT NULL" );
    }
    $co = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
    $wpdb->show_errors();
    if ( ! in_array( 'deleted_at', $co, true ) || ! in_array( 'deleted_by', $co, true ) ) {
        return; // ALTER hỏng (thiếu quyền) — KHÔNG đặt cờ, lần sau thử lại
    }
    update_option( 'sitetop_migration_sl_deleted_v1', time() );
}, 21 );


/**
 * Khoá cho Liên kết nhanh (/st) — TÁCH RIÊNG khỏi API token thật.
 *
 * Liên kết nhanh là URL bấm được nên nội dung của nó luôn công khai: ai nhận được
 * cũng đọc được. Trước đây nó mang chính API token, nghĩa là token bị phơi ra và
 * kẻ nhặt được dùng luôn cho /api. Khoá này CHỈ chạy được ở /st, không dùng được
 * cho bất kỳ endpoint nào khác, nên lộ cũng không mở thêm được gì.
 *
 * Sinh lần đầu khi cần, lưu ở user meta sitetop_quick_key.
 */
function sitetop_get_quick_key( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id <= 0 ) return '';
    $k = get_user_meta( $user_id, 'sitetop_quick_key', true );
    if ( ! $k ) {
        $k = wp_generate_password( 24, false );
        update_user_meta( $user_id, 'sitetop_quick_key', $k );
    }
    return $k;
}

function sitetop_logo_url( $file ) {
    /* Bám theo thời điểm sửa file thay vì hằng số phải tự tay nâng: 29/08/2026 đã đổi
       ảnh logo mà quên nâng SITETOP_LOGO_VER, kết quả là máy chủ vẫn phục vụ file cũ
       cho khách dù git đã kéo file mới về. Dùng filemtime thì đổi file là URL tự đổi.
       Không có file (đường dẫn sai) thì lùi về hằng số cũ. */
    $path = SITETOP_DIR . '/assets/img/' . $file;
    $ver  = file_exists( $path ) ? filemtime( $path ) : SITETOP_LOGO_VER;
    return SITETOP_URL . '/assets/img/' . $file . '?v=' . $ver;
}

/**
 * Bộ ảnh theo mật độ điểm ảnh cho icon nút LẤY MÃ (14/10/2026, chủ site: "logo khi cài web khách phải nét").
 * Nút tròn 50px = viền 2px + khe 1px (CSS) + phần nội dung 44px → ảnh 44/88/132/176px cho DPR 1–4 (srcset) để
 * trình duyệt KHÔNG phải thu nhỏ ảnh 256px nữa (tỷ lệ lẻ làm mềm dấu ST). Ảnh nút CHỈ có dấu ST, nền trong suốt
 * (sitetop-logo-nut-*.png); đĩa trắng, viền, khe do CSS vẽ nên nét ở mọi DPR. Chỉ áp cho icon mặc định của theme
 * (sitetop-logo.png); admin đặt Icon URL khác thì trả rỗng → widget dùng src như cũ.
 */
function sitetop_widget_icon_srcset( $icon_url ) {
    /* So theo ĐƯỜNG DẪN, bỏ scheme/host/query: option được ghi trong request web (https://sitetop.net/...), còn
       SITETOP_URL trong wp-cli/cron có thể là http:// hoặc host khác → so cả chuỗi thì rỗng oan (14/10/2026). */
    $duong = (string) parse_url( (string) $icon_url, PHP_URL_PATH );
    $mau   = (string) parse_url( SITETOP_URL . '/assets/img/sitetop-logo.png', PHP_URL_PATH );
    if ( $duong === '' || $mau === '' || $duong !== $mau ) return '';
    $ra = array();
    foreach ( array( 44 => '1x', 88 => '2x', 132 => '3x', 176 => '4x' ) as $px => $dpr ) {
        $file = 'sitetop-logo-nut-' . $px . '.png';
        if ( ! file_exists( SITETOP_DIR . '/assets/img/' . $file ) ) return '';
        /* 2x/3x (gần như mọi điện thoại) NHÚNG THẲNG vào top.js dạng data:image/webp (14/10/2026, chủ site: "icon hiện hơi
           trễ") — trước đây icon là một request ảnh riêng, chỉ bắt đầu tải SAU khi top.js chạy xong nên đĩa trắng hiện
           trước, dấu ST hiện sau. WebP q92 (alpha nguyên vẹn) ~3,8 KB + 5,7 KB, nhìn như PNG. 1x/4x hiếm, vẫn là URL. */
        $webp = SITETOP_DIR . '/assets/img/sitetop-logo-nut-' . $px . '.webp';
        if ( ( $px === 88 || $px === 132 ) && is_readable( $webp ) && filesize( $webp ) < 12000 ) {
            $ra[] = 'data:image/webp;base64,' . base64_encode( (string) file_get_contents( $webp ) ) . ' ' . $dpr;
            continue;
        }
        $ra[] = sitetop_logo_url( $file ) . ' ' . $dpr;
    }
    return implode( ', ', $ra );
}

/* ============================================================
   FAVICON - Logo SiteTop cho tab trình duyệt
   - Site Icon (Customizer) đang set → filter đổi URL mọi size (ăn cả wp-admin)
   - Chưa set → tự in <link> trong wp_head/admin_head (link tag thắng /favicon.ico vật lý)
   - page-unlock.php có <head> riêng không qua wp_head → chèn link tay trong file đó
   ============================================================ */
// Hook đúng tên là 'get_site_icon_url' (wp-includes/general-template.php) — bản cũ
// filter 'site_icon_url' nên chưa bao giờ ăn: site.net có Site Icon vuông trong
// uploads và nó đè logo tròn của theme ở favicon.
add_filter( 'get_site_icon_url', function( $url, $size ) {
    $size = (int) $size;
    // >=180 (apple-touch 180 / android 192 / ms-tile 270): bản nền trắng ĐẶC — iOS lót đen sau PNG trong suốt
    if ( $size >= 180 ) return sitetop_logo_url( 'sitetop-touch-180.png' );
    // Tab trình duyệt: bản KHÔNG NỀN. Có sẵn bản 32 hạ mẫu riêng cho sắc nét ở size favicon.
    if ( $size <= 32 )  return sitetop_logo_url( 'sitetop-icon-32.png' );
    return sitetop_logo_url( 'sitetop-icon.png' );
}, 10, 2 );

// Chỉ còn cần cho wp-admin: core hook wp_site_icon() vào wp_head + login_head (đã đi
// qua filter trên) nhưng KHÔNG hook vào admin_head, nên trang quản trị phải tự in.
function sitetop_print_favicon_links() {
    echo '<link rel="icon" type="image/png" href="' . esc_url( sitetop_logo_url( 'sitetop-icon.png' ) ) . '">' . "\n";
    echo '<link rel="apple-touch-icon" href="' . esc_url( sitetop_logo_url( 'sitetop-touch-180.png' ) ) . '">' . "\n";
}
add_action( 'admin_head', 'sitetop_print_favicon_links', 2 );

/* ============================================================
   TIMEZONE - LUÔN DÙNG VIETNAM (UTC+7)
   Set PHP + MySQL timezone đồng nhất để tất cả
   date(), time(), CURRENT_TIMESTAMP đều là Vietnam
   ============================================================ */
date_default_timezone_set( 'Asia/Ho_Chi_Minh' );

// Set MySQL timezone = Vietnam khi kết nối DB
add_action( 'init', function() {
    global $wpdb;
    $wpdb->query( "SET time_zone = '+07:00'" );
}, 1 );

function sitetop_current_time() {
    return current_time( 'Y-m-d H:i:s' );
}

/* ============================================================
   THEME SETUP
   ============================================================ */
add_action( 'after_setup_theme', function() {
    add_theme_support( 'title-tag' );
    add_theme_support( 'post-thumbnails' );
    add_theme_support( 'html5', array( 'search-form', 'gallery', 'caption' ) );
    register_nav_menus( array( 'primary' => 'Menu chính' ) );
});

/**
 * Tiêu đề SEO của trang chủ.
 *
 * Đặt riêng bằng filter, KHÔNG đổi blogname: blogname còn dùng cho tiêu đề mọi trang
 * con ("Đăng nhập - <blogname>"), tên người gửi email, và tên site trong wp-admin.
 * Nhét cả câu dài vào blogname sẽ làm hỏng hết những chỗ đó.
 *
 * Bỏ tagline và site để tiêu đề ra đúng một câu, không bị nối thêm đuôi.
 */
add_filter( 'document_title_parts', function( $parts ) {
    if ( is_front_page() || is_home() ) {
        $parts['title'] = 'SITETOP – Website Rút Gọn Link Kiếm Tiền Uy Tín';
        unset( $parts['tagline'], $parts['site'] );
    }
    return $parts;
} );

/* ============================================================
   CUSTOM ROLES
   ============================================================ */
add_action( 'after_setup_theme', function() {
    // Customer role (advertiser)
    if ( ! get_role( 'customer' ) ) {
        add_role( 'customer', 'Customer', array(
            'read' => true,
        ));
    }

    // Ensure administrator has full capabilities for SiteTop.net
    $admin = get_role( 'administrator' );
    if ( $admin ) {
        $caps = array(
            'manage_sitetop',
            'manage_sitetop_users',
            'manage_sitetop_customers',
            'manage_sitetop_campaigns',
            'manage_sitetop_withdrawals',
            'manage_sitetop_deposits',
            'manage_sitetop_settings',
        );
        foreach ( $caps as $cap ) {
            if ( ! $admin->has_cap( $cap ) ) {
                $admin->add_cap( $cap );
            }
        }
    }

    // Admin users also get customer role (admin = advertiser too)
    /* Tốc độ (11/10/2026): trước chạy get_users() ở MỌI request — 3 truy vấn cho cả những nhịp thăm dò 2 giây/lần của
       trang nhiệm vụ, trong khi danh sách admin gần như không bao giờ đổi (CSDL hosting đang trả ~35 ms/câu). Nay rà lại
       12 giờ/lần — mốc lưu ở option NẠP SẴN nên kiểm mốc không tốn truy vấn — còn ai vừa được cấp quyền admin thì gán
       ngay (sitetop_admin_kem_vai_tro_khach, móc set_user_role / add_user_role bên dưới). */
    if ( (int) get_option( 'sitetop_ra_vai_tro_admin', 0 ) < time() - 12 * HOUR_IN_SECONDS ) {
        update_option( 'sitetop_ra_vai_tro_admin', time(), true );
        $admins = get_users( array( 'role' => 'administrator' ) );
        foreach ( $admins as $admin_user ) {
            if ( ! in_array( 'customer', (array) $admin_user->roles, true ) ) {
                $admin_user->add_role( 'customer' );
            }
        }
    }
}, 5 );

/* Ai vừa được cấp quyền admin thì có luôn vai trò customer (admin = advertiser), không chờ lượt rà 12 giờ ở trên. */
function sitetop_admin_kem_vai_tro_khach( $user_id, $role ) {
    if ( $role !== 'administrator' ) return;
    $u = get_userdata( (int) $user_id );
    if ( $u && ! in_array( 'customer', (array) $u->roles, true ) ) $u->add_role( 'customer' );
}
add_action( 'set_user_role', 'sitetop_admin_kem_vai_tro_khach', 10, 2 );
add_action( 'add_user_role', 'sitetop_admin_kem_vai_tro_khach', 10, 2 );

/* Tốc độ (11/10/2026): mấy cờ dưới từng được ghi autoload=false, nên MỖI request (kể cả các nhịp thăm dò của trang nhiệm
   vụ) tốn một câu đọc riêng cho từng cờ — đo local: nhịp check_code_ready 8/15 câu là loại này + get_users ở trên. Chỗ ghi
   nay dùng autoload=true; còn các dòng ĐÃ có thì đổi một lần ở đây. Cờ sitetop_tocdo_nap_san_v1 nạp sẵn nên từ lần sau
   kiểm nó không tốn truy vấn. Chỉ đổi cách nạp, KHÔNG đổi giá trị. wp_mail_smtp: plugin đọc mỗi request, 2,7 KB. */
function sitetop_tocdo_cac_option_nap_san() {
    return array( 'sitetop_migration_nan_step_v1', 'sitetop_migration_wd_bypass_v1', 'sitetop_migration_khong_doi_cd_v1',
                  'sitetop_migration_cho_phep_nguon_v1', 'sitetop_onboard_src_since', 'wp_mail_smtp' );
}
/* Tốc độ admin (11/10/2026): bong bóng "Bình luận" ở menu + thanh admin gọi wp_count_comments() ở MỌI trang admin — 5 câu
   COUNT (mỗi trạng thái một câu), trong khi site gần như không có bình luận (production: 1). Giữ số đếm toàn site 10 phút
   trong một option nạp sẵn; có bình luận mới / đổi trạng thái / xoá thì bỏ số giữ để lần sau đếm lại ngay. */
function sitetop_dem_binh_luan_giu( $dem, $post_id ) {
    static $dang_dem = false;
    if ( ! empty( $dem ) || (int) $post_id !== 0 || $dang_dem ) return $dem;
    $giu = get_option( 'sitetop_dem_binh_luan' );
    if ( is_array( $giu ) && isset( $giu['t'], $giu['v'] ) && (int) $giu['t'] > time() - 600 ) return (object) $giu['v'];
    $dang_dem = true;
    $that = wp_count_comments( 0 );
    $dang_dem = false;
    update_option( 'sitetop_dem_binh_luan', array( 't' => time(), 'v' => (array) $that ), true );
    return $that;
}
add_filter( 'wp_count_comments', 'sitetop_dem_binh_luan_giu', 10, 2 );
function sitetop_dem_binh_luan_bo_giu() { delete_option( 'sitetop_dem_binh_luan' ); }
foreach ( array( 'wp_insert_comment', 'transition_comment_status', 'deleted_comment', 'trashed_comment', 'untrashed_comment', 'spammed_comment', 'unspammed_comment' ) as $_moc_bl ) {
    add_action( $_moc_bl, 'sitetop_dem_binh_luan_bo_giu' );
}

add_action( 'init', function () {
    if ( get_option( 'sitetop_tocdo_nap_san_v1' ) ) return;
    if ( function_exists( 'wp_set_option_autoload_values' ) ) {
        wp_set_option_autoload_values( array_fill_keys( sitetop_tocdo_cac_option_nap_san(), true ) );
    }
    update_option( 'sitetop_tocdo_nap_san_v1', time(), true );
}, 0 );

/* ============================================================
   FIX DEPRECATED WARNINGS (WP 6.4+)
   ============================================================ */
// Remove deprecated print_emoji_styles (replaced by wp_enqueue_emoji_styles in WP 6.4)
remove_action( 'wp_print_styles', 'print_emoji_styles' );
remove_action( 'admin_print_styles', 'print_emoji_styles' );
// Remove deprecated wp_admin_bar_header (replaced by wp_enqueue_admin_bar_header_styles in WP 6.4)
remove_action( 'wp_head', 'wp_admin_bar_header' );

/* ============================================================
   ENQUEUE
   ============================================================ */
add_action( 'wp_enqueue_scripts', function() {
    wp_enqueue_style( 'sitetop-fonts',
        'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap',
        array(), null );
    wp_enqueue_style( 'sitetop-style', SITETOP_URL . '/assets/css/main.css', array(), sitetop_asset_ver( '/assets/css/main.css' ) );
    wp_enqueue_script( 'sitetop-main', SITETOP_URL . '/assets/js/main.js', array('jquery'), sitetop_asset_ver( '/assets/js/main.js' ), true );
    wp_localize_script( 'sitetop-main', 'sitetop_ajax', array(
        'url'   => admin_url( 'admin-ajax.php' ),
        'nonce' => wp_create_nonce( 'sitetop_nonce' ),
        'home'  => home_url(),
    ));
});

/* Phiên bản tài sản theo thời điểm sửa file (06/10/2026 tối): hosting trả Cache-Control 7 ngày, Cloudflare + trình duyệt
   giữ CSS/JS theo URL; số cố định SITETOP_VERSION không đổi khi deploy nên admin .one còn hiện bản sidebar cũ cả giờ sau
   khi đẩy lên. Đổi file là URL tự đổi (cùng cách SITETOP_LOGO_VER). Không có file thì lùi về SITETOP_VERSION. */
function sitetop_asset_ver( $rel ) {
    $path = SITETOP_DIR . $rel;
    return file_exists( $path ) ? (string) filemtime( $path ) : SITETOP_VERSION;
}

add_action( 'admin_enqueue_scripts', function() {
    /* Lớp áo admin (06/10/2026): nạp cho MỌI trang wp-admin để sidebar/thanh trên đồng bộ; phần nội dung bên
       trong file tự giới hạn ở trang SiteTop (body[class*="page_sitetop-"]) nên không phá giao diện plugin. */
    wp_enqueue_style( 'sitetop-admin-font', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap', array(), null );
    wp_enqueue_style( 'sitetop-admin-skin', SITETOP_URL . '/assets/css/admin-skin.css', array(), sitetop_asset_ver( '/assets/css/admin-skin.css' ) );
    $screen = get_current_screen();
    if ( $screen && strpos( $screen->id, 'sitetop' ) !== false ) {
        wp_enqueue_style( 'sitetop-admin', SITETOP_URL . '/assets/css/admin.css', array(), sitetop_asset_ver( '/assets/css/admin.css' ) );
        wp_enqueue_script( 'sitetop-admin', SITETOP_URL . '/assets/js/admin.js', array('jquery'), sitetop_asset_ver( '/assets/js/admin.js' ), true );
        wp_localize_script( 'sitetop-admin', 'sitetop_admin', array(
            'url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('sitetop_admin_nonce'),
        ));
    }
});

// Admin menu UI + tab caching (tách ra includes/admin-menu-ui.php)

/* ============================================================
   INCLUDES - Order matters (dependencies)
   ============================================================ */
$includes = array(
    'database-setup',
    'shortlink-ip',           // IP validation, rate limiting
    'ip-fraud',               // VPN/proxy detection via ip-api.com
    'behavior-analytics',     // Fraud scoring 0-100, device fingerprinting
    'anti-ddos',              // DDoS protection, 3-tier rate check
    'shortlink-functions',    // Core shortlink logic, alias system
    'shortlink-verification', // Verify & pay, user balance
    'shortlink-distribution', // Campaign distribution algorithm
    'shortlink-ajax',         // Frontend AJAX handlers
    'campaign-management',    // Campaign approval, rejection, pause/resume
    'user-management',        // Ban/unban, notifications, inactive cleanup
    'customer-management',    // Customer ban/unban, impersonation
    'cau-noi-net-one',        // Cầu nối .net (nguồn) ⇄ .one (pool): đồng bộ camp, cổng REST, khối Cài đặt (07/10/2026)
    'customer-activation',    // Kích hoạt tài khoản Khách hàng thủ công (chờ Admin duyệt)
    'withdrawal',             // Withdrawal flow
    'deposit-management',     // Deposit with bonus tiers
    'email-notifications',    // Email system
    'email-hang-loat',          // 30/11/2026: gửi email hàng loạt cho User (hàng đợi, hạn mức/ngày)
    'telegram-notifications', // Admin Telegram bot notifications (thay email khi bật)
    'report-autopause',       // Tự tạm dừng camp khi >=5 IP báo lỗi/giờ + Telegram admin
    'low-balance-alerts',     // Low balance alerts
    'cron-cleanup',           // Cron jobs, counter sync
    'class-google-drive-upload', // ImgBB upload + WordPress fallback
    'tien-usd',               // Tiền USER bằng USD (06/10/2026): công tắc, định dạng, chuyển dữ liệu
    'tu-duyet-camp',          // Tự động duyệt camp theo từng khách hàng (10/12/2026): nút Bật/Tắt tab Khách hàng
    'gia-rieng-khach',        // Giá riêng từng khách hàng (08/10/2026): giá gốc + giá riêng theo 6 loại camp, modal admin, AJAX lưu
    'admin-dashboard',        // Admin AJAX handlers
    'dieu-chinh-da-chay',     // Admin sửa ĐÃ CHẠY camp → khách đồng bộ Tổng Views / Số dư / Đã chi theo phần chênh (15/11/2026)
    'lich-su-dang-nhap',      // Lịch sử đăng nhập tài khoản — admin xem ở tab Khách hàng (16/11/2026)
    'settings-management',    // Admin save settings (pricing, fraud, SMTP, etc.)
    'payment-settings',       // Bank QR, USDT config
    'admin-menu-ui',          // Admin sidebar labels, collapsible WP group, tab caching
    'bao-mat',                // Siết bảo mật WP: khoá sửa file, chặn REST liệt kê user, header
    'admin-routing',          // Block wp-login, wp-admin redirects, hide admin bar
    'admin-deposit-ajax',     // AJAX: admin get/process deposits, customer create deposit
    'customer-campaign-ajax', // AJAX: customer campaign CRUD, shortlink edit, profile
    'admin-load-more',        // AJAX: user dashboard load more (links, transactions, withdrawals)
    'customer-load-more',     // AJAX: customer dashboard load more (campaigns, visits, deposits)
    'floating-contact',       // Floating contact button (Telegram/Zalo/Email)
    'rest-api',               // REST API endpoints (POST /wp-json/sitetop/v1/shortlinks)
    'referral-management',    // Hoa hồng referral: tính % + trả khi người được giới thiệu kiếm tiền
    'source-approval',        // Duyệt "Nguồn file gốc": user khai nguồn → Admin duyệt mới cho rút gọn link
    // 'admin-tab-cache' đã gỡ 02/07/2026: bỏ cache backend (chỉ giữ cache tab Visits, không cần
    // version tracking) — shutdown hook của nó ghi option sau mỗi admin action, tốn DB vô ích.
);

// 4-layer anti-DDoS check trên admin-ajax.php — skip cho cheap actions (heartbeat polling)
add_action( 'plugins_loaded', function() {
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if ( strpos( $uri, '/wp-admin/admin-ajax.php' ) === false ) return;
    if ( ! function_exists( 'sitetop_ddos_4layer_check' ) ) return;

    $action = $_REQUEST['action'] ?? '';
    // Cheap actions = polling/heartbeat (fire mỗi 2-5s) → KHÔNG count counter,
    // chỉ check existing block. Tránh false positive khi user mở page-unlock lâu.
    $cheap = array(
        'sitetop_unlock_heartbeat',
        'sitetop_check_code_ready',
        'sitetop_widget_verify_access',
        'sitetop_heartbeat',
        'heartbeat', // WP core
    );
    sitetop_ddos_4layer_check( ! in_array( $action, $cheap, true ) );
}, 1 );
foreach ( $includes as $file ) {
    $path = SITETOP_DIR . '/includes/' . $file . '.php';
    if ( file_exists( $path ) ) require_once $path;
}

/* ============================================================
   ONE-TIME MIGRATION: linkngon_ → sitetop_ (DB tables, options, user meta)
   Runs once on first load after the rename. Priority -999 ensures it
   executes before any other init hook accesses the renamed tables.
   ============================================================ */
add_action( 'init', function() {
    if ( get_option( 'sitetop_migrated_from_linkngon' ) ) return;

    global $wpdb;

    // Check if old tables exist — if not, this is a fresh install
    $old_table = $wpdb->prefix . 'linkngon_shortlink_visits';
    $exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $old_table ) );
    if ( ! $exists ) {
        update_option( 'sitetop_migrated_from_linkngon', time() );
        return;
    }

    // 1. Rename all wp_linkngon_* tables → wp_sitetop_*
    $tables = $wpdb->get_col(
        $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->prefix . 'linkngon_%' )
    );
    foreach ( $tables as $old_name ) {
        $new_name = str_replace(
            $wpdb->prefix . 'linkngon_',
            $wpdb->prefix . 'sitetop_',
            $old_name
        );
        if ( $old_name !== $new_name ) {
            $wpdb->query( "RENAME TABLE `{$old_name}` TO `{$new_name}`" );
        }
    }

    // 2. Rename linkngon_* options → sitetop_*
    $wpdb->query(
        "UPDATE {$wpdb->options}
         SET option_name = CONCAT('sitetop_', SUBSTRING(option_name, 10))
         WHERE option_name LIKE 'linkngon\\_%%'
         AND option_name NOT LIKE '\\_transient%%'"
    );

    // 3. Rename transients
    $wpdb->query(
        "UPDATE {$wpdb->options}
         SET option_name = REPLACE(option_name, '_transient_linkngon_', '_transient_sitetop_')
         WHERE option_name LIKE '\\_transient\\_linkngon\\_%%'"
    );
    $wpdb->query(
        "UPDATE {$wpdb->options}
         SET option_name = REPLACE(option_name, '_transient_timeout_linkngon_', '_transient_timeout_sitetop_')
         WHERE option_name LIKE '\\_transient\\_timeout\\_linkngon\\_%%'"
    );

    // 4. Rename user meta keys
    $wpdb->query(
        "UPDATE {$wpdb->usermeta}
         SET meta_key = CONCAT('sitetop_', SUBSTRING(meta_key, 10))
         WHERE meta_key LIKE 'linkngon\\_%%'"
    );

    update_option( 'sitetop_migrated_from_linkngon', time() );
    flush_rewrite_rules();
}, -999 );

/* ============================================================
   ONE-TIME MIGRATION: behavior_analytics dedupe + UNIQUE INDEX
   Behavior analytics đã có pattern INSERT mỗi page → bảng phình.
   Migration này:
   1. Dedupe: giữ row mới nhất per session_id (MAX(id))
   2. Add UNIQUE INDEX session_id_unique để chặn dup level DB
   Dùng REBUILD approach (CREATE _new + INSERT SELECT + RENAME atomic).
   Pattern cũ DELETE self-JOIN sẽ timeout trên bảng lớn.
   ============================================================ */
add_action( 'init', function() {
    if ( get_option( 'sitetop_migration_behavior_unique_v1' ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';
    $table = $p . 'behavior_analytics';

    // Skip if table không tồn tại (fresh install — schema đã có UNIQUE từ dbDelta)
    $exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) );
    if ( ! $exists ) {
        update_option( 'sitetop_migration_behavior_unique_v1', time() );
        return;
    }

    // Skip if UNIQUE INDEX đã tồn tại (đã migrate trước hoặc fresh install)
    $has_unique = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
         AND INDEX_NAME = 'session_id_unique' AND NON_UNIQUE = 0",
        $table
    ));
    if ( $has_unique ) {
        update_option( 'sitetop_migration_behavior_unique_v1', time() );
        return;
    }

    // REBUILD approach — atomic, không timeout
    $wpdb->hide_errors();
    $charset = $wpdb->get_charset_collate();

    // 1. CREATE _new LIKE original
    $wpdb->query( "DROP TABLE IF EXISTS {$table}_new" );
    $created = $wpdb->query( "CREATE TABLE {$table}_new LIKE {$table}" );
    if ( $created === false ) {
        error_log( "sitetop migration: CREATE _new failed — " . $wpdb->last_error );
        return; // retry next request
    }

    // 2. ALTER _new: drop old session_id KEY, add UNIQUE
    $wpdb->query( "ALTER TABLE {$table}_new DROP INDEX session_id" );
    $altered = $wpdb->query( "ALTER TABLE {$table}_new ADD UNIQUE INDEX session_id_unique (session_id)" );
    if ( $altered === false ) {
        error_log( "sitetop migration: ALTER _new failed — " . $wpdb->last_error );
        $wpdb->query( "DROP TABLE IF EXISTS {$table}_new" );
        return;
    }

    // 3. Copy chỉ row mới nhất per session_id (subquery, không self-join)
    //    session_id != '' để skip junk rows từ legacy code chưa skip empty
    $copied = $wpdb->query(
        "INSERT INTO {$table}_new
         SELECT t.* FROM {$table} t
         INNER JOIN (
             SELECT MAX(id) AS max_id FROM {$table}
             WHERE session_id != '' GROUP BY session_id
         ) latest ON t.id = latest.max_id"
    );
    if ( $copied === false ) {
        error_log( "sitetop migration: INSERT SELECT failed — " . $wpdb->last_error );
        $wpdb->query( "DROP TABLE IF EXISTS {$table}_new" );
        return;
    }

    // 4. Swap atomic
    $swapped = $wpdb->query(
        "RENAME TABLE {$table} TO {$table}_old, {$table}_new TO {$table}"
    );
    if ( $swapped === false ) {
        error_log( "sitetop migration: RENAME failed — " . $wpdb->last_error );
        $wpdb->query( "DROP TABLE IF EXISTS {$table}_new" );
        return;
    }

    // 5. Drop _old (data đã được dedupe vào table chính)
    $wpdb->query( "DROP TABLE IF EXISTS {$table}_old" );

    // 6. OPTIMIZE để reclaim disk
    $wpdb->query( "OPTIMIZE TABLE {$table}" );

    update_option( 'sitetop_migration_behavior_unique_v1', time() );
    error_log( "sitetop migration: behavior_analytics dedupe + UNIQUE INDEX OK — copied {$copied} rows" );
}, -998 );

/* ============================================================
   ACTIVATION & AUTO-CREATE TABLES
   ============================================================ */
add_action( 'after_switch_theme', function() {
    sitetop_create_tables();
    flush_rewrite_rules();
});

// Auto-install custom db-error.php to wp-content/
add_action( 'admin_init', function() {
    $src = SITETOP_DIR . '/db-error.php';
    $dst = WP_CONTENT_DIR . '/db-error.php';
    if ( file_exists( $src ) && ( ! file_exists( $dst ) || md5_file( $src ) !== md5_file( $dst ) ) ) {
        @copy( $src, $dst );
    }
}, 99 );

// Auto-create tables if DB version mismatch or tables missing
add_action( 'init', function() {
    $db_version = get_option( 'sitetop_db_version', '' );
    if ( $db_version !== SITETOP_VERSION ) {
        if ( function_exists( 'sitetop_create_tables' ) ) {
            sitetop_create_tables();
        }
    }
}, 1 );

/* ============================================================
   REWRITE RULES (Shortlinks)
   ============================================================ */
/**
 * Slug hệ thống — bí danh KHÔNG được trùng, nếu không link rút gọn sẽ che mất
 * trang thật (đăng nhập, dashboard, endpoint API...).
 */
function sitetop_reserved_slugs() {
    return array(
        'dang-nhap', 'dang-ky', 'quen-mat-khau', 'user', 'customer', 'dieu-khoan',
        'admin', 'api', 'st', 'js', 'widget.js', 'top.js', 'widget-captcha',
        'widget-bridge', 'wp-admin', 'wp-login.php', 'wp-content', 'wp-includes',
        'wp-json', 'feed', 'robots.txt', 'sitemap.xml', 'favicon.ico',
    );
}

/**
 * Bí danh có dùng được không: đúng dạng, không phải slug hệ thống, và không
 * trùng slug của một trang/bài WordPress đang có (trang thật luôn thắng).
 */
function sitetop_alias_available( $alias ) {
    $alias = sanitize_title( $alias );
    if ( $alias === '' )                                     return 'Bí danh không hợp lệ';
    if ( strlen( $alias ) < 3 )                              return 'Bí danh tối thiểu 3 ký tự';
    if ( strlen( $alias ) > 100 )                            return 'Bí danh tối đa 100 ký tự';
    if ( in_array( $alias, sitetop_reserved_slugs(), true ) ) return 'Bí danh này hệ thống đang dùng, chọn tên khác';
    if ( get_page_by_path( $alias, OBJECT, array( 'page', 'post' ) ) ) {
        return 'Bí danh trùng một trang đang có, chọn tên khác';
    }
    return '';   // rỗng = dùng được
}

/* Shortlink: parse_request bắt request TRƯỚC khi WordPress coi nó là trang.
   ------------------------------------------------------------------
   TRƯỚC 01/09/2026 chỗ này chỉ nhận đúng 6 ký tự chữ-số, nên BÍ DANH do user
   đặt (sanitize_title → có dấu gạch nối, dài ngắn tuỳ ý) không bao giờ khớp:
   dashboard vẫn khoe link /khuyen-mai nhưng bấm vào trả 404. Bí danh lưu đúng
   trong DB, chỉ là không có đường nào dẫn tới.

   Giờ nhận mọi slug một đoạn, và để CHÍNH DATABASE quyết định: không tra ra
   shortlink thì trả request lại cho WordPress y như cũ. Trang thật vẫn được
   ưu tiên nhờ hai lớp chặn ở trên. */
add_action( 'parse_request', function( $wp ) {
    $request = trim( $wp->request, '/' );
    if ( empty($request) || strpos($request, '/') !== false ) return;
    if ( ! preg_match('/^[A-Za-z0-9._-]{1,100}$/', $request) ) return;
    if ( in_array( strtolower($request), sitetop_reserved_slugs(), true ) ) return;
    if ( ! function_exists('sitetop_get_shortlink_by_code_or_alias') ) return;
    $sl = sitetop_get_shortlink_by_code_or_alias( $request );
    if ( ! $sl ) return; // Không phải shortlink — trả về cho WP xử lý như trang thường
    $wp->query_vars['sitetop_shortlink'] = $request;
}, 1 );

add_action( 'init', function() {
    // Only match 6-char alphanumeric codes (shortlink format)
    // NOT all slugs — that blocks WP pages like dang-nhap, nguoi-dung, etc.
    add_rewrite_rule( '^([a-zA-Z0-9]{6})/?$', 'index.php?sitetop_shortlink=$matches[1]', 'top' );
    add_rewrite_rule( '^widget\.js$', 'index.php?sitetop_widget_js=1', 'top' );
});

add_filter( 'query_vars', function( $vars ) {
    $vars[] = 'sitetop_shortlink';
    $vars[] = 'sitetop_widget_js';
    return $vars;
});

add_action( 'template_redirect', function() {
    $code = get_query_var( 'sitetop_shortlink' );
    if ( $code ) {
        // Verify shortlink exists in DB before handling (don't block WP pages)
        if ( function_exists( 'sitetop_get_shortlink_by_code_or_alias' ) ) {
            $sl = sitetop_get_shortlink_by_code_or_alias( $code );
            if ( ! $sl ) return; // Not a shortlink — let WP handle normally
        }
        /* Mã 6 ký tự khớp rewrite rule nên WP dựng truy vấn bình thường; BÍ DANH thì
           không khớp rule nào, WP đã dựng sẵn truy vấn 404 trước khi parse_request của
           mình gán query var. Không gỡ cờ đó ra thì trang nhiệm vụ phục vụ đúng nội
           dung nhưng kèm header 404 — Cloudflare và trình thu thập hiểu là trang chết. */
        global $wp_query;
        if ( $wp_query ) $wp_query->is_404 = false;
        status_header( 200 );

        if ( function_exists('sitetop_ddos_check') ) sitetop_ddos_check();
        sitetop_handle_shortlink_visit( $code );
        exit;
    }
    if ( get_query_var( 'sitetop_widget_js' ) ) {
        sitetop_serve_widget_js();
        exit;
    }
});

/* ============================================================
   VIRTUAL PAGES - serve template files for slugs that don't have
   a WP page in the database. This ensures /dang-nhap/, /dang-ky/,
   /quen-mat-khau/, /user/, /customer/ always work even
   without manually creating WP pages.
   ============================================================ */
add_action( 'template_redirect', function() {
    if ( is_404() ) {
        // Map slug → template file
        $slug_map = array(
            'dang-nhap'      => 'page-login.php',
            'dang-ky'        => 'page-register.php',
            'quen-mat-khau'  => 'page-forgot-password.php',
            'user'           => 'page-user-dashboard.php',
            'customer'       => 'page-customer-dashboard.php',
            'dieu-khoan'     => 'page-dieu-khoan.php',
        );

        $request = trim( $_SERVER['REQUEST_URI'] ?? '', '/' );
        $request = strtok( $request, '?' );
        $request = rtrim( $request, '/' );

        // /admin/ → redirect to WP admin
        if ( $request === 'admin' ) {
            wp_safe_redirect( admin_url() );
            exit;
        }

        if ( isset( $slug_map[ $request ] ) ) {
            $tpl = SITETOP_DIR . '/' . $slug_map[ $request ];
            if ( file_exists( $tpl ) ) {
                status_header( 200 );
                include $tpl;
                exit;
            }
        }
    }
}, 1 );

/* ============================================================
   PAGE TEMPLATES
   ============================================================ */
add_filter( 'theme_page_templates', function( $templates ) {
    $templates['page-user-dashboard.php']     = 'User Dashboard (Publisher)';
    $templates['page-khach-hang.php'] = 'Customer Dashboard (Advertiser)';
    $templates['page-unlock.php']             = 'Unlock Page (Countdown)';
    $templates['page-login.php']              = 'Đăng nhập';
    $templates['page-register.php']           = 'Đăng ký';
    $templates['page-forgot-password.php']    = 'Quên mật khẩu';
    return $templates;
});

add_filter( 'template_include', function( $template ) {
    if ( is_page() ) {
        $pt = get_page_template_slug();
        if ( $pt && file_exists( SITETOP_DIR . '/' . $pt ) ) return SITETOP_DIR . '/' . $pt;
    }
    return $template;
});

// Admin routing: wp-login redirect, wp-admin block (tách ra includes/admin-routing.php)

/* ĐO THỜI GIAN DỰNG TRANG ADMIN (22/09/2026) — in ở chân trang admin, chỉ quản trị viên
   thấy: PHP dựng trang mất bao nhiêu giây, chạy bao nhiêu truy vấn CSDL. Chỉ ĐỌC hai bộ
   đếm WordPress vốn đã có (timer_stop, get_num_queries), không thêm truy vấn nào.
   Để chỉ ra đúng mục admin nào chậm và chậm vì đâu, thay vì đoán: số giây cao mà ít truy
   vấn là máy chủ nghẽn; số giây cao kèm hàng trăm truy vấn là chính trang đó nặng. */
add_filter( 'admin_footer_text', function ( $text ) {
    if ( ! current_user_can( 'manage_options' ) ) return $text;
    return $text . ' | <span id="st-do-trang">Trang dựng trong <b>' . timer_stop( 0, 2 )
        . ' giây</b>, <b>' . (int) get_num_queries() . '</b> truy vấn CSDL</span>';
} );

/* ============================================================
   ADMIN MENU (only for admins who can still access wp-admin)
   ============================================================ */
add_action( 'admin_menu', function() {
    // ── TỔNG QUAN ──
    add_menu_page( 'Tổng quan', 'Tổng quan', 'manage_options', 'sitetop-overview', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-overview.php';
    }, 'dashicons-chart-area', 2 );

    // ── NHÀ XUẤT BẢN ──
    add_menu_page( 'Người dùng', 'Người dùng', 'manage_sitetop_users', 'sitetop-users', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-users.php';
    }, 'dashicons-admin-users', 3 );

    // Duyệt nguồn file gốc — badge đỏ hiện số user đang chờ duyệt
    $src_pending = function_exists( 'sitetop_count_pending_sources' ) ? sitetop_count_pending_sources() : 0;
    add_menu_page( 'Duyệt nguồn file', 'Duyệt nguồn file' . ( $src_pending ? ' <span class="update-plugins count-' . $src_pending . '"><span class="plugin-count">' . $src_pending . '</span></span>' : '' ),
        'manage_sitetop_users', 'sitetop-sources', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-sources.php';
    }, 'dashicons-yes-alt', 4 );

    add_menu_page( 'Shortlinks', 'Shortlinks', 'manage_sitetop', 'sitetop-links', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-links.php';
    }, 'dashicons-admin-links', 4 );

    add_menu_page( 'Rút tiền', 'Rút tiền', 'manage_sitetop', 'sitetop-withdrawals', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-withdrawals.php';
    }, 'dashicons-bank', 5 );

    // 30/11/2026: gửi email hàng loạt cho User (includes/email-hang-loat.php)
    add_menu_page( 'Gửi email User', 'Gửi email', 'manage_options', 'sitetop-email-user', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-email-user.php';
    }, 'dashicons-email-alt', 6 );

    // ── KHÁCH HÀNG ──
    add_menu_page( 'Khách hàng', 'Khách hàng', 'manage_sitetop_customers', 'sitetop-customers', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-customers.php';
    }, 'dashicons-store', 11 );

    add_menu_page( 'Nạp tiền', 'Nạp tiền', 'manage_sitetop', 'sitetop-deposits', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-deposits.php';
    }, 'dashicons-money-alt', 12 );

    add_menu_page( 'Chiến dịch', 'Chiến dịch', 'manage_sitetop', 'sitetop-campaigns', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-campaigns.php';
    }, 'dashicons-megaphone', 13 );

    // ── HỆ THỐNG ──
    add_menu_page( 'Visits', 'Visits', 'manage_sitetop', 'sitetop-visits', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-visits.php';
    }, 'dashicons-visibility', 21 );

    /* Báo lỗi user — đặt cạnh Visits vì cùng nhóm dữ liệu điều tra. Trước 10/09/2026
       báo lỗi được thu thập rồi rơi vào hư không (bảng chưa từng được tạo), giờ tra được. */
    add_menu_page( 'Báo lỗi', 'Báo lỗi', 'manage_sitetop', 'sitetop-reports', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-reports.php';
    }, 'dashicons-warning', 21.5 );

    add_menu_page( 'Cài đặt TT', 'Cài đặt TT', 'manage_sitetop_settings', 'sitetop-settings', function() {
        include SITETOP_DIR . '/includes/admin/tabs/tab-settings.php';
    }, 'dashicons-admin-generic', 22 );

    // Remove unnecessary WP menus
    remove_menu_page( 'index.php' );
    remove_menu_page( 'edit.php' );
    remove_menu_page( 'edit-comments.php' );
    remove_menu_page( 'themes.php' );
    remove_menu_page( 'users.php' );

});

// Redirect /wp-admin/ to Tổng quan page
add_action( 'admin_init', function() {
    global $pagenow;
    if ( $pagenow === 'index.php' && empty( $_GET['page'] ) && current_user_can( 'manage_options' ) ) {
        wp_redirect( admin_url( 'admin.php?page=sitetop-overview' ) );
        exit;
    }
});

// ── WORDPRESS ── Gom các mục WP mặc định vào cuối sidebar (chạy sau tất cả menu registered)
add_action( 'admin_menu', function() {
    global $menu;
    $wp_items = array( 'upload.php', 'edit.php?post_type=page', 'plugins.php', 'tools.php', 'options-general.php' );
    $wp_pos = 200; // Start position for WP items group (high to avoid collisions)
    foreach ( $wp_items as $slug ) {
        foreach ( $menu as $pos => $item ) {
            if ( isset( $item[2] ) && $item[2] === $slug ) {
                unset( $menu[$pos] );
                $menu[$wp_pos] = $item;
                $wp_pos++;
                break;
            }
        }
    }
}, 999 );

// Redirect /wp-admin/ to SiteTop.net dashboard (trong includes/admin-routing.php)

/* ============================================================
   HELPERS
   ============================================================ */

/** Get dashboard URL by user role */
function sitetop_get_dashboard_url( $user = null ) {
    if ( ! $user ) {
        $user = wp_get_current_user();
    }
    if ( ! $user || ! $user->ID ) {
        return home_url( '/user' );
    }
    if ( in_array( 'administrator', (array) $user->roles, true ) ) {
        return admin_url();
    }
    if ( in_array( 'customer', (array) $user->roles, true ) ) {
        return home_url( '/customer' );
    }
    return home_url( '/user' );
}

/**
 * Tài khoản quảng cáo (role `customer`) có đang đi nhầm cửa publisher không?
 *
 * Hai khu là hai sổ tiền tách biệt: publisher kiếm thưởng trong `transactions` /
 * `user_balance`; khách hàng nạp và tiêu trong `customer_transactions` /
 * `customer_balance`. Cho một tài khoản đi cả hai cửa là mở đường tạo link, gom
 * thưởng rồi gửi yêu cầu rút tiền từ sổ không phải của mình.
 *
 * Đây là CHIỀU NGƯỢC của guard đã có ở page-customer-dashboard.php (sự cố
 * 02/07/2026, user alonemmo #134: publisher mở thẳng /customer thấy nguyên form
 * nạp tiền). Lần đó chỉ vá một chiều, chiều này vẫn hở tới 20/08/2026.
 *
 * Admin luôn đi được cả hai cửa — khối CUSTOM ROLES ở trên gán thêm role
 * `customer` cho mọi administrator, nên phải miễn trừ trước khi xét role.
 */
function sitetop_is_advertiser_account( $user = null ) {
    if ( ! $user ) {
        $user = wp_get_current_user();
    }
    if ( ! $user || ! $user->ID ) {
        return false;
    }
    if ( user_can( $user, 'manage_options' ) ) {
        return false; // admin = quảng cáo luôn, được vào cả hai khu
    }
    return in_array( 'customer', (array) $user->roles, true );
}

/**
 * Chặn tài khoản quảng cáo ở các endpoint AJAX CHỈ dành cho publisher
 * (tạo link, rút tiền, thống kê, xem thêm). Gọi sau check_ajax_referer và
 * kiểm đăng nhập. Tự kết thúc request khi chặn.
 *
 * KHÔNG dùng cho các endpoint hai khu xài chung (sitetop_change_password,
 * sitetop_update_profile) — chặn ở đó sẽ khoá luôn khách hàng đổi mật khẩu.
 */
function sitetop_block_advertiser_ajax() {
    if ( sitetop_is_advertiser_account() ) {
        wp_send_json_error( 'Tài khoản quảng cáo không dùng được khu vực này. Vui lòng vào trang Khách hàng.' );
    }
}

/** Format VND */
function sitetop_format_money( $amount ) {
    return number_format( (float) $amount, 0, ',', '.' ) . 'đ';
}

/** Generate unique shortcode — defined in includes/shortlink-functions.php */

/** Get user IP — defined in includes/shortlink-ip.php (Cloudflare priority) */

/** Get/set option */
function sitetop_get_option( $key, $default = '' ) {
    return get_option( 'sitetop_' . $key, $default );
}
function sitetop_update_option( $key, $value ) {
    return update_option( 'sitetop_' . $key, $value );
}

/**
 * Verify a Cloudflare Turnstile token server-side. Globally available (used by registration
 * AND the widget captcha gate). No-op (true) when Turnstile isn't fully configured so flows are
 * unaffected unless an admin enables it. Fails OPEN on network/transport error (availability) —
 * only a definitive "not success" from Cloudflare blocks.
 */
if ( ! function_exists( 'sitetop_verify_turnstile' ) ) {
    /**
     * @param string $token        Token Turnstile do client gửi lên.
     * @param string $ip           IP người dùng.
     * @param string $enabled_flag Công tắc nào quyết định cổng này có bật hay không.
     *        Trang đăng nhập/đăng ký dùng 'turnstile_enabled'; cổng captcha của widget
     *        dùng 'widget_captcha_enabled'.
     *
     * PHẢI có tham số này. Trước đây hàm luôn xét 'turnstile_enabled', nên khi công tắc
     * đó TẮT mà captcha widget vẫn BẬT thì hàm trả true cho MỌI token — kể cả token rỗng
     * hoặc bịa. Kẻ gian chỉ cần gọi thẳng sitetop_widget_captcha với token bừa là được
     * ghi cờ captcha_ok, qua mặt sạch lớp captcha. Mỗi cổng phải tự xét công tắc của nó.
     */
    function sitetop_verify_turnstile( $token, $ip = '', $enabled_flag = 'turnstile_enabled' ) {
        $enabled = sitetop_get_option( $enabled_flag, $enabled_flag === 'widget_captcha_enabled' ? 1 : 0 );
        $secret  = sitetop_get_option( 'turnstile_secret_key', '' );
        $site    = sitetop_get_option( 'turnstile_site_key', '' );
        if ( ! $enabled || empty( $secret ) || empty( $site ) ) return true; // not configured → skip
        if ( empty( $token ) ) return false; // enabled but no token submitted
        $resp = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', array(
            'timeout' => 8,
            'body'    => array( 'secret' => $secret, 'response' => $token, 'remoteip' => $ip ),
        ) );
        if ( is_wp_error( $resp ) ) return true; // network error → fail open
        if ( (int) wp_remote_retrieve_response_code( $resp ) !== 200 ) return true; // transport issue → fail open
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );
        $GLOBALS['sitetop_turnstile_ket_qua'] = is_array( $body ) ? $body : array();   // 01/12/2026: cho dấu vết captcha widget
        return ! empty( $body['success'] );
    }
}

/**
 * AJAX: widget captcha verification. Called same-origin from page-widget-captcha.php after the
 * visitor solves Turnstile. Verifies the token server-side and, on success, records a short-lived
 * transient bound to the session so verify_and_pay() can require it. (CORS-whitelisted in admin_init.)
 */
add_action( 'wp_ajax_nopriv_sitetop_widget_captcha', 'sitetop_ajax_widget_captcha' );
add_action( 'wp_ajax_sitetop_widget_captcha', 'sitetop_ajax_widget_captcha' );
function sitetop_ajax_widget_captcha() {
    if ( function_exists( 'sitetop_rate_limit_check' ) ) {
        $rate = sitetop_rate_limit_check( 'widget_verify' );
        if ( empty( $rate['allowed'] ) ) wp_send_json_error( 'rate_limited' );
    }
    $session_id = sanitize_text_field( $_POST['session_id'] ?? '' );
    $token      = sanitize_text_field( $_POST['token'] ?? '' );
    if ( empty( $session_id ) || ! preg_match( '/^[A-Za-z0-9]{16,64}$/', $session_id ) ) {
        wp_send_json_error( 'bad_session' );
    }
    /* Captcha widget đang TẮT thì widget thật không vẽ captcha, không bao giờ gọi cổng này (11/12/2026).
       Ai gọi là bản sao widget cũ của công cụ bypass — gắn dấu phiên, xem sitetop_widget_gia_dau_hieu(). */
    if ( function_exists( 'sitetop_widget_gia_bat' ) && sitetop_widget_gia_bat()
         && ! ( get_option( 'sitetop_widget_captcha_enabled', '1' ) === '1' && get_option( 'sitetop_turnstile_site_key', '' ) !== '' ) ) {
        sitetop_widget_gia_chot( $session_id, 'captcha_tat' );
        wp_send_json_error( 'captcha_failed' );
    }
    $ip = function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
    // Xét ĐÚNG công tắc của cổng này, không mượn công tắc của trang đăng nhập.
    $GLOBALS['sitetop_turnstile_ket_qua'] = array();
    $_ts_ok = sitetop_verify_turnstile( $token, $ip, 'widget_captcha_enabled' );
    /* 01/12/2026 — ĐO, KHÔNG CHẶN: "Bot Vượt Link" + bot_vuot_link bản mới giả trọn mọi cổng đang ghi
       dấu vết (header, tham số, nhịp giờ) — không còn dấu nào tách được bot khỏi người thật an toàn.
       Captcha là bước bot phải nhờ dịch vụ giải hộ; Cloudflare trả về tên miền nơi captcha được
       giải (hostname) và lúc giải (challenge_ts). Ghi lại để so bot với người thật trước khi đặt luật. */
    if ( function_exists( 'sitetop_ghi_vet' ) ) {
        $_kq   = (array) ( $GLOBALS['sitetop_turnstile_ket_qua'] ?? array() );
        $_host = isset( $_kq['hostname'] ) ? preg_replace( '/[^a-z0-9.\-]/i', '', (string) $_kq['hostname'] ) : '-';
        $_tuoi = ! empty( $_kq['challenge_ts'] ) ? ( time() - (int) strtotime( (string) $_kq['challenge_ts'] ) ) . 's' : '-';
        $_loi  = ! empty( $_kq['error-codes'] ) ? substr( preg_replace( '/[^a-z0-9\-,]/i', '', implode( ',', (array) $_kq['error-codes'] ) ), 0, 40 ) : '';
        sitetop_ghi_vet( $session_id, $_ts_ok ? 'captcha' : 'captcha_hong',
            'ts_host=' . ( $_host !== '' ? $_host : '-' ) . ' ts_tuoi=' . $_tuoi . ( $_loi !== '' ? ' ts_loi=' . $_loi : '' ) );
    }
    if ( ! $_ts_ok ) {
        wp_send_json_error( 'captcha_failed' );
    }
    // Mark this session as captcha-cleared. TTL = visit max age (2h, xem verify_and_pay age check):
    // captcha giải ở LẦN BẤM ĐẦU vào widget, nhưng user có thể đợi lâu trước khi bấm "LẤY MÃ"
    // (hạn mã 600s tính từ lúc lấy) — TTL 900s cũ hết hạn trước mã → user làm đúng vẫn mất thưởng
    // (lý do captcha_unverified) trong khi khách hàng vẫn bị trừ tiền.
    set_transient( 'sitetop_captcha_ok_' . $session_id, 1, 7200 );
    wp_send_json_success( 'ok' );
}

// AJAX: Deposits (tách ra includes/admin-deposit-ajax.php)

// AJAX: Customer campaign CRUD + shortlink + profile (tách ra includes/customer-campaign-ajax.php)

/** Traffic types (V2: bỏ social) */
function sitetop_get_traffic_types() {
    return array(
        'keyword_search' => array(
            '1step' => 'Keyword 1-Step',
            '2step' => 'Keyword 2-Step',
            'nocode' => 'Keyword No-Code',
        ),
        'traffic_direct' => array(
            '1step' => 'Direct 1-Step',
            '2step' => 'Direct 2-Step',
            'nocode' => 'Direct No-Code',
        ),
    );
}

/** Get reward amount by campaign_type + traffic_type (Flow 8 from CLAUDE.md) */
/**
 * Hạn mức view/IP/ngày THỰC TẾ mà hệ thống áp dụng.
 *
 * Nguồn sự thật là sitetop_ip_view_quota() trong includes/shortlink-ip.php: nó đọc
 * option rồi KẸP CỨNG về 1–2, vì option trên production có thể còn giá trị cũ (5) từ
 * đời trước. In thẳng option ra cho user là hứa một con số hệ thống không bao giờ trả.
 *
 * Hàm này chỉ dùng để HIỂN THỊ, lặp lại đúng phép kẹp đó. Có hai chỗ hiển thị (danh
 * sách quy định và khối rate trong Tổng quan) nên tách ra đây để không bị lệch nhau.
 * Muốn cho phép quá 2 thì phải nới trần trong sitetop_ip_view_quota() TRƯỚC.
 */
function sitetop_effective_ip_limit() {
    $limit = (int) sitetop_get_option( 'shortlink_ip_limit_24h', 2 );
    if ( $limit < 1 || $limit > 2 ) { $limit = 2; }
    return $limit;
}

function sitetop_get_reward_amount( $campaign ) {
    // Priority 1: Campaign-specific user_reward (chế độ USD: đã quy đổi sang USD / view)
    if ( ! empty( $campaign->user_reward ) && $campaign->user_reward > 0 ) {
        return (float) $campaign->user_reward;
    }
    /* CHẾ ĐỘ USD (06/10/2026): rate admin cài là USD / 1.000 view. KHÔNG được rơi xuống mặc
       định 800 ở cuối hàm — 800 là VNĐ, sang USD thành $800 MỖI VIEW. Chưa cài rate thì 0. */
    if ( function_exists( 'sitetop_che_do_usd' ) && sitetop_che_do_usd() ) {
        $usd = sitetop_usd_rate_nghin_view( $campaign->campaign_type ?? 'keyword_search', $campaign->traffic_type ?? '1step' );
        return $usd > 0 ? round( $usd / 1000, SITETOP_USD_LE ) : 0.0;
    }
    // Priority 2: Settings by campaign_type (keyword_search/traffic_direct) + traffic_type (1step/2step/nocode)
    $campaign_type = $campaign->campaign_type ?? 'keyword_search';
    $traffic_type = $campaign->traffic_type ?? '1step';

    if ( $campaign_type === 'keyword_search' ) {
        $key = 'keyword_user_' . $traffic_type; // keyword_user_1step, keyword_user_2step, keyword_user_nocode
    } elseif ( $campaign_type === 'traffic_direct' ) {
        $key = 'direct_user_' . $traffic_type;
    } elseif ( $campaign_type === 'traffic_social' ) {
        $key = 'social_user_' . $traffic_type;
    } else {
        $key = 'keyword_user_' . $traffic_type; // fallback
    }

    $val = sitetop_get_option( $key, 0 );
    if ( $val > 0 ) return (float) $val;

    // Priority 3: Fallback defaults
    $defaults = array( '1step' => 800, '2step' => 1000, 'nocode' => 800 );
    return (float) ( $defaults[ $traffic_type ] ?? 800 );
}

/** Widget JS serve - Widget LUÔN HIỆN (V2: bỏ logic ẩn/hiện) */
function sitetop_serve_widget_js() {
    header( 'Content-Type: application/javascript; charset=UTF-8' );
    nocache_headers(); // Cloudflare không được cache .js (header kèm `private`).
    header( 'Access-Control-Allow-Origin: *' );

    /* File này ~92KB và trước đây gửi kèm `no-store`, nghĩa là trình duyệt phải TẢI LẠI
       TOÀN BỘ ở MỌI lần tải trang — mỗi trang web khách, mỗi lần chuyển trang ở bước 2.
       Đổi sang `no-cache, must-revalidate` + ETag: trình duyệt VẪN hỏi server mỗi lần
       (nên bản vá tới ngay, không bao giờ bị đóng băng như vụ WP Rocket), nhưng nếu nội
       dung không đổi thì server trả 304 vài trăm byte thay vì 92KB.

       ETag băm theo NỘI DUNG ĐÃ SINH, không phải mtime của file: nội dung còn phụ thuộc
       cấu hình (màu, logo, site key captcha, countdown) — đổi cài đặt là ETag đổi theo. */
    ob_start();
    include SITETOP_DIR . '/widget.js.php';
    $js = ob_get_clean();

    $etag = '"' . md5( $js ) . '"';

    /* CACHE BIÊN — 13/09/2026. Đo trước khi làm: mỗi lượt xem trang trên web khách tốn
       ~173ms nạp WordPress + ~78ms tải 37KB, trong khi SINH widget chỉ tốn 5ms (đo bằng
       ?probe=1, thoát ở dòng 21 widget.js.php mà vẫn mất 173ms). Tối ưu widget.js.php là
       vô ích; chỗ duy nhất đáng cắt là để Cloudflare giữ bản sao ở biên.

       `private` trước đây BẮT BUỘC vì zone đang để Browser Cache TTL = 4 tiếng: bỏ nó ra
       là Cloudflare tự áp `max-age=14400` và web khách ôm bản cũ 4 TIẾNG — đúng bẫy đóng
       băng đã mất cả ngày với WP Rocket. Nay đã có Cache Rule "top.js - cache bien" đặt
       Browser TTL = Respect origin, chặn đúng chỗ ghi đè đó.

       Đã CHỨNG MINH 13/09/2026 bằng tham số thử ?thu_cache_bien=1 trước khi bật đại trà:
       Cloudflare trả lại NGUYÊN VĂN header dưới đây, không ghi đè max-age. Đo được byte
       đầu 263ms → 135ms, máy chủ nghĩ 189ms → 60ms.

       TẮT KHẨN CẤP, không cần deploy: xoá Cache Rule "top.js - cache bien" trên Cloudflare.
       Zone chỉ cache .js khi rule cho phép, nên header `public` còn lại trở thành vô hại.

       `max-age=0, must-revalidate` giữ NGUYÊN bảo đảm cũ: trình duyệt vẫn hỏi lại mỗi lần
       nên bản vá tới ngay, không bao giờ đóng băng. `s-maxage=120` chỉ nói với Cloudflare,
       nên đổi cài đặt widget lan hết trong vòng 2 phút.

       Các lối thoát sớm của widget.js.php (chặn IP spam, quá tải) KHÔNG bao giờ tới được
       dòng này — chúng exit ngay trong include ở trên, giữ nguyên `no-store` do
       nocache_headers() đặt. Nhờ vậy phản hồi rỗng không thể lọt vào cache biên rồi phát
       cho mọi khách. Thứ tự đó là điều sống còn: nocache_headers() TRƯỚC include, header
       cache-được SAU. */
    header( 'Cache-Control: public, max-age=0, s-maxage=120, must-revalidate' );
    header( 'ETag: ' . $etag );
    header_remove( 'Expires' );

    /* So ETag phải BỎ QUA tiền tố W/ và dấu nháy. Cloudflare nén phản hồi rồi đổi ETag
       mạnh của mình thành ETag yếu (W/"..."), nên trình duyệt gửi lại bản có W/ — so
       thẳng chuỗi là không bao giờ khớp và lần nào cũng tải lại đủ 92KB.
       Trình duyệt cũng có thể gửi nhiều ETag cách nhau bởi dấu phẩy. */
    $inm = trim( (string) ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) );
    if ( $inm !== '' ) {
        $want = trim( $etag, '"' );
        foreach ( explode( ',', $inm ) as $cand ) {
            $cand = trim( $cand );
            $cand = preg_replace( '/^W\//i', '', $cand );
            if ( trim( $cand, '"' ) === $want ) {
                status_header( 304 );
                exit;
            }
        }
    }
    echo $js;
    exit;
}

/** CORS headers for widget AJAX (cross-origin from target websites)
 *  Must use admin_init (not plugins_loaded) because admin-ajax.php calls
 *  send_origin_headers() AFTER plugins_loaded, which overrides our headers */
add_action( 'admin_init', function() {
    if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) return;
    $action = $_REQUEST['action'] ?? '';
    if ( empty( $action ) ) return;
    $widget_actions = array(
        'sitetop_widget_verify_access', 'sitetop_widget_start_timer', 'sitetop_widget_captcha',
        'sitetop_unlock_heartbeat', 'sitetop_get_code', 'sitetop_track_adblock',
        'sitetop_report_behavior', 'sitetop_check_code_ready',
        'sitetop_track_google_click', 'sitetop_track_direct_click',
        'sitetop_track_social_click', 'sitetop_verify_shortlink_code',
        /* Nhịp hiện diện — thiếu ở đây là trình duyệt CHẶN bằng CORS: máy chủ không bao
           giờ nhận được nhịp nên chốt "rời hẳn website" không kích hoạt, mà console của
           web khách thì cứ 10 giây lại nhả một lỗi đỏ. */
        'sitetop_widget_ping', 'sitetop_widget_left',
    );
    if ( in_array( $action, $widget_actions ) ) {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ( ! empty( $origin ) ) {
            header( 'Access-Control-Allow-Origin: ' . $origin, true );
            header( 'Access-Control-Allow-Credentials: true' );
        } else {
            header( 'Access-Control-Allow-Origin: *', true );
        }
        header( 'Access-Control-Allow-Methods: POST, OPTIONS' );
        header( 'Access-Control-Allow-Headers: Content-Type' );
        if ( $_SERVER['REQUEST_METHOD'] === 'OPTIONS' ) { exit; }
    }
}, 0 );

/* ============================================================
   CRON SCHEDULES
   ============================================================ */
add_filter( 'cron_schedules', function( $schedules ) {
    $schedules['every_5_min'] = array( 'interval' => 300, 'display' => 'Every 5 minutes' );
    $schedules['every_15_min'] = array( 'interval' => 900, 'display' => 'Every 15 minutes' );
    return $schedules;
});

add_action( 'init', function() {
    $crons = array(
        'sitetop_5min_cron'    => 'every_5_min',
        'sitetop_15min_cron'   => 'every_15_min',
        'sitetop_hourly_cron'  => 'hourly',
        'sitetop_daily_cron'   => 'daily',
    );
    foreach ( $crons as $hook => $schedule ) {
        if ( ! wp_next_scheduled( $hook ) ) wp_schedule_event( time(), $schedule, $hook );
    }
});

// 5 min: auto-pause insufficient campaigns + cleanup cache files + expired transients
add_action( 'sitetop_5min_cron', function() {
    if ( function_exists('sitetop_auto_pause_insufficient_campaigns') )
        sitetop_auto_pause_insufficient_campaigns();
    if ( function_exists('sitetop_ddos_cleanup_files') )
        sitetop_ddos_cleanup_files();
    if ( function_exists('sitetop_ratelimit_cleanup_files') )
        sitetop_ratelimit_cleanup_files();
    // Dọn thêm bằng bộ gom rác có trần — cron chạy nền nên cho trần rộng.
    if ( function_exists('sitetop_gc_cache_files') )
        sitetop_gc_cache_files( true, 200000, 50000 );
    if ( function_exists('sitetop_cleanup_expired_transients') )
        sitetop_cleanup_expired_transients();
    // Mốc hẹn giờ cũ của plugin cầu nối (xem chú thích hàm) — tồn đọng chết trong wp_options.
    if ( function_exists('sitetop_don_moc_ttplb') )
        sitetop_don_moc_ttplb();
});

// 15 min: auto-resume paused campaigns
add_action( 'sitetop_15min_cron', function() {
    if ( function_exists('sitetop_auto_resume_paused_campaigns') )
        sitetop_auto_resume_paused_campaigns();
});

// Hourly: distribution rebalance, cache, low balance alerts
add_action( 'sitetop_hourly_cron', function() {
    if ( function_exists('sitetop_update_hourly_adjustments') )
        sitetop_update_hourly_adjustments();
    if ( function_exists('sitetop_cache_eligible_campaigns') )
        sitetop_cache_eligible_campaigns();
    if ( function_exists('sitetop_check_low_balance_alerts') )
        sitetop_check_low_balance_alerts();
});


// AJAX: Load more - user + customer (tách ra includes/admin-load-more.php + customer-load-more.php)

// Daily: cleanup, counter sync
add_action( 'sitetop_daily_cron', function() {
    if ( function_exists('sitetop_run_database_cleanup') )
        sitetop_run_database_cleanup();
    if ( function_exists('sitetop_sync_shortlink_counters') )
        sitetop_sync_shortlink_counters();
    if ( function_exists('sitetop_sync_campaign_counters') )
        sitetop_sync_campaign_counters();
    if ( function_exists('sitetop_cleanup_inactive_users') )
        sitetop_cleanup_inactive_users();
    if ( function_exists('sitetop_auto_delete_old_customers') )
        sitetop_auto_delete_old_customers();
});

// One-time counter sync after deploy (runs once per code version)
add_action( 'admin_init', function() {
    $ver = 'counter_sync_v3';
    if ( get_option( "sitetop_{$ver}" ) ) return;
    if ( function_exists('sitetop_sync_shortlink_counters') ) sitetop_sync_shortlink_counters();
    if ( function_exists('sitetop_sync_campaign_counters') ) sitetop_sync_campaign_counters();
    update_option( "sitetop_{$ver}", 1 );
}, 99 );

// One-time migration: ensure skip_reasons column exists on shortlink_visits.
// v2: chỉ set flag khi cột THỰC SỰ tồn tại sau ALTER — v1 set flag kể cả khi ALTER fail,
// khiến verify_and_pay ghi cột không tồn tại → UPDATE fail sau khi đã trả tiền (multi-pay).
// verify_and_pay chỉ ghi skip_reasons khi flag này bật (xem shortlink-verification.php).
add_action( 'admin_init', function() {
    $ver = 'migration_skip_reasons_v2';
    if ( get_option( "sitetop_{$ver}" ) ) return;
    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';
    $has_col = $wpdb->get_results( "SHOW COLUMNS FROM {$p}shortlink_visits LIKE 'skip_reasons'" );
    if ( empty( $has_col ) ) {
        $wpdb->query( "ALTER TABLE {$p}shortlink_visits ADD COLUMN skip_reasons text NULL" );
        $has_col = $wpdb->get_results( "SHOW COLUMNS FROM {$p}shortlink_visits LIKE 'skip_reasons'" );
    }
    if ( ! empty( $has_col ) ) {
        update_option( "sitetop_{$ver}", 1 );
    }
}, 99 );

// One-time fix: update unlock info text in DB (runs on ANY page load)
add_action( 'wp_loaded', function() {
    if ( get_option( 'sitetop_fix_unlock_info_v2' ) ) return;
    $content = get_option( 'sitetop_unlock_info_content', '' );
    if ( $content ) {
        $new = str_replace(
            array( '500đ-550đ', '100.000đ' ),
            array( '500đ-1.000đ', '50.000đ' ),
            $content
        );
        if ( $new !== $content ) update_option( 'sitetop_unlock_info_content', $new );
    }
    update_option( 'sitetop_fix_unlock_info_v2', 1 );
});


// Floating contact button (tách ra includes/floating-contact.php)


/* ONE-TIME FIX: Đã xóa — script bù thưởng from_google đã chạy xong hoặc gây DB overload.
   Nếu cần chạy lại, dùng AJAX diagnostic endpoint thay vì admin_init. */


/* ============================================================
   KHÔNG YÊU CẦU CHUYỂN ĐỘNG — cờ riêng TỪNG CAMP (04/10/2026)

   Camp bật cờ này thì user KHÔNG bị đòi cuộn trang / chạm / click trên web đích: vào web,
   bấm nút widget xác minh xong là đồng hồ chạy thẳng hết onsite của camp rồi hiện mã như cũ.
   Camp tắt cờ (mặc định 0) giữ NGUYÊN 100% luồng hiện tại.

   ĐỌC QUA HÀM NÀY, ĐỪNG ĐỌC THẲNG CỘT: cột được thêm bằng migration chạy ở init, nên trong
   khoảng giữa lúc deploy và lúc migration xong, mọi câu SELECT/INSERT có tên cột này đều lỗi
   — camp không tạo được, widget không xác minh được. Chưa có cột = trả 0 = y hệt hành vi cũ.
   ============================================================ */
function sitetop_camp_khong_doi_cd( $camp_id ) {
    $camp_id = (int) $camp_id;
    if ( $camp_id <= 0 ) return 0;
    if ( ! get_option( 'sitetop_migration_khong_doi_cd_v1' ) ) return 0;
    static $nho = array();
    if ( isset( $nho[ $camp_id ] ) ) return $nho[ $camp_id ];
    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';
    $nho[ $camp_id ] = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT khong_doi_cd FROM {$p}keyword_campaigns WHERE id = %d", $camp_id ) );
    return $nho[ $camp_id ];
}
