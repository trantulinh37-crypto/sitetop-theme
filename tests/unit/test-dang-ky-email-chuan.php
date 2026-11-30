<?php
/* 30/11/2026 — form đăng ký kiểm email cùng chuẩn với PHPMailer (FILTER_VALIDATE_EMAIL), vd "zxcvb.@gmail.com". */
$__em = (string) file_get_contents( dirname( __DIR__, 2 ) . '/page-register.php' );
$__em_dk = "} elseif ( ! is_email( \$email ) || filter_var( \$email, FILTER_VALIDATE_EMAIL ) === false ) {";
assert_true( strpos( $__em, $__em_dk ) !== false, 'Form dang ky co kiem FILTER_VALIDATE_EMAIL' );
assert_true( strpos( $__em, $__em_dk ) > strpos( $__em, "\$error = 'Vui lòng điền đầy đủ thông tin';" )
          && strpos( $__em, $__em_dk ) < strpos( $__em, 'wp_create_user(' ), 'Kiem truoc khi tao tai khoan' );
// Hành vi của điều kiện (phần filter_var — phần is_email là của WordPress, giữ như cũ)
$__em_ca = array(
    'zxcvb.@gmail.com' => false, '.abc@gmail.com' => false, 'a..b@gmail.com' => false, 'abc@gmail' => true /* is_email chặn: thiếu dấu chấm tên miền */,
    'abc @gmail.com' => false, 'abc@@gmail.com' => false,
    'nguyenvana@gmail.com' => true, 'nguyen.van.a@gmail.com' => true, 'a+1@gmail.com' => true, 'abc_123@yahoo.com.vn' => true, 'ABC@Gmail.COM' => true,
);
foreach ( $__em_ca as $e => $ok ) {
    if ( $e === 'abc@gmail' ) continue;
    assert_equals( $ok, filter_var( $e, FILTER_VALIDATE_EMAIL ) !== false, 'FILTER_VALIDATE_EMAIL: ' . $e );
}
