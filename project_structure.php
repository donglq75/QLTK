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
$isAdmin=(($_SESSION['role']??'')==='admin');$error='';$notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!$isAdmin)throw new RuntimeException('Chỉ Admin hệ thống được xác nhận cấu trúc WBS trong giai đoạn thử nghiệm.');
  if(!hash_equals((string)($_SESSION['wbs_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn.');
  $taskId=(int)($_POST['task_id']??0);$type=(string)($_POST['target_type']??'unclassified');$code=trim((string)($_POST['target_code']??''));$name=trim((string)($_POST['target_name']??''));$targetId=0;
  $taskQ=$db->prepare('SELECT t.id,t.schedule_id,t.task_name,s.project_id FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.id=?');$taskQ->execute([$taskId]);$task=$taskQ->fetch();
  if(!$task)throw new RuntimeException('Không tìm thấy đầu việc WBS.');
  $pid=(int)$task['project_id'];
  if($type==='area'){
   if($code===''||$name==='')throw new RuntimeException('Khu vực cần có mã và tên.');
   $q=$db->prepare('SELECT id FROM project_areas WHERE project_id=? AND code=? LIMIT 1');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_areas SET name=? WHERE id=?')->execute([$name,$targetId]);
   else{$db->prepare('INSERT INTO project_areas(project_id,code,name,sort_order) VALUES(?,?,?,?)')->execute([$pid,$code,$name,$taskId]);$targetId=(int)$db->lastInsertId();}
  } elseif($type==='building'){
   if($code===''||$name==='')throw new RuntimeException('Công trình cần có mã và tên.');
   $areaId=(int)($_POST['area_id']??0);if($areaId){$q=$db->prepare('SELECT id FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$pid]);if(!$q->fetchColumn())throw new RuntimeException('Khu vực không thuộc dự án này.');}
   $q=$db->prepare('SELECT id FROM project_buildings WHERE project_id=? AND code=? LIMIT 1');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_buildings SET area_id=?,name=? WHERE id=?')->execute([$areaId?:null,$name,$targetId]);
   else{$db->prepare('INSERT INTO project_buildings(project_id,area_id,code,name,sort_order) VALUES(?,?,?,?,?)')->execute([$pid,$areaId?:null,$code,$name,$taskId]);$targetId=(int)$db->lastInsertId();}
  } elseif($type==='stage'){
   if($code===''||$name==='')throw new RuntimeException('Giai đoạn cần có mã và tên.');
   $q=$db->prepare('SELECT id FROM project_stages WHERE project_id=? AND stage_code=? LIMIT 1');$q->execute([$pid,$code]);$targetId=(int)$q->fetchColumn();
   if($targetId)$db->prepare('UPDATE project_stages SET stage_name=?,source_schedule_id=?,source_task_uid=(SELECT external_uid FROM project_schedule_tasks WHERE id=?) WHERE id=?')->execute([$name,(int)$task['schedule_id'],$taskId,$targetId]);
   else{$db->prepare('INSERT INTO project_stages(project_id,stage_code,stage_name,sort_order,source_schedule_id,source_task_uid) SELECT ?,?,?,?, ?,external_uid FROM project_schedule_tasks WHERE id=?')->execute([$pid,$code,$name,$taskId,(int)$task['schedule_id'],$taskId]);$targetId=(int)$db->lastInsertId();}
  } elseif($type==='discipline'){
   $targetId=(int)($_POST['discipline_id']??0);$q=$db->prepare('SELECT id FROM disciplines WHERE id=? AND active=1');$q->execute([$targetId]);if(!$q->fetchColumn())throw new RuntimeException('Chọn bộ môn hợp lệ.');
   $db->prepare('INSERT IGNORE INTO project_disciplines(project_id,discipline_id) VALUES(?,?)')->execute([$pid,$targetId]);
  } elseif($type==='unclassified'){$targetId=0;}
  else throw new RuntimeException('Loại cấu trúc không hợp lệ.');
  $db->prepare("INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) VALUES(?,?,'unclassified','suggested')")->execute([$taskId,$pid]);
  $status=$type==='unclassified'?'ignored':'confirmed';
  $db->prepare('UPDATE project_wbs_mappings SET target_type=?,target_id=?,mapping_status=?,mapping_note=?,confirmed_by=?,confirmed_at=NOW() WHERE schedule_task_id=?')->execute([$type,$targetId?:null,$status,trim((string)($_POST['mapping_note']??'')),(int)$_SESSION['uid'],$taskId]);
  header('Location: project_structure.php?project_id='.$pid.'&schedule_id='.(int)$task['schedule_id'].'&saved=1#task-'.$taskId);exit;
 }catch(Throwable $e){$error=$e->getMessage();}
}
$projects=$db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();$projectId=(int)($_GET['project_id']??($projects[0]['id']??0));
$q=$db->prepare('SELECT * FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC');$q->execute([$projectId]);$schedules=$q->fetchAll();$scheduleId=(int)($_GET['schedule_id']??($schedules[0]['id']??0));
if($scheduleId){$q=$db->prepare('INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) SELECT t.id,s.project_id,\'unclassified\',\'suggested\' FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.schedule_id=?');$q->execute([$scheduleId]);}
$q=$db->prepare('SELECT t.*,m.target_type,m.target_id,m.mapping_status,m.mapping_note FROM project_schedule_tasks t LEFT JOIN project_wbs_mappings m ON m.schedule_task_id=t.id WHERE t.schedule_id=? ORDER BY t.sort_order');$q->execute([$scheduleId]);$tasks=$q->fetchAll();
$q=$db->prepare('SELECT id,code,name FROM project_areas WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$areas=$q->fetchAll();
$q=$db->prepare('SELECT id,code,name FROM disciplines WHERE active=1 ORDER BY sort_order,name');$q->execute([]);$disciplines=$q->fetchAll();
if(isset($_GET['saved']))$notice='Đã lưu ánh xạ WBS. QLTK chưa tự thay đổi các nhánh chưa được bạn xác nhận.';
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cấu trúc dự án từ MPP · QLTK</title><style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}main{max-width:1400px;margin:20px auto;padding:0 14px}.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:14px}.muted{color:var(--muted)}.notice{background:#eef6ff;padding:10px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:10px;border-radius:8px}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.row>div{flex:1;min-width:200px}label{display:block;font-weight:bold;font-size:12px;margin:7px 0 4px}input,select{width:100%;padding:8px;border:1px solid #cbd6e3;border-radius:7px;background:#fff}button,.btn{background:var(--blue);color:white;border:0;border-radius:7px;padding:8px 12px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.tablewrap{overflow:auto}table{width:100%;border-collapse:collapse;min-width:1050px}th,td{padding:9px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{background:#f7f9fc;font-size:12px}td{font-size:13px}.task{min-width:260px}.small{font-size:11px;color:var(--muted)}.mapped{color:#187044;font-weight:bold}@media(max-width:700px){header{padding:12px}}</style>
<header><b>QLTK · Cấu trúc dự án từ MPP</b>　<a href="schedule.php?project_id=<?=ph($projectId)?>">← Tiến độ Project</a> · <a href="index.php">QLTK</a></header><main><h1>Ánh xạ WBS thành cấu trúc dự án</h1><p class="muted">MPP là nguồn xác định cấu trúc và trình tự. QLTK không tự đoán nhánh nào là khu vực, công trình, giai đoạn hay bộ môn; bạn xác nhận từng nhánh để tránh đồng bộ sai.</p>
<?php if($notice):?><p class="notice"><?=ph($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=ph($error)?></p><?php endif?>
<section class="card"><form method="get" class="row"><div><label>Dự án</label><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=ph($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=ph($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><div><label>Phiên bản MPP đã nhập</label><select name="schedule_id" onchange="this.form.submit()"><?php foreach($schedules as $s):?><option value="<?=ph($s['id'])?>" <?=$scheduleId===(int)$s['id']?'selected':''?>><?=ph(date('d/m/Y H:i',strtotime($s['imported_at'])).' · '.$s['source_filename'])?></option><?php endforeach?></select></div></form></section>
<section class="card"><p><b>Quy tắc:</b> Area → Building → Stage → Discipline → Task. Chỉ các nhánh được xác nhận mới tham gia cấu trúc dự án. Nhánh chưa phân loại vẫn được giữ nguyên trong lịch sử MPP.</p><div class="tablewrap"><table><tr><th>WBS</th><th>Nhánh công việc</th><th>Phân loại và ánh xạ</th><th>Trạng thái</th></tr>
<?php foreach($tasks as $t):?><tr id="task-<?=ph($t['id'])?>"><td><?=ph($t['outline_number'])?><div class="small">Cấp <?=ph($t['outline_level'])?> · <?= $t['is_summary']?'Nhóm':'Task' ?></div></td><td class="task"><?=str_repeat('　',min(8,(int)$t['outline_level']))?><?=ph($t['task_name'])?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=ph(pcs())?>"><input type="hidden" name="task_id" value="<?=ph($t['id'])?>"><div class="row"><div><label>Loại nhánh</label><select name="target_type"><?php foreach(['unclassified'=>'Chưa phân loại','area'=>'Khu vực','building'=>'Công trình','stage'=>'Giai đoạn thiết kế','discipline'=>'Bộ môn'] as $k=>$v):?><option value="<?=ph($k)?>" <?=($t['target_type']??'unclassified')===$k?'selected':''?>><?=ph($v)?></option><?php endforeach?></select></div><div><label>Mã (khu vực / công trình / giai đoạn)</label><input name="target_code" placeholder="VD: KV01 / KS01 / TKKT"></div><div><label>Tên tương ứng</label><input name="target_name" value="<?=ph($t['task_name'])?>"></div><div><label>Khu vực cha (nếu là công trình)</label><select name="area_id"><option value="0">-- Không chọn --</option><?php foreach($areas as $a):?><option value="<?=ph($a['id'])?>"><?=ph($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></div><div><label>Bộ môn (nếu là bộ môn)</label><select name="discipline_id"><option value="0">-- Chọn bộ môn --</option><?php foreach($disciplines as $d):?><option value="<?=ph($d['id'])?>"><?=ph($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></div></div><label>Ghi chú xác nhận</label><input name="mapping_note" value="<?=ph($t['mapping_note']??'')?>"><button type="submit">Lưu ánh xạ</button></form></td><td><?=ph($t['mapping_status']??'suggested')?><?php if(($t['mapping_status']??'')==='confirmed'):?><div class="small mapped">Đã xác nhận</div><?php endif?></td></tr><?php endforeach?>
<?php if(!$tasks):?><tr><td colspan="4" class="muted">Chưa có WBS. Hãy nhập XML từ Microsoft Project trước.</td></tr><?php endif?></table></div></section></main></html>
