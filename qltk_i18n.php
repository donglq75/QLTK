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
        'Language'=>'Language',
        'Đăng nhập' => 'Sign in',
        'Đăng nhập để quản lý hồ sơ dự án.' => 'Sign in to manage project documents.',
        'Email' => 'Email',
        'Mật khẩu' => 'Password',
        'Quên mật khẩu?' => 'Forgot password?',
        'Phiên biểu mẫu hết hạn; vui lòng thử lại.' => 'Your form session expired. Please try again.',
        'Email hoặc mật khẩu không đúng.' => 'Incorrect email or password.',
        'Quên mật khẩu' => 'Forgot password',
        'Gửi liên kết đặt lại' => 'Send reset link',
        'Quay lại đăng nhập' => 'Back to sign in',
        'Email tài khoản' => 'Account email',
        'Nhập email đã đăng ký. Liên kết đặt lại mật khẩu có hiệu lực 30 phút.' => 'Enter your registered email. The password reset link is valid for 30 minutes.',
        'Nếu email thuộc một tài khoản đang hoạt động, hướng dẫn đặt lại mật khẩu sẽ được gửi đến hộp thư đó.' => 'If the email belongs to an active account, password reset instructions will be sent to that inbox.',
        'Phiên biểu mẫu hết hạn. Hãy tải lại trang.' => 'Your form session expired. Please reload the page.'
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
        'Language'=>'语言',
        'Đăng nhập' => '登录',
        'Đăng nhập để quản lý hồ sơ dự án.' => '登录以管理项目文件。',
        'Email' => '电子邮箱',
        'Mật khẩu' => '密码',
        'Quên mật khẩu?' => '忘记密码？',
        'Phiên biểu mẫu hết hạn; vui lòng thử lại.' => '表单会话已过期，请重试。',
        'Email hoặc mật khẩu không đúng.' => '电子邮箱或密码不正确。',
        'Quên mật khẩu' => '忘记密码',
        'Gửi liên kết đặt lại' => '发送重置链接',
        'Quay lại đăng nhập' => '返回登录',
        'Email tài khoản' => '账户邮箱',
        'Nhập email đã đăng ký. Liên kết đặt lại mật khẩu có hiệu lực 30 phút.' => '请输入注册邮箱。密码重置链接有效期为30分钟。',
        'Nếu email thuộc một tài khoản đang hoạt động, hướng dẫn đặt lại mật khẩu sẽ được gửi đến hộp thư đó.' => '如果该邮箱属于有效账户，密码重置说明将发送至该邮箱。',
        'Phiên biểu mẫu hết hạn. Hãy tải lại trang.' => '表单会话已过期，请重新加载页面。'
      ]
    ];
    $lang=qltk_language();
    return $lang==='vi'?$text:($d[$lang][$text]??$text);
}
