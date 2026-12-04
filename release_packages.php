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
function rph($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rp_csrf():string{if(empty($_SESSION['release_package_csrf']))$_SESSION['release_package_csrf']=bin2hex(random_bytes(32));return $_SESSION['release_package_csrf'];}
function rp_fail(string $message):void{throw new RuntimeException($message);}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$roleQ=$db->prepare('SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1');$roleQ->execute([$userId]);$roleKeys=$roleQ->fetchAll(PDO::FETCH_COLUMN);
$isLead=in_array('project_lead',$roleKeys,true);$isSpecialist=in_array('specialist',$roleKeys,true);
$directorQ=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");$directorQ->execute([$userId]);$isDirector=(bool)$directorQ->fetchColumn();
if(!$isAdmin&&!$isLead&&!$isSpecialist&&!$isDirector){http_response_code(403);exit('Tài khoản chưa được phân công quyền truy cập gói phát hành.');}
$error='';$notice=$_SESSION['release_package_notice']??'';unset($_SESSION['release_package_notice']);
$purposeLabels=['coordination_internal'=>'Phối hợp giữa các bộ môn trong Ban','coordination_external'=>'Phối hợp với Ban/đơn vị khác','tender'=>'Phục vụ chào thầu','legal'=>'Phục vụ thủ tục pháp lý','construction'=>'Phát hành thi công'];
$statusLabels=['draft'=>'Đang lập gói','returned_to_specialist'=>'Yêu cầu chỉnh sửa','pending_lead'=>'Chờ Chủ nhiệm duyệt','pending_director'=>'Chờ GĐB duyệt','approved_for_release'=>'Đã duyệt, chờ phát hành','released'=>'Đã phát hành'];
$projectId=(int)($_GET['project_id']??$_POST['project_id']??0);$packageId=(int)($_GET['package_id']??$_POST['package_id']??0);
function rp_can_project(PDO $db,int $uid,bool $admin,bool $director,int $projectId):bool{
 if($admin||$director)return true;
 $q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND active=1 AND role_key IN ('project_lead','specialist') LIMIT 1");$q->execute([$uid,$projectId]);return (bool)$q->fetchColumn();
}
function rp_can_lead(PDO $db,int $uid,bool $admin,int $projectId):bool{
 if($admin)return true;$q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$q->execute([$uid,$projectId]);return (bool)$q->fetchColumn();
}
function rp_can_specialist(PDO $db,int $uid,bool $admin,int $projectId,int $disciplineId):bool{
 if($admin)return true;$q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='specialist' AND discipline_id=? AND active=1 LIMIT 1");$q->execute([$uid,$projectId,$disciplineId]);return (bool)$q->fetchColumn();
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['release_package_csrf']??''),(string)($_POST['csrf']??'')))rp_fail('Phiên biểu mẫu hết hạn. Hãy tải lại trang.');
  $action=(string)($_POST['action']??'');
  if($action==='create_package'){
   if(!$isAdmin&&!$isLead)rp_fail('Chỉ Chủ nhiệm dự án hoặc Admin được tạo gói phát hành.');
   $pid=(int)($_POST['project_id']??0);if($pid<1||!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail('Bạn không được phân công Chủ nhiệm dự án này.');
   $title=trim((string)($_POST['title']??''));$purpose=(string)($_POST['purpose']??'');$disciplineId=(int)($_POST['issuing_discipline_id']??0);
   if($title===''||!isset($purposeLabels[$purpose])||$disciplineId<1)rp_fail('Hãy nhập tên gói, mục đích và bộ môn phát hành chính.');
   $dq=$db->prepare('SELECT d.id,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');$dq->execute([$disciplineId,$pid]);$discipline=$dq->fetch();if(!$discipline)rp_fail('Bộ môn chưa được xác nhận trong cấu trúc Project/WBS.');
   $areaId=(int)($_POST['project_area_id']??0);$buildingId=(int)($_POST['project_building_id']??0);$stageId=(int)($_POST['project_stage_id']??0);
   if($areaId){$q=$db->prepare('SELECT id FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$pid]);if(!$q->fetchColumn())rp_fail('Khu vực không thuộc Project.');}
   if($buildingId){$q=$db->prepare('SELECT id,area_id FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$pid]);$b=$q->fetch();if(!$b)rp_fail('Công trình không thuộc Project.');if($areaId&&(int)$b['area_id']!==$areaId)rp_fail('Công trình không thuộc khu vực đã chọn.');}
   if($stageId){$q=$db->prepare("SELECT id FROM project_stages WHERE id=? AND project_id=? AND active=1");$q->execute([$stageId,$pid]);if(!$q->fetchColumn())rp_fail('Giai đoạn không thuộc Project hoặc đã ngừng sử dụng.');}
   $designStage=trim((string)($_POST['design_stage']??''));$scope=trim((string)($_POST['scope_description']??''));$basis=trim((string)($_POST['basis_notes']??''));
   $implementation=(string)($_POST['implementation_status']??'not_issued');$allowedImplementation=['not_issued','tendering','tendered','contracted','under_construction','completed'];if(!in_array($implementation,$allowedImplementation,true))rp_fail('Trạng thái triển khai không hợp lệ.');
   $recipientName=trim((string)($_POST['recipient_name']??''));$recipientDiscipline=(int)($_POST['recipient_discipline_id']??0);
   if($purpose==='coordination_internal'&&$recipientDiscipline<1)rp_fail('Hãy chọn bộ môn nhận phối hợp.');
   if($purpose==='coordination_internal'){$rq=$db->prepare('SELECT id FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');$rq->execute([$recipientDiscipline,$pid]);if(!$rq->fetchColumn())rp_fail('Bộ môn nhận phối hợp chưa được xác nhận trong cấu trúc Project.');}
   if($purpose!=='coordination_internal'&&$recipientName==='')rp_fail('Hãy nhập Ban/đơn vị nhận phát hành.');
   $db->beginTransaction();
   $db->prepare("INSERT INTO design_release_packages(project_id,project_area_id,project_building_id,project_stage_id,package_code,title,purpose,purpose_detail,issuing_discipline_id,design_stage,scope_description,basis_notes,implementation_status,recipient_type,recipient_name,status,created_by) VALUES(?,?,?,?,'PENDING',?,?,?,?,?,?,?,?,?,?, 'draft',?)")
    ->execute([$pid,$areaId?:null,$buildingId?:null,$stageId?:null,$title,$purpose,trim((string)($_POST['purpose_detail']??'')),$disciplineId,$designStage,$scope,$basis,$implementation,$purpose==='coordination_internal'?'internal_discipline':'external_organization',$recipientName,$userId]);
   $newId=(int)$db->lastInsertId();$code='PH-'.date('Ymd').'-'.str_pad((string)$newId,5,'0',STR_PAD_LEFT);
   $db->prepare('UPDATE design_release_packages SET package_code=? WHERE id=?')->execute([$code,$newId]);
   if($purpose==='coordination_internal')$db->prepare("INSERT INTO design_release_recipients(package_id,recipient_kind,discipline_id,recipient_note) VALUES(?,'discipline',?,?)")->execute([$newId,$recipientDiscipline,$recipientName]);
   else $db->prepare("INSERT INTO design_release_recipients(package_id,recipient_kind,organization_name,recipient_note) VALUES(?,'organization',?,?)")->execute([$newId,$recipientName,trim((string)($_POST['recipient_note']??''))]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'created','','draft',?,?)")->execute([$newId,$userId,'Tạo gói phát hành '.$code]);
   $db->commit();$_SESSION['release_package_notice']='Đã tạo gói '.$code.'. Chuyên viên bộ môn '.$discipline['name'].' có thể bổ sung hồ sơ.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$newId);exit;
  }
  $pid=(int)($_POST['project_id']??0);$id=(int)($_POST['package_id']??0);
  $q=$db->prepare('SELECT * FROM design_release_packages WHERE id=? AND project_id=?');$q->execute([$id,$pid]);$pkg=$q->fetch();if(!$pkg)rp_fail('Không tìm thấy gói phát hành.');
  if(!rp_can_project($db,$userId,$isAdmin,$isDirector,$pid))rp_fail('Bạn không được truy cập Project này.');
  $editable=in_array($pkg['status'],['draft','returned_to_specialist'],true);
  if($action==='add_item'){
   if(!$editable)rp_fail('Gói đã trình duyệt hoặc phát hành, không thể thay đổi thành phần.');
   if(!rp_can_specialist($db,$userId,$isAdmin,$pid,(int)$pkg['issuing_discipline_id']))rp_fail('Chỉ Chuyên viên bộ môn phát hành được bổ sung hồ sơ vào gói.');
   $fileId=(int)($_POST['document_file_id']??0);$q=$db->prepare("SELECT f.id,f.document_id,f.revision,f.file_name,f.onedrive_url,d.doc_code,d.title,d.stage,d.discipline,d.project_id,d.discipline_id FROM document_files f JOIN documents d ON d.id=f.document_id WHERE f.id=? AND d.project_id=? AND (? IS NULL OR d.project_area_id=?) AND (? IS NULL OR d.project_building_id=?) AND (? IS NULL OR d.project_stage_id=?) AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')");$q->execute([$fileId,$pid,$pkg['project_area_id'],$pkg['project_area_id'],$pkg['project_building_id'],$pkg['project_building_id'],$pkg['project_stage_id'],$pkg['project_stage_id']]);$doc=$q->fetch();if(!$doc)rp_fail('Chỉ được chọn phiên bản CURRENT đã được GĐB duyệt trong Project này.');
   if((int)$doc['discipline_id']!==(int)$pkg['issuing_discipline_id'])rp_fail('Hồ sơ không thuộc bộ môn phát hành chính của gói.');
   $db->beginTransaction();
   $db->prepare('INSERT INTO design_release_package_items(package_id,document_id,document_file_id,snapshot_doc_code,snapshot_title,snapshot_stage,snapshot_discipline,snapshot_revision,snapshot_file_name,snapshot_onedrive_url,item_role,item_note) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$id,(int)$doc['document_id'],(int)$doc['id'],$doc['doc_code'],$doc['title'],$doc['stage'],$doc['discipline'],$doc['revision'],$doc['file_name'],$doc['onedrive_url'],'issued',trim((string)($_POST['item_note']??''))]);
   $itemId=(int)$db->lastInsertId();$refs=$_POST['reference_file_ids']??[];if(!is_array($refs))$refs=[];
   foreach(array_unique(array_map('intval',$refs)) as $refId){if($refId<1||$refId===(int)$doc['id'])continue;
    $rq=$db->prepare("SELECT f.id,f.document_id,f.revision,d.doc_code,d.title,d.discipline FROM document_files f JOIN documents d ON d.id=f.document_id WHERE f.id=? AND d.project_id=? AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')");$rq->execute([$refId,$pid]);$ref=$rq->fetch();if(!$ref)continue;
    $db->prepare('INSERT IGNORE INTO design_release_item_references(package_item_id,referenced_document_id,referenced_document_file_id,snapshot_doc_code,snapshot_title,snapshot_discipline,snapshot_revision,relationship_note) VALUES(?,?,?,?,?,?,?,?)')->execute([$itemId,(int)$ref['document_id'],(int)$ref['id'],$ref['doc_code'],$ref['title'],$ref['discipline'],$ref['revision'],trim((string)($_POST['reference_note_'.$refId]??''))]);
   }
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'item_added',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,'Bổ sung hồ sơ '.$doc['doc_code'].' phiên bản '.$doc['revision']]);
   $db->commit();$_SESSION['release_package_notice']='Đã thêm hồ sơ '.$doc['doc_code'].' ('.$doc['revision'].') và lưu các phiên bản tham chiếu.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='remove_item'){
   if(!$editable)rp_fail('Gói đã trình duyệt hoặc phát hành, không thể thay đổi thành phần.');
   if(!rp_can_specialist($db,$userId,$isAdmin,$pid,(int)$pkg['issuing_discipline_id'])&&!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail('Bạn không có quyền bỏ hồ sơ khỏi gói.');
   $itemId=(int)($_POST['item_id']??0);$db->prepare('DELETE FROM design_release_package_items WHERE id=? AND package_id=?')->execute([$itemId,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'item_removed',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,'Loại bỏ thành phần gói #'.$itemId]);
   $_SESSION['release_package_notice']='Đã bỏ hồ sơ khỏi gói.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='submit_package'){
   if(!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail('Chỉ Chủ nhiệm dự án được trình gói phát hành.');
   if(!in_array($pkg['status'],['draft','returned_to_specialist'],true))rp_fail('Trạng thái gói không cho phép trình duyệt.');
   $countQ=$db->prepare('SELECT COUNT(*) FROM design_release_package_items WHERE package_id=?');$countQ->execute([$id]);if((int)$countQ->fetchColumn()<1)rp_fail('Gói chưa có hồ sơ nào.');
   $db->prepare("UPDATE design_release_packages SET status='pending_lead',submitted_by=? WHERE id=?")->execute([$userId,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'submitted',?,?,?,?)")->execute([$id,$pkg['status'],'pending_lead',$userId,'Chủ nhiệm trình duyệt gói phát hành']);
   $_SESSION['release_package_notice']='Đã trình gói phát hành cho Chủ nhiệm duyệt.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='lead_review'){
   if(!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail('Chỉ Chủ nhiệm dự án được duyệt bước này.');
   if($pkg['status']!=='pending_lead')rp_fail('Gói không ở trạng thái chờ Chủ nhiệm duyệt.');
   $decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));if(!in_array($decision,['approved','rejected'],true))rp_fail('Quyết định không hợp lệ.');
   $next=$decision==='rejected'?'returned_to_specialist':($pkg['purpose']==='coordination_internal'?'approved_for_release':'pending_director');
   $db->prepare('UPDATE design_release_packages SET status=?,lead_reviewed_by=?,lead_reviewed_at=NOW(),lead_decision=?,lead_comments=? WHERE id=?')->execute([$next,$userId,$decision,$comments,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'lead_reviewed',?,?,?,?)")->execute([$id,$pkg['status'],$next,$userId,$comments]);
   $_SESSION['release_package_notice']=$decision==='approved'?($next==='approved_for_release'?'CN đã duyệt gói phối hợp nội bộ; gói sẵn sàng phát hành.':'CN đã duyệt; gói chuyển GĐB duyệt cuối.'):'CN yêu cầu Chuyên viên chỉnh sửa gói.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='director_review'){
   if(!$isDirector&&!$isAdmin)rp_fail('Chỉ GĐB được duyệt cấp cuối.');
   if($pkg['status']!=='pending_director')rp_fail('Gói không ở trạng thái chờ GĐB duyệt.');
   $decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));if(!in_array($decision,['approved','rejected'],true))rp_fail('Quyết định không hợp lệ.');
   $next=$decision==='approved'?'approved_for_release':'returned_to_specialist';
   $db->prepare('UPDATE design_release_packages SET status=?,director_reviewed_by=?,director_reviewed_at=NOW(),director_decision=?,director_comments=? WHERE id=?')->execute([$next,$userId,$decision,$comments,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'director_reviewed',?,?,?,?)")->execute([$id,$pkg['status'],$next,$userId,$comments]);
   $_SESSION['release_package_notice']=$decision==='approved'?'GĐB đã duyệt gói; gói sẵn sàng phát hành.':'GĐB yêu cầu chỉnh sửa gói.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='release_package'){
   if(!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail('Chỉ Chủ nhiệm dự án hoặc Admin được xác nhận phát hành.');
   if($pkg['status']!=='approved_for_release')rp_fail('Gói chưa được cấp có thẩm quyền duyệt.');
   $db->beginTransaction();$db->prepare("UPDATE design_release_packages SET status='released',released_by=?,released_at=NOW(),release_note=? WHERE id=? AND status='approved_for_release'")->execute([$userId,trim((string)($_POST['release_note']??'')),$id]);
   if($db->rowCount()!==1)rp_fail('Gói đã được phát hành hoặc thay đổi trạng thái bởi người khác.');
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'released','approved_for_release','released',?,?)")->execute([$id,$userId,trim((string)($_POST['release_note']??''))]);
   $db->commit();$_SESSION['release_package_notice']='Đã ghi nhận phát hành gói. Thành phần và các phiên bản tham chiếu đã được khóa theo snapshot.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  rp_fail('Thao tác không hợp lệ.');
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e->getMessage();}
}
if($isAdmin||$isDirector){$projects=$db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();}
else{$q=$db->prepare("SELECT DISTINCT p.id,p.code,p.name FROM projects p JOIN project_user_roles r ON r.project_id=p.id WHERE r.user_id=? AND r.active=1 AND r.role_key IN ('project_lead','specialist') ORDER BY p.name");$q->execute([$userId]);$projects=$q->fetchAll();}
if(!$projectId&&$projects)$projectId=(int)$projects[0]['id'];
if($projectId&&!rp_can_project($db,$userId,$isAdmin,$isDirector,$projectId)){http_response_code(403);exit('Project không thuộc phạm vi phân công của bạn.');}
$selectedProject=null;foreach($projects as $p){if((int)$p['id']===$projectId)$selectedProject=$p;}
$disciplines=[];$areas=[];$buildings=[];$stages=[];$packages=[];$package=null;$items=[];$availableFiles=[];$referenceFiles=[];$recipients=[];$events=[];
if($projectId){
 $q=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE pd.project_id=? AND d.active=1 ORDER BY d.sort_order,d.name');$q->execute([$projectId]);$disciplines=$q->fetchAll();
 $q=$db->prepare('SELECT id,code,name FROM project_areas WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$areas=$q->fetchAll();
 $q=$db->prepare('SELECT id,code,name,area_id FROM project_buildings WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$buildings=$q->fetchAll();
 $q=$db->prepare('SELECT id,stage_code,stage_name FROM project_stages WHERE project_id=? AND active=1 ORDER BY sort_order,stage_code');$q->execute([$projectId]);$stages=$q->fetchAll();
 $q=$db->prepare('SELECT rp.*,d.name issuing_discipline,p.code project_code FROM design_release_packages rp JOIN disciplines d ON d.id=rp.issuing_discipline_id JOIN projects p ON p.id=rp.project_id WHERE rp.project_id=? ORDER BY rp.created_at DESC,rp.id DESC');$q->execute([$projectId]);$packages=$q->fetchAll();
 if($packageId){$q=$db->prepare('SELECT rp.*,d.name issuing_discipline,p.code project_code,p.name project_name FROM design_release_packages rp JOIN disciplines d ON d.id=rp.issuing_discipline_id JOIN projects p ON p.id=rp.project_id WHERE rp.id=? AND rp.project_id=?');$q->execute([$packageId,$projectId]);$package=$q->fetch();}
 if($package){
  $q=$db->prepare('SELECT i.*,f.review_status,f.is_current FROM design_release_package_items i JOIN document_files f ON f.id=i.document_file_id WHERE i.package_id=? ORDER BY i.id');$q->execute([$packageId]);$items=$q->fetchAll();
  $q=$db->prepare("SELECT f.id,f.revision,f.file_name,d.doc_code,d.title,d.stage,d.discipline FROM document_files f JOIN documents d ON d.id=f.document_id WHERE d.project_id=? AND d.discipline_id=? AND (? IS NULL OR d.project_area_id=?) AND (? IS NULL OR d.project_building_id=?) AND (? IS NULL OR d.project_stage_id=?) AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') AND NOT EXISTS(SELECT 1 FROM design_release_package_items i WHERE i.package_id=? AND i.document_file_id=f.id) ORDER BY d.doc_code");$q->execute([$projectId,(int)$package['issuing_discipline_id'],$package['project_area_id'],$package['project_area_id'],$package['project_building_id'],$package['project_building_id'],$package['project_stage_id'],$package['project_stage_id'],$packageId]);$availableFiles=$q->fetchAll();
  $q=$db->prepare("SELECT f.id,f.revision,d.doc_code,d.title,d.discipline FROM document_files f JOIN documents d ON d.id=f.document_id WHERE d.project_id=? AND (? IS NULL OR d.project_area_id=?) AND (? IS NULL OR d.project_building_id=?) AND (? IS NULL OR d.project_stage_id=?) AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') ORDER BY d.discipline,d.doc_code");$q->execute([$projectId,$package['project_area_id'],$package['project_area_id'],$package['project_building_id'],$package['project_building_id'],$package['project_stage_id'],$package['project_stage_id']]);$referenceFiles=$q->fetchAll();
  $q=$db->prepare('SELECT r.*,d.name discipline_name FROM design_release_recipients r LEFT JOIN disciplines d ON d.id=r.discipline_id WHERE r.package_id=?');$q->execute([$packageId]);$recipients=$q->fetchAll();
  $q=$db->prepare('SELECT e.*,u.name actor_name FROM design_release_package_events e LEFT JOIN users u ON u.id=e.actor_id WHERE e.package_id=? ORDER BY e.created_at DESC,e.id DESC');$q->execute([$packageId]);$events=$q->fetchAll();
 }
}
$canCreate=$selectedProject&&rp_can_lead($db,$userId,$isAdmin,$projectId);
$canAdd=$package&&in_array($package['status'],['draft','returned_to_specialist'],true)&&rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$package['issuing_discipline_id']);
$canLead=$package&&$package['status']==='pending_lead'&&rp_can_lead($db,$userId,$isAdmin,$projectId);
$canDirector=$package&&$package['status']==='pending_director'&&($isDirector||$isAdmin);
$canRelease=$package&&$package['status']==='approved_for_release'&&rp_can_lead($db,$userId,$isAdmin,$projectId);
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Gói phát hành · QLTK</title>
<style>
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}main{max-width:1320px;margin:22px auto;padding:0 16px}h1{margin:0 0 8px}h2{font-size:18px;margin:0 0 12px}.muted{color:var(--muted)}.layout{display:grid;grid-template-columns:310px minmax(0,1fr);gap:16px;align-items:start}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:16px;margin-bottom:14px}.field{margin:10px 0}label{display:block;font-weight:bold;font-size:12px;margin-bottom:6px;color:#40546d}input,select,textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:8px;background:#fff;color:var(--ink);font:14px Arial}textarea{min-height:72px;resize:vertical}select[multiple]{min-height:145px}.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.btn,button{display:inline-block;border:0;border-radius:8px;padding:10px 13px;background:var(--blue);color:#fff;text-decoration:none;font-weight:bold;cursor:pointer;font-size:13px}.btn.secondary{background:#edf3fa;color:var(--blue)}.btn.danger{background:#8b3434}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.notice,.error{padding:11px;border-radius:8px;margin:12px 0}.notice{background:#eef6ff;border:1px solid #d2e4fa}.error{background:#fff0f0;color:#8e2525}.package-link{display:block;padding:11px;border:1px solid var(--line);border-radius:9px;text-decoration:none;color:var(--ink);margin:7px 0;background:#fff}.package-link.active{border-color:#7ba8df;background:#f1f6fd}.tag{display:inline-block;border-radius:20px;padding:4px 8px;background:#edf3fa;color:#31577f;font-size:11px;font-weight:bold}.item{padding:12px;border:1px solid var(--line);border-radius:9px;margin:9px 0}.small{font-size:12px}.table{width:100%;border-collapse:collapse}.table td,.table th{text-align:left;padding:8px;border-bottom:1px solid var(--line);vertical-align:top}.table th{font-size:12px;color:var(--muted)}@media(max-width:850px){.layout{grid-template-columns:1fr}}@media(max-width:560px){.grid2{grid-template-columns:1fr}main{padding:0 10px}.card{padding:13px}}
</style>
<?php qltk_render_app_nav($db,'releases',(string)($cfg['app_name']??'QLTK')); ?>
<main><h1>Gói phát hành hồ sơ</h1><p class="muted">Quản lý theo Project và phạm vi WBS. Mỗi gói có một bộ môn phát hành chính; hồ sơ của bộ môn khác được lưu thành phiên bản tham chiếu.</p>
<?php if($notice):?><div class="notice"><?=rph($notice)?></div><?php endif?><?php if($error):?><div class="error"><?=rph($error)?></div><?php endif?>
<?php if(!$projects):?><section class="card">Tài khoản chưa được phân công vào Project nào.</section><?php else:?>
<form class="card" method="get"><div class="row"><div style="flex:1;min-width:220px"><label>Project</label><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=rph($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=rph($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><button type="submit" class="btn secondary">Mở Project</button></div></form>
<?php if($selectedProject):?><div class="layout"><aside class="card"><h2>Danh sách gói</h2><?php foreach($packages as $p):?><a class="package-link <?=$packageId===(int)$p['id']?'active':''?>" href="release_packages.php?project_id=<?=$projectId?>&package_id=<?=$p['id']?>"><b><?=rph($p['package_code'])?></b><br><?=rph($p['title'])?><br><span class="tag"><?=rph($statusLabels[$p['status']]??$p['status'])?></span><span class="small muted"> · <?=rph($p['issuing_discipline'])?></span></a><?php endforeach?><?php if(!$packages):?><p class="muted">Project chưa có gói phát hành.</p><?php endif?></aside>
<section>
<?php if($canCreate):?><section class="card"><h2>Tạo gói phát hành mới</h2><form method="post"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="create_package"><input type="hidden" name="project_id" value="<?=$projectId?>">
<div class="grid2"><div class="field"><label>Tên gói</label><input name="title" required placeholder="Ví dụ: Kết cấu móng – Công trình A"></div><div class="field"><label>Mục đích phát hành</label><select name="purpose" id="purpose" required><?php foreach($purposeLabels as $k=>$v):?><option value="<?=rph($k)?>"><?=rph($v)?></option><?php endforeach?></select></div>
<div class="field"><label>Bộ môn phát hành chính</label><select name="issuing_discipline_id" required><option value="">-- Chọn bộ môn --</option><?php foreach($disciplines as $d):?><option value="<?=$d['id']?>"><?=rph($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></div>
<div class="field"><label>Giai đoạn thiết kế tại thời điểm phát hành</label><input name="design_stage" placeholder="Ví dụ: TKKT / BVTC"></div>
<div class="field"><label>Khu vực theo WBS</label><select name="project_area_id"><option value="">Toàn Project / Không xác định</option><?php foreach($areas as $a):?><option value="<?=$a['id']?>"><?=rph($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></div>
<div class="field"><label>Công trình theo WBS</label><select name="project_building_id"><option value="">Không giới hạn công trình</option><?php foreach($buildings as $b):?><option value="<?=$b['id']?>"><?=rph($b['code'].' · '.$b['name'])?></option><?php endforeach?></select></div>
<div class="field"><label>Giai đoạn / mốc WBS</label><select name="project_stage_id"><option value="">Không giới hạn giai đoạn</option><?php foreach($stages as $s):?><option value="<?=$s['id']?>"><?=rph($s['stage_code'].' · '.$s['stage_name'])?></option><?php endforeach?></select></div>
<div class="field"><label>Trạng thái triển khai hiện tại</label><select name="implementation_status"><option value="not_issued">Chưa phát hành</option><option value="tendering">Đang mời thầu</option><option value="tendered">Đã đấu thầu</option><option value="contracted">Đã ký hợp đồng</option><option value="under_construction">Đang thi công</option><option value="completed">Đã hoàn thành</option></select></div></div>
<div class="grid2"><div class="field"><label>Đơn vị/Ban nhận (với phát hành ra ngoài)</label><input name="recipient_name" placeholder="Ví dụ: Ban QLDA / Nhà thầu"></div><div class="field"><label>Bộ môn nhận (với phối hợp nội bộ)</label><select name="recipient_discipline_id"><option value="">-- Chọn bộ môn nhận --</option><?php foreach($disciplines as $d):?><option value="<?=$d['id']?>"><?=rph($d['name'])?></option><?php endforeach?></select></div></div>
<div class="field"><label>Phạm vi gói / công việc</label><textarea name="scope_description" placeholder="Phạm vi công trình, tầng, khu vực, hạng mục..."></textarea></div><div class="field"><label>Cơ sở thiết kế và lưu ý tại thời điểm phát hành</label><textarea name="basis_notes" placeholder="Ví dụ: Kết cấu móng phát hành theo kiến trúc TKKT v2; triển khai cuốn chiếu..."></textarea></div><div class="field"><label>Chi tiết mục đích / ghi chú người nhận</label><input name="purpose_detail" placeholder="Không bắt buộc"></div><button type="submit">Tạo gói phát hành</button></form></section><?php endif?>
<?php if($package):?><section class="card"><div class="row" style="justify-content:space-between"><div><span class="tag"><?=rph($statusLabels[$package['status']]??$package['status'])?></span><h2 style="margin-top:9px"><?=rph($package['package_code'].' · '.$package['title'])?></h2></div><span class="small muted"><?=rph($package['issuing_discipline'])?> · <?=rph($purposeLabels[$package['purpose']]??$package['purpose'])?></span></div>
<p class="small muted">Giai đoạn: <?=rph($package['design_stage']?:'Chưa khai báo')?> · Phạm vi: <?=rph($package['scope_description']?:'Chưa khai báo')?> · Trạng thái triển khai: <?=rph($package['implementation_status'])?></p><p><?=nl2br(rph($package['basis_notes']??''))?></p>
<h3>Hồ sơ trong gói (<?=count($items)?>)</h3><?php foreach($items as $it):?><div class="item"><div class="row" style="justify-content:space-between"><b><?=rph($it['snapshot_doc_code'].' · '.$it['snapshot_title'])?></b><span class="tag"><?=rph($it['snapshot_revision'])?></span></div><div class="small muted"><?=rph($it['snapshot_discipline'])?> · <?=rph($it['snapshot_stage'])?> · <?=rph($it['snapshot_file_name'])?></div><?php if($it['snapshot_onedrive_url']):?><a target="_blank" rel="noopener" href="<?=rph($it['snapshot_onedrive_url'])?>">Mở hồ sơ trên OneDrive</a><?php endif?>
<?php $rq=$db->prepare('SELECT * FROM design_release_item_references WHERE package_item_id=? ORDER BY id');$rq->execute([(int)$it['id']]);$refs=$rq->fetchAll();if($refs):?><div class="small" style="margin-top:8px"><b>Hồ sơ bộ môn liên quan:</b><?php foreach($refs as $ref):?><div>↳ <?=rph($ref['snapshot_discipline'].' · '.$ref['snapshot_doc_code'].' · '.$ref['snapshot_title'].' · '.$ref['snapshot_revision'])?> <?=rph($ref['relationship_note'])?></div><?php endforeach?></div><?php endif?>
<?php if($editable&&(rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$package['issuing_discipline_id'])||rp_can_lead($db,$userId,$isAdmin,$projectId))):?><form method="post" onsubmit="return confirm('Bỏ hồ sơ này khỏi gói phát hành?')"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="remove_item"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="item_id" value="<?=$it['id']?>"><button class="btn danger" type="submit">Bỏ khỏi gói</button></form><?php endif?></div><?php endforeach?>
<?php if(!$items):?><p class="muted">Chưa có hồ sơ trong gói.</p><?php endif?>
<?php if($canAdd):?><div class="item"><h3>Chuyên viên bổ sung hồ sơ</h3><form method="post"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="add_item"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label>Hồ sơ CURRENT đã được GĐB duyệt thuộc bộ môn phát hành</label><select name="document_file_id" required><option value="">-- Chọn hồ sơ --</option><?php foreach($availableFiles as $f):?><option value="<?=$f['id']?>"><?=rph($f['doc_code'].' · '.$f['title'].' · '.$f['revision'])?></option><?php endforeach?></select></div><div class="field"><label>Hồ sơ bộ môn liên quan (giữ nguyên phiên bản tham chiếu)</label><select name="reference_file_ids[]" multiple><?php foreach($referenceFiles as $f):?><option value="<?=$f['id']?>"><?=rph($f['discipline'].' · '.$f['doc_code'].' · '.$f['title'].' · '.$f['revision'])?></option><?php endforeach?></select><span class="small muted">Có thể chọn nhiều hồ sơ ở các bộ môn khác nhau. Trên máy tính giữ Ctrl khi chọn nhiều.</span></div><div class="field"><label>Ghi chú quan hệ / cơ sở phối hợp</label><input name="item_note" placeholder="Ví dụ: Kết cấu móng tham chiếu kiến trúc TKKT v2"></div><button type="submit">Thêm hồ sơ vào gói</button></form></div><?php endif?>
<?php if($package['status']==='draft'||$package['status']==='returned_to_specialist'):?><p class="small muted">Gói đang ở trạng thái có thể chỉnh sửa. Sau khi CV bổ sung xong, CN trình duyệt.</p><?php if(rp_can_lead($db,$userId,$isAdmin,$projectId)&&$items):?><form method="post" onsubmit="return confirm('Trình gói phát hành này cho Chủ nhiệm duyệt?')"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="submit_package"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><button type="submit">Trình duyệt gói phát hành</button></form><?php endif?><?php endif?>
<?php if($canLead):?><form class="item" method="post"><h3>Chủ nhiệm duyệt gói</h3><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="lead_review"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label>Ý kiến</label><textarea name="comments"></textarea></div><div class="row"><button name="decision" value="approved">Duyệt</button><button class="btn danger" name="decision" value="rejected">Yêu cầu chỉnh sửa</button></div></form><?php endif?>
<?php if($canDirector):?><form class="item" method="post"><h3>GĐB duyệt cấp cuối</h3><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="director_review"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label>Ý kiến</label><textarea name="comments"></textarea></div><div class="row"><button name="decision" value="approved">Duyệt</button><button class="btn danger" name="decision" value="rejected">Yêu cầu chỉnh sửa</button></div></form><?php endif?>
<?php if($canRelease):?><form class="item" method="post" onsubmit="return confirm('Xác nhận phát hành gói? Sau thao tác này, danh sách hồ sơ và các phiên bản tham chiếu sẽ không thể chỉnh sửa.')"><h3>Xác nhận phát hành</h3><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="release_package"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label>Ghi chú phát hành</label><textarea name="release_note"></textarea></div><button type="submit">Xác nhận đã phát hành</button></form><?php endif?>
<h3>Lịch sử xử lý</h3><table class="table"><tr><th>Thời điểm</th><th>Sự kiện</th><th>Người thực hiện</th><th>Chi tiết</th></tr><?php foreach($events as $ev):?><tr><td class="small"><?=rph($ev['created_at'])?></td><td><?=rph($ev['event_key'])?></td><td><?=rph($ev['actor_name']??'')?></td><td><?=rph($ev['details'])?></td></tr><?php endforeach?></table>
</section><?php elseif(!$canCreate):?><section class="card">Chọn một gói phát hành ở danh sách bên trái. Chủ nhiệm dự án có thể tạo gói mới.</section><?php endif?>
</section></div><?php endif?>
<?php endif?></main></html>
