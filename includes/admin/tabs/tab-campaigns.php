<?php if(!defined('ABSPATH'))exit;
if(!current_user_can('manage_options')) return;

global $wpdb;
$prefix = $wpdb->prefix . 'sitetop_';

/* XOÁ HÀNG LOẠT (21/09/2026) — ô tích ở tab "Tạm dừng" và "Đã xóa".
   Mỗi camp đi qua ĐÚNG hàm của nút xoá từng camp, nên mọi chốt an toàn giữ nguyên:
   - Tab Tạm dừng -> xoá mềm. Máy chủ tự kiểm lại: chỉ nhận camp ĐANG tạm dừng, một request
     tự chế gửi ID camp đang chạy vào đây cũng bị bỏ qua.
   - Tab Đã xóa -> xoá vĩnh viễn. sitetop_xoa_vinh_vien_campaign() tự đòi trạng thái 'deleted'
     và không bao giờ đụng giao dịch tiền hay lịch sử lượt xem.
   Không tin danh sách ID từ trình duyệt: ép số nguyên, bỏ trùng, tối đa 500 một lần. */
if(isset($_POST['campaign_bulk_action']) && wp_verify_nonce($_POST['_wpnonce'] ?? '','sitetop_campaign_bulk')){
    $bulk = sanitize_text_field($_POST['campaign_bulk_action']);
    $ids  = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($_POST['campaign_ids'] ?? array()))))), 0, 500);
    $xong = 0; $bo_qua = array();
    foreach($ids as $cid){
        if($bulk === 'delete'){
            $st = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$prefix}keyword_campaigns WHERE id=%d", $cid));
            $kq = ($st === 'paused') ? sitetop_xoa_mem_campaign($cid) : new WP_Error('not_paused', 'không ở trạng thái Tạm dừng');
        } elseif($bulk === 'hard_delete'){
            $kq = sitetop_xoa_vinh_vien_campaign($cid);
        } else {
            break;
        }
        if(is_wp_error($kq)) $bo_qua[] = $cid; else $xong++;
    }
    delete_transient('sitetop_eligible_campaigns');
    if($xong){
        echo '<div class="notice notice-warning"><p>'.($bulk === 'hard_delete'
            ? 'Đã xóa vĩnh viễn <b>'.$xong.'</b> chiến dịch khỏi cơ sở dữ liệu. Lịch sử lượt xem và giao dịch tiền vẫn được giữ nguyên để đối soát.'
            : 'Đã xóa <b>'.$xong.'</b> chiến dịch (chuyển sang tab Đã xóa).').'</p></div>';
    }
    if($bo_qua){
        echo '<div class="notice notice-error"><p>Bỏ qua '.count($bo_qua).' chiến dịch không đúng trạng thái hoặc không còn tồn tại: #'
            .esc_html(implode(', #', $bo_qua)).'</p></div>';
    }
}

// Handle actions
if(isset($_POST['campaign_action']) && wp_verify_nonce($_POST['_wpnonce'],'sitetop_campaign_action')){
    $campaign_id = intval($_POST['campaign_id'] ?? 0);
    $action = sanitize_text_field($_POST['campaign_action']);

    // Fetch campaign to get order_id for syncing
    $campaign_row = ($action !== 'create') ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$prefix}keyword_campaigns WHERE id=%d", $campaign_id)) : null;

    if($action === 'approve'){
        if(!$campaign_row){ echo '<div class="notice notice-error"><p>Không tìm thấy chiến dịch.</p></div>'; }
        else {
            $result = sitetop_approve_campaign($campaign_id, get_current_user_id());
            if(is_wp_error($result)){
                echo '<div class="notice notice-error"><p>Lỗi: '.esc_html($result->get_error_message()).'</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>Chiến dịch #'.$campaign_id.' đã được duyệt.</p></div>';
            }
        }
    } elseif($action === 'pause'){
        if(!$campaign_row){ echo '<div class="notice notice-error"><p>Không tìm thấy chiến dịch.</p></div>'; }
        else {
            $now = sitetop_current_time();
            $wpdb->update($prefix.'keyword_campaigns', ['status'=>'paused','updated_at'=>$now], ['id'=>$campaign_id]);
            if($campaign_row->order_id) $wpdb->update($prefix.'customer_orders', ['status'=>'paused','updated_at'=>$now], ['id'=>$campaign_row->order_id]);
            delete_transient('sitetop_eligible_campaigns');
            if (function_exists('sitetop_cn_nguon_bao_doi')) sitetop_cn_nguon_bao_doi('admin_dung'); // cầu nối: báo pool
            echo '<div class="notice notice-warning"><p>Chiến dịch #'.$campaign_id.' đã tạm dừng.</p></div>';
        }
    } elseif($action === 'resume'){
        if(!$campaign_row){ echo '<div class="notice notice-error"><p>Không tìm thấy chiến dịch.</p></div>'; }
        else {
            // Use the balance-checked helper so a campaign can't be resumed with insufficient funds.
            $result = sitetop_resume_campaign($campaign_id);
            if(is_wp_error($result)){
                echo '<div class="notice notice-error"><p>Lỗi: '.esc_html($result->get_error_message()).'</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>Chiến dịch #'.$campaign_id.' đã tiếp tục.</p></div>';
            }
        }
    } elseif($action === 'reject'){
        $reason = isset($_POST['reject_reason']) ? sanitize_text_field($_POST['reject_reason']) : '';
        if(!$campaign_row){ echo '<div class="notice notice-error"><p>Không tìm thấy chiến dịch.</p></div>'; }
        else {
            $now = sitetop_current_time();
            $wpdb->update($prefix.'keyword_campaigns', ['status'=>'rejected','reject_reason'=>$reason,'updated_at'=>$now], ['id'=>$campaign_id]);
            if (function_exists('sitetop_cn_nguon_bao_doi')) sitetop_cn_nguon_bao_doi('admin_tu_choi'); // cầu nối: báo pool
            if($campaign_row->order_id) $wpdb->update($prefix.'customer_orders', ['status'=>'rejected','reject_reason'=>$reason,'updated_at'=>$now], ['id'=>$campaign_row->order_id]);
            echo '<div class="notice notice-error"><p>Chiến dịch #'.$campaign_id.' đã bị từ chối.</p></div>';
        }
    } elseif($action === 'delete'){
        if(!$campaign_row){ echo '<div class="notice notice-error"><p>Không tìm thấy chiến dịch.</p></div>'; }
        else {
            // Soft delete - preserve for financial audit trail. Cùng một hàm với xoá hàng loạt.
            sitetop_xoa_mem_campaign($campaign_id);
            delete_transient('sitetop_eligible_campaigns');
            echo '<div class="notice notice-warning"><p>Chiến dịch #'.$campaign_id.' đã bị xóa.</p></div>';
        }
    } elseif($action === 'restore'){
        $kq = function_exists('sitetop_khoi_phuc_campaign') ? sitetop_khoi_phuc_campaign($campaign_id) : new WP_Error('x','Thiếu hàm khôi phục');
        if(is_wp_error($kq)){ echo '<div class="notice notice-error"><p>'.esc_html($kq->get_error_message()).'</p></div>'; }
        else { echo '<div class="notice notice-success"><p>Đã khôi phục chiến dịch #'.$campaign_id.' về <b>Tạm dừng</b>. Bấm ▶ ở tab Tạm dừng để chạy lại.</p></div>'; }
    } elseif($action === 'hard_delete'){
        /* XOÁ VĨNH VIỄN — không hoàn tác được.
           Chỉ động vào keyword_campaigns + customer_orders. CỐ Ý KHÔNG đụng:
             - customer_transactions: số dư khách hàng được tính LIVE bằng cách cộng bảng này,
               xoá đi là số dư tự nhảy, tiền đã trừ bỗng dưng được hoàn.
             - shortlink_visits / shortlink_reports / hourly_adjustments: bằng chứng ai đã làm
               nhiệm vụ nào, cần khi khách khiếu nại "trả tiền mà không có traffic".
           Bắt buộc camp phải đang ở trạng thái 'deleted' — tức admin đã xoá mềm một lần rồi,
           tránh bấm nhầm một phát mất luôn camp đang chạy. */
        if(!$campaign_row){ echo '<div class="notice notice-error"><p>Không tìm thấy chiến dịch.</p></div>'; }
        elseif($campaign_row->status !== 'deleted'){
            echo '<div class="notice notice-error"><p>Chỉ xoá vĩnh viễn được chiến dịch đang ở trạng thái <b>Đã xóa</b>. Hãy xóa mềm trước.</p></div>';
        } else {
            // Cùng một hàm với xoá vĩnh viễn hàng loạt (hàm tự chốt lại trạng thái 'deleted').
            sitetop_xoa_vinh_vien_campaign($campaign_id);
            delete_transient('sitetop_eligible_campaigns');
            echo '<div class="notice notice-warning"><p>Đã xóa vĩnh viễn chiến dịch #'.$campaign_id.' khỏi cơ sở dữ liệu. '
               . 'Lịch sử lượt xem và giao dịch tiền vẫn được giữ nguyên để đối soát.</p></div>';
        }
    } elseif($action === 'toggle_mobile'){
        $current = intval($campaign_row->mobile_only ?? 0);
        $wpdb->update($prefix.'keyword_campaigns', ['mobile_only' => $current ? 0 : 1, 'updated_at' => sitetop_current_time()], ['id' => $campaign_id]);
        delete_transient('sitetop_eligible_campaigns');
        echo '<div class="notice notice-success"><p>Chiến dịch #'.$campaign_id.': '.($current ? 'Đã tắt' : 'Đã bật').' chế độ chỉ điện thoại.</p></div>';
    } elseif($action === 'create'){
        $customer_id = intval($_POST['customer_id'] ?? 0);
        $keyword = sanitize_text_field($_POST['keyword'] ?? '');
        $dest_in = $_POST['destination_urls'] ?? ( isset($_POST['target_url']) ? array($_POST['target_url']) : array() );
        $task_type = sanitize_text_field($_POST['task_type'] ?? 'keyword_search');
        // Camp Direct được khai URL gọn "weba.com" (chủ site chốt 21/09/2026); loại khác giữ nguyên.
        $dest = sitetop_sanitize_destination_urls($dest_in, $task_type === 'traffic_direct');
        $target_url = $dest['error'] ? '' : $dest['urls'][0];
        $title = sanitize_text_field($_POST['title'] ?? '');
        /* Bắt gõ tay (ON/OFF từng CAMP), mặc định OFF. Search: gõ tay TỪ KHOÁ vào Google.
           Direct (thêm 21/09/2026): gõ tay URL ĐÍCH vào trình duyệt — camp Direct không có
           từ khoá nào, xem $url_nocopy trong page-unlock.php. Loại khác không có nút này. */
        $kw_bat_go_tay = (in_array($task_type, array('keyword_search','traffic_direct'), true) && !empty($_POST['kw_bat_go_tay'])) ? 1 : 0;
        /* Không yêu cầu chuyển động (04/10/2026) — mọi loại camp đều dùng được, mặc định 0. */
        $khong_doi_cd = !empty($_POST['khong_doi_cd']) ? 1 : 0;
        /* Cầu nối (07/10/2026): cho sitetop.one nhận camp này — mặc định 0, chỉ camp bật mới được gửi sang pool. */
        $cho_phep_nguon = !empty($_POST['cho_phep_nguon']) ? 1 : 0;
        $traffic_type = sanitize_text_field($_POST['traffic_type'] ?? '1step');
        $onsite_time = intval($_POST['onsite_time'] ?? 70);
        // Vi tri trang ket qua Google ma web dich dang dung. 1-10 la du: qua trang 10
        // thi user gan nhu khong bao gio tim thay.
        $serp_page = max(1, min(10, intval($_POST['serp_page'] ?? 1)));
        $daily_traffic = max(10, intval($_POST['daily_traffic'] ?? 100));
        $quantity = max(1, intval($_POST['quantity'] ?? 150));
        $price_per_view = floatval($_POST['price_per_view'] ?? 1200);
        /* Tính ở MÁY CHỦ (06/10/2026) thay vì tin số JS gửi lên — JS đọc rate VNĐ, sang USD là
           gửi 500 thành $500/view. VNĐ ra đúng số cũ (cùng công thức rate + phụ phí onsite). */
        $user_reward = sitetop_user_reward_cho_camp( $task_type, $traffic_type, $onsite_time );
        $status = sanitize_text_field($_POST['camp_status'] ?? 'active');

        if($dest['error']){
            echo '<div class="notice notice-error"><p>'.esc_html($dest['error']).'</p></div>';
        } elseif(!$customer_id || !$target_url){
            echo '<div class="notice notice-error"><p>Thiếu thông tin bắt buộc.</p></div>';
        } elseif($price_per_view <= 0){
            echo '<div class="notice notice-error"><p>Giá/lượt (KH trả) không hợp lệ — phải lớn hơn 0.</p></div>';
        } elseif($task_type === 'keyword_search' && empty($keyword)){
            echo '<div class="notice notice-error"><p>Vui lòng nhập từ khóa.</p></div>';
        } elseif($traffic_type === 'nocode' && empty($_POST['fixed_code'])){
            echo '<div class="notice notice-error"><p>Vui lòng nhập mã cố định.</p></div>';
        } elseif($traffic_type === 'nocode' && empty($_POST['nocode_screenshot_url'])){
            echo '<div class="notice notice-error"><p>Vui lòng tải ảnh mô tả vị trí mã.</p></div>';
        } else {
            if(empty($title)) $title = $keyword ?: parse_url(sitetop_them_scheme($target_url), PHP_URL_HOST);
            $customer = get_user_by('ID', $customer_id);

            // Create order
            $wpdb->insert($prefix.'customer_orders', [
                'customer_id' => $customer_id,
                'customer_username' => $customer ? $customer->user_login : '',
                'task_type' => $task_type,
                'title' => $title,
                'task_url' => $target_url,
                'quantity' => $quantity,
                'completed' => 0,
                'price_per_task' => $price_per_view,
                'total_amount' => $price_per_view * $quantity,
                'amount_spent' => 0,
                'status' => $status,
                'created_at' => sitetop_current_time(),
                'updated_at' => sitetop_current_time(),
            ]);
            $order_id = $wpdb->insert_id;

            // Screenshot URLs (already uploaded to ImgBB via AJAX)
            $screenshot_desktop_url = esc_url_raw($_POST['screenshot_desktop_url'] ?? '');
            $screenshot_mobile_url = esc_url_raw($_POST['screenshot_mobile_url'] ?? '');
            $nocode_screenshot_url = esc_url_raw($_POST['nocode_screenshot_url'] ?? '');

            // Ảnh bước 2 — chỉ có nghĩa với camp 2 bước. Link đích để trống thì widget
            // tự dùng link nội bộ đầu tiên dò được, nên không bắt buộc nhập.
            $step2_image_url  = ($traffic_type === '2step') ? esc_url_raw($_POST['step2_image_url'] ?? '') : '';
            $step2_target_url = ($traffic_type === '2step') ? esc_url_raw($_POST['step2_target_url'] ?? '') : '';

            // Create campaign
            $camp_data = [
                'customer_id' => $customer_id,
                'order_id' => $order_id,
                'title' => $title,
                'keyword' => $keyword,
                'kw_bat_go_tay' => $kw_bat_go_tay,
                'target_url' => $target_url,
                'destination_urls' => wp_json_encode($dest['urls']),
                'campaign_type' => $task_type,
                'traffic_type' => $traffic_type,
                'onsite_time' => $onsite_time,
                'serp_page' => $serp_page,
                'quantity' => $quantity,
                'completed' => 0,
                'price_per_view' => $price_per_view,
                'user_reward' => $user_reward,
                'daily_traffic' => $daily_traffic,
                'fixed_code' => ($traffic_type === 'nocode') ? sanitize_text_field($_POST['fixed_code'] ?? '') : null,
                'screenshot_desktop_url' => $screenshot_desktop_url,
                'screenshot_mobile_url' => $screenshot_mobile_url,
                'nocode_screenshot_url' => $nocode_screenshot_url,
                'step2_image_url' => $step2_image_url,
                'step2_target_url' => $step2_target_url,
                'status' => $status,
                'created_at' => sitetop_current_time(),
                'updated_at' => sitetop_current_time(),
            ];
            /* Chỉ ghi cột khi migration đã thêm xong — ghi cột chưa tồn tại là HỎNG CẢ CÂU
               INSERT, tức không tạo được chiến dịch nào. */
            if (get_option('sitetop_migration_khong_doi_cd_v1')) $camp_data['khong_doi_cd'] = $khong_doi_cd;
            if (get_option('sitetop_migration_cho_phep_nguon_v1')) $camp_data['cho_phep_nguon'] = $cho_phep_nguon;
            $wpdb->insert($prefix.'keyword_campaigns', $camp_data);
            if (!empty($camp_data['cho_phep_nguon']) && function_exists('sitetop_cn_nguon_bao_doi')) sitetop_cn_nguon_bao_doi('admin_tao'); // cầu nối: camp mới cho phép nhận nguồn
            echo '<div class="notice notice-success"><p>Đã tạo chiến dịch "'.$title.'" cho '.esc_html($customer?$customer->user_login:'#'.$customer_id).' (trạng thái: '.$status.')</p></div>';
        }
    }
}

// Filters
$status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
$search_filter = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
$where = "WHERE 1=1";
$args = array();
if($status_filter) {
    $where .= " AND kc.status = %s";
    $args[] = $status_filter;
} else {
    // Hide deleted campaigns by default
    $where .= " AND kc.status != 'deleted'";
}
if($search_filter) {
    $like = '%' . $wpdb->esc_like($search_filter) . '%';
    $where .= " AND (kc.keyword LIKE %s OR kc.target_url LIKE %s OR co.customer_username LIKE %s OR kc.title LIKE %s)";
    $args[] = $like; $args[] = $like; $args[] = $like; $args[] = $like;
}

$page_num = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
// Tab Tạm dừng / Đã xóa: hiện tới 200 camp một trang để ô "chọn tất cả" phủ hết trong một lần xoá.
$per_page = in_array($status_filter, array('paused','deleted'), true) ? 200 : 20;
$offset = ($page_num - 1) * $per_page;

// Suppress errors if table doesn't exist
$wpdb->suppress_errors(true);
$count_sql = "SELECT COUNT(*) FROM {$prefix}keyword_campaigns kc LEFT JOIN {$prefix}customer_orders co ON co.id = kc.order_id $where";
$total = !empty($args) ? (int)$wpdb->get_var($wpdb->prepare($count_sql, $args)) : (int)$wpdb->get_var($count_sql);

$data_args = $args;
$data_args[] = $per_page;
$data_args[] = $offset;
$today_camp_date = date('Y-m-d', strtotime(sitetop_current_time()));
$rows = $wpdb->get_results($wpdb->prepare(
    "SELECT kc.*, co.task_type, co.customer_username, co.quantity as order_quantity
     FROM {$prefix}keyword_campaigns kc
     LEFT JOIN {$prefix}customer_orders co ON co.id = kc.order_id
     $where
     ORDER BY kc.id DESC
     LIMIT %d OFFSET %d", $data_args
));
if(!is_array($rows)) $rows = array();
/* Tốc độ (11/10/2026): "view hôm nay" từng là truy vấn con theo từng camp với DATE(created_at)=ngày — MySQL đọc MỌI
   lượt của camp đó (đo local 800 nghìn lượt: 23,5 giây cho 20 camp; production ~3 giây). Nay MỘT truy vấn gộp cho cả
   trang, lọc khoảng created_at của hôm nay (dùng chỉ mục, production ~5 nghìn dòng/ngày). Số y hệt, vẫn tính tươi. */
$_ca_ids = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
$_ca_hom_nay = array(); $_ca_tu_one = array();
/* Camp đang chia cho sitetop.one: tách riêng phần .one đã làm (lượt gương qua shortlink pool) để hiện "từ .one x · nội bộ y"
   (chủ site 12/10/2026: "làm cách nào nhận biết bên .one đã chạy cho camp đó bao nhiêu"). */
$_sl_pool = ( function_exists( 'sitetop_cn_la_nguon' ) && sitetop_cn_la_nguon() ) ? (int) get_option( 'sitetop_cn_pool_shortlink', 0 ) : 0;
if ( $_ca_ids ) {
    $_kn_camp = sitetop_khoang_ngay( $today_camp_date );
    foreach ( (array) $wpdb->get_results( $wpdb->prepare(
        "SELECT campaign_id, COUNT(*) AS n, SUM(shortlink_id = %d) AS tu_one FROM {$prefix}shortlink_visits
         WHERE created_at >= %s AND created_at < %s AND (step='verified' OR customer_paid=1)
           AND campaign_id IN (" . implode( ',', $_ca_ids ) . ")
         GROUP BY campaign_id", $_sl_pool > 0 ? $_sl_pool : -1, $_kn_camp[0], $_kn_camp[1] ) ) as $_r ) { $_ca_hom_nay[ (int) $_r->campaign_id ] = (int) $_r->n; $_ca_tu_one[ (int) $_r->campaign_id ] = (int) $_r->tu_one; }
}
foreach ( $rows as $row ) $row->today_views = $_ca_hom_nay[ (int) $row->id ] ?? 0;
if ( function_exists( 'sitetop_dc_hn_cong_vao_camp' ) ) sitetop_dc_hn_cong_vao_camp( $rows, $today_camp_date ); // view hôm nay admin điều chỉnh (15/11/2026)
foreach ( $rows as $row ) $row->today_tu_one = $_ca_tu_one[ (int) $row->id ] ?? 0;
/* Tổng từ trước tới nay .one đã làm cho camp đang chia — chỉ đếm cho các camp bật chia trên trang (ít camp, có chỉ mục campaign_id). */
$_ca_tong_tu_one = array();
if ( $_sl_pool > 0 ) {
    $_chia = array(); foreach ( $rows as $row ) if ( ! empty( $row->cho_phep_nguon ) ) $_chia[] = (int) $row->id;
    if ( $_chia ) foreach ( (array) $wpdb->get_results( $wpdb->prepare(
        "SELECT campaign_id, COUNT(*) AS n FROM {$prefix}shortlink_visits WHERE shortlink_id = %d AND campaign_id IN (" . implode( ',', $_chia ) . ") AND (step='verified' OR customer_paid=1) GROUP BY campaign_id",
        $_sl_pool ) ) as $_r ) $_ca_tong_tu_one[ (int) $_r->campaign_id ] = (int) $_r->n;
}
foreach ( $rows as $row ) $row->tong_tu_one = $_ca_tong_tu_one[ (int) $row->id ] ?? 0;
/* Camp gương NHẬN từ .one (cầu nối hai chiều 02/12/2026): tổng .net đã làm cho camp đó — cùng công thức với .one. */
$_cn_tong_pool = array();
if ( function_exists( 'sitetop_cn_la_camp_nguon' ) ) {
    $_cn_ids = array(); foreach ( $rows as $_r0 ) if ( sitetop_cn_la_camp_nguon( $_r0 ) ) $_cn_ids[] = (int) $_r0->id;
    if ( $_cn_ids ) foreach ( (array) $wpdb->get_results( "SELECT campaign_id, COUNT(*) AS n FROM {$prefix}shortlink_visits WHERE campaign_id IN (" . implode( ',', $_cn_ids ) . ") AND (step='verified' OR customer_paid=1) GROUP BY campaign_id" ) as $_r1 ) $_cn_tong_pool[ (int) $_r1->campaign_id ] = (int) $_r1->n;
}
$wpdb->suppress_errors(false);

$total_pages = ceil(max(1,$total) / $per_page);

// Status counts (suppress errors if table missing)
$wpdb->suppress_errors(true);
$counts = $wpdb->get_results("SELECT status, COUNT(*) as cnt FROM {$prefix}keyword_campaigns GROUP BY status", OBJECT_K);
$wpdb->suppress_errors(false);
if(!is_array($counts)) $counts = array();

$status_labels = [
    'pending' => 'Chờ duyệt',
    'active' => 'Hoạt động',
    'paused' => 'Tạm dừng',
    'rejected' => 'Từ chối',
    'deleted' => 'Đã xóa',
];
?>
<div class="wrap">
<h1>Chiến dịch</h1>

<?php
$camp_active = isset($counts['active']) ? (int)$counts['active']->cnt : 0;
$camp_pending = isset($counts['pending']) ? (int)$counts['pending']->cnt : 0;
$today_camp = date('Y-m-d', strtotime(sitetop_current_time()));
$_kn_camp2 = sitetop_khoang_ngay( $today_camp );
$camp_today_completed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}shortlink_visits WHERE (step='verified' OR customer_paid=1) AND created_at >= %s AND created_at < %s", $_kn_camp2[0], $_kn_camp2[1]));
$camp_today_total = (int) $wpdb->get_var("SELECT COALESCE(SUM(daily_traffic), 0) FROM {$prefix}keyword_campaigns WHERE status = 'active'");
$month_start_camp = date('Y-m-01', strtotime(sitetop_current_time()));
$camp_month = (int) sitetop_so_lieu_admin( 'ca_thang_' . substr( $month_start_camp, 0, 7 ), 300, function () use ( $wpdb, $prefix, $month_start_camp ) {
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}shortlink_visits WHERE (step='verified' OR customer_paid=1) AND created_at >= %s", $month_start_camp));
} );
$camp_total_completed = (int) $wpdb->get_var("SELECT COALESCE(SUM(completed),0) FROM {$prefix}keyword_campaigns");
?>
<style>
.adm-dest-row{display:flex;align-items:center;gap:6px;margin-bottom:6px}
.adm-dest-row input{flex:1;min-width:0;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px}
.adm-dest-del{flex:none;width:32px;height:32px;border-radius:6px;border:1px solid #ddd;background:#fff;color:#787c82;
    font-size:18px;line-height:1;cursor:pointer}
.adm-dest-del:hover{background:#fdeced;border-color:#f0b6ba;color:#d63638}
.adm-dest-add{display:inline-block;margin-top:2px;padding:6px 12px;border-radius:6px;border:1px dashed #2271b1;
    background:transparent;color:#2271b1;font-size:12px;font-weight:600;cursor:pointer}
.adm-dest-add:hover{background:#f0f6fc}
.adm-dest-hint{font-size:11px;color:#787c82;margin-top:5px;line-height:1.5}
.camp-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.camp-stat{border-radius:12px;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;gap:14px}
.camp-stat.cs1{background:#eff6ff;border:2px solid #bfdbfe} .camp-stat.cs2{background:#ede9fe;border:2px solid #c4b5fd}
.camp-stat.cs3{background:#fef2f2;border:2px solid #fecaca} .camp-stat.cs4{background:#fffbeb;border:2px solid #fde68a}
.camp-val{font-size:22px;font-weight:700;line-height:1.2}
.camp-stat.cs1 .camp-val{color:#1e40af} .camp-stat.cs2 .camp-val{color:#5b21b6}
.camp-stat.cs3 .camp-val{color:#991b1b} .camp-stat.cs4 .camp-val{color:#92400e}
.camp-label{font-size:12px;color:#6b7280}
.camp-ico{width:48px;height:48px;border-radius:12px;display:flex;align-items:center;justify-content:center}
.camp-ico.ci1{background:#dbeafe;color:#2563eb} .camp-ico.ci2{background:#c4b5fd;color:#7c3aed}
.camp-ico.ci3{background:#fecaca;color:#dc2626} .camp-ico.ci4{background:#fde68a;color:#d97706}
input[type=search]{padding:0 10px !important}
@media(max-width:600px){.camp-stats{grid-template-columns:repeat(2,1fr)} .camp-val{font-size:16px} .camp-stat{padding:12px 14px} .camp-ico{width:38px;height:38px} .camp-ico svg{width:20px;height:20px}}
</style>
<div class="camp-stats">
    <div class="camp-stat cs1"><div><div class="camp-val"><?php echo $camp_active; ?>/<?php echo intval($total); ?></div><div class="camp-label">Từ khoá</div></div><div class="camp-ico ci1"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 11-7.778 7.778 5.5 5.5 0 017.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg></div></div>
    <div class="camp-stat cs2"><div><div class="camp-val"><?php echo $camp_pending; ?></div><div class="camp-label">Chờ duyệt</div></div><div class="camp-ico ci2"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg></div></div>
    <div class="camp-stat cs3"><div><div class="camp-val"><?php echo number_format($camp_today_completed); ?>/<?php echo number_format($camp_today_total); ?></div><div class="camp-label">Đã chạy hôm nay</div></div><div class="camp-ico ci3"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></div></div>
    <div class="camp-stat cs4"><div><div class="camp-val"><?php echo number_format($camp_total_completed); ?></div><div class="camp-label">Tổng đã chạy</div></div><div class="camp-ico ci4"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></div></div>
</div>

<!-- Tạo chiến dịch -->
<?php
$all_customers = sitetop_khach_hang_cho_o_chon(); // ẩn khách đã xoá mềm (chủ site 06/10/2026)
$inp='style="width:100%;height:36px;border:1px solid #ddd;border-radius:4px;padding:0 8px;font-size:13px"';
$lbl='style="display:block;font-size:11px;font-weight:600;margin-bottom:3px;color:#50575e"';
?>
<details style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:0;margin-bottom:20px">
<summary style="padding:14px 20px;cursor:pointer;font-weight:600;font-size:14px;color:#1d2327">+ Tạo chiến dịch cho khách hàng</summary>
<div style="padding:0 20px 20px">
    <form method="post" enctype="multipart/form-data">
        <?php wp_nonce_field('sitetop_campaign_action'); ?>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px">
            <div><label <?php echo $lbl; ?>>Khách hàng <span style="color:red">*</span></label><select name="customer_id" required onchange="admUpdatePrice()" <?php echo $inp; ?>><option value="">-- Chọn --</option><?php foreach($all_customers as $c) echo '<option value="'.$c->ID.'">'.esc_html($c->user_login).'</option>'; ?></select></div>
            <div><label <?php echo $lbl; ?>>Loại dịch vụ</label><select name="task_type" id="adm_task_type" <?php echo $inp; ?> onchange="admUpdatePrice()"><option value="keyword_search">Traffic từ khóa</option><option value="traffic_direct">Traffic Direct</option></select></div>
            <div id="admCreateKwWrap"><label <?php echo $lbl; ?>>Từ khóa <span style="color:red">*</span></label><input name="keyword" id="adm_keyword" <?php echo $inp; ?> placeholder="Từ khóa SEO"></div>
            <div id="admCreateGoTayWrap" style="grid-column:1/-1"><style>.adm-sw{display:flex;align-items:flex-start;gap:9px;margin-top:8px;cursor:pointer;user-select:none;position:relative}.adm-sw input{position:absolute;opacity:0;width:0;height:0;margin:0}.adm-sw-track{position:relative;flex:none;width:38px;height:21px;margin-top:1px;background:#c3c4c7;border-radius:999px;transition:background .15s}.adm-sw-track:after{content:"";position:absolute;top:2px;left:2px;width:17px;height:17px;background:#fff;border-radius:50%;box-shadow:0 1px 2px rgba(0,0,0,.25);transition:transform .15s}.adm-sw input:checked+.adm-sw-track{background:#2271b1}.adm-sw input:checked+.adm-sw-track:after{transform:translateX(17px)}.adm-sw input:focus-visible+.adm-sw-track{outline:2px solid #2271b1;outline-offset:2px}.adm-sw-txt{font-size:12px;line-height:1.45;color:#50575e}.adm-sw-txt b{color:#1d2327}.adm-sw-on,.adm-sw-off{min-width:28px;margin-left:5px;padding:0 5px;border-radius:3px;font-size:10px;font-weight:700;text-align:center}.adm-sw-on{display:none;background:#e7f3ff;color:#2271b1}.adm-sw-off{display:inline-block;background:#f0f0f1;color:#646970}.adm-sw input:checked~.adm-sw-txt .adm-sw-on{display:inline-block}.adm-sw input:checked~.adm-sw-txt .adm-sw-off{display:none}</style><label class="adm-sw"><input type="checkbox" value="1" name="kw_bat_go_tay" id="adm_kw_go_tay"><span class="adm-sw-track"></span><span class="adm-sw-txt"><b id="adm_go_tay_ten">Bắt gõ tay keyword</b><span class="adm-sw-on">ON</span><span class="adm-sw-off">OFF</span><br><span id="adm_go_tay_mo_ta">ON: mọi từ khoá của CAMP này đều phải gõ tay, chặn copy. OFF: không bắt gõ tay, user copy được.</span></span></label></div>
            <div id="admCreateChoPhepNguonWrap" style="grid-column:1/-1"><label class="adm-sw"><input type="checkbox" value="1" name="cho_phep_nguon" id="adm_cho_phep_nguon"><span class="adm-sw-track"></span><span class="adm-sw-txt"><b>Cho phép sitetop.one nhận camp này</b><span class="adm-sw-on">ON</span><span class="adm-sw-off">OFF</span><br><span>ON: khi camp đang chạy, cầu nối gửi camp sang sitetop.one để user bên đó làm; mã vẫn do widget .net cấp, khách hàng trả tiền theo .net. OFF (mặc định): chỉ chạy trên .net.</span></span></label></div>
            <div id="admCreateKhongCdWrap" style="grid-column:1/-1"><label class="adm-sw"><input type="checkbox" value="1" name="khong_doi_cd" id="adm_khong_cd"><span class="adm-sw-track"></span><span class="adm-sw-txt"><b>Không yêu cầu chuyển động</b><span class="adm-sw-on">ON</span><span class="adm-sw-off">OFF</span><br><span>ON: user KHÔNG phải cuộn trang / chạm / click trên web đích — vào web, bấm nút widget xác minh là đồng hồ chạy thẳng tới hết thời gian của camp rồi hiện mã. OFF: giữ nguyên như hiện nay (có chốt thao tác giữa chừng).</span></span></label></div>
            <div style="grid-column:1/-1"><label <?php echo $lbl; ?>>URL đích <span style="color:red">*</span></label><div id="admDestList"></div><button type="button" class="adm-dest-add" onclick="admAddDest('','admDestList')">+ Thêm URL</button><div class="adm-dest-hint">Có thể thêm nhiều URL, khác domain cũng được. User phải vào ĐÚNG một trong các URL này mới lấy được mã.</div></div>
            <div><label <?php echo $lbl; ?>>Loại traffic</label><select name="traffic_type" id="adm_traffic_type" <?php echo $inp; ?> onchange="admUpdatePrice()"><option value="1step">1 bước</option><option value="2step">2 bước</option><option value="nocode">Mã cố định</option></select></div>
            <?php
$oe = array(70=>(int)sitetop_get_option('onsite_extra_70',0),80=>(int)sitetop_get_option('onsite_extra_80',100),90=>(int)sitetop_get_option('onsite_extra_90',200),100=>(int)sitetop_get_option('onsite_extra_100',300),120=>(int)sitetop_get_option('onsite_extra_120',400),150=>(int)sitetop_get_option('onsite_extra_150',500));
?>
            <div><label <?php echo $lbl; ?>>Onsite (giây)</label><select name="onsite_time" id="adm_onsite" <?php echo $inp; ?> onchange="admUpdatePrice()"><?php foreach($oe as $s=>$e): ?><option value="<?php echo $s; ?>"<?php if($s===70) echo ' selected'; ?>><?php echo $s; ?>s<?php if($e>0) echo ' (+'.number_format($e).'đ)'; ?></option><?php endforeach; ?></select></div>
<div><label <?php echo $lbl; ?>>Vị trí trên Google</label><select name="serp_page" <?php echo $inp; ?>><?php for($vp=1;$vp<=10;$vp++) echo '<option value="'.$vp.'">Trang '.$vp.'</option>'; ?></select></div>
                        <div style="min-width:0"><label <?php echo $lbl; ?>>Ảnh kết quả Desktop</label><div id="admCreateSsDPrev" style="height:80px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><label id="admCreateSsDBtn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" accept="image/*" style="display:none" onchange="admImgbbUpload(this,'admCreateSsDPrev','screenshot_desktop_url','admCreateSsDBtn')"></label><input type="hidden" name="screenshot_desktop_url" id="admCreateSsDUrl"></div>
            <div style="min-width:0"><label <?php echo $lbl; ?>>Ảnh kết quả Mobile</label><div id="admCreateSsMPrev" style="height:80px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><label id="admCreateSsMBtn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" accept="image/*" style="display:none" onchange="admImgbbUpload(this,'admCreateSsMPrev','screenshot_mobile_url','admCreateSsMBtn')"></label><input type="hidden" name="screenshot_mobile_url" id="admCreateSsMUrl"></div>
        </div>
        <div id="admCreateNocodeSection" style="display:none;margin-bottom:12px;padding:12px;background:#f0f6ff;border:1px solid #c3d9f0;border-radius:8px">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                <div><label <?php echo $lbl; ?>>Mã cố định <span style="color:red">*</span></label><input name="fixed_code" id="adm_fixed_code" <?php echo $inp; ?> placeholder="VD: ABC123"></div>
                <div style="min-width:0"><label <?php echo $lbl; ?>>Ảnh mô tả vị trí mã <span style="color:red">*</span></label><div id="admCreateSsNocodePrev" style="height:80px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><label id="admCreateSsNocodeBtn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" accept="image/*" style="display:none" onchange="admImgbbUpload(this,'admCreateSsNocodePrev','nocode_screenshot_url','admCreateSsNocodeBtn')"></label><input type="hidden" name="nocode_screenshot_url" id="admCreateSsNocodeUrl"></div>
            </div>
        </div>
        <div id="admCreate2stepSection" style="display:none;margin-bottom:12px;padding:12px;background:#fff8ed;border:1px solid #f0c987;border-radius:8px">
            <div style="font-size:11px;color:#8a5a00;margin-bottom:8px;line-height:1.5">Ảnh hiện ở bước 2, sau khi user chờ hết đếm ngược. <b>Có nhập "Link khi bấm ảnh" thì user bấm thẳng vào ảnh là chuyển trang. Bỏ trống thì ảnh chỉ để đối chiếu — bấm vào không đi đâu, user phải tự tìm đúng mục đó trên trang mà bấm.</b> Không tải ảnh thì giữ nguyên danh sách link tự dò như cũ.</div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                <div style="min-width:0"><label <?php echo $lbl; ?>>Ảnh bước 2</label><div id="admCreateStep2Prev" style="height:80px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><label id="admCreateStep2Btn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" accept="image/*" style="display:none" onchange="admImgbbUpload(this,'admCreateStep2Prev','step2_image_url','admCreateStep2Btn')"></label><input type="hidden" name="step2_image_url" id="admCreateStep2ImgUrl"></div>
                <div><label <?php echo $lbl; ?>>Link khi bấm ảnh</label><input name="step2_target_url" type="url" <?php echo $inp; ?> placeholder="Để trống = ảnh không bấm được, user tự tìm"></div>
            </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px">
            <div><label <?php echo $lbl; ?>>Traffic/ngày</label><input name="daily_traffic" id="adm_daily" type="number" value="100" min="1" <?php echo $inp; ?> onchange="admUpdateEstimate()"></div>
            <div><label <?php echo $lbl; ?>>Số ngày</label><input name="days" id="adm_days" type="number" value="30" min="1" <?php echo $inp; ?> onchange="admUpdateEstimate()"></div>
            <div><label <?php echo $lbl; ?>>Tổng số lượt</label><input name="quantity" id="adm_qty" type="number" value="3000" min="1" <?php echo $inp; ?> onchange="admUpdateEstimate()"></div>
            <div><label <?php echo $lbl; ?>>Giá/lượt (KH trả)</label><input name="price_per_view" id="adm_price" type="number" min="1" step="1" value="<?php echo sitetop_get_option('keyword_price_1step',1200); ?>" oninput="admUpdateEstimate()" style="width:100%;height:36px;border:1px solid #ddd;border-radius:4px;padding:0 8px;font-size:13px;font-weight:700;color:#0073aa;background:#fff"></div>
            <input type="hidden" name="user_reward" id="adm_reward" value="<?php echo esc_attr( sitetop_user_reward_cho_camp( 'keyword_search', '1step', 70 ) ); ?>">
            <input type="hidden" name="camp_status" value="pending">
        </div>
        <div id="admEstimate" style="margin-bottom:12px;padding:10px 14px;background:#f0f6ff;border:1px solid #c3d9f0;border-radius:6px;font-size:13px;color:#1d2327"><strong>Ước tính chi phí:</strong> <span id="admEstimateVal">3,600,000đ</span> <span style="color:#787c82;font-size:11px">(3000 lượt × 1,200đ)</span></div>
        <div id="admPriceWarn" style="display:none;margin-bottom:12px;padding:8px 14px;background:#fdecea;border:1px solid #f5c6c2;border-radius:6px;font-size:12px;color:#dc3232">Giá KH trả đang thấp hơn tiền user nhận/view — nền tảng sẽ bù lỗ mỗi lượt.</div>
        <button type="submit" name="campaign_action" value="create" class="button button-primary" onclick="return confirm('Tạo chiến dịch?')">Tạo chiến dịch</button>
    </form>
    <script>
    var ADM_PRICES={
        keyword_search:{'1step':<?php echo (int)sitetop_get_option('keyword_price_1step',1200); ?>,'2step':<?php echo (int)sitetop_get_option('keyword_price_2step',1500); ?>,'nocode':<?php echo (int)sitetop_get_option('keyword_price_nocode',1200); ?>},
        traffic_direct:{'1step':<?php echo (int)sitetop_get_option('direct_price_1step',1200); ?>,'2step':<?php echo (int)sitetop_get_option('direct_price_2step',1200); ?>,'nocode':<?php echo (int)sitetop_get_option('direct_price_nocode',1200); ?>}
    };
    var ADM_REWARDS={
        keyword_search:{'1step':<?php echo (int)sitetop_get_option('keyword_user_1step',800); ?>,'2step':<?php echo (int)sitetop_get_option('keyword_user_2step',1000); ?>,'nocode':<?php echo (int)sitetop_get_option('keyword_user_nocode',800); ?>},
        traffic_direct:{'1step':<?php echo (int)sitetop_get_option('direct_user_1step',500); ?>,'2step':<?php echo (int)sitetop_get_option('direct_user_2step',700); ?>,'nocode':<?php echo (int)sitetop_get_option('direct_user_nocode',800); ?>}
    };
    var ADM_ONSITE_EXTRA={70:<?php echo (int)sitetop_get_option('onsite_extra_70',0); ?>,80:<?php echo (int)sitetop_get_option('onsite_extra_80',100); ?>,90:<?php echo (int)sitetop_get_option('onsite_extra_90',200); ?>,100:<?php echo (int)sitetop_get_option('onsite_extra_100',300); ?>,120:<?php echo (int)sitetop_get_option('onsite_extra_120',400); ?>,150:<?php echo (int)sitetop_get_option('onsite_extra_150',500); ?>};
    var ADM_USER_ONSITE_EXTRA={70:<?php echo (int)sitetop_get_option('user_onsite_extra_70',0); ?>,80:<?php echo (int)sitetop_get_option('user_onsite_extra_80',0); ?>,90:<?php echo (int)sitetop_get_option('user_onsite_extra_90',0); ?>,100:<?php echo (int)sitetop_get_option('user_onsite_extra_100',0); ?>,120:<?php echo (int)sitetop_get_option('user_onsite_extra_120',0); ?>,150:<?php echo (int)sitetop_get_option('user_onsite_extra_150',0); ?>};
    var ADM_GIA_KHACH=<?php echo wp_json_encode( function_exists('sitetop_bang_gia_khach_co_rieng') ? sitetop_bang_gia_khach_co_rieng( wp_list_pluck( (array) $all_customers, 'ID' ) ) : array() ); ?>; // bảng giá của khách CÓ giá riêng (08/10/2026)
    function admUpdatePrice(){
        var t=document.getElementById('adm_task_type').value;
        var tt=document.getElementById('adm_traffic_type').value;
        var os=parseInt(document.getElementById('adm_onsite').value);
        var _cidEl=document.querySelector('select[name="customer_id"]'); var _bangKhach=(typeof ADM_GIA_KHACH!=='undefined'&&_cidEl&&ADM_GIA_KHACH[_cidEl.value])?ADM_GIA_KHACH[_cidEl.value]:ADM_PRICES; // giá riêng của khách đang chọn, không có → giá gốc
        var base=(_bangKhach[t]||_bangKhach.keyword_search)[tt]||1200;
        var extra=ADM_ONSITE_EXTRA[os]||0;
        document.getElementById('adm_price').value=base+extra;
        /* Thưởng user lấy từ bảng MÁY CHỦ tính (ADM_USER_REWARD_TINH — đúng đơn vị đang dùng). Bảng ADM_REWARDS
           là rate VNĐ cũ, chỉ còn dùng ở chế độ VNĐ (06/10/2026). */
        var _tinh=(typeof ADM_USER_REWARD_TINH!=='undefined')?(((ADM_USER_REWARD_TINH[t]||{})[tt]||{})[os]):undefined;
        if(typeof _tinh!=='undefined'){document.getElementById('adm_reward').value=_tinh;}
        else if(!(typeof ST_USD!=='undefined'&&ST_USD)){var reward=(ADM_REWARDS[t]||ADM_REWARDS.keyword_search)[tt]||800;document.getElementById('adm_reward').value=reward+(ADM_USER_ONSITE_EXTRA[os]||0);}
        document.getElementById('admCreateNocodeSection').style.display=tt==='nocode'?'block':'none';
        var s2=document.getElementById('admCreate2stepSection');
        if(s2)s2.style.display=tt==='2step'?'block':'none';
        var kwWrap=document.getElementById('admCreateKwWrap');
        var kwInput=document.getElementById('adm_keyword');
        if(t==='keyword_search'){kwWrap.style.display='';if(kwInput)kwInput.required=true;}
        else{kwWrap.style.display='none';if(kwInput){kwInput.required=false;kwInput.value='';}}
        admApplyGoTay(t,'admCreateGoTayWrap','adm_kw_go_tay','adm_go_tay_ten','adm_go_tay_mo_ta');
        admApplyDestType('admDestList', t==='traffic_direct');
        admUpdateEstimate();
    }
    function admUpdateEstimate(){
        var daily=parseInt(document.getElementById('adm_daily').value)||100;
        var days=parseInt(document.getElementById('adm_days').value)||30;
        var qty=daily*days;
        document.getElementById('adm_qty').value=qty;
        var price=parseInt(document.getElementById('adm_price').value)||0;
        var total=qty*price;
        document.getElementById('admEstimateVal').textContent=total.toLocaleString('vi-VN')+'đ';
        document.getElementById('admEstimate').querySelector('span:last-child').textContent='('+qty.toLocaleString('vi-VN')+' lượt × '+price.toLocaleString('vi-VN')+'đ)';
        var reward=parseFloat(document.getElementById('adm_reward').value)||0;
        if(typeof ST_USD!=='undefined'&&ST_USD)reward=reward*ST_TYGIA;   // USD/view → VNĐ để so với giá khách (VNĐ)
        document.getElementById('admPriceWarn').style.display=(price>0&&price<reward)?'block':'none';
    }
    function admImgbbUpload(input,prevId,hiddenName,btnId){
        var f=input.files[0];if(!f)return;
        var prev=document.getElementById(prevId);
        var btn=document.getElementById(btnId);
        var hiddenInput=document.querySelector('input[name="'+hiddenName+'"]');
        prev.innerHTML='<span style="font-size:11px;color:#9ca3af">Đang tải lên...</span>';
        if(btn){btn.style.opacity='0.6';btn.style.pointerEvents='none';}
        var fd=new FormData();
        fd.append('action','sitetop_upload_screenshot');
        fd.append('nonce','<?php echo wp_create_nonce("sitetop_admin_nonce"); ?>');
        fd.append('file',f);
        /* admGuiAjax: gặp 503 (CSDL chạm trần kết nối, ảnh CHƯA được lưu) thì tự gửi lại — chủ site 11/10/2026: "tải ảnh
           vào camp lần 1 sẽ bị lỗi". Hỏng hẳn thì xoá ô chọn file để chọn lại ĐÚNG file đó vẫn kích hoạt tải lên. */
        admGuiAjax(fd).then(function(r){
            if(btn){btn.style.opacity='';btn.style.pointerEvents='';}
            if(r.success&&r.data.url){
                prev.innerHTML='<img src="'+r.data.url+'" style="max-height:80px;max-width:100%;object-fit:contain;border-radius:4px">';
                if(hiddenInput)hiddenInput.value=r.data.url;
            }else{
                prev.innerHTML='<span style="font-size:11px;color:#dc3232">'+(r.data||'Upload lỗi')+'</span>';
                input.value='';
            }
        }).catch(function(){
            if(btn){btn.style.opacity='';btn.style.pointerEvents='';}
            prev.innerHTML='<span style="font-size:11px;color:#dc3232">Lỗi kết nối — bấm "Tải ảnh" lại</span>';
            input.value='';
        });
    }
    admUpdatePrice();
    </script>
</div>
</details>

<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:6px">
<ul class="subsubsub" style="margin:0;float:none">
    <li><a href="?page=sitetop-campaigns<?php echo $search_filter?'&s='.urlencode($search_filter):''; ?>" <?php echo !$status_filter?'class="current"':''; ?>>Tất cả <span class="count">(<?php echo intval($total); ?>)</span></a> |</li>
    <?php foreach(['pending','active','paused','rejected','deleted'] as $s): ?>
    <li><a href="?page=sitetop-campaigns&status=<?php echo $s; ?><?php echo $search_filter?'&s='.urlencode($search_filter):''; ?>" <?php echo $status_filter===$s?'class="current"':''; ?>><?php echo $status_labels[$s]; ?> <span class="count">(<?php echo isset($counts[$s]) ? $counts[$s]->cnt : 0; ?>)</span></a><?php echo $s!=='deleted'?' |':''; ?></li>
    <?php endforeach; ?>
</ul>
<form method="get">
    <input type="hidden" name="page" value="sitetop-campaigns">
    <?php if($status_filter): ?><input type="hidden" name="status" value="<?php echo esc_attr($status_filter); ?>"><?php endif; ?>
    <p class="search-box">
        <input type="search" name="s" value="<?php echo esc_attr($search_filter); ?>" placeholder="Tìm từ khóa, URL, khách hàng...">
        <input type="submit" class="button" value="Tìm kiếm">
    </p>
</form>
</div>
<br class="clear">

<style>
.camp-tbl th{white-space:nowrap;font-size:13px} .camp-tbl td{font-size:13px}
.camp-tbl .col-kw{max-width:220px;word-break:break-all}
.camp-tbl .col-kw a{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;word-break:break-all;line-height:1.3}
@media(max-width:600px){.camp-tbl th,.camp-tbl td{padding:5px 6px}
.camp-tbl .col-id{width:36px;text-align:center}
.camp-tbl .col-kw{max-width:160px}
.camp-tbl .col-num{white-space:nowrap;text-align:right}
.camp-tbl .col-status span{white-space:nowrap}
}
</style>
<?php
/* Ô TÍCH XOÁ HÀNG LOẠT — chỉ ở tab Tạm dừng và Đã xóa (21/09/2026).
   Ô tích nằm trong từng dòng nhưng thuộc về form này qua thuộc tính form="camp-bulk": mỗi
   dòng vốn đã có form riêng cho các nút của nó, mà HTML không cho lồng form trong form. */
$bulk_tab = in_array($status_filter, array('paused','deleted'), true) && !empty($rows);
$bulk_vv  = ($status_filter === 'deleted');
if($bulk_tab): ?>
<form method="post" id="camp-bulk" onsubmit="return campBulkXacNhan()" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0 0 8px;padding:8px 12px;background:#fff;border:1px solid #dcdcde;border-radius:6px">
    <?php wp_nonce_field('sitetop_campaign_bulk'); ?>
    <input type="hidden" name="campaign_bulk_action" value="<?php echo $bulk_vv ? 'hard_delete' : 'delete'; ?>">
    <label style="display:inline-flex;align-items:center;gap:6px;font-weight:600;cursor:pointer">
        <input type="checkbox" id="camp-chon-het" onclick="campChonHet(this.checked)"> Chọn tất cả (<?php echo count($rows); ?>)
    </label>
    <button type="submit" id="camp-bulk-btn" class="button" disabled style="background:<?php echo $bulk_vv ? '#dc3232' : '#fde8e8'; ?>;color:<?php echo $bulk_vv ? '#fff' : '#dc3232'; ?>;border-color:#dc3232;font-weight:600">
        <?php echo $bulk_vv ? 'Xóa vĩnh viễn' : 'Xóa'; ?> <span id="camp-bulk-dem">0</span> chiến dịch đã chọn
    </button>
    <span style="font-size:12px;color:#787c82"><?php echo $bulk_vv
        ? 'Xoá hẳn khỏi cơ sở dữ liệu, không khôi phục được. Giao dịch tiền và lịch sử lượt xem vẫn được giữ.'
        : 'Chuyển sang tab Đã xóa (xoá mềm, chưa mất dữ liệu).'; ?></span>
</form>
<script>
function campDem(){
    var o=document.querySelectorAll('.camp-chon'), n=0;
    for(var i=0;i<o.length;i++) if(o[i].checked) n++;
    document.getElementById('camp-bulk-dem').textContent=n;
    document.getElementById('camp-bulk-btn').disabled=(n===0);
    var h=document.getElementById('camp-chon-het');
    h.checked=(n>0&&n===o.length); h.indeterminate=(n>0&&n<o.length);
}
function campChonHet(v){
    var o=document.querySelectorAll('.camp-chon');
    for(var i=0;i<o.length;i++) o[i].checked=v;
    campDem();
}
function campBulkXacNhan(){
    var n=parseInt(document.getElementById('camp-bulk-dem').textContent,10)||0;
    if(!n) return false;
    return confirm(<?php echo $bulk_vv
        ? "'XÓA VĨNH VIỄN '+n+' chiến dịch?\\n\\nChiến dịch và đơn hàng sẽ bị xóa hẳn khỏi cơ sở dữ liệu, KHÔNG khôi phục được.\\n\\nLịch sử lượt xem và giao dịch tiền vẫn được giữ lại để đối soát.'"
        : "'Xóa '+n+' chiến dịch đang tạm dừng?\\n\\nChúng sẽ chuyển sang tab Đã xóa.'"; ?>);
}
</script>
<?php endif; ?>
<div style="overflow-x:auto"><table class="widefat striped camp-tbl">
<thead>
<tr>
    <?php if($bulk_tab): ?><th style="width:28px"></th><?php endif; ?>
    <th class="col-id">ID</th>
    <th>Khách hàng</th>
    <th>Dịch vụ</th>
    <th class="col-kw">Từ khóa / URL</th>
    <th class="col-num">Traffic/ngày</th>
    <th class="col-num">Đã chạy</th>
    <th style="min-width:120px">Loại/Onsite</th>
    <th>Trạng thái mã</th>
    <th class="col-status" style="min-width:80px">Trạng thái</th>
    <th>Thao tác</th>
    <th>Ghi chú</th>
    <th>Thời gian</th>
</tr>
</thead>
<tbody>
<?php $_ghi_chu_camp = ( ! empty( $rows ) && function_exists( 'sitetop_ghi_chu_camp_nhieu' ) ) ? sitetop_ghi_chu_camp_nhieu( wp_list_pluck( $rows, 'id' ) ) : array(); /* ghi chú admin 14/11/2026 */ ?>
<?php if(empty($rows)): ?>
<tr><td colspan="<?php echo $bulk_tab ? 13 : 12; ?>">Không có dữ liệu.</td></tr>
<?php else: foreach($rows as $row):
    $status_colors = ['active'=>'#46b450','paused'=>'#ffb900','pending'=>'#00a0d2','rejected'=>'#dc3232','deleted'=>'#82878c'];
    $status_bg = ['active'=>'#edf7ed','paused'=>'#fff8e1','pending'=>'#fff3cd','rejected'=>'#fdecea','deleted'=>'#f3f4f6'];
    $color = $status_colors[$row->status] ?? '#82878c';
    $bg = $status_bg[$row->status] ?? '#f5f5f5';
    $traffic_labels = ['1step'=>'1 bước','2step'=>'2 bước','nocode'=>'Mã cố định'];
    $traffic_colors = ['1step'=>'#2271b1','2step'=>'#dba617','nocode'=>'#8c5e2a'];
    $traffic_bg = ['1step'=>'#e7f3ff','2step'=>'#fff8e1','nocode'=>'#fef3e2'];
    $domain = parse_url(sitetop_them_scheme($row->target_url ?? ''), PHP_URL_HOST);
    $completed = intval($row->completed);
    /* Camp gương nhận từ .one (02/12/2026): hiện ĐÚNG số của .one — tổng hôm nay / hạn gốc, completed của .one; phần .net tự làm trong tooltip. */
    $_cn = function_exists('sitetop_cn_so_lieu_hien_thi') ? sitetop_cn_so_lieu_hien_thi((int)$row->id, (int)($row->today_views ?? 0), $completed) : null;
    if ($_cn) {
        $_cn_tip = 'Số của sitetop.one: ' . $_cn['noi_bo'] . ' nội bộ + ' . $_cn['pool'] . ' từ .net' . ($_cn['gio'] ? ' · đồng bộ ' . substr($_cn['gio'], 11, 5) : '');
        $_cn_pool_tong = $_cn_tong_pool[(int)$row->id] ?? $completed;
        $row->today_views = $_cn['hom_nay']; $row->daily_traffic = $_cn['daily']; $completed = $_cn['completed'];
    }
    $spent = $completed * floatval($row->price_per_view);
    $tt = $row->traffic_type ?? '1step';
?>
<?php /* data-camp: để sau khi lưu, JS cập nhật ĐÚNG dòng này thay vì nạp lại cả trang admin. */ ?>
<tr data-camp="<?php echo (int) $row->id; ?>">
    <?php if($bulk_tab): ?><td style="width:28px"><input type="checkbox" class="camp-chon" name="campaign_ids[]" value="<?php echo (int) $row->id; ?>" form="camp-bulk" onchange="campDem()"></td><?php endif; ?>
    <td><strong style="color:#2271b1">#<?php echo $row->id; ?></strong><?php if (!empty($row->cho_phep_nguon)) echo '<div style="font-size:10px;font-weight:700;color:#2F6FEB;margin-top:2px;white-space:nowrap" title="Cho phép sitetop.one nhận camp này">→ .one</div>'; ?></td>
    <td><strong><?php echo esc_html($row->customer_username ?? '—'); ?></strong></td>
    <td><?php
        $svc = $row->task_type ?? $row->campaign_type ?? 'keyword_search';
        if ($svc === 'keyword_search') { echo '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#DEF7EC;color:#046C4E">Keyword</span>'; }
        else { echo '<span style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;background:#EDE9FE;color:#6D28D9">Direct</span>'; }
    ?></td>
    <td class="col-kw">
        <?php if(!empty($row->keyword)): ?>
        <div style="font-weight:600;font-size:13px;word-break:break-all"><?php echo esc_html($row->keyword); ?></div>
        <?php endif; ?>
        <a href="<?php echo esc_url($row->target_url); ?>" target="_blank" title="<?php echo esc_attr($domain); ?>" style="font-size:11px;color:#787c82"><?php echo esc_html($domain); ?></a>
    </td>
    <td class="col-daily">
        <?php if (!empty($_cn) && !empty($_cn['rieng'])) : /* camp nhận từ .one có HẠN RIÊNG: số to = phần .net tự làm / hạn riêng */ ?>
        <div style="font-weight:600" title="<?php echo esc_attr($_cn_tip); ?>"><span style="color:#dba617"><?php echo (int)$_cn['pool']; ?></span>/<?php echo (int)$_cn['hieu_luc']; ?> <small style="color:#2271b1;font-weight:600">riêng</small></div>
        <div style="font-size:10px;color:#787c82;white-space:nowrap">.one <b><?php echo (int)$_cn['hom_nay']; ?></b>/<?php echo (int)$_cn['daily']; ?> · nội bộ <b><?php echo (int)$_cn['noi_bo']; ?></b></div>
        <?php else : ?>
        <div style="font-weight:600"<?php if (!empty($_cn)) echo ' title="' . esc_attr($_cn_tip) . '"'; ?>><span class="so-hn" style="color:#dba617"><?php echo intval($row->today_views ?? 0); ?></span>/<span class="so-ngay"><?php echo intval($row->daily_traffic ?? 10); ?></span><?php if (!empty($_cn)) echo ' <small style="color:#2271b1;font-weight:600">.one</small>'; ?></div>
        <?php if (!empty($_cn)) : ?><div style="font-size:10px;color:#787c82;white-space:nowrap">.net <b><?php echo (int)$_cn['pool']; ?></b> · .one <b><?php echo (int)$_cn['noi_bo']; ?></b></div><?php endif; ?>
        <?php endif; ?>
        <?php if ( ! empty( $row->cho_phep_nguon ) && $_sl_pool > 0 ) : $_hr_one = function_exists( 'sitetop_cn_han_rieng_pool_cua' ) ? sitetop_cn_han_rieng_pool_cua( (int) $row->id ) : 0; /* hạn riêng .one (13/10/2026) */ ?><div style="font-size:10px;color:#787c82;white-space:nowrap">từ .one <b><?php echo (int) ( $row->today_tu_one ?? 0 ); ?></b><?php if ( $_hr_one > 0 ) echo '/' . (int) $_hr_one . ' <span style="color:#2271b1;font-weight:600">riêng</span>'; ?> · nội bộ <b><?php echo max( 0, (int) ( $row->today_views ?? 0 ) - (int) ( $row->today_tu_one ?? 0 ) ); ?></b></div><?php endif; ?>
        <div><button type="button" class="button button-small" style="margin-top:3px;padding:0 6px;min-height:20px;height:20px;line-height:18px;font-size:10px" onclick="admSuaHomNay(<?php echo (int) $row->id; ?>)" title="Sửa view đã chạy HÔM NAY — tính luôn vào Đã chạy, tiền khách và hạn mức ngày">Sửa</button></div>
    </td>
    <td class="col-chay" data-camp-chay="<?php echo (int) $row->id; ?>" data-chay="<?php echo (int) $completed; ?>" data-gia="<?php echo esc_attr( (float) $row->price_per_view ); ?>">
        <div class="so-chay" style="font-weight:600"><?php echo number_format($completed); ?></div>
        <small class="tien-chay" style="color:#787c82"><?php echo sitetop_format_money($spent); ?></small>
        <div><button type="button" class="button button-small" style="margin-top:3px;padding:0 6px;min-height:20px;height:20px;line-height:18px;font-size:10px" onclick="admSuaChay(<?php echo (int) $row->id; ?>)" title="Sửa Đã chạy — khách tự đồng bộ Tổng views / Số dư / Đã chi theo phần chênh">Sửa</button></div>
        <?php if ( ! empty( $row->cho_phep_nguon ) && $_sl_pool > 0 ) : ?><div style="font-size:10px;color:#787c82;white-space:nowrap">từ .one <b><?php echo number_format( (int) ( $row->tong_tu_one ?? 0 ) ); ?></b></div><?php endif; ?>
        <?php if (!empty($_cn)) : ?><div style="font-size:10px;color:#787c82;white-space:nowrap">.net đã chạy <b><?php echo number_format((int)$_cn_pool_tong); ?></b></div><?php endif; ?>
    </td>
    <td class="col-tt">
        <?php
            $onsite = (int)($row->onsite_time ?? 70);
            $tt_full = ($traffic_labels[$tt] ?? $tt) . ($onsite > 0 ? " · {$onsite}s" : '');
        ?>
        <span class="tt-nhan" style="display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;white-space:nowrap;background:<?php echo $traffic_bg[$tt] ?? '#f5f5f5'; ?>;color:<?php echo $traffic_colors[$tt] ?? '#787c82'; ?>"><?php echo $tt_full; ?></span>
        <div class="tt-macodinh" style="font-size:10px;color:#d63638;font-weight:600;margin-top:2px<?php echo ($tt === 'nocode' && !empty($row->fixed_code)) ? '' : ';display:none'; ?>"><?php echo esc_html($row->fixed_code ?? ''); ?></div>
    </td>
    <td><?php
        if($tt === 'nocode'):
            echo '<span style="display:inline-block;padding:3px 10px;border-radius:4px;font-size:11px;font-weight:600;background:#f5f5f5;color:#787c82">Không cần</span>';
        else:
            $wcs = $row->widget_code_status ?? 'not_attached';
            $wcs_attached = ($wcs === 'attached');
            $wcs_bg = $wcs_attached ? '#edf7ed' : '#fff8e1';
            $wcs_color = $wcs_attached ? '#46b450' : '#dba617';
        ?>
            <select onchange="updateWidgetCodeStatus(<?php echo $row->id; ?>, this.value)" style="padding:4px 8px;border-radius:4px;font-size:11px;font-weight:600;border:1px solid <?php echo $wcs_color; ?>;background:<?php echo $wcs_bg; ?>;color:<?php echo $wcs_color; ?>;cursor:pointer;appearance:auto">
                <option value="not_attached" <?php echo !$wcs_attached ? 'selected' : ''; ?>>Chưa gắn</option>
                <option value="attached" <?php echo $wcs_attached ? 'selected' : ''; ?>>Đã gắn</option>
            </select>
        <?php endif;
    ?></td>
    <td><span style="display:inline-block;padding:3px 10px;border-radius:4px;font-size:11px;font-weight:600;background:<?php echo $bg; ?>;color:<?php echo $color; ?>"><?php echo $status_labels[$row->status] ?? $row->status; ?></span></td>
    <?php $bs='width:28px;height:28px;border-radius:6px;border:none;cursor:pointer;display:inline-flex;align-items:center;justify-content:center'; ?>
    <td style="white-space:nowrap">
        <div style="display:inline-flex;gap:3px;align-items:center">
            <button type="button" onclick="openAdminEditCamp(<?php echo $row->id; ?>)" title="Chỉnh sửa" style="<?php echo $bs; ?>;background:#DBEAFE;color:#2563EB"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg></button>
            <form method="post" style="display:inline-flex;gap:3px;align-items:center">
                <?php wp_nonce_field('sitetop_campaign_action'); ?>
                <input type="hidden" name="campaign_id" value="<?php echo $row->id; ?>">
                <?php $is_mobile = intval($row->mobile_only ?? 0); ?>
                <button type="submit" name="campaign_action" value="toggle_mobile" title="<?php echo $is_mobile ? 'Tắt chế độ mobile' : 'Chỉ hiện trên điện thoại'; ?>" style="<?php echo $bs; ?>;background:<?php echo $is_mobile ? '#ef4444' : '#e5e7eb'; ?>;color:<?php echo $is_mobile ? '#fff' : '#6b7280'; ?>"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12" y2="18.01" stroke-width="3" stroke-linecap="round"/></svg></button>
                <?php if($row->status === 'pending'): ?>
                <button type="submit" name="campaign_action" value="approve" title="Duyệt" style="<?php echo $bs; ?>;background:#46b450;color:#fff"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg></button>
                <button type="submit" name="campaign_action" value="reject" title="Từ chối" style="<?php echo $bs; ?>;background:#dba617;color:#fff" onclick="return confirm('Từ chối #<?php echo $row->id; ?>?')"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
                <button type="submit" name="campaign_action" value="delete" title="Xóa" style="<?php echo $bs; ?>;background:#fde8e8;color:#dc3232" onclick="return confirm('Xóa #<?php echo $row->id; ?>?')"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg></button>
                <?php elseif($row->status === 'active'): ?>
                <button type="submit" name="campaign_action" value="pause" title="Tạm dừng" style="<?php echo $bs; ?>;background:#dba617;color:#fff"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg></button>
                <?php elseif($row->status === 'paused'): ?>
                <button type="submit" name="campaign_action" value="resume" title="Tiếp tục" style="<?php echo $bs; ?>;background:#46b450;color:#fff"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><polygon points="5 3 19 12 5 21 5 3"/></svg></button>
                <button type="submit" name="campaign_action" value="delete" title="Xóa" style="<?php echo $bs; ?>;background:#fde8e8;color:#dc3232" onclick="return confirm('Xóa #<?php echo $row->id; ?>?')"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg></button>
                <?php elseif($row->status === 'deleted'): ?>
                <button type="submit" name="campaign_action" value="restore" title="Khôi phục (về Tạm dừng)"
                    style="<?php echo $bs; ?>;background:#46b450;color:#fff"
                    onclick="return confirm('Khôi phục chiến dịch #<?php echo $row->id; ?>?\n\nChiến dịch sẽ về trạng thái TẠM DỪNG — bấm ▶ ở tab Tạm dừng để chạy lại.')">
                    <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 3-6.7"/><polyline points="3 3 3 9 9 9"/></svg>
                </button>
                <button type="submit" name="campaign_action" value="hard_delete" title="Xóa vĩnh viễn khỏi cơ sở dữ liệu"
                    style="<?php echo $bs; ?>;background:#dc3232;color:#fff"
                    onclick="return confirm('XÓA VĨNH VIỄN chiến dịch #<?php echo $row->id; ?>?\n\nChiến dịch và đơn hàng sẽ bị xóa hẳn khỏi cơ sở dữ liệu, KHÔNG khôi phục được.\n\nLịch sử lượt xem và giao dịch tiền vẫn được giữ lại để đối soát.')">
                    <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M3 6h18M8 6V4a2 2 0 012-2h4a2 2 0 012 2v2m3 0v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6"/><line x1="9.5" y1="11" x2="14.5" y2="16"/><line x1="14.5" y1="11" x2="9.5" y2="16"/></svg>
                </button>
                <?php elseif($row->status === 'rejected'): ?>
                <button type="submit" name="campaign_action" value="delete" title="Xóa" style="<?php echo $bs; ?>;background:#fde8e8;color:#dc3232" onclick="return confirm('Xóa #<?php echo $row->id; ?>?')"><svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg></button>
                <?php endif; ?>
            </form>
        </div>
    </td>
    <?php $_gc = (string) ( $_ghi_chu_camp[ (int) $row->id ] ?? '' ); /* ghi chú admin — cột riêng sau Thao tác (14/11/2026) */ ?>
    <td class="col-ghi-chu" data-camp-gc="<?php echo (int) $row->id; ?>" style="min-width:150px;max-width:240px;vertical-align:middle">
        <div class="camp-ghi-chu" title="Ghi chú admin (khách không thấy)" style="font-size:12px;color:#8a5a00;background:#fff8e1;border-left:3px solid #dba617;padding:4px 7px;border-radius:3px;white-space:pre-wrap;word-break:break-word;margin-bottom:4px<?php echo $_gc === '' ? ';display:none' : ''; ?>"><?php echo esc_html( $_gc ); ?></div>
        <button type="button" class="button button-small" style="font-size:11px" onclick="admGhiChuMo(<?php echo (int) $row->id; ?>)"><?php echo $_gc === '' ? '+ Ghi chú' : 'Sửa ghi chú'; ?></button>
    </td>
    <td style="font-size:11px;color:#787c82;white-space:nowrap"><?php echo date('d/m/Y H:i', strtotime($row->created_at)); ?></td>
</tr>
<?php endforeach; endif; ?>
</tbody>
</table></div>

<?php if($total_pages > 1):
    $pag_params = array('page' => 'sitetop-campaigns');
    if($status_filter) $pag_params['status'] = $status_filter;
    if($search_filter) $pag_params['s'] = $search_filter;
?>
<div class="tablenav bottom"><div class="tablenav-pages">
    <span style="font-size:12px;color:#787c82;margin-right:10px">
        Trang <?php echo $page_num; ?>/<?php echo $total_pages; ?>
        (<?php echo number_format($total); ?> kết quả)
    </span>
    <?php if($page_num > 1): ?>
        <a class="button" href="?<?php echo esc_attr(http_build_query(array_merge($pag_params, array('paged'=>$page_num-1)))); ?>">« Trước</a>
    <?php endif; ?>
    <?php if($page_num < $total_pages): ?>
        <a class="button" href="?<?php echo esc_attr(http_build_query(array_merge($pag_params, array('paged'=>$page_num+1)))); ?>">Sau »</a>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<!-- Admin Edit Campaign Modal -->
<div id="adminEditCampModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.45);z-index:10000;align-items:center;justify-content:center;padding:16px;box-sizing:border-box;overflow-y:auto">
<div style="background:#fff;border-radius:12px;width:100%;max-width:620px;max-height:90vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,.2);margin:auto">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid #e5e7eb">
        <h3 style="font-size:16px;font-weight:700;color:#1d2327;margin:0">Chỉnh sửa chiến dịch <span id="admEditCampLabel" style="color:#2271b1"></span></h3>
        <button onclick="document.getElementById('adminEditCampModal').style.display='none'" style="width:28px;height:28px;border-radius:6px;border:1px solid #e5e7eb;background:#fff;cursor:pointer;font-size:16px;color:#9ca3af;display:flex;align-items:center;justify-content:center">&times;</button>
    </div>
    <form id="admEditCampForm" style="padding:20px" enctype="multipart/form-data">
        <input type="hidden" id="admEditId">
        <div id="admEditKwRow" style="display:grid;grid-template-columns:1fr 100px;gap:12px;margin-bottom:12px">
            <div id="admEditKwCell"><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Từ khóa <span id="admEditKwReq" style="color:red">*</span></label><input id="admEditKw" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px"></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Traffic/ngày</label><input id="admEditDaily" type="number" min="1" max="5000" oninput="admEditSoNgayTuQty()" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px"></div>
        </div>
        <div id="admEditGoTayWrap" style="margin-bottom:12px"><style>.adm-sw{display:flex;align-items:flex-start;gap:9px;margin-top:8px;cursor:pointer;user-select:none;position:relative}.adm-sw input{position:absolute;opacity:0;width:0;height:0;margin:0}.adm-sw-track{position:relative;flex:none;width:38px;height:21px;margin-top:1px;background:#c3c4c7;border-radius:999px;transition:background .15s}.adm-sw-track:after{content:"";position:absolute;top:2px;left:2px;width:17px;height:17px;background:#fff;border-radius:50%;box-shadow:0 1px 2px rgba(0,0,0,.25);transition:transform .15s}.adm-sw input:checked+.adm-sw-track{background:#2271b1}.adm-sw input:checked+.adm-sw-track:after{transform:translateX(17px)}.adm-sw input:focus-visible+.adm-sw-track{outline:2px solid #2271b1;outline-offset:2px}.adm-sw-txt{font-size:12px;line-height:1.45;color:#50575e}.adm-sw-txt b{color:#1d2327}.adm-sw-on,.adm-sw-off{min-width:28px;margin-left:5px;padding:0 5px;border-radius:3px;font-size:10px;font-weight:700;text-align:center}.adm-sw-on{display:none;background:#e7f3ff;color:#2271b1}.adm-sw-off{display:inline-block;background:#f0f0f1;color:#646970}.adm-sw input:checked~.adm-sw-txt .adm-sw-on{display:inline-block}.adm-sw input:checked~.adm-sw-txt .adm-sw-off{display:none}</style><label class="adm-sw"><input type="checkbox" value="1" id="admEditKwGoTay"><span class="adm-sw-track"></span><span class="adm-sw-txt"><b id="admEditGoTayTen">Bắt gõ tay keyword</b><span class="adm-sw-on">ON</span><span class="adm-sw-off">OFF</span><br><span id="admEditGoTayMoTa">ON: mọi từ khoá của CAMP này đều phải gõ tay, chặn copy. OFF: không bắt gõ tay, user copy được.</span></span></label></div>
        <div id="admEditChoPhepNguonWrap" style="margin-bottom:12px"><label class="adm-sw"><input type="checkbox" value="1" id="admEditChoPhepNguon"><span class="adm-sw-track"></span><span class="adm-sw-txt"><b>Cho phép sitetop.one nhận camp này</b><span class="adm-sw-on">ON</span><span class="adm-sw-off">OFF</span><br><span>ON: cầu nối gửi camp sang sitetop.one (chỉ khi camp đang chạy). OFF: chỉ chạy trên .net — camp đang hiện bên .one sẽ tạm dừng ở lần đồng bộ kế (≤5 phút).</span></span></label></div>
        <div id="admEditKhongCdWrap" style="margin-bottom:12px"><label class="adm-sw"><input type="checkbox" value="1" id="admEditKhongCd"><span class="adm-sw-track"></span><span class="adm-sw-txt"><b>Không yêu cầu chuyển động</b><span class="adm-sw-on">ON</span><span class="adm-sw-off">OFF</span><br><span>ON: user KHÔNG phải cuộn trang / chạm / click trên web đích — vào web, bấm nút widget xác minh là đồng hồ chạy thẳng tới hết thời gian của camp rồi hiện mã. OFF: giữ nguyên như hiện nay (có chốt thao tác giữa chừng).</span></span></label></div>
        <div style="margin-bottom:12px">
            <div style="grid-column:1/-1"><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">URL đích <span style="color:red">*</span></label><div id="admEditDestList"></div><button type="button" class="adm-dest-add" onclick="admAddDest('','admEditDestList')">+ Thêm URL</button></div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;margin-bottom:12px">
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Loại traffic</label><select id="admEditTT" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 8px;font-size:13px"><option value="1step">1 bước</option><option value="2step">2 bước</option><option value="nocode">Mã cố định</option></select></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Giá/view (KH trả)</label><input id="admEditPrice" type="number" min="1" step="1" readonly style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px;font-weight:700;color:#0073aa;background:#f7f5f0"><div id="admEditPriceHint" style="display:none;font-size:10px;color:#9ca3af;margin-top:2px">Chỉ chỉnh được khi camp Chờ duyệt hoặc Tạm dừng</div></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Onsite</label><select id="admEditOnsite" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 8px;font-size:13px"><?php foreach($oe as $s=>$e): ?><option value="<?php echo $s; ?>"><?php echo $s; ?>s<?php if($e>0) echo ' (+'.number_format($e).'đ)'; ?></option><?php endforeach; ?></select></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Vị trí trên Google</label><select id="admEditSerp" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 8px;font-size:13px"><?php for($vp=1;$vp<=10;$vp++) echo '<option value="'.$vp.'">Trang '.$vp.'</option>'; ?></select></div>
        </div>
        <div id="admEditPriceWarn" style="display:none;margin-bottom:12px;padding:8px 12px;background:#fdecea;border:1px solid #f5c6c2;border-radius:6px;font-size:12px;color:#dc3232">Giá KH trả đang thấp hơn tiền user nhận/view — nền tảng sẽ bù lỗ mỗi lượt.</div>
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;margin-bottom:4px">
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">User nhận/view</label><div id="admEditReward" style="height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px;font-weight:600;color:#46b450;display:flex;align-items:center;background:#f7f5f0"></div></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Số ngày</label><input id="admEditDays" type="number" min="1" oninput="admEditQtyTuSoNgay()" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px"></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Tổng số lượt</label><input id="admEditQty" type="number" min="1" oninput="admEditSoNgayTuQty()" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px"></div>
        </div>
        <div id="admEditDaysHint" style="font-size:11px;color:#787c82;margin-bottom:12px;text-align:right"></div>
        <div style="margin-bottom:12px"><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Ghi chú <span style="font-weight:400;color:#9ca3af">(chỉ admin thấy, khách không thấy)</span></label><textarea id="admEditGhiChu" rows="3" maxlength="1000" placeholder="VD: khách hẹn gia hạn 30/11, đã giảm giá 10%…" style="width:100%;border:1px solid #ddd;border-radius:6px;padding:8px 10px;font-size:13px;line-height:1.45;resize:vertical;font-family:inherit"></textarea></div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">
            <div style="min-width:0"><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Ảnh Desktop</label><div id="admEditSsDPrev" style="height:100px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><label id="admEditSsDBtn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" id="admEditSsD" accept="image/*" style="display:none" onchange="admEditImgbbUpload(this,'admEditSsDPrev','admEditSsDUrl','admEditSsDBtn')"></label><input type="hidden" id="admEditSsDUrl"></div>
            <div style="min-width:0"><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Ảnh Mobile</label><div id="admEditSsMPrev" style="height:100px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><label id="admEditSsMBtn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" id="admEditSsM" accept="image/*" style="display:none" onchange="admEditImgbbUpload(this,'admEditSsMPrev','admEditSsMUrl','admEditSsMBtn')"></label><input type="hidden" id="admEditSsMUrl"></div>
        </div>
        <div id="admEditNocodeSection" style="display:none;margin-bottom:12px;padding:12px;background:#f0f6ff;border:1px solid #c3d9f0;border-radius:8px">
            <div style="margin-bottom:10px"><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Mã cố định (KH đặt)</label><input id="admEditFixedCode" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:14px;font-weight:700;color:#d63638;letter-spacing:1px"></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Ảnh mô tả vị trí mã</label><div id="admEditNocodeSsPrev" style="max-height:200px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><label id="admEditSsNocodeBtn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" id="admEditSsNocode" accept="image/*" style="display:none" onchange="admEditImgbbUpload(this,'admEditNocodeSsPrev','admEditSsNocodeUrl','admEditSsNocodeBtn')"></label><input type="hidden" id="admEditSsNocodeUrl"></div>
        </div>
        <div id="admEdit2stepSection" style="display:none;margin-bottom:12px;padding:12px;background:#fff8ed;border:1px solid #f0c987;border-radius:8px">
            <div style="font-size:11px;color:#8a5a00;margin-bottom:8px;line-height:1.5">Ảnh hiện ở bước 2, sau khi user chờ hết đếm ngược. <b>Có nhập "Link khi bấm ảnh" thì user bấm thẳng vào ảnh là chuyển trang. Bỏ trống thì ảnh chỉ để đối chiếu — bấm vào không đi đâu, user phải tự tìm đúng mục đó trên trang mà bấm.</b> Không tải ảnh thì giữ nguyên danh sách link tự dò như cũ.</div>
            <div style="margin-bottom:10px"><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Ảnh bước 2</label><div id="admEditStep2Prev" style="max-height:200px;background:#f7f5f0;border-radius:6px;display:flex;align-items:center;justify-content:center;margin-bottom:6px;overflow:hidden"><span style="font-size:11px;color:#9ca3af">Chưa có</span></div><div id="admEditStep2ImgUrlTxt" style="font-size:10px;color:#787c82;word-break:break-all;margin-bottom:6px;font-family:monospace"></div><label id="admEditStep2Btn" style="display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;background:#2271b1;color:#fff;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer"><svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>Tải ảnh<input type="file" id="admEditStep2" accept="image/*" style="display:none" onchange="admEditImgbbUpload(this,'admEditStep2Prev','admEditStep2ImgUrl','admEditStep2Btn')"></label><input type="hidden" id="admEditStep2ImgUrl"></div>
            <div><label style="display:block;font-size:11px;font-weight:600;color:#50575e;margin-bottom:3px">Link khi bấm ảnh</label><input id="admEditStep2Target" type="url" style="width:100%;height:36px;border:1px solid #ddd;border-radius:6px;padding:0 10px;font-size:13px" placeholder="Để trống = ảnh không bấm được, user tự tìm"></div>
        </div>
        <div id="admEditMsg" style="min-height:18px;margin-bottom:8px;font-size:13px;text-align:center"></div>
        <button type="submit" id="admEditBtn" class="button button-primary" style="width:100%;height:38px;font-size:14px">Lưu thay đổi</button>
    </form>
</div>
</div>

<script>
var ADM_AJAX = '<?php echo admin_url("admin-ajax.php"); ?>';
var ADM_NONCE = '<?php echo wp_create_nonce("sitetop_admin_nonce"); ?>';
/* SỬA NHANH VIEW HÔM NAY + ĐÃ CHẠY ngay trên dòng camp (15/11/2026, chủ site). Số max/ngày vẫn sửa trong khung sửa camp.
   View hôm nay (số vàng): cùng cổng với Đã chạy, kèm hom_nay=1 — Đã chạy ± Δ, tiền khách, và tính vào hạn mức ngày.
   Đã chạy: cổng riêng sitetop_admin_sua_da_chay — khách đồng bộ Tổng views / Số dư / Đã chi theo PHẦN CHÊNH;
   mỗi lần bấm Lưu có mã req riêng → gửi lại không tính hai lần. */
function admSoTienVN(n){ return Math.round(n).toLocaleString('vi-VN') + 'đ'; }
function admSuaHomNay(id) {
    var tr = document.querySelector('tr[data-camp="' + id + '"]'); if (!tr) return;
    var o = tr.querySelector('.col-daily'), so = o ? o.querySelector('.so-hn') : null; if (!o || !so || o.querySelector('input')) return;
    var chay = tr.querySelector('td[data-camp-chay]'), gia = chay ? (parseFloat(chay.getAttribute('data-gia')) || 0) : 0;
    var cu = parseInt(so.textContent, 10) || 0, goc = o.innerHTML;
    o.innerHTML = '<div style="font-size:10px;color:#787c82;margin-bottom:2px">View hôm nay</div><input type="number" min="0" style="width:80px;height:28px;min-height:28px;padding:0 6px;font-size:13px">'
        + '<div class="dc-xem" style="font-size:11px;color:#787c82;margin-top:3px;max-width:170px;line-height:1.35"></div>'
        + '<div style="display:flex;gap:4px;margin-top:4px;align-items:center"><button type="button" class="button button-small button-primary">Lưu</button><button type="button" class="button button-small">Huỷ</button></div><div class="dc-loi" style="font-size:11px;color:#b32d2e;max-width:170px"></div>';
    var ip = o.querySelector('input'), b = o.querySelectorAll('button'), xem = o.querySelector('.dc-xem'), loi = o.querySelector('.dc-loi');
    function goiY(){
        var v = parseInt(ip.value, 10), d = (v >= 0 ? v : cu) - cu;
        if (!d) { xem.textContent = 'Chưa đổi'; return; }
        xem.innerHTML = (d > 0 ? '+' : '') + d.toLocaleString('vi-VN') + ' lượt (Đã chạy cũng ' + (d > 0 ? '+' : '') + d + ') · khách ' + (d > 0 ? '<b style="color:#b32d2e">bị trừ ' : '<b style="color:#1a7f37">được hoàn ') + admSoTienVN(Math.abs(d * gia)) + '</b>';
    }
    ip.value = cu; ip.oninput = goiY; goiY(); ip.focus(); ip.select();
    b[1].onclick = function(){ o.innerHTML = goc; };
    b[0].onclick = function(){
        var v = parseInt(ip.value, 10);
        if (!(v >= 0)) { loi.textContent = 'Nhập số ≥ 0'; return; }
        var d = v - cu; if (!d) { o.innerHTML = goc; return; }
        var tien = Math.round(d * gia);
        if (!confirm('View hôm nay camp #' + id + ': ' + cu + ' → ' + v + ' (' + (d > 0 ? '+' : '') + d + ' lượt).\n'
            + 'Đã chạy cũng ' + (d > 0 ? '+' : '') + d + ' lượt. ' + (d > 0 ? 'Khách bị TRỪ ' : 'Khách được HOÀN ') + admSoTienVN(Math.abs(tien)) + ' (' + Math.abs(d) + ' × ' + admSoTienVN(gia) + ').\n'
            + 'Lượt này tính vào hạn mức ngày. Tổng views, Số dư, Đã chi của khách đổi theo; lịch sử khách giữ nguyên.\n\nTiếp tục?')) return;
        b[0].disabled = true; b[1].disabled = true; b[0].textContent = 'Đang lưu…'; loi.textContent = '';
        var cuChay = chay ? (parseInt(chay.getAttribute('data-chay'), 10) || 0) : 0;
        var fd = new FormData();
        fd.append('action', 'sitetop_admin_sua_da_chay'); fd.append('nonce', ADM_NONCE); fd.append('hom_nay', '1');
        fd.append('campaign_id', id); fd.append('cu', cuChay); fd.append('moi', cuChay + d);
        fd.append('req', 'hn' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10));
        admGuiAjax(fd).then(function(r){
            if (r && r.success && r.data && r.data.doi) {
                o.innerHTML = goc; o.querySelector('.so-hn').textContent = (r.data.hom_nay != null ? r.data.hom_nay : v);
                if (chay) {
                    chay.setAttribute('data-chay', r.data.completed);
                    var sc = chay.querySelector('.so-chay'); if (sc) sc.textContent = Number(r.data.completed).toLocaleString('en-US');
                    var tc = chay.querySelector('.tien-chay'); if (tc) tc.textContent = r.data.da_chi_camp;
                }
                var g = document.createElement('div'); g.style.cssText = 'font-size:10px;color:' + (r.data.tien > 0 ? '#b32d2e' : '#1a7f37');
                g.textContent = (r.data.tien > 0 ? 'Đã trừ khách ' : 'Đã hoàn khách ') + admSoTienVN(Math.abs(r.data.tien)); o.appendChild(g);
            } else if (r && r.success) { o.innerHTML = goc; }
            else { b[0].disabled = false; b[1].disabled = false; b[0].textContent = 'Lưu'; loi.textContent = (r && r.data) ? r.data : 'Chưa lưu được — chưa có gì thay đổi'; }
        }).catch(function(){ b[0].disabled = false; b[1].disabled = false; b[0].textContent = 'Lưu'; loi.textContent = 'Lỗi mạng — kiểm tra lại số trước khi lưu lần nữa'; });
    };
}
function admSuaChay(id) {
    var o = document.querySelector('td[data-camp-chay="' + id + '"]'); if (!o || o.querySelector('input')) return;
    var cu = parseInt(o.getAttribute('data-chay'), 10) || 0, gia = parseFloat(o.getAttribute('data-gia')) || 0;
    var goc = o.innerHTML;
    o.innerHTML = '<input type="number" min="0" style="width:90px;height:28px;min-height:28px;padding:0 6px;font-size:13px">'
        + '<div class="dc-xem" style="font-size:11px;color:#787c82;margin-top:3px;max-width:170px;line-height:1.35"></div>'
        + '<div style="display:flex;gap:4px;margin-top:4px;align-items:center"><button type="button" class="button button-small button-primary">Lưu</button><button type="button" class="button button-small">Huỷ</button></div><div class="dc-loi" style="font-size:11px;color:#b32d2e;max-width:170px"></div>';
    var ip = o.querySelector('input'), b = o.querySelectorAll('button'), xem = o.querySelector('.dc-xem'), loi = o.querySelector('.dc-loi');
    function goiY(){
        var v = parseInt(ip.value, 10), d = (v >= 0 ? v : cu) - cu;
        if (!d) { xem.textContent = 'Chưa đổi'; return; }
        xem.innerHTML = (d > 0 ? '+' : '') + d.toLocaleString('vi-VN') + ' lượt · khách ' + (d > 0 ? '<b style="color:#b32d2e">bị trừ ' : '<b style="color:#1a7f37">được hoàn ') + admSoTienVN(Math.abs(d * gia)) + '</b>';
    }
    ip.value = cu; ip.oninput = goiY; goiY(); ip.focus(); ip.select();
    b[1].onclick = function(){ o.innerHTML = goc; };
    b[0].onclick = function(){
        var v = parseInt(ip.value, 10);
        if (!(v >= 0)) { loi.textContent = 'Nhập số ≥ 0'; return; }
        var d = v - cu;
        if (!d) { o.innerHTML = goc; return; }
        var tien = Math.round(d * gia);
        if (!confirm('Đã chạy camp #' + id + ': ' + cu.toLocaleString('vi-VN') + ' → ' + v.toLocaleString('vi-VN') + ' (' + (d > 0 ? '+' : '') + d + ' lượt).\n'
            + (d > 0 ? 'Khách bị TRỪ ' : 'Khách được HOÀN ') + admSoTienVN(Math.abs(tien)) + ' (' + Math.abs(d) + ' × ' + admSoTienVN(gia) + ').\n'
            + 'Tổng views, Số dư và Đã chi của khách đổi theo. Lịch sử của khách giữ nguyên.\n\nTiếp tục?')) return;
        b[0].disabled = true; b[1].disabled = true; b[0].textContent = 'Đang lưu…'; loi.textContent = '';
        var fd = new FormData();
        fd.append('action', 'sitetop_admin_sua_da_chay'); fd.append('nonce', ADM_NONCE);
        fd.append('campaign_id', id); fd.append('cu', cu); fd.append('moi', v);
        fd.append('req', 'dc' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10));
        admGuiAjax(fd).then(function(r){
            if (r && r.success && r.data && r.data.doi) {
                o.innerHTML = goc;
                o.setAttribute('data-chay', r.data.completed);
                o.querySelector('.so-chay').textContent = Number(r.data.completed).toLocaleString('en-US');
                o.querySelector('.tien-chay').textContent = r.data.da_chi_camp;
                var g = document.createElement('div'); g.style.cssText = 'font-size:10px;color:' + (r.data.tien > 0 ? '#b32d2e' : '#1a7f37');
                g.textContent = (r.data.tien > 0 ? 'Đã trừ khách ' : 'Đã hoàn khách ') + admSoTienVN(Math.abs(r.data.tien)); o.appendChild(g);
            } else if (r && r.success) { o.innerHTML = goc; }
            else { b[0].disabled = false; b[1].disabled = false; b[0].textContent = 'Lưu'; loi.textContent = (r && r.data) ? r.data : 'Chưa lưu được — chưa có gì thay đổi'; }
        }).catch(function(){ b[0].disabled = false; b[1].disabled = false; b[0].textContent = 'Lưu'; loi.textContent = 'Lỗi mạng — kiểm tra lại số trước khi lưu lần nữa'; });
    };
}
/* Ô GHI CHÚ trên dòng camp (14/11/2026): sửa + lưu tại chỗ, lưu riêng (sitetop_admin_luu_ghi_chu_camp),
   nên camp đang chạy hay trạng thái nào cũng ghi được. Khách không thấy. */
function admGhiChuVe(id, txt) {
    var td = document.querySelector('td[data-camp-gc="' + id + '"]'); if (!td) return;
    td.innerHTML = '';
    var d = document.createElement('div'); d.className = 'camp-ghi-chu'; d.title = 'Ghi chú admin (khách không thấy)';
    d.setAttribute('style', 'font-size:12px;color:#8a5a00;background:#fff8e1;border-left:3px solid #dba617;padding:4px 7px;border-radius:3px;white-space:pre-wrap;word-break:break-word;margin-bottom:4px' + (txt ? '' : ';display:none')); d.textContent = txt || '';
    var b = document.createElement('button'); b.type = 'button'; b.className = 'button button-small'; b.style.fontSize = '11px';
    b.textContent = txt ? 'Sửa ghi chú' : '+ Ghi chú'; b.onclick = function(){ admGhiChuMo(id); };
    td.appendChild(d); td.appendChild(b);
}
function admGhiChuMo(id) {
    var td = document.querySelector('td[data-camp-gc="' + id + '"]'); if (!td || td.querySelector('textarea')) return;
    var cu = (td.querySelector('.camp-ghi-chu') || {}).textContent || '';
    td.innerHTML = '<textarea rows="3" maxlength="1000" placeholder="Ghi chú cho camp này…" style="width:100%;min-width:160px;font-size:12px;line-height:1.4;padding:5px 7px;border:1px solid #c3c4c7;border-radius:4px;font-family:inherit"></textarea>'
        + '<div style="display:flex;gap:4px;margin-top:4px;align-items:center"><button type="button" class="button button-small button-primary">Lưu</button><button type="button" class="button button-small">Huỷ</button><span style="font-size:11px;color:#b32d2e"></span></div>';
    var ta = td.querySelector('textarea'), nut = td.querySelectorAll('button'), loi = td.querySelector('span');
    ta.value = cu; ta.focus();
    nut[1].onclick = function(){ admGhiChuVe(id, cu); };
    nut[0].onclick = function(){
        nut[0].disabled = true; nut[0].textContent = 'Đang lưu…'; loi.textContent = '';
        var fd = new FormData();
        fd.append('action', 'sitetop_admin_luu_ghi_chu_camp'); fd.append('nonce', ADM_NONCE);
        fd.append('campaign_id', id); fd.append('ghi_chu', ta.value);
        admGuiAjax(fd).then(function(r){   // gửi lại khi 503
            if (r && r.success) { admGhiChuVe(id, (r.data && r.data.ghi_chu) || ''); }
            else { nut[0].disabled = false; nut[0].textContent = 'Lưu'; loi.textContent = 'Chưa lưu được, thử lại'; }
        }).catch(function(){ nut[0].disabled = false; nut[0].textContent = 'Lưu'; loi.textContent = 'Lỗi mạng, thử lại'; });
    };
}
/* Gửi một yêu cầu admin-ajax; gặp 503 thì đợi rồi gửi lại, tối đa 2 lần (11/10/2026). 503 ở đây là trang bảo trì
   db-error.php: CSDL chạm trần kết nối nên WordPress dừng NGAY lúc kết nối, chưa chạy gì — gửi lại lệnh lưu là an toàn
   (mà lỡ đã ghi thì ghi lại đúng các giá trị đó cũng y hệt). Trước đây gặp 503 là nút kẹt "Đang lưu..." mãi,
   hoặc cả trang tải lại. */
function admGuiAjax(fd, lan) {
    lan = lan || 0;
    return fetch(ADM_AJAX, {method:'POST', body:fd, credentials:'same-origin'}).then(function(r){
        if (r.status === 503 && lan < 2) {
            return new Promise(function(xong){ setTimeout(xong, 1200 * (lan + 1)); }).then(function(){ return admGuiAjax(fd, lan + 1); });
        }
        return r.json();
    });
}
var ADM_PRICE_SETTINGS = {
    keyword_search: {'1step':<?php echo (int)sitetop_get_option('keyword_price_1step',1200); ?>,'2step':<?php echo (int)sitetop_get_option('keyword_price_2step',1500); ?>,'nocode':<?php echo (int)sitetop_get_option('keyword_price_nocode',1200); ?>},
    traffic_direct: {'1step':<?php echo (int)sitetop_get_option('direct_price_1step',1200); ?>,'2step':<?php echo (int)sitetop_get_option('direct_price_2step',1200); ?>,'nocode':<?php echo (int)sitetop_get_option('direct_price_nocode',1200); ?>}
};
var ADM_REWARD_SETTINGS = {
    keyword_search: {'1step':<?php echo (int)sitetop_get_option('keyword_user_1step',800); ?>,'2step':<?php echo (int)sitetop_get_option('keyword_user_2step',1000); ?>,'nocode':<?php echo (int)sitetop_get_option('keyword_user_nocode',800); ?>},
    traffic_direct: {'1step':<?php echo (int)sitetop_get_option('direct_user_1step',500); ?>,'2step':<?php echo (int)sitetop_get_option('direct_user_2step',700); ?>,'nocode':<?php echo (int)sitetop_get_option('direct_user_nocode',800); ?>}
};
var ADM_ONSITE_EXTRA = {70:<?php echo (int)sitetop_get_option('onsite_extra_70',0); ?>,80:<?php echo (int)sitetop_get_option('onsite_extra_80',100); ?>,90:<?php echo (int)sitetop_get_option('onsite_extra_90',200); ?>,100:<?php echo (int)sitetop_get_option('onsite_extra_100',300); ?>,120:<?php echo (int)sitetop_get_option('onsite_extra_120',400); ?>,150:<?php echo (int)sitetop_get_option('onsite_extra_150',500); ?>};
/* Thưởng user / view cho từng (loại camp, loại traffic, onsite) — tính SẴN ở máy chủ bằng chính
   sitetop_user_reward_cho_camp(), hàm máy chủ dùng khi lưu (06/10/2026). JS chỉ tra bảng, không
   tự tính lại theo rate VNĐ nữa: sang USD mà tự tính là ra 500 thay vì $0,0227. */
var ADM_USER_REWARD_TINH = <?php
    $_bang = array();
    foreach ( array( 'keyword_search', 'traffic_direct' ) as $_ct ) {
        foreach ( array( '1step', '2step', 'nocode' ) as $_tt ) {
            foreach ( array( 70, 80, 90, 100, 120, 150 ) as $_os ) {
                $_bang[ $_ct ][ $_tt ][ $_os ] = sitetop_user_reward_cho_camp( $_ct, $_tt, $_os );
            }
        }
    }
    echo wp_json_encode( $_bang );
?>;
var ADM_USER_ONSITE_EXTRA2 = {70:<?php echo (int)sitetop_get_option('user_onsite_extra_70',0); ?>,80:<?php echo (int)sitetop_get_option('user_onsite_extra_80',0); ?>,90:<?php echo (int)sitetop_get_option('user_onsite_extra_90',0); ?>,100:<?php echo (int)sitetop_get_option('user_onsite_extra_100',0); ?>,120:<?php echo (int)sitetop_get_option('user_onsite_extra_120',0); ?>,150:<?php echo (int)sitetop_get_option('user_onsite_extra_150',0); ?>};
var _admEditTaskType = 'keyword_search';
var _admEditGiaKhach = null; // bảng giá riêng của khách chủ camp đang sửa (08/10/2026)
var _admEditStatus = '';
/* SỐ NGÀY của camp (14/11/2026, chủ site). Camp không lưu số ngày riêng: lúc tạo, Tổng số lượt =
   Traffic/ngày × Số ngày. Nên ở đây Số ngày = ceil(Tổng lượt ÷ Traffic/ngày). Sửa Số ngày → Tổng lượt =
   Traffic/ngày × Số ngày (giống form tạo). Sửa Tổng lượt hoặc Traffic/ngày → tính lại Số ngày, KHÔNG tự đổi
   Tổng lượt (tránh lặng lẽ đổi số lượt khách đã trả). */
var _admEditDone = 0;
function admEditGoiYNgay() {
    var d = parseInt(document.getElementById('admEditDaily').value, 10) || 0;
    var q = parseInt(document.getElementById('admEditQty').value, 10) || 0;
    var h = document.getElementById('admEditDaysHint'); if (!h) return;
    if (d <= 0 || q <= 0) { h.textContent = ''; return; }
    var con = Math.max(0, q - _admEditDone);
    h.textContent = d.toLocaleString('vi-VN') + ' lượt/ngày × ' + Math.ceil(q / d) + ' ngày'
        + (q % d ? ' (ngày cuối ' + (q % d).toLocaleString('vi-VN') + ' lượt)' : '')
        + ' · đã chạy ' + _admEditDone.toLocaleString('vi-VN') + ' lượt · còn ≈ ' + Math.ceil(con / d) + ' ngày';
}
function admEditSoNgayTuQty() {
    var d = parseInt(document.getElementById('admEditDaily').value, 10) || 0;
    var q = parseInt(document.getElementById('admEditQty').value, 10) || 0;
    document.getElementById('admEditDays').value = (d > 0 && q > 0) ? Math.ceil(q / d) : '';
    admEditGoiYNgay();
}
function admEditQtyTuSoNgay() {
    var d = parseInt(document.getElementById('admEditDaily').value, 10) || 0;
    var n = parseInt(document.getElementById('admEditDays').value, 10) || 0;
    if (d > 0 && n > 0) document.getElementById('admEditQty').value = d * n;
    admEditGoiYNgay();
}
var _admEditRewardVal = 0;

// Recalc giá/reward gợi ý từ settings — chỉ gọi khi đổi Loại traffic / Onsite
// (lúc mở modal hiển thị giá trị ĐANG LƯU của camp, không recalc)
function admCalcPriceReward() {
    var tt = document.getElementById('admEditTT').value;
    var os = parseInt(document.getElementById('admEditOnsite').value);
    var prices = (_admEditGiaKhach && _admEditGiaKhach[_admEditTaskType]) ? _admEditGiaKhach[_admEditTaskType] : (ADM_PRICE_SETTINGS[_admEditTaskType] || ADM_PRICE_SETTINGS.keyword_search); // giá riêng khách chủ camp
    var rewards = ADM_REWARD_SETTINGS[_admEditTaskType] || ADM_REWARD_SETTINGS.keyword_search;
    var price = (prices[tt] || 1200) + (ADM_ONSITE_EXTRA[os] || 0);
    var _bt = ((ADM_USER_REWARD_TINH[_admEditTaskType] || ADM_USER_REWARD_TINH.keyword_search)[tt] || {})[os];
    var reward = (_bt !== undefined) ? Number(_bt) : (rewards[tt] || 800) + (ADM_USER_ONSITE_EXTRA2[os] || 0);
    document.getElementById('admEditPrice').value = price;
    _admEditRewardVal = reward;
    document.getElementById('admEditReward').textContent = (typeof stTienUser==='function') ? stTienUser(reward) : reward.toLocaleString('vi-VN') + 'đ';
    admEditPriceWarnCheck();
}

function admEditPriceWarnCheck() {
    var price = parseFloat(document.getElementById('admEditPrice').value) || 0;
    /* Giá khách là VNĐ; thưởng user có thể là USD — quy về VNĐ rồi mới so (06/10/2026). */
    var _thuongVnd = _admEditRewardVal * ((typeof ST_USD!=='undefined' && ST_USD) ? ST_TYGIA : 1);
    document.getElementById('admEditPriceWarn').style.display = (price > 0 && price < _thuongVnd) ? 'block' : 'none';
}

document.getElementById('admEditTT').addEventListener('change', function(){
    admCalcPriceReward();
    document.getElementById('admEditNocodeSection').style.display = this.value === 'nocode' ? 'block' : 'none';
    var es2 = document.getElementById('admEdit2stepSection');
    if (es2) es2.style.display = this.value === '2step' ? 'block' : 'none';
});
document.getElementById('admEditOnsite').addEventListener('change', admCalcPriceReward);
document.getElementById('admEditPrice').addEventListener('input', admEditPriceWarnCheck);

function admEditImgbbUpload(input, prevId, hiddenId, btnId) {
    var f = input.files[0]; if (!f) return;
    var prev = document.getElementById(prevId);
    var btn = document.getElementById(btnId);
    var hidden = document.getElementById(hiddenId);
    prev.innerHTML = '<span style="font-size:11px;color:#9ca3af">Đang tải lên...</span>';
    if (btn) { btn.style.opacity = '0.6'; btn.style.pointerEvents = 'none'; }
    var fd = new FormData();
    fd.append('action', 'sitetop_upload_screenshot');
    fd.append('nonce', ADM_NONCE);
    fd.append('file', f);
    admGuiAjax(fd).then(function(r){   // gặp 503 tự gửi lại (11/10/2026) — xem admImgbbUpload
        if (btn) { btn.style.opacity = ''; btn.style.pointerEvents = ''; }
        if (r.success && r.data.url) {
            prev.innerHTML = '<img src="'+r.data.url+'" style="max-height:100px;max-width:100%;object-fit:contain;border-radius:4px">';
            if (hidden) hidden.value = r.data.url;
            var txt = document.getElementById(hiddenId + 'Txt');   // ô hiện URL, nếu có
            if (txt) txt.textContent = r.data.url;
        } else {
            prev.innerHTML = '<span style="font-size:11px;color:#dc3232">'+(r.data||'Upload lỗi')+'</span>';
            input.value = '';
        }
    }).catch(function(){
        if (btn) { btn.style.opacity = ''; btn.style.pointerEvents = ''; }
        prev.innerHTML = '<span style="font-size:11px;color:#dc3232">Lỗi kết nối — bấm "Tải ảnh" lại</span>';
        input.value = '';
    });
}

function openAdminEditCamp(id) {
    var fd = new FormData();
    fd.append('action','sitetop_admin_get_campaign');
    fd.append('nonce',ADM_NONCE);
    fd.append('campaign_id',id);
    admGuiAjax(fd).then(function(r){
        if (!r.success) { alert(r.data||'Lỗi'); return; }
        var c = r.data;
        document.getElementById('admEditCampLabel').textContent = '#'+c.id+' ('+c.customer_username+')';
        document.getElementById('admEditId').value = c.id;
        document.getElementById('admEditKw').value = c.keyword||'';
        document.getElementById('admEditKwGoTay').checked = String(c.kw_bat_go_tay || '0') === '1';
        document.getElementById('admEditKhongCd').checked = String(c.khong_doi_cd || '0') === '1';
        var _cpn = document.getElementById('admEditChoPhepNguon'); if (_cpn) { _cpn.checked = String(c.cho_phep_nguon || '0') === '1'; document.getElementById('admEditChoPhepNguonWrap').style.display = c.la_guong ? 'none' : ''; }
        document.getElementById('admEditDaily').value = c.daily_traffic||10;
        var adl=document.getElementById('admEditDestList');
        if(adl){
            adl.innerHTML='';
            var dul=(c.destination_urls&&c.destination_urls.length)?c.destination_urls:[c.target_url||''];
            dul.forEach(function(u){ admAddDest(u,'admEditDestList'); });
            admSyncDest('admEditDestList');
        }
        document.getElementById('admEditTT').value = c.traffic_type||'1step';
        document.getElementById('admEditOnsite').value = String(c.onsite_time||70);
        document.getElementById('admEditSerp').value = String(c.serp_page||1);
        document.getElementById('admEditQty').value = c.quantity||150;
        _admEditDone = parseInt(c.completed, 10) || 0;
        document.getElementById('admEditGhiChu').value = c.ghi_chu || '';
        admEditSoNgayTuQty();
        _admEditTaskType = c.task_type || 'keyword_search';
        _admEditGiaKhach = c.gia_khach || null;
        _admEditStatus = c.status || '';
        if (_admEditTaskType === 'traffic_direct') {
            document.getElementById('admEditKwCell').style.display = 'none';
            document.getElementById('admEditKwRow').style.gridTemplateColumns = '1fr';
            document.getElementById('admEditKw').value = '';
        } else {
            document.getElementById('admEditKwCell').style.display = '';
            document.getElementById('admEditKwRow').style.gridTemplateColumns = '1fr 100px';
        }
        // Đặt SAU khi biết _admEditTaskType: danh sách URL ở trên dựng trước khi biết loại camp.
        admApplyGoTay(_admEditTaskType,'admEditGoTayWrap','admEditKwGoTay','admEditGoTayTen','admEditGoTayMoTa');
        admApplyDestType('admEditDestList', _admEditTaskType==='traffic_direct');
        /* Hiển thị giá/reward ĐANG LƯU của camp; giá cho sửa khi Chờ duyệt hoặc Tạm dừng.
           Danh sách này phải KHỚP chốt bên máy chủ (sitetop_ajax_admin_update_campaign):
           mở ở đây mà quên mở bên kia thì admin gõ giá mới, bấm lưu, không báo lỗi gì cả
           nhưng giá cũ vẫn nguyên. */
        var priceInput = document.getElementById('admEditPrice');
        var priceEditable = (_admEditStatus === 'pending' || _admEditStatus === 'paused');
        priceInput.value = Math.round(parseFloat(c.price_per_view)||0) || 1200;
        priceInput.readOnly = !priceEditable;
        priceInput.style.background = priceEditable ? '#fff' : '#f7f5f0';
        document.getElementById('admEditPriceHint').style.display = priceEditable ? 'none' : 'block';
        // KHÔNG làm tròn: chế độ USD thưởng là $0,0227/view — Math.round ra 0 (06/10/2026).
        _admEditRewardVal = parseFloat(c.user_reward)||0;
        document.getElementById('admEditReward').textContent = (typeof stTienUser==='function') ? stTienUser(_admEditRewardVal) : _admEditRewardVal.toLocaleString('vi-VN') + 'đ';
        admEditPriceWarnCheck();
        // Screenshots
        var dp = document.getElementById('admEditSsDPrev');
        var mp = document.getElementById('admEditSsMPrev');
        var imgStyle = 'max-height:100px;max-width:100%;object-fit:contain;border-radius:4px';
        var noImg = '<span style="font-size:11px;color:#9ca3af">Chưa có</span>';
        dp.innerHTML = (c.screenshot_desktop_url && c.screenshot_desktop_url.length > 5 && c.screenshot_desktop_url !== 'attached') ? '<img src="'+c.screenshot_desktop_url+'" style="'+imgStyle+'">' : noImg;
        mp.innerHTML = (c.screenshot_mobile_url && c.screenshot_mobile_url.length > 5) ? '<img src="'+c.screenshot_mobile_url+'" style="'+imgStyle+'">' : noImg;
        document.getElementById('admEditSsD').value = '';
        document.getElementById('admEditSsM').value = '';
        document.getElementById('admEditSsDUrl').value = '';
        document.getElementById('admEditSsMUrl').value = '';
        document.getElementById('admEditSsNocodeUrl').value = '';
        // Nocode section
        var nocodeSection = document.getElementById('admEditNocodeSection');
        if ((c.traffic_type||'') === 'nocode') {
            nocodeSection.style.display = 'block';
            document.getElementById('admEditFixedCode').value = c.fixed_code || '';
            var nsPrev = document.getElementById('admEditNocodeSsPrev');
            nsPrev.innerHTML = (c.nocode_screenshot_url && c.nocode_screenshot_url.length > 5) ? '<img src="'+c.nocode_screenshot_url+'" style="max-width:100%;max-height:200px;object-fit:contain;border-radius:4px">' : '<span style="font-size:11px;color:#9ca3af">Chưa có</span>';
        } else {
            nocodeSection.style.display = 'none';
        }
        // Khối bước 2
        var s2Section = document.getElementById('admEdit2stepSection');
        if (s2Section) {
            var is2 = (c.traffic_type||'') === '2step';
            s2Section.style.display = is2 ? 'block' : 'none';
            document.getElementById('admEditStep2ImgUrl').value = is2 ? (c.step2_image_url || '') : '';
            document.getElementById('admEditStep2Target').value = is2 ? (c.step2_target_url || '') : '';
            document.getElementById('admEditStep2').value = '';
            var s2Prev = document.getElementById('admEditStep2Prev');
            s2Prev.innerHTML = (is2 && c.step2_image_url && c.step2_image_url.length > 5)
                ? '<img src="'+c.step2_image_url+'" style="max-width:100%;max-height:200px;object-fit:contain;border-radius:4px">'
                : '<span style="font-size:11px;color:#9ca3af">Chưa có</span>';
            // Hiện URL ĐANG LƯU trong database. Ảnh xem trước có thể là ảnh báo lỗi của
            // ImgBB (nó trả 404 kèm ảnh "image not found" nên trông vẫn như ảnh thật) —
            // nhìn URL mới biết chắc bản lưu đã đổi sau khi tải ảnh mới hay chưa.
            var s2Txt = document.getElementById('admEditStep2ImgUrlTxt');
            if (s2Txt) s2Txt.textContent = (is2 && c.step2_image_url) ? c.step2_image_url : '';
        }
        document.getElementById('admEditMsg').innerHTML = '';
        document.getElementById('admEditBtn').disabled = false;
        document.getElementById('admEditBtn').textContent = 'Lưu thay đổi';
        document.getElementById('adminEditCampModal').style.display = 'flex';
    }).catch(function(){ alert('Máy chủ đang bận, chưa mở được camp — thử lại sau vài giây.'); });
}

document.getElementById('admEditCampForm').addEventListener('submit', function(e) {
    e.preventDefault();
    var btn = document.getElementById('admEditBtn');
    var msg = document.getElementById('admEditMsg');

    var kwVal = (document.getElementById('admEditKw').value || '').trim();
    if (_admEditTaskType === 'keyword_search' && kwVal === '') {
        msg.innerHTML = '<span style="color:#dc3232">Từ khóa không được để trống</span>';
        document.getElementById('admEditKw').focus();
        return;
    }

    // Camp Chờ duyệt / Tạm dừng: gửi giá (có thể đã chỉnh tay) — camp khác không gửi.
    var admPriceToSend = null;
    if (_admEditStatus === 'pending' || _admEditStatus === 'paused') {
        admPriceToSend = parseFloat(document.getElementById('admEditPrice').value);
        if (!(admPriceToSend > 0)) {
            msg.innerHTML = '<span style="color:#dc3232">Giá/view (KH trả) không hợp lệ — phải lớn hơn 0</span>';
            document.getElementById('admEditPrice').focus();
            return;
        }
    }

    btn.disabled = true; btn.textContent = 'Đang lưu...';
    var fd = new FormData();
    fd.append('action','sitetop_admin_update_campaign');
    fd.append('nonce',ADM_NONCE);
    fd.append('campaign_id', document.getElementById('admEditId').value);
    if (_admEditTaskType !== 'traffic_direct') fd.append('keyword', document.getElementById('admEditKw').value);
    if (_admEditTaskType === 'keyword_search' || _admEditTaskType === 'traffic_direct') fd.append('kw_bat_go_tay', document.getElementById('admEditKwGoTay').checked ? '1' : '0');
    fd.append('khong_doi_cd', document.getElementById('admEditKhongCd').checked ? '1' : '0');
    if (document.getElementById('admEditChoPhepNguon') && document.getElementById('admEditChoPhepNguonWrap').style.display !== 'none') fd.append('cho_phep_nguon', document.getElementById('admEditChoPhepNguon').checked ? '1' : '0');
    admDestValues('admEditDestList').forEach(function(u){ fd.append('destination_urls[]', u); });
    fd.append('daily_traffic', document.getElementById('admEditDaily').value);
    fd.append('traffic_type', document.getElementById('admEditTT').value);
    fd.append('onsite_time', document.getElementById('admEditOnsite').value);
    fd.append('serp_page', document.getElementById('admEditSerp').value);
    fd.append('quantity', document.getElementById('admEditQty').value);
    fd.append('ghi_chu', document.getElementById('admEditGhiChu').value);
    if (admPriceToSend !== null) fd.append('price_per_view', admPriceToSend);
    var fc = document.getElementById('admEditFixedCode').value;
    if (document.getElementById('admEditTT').value === 'nocode') fd.append('fixed_code', fc);
    // Screenshots via ImgBB URLs (already uploaded)
    var ssDUrl = document.getElementById('admEditSsDUrl').value;
    var ssMUrl = document.getElementById('admEditSsMUrl').value;
    var ssNUrl = document.getElementById('admEditSsNocodeUrl').value;
    if (ssDUrl) fd.append('screenshot_desktop_url', ssDUrl);
    if (ssMUrl) fd.append('screenshot_mobile_url', ssMUrl);
    if (ssNUrl) fd.append('nocode_screenshot_url', ssNUrl);
    // Bước 2: gửi luôn cả khi rỗng, để sửa/xoá link đích có tác dụng.
    if (document.getElementById('admEditTT').value === '2step') {
        fd.append('step2_image_url', document.getElementById('admEditStep2ImgUrl').value);
        fd.append('step2_target_url', document.getElementById('admEditStep2Target').value);
    }
    admGuiAjax(fd).then(function(r){
        if (r.success) {
            msg.innerHTML = '<span style="color:#46b450">Đã lưu!</span>';
            admCapNhatDongCamp(document.getElementById('admEditId').value, function(){
                document.getElementById('adminEditCampModal').style.display = 'none';
                msg.innerHTML = '';
                btn.disabled = false; btn.textContent = 'Lưu thay đổi';
            }, r.data && r.data.camp);
        } else {
            msg.innerHTML = '<span style="color:#dc3232">'+(r.data||'Lỗi')+'</span>';
            btn.disabled = false; btn.textContent = 'Lưu thay đổi';
        }
    }).catch(function(){
        msg.innerHTML = '<span style="color:#dc3232">Máy chủ đang bận — có thể chưa lưu. Bấm "Lưu thay đổi" lần nữa.</span>';
        btn.disabled = false; btn.textContent = 'Lưu thay đổi';
    });
});

/* SAU KHI LƯU: CẬP NHẬT ĐÚNG DÒNG VỪA SỬA, KHÔNG NẠP LẠI CẢ TRANG (25/09/2026).
   Bản cũ chờ 0,8 giây rồi location.reload() — tức mỗi lần lưu camp là một lượt tải TOÀN BỘ
   trang admin. Đo 25/09: cổng admin-ajax đang gánh ~16 request/giây (đỉnh 45) chủ yếu do trang
   nhiệm vụ thăm dò 2 giây/lần, cộng với chuyện khựng ở cửa hosting, nên lượt tải đó hay phải
   xếp hàng — chủ site thấy "bấm lưu load chậm".
   Số hiển thị lấy từ MÁY CHỦ (sitetop_admin_get_campaign) chứ không lấy từ ô nhập, vì máy chủ
   có thể tự tính lại giá/thưởng theo thời gian onsite — lấy từ form sẽ hiện sai.
   Không thấy dòng (đổi bộ lọc, camp nhảy sang trang khác) hoặc lấy dữ liệu hỏng thì quay về
   cách cũ là nạp lại trang, để không bao giờ hiện số cũ. */
function admCapNhatDongCamp(id, xong, coSan) {
    var tr = document.querySelector('tr[data-camp="' + id + '"]');
    if (!tr) { location.reload(); return; }
    function ve(d) {
        var nhan = {'1step':'1 bước','2step':'2 bước','nocode':'Mã cố định'};
        var nen  = {'1step':'#e7f3ff','2step':'#fff8e1','nocode':'#fef3e2'};
        var mau  = {'1step':'#2271b1','2step':'#dba617','nocode':'#8c5e2a'};

        // Từ khoá + tên miền đích
        var oKw = tr.querySelector('.col-kw');
        if (oKw) {
            var dongKw = oKw.querySelector('div');
            if (d.keyword) {
                if (!dongKw) {
                    dongKw = document.createElement('div');
                    dongKw.setAttribute('style','font-weight:600;font-size:13px;word-break:break-all');
                    oKw.insertBefore(dongKw, oKw.firstChild);
                }
                dongKw.textContent = d.keyword;
            } else if (dongKw) { dongKw.remove(); }
            var link = oKw.querySelector('a');
            if (link && d.target_url) {
                var u = d.target_url.indexOf('://') === -1 ? 'https://' + d.target_url : d.target_url;
                try { var h = new URL(u).hostname; link.href = u; link.textContent = h; link.title = h; } catch(e){}
            }
        }

        // Ghi chú admin ở cột riêng (14/11/2026)
        if (typeof d.ghi_chu !== 'undefined') admGhiChuVe(id, d.ghi_chu);

        // Hạn mức ngày: giữ nguyên số "view hôm nay", chỉ đổi mẫu số
        var oNgay = tr.querySelector('.col-daily .so-ngay');
        if (oNgay) oNgay.textContent = parseInt(d.daily_traffic || 0, 10);

        // Loại nhiệm vụ + thời gian onsite + mã cố định
        var oTT = tr.querySelector('.col-tt');
        if (oTT) {
            var tt = d.traffic_type || '1step', os = parseInt(d.onsite_time || 0, 10);
            var badge = oTT.querySelector('.tt-nhan');
            if (badge) {
                badge.textContent = (nhan[tt] || tt) + (os > 0 ? ' · ' + os + 's' : '');
                badge.style.background = nen[tt] || '#f5f5f5';
                badge.style.color = mau[tt] || '#787c82';
            }
            var oMa = oTT.querySelector('.tt-macodinh');
            if (oMa) {
                var hienMa = (tt === 'nocode' && d.fixed_code);
                oMa.textContent = hienMa ? d.fixed_code : '';
                oMa.style.display = hienMa ? '' : 'none';
            }
        }
        tr.style.transition = 'background .6s'; tr.style.background = '#f0f9f0';
        setTimeout(function(){ tr.style.background = ''; }, 900);
        if (typeof xong === 'function') xong();
    }
    /* Lưu xong máy chủ đã trả kèm dữ liệu camp (11/10/2026) → vẽ ngay, khỏi gọi thêm một request. */
    if (coSan && coSan.id) { ve(coSan); return; }
    var fd = new FormData();
    fd.append('action', 'sitetop_admin_get_campaign');
    fd.append('nonce', ADM_NONCE);
    fd.append('campaign_id', id);
    admGuiAjax(fd)
      .then(function(r){
        if (!r || !r.success || !r.data) { location.reload(); return; }
        ve(r.data);
      })
      .catch(function(){ location.reload(); });
}

function updateWidgetCodeStatus(campaignId, status) {
    var sel = event.target;
    sel.disabled = true;
    var fd = new FormData();
    fd.append('action', 'sitetop_admin_update_widget_code_status');
    fd.append('nonce', '<?php echo wp_create_nonce("sitetop_admin_nonce"); ?>');
    fd.append('campaign_id', campaignId);
    fd.append('widget_code_status', status);
    admGuiAjax(fd)   // gặp 503 tự gửi lại (11/10/2026)
        .then(function(r){
            sel.disabled = false;
            if (r.success) {
                var isAttached = status === 'attached';
                sel.style.background = isAttached ? '#edf7ed' : '#fff8e1';
                sel.style.color = isAttached ? '#46b450' : '#dba617';
                sel.style.borderColor = isAttached ? '#46b450' : '#dba617';
            } else {
                alert(r.data || 'Lỗi');
                sel.value = status === 'attached' ? 'not_attached' : 'attached';
            }
        })
        .catch(function(){   // trước đây không có: gặp 503 là ô chọn bị khoá mãi
            sel.disabled = false;
            sel.value = status === 'attached' ? 'not_attached' : 'attached';
            alert('Máy chủ đang bận, chưa đổi được — thử lại sau vài giây.');
        });
}
/* URL đích: danh sách nhiều dòng. Mỗi dòng 1 input name="destination_urls[]" nên
   form/FormData tự gom thành mảng. Luôn giữ tối thiểu 1 dòng; còn 1 dòng thì ẩn
   nút xoá để form không rơi về 0 ô. Dùng chung cho form tạo và modal sửa. */
function admDestValues(listId){
    return Array.prototype.slice.call(document.querySelectorAll('#'+listId+' input'))
        .map(function(i){return i.value.trim();}).filter(function(v){return v;});
}
function admSyncDest(listId){
    var rows=document.querySelectorAll('#'+listId+' .adm-dest-row');
    if(!rows.length){ admAddDest('', listId); return; }
    Array.prototype.forEach.call(rows,function(r){
        var b=r.querySelector('.adm-dest-del');
        if(b) b.style.visibility=(rows.length<=1)?'hidden':'visible';
    });
}
/* Nút "Bắt gõ tay" dùng CHUNG cột kw_bat_go_tay cho hai loại camp, chỉ khác THỨ bị chặn
   copy: Search chặn từ khoá (user gõ vào Google), Direct chặn URL đích (user gõ vào trình
   duyệt — camp Direct không có từ khoá nào). Loại khác: ẩn nút và tắt cờ. */
var ADM_GO_TAY_TXT={
    keyword_search:['Bắt gõ tay keyword','ON: mọi từ khoá của CAMP này đều phải gõ tay, chặn copy. OFF: không bắt gõ tay, user copy được.'],
    traffic_direct:['Bắt gõ tay URL đích','ON: trang nhiệm vụ bỏ nút Copy và chặn bôi đen URL — user phải tự gõ URL vào trình duyệt. OFF: giữ nút Copy như hiện nay.']
};
function admApplyGoTay(t, idWrap, idChk, idTen, idMoTa){
    var w=document.getElementById(idWrap); if(!w) return;
    var txt=ADM_GO_TAY_TXT[t];
    if(!txt){ w.style.display='none'; var c0=document.getElementById(idChk); if(c0)c0.checked=false; return; }
    w.style.display='';
    var ten=document.getElementById(idTen), mo=document.getElementById(idMoTa);
    if(ten) ten.textContent=txt[0];
    if(mo) mo.textContent=txt[1];
}
/* Camp Direct: ô URL để type=text, nếu không trình duyệt tự chặn dạng gọn "weba.com"
   (máy chủ tự thêm https://, xem sitetop_sanitize_destination_urls). Loại khác giữ type=url. */
function admDestLaDirect(listId){
    if(listId==='admEditDestList') return _admEditTaskType==='traffic_direct';
    var sel=document.getElementById('adm_task_type');
    return !!(sel && sel.value==='traffic_direct');
}
function admSetDestInput(inp, laDirect){
    inp.type = laDirect ? 'text' : 'url';
    inp.placeholder = laDirect ? 'weba.com hoặc https://weba.com' : 'https://...';
}
function admApplyDestType(listId, laDirect){
    var list=document.getElementById(listId); if(!list) return;
    var os=list.querySelectorAll('input[name="destination_urls[]"]');
    for(var i=0;i<os.length;i++) admSetDestInput(os[i], laDirect);
}
function admAddDest(value, listId){
    var list=document.getElementById(listId);
    if(!list || list.children.length>=20) return;
    var row=document.createElement('div'); row.className='adm-dest-row';
    var inp=document.createElement('input');
    inp.name='destination_urls[]'; admSetDestInput(inp, admDestLaDirect(listId));
    if(value) inp.value=value;
    var del=document.createElement('button');
    del.type='button'; del.className='adm-dest-del'; del.title='Xoá URL này'; del.innerHTML='&times;';
    del.onclick=function(){ row.remove(); admSyncDest(listId); };
    row.appendChild(inp); row.appendChild(del);
    list.appendChild(row); admSyncDest(listId);
    if(!value) inp.focus();
}
if(document.getElementById('admDestList')) admAddDest('','admDestList');

</script>

</div>
