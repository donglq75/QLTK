# Hướng dẫn nghiệp vụ QLTK – Gói phát hành và cập nhật

## 1. Mục đích

QLTK quản lý vòng đời hồ sơ thiết kế và các gói phát hành. Khi phát sinh thay đổi sau khi một gói đã phát hành, hệ thống tạo một gói cập nhật mới có liên kết với gói nguồn. Gói nguồn, danh mục hồ sơ tại thời điểm phát hành và link public cũ được giữ nguyên làm căn cứ tra cứu.

## 2. Đề xuất cập nhật gói đã phát hành

### 2.1. Chuyên viên đề xuất
1. Chuyên viên mở Bản vẽ CURRENT và rà soát các bản vẽ thuộc bộ môn được phân công.
2. Khi phiên bản CURRENT mới nhất đã được duyệt, chuyên viên đánh giá ảnh hưởng đối với gói phát hành có chứa bản vẽ đó.
3. Chọn Cần cập nhật hoặc Không cần cập nhật và ghi lý do/phạm vi nếu cần.
4. Lựa chọn Cần cập nhật tạo đề xuất trên gói nguồn; đề xuất phải được cấp có thẩm quyền phê duyệt trước khi QLTK khởi tạo gói cập nhật.

### 2.2. Cấp phê duyệt đề xuất
- Gói phối hợp nội bộ (coordination_internal): CNDA phê duyệt hoặc từ chối đề xuất.
- Gói phát hành bên ngoài: CNDA phê duyệt bước đầu; nếu đồng ý, đề xuất chuyển GĐB phê duyệt cấp cuối.
- Chỉ sau khi đề xuất được phê duyệt đầy đủ, QLTK mới tự động tạo gói cập nhật từ gói nguồn.
- Đây là phê duyệt chủ trương cập nhật, khác với phê duyệt cuối cùng để phát hành gói cập nhật mới.

### 2.3. Tạo gói cập nhật và xác nhận phạm vi bộ môn
1. QLTK sao chép cấu trúc và snapshot gói nguồn sang gói cập nhật mới, liên kết hai gói trong lịch sử.
2. Những bản vẽ đã được đề xuất và phê duyệt cập nhật được thay bằng phiên bản CURRENT mới nhất đã duyệt.
3. Các bộ môn còn lại nhận thông báo và phải tự xác nhận:
   - Không cần cập nhật: ghi nhận người xác nhận và thời điểm; phần bộ môn được đánh dấu hoàn thành.
   - Cần cập nhật: bắt buộc nhập số ngày dự kiến hoàn thành (1–365 ngày); có thể ghi chú phạm vi. Số ngày là kế hoạch của bộ môn, không phải ngày phát hành chính thức.
4. Im lặng hoặc chưa phản hồi không được hiểu là Không cần cập nhật. QLTK không tự đóng xác nhận theo thời hạn; CNDA theo dõi và đôn đốc.

### 2.4. Chọn và cập nhật bản vẽ
- Sau khi chọn Cần cập nhật, chuyên viên có thể chọn ngay một hoặc nhiều bản vẽ trong gói nguồn để cập nhật, hoặc để trống và quay lại chọn sau.
- Danh sách lựa chọn chỉ gồm các bản vẽ thuộc đúng bộ môn và có trong snapshot gói nguồn. Bản vẽ CURRENT ngoài gói nguồn không được tự động thêm vào.
- Chuyên viên bổ sung bản vẽ vào gói cập nhật, tải/nộp phiên bản PDF mới và ghi chú thay đổi theo quy trình hồ sơ thông thường.
- Chỉ được hoàn thành phần bộ môn khi các bản vẽ cần cập nhật đã được thay bằng phiên bản CURRENT mới nhất và đã qua duyệt; đồng thời phải có ít nhất một bản vẽ thực sự được thay thế/bổ sung nếu bộ môn đã chọn Cần cập nhật.

## 3. Điều kiện trình duyệt và phát hành gói cập nhật
- Mọi bộ môn trong gói nguồn phải có phản hồi rõ ràng.
- Bộ môn chọn Không cần cập nhật được ghi nhận hoàn thành cùng người và thời điểm xác nhận.
- Bộ môn chọn Cần cập nhật chỉ được hoàn thành sau khi toàn bộ bản vẽ thuộc phạm vi cập nhật đã được duyệt và đưa vào gói.
- Khi tất cả bộ môn hoàn thành, gói chuyển CNDA kiểm tra và phê duyệt.
- Với gói phát hành bên ngoài, sau CNDA còn có bước GĐB phê duyệt cấp cuối.
- Không phát hành khi còn bộ môn chưa xác nhận hoặc còn bản vẽ cập nhật chưa được duyệt.

## 4. Snapshot và link phát hành
- Gói cập nhật là một gói mới, có mã và phiên bản riêng, liên kết với gói nguồn.
- Snapshot của gói nguồn không bị ghi đè khi hồ sơ CURRENT thay đổi.
- Link public cũ vẫn trỏ tới đúng snapshot đã phát hành trước đó; việc tạo, gửi hoặc thu hồi link của gói mới được quản lý độc lập.
- Lịch sử sự kiện ghi nhận đề xuất, phê duyệt, xác nhận phạm vi và các bước xử lý gói.

## 5. Migration cho luồng cập nhật bộ môn
Sau khi sao lưu database, chạy đúng thứ tự các migration còn thiếu:
1. migration_v45_release_update_discipline_estimates.sql – bổ sung số ngày dự kiến và ghi chú khi bộ môn xác nhận cần cập nhật.
2. migration_v46_release_update_proposal_approval.sql – bổ sung trạng thái và dấu vết phê duyệt đề xuất cập nhật của CNDA/GĐB.
Mỗi migration chỉ chạy một lần. Không chạy lại nếu các cột đã tồn tại. Triển khai đồng bộ các file PHP cùng nhánh/commit với migration tương ứng.

## 6. Kịch bản kiểm thử đề xuất
1. Nội bộ: CV đề xuất cập nhật một bản vẽ; kiểm tra CNDA nhận thông báo, phê duyệt và QLTK tự tạo gói cập nhật.
2. Bên ngoài: CV đề xuất; CNDA duyệt; kiểm tra GĐB nhận thông báo; GĐB duyệt và QLTK tự tạo gói cập nhật.
3. Kiểm tra từ chối ở CNDA/GĐB không tạo gói cập nhật.
4. Kiểm tra bộ môn khác chọn Không cần cập nhật: người xác nhận và thời điểm được lưu.
5. Kiểm tra bộ môn khác chọn Cần cập nhật: bắt buộc nhập ngày dự kiến; có thể chọn bản vẽ ngay hoặc để trống và bổ sung sau.
6. Kiểm tra danh sách chọn bản vẽ chỉ hiển thị bản vẽ thuộc snapshot gói nguồn, không hiển thị bản vẽ CURRENT ngoài gói.
7. Kiểm tra không thể hoàn thành bộ môn khi bản vẽ cập nhật chưa được duyệt hoặc chưa thay đúng phiên bản CURRENT.
8. Kiểm tra gói nguồn và link public cũ vẫn giữ nguyên sau khi gói cập nhật được phát hành.