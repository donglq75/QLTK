<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
require_once __DIR__.'/qltk_i18n.php';
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
require_once __DIR__.'/app_nav.php';
require_once __DIR__.'/project_notifications_lib.php';
$userId=(int)$_SESSION['uid'];
// Populate inbox for work that was already pending before notifications were enabled.
qltk_sync_pending_review_notifications($db, $userId);
qltk_sync_pending_release_package_notifications($db, $userId);
function nc_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function nc_translate_notification(string $value):string{
    $translated=qltk_t($value);
    if($translated!==$value)return $translated;
    if(preg_match('/^Có (\\d+) hồ sơ chờ (Chủ nhiệm|Giám đốc Ban) duyệt · (.+)$/u',$value,$m)){
        return qltk_t('Có').' '.$m[1].' '.qltk_t('hồ sơ chờ').' '.qltk_t($m[2]).' '.qltk_t('duyệt').' · '.$m[3];
    }
    if(preg_match('/^Có (\\d+) nội dung cần đánh giá ảnh hưởng · (.+)$/u',$value,$m)){
        return qltk_t('Có').' '.$m[1].' '.qltk_t('nội dung cần đánh giá ảnh hưởng').' · '.$m[2];
    }
    if(strpos($value,'Gói cần hoàn thiện: ')===0)return qltk_t('Gói cần hoàn thiện: ').substr($value,strlen('Gói cần hoàn thiện: '));
    $labels=['Tổng số hồ sơ đang chờ: ','Tổng số gói/bản vẽ cần đánh giá: ','Gói: ','Phần bộ môn đang chờ bạn: ','Dự án: ','Hồ sơ: ','Phiên bản: ','Cấp duyệt: ','Kết quả: ','Ý kiến: ','Lý do: ','Người duyệt: ','Người gửi: ','Trạng thái: ','Bộ môn: '];
    $lines=preg_split('/(\\r\\n|\\n)/',$value);
    foreach($lines as &$line){
        $line=qltk_t($line);
        foreach($labels as $label)if(strpos($line,$label)===0)$line=qltk_t($label).substr($line,strlen($label));
        if(preg_match('/^… và (\\d+) hồ sơ khác$/u',$line,$m))$line='… '.qltk_t('và').' '.$m[1].' '.qltk_t('hồ sơ khác');
        if(preg_match('/^… và (\\d+) nội dung đánh giá khác$/u',$line,$m))$line='… '.qltk_t('và').' '.$m[1].' '.qltk_t('nội dung đánh giá khác');
    }
    unset($line);
    return implode("\n",$lines);
}
if(empty($_SESSION['notification_center_csrf']))$_SESSION['notification_center_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['notification_center_csrf'];$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($csrf,(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên thao tác hết hạn. Hãy tải lại trang.'));
  $id=(int)($_POST['notification_id']??0);
  if($id>0){
   $q=$db->prepare('SELECT target_url FROM project_notifications WHERE id=? AND user_id=? LIMIT 1');$q->execute([$id,$userId]);$target=$q->fetchColumn();
   if($target===false)throw new RuntimeException(qltk_t('Không tìm thấy thông báo.'));
   $db->prepare('UPDATE project_notifications SET read_at=COALESCE(read_at,NOW()) WHERE id=? AND user_id=?')->execute([$id,$userId]);
   $target=(string)$target;
   if($target!==''&&!preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:~i',$target)&&strpos($target,'/')!==0){header('Location: '.$target);exit;}
  }elseif(isset($_POST['mark_all_read'])){
   $db->prepare('UPDATE project_notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL')->execute([$userId]);
  }
 }catch(Throwable $e){$error=$e->getMessage();}
}
$filter=(string)($_GET['filter']??'all');if(!in_array($filter,['all','unread'],true))$filter='all';
$sql='SELECT n.*,p.code project_code,p.name project_name FROM project_notifications n JOIN projects p ON p.id=n.project_id WHERE n.user_id=?';
if($filter==='unread')$sql.=' AND n.read_at IS NULL';
$sql.=' ORDER BY n.created_at DESC,n.id DESC LIMIT 150';
$q=$db->prepare($sql);$q->execute([$userId]);$notifications=$q->fetchAll();
$unreadQ=$db->prepare('SELECT COUNT(*) FROM project_notifications WHERE user_id=? AND read_at IS NULL');$unreadQ->execute([$userId]);$unread=(int)$unreadQ->fetchColumn();
$eventLabels=['coordination_release'=>qltk_t('Phối hợp bộ môn'),'document_update'=>qltk_t('Cập nhật hồ sơ'),'action_required'=>qltk_t('Cần xử lý'),'review_result'=>qltk_t('Kết quả duyệt'),'external_release'=>qltk_t('Phát hành bên ngoài')];
?><!doctype html><html lang="<?=nc_h(qltk_language()==="zh"?"zh-CN":qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=nc_h(qltk_t("Thông báo"))?> · QLTK</title>
<style>
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}main{max-width:1050px;margin:22px auto;padding:0 16px}h1{margin:0 0 6px;font-size:25px}.muted{color:var(--muted)}.toolbar{display:flex;gap:9px;align-items:center;flex-wrap:wrap;margin:16px 0}.btn{border:0;border-radius:8px;padding:9px 12px;background:var(--blue);color:#fff;text-decoration:none;font-weight:bold;font-size:12px;cursor:pointer}.btn.alt{background:#eaf1f9;color:var(--blue)}.btn.active{background:#1556a2;color:#fff}.panel{background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden}.notice{padding:15px 17px;border-bottom:1px solid #e8edf3;display:flex;gap:12px;align-items:flex-start}.notice:last-child{border-bottom:0}.notice.unread{background:#f5f9ff}.dot{width:9px;height:9px;border-radius:50%;background:#2670bd;margin-top:6px;flex:none}.dot.read{background:#c5ced9}.content{flex:1;min-width:0}.title{font-weight:bold;margin-bottom:5px}.meta{font-size:12px;color:var(--muted);margin-bottom:7px}.body{line-height:1.5;white-space:pre-line;color:#40546d}.empty{padding:35px;text-align:center;color:var(--muted)}form{margin:0}.error{padding:10px;background:#fff0f0;color:#8e2525;border-radius:8px;margin:12px 0}@media(max-width:600px){main{padding:0 10px}.notice{padding:13px 11px}}
</style></head><body>
<?php qltk_render_app_nav($db,'notifications',(string)($cfg['app_name']??'QLTK'));?>
<main><h1><?=nc_h(qltk_t("Thông báo"))?></h1><p class="muted"><?=$unread?> <?=nc_h(qltk_t("thông báo chưa đọc"))?> · <?=nc_h(qltk_t("Hiển thị tối đa 150 thông báo gần nhất"))?></p>
<?php if($error!==''):?><div class="error"><?=nc_h(qltk_t($error))?></div><?php endif?>
<div class="toolbar"><a class="btn <?=$filter==='all'?'active':'alt'?>" href="notification_center.php"><?=nc_h(qltk_t("Tất cả"))?></a><a class="btn <?=$filter==='unread'?'active':'alt'?>" href="notification_center.php?filter=unread"><?=nc_h(qltk_t("Chưa đọc"))?></a>
<?php if($unread>0):?><form method="post"><input type="hidden" name="csrf" value="<?=nc_h($csrf)?>"><button class="btn alt" name="mark_all_read" value="1" type="submit"><?=nc_h(qltk_t("Đánh dấu tất cả đã đọc"))?></button></form><?php endif?></div>
<section class="panel"><?php foreach($notifications as $n):?><article class="notice <?=$n['read_at']?'':'unread'?>"><span class="dot <?=$n['read_at']?'read':''?>"></span><div class="content"><div class="title"><?=nc_h(nc_translate_notification((string)$n['title']))?></div><div class="meta"><?=nc_h($n['project_code'].' · '.$n['project_name'])?> · <?=nc_h(($eventLabels[$n['event_key']]??nc_h($n['event_key'])))?> · <?=nc_h(date('d/m/Y H:i',strtotime($n['created_at'])))?></div><div class="body"><?=nc_h(nc_translate_notification((string)$n['body']))?></div><form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?=nc_h($csrf)?>"><input type="hidden" name="notification_id" value="<?=$n['id']?>"><button class="btn alt" type="submit"><?=$n['read_at']?qltk_t('Mở nội dung liên quan'):qltk_t('Đọc và mở nội dung liên quan')?></button></form></div></article><?php endforeach?><?php if(!$notifications):?><div class="empty"><?=nc_h(qltk_t($filter==='unread'?'Không có thông báo chưa đọc.':'Chưa có thông báo nào. Khi có sự kiện liên quan đến công việc được phân công, thông báo sẽ xuất hiện tại đây.'))?></div><?php endif?></section>
</main></body></html>
