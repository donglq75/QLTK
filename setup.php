<?php
declare(strict_types=1);
session_start();
$cfgFile = __DIR__ . '/config.php';
if (!file_exists($cfgFile)) { http_response_code(503); exit('Hãy sao chép config.example.php thành config.php và điền thông tin database trước.'); }
$cfg = require $cfgFile;
if (file_exists(__DIR__ . '/installed.lock')) { http_response_code(403); exit('Bản thử nghiệm đã cài đặt. Xóa setup.php khỏi hosting.'); }
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $key = (string)($_POST['setup_key'] ?? '');
    if (!hash_equals((string)$cfg['setup_key'], $key) || strlen((string)$cfg['setup_key']) < 24 || strpos((string)$cfg['setup_key'], 'REPLACE_') === 0) {
        $msg = 'Mã cài đặt không đúng hoặc chưa được đổi trong config.php.';
    } else {
        try {
            $pdo = new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $sql = file_get_contents(__DIR__ . '/schema.sql');
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) { $pdo->exec($stmt); }
            $email = trim((string)($_POST['email'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            $pass = (string)($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || strlen($pass) < 12) { throw new RuntimeException('Nhập tên, email hợp lệ và mật khẩu tối thiểu 12 ký tự.'); }
            $q = $pdo->prepare('INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,\'admin\')');
            $q->execute([$name,$email,password_hash($pass, PASSWORD_DEFAULT)]);
            file_put_contents(__DIR__ . '/installed.lock', date(DATE_ATOM));
            $msg = 'Cài đặt hoàn tất. Xóa setup.php khỏi hosting, sau đó đăng nhập tại index.php.';
        } catch (Throwable $e) { $msg = 'Cài đặt chưa hoàn tất: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'); }
    }
}
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cài đặt QLTK</title><style>body{font:16px Arial;background:#f3f6fb;margin:0;color:#18304f}.box{max-width:520px;margin:8vh auto;background:white;padding:28px;border-radius:16px;box-shadow:0 8px 32px #17375e18}label{display:block;margin:14px 0 5px}input{box-sizing:border-box;width:100%;padding:11px;border:1px solid #cad5e3;border-radius:8px}button{margin-top:18px;padding:12px 18px;background:#1458a6;color:white;border:0;border-radius:8px;font-weight:bold}.msg{background:#eef5ff;padding:12px;border-radius:8px}</style><div class="box"><h1>Cài đặt QLTK thử nghiệm</h1><p>Tạo database và tài khoản quản trị ban đầu.</p><?php if($msg): ?><p class="msg"><?=$msg?></p><?php endif; ?><form method="post"><label>Mã cài đặt từ config.php</label><input name="setup_key" required><label>Tên quản trị</label><input name="name" required><label>Email đăng nhập</label><input type="email" name="email" required><label>Mật khẩu (ít nhất 12 ký tự)</label><input type="password" name="password" minlength="12" required><button>Cài đặt</button></form></div></html>
