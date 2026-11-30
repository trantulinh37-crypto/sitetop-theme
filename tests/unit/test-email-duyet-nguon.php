<?php
/* 30/11/2026 — email báo user khi admin DUYỆT nguồn file gốc (không gửi khi từ chối), gửi sau phản hồi, có công tắc. */
$__dn_goc = dirname( __DIR__, 2 );
$__dn_sa = (string) file_get_contents( $__dn_goc . '/includes/source-approval.php' );
$__dn_em = (string) file_get_contents( $__dn_goc . '/includes/email-notifications.php' );
$__dn_st = (string) file_get_contents( $__dn_goc . '/includes/admin/tabs/tab-settings.php' );
assert_true( strpos( $__dn_sa, "do_action( 'sitetop_source_reviewed', \$user_id, \$decision, \$note, \$touched, \$texts );" ) !== false, 'Hook truyen kem noi dung nguon vua xu ly' );
assert_true( strpos( $__dn_sa, "add_action( 'sitetop_source_reviewed', 'sitetop_hen_email_duyet_nguon', 10, 5 );" ) !== false, 'Lang nghe hook voi du 5 tham so' );
$__dn_a = strpos( $__dn_sa, 'function sitetop_hen_email_duyet_nguon(' );
$__dn_h = substr( $__dn_sa, $__dn_a, strpos( $__dn_sa, "\n}\n", $__dn_a ) - $__dn_a );
assert_true( strpos( $__dn_h, "sitetop_get_option( 'email_source_approved', 1 )" ) !== false && strpos( $__dn_h, "sitetop_get_option( 'email_source_rejected', 1 )" ) !== false, 'Hai cong tac rieng: duyet / tu choi' );
assert_true( strpos( $__dn_h, 'sitetop_send_source_rejected_email( $user_id, $texts, $note );' ) !== false, 'Tu choi gui kem ly do' );
assert_true( strpos( $__dn_em, 'function sitetop_send_source_rejected_email(' ) !== false && strpos( $__dn_em, 'esc_html( $ly_do )' ) !== false, 'Ham email tu choi, ly do duoc escape' );
assert_true( strpos( $__dn_st, 'name="email_source_rejected"' ) !== false, 'Cong tac Nguon bi tu choi trong Cai dat' );
assert_true( strpos( $__dn_h, "add_action( 'shutdown'" ) !== false && strpos( $__dn_h, 'litespeed_finish_request' ) !== false, 'Gui sau khi tra phan hoi (khong bat admin cho)' );
assert_true( strpos( $__dn_em, 'function sitetop_send_source_approved_email(' ) !== false
          && strpos( $__dn_em, "if ( ! \$u || ! is_email( \$u->user_email ) ) return false;" ) !== false, 'Ham gui email, bo qua user khong co email hop le' );
assert_true( strpos( $__dn_em, "esc_html( \$t )" ) !== false, 'Noi dung nguon duoc escape' );
assert_true( strpos( $__dn_st, "'email_source_approved'" ) !== false && strpos( $__dn_st, 'name="email_source_approved"' ) !== false, 'Co cong tac trong Cai dat → Email' );
