<?php
/**
 * SiteTop.net V2 - Email Notifications
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/* ============================================================
   PASSWORD RESET EMAIL (override WordPress default)
   ============================================================ */

add_filter( 'retrieve_password_message', 'sitetop_custom_reset_password_email', 10, 4 );
add_filter( 'retrieve_password_title', 'sitetop_custom_reset_password_title', 10, 3 );

function sitetop_custom_reset_password_title( $title, $user_login, $user_data ) {
    $site_name = get_bloginfo( 'name' );
    return "[{$site_name}] Đặt lại mật khẩu";
}

function sitetop_custom_reset_password_email( $message, $key, $user_login, $user_data ) {
    $reset_url = add_query_arg( array(
        'key'   => $key,
        'login' => rawurlencode( $user_login ),
    ), home_url( '/quen-mat-khau' ) );

    $site_name = get_bloginfo( 'name' );
    $content = '<p style="color:#475569;line-height:1.6">Xin chào <strong>' . esc_html( $user_login ) . '</strong>,</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Chúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản của bạn tại <strong>' . esc_html( $site_name ) . '</strong>.</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Bấm nút bên dưới để đặt mật khẩu mới:</p>';
    $content .= '<div style="text-align:center;margin:28px 0">';
    $content .= '<a href="' . esc_url( $reset_url ) . '" style="display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:14px 36px;border-radius:10px;font-weight:700;font-size:15px">Đặt lại mật khẩu</a>';
    $content .= '</div>';
    $content .= '<p style="color:#94a3b8;font-size:12px;margin:20px 0 0">Nếu bạn không yêu cầu đặt lại mật khẩu, hãy bỏ qua email này.<br>Link có hiệu lực trong 60 phút.</p>';

    return sitetop_email_wrap( 'Đặt lại mật khẩu', $content );
}

// Shorten password-reset key TTL from the WP default (~24h) to 1 hour for this financial platform.
add_filter( 'password_reset_expiration', function() { return HOUR_IN_SECONDS; } );

add_filter( 'wp_mail', 'sitetop_reset_password_html_header' );
function sitetop_reset_password_html_header( $args ) {
    $site_name = get_bloginfo( 'name' );
    if ( strpos( $args['subject'], "[{$site_name}] Đặt lại mật khẩu" ) !== false ) {
        if ( ! is_array( $args['headers'] ) ) {
            $args['headers'] = array_filter( array( $args['headers'] ) );
        }
        $args['headers'][] = 'Content-Type: text/html; charset=UTF-8';
    }
    return $args;
}

/* ============================================================
   EMAIL VERIFICATION
   ============================================================ */

/**
 * Send verification email to newly registered user
 */
function sitetop_send_verification_email( $user_id ) {
    $user = get_user_by( 'ID', $user_id );
    if ( ! $user ) return false;

    $token = bin2hex( random_bytes(32) );
    $expiry = time() + 86400; // 24 hours
    update_user_meta( $user_id, 'sitetop_email_verify_token', $token );
    update_user_meta( $user_id, 'sitetop_email_verify_expiry', $expiry );

    $verify_url = add_query_arg( array(
        'action' => 'verify_email',
        'token'  => $token,
        'uid'    => $user_id,
    ), home_url( '/dang-nhap' ) );

    $site_name = get_bloginfo( 'name' );
    $subject = "[{$site_name}] Xác nhận email đăng ký";

    $body = '
    <div style="max-width:520px;margin:0 auto;font-family:Inter,sans-serif;color:#1e293b">
        <div style="text-align:center;padding:30px 0 20px">
            <h2 style="margin:0;font-size:22px;color:#0f172a">' . esc_html( $site_name ) . '</h2>
        </div>
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:32px">
            <h3 style="margin:0 0 8px;font-size:18px">Xin chào ' . esc_html( $user->user_login ) . ',</h3>
            <p style="color:#475569;line-height:1.6;margin:0 0 24px">Cảm ơn bạn đã đăng ký tài khoản. Vui lòng bấm nút bên dưới để xác nhận email và kích hoạt tài khoản.</p>
            <div style="text-align:center;margin:24px 0">
                <a href="' . esc_url( $verify_url ) . '" style="display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:14px 36px;border-radius:10px;font-weight:700;font-size:15px">Xác nhận email</a>
            </div>
            <p style="color:#94a3b8;font-size:12px;margin:20px 0 0;text-align:center">Link xác nhận có hiệu lực trong 24 giờ.<br>Nếu bạn không đăng ký tài khoản này, vui lòng bỏ qua email này.</p>
        </div>
        <p style="text-align:center;color:#94a3b8;font-size:11px;margin-top:20px">&copy; ' . date('Y') . ' ' . esc_html( $site_name ) . '</p>
    </div>';

    return wp_mail( $user->user_email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
}

/**
 * Verify email token
 * Returns: true on success, string error message on failure
 */
function sitetop_verify_email_token( $user_id, $token ) {
    $stored_token  = get_user_meta( $user_id, 'sitetop_email_verify_token', true );
    $stored_expiry = (int) get_user_meta( $user_id, 'sitetop_email_verify_expiry', true );

    if ( empty( $stored_token ) || ! hash_equals( (string) $stored_token, (string) $token ) ) {
        return 'Link xác nhận không hợp lệ';
    }
    if ( time() > $stored_expiry ) {
        return 'Link xác nhận đã hết hạn. Vui lòng đăng nhập để gửi lại email xác nhận.';
    }

    // Mark email as verified
    update_user_meta( $user_id, 'sitetop_email_verified', '1' );
    delete_user_meta( $user_id, 'sitetop_email_verify_token' );
    delete_user_meta( $user_id, 'sitetop_email_verify_expiry' );

    return true;
}

/**
 * Check if user's email is verified
 */
function sitetop_is_email_verified( $user_id ) {
    // Admins are always verified
    if ( user_can( $user_id, 'manage_options' ) ) return true;
    return get_user_meta( $user_id, 'sitetop_email_verified', true ) === '1';
}

/**
 * Resend verification email (AJAX)
 */
add_action( 'wp_ajax_nopriv_sitetop_resend_verification', 'sitetop_ajax_resend_verification' );
add_action( 'wp_ajax_sitetop_resend_verification', 'sitetop_ajax_resend_verification' );
function sitetop_ajax_resend_verification() {
    $rate = sitetop_rate_limit_check( 'report_issue' );
    if ( ! $rate['allowed'] ) wp_send_json_error( 'Vui lòng thử lại sau' );
    $username = sanitize_text_field( $_POST['username'] ?? '' );
    if ( empty( $username ) ) wp_send_json_error( 'Thiếu thông tin' );

    // H2: constant generic message for ALL outcomes (account exists / not / already verified)
    // so this public endpoint can't be used to enumerate accounts or map username→email.
    $generic = 'Nếu tài khoản tồn tại và chưa xác nhận, email xác nhận đã được gửi.';

    $user = get_user_by( 'login', $username );
    if ( ! $user ) $user = get_user_by( 'email', $username );

    // Only actually send when the account exists, is unverified, and the 60s cooldown passed —
    // but always return the same message and never echo the email address.
    if ( $user && ! sitetop_is_email_verified( $user->ID ) ) {
        $last_sent = (int) get_user_meta( $user->ID, 'sitetop_verify_last_sent', true );
        if ( time() - $last_sent >= 60 ) {
            if ( sitetop_send_verification_email( $user->ID ) ) {
                update_user_meta( $user->ID, 'sitetop_verify_last_sent', time() );
            }
        }
    }

    wp_send_json_success( $generic );
}

/**
 * Admin: Resend verification email (AJAX)
 */
add_action( 'wp_ajax_sitetop_admin_resend_verification', 'sitetop_ajax_admin_resend_verification' );
function sitetop_ajax_admin_resend_verification() {
    check_ajax_referer( 'sitetop_admin_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );

    $user_id = absint( $_POST['user_id'] ?? 0 );
    if ( ! $user_id ) wp_send_json_error( 'Thiếu user_id' );

    $user = get_user_by( 'ID', $user_id );
    if ( ! $user ) wp_send_json_error( 'Không tìm thấy user' );

    if ( sitetop_is_email_verified( $user_id ) ) {
        wp_send_json_error( 'Email đã được xác nhận' );
    }

    $sent = sitetop_send_verification_email( $user_id );
    if ( $sent ) {
        update_user_meta( $user_id, 'sitetop_verify_last_sent', time() );
        wp_send_json_success( 'Đã gửi email xác nhận đến ' . $user->user_email );
    } else {
        wp_send_json_error( 'Không thể gửi email' );
    }
}

/* ============================================================
   HELPER: Email template wrapper
   ============================================================ */

function sitetop_email_wrap( $title, $content ) {
    $site_name = get_bloginfo( 'name' );
    return '
    <div style="max-width:560px;margin:0 auto;font-family:Inter,sans-serif;color:#1e293b">
        <div style="text-align:center;padding:30px 0 20px">
            <h2 style="margin:0;font-size:22px;color:#0f172a">' . esc_html( $site_name ) . '</h2>
        </div>
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:32px">
            <h3 style="margin:0 0 16px;font-size:18px;color:#0f172a">' . $title . '</h3>
            ' . $content . '
        </div>
        <p style="text-align:center;color:#94a3b8;font-size:11px;margin-top:20px">&copy; ' . date('Y') . ' ' . esc_html( $site_name ) . '</p>
    </div>';
}

/* ============================================================
   DEPOSIT EMAILS
   ============================================================ */

/**
 * Email admin khi KH nạp tiền (pending)
 */
function sitetop_send_deposit_email( $deposit_id ) {
    if ( ! sitetop_get_option( 'email_deposit_pending', 1 ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $dep = $wpdb->get_row( $wpdb->prepare("SELECT d.*, u.user_email, u.display_name FROM {$p}customer_deposits d LEFT JOIN {$wpdb->users} u ON d.customer_id = u.ID WHERE d.id=%d", $deposit_id));
    if ( !$dep || !$dep->user_email ) return;

    // Telegram admin notify thay email khi bot đã cấu hình (email phía dưới là fallback).
    if ( function_exists( 'sitetop_report_telegram_configured' ) && sitetop_report_telegram_configured() ) {
        sitetop_telegram_notify_admin( '💰 Yêu cầu nạp tiền mới', array(
            'Khách hàng'  => trim( ($dep->display_name ?: '') . ' (' . ($dep->user_email ?: '') . ')' ),
            'Số tiền'     => sitetop_format_money($dep->amount),
            'Phương thức' => strtoupper($dep->payment_method ?? ''),
            'Thời gian'   => $dep->created_at,
        ) );
        return;
    }

    $admin_email = get_option('admin_email');
    $subject = '[SiteTop.net] Yêu cầu nạp tiền mới - ' . sitetop_format_money($dep->amount);
    $content = '<table style="width:100%;border-collapse:collapse;font-size:14px">';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Khách hàng</td><td style="padding:8px 0;font-weight:600">' . esc_html($dep->display_name) . ' (' . esc_html($dep->user_email) . ')</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Số tiền</td><td style="padding:8px 0;font-weight:600;color:#059669">' . sitetop_format_money($dep->amount) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Phương thức</td><td style="padding:8px 0">' . esc_html(strtoupper($dep->payment_method ?? '')) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Thời gian</td><td style="padding:8px 0">' . esc_html($dep->created_at) . '</td></tr>';
    $content .= '</table>';
    $content .= '<p style="margin:20px 0 0;font-size:13px;color:#64748b">Vui lòng kiểm tra và duyệt trong trang quản trị.</p>';

    wp_mail($admin_email, $subject, sitetop_email_wrap('Yêu cầu nạp tiền mới', $content), array('Content-Type: text/html; charset=UTF-8'));
}

/**
 * Email KH khi nạp tiền được duyệt
 */
function sitetop_send_deposit_approved_email( $deposit_id ) {
    if ( ! sitetop_get_option( 'email_deposit_approved', 1 ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $dep = $wpdb->get_row( $wpdb->prepare("SELECT d.*, u.user_email, u.display_name FROM {$p}customer_deposits d LEFT JOIN {$wpdb->users} u ON d.customer_id = u.ID WHERE d.id=%d", $deposit_id));
    if ( !$dep || !$dep->user_email ) return;

    $total = floatval($dep->amount) + floatval($dep->bonus_amount);
    $subject = '[SiteTop.net] Nạp tiền thành công - ' . sitetop_format_money($dep->amount);
    $content = '<p style="color:#475569;line-height:1.6">Xin chào <strong>' . esc_html($dep->display_name) . '</strong>,</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Yêu cầu nạp tiền của bạn đã được duyệt thành công.</p>';
    $content .= '<table style="width:100%;border-collapse:collapse;font-size:14px;margin:16px 0">';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Số tiền nạp</td><td style="padding:8px 0;font-weight:600">' . sitetop_format_money($dep->amount) . '</td></tr>';
    if ( floatval($dep->bonus_amount) > 0 ) {
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Bonus</td><td style="padding:8px 0;font-weight:600;color:#059669">+' . sitetop_format_money($dep->bonus_amount) . '</td></tr>';
    }
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Tổng cộng</td><td style="padding:8px 0;font-weight:700;color:#059669">' . sitetop_format_money($total) . '</td></tr>';
    $content .= '</table>';
    $content .= '<p style="font-size:13px;color:#64748b">Số dư đã được cộng vào tài khoản của bạn. Bạn có thể tạo chiến dịch ngay.</p>';

    wp_mail($dep->user_email, $subject, sitetop_email_wrap('Nạp tiền thành công', $content), array('Content-Type: text/html; charset=UTF-8'));
}

/**
 * Email KH khi nạp tiền bị từ chối
 */
function sitetop_send_deposit_rejected_email( $deposit_id ) {
    if ( ! sitetop_get_option( 'email_deposit_rejected', 1 ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $dep = $wpdb->get_row( $wpdb->prepare("SELECT d.*, u.user_email, u.display_name FROM {$p}customer_deposits d LEFT JOIN {$wpdb->users} u ON d.customer_id = u.ID WHERE d.id=%d", $deposit_id));
    if ( !$dep || !$dep->user_email ) return;

    $subject = '[SiteTop.net] Yêu cầu nạp tiền bị từ chối';
    $content = '<p style="color:#475569;line-height:1.6">Xin chào <strong>' . esc_html($dep->display_name) . '</strong>,</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Rất tiếc, yêu cầu nạp tiền <strong>' . sitetop_format_money($dep->amount) . '</strong> của bạn đã bị từ chối.</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Nếu bạn cho rằng đây là nhầm lẫn, vui lòng liên hệ hỗ trợ.</p>';

    wp_mail($dep->user_email, $subject, sitetop_email_wrap('Yêu cầu nạp tiền bị từ chối', $content), array('Content-Type: text/html; charset=UTF-8'));
}

/* ============================================================
   WITHDRAWAL EMAILS
   ============================================================ */

/**
 * Email admin khi user yêu cầu rút tiền (pending)
 */
function sitetop_send_withdrawal_pending_email( $withdrawal_id ) {
    if ( ! sitetop_get_option( 'email_withdrawal_pending', 1 ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $w = $wpdb->get_row( $wpdb->prepare("SELECT w.*, u.display_name, u.user_email FROM {$p}withdrawals w LEFT JOIN {$wpdb->users} u ON w.user_id = u.ID WHERE w.id=%d", $withdrawal_id));
    if ( !$w ) return;

    // Telegram admin notify thay email khi bot đã cấu hình (email phía dưới là fallback).
    if ( function_exists( 'sitetop_report_telegram_configured' ) && sitetop_report_telegram_configured() ) {
        $rows = array(
            'User'        => trim( ($w->display_name ?: '') . ' (' . ($w->user_email ?: '') . ')' ),
            'Số tiền'     => sitetop_format_rut_cho_admin($w->amount),
            'Phương thức' => strtoupper($w->payment_method ?? ''),
        );
        if ( ! empty($w->bank_name) ) {
            $rows['Ngân hàng'] = $w->bank_name;
            $rows['STK']       = $w->bank_account;
            $rows['Chủ TK']    = $w->bank_holder;
        }
        if ( ! empty($w->wallet_address) ) $rows['Ví USDT'] = $w->wallet_address;
        $rows['Thời gian'] = $w->created_at;
        sitetop_telegram_notify_admin( '🏧 Yêu cầu rút tiền mới', $rows );
        return;
    }

    $admin_email = get_option('admin_email');
    $subject = '[SiteTop.net] Yêu cầu rút tiền mới - ' . sitetop_format_rut_cho_admin($w->amount);
    $content = '<table style="width:100%;border-collapse:collapse;font-size:14px">';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">User</td><td style="padding:8px 0;font-weight:600">' . esc_html($w->display_name) . ' (' . esc_html($w->user_email) . ')</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Số tiền</td><td style="padding:8px 0;font-weight:700;color:#dc2626">' . sitetop_format_rut_cho_admin($w->amount) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Phương thức</td><td style="padding:8px 0">' . esc_html(strtoupper($w->payment_method ?? '')) . '</td></tr>';
    if ( ! empty($w->bank_name) ) {
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Ngân hàng</td><td style="padding:8px 0">' . esc_html($w->bank_name) . '</td></tr>';
        $content .= '<tr><td style="padding:8px 0;color:#64748b">STK</td><td style="padding:8px 0;font-weight:600">' . esc_html($w->bank_account) . '</td></tr>';
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Chủ TK</td><td style="padding:8px 0">' . esc_html($w->bank_holder) . '</td></tr>';
    }
    if ( ! empty($w->wallet_address) ) {
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Ví USDT</td><td style="padding:8px 0;font-size:12px;word-break:break-all">' . esc_html($w->wallet_address) . '</td></tr>';
    }
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Thời gian</td><td style="padding:8px 0">' . esc_html($w->created_at) . '</td></tr>';
    $content .= '</table>';
    $content .= '<p style="margin:20px 0 0;font-size:13px;color:#64748b">Vui lòng xử lý trong trang quản trị.</p>';

    wp_mail($admin_email, $subject, sitetop_email_wrap('Yêu cầu rút tiền mới', $content), array('Content-Type: text/html; charset=UTF-8'));
}

/**
 * Email user khi withdrawal thay đổi trạng thái
 */
function sitetop_send_withdrawal_status_email( $withdrawal_id, $new_status ) {
    $setting_map = array(
        'approved'  => 'email_withdrawal_approved',
        'rejected'  => 'email_withdrawal_rejected',
        'completed' => 'email_withdrawal_completed',
    );
    if ( ! isset( $setting_map[$new_status] ) ) return;
    if ( ! sitetop_get_option( $setting_map[$new_status], 1 ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $w = $wpdb->get_row( $wpdb->prepare("SELECT w.*, u.display_name, u.user_email FROM {$p}withdrawals w LEFT JOIN {$wpdb->users} u ON w.user_id = u.ID WHERE w.id=%d", $withdrawal_id));
    if ( !$w || !$w->user_email ) return;

    $status_info = array(
        'approved'  => array('title' => 'Yêu cầu rút tiền đã được duyệt', 'color' => '#2563eb', 'label' => 'Đã duyệt', 'desc' => 'Yêu cầu rút tiền của bạn đã được duyệt. Chúng tôi sẽ xử lý chuyển tiền trong thời gian sớm nhất.'),
        'rejected'  => array('title' => 'Yêu cầu rút tiền bị từ chối', 'color' => '#dc2626', 'label' => 'Từ chối', 'desc' => 'Rất tiếc, yêu cầu rút tiền của bạn đã bị từ chối. Số tiền đã được hoàn lại vào số dư tài khoản.'),
        'completed' => array('title' => 'Rút tiền thành công', 'color' => '#059669', 'label' => 'Hoàn thành', 'desc' => 'Chúng tôi đã chuyển tiền thành công. Vui lòng kiểm tra tài khoản nhận tiền của bạn.'),
    );
    $info = $status_info[$new_status];

    $subject = '[SiteTop.net] ' . $info['title'] . ' - ' . sitetop_format_tien_user($w->amount);
    $content = '<p style="color:#475569;line-height:1.6">Xin chào <strong>' . esc_html($w->display_name) . '</strong>,</p>';
    $content .= '<p style="color:#475569;line-height:1.6">' . $info['desc'] . '</p>';
    $content .= '<table style="width:100%;border-collapse:collapse;font-size:14px;margin:16px 0">';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Mã lệnh</td><td style="padding:8px 0">#' . $w->id . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Số tiền</td><td style="padding:8px 0;font-weight:700">' . sitetop_format_tien_user($w->amount) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Trạng thái</td><td style="padding:8px 0"><span style="background:' . $info['color'] . ';color:#fff;padding:3px 10px;border-radius:4px;font-size:12px;font-weight:600">' . $info['label'] . '</span></td></tr>';
    if ( $new_status === 'rejected' && ! empty($w->admin_note) ) {
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Lý do</td><td style="padding:8px 0;color:#dc2626">' . esc_html($w->admin_note) . '</td></tr>';
    }
    $content .= '</table>';

    wp_mail($w->user_email, $subject, sitetop_email_wrap($info['title'], $content), array('Content-Type: text/html; charset=UTF-8'));
}

/* ============================================================
   NGUỒN FILE GỐC ĐƯỢC DUYỆT (30/11/2026)
   ============================================================ */

/* Giãn cách (chủ site 30/11/2026): mỗi user chỉ nhận email DUYỆT tối đa 1 lần / 12 giờ, và email
   TỪ CHỐI tối đa 1 lần / 12 giờ (hai loại đếm riêng). Admin duyệt / từ chối tiếp trong 12 giờ đó
   thì không gửi nữa. Mốc chỉ ghi khi wp_mail báo gửi được — gửi hỏng thì lần sau vẫn thử lại. */
if ( ! defined( 'SITETOP_EMAIL_NGUON_GIAN_CACH' ) ) define( 'SITETOP_EMAIL_NGUON_GIAN_CACH', 12 * HOUR_IN_SECONDS );
function sitetop_email_nguon_con_gian_cach( $user_id, $loai ) {
    $luc = (int) get_user_meta( (int) $user_id, 'sitetop_email_nguon_' . $loai . '_luc', true );
    return $luc > 0 && ( time() - $luc ) < SITETOP_EMAIL_NGUON_GIAN_CACH;
}
function sitetop_email_nguon_ghi_moc( $user_id, $loai ) {
    update_user_meta( (int) $user_id, 'sitetop_email_nguon_' . $loai . '_luc', time() );
}

/**
 * Email cho User khi admin duyệt nguồn file gốc. $texts = các nguồn vừa duyệt.
 * Trả true/false theo wp_mail (để test và nhật ký).
 */
function sitetop_send_source_approved_email( $user_id, $texts = array() ) {
    if ( ! sitetop_get_option( 'email_source_approved', 1 ) ) return false;
    if ( sitetop_email_nguon_con_gian_cach( $user_id, 'duyet' ) ) return false;
    $u = get_user_by( 'id', (int) $user_id );
    if ( ! $u || ! is_email( $u->user_email ) ) return false;

    $texts = array_slice( array_values( (array) $texts ), 0, 20 );
    $ten   = $u->display_name ?: $u->user_login;
    $title = 'Nguồn của bạn đã được duyệt';

    $content  = '<p style="color:#475569;line-height:1.6">Xin chào <strong>' . esc_html( $ten ) . '</strong>,</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Admin đã duyệt nguồn file gốc bạn khai báo. Bạn có thể rút gọn link và bắt đầu kiếm tiền ngay.</p>';
    if ( $texts ) {
        $content .= '<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:12px 14px;margin:16px 0">';
        $content .= '<div style="font-size:12px;font-weight:700;color:#059669;margin-bottom:6px">NGUỒN ĐÃ DUYỆT</div>';
        foreach ( $texts as $t ) {
            if ( mb_strlen( $t ) > 200 ) $t = mb_substr( $t, 0, 200 ) . '…';
            $content .= '<div style="font-size:13px;color:#0f172a;word-break:break-all;padding:3px 0">• ' . esc_html( $t ) . '</div>';
        }
        $content .= '</div>';
    }
    $content .= '<div style="text-align:center;margin:24px 0 8px"><a href="' . esc_url( home_url( '/user' ) ) . '" style="display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:12px 30px;border-radius:10px;font-weight:700;font-size:14px">Vào bảng điều khiển</a></div>';

    $subject = '[' . get_bloginfo( 'name' ) . '] ' . $title;
    $ok = (bool) wp_mail( $u->user_email, $subject, sitetop_email_wrap( $title, $content ), array( 'Content-Type: text/html; charset=UTF-8' ) );
    if ( $ok ) sitetop_email_nguon_ghi_moc( $user_id, 'duyet' );
    return $ok;
}

/**
 * Email cho User khi admin TỪ CHỐI nguồn file gốc, kèm lý do admin ghi (30/11/2026).
 */
function sitetop_send_source_rejected_email( $user_id, $texts = array(), $ly_do = '' ) {
    if ( ! sitetop_get_option( 'email_source_rejected', 1 ) ) return false;
    if ( sitetop_email_nguon_con_gian_cach( $user_id, 'tuchoi' ) ) return false;
    $u = get_user_by( 'id', (int) $user_id );
    if ( ! $u || ! is_email( $u->user_email ) ) return false;

    $texts = array_slice( array_values( (array) $texts ), 0, 20 );
    $ly_do = trim( (string) $ly_do );
    $ten   = $u->display_name ?: $u->user_login;
    $title = 'Nguồn của bạn chưa được duyệt';

    $content  = '<p style="color:#475569;line-height:1.6">Xin chào <strong>' . esc_html( $ten ) . '</strong>,</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Rất tiếc, nguồn file gốc bạn khai báo chưa được duyệt.</p>';
    if ( $texts ) {
        $content .= '<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:12px 14px;margin:16px 0">';
        $content .= '<div style="font-size:12px;font-weight:700;color:#dc2626;margin-bottom:6px">NGUỒN BỊ TỪ CHỐI</div>';
        foreach ( $texts as $t ) {
            if ( mb_strlen( $t ) > 200 ) $t = mb_substr( $t, 0, 200 ) . '…';
            $content .= '<div style="font-size:13px;color:#0f172a;word-break:break-all;padding:3px 0">• ' . esc_html( $t ) . '</div>';
        }
        $content .= '</div>';
    }
    $content .= '<p style="color:#475569;line-height:1.6;margin:16px 0 4px"><strong>Lý do:</strong></p>';
    $content .= '<p style="color:#dc2626;line-height:1.6;margin:0 0 16px;white-space:pre-line">'
              . ( $ly_do !== '' ? esc_html( $ly_do ) : 'Admin không ghi lý do. Vui lòng liên hệ hỗ trợ để biết thêm.' ) . '</p>';
    $content .= '<p style="color:#475569;line-height:1.6">Bạn có thể sửa lại hoặc khai báo nguồn khác trong bảng điều khiển để được duyệt lại.</p>';
    $content .= '<div style="text-align:center;margin:24px 0 8px"><a href="' . esc_url( home_url( '/user' ) ) . '" style="display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:12px 30px;border-radius:10px;font-weight:700;font-size:14px">Vào bảng điều khiển</a></div>';

    $subject = '[' . get_bloginfo( 'name' ) . '] ' . $title;
    $ok = (bool) wp_mail( $u->user_email, $subject, sitetop_email_wrap( $title, $content ), array( 'Content-Type: text/html; charset=UTF-8' ) );
    if ( $ok ) sitetop_email_nguon_ghi_moc( $user_id, 'tuchoi' );
    return $ok;
}

/* ============================================================
   REPORT ERROR EMAIL
   ============================================================ */

/** Tên ứng dụng đang mở trang (WebView trong app).
 *  sitetop_ua_device() chỉ đọc hệ điều hành + trình duyệt, nên UA của app Google/Facebook
 *  bị nó gọi thành "Chrome"/"Safari". Đây lại đúng nhóm hay báo "không thấy nút lấy mã",
 *  nên thông báo cần tách bạch. Chỉ dùng cho thông báo — không đụng cột thiết bị của Admin.
 *  Trả '' khi là trình duyệt thật. */
function sitetop_ua_ung_dung( $ua ) {
    $ua = (string) $ua;
    if ( $ua === '' ) return '';
    if ( stripos( $ua, 'GSA/' ) !== false )        return 'app Google';
    if ( preg_match( '/FBAV|FBAN|FB_IAB/i', $ua ) ) return 'app Facebook';
    if ( stripos( $ua, 'Instagram' ) !== false )   return 'app Instagram';
    if ( stripos( $ua, 'Zalo' ) !== false )        return 'app Zalo';
    if ( stripos( $ua, 'TikTok' ) !== false || stripos( $ua, 'musical_ly' ) !== false ) return 'app TikTok';
    if ( stripos( $ua, 'Line/' ) !== false )       return 'app Line';
    if ( stripos( $ua, 'MicroMessenger' ) !== false ) return 'app WeChat';
    if ( stripos( $ua, '; wv)' ) !== false )       return 'WebView trong app'; // dấu chung, để cuối
    return '';
}

/** Dòng "Thiết bị" cho thông báo báo lỗi: hệ điều hành · trình duyệt (+ app nếu mở trong app). */
function sitetop_mo_ta_thiet_bi( $ua ) {
    if ( ! function_exists( 'sitetop_ua_device' ) ) return '';
    $d   = sitetop_ua_device( $ua );
    $app = sitetop_ua_ung_dung( $ua );
    return $app ? ( $d['label'] . ' (' . $app . ')' ) : $d['label'];
}

/**
 * Email admin khi user báo lỗi mã xác minh
 */
function sitetop_send_report_error_email( $session_id, $error_type, $error_message ) {
    if ( ! sitetop_get_option( 'email_report_error', 1 ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $visit = $wpdb->get_row( $wpdb->prepare(
        "SELECT v.*, u.display_name, u.user_login, kc.title as campaign_title, kc.target_url
         FROM {$p}shortlink_visits v
         LEFT JOIN {$wpdb->users} u ON v.user_id = u.ID
         LEFT JOIN {$p}keyword_campaigns kc ON v.campaign_id = kc.id
         WHERE v.session_id = %s", $session_id ));

    // Telegram admin notify thay email khi bot đã cấu hình (email phía dưới là fallback).
    if ( function_exists( 'sitetop_report_telegram_configured' ) && sitetop_report_telegram_configured() ) {
        $rows = array();
        if ( $visit ) {
            $rows['User']       = $visit->display_name ?: $visit->user_login ?: 'Khách';
            $rows['Session']    = $session_id;
            $rows['Chiến dịch'] = $visit->campaign_title ?: '—';
            $rows['Step']       = $visit->step;
            $rows['IP']         = $visit->ip_address;
            $rows['Thiết bị']   = sitetop_mo_ta_thiet_bi( $visit->user_agent ?? '' );
        }
        $rows['Loại lỗi']  = $error_type;
        $rows['Nội dung']  = $error_message;
        $rows['Thời gian'] = sitetop_current_time();
        sitetop_telegram_notify_admin( '⚠️ User báo lỗi mã xác minh', $rows );
        return;
    }

    $admin_email = get_option('admin_email');
    $subject = '[SiteTop.net] User báo lỗi mã - ' . esc_html($error_type);
    $content = '<table style="width:100%;border-collapse:collapse;font-size:14px">';
    if ( $visit ) {
        $content .= '<tr><td style="padding:8px 0;color:#64748b">User</td><td style="padding:8px 0;font-weight:600">' . esc_html($visit->display_name ?: $visit->user_login ?: 'Khách') . '</td></tr>';
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Session</td><td style="padding:8px 0;font-size:12px;font-family:monospace">' . esc_html($session_id) . '</td></tr>';
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Chiến dịch</td><td style="padding:8px 0">' . esc_html($visit->campaign_title ?: '—') . '</td></tr>';
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Step</td><td style="padding:8px 0">' . esc_html($visit->step) . '</td></tr>';
        $content .= '<tr><td style="padding:8px 0;color:#64748b">IP</td><td style="padding:8px 0">' . esc_html($visit->ip_address) . '</td></tr>';
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Thiết bị</td><td style="padding:8px 0">' . esc_html( sitetop_mo_ta_thiet_bi( $visit->user_agent ?? '' ) ) . '</td></tr>';
    }
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Loại lỗi</td><td style="padding:8px 0;font-weight:600;color:#dc2626">' . esc_html($error_type) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Nội dung</td><td style="padding:8px 0">' . esc_html($error_message) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Thời gian</td><td style="padding:8px 0">' . sitetop_current_time() . '</td></tr>';
    $content .= '</table>';

    wp_mail($admin_email, $subject, sitetop_email_wrap('User báo lỗi mã xác minh', $content), array('Content-Type: text/html; charset=UTF-8'));
}

/* ============================================================
   CAMPAIGN EMAIL
   ============================================================ */

/**
 * Email admin khi KH tạo chiến dịch mới
 */
function sitetop_send_new_campaign_email( $campaign_id ) {
    if ( ! sitetop_get_option( 'email_campaign_new', 1 ) ) return;

    global $wpdb;
    $p = $wpdb->prefix . SITETOP_PREFIX;
    $c = $wpdb->get_row( $wpdb->prepare(
        "SELECT kc.*, u.display_name, u.user_email FROM {$p}keyword_campaigns kc LEFT JOIN {$wpdb->users} u ON kc.customer_id = u.ID WHERE kc.id=%d", $campaign_id ));
    if ( !$c ) return;

    $type_labels = array( 'keyword_search' => 'Keyword Search', 'traffic_direct' => 'Direct Traffic', 'traffic_social' => 'Social Traffic' );
    $traffic_labels = array( '1step' => '1 bước', '2step' => '2 bước', 'nocode' => 'Mã cố định' );

    // Telegram admin notify thay email khi bot đã cấu hình (email phía dưới là fallback).
    if ( function_exists( 'sitetop_report_telegram_configured' ) && sitetop_report_telegram_configured() ) {
        $rows = array(
            'Khách hàng'  => $c->display_name,
            'Chiến dịch'  => $c->title,
            'URL đích'    => $c->target_url,
        );
        if ( ! empty($c->keyword) ) $rows['Từ khóa'] = $c->keyword;
        $rows['Loại']         = ($type_labels[$c->campaign_type ?? ''] ?? $c->campaign_type) . ' / ' . ($traffic_labels[$c->traffic_type ?? ''] ?? $c->traffic_type);
        $rows['Số lượng']     = number_format($c->quantity) . ' views';
        $rows['Giá/view']     = sitetop_format_money($c->price_per_view);
        $rows['Traffic/ngày'] = number_format($c->daily_traffic);
        $rows['Thời gian']    = $c->created_at;
        sitetop_telegram_notify_admin( '📢 Chiến dịch mới cần duyệt', $rows );
        return;
    }

    $admin_email = get_option('admin_email');
    $subject = '[SiteTop.net] Chiến dịch mới cần duyệt - ' . esc_html($c->title);
    $content = '<table style="width:100%;border-collapse:collapse;font-size:14px">';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Khách hàng</td><td style="padding:8px 0;font-weight:600">' . esc_html($c->display_name) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Tên chiến dịch</td><td style="padding:8px 0;font-weight:600">' . esc_html($c->title) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">URL đích</td><td style="padding:8px 0;font-size:12px;word-break:break-all"><a href="' . esc_url($c->target_url) . '">' . esc_html($c->target_url) . '</a></td></tr>';
    if ( ! empty($c->keyword) ) {
        $content .= '<tr><td style="padding:8px 0;color:#64748b">Từ khóa</td><td style="padding:8px 0">' . esc_html($c->keyword) . '</td></tr>';
    }
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Loại</td><td style="padding:8px 0">' . esc_html($type_labels[$c->campaign_type ?? ''] ?? $c->campaign_type) . ' / ' . esc_html($traffic_labels[$c->traffic_type ?? ''] ?? $c->traffic_type) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Số lượng</td><td style="padding:8px 0">' . number_format($c->quantity) . ' views</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Giá/view</td><td style="padding:8px 0;font-weight:600">' . sitetop_format_money($c->price_per_view) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Traffic/ngày</td><td style="padding:8px 0">' . number_format($c->daily_traffic) . '</td></tr>';
    $content .= '<tr><td style="padding:8px 0;color:#64748b">Thời gian</td><td style="padding:8px 0">' . esc_html($c->created_at) . '</td></tr>';
    $content .= '</table>';
    $content .= '<p style="margin:20px 0 0;font-size:13px;color:#64748b">Vui lòng kiểm tra và duyệt chiến dịch trong trang quản trị.</p>';

    wp_mail($admin_email, $subject, sitetop_email_wrap('Chiến dịch mới cần duyệt', $content), array('Content-Type: text/html; charset=UTF-8'));
}
