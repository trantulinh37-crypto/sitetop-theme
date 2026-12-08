<?php
/**
 * SiteTop.net V2 - Admin AJAX Handlers
 */
if ( ! defined( 'ABSPATH' ) ) exit;

// Load tab (lazy load)
add_action('wp_ajax_sitetop_admin_load_tab', 'sitetop_ajax_admin_load_tab');
function sitetop_ajax_admin_load_tab() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $tab = sanitize_text_field($_POST['tab'] ?? '');
    $allowed = array('campaigns','orders','users','withdrawals','visits','customers','settings','links','deposits','announcements','sources');
    if (!in_array($tab, $allowed)) wp_send_json_error('Invalid tab');
    $file = SITETOP_DIR . '/includes/admin/tabs/tab-' . $tab . '.php';
    if (!file_exists($file)) wp_send_json_error('Tab not found');
    ob_start(); include $file; wp_send_json_success(array('html'=>ob_get_clean()));
}

// Admin stats
add_action('wp_ajax_sitetop_admin_stats', 'sitetop_ajax_admin_stats');
function sitetop_ajax_admin_stats() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $today = date('Y-m-d', strtotime(sitetop_current_time()));
    wp_send_json_success(array(
        'total_links'        => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}user_shortlinks"),
        'total_clicks'       => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}shortlink_visits WHERE (step='verified' OR customer_paid=1)"),
        'today_clicks'       => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}shortlink_visits WHERE (step='verified' OR customer_paid=1) AND DATE(created_at)=%s", $today)),
        'active_campaigns'   => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}keyword_campaigns WHERE status='active'"),
        'total_paid'         => (float) $wpdb->get_var("SELECT COALESCE(SUM(amount),0) FROM {$p}transactions WHERE type='shortlink_reward'"),
        'today_paid'         => (float) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM {$p}transactions WHERE type='shortlink_reward' AND DATE(created_at)=%s", $today)),
        'pending_withdrawals'=> (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}withdrawals WHERE status='pending'"),
        'total_publishers'   => (int) $wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM {$p}user_shortlinks WHERE user_id > 0"),
        'total_customers'    => (int) $wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM {$p}customer_balance"),
    ));
}

// Admin chart data (monthly daily breakdown)
/* ============================================================
   TỐC ĐỘ TRANG ADMIN (11/10/2026, chủ site: "tối ưu lại tốc độ load trang admin .net")
   Đo production: trang admin trơn 2,4 giây (nền của hosting), tab Visits 7 giây, Chiến dịch / Tổng quan /
   Người dùng ~4 giây. Phần thêm vào đều là truy vấn QUÉT CẢ BẢNG shortlink_visits (~800 nghìn dòng, ~860MB):
   số "toàn thời gian" tính lại mỗi lần mở tab, và lọc ngày bằng DATE(created_at) — bọc hàm lên cột là MySQL
   không dùng được chỉ mục created_at / (campaign_id, created_at, step).
   Hai cách sửa, KHÔNG đổi ý nghĩa con số nào:
   - sitetop_khoang_ngay(): DATE(created_at) = ngày  ⇔  created_at ∈ [ngày 00:00:00, ngày kế 00:00:00) — đúng y
     hệt với cột DATETIME, nhưng dùng được chỉ mục.
   - sitetop_so_lieu_admin(): số toàn thời gian / cả tháng giữ vài phút rồi tính lại. Thêm ?lam_moi=1 vào URL
     để tính lại ngay.
   ============================================================ */
function sitetop_khoang_ngay( $ngay ) {
    $ngay = date( 'Y-m-d', strtotime( (string) $ngay ) );
    return array( $ngay . ' 00:00:00', date( 'Y-m-d', strtotime( $ngay . ' +1 day' ) ) . ' 00:00:00' );
}
function sitetop_so_lieu_admin( $khoa, $giay, $tinh ) {
    $k = 'sitetop_sl_' . $khoa;
    if ( empty( $_GET['lam_moi'] ) && empty( $_POST['lam_moi'] ) ) {
        $v = get_transient( $k );
        if ( $v !== false ) return $v;
    }
    $v = call_user_func( $tinh );
    set_transient( $k, $v, (int) $giay );
    return $v;
}

/* 27/11/2026 (chủ site: "tối ưu lại tốc độ load trang khi chuyển thao tác các danh mục .net").
   Đo production: khi số đã giữ còn hạn, mọi trang admin dựng trong ~0,2 giây. Nhưng cứ 5–10 phút số giữ hết
   hạn và người bấm đúng lúc đó gánh trọn phép quét cả bảng: Tổng quan 2,3 giây (tổng khách trả quét 593 nghìn
   dòng customer_transactions mất 1,5 giây), Visits 0,8 giây, còn Rút tiền tính lại tổng thưởng user (0,17 giây)
   MỖI LẦN mở vì chưa dùng số giữ.
   Cách sửa — KHÔNG đổi con số nào, cùng câu SQL: các phép tính nặng thành hàm có tên, và cron 5 phút tính sẵn
   (đặt hạn dài hơn chu kỳ cron) CHỈ KHI có admin mở trang trong 30 phút qua — không ai dùng admin thì không
   tốn CSDL. ?lam_moi=1 vẫn tính lại ngay như cũ. */
function sitetop_tinh_ov_tong_view() {
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}shortlink_visits WHERE (step='verified' OR customer_paid=1)" );
}
function sitetop_tinh_ov_khach_tra() {
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    return (float) $wpdb->get_var( "SELECT GREATEST(0, -COALESCE(SUM(amount),0)) FROM {$p}customer_transactions WHERE type='campaign_view'" );
}
function sitetop_tinh_ov_user_kiem() {
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    return (float) $wpdb->get_var( "SELECT COALESCE(SUM(amount),0) FROM {$p}transactions WHERE type='shortlink_reward'" );
}
function sitetop_tinh_vi_the() {
    global $wpdb; $p = $wpdb->prefix . 'sitetop_';
    $het = function_exists( 'sitetop_get_visit_expiry_seconds' ) ? sitetop_get_visit_expiry_seconds() : 600;
    $moc = date( 'Y-m-d H:i:s', strtotime( sitetop_current_time() ) - $het );
    return $wpdb->get_row( $wpdb->prepare(
        "SELECT COUNT(*) as total,
            SUM(CASE WHEN step='verified' OR customer_paid=1 THEN 1 ELSE 0 END) as completed,
            SUM(CASE WHEN step != 'verified' AND step <> 'rejected' AND verified_at IS NULL AND reward_paid = 0 AND created_at <= %s THEN 1 ELSE 0 END) as expired,
            SUM(CASE WHEN is_bypass=1 THEN 1 ELSE 0 END) as bypass
         FROM {$p}shortlink_visits", $moc
    ) );
}

/* Đánh dấu "admin đang dùng" (30 phút). Chỉ ghi khi dấu đã hết — mỗi lượt admin chỉ thêm 1 câu đọc. */
add_action( 'admin_init', function () {
    if ( ! current_user_can( 'manage_options' ) ) return;
    if ( get_transient( 'sitetop_admin_dang_dung' ) === false ) set_transient( 'sitetop_admin_dang_dung', 1, 30 * MINUTE_IN_SECONDS );
} );

function sitetop_lam_am_so_lieu_admin() {
    if ( get_transient( 'sitetop_admin_dang_dung' ) === false ) return false;
    /* Hạn 15 phút > chu kỳ cron 5 phút: cron trễ một nhịp vẫn còn số; số hiển thị cũ nhất ~5 phút như trước. */
    foreach ( array( 'ov_tong_view', 'ov_khach_tra', 'ov_user_kiem', 'vi_the' ) as $khoa ) {
        $v = call_user_func( 'sitetop_tinh_' . $khoa );
        if ( $khoa === 'vi_the' && ! is_object( $v ) ) continue;   // lỗi CSDL thì giữ số cũ, để tab tự tính
        set_transient( 'sitetop_sl_' . $khoa, $v, 15 * MINUTE_IN_SECONDS );
    }
    return true;
}
/* Ưu tiên 99: chạy SAU các việc 5 phút khác (tự dừng camp, cầu nối .one) để không làm chúng trễ ~3 giây.
   Đo production 27/11: 4 câu tốn ~2,9 giây chờ CSDL nhưng chỉ 0,002 giây CPU PHP — giới hạn 30 giây
   max_execution_time của cron (wget wp-cron.php) chỉ tính CPU nên không chạm. */
add_action( 'sitetop_5min_cron', 'sitetop_lam_am_so_lieu_admin', 99 );

/* TRANG KHÁCH HÀNG (11/10/2026) — sự cố ngay sau đợt tối ưu admin: một khách lớn (#426, ~53 nghìn giao dịch trừ tiền,
   25 camp) tải đi tải lại trang tổng quan (trang tự tải lại sau mỗi lần lưu camp); mỗi lần tải chạy ~70 truy vấn quét
   toàn bộ lịch sử của khách — riêng biểu đồ 30 ngày là 60 câu DATE(created_at)=ngày (~2,4 triệu dòng). Vài lần tải chồng
   nhau là chiếm hết 30 kết nối CSDL của hosting → CẢ SITE ra trang "Hệ thống đang bảo trì" (db-error.php).
   Ba hàm dưới tính đúng các con số cũ (cùng điều kiện) bằng vài truy vấn gộp lọc khoảng created_at. */
function sitetop_camp_ids_cua_khach( $customer_id ) {
    static $nho = array();
    $customer_id = (int) $customer_id;
    if ( ! isset( $nho[ $customer_id ] ) ) {
        global $wpdb;
        /* MỌI camp của khách, kể cả đã xoá — đúng phạm vi của phép JOIN kc.customer_id cũ. */
        $nho[ $customer_id ] = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}sitetop_keyword_campaigns WHERE customer_id=%d", $customer_id ) ) );
    }
    return $nho[ $customer_id ];
}

/* Danh sách camp của khách (trang + "xem thêm"): gắn total_completed (mọi lúc) và today_views (hôm nay) bằng HAI truy vấn
   gộp thay cho hai truy vấn con MỖI camp. Cùng điều kiện "verified hoặc khách đã trả", tính tươi. */
function sitetop_gan_so_view_camp( $rows, $ngay ) {
    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';
    $ids = array();
    foreach ( (array) $rows as $c ) if ( (int) $c->id > 0 ) $ids[ (int) $c->id ] = true;
    $tong = array(); $hom_nay = array();
    if ( $ids ) {
        $in = implode( ',', array_keys( $ids ) );
        foreach ( (array) $wpdb->get_results(
            "SELECT campaign_id, COUNT(*) AS n FROM {$p}shortlink_visits
             WHERE campaign_id IN ($in) AND (step='verified' OR customer_paid=1)
             GROUP BY campaign_id" ) as $r ) $tong[ (int) $r->campaign_id ] = (int) $r->n;
        $kn = sitetop_khoang_ngay( $ngay );
        foreach ( (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT campaign_id, COUNT(*) AS n FROM {$p}shortlink_visits
             WHERE campaign_id IN ($in) AND created_at >= %s AND created_at < %s AND (step='verified' OR customer_paid=1)
             GROUP BY campaign_id", $kn[0], $kn[1] ) ) as $r ) $hom_nay[ (int) $r->campaign_id ] = (int) $r->n;
    }
    foreach ( (array) $rows as $c ) {
        $c->total_completed = $tong[ (int) $c->id ] ?? 0;
        $c->today_views     = $hom_nay[ (int) $c->id ] ?? 0;
    }
    if ( function_exists( 'sitetop_dc_chay_cong_vao_camp' ) ) sitetop_dc_chay_cong_vao_camp( $rows ); // + lượt admin điều chỉnh Đã chạy (15/11/2026)
    if ( function_exists( 'sitetop_dc_hn_cong_vao_camp' ) ) sitetop_dc_hn_cong_vao_camp( $rows, $ngay ); // + view hôm nay điều chỉnh
}

/* Biểu đồ 30 ngày của trang khách: [{date:'d/m', views, spent}] — y hệt vòng 30 ngày cũ, nhưng 2 truy vấn gộp thay cho 60,
   giữ 5 phút mỗi khách (khách tải lại liên tục không tính lại). */
function sitetop_bieu_do_khach( $customer_id, $bay_gio ) {
    $customer_id = (int) $customer_id;
    $ngay = array();
    for ( $i = 29; $i >= 0; $i-- ) $ngay[] = date( 'Y-m-d', strtotime( "-{$i} days", (int) $bay_gio ) );
    $tu  = sitetop_khoang_ngay( $ngay[0] );
    $den = sitetop_khoang_ngay( $ngay[29] );
    $so = sitetop_so_lieu_admin( 'kh_bd_' . $customer_id . '_' . $ngay[29], 300, function () use ( $customer_id, $tu, $den ) {
        global $wpdb;
        $p = $wpdb->prefix . 'sitetop_';
        $views = array(); $spent = array();
        $cids = sitetop_camp_ids_cua_khach( $customer_id );
        if ( $cids ) {
            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT DATE(created_at) AS d, COUNT(*) AS n FROM {$p}shortlink_visits
                 WHERE campaign_id IN (" . implode( ',', $cids ) . ") AND created_at >= %s AND created_at < %s AND (step='verified' OR customer_paid=1)
                 GROUP BY DATE(created_at)", $tu[0], $den[1] ) ) as $r ) $views[ $r->d ] = (int) $r->n;
        }
        foreach ( (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(created_at) AS d, GREATEST(0, -COALESCE(SUM(amount),0)) AS s FROM {$p}customer_transactions
             WHERE customer_id=%d AND type='campaign_view' AND created_at >= %s AND created_at < %s
             GROUP BY DATE(created_at)", $customer_id, $tu[0], $den[1] ) ) as $r ) $spent[ $r->d ] = (float) $r->s;
        return array( 'v' => $views, 's' => $spent );
    } );
    $chart = array();
    $dc_bd = function_exists( 'sitetop_dc_bd_cua_khach' ) ? sitetop_dc_bd_cua_khach( $customer_id ) : array(); // + lượt admin tăng/giảm theo ngày sửa (15/11/2026), ngoài bộ đệm
    foreach ( $ngay as $d ) {
        $chart[] = array( 'date' => date( 'd/m', strtotime( $d ) ), 'views' => max( 0, (int) ( $so['v'][ $d ] ?? 0 ) + (int) ( $dc_bd[ $d ] ?? 0 ) ), 'spent' => (float) ( $so['s'][ $d ] ?? 0 ) );
    }
    return $chart;
}

add_action('wp_ajax_sitetop_admin_chart_data', 'sitetop_ajax_admin_chart_data');
function sitetop_ajax_admin_chart_data() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;

    $month = sanitize_text_field($_POST['month'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        $month = date('Y-m', strtotime(sitetop_current_time()));
    }
    $year = (int) substr($month, 0, 4);
    $mon  = (int) substr($month, 5, 2);
    $days_in_month = cal_days_in_month(CAL_GREGORIAN, $mon, $year);

    // Range-based WHERE (uses created_at index, no DATE() wrapper)
    $range_start = "$month-01 00:00:00";
    $next_mon = $mon < 12 ? $year . '-' . sprintf('%02d', $mon + 1) : ($year + 1) . '-01';
    $range_end = "$next_mon-01 00:00:00";

    /* CHẾ ĐỘ USD (06/10/2026): tiền user lưu bằng USD, tiền khách vẫn VNĐ. Màn này SO hai bên
       (doanh thu = khách trả − user kiếm, biểu đồ vẽ chung một trục) nên quy tiền user về VNĐ
       theo tỷ giá admin cài; số USD gửi kèm để hiển thị. Chế độ VNĐ: $_R = 1, y hệt cũ. */
    $_usd = function_exists( 'sitetop_che_do_usd' ) && sitetop_che_do_usd();
    $_R   = $_usd ? sitetop_usd_rate() : 1;

    // Single query for daily chart + monthly totals (JOIN for price_per_view)
    /* Quét cả tháng (hàng trăm nghìn lượt) — giữ kết quả: tháng đang chạy 5 phút, tháng đã qua 6 giờ (11/10/2026). */
    $_thang_nay = ( $month === date( 'Y-m', strtotime( sitetop_current_time() ) ) );
    $daily = sitetop_so_lieu_admin( 'chart_' . $month . '_' . md5( (string) $_R ), $_thang_nay ? 300 : 21600, function () use ( $wpdb, $p, $_R, $range_start, $range_end ) { return $wpdb->get_results($wpdb->prepare(
        "SELECT DATE(v.created_at) as d,
                COUNT(*) as total_visits,
                SUM(v.step='verified' OR v.customer_paid=1) as verified,
                COALESCE(SUM(CASE WHEN v.customer_paid=1 THEN COALESCE(kc.price_per_view, v.reward_amount * {$_R}) ELSE 0 END),0) as customer_paid_amount,
                COALESCE(SUM(CASE WHEN v.reward_paid=1 THEN v.reward_amount ELSE 0 END),0) as user_earned
         FROM {$p}shortlink_visits v
         LEFT JOIN {$p}keyword_campaigns kc ON kc.id = v.campaign_id
         WHERE v.created_at >= %s AND v.created_at < %s
         GROUP BY DATE(v.created_at)
         ORDER BY d ASC",
        $range_start, $range_end
    )); } );
    if ( ! is_array( $daily ) ) $daily = array();

    // Build daily data + accumulate monthly totals from same result
    $data = array();
    $map = array();
    $sum_visits = 0; $sum_verified = 0; $sum_user_earned = 0;
    foreach ($daily as $row) {
        $map[$row->d] = $row;
        $sum_visits += (int)$row->total_visits;
        $sum_verified += (int)$row->verified;
        $sum_user_earned += (float)$row->user_earned;
    }
    for ($i = 1; $i <= $days_in_month; $i++) {
        $d = sprintf('%s-%02d', $month, $i);
        $row = $map[$d] ?? null;
        $data[] = array(
            'date'          => $d,
            'total_visits'  => $row ? (int)$row->total_visits : 0,
            'verified'      => $row ? (int)$row->verified : 0,
            'customer_paid' => $row ? (float)$row->customer_paid_amount : 0,
            'user_earned'   => $row ? (float)$row->user_earned * $_R : 0,   // VNĐ (quy đổi) để vẽ chung trục
        );
    }

    // 3 lightweight queries for summary (range-based, uses indexes)
    $customer_paid_total = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT GREATEST(0, -COALESCE(SUM(amount),0)) FROM {$p}customer_transactions
         WHERE type='campaign_view' AND created_at >= %s AND created_at < %s",
        $range_start, $range_end
    ));

    $deposits_total = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(amount + bonus_amount),0) FROM {$p}customer_deposits
         WHERE status='approved' AND created_at >= %s AND created_at < %s",
        $range_start, $range_end
    ));

    $withdrawals_total = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM {$p}withdrawals
         WHERE status IN ('completed','approved') AND created_at >= %s AND created_at < %s",
        $range_start, $range_end
    ));

    $new_users = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s AND user_registered < %s",
        $range_start, $range_end
    ));

    wp_send_json_success(array(
        'daily'   => $data,
        'summary' => array(
            'total_visits'     => $sum_visits,
            'verified'         => $sum_verified,
            'customer_paid'    => $customer_paid_total,
            'user_earned'      => $sum_user_earned * $_R,                          // VNĐ (quy đổi)
            'user_earned_usd'  => $_usd ? $sum_user_earned : null,
            'platform_revenue' => $customer_paid_total - $sum_user_earned * $_R,   // VNĐ − VNĐ
            'deposits'         => $deposits_total,
            'withdrawals'      => $withdrawals_total * $_R,                        // VNĐ (quy đổi)
            'withdrawals_usd'  => $_usd ? $withdrawals_total : null,
            'new_users'        => $new_users,
        ),
    ));
}

// Campaign CRUD
add_action('wp_ajax_sitetop_admin_create_campaign', 'sitetop_ajax_admin_create_campaign');
function sitetop_ajax_admin_create_campaign() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $result = sitetop_create_keyword_campaign($_POST);
    if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
    wp_send_json_success(array('campaign_id'=>$result));
}

add_action('wp_ajax_sitetop_admin_update_campaign', 'sitetop_ajax_admin_update_campaign');
function sitetop_ajax_admin_update_campaign() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $id = absint($_POST['campaign_id']??0);
    if (!$id) wp_send_json_error('Missing ID');

    // Screenshot URLs (already uploaded to ImgBB via AJAX)
    // Vị trí trang Google: kẹp 1–10 ngay tại đây, không tin số client gửi lên.
    if (isset($_POST['serp_page'])) {
        $_POST['serp_page'] = max(1, min(10, intval($_POST['serp_page'])));
    }
    // Bắt gõ tay keyword: chỉ nhận đúng 0/1. Bảng định dạng dùng %d nên "5" sẽ lọt thành 5.
    if (isset($_POST['kw_bat_go_tay'])) {
        $_POST['kw_bat_go_tay'] = ($_POST['kw_bat_go_tay'] === '1') ? 1 : 0;
    }
    // Không yêu cầu chuyển động: cũng chỉ nhận đúng 0/1 (bảng định dạng dùng %d).
    if (isset($_POST['khong_doi_cd'])) {
        $_POST['khong_doi_cd'] = ($_POST['khong_doi_cd'] === '1') ? 1 : 0;
    }
    // Cầu nối: cho sitetop.one nhận camp — cũng chỉ nhận đúng 0/1.
    if (isset($_POST['cho_phep_nguon'])) {
        $_POST['cho_phep_nguon'] = ($_POST['cho_phep_nguon'] === '1') ? 1 : 0;
    }
    foreach (array('screenshot_desktop_url', 'screenshot_mobile_url', 'nocode_screenshot_url', 'step2_image_url', 'step2_target_url') as $col) {
        if (!empty($_POST[$col])) {
            $_POST[$col] = esc_url_raw($_POST[$col]);
        }
    }

    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $camp = $wpdb->get_row($wpdb->prepare(
        "SELECT kc.*, co.task_type FROM {$p}keyword_campaigns kc LEFT JOIN {$p}customer_orders co ON co.id=kc.order_id WHERE kc.id=%d", $id));

    // Danh sách URL đích: chuẩn hoá rồi mới cho đi tiếp. URL đầu tiên đồng bộ vào
    // target_url để mọi chỗ đang đọc target_url không lệch với danh sách.
    if (isset($_POST['destination_urls'])) {
        // Camp Direct được khai URL gọn "weba.com" (21/09/2026) — loại khác giữ nguyên.
        $dest = sitetop_sanitize_destination_urls($_POST['destination_urls'], ($camp->campaign_type ?? '') === 'traffic_direct');
        if ($dest['error']) wp_send_json_error($dest['error']);
        $_POST['destination_urls'] = wp_json_encode($dest['urls']);
        $_POST['target_url']       = $dest['urls'][0];
    }

    /* Giá custom chỉ nhận khi camp Chờ duyệt HOẶC Tạm dừng (26/09/2026 — chủ site yêu cầu
       mở thêm trạng thái Tạm dừng). Camp ĐANG CHẠY vẫn không cho đổi: lượt đang chạy dở sẽ
       bị trừ theo giá mới giữa chừng, khách không kịp biết. Tạm dừng thì không có lượt nào
       đang chạy nên đổi giá là an toàn — bật lại là chạy theo giá mới. */
    if (isset($_POST['price_per_view'])) {
        $posted_price = floatval($_POST['price_per_view']);
        $cho_sua_gia  = $camp && in_array( $camp->status, array( 'pending', 'paused' ), true );
        if (!$cho_sua_gia || $posted_price <= 0) {
            unset($_POST['price_per_view']);
        } else {
            $_POST['price_per_view'] = $posted_price;
        }
    }

    // Auto-calculate price_per_view and user_reward from settings — chỉ khi loại traffic/onsite
    // thật sự đổi, để không reset giá custom của camp ở những lần sửa field khác
    if (isset($_POST['traffic_type']) && $camp) {
        $task_type = $camp->task_type ?? 'keyword_search';
        $tt = sanitize_text_field($_POST['traffic_type']);
        $os = intval($_POST['onsite_time'] ?? $camp->onsite_time ?? 70);
        $type_changed = ($tt !== ($camp->traffic_type ?? '1step')) || ($os !== intval($camp->onsite_time ?? 70));
        if ($type_changed) {
            $price_key = ($task_type === 'keyword_search') ? 'keyword_price_' : 'direct_price_';
            $reward_key = ($task_type === 'keyword_search') ? 'keyword_user_' : 'direct_user_';
            $onsite_extra = array(70=>(int)sitetop_get_option('onsite_extra_70',0),80=>(int)sitetop_get_option('onsite_extra_80',100),90=>(int)sitetop_get_option('onsite_extra_90',200),100=>(int)sitetop_get_option('onsite_extra_100',300),120=>(int)sitetop_get_option('onsite_extra_120',400),150=>(int)sitetop_get_option('onsite_extra_150',500));
            if (!isset($_POST['price_per_view'])) {
                /* Giá riêng khách chủ camp (08/10/2026) — không có thì giá gốc như cũ. */
                $_POST['price_per_view'] = ( function_exists('sitetop_gia_co_ban_cho_khach') ? sitetop_gia_co_ban_cho_khach( (int) $camp->customer_id, $task_type, $tt ) : floatval(sitetop_get_option($price_key . $tt, 1200)) ) + ($onsite_extra[$os] ?? 0);
            }
            if (!isset($_POST['user_reward'])) {
                /* Gom về sitetop_user_reward_cho_camp() (06/10/2026): VNĐ ra đúng số cũ, USD ra USD/view. */
                $_POST['user_reward'] = sitetop_user_reward_cho_camp( $task_type, $tt, $os );
            }
        }
    }

    /* Camp gương nhận từ .one (cầu nối hai chiều 02/12/2026): Traffic/ngày admin nhập = HẠN RIÊNG của .net; cột ghi mức hiệu lực, .one không đổi. */
    if (function_exists('sitetop_cn_admin_sua_han_rieng')) sitetop_cn_admin_sua_han_rieng($id, $_POST);
    $result = sitetop_update_campaign($id, $_POST);
    if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
    if ($result === false) wp_send_json_error('Update failed');

    // Sync giá hiển thị trên order khi giá campaign thay đổi (mirror customer-campaign-ajax.php)
    if (isset($_POST['price_per_view']) && $camp && !empty($camp->order_id)) {
        $wpdb->update("{$p}customer_orders",
            array('price_per_task' => floatval($_POST['price_per_view']), 'updated_at' => sitetop_current_time()),
            array('id' => $camp->order_id));
    }

    // Ghi chú admin: lưu riêng ở wp_options, không qua sitetop_update_campaign (14/11/2026).
    if (isset($_POST['ghi_chu'])) sitetop_ghi_chu_camp_luu($id, $_POST['ghi_chu']);

    /* Trả kèm dữ liệu camp SAU khi lưu (11/10/2026): JS vẽ lại dòng ngay, khỏi gọi thêm sitetop_admin_get_campaign —
       thêm một lượt khởi động WordPress ~1–1,5 giây, lại hay dính 503 khi CSDL chạm trần kết nối. */
    wp_send_json_success(array('camp' => sitetop_admin_camp_du_lieu($id)));
}

add_action('wp_ajax_sitetop_admin_get_campaigns', 'sitetop_ajax_admin_get_campaigns');

// Get single campaign detail (admin)
add_action('wp_ajax_sitetop_admin_get_campaign', 'sitetop_ajax_admin_get_campaign');
function sitetop_ajax_admin_get_campaign() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $id = absint($_POST['campaign_id'] ?? 0);
    if (!$id) wp_send_json_error('Missing ID');
    $d = sitetop_admin_camp_du_lieu($id);
    if (!$d) wp_send_json_error('Not found');
    wp_send_json_success($d);
}

/* GHI CHÚ ADMIN cho từng camp (14/11/2026, chủ site: "ghi chú lại cho dễ nhớ"). CHỈ admin thấy.
   KHÔNG lưu vào bảng keyword_campaigns: trang khách đọc nguyên hàng camp (SELECT kc.* trong
   customer-campaign-ajax.php) nên thêm cột là ghi chú lộ sang khách. Lưu ở wp_options, mỗi camp một
   dòng 'sitetop_ghi_chu_camp_<id>', autoload = no (không nạp vào mọi request). Tối đa 1000 ký tự. */
function sitetop_ghi_chu_camp_lay( $id ) {
    return (string) get_option( 'sitetop_ghi_chu_camp_' . (int) $id, '' );
}
function sitetop_ghi_chu_camp_luu( $id, $txt ) {
    $id  = (int) $id; if ( $id <= 0 ) return;
    $txt = trim( sanitize_textarea_field( wp_unslash( (string) $txt ) ) );
    if ( function_exists( 'mb_substr' ) ) $txt = mb_substr( $txt, 0, 1000 ); else $txt = substr( $txt, 0, 1000 );
    if ( $txt === '' ) { delete_option( 'sitetop_ghi_chu_camp_' . $id ); return; }
    if ( get_option( 'sitetop_ghi_chu_camp_' . $id, null ) === null ) add_option( 'sitetop_ghi_chu_camp_' . $id, $txt, '', 'no' );
    else update_option( 'sitetop_ghi_chu_camp_' . $id, $txt, false );
}
/* Lưu RIÊNG ghi chú từ ô ghi chú ngay trên dòng camp (chủ site: "camp đang chạy vẫn ghi chú được").
   Không đi qua sitetop_update_campaign → không vướng chốt giá/URL/trạng thái nào; camp ở trạng thái nào cũng ghi được. */
add_action('wp_ajax_sitetop_admin_luu_ghi_chu_camp', function () {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $id = absint($_POST['campaign_id'] ?? 0);
    if (!$id) wp_send_json_error('Missing ID');
    sitetop_ghi_chu_camp_luu($id, $_POST['ghi_chu'] ?? '');
    wp_send_json_success(array('ghi_chu' => sitetop_ghi_chu_camp_lay($id)));
});
/* Ghi chú của nhiều camp trong MỘT câu truy vấn (cho bảng danh sách). */
function sitetop_ghi_chu_camp_nhieu( $ids ) {
    $ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
    if ( ! $ids ) return array();
    global $wpdb;
    $ten = array(); foreach ( $ids as $i ) $ten[] = $wpdb->prepare( '%s', 'sitetop_ghi_chu_camp_' . $i );
    $out = array();
    foreach ( (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', $ten ) . ")" ) as $r ) {
        $out[ (int) substr( $r->option_name, strlen( 'sitetop_ghi_chu_camp_' ) ) ] = (string) $r->option_value;
    }
    return $out;
}

/* Dữ liệu một camp cho modal sửa + dòng bảng của admin. Dùng chung cho "lấy camp" và phản hồi "lưu camp"
   (11/10/2026: lưu xong trả kèm luôn, JS khỏi gọi thêm một request). null nếu không có camp. */
function sitetop_admin_camp_du_lieu($id) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $c = $wpdb->get_row($wpdb->prepare(
        "SELECT kc.*, co.task_type, co.customer_username FROM {$p}keyword_campaigns kc
         LEFT JOIN {$p}customer_orders co ON co.id = kc.order_id WHERE kc.id=%d", (int) $id
    ));
    if (!$c) return null;
    $_la_guong = function_exists('sitetop_cn_la_camp_nguon') && sitetop_cn_la_camp_nguon($c);   // camp nhận từ .one (02/12/2026)
    if ($_la_guong && function_exists('sitetop_cn_han_rieng_cua') && sitetop_cn_han_rieng_cua($c->id) > 0) $c->daily_traffic = sitetop_cn_han_rieng_cua($c->id);
    return array(
        'id'=>$c->id, 'title'=>$c->title, 'keyword'=>$c->keyword, 'target_url'=>$c->target_url,
        'destination_urls'=>sitetop_campaign_destinations($c),
        'task_type'=>$c->task_type??'keyword_search', 'traffic_type'=>$c->traffic_type,
        'onsite_time'=>$c->onsite_time, 'price_per_view'=>$c->price_per_view,
        'user_reward'=>$c->user_reward, 'daily_traffic'=>$c->daily_traffic, 'quantity'=>$c->quantity,
        'status'=>$c->status, 'customer_username'=>$c->customer_username,
        'gia_khach'=>function_exists('sitetop_bang_gia_cho_khach') ? sitetop_bang_gia_cho_khach((int)$c->customer_id) : null, // bảng giá của khách chủ camp cho modal (08/10/2026)
        'screenshot_desktop_url'=>$c->screenshot_desktop_url, 'screenshot_mobile_url'=>$c->screenshot_mobile_url,
        'fixed_code'=>$c->fixed_code??'', 'nocode_screenshot_url'=>$c->nocode_screenshot_url??'',
        // Hàm này KHÔNG trả kc.* mà liệt kê từng trường — thiếu trường nào là modal sửa
        // không nhận được trường đó, hiện "Chưa có", rồi lần lưu sau ghi đè rỗng lên DB.
        'step2_image_url'=>$c->step2_image_url??'', 'step2_target_url'=>$c->step2_target_url??'',
        'kw_bat_go_tay'=>(int)($c->kw_bat_go_tay ?? 0),
        'khong_doi_cd'=>(int)($c->khong_doi_cd ?? 0),
        'cho_phep_nguon'=>(int)($c->cho_phep_nguon ?? 0),
        'serp_page'=>(int)($c->serp_page ?? 1),
        'completed'=>(int)($c->completed ?? 0),   // ô Số ngày: "đã chạy x lượt · còn ≈ y ngày" (14/11/2026)
        'ghi_chu'=>function_exists('sitetop_ghi_chu_camp_lay') ? sitetop_ghi_chu_camp_lay($c->id) : '', // ghi chú admin (14/11/2026)
        'la_guong'=>$_la_guong ? 1 : 0,   // camp nhận từ .one — khung sửa ẩn cờ "cho phép nhận" (02/12/2026)
    );
}

// Update widget code status (Đã gắn / Chưa gắn widget.js trên web đích)
add_action('wp_ajax_sitetop_admin_update_widget_code_status', 'sitetop_ajax_admin_update_widget_code_status');
function sitetop_ajax_admin_update_widget_code_status() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $id = absint($_POST['campaign_id'] ?? 0);
    $status = sanitize_text_field($_POST['widget_code_status'] ?? '');
    if (!$id) wp_send_json_error('Missing ID');
    if (!in_array($status, array('attached','not_attached'))) wp_send_json_error('Invalid status');
    // Ensure column exists
    $col = $wpdb->get_results("SHOW COLUMNS FROM {$p}keyword_campaigns LIKE 'widget_code_status'");
    if (empty($col)) {
        $wpdb->query("ALTER TABLE {$p}keyword_campaigns ADD COLUMN widget_code_status varchar(20) NOT NULL DEFAULT 'not_attached' AFTER daily_traffic");
    }
    $wpdb->update("{$p}keyword_campaigns", array('widget_code_status' => $status), array('id' => $id));
    wp_send_json_success();
}

function sitetop_ajax_admin_get_campaigns() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $campaigns = sitetop_get_campaigns(array(
        'status'=>sanitize_text_field($_POST['status']??''),
        'search'=>sanitize_text_field($_POST['search']??''),
        'limit'=>absint($_POST['limit']??20), 'offset'=>absint($_POST['offset']??0),
    ));
    wp_send_json_success(array('campaigns'=>$campaigns));
}

// Withdrawal management
add_action('wp_ajax_sitetop_admin_process_withdrawal', 'sitetop_ajax_admin_process_withdrawal');
function sitetop_ajax_admin_process_withdrawal() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $result = sitetop_process_withdrawal(absint($_POST['withdrawal_id']??0), sanitize_text_field($_POST['new_status']??''), sanitize_text_field($_POST['admin_note']??''));
    if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
    wp_send_json_success();
}

/* ============================================================
   CHI TIẾT LỆNH RÚT (31/08/2026)
   Trả dữ liệu THẬT đã tạo ra số tiền của ĐÚNG lệnh rút đó, trong đúng kỳ đã chốt.
   Chỉ ĐỌC, không ghi gì, không đụng logic rút tiền.
   ============================================================ */

/** Đọc tên thiết bị + trình duyệt từ user agent. Cột browser_fingerprint có trong
 *  bảng nhưng chưa bao giờ được ghi, nên chỗ này chỉ dựa vào user_agent. */
function sitetop_ua_device( $ua ) {
    $ua = (string) $ua;
    if ( $ua === '' ) return array( 'os' => 'Không rõ', 'browser' => '', 'label' => 'Không rõ' );

    $os = 'Không rõ';
    if ( preg_match( '/Android\s*([\d.]+)/i', $ua, $m ) )                 $os = 'Android ' . $m[1];
    elseif ( stripos( $ua, 'Android' ) !== false )                          $os = 'Android';
    elseif ( preg_match( '/iPhone OS ([\d_]+)/i', $ua, $m ) )              $os = 'iPhone iOS ' . str_replace( '_', '.', $m[1] );
    elseif ( stripos( $ua, 'iPhone' ) !== false )                           $os = 'iPhone';
    elseif ( stripos( $ua, 'iPad' ) !== false )                             $os = 'iPad';
    elseif ( stripos( $ua, 'Windows NT 10' ) !== false )                    $os = 'Windows 10/11';
    elseif ( stripos( $ua, 'Windows' ) !== false )                          $os = 'Windows';
    elseif ( stripos( $ua, 'Mac OS X' ) !== false )                         $os = 'macOS';
    elseif ( stripos( $ua, 'Linux' ) !== false )                            $os = 'Linux';

    $br = '';
    if ( stripos( $ua, 'Edg/' ) !== false )        $br = 'Edge';
    elseif ( stripos( $ua, 'OPR/' ) !== false )    $br = 'Opera';
    elseif ( stripos( $ua, 'CriOS' ) !== false )   $br = 'Chrome';
    elseif ( stripos( $ua, 'Chrome' ) !== false )  $br = 'Chrome';
    elseif ( stripos( $ua, 'FxiOS' ) !== false || stripos( $ua, 'Firefox' ) !== false ) $br = 'Firefox';
    elseif ( stripos( $ua, 'Safari' ) !== false )  $br = 'Safari';

    return array( 'os' => $os, 'browser' => $br, 'label' => trim( $os . ( $br ? ' · ' . $br : '' ) ) );
}

/* ============================================================
   CHẤM CHẤT LƯỢNG NGUỒN CỦA MỘT KỲ RÚT — 03/10/2026, theo yêu cầu chủ site:
   nhìn bảng chi tiết là biết ngay nguồn nào chuẩn.

   BA DẤU, xếp theo độ mạnh đã đo trên .net ngày 03/10 (14 ngày, 34 tài khoản từ 1.000 lượt):

   1. TỶ LỆ KHAI TÊN MÁY GIẢ — mạnh nhất, tách sạch:
        nhóm bot đã soi tay  94,8% – 100%
        Hoanghieu123         39,9%   (tài khoản pha, nửa thật nửa công cụ)
        mọi tài khoản thật   0,0% – 4,4%
      Giữa 4,4% và 39,9% không có ai. Lấy mốc 5% và 20% là nằm gọn trong khoảng trống.

   2. SỐ KIỂU MÁY — dưới 10 thì cả sáu tài khoản dính (hai site) đều là bot, người thật
      thấp nhất 15. Chỉ xét khi kỳ đủ 500 lượt, kỳ bé thì con số này thấp là bình thường.

   3. IP TRÊN MỖI LƯỢT — bot 0,86–0,99 (gần như mỗi lượt một IP mới, dấu proxy dân cư).
      Dấu này YẾU: trongvipporo222 là người thật nhưng cũng 0,85. Nên chỉ để tham khảo,
      không tự đẩy kỳ xuống mức đỏ — chỉ thêm một dòng ghi chú.

   Chấm này KHÔNG tự duyệt hay tự chặn lệnh nào. Nó chỉ nói cho người duyệt biết nên nhìn
   kỹ chỗ nào.
   ============================================================ */
function sitetop_wd_cham_nguon( $tong_luot, $ua_gia, $so_ip, $so_thiet_bi ) {
    $pc  = $tong_luot > 0 ? round( 100 * $ua_gia / $tong_luot, 1 ) : 0;
    $ipl = $tong_luot > 0 ? round( $so_ip / $tong_luot, 2 ) : 0;

    /* Kỳ quá bé thì mọi tỷ lệ đều nhiễu — nói thẳng là chưa đủ dữ liệu, đừng chấm bừa. */
    if ( $tong_luot < 200 ) {
        return array(
            'muc'    => 'it',
            'nhan'   => 'Chưa đủ dữ liệu để chấm',
            'y'      => 'Kỳ này chỉ có ' . number_format( $tong_luot, 0, ',', '.' ) . ' lượt — quá ít để kết luận. Nhìn bằng mắt từng dòng bên dưới.',
            'dau'    => array(),
            'ua_pc'  => $pc,
            'ip_luot'=> $ipl,
        );
    }

    $dau = array();
    $dau[] = array(
        'ten'  => 'Khai tên máy giả',
        'so'   => $pc . '%',
        'muc'  => $pc > 20 ? 'xau' : ( $pc > 5 ? 'ngo' : 'dep' ),
        'giai' => $pc > 20 ? 'Chrome 110 trở lên mà vẫn khai đời Android — không thể có trên máy thật.'
                           : ( $pc > 5 ? 'Cao hơn mức thường thấy của người thật (dưới 5%).'
                                       : 'Nằm trong mức của lưu lượng người thật.' ),
    );
    $dau[] = array(
        'ten'  => 'Số kiểu máy',
        'so'   => (int) $so_thiet_bi,
        'muc'  => ( $so_thiet_bi < 10 && $tong_luot >= 500 ) ? 'xau' : 'dep',
        'giai' => ( $so_thiet_bi < 10 && $tong_luot >= 500 ) ? 'Chỉ vài kiểu máy trên cả kỳ — người thật đi nhiều đời máy khác nhau.'
                                                             : 'Đủ đa dạng.',
    );
    $dau[] = array(
        'ten'  => 'IP trên mỗi lượt',
        'so'   => number_format( $ipl, 2 ),
        'muc'  => $ipl >= 0.8 ? 'ngo' : 'dep',
        'giai' => $ipl >= 0.8 ? 'Gần như mỗi lượt một IP mới — dấu proxy. Dấu này yếu, người thật cũng có khi chạm mức này.'
                              : 'Bình thường.',
    );

    $xau = 0; $ngo = 0;
    foreach ( $dau as $d ) { if ( $d['muc'] === 'xau' ) $xau++; elseif ( $d['muc'] === 'ngo' ) $ngo++; }

    if ( $xau > 0 ) {
        $cham = array( 'muc' => 'xau', 'nhan' => 'Nghi lưu lượng giả lập',
                       'y'   => 'Có dấu nặng. Soi kỹ danh sách IP và thiết bị bên dưới trước khi duyệt.' );
    } elseif ( $ngo > 0 ) {
        $cham = array( 'muc' => 'ngo', 'nhan' => 'Cần soi thêm',
                       'y'   => 'Không có dấu nặng nhưng có chỗ lệch so với nguồn thường.' );
    } else {
        $cham = array( 'muc' => 'dep', 'nhan' => 'Nguồn chuẩn',
                       'y'   => 'Cả ba dấu đều nằm trong mức của lưu lượng người thật.' );
    }
    $cham['dau']     = $dau;
    $cham['ua_pc']   = $pc;
    $cham['ip_luot'] = $ipl;
    return $cham;
}

/**
 * @param int    $uid          user
 * @param string $period_start mốc mở kỳ (loại trừ)
 * @param string $period_end   mốc chốt kỳ (bao gồm)
 */
function sitetop_wd_period_detail( $uid, $period_start, $period_end ) {
    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';

    /* Lấy MỌI lượt trong kỳ, không chỉ lượt được trả tiền — admin cần thấy cả lượt
       hỏng để hiểu vì sao tỷ lệ hoàn thành như vậy. */
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT v.id, v.created_at, v.code_shown_at, v.verified_at, v.completion_time,
                v.ip_address, v.original_ip, v.ip_changed, v.user_agent, v.step,
                v.reward_paid, v.reward_amount, v.is_bypass, v.ip_limit_exceeded,
                v.adblock_detected, v.skip_reasons,
                kc.title AS camp_title, kc.traffic_type, kc.campaign_type,
                us.code AS sl_code
           FROM {$p}shortlink_visits v
           LEFT JOIN {$p}keyword_campaigns kc ON kc.id = v.campaign_id
           LEFT JOIN {$p}user_shortlinks  us ON us.id = v.shortlink_id
          WHERE v.user_id = %d AND v.created_at > %s AND v.created_at <= %s
          ORDER BY v.created_at ASC",
        $uid, $period_start, $period_end
    ) );

    $ip_map = array(); $dev_map = array(); $tasks = array();
    $tong_tien = 0.0; $so_tra_tien = 0; $ua_gia = 0;
    $tt_labels = array( '1step' => '1 bước', '2step' => '2 bước', 'nocode' => 'Mã cố định' );

    foreach ( (array) $rows as $r ) {
        $paid   = (int) $r->reward_paid === 1;
        $tien   = $paid ? (float) $r->reward_amount : 0.0;
        $ip     = $r->ip_address ?: '—';
        $dev    = sitetop_ua_device( $r->user_agent );

        if ( $paid ) { $tong_tien += $tien; $so_tra_tien++; }
        if ( function_exists( 'sitetop_ua_chrome_gia' ) && sitetop_ua_chrome_gia( $r->user_agent ) ) $ua_gia++;

        if ( ! isset( $ip_map[ $ip ] ) ) {
            $ip_map[ $ip ] = array( 'ip' => $ip, 'luot' => 0, 'tra_tien' => 0, 'tien' => 0.0,
                                    'dau' => $r->created_at, 'cuoi' => $r->created_at, 'thiet_bi' => array() );
        }
        $ip_map[ $ip ]['luot']++;
        if ( $paid ) { $ip_map[ $ip ]['tra_tien']++; $ip_map[ $ip ]['tien'] += $tien; }
        $ip_map[ $ip ]['cuoi'] = $r->created_at;
        $ip_map[ $ip ]['thiet_bi'][ $dev['label'] ] = 1;

        if ( ! isset( $dev_map[ $dev['label'] ] ) ) {
            $dev_map[ $dev['label'] ] = array( 'ten' => $dev['label'], 'os' => $dev['os'],
                                               'trinh_duyet' => $dev['browser'], 'luot' => 0, 'tra_tien' => 0, 'ip' => array() );
        }
        $dev_map[ $dev['label'] ]['luot']++;
        if ( $paid ) $dev_map[ $dev['label'] ]['tra_tien']++;
        $dev_map[ $dev['label'] ]['ip'][ $ip ] = 1;

        // Lý do không được trả tiền — đọc từ skip_reasons, dịch sang tiếng Việt
        $ly_do = '';
        if ( ! $paid ) {
            if ( (int) $r->ip_limit_exceeded === 1 )      $ly_do = 'IP đã hết hạn mức ngày';
            elseif ( (int) $r->is_bypass === 1 )          $ly_do = 'Chưa đủ thời gian onsite';
            elseif ( $r->step !== 'verified' )            $ly_do = 'Chưa hoàn thành';
            else                                          $ly_do = 'Không đủ điều kiện';
        }

        $tasks[] = array(
            'id'        => (int) $r->id,
            'bat_dau'   => $r->created_at,
            'hien_ma'   => $r->code_shown_at,
            'hoan_thanh'=> $r->verified_at,
            'giay'      => (int) $r->completion_time,
            'camp'      => $r->camp_title ?: '—',
            'loai'      => $tt_labels[ $r->traffic_type ] ?? ( $r->traffic_type ?: '—' ),
            'shortlink' => $r->sl_code ?: '—',
            'ip'        => $ip,
            'doi_ip'    => (int) $r->ip_changed === 1,
            'thiet_bi'  => $dev['label'],
            'tra_tien'  => $paid,
            'tien'      => $tien,
            'ly_do'     => $ly_do,
        );
    }

    foreach ( $ip_map as $k => $v ) {
        $ip_map[ $k ]['thiet_bi'] = implode( ', ', array_keys( $v['thiet_bi'] ) );
    }
    foreach ( $dev_map as $k => $v ) {
        $dev_map[ $k ]['so_ip'] = count( $v['ip'] );
        unset( $dev_map[ $k ]['ip'] );
    }
    /* Tách làm hai câu lệnh: usort nhận tham chiếu nên KHÔNG truyền được biểu thức gán. */
    $ip_map  = array_values( $ip_map );
    $dev_map = array_values( $dev_map );
    usort( $ip_map,  function( $a, $b ) { return $b['luot'] <=> $a['luot']; } );
    usort( $dev_map, function( $a, $b ) { return $b['luot'] <=> $a['luot']; } );

    $cham = sitetop_wd_cham_nguon( count( $tasks ), $ua_gia, count( $ip_map ), count( $dev_map ) );

    return array(
        'tong_luot'    => count( $tasks ),
        'so_tra_tien'  => $so_tra_tien,
        'ua_gia'       => $ua_gia,
        'ua_gia_pc'    => $tasks ? round( 100 * $ua_gia / count( $tasks ), 1 ) : 0,
        'ip_tren_luot' => $tasks ? round( count( $ip_map ) / count( $tasks ), 2 ) : 0,
        'cham'         => $cham,
        'tong_tien'    => round( $tong_tien, 2 ),
        'so_ip'        => count( $ip_map ),
        'so_thiet_bi'  => count( $dev_map ),
        'moc_dau'      => $tasks ? $tasks[0]['bat_dau'] : null,
        'moc_cuoi'     => $tasks ? end( $tasks )['bat_dau'] : null,
        'ips'          => $ip_map,
        'thiet_bi'     => $dev_map,
        'nhiem_vu'     => $tasks,
    );
}

// Helper: compute fraud stats for user trong period (default all-time)
// Trả array 18 keys + extras: views, paid_views, clicks, risk_reasons, total_earned,
// completion_rate, completion_fit, ip_conc_fit, risk_level, bypass, change_ip, max_ip,
// adblock, ip_over_3, top_ips, sources, top_referers, shortlinks (+ risk_label, risk_score,
// unique_paid_ips, self_click_count, has_utm để frontend dùng).
/* 27/11/2026 — Khung "Kiểm tra gian lận" (tab Rút tiền) chạy ~20 câu theo user + kỳ.
   MariaDB tự chọn ghép hai chỉ mục lẻ (user_id ∩ reward_paid) thay vì chỉ mục gộp
   idx_user_date_paid (user_id, created_at, reward_paid) dù đã ANALYZE — đo trên production:
   0,168s → 0,034s (user 12.546 lượt), 0,138s → 0,004s (user 1.333 lượt) khi ép chỉ mục.
   Chỉ gắn gợi ý khi chỉ mục CÓ THẬT (FORCE INDEX tên không tồn tại = lỗi SQL, hỏng cả khung). */
if ( ! function_exists( 'sitetop_goi_y_chi_muc_user' ) ) {
    function sitetop_goi_y_chi_muc_user() {
        static $co = null;
        if ( $co === null ) {
            global $wpdb;
            $co = (bool) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM information_schema.STATISTICS
                  WHERE table_schema = DATABASE() AND table_name = %s AND index_name = 'idx_user_date_paid'",
                $wpdb->prefix . 'sitetop_shortlink_visits' ) );
        }
        return $co ? ' FORCE INDEX (idx_user_date_paid)' : '';
    }
}

function sitetop_compute_user_fraud_stats($uid, $period_start = '1970-01-01 00:00:00', $period_end = null) {
    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';
    $hint = sitetop_goi_y_chi_muc_user();
    if ($period_end === null) {
        $period_end = function_exists('sitetop_current_time') ? sitetop_current_time() : current_time('mysql');
    }

    // Detect UTM column
    $has_utm = (bool) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'utm_source'",
        $wpdb->prefix . 'sitetop_shortlink_visits'
    ));

    // Classify referer (PHP version, mirror frontend logic)
    $classify_referer = function($referer) {
        if (empty($referer)) return 'Trực tiếp';
        $host = strtolower(parse_url($referer, PHP_URL_HOST) ?: '');
        if ($host === '') return 'Khác';
        $is_host = function($h, $needles) {
            foreach ((array)$needles as $n) {
                if ($h === $n || substr($h, -strlen($n)-1) === '.'.$n) return true;
            }
            return false;
        };
        if (preg_match('/^(.+\.)?google\.[a-z.]+$/', $host)) return 'Google';
        if ($is_host($host, ['facebook.com','fb.com','fb.me'])) return 'Facebook';
        if ($is_host($host, ['twitter.com','x.com','t.co'])) return 'Twitter/X';
        if ($is_host($host, ['youtube.com','youtu.be'])) return 'YouTube';
        if ($is_host($host, 'tiktok.com')) return 'TikTok';
        if ($is_host($host, 'instagram.com')) return 'Instagram';
        if ($is_host($host, ['telegram.org','telegram.me','t.me'])) return 'Telegram';
        if ($is_host($host, ['zalo.me','zalo.vn','zaloapp.com'])) return 'Zalo';
        if ($is_host($host, 'reddit.com')) return 'Reddit';
        if ($is_host($host, 'bing.com')) return 'Bing';
        $self_host = strtolower(parse_url(home_url(), PHP_URL_HOST) ?: '');
        if ($self_host && ($host === $self_host || substr($host, -strlen($self_host)-1) === '.'.$self_host)) return 'Nội bộ';
        return preg_replace('/^www\./', '', $host);
    };

    // Period-scoped counters
    $clicks = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    $views = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND (step='verified' OR customer_paid=1)
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    $paid_views = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND reward_paid=1
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    $completion_rate = $clicks > 0 ? round($paid_views / $clicks * 100, 1) : 0;

    $change_ip = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND ip_changed=1
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    $bypass = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND is_bypass=1
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    $adblock = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND adblock_detected=1
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    $max_ip = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND ip_limit_exceeded=1
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    $ip_over_3 = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM (
            SELECT ip_address, COUNT(*) as cnt
            FROM {$p}shortlink_visits{$hint}
            WHERE user_id=%d AND reward_paid=1
            AND created_at > %s AND created_at <= %s
            GROUP BY ip_address HAVING cnt > 3
        ) t", $uid, $period_start, $period_end));

    $unique_paid_ips = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(DISTINCT ip_address) FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND reward_paid=1
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    // Self-click
    $self_host = parse_url(home_url(), PHP_URL_HOST) ?: '';
    $self_host = preg_replace('/^www\./', '', strtolower($self_host));
    $self_click_count = 0;
    if ($self_host !== '') {
        $patterns = array(
            '%//' . $self_host . '/user%',     '%.' . $self_host . '/user%',
            '%//' . $self_host . '/customer%', '%.' . $self_host . '/customer%',
            '%//' . $self_host . '/wp-admin%', '%.' . $self_host . '/wp-admin%',
        );
        $or = implode(' OR ', array_fill(0, count($patterns), 'referer LIKE %s'));
        $params = array_merge(array($uid, $period_start, $period_end), $patterns);
        $self_click_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$p}shortlink_visits{$hint}
             WHERE user_id=%d AND reward_paid=1
             AND created_at > %s AND created_at <= %s
             AND ($or)",
            $params));
    }

    // Sybil signal 1: device fingerprint shared across multiple accounts.
    // Among fingerprints THIS user used, the max number of distinct accounts sharing any of
    // them. >1 => same physical device logged into multiple publisher accounts. (canvas_hash
    // is client-spoofable, so this catches naive farmers; combine with IP signal below.)
    $shared_device_accounts = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(MAX(c),0) FROM (
            SELECT COUNT(DISTINCT df2.user_id) AS c
            FROM {$p}device_fingerprints df1
            INNER JOIN {$p}device_fingerprints df2 ON df1.fingerprint = df2.fingerprint
            WHERE df1.user_id = %d
            GROUP BY df1.fingerprint
        ) t",
        $uid ));

    // Sybil signal 2: distinct paid accounts sharing an IP this user earned from (server-side,
    // NOT spoofable by the client). High => account-farm behind one IP. NAT/CGNAT can legitimately
    // have a few, so thresholds below are conservative.
    $accounts_per_ip = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(MAX(c),0) FROM (
            SELECT COUNT(DISTINCT user_id) AS c
            FROM {$p}shortlink_visits
            WHERE reward_paid=1 AND created_at > %s AND created_at <= %s
            AND ip_address IN (
                SELECT ip_address FROM (
                    SELECT DISTINCT ip_address FROM {$p}shortlink_visits{$hint}
                    WHERE user_id=%d AND reward_paid=1 AND created_at > %s AND created_at <= %s
                ) my_ips
            )
            GROUP BY ip_address
        ) t",
        $period_start, $period_end, $uid, $period_start, $period_end ));

    /* Bypass có chủ đích trong kỳ — DÙNG CHUNG bộ dấu với cột "Đánh giá" ở bảng Lệnh rút
       (sitetop_wd_dieu_kien_bypass), để hai chỗ không bao giờ nói hai con số khác nhau. */
    $dk_bp = sitetop_wd_dieu_kien_bypass();
    $bp_row = $wpdb->get_row($wpdb->prepare(
        "SELECT COALESCE(SUM({$dk_bp['ngia']}),0) AS ngia, COALESCE(SUM({$dk_bp['tua']}),0) AS tua,
                COALESCE(SUM({$dk_bp['ex']}),0) AS ex, COALESCE(SUM({$dk_bp['ex']} AND v.reward_paid = 1),0) AS ex_tt
           FROM {$p}shortlink_visits v{$hint}
          WHERE v.user_id=%d AND v.created_at > %s AND v.created_at <= %s",
        $uid, $period_start, $period_end));
    $bp_ngia = (int) ( $bp_row->ngia ?? 0 );
    $bp_tua  = (int) ( $bp_row->tua  ?? 0 );
    $bp_ex   = (int) ( $bp_row->ex   ?? 0 );   // 09/12: lượt widget bị gọi từ example.com/.org/.net
    $bp_ex_tt = (int) ( $bp_row->ex_tt ?? 0 );

    // Earned from transactions
    $total_earned = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM {$p}transactions
         WHERE user_id=%d AND type='shortlink_reward'
         AND created_at > %s AND created_at <= %s",
        $uid, $period_start, $period_end));

    // Top IPs
    $top_ips = $wpdb->get_results($wpdb->prepare(
        "SELECT ip_address, COUNT(*) as cnt, COALESCE(SUM(reward_amount),0) as earned
         FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND reward_paid=1
         AND created_at > %s AND created_at <= %s
         GROUP BY ip_address ORDER BY cnt DESC LIMIT 1000",
        $uid, $period_start, $period_end));

    // Source badges
    $sources_raw = $wpdb->get_results($wpdb->prepare(
        "SELECT referer, COUNT(*) as cnt
         FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND reward_paid=1
         AND created_at > %s AND created_at <= %s
         GROUP BY referer ORDER BY cnt DESC LIMIT 1000",
        $uid, $period_start, $period_end));
    $sources_map = array();
    foreach ($sources_raw as $r) {
        $label = $classify_referer($r->referer);
        if (!isset($sources_map[$label])) $sources_map[$label] = 0;
        $sources_map[$label] += (int)$r->cnt;
    }
    arsort($sources_map);

    // Top referer URLs (with UTM)
    $utm_select = $has_utm ? ', utm_source, utm_medium, utm_campaign' : '';
    $utm_group  = $has_utm ? ', utm_source, utm_medium, utm_campaign' : '';
    $top_referers = $wpdb->get_results($wpdb->prepare(
        "SELECT referer{$utm_select}, COUNT(*) as cnt, COALESCE(SUM(reward_amount),0) as earned
         FROM {$p}shortlink_visits{$hint}
         WHERE user_id=%d AND reward_paid=1
         AND created_at > %s AND created_at <= %s
         GROUP BY referer{$utm_group}
         ORDER BY cnt DESC LIMIT 1000",
        $uid, $period_start, $period_end));

    // Shortlinks
    $shortlinks = $wpdb->get_results($wpdb->prepare(
        "SELECT us.code, us.original_url, COUNT(*) as views, COALESCE(SUM(v.reward_amount),0) as earned
         FROM {$p}shortlink_visits v{$hint}
         INNER JOIN {$p}user_shortlinks us ON v.shortlink_id=us.id
         WHERE v.user_id=%d AND v.reward_paid=1
         AND v.created_at > %s AND v.created_at <= %s
         GROUP BY us.id, us.original_url ORDER BY views DESC LIMIT 1000",
        $uid, $period_start, $period_end));

    // Per-shortlink source breakdown
    $sl_refs_raw = $wpdb->get_results($wpdb->prepare(
        "SELECT us.code, v.referer, COUNT(*) as cnt
         FROM {$p}shortlink_visits v{$hint}
         INNER JOIN {$p}user_shortlinks us ON v.shortlink_id=us.id
         WHERE v.user_id=%d AND v.reward_paid=1
         AND v.created_at > %s AND v.created_at <= %s
         GROUP BY us.code, v.referer
         ORDER BY us.code, cnt DESC LIMIT 10000",
        $uid, $period_start, $period_end));
    $sl_sources_map = array();
    foreach ($sl_refs_raw as $r) {
        $label = $classify_referer($r->referer);
        if (!isset($sl_sources_map[$r->code])) $sl_sources_map[$r->code] = array();
        if (!isset($sl_sources_map[$r->code][$label])) {
            $sl_sources_map[$r->code][$label] = array('count' => 0, 'urls' => array());
        }
        $sl_sources_map[$r->code][$label]['count'] += (int)$r->cnt;
        if (count($sl_sources_map[$r->code][$label]['urls']) < 3 && !empty($r->referer)) {
            $sl_sources_map[$r->code][$label]['urls'][] = $r->referer;
        }
    }

    // IP concentration
    $ip_conc = $unique_paid_ips > 0 ? round(($ip_over_3 / $unique_paid_ips) * 100, 1) : 0;

    // Fit analysis
    if ($paid_views < 20) {
        $completion_fit = 'mẫu nhỏ, chưa đủ để đánh giá';
    } elseif ($completion_rate < 10) {
        $completion_fit = 'rất thấp — đáng nghi (vùng tự nhiên 30-90%)';
    } elseif ($completion_rate < 20) {
        $completion_fit = 'thấp — bất thường (vùng tự nhiên 30-90%)';
    } elseif ($completion_rate < 30) {
        $completion_fit = 'dưới trung bình (vùng tự nhiên 30-90%)';
    } elseif ($completion_rate <= 90) {
        $completion_fit = 'phù hợp (vùng tự nhiên 30-90%)';
    } elseif ($completion_rate <= 95) {
        $completion_fit = 'quá cao — bất thường (người dùng thật thường 50-80%)';
    } else {
        $completion_fit = 'cực cao — bot quá hoàn hảo (người dùng thật không đạt được)';
    }

    if ($unique_paid_ips < 20) {
        $ip_conc_fit = 'mẫu nhỏ, chưa đủ để đánh giá';
    } elseif ($ip_conc > 50) {
        $ip_conc_fit = "cực cao ({$ip_conc}% tổng IP) — đặc trưng trại bot";
    } elseif ($ip_conc > 25) {
        $ip_conc_fit = "vượt vùng tự nhiên ({$ip_conc}% tổng IP, ngưỡng ≤25%)";
    } else {
        $ip_conc_fit = "phù hợp ({$ip_conc}% tổng IP, vùng tự nhiên ≤25%)";
    }

    // Anomaly-based risk scoring
    $risk_score = 0;
    $risk_reasons = array();

    // 1. Completion rate
    if ($paid_views >= 20) {
        if ($completion_rate <= 10) {
            $risk_score += 4;
            $risk_reasons[] = "Tỷ lệ hoàn thành rất thấp: {$completion_rate}% (vùng tự nhiên 30-90%)";
        } elseif ($completion_rate < 20) {
            $risk_score += 2;
            $risk_reasons[] = "Tỷ lệ hoàn thành thấp: {$completion_rate}%";
        } elseif ($completion_rate < 30) {
            $risk_score += 1;
            $risk_reasons[] = "Tỷ lệ hoàn thành dưới trung bình: {$completion_rate}%";
        } elseif ($completion_rate > 90) {
            $risk_score += 1;
            $risk_reasons[] = "Tỷ lệ hoàn thành quá cao: {$completion_rate}% (>90% — đáng nghi bot, người dùng thật khó đạt)";
        }
    }

    // 2. Change IP %
    if ($paid_views >= 50) {
        $change_ratio = round(($change_ip / $paid_views) * 100, 1);
        if ($change_ratio > 30) {
            $risk_score += 4;
            $risk_reasons[] = "Change IP={$change_ip}/View={$paid_views} (tỷ lệ {$change_ratio}%) — đổi VPN/proxy liên tục";
        } elseif ($change_ratio > 15) {
            $risk_score += 2;
            $risk_reasons[] = "Change IP={$change_ip}/View={$paid_views} (tỷ lệ {$change_ratio}%) — cao bất thường";
        } elseif ($change_ratio > 7) {
            $risk_score += 1;
            $risk_reasons[] = "Change IP={$change_ip}/View={$paid_views} (tỷ lệ {$change_ratio}%) — hơi cao";
        }
    }

    // 3. Max IP %
    if ($paid_views >= 100) {
        $max_ratio = round(($max_ip / $paid_views) * 100, 1);
        if ($max_ratio > 30) {
            $risk_score += 2;
            $risk_reasons[] = "Max IP={$max_ip}/View={$paid_views} (tỷ lệ {$max_ratio}%) — quá nhiều IP đạt giới hạn ngày";
        } elseif ($max_ratio > 15) {
            $risk_score += 1;
            $risk_reasons[] = "Max IP={$max_ip}/View={$paid_views} (tỷ lệ {$max_ratio}%) — nhiều IP đạt giới hạn ngày";
        }
    }

    // 4. Reuse ratio
    if ($max_ip >= 30 && $ip_over_3 > 0) {
        $reuse_ratio = round($max_ip / $ip_over_3, 1);
        if ($reuse_ratio > 30) {
            $risk_score += 5;
            $risk_reasons[] = "Tập trung IP cực cao: Max IP={$max_ip} chỉ từ IP >3={$ip_over_3} (trung bình {$reuse_ratio} lượt/IP) — trại bot";
        } elseif ($reuse_ratio > 15) {
            $risk_score += 2;
            $risk_reasons[] = "Tập trung IP cao: Max IP={$max_ip}, IP >3={$ip_over_3} (trung bình {$reuse_ratio} lượt/IP) — đáng nghi";
        } elseif ($reuse_ratio > 8) {
            $risk_score += 1;
            $risk_reasons[] = "IP bị tái sử dụng nhiều: Max IP={$max_ip}, IP >3={$ip_over_3} (trung bình {$reuse_ratio} lượt/IP)";
        }
    }

    // 5. IP concentration (silent at moderate)
    if ($unique_paid_ips >= 20) {
        if ($ip_conc > 50) {
            $risk_score += 3;
            $risk_reasons[] = "IP trùng lặp cực cao: IP >3={$ip_over_3} (chiếm {$ip_conc}% tổng IP) — đặc trưng trại bot";
        } elseif ($ip_conc > 25) {
            $risk_score += 1; // silent
        }
    }

    // 4c. IP pool / clickfarm (silent)
    if ($paid_views >= 100 && $ip_over_3 >= 10 && $ip_over_3 > $max_ip) {
        if ($change_ip == 0) {
            $risk_score += 3;
        } else {
            $ip3_to_change = $ip_over_3 / $change_ip;
            if ($ip3_to_change >= 10)     $risk_score += 3;
            elseif ($ip3_to_change >= 5)  $risk_score += 2;
            elseif ($ip3_to_change >= 3)  $risk_score += 1;
        }
    }

    // 4d. Traffic nhiệm vụ
    if ($paid_views >= 200 && $max_ip >= 30 && $ip_over_3 >= 30) {
        $tw_change_ratio = ($change_ip / $paid_views) * 100;
        if ($tw_change_ratio < 3) {
            $tw_share = round((($max_ip + $ip_over_3) / $paid_views) * 100, 1);
            if ($tw_share >= 20) {
                $risk_score += 3;
                $risk_reasons[] = "⚠ Traffic nhiệm vụ: IP >3={$ip_over_3} + Max IP={$max_ip} ({$tw_share}% View) — người làm thuê hàng ngày HOẶC dải IP quy mô lớn dùng tới hạn (không phải lưu lượng tự nhiên)";
            } elseif ($tw_share >= 10) {
                $risk_score += 2;
                $risk_reasons[] = "⚠ Có dấu hiệu của traffic nhiệm vụ: IP >3={$ip_over_3} + Max IP={$max_ip} ({$tw_share}% View) — đặc trưng dải IP / người làm thuê";
            }
        }
    }

    // 6. Self-click
    if ($paid_views >= 20) {
        $self_ratio = round(($self_click_count / $paid_views) * 100, 1);
        if ($self_ratio > 50) {
            $risk_score += 5;
            $risk_reasons[] = "Tự click rất cao: {$self_ratio}% View từ trang quản trị ({$self_click_count}/{$paid_views}) — chủ shortlink tự click";
        } elseif ($self_ratio > 20) {
            $risk_score += 2;
            $risk_reasons[] = "Tự click: {$self_ratio}% View từ trang quản trị ({$self_click_count}/{$paid_views})";
        } elseif ($self_ratio > 5) {
            $risk_score += 1;
            $risk_reasons[] = "Tự click nhẹ: {$self_ratio}% View từ trang quản trị ({$self_click_count}/{$paid_views})";
        }
    }

    // 7. "Quá sạch" syndrome
    if ($paid_views > 100) {
        $zero_signals = 0;
        $zero_list = array();
        if ($change_ip == 0) { $zero_signals++; $zero_list[] = 'Change IP'; }
        if ($ip_over_3 == 0) { $zero_signals++; $zero_list[] = 'IP >3'; }
        if ($max_ip == 0)    { $zero_signals++; $zero_list[] = 'Max IP'; }
        if ($zero_signals >= 2) {
            $risk_score += 2;
            $risk_reasons[] = "Đặc trưng quá sạch: {$zero_signals}/3 chỉ số = 0 (".implode(', ', $zero_list).") — bot không tạo nhiễu tự nhiên";
        }
    }

    // 9. Multi-account / Sybil (server-side signals)
    if ($shared_device_accounts > 2) {
        $risk_score += 3;
        $risk_reasons[] = "Thiết bị dùng chung {$shared_device_accounts} tài khoản (cùng device fingerprint) — nghi đa tài khoản farm";
    } elseif ($shared_device_accounts == 2) {
        $risk_score += 1;
        $risk_reasons[] = "Thiết bị dùng chung 2 tài khoản (cùng fingerprint) — có thể đa tài khoản hoặc dùng chung máy";
    }
    if ($paid_views >= 20) {
        if ($accounts_per_ip > 5) {
            $risk_score += 3;
            $risk_reasons[] = "Tối đa {$accounts_per_ip} tài khoản cùng kiếm tiền trên 1 IP — nghi trại tài khoản (Sybil)";
        } elseif ($accounts_per_ip > 2) {
            $risk_score += 1;
            $risk_reasons[] = "Có {$accounts_per_ip} tài khoản cùng kiếm tiền trên 1 IP — lưu ý (NAT/CGNAT bình thường có thể vài tài khoản)";
        }
    }

    // 8. Adblock = TRUST BONUS
    if ($paid_views >= 50 && $adblock > 0) {
        $risk_score = max(0, $risk_score - 1);
        $risk_reasons[] = "✓ Adblock={$adblock} — dấu hiệu người dùng thật (giảm 1 điểm rủi ro)";
    }

    /* 9. BYPASS CÓ CHỦ ĐÍCH — dấu nặng nhất trong bảng này.
       Khác mọi mục trên: đổi IP, adblock, tỷ lệ hoàn thành đều có thể xảy ra với người dùng
       thật; còn nguồn giả / tua đồng hồ thì trình duyệt bình thường KHÔNG tạo ra được, phải
       cố ý cài công cụ mới có. Nên chỉ cần vài lượt cũng đã là dấu đỏ.
       Chấm theo TỶ LỆ trên view được trả tiền, không theo số tuyệt đối: 29 lượt trên 211 view
       nặng hơn hẳn 32 lượt trên 3.275 view. */
    if ($bp_ngia > 0 || $bp_tua > 0) {
        $bp_tong = $bp_ngia + $bp_tua;
        $bp_ty   = $paid_views > 0 ? round($bp_tong / $paid_views * 100, 1) : 100;
        $bp_mo   = array();
        if ($bp_ngia) $bp_mo[] = "nguồn giả {$bp_ngia}";
        if ($bp_tua)  $bp_mo[] = "tua giờ {$bp_tua}";
        $bp_mo = implode(', ', $bp_mo);
        if ($bp_tong >= 20 || $bp_ty >= 5) {
            $risk_score += 5;
            $risk_reasons[] = "Bypass có chủ đích: {$bp_mo} lượt / {$paid_views} view trả tiền ({$bp_ty}%) — mức NẶNG";
        } elseif ($bp_tong >= 5 || $bp_ty >= 1) {
            $risk_score += 3;
            $risk_reasons[] = "Bypass có chủ đích: {$bp_mo} lượt / {$paid_views} view trả tiền ({$bp_ty}%) — mức VỪA";
        } else {
            $risk_score += 1;
            $risk_reasons[] = "Bypass có chủ đích: {$bp_mo} lượt / {$paid_views} view trả tiền ({$bp_ty}%) — mức NHẸ";
        }
    }

    /* 10. DÙNG example.com (09/12/2026) — trang mẫu, người thật không bao giờ ghé; widget chạy ở đó
       nghĩa là công cụ (Chrome 138) đang làm thay. Có lượt nào cũng là dấu đỏ. */
    if ($bp_ex > 0) {
        $ex_ty = $paid_views > 0 ? round($bp_ex / $paid_views * 100, 1) : 100;
        if ($bp_ex >= 5 || $ex_ty >= 1) {
            $risk_score += 5;
            $risk_reasons[] = "Dùng example.com/.org/.net (công cụ): {$bp_ex} lượt, {$bp_ex_tt} lượt được trả tiền / {$paid_views} view trả tiền ({$ex_ty}%) — mức NẶNG";
        } else {
            $risk_score += 3;
            $risk_reasons[] = "Dùng example.com/.org/.net (công cụ): {$bp_ex} lượt, {$bp_ex_tt} lượt được trả tiền / {$paid_views} view trả tiền ({$ex_ty}%) — mức VỪA";
        }
    }

    if     ($risk_score >= 5) $risk_level = 'high';
    elseif ($risk_score >= 3) $risk_level = 'medium';
    elseif ($risk_score >= 1) $risk_level = 'low';
    else                      $risk_level = 'safe';

    $risk_labels = array(
        'safe'   => 'AN TOÀN',
        'low'    => 'RỦI RO THẤP',
        'medium' => 'RỦI RO TRUNG BÌNH',
        'high'   => 'RỦI RO CAO',
    );

    // Build output structures
    $out_top_ips = array();
    foreach ($top_ips as $r) {
        $out_top_ips[] = array(
            'ip'     => $r->ip_address,
            'cnt'    => (int)$r->cnt,
            'earned' => (float)$r->earned,
        );
    }

    $out_sources = array();
    foreach ($sources_map as $label => $cnt) {
        $out_sources[] = array('label' => $label, 'cnt' => (int)$cnt);
    }

    $out_referers = array();
    foreach ($top_referers as $r) {
        $out_referers[] = array(
            'referer'      => $r->referer,
            'label'        => $classify_referer($r->referer),
            'cnt'          => (int)$r->cnt,
            'earned'       => (float)$r->earned,
            'utm_source'   => $has_utm ? ($r->utm_source   ?? '') : '',
            'utm_medium'   => $has_utm ? ($r->utm_medium   ?? '') : '',
            'utm_campaign' => $has_utm ? ($r->utm_campaign ?? '') : '',
        );
    }

    $out_shortlinks = array();
    foreach ($shortlinks as $sl) {
        $sources_list = array();
        if (isset($sl_sources_map[$sl->code])) {
            $arr = $sl_sources_map[$sl->code];
            uasort($arr, function($a, $b){ return $b['count'] - $a['count']; });
            $i = 0;
            foreach ($arr as $label => $info) {
                if ($i++ >= 5) break;
                $sources_list[] = array(
                    'label' => $label,
                    'count' => (int)$info['count'],
                    'urls'  => array_values($info['urls']),
                );
            }
        }
        $out_shortlinks[] = array(
            'code'         => $sl->code,
            // X1 (server-side defense-in-depth): esc_url_raw strips javascript:/data: protocols,
            // so a malicious publisher original_url can never reach the admin modal as a live href.
            'original_url' => esc_url_raw( (string) $sl->original_url ),
            'views'        => (int)$sl->views,
            'earned'       => (float)$sl->earned,
            'sources'      => $sources_list,
        );
    }

    return array(
        'views'            => $views,
        'paid_views'       => $paid_views,
        'clicks'           => $clicks,
        'risk_reasons'     => array_values($risk_reasons),
        'total_earned'     => $total_earned,
        'completion_rate'  => $completion_rate,
        'completion_fit'   => $completion_fit,
        'ip_conc_fit'      => $ip_conc_fit,
        'risk_level'       => $risk_level,
        'bypass'           => $bypass,
        'bp_ngia'          => $bp_ngia,
        'bp_tua'           => $bp_tua,
        'bp_ex'            => $bp_ex,
        'bp_ex_tt'         => $bp_ex_tt,
        'change_ip'        => $change_ip,
        'max_ip'           => $max_ip ?: 0,
        'adblock'          => $adblock,
        'ip_over_3'        => $ip_over_3,
        'top_ips'          => $out_top_ips,
        'sources'          => $out_sources,
        'top_referers'     => $out_referers,
        'shortlinks'       => $out_shortlinks,
        // Extras for backward-compat with existing frontend
        'risk'             => $risk_level,
        'risk_label'       => $risk_labels[$risk_level],
        'risk_score'       => $risk_score,
        'unique_paid_ips'  => $unique_paid_ips,
        'self_click_count' => $self_click_count,
        'shared_device_accounts' => $shared_device_accounts,
        'accounts_per_ip'  => $accounts_per_ip,
        'has_utm'          => $has_utm,
    );
}

// Fraud check for withdrawal — period-scoped + anomaly-based scoring
add_action('wp_ajax_sitetop_admin_fraud_check', 'sitetop_ajax_admin_fraud_check');
function sitetop_ajax_admin_fraud_check() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

    global $wpdb;
    $p = $wpdb->prefix . 'sitetop_';
    $user_id = absint($_POST['user_id'] ?? 0);
    $wid = absint($_POST['withdrawal_id'] ?? 0);
    if (!$user_id) wp_send_json_error('Missing user_id');

    $w = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}withdrawals WHERE id=%d", $wid));
    if (!$w) wp_send_json_error('Withdrawal not found');

    /* Period scope: visits trong (period_start, period_end] đóng góp cho LỆNH RÚT NÀY.
       ƯU TIÊN hai cột đã CHỐT lúc đặt lệnh. Chỉ suy ra khi cột rỗng (lệnh cũ chưa bù,
       hoặc migration chưa chạy được).
       Phép suy ra dự phòng KHÔNG lọc theo status nữa: lọc theo status là nguyên nhân
       khiến kỳ nới rộng mỗi khi admin từ chối một lệnh trước đó. */
    $period_start = ! empty( $w->period_start ) ? $w->period_start : null;
    $period_end   = ! empty( $w->period_end )   ? $w->period_end   : $w->created_at;

    if ( ! $period_start ) {
        $prev_wd_at = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(created_at) FROM {$p}withdrawals WHERE user_id=%d AND id < %d",
            $user_id, $wid));
        if (!$prev_wd_at) {
            $prev_wd_at = $wpdb->get_var($wpdb->prepare(
                "SELECT MIN(created_at) FROM {$p}shortlink_visits WHERE user_id=%d AND (step='verified' OR customer_paid=1)", $user_id));
        }
        $period_start = $prev_wd_at ?: '1970-01-01 00:00:00';
    }

    $stats = sitetop_compute_user_fraud_stats($user_id, $period_start, $period_end);
    wp_send_json_success(array_merge($stats, array(
        'amount'        => (float)$w->amount,
        'period_start'  => $period_start,
        'period_end'    => $period_end,
        'period_pinned' => ! empty( $w->period_start ),
        'detail'        => sitetop_wd_period_detail($user_id, $period_start, $period_end),
    )));
}
// Deposit management
add_action('wp_ajax_sitetop_admin_approve_deposit', 'sitetop_ajax_admin_approve_deposit');
function sitetop_ajax_admin_approve_deposit() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $result = sitetop_approve_deposit(absint($_POST['deposit_id']??0), sanitize_text_field($_POST['admin_note']??''));
    if (is_wp_error($result)) wp_send_json_error($result->get_error_message());
    wp_send_json_success();
}

// Ban/unban user
add_action('wp_ajax_sitetop_admin_ban_user', 'sitetop_ajax_admin_ban_user');
function sitetop_ajax_admin_ban_user() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $uid = absint($_POST['user_id']??0);
    $action = sanitize_text_field($_POST['ban_action']??'ban');
    if ($action === 'ban') sitetop_ban_user($uid);
    else sitetop_unban_user($uid);
    wp_send_json_success();
}

// User stats (for modal)
add_action('wp_ajax_sitetop_admin_user_stats', 'sitetop_ajax_admin_user_stats');
function sitetop_ajax_admin_user_stats() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $uid = absint($_POST['user_id']??0);
    if (!$uid) wp_send_json_error('Missing user_id');

    $user = get_userdata($uid);
    if (!$user) wp_send_json_error('User not found');

    // Balance from transactions (source of truth)
    $earned = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM {$p}transactions WHERE user_id=%d AND type='shortlink_reward'", $uid));
    $withdrawn = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM {$p}withdrawals WHERE user_id=%d AND status IN ('completed','cancelled')", $uid));
    $pending_w = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM {$p}withdrawals WHERE user_id=%d AND status IN ('pending','approved')", $uid));
    $other_ded = (float) $wpdb->get_var($wpdb->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM {$p}transactions WHERE user_id=%d AND type='withdraw' AND (reference_type IS NULL OR reference_type != 'withdrawal')", $uid));
    $balance = max(0, $earned - $withdrawn - $pending_w - $other_ded);

    // Monthly stats (last 6 months) — riêng cho user_stats popup
    $monthly = $wpdb->get_results($wpdb->prepare(
        "SELECT DATE_FORMAT(created_at, '%%m/%%Y') as month,
                COUNT(*) as total_load,
                SUM(CASE WHEN step='verified' OR customer_paid=1 THEN 1 ELSE 0 END) as views,
                COALESCE(SUM(CASE WHEN step='verified' AND reward_paid=1 THEN reward_amount ELSE 0 END),0) as earned
         FROM {$p}shortlink_visits WHERE user_id=%d
         GROUP BY DATE_FORMAT(created_at, '%%Y-%%m')
         ORDER BY DATE_FORMAT(created_at, '%%Y-%%m') DESC LIMIT 6", $uid));

    $monthly_data = array();
    foreach ($monthly as $m) {
        $monthly_data[] = array(
            'month'  => $m->month,
            'load'   => (int)$m->total_load,
            'views'  => (int)$m->views,
            'earned' => (float)$m->earned,
        );
    }

    // Fraud check stats (all-time scope)
    $stats = sitetop_compute_user_fraud_stats($uid);

    wp_send_json_success(array_merge($stats, array(
        'balance'    => $balance,
        'registered' => date('H:i d/m/Y', strtotime($user->user_registered)),
        'username'   => $user->user_login,
        'monthly'    => $monthly_data,
    )));
}

// Login as user (admin impersonation)
add_action('wp_ajax_sitetop_admin_login_as_user', 'sitetop_ajax_admin_login_as_user');
function sitetop_ajax_admin_login_as_user() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $uid = absint($_POST['user_id']??0);
    if (!$uid) wp_send_json_error('Missing user_id');
    $user = get_userdata($uid);
    if (!$user) wp_send_json_error('User not found');
    $admin_id = get_current_user_id();
    update_user_meta($uid, 'switch_from_admin', $admin_id);
    wp_set_auth_cookie($uid);
    if ( function_exists( 'sitetop_lsdn_ghi' ) ) sitetop_lsdn_ghi( $uid, 'admin', $admin_id ); if ( function_exists( 'sitetop_lsdn_danh_dau_admin_ho' ) ) sitetop_lsdn_danh_dau_admin_ho(); // lịch sử đăng nhập (16/11/2026)
    wp_send_json_success(array('redirect' => home_url()));
}

// Edit user (name/email/phone/password)
add_action('wp_ajax_sitetop_admin_edit_user', 'sitetop_ajax_admin_edit_user');
function sitetop_ajax_admin_edit_user() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

    $uid = absint($_POST['user_id'] ?? 0);
    if (!$uid) wp_send_json_error('Thiếu user_id');
    $user = get_userdata($uid);
    if (!$user) wp_send_json_error('Không tìm thấy user');

    $display_name = sanitize_text_field($_POST['display_name'] ?? '');
    $email        = sanitize_email($_POST['email'] ?? '');
    $phone        = sanitize_text_field($_POST['phone'] ?? '');
    $password     = (string) ($_POST['password'] ?? '');

    if (empty($display_name)) wp_send_json_error('Tên hiển thị không được để trống');
    if (empty($email) || !is_email($email)) wp_send_json_error('Email không hợp lệ');

    // Check email unique (nếu khác email hiện tại)
    if (strtolower($email) !== strtolower($user->user_email)) {
        $exists = get_user_by('email', $email);
        if ($exists && (int) $exists->ID !== $uid) {
            wp_send_json_error('Email đã được sử dụng bởi tài khoản khác');
        }
    }

    if ($password !== '' && strlen($password) < 6) {
        wp_send_json_error('Mật khẩu phải từ 6 ký tự trở lên');
    }

    $update = array(
        'ID'           => $uid,
        'display_name' => $display_name,
        'user_email'   => $email,
    );
    if ($password !== '') $update['user_pass'] = $password;

    // 16/11/2026 chủ site: admin sửa thông tin khách KHÔNG gửi email gì cho khách — tắt 2 email lõi WP
    // "Notice of Email Change" (gửi về email cũ) và "Notice of Password Change".
    add_filter('send_email_change_email', '__return_false', 99);
    add_filter('send_password_change_email', '__return_false', 99);
    $result = wp_update_user($update);
    remove_filter('send_email_change_email', '__return_false', 99);
    remove_filter('send_password_change_email', '__return_false', 99);
    if (is_wp_error($result)) wp_send_json_error($result->get_error_message());

    if ($phone !== '') {
        update_user_meta($uid, 'phone', $phone);
    } else {
        delete_user_meta($uid, 'phone');
    }

    wp_send_json_success(array('message' => 'Cập nhật thành công'));
}

// Activate user (bỏ qua xác nhận email)
add_action('wp_ajax_sitetop_admin_activate_user', 'sitetop_ajax_admin_activate_user');
function sitetop_ajax_admin_activate_user() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $uid = absint($_POST['user_id'] ?? 0);
    if (!$uid) wp_send_json_error('Thiếu user_id');
    $user = get_userdata($uid);
    if (!$user) wp_send_json_error('Không tìm thấy user');

    update_user_meta($uid, 'sitetop_email_verified', '1');
    delete_user_meta($uid, 'sitetop_email_verify_token');
    delete_user_meta($uid, 'sitetop_email_verify_expiry');
    // Khách hàng chờ kích hoạt thủ công → mở khóa dashboard luôn.
    delete_user_meta($uid, 'sitetop_customer_pending');

    wp_send_json_success(array('message' => 'Đã kích hoạt tài khoản'));
}

// Delete user
/* ============================================================
   RATE RIÊNG CHO TỪNG USER — lưu và đọc (06/10/2026)

   Sáu loại camp, mỗi loại một mức riêng cho tài khoản đó. Bỏ trống = theo mức mặc định.
   Chỉ đổi phần USER NHẬN; không chạm bảng nào của khách hàng.
   ============================================================ */
function sitetop_rate_rieng_cac_loai() {
    return array(
        'keyword_1step'  => 'Keyword 1 bước',
        'keyword_2step'  => 'Keyword 2 bước',
        'keyword_nocode' => 'Keyword Mã cố định',
        'direct_1step'   => 'Direct 1 bước',
        'direct_2step'   => 'Direct 2 bước',
        'direct_nocode'  => 'Direct Mã cố định',
    );
}

/** Mức mặc định đang áp cho một loại camp — để hiện cạnh ô nhập cho dễ so. */
function sitetop_rate_mac_dinh( $khoa ) {
    $nhom = strpos( $khoa, 'direct_' ) === 0 ? 'direct_user_' : 'keyword_user_';
    $loai = substr( $khoa, strpos( $khoa, '_' ) + 1 );
    // Chế độ USD (06/10/2026): mặc định là USD / 1.000 view, cùng đơn vị ô nhập rate riêng.
    if ( function_exists( 'sitetop_che_do_usd' ) && sitetop_che_do_usd() ) {
        /* Tên option USD là usd_user_{keyword|direct}_{loại} — đi qua đúng hàm đọc rate thay vì ghép tay
           (bản trước ghép thành usd_keyword_user_… không tồn tại → cột "Mặc định" trong modal hiện "—"). */
        return (float) sitetop_usd_rate_nghin_view( strpos( $khoa, 'direct_' ) === 0 ? 'traffic_direct' : 'keyword_search', $loai );
    }
    return (float) sitetop_get_option( $nhom . $loai, 0 );
}

add_action( 'wp_ajax_sitetop_admin_rate_rieng', 'sitetop_ajax_admin_rate_rieng' );
function sitetop_ajax_admin_rate_rieng() {
    check_ajax_referer( 'sitetop_admin_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Không có quyền' );

    $uid = absint( $_POST['user_id'] ?? 0 );
    $u   = $uid ? get_userdata( $uid ) : false;
    if ( ! $u ) wp_send_json_error( 'Không tìm thấy tài khoản' );

    $usd_mode = function_exists( 'sitetop_che_do_usd' ) && sitetop_che_do_usd();
    $moi = array();
    foreach ( array_keys( sitetop_rate_rieng_cac_loai() ) as $khoa ) {
        $v = isset( $_POST[ 'rate_' . $khoa ] ) ? trim( (string) $_POST[ 'rate_' . $khoa ] ) : '';
        if ( $v === '' ) continue;                       // bỏ trống = theo mặc định
        /* Chế độ USD (06/10/2026): admin nhập USD / 1.000 view, có số lẻ — absint sẽ biến
           22,73 thành 22. Trần $1.000/1.000 view (= $1/view) cùng mục đích chặn gõ thừa số 0. */
        if ( $usd_mode ) {
            $v = round( (float) str_replace( ',', '.', $v ), SITETOP_USD_LE );   // đủ 8 số lẻ, không làm tròn
            if ( $v <= 0 ) continue;
            if ( $v > 1000 ) wp_send_json_error( 'Mức tối đa $1.000 / 1.000 view' );
        } else {
            $v = absint( $v );
            if ( $v < 1 ) continue;                      // 0 cũng là bỏ đặt
            /* Trần một lần đặt. Gõ thừa số 0 là mỗi lượt trả gấp mười — chặn ở đây rẻ hơn
               đi dọn sổ sau. */
            if ( $v > 100000 ) wp_send_json_error( 'Mức tối đa 100.000đ/lượt' );
        }
        $moi[ $khoa ] = $v;
    }

    $meta_key = $usd_mode ? 'sitetop_rate_rieng_usd' : 'sitetop_rate_rieng';
    if ( $moi ) update_user_meta( $uid, $meta_key, $moi );
    else        delete_user_meta( $uid, $meta_key );

    wp_send_json_success( array(
        'so_loai' => count( $moi ),
        'tin'     => $moi
                     ? sprintf( 'Đã đặt rate riêng cho %s (%d loại camp).', $u->user_login, count( $moi ) )
                     : sprintf( 'Đã bỏ rate riêng của %s — về mức mặc định.', $u->user_login ),
    ) );
}

/* ============================================================
   ADMIN CỘNG / TRỪ SỐ DƯ USER — chủ site yêu cầu 06/10/2026

   HAI SỔ TIỀN CỦA HỆ THỐNG LÀ HAI BẢNG RIÊNG, KHÔNG DÍNH NHAU:

     User     sitetop_transactions (user_id)      + sitetop_withdrawals
              cache: sitetop_user_balance
     Khách    sitetop_customer_transactions (customer_id) + sitetop_customer_deposits
              cache: sitetop_customer_balance

   Hàm này CHỈ ghi vào bảng của user, tuyệt đối không đụng bảng nào của khách — nên
   doanh thu, số dư, thống kê của khách không thể xê dịch một đồng.

   SỐ DƯ USER LÀ SỐ TÍNH RA, KHÔNG PHẢI SỐ LƯU SẴN (xem sitetop_get_user_balance_amount):
       cộng  = SUM(transactions type IN 'shortlink_reward','earn')
       trừ   = lệnh rút (completed/cancelled/pending/approved)
             + SUM(transactions type='withdraw' mà reference_type KHÔNG phải 'withdrawal')
   Nên cộng tiền = thêm một dòng type 'earn'; trừ tiền = thêm một dòng type 'withdraw'
   với reference_type 'admin_adjust'. Không sửa tay cột nào, không xoá dòng nào — sổ cái
   chỉ ghi thêm, luôn lần ngược được ai làm, lúc nào, vì sao.

   KHÔNG dùng sitetop_add_user_balance() cho việc này: hàm đó bắn hook
   'sitetop_user_balance_added'. Hook ấy hiện chỉ trả hoa hồng cho type 'shortlink_reward'
   nên hôm nay vô hại, nhưng mai mốt ai móc thêm việc khác vào thì một cú cộng tay của
   admin sẽ kéo theo hệ quả không ai ngờ. Ghi thẳng cho rõ ràng.
   ============================================================ */
add_action( 'wp_ajax_sitetop_admin_sodu_user', 'sitetop_ajax_admin_sodu_user' );
function sitetop_ajax_admin_sodu_user() {
    check_ajax_referer( 'sitetop_admin_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Không có quyền' );

    $uid   = absint( $_POST['user_id'] ?? 0 );
    $huong = ( ( $_POST['huong'] ?? '' ) === 'tru' ) ? 'tru' : 'cong';
    /* Chế độ USD (06/10/2026): nhận đúng số admin gõ, đủ 8 số lẻ (không làm tròn) — absint biến $1,50 thành 1. */
    $usd_mode = function_exists( 'sitetop_che_do_usd' ) && sitetop_che_do_usd();
    $so    = $usd_mode ? round( abs( (float) str_replace( ',', '.', (string) ( $_POST['so_tien'] ?? 0 ) ) ), SITETOP_USD_LE ) : absint( $_POST['so_tien'] ?? 0 );
    $ly_do = trim( sanitize_text_field( $_POST['ly_do'] ?? '' ) );

    $u = $uid ? get_userdata( $uid ) : false;
    if ( ! $u ) wp_send_json_error( 'Không tìm thấy tài khoản' );
    if ( $usd_mode ? $so <= 0 : $so < 1 ) wp_send_json_error( 'Số tiền phải lớn hơn 0' );
    /* Trần một lần chỉnh. Gõ thừa vài số 0 là chuyện thường, mà tiền thì đã ghi vào sổ
       rồi — chặn ở đây rẻ hơn đi dọn sau. */
    if ( $usd_mode ? $so > 2500 : $so > 50000000 ) {
        wp_send_json_error( $usd_mode ? 'Mỗi lần chỉnh tối đa $2.500' : 'Mỗi lần chỉnh tối đa 50.000.000đ' );
    }
    if ( mb_strlen( $ly_do ) < 3 ) wp_send_json_error( 'Hãy ghi lý do (ít nhất 3 ký tự)' );

    $truoc = (float) sitetop_get_user_balance_amount( $uid );
    /* Trừ quá số dư thì từ chối hẳn, KHÔNG để công thức tự kẹp về 0: kẹp về 0 là mất dấu
       phần âm, lần sau user kiếm được đồng nào lại bị khoản âm cũ nuốt mất mà không ai
       hiểu vì sao. */
    if ( $huong === 'tru' && $so > $truoc ) {
        wp_send_json_error( sprintf( 'Chỉ trừ được tối đa %s (số dư hiện tại)', sitetop_format_tien_user( $truoc ) ) );
    }

    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $ad  = wp_get_current_user();
    $ok = $wpdb->insert( "{$p}transactions", array(
        'user_id'        => $uid,
        'type'           => $huong === 'cong' ? 'earn' : 'withdraw',
        /* Trừ thì ghi số ÂM. Lịch sử giao dịch của user hiện dấu theo amount >= 0
           (includes/admin-load-more.php), ghi số dương là user thấy "+30.000đ" cho một
           khoản bị trừ. 343 dòng 'withdraw' đang có trong sổ cũng đều âm — giữ cho thống
           nhất. Công thức số dư lấy abs() nên dấu nào cũng ra đúng số. */
        'amount'         => $huong === 'cong' ? $so : -$so,
        'description'    => ( $huong === 'cong' ? 'Admin cộng số dư: ' : 'Admin trừ số dư: ' ) . $ly_do
                            . ' (bởi ' . $ad->user_login . ')',
        'reference_id'   => $ad->ID,
        'reference_type' => 'admin_adjust',
        'status'         => 'completed',
        'balance_after'  => 0,
        'created_at'     => sitetop_current_time(),
    ) );
    if ( ! $ok ) wp_send_json_error( 'Không ghi được vào sổ giao dịch' );

    $sau = (float) sitetop_get_user_balance_amount( $uid );
    $wpdb->update( "{$p}transactions", array( 'balance_after' => $sau ), array( 'id' => (int) $wpdb->insert_id ) );
    if ( function_exists( 'sitetop_sync_user_balance' ) ) sitetop_sync_user_balance( $uid );

    wp_send_json_success( array(
        'truoc'    => $truoc,
        'sau'      => $sau,
        'tin'      => sprintf( '%s %s cho %s. Số dư: %s → %s',
                         $huong === 'cong' ? 'Đã cộng' : 'Đã trừ',
                         sitetop_format_tien_user( $so ), $u->user_login,
                         sitetop_format_tien_user( $truoc ), sitetop_format_tien_user( $sau ) ),
    ) );
}

/* ============================================================
   XOÁ USER — MỘT ĐƯỜNG DUY NHẤT (03/10/2026)

   Trước đây phần dọn dẹp chỉ nằm ở đường AJAX. Nút "Xóa" ở tab Người dùng gọi
   sitetop_admin_do_delete_user() nếu có — mà hàm đó CHƯA TỪNG tồn tại, nên nó rơi xuống
   wp_delete_user() trơn: lệnh rút đang chờ không bị huỷ, shortlink vẫn chạy tiếp.
   17/09/2026 chủ site lỡ bấm nút ấy, phải moi bản .wpress ngày 04/09 ra khôi phục.

   Giờ cả ba đường (nút Xóa, AJAX, xoá hàng loạt) đều đi qua hàm này.

   GIỮ LẠI dữ liệu tiền: transactions, withdrawals, user_balance — đó là sổ sách, xoá là
   mất dấu. Chỉ dọn thứ không phải tiền.
   ============================================================ */
function sitetop_admin_do_delete_user( $uid ) {
    $uid = absint( $uid );
    if ( ! $uid ) return new WP_Error( 'thieu_id', 'Thiếu user id' );
    if ( ! get_userdata( $uid ) ) return new WP_Error( 'khong_co', 'Không tìm thấy tài khoản' );
    if ( user_can( $uid, 'manage_options' ) ) return new WP_Error( 'la_admin', 'Không thể xoá tài khoản quản trị' );

    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;

    /* Huỷ lệnh rút đang chờ TRƯỚC — tiền quay về số dư, có vết ở sổ giao dịch. */
    $cho = $wpdb->get_results( $wpdb->prepare(
        "SELECT id FROM {$p}withdrawals WHERE user_id=%d AND status IN ('pending','approved')", $uid ) );
    foreach ( $cho as $w ) {
        sitetop_process_withdrawal( $w->id, 'rejected', 'Tự động từ chối: tài khoản bị xoá' );
    }

    $wpdb->delete( "{$p}notifications", array( 'user_id' => $uid ) );
    $wpdb->update( "{$p}user_shortlinks", array( 'status' => 'disabled' ), array( 'user_id' => $uid, 'status' => 'active' ) );

    update_user_meta( $uid, 'sitetop_deleted', 1 );
    update_user_meta( $uid, 'sitetop_deleted_at', sitetop_current_time() );

    wp_delete_user( $uid );
    return true;
}

/** Số dư còn lại của một tài khoản — dùng để chặn xoá nhầm người còn tiền. */
function sitetop_admin_so_du( $uid ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    return (float) $wpdb->get_var( $wpdb->prepare( "SELECT balance FROM {$p}user_balance WHERE user_id=%d", absint( $uid ) ) );
}

/** Có lệnh rút đang chờ không. */
function sitetop_admin_co_lenh_cho( $uid ) {
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    return (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$p}withdrawals WHERE user_id=%d AND status IN ('pending','approved')", absint( $uid ) ) );
}

add_action('wp_ajax_sitetop_admin_delete_user', 'sitetop_ajax_admin_delete_user');
function sitetop_ajax_admin_delete_user() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $uid = absint($_POST['user_id']??0);
    if (!$uid) wp_send_json_error('Missing user_id');
    $user = get_userdata($uid);
    if (!$user) wp_send_json_error('User not found');
    if (user_can($uid, 'manage_options')) wp_send_json_error('Không thể xóa admin');

    $ket = sitetop_admin_do_delete_user($uid);
    if (is_wp_error($ket)) wp_send_json_error($ket->get_error_message());
    wp_send_json_success(array('message' => 'User deleted. Financial data preserved.'));
}

// Purge file cache (ratelimit + ddos)
add_action('wp_ajax_sitetop_admin_purge_cache', 'sitetop_ajax_admin_purge_cache');
function sitetop_ajax_admin_purge_cache() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');

    $deleted = 0;
    $dirs = array(
        SITETOP_DIR . '/cache/ratelimit/',
        SITETOP_DIR . '/cache/ddos/',
    );
    foreach ($dirs as $dir) {
        if (!is_dir($dir)) continue;
        $dh = @opendir($dir);
        if (!$dh) continue;
        while (($entry = readdir($dh)) !== false) {
            if ($entry[0] === '.') continue;
            if (@unlink($dir . $entry)) $deleted++;
        }
        closedir($dh);
    }
    wp_send_json_success(array('output' => 'Đã xóa ' . number_format($deleted) . ' file cache'));
}

// Run unit tests
add_action('wp_ajax_sitetop_admin_run_tests', 'sitetop_ajax_admin_run_tests');
function sitetop_ajax_admin_run_tests() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    $test_file = SITETOP_DIR . '/tests/unit/run.php';
    if (!file_exists($test_file)) wp_send_json_error('Tests not found');
    $output = '';
    if (function_exists('exec')) { exec(PHP_BINARY.' '.escapeshellarg($test_file).' 2>&1', $lines); $output=implode("\n",$lines); }
    elseif (function_exists('shell_exec')) { $output=shell_exec(PHP_BINARY.' '.escapeshellarg($test_file).' 2>&1'); }
    else { ob_start(); include $test_file; $output=ob_get_clean(); }
    wp_send_json_success(array('output'=>$output));
}

// Recreate DB
add_action('wp_ajax_sitetop_admin_recreate_db', 'sitetop_ajax_admin_recreate_db');
function sitetop_ajax_admin_recreate_db() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    sitetop_create_tables();
    wp_send_json_success(array('output' => 'Đã tạo lại bảng DB thành công.'));
}

// ─── Announcements CRUD ───
add_action('wp_ajax_sitetop_admin_get_announcements', 'sitetop_ajax_admin_get_announcements');
function sitetop_ajax_admin_get_announcements() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $rows = $wpdb->get_results("SELECT * FROM {$p}announcements ORDER BY is_pinned DESC, created_at DESC LIMIT 50");
    wp_send_json_success(array('announcements' => $rows));
}

add_action('wp_ajax_sitetop_admin_create_announcement', 'sitetop_ajax_admin_create_announcement');
function sitetop_ajax_admin_create_announcement() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $title   = sanitize_text_field($_POST['title'] ?? '');
    $message = wp_kses_post($_POST['message'] ?? '');
    $target  = in_array($_POST['target'] ?? '', array('all','user','customer')) ? $_POST['target'] : 'all';
    $type    = in_array($_POST['type'] ?? '', array('info','warning','success')) ? $_POST['type'] : 'info';
    $pinned  = absint($_POST['is_pinned'] ?? 0) ? 1 : 0;
    if (empty($title)) wp_send_json_error('Tiêu đề không được để trống');
    if (empty($message)) wp_send_json_error('Nội dung không được để trống');
    $wpdb->insert("{$p}announcements", array(
        'target' => $target, 'type' => $type, 'title' => $title,
        'message' => $message, 'is_pinned' => $pinned,
        'status' => 'active', 'created_at' => sitetop_current_time(),
    ));
    wp_send_json_success(array('id' => $wpdb->insert_id));
}

add_action('wp_ajax_sitetop_admin_update_announcement', 'sitetop_ajax_admin_update_announcement');
function sitetop_ajax_admin_update_announcement() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $id = absint($_POST['id'] ?? 0);
    if (!$id) wp_send_json_error('Missing ID');
    $data = array();
    if (isset($_POST['title']))     $data['title']     = sanitize_text_field($_POST['title']);
    if (isset($_POST['message']))   $data['message']   = wp_kses_post($_POST['message']);
    if (isset($_POST['target']))    $data['target']     = in_array($_POST['target'], array('all','user','customer')) ? $_POST['target'] : 'all';
    if (isset($_POST['type']))      $data['type']       = in_array($_POST['type'], array('info','warning','success')) ? $_POST['type'] : 'info';
    if (isset($_POST['is_pinned'])) $data['is_pinned']  = absint($_POST['is_pinned']) ? 1 : 0;
    if (isset($_POST['status']))    $data['status']     = in_array($_POST['status'], array('active','hidden')) ? $_POST['status'] : 'active';
    if (empty($data)) wp_send_json_error('Nothing to update');
    $wpdb->update("{$p}announcements", $data, array('id' => $id));
    wp_send_json_success();
}

add_action('wp_ajax_sitetop_admin_delete_announcement', 'sitetop_ajax_admin_delete_announcement');
function sitetop_ajax_admin_delete_announcement() {
    check_ajax_referer('sitetop_admin_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;
    $id = absint($_POST['id'] ?? 0);
    if (!$id) wp_send_json_error('Missing ID');
    $wpdb->delete("{$p}announcements", array('id' => $id));
    wp_send_json_success();
}

// Public: get active announcements for dashboard
add_action('wp_ajax_sitetop_get_announcements', 'sitetop_ajax_get_announcements');
add_action('wp_ajax_nopriv_sitetop_get_announcements', 'sitetop_ajax_get_announcements');
function sitetop_ajax_get_announcements() {
    check_ajax_referer('sitetop_nonce', 'nonce');
    global $wpdb; $p = $wpdb->prefix . SITETOP_PREFIX;

    // Check if table exists
    $table = $p . 'announcements';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
        wp_send_json_success(array('announcements' => array()));
        return;
    }

    $target = sanitize_text_field($_POST['target'] ?? 'user');
    if (!in_array($target, array('user','customer'))) $target = 'user';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, type, title, message, is_pinned, created_at FROM {$p}announcements
         WHERE status='active' AND target IN ('all', %s)
         ORDER BY is_pinned DESC, created_at DESC LIMIT 10", $target
    ));
    wp_send_json_success(array('announcements' => $rows));
}


/* ============================================================
   ĐÁNH GIÁ BYPASS CỦA MỘT LỆNH RÚT — 28/09/2026

   Chủ site cần nhìn ngay ở bảng Lệnh rút: kỳ của lệnh này user đã dính bypass nguồn giả /
   tua giờ bao nhiêu lượt. Đếm trong KỲ của lệnh (period_start, period_end] — đúng phạm vi mà
   popup soi gian lận đang dùng, để hai chỗ không nói hai số khác nhau.

   Đọc CẢ HAI nguồn dấu:
   - skip_reasons: lượt đã vào tới bước chốt tiền rồi mới bị loại;
   - dau_vet: lượt bị chặn NGAY TẠI CỔNG, chưa kịp vào bước chốt nên không có skip_reasons.
     Đo 20→28/09: 29 lượt có dấu ở skip_reasons, 293 lượt CHỈ có ở dau_vet — bỏ nguồn này là
     mất 91% bằng chứng.
   Dùng LOCATE chứ không LIKE '%..%': dấu gạch dưới trong 'nguon_gia' là ký tự đại diện của
   LIKE, và chuỗi này còn đi qua $wpdb->prepare.
   ============================================================ */
function sitetop_wd_dieu_kien_bypass() {
    return array(
        'ngia' => "( LOCATE('nguon_gia', COALESCE(v.skip_reasons,'')) > 0
                  OR LOCATE('ref_lech',  COALESCE(v.skip_reasons,'')) > 0
                  OR LOCATE('cong_cu',   COALESCE(v.skip_reasons,'')) > 0
                  OR LOCATE('nguon_gia', COALESCE(v.dau_vet,''))      > 0
                  OR LOCATE('ref_lech',  COALESCE(v.dau_vet,''))      > 0
                  OR LOCATE('cong_cu',   COALESCE(v.dau_vet,''))      > 0 )",
        /* CỐ Ý KHÔNG tính 'tuchoi_gio' (máy chủ từ chối vì chưa đủ giờ). Đo 28/09 sau khi
           bật cột này: 37/68 user đang hoạt động — 54% — đều có ít nhất một dấu đó, tức nó
           là chuyện thường của người dùng thật (tải lại trang, tạm dừng rồi chạy tiếp, mạng
           trễ) chứ không phải bằng chứng gian lận. Gộp vào là cột "Đánh giá" dán nhãn oan
           cho quá nửa số người. Ba dấu còn lại thì trình duyệt bình thường KHÔNG tạo ra
           được: 'tua_gio' và 'tuagio' chỉ sinh ra khi bắt được đồng hồ bị ghi đè, còn
           'timer_manipulation' là lúc đã vượt ngưỡng phạt. */
        'tua'  => "( LOCATE('tua_gio',            COALESCE(v.skip_reasons,'')) > 0
                  OR LOCATE('timer_manipulation', COALESCE(v.skip_reasons,'')) > 0
                  OR LOCATE('tuagio',             COALESCE(v.dau_vet,''))      > 0 )",
        /* 09/12/2026 — widget bị gọi từ example.com / .org / .net (trang mẫu, không người thật nào ghé):
           dấu của công cụ "Chrome 138". Đếm theo dấu vết o=/r=/h= của mọi cổng; LOCATE lọc nhanh
           trước rồi REGEXP mới xác nhận đúng tên miền (không dính myexample.com, example.com.vn). */
        'ex'   => "( LOCATE('example.', COALESCE(v.dau_vet,'')) > 0
                  AND v.dau_vet REGEXP '(^|[ \\[])[orh]=([a-z0-9-]+[.])*example[.](com|org|net)([] ]|$)' )",
    );
}

/**
 * Lấy đánh giá bypass cho một loạt lệnh rút. Đọc ô nhớ trước; lệnh nào chưa có thì tính MỘT
 * lần rồi ghi lại — kỳ đã chốt cứng nên số không bao giờ đổi.
 *
 * @return array [wid => ['ngia'=>int,'tua'=>int,'view'=>int]]
 */
function sitetop_wd_danh_gia_bypass( array $wids ) {
    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $wids = array_values( array_unique( array_filter( array_map( 'intval', $wids ) ) ) );
    if ( empty( $wids ) ) return array();

    $cot = $wpdb->get_col( "SHOW COLUMNS FROM {$p}withdrawals" );
    if ( ! in_array( 'bp_luc', $cot, true ) ) return array();   // migration chưa chạy xong
    $co_ex = in_array( 'bp_ex', $cot, true );                   // cột example.com (09/12)

    $cho = implode( ',', array_fill( 0, count( $wids ), '%d' ) );
    $co  = $wpdb->get_results( $wpdb->prepare(
        "SELECT id, bp_ngia, bp_tua, bp_view, bp_luc, " . ( $co_ex ? 'bp_ex, bp_ex_tt' : 'NULL AS bp_ex, NULL AS bp_ex_tt' ) . "
           FROM {$p}withdrawals WHERE id IN ($cho)", $wids ) );

    $ket = array(); $thieu = array();
    foreach ( $co as $r ) {
        // Ô nhớ cũ (trước 09/12) chưa có số example.com → tính lại một lần.
        if ( $r->bp_luc === null || ( $co_ex && $r->bp_ex === null ) ) { $thieu[] = (int) $r->id; continue; }
        $ket[ (int) $r->id ] = array(
            'ngia' => (int) $r->bp_ngia, 'tua' => (int) $r->bp_tua, 'view' => (int) $r->bp_view,
            'ex' => (int) $r->bp_ex, 'ex_tt' => (int) $r->bp_ex_tt );
    }
    if ( empty( $thieu ) ) return $ket;

    /* Chỉ tính cho những lệnh còn thiếu. Kỳ lấy từ hai cột đã chốt; lệnh cũ chưa có thì lùi
       về lệnh liền trước của chính user đó — cùng phép suy ra với popup soi gian lận. */
    $dk  = sitetop_wd_dieu_kien_bypass();
    $cho2 = implode( ',', array_fill( 0, count( $thieu ), '%d' ) );
    $rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT w.id AS wid,
                COALESCE(SUM({$dk['ngia']}),0) AS ngia,
                COALESCE(SUM({$dk['tua']}),0)  AS tua,
                COALESCE(SUM({$dk['ex']}),0)   AS ex,
                COALESCE(SUM({$dk['ex']} AND v.reward_paid = 1),0) AS ex_tt,
                COALESCE(SUM(v.reward_paid = 1),0) AS viewtt
           FROM {$p}withdrawals w
           LEFT JOIN {$p}shortlink_visits v
                  ON v.user_id = w.user_id
                 AND v.created_at >  COALESCE( NULLIF(w.period_start,''),
                        (SELECT MAX(w2.created_at) FROM {$p}withdrawals w2
                          WHERE w2.user_id = w.user_id AND w2.id < w.id), '1970-01-01 00:00:00' )
                 AND v.created_at <= COALESCE( NULLIF(w.period_end,''), w.created_at )
          WHERE w.id IN ($cho2)
          GROUP BY w.id", $thieu ) );

    $luc = function_exists( 'sitetop_current_time' ) ? sitetop_current_time() : current_time( 'mysql' );
    foreach ( (array) $rows as $r ) {
        $wid = (int) $r->wid;
        $ket[ $wid ] = array( 'ngia' => (int) $r->ngia, 'tua' => (int) $r->tua, 'view' => (int) $r->viewtt,
                              'ex' => (int) $r->ex, 'ex_tt' => (int) $r->ex_tt );
        $ghi = array( 'bp_ngia' => (int) $r->ngia, 'bp_tua' => (int) $r->tua,
                      'bp_view' => (int) $r->viewtt, 'bp_luc' => $luc );
        if ( $co_ex ) { $ghi['bp_ex'] = (int) $r->ex; $ghi['bp_ex_tt'] = (int) $r->ex_tt; }
        $wpdb->update( "{$p}withdrawals", $ghi, array( 'id' => $wid ) );
    }
    return $ket;
}

/** Xếp hạng nặng nhẹ từ ba con số. Tách riêng để bảng và popup dùng CHUNG một thước. */
function sitetop_wd_muc_bypass( $ngia, $tua, $view, $ex = 0 ) {
    $tong = (int) $ngia + (int) $tua;
    /* 09/12/2026: dùng example.com là dùng công cụ — có lượt nào là ít nhất VỪA,
       từ 5 lượt hoặc 1% view trả tiền là NẶNG, bất kể nguồn giả/tua giờ. */
    $ex = (int) $ex;
    if ( $ex > 0 ) {
        $ty_ex = $view > 0 ? round( $ex / $view * 100, 1 ) : 100;
        $ty_le = $view > 0 ? round( ( $tong + $ex ) / $view * 100, 1 ) : 100;
        if ( $ex >= 5 || $ty_ex >= 1 || $tong >= 20 ) return array( 'muc' => 'nang', 'ty_le' => $ty_le );
        return array( 'muc' => 'vua', 'ty_le' => $ty_le );
    }
    if ( $tong <= 0 ) return array( 'muc' => 'sach', 'ty_le' => 0 );
    // Tỷ lệ trên số view ĐƯỢC TRẢ TIỀN: 29 lượt trên 211 view nặng hơn hẳn 32 lượt trên 3.275.
    $ty_le = $view > 0 ? round( $tong / $view * 100, 1 ) : 100;
    if ( $tong >= 20 || $ty_le >= 5 ) return array( 'muc' => 'nang', 'ty_le' => $ty_le );
    if ( $tong >= 5  || $ty_le >= 1 ) return array( 'muc' => 'vua',  'ty_le' => $ty_le );
    return array( 'muc' => 'nhe', 'ty_le' => $ty_le );
}

add_action( 'wp_ajax_sitetop_admin_wd_bypass', 'sitetop_ajax_admin_wd_bypass' );
function sitetop_ajax_admin_wd_bypass() {
    check_ajax_referer( 'sitetop_admin_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );
    $ids = array_slice( array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) ), 0, 100 );
    $so  = sitetop_wd_danh_gia_bypass( $ids );
    $ra  = array();
    foreach ( $so as $wid => $d ) {
        $x = sitetop_wd_muc_bypass( $d['ngia'], $d['tua'], $d['view'], $d['ex'] ?? 0 );
        $ra[ $wid ] = array_merge( $d, $x );
    }
    wp_send_json_success( $ra );
}
