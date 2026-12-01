<?php
/**
 * wp-admin: chỉ còn 1 trang để mở trang quản lý trên web và đặt mật khẩu.
 * Toàn bộ quản lý (khách, tiền, tài khoản, chiến dịch, cài đặt) nằm ở /quan-ly-bao-cao/.
 */
if (!defined('ABSPATH')) exit;

class TNAR_Admin {

    public static function init() {
        add_action('admin_menu', function () {
            add_menu_page('Báo cáo QC', 'Báo cáo QC', 'manage_options', 'tnar', array(__CLASS__, 'page'), 'dashicons-chart-bar', 26);
        });
        add_action('admin_post_tnar_front_pass', array(__CLASS__, 'save_pass'));
    }

    public static function page() {
        $has = (bool) get_option('tnar_front_pass');
        $n = get_transient('tnar_notice_' . get_current_user_id());
        if ($n) delete_transient('tnar_notice_' . get_current_user_id());
        echo '<div class="wrap"><h1>Báo cáo quảng cáo</h1>';
        if ($n) echo '<div class="notice notice-' . esc_attr($n['type']) . ' is-dismissible"><p>' . esc_html($n['msg']) . '</p></div>';
        echo '<p style="font-size:15px">Mọi việc quản lý (khách hàng, tài khoản & chiến dịch, tiền khách chuyển, cài đặt) làm ở trang quản lý trên web:</p>';
        echo '<p><a class="button button-primary button-hero" href="' . esc_url(TNAR_Front::url()) . '" target="_blank">Mở trang quản lý →</a></p>';
        echo '<p><code>' . esc_html(TNAR_Front::url()) . '</code></p>';
        echo '<h2>Mật khẩu trang quản lý</h2><p>' . ($has ? '<span style="color:#008a20">● Đã đặt mật khẩu.</span> Đặt lại nếu quên:' : '<span style="color:#d63638">● Chưa đặt mật khẩu.</span> Đặt để đăng nhập từ máy khác / điện thoại (khi đang đăng nhập WordPress admin thì vào thẳng):') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('tnar_front_pass');
        echo '<input type="hidden" name="action" value="tnar_front_pass">';
        echo '<input type="password" name="p1" placeholder="Mật khẩu mới (≥ 8 ký tự)" autocomplete="new-password" required> <input type="password" name="p2" placeholder="Nhập lại" autocomplete="new-password" required> ';
        submit_button('Lưu mật khẩu', 'secondary', 'submit', false);
        echo '</form></div>';
    }

    public static function save_pass() {
        if (!current_user_can('manage_options')) wp_die('Không có quyền');
        check_admin_referer('tnar_front_pass');
        $r = TNAR_Service::set_front_password(wp_unslash($_POST['p1'] ?? ''), wp_unslash($_POST['p2'] ?? ''));
        set_transient('tnar_notice_' . get_current_user_id(), array('msg' => $r['msg'], 'type' => $r['ok'] ? 'success' : 'error'), 60);
        wp_safe_redirect(admin_url('admin.php?page=tnar'));
        exit;
    }
}
