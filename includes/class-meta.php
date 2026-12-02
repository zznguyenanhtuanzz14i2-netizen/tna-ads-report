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
        $err = null; // lỗi gần nhất của lần chạy này: ['msg','code']
        $found = self::discover($s);
        if (is_wp_error($found)) {
            $log[] = 'Không quét được danh sách tài khoản: ' . $found->get_error_message();
            $err = array('msg' => $found->get_error_message(), 'code' => self::err_code($found));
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
        $n_ok = 0;
        foreach ($ids as $id) {
            $r = self::sync_account($id, $since, $until, $s);
            if (!$r['ok']) {
                $all_ok = false;
                if (!$err || (int) ($r['code'] ?? 0) === 190) $err = array('msg' => 'act_' . $id . ': ' . $r['msg'], 'code' => (int) ($r['code'] ?? 0));
            } else {
                $n_ok++;
            }
            $log[] = 'act_' . $id . ': ' . $r['msg'];
        }
        update_option('tnar_meta_log', array('time' => current_time('mysql'), 'lines' => $log), false);
        // Mốc cảnh báo "dữ liệu ngừng cập nhật": thành công ≥ 1 TK; lỗi gần nhất (xoá khi lần chạy không còn lỗi)
        if ($n_ok > 0) update_option('tnar_meta_ok', current_time('mysql'), false);
        if ($err) update_option('tnar_meta_err', array('time' => current_time('mysql'), 'msg' => $err['msg'], 'code' => (int) $err['code']), false);
        else delete_option('tnar_meta_err');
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
            return array('ok' => false, 'msg' => 'Lỗi: ' . $info->get_error_message(), 'code' => self::err_code($info));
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
                'fields'         => 'campaign_id,campaign_name,spend,impressions,clicks,actions',
                'limit'          => 500,
                'access_token'   => $s['meta_token'],
            );
            $next = add_query_arg(array_map('rawurlencode', $params), $url);
            $guard = 0;
            while ($next && $guard++ < 50) {
                $res = self::get($next);
                if (is_wp_error($res)) {
                    TNAR_DB::touch_seen('meta', $id, $info['name'] ?? null, $info['currency'] ?? null, $res->get_error_message());
                    return array('ok' => false, 'msg' => 'Lỗi: ' . $res->get_error_message(), 'code' => self::err_code($res));
                }
                foreach (($res['data'] ?? array()) as $d) {
                    $rows[] = array(
                        'day'           => $d['date_start'],
                        'campaign_id'   => $d['campaign_id'] ?? '0',
                        'campaign_name' => $d['campaign_name'] ?? '',
                        'spend'         => (float) ($d['spend'] ?? 0),
                        'impressions'   => (int) ($d['impressions'] ?? 0),
                        'clicks'        => (int) ($d['clicks'] ?? 0),
                    ) + self::parse_actions($d['actions'] ?? array());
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

    /**
     * Kết quả từ mảng actions của Insights:
     *   msgs  = onsite_conversion.messaging_conversation_started_7d
     *   leads = onsite_conversion.lead_grouped (nếu có), không thì lead (không cộng chồng)
     *   calls = click_to_call_native_call_placed (không có = 0)
     */
    public static function parse_actions($actions) {
        $v = array();
        foreach ((array) $actions as $a) {
            if (!is_array($a) || !isset($a['action_type'])) continue;
            $v[(string) $a['action_type']] = (int) round((float) ($a['value'] ?? 0));
        }
        return array(
            'msgs'  => $v['onsite_conversion.messaging_conversation_started_7d'] ?? 0,
            'leads' => $v['onsite_conversion.lead_grouped'] ?? ($v['lead'] ?? 0),
            'calls' => $v['click_to_call_native_call_placed'] ?? 0,
        );
    }

    /**
     * Kiểm tra token (1.4.1): /debug_token (hạn, quyền) + /me (tên) + /me/adaccounts (số TK thấy được).
     * @return array ['ok' => bool, 'warn' => bool, 'msg' => string, 'info' => [...]]
     */
    public static function check_token($s = null) {
        if (!$s) $s = tnar_settings();
        $tok = (string) $s['meta_token'];
        if ($tok === '') return array('ok' => false, 'msg' => 'Chưa nhập token Facebook.', 'info' => array());
        $v = 'https://graph.facebook.com/' . rawurlencode($s['meta_version']);
        $me = self::get($v . '/me', array('fields' => 'id,name', 'access_token' => $tok));
        if (is_wp_error($me)) {
            $code = self::err_code($me);
            return array('ok' => false, 'msg' => 'Token KHÔNG dùng được: ' . $me->get_error_message() . ($code === 190 ? "\nToken hết hạn hoặc bị thu hồi – tạo token mới (Business Settings → Người dùng hệ thống → Tạo mã, quyền ads_read, Không bao giờ hết hạn)." : ''), 'info' => array('code' => $code));
        }
        $info = array('id' => (string) ($me['id'] ?? ''), 'name' => (string) ($me['name'] ?? ''), 'expires' => null, 'scopes' => null, 'accounts' => null);
        $lines = array('Token hợp lệ: ' . ($info['name'] !== '' ? $info['name'] . ' ' : '') . '(ID ' . $info['id'] . ').');
        $warn = false;
        $dbg = self::get($v . '/debug_token', array('input_token' => $tok, 'access_token' => $tok));
        if (!is_wp_error($dbg) && isset($dbg['data'])) {
            $d = $dbg['data'];
            $exp = (int) ($d['expires_at'] ?? 0);
            $info['expires'] = $exp;
            $info['scopes'] = isset($d['scopes']) ? (array) $d['scopes'] : null;
            if (isset($d['is_valid']) && !$d['is_valid']) { $warn = true; $lines[] = 'Facebook báo token không còn hiệu lực.'; }
            $lines[] = 'Hạn dùng: ' . ($exp === 0 ? 'không hết hạn' : 'hết hạn lúc ' . get_date_from_gmt(gmdate('Y-m-d H:i:s', $exp), 'H:i d/m/Y') . ($exp - time() < 7 * DAY_IN_SECONDS ? ' – SẮP HẾT HẠN, nên tạo token "Không bao giờ hết hạn"' : ''));
            if ($exp !== 0 && $exp - time() < 7 * DAY_IN_SECONDS) $warn = true;
        } else {
            $lines[] = 'Hạn dùng: không đọc được (debug_token)' . (is_wp_error($dbg) ? ' – ' . $dbg->get_error_message() : '') . '.';
        }
        if ($info['scopes'] === null) {
            $perm = self::get($v . '/me/permissions', array('access_token' => $tok));
            if (!is_wp_error($perm) && isset($perm['data'])) {
                $info['scopes'] = array();
                foreach ($perm['data'] as $p) if (($p['status'] ?? '') === 'granted') $info['scopes'][] = $p['permission'];
            }
        }
        if ($info['scopes'] !== null) {
            $has = in_array('ads_read', $info['scopes'], true) || in_array('ads_management', $info['scopes'], true);
            if (!$has) $warn = true;
            $lines[] = 'Quyền ads_read: ' . ($has ? 'có' : 'KHÔNG CÓ – tạo lại token và tick ads_read');
        } else {
            $lines[] = 'Quyền ads_read: không đọc được.';
        }
        $n = 0; $guard = 0;
        $next = add_query_arg(array_map('rawurlencode', array('fields' => 'account_id', 'limit' => 200, 'access_token' => $tok)), $v . '/me/adaccounts');
        while ($next && $guard++ < 20) {
            $res = self::get($next);
            if (is_wp_error($res)) { $warn = true; $lines[] = 'Không đọc được danh sách TK quảng cáo: ' . $res->get_error_message(); $n = null; break; }
            $n += count($res['data'] ?? array());
            $next = $res['paging']['next'] ?? null;
        }
        if ($n !== null) {
            $info['accounts'] = $n;
            $lines[] = 'Số tài khoản quảng cáo thấy được: ' . $n . ($n === 0 ? ' – chưa chỉ định TK quảng cáo cho người dùng hệ thống (Business Settings → Người dùng hệ thống → Chỉ định tài sản)' : '');
            if ($n === 0) $warn = true;
        }
        return array('ok' => true, 'warn' => $warn, 'msg' => implode("\n", $lines), 'info' => $info);
    }

    /** Mã lỗi Facebook từ WP_Error (VD 190 = token hết hạn/bị thu hồi), 0 nếu không rõ */
    public static function err_code($e) {
        if (!is_wp_error($e)) return 0;
        $d = $e->get_error_data();
        if (is_array($d) && isset($d['fb_code'])) return (int) $d['fb_code'];
        return preg_match('/\[code (\d+)\]/', $e->get_error_message(), $m) ? (int) $m[1] : 0;
    }

    /** GET JSON, trả về mảng hoặc WP_Error */
    private static function get($url, $params = null) {
        if ($params) $url = add_query_arg(array_map('rawurlencode', $params), $url);
        $resp = wp_remote_get($url, array('timeout' => 30));
        if (is_wp_error($resp)) return $resp;
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body)) return new WP_Error('tnar_meta', 'Phản hồi không hợp lệ từ Facebook (HTTP ' . wp_remote_retrieve_response_code($resp) . ')');
        if (isset($body['error'])) {
            return new WP_Error('tnar_meta', ($body['error']['message'] ?? 'Lỗi API') . ' [code ' . ($body['error']['code'] ?? '?') . ']', array('fb_code' => (int) ($body['error']['code'] ?? 0)));
        }
        return $body;
    }
}
