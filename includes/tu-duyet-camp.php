<?php
/**
 * TỰ ĐỘNG DUYỆT CAMP THEO TỪNG KHÁCH HÀNG (10/12/2026)
 *
 * Chủ site: nút Bật/Tắt ở tab Khách hàng. BẬT → camp khách tạo được duyệt ngay (gọi đúng
 * sitetop_approve_campaign() như admin bấm Duyệt: kiểm từ khoá, số dư, đơn active, báo cầu nối).
 * Không qua được các kiểm đó (thiếu từ khoá, số dư không đủ) → camp nằm Chờ duyệt như cũ.
 * SỬA camp (13/12/2026, chủ site): BẬT → sửa xong duyệt + áp dụng ngay, không về Chờ duyệt. Camp đang TẠM DỪNG thì giữ
 * Tạm dừng (không tự chạy lại, khách bấm Tiếp tục khi muốn). Không qua được kiểm số dư/từ khoá → Chờ duyệt + báo lý do.
 * TẮT (mặc định) → y như hiện tại. Lưu usermeta sitetop_tu_duyet_camp = '1', áp dụng ngay.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'sitetop_khach_tu_duyet' ) ) {
    function sitetop_khach_tu_duyet( $uid ) {
        return (string) get_user_meta( (int) $uid, 'sitetop_tu_duyet_camp', true ) === '1';
    }
}

/* Gọi ngay sau khi camp của khách được tạo (customer-campaign-ajax.php). */
if ( ! function_exists( 'sitetop_tu_duyet_sau_tao' ) ) {
    function sitetop_tu_duyet_sau_tao( $camp_id, $customer_id ) {
        if ( ! $camp_id || ! sitetop_khach_tu_duyet( $customer_id ) ) return false;
        if ( ! function_exists( 'sitetop_approve_campaign' ) ) return false;
        $kq = sitetop_approve_campaign( (int) $camp_id, 0 );
        if ( is_wp_error( $kq ) ) {
            error_log( 'sitetop tu duyet camp #' . (int) $camp_id . ' khong duyet duoc: ' . $kq->get_error_message() );
            return false;
        }
        return true;
    }
}

/* Gọi sau khi khách lưu sửa camp và camp đang ở 'pending'. true = đã duyệt, chuỗi = lý do chưa duyệt được, false = khách không bật. */
if ( ! function_exists( 'sitetop_tu_duyet_sau_sua' ) ) {
    function sitetop_tu_duyet_sau_sua( $camp_id, $customer_id ) {
        if ( ! $camp_id || ! sitetop_khach_tu_duyet( $customer_id ) ) return false;
        if ( ! function_exists( 'sitetop_approve_campaign' ) ) return false;
        $kq = sitetop_approve_campaign( (int) $camp_id, 0 );
        if ( is_wp_error( $kq ) ) {
            error_log( 'sitetop tu duyet sua camp #' . (int) $camp_id . ' khong duyet duoc: ' . $kq->get_error_message() );
            return $kq->get_error_message();
        }
        return true;
    }
}

add_action( 'wp_ajax_sitetop_admin_tu_duyet', 'sitetop_ajax_admin_tu_duyet' );
if ( ! function_exists( 'sitetop_ajax_admin_tu_duyet' ) ) {
    function sitetop_ajax_admin_tu_duyet() {
        check_ajax_referer( 'sitetop_admin_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Không có quyền' );
        $uid = absint( $_POST['user_id'] ?? 0 );
        if ( ! $uid || ! get_userdata( $uid ) ) wp_send_json_error( 'Không tìm thấy tài khoản' );
        $bat = ! empty( $_POST['bat'] ) && (string) $_POST['bat'] === '1';
        if ( $bat ) update_user_meta( $uid, 'sitetop_tu_duyet_camp', '1' );
        else        delete_user_meta( $uid, 'sitetop_tu_duyet_camp' );
        wp_send_json_success( array( 'bat' => $bat ? 1 : 0 ) );
    }
}
