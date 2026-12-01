<?php
/**
 * Tự cập nhật plugin từ GitHub Releases (repo public).
 * Mỗi Release cần: tag dạng v1.2.0 và file đính kèm tna-ads-report.zip.
 * WordPress kiểm tra cập nhật ~2 lần/ngày; nếu bật "Tự động cập nhật", WordPress tự cài bản mới.
 */
if (!defined('ABSPATH')) exit;

class TNAR_Updater {

    const REPO  = 'zznguyenanhtuanzz14i2-netizen/tna-ads-report';
    const SLUG  = 'tna-ads-report';
    const CACHE = 'tnar_gh_release';

    public static function init() {
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'inject'));
        add_filter('plugins_api', array(__CLASS__, 'info'), 20, 3);
        add_filter('auto_update_plugin', array(__CLASS__, 'auto'), 20, 2);
        add_filter('upgrader_source_selection', array(__CLASS__, 'fix_folder'), 10, 4);
        add_action('upgrader_process_complete', function () { delete_transient(self::CACHE); }, 10, 0);
    }

    public static function basename() {
        return plugin_basename(TNAR_FILE);
    }

    /** Bản mới nhất trên GitHub: ['version','zip','url','notes','date'] hoặc null */
    public static function latest($force = false) {
        $c = get_transient(self::CACHE);
        if (!$force && is_array($c)) return $c['version'] ? $c : null;

        $resp = wp_remote_get('https://api.github.com/repos/' . self::REPO . '/releases/latest', array(
            'timeout' => 15,
            'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'tna-ads-report/' . TNAR_VERSION),
        ));
        $data = is_wp_error($resp) ? null : json_decode(wp_remote_retrieve_body($resp), true);
        $out = array('version' => '', 'zip' => '', 'url' => '', 'notes' => '', 'date' => '', 'error' => '');
        if (is_wp_error($resp)) {
            $out['error'] = $resp->get_error_message();
        } elseif (wp_remote_retrieve_response_code($resp) !== 200 || !is_array($data)) {
            $out['error'] = 'GitHub trả về HTTP ' . wp_remote_retrieve_response_code($resp) . (isset($data['message']) ? ' – ' . $data['message'] : '');
        } else {
            foreach ((array) ($data['assets'] ?? array()) as $a) {
                if (($a['name'] ?? '') === self::SLUG . '.zip') { $out['zip'] = $a['browser_download_url']; break; }
            }
            if ($out['zip']) {
                $out['version'] = ltrim((string) ($data['tag_name'] ?? ''), 'vV');
                $out['url']     = (string) ($data['html_url'] ?? '');
                $out['notes']   = (string) ($data['body'] ?? '');
                $out['date']    = (string) ($data['published_at'] ?? '');
            } else {
                $out['error'] = 'Release mới nhất không có file ' . self::SLUG . '.zip';
            }
        }
        // Lỗi thì nhớ 1 giờ, thành công nhớ 6 giờ (GitHub giới hạn 60 lượt/giờ cho mỗi IP)
        set_transient(self::CACHE, $out, $out['version'] ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
        update_option('tnar_update_checked', array('time' => current_time('mysql'), 'error' => $out['error']), false);
        return $out['version'] ? $out : null;
    }

    public static function inject($transient) {
        if (!is_object($transient)) $transient = new stdClass();
        $r = self::latest();
        $item = (object) array(
            'id'          => self::REPO,
            'slug'        => self::SLUG,
            'plugin'      => self::basename(),
            'new_version' => $r ? $r['version'] : TNAR_VERSION,
            'url'         => 'https://github.com/' . self::REPO,
            'package'     => $r ? $r['zip'] : '',
            'requires_php'=> '7.4',
        );
        if ($r && version_compare($r['version'], TNAR_VERSION, '>')) {
            $transient->response[self::basename()] = $item;
            if (isset($transient->no_update[self::basename()])) unset($transient->no_update[self::basename()]);
        } else {
            // có mặt trong no_update thì WordPress mới hiện nút "Bật tự động cập nhật"
            $transient->no_update[self::basename()] = $item;
        }
        return $transient;
    }

    public static function info($res, $action, $args) {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG) return $res;
        $r = self::latest();
        return (object) array(
            'name'          => 'TNA Ads Report – Báo cáo chi phí quảng cáo',
            'slug'          => self::SLUG,
            'version'       => $r ? $r['version'] : TNAR_VERSION,
            'author'        => 'Tuấn Nguyễn Ads',
            'homepage'      => 'https://github.com/' . self::REPO,
            'download_link' => $r ? $r['zip'] : '',
            'last_updated'  => $r ? $r['date'] : '',
            'sections'      => array(
                'changelog' => $r ? wpautop(esc_html($r['notes'] ?: 'Bản ' . $r['version'])) : 'Chưa có thông tin.',
            ),
        );
    }

    /** Tự cài bản mới khi cài đặt "Tự động cập nhật" đang bật (mặc định bật) */
    public static function auto($update, $item) {
        if (isset($item->plugin) && $item->plugin === self::basename()) {
            return !empty(tnar_settings()['auto_update']) ? true : $update;
        }
        return $update;
    }

    /** Đảm bảo thư mục sau khi giải nén tên là tna-ads-report (để không thành plugin thứ 2) */
    public static function fix_folder($source, $remote_source, $upgrader, $extra = array()) {
        if (empty($extra['plugin']) || $extra['plugin'] !== self::basename()) return $source;
        $want = trailingslashit($remote_source) . self::SLUG . '/';
        if (trailingslashit($source) === $want) return $source;
        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($source, $want, true)) return $want;
        return $source;
    }
}
