<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfg=require __DIR__.'/config.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function ph($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
if(empty($_SESSION['profile_csrf']))$_SESSION['profile_csrf']=bin2hex(random_bytes(32));
$error='';$notice='';
$q=$db->prepare('SELECT id,name,email,avatar_path,password_hash FROM users WHERE id=? AND active=1');$q->execute([(int)$_SESSION['uid']]);$user=$q->fetch();
if(!$user){session_destroy();header('Location: index.php');exit;}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($_SESSION['profile_csrf'],(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  $action=(string)($_POST['action']??'');
  if($action==='change_password'){
   $old=(string)($_POST['old_password']??'');$new=(string)($_POST['new_password']??'');$confirm=(string)($_POST['confirm_password']??'');
   if(!password_verify($old,$user['password_hash']))throw new RuntimeException(qltk_t('Mật khẩu hiện tại không đúng.'));
   if(strlen($new)<12)throw new RuntimeException(qltk_t('Mật khẩu mới phải có ít nhất 12 ký tự.'));
   if($new!==$confirm)throw new RuntimeException(qltk_t('Mật khẩu xác nhận không khớp.'));
   $db->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($new,PASSWORD_DEFAULT),(int)$user['id']]);
   session_regenerate_id(true);$notice=qltk_t('Đã đổi mật khẩu thành công.');
  }elseif($action==='upload_avatar'){
   if(empty($_FILES['avatar'])||($_FILES['avatar']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException(qltk_t('Bạn chưa chọn ảnh hoặc tải ảnh lên bị lỗi.'));
   $file=$_FILES['avatar'];if((int)$file['size']>2*1024*1024)throw new RuntimeException(qltk_t('Ảnh đại diện tối đa 2 MB.'));
   $info=@getimagesize($file['tmp_name']);if(!$info)throw new RuntimeException(qltk_t('Tệp tải lên không phải ảnh hợp lệ.'));
   $mime=(string)($info['mime']??'');$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??'';
   if($ext==='')throw new RuntimeException(qltk_t('Chỉ chấp nhận ảnh JPG, PNG hoặc WebP.'));
   $dir=__DIR__.'/uploads/avatars';if(!is_dir($dir)&&!mkdir($dir,0755,true)&&!is_dir($dir))throw new RuntimeException(qltk_t('Không tạo được thư mục lưu ảnh.'));
   if(!is_writable($dir))throw new RuntimeException(qltk_t('Thư mục ảnh đại diện không có quyền ghi.'));
   $name='u'.(int)$user['id'].'_'.bin2hex(random_bytes(12)).'.'.$ext;$dest=$dir.'/'.$name;
   if(!move_uploaded_file($file['tmp_name'],$dest))throw new RuntimeException(qltk_t('Không lưu được ảnh đại diện.'));
   $relative='uploads/avatars/'.$name;
   $db->prepare('UPDATE users SET avatar_path=? WHERE id=?')->execute([$relative,(int)$user['id']]);
   $old=(string)($user['avatar_path']??'');if(strpos($old,'uploads/avatars/')===0){$oldFile=__DIR__.'/'.$old;if(is_file($oldFile))@unlink($oldFile);}
   $notice=qltk_t('Đã cập nhật ảnh đại diện.');
  }elseif($action==='remove_avatar'){
   $old=(string)($user['avatar_path']??'');$db->prepare('UPDATE users SET avatar_path=NULL WHERE id=?')->execute([(int)$user['id']]);
   if(strpos($old,'uploads/avatars/')===0){$oldFile=__DIR__.'/'.$old;if(is_file($oldFile))@unlink($oldFile);}
   $notice=qltk_t('Đã gỡ ảnh đại diện.');
  }
  $q=$db->prepare('SELECT id,name,email,avatar_path,password_hash FROM users WHERE id=?');$q->execute([(int)$_SESSION['uid']]);$user=$q->fetch();
 }catch(Throwable $e){$error=$e instanceof PDOException?qltk_t('Không lưu được thay đổi. Hãy kiểm tra migration v17 đã chạy chưa.'):$e->getMessage();}
}
require_once __DIR__.'/app_nav.php';
?><!doctype html><html lang="<?= qltk_language()==="zh"?"zh-CN":qltk_language() ?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Tài khoản của tôi · QLTK')?></title>
<style>body{margin:0;background:#f3f6fb;color:#18304e;font:15px Arial}.main{max-width:900px;margin:24px auto;padding:0 16px}.card{background:#fff;border:1px solid #dce4ee;border-radius:14px;padding:20px;margin:14px 0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}label{display:block;font-weight:bold;margin:12px 0}input{box-sizing:border-box;width:100%;padding:11px;border:1px solid #cbd6e3;border-radius:8px;margin-top:6px}button{background:#1556a2;color:white;border:0;padding:11px 16px;border-radius:8px;font-weight:bold;cursor:pointer}.secondary{background:#edf3fa;color:#1556a2}.avatar{width:116px;height:116px;border-radius:50%;object-fit:cover;background:#e8eef6;border:1px solid #dce4ee}.notice,.error{padding:12px;border-radius:9px}.notice{background:#edf7ef;color:#225b31}.error{background:#fff0f0;color:#922}.muted{color:#64758b;font-size:13px}@media(max-width:650px){.grid{grid-template-columns:1fr}}</style>
<?php qltk_render_app_nav($db,'profile',(string)($cfg['app_name']??'QLTK'));?><main class="main"><h1><?= ph(qltk_t('Tài khoản của tôi')) ?></h1><p class="muted"><?= ph(qltk_t('Quản lý thông tin cá nhân, ảnh đại diện và mật khẩu đăng nhập.')) ?></p>
<?php if($notice):?><p class="notice"><?=ph($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=ph($error)?></p><?php endif?>
<section class="card"><h2><?= ph(qltk_t('Thông tin cá nhân')) ?></h2><div class="grid"><div><p><b><?=ph($user['name'])?></b></p><p><?=ph($user['email'])?></p><p class="muted"><?= ph(qltk_t('Tên và email tài khoản hiện do quản trị hệ thống quản lý.')) ?></p></div><div><?php if(!empty($user['avatar_path'])):?><img class="avatar" src="<?=ph($user['avatar_path'])?>" alt="Ảnh đại diện"><?php else:?><div class="avatar" style="display:flex;align-items:center;justify-content:center;font-size:42px">👤</div><?php endif?><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=ph($_SESSION['profile_csrf'])?>"><input type="hidden" name="action" value="upload_avatar"><label><?= ph(qltk_t('Ảnh đại diện')) ?><input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" required></label><p class="muted"><?= ph(qltk_t('JPG, PNG hoặc WebP; tối đa 2 MB.')) ?></p><button><?= ph(qltk_t('Cập nhật ảnh')) ?></button></form><?php if(!empty($user['avatar_path'])):?><form method="post" onsubmit="return confirm('Gỡ ảnh đại diện hiện tại?')"><input type="hidden" name="csrf" value="<?=ph($_SESSION['profile_csrf'])?>"><input type="hidden" name="action" value="remove_avatar"><button class="secondary"><?= ph(qltk_t('Gỡ ảnh')) ?></button></form><?php endif?></div></div></section>
<section class="card"><h2><?= ph(qltk_t('Đổi mật khẩu')) ?></h2><form method="post"><input type="hidden" name="csrf" value="<?=ph($_SESSION['profile_csrf'])?>"><input type="hidden" name="action" value="change_password"><label><?= ph(qltk_t('Mật khẩu hiện tại')) ?><input type="password" name="old_password" autocomplete="current-password" required></label><div class="grid"><label><?= ph(qltk_t('Mật khẩu mới')) ?><input type="password" name="new_password" minlength="12" autocomplete="new-password" required></label><label><?= ph(qltk_t('Nhập lại mật khẩu mới')) ?><input type="password" name="confirm_password" minlength="12" autocomplete="new-password" required></label></div><p class="muted"><?= ph(qltk_t('Mật khẩu mới tối thiểu 12 ký tự.')) ?></p><button><?= ph(qltk_t('Lưu mật khẩu mới')) ?></button></form></section></main></html>
