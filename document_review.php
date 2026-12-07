<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit('Chưa cấu hình QLTK.');}$cfg=require $cfgFile;require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/notifications_lib.php';require_once __DIR__.'/project_notifications_lib.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function rh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rcsrf():string{if(empty($_SESSION['document_review_csrf']))$_SESSION['document_review_csrf']=bin2hex(random_bytes(32));return $_SESSION['document_review_csrf'];}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');$error='';$notice=$_SESSION['document_review_notice']??'';unset($_SESSION['document_review_notice']);
if($_SERVER['REQUEST_METHOD']==='POST'){
 $recallMoves=[];
 try{
  if(!hash_equals((string)($_SESSION['document_review_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn.');
  $fileId=(int)($_POST['file_id']??0);$action=(string)($_POST['action']??'');$decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));
  if(in_array($action,['withdraw_lead_approval','withdraw_director_approval'],true)){
   if($fileId<1||$comments==='')throw new RuntimeException('Hãy nhập lý do thu hồi.');
   if(mb_strlen($comments,'UTF-8')>1000)throw new RuntimeException('Lý do thu hồi tối đa 1.000 ký tự.');
   $docLookup=$db->prepare('SELECT document_id FROM document_files WHERE id=?');$docLookup->execute([$fileId]);$documentId=(int)$docLookup->fetchColumn();
   if($documentId<1)throw new RuntimeException('Không tìm thấy phiên bản hồ sơ.');
   $db->beginTransaction();$lockDoc=$db->prepare('SELECT id FROM documents WHERE id=? FOR UPDATE');$lockDoc->execute([$documentId]);
   $q=$db->prepare('SELECT f.*,d.project_id,d.doc_code,d.title,d.current_revision,d.onedrive_url current_document_url,p.code project_code,p.name project_name FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id WHERE f.id=? FOR UPDATE');
   $q->execute([$fileId]);$file=$q->fetch();if(!$file)throw new RuntimeException('Không tìm thấy phiên bản hồ sơ.');
   if((int)$file['uploaded_by']===$userId)throw new RuntimeException('Người tải hồ sơ không được tự thu hồi quyết định duyệt.');
   $actorStage='';
   if($action==='withdraw_lead_approval'){
    if($file['review_status']!=='pending_director')throw new RuntimeException('Chỉ hồ sơ đã qua Chủ nhiệm và đang chờ GĐB mới được CN thu hồi.');
    $check=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$check->execute([$userId,(int)$file['project_id']]);
    if(!$check->fetchColumn())throw new RuntimeException('Bạn không phải Chủ nhiệm được phân công của dự án này.');
    $db->prepare("UPDATE document_files SET review_status='pending_lead',reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=? AND review_status='pending_director'")->execute([$userId,$comments,$fileId]);
    $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'withdrawn_by_lead','pending_director','pending_lead',?,?)")->execute([$fileId,$userId,$comments]);
    $actorStage='project_lead';
   }else{
    if($file['review_status']!=='approved'||(int)$file['is_current']!==1)throw new RuntimeException('GĐB chỉ có thể thu hồi phiên bản đang là bản chính thức và đã được duyệt.');
    // Freeze drawing approvals once the file is included in a GĐB-approved released package.
    $releasedPackageCheck=$db->prepare("SELECT rp.package_code,rp.title FROM design_release_package_items i JOIN design_release_packages rp ON rp.id=i.package_id WHERE i.document_file_id=? AND rp.status='released' ORDER BY rp.released_at DESC,rp.id DESC LIMIT 1");
    $releasedPackageCheck->execute([$fileId]);$lockedPackage=$releasedPackageCheck->fetch();
    if($lockedPackage)throw new RuntimeException('Không thể thu hồi phê duyệt bản vẽ này vì đã thuộc gói phát hành '.$lockedPackage['package_code'].' · '.$lockedPackage['title'].' được GĐB phê duyệt. Sản phẩm đã phát hành phải được giữ nguyên; nếu cần điều chỉnh, hãy lập gói phát hành mới.');
    $check=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");$check->execute([$userId]);
    if(!$check->fetchColumn())throw new RuntimeException('Chỉ GĐB được thu hồi phê duyệt cuối.');
    $od=qltk_od_read();if(empty($od['access_token']))throw new RuntimeException('Cần kết nối OneDrive để thu hồi bản chính thức về PENDING_REVIEW.');
    $pendingFolder=(string)$file['pending_folder_id'];$officialFolder=(string)$file['official_folder_id'];
    if($pendingFolder===''||$officialFolder===''||empty($file['onedrive_item_id']))throw new RuntimeException('Thiếu thông tin tệp hoặc thư mục OneDrive để thu hồi an toàn.');
    $moveTracked=function(string $itemId,string $destination)use(&$recallMoves,$od):void{
     if($itemId==='')return;$source=qltk_od_item_parent($itemId,$od);if($source!==$destination){qltk_od_move_item($itemId,$destination,$od);$recallMoves[]=['id'=>$itemId,'folder'=>$source];}
    };
    $moveTracked((string)$file['onedrive_item_id'],$pendingFolder);
    $editQ=$db->prepare('SELECT * FROM document_file_editables WHERE document_file_id=? FOR UPDATE');$editQ->execute([$fileId]);
    foreach($editQ->fetchAll() as $editable)$moveTracked((string)$editable['onedrive_item_id'],$pendingFolder);
    $previousQ=$db->prepare("SELECT * FROM document_files WHERE document_id=? AND id<>? AND sequence_no<? AND review_status IN ('approved','legacy_approved') ORDER BY sequence_no DESC,id DESC LIMIT 1 FOR UPDATE");
    $previousQ->execute([$documentId,$fileId,(int)$file['sequence_no']]);$previous=$previousQ->fetch();
    if($previous){
     if(empty($previous['onedrive_item_id']))throw new RuntimeException('Phiên bản chính thức trước đó thiếu OneDrive item ID; không thể khôi phục CURRENT an toàn.');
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
   $recipientQ=$db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE project_id=? AND active=1");$recipientQ->execute([(int)$file['project_id']]);
   $recipientIds=array_map('intval',$recipientQ->fetchAll(PDO::FETCH_COLUMN));$recipientIds[]=(int)$file['uploaded_by'];
   if($actorStage==='project_lead'){
    $directorQ=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND project_id IS NULL AND active=1");$directorQ->execute();$recipientIds=array_merge($recipientIds,array_map('intval',$directorQ->fetchAll(PDO::FETCH_COLUMN)));
   }
   try{qltk_notify_users($db,$recipientIds,'QLTK: Hồ sơ đã bị thu hồi quyết định duyệt',
    "Dự án: ".$file['project_code']." · ".$file['project_name']."\nHồ sơ: ".$file['doc_code']." · ".$file['title']."\nPhiên bản: ".$file['revision']."\nNgười thu hồi: ".($actorStage==='director'?'GĐB':'Chủ nhiệm')."\nLý do: ".$comments."\nTrạng thái mới: ".($actorStage==='director'?'Chờ GĐB duyệt lại':'Chờ Chủ nhiệm duyệt lại').".");}
   catch(Throwable $notifyError){error_log('[QLTK_RECALL_NOTIFY] '.$notifyError->getMessage());}
   $_SESSION['document_review_notice']=$actorStage==='director'?'Đã thu hồi phê duyệt cuối. Phiên bản được đưa về PENDING_REVIEW, bản chính thức trước đó (nếu có) đã được khôi phục; hồ sơ đang chờ GĐB kiểm tra lại.':'Đã thu hồi quyết định của Chủ nhiệm. Hồ sơ quay lại hàng chờ Chủ nhiệm; GĐB chưa cần xử lý.';
   header('Location: document_review.php');exit;
  }
  if(!in_array($decision,['approved','rejected'],true))throw new RuntimeException('Quyết định không hợp lệ.');
  // Serialize all review decisions for the same document before checking its state.
  $docLookup=$db->prepare('SELECT document_id FROM document_files WHERE id=?');
  $docLookup->execute([$fileId]);$documentId=(int)$docLookup->fetchColumn();
  if($documentId<1)throw new RuntimeException('Không tìm thấy phiên bản hồ sơ.');
  $db->beginTransaction();
  $lockDoc=$db->prepare('SELECT id FROM documents WHERE id=? FOR UPDATE');
  $lockDoc->execute([$documentId]);
  $q=$db->prepare('SELECT f.*,d.project_id,d.doc_code,d.title,d.discipline,d.current_revision,p.code project_code,p.name project_name FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id WHERE f.id=? FOR UPDATE');
  $q->execute([$fileId]);$file=$q->fetch();if(!$file)throw new RuntimeException('Không tìm thấy phiên bản hồ sơ.');
  if((int)$file['uploaded_by']===$userId)throw new RuntimeException('Người tải hồ sơ không được tự duyệt phiên bản do mình tải lên.');
  $roleStage='';
  if($file['review_status']==='pending_lead'){
   $check=$db->prepare("SELECT r.id FROM project_user_roles r WHERE r.user_id=? AND r.project_id=? AND r.role_key='project_lead' AND r.active=1 LIMIT 1");
   $check->execute([$userId,(int)$file['project_id']]);
   if(!$check->fetchColumn())throw new RuntimeException('Bạn không phải chủ nhiệm được phân công cho dự án này.');
   $roleStage='project_lead';$next=$decision==='approved'?'pending_director':'rejected_lead';
  } elseif($file['review_status']==='pending_director'){
   $check=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");
   $check->execute([$userId]);if(!$check->fetchColumn())throw new RuntimeException('Chỉ Giám đốc Ban được duyệt cấp cuối.');
   $roleStage='director';$next=$decision==='approved'?'approved':'rejected_director';
  } else throw new RuntimeException('Phiên bản này không ở trạng thái chờ duyệt.');
  $od=qltk_od_read();
  $movedNew=null;$movedOld=[];$movedEditableNew=[];$movedEditableOld=[];
  if($roleStage==='director'&&$decision==='approved'){
   if(empty($od['access_token']))throw new RuntimeException('Cần kết nối OneDrive để đưa phiên bản được duyệt vào thư mục chính thức.');
   $officialFolder=(string)$file['official_folder_id'];if($officialFolder==='')throw new RuntimeException('Thiếu thư mục hồ sơ chính thức trên OneDrive.');
   if(empty($file['onedrive_item_id']))throw new RuntimeException('Không có OneDrive item ID để phát hành phiên bản.');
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
    $archiveFolder=(string)($file['archive_folder_id']??'');if($archiveFolder==='')throw new RuntimeException('Thiếu thư mục ARCHIVE trên OneDrive.');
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
  } else {
   $db->prepare('UPDATE document_files SET review_status=?,reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=?')->execute([$next,$userId,$comments,$fileId]);
  }
  $db->commit();
  $mailSubject='QLTK: Cập nhật duyệt hồ sơ '.$file['doc_code'];
  $mailBody="Dự án: ".$file['project_code']." · ".$file['project_name']."\nHồ sơ: ".$file['doc_code']." · ".$file['title']."\nPhiên bản: ".$file['revision']."\nQuyết định: ".($decision==='approved'?'Đã duyệt':'Trả lại')."\nCấp duyệt: ".($roleStage==='project_lead'?'Chủ nhiệm dự án':'Giám đốc Ban')."\nÝ kiến: ".$comments."\nĐăng nhập QLTK để xem chi tiết.";
  // Route notifications only to the next responsible reviewer and the submitting specialist.
  $notifyIds=[(int)$file['uploaded_by']];
  $directorIds=[];
  if($roleStage==='project_lead' && $decision==='approved'){
   $notify=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND project_id IS NULL AND active=1");
   $notify->execute();$directorIds=array_map('intval',$notify->fetchAll(PDO::FETCH_COLUMN));
   $mailSubject='QLTK: Hồ sơ đã qua Chủ nhiệm, chờ Giám đốc Ban';
   $notifyIds=array_values(array_unique(array_merge($notifyIds,$directorIds)));
  } elseif($roleStage==='director') {
   $leads=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='project_lead' AND project_id=? AND active=1");
   $leads->execute([(int)$file['project_id']]);
   $notifyIds=array_values(array_unique(array_merge($notifyIds,array_map('intval',$leads->fetchAll(PDO::FETCH_COLUMN)))));
  }
  qltk_notify_users($db,$notifyIds,$mailSubject,$mailBody);
  try {
   // Result goes to the submitter and (at final stage) the assigned project lead, never to the actor.
   qltk_create_project_notifications($db,(int)$file['project_id'],'review_result',
    'Kết quả duyệt hồ sơ '.$file['doc_code'],
    $mailBody,
    'document_review.php?file_id='.(int)$fileId,
    $notifyIds,'document_file',(int)$fileId);
   if($roleStage==='project_lead' && $decision==='approved'){
    qltk_create_project_notifications($db,(int)$file['project_id'],'action_required',
     'Hồ sơ cần GĐB duyệt: '.$file['doc_code'],
     'Hồ sơ đã qua Chủ nhiệm và đang chờ GĐB duyệt. '.$mailBody,
     'document_review.php?file_id='.(int)$fileId,
     $directorIds,'document_file',(int)$fileId);
   }
  } catch(Throwable $notifyError) { error_log('[QLTK_IN_APP_REVIEW_NOTIFY] '.$notifyError->getMessage()); }
  qltk_resolve_document_review_notifications($db,$userId,(int)$fileId);
  $_SESSION['document_review_notice']=$decision==='approved'?($roleStage==='project_lead'?'Đã duyệt cấp chủ nhiệm; hồ sơ chuyển Giám đốc Ban.':'Đã duyệt cấp cuối; phiên bản mới trở thành bản chính thức và bản cũ được chuyển vào ARCHIVE.'):'Đã trả lại phiên bản hồ sơ; bản chính thức hiện tại không thay đổi.';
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
  $error=$e->getMessage();
 }
}
$q=$db->query("SELECT f.id,f.document_id,f.revision,f.file_name,f.file_size,f.onedrive_url,f.review_status,f.uploaded_at,d.project_id,d.doc_code,d.title,d.stage,d.discipline,d.submission_group_key,d.submission_source_name,d.submission_page_no,d.submission_page_count,p.code project_code,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by WHERE f.review_status IN ('pending_lead','pending_director') ORDER BY f.uploaded_at");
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
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Duyệt hồ sơ · QLTK</title><style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}main{max-width:1150px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px}label{display:block;font-size:13px;font-weight:bold;margin:10px 0}textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:7px;font:14px Arial}button,.btn{background:var(--blue);color:#fff;border:0;border-radius:7px;padding:10px 14px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.reject{background:#8d3434}.muted{color:var(--muted)}.notice{background:#eef6ff;border:1px solid #d2e4fa;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:11px;border-radius:8px}.meta{display:flex;gap:14px;flex-wrap:wrap;font-size:13px}.actions{display:flex;gap:8px;flex-wrap:wrap}a{color:var(--blue)}</style>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'review', (string)($cfg['app_name'] ?? 'QLTK')); ?><main><h1>Hồ sơ chờ duyệt</h1><p class="muted">Quy trình: Chuyên viên tải lên → Chủ nhiệm dự án → Giám đốc Ban. Chỉ khi Giám đốc duyệt, tệp mới thành bản chính thức; phiên bản chính thức trước đó được chuyển vào ARCHIVE.</p>
<?php if($notice):?><p class="notice"><?=rh($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=rh($error)?></p><?php endif?>
<?php foreach($visible as $p):?><section class="card"><h2><?=rh($p['project_code'].' · '.$p['doc_code'].' · '.$p['title'])?></h2><div class="meta"><span><?=rh($p['stage'])?> / <?=rh($p['discipline'])?></span><span>Phiên bản: <b><?=rh($p['revision'])?></b></span><span>Người tải: <?=rh($p['uploader'])?></span><span><?=rh($p['uploaded_at'])?></span><span><?=rh($p['review_status']==='pending_lead'?'Chờ chủ nhiệm':'Chờ Giám đốc Ban')?></span></div><p><a href="<?=rh($p['onedrive_url'])?>" target="_blank" rel="noopener">Mở PDF đang chờ trên OneDrive: <?=rh($p['file_name'])?></a></p>
<?php if(!empty($p['editable_files'])):?><div style="margin:8px 0;padding:10px;background:#f5f8fc;border-radius:8px"><b>File nguồn editable liên kết với phiên bản <?=rh($p['revision'])?></b><ul><?php foreach($p['editable_files'] as $ef):?><li><a href="<?=rh($ef['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh($ef['original_filename'])?></a> <span class="muted">(<?=number_format((int)$ef['file_size']/1024,0,',','.')?> KB)</span></li><?php endforeach?></ul></div><?php endif?>
<?php if(!empty($p['version_history'])):?><div style="margin:14px 0;padding:12px;background:#f7f9fc;border:1px solid #dce4ee;border-radius:9px"><b>Lịch sử các phiên bản của bản vẽ</b><div style="overflow:auto;margin-top:8px"><table style="width:100%;border-collapse:collapse;font-size:13px"><tr><th style="text-align:left;padding:7px">Phiên bản</th><th style="text-align:left;padding:7px">Trạng thái / thời điểm</th><th style="text-align:left;padding:7px">Tệp / ý kiến duyệt</th></tr><?php foreach($p['version_history'] as $vh):?><tr><td style="padding:7px;border-top:1px solid #dce4ee"><b><?=rh($vh['revision'])?></b></td><td style="padding:7px;border-top:1px solid #dce4ee"><?=rh($vh['review_status'])?><br><span class="muted"><?=rh($vh['uploaded_at'])?></span></td><td style="padding:7px;border-top:1px solid #dce4ee"><?php if(!empty($vh['onedrive_url'])):?><a href="<?=rh($vh['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh($vh['file_name'])?></a><?php else:?><?=rh($vh['file_name'])?><?php endif?><?php if(!empty($vh['review_note'])):?><div style="color:#a12626;margin-top:3px">Ý kiến: <?=nl2br(rh($vh['review_note']))?></div><?php endif?><?php if(!empty($vh['editable_files'])):?><div style="margin-top:5px"><b>Editable:</b> <?php foreach($vh['editable_files'] as $ef):?><div><a href="<?=rh($ef['onedrive_url'])?>" target="_blank" rel="noopener"><?=rh($ef['original_filename'])?></a></div><?php endforeach?></div><?php endif?></td></tr><?php endforeach?></table></div></div><?php endif?>
<?php if($p['review_status']==='pending_director'&&!$isDirector):?><form method="post"><input type="hidden" name="csrf" value="<?=rh(rcsrf())?>"><input type="hidden" name="file_id" value="<?=rh($p['id'])?>"><label>Lý do thu hồi quyết định Chủ nhiệm<textarea name="comments" rows="2" required maxlength="1000"></textarea></label><div class="actions"><button class="reject" name="action" value="withdraw_lead_approval" onclick="return confirm('Thu hồi quyết định Chủ nhiệm và đưa hồ sơ về hàng chờ Chủ nhiệm?')">Thu hồi trình GĐB</button></div></form><?php else:?><form method="post"><input type="hidden" name="csrf" value="<?=rh(rcsrf())?>"><input type="hidden" name="file_id" value="<?=rh($p['id'])?>"><label>Ý kiến duyệt / lý do trả lại<textarea name="comments" rows="2"></textarea></label><div class="actions"><button name="decision" value="approved">Duyệt</button><button class="reject" name="decision" value="rejected">Trả lại</button></div></form><?php endif?></section><?php endforeach?>
<?php if(!$visible):?><section class="card"><p class="muted">Hiện không có hồ sơ chờ duyệt trong phạm vi phân công của tài khoản này.</p></section><?php endif?>
<?php if($isDirector):
$approvedQ=$db->query("SELECT f.id,f.revision,f.file_name,f.onedrive_url,f.uploaded_at,d.doc_code,d.title,d.stage,d.discipline,p.code project_code,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by WHERE f.review_status='approved' AND f.is_current=1 AND NOT EXISTS(SELECT 1 FROM design_release_package_items i JOIN design_release_packages rp ON rp.id=i.package_id WHERE i.document_file_id=f.id AND rp.status='released') ORDER BY f.uploaded_at DESC LIMIT 100");
$approvedCurrent=$approvedQ->fetchAll();
$lockedQ=$db->query("SELECT DISTINCT f.id,f.revision,d.doc_code,d.title,p.code project_code,rp.package_code,rp.title package_title FROM document_files f JOIN design_release_package_items i ON i.document_file_id=f.id JOIN design_release_packages rp ON rp.id=i.package_id AND rp.status='released' JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id WHERE f.review_status='approved' AND f.is_current=1 ORDER BY rp.package_code,d.doc_code");
$lockedApproved=$lockedQ->fetchAll();?>
<section class="card"><h2>Thu hồi phê duyệt cấp cuối</h2><p class="muted">Chỉ các phiên bản đang là bản chính thức và chưa thuộc sản phẩm phát hành được GĐB phê duyệt mới có thể thu hồi. Khi thu hồi, bản chính thức trước đó sẽ được khôi phục nếu có; phiên bản bị thu hồi quay lại hàng chờ GĐB.</p>
<?php if($lockedApproved):?><div class="notice"><b>Các bản vẽ đã khóa theo sản phẩm phát hành</b><p class="muted">Các bản vẽ dưới đây đã nằm trong gói được GĐB phê duyệt. Nút thu hồi bị vô hiệu hóa để bảo đảm sản phẩm đã phát hành không thay đổi. Nếu cần điều chỉnh, hãy tạo gói phát hành mới.</p>
<?php foreach($lockedApproved as $locked):?><div style="border-top:1px solid #dce4ee;padding:9px 0"><b><?=rh($locked['project_code'].' · '.$locked['doc_code'].' · '.$locked['title'])?></b><div class="meta"><span>Phiên bản: <?=rh($locked['revision'])?></span><span>Đã khóa trong gói: <?=rh($locked['package_code'].' · '.$locked['package_title'])?></span></div><button type="button" disabled aria-disabled="true" title="Bản vẽ thuộc gói phát hành đã được GĐB phê duyệt">Đã khóa – không thể thu hồi</button></div><?php endforeach?></div><?php endif?>
<?php foreach($approvedCurrent as $a):?><div style="border-top:1px solid #dce4ee;padding:12px 0"><b><?=rh($a['project_code'].' · '.$a['doc_code'].' · '.$a['title'])?></b><div class="meta"><span><?=rh($a['stage'].' / '.$a['discipline'])?></span><span>Phiên bản: <?=rh($a['revision'])?></span><span>Người nộp: <?=rh($a['uploader'])?></span></div><p><a href="<?=rh($a['onedrive_url'])?>" target="_blank" rel="noopener">Mở bản chính thức: <?=rh($a['file_name'])?></a></p><form method="post"><input type="hidden" name="csrf" value="<?=rh(rcsrf())?>"><input type="hidden" name="file_id" value="<?=rh($a['id'])?>"><label>Lý do thu hồi phê duyệt<textarea name="comments" rows="2" required maxlength="1000"></textarea></label><button class="reject" name="action" value="withdraw_director_approval" onclick="return confirm('Thu hồi bản chính thức này và đưa về hàng chờ GĐB? Bản chính thức trước đó sẽ được khôi phục nếu có.')">Thu hồi phê duyệt</button></form></div><?php endforeach?>
<?php if(!$approvedCurrent&&!$lockedApproved):?><p class="muted">Không có phiên bản chính thức hiện tại để thu hồi.</p><?php elseif(!$approvedCurrent&&$lockedApproved):?><p class="muted">Tất cả bản vẽ chính thức hiện tại đều đã được khóa trong các gói phát hành.</p><?php endif?></section><?php endif?></main></html>
