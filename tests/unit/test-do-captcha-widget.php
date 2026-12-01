<?php
/* 01/12/2026 — đo captcha widget: ghi tên miền nơi giải (hostname) + tuổi token; KHÔNG chặn thêm. */
$__cv = (string) file_get_contents( dirname( __DIR__, 2 ) . '/functions.php' );
assert_true( strpos( $__cv, "\$GLOBALS['sitetop_turnstile_ket_qua'] = is_array( \$body ) ? \$body : array();" ) !== false, 'Giu ket qua siteverify' );
$__cv_a = strpos( $__cv, 'function sitetop_ajax_widget_captcha()' );
$__cv_f = substr( $__cv, $__cv_a, strpos( $__cv, "\n}\n", $__cv_a ) - $__cv_a );
assert_true( strpos( $__cv_f, "'ts_host=' . ( \$_host !== '' ? \$_host : '-' ) . ' ts_tuoi=' . \$_tuoi" ) !== false, 'Ghi dau vet ten mien + tuoi' );
assert_true( strpos( $__cv_f, "isset( \$_kq['hostname'] ) ? preg_replace(" ) !== false, 'Loc ky tu ten mien truoc khi ghi' );
// Không đổi kết quả cổng: vẫn từ chối đúng khi captcha hỏng, vẫn ghi cờ khi đúng
assert_true( strpos( $__cv_f, "if ( ! \$_ts_ok ) {\n        wp_send_json_error( 'captcha_failed' );" ) !== false
          && strpos( $__cv_f, "set_transient( 'sitetop_captcha_ok_' . \$session_id, 1, 7200 );" ) !== false, 'Ket qua cong captcha giu nguyen' );
