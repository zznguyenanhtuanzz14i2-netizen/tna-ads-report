<?php
/**
 * Plugin Name: TNA Ads Report – Báo cáo chi phí quảng cáo
 * Description: Báo cáo chi phí Facebook Ads + Google Ads cho từng khách: chi phí, phí dịch vụ, VAT, tiền khách chuyển, số dư chốt theo tháng, cảnh báo sắp hết ngân sách qua email và Zalo Bot.
 * Version: 1.5.1.1
 * Author: Tuấn Nguyễn Ads
 * Text Domain: tna-ads-report
 * Requires PHP: 7.4
 * Update URI: https://github.com/zznguyenanhtuanzz14i2-netizen/tna-ads-report
 */

if (!defined('ABSPATH')) exit;

define('TNAR_VERSION', '1.5.1.1');
define('TNAR_FILE', __FILE__);
define('TNAR_DIR', plugin_dir_path(__FILE__));
define('TNAR_URL', plugin_dir_url(__FILE__));

require_once TNAR_DIR . 'includes/class-calc.php';
require_once TNAR_DIR . 'includes/class-range.php';
require_once TNAR_DIR . 'includes/class-db.php';
require_once TNAR_DIR . 'includes/class-meta.php';
require_once TNAR_DIR . 'includes/class-rest.php';
require_once TNAR_DIR . 'includes/class-alert.php';
require_once TNAR_DIR . 'includes/class-zalo.php';
require_once TNAR_DIR . 'includes/class-tpl.php';
require_once TNAR_DIR . 'includes/class-report.php';
require_once TNAR_DIR . 'includes/class-service.php';
require_once TNAR_DIR . 'includes/class-front.php';
require_once TNAR_DIR . 'includes/class-admin.php';
require_once TNAR_DIR . 'includes/class-updater.php';

/** Cài đặt mặc định */
function tnar_defaults() {
    return array(
        'meta_token'     => '',
        'meta_version'   => 'v23.0',
        'meta_days_back' => 3,
        'google_secret'  => '',
        'vat_rate'       => 10,
        'tier_threshold' => 10000000,
        'fee_low'        => 15,
        'fee_high'       => 10,
        'admin_email'    => get_option('admin_email'),
        'alert_enabled'  => 1,
        'alert_hour_from'=> 8,
        'alert_hour_to'  => 20,
        'report_slug'    => 'bao-cao',
        'auto_update'    => 1,
        // 1.4.0: nạp tiền VietQR + SePay
        'bank1_bin'      => '',
        'bank1_acc'      => '',
        'bank1_name'     => '',
        'bank2_bin'      => '',
        'bank2_acc'      => '',
        'bank2_name'     => '',
        'zalo_phone'     => '',
        'call_phone'     => '',
        'sepay_key'      => '',
        // 1.5.0: Zalo Bot
        'zalo_token'         => '',
        'zalo_secret'        => '',
        'zalo_admin_code'    => '',
        'zalo_bot_link'      => '',
        'zalo_sign'          => 'Tuấn Nguyễn Ads',
        'zalo_t_budget'      => 1,   // sắp hết ngân sách
        'zalo_t_payment'     => 1,   // xác nhận đã nhận tiền
        'zalo_t_monthly'     => 0,   // tổng kết tháng (mặc định tắt)
        'zalo_t_stale'       => 0,   // dữ liệu cũ / token lỗi – chỉ admin (mặc định tắt)
        'zalo_monthly_when'  => 'closed',
        'zalo_skip_old'      => 1,   // không xác nhận khoản tiền có ngày cũ hơn 3 ngày
        'zalo_budget_qr'     => 0,   // gửi kèm ảnh QR (sendPhoto)
        'zalo_email_fallback'=> 1,   // email dự phòng khi Zalo lỗi / khách chưa đăng ký
        'zalo_strict'        => 1,   // DK cần số xác thực 6 chữ số (chống người lạ dò mã)
        'zalo_paid'          => 0,   // đã nâng gói (bỏ chặn 3.000 tin/tháng)
    );
}

/** Ngân hàng nhận tiền hỗ trợ (mã BIN VietQR => tên) */
function tnar_banks() {
    return array(
        '970432' => 'VPBank',
        '970441' => 'VIB',
        '970436' => 'Vietcombank',
        '970407' => 'Techcombank',
        '970422' => 'MB',
        '970416' => 'ACB',
        '970418' => 'BIDV',
        '970415' => 'VietinBank',
        '970423' => 'TPBank',
        '970403' => 'Sacombank',
    );
}

function tnar_settings() {
    $s = get_option('tnar_settings', array());
    return wp_parse_args(is_array($s) ? $s : array(), tnar_defaults());
}

register_activation_hook(__FILE__, function () {
    TNAR_DB::install();
    $s = tnar_settings();
    if (empty($s['google_secret'])) {
        $s['google_secret'] = wp_generate_password(32, false, false);
    }
    if (empty($s['sepay_key'])) {
        $s['sepay_key'] = wp_generate_password(32, false, false);
    }
    update_option('tnar_settings', $s);
    if (!wp_next_scheduled('tnar_hourly')) {
        wp_schedule_event(time() + 60, 'hourly', 'tnar_hourly');
    }
    TNAR_Report::add_rewrite();
    TNAR_Front::add_rewrite();
    flush_rewrite_rules();
    update_option('tnar_rewrite_ver', TNAR_VERSION);
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('tnar_hourly');
    wp_clear_scheduled_hook('tnar_zalo_flush');
    flush_rewrite_rules();
});

add_action('plugins_loaded', function () {
    if (get_option('tnar_db_version') !== TNAR_VERSION) {
        TNAR_DB::install();
    }
});

/** Việc chạy mỗi giờ: lấy số Facebook rồi kiểm tra cảnh báo */
add_action('tnar_hourly', function () {
    TNAR_Meta::sync_all();
    TNAR_Alert::check_all();
    TNAR_Alert::check_stale();
    TNAR_Zalo::monthly_cron();
    TNAR_Zalo::flush();
    TNAR_Zalo::prune();
});

// Cập nhật plugin bằng cách tải đè không chạy hook kích hoạt → tự làm mới đường dẫn khi đổi phiên bản
add_action('init', function () {
    // Tải đè plugin không chạy hook kích hoạt → tự đặt lại lịch chạy mỗi giờ nếu thiếu
    if (!wp_next_scheduled('tnar_hourly')) {
        wp_schedule_event(time() + 120, 'hourly', 'tnar_hourly');
    }
    if (get_option('tnar_rewrite_ver') !== TNAR_VERSION) {
        flush_rewrite_rules();
        update_option('tnar_rewrite_ver', TNAR_VERSION);
    }
}, 99);

TNAR_Updater::init();
TNAR_Rest::init();
TNAR_Zalo::init();
TNAR_Report::init();
TNAR_Front::init();
if (is_admin()) {
    TNAR_Admin::init();
}
