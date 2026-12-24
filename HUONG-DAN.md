# Hướng dẫn cài đặt TNA Ads Report (bản 1.5.3)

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

Lưu gán chiến dịch (1.5.2): chỉ những dòng bạn đổi (viền cam) được lưu. Bản cũ có thể đã lưu nhầm cả bảng thành "Gán tay" – bấm **Bỏ gán tay trùng với TK riêng/mã** (dưới bảng chiến dịch) để đưa các dòng gán tay giống hệt kết quả tự động về "Tự động" (khách đang tính không đổi; gán tay khác và "Không tính cho ai" giữ nguyên).

Chiến dịch chưa gán vẫn tốn tiền nhưng chưa tính cho ai → Tổng quan hiện cảnh báo đỏ, tab Tài khoản & chiến dịch có số đỏ. Đổi mã/gán lại thì mọi tháng được tính lại ngay.

## 6. Xem theo khoảng ngày
- Trang **Tổng quan** và **link báo cáo của khách** đều có thanh chọn: Hôm nay, Hôm qua, 7 ngày qua, 30 ngày qua, Tháng này, Tháng trước, **Từ ngày → đến ngày**, **Từ tháng → đến tháng**.
- Chi phí, phí, VAT, phải thu, đã chuyển tính theo khoảng chọn. **Số dư hiện tại** và **Còn chạy** luôn tính tới hôm nay.
- Phí cố định: tháng **có tính phí** (xem mục Công thức) mà có chi tiêu nằm trong khoảng chọn thì cộng **trọn phí tháng** đó. Phí %: tính trên tiền khách nạp theo **ngày nạp** nằm trong khoảng; mức % theo tổng tiền nạp cả tháng.
- Khi chọn trọn 1 tháng, báo cáo khách hiện thêm bảng số dư đầu tháng → cuối tháng.
- Tổng quan có ô **Lọc khách** (gõ tên hoặc mã, không cần dấu); dòng Tổng chỉ cộng khách đang hiện; bộ lọc được nhớ trên trình duyệt.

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
- **Chống trùng (1.4.1):** dòng có mã giao dịch (`FT…`), giờ, hoặc số dư sau GD thì plugin dùng các thông tin này để phân biệt → 2 lần chuyển cùng ngày, cùng số tiền, cùng nội dung vẫn được ghi đủ; dòng copy lặp y hệt (cùng mã/giờ/số dư) tự bỏ qua. Sao kê không có mã/giờ/số dư mà có nhiều dòng giống hệt → bảng xem trước báo **"Có N dòng giống hệt – kiểm tra trước khi ghi"**: đúng là khách chuyển nhiều lần thì giữ tick, dán lặp thì bỏ tick bớt. Cùng 1 giao dịch dán lại từ định dạng khác (app ↔ Excel) vẫn nhận ra "Đã ghi trước đó". Dữ liệu đã ghi bằng bản cũ vẫn được nhận ra.

## 10. Kết quả quảng cáo
- Trang khách có khối **Kết quả** theo khoảng ngày: Tin nhắn, Lead form (Facebook), Cuộc gọi, Chuyển đổi Google, Tổng kết quả, **Giá mỗi kết quả** = chi phí quảng cáo ÷ tổng kết quả. Bảng chiến dịch và Tổng quan có cột Kết quả + Giá/KQ.
- Chuyển đổi Google có thể lẻ (VD 2,33 – Google chia chuyển đổi theo mô hình phân bổ): hiện tối đa 2 chữ số thập phân, Giá/KQ = chi phí ÷ đúng số đang hiện nên khách tự chia vẫn khớp.
- Số do Facebook/Google báo, có thể cập nhật trễ. Facebook: tin nhắn = "Bắt đầu cuộc trò chuyện", lead = lead form, cuộc gọi = "Gọi điện". Google: Chuyển đổi + Cuộc gọi (cần script mới, xem mục 4).
- Số cũ trước bản 1.4: kết quả = 0 cho tới khi đồng bộ lại (Facebook: *Đồng bộ Facebook ngay* chọn ngày bắt đầu; Google: `BACKFILL_FROM`).

## 11. Cảnh báo dữ liệu ngừng cập nhật
- Facebook không đồng bộ được > 3 giờ (hoặc token hết hạn – lỗi 190), hoặc Google Script không gửi số > 3 giờ → **băng đỏ** đầu mọi tab của trang quản lý (nêu nguồn, từ lúc nào, cách sửa) + **email** cho "Email của mình" (tối đa 1 email/6 giờ).
- Trang khách hiện "Số liệu cập nhật lúc HH:MM dd/mm" = lần đồng bộ thật gần nhất (nhiều nền tảng thì lấy mốc cũ hơn). Số liệu của khách cũ hơn 3 giờ → trang khách có **băng vàng** "Số liệu đang được cập nhật, có thể chậm…".
- Tab **Cài đặt** → **Kiểm tra token Facebook**: báo token còn hạn/không hết hạn, có quyền `ads_read` không, thấy bao nhiêu tài khoản quảng cáo (kiểm tra token đã lưu – dán token mới thì Lưu trước).

## 12. Chốt sổ tháng (1.4.1)
- Đầu mỗi tháng: trang quản lý → tab **Chốt sổ** → chọn tháng (mặc định tháng trước), chọn *Tất cả khách* hoặc 1 khách → **Chốt tháng X**. Chốt tháng X chốt luôn các tháng trước đó chưa chốt.
- Tháng đã chốt giữ nguyên số: chi phí FB/Google, phí DV, VAT, phải thu, tiền chuyển, dư đầu/cuối. Đổi % phí, VAT, ngưỡng bậc ở Cài đặt hay phí của khách **chỉ áp dụng cho tháng chưa chốt**.
- Sau khi chốt mà Facebook/Google cập nhật lại chi phí tháng đó, hoặc có khoản tiền ghi thêm/sửa/xoá vào tháng đó → phần chênh lệch hiện thành dòng **"Điều chỉnh tháng X"** ở tháng chưa chốt kế tiếp (cộng vào phải thu, có thể âm), trên bảng tính, Tổng quan và báo cáo khách. Số dư hiện tại, tin nhắc, email, QR luôn khớp.
- Tab Chốt sổ hiện từng khách: đã chốt tới tháng nào, số đã chốt, **lệch so với số chốt** (chi phí/tiền ghi thêm). **Mở chốt** = xoá số đã chốt của tháng đó và các tháng sau → tính lại theo số hiện tại (rồi chốt lại).
- Xem khoảng ngày: tháng đã chốt nằm trọn trong khoảng dùng số đã chốt; chỉ một phần tháng thì tính lại bằng phí/VAT lúc chốt.

## 13. Thông báo qua Zalo Bot (1.5.0)
**Tạo bot (1 lần):**
1. Mở app **Zalo** trên điện thoại → tìm **Zalo Bot Manager** → **Tạo bot** → đặt tên (VD *Bot Tuấn Nguyễn Ads*).
2. Trong Zalo Bot Manager chọn bot → **Reset token** → copy token mới (token cũ hết hiệu lực).
3. Trang quản lý → tab **Zalo** → ô **Token bot** → dán → **Lưu cài đặt Zalo**. Plugin tự **Kết nối** (lấy tên bot + đặt webhook `https://…/wp-json/tnar/v1/zalo` kèm khoá bí mật tự sinh). Báo lỗi thì bấm **Kết nối** lại; lộ token thì Reset token trên Zalo và dán token mới. Token không hiện lại trên trang (chỉ 4 ký tự cuối).
4. Bấm **Kiểm tra webhook** để xem Zalo đã nhận địa chỉ webhook chưa. Webhook cần web chạy **https**.

**Mình (admin) nhận thông báo:** mở bot trên Zalo, nhắn đúng tin **`DK ADMIN <mã>`** (mã hiện ở tab Zalo, khung *Người nhận của admin*, có nút Copy) → bot trả lời đã đăng ký → bấm **Gửi tin thử cho admin** để kiểm tra. Đã nhận Zalo thì không gửi email cảnh báo cho mình nữa (email chỉ dự phòng khi Zalo lỗi).

**Khách nhận thông báo:**
- Trang báo cáo của khách có nút **Nhận thông báo qua Zalo** → mở bot (hoặc hướng dẫn tìm bot theo tên) + tin mẫu **`DK <MÃ> <số>`** có nút Copy (VD `DK KIAQB 482913`). Khách gửi tin này cho bot → bot trả lời đã đăng ký. Mình cũng có thể copy tin này ở form khách / tab Zalo gửi cho khách.
- Nhắn **`DK <MÃ>`** không phân biệt hoa thường, có dấu hay không (`đk kiaqb …`), nhận cả `DK KH12`. Một khách có nhiều người nhận: mỗi người tự nhắn tin DK.
- **Dãy số 6 chữ số** (bật mặc định ở *Đăng ký an toàn*): mã khách như `KH12` dễ đoán, người lạ nhắn được thì xem được số dư của khách. Nhắn thiếu/sai dãy số → vào **Chờ gán** để mình duyệt. Tắt tuỳ chọn này thì chỉ cần `DK <MÃ>`. Đổi link báo cáo của khách thì dãy số cũng đổi (người đã đăng ký vẫn giữ).
- **Nhóm Zalo:** thêm bot vào nhóm (qua **link chia sẻ nhóm**) rồi nhắn `DK <MÃ> <số>` **trong nhóm** → cả nhóm nhận thông báo của khách đó (gói Free: tối đa 3 nhóm, tính năng nhóm đang beta). `DK ADMIN <mã>` trong nhóm → nhóm nhận thông báo của admin.
- Người nhận nhắn **HUY** → dừng nhận (nhắn lại tin DK để nhận lại).
- Trang khách hiện "Đang nhận thông báo Zalo: N người".

**Tab Zalo:**
- **Chờ gán**: tin nhắn bot không khớp mã (tên hiển thị, nội dung, thời gian, gợi ý khách) → chọn khách hoặc *Admin* → **Gán** (bot nhắn xác nhận), hoặc **Bỏ qua**.
- **Người nhận theo khách**: tin DK của từng khách, danh sách người/nhóm đang nhận → **Tắt/Bật**, **Xoá**. Người nhận đã chặn bot / không còn tương tác → tự đánh dấu *Không gửi được* (nhắn lại bot thì tự bật lại).
- **Loại tin** (bật/tắt từng loại):
  1. **Sắp hết ngân sách** (mặc định bật) – cùng điều kiện email cảnh báo: dưới số ngày đặt ở từng khách, tối đa 1 lần/khách/ngày, trong khung giờ ở tab Cài đặt (8–20h). Tin gồm số dư, còn chạy mấy ngày, số tiền nên nạp (đủ 15 ngày, như mã QR), STK, nội dung `NAP MÃ`, link báo cáo. Gửi khách (khi khách bật "Gửi cả cho khách") + admin (từ 1.5.1: admin nhận **1 tin gộp** mọi khách của lượt kiểm tra). Tuỳ chọn gửi kèm ảnh QR (tốn gấp đôi hạn mức).
  2. **Xác nhận đã nhận tiền** (mặc định bật) – khi có khoản mới (nhập tay, SePay, duyệt SePay, dán sao kê): "Em đã nhận X đ ngày dd/mm, số dư hiện tại Y đ". Không gửi khi sửa/xoá khoản, khoản âm; mặc định không gửi khoản có ngày cũ hơn 3 ngày (dán sao kê lùi ngày).
  3. **Tổng kết tháng** (mặc định tắt) – chi phí FB, Google, phí, VAT, kết quả, giá/KQ, số dư cuối + link tháng; gửi sau khi chốt sổ tháng (hoặc từ ngày 1 – tạm tính), 1 lần/khách/tháng.
  4. **Dữ liệu ngừng cập nhật / token lỗi** (mặc định tắt) – chỉ gửi admin.
- **Email dự phòng**: gửi email cho khách khi Zalo lỗi hoặc khách chưa đăng ký Zalo (xác nhận nhận tiền, tổng kết tháng). Cảnh báo ngân sách: khách chưa đăng ký Zalo vẫn nhận email như cũ. Từ 1.5.1 thân email = đúng nội dung tin Zalo (mục 13b).
- **Hạn mức gói Free**: 50 người dùng/bot, 3.000 tin/tháng. Tab Zalo đếm số tin đã gửi trong tháng (đỏ khi ≥ 90%), số người/nhóm đã đăng ký. Đủ 3.000 tin thì plugin tự chuyển sang email (bỏ chặn bằng ô *Đã nâng gói*).
- **Nhật ký gửi Zalo**: 50 tin gần nhất (thời gian, người nhận, khách, loại tin, OK/lỗi + mã lỗi). **Payload webhook lạ**: dữ liệu Zalo gửi tới mà plugin chưa đọc được – gửi cho người làm plugin để chỉnh.
- Bot chỉ nhắn được cho người **đã từng nhắn bot**. Tin nhiều (cảnh báo hàng loạt, dán sao kê nhiều dòng) được gửi dần bằng cron → nên bật Cron thật (mục 15).

## 13b. Mẫu nội dung tin (1.5.1)
Tab **Zalo** → khung **Mẫu nội dung tin** (dưới *Cài đặt Zalo*). **Một mẫu chung cho mọi khách.** Chưa sửa thì tin y hệt bản 1.5.0.
- Sửa được: **Sắp hết ngân sách – gửi khách** (+ tiêu đề email), **Sắp hết ngân sách – gửi admin** (+ tiêu đề email), **Xác nhận đã nhận tiền** (+ tiêu đề email), **Bot trả lời**: đăng ký thành công (khách / admin – dùng cả khi gán tay ở Chờ gán), sai/thiếu mã (2 ô: khi bật / tắt "Đăng ký an toàn"), người lạ nhắn tin thường, nhắn HUY. Tổng kết tháng và báo dữ liệu lỗi giữ nội dung mặc định.
- **Biến** `{ten_bien}` hiện ngay dưới mỗi ô – bấm vào biến để chèn vào chỗ con trỏ, rê chuột để xem ý nghĩa. Hay dùng: `{ten_khach}` `{ma_khach}` `{so_du}` (âm khi nợ) `{so_du_abs}` `{dang_no}` ("Đang nợ X đ" hoặc rỗng) `{so_no}` `{so_du_con}` `{con_chay_ngay}` (0 khi nợ) `{con_chay_neu_du}` (rỗng khi nợ) `{tru_moi_ngay}` `{so_tien_nap}` `{tai_khoan}` `{ngan_hang}` `{stk}` `{chu_tk}` `{noi_dung_ck}` `{link_bao_cao}` `{so_tien_nhan}` `{ngay_nhan}` `{ngay_hom_nay}` `{ky_ten}` `{nguoi_nhan}` ("anh/chị" hoặc "nhóm này"). Số tiền dạng `1.234.567 đ`.
- **Tự bỏ dòng**: dòng có biến mà mọi biến trong dòng đều rỗng thì bỏ cả dòng (không nợ → bỏ dòng `- Đang nợ: {so_no}`; chưa nhập số TK → bỏ dòng `{stk}`). Dòng có `{tai_khoan}`/`{ngan_hang}`/`{stk}`/`{chu_tk}` tự lặp cho TK1 và TK2.
- **Tin admin gộp**: mỗi lượt kiểm tra (mỗi giờ) gom mọi khách sắp hết ngân sách vào 1 tin. Ô thứ nhất là phần đầu/cuối, danh sách khách thay vào `{danh_sach}`; ô *Mỗi khách* là mẫu cho từng khách, VD `{ten_khach}: còn {so_du}, chạy {con_chay_ngay} ngày`. Quá 2.000 ký tự thì tự tách thành nhiều tin.
- Mỗi ô có: **Xem trước** (điền số thật của khách chọn ở ô *Xem trước với số thật của khách*, không gửi), **Gửi thử cho tôi** (gửi nội dung đang soạn tới người nhận admin qua Zalo, nhật ký ghi *Tin thử*; ô tiêu đề thì gửi email thử tới email admin), **Khôi phục mẫu gốc** (điền lại mẫu gốc, bấm **Lưu mẫu tin** để áp dụng). Ô để trống = dùng mẫu gốc.
- Khi **Lưu mẫu tin**: báo biến gõ sai (VD `{so_duu}` – vẫn lưu, sẽ in nguyên văn), **không lưu** ô dài quá 2.000 ký tự sau khi điền thử, nhắc nếu tin hết ngân sách thiếu `{link_bao_cao}` hoặc `{so_tien_nap}` (vẫn lưu).
- **Email dự phòng dùng chung nội dung**: thân email = đúng tin Zalo (link bấm được), tiêu đề lấy từ ô tiêu đề riêng.
- Webhook: Zalo Bot Manager bấm "Kiểm tra webhook" (sự kiện `webhook.test`) → plugin trả 200 và bỏ qua, không ghi vào *Payload webhook lạ*.

## 14. Hằng ngày
- **Tiền khách chuyển** → chọn khách, ngày, số tiền (gõ `5000000` tự thành `5.000.000`) → Thêm. Nhập số âm nếu hoàn/điều chỉnh.
- Danh sách khoản tiền lọc theo **khách + tháng** (mặc định tháng này, có *Tất cả các tháng* – 100 khoản/trang), dòng tổng của tháng. Mỗi khoản có nút **Sửa** (ngày, số tiền, khách, ghi chú) và **Xoá** (hỏi xác nhận). Khoản thuộc tháng đã chốt có nhãn *đã chốt*.
- **Nhật ký thao tác tiền** (cuối tab, 50 dòng gần nhất): thời điểm, nguồn (Tay / SePay / Sao kê) + người làm, Thêm/Sửa/Xoá, khách, số cũ → số mới, ghi chú.
- Mọi ô chọn khách hiện **Tên (MÃ)**; tạo/sửa khách trùng tên với khách khác sẽ có cảnh báo.
- Ô ngày/tháng hiện kiểu Việt `dd/mm/yyyy`, `mm/yyyy`: gõ tay hoặc bấm để mở lịch.
- **Tổng quan** → **Copy link** báo cáo gửi khách qua Zalo.
- Khách số dư âm: trang khách, Tổng quan, tin nhắc, email hiện **"Đang nợ X đ"** (thay cho "Còn chạy 0 ngày"); bảng tính tháng ghi "nợ chuyển từ tháng trước" (có link xem tháng trước).
- Khách số dư âm hoặc sắp hết: **Tổng quan** → nút **Copy tin nhắc** → dán vào Zalo. Tin có số dư, số ngày còn chạy, số tiền gợi ý (15 ngày), nội dung `NAP MÃ` và link báo cáo kèm mã QR.

## 15. Cron thật trên hosting (nên làm)
cPanel → **Cron Jobs** → mỗi 15 phút:
```
wget -q -O - https://dichvuquangcaooto.online/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

## Công thức
- **Phí % (từ 1.5.2) là % cộng thêm trên ngân sách, tách từ số tiền khách nạp**, trừ ngay theo **ngày nạp**: **phí = tiền nạp × % ÷ (100 + %)**, ngân sách quảng cáo (đã gồm VAT) = tiền nạp − phí. % riêng của khách (nhập 0 = miễn phí DV), để trống = theo bậc: tổng các khoản nạp trong tháng < 10tr → 15%, ≥ 10tr → 10% (mức % tạm tính tới khi hết tháng/chốt sổ). Khoản âm (hoàn tiền) → phí âm theo cùng %. Số dư đầu kỳ **không** tính phí. Khoản nạp trong tháng bắt đầu (kể cả trước ngày bắt đầu) vẫn tính phí.
  - VD (10%): nạp 550.000 → phí 50.000 (= 10% của 500.000), ngân sách 500.000. Nạp 1.100.000 → phí 100.000. Nạp 5.000.000 → phí 454.545, ngân sách 4.545.455 = chi phí 4.132.232 + VAT 413.223.
  - Phí làm tròn tới đồng theo luỹ kế trong tháng (tổng các khoảng ngày = cả tháng).
- **Phí cố định (từ 1.5.3)** – xét từng tháng có chi tiêu, tối đa 1 lần phí/tháng:
  1. Có **đợt chuyển khoản chờ tính phí** → tính phí (đợt đó coi như đã tính). Đợt bật khi tháng có khoản nạp dương (nhiều khoản trong 1 tháng = 1 đợt; khoản âm không tạo đợt), hoặc số dư đầu kỳ > 0. Tháng có khoản nạp mà chưa chạy → đợt giữ sang tháng sau có chi tiêu.
  2. Không có đợt chờ: tháng **chạy hoàn toàn bằng tiền dư** (dư đầu tháng ≥ chi phí + VAT của tháng) → **không** tính phí; còn lại (đầu tháng đang nợ/0đ, hoặc tiền dư không đủ phủ) → **tính** phí.
  3. Bắt đầu sau ngày 01: tháng lẻ đầu tiên miễn phí, đợt chuyển khoản của tháng đó **tính phí vào tháng kế tiếp** có chi tiêu.
  - VD: Đức Bình Kia bắt đầu 27/11, CK 27/11 → T11 0, T12 500k. Ngọc Khánh CK T11, T12 chỉ chạy nốt tiền dư → T12 0 (nếu T12 chạy vượt tiền dư → T12 500k). Khách đang nợ chưa CK vẫn chạy → tháng đó vẫn tính phí.
  - Tháng hiện tại đang chạy: xét theo chi phí tới hôm nay, nên phí có thể bật lên khi chi tiêu vượt tiền dư.
  - Tháng không tính phí: bảng tính ghi "Phí dịch vụ: 0 đ (chạy bằng tiền dư của đợt chuyển trước)" hoặc "(tháng lẻ đầu tiên (phí tính vào tháng sau))".
- Tháng đã chốt giữ nguyên số chốt theo quy tắc lúc chốt (không sinh dòng điều chỉnh vì đổi quy tắc); các tháng chưa chốt tính theo quy tắc mới.
- VAT = 10% × chi phí quảng cáo thực chạy (FB + Google), **không** tính trên phí dịch vụ. Phải thu = chi phí + phí + VAT.
- Số dư cuối tháng = dư đầu tháng + tiền khách chuyển − phải thu (chuyển sang tháng sau).
- Còn chạy được = số dư ÷ (chi phí TB 7 ngày × 1,1) – phí DV đã trừ khi nạp (phí %) hoặc trừ trọn trong tháng tính phí (cố định) nên không tính vào mức trừ/ngày. Số tiền gợi ý nạp/QR (khách %) = (mức trừ/ngày × 15 − số dư) × (1 + % phí), làm tròn lên 100.000 đ (theo bậc: tới ngưỡng 10tr thì dùng 10%). Cảnh báo (email + Zalo) khi dưới 3 ngày (đổi theo khách), tối đa 1 lần/khách/ngày, 8h–20h.
