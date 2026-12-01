<?php
/**
 * Bộ chọn khoảng ngày dùng chung cho trang Tổng quan và trang báo cáo của khách.
 * Tham số GET: p (preset) | from,to (YYYY-MM-DD) | m1,m2 (YYYY-MM) | m (YYYY-MM, tương thích link cũ)
 */
if (!defined('ABSPATH')) exit;

class TNAR_Range {

    public static function presets() {
        return array(
            'today'      => 'Hôm nay',
            'yesterday'  => 'Hôm qua',
            'last7'      => '7 ngày qua',
            'last30'     => '30 ngày qua',
            'this_month' => 'Tháng này',
            'last_month' => 'Tháng trước',
        );
    }

    private static function is_date($v) { return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]); }
    private static function is_month($v) { return is_string($v) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v); }

    /** Trả về ['from','to','preset','label','single_month' => 'YYYY-MM'|null] */
    public static function parse($q, $today = null) {
        if (!$today) $today = current_time('Y-m-d');
        $get = function ($k) use ($q) { return isset($q[$k]) ? sanitize_text_field(wp_unslash($q[$k])) : ''; };
        $p = $get('p');
        $from = $to = null;

        if ($p && isset(self::presets()[$p])) {
            switch ($p) {
                case 'today':      $from = $to = $today; break;
                case 'yesterday':  $from = $to = date('Y-m-d', strtotime($today . ' -1 day')); break;
                case 'last7':      $from = date('Y-m-d', strtotime($today . ' -6 day')); $to = $today; break;
                case 'last30':     $from = date('Y-m-d', strtotime($today . ' -29 day')); $to = $today; break;
                case 'last_month': $from = date('Y-m-01', strtotime(substr($today, 0, 7) . '-01 -1 month')); $to = date('Y-m-t', strtotime($from)); break;
                default:           $from = substr($today, 0, 7) . '-01'; $to = date('Y-m-t', strtotime($from)); $p = 'this_month';
            }
        } elseif (self::is_month($get('m1'))) {
            $m1 = $get('m1');
            $m2 = self::is_month($get('m2')) ? $get('m2') : $m1;
            if ($m2 < $m1) { $t = $m1; $m1 = $m2; $m2 = $t; }
            $from = $m1 . '-01'; $to = date('Y-m-t', strtotime($m2 . '-01')); $p = 'months';
        } elseif (self::is_date($get('from'))) {
            $from = $get('from');
            $to = self::is_date($get('to')) ? $get('to') : $from;
            if ($to < $from) { $t = $from; $from = $to; $to = $t; }
            $p = 'custom';
        } elseif (self::is_month($get('m'))) {
            $from = $get('m') . '-01'; $to = date('Y-m-t', strtotime($from)); $p = 'months';
        } else {
            $p = 'this_month';
            $from = substr($today, 0, 7) . '-01'; $to = date('Y-m-t', strtotime($from));
        }
        // Giới hạn tối đa 3 năm cho nhẹ
        if ((strtotime($to) - strtotime($from)) / 86400 > 1100) $from = date('Y-m-d', strtotime($to . ' -1100 day'));

        $single = (substr($from, 8) === '01' && $to === date('Y-m-t', strtotime($from))) ? substr($from, 0, 7) : null;
        return array('from' => $from, 'to' => $to, 'preset' => $p, 'label' => self::label($from, $to, $p), 'single_month' => $single);
    }

    public static function label($from, $to, $p = '') {
        $presets = self::presets();
        $d = function ($x) { return date('d/m/Y', strtotime($x)); };
        $mlabel = function ($x) { return 'tháng ' . (int) substr($x, 5, 2) . '/' . substr($x, 0, 4); };
        $range = ($from === $to) ? $d($from) : $d($from) . ' – ' . $d($to);
        if (isset($presets[$p])) return $presets[$p] . ' (' . $range . ')';
        $full_months = substr($from, 8) === '01' && $to === date('Y-m-t', strtotime($to));
        if ($full_months) {
            $m1 = substr($from, 0, 7); $m2 = substr($to, 0, 7);
            return $m1 === $m2 ? ucfirst($mlabel($m1)) : ucfirst($mlabel($m1)) . ' → ' . $mlabel($m2);
        }
        return $range;
    }

    /** Mảng tháng YYYY-MM giữa 2 ngày */
    public static function months($from, $to) {
        return TNAR_Calc::months_between(substr($from, 0, 7), substr($to, 0, 7));
    }

    /**
     * Thanh chọn khoảng ngày (HTML). $base: URL gốc (không có tham số khoảng ngày). $hidden: tham số giữ lại.
     */
    public static function picker($base, $r, $hidden = array()) {
        $h = '';
        foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
        $out = '<div class="rng">';
        $out .= '<div class="rng-presets">';
        foreach (self::presets() as $k => $label) {
            $url = add_query_arg(array_merge($hidden, array('p' => $k)), $base);
            $out .= '<a class="rng-btn' . ($r['preset'] === $k ? ' on' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        }
        $custom = in_array($r['preset'], array('custom', 'months'), true);
        $dl = function ($d) { return '<span class="rng-dl">' . esc_html(date('d/m/Y', strtotime($d))) . '</span>'; };
        // Điện thoại: chỉ hiện nút có sẵn, "Tuỳ chọn" gập lại; máy tính: luôn mở (JS bên dưới)
        $out .= '</div><details class="rng-more"' . ($custom ? ' open' : '') . '><summary>Tuỳ chọn ngày/tháng</summary><div class="rng-forms">';
        $out .= '<form method="get" action="' . esc_url($base) . '" class="rng-f">' . $h . '<span>Từ ngày</span><label class="rng-d"><input type="date" name="from" value="' . esc_attr($r['from']) . '" required>' . $dl($r['from']) . '</label><span>đến</span><label class="rng-d"><input type="date" name="to" value="' . esc_attr($r['to']) . '" required>' . $dl($r['to']) . '</label><button class="rng-go' . ($r['preset'] === 'custom' ? ' on' : '') . '">Xem</button></form>';
        $out .= '<form method="get" action="' . esc_url($base) . '" class="rng-f">' . $h . '<span>Từ tháng</span><input type="month" name="m1" value="' . esc_attr(substr($r['from'], 0, 7)) . '" required><span>đến</span><input type="month" name="m2" value="' . esc_attr(substr($r['to'], 0, 7)) . '" required><button class="rng-go' . ($r['preset'] === 'months' ? ' on' : '') . '">Xem</button></form>';
        $out .= '</div></details><div class="rng-label">Đang xem: <b>' . esc_html($r['label']) . '</b></div></div>';
        $out .= '<script>(function(){var d=document.querySelectorAll(".rng-more");if(window.innerWidth>600)for(var i=0;i<d.length;i++)d[i].open=true;'
            . 'var x=document.querySelectorAll(".rng-d input");for(var j=0;j<x.length;j++)x[j].addEventListener("change",function(){var v=this.value.split("-");if(v.length===3)this.nextElementSibling.textContent=v[2]+"/"+v[1]+"/"+v[0];});})();</script>';
        return $out;
    }

    public static function css() {
        return '.rng{background:#fff;border:1px solid #e3e7ef;border-radius:12px;padding:12px 14px;margin-bottom:16px}
.rng-presets{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px}.rng-btn{padding:6px 12px;border:1px solid #cfd5e1;border-radius:20px;color:#1d2433;font-size:13px;text-decoration:none;background:#fff}
.rng-btn:hover{border-color:#0b5cff;color:#0b5cff;text-decoration:none}.rng-btn.on{background:#0b5cff;border-color:#0b5cff;color:#fff}
.rng-forms{display:flex;flex-wrap:wrap;gap:10px 24px}.rng-f{display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:13px;color:#6b7385}
.rng-f input{font:inherit;font-size:13px;padding:5px 8px;border:1px solid #cfd5e1;border-radius:8px;color:#1d2433}
.rng-go{padding:6px 14px;border:1px solid #0b5cff;border-radius:8px;background:#fff;color:#0b5cff;font-weight:600;cursor:pointer;font-size:13px}.rng-go.on,.rng-go:hover{background:#0b5cff;color:#fff}
.rng-label{margin-top:8px;font-size:13px;color:#6b7385}
.rng-more>summary{cursor:pointer;font-size:13px;color:#0b5cff;font-weight:600;list-style:none;display:none}.rng-more>summary::-webkit-details-marker{display:none}
.rng-d{display:inline-flex;align-items:center;gap:6px}.rng-dl{font-size:12px;color:#1d2433;font-weight:600;white-space:nowrap}
@media(max-width:600px){.rng{padding:10px 12px}.rng-presets{margin-bottom:6px}.rng-btn{padding:6px 10px}.rng-more>summary{display:block;padding:4px 0}.rng-more>summary:before{content:"▸ "}.rng-more[open]>summary:before{content:"▾ "}
.rng-forms{flex-direction:column;gap:10px;margin-top:6px}.rng-f input{max-width:150px}}';
    }
}
