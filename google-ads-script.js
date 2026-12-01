/**
 * TNA Ads Report – Google Ads Script cho tài khoản MCC (Người quản lý)
 * Gửi chi phí + kết quả (chuyển đổi, cuộc gọi) theo ngày + chiến dịch của từng tài khoản con về website.
 * Bản 1.4.0: thêm metrics.conversions và metrics.phone_calls – nhớ DÁN LẠI toàn bộ file này vào Google Ads.
 *
 * Cách dùng: Google Ads (MCC) → Công cụ → Hành động hàng loạt → Tập lệnh → (+) → dán toàn bộ file này
 * → Uỷ quyền → Xem trước → Lưu → Tần suất: Hằng giờ.
 */

// ====== DÁN 2 DÒNG NÀY TỪ TRANG "Báo cáo QC → Cài đặt" TRÊN WEBSITE ======
var ENDPOINT = 'https://dichvuquangcaooto.online/wp-json/tnar/v1/google';
var SECRET   = 'DAN_KHOA_BI_MAT_VAO_DAY';
// ==========================================================================

var DAYS_BACK = 3;          // mỗi lần chạy gửi lại số của 3 ngày gần nhất (gồm hôm nay)
var BACKFILL_FROM = '';     // muốn nạp lại số cũ: điền 'YYYY-MM-DD' (VD '2026-11-01'), chạy 1 lần rồi xoá về ''
var ONLY_ACCOUNT_IDS = [];  // để trống = mọi tài khoản trong MCC; hoặc liệt kê ['123-456-7890', ...]

function main() {
  var it = AdsManagerApp.accounts();
  if (ONLY_ACCOUNT_IDS.length) it = it.withIds(ONLY_ACCOUNT_IDS);
  it = it.get();
  var ok = 0, fail = 0;
  while (it.hasNext()) {
    var acc = it.next();
    try {
      AdsManagerApp.select(acc);
      if (sendAccount(acc)) ok++; else fail++;
    } catch (e) {
      fail++;
      Logger.log('Lỗi ' + acc.getCustomerId() + ': ' + e);
    }
  }
  Logger.log('Xong: ' + ok + ' tài khoản OK, ' + fail + ' lỗi');
}

function sendAccount(acc) {
  var tz = acc.getTimeZone();
  var now = new Date();
  var until = Utilities.formatDate(now, tz, 'yyyy-MM-dd');
  var since = BACKFILL_FROM || Utilities.formatDate(new Date(now.getTime() - (DAYS_BACK - 1) * 86400000), tz, 'yyyy-MM-dd');

  var query =
    'SELECT campaign.id, campaign.name, segments.date, metrics.cost_micros, metrics.impressions, metrics.clicks, ' +
    'metrics.conversions, metrics.phone_calls ' +
    'FROM campaign ' +
    "WHERE segments.date BETWEEN '" + since + "' AND '" + until + "' " +
    'AND metrics.impressions > 0';
  var rows = [];
  var report = AdsApp.search(query);
  while (report.hasNext()) {
    var r = report.next();
    rows.push({
      date: r.segments.date,
      campaign_id: String(r.campaign.id),
      campaign_name: r.campaign.name,
      cost: Number(r.metrics.costMicros || 0) / 1000000,
      impressions: Number(r.metrics.impressions || 0),
      clicks: Number(r.metrics.clicks || 0),
      conv: Number(r.metrics.conversions || 0),
      calls: Number(r.metrics.phoneCalls || 0)
    });
  }
  // Chiến dịch có chi phí nhưng 0 hiển thị (hiếm) – lấy thêm để không sót tiền
  var q2 =
    'SELECT campaign.id, campaign.name, segments.date, metrics.cost_micros, metrics.impressions, metrics.clicks, ' +
    'metrics.conversions, metrics.phone_calls ' +
    'FROM campaign ' +
    "WHERE segments.date BETWEEN '" + since + "' AND '" + until + "' " +
    'AND metrics.impressions = 0 AND metrics.cost_micros > 0';
  var r2 = AdsApp.search(q2);
  while (r2.hasNext()) {
    var x = r2.next();
    rows.push({
      date: x.segments.date, campaign_id: String(x.campaign.id), campaign_name: x.campaign.name,
      cost: Number(x.metrics.costMicros || 0) / 1000000, impressions: 0, clicks: Number(x.metrics.clicks || 0),
      conv: Number(x.metrics.conversions || 0), calls: Number(x.metrics.phoneCalls || 0)
    });
  }

  var payload = {
    account_id: acc.getCustomerId(),
    name: acc.getName(),
    currency: acc.getCurrencyCode(),
    since: since,
    until: until,
    rows: rows
  };
  var resp = UrlFetchApp.fetch(ENDPOINT + '?key=' + encodeURIComponent(SECRET), {
    method: 'post',
    contentType: 'application/json',
    headers: { 'X-TNAR-Key': SECRET },
    payload: JSON.stringify(payload),
    muteHttpExceptions: true
  });
  var code = resp.getResponseCode();
  Logger.log(acc.getCustomerId() + ' ' + acc.getName() + ': HTTP ' + code + ' ' + resp.getContentText().substring(0, 200));
  return code === 200;
}
