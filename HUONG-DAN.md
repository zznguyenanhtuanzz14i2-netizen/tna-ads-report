# Hướng dẫn cài đặt TNA Ads Report (bản 1.3)

## 1. Cài / cập nhật plugin
- Lần đầu: WordPress → Plugin → Cài mới → Tải plugin lên → chọn `tna-ads-report.zip` → Kích hoạt.
- Từ bản 1.2: plugin **tự cập nhật** khi có Release mới trên GitHub (bật/tắt ở tab Cài đặt của trang quản lý). Bản cũ hơn 1.2 thì tải zip lên và chọn **Thay thế bản hiện tại** một lần – dữ liệu vẫn giữ nguyên.

## 2. Trang quản lý
- Địa chỉ: **https://dichvuquangcaooto.online/quan-ly-bao-cao/**
- Đặt mật khẩu: wp-admin → **Báo cáo QC** → ô mật khẩu (≥ 8 ký tự). Đang đăng nhập WordPress admin thì vào thẳng.
- Giữ đăng nhập 30 ngày; sai 5 lần → khoá 15 phút.

## 3. Facebook (chỉ làm 1 lần)
1. business.facebook.com → **Cài đặt doanh nghiệp** → **Người dùng hệ thống** → Thêm (Quản trị viên).
2. **Chỉ định tài sản** → chọn TẤT CẢ tài khoản quảng cáo → quyền Xem hiệu quả.
3. **Tạo mã** → chọn App (chưa có: developers.facebook.com → Tạo ứng dụng loại *Doanh nghiệp*, gắn vào BM) → Hết hạn: **Không bao giờ** → tick **ads_read** → copy mã.
4. Trang quản lý → **Cài đặt** → dán token → Lưu → tab **Tài khoản & chiến dịch** → **Quét & đồng bộ Facebook** (chọn ngày bắt đầu, VD 01/11).
→ Plugin tự tìm mọi tài khoản trong BM, không cần nhập ID. Tài khoản mới thêm vào BM sau này cũng tự được quét mỗi giờ.

## 4. Google Ads (chỉ làm 1 lần)
1. Trang quản lý → **Cài đặt** → copy **ENDPOINT** và **SECRET**, dán vào 2 dòng đầu file `google-ads-script.js`.
2. Google Ads → tài khoản **MCC** → **Công cụ → Hành động hàng loạt → Tập lệnh** → (+) → dán script → Uỷ quyền → Xem trước (thấy `HTTP 200`) → Lưu → Tần suất **Hằng giờ**.
3. Lấy số cũ: đặt `BACKFILL_FROM = '2026-11-01'`, chạy 1 lần, rồi trả về `''`.
→ Mọi tài khoản trong MCC tự gửi số về.

## 5. Gán chi phí cho khách – 3 cách (ưu tiên từ trên xuống)
1. **Gán tay** từng chiến dịch (tab Tài khoản & chiến dịch, cột "Gán tay") – dùng cho trường hợp đặc biệt, hoặc chọn "Không tính cho ai" với chiến dịch của chính mình.
2. **Mã khách trong tên chiến dịch** – cách chính cho TK dùng chung nhiều khách. Mỗi khách đặt 1 mã (VD `KIAQB`), đặt tên chiến dịch có mã đó:
   - `KIAQB | Lead | Sorento` ✅  `[KIAQB] Tin nhắn` ✅  `kiaqb_search` ✅
   - Mã phải đứng riêng: `KIAQB2` hay `KIA` **không** khớp `KIAQB`.
   - Tên chứa 2 mã khác nhau → vào danh sách "cần gán tay".
3. **TK riêng của khách** – TK chỉ chạy cho 1 khách: chọn khách ở cột "TK riêng" → mọi chiến dịch trong TK tự về khách đó (không cần mã).

Chiến dịch chưa gán vẫn tốn tiền nhưng chưa tính cho ai → Tổng quan hiện cảnh báo đỏ, tab Tài khoản & chiến dịch có số đỏ. Đổi mã/gán lại thì mọi tháng được tính lại ngay.

## 6. Xem theo khoảng ngày
- Trang **Tổng quan** và **link báo cáo của khách** đều có thanh chọn: Hôm nay, Hôm qua, 7 ngày qua, 30 ngày qua, Tháng này, Tháng trước, **Từ ngày → đến ngày**, **Từ tháng → đến tháng**.
- Chi phí, phí, VAT, phải thu, đã chuyển tính theo khoảng chọn. **Số dư hiện tại** và **Còn chạy** luôn tính tới hôm nay.
- Phí cố định: tháng nào có chi tiêu nằm trong khoảng chọn thì cộng **trọn phí tháng** đó. Phí %: mức % xét theo chi phí cả tháng.
- Khi chọn trọn 1 tháng, báo cáo khách hiện thêm bảng số dư đầu tháng → cuối tháng.

## 7. Hằng ngày
- **Tiền khách chuyển** → chọn khách, ngày, số tiền (gõ `5000000` tự thành `5.000.000`) → Thêm. Nhập số âm nếu hoàn/điều chỉnh.
- **Tổng quan** → **Copy link** báo cáo gửi khách qua Zalo.

## 8. Cron thật trên hosting (nên làm)
cPanel → **Cron Jobs** → mỗi 15 phút:
```
wget -q -O - https://dichvuquangcaooto.online/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

## Công thức
- Phí % = chi phí tháng × (15% nếu < 10tr, 10% nếu ≥ 10tr; hoặc % riêng của khách, nhập 0 = miễn phí DV, để trống = theo bậc) – tạm tính, chốt cuối tháng. Hoặc phí cố định/tháng (chỉ tháng có chi tiêu).
- VAT = 10% × chi phí quảng cáo (FB + Google), **không** tính trên phí dịch vụ. Phải thu = chi phí + phí + VAT. VD 8tr, phí 15%: phí 1.200.000, VAT 800.000, phải thu 10.000.000.
- Số dư cuối tháng = dư đầu tháng + tiền khách chuyển − phải thu (chuyển sang tháng sau).
- Còn chạy được = số dư ÷ (chi phí TB 7 ngày × (1 + % phí + 10% VAT); phí cố định: × 1,1). Cảnh báo email khi dưới 3 ngày (đổi theo khách), tối đa 1 email/khách/ngày, 8h–20h.
