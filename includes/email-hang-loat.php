<?php
/* ============================================================
   GỬI EMAIL HÀNG LOẠT CHO USER (30/11/2026)

   Chủ site: "thêm 1 mục để tôi nhập 1 nội dung, ví dụ tăng rate hoặc thông báo khác, có thể gửi
   đi toàn bộ email user". Chốt: CHỈ User (nhà xuất bản — vai trò subscriber, bỏ khách hàng, admin,
   tài khoản bị khoá), gửi DẦN qua hàng đợi.

   VÌ SAO GỬI DẦN: mail đi qua Brevo (WP Mail SMTP). Gói miễn phí chỉ 300 email/ngày cho CẢ site —
   bắn 700 email một lúc là hết hạn mức, kéo theo email xác nhận đăng ký, rút tiền, duyệt nguồn
   trong ngày đó cũng hỏng. Nên mỗi ngày chỉ gửi tối đa N email (mặc định 200, chỉnh được), chừa
   phần còn lại cho email hệ thống. Cron 5 phút (sitetop_5min_cron) gửi mỗi lượt tối đa 40 email.
   Mặc định mỗi ngày: SITETOP_EHL_MAC_DINH_NGAY (.net 150, .one 50 — hai site chung tài khoản Brevo).

   Mỗi lúc chỉ một đợt đang gửi. Có gửi thử về email admin, dừng giữa chừng, lịch sử 20 đợt.
   ============================================================ */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! defined( 'SITETOP_EHL_DOT' ) )    define( 'SITETOP_EHL_DOT', 'sitetop_ehl_dot' );          // đợt đang chạy
if ( ! defined( 'SITETOP_EHL_LS' ) )     define( 'SITETOP_EHL_LS', 'sitetop_ehl_lich_su' );       // 20 đợt gần nhất
if ( ! defined( 'SITETOP_EHL_MOI_LUOT' ) ) define( 'SITETOP_EHL_MOI_LUOT', 40 );
if ( ! defined( 'SITETOP_EHL_MAC_DINH_NGAY' ) ) define( 'SITETOP_EHL_MAC_DINH_NGAY', 150 );

/** Hạn mức email hàng loạt mỗi ngày (giờ VN). */
function sitetop_ehl_han_ngay() {
    /* .net và .one dùng CHUNG một tài khoản Brevo (cùng API key, đo 30/11/2026) → chung 300 email/ngày.
       Mặc định .net 150 + .one 50 = 200, chừa ~100 cho email hệ thống của cả hai site. */
    return max( 0, (int) sitetop_get_option( 'ehl_toi_da_ngay', SITETOP_EHL_MAC_DINH_NGAY ) );
}

function sitetop_ehl_khoa_ngay() {
    return 'sitetop_ehl_ngay_' . date( 'Ymd', strtotime( sitetop_current_time() ) );
}
function sitetop_ehl_da_gui_hom_nay() {
    return (int) get_option( sitetop_ehl_khoa_ngay(), 0 );
}
function sitetop_ehl_cong_hom_nay( $n = 1 ) {
    $k = sitetop_ehl_khoa_ngay();
    update_option( $k, (int) get_option( $k, 0 ) + (int) $n, false );
}

/**
 * Danh sách user nhận: vai trò subscriber, KHÔNG kiêm customer/administrator, không bị khoá
 * (sitetop_banned), email đúng chuẩn PHPMailer, mỗi email một lần.
 * @return int[] user ID
 */
function sitetop_ehl_ds_nguoi_nhan() {
    global $wpdb;
    $cap  = $wpdb->prefix . 'capabilities';
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT u.ID, u.user_email FROM {$wpdb->users} u
           JOIN {$wpdb->usermeta} c ON c.user_id = u.ID AND c.meta_key = %s
           LEFT JOIN {$wpdb->usermeta} b ON b.user_id = u.ID AND b.meta_key = 'sitetop_banned'
          WHERE c.meta_value LIKE %s AND c.meta_value NOT LIKE %s AND c.meta_value NOT LIKE %s
            AND ( b.meta_value IS NULL OR b.meta_value = '' OR b.meta_value = '0' )
          ORDER BY u.ID ASC",
        $cap, '%"subscriber"%', '%"customer"%', '%"administrator"%'
    ) );
    $ids = array(); $da = array();
    $pool = function_exists( 'sitetop_cn_pool_user_id' ) ? (int) sitetop_cn_pool_user_id() : 0;   // tài khoản pool cầu nối — không phải người thật
    foreach ( (array) $rows as $r ) {
        if ( $pool && (int) $r->ID === $pool ) continue;
        $e = strtolower( trim( (string) $r->user_email ) );
        if ( $e === '' || filter_var( $e, FILTER_VALIDATE_EMAIL ) === false || isset( $da[ $e ] ) ) continue;
        $da[ $e ] = 1;
        $ids[]    = (int) $r->ID;
    }
    return $ids;
}

/** Dựng email cho một user. {ten} = tên hiển thị (hoặc tên đăng nhập). */
function sitetop_ehl_dung_email( $tieu_de, $noi_dung, $user ) {
    $ten   = $user ? ( $user->display_name ?: $user->user_login ) : 'bạn';
    $tieu  = str_replace( '{ten}', $ten, (string) $tieu_de );
    $than  = str_replace( '{ten}', esc_html( $ten ), wpautop( wp_kses_post( (string) $noi_dung ) ) );
    $than  = '<div style="color:#334155;line-height:1.7;font-size:14px">' . $than . '</div>';
    $than .= '<div style="text-align:center;margin:24px 0 4px"><a href="' . esc_url( home_url( '/user' ) ) . '" style="display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:12px 30px;border-radius:10px;font-weight:700;font-size:14px">Vào bảng điều khiển</a></div>';
    $than .= '<p style="color:#94a3b8;font-size:11px;margin:18px 0 0;text-align:center">Bạn nhận email này vì là thành viên ' . esc_html( get_bloginfo( 'name' ) ) . '.</p>';
    return array( $tieu, sitetop_email_wrap( esc_html( $tieu ), $than ) );
}

function sitetop_ehl_gui_mot( $tieu_de, $noi_dung, $user_id ) {
    $u = get_user_by( 'id', (int) $user_id );
    if ( ! $u || filter_var( $u->user_email, FILTER_VALIDATE_EMAIL ) === false ) return false;
    list( $tieu, $html ) = sitetop_ehl_dung_email( $tieu_de, $noi_dung, $u );
    return (bool) wp_mail( $u->user_email, $tieu, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
}

/** Tạo đợt gửi mới. Trả mảng đợt hoặc WP_Error. */
function sitetop_ehl_tao_dot( $tieu_de, $noi_dung ) {
    $tieu_de  = trim( wp_strip_all_tags( (string) $tieu_de ) );
    $noi_dung = trim( (string) $noi_dung );
    if ( $tieu_de === '' || $noi_dung === '' ) return new WP_Error( 'thieu', 'Cần nhập tiêu đề và nội dung.' );
    $dang = get_option( SITETOP_EHL_DOT );
    if ( is_array( $dang ) && ( $dang['trang_thai'] ?? '' ) === 'dang_gui' ) {
        return new WP_Error( 'dang_gui', 'Đang có một đợt gửi chưa xong. Dừng đợt đó trước hoặc chờ gửi hết.' );
    }
    $ds = sitetop_ehl_ds_nguoi_nhan();
    if ( ! $ds ) return new WP_Error( 'rong', 'Không có user nào để gửi.' );
    $dot = array(
        'id'         => 'd' . time(),
        'tieu_de'    => $tieu_de,
        'noi_dung'   => wp_kses_post( $noi_dung ),
        'tong'       => count( $ds ),
        'hang_doi'   => $ds,
        'da_gui'     => 0,
        'loi'        => 0,
        'loi_ids'    => array(),
        'trang_thai' => 'dang_gui',
        'tao_luc'    => sitetop_current_time(),
        'tao_boi'    => get_current_user_id(),
        'xong_luc'   => '',
    );
    update_option( SITETOP_EHL_DOT, $dot, false );
    return $dot;
}

function sitetop_ehl_dua_vao_lich_su( $dot ) {
    $ls = get_option( SITETOP_EHL_LS, array() );
    $ls = is_array( $ls ) ? $ls : array();
    unset( $dot['hang_doi'] );
    $dot['loi_ids'] = array_slice( (array) ( $dot['loi_ids'] ?? array() ), 0, 50 );
    array_unshift( $ls, $dot );
    update_option( SITETOP_EHL_LS, array_slice( $ls, 0, 20 ), false );
}

/** Dừng đợt đang gửi (người còn lại trong hàng đợi không nhận). */
function sitetop_ehl_dung_dot() {
    $dot = get_option( SITETOP_EHL_DOT );
    if ( ! is_array( $dot ) || ( $dot['trang_thai'] ?? '' ) !== 'dang_gui' ) return false;
    $dot['trang_thai'] = 'da_dung';
    $dot['xong_luc']   = sitetop_current_time();
    $dot['con_lai']    = count( (array) $dot['hang_doi'] );
    sitetop_ehl_dua_vao_lich_su( $dot );
    delete_option( SITETOP_EHL_DOT );
    return true;
}

/**
 * Gửi một lô. Gọi từ cron 5 phút (và một lần ngay sau khi tạo đợt).
 * @return int số email đã thử gửi trong lô này
 */
function sitetop_ehl_chay_lo( $toi_da = SITETOP_EHL_MOI_LUOT ) {
    $dot = get_option( SITETOP_EHL_DOT );
    if ( ! is_array( $dot ) || ( $dot['trang_thai'] ?? '' ) !== 'dang_gui' ) return 0;
    if ( get_transient( 'sitetop_ehl_khoa' ) ) return 0;                 // lô trước còn đang chạy
    set_transient( 'sitetop_ehl_khoa', 1, 4 * MINUTE_IN_SECONDS );

    $con_han = sitetop_ehl_han_ngay() - sitetop_ehl_da_gui_hom_nay();
    $n       = min( (int) $toi_da, max( 0, $con_han ), count( (array) $dot['hang_doi'] ) );
    $thu     = 0;
    for ( $i = 0; $i < $n; $i++ ) {
        $uid = (int) array_shift( $dot['hang_doi'] );
        $ok  = sitetop_ehl_gui_mot( $dot['tieu_de'], $dot['noi_dung'], $uid );
        if ( $ok ) $dot['da_gui']++;
        else { $dot['loi']++; if ( count( $dot['loi_ids'] ) < 200 ) $dot['loi_ids'][] = $uid; }
        sitetop_ehl_cong_hom_nay( 1 );                                   // email hỏng vẫn tốn lượt gọi Brevo
        $thu++;
        update_option( SITETOP_EHL_DOT, $dot, false );                    // ghi sau MỖI email: lô bị ngắt giữa chừng không gửi trùng
    }
    if ( ! $dot['hang_doi'] ) {
        $dot['trang_thai'] = 'xong';
        $dot['xong_luc']   = sitetop_current_time();
        sitetop_ehl_dua_vao_lich_su( $dot );
        delete_option( SITETOP_EHL_DOT );
    }
    delete_transient( 'sitetop_ehl_khoa' );
    return $thu;
}
add_action( 'sitetop_5min_cron', 'sitetop_ehl_chay_lo', 60 );

/** Chạy lô đầu tiên ngay sau khi trả trang cho admin (không bắt admin chờ Brevo). */
function sitetop_ehl_hen_lo_dau() {
    add_action( 'shutdown', function () {
        if ( function_exists( 'litespeed_finish_request' ) ) @litespeed_finish_request();
        elseif ( function_exists( 'fastcgi_finish_request' ) ) @fastcgi_finish_request();
        sitetop_ehl_chay_lo();
    } );
}
