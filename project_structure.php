<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit('Chưa cấu hình QLTK.');}$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function ph($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function pcs():string{if(empty($_SESSION['wbs_csrf']))$_SESSION['wbs_csrf']=bin2hex(random_bytes(32));return $_SESSION['wbs_csrf'];}
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$uid=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$lq=$db->prepare("SELECT project_id FROM project_user_roles WHERE user_id=? AND role_key='project_lead' AND active=1 AND project_id IS NOT NULL");$lq->execute([$uid]);$leadIds=array_values(array_unique(array_map('intval',$lq->fetchAll(PDO::FETCH_COLUMN))));
$canManage=$isAdmin||count($leadIds)>0;if(!$canManage){http_response_code(403);exit('Chỉ CN được phân công hoặc System Admin được quản lý cấu trúc Project.');}
$error='';$notice='';
function ps_require_project(int $pid,bool $admin,array $leadIds):void{if($pid<1||(!$admin&&!in_array($pid,$leadIds,true)))throw new RuntimeException('Project không thuộc phạm vi phân công của bạn.');}
function ps_get_stage(PDO $db,int $pid,int $id):array{$q=$db->prepare('SELECT id,stage_code,stage_name FROM project_stages WHERE id=? AND project_id=? AND active=1');$q->execute([$id,$pid]);$r=$q->fetch();if(!$r)throw new RuntimeException('Giai đoạn không thuộc Project hoặc đã ngừng hiệu lực.');return $r;}
function ps_nearest_stage(PDO $db,int $taskId,int $pid):int{
 $q=$db->prepare("SELECT t.schedule_id,t.outline_number FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.id=? AND s.project_id=?");$q->execute([$taskId,$pid]);$t=$q->fetch();if(!$t)return 0;
 $parts=explode('.',trim((string)$t['outline_number']));array_pop($parts);
 $q=$db->prepare("SELECT m.target_id FROM project_schedule_tasks a JOIN project_wbs_mappings m ON m.schedule_task_id=a.id WHERE a.schedule_id=? AND a.outline_number=? AND m.project_id=? AND m.target_type='stage' AND m.mapping_status='confirmed' LIMIT 1");
 while(count($parts)>0){$outline=implode('.',$parts);$q->execute([(int)$t['schedule_id'],$outline,$pid]);$stageId=(int)$q->fetchColumn();if($stageId>0)return $stageId;array_pop($parts);}
 return 0;
}
function ps_save_mapping(PDO $db,int $uid,int $pid,int $taskId,int $scheduleId,string $type,array $post):string{
 $tq=$db->prepare('SELECT t.id,t.schedule_id,t.external_uid,t.task_name,t.outline_level,t.sort_order,s.project_id FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.id=? AND t.schedule_id=?');$tq->execute([$taskId,$scheduleId]);$task=$tq->fetch();if(!$task||(int)$task['project_id']!==$pid)throw new RuntimeException('WBS task không thuộc phiên MPP đã chọn.');
 $outlineParts=explode('.',trim((string)$task['outline_number']));array_pop($outlineParts);$parentTask=0;if($outlineParts){$parentQ=$db->prepare('SELECT id FROM project_schedule_tasks WHERE schedule_id=? AND outline_number=? LIMIT 1');$parentQ->execute([$scheduleId,implode('.',$outlineParts)]);$parentTask=(int)$parentQ->fetchColumn();}
 $code=trim((string)($post['target_code']??''));$name=trim((string)($post['target_name']??''));$targetId=0;$targetCode=$code;$targetName=$name;$parentCode='';
 $oldConsultantQ=$db->prepare("SELECT target_id FROM project_wbs_mappings WHERE schedule_task_id=? AND project_id=? AND target_type='consultant' AND mapping_status='confirmed'");$oldConsultantQ->execute([$taskId,$pid]);$oldConsultantId=(int)$oldConsultantQ->fetchColumn();
 $db->beginTransaction();
 try{
  $db->prepare('UPDATE project_stage_disciplines SET active=0 WHERE source_task_id=?')->execute([$taskId]);
  $db->prepare('UPDATE project_consultant_assignments SET active=0 WHERE source_task_id=?')->execute([$taskId]);
  if($type==='area'){
   if($code===''||$name==='')throw new RuntimeException('Khu vực cần có mã và tên.');
   $q=$db->prepare('SELECT id FROM project_areas WHERE project_id=? AND code=?');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_areas SET name=?,source_schedule_id=?,source_task_id=? WHERE id=?')->execute([$name,$scheduleId,$taskId,$targetId]);
   else{$db->prepare('INSERT INTO project_areas(project_id,code,name,sort_order,source_schedule_id,source_task_id) VALUES(?,?,?,?,?,?)')->execute([$pid,$code,$name,(int)$task['sort_order'],$scheduleId,$taskId]);$targetId=(int)$db->lastInsertId();}
  }elseif($type==='building'){
   if($code===''||$name==='')throw new RuntimeException('Công trình cần có mã và tên.');
   $areaId=(int)($post['area_id']??0);if($areaId){$q=$db->prepare('SELECT id,code FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$pid]);$area=$q->fetch();if(!$area)throw new RuntimeException('Khu vực cha không thuộc Project.');$parentCode=(string)$area['code'];}
   $q=$db->prepare('SELECT id FROM project_buildings WHERE project_id=? AND code=?');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_buildings SET area_id=?,name=?,source_schedule_id=?,source_task_id=? WHERE id=?')->execute([$areaId?:null,$name,$scheduleId,$taskId,$targetId]);
   else{$db->prepare('INSERT INTO project_buildings(project_id,area_id,code,name,sort_order,source_schedule_id,source_task_id) VALUES(?,?,?,?,?,?,?)')->execute([$pid,$areaId?:null,$code,$name,(int)$task['sort_order'],$scheduleId,$taskId]);$targetId=(int)$db->lastInsertId();}
  }elseif($type==='stage'){
   if($code===''||$name==='')throw new RuntimeException('Giai đoạn cần có mã và tên.');
   $q=$db->prepare('SELECT id FROM project_stages WHERE project_id=? AND stage_code=? ORDER BY active DESC,id LIMIT 1');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_stages SET stage_name=?,active=1,source_schedule_id=?,source_task_uid=? WHERE id=?')->execute([$name,$scheduleId,$task['external_uid'],$targetId]);
   else{$db->prepare('INSERT INTO project_stages(project_id,stage_code,stage_name,sort_order,source_schedule_id,source_task_uid) VALUES(?,?,?,?,?,?)')->execute([$pid,$code,$name,(int)$task['sort_order'],$scheduleId,$task['external_uid']]);$targetId=(int)$db->lastInsertId();}
  }elseif($type==='discipline'){
   $targetId=(int)($post['discipline_id']??0);$q=$db->prepare('SELECT id,code,name FROM disciplines WHERE id=? AND active=1');$q->execute([$targetId]);$d=$q->fetch();if(!$d)throw new RuntimeException('Chọn bộ môn hợp lệ.');
   $targetCode=(string)$d['code'];$targetName=(string)$d['name'];
   $db->prepare('INSERT IGNORE INTO project_disciplines(project_id,discipline_id) VALUES(?,?)')->execute([$pid,$targetId]);
   $stageId=(int)($post['stage_id']??0);if(!$stageId)$stageId=ps_nearest_stage($db,$taskId,$pid);
   if($stageId){ps_get_stage($db,$pid,$stageId);$db->prepare("INSERT INTO project_stage_disciplines(project_id,stage_id,discipline_id,source_schedule_id,source_task_id,confirmed_by,active) VALUES(?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE source_schedule_id=VALUES(source_schedule_id),source_task_id=VALUES(source_task_id),confirmed_by=VALUES(confirmed_by),confirmed_at=NOW(),active=1")->execute([$pid,$stageId,$targetId,$scheduleId,$taskId,$uid]);}
  }elseif($type==='consultant'){
   if($code===''||$name==='')throw new RuntimeException('TVTK cần có mã và tên.');
   $q=$db->prepare('SELECT id FROM project_consultants WHERE project_id=? AND consultant_code=?');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_consultants SET consultant_name=?,active=1 WHERE id=?')->execute([$name,$targetId]);
   else{$db->prepare('INSERT INTO project_consultants(project_id,consultant_code,consultant_name,created_by) VALUES(?,?,?,?)')->execute([$pid,$code,$name,$uid]);$targetId=(int)$db->lastInsertId();}
   $areaId=(int)($post['area_id']??0);$buildingId=(int)($post['building_id']??0);$stageId=(int)($post['stage_id']??0);$disciplineId=(int)($post['discipline_id']??0);
   if(!$stageId)$stageId=ps_nearest_stage($db,$taskId,$pid);
   if($areaId){$q=$db->prepare('SELECT id FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$pid]);if(!$q->fetchColumn())throw new RuntimeException('Khu vực TVTK không thuộc Project.');}
   if($buildingId){$q=$db->prepare('SELECT id,area_id FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$pid]);$b=$q->fetch();if(!$b)throw new RuntimeException('Công trình TVTK không thuộc Project.');if($areaId&&(int)$b['area_id']>0&&(int)$b['area_id']!==$areaId)throw new RuntimeException('Công trình không thuộc khu vực đã chọn.');}
   if($stageId)ps_get_stage($db,$pid,$stageId);
   if($disciplineId){$q=$db->prepare('SELECT COUNT(*) FROM project_disciplines WHERE project_id=? AND discipline_id=?');$q->execute([$pid,$disciplineId]);if(!(int)$q->fetchColumn())throw new RuntimeException('Bộ môn TVTK chưa được xác nhận cho Project.');}
   $db->prepare("INSERT INTO project_consultant_assignments(project_id,project_consultant_id,area_id,building_id,stage_id,discipline_id,source_schedule_id,source_task_id,confirmed_by,active) VALUES(?,?,?,?,?,?,?,?,?,1) ON DUPLICATE KEY UPDATE source_schedule_id=VALUES(source_schedule_id),source_task_id=VALUES(source_task_id),confirmed_by=VALUES(confirmed_by),confirmed_at=NOW(),active=1")->execute([$pid,$targetId,$areaId?:null,$buildingId?:null,$stageId?:null,$disciplineId?:null,$scheduleId,$taskId,$uid]);
   $targetCode=$code;$targetName=$name;
  }elseif($type==='unclassified'){$targetId=0;$targetCode='';$targetName='';}
  else throw new RuntimeException('Loại WBS không hợp lệ.');
  $db->prepare("INSERT INTO project_wbs_mappings(schedule_task_id,project_id,parent_schedule_task_id,target_type,mapping_status) VALUES(?,?,?,'unclassified','suggested') ON DUPLICATE KEY UPDATE parent_schedule_task_id=VALUES(parent_schedule_task_id)")->execute([$taskId,$pid,$parentTask?:null]);
  $db->prepare('UPDATE project_wbs_mappings SET target_type=?,target_id=?,target_code=?,target_name=?,parent_code=?,mapping_status=?,mapping_note=?,confirmed_by=?,confirmed_at=NOW() WHERE schedule_task_id=?')->execute([$type,$targetId?:null,$targetCode,$targetName,$parentCode,$type==='unclassified'?'ignored':'confirmed',trim((string)($post['mapping_note']??'')),$uid,$taskId]);
  if($oldConsultantId>0&&($type!=='consultant'||$oldConsultantId!==$targetId)){$remain=$db->prepare("SELECT COUNT(*) FROM project_wbs_mappings WHERE project_id=? AND target_type='consultant' AND target_id=? AND mapping_status='confirmed' AND schedule_task_id<>?");$remain->execute([$pid,$oldConsultantId,$taskId]);if((int)$remain->fetchColumn()===0){$db->prepare('UPDATE project_consultant_assignments SET active=0 WHERE project_consultant_id=?')->execute([$oldConsultantId]);$db->prepare('UPDATE project_consultants SET active=0 WHERE id=? AND project_id=?')->execute([$oldConsultantId,$pid]);}}
  $db->commit();
  return $type==='discipline'?'Đã cập nhật bộ môn. Nếu chọn giai đoạn, liên kết bộ môn–giai đoạn cũng đã được lưu.':($type==='consultant'?'Đã cập nhật TVTK và phạm vi phụ trách.':'Đã lưu ánh xạ WBS và cập nhật cấu trúc Project.');
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['wbs_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn.');
  $action=(string)($_POST['action']??'save_mapping');$pid=(int)($_POST['project_id']??0);ps_require_project($pid,$isAdmin,$leadIds);
  if($action==='save_mapping'){
   $sid=(int)($_POST['schedule_id']??0);$q=$db->prepare('SELECT id FROM project_schedules WHERE id=? AND project_id=?');$q->execute([$sid,$pid]);if(!$q->fetchColumn())throw new RuntimeException('Phiên MPP không thuộc Project.');
   $notice=ps_save_mapping($db,$uid,$pid,(int)($_POST['task_id']??0),$sid,(string)($_POST['target_type']??'unclassified'),$_POST);
   header('Location: project_structure.php?project_id='.$pid.'&schedule_id='.$sid.'&saved=1#task-'.(int)$_POST['task_id']);exit;
  }elseif($action==='create_discipline'){
   if(!$isAdmin)throw new RuntimeException('Chỉ System Admin được thêm danh mục bộ môn dùng chung.');
   $code=strtoupper(trim((string)($_POST['code']??'')));$name=trim((string)($_POST['name']??''));if($code===''||$name==='')throw new RuntimeException('Nhập mã và tên bộ môn.');
   $db->prepare('INSERT INTO disciplines(code,name,is_core,active,sort_order) VALUES(?,?,0,1,?)')->execute([$code,$name,(int)($_POST['sort_order']??100)]);
   $notice='Đã thêm bộ môn vào danh mục dùng chung. Hãy ánh xạ nhánh WBS tương ứng vào bộ môn này.';
  }else throw new RuntimeException('Thao tác không hợp lệ.');
 }catch(Throwable $e){$error=$e->getMessage();}
}
if($isAdmin){$projects=$db->query('SELECT id,code,name FROM projects ORDER BY code')->fetchAll();}
else{$marks=implode(',',array_fill(0,count($leadIds),'?'));$q=$db->prepare('SELECT id,code,name FROM projects WHERE id IN ('.$marks.') ORDER BY code');$q->execute($leadIds);$projects=$q->fetchAll();}
$projectId=(int)($_GET['project_id']??($projects[0]['id']??0));if($projectId){ps_require_project($projectId,$isAdmin,$leadIds);}
$q=$db->prepare('SELECT * FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC');$q->execute([$projectId]);$schedules=$q->fetchAll();$scheduleId=(int)($_GET['schedule_id']??($schedules[0]['id']??0));
if($scheduleId){$q=$db->prepare('SELECT id FROM project_schedules WHERE id=? AND project_id=?');$q->execute([$scheduleId,$projectId]);if(!$q->fetchColumn())$scheduleId=0;}
if($scheduleId){$q=$db->prepare("INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) SELECT t.id,s.project_id,'unclassified','suggested' FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.schedule_id=?");$q->execute([$scheduleId]);}
$q=$db->prepare('SELECT t.*,m.target_type,m.target_id,m.target_code,m.target_name,m.mapping_status,m.mapping_note,m.parent_schedule_task_id FROM project_schedule_tasks t LEFT JOIN project_wbs_mappings m ON m.schedule_task_id=t.id WHERE t.schedule_id=? ORDER BY t.sort_order');$q->execute([$scheduleId]);$tasks=$q->fetchAll();
$q=$db->prepare('SELECT id,code,name FROM project_areas WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$areas=$q->fetchAll();
$q=$db->prepare('SELECT id,code,name FROM project_buildings WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$buildings=$q->fetchAll();
$q=$db->prepare('SELECT id,stage_code,stage_name FROM project_stages WHERE project_id=? AND active=1 ORDER BY sort_order,id');$q->execute([$projectId]);$stages=$q->fetchAll();
$q=$db->prepare('SELECT id,code,name FROM disciplines WHERE active=1 ORDER BY sort_order,name');$q->execute();$disciplines=$q->fetchAll();
$q=$db->prepare('SELECT id,consultant_code,consultant_name FROM project_consultants WHERE project_id=? AND active=1 ORDER BY consultant_name');$q->execute([$projectId]);$consultants=$q->fetchAll();
$confirmed=[];foreach(['area'=>'Khu vực','building'=>'Công trình','stage'=>'Giai đoạn','discipline'=>'Bộ môn','consultant'=>'TVTK'] as $type=>$label){$q=$db->prepare('SELECT COUNT(*) FROM project_wbs_mappings WHERE project_id=? AND target_type=? AND mapping_status=\'confirmed\'');$q->execute([$projectId,$type]);$confirmed[$label]=(int)$q->fetchColumn();}
$stageDiscQ=$db->prepare('SELECT ps.stage_code,ps.stage_name,d.code,d.name FROM project_stage_disciplines x JOIN project_stages ps ON ps.id=x.stage_id JOIN disciplines d ON d.id=x.discipline_id WHERE x.project_id=? AND x.active=1 ORDER BY ps.sort_order,d.sort_order,d.name');$stageDiscQ->execute([$projectId]);$stageDisc=$stageDiscQ->fetchAll();
if(isset($_GET['saved']))$notice='Đã lưu ánh xạ WBS và cập nhật cấu trúc Project.';
?><!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cấu trúc Project từ MPP/WBS · QLTK</title>
<style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial;color:var(--ink)}main{max-width:1450px;margin:20px auto;padding:0 14px}.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:14px}.muted,.small{color:var(--muted)}.small{font-size:11px}.notice{background:#eef6ff;padding:10px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:10px;border-radius:8px}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.row>div{flex:1;min-width:150px}label{display:block;font-weight:bold;font-size:12px;margin:7px 0 4px}input,select{width:100%;padding:8px;border:1px solid #cbd6e3;border-radius:7px;background:#fff}button,.btn{background:var(--blue);color:white;border:0;border-radius:7px;padding:8px 12px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.tablewrap{overflow:auto}table{width:100%;border-collapse:collapse;min-width:1250px}th,td{padding:9px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{background:#f7f9fc;font-size:12px;position:sticky;top:0}td{font-size:13px}.task{min-width:260px}.pill{display:inline-block;padding:4px 8px;border-radius:20px;background:#eef2f7;font-size:11px}.stats{display:flex;gap:8px;flex-wrap:wrap}.stat{background:#f5f8fc;border:1px solid var(--line);padding:9px 12px;border-radius:8px}.taskform{min-width:550px}@media(max-width:700px){main{margin:12px auto}.card{padding:12px}}</style></head><body>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db,'structure',(string)($cfg['app_name']??'QLTK'));?>
<main><h1>Cấu trúc Project · MPP / WBS</h1><p class="muted">MPP/WBS là nguồn gốc duy nhất để xác nhận khu vực, công trình, giai đoạn, bộ môn và TVTK. Các chức năng upload, phân quyền, phát hành và OneDrive sử dụng cấu trúc đã xác nhận tại đây.</p>
<?php if($notice):?><p class="notice"><?=ph($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=ph($error)?></p><?php endif?>
<section class="card"><form method="get" class="row"><div><label>Project</label><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=ph($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=ph($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><div><label>Phiên bản MPP</label><select name="schedule_id" onchange="this.form.submit()"><?php foreach($schedules as $s):?><option value="<?=ph($s['id'])?>" <?=$scheduleId===(int)$s['id']?'selected':''?>><?=ph(date('d/m/Y H:i',strtotime($s['imported_at'])).' · '.$s['source_filename'])?></option><?php endforeach?></select></div><div><a class="btn" href="schedule.php?project_id=<?=$projectId?>">Nhập / cập nhật MPP</a> <a class="btn" href="consultant_catalog.php">Danh bạ TVTK dùng chung</a></div></form></section>
<section class="card"><h2>Cấu trúc đã xác nhận trong Project</h2><div class="stats"><?php foreach($confirmed as $label=>$count):?><div class="stat"><b><?=$count?></b> <?=ph($label)?></div><?php endforeach?></div>
<?php if($stageDisc):?><h3>Bộ môn theo giai đoạn</h3><div class="tablewrap"><table><tr><th>Giai đoạn</th><th>Bộ môn được xác nhận</th></tr><?php $groups=[];foreach($stageDisc as $x)$groups[$x['stage_code'].' · '.$x['stage_name']][]=$x['code'].' · '.$x['name'];foreach($groups as $stage=>$names):?><tr><td><b><?=ph($stage)?></b></td><td><?=ph(implode(' | ',$names))?></td></tr><?php endforeach?></table></div><?php else:?><p class="muted">Chưa có liên kết bộ môn–giai đoạn. Khi ánh xạ một nhánh WBS là Bộ môn, hãy chọn giai đoạn cha tương ứng.</p><?php endif?>
</section>
<?php if($isAdmin):?><section class="card"><h3>Danh mục bộ môn dùng chung</h3><p class="muted">Thêm mã bộ môn chuẩn một lần tại đây; sau đó CN ánh xạ nhánh WBS của Project vào bộ môn đó.</p><form method="post" class="row"><input type="hidden" name="csrf" value="<?=ph(pcs())?>"><input type="hidden" name="action" value="create_discipline"><input type="hidden" name="project_id" value="<?=$projectId?>"><div><label>Mã bộ môn</label><input name="code" maxlength="60" required placeholder="VD: KITCHEN"></div><div><label>Tên bộ môn</label><input name="name" maxlength="140" required placeholder="Bếp – giặt"></div><div><label>Thứ tự</label><input name="sort_order" type="number" value="100"></div><button type="submit">Thêm bộ môn dùng chung</button></form></section><?php endif?>
<section class="card"><h2>Ánh xạ từng nhánh WBS</h2><p class="muted">Ánh xạ khu vực, công trình, giai đoạn, bộ môn và TVTK trực tiếp tại nhánh tương ứng. Với bộ môn nằm dưới một giai đoạn, hệ thống tự tìm giai đoạn WBS cha gần nhất; bạn cũng có thể chọn lại thủ công.</p><div class="tablewrap"><table><tr><th>WBS</th><th>Nhánh MPP</th><th>Loại cấu trúc và thông tin xác nhận</th><th>Trạng thái</th></tr>
<?php foreach($tasks as $t):?><tr id="task-<?=ph($t['id'])?>"><td><?=ph($t['outline_number'])?><div class="small">Cấp <?=ph($t['outline_level'])?> · <?=$t['is_summary']?'Nhóm':'Task'?></div></td><td class="task"><?=str_repeat('　',min(10,(int)$t['outline_level']))?><?=ph($t['task_name'])?></td><td><form class="taskform" method="post"><input type="hidden" name="csrf" value="<?=ph(pcs())?>"><input type="hidden" name="action" value="save_mapping"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="schedule_id" value="<?=$scheduleId?>"><input type="hidden" name="task_id" value="<?=ph($t['id'])?>">
<div class="row"><div><label>Loại nhánh</label><select name="target_type" onchange="psToggle(this)"><?php foreach(['unclassified'=>'Chưa phân loại','area'=>'Khu vực','building'=>'Công trình','stage'=>'Giai đoạn','discipline'=>'Bộ môn','consultant'=>'TVTK'] as $k=>$v):?><option value="<?=ph($k)?>" <?=($t['target_type']??'unclassified')===$k?'selected':''?>><?=ph($v)?></option><?php endforeach?></select></div>
<div data-for="code"><label>Mã</label><input name="target_code" value="<?=ph($t['target_code']??'')?>"></div><div data-for="name"><label>Tên</label><input name="target_name" value="<?=ph($t['target_name']??$t['task_name'])?>"></div>
<div data-for="area"><label>Khu vực cha</label><select name="area_id"><option value="0">-- Không chọn --</option><?php foreach($areas as $a):?><option value="<?=$a['id']?>"><?=ph($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></div>
<div data-for="building"><label>Công trình cha</label><select name="building_id"><option value="0">-- Không chọn --</option><?php foreach($buildings as $b):?><option value="<?=$b['id']?>"><?=ph($b['code'].' · '.$b['name'])?></option><?php endforeach?></select></div>
<div data-for="discipline"><label>Bộ môn chuẩn</label><select name="discipline_id"><option value="0">-- Chọn bộ môn --</option><?php foreach($disciplines as $d):?><option value="<?=$d['id']?>" <?=((int)($t['target_id']??0)===(int)$d['id']&&($t['target_type']??'')==='discipline')?'selected':''?>><?=ph($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></div>
<div data-for="stage"><label>Giai đoạn áp dụng</label><select name="stage_id"><option value="0">-- Tự nhận theo WBS cha --</option><?php foreach($stages as $s):?><option value="<?=$s['id']?>"><?=ph($s['stage_code'].' · '.$s['stage_name'])?></option><?php endforeach?></select></div></div>
<label>Ghi chú</label><input name="mapping_note" value="<?=ph($t['mapping_note']??'')?>"><button type="submit">Lưu ánh xạ</button></form></td><td><span class="pill"><?=ph($t['mapping_status']??'suggested')?></span><?php if(($t['mapping_status']??'')==='confirmed'):?><div class="small"><?=ph(($t['target_code']??'').' · '.($t['target_name']??''))?></div><?php endif?></td></tr><?php endforeach?>
<?php if(!$tasks):?><tr><td colspan="4" class="muted">Chưa có WBS trong phiên MPP này. Hãy nhập XML từ Microsoft Project.</td></tr><?php endif?></table></div></section>
</main><script>
function psToggle(sel){var form=sel.closest('form');if(!form)return;var type=sel.value;form.querySelectorAll('[data-for]').forEach(function(el){var key=el.getAttribute('data-for');var show=(key==='code'||key==='name')?['area','building','stage','consultant'].indexOf(type)>=0:(key==='area'?type==='building'||type==='consultant':(key==='building'?type==='consultant':(key==='discipline'?type==='discipline'||type==='consultant':(key==='stage'?type==='discipline'||type==='consultant':false))));el.style.display=show?'block':'none';});}
document.querySelectorAll('select[name="target_type"]').forEach(psToggle);
</script></body></html>