<?php
/* 06/12/2026 — user báo "không dùng ẩn danh mà bị chặn".
   1) Widget KHÔNG còn so hạn mức với 2× bộ nhớ JS (máy sắp đầy đĩa bị coi là ẩn danh) — ngưỡng 240 MB.
   2) Trang nhiệm vụ: Chrome/Edge (dò bằng đo thời gian) phải ra ẩn danh HAI lần mới khoá.
   3) Máy chủ ghi nhật ký khoá / lệch / tự gỡ. */
$__ad_g = dirname( __DIR__, 2 );
$__ad_w = (string) file_get_contents( $__ad_g . '/widget.js.php' );
assert_true( strpos( $__ad_w, 'cb(quotaMib<limitMib)' ) === false, 'Widget bo phep so 2x heap' );
assert_true( strpos( $__ad_w, 'cb(quotaMib>0&&quotaMib<240)' ) !== false, 'Widget nguong 240 MB' );
$__ad_p = (string) file_get_contents( $__ad_g . '/page-unlock.php' );
assert_true( strpos( $__ad_p, "if(_lanDo >= 3){ _stChanAnDanh('thuvien3', _tr); return; }" ) !== false, 'Trang nhiem vu: Chrome phai ra an danh 3 lan moi khoa' );
assert_true( strpos( $__ad_p, "_stChanAnDanh('thuvien2'" ) === false, 'Khong con khoa sau 2 lan' );
assert_true( strpos( $__ad_p, "fd.append('cach', 'lan' + (lan || 2));" ) !== false, 'Lech ghi lan do' );
assert_true( strpos( $__ad_p, "if(!_laDoGio){ _stChanAnDanh('thuvien', _tr); return; }" ) !== false, 'Safari/Firefox van khoa ngay' );
assert_true( strpos( $__ad_p, "fd.append('han_mb', String(_stHanMb));" ) !== false, 'Gui han muc kem bao an danh' );
$__ad_a = (string) file_get_contents( $__ad_g . '/includes/shortlink-ajax.php' );
assert_true( strpos( $__ad_a, "sitetop_an_danh_ghi( 'khoa', \$sid );" ) !== false, 'Ghi nhat ky khi khoa' );
assert_true( strpos( $__ad_a, "add_action('wp_ajax_nopriv_sitetop_lech_an_danh'" ) !== false, 'Co endpoint lech' );
assert_true( strpos( $__ad_a, "sitetop_an_danh_ghi( 'tugo' );" ) !== false, 'Ghi nhat ky tu go' );
assert_true( strpos( $__ad_a, "update_option( 'sitetop_nhat_ky_an_danh', \$nk, false );" ) !== false, 'Nhat ky khong autoload' );
assert_true( strpos( $__ad_a, "array_slice( \$nk, -2000 )" ) !== false, 'Nhat ky giu 2000 dong' );
