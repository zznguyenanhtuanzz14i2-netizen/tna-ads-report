<?php
/**
 * Logic lưu dữ liệu dùng chung cho trang wp-admin và trang quản lý trên web (/quan-ly-bao-cao/).
 * Mọi hàm nhận mảng đã wp_unslash và trả về ['ok' => bool, 'msg' => string, ...].
 */
if (!defined('ABSPATH')) exit;

class TNAR_Service {

    private static function money($v) { return number_format((float) $v, 0, ',', '.'); }

    public static function save_client($p) {
        global $wpdb;
        $id = (int) ($p['id'] ?? 0);
        if ($id && !TNAR_DB::client($id)) return array('ok' => false, 'msg' => 'Không tìm thấy khách', 'id' => 0);
        $start = preg_match('/^\d{4}-\d{2}$/', $p['start_month'] ?? '') ? $p['start_month'] : current_time('Y-m');
        $fee_type = (($p['fee_type'] ?? '') === 'fixed') ? 'fixed' : 'percent';
        $fee_pct = trim((string) ($p['fee_percent'] ?? ''));
        $data = array(
            'name'            => sanitize_text_field($p['name'] ?? ''),
            'emails'          => sanitize_text_field($p['emails'] ?? ''),
            'fee_type'        => $fee_type,
            'fee_percent'     => $fee_pct === '' ? null : max(0, min(100, (float) str_replace(',', '.', $fee_pct))),
            'fee_fixed'       => max(0, TNAR_DB::parse_money($p['fee_fixed'] ?? 0)),
            'opening_balance' => TNAR_DB::parse_money($p['opening_balance'] ?? 0),
            'start_month'     => $start,
            'alert_days'      => max(0, (float) str_replace(',', '.', (string) ($p['alert_days'] ?? 3))),
            'alert_client'    => empty($p['alert_client']) ? 0 : 1,
            'active'          => empty($p['active']) ? 0 : 1,
        );
        if ($data['name'] === '') return array('ok' => false, 'msg' => 'Thiếu tên khách', 'id' => $id);
        if ($fee_type === 'fixed' && $data['fee_fixed'] <= 0) return array('ok' => false, 'msg' => 'Chọn phí cố định thì phải nhập số tiền phí', 'id' => $id);

        if ($id) {
            $wpdb->update(TNAR_DB::t('clients'), $data, array('id' => $id));
        } else {
            $data['token'] = wp_generate_password(24, false, false);
            $data['created_at'] = current_time('mysql');
            $wpdb->insert(TNAR_DB::t('clients'), $data);
            $id = (int) $wpdb->insert_id;
        }
        $split = function ($v) { return array_filter(array_map('trim', preg_split('/[,\s;]+/', (string) $v))); };
        $errors = array_merge(
            TNAR_DB::set_accounts($id, 'meta', $split($p['meta_ids'] ?? '')),
            TNAR_DB::set_accounts($id, 'google', $split($p['google_ids'] ?? ''))
        );
        if ($errors) return array('ok' => true, 'warn' => true, 'msg' => "Đã lưu, nhưng:\n" . implode("\n", $errors), 'id' => $id);
        return array('ok' => true, 'msg' => 'Đã lưu khách ' . $data['name'] . '. Bấm "Đồng bộ Facebook ngay" ở Tổng quan để lấy số liền.', 'id' => $id);
    }

    public static function delete_client($id) {
        global $wpdb;
        $id = (int) $id;
        $wpdb->delete(TNAR_DB::t('accounts'), array('client_id' => $id));
        $wpdb->delete(TNAR_DB::t('payments'), array('client_id' => $id));
        $wpdb->delete(TNAR_DB::t('clients'), array('id' => $id));
        return array('ok' => true, 'msg' => 'Đã xoá khách.');
    }

    public static function new_token($id) {
        global $wpdb;
        $wpdb->update(TNAR_DB::t('clients'), array('token' => wp_generate_password(24, false, false)), array('id' => (int) $id));
        return array('ok' => true, 'msg' => 'Đã đổi link báo cáo. Nhớ gửi link mới cho khách.');
    }

    public static function test_alert($id) {
        $c = TNAR_DB::client((int) $id);
        if (!$c) return array('ok' => false, 'msg' => 'Không tìm thấy khách');
        $s = tnar_settings();
        $c['alert_client'] = 0; // gửi thử: chỉ gửi cho mình
        $sum = TNAR_DB::summary($c);
        if ($sum['days_left'] === null) $sum['days_left'] = 0;
        $ok = TNAR_Alert::send($c, $sum, $s);
        return $ok
            ? array('ok' => true, 'msg' => 'Đã gửi email thử tới ' . $s['admin_email'])
            : array('ok' => false, 'msg' => 'Gửi email thất bại – kiểm tra cấu hình SMTP và email nhận trong Cài đặt.');
    }

    public static function add_payment($p) {
        global $wpdb;
        $cid = (int) ($p['client_id'] ?? 0);
        $amount = TNAR_DB::parse_money($p['amount'] ?? '');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['pay_date'] ?? '') ? $p['pay_date'] : current_time('Y-m-d');
        $c = TNAR_DB::client($cid);
        if (!$c || $amount === 0) return array('ok' => false, 'msg' => 'Chọn khách và nhập số tiền khác 0');
        $wpdb->insert(TNAR_DB::t('payments'), array('client_id' => $cid, 'pay_date' => $date, 'amount' => $amount, 'note' => sanitize_text_field($p['note'] ?? ''), 'created_at' => current_time('mysql')));
        // Có tiền mới → cho phép cảnh báo lại nếu vẫn chưa đủ
        if ($amount > 0) $wpdb->update(TNAR_DB::t('clients'), array('last_alert' => null), array('id' => $cid));
        $msg = sprintf('Đã thêm %s đ cho %s.', self::money($amount), $c['name']);
        if (substr($date, 0, 7) < $c['start_month']) $msg .= ' LƯU Ý: ngày chuyển trước tháng bắt đầu tính (' . $c['start_month'] . ') nên sẽ không được cộng vào số dư.';
        return array('ok' => true, 'msg' => $msg, 'client_id' => $cid);
    }

    public static function delete_payment($id) {
        global $wpdb;
        $wpdb->delete(TNAR_DB::t('payments'), array('id' => (int) $id));
        return array('ok' => true, 'msg' => 'Đã xoá khoản tiền.');
    }

    /** Lưu cài đặt. Token Facebook để trống = giữ token cũ. */
    public static function save_settings($p) {
        $s = tnar_settings();
        $old_slug = $s['report_slug'];
        $tok = trim(sanitize_text_field($p['meta_token'] ?? ''));
        if ($tok !== '') $s['meta_token'] = $tok;
        if (!empty($p['meta_token_clear'])) $s['meta_token'] = '';
        $s['meta_version']    = preg_match('/^v\d+\.\d+$/', $p['meta_version'] ?? '') ? $p['meta_version'] : 'v23.0';
        $s['meta_days_back']  = max(1, min(30, (int) ($p['meta_days_back'] ?? 3)));
        $s['vat_rate']        = max(0, (float) str_replace(',', '.', (string) ($p['vat_rate'] ?? 10)));
        $s['tier_threshold']  = max(0, TNAR_DB::parse_money($p['tier_threshold'] ?? 10000000));
        $s['fee_low']         = max(0, (float) str_replace(',', '.', (string) ($p['fee_low'] ?? 15)));
        $s['fee_high']        = max(0, (float) str_replace(',', '.', (string) ($p['fee_high'] ?? 10)));
        $s['alert_enabled']   = empty($p['alert_enabled']) ? 0 : 1;
        $s['admin_email']     = sanitize_email($p['admin_email'] ?? '');
        $s['alert_hour_from'] = max(0, min(23, (int) ($p['alert_hour_from'] ?? 8)));
        $s['alert_hour_to']   = max(1, min(24, (int) ($p['alert_hour_to'] ?? 20)));
        $slug = sanitize_title($p['report_slug'] ?? 'bao-cao');
        if ($slug === sanitize_title(TNAR_Front::SLUG)) $slug = 'bao-cao'; // không trùng trang quản lý
        $s['report_slug']     = $slug ?: 'bao-cao';
        update_option('tnar_settings', $s);
        if ($s['report_slug'] !== $old_slug) { TNAR_Report::add_rewrite(); flush_rewrite_rules(); }
        return array('ok' => true, 'msg' => 'Đã lưu cài đặt.');
    }

    public static function new_secret() {
        $s = tnar_settings();
        $s['google_secret'] = wp_generate_password(32, false, false);
        update_option('tnar_settings', $s);
        return array('ok' => true, 'msg' => 'Đã tạo khoá mới. Nhớ cập nhật khoá trong Google Ads Script.');
    }

    public static function sync_meta($since) {
        $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $since) ? $since : null;
        if ($since && $since > current_time('Y-m-d')) $since = null;
        if (function_exists('set_time_limit')) @set_time_limit(300);
        $r = TNAR_Meta::sync_all($since);
        return array('ok' => $r['ok'], 'msg' => "Facebook:\n" . $r['msg']);
    }

    /** Đặt mật khẩu trang quản lý trên web. Mật khẩu chỉ lưu dạng mã hoá. */
    public static function set_front_password($new, $confirm) {
        $new = (string) $new;
        if (strlen($new) < 8) return array('ok' => false, 'msg' => 'Mật khẩu tối thiểu 8 ký tự.');
        if ($new !== (string) $confirm) return array('ok' => false, 'msg' => 'Hai lần nhập mật khẩu không khớp.');
        update_option('tnar_front_pass', wp_hash_password($new), false);
        return array('ok' => true, 'msg' => 'Đã đặt mật khẩu trang quản lý. Các phiên đăng nhập cũ đã bị đăng xuất.');
    }
}
