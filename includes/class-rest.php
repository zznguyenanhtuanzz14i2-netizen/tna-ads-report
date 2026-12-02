<?php
/**
 * Endpoint nhận dữ liệu từ Google Ads Script (chạy trong MCC).
 * POST /wp-json/tnar/v1/google   header: X-TNAR-Key: <khoá bí mật>
 * Body: {"account_id":"123-456-7890","name":"...","currency":"VND","since":"2026-12-01","until":"2026-12-03",
 *        "rows":[{"date":"2026-12-01","campaign_id":"1","campaign_name":"...","cost":12345,"impressions":1,"clicks":1,"conv":2.5,"calls":1}]}
 *        (conv, calls từ bản 1.4.0 – script cũ không gửi thì tính 0)
 *
 * POST /wp-json/tnar/v1/sepay   header: Authorization: Apikey <khoá SePay>  – webhook giao dịch tiền vào của SePay
 * POST /wp-json/tnar/v1/zalo    header: X-Bot-Api-Secret-Token: <secret>     – webhook Zalo Bot (1.5.0)
 */
if (!defined('ABSPATH')) exit;

class TNAR_Rest {

    public static function init() {
        add_action('rest_api_init', function () {
            register_rest_route('tnar/v1', '/google', array(
                'methods'             => 'POST',
                'callback'            => array(__CLASS__, 'google'),
                'permission_callback' => array(__CLASS__, 'auth'),
            ));
            register_rest_route('tnar/v1', '/sepay', array(
                'methods'             => 'POST',
                'callback'            => array(__CLASS__, 'sepay'),
                'permission_callback' => array(__CLASS__, 'auth_sepay'),
            ));
            register_rest_route('tnar/v1', '/zalo', array(
                'methods'             => 'POST',
                'callback'            => array('TNAR_Zalo', 'webhook'),
                'permission_callback' => array('TNAR_Zalo', 'auth_webhook'),
            ));
            register_rest_route('tnar/v1', '/ping', array(
                'methods'             => 'GET',
                'callback'            => function () { return array('ok' => true, 'plugin' => 'tna-ads-report', 'version' => TNAR_VERSION); },
                'permission_callback' => '__return_true',
            ));
        });
    }

    public static function auth(WP_REST_Request $req) {
        $s = tnar_settings();
        $key = (string) $req->get_header('x_tnar_key');
        if ($key === '') $key = (string) $req->get_param('key'); // dự phòng nếu hosting chặn header lạ
        if (empty($s['google_secret']) || $key === '' || !hash_equals($s['google_secret'], $key)) {
            return new WP_Error('tnar_forbidden', 'Sai khoá bí mật', array('status' => 403));
        }
        return true;
    }

    public static function google(WP_REST_Request $req) {
        $p = $req->get_json_params();
        if (!is_array($p)) return new WP_Error('tnar_bad', 'Body không phải JSON', array('status' => 400));

        $acc   = TNAR_DB::norm_account($p['account_id'] ?? '');
        $since = (string) ($p['since'] ?? '');
        $until = (string) ($p['until'] ?? '');
        $re    = '/^\d{4}-\d{2}-\d{2}$/';
        if ($acc === '' || !preg_match($re, $since) || !preg_match($re, $until) || $since > $until) {
            return new WP_Error('tnar_bad', 'Thiếu account_id hoặc khoảng ngày sai', array('status' => 400));
        }
        // Giới hạn 400 ngày mỗi lần để tránh xoá nhầm dữ liệu lớn
        if ((strtotime($until) - strtotime($since)) / 86400 > 400) {
            return new WP_Error('tnar_bad', 'Khoảng ngày quá dài (tối đa 400 ngày/lần)', array('status' => 400));
        }

        $rows = array();
        foreach ((array) ($p['rows'] ?? array()) as $r) {
            if (!is_array($r) || !preg_match($re, (string) ($r['date'] ?? ''))) continue;
            $rows[] = array(
                'day'           => $r['date'],
                'campaign_id'   => (string) ($r['campaign_id'] ?? '0'),
                'campaign_name' => sanitize_text_field((string) ($r['campaign_name'] ?? '')),
                'spend'         => (float) ($r['cost'] ?? 0),
                'impressions'   => (int) ($r['impressions'] ?? 0),
                'clicks'        => (int) ($r['clicks'] ?? 0),
                'conv'          => (float) ($r['conv'] ?? 0),
                'calls'         => (int) ($r['calls'] ?? 0),
            );
        }

        $n = TNAR_DB::replace_spend('google', $acc, $since, $until, $rows);
        TNAR_DB::touch_seen('google', $acc, sanitize_text_field((string) ($p['name'] ?? '')), sanitize_text_field((string) ($p['currency'] ?? '')), null);
        update_option('tnar_google_last', current_time('mysql'), false);

        return array('ok' => true, 'account_id' => $acc, 'rows' => $n);
    }

    /**
     * Xác thực webhook SePay: header "Authorization: Apikey <khoá>" (chấp nhận cả "Bearer <khoá>").
     * Hosting nào làm rơi header Authorization thì dùng dự phòng ?key=<khoá> trên URL webhook.
     */
    public static function auth_sepay(WP_REST_Request $req) {
        $s = tnar_settings();
        $h = trim((string) $req->get_header('authorization'));
        if ($h === '') {
            foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION') as $k) {
                if (!empty($_SERVER[$k])) { $h = trim((string) wp_unslash($_SERVER[$k])); break; }
            }
        }
        $key = '';
        if (preg_match('/^(?:Apikey|Bearer)\s+(\S+)$/i', $h, $m)) $key = $m[1];
        if ($key === '') $key = (string) $req->get_param('key');
        if (empty($s['sepay_key']) || $key === '' || !hash_equals((string) $s['sepay_key'], $key)) {
            return new WP_Error('tnar_unauthorized', 'Sai khoá API', array('status' => 401));
        }
        return true;
    }

    public static function sepay(WP_REST_Request $req) {
        $p = $req->get_json_params();
        if (!is_array($p)) $p = $req->get_body_params();
        if (!is_array($p) || !isset($p['id'])) return new WP_Error('tnar_bad', 'Thiếu id giao dịch', array('status' => 400));
        $r = TNAR_Service::sepay_receive($p);
        if ($r === 'error') return new WP_Error('tnar_db', 'Không lưu được giao dịch, vui lòng gửi lại', array('status' => 500)); // SePay tự gửi lại
        return array('success' => true, 'status' => $r);
    }
}
