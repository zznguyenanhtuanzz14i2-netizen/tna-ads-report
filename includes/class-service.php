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
        $sdate = $p['start_date'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sdate) || !strtotime($sdate)) {
            $sdate = preg_match('/^\d{4}-\d{2}$/', $p['start_month'] ?? '') ? $p['start_month'] . '-01' : current_time('Y-m-d');
        }
        $start = substr($sdate, 0, 7);
        $fee_type = (($p['fee_type'] ?? '') === 'fixed') ? 'fixed' : 'percent';
        $fee_pct = trim((string) ($p['fee_percent'] ?? ''));
        // Mã khách chỉ gồm chữ/số viết liền: báo lỗi thay vì âm thầm bỏ ký tự (KIA-QB → KIAQB sẽ không khớp tên "KIA-QB | …")
        foreach (preg_split('/[,;\s]+/', (string) ($p['codes'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
            if (preg_match('/[^A-Z0-9]/', strtoupper(remove_accents($raw)))) {
                return array('ok' => false, 'msg' => 'Mã khách "' . sanitize_text_field($raw) . '" không hợp lệ: mã chỉ gồm chữ và số viết liền (VD KIAQB), nhiều mã cách nhau dấu phẩy.', 'id' => $id);
            }
        }
        $codes = TNAR_DB::parse_codes($p['codes'] ?? '');
        $data = array(
            'name'            => sanitize_text_field($p['name'] ?? ''),
            'codes'           => implode(', ', $codes),
            'emails'          => sanitize_text_field($p['emails'] ?? ''),
            'fee_type'        => $fee_type,
            'fee_percent'     => $fee_pct === '' ? null : max(0, min(100, (float) str_replace(',', '.', $fee_pct))),
            'fee_fixed'       => max(0, TNAR_DB::parse_money($p['fee_fixed'] ?? 0)),
            'opening_balance' => TNAR_DB::parse_money($p['opening_balance'] ?? 0),
            'start_month'     => $start,
            'start_date'      => $sdate,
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
        // TK riêng của khách (ô tick dạng "meta:123" / "google:456")
        $errors = array();
        if (isset($p['own_accounts_present'])) {
            $errors = TNAR_DB::set_owned_accounts($id, (array) ($p['own_accounts'] ?? array()));
        }
        // Mã trùng với khách khác → chiến dịch chứa mã đó sẽ không tự gán được
        foreach (TNAR_DB::clients() as $o) {
            if ((int) $o['id'] === $id) continue;
            $dup = array_intersect($codes, TNAR_DB::parse_codes($o['codes']));
            if ($dup) $errors[] = 'Mã ' . implode(', ', $dup) . ' trùng với khách ' . $o['name'] . ' – chiến dịch chứa mã này sẽ phải gán tay.';
        }
        TNAR_DB::recompute_all();
        if ($errors) return array('ok' => true, 'warn' => true, 'msg' => "Đã lưu, nhưng:\n" . implode("\n", $errors), 'id' => $id);
        return array('ok' => true, 'msg' => 'Đã lưu khách ' . $data['name'] . '. Chi phí các chiến dịch đã được tính lại.', 'id' => $id);
    }

    public static function delete_client($id) {
        global $wpdb;
        $id = (int) $id;
        $wpdb->delete(TNAR_DB::t('accounts'), array('client_id' => $id));
        $wpdb->delete(TNAR_DB::t('payments'), array('client_id' => $id));
        $wpdb->delete(TNAR_DB::t('clients'), array('id' => $id));
        $wpdb->query($wpdb->prepare("UPDATE " . TNAR_DB::t('campaigns') . " SET manual_client = NULL WHERE manual_client = %d", $id));
        TNAR_DB::recompute_all();
        return array('ok' => true, 'msg' => 'Đã xoá khách. Các chiến dịch của khách này đã chuyển về "chưa gán".');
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
        $today = current_time('Y-m-d');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['pay_date'] ?? '') ? $p['pay_date'] : $today;
        $c = TNAR_DB::client($cid);
        if (!$c || $amount === 0) return array('ok' => false, 'msg' => 'Chọn khách và nhập số tiền khác 0');
        if (!checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) return array('ok' => false, 'msg' => 'Ngày chuyển không hợp lệ');
        if ($date > $today) return array('ok' => false, 'msg' => 'Ngày chuyển (' . date('d/m/Y', strtotime($date)) . ') ở tương lai – chỉ nhập khoản tiền đã nhận (tới hôm nay).');
        $wpdb->insert(TNAR_DB::t('payments'), array('client_id' => $cid, 'pay_date' => $date, 'amount' => $amount, 'note' => sanitize_text_field($p['note'] ?? ''), 'created_at' => current_time('mysql')));
        // Không reset last_alert: nếu hôm nay đã gửi cảnh báo thì không gửi email thứ 2 trong ngày (mai sẽ xét lại)
        $msg = sprintf('Đã thêm %s đ cho %s.', self::money($amount), $c['name']);
        if (substr($date, 0, 7) < $c['start_month']) $msg .= ' LƯU Ý: ngày chuyển trước tháng bắt đầu tính của khách (' . date('d/m/Y', strtotime(TNAR_Calc::start_date($c))) . ') nên chưa được cộng vào số dư. Muốn tính, hãy sửa "Ngày bắt đầu tính" của khách.';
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
        $s['auto_update']     = empty($p['auto_update']) ? 0 : 1;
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

    /**
     * Gán tay hàng loạt. $map['platform|account|campaign'] = '' (tự động) | '-1' (không tính) | client_id
     */
    public static function assign_campaigns($map) {
        global $wpdb;
        $t = TNAR_DB::t('campaigns');
        $valid = array();
        foreach (TNAR_DB::clients() as $c) $valid[(int) $c['id']] = true;
        $n = 0;
        foreach ((array) $map as $key => $val) {
            $parts = explode('|', (string) $key);
            if (count($parts) !== 3 || !in_array($parts[0], array('meta', 'google'), true)) continue;
            $val = trim((string) $val);
            if ($val === '') $manual = null;
            elseif ((int) $val === -1) $manual = -1;
            elseif (isset($valid[(int) $val])) $manual = (int) $val;
            else continue;
            $cur = $wpdb->get_var($wpdb->prepare("SELECT manual_client FROM $t WHERE platform = %s AND account_id = %s AND campaign_id = %s", $parts[0], $parts[1], $parts[2]));
            $cur = ($cur === null) ? null : (int) $cur;
            if ($cur === $manual) continue;
            if ($manual === null) {
                $wpdb->query($wpdb->prepare("UPDATE $t SET manual_client = NULL WHERE platform = %s AND account_id = %s AND campaign_id = %s", $parts[0], $parts[1], $parts[2]));
            } else {
                $wpdb->update($t, array('manual_client' => $manual), array('platform' => $parts[0], 'account_id' => $parts[1], 'campaign_id' => $parts[2]));
            }
            $n++;
        }
        TNAR_DB::recompute_all();
        return array('ok' => true, 'msg' => $n ? "Đã cập nhật $n chiến dịch." : 'Không có thay đổi.');
    }

    /** Đặt TK riêng: $owners['platform|account'] = client_id | '' (dùng chung) */
    public static function set_account_owners($owners) {
        global $wpdb;
        $t = TNAR_DB::t('accounts');
        $n = 0;
        foreach ((array) $owners as $key => $val) {
            $parts = explode('|', (string) $key);
            if (count($parts) !== 2 || !in_array($parts[0], array('meta', 'google'), true)) continue;
            $acc = TNAR_DB::norm_account($parts[1]);
            $cid = (int) $val;
            $cur = (int) $wpdb->get_var($wpdb->prepare("SELECT client_id FROM $t WHERE platform = %s AND account_id = %s", $parts[0], $acc));
            if ($cur === $cid) continue;
            $wpdb->delete($t, array('platform' => $parts[0], 'account_id' => $acc));
            if ($cid > 0 && TNAR_DB::client($cid)) $wpdb->insert($t, array('client_id' => $cid, 'platform' => $parts[0], 'account_id' => $acc));
            $n++;
        }
        TNAR_DB::recompute_all();
        return array('ok' => true, 'msg' => $n ? "Đã cập nhật $n tài khoản." : 'Không có thay đổi.');
    }

    public static function check_update() {
        $r = TNAR_Updater::latest(true);
        delete_site_transient('update_plugins'); // để WordPress nhận bản mới ngay
        wp_update_plugins();
        if (!$r) {
            $c = get_option('tnar_update_checked');
            return array('ok' => false, 'msg' => 'Không kiểm tra được: ' . ($c['error'] ?? 'lỗi không rõ'));
        }
        if (version_compare($r['version'], TNAR_VERSION, '>')) {
            return array('ok' => true, 'warn' => true, 'msg' => 'Có bản mới ' . $r['version'] . ' (đang dùng ' . TNAR_VERSION . '). ' . (!empty(tnar_settings()['auto_update']) ? 'WordPress sẽ tự cài trong vài giờ tới, hoặc bấm "Cập nhật ngay".' : 'Bấm "Cập nhật ngay" để cài.'));
        }
        return array('ok' => true, 'msg' => 'Đang dùng bản mới nhất (' . TNAR_VERSION . ').');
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
