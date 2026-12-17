<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');
ini_set('session.cookie_httponly','1');
ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
require_once __DIR__.'/qltk_i18n.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
if(($_SESSION['role']??'')!=='admin'){http_response_code(403);exit(qltk_t('Chỉ Admin hệ thống được cấu hình email.'));}
$cfgFile=__DIR__.'/config.php';
if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$appCfg=require $cfgFile;
$db=new PDO('mysql:host='.$appCfg['db_host'].';dbname='.$appCfg['db_name'].';charset=utf8mb4',$appCfg['db_user'],$appCfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$leadQ=$db->query("SELECT DISTINCT u.id,u.name,u.email,GROUP_CONCAT(DISTINCT p.code ORDER BY p.code SEPARATOR ', ') projects
 FROM project_user_roles r JOIN users u ON u.id=r.user_id LEFT JOIN projects p ON p.id=r.project_id
 WHERE r.role_key='project_lead' AND r.active=1 AND u.active=1 GROUP BY u.id,u.name,u.email ORDER BY u.name,u.id");
$leadAccounts=$leadQ->fetchAll();
require_once __DIR__.'/smtp_mailer_lib.php';
function sth($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
if(empty($_SESSION['smtp_test_csrf'])) $_SESSION['smtp_test_csrf']=bin2hex(random_bytes(32));
$message='';$error='';
$existing=qltk_smtp_read_config();
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($_SESSION['smtp_test_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException(qltk_t('Phiên làm việc hết hạn. Tải lại trang.'));
  $recipientId=(int)($_POST['recipient_user_id']??0);
  $recipientQ=$db->prepare("SELECT u.id,u.email,u.name FROM users u JOIN project_user_roles r ON r.user_id=u.id WHERE u.id=? AND u.active=1 AND r.role_key='project_lead' AND r.active=1 AND u.email<>'' GROUP BY u.id,u.email,u.name");
  $recipientQ->execute([$recipientId]);$recipient=$recipientQ->fetch();
  if(!$recipient || !filter_var($recipient['email'],FILTER_VALIDATE_EMAIL))throw new RuntimeException(qltk_t('Chọn một tài khoản Chủ nhiệm có email hợp lệ.'));
  $password=trim((string)($_POST['app_password']??''));
  if($password!==''){
   $clean=preg_replace('/\\s+/','',$password);
   if(!preg_match('/^[A-Za-z0-9]{16}$/',$clean))throw new RuntimeException(qltk_t('App Password phải gồm đúng 16 ký tự. Nhập lại, bỏ khoảng trắng nếu có.'));
   qltk_smtp_write_config($clean);$existing=qltk_smtp_read_config();
  }elseif(empty($existing['app_password']))throw new RuntimeException(qltk_t('Bạn cần nhập App Password lần đầu.'));
  qltk_smtp_set_test_recipient($recipientId);$existing=qltk_smtp_read_config();
  qltk_smtp_send_test($existing,$recipient['email']);
  qltk_smtp_enable_email_pilot();
  $message=qltk_t('Google SMTP đã chấp nhận email kiểm tra gửi tới Chủ nhiệm').' '.$recipient['name'].' ('.$recipient['email'].'). '.qltk_t('Trong giai đoạn thử nghiệm, email tự động chỉ gửi tới tài khoản CN đã chọn.');
 }catch(Throwable $e){$error=qltk_t($e->getMessage());}
}
?><!doctype html>
<html lang="<?=sth(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=sth(qltk_t('Kiểm tra email QLTK'))?></title>
<style>
body{font-family:Arial,sans-serif;background:#f4f6f8;color:#17212b;margin:0;padding:24px}.wrap{max-width:620px;margin:30px auto;background:#fff;border:1px solid #dfe5eb;border-radius:12px;padding:24px;box-shadow:0 4px 18px #14202b0c}h1{font-size:23px;margin:0 0 8px}.muted{color:#5d6873;line-height:1.55}.row{margin:18px 0}label{display:block;font-weight:600;margin-bottom:8px}input{box-sizing:border-box;width:100%;padding:12px;border:1px solid #cbd3dc;border-radius:8px;font-size:16px}button{background:#155eef;color:#fff;border:0;border-radius:8px;padding:12px 18px;font-size:15px;font-weight:600;cursor:pointer}.notice,.error{padding:12px;border-radius:8px;margin:16px 0;line-height:1.5}.notice{background:#eaf7ef;color:#17663a}.error{background:#fff0ef;color:#a12c24}.meta{background:#f5f7fa;padding:12px;border-radius:8px;line-height:1.7}
</style></head><body><main class="wrap">
<h1><?=qltk_t('Kiểm tra email QLTK')?></h1><p class="muted"><?=qltk_t('Trang này chỉ dành cho Admin QLTK. Cấu hình được lưu ngoài thư mục public_html, không đưa App Password vào mã nguồn.')?></p>
<div class="meta"><b><?=qltk_t('Tài khoản gửi:')?></b> qltk@ezc.vn<br><b><?=qltk_t('SMTP:')?></b> smtp.gmail.com:587 (STARTTLS)<br><b><?=qltk_t('Email nhận thử:')?></b> <?=!empty($existing['test_recipient_user_id'])?qltk_t('Đã chọn tài khoản CN thử nghiệm #').(int)$existing['test_recipient_user_id']:qltk_t('Chưa chọn Chủ nhiệm')?><br><b><?=qltk_t('Trạng thái cấu hình:')?></b> <?=!empty($existing['app_password'])?qltk_t('Đã lưu App Password'):qltk_t('Chưa cấu hình')?></div>
<?php if($message!==''):?><div class="notice"><?=sth($message)?></div><?php endif;?>
<?php if($error!==''):?><div class="error"><?=sth($error)?></div><?php endif;?>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?=sth($_SESSION['smtp_test_csrf'])?>">
<div class="row"><label for="recipient_user_id"><?=qltk_t('Tài khoản Chủ nhiệm nhận email thử')?></label><select id="recipient_user_id" name="recipient_user_id" required style="width:100%;padding:12px;border:1px solid #cbd3dc;border-radius:8px;font-size:16px"><option value=""><?=qltk_t('-- Chọn một Chủ nhiệm --')?></option><?php foreach($leadAccounts as $lead):?><option value="<?=sth($lead['id'])?>" <?=((int)($existing['test_recipient_user_id']??0)===(int)$lead['id'])?'selected':''?>><?=sth($lead['name'].' · '.$lead['email'].' · '.($lead['projects']??qltk_t('CN toàn hệ thống')))?></option><?php endforeach?></select><p class="muted"><?=qltk_t('Chỉ một tài khoản CN được nhận email tự động trong giai đoạn thử nghiệm.')?></p></div>
<div class="row"><label for="app_password"><?=qltk_t('Google App Password (16 ký tự)')?></label><input id="app_password" name="app_password" type="password" maxlength="32" autocomplete="new-password" placeholder="<?=!empty($existing['app_password'])?qltk_t('Đã có cấu hình; để trống nếu không muốn thay đổi'):qltk_t('Nhập App Password của qltk@ezc.vn')?>"><p class="muted"><?=qltk_t('Chỉ nhập ở đây qua HTTPS. Mật khẩu được lưu trong thư mục riêng qltk_private, không hiển thị lại.')?></p></div>
<button type="submit"><?=qltk_t('Lưu cấu hình và gửi email thử tới CN')?></button>
</form>
<p class="muted"><?=qltk_t('Chỉ tài khoản CN được chọn ở trên nhận email tự động trong giai đoạn thử nghiệm. Các tài khoản khác bị chặn ở tầng gửi SMTP.')?></p>
<p><a href="index.php"><?=qltk_t('← Quay lại QLTK')?></a></p>
</main></body></html>
