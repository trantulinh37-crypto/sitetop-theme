<?php
/* 02/12/2026 — captcha "Lấy mã" chỉ ở bước 1; trang bước 2 không bắt giải lại. */
$__b2 = (string) file_get_contents( dirname( __DIR__, 2 ) . '/widget.js.php' );
assert_true( strpos( $__b2, 'if(!C.tsKey||state.captchaToken||state.step2Mode){' ) !== false, 'Buoc 2 bo qua khung captcha, chay thang dong ho' );
assert_true( strpos( $__b2, 'state.step2Mode=true;   // chan trackUrlMatch' ) !== false, 'Trang buoc 2 bat co step2Mode' );
// Server vẫn đòi cờ captcha của phiên ở cổng xin mã (không nới phía server)
$__b2s = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
assert_true( strpos( $__b2s, "if ( get_transient( 'sitetop_captcha_ok_' . \$sid ) )         return 0;" ) !== false, 'Server van kiem co captcha_ok cua phien' );
