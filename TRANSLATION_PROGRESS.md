# QLTK Multilingual UI — Progress

## Mục tiêu
Hoàn thiện giao diện QLTK bằng tiếng Việt, English và 中文（简体）. QLTK vẫn phục vụ quy trình quản lý thiết kế của doanh nghiệp Việt Nam; English và Chinese là ngôn ngữ hỗ trợ nhân sự nước ngoài.

## Nguyên tắc
- Tiếng Việt là ngôn ngữ gốc và mặc định.
- Dịch theo ngữ cảnh thiết kế, xây dựng và quản lý dự án; không thay đổi quy trình hoặc vai trò nghiệp vụ.
- Giữ nguyên dữ liệu người dùng nhập: tên dự án/công trình, mã bộ môn, mã bản vẽ, tiêu đề hồ sơ và tên file.
- Dịch giao diện, bảng, biểu mẫu, trạng thái, xác nhận, thông báo và các chuỗi JavaScript hiển thị cho người dùng.

## Theo dõi phạm vi

| Hạng mục | Trạng thái | Ghi chú |
|---|---|---|
| Bộ máy i18n VI/EN/ZH | Đã có nền tảng | Từ điển tập trung trong `qltk_i18n.php`; tiếp tục rà soát thuật ngữ và độ phủ |
| Đăng nhập, chọn ngôn ngữ, menu | Đã triển khai mã | Menu và bộ chọn ngôn ngữ đã được người dùng xác nhận hoạt động |
| Lưu ngôn ngữ theo tài khoản | Đã triển khai mã | Phụ thuộc migration v51; chưa xác nhận đã chạy trên hosting |
| Dashboard, profile, workspace, quên/đặt lại mật khẩu | Đã dịch giao diện chính; bổ sung thông báo profile và thẻ công việc | Đã nối EN/ZH cho nhãn vai trò, số liệu gói/hồ sơ, mô tả công việc, trạng thái duyệt dashboard, đổi mật khẩu và ảnh đại diện |
| Thư viện hồ sơ | Đã dịch giao diện chính | Bảng, bộ lọc, trạng thái và các thao tác chính đã nối bộ dịch |
| Duyệt hồ sơ và thao tác hàng loạt | Đã dịch giao diện chính; bổ sung thông báo kết quả và nội dung digest | Đã nối EN/ZH cho xác nhận thu hồi, kết quả duyệt/trả lại, thu hồi cấp Chủ nhiệm/GĐB, tiêu đề và phần tóm tắt thông báo; giữ nguyên nội dung do người dùng nhập |
| Thông báo nội bộ | Đã dịch giao diện chính | Đã dịch bộ lọc, nhãn sự kiện, tiêu đề/nội dung động phổ biến; giữ nguyên tên dự án và hồ sơ |
| Email workflow nội bộ | Đã dịch phần chuẩn | Ngôn ngữ lấy theo `users.ui_language`; đã bổ sung bản dịch EN/ZH cho tiêu đề email, nhãn dữ liệu, CTA và các thông báo thao tác thường gặp. Cần kiểm thử email thực tế theo tài khoản EN/ZH |
| Bản vẽ CURRENT và đánh giá ảnh hưởng gói | Đã dịch giao diện chính | Bộ lọc, bảng CURRENT, quyền cập nhật/chỉ xem, đánh giá ảnh hưởng và bước CNDA/GĐB phê duyệt |
| Tiếp nhận bản vẽ / Compose Draft | Đã dịch giao diện chính; bổ sung lỗi file editable và nộp lại | Phạm vi, loại hồ sơ, chọn PDF/OneDrive, lưu/khôi phục nháp, trạng thái upload, xác nhận xóa/thu hồi, lỗi định dạng/dung lượng và thông báo nộp lại hồ sơ |
| Phối hợp bản vẽ | Đã dịch giao diện chính | Ma trận, bản vẽ phụ thuộc/căn cứ, revision, trạng thái rà soát và biểu mẫu; quyền hiện tại không thay đổi |
| Phát hành gói | Đã dịch giao diện chính; bổ sung hộp xác nhận JavaScript | Đã dịch danh sách gói, nhận Ban/Phòng, trạng thái, hủy/duyệt hủy, snapshot, tham chiếu, cập nhật bộ môn, link public; bổ sung EN/ZH cho các hộp xác nhận tạo/thu hồi link, hủy gói, bỏ tham chiếu/hồ sơ và xác nhận hoàn thành bộ môn |
| Sản phẩm phát hành và trang public | Đã dịch giao diện chính | Trang public có bộ chọn VI/EN/中文; dữ liệu hồ sơ và tên dự án được giữ nguyên |
| MPP/WBS và cấu trúc Project | Đã dịch giao diện chính; tiếp tục hoàn thiện nhãn và xác nhận | Đã nối EN/ZH cho lỗi tạo/nhập MPP XML, ngày tháng, thời lượng, quyền CNDA, WBS cha, predecessor, cập nhật tiến độ thực tế, liên kết gói phát hành, nhãn loại quan hệ, hộp xác nhận xóa/gỡ đầu việc, báo cáo cảnh báo tiến độ, so sánh phiên bản và phần tóm tắt MPP |
| Danh bạ TVTK / Project Directory | Đã dịch giao diện chính; bổ sung thông báo thao tác và hoàn thiện nhãn còn sót | Biểu mẫu, bảng, liên hệ, cấu hình nhận thông báo, tạo/liên kết TVTK, Company Profile, cập nhật điện thoại, ngừng sử dụng cán bộ/Ban/Phòng và lỗi lưu; dữ liệu tên/mã TVTK và Project giữ nguyên |
| Tài khoản và phân quyền | Đã dịch giao diện chính; bổ sung thông báo thao tác | Đã nối EN/ZH cho tạo tài khoản, cập nhật phân công, vô hiệu hóa/xóa tài khoản, ngừng phân công và lỗi lưu; giữ nguyên tên/email người dùng |
| Đề xuất cấu trúc OneDrive | Đã dịch giao diện chính; bổ sung thông báo và nội dung notification | Đã nối EN/ZH cho gửi đề xuất, duyệt/từ chối, chờ System Admin thực hiện, thông báo lý do và kết quả tạo/cập nhật thư mục; không thay đổi dữ liệu cấu trúc |
| API bộ chọn OneDrive | Đã dịch thông báo người dùng | Lỗi phiên, mã thư mục/tệp, định dạng và giới hạn dung lượng |
| Cấu hình SMTP | Đã dịch giao diện chính | Hướng dẫn App Password, tài khoản gửi/nhận, lựa chọn CN thử nghiệm và thông báo |
| Email public gửi Ban/đơn vị ngoài | Đã dịch theo ngôn ngữ người phát hành; chưa có tùy chọn riêng theo người nhận | Email phát hành link public dùng EN/ZH theo ngôn ngữ giao diện của người phát hành; dữ liệu động và URL giữ nguyên. Project Directory chưa lưu ngôn ngữ riêng cho từng đầu mối nhận. |
| Trang cài đặt ban đầu | Đã dịch giao diện chính | Có chọn VI/EN/中文; giữ nguyên khóa cài đặt và logic bảo mật |
| Màn hình quản trị legacy trong index.php | Đã dịch giao diện chính; bổ sung thông báo thao tác | Đã dịch thông báo đăng nhập, cấu hình bảo mật OneDrive, dung lượng, tải tệp, rà soát ARCHIVE, lưu trữ/khôi phục/xóa Project và tạo hồ sơ OneDrive; giữ nguyên tên thư mục OneDrive thực tế và mã dữ liệu |
| Kiểm thử trực quan VI/EN/ZH | Chưa hoàn tất | Cần kiểm tra trên desktop và Android WebView; người dùng sẽ góp ý các lỗi dịch thực tế |

## Cập nhật lượt rà soát 17/12/2026
- `consultant_catalog.php`: hoàn thiện nhãn Website/Project, trạng thái hoạt động/liên kết và placeholder; bổ sung EN/ZH đồng thời.
- `schedule.php`: bổ sung bản dịch cho hướng dẫn nhập XML Microsoft Project, nhãn trước/sau khi điều chỉnh và hạn công việc; bổ sung EN/ZH đồng thời.
- `upload_compose.php`: hoàn thiện các chuỗi JavaScript còn sót ở danh sách nháp, trạng thái Shop Drawing và khôi phục PDF nguồn; bản mẫu quy tắc tên file được hiển thị theo ngôn ngữ, không thay đổi quy tắc lưu trữ thực tế.
- `notification_center.php`: bổ sung từ vựng EN/ZH cho nhãn thông báo, bộ lọc, trạng thái đã đọc, nội dung trống và các dòng tóm tắt/chi tiết thông báo động.
- `release_packages.php`: email gửi link phát hành cho Ban/đơn vị nhận đã chuyển các câu cố định sang bộ dịch EN/ZH theo ngôn ngữ giao diện của người phát hành; giữ nguyên mã gói, dự án, tên gói, mục đích và URL động.

- `project_directory.php`: bổ sung bản dịch cho nhật ký thao tác tạo/cập nhật/ngừng sử dụng đầu mối và Ban/Phòng; thông báo tiếp nhận gói phối hợp trong `released_products.php` cũng được nối EN/ZH.

- `compose_draft_lib.php`: nối 101 thông báo lỗi/kiểm tra nghiệp vụ của luồng tải PDF, lưu nháp, file editable, đồng bộ OneDrive và gửi duyệt vào bộ dịch EN/ZH.
- `document_library.php`: hoàn thiện bản dịch trang lịch sử hồ sơ, trạng thái, lỗi thu hồi và thông báo sau thao tác.
- `forgot_password.php`: dịch thông báo đặt lại mật khẩu và nội dung email reset theo ngôn ngữ giao diện.

- Hoàn thiện thêm email đặt lại mật khẩu bằng ngôn ngữ giao diện; phần lịch sử hồ sơ cũng dịch nội dung thông báo gửi CNDA khi chuyên viên thu hồi hồ sơ.

- `reset_password.php` và `set_language.php`: dịch lỗi/hoàn tất thao tác đặt lại mật khẩu và lưu lựa chọn ngôn ngữ.
- `resubmit_rejected.php`: dịch tiêu đề, nội dung thông báo và nhật ký nộp lại; `index.php` bổ sung bản dịch cho lựa chọn bộ môn động.

- `onedrive_callback.php`: hoàn thiện màn hình callback OAuth Microsoft bằng ngôn ngữ hiện tại, gồm lỗi xác thực và kết quả kết nối.
- Bổ sung EN/ZH cho các thông báo còn thiếu được phát hiện khi audit lại trang lịch sử, Project Directory, reset mật khẩu, màn hình quản trị và trang sản phẩm phát hành.

## Rà soát bổ sung ngày 17/12/2026
- Bổ sung nhật ký thao tác Project Directory và thông báo tiếp nhận gói phối hợp.
- Hoàn thiện dịch vụ lưu nháp/tải PDF theo từng phần: 101 thông báo lỗi/kiểm tra của `compose_draft_lib.php` đã nối bộ dịch EN/ZH; không thay đổi quy tắc upload, OneDrive hay lưu trữ.
- Hoàn thiện `document_library.php`, email đặt lại mật khẩu, màn hình đặt lại mật khẩu, lưu ngôn ngữ và nội dung email/thông báo nộp lại bản vẽ.
- Dịch callback OAuth OneDrive và 25 lỗi dịch vụ OneDrive; bổ sung khóa EN/ZH còn thiếu tại danh bạ TVTK, profile, trang nộp lại, trung tâm thông báo và dashboard.
- Dashboard đã dịch các nhãn công việc cập nhật gói, thẻ GĐB và mục đích phối hợp; các nhãn tác vụ động được chuyển qua bộ dịch trước khi hiển thị.
- Bộ máy `qltk_t()` hỗ trợ dịch tiền tố cố định và giữ nguyên phần dữ liệu động (mã/tên dự án, gói, hồ sơ); email đặt lại mật khẩu dùng ngôn ngữ đã lưu của người nhận.
- Audit các khóa `qltk_t()` theo cặp EN/ZH cho các trang nghiệp vụ chính; không còn khóa thiếu trong các trang đã rà soát ở lượt này.

- Rà soát thêm trang `Gói phát hành`: dịch mục đích phát hành, thông báo thao tác và chi tiết lịch sử; dịch tiêu đề/nội dung thông báo động theo tiền tố để giữ nguyên mã gói và dữ liệu nghiệp vụ.
- Hoàn thiện các nhãn cấu trúc WBS như loại nhánh, trạng thái ánh xạ, phân loại bộ môn và các nhãn trợ năng trên thanh điều hướng.

## Kiểm tra kỹ thuật
- PHP lint đã thành công ở commit `c59f8c7c548fcd894dcca1d340f5badbf11801bd`; các workflow kiểm tra PHP cho các commit cập nhật mới nhất đều báo success.
- Kiểm tra JavaScript nhúng của `upload_compose.php` đã thành công trong CI.
- Các chuỗi JavaScript hàng loạt trong `document_review.php` đã được nối bộ dịch và rà soát thủ công; chưa có test tự động riêng.
- Audit từ điển cho dashboard, duyệt hồ sơ, quản trị tài khoản, cài đặt, đề xuất cấu trúc OneDrive, API OneDrive, CURRENT, MPP, phát hành gói, profile, nộp lại hồ sơ, danh bạ TVTK, Project Directory và legacy admin không còn khóa `qltk_t()` thiếu bản EN/ZH trong các trang đã kiểm tra; các chuỗi UI hiển thị trực tiếp tại nhóm trang này cũng đã được rà soát.

## Việc còn lại
1. Tiếp tục kiểm thử giao diện EN/ZH trên desktop và Android WebView; các thuật ngữ đặc thù hoặc bản dịch chưa tự nhiên sẽ được chỉnh theo phản hồi thực tế.
2. Kiểm tra chất lượng thuật ngữ EN/ZH trong ngữ cảnh thực tế; EN là ngôn ngữ kiểm thử chức năng chính, ZH được người dùng đối chiếu bằng Google Dịch và góp ý.
3. Kiểm thử trực quan với các vai trò Chuyên viên, Chủ nhiệm dự án và Giám đốc Ban.
4. Đóng gói PHP và SQL/migration thành một bộ cập nhật duy nhất có đủ cả EN và ZH.

## Phụ thuộc triển khai
Nhánh `feat/qltk-multilingual-ui` được tạo từ `feat/bulk-review-and-recall-v1` để kế thừa nền mã hiện tại. PR #25 vẫn là Draft và chưa merge; chưa có triển khai FTP/SQL trên hosting. Không tự ý merge hoặc triển khai khi chưa có xác nhận của người dùng.


## Rà soát mở rộng ngày 17/12/2026 (lượt tiếp theo)
- Kiểm tra lại 14 trang nghiệp vụ: `project_workspace.php`, `project_directory.php`, `document_review.php`, `released_products.php`, `specialist_current_drawings.php`, `onedrive_structure_requests.php`, `profile.php`, `dashboard.php`, `user_management.php`, `smtp_test.php`, `public_release.php`, `document_library.php`, `resubmit_rejected.php` và `index.php`.
- Đối chiếu các lời gọi `qltk_t()` với cả hai bộ từ điển EN/ZH: không phát hiện khóa thiếu trong các trang trên.
- Rà soát thêm `coordination.php`, `consultant_catalog.php`, `onedrive_lib.php`, `project_notifications_lib.php`, `smtp_mailer_lib.php`, `setup.php`, `forgot_password.php` và `reset_password.php`: không phát hiện khóa dịch thiếu hoặc nhãn UI tiếng Việt trực tiếp theo mẫu quét.
- Một chuỗi mô tả thư mục mẫu trong trang quản trị legacy được giữ nguyên có chủ đích vì là tên/cấu trúc dữ liệu hướng dẫn, không phải nhãn giao diện cần dịch.
- Hai workflow PHP syntax check trên commit `69dda9a8915fb81a8a3dde64af381767ecc5ee63` đều hoàn tất với kết quả `success`.
- PR #25 vẫn open, Draft; chưa merge và chưa triển khai FTP/SQL.
