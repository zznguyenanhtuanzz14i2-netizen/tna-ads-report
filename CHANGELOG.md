# Lịch sử phiên bản

## 1.5.3
- Phí cố định – quy tắc mới, xét từng tháng có chi tiêu (tối đa 1 phí/tháng): có đợt chuyển khoản chờ tính phí (khoản nạp mới hoặc số dư đầu kỳ dương) → tính phí; không có đợt chờ thì chỉ miễn phí khi tháng chạy hoàn toàn bằng tiền dư (dư đầu tháng ≥ chi phí + VAT), khách đang nợ/hết tiền vẫn chạy → vẫn tính phí.
- Sửa lỗi 1.5.2: tháng lẻ đầu tiên (bắt đầu sau ngày 01) không còn "tiêu" đợt chuyển khoản – phí tính vào tháng kế tiếp có chi tiêu (VD Đức Bình Kia: T11 0, T12 500k).
- Sửa lỗi 1.5.2: khách đang nợ, chưa chuyển khoản nhưng vẫn chạy bị mất phí cố định (VD A Hảo) – nay tính phí.
- Ghi chú phí 0 đ: "chạy bằng tiền dư của đợt chuyển trước" / "tháng lẻ đầu tiên (phí tính vào tháng sau)".
- Tháng đã chốt giữ nguyên số chốt (chốt 1.5.2 giữ quy tắc 1.5.2 cho tháng đó, không sinh điều chỉnh); chốt sổ lưu quy tắc r=3. Phí % không đổi.

## 1.5.2
- Phí %: tách từ **số tiền khách nạp**, ghi theo ngày nạp – phí là % cộng thêm trên ngân sách: phí = tiền nạp × % ÷ (100 + %) (VD 10%: nạp 550.000 → phí 50.000); bậc 15%/10% xét theo tổng tiền nạp trong tháng; hoàn tiền → hoàn phí; số dư đầu kỳ không tính phí. VAT vẫn 10% × chi phí quảng cáo thực chạy.
- Phí cố định: mỗi đợt chuyển khoản mới tính đúng 1 lần phí, vào tháng đầu tiên có chi tiêu kể từ tháng chuyển khoản; tối đa 1 lần/tháng; tháng không có CK mới ghi "Phí dịch vụ: 0 đ (tháng không có chuyển khoản mới)".
- Trừ/ngày = chi phí TB × 1,1 (phí không trừ dần); số tiền gợi ý nạp/QR của khách % = số cần cho quảng cáo × (1 + % phí).
- Tháng đã chốt trước 1.5.2 giữ nguyên số chốt, không sinh dòng điều chỉnh do đổi quy tắc; chốt sổ lưu thêm trạng thái đợt CK.
- Sửa lỗi "Lưu gán chiến dịch" biến chiến dịch theo TK riêng/mã thành "Gán tay" (chỉ lưu dòng đã đổi, chặn trình duyệt tự điền lại); thêm nút "Bỏ gán tay trùng với TK riêng/mã".
- Gồm ô lọc khách ở Tổng quan của 1.5.1.1.

## 1.5.1.1
- Tổng quan: ô lọc khách theo tên/mã (không phân biệt dấu, hoa thường); dòng Tổng chỉ cộng các khách đang hiện; nhớ bộ lọc trên trình duyệt.

## 1.5.1
- Tab Zalo: khung "Mẫu nội dung tin" – tự sửa tin sắp hết ngân sách (khách), tin tổng hợp gửi admin, xác nhận nhận tiền, tin bot trả lời DK/sai mã/HUY; biến tự điền; Xem trước, Gửi thử cho tôi, Khôi phục mẫu gốc.
- Email dự phòng dùng chung nội dung với tin Zalo (tiêu đề sửa riêng); gợi ý nạp đủ chạy 15 ngày, khớp mã QR.
- Admin nhận 1 tin gộp các khách sắp hết ngân sách; tin lỗi thì khách trong tin đó được gửi email dự phòng.
- Bỏ qua tin kiểm tra webhook.test của Zalo.

## 1.5.0
- Thông báo qua Zalo Bot: tab Zalo (kết nối bằng Bot Token, gửi tin thử, người nhận theo khách, chờ gán, nhật ký, đếm tin tháng).
- Khách/nhóm Zalo đăng ký bằng tin "DK <MÃ> <6 số>" (số xác thực hiện trên trang báo cáo của khách).
- Tin bật sẵn: sắp hết ngân sách, xác nhận đã nhận tiền. Làm sẵn nhưng tắt: tổng kết tháng, báo dữ liệu lỗi.
- Email chỉ là dự phòng khi Zalo lỗi hoặc khách chưa đăng ký.
- Gửi Zalo chạy nền qua hàng đợi, không làm chậm webhook SePay hay việc ghi tiền; chống gửi trùng.

## 1.4.1
- Chốt sổ tháng: tháng đã chốt giữ nguyên số; chênh lệch phát sinh sau đó thành dòng "Điều chỉnh tháng X" ở tháng sau; có Mở chốt.
- Tiền khách chuyển: lọc theo khách/tháng, tổng tháng, nút Sửa, hỏi trước khi xoá, nhật ký thao tác tiền.
- Dán sao kê: không gộp nhầm 2 giao dịch thật giống hệt nhau; nhận ra dòng đã ghi từ bản cũ.
- Kết quả Google chỉ tính chuyển đổi (cuộc gọi Google hiện riêng, không cộng).
- Ô chọn ngày kiểu dd/mm/yyyy; "Đang nợ X đ"; ghi chú số dư đầu tháng; băng vàng khi dữ liệu cũ trên trang khách; cảnh báo trùng tên khách; nút Kiểm tra token Facebook; Tổng quan không tràn ngang.
- Sửa 9 lỗi do bot kiểm tra phát hiện (khoảng ngày cắt ngang tháng đã chốt bị cộng điều chỉnh 2 lần, tiền chuyển đếm 2 lần, ngày trống bị đổi thành hôm nay...).

## 1.4.0
- Trang khách: nút Nạp tiền với mã QR VietQR (2 tài khoản nhận, số tiền gợi ý đủ chạy 15 ngày, nội dung "NAP <MÃ>"), nút Zalo/Gọi, thời điểm cập nhật số liệu.
- Kết quả quảng cáo: tin nhắn, lead, cuộc gọi (Facebook), chuyển đổi, cuộc gọi (Google) và giá mỗi kết quả. Cần dán lại Google Ads Script mới.
- Ghi tiền tự động qua webhook SePay (/wp-json/tnar/v1/sepay), có hàng Chờ duyệt.
- Dán sao kê ngân hàng (VIB, VPBank...) để ghi tiền nhanh; chống ghi trùng và cảnh báo "Có thể trùng".
- Băng đỏ + email khi dữ liệu Facebook/Google cũ quá 3 giờ.
- Nút Copy tin nhắc nạp tiền; giao diện điện thoại gọn hơn.
- Sửa 8 lỗi do bot kiểm tra phát hiện (đọc nhầm số dư thành số tiền, lỗi UTF-8, bấm ghi 2 lần, webhook lỗi không gửi lại...).

## 1.3.4
- VAT 10% chỉ tính trên chi phí quảng cáo (FB + Google), không tính trên phí dịch vụ.
- Sửa 13 lỗi do bot kiểm tra phát hiện: cảnh báo sai với khách bắt đầu ở tương lai; báo cáo khách lệch số khi chọn khoảng trước ngày bắt đầu; làm tròn chi phí về số nguyên để bậc phí khớp giữa các trang; cộng dồn khoảng ngày khớp cả tháng; không gửi 2 email/ngày; không cộng tiền nạp ngày tương lai; báo lỗi mã khách có ký tự đặc biệt; cho phép phí 0%; đọc số tiền có phần thập phân; khách tạm tắt không 'nuốt' chiến dịch; từ chối ngày không tồn tại; so khớp link báo cáo phân biệt hoa thường.

## 1.3.3
- Tổng quan: tách cột Chi phí FB và Chi phí Google.
- Báo cáo khách: bảng tính tách dòng Chi phí Facebook / Chi phí Google.

## 1.3.2
- "Ngày bắt đầu tính" theo ngày (thay cho tháng): chi phí trước ngày này không tính; tiền nạp trong tháng bắt đầu vẫn cộng.
- Khách bắt đầu sau ngày 01: tháng lẻ đầu tiên không tính phí cố định.

## 1.3.1
- Bản đầu tiên phát hành qua tự động cập nhật từ GitHub (không thay đổi tính năng).

## 1.3.0
- Chọn khoảng ngày trên Tổng quan và trang báo cáo của khách: Hôm nay, Hôm qua, 7/30 ngày qua, Tháng này, Tháng trước, từ ngày → đến ngày, từ tháng → đến tháng.
- Phí cố định trong khoảng lẻ: cộng trọn phí của mỗi tháng có chi tiêu trong khoảng; phí % xét bậc theo cả tháng.
- Biểu đồ tự chuyển sang theo tháng khi khoảng dài hơn 3 tháng.

## 1.2.1
- Tự đặt lại lịch đồng bộ mỗi giờ nếu bị mất (xảy ra khi cập nhật bằng cách tải đè plugin).

## 1.2.0
- Facebook tự quét mọi tài khoản quảng cáo trong BM (không cần nhập ID).
- Gán chi phí theo từng chiến dịch: Mã khách trong tên chiến dịch, TK riêng, hoặc gán tay; hỗ trợ tài khoản dùng chung nhiều khách.
- Tab mới "Tài khoản & chiến dịch", cảnh báo chiến dịch chưa gán khách.
- Tự động cập nhật plugin từ GitHub Releases.
- wp-admin rút gọn còn 1 trang (mở trang quản lý + đặt mật khẩu).

## 1.1.0
- Trang quản lý trên web /quan-ly-bao-cao/ với mật khẩu riêng (khoá 15 phút sau 5 lần sai).
- Chặn plugin cache lưu trang báo cáo và trang quản lý.
- Tự làm mới đường dẫn khi cập nhật plugin.
- Ô token Facebook không hiển thị lại token đã lưu.

## 1.0.0
- Bản đầu: báo cáo chi phí Facebook/Google theo khách, phí dịch vụ 15%/10% hoặc cố định, VAT 10%, số dư chốt theo tháng, cảnh báo sắp hết ngân sách qua email.
