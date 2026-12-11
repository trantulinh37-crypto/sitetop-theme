<?php
/**
 * SiteTop.net V2 - Frontend AJAX Handlers
 * Updated: uses session_id instead of visit_id
 * Section: 40+ AJAX actions
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Detect obvious non-browser / scripted HTTP clients by User-Agent.
 * Used to harden the anti-fraud flag-setting endpoints (C2): a legit widget runs
 * inside a REAL browser, which never sends these signatures. This raises the bar against
 * curl/python/headless scripts forging the Origin header to farm rewards. It is NOT a
 * complete defense (UA is spoofable) — IP daily limit + fraud scoring remain the backstop.
 * Conservative list: only unambiguous tool signatures + empty UA is treated as allowed
 * (some privacy proxies strip UA) to avoid false positives against real users.
 */
if ( ! function_exists( 'sitetop_is_scripted_client' ) ) {
    function sitetop_is_scripted_client() {
        $ua = strtolower( $_SERVER['HTTP_USER_AGENT'] ?? '' );
        if ( $ua === '' ) return false; // empty UA: don't hard-block (privacy strip) — backstops handle it
        $signatures = array(
            'curl/', 'wget', 'python-requests', 'python-urllib', 'urllib', 'aiohttp',
            'go-http-client', 'okhttp', 'libwww', 'lwp::', 'scrapy', 'apache-httpclient',
            'httpclient', 'java/', 'jakarta', 'postmanruntime', 'insomnia', 'guzzlehttp',
            'node-fetch', 'axios/', 'got (', 'restsharp', 'winhttp', 'powershell',
            'headlesschrome', 'phantomjs', 'selenium', 'puppeteer', 'playwright',
        );
        foreach ( $signatures as $sig ) {
            if ( strpos( $ua, $sig ) !== false ) return true;
        }
        return false;
    }
}

/* MÁY ĐO DẤU VẾT PHIÊN (20/09/2026) — CHỈ GHI, KHÔNG CHẶN AI.

   Hai lần chặn trước đều trượt vì tôi suy ra cách công cụ gọi máy chủ rồi xây lớp chặn
   theo suy đoán đó. Lần này đo trước: mỗi phiên ghi một dòng cho MỖI CỔNG nó gọi, kèm
   những thứ chỉ máy chủ mới thấy — có Sec-Fetch không, Origin và referer là tên miền nào,
   widget có gửi kf/wv/bam/tt không, nhịp hiện diện đầu/cuối cách bao lâu, và mã được cấp
   bằng đường nào (sinh mới hay trả lại mã cũ). Một lượt công cụ chạy là đủ biết nó gửi gì
   và thiếu gì — hết đoán.

   Hai điều sống còn về tải, vì chính cổng thăm dò từng gây 503 (19/09):
   1. Chỉ ghi LẦN ĐẦU của mỗi cổng — điều kiện NOT LIKE nằm ngay trong câu SQL, nên cổng
      gọi mỗi 3 giây cũng chỉ tốn đúng một lần ghi.
   2. Đúng MỘT truy vấn mỗi lần ghi: CONCAT thẳng trong UPDATE, không đọc trước.
   Trần 2800 ký tự để một phiên lạ không phình cột. Tắt bằng option do_vet = 0. */
if ( ! function_exists( 'sitetop_ghi_vet' ) ) {
    function sitetop_ghi_vet( $sid, $cong, $them = '' ) {
        if ( ! sitetop_get_option( 'do_vet', 1 ) ) return;
        $sid = (string) $sid;
        if ( ! preg_match( '/^[A-Za-z0-9]{8,64}$/', $sid ) ) return;

        $lay_host = function ( $u ) {
            $h = $u ? parse_url( $u, PHP_URL_HOST ) : '';
            return $h ? preg_replace( '/^www\./', '', strtolower( $h ) ) : '-';
        };
        $sf  = strtolower( (string) ( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '' ) );
        $map = array( '' => 'THIEU', 'same-origin' => 'same-origin', 'same-site' => 'same-site',
                      'cross-site' => 'cross-site', 'none' => 'none' );
        $bo  = array( 't=' . date( 'H:i:s' ), 'sfs=' . ( $map[ $sf ] ?? $sf ) );
        if ( ! isset( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ) $bo[] = 'sfm=THIEU';
        $bo[] = 'd=' . ( isset( $_SERVER['HTTP_SEC_FETCH_DEST'] )
            ? strtolower( (string) $_SERVER['HTTP_SEC_FETCH_DEST'] ) : 'THIEU' );
        $bo[] = 'o=' . $lay_host( $_SERVER['HTTP_ORIGIN'] ?? '' );
        $bo[] = 'r=' . $lay_host( $_SERVER['HTTP_REFERER'] ?? '' );
        foreach ( array( 'kf', 'wv', 'bam', 'tt', 'vis', 'step2' ) as $k ) {
            if ( isset( $_POST[ $k ] ) && $_POST[ $k ] !== '' ) {
                $bo[] = $k . '=' . substr( sanitize_text_field( (string) $_POST[ $k ] ), 0, 12 );
            }
        }
        /* 01/12/2026: môi trường trình duyệt do widget đo (webdriver, hệ điều hành thật, màn hình, múi giờ,
           card đồ hoạ…) — CHỈ ĐO để so bot tự động với người thật, chưa chặn gì theo nó. */
        if ( isset( $_POST['mt'] ) && $_POST['mt'] !== '' ) {
            $bo[] = 'mt=' . substr( preg_replace( '/[^A-Za-z0-9,_\/x.\-]/', '', (string) $_POST['mt'] ), 0, 200 );
        }
        /* 04/12/2026: cú bấm nút widget (giữ bao lâu, lệch tâm, rê chuột trước…) — CHỈ ĐO, xem _ckStr trong widget.js.php. */
        if ( isset( $_POST['ck'] ) && $_POST['ck'] !== '' ) {
            $bo[] = 'ck=' . substr( preg_replace( '/[^A-Za-z0-9,\-]/', '', (string) $_POST['ck'] ), 0, 80 );
        }
        if ( $them !== '' ) $bo[] = $them;

        global $wpdb;
        $p = $wpdb->prefix . 'sitetop_';
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$p}shortlink_visits
                SET dau_vet = CONCAT( COALESCE( dau_vet, '' ), %s )
              WHERE session_id = %s
                AND CHAR_LENGTH( COALESCE( dau_vet, '' ) ) < 2800
                AND COALESCE( dau_vet, '' ) NOT LIKE %s",
            $cong . '[' . implode( ' ', $bo ) . "]\n",
            $sid,
            '%' . $wpdb->esc_like( $cong . '[' ) . '%'
        ) );
    }
}
/* Nhịp hiện diện của widget: nhịp ĐẦU cách đây bao lâu / nhịp CUỐI cách đây bao lâu.
   "KHONG" = phiên chưa từng có nhịp nào, tức trình duyệt chưa từng đứng trên web khách. */
if ( ! function_exists( 'sitetop_vet_nhip' ) ) {
    function sitetop_vet_nhip( $sid ) {
        $dau  = (int) get_transient( 'sitetop_nhip1_' . $sid );
        $cuoi = (int) get_transient( 'sitetop_seen_' . $sid );
        if ( $dau <= 0 && $cuoi <= 0 ) return 'nhip=KHONG';
        return 'nhip=' . ( $dau > 0 ? ( time() - $dau ) . 's' : '?' )
             . '/' . ( $cuoi > 0 ? ( time() - $cuoi ) . 's' : '?' );
    }
}

/* NGUỒN GỌI GIẢ — dựng trên SỐ ĐO HAI PHÍA ngày 20/09/2026, không suy đoán.

   Cùng một khuôn dấu vết, hai lượt trên cùng hệ thống:

   LƯỢT THẬT (mã 8983440F, người làm tay):
     xacminh[18:09:00 sfs=cross-site d=empty o=10xtools.in kf=1 vis=visible sid_gui=khong]
     capco  [18:09:00 sfs=cross-site ... co=url_matched,from_google]
     batgio/nhip/xinma/mamoi — TẤT CẢ cross-site.

   LƯỢT CÔNG CỤ (mã 27C11DE5):
     xacminh      [20:06:29 sfs=none o=google.com ... ] -> bị từ chối wrong_url
     capco        [20:06:30 sfs=none o=tylenhacai.in ... co=url_matched,from_google]
     batgio/nhip/xinma/mamoi — TẤT CẢ none.
   Nó đổi tên miền khai báo hai lần trong MỘT giây — người thật muốn đổi tên miền thì
   phải thật sự chuyển trang.

   Mọi trường khác giống hệt nhau: d=empty, kf=1, vis=visible, sid_gui=khong, có nhịp
   hiện diện. Chỉ Sec-Fetch-Site tách được hai bên.

   HAI MỨC CHẮC CHẮN, XỬ KHÁC NHAU — đây là chỗ khác hẳn bản hôm qua đã gỡ:
   - "chac" = none + Mode:cors + Dest:empty. Bộ ba này nghĩa là một XHR/fetch tự khai
     KHÔNG CÓ NƠI KHỞI PHÁT. Trình duyệt không sinh ra nổi: mọi fetch của một trang đều
     có nơi khởi phát (cross-site / same-origin / same-site), còn 'none' chỉ dành cho cú
     điều hướng do người dùng tự mở — mà cú đó mang Dest:document + Mode:navigate, không
     phải cors+empty. Đây đúng là chữ ký của request phát từ nền tiện ích. -> CHẶN.
   - "ngo" = none hoặc same-origin nhưng bộ ba không khớp. -> KHÔNG chặn, chỉ cắt tiền.
   - Thiếu header -> im lặng cho qua (trình duyệt đời cũ, proxy cắt header). Không bao
     giờ vì thiếu dữ liệu mà chặn người thật — đúng bài học hôm qua.

   Mức qua option nguon_gia_muc: 0 tắt / 1 chỉ gắn nhãn + cảnh báo / 2 cắt tiền + chặn "chac". */
if ( ! function_exists( 'sitetop_nguon_gia_loai' ) ) {
    function sitetop_nguon_gia_loai() {
        $s = strtolower( (string) ( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '' ) );
        if ( $s === '' ) return '';                                  // thiếu header -> không kết luận
        $m = strtolower( (string) ( $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '' ) );
        $d = strtolower( (string) ( $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '' ) );
        /* 26/11/2026 — bot Telegram "bot_vuot_link" (/bypass <link>): gọi thẳng các cổng widget
           (xacminh, batgio, xinma) bằng header của cú MỞ TRANG (Sec-Fetch-Dest: document,
           Mode: navigate), khai Origin = web khách. Widget thật là fetch nền → luôn empty/cors.
           Số đo trước khi chặn: 14 ngày, 112.918 lượt qua cổng xác minh, Dest=document CHỈ có ở
           38 lượt của bot ngày 26/11, 0 lượt được trả → xếp 'chac' (chặn tại cổng, không cấp mã)
           thay cho 'ngo' (chỉ cắt tiền, vẫn cấp mã → bot báo "vượt link thành công"). */
        if ( $d === 'document' || $m === 'navigate' ) return 'chac';
        if ( $s !== 'none' && $s !== 'same-origin' ) return '';      // cross-site/same-site -> widget thật
        if ( $s === 'none' && $m === 'cors' && $d === 'empty' ) return 'chac';
        return 'ngo';
    }
}
/* Gắn dấu phiên (để khâu trả thưởng cắt tiền) + ghi dấu vết + cảnh báo Telegram.
   Trả 'chan' khi ĐỦ điều kiện chặn thẳng; chuỗi rỗng nghĩa là cứ để đi tiếp. */
if ( ! function_exists( 'sitetop_nguon_gia_xu_ly' ) ) {
    function sitetop_nguon_gia_xu_ly( $sid, $cong ) {
        $loai = sitetop_nguon_gia_loai();
        if ( $loai === '' ) return '';
        $muc = (int) sitetop_get_option( 'nguon_gia_muc', 2 );
        if ( $muc < 1 ) return '';
        $sid = (string) $sid;
        if ( $sid !== '' ) {
            set_transient( 'sitetop_nguongia_' . $sid, $loai, 2 * HOUR_IN_SECONDS );
            if ( function_exists( 'sitetop_ghi_vet' ) ) {
                sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=' . $loai . ' cong=' . $cong );
            }
        }
        sitetop_canh_bao_nguon_gia( $sid, $cong, $loai );
        return ( $muc >= 2 && $loai === 'chac' ) ? 'chan' : '';
    }
}
/* PHIÊN ĐÃ BỊ GẮN DẤU NGUỒN GIẢ THÌ KHÔNG CẤP MÃ NỮA — chủ site chốt 04/10/2026.

   Trước bản này, mỗi cổng chỉ soi header của CHÍNH cú gọi đó. Kẻ gian gọi giả một nhát ở
   cổng xác minh, bị gắn dấu, rồi quay lại làm nhiệm vụ tử tế — và cổng xin mã thấy cú gọi
   sạch nên vẫn phát mã. Vết của lượt 780752 ngày 28/09 ghi đúng cảnh đó:

     xacminh  18:58:29  sfs=none o=google.com  -> nguon_gia loai=chac
     capco    19:00:21  sfs=cross-site o=tylenhacai.tv   (sạch)
     xinma    19:02:33  sfs=cross-site                   -> VẪN CẤP MÃ
     mamoi    19:02:33

   Dấu phiên đã nằm sẵn ở transient 2 giờ, chỉ là chưa ai đọc lại. Giờ đọc.

   Chỉ chặn khi dấu là "chac" — đúng mức mà cổng vẫn đang chặn tại chỗ. Loại "ngo" vẫn để
   đi tiếp (chỉ cắt tiền), giữ nguyên quyết định 20/09: không bao giờ chặn người thật vì
   một dấu yếu.

   Đo 14 ngày trước khi làm: 36 lượt bị gắn dấu rồi vẫn được cấp mã, trong đó 10 lượt mang
   dấu "chac". Cả 36 lượt KHÔNG lượt nào trả thưởng cho user hay trừ tiền khách — nên chốt
   này không đổi một đồng nào, chỉ chặn sớm hơn cho sạch. */
/* 29/11/2026 — bot_vuot_link bản 3: header mọi cổng đã giống hệt trình duyệt thật (kể cả bàn giao),
   nhưng HÀNH VI vẫn lộ. Widget thật chỉ gửi báo cáo hành vi (sitetop_report_behavior) lúc RỜI TRANG
   (beforeunload) — đi kèm dấu rời trang (sitetop_widget_left). Bot gửi nó ngay trước khi xin mã, cùng
   giây, không hề rời trang; lượt mở link khai referer đúng chuỗi https://www.google.com/ và máy Windows.
   Đo 60 ngày .net: 146 lượt khớp đủ bốn điều kiện — TẤT CẢ thuộc 14 tài khoản của họ công cụ này, chỉ từ
   26/11 (bản mới từ 28/11 14:00: 53/53 lượt khớp); 0 người thật (kể cả người thật có referer google.com
   như chithuong/moneytask tháng 10 — họ không gửi hành vi sát lúc xin mã). .one: 0 lượt.
   Chỉ soi khi đủ điều kiện rẻ trước (UA Windows + có báo cáo hành vi ≤3 giây + chưa rời trang) rồi mới
   đọc referer — không thêm truy vấn cho lượt thường. */
if ( ! function_exists( 'sitetop_hanh_vi_sat_xin_ma' ) ) {
    function sitetop_hanh_vi_sat_xin_ma( $sid ) {
        $sid = (string) $sid;
        if ( $sid === '' || (int) sitetop_get_option( 'nguon_gia_muc', 2 ) < 2 ) return false;
        if ( stripos( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'Windows NT' ) === false ) return false;
        $hv = (int) get_transient( 'sitetop_hv_' . $sid );
        if ( $hv <= 0 || time() - $hv > 3 ) return false;
        if ( get_transient( 'sitetop_left_' . $sid ) ) return false;      // đã rời trang thật → báo cáo hành vi là bình thường
        global $wpdb;
        $ref = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT referer FROM {$wpdb->prefix}sitetop_shortlink_visits WHERE session_id = %s ORDER BY id DESC LIMIT 1", $sid ) );
        return $ref === 'https://www.google.com/';
    }
}
/* 01/12/2026 — "Bot Vượt Link" (bot Telegram, ~3.500 user/tháng) khai MỌI lượt đúng một chuỗi trình duyệt
   "Windows NT 10.0; Win64; x64 … Chrome/141.0.0.0 Safari/537.36". Đo 14 ngày .net: 28 lượt Windows Chrome/141,
   27 lượt từ 00:35 01/12 — toàn cụm tài khoản bot; người thật Windows ở Chrome 156–158 (>8.000 lượt). Người thật
   còn dùng Chrome 141 chỉ ~3–5 người/tháng → chủ site chấp nhận chặn kèm lời nhắc CẬP NHẬT Chrome (cập nhật xong
   làm lại bình thường). Chỉ Chrome "thuần" (không Edge/Opera/Cốc Cốc…), danh sách bản bị chặn ở option
   chan_chrome_win (mặc định "141", để trống = tắt) — bot đổi bản thì thêm số vào, không cần sửa code. */
if ( ! function_exists( 'sitetop_ua_chrome_cu_bi_chan' ) ) {
    function sitetop_ua_chrome_cu_bi_chan( $ua = null ) {
        $ds = trim( (string) sitetop_get_option( 'chan_chrome_win', '141' ) );
        if ( $ds === '' ) return '';
        $ua = $ua === null ? (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : (string) $ua;
        if ( stripos( $ua, 'Windows NT' ) === false ) return '';
        if ( preg_match( '#\b(Edg|EdgA|OPR|CocCoc|coc_coc_browser|YaBrowser|Brave|Vivaldi|SamsungBrowser)/#i', $ua ) ) return '';
        if ( ! preg_match( '#Chrome/(\d+)\.0\.0\.0 Safari/537\.36$#', $ua, $m ) ) return '';
        $cam = array_filter( array_map( 'intval', preg_split( '/[\s,;]+/', $ds ) ) );
        return in_array( (int) $m[1], $cam, true ) ? (string) $m[1] : '';
    }
}
/* 04/12/2026 — bot_vuot_link chạy trình duyệt tự động có khung trang ĐẶT CỨNG 1366×768 trên màn hình 1920×1080.
   Widget đo (mt=) ở cổng bắt đầu đếm + xin mã. Đo .net 01–04/12: chuỗi "sc1920x1080,wi1366x768" có ở 161 lượt,
   22 tài khoản, ~150 IP, 100% referer giả https://www.google.com/ + UA xoay Chrome 136/142/145/146/150 (đúng bộ UA
   bot ghi nhận 29/11); trong 12.655 lượt có số đo KHÔNG có người thật nào (khung trang người thật luôn trừ thanh
   công cụ trình duyệt, không ra số tròn đúng cỡ màn hình chuẩn). Trước khi chặn: khách bị trừ ~150 lượt, bot lấy
   được mã + link đích.
   Option chan_mt_mau: các mẫu cách nhau bằng dấu | hoặc xuống dòng; mt chứa NGUYÊN một mẫu là trúng. Để trống = tắt.
   Bot đổi khung trang thì thêm mẫu mới vào option, không cần sửa code. Chỉ chặn theo PHIÊN (dấu 'chac'),
   không khoá tài khoản/IP. */
if ( ! function_exists( 'sitetop_mt_bot_trung' ) ) {
    function sitetop_mt_bot_trung( $mt = null ) {
        $ds = trim( (string) sitetop_get_option( 'chan_mt_mau', 'sc1920x1080,wi1366x768' ) );
        $mt = $mt === null ? (string) ( $_POST['mt'] ?? '' ) : (string) $mt;
        if ( $mt === '' ) return '';
        if ( $ds === '' ) return sitetop_mt_bot_kieu2( $mt ) ? 'kieu2' : '';
        foreach ( preg_split( '/[|\r\n]+/', $ds ) as $mau ) {
            $mau = trim( $mau );
            if ( $mau !== '' && strpos( $mt, $mau ) !== false ) return $mau;
        }
        if ( sitetop_mt_bot_kieu2( $mt ) ) return 'kieu2';
        return '';
    }
}
/* 08/12/2026 — bot_vuot_link ĐỔI KHUNG: bỏ 1920x1080/1366x768, nay xoay nhiều cỡ màn (1536x864, 1920x1080,
   1366x768, 2560x1440) nhưng cửa sổ LUÔN hẹp hơn màn đúng 16px (wi = sc − 16: cửa sổ đặt bằng cỡ màn, trừ
   viền ẩn 8px mỗi bên của Windows — Chrome người thật phóng to thì wi = sc), múi giờ Asia/Bangkok, Chrome
   cũ 136–150. Đo lại từ 04/12: .net khớp 36 lượt (29 Bypass + 7 lọt ăn tiền, 11 tài khoản, 0 hanhvi, 0 bước 2),
   .one 17 lượt; người thật khớp 0 (2 lượt trùng khung đều Chrome ≥155 — loại nhờ vế Chrome).
   Option chan_mt_kieu2: 1 bật (mặc định), 0 tắt. chan_mt_chrome_duoi: Chrome dưới số này mới tính (155). */
if ( ! function_exists( 'sitetop_mt_bot_kieu2' ) ) {
    function sitetop_mt_bot_kieu2( $mt, $ua = null ) {
        if ( ! (int) sitetop_get_option( 'chan_mt_kieu2', 1 ) ) return false;
        $mt = (string) $mt;
        if ( strpos( $mt, 'pfWin32' ) === false ) return false;
        if ( ! preg_match( '/(?:^|,)sc(\d+)x\d+,wi(\d+)x\d+/', $mt, $m ) ) return false;
        if ( (int) $m[1] - (int) $m[2] !== 16 ) return false;
        if ( ! preg_match( '/(?:^|,)tz([^,]+)/', $mt, $t ) || $t[1] !== 'Asia/Bangkok' ) return false;
        $ua = $ua === null ? (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : (string) $ua;
        if ( ! preg_match( '#Chrome/(\d+)#', $ua, $c ) ) return false;
        return (int) $c[1] < (int) sitetop_get_option( 'chan_mt_chrome_duoi', 155 );
    }
}
/* 09/12/2026 — CÔNG CỤ "Chrome 138 + example.com": mở widget trên example.com (trang mẫu, không ai thật
   ghé), không gửi vân tay máy mt, nguồn trống, không chạm/cuộn. Từ 06/12 tới 08/12: 715 lượt, 34 tài khoản,
   276 lượt ăn thưởng, khách bị trừ 582 lượt — lọt hết các lớp cũ vì không có mt. Chủ site: chặn cứng.
   Gọi từ (Origin hoặc Referer) thuộc tên miền trong option chan_host_gia (mặc định example.com/.org/.net,
   kể cả tên miền con) → dấu 'chac' cho PHIÊN, không khoá tài khoản/IP. Để trống option = tắt. */
if ( ! function_exists( 'sitetop_host_gia_trung' ) ) {
    function sitetop_host_gia_trung() {
        $ds = trim( (string) sitetop_get_option( 'chan_host_gia', 'example.com|example.org|example.net' ) );
        if ( $ds === '' ) return '';
        foreach ( array( $_SERVER['HTTP_ORIGIN'] ?? '', $_SERVER['HTTP_REFERER'] ?? '' ) as $u ) {
            $h = $u ? strtolower( (string) parse_url( (string) $u, PHP_URL_HOST ) ) : '';
            if ( $h === '' ) continue;
            foreach ( preg_split( '/[|\r\n,]+/', $ds ) as $mien ) {
                $mien = strtolower( trim( $mien ) );
                if ( $mien === '' ) continue;
                if ( $h === $mien || substr( $h, -strlen( '.' . $mien ) ) === '.' . $mien ) return $h;
            }
        }
        return '';
    }
}
if ( ! function_exists( 'sitetop_host_gia_xu_ly' ) ) {
    function sitetop_host_gia_xu_ly( $sid, $cong ) {
        if ( (int) sitetop_get_option( 'nguon_gia_muc', 2 ) < 2 ) return false;
        $h = sitetop_host_gia_trung();
        if ( $h === '' ) return false;
        set_transient( 'sitetop_nguongia_' . $sid, 'chac', 2 * HOUR_IN_SECONDS );
        sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=chac cong=' . $cong . '_host h=' . $h );
        sitetop_canh_bao_nguon_gia( $sid, $cong . '_host', 'chac' );
        return true;
    }
}
/* Trúng mẫu → gắn dấu 'chac' cho phiên (các cổng sau đọc sitetop_nguon_gia_da_danh_dau) + vết + cảnh báo. */
if ( ! function_exists( 'sitetop_mt_bot_xu_ly' ) ) {
    function sitetop_mt_bot_xu_ly( $sid, $cong ) {
        if ( (int) sitetop_get_option( 'nguon_gia_muc', 2 ) < 2 ) return false;
        $mau = sitetop_mt_bot_trung();
        if ( $mau === '' ) return false;
        set_transient( 'sitetop_nguongia_' . $sid, 'chac', 2 * HOUR_IN_SECONDS );
        sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=chac cong=' . $cong . '_mt' );
        sitetop_canh_bao_nguon_gia( $sid, $cong . '_mt', 'chac' );
        return true;
    }
}
/* XIN MÃ KHÔNG CÓ CÚ BẤM THẬT (09/12/2026, Bot Vượt Link khung Windows Chrome 158 1920×945 lọt lúc 13:11).
   Widget bản mới gửi mt (thông tin máy) kèm ck (đo cú bấm nút lấy mã) trong CÙNG một lần gọi. Có mt mà
   thiếu ck = widget thật nhưng nút KHÔNG được bấm — bot gọi thẳng hàm lấy mã. Đo 09/12: 22/4.565 lượt
   có mt thiếu ck; thêm điều kiện cả phiên không có báo cáo hanhvi (chạm/cuộn) thì còn ~15, toàn tài khoản bot.
   Widget cũ còn trong cache (không gửi mt) không bị đụng. Chặn THEO PHIÊN (dấu 'chac'), không khoá user/IP.
   Tắt tức thì: option chan_thieu_ck = 0. */
if ( ! function_exists( 'sitetop_thieu_ck_trung' ) ) {
    function sitetop_thieu_ck_trung( $sid, $mt = null, $ck = null, $dau_vet = null ) {
        if ( ! (int) sitetop_get_option( 'chan_thieu_ck', 1 ) ) return false;
        $mt = $mt === null ? (string) ( $_POST['mt'] ?? '' ) : (string) $mt;
        $ck = $ck === null ? (string) ( $_POST['ck'] ?? '' ) : (string) $ck;
        if ( $mt === '' || $ck !== '' ) return false;
        if ( $dau_vet === null ) {
            global $wpdb;
            $dau_vet = (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT dau_vet FROM {$wpdb->prefix}sitetop_shortlink_visits WHERE session_id = %s", $sid ) );
        }
        return strpos( (string) $dau_vet, 'hanhvi[' ) === false;
    }
}
if ( ! function_exists( 'sitetop_thieu_ck_xu_ly' ) ) {
    function sitetop_thieu_ck_xu_ly( $sid, $cong ) {
        if ( (int) sitetop_get_option( 'nguon_gia_muc', 2 ) < 2 ) return false;
        if ( ! sitetop_thieu_ck_trung( $sid ) ) return false;
        set_transient( 'sitetop_nguongia_' . $sid, 'chac', 2 * HOUR_IN_SECONDS );
        sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=chac cong=' . $cong . '_ck' );
        sitetop_canh_bao_nguon_gia( $sid, $cong . '_ck', 'chac' );
        return true;
    }
}
/* Cú bàn giao (fetch ngầm của trang nhiệm vụ) mà mang header "mở trang" — xem sitetop_ajax_task_handoff(). */
/* Cổng bắt giờ / xin mã KHÔNG mang số đo máy mt= (11/12/2026).
   Widget hiện tại LUÔN gắn mt vào 2 lời gọi này (hàm ajax() tự thêm _mtDo(), lỗi thì vẫn ra 'er'),
   nên thiếu mt = client không phải widget đang phục vụ: công cụ chạy bản sao widget CŨ (tự gửi
   session_id, còn gửi captcha dù captcha đã tắt) hoặc bot gửi mt ở bắt giờ rồi bỏ ở xin mã để lách
   luật thiếu cú bấm 09/12. Đo 08–11/12 .net: 322 lượt Kasumidev1 + cụm tk bot quen, 0 lượt có cú bấm thật.
   Option chan_thieu_mt (1 = chặn, 0 = tắt). */
if ( ! function_exists( 'sitetop_thieu_mt_xu_ly' ) ) {
    function sitetop_thieu_mt_xu_ly( $sid, $cong ) {
        if ( ! (int) sitetop_get_option( 'chan_thieu_mt', 1 ) ) return false;
        if ( (int) sitetop_get_option( 'nguon_gia_muc', 2 ) < 2 ) return false;
        if ( (string) $sid === '' ) return false;
        if ( trim( (string) ( $_POST['mt'] ?? '' ) ) !== '' ) return false;
        set_transient( 'sitetop_nguongia_' . $sid, 'chac', 2 * HOUR_IN_SECONDS );
        sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=chac cong=' . $cong . '_mt0' );
        sitetop_canh_bao_nguon_gia( $sid, $cong . '_mt0', 'chac' );
        return true;
    }
}
/* WIDGET GIẢ — chặn cứng theo PHIÊN (11/12/2026). Chủ site yêu cầu "soi bypass thật kỹ, chặn cứng
   bot và user dùng code để bypass, không ảnh hưởng người thật vượt link".

   Mỗi luật dưới đây là một điều widget thật KHÔNG THỂ làm — không phải một nét "giống bot":
     mtsai     số đo máy mt= sai khuôn _mtDo() (widget luôn gửi đủ 12 mục theo đúng thứ tự,
               lỗi giữa chừng thì kết bằng 'er'). Công cụ gõ tay: "wd0", "wd0,pfWin32,gl-"…
     cksai     cú bấm ck= sai khuôn _ckStr (công cụ gửi "sitetopsid").
     uachrome / uafirefox  UA xưng Chrome/Firefox ≥ 90 mà không có Sec-Fetch-Site — trình duyệt
               thật từ bản 76/90 luôn gửi header này cho mọi lời gọi tới https; chỉ client tự viết
               (Python, Postman, công cụ đổi UA) mới thiếu.
     solech    Sec-Fetch-Site = same-origin mà Origin là tên miền KHÁC máy chủ — trình duyệt không
               bao giờ tự mâu thuẫn như vậy; chỉ tiện ích/userscript gọi hộ mới ra.
     xacminh_sid  cổng xác minh nhận session_id do client tự gửi — widget thật để máy chủ tự dò.
     captcha_tat  gọi cổng captcha khi captcha widget đang TẮT — widget thật không vẽ captcha.

   Đo 09–11/12 trên .net: ~16.000 lượt được trả bình thường không lượt nào dính; dính toàn cụm tài
   khoản bot quen (Kasumidev1, vietnoname, hanaminikata, Hai2007, aot, chillmod…) và máy 1920x1080
   NVIDIA dùng chung cho 9 tài khoản. Chỉ gắn dấu 'chac' cho PHIÊN — không khoá tài khoản, không
   khoá IP; mở lại link là phiên mới. Tắt cả bộ: option chan_widget_gia = 0. */
if ( ! function_exists( 'sitetop_widget_gia_bat' ) ) {
    function sitetop_widget_gia_bat() {
        return (int) sitetop_get_option( 'chan_widget_gia', 1 ) && (int) sitetop_get_option( 'nguon_gia_muc', 2 ) >= 2;
    }
}
if ( ! function_exists( 'sitetop_widget_gia_chot' ) ) {
    function sitetop_widget_gia_chot( $sid, $ma ) {
        $sid = (string) $sid;
        if ( $sid === '' ) return;
        set_transient( 'sitetop_nguongia_' . $sid, 'chac', 2 * HOUR_IN_SECONDS );
        sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=chac cong=' . $ma );
        sitetop_canh_bao_nguon_gia( $sid, $ma, 'chac' );
    }
}
if ( ! function_exists( 'sitetop_mt_dung_khuon' ) ) {
    function sitetop_mt_dung_khuon( $mt ) {
        $khuon = array( 'wd' => '[01]', 'pf' => '[A-Za-z0-9_\/.\-]*', 'up' => '[A-Za-z0-9_\/.\-]*', 'sc' => '\d+x\d+',
            'wi' => '\d+x\d+', 'dp' => '[A-Za-z0-9_\/.\-]*', 'tz' => '[A-Za-z0-9_\/.\-]*', 'hc' => '\d+', 'tp' => '\d+',
            'pl' => '\d+', 'lg' => '\d+', 'gl' => '[A-Za-z0-9_\/.\-]*' );
        $ten = array_keys( $khuon );
        $t   = explode( ',', (string) $mt );
        $er  = ( end( $t ) === 'er' );
        if ( $er ) array_pop( $t );
        if ( count( $t ) > 12 || ( ! $er && count( $t ) !== 12 ) ) return false;
        foreach ( array_values( $t ) as $i => $x ) {
            if ( ! preg_match( '/^' . $ten[ $i ] . $khuon[ $ten[ $i ] ] . '$/', $x ) ) return false;
        }
        return true;
    }
}
if ( ! function_exists( 'sitetop_ck_dung_khuon' ) ) {
    function sitetop_ck_dung_khuon( $ck ) {
        $n = '(-?\d+|NaN)';
        return (bool) preg_match( '/^d' . $n . ',x' . $n . ',y' . $n . ',m\d+,p[A-Za-z\-]?,t[01],s' . $n . ',v' . $n . ',n\d+$/', (string) $ck );
    }
}
if ( ! function_exists( 'sitetop_widget_gia_dau_hieu' ) ) {
    function sitetop_widget_gia_dau_hieu() {
        $mt = trim( (string) wp_unslash( $_POST['mt'] ?? '' ) );
        if ( $mt !== '' && ! sitetop_mt_dung_khuon( $mt ) ) return 'mtsai';
        $ck = trim( (string) wp_unslash( $_POST['ck'] ?? '' ) );
        if ( $ck !== '' && ! sitetop_ck_dung_khuon( $ck ) ) return 'cksai';
        $sf = strtolower( trim( (string) ( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '' ) ) );
        $ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
        if ( $sf === '' ) {
            if ( strpos( $ua, 'CriOS' ) === false && preg_match( '#Chrome/(\d+)#', $ua, $m ) && (int) $m[1] >= 90 ) return 'uachrome';
            if ( strpos( $ua, 'FxiOS' ) === false && preg_match( '#Firefox/(\d+)#', $ua, $m ) && (int) $m[1] >= 90 ) return 'uafirefox';
        }
        if ( $sf === 'same-origin' ) {
            $o = strtolower( (string) parse_url( (string) ( $_SERVER['HTTP_ORIGIN'] ?? '' ), PHP_URL_HOST ) );
            $h = strtolower( (string) preg_replace( '/:\d+$/', '', (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) );
            if ( $o !== '' && $h !== '' && $o !== $h ) return 'solech';
        }
        return '';
    }
}
if ( ! function_exists( 'sitetop_widget_gia_xu_ly' ) ) {
    function sitetop_widget_gia_xu_ly( $sid, $cong ) {
        if ( (string) $sid === '' || ! sitetop_widget_gia_bat() ) return false;
        $ma = sitetop_widget_gia_dau_hieu();
        if ( $ma === '' ) return false;
        sitetop_widget_gia_chot( $sid, $cong . '_' . $ma );
        return true;
    }
}
if ( ! function_exists( 'sitetop_ban_giao_kieu_mo_trang' ) ) {
    function sitetop_ban_giao_kieu_mo_trang() {
        $d = strtolower( (string) ( $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '' ) );
        $m = strtolower( (string) ( $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '' ) );
        return $d === 'document' || $m === 'navigate';
    }
}
if ( ! function_exists( 'sitetop_nguon_gia_da_danh_dau' ) ) {
    function sitetop_nguon_gia_da_danh_dau( $sid ) {
        $sid = (string) $sid;
        if ( $sid === '' ) return false;
        if ( (int) sitetop_get_option( 'nguon_gia_muc', 2 ) < 2 ) return false;
        return get_transient( 'sitetop_nguongia_' . $sid ) === 'chac';
    }
}

/* Cảnh báo Telegram, gộp theo TÀI KHOẢN chủ shortlink 2 giờ/lần — kẻ cày xoay hàng chục
   IP nên gộp theo IP gần như vô hiệu (bài học 08/09/2026). */
if ( ! function_exists( 'sitetop_canh_bao_nguon_gia' ) ) {
    function sitetop_canh_bao_nguon_gia( $sid, $cong, $loai ) {
        if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
        global $wpdb;
        $ip  = function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
        $p   = $wpdb->prefix . 'sitetop_';
        $chu = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT user_id FROM {$p}shortlink_visits WHERE session_id = %s LIMIT 1", (string) $sid ) );
        $ten = 'không tra được';
        if ( $chu > 0 ) { $u = get_userdata( $chu ); $ten = $u ? $u->user_login : ( 'ID ' . $chu ); }
        $khoa = 'st_nguongia_bao_' . ( $chu > 0 ? 'u' . $chu : md5( (string) $ip ) );
        if ( get_transient( $khoa ) ) return;
        set_transient( $khoa, 1, 2 * HOUR_IN_SECONDS );
        sitetop_telegram_notify_admin(
            $loai === 'chac' ? '🎭 Nguồn gọi giả — ĐÃ CHẶN' : '🎭 Nguồn gọi giả — chỉ cắt tiền',
            array(
                'Session'   => (string) $sid,
                'Cổng'      => $cong,
                'Tài khoản' => $ten,
                'IP'        => $ip,
                'Origin'    => substr( (string) ( $_SERVER['HTTP_ORIGIN'] ?? '' ), 0, 80 ),
                'Thiết bị'  => function_exists( 'sitetop_mo_ta_thiet_bi' ) ? sitetop_mo_ta_thiet_bi( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : '',
                'Dấu hiệu'  => 'Sec-Fetch-Site=' . ( $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '-' )
                             . ' Mode=' . ( $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '-' )
                             . ' Dest=' . ( $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '-' )
                             . ' — widget thật luôn cross-site',
            ) );
    }
}

/* REFERER LỆCH ORIGIN — lớp thứ hai của "nguồn gọi giả", dựng trên SỐ ĐO ngày 24/09/2026.

   Chủ site hỏi vì sao camp 424 "zowin zowin.lifestyle" CHƯA gắn top.js trên web khách mà một
   tài khoản vẫn lấy mã 8 lần lúc 08h. Log máy chủ trả lời: IP đó gửi 96 request, KHÔNG lần nào
   tải /top.js, chỉ 1 file tĩnh — tức không có trình duyệt nào mở trang đích. Nó gọi thẳng
   admin-ajax và TỰ ĐẶT header cho giống widget thật:
     xacminh/capco/batgio/xinma [sfs=cross-site o=zowin.lifestyle r=google.com kf=1 vis=visible]
   Nó còn lấy token captcha qua chính /widget-captcha/?origin=… của mình, chờ đủ 70 giây, đổi
   IP mỗi lượt (958 IP cho 1.039 lượt, trộn Viettel/FPT/VNPT — điện thoại thật không nhảy được
   giữa các nhà mạng) và đổi User-Agent (36 chuỗi, toàn Chrome đời 128–132).

   CHỖ NÓ KHÔNG DỰNG ĐƯỢC CHO KHỚP: widget thật nằm TRÊN trang đích nên trình duyệt đặt
   Referer = chính trang đích, tức host(Referer) == host(Origin). Bot khai Origin là web khách
   nhưng Referer là google.com — chỉ cần so hai header là lộ. (Cờ "đã qua Google" lấy từ THAM SỐ
   $_POST['referer'] chứ không từ header, nên header Referer=google là thừa với luồng thật.)

   SỐ ĐO 24 GIỜ tại cổng xacminh trước khi bật: 26.010 lượt có Referer == Origin (54 tài khoản,
   widget thật) / 414 lượt lệch — và 414 lượt đó chỉ thuộc ĐÚNG 2 tài khoản. Không lượt thật nào
   dính. Thiếu một trong hai header -> KHÔNG kết luận (trình duyệt cắt referer, proxy bỏ header).

   Mức qua option ref_lech_muc: 0 tắt / 1 chỉ gắn nhãn + cảnh báo / 2 chặn cổng + cắt tiền. */
if ( ! function_exists( 'sitetop_host_header' ) ) {
    function sitetop_host_header( $u ) {
        $h = parse_url( trim( (string) $u ), PHP_URL_HOST );
        return $h ? preg_replace( '/^www\./', '', strtolower( $h ) ) : '';
    }
}
if ( ! function_exists( 'sitetop_ref_lech_loai' ) ) {
    function sitetop_ref_lech_loai() {
        $o = sitetop_host_header( $_SERVER['HTTP_ORIGIN'] ?? '' );
        $r = sitetop_host_header( $_SERVER['HTTP_REFERER'] ?? '' );
        if ( $o === '' || $r === '' ) return '';   // thiếu -> không kết luận, không bao giờ oan
        return $o === $r ? '' : 'lech';
    }
}
/* Gắn dấu phiên (khâu trả thưởng đọc để cắt tiền) + ghi dấu vết + cảnh báo Telegram.
   Trả 'chan' khi ở mức 2; chuỗi rỗng nghĩa là cứ để đi tiếp. */
if ( ! function_exists( 'sitetop_ref_lech_xu_ly' ) ) {
    function sitetop_ref_lech_xu_ly( $sid, $cong ) {
        if ( sitetop_ref_lech_loai() === '' ) return '';
        $muc = (int) sitetop_get_option( 'ref_lech_muc', 2 );
        if ( $muc < 1 ) return '';
        $o   = sitetop_host_header( $_SERVER['HTTP_ORIGIN'] ?? '' );
        $r   = sitetop_host_header( $_SERVER['HTTP_REFERER'] ?? '' );
        $sid = (string) $sid;
        if ( $sid !== '' ) {
            set_transient( 'sitetop_reflech_' . $sid, 1, 2 * HOUR_IN_SECONDS );
            if ( function_exists( 'sitetop_ghi_vet' ) ) {
                sitetop_ghi_vet( $sid, 'ref_lech', 'o=' . $o . ' r=' . $r . ' cong=' . $cong );
            }
        }
        sitetop_canh_bao_ref_lech( $sid, $cong, $o, $r );
        return $muc >= 2 ? 'chan' : '';
    }
}
/* Cảnh báo Telegram, gộp theo TÀI KHOẢN 2 giờ/lần — kẻ cày xoay hàng trăm IP nên gộp theo IP
   gần như vô hiệu (bài học 08/09/2026). */
if ( ! function_exists( 'sitetop_canh_bao_ref_lech' ) ) {
    function sitetop_canh_bao_ref_lech( $sid, $cong, $o, $r ) {
        if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
        global $wpdb;
        $ip  = function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
        $p   = $wpdb->prefix . 'sitetop_';
        $chu = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT user_id FROM {$p}shortlink_visits WHERE session_id = %s LIMIT 1", (string) $sid ) );
        $ten = 'không tra được';
        if ( $chu > 0 ) { $u = get_userdata( $chu ); $ten = $u ? $u->user_login : ( 'ID ' . $chu ); }
        $khoa = 'st_reflech_bao_' . ( $chu > 0 ? 'u' . $chu : md5( (string) $ip ) );
        if ( get_transient( $khoa ) ) return;
        set_transient( $khoa, 1, 2 * HOUR_IN_SECONDS );
        sitetop_telegram_notify_admin(
            (int) sitetop_get_option( 'ref_lech_muc', 2 ) >= 2 ? '🎭 Referer lệch Origin — ĐÃ CHẶN' : '🎭 Referer lệch Origin — chỉ ghi nhận',
            array(
                'Session'   => (string) $sid,
                'Cổng'      => $cong,
                'Tài khoản' => $ten,
                'IP'        => $ip,
                'Origin'    => $o,
                'Referer'   => $r,
                'Thiết bị'  => function_exists( 'sitetop_mo_ta_thiet_bi' ) ? sitetop_mo_ta_thiet_bi( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : '',
                'Dấu hiệu'  => 'Widget thật nằm trên trang đích nên Referer LUÔN bằng Origin',
            ) );
    }
}

/* PHÁT HIỆN CÔNG CỤ BYPASS DẠNG USERSCRIPT (Tampermonkey/Violentmonkey).
   Bộ lọc bot theo User-Agent ở trên KHÔNG bắt được loại này: chúng gọi bằng
   GM_xmlhttpRequest nên mang đúng UA Chrome của trình duyệt thật. Nhưng GM_xmlhttpRequest
   phát request từ NỀN của tiện ích, không kèm nhóm header Sec-Fetch-* mà trình duyệt tự
   gắn cho MỌI fetch/XHR thật của trang. Một UA tự nhận là Chrome/Chromium/Edge đời mới
   (đều gửi Sec-Fetch từ v76) mà lại THIẾU HẲN Sec-Fetch-Mode = mâu thuẫn → client giả lập.
   Chỉ xét nhóm Chromium >= 90 để chừa biên rất rộng; trình duyệt cũ/lạ (kể cả Safari,
   webview không khai Chrome) trả false — KHÔNG kết luận, nên không thể oan người thật. */
if ( ! function_exists( 'sitetop_dau_hieu_cong_cu' ) ) {
    function sitetop_dau_hieu_cong_cu() {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if ( ! preg_match( '#(?:Chrome|Chromium|Edg)/(\d+)#', $ua, $m ) ) return false;
        if ( (int) $m[1] < 90 ) return false;
        // Trình duyệt thật gửi Sec-Fetch-Mode cho mọi fetch/XHR; GM_xmlhttpRequest thì không.
        return ! isset( $_SERVER['HTTP_SEC_FETCH_MODE'] );
    }
}

/* Ghi nhận một phiên đang bị thao túng bằng công cụ: đặt cờ để KHÂU TRẢ THƯỞNG
   (sitetop_verify_and_pay) từ chối tiền — KHÔNG chặn nội dung, tránh oan người thật —
   rồi bắn cảnh báo Telegram cho admin (mỗi IP tối đa 1 lần / 10 phút cho khỏi ngập). */
if ( ! function_exists( 'sitetop_ghi_nhan_cong_cu' ) ) {
    function sitetop_ghi_nhan_cong_cu( $sid ) {
        $sid = (string) $sid;
        if ( $sid === '' ) return;
        if ( get_transient( 'sitetop_congcu_' . $sid ) ) return; // đã ghi, khỏi lặp
        set_transient( 'sitetop_congcu_' . $sid, 1, 2 * HOUR_IN_SECONDS );

        if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
        $ip = function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
        $khoa = 'st_congcu_bao_' . md5( (string) $ip );
        if ( get_transient( $khoa ) ) return;                    // đã báo IP này gần đây
        set_transient( $khoa, 1, 10 * MINUTE_IN_SECONDS );

        global $wpdb; $p = $wpdb->prefix . 'sitetop_';
        $v = $wpdb->get_row( $wpdb->prepare(
            "SELECT v.step, kc.title AS camp, u.user_login
               FROM {$p}shortlink_visits v
               LEFT JOIN {$p}keyword_campaigns kc ON kc.id = v.campaign_id
               LEFT JOIN {$wpdb->users} u ON u.ID = v.user_id
              WHERE v.session_id = %s", $sid ) );
        sitetop_telegram_notify_admin( '🕵️ Nghi dùng công cụ bypass', array(
            'User'       => $v->user_login ?? '—',
            'Chiến dịch' => $v->camp ?? '—',
            'Session'    => $sid,
            'Step'       => $v->step ?? '—',
            'IP'         => $ip,
            'Thiết bị'   => function_exists( 'sitetop_mo_ta_thiet_bi' )
                ? sitetop_mo_ta_thiet_bi( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : '',
            'Dấu hiệu'   => 'UA Chrome nhưng thiếu Sec-Fetch (GM_xmlhttpRequest)',
        ) );
    }
}

/* Mức xử lý công cụ ở 2 cổng widget-only (widget_verify_access + get_code). Hai cổng này
   CHỈ widget thật (cross-origin từ web khách, XHR chuẩn) gọi, nên request thật luôn kèm
   Sec-Fetch; công cụ giả Origin bằng GM_xmlhttpRequest thì thiếu. Nhưng vài webview/trình
   duyệt lạ ở VN khai UA Chrome mà cũng thiếu Sec-Fetch -> chặn cứng NGAY có thể oan.
   Nên dùng 3 mức qua option congcu_hard_block:
     0 = tắt hẳn (chỉ còn lớp cắt thưởng congcu_bypass_guard)
     1 = QUAN SÁT: cảnh báo Telegram + gắn cờ cắt thưởng, KHÔNG chặn nội dung
     2 = CHẶN CỨNG (mặc định): không cấp url_matched / không cấp mã.
   Chạy mức 1 vài ngày, soi cảnh báo có dính người thật không, sạch thì nâng lên 2. */
if ( ! function_exists( 'sitetop_congcu_muc' ) ) {
    function sitetop_congcu_muc() {
        if ( ! function_exists( 'sitetop_dau_hieu_cong_cu' ) || ! sitetop_dau_hieu_cong_cu() ) return 0;
        return (int) sitetop_get_option( 'congcu_hard_block', 2 );
    }
}

/* Widget báo nó đang chạy trong IFRAME (kf=0) — dấu hiệu công cụ tải trang đích ở tab/iframe
   nền để widget thật chạy hộ. Widget người dùng thật nhúng trực tiếp -> kf=1. kf THIẾU (widget
   bản cũ) -> coi như khung chính, KHÔNG xử lý (fail-open, tránh oan lúc web khách chưa cập nhật).
   Mức qua option iframe_hard_block: 0 tắt / 1 quan sát (cảnh báo) / 2 chặn. Mặc định 1 để ĐO
   trước — sợ có web khách nhúng widget trong iframe hợp lệ; sạch rồi mới nâng 2. */
if ( ! function_exists( 'sitetop_iframe_muc' ) ) {
    function sitetop_iframe_muc() {
        if ( ( $_POST['kf'] ?? '' ) !== '0' ) return 0;       // khung chính hoặc thiếu -> bỏ qua
        return (int) sitetop_get_option( 'iframe_hard_block', 1 );
    }
}
/* Widget báo trang đích bị GIẢ LẬP (tham số gt, 14/11/2026): bit 1 = document.referrer bị ghi
   đè (giả "đến từ Google"), bit 2 = có bảng điều khiển công cụ "SiteTop Bypass" trong trang.
   Người thật không bao giờ có hai dấu này. gt THIẾU (widget bản cũ còn trong cache) -> bỏ qua.
   Mức qua option gialap_hard_block: 0 tắt / 1 quan sát (cảnh báo + cắt thưởng) / 2 chặn (mặc định). */
if ( ! function_exists( 'sitetop_gialap_muc' ) ) {
    function sitetop_gialap_muc() {
        /* CHỈ bit 2 (bảng "SiteTop Bypass" trong trang) mới xử lý. Bit 1 (referrer bị ghi đè)
           BẬT NHẦM với người thật trên web Kubet (m.538timebet.com, m.607timebet.com — 14/11/2026,
           129 IP/10 phút, chủ site tự làm cũng bị chặn): script bên thứ ba trên web khách tự ghi
           đè document.referrer. Bit 1 giờ chỉ ghi vết để đo (sitetop_canh_bao_gialap). */
        $gt = (int) ( $_POST['gt'] ?? 0 );
        if ( ! ( $gt & 2 ) ) return 0;
        return (int) sitetop_get_option( 'gialap_hard_block', 2 );
    }
}
if ( ! function_exists( 'sitetop_canh_bao_gialap' ) ) {
    function sitetop_canh_bao_gialap( $sid ) {
        $sid = (string) $sid;
        $gt  = (int) ( $_POST['gt'] ?? 0 );
        if ( ! ( $gt & 2 ) ) {   // chỉ bit 1: ghi vết để đo, KHÔNG đánh dấu phiên, KHÔNG báo Telegram
            if ( $sid !== '' && $gt > 0 && function_exists( 'sitetop_ghi_vet' ) ) sitetop_ghi_vet( $sid, 'gialap', 'gt=' . $gt . ' chi_do' );
            return;
        }
        $dau = trim( ( $gt & 1 ? 'referrer bị ghi đè (giả Google) ' : '' ) . ( $gt & 2 ? 'có bảng "SiteTop Bypass" trong trang' : '' ) );
        if ( $sid !== '' ) {
            // Ghi dấu phiên: verify_and_pay cắt thưởng, get_code từ chối kể cả khi cú sau không gửi gt.
            set_transient( 'sitetop_gialap_' . $sid, $gt, 2 * HOUR_IN_SECONDS );
            if ( function_exists( 'sitetop_ghi_vet' ) ) sitetop_ghi_vet( $sid, 'gialap', 'gt=' . $gt );
        }
        if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
        $ip = function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
        $khoa = 'st_gialap_bao_' . md5( (string) $ip );
        if ( get_transient( $khoa ) ) return;
        set_transient( $khoa, 1, 10 * MINUTE_IN_SECONDS );
        global $wpdb; $p = $wpdb->prefix . 'sitetop_';
        $v = $sid !== '' ? $wpdb->get_row( $wpdb->prepare(
            "SELECT kc.title AS camp, u.user_login FROM {$p}shortlink_visits v
               LEFT JOIN {$p}keyword_campaigns kc ON kc.id = v.campaign_id
               LEFT JOIN {$wpdb->users} u ON u.ID = v.user_id WHERE v.session_id = %s", $sid ) ) : null;
        sitetop_telegram_notify_admin( '🕵️ Nghi dùng tool bypass trong trang (SiteTop Bypass)', array(
            'User'       => $v->user_login ?? '—',
            'Chiến dịch' => $v->camp ?? '—',
            'Session'    => $sid,
            'IP'         => $ip,
            'Origin'     => substr( (string) ( $_SERVER['HTTP_ORIGIN'] ?? '' ), 0, 80 ),
            'Thiết bị'   => function_exists( 'sitetop_mo_ta_thiet_bi' ) ? sitetop_mo_ta_thiet_bi( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : '',
            'Dấu hiệu'   => $dau,
        ) );
    }
}

/* Cảnh báo Telegram khi bắt widget chạy trong iframe ẩn (throttle 1 IP / 10 phút). */
if ( ! function_exists( 'sitetop_canh_bao_iframe' ) ) {
    function sitetop_canh_bao_iframe( $sid ) {
        /* GHI DẤU PHIÊN trước khi làm gì khác. Trước đây lớp này chỉ bắn Telegram, không để
           lại vết nào trong DB — nên không đo được thật sự có bao nhiêu lượt dính và họ là
           ai, muốn nâng lên chặn cứng thì phải đoán. Dấu này để verify_and_pay ghi một lý do
           THÔNG TIN vào skip_reasons; nó KHÔNG đụng tới quyết định trả tiền.
           Đặt ngoài mọi tiết lưu: cảnh báo Telegram thì gộp, còn ghi dấu phải đếm đủ. */
        $sid = (string) $sid;
        if ( $sid !== '' ) set_transient( 'sitetop_iframe_' . $sid, 1, 2 * HOUR_IN_SECONDS );

        if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
        $ip = function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
        $khoa = 'st_iframe_bao_' . md5( (string) $ip );
        if ( get_transient( $khoa ) ) return;
        set_transient( $khoa, 1, 10 * MINUTE_IN_SECONDS );
        sitetop_telegram_notify_admin( '🖼 Widget chạy trong iframe ẩn (nghi công cụ)', array(
            'Session'  => (string) $sid,
            'IP'       => $ip,
            'Origin'   => substr( (string) ( $_SERVER['HTTP_ORIGIN'] ?? '' ), 0, 80 ),
            'Thiết bị' => function_exists( 'sitetop_mo_ta_thiet_bi' ) ? sitetop_mo_ta_thiet_bi( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : '',
            'Dấu hiệu' => 'kf=0 — widget báo đang trong iframe/tab nền',
        ) );
    }
}

// Shorten URL (logged-in users only)
add_action('wp_ajax_sitetop_shorten_url', 'sitetop_ajax_shorten_url');
function sitetop_ajax_shorten_url() {
    check_ajax_referer('sitetop_nonce', 'nonce');
    if ( ! is_user_logged_in() ) wp_send_json_error('Vui lòng đăng nhập để tạo link');
    sitetop_block_advertiser_ajax(); // tài khoản quảng cáo không dùng khu publisher
    $url = esc_url_raw($_POST['url'] ?? '');
    if ( empty($url) || !filter_var($url, FILTER_VALIDATE_URL) ) wp_send_json_error('URL không hợp lệ');
    $rate = sitetop_rate_limit_check('shorten_url');
    if ( !$rate['allowed'] ) wp_send_json_error('Quá nhiều yêu cầu');
    $user_id = get_current_user_id();
    $alias = sanitize_text_field($_POST['alias'] ?? '');
    $result = sitetop_create_user_shortlink($user_id, $url, $alias, '', 'manual');
    if ( is_wp_error($result) ) wp_send_json_error($result->get_error_message());
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $sl = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}user_shortlinks WHERE id=%d", $result));
    wp_send_json_success(array('short_url'=>home_url('/'.($sl->alias ?: $sl->code)), 'code'=>$sl->code, 'alias'=>$sl->alias));
}

/* CHƯA GIẢI CAPTCHA THÌ CHƯA ĐƯỢC CẤP MÃ.
   Cổng Turnstile vốn đã có, nhưng nó nằm ở verify_and_pay — tức chỉ chặn TIỀN, mà chặn
   SAU khi mã đã cấp. Nên công cụ bypass vẫn lấy được mã + link đích, chỉ mất phần thưởng
   (thứ nó không cần). Dời đúng kiểm tra đó lên TRƯỚC lúc cấp mã.

   Vì sao bắt được: đo trên 500 lượt ngày 08/09/2026, có 14 lượt bị ghi 'captcha_unverified'
   (nhãn admin: Captcha) và CẢ 14 đều thuộc 2 tài khoản dùng công cụ, đều Android, đều mỗi
   lượt một IP. KHÔNG có user thường nào dính. Công cụ tự tải Turnstile trong panel của nó
   và tự báo "verified", nhưng máy chủ không hề nhận được cờ — nó không giải nổi iframe
   captcha thật của ta.

   An toàn với user thật: trong luồng thật captcha LUÔN đứng trước mã — bấm nút -> iframe
   captcha -> đồng hồ -> getCode. Mọi đường captcha hỏng (iframe không tải, quá giờ chờ,
   Turnstile báo lỗi) đều gọi _stCaptchaAbort(), KHÔNG chạy đồng hồ, nên không tới được
   get_code. Widget lại poll lại mỗi 3 giây, nên cờ tới trễ thì lượt sau tự qua.

   PHẢI đọc ĐÚNG bộ điều kiện mà verify_and_pay dùng (widget_captcha_enabled + đủ 2 khoá).
   Lệch một cờ là cắt mã của TOÀN BỘ user — đúng cái bẫy đã ghi ở shortlink-verification.php.
   Ngoại lệ visit CẦU NỐI: camp đẩy từ site nguồn dùng widget của nguồn, iframe captcha của
   ta không tồn tại trong luồng đó nên cờ không bao giờ được ghi.
   Mức qua option captcha_truoc_ma: 0 tắt / 1 quan sát / 2 chặn. */
if ( ! function_exists( 'sitetop_captcha_chua_giai' ) ) {
    function sitetop_captcha_chua_giai( $sid ) {
        /* Đọc theo CẢ HAI cách, chỉ chặn khi cả hai cùng nói "captcha đang bật".
           verify_and_pay so lỏng: sitetop_get_option( 'widget_captcha_enabled', 1 ).
           widget.js.php so CHẶT:  get_option( 'sitetop_widget_captcha_enabled', '1' ) === '1'.
           Nếu giá trị lưu trong DB khiến hai cách lệch nhau (vd 'yes', true), widget sẽ
           KHÔNG hiện captcha -> không phiên nào có cờ -> chặn lỏng sẽ cắt mã của TOÀN BỘ
           user. Bắt buộc cả hai cùng đồng ý thì mọi lệch pha đều rơi về phía KHÔNG chặn. */
        if ( ! sitetop_get_option( 'widget_captcha_enabled', 1 ) )   return 0;
        if ( get_option( 'sitetop_widget_captcha_enabled', '1' ) !== '1' ) return 0;
        if ( ! sitetop_get_option( 'turnstile_site_key', '' ) )      return 0;
        if ( ! sitetop_get_option( 'turnstile_secret_key', '' ) )    return 0;
        /* Cùng điều kiện widget dùng để dựng tsKey: thiếu site_key thì widget bỏ qua captcha. */
        if ( get_option( 'sitetop_turnstile_site_key', '' ) === '' )  return 0;
        if ( get_transient( 'sitetop_captcha_ok_' . $sid ) )         return 0;
        if ( get_transient( 'lentop_widget_code_ready_' . $sid )
          || get_transient( 'trafficop_widget_code_ready_' . $sid ) ) return 0;
        /* BẬT LẠI 08/09/2026 14:1x sau khi đo có đối chứng trên traffic thật.
           Tôi đã tắt gấp lúc 14:08 vì đọc sai cảnh báo: thấy 4 Origin khác nhau nên tưởng
           4 khách hàng thật bị oan. Origin là tên miền ĐÍCH của chiến dịch, mà một tài
           khoản chạy nhiều chiến dịch — tra ra cả 4 đều là lượt trên shortlink của CÙNG
           tài khoản xnhauvn, đúng tài khoản chiếm 13/14 lượt "Captcha" trong ngày.

           Số đo ba giai đoạn (lượt hoàn thành / được trả / số tài khoản / lý do Captcha):
             trước khi bật 13:10-13:41 : 108 / 93 (86%) / 23 / 5
             ĐANG BẬT      13:41-14:08 : 104 / 98 (94%) / 22 / 0
             sau khi tắt   14:08-14:12 :  16 / 14       /  9 / 1 (quay lại ngay)
           Traffic và số tài khoản không đổi, tỷ lệ trả tiền TĂNG — lớp này không chặn oan.
           Cái nó chặn (~5 lượt/30 phút) vốn dĩ đằng nào cũng bị từ chối trả thưởng. */
        /* XÁC NHẬN TẬN NƠI 08/09/2026 17:2x: lượt bị chặn (IP 113.175.62.151, đích
           smartree.in, Android) LÀ người đang dùng công cụ bypass — chủ site xác nhận.
           "Chạy hết giờ không ra mã, không lấy được link gốc" chính là kết quả mong muốn.
           Tôi đã tắt nhầm hai lần trong ngày vì suy từ cảnh báo ra 'chặn oan' mà không hỏi
           lượt đó là ai. Quy tắc từ nay: chưa xác định được lượt bị chặn là người thật hay
           công cụ thì KHÔNG tắt — tra admin theo IP, hoặc hỏi chủ site. */
        return (int) sitetop_get_option( 'captcha_truoc_ma', 2 );
    }
}
/* Cảnh báo Telegram khi có phiên xin mã mà chưa qua captcha (1 IP / 10 phút).
   Giữ lại để soi oan: nếu lớp này bắt nhầm web khách nào, cảnh báo hiện ngay. */
if ( ! function_exists( 'sitetop_canh_bao_chua_captcha' ) ) {
    function sitetop_canh_bao_chua_captcha( $sid ) {
        if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
        global $wpdb;
        $ip = function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );

        /* Gộp theo TÀI KHOẢN chủ shortlink, không theo IP. Đo 08/09/2026 14:00-14:22: 8 cảnh
           báo liên tiếp là 8 IP, 8 tên miền đích, 8 shortlink KHÁC NHAU — nhưng cùng MỘT tài
           khoản. Kẻ cày xoay IP nên tiết lưu theo IP gần như vô hiệu. Gộp theo tài khoản thì
           mỗi tài khoản chỉ báo 1 lần/2 giờ, mà vẫn lộ NGAY nếu có tài khoản MỚI dính vào —
           đó mới là tín hiệu đáng nhìn. Tra không ra chủ thì lùi về IP, đừng bỏ mất cảnh báo. */
        $p_bao = $wpdb->prefix . 'sitetop_';
        $chu   = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT user_id FROM {$p_bao}shortlink_visits WHERE session_id = %s LIMIT 1", (string) $sid ) );
        $ten   = 'không tra được';
        if ( $chu > 0 ) { $u = get_userdata( $chu ); $ten = $u ? $u->user_login : ( 'ID ' . $chu ); }
        $khoa  = 'st_chuacaptcha_bao_' . ( $chu > 0 ? 'u' . $chu : md5( (string) $ip ) );
        if ( get_transient( $khoa ) ) return;
        set_transient( $khoa, 1, 2 * HOUR_IN_SECONDS );
        sitetop_telegram_notify_admin( '🚫 Xin mã khi chưa giải captcha (nghi công cụ)', array(
            'Session'  => (string) $sid,
            'Tài khoản' => $ten,
            'IP'       => $ip,
            'Origin'   => substr( (string) ( $_SERVER['HTTP_ORIGIN'] ?? '' ), 0, 80 ),
            'Thiết bị' => function_exists( 'sitetop_mo_ta_thiet_bi' ) ? sitetop_mo_ta_thiet_bi( $_SERVER['HTTP_USER_AGENT'] ?? '' ) : '',
            'Dấu hiệu' => 'không có cờ sitetop_captcha_ok_ — đây là dấu vết ghi "Captcha" ở tab Lượt truy cập',
        ) );
    }
}
// Get code (by session_id) - public, no nonce (called by page-unlock + widget.js)
add_action('wp_ajax_sitetop_get_code', 'sitetop_ajax_get_code');
add_action('wp_ajax_nopriv_sitetop_get_code', 'sitetop_ajax_get_code');
function sitetop_ajax_get_code() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if (!$sid) wp_send_json_error('Missing session');
    sitetop_tuagio_chan( $sid, 'xinma' );   // chặn ngay ở cổng, trước mọi việc khác
    sitetop_ghi_vet( $sid, 'xinma', sitetop_vet_nhip( $sid ) );
    if ( sitetop_nguon_gia_xu_ly( $sid, 'xinma' ) === 'chan' ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    /* Phiên đã bị gắn dấu nguồn giả ở cổng trước đó — cú này trông sạch cũng không cấp mã.
       Cùng câu báo lỗi với lớp trên để không lộ luật nào đã bắt. */
    if ( sitetop_nguon_gia_da_danh_dau( $sid ) ) {
        sitetop_ghi_vet( $sid, 'chan_nguongia_cu', 'xinma' );
        wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    }
    // Chrome bản cũ bị chặn (Bot Vượt Link 01/12) — dừng hẳn phiên, nhắc cập nhật Chrome. Xem sitetop_ua_chrome_cu_bi_chan().
    $_cr_cu = sitetop_ua_chrome_cu_bi_chan();
    if ( $_cr_cu !== '' ) {
        sitetop_ghi_vet( $sid, 'chan_chrome_cu', 'v=' . $_cr_cu );
        wp_send_json_error( array(
            'message' => 'Trình duyệt Chrome của bạn đã cũ. Vui lòng cập nhật Chrome lên bản mới nhất rồi làm lại nhiệm vụ.',
            'data'    => array( 'chan_vinh_vien' => 1 ),
        ) );
    }
    // Báo cáo hành vi sát lúc xin mã mà không rời trang (bot_vuot_link bản 3, 29/11) — xem sitetop_hanh_vi_sat_xin_ma().
    if ( sitetop_hanh_vi_sat_xin_ma( $sid ) ) {
        set_transient( 'sitetop_nguongia_' . $sid, 'chac', 2 * HOUR_IN_SECONDS );
        sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=chac cong=xinma_hv' );
        sitetop_canh_bao_nguon_gia( $sid, 'xinma_hv', 'chac' );
        wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    }
    // Khung trình duyệt tự động của bot (04/12) — xem sitetop_mt_bot_trung().
    if ( sitetop_mt_bot_xu_ly( $sid, 'xinma' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    if ( sitetop_host_gia_xu_ly( $sid, 'xinma' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    // Xin mã không có cú bấm thật vào nút (09/12/2026) — xem sitetop_thieu_ck_trung().
    if ( sitetop_thieu_ck_xu_ly( $sid, 'xinma' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    // Xin mã không mang số đo máy (11/12/2026) — xem sitetop_thieu_mt_xu_ly().
    if ( sitetop_thieu_mt_xu_ly( $sid, 'xinma' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    // Widget giả (11/12/2026) — xem sitetop_widget_gia_dau_hieu().
    if ( sitetop_widget_gia_xu_ly( $sid, 'xinma' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    // Referer lệch Origin (24/09/2026) — CÙNG câu báo lỗi với lớp trên để không lộ luật nào đã bắt.
    if ( sitetop_ref_lech_xu_ly( $sid, 'xinma' ) === 'chan' ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    $rate = sitetop_rate_limit_check('get_code');
    if (!$rate['allowed']) wp_send_json_error('Rate limited');
    $_muc_cc = sitetop_congcu_muc();
    if ( $_muc_cc >= 1 ) sitetop_ghi_nhan_cong_cu( $sid );                 // cảnh báo + cắt thưởng
    if ( $_muc_cc >= 2 ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) ); // chặn cấp mã
    $_muc_if = sitetop_iframe_muc();
    if ( $_muc_if >= 1 ) sitetop_canh_bao_iframe( $sid );
    if ( $_muc_if >= 2 ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích trực tiếp để lấy mã.' ) );
    $_muc_gl = sitetop_gialap_muc();
    if ( $_muc_gl >= 1 || (int) ( $_POST['gt'] ?? 0 ) > 0 ) sitetop_canh_bao_gialap( $sid );   // bit 1 chỉ ghi vết
    if ( ( $_muc_gl >= 2 || get_transient( 'sitetop_gialap_' . $sid ) ) && (int) sitetop_get_option( 'gialap_hard_block', 2 ) >= 2 )
        wp_send_json_error( array( 'message' => 'Hãy mở trang đích để lấy mã.' ) );
    $_muc_cap = sitetop_captcha_chua_giai( $sid );
    if ( $_muc_cap >= 1 ) sitetop_canh_bao_chua_captcha( $sid );
    if ( $_muc_cap >= 2 ) wp_send_json_error( array( 'message' => 'Chưa xác minh Cloudflare. Vui lòng bấm lại nút để xác minh.' ) );
    $result = sitetop_get_widget_code($sid);
    if (is_wp_error($result)) wp_send_json_error(array('message'=>$result->get_error_message(),'data'=>$result->get_error_data()));
    wp_send_json_success(array('code'=>$result));
}

// Verify (by session_id) - public, no nonce
add_action('wp_ajax_sitetop_verify', 'sitetop_ajax_verify');
add_action('wp_ajax_nopriv_sitetop_verify', 'sitetop_ajax_verify');
function sitetop_ajax_verify() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    $code = sanitize_text_field($_POST['code'] ?? '');
    if (!$sid || !$code) wp_send_json_error('Thiếu thông tin');
    sitetop_ghi_vet( $sid, 'nopma', sitetop_vet_nhip( $sid ) );
    $rate = sitetop_rate_limit_check('verify_code');
    if (!$rate['allowed']) wp_send_json_error('Quá nhiều lần thử');
    sitetop_chot_nhap_ma( $sid );   // 14/11/2026: cổng cũ cũng phải qua chốt nhập mã, không thì tool đi cửa này
    if ( function_exists( 'sitetop_dau_hieu_cong_cu' ) && sitetop_dau_hieu_cong_cu() ) sitetop_ghi_nhan_cong_cu( $sid );
    $result = sitetop_verify_and_pay($sid, $code);
    if (is_wp_error($result)) wp_send_json_error(array('message'=>$result->get_error_message(),'data'=>$result->get_error_data()));
    wp_send_json_success($result);
}

// Heartbeat (by session_id) - public, no nonce
add_action('wp_ajax_sitetop_heartbeat', 'sitetop_ajax_heartbeat');
add_action('wp_ajax_nopriv_sitetop_heartbeat', 'sitetop_ajax_heartbeat');
function sitetop_ajax_heartbeat() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if (!$sid) wp_send_json_error('Missing');

    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $ip = sitetop_get_real_ip();
    $visit = $wpdb->get_row($wpdb->prepare(
        "SELECT v.*, kc.onsite_time as camp_onsite, kc.countdown_seconds, kc.traffic_type
         FROM {$p}shortlink_visits v LEFT JOIN {$p}keyword_campaigns kc ON v.campaign_id=kc.id
         WHERE v.session_id=%s AND v.ip_address=%s", $sid, $ip));
    if (!$visit) wp_send_json_error('Not found');
    $elapsed = strtotime(sitetop_current_time()) - strtotime($visit->created_at);
    $onsite = (int)($visit->camp_onsite ?? $visit->onsite_time ?? 70);
    $countdown = (int)($visit->countdown_seconds ?? 30);
    $is_nocode = ($visit->traffic_type ?? '1step') === 'nocode';
    $required = $is_nocode ? 0 : max($onsite - 5, 10);
    wp_send_json_success(array(
        'step'=>$visit->step, 'elapsed'=>$elapsed, 'countdown'=>$countdown,
        'onsite_time'=>$onsite, 'remaining'=>max(0, $required - $elapsed),
        'ready'=>$elapsed >= $required, 'traffic_type'=>$visit->traffic_type ?? '1step',
        'campaign_id'=>$visit->campaign_id,
    ));
}

// Report behavior analytics - public, no nonce
add_action('wp_ajax_sitetop_report_behavior', 'sitetop_ajax_report_behavior');
add_action('wp_ajax_nopriv_sitetop_report_behavior', 'sitetop_ajax_report_behavior');
function sitetop_ajax_report_behavior() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if (!$sid) wp_send_json_error('Missing');
    sitetop_ghi_vet( $sid, 'hanhvi' );
    // Mốc báo cáo hành vi cho chốt sitetop_hanh_vi_sat_xin_ma() (29/11). Chỉ máy Windows — đúng phạm vi chốt đọc.
    if ( stripos( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 'Windows NT' ) !== false ) {
        set_transient( 'sitetop_hv_' . $sid, time(), 30 * MINUTE_IN_SECONDS );
    }
    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    // Bind to the requester's own IP — prevents injecting adblock/behavior signals onto another
    // visitor's session by guessing/owning a session_id (fraud-score griefing protection).
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
    $visit = $wpdb->get_row($wpdb->prepare("SELECT id, campaign_id FROM {$p}shortlink_visits WHERE session_id=%s AND ip_address=%s", $sid, $ip));
    $visit_id = $visit ? $visit->id : 0;

    /* TUA ĐỒNG HỒ BẰNG CONSOLE (27/09/2026) — hai đường nhận biết, chỉ cần dính một.

       (a) Widget tự báo: nó đếm giây bằng performance.now() nên biết nhịp nào tới SỚM hơn
           đời thật — chuyện trình duyệt thật không làm được, chỉ đồng hồ bị ghi đè mới tạo ra.
       (b) Máy chủ tự soi, KHÔNG cần widget trung thực: phiên mới mở 6 giây mà khai đã ở lại
           trang 300 giây là không thể. Đây là chốt không giả được, vì nó so với đồng hồ của
           chính máy chủ. Kẻ gian muốn né thì phải khai thấp xuống — mà khai thấp thì lại mất
           đúng cái lợi họ đi tìm (điểm hành vi đẹp).

       Biên rộng tay: gấp rưỡi + 15 giây, để máy yếu, báo cáo tới muộn hay đồng hồ lệch vài
       giây không bị vạ. Ghi cờ vào transient; việc phạt để lúc trả thưởng quyết định. */
    /* CHỐT CỦA MÁY CHỦ ĐÃ GỠ BỎ 28/09/2026 — nó KHÔNG THỂ ĐÚNG ĐƯỢC.
       Ý tưởng ban đầu: "khai ở lại trang 300 giây mà phiên mới 6 giây là không thể". Sai từ
       tiền đề: trackBehavior() chạy ngay trong init() của widget, tức bdata.time đếm tuổi
       của TRANG, không phải của phiên. Khách mở trang web đọc 5 phút rồi mới bấm nhiệm vụ
       thì con số đó đã lớn sẵn — hoàn toàn chính đáng.
       Đổi mốc sang target_visited_at cũng không cứu được: mốc đó chỉ ghi lúc phiên gắn vào
       trang, vẫn muộn hơn lúc trang mở.

       ĐO THẤY THIỆT HẠI THẬT trước khi gỡ: 44 lượt bị gắn cờ oan trong 7 giờ (41 lượt có
       target_visited_at sớm hơn created_at, lệch trung bình 162 giây), KHÔNG lượt nào do
       widget tự báo. Hậu quả: 16 lượt bị cắt thưởng (7.950đ của 6 user) và 23 lượt bị chặn
       không cấp mã (4 user) — toàn người làm thật.

       Giữ lại DUY NHẤT dấu do widget tự báo: nó so nhịp đếm với performance.now() ngay trên
       máy người dùng, nhịp tới sớm hơn đời thật là chuyện trình duyệt không tạo ra được. Đó
       mới là bằng chứng. Kẻ gian chặn không cho báo thì cũng chẳng lợi gì, vì đồng hồ tua
       không còn đẩy được countdown nữa. */
    $tua_bao = ! empty( $_POST['tua_gio'] );
    if ( $tua_bao ) {
        set_transient( 'sitetop_tuagio_' . $sid, 1, 2 * HOUR_IN_SECONDS );
        if ( function_exists( 'sitetop_ghi_vet' ) ) {
            sitetop_ghi_vet( $sid, 'tuagio', 'widget_bao nhip_som' );
        }
    }

    // Update visit flags — only adblock (client-detected, penalty flag)
    // from_google and url_matched are set SERVER-SIDE only (widget_verify_access)
    $updates = array();
    if (absint($_POST['adblock']??0)) $updates['adblock_detected'] = 1;
    if (!empty($updates) && $visit_id) {
        $wpdb->update("{$p}shortlink_visits", $updates, array('id'=>$visit_id));
    }

    // Save behavior analytics + fraud score (if function exists)
    if (function_exists('sitetop_save_behavior_analytics')) {
        // Support both formats: direct POST fields OR JSON in 'data' field
        $behavior_data = $_POST;
        /* Camp bật "Không yêu cầu chuyển động": bỏ nhóm chấm điểm theo thao tác. Không bỏ thì
           người làm ĐÚNG LUẬT của camp đó lãnh sẵn 60 điểm (không chuột 30 + không cuộn 10 +
           không click 20), 3 lượt ≥ 70 điểm trong 60 phút là IP bị khoá 12 giờ.
           Cờ do MÁY CHỦ đặt và ĐÈ LÊN giá trị client gửi — $behavior_data vốn là $_POST, không
           đè thì ai cũng tự khai khong_cd=1 để né chấm điểm. */
        $behavior_data['khong_cd'] = ( $visit && ! empty( $visit->campaign_id ) )
            ? sitetop_camp_khong_doi_cd( $visit->campaign_id ) : 0;
        if (!empty($_POST['data'])) {
            $decoded = json_decode(stripslashes($_POST['data']), true);
            if (is_array($decoded)) {
                $behavior_data = array_merge($behavior_data, $decoded);
            }
        }
        sitetop_save_behavior_analytics($visit_id, $sid, $behavior_data);
    }
    wp_send_json_success();
}

// Update visit step (google_clicked, target_visited) - public, no nonce
add_action('wp_ajax_sitetop_update_step', 'sitetop_ajax_update_step');
add_action('wp_ajax_nopriv_sitetop_update_step', 'sitetop_ajax_update_step');
function sitetop_ajax_update_step() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    $step = sanitize_text_field($_POST['step'] ?? '');
    if (!$sid || !$step) wp_send_json_error('Missing');
    $valid_steps = array('google_clicked','target_visited');
    if (!in_array($step, $valid_steps)) wp_send_json_error('Invalid step');
    if ( sitetop_is_scripted_client() ) wp_send_json_error('Forbidden');

    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';

    // Validate step progression: started→google_clicked→target_visited
    $allowed_from = array('google_clicked' => 'started', 'target_visited' => 'google_clicked');
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : $_SERVER['REMOTE_ADDR'];
    $visit = $wpdb->get_row($wpdb->prepare(
        "SELECT step FROM {$p}shortlink_visits WHERE session_id=%s AND ip_address=%s AND step != 'verified'", $sid, $ip));
    if ( ! $visit ) wp_send_json_error('Invalid');

    // Allow progression OR same step (idempotent)
    if ( $visit->step !== $allowed_from[$step] && $visit->step !== $step ) {
        wp_send_json_error('Invalid step progression');
    }

    if ($step === 'google_clicked') {
        set_transient('sitetop_google_clicked_'.$sid, 1, 1800);
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$p}shortlink_visits
             SET step = 'google_clicked',
                 google_clicked_at = COALESCE( google_clicked_at, %s )
             WHERE session_id = %s AND ip_address = %s",
            sitetop_current_time(), $sid, $ip
        ) );
    } else {
        /* target_visited_at chỉ ghi LẦN ĐẦU — cùng lý do với sitetop_ajax_track_direct_click().
           Chốt tiến trình ở trên cho phép gọi lại khi step ĐÃ là target_visited (idempotent),
           nên gọi hai lần là mốc bị đẩy về hiện tại. start_timer(step2) tính công theo mốc đó
           (credit = min(onsite, now - target_visited_at)) → công tụt gần 0 → user làm đủ giờ
           vẫn bị "Chưa đủ thời gian". */
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$p}shortlink_visits
             SET step = 'target_visited',
                 target_visited_at = COALESCE( target_visited_at, %s )
             WHERE session_id = %s AND ip_address = %s",
            sitetop_current_time(), $sid, $ip
        ) );
    }
    wp_send_json_success();
}

// User withdraw
add_action('wp_ajax_sitetop_user_withdraw', 'sitetop_ajax_user_withdraw');
function sitetop_ajax_user_withdraw() {
    check_ajax_referer('sitetop_nonce', 'nonce');
    if (!is_user_logged_in()) wp_send_json_error('Chưa đăng nhập');
    sitetop_block_advertiser_ajax(); // tài khoản quảng cáo không dùng khu publisher
    /* Chế độ USD (06/10/2026): ô nhập là ô chữ, user Việt gõ "30,5" — đổi phẩy thành chấm
       trước khi ép số, không thì floatval("30,5") = 30: rút thiếu mà user không hay. */
    $so_tien = trim( (string) ( $_POST['amount'] ?? '0' ) );
    if ( function_exists( 'sitetop_che_do_usd' ) && sitetop_che_do_usd() ) {
        $so_tien = str_replace( array( ' ', '$', ',' ), array( '', '', '.' ), $so_tien );
    }
    $result = sitetop_submit_withdrawal(get_current_user_id(), floatval($so_tien),
        sanitize_text_field($_POST['method']??'bank'), array(
        'bank_name'=>sanitize_text_field($_POST['bank_name']??''),
        'bank_account'=>sanitize_text_field($_POST['bank_account']??''),
        'bank_holder'=>sanitize_text_field($_POST['bank_holder']??''),
        'wallet_address'=>sanitize_text_field($_POST['wallet_address']??''),
    ));
    if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
    wp_send_json_success(array('withdrawal_id'=>$result));
}

// User stats
add_action('wp_ajax_sitetop_user_stats', 'sitetop_ajax_user_stats');
function sitetop_ajax_user_stats() {
    check_ajax_referer('sitetop_nonce', 'nonce');
    if (!is_user_logged_in()) wp_send_json_error('Chưa đăng nhập');
    sitetop_block_advertiser_ajax(); // tài khoản quảng cáo không dùng khu publisher
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $uid = get_current_user_id();
    $today = date('Y-m-d', strtotime(sitetop_current_time()));
    wp_send_json_success(array(
        'balance'=>sitetop_get_user_balance_amount($uid),
        'today_earned'=>(float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM {$p}transactions WHERE user_id=%d AND type='shortlink_reward' AND DATE(created_at)=%s",$uid,$today)),
        'total_earned'=>(float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM {$p}transactions WHERE user_id=%d AND type IN ('shortlink_reward','earn')",$uid)),
        'total_links'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}user_shortlinks WHERE user_id=%d",$uid)),
        'total_clicks'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(total_clicks),0) FROM {$p}user_shortlinks WHERE user_id=%d",$uid)),
    ));
}

/* ============================================================
   PAGE-UNLOCK AJAX HANDLERS
   These are called by page-unlock.php JavaScript
   ============================================================ */

// Track adblock detection
add_action('wp_ajax_sitetop_track_adblock', 'sitetop_ajax_track_adblock');
add_action('wp_ajax_nopriv_sitetop_track_adblock', 'sitetop_ajax_track_adblock');
function sitetop_ajax_track_adblock() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    $adblock = absint($_POST['adblock'] ?? 1);
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    // Bind to requester IP (parity with track_adblock_mode2 / track_google_click).
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
    $wpdb->update("{$p}shortlink_visits", array('adblock_detected' => $adblock ? 1 : 0), array('session_id' => $sid, 'ip_address' => $ip));
    wp_send_json_success();
}

// Track adblock mode 2 (widget.js blocked entirely)
add_action('wp_ajax_sitetop_track_adblock_mode2', 'sitetop_ajax_track_adblock_mode2');
add_action('wp_ajax_nopriv_sitetop_track_adblock_mode2', 'sitetop_ajax_track_adblock_mode2');
function sitetop_ajax_track_adblock_mode2() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');
    $ip = sitetop_get_real_ip();
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $has_col = $wpdb->get_results( "SHOW COLUMNS FROM {$p}shortlink_visits LIKE 'adblock_mode2'" );
    if ( empty( $has_col ) ) {
        $wpdb->query( "ALTER TABLE {$p}shortlink_visits ADD COLUMN adblock_mode2 TINYINT(1) NOT NULL DEFAULT 0" );
    }
    $wpdb->update( "{$p}shortlink_visits",
        array( 'adblock_mode2' => 1 ),
        array( 'session_id' => $sid, 'ip_address' => $ip ) );
    wp_send_json_success();
}

// Track Google click
add_action('wp_ajax_sitetop_track_google_click', 'sitetop_ajax_track_google_click');
add_action('wp_ajax_nopriv_sitetop_track_google_click', 'sitetop_ajax_track_google_click');
function sitetop_ajax_track_google_click() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    sitetop_ghi_vet( $sid, 'google' );
    if ( sitetop_is_scripted_client() ) wp_send_json_error('Forbidden');
    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    // Bind to the requester's own IP — prevents injecting from_google onto another
    // visitor's session by guessing/owning a session_id (anti-fraud flag protection).
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
    $wpdb->update("{$p}shortlink_visits", array(
        'from_google' => 1,
        'step' => 'google_clicked',
        'google_clicked_at' => sitetop_current_time(),
    ), array('session_id' => $sid, 'ip_address' => $ip));
    set_transient('sitetop_google_clicked_' . $sid, 1, 1800);
    wp_send_json_success();
}

// Track direct click
add_action('wp_ajax_sitetop_track_direct_click', 'sitetop_ajax_track_direct_click');
add_action('wp_ajax_nopriv_sitetop_track_direct_click', 'sitetop_ajax_track_direct_click');
function sitetop_ajax_track_direct_click() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    if ( sitetop_is_scripted_client() ) wp_send_json_error('Forbidden');
    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    // url_matched is set server-side by widget_verify_access only.
    // Bind to the requester's own IP — prevents advancing another visitor's session step.
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
    /* target_visited_at chỉ ghi LẦN ĐẦU (COALESCE), không được ghi đè.
       Widget gọi hàm này 2 giây sau khi tải xong ở MỌI trang có phiên — kể cả trang thứ
       hai của camp 2 bước. Ghi đè là mốc "bắt đầu ở lại trang đích" bị đẩy về hiện tại,
       trong khi start_timer(step2) tính công theo đúng mốc đó:
           credit = min(onsite, now - target_visited_at)
       Mốc vừa bị reset → credit ≈ 0 → created_at lùi về gần hiện tại → 15 giây sau
       get_code kêu "Chưa đủ thời gian" dù user đã ở trang đích hơn 70 giây.
       Giữ mốc đầu tiên cũng đúng nghĩa hơn: đó là lúc user thật sự đặt chân tới. */
    /* PHIÊN ĐÃ CHỐT THÌ KHÔNG ĐỤNG NỮA (25/09/2026). Widget gọi hàm này sau MỌI lần tải
       trang trên web đích — kể cả sau khi lượt đã chốt xong. Thiếu chốt dưới đây thì lần
       ping cuối ghi đè step 'verified' thành 'target_visited': tiền hai đầu vẫn đúng nhưng
       bảng admin dán nhãn "Hết hạn · Đã trả", và cột Tổng thu nhập (tính theo step) hụt đi.
       Đo 25/09 trên production: 3.466 lượt dính, ~570 lượt/ngày, 95% từ 21/09 — đúng ngày
       cụm Traffic Direct lên .net; nhánh keyword_search sạch vì hàm anh em
       sitetop_ajax_track_step() vốn đã có chốt 'verified'.
       Chốt theo verified_at (đặt ở lần chốt ĐẦY ĐỦ) nên che luôn cả lượt 'rejected' —
       không cho lượt nguồn giả bị đẩy ngược về 'target_visited' rồi biến mất khỏi bộ lọc.
       KHÔNG chốt phiên chốt sớm (customer_only: verified_at còn NULL) — phiên đó vẫn đang
       sống, user còn gõ mã, và bước 2 cần step nằm đúng ở 'target_visited' để tính công. */
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}shortlink_visits
         SET step = 'target_visited',
             target_visited_at = COALESCE( target_visited_at, %s )
         WHERE session_id = %s AND ip_address = %s
           AND step <> 'verified' AND verified_at IS NULL",
        sitetop_current_time(), $sid, $ip
    ) );
    wp_send_json_success();
}

/* ------------------------------------------------------------------
   BÀN GIAO NHIỆM VỤ (task hand-off)
   Trang nhiệm vụ gọi khi user THỰC SỰ lấy URL đích (bấm Copy / bôi đen
   copy tay). Đây là bằng chứng DUY NHẤT chạy được trên mọi trình duyệt
   rằng user đang đi từ nhiệm vụ sang trang đích: user dán URL nên trình
   duyệt không gửi referer, còn cookie/IP thì có sẵn từ lúc mở shortlink
   nên không phân biệt được "dán từ nhiệm vụ" với "tự gõ URL".
   Không có bàn giao → widget_verify_access không gắn phiên → không đếm ngược.
   ------------------------------------------------------------------ */
add_action('wp_ajax_sitetop_task_handoff', 'sitetop_ajax_task_handoff');
add_action('wp_ajax_nopriv_sitetop_task_handoff', 'sitetop_ajax_task_handoff');
/* Ghi lại VÌ SAO một lượt cấp dấu bàn giao bị từ chối.
   Cảnh báo "Nhiệm vụ bị chặn ở bước gắn phiên" chỉ nói được là KHÔNG có dấu, chứ
   không nói vì sao — mà "trang nhiệm vụ chưa hề gọi cấp dấu" với "gọi rồi nhưng bị
   từ chối vì lý do X" là hai chuyện khác hẳn nhau, cách sửa cũng khác. Ghi một dòng
   ngắn sống bằng đúng cửa sổ bàn giao để tin cảnh báo đọc kèm. */
function sitetop_ghi_loi_ban_giao( $sid, $ly_do ) {
    if ( $sid ) set_transient( 'sitetop_hoff_loi_' . $sid, $ly_do, SITETOP_HANDOFF_TTL );
}

function sitetop_ajax_task_handoff() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error('Missing session');
    sitetop_ghi_vet( $sid, 'bangiao' );
    if ( sitetop_is_scripted_client() ) {
        sitetop_ghi_loi_ban_giao( $sid, 'bị coi là bot (User-Agent: '
            . substr( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ), 0, 80 ) . ')' );
        wp_send_json_error('Forbidden');
    }
    $rate = sitetop_rate_limit_check('task_handoff');
    if ( ! $rate['allowed'] ) {
        sitetop_ghi_loi_ban_giao( $sid, 'chạm hạn mức task_handoff (30 lượt/phút cho mỗi IP)' );
        wp_send_json_error('Rate limited');
    }

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $visit = $wpdb->get_row( $wpdb->prepare(
        "SELECT id, ip_address FROM {$p}shortlink_visits
         WHERE session_id = %s AND step != 'verified' AND reward_paid = 0 LIMIT 1", $sid
    ));
    if ( ! $visit ) {
        sitetop_ghi_loi_ban_giao( $sid, 'không tìm thấy lượt của phiên này (đã xong hoặc đã trả thưởng)' );
        wp_send_json_error('Invalid session');
    }

    // Phải chứng minh là CHÍNH trình duyệt đã mở shortlink, không cho bàn giao hộ phiên
    // người khác. Nhận 1 trong 3 bằng chứng — chỉ đòi khớp IP là quá giòn: điện thoại
    // hay nhảy IPv4/IPv6 giữa 2 request cách nhau vài giây, user thật sẽ bị chặn oan.
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
    $ok = ( $visit->ip_address === $ip );                                   // cùng IP
    if ( ! $ok && ! empty( $_COOKIE['sitetop_sid'] ) ) {                    // cookie first-party của trang nhiệm vụ
        $ok = ( sanitize_text_field( $_COOKIE['sitetop_sid'] ) === $sid );
    }
    if ( ! $ok ) {                                                          // PHP session set lúc mở shortlink
        if ( ! session_id() ) @session_start();
        $ok = ( ( $_SESSION['sitetop_session_id'] ?? '' ) === $sid );
    }
    if ( ! $ok ) {
        /* Ghi cả hai IP: điện thoại nhảy IPv4/IPv6 giữa hai request thì nhìn hai
           dòng này là thấy ngay, khỏi phải đoán. */
        sitetop_ghi_loi_ban_giao( $sid, 'không khớp cả 3 bằng chứng — IP lúc mở link: '
            . (string) $visit->ip_address . ' | IP lúc cấp dấu: ' . (string) $ip
            . ' | cookie: ' . ( empty( $_COOKIE['sitetop_sid'] ) ? 'không có' : 'có nhưng khác' ) );
        wp_send_json_error('IP mismatch');
    }

    /* 28/11/2026 — bot Telegram "bot_vuot_link" bản mới: sau khi 3 cổng widget chặn Dest=document
       (26/11), nó sửa header ở cổng widget cho giống hệt widget thật (cross-site/cors/empty) nhưng
       VẪN gọi bàn giao bằng kiểu "mở trang": Sec-Fetch-Site=none, Dest=document. Trang nhiệm vụ thật
       gọi bàn giao bằng fetch() ngầm → luôn same-origin/cors/empty (hoặc thiếu hẳn header ở trình
       duyệt cũ) — trình duyệt KHÔNG BAO GIỜ gửi Dest=document cho fetch().
       Đo 60 ngày .net (~500 nghìn lượt bàn giao): kiểu document chỉ có ở họ công cụ này (13 tài khoản
       chillmod, henry2612, cchogtrafix1…, từ 26/11; trước đó chỉ #1311004 ngày 02/11 — bot trộn),
       0 người thật. Gắn dấu 'chac' cho PHIÊN → cổng xác minh / bắt giờ / xin mã đọc dấu và không cấp
       mã. Gắn SAU khi đã chứng minh chủ phiên (IP/cookie/session) để người ngoài biết mã phiên không
       gắn dấu oan được. Vẫn trả "thành công" như thường — không lộ luật. Chỉ chặn theo phiên. */
    if ( sitetop_ban_giao_kieu_mo_trang() && (int) sitetop_get_option( 'nguon_gia_muc', 2 ) >= 2 ) {
        set_transient( 'sitetop_nguongia_' . $sid, 'chac', 2 * HOUR_IN_SECONDS );
        sitetop_ghi_vet( $sid, 'nguon_gia', 'loai=chac cong=bangiao' );
        sitetop_canh_bao_nguon_gia( $sid, 'bangiao', 'chac' );
    }

    $wpdb->update("{$p}shortlink_visits", array( 'unlock_active' => 1 ), array( 'id' => (int) $visit->id ));
    set_transient( 'sitetop_handoff_' . $sid, time(), SITETOP_HANDOFF_TTL );
    delete_transient( 'sitetop_hoff_loi_' . $sid );   // cấp được rồi thì lỗi cũ vô nghĩa
    wp_send_json_success();
}

// Track social click
add_action('wp_ajax_sitetop_track_social_click', 'sitetop_ajax_track_social_click');
add_action('wp_ajax_nopriv_sitetop_track_social_click', 'sitetop_ajax_track_social_click');
function sitetop_ajax_track_social_click() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    if ( sitetop_is_scripted_client() ) wp_send_json_error('Forbidden');
    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    // Bind to requester IP — prevents advancing another visitor's session step (parity with track_direct).
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : ( $_SERVER['REMOTE_ADDR'] ?? '' );
    // target_visited_at chỉ ghi LẦN ĐẦU — cùng lý do với sitetop_ajax_track_direct_click().
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}shortlink_visits
         SET social_clicked = 1,
             step = 'target_visited',
             target_visited_at = COALESCE( target_visited_at, %s )
         WHERE session_id = %s AND ip_address = %s
           AND step <> 'verified' AND verified_at IS NULL",
        sitetop_current_time(), $sid, $ip
    ) );
    wp_send_json_success();
}

/* Dấu "nhập mã thật" (14/11/2026, chủ site: "chặn cứng khi nhập mã tools"). page-unlock.php in khoá này
   vào closure và CHỈ gửi kèm (tham số nt = khoá.số_lần) sau khi có sự kiện gõ/dán isTrusted trên ô mã.
   Tool tự gán .value, gọi thẳng doUnlockSubmit() hoặc tự fetch đều thiếu dấu -> máy chủ từ chối mã.
   Mức qua option nhapma_that_guard: 0 tắt / 1 chỉ ghi vết / 2 chặn (mặc định). */
if ( ! function_exists( 'sitetop_dau_nhap_that' ) ) {
    function sitetop_dau_nhap_that( $sid ) {
        return substr( wp_hash( 'nhapthat|' . (string) $sid ), 0, 12 );
    }
}
if ( ! function_exists( 'sitetop_nhap_ma_that_hop_le' ) ) {
    function sitetop_nhap_ma_that_hop_le( $sid, $nt ) {
        $nt = (string) $nt;
        if ( ! preg_match( '/^([a-f0-9]{12})\.([1-9][0-9]{0,5})$/', $nt, $m ) ) return false;
        return hash_equals( sitetop_dau_nhap_that( $sid ), $m[1] );
    }
}

/* Các chốt chặn tool ở khâu NHẬP MÃ — dùng chung cho sitetop_verify_shortlink_code (trang nhiệm vụ) và
   cổng cũ sitetop_verify (không còn trang nào gọi, nhưng vẫn mở công khai -> tool có thể đi cửa này).
   (a) thiếu/sai dấu nhập thật -> từ chối.
   (b) phiên đã bị bắt dùng tool -> không nhận mã, không mở link đích.
   KHÔNG khoá tài khoản chủ shortlink, KHÔNG khoá IP theo giờ (chủ site chốt 14/11/2026): chỉ chặn
   đúng lượt đang dùng tool; quay lại làm bình thường (không tool) là chạy lại ngay. */
if ( ! function_exists( 'sitetop_chot_nhap_ma' ) ) {
    function sitetop_chot_nhap_ma( $sid ) {
        $_muc_nt = (int) sitetop_get_option( 'nhapma_that_guard', 2 );
        if ( $_muc_nt >= 1 && ! sitetop_nhap_ma_that_hop_le( $sid, $_POST['nt'] ?? '' ) ) {
            $_nt_thieu = ( (string) ( $_POST['nt'] ?? '' ) === '' ) ? 'thieu' : 'sai';
            if ( function_exists( 'sitetop_ghi_vet' ) ) sitetop_ghi_vet( $sid, 'nhapma_tuchoi', 'ly_do=nt_' . $_nt_thieu . ( $_muc_nt >= 2 ? '' : ' chi_do' ) );
            if ( $_muc_nt >= 2 ) wp_send_json_error( array( 'message' => 'Vui lòng tải lại trang, rồi tự gõ hoặc dán mã vào ô.' ) );
        }
        $_bi_bat = '';
        if ( (int) sitetop_get_option( 'gialap_hard_block', 2 ) >= 2 && get_transient( 'sitetop_gialap_' . $sid ) ) $_bi_bat = 'gialap';
        elseif ( (int) sitetop_get_option( 'congcu_hard_block', 2 ) >= 2 && get_transient( 'sitetop_congcu_' . $sid ) ) $_bi_bat = 'congcu';
        if ( $_bi_bat !== '' ) {
            if ( function_exists( 'sitetop_ghi_vet' ) ) sitetop_ghi_vet( $sid, 'nhapma_tuchoi', 'ly_do=' . $_bi_bat );
            wp_send_json_error( array( 'message' => 'Phiên này không hợp lệ. Vui lòng làm lại nhiệm vụ.' ) );
        }
    }
}

// Verify shortlink code (wrapper for page-unlock verify form)
add_action('wp_ajax_sitetop_verify_shortlink_code', 'sitetop_ajax_verify_shortlink_code');
add_action('wp_ajax_nopriv_sitetop_verify_shortlink_code', 'sitetop_ajax_verify_shortlink_code');
function sitetop_ajax_verify_shortlink_code() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    $code = sanitize_text_field($_POST['code'] ?? '');
    if ( ! $sid || ! $code ) wp_send_json_error(array('message' => 'Thiếu thông tin'));

    $ip = sitetop_get_real_ip();
    $rate = sitetop_rate_limit_check('verify_code', $ip);
    if ( ! $rate['allowed'] ) wp_send_json_error(array('message' => 'Quá nhiều lần thử, vui lòng đợi.'));
    /* Lỡ có mã trong tay (lấy trước khi bị bắt) thì gõ vào cũng vô ích. */
    sitetop_tuagio_chan( $sid, 'xacminh' );

    sitetop_chot_nhap_ma( $sid );

    /* Captcha cổng TIẾP TỤC — tách công tắc riêng (unlock_captcha_enabled) khỏi captcha
       của widget (widget_captcha_enabled) để bật/tắt độc lập. Khi công tắc tắt hoặc chưa
       cắm site key/secret key thì sitetop_verify_turnstile() trả true → luồng cũ y nguyên.
       Chặn TRƯỚC sitetop_verify_and_pay() để bot không dò được mã. */
    if ( ! sitetop_verify_turnstile( sanitize_text_field($_POST['captcha_token'] ?? ''), $ip, 'unlock_captcha_enabled' ) ) {
        wp_send_json_error(array(
            'message'      => 'Xác minh chưa xong hoặc đã hết hạn. Vui lòng tích lại ô xác minh rồi bấm TIẾP TỤC.',
            'need_captcha' => true,
        ));
    }

    if ( function_exists( 'sitetop_dau_hieu_cong_cu' ) && sitetop_dau_hieu_cong_cu() ) sitetop_ghi_nhan_cong_cu( $sid );
    $result = sitetop_verify_and_pay($sid, $code);
    if ( is_wp_error($result) ) {
        wp_send_json_error(array('message' => $result->get_error_message(), 'data' => $result->get_error_data()));
    }
    /* Không kèm số tiền đã định dạng cho trang nhiệm vụ (chủ site chốt 06/10/2026): người
       làm nhiệm vụ trên shortlink không được thấy $. Tiền hiện ở bảng điều khiển của user. */
    wp_send_json_success($result);
}

// Check if code is ready (widget polling)
add_action('wp_ajax_sitetop_check_code_ready', 'sitetop_ajax_check_code_ready');
add_action('wp_ajax_nopriv_sitetop_check_code_ready', 'sitetop_ajax_check_code_ready');
function sitetop_ajax_check_code_ready() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    $rate = sitetop_rate_limit_check('check_code_ready');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');
    // Cầu nối: camp .net trên pool — cờ sẵn sàng do nguồn báo sang; lỡ trượt thì hỏi nguồn (tối đa 1 lần/6s/phiên).
    if ( function_exists( 'sitetop_cn_hoi_co_ma' ) ) sitetop_cn_hoi_co_ma( $sid );
    $ready = get_transient('sitetop_widget_code_ready_' . $sid);

    // Chỉ trả mã về trang unlock SAU KHI user đã bấm copy trên trang đích (widget báo về).
    // Không có cờ này thì vẫn phải tự gõ tay như cũ — tránh việc mở trang unlock là có mã sẵn.
    $code = '';
    if ( ! empty( $ready ) && get_transient( 'sitetop_code_copied_' . $sid ) ) {
        global $wpdb; $p = $wpdb->prefix . 'sitetop_';
        $visit = $wpdb->get_row( $wpdb->prepare(
            "SELECT verify_code, verified_at, ip_address FROM {$p}shortlink_visits WHERE session_id = %s", $sid ) );
        // Giữ đúng ràng buộc như sitetop_ajax_unlock_heartbeat: chỉ lộ mã cho ĐÚNG IP đã tạo phiên
        // và chỉ khi phiên chưa verify.
        if ( $visit && $visit->ip_address === sitetop_get_real_ip()
             && empty( $visit->verified_at ) && ! empty( $visit->verify_code ) ) {
            $code = $visit->verify_code;
        }
    }
    wp_send_json_success(array('code_ready' => ! empty($ready), 'code' => $code));
}

// Widget báo "user đã bấm copy mã" → mở cờ cho check_code_ready trả mã về trang unlock.
add_action('wp_ajax_sitetop_code_copied', 'sitetop_ajax_code_copied');
add_action('wp_ajax_nopriv_sitetop_code_copied', 'sitetop_ajax_code_copied');
function sitetop_ajax_code_copied() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');
    // Chỉ đặt cờ khi mã đã thực sự được cấp — không cho gọi khống để lấy mã sớm.
    if ( ! get_transient('sitetop_widget_code_ready_' . $sid) ) wp_send_json_error('Chưa có mã');
    set_transient('sitetop_code_copied_' . $sid, 1, 2 * HOUR_IN_SECONDS);
    wp_send_json_success();
}

/* ------------------------------------------------------------------
   NHỊP HIỆN DIỆN — "trang đích còn đang mở hay không"
   ------------------------------------------------------------------
   Nhịp tim cũ (unlock_heartbeat) CHỈ chạy sau khi đồng hồ về 0, nên trong
   suốt lúc đếm ngược máy chủ không biết user còn ngồi đó hay đã đóng tab.
   Thiếu tín hiệu này thì rời hẳn website rồi quay lại vẫn được tính giờ —
   giờ vẫn trôi trong lúc user đi vắng.

   Nhịp này CHỈ ghi một dấu thời gian, không cấp mã, không đổi trạng thái —
   cố ý tách khỏi unlock_heartbeat để không đụng vào luồng cấp mã đang chạy
   đúng (nhất là chốt bước 2 trong đó).
   ------------------------------------------------------------------ */
/* ------------------------------------------------------------------
   BÁO RỜI TRANG — chính xác tới từng giây
   ------------------------------------------------------------------
   Nhịp hiện diện 10 giây/lần chỉ đủ để biết "còn hay không", không đủ để
   bắt mốc 10 giây: khoảng cách giữa hai nhịp tự nó đã là 10 giây.
   Trình duyệt bắn pagehide/visibilitychange ĐÚNG lúc user đóng tab hoặc
   chuyển đi, nên ghi thẳng mốc đó rồi so khi quay lại.
   Gửi bằng sendBeacon nên vẫn tới nơi kể cả khi tab đang đóng.
   ------------------------------------------------------------------ */
add_action('wp_ajax_sitetop_widget_left', 'sitetop_ajax_widget_left');
add_action('wp_ajax_nopriv_sitetop_widget_left', 'sitetop_ajax_widget_left');
function sitetop_ajax_widget_left() {
    $sid = sanitize_text_field( $_POST['session_id'] ?? '' );
    if ( ! $sid || ! preg_match( '/^[A-Za-z0-9]{8,32}$/', $sid ) ) wp_send_json_error();
    sitetop_ghi_vet( $sid, 'roitrang' );
    set_transient( 'sitetop_left_' . $sid, time(), 2 * HOUR_IN_SECONDS );
    wp_send_json_success();
}

add_action('wp_ajax_sitetop_widget_ping', 'sitetop_ajax_widget_ping');
add_action('wp_ajax_nopriv_sitetop_widget_ping', 'sitetop_ajax_widget_ping');
function sitetop_ajax_widget_ping() {
    $sid = sanitize_text_field( $_POST['session_id'] ?? '' );
    if ( ! $sid || ! preg_match( '/^[A-Za-z0-9]{8,32}$/', $sid ) ) wp_send_json_error();
    if ( function_exists( 'sitetop_is_scripted_client' ) && sitetop_is_scripted_client() ) wp_send_json_error();
    /* KHÔNG ghi dấu vết ở đây (gỡ 22/09/2026). Đây là cổng bắn 10 giây/lần cho MỖI người
       đang làm nhiệm vụ; bản 20/09 thêm 1 lệnh UPDATE dấu vết + 2 lệnh đọc mốc nhịp đầu vào
       MỖI lần gọi, cùng với hai cổng thăm dò của trang nhiệm vụ (hoima 3 giây/lần,
       nhiptrang). Máy chủ bắt đầu nghẽn từng đợt 1-5 giây, admin chuyển trang chậm hẳn.
       Dấu vết chỉ còn ghi ở các cổng được gọi vài lần mỗi phiên — đủ cho chống bypass. */
    set_transient( 'sitetop_seen_' . $sid, time(), 10 * MINUTE_IN_SECONDS );
    delete_transient( 'sitetop_left_' . $sid );   // đang ở đây thì mốc rời trang cũ vô nghĩa
    wp_send_json_success();
}

// Unlock heartbeat (activity monitor on unlock page)
add_action('wp_ajax_sitetop_unlock_heartbeat', 'sitetop_ajax_unlock_heartbeat');
add_action('wp_ajax_nopriv_sitetop_unlock_heartbeat', 'sitetop_ajax_unlock_heartbeat');
function sitetop_ajax_unlock_heartbeat() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();

    $rate = sitetop_rate_limit_check('unlock_hb');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $ip = sitetop_get_real_ip();
    $visit = $wpdb->get_row($wpdb->prepare(
        "SELECT v.step, v.created_at, v.verify_code, v.verified_at, v.ip_address,
                kc.onsite_time as camp_onsite, kc.traffic_type
         FROM {$p}shortlink_visits v
         LEFT JOIN {$p}keyword_campaigns kc ON v.campaign_id = kc.id
         WHERE v.session_id = %s", $sid));
    if ( ! $visit ) wp_send_json_error('Session not found');

    // Nhịp tim = user CÒN ĐANG MỞ trang nhiệm vụ → gia hạn chốt bàn giao.
    // Chốt này chỉ sống SITETOP_HANDOFF_TTL kể từ lúc mở trang. Ai đọc hướng dẫn lâu
    // (camp direct: đọc xong mới copy URL, dán sang tab khác) là chốt hết hạn, sang
    // trang đích bị chặn ngay dù đang ngồi ngay trên trang nhiệm vụ.
    set_transient( 'sitetop_handoff_' . $sid, time(), SITETOP_HANDOFF_TTL );

    $elapsed = strtotime(sitetop_current_time()) - strtotime($visit->created_at);
    $onsite = (int) ($visit->camp_onsite ?? 70);
    $is_nocode = ($visit->traffic_type ?? '1step') === 'nocode';
    $required = $is_nocode ? 0 : max($onsite - 5, 10);

    // Only expose verify_code to original visitor IP
    $is_owner = ( $visit->ip_address === $ip );
    $code_to_return = '';
    if ( $is_owner && empty( $visit->verified_at ) && ! empty( $visit->verify_code ) ) {
        $code_to_return = $visit->verify_code;
    }

    wp_send_json_success(array(
        'step' => $visit->step,
        'elapsed' => $elapsed,
        'onsite_time' => $onsite,
        'remaining' => max(0, $required - $elapsed),
        'ready' => $is_nocode || $elapsed >= $required,
        'has_code' => ! empty($visit->verify_code),
        'verify_code' => $code_to_return,
        'traffic_type' => $visit->traffic_type ?? '1step',
    ));
}

// Change keyword (get different campaign)
add_action('wp_ajax_sitetop_change_keyword', 'sitetop_ajax_change_keyword');
add_action('wp_ajax_nopriv_sitetop_change_keyword', 'sitetop_ajax_change_keyword');
function sitetop_ajax_change_keyword() {
    $sid = sanitize_text_field($_REQUEST['session_id'] ?? '');
    $exclude_id = absint($_REQUEST['exclude_id'] ?? 0);
    if ( ! $sid ) wp_send_json_error('Missing session');

    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $ip = sitetop_get_real_ip();
    $visit = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$p}shortlink_visits WHERE session_id=%s AND ip_address=%s", $sid, $ip));
    if ( ! $visit ) wp_send_json_error('Visit not found');

    /* HẠN MỨC LẤY NHIỆM VỤ cũng phải xét Ở ĐÂY. Đổi nhiệm vụ tạo hẳn một PHIÊN MỚI bằng
       $wpdb->insert bên dưới, tức KHÔNG đi qua sitetop_create_visit_session() — chỗ duy nhất
       có hạn mức trước đó. Đo trên production 08/09/2026 17:35, ba tiếng sau khi bật hạn mức:
       vẫn còn 4 IP vượt trần, trong đó một IP đạt 10 lượt mà chỉ trên 2 shortlink — đúng dấu
       vết bấm "Đổi chiến dịch" liên tục để lách. Bịt luôn cửa này.
       Xét TRƯỚC khi chọn chiến dịch để khỏi đốt oan một camp của khách. */
    $hm_doi = sitetop_han_muc_nhiem_vu( $ip );
    if ( ! $hm_doi['allowed'] ) {
        $cho = (int) ( $hm_doi['cho_giay'] ?? 0 );
        wp_send_json_error( array( 'message' => 'Bạn đã dùng hết ' . (int) $hm_doi['limit']
            . ' lượt nhận nhiệm vụ trong ' . (int) $hm_doi['gio'] . ' giờ. Mở lại sau '
            . ( $cho >= 3600 ? round( $cho / 3600, 1 ) . ' giờ' : max( 1, ceil( $cho / 60 ) ) . ' phút' ) . '.' ) );
    }

    $campaign = sitetop_get_random_active_campaign($ip, $exclude_id);

    if ( ! $campaign ) wp_send_json_error(array('message' => 'Không có chiến dịch khác phù hợp'));

    /* ĐỔI NHIỆM VỤ = PHIÊN HOÀN TOÀN MỚI.
       Bản cũ chỉ UPDATE campaign_id ngay trên hàng cũ và KHÔNG trả session mới, trong khi
       client đã chờ res.data.new_session_id — không có thì nó rơi vào window.location.reload(),
       tức nạp lại ĐÚNG phiên cũ. Hậu quả: nhiệm vụ B thừa hưởng nguyên trạng thái của A —
       đồng hồ (transient sitetop_timer_ khiến widget nhận resume_countdown = đếm tiếp 56 giây
       còn lại của A), cờ Cloudflare (sitetop_captcha_ok_) nên bỏ luôn bước xác minh, và cả
       dấu bàn giao (sitetop_handoff_). Nay cấp hẳn session_id mới cho B. */
    $new_sid  = sitetop_generate_session_id();
    $ip_quota = sitetop_ip_view_quota( $ip, (int) $visit->shortlink_id );
    $tao_moi  = $wpdb->insert( "{$p}shortlink_visits", array(
        'shortlink_id'      => (int) $visit->shortlink_id,
        'user_id'           => (int) $visit->user_id,   // chủ shortlink, không phải người xem
        'session_id'        => $new_sid,
        'campaign_id'       => (int) $campaign->id,
        'order_id'          => (int) ( $campaign->order_id ?? 0 ),
        'ip_address'        => $ip,
        'original_ip'       => $ip,
        'user_agent'        => sanitize_text_field( $_SERVER['HTTP_USER_AGENT'] ?? '' ),
        'referer'           => (string) ( $visit->referer ?? '' ),
        'step'              => 'started',
        'ip_limit_exceeded' => $ip_quota['allowed'] ? 0 : 1,
        'created_at'        => sitetop_current_time(),   // đồng hồ B tính từ ĐÂY
    ) );
    if ( ! $tao_moi ) wp_send_json_error( array( 'message' => 'Không tạo được nhiệm vụ mới, vui lòng thử lại' ) );

    /* Đóng phiên cũ. Dùng 'expired' — giá trị step đã có sẵn trong hệ thống — thay vì xoá
       hàng, để thống kê vẫn thấy lượt này đã mở rồi bỏ dở. KHÔNG cộng total_clicks vì đây
       không phải một lượt bấm shortlink mới. */
    /* ... nhưng KHÔNG đụng phiên ĐÃ CHỐT XONG (25/09/2026). User làm xong nhiệm vụ rồi bấm
       "Đổi nhiệm vụ" để lấy việc mới là chuyện bình thường; đóng hàng cũ lúc đó là xoá mất
       dấu 'verified' của một lượt đã trả tiền — bảng admin hiện "Hết hạn · Đã trả".
       verified_at có mặt = đã qua lần chốt đầy đủ (kể cả lượt 'rejected'); reward_paid = 1 =
       đã trả thưởng. Phiên chốt sớm (verified_at còn NULL) vẫn đóng như cũ. */
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}shortlink_visits SET step = 'expired'
         WHERE id = %d AND verified_at IS NULL AND reward_paid = 0",
        (int) $visit->id
    ) );

    /* Xoá SẠCH mọi dấu vết của phiên cũ — đủ 14 khoá, không sót cái nào. Sót một cái là
       nhiệm vụ B lại thừa hưởng đúng thứ đó. */
    foreach ( array(
        'sitetop_widget_code_ready_', 'sitetop_code_copied_',  'sitetop_verify_code_',
        'sitetop_google_clicked_',    'sitetop_captcha_ok_',   'sitetop_handoff_',
        'sitetop_hoff_loi_',          'sitetop_timer_',        'sitetop_widget_cd_',
        'sitetop_widget_code_',       'sitetop_seen_',         'sitetop_left_',
        'sitetop_toofast_',           'sitetop_congcu_',       'sitetop_iframe_',
        'sitetop_gialap_',
        'sitetop_handoff_noi_',       'sitetop_s1host_',       'sitetop_nhip1_',
        'sitetop_nguongia_',         'sitetop_reflech_',      'sitetop_tuagio_',
        'sitetop_nhipnhanh_',
        'sitetop_hv_',                // 29/11: mốc báo cáo hành vi (chốt hành vi sát lúc xin mã)
        'sitetop_b1xong_',            // 02/12: dấu máy chủ đã xác nhận xong bước 1 (camp 2 bước)
        'sitetop_vung2_',             // 04/12: lượt Bypass (vùng 2) — không trừ khách, chốt rejected
        'sitetop_vaob2_',             // 04/12: mốc vào bước 2 (cổng cấp mã camp 2 bước)
            'sitetop_cn_ma_', 'sitetop_cn_hoi_',   // cầu nối .net ⇄ .one: marker mã-do-nguồn-cấp + throttle hỏi nguồn (phiên cũ không được kéo sang phiên mới)
) as $_khoa ) {
        delete_transient( $_khoa . $sid );
    }

    wp_send_json_success(array(
        'new_session_id' => $new_sid,   // client redirect sang ?sid= này -> mọi state JS dựng lại từ đầu
        'campaign_id' => $campaign->id,
        'keyword' => $campaign->keyword,
        'target_url' => $campaign->target_url,
        'target_title' => $campaign->target_title ?? '',
        'target_description' => $campaign->target_description ?? '',
        'traffic_type' => $campaign->traffic_type ?? '1step',
        'onsite_time' => $campaign->onsite_time ?? 70,
        'countdown_seconds' => $campaign->countdown_seconds ?? 30,
        'screenshot_desktop_url' => $campaign->screenshot_desktop_url ?? '',
        'screenshot_mobile_url' => $campaign->screenshot_mobile_url ?? '',
        'is_nocode' => ($campaign->traffic_type ?? '') === 'nocode',
    ));
}

/* Số giây còn lại trước khi IP này được bấm "Báo lỗi mã" lần nữa. 0 = bấm được ngay.
   Một nguồn duy nhất cho cả chốt chặn lúc gửi lẫn endpoint hỏi giờ của cái nút, để
   hai nơi không bao giờ nói hai con số khác nhau. */
function sitetop_baoloi_khoa_key( $ip = null ) {
    if ( $ip === null ) $ip = sitetop_get_real_ip();
    return 'sitetop_baoloi_' . md5( (string) $ip );
}
function sitetop_baoloi_con_lai( $ip = null ) {
    $moc = get_transient( sitetop_baoloi_khoa_key( $ip ) );
    if ( ! $moc ) return 0;
    return max( 0, SITETOP_REPORT_GAP - ( time() - (int) $moc ) );
}
function sitetop_baoloi_cau_doi( $giay ) {
    $giay = max( 1, (int) $giay );
    $phut = intdiv( $giay, 60 );
    $du   = $giay % 60;
    return sprintf(
        'Bạn vừa báo lỗi rồi. Vui lòng đợi %s nữa mới báo tiếp được.',
        $phut > 0 ? ( $phut . ' phút ' . $du . ' giây' ) : ( $du . ' giây' )
    );
}

/* Nút hỏi giờ TRƯỚC khi mở bảng, để user khỏi gõ xong mới bị từ chối.
   Chỉ đọc, không ghi gì — bấm bao nhiêu lần cũng không tự khoá mình. */
add_action('wp_ajax_sitetop_report_cooldown', 'sitetop_ajax_report_cooldown');
add_action('wp_ajax_nopriv_sitetop_report_cooldown', 'sitetop_ajax_report_cooldown');
function sitetop_ajax_report_cooldown() {
    $con = sitetop_baoloi_con_lai();
    wp_send_json_success( array(
        'remaining' => $con,
        'message'   => $con > 0 ? sitetop_baoloi_cau_doi( $con ) : '',
    ) );
}

/* KHOÁ 30 PHÚT KHI MỞ SHORTLINK BẰNG TRÌNH DUYỆT ẨN DANH.
   Dùng dấu riêng, KHÔNG ghi vào ip_reputation: bảng đó là hồ sơ gian lận thật
   (proxy, fake IP, 1.1.1.1) và khoá 12 giờ (SITETOP_IP_KHOA_GIO) — trộn ẩn danh vào
   vừa làm bẩn dữ liệu, vừa vô tình nâng án 30 phút thành 12 giờ.

   KHOÁ THEO IP + THIẾT BỊ, KHÔNG PHẢI IP TRẦN.
   Mạng di động Việt Nam thiếu IPv4 nên dùng CGNAT: hàng trăm thuê bao chung một
   địa chỉ công cộng. Khoá IP trần là một người ẩn danh kéo theo cả đám cùng chết
   30 phút — người bị vạ chẳng làm gì sai và cũng không hiểu vì sao.

   Thêm User-Agent và Accept-Language vào khoá. Hai thứ này có sẵn trong MỌI
   request ở phía máy chủ, không cần JavaScript — nên vẫn kiểm được ngay lúc dựng
   trang, trước khi có dòng JS nào chạy. User-Agent của Chrome Android mang theo
   phiên bản Android, phiên bản trình duyệt và thường cả tên máy; hai người ngẫu
   nhiên sau cùng một IP trùng khít cả chuỗi đó là rất hiếm.
   IPv6 vốn đã chính xác sẵn (mỗi thuê bao một khối /64 riêng), thêm thiết bị vào
   cũng không hại gì. */
function sitetop_andanh_khoa_key( $ip = null, $ua = null, $lang = null ) {
    if ( $ip === null )   $ip   = sitetop_get_real_ip();
    if ( $ua === null )   $ua   = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
    if ( $lang === null ) $lang = (string) ( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' );
    return 'sitetop_andanh_' . md5( $ip . '|' . $ua . '|' . $lang );
}
function sitetop_andanh_dang_khoa( $ip = null ) {
    return (bool) get_transient( sitetop_andanh_khoa_key( $ip ) );
}

add_action('wp_ajax_sitetop_bao_an_danh', 'sitetop_ajax_bao_an_danh');
add_action('wp_ajax_nopriv_sitetop_bao_an_danh', 'sitetop_ajax_bao_an_danh');
function sitetop_ajax_bao_an_danh() {
    /* PHẢI kèm phiên đang mở. Trước đây endpoint nhận request rỗng cũng khoá —
       nghĩa là bất kỳ ai cũng gọi được để tự khoá mình, và trên IP dùng chung thì
       khoá lây sang người khác. Bắt buộc có session_id của một lượt CÓ THẬT, chưa
       xong, mới nhận: kẻ phá muốn khoá phải tự đi mở shortlink thật đã. */
    $sid = sanitize_text_field( $_POST['session_id'] ?? '' );
    if ( ! $sid || ! preg_match( '/^[A-Za-z0-9]{8,64}$/', $sid ) ) {
        wp_send_json_error( 'Thiếu phiên' );
    }
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $co = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits
          WHERE session_id = %s AND reward_paid = 0
            AND created_at > DATE_SUB(%s, INTERVAL 2 HOUR)",
        $sid, sitetop_current_time()
    ) );
    if ( ! $co ) {
        wp_send_json_error( 'Phiên không hợp lệ' );
    }

    set_transient(
        sitetop_andanh_khoa_key(),
        time(),
        SITETOP_ANDANH_BLOCK_MINUTES * MINUTE_IN_SECONDS
    );
    sitetop_an_danh_ghi( 'khoa', $sid );
    wp_send_json_success();
}

/* 06/12/2026: NHẬT KÝ ẨN DANH — user báo "không dùng ẩn danh mà bị chặn".
   Ghi mỗi lần khoá / lần dò lệch / lần tự gỡ: trình duyệt, cách dò, hạn mức lưu trữ,
   User-Agent rút gọn. Vừa ghi dấu vết vào lượt (dau_vet), vừa giữ 2000 dòng gần nhất
   trong option sitetop_nhat_ky_an_danh (không autoload) để đếm nhanh. */
function sitetop_an_danh_ghi( $loai, $sid = '' ) {
    $sach  = function( $v, $l ) { return substr( preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $v ), 0, $l ); };
    $cach  = $sach( $_POST['cach'] ?? '', 12 );
    $trinh = $sach( $_POST['trinh'] ?? '', 12 );
    $han   = (int) ( $_POST['han_mb'] ?? -1 );
    if ( $sid && function_exists( 'sitetop_ghi_vet' ) ) {
        sitetop_ghi_vet( $sid, 'andanh_' . $loai, 'cach=' . $cach . ' tr=' . $trinh . ' han=' . $han . 'MB' );
    }
    $ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
    $nk = get_option( 'sitetop_nhat_ky_an_danh', array() );
    if ( ! is_array( $nk ) ) $nk = array();
    $nk[] = array(
        't' => sitetop_current_time(), 'loai' => $loai, 'sid' => $sid, 'cach' => $cach,
        'tr' => $trinh, 'han' => $han, 'ua' => substr( $ua, 0, 160 ),
        'ip' => function_exists( 'sitetop_get_real_ip' ) ? sitetop_get_real_ip() : '',
    );
    if ( count( $nk ) > 2000 ) $nk = array_slice( $nk, -2000 );   // 08/12: 300 dòng chỉ đủ ~6 giờ ở .net
    update_option( 'sitetop_nhat_ky_an_danh', $nk, false );
}

/* Lần dò 1 ra ẩn danh nhưng lần 2 ra thường → KHÔNG khoá, chỉ ghi để đếm. */
add_action('wp_ajax_sitetop_lech_an_danh', 'sitetop_ajax_lech_an_danh');
add_action('wp_ajax_nopriv_sitetop_lech_an_danh', 'sitetop_ajax_lech_an_danh');
function sitetop_ajax_lech_an_danh() {
    $sid = sanitize_text_field( $_POST['session_id'] ?? '' );
    if ( ! $sid || ! preg_match( '/^[A-Za-z0-9]{8,64}$/', $sid ) ) wp_send_json_error();
    if ( function_exists( 'sitetop_rate_limit_check' ) ) {
        $rate = sitetop_rate_limit_check( 'shortlink_click' );
        if ( empty( $rate['allowed'] ) ) wp_send_json_error();
    }
    sitetop_an_danh_ghi( 'lech', $sid );
    wp_send_json_success();
}

/* GỠ KHOÁ SỚM KHI ĐÃ QUAY LẠI CỬA SỔ THƯỜNG.
   Khoá gồm IP + máy + ngôn ngữ, mà tắt ẩn danh không đổi thứ nào trong ba — nên
   người lỡ mở nhầm, làm đúng ngay, vẫn phải ngồi chờ đủ 30 phút. Endpoint này cho
   họ vào lại ngay khi bộ dò xác nhận không còn ẩn danh.

   Không nới lỏng gì cho người cố tình: khoá chỉ được gỡ khi trình duyệt KHÔNG còn
   ẩn danh, tức họ đã phải làm đúng điều hệ thống muốn. Mức độ tin cậy đúng bằng
   chiều ngược lại — cả hai đều do trình duyệt tự khai; ai muốn lách thì đã chặn
   luôn bộ dò từ đầu, chẳng cần tới đây.

   Khoá được tính từ CHÍNH request này (IP, User-Agent, ngôn ngữ của người gọi) nên
   không ai gỡ hộ được cho người khác — cùng lắm là tự gỡ cho mình. */
add_action('wp_ajax_sitetop_go_an_danh', 'sitetop_ajax_go_an_danh');
add_action('wp_ajax_nopriv_sitetop_go_an_danh', 'sitetop_ajax_go_an_danh');
function sitetop_ajax_go_an_danh() {
    if ( function_exists( 'sitetop_rate_limit_check' ) ) {
        $rate = sitetop_rate_limit_check( 'shortlink_click' );
        if ( empty( $rate['allowed'] ) ) wp_send_json_error( 'Thử lại sau' );
    }
    if ( get_transient( sitetop_andanh_khoa_key() ) ) {
        delete_transient( sitetop_andanh_khoa_key() );
        sitetop_an_danh_ghi( 'tugo' );   // đang bị khoá mà trang chặn dò lại ra "thường"
    }
    wp_send_json_success();
}

// Report shortlink error
add_action('wp_ajax_sitetop_report_shortlink_error', 'sitetop_ajax_report_error');
add_action('wp_ajax_nopriv_sitetop_report_shortlink_error', 'sitetop_ajax_report_error');
function sitetop_ajax_report_error() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    $error = sanitize_textarea_field($_POST['error_message'] ?? $_POST['message'] ?? '');
    $type = sanitize_text_field($_POST['error_type'] ?? 'general');
    if ( ! $sid ) wp_send_json_error();

    /* MỖI IP CHỈ BÁO LỖI 1 LẦN TRONG 5 PHÚT — áp toàn hệ thống.
       Khoá theo ĐÚNG địa chỉ IP, không kèm session, task hay từ khoá: đổi nhiệm vụ,
       đổi từ khoá, nhảy giữa Search Key và Direct, hay tải lại trang đều KHÔNG gỡ
       được khoá.

       Không dùng chung rổ 'report_issue' (5 lần/5 phút) vì rổ đó còn phục vụ chức
       năng thêm Nguồn file gốc — siết nó lại là chặn oan chỗ khác. Dùng dấu riêng
       để còn tính được số giây còn lại mà báo cho user. */
    $_con_bl = sitetop_baoloi_con_lai();
    if ( $_con_bl > 0 ) {
        wp_send_json_error( sitetop_baoloi_cau_doi( $_con_bl ) );
        return;
    }

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $table = "{$p}shortlink_reports";
    $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
    if ( $exists ) {
        $wpdb->insert($table, array(
            'session_id' => $sid, 'error_type' => $type,
            'error_message' => $error, 'ip_address' => sitetop_get_real_ip(),
            'created_at' => sitetop_current_time(),
        ));
    }

    /* Ghi dấu SAU khi đã nhận báo cáo. Đặt trước thì một lần bị từ chối vì lý do
       khác cũng khoá mất 5 phút của user. */
    set_transient( sitetop_baoloi_khoa_key(), time(), SITETOP_REPORT_GAP );

    // Email admin
    sitetop_send_report_error_email( $sid, $type, $error );

    // Tự tạm dừng camp khi bị nhiều IP báo lỗi trong 1 giờ + báo Telegram admin.
    if ( function_exists( 'sitetop_report_autopause_on_report' ) ) {
        sitetop_report_autopause_on_report( $sid, sitetop_get_real_ip() );
    }

    wp_send_json_success();
}

// Mark visit expired
add_action('wp_ajax_sitetop_mark_visit_expired', 'sitetop_ajax_mark_visit_expired');
add_action('wp_ajax_nopriv_sitetop_mark_visit_expired', 'sitetop_ajax_mark_visit_expired');
function sitetop_ajax_mark_visit_expired() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();

    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : $_SERVER['REMOTE_ADDR'];
    /* CHỪA LƯỢT 'rejected' (26/09/2026) — nguồn giả / referer lệch chốt ở bước đó.
       Lượt bị chặn xong thì user đóng tab, beacon này chạy và ghi đè 'rejected' -> 'expired'.
       Bảng admin đọc "đã chốt" = (có verified_at) VÀ (step khác 'rejected'), nên mất dấu là
       lượt BỊ CHẶN hiện "Hoàn thành" — chủ site báo đúng chỗ này 26/09 (thấy trên .one).
       Tiền hai đầu vẫn 0đ (mọi câu đếm view dùng customer_paid=1), chỉ
       dấu vết bị xoá. Đo lúc sửa: .net 9/12 lượt mất dấu, .one 3/3. */
    $wpdb->query($wpdb->prepare(
        "UPDATE {$p}shortlink_visits SET step = 'expired'
          WHERE session_id = %s AND ip_address = %s AND step NOT IN ('verified','rejected')",
        $sid, $ip));
    wp_send_json_success();
}

/* CHẶN CỨNG TOÀN PHIÊN KHI DÍNH TUA GIỜ — chủ site chốt 28/09/2026: "kể cả camp 1 bước,
   2 bước và Direct, bỏ luôn không cho hiện mã".
   Một hàm dùng chung cho MỌI cổng của phiên, để không cổng nào sót: bắt được ở đâu thì
   phiên đó chết ở mọi chỗ, không riêng cổng cấp mã.
   Cờ do bốn đường đặt: widget thấy nhịp tới sớm, widget thấy performance.now bị vá, máy chủ
   đếm nhịp đòi mã, và máy chủ thấy chưa đủ giờ bước 1. Mức 3 (mặc định) = chặn.
   Trả kèm chan_tuagio để widget DỪNG HẲN, không hẹn gọi lại — dưới script tua 50x thì mỗi
   lần hẹn 3 giây thành 60ms, tự biến máy kẻ gian thành cỗ máy dội cổng admin-ajax. */
function sitetop_tuagio_chan( $sid, $cong = '' ) {
    if ( (int) sitetop_get_option( 'tua_gio_muc', 3 ) < 3 ) return false;
    if ( ! get_transient( 'sitetop_tuagio_' . $sid ) ) return false;
    if ( $cong && function_exists( 'sitetop_ghi_vet' ) ) {
        sitetop_ghi_vet( $sid, 'chan_tuagio', $cong );
    }
    wp_send_json_error( array(
        'message'     => 'Phát hiện can thiệp đồng hồ trình duyệt. Phiên này bị huỷ — hãy tắt công cụ rồi mở nhiệm vụ mới.',
        'data'        => array( 'chan_tuagio' => 1 ),
        'chan_tuagio' => 1,
    ) );
    return true;
}

/* BƯỚC 2 — GHI DẤU LÚC VÀO (04/10/2026).
   Trang bước 2 trước đây KHÔNG gọi gì cho tới lúc xin mã, nên lượt kẹt giữa chừng không để
   lại dấu vết nào: chủ site báo "đôi lúc khựng, báo Vui lòng truy cập link nhiệm vụ" mà dấu
   vết dừng hẳn ở roitrang — không có cách nào biết hỏng ở đâu.
   Cổng này CHỈ ghi một dòng dấu vết: không đụng tiền, không đổi step, không cấp cờ nào, nên
   không có gì để lợi dụng. Widget gọi ĐÚNG MỘT LẦN mỗi phiên lúc vào nhánh bước 2 — KHÔNG
   phải cổng thăm dò lặp (bài học 22/09: gắn máy đo vào cổng thăm dò làm admin chậm hẳn,
   xem test-do-dau-vet.php). */
add_action('wp_ajax_sitetop_widget_buoc2_vao', 'sitetop_ajax_widget_buoc2_vao');
add_action('wp_ajax_nopriv_sitetop_widget_buoc2_vao', 'sitetop_ajax_widget_buoc2_vao');
function sitetop_ajax_widget_buoc2_vao() {
    $sid = sanitize_text_field( $_POST['session_id'] ?? '' );
    if ( ! $sid ) wp_send_json_error();
    $rate = sitetop_rate_limit_check( 'shortlink_click' );
    if ( ! $rate['allowed'] ) wp_send_json_error( 'Rate limited' );
    // nguon=co: widget tự nhận ra bằng cờ localStorage. nguon=maychu: cờ trượt, máy chủ cứu.
    $nguon = ( ( $_POST['nguon'] ?? '' ) === 'maychu' ) ? 'maychu' : 'co';
    sitetop_ghi_vet( $sid, 'vaobuoc2', 'nguon=' . $nguon );
    /* 04/12/2026: mốc VÀO BƯỚC 2 (lần gần nhất) — cổng cấp mã camp 2 bước đòi mốc này đủ buoc2_giay giây.
       Đáng tin hơn sitetop_b1xong_: dấu đó trượt khi start_timer bước 2 tới lúc lượt chưa ở 'target_visited' (đo 04/12, #1683972). */
    if ( preg_match( '/^[A-Za-z0-9]{8,64}$/', $sid ) ) set_transient( 'sitetop_vaob2_' . $sid, time(), 2 * HOUR_IN_SECONDS );
    wp_send_json_success();
}

// Widget start timer: reset created_at so onsite_time counts from click moment
add_action('wp_ajax_sitetop_widget_start_timer', 'sitetop_ajax_widget_start_timer');
add_action('wp_ajax_nopriv_sitetop_widget_start_timer', 'sitetop_ajax_widget_start_timer');
function sitetop_ajax_widget_start_timer() {
    $sid = sanitize_text_field($_POST['session_id'] ?? '');
    if ( ! $sid ) wp_send_json_error();
    sitetop_ghi_vet( $sid, 'batgio' );
    sitetop_tuagio_chan( $sid, 'batgio' );   // dính tua giờ thì không cho bấm bắt đầu nữa
    if ( sitetop_nguon_gia_xu_ly( $sid, 'batgio' ) === 'chan' ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để làm nhiệm vụ.' ) );
    if ( sitetop_nguon_gia_da_danh_dau( $sid ) ) {   // dấu 'chac' từ cổng trước (28/11)
        sitetop_ghi_vet( $sid, 'chan_nguongia_cu', 'batgio' );
        wp_send_json_error( array( 'message' => 'Hãy mở trang đích để làm nhiệm vụ.' ) );
    }
    if ( sitetop_ref_lech_xu_ly( $sid, 'batgio' ) === 'chan' ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để làm nhiệm vụ.' ) );
    // Khung trình duyệt tự động của bot (04/12) — dừng phiên TRƯỚC khi đếm. Xem sitetop_mt_bot_trung().
    if ( sitetop_mt_bot_xu_ly( $sid, 'batgio' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để làm nhiệm vụ.' ) );
    if ( sitetop_host_gia_xu_ly( $sid, 'batgio' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để làm nhiệm vụ.' ) );
    if ( sitetop_thieu_mt_xu_ly( $sid, 'batgio' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để làm nhiệm vụ.' ) );
    if ( sitetop_widget_gia_xu_ly( $sid, 'batgio' ) ) wp_send_json_error( array( 'message' => 'Hãy mở trang đích để làm nhiệm vụ.' ) );

    $rate = sitetop_rate_limit_check('shortlink_click');
    if ( ! $rate['allowed'] ) wp_send_json_error('Rate limited');

    global $wpdb; $p = $wpdb->prefix . 'sitetop_';

    // Validate visit exists + IP matches original visitor
    $ip = function_exists('sitetop_get_real_ip') ? sitetop_get_real_ip() : $_SERVER['REMOTE_ADDR'];
    $visit = $wpdb->get_row( $wpdb->prepare(
        "SELECT v.*, kc.onsite_time FROM {$p}shortlink_visits v
         LEFT JOIN {$p}keyword_campaigns kc ON v.campaign_id = kc.id
         WHERE v.session_id = %s AND v.step != 'verified'", $sid
    ));
    if ( ! $visit ) wp_send_json_error('Invalid session');
    if ( $visit->ip_address !== $ip ) wp_send_json_error('IP mismatch');

    $is_step2 = ! empty( $_POST['step2'] );

    if ( $is_step2 && $visit->step === 'target_visited' ) {
        // Step2 return: credit ONLY the real wall-clock time the visitor actually spent on
        // the target site (server-recorded target_visited_at), capped at onsite_time. This
        // closes the countdown-bypass: a client can NO LONGER backdate created_at to satisfy
        // the full onsite instantly — real time must elapse between target_visited and this
        // call. Legit 2-step users (who spent >= onsite on target) still get full credit.
        $onsite = (int) ( $visit->onsite_time ?? 70 );
        $now_ts = strtotime( sitetop_current_time() );
        $visited_ts = ! empty( $visit->target_visited_at ) ? strtotime( $visit->target_visited_at ) : 0;
        $spent_on_target = $visited_ts ? max( 0, $now_ts - $visited_ts ) : 0;
        $credit = min( $onsite, $spent_on_target );

        /* ĐÒI ĐỦ GIỜ Ở TRANG THỨ NHẤT — chủ site chốt 28/09/2026 ("vẫn tua time bước 1 được").
           Lỗ hổng cấu trúc: đồng hồ bước 1 chỉ chạy ở trình duyệt. Tua nó thì user nhảy sang
           trang hai sau vài giây; phép trừ ở trên tuy không cho họ ăn gian TỔNG thời gian
           (phải ngồi bù ở trang hai) nhưng KHÁCH HÀNG MẤT đúng thứ họ trả tiền: lượt đứng
           đủ giờ trên TRANG THỨ NHẤT.
           target_visited_at là mốc MÁY CHỦ ghi lúc widget ping lần đầu trên trang đích —
           console không chạm tới được. Nên ở đây đòi thẳng: chưa ở đủ (onsite - 5) giây thì
           KHÔNG cho mở bước 2, báo rõ còn thiếu bao nhiêu giây.
           Người thật luôn qua: đồng hồ của họ chạy đúng nhịp nên khi hiện hướng dẫn bước 2 là
           đã trôi trọn onsite giây; các chốt hành vi còn TẠM DỪNG đồng hồ nên thời gian thật
           chỉ dài hơn. Biên 5 giây chừa cho sai số mạng, đúng biên đang dùng ở cổng cấp mã. */
        $can_co = max( 10, $onsite - 5 );
        if ( $spent_on_target < $can_co ) {
            $con_thieu = $can_co - $spent_on_target;
            if ( function_exists( 'sitetop_ghi_vet' ) ) {
                sitetop_ghi_vet( $sid, 'tuagio', 'buoc1_thieu=' . $spent_on_target . '/' . $can_co . 's' );
            }
            if ( (int) sitetop_get_option( 'tua_gio_muc', 3 ) > 0 ) {
                set_transient( 'sitetop_tuagio_' . $sid, 1, 2 * HOUR_IN_SECONDS );
            }
            wp_send_json_error( array(
                'message' => 'Chưa đủ thời gian ở trang thứ nhất — còn thiếu ' . $con_thieu
                    . ' giây. Hãy quay lại trang đó và ở đủ giờ rồi mới sang bước 2.',
            ) );
        }

        $past_time = date( 'Y-m-d H:i:s', $now_ts - $credit );
        $wpdb->update("{$p}shortlink_visits", array(
            'created_at' => $past_time,
            'verify_code' => null,
            'code_shown_at' => null,
        ), array('session_id' => $sid, 'step' => 'target_visited'));
        /* 02/12/2026 — DẤU "ĐÃ XONG BƯỚC 1" (máy chủ vừa tự kiểm đủ giờ trang thứ nhất ở trên). Trước đây kết quả
           này không được nhớ: một cú start_timer thường sau đó (khách quay về trang có hướng dẫn…) đặt created_at
           về hiện tại, mọi trang nội bộ tải SAU lần đầu đều bị coi là bước 1 — chủ site thấy "sang link nội bộ
           lại đếm 38/70 giây thay vì 15". Xem verify_access (nhận bước 2) và nhánh !$is_step2 bên dưới. */
        set_transient( 'sitetop_b1xong_' . $sid, time(), 2 * HOUR_IN_SECONDS );   // 04/12: lưu MỐC GIỜ (vẫn truthy) — cổng cấp mã đòi đủ giây bước 2
    }
    /* HAI VIỆC KHÁC NHAU, ĐỪNG GỘP:
       (a) dấu "user ĐÃ bấm nút bắt đầu" — quyết định lượt có được TỰ CHẠY TIẾP khi
           chuyển URL hay không;
       (b) mốc giờ created_at — quyết định đếm từ giây nào.

       Bản 03/09 dời cả hai ra sau captcha để giờ không bị đốt lúc xác minh. Nhưng
       kéo theo (a) là sai: chưa qua captcha thì không có dấu, chuyển URL giữa chừng
       mất quyền tự chạy, user phải bấm lại và xác minh lại từ đầu.
       Giờ (a) đặt ngay lúc bấm (mark=1, KHÔNG đụng created_at), (b) vẫn chỉ đặt sau
       khi xác minh xong. */
    set_transient( 'sitetop_timer_' . $sid, 1, 2 * HOUR_IN_SECONDS );

    if ( ! empty( $_POST['mark'] ) ) {
        wp_send_json_success( 'marked' );   // chỉ ghi dấu, chưa bấm đồng hồ
        return;
    }

    if ( ! $is_step2 && ! get_transient( 'sitetop_b1xong_' . $sid ) ) {   // 02/12: đã xong bước 1 thì không đặt lại giờ
        $wpdb->update("{$p}shortlink_visits", array(
            'created_at' => sitetop_current_time(),
            'verify_code' => null,
            'code_shown_at' => null,
        ), array('session_id' => $sid));
    }

    delete_transient('sitetop_widget_code_ready_' . $sid);
    delete_transient('sitetop_code_copied_' . $sid);
    delete_transient('sitetop_verify_code_' . $sid);
    delete_transient('sitetop_widget_code_' . $sid);
    wp_send_json_success();
}

/* ============================================================
   WIDGET VERIFY ACCESS
   Called by widget.js on target website.
   Matches visit by: IP + campaign target_url domain
   ============================================================ */
add_action('wp_ajax_sitetop_widget_verify_access', 'sitetop_ajax_widget_verify_access');
add_action('wp_ajax_nopriv_sitetop_widget_verify_access', 'sitetop_ajax_widget_verify_access');
function sitetop_ajax_widget_verify_access() {
    $rate = sitetop_rate_limit_check('widget_verify');
    if ( ! $rate['allowed'] ) { wp_send_json_error('Rate limited'); return; }
    sitetop_ghi_vet( sanitize_text_field( $_POST['session_id'] ?? '' ), 'xacminh_som' );

    // C2 hardening: a legit widget runs in a real browser. Reject obvious scripted clients
    // (curl/python/headless) that forge the Origin header to set url_matched/from_google.
    if ( sitetop_is_scripted_client() ) { wp_send_json_error('Forbidden'); return; }

    // Công cụ bypass giả Origin=trang-đích bằng GM_xmlhttpRequest (không mở web khách thật)
    // để lấy url_matched. Mức 1 chỉ cảnh báo, mức 2 mới chặn cấp url_matched (xem sitetop_congcu_muc).
    $_muc_cc = sitetop_congcu_muc();
    if ( $_muc_cc >= 1 ) sitetop_ghi_nhan_cong_cu( sanitize_text_field( $_POST['session_id'] ?? '' ) );
    if ( $_muc_cc >= 2 ) { wp_send_json_error('Forbidden'); return; }

    // Widget báo đang trong iframe (kf=0) — công cụ tải trang đích ở nền. Mức 1 cảnh báo, 2 chặn.
    $_muc_if = sitetop_iframe_muc();
    if ( $_muc_if >= 1 ) sitetop_canh_bao_iframe( sanitize_text_field( $_POST['session_id'] ?? '' ) );
    if ( $_muc_if >= 2 ) { wp_send_json_error('Forbidden'); return; }

    // Trang đích bị giả lập (referrer ghi đè / bảng "SiteTop Bypass") — xem sitetop_gialap_muc().
    $_muc_gl = sitetop_gialap_muc();
    if ( $_muc_gl >= 1 ) sitetop_canh_bao_gialap( sanitize_text_field( $_POST['session_id'] ?? '' ) );
    if ( $_muc_gl >= 2 ) { wp_send_json_error('Forbidden'); return; }

    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';
    $ip = sitetop_get_real_ip();

    // Validate Origin header (server-trusted, browser enforces for cross-origin POST)
    $http_origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? esc_url_raw( $_SERVER['HTTP_ORIGIN'] ) : '';
    $client_url = esc_url_raw( $_POST['current_url'] ?? '' );
    $client_referer = esc_url_raw( $_POST['referer'] ?? '' );

    $origin_host = $http_origin ? parse_url( $http_origin, PHP_URL_HOST ) : '';
    $client_host = parse_url( $client_url, PHP_URL_HOST );
    $origin_host = $origin_host ? preg_replace( '/^www\./', '', strtolower( $origin_host ) ) : '';
    $client_host = $client_host ? preg_replace( '/^www\./', '', strtolower( $client_host ) ) : '';

    $result = array(
        'session_valid' => false, 'url_valid' => false, 'session_id' => '',
        'countdown' => (int) sitetop_get_option( 'widget_default_countdown', 30 ),
        'hide_code_widget' => false,
    );

    /* Bốn nhánh dưới đây đều trả session_valid = false, nhưng vì LÝ DO KHÁC NHAU.
       Trước đây widget chỉ thấy "không khớp phiên" nên báo chung một câu "Truy cập sai
       URL, ra xem lại ảnh" — đổ oan cho user ở 3/4 trường hợp: họ dán ĐÚNG URL trong
       hướng dẫn mà vẫn bị bảo là sai. Gắn mã lý do để widget nói đúng việc phải làm. */

    // Origin must match client_url host (prevents curl forgery)
    if ( empty( $origin_host ) || empty( $client_host ) || $origin_host !== $client_host ) {
        $result['reason'] = 'origin';
        wp_send_json_success( $result ); return;
    }
    $current_domain = $client_host;

    // IPv6 prefix
    $ip_pattern = $ip;
    if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
        $parts = explode( ':', $ip );
        if ( count( $parts ) >= 4 ) $ip_pattern = $parts[0] . ':' . $parts[1] . ':' . $parts[2] . ':' . $parts[3] . ':%';
    }

    // Find recent visit matching IP — no campaign status filter.
    // Visit already exists and user should be able to complete it regardless of
    // campaign status changes. verify_and_pay() handles payment logic.
    /* Lấy VÀI lượt đang chờ gần nhất chứ không chỉ 1.
       Bản cũ LIMIT 1 = luôn lấy lượt mới nhất. Một IP có thể đang giữ nhiều lượt chưa
       xong (mở vài shortlink liên tiếp — chính là cách anh test). Nếu lượt mới nhất
       thuộc camp có URL đích KHÁC, nó chiếm chỗ và bị loại ở bước so URL → báo "sai
       URL" trong khi lượt đúng vẫn đang chờ ngay bên dưới. Camp keyword ít lộ vì user
       tới bằng kết quả Google; camp direct dán URL bằng tay nên dính thẳng.

       Vẫn duyệt MỚI NHẤT TRƯỚC: lượt mới nhất mà hợp URL thì được chọn y như trước,
       nên luồng đang chạy đúng không đổi hành vi. Không nới lỏng kiểm tra nào — mọi
       ứng viên vẫn phải qua chốt bàn giao và so URL ở dưới. */
    $candidates = $wpdb->get_results( $wpdb->prepare(
        "SELECT v.*, c.target_url, c.destination_urls, c.traffic_type, c.campaign_type, c.countdown_seconds, c.onsite_time, c.fixed_code, c.keyword, c.step2_image_url, c.step2_target_url
         FROM {$p}shortlink_visits v
         INNER JOIN {$p}keyword_campaigns c ON v.campaign_id = c.id
         WHERE v.ip_address LIKE %s
         AND v.reward_paid = 0 AND v.step != 'verified'
         AND v.created_at > DATE_SUB(%s, INTERVAL 2 HOUR)
         ORDER BY v.created_at DESC LIMIT 5",
        $ip_pattern, sitetop_current_time()
    ));

    /* Cookie sitetop_sid gửi kèm được vì widget gọi bằng withCredentials sang chính
       sitetop.net (SameSite=None). Đưa lượt khớp cookie VÀO danh sách ứng viên thay vì
       chỉ dùng khi danh sách rỗng: IP đổi giữa trang nhiệm vụ và trang đích (4G nhảy
       IPv4/IPv6) mà IP mới lại đang có lượt khác, thì lượt đúng bị chiếm chỗ y như cũ.
       Xếp CUỐI để thứ tự ưu tiên theo IP giữ nguyên — thuần bổ sung, không đổi hành vi
       của trường hợp đang chạy đúng. */
    $candidates = (array) $candidates;

    /* ƯU TIÊN PHIÊN MÀ WIDGET ĐANG LÀM (sửa 03/09/2026).
       Trước đây hàm này KHÔNG hề đọc session_id widget gửi lên — chọn lượt thuần
       theo IP, lấy lượt mới nhất khớp URL. Một IP đang giữ nhiều lượt dở (user test
       đi test lại, hoặc nhiều tab) là chọn nhầm lượt của lần trước: lượt đó đã quá
       giờ nên bị coi là "xong bước 1", server bật step2_return và đẩy user vào nhánh
       chờ 15 giây giữa lúc đang đếm dở.

       Widget biết chính xác nó đang làm phiên nào, nên đưa lượt đó lên ĐẦU danh sách.
       Không nới lỏng gì: lượt vẫn phải qua đúng mọi chốt bên dưới như mọi ứng viên
       khác, chỉ là thứ tự ưu tiên đúng hơn. */
    $post_sid = sanitize_text_field( $_POST['session_id'] ?? '' );
    if ( $post_sid !== '' && preg_match( '/^[A-Za-z0-9]{8,32}$/', $post_sid ) ) {
        $seen_sid = wp_list_pluck( $candidates, 'session_id' );
        $idx = array_search( $post_sid, (array) $seen_sid, true );
        if ( $idx !== false ) {
            $uu = $candidates[ $idx ];
            unset( $candidates[ $idx ] );
            array_unshift( $candidates, $uu );
            $candidates = array_values( $candidates );
        } else {
            $by_post = $wpdb->get_row( $wpdb->prepare(
                "SELECT v.*, c.target_url, c.destination_urls, c.traffic_type, c.campaign_type, c.countdown_seconds, c.onsite_time, c.fixed_code, c.keyword, c.step2_image
                 FROM {$p}shortlink_visits v
                 INNER JOIN {$p}keyword_campaigns c ON v.campaign_id = c.id
                 WHERE v.session_id = %s
                   AND v.reward_paid = 0 AND v.step != 'verified'
                   AND v.created_at > DATE_SUB(%s, INTERVAL 2 HOUR)
                 LIMIT 1",
                $post_sid, sitetop_current_time()
            ) );
            if ( $by_post ) array_unshift( $candidates, $by_post );
        }
    }

    if ( ! empty( $_COOKIE['sitetop_sid'] ) ) {
        $cookie_sid = sanitize_text_field( $_COOKIE['sitetop_sid'] );
        $seen = wp_list_pluck( $candidates, 'session_id' );
        if ( ! in_array( $cookie_sid, (array) $seen, true ) ) {
            $by_cookie = $wpdb->get_row( $wpdb->prepare(
                "SELECT v.*, c.target_url, c.destination_urls, c.traffic_type, c.campaign_type, c.countdown_seconds, c.onsite_time, c.fixed_code, c.keyword, c.step2_image_url, c.step2_target_url
                 FROM {$p}shortlink_visits v
                 INNER JOIN {$p}keyword_campaigns c ON v.campaign_id = c.id
                 WHERE v.session_id = %s
                 AND v.reward_paid = 0 AND v.step != 'verified'
                 AND v.created_at > DATE_SUB(%s, INTERVAL 2 HOUR)
                 LIMIT 1",
                $cookie_sid, sitetop_current_time()
            ));
            if ( $by_cookie ) $candidates[] = $by_cookie;
        }
    }

    $visit = null;
    foreach ( $candidates as $cand ) {
        if ( sitetop_campaign_allows_url( $cand, $client_url ) ) { $visit = $cand; break; }
    }

    /* BƯỚC 2 ĐANG DỞ — không phải "sai URL".
       Camp 2 bước BẮT BUỘC user rời trang đích sang một trang khác cùng site. Trang đó
       đương nhiên không nằm trong danh sách URL đích, nên so khớp chặt sẽ kêu "sai URL"
       ngay giữa lúc user đang làm đúng.

       Bình thường widget tự nhận ra bằng cờ trong localStorage nên không gọi tới đây;
       nhưng cờ đó phụ thuộc việc bắt được cú click nên thỉnh thoảng trượt — đúng cái
       "chập chờn" đang gặp. Server tự nhận ra thì hết phụ thuộc.

       KHÔNG nới lỏng bước 1: chỉ nhận khi lượt đó ĐÃ có url_matched = 1, tức từng đứng
       ĐÚNG URL đích qua một lần verify hợp lệ (cờ này chỉ trình duyệt thật vượt được
       kiểm tra Origin mới ghi được). Và chỉ chấp nhận trang CÙNG TÊN MIỀN với URL đích. */
    /* MỞ RỘNG 03/09/2026 — GIỮ NHIỆM VỤ KHI USER ĐI TRONG CÙNG SITE.
       Trước đây ngoại lệ này chỉ dành cho camp 2 bước. Camp 1 bước / direct /
       social mà user lỡ bấm một link nội bộ là rơi thẳng vào "sai URL", mất
       phiên, phải mò về đúng URL cũ mới chạy tiếp — dù họ đã đứng đủ 55/70 giây.
       Giờ áp cho MỌI loại camp.

       CỔNG VÀO KHÔNG NỚI MỘT LY: vẫn bắt buộc user đáp ĐÚNG URL đích đã khai
       trong camp, vì chỉ lần verify hợp lệ tại đúng URL đó mới ghi được cờ
       url_matched = 1 (cờ này chỉ trình duyệt thật vượt được kiểm tra Origin
       mới đặt được). Không có cờ đó thì không có ngoại lệ nào cả.
       Và trang đang đứng vẫn phải CÙNG TÊN MIỀN với URL đích — nhảy sang
       domain khác vẫn chặn y như cũ. */
    $onsite_continue = false;   // đang đi trong site, vẫn tính là làm nhiệm vụ
    $step2_continue  = false;   // RIÊNG camp 2 bước — điều khiển nhánh 15 giây của widget
    $step2_cheo      = false;   // bước 2 chéo tên miền (Web A → Web B), xem sitetop_buoc2_cheo_web()
    if ( ! $visit ) {
        $cur_host = sitetop_host_of( $client_url );
        foreach ( $candidates as $cand ) {
            if ( empty( $cand->url_matched ) ) continue;
            foreach ( sitetop_campaign_destinations( $cand ) as $d ) {
                if ( $cur_host !== '' && sitetop_host_of( $d ) === $cur_host ) {
                    $visit = $cand;
                    $onsite_continue = true;
                    /* Chỉ camp 2 bước mới bật cờ này. Bật cho camp 1 bước là đẩy
                       user sang nhánh "quay lại bước 2" (chờ 15 giây rồi lấy mã),
                       sai hẳn luồng.

                       VÀ PHẢI ĐÃ ĐỦ GIỜ BƯỚC 1 (sửa 03/09/2026). Thiếu điều kiện này
                       thì user camp 2 bước lỡ bấm link nội bộ GIỮA CHỪNG cũng bị đẩy
                       vào nhánh 15 giây — trong khi đồng hồ chưa chạy hết và ảnh yêu
                       cầu chưa hề hiện. Bước 2 chỉ bắt đầu SAU khi bước 1 xong. */
                    $_ons  = (int) ( $cand->onsite_time ?? 70 );
                    $_req  = max( $_ons - 5, 10 );
                    $_troi = strtotime( sitetop_current_time() ) - strtotime( $cand->created_at );
                    $step2_continue = ( ( $cand->traffic_type ?? '' ) === '2step' ) && ( $_troi >= $_req );
                    break 2;
                }
            }
        }
    }

    // Không lượt nào hợp URL → giữ lượt mới nhất để phần dưới báo lỗi đúng như cũ.
    if ( ! $visit && ! empty( $candidates ) ) $visit = $candidates[0];

    // Không tìm được lượt nào: IP đổi VÀ trình duyệt chặn cookie bên thứ ba (Chrome
    // đang siết dần) → không còn cách nào nhận ra người dùng. Không phải lỗi thao tác.
    if ( ! $visit ) { $result['reason'] = 'no_visit'; wp_send_json_success( $result ); return; }

    /* ĐÂY LÀ DÒNG DẤU VẾT QUAN TRỌNG NHẤT — và trước 20/09/2026 nó chưa bao giờ được ghi.
       Cổng này là nơi DUY NHẤT cấp cờ url_matched. Widget thật (và cả công cụ bypass) gọi
       lần đầu KHÔNG kèm session_id — máy chủ tự dò lượt theo IP — nên dòng ghi ở đầu hàm
       luôn trượt vì không có khoá để gắn vào lượt nào. Ghi ở đây, sau khi đã dò ra lượt,
       mới thấy được cổng quyết định nhận Sec-Fetch gì.
       sid_gui: client có tự gửi session_id hay để máy chủ dò — cũng là một nét nhận dạng. */
    sitetop_ghi_vet( $visit->session_id, 'xacminh',
        'sid_gui=' . ( ! empty( $_POST['session_id'] ) ? 'co' : 'khong' ) );
    // Widget thật không bao giờ tự gửi session_id ở cổng này (11/12/2026) — xem sitetop_widget_gia_dau_hieu().
    if ( ! empty( $_POST['session_id'] ) && sitetop_widget_gia_bat() ) {
        sitetop_widget_gia_chot( $visit->session_id, 'xacminh_sid' );
        $result['reason'] = 'nguon_gia';
        wp_send_json_success( $result ); return;
    }
    // Widget chạy trên example.com = công cụ (09/12) — không cấp cờ url_matched.
    if ( sitetop_host_gia_xu_ly( $visit->session_id, 'xacminh' ) ) {
        $result['reason'] = 'nguon_gia';
        wp_send_json_success( $result ); return;
    }

    // Nguồn gọi giả: chặn ở ĐÂY là công cụ không lấy được cờ url_matched, tức không có mã.
    if ( sitetop_nguon_gia_xu_ly( $visit->session_id, 'xacminh' ) === 'chan' ) {
        $result['reason'] = 'nguon_gia';
        wp_send_json_success( $result ); return;
    }
    // Phiên đã bị gắn dấu 'chac' từ trước (vd bàn giao kiểu mở trang, 28/11) → không cấp cờ url_matched.
    if ( sitetop_nguon_gia_da_danh_dau( $visit->session_id ) ) {
        sitetop_ghi_vet( $visit->session_id, 'chan_nguongia_cu', 'xacminh' );
        $result['reason'] = 'nguon_gia';
        wp_send_json_success( $result ); return;
    }
    // Referer lệch Origin: chặn ở ĐÂY thì bot không lấy được cờ url_matched, tức không có mã.
    if ( sitetop_ref_lech_xu_ly( $visit->session_id, 'xacminh' ) === 'chan' ) {
        $result['reason'] = 'nguon_gia';
        wp_send_json_success( $result ); return;
    }

    /* NHẬN DIỆN BƯỚC 2 — PHẢI TÍNH Ở ĐÂY, KHÔNG ĐƯỢC DỰA VÀO KHỐI $onsite_continue.

       Khối trên chỉ chạy trong nhánh `if ( ! $visit )`, tức khi vòng dò ứng viên TRƯỢT.
       Ngày xưa vòng dò so host+path nên user đứng ở trang bước 2 (cùng site, khác đường
       dẫn) thì trượt → khối chạy → bật cờ. Từ 08/09/2026 vòng dò so theo TÊN MIỀN nên nó
       KHỚP LUÔN ở trang bước 2 → khối không bao giờ chạy → step2_return kẹt ở false và
       user camp 2 bước bị treo mỗi khi cờ localStorage của widget trượt (chính là cái cờ
       mà chốt máy chủ này sinh ra để đỡ cho).
       ĐÂY LÀ LỖI ĐÃ MẮC THẬT khi nới bên sitetop.one — đừng bỏ khối này khi refactor.

       Dùng sitetop_url_key() (so CHẶT host+path) chứ KHÔNG dùng
       sitetop_campaign_allows_url() đã nới: câu hỏi ở đây là "user đã RỜI trang đích
       sang trang khác chưa", mà cổng tên miền thì trang nào cùng site cũng trả true. */
    if ( ! $step2_continue && ( $visit->traffic_type ?? '' ) === '2step' && ! empty( $visit->url_matched ) ) {
        $_cur_key = sitetop_url_key( $client_url );
        $_o_dich  = false;
        foreach ( sitetop_campaign_destinations( $visit ) as $_d ) {
            if ( sitetop_url_key( $_d ) === $_cur_key ) { $_o_dich = true; break; }
        }
        if ( ! $_o_dich && sitetop_host_of( $client_url ) === sitetop_host_of( $visit->target_url ?? '' ) ) {
            // Bước 2 chỉ bắt đầu SAU khi bước 1 xong — giữ nguyên điều kiện đủ giờ của
            // bản cũ, nếu không user bấm nhầm link nội bộ giữa chừng sẽ bị đẩy vào
            // nhánh 15 giây trong khi đồng hồ chưa chạy hết.
            $_ons2  = (int) ( $visit->onsite_time ?? 70 );
            $_req2  = max( $_ons2 - 5, 10 );
            $_troi2 = strtotime( sitetop_current_time() ) - strtotime( $visit->created_at );
            $step2_continue = ( $_troi2 >= $_req2 );
        }
    }

    /* 02/12/2026: máy chủ ĐÃ xác nhận xong bước 1 cho phiên này (dấu sitetop_b1xong_, đặt ở start_timer bước 2)
       → mọi trang CÙNG tên miền đích đều là bước 2, kể cả lần tải thứ hai trở đi và trang đích ban đầu. */
    if ( ! $step2_continue && ( $visit->traffic_type ?? '' ) === '2step' && ! empty( $visit->url_matched )
         && get_transient( 'sitetop_b1xong_' . $visit->session_id )
         && sitetop_host_of( $client_url ) === sitetop_host_of( $visit->target_url ?? '' ) ) {
        $step2_continue = true;
    }

    /* BƯỚC 2 CHÉO TÊN MIỀN (.one 18/09/2026, sang .net cùng ngày) — Web A đủ 70s rồi
       bấm sang Web B. Khối trên chỉ nhận bước 2 khi CÙNG tên miền với URL đích đầu
       tiên, nên sang Web B nó không nhận ra → widget tưởng lượt mới → chạy lại 70s.
       Khối này bù đúng ca đó. Chỉ chạy khi khối trên CHƯA nhận ra bước 2, nên mọi
       luồng cũ đi qua y nguyên. Sáu điều kiện nằm trong sitetop_buoc2_cheo_web().
       created_at đọc ở đây là bản CHƯA bị khối "rời website" phía dưới đụng tới.
       function_exists: hàm nằm ở functions.php, file này ở includes/. Lúc deploy hai
       file không đổi cùng một khắc (git ghi lần lượt, OPcache kiểm lại từng file) —
       nếu file này mới mà functions.php còn bản cũ thì bỏ qua (chạy luồng cũ) thay vì
       lỗi fatal giữa lúc site đông. sitetop_camp_co_web_b(): chỉ camp có Web B mới
       tốn một lần đọc transient. */
    if ( ! $step2_continue && function_exists( 'sitetop_buoc2_cheo_web' ) && sitetop_camp_co_web_b( $visit ) ) {
        $_troi_c = strtotime( sitetop_current_time() ) - strtotime( $visit->created_at );
        $_s1host = get_transient( 'sitetop_s1host_' . $visit->session_id );
        if ( sitetop_buoc2_cheo_web( $visit, $client_url, $_s1host, $_troi_c ) ) {
            $step2_continue = true;
            $step2_cheo     = true;
        }
    }

    /* ── CHỐT BÀN GIAO ────────────────────────────────────────────────────────
       Tìm được visit mới chỉ chứng minh "IP này có mở shortlink trong 2 giờ",
       KHÔNG chứng minh lượt xem trang này đến từ nhiệm vụ. Bắt buộc phải có bàn
       giao (user bấm Copy URL đích trên trang nhiệm vụ) thì mới gắn phiên.
       Ai vào thẳng trang đích mà không qua nhiệm vụ sẽ rơi vào đây → widget báo
       "Vui lòng truy cập qua link nhiệm vụ để lấy mã!" và KHÔNG chạy đếm ngược.
       Gia hạn TTL mỗi lần verify để user điều hướng trong trang đích không bị đứt.
       Visit tạo TRƯỚC khi chốt này lên (mốc sitetop_handoff_gate_since) được
       miễn — không cắt ngang người đang làm dở lúc deploy, họ vẫn nhận thưởng. */
    $gate_since = (int) get_option( 'sitetop_handoff_gate_since', 0 );
    if ( $gate_since && strtotime( $visit->created_at ) > $gate_since ) {
        $granted = get_transient( 'sitetop_handoff_' . $visit->session_id );

        /* NỚI THEO THỜI GIAN — 09/09/2026.
           Dấu bàn giao có thể mất vì lý do của CHÍNH MÌNH chứ không phải user gian: rổ hạn
           mức cạn (trang nhiệm vụ tự gọi check_code_ready 30 lượt/phút + heartbeat 12
           lượt/phút, vượt trần 30 của rổ chung — đã tách rổ ở lần sửa này), sendBeacon rớt,
           mạng chập. Khi đó user làm ĐÚNG vẫn bị báo "vào thẳng trang đích".

           Chốt gốc dựng lên để chặn người MỞ SHORTLINK RỒI BỎ ĐÓ, lát sau tự vào web đích.
           Kịch bản đó cần một khoảng cách thời gian. Còn lượt vừa mở link nhiệm vụ vài chục
           giây trước thì chính là cú bấm sang trang đích — hai cảnh báo thật đo được là 7
           giây và 25 giây.

           Nên chỉ nới trong cửa sổ NGẮN, và không hở: user vẫn phải ở lại trang đích đủ
           thời lượng onsite mới được cấp mã, chốt đó nằm chỗ khác và không đụng tới.
           Tắt bằng option handoff_noi_giay = 0. */
        if ( ! $granted ) {
            /* NỚI 1 — ĐANG ĐỨNG ĐÚNG URL ĐÍCH CỦA CHIẾN DỊCH.
               Chủ site chốt 09/09/2026: chặn sai domain thì giữ nguyên vì nó chuẩn, nhưng
               khi URL đích và URL user vào KHỚP NHAU thì nới cho hoàn thành, đừng báo lỗi.
               Có lý: khớp URL mới là bằng chứng user đang làm nhiệm vụ thật; dấu bàn giao
               chỉ nói HỌ TỚI BẰNG ĐƯỜNG NÀO, mà cái đó mất được vì lỗi phía mình (rổ hạn
               mức cạn, sendBeacon rớt, mạng chập).
               Dùng lại ĐÚNG sitetop_campaign_allows_url() mà nhánh wrong_url dùng, không
               viết lại phép so — hai chỗ lệch nhau là sinh lỗi khó tìm.
               KHÔNG hở: các chốt thật vẫn nguyên — sai URL vẫn chặn ở nhánh wrong_url ngay
               dưới, vẫn phải ở đủ thời lượng onsite mới được cấp mã, vẫn phải giải captcha.
               Tắt bằng option handoff_noi_url = 0. */
            if ( (int) sitetop_get_option( 'handoff_noi_url', 1 )
                 && function_exists( 'sitetop_campaign_allows_url' )
                 && sitetop_campaign_allows_url( $visit, $client_url ) ) {
                /* PHẢI là MỐC THỜI GIAN, không được là chuỗi. Ngay dưới đây có phép kiểm
                   time() - (int) $granted > SITETOP_HANDOFF_TTL; gán chuỗi thì (int) ra 0,
                   nên phiên vừa được nới lại bị chặn ngay với lý do "Quá hạn bàn giao".
                   Chính tôi gây lỗi này lúc 13:42 ngày 09/09/2026 và chủ site bắt được. */
                $granted = time();
                set_transient( 'sitetop_handoff_noi_' . $visit->session_id, 'url', 2 * HOUR_IN_SECONDS );
            }
        }

        if ( ! $granted ) {
            /* NỚI 2 — lưới dự phòng cho ca tên miền chưa kịp khớp (vd widget báo URL rỗng,
               hoặc đang ở trang trung gian trước khi tới đích).
               300 giây chứ không phải 90 (chỉnh 09/09/2026): đo 348 lượt hoàn thành trong
               ngày, thời gian từ lúc mở link nhiệm vụ tới lúc xong có trung vị 93 giây với
               camp 1 bước và 109 giây với camp 2 bước, p99 lần lượt 249 và 166 giây. Để 90
               là cắt ngay dưới trung vị của cả hai loại. 300 phủ trọn p99 mà vẫn nằm gọn
               trong hạn phiên 10 phút nên không thành nới vô hạn. */
            $_noi_giay = (int) sitetop_get_option( 'handoff_noi_giay', 300 );
            $_tuoi_bg  = strtotime( sitetop_current_time() ) - strtotime( $visit->created_at );
            if ( $_noi_giay > 0 && $_tuoi_bg >= 0 && $_tuoi_bg <= $_noi_giay ) {
                $granted = time();
                set_transient( 'sitetop_handoff_noi_' . $visit->session_id, $_tuoi_bg, 2 * HOUR_IN_SECONDS );
            }
        }

        if ( ! $granted ) {
            // Vào thẳng trang đích mà không đi qua trang nhiệm vụ.
            $result['reason'] = 'no_handoff';
            sitetop_ghi_vet( $visit->session_id, 'xacminh_tuchoi', 'ly_do=no_handoff' );
            /* CHỈ báo Telegram khi lượt còn MỚI. Truy vấn ứng viên quét ngược 2 GIỜ,
               còn dấu bàn giao chỉ sống 15 PHÚT — nên từ phút thứ 15 tới giờ thứ 2, bất
               kỳ ai từng mở link nhiệm vụ rồi bỏ dở mà sau đó vào lại web khách một cách
               bình thường đều rơi vào nhánh này. Chặn thì đúng (không được chạy đồng hồ
               cho lượt vào thẳng), nhưng báo động thì sai: chẳng có ai đang kẹt cả.
               Ngoài cửa sổ bàn giao thì im lặng; trong cửa sổ mới là bất thường thật —
               vừa mở link nhiệm vụ xong mà không có dấu bàn giao. */
            $_tuoi = strtotime( sitetop_current_time() ) - strtotime( $visit->created_at );
            if ( $_tuoi <= SITETOP_HANDOFF_TTL ) {
                sitetop_alert_task_blocked( 'no_handoff', $visit, $client_url );
            }
            wp_send_json_success( $result ); return;
        }

        /* CỬA SỔ BÀN GIAO KHÔNG ĐƯỢC TRƯỢT VÔ HẠN.
           Bản cũ ghi đè mốc bằng time() ở MỖI lần verify thành công, mà verify chạy ngay
           khi mở trang đích. Nên chỉ cần mở shortlink MỘT lần rồi bỏ dở, sau đó vào thẳng
           trang đích (không qua shortlink nữa) là cửa sổ tự đẩy thêm 15 phút mỗi lần —
           giữ mở vô thời hạn, bấm nút lúc nào đồng hồ cũng chạy.

           Giờ giữ NGUYÊN mốc được cấp và chặn cứng theo mốc đó. Vẫn set_transient lại để
           bản ghi không hết hạn giữa chừng khi user điều hướng trong trang đích, nhưng ghi
           lại ĐÚNG mốc cũ chứ không phải thời điểm hiện tại.
           Chỉ nhịp tim của TRANG NHIỆM VỤ mới được cấp mốc mới — đó mới là bằng chứng
           user đang thật sự đứng ở vạch xuất phát. */
        if ( time() - (int) $granted > SITETOP_HANDOFF_TTL ) {
            $result['reason'] = 'handoff_expired';
            sitetop_ghi_vet( $visit->session_id, 'xacminh_tuchoi', 'ly_do=handoff_expired' );
            sitetop_alert_task_blocked( 'handoff_expired', $visit, $client_url );
            wp_send_json_success( $result ); return;
        }
        set_transient( 'sitetop_handoff_' . $visit->session_id, (int) $granted, SITETOP_HANDOFF_TTL );
    }

    // Camp có thể có NHIỀU URL đích ở nhiều domain khác nhau. Hợp lệ khi URL hiện tại
    // TRÙNG một trong các URL đã thêm — so cả domain lẫn đường dẫn, nên vào trang khác
    // cùng domain vẫn báo lỗi như cũ.
    if ( ! $onsite_continue && ! sitetop_campaign_allows_url( $visit, $client_url ) ) {
        // ĐÚNG nghĩa "sai URL": có phiên, có bàn giao, nhưng đang đứng ở URL khác.
        $result['reason']      = 'wrong_url';
        sitetop_ghi_vet( $visit->session_id, 'xacminh_tuchoi', 'ly_do=wrong_url' );
        $result['want_url']    = (string) ( $visit->target_url ?? '' );
        // Danh sách THẬT dùng để so khớp. target_url chỉ là URL đầu tiên của danh sách
        // này; nếu hai thứ lệch nhau thì lỗi nằm ở dữ liệu camp chứ không phải ở user.
        $result['want_list']   = sitetop_campaign_destinations( $visit );
        $result['camp_id']     = (int) ( $visit->campaign_id ?? 0 );
        $result['current_url'] = $client_url;

        /* KHÔNG BÁO ĐỘNG KHI USER ĐANG ĐỨNG Ở CHÍNH GOOGLE.
           Với camp keyword, tìm trên Google là BƯỚC BẮT BUỘC giữa đường — và Google hay
           chen trang đăng nhập accounts.google.com vào giữa (nhất là trên di động). Lúc đó
           widget báo current_url = accounts.google.com, nhánh này thấy "khác web đích" nên
           bắn tin "Đang đứng ở website khác".

           Chặn thì VẪN ĐÚNG, vì user chưa tới đích thật nên không được chạy đồng hồ. Nhưng
           BÁO ĐỘNG thì sai hẳn: chẳng ai làm sai cả, đó là đường đi bình thường, mà chủ
           site thì ngập tin — hai ca đo được 12/09/2026 đều có tham số continue= chứa đúng
           từ khoá của nhiệm vụ ("hit club juhibasu.in", "tt genesis ttgenesis.io.vn"),
           tức user đang làm đúng bài.

           Cùng tinh thần với nhánh no_handoff ngay trên: ngoài cửa sổ đáng ngờ thì im lặng,
           chỉ kêu khi thật sự bất thường. */
        $_host_hien = function_exists( 'sitetop_host_of' ) ? sitetop_host_of( $client_url ) : '';
        $_dang_o_google = $_host_hien && function_exists( 'sitetop_is_google_referer' )
            && sitetop_is_google_referer( $_host_hien );
        if ( ! $_dang_o_google ) {
            sitetop_alert_task_blocked( 'wrong_url', $visit, $client_url );
        }
        wp_send_json_success( $result ); return;
    }

    // Giữ 2 biến này cho phần dưới (trả về cho widget + ghi cờ url_matched).
    $url_path_matched = true;
    $target_path  = sitetop_normalize_dest_path( $visit, $current_domain );
    $current_path = rtrim( parse_url( $client_url, PHP_URL_PATH ) ?: '/', '/' );

    // Keyword campaign: check Google referrer from document.referrer (POST)
    // Dùng campaign_type (cột chuyên dụng) thay vì heuristic !empty(keyword) —
    // traffic_direct cũng có thể có field keyword được lưu, sẽ bị block sai.
    $campaign_type = $visit->campaign_type ?? 'keyword_search';
    $is_keyword = ( $campaign_type === 'keyword_search' );
    $is_nocode = ( $visit->traffic_type === 'nocode' );
    $google_required = ( $is_keyword && ! $is_nocode );
    $google_verified = true;
    $referer_from_google = false;
    // Khởi tạo ngoài khối if: dòng debug bên dưới đọc $referer_host kể cả khi
    // $google_required = false (camp traffic_direct) → tránh PHP warning.
    $referer_host = '';

    if ( $google_required ) {
        /* Lấy host từ chuỗi referer GỐC, không dùng $client_referer.
           $client_referer đi qua esc_url_raw(), mà hàm đó chỉ cho qua các giao thức
           trong wp_allowed_protocols() — không có 'android-app'. Tìm từ khoá ở thanh
           Chrome/Google trên Android cho referer dạng
               android-app://com.google.android.googlequicksearchbox
           nên esc_url_raw() trả về RỖNG → chốt tưởng không có referer và chặn user,
           dù họ vừa tìm đúng từ khoá trên Google xong. */
        $raw_ref = trim( (string) wp_unslash( $_POST['referer'] ?? '' ) );
        $referer_host = '';
        if ( preg_match( '#^[a-z][a-z0-9+.\-]*://([^/?\#]+)#i', $raw_ref, $_rm ) ) {
            $referer_host = strtolower( sanitize_text_field( $_rm[1] ) );
        }
        // CHỈ nhận Google (google.com / google.com.vn) và thanh tìm kiếm Chrome trên
        // Android — xem sitetop_is_google_referer().
        $referer_from_google = $referer_host ? sitetop_is_google_referer( $referer_host ) : false;
        $db_already_verified = ( (int) $visit->from_google === 1 );

        /* Chỉ hai đường vào được công nhận:
           (1) Referer đúng google.com — tìm từ khoá thẳng trên Google Chrome.
           (2) DB đã có from_google=1 — lượt này ĐÃ qua (1) ở lần verify trước. Cần giữ
               để user điều hướng trong trang đích và làm bước 2 không bị đứt giữa chừng;
               nó không mở thêm đường vào nào vì cờ đó chỉ (1) mới tạo được.

           BỎ nhánh "referer rỗng thì cho qua" (chủ site chốt 15/08/2026: ngoài google.com
           ra không nhận). Nhánh đó vốn để đỡ cho trình duyệt xoá referer — Safari iOS mặc
           định, Brave, chế độ riêng tư — nhưng đồng thời là một đường vào không cần qua
           Google. Siết lại đồng nghĩa nhóm trình duyệt đó không làm được camp từ khoá. */
        $google_verified = $referer_from_google || $db_already_verified;

        // (4) CHẶN F5: tải lại trang KHÔNG BAO GIỜ là một lượt đến mới từ Google.
        // Kịch bản bị lợi dụng: shortlink 1 và 2 cùng đích A.com. User làm xong nhiệm vụ 1,
        // đang đứng trên A.com, mở tiếp shortlink 2 rồi chỉ F5 lại A.com là lấy được mã —
        // không phải search Google lần nữa. Xét referer không bắt được vì trình duyệt GIỮ
        // NGUYÊN document.referrer qua lần tải lại, nên referer vẫn là Google.
        // Lượt nào CHƯA có from_google trong DB thì reload/back không được phép tạo cờ đó.
        // Lượt đã có rồi thì miễn — user điều hướng nội bộ hoặc F5 giữa chừng vẫn chạy tiếp.
        $nav_type = sanitize_text_field( $_POST['nav_type'] ?? '' );
        if ( ! $db_already_verified && in_array( $nav_type, array( 'reload', 'back_forward' ), true ) ) {
            $google_verified = false;
        }

        /* (5) VÀO WEB QUÁ NHANH (24/10/2026). Tool "hỗ trợ sitetop" giữ sẵn bảng
           từ khoá → tên miền, đọc từ khoá trên trang nhiệm vụ rồi tự mở web đích qua
           Google — referer vẫn là Google nên (1) không bắt được. Người thật phải gõ
           Google, đọc kết quả, tìm đúng web: đo 3 ngày tới 23/10 trên .net, trung vị user
           chỉ 1% lượt dưới 12 giây, còn tài khoản dùng tool 15–61%. Mốc tính từ lần tải
           trang nhiệm vụ GẦN NHẤT (sitetop_ajax_task_handoff). Bị chặn thì user quay lại
           Google bấm kết quả lần nữa là qua (đã đủ giây); tải lại trang đích thì (4) chặn.
           Option sitetop_vao_toi_thieu_giay: 0 = tắt. */
        if ( ! $db_already_verified && $google_verified ) {
            $_toi_thieu = (int) get_option( 'sitetop_vao_toi_thieu_giay', 12 );
            $_hoff      = (int) get_transient( 'sitetop_handoff_' . $visit->session_id );
            if ( $_toi_thieu > 0 && $_hoff > 0 && ( time() - $_hoff ) < $_toi_thieu ) {
                $google_verified     = false;
                $result['qua_nhanh'] = true;
                sitetop_ghi_vet( $visit->session_id, 'xacminh_tuchoi',
                    'ly_do=qua_nhanh giay=' . ( time() - $_hoff ) . '/' . $_toi_thieu );
            }
        }
    }

    /* RỜI HẲN WEBSITE RỒI QUAY LẠI → ĐẾM LẠI TỪ ĐẦU.
       Widget gửi nhịp hiện diện 10 giây một lần suốt lúc trang đích còn mở.
       Vắng quá ngưỡng nghĩa là tab đã đóng hoặc user đã sang site khác — không
       thể tính những giây user đi vắng vào thời gian xem trang, vì đó chính là
       thứ khách hàng bỏ tiền mua.

       Chuyển URL NỘI BỘ chỉ đứt vài giây lúc tải trang nên không chạm ngưỡng —
       luồng vừa mở ở bản trước giữ nguyên.

       KHÔNG đụng lượt đã lấy được mã (code_shown_at khác rỗng) hay đã trả
       thưởng: công đã xong rồi, thu lại là oan. */
    /* $step2_cheo: sang Web B là RỜI Web A theo đúng hướng dẫn, không phải bỏ đi.
       Ngưỡng rời trang chỉ 10 giây (SITETOP_AWAY_GAP) mà web B kiểu game/app thường
       nặng, tải quá 10 giây là khối này đặt lại created_at. Bước 1 thì ĐÃ xong và đã
       kiểm (sitetop_buoc2_cheo_web đòi đủ giờ), nên không có gì để đếm lại.
       Không mở đường gian: quá 15 phút thì chốt bàn giao phía trên đã chặn trước. */
    if ( ! $step2_cheo && empty( $visit->code_shown_at ) && empty( $visit->reward_paid ) ) {
        $seen  = get_transient( 'sitetop_seen_' . $visit->session_id );
        $_ons0 = (int) ( $visit->onsite_time ?? 70 );
        $_req0 = max( $_ons0 - 5, 10 );
        $_tr0  = strtotime( sitetop_current_time() ) - strtotime( $visit->created_at );

        /* HAI ĐƯỜNG NHẬN RA "ĐÃ RỜI HẲN WEBSITE":
           (1) Có nhịp nhưng đã cũ quá ngưỡng — đường chính.
           (2) KHÔNG có nhịp nào mà giờ đã trôi quá xa mốc cần — đường dự phòng.

           Cần (2) vì (1) phụ thuộc hoàn toàn vào nhịp tới được máy chủ. Nhịp hụt
           một lần là chốt câm: created_at giữ nguyên, user quay lại sau vài phút
           là elapsed đã vượt ngưỡng, đồng hồ về 0 tức thì — camp 2 bước bung thẳng
           ảnh bước 2, camp 1 bước cấp mã luôn, đều không phải ngồi xem giây nào.

           Nhịp CÒN MỚI thì KHÔNG reset dù elapsed lớn: đó là user đang ngồi đó mà
           đồng hồ tạm dừng vì ẩn tab hoặc bất động — phạt họ là oan. */
        /* BA ĐƯỜNG NHẬN RA "ĐÃ RỜI TRANG", theo thứ tự tin cậy giảm dần:
           (1) Trình duyệt tự báo lúc đóng tab / chuyển đi, kèm mốc chính xác.
               Vắng quá SITETOP_AWAY_GAP là tính rời — đây là đường chuẩn, bắt được
               cả trường hợp mới đi 10 giây. Chuyển URL nội bộ cũng bắn tín hiệu này
               nhưng trang mới tải trong 1-2 giây nên không chạm ngưỡng.
           (2) Có nhịp nhưng đã cũ quá SITETOP_PRESENCE_GAP.
           (3) Không có nhịp nào mà giờ đã trôi quá xa mốc cần — lưới cuối, phòng khi
               cả hai tín hiệu trên đều hụt (tab bị buộc tắt, mạng rớt). */
        $_left = get_transient( 'sitetop_left_' . $visit->session_id );
        $_vang = ( $_left && ( time() - (int) $_left ) > SITETOP_AWAY_GAP )
              || ( $seen && ( time() - (int) $seen ) > SITETOP_PRESENCE_GAP )
              || ( ! $seen && $_tr0 > $_req0 + SITETOP_PRESENCE_GAP );
        /* 02/12/2026 (chủ site chốt cuối): THOÁT / ĐÓNG web → đếm lại TỪ ĐẦU BƯỚC 1, mọi camp (kể cả "Không yêu cầu
           chuyển động", kể cả đang ở bước 2). Chuyển trang nội bộ chỉ đứt 1–2 giây nên không chạm ngưỡng SITETOP_AWAY_GAP.
           (Bản "quay lại chạy tiếp" + miễn chốt ở bước 2 làm trong ngày đã bỏ.) */
        if ( $_vang ) {
            $lai = sitetop_current_time();
            $wpdb->update( "{$p}shortlink_visits",
                array( 'created_at' => $lai, 'verify_code' => null, 'code_shown_at' => null ),
                array( 'session_id' => $visit->session_id, 'reward_paid' => 0 )
            );
            $visit->created_at = $lai;
            delete_transient( 'sitetop_seen_' . $visit->session_id );
            /* Xoá luôn dấu "đã bấm chạy đồng hồ". Giữ lại là cờ resume_countdown vẫn
               bật, widget tự chạy tiếp và BỎ QUA captcha — trong khi rời hẳn website
               rồi quay lại phải bị coi như bắt đầu lại: bấm nút, xác minh Cloudflare,
               rồi mới đếm đủ gói thời gian của camp. */
            delete_transient( 'sitetop_timer_' . $visit->session_id );
            delete_transient( 'sitetop_left_'  . $visit->session_id );
            delete_transient( 'sitetop_b1xong_' . $visit->session_id );   // 02/12: đếm lại từ đầu bước 1 → bỏ dấu "đã xong bước 1"
        }
    }

    $elapsed = strtotime( sitetop_current_time() ) - strtotime( $visit->created_at );
    $onsite = (int) ( $visit->onsite_time ?? 70 );
    $required = $is_nocode ? 0 : max( $onsite - 5, 10 );

    // Enhancement 1: code_ready only when flags pass (prevent "Hoàn thành nhưng Chưa trả")
    $flags_ok = $url_path_matched && ( ! $google_required || $google_verified );
    $time_ok = $is_nocode || $elapsed >= $required;

    $result['session_valid'] = true;
    $result['url_valid'] = true;
    $result['session_id'] = $visit->session_id;
    $result['countdown'] = (int) ( $visit->countdown_seconds ?? 30 );
    $result['traffic_type'] = $visit->traffic_type ?? '1step';
    $result['onsite_time'] = $onsite;
    /* Camp "Không yêu cầu chuyển động" (04/10/2026): widget tắt kịch bản chốt thao tác và
       tắt chốt "bỏ máy". Mọi thứ khác giữ nguyên — đồng hồ vẫn đếm đủ onsite, mã vẫn do
       máy chủ cấp theo đúng chốt cũ. Đọc qua hàm để lượt nào camp chưa có cột vẫn chạy. */
    $result['khong_cd'] = sitetop_camp_khong_doi_cd( $visit->campaign_id ?? 0 );
    /* Số giây HIỆN CHO USER phải tính theo TRỌN thời lượng camp, KHÔNG theo $required.
       $required = onsite - 5 là ngưỡng chấp nhận của server, cố ý thấp hơn 5 giây để
       user làm thật luôn vượt qua khi widget đếm xong (xem chú thích ở
       shortlink-functions.php quanh bộ đếm 'too_fast'). Trả $required - $elapsed cho
       widget là xoá mất biên đó: đồng hồ về 0 đúng lúc server vừa đủ, chậm mạng một
       nhịp là user làm thật bị đếm vào sổ tua giờ rồi bị phạt lúc trả thưởng. */
    $result['remaining'] = max( 0, $onsite - $elapsed );
    $result['code_ready'] = $is_nocode || ( $time_ok && $flags_ok );
    /* TỰ CHẠY TIẾP SAU KHI CHUYỂN URL NỘI BỘ.
       Đồng hồ không tự chạy khi tải trang — user phải bấm nút, mà cú bấm đó gọi
       start_timer và ĐẶT LẠI created_at, tức mất sạch số giây đã đứng. Cờ này cho
       widget chạy tiếp mà KHÔNG bấm, nên không gọi start_timer, nên không reset.
       Chỉ bật cho lượt ĐANG DỞ: đã từng bấm chạy, chưa hết giờ, chưa có mã. */
    $result['resume_countdown'] = ( (bool) get_transient( 'sitetop_timer_' . $visit->session_id ) )
        && ! $is_nocode && $elapsed < $required && empty( $visit->code_shown_at );
    $result['hide_code_widget'] = $is_nocode && ! empty( $visit->fixed_code );
    /* Đang ở trang thứ hai của camp 2 bước. Widget phải chạy nhánh "quay lại từ bước 2"
       (đợi 15 giây rồi lấy mã) chứ KHÔNG đếm lại 70 giây từ đầu — đếm lại là user quay
       vòng vô tận: hết giờ lại hiện hướng dẫn bước 2, bấm link lại sang trang mới. */
    $result['step2_return'] = $step2_continue;
    $result['google_required'] = $google_required;
    $result['google_verified'] = $google_verified;
    $result['url_path_matched'] = $url_path_matched;
    // Ảnh bước 2 do admin cấu hình. target_url để trống → widget tự dùng link nội bộ
    // đầu tiên dò được, nên chỉ cần có ảnh là đủ điều kiện hiển thị.
    // Ảnh chết (bị xoá trên ImgBB, đổi tài khoản ImgBB...) thì KHÔNG gửi sang widget:
    // gửi đi user chỉ thấy ô "image not found", không biết bấm link nào, tắc nhiệm vụ.
    // Bỏ ảnh ra thì widget tự rơi về danh sách link nội bộ — user vẫn làm xong được.
    $step2_img     = ! empty( $visit->step2_image_url ) ? $visit->step2_image_url : '';
    $step2_img_ok  = $step2_img && function_exists( 'sitetop_image_url_alive' )
        ? sitetop_image_url_alive( $step2_img )
        : (bool) $step2_img;
    if ( $step2_img && ! $step2_img_ok ) {
        sitetop_alert_dead_step2_image( (int) ( $visit->campaign_id ?? 0 ), $step2_img );
    }
    $result['step2_image'] = $step2_img_ok
        ? array(
            'image_url'  => $step2_img,
            'target_url' => $visit->step2_target_url ?: '',
          )
        : null;
    // Debug info cho widget khi sai URL — giúp admin/user biết phải đi đâu
    $result['target_url'] = $visit->target_url;
    $result['target_path'] = $target_path;
    $result['current_path'] = $current_path;
    // Debug info cho Google check — giúp diagnose nếu user báo "Cần tìm Google" sai
    $result['referer_received'] = $client_referer ?: '(empty)';
    $result['referer_host'] = $referer_host ?: '(empty)';

    // Update visit flags server-side only
    $visit_updates = array();
    if ( $url_path_matched ) {
        $visit_updates['url_matched'] = 1;
        /* Ghi TÊN MIỀN nơi làm bước 1 — chỉ LẦN ĐẦU, không bao giờ ghi đè (giống cách
           target_visited_at dùng COALESCE). Sang Web B thì url_matched bật lại nhưng
           giá trị này vẫn giữ Web A — sitetop_buoc2_cheo_web() cần đúng điều đó để
           phân biệt "làm A rồi sang B" với "vào thẳng B".
           Chỉ ghi cho camp có Web B (xem sitetop_camp_co_web_b) — camp một tên miền
           không bao giờ dùng tới, ghi là phình wp_options vô ích trên site đông. */
        if ( function_exists( 'sitetop_camp_co_web_b' ) && sitetop_camp_co_web_b( $visit ) ) {
            $_k1 = 'sitetop_s1host_' . $visit->session_id;
            if ( get_transient( $_k1 ) === false ) {
                set_transient( $_k1, sitetop_host_of( $client_url ), 2 * HOUR_IN_SECONDS );
            }
        }
    }
    // Set from_google=1 khi google check pass (kể cả referer empty trust path) —
    // để get_widget_code (gọi sau khi click "Lấy mã") không reject ở DB check.
    if ( $google_required && $google_verified ) $visit_updates['from_google'] = 1;
    if ( ! empty( $visit_updates ) ) {
        $wpdb->update( "{$p}shortlink_visits", $visit_updates, array( 'id' => $visit->id ) );
        // Cấp cờ gì, bởi request mang Sec-Fetch nào — mắt xích cuối còn thiếu của máy đo.
        sitetop_ghi_vet( $visit->session_id, 'capco', 'co=' . implode( ',', array_keys( $visit_updates ) ) );
    }

    wp_send_json_success( $result );
}

/**
 * Báo Telegram khi phát hiện ảnh bước 2 của một campaign đã chết.
 *
 * Widget tự rơi về danh sách link nên user không bị tắc, nhưng admin vẫn phải biết
 * để tải lại ảnh — nếu không campaign đó cứ chạy sai lặng lẽ. Chặn 1 lần/ngày cho
 * mỗi URL để không spam nhóm khi campaign đang có nhiều lượt truy cập.
 *
 * @param int    $campaign_id
 * @param string $url
 */
/**
 * Báo Telegram khi một lượt ĐANG CHỜ bị chặn ở bước gắn phiên.
 *
 * KHÔNG gọi ở nhánh no_visit/origin: hai nhánh đó chạy cho MỌI khách vãng lai của
 * mọi web khách, báo hết thì ngập nhóm.
 *
 * Lưu ý: tìm được lượt của IP này KHÔNG có nghĩa là người đó đang làm nhiệm vụ dở —
 * truy vấn ứng viên quét ngược 2 giờ. Nhánh gọi phải tự lọc theo tuổi lượt trước khi
 * gọi vào đây, nếu không sẽ báo động cho cả khách vãng lai bình thường.
 *
 * Chặn 1 lần/10 phút cho mỗi cặp (lý do + campaign) để không spam khi camp đang chạy.
 *
 * @param string $reason
 * @param object $visit
 * @param string $client_url
 */
function sitetop_alert_task_blocked( $reason, $visit, $client_url ) {
    if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
    $cid = (int) ( $visit->campaign_id ?? 0 );
    $key = 'st_blk_' . md5( $reason . '|' . $cid );
    if ( get_transient( $key ) ) return;
    set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );

    $_tuoi = strtotime( sitetop_current_time() ) - strtotime( (string) ( $visit->created_at ?? '' ) );

    /* Nhãn cho 'no_handoff' phải nói THỨ QUAN SÁT ĐƯỢC, không được khẳng định nguyên nhân.
       Bản cũ ghi cứng "Vào thẳng trang đích, không đi qua link nhiệm vụ" trong khi chính
       dữ liệu ngay dưới nó nói ngược: "Mở link nhiệm vụ: 3 giây trước" và URL khớp. Chủ site
       đọc xong tưởng user gian, còn thật ra là dấu bàn giao bị rổ hạn mức của mình ăn mất
       (sửa 09/09/2026). Câu sai bản chất làm người đọc đi sai hướng — chính tôi cũng mất
       hai lần chẩn sai hôm qua vì tin vào câu tóm tắt thay vì số liệu.

       Nay tách theo TUỔI của lượt, vì hai tình huống khác hẳn nhau:
       - vừa mở link nhiệm vụ xong -> gần như chắc chắn lỗi phía mình, không phải user gian;
         mà đã nới 90 giây rồi vẫn lọt tới đây thì lại càng đáng soi.
       - mở đã lâu mới tới trang đích -> mới đúng là nghi vào thẳng. */
    $_nhan_hoff = ( $_tuoi >= 0 && $_tuoi <= 120 )
        ? 'Thiếu dấu bàn giao DÙ VỪA mở link nhiệm vụ — nghiêng về lỗi phía mình, chưa phải user gian'
        : 'Không có dấu bàn giao, mở link nhiệm vụ đã lâu — mới thực sự nghi vào thẳng trang đích';

    $labels = array(
        'no_handoff'      => $_nhan_hoff,
        'handoff_expired' => 'Quá hạn bàn giao — mở link nhiệm vụ đã lâu mới vào trang đích',
        'wrong_url'  => 'Đang đứng ở website khác, không thuộc danh sách web đích',
    );
    // Gửi cả danh sách URL THẬT dùng để so khớp và dạng đã chuẩn hoá của hai bên —
    // nhìn hai dòng cuối là biết ngay lệch ở đâu, khỏi phải mở console trên máy user.
    $dests = sitetop_campaign_destinations( $visit );
    $_tuoi_chu = $_tuoi < 60
        ? ( $_tuoi . ' giây trước' )
        : ( intdiv( $_tuoi, 60 ) . ' phút ' . ( $_tuoi % 60 ) . ' giây trước' );
    $_loi_hoff = get_transient( 'sitetop_hoff_loi_' . ( $visit->session_id ?? '' ) );
    $rows  = array(
        'Lý do'        => $labels[ $reason ] ?? $reason,
        'Vì sao thiếu dấu' => $_loi_hoff ? $_loi_hoff : 'trang nhiệm vụ chưa hề gọi cấp dấu',
        'Mở link nhiệm vụ' => $_tuoi_chu,
        'IP'           => (string) ( $visit->ip_address ?? '' ),
        'Campaign ID'  => $cid ?: '(không rõ)',
        'Loại camp'    => (string) ( $visit->campaign_type ?? '' ) . ' / ' . (string) ( $visit->traffic_type ?? '' ),
        'URL đích'     => (string) ( $visit->target_url ?? '' ),
        'URL user vào' => $client_url,
    );
    if ( 'wrong_url' === $reason ) {
        $rows['Danh sách URL đích'] = implode( ' | ', $dests );
        // Từ 08/09/2026 chốt chặn so theo TÊN MIỀN, không so đường dẫn nữa. Dòng chẩn
        // đoán phải in đúng thứ đem ra so, nếu vẫn in host+path thì đọc log sẽ tưởng bị
        // chặn vì lệch đường dẫn trong khi thật ra lệch tên miền.
        $rows['So khớp — tên miền cần']     = implode( ' | ', array_unique( array_map( 'sitetop_host_of', $dests ) ) );
        $rows['So khớp — tên miền đang có'] = sitetop_host_of( $client_url );
    }
    sitetop_telegram_notify_admin( '🚧 Nhiệm vụ bị chặn ở bước gắn phiên', $rows );
}

function sitetop_alert_dead_step2_image( $campaign_id, $url ) {
    if ( ! function_exists( 'sitetop_telegram_notify_admin' ) ) return;
    $key = 'st_s2img_alert_' . md5( $url );
    if ( get_transient( $key ) ) return;
    set_transient( $key, 1, DAY_IN_SECONDS );
    sitetop_telegram_notify_admin( '🖼 Ảnh bước 2 đã chết', array(
        'Campaign ID' => $campaign_id ?: '(không rõ)',
        'URL ảnh'     => $url,
        'Hậu quả'     => 'Nhiệm vụ tạm chuyển về danh sách link để user vẫn làm được',
        'Cần làm'     => 'Campaigns → sửa campaign → Ảnh bước 2 → Tải ảnh lại',
    ) );
}
