<?php
/** Bảng dữ liệu + truy vấn */
if (!defined('ABSPATH')) exit;

class TNAR_DB {

    public static function t($name) {
        global $wpdb;
        return $wpdb->prefix . 'tnar_' . $name;
    }

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $cs = $wpdb->get_charset_collate();

        dbDelta("CREATE TABLE " . self::t('clients') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(191) NOT NULL,
            codes varchar(255) NULL,
            emails text NULL,
            fee_type varchar(10) NOT NULL DEFAULT 'percent',
            fee_percent decimal(5,2) NULL,
            fee_fixed bigint(20) NOT NULL DEFAULT 0,
            opening_balance bigint(20) NOT NULL DEFAULT 0,
            start_month char(7) NOT NULL,
            start_date date NULL,
            alert_days decimal(5,1) NOT NULL DEFAULT 3.0,
            alert_client tinyint(1) NOT NULL DEFAULT 1,
            token varchar(40) NOT NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            last_alert date NULL,
            pay_bank tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token)
        ) $cs;");

        dbDelta("CREATE TABLE " . self::t('accounts') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            client_id bigint(20) unsigned NOT NULL,
            platform varchar(10) NOT NULL,
            account_id varchar(40) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY plat_acc (platform,account_id),
            KEY client_id (client_id)
        ) $cs;");

        dbDelta("CREATE TABLE " . self::t('seen') . " (
            platform varchar(10) NOT NULL,
            account_id varchar(40) NOT NULL,
            name varchar(191) NULL,
            currency varchar(10) NULL,
            last_sync datetime NULL,
            last_error text NULL,
            PRIMARY KEY  (platform,account_id)
        ) $cs;");

        dbDelta("CREATE TABLE " . self::t('spend') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            platform varchar(10) NOT NULL,
            account_id varchar(40) NOT NULL,
            day date NOT NULL,
            campaign_id varchar(40) NOT NULL,
            campaign_name varchar(255) NULL,
            spend decimal(16,2) NOT NULL DEFAULT 0,
            impressions bigint(20) NOT NULL DEFAULT 0,
            clicks bigint(20) NOT NULL DEFAULT 0,
            msgs bigint(20) NOT NULL DEFAULT 0,
            leads bigint(20) NOT NULL DEFAULT 0,
            calls bigint(20) NOT NULL DEFAULT 0,
            conv decimal(12,2) NOT NULL DEFAULT 0,
            client_id bigint(20) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_row (platform,account_id,day,campaign_id),
            KEY acc_day (platform,account_id,day),
            KEY client_day (client_id,day)
        ) $cs;");

        // Danh bạ chiến dịch + kết quả gán khách.
        // manual_client: NULL = tự động, -1 = không tính cho ai, >0 = gán tay cho khách
        // client_id: kết quả cuối (0 = chưa gán, -1 = không tính) ; how: manual|code|account|none|conflict|ignore
        dbDelta("CREATE TABLE " . self::t('campaigns') . " (
            platform varchar(10) NOT NULL,
            account_id varchar(40) NOT NULL,
            campaign_id varchar(40) NOT NULL,
            name varchar(255) NULL,
            last_day date NULL,
            manual_client bigint(20) NULL,
            client_id bigint(20) NOT NULL DEFAULT 0,
            how varchar(10) NOT NULL DEFAULT 'none',
            PRIMARY KEY  (platform,account_id,campaign_id),
            KEY client_id (client_id)
        ) $cs;");

        dbDelta("CREATE TABLE " . self::t('payments') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            client_id bigint(20) unsigned NOT NULL,
            pay_date date NOT NULL,
            amount bigint(20) NOT NULL,
            note varchar(255) NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY client_date (client_id,pay_date)
        ) $cs;");

        // 1.4.0: giao dịch ngân hàng nhận từ SePay (src = sepay) hoặc dán sao kê (src = paste, chống trùng bằng dedupe_key)
        dbDelta("CREATE TABLE " . self::t('bank_tx') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            sepay_id varchar(64) NOT NULL,
            gateway varchar(50) NULL,
            account varchar(40) NULL,
            tx_time datetime NOT NULL,
            amount bigint(20) NOT NULL DEFAULT 0,
            content text NULL,
            reference varchar(100) NULL,
            status varchar(10) NOT NULL DEFAULT 'pending',
            client_id bigint(20) NOT NULL DEFAULT 0,
            payment_id bigint(20) NOT NULL DEFAULT 0,
            src varchar(10) NOT NULL DEFAULT 'sepay',
            dedupe_key varchar(64) NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY sepay_id (sepay_id),
            UNIQUE KEY dedupe_key (dedupe_key),
            KEY status (status),
            KEY payment_id (payment_id)
        ) $cs;");

        // 1.4.1: chốt sổ tháng – số liệu đã chốt của từng khách/tháng (params = tham số phí/VAT lúc chốt + điều chỉnh đã hấp thụ, JSON)
        dbDelta("CREATE TABLE " . self::t('closings') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            client_id bigint(20) unsigned NOT NULL,
            month char(7) NOT NULL,
            spend_fb bigint(20) NOT NULL DEFAULT 0,
            spend_gg bigint(20) NOT NULL DEFAULT 0,
            fee bigint(20) NOT NULL DEFAULT 0,
            vat bigint(20) NOT NULL DEFAULT 0,
            adj bigint(20) NOT NULL DEFAULT 0,
            total bigint(20) NOT NULL DEFAULT 0,
            paid bigint(20) NOT NULL DEFAULT 0,
            opening bigint(20) NOT NULL DEFAULT 0,
            closing bigint(20) NOT NULL DEFAULT 0,
            fee_rate decimal(5,2) NOT NULL DEFAULT 0,
            params text NULL,
            closed_at datetime NOT NULL,
            closed_by varchar(60) NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY client_month (client_id,month)
        ) $cs;");

        // 1.4.1: nhật ký mọi thao tác tiền (thêm/sửa/xoá; nguồn: tay/SePay/sao kê)
        dbDelta("CREATE TABLE " . self::t('money_log') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            src varchar(10) NOT NULL DEFAULT 'manual',
            who varchar(60) NULL,
            action varchar(10) NOT NULL,
            payment_id bigint(20) NOT NULL DEFAULT 0,
            client_id bigint(20) NOT NULL DEFAULT 0,
            client_name varchar(191) NULL,
            pay_date date NULL,
            old_amount bigint(20) NULL,
            new_amount bigint(20) NULL,
            note varchar(255) NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) $cs;");

        // 1.5.0: người nhận thông báo Zalo (client_id NULL = admin hoặc chờ gán; kind user|group; status active|pending|off)
        dbDelta("CREATE TABLE " . self::t('zalo_subs') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            chat_id varchar(64) NOT NULL,
            kind varchar(10) NOT NULL DEFAULT 'user',
            display_name varchar(191) NULL,
            client_id bigint(20) NULL,
            status varchar(10) NOT NULL DEFAULT 'active',
            err varchar(255) NULL,
            last_text varchar(255) NULL,
            created_at datetime NOT NULL,
            last_msg_at datetime NULL,
            PRIMARY KEY  (id),
            KEY chat_id (chat_id),
            KEY client_status (client_id,status)
        ) $cs;");

        // 1.5.0: nhật ký gửi Zalo
        dbDelta("CREATE TABLE " . self::t('zalo_log') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            chat_id varchar(64) NULL,
            display_name varchar(191) NULL,
            client_id bigint(20) NOT NULL DEFAULT 0,
            type varchar(20) NOT NULL DEFAULT '',
            ok tinyint(1) NOT NULL DEFAULT 0,
            err_code varchar(40) NULL,
            err_msg varchar(255) NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at)
        ) $cs;");

        // 1.5.0: hàng đợi gửi Zalo chạy nền (giữ chỗ nguyên tử từng việc bằng status/claim → không gửi trùng khi cron chạy song song)
        dbDelta("CREATE TABLE " . self::t('zalo_queue') . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            kind varchar(10) NOT NULL DEFAULT 'client',
            type varchar(20) NOT NULL DEFAULT '',
            client_id bigint(20) NOT NULL DEFAULT 0,
            ref varchar(40) NOT NULL DEFAULT '',
            job longtext NULL,
            status varchar(10) NOT NULL DEFAULT 'wait',
            attempts int(11) NOT NULL DEFAULT 0,
            claim varchar(20) NULL,
            claimed_at datetime NULL,
            PRIMARY KEY  (id),
            KEY status_id (status,id),
            KEY ref (ref)
        ) $cs;");

        $prev = get_option('tnar_db_version');
        // Bản thử 1.5.0 cũ lưu hàng đợi trong option → chuyển sang bảng
        $oldq = get_option('tnar_zalo_queue');
        if (is_array($oldq)) {
            foreach ($oldq as $job) if (is_array($job) && !empty($job['client_id'])) $wpdb->insert(self::t('zalo_queue'), array('created_at' => current_time('mysql'), 'kind' => 'client', 'type' => mb_substr((string) ($job['type'] ?? ''), 0, 20), 'client_id' => (int) $job['client_id'], 'ref' => '', 'job' => wp_json_encode($job), 'status' => 'wait', 'attempts' => 0));
            delete_option('tnar_zalo_queue');
        }
        // Bản thử 1.5.0 cũ lưu nguyên payload webhook lạ (có thể chứa tên/SĐT/nội dung tin) → xoá, bản mới chỉ lưu bộ khung
        if ($prev !== TNAR_VERSION) delete_option('tnar_zalo_unknown');
        update_option('tnar_db_version', TNAR_VERSION);

        // 1.4.0: khoá webhook SePay tự sinh; mốc đồng bộ Facebook lấy từ lần đồng bộ TK gần nhất (tránh báo "dữ liệu cũ" nhầm ngay sau khi nâng cấp)
        $st = get_option('tnar_settings', array());
        if (is_array($st) && empty($st['sepay_key'])) {
            $st['sepay_key'] = wp_generate_password(32, false, false);
            update_option('tnar_settings', $st);
        }
        if (!get_option('tnar_meta_ok')) {
            $last = $wpdb->get_var("SELECT MAX(last_sync) FROM " . self::t('seen') . " WHERE platform = 'meta'");
            if ($last) update_option('tnar_meta_ok', $last, false);
        }

        // 1.3.4: chi tiêu lưu số nguyên VNĐ → làm tròn dữ liệu cũ (ROUND chạy được trên MySQL và SQLite)
        if ($prev && version_compare($prev, '1.3.4', '<')) {
            $wpdb->query("UPDATE " . self::t('spend') . " SET spend = ROUND(spend) WHERE spend <> ROUND(spend)");
        }
        if ($prev && version_compare($prev, '1.3.2', '<')) {
            global $wpdb;
            $wpdb->query("UPDATE " . self::t('clients') . " SET start_date = CONCAT(start_month, '-01') WHERE start_date IS NULL");
        }
        // Nâng cấp từ bản < 1.2: dựng danh bạ chiến dịch từ dữ liệu chi tiêu cũ rồi gán lại
        if ($prev && version_compare($prev, '1.2.0', '<')) {
            global $wpdb;
            $rows = $wpdb->get_results("SELECT platform, account_id, campaign_id, MAX(campaign_name) AS name, MAX(day) AS last_day FROM " . self::t('spend') . " GROUP BY platform, account_id, campaign_id", ARRAY_A) ?: array();
            foreach ($rows as $r) self::upsert_campaign($r['platform'], $r['account_id'], $r['campaign_id'], $r['name'], $r['last_day']);
            self::recompute_all();
        }
    }

    /* ---------- Chuẩn hoá ---------- */

    /** Chỉ giữ chữ số: 'act_123' -> '123', '123-456-7890' -> '1234567890' */
    public static function norm_account($id) {
        return preg_replace('/\D+/', '', (string) $id);
    }

    /** Hiển thị ID: Google 1234567890 -> 123-456-7890 */
    public static function fmt_account($platform, $id) {
        if ($platform === 'google' && preg_match('/^(\d{3})(\d{3})(\d{4})$/', $id, $m)) return $m[1] . '-' . $m[2] . '-' . $m[3];
        return $id;
    }

    /** '5.000.000', '5,000,000 đ' -> 5000000 ; '1.500.000,5' / '5,000,000.75' -> bỏ phần thập phân ; cho phép số âm */
    public static function parse_money($v) {
        $v = trim((string) $v);
        $neg = (strpos($v, '-') === 0);
        // Kết thúc bằng dấu thập phân + 1–2 chữ số (sau đó chỉ còn chữ/khoảng trắng như ' đ') → bỏ phần lẻ
        $v = preg_replace('/(?<=\d)[.,]\d{1,2}(?=\D*$)/u', '', $v);
        $n = (int) preg_replace('/\D+/', '', $v);
        return $neg ? -$n : $n;
    }

    /* ---------- Khách hàng ---------- */

    public static function clients($only_active = false) {
        global $wpdb;
        $sql = "SELECT * FROM " . self::t('clients') . ($only_active ? " WHERE active = 1" : "") . " ORDER BY name ASC";
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
    }

    public static function client($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('clients') . " WHERE id = %d", $id), ARRAY_A);
    }

    public static function client_by_token($token) {
        global $wpdb;
        if (!preg_match('/^[A-Za-z0-9]{12,40}$/', (string) $token)) return null;
        // MySQL so sánh không phân biệt hoa/thường (collation *_ci) → so lại chính xác trong PHP (chạy được cả SQLite)
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('clients') . " WHERE token = %s AND active = 1", $token), ARRAY_A);
        if (!$row || !hash_equals((string) $row['token'], (string) $token)) return null;
        return $row;
    }

    public static function accounts($client_id = null) {
        global $wpdb;
        if ($client_id === null) {
            return $wpdb->get_results("SELECT * FROM " . self::t('accounts'), ARRAY_A) ?: array();
        }
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::t('accounts') . " WHERE client_id = %d ORDER BY platform, account_id", $client_id), ARRAY_A) ?: array();
    }

    /** Gán lại danh sách tài khoản cho khách. Trả về mảng lỗi (tài khoản đã thuộc khách khác). */
    public static function set_accounts($client_id, $platform, $ids) {
        global $wpdb;
        $errors = array();
        $wpdb->delete(self::t('accounts'), array('client_id' => $client_id, 'platform' => $platform));
        foreach ($ids as $id) {
            $id = self::norm_account($id);
            if ($id === '') continue;
            $owner = $wpdb->get_var($wpdb->prepare("SELECT client_id FROM " . self::t('accounts') . " WHERE platform = %s AND account_id = %s", $platform, $id));
            if ($owner && (int) $owner !== (int) $client_id) {
                $errors[] = sprintf('%s %s đã gán cho khách khác', $platform === 'meta' ? 'Facebook' : 'Google', $id);
                continue;
            }
            $wpdb->insert(self::t('accounts'), array('client_id' => $client_id, 'platform' => $platform, 'account_id' => $id));
        }
        return $errors;
    }

    /** Đặt danh sách TK riêng cho khách từ ô tick ["meta:123","google:456"]. Trả về lỗi nếu TK đã thuộc khách khác. */
    public static function set_owned_accounts($client_id, $keys) {
        global $wpdb;
        $t = self::t('accounts');
        $errors = array();
        $wpdb->delete($t, array('client_id' => $client_id));
        foreach ($keys as $k) {
            $parts = explode(':', (string) $k);
            if (count($parts) !== 2 || !in_array($parts[0], array('meta', 'google'), true)) continue;
            $acc = self::norm_account($parts[1]);
            $owner = $wpdb->get_var($wpdb->prepare("SELECT client_id FROM $t WHERE platform = %s AND account_id = %s", $parts[0], $acc));
            if ($owner && (int) $owner !== (int) $client_id) {
                $o = self::client((int) $owner);
                $errors[] = sprintf('TK %s %s đang là TK riêng của %s', $parts[0] === 'meta' ? 'Facebook' : 'Google', self::fmt_account($parts[0], $acc), $o ? $o['name'] : 'khách khác');
                continue;
            }
            $wpdb->insert($t, array('client_id' => $client_id, 'platform' => $parts[0], 'account_id' => $acc));
        }
        return $errors;
    }

    /* ---------- Chi tiêu ---------- */

    /**
     * Ghi chi tiêu cho 1 tài khoản trong khoảng ngày: xoá dữ liệu cũ của khoảng đó rồi ghi mới
     * (để chiến dịch bị điều chỉnh về 0 cũng được cập nhật đúng).
     */
    public static function replace_spend($platform, $account_id, $since, $until, $rows) {
        global $wpdb;
        $t = self::t('spend');
        $account_id = self::norm_account($account_id);
        $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE platform = %s AND account_id = %s AND day BETWEEN %s AND %s", $platform, $account_id, $since, $until));

        // Đăng ký chiến dịch (tên mới nhất theo ngày) và xác định khách
        $latest = array();
        foreach ($rows as $r) {
            if (empty($r['day']) || $r['day'] < $since || $r['day'] > $until) continue;
            $cid = substr((string) $r['campaign_id'], 0, 40);
            if (!isset($latest[$cid]) || $r['day'] >= $latest[$cid]['day']) $latest[$cid] = array('day' => $r['day'], 'name' => (string) $r['campaign_name']);
        }
        $owner = array();
        foreach ($latest as $cid => $info) {
            self::upsert_campaign($platform, $account_id, $cid, $info['name'], $info['day']);
            $owner[$cid] = self::resolve_campaign($platform, $account_id, $cid);
        }

        $n = 0;
        foreach ($rows as $r) {
            if (empty($r['day']) || $r['day'] < $since || $r['day'] > $until) continue;
            $cid = substr((string) $r['campaign_id'], 0, 40);
            $ok = $wpdb->replace($t, array(
                'platform'      => $platform,
                'account_id'    => $account_id,
                'day'           => $r['day'],
                'campaign_id'   => $cid,
                'campaign_name' => mb_substr((string) $r['campaign_name'], 0, 255),
                'spend'         => round((float) $r['spend']), // số nguyên VNĐ (khớp sổ cái & khoảng ngày)
                'impressions'   => (int) $r['impressions'],
                'clicks'        => (int) $r['clicks'],
                'msgs'          => max(0, (int) ($r['msgs'] ?? 0)),
                'leads'         => max(0, (int) ($r['leads'] ?? 0)),
                'calls'         => max(0, (int) ($r['calls'] ?? 0)),
                'conv'          => max(0, round((float) ($r['conv'] ?? 0), 2)),
                'client_id'     => (int) ($owner[$cid] ?? 0),
            ));
            if ($ok) $n++;
        }
        return $n;
    }

    /* ---------- Gán chiến dịch cho khách ---------- */

    public static function upsert_campaign($platform, $account_id, $campaign_id, $name, $day) {
        global $wpdb;
        $t = self::t('campaigns');
        $cur = $wpdb->get_row($wpdb->prepare("SELECT last_day FROM $t WHERE platform = %s AND account_id = %s AND campaign_id = %s", $platform, $account_id, $campaign_id), ARRAY_A);
        if (!$cur) {
            $wpdb->insert($t, array('platform' => $platform, 'account_id' => $account_id, 'campaign_id' => $campaign_id, 'name' => mb_substr((string) $name, 0, 255), 'last_day' => $day, 'client_id' => 0, 'how' => 'none'));
        } elseif ($day >= (string) $cur['last_day']) {
            $wpdb->update($t, array('name' => mb_substr((string) $name, 0, 255), 'last_day' => $day), array('platform' => $platform, 'account_id' => $account_id, 'campaign_id' => $campaign_id));
        }
    }

    /** Tách tên thành các cụm chữ/số, bỏ dấu, viết hoa: "[KiaQB] Lead – Sorento" -> KIAQB, LEAD, SORENTO */
    public static function tokens($text, $unique = true) {
        $text = strtoupper(remove_accents((string) $text));
        $parts = preg_split('/[^A-Z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        return $unique ? array_values(array_unique($parts)) : $parts; // $unique = false: giữ thứ tự + lặp (đối soát "NAP MÃ")
    }

    /**
     * Chuẩn hoá ô "Mã khách": tách theo dấu phẩy/chấm phẩy/khoảng trắng, bỏ dấu, viết hoa, bỏ ký tự không phải chữ/số.
     * VD "kiaqb, KIA-QB" -> ['KIAQB'] (KIA-QB thành KIAQB). Khi lưu, TNAR_Service::save_client từ chối mã có ký tự lạ
     * vì tên chiến dịch "KIA-QB | …" bị tách thành KIA, QB nên không khớp mã KIAQB.
     */
    public static function parse_codes($v) {
        $out = array();
        foreach (preg_split('/[,;\s]+/', (string) $v) as $c) {
            $c = strtoupper(remove_accents(trim($c)));
            $c = preg_replace('/[^A-Z0-9]/', '', $c);
            if (strlen($c) >= 2) $out[] = $c;
        }
        return array_values(array_unique($out));
    }

    private static $ctx = null;

    /** Bộ nhớ tạm: mã của từng khách + chủ TK riêng */
    private static function ctx($reset = false) {
        global $wpdb;
        if (self::$ctx !== null && !$reset) return self::$ctx;
        // Khách tạm tắt: bỏ qua mã + TK riêng → chiến dịch thành "chưa gán" (hiện cảnh báo) thay vì biến mất. Gán tay vẫn giữ.
        $codes = array(); $active = array();
        foreach ($wpdb->get_results("SELECT id, codes, active FROM " . self::t('clients'), ARRAY_A) ?: array() as $c) {
            if (!(int) $c['active']) continue;
            $active[(int) $c['id']] = true;
            foreach (self::parse_codes($c['codes']) as $code) $codes[$code][] = (int) $c['id'];
        }
        $acc = array();
        foreach (self::accounts() as $a) {
            if (isset($active[(int) $a['client_id']])) $acc[$a['platform'] . ':' . $a['account_id']] = (int) $a['client_id'];
        }
        return self::$ctx = array('codes' => $codes, 'acc' => $acc);
    }

    /** Bối cảnh gán (mã khách, TK riêng) – dùng ngoài lớp (1.5.2: dọn gán tay trùng) */
    public static function ctx_public() { return self::ctx(true); }

    /** Quy tắc: gán tay > mã trong tên chiến dịch > TK riêng của khách. Trả về [client_id, how] */
    public static function decide($manual, $name, $platform, $account_id, $ctx) {
        if ($manual !== null && $manual !== '') {
            $m = (int) $manual;
            return $m < 0 ? array(-1, 'ignore') : array($m, 'manual');
        }
        $hits = array();
        foreach (self::tokens($name) as $tok) {
            if (isset($ctx['codes'][$tok])) foreach ($ctx['codes'][$tok] as $cid) $hits[$cid] = true;
        }
        if (count($hits) === 1) return array((int) key($hits), 'code');
        if (count($hits) > 1) return array(0, 'conflict');
        $k = $platform . ':' . $account_id;
        if (!empty($ctx['acc'][$k])) return array($ctx['acc'][$k], 'account');
        return array(0, 'none');
    }

    /** Tính lại khách cho 1 chiến dịch, cập nhật cả dữ liệu chi tiêu. Trả về client_id */
    public static function resolve_campaign($platform, $account_id, $campaign_id) {
        global $wpdb;
        $t = self::t('campaigns');
        $c = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE platform = %s AND account_id = %s AND campaign_id = %s", $platform, $account_id, $campaign_id), ARRAY_A);
        if (!$c) return 0;
        list($cid, $how) = self::decide($c['manual_client'], $c['name'], $platform, $account_id, self::ctx());
        if ((int) $c['client_id'] !== $cid || $c['how'] !== $how) {
            $wpdb->update($t, array('client_id' => $cid, 'how' => $how), array('platform' => $platform, 'account_id' => $account_id, 'campaign_id' => $campaign_id));
        }
        $wpdb->query($wpdb->prepare("UPDATE " . self::t('spend') . " SET client_id = %d WHERE platform = %s AND account_id = %s AND campaign_id = %s AND client_id <> %d", $cid, $platform, $account_id, $campaign_id, $cid));
        return $cid;
    }

    /** Tính lại toàn bộ (sau khi đổi mã khách, TK riêng, gán tay) */
    public static function recompute_all() {
        global $wpdb;
        self::ctx(true);
        $rows = $wpdb->get_results("SELECT platform, account_id, campaign_id FROM " . self::t('campaigns'), ARRAY_A) ?: array();
        foreach ($rows as $r) self::resolve_campaign($r['platform'], $r['account_id'], $r['campaign_id']);
        return count($rows);
    }

    /** Danh sách chiến dịch kèm chi phí trong khoảng ngày */
    public static function campaign_list($from, $to, $only_unassigned = false) {
        global $wpdb;
        $c = self::t('campaigns'); $sp = self::t('spend'); $se = self::t('seen'); $cl = self::t('clients');
        $sql = $wpdb->prepare("SELECT c.*, se.name AS account_name, cl.name AS client_name,
                COALESCE((SELECT SUM(s.spend) FROM $sp s WHERE s.platform = c.platform AND s.account_id = c.account_id AND s.campaign_id = c.campaign_id AND s.day BETWEEN %s AND %s), 0) AS spend
            FROM $c c
            LEFT JOIN $se se ON se.platform = c.platform AND se.account_id = c.account_id
            LEFT JOIN $cl cl ON cl.id = c.client_id", $from, $to);
        $rows = $wpdb->get_results($sql, ARRAY_A) ?: array();
        if ($only_unassigned) $rows = array_values(array_filter($rows, function ($r) { return (int) $r['client_id'] === 0; }));
        usort($rows, function ($a, $b) {
            $ua = (int) $a['client_id'] === 0 ? 0 : 1; $ub = (int) $b['client_id'] === 0 ? 0 : 1;
            if ($ua !== $ub) return $ua - $ub;                      // chưa gán lên đầu
            if ((float) $a['spend'] != (float) $b['spend']) return (float) $b['spend'] <=> (float) $a['spend'];
            return strcmp((string) $b['last_day'], (string) $a['last_day']);
        });
        return $rows;
    }

    /** Chi phí chưa gán khách trong khoảng ngày: [số chiến dịch, tổng tiền] */
    public static function unassigned($from, $to) {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare("SELECT COUNT(DISTINCT CONCAT(platform, ':', account_id, ':', campaign_id)) AS n, COALESCE(SUM(spend),0) AS amt FROM " . self::t('spend') . " WHERE client_id = 0 AND day BETWEEN %s AND %s AND spend > 0", $from, $to), ARRAY_A);
        return array((int) ($r['n'] ?? 0), (float) ($r['amt'] ?? 0));
    }

    public static function touch_seen($platform, $account_id, $name = null, $currency = null, $error = null, $synced = true) {
        global $wpdb;
        $t = self::t('seen');
        $account_id = self::norm_account($account_id);
        $exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE platform = %s AND account_id = %s", $platform, $account_id), ARRAY_A);
        $data = array(
            'platform'   => $platform,
            'account_id' => $account_id,
            'name'       => $name !== null ? mb_substr($name, 0, 191) : ($exists['name'] ?? null),
            'currency'   => $currency !== null ? $currency : ($exists['currency'] ?? null),
            'last_sync'  => ($error || !$synced) ? ($exists['last_sync'] ?? null) : current_time('mysql'),
            'last_error' => $synced ? $error : ($exists['last_error'] ?? null),
        );
        $wpdb->replace($t, $data);
    }

    public static function seen_all() {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM " . self::t('seen') . " ORDER BY platform, name", ARRAY_A) ?: array();
        $map = array();
        foreach ($rows as $r) $map[$r['platform'] . ':' . $r['account_id']] = $r;
        return $map;
    }

    public static function spend_by_month($client_id, $since = '1970-01-01') {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT DATE_FORMAT(s.day, '%%Y-%%m') AS mo, SUM(s.spend) AS spend FROM " . self::t('spend') . " s WHERE s.client_id = %d AND s.day >= %s GROUP BY mo", $client_id, $since), ARRAY_A) ?: array();
        $out = array();
        foreach ($rows as $r) $out[$r['mo']] = (float) $r['spend'];
        return $out;
    }

    /** Chi tiêu theo tháng nhưng chỉ tính các ngày nằm trong khoảng */
    public static function spend_by_month_between($client_id, $from, $to) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT DATE_FORMAT(s.day, '%%Y-%%m') AS mo, SUM(s.spend) AS spend FROM " . self::t('spend') . " s WHERE s.client_id = %d AND s.day BETWEEN %s AND %s GROUP BY mo", $client_id, $from, $to), ARRAY_A) ?: array();
        $out = array();
        foreach ($rows as $r) $out[$r['mo']] = (float) $r['spend'];
        return $out;
    }

    public static function paid_between($client_id, $from, $to) {
        global $wpdb;
        return (float) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM " . self::t('payments') . " WHERE client_id = %d AND pay_date BETWEEN %s AND %s", $client_id, $from, $to));
    }

    /**
     * Tiền của khách trong khoảng ngày + chi phí từng nền tảng.
     * 1.4.1: tháng đã chốt → số đã chốt được chia theo khoảng sao cho Σ các khoảng liền nhau = sổ cái (không cộng điều chỉnh 2 lần):
     * - Khoảng chứa ngày tính tiền đầu tiên của tháng chốt (ngày 01, hoặc ngày bắt đầu tính nếu là tháng bắt đầu) nhận
     *   số đã chốt (chi phí FB/Google, phí, VAT, phải thu gồm điều chỉnh đã hấp thụ) TRỪ phần sau khoảng (tính lại bằng tham số lúc chốt).
     *   Khoảng trọn tháng → đúng số đã chốt.
     * - Khoảng chỉ gồm phần giữa/cuối tháng chốt → tính lại bằng tham số phí/VAT lúc chốt.
     * - Tiền chuyển: số hiện tại trong khoảng; phần chênh (số chốt − số hiện tại của cả tháng) ghi vào ngày 01 của tháng chốt.
     * Điều chỉnh của tháng chưa chốt (dòng "Điều chỉnh tháng X") ghi vào ngày 01 của tháng đó: khoảng chứa ngày 01 thì cộng vào phải thu.
     * 1.5.2:
     * - Phí % tách từ tiền nạp theo NGÀY NẠP (fee_from_deposit: nạp × r/(100+r)), luỹ kế trong tháng: f(nạp_luỹ_kế_tới_to) − f(nạp_luỹ_kế_trước_from)
     *   (r theo bậc của tổng khoản dương cả tháng). Tháng chốt (quy tắc mới): khoảng chứa ngày 01 nhận phí đã chốt − phần sau khoảng.
     * - Tháng chốt trước 1.5.2: giữ cách cũ (phí % trên chi phí, nằm trong phần chi phí).
     * Trả về thêm: adj (tổng điều chỉnh), adjust [[month, amount]], closed [tháng chốt nằm trọn trong khoảng].
     */
    public static function range_summary($client, $from, $to, $closings = null) {
        $s = tnar_settings();
        if ($closings === null) $closings = self::closings($client['id']);
        $cid = (int) $client['id'];
        $sd = TNAR_Calc::start_date($client);
        $sf = max($from, $sd);
        $today = current_time('Y-m-d');
        $out = array('spend' => 0, 'fee' => 0, 'vat' => 0, 'total' => 0, 'rates' => array(), 'adj' => 0, 'adjust' => array(), 'closed' => array());
        $fb = 0; $gg = 0; $live_spend = 0; $live_fb = 0.0; $live_gg = 0.0;
        $pf = max($from, $client['start_month'] . '-01');
        $paid = $pf <= $to ? (int) round(self::paid_between($cid, $pf, $to)) : 0;
        // Tiền chuyển của tháng đã chốt: số chốt thay số hiện tại (khoản ghi thêm sau khi chốt nằm ở dòng điều chỉnh) – ghi vào ngày 01
        foreach ($closings as $mo => $k) {
            $m1 = $mo . '-01';
            if ($mo < $client['start_month'] || $m1 < $from || $m1 > $to) continue;
            $paid += (int) $k['paid'] - (int) round(self::paid_between($cid, $m1, date('Y-m-t', strtotime($m1))));
        }
        $pm = self::pay_months($cid, $today);
        $is_pct = function ($c) { return ($c['fee_type'] ?? 'percent') !== 'fixed'; };
        // phần phí % (trên tiền nạp) tách khỏi range_charge: cho range_charge mức 0%
        $nofee = function ($c) use ($is_pct) { if ($is_pct($c)) { $c['fee_percent'] = 0; } return $c; };

        // ---- 1.5.2: phí % trên tiền nạp, theo tháng (kể cả phần trước ngày bắt đầu trong tháng bắt đầu) ----
        if ($pf <= $to) {
            foreach (TNAR_Calc::months_between(substr($pf, 0, 7), substr($to, 0, 7)) as $mo) {
                $m1 = $mo . '-01'; $mt = date('Y-m-t', strtotime($m1));
                $a = max($from, $m1); $b = min($to, $mt);
                $k = $closings[$mo] ?? null;
                $first = ($k && $a === $m1); // khoảng chứa ngày 01 của tháng chốt
                // phí % trên tiền nạp
                list($cl, $ss) = $k ? TNAR_Calc::closing_params($k, $client, $s) : array($client, $s);
                if (!$is_pct($cl) || ($k && TNAR_Calc::closing_rule($k) < 2)) continue;
                $rate = TNAR_Calc::fee_rate((int) ($pm[$mo] ?? 0), $cl, $ss);
                $cum_b = (int) round(self::paid_between($cid, $m1, $b));
                if ($first) {
                    $net_full = (int) round(self::paid_between($cid, $m1, $mt));
                    $f = (int) $k['fee'] - (TNAR_Calc::fee_from_deposit($net_full, $rate) - TNAR_Calc::fee_from_deposit($cum_b, $rate));
                } else {
                    $cum_a = $a > $m1 ? (int) round(self::paid_between($cid, $m1, date('Y-m-d', strtotime($a . ' -1 day')))) : 0;
                    $f = TNAR_Calc::fee_from_deposit($cum_b, $rate) - TNAR_Calc::fee_from_deposit($cum_a, $rate);
                }
                $out['fee'] += $f; $out['total'] += $f;
                if (!empty($pm[$mo]) || $f !== 0) $out['rates'][] = $rate;
            }
        }

        if ($sf <= $to) {
            $range = self::spend_by_month_between($cid, $sf, $to);
            $full  = self::spend_by_month($cid, $sd);
            $adj_months = array();
            // 1.5.2: tháng nào tính phí cố định (theo đợt CK) – cùng kế hoạch với sổ cái
            $fee_on = TNAR_Calc::fee_on_map(TNAR_Calc::fixed_plan($client, $full, $pm, substr($to, 0, 7), $closings));
            foreach (TNAR_Calc::months_between(substr($sf, 0, 7), substr($to, 0, 7)) as $mo) {
                if ($mo < $client['start_month']) continue;
                $m1 = $mo . '-01'; $mt = date('Y-m-t', strtotime($m1));
                $mfirst = max($m1, $sd);
                $seg_from = max($sf, $mfirst); $seg_to = min($to, $mt);
                if (isset($closings[$mo]) && $seg_from <= $mfirst) {
                    $k = $closings[$mo];
                    list($cl, $ss, $absorbed) = TNAR_Calc::closing_params($k, $client, $s);
                    $rule2 = TNAR_Calc::closing_rule($k) >= 2;
                    if ($rule2) $cl = $nofee($cl);
                    $kfee = ($rule2 && $is_pct($cl)) ? (int) $k['fee'] : 0; // phí % (tiền nạp) đã tính ở phần trên
                    $kf = (int) $k['spend_fb']; $kg = (int) $k['spend_gg'];
                    $c = array('spend' => $kf + $kg, 'fee' => (int) $k['fee'] - $kfee, 'vat' => (int) $k['vat'], 'total' => (int) $k['total'] - $kfee);
                    if ($seg_to < $mt) {
                        // phần sau khoảng (tính lại bằng tham số lúc chốt) không thuộc khoảng này
                        $a_from = date('Y-m-d', strtotime($seg_to . ' +1 day'));
                        $after = TNAR_Calc::range_charge($cl, array($mo => self::spend_between($cid, $a_from, $mt)), $full, $ss, array($mo => self::spend_between($cid, $mfirst, $seg_to)), $fee_on);
                        if (($cl['fee_type'] ?? 'percent') === 'fixed') {
                            // phí cố định: tính trọn cho mỗi khoảng có chi tiêu (như tháng chưa chốt)
                            $after['total'] -= $after['fee']; $after['fee'] = 0;
                            if ($c['spend'] - $after['spend'] <= 0) { $c['total'] -= $c['fee']; $c['fee'] = 0; }
                        }
                        list($af, $ag) = self::platform_split($cid, $a_from, $mt, $after['spend']);
                        $kf -= $af; $kg -= $ag;
                        foreach (array('spend', 'fee', 'vat', 'total') as $x) $c[$x] -= $after[$x];
                    } else {
                        $out['closed'][] = $mo;
                    }
                    foreach (array('spend', 'fee', 'vat', 'total') as $x) $out[$x] += $c[$x];
                    $fb += $kf; $gg += $kg;
                    if ($is_pct($cl) && !$rule2) $out['rates'][] = (float) $k['fee_rate'];
                    foreach ($absorbed as $src => $a) if ((int) $a) { $out['adj'] += (int) $a; $out['adjust'][] = array('month' => (string) $src, 'amount' => (int) $a); }
                    continue;
                }
                $before = array();
                if ($mfirst < $seg_from) $before[$mo] = self::spend_between($cid, $mfirst, date('Y-m-d', strtotime($seg_from . ' -1 day')));
                if (isset($closings[$mo])) {
                    list($cl, $ss) = TNAR_Calc::closing_params($closings[$mo], $client, $s);
                    $legacy = TNAR_Calc::closing_rule($closings[$mo]) < 2;
                } else {
                    $cl = $client; $ss = $s; $legacy = false;
                }
                $c = TNAR_Calc::range_charge($legacy ? $cl : $nofee($cl), array($mo => $range[$mo] ?? 0), $full, $ss, $before, $fee_on);
                $out['spend'] += $c['spend']; $out['fee'] += $c['fee']; $out['vat'] += $c['vat']; $out['total'] += $c['total'];
                if ($legacy) $out['rates'] = array_merge($out['rates'], $c['rates']);
                $live_spend += $c['spend'];
                foreach (self::daily($cid, $seg_from, $seg_to) as $r) { if ($r['platform'] === 'meta') $live_fb += $r['spend']; else $live_gg += $r['spend']; }
                if (!isset($closings[$mo]) && $mo > $client['start_month'] && $m1 >= $sf && $m1 <= $to) $adj_months[] = $mo;
            }
            if ($adj_months && $closings) {
                $L = self::ledger($client, substr($to, 0, 7), $closings);
                foreach ($adj_months as $mo) {
                    if (empty($L[$mo]['adj'])) continue;
                    $out['adj'] += $L[$mo]['adj']; $out['total'] += $L[$mo]['adj'];
                    $out['adjust'] = array_merge($out['adjust'], $L[$mo]['adjust']);
                }
            }
        }
        $out['rates'] = array_values(array_unique($out['rates']));
        $out['paid'] = $paid;
        // Làm tròn từng nền tảng, phần lệch làm tròn dồn vào nền tảng lớn hơn để FB + Google = tổng chi phí (chỉ phần tính trực tiếp)
        $lf = (int) round($live_fb); $lg = (int) round($live_gg);
        $diff = $live_spend - ($lf + $lg);
        if ($diff !== 0) { if ($lf >= $lg) $lf += $diff; else $lg += $diff; }
        $out['fb'] = $fb + $lf; $out['gg'] = $gg + $lg;
        return $out;
    }

    /** Chi phí FB/Google trong khoảng ngày, làm tròn sao cho FB + Google = $spend (phần lệch dồn vào nền tảng lớn hơn) */
    public static function platform_split($client_id, $from, $to, $spend) {
        $fb = 0.0; $gg = 0.0;
        if ($from <= $to) foreach (self::daily($client_id, $from, $to) as $r) { if ($r['platform'] === 'meta') $fb += $r['spend']; else $gg += $r['spend']; }
        $fb = (int) round($fb); $gg = (int) round($gg);
        $diff = (int) $spend - ($fb + $gg);
        if ($diff !== 0) { if ($fb >= $gg) $fb += $diff; else $gg += $diff; }
        return array($fb, $gg);
    }

    /** Chi phí FB/Google của 1 tháng (từ ngày bắt đầu tính), làm tròn sao cho FB + Google = $spend */
    public static function month_platforms($client, $mo, $spend) {
        return self::platform_split($client['id'], max($mo . '-01', TNAR_Calc::start_date($client)), date('Y-m-t', strtotime($mo . '-01')), $spend);
    }

    /* ---------- Chốt sổ (1.4.1) ---------- */

    /** Các tháng đã chốt của khách: ['YYYY-MM' => dòng, params đã giải mã] */
    public static function closings($client_id) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::t('closings') . " WHERE client_id = %d ORDER BY month", $client_id), ARRAY_A) ?: array();
        $out = array();
        foreach ($rows as $r) {
            $p = json_decode((string) $r['params'], true);
            $r['params'] = is_array($p) ? $p : array();
            $out[$r['month']] = $r;
        }
        return $out;
    }

    /** Tháng đã chốt gần nhất của khách ('' = chưa chốt) */
    public static function last_closed($client_id) {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare("SELECT MAX(month) FROM " . self::t('closings') . " WHERE client_id = %d", $client_id));
    }

    /* ---------- Nhật ký tiền (1.4.1) ---------- */

    public static function money_log($limit = 50) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::t('money_log') . " ORDER BY id DESC LIMIT %d", $limit), ARRAY_A) ?: array();
    }

    /** Chi tiêu theo ngày + nền tảng trong khoảng ngày */
    public static function daily($client_id, $from, $to) {
        global $wpdb;
        $sql = $wpdb->prepare("SELECT s.day, s.platform, SUM(s.spend) AS spend FROM " . self::t('spend') . " s WHERE s.client_id = %d AND s.day BETWEEN %s AND %s GROUP BY s.day, s.platform ORDER BY s.day", $client_id, $from, $to);
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
    }

    public static function campaigns($client_id, $from, $to) {
        global $wpdb;
        $sql = $wpdb->prepare("SELECT s.platform, s.account_id, s.campaign_id, MAX(s.campaign_name) AS campaign_name, SUM(s.spend) AS spend, SUM(s.impressions) AS impressions, SUM(s.clicks) AS clicks, SUM(s.msgs) AS msgs, SUM(s.leads) AS leads, SUM(s.calls) AS calls, SUM(s.conv) AS conv FROM " . self::t('spend') . " s WHERE s.client_id = %d AND s.day BETWEEN %s AND %s GROUP BY s.platform, s.account_id, s.campaign_id HAVING SUM(s.spend) > 0 OR SUM(s.impressions) > 0 ORDER BY SUM(s.spend) DESC", $client_id, $from, $to);
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
    }

    /** Kết quả quảng cáo (tin nhắn, lead, cuộc gọi, chuyển đổi Google) trong khoảng ngày */
    public static function results($client_id, $from, $to) {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(msgs),0) AS msgs, COALESCE(SUM(leads),0) AS leads, COALESCE(SUM(CASE WHEN platform = 'google' THEN 0 ELSE calls END),0) AS calls, COALESCE(SUM(CASE WHEN platform = 'google' THEN calls ELSE 0 END),0) AS gcalls, COALESCE(SUM(conv),0) AS conv FROM " . self::t('spend') . " WHERE client_id = %d AND day BETWEEN %s AND %s", $client_id, $from, $to), ARRAY_A) ?: array();
        $out = array('msgs' => (int) ($r['msgs'] ?? 0), 'leads' => (int) ($r['leads'] ?? 0), 'calls' => (int) ($r['calls'] ?? 0), 'gcalls' => (int) ($r['gcalls'] ?? 0), 'conv' => (float) ($r['conv'] ?? 0));
        $out['total'] = self::result_total($out);
        return $out;
    }

    /**
     * Tổng kết quả = tin nhắn + lead + cuộc gọi Facebook + chuyển đổi Google.
     * Cuộc gọi Google KHÔNG cộng (thường đã nằm trong chuyển đổi) — chỉ hiện riêng để tham khảo.
     */
    public static function result_total($r) {
        $calls = (isset($r['platform']) && $r['platform'] === 'google') ? 0 : (int) ($r['calls'] ?? 0);
        return (int) ($r['msgs'] ?? 0) + (int) ($r['leads'] ?? 0) + $calls + (float) ($r['conv'] ?? 0);
    }

    /**
     * Thời điểm đồng bộ thật gần nhất (giờ WP, 'Y-m-d H:i:s') của số liệu khách: mỗi nền tảng khách có chi tiêu 30 ngày qua
     * lấy lần đồng bộ mới nhất của các TK đó; nhiều nền tảng thì lấy mốc CŨ hơn (số liệu chắc chắn mới tới lúc đó). null = chưa có.
     */
    public static function data_time($client_id) {
        global $wpdb;
        $since = date('Y-m-d', strtotime(current_time('Y-m-d') . ' -30 day'));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT se.platform, MAX(se.last_sync) AS t FROM " . self::t('seen') . " se JOIN (SELECT DISTINCT platform, account_id FROM " . self::t('spend') . " WHERE client_id = %d AND day >= %s AND spend > 0) x ON x.platform = se.platform AND x.account_id = se.account_id GROUP BY se.platform", $client_id, $since), ARRAY_A) ?: array();
        $min = null;
        foreach ($rows as $r) {
            if (empty($r['t'])) continue;
            if ($min === null || $r['t'] < $min) $min = $r['t'];
        }
        return $min;
    }

    public static function spend_between($client_id, $from, $to) {
        global $wpdb;
        $sql = $wpdb->prepare("SELECT COALESCE(SUM(s.spend),0) FROM " . self::t('spend') . " s WHERE s.client_id = %d AND s.day BETWEEN %s AND %s", $client_id, $from, $to);
        return (float) $wpdb->get_var($sql);
    }

    /* ---------- Tiền khách chuyển ---------- */

    /** Tiền chuyển theo tháng; $upto (YYYY-MM-DD): chỉ tính khoản có ngày <= $upto */
    public static function paid_by_month($client_id, $upto = '9999-12-31') {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT DATE_FORMAT(pay_date, '%%Y-%%m') AS mo, SUM(amount) AS amt FROM " . self::t('payments') . " WHERE client_id = %d AND pay_date <= %s GROUP BY mo", $client_id, $upto), ARRAY_A) ?: array();
        $out = array();
        foreach ($rows as $r) $out[$r['mo']] = (float) $r['amt'];
        return $out;
    }

    /**
     * 1.5.2: tổng các khoản tiền DƯƠNG theo tháng (đợt chuyển khoản cho phí cố định; bậc phí % theo tiền nạp);
     * khoản âm (hoàn tiền) không tính. $upto (YYYY-MM-DD): chỉ khoản có ngày <= $upto (giống paid_by_month).
     * @return ['YYYY-MM' => tổng khoản dương] (chỉ tháng có khoản dương)
     */
    public static function pay_months($client_id, $upto = '9999-12-31') {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT DATE_FORMAT(pay_date, '%%Y-%%m') AS mo, SUM(amount) AS amt FROM " . self::t('payments') . " WHERE client_id = %d AND amount > 0 AND pay_date <= %s GROUP BY mo", $client_id, $upto), ARRAY_A) ?: array();
        $out = array();
        foreach ($rows as $r) $out[(string) $r['mo']] = (int) round((float) $r['amt']);
        return $out;
    }

    /** 1.5.2: sổ cái của khách tới tháng $upto theo số hiện tại (tiền tới hôm nay, chốt sổ, đợt CK cho phí cố định) */
    public static function ledger($client, $upto, $closings = null) {
        $today = current_time('Y-m-d');
        $cid = (int) $client['id'];
        $s = tnar_settings();
        if ($closings === null) $closings = self::closings($cid);
        return TNAR_Calc::ledger($client, self::spend_by_month($cid, TNAR_Calc::start_date($client)), self::paid_by_month($cid, $today), $s, $upto, $closings, self::pay_months($cid, $today));
    }

    /* ---------- Giao dịch ngân hàng (SePay) ---------- */

    public static function bank_tx($status, $limit = 100) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM " . self::t('bank_tx') . " WHERE status = %s ORDER BY tx_time DESC, id DESC LIMIT %d", $status, $limit), ARRAY_A) ?: array();
    }

    public static function bank_tx_count($status) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::t('bank_tx') . " WHERE status = %s", $status));
    }

    /**
     * Khoản tiền có thể trùng (cùng ngày, cùng số tiền), bất kỳ nguồn: nhập tay, SePay, sao kê.
     * $client_id > 0: chỉ xét khách đó; 0: mọi khách. Kèm giao dịch SePay đang chờ duyệt cùng ngày + số tiền (chưa thành khoản tiền
     * nhưng duyệt sau sẽ thành trùng). $exclude_tx: bỏ qua chính giao dịch đang xét.
     * @return array ['payments' => [[id, client_id, client_name, note], ...], 'pending' => số giao dịch chờ duyệt]
     */
    public static function similar_money($client_id, $date, $amount, $exclude_tx = 0) {
        global $wpdb;
        $p = self::t('payments'); $c = self::t('clients'); $b = self::t('bank_tx');
        $sql = "SELECT p.id, p.client_id, c.name AS client_name, p.note FROM $p p LEFT JOIN $c c ON c.id = p.client_id WHERE p.pay_date = %s AND p.amount = %d";
        $args = array($date, (int) $amount);
        if ((int) $client_id > 0) { $sql .= " AND p.client_id = %d"; $args[] = (int) $client_id; }
        if ((int) $exclude_tx > 0) { $sql .= " AND p.id NOT IN (SELECT payment_id FROM $b WHERE id = %d)"; $args[] = (int) $exclude_tx; }
        $pays = $wpdb->get_results($wpdb->prepare($sql . " ORDER BY p.id LIMIT 5", $args), ARRAY_A) ?: array();
        $pend = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $b WHERE status = 'pending' AND amount = %d AND tx_time >= %s AND tx_time <= %s AND id <> %d", (int) $amount, $date . ' 00:00:00', $date . ' 23:59:59', (int) $exclude_tx));
        return array('payments' => $pays, 'pending' => $pend);
    }

    /** Bảng mã → khách để đối soát nội dung CK: mã trong ô "Mã khách" của mọi khách + KH{id} */
    public static function pay_codes() {
        $map = array();
        foreach (self::clients() as $c) {
            $id = (int) $c['id'];
            foreach (self::parse_codes($c['codes']) as $code) $map[$code][] = $id;
            $map['KH' . $id][] = $id;
        }
        foreach ($map as $k => $v) $map[$k] = array_values(array_unique($v));
        return $map;
    }

    /** Mã dùng trong nội dung CK của khách: mã đầu tiên, chưa có mã thì KH{id} */
    public static function pay_code($client) {
        $codes = self::parse_codes($client['codes'] ?? '');
        return $codes ? $codes[0] : 'KH' . (int) $client['id'];
    }

    public static function payments($client_id = null, $from = null, $to = null, $limit = 200, $offset = 0) {
        global $wpdb;
        $t = self::t('payments');
        $c = self::t('clients');
        $where = array('1=1');
        if ($client_id) $where[] = $wpdb->prepare('p.client_id = %d', $client_id);
        if ($from && $to) $where[] = $wpdb->prepare('p.pay_date BETWEEN %s AND %s', $from, $to);
        $sql = "SELECT p.*, c.name AS client_name, c.codes AS client_codes FROM $t p LEFT JOIN $c c ON c.id = p.client_id WHERE " . implode(' AND ', $where) . " ORDER BY p.pay_date DESC, p.id DESC LIMIT " . (int) $limit . " OFFSET " . max(0, (int) $offset);
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
    }

    /** Số khoản + tổng tiền theo bộ lọc */
    public static function payments_total($client_id = null, $from = null, $to = null) {
        global $wpdb;
        $where = array('1=1');
        if ($client_id) $where[] = $wpdb->prepare('client_id = %d', $client_id);
        if ($from && $to) $where[] = $wpdb->prepare('pay_date BETWEEN %s AND %s', $from, $to);
        $r = $wpdb->get_row("SELECT COUNT(*) AS n, COALESCE(SUM(amount),0) AS amt FROM " . self::t('payments') . " WHERE " . implode(' AND ', $where), ARRAY_A);
        return array((int) ($r['n'] ?? 0), (int) ($r['amt'] ?? 0));
    }

    /** Tháng sớm nhất có khoản tiền ('' nếu chưa có) */
    public static function first_payment_month() {
        global $wpdb;
        $d = (string) $wpdb->get_var("SELECT MIN(pay_date) FROM " . self::t('payments'));
        return $d ? substr($d, 0, 7) : '';
    }

    public static function payment($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('payments') . " WHERE id = %d", $id), ARRAY_A);
    }

    /* ---------- Tổng hợp cho 1 khách ---------- */

    /** Sổ cái tới tháng hiện tại + số ngày còn chạy được */
    public static function summary($client) {
        $s = tnar_settings();
        $now_mo = current_time('Y-m');
        $upto = $client['start_month'] > $now_mo ? $client['start_month'] : $now_mo;
        $sd = TNAR_Calc::start_date($client);
        $today = current_time('Y-m-d');
        // Số dư tới hôm nay: không cộng khoản tiền đề ngày tương lai
        $ledger = self::ledger($client, $upto);
        $cur = $ledger[$now_mo] ?? end($ledger);

        // Trung bình chi tiêu 7 ngày gần nhất (không tính hôm nay vì số hôm nay chưa đủ ngày)
        $to    = date('Y-m-d', strtotime($today . ' -1 day'));
        $from  = date('Y-m-d', strtotime($today . ' -7 day'));
        $from  = max($from, $sd);
        $days  = max(1, (int) round((strtotime($to) - strtotime($from)) / 86400) + 1);
        $avg   = $from <= $to ? self::spend_between($client['id'], $from, $to) / min(7, $days) : 0;
        if ($avg <= 0) {
            // khách mới chạy hôm nay: dùng số của hôm nay (chỉ khi hôm nay đã tới ngày bắt đầu tính)
            $avg = $today >= $sd ? self::spend_between($client['id'], $today, $today) : 0;
        }
        $rate = $cur ? (float) $cur['fee_rate'] : 0.0;
        $burn = TNAR_Calc::daily_burn($avg, $client, $rate, $s);
        $balance = $cur ? $cur['closing'] : (int) $client['opening_balance'];

        return array(
            'ledger'    => $ledger,
            'current'   => $cur,
            'month'     => $now_mo,
            'balance'   => $balance,
            'avg_spend' => $avg,
            'burn'      => $burn,
            'days_left' => TNAR_Calc::days_left($balance, $burn),
        );
    }
}
