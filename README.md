> **Trạng thái mã nguồn hiện tại (12/2026):** README ban đầu bên dưới mô tả MVP và được giữ lại làm lịch sử phát triển; các hướng dẫn 4 MB, quy trình upload cũ và mô tả phân quyền MVP không còn là hướng dẫn vận hành hiện hành.
>
> - Tiếp nhận hồ sơ mới thực hiện tại **Tiếp nhận & quản lý hồ sơ** (`upload_compose.php`): chọn Project, khu vực/công trình, bộ môn, giai đoạn và TVTK; PDF có thể tách trang, lưu nháp, đính kèm file nguồn editable và gửi theo từng trang.
> - PDF trang được giới hạn 50 MB; PDF nguồn tối đa 150 MB. Tải tệp lớn dùng OneDrive Upload Session/chunking, nhưng vẫn chịu giới hạn PHP và thời gian xử lý do hosting cấu hình.
> - **Lịch sử hồ sơ** (`document_library.php`) chỉ để tra cứu lịch sử và thu hồi bản trình còn ở trạng thái chờ Chủ nhiệm. Đường upload cũ tại trang này đã bị ngừng; giới hạn 4 MB không còn áp dụng cho luồng tiếp nhận chính.
> - Hồ sơ bị trả được nộp lại tại `resubmit_rejected.php`; hồ sơ đã duyệt hoặc đang chờ duyệt không được ghi đè.
> - Danh bạ TVTK là dữ liệu dùng chung toàn hệ thống tại `consultant_catalog.php`; hồ sơ không còn được tạo mới như một danh mục riêng biệt cho từng Project.
> - Migration v25 tạo `consultant_companies`, liên kết `project_consultants` với hồ sơ công ty dùng chung và lưu lịch sử Company Profile tại `consultant_company_profiles`.
- Migration v26 bổ sung `document_files.submission_request_key` với unique index để chống tạo phiên bản trùng khi cùng một yêu cầu upload bị gửi lại. Cần chạy migration v26 trước khi thay `upload_compose.php` và `compose_draft_lib.php`.
> - OneDrive dùng nhánh riêng `QLTK_test/00_TVTK/<Mã - Tên TVTK>/01. COMPANY PROFILE`, ngang cấp `01_DU_AN`; upload Company Profile hiện nhận PDF tối đa 100 MB và tạo phiên bản mới thay vì ghi đè.
> - Admin tạo hồ sơ TVTK và upload/cập nhật Company Profile; Chủ nhiệm liên kết TVTK dùng chung vào Project được phân công; các vai trò đã đăng nhập có thể tra cứu danh bạ.
> - Các bản ghi TVTK cũ trong từng Project được bảo toàn và chuyển thành hồ sơ TVTK ban đầu riêng biệt trong migration v25. Việc hợp nhất các bản ghi trùng cùng pháp nhân có thể thực hiện sau, không tự suy đoán theo tên.
>
> - Menu dùng nhóm thống nhất: **Tổng quan → Dự án → Hồ sơ thiết kế → Cá nhân → Quản trị**. Quyền truy cập thực tế vẫn phải được kiểm tra tại từng trang/endpoint.
> - Notification Center đã có migration v24; cấu hình thông báo theo thành viên nằm trong Project Directory. Email SMTP Gmail đã được kiểm tra riêng, nhưng cần phân biệt cấu hình SMTP với việc tích hợp toàn bộ sự kiện nghiệp vụ vào email.
>
> Khi triển khai, cập nhật các PHP liên quan cùng một commit/release branch. Không cần migration database cho đợt dọn menu và ngừng đường upload cũ này.
>
> ---
>

# QLTK thử nghiệm — gói cài đặt

Bản MVP PHP 7.4 + MySQL cho một dự án thử nghiệm. Giao diện co giãn cho PC và Android. Ứng dụng lưu thông tin quản lý trong MySQL; hồ sơ/bản vẽ vẫn nằm trên OneDrive và được tham chiếu bằng liên kết.

## Có trong bản này

- Đăng nhập quản trị ban đầu, mật khẩu được băm; biểu mẫu có CSRF token.
- Danh mục dự án.
- Danh mục hồ sơ theo giai đoạn/bộ môn, ghi nhận từng lần nộp và phiên bản.
- Nhập tiến độ Microsoft Project (XML), lưu WBS và quan hệ predecessor; liên kết từng đầu việc với hồ sơ QLTK.
- Tạo cây thư mục OneDrive theo dự án → giai đoạn → bộ môn; tách hồ sơ thiết kế, trình duyệt và phát hành.
- Kết quả rà soát theo bộ môn/tiêu chí: Đạt, Đạt có điều kiện, Chưa đạt.
- Theo dõi hồ sơ trình Chủ tịch, kết quả phê duyệt và bộ phát hành/đơn vị nhận.
- Thông tin gói mời thầu TVTK, TOR, tiến độ, giai đoạn và tỷ lệ phí.
- Ghi điểm từng tiêu chí chấm thầu kỹ thuật.
- Theo dõi đề nghị tạm ứng/thanh toán theo giai đoạn, mốc hợp đồng, trạng thái sản phẩm và tỷ lệ/số tiền.

## Cài trên DirectAdmin

1. Tạo subdomain `pm.ezc.vn`, gán thư mục riêng và chọn PHP 7.4 cho subdomain (theo giới hạn hosting hiện tại).
2. Tạo database MySQL và user riêng cho ứng dụng; cấp quyền database cho user đó. Ghi lại host, tên database, username và mật khẩu để tự nhập vào cấu hình.
3. Bật HTTPS/SSL cho `pm.ezc.vn` trước khi nhập dữ liệu hoặc đăng nhập.
4. Tải toàn bộ nội dung thư mục này lên document root của subdomain. Không tải lên thư mục của website chính. Bảo đảm file ẩn `.htaccess` cũng được tải lên; file này tắt liệt kê thư mục và chặn truy cập web trực tiếp vào file cấu hình mẫu, cấu hình thật, schema và dấu cài đặt trên Apache 2.4.
5. Sao chép `config.example.php` thành `config.php`; điền thông tin MySQL. Đổi `setup_key` thành một chuỗi ngẫu nhiên dài ít nhất 32 ký tự. Không tải `config.php` lên GitHub và không gửi file cấu hình hoặc khóa này cho người khác.
6. Mở `https://pm.ezc.vn/setup.php`, điền mã cài đặt, tên, email và mật khẩu quản trị (tối thiểu 12 ký tự).
7. Sau khi trang báo cài đặt xong, xóa `setup.php` khỏi hosting bằng File Manager. Giữ `installed.lock` để ngăn cài đặt lại.
8. Đăng nhập tại `https://pm.ezc.vn/` và tạo một dự án thử nghiệm.

Nếu PHP không thể đọc `schema.sql`, hoặc hosting không cho chạy câu lệnh tạo bảng, có thể nhập `schema.sql` từ mục phpMyAdmin rồi chạy lại bước setup.

## Nâng cấp database từ bản hiện tại

Sau khi cập nhật mã nguồn, chạy `migration_v5_project_schedule_onedrive.sql` một lần trong phpMyAdmin trên database QLTK. Migration bổ sung liên kết thư mục OneDrive cho dự án/hồ sơ và các bảng lưu lịch sử nhập tiến độ Project, đầu việc và quan hệ predecessor. Không chạy lại migration nếu các cột/bảng đã tồn tại.

## Cấu trúc Project theo MPP/WBS và gói thầu thi công

Sau khi cập nhật mã nguồn tương ứng, chạy lần lượt các migration còn thiếu theo thứ tự phiên bản:

- `migration_v33_mpp_wbs_project_structure.sql`: bổ sung liên kết WBS cha–con, quan hệ bộ môn–giai đoạn và phạm vi TVTK theo khu vực/công trình/giai đoạn/bộ môn.
- `migration_v34_construction_packages_contractors.sql`: bổ sung danh mục nhà thầu, gói thầu thi công và bộ môn trong từng gói Shop Drawing.
- `migration_v35_shop_drawing_compose.sql`: cho phép Compose Draft lưu phạm vi Shop Drawing theo gói thầu/nhà thầu, không bắt buộc giai đoạn thiết kế và TVTK.

Chạy theo thứ tự v33 → v34 → v35 nếu database chưa có các migration tương ứng. Chỉ chạy mỗi migration một lần trên đúng database QLTK sau khi sao lưu. Không chạy lại nếu các bảng/cột đã tồn tại. Với dữ liệu MPP cũ, cần rà soát và lưu lại các nhánh WBS bộ môn để hệ thống ghi nhận quan hệ cha–con chính xác; không tự suy đoán các liên kết lịch sử. Shop Drawing được quản lý như phạm vi thi công theo gói thầu/nhà thầu, không tạo thành một giai đoạn thiết kế.

## Tiến độ Project và OneDrive

- Mở mục **Tiến độ Project** để nhập file XML được xuất từ Microsoft Project. File `.mpp` cần được mở bằng Microsoft Project và xuất thành XML trước khi nhập.
- Mỗi lần nhập được lưu thành một phiên bản nguồn riêng; WBS, ngày kế hoạch và quan hệ FS/SS/FF/SF được giữ theo dữ liệu XML. Có thể liên kết từng đầu việc chi tiết với hồ sơ trong danh mục QLTK.
- Trong **OneDrive**, sau khi kết nối tài khoản, chọn **Tạo / cập nhật thư mục** cho từng dự án. Cây thư mục mẫu nằm dưới `QLTK_test/01_DU_AN/` và chia thành hồ sơ thiết kế theo giai đoạn/bộ môn, hồ sơ trình duyệt, bộ phát hành, tài liệu tham chiếu và hồ sơ khác.
- Khi thêm hồ sơ mới trong QLTK, nếu OneDrive đã kết nối, ứng dụng tự tạo thư mục riêng theo mã/tên hồ sơ bên dưới nhánh dự án → giai đoạn → bộ môn và lưu liên kết thư mục vào danh mục hồ sơ.
- Tên thư mục có số thứ tự, mã phân loại và nhãn dễ hiểu để dễ đọc khi duyệt trực tiếp trong OneDrive. Chức năng hiện tạo cấu trúc thư mục; chưa tự tải hoặc di chuyển file hồ sơ hiện có.

## Dùng thử an toàn

- Bắt đầu với một dự án, một gói TVTK và một số hồ sơ đại diện; sao chép biểu mẫu thật nhưng thay thông tin nhạy cảm nếu cần.
- Không tải bản vẽ lên hosting. Tạo thư mục/bộ hồ sơ trên OneDrive và dán liên kết vào trường tương ứng. Chia sẻ OneDrive theo phạm vi cần thiết; ứng dụng không tự cấp quyền OneDrive.
- Bản này không gửi email, không đăng nhập Microsoft, không đồng bộ OneDrive, không xử lý tệp đính kèm và chưa có phân quyền theo phòng ban. Chỉ tài khoản có role admin được phép ghi dữ liệu; tài khoản member (nếu được tạo trực tiếp trong database) chỉ xem. Chưa có giao diện quản lý tài khoản, vì vậy trước mắt chỉ dùng tài khoản quản trị cho thử nghiệm cá nhân.
- Bộ phát hành hiện ghi nhận đường dẫn và người nhận; chưa tự chụp/khóa danh sách phiên bản thành manifest. Trước khi phát hành chính thức, cần bổ sung bước chốt thành phần và kiểm tra phê duyệt.
- PHP 7.4 đã hết vòng đời hỗ trợ bảo mật. Do hosting hiện chỉ hỗ trợ tối đa PHP 7.4, chỉ dùng môi trường thử nghiệm có giới hạn; trước khi đưa hồ sơ thật hoặc cho nhiều người dùng, cần nâng hosting lên phiên bản PHP còn được hỗ trợ và bổ sung tài khoản/role, nhật ký thao tác, sao lưu, kiểm soát liên kết và quy trình chốt phiên bản.

## Cấu trúc tệp

- `index.php`: ứng dụng.
- `setup.php`: cài một lần; xóa sau khi cài.
- `schema.sql`: cấu trúc database.
- `config.example.php`: mẫu cấu hình; sao chép thành `config.php`.
- `.htaccess`: tắt liệt kê thư mục và chặn truy cập trực tiếp vào cấu hình/schema trên Apache.


## Kho hồ sơ và tải phiên bản (migration v6)

- Sau khi cập nhật mã nguồn, chạy `migration_v6_document_files.sql` một lần trong phpMyAdmin trên database QLTK. Migration tạo bảng lịch sử tệp theo từng hồ sơ; không chạy lặp nếu bảng đã tồn tại.
- Mở mục **Kho hồ sơ** để chọn hồ sơ, nhập mã phiên bản và tải tệp lên OneDrive. Mỗi lần tải tạo một tệp mới trong thư mục riêng của hồ sơ; không ghi đè phiên bản đã tải trước.
- Lịch sử lưu phiên bản, tên tệp, dung lượng, thời điểm, người tải và liên kết mở tệp trên OneDrive.
- Bản MVP hiện giới hạn tệp tối đa 4 MB và chỉ cho phép một số định dạng hồ sơ phổ biến. Tải tệp lớn theo phiên (upload session/chunked upload) sẽ được bổ sung ở bước sau; không dùng giới hạn này cho triển khai hồ sơ dung lượng lớn.


## QLTK foundation update (migration v7)

Run `migration_v7_project_workflow_foundation.sql` once after v6, after taking a database backup.

- MPP remains the source for WBS and dependencies. Each imported WBS row now gets an explicit mapping record. Open **Cấu trúc WBS** to confirm whether a branch represents an area, building, design stage or discipline. Unclassified rows remain untouched; QLTK does not infer their meaning automatically.
- Confirmed stages are used when creating OneDrive folders. The folder hierarchy is project → area → building (when configured) → design stage → discipline → document folder.
- The document catalog now stores optional normalized links to area, building, stage and discipline. New document records can select the structure derived from MPP.
- One MPP task can link to multiple QLTK documents through the new junction table.
- Admin can open **Tài khoản & phân quyền** to create specialist, project-lead (one assigned project) and global Director accounts. Existing Admin accounts remain system administrators and are not converted into Directors.
- A specialist can upload only to projects/disciplines assigned to them. Uploads go to the document's `PENDING_REVIEW` folder and enter the project-lead review queue. Project-lead approval forwards to the global Director; rejection leaves the official version unchanged. Final Director approval moves the new file to the official document folder and the previous current file to `ARCHIVE`.
- Email notifications use PHP's `mail()` transport and are recorded in `email_notifications`. A `sent` log means the hosting mail transport accepted the message; it does not prove delivery to the recipient inbox. The hosting mail service must be tested before relying on notifications.

New pages: `user_management.php`, `project_structure.php`, and `document_review.php`. Keep all deployment files on the same release branch/commit and run the migration before deploying the updated PHP files.


## Liên kết file nguồn editable theo phiên bản (migration v11)

- Sau migration v10, sao lưu database rồi chạy `migration_v11_editable_files.sql` đúng một lần. Migration tạo bảng liên kết nhiều file nguồn editable với từng phiên bản PDF; không chạy lại nếu bảng đã tồn tại.
- Trong **Tiếp nhận bản vẽ**, mỗi trang PDF có ô tùy chọn để đính kèm một hoặc nhiều file nguồn (DWG, DXF, RVT, RFA, IFC, SKP, XLSX, DOCX, ZIP...). File được tải lên OneDrive ở nhánh **BY TVTK** và gắn với đúng phiên bản PDF; QLTK lưu tên, dung lượng, loại file, mã OneDrive và liên kết.
- Chủ nhiệm/GĐB có thể mở file editable ngay trong màn hình duyệt và xem liên kết trong lịch sử phiên bản. Khi GĐB duyệt cấp cuối, PDF và các file editable của phiên bản mới được chuyển vào **CURRENT**; file nguồn của các phiên bản cũ được chuyển vào **ARCHIVE** cùng phiên bản PDF tương ứng.
- File editable không thay thế PDF đã duyệt và không tự động cấp quyền chia sẻ OneDrive cho đơn vị bên ngoài. Đợt phát hành phối hợp sẽ sử dụng các liên kết phiên bản đã lưu làm thành phần hồ sơ.


## Compose Draft — lưu nháp và tiếp tục soạn (migration v12)

- Sao lưu database, sau đó chạy \`migration_v12_compose_drafts.sql\` đúng một lần sau migration v11. Không chạy lại nếu bốn bảng \`compose_drafts\`, \`compose_draft_sources\`, \`compose_draft_pages\`, \`compose_draft_editables\` đã tồn tại.
- Trong **Tiếp nhận bản vẽ**, Chuyên viên có thể chọn PDF, tách trang, nhập tên/mô tả, đính kèm DWG/RVT/IFC và bấm **Lưu bản nháp**.
- QLTK lưu metadata và từng tệp độc lập lên OneDrive dưới nhánh dự án → giai đoạn → bộ môn → \`0. BẢN NHÁP\` → thư mục Draft riêng. PDF nguồn gốc được lưu một lần cho mỗi nhóm PDF; PDF từng trang và các file editable được liên kết riêng với từng trang.
- Danh sách bản nháp của người tạo được hiển thị để mở lại. Khi mở lại, người dùng có thể sửa tên/mô tả, bổ sung file editable, lưu tiếp hoặc gửi từng bản vẽ vào quy trình duyệt.
- Khi gửi một trang từ Draft, QLTK chuyển PDF sang \`PENDING_REVIEW\`, PDF nguồn và editable sang \`BY TVTK\`, tạo phiên bản hồ sơ và đưa vào luồng Chuyên viên → Chủ nhiệm → GĐB như trước. Draft chỉ chuyển sang trạng thái đã gửi khi tất cả trang được gửi thành công.
- Tệp đã lưu trong Draft không được tính là hồ sơ đã nộp, không xuất hiện trong hàng đợi duyệt và không tác động đến \`CURRENT\`.
- PDF nguồn, từng PDF trang và từng file editable được gửi bằng các request riêng, không gộp cả bộ 1–2 GB vào một request. OneDrive helper dùng upload session theo các khối 5 MiB cho tệp lớn. Các tệp đã hoàn tất được giữ nguyên; khi một tệp lỗi, chỉ cần thử lại tệp đó. Tuy vậy, phiên bản này chưa lưu checkpoint offset của từng chunk giữa các request: nếu chính một tệp bị ngắt giữa chừng thì phải gửi lại riêng tệp đó từ đầu. Dung lượng từng request vẫn chịu giới hạn \`upload_max_filesize\`, \`post_max_size\`, thời gian chạy và bộ nhớ do hosting cấu hình.
- Migration v12 là migration bổ sung; không chạy lại v9, v10 hoặc v11. Giữ nguyên các bảng và dữ liệu hồ sơ hiện có.


## Nền dữ liệu gói phát hành thiết kế (migration v14)

- Sao lưu database, sau đó chạy `migration_v14_design_release_packages.sql` đúng một lần sau migration v13.
- Migration tạo các bảng nền tảng cho gói phát hành, thành phần hồ sơ phát hành, phiên bản hồ sơ bộ môn liên quan, đơn vị/bộ môn nhận và nhật ký sự kiện.
- Mỗi thành phần gói lưu snapshot mã hồ sơ, tên, giai đoạn, bộ môn, phiên bản và liên kết OneDrive tại thời điểm lập gói. Quan hệ tham chiếu cũng lưu phiên bản cụ thể, không tự đổi khi hồ sơ gốc có phiên bản mới.
- Gói có thông tin mục đích phát hành, bộ môn phát hành chính, giai đoạn thiết kế, phạm vi, cơ sở thiết kế và trạng thái triển khai thực tế (chưa phát hành, đấu thầu, ký hợp đồng, thi công, hoàn thành...).
- Đây mới là migration nền dữ liệu; chưa có giao diện lập/duyệt/phát hành gói và chưa thay đổi quy tắc thu hồi GĐB. Chỉ triển khai migration cùng hướng dẫn ở bước tiếp theo khi giao diện và xử lý nghiệp vụ đã sẵn sàng.


## Gói phát hành (bản thử nghiệm đầu tiên)

- Trang: `release_packages.php`, gắn với Project và các trường WBS khu vực/công trình/giai đoạn.
- Chủ nhiệm tạo gói, chọn bộ môn phát hành chính, mục đích, phạm vi, giai đoạn thiết kế và trạng thái triển khai.
- Chuyên viên thuộc bộ môn phát hành chính bổ sung các phiên bản CURRENT đã được GĐB duyệt; có thể chọn nhiều hồ sơ bộ môn khác làm phiên bản tham chiếu.
- CN duyệt gói phối hợp nội bộ là cấp cuối; các mục đích phát hành ra ngoài chuyển tiếp GĐB duyệt.
- Sau khi được duyệt, CN xác nhận đã phát hành; gói chuyển trạng thái released và các thành phần không còn cho chỉnh sửa.
- Bản thử nghiệm hiện chưa gửi thông báo, chưa xuất PDF/index phát hành và chưa khóa thao tác thu hồi hồ sơ GĐB. Các phần này sẽ được nối tiếp sau kiểm thử nghiệp vụ.

- Chủ nhiệm có thể cập nhật trạng thái triển khai thực tế và ghi chú sau phát hành (đấu thầu, ký hợp đồng, thi công, hoàn thành); các thay đổi được ghi vào nhật ký gói.


## Migration v37 — multi-discipline release packages

Run `migration_v37_release_package_multidiscipline.sql` once after migration v36. Back up the database first. Existing release packages are backfilled with their current issuing discipline. The CNDA release-package form can then include multiple disciplines; TVTK is read from each selected drawing, and the design stage is derived from the selected WBS stage.

## Project Directory recipients for external release packages (v38)

- External recipients are selected from the current Project's active external units in `project_directory_units`; free-text organization entry is no longer used.
- Each selected unit expands to its active external contacts in `project_directory_members` with a valid email address. The release recipient rows retain the directory unit/member IDs and contact snapshots.
- Contact snapshots are refreshed from active directory records at final GĐB approval. Contacts or units deactivated before release are retained in history but are not emailed.
- When an external package is finally approved by GĐB, QLTK sends one email per distinct snapshot email address if SMTP is enabled in the private SMTP configuration. Per-recipient delivery status/error is retained on the package. A public-view link is included only if one already exists; otherwise the email is a release notice and asks the recipient to contact Ban QLTK for access.
- Deployment: back up the database; confirm migrations v22 and v37 have run; run `migration_v38_release_directory_recipients.sql` once; then upload the updated `release_packages.php`. No migration needs to be rerun when only the PHP file is replaced.


## Hướng dẫn nghiệp vụ gói phát hành và cập nhật

Quy trình đề xuất cập nhật gói phát hành, phê duyệt CNDA/GĐB, xác nhận phạm vi theo bộ môn, thời gian dự kiến và bảo toàn snapshot/link public được mô tả trong [HDSD_QLTK.md](HDSD_QLTK.md). Luồng này sử dụng migration v45 và v46; sao lưu database và chạy các migration còn thiếu đúng thứ tự trước khi triển khai PHP tương ứng.
