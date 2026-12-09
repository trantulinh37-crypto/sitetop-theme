<?php
/**
 * SiteTop.net V2 - Cron Cleanup & Counter Sync
 * SAFETY: NEVER delete financial data
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function sitetop_run_database_cleanup() {
    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $now = sitetop_current_time();

    // Configurable retention (from settings, with safe defaults)
    $visit_days = (int) sitetop_get_option( 'cleanup_old_visits', 30 );
    $notif_days = (int) sitetop_get_option( 'cleanup_read_notifications', 30 );
    $behavior_days = (int) sitetop_get_option( 'cleanup_old_behavior', 14 );

    // Delete old unverified visits - SAFETY: NEVER delete reward_paid=1 or customer_paid=1
    if ( $visit_days > 0 ) {
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$p}shortlink_visits WHERE step != 'verified' AND reward_paid = 0 AND customer_paid = 0 AND created_at < DATE_SUB(%s, INTERVAL %d DAY)",
            $now, max( 2, $visit_days ) ));
    }

    // Delete old read notifications
    if ( $notif_days > 0 ) {
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$p}notifications WHERE is_read = 1 AND created_at < DATE_SUB(%s, INTERVAL %d DAY)", $now, $notif_days ));
    }

    // Delete old behavior analytics
    if ( $behavior_days > 0 ) {
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$p}behavior_analytics WHERE created_at < DATE_SUB(%s, INTERVAL %d DAY)", $now, $behavior_days ));
    }

    // Expire old campaigns
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}keyword_campaigns SET status='expired', updated_at=%s WHERE status='active' AND end_date IS NOT NULL AND end_date < %s",
        $now, date('Y-m-d', strtotime($now)) ));

    // Unblock expired IP blocks
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$p}ip_reputation SET blocked=0 WHERE blocked=1 AND permanent_block=0 AND blocked_until < %s", $now ));

    // Delete unblocked IP reputation records >7 days — tích lũy không bound nếu giữ
    // Block flag được set lại khi IP visit nếu thuộc datacenter/VPN/proxy
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$p}ip_reputation WHERE blocked = 0 AND permanent_block = 0 AND checked_at < DATE_SUB(%s, INTERVAL 7 DAY)", $now ));

    // Delete orphan user_shortlinks (chưa từng click + >30 ngày) — test/abandon links
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$p}user_shortlinks WHERE total_clicks = 0 AND created_at < DATE_SUB(%s, INTERVAL 30 DAY)", $now ));

    // Delete old hourly adjustments (>7 days)
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$p}hourly_adjustments WHERE adjustment_date < DATE_SUB(%s, INTERVAL 7 DAY)", date('Y-m-d', strtotime($now)) ));

    // Cleanup expired transients (also runs separately every 5 min)
    sitetop_cleanup_expired_transients();

    /* Dọn vân tay thiết bị không thấy lại quá 30 ngày.
       SỬA 24/09/2026: bản cũ lọc theo created_at — bảng này KHÔNG có cột đó (cột thời gian là
       first_seen / last_seen), nên ngày nào error_log cũng có "Unknown column 'created_at'"
       lúc 07:20 và việc dọn không bao giờ chạy. Dùng last_seen mới đúng nghĩa "lâu không gặp". */
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$p}device_fingerprints WHERE last_seen < DATE_SUB(%s, INTERVAL 30 DAY)", $now ));

    // Cleanup old DDoS blocks (expired, not permanent)
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM {$p}ddos_blocks WHERE blocked_until < %s AND blocked_until IS NOT NULL", $now ));

    /* ĐÃ BỎ 24/09/2026 — câu "dọn ip_reputation quá 30 ngày" hỏng từ đầu, ngày nào cũng lỗi:
       bảng ip_reputation KHÔNG có cột updated_at (cột thời gian của nó là checked_at), nên
       MySQL trả "Unknown column 'updated_at'" vào 07:20 mỗi sáng trong error_log.
       Không đổi sang checked_at mà bỏ hẳn, vì hai lẽ:
       1. THỪA — câu ở trên đã xoá mọi dòng blocked = 0 quá 7 ngày, bao trùm luôn mốc 30 ngày.
          Đo 24/09: dòng cũ nhất trong bảng đúng bằng 07:20 của 7 ngày trước, tức câu đó chạy tốt.
       2. NGUY HIỂM nếu chữa nguyên trạng: câu này thiếu điều kiện permanent_block = 0, nên khi
          chạy được nó sẽ xoá cả IP bị khoá VĨNH VIỄN — đúng thứ không bao giờ được tự xoá. */

    // Sync counters to fix drift
    sitetop_sync_shortlink_counters();
    sitetop_sync_campaign_counters();
}

/**
 * Cleanup expired transients from wp_options.
 * DDoS creates 3 transients/IP/request (1s, 10s, 60s TTL) = 6 rows/IP in wp_options.
 * WordPress NEVER auto-deletes expired transients → table bloats fast.
 * Runs every 5 min via cron + inside daily cleanup.
 */
function sitetop_cleanup_expired_transients() {
    /* VIẾT LẠI 22/09/2026 — bản cũ là một lệnh DELETE tự nối bảng wp_options:
         DELETE a, b ... WHERE a.option_name LIKE '_transient_sitetop_%'
       Trong LIKE, dấu '_' là KÝ TỰ ĐẠI DIỆN; mẫu mở đầu bằng ký tự đại diện thì MySQL không
       dùng được chỉ mục option_name -> quét TOÀN BỘ bảng, và vì là DELETE nên khoá dần từng
       dòng đã quét tới khi xong. Chạy 5 phút/lần trên .net (~40.000 lượt/ngày, ~10 transient
       mỗi lượt, không object cache) -> mọi request cần đọc/ghi option phải đứng chờ: chủ site
       báo admin chuyển trang chậm, còn .one (dữ liệu nhỏ) thì không.

       Bản mới:
       1. Thoát '_' bằng esc_like -> MySQL quét ĐÚNG khoảng '_transient_timeout_sitetop_' trên
          chỉ mục, không chạm phần còn lại của bảng.
       2. Tách đọc và xoá: SELECT không khoá tìm tên khoá hết hạn, rồi DELETE theo đúng tên —
          mỗi lệnh chỉ khoá đúng những dòng sắp xoá, trong tích tắc.
       3. Chia lô 500, tối đa 20 lô mỗi lượt (10.000 transient / 5 phút): tồn đọng lớn cũng
          rút dần, không có lệnh nào kéo dài.
       Ngữ nghĩa giữ nguyên: chỉ xoá transient sitetop_ CÓ hạn và ĐÃ quá hạn. */
    global $wpdb;
    $mau     = $wpdb->esc_like( '_transient_timeout_sitetop_' ) . '%';
    $dau     = strlen( '_transient_timeout_' );
    $bay_gio = time();
    for ( $lo = 0; $lo < 20; $lo++ ) {
        $ten = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options}
              WHERE option_name LIKE %s AND option_value < %d
              LIMIT 500", $mau, $bay_gio ) );
        if ( empty( $ten ) ) break;
        $xoa = array();
        foreach ( $ten as $t ) {
            $xoa[] = $t;                                   // _transient_timeout_sitetop_X
            $xoa[] = '_transient_' . substr( $t, $dau );   // _transient_sitetop_X
        }
        $cho = implode( ',', array_fill( 0, count( $xoa ), '%s' ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ($cho)", $xoa ) );
        if ( count( $ten ) < 500 ) break;
    }
}

/**
 * DỌN MỐC HẸN GIỜ CŨ CỦA PLUGIN CẦU NỐI — tự động, thêm 24/09/2026 theo yêu cầu chủ site.
 *
 * ttp-lentop-bridge ghi mốc onsite thẳng vào wp_options dưới tên `_ttplb_wstart_<session>` và
 * CHỈ xoá khi cấp được mã (ttplb_anchor_clear). Lượt bỏ dở để mốc nằm lại vĩnh viễn: đo 22/09
 * có 25.912 dòng, chiếm 72% số dòng của wp_options; mốc mới nhất từ 04/08 vì plugin không còn
 * bật trên site này — tức là tồn đọng chết.
 *
 * Mốc chỉ có nghĩa trong vài phút của một lượt (bản transient của chính plugin sống 1800 giây),
 * nên quá MỘT NGÀY là chắc chắn không ai còn dùng tới.
 *
 * Cùng khuôn với sitetop_cleanup_expired_transients(): esc_like để MySQL còn dùng được chỉ mục
 * option_name, tách bước đọc khỏi bước xoá, xoá theo đúng tên khoá, chia lô có trần nên không
 * lệnh nào kéo dài. Trần 10 lô x 500 = 5.000 dòng mỗi lượt cron (5 phút/lần) — tồn đọng 25.912
 * dòng rút hết sau khoảng nửa giờ mà không dồn tải.
 *
 * KHÔNG ĐỤNG các option `ttplb_*` KHÔNG có gạch dưới đứng đầu (ttplb_widget_style, ttplb_secret,
 * ttplb_map…): page-unlock.php đang đọc chúng. Mẫu LIKE đã thoát dấu gạch nên chỉ khớp đúng
 * nhóm `_ttplb_wstart_`.
 */
function sitetop_don_moc_ttplb() {
    global $wpdb;
    $mau    = $wpdb->esc_like( '_ttplb_wstart_' ) . '%';
    $cu_hon = time() - DAY_IN_SECONDS;
    for ( $lo = 0; $lo < 10; $lo++ ) {
        $ten = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options}
              WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d
              LIMIT 500", $mau, $cu_hon ) );
        if ( empty( $ten ) ) break;
        $cho = implode( ',', array_fill( 0, count( $ten ), '%s' ) );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ($cho)", $ten ) );
        if ( count( $ten ) < 500 ) break;
    }
}

/* CẢNH BÁO 28/08/2026 — hai hàm dưới GHI ĐÈ các cột đếm. Điều kiện ở đây phải
   khớp với chỗ cộng trong sitetop_verify_and_pay(), nếu không mỗi lần cron chạy
   sẽ xoá sạch những lượt đã trả tiền mà chưa verified (user thấy mã nhưng không
   gõ). Đếm lượt = (verified HOẶC khách đã trả tiền); riêng total_earnings vẫn chỉ
   tính lượt thực sự trả thưởng — tuyệt đối không nới điều kiện của tiền.

   25/09/2026 — BỎ 'step = verified' KHỎI CÔNG THỨC TIỀN, chỉ còn reward_paid = 1.
   Không phải nới điều kiện: reward_paid = 1 CHÍNH LÀ "đã trả thưởng thật", còn
   reward_amount luôn bị ghi 0 khi không trả (sitetop_verify_and_pay). Thêm 'step' vào
   chỉ làm số tiền phụ thuộc một cột có thể bị ghi đè sau khi đã trả: 3.466 lượt bị
   widget ping đè step xong là tổng thu nhập hụt đúng bằng số đó — shortlink #218816
   hiện 7.506.050đ trong khi sổ cái đã trả 8.527.650đ. Nay số này bằng đúng sổ cái
   transactions, không phụ thuộc step nữa. */

/** Recalculate shortlink counters (fix drift) */
function sitetop_sync_shortlink_counters() {
    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;

    $wpdb->query("UPDATE {$p}user_shortlinks sl SET
        total_clicks = (SELECT COUNT(*) FROM {$p}shortlink_visits WHERE shortlink_id = sl.id),
        total_completed = (SELECT COUNT(*) FROM {$p}shortlink_visits WHERE shortlink_id = sl.id AND customer_paid = 1),
        total_earnings = COALESCE((SELECT SUM(reward_amount) FROM {$p}shortlink_visits WHERE shortlink_id = sl.id AND reward_paid = 1), 0)");
}

/** Recalculate campaign counters */
function sitetop_sync_campaign_counters() {
    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;

    /* 16/11/2026 — CỘNG LẠI phần admin đã sửa "Đã chạy" (option sitetop_dc_chay_<camp>,
       includes/dieu-chinh-da-chay.php). Trước đây câu này chỉ đếm lượt thật nên cron hằng
       ngày xoá mất phần cộng thêm dù khách ĐÃ bị trừ tiền cho phần đó (lỗi 15→16/11). */
    /* 09/12/2026 — chủ site: "qua 00h reset traffic/ngày thì Đã chạy không được thay đổi gì".
       Cron CHỈ nâng (bù lượt đã trừ tiền mà bộ đếm sống bỏ sót), KHÔNG BAO GIỜ hạ cột completed
       — kể cả khi đổi công thức đếm sang customer_paid=1 làm số tính lại nhỏ hơn số đang hiện. */
    $wpdb->query("UPDATE {$p}keyword_campaigns kc SET
        completed = GREATEST(kc.completed, (SELECT COUNT(*) FROM {$p}shortlink_visits WHERE campaign_id = kc.id AND customer_paid = 1)
            + COALESCE((SELECT CAST(o.option_value AS SIGNED) FROM {$wpdb->options} o WHERE o.option_name = CONCAT('sitetop_dc_chay_', kc.id)), 0)),
        total_earnings = COALESCE((SELECT SUM(reward_amount) FROM {$p}shortlink_visits WHERE campaign_id = kc.id AND reward_paid = 1), 0)");
}

/* ============================================================
   NẮN LẠI step CỦA CÁC LƯỢT ĐÃ CHỐT BỊ GHI ĐÈ — chạy một lần, 25/09/2026

   VÌ SAO: widget trên web đích gọi track_direct_click sau MỖI lần tải trang, và nút
   "Đổi nhiệm vụ" đóng phiên cũ bằng step='expired'. Cả hai trước đây không chừa lượt đã
   chốt xong, nên step 'verified' bị ghi đè ngược. Tiền hai đầu vẫn đúng — đo 25/09 trên
   production: 3.466/3.466 lượt có ĐỦ giao dịch thưởng cho user VÀ giao dịch trừ tiền
   khách, khớp từng đồng; view của camp cũng đếm đủ vì mọi câu đếm dùng
   customer_paid=1. Chỉ cái NHÃN và cột Tổng thu nhập sai.

   CHỈ NẮN PHẦN KHÔNG LÀM LỆCH BẤT KỲ CON SỐ NÀO:
   - customer_paid = 1  → lượt này ĐÃ được đếm là view rồi (nhờ vế OR), nên đổi step về
     'verified' không thêm cũng không bớt view của camp, không đụng ngân sách khách.
   - verified_at IS NOT NULL → chỉ lượt đã qua lần chốt ĐẦY ĐỦ, bỏ qua phiên chốt sớm.
   - loại thẳng lượt có dấu nguon_gia / ref_lech → tuyệt đối không nâng một lượt ĐÃ BỊ
     CHẶN thành lượt hợp lệ.
   KHÔNG đụng 50 lượt customer_paid = 0 (đã đo, trong đó 4 lượt nguồn giả): nắn chúng là
   CỘNG THÊM view cho camp mà khách chưa hề trả tiền — đúng thứ không được phép lệch.
   ============================================================ */
add_action( 'init', function () {
    if ( get_option( 'sitetop_migration_nan_step_v1' ) ) return;
    // Hai request vào cùng lúc thì chỉ một cái được chạy.
    if ( get_transient( 'sitetop_nan_step_dang_chay' ) ) return;
    set_transient( 'sitetop_nan_step_dang_chay', 1, 5 * MINUTE_IN_SECONDS );

    global $wpdb;
    $bang = $wpdb->prefix . SITETOP_PREFIX . 'shortlink_visits';

    $wpdb->hide_errors();
    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    $wpdb->show_errors();
    if ( empty( $cot ) || ! in_array( 'skip_reasons', $cot, true ) || ! in_array( 'verified_at', $cot, true ) ) {
        // Thiếu cột thì không có gì để nắn — đặt cờ để khỏi hỏi lại mỗi request.
        update_option( 'sitetop_migration_nan_step_v1', time(), true ); // nạp sẵn: đọc ở mọi request (11/10/2026)
        delete_transient( 'sitetop_nan_step_dang_chay' );
        return;
    }

    $da_nan = (int) get_option( 'sitetop_migration_nan_step_so_dong', 0 );
    $xong   = false;
    for ( $lo = 0; $lo < 20; $lo++ ) {
        $n = $wpdb->query(
            "UPDATE {$bang}
                SET step = 'verified'
              WHERE verified_at IS NOT NULL
                AND customer_paid = 1
                AND step IN ('started','google_clicked','target_visited','code_shown','expired')
                AND ( skip_reasons IS NULL
                      OR ( skip_reasons NOT LIKE '%nguon_gia%' AND skip_reasons NOT LIKE '%ref_lech%' ) )
              LIMIT 500"
        );
        if ( false === $n ) break;            // lỗi SQL — KHÔNG đặt cờ, lần sau chạy lại
        $da_nan += (int) $n;
        if ( (int) $n < 500 ) { $xong = true; break; }
    }
    update_option( 'sitetop_migration_nan_step_so_dong', $da_nan, false );
    if ( $xong ) update_option( 'sitetop_migration_nan_step_v1', time(), true ); // nạp sẵn: đọc ở mọi request (11/10/2026)
    delete_transient( 'sitetop_nan_step_dang_chay' );
}, 22 );

/* ============================================================
   ĐỒNG BỘ LẠI CỘT ĐẾM MỘT LẦN SAU KHI ĐỔI CÔNG THỨC TIỀN — 25/09/2026

   total_earnings vừa bỏ phụ thuộc step (chỉ còn reward_paid = 1), nhưng cột đó là cột ĐÃ
   LƯU: nó chỉ đúng lại khi sync_*_counters() chạy, mà lịch gần nhất là cron ngày 07:19 sáng
   hôm sau. Trong lúc chờ, màn hình hụt 1.260.400đ so với sổ cái — tiền trong số dư user
   không hụt, nhưng con số tổng kết thì sai, nên chủ site chốt phải đúng ngay.

   Chạy trong cron 5 phút chứ KHÔNG chạy ở init của request người dùng: hai câu UPDATE này
   quét toàn bảng shortlink_visits, treo vào một lượt tải trang là khách chờ. Cũng không đặt
   ở admin_init như lần sync v3 cũ — như vậy phải đợi có người mở trang quản trị.

   Chờ cờ nắn dữ liệu xong mới chạy, để số chốt lại trên dữ liệu đã đúng.
   ============================================================ */
add_action( 'sitetop_5min_cron', function () {
    if ( get_option( 'sitetop_dongbo_tien_sau_nan_v1' ) ) return;
    if ( ! get_option( 'sitetop_migration_nan_step_v1' ) ) return;   // nắn xong đã rồi tính
    if ( ! function_exists( 'sitetop_sync_shortlink_counters' ) ) return;

    sitetop_sync_shortlink_counters();
    sitetop_sync_campaign_counters();
    update_option( 'sitetop_dongbo_tien_sau_nan_v1', time(), false );
}, 5 );

/* ============================================================
   Ô NHỚ ĐÁNH GIÁ BYPASS CHO LỆNH RÚT — 28/09/2026

   Tab Lệnh rút cần cột "Đánh giá": lệnh này của user đã dùng bypass nguồn giả / tua giờ bao
   nhiêu lượt. Đếm trực tiếp thì TỐN: đo trên production, một trang 20 lệnh mất ~3 giây vì
   phải quét toàn bộ lượt của từng user trong kỳ và đọc hai cột TEXT (skip_reasons, dau_vet).
   Bỏ dau_vet cho nhẹ thì mất 91% bằng chứng — đo 20→28/09: 29 lượt có dấu trong skip_reasons
   nhưng 293 lượt CHỈ có dấu trong dau_vet (các lượt bị chặn ngay tại cổng, chưa kịp vào bước
   chốt nên không có skip_reasons).

   Kỳ của một lệnh rút được CHỐT CỨNG lúc đặt lệnh (period_start/period_end), nên con số đếm
   được không bao giờ đổi. Vì vậy tính một lần rồi lưu ngay vào bảng withdrawals là đủ —
   trang admin chỉ việc đọc cột.
   ============================================================ */
add_action( 'init', function () {
    if ( get_option( 'sitetop_migration_wd_bypass_v1' ) ) return;

    global $wpdb;
    $bang = $wpdb->prefix . SITETOP_PREFIX . 'withdrawals';

    $wpdb->hide_errors();
    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    if ( empty( $cot ) ) { $wpdb->show_errors(); return; }   // bảng chưa có → thử lại lần sau

    $them = array(
        'bp_ngia' => "ALTER TABLE {$bang} ADD COLUMN bp_ngia INT NULL DEFAULT NULL",
        'bp_tua'  => "ALTER TABLE {$bang} ADD COLUMN bp_tua INT NULL DEFAULT NULL",
        'bp_view' => "ALTER TABLE {$bang} ADD COLUMN bp_view INT NULL DEFAULT NULL",
        'bp_luc'  => "ALTER TABLE {$bang} ADD COLUMN bp_luc DATETIME NULL DEFAULT NULL",
    );
    foreach ( $them as $ten => $sql ) {
        if ( ! in_array( $ten, $cot, true ) ) $wpdb->query( $sql );
    }
    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    $wpdb->show_errors();

    foreach ( array_keys( $them ) as $ten ) {
        if ( ! in_array( $ten, $cot, true ) ) return;   // ALTER hỏng → KHÔNG đặt cờ, lần sau thử lại
    }
    update_option( 'sitetop_migration_wd_bypass_v1', time(), true ); // nạp sẵn: đọc ở mọi request (11/10/2026)
}, 23 );

/* 09/12/2026 — thêm ô nhớ số lượt dùng example.com cho cột "Đánh giá" bảng Lệnh rút.
   NULL = chưa tính → sitetop_wd_danh_gia_bypass() tính lại một lần cho lệnh đó. */
add_action( 'init', function () {
    if ( get_option( 'sitetop_migration_wd_bypass_v2' ) ) return;
    if ( ! get_option( 'sitetop_migration_wd_bypass_v1' ) ) return;   // chờ bản v1 xong trước
    global $wpdb;
    $bang = $wpdb->prefix . SITETOP_PREFIX . 'withdrawals';
    $wpdb->hide_errors();
    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    if ( empty( $cot ) ) { $wpdb->show_errors(); return; }
    $them = array(
        'bp_ex'    => "ALTER TABLE {$bang} ADD COLUMN bp_ex INT NULL DEFAULT NULL",
        'bp_ex_tt' => "ALTER TABLE {$bang} ADD COLUMN bp_ex_tt INT NULL DEFAULT NULL",
    );
    foreach ( $them as $ten => $sql ) {
        if ( ! in_array( $ten, $cot, true ) ) $wpdb->query( $sql );
    }
    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    $wpdb->show_errors();
    foreach ( array_keys( $them ) as $ten ) {
        if ( ! in_array( $ten, $cot, true ) ) return;
    }
    update_option( 'sitetop_migration_wd_bypass_v2', time(), true );
}, 24 );

/* ============================================================
   THÊM CỘT khong_doi_cd CHO BẢNG CAMP — chạy một lần, 04/10/2026
   Mặc định 0 nên MỌI camp đang chạy giữ nguyên hành vi cũ. Cờ option chỉ đặt khi SHOW COLUMNS
   xác nhận cột có thật — ALTER hỏng thì lần sau chạy lại, và trong lúc đó
   sitetop_camp_khong_doi_cd() trả 0 nên không chỗ nào đọc cột chưa tồn tại.
   ============================================================ */
add_action( 'init', function () {
    if ( get_option( 'sitetop_migration_khong_doi_cd_v1' ) ) return;

    global $wpdb;
    $bang = $wpdb->prefix . SITETOP_PREFIX . 'keyword_campaigns';

    $wpdb->hide_errors();
    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    if ( empty( $cot ) ) { $wpdb->show_errors(); return; }      // bảng chưa có → thử lại lần sau
    if ( ! in_array( 'khong_doi_cd', $cot, true ) ) {
        $wpdb->query( "ALTER TABLE {$bang} ADD COLUMN khong_doi_cd TINYINT(1) NOT NULL DEFAULT 0" );
        $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$bang}" );
    }
    $wpdb->show_errors();

    if ( in_array( 'khong_doi_cd', $cot, true ) ) {
        update_option( 'sitetop_migration_khong_doi_cd_v1', time(), true ); // nạp sẵn: đọc ở mọi request (11/10/2026)
    }
}, 24 );
