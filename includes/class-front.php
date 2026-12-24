<?php
/**
 * Trang quản lý trên web: /quan-ly-bao-cao/
 * - Đăng nhập bằng mật khẩu riêng (đặt trong wp-admin → Báo cáo QC → Cài đặt), hoặc tự vào nếu đang đăng nhập WP admin.
 * - Khoá 15 phút sau 5 lần sai mật khẩu (theo IP).
 * - Phiên đăng nhập 30 ngày, tự hết hiệu lực khi đổi mật khẩu.
 */
if (!defined('ABSPATH')) exit;

class TNAR_Front {

    const SLUG   = 'quan-ly-bao-cao';
    const COOKIE = 'tnar_mgr';
    const TTL    = 2592000; // 30 ngày
    const MAX_FAIL = 5;

    private static $sess = '';

    public static function init() {
        add_action('init', array(__CLASS__, 'add_rewrite'));
        add_filter('query_vars', function ($v) { $v[] = 'tnar_manage'; return $v; });
        add_action('template_redirect', array(__CLASS__, 'handle'), 0);
    }

    public static function add_rewrite() {
        add_rewrite_rule('^' . self::SLUG . '/?$', 'index.php?tnar_manage=1', 'top');
    }

    public static function url($args = array()) {
        $base = get_option('permalink_structure') ? home_url('/' . self::SLUG . '/') : add_query_arg('tnar_manage', 1, home_url('/'));
        return $args ? add_query_arg($args, $base) : $base;
    }

    /* ================= Phiên đăng nhập ================= */

    private static function sign($expiry) {
        return hash_hmac('sha256', 'tnar|' . $expiry . '|' . get_option('tnar_front_pass', ''), wp_salt('auth'));
    }

    private static function valid_cookie() {
        $c = isset($_COOKIE[self::COOKIE]) ? (string) wp_unslash($_COOKIE[self::COOKIE]) : '';
        if (!get_option('tnar_front_pass') || !preg_match('/^(\d+)\.([a-f0-9]{64})$/', $c, $m)) return false;
        if ((int) $m[1] < time()) return false;
        return hash_equals(self::sign($m[1]), $m[2]) ? $c : false;
    }

    private static function set_cookie($value, $expiry) {
        $opts = array('expires' => $expiry, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax');
        if (COOKIE_DOMAIN) $opts['domain'] = COOKIE_DOMAIN;
        setcookie(self::COOKIE, $value, $opts);
    }

    private static function ip() {
        return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '0';
    }

    private static function csrf() {
        return hash_hmac('sha256', 'csrf|' . self::$sess, wp_salt('nonce'));
    }

    private static function check_csrf() {
        $t = isset($_REQUEST['_csrf']) ? (string) wp_unslash($_REQUEST['_csrf']) : '';
        return self::$sess !== '' && hash_equals(self::csrf(), $t);
    }

    private static function flash($msg = null, $type = 'ok') {
        $k = 'tnar_fl_' . substr(md5(self::$sess), 0, 20);
        if ($msg !== null) { set_transient($k, array('msg' => $msg, 'type' => $type), 120); return null; }
        $f = get_transient($k);
        if ($f) delete_transient($k);
        return $f;
    }

    /** Khoá tạm lưu sao kê đang xem trước (theo phiên đăng nhập) */
    private static function paste_k() { return 'tnar_paste_' . substr(md5(self::$sess), 0, 20); }

    private static function go($args = array()) {
        wp_safe_redirect(self::url($args));
        exit;
    }

    /* ================= Điều hướng ================= */

    public static function handle() {
        if (!get_query_var('tnar_manage')) return;
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        header('X-LiteSpeed-Cache-Control: no-cache');
        header('X-Robots-Tag: noindex, nofollow', true);
        header('X-Frame-Options: SAMEORIGIN');
        nocache_headers();
        status_header(200);

        $is_post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $do = isset($_REQUEST['do']) ? sanitize_key(wp_unslash($_REQUEST['do'])) : '';

        // Xác định phiên
        $cookie = self::valid_cookie();
        if ($cookie) self::$sess = 'c:' . $cookie;
        elseif (current_user_can('manage_options')) self::$sess = 'u:' . get_current_user_id() . ':' . wp_get_session_token();

        // Đăng nhập
        if (self::$sess === '') {
            $err = '';
            if ($is_post && $do === 'login') $err = self::login();
            self::render_login($err);
            exit;
        }

        // Đăng xuất
        if ($do === 'logout' && self::check_csrf()) {
            self::set_cookie('', time() - 3600);
            if (strpos(self::$sess, 'u:') === 0) { wp_safe_redirect(home_url('/')); exit; }
            self::go();
        }

        if (strpos(self::$sess, 'u:') === 0) { $u = wp_get_current_user(); TNAR_Service::$who = 'WP: ' . ($u && $u->user_login ? $u->user_login : '#' . get_current_user_id()); }
        else TNAR_Service::$who = 'Trang quản lý (mật khẩu)';

        if ($is_post) {
            $json = in_array($do, array('zalo_tpl_preview', 'zalo_tpl_test'), true);
            if ($json && !self::check_csrf()) self::json(array('ok' => false, 'msg' => 'Phiên làm việc đã hết hạn, tải lại trang rồi thử lại.'), 403);
            if ($json) self::json($do === 'zalo_tpl_preview' ? TNAR_Tpl::preview(wp_unslash($_POST)) : TNAR_Tpl::test(wp_unslash($_POST)));
            if (!self::check_csrf()) { self::flash('Phiên làm việc đã hết hạn, vui lòng thử lại.', 'err'); self::go(); }
            self::action($do, wp_unslash($_POST));
        }

        self::render();
        exit;
    }

    /** Trả JSON (xem trước / gửi thử mẫu tin): escape < > & ' " thành \uXXXX, không cho trình duyệt đoán kiểu */
    private static function json($data, $code = 200) {
        status_header($code);
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        exit;
    }

    /** Trả về thông báo lỗi; nếu đúng thì đặt cookie và chuyển trang */
    private static function login() {
        $hash = get_option('tnar_front_pass');
        if (!$hash) return 'Chưa đặt mật khẩu. Vào wp-admin → Báo cáo QC → Cài đặt để đặt mật khẩu trang quản lý.';
        $k = 'tnar_lf_' . md5(self::ip());
        $fails = (int) get_transient($k);
        if ($fails >= self::MAX_FAIL) return 'Sai mật khẩu quá nhiều lần. Vui lòng thử lại sau 15 phút.';
        $pw = isset($_POST['pw']) ? (string) wp_unslash($_POST['pw']) : '';
        if ($pw === '' || !wp_check_password($pw, $hash)) {
            set_transient($k, $fails + 1, 15 * MINUTE_IN_SECONDS);
            $left = self::MAX_FAIL - $fails - 1;
            return 'Sai mật khẩu.' . ($left > 0 ? ' Còn ' . $left . ' lần thử.' : ' Đã bị khoá 15 phút.');
        }
        delete_transient($k);
        $exp = time() + self::TTL;
        self::set_cookie($exp . '.' . self::sign($exp), $exp);
        wp_safe_redirect(self::url());
        exit;
    }

    private static function action($do, $p) {
        $back = array('tab' => sanitize_key($p['tab'] ?? 'overview'));
        switch ($do) {
            case 'save_client':
                $r = TNAR_Service::save_client($p);
                $back = array('tab' => 'clients', 'edit' => $r['id'] ?: 'new');
                break;
            case 'delete_client':  $r = TNAR_Service::delete_client($p['id'] ?? 0); $back = array('tab' => 'clients'); break;
            case 'clear_dup_manual': $r = TNAR_Service::clear_dup_manual(); $back = array('tab' => 'campaigns', 'view' => sanitize_key($p['view'] ?? ''), 'm' => sanitize_text_field($p['m'] ?? '')); break;
            case 'new_token':      $r = TNAR_Service::new_token($p['id'] ?? 0); $back = array('tab' => 'clients', 'edit' => (int) ($p['id'] ?? 0)); break;
            case 'test_alert':     $r = TNAR_Service::test_alert($p['id'] ?? 0); $back = array('tab' => 'clients', 'edit' => (int) ($p['id'] ?? 0)); break;
            case 'add_payment':
                TNAR_Zalo::$sync_left = 2; // bấm tay 1 khoản: gửi xác nhận ngay (tối đa 2 tin), còn lại chạy nền
                $r = TNAR_Service::add_payment($p);
                $back = array('tab' => 'payments', 'client' => (int) ($p['client_id'] ?? 0), 'mo' => preg_match('/^\d{4}-\d{2}/', (string) ($p['pay_date'] ?? '')) ? substr($p['pay_date'], 0, 7) : '');
                break;
            case 'delete_payment': $r = TNAR_Service::delete_payment($p['id'] ?? 0); $back = array('tab' => 'payments', 'client' => (int) ($p['filter'] ?? 0), 'mo' => sanitize_text_field($p['mo'] ?? ''), 'pg' => (int) ($p['pg'] ?? 0)); break;
            case 'update_payment':
                $r = TNAR_Service::update_payment($p);
                $back = array('tab' => 'payments', 'client' => (int) ($p['filter'] ?? 0), 'mo' => sanitize_text_field($p['mo'] ?? ''), 'pg' => (int) ($p['pg'] ?? 0));
                break;
            case 'close_month':    $r = TNAR_Service::close_month(sanitize_text_field($p['month'] ?? ''), (int) ($p['client_id'] ?? 0)); $back = array('tab' => 'closing', 'm' => sanitize_text_field($p['month'] ?? '')); break;
            case 'reopen_month':   $r = TNAR_Service::reopen_month(sanitize_text_field($p['month'] ?? ''), (int) ($p['client_id'] ?? 0)); $back = array('tab' => 'closing', 'm' => sanitize_text_field($p['month'] ?? '')); break;
            case 'check_token':    $r = TNAR_Service::check_token(); $back = array('tab' => 'settings'); break;
            case 'sync_meta':      $r = TNAR_Service::sync_meta($p['since'] ?? ''); $back = array('tab' => sanitize_key($p['tab'] ?? 'overview')); break;
            case 'assign':         $r = TNAR_Service::assign_campaigns($p['map'] ?? array(), is_array($p['orig'] ?? null) ? $p['orig'] : array()); $back = array('tab' => 'campaigns', 'view' => sanitize_key($p['view'] ?? ''), 'm' => sanitize_text_field($p['m'] ?? '')); break;
            case 'owners':         $r = TNAR_Service::set_account_owners($p['owner'] ?? array()); $back = array('tab' => 'campaigns'); break;
            case 'check_update':   $r = TNAR_Service::check_update(); $back = array('tab' => 'settings'); break;
            case 'new_secret':     $r = TNAR_Service::new_secret(); $back = array('tab' => 'settings'); break;
            case 'new_sepay_key':  $r = TNAR_Service::new_sepay_key(); $back = array('tab' => 'settings'); break;
            case 'sepay_assign':
                $cid = (int) ($p['client_id'] ?? 0);
                TNAR_Zalo::$sync_left = 2;
                $r = $cid ? TNAR_Service::sepay_record((int) ($p['tx'] ?? 0), $cid) : array('ok' => false, 'msg' => 'Chọn khách để ghi giao dịch.');
                $back = array('tab' => 'payments');
                break;
            case 'sepay_ignore':   $r = TNAR_Service::sepay_ignore((int) ($p['tx'] ?? 0)); $back = array('tab' => 'payments'); break;
            case 'sepay_restore':  $r = TNAR_Service::sepay_restore((int) ($p['tx'] ?? 0)); $back = array('tab' => 'payments'); break;
            case 'paste_preview':
                $text = mb_strcut((string) ($p['statement'] ?? ''), 0, 200000, 'UTF-8'); // tối đa ~200 KB (vài nghìn dòng)
                $n = count(TNAR_Calc::parse_statement($text, $amb));
                if ($n) set_transient(self::paste_k(), $text, 3600);
                $amb_msg = $amb ? "\nBỏ qua $amb dòng không xác định được cột Ghi có (ô trống bị mất khi copy). Hãy copy từ file Excel sao kê (giữ ô trống) để đọc đủ." : '';
                $r = $n ? array('ok' => true, 'warn' => (bool) $amb, 'msg' => "Đọc được $n giao dịch tiền vào. Kiểm tra bảng xem trước rồi bấm \"Ghi các dòng đã chọn\"." . $amb_msg)
                        : array('ok' => false, 'msg' => 'Không đọc được giao dịch tiền vào nào. Mỗi dòng cần có ngày (VD 01/12/2026) và số tiền dương (VD +3.500.000).' . $amb_msg);
                $back = array('tab' => 'payments');
                break;
            case 'paste_save':
                $text = (string) get_transient(self::paste_k());
                if ($text === '') { $r = array('ok' => false, 'msg' => 'Bảng xem trước đã hết hạn, vui lòng dán lại sao kê.'); $back = array('tab' => 'payments'); break; }
                $pick = array();
                foreach ((array) ($p['sel'] ?? array()) as $i => $v) $pick[(int) $i] = (int) ($p['cl'][$i] ?? 0);
                $force = array_keys(array_filter((array) ($p['force'] ?? array())));
                $r = TNAR_Service::paste_save(TNAR_Calc::parse_statement($text), $pick, $force);
                if ($r['saved'] || !$pick) delete_transient(self::paste_k());
                $back = array('tab' => 'payments');
                break;
            case 'paste_cancel':   delete_transient(self::paste_k()); $r = array('ok' => true, 'msg' => 'Đã huỷ bảng xem trước.'); $back = array('tab' => 'payments'); break;
            case 'save_settings':  $r = TNAR_Service::save_settings($p); $back = array('tab' => 'settings'); break;
            // 1.5.0: Zalo
            case 'zalo_save':      $r = TNAR_Zalo::save($p); $back = array('tab' => 'zalo'); break;
            case 'zalo_connect':   $r = TNAR_Zalo::connect(); $back = array('tab' => 'zalo'); break;
            case 'zalo_info':      $r = TNAR_Zalo::webhook_info(); $back = array('tab' => 'zalo'); break;
            case 'zalo_test':      $r = TNAR_Zalo::test_send(); $back = array('tab' => 'zalo'); break;
            case 'zalo_admin_code':$r = TNAR_Zalo::new_admin_code(); $back = array('tab' => 'zalo'); break;
            case 'zalo_assign':    $r = TNAR_Zalo::assign((int) ($p['sub'] ?? 0), ($p['target'] ?? '') === 'admin' ? 'admin' : (int) ($p['target'] ?? 0)); $back = array('tab' => 'zalo'); break;
            case 'zalo_ignore':    $r = TNAR_Zalo::ignore((int) ($p['sub'] ?? 0)); $back = array('tab' => 'zalo'); break;
            case 'zalo_toggle':    $r = TNAR_Zalo::toggle((int) ($p['sub'] ?? 0)); $back = array('tab' => 'zalo'); break;
            case 'zalo_remove':    $r = TNAR_Zalo::remove((int) ($p['sub'] ?? 0)); $back = array('tab' => 'zalo'); break;
            case 'zalo_tpl_save':
                $r = TNAR_Tpl::save($p);
                self::flash($r['msg'], !$r['ok'] ? 'err' : (!empty($r['warn']) ? 'warn' : 'ok'));
                wp_safe_redirect(self::url(array('tab' => 'zalo', 'pv' => (int) ($p['client'] ?? 0))) . '#tnar-tpl');
                exit;
            case 'change_pass':
                $back = array('tab' => 'settings');
                $hash = get_option('tnar_front_pass');
                if ($hash && !wp_check_password((string) ($p['old_pw'] ?? ''), $hash)) {
                    $r = array('ok' => false, 'msg' => 'Mật khẩu hiện tại không đúng.');
                    break;
                }
                $r = TNAR_Service::set_front_password($p['new_pw'] ?? '', $p['new_pw2'] ?? '');
                if ($r['ok'] && strpos(self::$sess, 'c:') === 0) {
                    // giữ đăng nhập trên máy này với mật khẩu mới
                    $exp = time() + self::TTL;
                    $val = $exp . '.' . self::sign($exp);
                    self::set_cookie($val, $exp);
                    self::$sess = 'c:' . $val;
                }
                break;
            default:
                $r = array('ok' => false, 'msg' => 'Thao tác không hợp lệ.');
        }
        self::flash($r['msg'], !$r['ok'] ? 'err' : (!empty($r['warn']) ? 'warn' : 'ok'));
        self::go($back);
    }

    /* ================= Giao diện ================= */

    private static function money($v) { return number_format((float) $v, 0, ',', '.'); }
    private static function e($v) { return esc_html((string) $v); }

    /** Nhãn khách trong mọi ô chọn: "Tên (MÃ)" – MÃ = mã nạp tiền (mã đầu tiên hoặc KH{id}) */
    public static function client_label($c) { return $c['name'] . ' (' . TNAR_DB::pay_code($c) . ')' . (empty($c['active']) ? ' – tạm tắt' : ''); }

    /** <option> các khách */
    private static function client_options($clients, $sel = 0) {
        $o = '';
        foreach ($clients as $c) $o .= '<option value="' . (int) $c['id'] . '" ' . selected((int) $sel, (int) $c['id'], false) . '>' . self::e(self::client_label($c)) . '</option>';
        return $o;
    }

    private static function vn_month($mo) { return 'Tháng ' . (int) substr($mo, 5, 2) . '/' . substr($mo, 0, 4); }

    /** JS copy dùng chung (navigator.clipboard, dự phòng execCommand) – in 1 lần ở cuối trang */
    private static function copy_js() {
        return '<script>function tnarCopy(t,b){var done=function(){var o=b.getAttribute("data-label")||b.textContent;b.setAttribute("data-label",o);b.textContent="Đã copy";setTimeout(function(){b.textContent=o},1800)};'
            . 'var fb=function(){var a=document.createElement("textarea");a.value=t;a.setAttribute("readonly","");a.style.position="fixed";a.style.opacity="0";document.body.appendChild(a);a.select();var ok=false;try{ok=document.execCommand("copy")}catch(e){}document.body.removeChild(a);if(ok)done();else window.prompt("Sao chép:",t)};'
            . 'if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done,fb)}else fb();return false}</script>';
    }

    private static function hidden($do, $extra = array()) {
        $h = '<input type="hidden" name="do" value="' . esc_attr($do) . '"><input type="hidden" name="_csrf" value="' . esc_attr(self::csrf()) . '">';
        foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
        return $h;
    }

    private static function css() {
        return '<style>
:root{--bg:#f4f6fa;--card:#fff;--text:#1d2433;--muted:#6b7385;--line:#e3e7ef;--accent:#0b5cff;--red:#d93025;--green:#188038;--fb:#1877f2;--gg:#34a853}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:14px/1.5 -apple-system,Segoe UI,Roboto,Arial,sans-serif}
a{color:var(--accent);text-decoration:none}a:hover{text-decoration:underline}
.top{background:#0f1830;color:#fff}.top .in{max-width:1400px;margin:0 auto;padding:0 20px;display:flex;align-items:center;gap:28px;height:56px}
.brand{font-weight:700;font-size:16px;white-space:nowrap}.nav{display:flex;gap:4px;flex:1;min-width:0;overflow-x:auto;scrollbar-width:none}.nav::-webkit-scrollbar{display:none}.nav a{color:#c9d1e6;padding:8px 14px;border-radius:8px;font-weight:600;white-space:nowrap;flex:0 0 auto}
.nav a:hover{background:#1c2846;text-decoration:none}.nav a.on{background:var(--accent);color:#fff}.top .out{color:#c9d1e6;font-size:13px}
.wrap{max-width:1400px;margin:0 auto;padding:22px 20px 60px}h1{font-size:21px;margin:0 0 16px;display:flex;gap:12px;align-items:center;flex-wrap:wrap}
h2{font-size:16px;margin:0 0 12px}.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:18px;margin-bottom:16px;overflow-x:auto}
table{width:100%;border-collapse:collapse}th,td{padding:9px 10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}
th{font-size:12px;color:var(--muted);font-weight:600;text-transform:uppercase;letter-spacing:.02em;background:#fafbfd}
.num{text-align:right;white-space:nowrap}tr.warn td{background:#fdf0ef}tr.tot td{font-weight:700;background:#fafbfd}
.neg{color:var(--red);font-weight:600}.pos{color:var(--green)}.muted{color:var(--muted)}.small{font-size:12px}
.btn{display:inline-block;border:1px solid var(--accent);background:var(--accent);color:#fff;border-radius:8px;padding:8px 16px;font-weight:600;font-size:14px;cursor:pointer;line-height:1.3}
.btn:hover{filter:brightness(1.08);text-decoration:none}.btn.sec{background:#fff;color:var(--accent)}.btn.del{background:#fff;color:var(--red);border-color:#f0b4ae}.btn.sm{padding:4px 10px;font-size:13px}
input[type=text],input[type=password],input[type=email],input[type=number],input[type=date],input[type=month],select{font:inherit;padding:8px 10px;border:1px solid #cfd5e1;border-radius:8px;background:#fff;min-width:0}
input:focus,select:focus{outline:2px solid #b9cdfd;border-color:var(--accent)}
.form{display:grid;grid-template-columns:230px 1fr;gap:14px 20px;align-items:start;max-width:980px}.form>label{font-weight:600;padding-top:8px}
.form .hint{color:var(--muted);font-size:12px;margin-top:4px}.w-full{width:100%;max-width:520px}.w-s{width:110px}.w-m{width:180px}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.msg{padding:12px 16px;border-radius:10px;margin-bottom:16px;white-space:pre-line;border:1px solid}
.msg.ok{background:#e9f7ee;border-color:#b6e3c4;color:#14532d}.msg.err{background:#fdecea;border-color:#f5c2bd;color:#8a1c12}.msg.warn{background:#fff6e0;border-color:#f3d48a;color:#6b4e00}
.tag{display:inline-block;font-size:11px;font-weight:700;padding:2px 7px;border-radius:20px;color:#fff;margin-right:4px}.tag.meta{background:var(--fb)}.tag.google{background:var(--gg)}
code,.code{font-family:ui-monospace,Menlo,Consolas,monospace;background:#f1f3f8;padding:2px 6px;border-radius:5px;font-size:13px;word-break:break-all}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:16px}@media(max-width:900px){.grid2,.form{grid-template-columns:1fr}.nav a{padding:8px 10px}.top .in{gap:10px;padding:0 12px}.wrap{padding:16px 12px 48px}.brand{font-size:14px}.top .out{white-space:nowrap}}
.stale{background:#d93025;color:#fff;border-radius:10px;padding:12px 16px;margin-bottom:16px}.stale b{color:#fff}.stale ul{margin:6px 0 0;padding-left:18px}.stale li{margin:4px 0}.stale .fix{display:block;opacity:.92;font-size:13px}
.sepay{border:2px solid #f3d48a;background:#fffbf0}.sepay td{vertical-align:top}.sug{font-size:12px;color:#a35b00}.sug.dupw{color:#b3261e}tr.dup td{background:#fff4f2}
.bank{display:grid;grid-template-columns:170px 1fr 1fr;gap:8px;max-width:760px}@media(max-width:700px){.bank{grid-template-columns:1fr}}
pre{white-space:pre-wrap;margin:6px 0;background:#f7f8fb;padding:8px;border-radius:8px;font-size:12px}
.inline{display:inline}.badge{background:var(--red);color:#fff;border-radius:20px;padding:0 7px;font-size:11px;margin-left:4px}
.how{font-size:11px;padding:2px 7px;border-radius:20px;background:#eef1f7;color:#4b5468;white-space:nowrap}.how.code{background:#e7f0ff;color:#0b5cff}.how.account{background:#e9f7ee;color:#188038}.how.manual{background:#fff1e0;color:#a35b00}.how.none,.how.conflict{background:#fdecea;color:#d93025}
select.sel{max-width:240px}tr.un td{background:#fffaf9}
table.ov{font-size:13px}table.ov th,table.ov td{padding:8px 6px}table.ov th{font-size:11px;letter-spacing:0}table.ov td.nm{min-width:130px;max-width:190px}table.ov td.act{white-space:nowrap;width:1%}
.ico{display:flex;gap:4px}.ib{display:inline-flex;align-items:center;justify-content:center;min-width:28px;height:28px;padding:0 4px;border:1px solid #cfd5e1;border-radius:7px;font-size:13px;font-weight:700;color:var(--accent);background:#fff;text-decoration:none!important}.ib:hover{border-color:var(--accent);background:#eef3ff}
.btn.rm{margin-top:5px;padding:3px 8px;font-size:12px}
.pager{display:flex;gap:6px;flex-wrap:wrap;margin:10px 0}.pager a,.pager b{padding:4px 10px;border:1px solid #cfd5e1;border-radius:7px;font-size:13px}.pager b{background:var(--accent);color:#fff;border-color:var(--accent)}
tr.edit td{background:#f7f9ff}.tagc{display:inline-block;font-size:11px;padding:1px 7px;border-radius:20px;background:#eef1f7;color:#4b5468;white-space:nowrap}.tagc.lock{background:#fff1e0;color:#a35b00}
.zs{font-size:12px;padding:2px 8px;border-radius:20px;white-space:nowrap}.zs.on{background:#e9f7ee;color:#188038}.zs.off{background:#eef1f7;color:#6b7385}.zs.err{background:#fdecea;color:#d93025}.zs.grp{background:#e7f0ff;color:#0b5cff}
.meter{height:8px;background:#eef1f7;border-radius:8px;overflow:hidden;max-width:360px;margin:6px 0}.meter i{display:block;height:100%;background:var(--accent)}.meter.hot i{background:var(--red)}
.code.nw{white-space:nowrap;word-break:normal}
.zpend{border:2px solid #f3d48a;background:#fffbf0}.zpend td{vertical-align:top}
.tpl-pick{margin:0 0 10px}.tplg{border:1px solid var(--line);border-radius:10px;margin:0 0 10px;background:#fcfdff}.tplg>summary{cursor:pointer;padding:10px 14px;font-weight:700}.tplb{padding:0 14px 6px}
.tpl{border-top:1px dashed var(--line);padding:12px 0}.tplh{display:flex;gap:8px;align-items:center;justify-content:space-between;margin-bottom:6px}.tplh label{font-weight:600}
.tpli{width:100%;font:14px/1.55 -apple-system,Segoe UI,Roboto,Arial,sans-serif;padding:8px 10px;border:1px solid #cfd5e1;border-radius:8px;background:#fff}textarea.tpli{resize:vertical}
.vars{display:flex;flex-wrap:wrap;gap:4px;margin:6px 0}.vchip{font:12px ui-monospace,Menlo,Consolas,monospace;border:1px solid #cdd9f5;background:#eef3ff;color:#0b5cff;border-radius:6px;padding:2px 6px;cursor:pointer}.vchip:hover{background:#dfe8ff}
.tpla{gap:6px}.tpla .btn.rm{margin-top:0}.tplpv{margin-top:8px;border:1px solid #cfe0c9;background:#f6fbf4;border-radius:8px;padding:8px 10px}.tplsub{font-weight:600;margin:4px 0}.tplout{background:#fff;border:1px solid var(--line);font:14px/1.55 -apple-system,Segoe UI,Roboto,Arial,sans-serif;max-height:420px;overflow:auto}.tplw{margin:4px 0 0;padding-left:18px;color:#8a5a00;font-size:12px}
.log td{font-size:13px}.log th{position:sticky;top:0;z-index:1}.src{font-size:11px;padding:1px 7px;border-radius:20px;background:#eef1f7;white-space:nowrap}.src.sepay{background:#e7f0ff;color:#0b5cff}.src.paste{background:#e9f7ee;color:#188038}
</style>';
    }

    private static function head($title) {
        echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . self::e($title) . '</title>' . self::css() . '</head><body>';
    }

    private static function render_login($err) {
        self::head('Đăng nhập – Quản lý báo cáo');
        echo '<div style="max-width:380px;margin:12vh auto;padding:0 16px"><div class="card" style="padding:28px">';
        echo '<h1 style="margin-bottom:6px">Quản lý báo cáo quảng cáo</h1><p class="muted" style="margin-top:0">' . self::e(get_bloginfo('name')) . '</p>';
        if ($err) echo '<div class="msg err">' . self::e($err) . '</div>';
        echo '<form method="post" action="' . esc_url(self::url()) . '"><input type="hidden" name="do" value="login">';
        echo '<input type="password" name="pw" placeholder="Mật khẩu" autofocus required style="width:100%;margin-bottom:12px">';
        echo '<button class="btn" style="width:100%">Đăng nhập</button></form></div></div></body></html>';
    }

    private static function render() {
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview';
        $tabs = array('overview' => 'Tổng quan', 'clients' => 'Khách hàng', 'campaigns' => 'Tài khoản & chiến dịch', 'payments' => 'Tiền khách chuyển', 'closing' => 'Chốt sổ', 'zalo' => 'Zalo', 'settings' => 'Cài đặt');
        if (!isset($tabs[$tab])) $tab = 'overview';
        self::head($tabs[$tab] . ' – Quản lý báo cáo');
        echo '<div class="top"><div class="in"><div class="brand">📊 Báo cáo QC</div><nav class="nav">';
        list($un_n) = TNAR_DB::unassigned(current_time('Y-m') . '-01', current_time('Y-m-d'));
        $pend = TNAR_DB::bank_tx_count('pending');
        $badge = array('campaigns' => (int) $un_n, 'payments' => $pend, 'zalo' => TNAR_Zalo::pending_count());
        foreach ($tabs as $k => $label) echo '<a class="' . ($k === $tab ? 'on' : '') . '" href="' . esc_url(self::url(array('tab' => $k))) . '">' . self::e($label) . (!empty($badge[$k]) ? ' <span class="badge" title="' . ($k === 'payments' ? 'Giao dịch SePay chờ duyệt' : ($k === 'zalo' ? 'Tin Zalo chờ gán' : 'Chiến dịch chưa gán')) . '">' . (int) $badge[$k] . '</span>' : '') . '</a>';
        echo '</nav><a class="out" href="' . esc_url(self::url(array('do' => 'logout', '_csrf' => self::csrf()))) . '">Đăng xuất</a></div></div><div class="wrap">';
        $f = self::flash();
        if ($f) echo '<div class="msg ' . esc_attr($f['type']) . '">' . self::e($f['msg']) . '</div>';
        $stale = TNAR_Alert::stale();
        if ($stale) {
            echo '<div class="stale"><b>Dữ liệu ngừng cập nhật – khách đang xem số cũ</b><ul>';
            foreach ($stale as $x) echo '<li><b>' . self::e($x['src']) . ':</b> ' . self::e($x['msg']) . '<span class="fix">Cách khắc phục: ' . self::e($x['fix']) . '</span></li>';
            echo '</ul></div>';
        }
        call_user_func(array(__CLASS__, 'tab_' . $tab));
        echo '</div>' . self::copy_js() . TNAR_Range::dp_assets() . '</body></html>';
    }

    /* ---------- Tổng quan ---------- */

    private static function tab_overview() {
        $clients = TNAR_DB::clients();
        $rg = TNAR_Range::parse($_GET);
        $hidden = array('tab' => 'overview');
        if (!get_option('permalink_structure')) $hidden['tnar_manage'] = 1;
        echo '<style>' . TNAR_Range::css() . '</style>';
        echo '<h1>Tổng quan <a class="btn sm" href="' . esc_url(self::url(array('tab' => 'clients', 'edit' => 'new'))) . '">+ Thêm khách</a> <a class="btn sm sec" href="' . esc_url(self::url(array('tab' => 'payments'))) . '">+ Nhập tiền khách chuyển</a></h1>';
        echo TNAR_Range::picker(self::url(), $rg, $hidden);
        list($un_n, $un_amt) = TNAR_DB::unassigned($rg['from'], $rg['to']);
        if ($un_n) echo '<div class="msg err"><b>' . (int) $un_n . ' chiến dịch chưa gán khách</b> – đã tiêu ' . self::money($un_amt) . ' đ trong khoảng đã chọn nhưng chưa tính cho ai. <a href="' . esc_url(self::url(array('tab' => 'campaigns', 'view' => 'un'))) . '">Gán ngay →</a></div>';
        if ($clients) echo '<div class="ov-filter" style="margin:0 0 10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap"><input type="search" id="tnar-ov-q" placeholder="Lọc khách: gõ tên hoặc mã (VD: ford, kia, DQUANG)…" autocomplete="off" style="flex:1;min-width:220px;max-width:420px;padding:8px 10px;border:1px solid #cfd6e4;border-radius:8px"><span id="tnar-ov-cnt" class="muted small"></span></div>';
        echo '<div class="card ov-card" style="padding:0;overflow-x:auto"><table class="ov"><thead><tr><th>Khách</th><th class="num">Chi phí FB</th><th class="num">Chi phí GG</th><th class="num">Phí DV</th><th class="num">VAT</th><th class="num">Phải thu</th><th class="num">Đã chuyển</th><th class="num">KQ</th><th class="num">Giá/KQ</th><th class="num">Số dư hiện tại</th><th class="num">Trừ/ngày</th><th class="num">Còn chạy</th><th class="act">Link</th></tr></thead><tbody>';
        if (!$clients) echo '<tr><td colspan="13" class="muted">Chưa có khách. <a href="' . esc_url(self::url(array('tab' => 'clients', 'edit' => 'new'))) . '">Thêm khách đầu tiên</a></td></tr>';
        $tot = array('fb' => 0, 'gg' => 0, 'fee' => 0, 'vat' => 0, 'total' => 0, 'paid' => 0, 'pos' => 0, 'neg' => 0, 'kq' => 0, 'spend' => 0);
        $qs = array_filter(array_intersect_key($_GET, array_flip(array('p', 'from', 'to', 'm1', 'm2'))), 'is_string'); // ?from[]= → bỏ (tránh TypeError PHP 8)
        $dash = '<span class="muted">—</span>';
        foreach ($clients as $c) {
            $sum = TNAR_DB::summary($c);
            $r = TNAR_DB::range_summary($c, $rg['from'], $rg['to']);
            $sf = max($rg['from'], TNAR_Calc::start_date($c));
            $kq = $sf > $rg['to'] ? 0 : TNAR_Report::kq_num(TNAR_DB::results($c['id'], $sf, $rg['to'])['total']);
            $warn = $c['active'] && $sum['days_left'] !== null && $sum['days_left'] < (float) $c['alert_days'];
            $remind = $c['active'] && ($sum['balance'] < 0 || $warn);
            if ($c['active']) {
                foreach (array('fb', 'gg', 'fee', 'vat', 'total', 'paid') as $k) $tot[$k] += $r[$k];
                $tot['kq'] += $kq; $tot['spend'] += $r['spend'];
                if ($sum['balance'] >= 0) $tot['pos'] += $sum['balance']; else $tot['neg'] += $sum['balance'];
            }
            $link = TNAR_Report::url($c);
            $link_rg = $qs ? add_query_arg(array_map('rawurlencode', array_map('wp_unslash', $qs)), $link) : $link;
            $q = remove_accents(mb_strtolower($c['name'] . ' ' . TNAR_DB::pay_code($c) . ' ' . (string) ($c['codes'] ?? ''), 'UTF-8'));
            $da = ' data-q="' . esc_attr($q) . '" data-act="' . ($c['active'] ? 1 : 0) . '"';
            foreach (array('fb', 'gg', 'fee', 'vat', 'total', 'paid', 'spend') as $k) $da .= ' data-' . $k . '="' . esc_attr((string) round((float) $r[$k])) . '"';
            $da .= ' data-kq="' . esc_attr((string) $kq) . '" data-bal="' . esc_attr((string) round((float) $sum['balance'])) . '"';
            echo '<tr class="ovr ' . ($warn || $sum['balance'] < 0 ? 'warn' : '') . '"' . $da . '><td class="nm"><a href="' . esc_url(self::url(array('tab' => 'clients', 'edit' => $c['id']))) . '"><b>' . self::e($c['name']) . '</b></a> <span class="muted small">' . self::e(TNAR_DB::pay_code($c)) . '</span>' . ($c['active'] ? '' : ' <span class="muted small">(tạm tắt)</span>') . '</td>';
            echo '<td class="num">' . ($r['fb'] ? self::money($r['fb']) : $dash) . '</td><td class="num">' . ($r['gg'] ? self::money($r['gg']) : $dash) . '</td><td class="num">' . self::money($r['fee']) . '</td><td class="num">' . self::money($r['vat']) . '</td>';
            echo '<td class="num"' . ($r['adj'] ? ' title="Gồm điều chỉnh tháng đã chốt: ' . esc_attr(self::money($r['adj'])) . ' đ"' : '') . '><b>' . self::money($r['total']) . '</b>' . ($r['adj'] ? '<div class="small muted">gồm đ.chỉnh ' . self::money($r['adj']) . '</div>' : '') . '</td><td class="num pos">' . self::money($r['paid']) . '</td>';
            echo '<td class="num">' . ($kq > 0 ? self::e(TNAR_Report::kq_fmt($kq)) : $dash) . '</td><td class="num">' . ($kq > 0 ? self::money($r['spend'] / $kq) : $dash) . '</td>';
            echo '<td class="num ' . ($sum['balance'] < 0 ? 'neg' : '') . '"><b>' . self::money($sum['balance']) . '</b></td><td class="num">' . self::money($sum['burn']) . '</td>';
            if ($sum['balance'] < 0) echo '<td class="num neg">Đang nợ<div>' . self::money(-$sum['balance']) . ' đ</div></td>';
            else echo '<td class="num ' . ($warn ? 'neg' : '') . '">' . ($sum['days_left'] === null ? '—' : self::e(number_format(max(0, $sum['days_left']), 1, ',', '.')) . ' ngày') . '</td>';
            echo '<td class="act"><div class="ico"><a class="ib" href="' . esc_url($link_rg) . '" target="_blank" title="Mở báo cáo của khách" aria-label="Mở báo cáo">↗</a><a class="ib" href="#" title="Copy link báo cáo gửi khách" aria-label="Copy link" onclick="return tnarCopy(\'' . esc_js($link) . '\',this)">⧉</a><a class="ib" href="' . esc_url(self::url(array('tab' => 'payments', 'client' => $c['id']))) . '" title="Nhập tiền khách chuyển" aria-label="Nhập tiền">+đ</a></div>' . ($remind ? '<button type="button" class="btn sm rm" title="Copy tin nhắc nạp tiền (dán vào Zalo)" data-text="' . esc_attr(TNAR_Report::reminder_text($c, $sum)) . '" onclick="return tnarCopy(this.getAttribute(\'data-text\'),this)">Copy tin nhắc</button>' : '') . '</td></tr>';
        }
        if ($clients) {
            echo '<tr class="tot" id="tnar-ov-tot"><td data-t="lbl">Tổng (khách đang chạy)</td><td class="num" data-t="fb">' . self::money($tot['fb']) . '</td><td class="num" data-t="gg">' . self::money($tot['gg']) . '</td><td class="num" data-t="fee">' . self::money($tot['fee']) . '</td><td class="num" data-t="vat">' . self::money($tot['vat']) . '</td><td class="num" data-t="total">' . self::money($tot['total']) . '</td><td class="num" data-t="paid">' . self::money($tot['paid']) . '</td><td class="num" data-t="kq">' . self::e(TNAR_Report::kq_fmt($tot['kq'])) . '</td><td class="num" data-t="cpr">' . ($tot['kq'] > 0 ? self::money($tot['spend'] / TNAR_Report::kq_num($tot['kq'])) : '—') . '</td><td class="num" colspan="3">Còn dư: <span data-t="pos">' . self::money($tot['pos']) . '</span><br><span class="neg">Đang nợ: <span data-t="neg">' . self::money(-$tot['neg']) . '</span></span></td><td></td></tr>';
            echo '<tr id="tnar-ov-none" style="display:none"><td colspan="13" class="muted">Không có khách nào khớp bộ lọc.</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($clients) echo '<script>' . '(function(){var q=document.getElementById(\'tnar-ov-q\');if(!q)return;var K=\'tnar_ov_q\';var rows=[].slice.call(document.querySelectorAll(\'table.ov tr.ovr\'));var tot=document.getElementById(\'tnar-ov-tot\'),none=document.getElementById(\'tnar-ov-none\'),cnt=document.getElementById(\'tnar-ov-cnt\'); function norm(t){return (t||\'\').toLowerCase().normalize(\'NFD\').replace(/[\\u0300-\\u036f]/g,\'\').replace(/\\u0111/g,\'d\').trim();} function m(v){return (Math.round(v)||0).toLocaleString(\'vi-VN\');} function kf(v){v=Math.round(v*100)/100;return Math.abs(v-Math.round(v))<0.005?Math.round(v).toLocaleString(\'vi-VN\'):v.toLocaleString(\'vi-VN\',{maximumFractionDigits:2});} function set(k,v){var e=tot&&tot.querySelector(\'[data-t="\'+k+\'"]\');if(e)e.textContent=v;} function run(){var w=norm(q.value).split(/\\s+/).filter(Boolean),shown=0,S={fb:0,gg:0,fee:0,vat:0,total:0,paid:0,spend:0,kq:0,pos:0,neg:0}; rows.forEach(function(r){var h=norm(r.getAttribute(\'data-q\'));var ok=w.every(function(x){return h.indexOf(x)>=0;});r.style.display=ok?\'\':\'none\';if(!ok)return;shown++;if(r.getAttribute(\'data-act\')!==\'1\')return;[\'fb\',\'gg\',\'fee\',\'vat\',\'total\',\'paid\',\'spend\',\'kq\'].forEach(function(k){S[k]+=parseFloat(r.getAttribute(\'data-\'+k))||0;});var b=parseFloat(r.getAttribute(\'data-bal\'))||0;if(b>=0)S.pos+=b;else S.neg+=b;}); [\'fb\',\'gg\',\'fee\',\'vat\',\'total\',\'paid\'].forEach(function(k){set(k,m(S[k]));});set(\'kq\',kf(S.kq));set(\'cpr\',S.kq>0?m(S.spend/(Math.round(S.kq*100)/100)):\'\\u2014\');set(\'pos\',m(S.pos));set(\'neg\',m(-S.neg)); set(\'lbl\',w.length?\'T\\u1ed5ng (\'+shown+\' kh\\u00e1ch \\u0111ang l\\u1ecdc)\':\'T\\u1ed5ng (kh\\u00e1ch \\u0111ang ch\\u1ea1y)\');if(none)none.style.display=(w.length&&!shown)?\'\':\'none\';if(cnt)cnt.textContent=w.length?(\'\\u0110ang hi\\u1ec7n \'+shown+\'/\'+rows.length+\' kh\\u00e1ch\'):\'\'; try{localStorage.setItem(K,q.value);}catch(e){}} try{var v=localStorage.getItem(K);if(v)q.value=v;}catch(e){} q.addEventListener(\'input\',run);q.addEventListener(\'search\',run);run();})();' . '</script>';
        echo '<p class="muted small">Chi phí, Phí DV, VAT, Phải thu, Đã chuyển: theo khoảng ngày đang chọn (phí cố định: mỗi đợt chuyển khoản mới tính 1 lần phí vào tháng đầu tiên có chi tiêu kể từ tháng chuyển khoản, tháng tính phí có chi tiêu trong khoảng thì cộng trọn phí; phí %: tính trên tiền khách nạp trong khoảng; tháng đã chốt sổ dùng số đã chốt, Phải thu gồm dòng điều chỉnh nếu có). VAT tính trên chi phí quảng cáo (không tính trên phí DV). Số dư hiện tại, Trừ/ngày (TB 7 ngày, gồm VAT; phí DV trừ khi nạp/tháng tính phí), Còn chạy: luôn tính tới hôm nay. KQ = tin nhắn + lead + cuộc gọi Facebook + chuyển đổi Google (số do Facebook/Google báo); Giá/KQ = chi phí quảng cáo ÷ KQ. Cột Link: ↗ mở báo cáo · ⧉ copy link · +đ nhập tiền. "Copy tin nhắc" hiện ở khách đang nợ hoặc sắp hết – dán vào Zalo gửi khách.</p>';

        $meta_log = get_option('tnar_meta_log');
        $g_last = get_option('tnar_google_last');
        $alert_log = get_option('tnar_alert_log');
        $next = wp_next_scheduled('tnar_hourly');
        echo '<div class="grid2"><div class="card"><h2>Facebook</h2>';
        if ($meta_log) echo '<div class="muted small">Lần chạy cuối: ' . self::e($meta_log['time']) . '</div><pre>' . self::e(implode("\n", $meta_log['lines']) ?: '(chưa gán tài khoản Facebook nào)') . '</pre>';
        else echo '<p class="muted">Chưa chạy lần nào.</p>';
        echo '<form method="post" action="' . esc_url(self::url()) . '" class="row">' . self::hidden('sync_meta') . 'Lấy lại từ ngày ' . TNAR_Range::date_input('since', current_time('Y-m') . '-01', 'Lấy lại từ ngày') . '<button class="btn sec">Đồng bộ Facebook ngay</button></form></div>';
        echo '<div class="card"><h2>Trạng thái</h2><table>';
        $mok = get_option('tnar_meta_ok');
        echo '<tr><td>Facebook</td><td>' . ($mok ? 'Đồng bộ thành công lần cuối: ' . self::e($mok) : '<span class="neg">Chưa đồng bộ thành công</span>') . '</td></tr>';
        echo '<tr><td>Google Ads (Script MCC)</td><td>' . ($g_last ? 'Nhận dữ liệu lần cuối: ' . self::e($g_last) : '<span class="neg">Chưa nhận dữ liệu</span>') . '</td></tr>';
        echo '<tr><td>Lịch chạy tự động</td><td>' . ($next ? 'Lần tới: ' . self::e(get_date_from_gmt(gmdate('Y-m-d H:i:s', $next), 'H:i d/m/Y')) : '<span class="neg">Chưa có lịch – tắt rồi bật lại plugin</span>') . '</td></tr>';
        echo '<tr><td>Email cảnh báo</td><td>' . ($alert_log ? 'Gửi lần cuối ' . self::e($alert_log['time']) . ': ' . self::e(implode(', ', $alert_log['clients'])) : 'Chưa gửi lần nào') . '</td></tr>';
        echo '</table></div></div>';
    }

    /* ---------- Khách hàng ---------- */

    private static function tab_clients() {
        $edit = isset($_GET['edit']) ? sanitize_text_field(wp_unslash($_GET['edit'])) : '';
        if ($edit !== '') {
            $c = $edit === 'new' ? null : TNAR_DB::client((int) $edit);
            if ($edit !== 'new' && !$c) { echo '<h1>Không tìm thấy khách</h1><a href="' . esc_url(self::url(array('tab' => 'clients'))) . '">← Danh sách khách</a>'; return; }
            self::client_form($c);
            return;
        }
        echo '<h1>Khách hàng <a class="btn sm" href="' . esc_url(self::url(array('tab' => 'clients', 'edit' => 'new'))) . '">+ Thêm khách</a></h1>';
        $seen = TNAR_DB::seen_all();
        echo '<div class="card" style="padding:0;overflow-x:auto"><table><thead><tr><th>Tên</th><th>Mã</th><th>TK riêng</th><th>Phí dịch vụ</th><th>Bắt đầu tính</th><th>Email</th><th>Trạng thái</th><th></th></tr></thead><tbody>';
        $clients = TNAR_DB::clients();
        if (!$clients) echo '<tr><td colspan="8" class="muted">Chưa có khách.</td></tr>';
        foreach ($clients as $c) {
            $accs = '';
            foreach (TNAR_DB::accounts($c['id']) as $a) {
                $nm = $seen[$a['platform'] . ':' . $a['account_id']]['name'] ?? '';
                $accs .= '<div><span class="tag ' . esc_attr($a['platform']) . '">' . ($a['platform'] === 'meta' ? 'FB' : 'GG') . '</span>' . self::e(TNAR_DB::fmt_account($a['platform'], $a['account_id'])) . ($nm ? ' <span class="muted small">' . self::e($nm) . '</span>' : '') . '</div>';
            }
            $fee = $c['fee_type'] === 'fixed' ? 'Cố định ' . self::money($c['fee_fixed']) . ' đ/tháng' : (($c['fee_percent'] !== null && $c['fee_percent'] !== '') ? (float) $c['fee_percent'] . '%' : 'Theo bậc');
            echo '<tr><td><a href="' . esc_url(self::url(array('tab' => 'clients', 'edit' => $c['id']))) . '"><b>' . self::e($c['name']) . '</b></a></td><td>' . ($c['codes'] ? '<span class="code">' . self::e($c['codes']) . '</span>' : '<span class="muted">—</span>') . '</td><td>' . ($accs ?: '<span class="muted">—</span>') . '</td><td>' . self::e($fee) . '</td><td>' . self::e($c['start_month']) . '</td><td class="small">' . self::e($c['emails']) . '</td><td>' . ($c['active'] ? '<span class="pos">Đang chạy</span>' : '<span class="muted">Tạm tắt</span>') . '</td><td><a class="btn sm sec" href="' . esc_url(self::url(array('tab' => 'clients', 'edit' => $c['id']))) . '">Sửa</a></td></tr>';
        }
        echo '</tbody></table></div>';

    }

    private static function client_form($c) {
        $is_new = !$c;
        if ($is_new) $c = array('id' => 0, 'name' => '', 'codes' => '', 'emails' => '', 'fee_type' => 'percent', 'fee_percent' => '', 'fee_fixed' => 0, 'opening_balance' => 0, 'start_month' => current_time('Y-m'), 'start_date' => current_time('Y-m-d'), 'alert_days' => 3, 'alert_client' => 1, 'active' => 1, 'token' => '', 'pay_bank' => 0);
        $s = tnar_settings();
        echo '<h1><a href="' . esc_url(self::url(array('tab' => 'clients'))) . '" class="muted" style="font-weight:400">Khách hàng /</a> ' . ($is_new ? 'Thêm khách' : self::e($c['name'])) . '</h1>';
        $others = array();
        foreach (TNAR_DB::clients() as $o) if ((int) $o['id'] !== (int) $c['id']) $others[TNAR_Service::name_key($o['name'])] = self::client_label($o);
        echo '<script>var tnarNames=' . wp_json_encode($others) . ';function tnarNk(v){return (v||"").normalize("NFD").replace(/[\u0300-\u036f]/g,"").replace(/đ/g,"d").replace(/Đ/g,"D").toLowerCase().replace(/\s+/g," ").trim()}'
            . 'function tnarDupName(i){var w=document.getElementById("dupname"),o=tnarNames[tnarNk(i.value)];w.hidden=!o;if(o)w.textContent="Đã có khách cùng tên: "+o+" – nên đặt tên khác (VD thêm tỉnh/chi nhánh) để không chọn nhầm khi ghi tiền.";}'
            . 'function tnarDupOk(f){var o=tnarNames[tnarNk(f.name.value)];return !o||confirm("Đã có khách cùng tên: "+o+". Vẫn lưu?")}</script>';
        echo '<div class="card"><form method="post" action="' . esc_url(self::url()) . '" onsubmit="return tnarDupOk(this)">' . self::hidden('save_client', array('id' => (int) $c['id'])) . '<div class="form">';
        echo '<label>Tên khách / đại lý *</label><div><input type="text" name="name" class="w-full" required value="' . esc_attr($c['name']) . '" oninput="tnarDupName(this)"><div id="dupname" class="msg warn" style="margin:6px 0 0;padding:6px 10px" hidden></div></div>';
        echo '<label>Email khách</label><div><input type="text" name="emails" class="w-full" value="' . esc_attr($c['emails']) . '"><div class="hint">Nhiều email cách nhau dấu phẩy.</div></div>';
        echo '<label>Mã khách</label><div><input type="text" name="codes" class="w-m" value="' . esc_attr($c['codes'] ?? '') . '" placeholder="VD: KIAQB"><div class="hint">Chiến dịch nào có tên chứa mã này (VD <code>KIAQB | Lead | Sorento</code>) sẽ tự tính cho khách – ở bất kỳ tài khoản nào. Chỉ chữ/số, viết liền; nhiều mã cách nhau dấu phẩy. Không phân biệt hoa/thường.</div></div>';
        $seen = TNAR_DB::seen_all();
        $owners = array();
        foreach (TNAR_DB::accounts() as $a) $owners[$a['platform'] . ':' . $a['account_id']] = (int) $a['client_id'];
        $names = array();
        foreach (TNAR_DB::clients() as $o) $names[(int) $o['id']] = $o['name'];
        echo '<label>TK riêng của khách</label><div><input type="hidden" name="own_accounts_present" value="1">';
        if (!$seen) echo '<div class="muted">Chưa có tài khoản nào. Dán token Facebook ở Cài đặt rồi bấm Đồng bộ; Google tự hiện sau khi Script MCC chạy.</div>';
        foreach ($seen as $k => $r) {
            $owner = $owners[$k] ?? 0;
            $mine = $owner && $owner === (int) $c['id'];
            echo '<div><label><input type="checkbox" name="own_accounts[]" value="' . esc_attr($k) . '" ' . checked($mine, true, false) . ($owner && !$mine ? ' disabled' : '') . '> <span class="tag ' . esc_attr($r['platform']) . '">' . ($r['platform'] === 'meta' ? 'FB' : 'GG') . '</span>' . self::e($r['name'] ?: '') . ' <span class="muted small">' . self::e(TNAR_DB::fmt_account($r['platform'], $r['account_id'])) . '</span>' . ($owner && !$mine ? ' <span class="muted small">(TK riêng của ' . self::e($names[$owner] ?? '?') . ')</span>' : '') . '</label></div>';
        }
        echo '<div class="hint">Tick nếu TK chỉ chạy cho khách này: mọi chiến dịch trong TK tự tính cho khách (không cần mã). TK dùng chung nhiều khách thì <b>không tick</b>, dùng Mã khách.</div></div>';
        echo '<label>Cách tính phí dịch vụ</label><div>';
        echo '<div class="row"><label><input type="radio" name="fee_type" value="percent" ' . checked($c['fee_type'], 'percent', false) . '> Theo % số tiền nạp</label><input type="number" step="0.1" min="0" max="100" name="fee_percent" class="w-s" placeholder="tự động" value="' . esc_attr(($c['fee_percent'] !== null && $c['fee_percent'] !== '') ? (float) $c['fee_percent'] : '') . '">%</div>';
        echo '<div class="hint">Phí % là % <b>cộng thêm trên ngân sách</b>, tách từ số tiền khách nạp theo ngày nạp: phí = tiền nạp × % ÷ (100 + %) – VD nạp 550.000, phí 10% → phí 50.000, ngân sách quảng cáo (đã gồm VAT) 500.000. Số dư đầu kỳ không tính phí. Để trống = theo bậc (tổng tiền nạp trong tháng dưới ' . self::money($s['tier_threshold']) . ' đ: ' . (float) $s['fee_low'] . '%, từ mức này trở lên: ' . (float) $s['fee_high'] . '%).</div>';
        echo '<div class="row" style="margin-top:10px"><label><input type="radio" name="fee_type" value="fixed" ' . checked($c['fee_type'], 'fixed', false) . '> Cố định</label><input type="text" name="fee_fixed" class="w-m" value="' . esc_attr($c['fee_fixed'] ? self::money($c['fee_fixed']) : '') . '"> đ/tháng</div>';
        echo '<div class="hint">Phí cố định: mỗi đợt chuyển khoản mới tính đúng 1 lần phí, vào tháng đầu tiên có chi tiêu kể từ tháng chuyển khoản (kể cả chính tháng đó); một tháng tối đa 1 lần phí. Tháng không có chuyển khoản mới (đợt trước đã tính phí) thì không tính phí. Số dư đầu kỳ &gt; 0 tính như 1 đợt chuyển khoản. Đổi cách tính phí chỉ áp dụng cho các tháng <b>chưa chốt sổ</b>' . (!$is_new && ($lc = TNAR_DB::last_closed((int) $c['id'])) ? ' (đã chốt tới hết ' . self::e(mb_strtolower(self::vn_month($lc))) . ')' : '') . '.</div></div>';
        echo '<label>Ngày bắt đầu tính</label><div>' . TNAR_Range::date_input('start_date', TNAR_Calc::start_date($c), 'Ngày bắt đầu tính') . '<div class="hint">Chi phí từ ngày này trở đi mới được tính. Tiền khách nạp trong tháng này (kể cả trước ngày bắt đầu) vẫn được cộng. Bắt đầu sau ngày 01 thì tháng lẻ đầu tiên <b>không tính phí cố định</b> (đợt chuyển khoản của tháng đó coi như đã dùng nếu tháng lẻ có chi tiêu).</div></div>';
        echo '<label>Số dư đầu kỳ</label><div><input type="text" name="opening_balance" class="w-m" value="' . esc_attr(self::money($c['opening_balance'])) . '"> đ<div class="hint">Số dư khách còn trước tháng bắt đầu (âm = khách đang nợ, VD -2.000.000).</div></div>';
        echo '<label>Cảnh báo khi còn chạy dưới</label><div class="row"><input type="number" step="0.5" min="0" name="alert_days" class="w-s" value="' . esc_attr((float) $c['alert_days']) . '"> ngày <label><input type="checkbox" name="alert_client" value="1" ' . checked($c['alert_client'], 1, false) . '> Gửi cả cho khách</label></div>';
        $bn = tnar_banks();
        $bl = function ($i) use ($s, $bn) { return (!empty($s['bank' . $i . '_bin']) && !empty($s['bank' . $i . '_acc'])) ? ($bn[$s['bank' . $i . '_bin']] ?? '') . ' ' . $s['bank' . $i . '_acc'] : 'chưa cài'; };
        $pb = (int) ($c['pay_bank'] ?? 0);
        echo '<label>Tài khoản nhận tiền</label><div><select name="pay_bank"><option value="0" ' . selected($pb, 0, false) . '>Mặc định (TK1 – ' . self::e($bl(1)) . ')</option><option value="1" ' . selected($pb, 1, false) . '>TK1 – ' . self::e($bl(1)) . '</option><option value="2" ' . selected($pb, 2, false) . '>TK2 – ' . self::e($bl(2)) . '</option></select><div class="hint">TK hiện đầu tiên ở nút "Nạp tiền" (mã QR) trên trang báo cáo của khách. Nội dung CK: <code>NAP ' . self::e($is_new ? 'MÃ' : TNAR_DB::pay_code($c)) . '</code>. Cài số TK ở tab Cài đặt.</div></div>';
        echo '<label>Trạng thái</label><div><label><input type="checkbox" name="active" value="1" ' . checked($c['active'], 1, false) . '> Đang chạy</label><div class="hint">Bỏ chọn = tắt link báo cáo, ngừng đồng bộ và cảnh báo.</div></div>';
        if (!$is_new) {
            $link = TNAR_Report::url($c);
            echo '<label>Link báo cáo</label><div><a class="code" href="' . esc_url($link) . '" target="_blank">' . self::e($link) . '</a> <a href="#" class="small" onclick="return tnarCopy(\'' . esc_js($link) . '\',this)">Copy</a></div>';
        }
        if (!$is_new && TNAR_Zalo::connected($s)) {
            $zn = TNAR_Zalo::count_client((int) $c['id']); $dk = TNAR_Zalo::dk_text($c, $s);
            echo '<label>Thông báo Zalo</label><div>' . ($zn ? '<span class="pos">Đang nhận: ' . $zn . ' người/nhóm</span>' : '<span class="muted">Chưa có người nhận Zalo</span>') . ' · <a href="' . esc_url(self::url(array('tab' => 'zalo'))) . '">Quản lý ở tab Zalo</a>'
                . '<div class="hint">Khách nhắn bot tin <code>' . self::e($dk) . '</code> <a href="#" class="small" onclick="return tnarCopy(\'' . esc_js($dk) . '\',this)">Copy</a> (hoặc bấm nút "Nhận thông báo qua Zalo" trên trang báo cáo).</div></div>';
        }
        echo '<div></div><div><button class="btn">' . ($is_new ? 'Thêm khách' : 'Lưu thay đổi') . '</button></div>';
        echo '</div></form></div>';

        if (!$is_new) {
            $id = (int) $c['id'];
            echo '<div class="card row">';
            echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('test_alert', array('id' => $id)) . '<button class="btn sec">Gửi thử email cảnh báo cho mình</button></form>';
            echo '<a class="btn sec" href="' . esc_url(self::url(array('tab' => 'payments', 'client' => $id))) . '">Xem / nhập tiền khách chuyển</a>';
            echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Link cũ sẽ không mở được nữa. Tiếp tục?\')">' . self::hidden('new_token', array('id' => $id)) . '<button class="btn sec">Đổi link báo cáo</button></form>';
            echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Xoá khách này cùng toàn bộ lịch sử tiền chuyển? Không thể hoàn tác. Nếu chỉ tạm dừng, hãy bỏ chọn Đang chạy.\')">' . self::hidden('delete_client', array('id' => $id)) . '<button class="btn del">Xoá khách</button></form>';
            echo '</div>';
        }
    }

    /* ---------- Tài khoản & chiến dịch ---------- */

    private static function tab_campaigns() {
        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : '';
        $now = current_time('Y-m');
        $mo = isset($_GET['m']) && preg_match('/^\d{4}-\d{2}$/', wp_unslash($_GET['m'])) ? sanitize_text_field(wp_unslash($_GET['m'])) : $now;
        $from = $mo . '-01'; $to = date('Y-m-t', strtotime($from));
        $clients = TNAR_DB::clients();
        $seen = TNAR_DB::seen_all();
        $owners = array();
        foreach (TNAR_DB::accounts() as $a) $owners[$a['platform'] . ':' . $a['account_id']] = (int) $a['client_id'];

        echo '<h1>Tài khoản & chiến dịch</h1>';

        // --- Tài khoản ---
        echo '<div class="card"><div class="row" style="justify-content:space-between"><h2 style="margin:0">Tài khoản quảng cáo (' . count($seen) . ')</h2>';
        echo '<form method="post" class="row" action="' . esc_url(self::url()) . '">' . self::hidden('sync_meta', array('tab' => 'campaigns')) . 'Lấy lại số Facebook từ ' . TNAR_Range::date_input('since', $now . '-01', 'Lấy lại từ ngày') . '<button class="btn sm sec">Quét & đồng bộ Facebook</button></form></div>';
        if (!$seen) {
            echo '<p class="muted">Chưa có tài khoản. Facebook: dán token ở tab Cài đặt rồi bấm "Quét & đồng bộ Facebook". Google: cài Script MCC, tài khoản sẽ tự hiện ở đây.</p></div>';
        } else {
            echo '<form method="post" action="' . esc_url(self::url()) . '">' . self::hidden('owners') . '<div style="overflow-x:auto"><table style="margin-top:12px"><thead><tr><th>Nền tảng</th><th>Tài khoản</th><th>ID</th><th>Tiền tệ</th><th>Đồng bộ lần cuối</th><th>TK riêng của khách</th></tr></thead><tbody>';
            foreach ($seen as $k => $r) {
                echo '<tr><td><span class="tag ' . esc_attr($r['platform']) . '">' . ($r['platform'] === 'meta' ? 'Facebook' : 'Google') . '</span></td><td><b>' . self::e($r['name']) . '</b>' . ($r['last_error'] ? '<div class="neg small">' . self::e($r['last_error']) . '</div>' : '') . '</td>';
                echo '<td><span class="code">' . self::e(TNAR_DB::fmt_account($r['platform'], $r['account_id'])) . '</span></td><td class="' . ($r['currency'] && $r['currency'] !== 'VND' ? 'neg' : '') . '">' . self::e($r['currency']) . '</td><td class="small">' . self::e($r['last_sync'] ?: '—') . '</td>';
                echo '<td><select class="sel" name="owner[' . esc_attr($r['platform'] . '|' . $r['account_id']) . ']"><option value="0">— Dùng chung (gán theo mã) —</option>';
                foreach ($clients as $c) echo '<option value="' . (int) $c['id'] . '" ' . selected($owners[$k] ?? 0, (int) $c['id'], false) . '>' . self::e(self::client_label($c)) . '</option>';
                echo '</select></td></tr>';
            }
            echo '</tbody></table></div><div style="margin-top:10px"><button class="btn sm">Lưu TK riêng</button> <span class="muted small">TK riêng: mọi chiến dịch trong TK tính cho khách đó (trừ chiến dịch có mã khách khác hoặc gán tay).</span></div></form></div>';
        }

        // --- Chiến dịch ---
        $rows = TNAR_DB::campaign_list($from, $to, $view === 'un');
        if ($view !== 'un' && $view !== 'all') {
            // mặc định: chiến dịch có chi tiêu trong tháng + mọi chiến dịch chưa gán
            $rows = array_values(array_filter($rows, function ($r) { return (float) $r['spend'] > 0 || (int) $r['client_id'] === 0; }));
        }
        $months = array();
        for ($i = 0; $i < 12; $i++) $months[] = date('Y-m', strtotime($now . '-01 -' . $i . ' month'));
        list($un_n, $un_amt) = TNAR_DB::unassigned($from, $to);

        echo '<div class="card"><div class="row" style="justify-content:space-between;margin-bottom:10px"><h2 style="margin:0">Chiến dịch</h2>';
        echo '<form method="get" class="row" action="' . esc_url(self::url()) . '">';
        if (!get_option('permalink_structure')) echo '<input type="hidden" name="tnar_manage" value="1">';
        echo '<input type="hidden" name="tab" value="campaigns"><select name="m" onchange="this.form.submit()">';
        foreach ($months as $m) echo '<option value="' . esc_attr($m) . '" ' . selected($m, $mo, false) . '>Chi phí tháng ' . esc_html(substr($m, 5, 2) . '/' . substr($m, 0, 4)) . '</option>';
        echo '</select><select name="view" onchange="this.form.submit()"><option value="">Có chi tiêu + chưa gán</option><option value="un" ' . selected($view, 'un', false) . '>Chỉ chưa gán</option><option value="all" ' . selected($view, 'all', false) . '>Tất cả chiến dịch</option></select></form></div>';
        if ($un_n) echo '<div class="msg err">' . (int) $un_n . ' chiến dịch chưa gán, đã tiêu ' . self::money($un_amt) . ' đ trong tháng này. Thêm mã khách vào tên chiến dịch, hoặc chọn khách ở cột "Gán tay" rồi bấm Lưu.</div>';

        $how_label = array('code' => 'Theo mã', 'account' => 'TK riêng', 'manual' => 'Gán tay', 'ignore' => 'Không tính', 'none' => 'Chưa gán', 'conflict' => 'Trùng 2 mã');
        // 1.5.2: autocomplete=off (trình duyệt không tự điền lại select theo vị trí khi tải lại trang); chỉ gửi dòng đã đổi
        echo '<form method="post" autocomplete="off" action="' . esc_url(self::url()) . '" onsubmit="var n=0;this.querySelectorAll(\'select[data-orig]\').forEach(function(x){var h=x.nextElementSibling;if(x.value===x.getAttribute(\'data-orig\')){x.disabled=true;if(h)h.disabled=true}else n++});if(!n){this.querySelectorAll(\'select[data-orig]\').forEach(function(x){x.disabled=false;if(x.nextElementSibling)x.nextElementSibling.disabled=false});alert(\'Chưa đổi dòng nào.\');return false}return true">' . self::hidden('assign', array('view' => $view, 'm' => $mo));
        echo '<div style="overflow-x:auto"><table><thead><tr><th>Nền tảng</th><th>Chiến dịch</th><th>Tài khoản</th><th class="num">Chi phí tháng</th><th>Đang tính cho</th><th>Gán tay</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="6" class="muted">Không có chiến dịch.</td></tr>';
        foreach ($rows as $r) {
            $key = $r['platform'] . '|' . $r['account_id'] . '|' . $r['campaign_id'];
            $un = (int) $r['client_id'] === 0;
            $manual = $r['manual_client'] === null ? '' : (string) (int) $r['manual_client'];
            echo '<tr class="' . ($un ? 'un' : '') . '"><td><span class="tag ' . esc_attr($r['platform']) . '">' . ($r['platform'] === 'meta' ? 'FB' : 'GG') . '</span></td>';
            echo '<td><b>' . self::e($r['name'] ?: $r['campaign_id']) . '</b><div class="muted small">ID ' . self::e($r['campaign_id']) . ' · chạy gần nhất ' . self::e($r['last_day'] ? date('d/m/Y', strtotime($r['last_day'])) : '—') . '</div></td>';
            echo '<td class="small">' . self::e($r['account_name'] ?: TNAR_DB::fmt_account($r['platform'], $r['account_id'])) . '</td>';
            echo '<td class="num">' . self::money($r['spend']) . '</td>';
            echo '<td>' . ((int) $r['client_id'] > 0 ? '<b>' . self::e($r['client_name']) . '</b> ' : '') . '<span class="how ' . esc_attr($r['how']) . '">' . self::e($how_label[$r['how']] ?? $r['how']) . '</span></td>';
            echo '<td><select class="sel" autocomplete="off" name="map[' . esc_attr($key) . ']" data-orig="' . esc_attr($manual) . '" onchange="this.style.outline=this.value===this.getAttribute(\'data-orig\')?\'\':\'2px solid #f0a500\'"><option value=""' . ($manual === '' ? ' selected' : '') . '>Tự động</option><option value="-1" ' . selected($manual, '-1', false) . '>Không tính cho ai</option>';
            foreach ($clients as $c) echo '<option value="' . (int) $c['id'] . '" ' . selected($manual, (string) (int) $c['id'], false) . '>' . self::e(self::client_label($c)) . '</option>';
            echo '</select><input type="hidden" name="orig[' . esc_attr($key) . ']" value="' . esc_attr($manual) . '"></td></tr>';
        }
        echo '</tbody></table></div>';
        if ($rows) echo '<div style="margin-top:12px"><button class="btn">Lưu gán chiến dịch</button> <span class="muted small">Thứ tự ưu tiên: Gán tay → Mã trong tên chiến dịch → TK riêng. "Tự động" = bỏ gán tay. Chỉ những dòng bạn đổi (viền cam) được lưu. Đổi xong, số liệu mọi tháng được tính lại.</span></div>';
        echo '</form>';
        // 1.5.2: dọn gán tay trùng kết quả tự động (do lỗi lưu cả bảng ở bản cũ)
        echo '<form method="post" class="inline" style="margin-top:10px;display:block" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Bỏ gán tay ở mọi chiến dịch mà khách gán tay TRÙNG với khách tự động (theo TK riêng hoặc mã trong tên)? Khách đang tính không đổi; chỉ chuyển về Tự động.\')">' . self::hidden('clear_dup_manual', array('view' => $view, 'm' => $mo)) . '<button class="btn sm sec">Bỏ gán tay trùng với TK riêng/mã</button> <span class="muted small">Chiến dịch "Gán tay" mà khách giống hệt kết quả tự động → về "Tự động" (để sau này đổi TK riêng/mã thì tự theo). Gán tay khác kết quả tự động và "Không tính cho ai" giữ nguyên.</span></form>';
        echo '</div>';
    }

    /* ---------- Tiền khách chuyển ---------- */

    private static function tab_payments() {
        $clients = TNAR_DB::clients();
        $filter = (int) ($_GET['client'] ?? 0);
        $now_mo = current_time('Y-m');
        $mo = isset($_GET['mo']) ? sanitize_text_field(wp_unslash($_GET['mo'])) : '';
        if ($mo !== 'all' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mo)) $mo = $now_mo;
        $pg = max(1, (int) ($_GET['pg'] ?? 1));
        echo '<h1>Tiền khách chuyển</h1>';
        self::sepay_block($clients);
        self::paste_block($clients);
        echo '<div class="card"><h2>Nhập khoản mới</h2><form method="post" action="' . esc_url(self::url()) . '" class="row">' . self::hidden('add_payment');
        echo '<select name="client_id" required><option value="">— Chọn khách —</option>' . self::client_options($clients, $filter) . '</select>';
        echo TNAR_Range::date_input('pay_date', current_time('Y-m-d'), 'Ngày chuyển');
        echo '<input type="text" name="amount" placeholder="Số tiền, VD 5.000.000" required class="w-m" inputmode="numeric" oninput="' . self::money_js() . '">';
        echo '<input type="text" name="note" placeholder="Ghi chú (VD: CK Vietcombank)" style="width:260px"><button class="btn">Thêm</button></form>';
        echo '<div class="muted small" style="margin-top:8px">Nhập số âm nếu hoàn tiền/điều chỉnh. Tiền được tính vào tháng của ngày chuyển. Khoản rơi vào tháng đã chốt sổ không đổi số đã chốt mà vào dòng "Điều chỉnh" ở tháng chưa chốt kế tiếp.</div></div>';

        // Bộ lọc: khách + tháng
        $first = TNAR_DB::first_payment_month() ?: $now_mo;
        if ($first > $now_mo) $first = $now_mo;
        $months = array_reverse(TNAR_Calc::months_between($first, $now_mo));
        if ($mo !== 'all' && !in_array($mo, $months, true)) $months[] = $mo;
        echo '<form method="get" action="' . esc_url(self::url()) . '" class="row" style="margin-bottom:10px">';
        if (!get_option('permalink_structure')) echo '<input type="hidden" name="tnar_manage" value="1">';
        echo '<input type="hidden" name="tab" value="payments"><select name="client" onchange="this.form.submit()" aria-label="Lọc theo khách"><option value="0">Tất cả khách</option>' . self::client_options($clients, $filter) . '</select>';
        echo '<select name="mo" onchange="this.form.submit()" aria-label="Lọc theo tháng">';
        foreach ($months as $m) echo '<option value="' . esc_attr($m) . '" ' . selected($mo, $m, false) . '>' . self::e(self::vn_month($m)) . '</option>';
        echo '<option value="all" ' . selected($mo, 'all', false) . '>Tất cả các tháng</option></select><noscript><button class="btn sm sec">Lọc</button></noscript></form>';

        $per = 100;
        list($from, $to) = $mo === 'all' ? array(null, null) : array($mo . '-01', date('Y-m-t', strtotime($mo . '-01')));
        list($cnt, $total) = TNAR_DB::payments_total($filter ?: null, $from, $to);
        $pages = max(1, (int) ceil($cnt / $per));
        if ($pg > $pages) $pg = $pages;
        $rows = TNAR_DB::payments($filter ?: null, $from, $to, $per, ($pg - 1) * $per);
        $lc = array();
        foreach ($clients as $c) $lc[(int) $c['id']] = TNAR_DB::last_closed((int) $c['id']);
        $keep = array('filter' => $filter, 'mo' => $mo === $now_mo ? '' : $mo, 'pg' => $pg > 1 ? $pg : 0);
        echo '<div class="card" style="padding:0;overflow-x:auto"><table><thead><tr><th>Ngày</th><th>Khách</th><th class="num">Số tiền</th><th>Ghi chú</th><th class="num"></th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="5" class="muted">Chưa có khoản nào' . ($mo !== 'all' ? ' trong ' . self::e(mb_strtolower(self::vn_month($mo))) : '') . '.</td></tr>';
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $locked = !empty($lc[(int) $r['client_id']]) && substr($r['pay_date'], 0, 7) <= $lc[(int) $r['client_id']];
            $cl = array('id' => $r['client_id'], 'name' => $r['client_name'], 'codes' => $r['client_codes'], 'active' => 1);
            echo '<tr id="pay' . $id . '"><td>' . self::e(date('d/m/Y', strtotime($r['pay_date']))) . ($locked ? ' <span class="tagc lock" title="Tháng này của khách đã chốt sổ – sửa/xoá sẽ vào dòng Điều chỉnh ở tháng chưa chốt kế tiếp">đã chốt</span>' : '') . '</td><td>' . ($r['client_name'] !== null ? self::e(self::client_label($cl)) : '<span class="muted">khách #' . (int) $r['client_id'] . '</span>') . '</td><td class="num ' . ($r['amount'] < 0 ? 'neg' : '') . '"><b>' . self::money($r['amount']) . '</b></td><td>' . self::e($r['note']) . '</td><td class="num" style="white-space:nowrap">';
            echo '<button type="button" class="btn sm sec" onclick="var e=document.getElementById(\'edit' . $id . '\');e.hidden=!e.hidden;return false">Sửa</button> ';
            echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Xoá khoản ' . esc_js(self::money($r['amount'])) . ' đ ngày ' . esc_js(date('d/m/Y', strtotime($r['pay_date']))) . ' của ' . esc_js((string) $r['client_name']) . '?\\nThao tác được ghi vào nhật ký.\')">' . self::hidden('delete_payment', array('id' => $id) + $keep) . '<button class="btn sm del">Xoá</button></form></td></tr>';
            echo '<tr class="edit" id="edit' . $id . '" hidden><td colspan="5"><form method="post" action="' . esc_url(self::url()) . '" class="row" onsubmit="return confirm(\'Lưu thay đổi khoản tiền này?\')">' . self::hidden('update_payment', array('id' => $id) + $keep);
            echo '<b class="small">Sửa khoản:</b>' . TNAR_Range::date_input('pay_date', $r['pay_date'], 'Ngày chuyển');
            echo '<select name="client_id" required>' . self::client_options($clients, (int) $r['client_id']) . '</select>';
            echo '<input type="text" name="amount" class="w-m" required inputmode="numeric" value="' . esc_attr(($r['amount'] < 0 ? '-' : '') . self::money(abs($r['amount']))) . '" oninput="' . self::money_js() . '">';
            echo '<input type="text" name="note" style="width:240px" value="' . esc_attr($r['note']) . '" placeholder="Ghi chú"><button class="btn sm">Lưu</button><button type="button" class="btn sm sec" onclick="this.closest(\'tr\').hidden=true">Huỷ</button></form></td></tr>';
        }
        if ($rows) echo '<tr class="tot"><td colspan="2">' . ($mo === 'all' ? 'Tổng tất cả các tháng' : 'Tổng ' . self::e(mb_strtolower(self::vn_month($mo)))) . ($filter ? '' : ' – mọi khách') . ' (' . $cnt . ' khoản)</td><td class="num">' . self::money($total) . '</td><td colspan="2"></td></tr>';
        echo '</tbody></table></div>';
        if ($pages > 1) {
            echo '<div class="pager">';
            for ($i = 1; $i <= $pages; $i++) echo $i === $pg ? '<b>' . $i . '</b>' : '<a href="' . esc_url(self::url(array('tab' => 'payments', 'client' => $filter, 'mo' => $mo, 'pg' => $i))) . '">' . $i . '</a>';
            echo '</div>';
        }
        self::log_block();
    }

    /** JS định dạng ô số tiền khi gõ (5000000 → 5.000.000, giữ dấu âm) */
    private static function money_js() {
        return "var n=this.value.replace(/[^\\d-]/g,'');var neg=n.charAt(0)==='-';n=n.replace(/-/g,'');this.value=(neg?'-':'')+(n?Number(n).toLocaleString('vi-VN'):'')";
    }

    /** Nhật ký thao tác tiền – 50 dòng gần nhất */
    private static function log_block() {
        $rows = TNAR_DB::money_log(50);
        $act = array('add' => 'Thêm', 'edit' => 'Sửa', 'delete' => 'Xoá');
        $src = array('manual' => 'Tay', 'sepay' => 'SePay', 'paste' => 'Sao kê', 'system' => 'Hệ thống');
        echo '<div class="card log"><h2>Nhật ký thao tác tiền <span class="muted small" style="font-weight:400">(50 dòng gần nhất)</span></h2>';
        if (!$rows) { echo '<p class="muted" style="margin:0">Chưa có thao tác nào (nhật ký bắt đầu từ bản 1.4.1).</p></div>'; return; }
        echo '<div style="overflow:auto;max-height:460px"><table><thead><tr><th>Thời điểm</th><th>Nguồn / người</th><th>Hành động</th><th>Khách</th><th>Ngày CK</th><th class="num">Số cũ → số mới</th><th>Ghi chú</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $old = $r['old_amount'] === null ? '' : self::money($r['old_amount']);
            $new = $r['new_amount'] === null ? '' : self::money($r['new_amount']);
            $chg = $old !== '' && $new !== '' ? ($old === $new ? $new : $old . ' → ' . $new) : ($new !== '' ? '+ ' . $new : '<span class="neg">− ' . $old . '</span>');
            echo '<tr><td class="small" style="white-space:nowrap">' . self::e(date('H:i d/m/Y', strtotime($r['created_at']))) . '</td><td><span class="src ' . esc_attr($r['src']) . '">' . self::e($src[$r['src']] ?? $r['src']) . '</span> <span class="muted small">' . self::e($r['who']) . '</span></td><td>' . self::e($act[$r['action']] ?? $r['action']) . '</td><td>' . self::e($r['client_name']) . '</td><td class="small">' . ($r['pay_date'] ? self::e(date('d/m/Y', strtotime($r['pay_date']))) : '') . '</td><td class="num">' . $chg . '</td><td class="small">' . self::e($r['note']) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    /** Khối "Chờ duyệt (SePay)": giao dịch tiền vào chưa tự khớp được khách */
    private static function sepay_block($clients) {
        $pend = TNAR_DB::bank_tx('pending', 200);
        $ign  = TNAR_DB::bank_tx('ignored', 10);
        if (!$pend && !$ign && !TNAR_DB::bank_tx_count('matched')) return; // chưa dùng SePay
        $names = array();
        foreach ($clients as $c) $names[(int) $c['id']] = self::client_label($c);
        echo '<div class="card sepay"><h2>Chờ duyệt (SePay) ' . ($pend ? '<span class="badge">' . count($pend) . '</span>' : '') . '</h2>';
        if (!$pend) echo '<p class="muted" style="margin:0">Không có giao dịch chờ duyệt – mọi tiền vào có nội dung <code>NAP MÃ</code> đã tự ghi cho khách.</p>';
        else {
            echo '<p class="muted small" style="margin-top:0">Tiền vào tài khoản nhưng nội dung không có <code>NAP MÃ</code> đúng của 1 khách. Chọn khách rồi bấm <b>Ghi</b> (ghi vào tiền khách chuyển, ngày = ngày giao dịch), hoặc <b>Bỏ qua</b> nếu không phải tiền quảng cáo.</p>';
            echo '<table><thead><tr><th>Thời gian</th><th class="num">Số tiền</th><th>Nội dung</th><th>Ghi cho khách</th></tr></thead><tbody>';
            foreach ($pend as $t) {
                $m = TNAR_Service::sepay_match($t['content']);
                $sug = $m['suggest'];
                $sim = TNAR_DB::similar_money($sug, substr($t['tx_time'], 0, 10), (int) $t['amount'], (int) $t['id']);
                $dupw = '';
                if ($sim['payments']) { $p0 = $sim['payments'][0]; $dupw = 'Có thể trùng: đã có khoản ' . self::money($t['amount']) . ' đ cùng ngày của ' . ($p0['client_name'] ?: 'khách #' . $p0['client_id']) . ($p0['note'] ? ' (' . $p0['note'] . ')' : '') . ' – kiểm tra trước khi ghi'; }
                echo '<tr' . ($dupw ? ' class="dup"' : '') . '><td class="small">' . self::e(date('H:i d/m/Y', strtotime($t['tx_time']))) . '<div class="muted">' . self::e($t['gateway']) . '</div></td><td class="num"><b>' . self::money($t['amount']) . '</b></td><td class="small" style="max-width:340px;word-break:break-word">' . self::e($t['content']) . ($sug && isset($names[$sug]) ? '<div class="sug">Gợi ý: ' . self::e($names[$sug]) . ($m['client'] ? ' (nội dung NAP khớp, chưa tự ghi vì có thể trùng)' : ' (có mã nhưng thiếu chữ NAP)') . '</div>' : (count($m['hits']) > 1 ? '<div class="sug">Có mã của nhiều khách – chọn tay</div>' : '')) . ($dupw ? '<div class="sug dupw"><b>' . self::e($dupw) . '</b></div>' : '') . '</td><td>';
                echo '<form method="post" action="' . esc_url(self::url()) . '" class="row" style="flex-wrap:nowrap">' . self::hidden('sepay_assign', array('tx' => (int) $t['id'])) . '<select name="client_id" class="sel" required><option value="">— Chọn khách —</option>';
                foreach ($clients as $c) echo '<option value="' . (int) $c['id'] . '" ' . selected($sug, (int) $c['id'], false) . '>' . self::e(self::client_label($c)) . '</option>';
                echo '</select><button class="btn sm">Ghi</button></form>';
                echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Bỏ qua giao dịch ' . esc_js(self::money($t['amount'])) . ' đ? (Không ghi cho khách nào)\')">' . self::hidden('sepay_ignore', array('tx' => (int) $t['id'])) . '<button class="btn sm del" style="margin-top:6px">Bỏ qua</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
        if ($ign) {
            echo '<details style="margin-top:12px"><summary class="muted small" style="cursor:pointer">Đã bỏ qua gần đây (' . count($ign) . ')</summary><table style="margin-top:6px"><tbody>';
            foreach ($ign as $t) echo '<tr><td class="small">' . self::e(date('H:i d/m/Y', strtotime($t['tx_time']))) . '</td><td class="num">' . self::money($t['amount']) . '</td><td class="small">' . self::e($t['content']) . '</td><td><form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('sepay_restore', array('tx' => (int) $t['id'])) . '<button class="btn sm sec">Đưa lại chờ duyệt</button></form></td></tr>';
            echo '</tbody></table></details>';
        }
        echo '</div>';
    }

    /** "Dán sao kê": cho ngân hàng chưa nối SePay (VIB, hoặc VPBank khi liên kết lỗi) */
    private static function paste_block($clients) {
        $text = (string) get_transient(self::paste_k());
        $rows = $text !== '' ? TNAR_Service::paste_preview($text) : array();
        $names = array();
        foreach ($clients as $c) $names[(int) $c['id']] = self::client_label($c);
        $st_label = array('matched' => 'Đã ghi trước đó', 'pending' => 'Đã có – đang chờ duyệt', 'ignored' => 'Đã có – đã bỏ qua');
        echo '<div class="card"><h2>Dán sao kê <span class="muted small" style="font-weight:400">– ngân hàng chưa nối SePay (VIB, hoặc VPBank khi liên kết lỗi)</span></h2>';
        if ($rows) {
            $same = TNAR_Service::paste_same_count($rows);
            if ($same) echo '<div class="msg warn">Có <b>' . (int) $same . ' dòng giống hệt</b> (cùng ngày, số tiền, nội dung; sao kê không có mã giao dịch/giờ/số dư để phân biệt) — kiểm tra trước khi ghi. Nếu đúng là khách chuyển nhiều lần thì giữ tick từng dòng; nếu do dán lặp thì bỏ tick bớt.</div>';
            echo '<form method="post" action="' . esc_url(self::url()) . '" onsubmit="if(event.submitter&&event.submitter.value===\'paste_cancel\')return true;var d=this.querySelectorAll(\'tr.dup input[type=checkbox]:checked\').length;return !d||confirm(d+\' dòng đang tick bị đánh dấu &quot;Có thể trùng&quot; (đã có khoản cùng ngày, cùng số tiền). Vẫn ghi?\')">' . self::hidden('paste_save');
            echo '<table><thead><tr><th><input type="checkbox" title="Chọn/bỏ chọn mọi dòng (trừ dòng Có thể trùng)" onclick="var c=this.closest(\'table\').querySelectorAll(\'tbody tr:not(.dup) input[type=checkbox]:not(:disabled)\');for(var i=0;i<c.length;i++)c[i].checked=this.checked"></th><th>Ngày</th><th class="num">Số tiền</th><th>Nội dung</th><th>Ghi cho khách</th></tr></thead><tbody>';
            foreach ($rows as $i => $r) {
                $copy = $r['copy_of'] !== null;
                $maybe = !$copy && $r['status'] !== '' && empty($r['sure']); // có thể đã ghi (không chắc) → cho ghi nếu xác nhận là khoản khác
                $done = ($r['status'] !== '' && !$maybe) || $copy;
                $def = $r['client'];
                if ($maybe) $r['dup'] = 'Có thể đã ghi trước đó: đã có giao dịch cùng ngày, số tiền, nội dung (' . mb_strtolower($st_label[$r['status']] ?? 'đã có') . '); dòng này không có mã GD/giờ/số dư để chắc chắn là cùng một giao dịch';
                $dup = !$done && !empty($r['dup']);
                echo '<tr class="' . ($done ? 'muted' : ($dup ? 'dup' : '')) . '"><td><input type="checkbox" name="sel[' . (int) $i . ']" value="1" ' . ($done ? 'disabled' : checked($def > 0 && !$dup, true, false)) . '>' . ($maybe ? '<input type="hidden" name="force[' . (int) $i . ']" value="1">' : '') . '</td>';
                echo '<td>' . self::e(date('d/m/Y', strtotime($r['date']))) . '</td><td class="num"><b>' . self::money($r['amount']) . '</b></td><td class="small" style="max-width:360px;word-break:break-word">' . self::e($r['content']);
                if ($copy) echo '<div class="sug">Dòng lặp trong lần dán (cùng mã GD/số dư với dòng ' . ((int) $r['copy_of'] + 1) . ') – bỏ qua</div>';
                elseif ($done) echo '<div class="sug">' . self::e($st_label[$r['status']] ?? 'Đã có') . '</div>';
                if (!$done && !empty($r['same'])) echo '<div class="sug dupw">Giống hệt ' . ((int) $r['same'] - 1) . ' dòng khác (lần thứ ' . (int) $r['n'] . ') – kiểm tra trước khi ghi</div>';
                if ($dup) echo '<div class="sug dupw"><b>' . self::e($r['dup']) . '</b> – không tick sẵn; chỉ tick nếu chắc đây là khoản khác</div>';
                if (!$done) {
                    if (!$def && $r['suggest'] && isset($names[$r['suggest']])) echo '<div class="sug">Gợi ý: ' . self::e($names[$r['suggest']]) . ' (có mã nhưng thiếu chữ NAP – chọn tay)</div>';
                    elseif ($r['hits'] > 1) echo '<div class="sug">Có mã của nhiều khách – chọn tay</div>';
                }
                echo '</td><td>';
                if ($done) echo '<span class="muted small">—</span>';
                else {
                    echo '<select name="cl[' . (int) $i . ']" class="sel"><option value="0">— Chọn khách —</option>';
                    foreach ($clients as $c) echo '<option value="' . (int) $c['id'] . '" ' . selected($def, (int) $c['id'], false) . '>' . self::e(self::client_label($c)) . '</option>';
                    echo '</select>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table><div class="row" style="margin-top:12px"><button class="btn">Ghi các dòng đã chọn</button><button class="btn sec" name="do" value="paste_cancel">Huỷ</button>';
            echo '<span class="muted small">Dòng tick sẵn = nội dung có <code>NAP MÃ</code> khớp đúng 1 khách và chưa có khoản cùng ngày, cùng số tiền (dòng <b>Có thể trùng</b> không tick sẵn – thường là tiền SePay đã tự ghi). Ghi vào tiền khách chuyển với ghi chú "Sao kê: …". Dán lại cùng dòng sẽ không bị ghi 2 lần.</span></div></form>';
        } else {
            echo '<form method="post" action="' . esc_url(self::url()) . '">' . self::hidden('paste_preview');
            echo '<textarea name="statement" rows="6" style="width:100%;font:13px/1.4 ui-monospace,Menlo,Consolas,monospace;padding:10px;border:1px solid #cfd5e1;border-radius:8px" placeholder="Copy các dòng lịch sử giao dịch từ app/web ngân hàng hoặc file Excel sao kê rồi dán vào đây, VD:&#10;01/12/2026 10:15:20&#9;NAP KIAQB chuyen tien&#9;+3.500.000&#9;12.345.678&#10;2026-12-01 3500000 NAP KIAQB" required></textarea>';
            echo '<div class="row" style="margin-top:8px"><button class="btn sec">Đọc sao kê</button><span class="muted small">Mỗi giao dịch 1 dòng, có ngày + số tiền; dòng tiêu đề và dòng tiền ra (số âm / "-") tự bỏ qua. Bước sau xem trước rồi mới ghi.</span></div></form>';
        }
        echo '</div>';
    }

    /* ---------- Chốt sổ (1.4.1) ---------- */

    private static function tab_closing() {
        $clients = TNAR_DB::clients();
        $now = current_time('Y-m');
        $prev = date('Y-m', strtotime($now . '-01 -1 month'));
        $m = isset($_GET['m']) ? sanitize_text_field(wp_unslash($_GET['m'])) : '';
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) || $m >= $now) $m = $prev;
        $months = array();
        for ($i = 1; $i <= 24; $i++) $months[] = date('Y-m', strtotime($now . '-01 -' . $i . ' month'));
        $ml = mb_strtolower(self::vn_month($m));
        echo '<h1>Chốt sổ tháng</h1>';
        echo '<div class="card"><p style="margin-top:0">Chốt sổ = khoá số liệu của tháng đã kết thúc (chi phí, phí DV, VAT, phải thu, tiền chuyển, số dư cuối). Sau khi chốt: đổi phí/VAT ở Cài đặt hay phí của khách <b>không làm đổi</b> tháng đã chốt; nếu Facebook/Google cập nhật lại chi phí hoặc có khoản tiền ghi thêm vào tháng đã chốt thì phần chênh lệch hiện thành dòng <b>"Điều chỉnh tháng X"</b> ở tháng chưa chốt kế tiếp (trên bảng tính và báo cáo của khách). Chốt tháng X cũng chốt luôn các tháng trước đó chưa chốt.</p>';
        echo '<form method="get" action="' . esc_url(self::url()) . '" class="row" style="margin-bottom:12px">';
        if (!get_option('permalink_structure')) echo '<input type="hidden" name="tnar_manage" value="1">';
        echo '<input type="hidden" name="tab" value="closing"><b>Xem tháng</b><select name="m" onchange="this.form.submit()">';
        foreach ($months as $x) echo '<option value="' . esc_attr($x) . '" ' . selected($m, $x, false) . '>' . self::e(self::vn_month($x)) . ($x === $prev ? ' (tháng trước)' : '') . '</option>';
        echo '</select><noscript><button class="btn sm sec">Xem</button></noscript></form>';
        echo '<div class="row"><form method="post" class="row" action="' . esc_url(self::url()) . '" onsubmit="var s=this.client_id;return confirm(\'Chốt sổ tới hết ' . esc_js($ml) . ' cho \'+s.options[s.selectedIndex].text+\'?\')">' . self::hidden('close_month', array('month' => $m));
        echo '<select name="client_id"><option value="0">Tất cả khách</option>' . self::client_options($clients) . '</select><button class="btn">Chốt ' . self::e($ml) . '</button></form>';
        echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Mở chốt ' . esc_js($ml) . ' (và các tháng sau đó) cho MỌI khách? Các tháng này sẽ tính lại theo số hiện tại.\')">' . self::hidden('reopen_month', array('month' => $m, 'client_id' => 0)) . '<button class="btn del">Mở chốt ' . self::e($ml) . ' – mọi khách</button></form></div></div>';

        echo '<div class="card" style="padding:0;overflow-x:auto"><table><thead><tr><th>Khách</th><th>Đã chốt tới</th><th>' . self::e(self::vn_month($m)) . '</th><th class="num">Phải thu</th><th class="num">Đã chuyển</th><th class="num">Dư cuối tháng</th><th class="num">Lệch so với số chốt</th><th></th></tr></thead><tbody>';
        if (!$clients) echo '<tr><td colspan="8" class="muted">Chưa có khách.</td></tr>';
        $s = tnar_settings(); $today = current_time('Y-m-d');
        foreach ($clients as $c) {
            $closings = TNAR_DB::closings($c['id']);
            $last = $closings ? max(array_keys($closings)) : '';
            echo '<tr><td><b>' . self::e($c['name']) . '</b> <span class="muted small">' . self::e(TNAR_DB::pay_code($c)) . '</span></td><td>' . ($last ? self::e(self::vn_month($last)) : '<span class="muted">chưa chốt</span>') . '</td>';
            if ($c['start_month'] > $m) { echo '<td colspan="5" class="muted small">Bắt đầu tính từ ' . self::e(mb_strtolower(self::vn_month($c['start_month']))) . '</td><td></td></tr>'; continue; }
            $L = TNAR_DB::ledger($c, $now, $closings);
            $row = $L[$m] ?? null;
            if (!$row) { echo '<td colspan="5"></td><td></td></tr>'; continue; }
            $k = $closings[$m] ?? null;
            echo '<td>' . ($k ? '<span class="tagc lock">Đã chốt</span> <span class="muted small">' . self::e(date('H:i d/m/Y', strtotime($k['closed_at']))) . ($k['closed_by'] ? ' · ' . self::e($k['closed_by']) : '') . '</span>' : '<span class="tagc">Chưa chốt – tạm tính</span>') . '</td>';
            $why = TNAR_Calc::fee_zero_reason($row, $k ? TNAR_Calc::closing_params($k, $c, $s)[0] : $c, $m); // 1.5.2
            echo '<td class="num">' . self::money($row['total']) . ($row['adj'] ? '<div class="small muted">gồm đ.chỉnh ' . self::money($row['adj']) . '</div>' : '') . ($why !== '' ? '<div class="small muted">phí DV 0 đ – ' . self::e($why) . '</div>' : '') . '</td><td class="num">' . self::money($row['paid']) . '</td><td class="num ' . ($row['closing'] < 0 ? 'neg' : '') . '">' . self::money($row['closing']) . '</td>';
            $lech = '';
            if ($k) {
                $d = $row['drift']; $tot = $d['charge'] - $d['paid'] - $d['open'];
                if ($tot === 0) $lech = '<span class="pos">Khớp</span>';
                else {
                    $parts = array();
                    if ($d['charge']) $parts[] = 'chi phí/phí ' . ($d['charge'] > 0 ? '+' : '') . self::money($d['charge']);
                    if ($d['paid']) $parts[] = 'tiền ghi thêm ' . ($d['paid'] > 0 ? '+' : '') . self::money($d['paid']);
                    if ($d['open']) $parts[] = 'dư đầu ' . ($d['open'] > 0 ? '+' : '') . self::money($d['open']);
                    $lech = '<b class="' . ($tot > 0 ? 'neg' : 'pos') . '">' . ($tot > 0 ? '+' : '') . self::money($tot) . '</b><div class="small muted">' . self::e(implode('; ', $parts)) . ' → vào dòng điều chỉnh tháng chưa chốt kế tiếp</div>';
                }
            }
            echo '<td class="num">' . ($lech ?: '<span class="muted">—</span>') . '</td><td style="white-space:nowrap">';
            if ($k) echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Mở chốt ' . esc_js($ml) . ' (và các tháng sau đó) của ' . esc_js($c['name']) . '?\')">' . self::hidden('reopen_month', array('month' => $m, 'client_id' => (int) $c['id'])) . '<button class="btn sm del">Mở chốt</button></form>';
            else echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Chốt sổ tới hết ' . esc_js($ml) . ' cho ' . esc_js($c['name']) . '?\')">' . self::hidden('close_month', array('month' => $m, 'client_id' => (int) $c['id'])) . '<button class="btn sm">Chốt</button></form>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<p class="muted small">Lệch so với số chốt = (phải thu tính lại theo chi phí mới, với phí/VAT lúc chốt) − phải thu đã chốt − tiền chuyển ghi thêm vào tháng đó sau khi chốt. Số dương: khách phải trả thêm; số âm: trả lại khách. "Mở chốt" xoá số đã chốt của tháng đó và các tháng sau → tính lại theo số hiện tại.</p>';
    }

    /* ---------- Cài đặt ---------- */

    /* ---------- Zalo (1.5.0) ---------- */

    private static function tab_zalo() {
        $s = tnar_settings();
        $bot = TNAR_Zalo::bot();
        $conn = TNAR_Zalo::connected($s);
        $tok = TNAR_Zalo::token($s);
        $clients = TNAR_DB::clients();
        $names = array();
        foreach ($clients as $c) $names[(int) $c['id']] = $c;
        echo '<h1>Thông báo Zalo</h1>';

        // --- Trạng thái + đăng ký admin
        $cnt = TNAR_Zalo::month_count(); $lim = TNAR_Zalo::FREE_MSGS; $pct = min(100, round($cnt / $lim * 100));
        $use = TNAR_Zalo::usage_counts();
        echo '<div class="grid2"><div class="card"><h2>Kết nối</h2>';
        if ($conn) echo '<p style="margin-top:0"><span class="pos"><b>● Đã kết nối:</b></span> ' . self::e($bot['name'] ?: $bot['id']) . ($bot['account'] ? ' <span class="muted">(' . self::e($bot['account']) . ')</span>' : '') . ' <span class="muted small">· token ' . self::e(TNAR_Zalo::mask($tok)) . ' · ' . self::e($bot['time'] ?? '') . '</span></p>';
        elseif ($tok !== '') echo '<p style="margin-top:0" class="neg">● Đã có token (' . self::e(TNAR_Zalo::mask($tok)) . ') nhưng chưa kết nối được' . (!empty($bot['error']) ? ': ' . self::e($bot['error']) : '') . '. Bấm "Kết nối" hoặc dán token mới.</p>';
        else echo '<p style="margin-top:0" class="muted">● Chưa có token. Tạo bot: app Zalo → <b>Zalo Bot Manager</b> → <b>Tạo bot</b> → copy token, dán vào ô Token bên dưới.</p>';
        $wh = get_option('tnar_zalo_webhook'); $wi = get_option('tnar_zalo_whinfo'); $last = get_option('tnar_zalo_last_hook');
        echo '<p class="small" style="margin:6px 0"><b>Webhook:</b> <span class="code">' . self::e(rest_url('tnar/v1/zalo')) . '</span>' . (is_array($wh) ? ' <span class="pos">đã đặt ' . self::e($wh['time']) . '</span>' : ' <span class="muted">chưa đặt</span>') . '</p>';
        if (is_array($wi)) {
            echo '<p class="small muted" style="margin:4px 0">Kiểm tra lúc ' . self::e($wi['time']) . ': ' . ($wi['ok'] ? '' : '<span class="neg">' . self::e($wi['error']) . '</span>');
            foreach ($wi['data'] as $k => $v) echo '<br>' . self::e($k) . ': <b>' . self::e($v) . '</b>';
            echo '</p>';
        }
        echo '<p class="small muted" style="margin:4px 0">Tin nhận gần nhất từ Zalo: ' . ($last ? self::e($last) : 'chưa có') . '</p>';
        echo '<div class="row" style="margin-top:10px">';
        echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_connect') . '<button class="btn sm"' . ($tok === '' ? ' disabled' : '') . '>Kết nối</button></form>';
        echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_info') . '<button class="btn sm sec"' . ($tok === '' ? ' disabled' : '') . '>Kiểm tra webhook</button></form>';
        echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_test') . '<button class="btn sm sec"' . ($conn ? '' : ' disabled') . '>Gửi tin thử cho admin</button></form></div>';
        echo '<p style="margin:14px 0 0"><b>Tin đã gửi tháng ' . self::e(current_time('m/Y')) . ':</b> ' . self::money($cnt) . ' / ' . self::money($lim) . (!empty($s['zalo_paid']) ? ' <span class="muted small">(đã nâng gói – không chặn)</span>' : '') . '</p><div class="meter' . ($pct >= 90 ? ' hot' : '') . '"><i style="width:' . (int) $pct . '%"></i></div>';
        $qn = TNAR_Zalo::queue_count();
        if ($qn) echo '<p class="small muted" style="margin:4px 0">Đang chờ gửi (chạy nền): <b>' . (int) $qn . '</b> việc. Nếu số này không giảm sau vài phút: hosting chặn gọi vòng về chính site – bật Cron thật (wp-cron.php) để gửi.</p>';
        if ($pct >= 90) echo '<div class="msg warn" style="margin:6px 0">Sắp hết ' . self::money($lim) . ' tin/tháng của gói Free. Hết hạn mức thì tin chuyển sang email dự phòng.</div>';
        echo '<p class="small muted" style="margin:4px 0">Người dùng đã đăng ký: ' . $use['users'] . '/' . TNAR_Zalo::FREE_USERS . ' · Nhóm: ' . $use['groups'] . '/' . TNAR_Zalo::FREE_GROUPS . ' (gói Free; nhóm đang beta)' . ($use['users'] >= TNAR_Zalo::FREE_USERS - 5 || $use['groups'] > TNAR_Zalo::FREE_GROUPS ? ' <span class="neg">– gần/vượt giới hạn</span>' : '') . '</p>';
        echo '</div>';

        $code = TNAR_Zalo::admin_code();
        $admins = array_values(array_filter(TNAR_Zalo::all_subs(), function ($x) { return $x['client_id'] === null; }));
        echo '<div class="card"><h2>Người nhận của admin</h2><p style="margin-top:0">Mở bot trên Zalo (hoặc trong nhóm có bot) và nhắn:</p><p><span class="code" style="font-size:16px;font-weight:700">DK ADMIN ' . self::e($code) . '</span> <a href="#" class="small" onclick="return tnarCopy(\'' . esc_js('DK ADMIN ' . $code) . '\',this)">Copy</a></p>';
        echo '<p class="small muted">Admin nhận cảnh báo ngân sách của mọi khách' . (!empty($s['zalo_t_stale']) ? ' và báo dữ liệu ngừng cập nhật' : '') . '. Đã nhận Zalo thì không gửi email cho admin nữa (email chỉ dự phòng khi Zalo lỗi).</p>';
        self::zalo_sub_rows($admins, null, false);
        echo '<form method="post" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Tạo mã mới? Mã cũ không dùng để đăng ký được nữa (người đã đăng ký vẫn giữ).\')" style="margin-top:10px">' . self::hidden('zalo_admin_code') . '<button class="btn sm sec">Tạo mã DK ADMIN mới</button></form></div></div>';

        // --- Chờ gán
        $pend = TNAR_Zalo::pending();
        echo '<div class="card' . ($pend ? ' zpend' : '') . '"><h2>Chờ gán' . ($pend ? ' <span class="badge">' . count($pend) . '</span>' : '') . '</h2>';
        if (!$pend) echo '<p class="muted" style="margin:0">Không có tin nào chờ gán. Tin nhắn bot không khớp mã DK (hoặc thiếu số xác thực) sẽ hiện ở đây để gán tay.</p>';
        else {
            $map = TNAR_DB::pay_codes();
            echo '<table><thead><tr><th>Thời gian</th><th>Người / nhóm</th><th>Nội dung</th><th>Gợi ý</th><th>Gán cho</th></tr></thead><tbody>';
            foreach ($pend as $x) {
                $cmd = TNAR_Zalo::parse_command($x['last_text']);
                $sug = 0;
                if ($cmd && $cmd['cmd'] === 'dk' && isset($map[$cmd['code']]) && count($map[$cmd['code']]) === 1) $sug = (int) $map[$cmd['code']][0];
                echo '<tr><td class="small">' . self::e(date('H:i d/m/Y', strtotime($x['last_msg_at'] ?: $x['created_at']))) . '</td><td><b>' . self::e($x['display_name'] ?: '(không tên)') . '</b>' . ($x['kind'] === 'group' ? ' <span class="zs grp">Nhóm</span>' : '') . '<div class="muted small">' . self::e($x['chat_id']) . '</div></td><td>' . self::e($x['last_text']) . '</td>';
                echo '<td class="sug">' . ($sug && isset($names[$sug]) ? self::e(self::client_label($names[$sug])) : ($cmd && $cmd['cmd'] === 'admin' ? 'Admin (sai mã)' : '<span class="muted">—</span>')) . '</td>';
                echo '<td><form method="post" class="row" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_assign', array('sub' => (int) $x['id'])) . '<select name="target" class="sel"><option value="">— Chọn khách —</option><option value="admin">Admin (mình)</option>' . self::client_options($clients, $sug) . '</select><button class="btn sm">Gán</button></form>';
                echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_ignore', array('sub' => (int) $x['id'])) . '<button class="btn sm sec rm">Bỏ qua</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';

        // --- Người nhận theo khách
        $by = array();
        foreach (TNAR_Zalo::all_subs() as $x) if ($x['client_id'] !== null) $by[(int) $x['client_id']][] = $x;
        echo '<div class="card"><h2>Người nhận theo khách</h2>';
        echo '<table><thead><tr><th>Khách</th><th>Tin đăng ký (khách nhắn bot)</th><th>Người nhận Zalo</th></tr></thead><tbody>';
        if (!$clients) echo '<tr><td colspan="3" class="muted">Chưa có khách.</td></tr>';
        foreach ($clients as $c) {
            if (empty($c['active']) && empty($by[(int) $c['id']])) continue;
            $dk = TNAR_Zalo::dk_text($c, $s);
            echo '<tr><td><a href="' . esc_url(self::url(array('tab' => 'clients', 'edit' => $c['id']))) . '"><b>' . self::e($c['name']) . '</b></a>' . (empty($c['active']) ? ' <span class="muted small">tạm tắt</span>' : '') . '</td><td><span class="code nw">' . self::e($dk) . '</span> <a href="#" class="small" onclick="return tnarCopy(\'' . esc_js($dk) . '\',this)">Copy</a></td><td>';
            if (empty($by[(int) $c['id']])) echo '<span class="muted">Chưa có' . (!empty($s['zalo_email_fallback']) ? ' – dùng email' : '') . '</span>';
            else self::zalo_sub_rows($by[(int) $c['id']], $c, true);
            echo '</td></tr>';
        }
        // người nhận của khách đã xoá (phòng hờ)
        foreach ($by as $cid => $list) if (!isset($names[$cid])) { echo '<tr><td class="muted">Khách #' . (int) $cid . ' (đã xoá)</td><td></td><td>'; self::zalo_sub_rows($list, null, true); echo '</td></tr>'; }
        echo '</tbody></table><p class="small muted" style="margin:10px 0 0">Khách mở trang báo cáo → nút <b>Nhận thông báo qua Zalo</b> → mở bot, gửi tin DK. Thêm bot vào nhóm Zalo (qua link chia sẻ nhóm) rồi nhắn tin DK trong nhóm để cả nhóm nhận. Một khách có thể có nhiều người/nhóm nhận. Người nhận nhắn <b>HUY</b> để dừng.</p></div>';

        // --- Cài đặt Zalo
        echo '<div class="card"><h2>Cài đặt Zalo</h2><form method="post" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_save') . '<div class="form">';
        echo '<label>Token bot</label><div><input type="password" name="zalo_token" class="w-full" autocomplete="new-password" placeholder="' . esc_attr($tok !== '' ? 'Đã lưu token (' . TNAR_Zalo::mask($tok) . ') – để trống nếu không đổi' : 'Dán token bot vào đây') . '">'
            . ($tok !== '' ? ' <label class="small"><input type="checkbox" name="zalo_token_clear" value="1"> Xoá token (ngừng gửi Zalo)</label>' : '')
            . '<div class="hint">App Zalo → <b>Zalo Bot Manager</b> → chọn bot → <b>Reset token</b> → copy token mới dán vào đây → Lưu (tự kết nối và đặt webhook). Token không hiện lại trên trang, chỉ 4 ký tự cuối.</div></div>';
        echo '<label>Link mở bot</label><div><input type="text" name="zalo_bot_link" class="w-full" value="' . esc_attr($s['zalo_bot_link']) . '" placeholder="' . esc_attr(TNAR_Zalo::bot_link($s) ?: 'VD https://zalo.me/…') . '"><div class="hint">Để trống = dùng link lấy từ Zalo khi kết nối (nếu có). Không có link thì trang khách hướng dẫn tìm bot theo tên "' . self::e(TNAR_Zalo::bot_name() ?: 'tên bot') . '".</div></div>';
        $tg = function ($k, $label, $hint = '') use ($s) { return '<div><label><input type="checkbox" name="' . esc_attr($k) . '" value="1" ' . checked(!empty($s[$k]), true, false) . '> ' . $label . '</label>' . ($hint ? '<div class="hint" style="margin:0 0 6px 22px">' . $hint . '</div>' : '') . '</div>'; };
        echo '<label>Loại tin gửi</label><div>';
        echo $tg('zalo_t_budget', '<b>Sắp hết ngân sách</b> – khách + admin', 'Dùng điều kiện của cảnh báo email (dưới số ngày đặt ở từng khách, tối đa 1 lần/ngày, trong khung giờ ở tab Cài đặt). Gửi khách khi khách bật "Gửi cả cho khách".');
        echo '<div style="margin:-2px 0 8px 22px">' . $tg('zalo_budget_qr', 'Gửi kèm ảnh mã QR (sendPhoto)', 'Thêm 1 tin ảnh mỗi người nhận – tốn hạn mức gấp đôi.') . '</div>';
        echo $tg('zalo_t_payment', '<b>Xác nhận đã nhận tiền</b> – gửi khách khi có khoản mới (nhập tay, SePay, sao kê)', 'Không gửi khi sửa/xoá khoản.');
        echo '<div style="margin:-2px 0 8px 22px">' . $tg('zalo_skip_old', 'Không gửi khoản có ngày cũ hơn ' . TNAR_Zalo::OLD_DAYS . ' ngày (dán sao kê lùi ngày)') . '</div>';
        echo $tg('zalo_t_monthly', '<b>Tổng kết tháng</b> – chi phí FB/Google, phí, VAT, kết quả, giá/KQ, số dư cuối');
        echo '<div style="margin:-2px 0 8px 22px" class="row"><label><input type="radio" name="zalo_monthly_when" value="closed" ' . checked($s['zalo_monthly_when'] !== 'day1', true, false) . '> sau khi chốt sổ tháng</label><label><input type="radio" name="zalo_monthly_when" value="day1" ' . checked($s['zalo_monthly_when'], 'day1', false) . '> từ ngày 1 (tạm tính)</label></div>';
        echo $tg('zalo_t_stale', '<b>Dữ liệu ngừng cập nhật / token lỗi</b> – chỉ gửi admin');
        echo '</div>';
        echo '<label>Đăng ký an toàn</label><div>' . $tg('zalo_strict', 'Tin DK phải kèm số xác thực 6 chữ số (khuyên dùng)', 'Mã khách (VD KH12) dễ đoán: người lạ nhắn "DK KH12" có thể xem số dư của khách. Bật: tin DK trên trang báo cáo có thêm dãy số riêng của khách; nhắn thiếu/sai số → vào Chờ gán để mình duyệt.') . '</div>';
        echo '<label>Email dự phòng</label><div>' . $tg('zalo_email_fallback', 'Gửi email cho khách khi Zalo lỗi hoặc khách chưa đăng ký Zalo', 'Áp dụng cho xác nhận nhận tiền và tổng kết tháng. Cảnh báo ngân sách vẫn gửi email như cũ cho khách chưa đăng ký Zalo.') . '</div>';
        echo '<label>Gói bot</label><div>' . $tg('zalo_paid', 'Đã nâng gói trả phí (không tự chặn khi đủ ' . self::money(TNAR_Zalo::FREE_MSGS) . ' tin/tháng)') . '</div>';
        echo '<label>Ký tên cuối tin</label><div><input type="text" name="zalo_sign" class="w-m" value="' . esc_attr($s['zalo_sign']) . '"></div>';
        echo '<div></div><div><button class="btn">Lưu cài đặt Zalo</button></div></div></form></div>';

        self::zalo_tpl_card($clients, $s);

        // --- Nhật ký gửi
        $types = array('budget' => 'Ngân sách', 'budget_qr' => 'Ảnh QR', 'payment' => 'Nhận tiền', 'monthly' => 'Tổng kết', 'stale' => 'Dữ liệu cũ', 'reply' => 'Trả lời', 'test' => 'Tin thử');
        echo '<div class="card"><h2>Nhật ký gửi Zalo <small class="muted" style="font-weight:400">(50 tin gần nhất)</small></h2><div style="max-height:460px;overflow:auto"><table class="log"><thead><tr><th>Thời gian</th><th>Người nhận</th><th>Khách</th><th>Loại</th><th>Kết quả</th></tr></thead><tbody>';
        $rows = TNAR_Zalo::log_rows(50);
        if (!$rows) echo '<tr><td colspan="5" class="muted">Chưa gửi tin nào.</td></tr>';
        foreach ($rows as $r) {
            echo '<tr><td class="small">' . self::e(date('H:i d/m/Y', strtotime($r['created_at']))) . '</td><td>' . self::e($r['display_name'] ?: $r['chat_id']) . '</td><td>' . self::e((int) $r['client_id'] && isset($names[(int) $r['client_id']]) ? $names[(int) $r['client_id']]['name'] : ((int) $r['client_id'] ? '#' . $r['client_id'] : '—')) . '</td><td>' . self::e($types[$r['type']] ?? $r['type']) . '</td><td>' . ($r['ok'] ? '<span class="zs on">OK</span>' : '<span class="zs err">Lỗi</span> <span class="small">' . self::e(trim($r['err_code'] . ' ' . $r['err_msg'])) . '</span>') . '</td></tr>';
        }
        echo '</tbody></table></div></div>';

        $unk = get_option('tnar_zalo_unknown');
        if (is_array($unk) && $unk) {
            echo '<div class="card"><details><summary><b>Payload webhook lạ (' . count($unk) . ')</b> <span class="muted small">– dữ liệu Zalo gửi tới mà plugin chưa đọc được, dùng để chỉnh bộ đọc</span></summary>';
            foreach ($unk as $u) echo '<p class="small" style="margin:8px 0 0"><b>' . self::e($u['time']) . '</b> – ' . self::e($u['why']) . '</p><pre>' . self::e($u['raw']) . '</pre>';
            echo '</details></div>';
        }
    }

    /** 1.5.1: Mẫu nội dung tin (một mẫu chung cho mọi khách; email dự phòng dùng chung nội dung) */
    private static function zalo_tpl_card($clients, $s) {
        $defs = TNAR_Tpl::defs(); $help = TNAR_Tpl::var_help();
        $pv = isset($_GET['pv']) ? (int) $_GET['pv'] : 0;
        $active = array_values(array_filter($clients, function ($c) { return !empty($c['active']); }));
        if (!$pv && $active) $pv = (int) $active[0]['id'];
        $nc = 0; foreach ($defs as $k => $d) if (TNAR_Tpl::is_custom($k)) $nc++;
        echo '<div class="card" id="tnar-tpl"><h2>Mẫu nội dung tin' . ($nc ? ' <span class="zs on">' . (int) $nc . ' ô đã sửa</span>' : ' <span class="zs off">đang dùng mẫu gốc</span>') . '</h2>';
        echo '<p class="small muted" style="margin-top:0">Một mẫu chung cho mọi khách. Bấm vào biến <code>{…}</code> để chèn vào chỗ con trỏ. Dòng có biến mà mọi biến trong dòng đều rỗng sẽ tự bỏ (VD chưa nhập số TK thì bỏ dòng "Chuyển khoản"; không nợ thì bỏ dòng "Đang nợ"). Email dự phòng dùng <b>đúng nội dung này</b>, tiêu đề email có ô riêng. Ô để trống = dùng mẫu gốc. Tổng kết tháng và báo dữ liệu lỗi giữ nội dung mặc định.</p>';
        echo '<form method="post" id="tnar-tpl-f" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_tpl_save');
        echo '<div class="row tpl-pick"><label for="tnar-tpl-c"><b>Xem trước với số thật của khách:</b></label><select name="client" id="tnar-tpl-c" class="sel">';
        if (!$clients) echo '<option value="0">(chưa có khách – dùng khách mẫu)</option>';
        echo self::client_options($clients, $pv) . '</select></div>';
        $cur = '';
        foreach ($defs as $k => $d) {
            if ($d['group'] !== $cur) {
                if ($cur !== '') echo '</div></details>';
                $cur = $d['group'];
                echo '<details class="tplg"' . ($cur === 'budget' ? ' open' : '') . '><summary>' . self::e(TNAR_Tpl::groups()[$cur]) . '</summary><div class="tplb">';
                if ($cur === 'admin') echo '<p class="small muted" style="margin:0 0 8px">Mỗi lượt kiểm tra (mỗi giờ) gộp mọi khách cần cảnh báo vào <b>1 tin</b>: phần đầu/cuối ở ô thứ nhất, danh sách khách thay vào <code>{danh_sach}</code>, mỗi khách theo ô "Mỗi khách". Quá ' . TNAR_Tpl::MAX_LEN . ' ký tự thì tự tách nhiều tin. Xem trước dùng khách đã chọn + tối đa 2 khách khác.</p>';
                if ($cur === 'reply') echo '<p class="small muted" style="margin:0 0 8px"><code>{nguoi_nhan}</code> tự đổi thành "anh/chị" khi nhắn riêng hoặc "nhóm này" khi nhắn trong nhóm Zalo. Đang ' . (!empty($s['zalo_strict']) ? '<b>BẬT</b>' : '<b>TẮT</b>') . ' "Đăng ký an toàn".</p>';
            }
            $val = TNAR_Tpl::is_custom($k) ? TNAR_Tpl::get($k) : $d['def'];
            $custom = TNAR_Tpl::is_custom($k);
            echo '<div class="tpl" data-key="' . esc_attr($k) . '"><div class="tplh"><label for="tpl-' . esc_attr($k) . '">' . self::e($d['label']) . '</label><span class="zs ' . ($custom ? 'on">đã sửa' : 'off">mẫu gốc') . '</span></div>';
            if ($d['type'] === 'subject') echo '<input type="text" id="tpl-' . esc_attr($k) . '" name="tpl[' . esc_attr($k) . ']" class="tpli" maxlength="' . TNAR_Tpl::MAX_SUBJ . '" value="' . esc_attr($val) . '">';
            else echo '<textarea id="tpl-' . esc_attr($k) . '" name="tpl[' . esc_attr($k) . ']" class="tpli" rows="' . (int) $d['rows'] . '" maxlength="' . TNAR_Tpl::MAX_RAW . '">' . esc_textarea($val) . '</textarea>';
            echo '<div class="vars">';
            foreach ($d['vars'] as $v) echo '<button type="button" class="vchip" data-v="' . esc_attr('{' . $v . '}') . '" title="' . esc_attr($help[$v] ?? '') . '">{' . self::e($v) . '}</button>';
            echo '</div><div class="row tpla"><button type="button" class="btn sm sec" data-act="preview">Xem trước</button><button type="button" class="btn sm sec" data-act="test">' . ($d['type'] === 'subject' ? 'Gửi email thử cho tôi' : 'Gửi thử cho tôi') . '</button><button type="button" class="btn sm sec rm" data-act="reset">Khôi phục mẫu gốc</button><span class="small muted tpls" aria-live="polite"></span></div>';
            echo '<div class="tplpv" hidden><div class="small muted tplpm"></div><div class="tplsub"></div><pre class="tplout"></pre><ul class="tplw"></ul></div></div>';
        }
        if ($cur !== '') echo '</div></details>';
        echo '<div class="row" style="margin-top:12px"><button class="btn">Lưu mẫu tin</button><span class="small muted">Lưu: cảnh báo biến gõ sai, chặn ô dài quá ' . TNAR_Tpl::MAX_LEN . ' ký tự sau khi điền thử.</span></div></form>';
        $defv = array(); foreach ($defs as $k => $d) $defv[$k] = $d['def'];
        echo '<script>(function(){var D=' . wp_json_encode($defv, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ',f=document.getElementById("tnar-tpl-f");if(!f)return;var dirty=false;'
            . 'if(location.hash==="#tnar-tpl"){var m=document.querySelector(".wrap>.msg");if(m){var cp=m.cloneNode(true);f.parentNode.insertBefore(cp,f)}}'
            . 'function fit(t){if(t.tagName!=="TEXTAREA"||!t.offsetParent)return;t.style.height="auto";t.style.height=Math.min(t.scrollHeight+2,600)+"px"}'
            . 'function fitAll(){f.querySelectorAll("textarea.tpli").forEach(fit)}fitAll();window.addEventListener("resize",fitAll);f.querySelectorAll("details").forEach(function(d){d.addEventListener("toggle",fitAll)});'
            . 'f.addEventListener("input",function(e){if(e.target.classList.contains("tpli")){dirty=true;fit(e.target)}});f.addEventListener("submit",function(){dirty=false});'
            . 'window.addEventListener("beforeunload",function(e){if(dirty){e.preventDefault();e.returnValue=""}});'
            . 'function ins(el,t){el.focus();var a=el.selectionStart,b=el.selectionEnd;if(typeof a!=="number"){el.value+=t}else if(el.setRangeText){el.setRangeText(t,a,b,"end")}else{el.value=el.value.slice(0,a)+t+el.value.slice(b);el.selectionStart=el.selectionEnd=a+t.length}dirty=true;el.dispatchEvent(new Event("input",{bubbles:true}))}'
            . 'f.addEventListener("click",function(e){var c=e.target.closest(".vchip");if(c){e.preventDefault();ins(c.closest(".tpl").querySelector(".tpli"),c.getAttribute("data-v"));return}'
            . 'var b=e.target.closest("[data-act]");if(!b)return;e.preventDefault();var box=b.closest(".tpl"),k=box.getAttribute("data-key"),el=box.querySelector(".tpli"),st=box.querySelector(".tpls"),act=b.getAttribute("data-act");'
            . 'if(act==="reset"){if(el.value!==D[k]&&!confirm("Điền lại mẫu gốc cho ô này? (bấm Lưu mẫu tin để áp dụng)"))return;el.value=D[k];dirty=true;fit(el);st.textContent="Đã điền mẫu gốc – bấm Lưu mẫu tin để áp dụng.";return}'
            . 'if(act==="test"&&!confirm("Gửi thử nội dung đang soạn (điền số của khách đã chọn) cho mình?"))return;'
            . 'var fd=new FormData(f);fd.set("do",act==="test"?"zalo_tpl_test":"zalo_tpl_preview");fd.set("key",k);b.disabled=true;st.textContent=act==="test"?"Đang gửi…":"Đang dựng…";'
            . 'fetch(f.getAttribute("action"),{method:"POST",body:fd,credentials:"same-origin",headers:{"Accept":"application/json"}}).then(function(r){return r.json()}).then(function(j){b.disabled=false;'
            . 'if(act==="test"||!j.ok){st.textContent=j.msg||"Lỗi";st.className="small tpls "+(j.ok?"pos":"neg");return}st.textContent="";st.className="small muted tpls";'
            . 'var pv=box.querySelector(".tplpv");pv.hidden=false;pv.querySelector(".tplpm").textContent="Xem trước (không gửi) – khách "+j.client+" · "+j.len+"/"+j.max+" ký tự"+(j.parts>1?" · "+j.parts+" tin":"");'
            . 'var sb=pv.querySelector(".tplsub");sb.textContent=j.subject?"Tiêu đề email: "+j.subject:"";sb.hidden=!j.subject;pv.querySelector(".tplout").textContent=j.text;var ul=pv.querySelector(".tplw");ul.textContent="";'
            . '(j.warn||[]).forEach(function(w){var li=document.createElement("li");li.textContent=w;ul.appendChild(li)});pv.querySelector(".tplpm").className="small tplpm "+(j.len>j.max&&k.indexOf("admin")<0?"neg":"muted")'
            . '}).catch(function(){b.disabled=false;st.textContent="Không gọi được máy chủ (hết phiên? tải lại trang).";st.className="small tpls neg"})});})();</script>';
        echo '</div>';
    }

    /** Danh sách người nhận (admin hoặc 1 khách) kèm nút tắt/bật/xoá */
    private static function zalo_sub_rows($list, $client, $compact) {
        if (!$list) { echo '<p class="muted small" style="margin:0">Chưa có người nhận.</p>'; return; }
        foreach ($list as $x) {
            $st = $x['status'] === 'active' ? '<span class="zs on">Đang nhận</span>' : (strpos((string) $x['err'], 'auto:') === 0 ? '<span class="zs err" title="' . esc_attr(substr($x['err'], 5)) . '">Không gửi được</span>' : ($x['err'] === 'huy' ? '<span class="zs off">Đã nhắn HUY</span>' : '<span class="zs off">Đã tắt</span>'));
            echo '<div class="row" style="gap:6px;margin:3px 0"><b>' . self::e($x['display_name'] ?: '(không tên)') . '</b>' . ($x['kind'] === 'group' ? '<span class="zs grp">Nhóm</span>' : '') . $st
                . '<span class="muted small">từ ' . self::e(date('d/m/Y', strtotime($x['created_at']))) . ($x['last_msg_at'] ? ' · nhắn cuối ' . self::e(date('d/m H:i', strtotime($x['last_msg_at']))) : '') . '</span>';
            if (strpos((string) $x['err'], 'auto:') === 0) echo '<span class="small neg">' . self::e(substr($x['err'], 5)) . '</span>';
            echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('zalo_toggle', array('sub' => (int) $x['id'])) . '<button class="btn sm sec">' . ($x['status'] === 'active' ? 'Tắt' : 'Bật') . '</button></form>';
            echo '<form method="post" class="inline" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Xoá người nhận này?\')">' . self::hidden('zalo_remove', array('sub' => (int) $x['id'])) . '<button class="btn sm del">Xoá</button></form></div>';
        }
    }

    private static function tab_settings() {
        $s = tnar_settings();
        echo '<h1>Cài đặt</h1>';
        echo '<div class="card"><form method="post" action="' . esc_url(self::url()) . '">' . self::hidden('save_settings') . '<div class="form">';
        echo '<h2 style="grid-column:1/-1;margin:0">Facebook</h2>';
        echo '<label>Token System User</label><div><input type="password" name="meta_token" class="w-full" autocomplete="new-password" placeholder="' . ($s['meta_token'] ? esc_attr('Đã lưu token (…' . substr($s['meta_token'], -4) . ') – để trống nếu không đổi') : 'Dán token vào đây') . '"><div class="hint">Business Settings → Người dùng hệ thống → Tạo mã (quyền <code>ads_read</code>, hết hạn: Không bao giờ).</div></div>';
        echo '<label></label><div><button type="submit" class="btn sm sec" form="tnar-chk-token">Kiểm tra token Facebook</button><div class="hint">Kiểm tra token đang lưu: còn hạn, có quyền <code>ads_read</code>, thấy bao nhiêu tài khoản quảng cáo.</div></div>';
        echo '<label>Phiên bản Graph API</label><div><input type="text" name="meta_version" class="w-s" value="' . esc_attr($s['meta_version']) . '"><div class="hint">Khi Facebook báo phiên bản hết hạn thì đổi lên số mới hơn.</div></div>';
        echo '<label>Mỗi giờ lấy lại số của</label><div><input type="number" name="meta_days_back" min="1" max="30" class="w-s" value="' . (int) $s['meta_days_back'] . '"> ngày gần nhất</div>';
        echo '<h2 style="grid-column:1/-1;margin:10px 0 0">Cách tính tiền</h2>';
        echo '<label>VAT</label><div><input type="number" step="0.1" name="vat_rate" class="w-s" value="' . esc_attr($s['vat_rate']) . '"> % <span class="muted small">tính trên chi phí quảng cáo (không tính trên phí dịch vụ)</span></div>';
        echo '<div></div><div class="hint" style="margin-top:-8px">Đổi VAT/phí chỉ áp dụng cho các tháng <b>chưa chốt sổ</b>; tháng đã chốt (tab Chốt sổ) giữ nguyên số đã chốt.</div>';
        echo '<label>Phí theo bậc</label><div class="row">Chi phí tháng dưới <input type="text" name="tier_threshold" class="w-m" value="' . esc_attr(self::money($s['tier_threshold'])) . '"> đ: <input type="number" step="0.1" name="fee_low" class="w-s" value="' . esc_attr($s['fee_low']) . '">% ; từ mức này trở lên: <input type="number" step="0.1" name="fee_high" class="w-s" value="' . esc_attr($s['fee_high']) . '">%</div>';
        echo '<h2 style="grid-column:1/-1;margin:10px 0 0">Cảnh báo email</h2>';
        echo '<label>Bật cảnh báo</label><div><label><input type="checkbox" name="alert_enabled" value="1" ' . checked($s['alert_enabled'], 1, false) . '> Gửi email khi số dư chỉ đủ chạy dưới số ngày đặt ở từng khách</label></div>';
        echo '<label>Email của mình</label><div><input type="email" name="admin_email" class="w-full" value="' . esc_attr($s['admin_email']) . '"></div>';
        echo '<label>Chỉ gửi trong khung giờ</label><div class="row"><input type="number" name="alert_hour_from" min="0" max="23" class="w-s" value="' . (int) $s['alert_hour_from'] . '">h đến <input type="number" name="alert_hour_to" min="1" max="24" class="w-s" value="' . (int) $s['alert_hour_to'] . '">h <span class="muted small">tối đa 1 email/khách/ngày</span></div>';
        echo '<label>Tự động cập nhật plugin</label><div><label><input type="checkbox" name="auto_update" value="1" ' . checked(!empty($s['auto_update']), true, false) . '> Tự cài bản mới khi có Release trên GitHub</label></div>';
        echo '<h2 style="grid-column:1/-1;margin:10px 0 0">Nạp tiền (mã QR VietQR trên trang báo cáo khách)</h2>';
        foreach (array(1, 2) as $i) {
            echo '<label>Tài khoản nhận ' . $i . ($i === 1 ? ' (mặc định)' : ' (tuỳ chọn)') . '</label><div><div class="bank"><select name="bank' . $i . '_bin"><option value="">— Ngân hàng —</option>';
            foreach (tnar_banks() as $bin => $bn) echo '<option value="' . esc_attr($bin) . '" ' . selected($s['bank' . $i . '_bin'], $bin, false) . '>' . self::e($bn) . '</option>';
            echo '</select><input type="text" name="bank' . $i . '_acc" inputmode="numeric" placeholder="Số tài khoản" value="' . esc_attr($s['bank' . $i . '_acc']) . '"><input type="text" name="bank' . $i . '_name" placeholder="Tên chủ TK (VD NGUYEN VAN A)" value="' . esc_attr($s['bank' . $i . '_name']) . '"></div></div>';
        }
        echo '<div></div><div class="hint" style="margin-top:-8px">Chưa chọn ngân hàng + số TK thì trang khách không hiện nút "Nạp tiền". Số TK chỉ giữ chữ số; tên chủ TK tự viết hoa không dấu. Có TK2 thì khách chuyển qua lại 2 ngân hàng; chọn TK riêng cho từng khách ở form khách.</div>';
        echo '<label>Số Zalo</label><div><input type="text" name="zalo_phone" class="w-m" inputmode="tel" value="' . esc_attr($s['zalo_phone']) . '" placeholder="VD 0912345678"> <span class="muted small">nút "Nhắn Zalo" trên trang khách</span></div>';
        echo '<label>Số gọi điện</label><div><input type="text" name="call_phone" class="w-m" inputmode="tel" value="' . esc_attr($s['call_phone']) . '" placeholder="VD 0912345678"> <span class="muted small">nút "Gọi"</span></div>';
        echo '<h2 style="grid-column:1/-1;margin:10px 0 0">Link báo cáo khách</h2>';
        echo '<label>Đường dẫn</label><div class="row">' . self::e(home_url('/')) . '<input type="text" name="report_slug" class="w-m" value="' . esc_attr($s['report_slug']) . '">/&lt;mã khách&gt;/</div>';
        echo '<div></div><div><button class="btn">Lưu cài đặt</button></div></div></form>';
        echo '<form method="post" id="tnar-chk-token" action="' . esc_url(self::url()) . '">' . self::hidden('check_token') . '</form></div>';

        echo '<div class="card"><h2>Thông báo qua Zalo Bot</h2><p style="margin:0">' . (TNAR_Zalo::connected($s) ? '<span class="pos">● Đã kết nối bot ' . self::e(TNAR_Zalo::bot_name()) . '</span>' : '<span class="muted">● Chưa kết nối</span>') . ' – token, loại tin, người nhận, nhật ký gửi ở <a href="' . esc_url(self::url(array('tab' => 'zalo'))) . '"><b>tab Zalo</b></a>.</p></div>';
        echo '<div class="grid2"><div class="card"><h2>Google Ads Script (MCC)</h2>';
        echo '<p>Dán 2 giá trị này vào đầu file <code>google-ads-script.js</code>:</p>';
        echo '<p><b>ENDPOINT</b><br><span class="code">' . self::e(rest_url('tnar/v1/google')) . '</span></p>';
        echo '<p><b>SECRET</b><br><span class="code">' . self::e($s['google_secret']) . '</span></p>';
        echo '<form method="post" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Script Google đang dùng khoá cũ sẽ bị từ chối cho tới khi bạn cập nhật khoá mới. Tiếp tục?\')">' . self::hidden('new_secret') . '<button class="btn sm sec">Tạo khoá mới</button></form></div>';

        echo '<div class="card"><h2>SePay – tự ghi tiền khách chuyển</h2>';
        echo '<p class="small" style="margin-top:0">SePay → <b>Tích hợp Webhooks</b> → Thêm webhook: chọn tài khoản ngân hàng, <b>chỉ chọn giao dịch tiền vào</b>, gọi tới URL dưới, Kiểu chứng thực <b>API Key</b>, dán khoá dưới.</p>';
        echo '<p><b>URL webhook</b><br><span class="code">' . self::e(rest_url('tnar/v1/sepay')) . '</span> <a href="#" class="small" onclick="return tnarCopy(\'' . esc_js(rest_url('tnar/v1/sepay')) . '\',this)">Copy</a></p>';
        echo '<p><b>API Key</b><br><span class="code">' . self::e($s['sepay_key']) . '</span> <a href="#" class="small" onclick="return tnarCopy(\'' . esc_js($s['sepay_key']) . '\',this)">Copy</a></p>';
        echo '<p class="muted small">Khách chuyển với nội dung <code>NAP MÃ</code> (mã khách đầu tiên, chưa có mã thì <code>NAP KH{số}</code>) → tự cộng vào tiền khách chuyển. Nội dung khác → vào mục "Chờ duyệt" ở tab Tiền khách chuyển.</p>';
        echo '<form method="post" action="' . esc_url(self::url()) . '" onsubmit="return confirm(\'Webhook SePay đang dùng khoá cũ sẽ bị từ chối cho tới khi bạn dán khoá mới. Tiếp tục?\')">' . self::hidden('new_sepay_key') . '<button class="btn sm sec">Tạo khoá mới</button></form></div>';
        echo '<div class="card"><h2>Đổi mật khẩu trang quản lý</h2><form method="post" action="' . esc_url(self::url()) . '">' . self::hidden('change_pass');
        echo '<div class="form" style="grid-template-columns:150px 1fr">';
        if (get_option('tnar_front_pass')) echo '<label>Mật khẩu hiện tại</label><div><input type="password" name="old_pw" autocomplete="current-password" required></div>';
        echo '<label>Mật khẩu mới</label><div><input type="password" name="new_pw" autocomplete="new-password" minlength="8" required></div>';
        echo '<label>Nhập lại</label><div><input type="password" name="new_pw2" autocomplete="new-password" minlength="8" required></div>';
        echo '<div></div><div><button class="btn sec">Đổi mật khẩu</button><div class="hint">Đổi xong, các máy khác đang đăng nhập sẽ bị đăng xuất.</div></div></div></form></div></div>';

        $lt = get_transient(TNAR_Updater::CACHE);
        $chk = get_option('tnar_update_checked');
        $has_new = is_array($lt) && $lt['version'] && version_compare($lt['version'], TNAR_VERSION, '>');
        echo '<div class="card"><h2>Phiên bản</h2><p>Đang dùng: <b>' . self::e(TNAR_VERSION) . '</b> · Mới nhất trên GitHub: <b>' . self::e(is_array($lt) && $lt['version'] ? $lt['version'] : 'chưa kiểm tra') . '</b>' . ($has_new ? ' <span class="badge">có bản mới</span>' : '') . '</p>';
        if ($chk) echo '<p class="muted small">Kiểm tra lần cuối: ' . self::e($chk['time']) . ($chk['error'] ? ' – <span class="neg">' . self::e($chk['error']) . '</span>' : '') . '</p>';
        echo '<div class="row"><form method="post" class="inline" action="' . esc_url(self::url()) . '">' . self::hidden('check_update') . '<button class="btn sm sec">Kiểm tra cập nhật</button></form>';
        if ($has_new) echo '<a class="btn sm" href="' . esc_url(admin_url('plugins.php?plugin_status=upgrade')) . '" target="_blank">Cập nhật ngay</a>';
        echo '<a class="small" href="https://github.com/' . TNAR_Updater::REPO . '/releases" target="_blank">Xem các phiên bản trên GitHub</a></div></div>';

        echo '<div class="card"><h2>Cron thật trên hosting (nên làm)</h2><p>cPanel → Cron Jobs, thêm lệnh chạy mỗi 15 phút:</p><p><span class="code">wget -q -O - ' . self::e(site_url('wp-cron.php?doing_wp_cron')) . ' &gt;/dev/null 2&gt;&amp;1</span></p></div>';
    }
}
