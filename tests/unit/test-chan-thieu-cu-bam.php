<?php
/* 09/12/2026 — chặn xin mã có mt mà thiếu ck (không cú bấm thật) và phiên không có hanhvi. Chạy thật hàm trích. */
$__ck = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
$__ck_a = strpos( $__ck, 'function sitetop_thieu_ck_trung(' );
assert_true( $__ck_a !== false, 'Co ham thieu_ck_trung' );
$__ck_fn = substr( $__ck, $__ck_a, strpos( $__ck, "\n    }\n", $__ck_a ) + 6 - $__ck_a );
$__ck_ban = '<?php $GLOBALS["BAT"]=1; function sitetop_get_option($k,$d){ return $GLOBALS["BAT"]; } ' . $__ck_fn . '
$o=array();
$o["bot: mt co, ck khong, khong hanhvi"]=sitetop_thieu_ck_trung("s","wd0,pfWin32","", "bangiao[]\nxinma[]");
$o["nguoi: co ck"]=sitetop_thieu_ck_trung("s","wd0,pfWin32","d73,x14","bangiao[]");
$o["nguoi: thieu ck nhung co hanhvi"]=sitetop_thieu_ck_trung("s","wd0","","hanhvi[t=1]");
$o["widget cu: khong mt"]=sitetop_thieu_ck_trung("s","","","bangiao[]");
$GLOBALS["BAT"]=0; $o["tat option"]=sitetop_thieu_ck_trung("s","wd0","","");
echo json_encode($o);';
$__ck_tmp = tempnam( sys_get_temp_dir(), 'ck' ) . '.php'; file_put_contents( $__ck_tmp, $__ck_ban );
$__ck_kq = json_decode( (string) shell_exec( 'php ' . escapeshellarg( $__ck_tmp ) ), true ); @unlink( $__ck_tmp );
assert_equals( array( 'bot: mt co, ck khong, khong hanhvi' => true, 'nguoi: co ck' => false, 'nguoi: thieu ck nhung co hanhvi' => false, 'widget cu: khong mt' => false, 'tat option' => false ), $__ck_kq, 'Luat thieu cu bam' );
$__ck_g = substr( $__ck, strpos( $__ck, 'function sitetop_ajax_get_code()' ), 4000 );
assert_true( strpos( $__ck_g, "if ( sitetop_thieu_ck_xu_ly( \$sid, 'xinma' ) ) wp_send_json_error(" ) !== false, 'Cong xin ma goi chan thieu ck' );
