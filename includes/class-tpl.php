<?php
/**
 * 1.5.1: Mẫu nội dung tin Zalo (dùng chung cho email dự phòng).
 * - MỘT mẫu chung cho mọi khách, lưu ở option tnar_zalo_tpl (chỉ lưu ô đã sửa; ô trống / giống mẫu gốc = dùng mẫu gốc).
 * - Biến dạng {ten_bien}. Dòng có biến mà MỌI biến trong dòng đều rỗng → bỏ cả dòng.
 *   Dòng chứa biến tài khoản ({tai_khoan} {ngan_hang} {stk} {chu_tk}) được lặp cho mỗi tài khoản nhận tiền.
 * - Mẫu gốc = đúng nội dung 1.5.0 (tests/tpl_test.php so sánh từng ký tự).
 * - Nội dung là text thuần: luôn escape khi in ra HTML (textarea, email); xem trước hiển thị bằng textContent.
 */
if (!defined('ABSPATH')) exit;

class TNAR_Tpl {

    const OPT     = 'tnar_zalo_tpl';
    const MAX_LEN = 2000;   // ký tự / tin Zalo
    const MAX_RAW = 6000;   // ký tự tối đa của 1 mẫu trước khi điền
    const MAX_SUBJ = 200;

    /** Biến khách dùng chung (tin khách, tin admin mỗi dòng) */
    private static function client_var_names() {
        return array('ten_khach', 'ma_khach', 'so_du', 'so_du_abs', 'dang_no', 'so_no', 'so_du_con', 'con_chay_ngay', 'con_chay_neu_du', 'tru_moi_ngay', 'so_tien_nap',
            'tai_khoan', 'ngan_hang', 'stk', 'chu_tk', 'noi_dung_ck', 'link_bao_cao', 'tinh_trang', 'ngay_hom_nay', 'thoi_diem', 'ky_ten');
    }

    /** Biến cần tính số dư (summary) */
    private static function sum_var_names() {
        return array('so_du', 'so_du_abs', 'dang_no', 'so_no', 'so_du_con', 'con_chay_ngay', 'con_chay_neu_du', 'tru_moi_ngay', 'so_tien_nap', 'tai_khoan', 'ngan_hang', 'stk', 'chu_tk', 'noi_dung_ck', 'tinh_trang', 'muc_canh_bao', 'tom_tat');
    }

    private static function bank_var_names() { return array('tai_khoan', 'ngan_hang', 'stk', 'chu_tk'); }

    /** Mô tả biến (hiện khi rê chuột lên biến) */
    public static function var_help() {
        return array(
            'ten_khach'     => 'Tên khách',
            'ma_khach'      => 'Mã khách (mã nạp tiền, VD KIAQB)',
            'so_du'         => 'Số dư hiện tại, âm khi nợ (VD 1.234.567 đ / -500.000 đ)',
            'so_du_abs'     => 'Số dư không dấu (VD 500.000 đ)',
            'dang_no'       => '"Đang nợ X đ" khi số dư âm, rỗng khi không nợ',
            'so_no'         => 'Số tiền đang nợ (X đ), rỗng khi không nợ',
            'so_du_con'     => 'Số dư khi chưa nợ (X đ), rỗng khi đang nợ',
            'con_chay_ngay' => 'Số ngày còn chạy (VD 2,5; 0 khi hết/nợ)',
            'con_chay_neu_du' => 'Số ngày còn chạy, rỗng khi đang nợ (để tự bỏ dòng)',
            'tru_moi_ngay'  => 'Chi phí trung bình/ngày (gồm phí + VAT)',
            'so_tien_nap'   => 'Số tiền nên nạp (đủ chạy ~15 ngày), rỗng khi không cần',
            'tai_khoan'     => 'Tài khoản nhận: "VPBank 123456 - TEN CHU TK" (dòng lặp cho mỗi tài khoản)',
            'ngan_hang'     => 'Tên ngân hàng nhận (dòng lặp cho mỗi tài khoản)',
            'stk'           => 'Số tài khoản nhận (dòng lặp cho mỗi tài khoản)',
            'chu_tk'        => 'Tên chủ tài khoản nhận',
            'noi_dung_ck'   => 'Nội dung chuyển khoản (NAP MÃ)',
            'link_bao_cao'  => 'Link trang báo cáo của khách (có mã QR)',
            'tinh_trang'    => '"sắp hết" / "đã hết" / "đã hết và đang nợ"',
            'muc_canh_bao'  => '"Sắp hết ngân sách" / "Hết ngân sách"',
            'tom_tat'       => '"còn khoảng 2,5 ngày" / "đã hết số dư" / "đang nợ X đ"',
            'so_tien_nhan'  => 'Số tiền vừa nhận',
            'ngay_nhan'     => 'Ngày nhận tiền (dd/mm)',
            'ngay_hom_nay'  => 'Ngày hôm nay (dd/mm/yyyy)',
            'thoi_diem'     => 'Giờ và ngày gửi (HH:mm dd/mm)',
            'ky_ten'        => 'Ký tên cuối tin (Cài đặt Zalo)',
            'nguoi_nhan'    => '"anh/chị" (nhắn riêng) hoặc "nhóm này" (nhóm Zalo)',
            'em_se_nhan'    => '"Em sẽ nhắn khi ngân sách sắp hết, …" theo loại tin đang bật, rỗng nếu tắt hết',
            'loai_tin'      => 'Loại tin admin nhận (VD "cảnh báo ngân sách mọi khách")',
            'ma_nhap'       => 'Mã người gửi nhắn sau DK (đã lọc, chỉ chữ + số)',
            'danh_sach'     => 'Danh sách khách (mỗi khách theo mẫu "Mỗi khách")',
            'so_khach'      => 'Số khách trong cảnh báo',
            'ten_cac_khach' => 'Tên các khách, cách nhau dấu phẩy',
            'zalo_khach'    => 'Số người/nhóm của khách đang nhận Zalo',
        );
    }

    /**
     * Định nghĩa các ô mẫu. type: zalo (nội dung tin, ≤ 2000 ký tự) | subject (tiêu đề email, 1 dòng).
     * group: nhóm hiển thị. body: (subject) ô nội dung đi kèm. Mặc định = nội dung 1.5.0.
     */
    public static function defs() {
        $cv = self::client_var_names();
        return array(
            'budget' => array('group' => 'budget', 'type' => 'zalo', 'label' => 'Tin gửi khách', 'rows' => 11,
                'vars' => $cv,
                'def' => "Em chào anh/chị {ten_khach}.\nNgân sách quảng cáo {tinh_trang}. Thông tin tạm tính đến {thoi_diem}:\n- Đang nợ: {so_no}\n- Số dư hiện tại: {so_du_con}\n- Ước tính còn chạy: {con_chay_neu_du} ngày\n- Số tiền nên nạp: {so_tien_nap} (đủ chạy khoảng 15 ngày)\n- Chuyển khoản: {tai_khoan}\n- Nội dung CK: {noi_dung_ck}\nXem báo cáo và mã QR: {link_bao_cao}\nAnh/chị chuyển khoản giúp em để quảng cáo không bị gián đoạn. Em cảm ơn anh/chị!\n{ky_ten}"),
            'budget_subject' => array('group' => 'budget', 'type' => 'subject', 'body' => 'budget', 'label' => 'Tiêu đề email gửi khách',
                'vars' => array_merge($cv, array('muc_canh_bao', 'tom_tat')),
                'def' => '[{muc_canh_bao}] Quảng cáo {ten_khach} {tom_tat}'),
            'admin_budget' => array('group' => 'admin', 'type' => 'zalo', 'label' => 'Tin gửi admin – phần đầu / cuối (danh sách khách nằm ở {danh_sach})', 'rows' => 3,
                'vars' => array('danh_sach', 'so_khach', 'ten_cac_khach', 'ngay_hom_nay', 'thoi_diem', 'ky_ten'),
                'def' => '{danh_sach}'),
            'admin_budget_line' => array('group' => 'admin', 'type' => 'zalo', 'label' => 'Mỗi khách trong danh sách', 'rows' => 8,
                'vars' => array_merge($cv, array('zalo_khach')),
                'def' => "Cảnh báo ngân sách: {ten_khach} ({ma_khach})\n- Đang nợ: {so_no}\n- Số dư: {so_du_con}\n- Còn chạy khoảng: {con_chay_neu_du} ngày\n- Chi phí TB/ngày (gồm phí + VAT): {tru_moi_ngay}\n- Nên nạp: {so_tien_nap}\n- Khách đang nhận Zalo: {zalo_khach}\nBáo cáo: {link_bao_cao}"),
            'admin_budget_subject' => array('group' => 'admin', 'type' => 'subject', 'body' => 'admin_budget', 'label' => 'Tiêu đề email gửi admin',
                'vars' => array('so_khach', 'ten_cac_khach', 'ngay_hom_nay', 'thoi_diem'),
                'def' => '[Cảnh báo ngân sách] {ten_cac_khach}'),
            'payment' => array('group' => 'payment', 'type' => 'zalo', 'label' => 'Tin gửi khách', 'rows' => 6,
                'vars' => array_merge($cv, array('so_tien_nhan', 'ngay_nhan')),
                'def' => "Em chào anh/chị {ten_khach}.\nEm đã nhận {so_tien_nhan} ngày {ngay_nhan}, số dư hiện tại {so_du}.\nHiện vẫn còn nợ {so_no}, anh/chị bổ sung giúp em nhé.\nXem chi tiết: {link_bao_cao}\nEm cảm ơn anh/chị!\n{ky_ten}"),
            'payment_subject' => array('group' => 'payment', 'type' => 'subject', 'body' => 'payment', 'label' => 'Tiêu đề email',
                'vars' => array_merge($cv, array('so_tien_nhan', 'ngay_nhan')),
                'def' => 'Xác nhận đã nhận {so_tien_nhan} – {ten_khach}'),
            'reply_ok' => array('group' => 'reply', 'type' => 'zalo', 'label' => 'Khách đăng ký thành công (DK đúng mã, hoặc mình gán tay ở Chờ gán)', 'rows' => 4,
                'vars' => array_merge(array('nguoi_nhan', 'em_se_nhan'), $cv),
                'def' => "Dạ em đã đăng ký {nguoi_nhan} nhận thông báo quảng cáo của {ten_khach}. {em_se_nhan}\nXem báo cáo: {link_bao_cao}\nMuốn dừng nhận, anh/chị nhắn HUY.\n{ky_ten}"),
            'reply_admin_ok' => array('group' => 'reply', 'type' => 'zalo', 'label' => 'Admin đăng ký thành công (DK ADMIN, hoặc gán tay cho Admin)', 'rows' => 2,
                'vars' => array('nguoi_nhan', 'loai_tin', 'ky_ten', 'ngay_hom_nay'),
                'def' => "Đã đăng ký {nguoi_nhan} nhận thông báo quản trị ({loai_tin}).\n{ky_ten}"),
            'reply_wrong_strict' => array('group' => 'reply', 'type' => 'zalo', 'label' => 'Sai/thiếu mã hoặc số xác thực – khi BẬT "Đăng ký an toàn" (vào Chờ gán)', 'rows' => 3,
                'vars' => array('nguoi_nhan', 'ma_nhap', 'ky_ten'),
                'def' => "Dạ em đã nhận yêu cầu đăng ký. Anh/chị copy đúng tin DK (gồm cả dãy số) ở nút \"Nhận thông báo qua Zalo\" trên trang báo cáo để đăng ký ngay, hoặc chờ em kiểm tra và xác nhận ạ.\n{ky_ten}"),
            'reply_wrong' => array('group' => 'reply', 'type' => 'zalo', 'label' => 'Sai mã – khi TẮT "Đăng ký an toàn" (vào Chờ gán)', 'rows' => 3,
                'vars' => array('nguoi_nhan', 'ma_nhap', 'ky_ten'),
                'def' => "Dạ em chưa tìm thấy mã \"{ma_nhap}\". Anh/chị copy đúng tin DK ở nút \"Nhận thông báo qua Zalo\" trên trang báo cáo, hoặc chờ em kiểm tra và xác nhận ạ.\n{ky_ten}"),
            'reply_unknown' => array('group' => 'reply', 'type' => 'zalo', 'label' => 'Người lạ nhắn tin thường, không có DK (vào Chờ gán, trả lời 1 lần)', 'rows' => 3,
                'vars' => array('nguoi_nhan', 'ky_ten'),
                'def' => "Dạ em chào anh/chị. Để nhận thông báo quảng cáo, anh/chị nhắn đúng tin \"DK <mã>\" ghi ở trang báo cáo (nút \"Nhận thông báo qua Zalo\"). Em sẽ kiểm tra và xác nhận sớm ạ.\n{ky_ten}"),
            'reply_stop' => array('group' => 'reply', 'type' => 'zalo', 'label' => 'Nhắn HUY (dừng nhận)', 'rows' => 3,
                'vars' => array('nguoi_nhan', 'ky_ten'),
                'def' => "Dạ em đã dừng gửi thông báo quảng cáo qua Zalo cho {nguoi_nhan}. Muốn nhận lại, anh/chị nhắn lại tin DK như lúc đầu ạ.\n{ky_ten}"),
        );
    }

    public static function groups() {
        return array(
            'budget'  => 'Sắp hết ngân sách – gửi khách',
            'admin'   => 'Sắp hết ngân sách – gửi admin (gộp nhiều khách trong 1 tin)',
            'payment' => 'Xác nhận đã nhận tiền',
            'reply'   => 'Bot trả lời khi đăng ký / sai mã / HUY',
        );
    }

    /* ================= Đọc / ghi mẫu ================= */

    public static function saved() {
        $o = get_option(self::OPT, array());
        return is_array($o) ? $o : array();
    }

    public static function is_custom($key) {
        $o = self::saved();
        return isset($o[$key]) && is_string($o[$key]) && trim($o[$key]) !== '';
    }

    /** Mẫu đang dùng: đã sửa > mẫu gốc */
    public static function get($key) {
        $d = self::defs();
        if (!isset($d[$key])) return '';
        $o = self::saved();
        return (isset($o[$key]) && is_string($o[$key]) && trim($o[$key]) !== '') ? $o[$key] : $d[$key]['def'];
    }

    /* ================= Điền biến ================= */

    /** Tên biến (đúng cú pháp) xuất hiện trong mẫu */
    public static function used_vars($text) {
        preg_match_all('/\{([a-z0-9_]{1,40})\}/', (string) $text, $m);
        return array_values(array_unique($m[1]));
    }

    /** Biến gõ sai / không dùng được trong ô này (gồm cả {Ten Bien} sai cú pháp) */
    public static function unknown_vars($key, $text) {
        $d = self::defs();
        $ok = isset($d[$key]) ? $d[$key]['vars'] : array();
        preg_match_all('/\{([^{}\n]{1,40})\}/u', (string) $text, $m);
        $bad = array();
        foreach (array_unique($m[1]) as $v) if (!in_array($v, $ok, true)) $bad[] = '{' . $v . '}';
        return $bad;
    }

    /**
     * Điền biến vào mẫu (text thuần).
     * - Biến lạ giữ nguyên (đã cảnh báo khi lưu). Giá trị không bị điền lại lần 2 (strtr 1 lượt) – tên khách có "{so_du}" vẫn an toàn.
     * - Dòng có ≥ 1 biến hợp lệ mà mọi biến đều rỗng → bỏ dòng.
     * - $banks: danh sách tài khoản [['tai_khoan','ngan_hang','stk','chu_tk'], ...] – dòng chứa biến tài khoản lặp theo danh sách;
     *   null = ô không có danh sách TK (biến TK chỉ điền nếu có trong $vars).
     * - Bỏ khoảng trắng cuối dòng.
     */
    public static function render($tpl, $vars, $banks = null) {
        $tpl = str_replace(array("\r\n", "\r"), "\n", (string) $tpl);
        $bankv = self::bank_var_names();
        $out = array();
        foreach (explode("\n", $tpl) as $line) {
            // Biến được điền: có trong $vars, hoặc biến tài khoản khi có truyền danh sách TK ($banks !== null).
            // Ô không có biến tài khoản ($banks = null, VD trả lời sai mã) → {tai_khoan} in nguyên văn, đúng như cảnh báo khi lưu.
            $names = array_values(array_filter(self::used_vars($line), function ($n) use ($vars, $bankv, $banks) { return array_key_exists($n, $vars) || ($banks !== null && in_array($n, $bankv, true)); }));
            if (!$names) { $out[] = rtrim($line); continue; }
            $sets = array($vars);
            // Dòng có biến tài khoản + có danh sách TK: lặp cho mỗi TK (danh sách rỗng → biến TK rỗng → bỏ dòng).
            // Không truyền danh sách ($banks = null, VD tiêu đề email) → dùng giá trị trong $vars (TK đầu).
            if ($banks !== null && array_intersect($names, $bankv)) {
                $sets = array();
                foreach ((array) $banks as $b) $sets[] = array_merge($vars, $b);
                if (!$sets) $sets = array(array_merge($vars, array_fill_keys($bankv, '')));
            }
            foreach ($sets as $v) {
                $map = array(); $all_empty = true;
                foreach ($names as $n) { $val = (string) ($v[$n] ?? ''); $map['{' . $n . '}'] = $val; if ($val !== '') $all_empty = false; }
                if ($all_empty) continue;
                $out[] = rtrim(strtr($line, $map));
            }
        }
        return implode("\n", $out);
    }

    /* ================= Dữ liệu biến ================= */

    private static function m($v) { return number_format((float) $v, 0, ',', '.') . ' đ'; }

    private static function days_txt($sum) {
        return ($sum['days_left'] === null || $sum['days_left'] <= 0) ? '0' : number_format($sum['days_left'], 1, ',', '.');
    }

    /** Tài khoản nhận (thứ tự như QR trên trang khách: TK ưu tiên của khách đứng đầu) */
    public static function banks($top) {
        $out = array();
        if (!$top) return $out;
        foreach ($top['banks'] as $b) $out[] = array(
            'tai_khoan' => $b['bank'] . ' ' . $b['acc'] . ($b['name'] !== '' ? ' - ' . $b['name'] : ''),
            'ngan_hang' => $b['bank'], 'stk' => $b['acc'], 'chu_tk' => $b['name'],
        );
        return $out;
    }

    /**
     * Biến của 1 khách. $sum = TNAR_DB::summary (hoặc mảng có balance/burn/days_left); null = tự tính khi mẫu cần.
     * $need: danh sách biến mẫu dùng (null = tính hết). Trả về [vars, banks].
     */
    public static function client_vars($client, $sum, $s = null, $need = null) {
        if (!$s) $s = tnar_settings();
        $v = array(
            'ten_khach'    => (string) $client['name'],
            'ma_khach'     => TNAR_DB::pay_code($client),
            'link_bao_cao' => TNAR_Report::url($client),
            'ngay_hom_nay' => current_time('d/m/Y'),
            'thoi_diem'    => current_time('H:i d/m'),
            'ky_ten'       => TNAR_Zalo::sign($s),
        );
        if ($need === null || in_array('zalo_khach', $need, true)) $v['zalo_khach'] = (string) TNAR_Zalo::count_client((int) $client['id']);
        if ($sum === null && ($need === null || array_intersect($need, self::sum_var_names()))) $sum = TNAR_DB::summary($client);
        if ($sum === null) {
            foreach (self::sum_var_names() as $n) $v[$n] = '';
            return array($v, array());
        }
        $bal  = (int) round($sum['balance']);
        $need_amt = TNAR_Calc::topup_amount($sum['balance'], $sum['burn']);
        $top  = TNAR_Report::topup($client, $sum, $s);
        $days = self::days_txt($sum);
        $v += array(
            'so_du'         => self::m($bal),
            'so_du_abs'     => self::m(abs($bal)),
            'dang_no'       => $bal < 0 ? 'Đang nợ ' . self::m(-$bal) : '',
            'so_no'         => $bal < 0 ? self::m(-$bal) : '',
            'so_du_con'     => $bal >= 0 ? self::m($bal) : '',
            'con_chay_ngay' => $bal < 0 ? '0' : $days,
            'con_chay_neu_du' => $bal < 0 ? '' : $days,
            'tru_moi_ngay'  => self::m($sum['burn']),
            'so_tien_nap'   => $need_amt > 0 ? self::m($need_amt) : '',
            'noi_dung_ck'   => $top ? $top['content'] : 'NAP ' . TNAR_DB::pay_code($client),
            'tinh_trang'    => $bal < 0 ? 'đã hết và đang nợ' : ($bal == 0 ? 'đã hết' : 'sắp hết'),
            'muc_canh_bao'  => $bal <= 0 ? 'Hết ngân sách' : 'Sắp hết ngân sách',
            'tom_tat'       => $bal < 0 ? 'đang nợ ' . self::m(-$bal) : ($bal == 0 ? 'đã hết số dư' : 'còn khoảng ' . number_format(max(0, (float) $sum['days_left']), 1, ',', '.') . ' ngày'),
        );
        $banks = self::banks($top);
        $first = $banks ? $banks[0] : array_fill_keys(self::bank_var_names(), '');
        $v += $first; // dùng trong tiêu đề (1 dòng) – lấy tài khoản đầu
        return array($v, $banks);
    }

    /** Chữ trong tiêu đề email: 1 dòng, không ký tự điều khiển */
    private static function subject_clean($t) {
        $t = trim(preg_replace('/\s+/u', ' ', (string) $t));
        return mb_substr($t, 0, self::MAX_SUBJ);
    }

    /* ================= Dựng tin ================= */

    public static function budget($client, $sum, $s = null, $tpl = null) {
        if (!$s) $s = tnar_settings();
        $tpl = $tpl ?? self::get('budget');
        list($v, $b) = self::client_vars($client, $sum, $s, self::used_vars($tpl));
        return TNAR_Zalo::clean_text(self::render($tpl, $v, $b));
    }

    public static function budget_subject($client, $sum, $s = null, $tpl = null) {
        $tpl = $tpl ?? self::get('budget_subject');
        list($v) = self::client_vars($client, $sum, $s, self::used_vars($tpl));
        $out = self::subject_clean(self::render($tpl, $v));
        if ($out === '' && $tpl !== self::defs()['budget_subject']['def']) return self::budget_subject($client, $sum, $s, self::defs()['budget_subject']['def']);
        return $out;
    }

    /** Khối 1 khách trong tin admin */
    public static function admin_block($client, $sum, $s = null, $line = null) {
        $line = $line ?? self::get('admin_budget_line');
        list($v, $b) = self::client_vars($client, $sum, $s, self::used_vars($line));
        $out = trim(TNAR_Zalo::norm_text(self::render($line, $v, $b)));
        // Mọi dòng bị bỏ (VD mẫu chỉ có {dang_no} mà khách không nợ) → vẫn ghi tên khách, không để sót khách trong tin admin
        return $out !== '' ? $out : (string) $client['name'];
    }

    private static function admin_wrap_vars($names, $s) {
        return array(
            'so_khach'      => (string) count($names),
            'ten_cac_khach' => implode(', ', $names),
            'ngay_hom_nay'  => current_time('d/m/Y'),
            'thoi_diem'     => current_time('H:i d/m'),
            'ky_ten'        => TNAR_Zalo::sign($s),
        );
    }

    private static function admin_wrap($wrap, $blocks, $sep, $wv) {
        if (strpos($wrap, '{danh_sach}') === false) $wrap = rtrim($wrap) . "\n{danh_sach}";
        return TNAR_Zalo::norm_text(self::render($wrap, $wv + array('danh_sach' => implode($sep, $blocks))));
    }

    /**
     * Tin admin gộp nhiều khách. $items = [['client' => .., 'sum' => ..], ...].
     * Trả về danh sách tin (mỗi tin ≤ 2000 ký tự: quá dài thì tách thành nhiều tin, mỗi tin đủ phần đầu/cuối).
     * $full = true → 1 chuỗi duy nhất không tách (dùng cho email).
     * $with_idx = true → [['text' => tin, 'idx' => [khoá $items có trong tin]], ...] (để biết khách nào nằm ở tin gửi lỗi).
     */
    public static function admin_budget($items, $s = null, $wrap = null, $line = null, $full = false, $with_idx = false) {
        if (!$s) $s = tnar_settings();
        $wrap = $wrap ?? self::get('admin_budget');
        $blocks = array(); $names = array();
        foreach ($items as $it) {
            $blocks[] = self::admin_block($it['client'], $it['sum'], $s, $line);
            $names[] = (string) $it['client']['name'];
        }
        if (!$blocks) return $full ? '' : array();
        $multi = false;
        foreach ($blocks as $bk) if (strpos($bk, "\n") !== false) { $multi = true; break; }
        $sep = $multi ? "\n\n" : "\n";
        $wv = self::admin_wrap_vars($names, $s);
        if ($full) return self::admin_wrap($wrap, $blocks, $sep, $wv);
        $parts = array(); $cur = array(); $idx = array();
        $keys = array_keys($items);
        foreach (array_values($blocks) as $j => $bk) {
            $try = array_merge($cur, array($bk));
            if ($cur && mb_strlen(self::admin_wrap($wrap, $try, $sep, $wv), 'UTF-8') > self::MAX_LEN) {
                $parts[] = array('text' => self::admin_wrap($wrap, $cur, $sep, $wv), 'idx' => $idx);
                $cur = array($bk); $idx = array($keys[$j]);
            } else { $cur = $try; $idx[] = $keys[$j]; }
        }
        if ($cur) $parts[] = array('text' => self::admin_wrap($wrap, $cur, $sep, $wv), 'idx' => $idx);
        foreach ($parts as $k => $pt) $parts[$k]['text'] = TNAR_Zalo::clean_text($pt['text']);
        if ($with_idx) return $parts;
        return array_map(function ($pt) { return $pt['text']; }, $parts);
    }

    public static function admin_budget_subject($items, $s = null, $tpl = null) {
        if (!$s) $s = tnar_settings();
        $tpl = $tpl ?? self::get('admin_budget_subject');
        $names = array(); foreach ($items as $it) $names[] = (string) $it['client']['name'];
        $out = self::subject_clean(self::render($tpl, self::admin_wrap_vars($names, $s)));
        if ($out === '' && $tpl !== self::defs()['admin_budget_subject']['def']) return self::admin_budget_subject($items, $s, self::defs()['admin_budget_subject']['def']);
        return $out;
    }

    private static function pay_vars($client, $date, $amount, $balance, $s, $tpl) {
        $sum = array('balance' => (int) $balance, 'burn' => 0, 'days_left' => null);
        $need = self::used_vars($tpl);
        // Biến cần chi phí/ngày → tính số dư thật nhưng giữ số dư truyền vào (đã tính lúc gửi)
        if (array_intersect($need, array('con_chay_ngay', 'con_chay_neu_du', 'tru_moi_ngay', 'so_tien_nap', 'tom_tat'))) { $full = TNAR_DB::summary($client); $sum['burn'] = $full['burn']; $sum['days_left'] = $full['burn'] > 0 ? $balance / $full['burn'] : null; }
        list($v, $b) = self::client_vars($client, $sum, $s, $need);
        $v['so_tien_nhan'] = self::m($amount);
        $v['ngay_nhan'] = date('d/m', strtotime($date));
        return array($v, $b);
    }

    public static function payment($client, $date, $amount, $balance, $s = null, $tpl = null) {
        if (!$s) $s = tnar_settings();
        $tpl = $tpl ?? self::get('payment');
        list($v, $b) = self::pay_vars($client, $date, $amount, $balance, $s, $tpl);
        return TNAR_Zalo::clean_text(self::render($tpl, $v, $b));
    }

    public static function payment_subject($client, $date, $amount, $balance, $s = null, $tpl = null) {
        if (!$s) $s = tnar_settings();
        $tpl = $tpl ?? self::get('payment_subject');
        list($v) = self::pay_vars($client, $date, $amount, $balance, $s, $tpl);
        $out = self::subject_clean(self::render($tpl, $v));
        if ($out === '' && $tpl !== self::defs()['payment_subject']['def']) return self::payment_subject($client, $date, $amount, $balance, $s, self::defs()['payment_subject']['def']);
        return $out;
    }

    /** "Em sẽ nhắn khi ngân sách sắp hết, khi em nhận được tiền." theo loại tin đang bật */
    public static function will_send($s) {
        $what = array();
        if (!empty($s['zalo_t_budget'])) $what[] = 'khi ngân sách sắp hết';
        if (!empty($s['zalo_t_payment'])) $what[] = 'khi em nhận được tiền';
        if (!empty($s['zalo_t_monthly'])) $what[] = 'tổng kết mỗi tháng';
        return $what ? 'Em sẽ nhắn ' . implode(', ', $what) . '.' : '';
    }

    /**
     * Tin bot trả lời. $key: reply_ok | reply_admin_ok | reply_wrong | reply_wrong_strict | reply_unknown | reply_stop.
     * $ctx: ['kind' => user|group, 'client' => (reply_ok), 'code' => (reply_wrong)]
     */
    public static function reply($key, $ctx, $s = null, $tpl = null) {
        if (!$s) $s = tnar_settings();
        $tpl = $tpl ?? self::get($key);
        $v = array('nguoi_nhan' => ($ctx['kind'] ?? 'user') === 'group' ? 'nhóm này' : 'anh/chị', 'ky_ten' => TNAR_Zalo::sign($s), 'ngay_hom_nay' => current_time('d/m/Y'));
        $b = null;
        if ($key === 'reply_ok' && !empty($ctx['client'])) {
            list($cv, $b) = self::client_vars($ctx['client'], null, $s, self::used_vars($tpl));
            $v += $cv;
            $v['em_se_nhan'] = self::will_send($s);
        }
        if ($key === 'reply_admin_ok') $v['loai_tin'] = 'cảnh báo ngân sách mọi khách' . (!empty($s['zalo_t_stale']) ? ', dữ liệu ngừng cập nhật' : '');
        if ($key === 'reply_wrong' || $key === 'reply_wrong_strict') $v['ma_nhap'] = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($ctx['code'] ?? '')));
        return TNAR_Zalo::clean_text(self::render($tpl, $v, $b));
    }

    /* ================= Trang quản lý: lưu / xem trước / gửi thử ================= */

    /** Text thuần từ ô nhập: sanitize_textarea_field nhưng GIỮ dấu < > (VD "DK <mã>" của mẫu gốc) – nội dung luôn escape khi in ra */
    public static function clean_input($raw, $type) {
        $raw = str_replace(array("\r\n", "\r"), "\n", (string) $raw);
        $raw = mb_substr($raw, 0, self::MAX_RAW);
        $lt = "\x01LT\x01"; $gt = "\x01GT\x01";
        $t = str_replace(array('<', '>'), array($lt, $gt), $raw);
        $t = $type === 'subject' ? sanitize_text_field($t) : sanitize_textarea_field($t);
        $t = str_replace(array($lt, $gt), array('<', '>'), $t);
        $t = str_replace("\x01", '', $t);
        if ($type === 'subject') $t = self::subject_clean($t);
        return rtrim($t);
    }

    /** Khách dùng để điền thử: khách chọn > khách đang bật đầu tiên > khách mẫu */
    public static function sample_client($id = 0) {
        $c = $id ? TNAR_DB::client((int) $id) : null;
        if (!$c) { $l = TNAR_DB::clients(true); $c = $l ? $l[0] : null; }
        if (!$c) $c = array('id' => 0, 'name' => 'Khách mẫu', 'codes' => 'KHMAU', 'token' => 'xxxxxxxxxxxxxxxxxxxxxxxx', 'pay_bank' => 0, 'start_month' => current_time('Y-m'), 'active' => 1, 'emails' => '');
        return $c;
    }

    private static function sample_sum($c) {
        if (!empty($c['id'])) return TNAR_DB::summary($c);
        return array('balance' => 1500000, 'burn' => 600000, 'days_left' => 2.5);
    }

    /** Khoản tiền gần nhất của khách (xem trước tin xác nhận); chưa có → 5.000.000 đ hôm nay */
    private static function sample_payment($c) {
        $l = !empty($c['id']) ? TNAR_DB::payments((int) $c['id'], null, null, 5) : array();
        foreach ($l as $p) if ((int) $p['amount'] > 0) return array($p['pay_date'], (int) $p['amount']);
        return array(current_time('Y-m-d'), 5000000);
    }

    /** Danh sách khách cho xem trước tin admin: khách chọn + tối đa 2 khách đang bật khác */
    private static function sample_items($c) {
        $items = array(array('client' => $c, 'sum' => self::sample_sum($c)));
        foreach (TNAR_DB::clients(true) as $x) {
            if (count($items) >= 3) break;
            if ((int) $x['id'] === (int) $c['id']) continue;
            $items[] = array('client' => $x, 'sum' => TNAR_DB::summary($x));
        }
        return $items;
    }

    /**
     * Dựng tin của 1 ô với nội dung $tpls (mẫu đang sửa trên trang, chưa lưu) và khách $c.
     * Trả về ['subject' => '' | tiêu đề, 'text' => nội dung, 'parts' => số tin Zalo, 'len' => ký tự trước khi cắt].
     */
    public static function build($key, $tpls, $c, $s = null) {
        if (!$s) $s = tnar_settings();
        $d = self::defs();
        $g = function ($k) use ($tpls) { return isset($tpls[$k]) && trim((string) $tpls[$k]) !== '' ? (string) $tpls[$k] : self::get($k); };
        $sum = self::sample_sum($c);
        $grp = $d[$key]['group'];
        $out = array('subject' => '', 'text' => '', 'parts' => 1, 'len' => 0);
        if ($grp === 'budget') {
            list($v, $bk) = self::client_vars($c, $sum, $s);
            $out['text'] = self::render($g('budget'), $v, $bk);
            if ($key === 'budget_subject') $out['subject'] = self::budget_subject($c, $sum, $s, $g('budget_subject'));
        } elseif ($grp === 'admin') {
            $items = self::sample_items($c);
            $msgs = self::admin_budget($items, $s, $g('admin_budget'), $g('admin_budget_line'));
            $out['text'] = self::admin_budget($items, $s, $g('admin_budget'), $g('admin_budget_line'), true);
            $out['parts'] = max(1, count($msgs));
            if ($key === 'admin_budget_subject') $out['subject'] = self::admin_budget_subject($items, $s, $g('admin_budget_subject'));
        } elseif ($grp === 'payment') {
            list($date, $amt) = self::sample_payment($c);
            $bal = (int) round($sum['balance']);
            list($v, $b) = self::pay_vars($c, $date, $amt, $bal, $s, $g('payment'));
            $out['text'] = self::render($g('payment'), $v, $b);
            if ($key === 'payment_subject') $out['subject'] = self::payment_subject($c, $date, $amt, $bal, $s, $g('payment_subject'));
        } else {
            $out['text'] = self::render($g($key), self::reply_sample_vars($key, $c, $s, $g($key)), $key === 'reply_ok' ? self::client_vars($c, $sum, $s)[1] : null);
        }
        $out['text'] = TNAR_Zalo::norm_text($out['text']);
        $out['len'] = mb_strlen($out['text']);
        if ($grp !== 'admin') $out['text'] = TNAR_Zalo::clean_text($out['text']);
        return $out;
    }

    private static function reply_sample_vars($key, $c, $s, $tpl) {
        $v = array('nguoi_nhan' => 'anh/chị', 'ky_ten' => TNAR_Zalo::sign($s), 'ngay_hom_nay' => current_time('d/m/Y'));
        if ($key === 'reply_ok') { list($cv) = self::client_vars($c, self::sample_sum($c), $s); $v += $cv; $v['em_se_nhan'] = self::will_send($s); }
        if ($key === 'reply_admin_ok') $v['loai_tin'] = 'cảnh báo ngân sách mọi khách' . (!empty($s['zalo_t_stale']) ? ', dữ liệu ngừng cập nhật' : '');
        if ($key === 'reply_wrong' || $key === 'reply_wrong_strict') $v['ma_nhap'] = TNAR_DB::pay_code($c);
        return $v;
    }

    /** Mẫu gửi lên từ trang (đã làm sạch) */
    private static function posted($p) {
        $in = isset($p['tpl']) && is_array($p['tpl']) ? $p['tpl'] : array();
        $out = array();
        foreach (self::defs() as $k => $d) if (isset($in[$k]) && is_scalar($in[$k])) $out[$k] = self::clean_input($in[$k], $d['type']);
        return $out;
    }

    /** Cảnh báo của 1 ô (không chặn) */
    public static function warnings($key, $text) {
        $d = self::defs()[$key];
        $w = array();
        $bad = self::unknown_vars($key, $text);
        if ($bad) $w[] = $d['label'] . ': biến không tồn tại ' . implode(' ', $bad) . ' (sẽ in nguyên văn)';
        if ($key === 'budget') {
            $miss = array();
            foreach (array('link_bao_cao', 'so_tien_nap') as $n) if (strpos($text, '{' . $n . '}') === false) $miss[] = '{' . $n . '}';
            if ($miss) $w[] = 'Tin sắp hết ngân sách gửi khách thiếu ' . implode(' ', $miss) . ' – khách khó biết nạp bao nhiêu / mở báo cáo ở đâu';
        }
        if ($key === 'admin_budget' && strpos($text, '{danh_sach}') === false) $w[] = 'Tin admin thiếu {danh_sach} – danh sách khách sẽ tự thêm ở cuối tin';
        return $w;
    }

    /** Lưu mẫu: ô trống / giống mẫu gốc → dùng mẫu gốc. Ô quá 2000 ký tự sau khi điền thử → không lưu ô đó. */
    public static function save($p) {
        $d = self::defs();
        $in = self::posted($p);
        $cur = self::saved();
        $c = self::sample_client((int) ($p['client'] ?? 0));
        $s = tnar_settings();
        $warn = array(); $err = array(); $n = 0;
        foreach ($in as $k => $t) {
            if ($t === '' || $t === $d[$k]['def']) { if (isset($cur[$k])) { unset($cur[$k]); $n++; } continue; }
            $all = $in; $all[$k] = $t;
            if ($d[$k]['type'] === 'zalo') {
                $b = self::build($k, $all, $c, $s);
                $len = $d[$k]['group'] === 'admin' ? mb_strlen(self::admin_wrap_probe($all, $c, $s)) : $b['len'];
                if ($len > self::MAX_LEN) { $err[] = $d[$k]['label'] . ' (' . self::groups()[$d[$k]['group']] . '): dài ' . number_format($len, 0, ',', '.') . ' ký tự sau khi điền thử, quá ' . self::MAX_LEN . ' – CHƯA LƯU ô này.'; continue; }
            }
            foreach (self::warnings($k, $t) as $x) $warn[] = $x;
            if (($cur[$k] ?? null) !== $t) { $cur[$k] = $t; $n++; }
        }
        update_option(self::OPT, $cur, false);
        $msg = $err ? implode("\n", $err) . "\n" : '';
        $msg .= 'Đã lưu mẫu nội dung tin' . ($n ? '' : ' (không có thay đổi)') . '.';
        if ($warn) $msg .= "\nLưu ý:\n- " . implode("\n- ", array_unique($warn));
        return array('ok' => !$err, 'warn' => (bool) $warn, 'msg' => $msg);
    }

    /** Độ dài tin admin với đúng 1 khách (giới hạn từng tin; nhiều khách thì tự tách tin) */
    private static function admin_wrap_probe($all, $c, $s) {
        $g = function ($k) use ($all) { return isset($all[$k]) && trim((string) $all[$k]) !== '' ? (string) $all[$k] : self::get($k); };
        return self::admin_budget(array(array('client' => $c, 'sum' => self::sample_sum($c))), $s, $g('admin_budget'), $g('admin_budget_line'), true);
    }

    /** Xem trước (không gửi): JSON cho trang quản lý */
    public static function preview($p) {
        $key = sanitize_key((string) ($p['key'] ?? ''));
        $d = self::defs();
        if (!isset($d[$key])) return array('ok' => false, 'msg' => 'Ô mẫu không hợp lệ.');
        $all = self::posted($p);
        $c = self::sample_client((int) ($p['client'] ?? 0));
        $b = self::build($key, $all, $c, tnar_settings());
        $text_now = (isset($all[$key]) && trim($all[$key]) !== '') ? $all[$key] : self::get($key);
        $warn = self::warnings($key, $text_now);
        if ($d[$key]['type'] === 'zalo' && $d[$key]['group'] !== 'admin' && $b['len'] > self::MAX_LEN) $warn[] = 'Dài ' . $b['len'] . ' ký tự – quá ' . self::MAX_LEN . ', sẽ không lưu được.';
        if ($d[$key]['group'] === 'admin') {
            $one = mb_strlen(self::admin_wrap_probe($all, $c, tnar_settings()));
            if ($one > self::MAX_LEN) $warn[] = 'Tin với 1 khách dài ' . $one . ' ký tự – quá ' . self::MAX_LEN . ', sẽ không lưu được.';
            if ($b['parts'] > 1) $warn[] = 'Danh sách dài nên sẽ tách thành ' . $b['parts'] . ' tin Zalo (mỗi tin ≤ ' . self::MAX_LEN . ' ký tự).';
        }
        return array('ok' => true, 'client' => (string) $c['name'], 'subject' => $b['subject'], 'text' => $b['text'], 'len' => $b['len'], 'max' => self::MAX_LEN, 'parts' => $b['parts'], 'warn' => $warn);
    }

    /** Gửi thử cho mình: ô nội dung → Zalo tới người nhận admin (nhật ký "Tin thử"); ô tiêu đề → email tới email admin */
    public static function test($p) {
        $key = sanitize_key((string) ($p['key'] ?? ''));
        $d = self::defs();
        if (!isset($d[$key])) return array('ok' => false, 'msg' => 'Ô mẫu không hợp lệ.');
        $all = self::posted($p);
        $s = tnar_settings();
        $c = self::sample_client((int) ($p['client'] ?? 0));
        $b = self::build($key, $all, $c, $s);
        if ($d[$key]['type'] === 'subject') {
            $to = $s['admin_email'] ?? '';
            if (!is_email($to)) return array('ok' => false, 'msg' => 'Chưa có email admin hợp lệ (tab Cài đặt).');
            $ok = TNAR_Zalo::email($to, $b['subject'], $b['text']);
            return $ok ? array('ok' => true, 'msg' => 'Đã gửi email thử tới ' . $to . '.') : array('ok' => false, 'msg' => 'Gửi email thử thất bại – kiểm tra SMTP.');
        }
        if (!TNAR_Zalo::connected($s)) return array('ok' => false, 'msg' => 'Chưa kết nối bot Zalo.');
        $subs = TNAR_Zalo::subs('admin');
        if (!$subs) return array('ok' => false, 'msg' => 'Chưa có người nhận của admin (nhắn bot: DK ADMIN ' . TNAR_Zalo::admin_code() . ').');
        $pick = function ($k) use ($all) { return isset($all[$k]) && trim($all[$k]) !== '' ? $all[$k] : null; };
        $msgs = $d[$key]['group'] === 'admin'
            ? self::admin_budget(self::sample_items($c), $s, $pick('admin_budget'), $pick('admin_budget_line'))
            : array($b['text']);
        $ok = 0; $fail = 0;
        foreach (array_slice($subs, 0, 2) as $x) foreach ($msgs as $m) { if (TNAR_Zalo::send_sub($x, $m, 'test')) $ok++; else $fail++; }
        foreach (array_slice($subs, 2) as $x) foreach ($msgs as $m) TNAR_Zalo::enqueue(array('kind' => 'chat', 'type' => 'test', 'chat_id' => $x['chat_id'], 'name' => $x['display_name'], 'text' => $m, 'client_id' => 0));
        return $ok ? array('ok' => true, 'msg' => 'Đã gửi tin thử (khách ' . $c['name'] . ') tới ' . min(2, count($subs)) . ' người nhận admin' . (count($subs) > 2 ? ', còn lại chạy nền' : '') . '.' . ($fail ? ' Có lỗi – xem Nhật ký gửi.' : ''))
                   : array('ok' => false, 'msg' => 'Gửi tin thử thất bại – xem Nhật ký gửi Zalo.');
    }
}
