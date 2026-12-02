<?php
/* 02/12/2026 — camp "Không yêu cầu chuyển động" ON: không popup / không dừng vì ngồi yên ở bước 1;
   trang bước 2 tự chạy 15 giây rồi tự hiện mã; chuyển trang nội bộ không bị đếm lại bước 1. OFF: như cũ. */
$__k = (string) file_get_contents( dirname( __DIR__, 2 ) . '/widget.js.php' );
$__ks = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
// Chủ site 02/12: ON vẫn DỪNG đồng hồ khi ngồi yên / rời trang, vẫn hiện "Lướt xuống cuối để lấy mã" ở 4 giây cuối.
assert_true( strpos( $__k, "if(!state.khongCD&&_mocGio()-_lastMouseMove>_mouseIdleLimit){_pauseCountdown('mouse_idle');return;}" ) !== false, 'ON: o tren trang thi dong ho cu chay du ngoi yen' );
assert_true( strpos( $__k, "if(document.hidden){_pauseCountdown('tab_hidden');return;}" ) !== false, 'ON van dung khi an tab / roi trang' );
assert_true( strpos( $__ks, "if ( \$_vang && ! \$_kcd_buoc2 && \$_kcd && \$_moc_di > 0 ) {" ) !== false
          && strpos( $__ks, "strtotime( \$visit->created_at ) + \$_vang_giay" ) !== false, 'ON: roi web roi quay lai -> chay tiep (doi moc bat dau theo so giay vang)' );
assert_true( strpos( $__k, 'if(!_bh.finalShown&&state.remaining<=4&&state.remaining>1&&!state.codeReady){' ) !== false, 'ON van hien the Luot xuong cuoi' );
assert_true( strpos( $__k, "state.khongCD=!!(d.data.khong_cd);   // 02/12/2026: nhận cờ TRƯỚC nhánh bước 2" ) !== false, 'Nhan co truoc nhanh buoc 2 (maychu)' );
assert_true( preg_match( "#localStorage\\.setItem\\('tno?_kcd',state\\.sessionId\\)#", $__k ) === 1, 'Nho co theo phien cho trang buoc 2' );
assert_true( preg_match( "#localStorage\\.getItem\\('tno?_kcd'\\)===savedSession\\) _s2KhongCD=true;#", $__k ) === 1, 'Trang buoc 2 doc co dung phien' );
assert_true( strpos( $__k, 'if(_s2KhongCD){ setTimeout(function(){ try{ if(!_s2Chay) btn.onclick(); }catch(e){} },400); }' ) !== false, 'ON: buoc 2 tu chay 15 giay' );
assert_true( strpos( $__ks, "} elseif ( \$_vang && ! \$_kcd_buoc2 ) {" ) !== false
          && strpos( $__ks, "( \$visit->traffic_type ?? '' ) === '2step' && \$_tr0 >= \$_req0" ) !== false, 'ON + 2 buoc + da du gio buoc 1: khong dem lai buoc 1; con lai giu chot' );

// 02/12/2026: ẩn/hiện tab ở trang bước 2 không được dựng lại đồng hồ bước 1 (lỗi "click nội bộ lại đếm 70")
assert_true( strpos( $__k, "function _pauseCountdown(reason){" ) !== false && strpos( $__k, "if(state.step2Mode||!state.countdownStarted)return;\n    if(_cdPaused)return;" ) !== false, 'Dung dong ho buoc 1: bo qua o trang buoc 2 / chua bam chay' );
assert_true( strpos( $__k, "if(state.step2Mode||!state.countdownStarted)return;   // 02/12/2026: xem _pauseCountdown" ) !== false, 'Tiep tuc dong ho buoc 1: bo qua o trang buoc 2 / chua bam chay' );
assert_true( strpos( $__k, "if(_s2KhongCD&&document.hidden)return;" ) !== false, 'ON: 15 giay buoc 2 dung khi an tab' );
