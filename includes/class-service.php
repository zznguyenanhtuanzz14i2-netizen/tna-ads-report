<?php
/**
 * Logic lưu dữ liệu dùng chung cho trang wp-admin và trang quản lý trên web (/quan-ly-bao-cao/).
 * Mọi hàm nhận mảng đã wp_unslash và trả về ['ok' => bool, 'msg' => string, ...].
 */
if (!defined('ABSPATH')) exit;

class TNAR_Service {

    private static function money($v) { return number_format((float) $v, 0, ',', '.'); }

    /** Người thao tác (ghi vào nhật ký tiền) – trang quản lý đặt khi có phiên đăng nhập */
    public static $who = '';

    private static function vn_month($mo) { return (int) substr($mo, 5, 2) . '/' . substr($mo, 0, 4); }

    /** Chuẩn hoá tên để so trùng: bỏ dấu, chữ thường, gộp khoảng trắng */
    public static function name_key($name) {
        return trim(preg_replace('/\s+/', ' ', strtolower(remove_accents((string) $name))));
    }

    /**
     * Ghi nhật ký tiền. $src: manual | sepay | paste | system ; $action: add | edit | delete
     */
    public static function log_money($action, $src, $pay, $old_amount, $new_amount, $note = '') {
        global $wpdb;
        $c = !empty($pay['client_id']) ? TNAR_DB::client((int) $pay['client_id']) : null;
        $wpdb->insert(TNAR_DB::t('money_log'), array(
            'created_at'  => current_time('mysql'),
            'src'         => in_array($src, array('manual', 'sepay', 'paste', 'system'), true) ? $src : 'manual',
            'who'         => mb_substr(self::$who !== '' ? self::$who : ($src === 'manual' ? 'không rõ' : 'tự động'), 0, 60),
            'action'      => $action,
            'payment_id'  => (int) ($pay['id'] ?? 0),
            'client_id'   => (int) ($pay['client_id'] ?? 0),
            'client_name' => $c ? mb_substr($c['name'], 0, 191) : mb_substr((string) ($pay['client_name'] ?? ''), 0, 191),
            'pay_date'    => !empty($pay['pay_date']) ? $pay['pay_date'] : null,
            'old_amount'  => $old_amount === null ? null : (int) $old_amount,
            'new_amount'  => $new_amount === null ? null : (int) $new_amount,
            'note'        => mb_substr((string) $note, 0, 255),
        ));
    }

    /** Cảnh báo khi khoản tiền rơi vào tháng đã chốt của khách */
    private static function closed_note($client_id, $date) {
        $mo = substr((string) $date, 0, 7);
        $last = TNAR_DB::last_closed((int) $client_id);
        if ($last === '' || $mo > $last) return '';
        return ' LƯU Ý: tháng ' . self::vn_month($mo) . ' của khách đã chốt sổ – khoản này không đổi số đã chốt mà được tính vào dòng "Điều chỉnh tháng ' . self::vn_month($mo) . '" ở tháng chưa chốt kế tiếp.';
    }

    public static function save_client($p) {
        global $wpdb;
        $id = (int) ($p['id'] ?? 0);
        if ($id && !TNAR_DB::client($id)) return array('ok' => false, 'msg' => 'Không tìm thấy khách', 'id' => 0);
        $sdate = trim((string) ($p['start_date'] ?? ''));
        if ($sdate !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $sdate, $dm) || !checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1]))) {
            return array('ok' => false, 'msg' => 'Ngày bắt đầu tính không hợp lệ (dạng dd/mm/yyyy).', 'id' => $id);
        }
        if ($sdate === '') {
            // Không gửi ngày: theo start_month (nếu có), khách cũ giữ ngày đang dùng (không âm thầm đổi thành hôm nay → sai toàn bộ số dư)
            $old = $id ? TNAR_DB::client($id) : null;
            $sdate = preg_match('/^\d{4}-\d{2}$/', (string) ($p['start_month'] ?? '')) ? $p['start_month'] . '-01' : ($old ? TNAR_Calc::start_date($old) : current_time('Y-m-d'));
        }
        $start = substr($sdate, 0, 7);
        $fee_type = (($p['fee_type'] ?? '') === 'fixed') ? 'fixed' : 'percent';
        $fee_pct = trim((string) ($p['fee_percent'] ?? ''));
        // Mã khách chỉ gồm chữ/số viết liền: báo lỗi thay vì âm thầm bỏ ký tự (KIA-QB → KIAQB sẽ không khớp tên "KIA-QB | …")
        foreach (preg_split('/[,;\s]+/', (string) ($p['codes'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
            if (preg_match('/[^A-Z0-9]/', strtoupper(remove_accents($raw)))) {
                return array('ok' => false, 'msg' => 'Mã khách "' . sanitize_text_field($raw) . '" không hợp lệ: mã chỉ gồm chữ và số viết liền (VD KIAQB), nhiều mã cách nhau dấu phẩy.', 'id' => $id);
            }
        }
        $codes = TNAR_DB::parse_codes($p['codes'] ?? '');
        $data = array(
            'name'            => sanitize_text_field($p['name'] ?? ''),
            'codes'           => implode(', ', $codes),
            'emails'          => sanitize_text_field($p['emails'] ?? ''),
            'fee_type'        => $fee_type,
            'fee_percent'     => $fee_pct === '' ? null : max(0, min(100, (float) str_replace(',', '.', $fee_pct))),
            'fee_fixed'       => max(0, TNAR_DB::parse_money($p['fee_fixed'] ?? 0)),
            'opening_balance' => TNAR_DB::parse_money($p['opening_balance'] ?? 0),
            'start_month'     => $start,
            'start_date'      => $sdate,
            'alert_days'      => max(0, (float) str_replace(',', '.', (string) ($p['alert_days'] ?? 3))),
            'alert_client'    => empty($p['alert_client']) ? 0 : 1,
            'active'          => empty($p['active']) ? 0 : 1,
            'pay_bank'        => in_array((int) ($p['pay_bank'] ?? 0), array(0, 1, 2), true) ? (int) ($p['pay_bank'] ?? 0) : 0,
        );
        if ($data['name'] === '') return array('ok' => false, 'msg' => 'Thiếu tên khách', 'id' => $id);
        if ($fee_type === 'fixed' && $data['fee_fixed'] <= 0) return array('ok' => false, 'msg' => 'Chọn phí cố định thì phải nhập số tiền phí', 'id' => $id);

        if ($id) {
            $wpdb->update(TNAR_DB::t('clients'), $data, array('id' => $id));
        } else {
            $data['token'] = wp_generate_password(24, false, false);
            $data['created_at'] = current_time('mysql');
            $wpdb->insert(TNAR_DB::t('clients'), $data);
            $id = (int) $wpdb->insert_id;
        }
        // TK riêng của khách (ô tick dạng "meta:123" / "google:456")
        $errors = array();
        if (isset($p['own_accounts_present'])) {
            $errors = TNAR_DB::set_owned_accounts($id, (array) ($p['own_accounts'] ?? array()));
        }
        // Mã trùng với khách khác → chiến dịch chứa mã đó sẽ không tự gán được
        foreach (TNAR_DB::clients() as $o) {
            if ((int) $o['id'] === $id) continue;
            if (self::name_key($o['name']) === self::name_key($data['name'])) $errors[] = 'Đã có khách khác cùng tên "' . $o['name'] . '" (' . TNAR_DB::pay_code($o) . ') – dễ chọn nhầm khi ghi tiền. Nên đổi tên cho dễ phân biệt (VD thêm tỉnh/chi nhánh).';
            $dup = array_intersect($codes, TNAR_DB::parse_codes($o['codes']));
            if ($dup) $errors[] = 'Mã ' . implode(', ', $dup) . ' trùng với khách ' . $o['name'] . ' – chiến dịch chứa mã này sẽ phải gán tay.';
        }
        TNAR_DB::recompute_all();
        if ($errors) return array('ok' => true, 'warn' => true, 'msg' => "Đã lưu, nhưng:\n" . implode("\n", $errors), 'id' => $id);
        return array('ok' => true, 'msg' => 'Đã lưu khách ' . $data['name'] . '. Chi phí các chiến dịch đã được tính lại.', 'id' => $id);
    }

    public static function delete_client($id) {
        global $wpdb;
        $id = (int) $id;
        $c = TNAR_DB::client($id);
        foreach (TNAR_DB::payments($id, null, null, 100000) as $pay) self::log_money('delete', 'manual', $pay + array('client_name' => $c['name'] ?? ''), (int) $pay['amount'], null, 'Xoá cùng khách' . ($pay['note'] ? ' – ' . $pay['note'] : ''));
        $wpdb->delete(TNAR_DB::t('accounts'), array('client_id' => $id));
        $wpdb->delete(TNAR_DB::t('payments'), array('client_id' => $id));
        $wpdb->delete(TNAR_DB::t('closings'), array('client_id' => $id));
        // Giao dịch SePay/sao kê đã ghi cho khách này: về "Chờ duyệt" (tiền vẫn đã nhận, có thể ghi cho khách khác)
        $wpdb->query($wpdb->prepare("UPDATE " . TNAR_DB::t('bank_tx') . " SET status = 'pending', client_id = 0, payment_id = 0 WHERE client_id = %d AND status = 'matched'", $id));
        $wpdb->delete(TNAR_DB::t('clients'), array('id' => $id));
        $wpdb->delete(TNAR_DB::t('zalo_subs'), array('client_id' => $id)); // người nhận Zalo của khách
        $wpdb->query($wpdb->prepare("UPDATE " . TNAR_DB::t('campaigns') . " SET manual_client = NULL WHERE manual_client = %d", $id));
        TNAR_DB::recompute_all();
        return array('ok' => true, 'msg' => 'Đã xoá khách. Các chiến dịch của khách này đã chuyển về "chưa gán".');
    }

    public static function new_token($id) {
        global $wpdb;
        $wpdb->update(TNAR_DB::t('clients'), array('token' => wp_generate_password(24, false, false)), array('id' => (int) $id));
        return array('ok' => true, 'msg' => 'Đã đổi link báo cáo. Nhớ gửi link mới cho khách.');
    }

    public static function test_alert($id) {
        $c = TNAR_DB::client((int) $id);
        if (!$c) return array('ok' => false, 'msg' => 'Không tìm thấy khách');
        $s = tnar_settings();
        $c['alert_client'] = 0; // gửi thử: chỉ gửi cho mình
        $sum = TNAR_DB::summary($c);
        if ($sum['days_left'] === null) $sum['days_left'] = 0;
        $ok = TNAR_Alert::send($c, $sum, $s);
        return $ok
            ? array('ok' => true, 'msg' => 'Đã gửi email thử tới ' . $s['admin_email'])
            : array('ok' => false, 'msg' => 'Gửi email thất bại – kiểm tra cấu hình SMTP và email nhận trong Cài đặt.');
    }

    /** Kiểm tra khoản tiền → [ok, msg, data] */
    private static function check_payment($p) {
        $cid = (int) ($p['client_id'] ?? 0);
        $amount = TNAR_DB::parse_money($p['amount'] ?? '');
        $today = current_time('Y-m-d');
        $raw = isset($p['pay_date']) ? trim((string) $p['pay_date']) : '';
        // Ô ngày gửi lên trống/sai → báo lỗi (không âm thầm đổi thành hôm nay – sửa khoản cũ sẽ bị đổi ngày)
        if ($raw !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) return array(false, 'Ngày chuyển không hợp lệ (dạng dd/mm/yyyy).', null);
        if ($raw === '' && array_key_exists('pay_date', $p)) return array(false, 'Chưa nhập ngày chuyển.', null);
        $date = $raw !== '' ? $raw : $today;
        $c = TNAR_DB::client($cid);
        if (!$c || $amount === 0) return array(false, 'Chọn khách và nhập số tiền khác 0', null);
        if (!checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) return array(false, 'Ngày chuyển không hợp lệ', null);
        if ($date > $today) return array(false, 'Ngày chuyển (' . date('d/m/Y', strtotime($date)) . ') ở tương lai – chỉ nhập khoản tiền đã nhận (tới hôm nay).', null);
        return array(true, '', array('client' => $c, 'client_id' => $cid, 'pay_date' => $date, 'amount' => $amount, 'note' => mb_substr(sanitize_text_field($p['note'] ?? ''), 0, 255)));
    }

    /** Thêm khoản tiền. $p['_src'] = manual (mặc định) | sepay | paste – ghi nhật ký */
    public static function add_payment($p) {
        global $wpdb;
        list($ok, $err, $d) = self::check_payment($p);
        if (!$ok) return array('ok' => false, 'msg' => $err);
        $c = $d['client'];
        $wpdb->insert(TNAR_DB::t('payments'), array('client_id' => $d['client_id'], 'pay_date' => $d['pay_date'], 'amount' => $d['amount'], 'note' => $d['note'], 'created_at' => current_time('mysql')));
        $pid = (int) $wpdb->insert_id;
        self::log_money('add', $p['_src'] ?? 'manual', array('id' => $pid, 'client_id' => $d['client_id'], 'pay_date' => $d['pay_date']), null, $d['amount'], $d['note']);
        // Không reset last_alert: nếu hôm nay đã gửi cảnh báo thì không gửi email thứ 2 trong ngày (mai sẽ xét lại)
        // 1.5.0: xác nhận đã nhận tiền qua Zalo (chỉ khi THÊM khoản – sửa/xoá không gọi tới đây)
        // Gửi chạy nền (hàng đợi) trừ khi admin bấm tay; mọi lỗi Zalo bị chặn tại đây – khoản tiền ĐÃ được ghi ở trên
        try { TNAR_Zalo::on_payment($d['client_id'], $d['pay_date'], $d['amount'], $pid); } catch (\Throwable $e) { /* bỏ qua */ }
        $msg = sprintf('Đã thêm %s đ cho %s.', self::money($d['amount']), $c['name']);
        if (substr($d['pay_date'], 0, 7) < $c['start_month']) $msg .= ' LƯU Ý: ngày chuyển trước tháng bắt đầu tính của khách (' . date('d/m/Y', strtotime(TNAR_Calc::start_date($c))) . ') nên chưa được cộng vào số dư. Muốn tính, hãy sửa "Ngày bắt đầu tính" của khách.';
        else $msg .= self::closed_note($d['client_id'], $d['pay_date']);
        return array('ok' => true, 'warn' => strpos($msg, 'LƯU Ý') !== false, 'msg' => $msg, 'client_id' => $d['client_id'], 'id' => $pid);
    }

    /** Sửa khoản tiền: ngày, số tiền, khách, ghi chú – ghi nhật ký số cũ → số mới */
    public static function update_payment($p) {
        global $wpdb;
        $id = (int) ($p['id'] ?? 0);
        $old = $id > 0 ? TNAR_DB::payment($id) : null;
        if (!$old) return array('ok' => false, 'msg' => 'Không tìm thấy khoản tiền.');
        list($ok, $err, $d) = self::check_payment($p);
        if (!$ok) return array('ok' => false, 'msg' => $err);
        $changes = array();
        if ($old['pay_date'] !== $d['pay_date']) $changes[] = 'ngày ' . date('d/m/Y', strtotime($old['pay_date'])) . ' → ' . date('d/m/Y', strtotime($d['pay_date']));
        if ((int) $old['client_id'] !== $d['client_id']) { $oc = TNAR_DB::client((int) $old['client_id']); $changes[] = 'khách ' . ($oc ? $oc['name'] : '#' . $old['client_id']) . ' → ' . $d['client']['name']; }
        if ((string) $old['note'] !== $d['note']) $changes[] = 'ghi chú "' . $old['note'] . '" → "' . $d['note'] . '"';
        if ((int) $old['amount'] !== $d['amount']) $changes[] = 'số tiền';
        if (!$changes) return array('ok' => true, 'msg' => 'Không có thay đổi.');
        $wpdb->update(TNAR_DB::t('payments'), array('client_id' => $d['client_id'], 'pay_date' => $d['pay_date'], 'amount' => $d['amount'], 'note' => $d['note']), array('id' => $id));
        // Giao dịch SePay/sao kê gắn với khoản này: theo khách mới
        $wpdb->update(TNAR_DB::t('bank_tx'), array('client_id' => $d['client_id']), array('payment_id' => $id));
        self::log_money('edit', 'manual', array('id' => $id, 'client_id' => $d['client_id'], 'pay_date' => $d['pay_date']), (int) $old['amount'], $d['amount'], implode('; ', $changes));
        $msg = 'Đã sửa khoản tiền của ' . $d['client']['name'] . ': ' . implode('; ', $changes) . ((int) $old['amount'] !== $d['amount'] ? ' (' . self::money($old['amount']) . ' → ' . self::money($d['amount']) . ' đ)' : '') . '.';
        $note = self::closed_note((int) $old['client_id'], $old['pay_date']) ?: self::closed_note($d['client_id'], $d['pay_date']);
        return array('ok' => true, 'warn' => $note !== '', 'msg' => $msg . $note, 'client_id' => $d['client_id'], 'id' => $id);
    }

    public static function delete_payment($id) {
        global $wpdb;
        $id = (int) $id;
        $old = $id > 0 ? TNAR_DB::payment($id) : null;
        if (!$old) return array('ok' => false, 'msg' => 'Không tìm thấy khoản tiền.');
        $wpdb->delete(TNAR_DB::t('payments'), array('id' => $id));
        self::log_money('delete', 'manual', $old, (int) $old['amount'], null, (string) $old['note']);
        // Khoản tạo từ SePay: giao dịch quay về "Chờ duyệt" để ghi lại cho đúng khách
        $n = $wpdb->query($wpdb->prepare("UPDATE " . TNAR_DB::t('bank_tx') . " SET status = 'pending', client_id = 0, payment_id = 0 WHERE payment_id = %d", $id));
        $note = self::closed_note((int) $old['client_id'], $old['pay_date']);
        return array('ok' => true, 'warn' => $note !== '', 'msg' => 'Đã xoá khoản ' . self::money($old['amount']) . ' đ.' . ($n ? ' Giao dịch SePay tương ứng đã về mục "Chờ duyệt".' : '') . $note);
    }

    /* ---------- SePay ---------- */

    /** Đối soát nội dung CK → ['client' => id|0, 'hits' => [...], 'suggest' => id|0] */
    public static function sepay_match($content) {
        return TNAR_Calc::match_nap(TNAR_DB::tokens($content, false), TNAR_DB::pay_codes());
    }

    /**
     * Nhận 1 giao dịch từ webhook SePay. Trả về trạng thái: duplicate | skipped | matched | pending
     * Chỉ xử lý tiền vào (transferType = in, transferAmount > 0). Trùng id → bỏ qua (SePay gửi lại khi chưa nhận được phản hồi).
     */
    public static function sepay_receive($p) {
        global $wpdb;
        $t = TNAR_DB::t('bank_tx');
        $sid = substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string) ($p['id'] ?? '')), 0, 64);
        if ($sid === '') return 'skipped';
        $amount = (int) round((float) ($p['transferAmount'] ?? 0));
        if (strtolower((string) ($p['transferType'] ?? '')) !== 'in' || $amount <= 0) return 'skipped';
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE sepay_id = %s", $sid))) return 'duplicate';

        $now = current_time('mysql');
        $time = (string) ($p['transactionDate'] ?? '');
        $ts = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $time) ? strtotime($time) : false;
        $time = $ts ? date('Y-m-d H:i:s', $ts) : $now;
        if ($time > $now) $time = $now; // lệch giờ máy chủ: không để giao dịch ở tương lai
        $content = (string) ($p['content'] ?? '');
        if (trim($content) === '') $content = (string) ($p['description'] ?? '');
        $ok = $wpdb->insert($t, array(
            'sepay_id'   => $sid,
            'gateway'    => mb_substr(sanitize_text_field((string) ($p['gateway'] ?? '')), 0, 50),
            'account'    => mb_substr(sanitize_text_field((string) ($p['accountNumber'] ?? '')), 0, 40),
            'tx_time'    => $time,
            'amount'     => $amount,
            'content'    => mb_substr(sanitize_text_field($content), 0, 1000),
            'reference'  => mb_substr(sanitize_text_field((string) ($p['referenceCode'] ?? '')), 0, 100),
            'status'     => 'pending',
            'created_at' => $now,
        ));
        if (!$ok) {
            // 2 lần gửi cùng lúc: khoá UNIQUE chặn lần sau → trùng. Lỗi DB khác → báo lỗi để SePay gửi lại (không mất giao dịch)
            return $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE sepay_id = %s", $sid)) ? 'duplicate' : 'error';
        }
        $tx_id = (int) $wpdb->insert_id;
        $m = self::sepay_match($content);
        // Chặn mềm: khách đã có khoản cùng ngày + cùng số tiền (nhập tay / dán sao kê trước đó) → để chờ duyệt, không tự ghi lần 2
        if ($m['client'] && TNAR_DB::similar_money($m['client'], substr($time, 0, 10), $amount, $tx_id)['payments']) return 'pending';
        if ($m['client']) {
            $r = self::sepay_record($tx_id, $m['client']);
            if ($r['ok']) return 'matched';
        }
        return 'pending';
    }

    /** Ghi 1 giao dịch SePay thành khoản tiền khách chuyển */
    public static function sepay_record($tx_id, $client_id) {
        global $wpdb;
        $t = TNAR_DB::t('bank_tx');
        $tx = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", (int) $tx_id), ARRAY_A);
        if (!$tx || !in_array($tx['status'], array('pending', 'ignored'), true)) return array('ok' => false, 'msg' => 'Giao dịch không còn chờ duyệt.');
        if (!TNAR_DB::client((int) $client_id)) return array('ok' => false, 'msg' => 'Không tìm thấy khách.');
        // Giữ chỗ nguyên tử: bấm "Ghi" 2 lần / 2 tab cùng lúc chỉ 1 lần qua được → không tạo 2 khoản tiền
        if (!$wpdb->query($wpdb->prepare("UPDATE $t SET status = 'busy' WHERE id = %d AND status = %s", (int) $tx_id, $tx['status']))) {
            return array('ok' => false, 'msg' => 'Giao dịch không còn chờ duyệt.');
        }
        $date = substr($tx['tx_time'], 0, 10);
        if ($date > current_time('Y-m-d')) $date = current_time('Y-m-d');
        $r = self::add_payment(array(
            'client_id' => (int) $client_id,
            'pay_date'  => $date,
            'amount'    => (string) $tx['amount'],
            'note'      => trim(($tx['src'] === 'paste' ? 'Sao kê: ' : 'SePay ' . $tx['gateway'] . ' ') . ($tx['src'] === 'paste' ? mb_substr((string) $tx['content'], 0, 60) : $tx['reference'])),
            '_src'      => $tx['src'] === 'paste' ? 'paste' : 'sepay',
        ));
        if (!$r['ok']) { $wpdb->update($t, array('status' => $tx['status']), array('id' => (int) $tx_id)); return $r; }
        $wpdb->update($t, array('status' => 'matched', 'client_id' => (int) $client_id, 'payment_id' => (int) $r['id']), array('id' => (int) $tx_id));
        return $r;
    }

    public static function sepay_ignore($tx_id) {
        global $wpdb;
        $n = $wpdb->update(TNAR_DB::t('bank_tx'), array('status' => 'ignored'), array('id' => (int) $tx_id, 'status' => 'pending'));
        return $n ? array('ok' => true, 'msg' => 'Đã bỏ qua giao dịch.') : array('ok' => false, 'msg' => 'Giao dịch không còn chờ duyệt.');
    }

    public static function sepay_restore($tx_id) {
        global $wpdb;
        $n = $wpdb->update(TNAR_DB::t('bank_tx'), array('status' => 'pending'), array('id' => (int) $tx_id, 'status' => 'ignored'));
        return $n ? array('ok' => true, 'msg' => 'Đã đưa giao dịch về "Chờ duyệt".') : array('ok' => false, 'msg' => 'Không tìm thấy giao dịch đã bỏ qua.');
    }

    /* ---------- Dán sao kê ---------- */

    /** Khoá chống trùng kiểu cũ (≤ 1.4.0): hash(ngày + số tiền + nội dung chuẩn hoá: chữ hoa, không dấu, chỉ chữ/số) */
    public static function paste_key($date, $amount, $content) {
        return sha1(self::paste_base($date, $amount, $content));
    }

    private static function paste_base($date, $amount, $content) {
        return $date . '|' . (int) $amount . '|' . implode(' ', TNAR_DB::tokens($content, false));
    }

    /**
     * Dấu hiệu riêng của 1 giao dịch trên dòng sao kê (1.4.1): mã giao dịch (FT…, cụm chữ+số ≥ 8 ký tự không phải mã khách/NAP),
     * giờ giao dịch, số dư sau giao dịch (các số tiền khác trên dòng). '' = không có → 2 dòng giống hệt không phân biệt được.
     */
    public static function paste_ident($r, $codes = null) {
        if ($codes === null) $codes = TNAR_DB::pay_codes();
        $refs = array();
        foreach (TNAR_DB::tokens($r['content'] ?? '', false) as $t) {
            if (strlen($t) < 8 || isset($codes[$t]) || (strpos($t, 'NAP') === 0 && isset($codes[substr($t, 3)]))) continue;
            if (preg_match('/[A-Z]/', $t) && preg_match('/\d/', $t)) $refs[] = $t;
        }
        $parts = array();
        if ($refs) $parts[] = 'ref=' . implode(',', $refs);
        if (!empty($r['time'])) $parts[] = 't=' . $r['time'];
        if (!empty($r['others'])) $parts[] = 'b=' . implode(',', array_map('intval', (array) $r['others']));
        return implode('|', $parts);
    }

    /**
     * Khoá chống trùng cho cả lần dán (1.4.1), theo thứ tự dòng:
     * - Có mã GD hoặc số dư (dấu hiệu mạnh): khoá = hash(ngày|số tiền|nội dung|dấu hiệu). Dòng y hệt (cùng dấu hiệu) trong lần dán = dòng copy lặp → bỏ qua.
     * - Chỉ có giờ (dấu hiệu yếu – 2 giao dịch thật có thể cùng phút): như trên nhưng dòng y hệt thứ n ≥ 2 dùng hash(...|n) và báo "giống hệt"
     *   thay vì bỏ qua → không mất tiền thật.
     * - Không có: lần xuất hiện thứ 1 dùng khoá kiểu cũ (dán lại vẫn nhận ra), lần thứ n ≥ 2 dùng hash(...|n) → không mất tiền thật.
     * @return array [i => ['key', 'bh' => hash nhóm (ngày|số tiền|nội dung) = khoá kiểu cũ, 'n', 'ident' => bool, 'copy_of' => i|null, 'same' => số dòng giống hệt trong nhóm]]
     */
    public static function paste_keys($rows) {
        $codes = TNAR_DB::pay_codes();
        $out = array(); $nb = array(); $first = array(); $grp = array(); $nw = array();
        foreach ($rows as $i => $r) {
            $base = self::paste_base($r['date'], $r['amount'], $r['content']);
            $ident = self::paste_ident($r, $codes);
            $nb[$base] = ($nb[$base] ?? 0) + 1;
            $n = $nb[$base];
            if ($ident !== '') {
                $key = sha1($base . '|id:' . $ident);
                $weak = strpos($ident, 'ref=') === false && strpos($ident, 'b=') === false;
                $copy = null;
                if ($weak) {
                    $nw[$key] = ($nw[$key] ?? 0) + 1;
                    if ($nw[$key] > 1) $key = sha1($base . '|id:' . $ident . '|' . $nw[$key]);
                    $grp['w|' . $base . '|' . $ident][] = $i;
                } else {
                    $copy = isset($first[$key]) ? $first[$key] : null;
                    if ($copy === null) $first[$key] = $i;
                }
                $out[$i] = array('key' => $key, 'bh' => sha1($base), 'n' => $n, 'ident' => true, 'copy_of' => $copy, 'same' => 0);
            } else {
                $out[$i] = array('key' => $n === 1 ? sha1($base) : sha1($base . '|' . $n), 'bh' => sha1($base), 'n' => $n, 'ident' => false, 'copy_of' => null, 'same' => 0);
                $grp[$base][] = $i;
            }
        }
        foreach ($grp as $list) if (count($list) > 1) foreach ($list as $i) $out[$i]['same'] = count($list);
        return $out;
    }

    /**
     * Trạng thái đã có trong bank_tx → ['status' => '' | matched | pending | ignored, 'sure' => bool]
     * 1) đúng khoá: chắc chắn nếu dòng có dấu hiệu (mã GD/giờ/số dư); dòng không dấu hiệu thì chỉ "có thể" (2 giao dịch thật cùng ngày,
     *    cùng số tiền, cùng nội dung dán ở 2 lần khác nhau có cùng khoá);
     * 2) dòng có dấu hiệu: dòng thứ n của nhóm (ngày|số tiền|nội dung) "có thể đã ghi" nếu đã có ≥ n giao dịch cùng nhóm được ghi KHÔNG có dấu hiệu
     *    (bản cũ, hoặc sao kê dạng thiếu giờ/số dư); 3) dòng không dấu hiệu: "có thể đã ghi" nếu đã có ≥ n giao dịch cùng nhóm (bất kể có dấu hiệu hay
     *    không) → cùng 1 giao dịch dán lại từ định dạng khác (app ↔ Excel) không bị ghi 2 lần.
     * "Có thể đã ghi" (sure = false): không tick sẵn, không tự ghi; người dùng xác nhận "khoản khác – vẫn ghi" thì ghi được (không mất tiền thật).
     * Giao dịch dán từ 1.4.1 lưu reference = "b:<hash nhóm>" (không dấu hiệu) hoặc "bi:<hash nhóm>" (có dấu hiệu).
     */
    private static function paste_status($k) {
        global $wpdb;
        $t = TNAR_DB::t('bank_tx');
        $st = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM $t WHERE dedupe_key = %s", $k['key']));
        if ($st !== '') return array('status' => $st, 'sure' => (bool) $k['ident']);
        $bh = $k['bh'];
        $sql = $k['ident']
            ? $wpdb->prepare("SELECT status FROM $t WHERE src = 'paste' AND (dedupe_key = %s OR reference = %s) ORDER BY id", $bh, 'b:' . $bh)
            : $wpdb->prepare("SELECT status FROM $t WHERE src = 'paste' AND (dedupe_key = %s OR reference IN (%s, %s)) ORDER BY id", $bh, 'b:' . $bh, 'bi:' . $bh);
        $list = $wpdb->get_col($sql) ?: array();
        return array('status' => count($list) >= (int) $k['n'] ? (string) $list[(int) $k['n'] - 1] : '', 'sure' => false);
    }

    /**
     * Đọc sao kê → dòng xem trước: date, amount, content, key, client (khớp NAP+mã), suggest, status ('' | matched | pending | ignored = đã có trước đó),
     * copy_of (dòng lặp trong lần dán), same (số dòng giống hệt không có mã GD/giờ/số dư), dup (cảnh báo có thể trùng)
     */
    public static function paste_preview($text) {
        $rows = TNAR_Calc::parse_statement($text);
        $codes = TNAR_DB::pay_codes();
        $keys = self::paste_keys($rows);
        foreach ($rows as $k => $r) {
            $m = TNAR_Calc::match_nap(TNAR_DB::tokens($r['content'], false), $codes);
            $rows[$k]['key'] = $keys[$k]['key'];
            $rows[$k]['copy_of'] = $keys[$k]['copy_of'];
            $rows[$k]['same'] = $keys[$k]['same'];
            $rows[$k]['n'] = $keys[$k]['n'];
            $rows[$k]['client'] = $m['client'];
            $rows[$k]['suggest'] = $m['suggest'];
            $rows[$k]['hits'] = count($m['hits']);
            $ps = self::paste_status($keys[$k]);
            $rows[$k]['status'] = $ps['status'];
            $rows[$k]['sure'] = $ps['sure'];
            // Có thể trùng: đã có khoản tiền (SePay / nhập tay / sao kê khác) cùng khách, cùng ngày, cùng số tiền
            // (chưa rõ khách → xét mọi khách), hoặc giao dịch SePay chờ duyệt cùng ngày + số tiền → không tick sẵn
            $rows[$k]['dup'] = '';
            if ($rows[$k]['status'] === '' && $rows[$k]['copy_of'] === null) {
                $who = $m['client'] ?: $m['suggest'];
                $sim = TNAR_DB::similar_money($who, $r['date'], $r['amount']);
                if ($sim['payments']) {
                    $p0 = $sim['payments'][0];
                    $rows[$k]['dup'] = 'Có thể trùng: đã có khoản ' . self::money($r['amount']) . ' đ ngày ' . date('d/m/Y', strtotime($r['date'])) . ' của ' . ($p0['client_name'] ?: 'khách #' . $p0['client_id']) . ($p0['note'] !== null && $p0['note'] !== '' ? ' (' . $p0['note'] . ')' : '');
                } elseif ($sim['pending']) {
                    $rows[$k]['dup'] = 'Có thể trùng: có giao dịch SePay ' . self::money($r['amount']) . ' đ cùng ngày đang chờ duyệt';
                }
            }
        }
        return $rows;
    }

    /** Số dòng giống hệt (không có mã GD/giờ/số dư) chưa ghi trong bảng xem trước */
    public static function paste_same_count($rows) {
        $n = 0;
        foreach ($rows as $r) if (!empty($r['same']) && ($r['status'] ?? '') === '') $n++;
        return $n;
    }

    /**
     * Ghi các dòng đã chọn. $rows: dòng đọc từ sao kê (lấy từ máy chủ, không tin số liệu gửi lên); $pick[i] = client_id
     * Dòng đã ghi chắc chắn (trùng khoá có mã GD/giờ/số dư) hoặc dòng copy lặp → bỏ qua. Dòng "có thể đã ghi" (sure = false) chỉ ghi khi i nằm trong
     * $force (người dùng xác nhận là khoản khác) – khi đó dùng khoá mới hash(...|f:j) để không đụng khoá cũ.
     */
    public static function paste_save($rows, $pick, $force = array()) {
        global $wpdb;
        $t = TNAR_DB::t('bank_tx');
        $keys = self::paste_keys($rows);
        $force = array_flip(array_map('intval', (array) $force));
        $ok = 0; $dup = 0; $err = array();
        foreach ((array) $pick as $i => $cid) {
            $i = (int) $i; $cid = (int) $cid;
            if (!isset($rows[$i])) continue;
            $r = $rows[$i];
            if ($cid <= 0) { $err[] = date('d/m/Y', strtotime($r['date'])) . ' ' . number_format($r['amount'], 0, ',', '.') . ' đ: chưa chọn khách'; continue; }
            $k = $keys[$i];
            if ($k['copy_of'] !== null) { $dup++; continue; }
            $ps = self::paste_status($k);
            // Đã ghi chắc chắn → bỏ qua. "Có thể đã ghi" → chỉ ghi khi người dùng xác nhận là khoản khác ($force)
            if ($ps['status'] !== '' && ($ps['sure'] || !isset($force[$i]))) { $dup++; continue; }
            $key = $k['key'];
            if ($ps['status'] !== '' && $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE dedupe_key = %s", $key))) {
                for ($j = 2; $j < 1000; $j++) {
                    $key = sha1(self::paste_base($r['date'], $r['amount'], $r['content']) . '|f:' . $j);
                    if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE dedupe_key = %s", $key))) break;
                }
            }
            $ins = $wpdb->insert($t, array(
                'sepay_id' => 'paste-' . substr($key, 0, 40), 'gateway' => 'Sao kê', 'account' => '', 'tx_time' => $r['date'] . ' ' . (!empty($r['time']) ? $r['time'] : '00:00:00'),
                'amount' => (int) $r['amount'], 'content' => mb_substr(sanitize_text_field($r['content']), 0, 1000), 'reference' => ($k['ident'] ? 'bi:' : 'b:') . $k['bh'],
                'status' => 'pending', 'src' => 'paste', 'dedupe_key' => $key, 'created_at' => current_time('mysql'),
            ));
            if (!$ins) { $dup++; continue; }
            $tx_id = (int) $wpdb->insert_id;
            $p = self::add_payment(array('client_id' => $cid, 'pay_date' => $r['date'], 'amount' => (string) $r['amount'], 'note' => 'Sao kê: ' . mb_substr($r['content'], 0, 60), '_src' => 'paste'));
            if (!$p['ok']) { $wpdb->delete($t, array('id' => $tx_id)); $err[] = date('d/m/Y', strtotime($r['date'])) . ' ' . number_format($r['amount'], 0, ',', '.') . ' đ: ' . $p['msg']; continue; }
            $wpdb->update($t, array('status' => 'matched', 'client_id' => $cid, 'payment_id' => (int) $p['id']), array('id' => $tx_id));
            $ok++;
        }
        $msg = "Đã ghi $ok khoản từ sao kê." . ($dup ? " Bỏ qua $dup khoản đã ghi trước đó/dòng lặp." : '') . ($err ? "\nChưa ghi:\n" . implode("\n", $err) : '');
        return array('ok' => $ok > 0 || !$err, 'warn' => (bool) $err || $dup, 'msg' => $ok || $dup || $err ? $msg : 'Chưa chọn dòng nào.', 'saved' => $ok);
    }

    /* ---------- Chốt sổ tháng (1.4.1) ---------- */

    /**
     * Chốt sổ tới hết tháng $month cho 1 khách ($client_id > 0) hoặc mọi khách (0). Chốt cả các tháng trước đó chưa chốt
     * (từ tháng bắt đầu tính) để sổ liền mạch. Chỉ chốt tháng đã kết thúc (trước tháng hiện tại).
     */
    public static function close_month($month, $client_id = 0) {
        global $wpdb;
        $month = (string) $month;
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) return array('ok' => false, 'msg' => 'Tháng không hợp lệ.');
        if ($month >= current_time('Y-m')) return array('ok' => false, 'msg' => 'Chỉ chốt được tháng đã kết thúc (trước tháng ' . self::vn_month(current_time('Y-m')) . ').');
        $s = tnar_settings();
        $clients = $client_id ? array_filter(array(TNAR_DB::client((int) $client_id))) : TNAR_DB::clients();
        if (!$clients) return array('ok' => false, 'msg' => 'Không tìm thấy khách.');
        $done = array(); $skip = 0; $today = current_time('Y-m-d'); $now = current_time('mysql');
        foreach ($clients as $c) {
            if ($c['start_month'] > $month) { $skip++; continue; }
            $closings = TNAR_DB::closings($c['id']);
            $L = TNAR_DB::ledger($c, $month, $closings);
            $n = 0;
            foreach ($L as $mo => $row) {
                if (isset($closings[$mo])) continue;
                list($fb, $gg) = TNAR_DB::month_platforms($c, $mo, $row['spend']);
                $ok = $wpdb->insert(TNAR_DB::t('closings'), array(
                    'client_id' => (int) $c['id'], 'month' => $mo, 'spend_fb' => $fb, 'spend_gg' => $gg,
                    'fee' => (int) $row['fee'], 'vat' => (int) $row['vat'], 'adj' => (int) $row['adj'], 'total' => (int) $row['total'],
                    'paid' => (int) $row['paid'], 'opening' => (int) $row['opening'], 'closing' => (int) $row['closing'],
                    'fee_rate' => (float) $row['fee_rate'], 'params' => wp_json_encode(TNAR_Calc::closing_snapshot($c, $s, $row['adjust'], $row['fx'] ?? null, $row)),
                    'closed_at' => $now, 'closed_by' => mb_substr(self::$who !== '' ? self::$who : 'hệ thống', 0, 60),
                ));
                if ($ok) $n++;
            }
            if ($n) $done[] = $c['name'] . ($n > 1 ? " ($n tháng)" : '');
        }
        if (!$done) return array('ok' => true, 'msg' => 'Tháng ' . self::vn_month($month) . ' đã được chốt trước đó' . ($client_id ? '' : ' cho mọi khách') . ' – không có gì thay đổi.' . ($skip ? " ($skip khách bắt đầu sau tháng này.)" : ''));
        return array('ok' => true, 'msg' => 'Đã chốt sổ tới hết tháng ' . self::vn_month($month) . ': ' . implode(', ', $done) . '. Số liệu các tháng này giữ nguyên; nếu sau này chi phí/tiền chuyển của tháng đã chốt thay đổi, phần chênh lệch sẽ vào dòng "Điều chỉnh" ở tháng chưa chốt kế tiếp.');
    }

    /** Mở chốt tháng $month (và mọi tháng sau đó đã chốt) cho 1 khách hoặc mọi khách → các tháng này tính lại theo số hiện tại */
    public static function reopen_month($month, $client_id = 0) {
        global $wpdb;
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month)) return array('ok' => false, 'msg' => 'Tháng không hợp lệ.');
        $t = TNAR_DB::t('closings');
        $n = $client_id
            ? $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE client_id = %d AND month >= %s", (int) $client_id, $month))
            : $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE month >= %s", $month));
        if (!$n) return array('ok' => true, 'msg' => 'Tháng ' . self::vn_month($month) . ' chưa chốt – không có gì thay đổi.');
        $c = $client_id ? TNAR_DB::client((int) $client_id) : null;
        return array('ok' => true, 'warn' => true, 'msg' => 'Đã mở chốt từ tháng ' . self::vn_month($month) . ($c ? ' của ' . $c['name'] : ' cho mọi khách') . " ($n tháng-khách). Các tháng này được tính lại theo chi phí, phí, VAT hiện tại – nhớ chốt lại khi đã kiểm tra xong.");
    }

    /** Kiểm tra token Facebook (Cài đặt) */
    public static function check_token() {
        $r = TNAR_Meta::check_token();
        return array('ok' => $r['ok'], 'warn' => !empty($r['warn']), 'msg' => $r['msg']);
    }

    public static function new_sepay_key() {
        $s = tnar_settings();
        $s['sepay_key'] = wp_generate_password(32, false, false);
        update_option('tnar_settings', $s);
        return array('ok' => true, 'msg' => 'Đã tạo khoá SePay mới. Nhớ dán khoá mới vào Webhook trên SePay.');
    }

    /** Lưu cài đặt. Token Facebook để trống = giữ token cũ. */
    public static function save_settings($p) {
        $s = tnar_settings();
        $old_slug = $s['report_slug'];
        $tok = trim(sanitize_text_field($p['meta_token'] ?? ''));
        if ($tok !== '') $s['meta_token'] = $tok;
        if (!empty($p['meta_token_clear'])) $s['meta_token'] = '';
        $s['meta_version']    = preg_match('/^v\d+\.\d+$/', $p['meta_version'] ?? '') ? $p['meta_version'] : 'v23.0';
        $s['meta_days_back']  = max(1, min(30, (int) ($p['meta_days_back'] ?? 3)));
        $s['vat_rate']        = max(0, (float) str_replace(',', '.', (string) ($p['vat_rate'] ?? 10)));
        $s['tier_threshold']  = max(0, TNAR_DB::parse_money($p['tier_threshold'] ?? 10000000));
        $s['fee_low']         = max(0, (float) str_replace(',', '.', (string) ($p['fee_low'] ?? 15)));
        $s['fee_high']        = max(0, (float) str_replace(',', '.', (string) ($p['fee_high'] ?? 10)));
        $s['alert_enabled']   = empty($p['alert_enabled']) ? 0 : 1;
        $s['auto_update']     = empty($p['auto_update']) ? 0 : 1;
        $s['admin_email']     = sanitize_email($p['admin_email'] ?? '');
        $s['alert_hour_from'] = max(0, min(23, (int) ($p['alert_hour_from'] ?? 8)));
        $s['alert_hour_to']   = max(1, min(24, (int) ($p['alert_hour_to'] ?? 20)));
        // Tài khoản nhận tiền (VietQR): chỉ nhận BIN trong danh sách, số TK chỉ giữ chữ số, tên chủ TK viết hoa không dấu
        foreach (array(1, 2) as $i) {
            $bin = (string) ($p['bank' . $i . '_bin'] ?? '');
            $s['bank' . $i . '_bin']  = isset(tnar_banks()[$bin]) ? $bin : '';
            $s['bank' . $i . '_acc']  = substr(preg_replace('/\D+/', '', (string) ($p['bank' . $i . '_acc'] ?? '')), 0, 20);
            $s['bank' . $i . '_name'] = mb_substr(trim(preg_replace('/\s+/', ' ', strtoupper(remove_accents(sanitize_text_field((string) ($p['bank' . $i . '_name'] ?? '')))))), 0, 60);
        }
        $s['zalo_phone'] = substr(preg_replace('/\D+/', '', (string) ($p['zalo_phone'] ?? '')), 0, 15);
        $s['call_phone'] = substr(preg_replace('/[^\d+]+/', '', (string) ($p['call_phone'] ?? '')), 0, 16);
        $slug = sanitize_title($p['report_slug'] ?? 'bao-cao');
        if ($slug === sanitize_title(TNAR_Front::SLUG)) $slug = 'bao-cao'; // không trùng trang quản lý
        $s['report_slug']     = $slug ?: 'bao-cao';
        update_option('tnar_settings', $s);
        if ($s['report_slug'] !== $old_slug) { TNAR_Report::add_rewrite(); flush_rewrite_rules(); }
        return array('ok' => true, 'msg' => 'Đã lưu cài đặt.');
    }

    public static function new_secret() {
        $s = tnar_settings();
        $s['google_secret'] = wp_generate_password(32, false, false);
        update_option('tnar_settings', $s);
        return array('ok' => true, 'msg' => 'Đã tạo khoá mới. Nhớ cập nhật khoá trong Google Ads Script.');
    }

    public static function sync_meta($since) {
        $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $since) ? $since : null;
        if ($since && $since > current_time('Y-m-d')) $since = null;
        if (function_exists('set_time_limit')) @set_time_limit(300);
        $r = TNAR_Meta::sync_all($since);
        return array('ok' => $r['ok'], 'msg' => "Facebook:\n" . $r['msg']);
    }

    /**
     * Gán tay hàng loạt. $map['platform|account|campaign'] = '' (tự động) | '-1' (không tính) | client_id
     */
    /**
     * Lưu gán tay chiến dịch. 1.5.2: chỉ lưu dòng NGƯỜI DÙNG ĐỔI – $orig[key] = giá trị gán tay lúc hiện trang (ô ẩn);
     * thiếu $orig[key] (form cũ / bị cắt do max_input_vars) hoặc giá trị không đổi → bỏ qua (tránh trình duyệt tự điền lại
     * select theo vị trí sau khi tải lại trang làm biến chiến dịch theo TK riêng/mã thành "Gán tay").
     * $orig = null: gọi nội bộ/kiểm thử, lưu mọi dòng khác giá trị hiện tại (như trước).
     */
    public static function assign_campaigns($map, $orig = null) {
        global $wpdb;
        $t = TNAR_DB::t('campaigns');
        $valid = array();
        foreach (TNAR_DB::clients() as $c) $valid[(int) $c['id']] = true;
        $n = 0;
        foreach ((array) $map as $key => $val) {
            $parts = explode('|', (string) $key);
            if (count($parts) !== 3 || !in_array($parts[0], array('meta', 'google'), true)) continue;
            if ($orig !== null) {
                if (!is_array($orig) || !array_key_exists($key, $orig)) continue;
                if (trim((string) $orig[$key]) === trim((string) $val)) continue;
            }
            $val = trim((string) $val);
            if ($val === '') $manual = null;
            elseif ((int) $val === -1) $manual = -1;
            elseif (isset($valid[(int) $val])) $manual = (int) $val;
            else continue;
            $cur = $wpdb->get_var($wpdb->prepare("SELECT manual_client FROM $t WHERE platform = %s AND account_id = %s AND campaign_id = %s", $parts[0], $parts[1], $parts[2]));
            $cur = ($cur === null) ? null : (int) $cur;
            if ($cur === $manual) continue;
            if ($manual === null) {
                $wpdb->query($wpdb->prepare("UPDATE $t SET manual_client = NULL WHERE platform = %s AND account_id = %s AND campaign_id = %s", $parts[0], $parts[1], $parts[2]));
            } else {
                $wpdb->update($t, array('manual_client' => $manual), array('platform' => $parts[0], 'account_id' => $parts[1], 'campaign_id' => $parts[2]));
            }
            $n++;
        }
        TNAR_DB::recompute_all();
        return array('ok' => true, 'msg' => $n ? "Đã cập nhật $n chiến dịch." : 'Không có thay đổi.');
    }

    /**
     * 1.5.2: bỏ gán tay ở các chiến dịch mà gán tay TRÙNG kết quả tự động (mã trong tên / TK riêng) → về "Tự động".
     * Không đổi khách đang tính của chiến dịch nào. Gán tay khác kết quả tự động, "Không tính cho ai" giữ nguyên.
     */
    public static function clear_dup_manual() {
        global $wpdb;
        $t = TNAR_DB::t('campaigns');
        TNAR_DB::recompute_all();
        $rows = $wpdb->get_results("SELECT platform, account_id, campaign_id, name, manual_client FROM $t WHERE manual_client IS NOT NULL AND manual_client > 0", ARRAY_A) ?: array();
        $ctx = TNAR_DB::ctx_public();
        $n = 0;
        foreach ($rows as $r) {
            list($auto) = TNAR_DB::decide(null, $r['name'], $r['platform'], $r['account_id'], $ctx);
            if ((int) $auto !== (int) $r['manual_client']) continue;
            $wpdb->query($wpdb->prepare("UPDATE $t SET manual_client = NULL WHERE platform = %s AND account_id = %s AND campaign_id = %s", $r['platform'], $r['account_id'], $r['campaign_id']));
            $n++;
        }
        TNAR_DB::recompute_all();
        return array('ok' => true, 'msg' => $n ? "Đã bỏ gán tay ở $n chiến dịch (trùng với TK riêng/mã – vẫn tính cho đúng khách cũ, nay theo Tự động)." : 'Không có gán tay nào trùng với TK riêng/mã.');
    }

    /** Đặt TK riêng: $owners['platform|account'] = client_id | '' (dùng chung) */
    public static function set_account_owners($owners) {
        global $wpdb;
        $t = TNAR_DB::t('accounts');
        $n = 0;
        foreach ((array) $owners as $key => $val) {
            $parts = explode('|', (string) $key);
            if (count($parts) !== 2 || !in_array($parts[0], array('meta', 'google'), true)) continue;
            $acc = TNAR_DB::norm_account($parts[1]);
            $cid = (int) $val;
            $cur = (int) $wpdb->get_var($wpdb->prepare("SELECT client_id FROM $t WHERE platform = %s AND account_id = %s", $parts[0], $acc));
            if ($cur === $cid) continue;
            $wpdb->delete($t, array('platform' => $parts[0], 'account_id' => $acc));
            if ($cid > 0 && TNAR_DB::client($cid)) $wpdb->insert($t, array('client_id' => $cid, 'platform' => $parts[0], 'account_id' => $acc));
            $n++;
        }
        TNAR_DB::recompute_all();
        return array('ok' => true, 'msg' => $n ? "Đã cập nhật $n tài khoản." : 'Không có thay đổi.');
    }

    public static function check_update() {
        $r = TNAR_Updater::latest(true);
        delete_site_transient('update_plugins'); // để WordPress nhận bản mới ngay
        wp_update_plugins();
        if (!$r) {
            $c = get_option('tnar_update_checked');
            return array('ok' => false, 'msg' => 'Không kiểm tra được: ' . ($c['error'] ?? 'lỗi không rõ'));
        }
        if (version_compare($r['version'], TNAR_VERSION, '>')) {
            return array('ok' => true, 'warn' => true, 'msg' => 'Có bản mới ' . $r['version'] . ' (đang dùng ' . TNAR_VERSION . '). ' . (!empty(tnar_settings()['auto_update']) ? 'WordPress sẽ tự cài trong vài giờ tới, hoặc bấm "Cập nhật ngay".' : 'Bấm "Cập nhật ngay" để cài.'));
        }
        return array('ok' => true, 'msg' => 'Đang dùng bản mới nhất (' . TNAR_VERSION . ').');
    }

    /** Đặt mật khẩu trang quản lý trên web. Mật khẩu chỉ lưu dạng mã hoá. */
    public static function set_front_password($new, $confirm) {
        $new = (string) $new;
        if (strlen($new) < 8) return array('ok' => false, 'msg' => 'Mật khẩu tối thiểu 8 ký tự.');
        if ($new !== (string) $confirm) return array('ok' => false, 'msg' => 'Hai lần nhập mật khẩu không khớp.');
        update_option('tnar_front_pass', wp_hash_password($new), false);
        return array('ok' => true, 'msg' => 'Đã đặt mật khẩu trang quản lý. Các phiên đăng nhập cũ đã bị đăng xuất.');
    }
}
