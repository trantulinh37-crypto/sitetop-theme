<?php if(!defined('ABSPATH'))exit;
if(!current_user_can('manage_options')) return;

global $wpdb;
$prefix = $wpdb->prefix . 'sitetop_';

// Handle actions
if(isset($_POST['customer_action']) && wp_verify_nonce($_POST['_wpnonce'],'sitetop_customer_action')){
    $target_id = intval($_POST['target_customer_id']);
    $action = sanitize_text_field($_POST['customer_action']);

    if($action === 'ban'){
        update_user_meta($target_id, 'customer_banned', true);
        echo '<div class="notice notice-warning"><p>Khách hàng #'.$target_id.' đã bị cấm.</p></div>';
    } elseif($action === 'unban'){
        delete_user_meta($target_id, 'customer_banned');
        echo '<div class="notice notice-success"><p>Khách hàng #'.$target_id.' đã được bỏ cấm.</p></div>';
    } elseif($action === 'delete'){
        sitetop_permanent_delete_customer($target_id);
        echo '<div class="notice notice-warning"><p>Khách hàng #'.$target_id.' đã bị xóa (dữ liệu tài chính được giữ lại).</p></div>';
    }
}

// Search
$search = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
$page_num = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
$per_page = 20;
$offset = ($page_num - 1) * $per_page;

$search_sql = '';
$search_args = array();
if($search){
    $like = '%' . $wpdb->esc_like($search) . '%';
    $search_sql = " AND (u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s)";
    $search_args = array($like, $like, $like);
}

$cap_key = $wpdb->prefix . 'capabilities';

$count_q = "SELECT COUNT(DISTINCT u.ID)
     FROM {$wpdb->users} u
     INNER JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = %s
     LEFT JOIN {$wpdb->usermeta} umd ON umd.user_id = u.ID AND umd.meta_key = 'sitetop_customer_deleted'
     WHERE um.meta_value LIKE %s AND umd.umeta_id IS NULL {$search_sql}";
$count_args = array_merge(array($cap_key, '%customer%'), $search_args);
$total = $wpdb->get_var($wpdb->prepare($count_q, $count_args));

$data_q = "SELECT u.ID, u.user_login, u.user_email, u.display_name, u.user_registered,
            cb.balance, cb.total_deposited, cb.total_spent,
            (SELECT COUNT(*) FROM {$prefix}keyword_campaigns WHERE customer_id = u.ID AND status = 'active') as active_campaigns
     FROM {$wpdb->users} u
     INNER JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = %s
     LEFT JOIN {$prefix}customer_balance cb ON cb.user_id = u.ID
     LEFT JOIN {$wpdb->usermeta} umd ON umd.user_id = u.ID AND umd.meta_key = 'sitetop_customer_deleted'
     WHERE um.meta_value LIKE %s AND umd.umeta_id IS NULL {$search_sql}
     ORDER BY u.ID DESC LIMIT %d OFFSET %d";
$data_args = array_merge(array($cap_key, '%customer%'), $search_args, array($per_page, $offset));
$rows = $wpdb->get_results($wpdb->prepare($data_q, $data_args));
if ( $rows ) update_meta_cache( 'user', array_map( 'intval', wp_list_pluck( $rows, 'ID' ) ) ); // meta cả trang một lượt (11/10/2026)

$total_pages = ceil($total / $per_page);
?>
<div class="wrap">
<h1>Khách hàng (Nhà quảng cáo)</h1>

<?php
$cust_total = (int) $total;
$cust_balance = (float) $wpdb->get_var("SELECT COALESCE(SUM(balance),0) FROM {$prefix}customer_balance WHERE balance > 0");
$week_ago = date('Y-m-d', strtotime('-7 days', strtotime(sitetop_current_time())));
$cust_new_week = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(DISTINCT u.ID) FROM {$wpdb->users} u
     INNER JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key = %s
     WHERE um.meta_value LIKE %s AND u.user_registered >= %s",
    $cap_key, '%customer%', $week_ago
));
$today_str = date('Y-m-d', strtotime(sitetop_current_time()));
$cust_login_today = (int) $wpdb->get_var($wpdb->prepare(
    "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = 'sitetop_last_login' AND meta_value >= %s",
    $today_str
));
?>
<style>
.cust-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.cust-stat{border-radius:12px;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;gap:14px}
.cust-stat.cs1{background:#eff6ff;border:2px solid #bfdbfe} .cust-stat.cs2{background:#ede9fe;border:2px solid #c4b5fd}
.cust-stat.cs3{background:#fef2f2;border:2px solid #fecaca} .cust-stat.cs4{background:#fffbeb;border:2px solid #fde68a}
.cust-val{font-size:22px;font-weight:700;line-height:1.2}
.cust-stat.cs1 .cust-val{color:#1e40af} .cust-stat.cs2 .cust-val{color:#5b21b6}
.cust-stat.cs3 .cust-val{color:#991b1b} .cust-stat.cs4 .cust-val{color:#92400e}
.cust-label{font-size:12px;color:#6b7280}
.cust-ico{width:48px;height:48px;border-radius:12px;display:flex;align-items:center;justify-content:center}
.cust-ico.ci1{background:#dbeafe;color:#2563eb} .cust-ico.ci2{background:#c4b5fd;color:#7c3aed}
.cust-ico.ci3{background:#fecaca;color:#dc2626} .cust-ico.ci4{background:#fde68a;color:#d97706}
@media(max-width:600px){.cust-stats{grid-template-columns:repeat(2,1fr)} .cust-val{font-size:16px} .cust-stat{padding:12px 14px} .cust-ico{width:38px;height:38px} .cust-ico svg{width:20px;height:20px}}
.cust-tbl th{white-space:nowrap;font-size:13px} .cust-tbl td{font-size:13px}
@media(max-width:600px){.cust-tbl th,.cust-tbl td{padding:4px 5px}
.cust-tbl .col-id{width:30px;text-align:center}
.cust-tbl .col-name{min-width:110px}
.cust-tbl .col-email{min-width:150px;word-break:break-all}
.cust-tbl .col-num{white-space:nowrap;text-align:right}
.cust-tbl .col-status span{white-space:nowrap}
.cust-tbl .col-actions .button-small{font-size:11px;padding:2px 6px;min-height:auto;line-height:1.4}
.cust-tbl .col-actions .dashicons{font-size:12px!important;width:12px!important;height:12px!important}
}
</style>
<div class="cust-stats">
    <div class="cust-stat cs1"><div><div class="cust-val"><?php echo number_format($cust_total); ?></div><div class="cust-label">Khách hàng</div></div><div class="cust-ico ci1"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg></div></div>
    <div class="cust-stat cs2"><div><div class="cust-val"><?php echo sitetop_format_money($cust_balance); ?></div><div class="cust-label">Số dư</div></div><div class="cust-ico ci2"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg></div></div>
    <div class="cust-stat cs3"><div><div class="cust-val"><?php echo number_format($cust_new_week); ?></div><div class="cust-label">Đăng ký mới</div></div><div class="cust-ico ci3"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="8.5" cy="7" r="4"/><polyline points="17 11 19 13 23 9"/></svg></div></div>
    <div class="cust-stat cs4"><div><div class="cust-val"><?php echo number_format($cust_login_today); ?></div><div class="cust-label">Truy cập hôm nay · <b style="color:#059669">● <?php echo function_exists('sitetop_lsdn_so_dang_online') ? (int) sitetop_lsdn_so_dang_online() : 0; ?></b> đang online</div></div><div class="cust-ico ci4"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg></div></div>
</div>

<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:6px">
<p style="margin:0">Tổng: <strong><?php echo intval($total); ?></strong> khách hàng</p>
<form method="get" style="margin:0">
    <input type="hidden" name="page" value="sitetop-customers">
    <p class="search-box">
        <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Tìm tên đăng nhập, email...">
        <input type="submit" class="button" value="Tìm kiếm">
    </p>
</form>
</div>

<div style="overflow-x:auto"><table class="widefat striped cust-tbl">
<thead>
<tr>
    <th class="col-id">ID</th>
    <th class="col-name">Tên đăng nhập</th>
    <th class="col-email">Email</th>
    <th>SĐT</th>
    <th class="col-num">Số dư</th>
    <th class="col-num">Tổng nạp</th>
    <th class="col-num">Tổng chi</th>
    <th class="col-num">Chiến dịch</th>
    <th class="col-status">Trạng thái</th>
    <th>Truy cập</th>
    <th>Ngày ĐK</th>
    <th class="col-actions">Thao tác</th>
</tr>
</thead>
<tbody>
<?php if(empty($rows)): ?>
<tr><td colspan="12">Không có dữ liệu.</td></tr>
<?php else: foreach($rows as $row):
    $is_banned = get_user_meta($row->ID, 'customer_banned', true);
    $gia_rieng = function_exists('sitetop_gia_rieng_bang') ? sitetop_gia_rieng_bang($row->ID) : array(); // giá riêng khách (08/10/2026)
    $is_pending = function_exists('sitetop_customer_is_pending') && sitetop_customer_is_pending($row->ID);
    $phone = get_user_meta($row->ID, 'phone', true);
?>
<tr>
    <td><?php echo intval($row->ID); ?></td>
    <td><strong><?php echo esc_html($row->user_login); ?></strong></td>
    <td><?php echo esc_html($row->user_email); ?></td>
    <td><?php echo esc_html($phone ?: '—'); ?></td>
    <td><strong><?php echo sitetop_format_money($row->balance ?? 0); ?></strong></td>
    <td><?php echo sitetop_format_money($row->total_deposited ?? 0); ?></td>
    <td><?php echo sitetop_format_money($row->total_spent ?? 0); ?></td>
    <td><?php echo intval($row->active_campaigns); ?></td>
    <td>
        <?php if($is_banned): ?>
            <span style="color:#dc3232;font-weight:bold;">Đã cấm</span>
        <?php elseif($is_pending): ?>
            <span style="color:#f59e0b;font-weight:bold;">Chờ kích hoạt</span>
        <?php elseif(!sitetop_is_email_verified($row->ID)): ?>
            <span style="color:#f59e0b;font-weight:bold;">Chưa xác nhận</span>
        <?php else: ?>
            <span style="color:#46b450;font-weight:bold;">Hoạt động</span>
        <?php endif; ?>
    </td>
    <?php /* Online / lần cuối truy cập (16/11/2026, includes/lich-su-dang-nhap.php) */
    $_cuoi = (string) get_user_meta($row->ID, 'sitetop_lsdn_cuoi', true);
    $_tt = function_exists('sitetop_lsdn_trang_thai') ? sitetop_lsdn_trang_thai($_cuoi) : array('online'=>false,'chu'=>'—'); ?>
    <td style="white-space:nowrap" title="<?php echo $_cuoi ? esc_attr('Lần cuối: ' . date('d/m/Y H:i:s', strtotime($_cuoi))) : ''; ?>">
        <?php if ($_tt['online']): ?><span style="color:#059669;font-weight:700">● Online</span>
        <?php else: ?><span style="color:#9ca3af">○ Offline</span><br><small style="color:#6b7280"><?php echo esc_html($_tt['chu']); ?></small><?php endif; ?>
    </td>
    <td><?php echo date('d/m/Y H:i', strtotime($row->user_registered)); ?></td>
    <td class="col-actions" style="white-space:nowrap">
        <button type="button" class="button button-small" onclick="editUserOpen(<?php echo $row->ID; ?>,'<?php echo esc_js($row->user_login); ?>','<?php echo esc_js($row->display_name); ?>','<?php echo esc_js($row->user_email); ?>','<?php echo esc_js($phone); ?>')" title="Sửa thông tin" style="background:#2563eb;color:#fff;border-color:#2563eb;margin-right:4px"><span class="dashicons dashicons-edit" style="vertical-align:middle;font-size:14px;width:14px;height:14px;line-height:14px"></span></button>
        <button type="button" class="button button-small" onclick="giaOpen(<?php echo (int) $row->ID; ?>,<?php echo esc_attr( wp_json_encode( $row->user_login ) ); ?>,<?php echo esc_attr( wp_json_encode( $gia_rieng ) ); ?>)" title="Giá riêng — giá khách này trả theo từng loại camp" style="margin-right:4px;<?php echo $gia_rieng ? 'color:#7c3aed;border-color:#c4b5fd;font-weight:700' : ''; ?>"><span class="dashicons dashicons-tag" style="vertical-align:middle;font-size:14px;width:14px;height:14px"></span><?php echo $gia_rieng ? ' Giá riêng' : ''; ?></button>
        <button type="button" class="button button-small" onclick="lsdnOpen(<?php echo (int) $row->ID; ?>,<?php echo esc_attr( wp_json_encode( $row->user_login ) ); ?>)" title="Lịch sử đăng nhập" style="margin-right:4px;color:#0f766e;border-color:#5eead4;font-weight:600"><span class="dashicons dashicons-clock" style="vertical-align:middle;font-size:14px;width:14px;height:14px;line-height:14px"></span> Lịch sử ĐN</button>
        <?php $_td = function_exists('sitetop_khach_tu_duyet') && sitetop_khach_tu_duyet($row->ID); /* Tự duyệt camp (10/12/2026) */ ?>
        <button type="button" class="button button-small" data-bat="<?php echo $_td ? 1 : 0; ?>" onclick="tuDuyetDoi(this,<?php echo (int) $row->ID; ?>)" title="Tự động duyệt camp khách này tạo — bấm để bật/tắt" style="margin-right:4px;font-weight:600;<?php echo $_td ? 'color:#059669;border-color:#6ee7b7' : 'color:#6b7280'; ?>"><?php echo $_td ? 'Tự duyệt: BẬT' : 'Tự duyệt: TẮT'; ?></button>
        <button type="button" class="button button-small" onclick="loginAsCustomer(<?php echo $row->ID; ?>,'<?php echo esc_js($row->user_login); ?>')" title="Đăng nhập với tư cách khách hàng" style="margin-right:4px"><span class="dashicons dashicons-admin-users" style="vertical-align:middle;font-size:14px;width:14px;height:14px;line-height:14px"></span></button>
        <?php if($is_pending): ?>
        <button type="button" class="button button-small" onclick="activateCustomer(<?php echo $row->ID; ?>,'<?php echo esc_js($row->user_login); ?>',this)" title="Kích hoạt tài khoản khách hàng (chờ Admin duyệt)" style="margin-right:4px;background:#059669;color:#fff;border-color:#059669;font-weight:600"><span class="dashicons dashicons-yes-alt" style="vertical-align:middle;font-size:14px;width:14px;height:14px;line-height:14px"></span> Kích hoạt</button>
        <?php endif; ?>
        <?php if(!sitetop_is_email_verified($row->ID)): ?>
        <button type="button" class="button button-small" onclick="activateUser(<?php echo $row->ID; ?>,'<?php echo esc_js($row->user_login); ?>',this)" title="Kích hoạt tài khoản (bỏ qua xác nhận email)" style="margin-right:4px;color:#059669;border-color:#059669"><span class="dashicons dashicons-yes" style="vertical-align:middle;font-size:14px;width:14px;height:14px;line-height:14px"></span></button>
        <button type="button" class="button button-small" onclick="resendVerify(<?php echo $row->ID; ?>,'<?php echo esc_js($row->user_login); ?>')" title="Gửi lại email xác nhận" style="background:#f59e0b;color:#fff;border-color:#f59e0b;margin-right:4px"><span class="dashicons dashicons-email" style="vertical-align:middle;font-size:14px;width:14px;height:14px;line-height:14px"></span></button>
        <?php endif; ?>
        <form method="post" style="display:inline;">
            <?php wp_nonce_field('sitetop_customer_action'); ?>
            <input type="hidden" name="target_customer_id" value="<?php echo $row->ID; ?>">
            <?php if($is_banned): ?>
                <button type="submit" name="customer_action" value="unban" class="button button-small button-primary">Bỏ cấm</button>
            <?php else: ?>
                <button type="submit" name="customer_action" value="ban" class="button button-small" onclick="return confirm('Cấm khách hàng này?')">Cấm</button>
            <?php endif; ?>
            <button type="submit" name="customer_action" value="delete" class="button button-small" style="color:#dc3232" onclick="return confirm('Xóa khách hàng <?php echo esc_js($row->user_login); ?>?\nCampaigns sẽ bị hủy, dữ liệu tài chính được giữ lại.')">Xóa</button>
        </form>
    </td>
</tr>
<?php endforeach; endif; ?>
</tbody>
</table></div>

<?php if($total_pages > 1):
    $pag_params = array('page' => 'sitetop-customers');
    if($search) $pag_params['s'] = $search;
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

<div id="editUserModal"></div>
<div id="giaModal"></div>
<div id="lsdnModal"></div>

<script>
var AJAX_URL='<?php echo admin_url("admin-ajax.php"); ?>';
var ADMIN_NONCE='<?php echo wp_create_nonce("sitetop_admin_nonce"); ?>';

function editUserEsc(s){var d=document.createElement('div');d.textContent=s||'';return d.innerHTML;}
function editUserOpen(uid, login, displayName, email, phone){
    var c=document.getElementById('editUserModal');
    var h='<div style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:flex-start;justify-content:center;padding-top:60px" onclick="if(event.target===this)editUserClose()">';
    h+='<div style="background:#fff;border-radius:12px;width:95%;max-width:500px;box-shadow:0 20px 60px rgba(0,0,0,.3)">';
    h+='<div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;background:linear-gradient(135deg,#2563eb,#3b82f6);color:#fff;border-radius:12px 12px 0 0">';
    h+='<h3 style="margin:0;font-size:16px">Sửa thông tin: '+editUserEsc(login)+'</h3>';
    h+='<button onclick="editUserClose()" style="background:rgba(255,255,255,.2);border:none;color:#fff;width:28px;height:28px;border-radius:50%;cursor:pointer;font-size:16px">&times;</button></div>';
    h+='<form id="editUserForm" onsubmit="editUserSubmit(event,'+uid+')" style="padding:20px">';
    h+='<div style="margin-bottom:14px"><label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px">Tên hiển thị</label>';
    h+='<input type="text" name="display_name" required value="'+editUserEsc(displayName)+'" style="width:100%;padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:14px"></div>';
    h+='<div style="margin-bottom:14px"><label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px">Email</label>';
    h+='<input type="email" name="email" required value="'+editUserEsc(email)+'" style="width:100%;padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:14px"></div>';
    h+='<div style="margin-bottom:14px"><label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px">Số điện thoại</label>';
    h+='<input type="text" name="phone" value="'+editUserEsc(phone)+'" style="width:100%;padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:14px"></div>';
    h+='<div style="margin-bottom:16px"><label style="display:block;font-size:13px;font-weight:600;margin-bottom:4px">Mật khẩu mới <span style="color:#6b7280;font-weight:400">(để trống nếu không đổi)</span></label>';
    h+='<input type="password" name="password" minlength="6" autocomplete="new-password" style="width:100%;padding:8px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:14px"></div>';
    h+='<div id="editUserMsg" style="font-size:13px;margin-bottom:10px"></div>';
    h+='<div style="display:flex;gap:8px;justify-content:flex-end">';
    h+='<button type="button" onclick="editUserClose()" class="button">Hủy</button>';
    h+='<button type="submit" class="button button-primary">Lưu</button></div>';
    h+='</form></div></div>';
    c.innerHTML=h;
}
function editUserClose(){document.getElementById('editUserModal').innerHTML='';}

/* ── GIÁ RIÊNG TỪNG KHÁCH HÀNG (08/10/2026) — cùng khuôn modal "Rate riêng" ở tab Người dùng; đơn vị đ/lượt, chưa phụ phí onsite ── */
var GIA_TEN = <?php echo wp_json_encode( function_exists('sitetop_gia_rieng_cac_loai') ? sitetop_gia_rieng_cac_loai() : array() ); ?>;
var GIA_GOC = <?php $_gg = array(); if (function_exists('sitetop_gia_goc')) { foreach (array('keyword_1step','keyword_2step','keyword_nocode','direct_1step','direct_2step','direct_nocode') as $_k) { $_gg[$_k] = (int) sitetop_gia_goc(strpos($_k,'direct_')===0 ? 'traffic_direct' : 'keyword_search', substr($_k, strpos($_k,'_')+1)); } } echo wp_json_encode($_gg); ?>;
function giaTien(n){ n=Number(n)||0; return n.toLocaleString('vi-VN')+'đ'; }
function giaOpen(uid, login, dangCo){
    dangCo = dangCo || {};
    var c=document.getElementById('giaModal');
    var h='<div style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:flex-start;justify-content:center;padding-top:50px;overflow:auto" onclick="if(event.target===this)giaClose()">';
    h+='<div style="background:#fff;border-radius:12px;width:95%;max-width:560px;box-shadow:0 20px 60px rgba(0,0,0,.3);margin-bottom:40px">';
    h+='<div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;background:linear-gradient(135deg,#7c3aed,#a855f7);color:#fff;border-radius:12px 12px 0 0">';
    h+='<h3 style="margin:0;font-size:16px">Giá riêng: '+editUserEsc(login)+'</h3>';
    h+='<button onclick="giaClose()" style="background:rgba(255,255,255,.2);border:none;color:#fff;width:28px;height:28px;border-radius:50%;cursor:pointer;font-size:16px">&times;</button></div>';
    h+='<form id="giaForm" onsubmit="giaSubmit(event,'+uid+')" style="padding:20px">';
    h+='<div style="background:#faf5ff;border:1px solid #e9d5ff;border-radius:8px;padding:10px 12px;margin-bottom:14px;font-size:12.5px;color:#374151">';
    h+='Giá này chỉ áp cho <b>riêng khách hàng này</b> khi tạo hoặc sửa camp từ giờ (đ/lượt, phụ phí onsite vẫn cộng thêm như cũ). ';
    h+='Bỏ trống ô nào thì loại camp đó vẫn theo <b>giá gốc</b> của hệ thống. Camp đã tạo giữ nguyên giá đã chốt; thưởng user không đổi.</div>';
    h+='<table style="width:100%;border-collapse:collapse;font-size:13px">';
    h+='<tr><th style="text-align:left;padding:5px 0;font-size:12px;color:#6b7280">Loại camp</th><th style="text-align:right;padding:5px 8px;font-size:12px;color:#6b7280">Giá gốc</th><th style="text-align:left;padding:5px 0;font-size:12px;color:#6b7280;width:160px">Giá riêng (đ/lượt)</th></tr>';
    Object.keys(GIA_TEN).forEach(function(k){
        var v = dangCo[k] ? dangCo[k] : '';
        h+='<tr><td style="padding:5px 0">'+GIA_TEN[k]+'</td><td style="padding:5px 8px;text-align:right;color:#6b7280">'+giaTien(GIA_GOC[k]||0)+'</td>';
        h+='<td style="padding:5px 0"><input type="number" name="gia_'+k+'" min="0" max="1000000" step="1" value="'+editUserEsc(String(v))+'" placeholder="theo giá gốc" style="width:100%;padding:6px 8px;border:1px solid #d1d5db;border-radius:6px;font-size:13px"></td></tr>';
    });
    h+='</table>';
    h+='<div id="giaMsg" style="font-size:13px;margin:12px 0 10px"></div>';
    h+='<div style="display:flex;gap:8px;justify-content:space-between;align-items:center">';
    h+='<button type="button" onclick="giaXoaHet()" class="button" style="color:#dc2626">Bỏ hết, về giá gốc</button>';
    h+='<span><button type="button" onclick="giaClose()" class="button">Hủy</button> <button type="submit" class="button button-primary">Lưu</button></span></div>';
    h+='</form></div></div>';
    c.innerHTML=h;
}
/* ── LỊCH SỬ ĐĂNG NHẬP (16/11/2026) — includes/lich-su-dang-nhap.php; ghi từ 16/11/2026, tối đa 200 lượt gần nhất ── */
function lsdnClose(){ document.getElementById('lsdnModal').innerHTML=''; }
function lsdnNgay(t){ var m=/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})/.exec(t||''); return m ? m[3]+'/'+m[2]+'/'+m[1]+' '+m[4]+':'+m[5]+':'+m[6] : editUserEsc(t||''); }
function lsdnOpen(uid, login){
    var c=document.getElementById('lsdnModal');
    var h='<div style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:flex-start;justify-content:center;padding-top:50px;overflow:auto" onclick="if(event.target===this)lsdnClose()">';
    h+='<div style="background:#fff;border-radius:12px;width:95%;max-width:720px;box-shadow:0 20px 60px rgba(0,0,0,.3);margin-bottom:40px">';
    h+='<div style="display:flex;align-items:center;justify-content:space-between;padding:16px 20px;background:linear-gradient(135deg,#0f766e,#14b8a6);color:#fff;border-radius:12px 12px 0 0">';
    h+='<h3 style="margin:0;font-size:16px;color:#fff">Lịch sử đăng nhập: '+editUserEsc(login)+' <span id="lsdnTT" style="font-size:12.5px;font-weight:600;background:rgba(255,255,255,.2);padding:3px 9px;border-radius:999px;margin-left:6px"></span></h3>';
    h+='<button onclick="lsdnClose()" style="background:rgba(255,255,255,.2);border:none;color:#fff;width:28px;height:28px;border-radius:50%;cursor:pointer;font-size:16px">&times;</button></div>';
    h+='<div id="lsdnBody" style="padding:16px 20px;font-size:13px;color:#6b7280">Đang tải...</div></div></div>';
    c.innerHTML=h;
    var fd=new FormData(); fd.append('action','sitetop_admin_lich_su_dn'); fd.append('nonce',ADMIN_NONCE); fd.append('user_id',uid);
    fetch(AJAX_URL,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
        var b=document.getElementById('lsdnBody'); if(!b) return;
        if(!r.success){ b.style.color='#dc2626'; b.textContent='Lỗi: '+(r.data||'Không tải được'); return; }
        var ds=r.data.ds||[];
        var tt=document.getElementById('lsdnTT'); if(tt){ tt.innerHTML = r.data.online ? '● Online' : ('○ Offline'+(r.data.cuoi?' · lần cuối '+lsdnNgay(r.data.cuoi):'')); }
        if(!ds.length){ b.innerHTML='Chưa có lần đăng nhập nào được ghi. <span style="color:#9ca3af">(Hệ thống bắt đầu ghi từ 16/11/2026.)</span>'; return; }
        var x='<div style="margin-bottom:10px;color:#374151">'+ds.length+' lượt gần nhất · <b>'+(r.data.so_ip||0)+'</b> IP khác nhau <span style="color:#9ca3af">(mỗi lượt = từ lúc vào đến lần tải trang cuối, cách nhau ≥ 30 phút hoặc đổi IP/thiết bị là lượt mới; lưu tối đa '+(r.data.toi_da||200)+' lượt, ghi từ 16/11/2026)</span></div>';
        x+='<div style="max-height:60vh;overflow:auto;border:1px solid #e5e7eb;border-radius:8px"><table style="width:100%;border-collapse:collapse;font-size:13px">';
        x+='<thead><tr style="background:#f9fafb;position:sticky;top:0"><th style="text-align:left;padding:8px 10px">Vào lúc</th><th style="text-align:left;padding:8px 10px">Đến</th><th style="text-align:left;padding:8px 10px">IP</th><th style="text-align:left;padding:8px 10px">Thiết bị</th><th style="text-align:left;padding:8px 10px">Loại</th></tr></thead><tbody>';
        ds.forEach(function(d){
            x+='<tr style="border-top:1px solid #f3f4f6'+(d.admin?';background:#fffbeb':'')+'"><td style="padding:7px 10px;white-space:nowrap">'+lsdnNgay(d.t)+'</td>';
            x+='<td style="padding:7px 10px;white-space:nowrap;color:#6b7280">'+(d.c&&d.c!==d.t?(d.c.slice(0,10)===d.t.slice(0,10)?lsdnNgay(d.c).slice(11):lsdnNgay(d.c)):'—')+'</td>';
            x+='<td style="padding:7px 10px;font-family:monospace">'+editUserEsc(d.ip)+'</td>';
            x+='<td style="padding:7px 10px" title="'+editUserEsc(d.ua).replace(/"/g,'&quot;')+'">'+editUserEsc(d.tb)+'</td>';
            x+='<td style="padding:7px 10px;white-space:nowrap'+(d.admin?';color:#92400e':(d.k==='dn'?';color:#0f766e;font-weight:600':''))+'">'+(d.admin?'Admin '+editUserEsc(d.admin)+' đăng nhập hộ':(d.k==='dn'?'Đăng nhập':'Truy cập'))+'</td></tr>';
        });
        b.innerHTML=x+'</tbody></table></div>';
    }).catch(function(){ var b=document.getElementById('lsdnBody'); if(b){ b.style.color='#dc2626'; b.textContent='Lỗi kết nối'; } });
}
function giaXoaHet(){ document.querySelectorAll('#giaForm input[type=number]').forEach(function(o){ o.value=''; }); }
function giaClose(){ document.getElementById('giaModal').innerHTML=''; }
function tuDuyetDoi(b, uid){ /* Tự duyệt camp theo khách (10/12/2026) — lưu ngay, không tải lại trang */
    var bat = b.getAttribute('data-bat')==='1' ? 0 : 1;
    if(!confirm(bat ? 'BẬT tự động duyệt camp cho khách này? Camp khách tạo sẽ chạy ngay, không chờ admin duyệt.' : 'TẮT tự động duyệt? Camp mới của khách này sẽ phải chờ admin duyệt.')) return;
    b.disabled=true; var fd=new FormData(); fd.append('action','sitetop_admin_tu_duyet'); fd.append('nonce',ADMIN_NONCE); fd.append('user_id',uid); fd.append('bat',bat);
    fetch(AJAX_URL,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
        b.disabled=false; if(!r.success){ alert('Lỗi: '+(r.data||'Không lưu được')); return; }
        var on=r.data&&r.data.bat?1:0; b.setAttribute('data-bat',on); b.textContent=on?'Tự duyệt: BẬT':'Tự duyệt: TẮT';
        b.style.color=on?'#059669':'#6b7280'; b.style.borderColor=on?'#6ee7b7':'';
    }).catch(function(){ b.disabled=false; alert('Lỗi kết nối'); });
}
function giaSubmit(e, uid){
    e.preventDefault();
    var form=e.target, msg=document.getElementById('giaMsg'), btn=form.querySelector('button[type=submit]');
    btn.disabled=true; btn.textContent='Đang lưu...';
    var fd=new FormData(form); fd.append('action','sitetop_admin_gia_rieng'); fd.append('nonce',ADMIN_NONCE); fd.append('user_id',uid);
    fetch(AJAX_URL,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(r){
        if(r.success){ msg.style.color='#059669'; msg.textContent=(r.data&&r.data.tin)?r.data.tin+' Đang tải lại...':'Đã lưu.'; setTimeout(function(){location.reload();},900); }
        else{ btn.disabled=false; btn.textContent='Lưu'; msg.style.color='#dc2626'; msg.textContent='Lỗi: '+(r.data||'Không lưu được'); }
    }).catch(function(){ btn.disabled=false; btn.textContent='Lưu'; msg.style.color='#dc2626'; msg.textContent='Lỗi kết nối'; });
}
function editUserSubmit(e, uid){
    e.preventDefault();
    var form=e.target;
    var msg=document.getElementById('editUserMsg');
    var btn=form.querySelector('button[type=submit]');
    btn.disabled=true;btn.textContent='Đang lưu...';
    var fd=new FormData(form);
    fd.append('action','sitetop_admin_edit_user');
    fd.append('nonce',ADMIN_NONCE);
    fd.append('user_id',uid);
    fetch(AJAX_URL,{method:'POST',body:fd,credentials:'same-origin'})
    .then(function(r){return r.json()})
    .then(function(r){
        if(r.success){msg.style.color='#059669';msg.textContent='Đã lưu. Đang tải lại...';setTimeout(function(){location.reload();},600);}
        else{btn.disabled=false;btn.textContent='Lưu';msg.style.color='#dc2626';msg.textContent='Lỗi: '+(r.data||'Không thể cập nhật');}
    })
    .catch(function(){btn.disabled=false;btn.textContent='Lưu';msg.style.color='#dc2626';msg.textContent='Lỗi kết nối';});
}

function activateUser(uid, name, btn){
    if(!confirm('Kích hoạt tài khoản "'+name+'" mà không cần xác nhận email?')) return;
    btn.disabled=true;
    var fd=new FormData();
    fd.append('action','sitetop_admin_activate_user');
    fd.append('nonce',ADMIN_NONCE);
    fd.append('user_id',uid);
    fetch(AJAX_URL,{method:'POST',body:fd,credentials:'same-origin'})
    .then(function(r){return r.json()})
    .then(function(r){
        if(r.success){location.reload();}
        else{alert(r.data||'Lỗi');btn.disabled=false;}
    })
    .catch(function(){alert('Lỗi kết nối');btn.disabled=false;});
}

function activateCustomer(uid, name, btn){
    if(!confirm('Kích hoạt tài khoản khách hàng "'+name+'"? Khách sẽ vào được dashboard ngay.')) return;
    btn.disabled=true;
    var fd=new FormData();
    fd.append('action','sitetop_admin_activate_user');
    fd.append('nonce',ADMIN_NONCE);
    fd.append('user_id',uid);
    fetch(AJAX_URL,{method:'POST',body:fd,credentials:'same-origin'})
    .then(function(r){return r.json()})
    .then(function(r){
        if(r.success){location.reload();}
        else{alert(r.data||'Lỗi');btn.disabled=false;}
    })
    .catch(function(){alert('Lỗi kết nối');btn.disabled=false;});
}

function resendVerify(uid, name){
    if(!confirm('Gửi lại email xác nhận cho "'+name+'"?')) return;
    var fd=new FormData();
    fd.append('action','sitetop_admin_resend_verification');
    fd.append('nonce',ADMIN_NONCE);
    fd.append('user_id',uid);
    fetch(AJAX_URL,{method:'POST',body:fd,credentials:'same-origin'})
    .then(function(r){return r.json()})
    .then(function(r){
        if(r.success) alert('Đã gửi lại email xác nhận cho "'+name+'"');
        else alert('Lỗi: '+(r.data||'Không thể gửi'));
    }).catch(function(){alert('Lỗi kết nối');});
}

function loginAsCustomer(uid, name){
    if(!confirm('Đăng nhập với tư cách khách hàng "'+name+'"?')) return;
    var fd=new FormData();
    fd.append('action','sitetop_admin_login_as_user');
    fd.append('nonce','<?php echo wp_create_nonce("sitetop_admin_nonce"); ?>');
    fd.append('user_id',uid);
    fetch('<?php echo admin_url("admin-ajax.php"); ?>',{method:'POST',body:fd,credentials:'same-origin'})
    .then(function(r){return r.json()})
    .then(function(r){
        if(r.success) window.open(r.data.redirect||'<?php echo home_url(); ?>','_blank');
        else alert(r.data||'Lỗi');
    });
}
</script>
</div>
