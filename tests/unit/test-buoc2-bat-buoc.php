<?php
/* 04/12/2026 — camp 2 bước: cổng cấp mã đòi dấu "xong bước 1" (sitetop_b1xong_ = mốc giờ) + đủ buoc2_giay giây.
   buoc2_bat_buoc: 0 tắt, 1 chỉ ghi vết b2thieu, 2 chặn. */
$__b2f = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-functions.php' );
$__b2a = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
$__b2g = strpos( $__b2f, 'function sitetop_get_widget_code(' );
$__b2t = substr( $__b2f, $__b2g, strpos( $__b2f, "\n}\n", $__b2g ) - $__b2g );
$__k  = strpos( $__b2t, "( \$visit->traffic_type ?? '' ) === '2step'" );
assert_true( $__k !== false, 'Cong cap ma co chot camp 2 buoc' );
assert_true( $__k > strpos( $__b2t, "if ( ! \$is_nocode ) {" ), 'Chot nam trong nhanh khong-nocode' );
assert_true( $__k < strpos( $__b2t, '$code = sitetop_generate_visit_verify_code()' ), 'Chot dat TRUOC khi sinh ma' );
assert_true( $__k > strpos( $__b2t, 'if ( $visit->verify_code ) {' ), 'Ma da cap (macu) khong bi chot lai' );
assert_true( strpos( $__b2t, "sitetop_get_option( 'buoc2_bat_buoc', 2 )" ) !== false, 'Mac dinh muc 2 (chan)' );
assert_true( strpos( $__b2t, "sitetop_get_option( 'buoc2_giay', 10 )" ) !== false, 'Doi 10 giay sau moc vao buoc 2' );
assert_true( strpos( $__b2t, "if ( \$b2_muc >= 2 ) {" ) !== false && strpos( $__b2t, "return new WP_Error( 'can_buoc2'" ) !== false, 'Muc 2 moi chan' );
assert_true( strpos( $__b2t, "get_transient( 'sitetop_vaob2_' . \$session_id )" ) !== false, 'Doi moc vao buoc 2' );
assert_true( strpos( $__b2a, "set_transient( 'sitetop_b1xong_' . \$sid, time(), 2 * HOUR_IN_SECONDS );" ) !== false, 'b1xong luu moc gio' );
assert_true( strpos( $__b2a, "set_transient( 'sitetop_b1xong_' . \$sid, 1," ) === false, 'Khong con dat b1xong = 1' );
