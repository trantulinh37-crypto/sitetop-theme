<?php
/**
 * Duyệt "Nguồn file gốc" (source approval)
 * ------------------------------------------------------------------
 * User khai báo DANH SÁCH nguồn file gốc; mỗi nguồn có trạng thái riêng
 * (chờ duyệt / đã duyệt / từ chối). User tự thêm nguồn mới; XOÁ thì không — chủ site chốt
 * 06/10/2026, muốn bỏ nguồn phải nhờ Admin (xem sitetop_ajax_delete_source).
 *
 * QUY TẮC CHO PHÉP RÚT GỌN LINK:
 *   còn ÍT NHẤT 1 nguồn ĐÃ DUYỆT → được rút gọn link + dùng API.
 *   Thêm nguồn mới KHÔNG làm mất quyền đang có (tránh phạt user vì khai thêm);
 *   nhưng xoá hết nguồn đã duyệt thì bị khoá ngay.
 *
 * Lưu bằng user meta, KHÔNG đụng schema DB.
 *   sitetop_src_items   mảng nguồn (nguồn chuẩn, quyết định mọi thứ)
 *   sitetop_src_status  trạng thái tổng hợp — ghi kèm để admin lọc bằng SQL
 *   sitetop_src_pending '1' khi còn nguồn chờ duyệt — hàng đợi của admin
 *
 * Tạo 22/08/2026. Chuyển từ 1 ô văn bản sang danh sách 22/08/2026.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

const SITETOP_SRC_ITEMS     = 'sitetop_src_items';
const SITETOP_SRC_STATUS    = 'sitetop_src_status';   // tổng hợp, cho admin lọc
const SITETOP_SRC_PENDING   = 'sitetop_src_pending';  // '1' nếu còn nguồn chờ duyệt
const SITETOP_SRC_MAX       = 10;                     // trần số nguồn mỗi user
const SITETOP_SRC_MAX_LEN   = 20000;                  // trần kỹ thuật chống nhồi dữ liệu, KHÔNG phải giới hạn dùng

/* ── cột cũ (bản 1 ô văn bản) — chỉ còn dùng để chuyển đổi dữ liệu ── */
const SITETOP_SRC_LEGACY_VALUE = 'sitetop_src_value';
const SITETOP_SRC_LEGACY_NOTE  = 'sitetop_src_note';

/* ============================================================
   CẤU HÌNH
   ============================================================ */
function sitetop_source_telegram() {
    $tg = trim( (string) sitetop_get_option( 'source_telegram', '@sitetopnet' ) );
    // Dán nguyên link t.me/... vào ô cài đặt vẫn ra đúng username.
    $tg = preg_replace( '#^(https?://)?(www\.)?(t\.me|telegram\.me)/#i', '', $tg );
    $tg = trim( ltrim( $tg, '@' ), '/ ' );
    return $tg === '' ? 'sitetopnet' : $tg;
}

function sitetop_source_hint_text() {
    /* Câu chữ do chủ site chốt 06/10/2026 — sửa thì sửa cả markup trong
       page-user-dashboard.php (ô "Nguồn file gốc") cho khớp. */
    return 'Muốn duyệt nguồn mới, Xoá. Inbox Admin gửi Email Telegram @' . sitetop_source_telegram()
        . ' . Muốn Thêm Nguồn quay video gửi về admin';
}

function sitetop_source_gate_enabled() {
    return (int) sitetop_get_option( 'require_source_approval', 1 ) === 1;
}

/**
 * Tài khoản KHÔNG thuộc diện duyệt nguồn: Admin (nếu áp thì admin tự khoá mình
 * khỏi hệ thống) và tài khoản quảng cáo (họ mua traffic, không rút gọn link).
 */
function sitetop_source_is_exempt( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    if ( ! $user_id ) return false;
    if ( user_can( $user_id, 'manage_options' ) ) return true;
    if ( function_exists( 'sitetop_is_advertiser_account' ) ) {
        $u = get_user_by( 'id', $user_id );
        if ( $u && sitetop_is_advertiser_account( $u ) ) return true;
    }
    return false;
}

/* ============================================================
   DANH SÁCH NGUỒN
   ============================================================ */
/**
 * Đọc danh sách nguồn. Tự chuyển đổi dữ liệu bản cũ (1 ô văn bản nhiều dòng)
 * sang danh sách ở lần đọc đầu tiên — user cũ không mất nguồn đã khai.
 */
function sitetop_get_source_items( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    if ( ! $user_id ) return array();

    $items = get_user_meta( $user_id, SITETOP_SRC_ITEMS, true );
    if ( is_array( $items ) ) return $items;

    // ── chuyển đổi từ bản cũ ──
    $legacy = (string) get_user_meta( $user_id, SITETOP_SRC_LEGACY_VALUE, true );
    if ( trim( $legacy ) === '' ) return array();

    $status = (string) get_user_meta( $user_id, SITETOP_SRC_STATUS, true );
    if ( ! in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) $status = 'pending';
    $note   = (string) get_user_meta( $user_id, SITETOP_SRC_LEGACY_NOTE, true );
    $when   = (string) get_user_meta( $user_id, 'sitetop_src_submitted_at', true ) ?: sitetop_current_time();

    $items = array();
    foreach ( preg_split( '/\R/u', $legacy ) as $line ) {
        $line = trim( $line );
        if ( $line === '' ) continue;
        $items[] = array(
            'id'       => sitetop_source_new_id(),
            'text'     => $line,
            'status'   => $status,
            'added_at' => $when,
            'note'     => $status === 'rejected' ? $note : '',
        );
    }
    if ( ! $items ) return array();

    update_user_meta( $user_id, SITETOP_SRC_ITEMS, $items );
    sitetop_sync_source_status( $user_id );
    return $items;
}

function sitetop_source_new_id() {
    return substr( md5( uniqid( '', true ) ), 0, 10 );
}

function sitetop_save_source_items( $user_id, $items ) {
    update_user_meta( $user_id, SITETOP_SRC_ITEMS, array_values( $items ) );
    sitetop_sync_source_status( $user_id );
}

/**
 * Ghi lại trạng thái tổng hợp ra meta để trang admin lọc/đếm bằng SQL được.
 * Trạng thái tổng hợp phản ánh CÁI USER QUAN TÂM: có làm việc được không.
 */
function sitetop_sync_source_status( $user_id ) {
    $items = get_user_meta( $user_id, SITETOP_SRC_ITEMS, true );
    $items = is_array( $items ) ? $items : array();

    $has = array( 'approved' => false, 'pending' => false, 'rejected' => false );
    foreach ( $items as $it ) {
        $st = $it['status'] ?? 'pending';
        if ( isset( $has[ $st ] ) ) $has[ $st ] = true;
    }

    if ( ! $items )               $status = 'none';
    elseif ( $has['approved'] )   $status = 'approved';   // còn nguồn duyệt → vẫn làm việc được
    elseif ( $has['pending'] )    $status = 'pending';
    else                          $status = 'rejected';

    update_user_meta( $user_id, SITETOP_SRC_STATUS, $status );

    if ( $has['pending'] ) update_user_meta( $user_id, SITETOP_SRC_PENDING, '1' );
    else                   delete_user_meta( $user_id, SITETOP_SRC_PENDING );

    return $status;
}

/** Trạng thái tổng hợp: none | pending | approved | rejected */
function sitetop_get_source_status( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    if ( ! $user_id ) return 'none';
    sitetop_get_source_items( $user_id );   // kích hoạt chuyển đổi nếu cần
    $st = (string) get_user_meta( $user_id, SITETOP_SRC_STATUS, true );
    return in_array( $st, array( 'pending', 'approved', 'rejected' ), true ) ? $st : 'none';
}

/** Còn nguồn nào đang chờ duyệt không (hàng đợi admin). */
function sitetop_source_has_pending( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    foreach ( sitetop_get_source_items( $user_id ) as $it ) {
        if ( ( $it['status'] ?? '' ) === 'pending' ) return true;
    }
    return false;
}

/** Gộp danh sách nguồn thành chuỗi (dùng cho tin nhắn Telegram). */
function sitetop_get_source_value( $user_id = 0 ) {
    $lines = array();
    foreach ( sitetop_get_source_items( $user_id ) as $it ) $lines[] = $it['text'];
    return implode( "\n", $lines );
}

/* ============================================================
   CỔNG CHẶN
   ============================================================ */
/** Được rút gọn link chưa? — còn ít nhất 1 nguồn ĐÃ DUYỆT là được. */
function sitetop_source_is_approved( $user_id = 0 ) {
    if ( ! sitetop_source_gate_enabled() ) return true;
    $user_id = $user_id ?: get_current_user_id();
    if ( ! $user_id ) return false;
    if ( sitetop_source_is_exempt( $user_id ) ) return true;

    foreach ( sitetop_get_source_items( $user_id ) as $it ) {
        if ( ( $it['status'] ?? '' ) === 'approved' ) return true;
    }
    return false;
}

/** Thông báo khi bị chặn — theo đúng tình trạng danh sách nguồn. */
function sitetop_source_block_message( $user_id = 0 ) {
    $hint = sitetop_source_hint_text();
    switch ( sitetop_get_source_status( $user_id ) ) {
        case 'pending':
            return 'Nguồn file gốc của bạn đang chờ Admin duyệt. ' . $hint;
        case 'rejected':
            $note = '';
            foreach ( sitetop_get_source_items( $user_id ) as $it ) {
                if ( ( $it['status'] ?? '' ) === 'rejected' && ! empty( $it['note'] ) ) { $note = $it['note']; break; }
            }
            return 'Nguồn file gốc đã bị từ chối' . ( $note ? ': ' . $note : '' ) . '. Vui lòng khai nguồn khác. ' . $hint;
        default:
            return 'Bạn cần khai báo Nguồn file gốc và được Admin duyệt trước khi rút gọn link. ' . $hint;
    }
}

/* ============================================================
   USER: THÊM / XOÁ NGUỒN
   ============================================================ */
function sitetop_add_source_item( $user_id, $text ) {
    $user_id = (int) $user_id;
    if ( ! $user_id ) return new WP_Error( 'no_user', 'Chưa đăng nhập' );

    $text = trim( wp_strip_all_tags( (string) $text ) );
    $text = preg_replace( '/\s+/u', ' ', $text );
    if ( mb_strlen( $text ) < 8 ) {
        return new WP_Error( 'too_short', 'Nguồn quá ngắn (tối thiểu 8 ký tự) — nhập link fanpage, group, website hoặc kênh của bạn.' );
    }
    // Không giới hạn độ dài nguồn (theo yêu cầu 22/08/2026). Vẫn giữ một trần kỹ
    // thuật rất cao để một POST hỏng/cố ý không nhét được vài MB vào usermeta —
    // ngưỡng này nằm ngoài mọi nhu cầu khai báo thật.
    if ( mb_strlen( $text ) > SITETOP_SRC_MAX_LEN ) {
        return new WP_Error( 'too_long', 'Nguồn dài bất thường. Vui lòng rút gọn lại.' );
    }

    $items = sitetop_get_source_items( $user_id );
    if ( count( $items ) >= SITETOP_SRC_MAX ) {
        return new WP_Error( 'too_many', 'Tối đa ' . SITETOP_SRC_MAX . ' nguồn. Xoá bớt nguồn cũ trước khi thêm mới.' );
    }
    foreach ( $items as $it ) {
        if ( mb_strtolower( $it['text'] ) === mb_strtolower( $text ) ) {
            return new WP_Error( 'duplicate', 'Nguồn này bạn đã khai rồi.' );
        }
    }

    $items[] = array(
        'id'       => sitetop_source_new_id(),
        'text'     => $text,
        'status'   => 'pending',
        'added_at' => sitetop_current_time(),
        'note'     => '',
    );
    sitetop_save_source_items( $user_id, $items );

    do_action( 'sitetop_source_submitted', $user_id, $text );
    return true;
}

function sitetop_delete_source_item( $user_id, $item_id, $boi_admin = false ) {
    $user_id = (int) $user_id;
    if ( ! $user_id ) return new WP_Error( 'no_user', 'Chưa đăng nhập' );

    $items = sitetop_get_source_items( $user_id );
    $kept  = array();
    $gone  = null;
    foreach ( $items as $it ) {
        if ( ( $it['id'] ?? '' ) === $item_id ) { $gone = $it; continue; }
        $kept[] = $it;
    }
    if ( ! $gone ) return new WP_Error( 'not_found', 'Không tìm thấy nguồn này.' );

    sitetop_save_source_items( $user_id, $kept );

    /* Admin xoá (30/11/2026) KHÔNG phát 'sitetop_source_deleted' — móc đó báo Telegram
       "User vừa xoá một nguồn", sai người làm. */
    if ( $boi_admin ) do_action( 'sitetop_source_deleted_by_admin', $user_id, $gone );
    else              do_action( 'sitetop_source_deleted', $user_id, $gone );
    return array(
        'status'       => sitetop_get_source_status( $user_id ),
        'can_shorten'  => sitetop_source_is_approved( $user_id ),
    );
}

/* ============================================================
   XÁC MINH TÀI KHOẢN — CHỈ CHO USER ĐĂNG KÝ TỪ 06/10/2026 TRỞ ĐI

   Chủ site yêu cầu 06/10: user mới đăng ký xong thấy thẻ "Xác minh tài khoản — Bước 1/2",
   khai nguồn traffic (mỗi nguồn một dòng) rồi chuyển sang trạng thái "Đang chờ xét duyệt";
   admin duyệt ở tab Duyệt nguồn như hiện nay.

   RÀNG BUỘC QUAN TRỌNG: "User đang hoạt động hiện tại giữ nguyên hoàn toàn." Nên cổng này
   so theo MỐC THỜI GIAN đăng ký, không so theo trạng thái nguồn — nếu so theo trạng thái thì
   13 user đang chờ duyệt (đo 06/10 trên .one) sẽ bị đổi giao diện giữa chừng.
   Mốc đặt một lần vào lần chạy đầu sau khi deploy; user cũ luôn có user_registered < mốc.
   ============================================================ */
function sitetop_onboard_src_moc() {
    $moc = (int) get_option( 'sitetop_onboard_src_since', 0 );
    if ( ! $moc ) {
        $moc = time();
        update_option( 'sitetop_onboard_src_since', $moc, true ); // nạp sẵn: đọc ở mọi request (11/10/2026)
    }
    return $moc;
}
add_action( 'init', 'sitetop_onboard_src_moc', 25 );

/**
 * User có phải qua cổng xác minh không. Chủ site chốt lại 06/10/2026 tối: "đã có 1 nguồn duyệt là
 * vào bình thường, chưa khai báo nguồn sẽ bị [gác]" — KHÔNG còn cắt theo mốc đăng ký (mốc
 * sitetop_onboard_src_moc() giữ lại chỉ để tra cứu). Chưa khai → form khai nguồn; đã khai, đang chờ →
 * màn chờ; chỉ có nguồn bị từ chối → thấy lại form (xem $xm_cho ở page-user-dashboard.php).
 */
function sitetop_la_user_moi_khai_nguon( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    if ( ! $user_id ) return false;
    if ( ! sitetop_source_gate_enabled() ) return false;
    if ( sitetop_source_is_exempt( $user_id ) ) return false;
    return ! sitetop_source_is_approved( $user_id );
}

/**
 * Khai NHIỀU nguồn một lần (mỗi dòng một nguồn). Dùng lại sitetop_add_source_item() cho
 * từng dòng nên mọi chốt cũ giữ nguyên: tối thiểu 8 ký tự, trần SITETOP_SRC_MAX nguồn,
 * chống trùng, trạng thái 'pending', vào đúng hàng đợi của tab Duyệt nguồn.
 *
 * Gộp thông báo: bắn 'sitetop_source_submitted' ĐÚNG MỘT LẦN cho cả lần khai, không thì
 * khai 4 dòng là admin nhận 4 tin Telegram.
 */
function sitetop_add_source_many( $user_id, $text ) {
    $user_id = (int) $user_id;
    if ( ! $user_id ) return new WP_Error( 'no_user', 'Chưa đăng nhập' );

    $text = (string) $text;
    if ( mb_strlen( $text ) > 2000 ) {
        return new WP_Error( 'too_long', 'Tối đa 2000 ký tự. Vui lòng rút gọn lại.' );
    }

    $goc_co = has_action( 'sitetop_source_submitted', 'sitetop_notify_source_submitted' );
    if ( $goc_co ) remove_action( 'sitetop_source_submitted', 'sitetop_notify_source_submitted', 10 );

    $them = array(); $loi = array();
    foreach ( preg_split( '/\r\n|\r|\n/u', $text ) as $dong ) {
        $dong = trim( $dong );
        if ( $dong === '' ) continue;
        $r = sitetop_add_source_item( $user_id, $dong );
        if ( is_wp_error( $r ) ) { $loi[] = $r->get_error_message(); continue; }
        $them[] = $dong;
    }

    if ( $goc_co ) add_action( 'sitetop_source_submitted', 'sitetop_notify_source_submitted', 10, 2 );

    if ( ! $them ) {
        return new WP_Error( 'khong_them_duoc',
            $loi ? implode( ' ', array_unique( $loi ) ) : 'Bạn chưa nhập nguồn nào.' );
    }
    do_action( 'sitetop_source_submitted', $user_id, implode( ' · ', $them ) );
    return array( 'them' => count( $them ), 'loi' => array_values( array_unique( $loi ) ) );
}

/* ── AJAX: user mới gửi yêu cầu xác minh (nhiều nguồn một lần) ── */
add_action( 'wp_ajax_sitetop_submit_sources', 'sitetop_ajax_submit_sources' );
function sitetop_ajax_submit_sources() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    if ( function_exists( 'sitetop_block_advertiser_ajax' ) ) sitetop_block_advertiser_ajax();

    $rate = sitetop_rate_limit_check( 'report_issue' );
    if ( empty( $rate['allowed'] ) ) wp_send_json_error( 'Quá nhiều yêu cầu, thử lại sau ít phút.' );

    $r = sitetop_add_source_many( get_current_user_id(), wp_unslash( $_POST['sources'] ?? '' ) );
    if ( is_wp_error( $r ) ) wp_send_json_error( $r->get_error_message() );

    wp_send_json_success( array(
        'them'    => $r['them'],
        'loi'     => $r['loi'],
        'message' => 'Đã gửi ' . $r['them'] . ' nguồn, đang chờ Admin xác minh.',
    ) );
}

/* ── AJAX: user thêm nguồn ── */
add_action( 'wp_ajax_sitetop_add_source', 'sitetop_ajax_add_source' );
function sitetop_ajax_add_source() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    if ( function_exists( 'sitetop_block_advertiser_ajax' ) ) sitetop_block_advertiser_ajax();

    $rate = sitetop_rate_limit_check( 'report_issue' );
    if ( empty( $rate['allowed'] ) ) wp_send_json_error( 'Quá nhiều yêu cầu, thử lại sau ít phút.' );

    $r = sitetop_add_source_item( get_current_user_id(), wp_unslash( $_POST['source'] ?? '' ) );
    if ( is_wp_error( $r ) ) wp_send_json_error( $r->get_error_message() );

    wp_send_json_success( array( 'message' => 'Đã thêm nguồn, đang chờ Admin duyệt. ' . sitetop_source_hint_text() ) );
}

/* ── AJAX: user xoá nguồn ── */
add_action( 'wp_ajax_sitetop_delete_source', 'sitetop_ajax_delete_source' );
function sitetop_ajax_delete_source() {
    check_ajax_referer( 'sitetop_nonce', 'nonce' );
    if ( ! is_user_logged_in() ) wp_send_json_error( 'Chưa đăng nhập' );
    if ( function_exists( 'sitetop_block_advertiser_ajax' ) ) sitetop_block_advertiser_ajax();

    /* USER KHÔNG ĐƯỢC TỰ XOÁ NGUỒN — chủ site chốt 06/10/2026. Chặn ở MÁY CHỦ chứ không chỉ
       ẩn nút: ẩn nút thì gọi thẳng admin-ajax vẫn xoá được, mà xoá hết nguồn đã duyệt là tự
       khoá quyền rút gọn link của chính mình rồi lại báo lỗi cho admin.
       Hàm sitetop_delete_source_item() giữ nguyên cho đường admin/dọn dữ liệu dùng. */
    wp_send_json_error( 'Bạn không tự xoá nguồn được. Muốn bỏ nguồn, liên hệ Admin Telegram @'
        . sitetop_source_telegram() . '.' );

    $r = sitetop_delete_source_item( get_current_user_id(), sanitize_text_field( $_POST['item_id'] ?? '' ) );
    if ( is_wp_error( $r ) ) wp_send_json_error( $r->get_error_message() );

    $msg = $r['can_shorten']
        ? 'Đã xoá nguồn.'
        : 'Đã xoá nguồn. Bạn không còn nguồn nào được duyệt nên tạm thời không rút gọn link được — hãy thêm nguồn mới.';
    wp_send_json_success( array( 'message' => $msg, 'can_shorten' => $r['can_shorten'] ) );
}

/* ============================================================
   ADMIN DUYỆT / TỪ CHỐI
   ============================================================ */
/**
 * $item_id rỗng = xử lý TẤT CẢ nguồn đang chờ duyệt của user đó (duyệt gộp).
 */
function sitetop_review_source( $user_id, $decision, $note = '', $item_id = '' ) {
    if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_sitetop_users' ) ) {
        return new WP_Error( 'forbidden', 'Không có quyền' );
    }
    if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
        return new WP_Error( 'bad_decision', 'Hành động không hợp lệ' );
    }
    $user_id = (int) $user_id;
    if ( ! $user_id || ! get_user_by( 'id', $user_id ) ) return new WP_Error( 'no_user', 'User không tồn tại' );

    $items = sitetop_get_source_items( $user_id );
    if ( ! $items ) return new WP_Error( 'no_items', 'User chưa khai nguồn nào.' );

    $note    = trim( wp_strip_all_tags( (string) $note ) );
    $new_st  = $decision === 'approve' ? 'approved' : 'rejected';
    $touched = 0;
    $texts   = array();   // nội dung các nguồn vừa xử lý — cho email báo user (30/11/2026)

    foreach ( $items as &$it ) {
        $match = $item_id ? ( ( $it['id'] ?? '' ) === $item_id ) : ( ( $it['status'] ?? '' ) === 'pending' );
        if ( ! $match ) continue;
        $it['status']      = $new_st;
        $it['note']        = $decision === 'reject' ? $note : '';
        $it['reviewed_at'] = sitetop_current_time();
        $it['reviewed_by'] = get_current_user_id();
        $touched++;
        $texts[] = (string) ( $it['text'] ?? '' );
    }
    unset( $it );

    if ( ! $touched ) return new WP_Error( 'nothing', 'Không có nguồn nào phù hợp để xử lý.' );

    sitetop_save_source_items( $user_id, $items );
    do_action( 'sitetop_source_reviewed', $user_id, $decision, $note, $touched, $texts );
    return $touched;
}

/**
 * Admin xoá một nguồn ĐÃ BỊ TỪ CHỐI hoặc ĐANG CHỜ DUYỆT của user (chủ site 30/11/2026).
 * Nguồn ĐÃ DUYỆT không xoá thẳng ở đây (xoá nhầm là user mất quyền rút gọn link). Không gửi email.
 */
function sitetop_admin_delete_rejected_source( $user_id, $item_id ) {
    if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_sitetop_users' ) ) {
        return new WP_Error( 'forbidden', 'Không có quyền' );
    }
    $user_id = (int) $user_id;
    $item_id = (string) $item_id;
    if ( ! $user_id || $item_id === '' ) return new WP_Error( 'bad', 'Thiếu thông tin' );
    $found = null;
    foreach ( sitetop_get_source_items( $user_id ) as $it ) {
        if ( ( $it['id'] ?? '' ) === $item_id ) { $found = $it; break; }
    }
    if ( ! $found ) return new WP_Error( 'not_found', 'Không tìm thấy nguồn này.' );
    if ( ! in_array( $found['status'] ?? 'pending', array( 'rejected', 'pending' ), true ) ) {
        return new WP_Error( 'not_deletable', 'Chỉ xoá được nguồn đang chờ duyệt hoặc đã bị từ chối.' );
    }
    return sitetop_delete_source_item( $user_id, $item_id, true );
}

/* ============================================================
   THAO TÁC HÀNG LOẠT Ở TAB DUYỆT NGUỒN (30/11/2026)
   Tích theo TỪNG NGUỒN (chủ site chọn). Chờ duyệt: Duyệt / Xoá; Từ chối: Xoá.
   Tab "Chưa khai báo": xoá TÀI KHOẢN (chủ site chọn) — xem sitetop_admin_xoa_user_chua_khai().
   ============================================================ */

/**
 * @param string[] $chon  mỗi phần tử "user_id:item_id"
 * @param string   $viec  'approve' | 'delete'
 * @return array { ok:int, bo:int, loi:string[] }
 */
function sitetop_admin_nguon_hang_loat( $chon, $viec ) {
    $kq = array( 'ok' => 0, 'bo' => 0, 'loi' => array() );
    if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'manage_sitetop_users' ) ) {
        $kq['loi'][] = 'Không có quyền'; return $kq;
    }
    if ( ! in_array( $viec, array( 'approve', 'delete' ), true ) ) { $kq['loi'][] = 'Hành động không hợp lệ'; return $kq; }
    $da = array();
    foreach ( array_slice( (array) $chon, 0, 500 ) as $c ) {
        if ( ! preg_match( '/^(\d+):([A-Za-z0-9_\-]{1,64})$/', (string) $c, $m ) ) { $kq['bo']++; continue; }
        if ( isset( $da[ $c ] ) ) continue;
        $da[ $c ] = 1;
        $r = $viec === 'approve'
            ? sitetop_review_source( (int) $m[1], 'approve', '', $m[2] )
            : sitetop_admin_delete_rejected_source( (int) $m[1], $m[2] );
        if ( is_wp_error( $r ) ) { $kq['bo']++; if ( count( $kq['loi'] ) < 5 ) $kq['loi'][] = '#' . $m[1] . ': ' . $r->get_error_message(); }
        else $kq['ok']++;
    }
    return $kq;
}

/**
 * Xoá TÀI KHOẢN user ở tab "Chưa khai báo". Chốt an toàn — bỏ qua (không xoá) khi:
 *  - không phải nhà xuất bản (không có vai trò subscriber) hoặc kiêm customer / admin;
 *  - ĐÃ khai nguồn — xét CẢ danh sách nguồn thật (user nguồn kiểu cũ chưa có dấu sitetop_src_status
 *    vẫn hiện ở tab "Chưa khai báo" dù có nguồn — thấy tận mắt 30/11 trên local);
 *  - là tài khoản pool của cầu nối .net ⇄ .one (sitetop_cn_pool_user, production #1322) — xoá là hỏng cầu nối;
 *  - còn số dư > 0, hoặc còn lệnh rút đang chờ / đã duyệt.
 * Xoá qua sitetop_admin_do_delete_user() — GIỮ sổ tiền (transactions, withdrawals, user_balance).
 * @param int[] $uids
 * @return array { ok:int, bo:int, loi:string[] }
 */
function sitetop_admin_xoa_user_chua_khai( $uids ) {
    $kq = array( 'ok' => 0, 'bo' => 0, 'loi' => array() );
    if ( ! current_user_can( 'manage_options' ) ) { $kq['loi'][] = 'Chỉ quản trị viên được xoá tài khoản'; return $kq; }
    if ( ! function_exists( 'sitetop_admin_do_delete_user' ) ) { $kq['loi'][] = 'Thiếu hàm xoá user'; return $kq; }
    if ( ! function_exists( 'wp_delete_user' ) ) require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( array_slice( array_unique( array_map( 'absint', (array) $uids ) ), 0, 200 ) as $uid ) {
        $u = $uid ? get_userdata( $uid ) : false;
        $ly_do = '';
        if ( ! $u ) $ly_do = 'không tồn tại';
        elseif ( user_can( $uid, 'manage_options' ) ) $ly_do = 'là quản trị viên';
        elseif ( ! in_array( 'subscriber', (array) $u->roles, true ) || in_array( 'customer', (array) $u->roles, true ) ) $ly_do = 'không phải user nhà xuất bản';
        elseif ( function_exists( 'sitetop_cn_pool_user_id' ) && $uid === (int) sitetop_cn_pool_user_id() ) $ly_do = 'là tài khoản pool cầu nối .net ⇄ .one';
        elseif ( get_user_meta( $uid, SITETOP_SRC_STATUS, true ) !== '' || sitetop_get_source_items( $uid ) ) $ly_do = 'đã khai nguồn';
        elseif ( function_exists( 'sitetop_admin_so_du' ) && sitetop_admin_so_du( $uid ) > 0 ) $ly_do = 'còn số dư';
        elseif ( function_exists( 'sitetop_admin_co_lenh_cho' ) && sitetop_admin_co_lenh_cho( $uid ) > 0 ) $ly_do = 'còn lệnh rút đang chờ';
        if ( $ly_do !== '' ) {
            $kq['bo']++;
            if ( count( $kq['loi'] ) < 8 ) $kq['loi'][] = ( $u ? $u->user_login : '#' . $uid ) . ' — ' . $ly_do;
            continue;
        }
        $r = sitetop_admin_do_delete_user( $uid );
        if ( is_wp_error( $r ) ) { $kq['bo']++; if ( count( $kq['loi'] ) < 8 ) $kq['loi'][] = $u->user_login . ' — ' . $r->get_error_message(); }
        else $kq['ok']++;
    }
    return $kq;
}

add_action( 'wp_ajax_sitetop_admin_review_source', 'sitetop_ajax_admin_review_source' );
function sitetop_ajax_admin_review_source() {
    check_ajax_referer( 'sitetop_admin_nonce', 'nonce' );
    $r = sitetop_review_source(
        (int) ( $_POST['user_id'] ?? 0 ),
        sanitize_text_field( $_POST['decision'] ?? '' ),
        wp_unslash( $_POST['note'] ?? '' ),
        sanitize_text_field( $_POST['item_id'] ?? '' )
    );
    if ( is_wp_error( $r ) ) wp_send_json_error( $r->get_error_message() );
    wp_send_json_success( array( 'message' => 'Đã cập nhật ' . $r . ' nguồn.' ) );
}

/* 30/11/2026 (chủ site: "mỗi khi duyệt nguồn cho user sẽ được thông báo về email").
   Gửi SAU khi trả phản hồi cho admin: gửi qua Brevo có lúc chờ tới 30 giây (nhật ký WP Mail SMTP
   07/09), không được bắt nút Duyệt đứng chờ. LiteSpeed không có fastcgi_finish_request mà là
   litespeed_finish_request (xem cau-noi-net-one.php). Tắt được ở Cài đặt → Email → "Nguồn được duyệt". */
add_action( 'sitetop_source_reviewed', 'sitetop_hen_email_duyet_nguon', 10, 5 );
function sitetop_hen_email_duyet_nguon( $user_id, $decision, $note = '', $touched = 0, $texts = array() ) {
    /* Từ chối cũng báo, kèm lý do (chủ site 30/11/2026) — công tắc riêng "Nguồn bị từ chối". */
    if ( $decision === 'approve' ) {
        if ( ! function_exists( 'sitetop_send_source_approved_email' ) || ! sitetop_get_option( 'email_source_approved', 1 ) ) return;
    } elseif ( $decision === 'reject' ) {
        if ( ! function_exists( 'sitetop_send_source_rejected_email' ) || ! sitetop_get_option( 'email_source_rejected', 1 ) ) return;
    } else {
        return;
    }
    $user_id = (int) $user_id;
    $note    = (string) $note;
    $texts   = array_values( array_filter( array_map( 'strval', (array) $texts ), 'strlen' ) );
    add_action( 'shutdown', function () use ( $user_id, $decision, $note, $texts ) {
        if ( function_exists( 'litespeed_finish_request' ) ) @litespeed_finish_request();
        elseif ( function_exists( 'fastcgi_finish_request' ) ) @fastcgi_finish_request();
        if ( $decision === 'approve' ) sitetop_send_source_approved_email( $user_id, $texts );
        else                           sitetop_send_source_rejected_email( $user_id, $texts, $note );
    } );
}

/** Đếm user còn nguồn chờ duyệt — cho badge trên menu admin. */
function sitetop_count_pending_sources() {
    global $wpdb;
    return (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = '1'",
        SITETOP_SRC_PENDING
    ) );
}

/* ============================================================
   BÁO TELEGRAM ADMIN
   Dùng lại bot ở includes/telegram-notifications.php (cùng token/chat_id với
   báo nạp tiền, rút tiền, chiến dịch). Gửi non-blocking → không làm chậm user.
   ============================================================ */
add_action( 'sitetop_source_submitted', 'sitetop_notify_source_submitted', 10, 2 );
function sitetop_notify_source_submitted( $user_id, $text ) {
    if ( ! function_exists( 'sitetop_report_telegram_configured' ) ) return;
    if ( ! sitetop_report_telegram_configured() ) return;
    $u = get_user_by( 'id', $user_id );
    if ( ! $u ) return;

    if ( mb_strlen( $text ) > 350 ) $text = mb_substr( $text, 0, 350 ) . '…';

    sitetop_telegram_notify_admin( '📄 Nguồn file gốc mới cần duyệt', array(
        'User'      => ( $u->display_name ?: $u->user_login ) . ' (#' . $user_id . ')',
        'Email'     => $u->user_email,
        'Nguồn mới' => "\n" . $text,
        'Đang chờ'  => sitetop_count_pending_sources() . ' user',
        'Duyệt tại' => admin_url( 'admin.php?page=sitetop-sources' ),
    ) );
}

add_action( 'sitetop_source_deleted', 'sitetop_notify_source_deleted', 10, 2 );
function sitetop_notify_source_deleted( $user_id, $item ) {
    if ( ! function_exists( 'sitetop_report_telegram_configured' ) ) return;
    if ( ! sitetop_report_telegram_configured() ) return;
    $u = get_user_by( 'id', $user_id );
    if ( ! $u ) return;

    $labels = array( 'approved' => 'Đã duyệt', 'pending' => 'Chờ duyệt', 'rejected' => 'Từ chối' );
    $text   = (string) ( $item['text'] ?? '' );
    if ( mb_strlen( $text ) > 350 ) $text = mb_substr( $text, 0, 350 ) . '…';

    $rows = array(
        'User'          => ( $u->display_name ?: $u->user_login ) . ' (#' . $user_id . ')',
        'Nguồn bị xoá'  => "\n" . $text,
        'Trạng thái cũ' => $labels[ $item['status'] ?? '' ] ?? ( $item['status'] ?? '' ),
    );
    // Xoá hết nguồn đã duyệt = user tự khoá mình → nêu rõ để admin để mắt.
    if ( ! sitetop_source_is_approved( $user_id ) ) {
        $rows['Cảnh báo'] = 'Không còn nguồn đã duyệt — user đang bị khoá rút gọn link.';
    }
    $rows['Xem tại'] = admin_url( 'admin.php?page=sitetop-sources&src=approved' );

    sitetop_telegram_notify_admin( '🗑 User vừa xoá một nguồn file gốc', $rows );
}
