# Hướng dẫn cài đặt TNA Ads Report (bản 1.4)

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
> **Nâng cấp lên 1.4:** phải **dán lại toàn bộ** `google-ads-script.js` mới vào Google Ads (giữ ENDPOINT/SECRET cũ) để gửi thêm Chuyển đổi + Cuộc gọi. Script cũ vẫn chạy, chỉ là kết quả Google = 0.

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

## 7. Nạp tiền bằng mã QR (VietQR)
- Trang quản lý → **Cài đặt** → mục *Nạp tiền*: chọn ngân hàng + nhập số TK + tên chủ TK cho **TK1** (mặc định), tuỳ chọn **TK2**; nhập số **Zalo** và **số gọi**. Chưa nhập TK thì trang khách không hiện nút Nạp tiền.
- Form khách → **Tài khoản nhận tiền**: Mặc định (TK1) / TK1 / TK2 – TK này hiện đầu tiên ở mã QR của khách.
- Trang khách có nút **Nạp tiền** cạnh số dư và trong hộp cảnh báo: mã QR (quét bằng app ngân hàng tự điền sẵn), số TK, chủ TK, nội dung CK (có nút Copy), số tiền gợi ý; có TK2 thì có tab chuyển ngân hàng; nút Nhắn Zalo / Gọi.
- **Số tiền gợi ý** = đủ chạy 15 ngày: (mức trừ/ngày × 15 − số dư), làm tròn lên 100.000 đ. Không chi tiêu hoặc còn đủ tiền thì để khách tự nhập số tiền.
- **Nội dung CK** = `NAP` + mã khách đầu tiên (VD `NAP KIAQB`); khách chưa có mã thì `NAP KH12` (12 = số thứ tự khách).

## 8. SePay – tự ghi tiền khách chuyển (VPBank…)
1. Trang quản lý → **Cài đặt** → khung **SePay**: copy **URL webhook** và **API Key** (plugin tự tạo; bấm *Tạo khoá mới* nếu lộ khoá).
2. my.sepay.vn → **Tích hợp Webhooks** → Thêm: chọn TK ngân hàng, **chỉ chọn giao dịch tiền vào**, URL = URL webhook, Kiểu chứng thực **API Key**, dán khoá → Lưu → bấm gửi thử.
3. Tiền vào có nội dung `NAP MÃ` đúng 1 khách → tự cộng vào **Tiền khách chuyển** (ghi chú `SePay VPBank FT…`, ngày = ngày giao dịch). SePay gửi lại cùng giao dịch cũng không bị cộng 2 lần.
4. Nội dung khác (thiếu NAP, mã lạ, 2 mã) → tab **Tiền khách chuyển** → khối **Chờ duyệt (SePay)** (số đỏ trên menu): chọn khách → **Ghi**, hoặc **Bỏ qua** (xem lại ở "Đã bỏ qua gần đây"). Có mã mà thiếu NAP thì plugin gợi ý sẵn khách.
5. Xoá khoản tiền SePay ở danh sách → giao dịch quay về Chờ duyệt để ghi lại cho đúng khách.
- Hosting làm rơi header Authorization (SePay báo 401): dùng URL webhook kèm `?key=<API Key>`.

## 9. Dán sao kê (ngân hàng chưa nối SePay: VIB, hoặc VPBank khi liên kết lỗi)
- Tab **Tiền khách chuyển** → **Dán sao kê**: copy các dòng lịch sử giao dịch từ app/web ngân hàng hoặc file Excel (mỗi giao dịch 1 dòng, có ngày + số tiền) → **Đọc sao kê**.
- Bảng xem trước: dòng có `NAP MÃ` đúng 1 khách được tick sẵn; thiếu NAP thì có gợi ý, chọn tay. Dòng tiêu đề, dòng tiền ra (số âm/"-", cột Ghi có trống) tự bỏ qua. Số tiền: ưu tiên số có dấu `+` hoặc cột "Ghi có", không thì số đầu tiên sau ngày (số dư không bị lấy nhầm).
- **Ghi các dòng đã chọn** → thêm vào tiền khách chuyển, ghi chú `Sao kê: …`. Dán lại cùng dòng sẽ hiện "Đã ghi trước đó", không ghi lần 2.

## 10. Kết quả quảng cáo
- Trang khách có khối **Kết quả** theo khoảng ngày: Tin nhắn, Lead form (Facebook), Cuộc gọi, Chuyển đổi Google, Tổng kết quả, **Giá mỗi kết quả** = chi phí quảng cáo ÷ tổng kết quả. Bảng chiến dịch và Tổng quan có cột Kết quả + Giá/KQ.
- Số do Facebook/Google báo, có thể cập nhật trễ. Facebook: tin nhắn = "Bắt đầu cuộc trò chuyện", lead = lead form, cuộc gọi = "Gọi điện". Google: Chuyển đổi + Cuộc gọi (cần script mới, xem mục 4).
- Số cũ trước bản 1.4: kết quả = 0 cho tới khi đồng bộ lại (Facebook: *Đồng bộ Facebook ngay* chọn ngày bắt đầu; Google: `BACKFILL_FROM`).

## 11. Cảnh báo dữ liệu ngừng cập nhật
- Facebook không đồng bộ được > 3 giờ (hoặc token hết hạn – lỗi 190), hoặc Google Script không gửi số > 3 giờ → **băng đỏ** đầu mọi tab của trang quản lý (nêu nguồn, từ lúc nào, cách sửa) + **email** cho "Email của mình" (tối đa 1 email/6 giờ).
- Trang khách hiện "Số liệu cập nhật lúc HH:MM dd/mm" = lần đồng bộ thật gần nhất (nhiều nền tảng thì lấy mốc cũ hơn).

## 12. Hằng ngày
- **Tiền khách chuyển** → chọn khách, ngày, số tiền (gõ `5000000` tự thành `5.000.000`) → Thêm. Nhập số âm nếu hoàn/điều chỉnh.
- **Tổng quan** → **Copy link** báo cáo gửi khách qua Zalo.
- Khách số dư âm hoặc sắp hết: **Tổng quan** → nút **Copy tin nhắc** → dán vào Zalo. Tin có số dư, số ngày còn chạy, số tiền gợi ý (15 ngày), nội dung `NAP MÃ` và link báo cáo kèm mã QR.

## 13. Cron thật trên hosting (nên làm)
cPanel → **Cron Jobs** → mỗi 15 phút:
```
wget -q -O - https://dichvuquangcaooto.online/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

## Công thức
- Phí % = chi phí tháng × (15% nếu < 10tr, 10% nếu ≥ 10tr; hoặc % riêng của khách, nhập 0 = miễn phí DV, để trống = theo bậc) – tạm tính, chốt cuối tháng. Hoặc phí cố định/tháng (chỉ tháng có chi tiêu).
- VAT = 10% × chi phí quảng cáo (FB + Google), **không** tính trên phí dịch vụ. Phải thu = chi phí + phí + VAT. VD 8tr, phí 15%: phí 1.200.000, VAT 800.000, phải thu 10.000.000.
- Số dư cuối tháng = dư đầu tháng + tiền khách chuyển − phải thu (chuyển sang tháng sau).
- Còn chạy được = số dư ÷ (chi phí TB 7 ngày × (1 + % phí + 10% VAT); phí cố định: × 1,1). Cảnh báo email khi dưới 3 ngày (đổi theo khách), tối đa 1 email/khách/ngày, 8h–20h.
