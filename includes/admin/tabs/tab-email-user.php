<?php
/**
 * Admin: Gửi email hàng loạt cho User (nhà xuất bản). Logic ở includes/email-hang-loat.php.
 */
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! current_user_can( 'manage_options' ) ) return;

$ehl_bao = ''; $ehl_loi = '';
$ehl_tieu = ''; $ehl_noi = '';
if ( isset( $_POST['ehl_action'] ) && wp_verify_nonce( $_POST['_wpnonce'] ?? '', 'sitetop_ehl' ) ) {
    $act      = sanitize_key( $_POST['ehl_action'] );
    $ehl_tieu = wp_unslash( (string) ( $_POST['ehl_tieu_de'] ?? '' ) );
    $ehl_noi  = wp_unslash( (string) ( $_POST['ehl_noi_dung'] ?? '' ) );
    if ( $act === 'gui_thu' ) {
        $me = wp_get_current_user();
        if ( trim( $ehl_tieu ) === '' || trim( $ehl_noi ) === '' ) {
            $ehl_loi = 'Cần nhập tiêu đề và nội dung.';
        } else {
            list( $t, $html ) = sitetop_ehl_dung_email( wp_strip_all_tags( $ehl_tieu ), $ehl_noi, $me );
            $ok = wp_mail( $me->user_email, '[GỬI THỬ] ' . $t, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
            sitetop_ehl_cong_hom_nay( 1 );
            if ( $ok ) $ehl_bao = 'Đã gửi thử tới ' . $me->user_email . '. Kiểm tra hộp thư (cả mục Spam).';
            else       $ehl_loi = 'Gửi thử thất bại — xem nhật ký WP Mail SMTP.';
        }
    } elseif ( $act === 'gui_tat_ca' ) {
        $r = sitetop_ehl_tao_dot( $ehl_tieu, $ehl_noi );
        if ( is_wp_error( $r ) ) $ehl_loi = $r->get_error_message();
        else {
            sitetop_ehl_hen_lo_dau();
            $ehl_bao = 'Đã tạo đợt gửi cho ' . number_format_i18n( $r['tong'] ) . ' user. Hệ thống đang gửi dần.';
            $ehl_tieu = $ehl_noi = '';
        }
    } elseif ( $act === 'dung' ) {
        $ehl_bao = sitetop_ehl_dung_dot() ? 'Đã dừng đợt gửi. Những user chưa tới lượt sẽ không nhận.' : 'Không có đợt nào đang gửi.';
    } elseif ( $act === 'luu_han' ) {
        sitetop_update_option( 'ehl_toi_da_ngay', max( 0, min( 5000, (int) ( $_POST['ehl_toi_da_ngay'] ?? SITETOP_EHL_MAC_DINH_NGAY ) ) ) );
        $ehl_bao = 'Đã lưu hạn mức mỗi ngày.';
    }
}

$so_nhan  = count( sitetop_ehl_ds_nguoi_nhan() );
$han      = sitetop_ehl_han_ngay();
$hom_nay  = sitetop_ehl_da_gui_hom_nay();
$dot      = get_option( SITETOP_EHL_DOT );
$dot      = is_array( $dot ) ? $dot : null;
$ls       = get_option( SITETOP_EHL_LS, array() );
$ngay_can = $han > 0 ? (int) ceil( $so_nhan / $han ) : 0;
?>
<div class="wrap" id="st-ehl">
<style>
#st-ehl{max-width:980px}
#st-ehl h1{margin-bottom:6px}
.ehl-sub{color:#64748B;margin:0 0 16px}
.ehl-card{background:#fff;border:1px solid #E2E8F0;border-radius:12px;padding:18px 20px;margin-bottom:16px}
.ehl-card h3{margin:0 0 12px;font-size:15px}
.ehl-stats{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:16px}
.ehl-stat{background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:12px 14px}
.ehl-stat b{display:block;font-size:20px;color:#0F172A}
.ehl-stat span{font-size:12px;color:#64748B}
.ehl-f label{display:block;font-weight:600;margin:10px 0 6px}
.ehl-f input[type=text],.ehl-f textarea{width:100%;padding:10px 12px;border:1px solid #CBD5E1;border-radius:8px;font-size:14px;font-family:inherit}
#st-ehl .ehl-f textarea{min-height:240px!important;height:auto;line-height:1.6;resize:vertical}
.ehl-hint{font-size:12px;color:#64748B;margin-top:6px}
.ehl-btns{display:flex;gap:10px;flex-wrap:wrap;margin-top:14px}
.ehl-btn{padding:10px 18px;border-radius:8px;border:1px solid #CBD5E1;background:#fff;font-weight:700;cursor:pointer;font-size:13px}
.ehl-btn.pri{background:#2563EB;border-color:#2563EB;color:#fff}
.ehl-btn.red{background:#fff;border-color:#FCA5A5;color:#B91C1C}
.ehl-bar{height:10px;background:#E2E8F0;border-radius:99px;overflow:hidden;margin:10px 0 6px}
.ehl-bar i{display:block;height:100%;background:linear-gradient(90deg,#38BDF8,#2563EB)}
.ehl-tbl{width:100%;border-collapse:collapse;font-size:13px}
.ehl-tbl th,.ehl-tbl td{padding:8px 10px;border-bottom:1px solid #EEF2F7;text-align:left;vertical-align:top}
.ehl-tbl th{font-size:11px;text-transform:uppercase;color:#64748B;letter-spacing:.05em}
.ehl-ok{color:#047857;font-weight:700}.ehl-stop{color:#B45309;font-weight:700}
@media(max-width:700px){.ehl-stats{grid-template-columns:1fr}.ehl-btn{flex:1 1 100%}}
</style>

<h1>Gửi email cho User</h1>
<p class="ehl-sub">Gửi một thông báo (tăng rate, khuyến mãi, bảo trì…) tới email của toàn bộ User (nhà xuất bản). Không gửi cho khách hàng, admin hay tài khoản bị khoá.</p>

<?php if ( $ehl_bao ) : ?><div class="notice notice-success"><p><?php echo esc_html( $ehl_bao ); ?></p></div><?php endif; ?>
<?php if ( $ehl_loi ) : ?><div class="notice notice-error"><p><?php echo esc_html( $ehl_loi ); ?></p></div><?php endif; ?>

<div class="ehl-stats">
    <div class="ehl-stat"><b><?php echo number_format_i18n( $so_nhan ); ?></b><span>User sẽ nhận</span></div>
    <div class="ehl-stat"><b><?php echo number_format_i18n( $hom_nay ); ?> / <?php echo number_format_i18n( $han ); ?></b><span>Đã gửi hôm nay / hạn mức ngày</span></div>
    <div class="ehl-stat"><b><?php echo $ngay_can ? '~' . $ngay_can . ' ngày' : '—'; ?></b><span>Thời gian gửi hết một đợt</span></div>
</div>

<?php if ( $dot ) :
    $pct = $dot['tong'] ? round( ( $dot['da_gui'] + $dot['loi'] ) / $dot['tong'] * 100 ) : 0; ?>
<div class="ehl-card">
    <h3>Đợt đang gửi: <?php echo esc_html( $dot['tieu_de'] ); ?></h3>
    <div class="ehl-bar"><i style="width:<?php echo (int) $pct; ?>%"></i></div>
    <div><?php echo number_format_i18n( $dot['da_gui'] ); ?> đã gửi · <?php echo number_format_i18n( $dot['loi'] ); ?> lỗi · còn <?php echo number_format_i18n( count( (array) $dot['hang_doi'] ) ); ?> / <?php echo number_format_i18n( $dot['tong'] ); ?> (<?php echo (int) $pct; ?>%) — tạo lúc <?php echo esc_html( $dot['tao_luc'] ); ?></div>
    <div class="ehl-hint">Hệ thống gửi tối đa <?php echo SITETOP_EHL_MOI_LUOT; ?> email mỗi 5 phút và <?php echo number_format_i18n( $han ); ?> email mỗi ngày, hết hạn mức thì sang ngày sau gửi tiếp. Tải lại trang để xem tiến độ mới.</div>
    <form method="post" class="ehl-btns" onsubmit="return confirm('Dừng đợt gửi này? Những user chưa tới lượt sẽ KHÔNG nhận email.')">
        <?php wp_nonce_field( 'sitetop_ehl' ); ?>
        <button class="ehl-btn red" name="ehl_action" value="dung">Dừng đợt gửi</button>
    </form>
</div>
<?php endif; ?>

<div class="ehl-card ehl-f">
    <h3>Soạn email</h3>
    <form method="post" id="ehlForm">
        <?php wp_nonce_field( 'sitetop_ehl' ); ?>
        <label for="ehl_tieu_de">Tiêu đề</label>
        <input type="text" id="ehl_tieu_de" name="ehl_tieu_de" maxlength="150" value="<?php echo esc_attr( $ehl_tieu ); ?>" placeholder="VD: SiteTop tăng rate từ hôm nay">
        <label for="ehl_noi_dung">Nội dung</label>
        <textarea id="ehl_noi_dung" name="ehl_noi_dung" rows="12" placeholder="Xin chào {ten},&#10;&#10;Từ ngày ... SiteTop tăng rate lên ..."><?php echo esc_textarea( $ehl_noi ); ?></textarea>
        <div class="ehl-hint">Xuống dòng là tự thành đoạn. Gõ <b>{ten}</b> để chèn tên user. Được dùng thẻ HTML cơ bản: &lt;b&gt;, &lt;i&gt;, &lt;a href="..."&gt;. Email tự có nút "Vào bảng điều khiển" ở cuối.</div>
        <div class="ehl-btns">
            <button class="ehl-btn" name="ehl_action" value="gui_thu">Gửi thử tới email của tôi</button>
            <button class="ehl-btn pri" name="ehl_action" value="gui_tat_ca" <?php disabled( (bool) $dot ); ?>
                onclick="return confirm('Gửi email này tới <?php echo (int) $so_nhan; ?> user? Đã gửi thử và kiểm tra nội dung chưa?')">Gửi tới <?php echo number_format_i18n( $so_nhan ); ?> user</button>
        </div>
        <?php if ( $dot ) : ?><div class="ehl-hint" style="color:#B45309">Đang có đợt gửi chưa xong — chờ gửi hết hoặc bấm "Dừng đợt gửi" rồi mới tạo đợt mới.</div><?php endif; ?>
    </form>
</div>

<div class="ehl-card ehl-f">
    <h3>Hạn mức mỗi ngày</h3>
    <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
        <?php wp_nonce_field( 'sitetop_ehl' ); ?>
        <div><label for="ehl_toi_da_ngay" style="margin-top:0">Số email hàng loạt tối đa mỗi ngày</label>
        <input type="number" id="ehl_toi_da_ngay" name="ehl_toi_da_ngay" min="0" max="5000" value="<?php echo (int) $han; ?>" style="width:140px;padding:9px 10px;border:1px solid #CBD5E1;border-radius:8px"></div>
        <button class="ehl-btn" name="ehl_action" value="luu_han">Lưu</button>
    </form>
    <div class="ehl-hint">sitetop.net và sitetop.one dùng <b>chung một tài khoản Brevo</b>: gói miễn phí 300 email/ngày cho CẢ HAI site (gồm email xác nhận đăng ký, rút tiền, duyệt nguồn…). Mặc định .net 150 + .one 50 = 200, chừa ~100 cho email hệ thống. Tăng số ở site này thì nên giảm ở site kia; nâng gói Brevo thì tăng thoải mái.</div>
</div>

<div class="ehl-card">
    <h3>Lịch sử gửi</h3>
    <?php if ( ! $ls ) : ?>
        <i style="color:#94A3B8">Chưa có đợt nào.</i>
    <?php else : ?>
    <table class="ehl-tbl">
        <thead><tr><th>Tiêu đề</th><th>Kết quả</th><th>Tạo lúc</th><th>Kết thúc</th></tr></thead>
        <tbody>
        <?php foreach ( (array) $ls as $d ) : ?>
            <tr>
                <td><?php echo esc_html( $d['tieu_de'] ?? '' ); ?></td>
                <td>
                    <?php if ( ( $d['trang_thai'] ?? '' ) === 'xong' ) : ?><span class="ehl-ok">Xong</span>
                    <?php else : ?><span class="ehl-stop">Đã dừng</span> (bỏ <?php echo (int) ( $d['con_lai'] ?? 0 ); ?>)<?php endif; ?>
                    — <?php echo number_format_i18n( (int) ( $d['da_gui'] ?? 0 ) ); ?>/<?php echo number_format_i18n( (int) ( $d['tong'] ?? 0 ) ); ?> gửi được, <?php echo (int) ( $d['loi'] ?? 0 ); ?> lỗi
                </td>
                <td><?php echo esc_html( $d['tao_luc'] ?? '' ); ?></td>
                <td><?php echo esc_html( $d['xong_luc'] ?? '' ); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
</div>
