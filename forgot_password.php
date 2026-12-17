<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
require_once __DIR__.'/qltk_i18n.php';
$cfg=require __DIR__.'/config.php';$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function fh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
if(empty($_SESSION['forgot_csrf']))$_SESSION['forgot_csrf']=bin2hex(random_bytes(32));
$message=qltk_t('Nếu email thuộc một tài khoản đang hoạt động, hướng dẫn đặt lại mật khẩu sẽ được gửi đến hộp thư đó.');
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($_SESSION['forgot_csrf'],(string)($_POST['csrf']??''))){$error=qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.');}
 else{
  $email=strtolower(trim((string)($_POST['email']??'')));
  if(filter_var($email,FILTER_VALIDATE_EMAIL)){
   $q=$db->prepare('SELECT id,email,name,COALESCE(ui_language,\'vi\') ui_language FROM users WHERE email=? AND active=1 LIMIT 1');$q->execute([$email]);$user=$q->fetch();
   if($user){
    $recent=$db->prepare('SELECT created_at FROM password_reset_tokens WHERE user_id=? ORDER BY id DESC LIMIT 1');$recent->execute([(int)$user['id']]);$last=$recent->fetchColumn();
    if(!$last||strtotime((string)$last)<time()-120){
     $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
     $db->prepare('DELETE FROM password_reset_tokens WHERE user_id=?')->execute([(int)$user['id']]);
     $db->prepare('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))')->execute([(int)$user['id'],$hash]);
     $base='https://pm.ezc.vn';$url=$base.'/reset_password.php?token='.rawurlencode($token);
     $previousLanguage=$_SESSION['ui_language']??null;$_SESSION['ui_language']=in_array((string)$user['ui_language'],['vi','en','zh'],true)?(string)$user['ui_language']:'vi';
     $subject=qltk_t('Đặt lại mật khẩu QLTK');$body=qltk_t('Xin chào')." ".$user['name'].",\n\n".qltk_t('Bạn vừa yêu cầu đặt lại mật khẩu QLTK. Mở liên kết dưới đây trong vòng 30 phút:')."\n".$url."\n\n".qltk_t('Nếu không phải bạn yêu cầu, hãy bỏ qua email này.');
     if($previousLanguage===null)unset($_SESSION['ui_language']);else $_SESSION['ui_language']=$previousLanguage;
     $headers="MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nFrom: QLTK <no-reply@pm.ezc.vn>\r\n";
     if(!function_exists('mail')||!@mail($user['email'],'=?UTF-8?B?'.base64_encode($subject).'?=',$body,$headers)){
      $db->prepare('DELETE FROM password_reset_tokens WHERE user_id=?')->execute([(int)$user['id']]);
      error_log('[QLTK_PASSWORD_RESET] PHP mail transport rejected reset message for user_id='.(int)$user['id']);
     }
    }
   }
  }
 }
}
?><!doctype html><html lang="<?=fh(qltk_language()==="zh"?"zh-CN":qltk_language())?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=fh(qltk_t("Quên mật khẩu"))?> · QLTK</title><style>body{font:16px Arial;background:#f3f6fb;color:#18304e}.box{max-width:430px;margin:10vh auto;background:#fff;padding:28px;border-radius:15px;box-shadow:0 8px 32px #17375e18}input{box-sizing:border-box;width:100%;padding:12px;margin:8px 0 16px;border:1px solid #cbd6e3;border-radius:8px}button{background:#1556a2;color:#fff;border:0;padding:12px 18px;border-radius:8px;font-weight:bold}.muted{color:#64758b;font-size:13px}.err{color:#a22}</style><div class="box"><h1><?=fh(qltk_t("Quên mật khẩu"))?></h1><p class="muted"><?=fh(qltk_t("Nhập email đã đăng ký. Liên kết đặt lại mật khẩu có hiệu lực 30 phút."))?></p><?php if($error):?><p class="err"><?=fh(qltk_t($error))?></p><?php else:?><p><?=fh(qltk_t($message))?></p><?php endif?><form method="post"><input type="hidden" name="csrf" value="<?=fh($_SESSION['forgot_csrf'])?>"><label><?=fh(qltk_t("Email tài khoản"))?></label><input type="email" name="email" required autocomplete="email"><button><?=fh(qltk_t("Gửi liên kết đặt lại"))?></button></form><p><a href="index.php"><?=fh(qltk_t("Quay lại đăng nhập"))?></a></p></div></html>
