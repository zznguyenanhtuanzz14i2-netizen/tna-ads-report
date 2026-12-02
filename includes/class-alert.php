<?php
/** Cảnh báo sắp hết ngân sách qua email + Zalo (tối đa 1 lần/khách/ngày, chỉ gửi trong khung giờ cài đặt) */
if (!defined('ABSPATH')) exit;

class TNAR_Alert {

    public static function check_all($force = false) {
        $s = tnar_settings();
        if (empty($s['alert_enabled']) && !TNAR_Zalo::type_on('budget', $s) && !$force) return array();
        $hour = (int) current_time('G');
        if (!$force && ($hour < (int) $s['alert_hour_from'] || $hour >= (int) $s['alert_hour_to'])) return array();

        global $wpdb;
        $ct = TNAR_DB::t('clients');
        $batch = array();
        foreach (TNAR_DB::clients(true) as $c) {
            $today = current_time('Y-m-d');
            $sum = TNAR_DB::summary($c);
            if (!self::should_alert($c, $sum, $today)) continue;
            // Giữ chỗ nguyên tử "đã cảnh báo hôm nay" TRƯỚC khi gửi: 2 lượt cron chạy song song chỉ 1 lượt gửi (Zalo + email)
            if (!$wpdb->query($wpdb->prepare("UPDATE $ct SET last_alert = %s WHERE id = %d AND (last_alert IS NULL OR last_alert <> %s)", $today, (int) $c['id'], $today))) continue;
            $batch[] = array('client' => $c, 'sum' => $sum);
        }
        if (!$batch) return array();
        $ok = array();
        try { $ok = self::notify_batch($batch, $s); } catch (\Throwable $e) { $ok = array(); }
        $sent = array();
        foreach ($batch as $i => $it) {
            $c = $it['client'];
            if (!empty($ok[$i])) { $sent[] = $c['name']; continue; }
            // không gửi được kênh nào → trả lại để lượt sau thử lại
            if (empty($c['last_alert'])) $wpdb->query($wpdb->prepare("UPDATE $ct SET last_alert = NULL WHERE id = %d", (int) $c['id']));
            else $wpdb->update($ct, array('last_alert' => $c['last_alert']), array('id' => (int) $c['id']));
        }
        if ($sent) update_option('tnar_alert_log', array('time' => current_time('mysql'), 'clients' => $sent), false);
        return $sent;
    }

    /** Gửi cảnh báo 1 khách (giữ cho tương thích) → true nếu gửi được ít nhất 1 kênh */
    public static function notify($client, $sum, $s = null) {
        $r = self::notify_batch(array(array('client' => $client, 'sum' => $sum)), $s);
        return !empty($r[0]);
    }

    /**
     * 1.5.1: Gửi cảnh báo cho 1 lượt nhiều khách.
     * - Zalo khách: mỗi khách 1 tin (mẫu "budget"), nếu khách bật "Gửi cả cho khách".
     * - Zalo admin: 1 tin GỘP mọi khách (mẫu admin; quá 2000 ký tự thì tách nhiều tin).
     * - Email (dự phòng, khi bật cảnh báo email): khách chưa nhận Zalo → email nội dung y như tin Zalo khách;
     *   admin chưa nhận Zalo → 1 email gộp, nội dung y như tin Zalo admin.
     * Trả về mảng [index => bool đã gửi được ít nhất 1 kênh].
     */
    public static function notify_batch($items, $s = null) {
        if (!$s) $s = tnar_settings();
        $zon = TNAR_Zalo::type_on('budget', $s);
        $zc = array(); $any = array();
        foreach ($items as $i => $it) {
            $client = $it['client']; $zc[$i] = 0; $any[$i] = false;
            if ($zon && !empty($client['alert_client'])) {
                try {
                    $photo = '';
                    if (!empty($s['zalo_budget_qr'])) { $top = TNAR_Report::topup($client, $it['sum'], $s); if ($top) $photo = $top['banks'][0]['qr']; }
                    $zc[$i] = TNAR_Zalo::send_client($client['id'], TNAR_Zalo::text_budget($client, $it['sum'], $s), 'budget', $photo)['ok'];
                } catch (\Throwable $e) { $zc[$i] = 0; }
            }
            if ($zc[$i] > 0) $any[$i] = true;
        }
        // Admin: tin gộp (có thể tách nhiều tin). Theo dõi TỪNG tin: tin nào gửi lỗi hết thì các khách trong tin đó
        // coi như admin chưa nhận Zalo → vào email dự phòng (không bỏ sót khách khi tin 1 gửi được mà tin 2 lỗi/hết hạn mức).
        $za_ok = array();
        if ($zon) {
            try {
                $subs = TNAR_Zalo::subs('admin');
                if ($subs) {
                    foreach (TNAR_Tpl::admin_budget($items, $s, null, null, false, true) as $pt) {
                        $r = 0;
                        try { $r = TNAR_Zalo::send_to($subs, $pt['text'], 'budget')['ok']; } catch (\Throwable $e) { $r = 0; }
                        if ($r > 0) foreach ($pt['idx'] as $i) $za_ok[$i] = true;
                    }
                }
            } catch (\Throwable $e) { /* giữ các tin đã gửi được */ }
            foreach ($za_ok as $i => $v) $any[$i] = true;
        }
        if (!empty($s['alert_enabled'])) {
            foreach ($items as $i => $it) {
                if (empty($it['client']['alert_client']) || $zc[$i] > 0) continue;
                $to = TNAR_Zalo::client_emails($it['client']);
                try { if ($to && self::send($it['client'], $it['sum'], $s, $to)) $any[$i] = true; } catch (\Throwable $e) {}
            }
            $miss = array_diff_key($items, $za_ok); // khách admin chưa nhận được qua Zalo
            if ($miss && !empty($s['admin_email']) && is_email($s['admin_email'])) {
                if (TNAR_Zalo::email($s['admin_email'], TNAR_Tpl::admin_budget_subject($miss, $s), TNAR_Tpl::admin_budget($miss, $s, null, null, true))) {
                    foreach ($miss as $i => $it) $any[$i] = true;
                }
            }
        }
        return $any;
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

    /**
     * Email cảnh báo 1 khách – 1.5.1: dùng chung nội dung tin Zalo gửi khách (mẫu "budget") + tiêu đề mẫu "budget_subject".
     * $to = null → admin + email khách (nếu "Gửi cả cho khách") như bản cũ (gửi thử ở form khách).
     */
    public static function send($client, $sum, $s = null, $to = null) {
        if (!$s) $s = tnar_settings();
        if ($to === null) $to = self::recipients($client, $s);
        if (!$to) return false;
        return TNAR_Zalo::email($to, TNAR_Tpl::budget_subject($client, $sum, $s), TNAR_Tpl::budget($client, $sum, $s));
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

    /** Báo cho mình (Zalo admin nếu bật, không thì email) khi chuyển sang trạng thái dữ liệu cũ (tối đa 1 lần/6 giờ). Chạy trong tnar_hourly. */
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
        // Zalo (bật loại tin "Dữ liệu cũ/token lỗi"): chỉ gửi admin; email là dự phòng khi Zalo không gửi được
        $zok = 0;
        if (TNAR_Zalo::type_on('stale', $s)) {
            $zt = 'Số liệu quảng cáo đang ngừng cập nhật:';
            foreach ($st as $x) $zt .= "\n- " . $x['src'] . ': ' . $x['msg'] . "\n  Cách khắc phục: " . $x['fix'];
            $zt .= "\nTrang quản lý: " . TNAR_Front::url();
            $zok = TNAR_Zalo::send_admin($zt, 'stale')['ok'];
        }
        if ($zok) {
            update_option('tnar_stale_state', $keys, false);
            update_option('tnar_stale_mail', $now, false);
            return true;
        }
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
