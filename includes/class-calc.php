<?php
/**
 * Công thức tính tiền – hàm thuần (không đụng DB) để dễ kiểm thử.
 *
 * Mỗi tháng:
 *   chi phí  = tổng chi tiêu FB + Google (VNĐ, làm tròn)
 *   phí DV   = % (15% nếu chi phí tháng < ngưỡng 10tr, 10% nếu >= ngưỡng)  HOẶC  số tiền cố định
 *              (phí cố định chỉ tính khi tháng đó có phát sinh chi tiêu)
 *   VAT      = chi phí quảng cáo × 10% (KHÔNG tính trên phí DV)
 *   phải thu = chi phí + phí DV + VAT
 *   dư cuối  = dư đầu (= dư cuối tháng trước) + tiền khách chuyển trong tháng − phải thu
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
        $vat   = self::vat_of($spend, $s);
        return array(
            'spend'    => $spend,
            'fee_rate' => $rate,
            'fee'      => $fee,
            'vat'      => $vat,
            'total'    => $spend + $fee + $vat,
        );
    }

    /** VAT chỉ tính trên chi phí quảng cáo (số nguyên VNĐ) */
    public static function vat_of($spend, $s) {
        return (int) round((float) $spend * (float) $s['vat_rate'] / 100);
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
     * - Chi phí mỗi tháng làm tròn về số nguyên VNĐ trước khi tính (giống sổ cái).
     * - Phí cố định: tháng nào có chi tiêu (đã làm tròn > 0) NẰM TRONG khoảng → cộng trọn phí tháng đó.
     * - Phí %: mức % xét theo chi phí CẢ THÁNG (làm tròn). Phí và VAT tính kiểu luỹ kế trong tháng:
     *   round(luỹ_kế_đến_to × r) − round(luỹ_kế_trước_from × r) → cộng các khoảng liền nhau = cả tháng,
     *   khoảng trọn tháng = sổ cái.
     * - Tháng trước tháng bắt đầu tính của khách: bỏ qua.
     * @param array $range_by_month  ['YYYY-MM' => chi phí trong khoảng]
     * @param array $full_by_month   ['YYYY-MM' => chi phí cả tháng]
     * @param array $before_by_month ['YYYY-MM' => chi phí từ đầu tháng (tính từ ngày bắt đầu) tới ngày trước from]
     */
    public static function range_charge($client, $range_by_month, $full_by_month, $s, $before_by_month = array()) {
        $spend = 0; $fee = 0; $vat = 0; $rates = array();
        $fixed = (($client['fee_type'] ?? 'percent') === 'fixed');
        foreach ($range_by_month as $mo => $sp) {
            if ($mo < $client['start_month']) continue;
            $before = (int) round((float) ($before_by_month[$mo] ?? 0));
            $cum    = (int) round((float) ($before_by_month[$mo] ?? 0) + (float) $sp);
            $sp     = $cum - $before;
            $spend += $sp;
            if ($fixed) {
                if ($sp > 0 && !self::skip_fixed_fee($client, $mo)) $fee += (int) round((float) $client['fee_fixed']);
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
     * Tiền bị trừ mỗi ngày (đã gồm phí + VAT) dựa trên chi tiêu trung bình/ngày.
     * Phí cố định đã trừ trọn trong tháng nên không cộng vào mức trừ hằng ngày.
     * VAT chỉ tính trên chi phí: phí % → avg × (1 + r% + VAT%); phí cố định → avg × (1 + VAT%).
     */
    public static function daily_burn($avg_daily_spend, $client, $current_rate, $s) {
        $vat = (float) $s['vat_rate'] / 100;
        if (($client['fee_type'] ?? 'percent') === 'fixed') {
            return $avg_daily_spend * (1 + $vat);
        }
        return $avg_daily_spend * (1 + $current_rate / 100 + $vat);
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
    public static function topup_amount($balance, $burn, $days = 15) {
        $burn = max(0.0, (float) $burn);
        $need = (int) round($burn * $days - (float) $balance);
        if ($need <= 0) return 0;
        return intdiv($need + 99999, 100000) * 100000;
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
            $amount = null; $amount_cell = null; $skip = false;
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
                        if ($mt && $mt['value'] > 0 && $mt['sign'] !== '-') $pick = $mt; else $skip = true;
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
                    $content = substr($rest, 0, $pick['pos']) . ' ' . substr($rest, $pick['pos'] + strlen($pick['full']));
                    // số dư (có dấu phân cách) ở cuối dòng không phải nội dung
                    $content = preg_replace('/(\s+[+-]?\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?(\s*(VND|VNĐ|đ))?)+\s*$/iu', '', $content);
                }
            }
            if ($skip || !$amount || $amount <= 0) continue;
            $content = trim(preg_replace('/\s+/u', ' ', $content));
            $out[] = array('date' => $dt[0], 'amount' => $amount, 'content' => $content, 'line' => $raw);
        }
        return $out;
    }
}
