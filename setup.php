<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
require_once __DIR__.'/qltk_i18n.php';
if(isset($_GET['lang'])&&in_array((string)$_GET['lang'],['vi','en','zh'],true)){$_SESSION['ui_language']=(string)$_GET['lang'];}
if (empty($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
}
if (!isset($_SESSION['setup_attempts'])) {
    $_SESSION['setup_attempts'] = [];
}
$cfgFile = __DIR__ . '/config.php';
if (!file_exists($cfgFile)) { http_response_code(503); exit(qltk_t('Hãy sao chép config.example.php thành config.php và điền thông tin database trước.')); }
$cfg = require $cfgFile;
if (file_exists(__DIR__ . '/installed.lock')) { http_response_code(403); exit(qltk_t('Bản thử nghiệm đã cài đặt. Xóa setup.php khỏi hosting.')); }
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals((string)($_SESSION['setup_csrf'] ?? ''), $postedCsrf)) {
        $msg = 'Phiên cài đặt hết hạn hoặc không hợp lệ. Tải lại trang và thử lại.';
    } else {
        $now = time();
        $_SESSION['setup_attempts'] = array_values(array_filter(
            $_SESSION['setup_attempts'],
            static function ($attempt) use ($now) { return ($now - (int)$attempt) < 900; }
        ));
        if (count($_SESSION['setup_attempts']) >= 5) {
            $msg = 'Đã vượt quá số lần thử. Vui lòng chờ 15 phút rồi thử lại.';
        } else {
            $_SESSION['setup_attempts'][] = $now;
            $key = (string)($_POST['setup_key'] ?? '');
            $configuredKey = (string)($cfg['setup_key'] ?? '');
            $email = trim((string)($_POST['email'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            $pass = (string)($_POST['password'] ?? '');
            if (strlen($configuredKey) < 32 || strpos($configuredKey, 'REPLACE_') === 0 || !hash_equals($configuredKey, $key)) {
                $msg = 'Mã cài đặt không đúng hoặc chưa được đổi trong config.php.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || strlen($pass) < 12) {
                $msg = 'Nhập tên, email hợp lệ và mật khẩu tối thiểu 12 ký tự.';
            } else {
                try {
                    $pdo = new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ]);
                    $sql = file_get_contents(__DIR__ . '/schema.sql');
                    if ($sql === false || trim($sql) === '') {
                        throw new RuntimeException(qltk_t('Không đọc được schema.sql.'));
                    }
                    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
                        $pdo->exec($stmt);
                    }
                    $q = $pdo->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'admin')");
                    $q->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT)]);
                    if (file_put_contents(__DIR__ . '/installed.lock', date(DATE_ATOM), LOCK_EX) === false) {
                        throw new RuntimeException(qltk_t('Không tạo được dấu cài đặt.'));
                    }
                    session_regenerate_id(true);
                    $msg = 'Cài đặt hoàn tất. Xóa setup.php khỏi hosting, sau đó đăng nhập tại index.php.';
                } catch (Throwable $e) {
                    error_log('QLTK setup error: ' . $e->getMessage());
                    $msg = 'Cài đặt chưa hoàn tất. Kiểm tra cấu hình database, quyền ghi thư mục và schema.sql; xem error log của hosting nếu cần.';
                }
            }
        }
    }
}
?><!doctype html><html lang="<?=htmlspecialchars(qltk_language(),ENT_QUOTES,'UTF-8')?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=htmlspecialchars(qltk_t('Cài đặt QLTK'),ENT_QUOTES,'UTF-8')?></title><style>body{font:16px Arial;background:#f3f6fb;margin:0;color:#18304f}.box{max-width:520px;margin:8vh auto;background:white;padding:28px;border-radius:16px;box-shadow:0 8px 32px #17375e18}label{display:block;margin:14px 0 5px}input{box-sizing:border-box;width:100%;padding:11px;border:1px solid #cad5e3;border-radius:8px}button{margin-top:18px;padding:12px 18px;background:#1458a6;color:white;border:0;border-radius:8px;font-weight:bold}.msg{background:#eef5ff;padding:12px;border-radius:8px}</style><div class="box"><nav style="text-align:right"><a href="?lang=vi">VI</a> · <a href="?lang=en">EN</a> · <a href="?lang=zh">中文</a></nav><h1><?=qltk_t('Cài đặt QLTK thử nghiệm')?></h1><p><?=qltk_t('Tạo database và tài khoản quản trị ban đầu.')?></p><?php if($msg): ?><p class="msg"><?=htmlspecialchars(qltk_t($msg),ENT_QUOTES,'UTF-8')?></p><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['setup_csrf'], ENT_QUOTES, 'UTF-8')?>"><label><?=qltk_t('Mã cài đặt từ config.php')?></label><input name="setup_key" required><label><?=qltk_t('Tên quản trị')?></label><input name="name" required><label><?=qltk_t('Email đăng nhập')?></label><input type="email" name="email" required><label><?=qltk_t('Mật khẩu (ít nhất 12 ký tự)')?></label><input type="password" name="password" minlength="12" required><button><?=qltk_t('Cài đặt')?></button></form></div></html>
