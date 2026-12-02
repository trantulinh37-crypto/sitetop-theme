<?php
/* CẦU NỐI HAI CHIỀU (02/12/2026, chủ site: "tôi cũng muốn làm cho .one đẩy camp sang .net giống như .net hiện tại đẩy camp sang .one").
   Mỗi site đóng cả hai vai; các chốt dưới đây giữ cho hai chiều không đụng nhau. Chạy thật hàm trích từ module trong tiến trình riêng. */
$__hc_goc = dirname( __DIR__, 2 );
$__hc_m   = (string) file_get_contents( $__hc_goc . '/includes/cau-noi-net-one.php' );

// 1) Camp NHẬN từ bên kia không bao giờ được gửi ngược (cả danh sách /camps lẫn cổng /phien).
$__hc_cp = substr( $__hc_m, strpos( $__hc_m, 'function sitetop_cn_camps_cho_pool' ), 2500 );
assert_true( strpos( $__hc_cp, 'if ( sitetop_cn_la_camp_nguon( $kc ) ) continue;' ) !== false, 'camps_cho_pool bo qua camp guong (chong vong lap)' );
$__hc_nd = substr( $__hc_m, strpos( $__hc_m, 'function sitetop_cn_camp_nhan_duoc' ), 900 );
assert_true( strpos( $__hc_nd, 'kc.title' ) !== false && strpos( $__hc_nd, 'sitetop_cn_la_camp_nguon( $kc ) ) return null;' ) !== false, 'camp_nhan_duoc tu choi camp guong' );

// 2) Đang đồng bộ camp nhận thì không báo ngược (A sửa gương → báo B → B sửa gương → báo A …).
$__hc_bd = substr( $__hc_m, strpos( $__hc_m, 'function sitetop_cn_nguon_bao_doi' ), 900 );
assert_true( strpos( $__hc_bd, "if ( ! empty( \$GLOBALS['sitetop_cn_dang_dong_bo'] ) ) return false;" ) !== false, 'nguon_bao_doi im lang khi dang dong bo' );
$__hc_db = substr( $__hc_m, strpos( $__hc_m, 'function sitetop_cn_dong_bo(' ), 1400 );
assert_true( strpos( $__hc_db, "\$GLOBALS['sitetop_cn_dang_dong_bo'] = true;" ) !== false && strpos( $__hc_db, 'finally' ) !== false, 'dong_bo bat co dang_dong_bo va tat trong finally' );

// 3) Hàm cấu hình: chạy thật với hai vai gốc.
$__hc_ham = function ( $ten ) use ( $__hc_m ) {
    $a = strpos( $__hc_m, 'function ' . $ten . '(' ); if ( $a === false ) return '';
    $dong = substr( $__hc_m, $a, strpos( $__hc_m, "\n", $a ) - $a );
    if ( substr( rtrim( $dong ), -1 ) === '}' ) return $dong . "\n";   // hàm một dòng
    $b = strpos( $__hc_m, "\n}\n", $a ); return substr( $__hc_m, $a, $b - $a + 3 );
};
$__hc_code = '';
foreach ( array( 'sitetop_cn_vai_tro', 'sitetop_cn_la_pool', 'sitetop_cn_la_nguon', 'sitetop_cn_duoi', 'sitetop_cn_ten_doi_tac', 'sitetop_cn_ten_minh',
                 'sitetop_cn_host_slug', 'sitetop_cn_doi_tac_url', 'sitetop_cn_doi_tac_host', 'sitetop_cn_self_host', 'sitetop_cn_nguon_bat' ) as $__hc_t ) {
    $__hc_s = $__hc_ham( $__hc_t );
    assert_true( $__hc_s !== '', 'Trich duoc ' . $__hc_t );
    $__hc_code .= $__hc_s . "\n";
}
$__hc_chay = function ( $vai, $home, $opt ) use ( $__hc_code ) {
    $f = sys_get_temp_dir() . '/st-hc-' . $vai . '-' . getmypid() . '.php';
    file_put_contents( $f, "<?php\ndefine('SITETOP_CN_VAI_TRO'," . var_export( $vai, true ) . ");\n\$OPT=" . var_export( $opt, true ) . ";\n"
        . "function get_option(\$k,\$d=false){ return array_key_exists(\$k,\$GLOBALS['OPT']) ? \$GLOBALS['OPT'][\$k] : \$d; }\n"
        . "function home_url(){ return " . var_export( $home, true ) . "; }\n"
        . "function wp_parse_url(\$u,\$c=-1){ return parse_url(\$u,\$c); }\nfunction untrailingslashit(\$s){ return rtrim(\$s,'/'); }\n"
        . $__hc_code
        . "echo json_encode(array('pool'=>sitetop_cn_la_pool(),'nguon'=>sitetop_cn_la_nguon(),'doi_tac'=>sitetop_cn_doi_tac_url(),'ten_dt'=>sitetop_cn_ten_doi_tac(),'ten_minh'=>sitetop_cn_ten_minh(),'slug'=>sitetop_cn_host_slug(),'gui'=>sitetop_cn_nguon_bat()));" );
    $r = (string) shell_exec( 'php ' . escapeshellarg( $f ) . ' 2>&1' ); @unlink( $f );
    return json_decode( $r, true ) ?: $r;
};
$__hc_n = $__hc_chay( 'nguon', 'https://sitetop.net', array() );
assert_equals( array( 'pool' => true, 'nguon' => true, 'doi_tac' => 'https://sitetop.one', 'ten_dt' => '.one', 'ten_minh' => '.net', 'slug' => 'sitetop_one', 'gui' => true ), $__hc_n,
    '.net: ca hai vai, doi tac .one, ten pool_sitetop_one / nguon_sitetop_one, GUI mac dinh ON nhu truoc' );
$__hc_o = $__hc_chay( 'pool', 'https://sitetop.one', array() );
assert_equals( array( 'pool' => true, 'nguon' => true, 'doi_tac' => 'https://sitetop.net', 'ten_dt' => '.net', 'ten_minh' => '.one', 'slug' => 'sitetop_net', 'gui' => false ), $__hc_o,
    '.one: ca hai vai, doi tac .net, ten pool_sitetop_net / nguon_sitetop_net, GUI mac dinh OFF toi khi admin bat' );
$__hc_o2 = $__hc_chay( 'pool', 'https://sitetop.one', array( 'sitetop_cn_bat' => 1 ) );
assert_true( is_array( $__hc_o2 ) && $__hc_o2['gui'] === true, '.one bat GUI → ON' );

// 4) Tên tài khoản/shortlink theo chiều — .net vẫn ra đúng tên cũ đã có trên production (pool_sitetop_one, pool-one, nguon_sitetop_net bên .one).
assert_true( strpos( $__hc_m, "\$ten = 'pool_' . sitetop_cn_host_slug();" ) !== false && strpos( $__hc_m, "\$ma = 'pool-' . sitetop_cn_duoi( sitetop_cn_doi_tac_host() );" ) !== false
    && strpos( $__hc_m, "\$ten = 'nguon_' . sitetop_cn_host_slug();" ) !== false, 'Ten pool/shortlink/KH lien ket dat theo host doi tac' );
// 5) Cron chỉ chạy khi chiều nhận đang bật hoặc còn camp gương cần dừng.
assert_true( strpos( $__hc_m, "if ( ! sitetop_cn_nhan() && empty( sitetop_cn_map() ) ) return;" ) !== false, 'Cron dong bo bo qua khi chieu nhan chua tung bat' );
