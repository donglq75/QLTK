<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');
ini_set('session.cookie_httponly','1');
ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
if(($_SESSION['role']??'')!=='admin'){http_response_code(403);exit('Chỉ Admin hệ thống được cấu hình email.');}
$cfgFile=__DIR__.'/config.php';
if(!is_file($cfgFile)){http_response_code(503);exit('Chưa cấu hình QLTK.');}
$appCfg=require $cfgFile;
$db=new PDO('mysql:host='.$appCfg['db_host'].';dbname='.$appCfg['db_name'].';charset=utf8mb4',$appCfg['db_user'],$appCfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$userQ=$db->prepare("SELECT email,name FROM users WHERE id=? AND active=1 AND role='admin' LIMIT 1");
$userQ->execute([(int)$_SESSION['uid']]);$admin=$userQ->fetch();
if(!$admin || !filter_var($admin['email'],FILTER_VALIDATE_EMAIL)){http_response_code(403);exit('Không tìm thấy email Admin hợp lệ để nhận thư kiểm tra.');}
require_once __DIR__.'/smtp_mailer_lib.php';
function sth($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
if(empty($_SESSION['smtp_test_csrf'])) $_SESSION['smtp_test_csrf']=bin2hex(random_bytes(32));
$message='';$error='';
$existing=qltk_smtp_read_config();
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($_SESSION['smtp_test_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('Phiên làm việc hết hạn. Tải lại trang.');
  $password=trim((string)($_POST['app_password']??''));
  if($password!==''){
   $clean=preg_replace('/\\s+/','',$password);
   if(!preg_match('/^[A-Za-z0-9]{16}$/',$clean)) throw new RuntimeException('App Password phải gồm đúng 16 ký tự. Nhập lại, bỏ khoảng trắng nếu có.');
   qltk_smtp_write_config($clean);
   $existing=qltk_smtp_read_config();
  } elseif(empty($existing['app_password'])) {
   throw new RuntimeException('Bạn cần nhập App Password lần đầu.');
  }
  qltk_smtp_send_test($existing,$admin['email']);
  $message='Google SMTP đã chấp nhận email kiểm tra gửi tới '.$admin['email'].'. Hãy mở hộp thư đến và Spam để xác nhận nhận thư.';
 }catch(Throwable $e){$error=$e->getMessage();}
}
?><!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Kiểm tra email QLTK</title>
<style>
body{font-family:Arial,sans-serif;background:#f4f6f8;color:#17212b;margin:0;padding:24px}.wrap{max-width:620px;margin:30px auto;background:#fff;border:1px solid #dfe5eb;border-radius:12px;padding:24px;box-shadow:0 4px 18px #14202b0c}h1{font-size:23px;margin:0 0 8px}.muted{color:#5d6873;line-height:1.55}.row{margin:18px 0}label{display:block;font-weight:600;margin-bottom:8px}input{box-sizing:border-box;width:100%;padding:12px;border:1px solid #cbd3dc;border-radius:8px;font-size:16px}button{background:#155eef;color:#fff;border:0;border-radius:8px;padding:12px 18px;font-size:15px;font-weight:600;cursor:pointer}.notice,.error{padding:12px;border-radius:8px;margin:16px 0;line-height:1.5}.notice{background:#eaf7ef;color:#17663a}.error{background:#fff0ef;color:#a12c24}.meta{background:#f5f7fa;padding:12px;border-radius:8px;line-height:1.7}
</style></head><body><main class="wrap">
<h1>Kiểm tra email QLTK</h1><p class="muted">Trang này chỉ dành cho Admin QLTK. Cấu hình được lưu ngoài thư mục public_html, không đưa App Password vào mã nguồn.</p>
<div class="meta"><b>Tài khoản gửi:</b> qltk@ezc.vn<br><b>SMTP:</b> smtp.gmail.com:587 (STARTTLS)<br><b>Email nhận thử:</b> <?=sth($admin['email'])?><br><b>Trạng thái cấu hình:</b> <?=!empty($existing['app_password'])?'Đã lưu App Password':'Chưa cấu hình'?></div>
<?php if($message!==''):?><div class="notice"><?=sth($message)?></div><?php endif;?>
<?php if($error!==''):?><div class="error"><?=sth($error)?></div><?php endif;?>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?=sth($_SESSION['smtp_test_csrf'])?>">
<div class="row"><label for="app_password">Google App Password (16 ký tự)</label><input id="app_password" name="app_password" type="password" maxlength="32" autocomplete="new-password" placeholder="<?=!empty($existing['app_password'])?'Đã có cấu hình; để trống nếu không muốn thay đổi':'Nhập App Password của qltk@ezc.vn'?>"><p class="muted">Chỉ nhập ở đây qua HTTPS. Mật khẩu được lưu trong thư mục riêng qltk_private, không hiển thị lại.</p></div>
<button type="submit">Lưu cấu hình và gửi email thử</button>
</form>
<p class="muted">Email thử chỉ được gửi tới địa chỉ email của tài khoản Admin đang đăng nhập. Không cho phép nhập người nhận tùy ý.</p>
<p><a href="index.php">← Quay lại QLTK</a></p>
</main></body></html>
