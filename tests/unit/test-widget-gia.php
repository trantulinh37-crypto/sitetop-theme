<?php
/* 11/12/2026 — chặn cứng widget giả (sai khuôn mt/ck, UA nói dối, Sec-Fetch mâu thuẫn, tự gửi session_id,
   gọi captcha khi captcha tắt). Chạy thật khối hàm trích từ shortlink-ajax.php. */
$__wg = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
$__wg_a = strpos( $__wg, "if ( ! function_exists( 'sitetop_widget_gia_bat' ) ) {" );
$__wg_b = strpos( $__wg, "if ( ! function_exists( 'sitetop_ban_giao_kieu_mo_trang' ) ) {" );
assert_true( $__wg_a !== false && $__wg_b > $__wg_a, 'Co khoi ham widget gia' );
$__wg_fn = substr( $__wg, $__wg_a, $__wg_b - $__wg_a );
$__wg_ban = '<?php $GLOBALS["OPT"]=array(); $GLOBALS["VET"]=array();
function sitetop_get_option($k,$d){ return $GLOBALS["OPT"][$k] ?? $d; } function wp_unslash($v){ return $v; }
function set_transient($k,$v,$t){ $GLOBALS["TR"][$k]=$v; } function sitetop_ghi_vet($s,$l,$x=""){ $GLOBALS["VET"][]=$x; } function sitetop_canh_bao_nguon_gia(){}
const HOUR_IN_SECONDS=3600; ' . $__wg_fn . '
$MT="wd0,pfLinuxarmv81,upAndroid,sc393x873,wi392x727,dp2.75,tzAsia/Saigon,hc8,tp5,pl0,lg5,glANGLEARMMali-G57MC2OpenGLES3";
$CK="d51,x16,y-13,m0,pt,t1,s0,v90,n1";
$CH="Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Mobile Safari/537.36";
$NGUOI=array("HTTP_SEC_FETCH_SITE"=>"cross-site","HTTP_USER_AGENT"=>$CH,"HTTP_ORIGIN"=>"https://m.khach.com","HTTP_HOST"=>"sitetop.net");
function chay($post,$sv,$sid="s1"){ $_POST=$post; $_SERVER=$sv; return sitetop_widget_gia_xu_ly($sid,"xinma") ? end($GLOBALS["VET"]) : "-"; }
$o=array();
$o["nguoi that"]=chay(array("mt"=>$MT,"ck"=>$CK),$NGUOI);
$o["nguoi that: mt er"]=chay(array("mt"=>"wd0,pfWin32,er","ck"=>$CK),$NGUOI);
$o["nguoi that: chi er"]=chay(array("mt"=>"er"),$NGUOI);
$o["nguoi that: gl-"]=chay(array("mt"=>"wd0,pfWin32,upWindows,sc1920x1080,wi1920x945,dp1,tzAsia/Bangkok,hc8,tp0,pl5,lg2,gl-"),$NGUOI);
$o["nguoi that: up rong"]=chay(array("mt"=>"wd0,pfiPhone,up,sc390x844,wi390x745,dp3,tzAsia/Saigon,hc4,tp5,pl5,lg1,glAppleGPU"),$NGUOI);
$o["nguoi that: chua bam (ko ck)"]=chay(array("mt"=>$MT),$NGUOI);
$o["iPhone cu ko Sec-Fetch"]=chay(array("mt"=>$MT),array("HTTP_USER_AGENT"=>"Mozilla/5.0 (iPhone; CPU iPhone OS 15_8 like Mac OS X) AppleWebKit/605.1.15 Version/15.6 Mobile/15E148 Safari/604.1"));
$o["Chrome iOS ko Sec-Fetch"]=chay(array("mt"=>$MT),array("HTTP_USER_AGENT"=>"Mozilla/5.0 (iPhone; CPU iPhone OS 15_8 like Mac OS X) AppleWebKit/605.1.15 CriOS/140.0 Mobile/15E148 Safari/604.1"));
$o["Chrome cu 85 ko Sec-Fetch"]=chay(array("mt"=>$MT),array("HTTP_USER_AGENT"=>"Mozilla/5.0 Chrome/85.0.4183.0 Mobile Safari/537.36"));
$o["widget tren chinh sitetop.net"]=chay(array("mt"=>$MT),array("HTTP_SEC_FETCH_SITE"=>"same-origin","HTTP_USER_AGENT"=>$CH,"HTTP_ORIGIN"=>"https://sitetop.net","HTTP_HOST"=>"sitetop.net"));
$o["bot: mt cut"]=chay(array("mt"=>"wd0,pfWin32,gl-"),$NGUOI);
$o["bot: mt x"]=chay(array("mt"=>"x"),$NGUOI);
$o["bot: mt thua muc"]=chay(array("mt"=>$MT.",zz1"),$NGUOI);
$o["bot: ck gia"]=chay(array("mt"=>$MT,"ck"=>"sitetopsid"),$NGUOI);
$o["bot: Chrome ko Sec-Fetch"]=chay(array("mt"=>$MT,"ck"=>$CK),array("HTTP_USER_AGENT"=>$CH));
$o["bot: Firefox ko Sec-Fetch"]=chay(array("mt"=>$MT),array("HTTP_USER_AGENT"=>"Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:150.0) Gecko/20100101 Firefox/150.0"));
$o["bot: same-origin Origin la"]=chay(array("mt"=>$MT,"ck"=>$CK),array("HTTP_SEC_FETCH_SITE"=>"same-origin","HTTP_USER_AGENT"=>$CH,"HTTP_ORIGIN"=>"https://m.khach.com","HTTP_HOST"=>"sitetop.net"));
$o["khong sid"]=chay(array("mt"=>"x"),$NGUOI,"");
$GLOBALS["OPT"]["chan_widget_gia"]=0; $o["tat option"]=chay(array("mt"=>"x"),$NGUOI);
$GLOBALS["OPT"]=array("nguon_gia_muc"=>1); $o["muc nguon gia 1"]=chay(array("mt"=>"x"),$NGUOI);
$o["dau phien"]=$GLOBALS["TR"]["sitetop_nguongia_s1"]??"";
echo json_encode($o);';
$__wg_tmp = tempnam( sys_get_temp_dir(), 'wg' ) . '.php'; file_put_contents( $__wg_tmp, $__wg_ban );
$__wg_kq = json_decode( (string) shell_exec( 'php ' . escapeshellarg( $__wg_tmp ) ), true ); @unlink( $__wg_tmp );
assert_equals( array( 'nguoi that' => '-', 'nguoi that: mt er' => '-', 'nguoi that: chi er' => '-', 'nguoi that: gl-' => '-', 'nguoi that: up rong' => '-',
    'nguoi that: chua bam (ko ck)' => '-', 'iPhone cu ko Sec-Fetch' => '-', 'Chrome iOS ko Sec-Fetch' => '-', 'Chrome cu 85 ko Sec-Fetch' => '-', 'widget tren chinh sitetop.net' => '-',
    'bot: mt cut' => 'loai=chac cong=xinma_mtsai', 'bot: mt x' => 'loai=chac cong=xinma_mtsai', 'bot: mt thua muc' => 'loai=chac cong=xinma_mtsai',
    'bot: ck gia' => 'loai=chac cong=xinma_cksai', 'bot: Chrome ko Sec-Fetch' => 'loai=chac cong=xinma_uachrome', 'bot: Firefox ko Sec-Fetch' => 'loai=chac cong=xinma_uafirefox',
    'bot: same-origin Origin la' => 'loai=chac cong=xinma_solech', 'khong sid' => '-', 'tat option' => '-', 'muc nguon gia 1' => '-', 'dau phien' => 'chac' ), $__wg_kq, 'Luat widget gia' );
/* Các cổng phải gọi luật. */
$__wg_g = substr( $__wg, strpos( $__wg, 'function sitetop_ajax_get_code()' ), 6000 );
assert_true( strpos( $__wg_g, "if ( sitetop_widget_gia_xu_ly( \$sid, 'xinma' ) ) wp_send_json_error(" ) !== false, 'Cong xin ma goi luat widget gia' );
assert_true( strpos( $__wg, "if ( sitetop_widget_gia_xu_ly( \$sid, 'batgio' ) ) wp_send_json_error(" ) !== false, 'Cong bat gio goi luat widget gia' );
assert_true( strpos( $__wg, "sitetop_widget_gia_chot( \$visit->session_id, 'xacminh_sid' );" ) !== false, 'Cong xac minh chan tu gui session_id' );
$__wg_f = (string) file_get_contents( dirname( __DIR__, 2 ) . '/functions.php' );
assert_true( strpos( $__wg_f, "sitetop_widget_gia_chot( \$session_id, 'captcha_tat' );" ) !== false, 'Cong captcha chan khi captcha tat' );
/* Widget thật phải khớp đúng những điều luật giả định — ai sửa widget mà quên luật thì test đỏ trước khi chặn oan. */
$__wg_w = (string) file_get_contents( dirname( __DIR__, 2 ) . '/widget.js.php' );
assert_true( (bool) preg_match( "/action=sitetop_widget_verify_access[^\\n]*/", $__wg_w, $__wg_v ) && strpos( $__wg_v[0], 'session_id' ) === false, 'Widget khong tu gui session_id o xac minh' );
$__wg_mt = substr( $__wg_w, strpos( $__wg_w, 'function _mtDo(){' ), 2200 );
preg_match_all( "/p\\.push\\('([a-z]{2})/", $__wg_mt, $__wg_k );
assert_equals( array( 'wd', 'pf', 'up', 'sc', 'wi', 'dp', 'tz', 'tz', 'hc', 'tp', 'pl', 'lg', 'gl', 'gl', 'er' ), array_merge( $__wg_k[1], array() ), 'Thu tu muc mt cua widget' );
assert_true( strpos( $__wg_w, "_ckStr='d'+Math.round(_ckMoc()-k.t)+',x'+k.dx+',y'+k.dy+',m'+k.mv+',p'+k.pt+',t'+k.tr+',s'+k.sx+',v'+k.sy+',n'+_ckN;" ) !== false, 'Khuon ck cua widget' );
