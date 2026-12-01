<?php
/**
 * Logic lưu dữ liệu dùng chung cho trang wp-admin và trang quản lý trên web (/quan-ly-bao-cao/).
 * Mọi hàm nhận mảng đã wp_unslash và trả về ['ok' => bool, 'msg' => string, ...].
 */
if (!defined('ABSPATH')) exit;

class TNAR_Service {

    private static function money($v) { return number_format((float) $v, 0, ',', '.'); }

    public static function save_client($p) {
        global $wpdb;
        $id = (int) ($p['id'] ?? 0);
        if ($id && !TNAR_DB::client($id)) return array('ok' => false, 'msg' => 'Không tìm thấy khách', 'id' => 0);
        $sdate = $p['start_date'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sdate) || !strtotime($sdate)) {
            $sdate = preg_match('/^\d{4}-\d{2}$/', $p['start_month'] ?? '') ? $p['start_month'] . '-01' : current_time('Y-m-d');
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
        $wpdb->delete(TNAR_DB::t('accounts'), array('client_id' => $id));
        $wpdb->delete(TNAR_DB::t('payments'), array('client_id' => $id));
        // Giao dịch SePay/sao kê đã ghi cho khách này: về "Chờ duyệt" (tiền vẫn đã nhận, có thể ghi cho khách khác)
        $wpdb->query($wpdb->prepare("UPDATE " . TNAR_DB::t('bank_tx') . " SET status = 'pending', client_id = 0, payment_id = 0 WHERE client_id = %d AND status = 'matched'", $id));
        $wpdb->delete(TNAR_DB::t('clients'), array('id' => $id));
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

    public static function add_payment($p) {
        global $wpdb;
        $cid = (int) ($p['client_id'] ?? 0);
        $amount = TNAR_DB::parse_money($p['amount'] ?? '');
        $today = current_time('Y-m-d');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['pay_date'] ?? '') ? $p['pay_date'] : $today;
        $c = TNAR_DB::client($cid);
        if (!$c || $amount === 0) return array('ok' => false, 'msg' => 'Chọn khách và nhập số tiền khác 0');
        if (!checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) return array('ok' => false, 'msg' => 'Ngày chuyển không hợp lệ');
        if ($date > $today) return array('ok' => false, 'msg' => 'Ngày chuyển (' . date('d/m/Y', strtotime($date)) . ') ở tương lai – chỉ nhập khoản tiền đã nhận (tới hôm nay).');
        $wpdb->insert(TNAR_DB::t('payments'), array('client_id' => $cid, 'pay_date' => $date, 'amount' => $amount, 'note' => mb_substr(sanitize_text_field($p['note'] ?? ''), 0, 255), 'created_at' => current_time('mysql')));
        $pid = (int) $wpdb->insert_id;
        // Không reset last_alert: nếu hôm nay đã gửi cảnh báo thì không gửi email thứ 2 trong ngày (mai sẽ xét lại)
        $msg = sprintf('Đã thêm %s đ cho %s.', self::money($amount), $c['name']);
        if (substr($date, 0, 7) < $c['start_month']) $msg .= ' LƯU Ý: ngày chuyển trước tháng bắt đầu tính của khách (' . date('d/m/Y', strtotime(TNAR_Calc::start_date($c))) . ') nên chưa được cộng vào số dư. Muốn tính, hãy sửa "Ngày bắt đầu tính" của khách.';
        return array('ok' => true, 'msg' => $msg, 'client_id' => $cid, 'id' => $pid);
    }

    public static function delete_payment($id) {
        global $wpdb;
        $id = (int) $id;
        if ($id <= 0) return array('ok' => false, 'msg' => 'Không tìm thấy khoản tiền.');
        $wpdb->delete(TNAR_DB::t('payments'), array('id' => $id));
        // Khoản tạo từ SePay: giao dịch quay về "Chờ duyệt" để ghi lại cho đúng khách
        $n = $wpdb->query($wpdb->prepare("UPDATE " . TNAR_DB::t('bank_tx') . " SET status = 'pending', client_id = 0, payment_id = 0 WHERE payment_id = %d", $id));
        return array('ok' => true, 'msg' => 'Đã xoá khoản tiền.' . ($n ? ' Giao dịch SePay tương ứng đã về mục "Chờ duyệt".' : ''));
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

    /** Khoá chống trùng: hash(ngày + số tiền + nội dung chuẩn hoá: chữ hoa, không dấu, chỉ chữ/số) */
    public static function paste_key($date, $amount, $content) {
        return sha1($date . '|' . (int) $amount . '|' . implode(' ', TNAR_DB::tokens($content, false)));
    }

    /** Đọc sao kê → dòng xem trước: date, amount, content, key, client (khớp NAP+mã), suggest, status ('' | matched | pending | ignored = đã có trước đó) */
    public static function paste_preview($text) {
        global $wpdb;
        $rows = TNAR_Calc::parse_statement($text);
        $codes = TNAR_DB::pay_codes();
        foreach ($rows as $k => $r) {
            $m = TNAR_Calc::match_nap(TNAR_DB::tokens($r['content'], false), $codes);
            $rows[$k]['key'] = self::paste_key($r['date'], $r['amount'], $r['content']);
            $rows[$k]['client'] = $m['client'];
            $rows[$k]['suggest'] = $m['suggest'];
            $rows[$k]['hits'] = count($m['hits']);
            $rows[$k]['status'] = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM " . TNAR_DB::t('bank_tx') . " WHERE dedupe_key = %s", $rows[$k]['key']));
            // Có thể trùng: đã có khoản tiền (SePay / nhập tay / sao kê khác) cùng khách, cùng ngày, cùng số tiền
            // (chưa rõ khách → xét mọi khách), hoặc giao dịch SePay chờ duyệt cùng ngày + số tiền → không tick sẵn
            $rows[$k]['dup'] = '';
            if ($rows[$k]['status'] === '') {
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

    /**
     * Ghi các dòng đã chọn. $rows: dòng xem trước (lấy từ máy chủ, không tin số liệu gửi lên); $pick[i] = client_id
     * Dòng đã ghi trước đó (trùng khoá) → bỏ qua, không ghi lần 2.
     */
    public static function paste_save($rows, $pick) {
        global $wpdb;
        $t = TNAR_DB::t('bank_tx');
        $ok = 0; $dup = 0; $err = array();
        foreach ((array) $pick as $i => $cid) {
            $i = (int) $i; $cid = (int) $cid;
            if (!isset($rows[$i])) continue;
            $r = $rows[$i];
            if ($cid <= 0) { $err[] = date('d/m/Y', strtotime($r['date'])) . ' ' . number_format($r['amount'], 0, ',', '.') . ' đ: chưa chọn khách'; continue; }
            $key = self::paste_key($r['date'], $r['amount'], $r['content']);
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE dedupe_key = %s", $key))) { $dup++; continue; }
            $ins = $wpdb->insert($t, array(
                'sepay_id' => 'paste-' . substr($key, 0, 40), 'gateway' => 'Sao kê', 'account' => '', 'tx_time' => $r['date'] . ' 00:00:00',
                'amount' => (int) $r['amount'], 'content' => mb_substr(sanitize_text_field($r['content']), 0, 1000), 'reference' => '',
                'status' => 'pending', 'src' => 'paste', 'dedupe_key' => $key, 'created_at' => current_time('mysql'),
            ));
            if (!$ins) { $dup++; continue; }
            $tx_id = (int) $wpdb->insert_id;
            $p = self::add_payment(array('client_id' => $cid, 'pay_date' => $r['date'], 'amount' => (string) $r['amount'], 'note' => 'Sao kê: ' . mb_substr($r['content'], 0, 60)));
            if (!$p['ok']) { $wpdb->delete($t, array('id' => $tx_id)); $err[] = date('d/m/Y', strtotime($r['date'])) . ' ' . number_format($r['amount'], 0, ',', '.') . ' đ: ' . $p['msg']; continue; }
            $wpdb->update($t, array('status' => 'matched', 'client_id' => $cid, 'payment_id' => (int) $p['id']), array('id' => $tx_id));
            $ok++;
        }
        $msg = "Đã ghi $ok khoản từ sao kê." . ($dup ? " Bỏ qua $dup khoản đã ghi trước đó." : '') . ($err ? "\nChưa ghi:\n" . implode("\n", $err) : '');
        return array('ok' => $ok > 0 || !$err, 'warn' => (bool) $err || $dup, 'msg' => $ok || $dup || $err ? $msg : 'Chưa chọn dòng nào.', 'saved' => $ok);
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
    public static function assign_campaigns($map) {
        global $wpdb;
        $t = TNAR_DB::t('campaigns');
        $valid = array();
        foreach (TNAR_DB::clients() as $c) $valid[(int) $c['id']] = true;
        $n = 0;
        foreach ((array) $map as $key => $val) {
            $parts = explode('|', (string) $key);
            if (count($parts) !== 3 || !in_array($parts[0], array('meta', 'google'), true)) continue;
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
