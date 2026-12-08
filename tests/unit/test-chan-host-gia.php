<?php
/* 09/12/2026 — chặn cứng widget gọi từ example.com (công cụ Chrome 138). */
$__hg = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
$__hg_a = strpos( $__hg, 'function sitetop_host_gia_trung(' );
assert_true( $__hg_a !== false, 'Co ham host gia' );
$__hg_fn = substr( $__hg, $__hg_a, strpos( $__hg, "\n    }\n", $__hg_a ) + 6 - $__hg_a );
$__hg_ban = '<?php $GLOBALS["DS"]="example.com|example.org|example.net"; function sitetop_get_option($k,$d){ return $GLOBALS["DS"]; } ' . $__hg_fn . '
function t($o,$r){ $_SERVER["HTTP_ORIGIN"]=$o; $_SERVER["HTTP_REFERER"]=$r; return sitetop_host_gia_trung(); }
$o=array();
$o["origin example"]=array(t("https://example.com",""),"example.com");
$o["referer example"]=array(t("","https://www.example.com/abc"),"www.example.com");
$o["example.org"]=array(t("http://example.org",""),"example.org");
$o["web that"]=array(t("https://m.aresbet703.com","https://m.aresbet703.com/"),"");
$o["myexample.com khong nham"]=array(t("https://myexample.com",""),"");
$o["example.com.vn khong nham"]=array(t("https://example.com.vn",""),"");
$o["trong"]=array(t("",""),"");
$GLOBALS["DS"]=""; $o["tat"]=array(t("https://example.com",""),"");
echo json_encode($o);';
$__hg_f = sys_get_temp_dir() . '/st-hg-' . getmypid() . '.php';
file_put_contents( $__hg_f, $__hg_ban );
$__hg_r = (string) shell_exec( 'php ' . escapeshellarg( $__hg_f ) . ' 2>&1' ); @unlink( $__hg_f );
$HG = json_decode( trim( $__hg_r ), true );
assert_true( is_array( $HG ), 'Chay duoc ham. Ra: ' . substr( $__hg_r, 0, 300 ) );
if ( is_array( $HG ) ) foreach ( $HG as $t => $k ) assert_equals( $k[1], $k[0], 'Host gia: ' . $t );
assert_true( strpos( $__hg, "if ( sitetop_host_gia_xu_ly( \$visit->session_id, 'xacminh' ) ) {" ) !== false, 'Chan o cong xac minh' );
assert_true( strpos( $__hg, "if ( sitetop_host_gia_xu_ly( \$sid, 'batgio' ) ) wp_send_json_error(" ) !== false, 'Chan o cong bat gio' );
assert_true( strpos( $__hg, "if ( sitetop_host_gia_xu_ly( \$sid, 'xinma' ) ) wp_send_json_error(" ) !== false, 'Chan o cong xin ma' );
