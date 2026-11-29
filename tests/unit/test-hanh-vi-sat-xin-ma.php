<?php
/* 29/11/2026 — bot_vuot_link bản 3: báo cáo hành vi ngay trước xin mã, không rời trang, referer
   https://www.google.com/, máy Windows → dấu 'chac', không cấp mã. Chạy THẬT hàm với từng tình huống. */
$__hx_goc = dirname( __DIR__, 2 );
$__hx = (string) file_get_contents( $__hx_goc . '/includes/shortlink-ajax.php' );
$__hx_a = strpos( $__hx, 'function sitetop_hanh_vi_sat_xin_ma(' );
assert_true( $__hx_a !== false, 'Co ham sitetop_hanh_vi_sat_xin_ma' );
$__hx_fn = substr( $__hx, $__hx_a, strpos( $__hx, "\n    }\n", $__hx_a ) + 6 - $__hx_a );

$__hx_ban = '<?php
define("MINUTE_IN_SECONDS",60);
$GLOBALS["T"]=array(); $GLOBALS["MUC"]=2; $GLOBALS["REF"]="https://www.google.com/"; $GLOBALS["SO_CAU"]=0;
function sitetop_get_option($k,$d){ return $GLOBALS["MUC"]; }
function get_transient($k){ return $GLOBALS["T"][$k] ?? false; }
class W { public $prefix="wp_"; function prepare($q,$a){ return $q; } function get_var($q){ $GLOBALS["SO_CAU"]++; return $GLOBALS["REF"]; } }
$wpdb = new W();
' . $__hx_fn . '
$WIN = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/145.0.0.0 Safari/537.36";
$IOS = "Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 Version/26.3 Mobile/23 Safari/604.1";
$ca = array(
  "bot ban 3"                         => array($WIN, 0,    false, "https://www.google.com/", 2, true),
  "bot, hanh vi 3 giay truoc"         => array($WIN, 3,    false, "https://www.google.com/", 2, true),
  "hanh vi 4 giay truoc"              => array($WIN, 4,    false, "https://www.google.com/", 2, false),
  "khong co bao cao hanh vi"          => array($WIN, null, false, "https://www.google.com/", 2, false),
  "da roi trang that (2 buoc)"        => array($WIN, 0,    true,  "https://www.google.com/", 2, false),
  "iPhone"                            => array($IOS, 0,    false, "https://www.google.com/", 2, false),
  "referer rong"                      => array($WIN, 0,    false, "",                        2, false),
  "referer google co duong dan"       => array($WIN, 0,    false, "https://www.google.com/url?q=x", 2, false),
  "referer google.com.vn"             => array($WIN, 0,    false, "https://www.google.com.vn/", 2, false),
  "muc nguon gia = 1 (chi canh bao)"  => array($WIN, 0,    false, "https://www.google.com/", 1, false),
);
$o = array();
foreach ($ca as $ten => $c) {
  $_SERVER = array("HTTP_USER_AGENT" => $c[0]); $GLOBALS["T"] = array();
  if ($c[1] !== null) $GLOBALS["T"]["sitetop_hv_abc12345"] = time() - $c[1];
  if ($c[2]) $GLOBALS["T"]["sitetop_left_abc12345"] = time();
  $GLOBALS["REF"] = $c[3]; $GLOBALS["MUC"] = $c[4];
  $o[$ten] = array(sitetop_hanh_vi_sat_xin_ma("abc12345"), $c[5]);
}
$GLOBALS["SO_CAU"] = 0; $_SERVER = array("HTTP_USER_AGENT" => $IOS); $GLOBALS["T"] = array(); $GLOBALS["MUC"] = 2;
sitetop_hanh_vi_sat_xin_ma("abc12345");
$_SERVER = array("HTTP_USER_AGENT" => $WIN); sitetop_hanh_vi_sat_xin_ma("abc12345");
$o["_so_cau_luot_thuong"] = $GLOBALS["SO_CAU"];
echo json_encode($o);';
$__hx_f = sys_get_temp_dir() . '/st-hx-' . getmypid() . '.php';
file_put_contents( $__hx_f, $__hx_ban );
$__hx_r = (string) shell_exec( 'php ' . escapeshellarg( $__hx_f ) . ' 2>&1' );
@unlink( $__hx_f );
$HX = json_decode( trim( $__hx_r ), true );
assert_true( is_array( $HX ), 'Chay duoc ham. Ra: ' . substr( $__hx_r, 0, 300 ) );
if ( is_array( $HX ) ) {
    foreach ( $HX as $ten => $kq ) {
        if ( $ten === '_so_cau_luot_thuong' ) continue;
        assert_equals( $kq[1], $kq[0], 'Hanh vi sat xin ma: ' . $ten );
    }
    assert_equals( 0, $HX['_so_cau_luot_thuong'], 'Luot thuong (iPhone / Windows khong bao cao hanh vi) KHONG ton truy van nao' );
}

// Ghi mốc hành vi: chỉ máy Windows, ngay sau dấu vết hanhvi
assert_true( strpos( $__hx, "sitetop_ghi_vet( \$sid, 'hanhvi' );\n    // Mốc báo cáo hành vi" ) !== false
          && strpos( $__hx, "set_transient( 'sitetop_hv_' . \$sid, time(), 30 * MINUTE_IN_SECONDS );" ) !== false, 'report_behavior ghi moc sitetop_hv_' );
// Vị trí ở cổng xin mã: sau dấu phiên cũ, trước khi cấp mã; gắn dấu + chặn
$__hx_g = strpos( $__hx, 'function sitetop_ajax_get_code()' );
$__hx_gt = substr( $__hx, $__hx_g, strpos( $__hx, "\n}\n", $__hx_g ) - $__hx_g );
$__hx_p1 = strpos( $__hx_gt, "sitetop_ghi_vet( \$sid, 'chan_nguongia_cu', 'xinma' );" );
$__hx_p2 = strpos( $__hx_gt, 'if ( sitetop_hanh_vi_sat_xin_ma( $sid ) ) {' );
$__hx_p3 = strpos( $__hx_gt, '$result = sitetop_get_widget_code($sid);' );
assert_true( $__hx_p1 !== false && $__hx_p2 !== false && $__hx_p3 !== false && $__hx_p1 < $__hx_p2 && $__hx_p2 < $__hx_p3, 'Chot nam o cong xin ma, truoc khi cap ma' );
assert_true( strpos( $__hx_gt, "sitetop_ghi_vet( \$sid, 'nguon_gia', 'loai=chac cong=xinma_hv' );" ) !== false, 'Ghi dau vet cong=xinma_hv' );
