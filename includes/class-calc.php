<?php
/**
 * Công thức tính tiền – hàm thuần (không đụng DB) để dễ kiểm thử.
 *
 * Mỗi tháng (1.5.2):
 *   chi phí  = tổng chi tiêu FB + Google (VNĐ, làm tròn)
 *   phí DV   = % CỘNG THÊM trên ngân sách, tách từ SỐ TIỀN KHÁCH NẠP: phí = tiền nạp × r / (100 + r)
 *              (VD nạp 550.000, r = 10% → phí 50.000, ngân sách QC đã gồm VAT 500.000) – theo ngày nạp; % riêng của
 *              khách, hoặc theo bậc: 15% nếu tổng khoản nạp dương của tháng < ngưỡng 10tr, 10% nếu >= ngưỡng;
 *              khoản âm/hoàn tiền → hoàn phí cùng công thức; số dư đầu kỳ không tính phí
 *              HOẶC số tiền cố định (1.5.3, xem fixed_step()): tháng có chi tiêu tính phí nếu có đợt CK chờ tính phí,
 *              hoặc nếu tiền dư đầu tháng không đủ phủ chi phí + VAT của tháng; 1 tháng tối đa 1 lần phí
 *   VAT      = chi phí quảng cáo × 10% (KHÔNG tính trên phí DV)
 *   phải thu = chi phí + phí DV + VAT
 *   dư cuối  = dư đầu (= dư cuối tháng trước) + tiền khách chuyển trong tháng − phải thu
 * Tháng đã chốt trước 1.5.2 (params không có "r") giữ cách tính cũ (phí % trên chi phí) khi tính lại → không sinh điều chỉnh.
 */
if (!defined('ABSPATH')) exit;

class TNAR_Calc {

    /** % phí áp dụng cho một tháng (chỉ dùng khi fee_type = percent) */
    public static function fee_rate($month_spend, $client, $s) {
        // % riêng của khách (nếu có nhập, kể cả 0 = miễn phí DV). NULL/'' = theo bậc
        if (isset($client['fee_percent']) && $client['fee_percent'] !== '' && $client['fee_percent'] !== null) {
            return max(0.0, (float) $client['fee_percent']);
        }
        return ($month_spend >= (float) $s['tier_threshold']) ? (float) $s['fee_high'] : (float) $s['fee_low'];
    }

    /** Ngày bắt đầu tính của khách (YYYY-MM-DD) */
    public static function start_date($client) {
        $d = $client['start_date'] ?? '';
        if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return $d;
        return $client['start_month'] . '-01';
    }

    /** Tháng $mo có phải tháng lẻ đầu tiên (bắt đầu sau ngày 01) → không tính phí cố định */
    public static function skip_fixed_fee($client, $mo) {
        $sd = self::start_date($client);
        return substr($sd, 0, 7) === $mo && substr($sd, 8, 2) !== '01';
    }

    /**
     * Tính tiền của 1 tháng.
     * $fee_on (1.5.2, phí cố định): true/false = tháng này có tính phí cố định không (theo fixed_plan());
     * null = cách cũ (tháng có chi tiêu và không phải tháng lẻ đầu tiên) – chỉ dùng khi không có thông tin chuyển khoản.
     * $pay (1.5.2, phí %): ['net' => tổng tiền nạp của tháng (gồm khoản âm), 'pos' => tổng khoản dương] → phí = fee_from_deposit(net, %),
     * % theo bậc xét bằng 'pos'. null = cách cũ (phí % trên chi phí) – chỉ dùng cho tháng chốt trước 1.5.2.
     */
    public static function month_charge($spend, $client, $s, $mo = null, $fee_on = null, $pay = null) {
        $spend = (int) round((float) $spend);
        $rate  = 0.0;
        if (($client['fee_type'] ?? 'percent') === 'fixed') {
            $on  = $fee_on === null ? !($mo && self::skip_fixed_fee($client, $mo)) : (bool) $fee_on;
            $fee = ($spend > 0 && $on) ? (int) round((float) $client['fee_fixed']) : 0;
        } elseif (is_array($pay)) {
            $net  = (int) round((float) ($pay['net'] ?? 0));
            $rate = self::fee_rate((int) round((float) ($pay['pos'] ?? max(0, $net))), $client, $s);
            $fee  = self::fee_from_deposit($net, $rate);
        } else {
            $rate = self::fee_rate($spend, $client, $s);
            $fee  = (int) round($spend * $rate / 100);
        }
        $vat   = self::vat_of($spend, $s);
        return array(
            'spend'    => $spend,
            'fee_rate' => $rate,
            'fee'      => $fee,
            'vat'      => $vat,
            'total'    => $spend + $fee + $vat,
        );
    }

    /**
     * 1.5.2: phí dịch vụ % tách từ số tiền khách nạp. Phí là r% CỘNG THÊM trên ngân sách quảng cáo (ngân sách đã gồm VAT):
     *   tiền nạp = ngân sách × (1 + r)  →  phí = round(tiền nạp × r / (100 + r)), ngân sách = tiền nạp − phí.
     * VD r = 10%: 550.000 → 50.000; 1.100.000 → 100.000; 5.000.000 → 454.545 (ngân sách 4.545.455 = chi phí 4.132.232 + VAT 413.223).
     * Số âm (hoàn tiền) → phí âm (hoàn phí) cùng công thức. Khoảng ngày: round(luỹ_kế_tới_to) − round(luỹ_kế_trước_from).
     */
    public static function fee_from_deposit($amount, $rate) {
        $rate = (float) $rate;
        if ($rate <= 0) return 0;
        return (int) round((float) $amount * $rate / (100 + $rate));
    }

    /** VAT chỉ tính trên chi phí quảng cáo (số nguyên VNĐ) */
    public static function vat_of($spend, $s) {
        return (int) round((float) $spend * (float) $s['vat_rate'] / 100);
    }

    /**
     * 1.5.3 – Quyết định phí cố định của 1 tháng (gọi tuần tự theo tháng trong ledger(), vì cần số dư đầu tháng).
     * Xét tháng có chi tiêu (làm tròn > 0, sau ngày bắt đầu):
     *  (1) có "đợt CK chờ tính phí" (pending) → tính phí, pending = 0.
     *      pending bật khi: tháng có khoản nạp dương (kể cả chính tháng đó); số dư đầu kỳ > 0 (tháng bắt đầu).
     *      Tháng lẻ đầu tiên (bắt đầu sau ngày 01): miễn phí, KHÔNG tiêu pending → phí tính vào tháng kế tiếp có chi tiêu.
     *      Tháng có khoản nạp mà không chi tiêu: pending giữ sang tháng sau.
     *  (2) không có pending: tháng chạy hoàn toàn bằng tiền dư (dư đầu tháng ≥ chi phí + VAT của tháng) → không phí;
     *      ngược lại (đầu tháng đang nợ/0, hoặc tiền dư không đủ phủ) → tính phí.
     *  (3) tối đa 1 phí/tháng.
     * $rule: 3 = quy tắc này (tháng chưa chốt hoặc chốt bằng 1.5.3); 2 = tháng chốt 1.5.2 (phí = pending, tháng lẻ không phí);
     * 1 = tháng chốt trước 1.5.2 (phí khi có chi tiêu, trừ tháng lẻ). Tháng chốt chỉ dùng $rule để tính lại (không sinh điều chỉnh
     * do đổi quy tắc); pending ra khỏi tháng luôn theo (1) để tính tiếp các tháng sau.
     * @return array ['in','out','charge','skip','cover','rule']
     */
    public static function fixed_step($in, $sp, $skip, $opening, $vat, $rule = 3) {
        $cover = $opening >= $sp + $vat;
        if ($sp <= 0 || $skip) $charge = false;
        elseif ($rule <= 1) $charge = true;
        elseif ($rule === 2) $charge = (bool) $in;
        else $charge = $in || !$cover;
        $out = ($in && $sp > 0 && !$skip) ? 0 : ($in ? 1 : 0);
        return array('in' => $in ? 1 : 0, 'out' => $out, 'charge' => $charge, 'skip' => $skip, 'cover' => $cover, 'rule' => $rule);
    }

    /** Kế hoạch phí cố định ['YYYY-MM' => fixed_step()] – chạy sổ cái (cần số dư từng tháng) */
    public static function fixed_plan($client, $spend_by_month, $pay_months, $upto, $closings = array(), $paid_by_month = null, $s = null) {
        if ($s === null) $s = array('vat_rate' => 10, 'tier_threshold' => 10000000, 'fee_low' => 15, 'fee_high' => 10);
        $plan = array();
        foreach (self::ledger($client, $spend_by_month, $paid_by_month === null ? $pay_months : $paid_by_month, $s, $upto, $closings, $pay_months) as $mo => $r) $plan[$mo] = $r['fx'];
        return $plan;
    }

    /** ['YYYY-MM' => số tiền chuyển] → ['YYYY-MM' => tổng khoản dương] (dùng khi không có danh sách từng khoản: tổng tháng > 0) */
    public static function pos_months($paid_by_month) {
        $out = array();
        foreach ((array) $paid_by_month as $mo => $a) if ((float) $a > 0) $out[$mo] = (int) round((float) $a);
        return $out;
    }

    /** Tháng chốt theo quy tắc 1.5.2 (params.r >= 2: phí % trên tiền nạp) */
    public static function closing_rule($k) {
        $p = $k['params'] ?? array();
        if (is_string($p)) $p = json_decode($p, true);
        return is_array($p) && isset($p['r']) ? (int) $p['r'] : 1;
    }

    /** ['YYYY-MM' => bool] tháng tính phí cố định, từ fixed_plan() hoặc sổ cái (mỗi dòng có 'fx') */
    public static function fee_on_map($plan) {
        $out = array();
        foreach ((array) $plan as $mo => $x) $out[$mo] = !empty($x['fx']) ? !empty($x['fx']['charge']) : !empty($x['charge']);
        return $out;
    }

    /**
     * Lý do phí cố định = 0 ở tháng có chi tiêu (để hiện "Phí dịch vụ: 0 đ (…)"); '' = không cần ghi chú.
     * $row: dòng sổ cái; $client: tham số khách của tháng đó (tháng chốt: tham số lúc chốt).
     */
    public static function fee_zero_reason($row, $client, $mo) {
        if (!$row || ($client['fee_type'] ?? 'percent') !== 'fixed' || (int) $row['fee'] !== 0 || (int) $row['spend'] <= 0) return '';
        $fx = $row['fx'] ?? null;
        if (self::skip_fixed_fee($client, $mo)) return ($fx && !empty($fx['in']) && (int) ($fx['rule'] ?? 3) >= 3) ? 'tháng lẻ đầu tiên (phí tính vào tháng sau)' : 'tháng lẻ đầu tiên không tính phí cố định';
        if ($fx && (int) ($fx['rule'] ?? 3) === 2) return 'tháng không có chuyển khoản mới'; // tháng chốt bằng 1.5.2
        return 'chạy bằng tiền dư của đợt chuyển trước';
    }

    /** Danh sách tháng 'YYYY-MM' từ $from đến $to (bao gồm cả 2 đầu) */
    public static function months_between($from, $to) {
        $out = array();
        if (!preg_match('/^\d{4}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}$/', $to) || $from > $to) {
            return $out;
        }
        list($y, $m) = array_map('intval', explode('-', $from));
        $guard = 0;
        while ($guard++ < 600) {
            $key = sprintf('%04d-%02d', $y, $m);
            $out[] = $key;
            if ($key === $to) break;
            $m++;
            if ($m > 12) { $m = 1; $y++; }
        }
        return $out;
    }

    /**
     * Sổ cái theo tháng.
     * @param array  $client         dòng khách (fee_type, fee_fixed, fee_percent, opening_balance, start_month)
     * @param array  $spend_by_month ['YYYY-MM' => chi phí]
     * @param array  $paid_by_month  ['YYYY-MM' => tiền khách chuyển]
     * @param array  $s              cài đặt
     * @param string $upto           tháng cuối cần tính 'YYYY-MM'
     * @param array  $closings       (1.4.1) tháng đã chốt ['YYYY-MM' => dòng bảng tnar_closings (params: mảng hoặc JSON)]
     * @return array ['YYYY-MM' => [spend, fee_rate, fee, vat, charge, adj, adjust, total, opening, paid, closing, closed]]
     *
     * Chốt sổ (1.4.1):
     * - Tháng đã chốt dùng số đã lưu (spend/fee/vat/total/paid/opening/closing); dư đầu tháng sau = dư cuối đã chốt.
     * - Số tính lại của tháng đã chốt (chi phí mới × tham số phí/VAT lúc chốt) khác số đã lưu → chênh lệch
     *   (phải thu mới − phải thu chốt − tiền chuyển ghi thêm sau khi chốt − lệch số dư đầu) đưa vào tháng CHƯA chốt kế tiếp
     *   thành dòng "Điều chỉnh tháng X" (cộng vào phải thu, có thể âm).
     * - Tháng đã chốt có thể đã "hấp thụ" điều chỉnh của tháng chốt trước nó (params.adj) → chỉ phần còn lại được chuyển tiếp.
     * - Đổi phí/VAT trong Cài đặt không ảnh hưởng tháng đã chốt (tính lại bằng tham số lưu lúc chốt).
     * 1.5.2:
     * @param array|null $pay_months     ['YYYY-MM' => tổng khoản nạp DƯƠNG] (bậc phí %, đợt CK phí cố định); null = suy từ tổng tháng > 0
     * - Phí % = % × tiền nạp của tháng (paid_by_month, gồm khoản âm); bậc xét bằng tổng khoản dương của tháng.
     * - Tháng chốt trước 1.5.2 tính lại theo cách cũ (phí % trên chi phí, phí cố định cách cũ) → không sinh điều chỉnh do đổi quy tắc.
     */
    public static function ledger($client, $spend_by_month, $paid_by_month, $s, $upto, $closings = array(), $pay_months = null) {
        $start = $client['start_month'];
        if ($pay_months === null) $pay_months = self::pos_months($paid_by_month);
        // 1.5.3: phí cố định quyết định tuần tự theo tháng (fixed_step): pending = đợt CK chờ tính phí
        $pend = ((int) round((float) ($client['opening_balance'] ?? 0)) > 0) ? 1 : 0;
        // Nếu có chi tiêu/tiền chuyển trước tháng bắt đầu thì vẫn bắt đầu từ tháng bắt đầu (bỏ qua dữ liệu cũ hơn)
        $rows = array();
        $balance = (int) round((float) ($client['opening_balance'] ?? 0));
        $pending = array(); // [tháng gốc => số tiền cộng vào phải thu]
        foreach (self::months_between($start, $upto) as $mo) {
            $paid = (int) round((float) ($paid_by_month[$mo] ?? 0));
            $sp   = (int) round((float) ($spend_by_month[$mo] ?? 0));
            $in   = ($pend || !empty($pay_months[$mo])) ? 1 : 0;
            if (isset($closings[$mo])) {
                $k = $closings[$mo];
                list($cl, $ss, $absorbed) = self::closing_params($k, $client, $s);
                $rule = self::closing_rule($k);
                $pp = $k['params'] ?? array();
                if (is_string($pp)) $pp = json_decode($pp, true);
                // giữ đợt CK lưu lúc chốt; khoản CK ghi thêm sau khi chốt vẫn được xét (như mọi số liệu cập nhật sau chốt)
                if ($rule >= 2 && is_array($pp) && isset($pp['fx']['in'])) $in = ((int) $pp['fx']['in'] || $in) ? 1 : 0;
                $fx = self::fixed_step($in, $sp, self::skip_fixed_fee($cl, $mo), (int) $k['opening'], self::vat_of($sp, $ss), min(3, $rule));
                $pend = $fx['out'];
                $pay = $rule >= 2 ? array('net' => $paid, 'pos' => (int) ($pay_months[$mo] ?? 0)) : null;
                $live = self::month_charge($spend_by_month[$mo] ?? 0, $cl, $ss, $mo, $fx['charge'], $pay);
                $k_adj = (int) ($k['adj'] ?? 0);
                $d_charge = $live['total'] - ((int) $k['total'] - $k_adj);
                $d_paid   = $paid - (int) $k['paid'];
                $d_open   = $balance - (int) $k['opening'];
                foreach ($absorbed as $src => $a) $pending[$src] = ($pending[$src] ?? 0) - (int) $a;
                $drift = $d_charge - $d_paid - $d_open;
                if ($drift !== 0) $pending[$mo] = ($pending[$mo] ?? 0) + $drift;
                $items = array();
                foreach ($absorbed as $src => $a) if ((int) $a !== 0) $items[] = array('month' => (string) $src, 'amount' => (int) $a);
                $rows[$mo] = array(
                    'spend' => (int) $k['spend_fb'] + (int) $k['spend_gg'], 'fb' => (int) $k['spend_fb'], 'gg' => (int) $k['spend_gg'],
                    'fee_rate' => (float) ($k['fee_rate'] ?? 0), 'fee' => (int) $k['fee'], 'vat' => (int) $k['vat'],
                    'charge' => (int) $k['total'] - $k_adj, 'adj' => $k_adj, 'adjust' => $items, 'total' => (int) $k['total'],
                    'opening' => (int) $k['opening'], 'paid' => (int) $k['paid'], 'closing' => (int) $k['closing'],
                    'closed' => (string) ($k['closed_at'] ?? '1'),
                    'drift' => array('charge' => $d_charge, 'paid' => $d_paid, 'open' => $d_open, 'live_total' => $live['total']),
                    'fx' => $fx, 'rule' => $rule,
                );
                $balance = (int) $k['closing'];
                continue;
            }
            $fx = self::fixed_step($in, $sp, self::skip_fixed_fee($client, $mo), $balance, self::vat_of($sp, $s), 3);
            $pend = $fx['out'];
            $c = self::month_charge($spend_by_month[$mo] ?? 0, $client, $s, $mo, $fx['charge'], array('net' => $paid, 'pos' => (int) ($pay_months[$mo] ?? 0)));
            $c['fx'] = $fx;
            $c['rule'] = 3;
            $items = array(); $adj = 0;
            foreach ($pending as $src => $a) if ((int) $a !== 0) { $items[] = array('month' => (string) $src, 'amount' => (int) $a); $adj += (int) $a; }
            $pending = array();
            $c['charge']  = $c['total'];
            $c['adj']     = $adj;
            $c['adjust']  = $items;
            $c['total']   = $c['charge'] + $adj;
            $c['opening'] = $balance;
            $c['paid']    = $paid;
            $c['closing'] = $balance + $paid - $c['total'];
            $c['closed']  = '';
            $balance = $c['closing'];
            $rows[$mo] = $c;
        }
        return $rows;
    }

    /**
     * Tham số tính tiền lưu lúc chốt → [client', settings', điều chỉnh đã hấp thụ ['YYYY-MM' => số tiền]]
     * params = {"s":{vat_rate,tier_threshold,fee_low,fee_high},"c":{fee_type,fee_percent,fee_fixed,start_date,start_month},"adj":{...}}
     */
    public static function closing_params($k, $client, $s) {
        $p = $k['params'] ?? array();
        if (is_string($p)) $p = json_decode($p, true);
        if (!is_array($p)) $p = array();
        $cl = array_merge($client, is_array($p['c'] ?? null) ? $p['c'] : array());
        $ss = array_merge($s, is_array($p['s'] ?? null) ? $p['s'] : array());
        $adj = is_array($p['adj'] ?? null) ? $p['adj'] : array();
        return array($cl, $ss, $adj);
    }

    /** Tham số cần lưu khi chốt (để tính lại tháng đã chốt không phụ thuộc Cài đặt/phí khách sau này) */
    public static function closing_snapshot($client, $s, $adjust_items, $fx = null, $row = null) {
        $adj = array();
        foreach ((array) $adjust_items as $it) $adj[$it['month']] = ($adj[$it['month']] ?? 0) + (int) $it['amount'];
        $out = array(
            's'   => array('vat_rate' => (float) $s['vat_rate'], 'tier_threshold' => (float) $s['tier_threshold'], 'fee_low' => (float) $s['fee_low'], 'fee_high' => (float) $s['fee_high']),
            'c'   => array('fee_type' => $client['fee_type'] ?? 'percent', 'fee_percent' => $client['fee_percent'] ?? null, 'fee_fixed' => (int) ($client['fee_fixed'] ?? 0), 'start_date' => self::start_date($client), 'start_month' => $client['start_month']),
            'adj' => $adj,
        );
        // 1.5.2: trạng thái đợt CK chưa tính phí cố định (in = đầu tháng sau khi xét CK trong tháng, out = cuối tháng)
        if (is_array($fx) && isset($fx['in'])) $out['fx'] = array('in' => (int) $fx['in'], 'out' => (int) $fx['out']);
        // r: quy tắc lúc chốt (2 = 1.5.2, 3 = 1.5.3 – phí cố định theo đợt CK + tiền dư); phí % trên tiền nạp từ r >= 2
        if (is_array($row)) $out['r'] = (int) ($row['rule'] ?? 3);
        return $out;
    }

    /**
     * Tính tiền cho một khoảng ngày bất kỳ.
     * - Chi phí mỗi tháng làm tròn về số nguyên VNĐ trước khi tính (giống sổ cái).
     * - Phí cố định: tháng nào có chi tiêu (đã làm tròn > 0) NẰM TRONG khoảng VÀ tháng đó tính phí ($fee_on[tháng], theo
     *   fixed_plan(); null = cách cũ: mọi tháng trừ tháng lẻ đầu tiên) → cộng trọn phí tháng đó.
     * - Phí % trên chi phí (chỉ còn dùng cho tháng chốt trước 1.5.2; từ 1.5.2 range_summary truyền mức 0% và tính phí %
     *   theo tiền nạp riêng): mức % xét theo chi phí CẢ THÁNG (làm tròn). Phí và VAT tính kiểu luỹ kế trong tháng:
     *   round(luỹ_kế_đến_to × r) − round(luỹ_kế_trước_from × r) → cộng các khoảng liền nhau = cả tháng,
     *   khoảng trọn tháng = sổ cái.
     * - Tháng trước tháng bắt đầu tính của khách: bỏ qua.
     * @param array $range_by_month  ['YYYY-MM' => chi phí trong khoảng]
     * @param array $full_by_month   ['YYYY-MM' => chi phí cả tháng]
     * @param array $before_by_month ['YYYY-MM' => chi phí từ đầu tháng (tính từ ngày bắt đầu) tới ngày trước from]
     */
    public static function range_charge($client, $range_by_month, $full_by_month, $s, $before_by_month = array(), $fee_on = null) {
        $spend = 0; $fee = 0; $vat = 0; $rates = array();
        $fixed = (($client['fee_type'] ?? 'percent') === 'fixed');
        foreach ($range_by_month as $mo => $sp) {
            if ($mo < $client['start_month']) continue;
            $before = (int) round((float) ($before_by_month[$mo] ?? 0));
            $cum    = (int) round((float) ($before_by_month[$mo] ?? 0) + (float) $sp);
            $sp     = $cum - $before;
            $spend += $sp;
            if ($fixed) {
                $on = $fee_on === null ? !self::skip_fixed_fee($client, $mo) : !empty($fee_on[$mo]);
                if ($sp > 0 && $on) $fee += (int) round((float) $client['fee_fixed']);
            } else {
                $full = isset($full_by_month[$mo]) ? (int) round((float) $full_by_month[$mo]) : $cum;
                $rate = self::fee_rate($full, $client, $s);
                $rates[] = $rate;
                $fee += (int) round($cum * $rate / 100) - (int) round($before * $rate / 100);
            }
            $vat += self::vat_of($cum, $s) - self::vat_of($before, $s);
        }
        $rates = array_values(array_unique($rates));
        return array('spend' => $spend, 'fee' => $fee, 'vat' => $vat, 'total' => $spend + $fee + $vat, 'rates' => $rates);
    }

    /**
     * Tiền bị trừ mỗi ngày (đã gồm VAT) dựa trên chi tiêu trung bình/ngày.
     * 1.5.2: phí % trừ ngay khi khách nạp (không trừ dần theo chi tiêu); phí cố định trừ trọn trong tháng tính phí
     * → cả 2 cách đều không cộng phí vào mức trừ hằng ngày: avg × (1 + VAT%). ($current_rate giữ để tương thích.)
     */
    public static function daily_burn($avg_daily_spend, $client, $current_rate, $s) {
        return $avg_daily_spend * (1 + (float) $s['vat_rate'] / 100);
    }

    /** Số ngày còn chạy được; null nếu không chi tiêu (không xác định) */
    public static function days_left($balance, $burn) {
        if ($burn <= 0) return null;
        return $balance / $burn;
    }
    /**
     * Số tiền gợi ý nạp để đủ chạy $days ngày (làm tròn LÊN tới 100.000 đ).
     * amount = ceil(max(0, burn × days − balance) / 100.000) × 100.000 ; không cần nạp → 0 (không điền số tiền).
     * burn ≤ 0 (QC đang dừng – thường vì hết tiền) tính như burn = 0: số dư âm vẫn gợi ý nạp đủ phần đang thiếu.
     */
    public static function topup_amount($balance, $burn, $days = 15, $rate = 0.0) {
        $burn = max(0.0, (float) $burn);
        $need = (int) round($burn * $days - (float) $balance);
        if ($need <= 0) return 0;
        // 1.5.2: phí % cộng thêm trên ngân sách → nạp X thì còn X / (1 + r) cho quảng cáo (đã gồm VAT) → cần nạp need × (1 + r)
        $rate = (float) $rate;
        if ($rate > 0) $need = (int) ceil(round($need * (1 + $rate / 100), 4));
        return intdiv($need + 99999, 100000) * 100000;
    }

    /**
     * 1.5.2: % phí áp cho số tiền gợi ý nạp (khách %): % riêng; theo bậc → mức thấp, nếu số nạp (đã cộng phí) đạt ngưỡng
     * thì mức cao (bậc xét theo riêng khoản nạp gợi ý). Khách phí cố định: 0.
     */
    public static function topup_rate($client, $s, $balance, $burn, $days = 15) {
        if (($client['fee_type'] ?? 'percent') === 'fixed') return 0.0;
        if (isset($client['fee_percent']) && $client['fee_percent'] !== '' && $client['fee_percent'] !== null) return max(0.0, (float) $client['fee_percent']);
        $low = (float) $s['fee_low'];
        return self::topup_amount($balance, $burn, $days, $low) >= (float) $s['tier_threshold'] ? (float) $s['fee_high'] : $low;
    }

    /** Số tiền gợi ý nạp đủ $days ngày (đã cộng phần phí % bị trừ khi nạp) */
    public static function topup_for($client, $s, $balance, $burn, $days = 15) {
        $r = self::topup_rate($client, $s, $balance, $burn, $days);
        $a = self::topup_amount($balance, $burn, $days, $r);
        // theo bậc: nạp theo mức cao mà chưa tới ngưỡng thì thực tế bị mức thấp → nạp tròn ngưỡng (vẫn đủ: ngưỡng/(1+cao) > số cần)
        $tier = ($client['fee_type'] ?? 'percent') !== 'fixed' && !(isset($client['fee_percent']) && $client['fee_percent'] !== '' && $client['fee_percent'] !== null);
        if ($tier && $a > 0 && $r === (float) $s['fee_high'] && $a < (float) $s['tier_threshold']) $a = intdiv((int) ceil((float) $s['tier_threshold']) + 99999, 100000) * 100000;
        return $a;
    }

    /**
     * Tìm khách từ nội dung chuyển khoản đã tách token (giữ thứ tự, chữ hoa, không dấu).
     * Hợp lệ: cặp liền nhau "NAP" + MÃ, hoặc dính liền "NAPMÃ". $codes: ['MÃ' => [client_id, ...]] (gồm cả KH{id}).
     * Trả về ['client' => id|0, 'hits' => [id...], 'suggest' => id|0]
     *   client  = đúng 1 khách khớp → ghi tự động; 0 → chờ duyệt
     *   suggest = có mã của đúng 1 khách trong nội dung (dù thiếu NAP) → gợi ý khi duyệt tay
     */
    public static function match_nap($tokens, $codes) {
        $hits = array();
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            $code = null;
            if ($t === 'NAP' && $i + 1 < $n) $code = $tokens[$i + 1];
            elseif (strlen($t) > 3 && strpos($t, 'NAP') === 0 && isset($codes[substr($t, 3)])) $code = substr($t, 3);
            if ($code !== null && isset($codes[$code])) foreach ($codes[$code] as $cid) $hits[(int) $cid] = true;
        }
        $seen = array();
        foreach ($tokens as $t) {
            if (isset($codes[$t])) foreach ($codes[$t] as $cid) $seen[(int) $cid] = true;
        }
        return array(
            'client'  => count($hits) === 1 ? (int) key($hits) : 0,
            'hits'    => array_keys($hits),
            'suggest' => count($hits) === 1 ? (int) key($hits) : (count($hits) === 0 && count($seen) === 1 ? (int) key($seen) : 0),
        );
    }
    /* ---------- Đọc sao kê dán tay (ngân hàng chưa nối SePay) ---------- */

    /** Ô/tiền: '+3.500.000', '1,000,000', '1000000 VND', '3.500.000,00', '-200.000' → ['sign' => '+|-|', 'value' => int, 'sep' => bool] | null */
    public static function money_token($t) {
        $t = trim((string) $t);
        if (!preg_match('/^([+-])?\s*(\d{1,3}(?:[.,]\d{3})+|\d+)(?:[.,]\d{1,2})?\s*(?:VND|VNĐ|đ|d)?$/iu', $t, $m)) return null;
        return array('sign' => $m[1], 'value' => (int) preg_replace('/\D+/', '', $m[2]), 'sep' => (bool) preg_match('/[.,]/', $m[2]) || preg_match('/(VND|VNĐ|đ)$/iu', $t));
    }

    /** Tìm ngày (+ giờ) đầu tiên trong dòng → [Y-m-d, phần đã khớp] | null */
    public static function find_date($line) {
        $re = '/(?<!\d)(?:(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})|(\d{4})[\/-](\d{1,2})[\/-](\d{1,2}))(?!\d)(?:(?:\s+|T)\d{1,2}:\d{2}(?::\d{2})?)?/u';
        if (!preg_match($re, $line, $m)) return null;
        if (!empty($m[4])) { $y = (int) $m[4]; $mo = (int) $m[5]; $d = (int) $m[6]; } else { $d = (int) $m[1]; $mo = (int) $m[2]; $y = (int) $m[3]; }
        if (!checkdate($mo, $d, $y)) return null;
        return array(sprintf('%04d-%02d-%02d', $y, $mo, $d), $m[0]);
    }

    /**
     * Đọc các dòng sao kê dán từ app/web ngân hàng hoặc Excel. Mỗi giao dịch 1 dòng; cột cách nhau tab hoặc ≥ 2 khoảng trắng
     * (hoặc 1 khoảng trắng: "2026-12-01 3500000 NAP DBKIA").
     * Chọn số tiền: số có dấu "+" > cột "Ghi có/Có/Credit" (theo dòng tiêu đề nếu có) > số đầu tiên sau ngày.
     * Bỏ qua: dòng không có ngày/số tiền, tiền ra (số có dấu "-" mà không có số "+", hoặc cột Ghi có trống/0).
     * @return array [['date','amount','content','line'], ...]
     */
    public static function parse_statement($text, &$ambiguous = null) {
        $out = array();
        $ambiguous = 0;   // số dòng bỏ qua vì không xác định được cột "Ghi có" (ô trống bị gộp khi copy dạng khoảng trắng)
        $credit_col = null; $head_n = 0;
        $text = (string) $text;
        // Byte UTF-8 hỏng (file xuất bảng mã cũ, cắt giữa ký tự) làm preg_* /u trả về false → thay bằng "?" để không lỗi PHP 8
        if (function_exists('mb_check_encoding') && !mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $raw = trim(str_replace("\xC2\xA0", ' ', $line), " \r\n");
            if (trim($raw) === '') continue;
            // Có tab (copy từ Excel) hoặc "|": giữ cả ô trống để vị trí cột khớp dòng tiêu đề.
            // Cách nhau ≥ 2 khoảng trắng: ô trống bị gộp mất → vị trí cột chỉ tin được khi số ô bằng dòng tiêu đề.
            $keep = strpos($raw, "\t") !== false || substr_count($raw, '|') >= 2;
            if (strpos($raw, "\t") !== false) $cells = array_map('trim', explode("\t", $raw));
            elseif ($keep) $cells = array_map('trim', explode('|', trim($raw, " |")));
            else $cells = array_values(array_filter(array_map('trim', preg_split('/\s{2,}|\s*\|\s*/u', $raw)), 'strlen'));
            $raw = trim($raw);
            $dt = self::find_date($raw);
            if (!$dt) {
                // Dòng tiêu đề: nhớ vị trí cột "Ghi có" + số cột
                foreach ($cells as $i => $c) {
                    if (preg_match('/^(s[ốo] ti[ềe]n )?(ghi c[óo]|c[óo]|credit|ti[ềe]n v[àa]o|ps c[óo]|ph[áa]t sinh c[óo])( \(.*\))?$/iu', $c)) { $credit_col = $i; $head_n = count($cells); break; }
                }
                continue;
            }
            // Cột theo tiêu đề (đếm trên dòng gốc, ô trống ở giữa bị gộp nên chỉ dùng khi số ô khớp tiêu đề hoặc ô đó là tiền)
            $amount = null; $amount_cell = null; $skip = false; $others = array();
            $rest_cells = array();
            foreach ($cells as $i => $c) {
                $c2 = trim(str_replace($dt[1], ' ', $c));
                if ($c2 === '' || preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $c2)) continue;
                $rest_cells[] = array('i' => $i, 't' => $c2);
            }
            if (count($rest_cells) > 1 || (count($rest_cells) === 1 && self::money_token($rest_cells[0]['t']))) {
                // Dạng cột
                $money = array(); $text_cells = array();
                foreach ($rest_cells as $rc) {
                    $mt = self::money_token($rc['t']);
                    // Dãy số trần > 10 chữ số (≥ 10 tỷ) là mã tham chiếu/số GD, không phải tiền
                    if ($mt && !$mt['sep'] && strlen((string) $mt['value']) > 10) $mt = null;
                    if ($mt) { $mt['i'] = $rc['i']; $mt['t'] = $rc['t']; $money[] = $mt; } else $text_cells[] = $rc['t'];
                }
                $pick = null;
                foreach ($money as $mt) if ($mt['sign'] === '+' && $mt['value'] > 0) { $pick = $mt; break; }
                if (!$pick) foreach ($money as $mt) if ($mt['sign'] === '-' && $mt['value'] > 0) { $skip = true; break; }
                if (!$pick && !$skip && $credit_col !== null) {
                    if ($keep || count($cells) === $head_n) {
                        // Có cột "Ghi có" (theo tiêu đề): ô đó trống/0/thiếu = tiền ra → bỏ qua
                        $mt = isset($cells[$credit_col]) ? self::money_token(str_replace($dt[1], '', $cells[$credit_col])) : null;
                        if ($mt && $mt['value'] > 0 && $mt['sign'] !== '-') { $pick = $mt; $pick['i'] = $credit_col; } else $skip = true;
                    } else {
                        // Ô trống bị gộp → không biết số nào là Ghi có / Ghi nợ / Số dư → bỏ qua (an toàn hơn ghi nhầm tiền ra/số dư)
                        $skip = true; $ambiguous++;
                    }
                }
                if (!$pick && !$skip) foreach ($money as $mt) if ($mt['value'] >= 1000 && $mt['sign'] === '') { $pick = $mt; break; } // < 1.000 đ: số thứ tự, không phải tiền
                if ($pick) {
                    $amount = $pick['value'];
                    // ô tiền khác (số dư, ô 0) không đưa vào nội dung
                    $content = implode(' ', $text_cells);
                    foreach ($money as $mt) if ($mt['i'] !== $pick['i'] && $mt['value'] > 0) $others[] = $mt['value'];
                }
            } else {
                // Dạng 1 khoảng trắng: tìm số trong phần còn lại
                $rest = trim(preg_replace('/\b\d{1,2}:\d{2}(:\d{2})?\b/', ' ', str_replace($dt[1], ' ', $raw)));
                $re = '/(?<![\w.,+-])([+-])?(\d{1,3}(?:[.,]\d{3})+|[1-9]\d{3,11})(?:[.,]\d{1,2})?(\s*(?:VND|VNĐ|đ)\b)?(?![\w.,])/iu';
                preg_match_all($re, $rest, $ms, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                $cand = array();
                foreach ($ms as $m) $cand[] = array('sign' => $m[1][0] ?? '', 'value' => (int) preg_replace('/\D+/', '', $m[2][0]), 'sep' => (bool) preg_match('/[.,]/', $m[2][0]) || !empty($m[3][0]), 'full' => $m[0][0], 'pos' => $m[0][1]);
                $pick = null;
                foreach ($cand as $c) if ($c['sign'] === '+') { $pick = $c; break; }
                if (!$pick) foreach ($cand as $c) if ($c['sign'] === '-') { $skip = true; break; }
                if (!$pick && !$skip) foreach ($cand as $c) if ($c['sep']) { $pick = $c; break; }
                if (!$pick && !$skip && $cand) $pick = $cand[0];
                if ($pick) {
                    $amount = $pick['value'];
                    foreach ($cand as $c) if ($c['pos'] !== $pick['pos'] && $c['sep'] && $c['value'] > 0) $others[] = $c['value'];
                    $content = substr($rest, 0, $pick['pos']) . ' ' . substr($rest, $pick['pos'] + strlen($pick['full']));
                    // số dư (có dấu phân cách) ở cuối dòng không phải nội dung
                    $content = preg_replace('/(\s+[+-]?\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?(\s*(VND|VNĐ|đ))?)+\s*$/iu', '', $content);
                }
            }
            if ($skip || !$amount || $amount <= 0) continue;
            $content = trim(preg_replace('/\s+/u', ' ', $content));
            // 1.4.1: giờ giao dịch + số khác trên dòng (số dư sau GD) → phân biệt 2 giao dịch giống hệt khi chống trùng
            $time = preg_match('/(?<![\d:])(\d{1,2}):(\d{2})(?::(\d{2}))?(?![\d:])/', $raw, $tm) ? sprintf('%02d:%02d:%02d', $tm[1], $tm[2], $tm[3] ?? 0) : '';
            $out[] = array('date' => $dt[0], 'amount' => $amount, 'content' => $content, 'line' => $raw, 'time' => $time, 'others' => $others);
        }
        return $out;
    }
}
