# QLTK Multilingual UI — Progress

## Mục tiêu
Hoàn thiện giao diện QLTK bằng tiếng Việt, English và 中文（简体）. QLTK vẫn phục vụ quy trình quản lý thiết kế của doanh nghiệp Việt Nam; English và Chinese là ngôn ngữ hỗ trợ nhân sự nước ngoài làm việc tại công ty.

## Nguyên tắc
- Tiếng Việt là ngôn ngữ gốc và mặc định.
- Dịch theo ngữ cảnh nghiệp vụ thiết kế, xây dựng và quản lý dự án; không thay đổi quy trình hoặc vai trò nghiệp vụ.
- Giữ nguyên dữ liệu do người dùng nhập: tên dự án/công trình, mã bộ môn, mã bản vẽ, tiêu đề hồ sơ...
- Chuẩn hóa thuật ngữ và cách diễn đạt giữa các trang, thông báo, biểu mẫu, bảng và thông báo xác nhận.
- Tên vai trò/viết tắt nội bộ cần có cách diễn đạt rõ nghĩa, nhất quán cho người dùng nước ngoài.

## Theo dõi phạm vi

| Hạng mục | Trạng thái | Ghi chú |
|---|---|---|
| Bộ máy i18n và từ điển VI/EN/ZH | Đã có nền tảng | qltk_i18n.php; tiếp tục rà soát độ phủ và chất lượng thuật ngữ |
| Chọn ngôn ngữ tại trang đăng nhập | Đã triển khai | Lựa chọn khách được giữ trong session và lưu theo tài khoản sau đăng nhập |
| Lưu lựa chọn ngôn ngữ theo tài khoản | Đã triển khai mã | Cần xác nhận migration v51 trên môi trường chạy |
| Menu và bộ chọn ngôn ngữ | Đã triển khai | Người dùng đã xác nhận hiển thị và thao tác được |
| Dashboard, hồ sơ tài khoản, workspace | Đã bắt đầu | Cần rà soát toàn bộ nội dung động, bảng và trạng thái |
| Thư viện hồ sơ, thông báo, quên/đặt lại mật khẩu | Đã bắt đầu | Cần kiểm tra thông báo lỗi, trạng thái rỗng và nội dung JS |
| Trang duyệt hồ sơ và thao tác hàng loạt | Đang triển khai | Đã nối bộ dịch; đã dịch khung trang, tiêu đề, mô tả quy trình, một số nhãn và trạng thái. Còn nhiều nhãn, xác nhận JavaScript và nội dung động cần hoàn thiện |
| Gói phát hành, link công khai, sản phẩm phát hành | Chưa rà soát đầy đủ | Ưu tiên thuật ngữ nhất quán với quy trình hiện tại |
| MPP/WBS, phân công, cấu hình và quản trị | Chưa rà soát đầy đủ | Bao gồm biểu mẫu, bảng, nhãn trạng thái và xác nhận |
| Kiểm thử VI/EN/ZH trên desktop và Android WebView | Chưa thực hiện đầy đủ | Đã bổ sung PHP lint workflow cho nhánh/PR này; lần chạy đầu đang chờ kết quả. Kiểm tra giao diện thực tế còn để sau |

## Tiến độ
Đây là mốc khởi tạo bảng theo dõi, không phải tuyên bố đã hoàn tất bản dịch. Chỉ nâng trạng thái khi mã đã được cập nhật và kiểm tra.

## Kiểm tra trước khi phát hành
- [ ] PHP syntax check cho toàn bộ file PHP thay đổi (workflow đã được bật; chờ kết quả lần chạy đầu).
- [ ] Rà soát chuỗi còn sót tiếng Việt ở chế độ EN/ZH (không tính dữ liệu người dùng và mã nghiệp vụ).
- [ ] Kiểm tra chuỗi dịch thiếu, lỗi escape HTML/JavaScript và thông báo xác nhận.
- [ ] Kiểm thử đăng nhập, đổi ngôn ngữ, đăng xuất/đăng nhập lại.
- [ ] Kiểm thử các vai trò Chuyên viên, Chủ nhiệm dự án và Giám đốc Ban.
- [ ] Kiểm tra hiển thị trên điện thoại/Android WebView.

## Phụ thuộc triển khai
Nhánh này được tạo từ feat/bulk-review-and-recall-v1 để kế thừa nền mã hiện tại. PR này chỉ chứa phần công việc bổ sung cho đa ngôn ngữ; PR #24 vẫn là PR nền và chưa được tự động gộp hay thay đổi trạng thái.
