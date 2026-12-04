<?php
/* 02/12/2026 — camp "Không yêu cầu chuyển động" ON: không popup / không dừng vì ngồi yên ở bước 1;
   trang bước 2 tự chạy 15 giây rồi tự hiện mã; chuyển trang nội bộ không bị đếm lại bước 1. OFF: như cũ. */
$__k = (string) file_get_contents( dirname( __DIR__, 2 ) . '/widget.js.php' );
$__ks = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/shortlink-ajax.php' );
// Chủ site 02/12: ON vẫn DỪNG đồng hồ khi ngồi yên / rời trang, vẫn hiện "Lướt xuống cuối để lấy mã" ở 4 giây cuối.
assert_true( strpos( $__k, "if(!state.khongCD&&_mocGio()-_lastMouseMove>_mouseIdleLimit){_pauseCountdown('mouse_idle');return;}" ) !== false, 'ON: o tren trang thi dong ho cu chay du ngoi yen' );
assert_true( strpos( $__k, "if(document.hidden){_pauseCountdown('tab_hidden');return;}" ) !== false, 'ON van dung khi an tab / roi trang' );
assert_true( strpos( $__k, 'if(!_bh.finalShown&&state.remaining<=4&&state.remaining>1&&!state.codeReady){' ) !== false, 'ON van hien the Luot xuong cuoi' );
assert_true( strpos( $__k, "state.khongCD=!!(d.data.khong_cd);   // 02/12/2026: nhận cờ TRƯỚC nhánh bước 2" ) !== false, 'Nhan co truoc nhanh buoc 2 (maychu)' );
assert_true( preg_match( "#localStorage\\.setItem\\('tno?_kcd',state\\.sessionId\\)#", $__k ) === 1, 'Nho co theo phien cho trang buoc 2' );
assert_true( preg_match( "#localStorage\\.getItem\\('tno?_kcd'\\)===savedSession\\) _s2KhongCD=true;#", $__k ) === 1, 'Trang buoc 2 doc co dung phien' );
assert_true( strpos( $__k, 'btn.onclick(); }catch(e){} },400); }' ) === false, 'Buoc 2: KHONG tu chay — phai bam nut CODE moi dem 15 giay (chu site 02/12)' );

// 02/12/2026: ẩn/hiện tab ở trang bước 2 không được dựng lại đồng hồ bước 1 (lỗi "click nội bộ lại đếm 70")
assert_true( strpos( $__k, "function _pauseCountdown(reason){" ) !== false && strpos( $__k, "if(state.step2Mode||!state.countdownStarted)return;\n    if(_cdPaused)return;" ) !== false, 'Dung dong ho buoc 1: bo qua o trang buoc 2 / chua bam chay' );
assert_true( strpos( $__k, "if(state.step2Mode||!state.countdownStarted)return;   // 02/12/2026: xem _pauseCountdown" ) !== false, 'Tiep tuc dong ho buoc 1: bo qua o trang buoc 2 / chua bam chay' );
assert_true( strpos( $__k, "if(_s2KhongCD&&document.hidden)return;" ) !== false, 'ON: 15 giay buoc 2 dung khi an tab' );

// 02/12/2026: dấu "đã xong bước 1" — nhận bước 2 ở mọi lần tải trang cùng tên miền, không đặt lại giờ
assert_true( strpos( $__ks, "set_transient( 'sitetop_b1xong_' . \$sid, time(), 2 * HOUR_IN_SECONDS );" ) !== false, 'Ghi dau xong buoc 1 sau khi may chu kiem du gio' );
assert_true( strpos( $__ks, "if ( ! \$is_step2 && ! get_transient( 'sitetop_b1xong_' . \$sid ) ) {" ) !== false, 'Da xong buoc 1 thi start_timer thuong khong dat lai gio' );
assert_true( strpos( $__ks, "&& get_transient( 'sitetop_b1xong_' . \$visit->session_id )" ) !== false, 'verify_access nhan buoc 2 nho dau xong buoc 1' );
$__b1a = strpos( $__ks, "set_transient( 'sitetop_b1xong_' . \$sid" ); $__b1c = strrpos( substr( $__ks, 0, $__b1a ), 'if ( $spent_on_target < $can_co ) {' );
assert_true( $__b1c !== false, 'Dau chi dat SAU chot kiem du gio buoc 1' );

// 02/12/2026 chốt cuối: thoát web → đếm lại từ đầu bước 1 (mọi camp), bỏ dấu xong bước 1; bấm CODE ở trang bước 2 luôn là 15 giây
assert_true( strpos( $__ks, '_kcd_buoc2' ) === false && strpos( $__ks, 'kcd_chay_tiep' ) === false, 'Bo ban chay tiep / mien chot o buoc 2' );
assert_true( strpos( $__ks, "delete_transient( 'sitetop_b1xong_' . \$visit->session_id );" ) !== false, 'Dem lai tu dau thi bo dau xong buoc 1' );
assert_true( preg_match( "#state\\.step2Mode\\&\\&typeof window\\._tno?S2Bam===.function.\\)\\{ window\\._tno?S2Bam\\(\\); return; \\}#", $__k ) === 1, 'Ham bam buoc 1 tu chuyen sang 15 giay khi o trang buoc 2' );
