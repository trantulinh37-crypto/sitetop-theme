<?php
/* 30/11/2026 — admin xoá được nguồn ĐÃ BỊ TỪ CHỐI (chỉ loại đó), không báo Telegram "User vừa xoá". */
$__xn_goc = dirname( __DIR__, 2 );
$__xn_sa = (string) file_get_contents( $__xn_goc . '/includes/source-approval.php' );
$__xn_tab = (string) file_get_contents( $__xn_goc . '/includes/admin/tabs/tab-sources.php' );
assert_true( strpos( $__xn_sa, 'function sitetop_admin_delete_rejected_source(' ) !== false, 'Co ham admin xoa nguon bi tu choi' );
assert_true( strpos( $__xn_sa, "if ( ! in_array( \$found['status'] ?? 'pending', array( 'rejected', 'pending' ), true ) ) {" ) !== false, 'Xoa duoc nguon bi tu choi + dang cho; KHONG xoa nguon da duyet' );
assert_true( strpos( $__xn_sa, "if ( \$boi_admin ) do_action( 'sitetop_source_deleted_by_admin'" ) !== false, 'Admin xoa khong phat moc bao Telegram cua user' );
assert_true( strpos( $__xn_sa, 'function sitetop_delete_source_item( $user_id, $item_id, $boi_admin = false )' ) !== false, 'User xoa van nhu cu (mac dinh)' );
assert_true( strpos( $__xn_tab, '<button class="src-del" name="src_action" value="delete"' ) !== false
          && strpos( $__xn_tab, "<?php if ( \$ist === 'rejected' || \$ist === 'pending' ) : ?>" ) !== false, 'Nut Xoa tren dong bi tu choi va dang cho' );
assert_true( strpos( $__xn_tab, "\$_POST['src_action'] === 'delete' && wp_verify_nonce" ) !== false, 'Xu ly xoa co kiem nonce' );
assert_true( strpos( $__xn_tab, "if(act === 'delete'){" ) !== false, 'Hoi xac nhan truoc khi xoa' );
