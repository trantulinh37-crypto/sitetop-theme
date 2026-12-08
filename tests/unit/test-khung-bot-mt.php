<?php
/* 04/12/2026 — chặn khung trình duyệt tự động của bot_vuot_link (mt chứa "sc1920x1080,wi1366x768") ở cổng
   bắt đầu đếm + xin mã. Mẫu trong option chan_mt_mau, để trống = tắt. */
$__km = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
$__km_a = strpos( $__km, 'function sitetop_mt_bot_trung(' );
assert_true( $__km_a !== false, 'Co ham nhan dien khung bot' );
$__km_fn = substr( $__km, $__km_a, strpos( $__km, "\n    }\n", $__km_a ) + 6 - $__km_a );
$__km_k = strpos( $__km, 'function sitetop_mt_bot_kieu2(' );
assert_true( $__km_k !== false, 'Co ham kieu2' );
$__km_fn2 = substr( $__km, $__km_k, strpos( $__km, "\n    }\n", $__km_k ) + 6 - $__km_k );
$__km_ban = '<?php $GLOBALS["DS"]="sc1920x1080,wi1366x768"; $GLOBALS["K2"]=1; function sitetop_get_option($k,$d){ if($k==="chan_mt_mau") return $GLOBALS["DS"]; if($k==="chan_mt_kieu2") return $GLOBALS["K2"]; return $d; } $_SERVER["HTTP_USER_AGENT"]="Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36"; ' . $__km_fn . $__km_fn2 . '
$B="wd0,pfWin32,upWindows,sc1920x1080,wi1366x768,dp1,tzAsia/Bangkok,hc8,tp0,pl5,lg2,glANGLEIntelUHDGraphics";
$o=array();
$o["bot"]=array(sitetop_mt_bot_trung($B),"sc1920x1080,wi1366x768");
$o["nguoi that PC"]=array(sitetop_mt_bot_trung("wd0,pfWin32,upWindows,sc1920x1080,wi1920x945,dp1,tzAsia/Bangkok,hc8,tp0,pl5,lg2,glANGLEIntel"),"");
$o["man 1366x768 that"]=array(sitetop_mt_bot_trung("wd0,pfWin32,upWindows,sc1366x768,wi1366x768,dp1"),"");
$o["dien thoai"]=array(sitetop_mt_bot_trung("wd0,pfiPhone,up-,sc390x844,wi390x664,dp3"),"");
$o["khong co mt"]=array(sitetop_mt_bot_trung(""),"");
$o["wi1366x7680 khong nham"]=array(sitetop_mt_bot_trung("sc1920x1080,wi1366x7680,dp1"),"sc1920x1080,wi1366x768");
$GLOBALS["DS"]=""; $o["tat"]=array(sitetop_mt_bot_trung($B),"");
$GLOBALS["DS"]="sc1920x1080,wi1366x768|sc2560x1440,wi1280x720"; $o["nhieu mau"]=array(sitetop_mt_bot_trung("sc2560x1440,wi1280x720,dp1"),"sc2560x1440,wi1280x720");
$GLOBALS["DS"]="sc1920x1080,wi1366x768\nwi1280x720"; $o["xuong dong"]=array(sitetop_mt_bot_trung("sc1600x900,wi1280x720"),"wi1280x720");
$GLOBALS["DS"]="sc1920x1080,wi1366x768";
$K="wd0,pfWin32,upWindows,sc1536x864,wi1520x742,dp1.25,tzAsia/Bangkok,hc8,tp0,pl5,lg2,glANGLEIntelIntelRIrisRXXeG";
$o["kieu2 bot 1536"]=array(sitetop_mt_bot_trung($K),"kieu2");
$o["kieu2 bot 2560"]=array(sitetop_mt_bot_trung("wd0,pfWin32,upWindows,sc2560x1440,wi2544x1298,dp1,tzAsia/Bangkok,hc16"),"kieu2");
$o["kieu2 nguoi phong to wi=sc"]=array(sitetop_mt_bot_trung("wd0,pfWin32,upWindows,sc1920x1080,wi1920x945,dp1,tzAsia/Bangkok,hc8"),"");
$o["kieu2 mui gio Saigon"]=array(sitetop_mt_bot_trung("wd0,pfWin32,upWindows,sc1920x1080,wi1904x973,dp1,tzAsia/Saigon,hc8"),"");
$o["kieu2 khong Windows"]=array(sitetop_mt_bot_trung("wd0,pfMacIntel,up-,sc1536x864,wi1520x742,dp2,tzAsia/Bangkok"),"");
$_SERVER["HTTP_USER_AGENT"]="Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36";
$o["kieu2 Chrome moi"]=array(sitetop_mt_bot_trung($K),"");
$_SERVER["HTTP_USER_AGENT"]="Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/136.0.0.0 Safari/537.36";
$GLOBALS["K2"]=0; $o["kieu2 tat"]=array(sitetop_mt_bot_trung($K),"");
$GLOBALS["K2"]=1; $GLOBALS["DS"]=""; $o["kieu2 van chay khi mau trong"]=array(sitetop_mt_bot_trung($K),"kieu2");
echo json_encode($o);';
$__km_f = sys_get_temp_dir() . '/st-km-' . getmypid() . '.php';
file_put_contents( $__km_f, $__km_ban );
$__km_r = (string) shell_exec( 'php ' . escapeshellarg( $__km_f ) . ' 2>&1' ); @unlink( $__km_f );
$KM = json_decode( trim( $__km_r ), true );
assert_true( is_array( $KM ), 'Chay duoc ham. Ra: ' . substr( $__km_r, 0, 300 ) );
if ( is_array( $KM ) ) foreach ( $KM as $t => $k ) assert_equals( $k[1], $k[0], 'Khung bot: ' . $t );
/* Ghi chú: "wi1366x7680" vẫn trúng vì so chuỗi con — không có màn hình nào cao 7680, chấp nhận. */
$__km_b = strpos( $__km, 'function sitetop_ajax_widget_start_timer()' );
$__km_bt = substr( $__km, $__km_b, 1500 );
assert_true( strpos( $__km_bt, "if ( sitetop_mt_bot_xu_ly( \$sid, 'batgio' ) ) wp_send_json_error(" ) !== false, 'Cong bat gio chan khung bot' );
$__km_g = strpos( $__km, 'function sitetop_ajax_get_code()' );
$__km_gt = substr( $__km, $__km_g, strpos( $__km, "\n}\n", $__km_g ) - $__km_g );
assert_true( strpos( $__km_gt, "if ( sitetop_mt_bot_xu_ly( \$sid, 'xinma' ) ) wp_send_json_error(" ) !== false, 'Cong xin ma chan khung bot' );
$__km_x = substr( $__km, strpos( $__km, 'function sitetop_mt_bot_xu_ly(' ), 700 );
assert_true( strpos( $__km_x, "set_transient( 'sitetop_nguongia_' . \$sid, 'chac'" ) !== false, 'Dau chac theo phien (cong sau doc duoc)' );
assert_true( strpos( $__km_x, 'nguon_gia_muc' ) !== false, 'Tat theo nguon_gia_muc' );
