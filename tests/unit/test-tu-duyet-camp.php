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

/* 13/12/2026 — SỬA camp cũng tự duyệt khi khách được bật. Chạy thật hàm sau_sua với approve giả. */
$__td_i = strpos( $__td_m, 'function sitetop_tu_duyet_sau_sua(' );
assert_true( $__td_i !== false, 'Co ham tu duyet sau sua' );
$__td_fn = substr( $__td_m, (int) $__td_i, strpos( $__td_m, "\n    }\n", (int) $__td_i ) + 6 - $__td_i );
$__td_ban = '<?php class WP_Error{ function get_error_message(){ return "Số dư không đủ"; } } function is_wp_error($x){ return $x instanceof WP_Error; }
function sitetop_khach_tu_duyet($u){ return $u===1; } function sitetop_approve_campaign($c,$a){ $GLOBALS["goi"][]=$c; return $c===9 ? new WP_Error : true; }
ini_set("error_log","/dev/null"); ' . $__td_fn . '
echo json_encode(array(sitetop_tu_duyet_sau_sua(5,1),sitetop_tu_duyet_sau_sua(5,2),sitetop_tu_duyet_sau_sua(9,1),$GLOBALS["goi"]));';
$__td_tmp = tempnam( sys_get_temp_dir(), 'td' ) . '.php'; file_put_contents( $__td_tmp, $__td_ban );
$__td_kq = json_decode( (string) shell_exec( 'php ' . escapeshellarg( $__td_tmp ) ), true ); @unlink( $__td_tmp );
assert_equals( array( true, false, 'Số dư không đủ', array( 5, 9 ) ), $__td_kq, 'Bat: duyet; tat: khong goi duyet; loi: tra ly do' );
$__td_e = substr( $__td_a, strpos( $__td_a, "add_action( 'wp_ajax_sitetop_customer_edit_campaign'" ) );
$__td_e = substr( $__td_e, 0, strpos( $__td_e, "\n});" ) );
assert_true( strpos( $__td_e, "! ( \$_tu_duyet && \$campaign->status === 'paused' )" ) !== false, 'Camp tam dung cua khach tu duyet giu tam dung' );
assert_true( strpos( $__td_e, "'customer_orders', \$order_data" ) < strpos( $__td_e, 'sitetop_tu_duyet_sau_sua( $campaign_id, $user_id )' ), 'Duyet SAU khi dong bo don hang' );
assert_true( strpos( $__td_e, "\$_POST['tu_duyet']" ) === false, 'Khong tin co do trinh duyet gui' );
assert_true( strpos( $__td_e, "'Đã cập nhật. Chiến dịch chuyển về Chờ duyệt.'" ) !== false, 'Khach khong bat: giu thong bao cu' );
$__td_p = (string) file_get_contents( $__td_g . '/page-customer-dashboard.php' );
assert_true( strpos( $__td_p, "(changed && !_editOriginal.tu_duyet) ? 'block' : 'none'" ) !== false && strpos( $__td_p, 'if (!_editOriginal.tu_duyet && newDaily !== _editOriginal.daily_traffic' ) !== false, 'Giao dien: khach tu duyet khong bi bao phai duyet lai' );
