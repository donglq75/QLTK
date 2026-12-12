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
function scd_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function scd_csrf():string{if(empty($_SESSION['current_drawings_csrf']))$_SESSION['current_drawings_csrf']=bin2hex(random_bytes(32));return $_SESSION['current_drawings_csrf'];}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');$error='';$notice='';
$roles=qltk_nav_roles($db);
$roleQ=$db->prepare("SELECT project_id,discipline_id,role_key FROM project_user_roles WHERE user_id=? AND active=1 AND ((role_key='specialist' AND project_id IS NOT NULL) OR (role_key='project_lead' AND project_id IS NOT NULL) OR (role_key='director' AND project_id IS NULL))");
$roleQ->execute([$userId]);$allAssignments=$roleQ->fetchAll();
$specialistAssignments=array_values(array_filter($allAssignments,static function($a){return $a['role_key']==='specialist';}));
$leadProjectIds=array_values(array_unique(array_map('intval',array_column(array_filter($allAssignments,static function($a){return $a['role_key']==='project_lead';}),'project_id'))));
$specialistProjectIds=array_values(array_unique(array_map('intval',array_column($specialistAssignments,'project_id'))));
$canSeeAll=$isAdmin||$roles['director'];
$visibleProjectIds=array_values(array_unique(array_merge($specialistProjectIds,$leadProjectIds)));
if(!$canSeeAll&&!$visibleProjectIds){http_response_code(403);exit('Tài khoản chưa được phân công Project để xem bản vẽ CURRENT.');}
$canAssess=$isAdmin||count($specialistAssignments)>0;
$canViewAssessments=$canAssess||$roles['project_lead']||$roles['director'];
$allowed=function(int $pid,int $did)use($isAdmin,$specialistAssignments):bool{
 if($isAdmin)return true;
 foreach($specialistAssignments as $a)if((int)$a['project_id']===$pid&&(int)$a['discipline_id']===$did)return true;
 return false;
};
$projectId=(int)($_GET['project_id']??$_POST['project_id']??0);
$areaId=(int)($_GET['area_id']??0);$buildingId=(int)($_GET['building_id']??0);$disciplineId=(int)($_GET['discipline_id']??0);$stageId=(int)($_GET['stage_id']??0);
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['current_drawings_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên làm việc hết hạn. Hãy tải lại trang.');
  if((string)($_POST['action']??'')==='assess_package'){
   if(!$canAssess)throw new RuntimeException('Bạn không có quyền đánh giá ảnh hưởng gói phát hành.');
   $assessmentId=(int)($_POST['assessment_id']??0);$decision=(string)($_POST['decision']??'');$notes=trim((string)($_POST['notes']??''));
   if(!in_array($decision,['not_needed','needs_update'],true))throw new RuntimeException('Lựa chọn đánh giá không hợp lệ.');
   $aq=$db->prepare("SELECT a.id,a.project_id,a.discipline_id,a.status,f.is_current,f.review_status
      FROM design_release_update_assessments a
      JOIN document_files f ON f.id=a.new_document_file_id WHERE a.id=? LIMIT 1");
   $aq->execute([$assessmentId]);$assessment=$aq->fetch();
   if(!$assessment||!$allowed((int)$assessment['project_id'],(int)$assessment['discipline_id']))throw new RuntimeException('Bạn không có quyền đánh giá gói này.');
   if($assessment['status']!=='pending')throw new RuntimeException('Đánh giá này đã được ghi nhận hoặc chỉ còn giá trị lưu vết.');
   if((int)$assessment['is_current']!==1||!in_array($assessment['review_status'],['approved','legacy_approved'],true))throw new RuntimeException('Phiên bản đề xuất không còn là CURRENT mới nhất. QLTK chỉ cho đánh giá phiên bản hiện hành đã duyệt.');
   $db->prepare("UPDATE design_release_update_assessments SET status=?,decision_by=?,decision_at=NOW(),notes=? WHERE id=? AND status='pending'")
      ->execute([$decision,$userId,$notes,$assessmentId]);
   $_SESSION['current_drawings_notice']=$decision==='needs_update'?'Đã ghi nhận gói cần cập nhật. Hãy lập gói phát hành mới, liên kết với gói cũ và bổ sung các bản vẽ phiên bản mới.':'Đã ghi nhận gói không cần cập nhật; snapshot phát hành cũ được giữ nguyên.';
   header('Location: specialist_current_drawings.php?project_id='.(int)($_POST['project_id']??0));exit;
  }
 }catch(Throwable $e){$error=$e->getMessage();}
}
if(isset($_SESSION['current_drawings_notice'])){$notice=(string)$_SESSION['current_drawings_notice'];unset($_SESSION['current_drawings_notice']);}
if($canSeeAll){$projects=$db->query("SELECT id,code,name FROM projects ORDER BY name")->fetchAll();}
else{
 $marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));
 $q=$db->prepare("SELECT id,code,name FROM projects WHERE id IN ($marks) ORDER BY name");
 $q->execute($visibleProjectIds);$projects=$q->fetchAll();
}
if($projectId>0&&!array_filter($projects,static function($p)use($projectId){return (int)$p['id']===$projectId;}))$projectId=0;
$sql="SELECT d.id document_id,d.project_id,d.discipline_id,p.code project_code,p.name project_name,d.doc_code,d.title,d.stage,d.discipline,di.code discipline_code,di.name discipline_name,
 pa.code area_code,pa.name area_name,pb.code building_code,pb.name building_name,ps.stage_code,ps.stage_name,pc.consultant_name,cp.package_code,cp.package_name,ct.contractor_code,ct.contractor_name,
 f.id file_id,f.revision,f.file_name,f.onedrive_url,f.uploaded_at
 FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')
 JOIN projects p ON p.id=d.project_id LEFT JOIN disciplines di ON di.id=d.discipline_id
 LEFT JOIN project_areas pa ON pa.id=d.project_area_id LEFT JOIN project_buildings pb ON pb.id=d.project_building_id
 LEFT JOIN project_stages ps ON ps.id=d.project_stage_id LEFT JOIN project_consultants pc ON pc.id=d.project_consultant_id LEFT JOIN project_contract_packages cp ON cp.id=d.project_contract_package_id LEFT JOIN project_contractors ct ON ct.id=d.project_contractor_id
 WHERE 1=1";
$args=[];
if($projectId>0){$sql.=" AND d.project_id=?";$args[]=$projectId;}
if(!$canSeeAll){
 $marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));
 $sql.=" AND d.project_id IN ($marks)";$args=array_merge($args,$visibleProjectIds);
}
if($areaId>0){$sql.=" AND d.project_area_id=?";$args[]=$areaId;}
if($buildingId>0){$sql.=" AND d.project_building_id=?";$args[]=$buildingId;}
if($disciplineId>0){$sql.=" AND d.discipline_id=?";$args[]=$disciplineId;}
if($stageId>0){$sql.=" AND d.project_stage_id=?";$args[]=$stageId;}
$sql.=' ORDER BY p.code,di.name,ps.sort_order,pa.code,pb.code,d.title';
$q=$db->prepare($sql);$q->execute($args);$currentDrawings=$q->fetchAll();
$filterSql="SELECT DISTINCT pa.id,pa.code,pa.name FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') LEFT JOIN project_areas pa ON pa.id=d.project_area_id WHERE 1=1";
$filterArgs=[];
if($projectId>0){$filterSql.=' AND d.project_id=?';$filterArgs[]=$projectId;}
if(!$canSeeAll){$marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));$filterSql.=" AND d.project_id IN ($marks)";$filterArgs=array_merge($filterArgs,$visibleProjectIds);}
$filterSql.=' AND pa.id IS NOT NULL ORDER BY pa.name,pa.code';$fq=$db->prepare($filterSql);$fq->execute($filterArgs);$areaOptions=$fq->fetchAll();
$filterSql="SELECT DISTINCT pb.id,pb.code,pb.name FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') JOIN project_buildings pb ON pb.id=d.project_building_id WHERE 1=1";
$filterArgs=[];if($projectId>0){$filterSql.=' AND d.project_id=?';$filterArgs[]=$projectId;}if(!$canSeeAll){$marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));$filterSql.=" AND d.project_id IN ($marks)";$filterArgs=array_merge($filterArgs,$visibleProjectIds);}$filterSql.=' ORDER BY pb.name,pb.code';$fq=$db->prepare($filterSql);$fq->execute($filterArgs);$buildingOptions=$fq->fetchAll();
$filterSql="SELECT DISTINCT di.id,di.code,di.name FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') JOIN disciplines di ON di.id=d.discipline_id WHERE 1=1";
$filterArgs=[];if($projectId>0){$filterSql.=' AND d.project_id=?';$filterArgs[]=$projectId;}if(!$canSeeAll){$marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));$filterSql.=" AND d.project_id IN ($marks)";$filterArgs=array_merge($filterArgs,$visibleProjectIds);}$filterSql.=' ORDER BY di.name';$fq=$db->prepare($filterSql);$fq->execute($filterArgs);$disciplineOptions=$fq->fetchAll();
$filterSql="SELECT DISTINCT ps.id,ps.stage_code,ps.stage_name,ps.sort_order FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') JOIN project_stages ps ON ps.id=d.project_stage_id WHERE 1=1";
$filterArgs=[];if($projectId>0){$filterSql.=' AND d.project_id=?';$filterArgs[]=$projectId;}if(!$canSeeAll){$marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));$filterSql.=" AND d.project_id IN ($marks)";$filterArgs=array_merge($filterArgs,$visibleProjectIds);}$filterSql.=' ORDER BY ps.sort_order,ps.stage_name';$fq=$db->prepare($filterSql);$fq->execute($filterArgs);$stageOptions=$fq->fetchAll();
$assessmentSql="SELECT a.*,rp.package_code,rp.title package_title,rp.purpose,rp.released_at,
 d.doc_code,d.title drawing_title,oldf.revision old_revision,newf.revision new_revision,
 newf.is_current,newf.review_status,di.name discipline_name,p.code project_code,p.name project_name
 FROM design_release_update_assessments a
 JOIN design_release_packages rp ON rp.id=a.package_id
 JOIN document_files newf ON newf.id=a.new_document_file_id
 JOIN documents d ON d.id=newf.document_id
 JOIN document_files oldf ON oldf.id=a.old_document_file_id
 JOIN disciplines di ON di.id=a.discipline_id
 JOIN projects p ON p.id=a.project_id
 WHERE a.status IN ('pending','superseded','needs_update','not_needed')";
$assessmentArgs=[];$assessments=[];
if($canViewAssessments){
 if($projectId>0){$assessmentSql.=' AND a.project_id=?';$assessmentArgs[]=$projectId;}
 if(!$canSeeAll){
  $scopeParts=[];
  if($leadProjectIds){
   $marks=implode(',',array_fill(0,count($leadProjectIds),'?'));
   $scopeParts[]='a.project_id IN ('.$marks.')';
   foreach($leadProjectIds as $leadProjectId)$assessmentArgs[]=(int)$leadProjectId;
  }
  foreach($specialistAssignments as $assignment){
   $scopeParts[]='(a.project_id=? AND a.discipline_id=?)';
   $assessmentArgs[]=(int)$assignment['project_id'];
   $assessmentArgs[]=(int)$assignment['discipline_id'];
  }
  $assessmentSql.=$scopeParts?' AND ('.implode(' OR ',$scopeParts).')':' AND 1=0';
 }
 $assessmentSql.=' ORDER BY a.created_at DESC';
 $aq=$db->prepare($assessmentSql);$aq->execute($assessmentArgs);$assessments=$aq->fetchAll();
}
?><!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bản vẽ CURRENT · QLTK</title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}main{max-width:1200px;margin:22px auto;padding:0 15px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:17px;margin-bottom:14px}h1{font-size:25px}.muted,small{color:var(--muted);font-size:13px}.filter{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.filter select{min-width:260px}select,input,textarea{padding:9px;border:1px solid #cbd6e3;border-radius:7px;font:14px Arial;color:var(--ink);max-width:100%}button,.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:7px;padding:9px 12px;font-weight:bold;text-decoration:none;cursor:pointer}.secondary{background:#edf3fa;color:var(--blue)}.notice{padding:11px;background:#edf6ff;border-radius:8px}.error{padding:11px;background:#fff0f0;color:#8e2525;border-radius:8px}.scroll{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;color:#52657c;background:#f7f9fc}td{font-size:13px}.actions{display:flex;gap:6px;flex-wrap:wrap}.assessment{border:1px solid var(--line);border-radius:9px;padding:12px;margin:10px 0}.assessment form{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.assessment textarea{min-width:230px;flex:1}a{color:var(--blue)}@media(max-width:700px){main{margin:12px auto}.card{padding:12px}}
</style></head><body>
<?php qltk_render_app_nav($db,'current_drawings',(string)($cfg['app_name']??'QLTK')); ?>
<main><h1>Quản lý bản vẽ CURRENT</h1>
<p class="muted">Danh sách toàn bộ bản vẽ CURRENT đã được GĐB duyệt trong phạm vi Project được phân công hoặc phạm vi quản lý. CV chỉ được cập nhật bản vẽ thuộc bộ môn mình phụ trách; CN và GĐB có quyền tra cứu toàn bộ bộ môn trong phạm vi được giao. Dùng nút Cập nhật để tạo phiên bản tiếp theo; bản cũ chỉ được chuyển ARCHIVE sau khi phiên bản mới qua duyệt cấp cuối.</p>
<?php if($notice):?><p class="notice"><?=scd_h($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=scd_h($error)?></p><?php endif?>
<section class="card"><form class="filter" method="get">
<label>Project<br><select name="project_id" onchange="this.form.submit()"><option value="0">Tất cả Project được xem</option><?php foreach($projects as $p):?><option value="<?=$p['id']?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=scd_h($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label>
<label>Khu vực<br><select name="area_id"><option value="0">Tất cả khu vực</option><?php foreach($areaOptions as $o):?><option value="<?=$o['id']?>" <?=$areaId===(int)$o['id']?'selected':''?>><?=scd_h(trim(($o['code']??'').' · '.($o['name']??''),' ·'))?></option><?php endforeach?></select></label>
<label>Công trình<br><select name="building_id"><option value="0">Tất cả công trình</option><?php foreach($buildingOptions as $o):?><option value="<?=$o['id']?>" <?=$buildingId===(int)$o['id']?'selected':''?>><?=scd_h(trim(($o['code']??'').' · '.($o['name']??''),' ·'))?></option><?php endforeach?></select></label>
<label>Bộ môn<br><select name="discipline_id"><option value="0">Tất cả bộ môn</option><?php foreach($disciplineOptions as $o):?><option value="<?=$o['id']?>" <?=$disciplineId===(int)$o['id']?'selected':''?>><?=scd_h(($o['code']??'').' · '.($o['name']??''))?></option><?php endforeach?></select></label>
<label>Giai đoạn thiết kế<br><select name="stage_id"><option value="0">Tất cả giai đoạn</option><?php foreach($stageOptions as $o):?><option value="<?=$o['id']?>" <?=$stageId===(int)$o['id']?'selected':''?>><?=scd_h(($o['stage_code']??'').' · '.($o['stage_name']??''))?></option><?php endforeach?></select></label>
<button type="submit">Lọc</button><a class="btn secondary" href="specialist_current_drawings.php">Xóa lọc</a>
</form></section>
<section class="card"><h2>Bản vẽ CURRENT (<?=count($currentDrawings)?>)</h2><div class="scroll"><table><tr><th>Project / WBS</th><th>Bản vẽ</th><th>Bộ môn / giai đoạn</th><th>Phiên bản CURRENT</th><th>Thao tác</th></tr>
<?php foreach($currentDrawings as $d):?><tr><td><b><?=scd_h($d['project_code'])?> · <?=scd_h($d['project_name'])?></b><br><?=scd_h(($d['area_code']?:'Toàn khu vực').' / '.($d['building_code']?:'Toàn công trình'))?></td><td><b><?=scd_h($d['doc_code'])?></b><br><?=scd_h($d['title'])?></td><td><?=scd_h($d['discipline_name'])?><br><?=scd_h($d['stage_name']?:$d['stage'])?><br><?php if(!empty($d['package_code'])):?><small>Gói thầu: <?=scd_h($d['package_code'].' · '.$d['package_name'])?><br>Nhà thầu: <?=scd_h(($d['contractor_code']??'').' · '.($d['contractor_name']??''))?></small><?php else:?><small>TVTK: <?=scd_h($d['consultant_name'])?></small><?php endif?></td><td><b><?=scd_h($d['revision'])?></b><br><a href="<?=scd_h($d['onedrive_url'])?>" target="_blank" rel="noopener"><?=scd_h($d['file_name'])?></a></td><td><div class="actions"><?php if($allowed((int)$d['project_id'],(int)$d['discipline_id'])):?><a class="btn" href="upload_compose.php?project_id=<?=$d['project_id']?>&update_document_id=<?=$d['document_id']?>">Cập nhật</a><?php else:?><span class="muted">Chỉ xem</span><?php endif?><a class="btn secondary" href="document_library.php">Lịch sử</a></div></td></tr><?php endforeach?>
<?php if(!$currentDrawings):?><tr><td colspan="5" class="muted">Không có bản vẽ CURRENT trong phạm vi được phân công.</td></tr><?php endif?></table></div></section>
<?php if($canViewAssessments):?><section class="card"><h2>Theo dõi thay đổi bản vẽ trong các gói đã phát hành (<?=count($assessments)?>)</h2><p class="muted">QLTK giữ nguyên snapshot của gói cũ. Chỉ phiên bản CURRENT mới nhất đã được duyệt mới được đánh giá để cập nhật. Các phiên bản trung gian (ví dụ v2 khi v3 đã là CURRENT) chỉ hiển thị để lưu vết, không được chọn làm tài liệu phát hành.</p>
<?php foreach($assessments as $a):?>
<?php $isLatest=((int)$a['is_current']===1&&in_array($a['review_status'],['approved','legacy_approved'],true));$assessmentStatus=(string)$a['status'];$canDecide=($canAssess&&$allowed((int)$a['project_id'],(int)$a['discipline_id'])&&$assessmentStatus==='pending'&&$isLatest);?>
<div class="assessment"><b><?=scd_h($a['project_code'].' · '.$a['package_code'].' · '.$a['package_title'])?></b><div><?=scd_h($a['drawing_title'].' · '.$a['old_revision'].' → '.$a['new_revision'])?> · <?=scd_h($a['discipline_name'])?></div><small>Phát hành gốc: <?=scd_h($a['released_at'])?></small><div style="margin-top:7px">
<?php if($assessmentStatus==='superseded'||($assessmentStatus==='pending'&&!$isLatest)):?><span class="muted"><b>Phiên bản trung gian – CHỈ LƯU VẾT</b>. Không đưa vào gói phát hành cập nhật.</span>
<?php elseif($assessmentStatus==='needs_update'):?><span class="muted"><b>Đã xác nhận cần cập nhật</b></span>
<?php elseif($assessmentStatus==='not_needed'):?><span class="muted"><b>Đã xác nhận không cần cập nhật</b></span>
<?php else:?><span class="muted"><b>Phiên bản CURRENT mới nhất – chờ đánh giá</b></span><?php endif?></div>
<?php if($canDecide):?><form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=scd_h(scd_csrf())?>"><input type="hidden" name="action" value="assess_package"><input type="hidden" name="assessment_id" value="<?=$a['id']?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><select name="decision" required><option value="">-- Đánh giá --</option><option value="not_needed">Không cần cập nhật</option><option value="needs_update">Cần cập nhật</option></select><textarea name="notes" rows="2" maxlength="2000" placeholder="Lý do / phạm vi ảnh hưởng (không bắt buộc)"></textarea><button type="submit">Ghi nhận</button><a class="btn secondary" href="release_packages.php?project_id=<?=$a['project_id']?>&package_id=<?=$a['package_id']?>">Mở gói cũ</a></form>
<?php else:?><div class="actions" style="margin-top:8px"><a class="btn secondary" href="release_packages.php?project_id=<?=$a['project_id']?>&package_id=<?=$a['package_id']?>">Mở gói cũ</a></div><?php endif?></div><?php endforeach?>
<?php if(!$assessments):?><p class="muted">Chưa có gói phát hành nào cần theo dõi thay đổi bản vẽ.</p><?php endif?></section><?php endif?>
</main></body></html>