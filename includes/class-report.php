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
        $pf    = max($from, $client['start_month'] . '-01'); // tiền nạp trong tháng bắt đầu vẫn tính
        $pays  = $pf > $to ? array() : TNAR_DB::payments($client['id'], $pf, $to, 1000);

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
        $fee_label = ($client['fee_type'] === 'fixed')
            ? 'Phí dịch vụ (cố định ' . self::money($client['fee_fixed']) . '/tháng)'
            : 'Phí dịch vụ (' . ($row ? $pct($row['fee_rate']) : (implode(' / ', array_map($pct, $rs['rates'])) ?: '%')) . ')';
        $base = self::url($client);
        $hidden = get_option('permalink_structure') ? array() : array('tnar_token' => $client['token']);
        ?><!doctype html>
<html lang="vi"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Báo cáo quảng cáo – <?php echo esc_html($client['name']); ?></title>
<style>
:root{--bg:#f4f6fa;--card:#fff;--text:#1d2433;--muted:#6b7385;--line:#e6e9f0;--fb:#1877f2;--gg:#34a853;--red:#d93025;--accent:#0b5cff}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 -apple-system,Segoe UI,Roboto,Arial,sans-serif}
.wrap{max-width:1100px;margin:0 auto;padding:24px 16px 60px}
header{margin-bottom:14px}
h1{font-size:22px;margin:0}.sub{color:var(--muted);font-size:13px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:14px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px 16px}
.card .k{color:var(--muted);font-size:13px}.card .v{font-size:21px;font-weight:700;margin-top:2px;white-space:nowrap}
.card.big{border-color:var(--accent)}.card.big .v{color:var(--accent)}
.neg{color:var(--red)!important}.pos{color:#188038}
.alert{background:#fdecea;border:1px solid #f5c2bd;color:#8a1c12;border-radius:12px;padding:12px 16px;margin-bottom:14px}
.note{color:var(--muted);font-size:13px;margin:-4px 0 14px}
.box{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:14px}
.box h2{font-size:16px;margin:0 0 12px}
table{width:100%;border-collapse:collapse;font-size:14px}th,td{padding:8px 6px;border-bottom:1px solid var(--line);text-align:right}
th:first-child,td:first-child,th:nth-child(2),td:nth-child(2){text-align:left}th{color:var(--muted);font-weight:600;font-size:13px}
.tag{display:inline-block;font-size:11px;font-weight:700;padding:2px 7px;border-radius:20px;color:#fff}.tag.meta{background:var(--fb)}.tag.google{background:var(--gg)}
.calc td{text-align:right}.calc td:first-child{text-align:left}.calc tr.total td{font-weight:700;border-top:2px solid var(--text)}
.scroll{overflow-x:auto}footer{color:var(--muted);font-size:12px;text-align:center;margin-top:24px}
<?php echo TNAR_Range::css(); ?>
</style></head><body><div class="wrap">
<header>
  <h1><?php echo esc_html($client['name']); ?></h1>
  <div class="sub">Báo cáo chi phí quảng cáo · cập nhật <?php echo esc_html(current_time('H:i d/m/Y')); ?></div>
</header>
<?php echo TNAR_Range::picker($base, $rg, $hidden); ?>

<?php if ($sum['days_left'] !== null && $sum['days_left'] < (float) $client['alert_days']) : ?>
<div class="alert"><?php if ($sum['balance'] <= 0) : ?><b>Đã hết ngân sách:</b> số dư hiện tại <?php echo esc_html(self::money($sum['balance'])); ?><?php echo $sum['balance'] < 0 ? ' (đang thiếu ' . esc_html(self::money(-$sum['balance'])) . ')' : ''; ?>. Vui lòng chuyển khoản bổ sung để quảng cáo không bị gián đoạn.<?php else : ?><b>Sắp hết ngân sách:</b> số dư hiện tại <?php echo esc_html(self::money($sum['balance'])); ?>, ước tính chỉ còn chạy được khoảng <b><?php echo esc_html(number_format($sum['days_left'], 1, ',', '.')); ?> ngày</b>. Vui lòng chuyển khoản bổ sung để quảng cáo không bị gián đoạn.<?php endif; ?></div>
<?php endif; ?>

<div class="grid">
  <div class="card"><div class="k">Chi phí Facebook</div><div class="v"><?php echo esc_html(self::money($rs['fb'])); ?></div></div>
  <div class="card"><div class="k">Chi phí Google</div><div class="v"><?php echo esc_html(self::money($rs['gg'])); ?></div></div>
  <div class="card"><div class="k">Tổng phải thu (khoảng đã chọn)</div><div class="v"><?php echo esc_html(self::money($rs['total'])); ?></div></div>
  <div class="card"><div class="k">Khách đã chuyển (khoảng đã chọn)</div><div class="v pos"><?php echo esc_html(self::money($rs['paid'])); ?></div></div>
  <div class="card big"><div class="k">Số dư hiện tại</div><div class="v <?php echo $sum['balance'] < 0 ? 'neg' : ''; ?>"><?php echo esc_html(self::money($sum['balance'])); ?></div></div>
  <div class="card"><div class="k">Ước tính còn chạy được</div><div class="v <?php echo ($sum['days_left'] !== null && $sum['days_left'] < (float) $client['alert_days']) ? 'neg' : ''; ?>"><?php echo $sum['days_left'] === null ? '—' : esc_html(number_format(max(0, $sum['days_left']), 1, ',', '.') . ' ngày'); ?></div></div>
</div>
<?php if ($client['fee_type'] !== 'fixed' && ($client['fee_percent'] === null || $client['fee_percent'] === '') && $to >= substr($today, 0, 7) . '-01') : ?>
<p class="note">* Mức phí dịch vụ tháng này tạm tính theo chi phí đã chạy (<?php echo esc_html((float) $s['fee_low']); ?>% nếu dưới <?php echo esc_html(self::money($s['tier_threshold'])); ?>, <?php echo esc_html((float) $s['fee_high']); ?>% nếu từ mức này trở lên) và được chốt vào cuối tháng.</p>
<?php endif; ?>

<?php if ($row) : ?>
<div class="box"><h2>Bảng tính <?php echo esc_html(mb_strtolower($vn_month($mo))); ?></h2>
<table class="calc">
<tr><td>Số dư đầu tháng</td><td class="<?php echo $row['opening'] < 0 ? 'neg' : ''; ?>"><?php echo esc_html(self::money($row['opening'])); ?></td></tr>
<tr><td>(+) Khách chuyển trong tháng</td><td><?php echo esc_html(self::money($row['paid'])); ?></td></tr>
<tr><td>Chi phí Facebook</td><td><?php echo esc_html(self::money($rs['fb'])); ?></td></tr>
<tr><td>Chi phí Google</td><td><?php echo esc_html(self::money($rs['gg'])); ?></td></tr>
<tr><td><?php echo esc_html($fee_label); ?></td><td><?php echo esc_html(self::money($row['fee'])); ?></td></tr>
<tr><td>VAT <?php echo esc_html((float) $s['vat_rate']); ?>% (trên chi phí quảng cáo)</td><td><?php echo esc_html(self::money($row['vat'])); ?></td></tr>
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
<tr class="total"><td>Tổng phải thu trong khoảng</td><td><?php echo esc_html(self::money($rs['total'])); ?></td></tr>
<tr><td>Khách đã chuyển trong khoảng</td><td><?php echo esc_html(self::money($rs['paid'])); ?></td></tr>
</table>
<?php if ($client['fee_type'] === 'fixed') : ?><p class="note" style="margin:10px 0 0">* Phí cố định tính trọn phí của mỗi tháng có chi tiêu nằm trong khoảng đã chọn.</p><?php endif; ?>
</div>
<?php endif; ?>

<div class="box"><h2><?php echo $by_month ? 'Chi tiêu theo tháng' : 'Chi tiêu theo ngày'; ?></h2><div style="position:relative;height:300px"><canvas id="chart"></canvas></div></div>

<div class="box"><h2>Chi tiết chiến dịch</h2><div class="scroll"><table>
<tr><th>Nền tảng</th><th>Chiến dịch</th><th>Chi phí</th><th>Hiển thị</th><th>Click</th><th>CTR</th><th>CPC</th></tr>
<?php if (!$camps) : ?><tr><td colspan="7" style="text-align:center;color:#6b7385">Chưa có dữ liệu</td></tr><?php endif; ?>
<?php foreach ($camps as $c) :
    $ctr = $c['impressions'] > 0 ? $c['clicks'] / $c['impressions'] * 100 : 0;
    $cpc = $c['clicks'] > 0 ? $c['spend'] / $c['clicks'] : 0; ?>
<tr><td><span class="tag <?php echo esc_attr($c['platform']); ?>"><?php echo $c['platform'] === 'meta' ? 'Facebook' : 'Google'; ?></span></td>
<td><?php echo esc_html($c['campaign_name'] ?: $c['campaign_id']); ?></td>
<td><?php echo esc_html(self::money($c['spend'])); ?></td>
<td><?php echo esc_html(number_format($c['impressions'], 0, ',', '.')); ?></td>
<td><?php echo esc_html(number_format($c['clicks'], 0, ',', '.')); ?></td>
<td><?php echo esc_html(number_format($ctr, 2, ',', '.')); ?>%</td>
<td><?php echo $c['clicks'] > 0 ? esc_html(self::money($cpc)) : '—'; ?></td></tr>
<?php endforeach; ?>
</table></div></div>

<div class="box"><h2>Tiền đã chuyển trong khoảng đã chọn</h2><table>
<tr><th>Ngày</th><th>Ghi chú</th><th>Số tiền</th></tr>
<?php if (!$pays) : ?><tr><td colspan="3" style="text-align:center;color:#6b7385">Chưa có</td></tr><?php endif; ?>
<?php foreach ($pays as $p) : ?>
<tr><td><?php echo esc_html(date('d/m/Y', strtotime($p['pay_date']))); ?></td><td><?php echo esc_html($p['note']); ?></td><td><?php echo esc_html(self::money($p['amount'])); ?></td></tr>
<?php endforeach; ?>
</table></div>

<footer>Số liệu lấy tự động từ Facebook Ads và Google Ads, cập nhật mỗi giờ. Số của ngày hôm nay có thể thay đổi đến hết ngày.<br><?php echo esc_html(get_bloginfo('name')); ?></footer>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function(){
  if(!window.Chart) return;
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
