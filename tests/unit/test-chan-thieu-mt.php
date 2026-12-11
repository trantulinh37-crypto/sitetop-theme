<?php
/* 11/12/2026 — bắt giờ / xin mã thiếu số đo máy mt= là client không phải widget hiện tại. Chạy thật hàm trích. */
$__m0 = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
$__m0_a = strpos( $__m0, 'function sitetop_thieu_mt_xu_ly(' );
assert_true( $__m0_a !== false, 'Co ham thieu_mt_xu_ly' );
$__m0_fn = substr( $__m0, $__m0_a, strpos( $__m0, "\n    }\n", $__m0_a ) + 6 - $__m0_a );
$__m0_ban = '<?php $GLOBALS["OPT"]=array("chan_thieu_mt"=>1,"nguon_gia_muc"=>2); $GLOBALS["VET"]=array();
function sitetop_get_option($k,$d){ return $GLOBALS["OPT"][$k] ?? $d; }
function set_transient($k,$v,$t){ $GLOBALS["TR"][$k]=$v; } function sitetop_ghi_vet($s,$l,$x=""){ $GLOBALS["VET"][]=$l." ".$x; } function sitetop_canh_bao_nguon_gia(){}
const HOUR_IN_SECONDS=3600; ' . $__m0_fn . '
$o=array();
$_POST=array(); $o["bot: khong mt"]=sitetop_thieu_mt_xu_ly("s1","xinma");
$_POST=array("mt"=>"wd0,pfWin32"); $o["widget that: co mt"]=sitetop_thieu_mt_xu_ly("s2","xinma");
$_POST=array("mt"=>"er"); $o["widget that loi do: er"]=sitetop_thieu_mt_xu_ly("s3","batgio");
$_POST=array("mt"=>"  "); $o["mt rong"]=sitetop_thieu_mt_xu_ly("s4","batgio");
$_POST=array(); $o["khong sid"]=sitetop_thieu_mt_xu_ly("","xinma");
$GLOBALS["OPT"]["chan_thieu_mt"]=0; $o["tat option"]=sitetop_thieu_mt_xu_ly("s5","xinma");
$GLOBALS["OPT"]=array("chan_thieu_mt"=>1,"nguon_gia_muc"=>1); $o["muc nguon gia 1"]=sitetop_thieu_mt_xu_ly("s6","xinma");
$o["dau"]=($GLOBALS["TR"]["sitetop_nguongia_s1"]??"")."|".implode(";",$GLOBALS["VET"]);
echo json_encode($o);';
$__m0_tmp = tempnam( sys_get_temp_dir(), 'm0' ) . '.php'; file_put_contents( $__m0_tmp, $__m0_ban );
$__m0_kq = json_decode( (string) shell_exec( 'php ' . escapeshellarg( $__m0_tmp ) ), true ); @unlink( $__m0_tmp );
assert_equals( array( 'bot: khong mt' => true, 'widget that: co mt' => false, 'widget that loi do: er' => false, 'mt rong' => true, 'khong sid' => false, 'tat option' => false, 'muc nguon gia 1' => false,
    'dau' => 'chac|nguon_gia loai=chac cong=xinma_mt0;nguon_gia loai=chac cong=batgio_mt0' ), $__m0_kq, 'Luat thieu mt' );
$__m0_g = substr( $__m0, strpos( $__m0, 'function sitetop_ajax_get_code()' ), 5000 );
assert_true( strpos( $__m0_g, "if ( sitetop_thieu_mt_xu_ly( \$sid, 'xinma' ) ) wp_send_json_error(" ) !== false, 'Cong xin ma goi chan thieu mt' );
assert_true( strpos( $__m0, "if ( sitetop_thieu_mt_xu_ly( \$sid, 'batgio' ) ) wp_send_json_error(" ) !== false, 'Cong bat gio goi chan thieu mt' );
/* Widget phải luôn gắn mt vào 2 cổng này — nếu ai sửa ajax() bỏ dòng này thì luật trên chặn oan mọi người. */
$__m0_w = (string) file_get_contents( dirname( __DIR__, 2 ) . '/widget.js.php' );
assert_true( strpos( $__m0_w, "if(action==='sitetop_widget_start_timer'||action==='sitetop_get_code'){ try{ if(!data.mt) data.mt=_mtDo();" ) !== false, 'Widget luon gui mt o bat gio + xin ma' );
