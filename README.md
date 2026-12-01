# TNA Ads Report

Plugin WordPress báo cáo chi phí quảng cáo Facebook Ads + Google Ads cho từng khách hàng: chi phí, phí dịch vụ, VAT, tiền khách chuyển, số dư chốt theo tháng, cảnh báo sắp hết ngân sách qua email.

- Trang quản lý: `/quan-ly-bao-cao/`
- Link báo cáo khách: `/bao-cao/<mã>/`
- Hướng dẫn cài đặt: [HUONG-DAN.md](HUONG-DAN.md)
- Lịch sử phiên bản: [CHANGELOG.md](CHANGELOG.md)

## Ra phiên bản mới
1. Sửa số phiên bản ở 2 chỗ trong `tna-ads-report.php` (dòng `Version:` và `TNAR_VERSION`).
2. Thêm mục mới vào `CHANGELOG.md`.
3. Commit và push lên `main` → GitHub Actions tự đóng gói `tna-ads-report.zip` và tạo Release `vX.Y.Z` (nếu chưa có).
4. Các website cài plugin tự thấy bản mới và tự cập nhật (nếu bật "Tự động cập nhật").
