<?php
/* 28/11/2026 — bot_vuot_link bản mới gọi BÀN GIAO bằng header "mở trang" (Sec-Fetch-Dest=document),
   còn 3 cổng widget thì đã giả header giống widget thật. Chốt: bàn giao kiểu mở trang → dấu 'chac'
   cho phiên; xác minh / bắt giờ / xin mã đọc dấu và không cấp mã. */
$__bg_goc = dirname( __DIR__, 2 );
$__bg = (string) file_get_contents( $__bg_goc . '/includes/shortlink-ajax.php' );

// 1. Hàm nhận diện — chạy thật với các bộ header
$__bg_a = strpos( $__bg, "function sitetop_ban_giao_kieu_mo_trang()" );
assert_true( $__bg_a !== false, 'Co ham sitetop_ban_giao_kieu_mo_trang' );
$__bg_fn = substr( $__bg, $__bg_a, strpos( $__bg, "\n    }\n", $__bg_a ) + 6 - $__bg_a );
eval( str_replace( 'function sitetop_ban_giao_kieu_mo_trang()', 'function __bg_thu()', $__bg_fn ) );
$__bg_ca = array(
    array( 'same-origin', 'cors', 'empty', false, 'trang nhiem vu that (fetch ngam)' ),
    array( null, null, null, false, 'trinh duyet cu thieu header' ),
    array( 'same-site', 'cors', 'empty', false, 'same-site' ),
    array( 'cross-site', 'cors', 'empty', false, 'cross-site' ),
    array( 'none', 'cors', 'empty', false, 'none + cors' ),
    array( 'none', 'navigate', 'document', true, 'bot 28/11: none/navigate/document' ),
    array( 'same-origin', 'navigate', 'document', true, 'same-origin nhung mo trang' ),
    array( 'none', null, 'document', true, 'chi co Dest=document' ),
    array( null, 'navigate', null, true, 'chi co Mode=navigate' ),
    array( 'none', 'NAVIGATE', 'Document', true, 'chu hoa' ),
);
foreach ( $__bg_ca as $c ) {
    $_SERVER = array();
    if ( $c[0] !== null ) $_SERVER['HTTP_SEC_FETCH_SITE'] = $c[0];
    if ( $c[1] !== null ) $_SERVER['HTTP_SEC_FETCH_MODE'] = $c[1];
    if ( $c[2] !== null ) $_SERVER['HTTP_SEC_FETCH_DEST'] = $c[2];
    assert_equals( $c[3], __bg_thu(), 'Ban giao: ' . $c[4] );
}
$_SERVER = array();

// 2. Vị trí trong bàn giao: SAU khi chứng minh chủ phiên, TRƯỚC khi cấp dấu bàn giao; vẫn trả thành công
$__bg_h = strpos( $__bg, 'function sitetop_ajax_task_handoff()' );
$__bg_ht = substr( $__bg, $__bg_h, strpos( $__bg, "\n}\n", $__bg_h ) - $__bg_h );
$__bg_ok  = strpos( $__bg_ht, "wp_send_json_error('IP mismatch');" );
$__bg_dau = strpos( $__bg_ht, "set_transient( 'sitetop_nguongia_' . \$sid, 'chac', 2 * HOUR_IN_SECONDS );" );
$__bg_cap = strpos( $__bg_ht, "set_transient( 'sitetop_handoff_' . \$sid, time(), SITETOP_HANDOFF_TTL );" );
assert_true( $__bg_ok !== false && $__bg_dau !== false && $__bg_cap !== false && $__bg_ok < $__bg_dau && $__bg_dau < $__bg_cap,
    'Gan dau sau khi xac minh chu phien, truoc khi cap dau ban giao' );
assert_true( strpos( $__bg_ht, "sitetop_ban_giao_kieu_mo_trang() && (int) sitetop_get_option( 'nguon_gia_muc', 2 ) >= 2" ) !== false, 'Ton trong muc nguon_gia_muc' );
assert_true( substr_count( substr( $__bg_ht, $__bg_dau ), 'wp_send_json_error' ) === 0, 'Gan dau xong van tra thanh cong (khong lo luat)' );

// 3. Ba cổng đều đọc dấu phiên
foreach ( array( 'sitetop_ajax_get_code' => "chan_nguongia_cu', 'xinma'", 'sitetop_ajax_widget_start_timer' => "chan_nguongia_cu', 'batgio'" ) as $ham => $vet ) {
    $a = strpos( $__bg, 'function ' . $ham . '()' ); $t = substr( $__bg, $a, strpos( $__bg, "\n}\n", $a ) - $a );
    assert_true( strpos( $t, 'sitetop_nguon_gia_da_danh_dau( $sid )' ) !== false && strpos( $t, $vet ) !== false, $ham . ' doc dau phien' );
}
assert_true( strpos( $__bg, "if ( sitetop_nguon_gia_da_danh_dau( \$visit->session_id ) ) {\n        sitetop_ghi_vet( \$visit->session_id, 'chan_nguongia_cu', 'xacminh' );" ) !== false, 'Cong xac minh doc dau phien (khong cap url_matched)' );
