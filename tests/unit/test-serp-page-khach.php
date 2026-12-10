<?php
/* 11/12/2026 — "Vị trí trên Google" (serp_page admin đặt) hiện cho khách: bảng Chiến dịch + popup chi tiết, chỉ camp từ khoá. */
$__sp_g = dirname( __DIR__, 2 );
$__sp_d = (string) file_get_contents( $__sp_g . '/page-customer-dashboard.php' );
$__sp_a = (string) file_get_contents( $__sp_g . '/includes/customer-campaign-ajax.php' );
assert_true( strpos( $__sp_d, "if(\$tt === 'keyword_search'): ?><div class=\"camp-serp\"" ) !== false, 'Bang chien dich khach hien vi tri (chi tu khoa)' );
assert_true( strpos( $__sp_d, "Vị trí trên Google: <strong style=\"color:var(--info)\">Trang ' + (parseInt(c.serp_page,10)||1)" ) !== false, 'Popup chi tiet hien vi tri' );
assert_true( strpos( $__sp_a, "'serp_page'       => max( 1, (int) ( \$c->serp_page ?? 1 ) )," ) !== false, 'get_campaign tra serp_page' );
