<?php
/**
 * Template: Unlock Page (v2.1.1)
 * Trang mở khóa link - Visitor làm theo hướng dẫn để lấy mã từ web đích
 */

if (!defined('ABSPATH')) exit;

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}

// Kiểm tra có session_id từ URL không (sau khi đổi từ khóa)
$url_session_id = sanitize_text_field($_GET['sid'] ?? '');

if (!empty($url_session_id)) {
    // Load từ DB thay vì PHP session
    global $wpdb;
    $visits_table = $wpdb->prefix . 'sitetop_shortlink_visits';
    $campaigns_table = $wpdb->prefix . 'sitetop_keyword_campaigns';
    $shortlinks_table = $wpdb->prefix . 'sitetop_user_shortlinks';
    
    $visit = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $visits_table WHERE session_id = %s",
        $url_session_id
    ));
    
    if ($visit) {
        // Load shortlink
        $shortlink = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $shortlinks_table WHERE id = %d",
            $visit->shortlink_id
        ));
        
        // Load campaign
        $campaign = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $campaigns_table WHERE id = %d",
            $visit->campaign_id
        ));
        
        if ($shortlink) {
            // Cập nhật PHP session (campaign sẽ được load lại từ DB ở line 80)
            $_SESSION['sitetop_shortlink'] = $shortlink;
            if ($campaign) $_SESSION['sitetop_campaign'] = $campaign;
            $_SESSION['sitetop_session_id'] = $url_session_id;
        }
    }
}

$shortlink = $_SESSION['sitetop_shortlink'] ?? null;
$campaign = $_SESSION['sitetop_campaign'] ?? null;
$session_id = $_SESSION['sitetop_session_id'] ?? '';

if (!$shortlink || !$session_id) {
    wp_redirect(home_url());
    exit;
}

// ================================================================
// LUÔN LOAD CAMPAIGN TỪ VISIT HIỆN TẠI (không dùng session cũ)
// Đảm bảo hiển thị đúng campaign/từ khóa mới nhất
// ================================================================
global $wpdb;
$visits_table = $wpdb->prefix . 'sitetop_shortlink_visits';
$campaigns_table = $wpdb->prefix . 'sitetop_keyword_campaigns';

// Lấy visit hiện tại từ DB
$current_visit = $wpdb->get_row($wpdb->prepare(
    "SELECT * FROM $visits_table WHERE session_id = %s",
    $session_id
));

if (!$current_visit) {
    wp_redirect(home_url());
    exit;
}

// ================================================================
// F5 SAU KHI ĐÃ LẤY MÃ XONG → BẮT LÀM LẠI TỪ ĐẦU
// ================================================================
// Phiên PHP vẫn giữ session_id cũ, nên tải lại trang nhiệm vụ sẽ nạp đúng lượt
// ĐÃ hoàn thành. Lượt đó có sẵn from_google=1 và url_matched=1 từ lần trước —
// tức là bỏ qua được bước tìm từ khoá và bước vào đúng domain đích.
// Cùng lỗ hổng đó áp cho ?sid=<phiên đã xong> vì cả hai đường đều đổ về đây.
//
// Xoá phiên rồi đẩy về chính shortlink để sinh lượt MỚI với cờ sạch: bắt buộc
// search lại từ khoá + vào lại đúng URL đích mới lấy được mã tiếp.
// sitetop_create_visit_session loại lượt verified khỏi diện tái sử dụng bằng 3
// điều kiện (step, verified_at, verify_code) nên chắc chắn ra session_id mới.
if ( $current_visit->step === 'verified' || ! empty( $current_visit->verified_at ) ) {
    // Chốt chống lặp: vừa đẩy đi mà vẫn rơi lại vào đây thì thôi, về trang chủ.
    $guard = (int) ( $_SESSION['sitetop_reissue_guard'] ?? 0 );
    if ( $guard && ( time() - $guard ) < 10 ) {
        unset( $_SESSION['sitetop_reissue_guard'], $_SESSION['sitetop_session_id'] );
        wp_redirect( home_url() );
        exit;
    }
    $_SESSION['sitetop_reissue_guard'] = time();
    unset( $_SESSION['sitetop_session_id'], $_SESSION['sitetop_campaign'] );
    wp_redirect( home_url( '/' . ( $shortlink->alias ?: $shortlink->code ) ) );
    exit;
}
unset( $_SESSION['sitetop_reissue_guard'] );

// Lấy campaign từ visit (KHÔNG phải từ session) - JOIN với order để check status
$orders_table = $wpdb->prefix . 'sitetop_customer_orders';
$campaign = $wpdb->get_row($wpdb->prepare(
    "SELECT kc.*, co.status as order_status 
     FROM $campaigns_table kc
     LEFT JOIN $orders_table co ON co.id = kc.order_id
     WHERE kc.id = %d",
    $current_visit->campaign_id
));

// Nếu campaign không tồn tại, không active, hoặc order không active → Tự động tìm campaign mới
$need_new_campaign = false;
if (!$campaign) {
    $need_new_campaign = true;
} elseif ($campaign->status !== 'active') {
    $need_new_campaign = true;
} elseif ($campaign->order_status && $campaign->order_status !== 'active') {
    $need_new_campaign = true;
}

if ($need_new_campaign) {
    // Tìm campaign active khác (cả campaign và order đều active)
    $new_campaign = $wpdb->get_row($wpdb->prepare(
        "SELECT kc.* FROM $campaigns_table kc
         INNER JOIN $orders_table co ON co.id = kc.order_id
         WHERE kc.status = 'active'
         AND co.status = 'active'
         AND kc.id != %d 
         ORDER BY RAND() LIMIT 1",
        $current_visit->campaign_id
    ));
    
    if ($new_campaign) {
        // Cập nhật visit với campaign mới
        $wpdb->update(
            $visits_table,
            array('campaign_id' => $new_campaign->id),
            array('session_id' => $session_id)
        );
        $campaign = $new_campaign;
    } else {
        // Không có campaign khả dụng → redirect thẳng tới original_url
        // (tránh tạo "Trang chủ" referer giả khi visitor click shortlink)
        $fallback = ! empty( $shortlink->original_url ) ? $shortlink->original_url : home_url();
        wp_redirect( $fallback );
        exit;
    }
}

// Cập nhật session với campaign mới nhất
$_SESSION['sitetop_campaign'] = $campaign;

// Logic tìm campaign mới đã được xử lý ở trên (line 78-115)
// Không cần check lại ở đây

$site_name = get_option('sitetop_site_name', get_bloginfo('name'));
$site_short = get_option('sitetop_site_short', 'LẤY MÃ');
$site_logo = get_option('sitetop_site_logo', '');

$widget_color = get_option('sitetop_widget_color', '#1E5EFF');
$widget_text_color = get_option('sitetop_widget_text_color', '#ffffff');
$widget_icon = get_option('sitetop_widget_icon', '');
$widget_btn_text = get_option('sitetop_widget_button_text', 'LẤY MÃ');

// ── Camp ĐẨY TỪ SITE NGUỒN qua cầu nối (plugin ttp-lentop-bridge) ─────────────────────────────────
// Plugin đã lưu style nút THẬT của nguồn theo campaign lúc nhận job (ttplb_widget_style[cid]). Lấy ra
// để bước "tìm nút" vẽ ĐÚNG nút của nguồn (nút tròn trong footer như trên trang đích). Camp nội
// bộ / không có style / plugin vắng → null → GIỮ NGUYÊN giao diện sitetop cũ (fallback an toàn).
$fed_widget = function_exists('ttplb_current_widget_style') ? ttplb_current_widget_style() : null;
// FALLBACK không phụ thuộc version plugin (bài học 13/07/2026 — server sitetop chạy plugin CŨ chưa có
// getter/storage widget style → nút nguồn không hiện dù theme đã port): camp cầu nối LUÔN nhận diện được
// bằng tiền tố tiêu đề "[host#ref]" plugin gắn lúc tạo job — marker bền nhất (BRIDGE-LESSONS §11, cùng
// regex shortlink-verification.php:22). Style: đọc thẳng option ttplb_widget_style nếu plugin đời mới đã
// lưu; chưa có → mảng default rỗng = hiện theo MẶC ĐỊNH của nguồn. Pad đủ 4 khoá để mảng luôn non-empty
// (mảng rỗng là falsy → if($fed_widget) bên dưới sẽ rơi nhầm về UI cũ).
if (!is_array($fed_widget) && !empty($campaign->id)
    && preg_match('/^\[[^#\]]+#\d+\]/', (string)($campaign->title ?? ''))) {
    $ttplb_all  = get_option('ttplb_widget_style', array());
    $cid        = (int) $campaign->id;
    $fed_widget = (is_array($ttplb_all) && isset($ttplb_all[$cid]) && is_array($ttplb_all[$cid])) ? $ttplb_all[$cid] : array();
    $fed_widget += array('text' => '', 'color' => '', 'tcolor' => '', 'icon' => '');
}
if (is_array($fed_widget)) {
    // Camp cầu nối → hiển thị theo style + MẶC ĐỊNH của NGUỒN (hoclaixe: nút xanh #0D4F4F, chữ "LẤY MÃ",
    // icon rỗng → SVG hộp quà mặc định). Ghi ĐÈ hẳn, KHÔNG lẫn icon/màu của sitetop khi nguồn để trống.
    $widget_btn_text   = !empty($fed_widget['text'])   ? $fed_widget['text']   : 'LẤY MÃ';
    $widget_color      = !empty($fed_widget['color'])  ? $fed_widget['color']  : '#0D4F4F';
    $widget_text_color = !empty($fed_widget['tcolor']) ? $fed_widget['tcolor'] : '#ffffff';
    $widget_icon       = !empty($fed_widget['icon'])   ? $fed_widget['icon']   : '';
} else {
    $fed_widget = null;
}

// Bước "tìm nút LẤY MÃ" — dùng chung cho cả 3 loại traffic (keyword/direct/social)
// VÀ mọi camp (nội bộ lẫn cầu nối).
// Trước đây vẽ nguyên khung trình duyệt giả cao 184px kèm dải footer. User chỉ cần
// biết ĐÚNG HAI thứ: cuộn xuống cuối trang, và cái nút trông ra sao. Rút còn một
// dòng kèm chính cái nút đó — vẫn lấy màu và icon thật của widget nên khớp tuyệt
// đối với nút trên trang đích.
ob_start(); ?>
<?php
/* Ảnh cho nút mẫu: ưu tiên icon widget đang cài (camp cầu nối thì là icon của
   SITE NGUỒN — phải giữ, vì nút thật ở trang đích là của họ). Không có thì lùi
   về LOGO WEB thay cho icon vẽ tay chung chung, để user luôn thấy một cái nút
   thật sự trông giống nút phải bấm. */
$fed_ic_src = $widget_icon;
if ( ! $fed_ic_src && function_exists('sitetop_logo_url') ) {
    $fed_ic_src = sitetop_logo_url('sitetop-logo.png');
}
?>
<p class="fed-line">Kéo xuống <strong>cuối bài viết</strong>, click vào nút<span class="fed-ic fed-ic-logo"><img src="<?php echo esc_url($fed_ic_src); ?>" alt=""></span></p>
<?php
$sitetop_step_intro = ob_get_clean();

// sitetop_them_scheme: camp Direct có thể lưu URL khai gọn "tm68.top" — parse_url thẳng sẽ ra rỗng.
$target_domain = parse_url(sitetop_them_scheme($campaign->target_url ?? ''), PHP_URL_HOST) ?? '';
$target_domain_short = preg_replace('/^www\./', '', $target_domain);

// Hiển thị domain đầy đủ trong ảnh mô tả (không che bằng dấu *)
$target_domain_masked = $target_domain_short;

// Lấy countdown từ SETTING (thời gian đếm ngược widget, thường 15-30s)
$countdown_seconds = intval(get_option('sitetop_widget_default_countdown', 30));
if ($countdown_seconds < 10) $countdown_seconds = 30;
if ($countdown_seconds > 60) $countdown_seconds = 30;

// Lấy traffic_type (1step, 2step, nocode)
$traffic_type = $campaign->traffic_type ?? '1step';
$is_2step = ($traffic_type === '2step');
$is_nocode = ($traffic_type === 'nocode');

// Lấy fixed_code và screenshot (từ campaign hoặc order)
$fixed_code = $campaign->fixed_code ?? '';
$nocode_screenshot_url = $campaign->nocode_screenshot_url ?? '';
$screenshot_desktop = $campaign->screenshot_desktop_url ?? '';
$screenshot_mobile = $campaign->screenshot_mobile_url ?? '';

// Lấy thêm từ order nếu thiếu data
$order_data = null;

/* Độ dài từ khoá — chỉ còn để chẩn đoán. Luật ngầm cũ "từ khoá ≤ 11 ký tự tự bắt gõ tay" đã BỎ
   (chủ site 06/10/2026: "tắt nút rồi vẫn báo gõ tay" — "kèo bóng đá" đúng 11 ký tự nên dính). */
$sitetop_kw_raw = (string) ( $campaign->keyword ?? '' );
/* Đếm theo KÝ TỰ, không phải byte. "cửa cuốn" là 8 ký tự nhưng 12 byte — đếm byte là
   từ khoá tiếng Việt ngắn lại lọt sang nhánh cho copy, hỏng đúng luật này. Nêu rõ UTF-8
   thay vì tin vào encoding mặc định của PHP; không có mbstring thì đếm bằng regex /u,
   cũng chính xác theo ký tự (đừng rơi về strlen — nó đếm byte). */
$sitetop_kw_len = function_exists( 'mb_strlen' )
    ? mb_strlen( $sitetop_kw_raw, 'UTF-8' )
    : preg_match_all( '/./u', $sitetop_kw_raw );
/* BẮT GÕ TAY TỪ KHOÁ — CHỈ theo nút gạt của CAMP (15/09/2026; chủ site chốt lại 06/10/2026: OFF phải
   là KHÔNG bắt). ON: mọi từ khoá của camp — dài bao nhiêu cũng vậy — bắt gõ tay + chặn copy, dùng
   NGUYÊN cơ chế .kw-nocopy bên dưới (2 chỗ hiển thị, CSS chặn bôi đen, chốt chặn copy/cut ở JS).
   OFF (mặc định, và mọi camp cũ): cho copy, không hiện "Vui lòng gõ tay".
   empty() an toàn cả khi $campaign null hay camp cũ chưa có cột — không phát cảnh báo. */
$kw_nocopy = ! empty( $campaign->kw_bat_go_tay );

// Cách 1: Lấy từ order_id trong campaign
if (!empty($campaign->order_id)) {
    $order_data = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}sitetop_customer_orders WHERE id = %d",
        $campaign->order_id
    ));
}

// Cách 2: Tìm order theo target_url nếu chưa có
if (!$order_data && !empty($campaign->target_url)) {
    $order_data = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}sitetop_customer_orders WHERE task_url = %s ORDER BY id DESC LIMIT 1",
        $campaign->target_url
    ));
}

// Cách 3: Tìm order theo keyword nếu chưa có
if (!$order_data && !empty($campaign->keyword)) {
    $order_data = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}sitetop_customer_orders WHERE keyword = %s ORDER BY id DESC LIMIT 1",
        $campaign->keyword
    ));
}

// Lấy data từ order nếu tìm thấy
if ($order_data) {
    // Screenshot kết quả Google (bước 3)
    if (empty($screenshot_desktop) && !empty($order_data->screenshot_desktop_url)) {
        $screenshot_desktop = $order_data->screenshot_desktop_url;
    }
    if (empty($screenshot_mobile) && !empty($order_data->screenshot_mobile_url)) {
        $screenshot_mobile = $order_data->screenshot_mobile_url;
    }
    
    // Screenshot vị trí mã (bước 4 - nocode)
    // Có thể nằm ở direct_screenshot_url hoặc keyword_screenshot_url tùy loại campaign
    if (empty($nocode_screenshot_url)) {
        if (!empty($order_data->direct_screenshot_url)) {
            $nocode_screenshot_url = $order_data->direct_screenshot_url;
        } elseif (!empty($order_data->keyword_screenshot_url)) {
            $nocode_screenshot_url = $order_data->keyword_screenshot_url;
        }
    }
    
    // Fixed code
    if (empty($fixed_code) && !empty($order_data->fixed_code)) {
        $fixed_code = $order_data->fixed_code;
    }
    // Cũng check keyword_fixed_code
    if (empty($fixed_code) && !empty($order_data->keyword_fixed_code)) {
        $fixed_code = $order_data->keyword_fixed_code;
    }
    // Cũng check direct_fixed_code (traffic_direct)
    if (empty($fixed_code) && !empty($order_data->direct_fixed_code)) {
        $fixed_code = $order_data->direct_fixed_code;
    }
    
    // Social data (traffic_social)
    if (!empty($order_data->social_post_url)) {
        $social_post_url = $order_data->social_post_url;
    }
    if (!empty($order_data->social_screenshot_url)) {
        $social_screenshot_url = $order_data->social_screenshot_url;
    }
    // Ảnh vị trí mã cho social nocode
    if (!empty($order_data->social_nocode_screenshot_url)) {
        $social_nocode_screenshot_url = $order_data->social_nocode_screenshot_url;
    }
    // Nếu chưa có nocode_screenshot_url, thử lấy từ social_nocode_screenshot_url
    if (empty($nocode_screenshot_url) && !empty($order_data->social_nocode_screenshot_url)) {
        $nocode_screenshot_url = $order_data->social_nocode_screenshot_url;
    }
}

// Khởi tạo biến social nếu chưa có
$social_post_url = $social_post_url ?? '';
$social_screenshot_url = $social_screenshot_url ?? '';

// Lấy campaign_type (keyword_search, traffic_direct, traffic_social)
$campaign_type = $campaign->campaign_type ?? 'keyword_search';

/* BẮT GÕ TAY URL ĐÍCH — camp Direct (chủ site chốt 21/09/2026).
   Camp Direct KHÔNG có từ khoá; thứ user phải nhập là URL đích, nên nút "Bắt gõ tay" của
   camp Direct chặn copy chính URL đó. Dùng chung cột kw_bat_go_tay với camp Search.
   PHẢI có cả hai vế: camp Search bật cờ thì chặn từ khoá (nhánh $kw_nocopy), không được
   đụng tới ô URL; camp Direct tắt cờ thì giữ nguyên nút Copy như trước nay. */
$url_nocopy = ( $campaign_type === 'traffic_direct' ) && ! empty( $campaign->kw_bat_go_tay );

/* 14/10/2026 chủ site: bật gõ tay thì KHÔNG hiện dòng chữ "Vui lòng gõ tay" dưới ô từ khoá / ô URL nữa (trước giữ
   từ 21/09). Chặn bôi đen/copy + toast khi user thật sự thử copy vẫn giữ. */

/* Ô URL đích dựng MỘT LẦN rồi echo ở cả hai nhánh Direct (nocode và thường) — hai chỗ đó
   xưa nay markup giống hệt nhau, tách ra đây để không bao giờ sửa lệch một bên.
   Bản gõ tay: URL là thẻ <span> chứ không phải <input>, vì chốt chặn copy đọc vùng chọn
   của trang (window.getSelection) mà vùng chọn BÊN TRONG <input> thì nó không thấy. */
/* Camp Direct KHÔNG còn nút Copy nào (chủ site chốt 21/09/2026) — chỉ còn địa chỉ.
   Bật nút gạt: thêm .kw-nocopy để chặn bôi đen/copy. Tắt: chữ vẫn chọn được, user tự
   bôi đen copy nếu muốn. Mốc "user đã nhận URL" (target_visited_at) nay báo bằng tín
   hiệu RỜI TRANG cho MỌI camp Direct, xem khối trackDirect() trong JS phía dưới. */
$sitetop_o_url_dich =
    '<span class="url-display' . ( $url_nocopy ? ' kw-nocopy' : '' ) . '" id="target-url-text">'
    . esc_html( $campaign->target_url ) . '</span>';

// Lấy thông tin site hiện tại
$current_domain = $_SERVER['HTTP_HOST'] ?? parse_url(home_url(), PHP_URL_HOST);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Mở khóa link - <?php echo esc_html($site_name); ?></title>
    <?php // <head> riêng không qua wp_head → chèn favicon tay (đồng bộ sitetop_print_favicon_links) ?>
    <link rel="icon" type="image/png" href="<?php echo esc_url( sitetop_logo_url( 'sitetop-icon.png' ) ); ?>">
    <link rel="apple-touch-icon" href="<?php echo esc_url( sitetop_logo_url( 'sitetop-touch-180.png' ) ); ?>">

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php /* Montserrat 800 cho tiêu đề + lưu ý (14/10/2026, chủ site gửi mẫu phông: sans hình học đậm, rộng). */ ?>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@800&display=swap" rel="stylesheet">
    <style>
        :root{--p:#F5B800;--pt:#8A5A00;--pd:#0A1633;--a:#FFD966;--bg:#F2F5FC;--txt:#1F2A44;--txtl:#5A6684;--txtm:#8A93AB;--brd:#DFE5F3;--brdl:#ECF0FA;--ok:#00A96E;--err:#E0364B;--warn:#E08700}
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:'Inter',-apple-system,sans-serif;background:var(--bg);min-height:100vh;color:var(--txt);line-height:1.6;font-size:14px}
        .container{max-width:520px;margin:0 auto;padding:0 14px}
        @media(min-width:769px){.container{max-width:680px;padding:0 24px}}
        .header{display:none}
        .logo{font-weight:800;font-size:20px;color:var(--pd)}
        .logo img{height:36px;border-radius:1px}.logo i{font-size:24px}

        /* Cảnh báo đầu trang */
        /* Quy tắc — lưới thẻ, mỗi thẻ tự mang màu theo nghĩa. Bản cũ là 1 khối chữ ngăn
           bằng <br> nên nhịp dòng lệch và mọi dòng đều đỏ như nhau. */
        /* MỘT thiết kế cho mọi bề rộng — desktop dùng đúng mẫu 1 cột của mobile, chỉ
           siết cho gọn: hàng thấp hơn, icon nhỏ hơn, bo góc nhẹ. Không còn media query
           riêng cho khối này nên sửa 1 nơi là xong. */
        /* Kiểu gọn theo mẫu 2: bỏ khung nét đứt và nền của cả khối, bỏ hộp từng dòng —
   chỉ còn icon tròn + chữ, xếp sát nhau. */

        /* Card chính */
        /* flex column CHỈ để đổi thứ tự hiển thị: mẫu đặt khung nội quy SAU tiêu đề,
   còn HTML để nội quy trước. Dùng order thay vì di chuyển thẻ, nhờ vậy không
   phải đụng vào HTML/PHP của trang nhiệm vụ. */
.main-card{background:#fff;border-radius:1px;border:1px solid var(--brd);padding:20px 18px;margin-bottom:14px;box-shadow:0 1px 2px rgba(15,32,74,.04);display:flex;flex-direction:column}.main-card>.guide-head{order:1}.main-card>*{order:3}
        /* Khối tiêu đề (14/10/2026, theo ảnh mẫu của chủ site): tiêu đề + lưu ý canh giữa, in hoa, màu vàng nút TIẾP TỤC; đồng hồ xuống dưới, canh giữa. */
        .guide-head{display:flex;flex-direction:column;align-items:center;text-align:center;gap:10px;margin-bottom:16px}
        .guide-head-l{min-width:0;width:100%}
        .guide-sub{margin:6px 0 0;font-family:'Montserrat',Inter,-apple-system,sans-serif;font-size:17px;color:var(--pd);font-weight:800;font-style:normal;text-transform:uppercase;line-height:1.35;letter-spacing:-.1px}
        @media(max-width:480px){.guide-head{gap:9px}.guide-sub{font-size:14px}}
        /* 14/10/2026 (chủ site: "bản mobi thiết kế hiện 1 dòng thôi"): dòng lưu ý LUÔN một dòng — chữ tự co theo bề rộng khung
           (đơn vị cqw của container query). 31 ≈ bề rộng câu Montserrat 800 in hoa ở cỡ 1px (đo 29,98) + ~3% dư cho máy khác.
           Trình duyệt cũ không hiểu cqw thì bỏ qua cả khối, vẫn xuống dòng như trước (không bị tràn/cắt chữ). */
        .guide-head-l{container-type:inline-size}
        @supports (width:1cqw){.guide-sub{white-space:nowrap;letter-spacing:0;font-size:min(17px,calc((100cqw - 2px) / 31))}}
        /* 14/10/2026 chiều, chủ site: phông theo mẫu (Montserrat 800) và chữ ĐEN (xanh than đậm --pd như mẫu) thay cho vàng. */
        .main-title{display:block;font-family:'Montserrat',Inter,-apple-system,sans-serif;font-size:27px;font-weight:800;color:var(--pd);text-transform:uppercase;letter-spacing:-.3px;line-height:1.2;margin:0}
        /* 14/10/2026, chủ site: "đồng hồ chạy 10p ẩn không cần hiện" — giữ phần tử cho JS đếm (nhắc 3 phút / 1 phút bằng toast vẫn chạy), chỉ không vẽ. */
        .visit-timer{display:none!important}

        /* Ô nhập mã */
        /* 14/10/2026 chủ site: bỏ đường viền quanh khung ô mã. */
        .code-section{background:#fff;border:none;border-radius:1px;padding:20px 18px;margin-top:12px;margin-bottom:18px}
        .code-input{width:100%;padding:14px 16px;border:1.5px solid var(--brd);border-radius:1px;font-size:15px;text-align:left;letter-spacing:0;font-weight:700;font-family:inherit;background:#fff;color:var(--pd);margin-bottom:12px;transition:all .2s}
        .code-input:focus{outline:none;border-color:var(--p);box-shadow:0 0 0 3px rgba(245,184,0,.14)}
        .code-input::placeholder{color:var(--txtm);font-size:13px;font-weight:600;letter-spacing:.22em}
        /* Ô mã canh giữa, thu hẹp lại — mã chỉ vài ký tự, ô kéo hết chiều ngang
           nhìn trống trải và không rõ phải gõ vào đâu. */
        /* 14/10/2026 (ảnh mẫu chủ site): ô mã rộng hết khung, bo 16px, viền 2px xám xanh, nền xanh xám nhạt, chữ canh trái;
           nút "Nhập mã xác nhận" bo góc, canh giữa, rộng vừa chữ (vẫn vàng thương hiệu). */
        /* 14/10 tối, chủ site: "chỉ cần kích thước bằng mẫu nút xác nhận" → ô mã và nút CÙNG một bề rộng (320px, 400px PC), canh giữa. */
        .code-section .code-input{display:block;width:100%;max-width:320px;margin:0 auto 18px;text-align:left;letter-spacing:0;background:#EEF2F8;border:2px solid #8C96A8;border-radius:16px;padding:16px 20px;font-size:18px;font-weight:600;color:var(--pd)}
        .code-section .code-input::placeholder{font-size:18px;font-weight:500;letter-spacing:0;color:#6B7280}
        .code-section .code-input:focus{border-color:var(--p);background:#fff;box-shadow:0 0 0 3px rgba(245,184,0,.18)}
        /* Nút chính chiếm trọn chiều ngang — việc chính của khung này. Màu vàng
           giữ nguyên như cũ, chỉ đổi bố cục. */
        .btn-row{display:flex;justify-content:center}
        #btn-unlock{width:100%;max-width:320px;min-width:0;padding:15px 34px;border-radius:12px;font-size:16px;letter-spacing:0;gap:10px}
        #btn-unlock svg{width:20px;height:20px;flex:none}
        /* 14/10/2026 chủ site: bỏ đường kẻ ngang dưới nút xác nhận; giữ khoảng cách bằng margin của .code-note. */
        .code-section .code-note{margin-top:22px}
        .code-note{display:flex;gap:9px;align-items:flex-start;background:#F7F9FD;border:1px solid var(--brdl);border-radius:1px;padding:11px 13px;font-size:12.5px;line-height:1.6;color:var(--txtl)}
        .code-note i{font-style:normal;flex:none;line-height:1.5}
        .code-note b{color:var(--txt);font-weight:700}
        /* Nút đổi để nhỏ và canh giữa: đây là lối thoát khi kẹt, không phải việc chính. */
        .code-alt{display:flex;justify-content:center;margin-top:13px}
        /* 14/10/2026 (ảnh mẫu chủ site, "thay đổi mẫu nền vàng"): nút Đổi từ khoá / chiến dịch nền vàng như nút chính, bo góc, icon làm mới. */
        .code-alt .btn{width:auto;min-width:260px;background:linear-gradient(135deg,#F5B800,#FFCF3D);border:none;color:var(--pd);border-radius:12px;box-shadow:0 10px 22px -12px rgba(245,184,0,.95);font-size:15px;padding:14px 30px;letter-spacing:0;gap:9px}
        .code-alt .btn:hover{transform:translateY(-1px);filter:brightness(1.03)}

                .btn{padding:13px 16px;border:none;border-radius:1px;font-size:13px;font-weight:700;cursor:pointer;transition:transform .18s,box-shadow .18s,opacity .18s;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:7px}
        .btn-primary{background:linear-gradient(135deg,#F5B800,#FFCF3D);color:var(--pd);box-shadow:0 10px 22px -12px rgba(245,184,0,.95)}
        .btn-primary:hover:not(:disabled){transform:translateY(-1px)}
        .btn-secondary{background:#FFF7E0;color:var(--pt);border:1px solid #FFE3A3}
        .btn-secondary:hover{background:#DCE8FF}
        .btn:disabled{opacity:.45;cursor:not-allowed;transform:none;box-shadow:none}

        /* Các bước */
        .steps{display:flex;flex-direction:column;gap:14px}
        /* Liền khối theo mẫu: bỏ nền/viền/đệm của từng bước, nhãn 'Bước N:' chạy INLINE
   cùng dòng với nội dung để chữ xuống dòng bám sát lề trái — giống ảnh mẫu. */
.step{display:block;padding:0;background:transparent;border:none;border-radius:0}
        /* 14/10/2026 chủ site: chạm/di chuột vào bước không đổi màu nền nữa (bỏ .step:hover nền xanh nhạt). */
        .step-num{display:inline;width:auto;height:auto;background:none;border-radius:0;color:#202124;font-weight:800;font-size:15px;line-height:1.7}.step-num::before{content:'Bước '}.step-num::after{content:':\00a0'}
        .step-content{display:inline;padding-top:0;min-width:0}.step-content>p:first-child{display:inline}
        .step-content p{font-size:15px;color:#5F6368;font-weight:400;line-height:1.7;margin:0}
        /* SỬA LỆCH ẢNH: bố cục CŨ có .step{padding:14px} + ô số 26px + gap 12px nên nội dung bị thụt vào ~38-46px; các khối ảnh được gắn margin-left ÂM (-38/-46px) để kéo ngược ra cho thẳng mép thẻ. Bố cục liền khối đã bỏ hết phần thụt đó, nên mấy lề âm này kéo ảnh LÒI RA NGOÀI thẻ — lệch trên cả desktop lẫn mobile.
           Vô hiệu hoá tại một chỗ duy nhất thay vì sửa 9 nơi (7 inline style + 2 khai báo CSS), nhờ vậy không phải chạm vào HTML/PHP. Cần !important vì 7 chỗ là inline style. */
        .step-content .screenshot-img,.step-content .nocode-screenshot,.step-content .screenshot-section,.step-content .nocode-hint,.step-content .widget-section{margin-left:0!important;margin-right:0!important}
        /* Ảnh chụp không được vượt quá bề ngang cột nội dung. */
        .step-content .screenshot-img,.step-content .nocode-screenshot,.step-content .screenshot-section{max-width:100%;box-sizing:border-box}
        /* KHÔNG đặt display ở đây. Bản trước tôi để display:block và nó ĐÈ quy tắc
   .screenshot-img img{display:none} (độ ưu tiên 0,2,1 > 0,1,1) — hậu quả là ảnh
   desktop và mobile HIỆN CÙNG LÚC, thay vì JS autoSelectScreenshot() chọn đúng một
   cái theo bề ngang màn hình bằng class .active. Ở đây chỉ giới hạn bề ngang. */
        .step-content .screenshot-img img,.step-content .nocode-screenshot img,.step-content .screenshot-section img{max-width:100%;height:auto}
        .step-content p strong,.step-content p b{font-weight:700}
        /* chi doi mau the in dam "tran"; the co class (vd .serp-pg do) giu mau rieng */
        .step-content p strong:not([class]),.step-content p b:not([class]){color:var(--pd)}
        .step-content a{color:var(--pt);font-weight:700;text-decoration:none;border-bottom:1px solid #FFCF4D}
        .step-content a:hover{border-bottom-color:var(--p)}
        /* 14/10/2026 (chủ site): chip Google.com — chữ "Google" 4 màu như logo, ".com" xám, bo góc 4px; không nâu/gạch chân như link thường. */
        .step-content a.g-chip{color:#5F6368;border-bottom:none}
        .g-chip .g-word b{font-weight:800}
        .g-chip .g-dom{color:#5F6368;font-weight:700}

        .target-link-btn{display:inline-flex;align-items:center;gap:7px;padding:11px 18px;background:linear-gradient(135deg,#F5B800,#FFCF3D);color:var(--pd)!important;border-radius:1px;font-weight:700;font-size:13px;text-decoration:none!important;border:none!important;margin-top:9px;box-shadow:0 10px 22px -13px rgba(245,184,0,.95);transition:transform .18s}
        .target-link-btn:hover{transform:translateY(-1px)}
        .target-link-btn i{font-size:14px}

        .url-copy-box{display:flex;gap:7px;margin-top:9px;align-items:stretch}
        .url-display{flex:1;padding:11px 13px;border:1px solid var(--brd);border-radius:1px;font-size:12px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;background:#fff;color:var(--txt);outline:none;min-width:0}
        .url-display:focus{border-color:var(--p);box-shadow:0 0 0 3px rgba(245,184,0,.12)}
        /* Bản "bắt gõ tay": user phải ĐỌC RỒI GÕ LẠI nên KHÔNG được cắt bớt bằng ba chấm như
           ô <input> — cho xuống dòng và phóng to. Chủ site chốt 21/09/2026: bản điện thoại
           phải to rõ hơn nữa vì gõ tay trên điện thoại là chính. */
        span.url-display{display:block;white-space:normal;word-break:break-all}
        /* Cỡ chữ khai Ở MỘT CHỖ DUY NHẤT: .url-copy-box.omni .url-display phía dưới (và bản
           điện thoại trong media query) — bật hay tắt nút gạt đều to bằng nhau, chủ site chốt
           21/09/2026. Ở đây chỉ lo phần riêng của bản chữ: đậm, xuống dòng, khoảng cách.
           ĐỪNG khai font-size ở "span.url-display" trần: quy tắc .url-copy-box.omni .url-display
           nặng 3 class sẽ thắng, sửa xong nhìn màn hình không đổi một ly (đã mắc thật). */
        span.url-display.kw-nocopy{user-select:none;-webkit-user-select:none;cursor:not-allowed}

        .nocode-hint{display:flex;align-items:flex-start;gap:9px;background:#FFF7E0;border:1px solid #FFE3A3;border-radius:1px;padding:11px 13px;margin-top:10px;margin-left:-38px}
        .nocode-hint i{color:var(--pt);font-size:16px;margin-top:1px}
        .nocode-hint span{font-size:12px;color:#1743B8;line-height:1.55}
        .nocode-screenshot img{max-width:100%;border-radius:1px;border:1px solid var(--brd)}
        @media(max-width:480px){.url-copy-box{flex-direction:column}.url-display{font-size:11px}}
        /* Ô URL của camp DIRECT (14/10/2026 theo ảnh mẫu chủ site, cùng kiểu với ô từ khoá .g-mock-box): viên thuốc trắng
           dài hết khung, logo G trái, mic + ống kính phải, chữ URL thường cỡ 20px (16 điện thoại, 28 PC). Chỉ đổi lớp vỏ,
           chốt gõ tay / chặn copy giữ nguyên. */
        .url-copy-box.omni{align-items:center;gap:14px;background:#fff;border:1px solid #DFE1E5;border-radius:999px;padding:12px 18px;box-shadow:0 1px 6px rgba(32,33,36,.14)}
        .url-copy-box.omni .omni-g{flex-shrink:0;width:28px;height:28px;display:inline-flex;margin-right:0}
        .url-copy-box.omni .omni-g svg{width:100%;height:100%;display:block}
        .url-copy-box.omni .url-display{border:none;background:transparent;padding:0;font-family:inherit;font-size:20px;line-height:1.35;font-weight:500;color:#202124;border-radius:0}
        .url-copy-box.omni .url-display:focus{border-color:transparent;box-shadow:none}
        /* Màn hẹp: KHÔNG cho xuống dòng như ô thường — xuống dòng là mất luôn hình dáng
           thanh tìm kiếm, tức mất tác dụng gợi ý. Thu nhỏ để vẫn nằm gọn một hàng. */
        @media(max-width:480px){
            .url-copy-box.omni{flex-direction:row;gap:10px;padding:10px 14px}
            .url-copy-box.omni .omni-g{width:22px;height:22px;margin-right:0}
            .url-copy-box.omni .url-display{font-size:16px;padding:0}
            /* Điện thoại: cỡ chữ 18px do quy tắc chung phía trên lo cho CẢ hai bản. */
            .url-copy-box.omni{padding:9px 12px}
            .url-copy-box.omni .omni-g{width:21px;height:21px;margin-right:10px}
        }

        /* Từ khoá là thứ QUAN TRỌNG NHẤT trên trang — user phải gõ đúng nó vào Google.
           Chip TÔ ĐẶC màu thương hiệu để nổi hẳn khỏi nền chữ, khác với chip Google.com
           (nền trắng) ở bước trên: trắng = nơi cần tới, xanh đặc = thứ cần gõ. */
        /* Cùng cỡ với .g-chip ở bước trên (gap/padding/bo góc/viền/bóng) để 2 bước nhìn
           đồng bộ. Chỉ khác viền xanh nhạt + icon kính lúp để phân biệt. */
        /* Kính lúp giữ màu thương hiệu để chip trắng vẫn có điểm nhấn và đọc ra "đi tìm". */
        /* Cả dòng thành flex: nhãn "Nhập tay" bám sát chip, xuống dòng thì xuống cùng
           nhau chứ không rơi lẻ loi xuống lề trái như khi để inline. */
        .kw-line{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
        /* Vị trí trang kết quả: LUÔN hiện, kể cả Trang 1. Ẩn ở trang 1 thì admin đặt xong
           không thấy gì, tưởng tính năng hỏng; và với user, biết chắc "nằm ở Trang 1" cũng
           là thông tin có ích — khỏi lật sang trang 2 tìm vô ích. */
        .serp-pg{color:#E0364B;font-weight:800;white-space:nowrap}
        .kw-lbl{flex:none}
        /* Mobile: nhan + chip tu khoa nam CHUNG MOT HANG. Truoc day flex-wrap day chip
           xuong dong rieng, doc thanh 2 muc roi rac. Chip co lai (min-width:0) va tu khoa
           dai thi xuong dong BEN TRONG chip — khong cat bot chu, vi user phai doc va go
           lai nguyen van tu khoa do. */
        @media(max-width:480px){
            .kw-line{flex-wrap:nowrap;align-items:flex-start;gap:7px}
            .kw-lbl{font-size:12.5px;padding-top:5px}
        }
        /* Mô phỏng trang Google — chỉ dẫn bằng hình cho bước tìm từ khoá. */
        /* Khối mô phỏng giờ là NƠI DUY NHẤT hiện từ khoá (chip riêng đã gỡ). Phần khung —
           logo, kính lúp, con trỏ — vẫn chặn bôi đen để user không quét nhầm rồi dán cả
           mớ rác vào Google. Riêng ô gõ mở cho bôi đen, TRỪ khi từ khoá ngắn: quy tắc
           "≤11 ký tự phải nhập tay" nằm ở .kw-nocopy, có thêm chốt chặn sự kiện copy ở JS
           vì user-select:none một mình không cản được Ctrl+A. */
        .g-mock{margin-top:9px;padding:0;background:transparent;border:none;text-align:center}
            user-select:none;-webkit-user-select:none;-ms-user-select:none}
        .g-mock-g,.g-mock-r{pointer-events:none}
        .g-mock-typed:not(.kw-nocopy){-webkit-user-select:text;user-select:text;cursor:text}
        .g-mock-typed.kw-nocopy{user-select:none;-webkit-user-select:none;cursor:not-allowed}
        /* Thanh tìm kiếm Google (14/10/2026 theo ảnh mẫu): một viên thuốc dài hết khung, logo G trái, mic + ống kính phải, chữ từ khoá
           NHỎ hơn trước (chủ site: "giảm nhỏ text từ khoá"). Bo tròn tối đa cố ý giống google.com để user nhận ra ngay. */
        .g-mock-box{display:flex;align-items:center;gap:14px;max-width:none;margin:0;padding:12px 18px;border:1px solid #DFE1E5;border-radius:999px;background:#fff;box-shadow:0 1px 6px rgba(32,33,36,.14);text-align:left}
        .g-mock-g{width:28px;height:28px;flex:none}
        .g-mock-typed{flex:1;min-width:0;font-size:20px;line-height:1.35;color:#202124;font-weight:500;white-space:normal;word-break:break-word;text-align:left}
        .g-mock-r{display:flex;align-items:center;gap:14px;flex:none;margin-left:auto}
        .g-mock-r svg{width:24px;height:24px;display:block}
        @media(max-width:480px){.g-mock-box{gap:10px;padding:10px 14px}.g-mock-g{width:22px;height:22px}.g-mock-typed{font-size:16px}.g-mock-r{gap:10px}.g-mock-r svg{width:20px;height:20px}}
        /* Chip + nhãn "Nhập tay" là MỘT cụm: màn hẹp thì cả cụm cùng xuống dòng,
           không để nhãn rơi lẻ xuống lề trái tách khỏi chip. */
        /* Từ khoá đủ dài: BẮT BUỘC khai báo rõ cho iOS/Android. user-select mặc định là
           'auto', trên iOS Safari giá trị này không đảm bảo dí-giữ ra được tay cầm chọn
           chữ + menu Copy — phải ghi thẳng 'text' và mở lại touch-callout. Desktop không
           đổi gì vì 'auto' vốn đã cho bôi đen. */
        /* Icon không phải chữ — cho nó ra ngoài vùng chọn để dí-giữ trúng chữ dễ hơn,
           và copy ra không dính khoảng trắng thừa. */

        /* Chip "Google.com" ở bước 1 — chữ đen + logo G nhiều màu. */
        .g-chip{display:inline-flex;align-items:center;gap:6px;vertical-align:-3px;background:#fff;
                color:var(--pd);font-weight:800;padding:4px 11px 4px 9px;border:1px solid var(--brd);
                border-radius:4px;box-shadow:0 1px 2px rgba(15,32,74,.06);white-space:nowrap}
        .g-chip svg{width:15px;height:15px;flex-shrink:0}
        /* Chip Google.com giờ BẤM ĐƯỢC, mở tab mới. Trang nhiệm vụ phải ở lại tab cũ vì
           user còn quay về nhập mã — target=_blank lo việc đó; rel=noopener chặn trang mở
           ra thao túng ngược tab nhiệm vụ. */
        a.g-chip{text-decoration:none;cursor:pointer;transition:all .18s}
        a.g-chip:hover{border-color:var(--p);box-shadow:0 2px 8px rgba(245,184,0,.22);transform:translateY(-1px)}
        a.g-chip:focus-visible{outline:2px solid var(--p);outline-offset:2px}
        .g-chip-out{width:12px!important;height:12px!important;color:var(--txtm);margin-left:1px}
        /* Lớp che URL trên ảnh chụp — giữ nguyên toạ độ, chỉ đổi bo góc */
        .screenshot-img{margin-top:10px;border-radius:1px;overflow:hidden;border:1px solid var(--brd);position:relative}
        .screenshot-img img{width:100%;display:none}
        .screenshot-img img.active{display:block}
        .screenshot-img .url-mask{position:absolute;top:8px;left:52px;right:0;height:30px;background:#fff;z-index:2;pointer-events:none;display:flex;align-items:center;padding:1px 10px}
        @media(max-width:768px){.screenshot-img .url-mask{top:14px;height:48px;left:64px;padding:4px 10px}}
        .screenshot-img .url-mask .mask-text{display:flex;font-family:Arial,sans-serif;line-height:1.3}
        .screenshot-img .url-mask .mask-url{font-size:11px;color:#4d5156}
        .screenshot-img .mobile-badge{position:absolute;top:6px;right:8px;background:var(--err);color:#fff;font-size:11px;font-weight:700;padding:3px 10px;border-radius:1px;z-index:3;pointer-events:none}

        .widget-section{text-align:center;padding:15px;background:#FFF7E0;border-radius:1px;margin-top:10px;margin-left:-38px;border:1px solid #FFE3A3}
        .widget-label{font-size:13px;color:var(--txtl);margin-bottom:10px;font-weight:600}
        .widget-btn-preview{display:inline-flex;align-items:center;gap:8px;padding:12px 24px;background:<?php echo esc_attr($widget_color); ?>;color:<?php echo esc_attr($widget_text_color); ?>;border-radius:1px;font-weight:700;font-size:14px;box-shadow:0 6px 16px -6px rgba(15,32,74,.4)}
        .widget-btn-preview img{width:20px;height:20px}
        .widget-btn-preview.widget-btn-small{padding:6px 14px;font-size:12px;border-radius:1px}
        .widget-btn-preview.widget-btn-small img{width:16px;height:16px}.widget-btn-preview.widget-btn-small i{font-size:12px}
        /* Minh hoạ nút LẤY MÃ của camp cầu nối (nút tròn trong footer, bê từ trang nhiệm vụ nguồn) */
        .fed-screen{position:relative;margin:12px 0 6px;height:184px;border:1px solid var(--brd);border-radius:1px;background:#fff;overflow:hidden;box-shadow:0 8px 22px -14px rgba(15,32,74,.5)}
        .fed-foot{position:absolute;left:0;right:0;bottom:0;height:70px;background:#0F172A;color:rgba(255,255,255,.42);font-size:9.5px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;display:flex;align-items:flex-start;justify-content:flex-start;padding:7px 0 0 13px}
        .fed-scr-bar{height:28px;background:#F5F8FE;border-bottom:1px solid var(--brdl);display:flex;align-items:center;gap:5px;padding:0 11px}
        .fed-scr-bar i{width:8px;height:8px;border-radius:50%;background:#CBD8EE}
        .fed-scr-url{margin-left:8px;flex:1;height:16px;border-radius:1px;background:#fff;border:1px solid var(--brd);display:flex;align-items:center;padding:0 9px;font-size:9.5px;color:var(--txtm);font-weight:600;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
        .fed-scr-lines{padding:14px 15px}
        .fed-scr-lines b{display:block;height:12px;width:44%;border-radius:1px;background:#D7E2F7;margin:0 0 12px}
        .fed-scr-lines span{display:block;height:8px;border-radius:1px;background:#EDF1F9;margin:0 0 9px}
        .fed-scr-lines span:nth-child(2){width:92%}.fed-scr-lines span:nth-child(3){width:74%}.fed-scr-lines span:nth-child(4){width:58%}
        /* vòng nhấn quanh nút cho user biết nhìn vào đâu */
        .fed-ring{position:absolute;left:50%;bottom:6px;width:52px;height:52px;transform:translateX(-50%);border-radius:50%;border:2px solid rgba(255,255,255,.55);animation:fedPulse 1.8s ease-out infinite;pointer-events:none;z-index:1}
        @keyframes fedPulse{0%{transform:translateX(-50%) scale(1);opacity:.75}70%{transform:translateX(-50%) scale(1.45);opacity:0}100%{opacity:0}}
        @media(prefers-reduced-motion:reduce){.fed-ring{animation:none;opacity:.5}}
        .fed-badge{position:absolute;left:50%;bottom:9px;top:auto;right:auto;transform:translateX(-50%);z-index:2;display:inline-flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;width:60px;height:60px;border-radius:50%;font-size:10px;font-weight:800;letter-spacing:.4px;line-height:1;box-shadow:0 4px 14px rgba(0,0,0,.3);overflow:hidden;text-align:center}
        .fed-badge svg,.fed-badge img{width:22px;height:22px;display:block}
        .fed-badge.fed-logo img{width:100%;height:100%;object-fit:cover;border-radius:50%} /* logo phủ kín nút (camp nội bộ, đồng bộ widget.js) */
        .fed-badge-t{margin-top:1px}
        .fed-badge-hint{position:absolute;left:50%;bottom:82px;top:auto;right:auto;transform:translateX(-50%);font-size:12px;font-weight:700;color:#0f7a3c;text-align:center;line-height:1.35;white-space:nowrap}
        .fed-badge-hint strong{font-size:15px}
        /* Nút mẫu nằm ngay trong câu chữ — lấy đúng màu và icon widget thật để user
           đối chiếu được với nút trên trang đích, khỏi cần vẽ cả khung trình duyệt. */
        /* KHÔNG dùng flex ở thẻ p: .step-content>p:first-child đã đặt display:inline để
           câu chữ nối tiếp số bước, mà flex sẽ tách <strong> thành ô riêng và chèn
           khoảng trắng sai ngay trước dấu phẩy. Nút mẫu đi theo dòng chữ như một ký tự. */
        /* 14/10/2026 (chủ site): icon nút mẫu 34 → 50px, bằng nút thật trên web khách. */
        .fed-ic{width:50px;height:50px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;overflow:hidden;vertical-align:middle;margin:0 0 0 8px;background:#fff;box-shadow:0 0 0 4px rgba(30,94,255,.13),0 0 0 9px rgba(30,94,255,.06),0 4px 12px -6px rgba(15,30,70,.4)}
        .fed-ic svg,.fed-ic img{width:30px;height:30px;display:block}
        .fed-ic-logo img{width:100%;height:100%;object-fit:cover;border-radius:50%}

        .divider{display:flex;align-items:center;gap:12px;margin:16px 0;color:var(--txtm);font-size:12px;font-weight:600}
        .divider::before,.divider::after{content:'';flex:1;height:1px;background:var(--brd)}

        .report-section{text-align:center}
        /* 14/10/2026 (chủ site): nút báo lỗi chỉ còn icon tam giác cảnh báo đỏ; lúc đang bị khoá JS thay bằng chữ "Đợi m:ss". */
        /* Không dùng transform scale khi hover: phóng theo tỉ lệ lẻ làm icon nhoè (chủ site 14/10 "hơi mờ"). */
        .report-btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0;background:none;border:none;border-radius:0;color:var(--err);font-weight:700;font-size:12px;cursor:pointer;transition:opacity .18s}
        .report-btn svg{display:block;width:44px;height:42px}
        .report-btn:hover{opacity:.85}
        /* Lúc còn hạn: làm mờ nhưng KHÔNG dùng disabled — nút disabled nuốt luôn cú
           click nên user bấm sẽ không thấy câu nhắc nào. */
        .report-btn.bl-doi{opacity:.6;padding:9px 20px;background:#fff;border:1px solid #E5E7EB;color:#9CA3AF;cursor:not-allowed}
        .report-btn.bl-doi:hover{opacity:.6;background:#fff;border-color:#E5E7EB;color:#9CA3AF}
        .report-note{font-size:13px;color:var(--txtm);margin-top:8px}
        .report-note.bl-canh-bao{color:var(--err);font-weight:700}

        .info-section{background:#fff;border-radius:1px;padding:18px;border:1px solid var(--brd);box-shadow:0 1px 2px rgba(15,32,74,.04)}
        .info-section a{color:var(--pt);font-weight:700;text-decoration:none}
        /* "TẠI ĐÂY!" phải nằm trọn 1 dòng — trước đó bị ngắt giữa cụm thành
           "TẠI" / "ĐÂY!". Bọc cả dấu ! để nó không bị rớt xuống một mình. */
        .info-cta{white-space:nowrap}
        .info-content{text-wrap:balance}
        .info-section a:hover{text-decoration:underline}

        /* 14/10/2026 (chủ site: "hiện 1 tab bị che khuất… hãy ẩn tab đó đi"): toast ẩn từng chỉ bị đẩy lên 80px — câu dài xuống
           2–3 dòng (vd "Còn chưa đến 3 phút — hãy hoàn thành sớm.") thì phần đuôi ló ra mép trên, mất màu nền nhưng còn chữ + bóng.
           Nay khi ẩn: đẩy lên trọn chiều cao của chính nó + mờ hẳn + không nhận chuột. */
        .toast{position:fixed;top:16px;left:50%;transform:translateX(-50%) translateY(calc(-100% - 24px));opacity:0;visibility:hidden;pointer-events:none;max-width:calc(100vw - 24px);padding:11px 20px;border-radius:1px;font-weight:700;font-size:13px;display:flex;align-items:center;gap:8px;z-index:1000;transition:all .3s ease;box-shadow:0 12px 28px -10px rgba(15,32,74,.55)}
        .toast.show{transform:translateX(-50%) translateY(0);opacity:1;visibility:visible;pointer-events:auto}
        .toast-success{background:var(--ok);color:#fff}
        .toast-error{background:var(--err);color:#fff}
        .toast-warning{background:#fff!important;color:var(--pt);border:1px solid #FFE3A3}

        .loading{position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(242,245,252,.97);display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;z-index:2000;opacity:0;visibility:hidden;transition:all .3s}
        .loading.show{opacity:1;visibility:visible}
        .spinner{width:36px;height:36px;border:3px solid var(--brd);border-top-color:var(--p);border-radius:50%;animation:spin .7s linear infinite}
        .loading p{color:var(--txtl);font-weight:700;font-size:13px}
        @keyframes spin{to{transform:rotate(360deg)}}

        .footer{text-align:center;padding:18px;font-size:12px;color:var(--txtm)}
        .footer a{color:var(--pt);text-decoration:none;font-weight:700}

        .modal-overlay{position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(10,22,51,.45);display:flex;align-items:center;justify-content:center;z-index:3000;opacity:0;visibility:hidden;transition:all .2s;padding:16px}
        .modal-overlay.show{opacity:1;visibility:visible}
        .modal{background:#fff;border-radius:1px;width:100%;max-width:380px;max-height:90vh;overflow-y:auto;transform:scale(.95);transition:all .2s;box-shadow:0 24px 60px -20px rgba(10,22,51,.6)}
        .modal-overlay.show .modal{transform:scale(1)}
        .modal-header{padding:15px 17px;border-bottom:1px solid var(--brdl);display:flex;align-items:center;justify-content:space-between}
        .modal-header h3{font-size:14px;font-weight:800;color:var(--pd);display:flex;align-items:center;gap:7px}
        .modal-header h3 i{color:var(--pt)}
        .modal-close{background:none;border:none;font-size:18px;color:var(--txtm);cursor:pointer;padding:2px}
        .modal-close:hover{color:var(--err)}
        .modal-body{padding:15px 17px}
        .error-options{display:flex;flex-direction:column;gap:7px}
        /* Nhãn nhóm: chia lỗi theo CHỖ XẢY RA trong luồng (trên web đích / lúc nhập mã /
           khác). User nhận ra ca của mình nhanh hơn hẳn so với một danh sách phẳng, và
           admin đọc báo cáo cũng biết ngay phải soi khâu nào. */
        .error-group{font-size:10.5px;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:var(--txtm);margin:9px 0 1px 2px}
        .error-group:first-child{margin-top:0}
        .error-option{display:flex;align-items:center;gap:9px;padding:11px 13px;background:#FFFCF2;border:1px solid var(--brd);border-radius:1px;cursor:pointer;transition:all .18s;font-size:13px;color:var(--txtl)}
        .error-option:hover{background:#F1F6FF;border-color:#C9DAFF}
        .error-option.selected{background:#FFF7E0;border-color:var(--p);color:var(--pt);font-weight:600;box-shadow:0 0 0 3px rgba(245,184,0,.1)}
        .error-option i{font-size:14px;color:var(--txtm);width:18px;text-align:center}
        .error-option.selected i{color:var(--pt)}

        .tip-box{background:#FFF7E0;border:1px solid #FFE3A3;border-radius:1px;padding:14px;margin-bottom:14px}
        .tip-box .tip-title{display:flex;align-items:center;gap:7px;font-weight:800;color:var(--pt);margin-bottom:10px;font-size:13px}
        .tip-box .tip-title i{font-size:16px;color:var(--pt)}
        .tip-box .tip-steps{color:#1743B8;font-size:12px;line-height:1.65}
        .tip-box .tip-steps ol{margin:0;padding-left:18px}
        .tip-box .tip-steps li{margin-bottom:6px}
        .tip-box .tip-steps strong{color:var(--pd)}
        .tip-box .tip-steps code{background:#fff;padding:2px 6px;border-radius:1px;font-size:11px;color:var(--pt);border:1px solid #FFE3A3}
        .tip-actions{display:flex;gap:8px;margin-bottom:16px}
        .tip-actions .btn{flex:1;padding:9px 10px;font-size:12px;border-radius:1px;border:none;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:5px}
        .btn-back{background:#EEF2FA;color:var(--txtl)}
        .btn-back:hover{background:#E3E9F5}
        .btn-success{background:linear-gradient(135deg,#F5B800,#FFCF3D);color:var(--pd);box-shadow:0 10px 22px -13px rgba(245,184,0,.95)}
        .btn-success:hover{transform:translateY(-1px)}
        .tip-report-section{border-top:1px dashed var(--brd);padding-top:12px}
        .tip-report-note{font-size:12px;color:var(--txtm);margin-bottom:8px;text-align:center}
        .tip-report-section textarea{width:100%;padding:9px 11px;border:1px solid var(--brd);border-radius:1px;font-size:12px;resize:none;height:50px;margin-bottom:8px;font-family:inherit}
        .tip-report-section textarea:focus{outline:none;border-color:var(--p);box-shadow:0 0 0 3px rgba(245,184,0,.12)}
        .btn-report{width:100%;padding:11px;border-radius:1px;margin-top:8px}
        .other-input{margin-top:8px;display:none}
        .other-input.show{display:block}
        .other-input textarea{width:100%;padding:11px;border:1px solid var(--brd);border-radius:1px;font-size:13px;font-family:inherit;resize:none;height:60px}
        .other-input textarea:focus{outline:none;border-color:var(--p);box-shadow:0 0 0 3px rgba(245,184,0,.12)}
        .modal-hotline{display:flex;align-items:flex-start;gap:8px;padding:11px 17px;
            border-top:1px solid var(--brdl);background:#FFFCF2;font-size:12.5px;line-height:1.5;color:var(--pt)}
        .modal-hotline svg{flex:0 0 auto;margin-top:1px;color:var(--warn)}
        .modal-hotline a{color:var(--pt);font-weight:800;text-decoration:underline;text-underline-offset:2px}
        .modal-hotline a:hover{color:#6B4600}
        .modal-footer{padding:14px 17px;border-top:1px solid var(--brdl);display:flex;gap:8px}
        .modal-footer .btn{flex:1}
        /* Mobi: chữ dài nên nút mẫu luôn rơi xuống dòng mới và dạt trái, trông như bị bỏ
   quên. Cho nó thành khối riêng canh giữa để đứng cân dưới câu chữ. */
        @media(max-width:500px){.fed-ic{display:block;margin:14px auto 6px}}
        @media(max-width:500px){.code-alt .btn{min-width:0;width:100%}.code-section{padding:16px 14px}.main-title{font-size:21px}.container{padding:0 10px}}
        #report-turnstile iframe{border-radius:1px!important}
            /* HEADER trang shortlink (14/10/2026, chủ site gửi mẫu: logo trái, nút menu ☰ phải). Điện thoại: bấm ☰ mở bảng menu;
           máy tính (≥769px): menu nằm ngang, ẩn nút ☰. Link mở TAB MỚI — rời trang này trong cùng tab sẽ chạy
           beforeunload/pagehide → markVisitExpired(), user mất nhiệm vụ đang làm. */
        .uh{background:#fff;border-bottom:1px solid var(--brd);margin:0 0 16px}   /* 14/10: chủ site "nền trắng luôn" */
        .uh-in{position:relative;display:flex;align-items:center;justify-content:space-between;gap:12px;min-height:72px}
        .uh-logo{display:inline-flex;align-items:center;flex:none}
        .uh-logo img{height:38px;width:auto;display:block}
        .uh-menu{flex:none;width:52px;height:52px;padding:0;border-radius:16px;background:#fff;border:1px solid #E5E7EB;box-shadow:0 4px 14px rgba(15,23,42,.08);display:inline-flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;cursor:pointer}
        .uh-menu span{display:block;width:22px;height:2.5px;border-radius:2px;background:#3A4256;transition:transform .2s,opacity .2s}
        .uh.open .uh-menu span:nth-child(1){transform:translateY(7.5px) rotate(45deg)}
        .uh.open .uh-menu span:nth-child(2){opacity:0}
        .uh.open .uh-menu span:nth-child(3){transform:translateY(-7.5px) rotate(-45deg)}
        .uh-nav{display:none;position:absolute;top:calc(100% + 6px);left:14px;right:14px;z-index:60;flex-direction:column;gap:2px;padding:8px;background:#fff;border:1px solid #E5E7EB;border-radius:14px;box-shadow:0 18px 40px -14px rgba(15,23,42,.28)}
        .uh.open .uh-nav{display:flex}
        .uh-nav a{display:block;padding:13px 14px;border-radius:10px;font-size:15px;font-weight:700;color:var(--pd);text-decoration:none}
        .uh-nav a:hover{background:#F7F9FD}
        .uh-nav a.uh-cta{margin-top:6px;text-align:center;background:linear-gradient(135deg,#F5B800,#FFCF3D);box-shadow:0 10px 22px -12px rgba(245,184,0,.95)}
        @media(min-width:769px){
            .uh{margin-bottom:22px}
            .uh-in{min-height:80px}
            .uh-logo img{height:44px}
            .uh-menu{display:none}
            .uh-nav{display:flex;position:static;flex-direction:row;align-items:center;gap:26px;padding:0;background:none;border:0;box-shadow:none}
            .uh-nav a{padding:0;border-radius:0}
            .uh-nav a:hover{background:none;color:#B07A00}
            .uh-nav a.uh-cta{margin-top:0;padding:11px 22px;border-radius:12px}
            .uh-nav a.uh-cta:hover{color:var(--pd);filter:brightness(1.03)}
        }
        /* BẢN PC ≥1100px — PHẢI nằm SAU mọi luật gốc: cùng độ ưu tiên thì luật đến sau thắng. 14/10/2026 khối PC từng đặt
           ở đầu stylesheet nên chỉ .container và cỡ chữ chip ăn, các cỡ khác vô hiệu (đo bằng getComputedStyle); chủ site đã
           chỉnh tiếp theo cỡ đang thấy nên chỉ giữ phần thật sự có hiệu lực + yêu cầu mới.
           test-css-pc-thu-tu.php canh thứ tự này. */
        @media(min-width:1100px){
            .container{max-width:1280px;padding:0 32px}
            .g-chip{font-size:19px}
            /* chủ site 14/10: chữ các bước bản desktop +5px cho dễ đọc (15 → 20px). */
            .step-num{font-size:20px}
            .step-content p{font-size:20px}
        }
</style>
    
    <!-- Turnstile Script -->
    <?php $turnstile_site_key = get_option('sitetop_turnstile_site_key', ''); ?>
    <?php // Captcha chan nut TIEP TUC: chi bat khi admin bat cong tac VA da cam site key.
          // Mac dinh '0' nen luong cu khong doi cho toi khi admin chu dong bat.
          $sitetop_unlock_captcha = $turnstile_site_key && get_option('sitetop_unlock_captcha_enabled', '0') === '1'; ?>
    <?php if ($turnstile_site_key): ?>
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>
    <?php endif; ?>
</head>
<body>
    <div id="adblock-mode2-banner" style="display:none;position:sticky;top:0;left:0;right:0;background:linear-gradient(135deg,#dc2626,#b91c1c);color:#fff;padding:14px 16px;text-align:center;z-index:99999;font-weight:600;font-size:14px;box-shadow:0 2px 12px rgba(220,38,38,0.4);line-height:1.5">
        ⚠️ <strong>Trình chặn quảng cáo đang chặn widget lấy mã</strong>. Vui lòng <strong>tắt Adblock / Brave Shield / AdGuard</strong> trên trang đích để lấy được mã, sau đó tải lại trang.
        <button onclick="this.parentNode.style.display='none'" style="margin-left:10px;background:rgba(255,255,255,0.25);border:none;color:#fff;padding:5px 14px;border-radius:1px;cursor:pointer;font-size:12px;font-weight:600">Đã hiểu</button>
    </div>
    <?php
    /* Header trang shortlink (14/10/2026) — xem CSS .uh. Link mở tab mới (target=_blank) để trang nhiệm vụ không bị rời. */
    /* Bản logo cho NỀN SÁNG: sitetop-logo-full.png có chữ "SITE" màu trắng (dành cho nền tối) nên trên header sáng gần như mất chữ. */
    $uh_logo = function_exists( 'sitetop_logo_url' ) ? sitetop_logo_url( 'sitetop-logo-full-nen-sang.png' ) : '';
    ?>
    <header class="uh" id="uh">
        <div class="container uh-in">
            <a class="uh-logo" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener" aria-label="Trang chủ SITETOP"><img src="<?php echo esc_url( $uh_logo ); ?>" alt="SITETOP"></a>
            <nav class="uh-nav" id="uhNav" aria-label="Menu">
                <a href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener">Trang chủ</a>
                <?php if ( is_user_logged_in() ) : ?>
                <a class="uh-cta" href="<?php echo esc_url( function_exists( 'sitetop_get_dashboard_url' ) ? sitetop_get_dashboard_url() : home_url( '/user' ) ); ?>" target="_blank" rel="noopener">Dashboard</a>
                <?php else : ?>
                <a href="<?php echo esc_url( home_url( '/dang-nhap' ) ); ?>" target="_blank" rel="noopener">Đăng nhập</a>
                <a class="uh-cta" href="<?php echo esc_url( home_url( '/dang-ky' ) ); ?>" target="_blank" rel="noopener">Đăng ký kiếm tiền</a>
                <?php endif; ?>
            </nav>
            <button type="button" class="uh-menu" id="uhMenu" aria-label="Mở menu" aria-expanded="false" aria-controls="uhNav"><span></span><span></span><span></span></button>
        </div>
    </header>
    <script>
    (function(){
        var h=document.getElementById('uh'), b=document.getElementById('uhMenu'); if(!h||!b) return;
        function dong(){ h.classList.remove('open'); b.setAttribute('aria-expanded','false'); b.setAttribute('aria-label','Mở menu'); }
        b.addEventListener('click', function(e){ e.stopPropagation(); var mo=h.classList.toggle('open'); b.setAttribute('aria-expanded', mo?'true':'false'); b.setAttribute('aria-label', mo?'Đóng menu':'Mở menu'); });
        document.addEventListener('click', function(e){ if(h.classList.contains('open') && !h.contains(e.target)) dong(); });
        document.addEventListener('keydown', function(e){ if(e.key==='Escape' && h.classList.contains('open')){ dong(); b.focus(); } });
        h.querySelectorAll('.uh-nav a').forEach(function(a){ a.addEventListener('click', dong); });   // link mở tab mới → quay lại thấy menu đã đóng
    })();
    </script>
    <div class="container">
        <!-- Main Card -->
        <div class="main-card">
            <!-- Quy tắc: 2 điều cấm + 1 điều nên. Mã màu theo NGHĨA (đỏ = cấm, xanh lá = nên)
                 chứ không nhuộm đỏ cả 4 như bản cũ — dòng "nên dùng Chrome" trước đây đeo
                 huy hiệu đỏ trông như một lệnh cấm nữa. -->
            <?php /* 14/10/2026: chủ site bỏ danh sách 3 quy tắc (quảng cáo / ẩn danh / Chrome) dưới tiêu đề. */ ?>

            <!-- Title + Countdown -->
            <?php
                $vt_expiry_sec = function_exists('sitetop_get_visit_expiry_seconds') ? sitetop_get_visit_expiry_seconds() : 600;
                $vt_elapsed = max(0, strtotime(sitetop_current_time()) - strtotime($current_visit->created_at));
                $vt_remaining = max(0, $vt_expiry_sec - $vt_elapsed);
                $vt_init_display = sprintf('%d:%02d', floor($vt_remaining / 60), $vt_remaining % 60);
            ?>
            <!-- Tiêu đề + đồng hồ + dòng nhắc gom thành MỘT khối. Trước đây dòng nhắc nằm
                 riêng bên dưới, canh giữa, trông lạc lõng giữa 2 khối canh trái. -->
            <div class="guide-head">
                <div class="guide-head-l">
                    <?php /* 14/10/2026 (chủ site, theo ảnh mẫu): tiêu đề + lưu ý canh giữa, chữ in hoa, màu vàng của nút
                             TIẾP TỤC (--p); bỏ icon chìa khoá, vạch màu và đuôi loại camp. Các bước bên dưới đã nói rõ loại việc. */ ?>
                    <h1 class="main-title">HƯỚNG DẪN CÁCH LẤY MÃ</h1>
                    <p class="guide-sub">LƯU Ý: KHÔNG SỬ DỤNG VPN HOẶC 1.1.1.1 KHI VƯỢT LINK</p>
                </div>
                <?php if ($vt_remaining > 0): ?>
                <span class="visit-timer" id="visitTimer" data-remaining="<?php echo (int) $vt_remaining; ?>">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span>Còn lại</span>
                    <strong id="vcTime"><?php echo esc_html($vt_init_display); ?></strong>
                </span>
                <?php endif; ?>
            </div>

            <!-- Steps -->
            <div class="steps">
                <?php if ($is_nocode): ?>
                <!-- NOCODE: Mã cố định - chỉ cần truy cập trang và đọc ở đúng vị trí -->
                
                <?php if ($campaign_type === 'keyword_search'): ?>
                <!-- Step 1: Google (bắt buộc, không chèn link) -->
                <div class="step">
                    <div class="step-num">1</div>
                    <div class="step-content">
                        <p>Mở tab mới, truy cập <strong>Google.com</strong> <span style="color:#d63638;font-weight:600">(bắt buộc)</span></p>
                        <p style="font-size:11px;color:#6b7280;margin-top:4px">Hệ thống tự phát hiện — không cần bấm xác nhận</p>
                    </div>
                </div>

                <!-- Step 2 -->
                <div class="step">
                    <div class="step-num">2</div>
                    <div class="step-content">
                        <p class="kw-line"><span class="kw-lbl">Gõ tìm từ khoá:</span></p>

                        <?php /* Mô phỏng trang Google: user thấy TRƯỚC cái mình sắp gặp, và thấy
                                 luôn dòng gợi ý phải bấm. Từ khoá lấy từ chính camp nên không bao
                                 giờ lệch với yêu cầu ở trên. Thuần trang trí: aria-hidden để trình
                                 đọc màn hình không đọc lặp lại từ khoá đã nêu ở dòng trên. */ ?>
                        <div class="g-mock" aria-hidden="true">
                            <?php /* 14/10/2026 (ảnh mẫu chủ site): thanh tìm kiếm Google thật — logo G màu bên trái, mic + ống kính bên phải, bỏ chữ "Google" phía trên và con trỏ nháy. */ ?>
                            <div class="g-mock-box">
                                <svg class="g-mock-g" viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
                                <span class="g-mock-typed<?php echo $kw_nocopy ? ' kw-nocopy' : ''; ?>"<?php echo $kw_nocopy ? ' title="Vui lòng gõ tay"' : ''; ?>><?php echo esc_html($campaign->keyword); ?></span>
                                <span class="g-mock-r"><svg viewBox="0 0 24 24" fill="none"><path fill="#4285F4" d="M12 14.5a3 3 0 0 0 3-3V5.5a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3z"/><path stroke="#EA4335" stroke-width="2" stroke-linecap="round" d="M5.5 11.5a6.5 6.5 0 0 0 6.5 6.5"/><path stroke="#FBBC05" stroke-width="2" stroke-linecap="round" d="M18.5 11.5a6.5 6.5 0 0 1-6.5 6.5"/><path stroke="#34A853" stroke-width="2" stroke-linecap="round" d="M12 18v3.5"/></svg><svg viewBox="0 0 24 24" fill="none" stroke-width="2.2" stroke-linecap="round"><path stroke="#4285F4" d="M3 9V6a3 3 0 0 1 3-3h3"/><path stroke="#EA4335" d="M15 3h3a3 3 0 0 1 3 3v3"/><path stroke="#FBBC05" d="M3 15v3a3 3 0 0 0 3 3h3"/><path stroke="#34A853" d="M21 15v3a3 3 0 0 1-3 3h-3"/><circle cx="12" cy="12" r="3.2" fill="#4285F4"/><circle cx="18.5" cy="18.5" r="1.6" fill="#34A853"/></svg></span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Step 3 -->
                <div class="step">
                    <div class="step-num">3</div>
                    <div class="step-content">
                        <?php $serp_pg = max(1, (int) ( $campaign->serp_page ?? 1 )); ?>
                        <p>Tìm và click vào kết quả như hình dưới - Vị trí nằm ở <b class="serp-pg">Trang <?php echo $serp_pg; ?></b> của Google.</p>

                        <?php if (!empty($screenshot_desktop) || !empty($screenshot_mobile)): ?>
                        <div class="screenshot-img" style="margin-left: -38px;"><?php if(!empty($campaign->mobile_only)): ?><div class="mobile-badge">Chỉ hiện trên điện thoại</div><?php endif; ?>
                            <?php if (!empty($screenshot_desktop)): ?>
                                <img src="<?php echo esc_url($screenshot_desktop); ?>" id="screenshot-desktop-nocode">
                            <?php endif; ?>
                            <?php if (!empty($screenshot_mobile)): ?>
                                <img src="<?php echo esc_url($screenshot_mobile); ?>" id="screenshot-mobile-nocode">
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        <p style="color: #94a3b8; font-style: italic; margin-top: 8px;">Tìm kết quả từ <strong><?php echo esc_html($target_domain_masked); ?></strong> và click vào</p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Step 4: Mã cố định -->
                <div class="step">
                    <div class="step-num">4</div>
                    <div class="step-content">
                        <p>Tìm <strong>MÃ XÁC NHẬN</strong> bị che trên trang web ở vị trí như hình dưới:</p>
                        
                        <?php if (!empty($nocode_screenshot_url)): ?>
                        <div class="nocode-screenshot" style="margin: 12px 0; margin-left: -46px;">
                            <img src="<?php echo esc_url($nocode_screenshot_url); ?>" alt="Vị trí mã xác nhận" style="max-width: 100%; border-radius: 1px; border: 2px solid #e2e8f0;">
                        </div>
                        <?php else: ?>
                        <p style="color: #64748b; font-style: italic;">Tìm mã xác nhận được hiển thị trên trang web</p>
                        <?php endif; ?>
                        
                        <div class="nocode-hint">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2" style="vertical-align:-2px"><path d="M9 18h6M10 22h4M12 2v1M12 7a4 4 0 00-4 4c0 1.5.8 2.8 2 3.4V17h4v-2.6c1.2-.6 2-1.9 2-3.4a4 4 0 00-4-4z"/></svg>
                            <span>Sau khi tìm được mã, nhập vào ô phía trên và nhấn <strong>"Nhập mã xác nhận"</strong></span>
                        </div>
                    </div>
                </div>
                
                <?php elseif ($campaign_type === 'traffic_direct'): ?>
                <!-- Traffic Direct + Nocode -->
                <div class="step">
                    <div class="step-num">1</div>
                    <div class="step-content">
                        <p>Truy cập trang web:</p>
                        <div class="url-copy-box omni">
                            <span class="omni-g" aria-hidden="true"><svg viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24s.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg></span>
                            <?php echo $sitetop_o_url_dich; ?>
                            <?php /* 14/10/2026 (ảnh mẫu chủ site): mic + ống kính như thanh Google thật, dùng chung lớp .g-mock-r với ô từ khoá. */ ?>
                            <span class="g-mock-r"><svg viewBox="0 0 24 24" fill="none"><path fill="#4285F4" d="M12 14.5a3 3 0 0 0 3-3V5.5a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3z"/><path stroke="#EA4335" stroke-width="2" stroke-linecap="round" d="M5.5 11.5a6.5 6.5 0 0 0 6.5 6.5"/><path stroke="#FBBC05" stroke-width="2" stroke-linecap="round" d="M18.5 11.5a6.5 6.5 0 0 1-6.5 6.5"/><path stroke="#34A853" stroke-width="2" stroke-linecap="round" d="M12 18v3.5"/></svg><svg viewBox="0 0 24 24" fill="none" stroke-width="2.2" stroke-linecap="round"><path stroke="#4285F4" d="M3 9V6a3 3 0 0 1 3-3h3"/><path stroke="#EA4335" d="M15 3h3a3 3 0 0 1 3 3v3"/><path stroke="#FBBC05" d="M3 15v3a3 3 0 0 0 3 3h3"/><path stroke="#34A853" d="M21 15v3a3 3 0 0 1-3 3h-3"/><circle cx="12" cy="12" r="3.2" fill="#4285F4"/><circle cx="18.5" cy="18.5" r="1.6" fill="#34A853"/></svg></span>
                        </div>
                    </div>
                </div>
                
                <div class="step">
                    <div class="step-num">2</div>
                    <div class="step-content">
                        <p>Tìm <strong>MÃ XÁC NHẬN</strong> bị che trên trang web ở vị trí như hình dưới:</p>
                        
                        <?php if (!empty($nocode_screenshot_url)): ?>
                        <div class="nocode-screenshot" style="margin: 12px 0; margin-left: -46px;">
                            <img src="<?php echo esc_url($nocode_screenshot_url); ?>" alt="Vị trí mã xác nhận" style="max-width: 100%; border-radius: 1px; border: 2px solid #e2e8f0;">
                        </div>
                        <?php else: ?>
                        <p style="color: #64748b; font-style: italic;">Tìm mã xác nhận được hiển thị trên trang web</p>
                        <?php endif; ?>
                        
                        <div class="nocode-hint">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2" style="vertical-align:-2px"><path d="M9 18h6M10 22h4M12 2v1M12 7a4 4 0 00-4 4c0 1.5.8 2.8 2 3.4V17h4v-2.6c1.2-.6 2-1.9 2-3.4a4 4 0 00-4-4z"/></svg>
                            <span>Sau khi tìm được mã, nhập vào ô phía trên và nhấn <strong>"Nhập mã xác nhận"</strong></span>
                        </div>
                    </div>
                </div>
                <?php elseif ($campaign_type === 'traffic_social'): ?>
                <!-- Traffic Social + Nocode -->
                <?php 
                $social_platform = $campaign->social_platform ?? 'facebook';
                $social_icons_nocode = [
                    'facebook' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M18 2h-3a5 5 0 00-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 011-1h3z"/></svg>', 'color' => '#1877f2', 'name' => 'Facebook'],
                    'tiktok' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M9 12a4 4 0 104 4V4a5 5 0 005 5"/></svg>', 'color' => '#000000', 'name' => 'TikTok'],
                    'youtube' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M22.54 6.42a2.78 2.78 0 00-1.94-2C18.88 4 12 4 12 4s-6.88 0-8.6.46a2.78 2.78 0 00-1.94 2A29 29 0 001 11.75a29 29 0 00.46 5.33A2.78 2.78 0 003.4 19.1c1.72.46 8.6.46 8.6.46s6.88 0 8.6-.46a2.78 2.78 0 001.94-2 29 29 0 00.46-5.25 29 29 0 00-.46-5.43z"/><polygon fill="#333" points="9.75 15.02 15.5 11.75 9.75 8.48 9.75 15.02"/></svg>', 'color' => '#ff0000', 'name' => 'YouTube'],
                    'instagram' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1112.63 8 4 4 0 0116 11.37z"/><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"/></svg>', 'color' => '#e4405f', 'name' => 'Instagram'],
                    'twitter' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M23 3a10.9 10.9 0 01-3.14 1.53 4.48 4.48 0 00-7.86 3v1A10.66 10.66 0 013 4s-4 9 5 13a11.64 11.64 0 01-7 2c9 5 20 0 20-11.5a4.5 4.5 0 00-.08-.83A7.72 7.72 0 0023 3z"/></svg>', 'color' => '#1da1f2', 'name' => 'Twitter/X'],
                    'zalo' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>', 'color' => '#0068ff', 'name' => 'Zalo'],
                ];
                $social_info_nocode = $social_icons_nocode[$social_platform] ?? $social_icons_nocode['facebook'];
                $social_link_nocode = !empty($social_post_url) ? $social_post_url : $campaign->target_url;
                ?>
                
                <!-- Step 1: Mở bài viết MXH -->
                <div class="step">
                    <div class="step-num">1</div>
                    <div class="step-content">
                        <p>Truy cập bài viết trên <?php echo esc_html($social_info_nocode['name']); ?>:</p>
                        <a href="<?php echo esc_url($social_link_nocode); ?>" target="_blank" class="target-link-btn" style="background: <?php echo esc_attr($social_info_nocode['color']); ?>;" onclick="trackSocial()">
                            <?php echo $social_info_nocode['svg']; ?>
                            Mở bài viết
                        </a>
                    </div>
                </div>
                
                <!-- Step 2: Click vào link trong bài viết -->
                <div class="step">
                    <div class="step-num">2</div>
                    <div class="step-content">
                        <p>Click vào link trong bài viết để truy cập trang đích:</p>
                        <?php if (!empty($social_screenshot_url)): ?>
                        <div class="screenshot-section" style="margin-top: 12px; margin-left: -46px;">
                            <img src="<?php echo esc_url($social_screenshot_url); ?>" alt="Ảnh hướng dẫn bài viết" style="max-width: 100%; border-radius: 1px 1px 0 0; border: 2px solid #e5e7eb; border-bottom: none; display: block;">
                            <div class="link-preview-box" style="background: linear-gradient(135deg, #f0f9ff, #e0f2fe); border: 2px solid #e5e7eb; border-top: 1px dashed #94a3b8; border-radius: 0 0 1px 1px; padding: 10px 14px 10px 8px; display: flex; align-items: center; gap: 10px;">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>
                                <div style="flex: 1; overflow: hidden;">
                                    <div style="font-size: 11px; color: #64748b; margin-bottom: 2px;">Link cần click:</div>
                                    <div style="font-size: 13px; color: #1e40af; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                        <?php 
                                        $target_url_display_social = $campaign->target_url;
                                        // Hiện 3/4 URL, che 1/4
                                        $max_length_social = min(80, ceil(strlen($target_url_display_social) * 3 / 4));
                                        if (strlen($target_url_display_social) > $max_length_social) {
                                            echo esc_html(substr($target_url_display_social, 0, $max_length_social) . '...');
                                        } else {
                                            echo esc_html($target_url_display_social);
                                        }
                                        ?>
                                    </div>
                                </div>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Step 3: Tìm mã xác nhận -->
                <div class="step">
                    <div class="step-num">3</div>
                    <div class="step-content">
                        <p>Tìm <strong>MÃ XÁC NHẬN</strong> bị che trên trang web ở vị trí như hình dưới:</p>
                        
                        <?php if (!empty($nocode_screenshot_url)): ?>
                        <div class="nocode-screenshot" style="margin: 12px 0; margin-left: -46px;">
                            <img src="<?php echo esc_url($nocode_screenshot_url); ?>" alt="Vị trí mã xác nhận" style="max-width: 100%; border-radius: 1px; border: 2px solid #e2e8f0;">
                        </div>
                        <?php else: ?>
                        <p style="color: #64748b; font-style: italic;">Tìm mã xác nhận được hiển thị trên trang web</p>
                        <?php endif; ?>
                        
                        <div class="nocode-hint">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2" style="vertical-align:-2px"><path d="M9 18h6M10 22h4M12 2v1M12 7a4 4 0 00-4 4c0 1.5.8 2.8 2 3.4V17h4v-2.6c1.2-.6 2-1.9 2-3.4a4 4 0 00-4-4z"/></svg>
                            <span>Sau khi tìm được mã, nhập vào ô phía trên và nhấn <strong>"Nhập mã xác nhận"</strong></span>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                
                <?php elseif ($campaign_type === 'keyword_search'): ?>
                <!-- KEYWORD SEARCH: Tìm kiếm từ khóa trên Google -->

                <!-- Step 1 -->
                <div class="step">
                    <div class="step-num">1</div>
                    <div class="step-content">
                        <p>Truy cập <a class="g-chip" href="https://www.google.com/" target="_blank" rel="noopener"><svg viewBox="0 0 48 48" aria-hidden="true"><path fill="#4285F4" d="M45.1 24.5c0-1.6-.1-2.7-.4-4H24v7.3h12.1c-.2 1.9-1.6 4.9-4.5 6.9l-.1.3 6.6 5 .5.1c4.2-3.9 6.5-9.5 6.5-15.6"/><path fill="#34A853" d="M24 46c5.9 0 10.9-2 14.6-5.4l-6.9-5.4c-1.9 1.3-4.4 2.2-7.7 2.2-5.8 0-10.8-3.9-12.6-9.2l-.3 0-6.9 5.3-.1.3C7.7 41 15.2 46 24 46"/><path fill="#FBBC05" d="M11.4 28.2c-.5-1.4-.8-2.9-.8-4.5s.3-3.1.7-4.5v-.3l-7-5.4-.2.1C2.5 16.7 1.6 20.2 1.6 24s.9 7.3 2.5 10.4z"/><path fill="#EA4335" d="M24 9.5c4.1 0 6.9 1.8 8.5 3.3l6.2-6C34.9 3.4 29.9 1 24 1 15.2 1 7.7 6 4.1 13.3l7.2 5.6C13.2 13.4 18.2 9.5 24 9.5"/></svg><span class="g-txt"><span class="g-word"><b style="color:#4285F4">G</b><b style="color:#EA4335">o</b><b style="color:#FBBC05">o</b><b style="color:#4285F4">g</b><b style="color:#34A853">l</b><b style="color:#EA4335">e</b></span><span class="g-dom">.com</span></span><svg class="g-chip-out" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg></a></p>
                    </div>
                </div>
                
                <!-- Step 2 -->
                <div class="step">
                    <div class="step-num">2</div>
                    <div class="step-content">
                        <p class="kw-line"><span class="kw-lbl">Gõ tìm từ khoá:</span></p>

                        <?php /* Mô phỏng trang Google: user thấy TRƯỚC cái mình sắp gặp, và thấy
                                 luôn dòng gợi ý phải bấm. Từ khoá lấy từ chính camp nên không bao
                                 giờ lệch với yêu cầu ở trên. Thuần trang trí: aria-hidden để trình
                                 đọc màn hình không đọc lặp lại từ khoá đã nêu ở dòng trên. */ ?>
                        <div class="g-mock" aria-hidden="true">
                            <?php /* 14/10/2026 (ảnh mẫu chủ site): thanh tìm kiếm Google thật — logo G màu bên trái, mic + ống kính bên phải, bỏ chữ "Google" phía trên và con trỏ nháy. */ ?>
                            <div class="g-mock-box">
                                <svg class="g-mock-g" viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
                                <span class="g-mock-typed<?php echo $kw_nocopy ? ' kw-nocopy' : ''; ?>"<?php echo $kw_nocopy ? ' title="Vui lòng gõ tay"' : ''; ?>><?php echo esc_html($campaign->keyword); ?></span>
                                <span class="g-mock-r"><svg viewBox="0 0 24 24" fill="none"><path fill="#4285F4" d="M12 14.5a3 3 0 0 0 3-3V5.5a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3z"/><path stroke="#EA4335" stroke-width="2" stroke-linecap="round" d="M5.5 11.5a6.5 6.5 0 0 0 6.5 6.5"/><path stroke="#FBBC05" stroke-width="2" stroke-linecap="round" d="M18.5 11.5a6.5 6.5 0 0 1-6.5 6.5"/><path stroke="#34A853" stroke-width="2" stroke-linecap="round" d="M12 18v3.5"/></svg><svg viewBox="0 0 24 24" fill="none" stroke-width="2.2" stroke-linecap="round"><path stroke="#4285F4" d="M3 9V6a3 3 0 0 1 3-3h3"/><path stroke="#EA4335" d="M15 3h3a3 3 0 0 1 3 3v3"/><path stroke="#FBBC05" d="M3 15v3a3 3 0 0 0 3 3h3"/><path stroke="#34A853" d="M21 15v3a3 3 0 0 1-3 3h-3"/><circle cx="12" cy="12" r="3.2" fill="#4285F4"/><circle cx="18.5" cy="18.5" r="1.6" fill="#34A853"/></svg></span>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Step 3 -->
                <div class="step">
                    <div class="step-num">3</div>
                    <div class="step-content">
                        <?php $serp_pg = max(1, (int) ( $campaign->serp_page ?? 1 )); ?>
                        <p>Tìm và click vào kết quả như hình dưới - Vị trí nằm ở <b class="serp-pg">Trang <?php echo $serp_pg; ?></b> của Google.</p>
                        
                        <?php if (!empty($screenshot_desktop) || !empty($screenshot_mobile)): ?>
                        <div class="screenshot-img" style="margin-left: -38px;"><?php if(!empty($campaign->mobile_only)): ?><div class="mobile-badge">Chỉ hiện trên điện thoại</div><?php endif; ?>
                            <?php if (!empty($screenshot_desktop)): ?>
                                <img src="<?php echo esc_url($screenshot_desktop); ?>" id="screenshot-desktop">
                            <?php endif; ?>
                            <?php if (!empty($screenshot_mobile)): ?>
                                <img src="<?php echo esc_url($screenshot_mobile); ?>" id="screenshot-mobile">
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        <p style="color: #94a3b8; font-style: italic; margin-top: 8px;">Tìm kết quả từ <strong><?php echo esc_html($target_domain_masked); ?></strong> và click vào</p>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Step 4 -->
                <div class="step">
                    <div class="step-num">4</div>
                    <div class="step-content">
                        <?php echo $sitetop_step_intro; ?>

                    </div>
                </div>
                
                <?php elseif ($campaign_type === 'traffic_direct'): ?>
                <!-- TRAFFIC DIRECT: Truy cập trực tiếp URL -->
                
                <!-- Step 1 -->
                <div class="step">
                    <div class="step-num">1</div>
                    <div class="step-content">
                        <p><?php echo $url_nocopy ? 'Gõ địa chỉ sau vào trình duyệt:' : 'Truy cập địa chỉ sau:'; ?></p>
                        <div class="url-copy-box omni">
                            <span class="omni-g" aria-hidden="true"><svg viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24s.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg></span>
                            <?php echo $sitetop_o_url_dich; ?>
                            <?php /* 14/10/2026 (ảnh mẫu chủ site): mic + ống kính như thanh Google thật, dùng chung lớp .g-mock-r với ô từ khoá. */ ?>
                            <span class="g-mock-r"><svg viewBox="0 0 24 24" fill="none"><path fill="#4285F4" d="M12 14.5a3 3 0 0 0 3-3V5.5a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3z"/><path stroke="#EA4335" stroke-width="2" stroke-linecap="round" d="M5.5 11.5a6.5 6.5 0 0 0 6.5 6.5"/><path stroke="#FBBC05" stroke-width="2" stroke-linecap="round" d="M18.5 11.5a6.5 6.5 0 0 1-6.5 6.5"/><path stroke="#34A853" stroke-width="2" stroke-linecap="round" d="M12 18v3.5"/></svg><svg viewBox="0 0 24 24" fill="none" stroke-width="2.2" stroke-linecap="round"><path stroke="#4285F4" d="M3 9V6a3 3 0 0 1 3-3h3"/><path stroke="#EA4335" d="M15 3h3a3 3 0 0 1 3 3v3"/><path stroke="#FBBC05" d="M3 15v3a3 3 0 0 0 3 3h3"/><path stroke="#34A853" d="M21 15v3a3 3 0 0 1-3 3h-3"/><circle cx="12" cy="12" r="3.2" fill="#4285F4"/><circle cx="18.5" cy="18.5" r="1.6" fill="#34A853"/></svg></span>
                        </div>
                    </div>
                </div>
                
                <!-- Step 2 -->
                <div class="step">
                    <div class="step-num">2</div>
                    <div class="step-content">
                        <?php echo $sitetop_step_intro; ?>

                    </div>
                </div>
                
                <?php elseif ($campaign_type === 'traffic_social'): ?>
                <!-- TRAFFIC SOCIAL: Truy cập từ mạng xã hội -->
                <?php 
                $social_platform = $campaign->social_platform ?? 'facebook';
                $social_icons = [
                    'facebook' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M18 2h-3a5 5 0 00-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 011-1h3z"/></svg>', 'color' => '#1877f2', 'name' => 'Facebook'],
                    'tiktok' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M9 12a4 4 0 104 4V4a5 5 0 005 5"/></svg>', 'color' => '#000000', 'name' => 'TikTok'],
                    'youtube' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M22.54 6.42a2.78 2.78 0 00-1.94-2C18.88 4 12 4 12 4s-6.88 0-8.6.46a2.78 2.78 0 00-1.94 2A29 29 0 001 11.75a29 29 0 00.46 5.33A2.78 2.78 0 003.4 19.1c1.72.46 8.6.46 8.6.46s6.88 0 8.6-.46a2.78 2.78 0 001.94-2 29 29 0 00.46-5.25 29 29 0 00-.46-5.43z"/><polygon fill="#333" points="9.75 15.02 15.5 11.75 9.75 8.48 9.75 15.02"/></svg>', 'color' => '#ff0000', 'name' => 'YouTube'],
                    'instagram' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1112.63 8 4 4 0 0116 11.37z"/><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"/></svg>', 'color' => '#e4405f', 'name' => 'Instagram'],
                    'twitter' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="white"><path d="M23 3a10.9 10.9 0 01-3.14 1.53 4.48 4.48 0 00-7.86 3v1A10.66 10.66 0 013 4s-4 9 5 13a11.64 11.64 0 01-7 2c9 5 20 0 20-11.5a4.5 4.5 0 00-.08-.83A7.72 7.72 0 0023 3z"/></svg>', 'color' => '#1da1f2', 'name' => 'Twitter/X'],
                    'zalo' => ['svg' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>', 'color' => '#0068ff', 'name' => 'Zalo'],
                ];
                $social_info = $social_icons[$social_platform] ?? $social_icons['facebook'];
                
                // Link bài viết MXH (ưu tiên social_post_url, fallback về target_url nếu không có)
                $social_link = !empty($social_post_url) ? $social_post_url : $campaign->target_url;
                ?>
                
                <!-- Step 1: Mở bài viết MXH -->
                <div class="step">
                    <div class="step-num">1</div>
                    <div class="step-content">
                        <p>Truy cập bài viết trên <?php echo esc_html($social_info['name']); ?>:</p>
                        <a href="<?php echo esc_url($social_link); ?>" target="_blank" class="target-link-btn" style="background: <?php echo esc_attr($social_info['color']); ?>;" onclick="trackSocial()">
                            <?php echo $social_info['svg']; ?>
                            Mở bài viết
                        </a>
                    </div>
                </div>
                
                <!-- Step 2: Hướng dẫn click link trong bài viết + ảnh chụp -->
                <div class="step">
                    <div class="step-num">2</div>
                    <div class="step-content">
                        <p>Click vào link trong bài viết để truy cập trang đích:</p>
                        <?php if (!empty($social_screenshot_url)): ?>
                        <div class="screenshot-section" style="margin-top: 12px; margin-left: -46px;">
                            <img src="<?php echo esc_url($social_screenshot_url); ?>" alt="Ảnh hướng dẫn bài viết" style="max-width: 100%; border-radius: 1px 1px 0 0; border: 2px solid #e5e7eb; border-bottom: none; display: block;">
                            <div class="link-preview-box" style="background: linear-gradient(135deg, #f0f9ff, #e0f2fe); border: 2px solid #e5e7eb; border-top: 1px dashed #94a3b8; border-radius: 0 0 1px 1px; padding: 10px 14px 10px 8px; display: flex; align-items: center; gap: 10px;">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>
                                <div style="flex: 1; overflow: hidden;">
                                    <div style="font-size: 11px; color: #64748b; margin-bottom: 2px;">Link cần click:</div>
                                    <div style="font-size: 13px; color: #1e40af; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                        <?php 
                                        $target_url_display = $campaign->target_url;
                                        // Hiện 3/4 URL, che 1/4
                                        $max_length = min(80, ceil(strlen($target_url_display) * 3 / 4));
                                        if (strlen($target_url_display) > $max_length) {
                                            echo esc_html(substr($target_url_display, 0, $max_length) . '...');
                                        } else {
                                            echo esc_html($target_url_display);
                                        }
                                        ?>
                                    </div>
                                </div>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- Step 3: Lấy mã trên trang đích -->
                <div class="step">
                    <div class="step-num">3</div>
                    <div class="step-content">
                        <?php echo $sitetop_step_intro; ?>

                    </div>
                </div>
                
                <?php endif; ?>
            </div>

            <!-- Code Section (below steps) -->
            <div class="code-section">
                <input type="text" id="code-input" class="code-input" placeholder="Nhập mã xác nhận" maxlength="30" autocomplete="off">
                <div class="btn-row">
                    <button type="button" id="btn-unlock" class="btn btn-primary" onclick="unlockLink(event)">
                        <?php /* 14/10/2026 (ảnh mẫu chủ site): icon máy bay giấy + chữ "Nhập mã xác nhận" thay mũi tên + "TIẾP TỤC". */ ?>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4 20-7z"/></svg>
                        Nhập mã xác nhận
                    </button>
                </div>

                <!-- Đổi từ khoá / chiến dịch: tách xuống dưới, sau vạch ngăn, kèm câu
                     dặn — để user chỉ tìm tới khi thật sự kẹt, không bấm nhầm. -->
                <div class="code-note">
                    <i>💡</i>
                    <span><b>Lưu ý:</b> Khi website bị lỗi hoặc không tìm thấy mã, bạn hãy nhấn nút bên dưới để đổi <?php echo $campaign_type === 'keyword_search' ? 'từ khoá khác' : 'chiến dịch khác'; ?> nhé.</span>
                </div>
                <div class="code-alt">
                    <?php if ($campaign_type === 'keyword_search'): ?>
                    <button type="button" class="btn btn-secondary" id="btn-change-keyword" onclick="changeKeyword()">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg> Đổi từ khoá mới
                    </button>
                    <?php else: ?>
                    <button type="button" class="btn btn-secondary" id="btn-change-campaign" onclick="changeCampaign()">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg> Đổi chiến dịch mới
                    </button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Report & Info Section (cùng card) -->
            <?php /* 14/10/2026: chủ site bỏ vạch "hoặc" và khối "Đăng ký miễn phí… TẠI ĐÂY". */ ?>
            
            <div class="report-section">
                <?php $bl_con = function_exists( 'sitetop_baoloi_con_lai' ) ? sitetop_baoloi_con_lai() : 0; ?>
                <button class="report-btn<?php echo $bl_con > 0 ? ' bl-doi' : ''; ?>"
                        id="btn-bao-loi" data-con="<?php echo (int) $bl_con; ?>" aria-label="Báo lỗi mã" title="Báo lỗi mã"
                        onclick="openReportModal()">
                    <svg width="44" height="42" viewBox="0 0 46 44" aria-hidden="true" shape-rendering="geometricPrecision"><path fill="#C50000" d="M19.1 3.3a4.5 4.5 0 0 1 7.8 0l17.6 30.6a4.5 4.5 0 0 1-3.9 6.8H5.4a4.5 4.5 0 0 1-3.9-6.8z"/><path fill="#fff" d="M20.6 13.4a2.4 2.4 0 0 1 4.8 0l-.9 13.1h-3z"/><circle cx="23" cy="32.4" r="2.6" fill="#fff"/></svg>
                </button>
                <p class="report-note" id="bl-ghi-chu">Báo lỗi khi cần thiết</p>
            </div>

            <?php
            $tutorial_video = sitetop_get_option('unlock_tutorial_video', '');
            if (!empty($tutorial_video)):
            ?>
            <div class="tutorial-video" style="margin-top:18px">
                <?php
                $is_youtube = preg_match('/youtube\.com\/embed\//i', $tutorial_video) || preg_match('/youtube\.com\/watch/i', $tutorial_video) || preg_match('/youtu\.be\//i', $tutorial_video) || preg_match('/youtube\.com\/shorts\//i', $tutorial_video);
                if ($is_youtube):
                    $embed_url = $tutorial_video;
                    $is_shorts = false;
                    if (preg_match('/youtube\.com\/watch\?v=([^&]+)/i', $tutorial_video, $m)) {
                        $embed_url = 'https://www.youtube.com/embed/' . $m[1];
                    } elseif (preg_match('/youtu\.be\/([^?]+)/i', $tutorial_video, $m)) {
                        $embed_url = 'https://www.youtube.com/embed/' . $m[1];
                    } elseif (preg_match('/youtube\.com\/shorts\/([^?]+)/i', $tutorial_video, $m)) {
                        $embed_url = 'https://www.youtube.com/embed/' . $m[1];
                        $is_shorts = true;
                    }
                ?>
                    <div style="position:relative;width:100%;padding-bottom:56.25%;border-radius:1px;overflow:hidden;background:#000">
                        <iframe src="<?php echo esc_url($embed_url); ?>" style="position:absolute;top:0;left:0;width:100%;height:100%;border:none" allowfullscreen allow="autoplay; encrypted-media"></iframe>
                    </div>
                <?php else: ?>
                    <video controls playsinline preload="metadata" style="width:100%;border-radius:1px;background:#000">
                        <source src="<?php echo esc_url($tutorial_video); ?>" type="video/mp4">
                    </video>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        
    </div>
    
    <!-- Toast -->
    <div id="toast" class="toast"></div>
    
    <!-- Loading -->
    <div id="loading" class="loading">
        <div class="spinner"></div>
        <p>Đang xác thực...</p>
    </div>
    
    <!-- Report Modal -->
    <?php if ($sitetop_unlock_captcha): ?>
    <!-- Captcha truoc khi nop ma -->
    <div id="unlock-captcha-modal" class="modal-overlay">
        <div class="modal" style="max-width:330px">
            <div class="modal-header">
                <h3><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>Xác minh trước khi gửi mã</h3>
                <button class="modal-close" onclick="closeUnlockCaptcha()">&times;</button>
            </div>
            <div class="modal-body" style="text-align:center">
                <p style="font-size:13px;color:var(--txt);font-weight:500;margin-bottom:12px">Tích vào ô bên dưới, mã sẽ tự động được gửi đi.</p>
                <div id="unlock-turnstile" style="display:flex;justify-content:center;min-height:68px;align-items:center"></div>
                <div id="unlock-captcha-err" style="display:none;font-size:12px;color:var(--err);font-weight:600;line-height:1.5;margin-top:10px"></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div id="report-modal" class="modal-overlay">
        <div class="modal">
            <div class="modal-header">
                <h3><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg> Báo lỗi mã</h3>
                <button class="modal-close" onclick="closeReportModal()">&times;</button>
            </div>
            <div class="modal-body">
                <!-- Bước 1: Chọn loại lỗi -->
                <div id="error-step-1">
                    <div class="error-options">
                        <div class="error-group">Trên web đích — chưa lấy được mã</div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'widget_not_show')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19m-6.72-1.07a3 3 0 01-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            <span>Không tìm thấy nút lấy mã ở cuối trang</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'not_visited')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>
                            <span>Hiện “Vui lòng truy cập link nhiệm vụ”</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'wrong_url')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="1 6 1 22 8 18 16 22 23 18 23 2 16 6 8 2 1 6"/><line x1="8" y1="2" x2="8" y2="18"/><line x1="16" y1="6" x2="16" y2="22"/></svg>
                            <span>Hiện “Truy cập sai Web thoát ra xem ảnh”</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'timer_stuck')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            <span>Bấm nút nhưng đồng hồ không chạy</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'countdown_paused')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>
                            <span>Đồng hồ đang đếm thì dừng lại</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'step2_stuck')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                            <span>Bước 2: bấm ảnh/link nhưng không sang trang</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'no_code_appear')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V9z"/><polyline points="13 2 13 9 20 9"/></svg>
                            <span>Hết giờ nhưng không hiện mã</span>
                        </div>
                        <div class="error-group">Khác</div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'not_found_google')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <span>Không tìm thấy kết quả trên Google</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'page_error')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18.84 12.25l1.72-1.71h0a5.004 5.004 0 00-7.07-7.07l-1.72 1.71"/><path d="M5.17 11.75l-1.71 1.71a5 5 0 007.07 7.07l1.71-1.71"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            <span>Trang web đích lỗi / không load được</span>
                        </div>
                        <div class="error-option" onclick="selectErrorWithTip(this, 'other')">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                            <span>Lỗi khác…</span>
                        </div>
                    </div>
                </div>
                
                <!-- Bước 2: Hiển thị hướng dẫn khắc phục -->
                <div id="error-step-2" style="display: none;">
                    <div class="tip-box" id="tip-content">
                        <!-- Nội dung tip sẽ được JS điền vào -->
                    </div>
                    
                    <div class="tip-actions">
                        <button class="btn btn-back" onclick="backToStep1()">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg> Chọn lỗi khác
                        </button>
                        <button class="btn btn-success" onclick="markResolved()">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><polyline points="20 6 9 17 4 12"/></svg> Đã khắc phục được
                        </button>
                    </div>
                    
                    <div class="tip-report-section">
                        <p class="tip-report-note">Nếu vẫn không được, hãy gửi báo lỗi để Admin kiểm tra:</p>
                        <textarea id="report-detail" placeholder="Mô tả thêm chi tiết lỗi (không bắt buộc)..."></textarea>
                        
                        <!-- Turnstile Captcha -->
                        <?php 
                        $turnstile_site_key = get_option('sitetop_turnstile_site_key', '');
                        if ($turnstile_site_key): 
                        ?>
                        <div class="report-captcha" style="margin-top: 12px; display: flex; justify-content: center;">
                            <div id="report-turnstile" style="transform: scale(0.85); transform-origin: center;"></div>
                        </div>
                        <?php endif; ?>
                        
                        <button class="btn btn-primary btn-report" id="btn-submit-report" onclick="submitReport()">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg> Gửi báo lỗi
                        </button>
                    </div>
                </div>
                
                <!-- Lỗi khác - textarea -->
                <div class="other-input" id="other-input">
                    <textarea id="other-message" placeholder="Mô tả lỗi bạn gặp phải..."></textarea>
                    
                    <?php if ($turnstile_site_key): ?>
                    <div class="report-captcha" style="margin-top: 12px; display: flex; justify-content: center;">
                        <div id="report-turnstile-other" style="transform: scale(0.85); transform-origin: center;"></div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="modal-hotline">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <?php $tg_admin = function_exists( 'sitetop_source_telegram' ) ? sitetop_source_telegram() : 'sitetopnet'; ?>
                <span>Lỗi nghiêm trọng hãy gửi trực tiếp cho admin Tele <a href="https://t.me/<?php echo esc_attr( $tg_admin ); ?>" target="_blank" rel="noopener noreferrer">@<?php echo esc_html( $tg_admin ); ?></a></span>
            </div>
            <div class="modal-footer" id="modal-footer-default">
                <button class="btn" style="background: #e2e8f0; color: #64748b;" onclick="closeReportModal()">Hủy</button>
                <button class="btn btn-primary" id="btn-submit-other" onclick="submitReportOther()" style="display: none;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg> Gửi báo lỗi
                </button>
            </div>
        </div>
    </div>
    
    <script>
        var sessionId = '<?php echo esc_js($session_id); ?>';
        var ajaxUrl = '<?php echo admin_url('admin-ajax.php'); ?>';
        /* KHÔNG in link đích ra trang (29/08/2026). Trước đây có biến originalUrl chứa
           nguyên link đích, F12 là đọc được nên user bỏ qua nhiệm vụ vẫn lấy được link.
           Link đích giờ CHỈ do server trả về sau khi xác minh mã thành công. */
        var isNocodeKeyword = <?php echo ($is_nocode && $campaign_type === 'keyword_search') ? 'true' : 'false'; ?>;
        // Google detection via widget_verify_access (referer check on target site)
        var selectedError = '';
        var adblockDetected = false; // Biến lưu trạng thái adblock
        
        // ========================================
        // ADBLOCK DETECTION
        // ========================================
        function detectAdblock() {
            return new Promise(function(resolve) {
                var testAd = document.createElement('div');
                testAd.innerHTML = '&nbsp;';
                testAd.className = 'adsbox ad-banner ad-placeholder pub_300x250 pub_300x250m pub_728x90 text-ad textAd text_ad text_ads text-ads text-ad-links';
                testAd.style.cssText = 'position:absolute;left:-9999px;width:10px;height:10px;';
                document.body.appendChild(testAd);

                setTimeout(function() {
                    var isBlocked = false;

                    if (!document.body.contains(testAd)) {
                        isBlocked = true;
                    } else {
                        try {
                            var style = window.getComputedStyle(testAd);
                            if (style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') {
                                isBlocked = true;
                            }
                        } catch(e) { isBlocked = true; }
                    }

                    if (testAd.parentNode) testAd.parentNode.removeChild(testAd);
                    resolve(isBlocked);
                }, 300);
            });
        }
        
        // Chạy detect ngay khi load
        detectAdblock().then(function(blocked) {
            adblockDetected = blocked;
            console.log('Adblock detected:', blocked);
            
            // Gửi trạng thái adblock lên server
            var fd = new FormData();
            fd.append('action', 'sitetop_track_adblock');
            fd.append('session_id', sessionId);
            fd.append('adblock', blocked ? '1' : '0');
            fetch(ajaxUrl, { method: 'POST', body: fd });
        });
        
        function showToast(text, type) {
            var t = document.getElementById('toast');
            t.className = 'toast toast-' + type + ' show';
            t.innerHTML = (type === 'error' ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>' : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px"><path d="M22 11.08V12a10 10 0 11-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>') + ' ' + text;
            setTimeout(function() { t.className = 'toast'; }, 4000);
        }
        
        function trackDirect() {
            var fd = new FormData();
            fd.append('action', 'sitetop_track_direct_click');
            fd.append('session_id', sessionId);
            fetch(ajaxUrl, { method: 'POST', body: fd });
        }
        
<?php if ( $campaign_type === 'traffic_direct' ): ?>
        /* Camp Direct không còn nút Copy nào, nhưng vẫn phải báo server "user đã
           nhận URL" — mốc target_visited_at, camp 2 bước lấy đó tính công bước 1. Thay cú bấm
           Copy bằng lần ĐẦU user rời trang này (đi gõ địa chỉ sang trình duyệt/app khác).
           Gửi đúng một lần; taskHandoff() đã gọi lúc tải trang nên không cần gọi lại. */
        var _daBaoGoTay = false;
        document.addEventListener('visibilitychange', function () {
            if (document.hidden && !_daBaoGoTay) { _daBaoGoTay = true; trackDirect(); }
        });
<?php endif; ?>

        
        /* Báo server "user ĐANG ở trang nhiệm vụ của phiên này". Không có tín hiệu này thì
           widget bên trang đích KHÔNG gắn phiên → không chạy đếm ngược, dù IP/cookie vẫn
           còn visit đang chờ (đó là cách chặn người vào thẳng trang đích).

           Gọi NGAY khi trang nhiệm vụ tải xong, KHÔNG chờ bấm Copy: camp keyword hướng
           dẫn user tìm từ khoá trên Google chứ không có nút Copy URL nào — buộc phải bấm
           Copy là chặn oan toàn bộ user camp keyword.

           Chỉ gửi 1 lần/trang, fire-and-forget — lỗi mạng không được chặn thao tác nào. */
        var _handoffSent = false;
        function taskHandoff() {
            if (_handoffSent || !sessionId) return;
            _handoffSent = true;
            var hf = new FormData();
            hf.append('action', 'sitetop_task_handoff');
            hf.append('session_id', sessionId);
            try { fetch(ajaxUrl, { method: 'POST', body: hf, credentials: 'same-origin' }); } catch (e) {}
        }
        taskHandoff();
        // Copy tay (Ctrl/Cmd+C sau khi bôi đen ô URL) — chạy lại vô hại, đã có cờ chặn trùng.
        document.addEventListener('copy', function (e) {
            var t = e.target;
            if (t && t.classList && t.classList.contains('url-display')) taskHandoff();
        }, true);

        /* Từ khoá ngắn -> chặn copy thật sự. user-select:none chỉ ngăn bôi đen TRỰC TIẾP
           vào thẻ; Ctrl+A quét cả trang vẫn lấy được, nên phải chặn ở tầng sự kiện. */
        (function () {
            var nodes = document.querySelectorAll('.kw-nocopy');
            if (!nodes.length) return;
            function selectionTouchesKeyword() {
                try {
                    var sel = window.getSelection();
                    if (!sel || sel.isCollapsed || !sel.rangeCount) return false;
                    var range = sel.getRangeAt(0);
                    for (var i = 0; i < nodes.length; i++) {
                        if (range.intersectsNode(nodes[i])) return true;
                    }
                } catch (e) {}
                return false;
            }
            ['copy', 'cut'].forEach(function (ev) {
                document.addEventListener(ev, function (e) {
                    if (!selectionTouchesKeyword()) return;
                    e.preventDefault();
                    if (typeof showToast === 'function') showToast(<?php echo wp_json_encode( $campaign_type === 'traffic_direct' ? 'Vui lòng gõ tay URL vào trình duyệt' : 'Vui lòng gõ tay vào Google' ); ?>, 'error');
                }, true);
            });
            for (var i = 0; i < nodes.length; i++) {
                nodes[i].addEventListener('contextmenu', function (e) { e.preventDefault(); });
                nodes[i].addEventListener('dragstart', function (e) { e.preventDefault(); });
            }
        })();

        function trackSocial() {
            var fd = new FormData();
            fd.append('action', 'sitetop_track_social_click');
            fd.append('session_id', sessionId);
            fetch(ajaxUrl, { method: 'POST', body: fd });
        }
        
        function autoSelectScreenshot() {
            // Normal screenshots
            var d = document.getElementById('screenshot-desktop');
            var m = document.getElementById('screenshot-mobile');
            if (d) d.classList.remove('active');
            if (m) m.classList.remove('active');
            if (window.innerWidth <= 768 && m) m.classList.add('active');
            else if (d) d.classList.add('active');
            else if (m) m.classList.add('active');
            
            // Nocode screenshots
            var dNocode = document.getElementById('screenshot-desktop-nocode');
            var mNocode = document.getElementById('screenshot-mobile-nocode');
            if (dNocode) dNocode.classList.remove('active');
            if (mNocode) mNocode.classList.remove('active');
            if (window.innerWidth <= 768 && mNocode) mNocode.classList.add('active');
            else if (dNocode) dNocode.classList.add('active');
            else if (mNocode) mNocode.classList.add('active');
        }
        
        autoSelectScreenshot();
        window.addEventListener('resize', autoSelectScreenshot);
        
        /* ===== Captcha cổng TIẾP TỤC =====
           Bật/tắt bằng Cài đặt > Turnstile > "Captcha nút TIẾP TỤC". Tắt (mặc định) thì
           unlockCaptchaOn = false và unlockLink() chạy thẳng như cũ, không đụng gì.
           Token Turnstile chỉ dùng được 1 lần ở siteverify nên phải reset widget sau mỗi
           lần nộp hỏng, không thì lần thử sau bị từ chối oan. */
        var unlockCaptchaOn  = <?php echo $sitetop_unlock_captcha ? 'true' : 'false'; ?>;
        var unlockTsSiteKey  = '<?php echo esc_js($turnstile_site_key); ?>';
        var unlockTsId       = null;
        var unlockCaptchaTok = '';
        var unlockTsWatchdog = null;
        var unlockTsTries    = 0;

        function showUnlockCaptchaErr(msg) {
            var e = document.getElementById('unlock-captcha-err');
            if (!e) { showToast(msg, 'error'); return; }
            e.textContent = msg;
            e.style.display = 'block';
        }

        function renderUnlockCaptcha() {
            var box = document.getElementById('unlock-turnstile');
            if (!box) return;
            if (typeof turnstile === 'undefined') {
                // script tải async — chờ, nhưng có trần để không lặp vô hạn khi bị chặn
                if (++unlockTsTries > 50) {
                    showUnlockCaptchaErr('Trình duyệt đang chặn Cloudflare nên ô xác minh không hiện. Hãy tắt tiện ích chặn quảng cáo cho trang này rồi tải lại.');
                    return;
                }
                setTimeout(renderUnlockCaptcha, 200);
                return;
            }
            if (unlockTsId !== null) {
                try { turnstile.reset(unlockTsId); return; } catch (e) { unlockTsId = null; }
            }
            box.innerHTML = '';
            try {
                unlockTsId = turnstile.render(box, {
                    sitekey: unlockTsSiteKey,
                    callback: function(token) {
                        unlockCaptchaTok = token;
                        clearTimeout(unlockTsWatchdog);
                        closeUnlockCaptcha();
                        doUnlockSubmit(document.getElementById('code-input').value.trim());
                    },
                    'expired-callback': function() { unlockCaptchaTok = ''; },
                    'error-callback': function() {
                        unlockCaptchaTok = '';
                        showUnlockCaptchaErr('Không tải được ô xác minh. Kiểm tra mạng hoặc tắt tiện ích chặn quảng cáo rồi thử lại.');
                    }
                });
            } catch (e) {
                showUnlockCaptchaErr('Không tải được ô xác minh. Hãy tải lại trang rồi thử lại.');
            }
        }

        function openUnlockCaptcha() {
            var m = document.getElementById('unlock-captcha-modal');
            if (!m) { doUnlockSubmit(document.getElementById('code-input').value.trim()); return; }
            var e = document.getElementById('unlock-captcha-err');
            if (e) { e.style.display = 'none'; e.textContent = ''; }
            unlockTsTries = 0;
            m.classList.add('show');
            renderUnlockCaptcha();
            clearTimeout(unlockTsWatchdog);
            unlockTsWatchdog = setTimeout(function() {
                if (unlockCaptchaTok) return;
                showUnlockCaptchaErr('Ô xác minh lâu hơn bình thường. Nếu vẫn không hiện, hãy tắt tiện ích chặn quảng cáo cho trang này rồi tải lại.');
            }, 12000);
        }

        function closeUnlockCaptcha() {
            clearTimeout(unlockTsWatchdog);
            var m = document.getElementById('unlock-captcha-modal');
            if (m) m.classList.remove('show');
        }

        function resetUnlockCaptcha() {
            unlockCaptchaTok = '';
            if (unlockTsId !== null && typeof turnstile !== 'undefined') {
                try { turnstile.reset(unlockTsId); } catch (e) {}
            }
        }

        /* CHẶN TOOL TỰ DÁN MÃ / TỰ BẤM (24/10/2026, chủ site: "chặn cứng"). Chỉ nhận mã do người GÕ hoặc DÁN vào ô
           (sự kiện input/paste isTrusted) và cú bấm/Enter thật. Script gán thẳng .value hoặc dispatchEvent giả → từ chối. */
        /* 14/11/2026 chủ site "chặn cứng khi nhập mã tools": cờ nhập thật giấu trong closure (script không gán
           được), và gửi kèm dấu "nt" lên máy chủ — sitetop_ajax_verify_shortlink_code() từ chối mã thiếu dấu này,
           nên tool gọi thẳng doUnlockSubmit() hay tự fetch cũng bị chặn ở máy chủ. */
        var _nhapThat = (function(){
            var n = 0, o = document.getElementById('code-input');
            if (o) {
                var ghi = function(e){ if (e && e.isTrusted) n++; };
                ['input','paste','keydown','beforeinput'].forEach(function(t){ o.addEventListener(t, ghi, true); });
            }
            var k = '<?php echo esc_js( function_exists( 'sitetop_dau_nhap_that' ) ? sitetop_dau_nhap_that( $session_id ) : '' ); ?>';
            return { co: function(){ return n > 0; }, dau: function(){ return n > 0 ? k + '.' + n : ''; } };
        })();
        function unlockLink(ev) {
            var code = document.getElementById('code-input').value.trim();
            if (ev && ev.isTrusted === false) return;   // bấm giả bằng script
            if (!code) { showToast('Vui lòng nhập mã!', 'error'); return; }
            if (!_nhapThat.co()) { showToast('Vui lòng tự gõ hoặc dán mã vào ô', 'error'); try{ document.getElementById('code-input').focus(); }catch(e){} return; }
            if (code.length < 4) { showToast('Mã phải có ít nhất 4 ký tự!', 'error'); return; }
            if (unlockCaptchaOn && !unlockCaptchaTok) { openUnlockCaptcha(); return; }
            doUnlockSubmit(code);
        }

        function doUnlockSubmit(code) {
            if (!code) return;
            if (!_nhapThat.co()) { showToast('Vui lòng tự gõ hoặc dán mã vào ô', 'error'); return; }
            document.getElementById('loading').classList.add('show');
            document.getElementById('btn-unlock').disabled = true;
            
            var fd = new FormData();
            fd.append('action', 'sitetop_verify_shortlink_code');
            fd.append('session_id', sessionId);
            fd.append('code', code);
            fd.append('nt', _nhapThat.dau());
            if (unlockCaptchaOn) fd.append('captcha_token', unlockCaptchaTok);
            
            fetch(ajaxUrl, { method: 'POST', body: fd })
            .then(function(r) { return r.text(); })
            .then(function(text) {
                try { return JSON.parse(text); }
                catch(e) { throw new Error('Invalid'); }
            })
            .then(function(data) {
                document.getElementById('loading').classList.remove('show');
                document.getElementById('btn-unlock').disabled = false;
                if (data.success) {
                    if (window._clearCodeCache) window._clearCodeCache();
                    if (window._clearPending) window._clearPending();
                    var url = data.data && (data.data.target_url || data.data.redirect_url);
                    if (!url) {
                        /* Không còn đường lùi về biến trong trang nữa: server luôn kèm
                           target_url ở mọi nhánh trả thành công, nên thiếu là có trục trặc
                           thật — báo lỗi để user thử lại, hơn là im lặng không chuyển. */
                        showToast('Không lấy được link đích, vui lòng thử lại.', 'error');
                        return;
                    }
                    /* KHÔNG nói số tiền ở đây (chủ site chốt 06/10/2026): người đang làm nhiệm vụ trên
                       shortlink không được thấy $ — tiền chỉ hiện trong bảng điều khiển của user. */
                    showToast('Thành công! Đang chuyển hướng...', 'success');
                    setTimeout(function() { window.location.href = url; }, 1200);
                } else {
                    if (window._clearPending) window._clearPending();
                    resetUnlockCaptcha();
                    showToast(data.data?.message || 'Mã không đúng!', 'error');
                }
            })
            .catch(function() {
                document.getElementById('loading').classList.remove('show');
                document.getElementById('btn-unlock').disabled = false;
                resetUnlockCaptcha();
                if (!navigator.onLine && window._savePending) {
                    window._savePending(code);
                    showToast('Mất kết nối, sẽ tự thử lại khi có mạng.', 'error');
                } else {
                    /* Tới đây nghĩa là máy chủ trả về thứ không phải JSON (quá tải,
                       rớt DB, lỗi tạm). Mã vẫn còn nguyên trong ô nhập, nên bảo user đợi
                       chút rồi bấm lại — thay vì "Có lỗi xảy ra!" khiến họ tưởng mình
                       làm sai rồi đi báo lỗi. */
                    showToast('Máy chủ đang bận. Đợi vài giây rồi bấm "Nhập mã xác nhận" lại — mã của bạn vẫn còn.', 'error');
                }
            });
        }
        
        // Change Keyword/Campaign - lần đầu chờ 10s, sau đó mỗi 30 giây mới được đổi tiếp
        var firstChangeCooldown = 10000; // 10 giây cooldown lần đầu
        var changeCooldown = 30000; // 30 giây cooldown các lần sau
        var currentCampaignId = <?php echo intval($campaign->id); ?>;
        var sessionId = '<?php echo esc_js($session_id); ?>';
        
        // Dùng shortlink slug làm key (không đổi khi đổi campaign)
        var shortlinkSlug = '<?php echo esc_js( is_object($shortlink) ? ($shortlink->alias ?? $shortlink->code ?? '') : '' ); ?>';
        var baseKey = shortlinkSlug || 'default';
        
        // Lưu thời điểm vào page và số lần đã đổi (dùng baseKey để persist qua các lần đổi campaign)
        var storageKey = 'tn_last_change_' + baseKey;
        var changeCountKey = 'tn_change_count_' + baseKey;
        var pageEntryKey = 'tn_page_entry_' + baseKey;
        
        var lastChangeTime = parseInt(sessionStorage.getItem(storageKey) || '0');
        var changeCount = parseInt(sessionStorage.getItem(changeCountKey) || '0');
        
        // Ghi nhận thời điểm vào page (chỉ lần đầu)
        var pageEntryTime = parseInt(sessionStorage.getItem(pageEntryKey) || '0');
        if (pageEntryTime === 0) {
            pageEntryTime = Date.now();
            sessionStorage.setItem(pageEntryKey, pageEntryTime.toString());
        }
        
        function canChange() {
            var now = Date.now();
            
            // Lần đầu (chưa đổi lần nào): phải chờ 10s kể từ khi vào page
            if (changeCount === 0) {
                var elapsedSinceEntry = now - pageEntryTime;
                if (elapsedSinceEntry < firstChangeCooldown) {
                    var remaining = Math.ceil((firstChangeCooldown - elapsedSinceEntry) / 1000);
                    return { allowed: false, remaining: remaining, message: 'Chờ ' + remaining + ' giây nữa để đổi từ khóa!' };
                }
                return { allowed: true };
            }
            
            // Các lần sau: phải chờ 30s kể từ lần đổi trước
            var elapsedSinceLastChange = now - lastChangeTime;
            if (elapsedSinceLastChange < changeCooldown) {
                var remaining = Math.ceil((changeCooldown - elapsedSinceLastChange) / 1000);
                return { allowed: false, remaining: remaining, message: 'Chờ ' + remaining + ' giây nữa để đổi tiếp!' };
            }
            
            return { allowed: true };
        }
        
        function doChangeCampaign() {
            // Gọi AJAX để đổi campaign
            var xhr = new XMLHttpRequest();
            xhr.open('POST', '<?php echo admin_url('admin-ajax.php'); ?>', true);
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.onreadystatechange = function() {
                if (xhr.readyState === 4) {
                    if (xhr.status === 200) {
                        try {
                            var res = JSON.parse(xhr.responseText);
                            if (res.success) {
                                // Ghi nhận thời điểm đổi và tăng số lần đổi
                                var now = Date.now();
                                sessionStorage.setItem(storageKey, now.toString());
                                lastChangeTime = now;
                                changeCount++;
                                sessionStorage.setItem(changeCountKey, changeCount.toString());
                                // Redirect với session_id mới để load đúng campaign
                                var newSessionId = res.data.new_session_id;
                                if (newSessionId) {
                                    window.location.href = window.location.pathname + '?sid=' + encodeURIComponent(newSessionId);
                                } else {
                                    window.location.reload();
                                }
                            } else {
                                showToast(res.data.message || 'Không thể đổi!', 'error');
                            }
                        } catch(e) {
                            showToast('Có lỗi xảy ra!', 'error');
                        }
                    } else {
                        showToast('Có lỗi xảy ra!', 'error');
                    }
                }
            };
            xhr.send('action=sitetop_change_keyword&session_id=' + encodeURIComponent(sessionId) + '&exclude_id=' + currentCampaignId);
        }
        
        function changeKeyword() {
            var check = canChange();
            if (!check.allowed) {
                showToast(check.message, 'warning');
                return;
            }
            if (confirm('Bạn có chắc muốn đổi sang từ khóa khác?')) {
                doChangeCampaign();
            }
        }
        
        function changeCampaign() {
            var check = canChange();
            if (!check.allowed) {
                showToast(check.message, 'warning');
                return;
            }
            if (confirm('Bạn có chắc muốn đổi sang chiến dịch khác?')) {
                doChangeCampaign();
            }
        }
        
        // Report Modal Functions
        var reportTurnstileWidgetId = null;
        var reportCaptchaToken = '';
        var turnstileSiteKey = '<?php echo esc_js(get_option("sitetop_turnstile_site_key", "")); ?>';
        
        /* ĐẾM NGƯỢC NÚT "BÁO LỖI MÃ"
           Trong lúc còn hạn 5 phút, bấm nút KHÔNG mở bảng nữa mà báo còn bao lâu.
           Máy chủ mới là nguồn chuẩn (khoá theo IP); đây chỉ là lớp hiển thị cho
           user thấy ngay, khỏi gõ xong mới bị từ chối. */
        var _blCon = 0, _blHen = null;
        var _BL_GAP = <?php echo (int) SITETOP_REPORT_GAP; ?>;

        function _blCauDoi(giay) {
            giay = Math.max(1, parseInt(giay) || 0);
            var p = Math.floor(giay / 60), d = giay % 60;
            return 'Bạn vừa báo lỗi rồi. Vui lòng đợi '
                 + (p > 0 ? (p + ' phút ' + d + ' giây') : (d + ' giây'))
                 + ' nữa mới báo tiếp được.';
        }

        /* Dòng chữ dưới nút: lúc còn hạn đổi thành cảnh báo đỏ, hết hạn trả về như cũ. */
        function _blGhiChu(dangKhoa) {
            var gc = document.getElementById('bl-ghi-chu');
            if (!gc) return;
            if (!gc.dataset.goc) gc.dataset.goc = gc.textContent;
            if (dangKhoa) {
                gc.textContent = 'Không Được Báo Lỗi Liên Tục';
                gc.classList.add('bl-canh-bao');
            } else {
                gc.textContent = gc.dataset.goc;
                gc.classList.remove('bl-canh-bao');
            }
        }

        function _blKhoaNut(giay) {
            var nut = document.getElementById('btn-bao-loi');
            _blCon = Math.max(0, parseInt(giay) || 0);
            if (_blHen) { clearInterval(_blHen); _blHen = null; }
            if (!nut) return;
            if (!nut.dataset.goc) nut.dataset.goc = nut.innerHTML;
            var ve = function() {
                if (_blCon <= 0) {
                    clearInterval(_blHen); _blHen = null;
                    nut.classList.remove('bl-doi');
                    nut.innerHTML = nut.dataset.goc;
                    _blGhiChu(false);
                    return;
                }
                var p = Math.floor(_blCon / 60), d = _blCon % 60;
                nut.innerHTML = 'Đợi ' + p + ':' + (d < 10 ? '0' : '') + d;
                _blCon--;
            };
            nut.classList.add('bl-doi');
            _blGhiChu(true);
            ve();
            _blHen = setInterval(ve, 1000);
        }

        /* Hỏi máy chủ còn bao nhiêu giây. Mạng trục trặc thì trả 0 (cho mở bảng) —
           chốt thật vẫn nằm ở backend nên không hở, mà cũng không khoá oan user. */
        function _blHoiGio(xong) {
            var fd = new FormData();
            fd.append('action', 'sitetop_report_cooldown');
            fetch(ajaxUrl, { method: 'POST', body: fd })
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    xong((d && d.success && d.data) ? (parseInt(d.data.remaining) || 0) : 0);
                })
                .catch(function() { xong(0); });
        }

        function openReportModal() {
            if (_blCon > 0) { showToast(_blCauDoi(_blCon), 'error'); return; }
            _blHoiGio(function(con) {
                if (con > 0) { _blKhoaNut(con); showToast(_blCauDoi(con), 'error'); return; }
                _moBangBaoLoi();
            });
        }

        /* Khoá ngay theo con số máy chủ đã nhét sẵn trong data-con.
           TRƯỚC ĐÂY chỗ này gọi admin-ajax trên MỖI lượt tải trang nhiệm vụ — trang đông
           nhất site, mỗi lượt nạp trọn WordPress và hỏi DB chỉ để biết một con số mà máy
           chủ đã có sẵn lúc dựng trang. Giờ chỉ hỏi khi user thật sự bấm nút. */
        document.addEventListener('DOMContentLoaded', function() {
            var nut = document.getElementById('btn-bao-loi');
            var sanCo = nut ? (parseInt(nut.dataset.con) || 0) : 0;
            if (sanCo > 0) _blKhoaNut(sanCo);
        });

        function _moBangBaoLoi() {
            document.getElementById('report-modal').classList.add('show');
            selectedError = '';
            reportCaptchaToken = '';
            document.querySelectorAll('.error-option').forEach(function(el) {
                el.classList.remove('selected');
            });
            document.getElementById('other-input').classList.remove('show');
            document.getElementById('other-message').value = '';
            
            // Render Turnstile captcha
            if (turnstileSiteKey && typeof turnstile !== 'undefined') {
                var container = document.getElementById('report-turnstile');
                if (container) {
                    container.innerHTML = '';
                    reportTurnstileWidgetId = turnstile.render(container, {
                        sitekey: turnstileSiteKey,
                        callback: function(token) {
                            reportCaptchaToken = token;
                        },
                        'expired-callback': function() {
                            reportCaptchaToken = '';
                        }
                    });
                }
            }
        }
        
        function closeReportModal() {
            document.getElementById('report-modal').classList.remove('show');
            // Reset về step 1
            document.getElementById('error-step-1').style.display = 'block';
            document.getElementById('error-step-2').style.display = 'none';
            document.getElementById('other-input').classList.remove('show');
            document.getElementById('modal-footer-default').style.display = 'flex';
            document.getElementById('btn-submit-other').style.display = 'none';
            selectedError = '';
            selectedErrorType = '';
            // Reset captcha
            if (reportTurnstileWidgetId !== null && typeof turnstile !== 'undefined') {
                try { turnstile.reset(reportTurnstileWidgetId); } catch(e) {}
            }
            reportCaptchaToken = '';
            // Clear selections
            document.querySelectorAll('.error-option').forEach(function(opt) {
                opt.classList.remove('selected');
            });
        }
        
        // Định nghĩa các tip khắc phục
        var errorTips = {
            'widget_not_show': {
                title: 'Không tìm thấy nút lấy mã ở cuối trang',
                steps: [
                    'Nút nằm ở <strong>cuối trang web đích</strong> — phải cuộn xuống tận đáy mới thấy. Xem lại ảnh minh hoạ ở bước 2.',
                    'Đợi <strong>3-5 giây</strong> sau khi trang tải xong để nút hiện lên.',
                    'Tắt <strong>trình chặn quảng cáo</strong> (AdBlock, uBlock) rồi tải lại trang.',
                    'Thử lại bằng <strong>Google Chrome</strong>, không dùng tab ẩn danh.',
                    'Vẫn không thấy thì <strong>Gửi báo lỗi</strong> — có thể web đích chưa gắn mã.'
                ]
            },
            'not_visited': {
                title: 'Hiện “Vui lòng truy cập link nhiệm vụ”',
                steps: [
                    'Bạn phải đi từ <strong>trang nhiệm vụ này</strong> sang web đích, không gõ thẳng địa chỉ web vào trình duyệt.',
                    'Trang nhiệm vụ mở quá <strong>15 phút</strong> là phiên hết hạn. Tải lại trang này rồi làm lại từ đầu.',
                    'Đừng <strong>đổi mạng giữa chừng</strong> (WiFi sang 4G và ngược lại) — đổi IP là mất phiên.',
                    'Không dùng <strong>tab ẩn danh</strong>, không bật VPN/Proxy.',
                    'Làm lại đúng thứ tự các bước trên trang này.'
                ]
            },
            'wrong_url': {
                title: 'Hiện “Truy cập sai Web thoát ra xem ảnh”',
                steps: [
                    'Bạn đang ở <strong>sai Web</strong>. Thoát ra, xem lại <strong>ảnh chỉ dẫn</strong> rồi vào đúng Web.',
                    'Copy <strong>đúng đường link ở bước 1</strong> rồi dán vào trình duyệt.',
                    'Với nhiệm vụ tìm từ khoá: bấm đúng <strong>kết quả Google</strong> dẫn về trang được yêu cầu.',
                    'Ở lại đúng Web đó cho tới khi lấy được mã.'
                ]
            },
            'timer_stuck': {
                title: 'Bấm nút nhưng đồng hồ không chạy',
                steps: [
                    'Nút chuyển thành <strong>“Đang tải…”</strong> nghĩa là đang chờ ô xác minh Cloudflare. Nhìn quanh nút để tìm ô đó và <strong>tick vào</strong>.',
                    'Nếu ô xác minh không hiện, đợi <strong>12 giây</strong> — nút sẽ tự trở lại để bạn bấm lần nữa.',
                    'Tắt <strong>trình chặn quảng cáo</strong> và <strong>VPN/Proxy</strong>, hai thứ này hay chặn ô xác minh.',
                    'Dùng <strong>Google Chrome</strong> và kiểm tra lại kết nối mạng.',
                    'Bấm lại vài lần vẫn không chạy thì <strong>Gửi báo lỗi</strong>.'
                ]
            },
            'countdown_paused': {
                title: 'Đồng hồ đang đếm thì dừng lại',
                steps: [
                    'Đây là <strong>chốt kiểm tra</strong>, không phải lỗi: hệ thống yêu cầu bạn thao tác thật thì mới đếm tiếp.',
                    'Làm đúng việc mà <strong>thẻ thông báo giữa màn hình</strong> đang yêu cầu: chạm màn hình, lướt lên đầu trang, hoặc cuộn xuống cuối trang.',
                    'Làm xong là đồng hồ chạy tiếp ngay.',
                    'Đừng <strong>chuyển sang tab khác</strong> hay tắt màn hình trong lúc đếm — đồng hồ sẽ tạm dừng.'
                ]
            },
            'step2_stuck': {
                title: 'Bước 2: bấm ảnh/link nhưng không sang trang',
                steps: [
                    'Bấm đúng vào <strong>ảnh hoặc nút bên trong khung “Gần xong rồi!”</strong>, không bấm ra ngoài khung.',
                    'Sau khi sang trang mới, <strong>cuộn xuống cuối trang</strong> tìm lại nút lấy mã và đợi <strong>15 giây</strong>.',
                    'Đừng bấm nút <strong>Quay lại</strong> của trình duyệt — phải sang trang mới bằng chính link đó.',
                    'Nếu bấm mà trang không đổi, thử tải lại trang đích rồi làm lại từ bước 1.'
                ]
            },
            'no_code_appear': {
                title: 'Hết giờ nhưng không hiện mã',
                steps: [
                    'Ở lại web đích <strong>đủ thời gian yêu cầu</strong>, đừng thoát ra sớm.',
                    'Với nhiệm vụ <strong>2 bước</strong>: hết giờ chưa có mã ngay — phải bấm ảnh/link rồi sang trang mới đợi thêm 15 giây.',
                    'Kiểm tra <strong>kết nối mạng</strong>, rồi bấm lại vào nút.',
                    'Không tải lại trang (F5) giữa chừng — làm vậy là mất phiên, phải vào lại link nhiệm vụ.',
                    'Vẫn không hiện mã thì <strong>Gửi báo lỗi</strong> để Admin kiểm tra.'
                ]
            },
            'not_found_google': {
                title: 'Không tìm thấy kết quả trên Google',
                steps: [
                    'Vào <strong>google.com</strong> hoặc <strong>google.com.vn</strong>, không dùng công cụ tìm kiếm khác.',
                    '<strong>Copy chính xác từ khoá</strong> ở trên trang này, đừng gõ lại.',
                    'Lướt xuống <strong>trang 2, 3</strong> của kết quả nếu trang 1 chưa thấy.',
                    'Dùng <strong>Chrome</strong>, tắt VPN — VPN làm Google trả kết quả của nước khác.',
                    'Vẫn không thấy thì <strong>Gửi báo lỗi</strong>, có thể web đích đã rớt hạng.'
                ]
            },
            'page_error': {
                title: 'Trang web đích lỗi / không load được',
                steps: [
                    'Đợi <strong>10-15 giây</strong> cho trang tải xong.',
                    'Kiểm tra <strong>kết nối mạng</strong> rồi thử lại.',
                    'Thử <strong>trình duyệt khác</strong> (Chrome, Firefox, Edge).',
                    'Nếu trang đích hỏng thật, hãy <strong>Gửi báo lỗi</strong> — Admin sẽ tạm dừng nhiệm vụ đó.'
                ]
            }
        };
        
        var selectedErrorType = '';
        
        function selectErrorWithTip(el, errorType) {
            document.querySelectorAll('.error-option').forEach(function(opt) {
                opt.classList.remove('selected');
            });
            el.classList.add('selected');
            selectedErrorType = errorType;
            
            if (errorType === 'other') {
                // Hiện textarea cho lỗi khác
                document.getElementById('other-input').classList.add('show');
                document.getElementById('btn-submit-other').style.display = 'block';
                return;
            }
            
            // Ẩn step 1, hiện step 2 với tip
            document.getElementById('error-step-1').style.display = 'none';
            document.getElementById('error-step-2').style.display = 'block';
            document.getElementById('modal-footer-default').style.display = 'none';
            
            var tip = errorTips[errorType];
            var stepsHtml = '<ol>';
            tip.steps.forEach(function(step) {
                stepsHtml += '<li>' + step + '</li>';
            });
            stepsHtml += '</ol>';
            
            document.getElementById('tip-content').innerHTML = 
                '<div class="tip-title"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2" style="vertical-align:-2px"><path d="M9 18h6M10 22h4M12 2v1M12 7a4 4 0 00-4 4c0 1.5.8 2.8 2 3.4V17h4v-2.6c1.2-.6 2-1.9 2-3.4a4 4 0 00-4-4z"/></svg> Hướng dẫn khắc phục: ' + tip.title + '</div>' +
                '<div class="tip-steps">' + stepsHtml + '</div>';
            
            selectedError = tip.title;
        }
        
        function backToStep1() {
            document.getElementById('error-step-1').style.display = 'block';
            document.getElementById('error-step-2').style.display = 'none';
            document.getElementById('modal-footer-default').style.display = 'flex';
            selectedError = '';
            selectedErrorType = '';
            document.querySelectorAll('.error-option').forEach(function(opt) {
                opt.classList.remove('selected');
            });
        }
        
        function markResolved() {
            closeReportModal();
            showToast('Tuyệt vời! Chúc bạn lấy mã vượt link thành công nhé! 🎉', 'success');
        }
        
        // Giữ lại function cũ cho compatibility
        function selectError(el, error) {
            selectErrorWithTip(el, error);
        }
        
        function submitReport() {
            var message = selectedError;
            var detail = document.getElementById('report-detail')?.value?.trim() || '';
            if (detail) {
                message += ' - Chi tiết: ' + detail;
            }
            
            if (!message) {
                showToast('Vui lòng chọn loại lỗi!', 'error');
                return;
            }
            
            // Check captcha if enabled
            if (turnstileSiteKey && !reportCaptchaToken) {
                showToast('Vui lòng xác minh captcha!', 'error');
                return;
            }
            
            var btn = document.getElementById('btn-submit-report');
            btn.disabled = true;
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" style="vertical-align:-2px;animation:spin 1s linear infinite"><path d="M21 12a9 9 0 11-6.219-8.56"/></svg> Đang gửi...';
            
            var fd = new FormData();
            fd.append('action', 'sitetop_report_shortlink_error');
            fd.append('session_id', sessionId);
            fd.append('message', message);
            if (reportCaptchaToken) {
                fd.append('captcha_token', reportCaptchaToken);
            }
            
            fetch(ajaxUrl, { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                btn.disabled = false;
                btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg> Gửi báo lỗi';
                
                if (data.success) {
                    closeReportModal();
                    showToast('Đã gửi báo lỗi! Admin sẽ kiểm tra sớm nhất. Cảm ơn bạn! 🙏', 'success');
                        _blKhoaNut(_BL_GAP);
                } else {
                    /* wp_send_json_error('chuỗi') trả về data.data là CHUỖI, còn dạng cũ trả
                       object có .message. Đọc thiếu một dạng là nuốt mất câu báo của server
                       và user chỉ thấy câu chung chung. */
                    showToast((typeof data.data === 'string' ? data.data : (data.data && data.data.message)) || 'Không thể gửi báo lỗi!', 'error');
                    // Reset captcha on error
                    if (reportTurnstileWidgetId !== null && typeof turnstile !== 'undefined') {
                        try { turnstile.reset(reportTurnstileWidgetId); } catch(e) {}
                    }
                    reportCaptchaToken = '';
                }
            })
            .catch(function() {
                btn.disabled = false;
                btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg> Gửi báo lỗi';
                showToast('Không thể gửi báo lỗi!', 'error');
            });
        }
        
        function submitReportOther() {
            var message = document.getElementById('other-message').value.trim();
            
            if (!message) {
                showToast('Vui lòng mô tả lỗi bạn gặp phải!', 'error');
                return;
            }
            
            // Check captcha if enabled
            if (turnstileSiteKey && !reportCaptchaToken) {
                showToast('Vui lòng xác minh captcha!', 'error');
                return;
            }
            
            var btn = document.getElementById('btn-submit-other');
            btn.disabled = true;
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" style="vertical-align:-2px;animation:spin 1s linear infinite"><path d="M21 12a9 9 0 11-6.219-8.56"/></svg> Đang gửi...';
            
            var fd = new FormData();
            fd.append('action', 'sitetop_report_shortlink_error');
            fd.append('session_id', sessionId);
            fd.append('message', 'Lỗi khác: ' + message);
            if (reportCaptchaToken) {
                fd.append('captcha_token', reportCaptchaToken);
            }
            
            fetch(ajaxUrl, { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                btn.disabled = false;
                btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg> Gửi báo lỗi';
                
                if (data.success) {
                    closeReportModal();
                    showToast('Đã gửi báo lỗi! Admin sẽ kiểm tra sớm nhất. Cảm ơn bạn! 🙏', 'success');
                        _blKhoaNut(_BL_GAP);
                } else {
                    /* wp_send_json_error('chuỗi') trả về data.data là CHUỖI, còn dạng cũ trả
                       object có .message. Đọc thiếu một dạng là nuốt mất câu báo của server
                       và user chỉ thấy câu chung chung. */
                    showToast((typeof data.data === 'string' ? data.data : (data.data && data.data.message)) || 'Không thể gửi báo lỗi!', 'error');
                }
            })
            .catch(function() {
                btn.disabled = false;
                btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg> Gửi báo lỗi';
                showToast('Không thể gửi báo lỗi!', 'error');
            });
        }
        
        document.getElementById('code-input').addEventListener('keypress', function(e) {
            if (e.key === 'Enter') unlockLink(e);
        });
        
        // Close modal on overlay click
        document.getElementById('report-modal').addEventListener('click', function(e) {
            if (e.target === this) closeReportModal();
        });
        
        // ========================================
        // INCOGNITO DETECTION - Using detectIncognito library (2024/2025)
        // https://github.com/Joe12387/detectIncognito
        // Supports: Chrome, Safari, Firefox, Edge, Brave, Opera on Desktop/iOS/Android
        // ========================================
        
        function showIncognitoOverlay(){
            var overlay = document.createElement('div');
            overlay.id = 'incognito-overlay';
            overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.95);z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px;';
            
            overlay.innerHTML = '<div style="background:#fff;border-radius:1px;padding:32px;max-width:400px;text-align:center;">'+
                '<div style="width:64px;height:64px;background:linear-gradient(135deg,#ef4444,#dc2626);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 20px;"><svg width="32" height="32" viewBox="0 0 24 24" fill="white"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg></div>'+
                '<h2 style="font-size:20px;color:#991b1b;margin-bottom:12px;"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#dc2626" stroke-width="2" style="vertical-align:-3px;margin-right:2px"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Trình duyệt ẩn danh</h2>'+
                '<p style="font-size:14px;color:#64748b;line-height:1.6;margin-bottom:20px;">Bạn đang truy cập bằng <b>trình duyệt ẩn danh</b>.<br>Vui lòng <b style="color:#dc2626;">tắt chế độ ẩn danh</b> và truy cập lại!</p>'+
                '<div style="font-size:12px;color:#94a3b8;background:#f8fafc;padding:12px;border-radius:1px;text-align:left;"><b><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2" style="vertical-align:-2px;margin-right:1px"><path d="M9 18h6M10 22h4M12 2v1M12 7a4 4 0 00-4 4c0 1.5.8 2.8 2 3.4V17h4v-2.6c1.2-.6 2-1.9 2-3.4a4 4 0 00-4-4z"/></svg> Cách tắt:</b><br>1. Đóng tất cả tab ẩn danh<br>2. Mở trình duyệt bình thường<br>3. Truy cập lại link</div>'+
                '</div>';
            
            document.body.appendChild(overlay);
            document.body.style.overflow = 'hidden';
        }
        
        /* Bộ dò dự phòng, viết thẳng trong trang nên không thể bị chặn riêng.
           Chrome/Edge ẩn danh cấp hạn mức lưu trữ nhỏ hơn hẳn bình thường — bản thường
           được chia theo dung lượng đĩa (thường vài GB trở lên), bản ẩn danh bị chặn
           quanh mức trăm MB. Chỉ là suy đoán, kém chính xác hơn thư viện, nhưng có còn
           hơn không kiểm gì. */
        /* Hạn mức lưu trữ (MB) đo sẵn để gửi kèm khi báo ẩn danh — chỉ để ghi dấu vết. */
        var _stHanMb = -1;
        try { if (navigator.storage && navigator.storage.estimate) navigator.storage.estimate().then(function(u){ if (u && u.quota) _stHanMb = Math.round(u.quota / 1048576); }).catch(function(){}); } catch(e) {}
        /* Lần 1 nói ẩn danh, lần 2 nói thường: ghi lại để đếm số lần bộ dò "chập chờn". */
        function _stGhiLech(trinh, lan){
            try {
                var fd = new FormData();
                fd.append('action', 'sitetop_lech_an_danh');
                fd.append('session_id', sessionId);
                fd.append('trinh', trinh || '');
                fd.append('cach', 'lan' + (lan || 2));   // lần dò nào ra thường
                fd.append('han_mb', String(_stHanMb));
                fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function(){});
            } catch(e) {}
        }
        function _stDoAnDanhDuPhong(){
            try {
                if (!navigator.storage || !navigator.storage.estimate) return;
                navigator.storage.estimate().then(function(uoc){
                    var han = uoc && uoc.quota ? uoc.quota : 0;
                    if (han > 0 && han < 240 * 1024 * 1024) {
                        console.log('dự phòng: hạn mức lưu trữ', han, '→ nghi ẩn danh');
                        _stHanMb = Math.round(han / 1048576);
                        _stChanAnDanh('duphong', '');
                    }
                }).catch(function(){});
            } catch(e) {}
        }

        /* Một chỗ duy nhất xử lý khi phát hiện ẩn danh, để hai đường (thư viện và dự
           phòng) không bao giờ làm khác nhau. */
        var _stDaBaoAnDanh = false;
        function _stChanAnDanh(cach, trinh){
            if (_stDaBaoAnDanh) return;
            _stDaBaoAnDanh = true;
            var fd = new FormData();
            fd.append('action', 'sitetop_bao_an_danh');
            fd.append('session_id', sessionId);
            /* 06/12/2026: gửi kèm cách dò + hạn mức lưu trữ để máy chủ ghi dấu vết —
               user báo "không dùng ẩn danh mà bị chặn", cần số đo để biết bắt nhầm ở đâu. */
            fd.append('cach', cach || '');
            fd.append('trinh', trinh || '');
            fd.append('han_mb', String(_stHanMb));
            fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function(){ window.location.reload(); })
                .catch(function(){ showIncognitoOverlay(); });
            setTimeout(showIncognitoOverlay, 2500);
        }

        // Load và chạy detectIncognito library
        (function(){
            var script = document.createElement('script');
            /* TỰ CHỨA trên sitetop.net. Bản cũ nạp từ cdn.jsdelivr.net — chặn được tên
               miền đó là mất hẳn kiểm tra ẩn danh, mà trình chặn quảng cáo nào cũng làm
               được. Cùng gốc thì muốn chặn phải chặn luôn cả site. */
            script.src = '<?php echo esc_js( get_template_directory_uri() ); ?>/assets/js/detect-incognito.js?v=1.9.0';
            script.onload = function(){
                if(typeof detectIncognito === 'function'){
                    detectIncognito().then(function(result){
                        console.log('detectIncognito:', result.browserName, 'isPrivate:', result.isPrivate);
                        if(result.isPrivate){
                            /* 06/12/2026: với Chrome/Edge/Opera thư viện dò bằng ĐO THỜI GIAN ghi
                               IndexedDB — máy đang bận (tải trang, chạy nền) có thể cho kết quả
                               "ẩn danh" một lần lẻ. Dò lại một lần nữa, CẢ HAI lần cùng nói ẩn
                               danh mới khoá. Ẩn danh thật thì lần nào cũng ra ẩn danh nên không lọt. */
                            var _tr = result.browserName || '';
                            var _laDoGio = /Chrome|Chromium|Edge|Opera|Brave/.test(_tr);
                            if(!_laDoGio){ _stChanAnDanh('thuvien', _tr); return; }
                            /* 08/12/2026: nhật ký 2 ngày cho thấy trên Chrome Android 2 lần vẫn
                               chưa đủ — 2/3 lượt bị khoá được chính trang chặn dò lại ra "thường"
                               và tự gỡ ngay. Nay phải ra ẩn danh 3 LẦN LIÊN TIẾP mới khoá. */
                            var _lanDo = 1;
                            (function _doTiep(){
                                setTimeout(function(){
                                    detectIncognito().then(function(rn){
                                        _lanDo++;
                                        if(!rn.isPrivate){ console.log('lần ' + _lanDo + ' không ra ẩn danh → bỏ qua'); _stGhiLech(_tr, _lanDo); return; }
                                        if(_lanDo >= 3){ _stChanAnDanh('thuvien3', _tr); return; }
                                        _doTiep();
                                    }).catch(function(){});
                                }, 600);
                            })();
                        }else{
                            console.log('>>> NORMAL MODE <<<');
                        }
                    }).catch(function(e){
                        console.log('detectIncognito lỗi lúc chạy:', e);
                        _stDoAnDanhDuPhong();
                    });
                } else {
                    // File tải được nhưng không định nghĩa hàm (bị thay nội dung?)
                    _stDoAnDanhDuPhong();
                }
            };
            /* KHÔNG cho qua khi kiểm tra không chạy được.
               Bản cũ hỏng là bỏ kiểm luôn — thành cửa sau: chặn một tên miền là tàng
               hình. File giờ cùng gốc nên hỏng là bất thường; rơi vào đây thì chạy bộ
               dò gọn nhẹ viết thẳng trong trang, không phụ thuộc file nào. */
            script.onerror = function(){
                console.log('detect-incognito.js không tải được — dùng bộ dò dự phòng');
                _stDoAnDanhDuPhong();
            };
            document.head.appendChild(script);
        })();
    </script>
    
    <!-- Script detect user exit (đóng tab/tắt trình duyệt) -->
    <script>
    (function() {
        var sessionId = '<?php echo esc_js($session_id); ?>';
        var ajaxUrl = '<?php echo admin_url('admin-ajax.php'); ?>';
        var isCompleted = false;
        
        // Đánh dấu đã hoàn thành khi verify thành công
        window.markVisitCompleted = function() {
            isCompleted = true;
        };
        
        // Hàm gửi request đánh dấu hết hạn
        function markVisitExpired() {
            if (isCompleted) return; // Đã hoàn thành thì không đánh dấu hết hạn
            
            var data = new FormData();
            data.append('action', 'sitetop_mark_visit_expired');
            data.append('session_id', sessionId);
            
            // Dùng sendBeacon để đảm bảo request được gửi khi đóng tab
            if (navigator.sendBeacon) {
                navigator.sendBeacon(ajaxUrl, data);
            } else {
                // Fallback cho trình duyệt cũ
                var xhr = new XMLHttpRequest();
                xhr.open('POST', ajaxUrl, false); // sync request
                xhr.send(data);
            }
        }
        
        // Detect khi user rời trang (đóng tab, tắt trình duyệt, chuyển trang)
        window.addEventListener('beforeunload', function(e) {
            markVisitExpired();
        });
        
        // Detect khi tab bị ẩn (user chuyển sang tab khác)
        document.addEventListener('visibilitychange', function() {
            if (document.visibilityState === 'hidden') {
                // User chuyển tab hoặc minimize - không đánh dấu hết hạn ngay
                // Chỉ đánh dấu khi thực sự đóng tab (beforeunload)
            }
        });
        
        // Detect khi user đóng tab trên mobile (pagehide event)
        window.addEventListener('pagehide', function(e) {
            markVisitExpired();
        });
    })();
    </script>
    
    <!-- Script polling check code ready status -->
    <script>
    (function() {
        var sessionId = '<?php echo esc_js($session_id); ?>';
        var ajaxUrl = '<?php echo admin_url('admin-ajax.php'); ?>';
        var codeReady = false;
        var checkInterval = null;
        
        // ========================================
        // LƯU SESSION VÀO LOCALSTORAGE
        // Widget sẽ đọc session này để xác định mode
        // ========================================
        try {
            localStorage.setItem('tn_unlock_session', sessionId);
            localStorage.setItem('tn_unlock_time', Date.now().toString());
            localStorage.setItem('tn_campaign_type', '<?php echo esc_js($campaign_type); ?>');
            // Flag này dùng sessionStorage - tự clear khi đóng tab
            // Widget check flag này để biết user có đang trong flow shortlink không
            sessionStorage.setItem('tn_unlock_active', '1');
            console.log('Unlock session saved:', sessionId, '- campaign_type:', '<?php echo esc_js($campaign_type); ?>', '- unlock_active flag set');
        } catch(e) {
            console.warn('Cannot save unlock session to localStorage');
        }
        
        // Function check code ready status
        // Poll KHÔNG dừng ở lúc mã sẵn sàng nữa: còn phải chờ user bấm copy trên trang đích để
        // server trả mã về đây rồi tự điền. Dừng khi đã điền xong (hoặc user tự gõ tay).
        var codeFilled = false;
        /* CHỐNG XẢ DỒN (19/09/2026). Đo trên sitetop.net 18/09: Chrome Android GIỮ các request
           tạo ra lúc trang này chạy nền (user sang web đích / app khác) rồi XẢ DỒN 13–44 cái
           trong 1 giây khi user quay lại. Vài user trùng giây là vượt trần ~100 request/giây
           của hosting → LiteSpeed trả 503 cho cả request widget trên web khách.
           Nên: tab ẩn thì KHÔNG hỏi (ẩn thì user có thấy gì đâu), quay lại tab thì hỏi ngay
           1 lần (visibilitychange ở dưới) — mã vẫn tự điền gần như tức thì. Request trước
           chưa về thì không gửi chồng; quá 10 giây coi như treo, cho gửi lại. */
        var _dangHoi = 0;   // mốc gửi của request kiểm tra mã đang bay; 0 = không có
        function checkCodeReady() {
            if (codeFilled) return;
            if (document.hidden) return;
            if (_dangHoi && Date.now() - _dangHoi < 10000) return;
            _dangHoi = Date.now();

            var fd = new FormData();
            fd.append('action', 'sitetop_check_code_ready');
            fd.append('session_id', sessionId);

            fetch(ajaxUrl, { method: 'POST', body: fd })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                _dangHoi = 0;
                if (!data.success || !data.data.code_ready) return;

                if (!codeReady) {
                    codeReady = true;
                    // Mở khoá ô nhập + focus
                    var input0 = document.getElementById('code-input');
                    var btn0 = document.getElementById('btn-unlock');
                    if (input0) {
                        input0.disabled = false;
                        input0.focus();
                        input0.placeholder = 'Nhập mã xác nhận';
                    }
                    if (btn0) btn0.disabled = false;
                }

                /* 14/10/2026 chủ site: KHÔNG tự điền mã vào ô nữa (user tự gõ/dán). Mã sẵn sàng thì mở ô + dừng hỏi. */
                codeFilled = true;
                if (checkInterval) { clearInterval(checkInterval); checkInterval = null; }
            })
            .catch(function(e) {
                _dangHoi = 0;
                console.log('Check code ready error:', e);
            });
        }

        // Start polling every 2 seconds
        checkInterval = setInterval(checkCodeReady, 2000);

        // Also check immediately
        checkCodeReady();

        // Quay lại tab: hỏi ngay 1 lần — thay cho cả chục request trước đây bị giữ lúc chạy nền.
        // Chỉ khi còn trong 10 phút thăm dò (checkInterval còn) và chưa điền mã.
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden && checkInterval) checkCodeReady();
        });
        
        // Stop polling after 10 minutes
        setTimeout(function() {
            if (checkInterval) {
                clearInterval(checkInterval);
                checkInterval = null;
            }
        }, 600000);
        
        // ========================================
        // HEARTBEAT: Giữ unlock_active = 1 khi user còn ở page
        // Gửi heartbeat mỗi 5s, nếu không nhận trong 10s → hết hạn
        // ========================================
        var heartbeatInterval = setInterval(function() {
            /* Tab ẩn thì không gửi — lý do ở chú thích CHỐNG XẢ DỒN phía trên. Phía máy chủ
               nhịp tim chỉ gia hạn dấu bàn giao 15 phút (sitetop_handoff_), nên dấu vẫn còn
               15 phút kể từ lúc user rời trang này — dư cho trang nhiệm vụ vốn chỉ sống 10 phút. */
            if (document.hidden) return;
            var fd = new FormData();
            fd.append('action', 'sitetop_unlock_heartbeat');
            fd.append('session_id', sessionId);
            navigator.sendBeacon('<?php echo admin_url('admin-ajax.php'); ?>', fd);
        }, 5000); // Mỗi 5 giây
        
        // Gửi heartbeat ngay lập tức khi load page
        (function() {
            var fd = new FormData();
            fd.append('action', 'sitetop_unlock_heartbeat');
            fd.append('session_id', sessionId);
            fetch('<?php echo admin_url('admin-ajax.php'); ?>', {
                method: 'POST',
                body: fd
            });
        })();
    })();
    </script>
    <script>
    (function(){
        // Countdown timer
        var el = document.getElementById('visitTimer');
        if (el) {
            var rem0 = parseInt(el.getAttribute('data-remaining'), 10) || 0;
            if (rem0 > 0) {
                var EXPIRY = Date.now() + rem0 * 1000;
                var timeEl = document.getElementById('vcTime');
                function fmt(s){ return Math.floor(s/60)+':'+(s%60<10?'0'+s%60:s%60); }
                function tick(){
                    var rem = Math.max(0, Math.floor((EXPIRY - Date.now()) / 1000));
                    timeEl.textContent = fmt(rem);
                    el.className = 'visit-timer' + (rem <= 0 ? ' crit' : rem <= 60 ? ' crit float' : rem <= 180 ? ' warn' : '');
                    /* 14/10/2026, chủ site: "ẩn thông báo này đi, khỏi cần hiện" — bỏ toast nhắc còn 3 phút / 1 phút (đồng hồ cũng đã ẩn). */
                }
                tick();
                setInterval(tick, 1000);
                document.addEventListener('visibilitychange', function(){ if(!document.hidden) tick(); });
            }
        }

        // Auto-fill code input from localStorage + DB fallback
        var input = document.getElementById('code-input');
        var sid = '<?php echo esc_js($session_id); ?>';
        if (input && sid) {
            var cacheKey = 'code_input_' + sid;
            var cached = null;
            try { cached = JSON.parse(localStorage.getItem(cacheKey) || 'null'); } catch(e){}
            if (cached && cached.code && (Date.now() - cached.ts) < 7200000) {
                if (!input.value) input.value = cached.code;
            }
            /* 14/10/2026: bỏ tự điền mã từ CSDL lúc dựng trang và qua heartbeat khi quay lại tab (chủ site không cần). Chỉ khôi phục chữ user TỰ gõ. */

            var saveTimer;
            input.addEventListener('input', function(){
                clearTimeout(saveTimer);
                saveTimer = setTimeout(function(){
                    var val = input.value.trim();
                    if (val) localStorage.setItem(cacheKey, JSON.stringify({code:val,ts:Date.now()}));
                }, 300);
            });
            window._clearCodeCache = function(){ localStorage.removeItem(cacheKey); };

        }

        // Offline retry
        if (sid) {
            var pendingKey = 'pending_submit_' + sid;
            window._savePending = function(code){
                localStorage.setItem(pendingKey, JSON.stringify({code:code,ts:Date.now()}));
            };
            window._clearPending = function(){ localStorage.removeItem(pendingKey); };
            function retryPending(){
                var raw = localStorage.getItem(pendingKey);
                if (!raw) return;
                try { var p = JSON.parse(raw); } catch(e){ return; }
                if ((Date.now() - p.ts) > 600000) { localStorage.removeItem(pendingKey); return; }
                if (input && !input.value) input.value = p.code;
                if (typeof unlockLink === 'function') setTimeout(unlockLink, 500);
            }
            window.addEventListener('online', retryPending);
            if (navigator.onLine) setTimeout(retryPending, 1000);
        }
    })();
    </script>
    <script>
    (function(){
        var widgetUrl = '<?php echo esc_url( get_template_directory_uri() . "/widget.js.php" ); ?>?probe=1&t=' + Date.now();
        var xhr = new XMLHttpRequest();
        try { xhr.open('HEAD', widgetUrl, true); } catch(e) { return showBanner(); }
        xhr.timeout = 5000;
        xhr.onload = function(){ if (xhr.status >= 400) showBanner(); };
        xhr.onerror = function(){ showBanner(); };
        xhr.ontimeout = function(){ showBanner(); };
        try { xhr.send(); } catch(e) { showBanner(); }
        function showBanner(){
            var b = document.getElementById('adblock-mode2-banner');
            if (b) b.style.display = 'block';
            try {
                var fd = new FormData();
                fd.append('action', 'sitetop_track_adblock_mode2');
                fd.append('session_id', '<?php echo esc_js($session_id); ?>');
                fetch('<?php echo admin_url("admin-ajax.php"); ?>', { method: 'POST', body: fd, credentials: 'same-origin' });
            } catch(e) {}
        }
    })();
    </script>
</body>
</html>
