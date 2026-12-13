<?php
/**
 * AJAX: Customer campaign CRUD (create, toggle, get detail, edit, delete)
 * + Edit shortlink, get link visits, reset API token, update profile, change password
 * Tách từ functions.php
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Block a banned customer from mutating campaigns/deposits. Mirrors the withdrawal-side
 * sitetop_banned enforcement, which the customer campaign/deposit handlers were missing.
 * Emits a JSON error and halts when the user is banned (customer or user level).
 */
function sitetop_block_banned_customer( $user_id ) {
    if ( get_user_meta( $user_id, 'customer_banned', true ) || get_user_meta( $user_id, 'sitetop_banned', true ) ) {
        wp_send_json_error( 'Tài khoản đã bị khóa. Vui lòng liên hệ quản trị viên.' );
    }
    // Khách hàng chờ kích hoạt: KHÔNG được tạo campaign / nạp tiền tới khi Admin duyệt.
    if ( function_exists( 'sitetop_customer_is_pending' ) && sitetop_customer_is_pending( $user_id ) ) {
        wp_send_json_error( 'Tài khoản đang chờ kích hoạt. Vui lòng liên hệ Admin để được kích hoạt tài khoản' );
    }
}

/**
 * Require the CURRENT user to have the `customer` role (advertiser) — or be an admin.
 * Lỗ hổng 02/07/2026: mọi handler "customer" chỉ check is_user_logged_in() nên publisher
 * thường (vd user alonemmo #134) vào /customer tạo được đơn nạp tiền + campaign. Nonce
 * `sitetop_nonce` in ra ở cả user dashboard nên không chặn được gì.
 * Admin được phép qua vì admin tạo campaign hộ khách (admin_customer_id) dùng chung handler.
 * Emits a JSON error and halts when the user lacks the role.
 */
function sitetop_require_customer_role() {
    if ( current_user_can( 'manage_options' ) ) {
        return;
    }
    $user = wp_get_current_user();
    if ( ! $user || ! $user->ID || ! in_array( 'customer', (array) $user->roles, true ) ) {
        wp_send_json_error( 'Chức năng này chỉ dành cho tài khoản khách hàng (nhà quảng cáo).' );
    }
}

/* ============================================================
   AJAX: Customer Create Campaign
   ============================================================ */
add_action( 'wp_ajax_sitetop_customer_create_campaign', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    sitetop_require_customer_role();

    $user_id = get_current_user_id();
    // Admin can create for another customer
    $admin_cust_id = intval( $_POST['admin_customer_id'] ?? 0 );
    if ( $admin_cust_id && current_user_can( 'manage_options' ) ) {
        $user_id = $admin_cust_id;
    }
    global $wpdb;
    $prefix = $wpdb->prefix . 'sitetop_';

    $is_admin_create = ( $admin_cust_id && current_user_can( 'manage_options' ) );
    if ( ! $is_admin_create ) {
        // B1: banned customers cannot create campaigns.
        sitetop_block_banned_customer( $user_id );
        // B2: throttle creation (per-customer) + cap pending queue to prevent spam/DB flood.
        $rl = sitetop_rate_limit_check( 'create_campaign', 'cust_' . $user_id );
        if ( empty( $rl['allowed'] ) ) wp_send_json_error( 'Bạn tạo chiến dịch quá nhanh, vui lòng thử lại sau.' );
        $pending_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$prefix}keyword_campaigns WHERE customer_id=%d AND status='pending'", $user_id
        ) );
        if ( $pending_count >= 30 ) wp_send_json_error( 'Bạn có quá nhiều chiến dịch đang chờ duyệt. Vui lòng đợi admin xử lý.' );
    }

    $task_type    = sanitize_text_field( $_POST['task_type'] ?? 'keyword_search' );
    $keyword      = sanitize_text_field( $_POST['keyword'] ?? '' );
    // Danh sách URL đích (nhiều domain được). URL đầu tiên đồng thời là target_url để
    // mọi chỗ hiển thị/thống kê/email đang đọc target_url vẫn chạy như cũ.
    // Camp Direct được khai URL gọn "weba.com" (21/09/2026) — loại khác giữ nguyên.
    $dest = sitetop_sanitize_destination_urls( $_POST['destination_urls'] ?? array(), $task_type === 'traffic_direct' );
    if ( $dest['error'] ) wp_send_json_error( $dest['error'] );
    $destination_urls = $dest['urls'];
    $target_url   = $destination_urls[0];
    $title        = sanitize_text_field( $_POST['title'] ?? '' );
    $traffic_type = sanitize_text_field( $_POST['traffic_type'] ?? '1step' );
    $onsite_time  = intval( $_POST['onsite_time'] ?? 70 );
    $daily_traffic = max( 10, min( 5000, intval( $_POST['daily_traffic'] ?? 100 ) ) );
    $days         = max( 1, min( 90, intval( $_POST['days'] ?? 15 ) ) );
    $quantity     = $daily_traffic * $days;

    if ( $task_type === 'keyword_search' && empty( $keyword ) ) wp_send_json_error( 'Vui lòng nhập từ khóa' );
    if ( $traffic_type === 'nocode' && empty( $_POST['fixed_code'] ) ) wp_send_json_error( 'Vui lòng nhập mã xác nhận cố định' );
    if ( $traffic_type === 'nocode' && empty( $_POST['nocode_screenshot_url'] ) ) wp_send_json_error( 'Vui lòng tải ảnh mô tả vị trí mã cố định' );
    if ( empty( $title ) ) $title = $keyword ?: parse_url( sitetop_them_scheme( $target_url ), PHP_URL_HOST );

    // Check customer balance
    $min_balance = floatval( sitetop_get_option( 'customer_min_balance', 20000 ) );
    if ( function_exists( 'sitetop_get_customer_balance_amount' ) ) {
        $balance = sitetop_get_customer_balance_amount( $user_id );
        // M-failopen: treat a balance-lookup error (false) as "cannot verify → reject", NOT skip.
        if ( $balance === false ) {
            wp_send_json_error( 'Không thể xác minh số dư, vui lòng thử lại sau.' );
        }
        if ( $balance < $min_balance ) {
            wp_send_json_error( 'Số dư không đủ. Yêu cầu tối thiểu ' . sitetop_format_money( $min_balance ) );
        }
    }

    // Get price
    $price_key = '';
    if ( $task_type === 'keyword_search' ) $price_key = 'keyword_price_' . $traffic_type;
    else $price_key = 'direct_price_' . $traffic_type;
    $price_per_view = function_exists( 'sitetop_gia_co_ban_cho_khach' ) ? sitetop_gia_co_ban_cho_khach( $user_id, $task_type, $traffic_type ) : floatval( sitetop_get_option( $price_key, 1200 ) ); // giá riêng khách (08/10/2026), không có → giá gốc

    // Onsite extra cost
    $onsite_extra = array(70=>(int)sitetop_get_option('onsite_extra_70',0),80=>(int)sitetop_get_option('onsite_extra_80',100),90=>(int)sitetop_get_option('onsite_extra_90',200),100=>(int)sitetop_get_option('onsite_extra_100',300),120=>(int)sitetop_get_option('onsite_extra_120',400),150=>(int)sitetop_get_option('onsite_extra_150',500));
    $price_per_view += $onsite_extra[ $onsite_time ] ?? 0;

    // User reward (base + onsite extra for user)
    /* Gom về sitetop_user_reward_cho_camp() (06/10/2026): VNĐ ra đúng số cũ, USD ra USD/view. */
    $user_reward = sitetop_user_reward_cho_camp( $task_type, $traffic_type, $onsite_time );

    // Create order
    $wpdb->insert( $prefix . 'customer_orders', array(
        'customer_id'       => $user_id,
        'customer_username' => wp_get_current_user()->user_login,
        'task_type'         => $task_type,
        'title'             => $title,
        'task_url'          => $target_url,
        'quantity'          => $quantity,
        'completed'         => 0,
        'price_per_task'    => $price_per_view,
        'total_amount'      => $price_per_view * $quantity,
        'amount_spent'      => 0,
        'status'            => 'pending',
        'created_at'        => sitetop_current_time(),
        'updated_at'        => sitetop_current_time(),
    ));
    $order_id = $wpdb->insert_id;
    if ( ! $order_id ) wp_send_json_error( 'Lỗi tạo đơn hàng' );

    // Screenshot URLs (already uploaded to ImgBB via AJAX)
    $screenshot_desktop_url = esc_url_raw( $_POST['screenshot_desktop_url'] ?? '' );
    $screenshot_mobile_url  = esc_url_raw( $_POST['screenshot_mobile_url'] ?? '' );
    $nocode_screenshot_url  = esc_url_raw( $_POST['nocode_screenshot_url'] ?? '' );
    $step2_image_url        = esc_url_raw( $_POST['step2_image_url'] ?? '' );

    // Create campaign
    $wpdb->insert( $prefix . 'keyword_campaigns', array(
        'customer_id'            => $user_id,
        'order_id'               => $order_id,
        'title'                  => $title,
        'keyword'                => $keyword,
        'target_url'             => $target_url,
        'destination_urls'       => wp_json_encode( $destination_urls ),
        'traffic_type'           => $traffic_type,
        'campaign_type'          => $task_type,
        'onsite_time'            => $onsite_time,
        'quantity'               => $quantity,
        'completed'              => 0,
        'price_per_view'         => $price_per_view,
        'user_reward'            => $user_reward,
        'daily_traffic'          => $daily_traffic,
        'fixed_code'             => ( $traffic_type === 'nocode' ) ? sanitize_text_field( $_POST['fixed_code'] ?? '' ) : null,
        'screenshot_desktop_url' => $screenshot_desktop_url,
        'screenshot_mobile_url'  => $screenshot_mobile_url,
        'nocode_screenshot_url'  => $nocode_screenshot_url,
        'step2_image_url'        => ( $traffic_type === '2step' ) ? $step2_image_url : '',
        'serp_page'              => ( $task_type === 'keyword_search' ) ? max( 1, min( 10, intval( $_POST['serp_page'] ?? 1 ) ) ) : 1, // khách chọn vị trí trên Google (11/12/2026)
        'status'                 => 'pending',
        'created_at'             => sitetop_current_time(),
        'updated_at'             => sitetop_current_time(),
    ));

    $new_campaign_id = (int) $wpdb->insert_id;
    if ( ! $new_campaign_id ) wp_send_json_error( 'Lỗi tạo chiến dịch' );

    // Thông báo admin (Telegram nếu bật, ngược lại email) — đây là đường tạo campaign của KHÁCH
    // qua dashboard; trước đây KHÔNG gọi notify nên admin "im lặng không biết" (lesson #4).
    if ( function_exists( 'sitetop_send_new_campaign_email' ) ) {
        sitetop_send_new_campaign_email( $new_campaign_id );
    }
    // Khách bật TỰ DUYỆT (10/12/2026) → duyệt ngay như admin bấm Duyệt; không qua được kiểm thì vẫn Chờ duyệt.
    $_da_tu_duyet = function_exists( 'sitetop_tu_duyet_sau_tao' ) && sitetop_tu_duyet_sau_tao( $new_campaign_id, $user_id );

    delete_transient( 'sitetop_eligible_campaigns' );
    wp_send_json_success( $_da_tu_duyet ? 'Chiến dịch đã được tạo và tự động duyệt' : 'Chiến dịch đã được tạo thành công' );
});

/* ============================================================
   AJAX: Customer Toggle Campaign (pause/resume)
   ============================================================ */
add_action( 'wp_ajax_sitetop_customer_toggle_campaign', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    sitetop_require_customer_role();

    global $wpdb;
    $prefix      = $wpdb->prefix . 'sitetop_';
    $user_id     = get_current_user_id();
    sitetop_block_banned_customer( $user_id );
    $campaign_id = absint( $_POST['campaign_id'] ?? 0 );
    $new_status  = sanitize_text_field( $_POST['status'] ?? '' );

    if ( ! $campaign_id ) wp_send_json_error( 'Thiếu campaign ID' );
    if ( ! in_array( $new_status, array( 'active', 'paused' ) ) ) wp_send_json_error( 'Trạng thái không hợp lệ' );

    $campaign = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$prefix}keyword_campaigns WHERE id=%d AND customer_id=%d", $campaign_id, $user_id
    ) );
    if ( ! $campaign ) wp_send_json_error( 'Chiến dịch không tồn tại' );

    // Only allow toggle between active <-> paused
    if ( $new_status === 'active' && $campaign->status !== 'paused' ) wp_send_json_error( 'Chỉ có thể tiếp tục chiến dịch đang tạm dừng' );
    if ( $new_status === 'paused' && $campaign->status !== 'active' ) wp_send_json_error( 'Chỉ có thể tạm dừng chiến dịch đang chạy' );

    // If resuming, check customer balance
    if ( $new_status === 'active' && function_exists( 'sitetop_get_customer_balance_amount' ) ) {
        $balance = sitetop_get_customer_balance_amount( $user_id );
        $min_balance = floatval( sitetop_get_option( 'customer_min_balance', 20000 ) );
        $required = $min_balance + max( floatval( $campaign->price_per_view ), 5000 );
        if ( $balance === false ) {
            wp_send_json_error( 'Không thể xác minh số dư, vui lòng thử lại sau.' );
        }
        if ( $balance <= $required ) {
            wp_send_json_error( 'Số dư không đủ để tiếp tục chiến dịch. Cần tối thiểu ' . sitetop_format_money( $required ) );
        }
    }

    $wpdb->update( $prefix . 'keyword_campaigns', array( 'status' => $new_status ), array( 'id' => $campaign_id ) );
    // Sync order status
    if ( $campaign->order_id ) {
        $wpdb->update( $prefix . 'customer_orders', array( 'status' => $new_status ), array( 'id' => $campaign->order_id ) );
    }

    $label = $new_status === 'paused' ? 'Đã tạm dừng chiến dịch' : 'Đã tiếp tục chiến dịch';
    wp_send_json_success( $label );
});

/* ============================================================
   AJAX: Customer Get Campaign Detail
   ============================================================ */
add_action( 'wp_ajax_sitetop_customer_get_campaign', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    sitetop_require_customer_role();

    global $wpdb;
    $prefix      = $wpdb->prefix . 'sitetop_';
    $user_id     = get_current_user_id();
    $campaign_id = absint( $_POST['campaign_id'] ?? 0 );

    $c = $wpdb->get_row( $wpdb->prepare(
        "SELECT kc.*, co.task_type FROM {$prefix}keyword_campaigns kc
         LEFT JOIN {$prefix}customer_orders co ON kc.order_id = co.id
         WHERE kc.id=%d AND kc.customer_id=%d", $campaign_id, $user_id
    ) );
    if ( ! $c ) wp_send_json_error( 'Không tìm thấy chiến dịch' );

    $today = date( 'Y-m-d', strtotime( sitetop_current_time() ) );
    $today_views = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$prefix}shortlink_visits WHERE campaign_id=%d AND customer_paid=1 AND DATE(created_at)=%s", $campaign_id, $today
    ) );
    if ( function_exists( 'sitetop_dc_hn_cua_camp' ) ) $today_views = max( 0, $today_views + sitetop_dc_hn_cua_camp( $campaign_id, $today ) ); // (15/11/2026)
    $total_completed = (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$prefix}shortlink_visits WHERE campaign_id=%d AND customer_paid=1", $campaign_id
    ) );
    if ( function_exists( 'sitetop_dc_chay_cua_camp_nhieu' ) ) { $_dc = sitetop_dc_chay_cua_camp_nhieu( array( $campaign_id ) ); $total_completed = max( 0, $total_completed + (int) ( $_dc[ $campaign_id ] ?? 0 ) ); } // (15/11/2026)

    wp_send_json_success( array(
        'id'              => $c->id,
        'title'           => $c->title,
        'keyword'         => $c->keyword,
        'target_url'      => $c->target_url,
        'destination_urls' => sitetop_campaign_destinations( $c ),
        'task_type'       => $c->task_type ?? 'keyword_search',
        'traffic_type'    => $c->traffic_type,
        'onsite_time'     => $c->onsite_time,
        'price_per_view'  => $c->price_per_view,
        'daily_traffic'   => $c->daily_traffic,
        'quantity'        => $c->quantity,
        'completed'       => $total_completed,
        'today_views'     => $today_views,
        'status'          => $c->status,
        'tu_duyet'        => ( function_exists( 'sitetop_khach_tu_duyet' ) && sitetop_khach_tu_duyet( $user_id ) ) ? 1 : 0, // sửa camp không cần chờ duyệt lại
        'screenshot_desktop_url' => $c->screenshot_desktop_url,
        'screenshot_mobile_url'  => $c->screenshot_mobile_url,
        'created_at'      => $c->created_at,
        'reject_reason'   => $c->reject_reason,
        'fixed_code'      => $c->fixed_code,
        'nocode_screenshot_url' => $c->nocode_screenshot_url ?? '',
        'step2_image_url' => $c->step2_image_url ?? '',
        'serp_page'       => max( 1, (int) ( $c->serp_page ?? 1 ) ), // vị trí trên Google admin đặt (11/12/2026)
    ) );
});

/* ============================================================
   AJAX: Customer Edit Campaign
   ============================================================ */
add_action( 'wp_ajax_sitetop_customer_edit_campaign', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    sitetop_require_customer_role();

    global $wpdb;
    $prefix      = $wpdb->prefix . 'sitetop_';
    $user_id     = get_current_user_id();
    sitetop_block_banned_customer( $user_id );
    $campaign_id = absint( $_POST['campaign_id'] ?? 0 );

    if ( ! $campaign_id ) wp_send_json_error( 'Thiếu campaign ID' );

    $campaign = $wpdb->get_row( $wpdb->prepare(
        "SELECT kc.*, co.task_type FROM {$prefix}keyword_campaigns kc
         LEFT JOIN {$prefix}customer_orders co ON co.id = kc.order_id
         WHERE kc.id=%d AND kc.customer_id=%d", $campaign_id, $user_id
    ) );
    if ( ! $campaign ) wp_send_json_error( 'Chiến dịch không tồn tại' );
    if ( ! in_array( $campaign->status, array( 'pending', 'active', 'paused' ) ) ) {
        wp_send_json_error( 'Không thể chỉnh sửa chiến dịch ở trạng thái này' );
    }

    $data = array( 'updated_at' => sitetop_current_time() );
    $needs_reapproval = false;

    $task_type = $campaign->task_type ?? 'keyword_search';

    // Fields that require re-approval
    if ( isset( $_POST['keyword'] ) ) {
        $new_keyword = sanitize_text_field( $_POST['keyword'] );
        if ( $task_type === 'keyword_search' && trim( $new_keyword ) === '' ) {
            wp_send_json_error( 'Từ khóa không được để trống' );
        }
        if ( $new_keyword !== ( $campaign->keyword ?? '' ) ) { $needs_reapproval = true; }
        $data['keyword'] = $new_keyword;
    }
    if ( isset( $_POST['destination_urls'] ) ) {
        $dest = sitetop_sanitize_destination_urls( $_POST['destination_urls'], $task_type === 'traffic_direct' );
        if ( $dest['error'] ) wp_send_json_error( $dest['error'] );
        $encoded = wp_json_encode( $dest['urls'] );
        if ( $encoded !== ( $campaign->destination_urls ?? '' ) ) { $needs_reapproval = true; }
        $data['destination_urls'] = $encoded;
        $data['target_url']       = $dest['urls'][0];
    } elseif ( isset( $_POST['target_url'] ) ) {
        // Client cũ chỉ gửi 1 URL → vẫn nhận, và đồng bộ luôn vào danh sách.
        $url = esc_url_raw( $_POST['target_url'] );
        if ( empty( $url ) ) wp_send_json_error( 'URL không hợp lệ' );
        if ( $url !== ( $campaign->target_url ?? '' ) ) { $needs_reapproval = true; }
        $data['target_url']       = $url;
        $data['destination_urls'] = wp_json_encode( array( $url ) );
    }
    if ( isset( $_POST['title'] ) ) {
        $new_title = sanitize_text_field( $_POST['title'] );
        if ( $new_title !== ( $campaign->title ?? '' ) ) { $needs_reapproval = true; }
        $data['title'] = $new_title;
    }
    if ( isset( $_POST['traffic_type'] ) ) {
        $new_tt = sanitize_text_field( $_POST['traffic_type'] );
        if ( in_array( $new_tt, array( '1step', '2step', 'nocode' ) ) ) {
            if ( $new_tt !== ( $campaign->traffic_type ?? '1step' ) ) { $needs_reapproval = true; }
            $data['traffic_type'] = $new_tt;
        }
    }
    if ( isset( $_POST['onsite_time'] ) ) {
        $new_os = intval( $_POST['onsite_time'] );
        $allowed_os = array( 70, 80, 90, 100, 120, 150 );
        if ( in_array( $new_os, $allowed_os ) ) {
            if ( $new_os !== intval( $campaign->onsite_time ?? 70 ) ) { $needs_reapproval = true; }
            $data['onsite_time'] = $new_os;
        }
    }

    // Daily traffic — đổi quota → bắt admin duyệt lại (chống lách quota)
    if ( isset( $_POST['daily_traffic'] ) ) {
        $new_dt = max( 1, min( 5000, intval( $_POST['daily_traffic'] ) ) );
        if ( $new_dt !== intval( $campaign->daily_traffic ?? 0 ) ) { $needs_reapproval = true; }
        $data['daily_traffic'] = $new_dt;
    }

    // Vị trí trên Google (11/12/2026): khách tự chỉnh, chỉ camp từ khoá, không bắt duyệt lại.
    if ( isset( $_POST['serp_page'] ) && $task_type === 'keyword_search' ) {
        $data['serp_page'] = max( 1, min( 10, intval( $_POST['serp_page'] ) ) );
    }

    // Mã cố định — trước đây handler này bỏ qua hoàn toàn fixed_code, nên sửa camp nocode
    // xong lưu thì mã không được ghi, và tệ hơn: đổi camp sang nocode thì traffic_type='nocode'
    // được ghi kèm fixed_code NULL → camp không bao giờ hoàn thành được.
    if ( isset( $_POST['fixed_code'] ) ) {
        $new_fc = sanitize_text_field( $_POST['fixed_code'] );
        if ( $new_fc !== ( $campaign->fixed_code ?? '' ) ) { $needs_reapproval = true; }
        $data['fixed_code'] = $new_fc;
    }
    if ( ! empty( $_POST['nocode_screenshot_url'] ) ) {
        $data['nocode_screenshot_url'] = esc_url_raw( $_POST['nocode_screenshot_url'] );
        $needs_reapproval = true;
    }

    // Ảnh link nội bộ của gói 2 bước — cùng lỗ hổng như fixed_code: form sửa trước đây
    // không gửi và handler không đọc, nên đổi camp sang 2step là ra camp thiếu ảnh.
    if ( ! empty( $_POST['step2_image_url'] ) ) {
        $data['step2_image_url'] = esc_url_raw( $_POST['step2_image_url'] );
        $needs_reapproval = true;
    }

    /* Chốt cuối phía server: camp nocode PHẢI có mã. Client cũ (hoặc người tự gọi AJAX)
       không gửi fixed_code vẫn đổi được traffic_type sang nocode — chặn ngay tại đây,
       không dựa vào validate ở trình duyệt. */
    $final_tt = $data['traffic_type'] ?? $campaign->traffic_type ?? '1step';
    if ( $final_tt === 'nocode' ) {
        $final_fc = trim( (string) ( $data['fixed_code'] ?? $campaign->fixed_code ?? '' ) );
        if ( $final_fc === '' ) {
            wp_send_json_error( 'Gói Mã cố định bắt buộc có mã xác nhận. Vui lòng nhập mã rồi lưu lại.' );
        }
    }

    // Screenshot URLs (already uploaded to ImgBB via AJAX) require re-approval
    foreach ( array( 'screenshot_desktop_url', 'screenshot_mobile_url' ) as $col ) {
        if ( ! empty( $_POST[ $col ] ) ) {
            $data[ $col ] = esc_url_raw( $_POST[ $col ] );
            $needs_reapproval = true;
        }
    }

    // Recalculate price if traffic_type or onsite_time changed
    $traffic_type = $data['traffic_type'] ?? $campaign->traffic_type ?? '1step';
    $onsite_time  = $data['onsite_time'] ?? intval( $campaign->onsite_time ?? 70 );

    $price_key = ( $task_type === 'keyword_search' ) ? 'keyword_price_' : 'direct_price_';
    $price_per_view = function_exists( 'sitetop_gia_co_ban_cho_khach' ) ? sitetop_gia_co_ban_cho_khach( $user_id, $task_type, $traffic_type ) : floatval( sitetop_get_option( $price_key . $traffic_type, 1200 ) ); // giá riêng khách (08/10/2026)
    $onsite_extra = array(70=>(int)sitetop_get_option('onsite_extra_70',0),80=>(int)sitetop_get_option('onsite_extra_80',100),90=>(int)sitetop_get_option('onsite_extra_90',200),100=>(int)sitetop_get_option('onsite_extra_100',300),120=>(int)sitetop_get_option('onsite_extra_120',400),150=>(int)sitetop_get_option('onsite_extra_150',500));
    $price_per_view += $onsite_extra[ $onsite_time ] ?? 0;

    /* Gom về sitetop_user_reward_cho_camp() (06/10/2026): VNĐ ra đúng số cũ, USD ra USD/view. */
    $user_reward = sitetop_user_reward_cho_camp( $task_type, $traffic_type, $onsite_time );

    $data['price_per_view'] = $price_per_view;
    $data['user_reward']    = $user_reward;

    // Set to pending if significant changes
    /* Khách được bật Tự duyệt (13/12/2026): camp đang chạy vẫn ghi 'pending' rồi duyệt ngay bên dưới bằng đúng hàm admin
       duyệt (kiểm từ khoá + số dư); camp đang tạm dừng thì áp dụng thay đổi và giữ tạm dừng. */
    $_tu_duyet = function_exists( 'sitetop_khach_tu_duyet' ) && sitetop_khach_tu_duyet( $user_id );
    if ( $needs_reapproval && $campaign->status !== 'pending' && ! ( $_tu_duyet && $campaign->status === 'paused' ) ) {
        $data['status'] = 'pending';
    }

    $wpdb->update( $prefix . 'keyword_campaigns', $data, array( 'id' => $campaign_id ) );
    // Cầu nối: khách sửa camp đang chia cho pool (daily, onsite, loại…; có thể về pending) → báo pool ngay.
    if ( function_exists( 'sitetop_cn_camp_duoc_chia' ) && sitetop_cn_camp_duoc_chia( $campaign_id ) ) sitetop_cn_nguon_bao_doi( 'khach_sua' );

    // Sync order
    if ( $campaign->order_id ) {
        $order_data = array( 'updated_at' => sitetop_current_time(), 'price_per_task' => $price_per_view );
        if ( isset( $data['title'] ) )      $order_data['title']    = $data['title'];
        if ( isset( $data['target_url'] ) )  $order_data['task_url'] = $data['target_url'];
        if ( isset( $data['status'] ) )      $order_data['status']   = $data['status'];
        $wpdb->update( $prefix . 'customer_orders', $order_data, array( 'id' => $campaign->order_id ) );
    }

    delete_transient( 'sitetop_eligible_campaigns' );

    if ( $_tu_duyet ) {
        if ( ( $data['status'] ?? $campaign->status ) !== 'pending' ) wp_send_json_success( 'Đã cập nhật chiến dịch' );
        $_kq_duyet = sitetop_tu_duyet_sau_sua( $campaign_id, $user_id );
        if ( $_kq_duyet === true ) wp_send_json_success( 'Đã cập nhật và tự động duyệt — thay đổi áp dụng ngay' );
        wp_send_json_success( 'Đã cập nhật. Chiến dịch đang Chờ duyệt' . ( is_string( $_kq_duyet ) ? ' (chưa tự động duyệt được: ' . $_kq_duyet . ')' : '' ) . '.' );
    }

    $msg = $needs_reapproval && $campaign->status !== 'pending'
        ? 'Đã cập nhật. Chiến dịch chuyển về Chờ duyệt.'
        : 'Đã cập nhật chiến dịch';
    wp_send_json_success( $msg );
});

/* ============================================================
   AJAX: Customer Delete Campaign (only paused)
   ============================================================ */
add_action( 'wp_ajax_sitetop_customer_delete_campaign', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    sitetop_require_customer_role();

    global $wpdb;
    $prefix      = $wpdb->prefix . 'sitetop_';
    $user_id     = get_current_user_id();
    $campaign_id = absint( $_POST['campaign_id'] ?? 0 );

    if ( ! $campaign_id ) wp_send_json_error( 'Thiếu campaign ID' );

    $campaign = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$prefix}keyword_campaigns WHERE id=%d AND customer_id=%d", $campaign_id, $user_id
    ) );
    if ( ! $campaign ) wp_send_json_error( 'Chiến dịch không tồn tại' );
    if ( $campaign->status !== 'paused' ) wp_send_json_error( 'Chỉ có thể xóa chiến dịch đang tạm dừng' );

    // Soft delete - preserve for financial audit trail
    $now = sitetop_current_time();
    $wpdb->update( $prefix . 'keyword_campaigns', array( 'status' => 'deleted', 'updated_at' => $now ), array( 'id' => $campaign_id ) );
    if ( $campaign->order_id ) {
        $wpdb->update( $prefix . 'customer_orders', array( 'status' => 'deleted', 'updated_at' => $now ), array( 'id' => $campaign->order_id ) );
    }
    delete_transient( 'sitetop_eligible_campaigns' );
    if ( function_exists( 'sitetop_cn_nguon_bao_doi' ) ) sitetop_cn_nguon_bao_doi( 'khach_xoa' ); // cầu nối: báo pool
    wp_send_json_success( 'Đã xóa chiến dịch' );
});

/* ============================================================
   AJAX: Edit Shortlink
   ============================================================ */
add_action( 'wp_ajax_sitetop_edit_shortlink', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );

    global $wpdb;
    $prefix  = $wpdb->prefix . 'sitetop_';
    $link_id = intval( $_POST['link_id'] ?? 0 );
    $user_id = get_current_user_id();

    $link = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}user_shortlinks WHERE id=%d AND user_id=%d", $link_id, $user_id ) );
    if ( ! $link ) wp_send_json_error( 'Link không tồn tại' );

    $data = array();
    if ( isset( $_POST['url'] ) ) $data['original_url'] = esc_url_raw( $_POST['url'] );
    if ( isset( $_POST['fallback_url'] ) ) $data['fallback_url'] = esc_url_raw( $_POST['fallback_url'] );
    if ( isset( $_POST['alias'] ) ) {
        $tho   = trim( (string) $_POST['alias'] );
        $alias = sanitize_title( $tho );
        if ( $tho === '' ) {
            $data['alias'] = null;                 // để trống = gỡ bí danh
        } elseif ( $alias === $link->alias ) {
            // không đổi gì
        } else {
            /* Trước đây nếu sanitize_title() trả về rỗng (user gõ toàn ký tự lạ)
               thì cả hai nhánh đều trượt và bí danh bị BỎ QUA IM LẶNG — user tưởng
               đã lưu. Giờ báo lỗi rõ ràng. */
            if ( function_exists( 'sitetop_alias_available' ) ) {
                $loi = sitetop_alias_available( $alias );
                if ( $loi !== '' ) wp_send_json_error( $loi );
            }
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$prefix}user_shortlinks WHERE (alias=%s OR code=%s) AND id!=%d", $alias, $alias, $link_id ) );
            if ( $exists ) wp_send_json_error( 'Bí danh đã tồn tại' );
            $data['alias'] = $alias;
        }
    }

    if ( ! empty( $data ) ) {
        $wpdb->update( $prefix . 'user_shortlinks', $data, array( 'id' => $link_id ) );
    }
    wp_send_json_success( 'Đã cập nhật' );
});

/* ============================================================
   AJAX: User tự xoá shortlink của mình — XOÁ MỀM
   ------------------------------------------------------------
   Bản ghi KHÔNG bị xoá khỏi bảng. Toàn bộ lượt truy cập, số view
   hoàn thành và tiền đã kiếm giữ nguyên để admin còn đối soát —
   đó là chứng từ tài chính, mất là không dựng lại được.

   Chỉ đổi status sang 'deleted', đúng giá trị tab Shortlink của
   admin vẫn dùng. Hệ quả kéo theo, đều là mong muốn:
     · sitetop_get_shortlink_by_code_or_alias() chỉ nhận 'active'
       nên link ngừng chuyển hướng ngay.
     · đường reuse của /st cũng chỉ tìm 'active' nên lần rút gọn
       sau cho cùng URL sẽ sinh link mới, không hồi sinh link cũ.
   ============================================================ */
add_action( 'wp_ajax_sitetop_delete_shortlink', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );

    global $wpdb;
    $prefix  = $wpdb->prefix . 'sitetop_';
    $link_id = intval( $_POST['link_id'] ?? 0 );
    $user_id = get_current_user_id();

    $link = $wpdb->get_row( $wpdb->prepare(
        "SELECT id, status FROM {$prefix}user_shortlinks WHERE id=%d AND user_id=%d",
        $link_id, $user_id
    ) );
    if ( ! $link ) wp_send_json_error( 'Link không tồn tại' );
    if ( $link->status === 'deleted' ) wp_send_json_error( 'Link đã xoá rồi' );

    /* deleted_at/deleted_by có thể chưa có nếu ALTER của migration hỏng — vẫn
       phải xoá được, chỉ là mất dấu vết, nên chèn có điều kiện. */
    $data = array( 'status' => 'deleted' );
    $co   = $wpdb->get_col( "SHOW COLUMNS FROM {$prefix}user_shortlinks" );
    if ( in_array( 'deleted_at', $co, true ) ) $data['deleted_at'] = sitetop_current_time();
    if ( in_array( 'deleted_by', $co, true ) ) $data['deleted_by'] = $user_id;

    $ok = $wpdb->update( $prefix . 'user_shortlinks', $data, array( 'id' => $link_id, 'user_id' => $user_id ) );
    if ( $ok === false ) wp_send_json_error( 'Không xoá được, thử lại' );

    wp_send_json_success( 'Đã xoá link' );
});


/* ============================================================
   AJAX: Get Link Visits
   ============================================================ */
add_action( 'wp_ajax_sitetop_get_link_visits', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );

    global $wpdb;
    $prefix  = $wpdb->prefix . 'sitetop_';
    $link_id = intval( $_POST['link_id'] ?? 0 );
    $user_id = get_current_user_id();

    $link = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}user_shortlinks WHERE id=%d AND user_id=%d", $link_id, $user_id ) );
    if ( ! $link ) wp_send_json_error( 'Link không tồn tại' );

    $visits = $wpdb->get_results( $wpdb->prepare(
        "SELECT v.created_at, v.ip_address, v.user_agent, v.step, v.reward_paid, v.reward_amount
         FROM {$prefix}shortlink_visits v WHERE v.shortlink_id=%d AND v.reward_paid=1 ORDER BY v.created_at DESC LIMIT 20", $link_id
    ) );

    if ( empty( $visits ) ) {
        wp_send_json_success( array( 'html' => '' ) );
    }

    $html = '<div style="font-size:12px;color:#6B7280;margin-bottom:8px"><strong>' . count( $visits ) . '</strong> lượt gần nhất</div>';
    $html .= '<div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:12px;white-space:nowrap"><thead><tr style="background:#F7F5F0">';
    $html .= '<th style="padding:8px;text-align:left;white-space:nowrap">Thời gian</th>';
    $html .= '<th style="padding:8px;white-space:nowrap">IP</th>';
    $html .= '<th style="padding:8px;white-space:nowrap">Thiết bị</th>';
    $html .= '<th style="padding:8px;white-space:nowrap">Kết quả</th>';
    $html .= '<th style="padding:8px;white-space:nowrap">Tiền</th>';
    $html .= '</tr></thead><tbody>';
    foreach ( $visits as $v ) {
        $ua = $v->user_agent ?? '';
        $device = 'Unknown';
        if ( stripos($ua,'Android') !== false ) $device = 'Android';
        elseif ( stripos($ua,'iPhone') !== false ) $device = 'iPhone';
        elseif ( stripos($ua,'Windows') !== false ) $device = 'Windows';
        elseif ( stripos($ua,'Mac') !== false ) $device = 'macOS';

        $html .= '<tr style="border-bottom:1px solid #F0EDE6">';
        $html .= '<td style="padding:8px;white-space:nowrap">' . date('d/m H:i', strtotime($v->created_at)) . '</td>';
        $html .= '<td style="padding:8px;white-space:nowrap"><code style="font-size:10px">' . esc_html( substr($v->ip_address, 0, 20) ) . '</code></td>';
        $html .= '<td style="padding:8px;white-space:nowrap">' . esc_html($device) . '</td>';
        $html .= '<td style="padding:8px;white-space:nowrap"><span style="color:#059669;font-weight:600;white-space:nowrap">Hoàn thành</span></td>';
        $html .= '<td style="padding:8px;white-space:nowrap"><span style="color:#059669;font-weight:600;white-space:nowrap">+' . sitetop_format_tien_user($v->reward_amount) . '</span></td>';   // tiền USER — theo đơn vị user (06/10/2026)
        $html .= '</tr>';
    }
    $html .= '</tbody></table></div>';

    wp_send_json_success( array( 'html' => $html ) );
});

/* ============================================================
   AJAX: Reset API Token
   ============================================================ */
/* Đổi khoá Liên kết nhanh. Tách khỏi reset_api_token vì hai khoá phục vụ hai việc
   khác nhau: đổi khoá này chỉ làm chết các liên kết /st cũ, KHÔNG đụng tới API token
   nên tích hợp Cách 2/Cách 3 của user vẫn chạy bình thường. */
add_action( 'wp_ajax_sitetop_reset_quick_key', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );

    $key = wp_generate_password( 24, false );
    update_user_meta( get_current_user_id(), 'sitetop_quick_key', $key );
    wp_send_json_success( array( 'key' => $key ) );
});

add_action( 'wp_ajax_sitetop_reset_api_token', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );

    $token = wp_generate_password( 24, false );
    update_user_meta( get_current_user_id(), 'sitetop_api_token', $token );
    wp_send_json_success( array( 'token' => $token ) );
});

/* ============================================================
   AJAX: Update Profile (email + phone)
   ============================================================ */
add_action( 'wp_ajax_sitetop_update_profile', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );

    $user_id = get_current_user_id();
    $email   = sanitize_email( $_POST['email'] ?? '' );
    $phone   = sanitize_text_field( $_POST['phone'] ?? '' );

    if ( empty( $email ) || ! is_email( $email ) ) {
        wp_send_json_error( 'Email không hợp lệ' );
    }

    // Check email uniqueness
    $existing = email_exists( $email );
    if ( $existing && $existing !== $user_id ) {
        wp_send_json_error( 'Email đã được sử dụng bởi tài khoản khác' );
    }

    wp_update_user( array( 'ID' => $user_id, 'user_email' => $email ) );
    update_user_meta( $user_id, 'phone', $phone );

    wp_send_json_success( 'Cập nhật thành công' );
});

/* ============================================================
   AJAX: Change Password
   ============================================================ */
add_action( 'wp_ajax_sitetop_change_password', function() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );

    $user = wp_get_current_user();
    $current  = $_POST['current_password'] ?? '';
    $new_pass = $_POST['new_password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    if ( ! wp_check_password( $current, $user->user_pass, $user->ID ) ) {
        wp_send_json_error( 'Mật khẩu hiện tại không đúng' );
    }
    if ( strlen( $new_pass ) < 6 ) {
        wp_send_json_error( 'Mật khẩu mới tối thiểu 6 ký tự' );
    }
    if ( $new_pass !== $confirm ) {
        wp_send_json_error( 'Mật khẩu xác nhận không khớp' );
    }

    wp_set_password( $new_pass, $user->ID );
    // Re-login after password change
    wp_set_auth_cookie( $user->ID );

    wp_send_json_success( 'Đổi mật khẩu thành công' );
});
