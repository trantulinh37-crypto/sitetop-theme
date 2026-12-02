<?php
/**
 * SiteTop.net V2 - Customer Management
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function sitetop_ban_customer( $user_id ) {
    update_user_meta($user_id, 'sitetop_customer_banned', 1);
    sitetop_auto_pause_customer_campaigns($user_id);
    return true;
}

function sitetop_unban_customer( $user_id ) {
    delete_user_meta($user_id, 'sitetop_customer_banned');
    return true;
}

/** Admin impersonation */
function sitetop_login_as_customer( $customer_id ) {
    if ( !current_user_can('manage_options') ) return false;
    $admin_id = get_current_user_id();
    update_user_meta($customer_id, 'switch_from_admin', $admin_id);
    wp_set_auth_cookie($customer_id);
    if ( function_exists( 'sitetop_lsdn_ghi' ) ) sitetop_lsdn_ghi( $customer_id, 'admin', $admin_id ); if ( function_exists( 'sitetop_lsdn_danh_dau_admin_ho' ) ) sitetop_lsdn_danh_dau_admin_ho(); // lịch sử đăng nhập (16/11/2026)
    return true;
}

/** Delete customer - preserve all financial data */
function sitetop_permanent_delete_customer( $customer_id ) {
    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;

    // Soft-delete campaigns and orders (NOT hard delete)
    $now = sitetop_current_time();
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}keyword_campaigns SET status='deleted', updated_at=%s WHERE customer_id=%d AND status != 'deleted'",
        $now, $customer_id ));
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}customer_orders SET status='deleted', updated_at=%s WHERE customer_id=%d AND status != 'deleted'",
        $now, $customer_id ));

    // Invalidate campaign cache
    delete_transient('sitetop_eligible_campaigns');

    // KEEP: customer_transactions, customer_deposits, customer_balance, shortlink_visits
    // These are financial audit trail and MUST be preserved

    // Mark customer as deleted
    update_user_meta($customer_id, 'sitetop_customer_deleted', 1);
    update_user_meta($customer_id, 'sitetop_customer_deleted_at', $now);

    sitetop_giai_phong_khach_da_xoa( $customer_id );

    return true;
}

/**
 * TRẢ LẠI tên đăng nhập + email + số điện thoại của khách đã xoá (02/12/2026).
 * Chủ site: "đã xoá hẳn rồi nhưng không cho đăng ký lại email và tên đăng nhập, báo đã tồn tại".
 * Xoá khách là xoá MỀM (giữ dòng user cho sổ tiền) nên 4 chốt chặn trùng ở page-register.php
 * (username_exists, email_exists, meta sitetop_email_normalized, meta phone_normalized) vẫn vướng.
 * Đổi tên dòng cũ thành <login>__xoa<ID> / xoa<ID>.<login>@xoa.invalid, cất bản gốc vào meta
 * sitetop_xoa_goc, bỏ 2 meta chuẩn hoá, huỷ mọi phiên đăng nhập. Sổ tiền theo customer_id nên không đổi.
 * Gọi lại nhiều lần an toàn (đã đổi rồi thì thôi).
 */
function sitetop_giai_phong_khach_da_xoa( $customer_id ) {
    global $wpdb;
    $customer_id = (int) $customer_id;
    $u = get_userdata( $customer_id );
    if ( ! $u || user_can( $u, 'manage_options' ) ) return false;
    if ( get_user_meta( $customer_id, 'sitetop_xoa_goc', true ) ) return false;
    update_user_meta( $customer_id, 'sitetop_xoa_goc', array(
        'login' => $u->user_login,
        'email' => $u->user_email,
        'email_normalized' => get_user_meta( $customer_id, 'sitetop_email_normalized', true ),
        'phone_normalized' => get_user_meta( $customer_id, 'phone_normalized', true ),
        'luc'   => sitetop_current_time(),
    ) );
    $goc   = preg_replace( '/[^a-z0-9_.-]/', '', strtolower( $u->user_login ) );
    $login = substr( $goc, 0, 40 ) . '__xoa' . $customer_id;
    $email = 'xoa' . $customer_id . '.' . substr( $goc !== '' ? $goc : 'u', 0, 40 ) . '@xoa.invalid';
    $wpdb->update( $wpdb->users, array( 'user_login' => $login, 'user_email' => $email ), array( 'ID' => $customer_id ) );
    delete_user_meta( $customer_id, 'sitetop_email_normalized' );
    delete_user_meta( $customer_id, 'phone_normalized' );
    clean_user_cache( $u );
    if ( class_exists( 'WP_Session_Tokens' ) ) WP_Session_Tokens::get_instance( $customer_id )->destroy_all();
    return true;
}

/**
 * DANH SÁCH KHÁCH HÀNG CHO Ô CHỌN CỦA ADMIN — tab Nạp tiền (nạp/trừ tiền) và form Tạo chiến dịch.
 * Chủ site 06/10/2026 tối: "Khách hàng đã xoá tài khoản rồi thì không cần hiện đâu nhé" … "phần chọn khách hàng này cũng vậy".
 *
 * Xoá khách là xoá MỀM: sitetop_permanent_delete_customer() chỉ gắn meta sitetop_customer_deleted và giữ nguyên WP user để
 * còn sổ tiền (customer_transactions, deposits…). Vì thế câu "mọi user có vai customer" của hai ô chọn vẫn kéo khách đã xoá
 * vào. Lọc Y HỆT tab Khách hàng (tab-customers.php): LEFT JOIN meta đã xoá, chỉ lấy dòng không có meta. Khách bị CẤM vẫn
 * hiện — admin còn cần nạp/hoàn tiền cho họ.
 */
function sitetop_khach_hang_cho_o_chon() {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        "SELECT u.ID, u.user_login
         FROM {$wpdb->users} u
         INNER JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = %s
         LEFT JOIN {$wpdb->usermeta} umd ON umd.user_id = u.ID AND umd.meta_key = 'sitetop_customer_deleted'
         WHERE um.meta_value LIKE %s AND umd.umeta_id IS NULL
         ORDER BY u.user_login",
        $wpdb->prefix . 'capabilities', '%customer%' ) );
}

function sitetop_auto_delete_old_customers() {
    // Placeholder - implement based on business rules
}

/**
 * SỐ VIEW HỢP LỆ CỦA MỘT CHIẾN DỊCH TRONG MỘT NGÀY — khu vực khách hàng (25/09/2026).
 *
 * Dùng ĐÚNG công thức thống kê sẵn có của khu vực khách, không tự nghĩ công thức mới:
 * `(step='verified' OR customer_paid=1)` lọc theo `DATE(created_at)` — y hệt ô "Hôm nay"
 * trong bảng chiến dịch (page-customer-dashboard.php) và ô today_views của
 * sitetop_customer_get_campaign. Nhờ vậy số ở bộ lọc mới không bao giờ lệch với số khách
 * vẫn thấy hằng ngày.
 *
 * CHỦ QUYỀN: chỉ đếm khi chiến dịch THUỘC ĐÚNG khách đang đăng nhập. Thiếu chốt này thì
 * khách A gõ ID camp của khách B là xem được lưu lượng của người khác.
 *
 * CAMP ĐÃ XOÁ THÌ KHÔNG TRA LẠI ĐƯỢC (chủ site chốt 25/09/2026): xoá là biến mất khỏi khu vực
 * khách, kể cả phần thống kê. Chốt đặt ngay trong câu hỏi chủ quyền chứ không chỉ ẩn ở ô chọn —
 * ẩn ngoài giao diện thì gõ tay ?ck_camp=<id đã xoá> là lại xem được.
 *
 * @return int|null  null = ngày sai định dạng, camp không phải của khách này, hoặc camp đã xoá.
 */
function sitetop_customer_camp_views_ngay( $customer_id, $campaign_id, $ngay ) {
    global $wpdb;
    $prefix      = $wpdb->prefix . 'sitetop_';
    $customer_id = (int) $customer_id;
    $campaign_id = (int) $campaign_id;
    $ngay        = trim( (string) $ngay );
    if ( $customer_id <= 0 || $campaign_id <= 0 ) return null;

    // Ngày phải đúng dạng Y-m-d VÀ có thật: '2026-02-31' đúng dạng nhưng không tồn tại.
    $d = DateTime::createFromFormat( 'Y-m-d', $ngay );
    if ( ! $d || $d->format( 'Y-m-d' ) !== $ngay ) return null;

    $cua_minh = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$prefix}keyword_campaigns WHERE id = %d AND customer_id = %d AND status != 'deleted'",
        $campaign_id, $customer_id ) );
    if ( $cua_minh < 1 ) return null;

    return (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$prefix}shortlink_visits
          WHERE campaign_id = %d AND (step='verified' OR customer_paid=1) AND DATE(created_at) = %s",
        $campaign_id, $ngay ) );
}
