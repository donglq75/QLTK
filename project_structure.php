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
$isAdmin=(($_SESSION['role']??'')==='admin');
$leadQ=$db->prepare("SELECT project_id FROM project_user_roles WHERE user_id=? AND role_key='project_lead' AND active=1 AND project_id IS NOT NULL");
$leadQ->execute([(int)$_SESSION['uid']]);$leadProjectIds=array_values(array_unique(array_map('intval',$leadQ->fetchAll(PDO::FETCH_COLUMN))));
$canManageProject=$isAdmin||count($leadProjectIds)>0;$error='';$notice='';
if(!$canManageProject){http_response_code(403);exit('Chỉ Chủ nhiệm được phân công Project hoặc Admin hệ thống được truy cập cấu trúc WBS.');}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!$canManageProject)throw new RuntimeException('Bạn không có quyền xác nhận cấu trúc WBS.');
  if(!hash_equals((string)($_SESSION['wbs_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn.');
  $action=(string)($_POST['action']??'save_mapping');
  if($action==='confirm_mpp_disciplines'){
   $pid=(int)($_POST['project_id']??0);$sid=(int)($_POST['schedule_id']??0);
   if($pid<1||$sid<1)throw new RuntimeException('Thiếu Project hoặc phiên bản MPP.');
   if(!$isAdmin&&!in_array($pid,$leadProjectIds,true))throw new RuntimeException('Bạn không được phân công quản lý Project này.');
   $sq=$db->prepare('SELECT id FROM project_schedules WHERE id=? AND project_id=?');$sq->execute([$sid,$pid]);if(!$sq->fetchColumn())throw new RuntimeException('Phiên MPP không thuộc Project này.');
   $tq=$db->prepare("SELECT t.id,t.external_uid,t.task_name,m.mapping_status,m.target_type,m.target_id,m.target_code FROM project_schedule_tasks t LEFT JOIN project_wbs_mappings m ON m.schedule_task_id=t.id WHERE t.schedule_id=?");$tq->execute([$sid]);$summaryTasks=$tq->fetchAll();
   $master=$db->query('SELECT id,code,name FROM disciplines WHERE active=1 ORDER BY sort_order,name')->fetchAll();
   $norm=function($v){$v=trim((string)$v);return function_exists('mb_strtolower')?mb_strtolower($v,'UTF-8'):strtolower($v);};
   $byName=[];foreach($master as $d){foreach([$d['name'],$d['code']] as $label){$key=$norm($label);if($key!=='')$byName[$key]=$d;}}
   $stageAliases=[
    'concept'=>['CONCEPT','Concept'],'tkcs'=>['TKCS','Thiết kế cơ sở'],'thiết kế cơ sở'=>['TKCS','Thiết kế cơ sở'],'bcnckt'=>['TKCS','Thiết kế cơ sở'],
    'tkkt'=>['TKKT','Thiết kế kỹ thuật'],'thiết kế kỹ thuật'=>['TKKT','Thiết kế kỹ thuật'],
    'bvtc'=>['BVTC','Bản vẽ thi công'],'bản vẽ thi công'=>['BVTC','Bản vẽ thi công']
   ];
   $db->beginTransaction();$link=$db->prepare('INSERT IGNORE INTO project_disciplines(project_id,discipline_id) VALUES(?,?)');
   $mapDiscipline=$db->prepare("UPDATE project_wbs_mappings SET target_type='discipline',target_id=?,target_code=?,target_name=?,parent_code='',mapping_status='confirmed',mapping_note='Xác nhận đồng bộ từ MPP',confirmed_by=?,confirmed_at=NOW() WHERE schedule_task_id=? AND (mapping_status<>'confirmed' OR target_type='discipline')");
   $mapStage=$db->prepare("UPDATE project_wbs_mappings SET target_type='stage',target_id=?,target_code=?,target_name=?,parent_code='',mapping_status='confirmed',mapping_note='Xác nhận đồng bộ giai đoạn từ MPP',confirmed_by=?,confirmed_at=NOW() WHERE schedule_task_id=? AND (mapping_status<>'confirmed' OR target_type='stage')");
   $added=0;$mapped=0;$stagesAdded=0;$stagesMapped=0;
   foreach($summaryTasks as $task){$key=$norm($task['task_name']);
    if($key!==''&&isset($byName[$key])){
     $d=$byName[$key];if(!(($task['mapping_status']??'suggested')==='confirmed'&&(($task['target_type']??'')!=='discipline'||(int)($task['target_id']??0)!==(int)$d['id']))){
      $link->execute([$pid,(int)$d['id']]);$added+=$link->rowCount();
      $db->prepare("INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) VALUES(?,?,'unclassified','suggested')")->execute([(int)$task['id'],$pid]);
      $mapDiscipline->execute([(int)$d['id'],$d['code'],$d['name'],(int)$_SESSION['uid'],(int)$task['id']]);$mapped+=$mapDiscipline->rowCount();
     }
    }
    if($key!==''&&isset($stageAliases[$key])&&!(($task['mapping_status']??'suggested')==='confirmed'&&($task['target_type']??'')!=='stage')){
     [$stageCode,$stageName]=$stageAliases[$key];
     // Prefer the canonical stage row for this code. If this WBS task was
     // previously mapped to a wrong code, reuse that row instead of leaving
     // an orphan and inserting a duplicate stage.
     $findStage=$db->prepare('SELECT id FROM project_stages WHERE project_id=? AND stage_code=? ORDER BY active DESC,id LIMIT 1');$findStage->execute([$pid,$stageCode]);$stageId=(int)$findStage->fetchColumn();
     if(!$stageId&&($task['target_type']??'')==='stage'&&(int)($task['target_id']??0)>0){
      $oldStageQ=$db->prepare('SELECT id FROM project_stages WHERE id=? AND project_id=?');$oldStageQ->execute([(int)$task['target_id'],$pid]);$stageId=(int)$oldStageQ->fetchColumn();
     }
     if($stageId){$db->prepare('UPDATE project_stages SET stage_code=?,stage_name=?,active=1,source_schedule_id=?,source_task_uid=? WHERE id=?')->execute([$stageCode,$stageName,$sid,$task['external_uid'],$stageId]);}
     else{$db->prepare('INSERT INTO project_stages(project_id,stage_code,stage_name,sort_order,source_schedule_id,source_task_uid) VALUES(?,?,?,?,?,?)')->execute([$pid,$stageCode,$stageName,(int)$task['id'],$sid,$task['external_uid']]);$stageId=(int)$db->lastInsertId();$stagesAdded++;}
     $db->prepare("INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) VALUES(?,?,'unclassified','suggested')")->execute([(int)$task['id'],$pid]);
     $mapStage->execute([$stageId,$stageCode,$stageName,(int)$_SESSION['uid'],(int)$task['id']]);$stagesMapped+=$mapStage->rowCount();
     $previousStageId=(int)($task['target_id']??0);
     if($previousStageId>0&&$previousStageId!==$stageId){
      $stillMappedQ=$db->prepare("SELECT COUNT(*) FROM project_wbs_mappings WHERE project_id=? AND target_type='stage' AND target_id=?");$stillMappedQ->execute([$pid,$previousStageId]);
      if((int)$stillMappedQ->fetchColumn()===0)$db->prepare('UPDATE project_stages SET active=0 WHERE id=? AND project_id=?')->execute([$previousStageId,$pid]);
     }
    }
   }
   $db->commit();
   header('Location: project_structure.php?project_id='.$pid.'&schedule_id='.$sid.'&disciplines_synced='.$added.'&mapped='.$mapped.'&stages_synced='.$stagesAdded.'&stages_mapped='.$stagesMapped);exit;
  }
  $taskId=(int)($_POST['task_id']??0);$type=(string)($_POST['target_type']??'unclassified');$code=trim((string)($_POST['target_code']??''));$name=trim((string)($_POST['target_name']??''));$targetId=0;$targetCode=$code;$targetName=$name;$parentCode='';
  $taskQ=$db->prepare('SELECT t.id,t.schedule_id,t.task_name,s.project_id FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.id=?');$taskQ->execute([$taskId]);$task=$taskQ->fetch();
  if(!$task)throw new RuntimeException('Không tìm thấy đầu việc WBS.');
  $pid=(int)$task['project_id'];
  if(!$isAdmin&&!in_array($pid,$leadProjectIds,true))throw new RuntimeException('Bạn không được phân công quản lý Project này.');
  // Remember the previously linked stage before replacing the WBS mapping.
  $previousStageQ=$db->prepare("SELECT target_id FROM project_wbs_mappings WHERE schedule_task_id=? AND project_id=? AND target_type='stage' LIMIT 1");
  $previousStageQ->execute([$taskId,$pid]);$previousStageId=(int)$previousStageQ->fetchColumn();
  if($type==='area'){
   if($code===''||$name==='')throw new RuntimeException('Khu vực cần có mã và tên.');
   $q=$db->prepare('SELECT id FROM project_areas WHERE project_id=? AND code=? LIMIT 1');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_areas SET name=? WHERE id=?')->execute([$name,$targetId]);
   else{$db->prepare('INSERT INTO project_areas(project_id,code,name,sort_order) VALUES(?,?,?,?)')->execute([$pid,$code,$name,$taskId]);$targetId=(int)$db->lastInsertId();}
  } elseif($type==='building'){
   if($code===''||$name==='')throw new RuntimeException('Công trình cần có mã và tên.');
   $areaId=(int)($_POST['area_id']??0);if($areaId){$q=$db->prepare('SELECT id,code FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$pid]);$parent=$q->fetch();if(!$parent)throw new RuntimeException('Khu vực không thuộc dự án này.');$parentCode=(string)$parent['code'];}
   $q=$db->prepare('SELECT id FROM project_buildings WHERE project_id=? AND code=? LIMIT 1');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_buildings SET area_id=?,name=? WHERE id=?')->execute([$areaId?:null,$name,$targetId]);
   else{$db->prepare('INSERT INTO project_buildings(project_id,area_id,code,name,sort_order) VALUES(?,?,?,?,?)')->execute([$pid,$areaId?:null,$code,$name,$taskId]);$targetId=(int)$db->lastInsertId();}
  } elseif($type==='stage'){
   if($code===''||$name==='')throw new RuntimeException('Giai đoạn cần có mã và tên.');
   // Reuse the stage row previously linked to this WBS task when correcting its code.
   $mappedStageId=$previousStageId;
   $q=$db->prepare('SELECT id FROM project_stages WHERE project_id=? AND stage_code=? ORDER BY active DESC,id LIMIT 1');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if(!$targetId&&$mappedStageId>0){$validStageQ=$db->prepare('SELECT id FROM project_stages WHERE id=? AND project_id=?');$validStageQ->execute([$mappedStageId,$pid]);$targetId=(int)$validStageQ->fetchColumn();}
   if($targetId)$db->prepare('UPDATE project_stages SET stage_code=?,stage_name=?,active=1,source_schedule_id=?,source_task_uid=(SELECT external_uid FROM project_schedule_tasks WHERE id=?) WHERE id=?')->execute([$code,$name,(int)$task['schedule_id'],$taskId,$targetId]);
   else{$db->prepare('INSERT INTO project_stages(project_id,stage_code,stage_name,sort_order,source_schedule_id,source_task_uid) SELECT ?,?,?,?, ?,external_uid FROM project_schedule_tasks WHERE id=?')->execute([$pid,$code,$name,$taskId,(int)$task['schedule_id'],$taskId]);$targetId=(int)$db->lastInsertId();}
  } elseif($type==='discipline'){
   $targetId=(int)($_POST['discipline_id']??0);$q=$db->prepare('SELECT id,code,name FROM disciplines WHERE id=? AND active=1');$q->execute([$targetId]);$discipline=$q->fetch();if(!$discipline)throw new RuntimeException('Chọn bộ môn hợp lệ.');$targetCode=(string)$discipline['code'];$targetName=(string)$discipline['name'];
   $db->prepare('INSERT IGNORE INTO project_disciplines(project_id,discipline_id) VALUES(?,?)')->execute([$pid,$targetId]);
  } elseif($type==='unclassified'){$targetId=0;}
  else throw new RuntimeException('Loại cấu trúc không hợp lệ.');
  $db->prepare("INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) VALUES(?,?,'unclassified','suggested')")->execute([$taskId,$pid]);
  $status=$type==='unclassified'?'ignored':'confirmed';
  $db->prepare('UPDATE project_wbs_mappings SET target_type=?,target_id=?,target_code=?,target_name=?,parent_code=?,mapping_status=?,mapping_note=?,confirmed_by=?,confirmed_at=NOW() WHERE schedule_task_id=?')->execute([$type,$targetId?:null,$targetCode,$targetName,$parentCode,$status,trim((string)($_POST['mapping_note']??'')),(int)$_SESSION['uid'],$taskId]);
  // Retire the former stage when this WBS task is changed to another type,
  // marked ignored, or remapped to a different stage. Shared stages stay active
  // while at least one confirmed WBS mapping still points to them.
  if($previousStageId>0&&($type!=='stage'||$previousStageId!==$targetId)){
   $stillMappedQ=$db->prepare("SELECT COUNT(*) FROM project_wbs_mappings WHERE project_id=? AND target_type='stage' AND mapping_status='confirmed' AND target_id=?");$stillMappedQ->execute([$pid,$previousStageId]);
   if((int)$stillMappedQ->fetchColumn()===0)$db->prepare('UPDATE project_stages SET active=0 WHERE id=? AND project_id=?')->execute([$previousStageId,$pid]);
  }
  header('Location: project_structure.php?project_id='.$pid.'&schedule_id='.(int)$task['schedule_id'].'&saved=1#task-'.$taskId);exit;
 }catch(Throwable $e){$error=$e->getMessage();}
}
if($isAdmin){$projects=$db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();}else{$marks=implode(',',array_fill(0,count($leadProjectIds),'?'));$q=$db->prepare('SELECT id,code,name FROM projects WHERE id IN ('.$marks.') ORDER BY name');$q->execute($leadProjectIds);$projects=$q->fetchAll();}$projectId=(int)($_GET['project_id']??($projects[0]['id']??0));if($projectId&&!array_filter($projects,function($x)use($projectId){return (int)$x['id']===$projectId;})){http_response_code(403);exit('Project không thuộc phạm vi phân công của bạn.');}
$q=$db->prepare('SELECT * FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC');$q->execute([$projectId]);$schedules=$q->fetchAll();$scheduleId=(int)($_GET['schedule_id']??($schedules[0]['id']??0));
if($scheduleId){$q=$db->prepare('INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) SELECT t.id,s.project_id,\'unclassified\',\'suggested\' FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.schedule_id=?');$q->execute([$scheduleId]);}
$q=$db->prepare('SELECT t.*,m.target_type,m.target_id,m.target_code,m.target_name,m.mapping_status,m.mapping_note FROM project_schedule_tasks t LEFT JOIN project_wbs_mappings m ON m.schedule_task_id=t.id WHERE t.schedule_id=? ORDER BY t.sort_order');$q->execute([$scheduleId]);$tasks=$q->fetchAll();
$q=$db->prepare('SELECT id,code,name FROM project_areas WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$areas=$q->fetchAll();
$q=$db->prepare('SELECT id,code,name FROM disciplines WHERE active=1 ORDER BY sort_order,name');$q->execute([]);$disciplines=$q->fetchAll();
$linkedQ=$db->prepare('SELECT discipline_id FROM project_disciplines WHERE project_id=?');$linkedQ->execute([$projectId]);$linkedIds=array_fill_keys(array_map('intval',$linkedQ->fetchAll(PDO::FETCH_COLUMN)),true);
$normDiscipline=function($v){$v=trim((string)$v);return function_exists('mb_strtolower')?mb_strtolower($v,'UTF-8'):strtolower($v);};
$disciplineByLabel=[];foreach($disciplines as $d){foreach([$d['name'],$d['code']] as $label){$key=$normDiscipline($label);if($key!=='')$disciplineByLabel[$key]=$d;}}
$disciplineCandidates=[];foreach($tasks as $t){$key=$normDiscipline($t['task_name']);if($key===''||!isset($disciplineByLabel[$key]))continue;$d=$disciplineByLabel[$key];$locked=(($t['mapping_status']??'suggested')==='confirmed'&&(($t['target_type']??'')!=='discipline'||(int)($t['target_id']??0)!==(int)$d['id']));$idx=(int)$d['id'];if(!isset($disciplineCandidates[$idx]))$disciplineCandidates[$idx]=['discipline'=>$d,'task_name'=>$t['task_name'],'count'=>0,'locked'=>false];$disciplineCandidates[$idx]['count']++;$disciplineCandidates[$idx]['locked']=$disciplineCandidates[$idx]['locked']||$locked;}
$stageAliasesPreview=['concept'=>['CONCEPT','Concept'],'tkcs'=>['TKCS','Thiết kế cơ sở'],'thiết kế cơ sở'=>['TKCS','Thiết kế cơ sở'],'bcnckt'=>['TKCS','Thiết kế cơ sở'],'tkkt'=>['TKKT','Thiết kế kỹ thuật'],'thiết kế kỹ thuật'=>['TKKT','Thiết kế kỹ thuật'],'bvtc'=>['BVTC','Bản vẽ thi công'],'bản vẽ thi công'=>['BVTC','Bản vẽ thi công']];
$stageCandidates=[];foreach($tasks as $t){$key=$normDiscipline($t['task_name']);if($key!==''&&isset($stageAliasesPreview[$key])){[$sc,$sn]=$stageAliasesPreview[$key];$locked=(($t['mapping_status']??'suggested')==='confirmed'&&(($t['target_type']??'')!=='stage'||(string)($t['target_code']??'')!==$sc));if(!isset($stageCandidates[$sc]))$stageCandidates[$sc]=['code'=>$sc,'name'=>$sn,'count'=>0,'locked'=>false,'manual'=>false];$stageCandidates[$sc]['count']++;$stageCandidates[$sc]['locked']=$stageCandidates[$sc]['locked']||$locked;}if(($t['mapping_status']??'')==='confirmed'&&($t['target_type']??'')==='stage'&&trim((string)($t['target_code']??''))!==''){ $sc=trim((string)$t['target_code']);$sn=trim((string)($t['target_name']??$t['task_name']));if(!isset($stageCandidates[$sc]))$stageCandidates[$sc]=['code'=>$sc,'name'=>$sn,'count'=>0,'locked'=>false,'manual'=>true];$stageCandidates[$sc]['count']++;$stageCandidates[$sc]['name']=$sn; }}
if(isset($_GET['saved']))$notice='Đã lưu ánh xạ WBS.';
if(isset($_GET['disciplines_synced']))$notice='Đã đồng bộ từ MPP: thêm '.(int)$_GET['disciplines_synced'].' bộ môn; cập nhật '.(int)($_GET['mapped']??0).' ánh xạ bộ môn; thêm '.(int)($_GET['stages_synced']??0).' giai đoạn; cập nhật '.(int)($_GET['stages_mapped']??0).' ánh xạ giai đoạn.';
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cấu trúc dự án từ MPP · QLTK</title><style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}main{max-width:1400px;margin:20px auto;padding:0 14px}.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:14px}.muted{color:var(--muted)}.notice{background:#eef6ff;padding:10px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:10px;border-radius:8px}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.row>div{flex:1;min-width:200px}label{display:block;font-weight:bold;font-size:12px;margin:7px 0 4px}input,select{width:100%;padding:8px;border:1px solid #cbd6e3;border-radius:7px;background:#fff}button,.btn{background:var(--blue);color:white;border:0;border-radius:7px;padding:8px 12px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.tablewrap{overflow:auto}table{width:100%;border-collapse:collapse;min-width:1050px}th,td{padding:9px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{background:#f7f9fc;font-size:12px}td{font-size:13px}.task{min-width:260px}.small{font-size:11px;color:var(--muted)}.mapped{color:#187044;font-weight:bold}@media(max-width:700px){header{padding:12px}}</style>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'structure', (string)($cfg['app_name'] ?? 'QLTK')); ?><main><h1>Ánh xạ WBS thành cấu trúc dự án</h1><p class="muted">MPP là nguồn xác định cấu trúc và trình tự. QLTK không tự đoán nhánh nào là khu vực, công trình, giai đoạn hay bộ môn; bạn xác nhận từng nhánh để tránh đồng bộ sai.</p>
<?php if($notice):?><p class="notice"><?=ph($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=ph($error)?></p><?php endif?>
<section class="card"><form method="get" class="row"><div><label>Dự án</label><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=ph($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=ph($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><div><label>Phiên bản MPP đã nhập</label><select name="schedule_id" onchange="this.form.submit()"><?php foreach($schedules as $s):?><option value="<?=ph($s['id'])?>" <?=$scheduleId===(int)$s['id']?'selected':''?>><?=ph(date('d/m/Y H:i',strtotime($s['imported_at'])).' · '.$s['source_filename'])?></option><?php endforeach?></select></div></form></section>
<section class="card"><h2>Đề xuất cấu trúc nhận diện từ MPP</h2><p class="muted">Đề xuất tự nhận diện các bộ môn và giai đoạn chuẩn; đồng thời tổng hợp cả giai đoạn bạn đã lưu ánh xạ thủ công ở bên dưới. Ánh xạ thủ công đã lưu được ghi vào cấu trúc Project ngay, không cần xác nhận lại.</p>
<?php if($disciplineCandidates):?><h3>Bộ môn</h3><div class="tablewrap"><table><tr><th>Bộ môn</th><th>Số nhánh WBS khớp</th><th>Trạng thái trong Project</th></tr><?php foreach($disciplineCandidates as $candidate):$d=$candidate['discipline'];?><tr><td><?=ph($d['code'].' · '.$d['name'])?></td><td><?=ph($candidate['count'])?></td><td><?=isset($linkedIds[(int)$d['id']])?'Đã có':'Sẽ bổ sung'?><?=$candidate['locked']?' · có ánh xạ khác, sẽ giữ nguyên':''?></td></tr><?php endforeach?></table></div><?php endif?>
<?php if($stageCandidates):?><h3>Giai đoạn</h3><div class="tablewrap"><table><tr><th>Mã</th><th>Tên chuẩn</th><th>Số nhánh WBS khớp</th><th>Trạng thái ánh xạ</th></tr><?php foreach($stageCandidates as $candidate):?><tr><td><?=ph($candidate['code'])?></td><td><?=ph($candidate['name'])?></td><td><?=ph($candidate['count'])?></td><td><?=$candidate['locked']?'Đã có ánh xạ khác · sẽ giữ nguyên':(!empty($candidate['manual'])?'Đã lưu ánh xạ thủ công vào Project':'Đề xuất nhận diện · chờ xác nhận')?></td></tr><?php endforeach?></table></div><?php endif?>
<?php if($disciplineCandidates||$stageCandidates):?><form method="post" onsubmit="return confirm('Xác nhận đồng bộ các bộ môn và giai đoạn tự nhận diện vào cấu trúc Project? Các ánh xạ thủ công đã lưu được giữ nguyên.');"><input type="hidden" name="csrf" value="<?=ph(pcs())?>"><input type="hidden" name="action" value="confirm_mpp_disciplines"><input type="hidden" name="project_id" value="<?=ph($projectId)?>"><input type="hidden" name="schedule_id" value="<?=ph($scheduleId)?>"><button type="submit">Xác nhận đồng bộ cấu trúc Project</button></form>
<?php else:?><p class="muted">Không có bộ môn hoặc giai đoạn chuẩn mới cần xác nhận trong phiên MPP này.</p><?php endif?></section>
<section class="card"><p><b>Quy tắc:</b> Area → Building → Stage → Discipline → Task. Các nhánh được xác nhận thủ công hoặc đồng bộ từ đề xuất mới tham gia cấu trúc dự án. Nhánh chưa phân loại vẫn được giữ nguyên trong lịch sử MPP.</p><div class="tablewrap"><table><tr><th>WBS</th><th>Nhánh công việc</th><th>Phân loại và ánh xạ</th><th>Trạng thái</th></tr>
<?php foreach($tasks as $t):?><tr id="task-<?=ph($t['id'])?>"><td><?=ph($t['outline_number'])?><div class="small">Cấp <?=ph($t['outline_level'])?> · <?= $t['is_summary']?'Nhóm':'Task' ?></div></td><td class="task"><?=str_repeat('　',min(8,(int)$t['outline_level']))?><?=ph($t['task_name'])?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=ph(pcs())?>"><input type="hidden" name="task_id" value="<?=ph($t['id'])?>"><div class="row"><div><label>Loại nhánh</label><select name="target_type"><?php foreach(['unclassified'=>'Chưa phân loại','area'=>'Khu vực','building'=>'Công trình','stage'=>'Giai đoạn thiết kế','discipline'=>'Bộ môn'] as $k=>$v):?><option value="<?=ph($k)?>" <?=($t['target_type']??'unclassified')===$k?'selected':''?>><?=ph($v)?></option><?php endforeach?></select></div><div><label>Mã (khu vực / công trình / giai đoạn)</label><input name="target_code" value="<?=ph($t['target_code']??'')?>" placeholder="VD: KV01 / KS01 / TKKT"></div><div><label>Tên tương ứng</label><input name="target_name" value="<?=ph($t['target_name']??$t['task_name'])?>"></div><div><label>Khu vực cha (nếu là công trình)</label><select name="area_id"><option value="0">-- Không chọn --</option><?php foreach($areas as $a):?><option value="<?=ph($a['id'])?>"><?=ph($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></div><div><label>Bộ môn (nếu là bộ môn)</label><select name="discipline_id"><option value="0">-- Chọn bộ môn --</option><?php foreach($disciplines as $d):?><option value="<?=ph($d['id'])?>"><?=ph($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></div></div><label>Ghi chú xác nhận</label><input name="mapping_note" value="<?=ph($t['mapping_note']??'')?>"><button type="submit">Lưu ánh xạ</button></form></td><td><?=ph($t['mapping_status']??'suggested')?><?php if(($t['mapping_status']??'')==='confirmed'):?><div class="small mapped">Đã xác nhận</div><?php endif?></td></tr><?php endforeach?>
<?php if(!$tasks):?><tr><td colspan="4" class="muted">Chưa có WBS. Hãy nhập XML từ Microsoft Project trước.</td></tr><?php endif?></table></div></section></main></html>
