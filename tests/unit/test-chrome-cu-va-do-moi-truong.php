<?php
/* 01/12/2026 — chặn Windows Chrome bản cũ trong danh sách (mặc định 141 = Bot Vượt Link), nhắc cập nhật;
   đo môi trường trình duyệt (mt=) — chỉ ghi dấu vết. */
$__cr = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
$__cr_w = (string) file_get_contents( dirname( __DIR__, 2 ) . '/widget.js.php' );
$__cr_a = strpos( $__cr, 'function sitetop_ua_chrome_cu_bi_chan(' );
assert_true( $__cr_a !== false, 'Co ham nhan dien Chrome cu' );
$__cr_fn = substr( $__cr, $__cr_a, strpos( $__cr, "\n    }\n", $__cr_a ) + 6 - $__cr_a );
$__cr_ban = '<?php $GLOBALS["DS"]="141"; function sitetop_get_option($k,$d){ return $GLOBALS["DS"]; } ' . $__cr_fn . '
$W="Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) ";
$ca=array(
 "bot Chrome 141"=>array($W."Chrome/141.0.0.0 Safari/537.36","141"),
 "Chrome 158 (nguoi that)"=>array($W."Chrome/158.0.0.0 Safari/537.36",""),
 "Chrome 142"=>array($W."Chrome/142.0.0.0 Safari/537.36",""),
 "Edge 141"=>array($W."Chrome/141.0.0.0 Safari/537.36 Edg/141.0.0.0",""),
 "Coc Coc 141"=>array($W."Chrome/141.0.0.0 Safari/537.36 CocCoc/141.0.0.0",""),
 "Opera"=>array($W."Chrome/141.0.0.0 Safari/537.36 OPR/120.0.0.0",""),
 "Android Chrome 141"=>array("Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Mobile Safari/537.36",""),
 "Mac Chrome 141"=>array("Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36",""),
 "iPhone"=>array("Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 Version/26.3 Mobile/23 Safari/604.1",""),
 "Chrome 1410 (khong nham)"=>array($W."Chrome/1410.0.0.0 Safari/537.36",""),
);
$o=array(); foreach($ca as $t=>$c){ $o[$t]=array(sitetop_ua_chrome_cu_bi_chan($c[0]),$c[1]); }
$GLOBALS["DS"]=""; $o["tat (option rong)"]=array(sitetop_ua_chrome_cu_bi_chan($W."Chrome/141.0.0.0 Safari/537.36"),"");
$GLOBALS["DS"]="141, 145"; $o["danh sach 141,145 - 145"]=array(sitetop_ua_chrome_cu_bi_chan($W."Chrome/145.0.0.0 Safari/537.36"),"145");
echo json_encode($o);';
$__cr_f = sys_get_temp_dir() . '/st-cr-' . getmypid() . '.php';
file_put_contents( $__cr_f, $__cr_ban );
$__cr_r = (string) shell_exec( 'php ' . escapeshellarg( $__cr_f ) . ' 2>&1' ); @unlink( $__cr_f );
$CR = json_decode( trim( $__cr_r ), true );
assert_true( is_array( $CR ), 'Chay duoc ham. Ra: ' . substr( $__cr_r, 0, 300 ) );
if ( is_array( $CR ) ) foreach ( $CR as $t => $k ) assert_equals( $k[1], $k[0], 'Chrome cu: ' . $t );
$__cr_g = strpos( $__cr, 'function sitetop_ajax_get_code()' );
$__cr_gt = substr( $__cr, $__cr_g, strpos( $__cr, "\n}\n", $__cr_g ) - $__cr_g );
assert_true( strpos( $__cr_gt, "'data'    => array( 'chan_vinh_vien' => 1 )," ) !== false
          && strpos( $__cr_gt, 'cập nhật Chrome' ) !== false, 'Cong xin ma: chan + nhac cap nhat Chrome' );
assert_true( strpos( $__cr_w, 'r.data.data.chan_tuagio||r.data.data.chan_vinh_vien' ) !== false, 'Widget dung han phien khi chan_vinh_vien' );
assert_true( strpos( $__cr_w, "if(action==='sitetop_widget_start_timer'||action==='sitetop_get_code'){ try{ if(!data.mt) data.mt=_mtDo(); if(_ckStr&&!data.ck) data.ck=_ckStr; }catch(e){} }" ) !== false, 'Widget gui mt o bat gio + xin ma' );
assert_true( strpos( $__cr, "\$bo[] = 'mt=' . substr( preg_replace(" ) !== false, 'Server ghi mt vao dau vet (loc ky tu)' );
