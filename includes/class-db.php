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
            emails text NULL,
            fee_type varchar(10) NOT NULL DEFAULT 'percent',
            fee_percent decimal(5,2) NULL,
            fee_fixed bigint(20) NOT NULL DEFAULT 0,
            opening_balance bigint(20) NOT NULL DEFAULT 0,
            start_month char(7) NOT NULL,
            alert_days decimal(5,1) NOT NULL DEFAULT 3.0,
            alert_client tinyint(1) NOT NULL DEFAULT 1,
            token varchar(40) NOT NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            last_alert date NULL,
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
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_row (platform,account_id,day,campaign_id),
            KEY acc_day (platform,account_id,day)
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

        update_option('tnar_db_version', TNAR_VERSION);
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

    /** '5.000.000', '5,000,000 đ' -> 5000000 ; cho phép số âm */
    public static function parse_money($v) {
        $v = trim((string) $v);
        $neg = (strpos($v, '-') === 0);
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
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('clients') . " WHERE token = %s AND active = 1", $token), ARRAY_A);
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
        $n = 0;
        foreach ($rows as $r) {
            if (empty($r['day']) || $r['day'] < $since || $r['day'] > $until) continue;
            $ok = $wpdb->replace($t, array(
                'platform'      => $platform,
                'account_id'    => $account_id,
                'day'           => $r['day'],
                'campaign_id'   => substr((string) $r['campaign_id'], 0, 40),
                'campaign_name' => mb_substr((string) $r['campaign_name'], 0, 255),
                'spend'         => round((float) $r['spend'], 2),
                'impressions'   => (int) $r['impressions'],
                'clicks'        => (int) $r['clicks'],
            ));
            if ($ok) $n++;
        }
        return $n;
    }

    public static function touch_seen($platform, $account_id, $name = null, $currency = null, $error = null) {
        global $wpdb;
        $t = self::t('seen');
        $account_id = self::norm_account($account_id);
        $exists = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE platform = %s AND account_id = %s", $platform, $account_id), ARRAY_A);
        $data = array(
            'platform'   => $platform,
            'account_id' => $account_id,
            'name'       => $name !== null ? mb_substr($name, 0, 191) : ($exists['name'] ?? null),
            'currency'   => $currency !== null ? $currency : ($exists['currency'] ?? null),
            'last_sync'  => $error ? ($exists['last_sync'] ?? null) : current_time('mysql'),
            'last_error' => $error,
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

    /** Điều kiện SQL lọc theo các tài khoản của khách */
    private static function acc_where($client_id) {
        global $wpdb;
        $accs = self::accounts($client_id);
        if (!$accs) return '1=0';
        $parts = array();
        foreach ($accs as $a) {
            $parts[] = $wpdb->prepare('(s.platform = %s AND s.account_id = %s)', $a['platform'], $a['account_id']);
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    public static function spend_by_month($client_id) {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT DATE_FORMAT(s.day, '%Y-%m') AS mo, SUM(s.spend) AS spend FROM " . self::t('spend') . " s WHERE " . self::acc_where($client_id) . " GROUP BY mo", ARRAY_A) ?: array();
        $out = array();
        foreach ($rows as $r) $out[$r['mo']] = (float) $r['spend'];
        return $out;
    }

    /** Chi tiêu theo ngày + nền tảng trong khoảng ngày */
    public static function daily($client_id, $from, $to) {
        global $wpdb;
        $sql = $wpdb->prepare("SELECT s.day, s.platform, SUM(s.spend) AS spend FROM " . self::t('spend') . " s WHERE " . self::acc_where($client_id) . " AND s.day BETWEEN %s AND %s GROUP BY s.day, s.platform ORDER BY s.day", $from, $to);
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
    }

    public static function campaigns($client_id, $from, $to) {
        global $wpdb;
        $sql = $wpdb->prepare("SELECT s.platform, s.account_id, s.campaign_id, MAX(s.campaign_name) AS campaign_name, SUM(s.spend) AS spend, SUM(s.impressions) AS impressions, SUM(s.clicks) AS clicks FROM " . self::t('spend') . " s WHERE " . self::acc_where($client_id) . " AND s.day BETWEEN %s AND %s GROUP BY s.platform, s.account_id, s.campaign_id HAVING spend > 0 OR impressions > 0 ORDER BY spend DESC", $from, $to);
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
    }

    public static function spend_between($client_id, $from, $to) {
        global $wpdb;
        $sql = $wpdb->prepare("SELECT COALESCE(SUM(s.spend),0) FROM " . self::t('spend') . " s WHERE " . self::acc_where($client_id) . " AND s.day BETWEEN %s AND %s", $from, $to);
        return (float) $wpdb->get_var($sql);
    }

    /* ---------- Tiền khách chuyển ---------- */

    public static function paid_by_month($client_id) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT DATE_FORMAT(pay_date, '%%Y-%%m') AS mo, SUM(amount) AS amt FROM " . self::t('payments') . " WHERE client_id = %d GROUP BY mo", $client_id), ARRAY_A) ?: array();
        $out = array();
        foreach ($rows as $r) $out[$r['mo']] = (float) $r['amt'];
        return $out;
    }

    public static function payments($client_id = null, $from = null, $to = null, $limit = 200) {
        global $wpdb;
        $t = self::t('payments');
        $c = self::t('clients');
        $where = array('1=1');
        if ($client_id) $where[] = $wpdb->prepare('p.client_id = %d', $client_id);
        if ($from && $to) $where[] = $wpdb->prepare('p.pay_date BETWEEN %s AND %s', $from, $to);
        $sql = "SELECT p.*, c.name AS client_name FROM $t p LEFT JOIN $c c ON c.id = p.client_id WHERE " . implode(' AND ', $where) . " ORDER BY p.pay_date DESC, p.id DESC LIMIT " . (int) $limit;
        return $wpdb->get_results($sql, ARRAY_A) ?: array();
    }

    /* ---------- Tổng hợp cho 1 khách ---------- */

    /** Sổ cái tới tháng hiện tại + số ngày còn chạy được */
    public static function summary($client) {
        $s = tnar_settings();
        $now_mo = current_time('Y-m');
        $upto = $client['start_month'] > $now_mo ? $client['start_month'] : $now_mo;
        $ledger = TNAR_Calc::ledger($client, self::spend_by_month($client['id']), self::paid_by_month($client['id']), $s, $upto);
        $cur = $ledger[$now_mo] ?? end($ledger);

        // Trung bình chi tiêu 7 ngày gần nhất (không tính hôm nay vì số hôm nay chưa đủ ngày)
        $today = current_time('Y-m-d');
        $to    = date('Y-m-d', strtotime($today . ' -1 day'));
        $from  = date('Y-m-d', strtotime($today . ' -7 day'));
        $avg   = self::spend_between($client['id'], $from, $to) / 7;
        if ($avg <= 0) {
            // khách mới chạy hôm nay: dùng số của hôm nay
            $avg = self::spend_between($client['id'], $today, $today);
        }
        $rate = TNAR_Calc::fee_rate($cur ? $cur['spend'] : 0, $client, $s);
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
