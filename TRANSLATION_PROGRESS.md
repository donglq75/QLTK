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
| Thư viện hồ sơ, thông báo, quên/đặt lại mật khẩu | Đang triển khai | Trung tâm thông báo đã dịch bộ lọc, nhãn sự kiện, nút thao tác và trạng thái rỗng; trang Chuyên viên nộp lại bản vẽ đã dịch nhãn trạng thái, biểu mẫu thay PDF và thông báo xử lý. Cần rà soát email workflow và nội dung động |
| Trang duyệt hồ sơ và thao tác hàng loạt | Đang triển khai | Đã nối bộ dịch cho tiêu đề, mô tả quy trình, nhãn, trạng thái và một số thao tác hàng loạt. Còn chuỗi JavaScript và nội dung động cần rà soát |
| Bản vẽ CURRENT và theo dõi ảnh hưởng gói phát hành | Đã dịch giao diện chính | Đã dịch bộ lọc Project/khu vực/công trình/bộ môn/giai đoạn, bảng CURRENT, quyền cập nhật/chỉ xem, đánh giá ảnh hưởng, đề xuất cập nhật và bước CNDA/GĐB phê duyệt |
| Tiếp nhận bản vẽ / Compose Draft | Đã dịch giao diện chính | Đã dịch phạm vi hồ sơ, loại thiết kế/Shop Drawing, bộ lọc, chọn PDF/OneDrive, lưu và khôi phục bản nháp, file nguồn editable, trạng thái xử lý/tải lên, xác nhận xóa và thu hồi bản trình. Dữ liệu Project, mã hồ sơ và tên file mẫu được giữ nguyên |
| Phối hợp bản vẽ | Đã dịch giao diện chính | Đã dịch ma trận quan hệ, lựa chọn bản vẽ phụ thuộc/căn cứ, revision, trạng thái rà soát, biểu mẫu và cảnh báo. Chức năng cũ vẫn giữ nguyên trạng thái hạn chế quyền hiện tại |
| Gói phát hành và sản phẩm phát hành | Đang triển khai | Đã dịch thêm trang Sản phẩm phát hành và trang public_release; bổ sung bộ chọn VI/EN/ZH cho người mở link công khai. Các nội dung email, thông báo và một số chuỗi động phía máy chủ vẫn cần rà soát |

| MPP/WBS và cấu trúc Project | Đang triển khai | Đã nối bộ dịch cho trang Tiến độ MPP và trang Ánh xạ WBS/cấu trúc Project; bổ sung 152 mục từ điển EN/ZH. Còn cảnh báo, lỗi xử lý, chuỗi JavaScript và dữ liệu trạng thái cần rà soát |
| Danh bạ TVTK dùng chung | Đang triển khai | Đã dịch tiêu đề, mô tả, biểu mẫu tạo TVTK, Company Profile, liên kết Project và bảng phiên bản; dữ liệu tên/mã TVTK và Project được giữ nguyên |
| Project Directory | Đang triển khai | Đã dịch phần đầu mối nội bộ/bên ngoài, bảng liên hệ, biểu mẫu cập nhật và cấu hình nhận thông báo. Một số nội dung động và lỗi máy chủ vẫn cần rà soát |
| Tài khoản và phân quyền | Đang triển khai | Đã dịch biểu mẫu tạo tài khoản, gán vai trò, bảng phân công và xác nhận khóa/xóa tài khoản. Thông báo xử lý phía máy chủ còn cần rà soát |
| Đề xuất cấu trúc OneDrive | Đang triển khai | Đã dịch quy trình CN đề xuất – GĐB duyệt – System Admin thực hiện, trạng thái, lịch sử và xác nhận thao tác. Một số thông báo lỗi phía máy chủ còn cần rà soát |
| Link phát hành công khai | Đang triển khai | Đã bổ sung lựa chọn VI/EN/中文 trên trang public_release; lựa chọn ngôn ngữ được giữ trong session khi mở link. Cần kiểm tra thực tế với link đã phát hành và link bị thu hồi |
| Cấu hình SMTP và kiểm tra email | Đã dịch giao diện chính | Đã dịch trang cấu hình SMTP; email workflow nội bộ được chọn ngôn ngữ theo ui_language của người nhận, dịch tiêu đề, nhãn dữ liệu và nút mở hồ sơ/QLTK. Email public gửi Ban/đơn vị ngoài vẫn dùng tiếng Việt vì Project Directory chưa có thiết lập ngôn ngữ cho từng đầu mối; trang public đã có bộ chọn ngôn ngữ |
| Trang cài đặt ban đầu | Đã dịch giao diện chính | Đã bổ sung chọn VI/EN/中文 cho trang cài đặt lần đầu và dịch nhãn, hướng dẫn, lỗi xác thực/cấu hình. Logic khóa cài đặt và bảo mật giữ nguyên |
| Kiểm thử VI/EN/ZH trên desktop và Android WebView | Chưa thực hiện đầy đủ | Cần chạy lại PHP lint trên commit hiện tại và kiểm tra giao diện thực tế |

## Tiến độ
Đây là bảng theo dõi tiến độ thực tế, không phải tuyên bố đã hoàn tất bản dịch. Các mục đang triển khai vẫn còn nội dung động, thông báo và JavaScript cần rà soát.

## Kiểm tra trước khi phát hành
- [ ] PHP syntax check và kiểm tra JavaScript nhúng cho toàn bộ các trang mới bổ sung; CI đang chạy trên commit mới nhất.
- [ ] Rà soát chuỗi còn sót tiếng Việt ở chế độ EN/ZH (không tính dữ liệu người dùng và mã nghiệp vụ).
- [ ] Kiểm tra chuỗi dịch thiếu, lỗi escape HTML/JavaScript và thông báo xác nhận.
- [ ] Kiểm thử đăng nhập, đổi ngôn ngữ, đăng xuất/đăng nhập lại.
- [ ] Kiểm thử các vai trò Chuyên viên, Chủ nhiệm dự án và Giám đốc Ban.
- [ ] Kiểm tra hiển thị trên điện thoại/Android WebView.

## Phụ thuộc triển khai
Nhánh này được tạo từ feat/bulk-review-and-recall-v1 để kế thừa nền mã hiện tại. PR này chỉ chứa phần công việc bổ sung cho đa ngôn ngữ; PR #24 vẫn là PR nền và chưa được tự động gộp hay thay đổi trạng thái.
