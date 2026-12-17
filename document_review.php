<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
require_once __DIR__.'/qltk_i18n.php';
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}$cfg=require $cfgFile;require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/project_notifications_lib.php';require_once __DIR__.'/notifications_lib.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function rh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rcsrf():string{if(empty($_SESSION['document_review_csrf']))$_SESSION['document_review_csrf']=bin2hex(random_bytes(32));return $_SESSION['document_review_csrf'];}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');$error='';$notice=$_SESSION['document_review_notice']??'';unset($_SESSION['document_review_notice']);
if($_SERVER['REQUEST_METHOD']==='POST'){
 $recallMoves=[];
 try{
  if(!hash_equals((string)($_SESSION['document_review_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn.'));
  $fileId=(int)($_POST['file_id']??0);$action=(string)($_POST['action']??'');$decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));
  if(in_array($action,['withdraw_lead_approval','withdraw_director_approval'],true)){
   if($fileId<1||$comments==='')throw new RuntimeException(qltk_t('Hãy nhập lý do thu hồi.'));
   if(mb_strlen($comments,'UTF-8')>1000)throw new RuntimeException(qltk_t('Lý do thu hồi tối đa 1.000 ký tự.'));
   $docLookup=$db->prepare('SELECT document_id FROM document_files WHERE id=?');$docLookup->execute([$fileId]);$documentId=(int)$docLookup->fetchColumn();
   if($documentId<1)throw new RuntimeException(qltk_t('Không tìm thấy phiên bản hồ sơ.'));
   $db->beginTransaction();$lockDoc=$db->prepare('SELECT id FROM documents WHERE id=? FOR UPDATE');$lockDoc->execute([$documentId]);
   $q=$db->prepare('SELECT f.*,d.project_id,d.doc_code,d.title,d.current_revision,d.onedrive_url current_document_url,p.code project_code,p.name project_name FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id WHERE f.id=? AND p.archived_at IS NULL FOR UPDATE');
   $q->execute([$fileId]);$file=$q->fetch();if(!$file)throw new RuntimeException(qltk_t('Không tìm thấy phiên bản hồ sơ.'));
   if((int)$file['uploaded_by']===$userId)throw new RuntimeException(qltk_t('Người tải hồ sơ không được tự thu hồi quyết định duyệt.'));
   $actorStage='';
   if($action==='withdraw_lead_approval'){
    if($file['review_status']!=='pending_director')throw new RuntimeException(qltk_t('Chỉ hồ sơ đã qua Chủ nhiệm và đang chờ GĐB mới được CN thu hồi.'));
    $check=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$check->execute([$userId,(int)$file['project_id']]);
    if(!$check->fetchColumn())throw new RuntimeException(qltk_t('Bạn không phải Chủ nhiệm được phân công của dự án này.'));
    $db->prepare("UPDATE document_files SET review_status='pending_lead',reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=? AND review_status='pending_director'")->execute([$userId,$comments,$fileId]);
    $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'withdrawn_by_lead','pending_director','pending_lead',?,?)")->execute([$fileId,$userId,$comments]);
    $actorStage='project_lead';
   }else{
    if($file['review_status']!=='approved'||(int)$file['is_current']!==1)throw new RuntimeException(qltk_t('GĐB chỉ có thể thu hồi phiên bản đang là bản chính thức và đã được duyệt.'));
    // Freeze drawing approvals once the file is included in a GĐB-approved released package.
    $releasedPackageCheck=$db->prepare("SELECT rp.package_code,rp.title FROM design_release_packages rp WHERE rp.status='released' AND (EXISTS(SELECT 1 FROM design_release_package_items i WHERE i.package_id=rp.id AND i.document_file_id=?) OR EXISTS(SELECT 1 FROM design_release_item_references ir JOIN design_release_package_items i ON i.id=ir.package_item_id WHERE i.package_id=rp.id AND ir.referenced_document_file_id=?)) ORDER BY rp.released_at DESC,rp.id DESC LIMIT 1");
    $releasedPackageCheck->execute([$fileId,$fileId]);$lockedPackage=$releasedPackageCheck->fetch();
    if($lockedPackage)throw new RuntimeException(qltk_t('Không thể thu hồi phê duyệt bản vẽ này vì đã thuộc gói phát hành').' '.$lockedPackage['package_code'].' · '.$lockedPackage['title'].' '.qltk_t('được GĐB phê duyệt. Sản phẩm đã phát hành phải được giữ nguyên; nếu cần điều chỉnh, hãy lập gói phát hành mới.'));
    $check=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");$check->execute([$userId]);
    if(!$check->fetchColumn())throw new RuntimeException(qltk_t('Chỉ GĐB được thu hồi phê duyệt cuối.'));
    $od=qltk_od_read();if(empty($od['access_token']))throw new RuntimeException(qltk_t('Cần kết nối OneDrive để thu hồi bản chính thức về PENDING_REVIEW.'));
    $pendingFolder=(string)$file['pending_folder_id'];$officialFolder=(string)$file['official_folder_id'];
    if($pendingFolder===''||$officialFolder===''||empty($file['onedrive_item_id']))throw new RuntimeException(qltk_t('Thiếu thông tin tệp hoặc thư mục OneDrive để thu hồi an toàn.'));
    $moveTracked=function(string $itemId,string $destination)use(&$recallMoves,$od):void{
     if($itemId==='')return;$source=qltk_od_item_parent($itemId,$od);if($source!==$destination){qltk_od_move_item($itemId,$destination,$od);$recallMoves[]=['id'=>$itemId,'folder'=>$source];}
    };
    $moveTracked((string)$file['onedrive_item_id'],$pendingFolder);
    $editQ=$db->prepare('SELECT * FROM document_file_editables WHERE document_file_id=? FOR UPDATE');$editQ->execute([$fileId]);
    foreach($editQ->fetchAll() as $editable)$moveTracked((string)$editable['onedrive_item_id'],$pendingFolder);
    $previousQ=$db->prepare("SELECT * FROM document_files WHERE document_id=? AND id<>? AND sequence_no<? AND review_status IN ('approved','legacy_approved') ORDER BY sequence_no DESC,id DESC LIMIT 1 FOR UPDATE");
    $previousQ->execute([$documentId,$fileId,(int)$file['sequence_no']]);$previous=$previousQ->fetch();
    if($previous){
     if(empty($previous['onedrive_item_id']))throw new RuntimeException(qltk_t('Phiên bản chính thức trước đó thiếu OneDrive item ID; không thể khôi phục CURRENT an toàn.'));
     $moveTracked((string)$previous['onedrive_item_id'],$officialFolder);
     $prevEditQ=$db->prepare('SELECT * FROM document_file_editables WHERE document_file_id=? FOR UPDATE');$prevEditQ->execute([(int)$previous['id']]);
     foreach($prevEditQ->fetchAll() as $editable)$moveTracked((string)$editable['onedrive_item_id'],$officialFolder);
    }
    $db->prepare("UPDATE document_files SET review_status='pending_director',is_current=0,reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=? AND review_status='approved' AND is_current=1")->execute([$userId,$comments,$fileId]);
    $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'withdrawn_by_director','approved','pending_director',?,?)")->execute([$fileId,$userId,$comments]);
    if($previous){
     $db->prepare('UPDATE document_files SET is_current=1 WHERE id=?')->execute([(int)$previous['id']]);
     $db->prepare("UPDATE documents SET current_revision=?,current_status='Đã duyệt phát hành',onedrive_url=? WHERE id=?")->execute([$previous['revision'],(string)$previous['onedrive_url'],$documentId]);
    }else{
     $db->prepare("UPDATE documents SET current_revision='',current_status='Chờ Giám đốc duyệt lại',onedrive_url=NULL WHERE id=?")->execute([$documentId]);
    }
    $actorStage='director';
   }
   $db->commit();
   // Email notifications are intentionally deferred to the later notification phase.
   $_SESSION['document_review_notice']=qltk_t($actorStage==='director'?'Đã thu hồi phê duyệt cuối. Phiên bản được đưa về PENDING_REVIEW, bản chính thức trước đó (nếu có) đã được khôi phục; hồ sơ đang chờ GĐB kiểm tra lại.':'Đã thu hồi quyết định của Chủ nhiệm. Hồ sơ quay lại hàng chờ Chủ nhiệm; GĐB chưa cần xử lý.');
   header('Location: document_review.php');exit;
  }
  if(!in_array($decision,['approved','rejected'],true))throw new RuntimeException(qltk_t('Quyết định không hợp lệ.'));
  // Serialize all review decisions for the same document before checking its state.
  $docLookup=$db->prepare('SELECT document_id FROM document_files WHERE id=?');
  $docLookup->execute([$fileId]);$documentId=(int)$docLookup->fetchColumn();
  if($documentId<1)throw new RuntimeException(qltk_t('Không tìm thấy phiên bản hồ sơ.'));
  $db->beginTransaction();
  $lockDoc=$db->prepare('SELECT id FROM documents WHERE id=? FOR UPDATE');
  $lockDoc->execute([$documentId]);
  $q=$db->prepare('SELECT f.*,d.project_id,d.doc_code,d.title,d.discipline,d.discipline_id,d.current_revision,p.code project_code,p.name project_name FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id WHERE f.id=? AND p.archived_at IS NULL FOR UPDATE');
  $q->execute([$fileId]);$file=$q->fetch();if(!$file)throw new RuntimeException(qltk_t('Không tìm thấy phiên bản hồ sơ.'));
  if((int)$file['uploaded_by']===$userId)throw new RuntimeException(qltk_t('Người tải hồ sơ không được tự duyệt phiên bản do mình tải lên.'));
  $roleStage='';
  if($file['review_status']==='pending_lead'){
   $check=$db->prepare("SELECT r.id FROM project_user_roles r WHERE r.user_id=? AND r.project_id=? AND r.role_key='project_lead' AND r.active=1 LIMIT 1");
   $check->execute([$userId,(int)$file['project_id']]);
   if(!$check->fetchColumn())throw new RuntimeException(qltk_t('Bạn không phải chủ nhiệm được phân công cho dự án này.'));
   $roleStage='project_lead';$next=$decision==='approved'?'pending_director':'rejected_lead';
  } elseif($file['review_status']==='pending_director'){
   $check=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");
   $check->execute([$userId]);if(!$check->fetchColumn())throw new RuntimeException(qltk_t('Chỉ Giám đốc Ban được duyệt cấp cuối.'));
   $roleStage='director';$next=$decision==='approved'?'approved':'rejected_director';
  } else throw new RuntimeException(qltk_t('Phiên bản này không ở trạng thái chờ duyệt.'));
  $od=qltk_od_read();
  $movedNew=null;$movedOld=[];$movedEditableNew=[];$movedEditableOld=[];
  if($roleStage==='director'&&$decision==='approved'){
   if(empty($od['access_token']))throw new RuntimeException(qltk_t('Cần kết nối OneDrive để đưa phiên bản được duyệt vào thư mục chính thức.'));
   $officialFolder=(string)$file['official_folder_id'];if($officialFolder==='')throw new RuntimeException(qltk_t('Thiếu thư mục hồ sơ chính thức trên OneDrive.'));
   if(empty($file['onedrive_item_id']))throw new RuntimeException(qltk_t('Không có OneDrive item ID để phát hành phiên bản.'));
   // Move the approved file first. Only then archive the previous official version.
   $movedNew=qltk_od_move_item((string)$file['onedrive_item_id'],$officialFolder,$od);
   $newEditableQ=$db->prepare('SELECT * FROM document_file_editables WHERE document_file_id=? FOR UPDATE');$newEditableQ->execute([$fileId]);
   foreach($newEditableQ->fetchAll() as $editable){
    if(empty($editable['onedrive_item_id']))continue;
    $from=qltk_od_item_parent((string)$editable['onedrive_item_id'],$od);
    if($from!==$officialFolder){qltk_od_move_item((string)$editable['onedrive_item_id'],$officialFolder,$od);$movedEditableNew[]=['id'=>(string)$editable['onedrive_item_id'],'folder'=>$from];}
   }
   $oldQ=$db->prepare('SELECT * FROM document_files WHERE document_id=? AND id<>? AND sequence_no<? ORDER BY sequence_no,id FOR UPDATE');$oldQ->execute([(int)$file['document_id'],$fileId,(int)$file['sequence_no']]);$oldFiles=$oldQ->fetchAll();
   if($oldFiles){
    $archiveFolder=(string)($file['archive_folder_id']??'');if($archiveFolder==='')throw new RuntimeException(qltk_t('Thiếu thư mục ARCHIVE trên OneDrive.'));
    foreach($oldFiles as $old){
     if(!empty($old['onedrive_item_id'])){
      $oldArchive=(string)($old['archive_folder_id']??$archiveFolder);if($oldArchive==='')$oldArchive=$archiveFolder;
      $oldSource=qltk_od_item_parent((string)$old['onedrive_item_id'],$od);
      if($oldSource!==$oldArchive){qltk_od_move_item((string)$old['onedrive_item_id'],$oldArchive,$od);$movedOld[]=['id'=>(string)$old['onedrive_item_id'],'folder'=>$oldSource,'url'=>$old['onedrive_url']??''];}
     }
     $oldEditableQ=$db->prepare('SELECT * FROM document_file_editables WHERE document_file_id=? FOR UPDATE');$oldEditableQ->execute([(int)$old['id']]);
     foreach($oldEditableQ->fetchAll() as $oldEditable){
      if(empty($oldEditable['onedrive_item_id']))continue;
      $editableArchive=(string)($oldEditable['archive_folder_id']??$oldArchive);if($editableArchive==='')$editableArchive=$oldArchive;
      $editableSource=qltk_od_item_parent((string)$oldEditable['onedrive_item_id'],$od);
      if($editableSource!==$editableArchive){qltk_od_move_item((string)$oldEditable['onedrive_item_id'],$editableArchive,$od);$movedEditableOld[]=['id'=>(string)$oldEditable['onedrive_item_id'],'folder'=>$editableSource];}
     }
    }
   }
  }
  $db->prepare('INSERT INTO document_file_reviews(document_file_id,review_stage,decision,reviewer_id,comments) VALUES(?,?,?,?,?)')->execute([$fileId,$roleStage,$decision,$userId,$comments]);
  $db->prepare('INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,?,?,?,?,?)')->execute([$fileId,$decision,$file['review_status'],$next,$userId,$comments]);
  if($roleStage==='director'&&$decision==='approved'){
   $db->prepare('UPDATE document_files SET is_current=0 WHERE document_id=? AND sequence_no<?')->execute([(int)$file['document_id'],(int)$file['sequence_no']]);
   $db->prepare("UPDATE document_files SET review_status='approved',is_current=1,reviewed_by=?,reviewed_at=NOW(),review_note=?,onedrive_url=? WHERE id=?")->execute([$userId,$comments,(string)($movedNew['webUrl']??$file['onedrive_url']),$fileId]);
   $db->prepare("UPDATE documents SET current_revision=?,current_status='Đã duyệt phát hành',onedrive_url=? WHERE id=?")->execute([$file['revision'],(string)($movedNew['webUrl']??$file['onedrive_url']),(int)$file['document_id']]);
   // Preserve every released package snapshot and ask the responsible CV to assess impact.
   if(!empty($oldFiles)){
    $releasedItems=$db->prepare("SELECT i.id package_item_id,i.package_id FROM design_release_package_items i JOIN design_release_packages rp ON rp.id=i.package_id WHERE i.document_file_id=? AND rp.status='released'");
    $assessmentInsert=$db->prepare("INSERT IGNORE INTO design_release_update_assessments(project_id,package_id,package_item_id,old_document_file_id,new_document_file_id,discipline_id,status) VALUES(?,?,?,?,?,?,'pending')");
    $supersede=$db->prepare("UPDATE design_release_update_assessments
      SET notes=CONCAT(IF(TRIM(COALESCE(notes,''))='', '', CONCAT(TRIM(notes),'\\n')), 'Phiên bản này đã được thay thế; trạng thái đánh giá trước đó: ', status, '. Chỉ lưu vết, không phát hành.'),
          status='superseded',decision_at=COALESCE(decision_at,NOW())
      WHERE package_item_id=? AND status IN ('pending','needs_update','not_needed') AND new_document_file_id<>?");
    foreach($oldFiles as $oldVersion){
     $releasedItems->execute([(int)$oldVersion['id']]);
     foreach($releasedItems->fetchAll(PDO::FETCH_ASSOC) as $releasedItem){
      $supersede->execute([(int)$releasedItem['package_item_id'],$fileId]);
      $assessmentInsert->execute([(int)$file['project_id'],(int)$releasedItem['package_id'],(int)$releasedItem['package_item_id'],(int)$oldVersion['id'],$fileId,(int)$file['discipline_id']]);
     }
    }
   }
  } else {
   $db->prepare('UPDATE document_files SET review_status=?,reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=?')->execute([$next,$userId,$comments,$fileId]);
  }
  $db->commit();
  $reviewSummary=qltk_t('Dự án: ').$file['project_code']." · ".$file['project_name']."\n".qltk_t('Hồ sơ: ').$file['doc_code']." · ".$file['title']."\n".qltk_t('Phiên bản: ').$file['revision']."\n".qltk_t('Quyết định: ').qltk_t($decision==='approved'?'Đã duyệt':'Trả lại')."\n".qltk_t('Cấp duyệt: ').qltk_t($roleStage==='project_lead'?'Chủ nhiệm dự án':'Giám đốc Ban')."\n".qltk_t('Ý kiến: ').$comments;
  // Email delivery is deliberately deferred; this phase only updates the in-app inbox.
  $notifyIds=[(int)$file['uploaded_by']];
  $directorIds=[];
  if($roleStage==='project_lead' && $decision==='approved'){
   $notify=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND project_id IS NULL AND active=1");
   $notify->execute();$directorIds=array_map('intval',$notify->fetchAll(PDO::FETCH_COLUMN));
  } elseif($roleStage==='director') {
   $leads=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='project_lead' AND project_id=? AND active=1");
   $leads->execute([(int)$file['project_id']]);
   $notifyIds=array_values(array_unique(array_merge($notifyIds,array_map('intval',$leads->fetchAll(PDO::FETCH_COLUMN)))));
  }
  try {
   // One unread digest per recipient/project/review stage, not one alert per drawing.
   qltk_upsert_review_result_notification($db,(int)$file['project_id'],$roleStage,
    qltk_t($roleStage==='project_lead'?'Chủ nhiệm đã xử lý hồ sơ':'GĐB đã xử lý hồ sơ').' · '.$file['project_code'],
    $reviewSummary,
    'document_review.php?file_id='.(int)$fileId,
    $notifyIds,(int)$fileId);
  } catch(Throwable $notifyError) { error_log('[QLTK_IN_APP_REVIEW_NOTIFY] '.$notifyError->getMessage()); }
  qltk_resolve_document_review_notifications($db,$userId,(int)$fileId);
   // Email is dispatched by the central review-result notification helper.
  if($roleStage==='project_lead' && $decision==='approved'){
   foreach($directorIds as $directorId){ qltk_sync_pending_review_notifications($db,(int)$directorId); }
  }
  $_SESSION['document_review_notice']=qltk_t($decision==='approved'?($roleStage==='project_lead'?'Đã duyệt cấp chủ nhiệm; hồ sơ chuyển Giám đốc Ban.':'Đã duyệt cấp cuối; phiên bản mới trở thành bản chính thức và bản cũ được chuyển vào ARCHIVE.'):'Đã trả lại phiên bản hồ sơ; bản chính thức hiện tại không thay đổi.');
  if(!empty($_POST['bulk_ajax'])){header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true,'file_id'=>$fileId,'message'=>$_SESSION['document_review_notice']],JSON_UNESCAPED_UNICODE);exit;}
  header('Location: document_review.php');exit;
 }catch(Throwable $e){
  if($db->inTransaction()){
   // Restore every OneDrive item moved by a recall if its database transaction fails.
   if(isset($od)&&!empty($od['access_token'])){
    foreach(array_reverse($recallMoves??[]) as $m){try{if($m['folder']!=='')qltk_od_move_item($m['id'],$m['folder'],$od);}catch(Throwable $compensationError){error_log('[QLTK_RECALL_RECOVERY] Could not restore item '.$m['id'].': '.$compensationError->getMessage());}}
   }
   // Compensate OneDrive moves if the database transition did not commit.
   if(isset($od)&&!empty($od['access_token'])){
    foreach(array_reverse($movedEditableOld??[]) as $m){try{if($m['folder']!=='')qltk_od_move_item($m['id'],$m['folder'],$od);}catch(Throwable $compensationError){error_log('[QLTK_REVIEW_RECOVERY] Could not restore archived editable '.$m['id'].': '.$compensationError->getMessage());}}
    foreach(array_reverse($movedOld??[]) as $m){try{if($m['folder']!=='')qltk_od_move_item($m['id'],$m['folder'],$od);}catch(Throwable $compensationError){error_log('[QLTK_REVIEW_RECOVERY] Could not restore archived item '.$m['id'].': '.$compensationError->getMessage());}}
    foreach(array_reverse($movedEditableNew??[]) as $m){try{if($m['folder']!=='')qltk_od_move_item($m['id'],$m['folder'],$od);}catch(Throwable $compensationError){error_log('[QLTK_REVIEW_RECOVERY] Could not restore pending editable '.$m['id'].': '.$compensationError->getMessage());}}
   }
   if(!empty($movedNew)&&!empty($file['pending_folder_id'])&&isset($od)){
    try{qltk_od_move_item((string)$file['onedrive_item_id'],(string)$file['pending_folder_id'],$od);}catch(Throwable $compensationError){error_log('[QLTK_REVIEW_RECOVERY] Could not return approved item to pending folder: '.$compensationError->getMessage());}
   }
   $db->rollBack();
  }
  if(!empty($_POST['bulk_ajax'])){http_response_code(400);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);exit;}
  $error=$e->getMessage();
 }
}
$q=$db->query("SELECT f.id,f.document_id,f.revision,f.file_name,f.file_size,f.onedrive_url,f.review_status,f.uploaded_at,f.submission_batch_key,d.project_id,d.doc_code,d.title,d.stage,d.discipline,d.project_contract_package_id,d.project_contractor_id,cp.package_code,cp.package_name,ct.contractor_code,ct.contractor_name,d.submission_group_key,d.submission_source_name,d.submission_page_no,d.submission_page_count,p.code project_code,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id LEFT JOIN project_contract_packages cp ON cp.id=d.project_contract_package_id LEFT JOIN project_contractors ct ON ct.id=d.project_contractor_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by WHERE p.archived_at IS NULL AND f.review_status IN ('pending_lead','pending_director') ORDER BY CASE f.review_status WHEN 'pending_lead' THEN 1 ELSE 2 END,f.uploaded_at");
$pending=$q->fetchAll();$visible=[];
$leadCheck=$db->prepare("SELECT r.id FROM project_user_roles r WHERE r.user_id=? AND r.project_id=? AND r.role_key='project_lead' AND r.active=1 LIMIT 1");
$directorCheck=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");$directorCheck->execute([$userId]);$isDirector=(bool)$directorCheck->fetchColumn();
foreach($pending as $p){
 $can=false;
 if($p['review_status']==='pending_director'){$can=$isDirector;$leadCheck->execute([$userId,(int)$p['project_id']]);$can=$can||(bool)$leadCheck->fetchColumn();}
 else{$leadCheck->execute([$userId,(int)$p['project_id']]);$can=(bool)$leadCheck->fetchColumn();}
 if($can)$visible[]=$p;
}
$historyQ=$db->prepare("SELECT id,revision,file_name,onedrive_url,review_status,review_note,uploaded_at,sequence_no FROM document_files WHERE document_id=? ORDER BY sequence_no,id");
$editableHistoryQ=$db->prepare('SELECT e.* FROM document_file_editables e JOIN document_files f ON f.id=e.document_file_id WHERE f.document_id=? ORDER BY f.sequence_no,e.id');
foreach($visible as &$item){
 $historyQ->execute([(int)$item['document_id']]);$item['version_history']=$historyQ->fetchAll();
 $editableHistoryQ->execute([(int)$item['document_id']]);$allEditables=$editableHistoryQ->fetchAll();$item['editable_files']=[];
 foreach($allEditables as $editable){if((int)$editable['document_file_id']===(int)$item['id'])$item['editable_files'][]=$editable;}
 foreach($item['version_history'] as &$version){$version['editable_files']=[];foreach($allEditables as $editable){if((int)$editable['document_file_id']===(int)$version['id'])$version['editable_files'][]=$editable;}}
 unset($version);
}
unset($item);
?><!doctype html><html lang="<?=rh(qltk_language()==="zh"?"zh-CN":qltk_language())?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=rh(qltk_t("Duyệt hồ sơ"))?> · QLTK</title><style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}main{max-width:1150px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px}label{display:block;font-size:13px;font-weight:bold;margin:10px 0}textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:7px;font:14px Arial}button,.btn{background:var(--blue);color:#fff;border:0;border-radius:7px;padding:10px 14px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.reject{background:#8d3434}.muted{color:var(--muted)}.notice{background:#eef6ff;border:1px solid #d2e4fa;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:11px;border-radius:8px}.meta{display:flex;gap:14px;flex-wrap:wrap;font-size:13px}.actions{display:flex;gap:8px;flex-wrap:wrap}a{color:var(--blue)}</style>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'review', (string)($cfg['app_name'] ?? 'QLTK')); ?><main><h1><?=rh(qltk_t("Hồ sơ chờ duyệt"))?></h1><p class="muted"><?=rh(qltk_t("Quy trình: Chuyên viên tải lên → Chủ nhiệm dự án → Giám đốc Ban. Chỉ khi Giám đốc duyệt, tệp mới thành bản chính thức; phiên bản chính thức trước đó được chuyển vào ARCHIVE."))?></p>
<?php if($notice):?><p class="notice"><?=rh(qltk_t($notice))?></p><?php endif?><?php if($error):?><p class="error"><?=rh(qltk_t($error))?></p><?php endif?>
<?php foreach($visible as $p):?><section class="card"><label style="display:flex;align-items:center;gap:8px"><input type="checkbox" class="bulk-review-item" value="<?=rh($p['id'])?>" data-kind="pending" data-batch="<?=rh($p['submission_batch_key']?: ('single-'.$p['id']))?>" data-bulk-action="<?=rh(($p['review_status']==='pending_director'&&!$isDirector)?'withdraw_lead_approval':'decision')?>"> <?=rh(qltk_t('Chọn bản vẽ này'))?> · <button type="button" class="btn" onclick="qltkSelectBatch(this)"><?=rh(qltk_t('Chọn cùng lô'))?></button></label><h2><?=rh($p['project_code'].' · '.$p['doc_code'].' · '.$p['title'])?></h2><div class="meta"><span><?=rh($p['stage'])?> / <?=rh($p['discipline'])?></span><?php if(!empty($p['package_code'])):?><span><?=rh(qltk_t('Gói thầu:'))?> <b><?=rh($p['package_code'].' · '.$p['package_name'])?></b></span><span><?=rh(qltk_t('Nhà thầu:'))?> <?=rh(($p['contractor_code']??'').' · '.($p['contractor_name']??''))?></span><?php endif?><span><?=rh(qltk_t('Phiên bản:'))?> <b><?=rh($p['revision'])?></b></span><span><?=rh(qltk_t('Người tải:'))?> <?=rh($p['uploader'])?></span><span><?=rh($p['uploaded_at'])?></span><span><?=rh($p['review_status']==='pending_lead'?'Chờ chủ nhiệm':'Chờ Giám đốc Ban')?></span></div><p><a href="<?=rh($p['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh(qltk_t('Mở PDF đang chờ trên OneDrive:'))?> <?=rh($p['file_name'])?></a></p>
<?php if(!empty($p['editable_files'])):?><div style="margin:8px 0;padding:10px;background:#f5f8fc;border-radius:8px"><b><?=rh(qltk_t('File nguồn editable liên kết với phiên bản'))?> <?=rh($p['revision'])?></b><ul><?php foreach($p['editable_files'] as $ef):?><li><a href="<?=rh($ef['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh($ef['original_filename'])?></a> <span class="muted">(<?=number_format((int)$ef['file_size']/1024,0,',','.')?> KB)</span></li><?php endforeach?></ul></div><?php endif?>
<?php if(!empty($p['version_history'])):?><div style="margin:14px 0;padding:12px;background:#f7f9fc;border:1px solid #dce4ee;border-radius:9px"><b><?=rh(qltk_t('Lịch sử các phiên bản của bản vẽ'))?></b><div style="overflow:auto;margin-top:8px"><table style="width:100%;border-collapse:collapse;font-size:13px"><tr><th style="text-align:left;padding:7px"><?=rh(qltk_t('Phiên bản'))?></th><th style="text-align:left;padding:7px"><?=rh(qltk_t('Trạng thái / thời điểm'))?></th><th style="text-align:left;padding:7px"><?=rh(qltk_t('Tệp / ý kiến duyệt'))?></th></tr><?php foreach($p['version_history'] as $vh):?><tr><td style="padding:7px;border-top:1px solid #dce4ee"><b><?=rh($vh['revision'])?></b></td><td style="padding:7px;border-top:1px solid #dce4ee"><?=rh($vh['review_status'])?><br><span class="muted"><?=rh($vh['uploaded_at'])?></span></td><td style="padding:7px;border-top:1px solid #dce4ee"><?php if(!empty($vh['onedrive_url'])):?><a href="<?=rh($vh['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh($vh['file_name'])?></a><?php else:?><?=rh($vh['file_name'])?><?php endif?><?php if(!empty($vh['review_note'])):?><div style="color:#a12626;margin-top:3px"><?=rh(qltk_t('Ý kiến:'))?> <?=nl2br(rh($vh['review_note']))?></div><?php endif?><?php if(!empty($vh['editable_files'])):?><div style="margin-top:5px"><b><?=rh(qltk_t('File nguồn:'))?></b> <?php foreach($vh['editable_files'] as $ef):?><div><a href="<?=rh($ef['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh($ef['original_filename'])?></a></div><?php endforeach?></div><?php endif?></td></tr><?php endforeach?></table></div></div><?php endif?>
<?php if($p['review_status']==='pending_director'&&!$isDirector):?><form method="post"><input type="hidden" name="csrf" value="<?=rh(rcsrf())?>"><input type="hidden" name="file_id" value="<?=rh($p['id'])?>"><label><?=rh(qltk_t('Lý do thu hồi quyết định Chủ nhiệm'))?><textarea name="comments" rows="2" required maxlength="1000"></textarea></label><div class="actions"><button class="reject" name="action" value="withdraw_lead_approval" onclick="return confirm('<?=rh(qltk_t('Thu hồi quyết định Chủ nhiệm và đưa hồ sơ về hàng chờ Chủ nhiệm?'))?>')"><?=rh(qltk_t('Thu hồi trình GĐB'))?></button></div></form><?php else:?><form method="post"><input type="hidden" name="csrf" value="<?=rh(rcsrf())?>"><input type="hidden" name="file_id" value="<?=rh($p['id'])?>"><label><?=rh(qltk_t('Ý kiến duyệt / lý do trả lại'))?><textarea name="comments" rows="2"></textarea></label><div class="actions"><button name="decision" value="approved"><?=rh(qltk_t('Duyệt'))?></button><button class="reject" name="decision" value="rejected"><?=rh(qltk_t('Trả lại'))?></button></div></form><?php endif?></section><?php endforeach?>
<section class="card" id="bulk-review-panel"><input type="hidden" id="bulk-review-csrf" value="<?=rh(rcsrf())?>"><b><?=rh(qltk_t("Thao tác hàng loạt với các bản vẽ đã chọn"))?></b><p class="muted"><?=rh(qltk_t('Hệ thống xử lý lần lượt từng bản vẽ, giữ nguyên kiểm tra quyền và lưu lịch sử riêng. Có thể theo dõi tiến độ và kết quả ngay tại đây.'))?></p><label for="bulk-review-comments"><?=rh(qltk_t('Ý kiến duyệt / lý do trả lại'))?></label><textarea id="bulk-review-comments" rows="3" maxlength="1000" placeholder="<?=rh(qltk_t('Nhập ý kiến chung cho các bản vẽ được chọn...'))?>"></textarea><div class="actions" style="margin-top:10px"><button type="button" onclick="qltkBulkPending('approved')"><?=rh(qltk_t('Duyệt các bản đã chọn'))?></button><button type="button" class="reject" onclick="qltkBulkPending('rejected')"><?=rh(qltk_t('Trả lại các bản đã chọn'))?></button><?php if(!$isDirector):?><button type="button" class="reject" onclick="qltkBulkPending('withdraw_lead_approval')"><?=rh(qltk_t('Thu hồi quyết định CNDA đã chọn'))?></button><?php endif?></div><div id="bulk-review-progress" class="notice" style="display:none;margin-top:12px" role="status" aria-live="polite"></div><div id="bulk-review-results" style="display:none;margin-top:10px"></div></section><?php if(!$visible):?><section class="card"><p class="muted"><?=rh(qltk_t('Hiện không có hồ sơ chờ duyệt trong phạm vi phân công của tài khoản này.'))?></p></section><?php endif?>
<?php if($isDirector):
$approvedQ=$db->query("SELECT f.id,f.revision,f.file_name,f.onedrive_url,f.uploaded_at,f.submission_batch_key,d.doc_code,d.title,d.stage,d.discipline,cp.package_code,cp.package_name,ct.contractor_code,ct.contractor_name,p.code project_code,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id LEFT JOIN project_contract_packages cp ON cp.id=d.project_contract_package_id LEFT JOIN project_contractors ct ON ct.id=d.project_contractor_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by WHERE p.archived_at IS NULL AND f.review_status='approved' AND f.is_current=1 AND NOT EXISTS(SELECT 1 FROM design_release_packages rp WHERE rp.status='released' AND (EXISTS(SELECT 1 FROM design_release_package_items i WHERE i.package_id=rp.id AND i.document_file_id=f.id) OR EXISTS(SELECT 1 FROM design_release_item_references ir JOIN design_release_package_items i ON i.id=ir.package_item_id WHERE i.package_id=rp.id AND ir.referenced_document_file_id=f.id))) ORDER BY f.uploaded_at DESC LIMIT 100");
$approvedCurrent=$approvedQ->fetchAll();
?>
<section class="card"><h2><?=rh(qltk_t("Thu hồi phê duyệt cấp cuối"))?></h2><p class="muted"><?=rh(qltk_t('Chỉ hiển thị các phiên bản đang là bản chính thức và chưa thuộc gói phát hành đã được GĐB phê duyệt. Hồ sơ đã nằm trong sản phẩm phát hành được giữ nguyên và không xuất hiện ở danh sách thao tác thu hồi.'))?></p>
<?php foreach($approvedCurrent as $a):?><div style="border-top:1px solid #dce4ee;padding:12px 0"><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" class="bulk-director-recall" value="<?=rh($a['id'])?>" data-batch="<?=rh($a['submission_batch_key']?: ('single-'.$a['id']))?>"> <?=rh(qltk_t('Chọn để thu hồi hàng loạt'))?> · <button type="button" class="btn" onclick="qltkSelectRecallBatch(this)"><?=rh(qltk_t('Chọn cùng lô'))?></button></label><b><?=rh($a['project_code'].' · '.$a['doc_code'].' · '.$a['title'])?></b><div class="meta"><span><?=rh($a['stage'].' / '.$a['discipline'])?></span><?php if(!empty($a['package_code'])):?><span><?=rh(qltk_t('Gói thầu:'))?> <?=rh($a['package_code'].' · '.$a['package_name'])?></span><span><?=rh(qltk_t('Nhà thầu:'))?> <?=rh(($a['contractor_code']??'').' · '.($a['contractor_name']??''))?></span><?php endif?><span><?=rh(qltk_t('Phiên bản:'))?> <?=rh($a['revision'])?></span><span><?=rh(qltk_t('Người nộp:'))?> <?=rh($a['uploader'])?></span></div><p><a href="<?=rh($a['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh(qltk_t('Mở bản chính thức:'))?> <?=rh($a['file_name'])?></a></p><form method="post"><input type="hidden" name="csrf" value="<?=rh(rcsrf())?>"><input type="hidden" name="file_id" value="<?=rh($a['id'])?>"><label><?=rh(qltk_t('Lý do thu hồi phê duyệt'))?><textarea name="comments" rows="2" required maxlength="1000"></textarea></label><button class="reject" name="action" value="withdraw_director_approval" onclick="return confirm('<?=rh(qltk_t('Thu hồi bản chính thức này và đưa về hàng chờ GĐB? Bản chính thức trước đó sẽ được khôi phục nếu có.'))?>')"><?=rh(qltk_t('Thu hồi phê duyệt'))?></button></form></div><?php endforeach?>
<?php if(!$approvedCurrent):?><p class="muted"><?=rh(qltk_t('Không có phiên bản chính thức nào đủ điều kiện thu hồi.'))?></p><?php endif?><div class="actions"><button type="button" class="reject" onclick="qltkBulkDirectorRecall()"><?=rh(qltk_t('Thu hồi các bản chính thức đã chọn'))?></button></div><div id="bulk-recall-progress" class="notice" style="display:none;margin-top:12px" role="status" aria-live="polite"></div><div id="bulk-recall-results" style="display:none;margin-top:10px"></div></section><?php endif?><script>
let qltkBulkRunning=false;
function qltkBulkLabel(id,selector){const box=[...document.querySelectorAll(selector)].find(x=>x.value===String(id));const pending=box?.closest('section.card')?.querySelector('h2')?.textContent?.trim();const recalled=box?.closest('div[style*="border-top"]')?.querySelector('b')?.textContent?.trim();return pending||recalled||(<?=json_encode(qltk_t("Bản vẽ #"))?>+id);}
function qltkEscape(s){return String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
async function qltkBulkSend(ids,fields){
 if(qltkBulkRunning)return;
 if(!ids.length){alert(<?=json_encode(qltk_t("Bạn chưa chọn bản vẽ nào."))?>);return;}
 const commentEl=document.getElementById(fields.commentInput||'bulk-review-comments');
 const reason=(commentEl?.value||'').trim();
 if(fields.commentsRequired&&!reason){alert(<?=json_encode(qltk_t("Vui lòng nhập lý do; trường này bắt buộc."))?>);commentEl?.focus();return;}
 const verb=fields.action==='withdraw_director_approval'?<?=json_encode(qltk_t("thu hồi phê duyệt"))?>:fields.action==='withdraw_lead_approval'?<?=json_encode(qltk_t("thu hồi quyết định Chủ nhiệm"))?>:fields.decision==='rejected'?<?=json_encode(qltk_t("trả lại"))?>:<?=json_encode(qltk_t("phê duyệt"))?>;
 if(!confirm(<?=json_encode(qltk_t("Xác nhận "))?>+verb+' '+ids.length+<?=json_encode(qltk_t(" bản vẽ? Ý kiến sẽ được lưu riêng trong lịch sử từng bản."))?>))return;
 qltkBulkRunning=true;
 document.querySelectorAll('#bulk-review-panel button').forEach(x=>x.disabled=true);
 const progress=document.getElementById(fields.progressId||(fields.action==='withdraw_director_approval'?'bulk-recall-progress':'bulk-review-progress'));
 const results=document.getElementById(fields.resultsId||(fields.action==='withdraw_director_approval'?'bulk-recall-results':'bulk-review-results'));
 const ok=[],bad=[];
 if(progress){progress.style.display='block';progress.textContent=<?=json_encode(qltk_t("Bắt đầu xử lý "))?>+ids.length+<?=json_encode(qltk_t(" bản vẽ..."))?>;}
 if(results){results.style.display='none';results.textContent='';}
 try{
  for(let i=0;i<ids.length;i++){
   const id=ids[i],label=qltkBulkLabel(id,fields.selector||'.bulk-review-item');
   if(progress)progress.textContent=<?=json_encode(qltk_t("Đang xử lý "))?>+(i+1)+'/'+ids.length+': '+label+<?=json_encode(qltk_t(" · Thành công "))?>+ok.length+<?=json_encode(qltk_t(" · Lỗi "))?>+bad.length;
   const fd=new FormData();fd.append('csrf',document.getElementById('bulk-review-csrf')?.value||'');fd.append('file_id',id);fd.append('comments',reason);fd.append('bulk_ajax','1');
   if(fields.action)fd.append('action',fields.action);if(fields.decision)fd.append('decision',fields.decision);
   try{
    const res=await fetch(location.pathname+location.search,{method:'POST',body:fd,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});
    const data=await res.json();if(!res.ok||!data.ok)throw new Error(data.message||('HTTP '+res.status));
    ok.push({id,label});
   }catch(e){bad.push({id,label,message:e.message||<?=json_encode(qltk_t("Lỗi kết nối"))?>});}
   if(progress)progress.textContent=<?=json_encode(qltk_t("Đã xử lý "))?>+(i+1)+'/'+ids.length+<?=json_encode(qltk_t(" · Thành công "))?>+ok.length+<?=json_encode(qltk_t(" · Lỗi "))?>+bad.length+(i<ids.length-1?<?=json_encode(qltk_t(" — đang tiếp tục..."))?>:'');
  }
  if(results){results.style.display='block';results.innerHTML='<b>'+<?=json_encode(qltk_t('Kết quả: '))?>+ok.length+'/'+ids.length+<?=json_encode(qltk_t(' thành công.'))?>+'</b>'+(ok.length?'<details style="margin-top:6px"><summary>'+<?=json_encode(qltk_t('Đã xử lý thành công ('))?>+ok.length+')</summary><ul>'+ok.map(x=>'<li>'+qltkEscape(x.label)+'</li>').join('')+'</ul></details>':'')+(bad.length?'<div class="error" style="margin-top:8px"><b>'+<?=json_encode(qltk_t('Chưa xử lý được ('))?>+bad.length+'):</b><ul>'+bad.map(x=>'<li>'+qltkEscape(x.label)+': '+qltkEscape(x.message)+'</li>').join('')+'</ul></div>':'');}
  ok.forEach(x=>{const el=[...document.querySelectorAll(fields.selector||'.bulk-review-item')].find(y=>y.value===String(x.id));if(el)el.checked=false;});
  if(progress)progress.textContent=<?=json_encode(qltk_t("Hoàn tất: "))?>+ok.length+'/'+ids.length+<?=json_encode(qltk_t(" thành công, "))?>+bad.length+<?=json_encode(qltk_t(" lỗi. "))?>+(bad.length?<?=json_encode(qltk_t("Các bản thành công đã được bỏ chọn; bạn có thể kiểm tra và chỉ chọn lại các bản lỗi."))?>:<?=json_encode(qltk_t("Danh sách sẽ tự tải lại."))?>);
  if(ok.length&&!bad.length)setTimeout(()=>location.reload(),3000);
 }finally{qltkBulkRunning=false;document.querySelectorAll('#bulk-review-panel button').forEach(x=>x.disabled=false);}
}
function qltkSelectBatch(btn){const box=btn.closest("label")?.querySelector("input[type=checkbox]");if(!box)return;document.querySelectorAll(".bulk-review-item").forEach(x=>{if(x.dataset.batch===box.dataset.batch)x.checked=true;});}
function qltkBulkPending(decision){const selected=[...document.querySelectorAll('.bulk-review-item:checked')];const eligible=selected.filter(x=>x.dataset.bulkAction===(decision==='withdraw_lead_approval'?'withdraw_lead_approval':'decision'));const skipped=selected.length-eligible.length;if(skipped)alert(skipped+<?=json_encode(qltk_t(" bản được chọn không thuộc thao tác này và sẽ được bỏ qua."))?>);const ids=eligible.map(x=>x.value);if(decision==='withdraw_lead_approval')return qltkBulkSend(ids,{action:decision,commentsRequired:true});return qltkBulkSend(ids,{decision,commentsRequired:decision==='rejected'});}
function qltkSelectRecallBatch(btn){const box=btn.closest("label")?.querySelector("input[type=checkbox]");if(!box)return;document.querySelectorAll(".bulk-director-recall").forEach(x=>{if(x.dataset.batch===box.dataset.batch)x.checked=true;});}
function qltkBulkDirectorRecall(){const ids=[...document.querySelectorAll('.bulk-director-recall:checked')].map(x=>x.value);return qltkBulkSend(ids,{action:'withdraw_director_approval',commentsRequired:true,selector:'.bulk-director-recall',progressId:'bulk-recall-progress',resultsId:'bulk-recall-results'});}
</script></main></html>
