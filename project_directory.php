<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();require_once __DIR__.'/qltk_i18n.php';
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
require_once __DIR__.'/app_nav.php';
require_once __DIR__.'/notifications_lib.php';
function pdh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function pd_notification_form(array $m,int $projectId,string $csrf,array $prefs,bool $isInternal):string{
 $events=[
  'coordination_release'=>qltk_t('Gói phối hợp liên bộ môn được phát hành'),
  'document_update'=>qltk_t('Bộ môn liên quan cập nhật hồ sơ'),
  'action_required'=>qltk_t('Có hồ sơ/gói cần bạn xử lý hoặc phản hồi'),
  'review_result'=>qltk_t('Kết quả duyệt hồ sơ (duyệt/từ chối)'),
  'external_release'=>qltk_t('Gói hồ sơ phát hành ra ngoài Ban QLTK')
 ];
 ob_start();?>
 <details class="edit"><summary><?=qltk_t('Cấu hình nhận thông báo')?></summary>
 <form class="editbox" method="post" style="min-width:280px">
  <input type="hidden" name="csrf" value="<?=pdh($csrf)?>">
  <input type="hidden" name="project_id" value="<?=$projectId?>">
  <input type="hidden" name="action" value="save_notification_preferences">
  <input type="hidden" name="member_id" value="<?=$m['id']?>">
  <b><?=qltk_t('Sự kiện muốn nhận')?></b>
  <?php foreach($events as $key=>$label):?>
   <label style="display:flex;gap:7px;align-items:flex-start;margin:9px 0;font-weight:normal"><input style="width:auto;margin:1px 0 0" type="checkbox" name="events[]" value="<?=pdh($key)?>" <?=!empty($prefs[$key])?'checked':''?>> <span><?=pdh($label)?></span></label>
  <?php endforeach?>
  <hr style="border:0;border-top:1px solid var(--line);margin:10px 0">
  <b><?=qltk_t('Kênh nhận')?></b>
  <?php if($isInternal):?>
   <label style="display:flex;gap:7px;align-items:center;margin:9px 0;font-weight:normal"><input style="width:auto" type="checkbox" name="channels[]" value="in_app" <?=!empty($prefs['_channel_in_app'])?'checked':''?>> <?=qltk_t('Trong QLTK')?></label>
  <?php endif?>
  <label style="display:flex;gap:7px;align-items:center;margin:9px 0;font-weight:normal"><input style="width:auto" type="checkbox" name="channels[]" value="email" <?=!empty($prefs['_channel_email'])?'checked':''?>> <?=qltk_t('Email')?></label>
  <p class="hint"><?=qltk_t('Cấu hình áp dụng riêng cho cán bộ này trong Project hiện tại. Không làm thay đổi quyền xem hoặc quyền xử lý hồ sơ.')?></p>
  <button type="submit"><?=qltk_t('Lưu cấu hình')?></button>
 </form></details>
 <?php return (string)ob_get_clean();
}
function pd_event(PDO $db,int $projectId,int $userId,string $key,string $detail):void{
 $q=$db->prepare('INSERT INTO project_directory_events(project_id,contact_id,event_key,actor_id,details) VALUES(?,NULL,?,?,?)');
 $q->execute([$projectId,$key,$userId,$detail]);
}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$roleQ=$db->prepare("SELECT role_key,project_id FROM project_user_roles WHERE user_id=? AND active=1 AND role_key IN ('project_lead','specialist','director')");
$roleQ->execute([$userId]);$roleRows=$roleQ->fetchAll();
$leadProjectIds=[];$specialistProjectIds=[];$isDirector=false;
foreach($roleRows as $rr){
 if($rr['role_key']==='project_lead'&&$rr['project_id']!==null)$leadProjectIds[]=(int)$rr['project_id'];
 if($rr['role_key']==='specialist'&&$rr['project_id']!==null)$specialistProjectIds[]=(int)$rr['project_id'];
 if($rr['role_key']==='director'&&$rr['project_id']===null)$isDirector=true;
}
$leadProjectIds=array_values(array_unique($leadProjectIds));
$specialistProjectIds=array_values(array_unique($specialistProjectIds));
$visibleProjectIds=array_values(array_unique(array_merge($leadProjectIds,$specialistProjectIds)));
$canViewAllProjects=$isAdmin||$isDirector;
if(!$canViewAllProjects&&!$visibleProjectIds){http_response_code(403);exit(qltk_t('Bạn chưa được phân công Project để xem Project Directory.'));}
$projectId=(int)($_GET['project_id']??$_POST['project_id']??0);
$error='';$notice=(string)($_SESSION['project_directory_notice']??'');unset($_SESSION['project_directory_notice']);
if(empty($_SESSION['project_directory_csrf']))$_SESSION['project_directory_csrf']=bin2hex(random_bytes(32));
$csrf=$_SESSION['project_directory_csrf'];
if($canViewAllProjects){$projects=$db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();}
else{
 $marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));
 $q=$db->prepare('SELECT id,code,name FROM projects WHERE id IN ('.$marks.') AND archived_at IS NULL ORDER BY name');$q->execute($visibleProjectIds);$projects=$q->fetchAll();
}
if(!$projectId&&$projects)$projectId=(int)$projects[0]['id'];
$selectedProject=null;foreach($projects as $p)if((int)$p['id']===$projectId)$selectedProject=$p;
if($projectId&&!$selectedProject){http_response_code(403);exit(qltk_t('Project không thuộc phạm vi quản lý của bạn.'));}
$canManageSelected=$isAdmin||($projectId>0&&in_array($projectId,$leadProjectIds,true));
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!$canManageSelected)throw new RuntimeException(qltk_t('CV và GĐB chỉ có quyền xem Project Directory; thao tác cập nhật do Admin/CNDA thực hiện.'));
  if(!hash_equals($csrf,(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  if(!$selectedProject)throw new RuntimeException(qltk_t('Hãy chọn Project trước khi cập nhật.'));
  $action=(string)($_POST['action']??'');
  if($action==='add_unit'){
   $name=trim((string)($_POST['unit_name']??''));
   if($name===''||mb_strlen($name)>200)throw new RuntimeException(qltk_t('Tên Ban/Phòng không được để trống và tối đa 200 ký tự.'));
   $q=$db->prepare("INSERT INTO project_directory_units(project_id,unit_name,unit_kind,sort_order,active,created_by,updated_by) VALUES(?,?,'external',100,1,?,?)");
   $q->execute([$projectId,$name,$userId,$userId]);
   pd_event($db,$projectId,$userId,'unit_created',qltk_t('Thêm Ban/Phòng: ').$name);
   $_SESSION['project_directory_notice']=qltk_t('Đã thêm Ban/Phòng').' '.$name.'.';header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  if($action==='save_external_member'){
   $memberId=(int)($_POST['member_id']??0);$unitId=(int)($_POST['unit_id']??0);
   $name=trim((string)($_POST['display_name']??''));$email=strtolower(trim((string)($_POST['email']??'')));
   $phone=trim((string)($_POST['phone']??''));$title=trim((string)($_POST['role_title']??''));$notes=trim((string)($_POST['notes']??''));
   $q=$db->prepare("SELECT id,unit_name FROM project_directory_units WHERE id=? AND project_id=? AND unit_kind='external' AND active=1");
   $q->execute([$unitId,$projectId]);$unit=$q->fetch();
   if(!$unit)throw new RuntimeException(qltk_t('Ban/Phòng không hợp lệ hoặc đã ngừng hoạt động.'));
   if($name===''||mb_strlen($name)>200)throw new RuntimeException(qltk_t('Họ tên không được để trống.'));
   if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException(qltk_t('Cần nhập email hợp lệ cho cán bộ.'));
   if($memberId){
    $q=$db->prepare('SELECT id FROM project_directory_members WHERE id=? AND project_id=? AND unit_id=? AND user_id IS NULL');
    $q->execute([$memberId,$projectId,$unitId]);if(!$q->fetchColumn())throw new RuntimeException(qltk_t('Không tìm thấy cán bộ cần cập nhật.'));
    $q=$db->prepare('UPDATE project_directory_members SET display_name=?,email=?,phone=?,role_title=?,notes=?,active=1,updated_by=? WHERE id=? AND project_id=?');
    $q->execute([$name,$email,$phone,$title,$notes,$userId,$memberId,$projectId]);
    pd_event($db,$projectId,$userId,'member_updated',qltk_t('Cập nhật cán bộ ').$name.' · '.$unit['unit_name']);
    $msg=qltk_t('Đã cập nhật thông tin ').$name.'.';
   }else{
    $q=$db->prepare('INSERT INTO project_directory_members(project_id,unit_id,user_id,display_name,email,phone,role_title,notes,active,created_by,updated_by) VALUES(?,?,NULL,?,?,?,?,?,1,?,?)');
    $q->execute([$projectId,$unitId,$name,$email,$phone,$title,$notes,$userId,$userId]);
    pd_event($db,$projectId,$userId,'member_created',qltk_t('Thêm cán bộ ').$name.' · '.$unit['unit_name']);
    $msg=qltk_t('Đã thêm cán bộ ').$name.'.';
   }
   $_SESSION['project_directory_notice']=$msg;header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  if($action==='save_internal_phone'){
   $memberId=(int)($_POST['member_id']??0);$phone=trim((string)($_POST['phone']??''));
   $q=$db->prepare("SELECT m.id,u.name FROM project_directory_members m JOIN users u ON u.id=m.user_id WHERE m.id=? AND m.project_id=? AND m.unit_id IN (SELECT id FROM project_directory_units WHERE project_id=? AND unit_kind='internal') AND u.active=1");
   $q->execute([$memberId,$projectId,$projectId]);$m=$q->fetch();if(!$m)throw new RuntimeException(qltk_t('Không tìm thấy thành viên Ban QLTK.'));
   $db->prepare('UPDATE project_directory_members SET phone=?,updated_by=? WHERE id=? AND project_id=?')->execute([$phone,$userId,$memberId,$projectId]);
   pd_event($db,$projectId,$userId,'member_updated',qltk_t('Cập nhật số điện thoại thành viên Ban QLTK: ').$m['name']);
   $_SESSION['project_directory_notice']=qltk_t('Đã cập nhật số điện thoại.');header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  if($action==='save_notification_preferences'){
   $memberId=(int)($_POST['member_id']??0);
   $q=$db->prepare("SELECT m.id,m.user_id,m.email,m.display_name,u.unit_kind FROM project_directory_members m JOIN project_directory_units u ON u.id=m.unit_id AND u.project_id=m.project_id WHERE m.id=? AND m.project_id=? AND m.active=1 AND u.active=1");
   $q->execute([$memberId,$projectId]);$member=$q->fetch();
   if(!$member)throw new RuntimeException(qltk_t('Không tìm thấy cán bộ đang hoạt động trong Project này.'));
   $allowedEvents=['coordination_release','document_update','action_required','review_result','external_release'];
   $events=array_values(array_unique(array_intersect($allowedEvents,array_map('strval',(array)($_POST['events']??[])))));
   $allowedChannels=$member['user_id']!==null?['in_app','email']:['email'];
   $channels=array_values(array_unique(array_intersect($allowedChannels,array_map('strval',(array)($_POST['channels']??[])))));
   if(in_array('email',$channels,true)&&!filter_var((string)$member['email'],FILTER_VALIDATE_EMAIL)){
    throw new RuntimeException(qltk_t('Cán bộ này chưa có email hợp lệ để nhận thông báo.'));
   }
   $db->beginTransaction();
   try{
    $db->prepare('DELETE FROM project_notification_preferences WHERE project_id=? AND member_id=?')->execute([$projectId,$memberId]);
    if($events&&$channels){
     $ins=$db->prepare('INSERT INTO project_notification_preferences(project_id,member_id,event_key,channel_key,enabled,created_by,updated_by) VALUES(?,?,?,?,1,?,?)');
     foreach($events as $event)foreach($channels as $channel)$ins->execute([$projectId,$memberId,$event,$channel,$userId,$userId]);
    }
    $db->commit();
   }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
   pd_event($db,$projectId,$userId,'notification_preferences_updated',qltk_t('Cập nhật cấu hình thông báo cho ').$member['display_name']);
   $backlogSent=0;
   if((int)($member['user_id']??0)>0 && in_array('action_required',$events,true) && in_array('email',$channels,true)){
    try{$backlogSent=qltk_notify_pending_review_backlog($db,$projectId,(int)$member['user_id']);}
    catch(Throwable $mailError){error_log('[QLTK_EMAIL_BACKLOG_TRIGGER] '.$mailError->getMessage());}
   }
   $_SESSION['project_directory_notice']=qltk_t('Đã lưu cấu hình thông báo cho').' '.$member['display_name'].'.'.($backlogSent?' '.qltk_t('Đã gửi bổ sung').' '.$backlogSent.' '.qltk_t('email hồ sơ đang chờ duyệt.'):'');
   header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  if($action==='deactivate_member'){
   $memberId=(int)($_POST['member_id']??0);
   $q=$db->prepare('SELECT display_name FROM project_directory_members WHERE id=? AND project_id=? AND user_id IS NULL');$q->execute([$memberId,$projectId]);$m=$q->fetch();
   if(!$m)throw new RuntimeException(qltk_t('Chỉ có thể ngừng cán bộ liên hệ bên ngoài tại đây.'));
   $db->prepare('UPDATE project_directory_members SET active=0,updated_by=? WHERE id=? AND project_id=?')->execute([$userId,$memberId,$projectId]);
   pd_event($db,$projectId,$userId,'member_deactivated',qltk_t('Ngừng sử dụng cán bộ: ').$m['display_name']);
   $_SESSION['project_directory_notice']=qltk_t('Đã ngừng sử dụng cán bộ; lịch sử vẫn được giữ lại.');header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  if($action==='deactivate_unit'){
   $unitId=(int)($_POST['unit_id']??0);
   $q=$db->prepare("SELECT unit_name FROM project_directory_units WHERE id=? AND project_id=? AND unit_kind='external'");$q->execute([$unitId,$projectId]);$unit=$q->fetch();
   if(!$unit)throw new RuntimeException(qltk_t('Không tìm thấy Ban/Phòng.'));
   $db->prepare('UPDATE project_directory_units SET active=0,updated_by=? WHERE id=? AND project_id=?')->execute([$userId,$unitId,$projectId]);
   pd_event($db,$projectId,$userId,'unit_deactivated',qltk_t('Ngừng sử dụng Ban/Phòng: ').$unit['unit_name']);
   $_SESSION['project_directory_notice']=qltk_t('Đã ngừng Ban/Phòng').' '.$unit['unit_name'].qltk_t('; dữ liệu cán bộ được giữ lại.');header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  throw new RuntimeException(qltk_t('Thao tác không hợp lệ.'));
 }catch(Throwable $e){$error=$e instanceof PDOException?qltk_t('Không lưu được. Có thể email đã tồn tại trong Ban/Phòng này hoặc migration v23 chưa chạy.'):$e->getMessage();}
}
if($selectedProject){
 // Ban QLTK members are sourced from existing account/role assignments, never duplicated as separate accounts.
 $q=$db->prepare("SELECT id FROM project_directory_units WHERE project_id=? AND unit_kind='internal' AND unit_name='Ban QLTK' LIMIT 1");$q->execute([$projectId]);$internalUnitId=(int)$q->fetchColumn();
 if(!$internalUnitId&&$canManageSelected){
  $db->prepare("INSERT INTO project_directory_units(project_id,unit_name,unit_kind,sort_order,active,created_by,updated_by) VALUES(?,'Ban QLTK','internal',20,1,?,?)")->execute([$projectId,$userId,$userId]);
  $internalUnitId=(int)$db->lastInsertId();
 }
 if($internalUnitId&&$canManageSelected){
  $q=$db->prepare("SELECT DISTINCT u.id,u.name,u.email FROM project_user_roles r JOIN users u ON u.id=r.user_id WHERE u.active=1 AND r.active=1 AND r.role_key IN ('director','project_lead','specialist') AND (r.project_id=? OR (r.role_key='director' AND r.project_id IS NULL))");
  $q->execute([$projectId]);$assignedUsers=$q->fetchAll();
  $sync=$db->prepare("INSERT INTO project_directory_members(project_id,unit_id,user_id,display_name,email,active,created_by,updated_by) VALUES(?,?,?,?,?,1,?,?) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),email=VALUES(email),active=1,updated_by=VALUES(updated_by)");
  foreach($assignedUsers as $a){$sync->execute([$projectId,$internalUnitId,(int)$a['id'],$a['name'],$a['email'],$userId,$userId]);}
 }
 $q=$db->prepare("SELECT id,unit_name,unit_kind,sort_order,active FROM project_directory_units WHERE project_id=? ORDER BY sort_order,unit_name,id");$q->execute([$projectId]);$units=$q->fetchAll();
 $membersByUnit=[];
 foreach($units as $unit){
  if($unit['unit_kind']==='internal'){
   $q=$db->prepare("SELECT m.id,m.user_id,m.phone,m.active,u.name display_name,u.email,u.active user_active FROM project_directory_members m JOIN users u ON u.id=m.user_id WHERE m.project_id=? AND m.unit_id=? ORDER BY u.name");
   $q->execute([$projectId,$unit['id']]);$rows=$q->fetchAll();
   foreach($rows as &$row){
    $rq=$db->prepare("SELECT r.role_key,d.code discipline_code FROM project_user_roles r LEFT JOIN disciplines d ON d.id=r.discipline_id WHERE r.user_id=? AND r.active=1 AND (r.project_id=? OR (r.role_key='director' AND r.project_id IS NULL)) ORDER BY r.role_key,d.code");
    $rq->execute([$row['user_id'],$projectId]);$assign=$rq->fetchAll();
    $roleLabels=[];$disciplineLabels=[];
    foreach($assign as $as){
     $roleLabels[$as['role_key']]=['director'=>'GĐB','project_lead'=>'CN','specialist'=>'CV'][$as['role_key']]??$as['role_key'];
     if($as['role_key']==='specialist'&&!empty($as['discipline_code']))$disciplineLabels[$as['discipline_code']]=$as['discipline_code'];
    }
    $row['role_text']=implode(', ',array_values($roleLabels));$row['discipline_text']=implode(', ',array_keys($disciplineLabels));
    $row['active']=(int)$row['active']&&(int)$row['user_active'];
   }unset($row);
   $membersByUnit[(int)$unit['id']]=$rows;
  }else{
   $q=$db->prepare('SELECT id,display_name,email,phone,role_title,notes,active FROM project_directory_members WHERE project_id=? AND unit_id=? AND user_id IS NULL ORDER BY display_name,id');
   $q->execute([$projectId,$unit['id']]);$membersByUnit[(int)$unit['id']]=$q->fetchAll();
  }
 }
}
$notificationPrefs=[];
if($selectedProject){
 $q=$db->prepare('SELECT member_id,event_key,channel_key FROM project_notification_preferences WHERE project_id=? AND enabled=1');
 $q->execute([$projectId]);
 foreach($q->fetchAll() as $pref){
  $mid=(int)$pref['member_id'];
  if(!isset($notificationPrefs[$mid]))$notificationPrefs[$mid]=[];
  $notificationPrefs[$mid][$pref['event_key']]=true;
  $notificationPrefs[$mid]['_channel_'.$pref['channel_key']]=true;
 }
}
?><!doctype html><html lang="<?=pdh(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Project Directory · QLTK')?></title>
<style>
.directory-readonly .top-grid form,.directory-readonly .unit-head form,.directory-readonly td form,.directory-readonly td details.edit,.directory-readonly .unit>div:last-child{display:none!important}
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}main{max-width:1320px;margin:22px auto;padding:0 16px}h1{margin:0 0 7px;font-size:25px}h2{font-size:18px;margin:0}.muted{color:var(--muted)}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:16px;margin:14px 0}.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.grow{flex:1;min-width:220px}label{display:block;font-size:12px;font-weight:bold;margin-bottom:6px;color:#40546d}input,select{width:100%;padding:9px;border:1px solid #cbd6e3;border-radius:7px;background:#fff;color:var(--ink);font:14px Arial}.field{min-width:160px;flex:1}.btn,button{display:inline-block;border:0;border-radius:7px;padding:9px 12px;background:var(--blue);color:#fff;text-decoration:none;font-weight:bold;font-size:12px;cursor:pointer}.btn.secondary{background:#edf3fa;color:var(--blue)}.btn.danger,button.danger{background:#8b3434}.notice,.error{padding:11px;border-radius:8px;margin:12px 0}.notice{background:#eef6ff;border:1px solid #d2e4fa}.error{background:#fff0f0;color:#8e2525}.unit{background:#fff;border:1px solid var(--line);border-radius:12px;margin:14px 0;overflow:hidden}.unit-head{padding:13px 15px;background:#f8fafd;border-bottom:1px solid var(--line);display:flex;gap:10px;align-items:center;flex-wrap:wrap}.unit-head h2{flex:1}.kind{font-size:11px;padding:4px 8px;border-radius:20px;background:#e9f1fb;color:#31577f;font-weight:bold}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:940px}th,td{text-align:left;padding:10px 9px;border-bottom:1px solid #e8edf3;vertical-align:middle}th{background:#fff;color:#5b6d82;font-size:11px;text-transform:uppercase;white-space:nowrap}td{font-size:13px}tr:last-child td{border-bottom:0}.person{font-weight:bold}.sub{font-size:11px;color:var(--muted);margin-top:4px}.pill{display:inline-block;padding:4px 7px;border-radius:15px;background:#eef3f8;color:#40546d;font-size:11px}.inactive{opacity:.55}.inline-form{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.inline-form input{min-width:130px}.empty{padding:22px;text-align:center;color:var(--muted)}details.edit{min-width:180px}details.edit summary{color:var(--blue);cursor:pointer;font-size:12px;font-weight:bold}.editbox{padding:10px;background:#f8fafd;border:1px solid var(--line);border-radius:8px;min-width:260px}.editbox .field{margin:8px 0}.hint{font-size:12px;line-height:1.5;color:var(--muted)}.top-grid{display:grid;grid-template-columns:minmax(240px,1fr) minmax(280px,1.5fr);gap:12px}@media(max-width:700px){main{padding:0 9px;margin:14px auto}.card{padding:12px}.top-grid{grid-template-columns:1fr}.unit-head{padding:11px}}
</style></head><body class="<?=!$canManageSelected?'directory-readonly':''?>">
<?php qltk_render_app_nav($db,'directory',(string)($cfg['app_name']??'QLTK')); ?>
<main><h1>Project Directory</h1><p class="muted"><?=qltk_t('Danh sách đầu mối theo từng Ban/Phòng của Project. Thành viên Ban QLTK lấy trực tiếp từ tài khoản và phân công hiện có; các Ban/Phòng bên ngoài quản lý như danh bạ dự án.')?><?php if(!$canManageSelected):?> <b><?=qltk_t('Chế độ xem:')?></b> <?=qltk_t('CV/GĐB chỉ tra cứu; quyền cập nhật thuộc Admin/CNDA.')?><?php endif?></p>
<?php if($notice):?><div class="notice"><?=pdh(qltk_t($notice))?></div><?php endif?><?php if($error):?><div class="error"><?=pdh($error)?></div><?php endif?>
<?php if(!$projects):?><div class="card empty"><?=qltk_t('Chưa có Project được phân công quản lý.')?></div><?php else:?>
<div class="card"><form method="get" class="row project-select-form"><div class="grow"><label for="project_id"><?=qltk_t('Project đang quản lý')?></label><select id="project_id" name="project_id"><?php foreach($projects as $p):?><option value="<?=pdh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=pdh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><button type="submit"><?=qltk_t('Mở Project')?></button></form></div>
<?php if($selectedProject):?>
<div class="card"><div class="top-grid">
<div><b><?=pdh($selectedProject['code'].' · '.$selectedProject['name'])?></b><p class="hint"><?=qltk_t('Mỗi người một dòng. Thông tin vai trò và bộ môn của Ban QLTK được lấy từ phân quyền hiện hữu, không tạo thêm tài khoản hoặc phân quyền trùng lặp.')?></p></div>
<form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?=pdh($csrf)?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="add_unit"><div class="field"><label><?=qltk_t('Thêm Ban/Phòng')?></label><input name="unit_name" required maxlength="200" placeholder="<?=qltk_t('Tên Ban/Phòng mới')?>"></div><button type="submit"><?=qltk_t('+ Thêm Ban/Phòng')?></button></form>
</div></div>
<?php foreach($units as $unit):$unitMembers=$membersByUnit[(int)$unit['id']]??[];?>
<section class="unit">
<div class="unit-head"><h2><?=pdh($unit['unit_name'])?></h2><span class="kind"><?=$unit['unit_kind']==='internal'?qltk_t('NỘI BỘ QLTK'):qltk_t('ĐẦU MỐI BÊN NGOÀI')?></span><span class="pill"><?=count($unitMembers)?> <?=qltk_t('cán bộ')?></span>
<?php if($unit['unit_kind']==='internal'):?><a class="btn secondary" href="user_management.php"> <?=qltk_t('Quản lý tài khoản & phân vai')?></a><?php elseif((int)$unit['active']):?><form method="post" onsubmit="return confirm('<?=qltk_t('Ngừng sử dụng Ban/Phòng này? Dữ liệu cán bộ và lịch sử sẽ được giữ lại.')?>')"><input type="hidden" name="csrf" value="<?=pdh($csrf)?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="deactivate_unit"><input type="hidden" name="unit_id" value="<?=$unit['id']?>"><button class="danger" type="submit"> <?=qltk_t('Ngừng Ban/Phòng')?></button></form><?php else:?><span class="pill"> <?=qltk_t('Đã ngừng hoạt động')?></span><?php endif?></div>
<div class="table-wrap"><table><thead><tr><th style="width:40px">STT</th><th><?=qltk_t('Chức vụ / vai trò')?></th><th><?=qltk_t('Họ tên')?></th><th><?=qltk_t('Điện thoại')?></th><th>Email</th><th><?=qltk_t('Bộ môn phụ trách')?></th><th><?=qltk_t('Thông báo')?></th><th><?=qltk_t('Thao tác')?></th></tr></thead><tbody>
<?php foreach($unitMembers as $i=>$m):?><tr class="<?=$m['active']?'':'inactive'?>"><td><?=($i+1)?></td>
<?php if($unit['unit_kind']==='internal'):?>
<td><span class="pill"><?=pdh($m['role_text']?:qltk_t('Chưa phân vai'))?></span></td><td><div class="person"><?=pdh($m['display_name'])?></div></td><td><?=pdh($m['phone']?:'—')?></td><td><?=pdh($m['email'])?></td><td><?=pdh($m['discipline_text']?:'—')?></td><td><?=pd_notification_form($m,$projectId,$csrf,$notificationPrefs[(int)$m['id']]??[],$unit['unit_kind']==='internal')?></td><td><details class="edit"><summary><?=qltk_t('Sửa điện thoại')?></summary><form class="editbox" method="post"><input type="hidden" name="csrf" value="<?=pdh($csrf)?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="save_internal_phone"><input type="hidden" name="member_id" value="<?=$m['id']?>"><div class="field"><label><?=qltk_t('Số điện thoại')?></label><input name="phone" value="<?=pdh($m['phone'])?>" maxlength="40" placeholder="09xxxxxxxx"></div><button type="submit"><?=qltk_t('Lưu')?></button></form></details></td>
<?php else:?>
<td><?=pdh($m['role_title']?:'—')?></td><td><div class="person"><?=pdh($m['display_name'])?></div></td><td><?=pdh($m['phone']?:'—')?></td><td><?=pdh($m['email'])?></td><td>—</td><td><?=pd_notification_form($m,$projectId,$csrf,$notificationPrefs[(int)$m['id']]??[],$unit['unit_kind']==='internal')?></td><td><details class="edit"><summary><?=qltk_t('Sửa thông tin')?></summary><form class="editbox" method="post"><input type="hidden" name="csrf" value="<?=pdh($csrf)?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="save_external_member"><input type="hidden" name="unit_id" value="<?=$unit['id']?>"><input type="hidden" name="member_id" value="<?=$m['id']?>"><div class="field"><label><?=qltk_t('Họ tên')?></label><input name="display_name" required value="<?=pdh($m['display_name'])?>"></div><div class="field"><label><?=qltk_t('Chức vụ / vai trò')?></label><input name="role_title" value="<?=pdh($m['role_title'])?>"></div><div class="field"><label><?=qltk_t('Điện thoại')?></label><input name="phone" value="<?=pdh($m['phone'])?>"></div><div class="field"><label>Email</label><input type="email" name="email" required value="<?=pdh($m['email'])?>"></div><div class="field"><label><?=qltk_t('Ghi chú')?></label><input name="notes" value="<?=pdh($m['notes'])?>"></div><button type="submit"><?=qltk_t('Lưu thay đổi')?></button></form></details>
<?php if($m['active']):?><form method="post" style="margin-top:6px" onsubmit="return confirm('<?=qltk_t('Ngừng sử dụng cán bộ này?')?>')"><input type="hidden" name="csrf" value="<?=pdh($csrf)?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="deactivate_member"><input type="hidden" name="member_id" value="<?=$m['id']?>"><button class="danger" type="submit"> <?=qltk_t('Ngừng')?></button></form><?php else:?><span class="pill"> <?=qltk_t('Đã ngừng')?></span><?php endif?></td>
<?php endif?></tr><?php endforeach?>
<?php if(!$unitMembers):?><tr><td colspan="8" class="empty"><?=$unit['unit_kind']==='internal'?qltk_t('Chưa có thành viên được phân công vào Project.'):qltk_t('Chưa có cán bộ trong Ban/Phòng này.')?></td></tr><?php endif?>
</tbody></table></div>
<?php if($unit['unit_kind']==='external'&&(int)$unit['active']):?><div style="padding:12px 14px;border-top:1px solid var(--line)"><details><summary style="cursor:pointer;color:var(--blue);font-weight:bold"> <?=qltk_t('+ Thêm cán bộ')?></summary><form method="post" class="inline-form" style="margin-top:12px"><input type="hidden" name="csrf" value="<?=pdh($csrf)?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="save_external_member"><input type="hidden" name="unit_id" value="<?=$unit['id']?>"><div class="field"><label><?=qltk_t('Chức vụ / vai trò')?></label><input name="role_title" placeholder="Project Director"></div><div class="field"><label><?=qltk_t('Họ tên')?></label><input name="display_name" required placeholder="<?=qltk_t('Họ và tên')?>"></div><div class="field"><label><?=qltk_t('Điện thoại')?></label><input name="phone" placeholder="09xxxxxxxx"></div><div class="field"><label>Email</label><input type="email" name="email" required placeholder="name@company.com"></div><button type="submit"><?=qltk_t('Lưu cán bộ')?></button></form></details></div><?php endif?>
</section>
<?php endforeach?>
<?php endif?>
<?php endif?></main></body></html>
