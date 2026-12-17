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
if(!$canSeeAll&&!$visibleProjectIds){http_response_code(403);exit(qltk_t('Tài khoản chưa được phân công Project để xem bản vẽ CURRENT.'));}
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
  if(!hash_equals((string)($_SESSION['current_drawings_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên làm việc hết hạn. Hãy tải lại trang.'));
  if((string)($_POST['action']??'')==='review_update_proposal'){
   $packageId=(int)($_POST['package_id']??0);$decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));
   if(!in_array($decision,['approved','rejected'],true))throw new RuntimeException(qltk_t('Quyết định phê duyệt đề xuất không hợp lệ.'));
   $pq=$db->prepare("SELECT id,project_id,purpose,status,update_proposal_status,update_proposal_requested_by,package_code FROM design_release_packages WHERE id=? LIMIT 1");$pq->execute([$packageId]);$proposal=$pq->fetch();
   if(!$proposal||$proposal['status']!=='released')throw new RuntimeException(qltk_t('Không tìm thấy gói nguồn đã phát hành.'));
   $leadQ=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$leadQ->execute([$userId,(int)$proposal['project_id']]);$isProjectLead=(bool)$leadQ->fetchColumn();
   $directorQ=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id IS NULL AND role_key='director' AND active=1 LIMIT 1");$directorQ->execute([$userId]);$isProjectDirector=(bool)$directorQ->fetchColumn();
   $isExternal=$proposal['purpose']!=='coordination_internal';
   if($proposal['update_proposal_status']==='pending_lead'&&$isProjectLead){
    if($decision==='rejected'){$next='rejected';$db->prepare("UPDATE design_release_packages SET update_proposal_status='rejected',update_proposal_lead_by=?,update_proposal_lead_at=NOW() WHERE id=?")->execute([$userId,$packageId]);}
    elseif($isExternal){$next='pending_director';$db->prepare("UPDATE design_release_packages SET update_proposal_status='pending_director',update_proposal_lead_by=?,update_proposal_lead_at=NOW() WHERE id=?")->execute([$userId,$packageId]);}
    else{$next='approved';$db->prepare("UPDATE design_release_packages SET update_proposal_status='approved',update_proposal_lead_by=?,update_proposal_lead_at=NOW() WHERE id=?")->execute([$userId,$packageId]);}
   }elseif($proposal['update_proposal_status']==='pending_director'&&$isExternal&&$isProjectDirector){
    $next=$decision==='approved'?'approved':'rejected';
    $db->prepare("UPDATE design_release_packages SET update_proposal_status=?,update_proposal_director_by=?,update_proposal_director_at=NOW() WHERE id=?")->execute([$next,$userId,$packageId]);
   }else{throw new RuntimeException(qltk_t('Bạn không có thẩm quyền hoặc đề xuất không còn ở bước chờ duyệt của bạn.'));}
   $eventText=qltk_t('Đề xuất cập nhật gói').' '.$proposal['package_code'].' · '.qltk_t($decision==='approved'?'Đồng ý':'Không đồng ý').($comments!==''?' · '.$comments:'').' · '.qltk_t('Trạng thái:').' '.qltk_t($next==='pending_director'?'Chờ GĐB duyệt':($next==='approved'?'Đã duyệt':'Đã từ chối'));
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'update_proposal_review',?,?,?,?)")->execute([$packageId,$proposal['update_proposal_status'],$next,$userId,$eventText]);
   try{
    if($next==='pending_director'){$targets=$db->query("SELECT user_id FROM project_user_roles WHERE role_key='director' AND project_id IS NULL AND active=1")->fetchAll(PDO::FETCH_COLUMN);qltk_create_project_notifications($db,(int)$proposal['project_id'],'action_required',qltk_t('Đề xuất cập nhật gói chờ GĐB duyệt'),qltk_t('CNDA đã duyệt đề xuất cập nhật gói').' '.$proposal['package_code'].'. '.qltk_t('GĐB vui lòng xem xét tại mục Bản vẽ CURRENT.'),'specialist_current_drawings.php?project_id='.(int)$proposal['project_id'],array_map('intval',$targets),'release_update_proposal',$packageId);}
    elseif($next==='rejected'&&!empty($proposal['update_proposal_requested_by'])){qltk_create_project_notifications($db,(int)$proposal['project_id'],'action_required',qltk_t('Đề xuất cập nhật gói đã bị từ chối'),qltk_t('Đề xuất cập nhật gói').' '.$proposal['package_code'].' '.qltk_t('đã bị từ chối. Vui lòng xem ý kiến xử lý tại Bản vẽ CURRENT.'),'specialist_current_drawings.php?project_id='.(int)$proposal['project_id'],[(int)$proposal['update_proposal_requested_by']],'release_update_proposal',$packageId);}
   }catch(Throwable $notifyError){error_log('[QLTK_UPDATE_PROPOSAL_REVIEW_NOTIFY] '.$notifyError->getMessage());}
   $_SESSION['current_drawings_notice']=$next==='approved'?qltk_t('Đề xuất đã được phê duyệt. QLTK đang khởi tạo gói cập nhật từ snapshot gói nguồn.'):($next==='pending_director'?qltk_t('CNDA đã duyệt đề xuất. Đề xuất đã chuyển GĐB phê duyệt.'):qltk_t('Đề xuất cập nhật đã bị từ chối.'));
   if($next==='approved'){header('Location: release_packages.php?project_id='.(int)$proposal['project_id'].'&package_id='.$packageId.'&auto_create_update=1');exit;}
   header('Location: specialist_current_drawings.php?project_id='.(int)$proposal['project_id']);exit;
  }
  if((string)($_POST['action']??'')==='assess_package'){
   if(!$canAssess)throw new RuntimeException(qltk_t('Bạn không có quyền đánh giá ảnh hưởng gói phát hành.'));
   $assessmentId=(int)($_POST['assessment_id']??0);$decision=(string)($_POST['decision']??'');$notes=trim((string)($_POST['notes']??''));
   if(!in_array($decision,['not_needed','needs_update'],true))throw new RuntimeException(qltk_t('Lựa chọn đánh giá không hợp lệ.'));
   $aq=$db->prepare("SELECT a.id,a.project_id,a.package_id,a.discipline_id,a.status,f.is_current,f.review_status
      FROM design_release_update_assessments a
      JOIN document_files f ON f.id=a.new_document_file_id WHERE a.id=? LIMIT 1");
   $aq->execute([$assessmentId]);$assessment=$aq->fetch();
   if(!$assessment||!$allowed((int)$assessment['project_id'],(int)$assessment['discipline_id']))throw new RuntimeException(qltk_t('Bạn không có quyền đánh giá gói này.'));
   if($assessment['status']!=='pending')throw new RuntimeException(qltk_t('Đánh giá này đã được ghi nhận hoặc chỉ còn giá trị lưu vết.'));
   if((int)$assessment['is_current']!==1||!in_array($assessment['review_status'],['approved','legacy_approved'],true))throw new RuntimeException(qltk_t('Phiên bản đề xuất không còn là CURRENT mới nhất. QLTK chỉ cho đánh giá phiên bản hiện hành đã duyệt.'));
   $db->beginTransaction();
   $db->prepare("UPDATE design_release_update_assessments SET status=?,decision_by=?,decision_at=NOW(),notes=? WHERE id=? AND status='pending'")
      ->execute([$decision,$userId,$notes,$assessmentId]);
   if($decision==='needs_update'){
    $stateQ=$db->prepare("SELECT rp.update_proposal_status,(SELECT COUNT(*) FROM design_release_package_references pr JOIN design_release_packages up ON up.id=pr.package_id WHERE pr.referenced_package_id=rp.id AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%' AND up.status IN ('draft','returned_to_specialist','pending_lead','pending_director','approved_for_release')) active_update_count FROM design_release_packages rp WHERE rp.id=? AND rp.status='released' FOR UPDATE");
    $stateQ->execute([(int)$assessment['package_id']]);$proposalState=$stateQ->fetch();
    $resetProposal=$proposalState&&(int)$proposalState['active_update_count']===0&&in_array((string)$proposalState['update_proposal_status'],['none','rejected','approved'],true);
    $db->prepare("UPDATE design_release_packages SET update_proposal_requested_by=IF(?=1,?,update_proposal_requested_by),update_proposal_requested_at=IF(?=1,NOW(),update_proposal_requested_at),update_proposal_lead_by=IF(?=1,NULL,update_proposal_lead_by),update_proposal_lead_at=IF(?=1,NULL,update_proposal_lead_at),update_proposal_director_by=IF(?=1,NULL,update_proposal_director_by),update_proposal_director_at=IF(?=1,NULL,update_proposal_director_at),update_proposal_status=IF(?=1,'pending_lead',update_proposal_status) WHERE id=? AND status='released'")
      ->execute([(int)$resetProposal,$userId,(int)$resetProposal,(int)$resetProposal,(int)$resetProposal,(int)$resetProposal,(int)$resetProposal,(int)$resetProposal,(int)$assessment['package_id']]);
   }
   $db->commit();
   if($decision==='needs_update'){
    try{$notifyQ=$db->prepare("SELECT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1");$notifyQ->execute([(int)$assessment['project_id']]);qltk_create_project_notifications($db,(int)$assessment['project_id'],'action_required','Đề xuất cập nhật gói phát hành cần CNDA duyệt','Một chuyên viên đã đề xuất cập nhật gói phát hành. Vui lòng xem xét tại mục Bản vẽ CURRENT.','specialist_current_drawings.php?project_id='.(int)$assessment['project_id'],array_map('intval',$notifyQ->fetchAll(PDO::FETCH_COLUMN)),'release_update_proposal',(int)$assessment['package_id']);}catch(Throwable $notifyError){error_log('[QLTK_UPDATE_PROPOSAL_NOTIFY] '.$notifyError->getMessage());}
   }
   $_SESSION['current_drawings_notice']=$decision==='needs_update'?qltk_t('Đã gửi đề xuất cập nhật gói phát hành. Gói đang chờ cấp có thẩm quyền phê duyệt; sau khi duyệt, QLTK sẽ tự tạo gói cập nhật.'):qltk_t('Đã ghi nhận gói không cần cập nhật; snapshot phát hành cũ được giữ nguyên.');
   header('Location: specialist_current_drawings.php?project_id='.(int)($_POST['project_id']??0));exit;
  }
 }catch(Throwable $e){$error=qltk_t($e->getMessage());}
}
if(isset($_SESSION['current_drawings_notice'])){$notice=(string)$_SESSION['current_drawings_notice'];unset($_SESSION['current_drawings_notice']);}
if($canSeeAll){$projects=$db->query("SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name")->fetchAll();}
else{
 $marks=implode(',',array_fill(0,count($visibleProjectIds),'?'));
 $q=$db->prepare("SELECT id,code,name FROM projects WHERE id IN ($marks) AND archived_at IS NULL ORDER BY name");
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
 WHERE p.archived_at IS NULL";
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
$assessmentSql="SELECT a.*,rp.package_code,rp.title package_title,rp.purpose,rp.released_at,rp.update_proposal_status,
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
?><!doctype html><html lang="<?=scd_h(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=scd_h(qltk_t('Bản vẽ CURRENT · QLTK'))?></title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}main{max-width:1200px;margin:22px auto;padding:0 15px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:17px;margin-bottom:14px}h1{font-size:25px}.muted,small{color:var(--muted);font-size:13px}.filter{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.filter select{min-width:260px}select,input,textarea{padding:9px;border:1px solid #cbd6e3;border-radius:7px;font:14px Arial;color:var(--ink);max-width:100%}button,.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:7px;padding:9px 12px;font-weight:bold;text-decoration:none;cursor:pointer}.secondary{background:#edf3fa;color:var(--blue)}.notice{padding:11px;background:#edf6ff;border-radius:8px}.error{padding:11px;background:#fff0f0;color:#8e2525;border-radius:8px}.scroll{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;color:#52657c;background:#f7f9fc}td{font-size:13px}.actions{display:flex;gap:6px;flex-wrap:wrap}.assessment{border:1px solid var(--line);border-radius:9px;padding:12px;margin:10px 0}.assessment form{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.assessment textarea{min-width:230px;flex:1}a{color:var(--blue)}@media(max-width:700px){main{margin:12px auto}.card{padding:12px}}
</style></head><body>
<?php qltk_render_app_nav($db,'current_drawings',(string)($cfg['app_name']??'QLTK')); ?>
<main><h1><?=qltk_t('Quản lý bản vẽ CURRENT')?></h1>
<p class="muted"><?=qltk_t('Danh sách toàn bộ bản vẽ CURRENT đã được GĐB duyệt trong phạm vi Project được phân công hoặc phạm vi quản lý. CV chỉ được cập nhật bản vẽ thuộc bộ môn mình phụ trách; CN và GĐB có quyền tra cứu toàn bộ bộ môn trong phạm vi được giao. Dùng nút Cập nhật để tạo phiên bản tiếp theo; bản cũ chỉ được chuyển ARCHIVE sau khi phiên bản mới qua duyệt cấp cuối.')?></p>
<?php if($notice):?><p class="notice"><?=scd_h($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=scd_h($error)?></p><?php endif?>
<section class="card"><form class="filter" method="get">
<label><?=qltk_t('Project')?> <br><select name="project_id" onchange="this.form.submit()"><option value="0"><?=qltk_t('Tất cả Project được xem')?></option><?php foreach($projects as $p):?><option value="<?=$p['id']?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=scd_h($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label>
<label><?=qltk_t('Khu vực')?> <br><select name="area_id"><option value="0"><?=qltk_t('Tất cả khu vực')?></option><?php foreach($areaOptions as $o):?><option value="<?=$o['id']?>" <?=$areaId===(int)$o['id']?'selected':''?>><?=scd_h(trim(($o['code']??'').' · '.($o['name']??''),' ·'))?></option><?php endforeach?></select></label>
<label><?=qltk_t('Công trình')?> <br><select name="building_id"><option value="0"><?=qltk_t('Tất cả công trình')?></option><?php foreach($buildingOptions as $o):?><option value="<?=$o['id']?>" <?=$buildingId===(int)$o['id']?'selected':''?>><?=scd_h(trim(($o['code']??'').' · '.($o['name']??''),' ·'))?></option><?php endforeach?></select></label>
<label><?=qltk_t('Bộ môn')?> <br><select name="discipline_id"><option value="0"><?=qltk_t('Tất cả bộ môn')?></option><?php foreach($disciplineOptions as $o):?><option value="<?=$o['id']?>" <?=$disciplineId===(int)$o['id']?'selected':''?>><?=scd_h(($o['code']??'').' · '.($o['name']??''))?></option><?php endforeach?></select></label>
<label><?=qltk_t('Giai đoạn thiết kế')?> <br><select name="stage_id"><option value="0"><?=qltk_t('Tất cả giai đoạn')?></option><?php foreach($stageOptions as $o):?><option value="<?=$o['id']?>" <?=$stageId===(int)$o['id']?'selected':''?>><?=scd_h(($o['stage_code']??'').' · '.($o['stage_name']??''))?></option><?php endforeach?></select></label>
<button type="submit"><?=qltk_t('Lọc')?></button><a class="btn secondary" href="specialist_current_drawings.php"><?=qltk_t('Xóa lọc')?></a>
</form></section>
<section class="card"><h2><?=qltk_t('Bản vẽ CURRENT')?> (<?=count($currentDrawings)?>)</h2><div class="scroll"><table><tr><th><?=qltk_t('Project / WBS')?></th><th><?=qltk_t('Bản vẽ')?></th><th><?=qltk_t('Bộ môn / giai đoạn')?></th><th><?=qltk_t('Phiên bản CURRENT')?></th><th><?=qltk_t('Thao tác')?></th></tr>
<?php foreach($currentDrawings as $d):?><tr><td><b><?=scd_h($d['project_code'])?> · <?=scd_h($d['project_name'])?></b><br><?=scd_h(($d['area_code']?:qltk_t('Toàn khu vực')).' / '.($d['building_code']?:qltk_t('Toàn công trình')))?></td><td><b><?=scd_h($d['doc_code'])?></b><br><?=scd_h($d['title'])?></td><td><?=scd_h($d['discipline_name'])?><br><?=scd_h($d['stage_name']?:$d['stage'])?><br><?php if(!empty($d['package_code'])):?><small><?=qltk_t('Gói thầu')?>: <?=scd_h($d['package_code'].' · '.$d['package_name'])?><br><?=qltk_t('Nhà thầu')?>: <?=scd_h(($d['contractor_code']??'').' · '.($d['contractor_name']??''))?></small><?php else:?><small><?=qltk_t('TVTK')?>: <?=scd_h($d['consultant_name'])?></small><?php endif?></td><td><b><?=scd_h($d['revision'])?></b><br><a href="<?=scd_h($d['onedrive_url'])?>" target="_blank" rel="noopener"><?=scd_h($d['file_name'])?></a></td><td><div class="actions"><?php if($allowed((int)$d['project_id'],(int)$d['discipline_id'])):?><a class="btn" href="upload_compose.php?project_id=<?=$d['project_id']?>&update_document_id=<?=$d['document_id']?>"><?=qltk_t('Cập nhật')?></a><?php else:?><span class="muted"><?=qltk_t('Chỉ xem')?></span><?php endif?><a class="btn secondary" href="document_library.php"><?=qltk_t('Lịch sử')?></a></div></td></tr><?php endforeach?>
<?php if(!$currentDrawings):?><tr><td colspan="5" class="muted"><?=qltk_t('Không có bản vẽ CURRENT trong phạm vi được phân công.')?></td></tr><?php endif?></table></div></section>
<?php if($canViewAssessments):?><section class="card"><h2><?=qltk_t('Theo dõi thay đổi bản vẽ trong các gói đã phát hành')?> (<?=count($assessments)?>)</h2><p class="muted"><?=qltk_t('QLTK giữ nguyên snapshot của gói cũ. Chỉ phiên bản CURRENT mới nhất đã được duyệt mới được đánh giá để cập nhật. Các phiên bản trung gian (ví dụ v2 khi v3 đã là CURRENT) chỉ hiển thị để lưu vết, không được chọn làm tài liệu phát hành.')?></p>
<?php foreach($assessments as $a):?>
<?php $isLatest=((int)$a['is_current']===1&&in_array($a['review_status'],['approved','legacy_approved'],true));$assessmentStatus=(string)$a['status'];$canDecide=($canAssess&&$allowed((int)$a['project_id'],(int)$a['discipline_id'])&&$assessmentStatus==='pending'&&$isLatest);?>
<div class="assessment"><b><?=scd_h($a['project_code'].' · '.$a['package_code'].' · '.$a['package_title'])?></b><div><?=scd_h($a['drawing_title'].' · '.$a['old_revision'].' → '.$a['new_revision'])?> · <?=scd_h($a['discipline_name'])?></div><small><?=qltk_t('Phát hành gốc')?>: <?=scd_h($a['released_at'])?></small><div style="margin-top:7px">
<?php if($assessmentStatus==='superseded'||($assessmentStatus==='pending'&&!$isLatest)):?><span class="muted"><b><?=qltk_t('Phiên bản trung gian – CHỈ LƯU VẾT')?></b>. <?=qltk_t('Không đưa vào gói phát hành cập nhật.')?></span>
<?php elseif($assessmentStatus==='needs_update'):?><span class="muted"><b><?=qltk_t('Đã xác nhận cần cập nhật')?></b></span><?php if(($a['update_proposal_status']??'')==='pending_lead'):?><small> · <?=qltk_t('Chờ CNDA phê duyệt đề xuất')?></small><?php elseif(($a['update_proposal_status']??'')==='pending_director'):?><small> · <?=qltk_t('CNDA đã duyệt, chờ GĐB phê duyệt')?></small><?php elseif(($a['update_proposal_status']??'')==='approved'):?><small> · <?=qltk_t('Đã duyệt chủ trương, QLTK tạo gói cập nhật')?></small><?php elseif(($a['update_proposal_status']??'')==='rejected'):?><small> · <?=qltk_t('Đề xuất cập nhật bị từ chối')?></small><?php endif?>
<?php elseif($assessmentStatus==='not_needed'):?><span class="muted"><b><?=qltk_t('Đã xác nhận không cần cập nhật')?></b></span>
<?php else:?><span class="muted"><b><?=qltk_t('Phiên bản CURRENT mới nhất – chờ đánh giá')?></b></span><?php endif?></div>
<?php if($canDecide):?><form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=scd_h(scd_csrf())?>"><input type="hidden" name="action" value="assess_package"><input type="hidden" name="assessment_id" value="<?=$a['id']?>"><input type="hidden" name="project_id" value="<?=$projectId?>"><select name="decision" required><option value=""><?=qltk_t('-- Đánh giá --')?></option><option value="not_needed"><?=qltk_t('Không cần cập nhật')?></option><option value="needs_update"><?=qltk_t('Cần cập nhật')?></option></select><textarea name="notes" rows="2" maxlength="2000" placeholder="<?=scd_h(qltk_t('Lý do / phạm vi ảnh hưởng (không bắt buộc)'))?>"></textarea><button type="submit"><?=qltk_t('Ghi nhận')?></button><a class="btn secondary" href="release_packages.php?project_id=<?=$a['project_id']?>&package_id=<?=$a['package_id']?>"><?=qltk_t('Mở gói cũ')?></a></form>
<?php else:?><div class="actions" style="margin-top:8px"><a class="btn secondary" href="release_packages.php?project_id=<?=$a['project_id']?>&package_id=<?=$a['package_id']?>"><?=qltk_t('Mở gói cũ')?></a></div><?php endif?>
<?php if(($a['status']??'')==='needs_update'&&($a['update_proposal_status']??'')==='pending_lead'&&in_array((int)$a['project_id'],$leadProjectIds,true)):?><form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=scd_h(scd_csrf())?>"><input type="hidden" name="action" value="review_update_proposal"><input type="hidden" name="package_id" value="<?=$a['package_id']?>"><textarea name="comments" rows="2" maxlength="2000" placeholder="<?=scd_h(qltk_t('Ý kiến CNDA (không bắt buộc)'))?>"></textarea><button name="decision" value="approved" type="submit"><?=qltk_t('CNDA duyệt đề xuất')?></button><button name="decision" value="rejected" type="submit" class="secondary"><?=qltk_t('Từ chối')?></button></form>
<?php elseif(($a['status']??'')==='needs_update'&&($a['update_proposal_status']??'')==='pending_director'&&$roles['director']):?><form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=scd_h(scd_csrf())?>"><input type="hidden" name="action" value="review_update_proposal"><input type="hidden" name="package_id" value="<?=$a['package_id']?>"><textarea name="comments" rows="2" maxlength="2000" placeholder="<?=scd_h(qltk_t('Ý kiến GĐB (không bắt buộc)'))?>"></textarea><button name="decision" value="approved" type="submit"><?=qltk_t('GĐB duyệt đề xuất')?></button><button name="decision" value="rejected" type="submit" class="secondary"><?=qltk_t('Từ chối')?></button></form><?php endif?></div><?php endforeach?>
<?php if(!$assessments):?><p class="muted"><?=qltk_t('Chưa có gói phát hành nào cần theo dõi thay đổi bản vẽ.')?></p><?php endif?></section><?php endif?>
</main></body></html>