<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit('Chưa cấu hình QLTK.');}
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
require_once __DIR__.'/app_nav.php';
function pdh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function pd_csrf():string{if(empty($_SESSION['project_directory_csrf']))$_SESSION['project_directory_csrf']=bin2hex(random_bytes(32));return $_SESSION['project_directory_csrf'];}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$roleQ=$db->prepare("SELECT project_id FROM project_user_roles WHERE user_id=? AND role_key='project_lead' AND active=1 AND project_id IS NOT NULL");
$roleQ->execute([$userId]);$leadProjectIds=array_values(array_unique(array_map('intval',$roleQ->fetchAll(PDO::FETCH_COLUMN))));
if(!$isAdmin&&!$leadProjectIds){http_response_code(403);exit('Chỉ Admin hoặc Chủ nhiệm dự án được quản lý Project Directory.');}
$projectId=(int)($_GET['project_id']??$_POST['project_id']??0);
$error='';$notice='';
$allowedTypes=['shared_mailbox','authorized_person','additional_cc'];
$typeLabels=['shared_mailbox'=>'Email chung của Ban/đơn vị (To)','authorized_person'=>'Cán bộ được phân quyền (CC)','additional_cc'=>'Người nhận CC bổ sung'];
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['project_directory_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn. Hãy tải lại trang.');
  if(!$isAdmin&&!in_array($projectId,$leadProjectIds,true))throw new RuntimeException('Bạn không được quản lý Project này.');
  $action=(string)($_POST['action']??'');
  if($action==='save_contact'){
   $id=(int)($_POST['contact_id']??0);$party=trim((string)($_POST['party_name']??''));$type=(string)($_POST['contact_type']??'');
   $name=trim((string)($_POST['display_name']??''));$email=strtolower(trim((string)($_POST['email']??'')));
   $title=trim((string)($_POST['role_title']??''));$notes=trim((string)($_POST['notes']??''));
   $receive=isset($_POST['receive_default'])?1:0;$active=isset($_POST['active'])?1:0;
   if($party===''||!in_array($type,$allowedTypes,true)||!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Hãy nhập tên Ban/đơn vị, loại liên hệ và email hợp lệ.');
   if($type==='shared_mailbox'&&$name==='')$name='Hộp thư chung '.$party;
   if($type!=='shared_mailbox'&&$name==='')throw new RuntimeException('Cán bộ nhận CC cần có họ tên hiển thị.');
   if($id){
    $q=$db->prepare('SELECT id FROM project_directory_contacts WHERE id=? AND project_id=?');$q->execute([$id,$projectId]);if(!$q->fetchColumn())throw new RuntimeException('Không tìm thấy liên hệ trong Project này.');
    $db->prepare('UPDATE project_directory_contacts SET party_name=?,contact_type=?,display_name=?,email=?,role_title=?,receive_default=?,active=?,notes=?,updated_by=? WHERE id=? AND project_id=?')
      ->execute([$party,$type,$name,$email,$title,$receive,$active,$notes,$userId,$id,$projectId]);
    $event='updated';$detail='Cập nhật liên hệ: '.$party.' · '.$name.' · '.$email;
   }else{
    $db->prepare('INSERT INTO project_directory_contacts(project_id,party_name,contact_type,display_name,email,role_title,receive_default,active,notes,created_by,updated_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
      ->execute([$projectId,$party,$type,$name,$email,$title,$receive,$active,$notes,$userId,$userId]);
    $id=(int)$db->lastInsertId();$event='created';$detail='Thêm liên hệ: '.$party.' · '.$name.' · '.$email;
   }
   $db->prepare('INSERT INTO project_directory_events(project_id,contact_id,event_key,actor_id,details) VALUES(?,?,?,?,?)')->execute([$projectId,$id,$event,$userId,$detail]);
   $_SESSION['project_directory_notice']='Đã lưu liên hệ vào Project Directory.';
   header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  if($action==='deactivate_contact'){
   $id=(int)($_POST['contact_id']??0);$q=$db->prepare('SELECT party_name,display_name,email FROM project_directory_contacts WHERE id=? AND project_id=?');$q->execute([$id,$projectId]);$contact=$q->fetch();
   if(!$contact)throw new RuntimeException('Không tìm thấy liên hệ.');
   $db->prepare('UPDATE project_directory_contacts SET active=0,updated_by=? WHERE id=? AND project_id=?')->execute([$userId,$id,$projectId]);
   $db->prepare('INSERT INTO project_directory_events(project_id,contact_id,event_key,actor_id,details) VALUES(?,?,\'deactivated\',?,?)')->execute([$projectId,$id,$userId,'Ngừng sử dụng liên hệ: '.$contact['party_name'].' · '.$contact['display_name'].' · '.$contact['email']]);
   $_SESSION['project_directory_notice']='Đã ngừng sử dụng liên hệ. Dữ liệu lịch sử vẫn được giữ lại.';
   header('Location: project_directory.php?project_id='.$projectId);exit;
  }
  throw new RuntimeException('Thao tác không hợp lệ.');
 }catch(Throwable $e){$error=$e->getMessage();}
}
$notice=(string)($_SESSION['project_directory_notice']??'');unset($_SESSION['project_directory_notice']);
if($isAdmin){$projects=$db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();}
else{$marks=implode(',',array_fill(0,count($leadProjectIds),'?'));$q=$db->prepare('SELECT id,code,name FROM projects WHERE id IN ('.$marks.') ORDER BY name');$q->execute($leadProjectIds);$projects=$q->fetchAll();}
if(!$projectId&&$projects)$projectId=(int)$projects[0]['id'];
$selectedProject=null;foreach($projects as $p)if((int)$p['id']===$projectId)$selectedProject=$p;
if($projectId&&!$selectedProject){http_response_code(403);exit('Project không thuộc phạm vi quản lý của bạn.');}
$contacts=[];
if($selectedProject){$q=$db->prepare('SELECT c.*,u.name updated_by_name FROM project_directory_contacts c LEFT JOIN users u ON u.id=c.updated_by WHERE c.project_id=? ORDER BY c.party_name,c.contact_type,c.display_name,c.id');$q->execute([$projectId]);$contacts=$q->fetchAll();}
?><!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Project Directory · QLTK</title>
<style>
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}main{max-width:1200px;margin:22px auto;padding:0 16px}h1{margin:0 0 8px}h2{font-size:18px;margin:0 0 12px}.muted{color:var(--muted)}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:16px;margin:14px 0}.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.grow{flex:1;min-width:220px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.field{margin:9px 0}label{display:block;font-size:12px;font-weight:bold;margin-bottom:6px;color:#40546d}input,select,textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:8px;background:#fff;color:var(--ink);font:14px Arial}textarea{min-height:65px}.btn,button{display:inline-block;border:0;border-radius:8px;padding:10px 13px;background:var(--blue);color:#fff;text-decoration:none;font-weight:bold;font-size:13px;cursor:pointer}.btn.secondary{background:#edf3fa;color:var(--blue)}.btn.danger{background:#8b3434}.notice,.error{padding:11px;border-radius:8px;margin:12px 0}.notice{background:#eef6ff;border:1px solid #d2e4fa}.error{background:#fff0f0;color:#8e2525}.contact{border:1px solid var(--line);border-radius:10px;padding:13px;margin:10px 0;background:#fff}.tag{display:inline-block;padding:4px 8px;border-radius:20px;background:#edf3fa;color:#31577f;font-size:11px;font-weight:bold}.small{font-size:12px}.inactive{opacity:.65;background:#f7f8fa}.check{display:flex;align-items:center;gap:8px;font-size:13px}.check input{width:auto}.empty{padding:25px;text-align:center;color:var(--muted);border:1px dashed #bdc9d8;border-radius:10px;background:#fff}@media(max-width:650px){main{padding:0 10px}.grid{grid-template-columns:1fr}.card{padding:13px}}
</style></head><body>
<?php qltk_render_app_nav($db,'directory',(string)($cfg['app_name']??'QLTK')); ?>
<main><h1>Project Directory</h1><p class="muted">Danh bạ đầu mối theo từng dự án. Email chung của Ban/đơn vị được dùng làm người nhận chính (To); cán bộ được phân quyền theo dự án được đưa vào CC mặc định. Danh sách sẽ được chụp lại tại thời điểm phân phối để giữ nguyên lịch sử người nhận.</p>
<?php if($notice):?><div class="notice"><?=pdh($notice)?></div><?php endif?><?php if($error):?><div class="error"><?=pdh($error)?></div><?php endif?>
<?php if(!$projects):?><div class="empty">Chưa có Project được phân công quản lý.</div><?php else:?>
<form class="card" method="get"><div class="row"><div class="grow"><label for="project_id">Project</label><select id="project_id" name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=pdh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=pdh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><button class="btn secondary" type="submit">Mở Project</button></div></form>
<?php if($selectedProject):?>
<section class="card"><h2>Thêm đầu mối liên hệ</h2><form method="post"><input type="hidden" name="csrf" value="<?=pdh(pd_csrf())?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="save_contact">
<div class="grid"><div class="field"><label>Ban/đơn vị</label><input name="party_name" required placeholder="Ví dụ: Ban QLXD"></div><div class="field"><label>Loại liên hệ</label><select name="contact_type"><?php foreach($typeLabels as $k=>$v):?><option value="<?=pdh($k)?>"><?=pdh($v)?></option><?php endforeach?></select></div>
<div class="field"><label>Họ tên / tên hiển thị</label><input name="display_name" placeholder="Ví dụ: Nguyễn Văn A hoặc Hộp thư chung Ban QLXD"></div><div class="field"><label>Email</label><input type="email" name="email" required placeholder="banqlxd@ezc.vn"></div>
<div class="field"><label>Chức vụ / vai trò trong dự án</label><input name="role_title" placeholder="Ví dụ: Cán bộ phụ trách kết cấu"></div><div class="field"><label>Ghi chú</label><input name="notes" placeholder="Phạm vi phụ trách, lưu ý..."></div></div>
<div class="row"><label class="check"><input type="checkbox" name="receive_default" checked> Đưa vào danh sách nhận mặc định</label><label class="check"><input type="checkbox" name="active" checked> Đang hoạt động</label></div><p class="small muted">Email chung được đề xuất ở To; cán bộ được phân quyền và CC bổ sung được đề xuất ở CC. Người gửi vẫn có thể bổ sung CC khi phân phối.</p><button type="submit">Lưu đầu mối</button></form></section>
<section class="card"><h2>Danh bạ của <?=pdh($selectedProject['code'].' · '.$selectedProject['name'])?></h2>
<?php foreach($contacts as $c):?><div class="contact <?=$c['active']?'':'inactive'?>">
<div class="row"><div class="grow"><b><?=pdh($c['party_name'])?> · <?=pdh($c['display_name'])?></b><div class="small muted"><?=pdh($c['email'])?><?= $c['role_title']?' · '.pdh($c['role_title']):''?></div></div><span class="tag"><?=pdh($typeLabels[$c['contact_type']]??$c['contact_type'])?></span><span class="tag"><?=$c['active']?'Đang hoạt động':'Đã ngừng'?></span></div>
<div class="small muted">Nhận mặc định: <?=$c['receive_default']?'Có':'Không'?> · Cập nhật: <?=pdh($c['updated_at'])?><?= $c['updated_by_name']?' bởi '.pdh($c['updated_by_name']):''?></div>
<?php if($c['notes']):?><p class="small"><?=pdh($c['notes'])?></p><?php endif?>
<details style="margin-top:8px"><summary class="small">Chỉnh sửa liên hệ</summary><form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?=pdh(pd_csrf())?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="save_contact"><input type="hidden" name="contact_id" value="<?=$c['id']?>">
<div class="grid"><div class="field"><label>Ban/đơn vị</label><input name="party_name" required value="<?=pdh($c['party_name'])?>"></div><div class="field"><label>Loại liên hệ</label><select name="contact_type"><?php foreach($typeLabels as $k=>$v):?><option value="<?=pdh($k)?>" <?=$c['contact_type']===$k?'selected':''?>><?=pdh($v)?></option><?php endforeach?></select></div><div class="field"><label>Họ tên / tên hiển thị</label><input name="display_name" value="<?=pdh($c['display_name'])?>"></div><div class="field"><label>Email</label><input type="email" name="email" required value="<?=pdh($c['email'])?>"></div><div class="field"><label>Chức vụ / vai trò</label><input name="role_title" value="<?=pdh($c['role_title'])?>"></div><div class="field"><label>Ghi chú</label><input name="notes" value="<?=pdh($c['notes'])?>"></div></div>
<div class="row"><label class="check"><input type="checkbox" name="receive_default" <?=$c['receive_default']?'checked':''?>> Nhận mặc định</label><label class="check"><input type="checkbox" name="active" <?=$c['active']?'checked':''?>> Đang hoạt động</label></div><button type="submit">Cập nhật</button></form></details>
<?php if($c['active']):?><form method="post" style="margin-top:8px" onsubmit="return confirm('Ngừng sử dụng liên hệ này? Lịch sử sẽ được giữ lại.')"><input type="hidden" name="csrf" value="<?=pdh(pd_csrf())?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="action" value="deactivate_contact"><input type="hidden" name="contact_id" value="<?=$c['id']?>"><button class="btn danger" type="submit">Ngừng sử dụng</button></form><?php endif?>
</div><?php endforeach?>
<?php if(!$contacts):?><div class="empty">Project chưa có đầu mối liên hệ. Hãy thêm email chung của các Ban/đơn vị và cán bộ được phân quyền.</div><?php endif?>
</section>
<?php endif?>
<?php endif?></main></body></html>
