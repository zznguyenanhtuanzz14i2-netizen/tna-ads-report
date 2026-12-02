<?php
/**
 * 1.5.0: thông báo qua Zalo Bot Platform (https://bot-api.zaloplatforms.com/bot{TOKEN}/{method}).
 * - Người nhận: admin (client_id NULL) và từng khách; người hoặc nhóm (kind = user|group). Bảng tnar_zalo_subs.
 * - Đăng ký: nhắn bot "DK <MÃ> [số xác thực]" (khách) hoặc "DK ADMIN <mã bí mật>" (admin); tin khác → "Chờ gán".
 * - Loại tin: budget (sắp hết ngân sách), payment (xác nhận nhận tiền), monthly (tổng kết tháng), stale (dữ liệu cũ/token lỗi – chỉ admin).
 * - Token KHÔNG BAO GIỜ in ra HTML (chỉ 4 ký tự cuối) và không ghi log.
 */
if (!defined('ABSPATH')) exit;

class TNAR_Zalo {

    const API         = 'https://bot-api.zaloplatforms.com/bot';
    const TIMEOUT     = 8;      // giây / lần gọi API
    const FREE_MSGS   = 3000;   // gói Free: tin/tháng
    const FREE_USERS  = 50;     // gói Free: người dùng/bot
    const FREE_GROUPS = 3;      // gói Free: nhóm/bot (beta)
    const MAX_LEN     = 2000;   // ký tự / tin
    const OLD_DAYS    = 3;      // khoản tiền cũ hơn N ngày (dán sao kê lùi) → tuỳ chọn không gửi
    const DK_FAIL_MAX = 5;      // sai mã DK tối đa N lần/giờ/chat

    const MAX_BODY    = 65536;  // byte: webhook lớn hơn → bỏ (413)
    const DK_FAIL_ALL = 60;     // sai số xác thực tối đa N lần/giờ trên TOÀN BỘ chat (chống dò bằng nhiều tài khoản)
    const NET_FAIL_MAX = 3;     // lỗi mạng/5xx liên tiếp trong 1 lần chạy → coi như Zalo đang lỗi, ngừng gọi API (email dự phòng)
    const QUEUE_MAX   = 3000;   // tối đa việc chờ trong hàng đợi
    const RUN_SECONDS = 40;     // 1 lần chạy hàng đợi tối đa N giây

    /**
     * Số tin còn được gửi ĐỒNG BỘ trong request hiện tại. Mặc định 0 = mọi tin vào hàng đợi chạy nền
     * (webhook SePay, webhook Zalo, dán sao kê, cron). Chỉ thao tác bấm tay của admin (thêm 1 khoản, duyệt 1 giao dịch) đặt 2.
     */
    public static $sync_left = 0;
    /** Đã gặp lỗi hết hạn mức trong request này → ngừng gọi API, chuyển email dự phòng */
    private static $quota_hit = false;
    /** Số lỗi mạng/5xx liên tiếp trong request này */
    private static $net_fail = 0;
    /** Đã hẹn kích hoạt chạy nền ở cuối request */
    private static $kick_planned = false;

    public static function init() {
        add_action('tnar_zalo_flush', array(__CLASS__, 'flush'));
        add_action('rest_api_init', function () {
            register_rest_route('tnar/v1', '/zalo-run', array(
                'methods'             => 'POST',
                'callback'            => array(__CLASS__, 'rest_run'),
                'permission_callback' => array(__CLASS__, 'auth_run'),
            ));
        });
    }

    /** Đặt lại trạng thái theo request (dùng cho test chạy nhiều lượt trong 1 tiến trình) */
    public static function reset_state() {
        self::$quota_hit = false; self::$net_fail = 0;
    }

    /* ================= Cài đặt / trạng thái ================= */

    public static function token($s = null) {
        if (!$s) $s = tnar_settings();
        return (string) ($s['zalo_token'] ?? '');
    }

    /** Hiển thị token an toàn: chỉ 4 ký tự cuối */
    public static function mask($token) {
        $token = (string) $token;
        return $token === '' ? '' : '…' . substr($token, -4);
    }

    public static function bot() {
        $b = get_option('tnar_zalo_bot');
        return is_array($b) ? $b : array();
    }

    /** Đã dán token và kết nối (getMe) thành công */
    public static function connected($s = null) {
        $b = self::bot();
        return self::token($s) !== '' && !empty($b['ok']);
    }

    /** Loại tin đang bật: budget | payment | monthly | stale */
    public static function type_on($type, $s = null) {
        if (!$s) $s = tnar_settings();
        return self::connected($s) && !empty($s['zalo_t_' . $type]);
    }

    public static function sign($s = null) {
        if (!$s) $s = tnar_settings();
        $v = trim((string) ($s['zalo_sign'] ?? ''));
        return $v !== '' ? $v : 'Tuấn Nguyễn Ads';
    }

    /** Mã bí mật cho "DK ADMIN <mã>" – tự sinh lần đầu */
    public static function admin_code() {
        $s = tnar_settings();
        if (empty($s['zalo_admin_code'])) {
            $s['zalo_admin_code'] = self::rand_code(8);
            update_option('tnar_settings', $s);
        }
        return (string) $s['zalo_admin_code'];
    }

    private static function rand_code($n) {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // bỏ I, O, 0, 1 cho dễ đọc
        $out = '';
        for ($i = 0; $i < $n; $i++) $out .= $chars[wp_rand(0, strlen($chars) - 1)];
        return $out;
    }

    /** Số xác thực 6 chữ số của khách (gắn với link báo cáo: đổi link → đổi số) */
    public static function verify_code($client) {
        $h = hash_hmac('sha256', 'zalo|' . (int) $client['id'] . '|' . (string) $client['token'], wp_salt('auth'));
        return str_pad((string) (hexdec(substr($h, 0, 8)) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Tin mẫu khách gửi bot: "DK KIAQB 123456" (bật xác thực) hoặc "DK KIAQB" */
    public static function dk_text($client, $s = null) {
        if (!$s) $s = tnar_settings();
        return 'DK ' . TNAR_DB::pay_code($client) . (!empty($s['zalo_strict']) ? ' ' . self::verify_code($client) : '');
    }

    /** Link mở bot: link nhập tay ở Cài đặt > link lấy từ getMe > '' */
    public static function bot_link($s = null) {
        if (!$s) $s = tnar_settings();
        $l = trim((string) ($s['zalo_bot_link'] ?? ''));
        if ($l === '') $l = (string) (self::bot()['link'] ?? '');
        return preg_match('#^https?://#i', $l) ? $l : '';
    }

    public static function bot_name() {
        $b = self::bot();
        return (string) ($b['name'] ?? '');
    }

    /* ================= Gọi API ================= */

    /**
     * POST JSON tới API. Trả về ['ok' => bool, 'result' => mixed, 'code' => string, 'msg' => string, 'http' => int].
     * Mọi thông báo lỗi đã xoá token (phòng khi thư viện HTTP in URL ra lỗi).
     */
    public static function api($method, $params = array(), $token = null) {
        if ($token === null) $token = self::token();
        if ($token === '') return array('ok' => false, 'result' => null, 'code' => 'no_token', 'msg' => 'Chưa nhập token Zalo Bot', 'http' => 0);
        if (self::$net_fail >= self::NET_FAIL_MAX && in_array($method, array('sendMessage', 'sendPhoto'), true)) {
            return array('ok' => false, 'result' => null, 'code' => 'down', 'msg' => 'Zalo không phản hồi (' . self::NET_FAIL_MAX . ' lỗi liên tiếp) – tạm ngừng gửi trong lần chạy này', 'http' => 0);
        }
        $r = self::api_call($method, $params, $token);
        if ($r['code'] === 'http' || $r['http'] >= 500) self::$net_fail++;
        else self::$net_fail = 0;
        return $r;
    }

    private static function api_call($method, $params, $token) {
        $res = wp_remote_post(self::API . $token . '/' . $method, array(
            'timeout' => self::TIMEOUT,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode((object) $params),
        ));
        $scrub = function ($m) use ($token) { return mb_substr(str_replace($token, '***', (string) $m), 0, 250); };
        if (is_wp_error($res)) return array('ok' => false, 'result' => null, 'code' => 'http', 'msg' => $scrub($res->get_error_message()), 'http' => 0);
        $http = (int) wp_remote_retrieve_response_code($res);
        $j = json_decode((string) wp_remote_retrieve_body($res), true);
        if (!is_array($j)) return array('ok' => false, 'result' => null, 'code' => 'http_' . $http, 'msg' => 'Phản hồi không phải JSON (HTTP ' . $http . ')', 'http' => $http);
        $ok = !empty($j['ok']) && $http < 400;
        $code = (string) ($j['error_code'] ?? ($j['code'] ?? ($j['error'] ?? ($ok ? '' : 'http_' . $http))));
        $msg  = $j['description'] ?? ($j['message'] ?? ($j['msg'] ?? ''));
        if (is_array($msg)) $msg = wp_json_encode($msg);
        return array('ok' => $ok, 'result' => $j['result'] ?? null, 'code' => $ok ? '' : $scrub($code), 'msg' => $ok ? '' : $scrub($msg), 'http' => $http);
    }

    /** Lỗi kiểu người nhận đã chặn bot / không còn tương tác → tắt người nhận đó */
    public static function is_gone_error($r) {
        $t = strtolower($r['code'] . ' ' . $r['msg']);
        return (string) $r['code'] === '403' || preg_match('/block|chặn|chan bot|interact|tương tác|tuong tac|inactive|unfollow|not.?follow|forbidden|user.{0,20}not.{0,10}(found|exist)|không tồn tại|left the group|kicked|removed/u', $t);
    }

    /** Lỗi hết hạn mức gửi */
    public static function is_quota_error($r) {
        $t = strtolower($r['code'] . ' ' . $r['msg']);
        return (string) $r['code'] === '429' || preg_match('/quota|rate.?limit|too many|exceed|hạn mức|han muc|vượt/u', $t);
    }

    /* ================= Bảng người nhận ================= */

    public static function t() { return TNAR_DB::t('zalo_subs'); }

    /** Người nhận đang bật. $client_id: số > 0 = của khách, 'admin' = của admin */
    public static function subs($client_id, $status = 'active') {
        global $wpdb;
        $t = self::t();
        if ($client_id === 'admin') return $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE client_id IS NULL AND status = %s ORDER BY id", $status), ARRAY_A) ?: array();
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE client_id = %d AND status = %s ORDER BY id", (int) $client_id, $status), ARRAY_A) ?: array();
    }

    /** Mọi người nhận (không gồm chờ gán), sắp theo khách */
    public static function all_subs() {
        global $wpdb;
        return $wpdb->get_results("SELECT * FROM " . self::t() . " WHERE status <> 'pending' ORDER BY client_id, id", ARRAY_A) ?: array();
    }

    public static function pending() {
        global $wpdb;
        return $wpdb->get_results("SELECT * FROM " . self::t() . " WHERE status = 'pending' ORDER BY last_msg_at DESC, id DESC LIMIT 100", ARRAY_A) ?: array();
    }

    public static function pending_count() {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::t() . " WHERE status = 'pending'");
    }

    public static function count_client($client_id) {
        return count(self::subs((int) $client_id));
    }

    public static function sub($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t() . " WHERE id = %d", (int) $id), ARRAY_A);
    }

    /** Số người / nhóm khác nhau đã đăng ký (để cảnh báo giới hạn gói Free) */
    public static function usage_counts() {
        global $wpdb;
        $t = self::t();
        return array(
            'users'  => (int) $wpdb->get_var("SELECT COUNT(DISTINCT chat_id) FROM $t WHERE kind = 'user' AND status <> 'pending'"),
            'groups' => (int) $wpdb->get_var("SELECT COUNT(DISTINCT chat_id) FROM $t WHERE kind = 'group' AND status <> 'pending'"),
        );
    }

    /** Gắn chat với khách ($client_id > 0) hoặc admin (null). Đã có thì bật lại. Xoá dòng chờ gán của chat. */
    public static function attach($chat_id, $kind, $name, $client_id, $text = '') {
        global $wpdb;
        $t = self::t(); $now = current_time('mysql');
        $row = $client_id === null
            ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE chat_id = %s AND client_id IS NULL AND status <> 'pending'", $chat_id), ARRAY_A)
            : $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE chat_id = %s AND client_id = %d", $chat_id, (int) $client_id), ARRAY_A);
        $data = array('kind' => $kind === 'group' ? 'group' : 'user', 'display_name' => mb_substr((string) $name, 0, 191), 'status' => 'active', 'err' => null, 'last_msg_at' => $now, 'last_text' => mb_substr((string) $text, 0, 255));
        if ($row) {
            $wpdb->update($t, $data, array('id' => (int) $row['id']));
            $id = (int) $row['id'];
        } else {
            $wpdb->insert($t, $data + array('chat_id' => $chat_id, 'client_id' => $client_id === null ? null : (int) $client_id, 'created_at' => $now));
            $id = (int) $wpdb->insert_id;
            if ($client_id === null) $wpdb->query($wpdb->prepare("UPDATE $t SET client_id = NULL WHERE id = %d", $id)); // chắc chắn NULL (không phải 0)
        }
        $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE chat_id = %s AND status = 'pending'", $chat_id));
        return $id;
    }

    /** Thêm/cập nhật dòng "Chờ gán" (1 dòng / chat) */
    public static function add_pending($chat_id, $kind, $name, $text) {
        global $wpdb;
        $t = self::t(); $now = current_time('mysql');
        $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE chat_id = %s AND status = 'pending'", $chat_id));
        $data = array('kind' => $kind === 'group' ? 'group' : 'user', 'display_name' => mb_substr((string) $name, 0, 191), 'last_text' => mb_substr((string) $text, 0, 255), 'last_msg_at' => $now);
        if ($id) { $wpdb->update($t, $data, array('id' => $id)); return array($id, false); }
        $wpdb->insert($t, $data + array('chat_id' => $chat_id, 'status' => 'pending', 'created_at' => $now));
        $id = (int) $wpdb->insert_id;
        $wpdb->query($wpdb->prepare("UPDATE $t SET client_id = NULL WHERE id = %d", $id));
        return array($id, true);
    }

    /* ================= Gửi tin ================= */

    /** Chuẩn hoá tin: chữ thường (không markdown), ≤ 2000 ký tự */
    public static function clean_text($text) {
        $text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
        $text = preg_replace("/\n{3,}/", "\n\n", trim($text));
        if (mb_strlen($text) > self::MAX_LEN) $text = mb_substr($text, 0, self::MAX_LEN - 1) . '…';
        return $text;
    }

    /** Số tin gửi thành công trong tháng (theo nhật ký) */
    public static function month_count($month = null) {
        global $wpdb;
        $month = $month ?: current_time('Y-m');
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . TNAR_DB::t('zalo_log') . " WHERE ok = 1 AND created_at >= %s AND created_at < %s", $month . '-01 00:00:00', date('Y-m-01', strtotime($month . '-01 +1 month')) . ' 00:00:00'));
    }

    public static function log($chat_id, $name, $client_id, $type, $r) {
        global $wpdb;
        $wpdb->insert(TNAR_DB::t('zalo_log'), array(
            'created_at'   => current_time('mysql'),
            'chat_id'      => mb_substr((string) $chat_id, 0, 64),
            'display_name' => mb_substr((string) $name, 0, 191),
            'client_id'    => (int) $client_id,
            'type'         => mb_substr((string) $type, 0, 20),
            'ok'           => !empty($r['ok']) ? 1 : 0,
            'err_code'     => mb_substr((string) ($r['code'] ?? ''), 0, 40),
            'err_msg'      => mb_substr((string) ($r['msg'] ?? ''), 0, 255),
        ));
    }

    /** Xoá nhật ký gửi cũ hơn 180 ngày (chạy mỗi giờ, rẻ nhờ index created_at) */
    public static function prune() {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM " . TNAR_DB::t('zalo_log') . " WHERE created_at < %s", date('Y-m-d H:i:s', strtotime(current_time('mysql') . ' -180 day'))));
    }

    public static function log_rows($limit = 50) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM " . TNAR_DB::t('zalo_log') . " ORDER BY id DESC LIMIT %d", $limit), ARRAY_A) ?: array();
    }

    /** Gửi 1 tin tới 1 chat_id (không qua bảng người nhận) – dùng cho trả lời webhook */
    public static function send_chat($chat_id, $text, $type = 'reply', $name = '', $client_id = 0) {
        if (self::$quota_hit) $r = array('ok' => false, 'code' => 'quota', 'msg' => 'Đã hết hạn mức gửi trong lần chạy này');
        elseif (self::month_count() >= self::FREE_MSGS && empty(tnar_settings()['zalo_paid'])) $r = array('ok' => false, 'code' => 'quota_local', 'msg' => 'Đã gửi đủ ' . self::FREE_MSGS . ' tin trong tháng (gói Free)');
        else {
            $r = self::api('sendMessage', array('chat_id' => (string) $chat_id, 'text' => self::clean_text($text)));
            if (!$r['ok'] && self::is_quota_error($r)) self::$quota_hit = true;
        }
        self::log($chat_id, $name, $client_id, $type, $r);
        return $r;
    }

    /** Gửi 1 tin tới 1 người nhận (dòng trong bảng). Lỗi "đã chặn bot/không tương tác" → tắt người nhận. */
    public static function send_sub($sub, $text, $type, $photo = '') {
        global $wpdb;
        $r = self::send_chat($sub['chat_id'], $text, $type, $sub['display_name'], (int) $sub['client_id']);
        if ($r['ok'] && $photo !== '' && !self::$quota_hit && (self::month_count() < self::FREE_MSGS || !empty(tnar_settings()['zalo_paid']))) {
            $p = self::api('sendPhoto', array('chat_id' => (string) $sub['chat_id'], 'photo' => $photo, 'caption' => 'Mã QR chuyển khoản'));
            self::log($sub['chat_id'], $sub['display_name'], (int) $sub['client_id'], $type . '_qr', $p);
        }
        if (!$r['ok'] && self::is_gone_error($r)) {
            $wpdb->update(self::t(), array('status' => 'off', 'err' => mb_substr('auto: ' . trim($r['code'] . ' ' . $r['msg']), 0, 255)), array('id' => (int) $sub['id']));
        }
        return $r['ok'];
    }

    /** Gửi cho danh sách người nhận → ['n' => số người nhận, 'ok' => gửi được, 'fail' => lỗi] */
    public static function send_to($subs, $text, $type, $photo = '') {
        $out = array('n' => count($subs), 'ok' => 0, 'fail' => 0);
        foreach ($subs as $sub) {
            if (self::send_sub($sub, $text, $type, $photo)) $out['ok']++; else $out['fail']++;
        }
        return $out;
    }

    public static function send_client($client_id, $text, $type, $photo = '') {
        return self::send_to(self::subs((int) $client_id), $text, $type, $photo);
    }

    public static function send_admin($text, $type) {
        return self::send_to(self::subs('admin'), $text, $type);
    }

    /** Email dự phòng (tin chữ → HTML đơn giản) */
    public static function email($to, $subject, $text) {
        $to = array_values(array_unique(array_filter((array) $to, 'is_email')));
        if (!$to) return false;
        $body = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#222;line-height:1.6">' . nl2br(esc_html($text)) . '</div>';
        return wp_mail($to, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
    }

    public static function client_emails($client) {
        $out = array();
        foreach (preg_split('/[\s,;]+/', (string) ($client['emails'] ?? '')) as $e) { $e = trim($e); if ($e && is_email($e)) $out[] = $e; }
        return array_values(array_unique($out));
    }

    /**
     * Gửi tin cho khách qua Zalo; khách chưa có người nhận Zalo hoặc gửi lỗi hết → email dự phòng (nếu bật).
     * $job: ['type','client_id','text','subject']. Trả về ['zalo' => số tin gửi được, 'email' => bool]
     */
    public static function deliver_client($job) {
        $s = tnar_settings();
        $c = TNAR_DB::client((int) $job['client_id']);
        if (!$c) return array('zalo' => 0, 'email' => false);
        $r = self::send_client($c['id'], $job['text'], $job['type']);
        $mail = false;
        if ($r['ok'] === 0 && !empty($s['zalo_email_fallback'])) $mail = self::email(self::client_emails($c), $job['subject'], $job['text']);
        return array('zalo' => $r['ok'], 'email' => $mail);
    }

    /* ================= Hàng đợi chạy nền ================= */

    public static function qt() { return TNAR_DB::t('zalo_queue'); }

    /**
     * Đưa 1 việc vào hàng đợi (bảng tnar_zalo_queue – ghi nguyên tử, không mất việc khi 2 webhook đến cùng lúc)
     * rồi hẹn kích hoạt chạy nền ở cuối request. Không bao giờ ném lỗi ra ngoài.
     * $job: ['kind' => 'client'|'payment'|'chat', 'type', 'client_id', ...]. Trả về id việc (0 = không đưa vào).
     */
    public static function enqueue($job) {
        global $wpdb;
        if (!is_array($job)) return 0;
        $kind = (string) ($job['kind'] ?? 'client');
        $ref = '';
        if ($kind === 'payment') $ref = 'pay:' . (int) ($job['payment_id'] ?? 0);
        $t = self::qt();
        // 1 khoản tiền chỉ 1 việc xác nhận đang chờ
        if ($ref !== 'pay:0' && $ref !== '' && $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE ref = %s AND status IN ('wait','busy')", $ref))) return 0;
        if ((int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status = 'wait'") >= self::QUEUE_MAX) return 0;
        $ok = $wpdb->insert($t, array(
            'created_at' => current_time('mysql'),
            'kind'       => mb_substr($kind, 0, 10),
            'type'       => mb_substr((string) ($job['type'] ?? ''), 0, 20),
            'client_id'  => (int) ($job['client_id'] ?? 0),
            'ref'        => $ref,
            'job'        => wp_json_encode($job),
            'status'     => 'wait',
            'attempts'   => 0,
        ));
        if (!$ok) return 0;
        $id = (int) $wpdb->insert_id;
        self::plan_kick();
        return $id;
    }

    /** Hẹn kích hoạt chạy nền 1 lần ở cuối request (sau khi mọi việc của request đã vào hàng đợi) */
    public static function plan_kick() {
        if (self::$kick_planned) return;
        self::$kick_planned = true;
        // Dự phòng: sự kiện cron 1 lần (chạy ở lượt wp-cron kế tiếp nếu gọi vòng về site bị chặn)
        if (!wp_next_scheduled('tnar_zalo_flush')) wp_schedule_single_event(time() + 30, 'tnar_zalo_flush');
        add_action('shutdown', array(__CLASS__, 'kick'), 1);
    }

    /** Khoá gọi /tnar/v1/zalo-run (chỉ máy chủ tự gọi chính nó; dẫn từ salt, không in ra đâu) */
    public static function run_key() {
        return hash_hmac('sha256', 'tnar_zalo_run', wp_salt('auth'));
    }

    /** Gọi vòng KHÔNG CHỜ tới chính site để chạy hàng đợi ngay (không làm chậm request hiện tại) */
    public static function kick() {
        self::$kick_planned = false;
        if (defined('TNAR_ZALO_NO_KICK') && TNAR_ZALO_NO_KICK) return false;
        $r = wp_remote_post(rest_url('tnar/v1/zalo-run'), array(
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'headers'   => array('X-TNAR-Run' => self::run_key()),
            'body'      => '',
        ));
        return !is_wp_error($r);
    }

    public static function auth_run(WP_REST_Request $req) {
        $h = (string) $req->get_header('x_tnar_run');
        if ($h === '' || !hash_equals(self::run_key(), $h)) return new WP_Error('tnar_unauthorized', 'Sai khoá', array('status' => 401));
        return true;
    }

    public static function rest_run(WP_REST_Request $req) {
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) @set_time_limit(self::RUN_SECONDS + 30);
        return array('ok' => true, 'done' => self::flush());
    }

    /** Số việc đang chờ */
    public static function queue_count() {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::qt() . " WHERE status IN ('wait','busy')");
    }

    /**
     * Chạy hàng đợi. Mỗi việc được "giữ chỗ" nguyên tử (UPDATE … WHERE status = 'wait') trước khi gửi
     * → 2 tiến trình (cron + gọi vòng) chạy song song không gửi trùng. Việc bị kẹt 'busy' > 15 phút (tiến trình chết) → chạy lại 1 lần.
     */
    public static function flush($max = 100) {
        global $wpdb;
        $t = self::qt();
        $now = current_time('mysql');
        $stale = date('Y-m-d H:i:s', strtotime($now) - 15 * 60);
        $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE status = 'busy' AND claimed_at < %s AND attempts >= 2", $stale));
        $wpdb->query($wpdb->prepare("UPDATE $t SET status = 'wait' WHERE status = 'busy' AND claimed_at < %s", $stale));
        $start = microtime(true); $done = 0; $me = wp_generate_password(12, false, false);
        while ($done < $max && microtime(true) - $start < self::RUN_SECONDS) {
            $id = (int) $wpdb->get_var("SELECT id FROM $t WHERE status = 'wait' ORDER BY id LIMIT 1");
            if (!$id) break;
            $got = $wpdb->query($wpdb->prepare("UPDATE $t SET status = 'busy', claim = %s, claimed_at = %s, attempts = attempts + 1 WHERE id = %d AND status = 'wait'", $me, current_time('mysql'), $id));
            if (!$got) continue; // tiến trình khác đã lấy
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $id), ARRAY_A);
            if (!$row || $row['claim'] !== $me) continue;
            $job = json_decode((string) $row['job'], true);
            try {
                if (is_array($job)) self::run_job($job);
            } catch (\Throwable $e) {
                $tk = self::token();
                $em = $tk !== '' ? str_replace($tk, '***', $e->getMessage()) : $e->getMessage();
                self::log('', '', (int) $row['client_id'], (string) $row['type'], array('ok' => false, 'code' => 'php', 'msg' => mb_substr($em, 0, 200)));
            }
            $wpdb->delete($t, array('id' => $id));
            $done++;
        }
        if ((int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE status = 'wait'") > 0 && !wp_next_scheduled('tnar_zalo_flush')) {
            wp_schedule_single_event(time() + 60, 'tnar_zalo_flush');
        }
        return $done;
    }

    /** Thực hiện 1 việc trong hàng đợi */
    public static function run_job($job) {
        $kind = (string) ($job['kind'] ?? 'client');
        if ($kind === 'payment') return self::deliver_payment($job);
        if ($kind === 'chat') {
            if (empty($job['chat_id']) || !isset($job['text'])) return null;
            return self::send_chat((string) $job['chat_id'], (string) $job['text'], (string) ($job['type'] ?? 'reply'), (string) ($job['name'] ?? ''), (int) ($job['client_id'] ?? 0));
        }
        if (!empty($job['client_id'])) return self::deliver_client($job);
        return null;
    }

    /**
     * Xác nhận nhận tiền: dựng tin LÚC GỬI từ khoản tiền hiện tại + số dư hiện tại (TNAR_DB::summary, đã tính chốt sổ 1.4.1)
     * → số trong tin khớp trang báo cáo. Khoản đã bị xoá / đổi khách / không còn dương trước khi gửi → không gửi.
     */
    public static function deliver_payment($job) {
        $s = tnar_settings();
        if (!self::type_on('payment', $s)) return array('zalo' => 0, 'email' => false, 'skip' => 'off');
        $pid = (int) ($job['payment_id'] ?? 0);
        $pay = $pid ? TNAR_DB::payment($pid) : null;
        if (!$pay || (int) $pay['client_id'] !== (int) $job['client_id'] || (int) $pay['amount'] <= 0) return array('zalo' => 0, 'email' => false, 'skip' => 'gone');
        $c = TNAR_DB::client((int) $pay['client_id']);
        if (!$c || empty($c['active'])) return array('zalo' => 0, 'email' => false, 'skip' => 'client');
        $sum = TNAR_DB::summary($c);
        return self::deliver_client(array(
            'type' => 'payment', 'client_id' => (int) $c['id'],
            'text' => self::text_payment($c, $pay['pay_date'], (int) $pay['amount'], (int) round($sum['balance']), $s),
            'subject' => 'Xác nhận đã nhận ' . self::m($pay['amount']) . ' – ' . $c['name'],
        ));
    }

    /** Gửi ngay nếu còn lượt đồng bộ trong request (chỉ thao tác bấm tay của admin), không thì đưa vào hàng đợi */
    public static function deliver_or_queue($job) {
        $units = max(1, self::count_client((int) $job['client_id']));
        if (self::$sync_left > 0 && $units <= self::$sync_left) {
            self::$sync_left -= $units;
            return self::run_job($job) + array('queued' => false);
        }
        $id = self::enqueue($job);
        return array('zalo' => 0, 'email' => false, 'queued' => (bool) $id);
    }

    /* ================= Nội dung tin ================= */

    private static function m($v) { return number_format((float) $v, 0, ',', '.') . ' đ'; }

    private static function days_txt($sum) {
        return ($sum['days_left'] === null || $sum['days_left'] <= 0) ? '0' : number_format($sum['days_left'], 1, ',', '.');
    }

    /** Tin sắp hết ngân sách gửi khách */
    public static function text_budget($client, $sum, $s = null) {
        if (!$s) $s = tnar_settings();
        $bal = (int) round($sum['balance']);
        $top = TNAR_Report::topup($client, $sum, $s);
        $need = TNAR_Calc::topup_amount($sum['balance'], $sum['burn']);
        $t  = 'Em chào anh/chị ' . $client['name'] . ".\n";
        $t .= ($bal < 0 ? 'Ngân sách quảng cáo đã hết và đang nợ.' : ($bal == 0 ? 'Ngân sách quảng cáo đã hết.' : 'Ngân sách quảng cáo sắp hết.')) . ' Thông tin tạm tính đến ' . current_time('H:i d/m') . ":\n";
        if ($bal < 0) $t .= '- Đang nợ: ' . self::m(-$bal) . "\n";
        else { $t .= '- Số dư hiện tại: ' . self::m($bal) . "\n- Ước tính còn chạy: " . self::days_txt($sum) . " ngày\n"; }
        if ($need > 0) $t .= '- Số tiền nên nạp: ' . self::m($need) . " (đủ chạy khoảng 15 ngày)\n";
        if ($top) {
            foreach ($top['banks'] as $b) $t .= '- Chuyển khoản: ' . $b['bank'] . ' ' . $b['acc'] . ($b['name'] !== '' ? ' - ' . $b['name'] : '') . "\n";
            $t .= '- Nội dung CK: ' . $top['content'] . "\n";
        } else {
            $t .= '- Nội dung CK: NAP ' . TNAR_DB::pay_code($client) . "\n";
        }
        $t .= 'Xem báo cáo và mã QR: ' . TNAR_Report::url($client) . "\n";
        $t .= "Anh/chị chuyển khoản giúp em để quảng cáo không bị gián đoạn. Em cảm ơn anh/chị!\n" . self::sign($s);
        return self::clean_text($t);
    }

    /** Tin sắp hết ngân sách gửi admin */
    public static function text_budget_admin($client, $sum, $s = null) {
        $bal = (int) round($sum['balance']);
        $need = TNAR_Calc::topup_amount($sum['balance'], $sum['burn']);
        $t  = 'Cảnh báo ngân sách: ' . $client['name'] . ' (' . TNAR_DB::pay_code($client) . ")\n";
        $t .= $bal < 0 ? '- Đang nợ: ' . self::m(-$bal) . "\n" : '- Số dư: ' . self::m($bal) . "\n- Còn chạy khoảng: " . self::days_txt($sum) . " ngày\n";
        $t .= '- Chi phí TB/ngày (gồm phí + VAT): ' . self::m($sum['burn']) . "\n";
        if ($need > 0) $t .= '- Nên nạp: ' . self::m($need) . "\n";
        $t .= '- Khách đang nhận Zalo: ' . self::count_client($client['id']) . "\n";
        $t .= 'Báo cáo: ' . TNAR_Report::url($client);
        return self::clean_text($t);
    }

    public static function text_payment($client, $date, $amount, $balance, $s = null) {
        $t  = 'Em chào anh/chị ' . $client['name'] . ".\n";
        $t .= 'Em đã nhận ' . self::m($amount) . ' ngày ' . date('d/m', strtotime($date)) . ', số dư hiện tại ' . self::m($balance) . ".\n";
        if ($balance < 0) $t .= 'Hiện vẫn còn nợ ' . self::m(-$balance) . ", anh/chị bổ sung giúp em nhé.\n";
        $t .= 'Xem chi tiết: ' . TNAR_Report::url($client) . "\nEm cảm ơn anh/chị!\n" . self::sign($s);
        return self::clean_text($t);
    }

    public static function text_monthly($client, $mo, $s = null) {
        if (!$s) $s = tnar_settings();
        $sum = TNAR_DB::summary($client);
        $row = $sum['ledger'][$mo] ?? null;
        if (!$row) return '';
        $ck = TNAR_DB::closings($client['id']);
        if (isset($ck[$mo])) { $fb = (int) $ck[$mo]['spend_fb']; $gg = (int) $ck[$mo]['spend_gg']; }
        else list($fb, $gg) = TNAR_DB::month_platforms($client, $mo, $row['spend']);
        $m1 = max($mo . '-01', TNAR_Calc::start_date($client)); $mt = date('Y-m-t', strtotime($mo . '-01'));
        $res = $m1 <= $mt ? TNAR_DB::results($client['id'], $m1, $mt) : array('total' => 0, 'msgs' => 0, 'leads' => 0, 'calls' => 0, 'conv' => 0);
        $kq = TNAR_Report::kq_num($res['total']);
        $label = (int) substr($mo, 5, 2) . '/' . substr($mo, 0, 4);
        $t  = 'Em chào anh/chị ' . $client['name'] . '. Em gửi tổng kết quảng cáo tháng ' . $label . (isset($ck[$mo]) ? ' (đã chốt sổ)' : ' (tạm tính)') . ":\n";
        $t .= '- Chi phí Facebook: ' . self::m($fb) . "\n- Chi phí Google: " . self::m($gg) . "\n";
        $t .= '- Phí dịch vụ: ' . self::m($row['fee']) . "\n- VAT: " . self::m($row['vat']) . "\n";
        if (!empty($row['adj'])) $t .= '- Điều chỉnh tháng trước: ' . ($row['adj'] > 0 ? '+' : '') . self::m($row['adj']) . "\n";
        $t .= '- Tổng phải thu: ' . self::m($row['total']) . "\n- Đã chuyển trong tháng: " . self::m($row['paid']) . "\n";
        $t .= '- Kết quả: ' . TNAR_Report::kq_fmt($kq) . ' (tin nhắn ' . (int) $res['msgs'] . ', lead ' . (int) $res['leads'] . ', cuộc gọi ' . (int) $res['calls'] . ', chuyển đổi Google ' . TNAR_Report::kq_fmt($res['conv']) . ")\n";
        $t .= '- Giá mỗi kết quả: ' . ($kq > 0 ? self::m(($fb + $gg) / $kq) : '—') . "\n";
        $t .= '- Số dư cuối tháng: ' . self::m($row['closing']) . "\n";
        $t .= 'Xem chi tiết: ' . add_query_arg(array('m1' => $mo, 'm2' => $mo), TNAR_Report::url($client)) . "\nEm cảm ơn anh/chị đã đồng hành!\n" . self::sign($s);
        return self::clean_text($t);
    }

    /* ================= Sự kiện ================= */

    /**
     * Gọi từ TNAR_Service::add_payment (nhập tay, SePay, sao kê) SAU KHI đã ghi khoản tiền. Không gọi khi sửa/xoá.
     * Chỉ khoản dương, khách đang bật, ngày không trước ngày bắt đầu tính (không vào số dư), tuỳ chọn bỏ khoản cũ > 3 ngày.
     * Trả về null (không gửi) hoặc kết quả deliver_or_queue. KHÔNG BAO GIỜ ném lỗi (lỗi Zalo không được làm hỏng việc ghi tiền).
     */
    public static function on_payment($client_id, $date, $amount, $payment_id = 0) {
        try {
            $s = tnar_settings();
            if (!self::type_on('payment', $s) || (int) $amount <= 0 || !(int) $payment_id) return null;
            if (!empty($s['zalo_skip_old']) && $date < date('Y-m-d', strtotime(current_time('Y-m-d') . ' -' . self::OLD_DAYS . ' day'))) return null;
            $c = TNAR_DB::client((int) $client_id);
            if (!$c || empty($c['active'])) return null;
            if (substr((string) $date, 0, 7) < (string) $c['start_month']) return null; // trước tháng bắt đầu tính → không vào số dư
            return self::deliver_or_queue(array('kind' => 'payment', 'type' => 'payment', 'client_id' => (int) $c['id'], 'payment_id' => (int) $payment_id));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Tổng kết tháng trước (chạy mỗi giờ, mặc định TẮT). Chế độ 'closed': gửi khi tháng đã chốt sổ cho khách; 'day1': từ ngày 1 (tạm tính).
     * Mỗi khách 1 lần/tháng; tối đa 20 khách mỗi lần chạy.
     */
    public static function monthly_cron($force = false) {
        $s = tnar_settings();
        if (!self::type_on('monthly', $s)) return array();
        $hour = (int) current_time('G');
        if (!$force && ($hour < (int) $s['alert_hour_from'] || $hour >= (int) $s['alert_hour_to'])) return array();
        $prev = date('Y-m', strtotime(current_time('Y-m') . '-01 -1 month'));
        $done = get_option('tnar_zalo_monthly', array());
        if (!is_array($done)) $done = array();
        $sent = array(); $n = 0;
        foreach (TNAR_DB::clients(true) as $c) {
            if ($n >= 20) break;
            $id = (int) $c['id'];
            if (($done[$id] ?? '') >= $prev || $c['start_month'] > $prev) continue;
            if (($s['zalo_monthly_when'] ?? 'closed') !== 'day1' && !isset(TNAR_DB::closings($id)[$prev])) continue;
            $text = self::text_monthly($c, $prev, $s);
            $done[$id] = $prev;
            update_option('tnar_zalo_monthly', $done, false);
            if ($text === '') continue;
            $n++;
            self::deliver_client(array('type' => 'monthly', 'client_id' => $id, 'text' => $text, 'subject' => 'Tổng kết quảng cáo tháng ' . (int) substr($prev, 5, 2) . '/' . substr($prev, 0, 4) . ' – ' . $c['name']));
            $sent[] = $c['name'];
        }
        return $sent;
    }

    /* ================= Webhook ================= */

    public static function auth_webhook(WP_REST_Request $req) {
        $sec = (string) (tnar_settings()['zalo_secret'] ?? '');
        $h = (string) $req->get_header('x_bot_api_secret_token');
        if ($sec === '' || $h === '' || !hash_equals($sec, $h)) {
            return new WP_Error('tnar_unauthorized', 'Sai secret token', array('status' => 401));
        }
        return true;
    }

    /**
     * Đọc payload webhook phòng thủ. Hỗ trợ:
     *  {"ok":true,"result":{"event_name":"message.text.received","message":{"from":{"id","display_name"},"chat":{"id","chat_type"},"text",...}}}
     *  và dạng không bọc result: {"event_name":..., "message":{...}} hoặc {"sender":{...},"recipient":..,"message":{"text":..}}
     * Trả về null nếu không đọc được chat_id (payload lạ).
     */
    /** Chuỗi an toàn từ giá trị payload bất kỳ (mảng/đối tượng → '') – payload lạ không gây cảnh báo PHP */
    private static function str($v) {
        return is_scalar($v) ? (string) $v : '';
    }

    public static function parse_payload($p) {
        if (!is_array($p)) return null;
        if (isset($p['result']) && is_array($p['result'])) $p = $p['result'];
        $event = self::str($p['event_name'] ?? ($p['event'] ?? ($p['type'] ?? '')));
        $msg = (isset($p['message']) && is_array($p['message'])) ? $p['message'] : $p;
        $from = array();
        foreach (array($msg['from'] ?? null, $msg['sender'] ?? null, $p['from'] ?? null, $p['sender'] ?? null) as $f) if (is_array($f) && isset($f['id']) && is_scalar($f['id'])) { $from = $f; break; }
        $chat = array();
        foreach (array($msg['chat'] ?? null, $p['chat'] ?? null, $msg['conversation'] ?? null) as $f) if (is_array($f) && isset($f['id']) && is_scalar($f['id'])) { $chat = $f; break; }
        $text = $msg['text'] ?? ($p['text'] ?? '');
        if (is_array($text)) $text = $text['body'] ?? ($text['text'] ?? '');
        $text = self::str($text);
        $id = function ($v) { return mb_substr(preg_replace('/[^A-Za-z0-9_.:\-]/', '', self::str($v)), 0, 64); };
        $from_id = $id($from['id'] ?? '');
        $chat_id = $id($chat['id'] ?? '') ?: $from_id;
        if ($chat_id === '') return null;
        $ctype = strtolower(self::str($chat['chat_type'] ?? ($chat['type'] ?? '')));
        $is_group = in_array($ctype, array('group', 'supergroup', 'grp'), true) || strpos($ctype, 'group') !== false || ($from_id !== '' && $chat_id !== $from_id && $ctype !== 'private' && $ctype !== 'user');
        $name = self::str($from['display_name'] ?? ($from['name'] ?? ($from['first_name'] ?? '')));
        $gname = self::str($chat['display_name'] ?? ($chat['title'] ?? ($chat['name'] ?? '')));
        $name = mb_substr($name, 0, 120); $gname = mb_substr($gname, 0, 120);
        return array(
            'event'     => mb_substr($event, 0, 60),
            'chat_id'   => $chat_id,
            'kind'      => $is_group ? 'group' : 'user',
            'from_id'   => $from_id,
            'name'      => sanitize_text_field($is_group ? ($gname !== '' ? $gname . ($name !== '' ? ' (' . $name . ')' : '') : 'Nhóm ' . ($name !== '' ? '(' . $name . ')' : $chat_id)) : $name),
            'text'      => sanitize_textarea_field(mb_substr($text, 0, 2000)),
            'is_bot'    => !empty($from['is_bot']),
        );
    }

    /**
     * Bộ khung payload (để chỉnh bộ đọc) KHÔNG chứa dữ liệu cá nhân: giữ tên trường + kiểu + độ dài,
     * chỉ giữ nguyên giá trị của event_name/chat_type/type (cần để nhận dạng). Tối đa 6 tầng, 60 trường.
     */
    public static function redact($v, $depth = 0, &$n = 0) {
        if (is_array($v)) {
            if ($depth >= 6) return '[…]';
            $out = array();
            foreach ($v as $k => $x) {
                if (++$n > 60) { $out['…'] = 'cắt bớt'; break; }
                $kk = is_int($k) ? $k : mb_substr(preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) $k), 0, 40);
                if (is_string($kk) && in_array(strtolower($kk), array('event_name', 'event', 'chat_type', 'type'), true) && is_scalar($x)) $out[$kk] = mb_substr(preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) $x), 0, 40);
                else $out[$kk] = self::redact($x, $depth + 1, $n);
            }
            return $out;
        }
        if (is_string($v)) return 'str(' . mb_strlen($v) . ')';
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_int($v) || is_float($v)) return 'num';
        return 'null';
    }

    /** Ghi BỘ KHUNG payload lạ (20 bản gần nhất) để chỉnh bộ đọc sau: không header (secret), không nội dung tin/tên/số điện thoại. */
    public static function log_unknown($raw, $why) {
        $l = get_option('tnar_zalo_unknown', array());
        if (!is_array($l)) $l = array();
        $p = json_decode((string) $raw, true);
        $sk = is_array($p) ? wp_json_encode(self::redact($p), JSON_UNESCAPED_UNICODE) : 'không phải JSON, ' . strlen((string) $raw) . ' byte';
        array_unshift($l, array('time' => current_time('mysql'), 'why' => $why, 'raw' => mb_substr((string) $sk, 0, 2000)));
        update_option('tnar_zalo_unknown', array_slice($l, 0, 20), false);
    }

    /**
     * Đọc lệnh trong tin: ['cmd' => 'dk', 'code' => 'KIAQB', 'verify' => '123456'|''] | ['cmd' => 'admin', 'code' => ...] | ['cmd' => 'stop'] | null.
     * Không phân biệt hoa thường/dấu ("đk kiaqb", "Đăng ký KH12"). Cho phép tiền tố "@Tên bot" (tin trong nhóm).
     */
    public static function parse_command($text) {
        $n = strtoupper(remove_accents(trim((string) $text)));
        $n = preg_replace('/\s+/', ' ', $n);
        if ($n === '') return null;
        if (preg_match('/^(@\S.*?\s)?(HUY|HỦY|STOP|DUNG NHAN|HUY DK|HUY DANG KY)$/u', $n)) return array('cmd' => 'stop');
        if (!preg_match('/(^|^@.*?\s)(DK|DANG ?KY)(?=[^A-Z0-9]|$)(.*)$/s', $n, $m)) return null;
        $tok = preg_split('/[^A-Z0-9]+/', $m[3], -1, PREG_SPLIT_NO_EMPTY);
        if (!$tok) return array('cmd' => 'dk', 'code' => '', 'verify' => '');
        if ($tok[0] === 'NAP') array_shift($tok);                          // khách copy nhầm "NAP KIAQB"
        if (($tok[0] ?? '') === 'ADMIN') return array('cmd' => 'admin', 'code' => (string) ($tok[1] ?? ''));
        if (($tok[0] ?? '') === 'KH' && isset($tok[1]) && ctype_digit($tok[1])) { $tok[0] = 'KH' . $tok[1]; array_splice($tok, 1, 1); } // "KH 12"
        if (count($tok) > 3) return null;                                 // câu dài có chữ "đk" → không phải lệnh
        $code = (string) ($tok[0] ?? '');
        $verify = (isset($tok[1]) && ctype_digit($tok[1])) ? $tok[1] : '';
        return array('cmd' => 'dk', 'code' => $code, 'verify' => $verify);
    }

    /** Sai mã quá nhiều → tạm không xử lý DK của chat này (chống dò mã) */
    private static function dk_blocked($chat_id, $fail = false) {
        $k = 'tnar_zdk_' . md5($chat_id);
        $n = (int) get_transient($k);
        if ($fail) { set_transient($k, $n + 1, HOUR_IN_SECONDS); $n++; }
        return $n >= self::DK_FAIL_MAX;
    }

    /** Tổng số lần sai mã/số xác thực trong giờ trên mọi chat (chống dò bằng nhiều tài khoản/nhóm). $fail = ghi thêm 1 lần sai. */
    private static function dk_global_blocked($fail = false) {
        $k = 'tnar_zdk_all';
        $n = (int) get_transient($k);
        if ($fail) { set_transient($k, $n + 1, HOUR_IN_SECONDS); $n++; }
        return $n >= self::DK_FAIL_ALL;
    }

    /** Gói Free: đã đủ 50 người / 3 nhóm khác nhau (không tính chat này) → không nhận thêm */
    public static function limit_reached($chat_id, $kind) {
        global $wpdb;
        if (!empty(tnar_settings()['zalo_paid'])) return false;
        $t = self::t();
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE chat_id = %s AND status <> 'pending' LIMIT 1", $chat_id))) return false; // đã là người nhận
        $kind = $kind === 'group' ? 'group' : 'user';
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT chat_id) FROM $t WHERE kind = %s AND status <> 'pending'", $kind));
        return $n >= ($kind === 'group' ? self::FREE_GROUPS : self::FREE_USERS);
    }

    public static function webhook(WP_REST_Request $req) {
        $raw = (string) $req->get_body();
        if (strlen($raw) > self::MAX_BODY) return new WP_Error('tnar_too_large', 'Payload quá lớn', array('status' => 413));
        $p = json_decode($raw, true, 64);
        update_option('tnar_zalo_last_hook', current_time('mysql'), false);
        $m = self::parse_payload($p);
        if (!$m) { self::log_unknown($raw, 'Không đọc được chat_id'); return array('ok' => true); }
        if ($m['is_bot']) return array('ok' => true);
        if ($m['text'] === '') {
            // Sự kiện không phải tin chữ (ảnh, sticker, vào nhóm…): bỏ qua; không rõ cấu trúc thì ghi lại
            if ($m['event'] === '' || strpos($m['event'], 'text') !== false) self::log_unknown($raw, 'Không có nội dung chữ');
            return array('ok' => true);
        }
        // Trả lời đưa vào hàng đợi chạy nền: webhook trả 200 ngay, không chờ API Zalo
        $reply = self::handle_message($m);
        if ($reply !== '') self::enqueue(array('kind' => 'chat', 'type' => 'reply', 'chat_id' => $m['chat_id'], 'name' => $m['name'], 'text' => $reply, 'client_id' => 0));
        return array('ok' => true);
    }

    /** Xử lý 1 tin chữ → nội dung trả lời ('' = không trả lời) */
    public static function handle_message($m) {
        global $wpdb;
        $t = self::t(); $s = tnar_settings(); $now = current_time('mysql');
        $chat = $m['chat_id']; $kind = $m['kind']; $name = $m['name'];
        $sign = "\n" . self::sign($s);
        // Ghi nhận tương tác; người nhận bị tắt tự động vì lỗi gửi (đã chặn bot…) nay nhắn lại → bật lại
        $wpdb->query($wpdb->prepare("UPDATE $t SET last_msg_at = %s WHERE chat_id = %s AND status <> 'pending'", $now, $chat));
        $wpdb->query($wpdb->prepare("UPDATE $t SET status = 'active', err = NULL WHERE chat_id = %s AND status = 'off' AND err LIKE %s", $chat, 'auto:%'));
        $known = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE chat_id = %s AND status <> 'pending'", $chat));
        $cmd = self::parse_command($m['text']);

        if ($cmd && $cmd['cmd'] === 'stop') {
            $n = $wpdb->query($wpdb->prepare("UPDATE $t SET status = 'off', err = 'huy' WHERE chat_id = %s AND status = 'active'", $chat));
            return $n ? 'Dạ em đã dừng gửi thông báo quảng cáo qua Zalo cho ' . ($kind === 'group' ? 'nhóm này' : 'anh/chị') . '. Muốn nhận lại, anh/chị nhắn lại tin DK như lúc đầu ạ.' . $sign : '';
        }
        if (!$cmd) {
            // Tin thường: người lạ nhắn riêng → Chờ gán (trả lời 1 lần). Trong nhóm hoặc người đã đăng ký → không làm gì.
            if ($kind === 'group' || $known) return '';
            list(, $new) = self::add_pending($chat, $kind, $name, $m['text']);
            return $new ? 'Dạ em chào anh/chị. Để nhận thông báo quảng cáo, anh/chị nhắn đúng tin "DK <mã>" ghi ở trang báo cáo (nút "Nhận thông báo qua Zalo"). Em sẽ kiểm tra và xác nhận sớm ạ.' . $sign : '';
        }
        if (self::dk_blocked($chat)) return '';

        if ($cmd['cmd'] === 'admin') {
            if ($cmd['code'] !== '' && hash_equals(strtoupper(self::admin_code()), $cmd['code'])) {
                if (self::limit_reached($chat, $kind)) { self::add_pending($chat, $kind, $name, $m['text']); return self::limit_text($kind) . $sign; }
                self::attach($chat, $kind, $name, null, $m['text']);
                return 'Đã đăng ký ' . ($kind === 'group' ? 'nhóm này' : 'anh/chị') . ' nhận thông báo quản trị (cảnh báo ngân sách mọi khách' . (!empty($s['zalo_t_stale']) ? ', dữ liệu ngừng cập nhật' : '') . ').' . $sign;
            }
            self::dk_blocked($chat, true); self::dk_global_blocked(true);
            if ($kind !== 'group') self::add_pending($chat, $kind, $name, $m['text']);
            return 'Mã quản trị chưa đúng. Kiểm tra lại mã trong Cài đặt Zalo.' . $sign;
        }

        // DK <mã> [số xác thực]
        $map = TNAR_DB::pay_codes();
        $ids = $cmd['code'] !== '' && isset($map[$cmd['code']]) ? $map[$cmd['code']] : array();
        $c = count($ids) === 1 ? TNAR_DB::client($ids[0]) : null;
        $strict = !empty($s['zalo_strict']);
        $gblock = $strict && self::dk_global_blocked(); // quá nhiều lần sai trên mọi chat → tạm chỉ nhận vào Chờ gán (admin duyệt tay)
        if ($c && !empty($c['active']) && !$gblock && (!$strict || ($cmd['verify'] !== '' && hash_equals(self::verify_code($c), $cmd['verify'])))) {
            if (self::limit_reached($chat, $kind)) { self::add_pending($chat, $kind, $name, $m['text']); return self::limit_text($kind) . $sign; }
            self::attach($chat, $kind, $name, (int) $c['id'], $m['text']);
            $t2 = 'Dạ em đã đăng ký ' . ($kind === 'group' ? 'nhóm này' : 'anh/chị') . ' nhận thông báo quảng cáo của ' . $c['name'] . '.';
            $what = array();
            if (!empty($s['zalo_t_budget'])) $what[] = 'khi ngân sách sắp hết';
            if (!empty($s['zalo_t_payment'])) $what[] = 'khi em nhận được tiền';
            if (!empty($s['zalo_t_monthly'])) $what[] = 'tổng kết mỗi tháng';
            if ($what) $t2 .= ' Em sẽ nhắn ' . implode(', ', $what) . '.';
            return $t2 . "\nXem báo cáo: " . TNAR_Report::url($c) . "\nMuốn dừng nhận, anh/chị nhắn HUY." . $sign;
        }
        $wrong_verify = $c && $strict && $cmd['verify'] !== '' && !$gblock;
        if (!$c || $wrong_verify) { self::dk_blocked($chat, true); if ($strict) self::dk_global_blocked(true); }
        // Không khớp / thiếu số xác thực / mã trùng nhiều khách → Chờ gán (cả trong nhóm – để admin gán tay)
        self::add_pending($chat, $kind, $name, $m['text']);
        // Bật xác thực: trả lời GIỐNG NHAU dù mã có tồn tại hay không (không cho dò mã khách nào có thật)
        if ($strict) return 'Dạ em đã nhận yêu cầu đăng ký. Anh/chị copy đúng tin DK (gồm cả dãy số) ở nút "Nhận thông báo qua Zalo" trên trang báo cáo để đăng ký ngay, hoặc chờ em kiểm tra và xác nhận ạ.' . $sign;
        return 'Dạ em chưa tìm thấy mã "' . $cmd['code'] . '". Anh/chị copy đúng tin DK ở nút "Nhận thông báo qua Zalo" trên trang báo cáo, hoặc chờ em kiểm tra và xác nhận ạ.' . $sign;
    }

    private static function limit_text($kind) {
        return 'Dạ bot đã đủ số ' . ($kind === 'group' ? 'nhóm (' . self::FREE_GROUPS . ')' : 'người nhận (' . self::FREE_USERS . ')') . ' của gói Zalo Bot miễn phí nên chưa đăng ký thêm được. Em đã ghi nhận yêu cầu và sẽ liên hệ lại ạ.';
    }

    /* ================= Thao tác quản lý (trang quản lý) ================= */

    /** Lưu cài đặt Zalo. Token để trống = giữ token cũ. Dán token mới → tự kết nối. */
    public static function save($p) {
        $s = tnar_settings();
        $old = self::token($s);
        $tok = preg_replace('/\s+/', '', (string) ($p['zalo_token'] ?? ''));
        $changed = false;
        if ($tok !== '' && $tok !== $old) { $s['zalo_token'] = mb_substr($tok, 0, 300); $changed = true; }
        if (!empty($p['zalo_token_clear'])) {
            if ($old !== '') self::api('deleteWebhook', array(), $old);
            $s['zalo_token'] = ''; $changed = true;
        }
        foreach (array('budget', 'payment', 'monthly', 'stale') as $k) $s['zalo_t_' . $k] = empty($p['zalo_t_' . $k]) ? 0 : 1;
        foreach (array('zalo_skip_old', 'zalo_budget_qr', 'zalo_email_fallback', 'zalo_strict', 'zalo_paid') as $k) $s[$k] = empty($p[$k]) ? 0 : 1;
        $s['zalo_monthly_when'] = (($p['zalo_monthly_when'] ?? '') === 'day1') ? 'day1' : 'closed';
        $link = esc_url_raw(trim((string) ($p['zalo_bot_link'] ?? '')));
        $s['zalo_bot_link'] = preg_match('#^https?://#i', $link) ? $link : '';
        $s['zalo_sign'] = mb_substr(sanitize_text_field((string) ($p['zalo_sign'] ?? '')), 0, 60) ?: 'Tuấn Nguyễn Ads';
        update_option('tnar_settings', $s);
        if ($changed) delete_option('tnar_zalo_bot');
        if ($changed && $s['zalo_token'] !== '') {
            $r = self::connect();
            return array('ok' => $r['ok'], 'warn' => !empty($r['warn']), 'msg' => "Đã lưu cài đặt Zalo.\n" . $r['msg']);
        }
        return array('ok' => true, 'msg' => $changed ? 'Đã xoá token Zalo – ngừng gửi tin Zalo.' : 'Đã lưu cài đặt Zalo.');
    }

    /** Kết nối: getMe (lấy tên bot) + setWebhook với secret tự sinh */
    public static function connect() {
        $s = tnar_settings();
        if (self::token($s) === '') return array('ok' => false, 'msg' => 'Chưa nhập token Zalo Bot.');
        $me = self::api('getMe');
        if (!$me['ok']) {
            update_option('tnar_zalo_bot', array('ok' => 0, 'error' => trim($me['code'] . ' ' . $me['msg']), 'time' => current_time('mysql')), false);
            return array('ok' => false, 'msg' => 'Token không đúng hoặc không gọi được Zalo (getMe): ' . trim($me['code'] . ' ' . $me['msg']) . '. Vào Zalo Bot Manager → Reset token rồi dán token mới.');
        }
        $r = is_array($me['result']) ? $me['result'] : array();
        $link = '';
        foreach (array('link', 'share_link', 'url', 'deeplink', 'profile_url') as $k) if (!empty($r[$k]) && is_string($r[$k]) && preg_match('#^https?://#i', $r[$k])) { $link = $r[$k]; break; }
        $bot = array('ok' => 1, 'id' => sanitize_text_field((string) ($r['id'] ?? '')), 'name' => sanitize_text_field((string) ($r['display_name'] ?? ($r['account_name'] ?? ($r['name'] ?? '')))), 'account' => sanitize_text_field((string) ($r['account_name'] ?? '')), 'link' => esc_url_raw($link), 'time' => current_time('mysql'));
        update_option('tnar_zalo_bot', $bot, false);
        if (empty($s['zalo_secret'])) { $s['zalo_secret'] = wp_generate_password(40, false, false); update_option('tnar_settings', $s); }
        $url = rest_url('tnar/v1/zalo');
        $wh = self::api('setWebhook', array('url' => $url, 'secret_token' => $s['zalo_secret']));
        self::admin_code();
        $msg = 'Đã kết nối bot "' . ($bot['name'] ?: $bot['id']) . '".';
        if (!$wh['ok']) return array('ok' => true, 'warn' => true, 'msg' => $msg . ' Nhưng đặt webhook lỗi: ' . trim($wh['code'] . ' ' . $wh['msg']) . (stripos($url, 'https://') !== 0 ? ' (webhook cần địa chỉ https://)' : '') . '. Bot chưa nhận được tin DK.');
        update_option('tnar_zalo_webhook', array('time' => current_time('mysql'), 'url' => $url, 'ok' => 1), false);
        return array('ok' => true, 'msg' => $msg . ' Đã đặt webhook: ' . $url);
    }

    /** Kiểm tra webhook (getWebhookInfo) → lưu lại để hiện ở Cài đặt */
    public static function webhook_info() {
        $r = self::api('getWebhookInfo');
        $info = array('time' => current_time('mysql'), 'ok' => $r['ok'] ? 1 : 0, 'error' => $r['ok'] ? '' : trim($r['code'] . ' ' . $r['msg']), 'data' => array());
        if ($r['ok'] && is_array($r['result'])) {
            foreach ($r['result'] as $k => $v) {
                if (stripos((string) $k, 'secret') !== false || stripos((string) $k, 'token') !== false) continue; // không hiện secret
                $info['data'][sanitize_key($k)] = is_scalar($v) ? mb_substr(sanitize_text_field((string) $v), 0, 200) : mb_substr(wp_json_encode($v), 0, 200);
            }
        }
        update_option('tnar_zalo_whinfo', $info, false);
        return $r['ok'] ? array('ok' => true, 'msg' => 'Đã kiểm tra webhook.') : array('ok' => false, 'msg' => 'Không lấy được thông tin webhook: ' . $info['error']);
    }

    public static function test_send() {
        if (!self::connected()) return array('ok' => false, 'msg' => 'Chưa kết nối bot Zalo.');
        $subs = self::subs('admin');
        if (!$subs) return array('ok' => false, 'msg' => 'Chưa có người nhận của admin. Mở bot trên Zalo và nhắn: DK ADMIN ' . self::admin_code());
        $text = 'Tin thử từ trang báo cáo quảng cáo (' . current_time('H:i d/m/Y') . '). Bot đang hoạt động bình thường.' . "\n" . self::sign();
        // Bấm tay: gửi đồng bộ tối đa 2 người nhận, còn lại chạy nền
        foreach (array_slice($subs, 2) as $x) self::enqueue(array('kind' => 'chat', 'type' => 'test', 'chat_id' => $x['chat_id'], 'name' => $x['display_name'], 'text' => $text, 'client_id' => 0));
        $r = self::send_to(array_slice($subs, 0, 2), $text, 'test');
        return $r['ok'] ? array('ok' => true, 'warn' => $r['fail'] > 0, 'msg' => 'Đã gửi tin thử tới ' . $r['ok'] . '/' . $r['n'] . ' người nhận admin.' . ($r['fail'] ? ' Có lỗi – xem Nhật ký gửi.' : ''))
                        : array('ok' => false, 'msg' => 'Gửi tin thử thất bại – xem Nhật ký gửi Zalo.');
    }

    public static function new_admin_code() {
        $s = tnar_settings();
        $s['zalo_admin_code'] = self::rand_code(8);
        update_option('tnar_settings', $s);
        return array('ok' => true, 'msg' => 'Đã tạo mã DK ADMIN mới. Người nhận admin đã đăng ký vẫn giữ nguyên.');
    }

    /** Gán dòng chờ gán: $target = client_id (> 0) hoặc 'admin' */
    public static function assign($sub_id, $target) {
        global $wpdb;
        $sub = self::sub($sub_id);
        if (!$sub || $sub['status'] !== 'pending') return array('ok' => false, 'msg' => 'Không còn trong danh sách chờ gán.');
        if (self::limit_reached($sub['chat_id'], $sub['kind'])) return array('ok' => false, 'msg' => 'Đã đủ ' . ($sub['kind'] === 'group' ? self::FREE_GROUPS . ' nhóm' : self::FREE_USERS . ' người nhận') . ' của gói Free. Xoá bớt người nhận cũ hoặc bật "Đã nâng gói" trong Cài đặt Zalo.');
        if ($target === 'admin') { $cid = null; $who = 'admin'; }
        else {
            $c = TNAR_DB::client((int) $target);
            if (!$c) return array('ok' => false, 'msg' => 'Chọn khách để gán.');
            $cid = (int) $c['id']; $who = $c['name'];
        }
        self::attach($sub['chat_id'], $sub['kind'], $sub['display_name'], $cid, $sub['last_text']);
        $text = $cid ? 'Dạ em đã đăng ký ' . ($sub['kind'] === 'group' ? 'nhóm này' : 'anh/chị') . ' nhận thông báo quảng cáo của ' . $who . ". Xem báo cáo: " . TNAR_Report::url($c) . "\nMuốn dừng nhận, anh/chị nhắn HUY.\n" . self::sign()
                     : 'Đã đăng ký nhận thông báo quản trị.' . "\n" . self::sign();
        $r = self::connected() ? self::send_chat($sub['chat_id'], $text, 'reply', $sub['display_name'], (int) $cid) : array('ok' => false);
        return array('ok' => true, 'msg' => 'Đã gán ' . ($sub['display_name'] ?: $sub['chat_id']) . ' cho ' . $who . '.' . ($r['ok'] ? ' Đã nhắn xác nhận.' : ' (Chưa nhắn xác nhận được – xem Nhật ký gửi.)'));
    }

    public static function ignore($sub_id) {
        global $wpdb;
        $n = $wpdb->delete(self::t(), array('id' => (int) $sub_id, 'status' => 'pending'));
        return $n ? array('ok' => true, 'msg' => 'Đã bỏ qua.') : array('ok' => false, 'msg' => 'Không tìm thấy.');
    }

    public static function toggle($sub_id) {
        global $wpdb;
        $sub = self::sub($sub_id);
        if (!$sub || $sub['status'] === 'pending') return array('ok' => false, 'msg' => 'Không tìm thấy người nhận.');
        $on = $sub['status'] !== 'active';
        $wpdb->update(self::t(), array('status' => $on ? 'active' : 'off', 'err' => null), array('id' => (int) $sub['id']));
        return array('ok' => true, 'msg' => ($on ? 'Đã bật' : 'Đã tắt') . ' người nhận ' . ($sub['display_name'] ?: $sub['chat_id']) . '.');
    }

    public static function remove($sub_id) {
        global $wpdb;
        $sub = self::sub($sub_id);
        if (!$sub) return array('ok' => false, 'msg' => 'Không tìm thấy người nhận.');
        $wpdb->delete(self::t(), array('id' => (int) $sub['id']));
        return array('ok' => true, 'msg' => 'Đã xoá người nhận ' . ($sub['display_name'] ?: $sub['chat_id']) . '.');
    }
}
