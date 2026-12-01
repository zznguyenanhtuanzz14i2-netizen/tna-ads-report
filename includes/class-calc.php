<?php
/**
 * Công thức tính tiền – hàm thuần (không đụng DB) để dễ kiểm thử.
 *
 * Mỗi tháng:
 *   chi phí  = tổng chi tiêu FB + Google (VNĐ, làm tròn)
 *   phí DV   = % (15% nếu chi phí tháng < ngưỡng 10tr, 10% nếu >= ngưỡng)  HOẶC  số tiền cố định
 *              (phí cố định chỉ tính khi tháng đó có phát sinh chi tiêu)
 *   VAT      = (chi phí + phí DV) × 10%
 *   phải thu = chi phí + phí DV + VAT
 *   dư cuối  = dư đầu (= dư cuối tháng trước) + tiền khách chuyển trong tháng − phải thu
 */
if (!defined('ABSPATH')) exit;

class TNAR_Calc {

    /** % phí áp dụng cho một tháng (chỉ dùng khi fee_type = percent) */
    public static function fee_rate($month_spend, $client, $s) {
        if (isset($client['fee_percent']) && $client['fee_percent'] !== '' && $client['fee_percent'] !== null && (float) $client['fee_percent'] > 0) {
            return (float) $client['fee_percent']; // % riêng của khách (nếu có nhập)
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

    /** Tính tiền của 1 tháng từ chi phí */
    public static function month_charge($spend, $client, $s, $mo = null) {
        $spend = (int) round((float) $spend);
        $rate  = 0.0;
        if (($client['fee_type'] ?? 'percent') === 'fixed') {
            $fee = ($spend > 0 && !($mo && self::skip_fixed_fee($client, $mo))) ? (int) round((float) $client['fee_fixed']) : 0;
        } else {
            $rate = self::fee_rate($spend, $client, $s);
            $fee  = (int) round($spend * $rate / 100);
        }
        $vat   = (int) round(($spend + $fee) * (float) $s['vat_rate'] / 100);
        return array(
            'spend'    => $spend,
            'fee_rate' => $rate,
            'fee'      => $fee,
            'vat'      => $vat,
            'total'    => $spend + $fee + $vat,
        );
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
     * @return array ['YYYY-MM' => [spend, fee_rate, fee, vat, total, opening, paid, closing]]
     */
    public static function ledger($client, $spend_by_month, $paid_by_month, $s, $upto) {
        $start = $client['start_month'];
        // Nếu có chi tiêu/tiền chuyển trước tháng bắt đầu thì vẫn bắt đầu từ tháng bắt đầu (bỏ qua dữ liệu cũ hơn)
        $rows = array();
        $balance = (int) round((float) ($client['opening_balance'] ?? 0));
        foreach (self::months_between($start, $upto) as $mo) {
            $c = self::month_charge($spend_by_month[$mo] ?? 0, $client, $s, $mo);
            $paid = (int) round((float) ($paid_by_month[$mo] ?? 0));
            $c['opening'] = $balance;
            $c['paid']    = $paid;
            $c['closing'] = $balance + $paid - $c['total'];
            $balance = $c['closing'];
            $rows[$mo] = $c;
        }
        return $rows;
    }

    /**
     * Tính tiền cho một khoảng ngày bất kỳ.
     * - Phí cố định: tháng nào có chi tiêu NẰM TRONG khoảng → cộng trọn phí tháng đó.
     * - Phí %: mức % xét theo chi phí CẢ THÁNG, nhân với phần chi phí nằm trong khoảng.
     * - Tháng trước tháng bắt đầu tính của khách: bỏ qua.
     * @param array $range_by_month ['YYYY-MM' => chi phí trong khoảng]
     * @param array $full_by_month  ['YYYY-MM' => chi phí cả tháng]
     */
    public static function range_charge($client, $range_by_month, $full_by_month, $s) {
        $spend = 0; $fee = 0; $rates = array();
        foreach ($range_by_month as $mo => $sp) {
            if ($mo < $client['start_month']) continue;
            $sp = (float) $sp;
            $spend += $sp;
            if (($client['fee_type'] ?? 'percent') === 'fixed') {
                if ($sp > 0 && !self::skip_fixed_fee($client, $mo)) $fee += (float) $client['fee_fixed'];
            } else {
                $rate = self::fee_rate((float) ($full_by_month[$mo] ?? $sp), $client, $s);
                $rates[] = $rate;
                $fee += $sp * $rate / 100;
            }
        }
        $spend = (int) round($spend);
        $fee = (int) round($fee);
        $vat = (int) round(($spend + $fee) * (float) $s['vat_rate'] / 100);
        $rates = array_values(array_unique($rates));
        return array('spend' => $spend, 'fee' => $fee, 'vat' => $vat, 'total' => $spend + $fee + $vat, 'rates' => $rates);
    }

    /**
     * Tiền bị trừ mỗi ngày (đã gồm phí + VAT) dựa trên chi tiêu trung bình/ngày.
     * Phí cố định đã trừ trọn trong tháng nên không cộng vào mức trừ hằng ngày.
     */
    public static function daily_burn($avg_daily_spend, $client, $current_rate, $s) {
        $vat = 1 + (float) $s['vat_rate'] / 100;
        if (($client['fee_type'] ?? 'percent') === 'fixed') {
            return $avg_daily_spend * $vat;
        }
        return $avg_daily_spend * (1 + $current_rate / 100) * $vat;
    }

    /** Số ngày còn chạy được; null nếu không chi tiêu (không xác định) */
    public static function days_left($balance, $burn) {
        if ($burn <= 0) return null;
        return $balance / $burn;
    }
}
