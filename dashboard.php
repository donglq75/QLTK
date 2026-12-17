<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
require_once __DIR__.'/app_nav.php';
$roles=qltk_nav_roles($db);
if($roles['admin']){header('Location: index.php?page=home');exit;}
if(!$roles['specialist']&&!$roles['project_lead']&&!$roles['director']){http_response_code(403);exit(qltk_t('Tài khoản chưa được phân công chức năng trong QLTK.'));}
$userId=(int)$_SESSION['uid'];
$specialistDraftRows=[];
if($roles['specialist']){
 $draftQ=$db->prepare("SELECT cd.id,cd.project_id,cd.scope_type,cd.updated_at,p.code project_code,p.name project_name,di.code discipline_code,di.name discipline_name,COALESCE(ps.stage_code,'SHOP') stage_code,COALESCE(ps.stage_name,'Shop Drawing') stage_name,COALESCE(pc.consultant_code,ct.contractor_code) party_code,COALESCE(pc.consultant_name,ct.contractor_name) party_name,cp.package_code,(SELECT COUNT(*) FROM compose_draft_pages pg WHERE pg.draft_id=cd.id) page_count,(SELECT COUNT(*) FROM compose_draft_pages pg WHERE pg.draft_id=cd.id AND pg.status='submitted') submitted_count FROM compose_drafts cd JOIN projects p ON p.id=cd.project_id AND p.archived_at IS NULL JOIN disciplines di ON di.id=cd.discipline_id LEFT JOIN project_stages ps ON ps.id=cd.stage_id LEFT JOIN project_consultants pc ON pc.id=cd.consultant_id LEFT JOIN project_contractors ct ON ct.id=cd.contractor_id LEFT JOIN project_contract_packages cp ON cp.id=cd.contract_package_id WHERE cd.user_id=? AND cd.status='draft' ORDER BY cd.updated_at DESC,cd.id DESC LIMIT 30");
 $draftQ->execute([$userId]);$specialistDraftRows=$draftQ->fetchAll();
}
require_once __DIR__.'/project_notifications_lib.php';
qltk_sync_pending_release_package_notifications($db,$userId);
// Chuyển các gói phối hợp nội bộ đã được CN duyệt theo quy trình cũ sang trạng thái phát hành cuối.
$legacyInternalQ=$db->query("SELECT id,lead_reviewed_by,lead_comments FROM design_release_packages WHERE purpose='coordination_internal' AND status='pending_director' AND lead_decision='approved'");
$legacyInternalPackages=$legacyInternalQ->fetchAll();
if($legacyInternalPackages){
 $db->beginTransaction();
 try{
  $migrate=$db->prepare("UPDATE design_release_packages SET status='released',released_by=COALESCE(lead_reviewed_by,released_by),released_at=COALESCE(lead_reviewed_at,released_at,NOW()),release_note=COALESCE(lead_comments,release_note) WHERE id=? AND purpose='coordination_internal' AND status='pending_director' AND lead_decision='approved'");
  $event=$db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'internal_coordination_release_migrated','pending_director','released',?,'Chuyển trạng thái theo quy trình: CN là cấp duyệt cuối cho gói phối hợp nội bộ.')");
  foreach($legacyInternalPackages as $legacyPackage){
   $migrate->execute([(int)$legacyPackage['id']]);
   if($migrate->rowCount()>0)$event->execute([(int)$legacyPackage['id'],$legacyPackage['lead_reviewed_by']?(int)$legacyPackage['lead_reviewed_by']:null]);
  }
  $db->commit();
 }catch(Throwable $migrationError){$db->rollBack();throw $migrationError;}
}
function dash_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function dash_count(PDO $db,string $sql,array $params=[]):int{$q=$db->prepare($sql);$q->execute($params);return (int)$q->fetchColumn();}
function dash_status(string $s):string{
 $labels=['draft'=>'Đang lập gói','returned_to_specialist'=>'Yêu cầu chỉnh sửa','pending_lead'=>'Chờ Chủ nhiệm duyệt','pending_director'=>'Chờ GĐB duyệt','approved_for_release'=>'Đã duyệt','released'=>'Đã phát hành','pending_lead_file'=>'Chờ Chủ nhiệm','pending_director_file'=>'Chờ GĐB','rejected_lead'=>'Bị trả ở cấp Chủ nhiệm','rejected_director'=>'Bị trả ở cấp GĐB','approved'=>'Đã duyệt'];
 return isset($labels[$s])?qltk_t($labels[$s]):$s;
}
$specialistDocScope="EXISTS(SELECT 1 FROM project_user_roles r WHERE r.user_id=? AND r.project_id=d.project_id AND r.role_key='specialist' AND r.discipline_id=d.discipline_id AND r.active=1)";
$leadDocScope="EXISTS(SELECT 1 FROM project_user_roles r WHERE r.user_id=? AND r.project_id=d.project_id AND r.role_key='project_lead' AND r.active=1)";
$directorScope="EXISTS(SELECT 1 FROM project_user_roles r WHERE r.user_id=? AND r.role_key='director' AND r.project_id IS NULL AND r.active=1)";
$directorDocScope=$directorScope;
$specialistPkgScope="EXISTS(SELECT 1 FROM design_release_package_disciplines pd JOIN project_user_roles r ON r.discipline_id=pd.discipline_id WHERE pd.package_id=rp.id AND r.user_id=? AND r.project_id=rp.project_id AND r.role_key='specialist' AND r.active=1)";
$specialistPendingPkgScope="EXISTS(SELECT 1 FROM design_release_package_disciplines pd JOIN design_release_package_discipline_progress dp ON dp.package_id=pd.package_id AND dp.discipline_id=pd.discipline_id AND dp.status='pending' JOIN project_user_roles r ON r.discipline_id=pd.discipline_id WHERE pd.package_id=rp.id AND r.user_id=? AND r.project_id=rp.project_id AND r.role_key='specialist' AND r.active=1)";
$specialistRecipientPkgScope="EXISTS(SELECT 1 FROM design_release_recipients rr JOIN project_user_roles r ON r.discipline_id=rr.discipline_id WHERE rr.package_id=rp.id AND rr.recipient_kind='discipline' AND rp.purpose='coordination_internal' AND rp.status='released' AND r.project_id=rp.project_id AND r.user_id=? AND r.role_key='specialist' AND r.active=1 AND NOT EXISTS(SELECT 1 FROM design_release_recipient_reads seen WHERE seen.package_id=rp.id AND seen.user_id=r.user_id))";
$leadPkgScope="EXISTS(SELECT 1 FROM project_user_roles r WHERE r.user_id=? AND r.project_id=rp.project_id AND r.role_key='project_lead' AND r.active=1)";
$directorPkgScope=$directorScope;

$specialistUpdateTasks=[];
if($roles['specialist']){
 $updateTaskSql="SELECT DISTINCT src.id source_package_id,src.project_id,src.package_code source_code,src.title source_title,up.id target_package_id,up.package_code target_code,up.title target_title,p.code project_code,p.name project_name,d.name discipline_name,'Cần cập nhật bản vẽ' task_label
 FROM design_release_update_assessments a
 JOIN design_release_packages src ON src.id=a.package_id AND src.status='released'
 JOIN document_files f ON f.id=a.new_document_file_id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')
 JOIN design_release_packages up ON up.id=a.update_package_id AND up.status IN ('draft','returned_to_specialist')
 JOIN design_release_package_discipline_progress dp ON dp.package_id=up.id AND dp.discipline_id=a.discipline_id AND dp.status='pending' AND dp.update_decision='needs_update'
 JOIN project_user_roles ur ON ur.user_id=? AND ur.project_id=src.project_id AND ur.role_key='specialist' AND ur.discipline_id=a.discipline_id AND ur.active=1
 JOIN disciplines d ON d.id=a.discipline_id JOIN projects p ON p.id=src.project_id AND p.archived_at IS NULL
 WHERE a.status='needs_update'
 UNION
 SELECT DISTINCT src.id,src.project_id,src.package_code,src.title,up.id,up.package_code,up.title,p.code,p.name,d.name,'Chờ xác nhận cập nhật'
 FROM design_release_package_references pr
 JOIN design_release_packages up ON up.id=pr.package_id AND up.status IN ('draft','returned_to_specialist') AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%'
 JOIN design_release_packages src ON src.id=pr.referenced_package_id AND src.status='released'
 JOIN design_release_package_discipline_progress dp ON dp.package_id=up.id AND dp.status='pending' AND (dp.update_decision IS NULL OR dp.update_decision='needs_update')
 JOIN project_user_roles ur ON ur.user_id=? AND ur.project_id=src.project_id AND ur.role_key='specialist' AND ur.discipline_id=dp.discipline_id AND ur.active=1
 JOIN disciplines d ON d.id=dp.discipline_id JOIN projects p ON p.id=src.project_id AND p.archived_at IS NULL
 UNION
 SELECT DISTINCT src.id,src.project_id,src.package_code,src.title,src.id,src.package_code,src.title,p.code,p.name,d.name,CASE src.update_proposal_status WHEN 'pending_lead' THEN 'Chờ CNDA duyệt đề xuất' WHEN 'pending_director' THEN 'Chờ GĐB duyệt đề xuất' WHEN 'approved' THEN 'Chờ QLTK tạo gói cập nhật' ELSE 'Chờ tạo gói cập nhật' END
 FROM design_release_update_assessments a
 JOIN design_release_packages src ON src.id=a.package_id AND src.status='released'
 JOIN document_files f ON f.id=a.new_document_file_id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')
 JOIN project_user_roles ur ON ur.user_id=? AND ur.project_id=src.project_id AND ur.role_key='specialist' AND ur.discipline_id=a.discipline_id AND ur.active=1
 JOIN disciplines d ON d.id=a.discipline_id JOIN projects p ON p.id=src.project_id
 WHERE a.status='needs_update' AND a.update_package_id IS NULL
 AND NOT EXISTS(SELECT 1 FROM design_release_package_references pr JOIN design_release_packages up ON up.id=pr.package_id AND up.status IN ('draft','returned_to_specialist','pending_lead','pending_director','approved_for_release') WHERE pr.referenced_package_id=src.id AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%')
 ORDER BY project_code,source_code,discipline_name";
 $uq=$db->prepare($updateTaskSql);$uq->execute([$userId,$userId,$userId]);$specialistUpdateTasks=$uq->fetchAll();
 foreach($specialistUpdateTasks as &$updateTask){$updateTask['task_label']=qltk_t((string)$updateTask['task_label']);}unset($updateTask);
}
$specialistUpdateTaskIds=array_values(array_unique(array_map(static function($task){return (int)$task['target_package_id'];},$specialistUpdateTasks)));
$specialistUpdateTaskCount=count($specialistUpdateTaskIds);

$sections=[];
if($roles['specialist']){
 $sections[]=['title'=>qltk_t('Chuyên viên'),'subtitle'=>qltk_t('Công việc thuộc các dự án và bộ môn được phân công')];
 $sections[count($sections)-1]['cards']=[
  [qltk_t('Gói cần cập nhật'), $specialistUpdateTaskCount,qltk_t('Bản vẽ/bộ môn cần rà soát hoặc cập nhật theo gói đã phát hành'),'dashboard.php#release-update-tasks'],
  [qltk_t('Gói cần hoàn thiện'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $specialistPendingPkgScope AND rp.status IN ('draft','returned_to_specialist')",[$userId]),qltk_t('Gói phát hành cần bổ sung/chỉnh sửa'),'release_packages.php'],
  [qltk_t('Gói đang trình duyệt'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $specialistPkgScope AND rp.status IN ('pending_lead','pending_director')",[$userId]),qltk_t('Đang chờ CN hoặc GĐB'),'release_packages.php'],
  [qltk_t('Gói phối hợp chờ tiếp nhận'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $specialistRecipientPkgScope",[$userId]),qltk_t('Gói nội bộ đã phát hành nhưng bạn chưa mở xác nhận tiếp nhận'),'released_products.php'],
  [qltk_t('Hồ sơ bị trả lại'),dash_count($db,"SELECT COUNT(*) FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id AND p.archived_at IS NULL WHERE $specialistDocScope AND f.review_status IN ('rejected_lead','rejected_director') AND f.uploaded_by=?",[$userId,$userId]),qltk_t('Cần xem ý kiến và nộp lại'),'resubmit_rejected.php'],
  [qltk_t('Hồ sơ đang chờ duyệt'),dash_count($db,"SELECT COUNT(*) FROM document_files f JOIN documents d ON d.id=f.document_id WHERE $specialistDocScope AND f.review_status IN ('pending_lead','pending_director') AND f.uploaded_by=?",[$userId,$userId]),qltk_t('Các phiên bản đã trình'),'document_library.php']
 ];
}
if($roles['project_lead']){
 $sections[]=['title'=>qltk_t('Chủ nhiệm dự án'),'subtitle'=>qltk_t('Các dự án bạn được phân công điều hành')];
 $sections[count($sections)-1]['cards']=[
  [qltk_t('Gói chờ Chủ nhiệm'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $leadPkgScope AND rp.status='pending_lead'",[$userId]),qltk_t('Cần xem xét và quyết định'),'release_packages.php'],
  [qltk_t('Đề xuất cập nhật chờ CNDA'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $leadPkgScope AND rp.status='released' AND rp.update_proposal_status='pending_lead'",[$userId]),qltk_t(qltk_t('Phê duyệt đề xuất cập nhật gói phát hành')),'specialist_current_drawings.php'],
  [qltk_t('Gói đã chuyển GĐB'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $leadPkgScope AND rp.status='pending_director'",[$userId]),qltk_t('Đang chờ phê duyệt cuối'),'release_packages.php'],
  [qltk_t('Hồ sơ chờ Chủ nhiệm'),dash_count($db,"SELECT COUNT(*) FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id AND p.archived_at IS NULL WHERE $leadDocScope AND f.review_status='pending_lead'",[$userId]),qltk_t('Hồ sơ bản vẽ cần duyệt'),'document_review.php'],
  [qltk_t('Gói đã phát hành'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $leadPkgScope AND rp.status='released'",[$userId]),qltk_t('Tra cứu sản phẩm đã phát hành'),'released_products.php']
 ];
}
if($roles['director']){
 $sections[]=['title'=>qltk_t('Giám đốc Ban'),'subtitle'=>qltk_t('Các quyết định phê duyệt cấp cuối trên toàn Ban')];
 $sections[count($sections)-1]['cards']=[
  [qltk_t('Hồ sơ chờ GĐB'),dash_count($db,"SELECT COUNT(*) FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id AND p.archived_at IS NULL WHERE $directorDocScope AND f.review_status='pending_director'",[$userId]),qltk_t('Bản vẽ đã qua Chủ nhiệm'),'document_review.php'],
  [qltk_t('Gói chờ GĐB'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $directorPkgScope AND rp.status='pending_director'",[$userId]),qltk_t('Sản phẩm cần phê duyệt cuối'),'release_packages.php'],
  [qltk_t('Đề xuất cập nhật chờ GĐB'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $directorPkgScope AND rp.status='released' AND rp.update_proposal_status='pending_director'",[$userId]),qltk_t('Phê duyệt đề xuất cập nhật gói phát hành'),'specialist_current_drawings.php'],
  [qltk_t('Gói đã phát hành'),dash_count($db,"SELECT COUNT(*) FROM design_release_packages rp WHERE EXISTS(SELECT 1 FROM projects p WHERE p.id=rp.project_id AND p.archived_at IS NULL) AND $directorPkgScope AND rp.status='released'",[$userId]),qltk_t('Các sản phẩm chính thức'),'released_products.php']
 ];
}

$pkgScopes=[];$pkgParams=[];
if($roles['specialist']){$pkgScopes[]=$specialistPkgScope;$pkgParams[]=$userId;$pkgScopes[]=$specialistRecipientPkgScope;$pkgParams[]=$userId;}
if($roles['project_lead']){$pkgScopes[]=$leadPkgScope;$pkgParams[]=$userId;}
if($roles['director']){$pkgScopes[]=$directorPkgScope;$pkgParams[]=$userId;}
$packageRows=[];
if($pkgScopes){
 $sql="SELECT rp.id,rp.project_id,rp.package_code,rp.title,rp.status,rp.purpose,rp.created_at,rp.released_at,(SELECT e.details FROM design_release_package_events e WHERE e.package_id=rp.id ORDER BY e.created_at DESC,e.id DESC LIMIT 1) latest_event_details,p.code project_code,p.name project_name,d.name discipline_name FROM design_release_packages rp JOIN projects p ON p.id=rp.project_id AND p.archived_at IS NULL JOIN disciplines d ON d.id=rp.issuing_discipline_id WHERE (".implode(' OR ',$pkgScopes).") ORDER BY CASE rp.status WHEN 'returned_to_specialist' THEN 1 WHEN 'pending_lead' THEN 2 WHEN 'pending_director' THEN 3 WHEN 'draft' THEN 4 ELSE 5 END,rp.created_at DESC,rp.id DESC LIMIT 10";
 $q=$db->prepare($sql);$q->execute($pkgParams);$packageRows=$q->fetchAll();
}
$docScopes=[];$docParams=[];
if($roles['specialist']){$docScopes[]=$specialistDocScope;$docParams[]=$userId;}
if($roles['project_lead']){$docScopes[]=$leadDocScope;$docParams[]=$userId;}
if($roles['director']){$docScopes[]=$directorDocScope;$docParams[]=$userId;}
$docRows=[];
if($docScopes){
 $sql="SELECT f.id,f.revision,f.file_name,f.review_status,f.review_note,f.uploaded_at,f.uploaded_by,d.project_id,d.doc_code,d.title,d.stage,d.discipline,p.code project_code,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id AND p.archived_at IS NULL JOIN users u ON u.id=f.uploaded_by WHERE (".implode(' OR ',$docScopes).") AND f.review_status IN ('pending_lead','pending_director','rejected_lead','rejected_director') ORDER BY CASE f.review_status WHEN 'rejected_lead' THEN 1 WHEN 'rejected_director' THEN 1 WHEN 'pending_lead' THEN 2 ELSE 3 END,f.uploaded_at DESC LIMIT 10";
 $q=$db->prepare($sql);$q->execute($docParams);$docRows=$q->fetchAll();
}
?><!doctype html><html lang="<?= qltk_language()==="zh"?"zh-CN":qltk_language() ?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Tổng quan công việc · QLTK')?></title>
<style>
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2;--soft:#edf3fa}
*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}
main{max-width:1240px;margin:24px auto;padding:0 16px}h1{font-size:27px;margin:0 0 7px}.muted{color:var(--muted)}.intro{margin:0 0 22px}
.role-section{margin:22px 0}.role-head{display:flex;align-items:end;justify-content:space-between;gap:12px;margin-bottom:11px}.role-head h2{font-size:19px;margin:0 0 4px}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(205px,1fr));gap:12px}
.metric{display:block;background:#fff;border:1px solid var(--line);border-radius:13px;padding:16px;text-decoration:none;color:var(--ink);min-height:128px}
.metric:hover{border-color:#9ab6d8;box-shadow:0 3px 12px rgba(24,48,78,.06)}
.metric strong{display:block;font-size:30px;color:var(--blue);margin:7px 0}.metric span{font-size:13px;color:var(--muted)}
.panel{background:#fff;border:1px solid var(--line);border-radius:13px;padding:17px;margin:14px 0}
.panel h2{font-size:18px;margin:0 0 12px}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;min-width:650px}th,td{text-align:left;padding:10px 9px;border-bottom:1px solid #e8edf3;vertical-align:top;font-size:13px}th{font-size:12px;color:#62748a;background:#f8fafc}
a{color:var(--blue)}.tag{display:inline-block;padding:4px 7px;border-radius:6px;background:var(--soft);font-size:12px}.empty{padding:20px;text-align:center;color:var(--muted);background:#f8fafc;border-radius:9px}
.quick{display:flex;gap:9px;flex-wrap:wrap;margin:12px 0 18px}.quick a{display:inline-block;background:var(--blue);color:#fff;padding:10px 13px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:bold}.quick a.alt{background:#eaf1f9;color:var(--blue)}
@media(max-width:600px){main{margin:17px auto}h1{font-size:23px}.metric{min-height:112px}.metric strong{font-size:27px}}
</style>
<?php qltk_render_app_nav($db,'dashboard',(string)($cfg['app_name']??'QLTK')); ?>
<main>
<h1><?= dash_h(qltk_t('Tổng quan công việc')) ?></h1><p class="muted intro"><?=qltk_t('Xin chào')?> <?=dash_h($_SESSION['name']??'')?>. <?=qltk_t('Đây là các đầu việc thuộc phạm vi phân công hiện tại của bạn.')?></p>
<div class="quick">
<?php if($roles['specialist']):?><a href="upload_compose.php"><?= dash_h(qltk_t('+ Tiếp nhận bản vẽ')) ?></a><a class="alt" href="release_packages.php"><?= dash_h(qltk_t('Gói phát hành')) ?></a><a class="alt" href="resubmit_rejected.php"><?= dash_h(qltk_t('Bản vẽ cần nộp lại')) ?></a><?php endif?>
<?php if($roles['project_lead']):?><a href="document_review.php"><?= dash_h(qltk_t('Duyệt hồ sơ')) ?></a><a class="alt" href="release_packages.php"><?= dash_h(qltk_t('Duyệt gói phát hành')) ?></a><a class="alt" href="project_workspace.php"><?= dash_h(qltk_t('Project được giao')) ?></a><?php endif?>
<?php if($roles['director']):?><a href="document_review.php"><?= dash_h(qltk_t('Duyệt cuối')) ?></a><a class="alt" href="release_packages.php"><?= dash_h(qltk_t('Gói chờ GĐB')) ?></a><a class="alt" href="released_products.php"><?= dash_h(qltk_t('Sản phẩm phát hành')) ?></a><?php endif?>
</div>
<?php foreach($sections as $section):?><section class="role-section"><div class="role-head"><div><h2><?=dash_h($section['title'])?></h2><div class="muted"><?=dash_h($section['subtitle'])?></div></div></div><div class="cards">
<?php foreach($section['cards'] as $card):?><a class="metric" href="<?=dash_h($card[3])?>"><span><?=dash_h($card[0])?></span><strong><?=number_format((int)$card[1])?></strong><span><?=dash_h($card[2])?></span></a><?php endforeach?>
</div></section><?php endforeach?>
<?php if($roles['specialist']):?><section class="panel" id="my-compose-drafts"><h2><?=qltk_t('Bản nháp đang soạn')?> <span class="tag"><?=count($specialistDraftRows)?></span></h2>
<p class="muted"><?= dash_h(qltk_t('Các bản nháp do bạn tạo, chưa trình duyệt. Chọn “Mở và tiếp tục” để quay lại đúng hồ sơ đang làm.')) ?></p>
<?php if($specialistDraftRows):?><div class="table-wrap"><table><tr><th><?= dash_h(qltk_t('Dự án')) ?></th><th><?= dash_h(qltk_t('Bộ môn / giai đoạn')) ?></th><th><?= dash_h(qltk_t('TVTK / gói thầu')) ?></th><th><?= dash_h(qltk_t('Tiến độ')) ?></th><th><?= dash_h(qltk_t('Cập nhật gần nhất')) ?></th><th></th></tr>
<?php foreach($specialistDraftRows as $dr):?><tr><td><b><?=dash_h($dr['project_code'])?></b><br><?=dash_h($dr['project_name'])?></td><td><?=dash_h($dr['discipline_code'])?><br><?=dash_h($dr['scope_type']==='construction'?'Shop Drawing':$dr['stage_code'].' · '.$dr['stage_name'])?></td><td><?=dash_h($dr['scope_type']==='construction'?'Gói '.($dr['package_code']??'').' · ':'')?><?=dash_h($dr['party_code']??'')?><?=!empty($dr['party_name'])?' · '.dash_h($dr['party_name']):''?></td><td><?=number_format((int)$dr['submitted_count'])?>/<?=number_format((int)$dr['page_count'])?> <?=qltk_t('trang đã trình')?></td><td><?=dash_h($dr['updated_at'])?></td><td><a href="upload_compose.php?project_id=<?=(int)$dr['project_id']?>&amp;resume_draft=<?=(int)$dr['id']?>"><?= dash_h(qltk_t('Mở và tiếp tục')) ?></a></td></tr><?php endforeach?></table></div>
<?php else:?><div class="empty"><?= dash_h(qltk_t('Bạn chưa có bản nháp nào đang soạn.')) ?></div><?php endif?></section><?php endif?>
<section class="panel" id="release-update-tasks"><h2><?= dash_h(qltk_t('Gói phát hành cần cập nhật')) ?></h2>
<?php if($roles['specialist']&&$specialistUpdateTasks):?><div class="table-wrap"><table><tr><th><?= dash_h(qltk_t('Dự án')) ?></th><th><?= dash_h(qltk_t('Gói nguồn đã phát hành')) ?></th><th><?= dash_h(qltk_t('Bộ môn')) ?></th><th><?= dash_h(qltk_t('Việc cần làm')) ?></th><th></th></tr>
<?php foreach($specialistUpdateTasks as $task):?><tr><td><b><?=dash_h($task['project_code'])?></b><br><?=dash_h($task['project_name'])?></td><td><b><?=dash_h($task['source_code'])?></b><br><?=dash_h($task['source_title'])?></td><td><?=dash_h($task['discipline_name'])?></td><td><span class="tag"><?=dash_h($task['task_label'])?></span></td><td><a href="release_packages.php?project_id=<?=(int)$task['project_id']?>&package_id=<?=(int)$task['target_package_id']?>"><?= dash_h(qltk_t('Mở xử lý')) ?></a></td></tr><?php endforeach?></table></div>
<?php elseif($roles['specialist']):?><div class="empty"><?= dash_h(qltk_t('Hiện không có gói phát hành nào yêu cầu cập nhật thuộc bộ môn bạn phụ trách.')) ?></div><?php else:?><div class="empty"><?= dash_h(qltk_t('Mục này dành cho Chuyên viên được phân công bộ môn.')) ?></div><?php endif?>
</section>
<section class="panel"><h2><?= dash_h(qltk_t('Gói phát hành gần đây / cần theo dõi')) ?></h2>
<?php if($packageRows):?><div class="table-wrap"><table><tr><th><?= dash_h(qltk_t('Dự án')) ?></th><th><?= dash_h(qltk_t('Mã gói / tên gói')) ?></th><th><?= dash_h(qltk_t('Bộ môn')) ?></th><th><?= dash_h(qltk_t('Mục đích')) ?></th><th><?= dash_h(qltk_t('Trạng thái')) ?></th><th><?= dash_h(qltk_t('Ngày tạo')) ?></th><th><?= dash_h(qltk_t('Ý kiến / diễn biến gần nhất')) ?></th><th></th></tr>
<?php foreach($packageRows as $p):?><tr><td><b><?=dash_h($p['project_code'])?></b><br><?=dash_h($p['project_name'])?></td><td><b><?=dash_h($p['package_code'])?></b><br><?=dash_h($p['title'])?></td><td><?=dash_h($p['discipline_name'])?></td><td><?=dash_h($p['purpose']==='coordination_internal'?qltk_t('Phối hợp nội bộ'):($p['purpose']==='coordination_external'?qltk_t('Phối hợp bên ngoài'):$p['purpose']))?></td><td><span class="tag"><?=dash_h(dash_status($p['status']))?></span></td><td><?=dash_h($p['created_at'])?></td><td><?=dash_h($p['latest_event_details']??'')?></td><td><a href="<?=dash_h(($p['status']==='released'&&$p['purpose']==='coordination_internal'?'released_products.php':'release_packages.php').'?project_id='.$p['project_id'].'&package_id='.$p['id'])?>"><?= dash_h(qltk_t('Mở gói')) ?></a></td></tr><?php endforeach?></table></div><?php else:?><div class="empty"><?= dash_h(qltk_t('Chưa có gói phát hành trong phạm vi phân công.')) ?></div><?php endif?>
</section>
<section class="panel"><h2><?= dash_h(qltk_t('Hồ sơ cần theo dõi')) ?></h2>
<?php if($docRows):?><div class="table-wrap"><table><tr><th><?= dash_h(qltk_t('Dự án')) ?></th><th><?= dash_h(qltk_t('Mã / tên hồ sơ')) ?></th><th><?= dash_h(qltk_t('Bộ môn / giai đoạn')) ?></th><th><?= dash_h(qltk_t('Phiên bản')) ?></th><th><?= dash_h(qltk_t('Trạng thái')) ?></th><th><?= dash_h(qltk_t('Người tải')) ?></th><th><?= dash_h(qltk_t('Ý kiến gần nhất')) ?></th></tr>
<?php foreach($docRows as $d):?><tr><td><b><?=dash_h($d['project_code'])?></b><br><?=dash_h($d['project_name'])?></td><td><b><?=dash_h($d['doc_code'])?></b><br><?=dash_h($d['title'])?></td><td><?=dash_h($d['discipline'])?><br><?=dash_h($d['stage'])?></td><td><?=dash_h($d['revision'])?></td><td><span class="tag"><?=dash_h(dash_status($d['review_status']))?></span></td><td><?=dash_h($d['uploader'])?></td><td><?=dash_h($d['review_note']??'')?></td></tr><?php endforeach?></table></div><p class="muted"><a href="<?=($roles['specialist']&&!$roles['project_lead']&&!$roles['director'])?'document_library.php':'document_review.php'?>"><?= dash_h(qltk_t('Mở danh sách hồ sơ')) ?></a></p><?php else:?><div class="empty"><?= dash_h(qltk_t('Không có hồ sơ đang chờ xử lý hoặc bị trả lại trong phạm vi phân công.')) ?></div><?php endif?>
</section>
</main></html>
