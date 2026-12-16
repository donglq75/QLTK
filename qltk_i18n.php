<?php
declare(strict_types=1);

/** QLTK UI translations. User-entered project/document content is deliberately untouched. */
function qltk_language(): string {
    $lang=(string)($_SESSION['ui_language']??'vi');
    return in_array($lang,['vi','en','zh'],true)?$lang:'vi';
}
function qltk_t(string $text): string {
    static $d=[
      'en'=>[
        'Tổng quan công việc'=>'Work overview','Tổng quan'=>'Overview','Dự án'=>'Projects',
        'Tạo & quản lý dự án'=>'Create & manage projects','Project được giao'=>'Assigned projects',
        'Tiến độ & WBS'=>'Schedule & WBS','Project Directory'=>'Project Directory',
        'Tiếp nhận & quản lý hồ sơ'=>'Document intake & management','Hồ sơ thiết kế'=>'Design documents',
        'Hồ sơ bị trả lại · nộp lại'=>'Returned documents · resubmit','Lịch sử hồ sơ'=>'Document history',
        'Bản vẽ CURRENT toàn dự án'=>'Project-wide CURRENT drawings','Bị trả lại · nộp lại'=>'Returned · resubmit',
        'Lịch sử'=>'History','Nộp hồ sơ'=>'Submit documents','Bản vẽ CURRENT'=>'CURRENT drawings',
        'Hàng đợi duyệt hồ sơ'=>'Document review queue','Gói & sản phẩm phát hành'=>'Release packages & deliverables',
        'Phát hành'=>'Issuance','Quản lý gói & link'=>'Packages & links','Sản phẩm đã phát hành'=>'Released deliverables',
        'Đề xuất cấu trúc OneDrive'=>'OneDrive structure requests','Quản trị'=>'Administration',
        'Tài khoản & phân quyền'=>'Accounts & permissions','Kết nối OneDrive'=>'Connect OneDrive',
        'Tài khoản & phân vai'=>'Accounts & roles','System Admin'=>'System Admin','Chuyên viên'=>'Specialist','GĐB'=>'Director',
        'Chủ nhiệm'=>'Project Lead','Thành viên'=>'Member','Tài khoản'=>'Account',
        'Tài khoản của tôi'=>'My account','Đăng xuất'=>'Sign out','Thông báo'=>'Notifications',
        'thông báo chưa đọc'=>'unread notifications','Mở menu'=>'Open menu','Điều hướng QLTK'=>'QLTK navigation',
        'Ảnh đại diện'=>'Profile picture','Quản lý hồ sơ'=>'Document management',
        'QLTK · Quản lý hồ sơ thiết kế theo Project'=>'QLTK · Project-based design document management',
        'Language'=>'Language'
      ],
      'zh'=>[
        'Tổng quan công việc'=>'工作总览','Tổng quan'=>'总览','Dự án'=>'项目',
        'Tạo & quản lý dự án'=>'创建与管理项目','Project được giao'=>'已分配项目',
        'Tiến độ & WBS'=>'进度与WBS','Project Directory'=>'项目目录',
        'Tiếp nhận & quản lý hồ sơ'=>'设计文件接收与管理','Hồ sơ thiết kế'=>'设计文件',
        'Hồ sơ bị trả lại · nộp lại'=>'退回文件 · 重新提交','Lịch sử hồ sơ'=>'文件历史',
        'Bản vẽ CURRENT toàn dự án'=>'全项目当前版图纸','Bị trả lại · nộp lại'=>'退回 · 重新提交',
        'Lịch sử'=>'历史','Nộp hồ sơ'=>'提交文件','Bản vẽ CURRENT'=>'当前版图纸',
        'Hàng đợi duyệt hồ sơ'=>'文件审批队列','Gói & sản phẩm phát hành'=>'发布包与交付成果',
        'Phát hành'=>'发布','Quản lý gói & link'=>'发布包与链接','Sản phẩm đã phát hành'=>'已发布成果',
        'Đề xuất cấu trúc OneDrive'=>'OneDrive目录结构申请','Quản trị'=>'管理',
        'Tài khoản & phân quyền'=>'账户与权限','Kết nối OneDrive'=>'连接OneDrive',
        'Tài khoản & phân vai'=>'账户与角色','System Admin'=>'系统管理员','Chuyên viên'=>'专业工程师','GĐB'=>'管理层审批人',
        'Chủ nhiệm'=>'项目负责人','Thành viên'=>'成员','Tài khoản'=>'账户',
        'Tài khoản của tôi'=>'我的账户','Đăng xuất'=>'退出登录','Thông báo'=>'通知',
        'thông báo chưa đọc'=>'条未读通知','Mở menu'=>'打开菜单','Điều hướng QLTK'=>'QLTK导航',
        'Ảnh đại diện'=>'头像','Quản lý hồ sơ'=>'文件管理',
        'QLTK · Quản lý hồ sơ thiết kế theo Project'=>'QLTK · 项目设计文件管理',
        'Language'=>'语言'
      ]
    ];
    $lang=qltk_language();
    return $lang==='vi'?$text:($d[$lang][$text]??$text);
}
