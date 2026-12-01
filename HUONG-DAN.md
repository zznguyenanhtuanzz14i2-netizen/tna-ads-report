# Hướng dẫn cài đặt TNA Ads Report

## 1. Cài plugin
1. WordPress (dichvuquangcaooto.online) → Plugin → Cài mới → Tải plugin lên → chọn `tna-ads-report.zip` → Kích hoạt. (Cập nhật bản mới: tải file zip mới lên, chọn **Thay thế bản hiện tại** – dữ liệu khách và tiền vẫn giữ nguyên.)
2. (Không bắt buộc từ bản 1.1) Nếu link `/bao-cao/...` hoặc `/quan-ly-bao-cao/` báo 404: vào **Cài đặt → Đường dẫn tĩnh**, bấm **Lưu thay đổi** một lần.
3. Menu mới bên trái: **Báo cáo QC**.

## 1b. Trang quản lý trên web (không cần vào wp-admin)
- Địa chỉ: **https://dichvuquangcaooto.online/quan-ly-bao-cao/**
- Lần đầu: vào wp-admin → **Báo cáo QC → Cài đặt** → mục *Trang quản lý trên web* → đặt mật khẩu (tối thiểu 8 ký tự) → Lưu.
- Từ đó đăng nhập bằng mật khẩu này trên mọi máy (giữ đăng nhập 30 ngày). Đang đăng nhập WordPress admin thì vào thẳng không cần mật khẩu.
- Có đủ 4 phần: Tổng quan, Khách hàng, Tiền khách chuyển, Cài đặt. Đổi mật khẩu ngay trong tab Cài đặt (máy khác sẽ bị đăng xuất).
- Sai mật khẩu 5 lần → khoá 15 phút.

## 2. Lấy token Facebook (System User)
1. Vào business.facebook.com → **Cài đặt doanh nghiệp** → **Người dùng → Người dùng hệ thống** → **Thêm** (vai trò: Quản trị viên).
2. Chọn người dùng hệ thống vừa tạo → **Chỉ định tài sản** → **Tài khoản quảng cáo** → chọn các tài khoản của khách → quyền **Xem hiệu quả** (hoặc Quản lý).
3. Bấm **Tạo mã mới** → chọn App (nếu chưa có app: developers.facebook.com → Tạo ứng dụng → loại *Doanh nghiệp*, gắn vào BM của bạn) → Hết hạn: **Không bao giờ** → tick quyền **ads_read** → Tạo → copy mã.
4. Dán mã vào **Báo cáo QC → Cài đặt → Token System User** → Lưu.

## 3. Thêm khách
**Báo cáo QC → Khách hàng → Thêm khách**:
- ID Facebook: lấy trong Trình quản lý quảng cáo (số sau `act=` trên thanh địa chỉ).
- ID Google Ads: dạng `123-456-7890`.
- Chọn cách tính phí: theo % (để trống = tự động 15%/10%) hoặc cố định đ/tháng.
- Tháng bắt đầu tính + số dư đầu kỳ (nếu khách đang còn dư/nợ từ trước).

Sau đó vào **Tổng quan** → chọn ngày bắt đầu → **Đồng bộ Facebook ngay** để lấy số cũ.

## 4. Gắn Google Ads Script vào MCC
1. Mở file `google-ads-script.js` (trong thư mục plugin), sửa 2 dòng đầu `ENDPOINT` và `SECRET` theo trang **Cài đặt** của plugin.
2. Google Ads → chuyển sang tài khoản **MCC** → **Công cụ → Hành động hàng loạt → Tập lệnh** → dấu **+** → xoá nội dung mẫu, dán toàn bộ script.
3. Bấm **Uỷ quyền** → **Xem trước** (xem nhật ký có `HTTP 200`) → **Lưu** → Tần suất: **Hằng giờ**.
4. Lần đầu muốn lấy số cũ: đặt `BACKFILL_FROM = '2026-11-01'`, bấm **Chạy** 1 lần, rồi xoá về `''` và lưu lại.

Tài khoản Google nào đã gửi số nhưng chưa gán khách sẽ hiện ở cuối trang **Khách hàng** để bạn copy ID.

## 5. Nhập tiền khách chuyển
**Báo cáo QC → Tiền khách chuyển** → chọn khách, ngày, số tiền (gõ `5.000.000` được), ghi chú → Thêm.
Nhập số âm nếu hoàn tiền/điều chỉnh.

## 6. Cron thật trên hosting (nên làm)
cPanel → **Cron Jobs** → mỗi 15 phút (`*/15 * * * *`):
```
wget -q -O - https://dichvuquangcaooto.online/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

## 7. Gửi link cho khách
**Tổng quan** → cột *Link báo cáo* → **Copy link** → gửi Zalo cho khách. Muốn thu hồi link: vào khách → **Đổi link báo cáo**.

## Công thức
- Phí % = chi phí tháng × (15% nếu < 10tr, 10% nếu ≥ 10tr) — tạm tính, chốt cuối tháng.
- VAT = 10% × (chi phí + phí).
- Phải thu = chi phí + phí + VAT.
- Số dư cuối tháng = dư đầu tháng + tiền khách chuyển trong tháng − phải thu (chuyển sang tháng sau).
- Còn chạy được = số dư ÷ (chi phí TB 7 ngày gần nhất × (1 + % phí) × 1,1).
- Cảnh báo email khi còn dưới 3 ngày (đổi được theo khách), tối đa 1 email/khách/ngày, trong khung 8h–20h.
