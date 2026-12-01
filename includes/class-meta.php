<?php
/** Lấy chi phí từ Facebook (Meta Marketing API) bằng token System User */
if (!defined('ABSPATH')) exit;

class TNAR_Meta {

    /**
     * Tự tìm mọi tài khoản quảng cáo mà token System User được quyền xem (trong BM).
     * Trả về mảng ID hoặc WP_Error.
     */
    public static function discover($s = null) {
        if (!$s) $s = tnar_settings();
        $url = 'https://graph.facebook.com/' . rawurlencode($s['meta_version']) . '/me/adaccounts';
        $next = add_query_arg(array_map('rawurlencode', array('fields' => 'account_id,name,currency,account_status', 'limit' => 200, 'access_token' => $s['meta_token'])), $url);
        $ids = array();
        $guard = 0;
        while ($next && $guard++ < 20) {
            $res = self::get($next);
            if (is_wp_error($res)) return $res;
            foreach (($res['data'] ?? array()) as $a) {
                $id = TNAR_DB::norm_account($a['account_id'] ?? ($a['id'] ?? ''));
                if ($id === '') continue;
                $ids[] = $id;
                $closed = in_array((int) ($a['account_status'] ?? 1), array(2, 100, 101), true);
                TNAR_DB::touch_seen('meta', $id, ($a['name'] ?? '') . ($closed ? ' (đã đóng/vô hiệu)' : ''), $a['currency'] ?? null, null, false);
            }
            $next = $res['paging']['next'] ?? null;
        }
        update_option('tnar_meta_accounts', $ids, false);
        return $ids;
    }

    /** Đồng bộ mọi tài khoản Facebook tìm thấy trong BM + các tài khoản đã gán cho khách */
    public static function sync_all($since = null, $until = null) {
        $s = tnar_settings();
        if (empty($s['meta_token'])) return array('ok' => false, 'msg' => 'Chưa nhập token Facebook');

        $log = array();
        $found = self::discover($s);
        if (is_wp_error($found)) {
            $log[] = 'Không quét được danh sách tài khoản: ' . $found->get_error_message();
            $found = (array) get_option('tnar_meta_accounts', array()); // dùng danh sách lần trước
        } else {
            $log[] = 'Tìm thấy ' . count($found) . ' tài khoản trong BM.';
        }
        global $wpdb;
        $mapped = $wpdb->get_col("SELECT DISTINCT account_id FROM " . TNAR_DB::t('accounts') . " WHERE platform = 'meta'");
        $ids = array_values(array_unique(array_merge($found, $mapped ?: array())));

        $today = current_time('Y-m-d');
        if (!$until) $until = $today;
        if (!$since) $since = date('Y-m-d', strtotime($today . ' -' . max(1, (int) $s['meta_days_back']) . ' day'));

        $all_ok = true;
        foreach ($ids as $id) {
            $r = self::sync_account($id, $since, $until, $s);
            if (!$r['ok']) $all_ok = false;
            $log[] = 'act_' . $id . ': ' . $r['msg'];
        }
        update_option('tnar_meta_log', array('time' => current_time('mysql'), 'lines' => $log), false);
        return array('ok' => $all_ok && !is_wp_error($found), 'msg' => implode("\n", $log));
    }

    public static function sync_account($id, $since, $until, $s = null) {
        if (!$s) $s = tnar_settings();
        $id   = TNAR_DB::norm_account($id);
        $base = 'https://graph.facebook.com/' . rawurlencode($s['meta_version']) . '/act_' . $id;

        // Thông tin tài khoản (tên, tiền tệ)
        $info = self::get($base, array('fields' => 'name,currency,timezone_name', 'access_token' => $s['meta_token']));
        if (is_wp_error($info)) {
            TNAR_DB::touch_seen('meta', $id, null, null, $info->get_error_message());
            return array('ok' => false, 'msg' => 'Lỗi: ' . $info->get_error_message());
        }

        // Chia khoảng ngày dài thành các đoạn 31 ngày để tránh giới hạn của API
        $rows  = array();
        $start = $since;
        while ($start <= $until) {
            $end = min($until, date('Y-m-d', strtotime($start . ' +30 day')));
            $url = $base . '/insights';
            $params = array(
                'level'          => 'campaign',
                'time_increment' => 1,
                'time_range'     => wp_json_encode(array('since' => $start, 'until' => $end)),
                'fields'         => 'campaign_id,campaign_name,spend,impressions,clicks',
                'limit'          => 500,
                'access_token'   => $s['meta_token'],
            );
            $next = add_query_arg(array_map('rawurlencode', $params), $url);
            $guard = 0;
            while ($next && $guard++ < 50) {
                $res = self::get($next);
                if (is_wp_error($res)) {
                    TNAR_DB::touch_seen('meta', $id, $info['name'] ?? null, $info['currency'] ?? null, $res->get_error_message());
                    return array('ok' => false, 'msg' => 'Lỗi: ' . $res->get_error_message());
                }
                foreach (($res['data'] ?? array()) as $d) {
                    $rows[] = array(
                        'day'           => $d['date_start'],
                        'campaign_id'   => $d['campaign_id'] ?? '0',
                        'campaign_name' => $d['campaign_name'] ?? '',
                        'spend'         => (float) ($d['spend'] ?? 0),
                        'impressions'   => (int) ($d['impressions'] ?? 0),
                        'clicks'        => (int) ($d['clicks'] ?? 0),
                    );
                }
                $next = $res['paging']['next'] ?? null;
            }
            $start = date('Y-m-d', strtotime($end . ' +1 day'));
        }

        $n = TNAR_DB::replace_spend('meta', $id, $since, $until, $rows);
        TNAR_DB::touch_seen('meta', $id, $info['name'] ?? null, $info['currency'] ?? null, null);
        $warn = (!empty($info['currency']) && $info['currency'] !== 'VND') ? ' (CẢNH BÁO: tiền tệ ' . $info['currency'] . ', không phải VND)' : '';
        return array('ok' => true, 'msg' => sprintf('OK %d dòng (%s → %s)%s', $n, $since, $until, $warn));
    }

    /** GET JSON, trả về mảng hoặc WP_Error */
    private static function get($url, $params = null) {
        if ($params) $url = add_query_arg(array_map('rawurlencode', $params), $url);
        $resp = wp_remote_get($url, array('timeout' => 30));
        if (is_wp_error($resp)) return $resp;
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body)) return new WP_Error('tnar_meta', 'Phản hồi không hợp lệ từ Facebook (HTTP ' . wp_remote_retrieve_response_code($resp) . ')');
        if (isset($body['error'])) {
            return new WP_Error('tnar_meta', ($body['error']['message'] ?? 'Lỗi API') . ' [code ' . ($body['error']['code'] ?? '?') . ']');
        }
        return $body;
    }
}
