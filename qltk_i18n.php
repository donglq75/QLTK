<?php
declare(strict_types=1);

/** Lightweight QLTK interface dictionary. Business/user-entered content is never translated. */
function qltk_language(): string {
    $lang = (string)($_SESSION['ui_language'] ?? 'vi');
    return in_array($lang, ['vi','en','zh'], true) ? $lang : 'vi';
}
function qltk_t(string $text): string {
    static $dict = [
        'en' => [
            'Tổng quan công việc'=>'Work overview','Tổng quan'=>'Overview','Dự án'=>'Projects',
            'Project được giao'=>'Assigned projects','Project Directory'=>'Project Directory',
            'Tiến độ MPP'=>'MPP Schedule','Cấu trúc Project / WBS'=>'Project Structure / WBS',
            'Tiếp nhận & quản lý hồ sơ'=>'Document Intake & Management','Hồ sơ thiết kế'=>'Design Documents',
            'Hồ sơ bị trả lại · nộp lại'=>'Returned Documents · Resubmit','Lịch sử hồ sơ'=>'Document History',
            'Bản vẽ CURRENT toàn dự án'=>'Project-wide CURRENT Drawings','Bản vẽ CURRENT'=>'CURRENT Drawings',
            'Bị trả lại · nộp lại'=>'Returned · Resubmit','Lịch sử'=>'History',
            'Hàng đợi duyệt hồ sơ'=>'Document Review Queue','Gói & sản phẩm phát hành'=>'Release Packages & Deliverables',
            'Phát hành'=>'Issuance','Đề xuất cấu trúc OneDrive'=>'OneDrive Structure Requests',
            'Quản trị'=>'Administration','Tài khoản & phân quyền'=>'Accounts & Permissions',
            'Kết nối OneDrive'=>'Connect OneDrive','Tài khoản & phân vai'=>'Accounts & Roles',
            'Nộp hồ sơ'=>'Submit Documents','Quản lý gói & link'=>'Packages & Links',
            'Sản phẩm đã phát hành'=>'Released Deliverables','Quản lý hồ sơ'=>'Document Management',
            'Tổng quan công việc'=>'Work Overview','Chuyên viên'=>'Specialist','Chủ nhiệm'=>'Project Lead',
            'Thành viên'=>'Member','Tài khoản'=>'Account','Tài khoản của tôi'=>'My Account',
            'Đăng xuất'=>'Sign out','Thông báo'=>'Notifications','Mở menu'=>'Open menu',
            'Điều hướng QLTK'=>'QLTK Navigation','Ảnh đại diện'=>'Profile picture',
            'QLTK · Quản lý hồ sơ thiết kế theo Project'=>'QLTK · Project-based design document management'
        ],
        'zh' => [
            'Tổng quan công việc'=>'工作总览','Tổng quan'=>'总览','Dự án'=>'项目',
            'Project được giao'=>'已分配项目','Project Directory'=>'项目目录',
            'Tiến độ MPP'=>'MPP进度','Cấu trúc Project / WBS'=>'项目结构 / WBS',
            'Tiếp nhận & quản lý hồ sơ'=>'设计文件接收与管理','Hồ sơ thiết kế'=>'设计文件',
            'Hồ sơ bị trả lại · nộp lại'=>'退回文件 · 重新提交','Lịch sử hồ sơ'=>'文件历史',
            'Bản vẽ CURRENT toàn dự án'=>'全项目当前版图纸','Bản vẽ CURRENT'=>'当前版图纸',
            'Bị trả lại · nộp lại'=>'退回 · 重新提交','Lịch sử'=>'历史',
            'Hàng đợi duyệt hồ sơ'=>'文件审批队列','Gói & sản phẩm phát hành'=>'发布包与交付成果',
            'Phát hành'=>'发布','Đề xuất cấu trúc OneDrive'=>'OneDrive目录结构申请',
            'Quản trị'=>'管理','Tài khoản & phân quyền'=>'账户与权限',
            'Kết nối OneDrive'=>'连接OneDrive','Tài khoản & phân vai'=>'账户与角色',
            'Nộp hồ sơ'=>'提交文件','Quản lý gói & link'=>'发布包与链接管理',
            'Sản phẩm đã phát hành'=>'已发布成果','Quản lý hồ sơ'=>'文件管理',
            'Chuyên viên'=>'专业工程师','Chủ nhiệm'=>'项目负责人','Thành viên'=>'成员',
            'Tài khoản'=>'账户','Tài khoản của tôi'=>'我的账户','Đăng xuất'=>'退出登录',
            'Thông báo'=>'通知','Mở menu'=>'打开菜单','Điều hướng QLTK'=>'QLTK导航',
            'Ảnh đại diện'=>'头像','QLTK · Quản lý hồ sơ thiết kế theo Project'=>'QLTK · 项目设计文件管理'
        ]
    ];
    $lang = qltk_language();
    return $lang === 'vi' ? $text : ($dict[$lang][$text] ?? $text);
}
