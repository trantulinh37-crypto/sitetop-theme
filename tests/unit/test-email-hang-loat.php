<?php
/* 30/11/2026 — gửi email hàng loạt cho User: chỉ subscriber (bỏ customer/admin/bị khoá), hàng đợi, hạn mức/ngày. */
$__eh_goc = dirname( __DIR__, 2 );
$__eh = (string) file_get_contents( $__eh_goc . '/includes/email-hang-loat.php' );
$__eh_fn = (string) file_get_contents( $__eh_goc . '/functions.php' );
$__eh_tab = (string) file_get_contents( $__eh_goc . '/includes/admin/tabs/tab-email-user.php' );
assert_true( strpos( $__eh_fn, "'email-hang-loat'," ) !== false, 'Nap module email-hang-loat' );
assert_true( strpos( $__eh_fn, "'sitetop-email-user'" ) !== false && strpos( $__eh_fn, "tab-email-user.php" ) !== false, 'Co menu Gui email' );
assert_true( strpos( $__eh, "'%\"subscriber\"%', '%\"customer\"%', '%\"administrator\"%'" ) !== false, 'Chi subscriber, bo customer va admin' );
assert_true( strpos( $__eh, "b.meta_key = 'sitetop_banned'" ) !== false, 'Bo tai khoan bi khoa' );
assert_true( strpos( $__eh, "sitetop_get_option( 'ehl_toi_da_ngay', SITETOP_EHL_MAC_DINH_NGAY )" ) !== false
          && strpos( $__eh, "define( 'SITETOP_EHL_MAC_DINH_NGAY', 150 )" ) !== false, 'Han muc ngay mac dinh 150 (hai site chung Brevo)' );
assert_true( strpos( $__eh, "add_action( 'sitetop_5min_cron', 'sitetop_ehl_chay_lo', 60 );" ) !== false, 'Gui dan theo cron 5 phut' );
assert_true( strpos( $__eh, "update_option( SITETOP_EHL_DOT, \$dot, false );                    // ghi sau MỖI email" ) !== false, 'Ghi tien do sau moi email (khong gui trung)' );
assert_true( strpos( $__eh, "wp_kses_post( (string) \$noi_dung )" ) !== false, 'Noi dung loc qua wp_kses_post' );
assert_true( strpos( $__eh_tab, "current_user_can( 'manage_options' )" ) !== false && strpos( $__eh_tab, "wp_verify_nonce( \$_POST['_wpnonce'] ?? '', 'sitetop_ehl' )" ) !== false, 'Tab chi admin, co nonce' );
