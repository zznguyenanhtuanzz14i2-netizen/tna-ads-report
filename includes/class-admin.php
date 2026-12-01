<?php
/** Trang quản trị: Tổng quan, Khách hàng, Tiền khách chuyển, Cài đặt */
if (!defined('ABSPATH')) exit;

class TNAR_Admin {

    const CAP = 'manage_options';

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        foreach (array('save_client', 'delete_client', 'save_payment', 'delete_payment', 'save_settings', 'sync_meta', 'test_alert', 'new_secret', 'new_token') as $a) {
            add_action('admin_post_tnar_' . $a, array(__CLASS__, 'h_' . $a));
        }
    }

    public static function menu() {
        add_menu_page('Báo cáo QC', 'Báo cáo QC', self::CAP, 'tnar', array(__CLASS__, 'page_overview'), 'dashicons-chart-bar', 26);
        add_submenu_page('tnar', 'Tổng quan', 'Tổng quan', self::CAP, 'tnar', array(__CLASS__, 'page_overview'));
        add_submenu_page('tnar', 'Khách hàng', 'Khách hàng', self::CAP, 'tnar-clients', array(__CLASS__, 'page_clients'));
        add_submenu_page('tnar', 'Tiền khách chuyển', 'Tiền khách chuyển', self::CAP, 'tnar-payments', array(__CLASS__, 'page_payments'));
        add_submenu_page('tnar', 'Cài đặt', 'Cài đặt', self::CAP, 'tnar-settings', array(__CLASS__, 'page_settings'));
    }

    /* ---------------- tiện ích ---------------- */

    private static function guard($action) {
        if (!current_user_can(self::CAP)) wp_die('Không có quyền');
        check_admin_referer('tnar_' . $action);
    }

    private static function back($page, $msg, $type = 'success', $extra = array()) {
        set_transient('tnar_notice_' . get_current_user_id(), array('msg' => $msg, 'type' => $type), 60);
        wp_safe_redirect(add_query_arg(array_merge(array('page' => $page), $extra), admin_url('admin.php')));
        exit;
    }

    private static function notice() {
        $k = 'tnar_notice_' . get_current_user_id();
        $n = get_transient($k);
        if ($n) {
            delete_transient($k);
            echo '<div class="notice notice-' . esc_attr($n['type']) . ' is-dismissible"><p>' . nl2br(esc_html($n['msg'])) . '</p></div>';
        }
    }

    private static function money($v) { return number_format((float) $v, 0, ',', '.'); }

    private static function style() {
        echo '<style>.tnar-num{text-align:right!important;white-space:nowrap}.tnar-neg{color:#d63638;font-weight:600}.tnar-warn td{background:#fcf0f1}.tnar-form th{width:230px}.tnar-code{font-family:monospace;background:#f6f7f7;padding:2px 6px;border-radius:4px;user-select:all}.tnar-muted{color:#646970}</style>';
    }

    /* ---------------- Tổng quan ---------------- */

    public static function page_overview() {
        self::style();
        $clients = TNAR_DB::clients();
        $meta_log = get_option('tnar_meta_log');
        $g_last = get_option('tnar_google_last');
        $alert_log = get_option('tnar_alert_log');
        $next = wp_next_scheduled('tnar_hourly');
        echo '<div class="wrap"><h1 class="wp-heading-inline">Báo cáo quảng cáo – Tổng quan</h1> ';
        echo '<a class="page-title-action" href="' . esc_url(admin_url('admin.php?page=tnar-clients&edit=new')) . '">Thêm khách</a>';
        echo '<a class="page-title-action" href="' . esc_url(admin_url('admin.php?page=tnar-payments')) . '">Nhập tiền khách chuyển</a><hr class="wp-header-end">';
        self::notice();

        echo '<table class="widefat striped"><thead><tr><th>Khách</th><th class="tnar-num">Chi phí tháng</th><th class="tnar-num">Phí DV</th><th class="tnar-num">VAT</th><th class="tnar-num">Phải thu</th><th class="tnar-num">Đã chuyển (tháng)</th><th class="tnar-num">Số dư hiện tại</th><th class="tnar-num">TB trừ/ngày</th><th class="tnar-num">Còn chạy</th><th>Link báo cáo</th></tr></thead><tbody>';
        if (!$clients) echo '<tr><td colspan="10">Chưa có khách. <a href="' . esc_url(admin_url('admin.php?page=tnar-clients&edit=new')) . '">Thêm khách đầu tiên</a></td></tr>';
        $tot = array('spend' => 0, 'fee' => 0, 'vat' => 0, 'total' => 0, 'paid' => 0, 'pos' => 0, 'neg' => 0);
        foreach ($clients as $c) {
            $sum = TNAR_DB::summary($c);
            $r = $sum['current'] ?: array('spend' => 0, 'fee' => 0, 'vat' => 0, 'total' => 0, 'paid' => 0);
            $warn = $c['active'] && $sum['days_left'] !== null && $sum['days_left'] < (float) $c['alert_days'];
            if ($c['active']) {
                foreach (array('spend', 'fee', 'vat', 'total', 'paid') as $k) $tot[$k] += $r[$k];
                if ($sum['balance'] >= 0) $tot['pos'] += $sum['balance']; else $tot['neg'] += $sum['balance'];
            }
            echo '<tr class="' . ($warn ? 'tnar-warn' : '') . '">';
            echo '<td><a href="' . esc_url(admin_url('admin.php?page=tnar-clients&edit=' . $c['id'])) . '"><b>' . esc_html($c['name']) . '</b></a>' . ($c['active'] ? '' : ' <span class="tnar-muted">(tạm tắt)</span>') . '</td>';
            echo '<td class="tnar-num">' . self::money($r['spend']) . '</td><td class="tnar-num">' . self::money($r['fee']) . '</td><td class="tnar-num">' . self::money($r['vat']) . '</td><td class="tnar-num"><b>' . self::money($r['total']) . '</b></td><td class="tnar-num">' . self::money($r['paid']) . '</td>';
            echo '<td class="tnar-num ' . ($sum['balance'] < 0 ? 'tnar-neg' : '') . '"><b>' . self::money($sum['balance']) . '</b></td>';
            echo '<td class="tnar-num">' . self::money($sum['burn']) . '</td>';
            echo '<td class="tnar-num ' . ($warn ? 'tnar-neg' : '') . '">' . ($sum['days_left'] === null ? '—' : esc_html(number_format(max(0, $sum['days_left']), 1, ',', '.')) . ' ngày') . '</td>';
            echo '<td><a href="' . esc_url(TNAR_Report::url($c)) . '" target="_blank">Mở</a> · <a href="#" onclick="navigator.clipboard.writeText(\'' . esc_js(TNAR_Report::url($c)) . '\');this.textContent=\'Đã copy\';return false;">Copy link</a></td></tr>';
        }
        if ($clients) {
            echo '<tr style="font-weight:700"><td>Tổng (khách đang chạy)</td><td class="tnar-num">' . self::money($tot['spend']) . '</td><td class="tnar-num">' . self::money($tot['fee']) . '</td><td class="tnar-num">' . self::money($tot['vat']) . '</td><td class="tnar-num">' . self::money($tot['total']) . '</td><td class="tnar-num">' . self::money($tot['paid']) . '</td><td class="tnar-num">Khách còn dư: ' . self::money($tot['pos']) . '<br><span class="tnar-neg">Khách đang thiếu: ' . self::money(-$tot['neg']) . '</span></td><td></td><td></td><td></td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="tnar-muted">Đơn vị: VNĐ. Tháng hiện tại: ' . esc_html(current_time('m/Y')) . '. "Còn chạy" = số dư ÷ (chi phí TB 7 ngày gần nhất × (1 + % phí) × (1 + VAT)). Dòng tô đỏ = dưới ngưỡng cảnh báo.</p>';

        echo '<h2>Đồng bộ dữ liệu</h2><table class="widefat" style="max-width:900px"><tbody>';
        echo '<tr><td style="width:200px"><b>Facebook</b></td><td>';
        if ($meta_log) echo 'Lần chạy cuối: ' . esc_html($meta_log['time']) . '<br><pre style="white-space:pre-wrap;margin:4px 0">' . esc_html(implode("\n", $meta_log['lines']) ?: '(chưa gán tài khoản Facebook nào)') . '</pre>';
        else echo 'Chưa chạy lần nào.';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:6px">';
        wp_nonce_field('tnar_sync_meta');
        echo '<input type="hidden" name="action" value="tnar_sync_meta">Lấy lại từ ngày <input type="date" name="since" value="' . esc_attr(current_time('Y-m') . '-01') . '"> ';
        submit_button('Đồng bộ Facebook ngay', 'secondary', 'submit', false);
        echo '</form></td></tr>';
        echo '<tr><td><b>Google Ads (Script MCC)</b></td><td>' . ($g_last ? 'Nhận dữ liệu lần cuối: ' . esc_html($g_last) : 'Chưa nhận dữ liệu. Xem hướng dẫn cài Script ở trang <a href="' . esc_url(admin_url('admin.php?page=tnar-settings')) . '">Cài đặt</a>.') . '</td></tr>';
        echo '<tr><td><b>Lịch chạy tự động</b></td><td>' . ($next ? 'Lần tới: ' . esc_html(get_date_from_gmt(date('Y-m-d H:i:s', $next), 'H:i d/m/Y')) : '<span class="tnar-neg">Chưa có lịch – hãy tắt rồi bật lại plugin</span>') . '</td></tr>';
        echo '<tr><td><b>Email cảnh báo</b></td><td>' . ($alert_log ? 'Gửi lần cuối ' . esc_html($alert_log['time']) . ' cho: ' . esc_html(implode(', ', $alert_log['clients'])) : 'Chưa gửi lần nào.') . '</td></tr>';
        echo '</tbody></table></div>';
    }

    /* ---------------- Khách hàng ---------------- */

    public static function page_clients() {
        self::style();
        $edit = isset($_GET['edit']) ? sanitize_text_field(wp_unslash($_GET['edit'])) : '';
        echo '<div class="wrap">';
        if ($edit !== '') {
            $c = $edit === 'new' ? null : TNAR_DB::client((int) $edit);
            if ($edit !== 'new' && !$c) { echo '<h1>Không tìm thấy khách</h1><p><a href="' . esc_url(admin_url('admin.php?page=tnar-clients')) . '">← Danh sách khách</a></p></div>'; return; }
            self::client_form($c);
            echo '</div>';
            return;
        }
        echo '<h1 class="wp-heading-inline">Khách hàng</h1> <a class="page-title-action" href="' . esc_url(admin_url('admin.php?page=tnar-clients&edit=new')) . '">Thêm khách</a><hr class="wp-header-end">';
        self::notice();
        $seen = TNAR_DB::seen_all();
        echo '<table class="widefat striped"><thead><tr><th>Tên</th><th>Tài khoản QC</th><th>Phí DV</th><th>Bắt đầu</th><th>Email</th><th>Trạng thái</th></tr></thead><tbody>';
        $clients = TNAR_DB::clients();
        if (!$clients) echo '<tr><td colspan="6">Chưa có khách.</td></tr>';
        foreach ($clients as $c) {
            $accs = array();
            foreach (TNAR_DB::accounts($c['id']) as $a) {
                $nm = $seen[$a['platform'] . ':' . $a['account_id']]['name'] ?? '';
                $accs[] = ($a['platform'] === 'meta' ? 'FB ' : 'GG ') . TNAR_DB::fmt_account($a['platform'], $a['account_id']) . ($nm ? ' (' . $nm . ')' : '');
            }
            $fee = $c['fee_type'] === 'fixed' ? 'Cố định ' . self::money($c['fee_fixed']) . 'đ/tháng' : ((float) $c['fee_percent'] > 0 ? (float) $c['fee_percent'] . '%' : 'Theo bậc (15%/10%)');
            echo '<tr><td><a href="' . esc_url(admin_url('admin.php?page=tnar-clients&edit=' . $c['id'])) . '"><b>' . esc_html($c['name']) . '</b></a></td><td>' . esc_html(implode(', ', $accs) ?: '—') . '</td><td>' . esc_html($fee) . '</td><td>' . esc_html($c['start_month']) . '</td><td>' . esc_html($c['emails']) . '</td><td>' . ($c['active'] ? 'Đang chạy' : 'Tạm tắt') . '</td></tr>';
        }
        echo '</tbody></table>';

        // Tài khoản Google đã gửi dữ liệu nhưng chưa gán cho khách nào
        $assigned = array();
        foreach (TNAR_DB::accounts() as $a) $assigned[$a['platform'] . ':' . $a['account_id']] = true;
        $free = array_filter($seen, function ($r) use ($assigned) { return !isset($assigned[$r['platform'] . ':' . $r['account_id']]); });
        if ($free) {
            echo '<h2>Tài khoản đã có dữ liệu nhưng chưa gán khách</h2><table class="widefat striped" style="max-width:800px"><thead><tr><th>Nền tảng</th><th>ID</th><th>Tên</th><th>Tiền tệ</th></tr></thead><tbody>';
            foreach ($free as $r) echo '<tr><td>' . ($r['platform'] === 'meta' ? 'Facebook' : 'Google') . '</td><td><span class="tnar-code">' . esc_html(TNAR_DB::fmt_account($r['platform'], $r['account_id'])) . '</span></td><td>' . esc_html($r['name']) . '</td><td>' . esc_html($r['currency']) . '</td></tr>';
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    private static function client_form($c) {
        $is_new = !$c;
        if ($is_new) {
            $c = array('id' => 0, 'name' => '', 'emails' => '', 'fee_type' => 'percent', 'fee_percent' => '', 'fee_fixed' => 0, 'opening_balance' => 0, 'start_month' => current_time('Y-m'), 'alert_days' => 3, 'alert_client' => 1, 'active' => 1, 'token' => '');
        }
        $meta = array(); $google = array();
        if (!$is_new) foreach (TNAR_DB::accounts($c['id']) as $a) { if ($a['platform'] === 'meta') $meta[] = $a['account_id']; else $google[] = TNAR_DB::fmt_account('google', $a['account_id']); }
        echo '<h1>' . ($is_new ? 'Thêm khách' : 'Sửa khách: ' . esc_html($c['name'])) . '</h1>';
        self::notice();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('tnar_save_client');
        echo '<input type="hidden" name="action" value="tnar_save_client"><input type="hidden" name="id" value="' . (int) $c['id'] . '">';
        echo '<table class="form-table tnar-form">';
        echo '<tr><th>Tên khách / đại lý *</th><td><input name="name" class="regular-text" required value="' . esc_attr($c['name']) . '"></td></tr>';
        echo '<tr><th>Email khách</th><td><input name="emails" class="regular-text" value="' . esc_attr($c['emails']) . '"><p class="description">Nhiều email cách nhau dấu phẩy.</p></td></tr>';
        echo '<tr><th>ID tài khoản Facebook</th><td><input name="meta_ids" class="regular-text" value="' . esc_attr(implode(', ', $meta)) . '"><p class="description">VD: <code>1234567890123456</code> (có hay không có "act_" đều được). Nhiều ID cách nhau dấu phẩy.</p></td></tr>';
        echo '<tr><th>ID tài khoản Google Ads</th><td><input name="google_ids" class="regular-text" value="' . esc_attr(implode(', ', $google)) . '"><p class="description">VD: <code>123-456-7890</code>. Nhiều ID cách nhau dấu phẩy.</p></td></tr>';
        echo '<tr><th>Cách tính phí dịch vụ</th><td>';
        echo '<label><input type="radio" name="fee_type" value="percent" ' . checked($c['fee_type'], 'percent', false) . '> Theo % chi phí</label> &nbsp; <input name="fee_percent" type="number" step="0.1" min="0" max="100" style="width:90px" value="' . esc_attr((float) $c['fee_percent'] > 0 ? (float) $c['fee_percent'] : '') . '" placeholder="tự động">%';
        echo '<p class="description">Để trống = theo bậc trong Cài đặt (dưới 10tr/tháng: 15%, từ 10tr: 10%).</p>';
        echo '<label><input type="radio" name="fee_type" value="fixed" ' . checked($c['fee_type'], 'fixed', false) . '> Cố định</label> &nbsp; <input name="fee_fixed" style="width:150px" value="' . esc_attr($c['fee_fixed'] ? self::money($c['fee_fixed']) : '') . '"> đ/tháng';
        echo '<p class="description">Phí cố định chỉ tính ở tháng có phát sinh chi tiêu.</p></td></tr>';
        echo '<tr><th>Tháng bắt đầu tính</th><td><input type="month" name="start_month" value="' . esc_attr($c['start_month']) . '"></td></tr>';
        echo '<tr><th>Số dư đầu kỳ</th><td><input name="opening_balance" style="width:180px" value="' . esc_attr(self::money($c['opening_balance'])) . '"> đ<p class="description">Số dư khách còn lại trước tháng bắt đầu (âm = khách đang nợ, VD: -2.000.000).</p></td></tr>';
        echo '<tr><th>Cảnh báo khi còn chạy dưới</th><td><input name="alert_days" type="number" step="0.5" min="0" style="width:80px" value="' . esc_attr((float) $c['alert_days']) . '"> ngày &nbsp; <label><input type="checkbox" name="alert_client" value="1" ' . checked($c['alert_client'], 1, false) . '> Gửi cả cho khách (bỏ chọn = chỉ gửi mình)</label></td></tr>';
        echo '<tr><th>Trạng thái</th><td><label><input type="checkbox" name="active" value="1" ' . checked($c['active'], 1, false) . '> Đang chạy (bỏ chọn = tắt link báo cáo, ngừng đồng bộ và cảnh báo)</label></td></tr>';
        if (!$is_new) echo '<tr><th>Link báo cáo</th><td><a class="tnar-code" href="' . esc_url(TNAR_Report::url($c)) . '" target="_blank">' . esc_html(TNAR_Report::url($c)) . '</a></td></tr>';
        echo '</table>';
        submit_button($is_new ? 'Thêm khách' : 'Lưu');
        echo '</form>';

        if (!$is_new) {
            echo '<hr><p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
            wp_nonce_field('tnar_test_alert');
            echo '<input type="hidden" name="action" value="tnar_test_alert"><input type="hidden" name="id" value="' . (int) $c['id'] . '">';
            submit_button('Gửi thử email cảnh báo cho mình', 'secondary', 'submit', false);
            echo '</form> ';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline" onsubmit="return confirm(\'Link cũ sẽ không mở được nữa. Tiếp tục?\')">';
            wp_nonce_field('tnar_new_token');
            echo '<input type="hidden" name="action" value="tnar_new_token"><input type="hidden" name="id" value="' . (int) $c['id'] . '">';
            submit_button('Đổi link báo cáo', 'secondary', 'submit', false);
            echo '</form> ';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline" onsubmit="return confirm(\'Xoá khách này cùng toàn bộ lịch sử tiền chuyển? Không thể hoàn tác. Nếu chỉ tạm dừng, hãy bỏ chọn Đang chạy.\')">';
            wp_nonce_field('tnar_delete_client');
            echo '<input type="hidden" name="action" value="tnar_delete_client"><input type="hidden" name="id" value="' . (int) $c['id'] . '">';
            submit_button('Xoá khách', 'delete', 'submit', false);
            echo '</form></p>';
        }
    }

    public static function h_save_client() {
        self::guard('save_client');
        $r = TNAR_Service::save_client(wp_unslash($_POST));
        self::back('tnar-clients', $r['msg'], !$r['ok'] ? 'error' : (!empty($r['warn']) ? 'warning' : 'success'), array('edit' => $r['id'] ?: 'new'));
    }

    public static function h_delete_client() {
        self::guard('delete_client');
        $r = TNAR_Service::delete_client($_POST['id'] ?? 0);
        self::back('tnar-clients', $r['msg']);
    }

    public static function h_new_token() {
        self::guard('new_token');
        $id = (int) ($_POST['id'] ?? 0);
        $r = TNAR_Service::new_token($id);
        self::back('tnar-clients', $r['msg'], 'success', array('edit' => $id));
    }

    public static function h_test_alert() {
        self::guard('test_alert');
        $id = (int) ($_POST['id'] ?? 0);
        $r = TNAR_Service::test_alert($id);
        self::back('tnar-clients', $r['msg'], $r['ok'] ? 'success' : 'error', array('edit' => $id));
    }

    /* ---------------- Tiền khách chuyển ---------------- */

    public static function page_payments() {
        self::style();
        $clients = TNAR_DB::clients();
        $filter = (int) ($_GET['client'] ?? 0);
        echo '<div class="wrap"><h1>Tiền khách chuyển</h1>';
        self::notice();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="background:#fff;border:1px solid #dcdcde;padding:12px 16px;max-width:900px">';
        wp_nonce_field('tnar_save_payment');
        echo '<input type="hidden" name="action" value="tnar_save_payment">';
        echo '<p><select name="client_id" required><option value="">— Chọn khách —</option>';
        foreach ($clients as $c) echo '<option value="' . (int) $c['id'] . '" ' . selected($filter, (int) $c['id'], false) . '>' . esc_html($c['name']) . '</option>';
        echo '</select> <input type="date" name="pay_date" value="' . esc_attr(current_time('Y-m-d')) . '" required> ';
        echo '<input name="amount" placeholder="Số tiền, VD 5.000.000" required style="width:180px"> ';
        echo '<input name="note" placeholder="Ghi chú (VD: CK Vietcombank)" style="width:240px"> ';
        submit_button('Thêm', 'primary', 'submit', false);
        echo '</p><p class="description">Nhập số âm nếu cần điều chỉnh/hoàn tiền. Tiền tính vào tháng của ngày chuyển.</p></form>';

        echo '<form method="get" style="margin:16px 0 8px"><input type="hidden" name="page" value="tnar-payments"><select name="client" onchange="this.form.submit()"><option value="0">Tất cả khách</option>';
        foreach ($clients as $c) echo '<option value="' . (int) $c['id'] . '" ' . selected($filter, (int) $c['id'], false) . '>' . esc_html($c['name']) . '</option>';
        echo '</select></form>';
        echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Ngày</th><th>Khách</th><th class="tnar-num">Số tiền</th><th>Ghi chú</th><th></th></tr></thead><tbody>';
        $rows = TNAR_DB::payments($filter ?: null);
        if (!$rows) echo '<tr><td colspan="5">Chưa có.</td></tr>';
        foreach ($rows as $r) {
            echo '<tr><td>' . esc_html(date('d/m/Y', strtotime($r['pay_date']))) . '</td><td>' . esc_html($r['client_name']) . '</td><td class="tnar-num">' . self::money($r['amount']) . '</td><td>' . esc_html($r['note']) . '</td><td>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Xoá khoản này?\')">';
            wp_nonce_field('tnar_delete_payment');
            echo '<input type="hidden" name="action" value="tnar_delete_payment"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button class="button-link" style="color:#b32d2e">Xoá</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public static function h_save_payment() {
        self::guard('save_payment');
        $r = TNAR_Service::add_payment(wp_unslash($_POST));
        self::back('tnar-payments', $r['msg'], $r['ok'] ? 'success' : 'error', isset($r['client_id']) ? array('client' => $r['client_id']) : array());
    }

    public static function h_delete_payment() {
        self::guard('delete_payment');
        $r = TNAR_Service::delete_payment($_POST['id'] ?? 0);
        self::back('tnar-payments', $r['msg']);
    }

    /* ---------------- Cài đặt ---------------- */

    public static function page_settings() {
        self::style();
        $s = tnar_settings();
        $endpoint = rest_url('tnar/v1/google');
        echo '<div class="wrap"><h1>Cài đặt báo cáo quảng cáo</h1>';
        self::notice();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('tnar_save_settings');
        echo '<input type="hidden" name="action" value="tnar_save_settings"><table class="form-table tnar-form">';
        echo '<tr><th colspan="2"><h2 style="margin:0">Facebook</h2></th></tr>';
        echo '<tr><th>Token System User</th><td><input type="password" name="meta_token" class="large-text" value="" autocomplete="new-password" placeholder="' . ($s['meta_token'] ? 'Đã lưu token (…' . esc_attr(substr($s['meta_token'], -6)) . ') – để trống nếu không đổi' : 'Dán token vào đây') . '"><p class="description">Business Settings → Người dùng hệ thống → Tạo token (quyền <code>ads_read</code>, hết hạn: Không bao giờ). Gán các tài khoản quảng cáo cho người dùng hệ thống này.</p></td></tr>';
        echo '<tr><th>Phiên bản Graph API</th><td><input name="meta_version" value="' . esc_attr($s['meta_version']) . '" style="width:100px"> <span class="description">Khi Facebook báo phiên bản hết hạn thì đổi lên số mới hơn.</span></td></tr>';
        echo '<tr><th>Mỗi giờ lấy lại số của</th><td><input type="number" name="meta_days_back" min="1" max="30" value="' . (int) $s['meta_days_back'] . '" style="width:70px"> ngày gần nhất <span class="description">(Facebook có thể điều chỉnh số của 1–3 ngày trước)</span></td></tr>';

        echo '<tr><th colspan="2"><h2 style="margin:0">Google Ads (Script trong MCC)</h2></th></tr>';
        echo '<tr><th>Địa chỉ nhận dữ liệu</th><td><span class="tnar-code">' . esc_html($endpoint) . '</span></td></tr>';
        echo '<tr><th>Khoá bí mật</th><td><span class="tnar-code">' . esc_html($s['google_secret']) . '</span> <button class="button" form="tnar-new-secret">Tạo khoá mới</button><p class="description">Dán 2 dòng trên vào đầu file <code>google-ads-script.js</code> (đi kèm plugin), rồi dán script vào MCC → Công cụ → Tập lệnh, đặt lịch chạy Hằng giờ.</p></td></tr>';

        echo '<tr><th colspan="2"><h2 style="margin:0">Cách tính tiền</h2></th></tr>';
        echo '<tr><th>VAT</th><td><input type="number" step="0.1" name="vat_rate" value="' . esc_attr($s['vat_rate']) . '" style="width:80px">% <span class="description">tính trên (chi phí + phí dịch vụ)</span></td></tr>';
        echo '<tr><th>Phí theo bậc</th><td>Chi phí tháng dưới <input name="tier_threshold" value="' . esc_attr(self::money($s['tier_threshold'])) . '" style="width:130px"> đ: <input type="number" step="0.1" name="fee_low" value="' . esc_attr($s['fee_low']) . '" style="width:70px">% ; từ mức này trở lên: <input type="number" step="0.1" name="fee_high" value="' . esc_attr($s['fee_high']) . '" style="width:70px">%</td></tr>';

        echo '<tr><th colspan="2"><h2 style="margin:0">Cảnh báo email</h2></th></tr>';
        echo '<tr><th>Bật cảnh báo</th><td><label><input type="checkbox" name="alert_enabled" value="1" ' . checked($s['alert_enabled'], 1, false) . '> Gửi email khi số dư chỉ đủ chạy dưới số ngày đặt ở từng khách</label></td></tr>';
        echo '<tr><th>Email của mình</th><td><input type="email" name="admin_email" class="regular-text" value="' . esc_attr($s['admin_email']) . '"></td></tr>';
        echo '<tr><th>Chỉ gửi trong khung giờ</th><td><input type="number" name="alert_hour_from" min="0" max="23" value="' . (int) $s['alert_hour_from'] . '" style="width:60px">h đến <input type="number" name="alert_hour_to" min="1" max="24" value="' . (int) $s['alert_hour_to'] . '" style="width:60px">h <span class="description">(giờ theo Cài đặt → Chung của WordPress; tối đa 1 email/khách/ngày)</span></td></tr>';

        echo '<tr><th colspan="2"><h2 style="margin:0">Trang quản lý trên web</h2></th></tr>';
        echo '<tr><th>Địa chỉ</th><td><a class="tnar-code" href="' . esc_url(TNAR_Front::url()) . '" target="_blank">' . esc_html(TNAR_Front::url()) . '</a> ' . (get_option('tnar_front_pass') ? '<span style="color:#008a20">● Đã đặt mật khẩu</span>' : '<span class="tnar-neg">● Chưa đặt mật khẩu</span>') . '</td></tr>';
        echo '<tr><th>Mật khẩu mới</th><td><input type="password" name="front_pass" autocomplete="new-password" style="width:220px"> nhập lại <input type="password" name="front_pass2" autocomplete="new-password" style="width:220px"><p class="description">Tối thiểu 8 ký tự. Để trống nếu không đổi.</p></td></tr>';
        echo '<tr><th colspan="2"><h2 style="margin:0">Link báo cáo</h2></th></tr>';
        echo '<tr><th>Đường dẫn</th><td>' . esc_html(home_url('/')) . '<input name="report_slug" value="' . esc_attr($s['report_slug']) . '" style="width:120px">/&lt;mã khách&gt;/</td></tr>';
        echo '</table>';
        submit_button('Lưu cài đặt');
        echo '</form>';
        echo '<form id="tnar-new-secret" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Script Google đang dùng khoá cũ sẽ bị từ chối cho tới khi bạn cập nhật khoá mới. Tiếp tục?\')">';
        wp_nonce_field('tnar_new_secret');
        echo '<input type="hidden" name="action" value="tnar_new_secret"></form>';

        echo '<h2>Cron thật trên hosting (nên làm)</h2><p>Lịch tự động của WordPress chỉ chạy khi có người truy cập web. Vào cPanel → Cron Jobs, thêm lệnh chạy <b>mỗi 15 phút</b>:</p>';
        echo '<p><span class="tnar-code">wget -q -O - ' . esc_html(site_url('wp-cron.php?doing_wp_cron')) . ' &gt;/dev/null 2&gt;&amp;1</span></p></div>';
    }

    public static function h_save_settings() {
        self::guard('save_settings');
        $p = wp_unslash($_POST);
        $r = TNAR_Service::save_settings($p);
        $msg = $r['msg'];
        if (!empty($p['front_pass'])) {
            $pr = TNAR_Service::set_front_password($p['front_pass'], $p['front_pass2'] ?? '');
            $msg .= "\n" . $pr['msg'];
            if (!$pr['ok']) self::back('tnar-settings', $msg, 'error');
        }
        self::back('tnar-settings', $msg);
    }

    public static function h_new_secret() {
        self::guard('new_secret');
        $r = TNAR_Service::new_secret();
        self::back('tnar-settings', $r['msg']);
    }

    public static function h_sync_meta() {
        self::guard('sync_meta');
        $r = TNAR_Service::sync_meta(sanitize_text_field(wp_unslash($_POST['since'] ?? '')));
        self::back('tnar', $r['msg'], $r['ok'] ? 'success' : 'error');
    }
}
