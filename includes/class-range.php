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
        // Điện thoại: chỉ hiện nút có sẵn, "Tuỳ chọn" gập lại; máy tính: luôn mở (JS bên dưới)
        $out .= '</div><details class="rng-more"' . ($custom ? ' open' : '') . '><summary>Tuỳ chọn ngày/tháng</summary><div class="rng-forms">';
        $out .= '<form method="get" action="' . esc_url($base) . '" class="rng-f">' . $h . '<span>Từ ngày</span>' . self::date_input('from', $r['from'], 'Từ ngày') . '<span>đến</span>' . self::date_input('to', $r['to'], 'Đến ngày') . '<button class="rng-go' . ($r['preset'] === 'custom' ? ' on' : '') . '">Xem</button></form>';
        $out .= '<form method="get" action="' . esc_url($base) . '" class="rng-f">' . $h . '<span>Từ tháng</span>' . self::month_input('m1', substr($r['from'], 0, 7), 'Từ tháng') . '<span>đến</span>' . self::month_input('m2', substr($r['to'], 0, 7), 'Đến tháng') . '<button class="rng-go' . ($r['preset'] === 'months' ? ' on' : '') . '">Xem</button></form>';
        $out .= '</div></details><div class="rng-label">Đang xem: <b>' . esc_html($r['label']) . '</b></div></div>';
        $out .= '<script>(function(){var d=document.querySelectorAll(".rng-more");if(window.innerWidth>600)for(var i=0;i<d.length;i++)d[i].open=true;})();</script>';
        $out .= self::dp_assets();
        return $out;
    }

    /* ---------- Ô chọn ngày/tháng kiểu Việt (1.4.1) ----------
     * Hiển thị dd/mm/yyyy (mm/yyyy), lịch nhỏ bật ra khi bấm; giá trị gửi lên nằm trong ô ẩn dạng yyyy-mm-dd (yyyy-mm).
     * Không dùng input type=date/month vì trình duyệt hiện theo ngôn ngữ máy (12/01/2026 kiểu Mỹ, "December 2026").
     */
    public static function date_input($name, $value, $label = '', $required = true, $extra = '') {
        $ok = is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m);
        return '<span class="dp" data-mode="d"><input type="text" class="dp-t" inputmode="numeric" autocomplete="off" maxlength="10" placeholder="dd/mm/yyyy" title="Ngày dạng dd/mm/yyyy, VD 01/12/2026" value="' . ($ok ? esc_attr($m[3] . '/' . $m[2] . '/' . $m[1]) : '') . '"' . ($label !== '' ? ' aria-label="' . esc_attr($label) . '"' : '') . ($required ? ' required' : '') . $extra . '><input type="hidden" name="' . esc_attr($name) . '" value="' . ($ok ? esc_attr($value) : '') . '"></span>';
    }

    public static function month_input($name, $value, $label = '', $required = true) {
        $ok = is_string($value) && preg_match('/^(\d{4})-(\d{2})$/', $value, $m);
        return '<span class="dp" data-mode="m"><input type="text" class="dp-t dp-tm" inputmode="numeric" autocomplete="off" maxlength="7" placeholder="mm/yyyy" title="Tháng dạng mm/yyyy, VD 12/2026" value="' . ($ok ? esc_attr($m[2] . '/' . $m[1]) : '') . '"' . ($label !== '' ? ' aria-label="' . esc_attr($label) . '"' : '') . ($required ? ' required' : '') . '><input type="hidden" name="' . esc_attr($name) . '" value="' . ($ok ? esc_attr($value) : '') . '"></span>';
    }

    private static $dp_done = false;

    /** CSS + JS lịch chọn ngày (in 1 lần mỗi trang) */
    public static function dp_assets() {
        if (self::$dp_done) return '';
        self::$dp_done = true;
        return '<style>.dp{position:relative;display:inline-block;vertical-align:middle}.dp .dp-t{width:118px;font-variant-numeric:tabular-nums}.dp .dp-tm{width:92px}
.dp-pop{position:fixed;z-index:100000;background:#fff;border:1px solid #cfd5e1;border-radius:10px;box-shadow:0 8px 24px rgba(15,24,48,.18);padding:8px;width:256px;font:13px/1.3 -apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1d2433;text-transform:none;letter-spacing:0}
.dp-h{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px}.dp-h b{font-size:14px}.dp-h button{border:0;background:#f1f3f8;border-radius:6px;width:30px;height:30px;cursor:pointer;font-size:17px;line-height:1;color:#1d2433}
.dp-g{display:grid;grid-template-columns:repeat(7,1fr);gap:2px;text-align:center}.dp-g i{font-style:normal;color:#6b7385;font-size:11px;padding:3px 0}
.dp-g button{border:0;background:none;border-radius:6px;padding:7px 0;cursor:pointer;font:inherit;color:#1d2433}.dp-g button:hover{background:#e7f0ff}.dp-g button.on{background:#0b5cff;color:#fff}.dp-g button.td{font-weight:700;box-shadow:inset 0 0 0 1px #b9cdfd}
.dp-m{grid-template-columns:repeat(3,1fr);gap:4px}.dp-m button{padding:11px 0}</style>'
            . '<script>(function(){if(window.tnarDP)return;window.tnarDP=1;'
            . 'function pad(n){return(n<10?"0":"")+n}var now=new Date(),today=now.getFullYear()+"-"+pad(now.getMonth()+1)+"-"+pad(now.getDate());'
            . 'function parse(md,v){v=(v||"").trim();var m;if(md==="m"){m=v.match(/^(\\d{1,2})[\\/.\\-](\\d{4})$/);if(!m||+m[1]<1||+m[1]>12)return null;return m[2]+"-"+pad(+m[1])}'
            . 'm=v.match(/^(\\d{1,2})[\\/.\\-](\\d{1,2})[\\/.\\-](\\d{4})$/);if(!m)return null;var d=+m[1],mo=+m[2],y=+m[3],t=new Date(y,mo-1,d);if(y<1900||t.getFullYear()!==y||t.getMonth()!==mo-1||t.getDate()!==d)return null;return y+"-"+pad(mo)+"-"+pad(d)}'
            . 'function show(md,iso){var p=iso.split("-");return md==="m"?p[1]+"/"+p[0]:p[2]+"/"+p[1]+"/"+p[0]}'
            . 'function mode(t){return t.parentNode.getAttribute("data-mode")}'
            . 'function hid(t){return t.parentNode.querySelector("input[type=hidden]")}'
            . 'function sync(t,fmt){var md=mode(t),h=hid(t),iso=parse(md,t.value);if(iso){h.value=iso;t.setCustomValidity("");if(fmt)t.value=show(md,iso)}else if(t.value.trim()===""&&!t.required){h.value="";t.value="";t.setCustomValidity("")}else{h.value="";t.setCustomValidity(md==="m"?"Nhập tháng dạng mm/yyyy, VD 12/2026":"Nhập ngày dạng dd/mm/yyyy, VD 01/12/2026")}}'
            . 'var cur=null;function close(){if(cur){if(cur.parentNode)cur.parentNode.removeChild(cur);cur=null}}'
            . 'function place(pop,t){var r=t.getBoundingClientRect(),vw=document.documentElement.clientWidth||window.innerWidth,vh=window.innerHeight,ph=pop.offsetHeight,pw=pop.offsetWidth,top=r.bottom+4;if(top+ph>vh-4&&r.top-4-ph>=4)top=r.top-4-ph;pop.style.top=Math.max(4,top)+"px";pop.style.left=Math.max(4,Math.min(r.left,vw-pw-4))+"px"}'
            . 'function open(t){close();var md=mode(t),h=hid(t),iso=parse(md,t.value)||h.value||today,y=+iso.slice(0,4),m=+iso.slice(5,7)||1;'
            . 'var pop=document.createElement("div");pop.className="dp-pop";pop.owner=t;document.body.appendChild(pop);cur=pop;'
            . 'function draw(){var x=\'<div class="dp-h"><button type="button" data-n="-1" aria-label="Trước">‹</button><b>\'+(md==="m"?"Năm "+y:"Tháng "+m+"/"+y)+\'</b><button type="button" data-n="1" aria-label="Sau">›</button></div>\';'
            . 'if(md==="m"){x+=\'<div class="dp-g dp-m">\';for(var i=1;i<=12;i++){var v=y+"-"+pad(i);x+=\'<button type="button" data-v="\'+v+\'" class="\'+(v===h.value?"on":"")+(v===today.slice(0,7)?" td":"")+\'">Tháng \'+i+"</button>"}x+="</div>"}'
            . 'else{x+=\'<div class="dp-g"><i>T2</i><i>T3</i><i>T4</i><i>T5</i><i>T6</i><i>T7</i><i>CN</i>\';var off=(new Date(y,m-1,1).getDay()+6)%7,n=new Date(y,m,0).getDate();for(var k=0;k<off;k++)x+="<span></span>";'
            . 'for(var d=1;d<=n;d++){var v2=y+"-"+pad(m)+"-"+pad(d);x+=\'<button type="button" data-v="\'+v2+\'" class="\'+(v2===h.value?"on":"")+(v2===today?" td":"")+\'">\'+d+"</button>"}x+="</div>"}pop.innerHTML=x;place(pop,t)}'
            . 'draw();'
            . 'pop.addEventListener("mousedown",function(e){e.preventDefault()});'
            . 'pop.addEventListener("click",function(e){e.stopPropagation();var b=e.target.closest("button");if(!b)return;if(b.hasAttribute("data-n")){var n=+b.getAttribute("data-n");if(md==="m")y+=n;else{m+=n;if(m<1){m=12;y--}if(m>12){m=1;y++}}draw();return}'
            . 'var v=b.getAttribute("data-v");h.value=v;t.value=show(md,v);t.setCustomValidity("");close();t.dispatchEvent(new Event("change",{bubbles:true}))})}'
            . 'function isT(el){return el&&el.classList&&el.classList.contains("dp-t")}'
            . 'document.addEventListener("focusin",function(e){if(isT(e.target))open(e.target)});'
            . 'document.addEventListener("focusout",function(e){if(isT(e.target))sync(e.target,true)});'
            . 'document.addEventListener("click",function(e){if(isT(e.target)){if(!cur||cur.owner!==e.target)open(e.target);return}if(cur&&!cur.contains(e.target))close()});'
            . 'document.addEventListener("input",function(e){if(isT(e.target))sync(e.target,false)});'
            . 'document.addEventListener("keydown",function(e){if(e.key==="Escape"||e.key==="Tab"||e.key==="Enter")close()});'
            . 'function follow(e){if(!cur||(e&&e.target&&e.target.nodeType===1&&cur.contains(e.target)))return;var r=cur.owner.getBoundingClientRect();if(!cur.owner.isConnected||r.bottom<0||r.top>window.innerHeight)close();else place(cur,cur.owner)}'
            . 'window.addEventListener("scroll",follow,true);window.addEventListener("resize",function(){follow()});'
            . 'document.addEventListener("submit",function(e){var x=e.target.querySelectorAll?e.target.querySelectorAll(".dp-t"):[];for(var i=0;i<x.length;i++){sync(x[i],true);if(!x[i].checkValidity()){e.preventDefault();e.stopImmediatePropagation();x[i].reportValidity();close();return}}},true);'
            . '})();</script>';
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
@media(max-width:600px){.rng{padding:10px 12px}.rng-presets{margin-bottom:6px}.rng-btn{padding:6px 10px}.rng-more>summary{display:block;padding:4px 0}.rng-more>summary:before{content:"▸ "}.rng-more[open]>summary:before{content:"▾ "}
.rng-forms{flex-direction:column;gap:10px;margin-top:6px}}';
    }
}
