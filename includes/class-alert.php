<?php
/** Cảnh báo sắp hết ngân sách qua email (tối đa 1 email/khách/ngày, chỉ gửi trong khung giờ cài đặt) */
if (!defined('ABSPATH')) exit;

class TNAR_Alert {

    public static function check_all($force = false) {
        $s = tnar_settings();
        if (empty($s['alert_enabled']) && !$force) return array();
        $hour = (int) current_time('G');
        if (!$force && ($hour < (int) $s['alert_hour_from'] || $hour >= (int) $s['alert_hour_to'])) return array();

        $sent = array();
        foreach (TNAR_DB::clients(true) as $c) {
            $sum = TNAR_DB::summary($c);
            if (!self::should_alert($c, $sum, current_time('Y-m-d'))) continue;
            if (self::send($c, $sum, $s)) {
                global $wpdb;
                $wpdb->update(TNAR_DB::t('clients'), array('last_alert' => current_time('Y-m-d')), array('id' => $c['id']));
                $sent[] = $c['name'];
            }
        }
        if ($sent) update_option('tnar_alert_log', array('time' => current_time('mysql'), 'clients' => $sent), false);
        return $sent;
    }

    /** Điều kiện gửi: đang chi tiêu, số ngày còn lại < ngưỡng, hôm nay chưa gửi */
    public static function should_alert($client, $sum, $today) {
        if ($sum['days_left'] === null) return false;              // không chi tiêu → không cảnh báo
        if ($sum['days_left'] >= (float) $client['alert_days']) return false;
        if (!empty($client['last_alert']) && $client['last_alert'] === $today) return false;
        return true;
    }

    public static function recipients($client, $s) {
        $to = array();
        if (!empty($s['admin_email']) && is_email($s['admin_email'])) $to[] = $s['admin_email'];
        if (!empty($client['alert_client'])) {
            foreach (preg_split('/[\s,;]+/', (string) $client['emails']) as $e) {
                $e = trim($e);
                if ($e && is_email($e)) $to[] = $e;
            }
        }
        return array_values(array_unique($to));
    }

    public static function send($client, $sum, $s = null) {
        if (!$s) $s = tnar_settings();
        $to = self::recipients($client, $s);
        if (!$to) return false;

        $days  = $sum['days_left'];
        $money = function ($v) { return number_format((float) $v, 0, ',', '.') . ' đ'; };
        $link  = TNAR_Report::url($client);
        $need  = TNAR_Calc::topup_amount($sum['balance'], $sum['burn'], 7); // gợi ý nạp đủ chạy 7 ngày (làm tròn lên 100.000, cùng công thức QR)

        $subject = $sum['balance'] < 0
            ? sprintf('[Hết ngân sách] Quảng cáo %s đang nợ %s', $client['name'], $money(-$sum['balance']))
            : ($sum['balance'] == 0 ? sprintf('[Hết ngân sách] Quảng cáo %s đã hết số dư', $client['name'])
            : sprintf('[Sắp hết ngân sách] Quảng cáo %s còn khoảng %s ngày', $client['name'], number_format($days, 1, ',', '.')));

        $body  = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#222;line-height:1.6">';
        $body .= '<p>Chào anh/chị <b>' . esc_html($client['name']) . '</b>,</p>';
        $body .= '<p>' . ($sum['balance'] < 0 ? 'Ngân sách quảng cáo đã hết và đang nợ.' : 'Ngân sách quảng cáo hiện tại sắp hết.') . ' Thông tin tạm tính tới hôm nay:</p>';
        $body .= '<table cellpadding="8" style="border-collapse:collapse;border:1px solid #ddd">';
        $body .= '<tr><td style="border:1px solid #ddd">Số dư hiện tại</td><td style="border:1px solid #ddd"><b style="color:' . ($sum['balance'] < 0 ? '#c00' : '#222') . '">' . $money($sum['balance']) . '</b></td></tr>';
        $body .= '<tr><td style="border:1px solid #ddd">Chi phí trung bình/ngày (đã gồm phí + VAT)</td><td style="border:1px solid #ddd">' . $money($sum['burn']) . '</td></tr>';
        if ($sum['balance'] < 0) $body .= '<tr><td style="border:1px solid #ddd">Tình trạng</td><td style="border:1px solid #ddd"><b style="color:#c00">Đang nợ ' . $money(-$sum['balance']) . '</b></td></tr>';
        else $body .= '<tr><td style="border:1px solid #ddd">Ước tính còn chạy được</td><td style="border:1px solid #ddd"><b>' . ($days <= 0 ? '0 ngày' : number_format($days, 1, ',', '.') . ' ngày') . '</b></td></tr>';
        if ($need > 0) {
            $body .= '<tr><td style="border:1px solid #ddd">Gợi ý nạp thêm (đủ chạy 7 ngày)</td><td style="border:1px solid #ddd"><b>' . $money($need) . '</b></td></tr>';
        }
        $body .= '</table>';
        $body .= '<p>Xem báo cáo chi tiết: <a href="' . esc_url($link) . '">' . esc_html($link) . '</a></p>';
        $body .= '<p>Anh/chị vui lòng chuyển khoản bổ sung để quảng cáo không bị gián đoạn.</p>';
        $body .= '<p>Trân trọng,<br>' . esc_html(get_bloginfo('name')) . '</p></div>';

        return wp_mail($to, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
    }

    /* ---------- Cảnh báo dữ liệu ngừng cập nhật ---------- */

    const STALE_HOURS = 3;

    /**
     * Danh sách nguồn dữ liệu đang cũ: [['key','src','since','msg','fix'], ...]
     * - Facebook: có TK Meta mà không đồng bộ thành công > 3 giờ, hoặc lần gần nhất lỗi token (code 190)
     * - Google: có TK Google mà Script MCC không gửi số > 3 giờ
     */
    public static function stale($now = null) {
        global $wpdb;
        $now = $now ?: current_time('mysql');
        $age = function ($t) use ($now) { return $t ? (strtotime($now) - strtotime($t)) / 3600 : INF; };
        $fmt = function ($t) { return $t ? date('H:i d/m/Y', strtotime($t)) : 'chưa lần nào'; };
        $out = array();
        $se = TNAR_DB::t('seen'); $ac = TNAR_DB::t('accounts');
        $has_meta = (int) $wpdb->get_var("SELECT COUNT(*) FROM $se WHERE platform = 'meta'") + (int) $wpdb->get_var("SELECT COUNT(*) FROM $ac WHERE platform = 'meta'");
        if ($has_meta) {
            $ok  = get_option('tnar_meta_ok');
            $err = get_option('tnar_meta_err');
            $tok = (is_array($err) && (int) ($err['code'] ?? 0) === 190);
            if (empty(tnar_settings()['meta_token'])) {
                $out[] = array('key' => 'meta', 'src' => 'Facebook', 'since' => $ok, 'msg' => 'Chưa nhập token Facebook – số Facebook không được cập nhật (lần thành công cuối: ' . $fmt($ok) . ').', 'fix' => 'Vào tab Cài đặt, dán token System User rồi bấm Lưu, sau đó bấm "Đồng bộ Facebook ngay".');
            } elseif ($tok || $age($ok) > self::STALE_HOURS) {
                $out[] = array('key' => 'meta', 'src' => 'Facebook', 'since' => $ok,
                    'msg' => ($tok ? 'Token Facebook hết hạn hoặc bị thu hồi (lỗi 190)' : 'Facebook không đồng bộ được hơn ' . self::STALE_HOURS . ' giờ') . ($ok ? ' – số liệu Facebook dừng ở ' . $fmt($ok) . '.' : ' – chưa đồng bộ thành công lần nào.') . (is_array($err) && !empty($err['msg']) ? ' Lỗi gần nhất (' . $fmt($err['time'] ?? '') . '): ' . $err['msg'] : ''),
                    'fix' => $tok ? 'Tạo token mới: Business Settings → Người dùng hệ thống → Tạo mã (ads_read, không hết hạn) → dán ở tab Cài đặt → Đồng bộ Facebook ngay.' : 'Bấm "Đồng bộ Facebook ngay" ở Tổng quan để xem lỗi; kiểm tra Cron thật trên hosting (wp-cron) và token ở tab Cài đặt.');
            }
        }
        $has_gg = (int) $wpdb->get_var("SELECT COUNT(*) FROM $se WHERE platform = 'google'");
        if ($has_gg) {
            $g = get_option('tnar_google_last');
            if ($age($g) > self::STALE_HOURS) {
                $out[] = array('key' => 'google', 'src' => 'Google', 'since' => $g, 'msg' => 'Google Ads Script không gửi số liệu hơn ' . self::STALE_HOURS . ' giờ' . ($g ? ' – số Google dừng ở ' . $fmt($g) . '.' : ' – chưa nhận dữ liệu lần nào.'), 'fix' => 'Vào Google Ads MCC → Công cụ → Tập lệnh: xem nhật ký lần chạy gần nhất, kiểm tra tần suất "Hằng giờ", ENDPOINT/SECRET (tab Cài đặt) và uỷ quyền lại nếu bị yêu cầu.');
            }
        }
        return $out;
    }

    /** Gửi email cho mình khi chuyển sang trạng thái dữ liệu cũ (tối đa 1 email/6 giờ). Chạy trong tnar_hourly. */
    public static function check_stale($now = null) {
        $now = $now ?: current_time('mysql');
        $st = self::stale($now);
        $keys = implode(',', array_map(function ($x) { return $x['key']; }, $st));
        $notified = (string) get_option('tnar_stale_state', '');
        if ($keys === '') { if ($notified !== '') update_option('tnar_stale_state', '', false); return false; }
        // Chỉ báo khi có nguồn MỚI bị cũ (nguồn đã báo mà vẫn cũ, hoặc vừa hồi phục bớt → không gửi lại)
        if (!array_diff(explode(',', $keys), explode(',', $notified))) { if ($keys !== $notified) update_option('tnar_stale_state', $keys, false); return false; }
        $last = get_option('tnar_stale_mail');
        if ($last && strtotime($now) - strtotime($last) < 6 * 3600) return false;
        $s = tnar_settings();
        if (empty($s['admin_email']) || !is_email($s['admin_email'])) return false;
        $body = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#222;line-height:1.6"><p>Số liệu quảng cáo trên trang báo cáo đang <b>ngừng cập nhật</b>:</p><ul>';
        foreach ($st as $x) $body .= '<li><b>' . esc_html($x['src']) . ':</b> ' . esc_html($x['msg']) . '<br><i>Cách khắc phục:</i> ' . esc_html($x['fix']) . '</li>';
        $body .= '</ul><p>Trang quản lý: <a href="' . esc_url(TNAR_Front::url()) . '">' . esc_html(TNAR_Front::url()) . '</a></p></div>';
        $subject = '[Báo cáo QC] Dữ liệu ' . implode(' + ', array_map(function ($x) { return $x['src']; }, $st)) . ' ngừng cập nhật';
        $ok = wp_mail($s['admin_email'], $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
        if ($ok) {
            update_option('tnar_stale_state', $keys, false);
            update_option('tnar_stale_mail', $now, false);
        }
        return $ok;
    }
}
