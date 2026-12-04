<?php
/* 04/12/2026 — vùng 2 (Bypass) không trừ tiền khách, kể cả ở chốt sớm lúc cấp mã; dấu sitetop_vung2_ giữ kết luận. */
$__v2 = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-verification.php' );
$__v2a = strpos( $__v2, "\$verify_traffic_type = \$visit->traffic_type ?? '1step';" );
$__v2t = substr( $__v2, $__v2a, 2600 );
assert_true( strpos( $__v2t, "if ( \$verify_traffic_type !== 'nocode' ) {" ) !== false, 'Vung 2 xet ca o chot som (khong phu thuoc should_pay_reward)' );
assert_true( strpos( $__v2t, "if ( \$should_pay_reward && \$verify_traffic_type !== 'nocode' ) {" ) === false, 'Bo dieu kien cu chi xet khi tra thuong' );
assert_true( strpos( $__v2t, "\$elapsed < \$onsite || get_transient( 'sitetop_vung2_' . \$session_id )" ) !== false, 'Dau vung 2 giu ket luan cho lan go ma sau' );
assert_true( strpos( $__v2t, "sitetop_get_option( 'bypass_khach_muc', 1 ) >= 2 )" ) !== false, 'Mac dinh muc 1 (chu site: chi cat thuong user)' );
assert_true( strpos( $__v2t, "\$should_pay_customer = false;\n                \$chan_nguon_gia      = true;" ) !== false, 'Khong tru khach + chot rejected' );
assert_true( strpos( $__v2, '$chan_nguon_gia = false;' ) < $__v2a, 'Bien chan_nguon_gia khai bao truoc' );
