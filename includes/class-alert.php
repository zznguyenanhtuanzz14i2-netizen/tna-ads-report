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
        $need  = max(0, $sum['burn'] * 7 - $sum['balance']); // gợi ý nạp đủ chạy 7 ngày

        $subject = $sum['balance'] <= 0
            ? sprintf('[Hết ngân sách] Quảng cáo %s đã hết số dư', $client['name'])
            : sprintf('[Sắp hết ngân sách] Quảng cáo %s còn khoảng %s ngày', $client['name'], number_format($days, 1, ',', '.'));

        $body  = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#222;line-height:1.6">';
        $body .= '<p>Chào anh/chị <b>' . esc_html($client['name']) . '</b>,</p>';
        $body .= '<p>Ngân sách quảng cáo hiện tại sắp hết. Thông tin tạm tính tới hôm nay:</p>';
        $body .= '<table cellpadding="8" style="border-collapse:collapse;border:1px solid #ddd">';
        $body .= '<tr><td style="border:1px solid #ddd">Số dư hiện tại</td><td style="border:1px solid #ddd"><b style="color:' . ($sum['balance'] < 0 ? '#c00' : '#222') . '">' . $money($sum['balance']) . '</b></td></tr>';
        $body .= '<tr><td style="border:1px solid #ddd">Chi phí trung bình/ngày (đã gồm phí + VAT)</td><td style="border:1px solid #ddd">' . $money($sum['burn']) . '</td></tr>';
        $body .= '<tr><td style="border:1px solid #ddd">Ước tính còn chạy được</td><td style="border:1px solid #ddd"><b>' . ($days <= 0 ? '0 ngày' : number_format($days, 1, ',', '.') . ' ngày') . '</b></td></tr>';
        if ($need > 0) {
            $body .= '<tr><td style="border:1px solid #ddd">Gợi ý nạp thêm (đủ chạy 7 ngày)</td><td style="border:1px solid #ddd"><b>' . $money(ceil($need / 100000) * 100000) . '</b></td></tr>';
        }
        $body .= '</table>';
        $body .= '<p>Xem báo cáo chi tiết: <a href="' . esc_url($link) . '">' . esc_html($link) . '</a></p>';
        $body .= '<p>Anh/chị vui lòng chuyển khoản bổ sung để quảng cáo không bị gián đoạn.</p>';
        $body .= '<p>Trân trọng,<br>' . esc_html(get_bloginfo('name')) . '</p></div>';

        return wp_mail($to, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
    }
}
