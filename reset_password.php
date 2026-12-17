<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
require_once __DIR__.'/qltk_i18n.php';
$cfg=require __DIR__.'/config.php';$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function rh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
$token=(string)($_GET['token']??$_POST['token']??'');$error='';$notice='';
if(empty($_SESSION['reset_csrf']))$_SESSION['reset_csrf']=bin2hex(random_bytes(32));
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($_SESSION['reset_csrf'],(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn.'));
  if(!preg_match('/^[a-f0-9]{64}$/',$token))throw new RuntimeException(qltk_t('Liên kết đặt lại không hợp lệ hoặc đã hết hạn.'));
  $password=(string)($_POST['password']??'');$confirm=(string)($_POST['confirm_password']??'');
  if(strlen($password)<12)throw new RuntimeException(qltk_t('Mật khẩu mới phải có ít nhất 12 ký tự.'));
  if($password!==$confirm)throw new RuntimeException(qltk_t('Mật khẩu xác nhận không khớp.'));
  $db->beginTransaction();$q=$db->prepare('SELECT id,user_id FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW() FOR UPDATE');$q->execute([hash('sha256',$token)]);$row=$q->fetch();
  if(!$row)throw new RuntimeException(qltk_t('Liên kết đặt lại không hợp lệ hoặc đã hết hạn.'));
  $db->prepare('UPDATE users SET password_hash=? WHERE id=? AND active=1')->execute([password_hash($password,PASSWORD_DEFAULT),(int)$row['user_id']]);
  $db->prepare('DELETE FROM password_reset_tokens WHERE user_id=?')->execute([(int)$row['user_id']]);$db->commit();
  $notice=qltk_t('Đặt lại mật khẩu thành công. Bạn có thể đăng nhập bằng mật khẩu mới.');
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?qltk_t('Không thể cập nhật mật khẩu. Hãy thử lại.'):$e->getMessage();}
}
?><!doctype html><html lang="<?=rh(qltk_language()==="zh"?"zh-CN":qltk_language())?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=rh(qltk_t("Đặt lại mật khẩu"))?> · QLTK</title><style>body{font:16px Arial;background:#f3f6fb;color:#18304e}.box{max-width:430px;margin:10vh auto;background:#fff;padding:28px;border-radius:15px;box-shadow:0 8px 32px #17375e18}input{box-sizing:border-box;width:100%;padding:12px;margin:8px 0 16px;border:1px solid #cbd6e3;border-radius:8px}button{background:#1556a2;color:#fff;border:0;padding:12px 18px;border-radius:8px;font-weight:bold}.err{color:#a22}</style><div class="box"><h1><?=rh(qltk_t("Đặt lại mật khẩu"))?></h1><?php if($notice):?><p><?=rh(qltk_t($notice))?></p><a href="index.php"><?=rh(qltk_t("Đăng nhập"))?></a><?php else:?><?php if($error):?><p class="err"><?=rh(qltk_t($error))?></p><?php endif?><form method="post"><input type="hidden" name="csrf" value="<?=rh($_SESSION['reset_csrf'])?>"><input type="hidden" name="token" value="<?=rh($token)?>"><label><?=rh(qltk_t("Mật khẩu mới"))?></label><input type="password" name="password" minlength="12" required autocomplete="new-password"><label><?=rh(qltk_t("Nhập lại mật khẩu"))?></label><input type="password" name="confirm_password" minlength="12" required autocomplete="new-password"><button><?=rh(qltk_t("Đặt lại mật khẩu"))?></button></form><?php endif?></div></html>
