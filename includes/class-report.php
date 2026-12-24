<?php
/** Trang báo cáo riêng cho từng khách: /bao-cao/<mã>/ */
if (!defined('ABSPATH')) exit;

class TNAR_Report {

    public static function init() {
        add_action('init', array(__CLASS__, 'add_rewrite'));
        add_filter('query_vars', function ($v) { $v[] = 'tnar_token'; return $v; });
        add_action('template_redirect', array(__CLASS__, 'maybe_render'), 0);
    }

    public static function add_rewrite() {
        $slug = trim(tnar_settings()['report_slug'], '/');
        add_rewrite_rule('^' . preg_quote($slug, '#') . '/([A-Za-z0-9]{12,40})/?$', 'index.php?tnar_token=$matches[1]', 'top');
    }

    public static function url($client) {
        if (get_option('permalink_structure')) {
            return home_url('/' . trim(tnar_settings()['report_slug'], '/') . '/' . $client['token'] . '/');
        }
        return add_query_arg('tnar_token', $client['token'], home_url('/'));
    }

    public static function maybe_render() {
        $token = get_query_var('tnar_token');
        if (!$token) return;
        $client = TNAR_DB::client_by_token($token);
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true); // không để plugin cache lưu trang
        header('X-LiteSpeed-Cache-Control: no-cache');
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow', true);
        if (!$client) {
            status_header(404);
            echo '<!doctype html><meta charset="utf-8"><title>Không tìm thấy</title><p style="font-family:sans-serif;padding:40px">Link báo cáo không đúng hoặc đã bị tắt.</p>';
            exit;
        }
        status_header(200);
        self::render($client);
        exit;
    }

    public static function money($v) {
        return number_format((float) $v, 0, ',', '.') . ' đ';
    }

    /** Số nguyên kiểu VN: 1.234 */
    public static function num($v) {
        return number_format(round((float) $v), 0, ',', '.');
    }

    /** Số kết quả hiển thị (chuyển đổi Google có thể lẻ): làm tròn 2 chữ số – Giá/KQ chia cho đúng số này */
    public static function kq_num($v) {
        return round((float) $v, 2);
    }

    /** 12 | 2,33 | 2,5 (tối đa 2 chữ số thập phân khi lẻ) */
    public static function kq_fmt($v) {
        $v = self::kq_num($v);
        if (abs($v - round($v)) < 0.005) return number_format(round($v), 0, ',', '.');
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }

    /** "Tháng 11/2026" */
    public static function vn_month($m) { return 'Tháng ' . (int) substr($m, 5, 2) . '/' . substr($m, 0, 4); }

    /**
     * Thông tin nạp tiền VietQR của khách. null = chưa cấu hình tài khoản nhận.
     * ['amount' => số gợi ý đủ chạy 15 ngày (0 = không điền), 'content' => 'NAP MÃ', 'banks' => [[i,bin,bank,acc,name,qr], ...] (TK ưu tiên của khách đứng đầu)]
     */
    public static function topup($client, $sum, $s = null) {
        if (!$s) $s = tnar_settings();
        $names = tnar_banks();
        $list = array();
        foreach (array(1, 2) as $i) {
            $bin = (string) ($s['bank' . $i . '_bin'] ?? ''); $acc = (string) ($s['bank' . $i . '_acc'] ?? '');
            if ($bin !== '' && $acc !== '' && isset($names[$bin])) $list[$i] = array('i' => $i, 'bin' => $bin, 'bank' => $names[$bin], 'acc' => $acc, 'name' => (string) ($s['bank' . $i . '_name'] ?? ''));
        }
        if (!$list) return null;
        $pref = ((int) ($client['pay_bank'] ?? 0) === 2) ? 2 : 1; // 0 = mặc định = TK1
        if (isset($list[$pref])) { $first = array($pref => $list[$pref]); unset($list[$pref]); $list = $first + $list; }
        $amount  = TNAR_Calc::topup_for($client, $s, $sum['balance'], $sum['burn']); // 1.5.2: khách % cộng phần phí trừ khi nạp
        $content = 'NAP ' . TNAR_DB::pay_code($client);
        foreach ($list as $k => $b) {
            $q = array();
            if ($amount > 0) $q['amount'] = $amount;
            $q['addInfo'] = $content;
            if ($b['name'] !== '') $q['accountName'] = $b['name'];
            $list[$k]['qr'] = 'https://img.vietqr.io/image/' . rawurlencode($b['bin']) . '-' . rawurlencode($b['acc']) . '-compact2.png?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        }
        return array('amount' => $amount, 'content' => $content, 'banks' => array_values($list));
    }

    /** Tin nhắc nạp tiền gửi khách qua Zalo (xưng anh/chị – em) */
    public static function reminder_text($client, $sum) {
        $m = function ($v) { return number_format((float) $v, 0, ',', '.') . ' đ'; };
        $bal  = (int) round($sum['balance']);
        $days = ($sum['days_left'] === null || $sum['days_left'] <= 0) ? ($bal <= 0 ? '0' : '—') : number_format($sum['days_left'], 1, ',', '.');
        $amount  = TNAR_Calc::topup_for($client, tnar_settings(), $sum['balance'], $sum['burn']);
        $content = 'NAP ' . TNAR_DB::pay_code($client);
        $t  = 'Em chào anh/chị ' . $client['name'] . '. Em gửi cập nhật ngân sách quảng cáo đến ' . current_time('d/m') . ":\n";
        if ($bal < 0) {
            $t .= '- Hiện anh/chị đang nợ: ' . $m(-$bal) . "\n";
        } else {
            $t .= '- Số dư hiện tại: ' . $m($bal) . "\n";
            $t .= '- Ước tính còn chạy: ' . $days . " ngày\n";
        }
        $t .= $amount > 0
            ? 'Để quảng cáo chạy liên tục, anh/chị chuyển giúp em ' . $m($amount) . ', nội dung: ' . $content . ".\n"
            : 'Để quảng cáo chạy liên tục, anh/chị chuyển khoản giúp em với nội dung: ' . $content . ".\n";
        $t .= 'Xem báo cáo và mã QR: ' . self::url($client) . "\n";
        $t .= 'Em cảm ơn anh/chị!';
        return $t;
    }

    public static function render($client) {
        $s   = tnar_settings();
        $sum = TNAR_DB::summary($client);
        $rg  = TNAR_Range::parse($_GET);
        $from = $rg['from']; $to = $rg['to'];
        $today = current_time('Y-m-d');

        // Bảng tính sổ cái chỉ hiện khi xem trọn 1 tháng có trong sổ cái
        $mo  = $rg['single_month'];
        $row = ($mo && isset($sum['ledger'][$mo])) ? $sum['ledger'][$mo] : null;
        $rs  = TNAR_DB::range_summary($client, $from, $to);
        $is_current = ($mo === $sum['month']);

        // Cắt theo ngày bắt đầu tính (khớp range_summary): chi phí trước ngày này không hiện
        $sf    = max($from, TNAR_Calc::start_date($client));
        $daily = $sf > $to ? array() : TNAR_DB::daily($client['id'], $sf, $to);
        $camps = $sf > $to ? array() : TNAR_DB::campaigns($client['id'], $sf, $to);
        $res   = $sf > $to ? array('msgs' => 0, 'leads' => 0, 'calls' => 0, 'gcalls' => 0, 'conv' => 0, 'total' => 0) : TNAR_DB::results($client['id'], $sf, $to);
        $pf    = max($from, $client['start_month'] . '-01'); // tiền nạp trong tháng bắt đầu vẫn tính
        $pays  = $pf > $to ? array() : TNAR_DB::payments($client['id'], $pf, $to, 1000);
        $top   = self::topup($client, $sum, $s);
        $ck_all = TNAR_DB::closings($client['id']);
        $dt    = TNAR_DB::data_time($client['id']);
        $warn  = $sum['days_left'] !== null && $sum['days_left'] < (float) $client['alert_days'];
        $stale = $dt && (strtotime(current_time('mysql')) - strtotime($dt)) > TNAR_Alert::STALE_HOURS * 3600;
        $kq_total = self::kq_num($res['total']);
        $zalo  = (string) ($s['zalo_phone'] ?? ''); $call = (string) ($s['call_phone'] ?? '');
        // 1.5.0: đăng ký nhận thông báo qua Zalo Bot (không bao giờ in token – chỉ tên/link bot + tin DK)
        $zb = TNAR_Zalo::connected($s) ? array('dk' => TNAR_Zalo::dk_text($client, $s), 'link' => TNAR_Zalo::bot_link($s), 'name' => TNAR_Zalo::bot_name(), 'n' => TNAR_Zalo::count_client($client['id'])) : null;

        // Dữ liệu biểu đồ: theo ngày nếu ≤ 92 ngày, theo tháng nếu dài hơn
        $last = min($to, $today);
        if ($last < $from) $last = $to;
        $by_month = (strtotime($last) - strtotime($from)) / 86400 > 92;
        $labels = array(); $fb = array(); $gg = array(); $idx = array();
        if ($by_month) {
            foreach (TNAR_Range::months($from, $last) as $i => $m) { $idx[$m] = $i; $labels[] = substr($m, 5, 2) . '/' . substr($m, 0, 4); $fb[] = 0; $gg[] = 0; }
        } else {
            $d = strtotime($from); $end = strtotime($last);
            for ($i = 0; $d <= $end && $i < 400; $i++, $d = strtotime('+1 day', $d)) { $idx[date('Y-m-d', $d)] = $i; $labels[] = date('d/m', $d); $fb[] = 0; $gg[] = 0; }
        }
        foreach ($daily as $r) {
            $k = $by_month ? substr($r['day'], 0, 7) : $r['day'];
            if (!isset($idx[$k])) continue;
            if ($r['platform'] === 'meta') $fb[$idx[$k]] += round($r['spend']); else $gg[$idx[$k]] += round($r['spend']);
        }

        $vn_month = function ($m) { list($y, $mm) = explode('-', $m); return 'Tháng ' . (int) $mm . '/' . $y; };
        $pct = function ($r) { return rtrim(rtrim(number_format($r, 2, '.', ''), '0'), '.') . '%'; };
        // Tháng đã chốt: nhãn phí/VAT theo tham số lúc chốt (khách có thể đã đổi cách tính phí sau đó)
        $fc = $client; $vat_shown = $s['vat_rate'];
        if ($row && $row['closed'] !== '' && isset($ck_all[$mo])) {
            list($fc, $fs) = TNAR_Calc::closing_params($ck_all[$mo], $client, $s);
            $vat_shown = $fs['vat_rate'];
        }
        $fee_label = (($fc['fee_type'] ?? 'percent') === 'fixed')
            ? 'Phí dịch vụ (cố định ' . self::money($fc['fee_fixed']) . '/tháng)'
            : 'Phí dịch vụ (' . ($row ? $pct($row['fee_rate']) : (implode(' / ', array_map($pct, $rs['rates'])) ?: '%')) . ')'
              . ((!$row || (int) ($row['rule'] ?? 2) >= 2) ? ' – tách từ tiền nạp' : ''); // 1.5.2: tháng chốt trước 1.5.2 vẫn tính trên chi phí
        // phí cố định 0 đ ở tháng có chi tiêu → ghi lý do (chạy bằng tiền dư / tháng lẻ đầu tiên)
        $fee_why = $row ? TNAR_Calc::fee_zero_reason($row, $fc, $mo) : '';
        $base = self::url($client);
        $hidden = get_option('permalink_structure') ? array() : array('tnar_token' => $client['token']);
        $topbtn = function ($cls = '') use ($top) { return $top ? '<button type="button" class="btn-top ' . $cls . '" data-topup>Nạp tiền</button>' : ''; };
        ?><!doctype html>
<html lang="vi"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Báo cáo quảng cáo – <?php echo esc_html($client['name']); ?></title>
<style>
:root{--bg:#f4f6fa;--card:#fff;--text:#1d2433;--muted:#6b7385;--line:#e6e9f0;--fb:#1877f2;--gg:#34a853;--red:#d93025;--accent:#0b5cff}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 -apple-system,Segoe UI,Roboto,Arial,sans-serif}
.wrap{max-width:1100px;margin:0 auto;padding:24px 16px 60px}
header{margin-bottom:12px}
h1{font-size:22px;margin:0;line-height:1.3}.sub{color:var(--muted);font-size:13px}
.hero{display:grid;grid-template-columns:1fr auto auto;gap:14px 28px;align-items:center;background:linear-gradient(135deg,#0b5cff,#083ea8);color:#fff;border-radius:16px;padding:18px 22px;margin-bottom:14px}
.hero.neg{background:linear-gradient(135deg,#d93025,#9c150b);color:#fff!important}
.hero .k{font-size:13px;opacity:.88}.hero .hv{font-size:30px;font-weight:800;line-height:1.2;white-space:nowrap}
.hero .owe{display:inline-block;background:#fff;color:var(--red);font-weight:800;font-size:19px;padding:2px 12px;border-radius:20px;white-space:nowrap}
.hero .hd{font-size:21px;font-weight:700;white-space:nowrap}.hero .hd.low{display:inline-block;background:#ffe08a;color:#5c3b00;border-radius:8px;padding:0 8px}.hero .hn{font-size:12px;opacity:.85}
.btn-top{background:#fff;color:var(--accent);border:0;border-radius:12px;padding:12px 26px;font:inherit;font-size:16px;font-weight:800;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.18);white-space:nowrap}
.hero.neg .btn-top{color:var(--red)}.btn-top.red{background:var(--red);color:#fff;box-shadow:none;padding:8px 18px;font-size:15px;margin-top:8px}
.contact{display:flex;gap:8px;flex-wrap:wrap}.contact a{display:inline-block;border-radius:10px;padding:9px 16px;font-weight:700;text-decoration:none;font-size:14px}
.contact .zl{background:#0068ff;color:#fff}.contact .cl{background:#fff;color:#188038;border:1px solid #9fd3b0}.hero .contact .cl{border-color:#fff}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:14px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px 16px;min-width:0}
.card .k{color:var(--muted);font-size:13px}.card .v{font-size:21px;font-weight:700;margin-top:2px;white-space:nowrap}
.card.hl{border-color:var(--accent)}.card.hl .v{color:var(--accent)}
.neg{color:var(--red)!important}.pos{color:#188038}
.alert{background:#fdecea;border:1px solid #f5c2bd;color:#8a1c12;border-radius:12px;padding:12px 16px;margin-bottom:14px}
.note{color:var(--muted);font-size:13px;margin:-4px 0 14px}
.box{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:14px}
.box h2{font-size:16px;margin:0 0 12px}.box h2 small{font-weight:400;color:var(--muted);font-size:13px}
.box .grid{margin-bottom:8px}.box .note{margin:0}.grid.res{grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}
table{width:100%;border-collapse:collapse;font-size:14px}th,td{padding:8px 6px;border-bottom:1px solid var(--line);text-align:right}
th:first-child,td:first-child,th:nth-child(2),td:nth-child(2){text-align:left}th{color:var(--muted);font-weight:600;font-size:13px}
td{white-space:nowrap}td:nth-child(2){white-space:normal}
.tag{display:inline-block;font-size:11px;font-weight:700;padding:2px 7px;border-radius:20px;color:#fff}.tag.meta{background:var(--fb)}.tag.google{background:var(--gg)}
.calc td{text-align:right}.calc td+td{white-space:nowrap}.calc td:first-child{text-align:left;white-space:normal}.calc tr.total td{font-weight:700;border-top:2px solid var(--text)}
.scroll{overflow-x:auto}footer{color:var(--muted);font-size:12px;text-align:center;margin-top:24px}
.nochart{color:var(--muted);text-align:center;padding:30px 10px;margin:0;background:#f7f8fb;border-radius:10px}
.topup{border:2px solid var(--accent)}.topup[hidden]{display:none}.top-h{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:10px}.top-h h2{margin:0}
.x{background:none;border:1px solid var(--line);border-radius:8px;padding:4px 12px;cursor:pointer;font:inherit;font-size:13px;color:var(--muted)}
.tabs{display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap}.tab{border:1px solid #cfd5e1;background:#fff;border-radius:20px;padding:6px 14px;font:inherit;font-size:14px;font-weight:600;cursor:pointer}.tab.on{background:var(--accent);border-color:var(--accent);color:#fff}
.pane{display:grid;grid-template-columns:240px 1fr;gap:18px;align-items:start}.pane[hidden]{display:none}
.qr{background:#fff;border:1px solid var(--line);border-radius:12px;padding:8px;text-align:center;min-height:120px;display:flex;align-items:center;justify-content:center}.qr img{width:100%;max-width:240px;height:auto;display:block}
.qr .qr-msg{display:none;color:var(--muted);font-size:13px;padding:16px}.qr.qr-fail img{display:none}.qr.qr-fail .qr-msg{display:block}
.pay{display:grid;grid-template-columns:auto 1fr;gap:8px 14px;margin:0;align-items:center}.pay dt{color:var(--muted);font-size:13px}.pay dd{margin:0;font-weight:600;word-break:break-word}
.pay .big{font-size:20px;font-weight:800;color:var(--accent);letter-spacing:.3px}
.cp{border:1px solid var(--accent);background:#fff;color:var(--accent);border-radius:8px;padding:3px 10px;font:inherit;font-size:12px;font-weight:700;cursor:pointer;margin-left:6px;vertical-align:middle}
.tip{color:var(--muted);font-size:13px;margin:12px 0}
.stale{background:#fff4c2;border:1px solid #f0d36b;color:#5c4700;border-radius:12px;padding:10px 14px;margin-bottom:14px;font-size:14px}
.zbar{display:flex;align-items:center;gap:10px 14px;flex-wrap:wrap;margin:-4px 0 14px}.zbtn{background:#fff;color:#0068ff;border:1.5px solid #0068ff;border-radius:10px;padding:8px 16px;font:inherit;font-size:14px;font-weight:700;cursor:pointer}.zbtn:hover{background:#eef4ff}
.zcount{color:var(--muted);font-size:13px}.zcount b{color:#188038}
.zalo{border:2px solid #0068ff}.zalo[hidden]{display:none}.zsteps{margin:0;padding-left:20px}.zsteps li{margin:0 0 12px}.zdk{display:inline-block;font-size:20px;font-weight:800;color:#0068ff;letter-spacing:.5px;background:#eef4ff;border-radius:8px;padding:4px 12px;margin-top:4px}
.zopen{display:inline-block;background:#0068ff;color:#fff!important;border-radius:10px;padding:9px 18px;font-weight:700;text-decoration:none;margin-top:4px}
.calc .adj td{color:#8a4b00}.calc small{color:var(--muted);font-weight:400}.calc small a{color:var(--accent)}.lock{display:inline-block;font-size:12px;font-weight:600;background:#fff1e0;color:#a35b00;border-radius:20px;padding:1px 9px;margin-left:6px;vertical-align:middle}
<?php echo TNAR_Range::css(); ?>
@media(max-width:600px){
.wrap{padding:16px 12px 48px}h1{font-size:20px}
.hero{grid-template-columns:1fr 1fr;padding:16px;gap:12px}.hero-main{grid-column:1/-1}.hero .hv{font-size:28px}.hero .btn-top,.hero .contact{width:100%;grid-column:1/-1}.hero .btn-top{padding:12px}
.hero-days{grid-column:1/-1}
.grid{grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px}.card{padding:10px 12px}.card .v{font-size:17px}.card .k{font-size:12px}
.pane{grid-template-columns:1fr}.qr img{max-width:260px}.pay .big{font-size:18px}
table.camps thead{display:none}table.camps,table.camps tbody{display:block}
table.camps tr{display:grid;grid-template-columns:1fr 1fr 1fr;gap:6px 10px;padding:12px 0;border-bottom:1px solid var(--line)}
table.camps td{display:block;border:0;padding:0;text-align:left!important;white-space:nowrap;font-size:14px}
table.camps td:nth-child(2){grid-column:1/-1;order:-1;font-weight:700;white-space:normal;font-size:15px}
table.camps td:nth-child(6),table.camps td:nth-child(9){display:none}
table.camps td[colspan]{grid-column:1/-1;text-align:center!important}
table.camps td:nth-child(3)::before{content:"Chi phí"}table.camps td:nth-child(4)::before{content:"Kết quả"}table.camps td:nth-child(5)::before{content:"Giá/KQ"}
table.camps td:nth-child(7)::before{content:"Click"}table.camps td:nth-child(8)::before{content:"CTR"}table.camps td:nth-child(1)::before{content:"Nền tảng"}
table.camps td:not([colspan]):not(:nth-child(2))::before{display:block;font-size:11px;color:var(--muted);font-weight:400}
}
</style></head><body><div class="wrap">
<header>
  <h1><?php echo esc_html($client['name']); ?></h1>
  <div class="sub">Báo cáo chi phí quảng cáo · <?php echo $dt ? 'Số liệu cập nhật lúc <b>' . esc_html(date('H:i d/m', strtotime($dt))) . '</b>' : 'chưa có số liệu đồng bộ'; ?></div>
</header>
<?php if ($stale) : ?><div class="stale">Số liệu đang được cập nhật, có thể chậm hơn thực tế vài giờ (cập nhật gần nhất lúc <b><?php echo esc_html(date('H:i d/m', strtotime($dt))); ?></b>). Em sẽ kiểm tra và cập nhật sớm nhất.</div><?php endif; ?>

<div class="hero<?php echo $sum['balance'] < 0 ? ' neg' : ''; ?>">
  <div class="hero-main"><div class="k">Số dư hiện tại</div><div class="hv"><?php echo esc_html(self::money($sum['balance'])); ?></div></div>
  <?php if ($sum['balance'] < 0) : ?>
  <div class="hero-days"><div class="k">Tình trạng</div><div class="hd"><span class="owe">Đang nợ <?php echo esc_html(self::money(-$sum['balance'])); ?></span></div><div class="hn">vui lòng nạp thêm để quảng cáo chạy tiếp</div></div>
  <?php else : ?>
  <div class="hero-days"><div class="k">Còn chạy</div><div class="hd<?php echo $warn ? ' low' : ''; ?>"><?php echo $sum['days_left'] === null ? '—' : esc_html(number_format(max(0, $sum['days_left']), 1, ',', '.') . ' ngày'); ?></div><div class="hn"><?php echo $sum['days_left'] === null ? 'chưa có chi tiêu 7 ngày qua' : 'theo TB 7 ngày (đã gồm VAT)'; ?></div></div>
  <?php endif; ?>
  <?php if ($top) : echo $topbtn(); elseif ($zalo || $call) : ?><div class="contact"><?php if ($zalo) : ?><a class="zl" href="https://zalo.me/<?php echo esc_attr($zalo); ?>" target="_blank" rel="noopener">Nhắn Zalo</a><?php endif; ?><?php if ($call) : ?><a class="cl" href="tel:<?php echo esc_attr($call); ?>">Gọi</a><?php endif; ?></div><?php endif; ?>
</div>

<?php if ($zb) : ?>
<div class="zbar"><button type="button" class="zbtn" data-zalo>Nhận thông báo qua Zalo</button><span class="zcount"><?php echo $zb['n'] ? 'Đang nhận thông báo Zalo: <b>' . (int) $zb['n'] . ' người</b>' : 'Chưa có ai nhận thông báo Zalo'; ?></span></div>
<div class="box zalo" id="zalo" hidden>
  <div class="top-h"><h2>Nhận thông báo qua Zalo</h2><button type="button" class="x" data-zalo>Đóng</button></div>
  <p style="margin:0 0 12px">Em sẽ nhắn Zalo cho anh/chị khi ngân sách sắp hết, khi em nhận được tiền nạp<?php echo !empty($s['zalo_t_monthly']) ? ' và tổng kết mỗi tháng' : ''; ?>.</p>
  <ol class="zsteps">
    <li><?php if ($zb['link']) : ?>Mở bot trên Zalo:<br><a class="zopen" href="<?php echo esc_url($zb['link']); ?>" target="_blank" rel="noopener">Mở <?php echo esc_html($zb['name'] ?: 'Zalo Bot'); ?></a><?php else : ?>Mở Zalo, gõ tìm <b><?php echo esc_html($zb['name'] ?: 'Bot Tuấn Nguyễn Ads'); ?></b> rồi bấm vào bot để nhắn tin.<?php endif; ?></li>
    <li>Gửi cho bot đúng tin sau:<br><span class="zdk"><?php echo esc_html($zb['dk']); ?></span><button type="button" class="cp" data-copy="<?php echo esc_attr($zb['dk']); ?>">Copy</button></li>
    <li>Bot trả lời "đã đăng ký" là xong. Nhiều người cùng nhận được: mỗi người gửi tin trên.</li>
  </ol>
  <p class="tip" style="margin-bottom:0">Muốn cả nhóm Zalo cùng nhận: thêm bot vào nhóm (qua link chia sẻ nhóm), rồi gửi tin trên ngay trong nhóm. Muốn dừng nhận: nhắn <b>HUY</b> cho bot.</p>
</div>
<?php endif; ?>

<?php if ($warn) : ?>
<div class="alert"><?php if ($sum['balance'] <= 0) : ?><b>Đã hết ngân sách:</b> số dư hiện tại <?php echo esc_html(self::money($sum['balance'])); ?><?php echo $sum['balance'] < 0 ? ' (đang nợ ' . esc_html(self::money(-$sum['balance'])) . ')' : ''; ?>. Vui lòng chuyển khoản bổ sung để quảng cáo không bị gián đoạn.<?php else : ?><b>Sắp hết ngân sách:</b> số dư hiện tại <?php echo esc_html(self::money($sum['balance'])); ?>, ước tính chỉ còn chạy được khoảng <b><?php echo esc_html(number_format($sum['days_left'], 1, ',', '.')); ?> ngày</b>. Vui lòng chuyển khoản bổ sung để quảng cáo không bị gián đoạn.<?php endif; ?><?php echo $top ? '<div>' . $topbtn('red') . '</div>' : ''; ?></div>
<?php endif; ?>

<?php if ($top) : ?>
<div class="box topup" id="topup" hidden>
  <div class="top-h"><h2>Nạp tiền quảng cáo</h2><button type="button" class="x" data-topup>Đóng</button></div>
  <?php if (count($top['banks']) > 1) : ?><div class="tabs"><?php foreach ($top['banks'] as $k => $b) : ?><button type="button" class="tab<?php echo $k === 0 ? ' on' : ''; ?>" data-tab="<?php echo (int) $k; ?>"><?php echo esc_html($b['bank']); ?></button><?php endforeach; ?></div><?php endif; ?>
  <?php foreach ($top['banks'] as $k => $b) : ?>
  <div class="pane" data-pane="<?php echo (int) $k; ?>"<?php echo $k ? ' hidden' : ''; ?>>
    <div class="qr"><img src="<?php echo esc_url($b['qr']); ?>" alt="Mã QR chuyển khoản <?php echo esc_attr($b['bank']); ?>" loading="lazy" onerror="this.parentNode.className+=' qr-fail'"><div class="qr-msg">Không tải được mã QR – vui lòng chuyển khoản theo thông tin bên cạnh.</div></div>
    <dl class="pay">
      <dt>Ngân hàng</dt><dd><?php echo esc_html($b['bank']); ?></dd>
      <dt>Số tài khoản</dt><dd><span class="big"><?php echo esc_html($b['acc']); ?></span><button type="button" class="cp" data-copy="<?php echo esc_attr($b['acc']); ?>">Copy</button></dd>
      <?php if ($b['name'] !== '') : ?><dt>Chủ tài khoản</dt><dd><?php echo esc_html($b['name']); ?></dd><?php endif; ?>
      <dt>Nội dung CK</dt><dd><span class="big"><?php echo esc_html($top['content']); ?></span><button type="button" class="cp" data-copy="<?php echo esc_attr($top['content']); ?>">Copy</button></dd>
      <dt>Số tiền gợi ý</dt><dd><?php if ($top['amount'] > 0) : ?><span class="big"><?php echo esc_html(self::money($top['amount'])); ?></span><button type="button" class="cp" data-copy="<?php echo esc_attr($top['amount']); ?>">Copy</button><div class="sub">đủ chạy khoảng 15 ngày theo mức chi tiêu hiện tại</div><?php else : ?>Tuỳ anh/chị<?php endif; ?></dd>
    </dl>
  </div>
  <?php endforeach; ?>
  <p class="tip">Vui lòng ghi đúng nội dung <b><?php echo esc_html($top['content']); ?></b> để tiền được cộng vào số dư nhanh nhất. Quét mã QR bằng app ngân hàng sẽ tự điền sẵn thông tin.</p>
  <?php if ($zalo || $call) : ?><div class="contact"><?php if ($zalo) : ?><a class="zl" href="https://zalo.me/<?php echo esc_attr($zalo); ?>" target="_blank" rel="noopener">Nhắn Zalo</a><?php endif; ?><?php if ($call) : ?><a class="cl" href="tel:<?php echo esc_attr($call); ?>">Gọi <?php echo esc_html($call); ?></a><?php endif; ?></div><?php endif; ?>
</div>
<?php endif; ?>

<?php echo TNAR_Range::picker($base, $rg, $hidden); ?>

<div class="grid">
  <div class="card"><div class="k">Chi phí Facebook</div><div class="v"><?php echo esc_html(self::money($rs['fb'])); ?></div></div>
  <div class="card"><div class="k">Chi phí Google</div><div class="v"><?php echo esc_html(self::money($rs['gg'])); ?></div></div>
  <div class="card hl"><div class="k">Tổng phải thu</div><div class="v"><?php echo esc_html(self::money($rs['total'])); ?></div></div>
  <div class="card"><div class="k">Khách đã chuyển</div><div class="v pos"><?php echo esc_html(self::money($rs['paid'])); ?></div></div>
</div>
<?php if ($client['fee_type'] !== 'fixed' && $client['fee_percent'] !== null && $client['fee_percent'] !== '' && (float) $client['fee_percent'] > 0) : $fp = (float) $client['fee_percent']; ?>
<p class="note">* Phí dịch vụ <?php echo esc_html($fp); ?>% cộng thêm trên ngân sách quảng cáo, tách ngay từ số tiền anh/chị nạp: phí = tiền nạp × <?php echo esc_html($fp); ?> ÷ <?php echo esc_html(100 + $fp); ?> (VD nạp <?php echo esc_html(self::money(round(500000 * (100 + $fp) / 100))); ?> → phí <?php echo esc_html(self::money(round(500000 * $fp / 100))); ?>, ngân sách quảng cáo đã gồm VAT 500.000 đ). VAT <?php echo esc_html((float) $s['vat_rate']); ?>% tính trên chi phí quảng cáo thực chạy.</p>
<?php endif; ?>
<?php if ($client['fee_type'] !== 'fixed' && ($client['fee_percent'] === null || $client['fee_percent'] === '') && $to >= substr($today, 0, 7) . '-01') : ?>
<p class="note">* Phí dịch vụ là % cộng thêm trên ngân sách quảng cáo, tách ngay từ số tiền anh/chị nạp: phí = tiền nạp × % ÷ (100 + %) (VD nạp 550.000, phí 10% → phí 50.000, ngân sách quảng cáo đã gồm VAT 500.000). Mức phí: <?php echo esc_html((float) $s['fee_low']); ?>% nếu tổng tiền nạp trong tháng dưới <?php echo esc_html(self::money($s['tier_threshold'])); ?>, <?php echo esc_html((float) $s['fee_high']); ?>% nếu từ mức này trở lên (mức % tạm tính theo tổng tiền nạp của tháng và được chốt khi em chốt sổ tháng). VAT <?php echo esc_html((float) $s['vat_rate']); ?>% tính trên chi phí quảng cáo thực chạy. Nếu sau khi chốt Facebook/Google cập nhật lại chi phí của tháng đã chốt, phần chênh lệch sẽ ghi thành dòng "Điều chỉnh" ở tháng kế tiếp.</p>
<?php endif; ?>

<div class="box"><h2>Kết quả <small>(<?php echo esc_html($rg['label']); ?>)</small></h2>
<div class="grid res">
  <div class="card"><div class="k">Tin nhắn</div><div class="v"><?php echo esc_html(self::num($res['msgs'])); ?></div></div>
  <div class="card"><div class="k">Lead form</div><div class="v"><?php echo esc_html(self::num($res['leads'])); ?></div></div>
  <div class="card"><div class="k">Cuộc gọi Facebook</div><div class="v"><?php echo esc_html(self::num($res['calls'])); ?></div></div>
  <div class="card"><div class="k">Chuyển đổi Google</div><div class="v"><?php echo esc_html(self::kq_fmt($res['conv'])); ?></div><?php if ($res['gcalls'] > 0) : ?><div class="k" style="margin-top:4px">trong đó/kèm cuộc gọi: <?php echo esc_html(self::num($res['gcalls'])); ?></div><?php endif; ?></div>
  <div class="card hl"><div class="k">Tổng kết quả</div><div class="v"><?php echo esc_html(self::kq_fmt($kq_total)); ?></div></div>
  <div class="card"><div class="k">Giá mỗi kết quả</div><div class="v"><?php echo $kq_total > 0 ? esc_html(self::money($rs['spend'] / $kq_total)) : '—'; ?></div></div>
</div>
<p class="note">* Số kết quả do Facebook/Google báo, có thể cập nhật trễ. Giá mỗi kết quả = chi phí quảng cáo ÷ tổng kết quả (chưa gồm phí dịch vụ, VAT). Bên Google chỉ tính chuyển đổi; số cuộc gọi Google chỉ để tham khảo, không cộng thêm.</p></div>

<?php if ($row) :
    $prev_mo = date('Y-m', strtotime($mo . '-01 -1 month'));
    $prev_url = add_query_arg(array_merge($hidden, array('m1' => $prev_mo, 'm2' => $prev_mo)), $base);
    $open_note = '';
    if ($mo === $client['start_month']) { if ($row['opening']) $open_note = $row['opening'] < 0 ? 'nợ đầu kỳ' : 'số dư đầu kỳ'; }
    elseif ($row['opening'] < 0) $open_note = 'nợ chuyển từ tháng trước – <a href="' . esc_url($prev_url) . '">xem ' . esc_html(mb_strtolower(self::vn_month($prev_mo))) . '</a>';
    elseif ($row['opening'] > 0) $open_note = 'chuyển từ tháng trước';
?>
<div class="box"><h2>Bảng tính <?php echo esc_html(mb_strtolower($vn_month($mo))); ?><?php if ($row['closed'] !== '') : ?><span class="lock">Đã chốt sổ<?php echo strlen($row['closed']) > 9 ? ' ' . esc_html(date('d/m/Y', strtotime($row['closed']))) : ''; ?></span><?php elseif ($mo < $sum['month']) : ?> <small style="font-weight:400;color:var(--muted)">(chưa chốt sổ – tạm tính)</small><?php endif; ?></h2>
<table class="calc">
<tr><td>Số dư đầu tháng<?php echo $open_note ? ' <small>(' . $open_note . ')</small>' : ''; ?></td><td class="<?php echo $row['opening'] < 0 ? 'neg' : ''; ?>"><?php echo esc_html(self::money($row['opening'])); ?></td></tr>
<tr><td>(+) Khách chuyển trong tháng</td><td><?php echo esc_html(self::money($row['paid'])); ?></td></tr>
<tr><td>Chi phí Facebook</td><td><?php echo esc_html(self::money($rs['fb'])); ?></td></tr>
<tr><td>Chi phí Google</td><td><?php echo esc_html(self::money($rs['gg'])); ?></td></tr>
<tr><td><?php echo esc_html($fee_label); ?></td><td><?php echo esc_html(self::money($row['fee'])); ?><?php if ($fee_why !== '') : ?> <small>(<?php echo esc_html($fee_why); ?>)</small><?php endif; ?></td></tr>
<tr><td>VAT <?php echo esc_html((float) $vat_shown); ?>% (trên chi phí quảng cáo)</td><td><?php echo esc_html(self::money($row['vat'])); ?></td></tr>
<?php foreach ($row['adjust'] as $it) : ?>
<tr class="adj"><td>Điều chỉnh <?php echo esc_html(mb_strtolower(self::vn_month($it['month']))); ?> <small>(chi phí/tiền chuyển của tháng đã chốt được cập nhật sau khi chốt)</small></td><td><?php echo esc_html(($it['amount'] > 0 ? '+' : '') . self::money($it['amount'])); ?></td></tr>
<?php endforeach; ?>
<tr><td>(−) Tổng phải thu</td><td><?php echo esc_html(self::money($row['total'])); ?></td></tr>
<tr class="total"><td><?php echo $is_current ? 'Số dư hiện tại' : 'Số dư cuối tháng (chuyển sang tháng sau)'; ?></td><td class="<?php echo $row['closing'] < 0 ? 'neg' : ''; ?>"><?php echo esc_html(self::money($row['closing'])); ?></td></tr>
</table></div>
<?php else : ?>
<div class="box"><h2>Bảng tính <?php echo esc_html(mb_strtolower($rg['label'])); ?></h2>
<table class="calc">
<tr><td>Chi phí Facebook</td><td><?php echo esc_html(self::money($rs['fb'])); ?></td></tr>
<tr><td>Chi phí Google</td><td><?php echo esc_html(self::money($rs['gg'])); ?></td></tr>
<tr><td><?php echo esc_html($fee_label); ?></td><td><?php echo esc_html(self::money($rs['fee'])); ?></td></tr>
<tr><td>VAT <?php echo esc_html((float) $s['vat_rate']); ?>% (trên chi phí quảng cáo)</td><td><?php echo esc_html(self::money($rs['vat'])); ?></td></tr>
<?php foreach ($rs['adjust'] as $it) : ?>
<tr class="adj"><td>Điều chỉnh <?php echo esc_html(mb_strtolower(self::vn_month($it['month']))); ?> <small>(tháng đã chốt được cập nhật sau khi chốt)</small></td><td><?php echo esc_html(($it['amount'] > 0 ? '+' : '') . self::money($it['amount'])); ?></td></tr>
<?php endforeach; ?>
<tr class="total"><td>Tổng phải thu trong khoảng</td><td><?php echo esc_html(self::money($rs['total'])); ?></td></tr>
<tr><td>Khách đã chuyển trong khoảng</td><td><?php echo esc_html(self::money($rs['paid'])); ?></td></tr>
</table>
<?php if ($client['fee_type'] === 'fixed') : ?><p class="note" style="margin:10px 0 0">* Phí cố định: tháng có chi tiêu tính phí khi có đợt chuyển khoản mới chờ tính phí, hoặc khi tiền dư đầu tháng không đủ cho chi phí + VAT của tháng; tháng chạy hoàn toàn bằng tiền dư không tính phí (mỗi tháng tối đa 1 lần). Tháng tính phí có chi tiêu nằm trong khoảng đã chọn thì cộng trọn phí tháng đó.</p><?php endif; ?>
</div>
<?php endif; ?>

<div class="box"><h2><?php echo $by_month ? 'Chi tiêu theo tháng' : 'Chi tiêu theo ngày'; ?></h2><div id="chartbox" style="position:relative;height:300px"><canvas id="chart"></canvas></div></div>

<div class="box"><h2>Chi tiết chiến dịch</h2><div class="scroll"><table class="camps">
<thead><tr><th>Nền tảng</th><th>Chiến dịch</th><th>Chi phí</th><th>Kết quả</th><th>Giá/KQ</th><th>Hiển thị</th><th>Click</th><th>CTR</th><th>CPC</th></tr></thead><tbody>
<?php if (!$camps) : ?><tr><td colspan="9" style="text-align:center;color:#6b7385">Chưa có dữ liệu</td></tr><?php endif; ?>
<?php foreach ($camps as $c) :
    $ctr = $c['impressions'] > 0 ? $c['clicks'] / $c['impressions'] * 100 : 0;
    $cpc = $c['clicks'] > 0 ? $c['spend'] / $c['clicks'] : 0;
    $kq  = self::kq_num(TNAR_DB::result_total($c));
    $kq_title = $c['platform'] === 'meta'
        ? 'Tin nhắn ' . self::num($c['msgs']) . ' · Lead ' . self::num($c['leads']) . ' · Gọi ' . self::num($c['calls'])
        : 'Chuyển đổi ' . self::kq_fmt($c['conv']) . ' · Cuộc gọi (tham khảo, không cộng) ' . self::num($c['calls']); ?>
<tr><td><span class="tag <?php echo esc_attr($c['platform']); ?>"><?php echo $c['platform'] === 'meta' ? 'Facebook' : 'Google'; ?></span></td>
<td><?php echo esc_html($c['campaign_name'] ?: $c['campaign_id']); ?></td>
<td><?php echo esc_html(self::money($c['spend'])); ?></td>
<td title="<?php echo esc_attr($kq_title); ?>"><?php echo $kq > 0 ? esc_html(self::kq_fmt($kq)) : '—'; ?></td>
<td><?php echo $kq > 0 ? esc_html(self::money($c['spend'] / $kq)) : '—'; ?></td>
<td><?php echo esc_html(number_format($c['impressions'], 0, ',', '.')); ?></td>
<td><?php echo esc_html(number_format($c['clicks'], 0, ',', '.')); ?></td>
<td><?php echo esc_html(number_format($ctr, 2, ',', '.')); ?>%</td>
<td><?php echo $c['clicks'] > 0 ? esc_html(self::money($cpc)) : '—'; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>

<div class="box"><h2>Tiền đã chuyển trong khoảng đã chọn</h2><table>
<tr><th>Ngày</th><th>Ghi chú</th><th>Số tiền</th></tr>
<?php if (!$pays) : ?><tr><td colspan="3" style="text-align:center;color:#6b7385">Chưa có</td></tr><?php endif; ?>
<?php foreach ($pays as $p) : ?>
<?php $late = isset($ck_all[substr($p['pay_date'], 0, 7)]) && $p['created_at'] > $ck_all[substr($p['pay_date'], 0, 7)]['closed_at']; ?>
<tr><td><?php echo esc_html(date('d/m/Y', strtotime($p['pay_date']))); ?></td><td><?php echo esc_html($p['note']); ?><?php if ($late) : ?> <small style="color:#8a4b00">(ghi sau khi chốt sổ – tính vào dòng điều chỉnh)</small><?php endif; ?></td><td><?php echo esc_html(self::money($p['amount'])); ?></td></tr>
<?php endforeach; ?>
</table></div>

<footer>Số liệu lấy tự động từ Facebook Ads và Google Ads, cập nhật mỗi giờ. Số của ngày hôm nay có thể thay đổi đến hết ngày.<br><?php echo esc_html(get_bloginfo('name')); ?></footer>
</div>
<script>
(function(){
  function copy(t,b){
    var done=function(){var o=b.getAttribute('data-label')||b.textContent;b.setAttribute('data-label',o);b.textContent='Đã copy';setTimeout(function(){b.textContent=o},1500)};
    var fb=function(){var a=document.createElement('textarea');a.value=t;a.setAttribute('readonly','');a.style.position='fixed';a.style.opacity='0';document.body.appendChild(a);a.select();var ok=false;try{ok=document.execCommand('copy')}catch(e){}document.body.removeChild(a);if(ok)done();else window.prompt('Sao chép:',t)};
    if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done,fb)}else fb();
  }
  var panel=document.getElementById('topup'),zp=document.getElementById('zalo');
  document.addEventListener('click',function(e){
    var el=e.target.closest?e.target.closest('[data-topup],[data-copy],[data-tab],[data-zalo]'):null; if(!el) return;
    if(el.hasAttribute('data-copy')){copy(el.getAttribute('data-copy'),el);return;}
    if(el.hasAttribute('data-zalo')){if(zp){var zo=zp.hidden;zp.hidden=!zo;if(zo)zp.scrollIntoView({behavior:'smooth',block:'start'});}return;}
    if(el.hasAttribute('data-tab')){var k=el.getAttribute('data-tab');
      [].forEach.call(document.querySelectorAll('[data-tab]'),function(x){x.classList.toggle('on',x===el)});
      [].forEach.call(document.querySelectorAll('[data-pane]'),function(x){x.hidden=x.getAttribute('data-pane')!==k});return;}
    if(panel){var open=panel.hidden;panel.hidden=!open;if(open)panel.scrollIntoView({behavior:'smooth',block:'start'});}
  });
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function(){
  if(!window.Chart){var b=document.getElementById('chartbox');b.style.height='auto';b.innerHTML='<p class="nochart">Không tải được biểu đồ (mạng chậm hoặc bị chặn). Số liệu chi tiết xem ở các bảng bên dưới – tải lại trang để thử lại.</p>';return;}
  var fmt=function(v){return Number(v).toLocaleString('vi-VN')+' đ'};
  new Chart(document.getElementById('chart'),{type:'bar',
    data:{labels:<?php echo wp_json_encode($labels); ?>,datasets:[
      {label:'Facebook',data:<?php echo wp_json_encode($fb); ?>,backgroundColor:'#1877f2',stack:'s',maxBarThickness:36},
      {label:'Google',data:<?php echo wp_json_encode($gg); ?>,backgroundColor:'#34a853',stack:'s',maxBarThickness:36}]},
    options:{responsive:true,maintainAspectRatio:false,
      scales:{x:{stacked:true,grid:{display:false}},y:{stacked:true,ticks:{callback:function(v){return v>=1e6?(v/1e6).toLocaleString('vi-VN')+'tr':v.toLocaleString('vi-VN')}}}},
      plugins:{tooltip:{callbacks:{label:function(c){return c.dataset.label+': '+fmt(c.raw)}}}}}});
})();
</script>
</body></html><?php
    }
}
