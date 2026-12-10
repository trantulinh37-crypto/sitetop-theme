<?php
/* 10/12/2026 — nút Bật/Tắt tự động duyệt camp theo từng khách hàng. */
$__td_g = dirname( __DIR__, 2 );
$__td_m = (string) file_get_contents( $__td_g . '/includes/tu-duyet-camp.php' );
$__td_a = (string) file_get_contents( $__td_g . '/includes/customer-campaign-ajax.php' );
$__td_t = (string) file_get_contents( $__td_g . '/includes/admin/tabs/tab-customers.php' );
$__td_f = (string) file_get_contents( $__td_g . '/functions.php' );
assert_true( strpos( $__td_f, "'tu-duyet-camp'," ) !== false, 'functions.php nap module tu-duyet-camp' );
assert_true( strpos( $__td_m, "get_user_meta( (int) \$uid, 'sitetop_tu_duyet_camp', true ) === '1'" ) !== false, 'Luu rieng tung tai khoan (usermeta)' );
assert_true( strpos( $__td_m, 'sitetop_approve_campaign( (int) $camp_id, 0 )' ) !== false, 'Duyet bang dung ham admin duyet (kiem tu khoa, so du)' );
assert_true( strpos( $__td_m, "check_ajax_referer( 'sitetop_admin_nonce', 'nonce' )" ) !== false && strpos( $__td_m, "current_user_can( 'manage_options' )" ) !== false, 'AJAX chi admin' );
assert_true( strpos( $__td_a, "sitetop_tu_duyet_sau_tao( \$new_campaign_id, \$user_id );" ) !== false && strpos( $__td_a, "Chiến dịch đã được tạo và tự động duyệt" ) !== false, 'Tao camp xong goi tu duyet + bao khach' );
/* Insert camp vẫn là 'pending' — chỉ duyệt SAU khi tạo, khách tắt thì y như cũ. */
assert_true( substr_count( $__td_a, "'status'                 => 'pending'," ) === 1, 'Camp van tao o trang thai pending' );
assert_true( strpos( $__td_t, 'onclick="tuDuyetDoi(this,' ) !== false && strpos( $__td_t, 'function tuDuyetDoi(b, uid)' ) !== false, 'Nut bat/tat o tab Khach hang' );
