<?php
/**
 * CẦU NỐI sitetop.net (NGUỒN) ⇄ sitetop.one (POOL) — 07/10/2026, chủ site yêu cầu:
 *   1. Tại .one có công tắc "Nhận nhiệm vụ từ .net" ON/OFF.
 *   2. ON: camp đang ACTIVE bên .net và được đánh dấu "cho phép nhận nguồn" được đồng bộ sang .one
 *      (vào bảng chiến dịch của .one dưới tài khoản khách hàng liên kết).
 *   3. User .one làm nhiệm vụ như bình thường — tracking, xác nhận, trả thưởng theo đúng cơ chế .one.
 *   4+5. Camp shortlink: mã do HỆ THỐNG .NET cấp (widget .net trên web khách), trạng thái hoàn thành
 *      và mã lấy từ .net — .one chỉ xác nhận lại với .net rồi mới trả thưởng user.
 *   6. OFF: mọi camp .net đang hiện trên .one tạm dừng ngay; camp nội bộ .one không đụng.
 *
 * MÔ HÌNH "PHIÊN GƯƠNG" (chọn sau khi đọc docs/BRIDGE-LESSONS.md + plugin ttp-lentop-bridge cũ):
 *   - .one tạo lượt như thường. Nếu camp là camp .net thì gọi .net (server-to-server, ký HMAC) đăng ký
 *     ĐÚNG session_id đó thành một lượt trên .net, thuộc tài khoản "pool_sitetop_one" + shortlink nội bộ.
 *   - Widget .net trên web khách khớp lượt theo IP như mọi lượt khác → đồng hồ, chống gian lận, cấp mã
 *     100% theo luồng .net. Cấp mã xong .net báo .one "phiên này đã có mã" (không gửi mã).
 *   - Khách gõ mã ở trang nhiệm vụ .one → .one hỏi .net xác minh mã (sitetop_verify_and_pay bên .net
 *     trừ tiền khách .net, cộng view; KHÔNG trả thưởng cho tài khoản pool). .net gật thì .one ghi mã +
 *     cờ vào lượt của mình rồi chạy nguyên sitetop_verify_and_pay của .one → trả thưởng user theo .one.
 *   - Hai sổ tiền độc lập: .net trừ khách hàng của .net; .one trừ "khách hàng liên kết" (tài khoản nội
 *     bộ, admin nạp qua form Nạp tiền) và trả user. Giống plugin cũ, không phát minh thêm.
 *
 * BẢO MẬT: HMAC-SHA256 ký `ts.body`, cửa sổ 10 phút, so host đối tác; phản hồi phải mang dấu st=1
 * (không tin HTTP 200 trần — bài học 6); 415/403 thì gửi lại dạng form `payload=` (bài học WAF).
 * Khoá bí mật chỉ nằm trong wp_options của HAI site, không bao giờ in ra chat/log.
 *
 * File này GIỐNG HỆT ở hai theme. Vai trò quyết định bằng hằng SITETOP_CN_VAI_TRO (functions.php).
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'SITETOP_CN_NS' ) ) define( 'SITETOP_CN_NS', 'sitetop-cn/v1' );
if ( ! defined( 'SITETOP_CN_UA' ) ) {
    // Bài học 3 của cầu nối cũ: WAF chặn UA "WordPress/x" của wp_remote_*; UA trình duyệt thì cho qua.
    define( 'SITETOP_CN_UA', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 SiteTopBridge/1.0' );
}

/* ============================================================
   CẤU HÌNH CHUNG
   ============================================================ */

/** 'nguon' (sitetop.net — có camp, có widget) hay 'pool' (sitetop.one — nhận camp, trả thưởng user). */
function sitetop_cn_vai_tro() {
    if ( defined( 'SITETOP_CN_VAI_TRO' ) ) return SITETOP_CN_VAI_TRO === 'pool' ? 'pool' : 'nguon';
    $host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
    return ( strpos( $host, 'sitetop.one' ) !== false ) ? 'pool' : 'nguon';
}
/* HAI CHIỀU (02/12/2026, chủ site: "tôi cũng muốn làm cho .one đẩy camp sang .net giống như .net hiện tại đẩy camp sang .one"):
   mỗi site đóng CẢ HAI vai cùng lúc — gửi camp của mình (vai nguồn) và nhận camp của bên kia (vai pool). Mỗi chiều có công tắc
   riêng: gửi = sitetop_cn_bat + cờ từng camp; nhận = sitetop_cn_nhan. sitetop_cn_vai_tro() nay là VAI GỐC của site (đặt tên
   tài khoản, mặc định công tắc): .net gốc 'nguon', .one gốc 'pool'. Camp nhận từ bên kia KHÔNG BAO GIỜ được gửi ngược lại. */
function sitetop_cn_la_pool()  { return true; }
function sitetop_cn_la_nguon() { return true; }

/** Hậu tố ngắn của một host: sitetop.one → 'one'. Dùng đặt tên tài khoản/nhãn theo chiều. */
function sitetop_cn_duoi( $host ) {
    $host = strtolower( (string) $host );
    $p = strrpos( $host, '.' );
    $d = $p === false ? $host : substr( $host, $p + 1 );
    $d = preg_replace( '/[^a-z0-9]/', '', $d );
    return $d !== '' ? $d : 'doitac';
}
/** Nhãn ngắn của site bên kia / site mình: '.net', '.one'. */
function sitetop_cn_ten_doi_tac() { return '.' . sitetop_cn_duoi( sitetop_cn_doi_tac_host() ); }
function sitetop_cn_ten_minh()    { return '.' . sitetop_cn_duoi( sitetop_cn_self_host() ); }
/** Tên đăng nhập chuẩn hoá theo host bên kia: sitetop.one → sitetop_one. */
function sitetop_cn_host_slug() { return preg_replace( '/[^a-z0-9_]/', '_', sitetop_cn_doi_tac_host() ); }

function sitetop_cn_secret() {
    return trim( (string) get_option( 'sitetop_cn_secret', '' ) );
}

/** URL gốc của site bên kia (mặc định theo vai trò; đổi được ở Cài đặt — local test trỏ về localhost). */
function sitetop_cn_doi_tac_url() {
    $u = trim( (string) get_option( 'sitetop_cn_doi_tac_url', '' ) );
    if ( $u === '' ) $u = sitetop_cn_vai_tro() === 'pool' ? 'https://sitetop.net' : 'https://sitetop.one';
    return untrailingslashit( $u );
}
function sitetop_cn_doi_tac_host() {
    return strtolower( (string) wp_parse_url( sitetop_cn_doi_tac_url(), PHP_URL_HOST ) );
}
function sitetop_cn_self_host() {
    return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/** Pool: công tắc "Nhận nhiệm vụ từ .net". Nguồn: công tắc "Cho sitetop.one nhận camp". */
function sitetop_cn_nhan() { return (int) get_option( 'sitetop_cn_nhan', 0 ) === 1; }
/* Mặc định công tắc GỬI: site gốc nguồn (.net) = ON như trước; site gốc pool (.one) = OFF tới khi admin bật (02/12/2026). */
function sitetop_cn_nguon_bat() { return (int) get_option( 'sitetop_cn_bat', sitetop_cn_vai_tro() === 'nguon' ? 1 : 0 ) === 1; }

/** Nhật ký ngắn cho bảng admin (50 dòng gần nhất) — KHÔNG ghi khoá, không ghi mã. */
function sitetop_cn_log( $dong ) {
    $nk = get_option( 'sitetop_cn_nhat_ky', array() );
    if ( ! is_array( $nk ) ) $nk = array();
    $nk[] = sitetop_current_time() . ' ' . mb_substr( (string) $dong, 0, 300 );
    if ( count( $nk ) > 50 ) $nk = array_slice( $nk, -50 );
    update_option( 'sitetop_cn_nhat_ky', $nk, false );
}

/* ============================================================
   KÝ / GỌI / XÁC THỰC
   ============================================================ */

function sitetop_cn_ky( $ts, $body, $secret = null ) {
    if ( null === $secret ) $secret = sitetop_cn_secret();
    return hash_hmac( 'sha256', $ts . '.' . $body, $secret );
}

/**
 * Gọi sang site bên kia. Trả mảng JSON (đã có dấu st=1) hoặc WP_Error.
 * $blocking=false: bắn rồi quên (chỉ dùng cho tín hiệu không quan trọng).
 */
function sitetop_cn_goi( $duong, $payload, $blocking = true, $timeout = 4 ) {
    $secret = sitetop_cn_secret();
    if ( $secret === '' ) return new WP_Error( 'cn_chua_cau_hinh', 'Cầu nối chưa có khoá bí mật' );

    $url  = sitetop_cn_doi_tac_url() . '/wp-json/' . SITETOP_CN_NS . '/' . ltrim( (string) $duong, '/' );
    $body = wp_json_encode( $payload );
    $ts   = (string) time();
    $args = array(
        'timeout'    => $blocking ? $timeout : 0.5,
        'blocking'   => (bool) $blocking,
        'user-agent' => SITETOP_CN_UA,
        'headers'    => array(
            'Content-Type'    => 'application/json; charset=utf-8',
            'Accept'          => 'application/json',
            'Accept-Language' => 'vi,en;q=0.8',
            'X-St-Ts'         => $ts,
            'X-St-Sign'       => sitetop_cn_ky( $ts, $body, $secret ),
            'X-St-Host'       => sitetop_cn_self_host(),
        ),
        'body'       => $body,
    );
    $r = wp_remote_post( $url, $args );
    if ( ! $blocking ) return true;
    if ( is_wp_error( $r ) ) return $r;

    $code = (int) wp_remote_retrieve_response_code( $r );
    if ( in_array( $code, array( 415, 403, 406 ), true ) ) {
        // WAF từ chối JSON vào wp-json (415/403 openresty/ModSecurity) → gửi lại dạng form,
        // chữ ký vẫn ký trên chuỗi JSON gốc nên bên nhận xác thực y nguyên.
        $args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
        $args['body'] = array( 'payload' => $body );
        $r = wp_remote_post( $url, $args );
        if ( is_wp_error( $r ) ) return $r;
        $code = (int) wp_remote_retrieve_response_code( $r );
    }
    $data = json_decode( (string) wp_remote_retrieve_body( $r ), true );
    if ( $code < 200 || $code >= 300 ) {
        $msg = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : ( 'HTTP ' . $code );
        return new WP_Error( 'cn_http_' . $code, $msg, $data );
    }
    if ( ! is_array( $data ) || (int) ( $data['st'] ?? 0 ) !== 1 ) {
        return new WP_Error( 'cn_khong_dau', 'Phản hồi không có dấu xác nhận của cầu nối (cache/WAF?)' );
    }
    return $data;
}

/** Body hiệu lực của request đến: JSON thô, hoặc field 'payload' khi bên gửi phải đổi sang form. */
function sitetop_cn_than( $req ) {
    $raw = (string) $req->get_body();
    if ( $raw !== '' && null !== json_decode( $raw, true ) ) return $raw;
    $pl = $req->get_param( 'payload' );
    if ( is_string( $pl ) && $pl !== '' ) {
        if ( null !== json_decode( $pl, true ) ) return $pl;
        $un = wp_unslash( $pl );
        if ( null !== json_decode( $un, true ) ) return $un;
    }
    return $raw;
}

/** Xác thực request đến. Trả mảng payload hoặc WP_Error (kèm status HTTP). */
function sitetop_cn_xac_thuc( $req ) {
    $secret = sitetop_cn_secret();
    if ( $secret === '' ) return new WP_Error( 'cn_tat', 'Cầu nối chưa cấu hình khoá.', array( 'status' => 503 ) );
    $ts   = (string) $req->get_header( 'x_st_ts' );
    $sign = (string) $req->get_header( 'x_st_sign' );
    $body = sitetop_cn_than( $req );
    if ( $ts === '' || $sign === '' ) return new WP_Error( 'cn_no_sign', 'Thiếu chữ ký.', array( 'status' => 401 ) );
    if ( abs( time() - (int) $ts ) > 600 ) return new WP_Error( 'cn_stale', 'Chữ ký hết hạn.', array( 'status' => 401 ) );
    if ( ! hash_equals( sitetop_cn_ky( $ts, $body, $secret ), $sign ) ) {
        return new WP_Error( 'cn_bad_sign', 'Chữ ký không hợp lệ.', array( 'status' => 401 ) );
    }
    $host = strtolower( (string) $req->get_header( 'x_st_host' ) );
    $peer = sitetop_cn_doi_tac_host();
    if ( $peer !== '' && $host !== $peer ) {
        return new WP_Error( 'cn_nguon_la', 'Không phải site đối tác.', array( 'status' => 403 ) );
    }
    $p = json_decode( $body, true );
    return is_array( $p ) ? $p : array();
}

/** Phản hồi chuẩn: luôn có dấu st=1 để bên gọi biết handler THẬT đã chạy. */
function sitetop_cn_tra( $data ) {
    return rest_ensure_response( array_merge( array( 'st' => 1 ), (array) $data ) );
}

/** Việc làm SAU khi đã trả lời khách (không kéo dài request): xếp hàng, chạy ở shutdown. */
function sitetop_cn_hau_ky( $viec ) {
    static $hang = array(); static $gan = false;
    $hang[] = $viec;
    if ( ! $gan ) {
        $gan = true;
        add_action( 'shutdown', function () use ( &$hang ) {
            /* Trả HẾT phản hồi cho người dùng trước rồi mới gọi sang site bên kia. Hosting chạy LiteSpeed (LSAPI):
               PHP ở đó KHÔNG có fastcgi_finish_request() (chỉ PHP-FPM có) mà là litespeed_finish_request() — thiếu
               vế này thì admin bấm "Lưu" camp phải chờ cả chuỗi .net → .one → .net, tới 10 giây (11/10/2026). */
            if ( function_exists( 'fastcgi_finish_request' ) ) @fastcgi_finish_request();
            elseif ( function_exists( 'litespeed_finish_request' ) ) @litespeed_finish_request();
            foreach ( $hang as $v ) { try { call_user_func( $v ); } catch ( \Throwable $e ) { error_log( 'SiteTop cầu nối hậu kỳ: ' . $e->getMessage() ); } }
        }, 99 );
    }
}

/* ============================================================
   ĐĂNG KÝ REST — hai vai trò, hai bộ cổng
   ============================================================ */
add_action( 'rest_api_init', function () {
    $pub = array( 'permission_callback' => '__return_true', 'methods' => 'POST' );
    register_rest_route( SITETOP_CN_NS, '/ping', $pub + array( 'callback' => 'sitetop_cn_rest_ping' ) );
    // Vai nguồn (gửi camp của mình)
    register_rest_route( SITETOP_CN_NS, '/camps',      $pub + array( 'callback' => 'sitetop_cn_rest_camps' ) );
    register_rest_route( SITETOP_CN_NS, '/phien',      $pub + array( 'callback' => 'sitetop_cn_rest_phien' ) );
    register_rest_route( SITETOP_CN_NS, '/xac-minh',   $pub + array( 'callback' => 'sitetop_cn_rest_xac_minh' ) );
    register_rest_route( SITETOP_CN_NS, '/trang-thai', $pub + array( 'callback' => 'sitetop_cn_rest_trang_thai' ) );
    // Vai pool (nhận camp của bên kia)
    register_rest_route( SITETOP_CN_NS, '/san-sang',   $pub + array( 'callback' => 'sitetop_cn_rest_san_sang' ) );
    register_rest_route( SITETOP_CN_NS, '/dong-bo',    $pub + array( 'callback' => 'sitetop_cn_rest_dong_bo' ) );
} );

function sitetop_cn_rest_ping( $req ) {
    $p = sitetop_cn_xac_thuc( $req );
    if ( is_wp_error( $p ) ) return $p;
    return sitetop_cn_tra( array( 'ok' => true, 'vai_tro' => sitetop_cn_vai_tro(), 'host' => sitetop_cn_self_host(), 'gio' => sitetop_current_time() ) );
}

/* ============================================================
   NGUỒN (.net): cột cho_phep_nguon, tài khoản pool, cổng REST, báo "có mã"
   ============================================================ */

/** Migration cột cho_phep_nguon — y hệt cách thêm khong_doi_cd (cờ chỉ đặt khi SHOW COLUMNS thấy cột). */
add_action( 'init', function () {
    if ( ! sitetop_cn_la_nguon() ) return;
    if ( get_option( 'sitetop_migration_cho_phep_nguon_v1' ) ) return;
    global $wpdb;
    $bang = $wpdb->prefix . SITETOP_PREFIX . 'keyword_campaigns';
    $wpdb->hide_errors();
    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    if ( empty( $cot ) ) { $wpdb->show_errors(); return; }
    if ( ! in_array( 'cho_phep_nguon', $cot, true ) ) {
        $wpdb->query( "ALTER TABLE {$bang} ADD COLUMN cho_phep_nguon TINYINT(1) NOT NULL DEFAULT 0" );
        $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    }
    $wpdb->show_errors();
    if ( in_array( 'cho_phep_nguon', $cot, true ) ) update_option( 'sitetop_migration_cho_phep_nguon_v1', time(), true ); // nạp sẵn: đọc ở mọi request (11/10/2026)
}, 24 );

function sitetop_cn_co_cot_cho_phep() { return (bool) get_option( 'sitetop_migration_cho_phep_nguon_v1' ); }

/** Tài khoản user "pool_sitetop_one" trên .net — chủ của mọi lượt gương. Tạo lười, nhớ id vào option. */
function sitetop_cn_pool_user_id() {
    $id = (int) get_option( 'sitetop_cn_pool_user', 0 );
    if ( $id > 0 && get_userdata( $id ) ) return $id;
    $ten = 'pool_' . sitetop_cn_host_slug();   // .net: pool_sitetop_one · .one: pool_sitetop_net
    $u = get_user_by( 'login', $ten );
    if ( $u ) {
        $id = (int) $u->ID;
    } else {
        add_filter( 'pre_wp_mail', '__return_false', 99 );
        $id = wp_insert_user( array(
            'user_login'   => $ten,
            'user_pass'    => wp_generate_password( 40, true, true ),
            'user_email'   => str_replace( '_', '-', $ten ) . '@' . sitetop_cn_self_host(),
            'display_name' => 'Pool ' . sitetop_cn_doi_tac_host(),
            'role'         => 'subscriber',
        ) );
        remove_filter( 'pre_wp_mail', '__return_false', 99 );
        if ( is_wp_error( $id ) ) { sitetop_cn_log( 'Không tạo được user pool: ' . $id->get_error_message() ); return 0; }
        $id = (int) $id;
    }
    update_user_meta( $id, 'sitetop_cn_pool', 1 );   // cron dọn user inactive phải chừa tài khoản này
    update_option( 'sitetop_cn_pool_user', $id, false );
    return $id;
}

/** Shortlink nội bộ (status 'disabled' — không ai ghé được) để lượt gương có shortlink_id hợp lệ. */
function sitetop_cn_pool_shortlink_id() {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $id = (int) get_option( 'sitetop_cn_pool_shortlink', 0 );
    if ( $id > 0 && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}user_shortlinks WHERE id = %d", $id ) ) ) return $id;
    $uid = sitetop_cn_pool_user_id();
    if ( ! $uid ) return 0;
    $ma = 'pool-' . sitetop_cn_duoi( sitetop_cn_doi_tac_host() );   // .net: pool-one · .one: pool-net
    $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}user_shortlinks WHERE code = %s LIMIT 1", $ma ) );
    if ( ! $id ) {
        $wpdb->insert( "{$p}user_shortlinks", array(
            'user_id' => $uid, 'code' => $ma, 'alias' => null,
            'original_url' => sitetop_cn_doi_tac_url(), 'fallback_url' => '',
            'status' => 'disabled', 'created_via' => 'cau_noi', 'created_at' => sitetop_current_time(),
        ) );
        $id = (int) $wpdb->insert_id;
    }
    if ( $id ) update_option( 'sitetop_cn_pool_shortlink', $id, false );
    return $id;
}

/** Camp này có đang bật "cho phép nhận nguồn" không — để MỌI lần sửa camp đang chia (daily, từ khoá, URL, giá…) đều báo pool. */
function sitetop_cn_camp_duoc_chia( $camp_id ) {
    if ( ! sitetop_cn_la_nguon() || ! sitetop_cn_co_cot_cho_phep() ) return false;
    $camp_id = (int) $camp_id;
    if ( $camp_id <= 0 ) return false;
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    return 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT cho_phep_nguon FROM {$p}keyword_campaigns WHERE id = %d", $camp_id ) );
}

/** Lượt này có phải lượt gương của pool không (shortlink nội bộ)? Dùng trong sitetop_verify_and_pay. */
function sitetop_cn_la_luot_pool( $visit ) {
    if ( ! sitetop_cn_la_nguon() || ! is_object( $visit ) ) return false;
    $sl = (int) get_option( 'sitetop_cn_pool_shortlink', 0 );
    return $sl > 0 && (int) ( $visit->shortlink_id ?? 0 ) === $sl;
}

/** Kiểu nút widget của site nguồn (màu, chữ, icon) — pool vẽ ĐÚNG nút này ở bước "click vào nút" (chủ site 08/10/2026:
 *  trang nhiệm vụ .one đang vẽ nút .one trong khi nút thật trên web khách là nút .net). */
function sitetop_cn_kieu_nut_widget() {
    return array(
        'text'   => (string) get_option( 'sitetop_widget_button_text', 'LẤY MÃ' ),
        'color'  => (string) get_option( 'sitetop_widget_color', '#1E5EFF' ),
        'tcolor' => (string) get_option( 'sitetop_widget_text_color', '#ffffff' ),
        'icon'   => (string) get_option( 'sitetop_widget_icon', '' ),
    );
}

/** Dữ liệu camp gửi sang pool — chỉ các trường pool cần để hiện nhiệm vụ y hệt. */
function sitetop_cn_camp_ra( $kc, $daily_con_lai, $so_lieu = null ) {
    return array(
        'so_lieu'               => $so_lieu,   // số liệu CHUẨN của nguồn hôm nay (12/10/2026) — pool hiển thị đúng số này
        'widget'                => sitetop_cn_kieu_nut_widget(),
        'id'                    => (int) $kc->id,
        'title'                 => (string) $kc->title,
        'keyword'               => (string) $kc->keyword,
        'target_url'            => (string) $kc->target_url,
        'destination_urls'      => (string) ( $kc->destination_urls ?? '' ),
        'target_title'          => (string) ( $kc->target_title ?? '' ),
        'target_description'    => (string) ( $kc->target_description ?? '' ),
        'screenshot_desktop_url'=> (string) ( $kc->screenshot_desktop_url ?? '' ),
        'screenshot_mobile_url' => (string) ( $kc->screenshot_mobile_url ?? '' ),
        'nocode_screenshot_url' => (string) ( $kc->nocode_screenshot_url ?? '' ),
        'step2_image_url'       => (string) ( $kc->step2_image_url ?? '' ),
        'step2_target_url'      => (string) ( $kc->step2_target_url ?? '' ),
        'kw_bat_go_tay'         => (int) ( $kc->kw_bat_go_tay ?? 0 ),
        'khong_doi_cd'          => (int) ( $kc->khong_doi_cd ?? 0 ),
        'serp_page'             => (int) ( $kc->serp_page ?? 1 ),
        'price_per_view'        => (float) $kc->price_per_view,
        'countdown_seconds'     => (int) $kc->countdown_seconds,
        'traffic_type'          => (string) $kc->traffic_type,
        'campaign_type'         => (string) ( $kc->task_type ?: $kc->campaign_type ),
        'onsite_time'           => (int) $kc->onsite_time,
        'fixed_code'            => (string) ( $kc->fixed_code ?? '' ),
        'daily_traffic'         => (int) $daily_con_lai,
        'quantity'              => (int) $kc->quantity,
        'completed'             => (int) $kc->completed,
        'updated_at'            => (string) $kc->updated_at,
    );
}

/** Danh sách camp .net đang active + cho phép nhận nguồn + còn hạn mức hôm nay + khách còn tiền. */
function sitetop_cn_camps_cho_pool() {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    if ( ! sitetop_cn_co_cot_cho_phep() ) return array();
    $today = date( 'Y-m-d', strtotime( sitetop_current_time() ) );
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT kc.*, co.task_type, co.daily_traffic AS order_daily_traffic
         FROM {$p}keyword_campaigns kc
         INNER JOIN {$p}customer_orders co ON co.id = kc.order_id
         WHERE kc.status = 'active' AND co.status = 'active' AND kc.cho_phep_nguon = 1
           AND (kc.start_date IS NULL OR kc.start_date <= %s)
           AND (kc.end_date IS NULL OR kc.end_date >= %s)
         ORDER BY kc.id ASC", $today, $today ) );
    $min_balance = (int) sitetop_get_option( 'customer_min_balance', 20000 );
    $out = array();
    foreach ( (array) $rows as $kc ) {
        if ( sitetop_cn_la_camp_nguon( $kc ) ) continue;   // camp NHẬN từ bên kia — không gửi ngược lại (hai chiều, 02/12/2026)
        $loai = $kc->task_type ?: $kc->campaign_type;
        if ( $loai === 'keyword_search' && trim( (string) $kc->keyword ) === '' ) continue;
        $bal = function_exists( 'sitetop_get_customer_balance_amount' ) ? sitetop_get_customer_balance_amount( (int) $kc->customer_id ) : 0;
        if ( $bal === false || (float) $bal <= $min_balance + max( (float) $kc->price_per_view, 5000 ) ) continue;
        $daily = (int) $kc->daily_traffic > 0 ? (int) $kc->daily_traffic : ( (int) $kc->order_daily_traffic > 0 ? (int) $kc->order_daily_traffic : 10 );
        /* Trần ngày TOÀN HỆ (bài học 14): phần gửi pool = daily − view NỘI BỘ của nguồn hôm nay. KHÔNG trừ view do pool
           làm (lượt gương, shortlink nội bộ pool) vì pool tự đếm phần của mình — trừ nữa là trừ hai lần, pool giao thiếu
           (chủ site 08/10: .net 5/15 mà .one chỉ thấy 5/10). Admin/khách đổi daily ở nguồn → số này đổi theo ngay. */
        /* 12/10/2026 (chủ site: "đồng bộ số liệu camp giữa .one và .net"): một câu gộp cho cả nội bộ / pool / tổng / chốt sớm.
           Camp ĐỦ HẠN theo TỔNG (gồm cả view pool đã làm) thì không gửi nữa → pool tạm dừng; trước chỉ xét nội bộ nên camp
           đã đủ 500 vẫn nằm trong danh sách. Phần gửi pool làm hạn mức riêng vẫn = daily − nội bộ (pool tự đếm phần mình). */
        $so = sitetop_cn_so_lieu_nguon( (int) $kc->id, $daily, (int) $kc->completed );
        if ( $so['con'] <= 0 ) continue;
        /* HẠN RIÊNG bên .one (13/10/2026 chiều): chỉ là trần thêm cho phần pool tự làm — pool đã làm đủ hạn riêng thì thôi gửi.
           Camp đủ hạn ngày .net theo TỔNG (vế trên) vẫn dừng như cũ: ".one hỗ trợ .net chạy cho nhanh đủ", KHÔNG cộng dồn. */
        $rieng = sitetop_cn_han_rieng_pool_cua( (int) $kc->id );
        if ( $rieng > 0 && $so['pool'] >= $rieng ) continue;
        $con = $daily - $so['noi_bo'];
        if ( $con <= 0 ) continue;
        $out[] = sitetop_cn_camp_ra( $kc, $con, $so );
    }
    return $out;
}

/** [ngày 00:00:00, ngày kế 00:00:00) theo giờ hệ thống — lọc khoảng để dùng chỉ mục (DATE(created_at) thì không). */
function sitetop_cn_khoang_ngay( $ngay ) {
    $ngay = date( 'Y-m-d', strtotime( (string) $ngay ) );
    return array( $ngay . ' 00:00:00', date( 'Y-m-d', strtotime( $ngay . ' +1 day' ) ) . ' 00:00:00' );
}

/**
 * NGUỒN — số liệu chuẩn hôm nay của một camp đang chia (12/10/2026). Cùng công thức "verified hoặc khách đã trả" mà admin
 * .net, trang khách .net và cron đồng bộ cột completed đang dùng:
 *   noi_bo   = lượt của chính .net;   pool = lượt gương từ .one;   tong = noi_bo + pool;   con = daily − tong.
 *   chot_som = lượt pool đã trừ khách lúc cấp mã nhưng user .one CHƯA gõ mã (.net đã tính, .one chưa) — kèm danh sách phiên
 *              để pool đối soát lại (idempotent), phòng tín hiệu /san-sang lúc cấp mã bị rớt.
 */
function sitetop_cn_so_lieu_nguon( $camp_id, $daily, $completed = 0, $kem_sids = true ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $ngay = date( 'Y-m-d', strtotime( sitetop_current_time() ) );
    $kn   = sitetop_cn_khoang_ngay( $ngay );
    $sl   = (int) get_option( 'sitetop_cn_pool_shortlink', 0 );
    if ( $sl <= 0 ) $sl = -1;
    $r = $wpdb->get_row( $wpdb->prepare(
        "SELECT SUM((step = 'verified' OR customer_paid = 1) AND shortlink_id <> %d) AS noi_bo,
                SUM((step = 'verified' OR customer_paid = 1) AND shortlink_id = %d) AS pool,
                SUM(step = 'verified' OR customer_paid = 1) AS tong,
                SUM(customer_paid = 1 AND step <> 'verified' AND verified_at IS NULL AND shortlink_id = %d) AS chot_som
         FROM {$p}shortlink_visits WHERE campaign_id = %d AND created_at >= %s AND created_at < %s",
        $sl, $sl, $sl, (int) $camp_id, $kn[0], $kn[1] ) );
    $so = array(
        'ngay' => $ngay, 'gio' => sitetop_current_time(), 'daily' => (int) $daily,
        'noi_bo' => (int) ( $r->noi_bo ?? 0 ), 'pool' => (int) ( $r->pool ?? 0 ), 'tong' => (int) ( $r->tong ?? 0 ),
        'chot_som' => (int) ( $r->chot_som ?? 0 ), 'completed' => (int) $completed, 'sids' => array(),
    );
    if ( function_exists( 'sitetop_dc_hn_cua_camp' ) && ( $dc_hn = sitetop_dc_hn_cua_camp( (int) $camp_id, $ngay ) ) ) {   // view hôm nay admin điều chỉnh (15/11/2026): tính là nội bộ
        $so['noi_bo'] = max( 0, $so['noi_bo'] + $dc_hn ); $so['tong'] = max( 0, $so['tong'] + $dc_hn );
    }
    $so['con'] = max( 0, $so['daily'] - $so['tong'] );
    if ( $kem_sids && $so['chot_som'] > 0 ) {
        $so['sids'] = array_values( array_filter( array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT session_id FROM {$p}shortlink_visits
             WHERE campaign_id = %d AND created_at >= %s AND created_at < %s
               AND customer_paid = 1 AND step <> 'verified' AND verified_at IS NULL AND shortlink_id = %d
             ORDER BY id DESC LIMIT 500", (int) $camp_id, $kn[0], $kn[1], $sl ) ) ) ) );
    }
    return $so;
}

function sitetop_cn_rest_camps( $req ) {
    $p = sitetop_cn_xac_thuc( $req );
    if ( is_wp_error( $p ) ) return $p;
    if ( isset( $p['rieng'] ) && is_array( $p['rieng'] ) ) sitetop_cn_han_rieng_pool_luu( $p['rieng'] );   // pool khai hạn riêng từng camp (13/10/2026)
    if ( ! sitetop_cn_nguon_bat() ) return sitetop_cn_tra( array( 'ok' => true, 'bat' => false, 'camps' => array() ) );
    return sitetop_cn_tra( array( 'ok' => true, 'bat' => true, 'camps' => sitetop_cn_camps_cho_pool(), 'gio' => sitetop_current_time() ) );
}

/** Camp còn nhận lượt từ pool không (active + cho phép + đơn active). */
function sitetop_cn_camp_nhan_duoc( $camp_id ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    if ( ! sitetop_cn_co_cot_cho_phep() ) return null;
    $kc = $wpdb->get_row( $wpdb->prepare(
        "SELECT kc.id, kc.title, kc.order_id, kc.daily_traffic, kc.completed, co.daily_traffic AS order_daily_traffic
         FROM {$p}keyword_campaigns kc INNER JOIN {$p}customer_orders co ON co.id = kc.order_id
         WHERE kc.id = %d AND kc.status = 'active' AND co.status = 'active' AND kc.cho_phep_nguon = 1", (int) $camp_id ) );
    if ( $kc && sitetop_cn_la_camp_nguon( $kc ) ) return null;   // camp nhận từ bên kia — không phục vụ ngược (02/12/2026)
    return $kc;
}

/**
 * Đăng ký (hoặc đặt lại) lượt gương. Chính sách với lượt đã có:
 *   - đã verified / đã trả: 'da_xong' (không đụng);
 *   - ĐÃ CÓ MÃ: 'co_ma' (không đặt lại — khách đang cầm mã quay về trang .one, đặt lại là mã vô hiệu);
 *   - chưa có mã: đặt lại cờ như nhánh tái dùng của sitetop_create_visit_session, GIỮ created_at.
 */
function sitetop_cn_dang_ky_luot_guong( $sid, $camp_id, $ip, $ua, $referer, $rieng = null ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    if ( ! preg_match( '/^[A-Za-z0-9]{8,32}$/', (string) $sid ) ) return new WP_Error( 'sid_sai', 'Session không hợp lệ' );
    if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) return new WP_Error( 'ip_sai', 'IP không hợp lệ' );
    $camp = sitetop_cn_camp_nhan_duoc( $camp_id );
    if ( ! $camp ) return new WP_Error( 'camp_khong_nhan', 'Chiến dịch không còn nhận lượt từ pool' );
    if ( $rieng !== null ) sitetop_cn_han_rieng_pool_dat( (int) $camp->id, (int) $rieng );   // pool khai hạn riêng kèm từng phiên → nguồn biết ngay, không chờ cron
    $sl = sitetop_cn_pool_shortlink_id();
    $uid = sitetop_cn_pool_user_id();
    if ( ! $sl || ! $uid ) return new WP_Error( 'thieu_tai_khoan', 'Chưa tạo được tài khoản pool trên nguồn' );

    $cu = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
    $now = sitetop_current_time();
    if ( $cu ) {
        if ( (int) $cu->shortlink_id !== (int) $sl ) return new WP_Error( 'phien_khac', 'Session trùng với lượt nội bộ' );
        if ( $cu->step === 'verified' || (int) $cu->reward_paid === 1 || ! empty( $cu->verified_at ) ) return array( 'trang_thai' => 'da_xong' );
        if ( ! empty( $cu->verify_code ) ) return array( 'trang_thai' => 'co_ma' );
        foreach ( array( 'widget_code_ready_', 'widget_cd_', 'widget_code_', 'verify_code_', 'google_clicked_' ) as $k ) delete_transient( 'sitetop_' . $k . $sid );
        $wpdb->update( "{$p}shortlink_visits", array(
            'campaign_id' => (int) $camp->id, 'order_id' => (int) $camp->order_id,
            'step' => 'started', 'verify_code' => null, 'code_shown_at' => null,
            'from_google' => 0, 'url_matched' => 0, 'google_clicked_at' => null, 'target_visited_at' => null,
            'ip_address' => $ip,
        ), array( 'id' => (int) $cu->id ) );
        return array( 'trang_thai' => 'dat_lai' );
    }
    /* CỔNG HẠN NGÀY (12/10/2026): camp đã đủ hạn theo TỔNG hôm nay (nội bộ + pool) thì không nhận phiên mới từ pool — pool
       tạm dừng camp và giao việc khác. Trước đây nguồn nhận vô điều kiện, chỉ có cron 5 phút mới làm pool dừng. */
    $daily = (int) ( $camp->daily_traffic ?? 0 ) > 0 ? (int) $camp->daily_traffic
           : ( (int) ( $camp->order_daily_traffic ?? 0 ) > 0 ? (int) $camp->order_daily_traffic : 10 );
    $so = sitetop_cn_so_lieu_nguon( (int) $camp->id, $daily, (int) ( $camp->completed ?? 0 ), false );
    if ( $so['tong'] >= $daily ) return new WP_Error( 'het_han_muc', 'Chiến dịch đã đủ hạn mức hôm nay' );
    /* Hạn riêng bên .one (13/10/2026 chiều): trần thêm cho phần pool — pool đã làm đủ thì thôi, dù .net còn. */
    $han_rieng = sitetop_cn_han_rieng_pool_cua( (int) $camp->id );
    if ( $han_rieng > 0 && $so['pool'] >= $han_rieng ) return new WP_Error( 'het_han_muc', 'Đã đủ hạn riêng của .one hôm nay' );
    $ok = $wpdb->insert( "{$p}shortlink_visits", array(
        'shortlink_id' => $sl, 'campaign_id' => (int) $camp->id, 'order_id' => (int) $camp->order_id,
        'user_id' => $uid, 'session_id' => $sid,
        'ip_address' => $ip, 'original_ip' => $ip,
        'user_agent' => mb_substr( (string) $ua, 0, 500 ),
        'referer' => 'pool:' . mb_substr( (string) $referer, 0, 200 ),
        'step' => 'started', 'created_at' => $now,
    ) );
    if ( ! $ok ) return new WP_Error( 'db', 'Không ghi được lượt gương' );
    if ( function_exists( 'sitetop_ghi_vet' ) ) sitetop_ghi_vet( $sid, 'tu_pool', sitetop_cn_doi_tac_host() );
    return array( 'trang_thai' => 'moi' );
}

function sitetop_cn_rest_phien( $req ) {
    $p = sitetop_cn_xac_thuc( $req );
    if ( is_wp_error( $p ) ) return $p;
    if ( ! sitetop_cn_nguon_bat() ) return sitetop_cn_tra( array( 'ok' => false, 'ma_loi' => 'tat', 'thong_bao' => 'Nguồn đang tắt cầu nối' ) );
    $r = sitetop_cn_dang_ky_luot_guong(
        sanitize_text_field( $p['sid'] ?? '' ), (int) ( $p['camp_id'] ?? 0 ),
        sanitize_text_field( $p['ip'] ?? '' ), (string) ( $p['ua'] ?? '' ), (string) ( $p['referer'] ?? '' ),
        array_key_exists( 'rieng', $p ) ? (int) $p['rieng'] : null );
    if ( is_wp_error( $r ) ) return sitetop_cn_tra( array( 'ok' => false, 'ma_loi' => $r->get_error_code(), 'thong_bao' => $r->get_error_message() ) );
    return sitetop_cn_tra( array( 'ok' => true ) + $r );
}

/** Pool hỏi: phiên này đã có mã chưa / xong chưa. KHÔNG trả mã. */
function sitetop_cn_rest_trang_thai( $req ) {
    $p = sitetop_cn_xac_thuc( $req );
    if ( is_wp_error( $p ) ) return $p;
    global $wpdb; $pre = $wpdb->prefix . SITETOP_PREFIX;
    $sid = sanitize_text_field( $p['sid'] ?? '' );
    $v = $wpdb->get_row( $wpdb->prepare( "SELECT shortlink_id, step, verify_code, verified_at, customer_paid FROM {$pre}shortlink_visits WHERE session_id = %s", $sid ) );
    if ( ! $v || ! sitetop_cn_la_luot_pool( $v ) ) return sitetop_cn_tra( array( 'ok' => false, 'ma_loi' => 'khong_co_phien' ) );
    return sitetop_cn_tra( array(
        'ok' => true, 'step' => $v->step,
        'co_ma' => ! empty( $v->verify_code ),
        'xong' => ( $v->step === 'verified' || ! empty( $v->verified_at ) ),
        'customer_paid' => (int) $v->customer_paid,
    ) );
}

/**
 * Pool gửi mã khách gõ → chạy NGUYÊN sitetop_verify_and_pay của .net (trừ tiền khách .net, cộng view,
 * không trả thưởng tài khoản pool — xem nhánh sitetop_cn_la_luot_pool trong hàm đó).
 * Idempotent: lần hai với CÙNG mã đúng → 'da_xong_truoc' (ok) để pool chạy tiếp phần trả thưởng của nó.
 */
function sitetop_cn_xac_minh_luot_guong( $sid, $code ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $v = $wpdb->get_row( $wpdb->prepare( "SELECT id, shortlink_id, verify_code, step, verified_at FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
    if ( ! $v ) return array( 'ok' => false, 'ma_loi' => 'khong_co_phien', 'thong_bao' => 'Không tìm thấy phiên bên nguồn' );
    if ( ! sitetop_cn_la_luot_pool( $v ) ) return array( 'ok' => false, 'ma_loi' => 'khong_phai_pool', 'thong_bao' => 'Phiên không thuộc pool' );
    /* ĐÃ CHỐT TỪ TRƯỚC (pool gọi lại vì mất phản hồi/timeout): lượt pool không trả thưởng nên reward_paid = 0 và
       sitetop_verify_and_pay không rơi vào 'already_used' mà rơi vào 'code_not_ready' (transient đã xoá lúc chốt) —
       đo e2e local 07/10. Chốt ở đây: đã verified + ĐÚNG mã → ok, để pool chạy tiếp phần thưởng của nó (pool tự chống
       trả hai lần); sai mã → từ chối. KHÔNG gọi lại verify_and_pay nên khách .net không bị đụng lần hai. */
    if ( $v->step === 'verified' || ! empty( $v->verified_at ) ) {
        if ( ! empty( $v->verify_code ) && 0 === strcasecmp( (string) $v->verify_code, (string) $code ) ) {
            return array( 'ok' => true, 'trang_thai' => 'da_xong_truoc' );
        }
        return array( 'ok' => false, 'ma_loi' => 'wrong_code', 'thong_bao' => 'Mã xác minh không đúng' );
    }
    if ( ! function_exists( 'sitetop_verify_and_pay' ) ) return array( 'ok' => false, 'ma_loi' => 'thieu_ham', 'thong_bao' => 'Nguồn thiếu hàm xác minh' );
    $r = sitetop_verify_and_pay( $sid, $code );
    if ( is_wp_error( $r ) ) {
        if ( $r->get_error_code() === 'already_used' && ! empty( $v->verify_code ) && 0 === strcasecmp( (string) $v->verify_code, (string) $code ) ) {
            return array( 'ok' => true, 'trang_thai' => 'da_xong_truoc' );
        }
        return array( 'ok' => false, 'ma_loi' => $r->get_error_code(), 'thong_bao' => $r->get_error_message(), 'du_lieu' => $r->get_error_data() );
    }
    $sau = $wpdb->get_row( $wpdb->prepare( "SELECT step, customer_paid, completion_time FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
    return array(
        'ok' => true, 'trang_thai' => 'verified',
        'step' => $sau ? $sau->step : '', 'customer_paid' => $sau ? (int) $sau->customer_paid : 0,
        'completion_time' => $sau ? (int) $sau->completion_time : 0,
    );
}

function sitetop_cn_rest_xac_minh( $req ) {
    $p = sitetop_cn_xac_thuc( $req );
    if ( is_wp_error( $p ) ) return $p;
    $sid  = sanitize_text_field( $p['sid'] ?? '' );
    $code = sanitize_text_field( $p['code'] ?? '' );
    if ( $sid === '' || $code === '' ) return sitetop_cn_tra( array( 'ok' => false, 'ma_loi' => 'thieu', 'thong_bao' => 'Thiếu phiên hoặc mã' ) );
    return sitetop_cn_tra( sitetop_cn_xac_minh_luot_guong( $sid, $code ) );
}

/**
 * Nguồn: camp đổi trạng thái hoặc cờ "cho phép nhận nguồn" → báo pool đồng bộ NGAY (chủ site 08/10/2026: "tối ưu nhanh
 * hơn" — trước đó pool chỉ kéo theo cron 5 phút). Chạy ở shutdown sau khi đã trả lời admin/khách; gộp: một request chỉ
 * báo một lần, và tối đa một lần mỗi 3 giây (vòng auto-pause gọi dồn). Cron 5 phút của pool vẫn là lưới an toàn.
 */
function sitetop_cn_nguon_bao_doi( $ly_do = '' ) {
    if ( ! sitetop_cn_la_nguon() || sitetop_cn_secret() === '' || ! sitetop_cn_nguon_bat() ) return false;
    /* Hai chiều (02/12/2026): đang đồng bộ camp NHẬN từ bên kia thì việc cập nhật camp gương không được báo ngược —
       nếu không: A đồng bộ → sửa camp gương → báo B → B đồng bộ → sửa camp gương → báo A … lặp mãi. */
    if ( ! empty( $GLOBALS['sitetop_cn_dang_dong_bo'] ) ) return false;
    static $da_xep = false;
    if ( $da_xep ) return true;
    if ( get_transient( 'sitetop_cn_bao_doi' ) ) return false;
    set_transient( 'sitetop_cn_bao_doi', 1, 3 );
    $da_xep = true;
    sitetop_cn_hau_ky( function () use ( $ly_do ) {
        $r = sitetop_cn_goi( 'dong-bo', array( 'ly_do' => (string) $ly_do ), true, 10 );
        if ( is_wp_error( $r ) ) sitetop_cn_log( 'Báo pool đồng bộ (' . $ly_do . ') thất bại: ' . $r->get_error_message() );
    } );
    return true;
}

/** Nguồn vừa cấp mã cho lượt gương → báo pool (sau khi đã trả lời widget, không kéo dài request). */
function sitetop_cn_bao_pool_co_ma( $sid ) {
    if ( ! sitetop_cn_la_nguon() ) return;
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $v = $wpdb->get_row( $wpdb->prepare( "SELECT shortlink_id FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
    if ( ! $v || ! sitetop_cn_la_luot_pool( $v ) ) return;
    sitetop_cn_hau_ky( function () use ( $sid, $p ) {
        global $wpdb;
        /* Đọc LÚC GỬI (shutdown): chốt sớm của sitetop_get_widget_code đã chạy sau khi xếp việc này — customer_paid = 1 nghĩa
           là .net đã trừ khách + tính view ngay; pool phải gương y vậy (12/10/2026), nếu không hai bên lệch đúng những lượt này. */
        $cs = (int) $wpdb->get_var( $wpdb->prepare( "SELECT customer_paid FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
        $r = sitetop_cn_goi( 'san-sang', array( 'sid' => $sid, 'chot_som' => $cs ), true, 3 );
        if ( is_wp_error( $r ) ) sitetop_cn_log( 'Báo pool có mã thất bại (' . $sid . '): ' . $r->get_error_message() );
    } );
}

/* ============================================================
   POOL (.one): tài khoản liên kết, đồng bộ camp, lượt gương, xác minh qua nguồn
   ============================================================ */

/** Tiền tố tiêu đề đánh dấu camp .net (cùng quy ước '[host#ref]' của cầu nối cũ → sitetop_is_bridge_campaign nhận ra). */
function sitetop_cn_tien_to() { return '[' . sitetop_cn_doi_tac_host() . '#'; }

function sitetop_cn_map() { $m = get_option( 'sitetop_cn_map', array() ); return is_array( $m ) ? $m : array(); }
function sitetop_cn_map_set( $m ) { update_option( 'sitetop_cn_map', $m, false ); }

/** Camp (object hoặc id) có phải camp .net không. */
function sitetop_cn_la_camp_nguon( $camp ) {
    if ( ! sitetop_cn_la_pool() ) return false;
    $id = is_object( $camp ) ? (int) ( $camp->id ?? 0 ) : (int) $camp;
    if ( $id > 0 && in_array( $id, array_map( 'intval', sitetop_cn_map() ), true ) ) return true;
    if ( is_object( $camp ) && isset( $camp->title ) && 0 === strpos( (string) $camp->title, sitetop_cn_tien_to() ) ) return true;
    return false;
}

/** Tài khoản khách hàng liên kết "nguon_sitetop_net" — mọi camp .net trên .one thuộc tài khoản này. */
function sitetop_cn_fed_customer_id() {
    $id = (int) get_option( 'sitetop_cn_fed_customer', 0 );
    if ( $id > 0 && get_userdata( $id ) ) return $id;
    $ten = 'nguon_' . sitetop_cn_host_slug();   // .one: nguon_sitetop_net · .net: nguon_sitetop_one
    $u = get_user_by( 'login', $ten );
    if ( $u ) {
        $id = (int) $u->ID;
    } else {
        add_filter( 'pre_wp_mail', '__return_false', 99 );
        $id = wp_insert_user( array(
            'user_login'   => $ten,
            'user_pass'    => wp_generate_password( 40, true, true ),
            'user_email'   => str_replace( '_', '-', $ten ) . '@' . sitetop_cn_self_host(),
            'display_name' => 'Nguồn ' . sitetop_cn_doi_tac_host(),
            'role'         => 'customer',
        ) );
        remove_filter( 'pre_wp_mail', '__return_false', 99 );
        if ( is_wp_error( $id ) ) { sitetop_cn_log( 'Không tạo được tài khoản liên kết: ' . $id->get_error_message() ); return 0; }
        $id = (int) $id;
    }
    update_user_meta( $id, 'sitetop_cn_fed', 1 );
    update_option( 'sitetop_cn_fed_customer', $id, false );
    if ( function_exists( 'sitetop_sync_customer_balance' ) ) sitetop_sync_customer_balance( $id ); // phải có dòng customer_balance thì phân phối mới thấy camp
    return $id;
}

/** Làm sạch kiểu nút nguồn gửi sang: 4 khoá đúng tên page-unlock.php đang đọc (text/color/tcolor/icon). */
function sitetop_cn_lam_sach_kieu_nut( $w ) {
    $mau = function ( $v ) { $v = trim( (string) $v ); return preg_match( '/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $v ) ? $v : ''; };
    return array(
        'text'   => mb_substr( sanitize_text_field( $w['text'] ?? '' ), 0, 30 ),
        'color'  => $mau( $w['color'] ?? '' ),
        'tcolor' => $mau( $w['tcolor'] ?? '' ),
        'icon'   => esc_url_raw( (string) ( $w['icon'] ?? '' ) ),
    );
}

/**
 * Lưu kiểu nút của nguồn theo camp pool vào option `ttplb_widget_style[cid]` — ĐÚNG chỗ page-unlock.php đang đọc cho
 * camp cầu nối (nhận diện qua tiền tố tiêu đề "[host#ref]"), nên bước "click vào nút" tự vẽ nút .net mà không sửa trang.
 */
function sitetop_cn_luu_kieu_nut( $theo_cid ) {
    $all = get_option( 'ttplb_widget_style', array() );
    if ( ! is_array( $all ) ) $all = array();
    foreach ( $theo_cid as $cid => $w ) $all[ (int) $cid ] = $w;
    update_option( 'ttplb_widget_style', $all, false );
}

/** Tạm dừng NGAY mọi camp .net đang active trên .one (công tắc OFF / nguồn không còn gửi). */
function sitetop_cn_tam_dung_tat_ca( $ly_do = 'tat' ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $ids = array_map( 'intval', array_values( sitetop_cn_map() ) );
    if ( empty( $ids ) ) return 0;
    $in = implode( ',', $ids );
    $n = $wpdb->query( "UPDATE {$p}keyword_campaigns SET status = 'paused', updated_at = '" . esc_sql( sitetop_current_time() ) . "' WHERE id IN ({$in}) AND status = 'active'" );
    delete_transient( 'sitetop_eligible_campaigns' );
    if ( $n ) sitetop_cn_log( "Tạm dừng {$n} camp .net ({$ly_do})" );
    return (int) $n;
}

/** Trường cập nhật từ camp nguồn → camp pool (qua sitetop_update_campaign, chỉ cột trong danh sách cho phép). */
function sitetop_cn_truong_cap_nhat( $c ) {
    $d = array(
        'title'                  => sitetop_cn_tien_to() . (int) $c['id'] . '] ' . sanitize_text_field( $c['title'] ?? '' ),
        'keyword'                => sanitize_text_field( $c['keyword'] ?? '' ),
        'target_url'             => esc_url_raw( $c['target_url'] ?? '' ),
        'traffic_type'           => in_array( $c['traffic_type'] ?? '', array( '1step', '2step', 'nocode' ), true ) ? $c['traffic_type'] : '1step',
        'price_per_view'         => (float) ( $c['price_per_view'] ?? 0 ),
        'quantity'               => max( 1, (int) ( $c['quantity'] ?? 0 ) ),
        'daily_traffic'          => max( 1, (int) ( $c['daily_traffic'] ?? 1 ) ),
        'onsite_time'            => max( 10, (int) ( $c['onsite_time'] ?? 70 ) ),
        'countdown_seconds'      => max( 5, (int) ( $c['countdown_seconds'] ?? 30 ) ),
        'fixed_code'             => sanitize_text_field( $c['fixed_code'] ?? '' ),
        'screenshot_desktop_url' => esc_url_raw( $c['screenshot_desktop_url'] ?? '' ),
        'screenshot_mobile_url'  => esc_url_raw( $c['screenshot_mobile_url'] ?? '' ),
        'nocode_screenshot_url'  => esc_url_raw( $c['nocode_screenshot_url'] ?? '' ),
        'step2_image_url'        => esc_url_raw( $c['step2_image_url'] ?? '' ),
        'step2_target_url'       => esc_url_raw( $c['step2_target_url'] ?? '' ),
        'kw_bat_go_tay'          => (int) ! empty( $c['kw_bat_go_tay'] ),
        'serp_page'              => max( 1, min( 10, (int) ( $c['serp_page'] ?? 1 ) ) ),
        'status'                 => 'active',
    );
    if ( ! empty( $c['destination_urls'] ) ) $d['destination_urls'] = (string) $c['destination_urls'];
    if ( get_option( 'sitetop_migration_khong_doi_cd_v1' ) ) $d['khong_doi_cd'] = (int) ! empty( $c['khong_doi_cd'] );
    return $d;
}

/**
 * Đồng bộ camp từ nguồn. Gọi từ cron 5 phút, lúc bật công tắc, nút "Đồng bộ ngay".
 * Trả mảng thống kê hoặc WP_Error.
 */
function sitetop_cn_dong_bo( $ly_do = 'cron' ) {
    if ( ! sitetop_cn_la_pool() ) return new WP_Error( 'vai_tro', 'Không phải pool' );
    if ( ! sitetop_cn_nhan() ) {
        $n = sitetop_cn_tam_dung_tat_ca( 'cong_tac_off' );
        update_option( 'sitetop_cn_lan_cuoi', array( 'gio' => sitetop_current_time(), 'ly_do' => $ly_do, 'ket_qua' => 'off', 'tam_dung' => $n ), false );
        return array( 'off' => true, 'tam_dung' => $n );
    }
    $fed = sitetop_cn_fed_customer_id();
    if ( ! $fed ) return new WP_Error( 'fed', 'Chưa tạo được tài khoản liên kết' );
    $GLOBALS['sitetop_cn_dang_dong_bo'] = true;   // chặn báo ngược trong lúc sửa camp gương (hai chiều)
    try {
        return sitetop_cn_dong_bo_chay( $fed, $ly_do );
    } finally {
        $GLOBALS['sitetop_cn_dang_dong_bo'] = false;
    }
}

function sitetop_cn_dong_bo_chay( $fed, $ly_do ) {

    $r = sitetop_cn_goi( 'camps', array( 'tu' => sitetop_cn_self_host(), 'rieng' => sitetop_cn_han_rieng_theo_nguon() ), true, 8 );   // kèm bảng hạn riêng (13/10/2026)
    if ( is_wp_error( $r ) ) {
        sitetop_cn_log( 'Đồng bộ lỗi (' . $ly_do . '): ' . $r->get_error_message() );
        update_option( 'sitetop_cn_lan_cuoi', array( 'gio' => sitetop_current_time(), 'ly_do' => $ly_do, 'ket_qua' => 'loi', 'loi' => $r->get_error_message() ), false );
        return $r;
    }
    $camps = is_array( $r['camps'] ?? null ) ? $r['camps'] : array();
    if ( empty( $r['bat'] ) ) $camps = array();   // nguồn tắt cầu nối → coi như không còn camp nào

    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $map = sitetop_cn_map();
    $fed_user = get_userdata( $fed );
    $tao = $sua = $loi = 0; $con = array(); $kieu_nut = array(); $so_lieu_moi = array();
    add_filter( 'pre_wp_mail', '__return_false', 99 );   // không gửi email "camp mới" cho từng camp đồng bộ
    foreach ( $camps as $c ) {
        $nid = (int) ( $c['id'] ?? 0 );
        if ( $nid <= 0 ) continue;
        $cid = isset( $map[ $nid ] ) ? (int) $map[ $nid ] : 0;
        if ( $cid && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}keyword_campaigns WHERE id = %d", $cid ) ) ) $cid = 0;
        if ( ! $cid ) {
            // Tìm lại theo tiền tố tiêu đề (map mất) trước khi tạo mới — chống tạo trùng.
            $cid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}keyword_campaigns WHERE title LIKE %s ORDER BY id DESC LIMIT 1",
                $wpdb->esc_like( sitetop_cn_tien_to() . $nid . ']' ) . '%' ) );
        }
        $truong = sitetop_cn_truong_cap_nhat( $c );
        if ( ! $cid ) {
            $moi = sitetop_create_keyword_campaign( array(
                'customer_id'       => $fed,
                'customer_username' => $fed_user ? $fed_user->user_login : 'nguon_' . sitetop_cn_host_slug(),
                'title'             => $truong['title'],
                'keyword'           => $truong['keyword'],
                'target_url'        => $truong['target_url'],
                'target_title'      => sanitize_text_field( $c['target_title'] ?? '' ),
                'target_description'=> sanitize_textarea_field( $c['target_description'] ?? '' ),
                'task_type'         => ( $c['campaign_type'] ?? '' ) === 'traffic_direct' ? 'traffic_direct' : 'keyword_search',
                'traffic_type'      => $truong['traffic_type'] ?? '1step',
                'quantity'          => $truong['quantity'],
                'daily_traffic'     => $truong['daily_traffic'],
                'onsite_time'       => $truong['onsite_time'],
                'countdown_seconds' => $truong['countdown_seconds'],
                'fixed_code'        => $truong['fixed_code'],
                'price_per_view'    => $truong['price_per_view'],   // KH (liên kết) trả = giá nguồn; user nhận = chuẩn .one (hàm tạo tự tính)
            ) );
            if ( is_wp_error( $moi ) || ! $moi ) { $loi++; sitetop_cn_log( 'Tạo camp #' . $nid . ' lỗi: ' . ( is_wp_error( $moi ) ? $moi->get_error_message() : 'db' ) ); continue; }
            $cid = (int) $moi; $tao++;
        } else {
            $sua++;
        }
        $map[ $nid ] = $cid;
        $truong['daily_traffic'] = sitetop_cn_han_hieu_luc( $cid, $truong['daily_traffic'] );   // hạn riêng của pool (13/10/2026)
        sitetop_update_campaign( $cid, $truong );
        $con[] = $cid;
        if ( isset( $c['widget'] ) && is_array( $c['widget'] ) ) $kieu_nut[ $cid ] = sitetop_cn_lam_sach_kieu_nut( $c['widget'] );
        if ( isset( $c['so_lieu'] ) && is_array( $c['so_lieu'] ) ) $so_lieu_moi[ $cid ] = $c['so_lieu'];   // số liệu chuẩn của nguồn (12/10/2026)
    }
    if ( ! empty( $so_lieu_moi ) ) sitetop_cn_so_lieu_luu( $so_lieu_moi );
    remove_filter( 'pre_wp_mail', '__return_false', 99 );
    sitetop_cn_map_set( $map );
    if ( ! empty( $kieu_nut ) ) sitetop_cn_luu_kieu_nut( $kieu_nut );

    // Camp .net không còn trong danh sách (nguồn dừng/hết tiền/hết hạn mức/bỏ cho phép) → tạm dừng ngay.
    $dung = 0;
    $cu = array_diff( array_map( 'intval', array_values( $map ) ), $con );
    if ( ! empty( $cu ) ) {
        $in = implode( ',', $cu );
        $dung = (int) $wpdb->query( "UPDATE {$p}keyword_campaigns SET status = 'paused', updated_at = '" . esc_sql( sitetop_current_time() ) . "' WHERE id IN ({$in}) AND status = 'active'" );
    }
    delete_transient( 'sitetop_eligible_campaigns' );
    $kq = array( 'gio' => sitetop_current_time(), 'ly_do' => $ly_do, 'ket_qua' => 'ok', 'so_camp' => count( $con ), 'tao' => $tao, 'sua' => $sua, 'tam_dung' => $dung, 'loi' => $loi );
    update_option( 'sitetop_cn_lan_cuoi', $kq, false );
    sitetop_cn_log( "Đồng bộ ({$ly_do}): {$tao} tạo, {$sua} cập nhật, {$dung} tạm dừng, {$loi} lỗi" );
    return $kq;
}
add_action( 'sitetop_5min_cron', function () {
    if ( sitetop_cn_secret() === '' ) return;
    if ( ! sitetop_cn_nhan() && empty( sitetop_cn_map() ) ) return;   // chiều nhận chưa từng bật — khỏi chạy (hai chiều 02/12/2026)
    sitetop_cn_dong_bo( 'cron' );
} );

/**
 * Lượt mới trên .one vừa được gán camp. Camp .net → đăng ký lượt gương bên nguồn.
 * Nguồn từ chối/không liên lạc được → đổi sang camp khác (tránh khách kẹt vì widget .net không có phiên).
 * Trả camp cuối cùng (có thể đã đổi) hoặc null (không còn camp nào).
 */
function sitetop_cn_gan_camp_pool( $campaign, $session_id, $ip, $shortlink ) {
    if ( ! $campaign || ! sitetop_cn_la_pool() || ! sitetop_cn_la_camp_nguon( $campaign ) ) return $campaign;
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $thu = 0;
    while ( $campaign && $thu < 2 ) {
        $thu++;
        $ok = false; $r = null;
        if ( sitetop_cn_nhan() ) {
            $nid = array_search( (int) $campaign->id, array_map( 'intval', sitetop_cn_map() ), true );
            if ( $nid !== false ) {
                $r = sitetop_cn_goi( 'phien', array(
                    'sid' => $session_id, 'camp_id' => (int) $nid, 'ip' => $ip, 'rieng' => sitetop_cn_han_rieng_cua( (int) $campaign->id ),
                    'ua' => (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'referer' => (string) ( $_SERVER['HTTP_REFERER'] ?? '' ),
                ), true, 4 );
                $ok = ! is_wp_error( $r ) && ! empty( $r['ok'] );
                if ( ! $ok ) sitetop_cn_log( 'Đăng ký phiên #' . $nid . ' thất bại: ' . ( is_wp_error( $r ) ? $r->get_error_message() : ( $r['thong_bao'] ?? $r['ma_loi'] ?? '?' ) ) );
            }
        }
        if ( $ok ) return $campaign;
        // Camp .net này không dùng được lúc này → tạm dừng nó tại pool nếu nguồn báo không nhận nữa, rồi chọn camp khác.
        if ( isset( $r ) && ! is_wp_error( $r ) && in_array( $r['ma_loi'] ?? '', array( 'camp_khong_nhan', 'tat', 'het_han_muc' ), true ) ) {
            $wpdb->update( "{$p}keyword_campaigns", array( 'status' => 'paused' ), array( 'id' => (int) $campaign->id, 'status' => 'active' ) );
            delete_transient( 'sitetop_eligible_campaigns' );
        }
        $khac = function_exists( 'sitetop_get_random_active_campaign' ) ? sitetop_get_random_active_campaign( $ip, (int) $campaign->id ) : null;
        if ( ! $khac ) return null;
        $wpdb->update( "{$p}shortlink_visits", array( 'campaign_id' => (int) $khac->id, 'order_id' => (int) ( $khac->order_id ?? 0 ) ), array( 'session_id' => $session_id ) );
        $campaign = $khac;
        if ( ! sitetop_cn_la_camp_nguon( $campaign ) ) return $campaign;   // camp nội bộ: xong
    }
    return null;
}

/** Nguồn báo "phiên này đã có mã" → bật cờ sẵn sàng cho trang nhiệm vụ .one (mã KHÔNG đi qua đây). */
function sitetop_cn_danh_dau_co_ma( $sid ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $v = $wpdb->get_row( $wpdb->prepare( "SELECT id, campaign_id, step, code_shown_at FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
    if ( ! $v || ! sitetop_cn_la_camp_nguon( (int) $v->campaign_id ) ) return false;
    $expiry = max( 60, (int) sitetop_get_option( 'verify_code_expiry', 600 ) );
    set_transient( 'sitetop_widget_code_ready_' . $sid, 1, $expiry );
    set_transient( 'sitetop_cn_ma_' . $sid, 1, $expiry );   // marker "mã do nguồn cấp" — miễn cổng captcha widget (pool có captcha riêng ở trang nhiệm vụ)
    if ( $v->step !== 'verified' && empty( $v->code_shown_at ) ) {
        $wpdb->update( "{$p}shortlink_visits", array( 'step' => 'code_shown', 'code_shown_at' => sitetop_current_time() ), array( 'id' => (int) $v->id ) );
    }
    return true;
}

/** Nguồn báo "camp vừa đổi" → pool đồng bộ ngay (cùng hàm với cron / nút Đồng bộ ngay). */
function sitetop_cn_rest_dong_bo( $req ) {
    $p = sitetop_cn_xac_thuc( $req );
    if ( is_wp_error( $p ) ) return $p;
    $r = sitetop_cn_dong_bo( 'nguon_bao:' . sanitize_key( (string) ( $p['ly_do'] ?? '' ) ) );
    if ( is_wp_error( $r ) ) return sitetop_cn_tra( array( 'ok' => false, 'ma_loi' => $r->get_error_code(), 'thong_bao' => $r->get_error_message() ) );
    return sitetop_cn_tra( array( 'ok' => true ) + (array) $r );
}

function sitetop_cn_rest_san_sang( $req ) {
    $p = sitetop_cn_xac_thuc( $req );
    if ( is_wp_error( $p ) ) return $p;
    $sid = sanitize_text_field( $p['sid'] ?? '' );
    if ( ! preg_match( '/^[A-Za-z0-9]{8,32}$/', $sid ) ) return sitetop_cn_tra( array( 'ok' => false, 'ma_loi' => 'sid_sai' ) );
    $ok = (bool) sitetop_cn_danh_dau_co_ma( $sid );
    $cs = ( $ok && ! empty( $p['chot_som'] ) ) ? sitetop_cn_chot_som_guong( $sid ) : '';   // nguồn đã trừ khách lúc cấp mã → gương
    return sitetop_cn_tra( array( 'ok' => $ok, 'chot_som' => $cs ) );
}

/** Trang nhiệm vụ .one hỏi "mã sẵn sàng chưa" mà cờ chưa có → hỏi nguồn, tối đa 1 lần / 6 giây / phiên. */
function sitetop_cn_hoi_co_ma( $sid ) {
    if ( ! sitetop_cn_la_pool() || ! preg_match( '/^[A-Za-z0-9]{8,32}$/', (string) $sid ) ) return;
    if ( get_transient( 'sitetop_widget_code_ready_' . $sid ) ) return;
    if ( get_transient( 'sitetop_cn_hoi_' . $sid ) ) return;
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $cid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT campaign_id FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
    if ( ! $cid || ! sitetop_cn_la_camp_nguon( $cid ) ) return;
    set_transient( 'sitetop_cn_hoi_' . $sid, 1, 6 );
    $r = sitetop_cn_goi( 'trang-thai', array( 'sid' => $sid ), true, 3 );
    if ( ! is_wp_error( $r ) && ! empty( $r['ok'] ) && ! empty( $r['co_ma'] ) ) {
        sitetop_cn_danh_dau_co_ma( $sid );
        if ( ! empty( $r['customer_paid'] ) ) sitetop_cn_chot_som_guong( $sid );   // nguồn đã trừ khách → gương (12/10/2026)
    }
}

/**
 * Chạy trong sitetop_verify_and_pay (pool), NGAY SAU sitetop_bridge_rescue_code và TRƯỚC mọi chốt mã.
 * Camp .net: hỏi nguồn xác minh mã. Nguồn gật → ghi mã + cờ vào lượt .one (như rescue), arm transient,
 * rồi để luồng .one chạy tiếp y nguyên (trả thưởng theo luật .one). Nguồn lắc → trả đúng lỗi của nguồn.
 * Trả null khi không phải việc của mình (camp nội bộ / không phải pool).
 */
function sitetop_cn_truoc_xac_minh( $visit, $session_id, $code ) {
    if ( ! sitetop_cn_la_pool() || ! is_object( $visit ) ) return null;
    if ( ! sitetop_cn_la_camp_nguon( (object) array( 'id' => (int) ( $visit->campaign_id ?? 0 ), 'title' => (string) ( $visit->camp_title ?? '' ) ) ) ) return null;
    $code = trim( (string) $code );
    if ( $code === '' ) return new WP_Error( 'wrong_code', 'Mã xác minh không đúng' );

    $r = sitetop_cn_goi( 'xac-minh', array( 'sid' => $session_id, 'code' => $code ), true, 8 );
    if ( is_wp_error( $r ) ) {
        sitetop_cn_log( 'Xác minh qua nguồn lỗi (' . $session_id . '): ' . $r->get_error_message() );
        return new WP_Error( 'cn_loi', 'Chưa liên lạc được với hệ thống cấp mã, vui lòng thử lại sau vài giây.' );
    }
    if ( empty( $r['ok'] ) ) {
        $ma = (string) ( $r['ma_loi'] ?? 'wrong_code' );
        $tb = (string) ( $r['thong_bao'] ?? 'Mã xác minh không đúng' );
        return new WP_Error( $ma !== '' ? $ma : 'wrong_code', $tb, $r['du_lieu'] ?? null );
    }

    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $now = sitetop_current_time();
    $cap = array( 'verify_code' => $code, 'from_google' => 1, 'url_matched' => 1 );
    if ( $visit->step !== 'verified' ) $cap['step'] = 'code_shown';
    if ( empty( $visit->code_shown_at ) ) $cap['code_shown_at'] = $now;
    $wpdb->update( "{$p}shortlink_visits", $cap, array( 'session_id' => $session_id ) );

    $expiry = max( 60, (int) sitetop_get_option( 'verify_code_expiry', 600 ) );
    set_transient( 'sitetop_widget_code_ready_' . $session_id, 1, $expiry );
    set_transient( 'sitetop_verify_code_' . $session_id, $code, $expiry );
    set_transient( 'sitetop_cn_ma_' . $session_id, 1, $expiry );

    $visit->verify_code = $code;
    $visit->from_google = 1;
    $visit->url_matched = 1;
    if ( $visit->step !== 'verified' ) $visit->step = 'code_shown';
    if ( empty( $visit->code_shown_at ) ) $visit->code_shown_at = $now;
    if ( function_exists( 'sitetop_ghi_vet' ) ) sitetop_ghi_vet( $session_id, 'nguon_gat', (string) ( $r['trang_thai'] ?? '' ) );
    return true;
}

/* ============================================================
   POOL — SỐ LIỆU CHUẨN CỦA NGUỒN + GƯƠNG "CHỐT SỚM" (12/10/2026, chủ site: "đồng bộ số liệu camp giữa .one và .net")
   Đo 12/10 (camp .net #584 ↔ .one #60): .one hiện 297/448, .net 360/500. Lệch vì (1) hai cách nhìn khác nhau — .one chỉ
   đếm phần mình trên hạn mức riêng, .net đếm tổng trên hạn mức gốc; (2) 11 lượt .net đã "chốt sớm" (trừ khách lúc cấp mã)
   nhưng user .one chưa gõ mã nên .one chưa tính. Nay: pool lưu số liệu chuẩn từ nguồn mỗi lần đồng bộ, hiển thị đúng
   tổng/hạn của nguồn, và gương chốt sớm cho lượt gương (trừ KH liên kết + tính view) đúng lúc nguồn trừ khách thật.
   ============================================================ */
function sitetop_cn_so_lieu() { $s = get_option( 'sitetop_cn_so_lieu', array() ); return is_array( $s ) ? $s : array(); }

/** Lưu số liệu nguồn theo id camp pool, kèm mốc completed của chính pool lúc đó (để cộng phần làm thêm sau đó). */
function sitetop_cn_so_lieu_luu( $theo_cid ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $cu = sitetop_cn_so_lieu();
    foreach ( (array) $theo_cid as $cid => $so ) {
        $cid = (int) $cid;
        if ( $cid <= 0 || ! is_array( $so ) ) continue;
        /* Đối soát TRƯỚC khi chụp mốc completed của pool: nguồn đã trừ khách cho các phiên này mà pool chưa tính (tín hiệu lúc
           cấp mã bị rớt) → gương lại (idempotent). Các phiên đó ĐÃ nằm trong completed của nguồn, nên phải chụp mốc sau khi
           gương xong — chụp trước là hiển thị cộng chúng thêm lần nữa tới lần đồng bộ kế (đo production 12/10: 389 vs 378). */
        $sids = array_values( array_filter( array_map( 'strval', (array) ( $so['sids'] ?? array() ) ), function ( $x ) { return (bool) preg_match( '/^[A-Za-z0-9]{8,32}$/', $x ); } ) );
        if ( $sids ) {
            $in = "'" . implode( "','", array_map( 'esc_sql', $sids ) ) . "'";
            $chua = (array) $wpdb->get_col( "SELECT session_id FROM {$p}shortlink_visits WHERE campaign_id = {$cid} AND session_id IN ({$in}) AND customer_paid = 0 AND step <> 'verified' AND verified_at IS NULL" );
            foreach ( $chua as $sid ) sitetop_cn_chot_som_guong( $sid );
        }
        $cu[ $cid ] = array(
            'ngay' => (string) ( $so['ngay'] ?? '' ), 'gio' => (string) ( $so['gio'] ?? '' ),
            'daily' => (int) ( $so['daily'] ?? 0 ), 'noi_bo' => (int) ( $so['noi_bo'] ?? 0 ), 'pool' => (int) ( $so['pool'] ?? 0 ),
            'tong' => (int) ( $so['tong'] ?? 0 ), 'chot_som' => (int) ( $so['chot_som'] ?? 0 ), 'completed' => (int) ( $so['completed'] ?? 0 ),
            'pool_completed' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT completed FROM {$p}keyword_campaigns WHERE id = %d", $cid ) ),
        );
    }
    update_option( 'sitetop_cn_so_lieu', $cu, false );
}

/**
 * Số hiển thị cho camp gương (tab Chiến dịch, trang khách liên kết): đúng số của NGUỒN.
 *   hom_nay   = nội bộ nguồn (lúc đồng bộ gần nhất; sang ngày mới mà chưa đồng bộ thì 0) + pool tự đếm hôm nay (sống)
 *   daily     = hạn gốc của nguồn;   con_lai = daily − hom_nay
 *   completed = completed nguồn lúc đồng bộ + phần pool làm thêm từ đó
 * Trả null khi camp không phải camp nguồn / chưa có số liệu → chỗ gọi hiện như cũ.
 */
function sitetop_cn_so_lieu_hien_thi( $cid, $pool_hom_nay, $pool_completed ) {
    if ( ! sitetop_cn_la_pool() ) return null;
    $tat = sitetop_cn_so_lieu();
    $s = $tat[ (int) $cid ] ?? null;
    if ( ! $s ) return null;
    $ngay   = date( 'Y-m-d', strtotime( sitetop_current_time() ) );
    $noi_bo = ( ( $s['ngay'] ?? '' ) === $ngay ) ? (int) $s['noi_bo'] : 0;
    $hom_nay = $noi_bo + max( 0, (int) $pool_hom_nay );
    $daily   = (int) $s['daily'];
    $phan_chia = max( 1, $daily - $noi_bo );
    return array(
        'hom_nay' => $hom_nay, 'daily' => $daily, 'con_lai' => max( 0, $daily - $hom_nay ), 'noi_bo' => $noi_bo,
        'pool' => max( 0, (int) $pool_hom_nay ),
        'rieng' => sitetop_cn_han_rieng_cua( $cid ), 'phan_chia' => $phan_chia, 'hieu_luc' => sitetop_cn_han_hieu_luc( $cid, $phan_chia ),
        'completed' => (int) $s['completed'] + max( 0, (int) $pool_completed - (int) $s['pool_completed'] ),
        'gio' => (string) $s['gio'],
    );
}

/* ============================================================
   HẠN NGÀY RIÊNG CỦA POOL cho camp gương (13/10/2026, chủ site: ".one được chỉnh số lượng camp riêng để care cho dễ, .net vẫn
   giữ nguyên số đã set"; chiều: "cài .one bao nhiêu view/ngày thì giao diện hiện đúng số đó, ví dụ cài 500 thì /500"; rồi chốt:
   ".net đủ số lượng/ngày theo mình set thì camp .one cũng tự động dừng — .one hỗ trợ .net chạy cho nhanh đủ").
   → Hạn riêng = trần cho phần .one tự làm, hiện ĐÚNG số admin .one đặt (cột daily_traffic của camp gương = hạn riêng ở mỗi lần
   đồng bộ, không bị chặn bằng phần .net chia như bản sáng 13/10 — chủ site thấy "/394" mà không tăng được). Trần chung vẫn là
   hạn ngày .net theo TỔNG (nội bộ + pool): .net đủ là thôi gửi camp / từ chối phiên → .one tạm dừng camp. KHÔNG cộng dồn vượt
   hạn .net. Pool khai bảng hạn riêng cho nguồn kèm /camps và từng /phien để nguồn chặn chính xác phần pool ≥ hạn riêng.
   Nhập 0 = bỏ hạn riêng, theo .net như cũ.
   ============================================================ */
function sitetop_cn_han_rieng() { $h = get_option( 'sitetop_cn_han_rieng', array() ); return is_array( $h ) ? $h : array(); }
function sitetop_cn_han_rieng_cua( $cid ) { $h = sitetop_cn_han_rieng(); return (int) ( $h[ (int) $cid ] ?? 0 ); }
function sitetop_cn_han_rieng_dat( $cid, $daily ) {
    $h = sitetop_cn_han_rieng(); $cid = (int) $cid; $daily = max( 0, (int) $daily );
    if ( $daily > 0 ) $h[ $cid ] = $daily; else unset( $h[ $cid ] );
    update_option( 'sitetop_cn_han_rieng', $h, false );
    return $daily;
}
/** Hạn có hiệu lực cho cột daily_traffic của camp gương: có hạn riêng thì ĐÚNG hạn riêng, không thì phần .net chia. */
function sitetop_cn_han_hieu_luc( $cid, $phan_chia ) {
    $r = sitetop_cn_han_rieng_cua( $cid );
    return $r > 0 ? $r : max( 1, (int) $phan_chia );
}
/** Phần .net chia hôm nay cho camp gương = daily gốc − nội bộ .net (từ số liệu đồng bộ gần nhất; chưa có thì mặc định). */
function sitetop_cn_phan_chia( $cid, $mac_dinh ) {
    $s = sitetop_cn_so_lieu()[ (int) $cid ] ?? null;
    if ( ! $s ) return max( 1, (int) $mac_dinh );
    $ngay = date( 'Y-m-d', strtotime( sitetop_current_time() ) );
    $nb = ( ( $s['ngay'] ?? '' ) === $ngay ) ? (int) $s['noi_bo'] : 0;
    return max( 1, (int) $s['daily'] - $nb );
}
/** Bảng hạn riêng khai cho nguồn: {id camp .net => hạn riêng}, chỉ camp đang có hạn riêng (gửi kèm mỗi lần kéo /camps). */
function sitetop_cn_han_rieng_theo_nguon() {
    $ra = array();
    foreach ( sitetop_cn_map() as $nid => $cid ) { $r = sitetop_cn_han_rieng_cua( (int) $cid ); if ( $r > 0 ) $ra[ (int) $nid ] = $r; }
    return $ra;
}
/**
 * Admin .one bấm Lưu camp gương với Traffic/ngày = hạn riêng. Khung sửa hiện hạn riêng đang có (hoặc cột khi chưa có) nên lưu
 * mà không đổi số → không đụng gì; nhập 0 → bỏ hạn riêng; nhập số khác → đặt. Có đổi thì báo nguồn ngay ở hậu kỳ (kéo /camps
 * kèm bảng hạn riêng mới; camp đang tạm dừng vì hết hạn mức được mở lại). Trả null khi không phải việc của mình.
 */
function sitetop_cn_admin_sua_han_rieng( $cid, &$data ) {
    if ( ! sitetop_cn_la_pool() || ! is_array( $data ) || ! isset( $data['daily_traffic'] ) ) return null;
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $kc = $wpdb->get_row( $wpdb->prepare( "SELECT id, title, daily_traffic FROM {$p}keyword_campaigns WHERE id = %d", (int) $cid ) );
    if ( ! $kc || ! sitetop_cn_la_camp_nguon( $kc ) ) return null;
    $moi = (int) $data['daily_traffic'];
    $cu  = sitetop_cn_han_rieng_cua( $cid );
    $phan_chia = sitetop_cn_phan_chia( $cid, (int) $kc->daily_traffic );
    $doi = false;
    if ( $moi <= 0 ) {
        if ( $cu > 0 ) { sitetop_cn_han_rieng_dat( $cid, 0 ); $doi = true; }
    } elseif ( $moi !== ( $cu > 0 ? $cu : (int) $kc->daily_traffic ) ) {
        sitetop_cn_han_rieng_dat( $cid, $moi ); $doi = true;
    }
    $data['daily_traffic'] = sitetop_cn_han_hieu_luc( $cid, $phan_chia );
    if ( $doi ) sitetop_cn_hau_ky( function () { sitetop_cn_dong_bo( 'han_rieng' ); } );
    return array( 'rieng' => sitetop_cn_han_rieng_cua( $cid ), 'hieu_luc' => (int) $data['daily_traffic'], 'phan_chia' => $phan_chia, 'bao_nguon' => $doi );
}

/* ---- NGUỒN: bảng hạn riêng mà pool khai (13/10/2026) — trần thêm cho phần pool ở /camps và /phien ---- */
function sitetop_cn_han_rieng_pool() { $h = get_option( 'sitetop_cn_han_rieng_pool', array() ); return is_array( $h ) ? $h : array(); }
function sitetop_cn_han_rieng_pool_cua( $nid ) { return (int) ( sitetop_cn_han_rieng_pool()[ (int) $nid ] ?? 0 ); }
/** Pool gửi cả bảng {id camp .net => hạn riêng} ở mỗi lần kéo /camps → thay nguyên bảng (camp không còn trong bảng = đã bỏ hạn riêng). */
function sitetop_cn_han_rieng_pool_luu( $bang ) {
    $sach = array();
    foreach ( (array) $bang as $nid => $r ) { $nid = (int) $nid; $r = (int) $r; if ( $nid > 0 && $r > 0 ) $sach[ $nid ] = $r; }
    ksort( $sach );
    if ( $sach != sitetop_cn_han_rieng_pool() ) update_option( 'sitetop_cn_han_rieng_pool', $sach, true );
    return $sach;
}
/** Pool khai kèm từng /phien → cập nhật một camp ngay. */
function sitetop_cn_han_rieng_pool_dat( $nid, $r ) {
    $h = sitetop_cn_han_rieng_pool(); $nid = (int) $nid; $r = max( 0, (int) $r );
    if ( (int) ( $h[ $nid ] ?? 0 ) === $r ) return false;
    if ( $r > 0 ) $h[ $nid ] = $r; else unset( $h[ $nid ] );
    ksort( $h );
    update_option( 'sitetop_cn_han_rieng_pool', $h, true );
    return true;
}

/**
 * GƯƠNG CHỐT SỚM cho một lượt gương trên pool: nguồn đã trừ khách thật + tính view lúc cấp mã (sitetop_get_widget_code →
 * sitetop_verify_and_pay(customer_only)), pool làm y vậy với KH LIÊN KẾT: trừ giá nguồn, customer_paid = 1, completed + 1,
 * sổ customer_transactions / customer_orders / user_shortlinks — đúng từng bước mà sitetop_verify_and_pay làm khi trừ khách,
 * KHÔNG đóng phiên (user .one gõ mã sau vẫn nhận thưởng: sitetop_verify_and_pay thấy customer_paid = 1 → "đã trừ sớm",
 * không trừ lần hai, không cộng completed lần hai). Idempotent: khoá hàng FOR UPDATE, đã tính/đã xong thì thôi.
 * Trả: 'da_chot' | 'da_tinh' | 'khong_co_phien' | 'khong_phai_nguon' | 'khong_du_tien' | 'loi'.
 */
function sitetop_cn_chot_som_guong( $sid ) {
    if ( ! sitetop_cn_la_pool() || ! preg_match( '/^[A-Za-z0-9]{8,32}$/', (string) $sid ) ) return 'khong_co_phien';
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $v = $wpdb->get_row( $wpdb->prepare(
        "SELECT v.id, v.campaign_id, v.shortlink_id, v.step, v.customer_paid, v.verified_at, v.code_shown_at,
                kc.title AS camp_title, kc.customer_id, kc.price_per_view, kc.order_id
         FROM {$p}shortlink_visits v LEFT JOIN {$p}keyword_campaigns kc ON kc.id = v.campaign_id WHERE v.session_id = %s", $sid ) );
    if ( ! $v || ! $v->campaign_id ) return 'khong_co_phien';
    if ( ! sitetop_cn_la_camp_nguon( (object) array( 'id' => (int) $v->campaign_id, 'title' => (string) $v->camp_title ) ) ) return 'khong_phai_nguon';
    if ( (int) $v->customer_paid === 1 || $v->step === 'verified' || ! empty( $v->verified_at ) ) return 'da_tinh';
    $cost = (int) absint( $v->price_per_view );
    if ( ! $v->customer_id || $cost <= 0 ) return 'loi';

    $wpdb->query( 'START TRANSACTION' );
    $khoa = $wpdb->get_row( $wpdb->prepare( "SELECT id, customer_paid, step, verified_at FROM {$p}shortlink_visits WHERE id = %d FOR UPDATE", (int) $v->id ) );
    if ( ! $khoa || (int) $khoa->customer_paid === 1 || $khoa->step === 'verified' || ! empty( $khoa->verified_at ) ) { $wpdb->query( 'ROLLBACK' ); return 'da_tinh'; }

    $min_balance = (int) sitetop_get_option( 'customer_min_balance', 20000 );
    $required    = $min_balance + max( (float) $cost, 5000 );
    $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}customer_balance WHERE user_id = %d FOR UPDATE", (int) $v->customer_id ) );
    $that = function_exists( 'sitetop_get_customer_balance_amount' ) ? sitetop_get_customer_balance_amount( (int) $v->customer_id ) : false;
    if ( $that === false || (float) $that <= $min_balance || (float) $that <= $required ) {
        $wpdb->query( 'ROLLBACK' );
        if ( function_exists( 'sitetop_auto_pause_customer_campaigns' ) ) sitetop_auto_pause_customer_campaigns( (int) $v->customer_id );
        sitetop_cn_log( 'Gương chốt sớm ' . $sid . ': KH liên kết không đủ tiền (' . ( $that === false ? 'lỗi đọc số dư' : (float) $that ) . ')' );
        return 'khong_du_tien';
    }
    if ( function_exists( 'sitetop_sync_customer_balance' ) ) sitetop_sync_customer_balance( (int) $v->customer_id );
    $now = sitetop_current_time();
    $tru = $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}customer_balance SET balance = balance - %d, total_spent = total_spent + %d, updated_at = %s WHERE user_id = %d AND balance >= %d",
        $cost, $cost, $now, (int) $v->customer_id, $cost ) );
    if ( ! $tru ) {
        $wpdb->query( 'ROLLBACK' );
        if ( function_exists( 'sitetop_auto_pause_customer_campaigns' ) ) sitetop_auto_pause_customer_campaigns( (int) $v->customer_id );
        return 'khong_du_tien';
    }
    $wpdb->insert( "{$p}customer_transactions", array(
        'customer_id' => (int) $v->customer_id, 'type' => 'campaign_view', 'amount' => -$cost,
        'reference_id' => (int) $v->id, 'reference_type' => 'visit',
        'description' => "View campaign #{$v->campaign_id}", 'balance_after' => (float) $that - $cost, 'created_at' => $now,
    ) );
    if ( (int) $v->order_id ) {
        $wpdb->query( $wpdb->prepare( "UPDATE {$p}customer_orders SET amount_spent = amount_spent + %d, completed = completed + 1, updated_at = %s WHERE id = %d", $cost, $now, (int) $v->order_id ) );
    }
    $wpdb->query( $wpdb->prepare( "UPDATE {$p}keyword_campaigns SET completed = completed + 1 WHERE id = %d", (int) $v->campaign_id ) );
    if ( (int) $v->shortlink_id ) {
        $wpdb->query( $wpdb->prepare( "UPDATE {$p}user_shortlinks SET total_completed = total_completed + 1 WHERE id = %d", (int) $v->shortlink_id ) );
    }
    $cap = array( 'customer_paid' => 1 );
    if ( $v->step !== 'verified' && $v->step !== 'code_shown' ) $cap['step'] = 'code_shown';
    if ( empty( $v->code_shown_at ) ) $cap['code_shown_at'] = $now;
    $wpdb->update( "{$p}shortlink_visits", $cap, array( 'id' => (int) $v->id ) );
    $wpdb->query( 'COMMIT' );
    if ( function_exists( 'sitetop_ghi_vet' ) ) sitetop_ghi_vet( $sid, 'guong_chot_som', (string) $cost );
    if ( ( (float) $that - $cost ) <= $required && function_exists( 'sitetop_auto_pause_customer_campaigns' ) ) sitetop_auto_pause_customer_campaigns( (int) $v->customer_id );
    return 'da_chot';
}

/* ============================================================
   ADMIN: khối Cài đặt (cả hai vai trò) + lưu
   ============================================================ */

function sitetop_cn_luu_cai_dat() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    if ( isset( $_POST['sitetop_cn_secret'] ) ) {
        $s = trim( (string) wp_unslash( $_POST['sitetop_cn_secret'] ) );
        if ( $s === '' || preg_match( '/^[A-Za-z0-9_\-]{16,128}$/', $s ) ) update_option( 'sitetop_cn_secret', $s, false );
    }
    if ( isset( $_POST['sitetop_cn_doi_tac_url'] ) ) {
        $u = esc_url_raw( trim( (string) wp_unslash( $_POST['sitetop_cn_doi_tac_url'] ) ) );
        update_option( 'sitetop_cn_doi_tac_url', $u, false );
    }
    // Chiều NHẬN (vai pool)
    if ( isset( $_POST['sitetop_cn_nhan'] ) ) {
        $moi = ( (string) $_POST['sitetop_cn_nhan'] === '1' ) ? 1 : 0;
        $cu  = (int) get_option( 'sitetop_cn_nhan', 0 );
        update_option( 'sitetop_cn_nhan', $moi, false );
        if ( $moi !== $cu ) {
            sitetop_cn_log( ( $moi ? 'Bật' : 'TẮT' ) . ' nhận nhiệm vụ từ ' . sitetop_cn_ten_doi_tac() );
            sitetop_cn_dong_bo( $moi ? 'bat' : 'tat' );   // OFF → tạm dừng ngay; ON → kéo camp ngay
        }
    }
    // Chiều GỬI (vai nguồn)
    if ( isset( $_POST['sitetop_cn_bat'] ) ) {
        $moi = ( (string) $_POST['sitetop_cn_bat'] === '1' ) ? 1 : 0;
        $cu  = sitetop_cn_nguon_bat() ? 1 : 0;
        update_option( 'sitetop_cn_bat', $moi, false );
        if ( $moi !== $cu ) {
            sitetop_cn_log( ( $moi ? 'Bật' : 'TẮT' ) . ' gửi camp sang ' . sitetop_cn_ten_doi_tac() );
            if ( $moi ) sitetop_cn_nguon_bao_doi( 'bat_gui' );
            else {   // vừa tắt: nguon_bao_doi im khi OFF → báo thẳng để bên kia tạm dừng ngay, không chờ cron
                sitetop_cn_hau_ky( function () { sitetop_cn_goi( 'dong-bo', array( 'ly_do' => 'tat_gui' ), false, 3 ); } );
            }
        }
    }
}

/** Nút "Đồng bộ ngay" / "Kiểm tra kết nối" dùng GET có nonce để không lẫn với form lưu. */
add_action( 'admin_init', function () {
    if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'sitetop-settings' || ! current_user_can( 'manage_options' ) ) return;
    foreach ( array( 'cn_dong_bo' => 'dong_bo', 'cn_ping' => 'ping' ) as $tham => $viec ) {
        if ( isset( $_GET[ $tham ] ) && wp_verify_nonce( (string) ( $_GET['_cnn'] ?? '' ), 'sitetop_cn_dong_bo' ) ) {
            $r = $viec === 'dong_bo' ? sitetop_cn_dong_bo( 'tay' ) : sitetop_cn_goi( 'ping', array( 'tu' => sitetop_cn_self_host() ) );
            set_transient( 'sitetop_cn_thong_bao_' . get_current_user_id(), is_wp_error( $r ) ? 'Lỗi: ' . $r->get_error_message() : 'OK: ' . wp_json_encode( $r, JSON_UNESCAPED_UNICODE ), 60 );
            wp_safe_redirect( remove_query_arg( array( 'cn_dong_bo', 'cn_ping', '_cnn' ) ) ); exit;
        }
    }
} );

function sitetop_cn_in_cai_dat() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    $dt   = sitetop_cn_ten_doi_tac();     // '.net' hoặc '.one'
    $minh = sitetop_cn_ten_minh();
    $tb   = get_transient( 'sitetop_cn_thong_bao_' . get_current_user_id() );
    if ( $tb ) delete_transient( 'sitetop_cn_thong_bao_' . get_current_user_id() );
    $lc   = get_option( 'sitetop_cn_lan_cuoi', array() );
    $nk   = array_reverse( (array) get_option( 'sitetop_cn_nhat_ky', array() ) );
    $goc  = add_query_arg( array( 'page' => 'sitetop-settings' ), admin_url( 'admin.php' ) );
    $url_dong_bo = wp_nonce_url( add_query_arg( 'cn_dong_bo', 1, $goc ), 'sitetop_cn_dong_bo', '_cnn' );
    $url_ping    = wp_nonce_url( add_query_arg( 'cn_ping', 1, $goc ), 'sitetop_cn_dong_bo', '_cnn' );
    $fed_ten  = 'nguon_' . sitetop_cn_host_slug();
    $pool_ten = 'pool_' . sitetop_cn_host_slug();
    ?>
<div class="ln-section" id="cau-noi" style="border-left:4px solid #2F6FEB">
    <h2>Cầu nối <?php echo esc_html( $minh ); ?> ⇄ <?php echo esc_html( $dt ); ?>
        <span style="font-size:12px;font-weight:600;padding:2px 8px;border-radius:4px;margin-left:6px;background:#EEF2F7;color:#334155">hai chiều</span></h2>
    <?php if ( $tb ) : ?><div class="notice notice-info inline" style="margin:0 0 12px"><p><?php echo esc_html( $tb ); ?></p></div><?php endif; ?>
    <div class="ln-grid">
        <div class="ln-field"><label>URL site <?php echo esc_html( $dt ); ?></label>
            <input type="text" name="sitetop_cn_doi_tac_url" value="<?php echo esc_attr( get_option( 'sitetop_cn_doi_tac_url', '' ) ); ?>" placeholder="<?php echo esc_attr( sitetop_cn_doi_tac_url() ); ?>"></div>
        <div class="ln-field"><label>Khoá bí mật (GIỐNG HỆT ở hai site)</label>
            <input type="password" name="sitetop_cn_secret" id="sitetop_cn_secret" value="<?php echo esc_attr( sitetop_cn_secret() ); ?>" autocomplete="new-password" placeholder="16–128 ký tự chữ/số">
            <div class="unit"><a href="#" onclick="var a='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789',s='',r=new Uint32Array(48);crypto.getRandomValues(r);for(var i=0;i<48;i++)s+=a[r[i]%a.length];var o=document.getElementById('sitetop_cn_secret');o.type='text';o.value=s;return false;">Tạo khoá ngẫu nhiên</a> rồi dán sang site kia, bấm Lưu ở cả hai.</div></div>
    </div>

    <h3 style="margin:18px 0 6px;font-size:14px">① Nhận nhiệm vụ từ <?php echo esc_html( $dt ); ?></h3>
    <p style="font-size:12px;color:#787c82;margin:0 0 8px">
        ON: camp đang chạy bên <?php echo esc_html( $dt ); ?> (được bật "Cho phép sitetop<?php echo esc_html( $minh ); ?> nhận camp này") tự đồng bộ sang đây mỗi 5 phút, chạy dưới tài khoản khách hàng liên kết
        <b><?php echo esc_html( $fed_ten ); ?></b> — nạp tiền cho tài khoản này ở tab Nạp tiền để camp được phân phối (sổ nội bộ). User làm nhiệm vụ, nhận thưởng theo đúng cơ chế <?php echo esc_html( $minh ); ?>;
        mã do widget <?php echo esc_html( $dt ); ?> cấp và được xác minh với <?php echo esc_html( $dt ); ?> trước khi trả thưởng. OFF: mọi camp <?php echo esc_html( $dt ); ?> tạm dừng ngay, camp nội bộ không đổi.</p>
    <div class="ln-grid">
        <div class="ln-field"><label>Nhận nhiệm vụ từ <?php echo esc_html( $dt ); ?></label>
            <select name="sitetop_cn_nhan"><option value="0" <?php selected( sitetop_cn_nhan(), false ); ?>>OFF — tạm dừng mọi camp <?php echo esc_html( $dt ); ?></option><option value="1" <?php selected( sitetop_cn_nhan(), true ); ?>>ON — đồng bộ & phục vụ camp <?php echo esc_html( $dt ); ?></option></select></div>
    </div>
    <p style="margin:8px 0 0;font-size:12px">
        <a class="button button-small" href="<?php echo esc_url( $url_dong_bo ); ?>">Đồng bộ ngay</a>
        <?php if ( ! empty( $lc ) ) : ?>
            &nbsp; Lần cuối: <b><?php echo esc_html( $lc['gio'] ?? '' ); ?></b> (<?php echo esc_html( $lc['ly_do'] ?? '' ); ?>) —
            <?php if ( ( $lc['ket_qua'] ?? '' ) === 'ok' ) : ?>
                <?php echo (int) ( $lc['so_camp'] ?? 0 ); ?> camp đang nhận, <?php echo (int) ( $lc['tao'] ?? 0 ); ?> tạo, <?php echo (int) ( $lc['sua'] ?? 0 ); ?> cập nhật, <?php echo (int) ( $lc['tam_dung'] ?? 0 ); ?> tạm dừng
            <?php else : ?>
                <span style="color:#b32d2e"><?php echo esc_html( ( $lc['ket_qua'] ?? '' ) === 'off' ? 'công tắc OFF' : ( $lc['loi'] ?? 'lỗi' ) ); ?></span>
            <?php endif; ?>
        <?php endif; ?>
    </p>

    <h3 style="margin:18px 0 6px;font-size:14px">② Gửi camp của <?php echo esc_html( $minh ); ?> sang <?php echo esc_html( $dt ); ?></h3>
    <p style="font-size:12px;color:#787c82;margin:0 0 8px">
        Chỉ camp ĐANG CHẠY có bật "Cho phép sitetop<?php echo esc_html( $dt ); ?> nhận camp này" (sửa camp ở tab Chiến dịch) mới được gửi sang <?php echo esc_html( $dt ); ?>
        (bên <?php echo esc_html( $dt ); ?> cũng phải bật ① của họ). Lượt từ <?php echo esc_html( $dt ); ?> hiện dưới user <b><?php echo esc_html( $pool_ten ); ?></b>;
        khách hàng <?php echo esc_html( $minh ); ?> vẫn bị trừ tiền theo luật <?php echo esc_html( $minh ); ?>, tài khoản pool không nhận thưởng. Camp nhận từ <?php echo esc_html( $dt ); ?> không bao giờ bị gửi ngược lại.</p>
    <div class="ln-grid">
        <div class="ln-field"><label>Gửi camp sang <?php echo esc_html( $dt ); ?></label>
            <select name="sitetop_cn_bat"><option value="1" <?php selected( sitetop_cn_nguon_bat(), true ); ?>>ON</option><option value="0" <?php selected( sitetop_cn_nguon_bat(), false ); ?>>OFF — không gửi camp, không nhận phiên</option></select></div>
    </div>
    <p style="margin:8px 0 0;font-size:12px"><a class="button button-small" href="<?php echo esc_url( $url_ping ); ?>">Kiểm tra kết nối</a></p>

    <?php if ( $nk ) : ?>
    <details style="margin-top:12px"><summary style="cursor:pointer;font-size:12px;color:#50575e">Nhật ký cầu nối (<?php echo count( $nk ); ?> dòng gần nhất)</summary>
        <pre style="font-size:11px;line-height:1.5;background:#F8FAFB;padding:10px;border-radius:6px;max-height:220px;overflow:auto;margin:6px 0 0"><?php echo esc_html( implode( "\n", array_slice( $nk, 0, 50 ) ) ); ?></pre></details>
    <?php endif; ?>
</div>
    <?php
}
