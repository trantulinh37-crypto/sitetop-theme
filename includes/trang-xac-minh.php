<?php
/**
 * TRANG CỔNG "XÁC MINH TÀI KHOẢN" — user mới đăng ký, chưa được duyệt nguồn.
 *
 * Chủ site chốt 06/10/2026: duyệt rồi mới được vào hệ thống. Nên đây là trang ĐỘC LẬP,
 * page-user-dashboard.php include rồi exit — không render dashboard phía sau (ẩn bằng CSS
 * thì mở F12 vẫn đọc được số dư, danh sách link, rate).
 *
 * Duyệt xong user đi thẳng vào dashboard và thấy lại ô "Nguồn file gốc" như cũ để thêm /
 * xoá nguồn khi đổi nguồn — phần đó KHÔNG đụng tới.
 *
 * Biến nhận từ template gọi: $xm_items, $xm_tg, $xm_cho, $xm_nonce.
 */
if ( ! defined( 'ABSPATH' ) ) exit;
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Xác minh tài khoản - <?php bloginfo( 'name' ); ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<?php wp_head(); ?>
<style>
:root{--p:#2F5E96;--pl:#4E80B4;--card:#fff;--dark:#0A1633;--brd:#DFE5F3;--err:#E0364B;--am:#9a6b12;--amb:#fdf3e2;--amv:#f0dcb4}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Inter',-apple-system,"Segoe UI",Roboto,sans-serif;background:#2b3444;color:var(--dark);line-height:1.6;
     min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px 14px}
/* Thu gọn thẻ (chủ site 06/10/2026: "thu nhỏ lại tab thông báo") — KHÔNG dùng ký tự emoji trong trang: wp-emoji
   đổi nó thành <img> và ở đây ảnh bị phóng to như cái logo. Chặn thêm bằng CSS phòng emoji lọt từ nội dung user. */
.xm-wrap{width:100%;max-width:470px}
.xm-card img.emoji{width:1em!important;height:1em!important;vertical-align:-.1em}
.xm-card{background:var(--card);border-radius:16px;overflow:hidden;border-left:5px solid var(--p);box-shadow:0 18px 50px rgba(0,0,0,.28)}
.xm-card.cho{border-left-color:#d9a441}
.xm-h{display:flex;align-items:center;gap:12px;padding:13px 16px;border-bottom:1px solid var(--brd)}
.xm-ic{flex:none;width:42px;height:42px;border-radius:11px;background:#eef3fb;color:var(--p);display:flex;align-items:center;justify-content:center}
.xm-card.cho .xm-ic{background:var(--amb);color:var(--am)}
.xm-ht{flex:1;min-width:0;container-type:inline-size}
.xm-ht b{display:block;font-size:16px;line-height:1.3;color:var(--dark)}
.xm-ht span{display:block;font-size:min(12.5px,calc(100cqw / 20.4));color:#6b7280;white-space:nowrap}   /* 1 dòng mọi màn (02/12/2026): chữ co theo ô */
.xm-step{flex:none;font-size:11.5px;font-weight:600;padding:5px 11px;border-radius:999px;background:#eef3fb;color:var(--p);border:1px solid #d6e3f5;white-space:nowrap}
.xm-card.cho .xm-step{background:var(--amb);color:var(--am);border-color:var(--amv)}
.xm-b{padding:16px}
/* Dải rate thưởng (06/10/2026): user thấy ngay mình sẽ nhận bao nhiêu — theo rate riêng nếu admin đã đặt. */
.xm-acc{margin:0 0 12px;padding:8px 12px;background:#f5f8fd;border:1px solid var(--brd);border-left:3px solid var(--p);border-radius:10px;display:flex;flex-wrap:wrap;align-items:baseline;column-gap:8px;row-gap:1px}
.xm-acc-l{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:#6b7280}
.xm-acc-e{font-size:14px;color:var(--dark);word-break:break-all}
.xm-rate{margin:0 0 14px;padding:10px 12px;background:#f3fbf7;border:1px solid #cfead9;border-left:3px solid #00A96E;border-radius:10px}
.xm-rate-h{font-size:12px;font-weight:700;color:#065f46;letter-spacing:.3px;margin-bottom:7px}
.xm-rate-h span{font-weight:500;color:#6b7280;letter-spacing:0}
.xm-rate-l{display:grid;grid-template-columns:repeat(2,1fr);gap:7px}
.xm-rate-i{background:#fff;border:1px solid #e3efe8;border-radius:8px;padding:7px 9px;min-width:0}
.xm-rate-i span{display:block;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:#6b7280}
.xm-rate-i b{display:block;margin-top:2px;font-size:14px;color:#00A96E;white-space:nowrap}
.xm-rate-i b em{font-style:normal;font-size:11px;font-weight:600;color:#6b7280}
@media(max-width:560px){.xm-rate-l{grid-template-columns:1fr}.xm-rate-i{display:flex;justify-content:space-between;align-items:baseline}}
.xm-note{display:flex;gap:10px;background:#eef3fb;border-left:4px solid var(--p);border-radius:9px;padding:11px 13px;font-size:13.5px;line-height:1.55;color:#33415a;margin-bottom:14px}
.xm-note svg{flex:none;margin-top:3px}
.xm-lb{display:block;font-size:12.5px;font-weight:700;letter-spacing:.5px;color:#4b5563;margin-bottom:9px}
.xm-lb i{color:var(--err);font-style:normal}
.xm-ta{width:100%;min-height:200px;border:1.5px solid var(--p);border-radius:11px;padding:14px 15px;font:inherit;font-size:15px;line-height:1.75;resize:vertical;color:var(--dark)}
.xm-ta:focus{outline:2px solid #cfe0f3;outline-offset:1px}
.xm-hint{font-size:13px;color:#6b7280;margin:8px 2px 18px}
.xm-btn{width:100%;border:0;border-radius:11px;background:var(--p);color:#fff;font-size:16px;font-weight:600;padding:16px;cursor:pointer}
.xm-btn:hover{background:#27507f}
.xm-btn:disabled{opacity:.6;cursor:default}
.xm-msg{font-size:13.5px;margin-top:11px;min-height:19px}
.xm-wait{text-align:center;padding:2px 0 0}
.xm-wait b{display:block;font-size:16px;color:var(--dark);margin-bottom:6px}
/* Dòng thông báo để ĐỎ — chủ site chốt 06/10, cho user đọc là thấy ngay việc phải làm. */
.xm-wait p{font-size:13.5px;color:var(--err);font-weight:500;line-height:1.6;margin:0 auto 12px;max-width:420px}
.xm-tg{display:block;background:#f6f7f9;border:1px solid var(--brd);border-radius:10px;padding:10px 12px;font-size:14px;color:var(--p);text-decoration:none;word-break:break-all;margin-bottom:11px}
.xm-wbtn{display:inline-block;border:1px solid var(--amv);background:var(--amb);color:var(--am);border-radius:999px;padding:7px 16px;font-size:13px;font-weight:600}
.xm-ds{text-align:left;margin-top:12px;padding:11px 13px;background:#f9fafb;border:1px solid var(--brd);border-radius:10px}
.xm-ds b{display:block;font-size:11.5px;font-weight:700;letter-spacing:.4px;color:#4b5563;margin-bottom:6px}
.xm-ds div{font-size:13.5px;color:var(--dark);padding:3px 0;word-break:break-all}
.xm-f{display:flex;justify-content:space-between;align-items:center;padding:10px 16px;border-top:1px solid var(--brd);font-size:12.5px}
.xm-f a{color:var(--p);text-decoration:none}
.xm-f span{color:#9ca3af}
.xm-f{gap:10px;flex-wrap:wrap}
.xm-f{container-type:inline-size}
/* MỘT DÒNG mọi cỡ màn (chủ site 02/12/2026): chữ co theo bề rộng khung (cqw), tối đa 13.5px; bỏ "Hỗ trợ 24/7". */
.xm-f a.xm-tg-ht{display:flex;align-items:center;gap:8px;width:100%;font-size:min(13.5px,calc((100cqw - 40px) / 24.7));font-weight:600;color:#1c7ed6;line-height:1.35;white-space:nowrap}
.xm-f a.xm-tg-ht:hover .xm-tg-txt{text-decoration:underline}
.xm-tg-ic{width:30px;height:30px;flex:none;display:block;border-radius:8px;box-shadow:0 2px 6px rgba(34,158,217,.35)}
.xm-f .xm-tg-txt{color:inherit}
@media(max-width:560px){.xm-f a.xm-tg-ht{gap:7px;font-size:min(13.5px,calc((100cqw - 34px) / 24.7))}.xm-tg-ic{width:26px;height:26px;border-radius:7px}}
.xm-out{text-align:center;margin-top:16px;font-size:13.5px}
.xm-out a{color:#c6d2e4;text-decoration:none}
.xm-out a:hover{color:#fff}
@media(max-width:560px){.xm-h{padding:12px 12px;gap:8px}.xm-b{padding:14px}.xm-ic{width:32px;height:32px}.xm-ht b{font-size:15px}.xm-step{font-size:10.5px;padding:3px 7px}}
</style>
</head>
<body>
<div class="xm-wrap">
<div class="xm-card<?php echo $xm_cho ? ' cho' : ''; ?>">
    <div class="xm-h">
        <div class="xm-ic">
        <?php if ( $xm_cho ) : ?>
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 22h14M5 2h14M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22M7 2v4.172a2 2 0 0 0 .586 1.414L12 12l4.414-4.414A2 2 0 0 0 17 6.172V2"/></svg>
        <?php else : ?>
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
        <?php endif; ?>
        </div>
        <div class="xm-ht">
            <b><?php echo $xm_cho ? 'Đang chờ xét duyệt' : 'Xác minh tài khoản'; ?></b>
            <span><?php echo $xm_cho ? 'Admin sẽ xác minh trong thời gian sớm nhất' : 'Khai báo nguồn traffic để bắt đầu sử dụng'; ?></span>
        </div>
        <div class="xm-step"><?php echo $xm_cho ? 'Đang duyệt' : 'Bước 1/2'; ?></div>
    </div>

    <div class="xm-b">
    <?php
    /* 02/12/2026 chủ site: hiện email của user để khi user chụp màn hình gửi qua Telegram, admin biết ngay là tài khoản nào. */
    $xm_u = wp_get_current_user();
    if ( $xm_u && $xm_u->ID ) : ?>
        <div class="xm-acc">
            <span class="xm-acc-l">Tài khoản</span>
            <b class="xm-acc-e"><?php echo esc_html( $xm_u->user_email ); ?></b>
        </div>
    <?php endif; ?>
    <?php if ( ! empty( $xm_rate ) ) : ?>
        <div class="xm-rate">
            <?php
            /* CHỈ MỘT MỨC: mức CAO NHẤT — chủ site 08/10/2026: "Chỉ cần thông báo 1 mục
               rate cao nhất thôi". Bày đủ ba loại nhiệm vụ làm người mới phải tự so, mà
               con số thấp nhất lại là con số họ nhớ. Lấy max trên chính dải rate của tài
               khoản này, nên ai được đặt rate riêng cao hơn thì thấy đúng số của mình. */
            $xm_cao = null;
            foreach ( $xm_rate as $xm_r ) {
                if ( $xm_cao === null || (float) $xm_r['gia'] > (float) $xm_cao['gia'] ) $xm_cao = $xm_r;
            }
            /* Mức rút tối thiểu đọc từ ĐÚNG cài đặt đang chạy, không ghi số cứng: đổi mốc
               trong trang Cài đặt là dòng này đổi theo. */
            $xm_min = ! empty( $xm_usd )
                ? (float) sitetop_get_option( 'min_withdrawal_usd', 4.55 )
                : (float) sitetop_get_option( 'min_withdrawal', 50000 );
            ?>
            <div class="xm-rate-h">RATE THƯỞNG HIỆN TẠI<?php if ( ! empty( $xm_cao['rieng'] ) ) : ?> <span>· mức riêng cho tài khoản bạn</span><?php endif; ?></div>
            <div class="xm-rate-l">
                <div class="xm-rate-i"><span>Rate thưởng</span><b><?php echo sitetop_format_tien_user( $xm_cao['gia'] ); ?><?php if ( ! empty( $xm_usd ) ) : ?> <em>/ 1.000 view</em><?php endif; ?></b></div>
                <div class="xm-rate-i"><span>Min pay</span><b><?php echo sitetop_format_tien_user( $xm_min ); ?></b></div>
            </div>
        </div>
    <?php endif; ?>
    <?php if ( ! $xm_cho ) : ?>
        <div class="xm-note">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01" stroke-linecap="round"/></svg>
            <span>Để sử dụng hệ thống, bạn cần khai báo nguồn traffic. Nếu có nhiều nguồn, hãy xuống dòng để liệt kê từng nguồn.</span>
        </div>
        <label class="xm-lb" for="xmTa">NGUỒN VIEW / TRAFFIC <i>*</i></label>
        <textarea id="xmTa" class="xm-ta" maxlength="2000" placeholder="VD:&#10;YouTube → Link kênh&#10;TikTok → Link kênh&#10;Nguồn web → Link&#10;Nguồn nhóm → Link&#10;(Lưu ý hãy ghi chú cụ thể)"></textarea>
        <div class="xm-hint">Mỗi nguồn một dòng · Tối đa 2000 ký tự</div>
        <button type="button" class="xm-btn" id="xmBtn">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:7px"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>
            Gửi yêu cầu xác minh
        </button>
        <div class="xm-msg" id="xmMsg"></div>
    <?php else : ?>
        <div class="xm-wait">
            <?php /* Bỏ biểu tượng đồng hồ cát to (chủ site 06/10/2026) — vào thẳng dòng chữ. */ ?>
            <b>Yêu cầu đang được xử lý</b>
            <p>Bạn đã đăng ký nguồn View Nhiệm Vụ bên dưới. Hãy liên hệ Admin Gửi Email để được xác minh nhanh hơn.</p>
            <a class="xm-tg" href="https://t.me/<?php echo esc_attr( $xm_tg ); ?>" target="_blank" rel="noopener">https://t.me/<?php echo esc_html( $xm_tg ); ?></a>
            <div class="xm-wbtn">Chờ admin xác minh</div>
            <div class="xm-ds">
                <b>NGUỒN ĐÃ GỬI</b>
                <?php foreach ( $xm_items as $xm_it ) : ?>
                    <div>• <?php echo esc_html( $xm_it['text'] ?? '' ); ?></div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
    </div>

    <div class="xm-f">
        <?php /* 02/12/2026 chủ site: "Hỗ trợ" → icon Telegram + lời nhắc gửi tin để được duyệt nguồn nhanh. SVG vẽ tay (không emoji — wp-emoji phóng to). */ ?>
        <a class="xm-tg-ht" href="https://t.me/<?php echo esc_attr( $xm_tg ); ?>" target="_blank" rel="noopener">
            <svg class="xm-tg-ic" viewBox="0 0 240 240" aria-hidden="true"><defs><linearGradient id="xmTgG" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#2AABEE"/><stop offset="1" stop-color="#229ED9"/></linearGradient></defs><rect width="240" height="240" rx="58" fill="url(#xmTgG)"/><path fill="#fff" d="M54.3 118.8c35-15.2 58.3-25.3 70-30.2 33.3-13.9 40.3-16.3 44.8-16.4 1 0 3.2.2 4.7 1.4 1.2 1 1.5 2.3 1.7 3.3s.4 3.1.2 4.7c-1.8 19-9.6 65.1-13.6 86.3-1.7 9-5 12-8.2 12.3-7 .6-12.3-4.6-19-9-10.6-6.9-16.5-11.2-26.8-18-11.9-7.8-4.2-12.1 2.6-19.1 1.8-1.8 32.5-29.8 33.1-32.3.1-.3.1-1.5-.6-2.1-.7-.6-1.7-.4-2.5-.2-1.1.2-17.9 11.4-50.6 33.5-4.8 3.3-9.1 4.9-13 4.8-4.3-.1-12.5-2.4-18.7-4.4-7.5-2.4-13.5-3.7-13-7.9.3-2.2 3.3-4.4 8.9-6.7z"/></svg>
            <span class="xm-tg-txt">Gửi email cho admin để duyệt nguồn nhanh chóng!</span>
        </a>
    </div>
</div>
<div class="xm-out"><a href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>">Đăng xuất</a></div>
</div>

<?php if ( ! $xm_cho ) : ?>
<script>
(function(){
    var AJAX = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
    var NONCE = <?php echo wp_json_encode( $xm_nonce ); ?>;
    var ta = document.getElementById('xmTa'), btn = document.getElementById('xmBtn'), msg = document.getElementById('xmMsg');
    function loi(t){ msg.innerHTML = '<span style="color:var(--err)">' + t + '</span>'; }
    btn.addEventListener('click', function(){
        var val = (ta.value || '').trim();
        if (!val) { loi('Vui lòng nhập ít nhất một nguồn.'); ta.focus(); return; }
        if (val.length > 2000) { loi('Tối đa 2000 ký tự.'); return; }
        btn.disabled = true; var cu = btn.innerHTML; btn.textContent = 'Đang gửi...'; msg.textContent = '';
        var body = 'action=sitetop_submit_sources&nonce=' + encodeURIComponent(NONCE) + '&sources=' + encodeURIComponent(val);
        fetch(AJAX, { method:'POST', credentials:'same-origin',
                      headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body })
        .then(function(r){ return r.json(); })
        .then(function(r){
            if (r && r.success) { location.reload(); return; }
            loi((r && r.data) || 'Lỗi, vui lòng thử lại'); btn.disabled = false; btn.innerHTML = cu;
        })
        .catch(function(){ loi('Lỗi mạng, vui lòng thử lại'); btn.disabled = false; btn.innerHTML = cu; });
    });
})();
</script>
<?php endif; ?>
<?php wp_footer(); ?>
</body>
</html>
