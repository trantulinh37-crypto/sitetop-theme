<?php
/* 04/12/2026 — đo cú bấm nút widget (ck=), CHỈ ĐO: widget gửi kèm bắt đầu đếm + xin mã, máy chủ ghi dấu vết. */
$__cb_w = (string) file_get_contents( dirname( __DIR__, 2 ) . '/widget.js.php' );
$__cb_s = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
assert_true( strpos( $__cb_w, "var _ckMv=[],_ckDown=null,_ckStr='',_ckN=0;" ) !== false, 'Widget co bien do cu bam' );
assert_true( strpos( $__cb_w, "document.addEventListener('pointerdown',function(e){" ) !== false && strpos( $__cb_w, "document.addEventListener('pointerup',function(e){" ) !== false, 'Nghe pointerdown + pointerup' );
assert_true( (bool) preg_match( "/getElementById\\('tno?-btn'\\); if\\(!b\\|\\|!e\\|\\|!e.target/", $__cb_w ), 'Chi do cu bam tren nut widget' );
assert_true( strpos( $__cb_w, "if(_ckStr&&!data.ck) data.ck=_ckStr;" ) !== false, 'Gui ck kem bat gio + xin ma' );
assert_true( strpos( $__cb_s, "\$bo[] = 'ck=' . substr( preg_replace( '/[^A-Za-z0-9,\\-]/', '', (string) \$_POST['ck'] ), 0, 80 );" ) !== false, 'May chu ghi ck vao dau vet (loc ky tu, cat 80)' );
/* Đo không được chặn ai: không có chỗ nào đọc ck để quyết định. */
assert_true( substr_count( $__cb_s, "\$_POST['ck']" ) === 3, 'May chu chi doc ck de ghi vet (isset, rong, gia tri)' );
