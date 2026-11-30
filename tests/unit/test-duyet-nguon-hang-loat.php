<?php
/* 30/11/2026 — tab Duyệt nguồn: thao tác hàng loạt. Chờ duyệt: Duyệt/Xoá nguồn; Từ chối: Xoá nguồn;
   Chưa khai báo: xoá TÀI KHOẢN có chốt (gõ XOA, bỏ admin/khách/pool cầu nối/đã khai nguồn/còn tiền). */
$__hl_goc = dirname( __DIR__, 2 );
$__hl_sa  = (string) file_get_contents( $__hl_goc . '/includes/source-approval.php' );
$__hl_tab = (string) file_get_contents( $__hl_goc . '/includes/admin/tabs/tab-sources.php' );
$__hl_eh  = (string) file_get_contents( $__hl_goc . '/includes/email-hang-loat.php' );
$__hl_a = strpos( $__hl_sa, 'function sitetop_admin_xoa_user_chua_khai(' );
$__hl_x = substr( $__hl_sa, $__hl_a, strpos( $__hl_sa, "\n}\n", $__hl_a ) - $__hl_a );
foreach ( array(
    "if ( ! current_user_can( 'manage_options' ) )" => 'Chi quan tri vien',
    "user_can( \$uid, 'manage_options' )" => 'Bo admin',
    "in_array( 'customer', (array) \$u->roles, true )" => 'Bo khach hang',
    "\$uid === (int) sitetop_cn_pool_user_id()" => 'Bo tai khoan pool cau noi',
    "|| sitetop_get_source_items( \$uid ) )" => 'Bo user co nguon kieu cu',
    "sitetop_admin_so_du( \$uid ) > 0" => 'Bo user con so du',
    "sitetop_admin_co_lenh_cho( \$uid ) > 0" => 'Bo user con lenh rut',
    "sitetop_admin_do_delete_user( \$uid )" => 'Xoa qua ham chung (giu so tien)',
) as $can => $ten ) assert_true( strpos( $__hl_x, $can ) !== false, 'Xoa user chua khai: ' . $ten );
assert_true( strpos( $__hl_tab, "trim( (string) ( \$_POST['src_xac_nhan'] ?? '' ) ) !== 'XOA'" ) !== false, 'Phai go XOA moi xoa tai khoan' );
assert_true( strpos( $__hl_tab, "wp_verify_nonce( \$_POST['_wpnonce'] ?? '', 'sitetop_src_bulk' )" ) !== false, 'Hang loat co nonce rieng' );
assert_true( strpos( $__hl_tab, "if ( ! in_array( \$per_page, array( 20, 50, 100 ), true ) ) \$per_page = 20;" ) !== false, 'So dong moi trang khong bao gio = 0 (loi chia 0 da gap khi thu)' );
assert_true( strpos( $__hl_tab, "( \$filter === 'pending' && \$ist === 'pending' ) || ( \$filter === 'rejected' && \$ist === 'rejected' )" ) !== false, 'O tich chi o nguon cho (tab Cho duyet) / bi tu choi (tab Tu choi)' );
assert_true( strpos( $__hl_sa, "if ( ! preg_match( '/^(" ) !== false && strpos( $__hl_sa, ":([A-Za-z0-9_" ) !== false, 'Kiem dinh dang user:item' );
assert_true( strpos( $__hl_eh, "if ( \$pool && (int) \$r->ID === \$pool ) continue;" ) !== false, 'Email hang loat bo tai khoan pool cau noi' );
