<?php
/* 09/12/2026 — chủ site: "nếu khách không bị trừ tiền thì view không được +".
   Mọi câu đếm view/lượt hoàn thành chỉ đếm customer_paid=1 (bỏ "step='verified' OR"), để ô
   Traffic/ngày, hạn mức ngày, Đã chạy (cron) và trang khách khớp đúng số lượt khách bị trừ tiền.
   Lượt 'verified' mà customer_paid=0 không bao giờ được trả thưởng user (đo production 09/12). */
$__dv_goc = dirname( __DIR__, 2 );
$__dv_sai = array();
$__dv_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $__dv_goc, FilesystemIterator::SKIP_DOTS ) );
foreach ( $__dv_it as $__dv_f ) {
    $__dv_p = $__dv_f->getPathname();
    if ( substr( $__dv_p, -4 ) !== '.php' || strpos( $__dv_p, '/tests/' ) !== false || strpos( $__dv_p, '/vendor/' ) !== false || strpos( $__dv_p, '/node_modules/' ) !== false ) continue;
    $__dv_s = (string) file_get_contents( $__dv_p );
    if ( preg_match_all( "/step\s*=\s*'verified'\s+OR\s+(\w+\.)?customer_paid/", $__dv_s, $__dv_m ) ) $__dv_sai[] = substr( $__dv_p, strlen( $__dv_goc ) + 1 ) . ' x' . count( $__dv_m[0] );
}
assert_equals( array(), $__dv_sai, 'Khong con cau dem view kieu (verified HOAC khach da tra) — chi dem customer_paid=1' );
$__dv_tab = (string) file_get_contents( $__dv_goc . '/includes/admin/tabs/tab-campaigns.php' );
assert_true( strpos( $__dv_tab, "customer_paid=1" ) !== false, 'Tab chien dich: o Hom nay dem customer_paid=1' );
$__dv_cron = (string) file_get_contents( $__dv_goc . '/includes/cron-cleanup.php' );
assert_true( strpos( $__dv_cron, "WHERE campaign_id = kc.id AND customer_paid = 1)" ) !== false, 'Cron Da chay dem customer_paid = 1' );
$__dv_ver = (string) file_get_contents( $__dv_goc . '/includes/shortlink-verification.php' );
assert_true( substr_count( $__dv_ver, "AND customer_paid = 1 AND DATE(created_at) = %s" ) >= 2, 'Han muc ngay (shortlink-verification) dem customer_paid = 1' );
/* Chủ site 09/12: "qua 00h reset traffic/ngày thì Đã chạy không được thay đổi gì" — cron chỉ nâng, không hạ. */
assert_true( strpos( $__dv_cron, "completed = GREATEST(kc.completed, (SELECT COUNT(*) FROM {\$p}shortlink_visits WHERE campaign_id = kc.id AND customer_paid = 1)" ) !== false,
    'Cron dong bo Da chay: GREATEST(kc.completed, ...) — khong bao gio ha cot completed' );
/* 09/12/2026 — lượt đã trừ tiền ở lần chốt sớm không được ghi đè cờ customer_paid về 0 ở lần gõ mã bị chặn. */
assert_true( strpos( $__dv_ver, "'customer_paid'   => ( \$customer_paid || \$already_charged || (int) \$locked->customer_paid === 1 ) ? 1 : 0," ) !== false,
    'verify_and_pay giu co customer_paid=1 cua lan chot som' );
