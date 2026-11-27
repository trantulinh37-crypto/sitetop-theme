<?php
/* 27/11/2026 — cron 5 phút tính sẵn số nặng của admin (Tổng quan, Visits, Rút tiền).
   1. Bốn hàm tính chạy ĐÚNG câu SQL cũ (chép nguyên văn từ bản trước khi tách).
   2. Không có admin dùng trong 30 phút → cron KHÔNG chạy câu nào; có → đặt 4 khoá sitetop_sl_*, hạn 15 phút.
   3. Lỗi CSDL ở vi_the (null) → giữ số cũ. 4. Tab gọi đúng hàm + khoá cũ; Rút tiền dùng chung số ov_user_kiem. */
$__la_goc = dirname( __DIR__, 2 );
$__la_ad  = (string) file_get_contents( $__la_goc . '/includes/admin-dashboard.php' );
$__la_cat = function ( $ten ) use ( $__la_ad ) {
    $a = strpos( $__la_ad, 'function ' . $ten . '(' );
    return $a === false ? '' : substr( $__la_ad, $a, strpos( $__la_ad, "\n}\n", $a ) + 2 - $a );
};
$__la_ma = '';
foreach ( array( 'sitetop_tinh_ov_tong_view', 'sitetop_tinh_ov_khach_tra', 'sitetop_tinh_ov_user_kiem', 'sitetop_tinh_vi_the', 'sitetop_lam_am_so_lieu_admin' ) as $t ) {
    $x = $__la_cat( $t ); assert_true( $x !== '', 'Tim thay ham ' . $t ); $__la_ma .= $x . "\n";
}
assert_true( strpos( $__la_ad, "add_action( 'sitetop_5min_cron', 'sitetop_lam_am_so_lieu_admin', 99 );" ) !== false, 'Gan vao cron 5 phut' );
assert_true( strpos( $__la_ad, "set_transient( 'sitetop_admin_dang_dung', 1, 30 * MINUTE_IN_SECONDS )" ) !== false, 'Danh dau admin dang dung 30 phut' );

$__la_ban = <<<'BAN'
<?php
define( 'MINUTE_IN_SECONDS', 60 );
$T = array(); $TTL = array(); $SQL = array(); $VI_NULL = false;
function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['T'] ) ? $GLOBALS['T'][ $k ] : false; }
function set_transient( $k, $v, $s ) { $GLOBALS['T'][ $k ] = $v; $GLOBALS['TTL'][ $k ] = $s; return true; }
function sitetop_current_time() { return '2026-11-27 12:00:00'; }
function sitetop_get_visit_expiry_seconds() { return 600; }
class W { public $prefix = 'wp_';
  function get_var( $q ) { $GLOBALS['SQL'][] = $q; return '7'; }
  function prepare( $q, $a ) { return str_replace( '%s', "'" . $a . "'", $q ); }
  function get_row( $q ) { $GLOBALS['SQL'][] = $q; return $GLOBALS['VI_NULL'] ? null : (object) array( 'total' => 3 ); } }
$wpdb = new W();
eval( file_get_contents( $argv[1] ) );
$n = function ( $s ) { return preg_replace( '/\s+/', ' ', trim( $s ) ); };
$o = array();
$o['khong_ai'] = array( sitetop_lam_am_so_lieu_admin(), count( $SQL ) );
$T['sitetop_admin_dang_dung'] = 1;
$o['co_admin'] = array( sitetop_lam_am_so_lieu_admin(), array_map( $n, $SQL ), $TTL, array_keys( $T ) );
$T['sitetop_sl_vi_the'] = 'CU'; $VI_NULL = true; sitetop_lam_am_so_lieu_admin();
$o['vi_loi'] = $T['sitetop_sl_vi_the'];
echo json_encode( $o );
BAN;
$__la_f1 = sys_get_temp_dir() . '/st-la-ham-' . getmypid() . '.php';
$__la_f2 = sys_get_temp_dir() . '/st-la-ban-' . getmypid() . '.php';
file_put_contents( $__la_f1, $__la_ma ); file_put_contents( $__la_f2, $__la_ban );
$__la_r = (string) shell_exec( 'php ' . escapeshellarg( $__la_f2 ) . ' ' . escapeshellarg( $__la_f1 ) . ' 2>&1' );
@unlink( $__la_f1 ); @unlink( $__la_f2 );
$L = json_decode( trim( $__la_r ), true );
assert_true( is_array( $L ), 'Chay duoc ham lam am. Ra: ' . substr( $__la_r, 0, 400 ) );
if ( is_array( $L ) ) {
    assert_equals( array( false, 0 ), $L['khong_ai'], 'Khong co admin dung → khong chay cau SQL nao' );
    assert_equals( true, $L['co_admin'][0], 'Co admin dung → tinh san' );
    assert_equals( array(
        "SELECT COUNT(*) FROM wp_sitetop_shortlink_visits WHERE (step='verified' OR customer_paid=1)",
        "SELECT GREATEST(0, -COALESCE(SUM(amount),0)) FROM wp_sitetop_customer_transactions WHERE type='campaign_view'",
        "SELECT COALESCE(SUM(amount),0) FROM wp_sitetop_transactions WHERE type='shortlink_reward'",
        "SELECT COUNT(*) as total, SUM(CASE WHEN step='verified' OR customer_paid=1 THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN step != 'verified' AND step <> 'rejected' AND verified_at IS NULL AND reward_paid = 0 AND created_at <= '2026-11-27 11:50:00' THEN 1 ELSE 0 END) as expired, SUM(CASE WHEN is_bypass=1 THEN 1 ELSE 0 END) as bypass FROM wp_sitetop_shortlink_visits",
    ), $L['co_admin'][1], 'Bon cau SQL y het ban cu (vi_the: moc het han = gio VN - thoi han luot)' );
    assert_equals( array( 'sitetop_sl_ov_tong_view' => 900, 'sitetop_sl_ov_khach_tra' => 900, 'sitetop_sl_ov_user_kiem' => 900, 'sitetop_sl_vi_the' => 900 ), $L['co_admin'][2], 'Dat 4 khoa cu, han 15 phut (> chu ky cron)' );
    assert_equals( 'CU', $L['vi_loi'], 'Loi CSDL o vi_the → giu so cu' );
}
$__la_ov = (string) file_get_contents( $__la_goc . '/includes/admin/tabs/tab-overview.php' );
$__la_vi = (string) file_get_contents( $__la_goc . '/includes/admin/tabs/tab-visits.php' );
$__la_wd = (string) file_get_contents( $__la_goc . '/includes/admin/tabs/tab-withdrawals.php' );
assert_true( strpos( $__la_ov, "sitetop_so_lieu_admin( 'ov_tong_view', 600, 'sitetop_tinh_ov_tong_view' )" ) !== false
          && strpos( $__la_ov, "sitetop_so_lieu_admin( 'ov_khach_tra', 600, 'sitetop_tinh_ov_khach_tra' )" ) !== false
          && strpos( $__la_ov, "sitetop_so_lieu_admin( 'ov_user_kiem', 600, 'sitetop_tinh_ov_user_kiem' )" ) !== false, 'Tong quan goi dung ham + khoa' );
assert_true( strpos( $__la_vi, "sitetop_so_lieu_admin( 'vi_the', 300, 'sitetop_tinh_vi_the' )" ) !== false, 'Visits goi dung ham + khoa' );
assert_true( strpos( $__la_wd, "sitetop_so_lieu_admin( 'ov_user_kiem', 600, 'sitetop_tinh_ov_user_kiem' )" ) !== false
          && strpos( $__la_wd, "FROM {\$prefix}transactions WHERE type='shortlink_reward'" ) === false, 'Rut tien dung chung so giu, khong quet lai' );
