<?php
/* 11/12/2026 — "Vị trí trên Google" (serp_page admin đặt) hiện cho khách: bảng Chiến dịch + popup chi tiết, chỉ camp từ khoá. */
$__sp_g = dirname( __DIR__, 2 );
$__sp_d = (string) file_get_contents( $__sp_g . '/page-customer-dashboard.php' );
$__sp_a = (string) file_get_contents( $__sp_g . '/includes/customer-campaign-ajax.php' );
assert_true( strpos( $__sp_d, "if(\$tt === 'keyword_search'): ?><div class=\"camp-serp\"" ) !== false, 'Bang chien dich khach hien vi tri (chi tu khoa)' );
assert_true( strpos( $__sp_d, "Vị trí trên Google: <strong style=\"color:var(--info)\">Trang ' + (parseInt(c.serp_page,10)||1)" ) !== false, 'Popup chi tiet hien vi tri' );
assert_true( strpos( $__sp_a, "'serp_page'       => max( 1, (int) ( \$c->serp_page ?? 1 ) )," ) !== false, 'get_campaign tra serp_page' );
/* Khách tự chọn vị trí khi tạo + sửa camp; lưu đúng cột serp_page admin đang đọc. */
assert_true( strpos( $__sp_d, '<select name="serp_page" class="cf-input" id="campSerpPage">' ) !== false, 'Form tao co o chon vi tri (mac dinh Trang 1 = option dau)' );
assert_true( strpos( $__sp_d, "fd.append('serp_page', document.getElementById('editCampSerp').value)" ) !== false, 'Khung sua gui vi tri' );
assert_true( strpos( $__sp_a, "'serp_page'              => ( \$task_type === 'keyword_search' ) ? max( 1, min( 10, intval( \$_POST['serp_page'] ?? 1 ) ) ) : 1," ) !== false, 'Tao camp luu serp_page (1-10, Direct = 1)' );
assert_true( strpos( $__sp_a, "\$data['serp_page'] = max( 1, min( 10, intval( \$_POST['serp_page'] ) ) );" ) !== false, 'Sua camp luu serp_page' );
