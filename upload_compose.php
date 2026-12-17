<?php
declare(strict_types=1);
// API responses must remain valid JSON even when PHP emits a Notice/Warning.
// Keep diagnostics in the hosting PHP error log instead of the response body.
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
require_once __DIR__.'/qltk_i18n.php';
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$cfg=require $cfgFile;require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/notifications_lib.php';require_once __DIR__.'/app_nav.php';require_once __DIR__.'/compose_draft_lib.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function uc_t(string $v):string{return qltk_t($v);}
function uch($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function uc_csrf():string{if(empty($_SESSION['upload_compose_csrf']))$_SESSION['upload_compose_csrf']=bin2hex(random_bytes(32));return $_SESSION['upload_compose_csrf'];}
function uc_json(array $data,int $status=200):void{http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function uc_segment(string $value):string{
 $value=trim($value);
 $value=preg_replace('/[\\\\\/:*?"<>|]+/u','_',$value);
 $value=preg_replace('/\s+/u','_',$value);
 $value=preg_replace('/_+/','_',$value);
 return trim((string)$value,'_.- ');
}
function uc_normalize_title(string $value):string{
 $value=trim(preg_replace('/\s+/u',' ',$value));
 return function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
}
function uc_can_project(PDO $db,int $userId,bool $isAdmin,int $projectId,int $disciplineId):bool{
 if($isAdmin)return true;
 $q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='specialist' AND discipline_id=? AND active=1 LIMIT 1");
 $q->execute([$userId,$projectId,$disciplineId]);return (bool)$q->fetchColumn();
}
function uc_record_cloud_source(PDO $db,int $userId,int $draftId,int $pageId,string $token):void{
 $token=trim($token);if($token==='')return;
 if(!preg_match('/^[a-f0-9]{64}$/i',$token))throw new RuntimeException(qltk_t('Mã xác nhận nguồn OneDrive không hợp lệ. Hãy chọn lại tệp.'));
 $selection=$_SESSION['qltk_cloud_selections'][$token]??null;
 if(!is_array($selection)||(int)($selection['user_id']??0)!==$userId||(string)($selection['provider']??'')!=='onedrive')throw new RuntimeException(qltk_t('Phiên xác nhận nguồn OneDrive đã hết hạn. Hãy chọn lại tệp từ OneDrive.'));
 if((int)($selection['created_epoch']??0)<time()-3600)throw new RuntimeException(qltk_t('Mã xác nhận nguồn OneDrive đã hết hạn. Hãy chọn lại tệp.'));
 $pageQ=$db->prepare('SELECT id FROM compose_draft_pages WHERE id=? AND draft_id=? LIMIT 1');$pageQ->execute([$pageId,$draftId]);if(!$pageQ->fetchColumn())throw new RuntimeException(qltk_t('Không tìm thấy trang nháp để gắn nguồn OneDrive.'));
 $modified=null;$rawModified=(string)($selection['modified']??'');if($rawModified!==''){$ts=strtotime($rawModified);if($ts!==false)$modified=date('Y-m-d H:i:s',$ts);}
 $existing=$db->prepare('SELECT source_item_id FROM compose_cloud_source_records WHERE draft_page_id=? LIMIT 1');$existing->execute([$pageId]);$existingId=$existing->fetchColumn();
 if($existingId!==false&&$existingId!==null){if(!hash_equals((string)$existingId,(string)$selection['item_id']))throw new RuntimeException(qltk_t('Trang nháp đã gắn với nguồn cloud khác.'));unset($_SESSION['qltk_cloud_selections'][$token]);return;}
 $ins=$db->prepare('INSERT INTO compose_cloud_source_records(draft_id,draft_page_id,user_id,provider,source_item_id,source_name,source_size,source_modified_at,selected_at,copied_at) VALUES(?,?,?,?,?,?,?,?,?,NOW())');
 $ins->execute([$draftId,$pageId,$userId,'onedrive',(string)$selection['item_id'],(string)$selection['name'],(int)$selection['size'],$modified,(string)$selection['selected_at']]);
 unset($_SESSION['qltk_cloud_selections'][$token]);
}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$roleQ=$db->prepare('SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1');$roleQ->execute([$userId]);$roleKeys=$roleQ->fetchAll(PDO::FETCH_COLUMN);
$isLead=in_array('project_lead',$roleKeys,true);$isSpecialist=in_array('specialist',$roleKeys,true);$canUpload=$isAdmin||$isSpecialist;
if($_SERVER['REQUEST_METHOD']==='GET'&&$canUpload){try{$cleanupOd=qltk_od_read();if(!empty($cleanupOd))ucd_cleanup_expired_drafts($db,$cleanupOd,10);}catch(Throwable $cleanupError){error_log('QLTK draft cleanup on compose page: '.$cleanupError->getMessage());}}
$error='';$notice='';

if($_SERVER['REQUEST_METHOD']==='POST' && in_array((string)($_POST['action']??''),['create_project_contractor','assign_package_contractor','chunk_upload','create_draft_page_upload_session','complete_direct_page_upload','create_draft_source_upload_session','complete_direct_source_upload','create_draft','save_draft_page','save_draft_source','save_draft_editable','save_draft_editable_cloud','remove_draft_editable','list_drafts','load_draft','verify_draft_ready','verify_draft_source','delete_draft','submit_draft_page' ,'reconcile_upload_page'],true)){
 try{
  if(!hash_equals((string)($_SESSION['upload_compose_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  if(!$canUpload)throw new RuntimeException(qltk_t('Tài khoản này không có quyền sử dụng Compose Draft.'));

  if((string)($_POST['action']??'')==='create_project_contractor'){
   $pid=(int)($_POST['project_id']??0);$did=(int)($_POST['discipline_id']??0);
   $code=strtoupper(trim((string)($_POST['contractor_code']??'')));$name=trim((string)($_POST['contractor_name']??''));
   if($pid<1||$did<1||$code===''||$name==='')throw new RuntimeException(qltk_t('Hãy nhập mã viết tắt, tên nhà thầu và chọn bộ môn.'));
   if(strlen($code)>60||(function_exists('mb_strlen')?mb_strlen($name,'UTF-8'):strlen($name))>190)throw new RuntimeException(qltk_t('Mã nhà thầu tối đa 60 ký tự, tên tối đa 190 ký tự.'));
   if(!preg_match('/^[A-Z0-9._-]+$/',$code))throw new RuntimeException(qltk_t('Mã viết tắt chỉ gồm chữ không dấu, số, dấu chấm, gạch ngang hoặc gạch dưới.'));
   if(!uc_can_project($db,$userId,$isAdmin,$pid,$did))throw new RuntimeException(qltk_t('Bạn không được phân công vào Project/bộ môn này.'));
   $dup=$db->prepare('SELECT id,contractor_code,contractor_name FROM project_contractors WHERE project_id=? AND active=1 AND (contractor_code=? OR LOWER(contractor_name)=LOWER(?)) LIMIT 1');
   $dup->execute([$pid,$code,$name]);$existing=$dup->fetch();
   if($existing){
    if(strcasecmp((string)$existing['contractor_code'],$code)!==0||strcasecmp((string)$existing['contractor_name'],$name)!==0)throw new RuntimeException(qltk_t('Đã có nhà thầu trùng mã hoặc tên. Hãy chọn bản ghi có sẵn trong danh sách.'));
    uc_json(['ok'=>true,'contractor'=>['id'=>(int)$existing['id'],'code'=>(string)$existing['contractor_code'],'name'=>(string)$existing['contractor_name'],'existing'=>true]]);
   }
   $ins=$db->prepare('INSERT INTO project_contractors(project_id,contractor_code,contractor_name,created_by) VALUES(?,?,?,?)');
   $ins->execute([$pid,$code,$name,$userId]);
   uc_json(['ok'=>true,'contractor'=>['id'=>(int)$db->lastInsertId(),'code'=>$code,'name'=>$name,'existing'=>false]]);
  }
  if((string)($_POST['action']??'')==='assign_package_contractor'){
   $pid=(int)($_POST['project_id']??0);$did=(int)($_POST['discipline_id']??0);$packageId=(int)($_POST['contract_package_id']??0);$contractorId=(int)($_POST['contractor_id']??0);
   if(!uc_can_project($db,$userId,$isAdmin,$pid,$did))throw new RuntimeException(qltk_t('Bạn không được phân công vào Project/bộ môn này.'));
   $valid=$db->prepare('SELECT id FROM project_contractors WHERE id=? AND project_id=? AND active=1');$valid->execute([$contractorId,$pid]);if(!$valid->fetchColumn())throw new RuntimeException(qltk_t('Nhà thầu không thuộc Project này hoặc đã ngừng sử dụng.'));
   $up=$db->prepare('UPDATE project_contract_packages SET contractor_id=? WHERE id=? AND project_id=? AND active=1 AND (contractor_id IS NULL OR contractor_id=?)');
   $up->execute([$contractorId,$packageId,$pid,$contractorId]);
   $check=$db->prepare('SELECT contractor_id FROM project_contract_packages WHERE id=? AND project_id=? AND active=1');$check->execute([$packageId,$pid]);$assigned=$check->fetchColumn();
   if(!$assigned||(int)$assigned!==$contractorId)throw new RuntimeException(qltk_t('Gói thầu đã được gán cho nhà thầu khác. Hãy kiểm tra danh mục gói thầu.'));
   uc_json(['ok'=>true,'contractor_id'=>$contractorId]);
  }
  if((string)($_POST['action']??'')==='chunk_upload'){
   $draftId=(int)($_POST['draft_id']??0);$draft=ucd_get_owned_draft($db,$draftId,$userId);
   if((string)$draft['status']!=='draft')throw new RuntimeException(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
   $result=ucd_store_upload_chunk($userId,$draftId,$_POST,$_FILES);uc_json(['ok'=>true]+$result);
  }
  if((string)($_POST['action']??'')==='reconcile_upload_page'){
   $bundleKey=trim((string)($_POST['submission_group_key']??''));$pageNo=(int)($_POST['submission_page_no']??0);
   if(!preg_match('/^[a-f0-9-]{36}$/i',$bundleKey)||$pageNo<1||$pageNo>200)throw new RuntimeException(qltk_t('Thiếu mã nhận diện trang để đối soát.'));
   $requestKey=hash('sha256','upload_page|'.$userId.'|'.$bundleKey.'|'.$pageNo);
   $requestLockName='qltk_req_'.substr($requestKey,0,48);
   $lockQ=$db->prepare('SELECT IS_USED_LOCK(?)');$lockQ->execute([$requestLockName]);$activeRequest=$lockQ->fetchColumn();
   $fileQ=$db->prepare('SELECT f.id,f.revision,f.file_name FROM document_files f WHERE f.submission_request_key=? AND f.uploaded_by=? LIMIT 1');
   $fileQ->execute([$requestKey,$userId]);$saved=$fileQ->fetch();
   if($saved)uc_json(['ok'=>true,'state'=>'submitted','document_file_id'=>(int)$saved['id'],'revision'=>(string)$saved['revision'],'file_name'=>(string)$saved['file_name']]);
   if($activeRequest!==false&&$activeRequest!==null)uc_json(['ok'=>true,'state'=>'processing','message'=>qltk_t('Máy chủ vẫn đang xử lý trang này.')]);
   uc_json(['ok'=>true,'state'=>'not_found','message'=>qltk_t('Chưa tìm thấy bản ghi tiếp nhận cho trang này.')]);
  }
  $od=qltk_od_read();if(empty($od['access_token']))throw new RuntimeException(qltk_t('OneDrive chưa kết nối. Hãy kết nối trong mục OneDrive trước.'));
  $action=(string)$_POST['action'];
  if($action==='create_draft_page_upload_session'){
   $draftId=(int)($_POST['draft_id']??0);
   $_POST['direct_prepare_only']='1';
   $prepared=ucd_save_page($db,$userId,$isAdmin,$draftId,$_POST,[],$od);
   if(!empty($prepared['already_submitted']))uc_json(['ok'=>true]+$prepared);
   $draft=ucd_get_owned_draft($db,$draftId,$userId);
   $pageId=(int)$prepared['draft_page_id'];
   $original=basename((string)($_POST['page_original_name']??$_POST['source_name']??'concept.pdf'));
   $safe=preg_replace('/[^A-Za-z0-9._-]+/','_',$original);
   $target='DRAFT_'.$draftId.'_PAGE_'.$pageId.'_'.$safe;
   $session=qltk_od_create_browser_upload_session((string)$draft['onedrive_folder_id'],$target,(int)($_POST['file_size']??0),$od);
   uc_json(['ok'=>true,'draft_page_id'=>$pageId,'upload_url'=>$session['upload_url'],'upload_name'=>$session['name'],'expiration'=>$session['expiration']]);
  }
  if($action==='complete_direct_page_upload'){
   $draftId=(int)($_POST['draft_id']??0);$pageId=(int)($_POST['draft_page_id']??0);$expectedSize=(int)($_POST['file_size']??0);
   $draft=ucd_get_owned_draft($db,$draftId,$userId);
   $item=qltk_od_verify_uploaded_item((string)($_POST['item_id']??''),(string)$draft['onedrive_folder_id'],$expectedSize,$od);
   $result=ucd_finalize_direct_page($db,$userId,$isAdmin,$draftId,$pageId,$item);
   uc_record_cloud_source($db,$userId,$draftId,$pageId,(string)($_POST['cloud_selection_token']??''));
   uc_json(['ok'=>true]+$result);
  }
  if($action==='create_draft_source_upload_session'){
   $draftId=(int)($_POST['draft_id']??0);$draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
   if((string)$draft['status']!=='draft')throw new RuntimeException(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
   $group=trim((string)($_POST['source_group_key']??''));$pageCount=(int)($_POST['page_count']??0);$size=(int)($_POST['file_size']??0);
   if(!preg_match('/^[a-f0-9-]{36}$/i',$group)||$pageCount<1||$pageCount>200)throw new RuntimeException(qltk_t('Thông tin PDF nguồn không hợp lệ.'));
   $sourceName=basename((string)($_POST['source_name']??'source.pdf'));$original=basename((string)($_POST['file_name']??$sourceName));
   $target='DRAFT_'.$draftId.'_SOURCE_'.$group.'_'.preg_replace('/[^A-Za-z0-9._-]+/','_',$original);
   $session=qltk_od_create_browser_upload_session((string)$draft['onedrive_folder_id'],$target,$size,$od);
   uc_json(['ok'=>true,'upload_url'=>$session['upload_url'],'upload_name'=>$session['name'],'expiration'=>$session['expiration']]);
  }
  if($action==='complete_direct_source_upload'){
   $draftId=(int)($_POST['draft_id']??0);$draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
   if((string)$draft['status']!=='draft')throw new RuntimeException(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
   $group=trim((string)($_POST['source_group_key']??''));$pageCount=(int)($_POST['page_count']??0);$expectedSize=(int)($_POST['file_size']??0);
   if(!preg_match('/^[a-f0-9-]{36}$/i',$group)||$pageCount<1||$pageCount>200)throw new RuntimeException(qltk_t('Thông tin PDF nguồn không hợp lệ.'));
   $item=qltk_od_verify_uploaded_item((string)($_POST['item_id']??''),(string)$draft['onedrive_folder_id'],$expectedSize,$od);
   $sourceName=basename((string)($_POST['source_name']??$item['name']));
   $q=$db->prepare('SELECT id,onedrive_item_id FROM compose_draft_sources WHERE draft_id=? AND source_group_key=? LIMIT 1');$q->execute([$draftId,$group]);$existing=$q->fetch();
   if($existing&&!empty($existing['onedrive_item_id'])&&(string)$existing['onedrive_item_id']!==(string)$item['id'])throw new RuntimeException(qltk_t('PDF nguồn của nhóm này đã được lưu bằng một tệp OneDrive khác.'));
   if($existing){
    $db->prepare('UPDATE compose_draft_sources SET source_name=?,page_count=?,file_name=?,file_size=?,file_sha256=?,onedrive_item_id=?,onedrive_url=? WHERE id=?')
      ->execute([$sourceName,$pageCount,(string)$item['name'],$expectedSize,'',(string)$item['id'],(string)$item['webUrl'],(int)$existing['id']]);
   }else{
    $db->prepare('INSERT INTO compose_draft_sources(draft_id,source_group_key,source_name,page_count,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?,?)')
      ->execute([$draftId,$group,$sourceName,$pageCount,(string)$item['name'],$expectedSize,'',(string)$item['id'],(string)$item['webUrl']]);
   }
   $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
   uc_json(['ok'=>true,'saved'=>true,'file_name'=>(string)$item['name'],'file_size'=>$expectedSize,'onedrive_item_id'=>(string)$item['id']]);
  }
  if($action==='create_draft'){
   $result=ucd_create_draft($db,$userId,$isAdmin,$_POST,$od);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='save_draft_page'){
   // A large PDF is already staged locally; allow time for Graph Upload Session forwarding.
   @set_time_limit(840);
   @ignore_user_abort(true);
   $draftId=(int)($_POST['draft_id']??0);
   $result=ucd_save_page($db,$userId,$isAdmin,$draftId,$_POST,$_FILES,$od);
   if(empty($result['already_submitted'])&&!empty($result['page_file_saved']))uc_record_cloud_source($db,$userId,$draftId,(int)($result['draft_page_id']??0),(string)($_POST['cloud_selection_token']??''));
   uc_json(['ok'=>true]+$result);
  }
  if($action==='save_draft_source'){
   $result=ucd_save_source($db,$userId,$isAdmin,(int)($_POST['draft_id']??0),$_POST,$_FILES,$od);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='save_draft_editable'){
   // Let OneDrive verification/upload and the DB confirmation finish even on shared hosting defaults.
   @set_time_limit(240);
   @ignore_user_abort(true);
   $result=ucd_save_editable($db,$userId,$isAdmin,(int)($_POST['draft_id']??0),(int)($_POST['draft_page_id']??0),$_FILES,$od);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='save_draft_editable_cloud'){
   @set_time_limit(240);@ignore_user_abort(true);
   $draftId=(int)($_POST['draft_id']??0);$pageId=(int)($_POST['draft_page_id']??0);
   // Resolve the chosen OneDrive item in this same authenticated request.
   // This removes the separate session-token handoff that can fail on mobile WebViews.
   $itemId=trim((string)($_POST['item_id']??''));$token='';
   if($itemId!==''){
    if(!preg_match('/^[A-Za-z0-9!_.$-]{5,512}$/',$itemId))throw new RuntimeException(qltk_t('Mã tệp OneDrive không hợp lệ.'));
    $meta=qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'?$select=id,name,size,file,parentReference,lastModifiedDateTime',['Authorization: Bearer '.$od['access_token']])['json'];
    if(empty($meta['file']))throw new RuntimeException(qltk_t('Mục đã chọn không phải tệp OneDrive hợp lệ.'));
    $selection=['user_id'=>$userId,'provider'=>'onedrive','item_id'=>(string)($meta['id']??$itemId),'name'=>basename((string)($meta['name']??'')),'size'=>(int)($meta['size']??0),'modified'=>(string)($meta['lastModifiedDateTime']??''),'mime_type'=>(string)($meta['file']['mimeType']??'application/octet-stream')];
   }else{
    $token=trim((string)($_POST['cloud_selection_token']??''));
    if(!preg_match('/^[a-f0-9]{64}$/i',$token))throw new RuntimeException(qltk_t('Thiếu mã xác nhận file nguồn OneDrive. Hãy chọn lại tệp.'));
    $selection=$_SESSION['qltk_cloud_selections'][$token]??null;
    if(!is_array($selection)||(int)($selection['user_id']??0)!==$userId||(string)($selection['provider']??'')!=='onedrive'||(int)($selection['created_epoch']??0)<time()-3600)throw new RuntimeException(qltk_t('Phiên chọn file nguồn OneDrive đã hết hạn. Hãy chọn lại tệp.'));
   }
   $result=ucd_save_cloud_editable($db,$userId,$isAdmin,$draftId,$pageId,$selection,$od);
   if($token!=='')unset($_SESSION['qltk_cloud_selections'][$token]);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='remove_draft_editable'){
   $result=ucd_remove_editable($db,$userId,$isAdmin,(int)($_POST['draft_id']??0),(int)($_POST['draft_page_id']??0),(int)($_POST['editable_id']??0),$od);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='list_drafts'){
   $drafts=ucd_list_drafts($db,$userId,(int)($_POST['project_id']??0));
   uc_json(['ok'=>true,'drafts'=>$drafts]);
  }
  if($action==='verify_draft_ready'){
   $draftId=(int)($_POST['draft_id']??0);$draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
   if((string)$draft['status']!=='draft')throw new RuntimeException(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
   $q=$db->prepare("SELECT p.id,p.source_group_key,(p.page_onedrive_item_id IS NOT NULL AND p.page_onedrive_item_id<>'') AS page_saved,(s.onedrive_item_id IS NOT NULL AND s.onedrive_item_id<>'') AS source_saved FROM compose_draft_pages p LEFT JOIN compose_draft_sources s ON s.draft_id=p.draft_id AND s.source_group_key=p.source_group_key WHERE p.draft_id=? ORDER BY p.id");$q->execute([$draftId]);
   uc_json(['ok'=>true,'pages'=>$q->fetchAll()]);
  }
  if($action==='verify_draft_source'){
   $result=ucd_verify_source($db,$userId,$isAdmin,(int)($_POST['draft_id']??0),$_POST,$_FILES);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='delete_draft'){
   $result=ucd_delete_draft($db,$userId,(int)($_POST['draft_id']??0),$od);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='load_draft'){
   $result=ucd_load_draft($db,$userId,$isAdmin,(int)($_POST['draft_id']??0),$od);
   uc_json(['ok'=>true]+$result);
  }
  if($action==='submit_draft_page'){
   $result=ucd_submit_draft_page($db,$userId,$isAdmin,(int)($_POST['draft_id']??0),(int)($_POST['draft_page_id']??0),$od);
   uc_json($result);
  }
 }catch(Throwable $e){uc_json(['ok'=>false,'message'=>qltk_t($e->getMessage())],400);}
}
if($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['action']??'')==='upload_page'){
 // This route may forward large PDFs and ZIP/CAD packages to Microsoft Graph.
 // Keep the request alive while the server processes the current file.
 @set_time_limit(840);
 @ignore_user_abort(true);
 $requestLockName='';$requestLockAcquired=false;
 try{
  if(!hash_equals((string)($_SESSION['upload_compose_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  if(!$canUpload)throw new RuntimeException(qltk_t('Tài khoản này không có quyền nộp phiên bản hồ sơ.'));
  $projectId=(int)($_POST['project_id']??0);$areaId=(int)($_POST['area_id']??0);$buildingId=(int)($_POST['building_id']??0);
  $stageId=(int)($_POST['stage_id']??0);$disciplineId=(int)($_POST['discipline_id']??0);$consultantId=(int)($_POST['consultant_id']??0);
  $title=trim((string)($_POST['short_title']??''));$description=trim((string)($_POST['description']??''));$changeNote=trim((string)($_POST['change_note']??''));$bundleKey=trim((string)($_POST['submission_group_key']??''));$sourceName=trim((string)($_POST['submission_source_name']??''));$pageNo=(int)($_POST['submission_page_no']??0);$pageCount=(int)($_POST['submission_page_count']??0);
  if($projectId<1||$stageId<1||$disciplineId<1||$consultantId<1)throw new RuntimeException(qltk_t('Hãy chọn Project, giai đoạn, bộ môn và đơn vị TVTK.'));
  if($title==='')throw new RuntimeException(qltk_t('Tên bản vẽ ngắn gọn không được để trống.'));
   if(!preg_match('/^[a-f0-9-]{36}$/i',$bundleKey)||$pageNo<1||$pageCount<1||$pageNo>$pageCount||$pageCount>200)throw new RuntimeException(qltk_t('Thiếu thông tin liên kết bộ PDF gốc. Hãy tải lại trang và chọn PDF lại.'));
  $titleLength=function_exists('mb_strlen')?mb_strlen($title,'UTF-8'):strlen($title);
  if($titleLength>80)throw new RuntimeException(qltk_t('Tên bản vẽ nên ngắn gọn, tối đa 80 ký tự.'));
  if(!uc_can_project($db,$userId,$isAdmin,$projectId,$disciplineId))throw new RuntimeException(qltk_t('Bạn không được phân công vào Project/bộ môn đã chọn.'));
  $q=$db->prepare('SELECT id,code,name FROM projects WHERE id=? AND archived_at IS NULL');$q->execute([$projectId]);$project=$q->fetch();if(!$project)throw new RuntimeException(qltk_t('Project không tồn tại.'));
  $q=$db->prepare("SELECT ps.id,ps.stage_code,ps.stage_name FROM project_stages ps WHERE ps.id=? AND ps.project_id=? AND ps.active=1 AND EXISTS (SELECT 1 FROM project_wbs_mappings wm WHERE wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id)");$q->execute([$stageId,$projectId]);$stage=$q->fetch();if(!$stage)throw new RuntimeException(qltk_t('Giai đoạn chưa được ánh xạ WBS xác nhận hoặc đã ngừng sử dụng. Hãy kiểm tra Cấu trúc dự án.'));
  $q=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');$q->execute([$disciplineId,$projectId]);$discipline=$q->fetch();if(!$discipline)throw new RuntimeException(qltk_t('Bộ môn chưa được xác nhận trong cấu trúc Project.'));
  $scopeQ=$db->prepare('SELECT COUNT(*) FROM project_stage_disciplines WHERE project_id=? AND stage_id=? AND active=1');$scopeQ->execute([$projectId,$stageId]);if((int)$scopeQ->fetchColumn()>0){$allowedQ=$db->prepare('SELECT COUNT(*) FROM project_stage_disciplines WHERE project_id=? AND stage_id=? AND discipline_id=? AND active=1');$allowedQ->execute([$projectId,$stageId,$disciplineId]);if(!(int)$allowedQ->fetchColumn())throw new RuntimeException(qltk_t('Bộ môn này chưa được xác nhận tham gia giai đoạn đã chọn trong cấu trúc WBS.'));}
  $q=$db->prepare('SELECT id,consultant_code,consultant_name FROM project_consultants WHERE id=? AND project_id=? AND active=1');$q->execute([$consultantId,$projectId]);$consultant=$q->fetch();if(!$consultant)throw new RuntimeException(qltk_t('Đơn vị TVTK không thuộc Project hoặc đã ngừng sử dụng.'));
  $consultantScopeQ=$db->prepare('SELECT COUNT(*) FROM project_consultant_assignments WHERE project_id=? AND project_consultant_id=? AND active=1');$consultantScopeQ->execute([$projectId,$consultantId]);if((int)$consultantScopeQ->fetchColumn()>0){$matchQ=$db->prepare('SELECT COUNT(*) FROM project_consultant_assignments WHERE project_id=? AND project_consultant_id=? AND active=1 AND (area_id IS NULL OR area_id=?) AND (building_id IS NULL OR building_id=?) AND (stage_id IS NULL OR stage_id=?) AND (discipline_id IS NULL OR discipline_id=?)');$matchQ->execute([$projectId,$consultantId,$areaId?:null,$buildingId?:null,$stageId,$disciplineId]);if(!(int)$matchQ->fetchColumn())throw new RuntimeException(qltk_t('TVTK này chưa được phân công cho phạm vi đã chọn trong cấu trúc WBS.'));}
  $area=[];$building=[];
  if($areaId){$q=$db->prepare('SELECT id,code,name FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$projectId]);$area=$q->fetch()?:[];if(!$area)throw new RuntimeException(qltk_t('Khu vực không thuộc Project đã chọn.'));}
  if($buildingId){$q=$db->prepare('SELECT id,code,name,area_id FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$projectId]);$building=$q->fetch()?:[];if(!$building)throw new RuntimeException(qltk_t('Công trình không thuộc Project đã chọn.'));if($areaId && (int)$building['area_id']!==$areaId)throw new RuntimeException(qltk_t('Công trình không nằm trong khu vực đã chọn.'));if(!$areaId && !empty($building['area_id']))throw new RuntimeException(qltk_t('Hãy chọn khu vực cha của công trình.'));}
  if(empty($_FILES['page_file'])||(int)($_FILES['page_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException(qltk_t('Không nhận được tệp PDF trang bản vẽ. Có thể giới hạn upload của hosting đã bị vượt.'));
  $tmp=(string)$_FILES['page_file']['tmp_name'];$size=(int)$_FILES['page_file']['size'];$originalName=basename((string)$_FILES['page_file']['name']);
  if($size<1)throw new RuntimeException(qltk_t('Tệp PDF rỗng.'));
  if($size>50*1024*1024)throw new RuntimeException(qltk_t('Mỗi trang PDF hiện giới hạn 50 MB.'));
  $fh=@fopen($tmp,'rb');$signature=$fh?fread($fh,5):'';if($fh)fclose($fh);if($signature!=='%PDF-')throw new RuntimeException(qltk_t('Tệp gửi lên không phải PDF hợp lệ.'));
  $pageSha=hash_file('sha256',$tmp)?:'';
  if($pageSha==='')throw new RuntimeException(qltk_t('Không thể tạo mã kiểm tra nội dung PDF. Hãy thử lại.'));
  // The same PDF page keeps this key across browser/network retries. A new PDF selection gets a new bundle UUID.
  $titleKey=uc_normalize_title($title);
  $identity=hash('sha256',implode('|',[$projectId,$areaId,$buildingId,$stageId,$disciplineId,$consultantId,$titleKey]));
  $requestKey=hash('sha256','upload_page|'.$userId.'|'.$bundleKey.'|'.$pageNo);
  $requestLockName='qltk_req_'.substr($requestKey,0,48);
  $requestLockQ=$db->prepare('SELECT GET_LOCK(?,10)');$requestLockQ->execute([$requestLockName]);
  if((int)$requestLockQ->fetchColumn()!==1)throw new RuntimeException(qltk_t('Trang bản vẽ này đang được tiếp nhận. Hãy đợi kết quả trước khi thử lại.'));
  $requestLockAcquired=true;
  $existingRequestQ=$db->prepare('SELECT f.id,f.revision,f.file_name,f.file_sha256,d.project_id,d.document_identity_key FROM document_files f JOIN documents d ON d.id=f.document_id WHERE f.submission_request_key=? LIMIT 1');
  $existingRequestQ->execute([$requestKey]);$existingRequest=$existingRequestQ->fetch();
  if($existingRequest){
   if((int)$existingRequest['project_id']!==$projectId||(string)$existingRequest['document_identity_key']!==$identity||!hash_equals((string)$existingRequest['file_sha256'],$pageSha))throw new RuntimeException(qltk_t('Mã gửi của trang này đã được dùng cho nội dung hoặc phạm vi khác. Hãy tải lại trang và tạo lượt tiếp nhận mới nếu đây là lần nộp mới.'));
   $countQ=$db->prepare('SELECT COUNT(*) FROM document_file_editables WHERE document_file_id=?');$countQ->execute([(int)$existingRequest['id']]);
   $releaseRequest=$db->prepare('SELECT RELEASE_LOCK(?)');$releaseRequest->execute([$requestLockName]);$requestLockAcquired=false;
   uc_json(['ok'=>true,'document_file_id'=>(int)$existingRequest['id'],'revision'=>(string)$existingRequest['revision'],'file_name'=>(string)$existingRequest['file_name'],'editable_count'=>(int)$countQ->fetchColumn(),'already_submitted'=>true,'message'=>qltk_t('Trang này đã được tiếp nhận trước đó; QLTK trả lại kết quả cũ và không tạo phiên bản mới.')]);
  }
  $od=qltk_od_read();if(empty($od['access_token']))throw new RuntimeException(qltk_t('OneDrive chưa kết nối. Hãy kết nối trong mục OneDrive trước.'));
  $lockName='qltk_doc_'.substr($identity,0,48);
  $lockQ=$db->prepare('SELECT GET_LOCK(?,10)');$lockQ->execute([$lockName]);if((int)$lockQ->fetchColumn()!==1)throw new RuntimeException(qltk_t('Đang có người khác nộp cùng bản vẽ. Vui lòng thử lại sau ít phút.'));
  $db->beginTransaction();
  try{
   $q=$db->prepare('SELECT * FROM documents WHERE project_id=? AND document_identity_key=? FOR UPDATE');$q->execute([$projectId,$identity]);$doc=$q->fetch();
   if(!$doc){
    $baseParts=[uc_segment((string)$project['code']),uc_segment((string)($area['code']??'')),uc_segment((string)($building['code']??'')),uc_segment((string)$discipline['code']),uc_segment((string)$stage['stage_code']),uc_segment((string)$consultant['consultant_code']),uc_segment($title)];
    $baseParts=array_values(array_filter($baseParts,static function($v){return $v!=='';}));$baseName=implode('_',$baseParts);
    $docCode=substr($baseName,0,100);
    $ins=$db->prepare("INSERT INTO documents(project_id,doc_code,title,stage,discipline,consultant,current_revision,current_status,project_area_id,project_building_id,project_stage_id,discipline_id,project_consultant_id,document_identity_key,submission_group_key,submission_source_name,submission_page_no,submission_page_count,short_title,description,last_sequence_no) VALUES(?,?,?,?,?,?, '', 'Chưa nộp',?,?,?,?,?,?,?,?,?,?,?,?,0)");
    $ins->execute([$projectId,$docCode,$title,(string)$stage['stage_name'],(string)$discipline['name'],(string)$consultant['consultant_name'],$areaId?:null,$buildingId?:null,$stageId,$disciplineId,$consultantId,$identity,$bundleKey,$sourceName,$pageNo,$pageCount,$title,$description]);
    $documentId=(int)$db->lastInsertId();$lastSequence=0;
   }else{
    $documentId=(int)$doc['id'];
    $maxSeqQ=$db->prepare('SELECT COALESCE(MAX(sequence_no),0) FROM document_files WHERE document_id=?');$maxSeqQ->execute([$documentId]);
    $lastSequence=(int)$maxSeqQ->fetchColumn();
    // The document may already exist because an earlier page in this PDF
    // created it, or a previous upload reached the database before the client
    // timed out. Always reuse its stable code; never leave $docCode undefined.
    $docCode=trim((string)($doc['doc_code']??''));
    if($docCode===''){
     $baseParts=[uc_segment((string)$project['code']),uc_segment((string)($area['code']??'')),uc_segment((string)($building['code']??'')),uc_segment((string)$discipline['code']),uc_segment((string)$stage['stage_code']),uc_segment((string)$consultant['consultant_code']),uc_segment($title)];
     $baseParts=array_values(array_filter($baseParts,static function($v){return $v!=='';}));
     $docCode=substr(implode('_',$baseParts),0,100);
    }
   }
   $sequence=$lastSequence+1;$revision='v'.$sequence;
   $baseParts=[uc_segment((string)$project['code']),uc_segment((string)($area['code']??'')),uc_segment((string)($building['code']??'')),uc_segment((string)$discipline['code']),uc_segment((string)$stage['stage_code']),uc_segment((string)$consultant['consultant_code']),uc_segment($title)];
   $baseParts=array_values(array_filter($baseParts,static function($v){return $v!=='';}));$baseName=implode('_',$baseParts);
   $fileName=$baseName.'_'.$revision.'.pdf';
   $projectStagesQ=$db->prepare("SELECT DISTINCT ps.stage_code,ps.stage_name,ps.sort_order,ps.id FROM project_stages ps INNER JOIN project_wbs_mappings wm ON wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id WHERE ps.project_id=? AND ps.active=1 AND TRIM(ps.stage_code)<>'' AND TRIM(ps.stage_name)<>'' ORDER BY ps.sort_order,ps.id");$projectStagesQ->execute([$projectId]);$projectStages=$projectStagesQ->fetchAll();
   $folder=qltk_od_create_document_folder(['code'=>$project['code'],'name'=>$project['name']],(string)$stage['stage_name'],['code'=>$discipline['code'],'name'=>$discipline['name']],$docCode,$title,$od,$projectStages,$area,$building);
   $byTvtkFolder=(string)($folder['by_tvtk_folder_id']??'');$pendingFolder=(string)($folder['pending_folder_id']??'');$officialFolder=(string)($folder['official_folder_id']??'');$archiveFolder=(string)($folder['archive_folder_id']??'');
   if($byTvtkFolder===''||$pendingFolder===''||$officialFolder===''||$archiveFolder==='')throw new RuntimeException(qltk_t('Không tạo đủ thư mục BY TVTK, PENDING_REVIEW, CURRENT và ARCHIVE trên OneDrive.'));
   $sourceCheck=$db->prepare('SELECT id FROM document_submission_sources WHERE submission_group_key=? LIMIT 1');$sourceCheck->execute([$bundleKey]);
   if(!$sourceCheck->fetchColumn()){
    if(empty($_FILES['source_pdf'])||(int)($_FILES['source_pdf']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException(qltk_t('Chưa nhận được PDF nguồn của TVTK để lưu vào BY TVTK. Hãy thêm lại PDF nguồn và gửi lại trang.'));
    $sourceTmp=(string)$_FILES['source_pdf']['tmp_name'];$sourceSize=(int)$_FILES['source_pdf']['size'];$sourceOriginal=basename((string)$_FILES['source_pdf']['name']);
    if($sourceSize<1||$sourceSize>150*1024*1024)throw new RuntimeException(qltk_t('PDF nguồn rỗng hoặc vượt giới hạn 150 MB.'));
    $sf=@fopen($sourceTmp,'rb');$ss=$sf?fread($sf,5):'';if($sf)fclose($sf);if($ss!=='%PDF-')throw new RuntimeException(qltk_t('Tệp PDF nguồn không hợp lệ.'));
    $sourceStoredName='TVTK_'.$bundleKey.'_'.preg_replace('/[^A-Za-z0-9._-]+/','_',$sourceOriginal);
    $sourceUploaded=qltk_od_upload_to_folder($sourceTmp,$sourceStoredName,$byTvtkFolder,$od);
    $si=$db->prepare('INSERT INTO document_submission_sources(submission_group_key,project_id,source_name,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url,onedrive_folder_id,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $si->execute([$bundleKey,$projectId,$sourceOriginal,(string)($sourceUploaded['name']??$sourceStoredName),(int)($sourceUploaded['size']??$sourceSize),hash_file('sha256',$sourceTmp)?:'',(string)($sourceUploaded['id']??''),(string)($sourceUploaded['webUrl']??''),$byTvtkFolder,$userId]);
   }
   $uploaded=qltk_od_upload_to_folder($tmp,$fileName,$pendingFolder,$od);
   $sha=hash_file('sha256',$tmp)?:'';
   $mime='application/pdf';
   $ins=$db->prepare("INSERT INTO document_files(document_id,revision,sequence_no,file_name,original_filename,short_title,description,change_note,file_size,mime_type,file_sha256,submission_request_key,onedrive_item_id,onedrive_url,uploaded_by,review_status,is_current,pending_folder_id,official_folder_id,archive_folder_id,submitted_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending_lead',0,?,?,?,NOW())");
   $ins->execute([$documentId,$revision,$sequence,$uploaded['name']??$fileName,$originalName,$title,$description,$changeNote,(int)($uploaded['size']??$size),$mime,$sha,$requestKey,(string)($uploaded['id']??''),(string)($uploaded['webUrl']??''),$userId,$pendingFolder,$officialFolder,$archiveFolder]);
   $fileId=(int)$db->lastInsertId();
   $editableCount=0;
   if(isset($_FILES['editable_files']) && is_array($_FILES['editable_files']['name']??null)){
    $allowedEditable=['dwg','dxf','rvt','rfa','ifc','pln','pla','skp','3dm','3ds','step','stp','iges','igs','xlsx','xls','docx','doc','pptx','ppt','zip','7z','rar','csv','txt','xml'];
    $editableNames=$_FILES['editable_files']['name'];
    if(count($editableNames)>10)throw new RuntimeException(qltk_t('Mỗi bản vẽ chỉ được đính kèm tối đa 10 file editable.'));
    foreach($editableNames as $ei=>$editableOriginal){
     $editableError=(int)($_FILES['editable_files']['error'][$ei]??UPLOAD_ERR_NO_FILE);
     if($editableError===UPLOAD_ERR_NO_FILE)continue;
     if($editableError!==UPLOAD_ERR_OK)throw new RuntimeException(qltk_t('Không nhận được file editable thứ ').($ei+1).qltk_t('. Kiểm tra giới hạn upload của hosting.'));
     $editableTmp=(string)($_FILES['editable_files']['tmp_name'][$ei]??'');
     $editableSize=(int)($_FILES['editable_files']['size'][$ei]??0);
     $editableOriginal=basename((string)$editableOriginal);
     $editableExt=strtolower(pathinfo($editableOriginal,PATHINFO_EXTENSION));
     if(!in_array($editableExt,$allowedEditable,true))throw new RuntimeException(qltk_t('Định dạng file editable không được hỗ trợ: ').$editableOriginal);
     if($editableSize<1||$editableSize>500*1024*1024)throw new RuntimeException(qltk_t('File editable rỗng hoặc vượt giới hạn 500 MB: ').$editableOriginal);
     if(!is_uploaded_file($editableTmp))throw new RuntimeException(qltk_t('File editable không hợp lệ: ').$editableOriginal);
     $editableSafe=preg_replace('/[^A-Za-z0-9._-]+/','_', $editableOriginal);
     $editableStored='SRC_'.$docCode.'_'.$revision.'_'.substr(hash('sha256',$editableOriginal.'|'.$editableSize.'|'.$editableCount),0,8).'_'.$editableSafe;
     $editableUploaded=qltk_od_upload_to_folder($editableTmp,$editableStored,$byTvtkFolder,$od);
     $editableMime=function_exists('mime_content_type')?(mime_content_type($editableTmp)?:'application/octet-stream'):'application/octet-stream';
     $editableInsert=$db->prepare('INSERT INTO document_file_editables(document_file_id,file_name,original_filename,file_extension,file_size,mime_type,file_sha256,onedrive_item_id,onedrive_url,by_tvtk_folder_id,official_folder_id,archive_folder_id,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
     $editableInsert->execute([$fileId,(string)($editableUploaded['name']??$editableStored),$editableOriginal,$editableExt,(int)($editableUploaded['size']??$editableSize),$editableMime,hash_file('sha256',$editableTmp)?:'',(string)($editableUploaded['id']??''),(string)($editableUploaded['webUrl']??''),$byTvtkFolder,$officialFolder,$archiveFolder,$userId]);
     $editableCount++;
    }
   }
   $db->prepare('UPDATE documents SET last_sequence_no=?,short_title=?,description=? WHERE id=?')->execute([$sequence,$title,$description,$documentId]);
   $eventDetails=(!empty($_POST['is_whole_pdf'])?'Toàn bộ PDF nhiều trang được giữ nguyên như một hồ sơ':'PDF trang được tiếp nhận riêng').'; tên file và phiên bản do QLTK tự sinh: '.$fileName.'. File editable đính kèm: '.$editableCount;
   $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'uploaded','', 'pending_lead', ?, ?)")->execute([$fileId,$userId,$eventDetails]);
   $db->commit();
   $notify=$db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1 AND user_id<>?");
   $notify->execute([$projectId,$userId]);$leadIds=array_map('intval',$notify->fetchAll(PDO::FETCH_COLUMN));
   if($leadIds){try{qltk_notify_project_event($db,$projectId,'action_required',$leadIds,'Có bản vẽ mới chờ Chủ nhiệm duyệt',"Dự án: ".$project['code']." · ".$project['name']."\nBản vẽ: ".$title."\nBộ môn: ".$discipline['name']."\nGiai đoạn: ".$stage['stage_name']."\nPhiên bản: ".$revision."\nTệp: ".$fileName,'document_review.php');}catch(Throwable $notifyError){error_log('QLTK upload notification: '.$notifyError->getMessage());}}
   $release=$db->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);
   $releaseRequest=$db->prepare('SELECT RELEASE_LOCK(?)');$releaseRequest->execute([$requestLockName]);$requestLockAcquired=false;
   uc_json(['ok'=>true,'document_file_id'=>$fileId,'revision'=>$revision,'file_name'=>$fileName,'editable_count'=>$editableCount,'message'=>qltk_t('Đã gửi phiên bản vào hàng chờ Chủ nhiệm duyệt').': '.$revision.($editableCount?' · '.qltk_t('kèm file editable').': '.$editableCount:'').'.']);
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$release=$db->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);throw $e;}
 }catch(Throwable $e){if($requestLockAcquired&&$requestLockName!==''){try{$releaseRequest=$db->prepare('SELECT RELEASE_LOCK(?)');$releaseRequest->execute([$requestLockName]);}catch(Throwable $lockError){error_log('QLTK upload request lock release: '.$lockError->getMessage());}}uc_json(['ok'=>false,'message'=>$e->getMessage()],400);}
}
if($_SERVER['REQUEST_METHOD']==='POST' && (string)($_POST['action']??'')==='withdraw_compose_submission'){
 try{
  if(!hash_equals((string)($_SESSION['upload_compose_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  if(!$canUpload)throw new RuntimeException(qltk_t('Tài khoản này không có quyền thu hồi bản trình.'));
  $draftId=(int)($_POST['draft_id']??0);$reason=trim((string)($_POST['withdraw_reason']??''));
  if($draftId<1||$reason==='')throw new RuntimeException(qltk_t('Hãy nhập lý do thu hồi bản trình.'));
  $reasonLength=function_exists('mb_strlen')?mb_strlen($reason,'UTF-8'):strlen($reason);
  if($reasonLength>1000)throw new RuntimeException(qltk_t('Lý do thu hồi tối đa 1.000 ký tự.'));
  $draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
  $db->beginTransaction();
  $lockDraft=$db->prepare('SELECT status,project_id FROM compose_drafts WHERE id=? AND user_id=? FOR UPDATE');
  $lockDraft->execute([$draftId,$userId]);$lockedDraft=$lockDraft->fetch();
  if(!$lockedDraft||(string)$lockedDraft['status']!=='submitted')throw new RuntimeException(qltk_t('Chỉ bản trình đã gửi đầy đủ và còn chờ Chủ nhiệm mới được thu hồi.'));
  $remaining=$db->prepare("SELECT COUNT(*) FROM compose_draft_pages WHERE draft_id=? AND status<>'submitted'");$remaining->execute([$draftId]);
  if((int)$remaining->fetchColumn()>0)throw new RuntimeException(qltk_t('Bản trình chưa gửi đủ các trang; hãy hoàn tất hoặc kiểm tra trạng thái trước khi thu hồi.'));
  $filesQ=$db->prepare("SELECT p.id AS page_id,p.document_file_id,f.id AS file_id,f.document_id,f.revision,f.file_name,f.review_status,f.uploaded_by,d.title,d.doc_code FROM compose_draft_pages p JOIN document_files f ON f.id=p.document_file_id JOIN documents d ON d.id=f.document_id WHERE p.draft_id=? AND p.status='submitted' FOR UPDATE");
  $filesQ->execute([$draftId]);$submittedFiles=$filesQ->fetchAll();
  if(!$submittedFiles)throw new RuntimeException(qltk_t('Không tìm thấy các hồ sơ thuộc bản trình này.'));
  foreach($submittedFiles as $sf){if((int)$sf['uploaded_by']!==$userId)throw new RuntimeException(qltk_t('Bản trình có hồ sơ không do tài khoản hiện tại gửi; không thể thu hồi toàn bộ.'));if((string)$sf['review_status']!=='pending_lead')throw new RuntimeException(qltk_t('Ít nhất một hồ sơ đã được Chủ nhiệm xử lý hoặc chuyển cấp. Không thể thu hồi một phần bản trình.'));}
  $updateFile=$db->prepare("UPDATE document_files SET review_status='withdrawn_specialist',review_note=? WHERE id=? AND review_status='pending_lead'");
  $event=$db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'withdrawn_by_specialist','pending_lead','withdrawn_specialist',?,?)");$summary=[];
  foreach($submittedFiles as $sf){$detail='Chuyên viên thu hồi toàn bộ bản trình Compose Draft #'.$draftId.'. Lý do: '.$reason;$updateFile->execute([$detail,(int)$sf['file_id']]);if($updateFile->rowCount()!==1)throw new RuntimeException(qltk_t('Trạng thái hồ sơ vừa thay đổi; không thể hoàn tất thu hồi an toàn.'));$event->execute([(int)$sf['file_id'],$userId,$detail]);$summary[]=(string)$sf['doc_code'].' · '.(string)$sf['title'].' · '.(string)$sf['revision'];}
  $db->prepare("UPDATE compose_drafts SET status='withdrawn',updated_at=NOW() WHERE id=? AND user_id=? AND status='submitted'")->execute([$draftId,$userId]);
  $db->commit();
  $leadQ=$db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1 AND user_id<>?");$leadQ->execute([(int)$lockedDraft['project_id'],$userId]);$leadIds=array_map('intval',$leadQ->fetchAll(PDO::FETCH_COLUMN));
  if($leadIds){$mailBody='Bản trình Compose Draft #'.$draftId.' đã được Chuyên viên thu hồi. Số hồ sơ: '.count($submittedFiles)."\nLý do: ".$reason."\n\nDanh sách hồ sơ:\n- ".implode("\n- ",$summary);try{qltk_notify_project_event($db,(int)$lockedDraft['project_id'],'action_required',$leadIds,'Chuyên viên đã thu hồi bản trình PDF',$mailBody,'upload_compose.php?project_id='.(int)$lockedDraft['project_id']);}catch(Throwable $notifyError){error_log('QLTK compose withdrawal notification: '.$notifyError->getMessage());}}
  header('Location: upload_compose.php?project_id='.(int)$lockedDraft['project_id'].'&submission_withdrawn=1');exit;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=qltk_t($e->getMessage());}
}
if(isset($_GET['submission_withdrawn']))$notice=qltk_t('Đã thu hồi toàn bộ bản trình. Các tệp và lịch sử vẫn được giữ nguyên; bạn có thể tạo bản nháp mới để chỉnh sửa và trình lại.');
if($isAdmin){$projects=$db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();}
else{$q=$db->prepare("SELECT DISTINCT p.id,p.code,p.name FROM projects p JOIN project_user_roles r ON r.project_id=p.id WHERE r.user_id=? AND r.active=1 AND r.role_key IN ('specialist','project_lead') AND p.archived_at IS NULL ORDER BY p.name");$q->execute([$userId]);$projects=$q->fetchAll();}
$updateDocumentId=(int)($_GET['update_document_id']??0);$updateDocument=null;$updateDocuments=[];
$requestedUpdateIds=$_GET['update_document_ids']??[];if(!is_array($requestedUpdateIds))$requestedUpdateIds=preg_split('/[,;]+/',(string)$requestedUpdateIds);
$requestedUpdateIds=array_values(array_unique(array_filter(array_map('intval',$requestedUpdateIds),static function($v){return $v>0;})));
if($updateDocumentId>0&&!$requestedUpdateIds)$requestedUpdateIds=[$updateDocumentId];
$projectId=(int)($_GET['project_id']??($projects[0]['id']??0));
if($requestedUpdateIds){
 $marks=implode(',',array_fill(0,count($requestedUpdateIds),'?'));
 $uq=$db->prepare("SELECT d.*,f.revision current_file_revision FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') WHERE d.id IN ($marks) AND d.project_id=? AND f.id=(SELECT MAX(f2.id) FROM document_files f2 WHERE f2.document_id=d.id AND f2.is_current=1 AND f2.review_status IN ('approved','legacy_approved')) ORDER BY FIELD(d.id,".implode(',',array_map('intval',$requestedUpdateIds)).")");
 $uq->execute(array_merge($requestedUpdateIds,[$projectId]));$updateDocuments=$uq->fetchAll();
 $valid=count($updateDocuments)===count($requestedUpdateIds);
 if($valid){$first=$updateDocuments[0];foreach($updateDocuments as $ud){if(!uc_can_project($db,$userId,$isAdmin,(int)$ud['project_id'],(int)$ud['discipline_id'])){$valid=false;break;}foreach(['project_area_id','project_building_id','project_stage_id','discipline_id','project_consultant_id','project_contract_package_id','project_contractor_id'] as $k){if((int)($ud[$k]??0)!==(int)($first[$k]??0)){$valid=false;break 2;}}}}
 if(!$valid){$updateDocuments=[];$updateDocumentId=0;$requestedUpdateIds=[];$error=qltk_t('Các bản vẽ phải còn CURRENT, thuộc cùng Project và cùng phạm vi khu vực/công trình/giai đoạn/bộ môn/TVTK (hoặc gói thầu/nhà thầu), đồng thời bạn phải được phân công bộ môn.');}
 else{$updateDocument=$updateDocuments[0];$updateDocumentId=(int)$updateDocument['id'];$projectId=(int)$updateDocument['project_id'];}
}
if($projectId && !array_filter($projects,static function($p)use($projectId){return (int)$p['id']===$projectId;})){$projectId=0;$updateDocument=null;$updateDocuments=[];$updateDocumentId=0;}
$areas=$buildings=$stages=$disciplines=$consultants=$contractPackages=$contractors=[];
if($projectId){
 $q=$db->prepare('SELECT id,code,name FROM project_areas WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$areas=$q->fetchAll();
 $q=$db->prepare('SELECT id,area_id,code,name FROM project_buildings WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$buildings=$q->fetchAll();
 $q=$db->prepare("SELECT DISTINCT ps.id,ps.stage_code,ps.stage_name,ps.sort_order FROM project_stages ps INNER JOIN project_wbs_mappings wm ON wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id WHERE ps.project_id=? AND ps.active=1 AND TRIM(ps.stage_code)<>'' AND TRIM(ps.stage_name)<>'' ORDER BY ps.sort_order,ps.id");$q->execute([$projectId]);$stages=$q->fetchAll();
 if($isAdmin){$q=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE pd.project_id=? AND d.active=1 ORDER BY d.sort_order,d.name');$q->execute([$projectId]);}
 else{$q=$db->prepare("SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE pd.project_id=? AND d.active=1 AND EXISTS (SELECT 1 FROM project_user_roles r WHERE r.discipline_id=d.id AND r.project_id=pd.project_id AND r.user_id=? AND r.role_key='specialist' AND r.active=1) ORDER BY d.sort_order,d.name");$q->execute([$projectId,$userId]);}
 $disciplines=$q->fetchAll();
 $q=$db->prepare('SELECT id,consultant_code,consultant_name FROM project_consultants WHERE project_id=? AND active=1 ORDER BY consultant_name');$q->execute([$projectId]);$consultants=$q->fetchAll();
 $q=$db->prepare('SELECT cp.id,cp.package_code,cp.package_name,cp.contractor_id,pc.contractor_code,pc.contractor_name FROM project_contract_packages cp LEFT JOIN project_contractors pc ON pc.id=cp.contractor_id AND pc.active=1 WHERE cp.project_id=? AND cp.active=1 ORDER BY cp.package_code,cp.package_name');$q->execute([$projectId]);$contractPackages=$q->fetchAll();
 $q=$db->prepare('SELECT id,contractor_code,contractor_name FROM project_contractors WHERE project_id=? AND active=1 ORDER BY contractor_name');$q->execute([$projectId]);$contractors=$q->fetchAll();

 $stageDisciplineOptions=[];$q=$db->prepare('SELECT stage_id,discipline_id FROM project_stage_disciplines WHERE project_id=? AND active=1');$q->execute([$projectId]);foreach($q->fetchAll() as $x)$stageDisciplineOptions[(int)$x['stage_id']][]=(int)$x['discipline_id'];
 $consultantScopeOptions=[];$q=$db->prepare('SELECT project_consultant_id,area_id,building_id,stage_id,discipline_id FROM project_consultant_assignments WHERE project_id=? AND active=1');$q->execute([$projectId]);foreach($q->fetchAll() as $x)$consultantScopeOptions[(int)$x['project_consultant_id']][]=['area_id'=>(int)($x['area_id']??0),'building_id'=>(int)($x['building_id']??0),'stage_id'=>(int)($x['stage_id']??0),'discipline_id'=>(int)($x['discipline_id']??0)];
}
$withdrawableDrafts=[];
if($canUpload){
 $withdrawSql="SELECT d.id,d.updated_at,p.code AS project_code,p.name AS project_name,di.name AS discipline_name,COALESCE(ps.stage_name,'Shop Drawing') AS stage_name,COALESCE(pc.consultant_name,ct.contractor_name) AS consultant_name,cp.package_code,cp.package_name,COUNT(f.id) AS page_count FROM compose_drafts d JOIN projects p ON p.id=d.project_id JOIN disciplines di ON di.id=d.discipline_id LEFT JOIN project_stages ps ON ps.id=d.stage_id LEFT JOIN project_consultants pc ON pc.id=d.consultant_id LEFT JOIN project_contractors ct ON ct.id=d.contractor_id LEFT JOIN project_contract_packages cp ON cp.id=d.contract_package_id JOIN compose_draft_pages dp ON dp.draft_id=d.id AND dp.status='submitted' JOIN document_files f ON f.id=dp.document_file_id AND f.uploaded_by=d.user_id AND f.review_status='pending_lead' WHERE d.user_id=? AND d.status='submitted'";
 $withdrawArgs=[$userId];
 if($projectId>0){$withdrawSql.=' AND d.project_id=?';$withdrawArgs[]=$projectId;}
 $withdrawSql.=" GROUP BY d.id,d.updated_at,p.code,p.name,di.name,ps.stage_name,pc.consultant_name,ct.contractor_name,cp.package_code,cp.package_name HAVING COUNT(f.id)=(SELECT COUNT(*) FROM compose_draft_pages allp WHERE allp.draft_id=d.id) ORDER BY d.updated_at DESC";
 $withdrawQ=$db->prepare($withdrawSql);$withdrawQ->execute($withdrawArgs);$withdrawableDrafts=$withdrawQ->fetchAll();
}
?><!doctype html><html lang="<?=uch(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=uch(qltk_t('Tiếp nhận bản vẽ · QLTK'))?></title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}[hidden]{display:none!important}main{max-width:1180px;margin:22px auto;padding:0 15px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:17px;margin-bottom:14px}.muted{color:var(--muted);font-size:13px}.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}label{display:block;font-size:13px;font-weight:700;margin:8px 0}input,select,textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:8px;margin-top:5px;font:14px Arial;color:var(--ink);background:#fff}button,.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:8px;padding:10px 14px;font-weight:700;cursor:pointer;text-decoration:none}button:disabled{opacity:.5;cursor:not-allowed}.secondary{background:#edf3fa;color:var(--blue)}.notice{padding:11px;background:#edf6ff;border-radius:8px;margin-bottom:12px}.error{padding:11px;background:#fff0f0;color:#8e2525;border-radius:8px}.draft-panel{border:1px solid #cbd8e7;background:#f7f9fc;border-radius:10px;padding:12px;margin:14px 0}.draft-list{display:grid;gap:7px;margin-top:10px}.draft-item{display:flex;justify-content:space-between;align-items:center;gap:10px;background:#fff;border:1px solid var(--line);border-radius:8px;padding:9px}.draft-item small{display:block;color:var(--muted);font-size:12px}.cloud-picker-scroll{max-height:320px;overflow-y:auto;overscroll-behavior:contain;border:1px solid var(--line);border-radius:8px;padding:6px;background:#fff}.cloud-folder-link{border:0;background:transparent;color:var(--blue);padding:4px 0;text-align:left;font:inherit;font-weight:700;cursor:pointer}.cloud-folder-link:hover{text-decoration:underline}.draft-panel h3{margin:0 0 6px;font-size:16px}.draft-recovery{margin-top:10px;padding:10px;border:1px dashed var(--line);border-radius:8px}.draft-recovery:empty{display:none}.draft-recovery>b{display:block;margin-bottom:6px}.draft-recover-block{display:inline-block;vertical-align:top;max-width:360px;margin:6px 10px 6px 0;padding:8px;background:#f7f9fc;border-radius:7px}.page-row{display:grid;grid-template-columns:130px minmax(0,1fr);gap:14px;border:1px solid var(--line);border-radius:10px;padding:12px;margin:10px 0}.page-row:nth-child(odd){background:#f1f3f6}.page-row:nth-child(even){background:#fff}.page-row .row-actions{display:flex;align-items:center;gap:8px;margin-top:8px}.page-row .retry-one{padding:7px 11px;font-size:12px;background:#8b3d25}.thumb{width:120px;min-height:155px;background:#f2f5f9;border-radius:6px;display:flex;align-items:center;justify-content:center;overflow:hidden}.thumb canvas{max-width:120px;height:auto}.thumb img{max-width:120px;max-height:155px;height:auto;object-fit:contain}.page-fields{display:grid;grid-template-columns:1fr 1fr;gap:8px}.page-fields .wide{grid-column:1/-1;position:relative}.page-fields textarea.pchange{display:block;position:relative;z-index:2;width:100%;min-height:88px;touch-action:manipulation;pointer-events:auto}.page-state{font-size:12px;color:var(--muted);margin-top:6px}.success{color:#187247;font-weight:700}.fail{color:#a12626;font-weight:700}.scrollnote{font-size:12px;color:var(--muted)}.progress-wrap{margin:10px 0}.progress-track{height:9px;background:#e8eef6;border-radius:99px;overflow:hidden}.progress-fill{height:100%;width:0;background:#2474c8;transition:width .15s}.progress-meta{display:flex;justify-content:space-between;gap:10px;font-size:12px;color:var(--muted);margin-top:5px}@media(max-width:760px){.grid{grid-template-columns:1fr 1fr}.page-row{grid-template-columns:90px minmax(0,1fr);gap:9px;padding:8px}.thumb{width:85px;min-height:120px}.thumb canvas{max-width:85px}.thumb img{max-width:85px;max-height:120px}.page-fields{grid-template-columns:1fr}.page-fields .wide{grid-column:auto}}@media(max-width:480px){.grid{grid-template-columns:1fr}}
.cloud-picker-overlay{position:fixed;inset:0;z-index:10000;background:rgba(12,25,43,.58);display:flex;align-items:center;justify-content:center;padding:20px}.cloud-picker-overlay[hidden]{display:none!important}.cloud-picker-modal{width:min(760px,calc(100vw - 32px));max-height:min(82vh,820px);overflow:auto;margin:0!important;background:#fff;box-shadow:0 18px 60px rgba(0,0,0,.28);border:1px solid #cbd6e3}.cloud-picker-modal>div:first-child{position:sticky;top:0;background:#fff;padding:4px 0 10px;z-index:2;border-bottom:1px solid var(--line)}.cloud-picker-modal #oneDrivePickerPath{position:sticky;top:42px;background:#fff;padding:8px 0;z-index:1}.cloud-picker-modal #oneDrivePickerList{max-height:55vh;overflow:auto}@media(max-width:600px){.cloud-picker-overlay{padding:8px;align-items:center}.cloud-picker-modal{width:100%;max-height:90vh;padding:12px}.cloud-picker-modal #oneDrivePickerList{max-height:58vh}}</style></head><body>
<?php qltk_render_app_nav($db,'upload',(string)($cfg['app_name']??'QLTK')); qltk_render_document_tabs('upload'); ?>
<main>
<h1><?= $updateDocument ? qltk_t('Cập nhật bản vẽ CURRENT') : qltk_t('Tiếp nhận bản vẽ thiết kế') ?></h1>
<?php if($updateDocument):?><p class="notice"><?=qltk_t('Đang tạo phiên bản mới cho')?> <b><?=uch($updateDocument['doc_code'].' · '.$updateDocument['title'])?></b> · <?=qltk_t('Bản CURRENT hiện tại')?>: <?=uch($updateDocument['current_file_revision'])?>. <?=qltk_t('Project, khu vực, công trình, bộ môn, giai đoạn, TVTK và tên bản vẽ được khóa; chỉ nội dung PDF, mô tả và ghi chú thay đổi được cập nhật.')?></p><?php endif?>

<p class="muted"><?=qltk_t('TVTK có thể nộp PDF nhiều trang và đặt tên tạm. Chuyên viên rà soát từng trang, ghi tên bản vẽ, mô tả và đính kèm file nguồn editable tương ứng nếu có. File editable được liên kết với đúng phiên bản PDF, lưu trên OneDrive; khi GĐB duyệt, cả PDF và file editable được đưa vào CURRENT. Phiên bản cũ được lưu trong ARCHIVE.')?></p>
<?php if($notice):?><p class="notice"><?=uch($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=uch($error)?></p><?php endif?>
<?php if($canUpload&&$withdrawableDrafts):?><section class="card"><h2><?=qltk_t('Bản trình đang chờ Chủ nhiệm')?></h2><p class="muted"><?=qltk_t('Bạn có thể thu hồi toàn bộ một bản trình khi tất cả hồ sơ trong đó vẫn đang chờ Chủ nhiệm. Không thể thu hồi riêng lẻ hoặc thu hồi sau khi đã chuyển cấp.')?></p>
<?php foreach($withdrawableDrafts as $wd):?><div class="draft-item" style="display:block;margin:10px 0"><div><b><?=uch($wd['project_code'].' · '.$wd['project_name'])?></b><small><?=uch($wd['discipline_name'].' / '.$wd['stage_name'].' · TVTK '.$wd['consultant_name'])?> · <?=uch($wd['page_count'])?> <?=qltk_t('hồ sơ · Trình lúc')?> <?=uch($wd['updated_at'])?></small></div>
<form method="post" style="margin-top:8px" onsubmit="return confirm(<?=json_encode(qltk_t('Thu hồi toàn bộ bản trình này khỏi hàng chờ Chủ nhiệm? Tệp và lịch sử vẫn được giữ nguyên.'))?>);"><input type="hidden" name="csrf" value="<?=uch(uc_csrf())?>"><input type="hidden" name="action" value="withdraw_compose_submission"><input type="hidden" name="draft_id" value="<?=uch($wd['id'])?>"><label><?=qltk_t('Lý do thu hồi')?><textarea name="withdraw_reason" rows="2" maxlength="1000" required placeholder="<?=uch(qltk_t('Nhập lý do thu hồi bản trình'))?>"></textarea></label><button type="submit" style="background:#8d3434"><?=qltk_t('Thu hồi toàn bộ bản trình')?></button></form></div><?php endforeach?></section><?php endif?>
<section class="card">
<h2><?=qltk_t('1. Xác định phạm vi hồ sơ')?></h2>
<?php if(!$canUpload):?><p class="muted"><?=qltk_t('Chức năng tiếp nhận dành cho Chuyên viên được phân công bộ môn. Chủ nhiệm có thể cấu hình danh mục TVTK tại đây.')?></p><?php endif?>
<form method="get" id="projectForm"><label><?=qltk_t('Project')?><select name="project_id" onchange="this.form.submit()" required><option value=""><?=qltk_t('-- Chọn Project --')?></option><?php foreach($projects as $p):?><option value="<?=uch($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=uch($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label></form>
<?php if($projectId):?>
<div class="grid" id="metadataFields">
<label><?=qltk_t('Loại hồ sơ')?><select id="scope_type"><option value="design" <?=(!$updateDocument||empty($updateDocument['project_contract_package_id']))?'selected':''?>><?=qltk_t('Hồ sơ thiết kế')?></option><option value="construction" <?=($updateDocument&&!empty($updateDocument['project_contract_package_id']))?'selected':''?>><?=qltk_t('Shop Drawing / hồ sơ thi công')?></option></select></label>
<label><?=qltk_t('Gói thầu thi công')?><select id="contract_package_id"><option value=""><?=qltk_t('-- Chọn gói thầu --')?></option><?php foreach($contractPackages as $cp):?><option value="<?=uch($cp['id'])?>" data-contractor="<?=uch($cp['contractor_id']??0)?>" <?=($updateDocument&&(int)$updateDocument['project_contract_package_id']===(int)$cp['id'])?'selected':''?>><?=uch($cp['package_code'].' · '.$cp['package_name'])?></option><?php endforeach?></select></label>
<label><?=qltk_t('Nhà thầu thi công')?><select id="contractor_id"><option value=""><?=qltk_t('-- Chọn nhà thầu --')?></option><?php foreach($contractors as $ct):?><option value="<?=uch($ct['id'])?>" <?=($updateDocument&&(int)$updateDocument['project_contractor_id']===(int)$ct['id'])?'selected':''?>><?=uch($ct['contractor_code'].' · '.$ct['contractor_name'])?></option><?php endforeach?></select><button type="button" id="addContractor" class="secondary" style="margin-top:6px;padding:7px 10px"><?=qltk_t('＋ Thêm nhà thầu vào danh mục dự án')?></button><span class="scrollnote"><?=qltk_t('Danh mục dùng chung trong Project; CV thêm một lần, các bộ môn khác có thể chọn lại.')?></span></label>
<label><?=qltk_t('Khu vực')?><select id="area_id"><option value="0"><?=qltk_t('-- Không chọn --')?></option><?php foreach($areas as $a):?><option value="<?=uch($a['id'])?>" <?=($updateDocument&&(int)$updateDocument['project_area_id']===(int)$a['id'])?'selected':''?>><?=uch($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></label>
<label><?=qltk_t('Công trình')?><select id="building_id"><option value="0"><?=qltk_t('-- Không chọn --')?></option><?php foreach($buildings as $b):?><option value="<?=uch($b['id'])?>" data-area="<?=uch($b['area_id'])?>" <?=($updateDocument&&(int)$updateDocument['project_building_id']===(int)$b['id'])?'selected':''?>><?=uch($b['code'].' · '.$b['name'])?></option><?php endforeach?></select></label>
<label><?=qltk_t('Bộ môn')?><select id="discipline_id" required><option value=""><?=qltk_t('-- Chọn bộ môn --')?></option><?php foreach($disciplines as $d):?><option value="<?=uch($d['id'])?>" <?=($updateDocument&&(int)$updateDocument['discipline_id']===(int)$d['id'])?'selected':''?>><?=uch($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></label>
<label class="design-scope-field"><?=qltk_t('Giai đoạn thiết kế')?><select id="stage_id" required><option value=""><?=qltk_t('-- Chọn giai đoạn --')?></option><?php foreach($stages as $s):?><option value="<?=uch($s['id'])?>" <?=($updateDocument&&(int)$updateDocument['project_stage_id']===(int)$s['id'])?'selected':''?>><?=uch($s['stage_code'].' · '.$s['stage_name'])?></option><?php endforeach?></select></label>
<label class="design-scope-field"><?=qltk_t('Đơn vị TVTK')?><select id="consultant_id" required><option value=""><?=qltk_t('-- Chọn TVTK --')?></option><?php foreach($consultants as $c):?><option value="<?=uch($c['id'])?>" <?=($updateDocument&&(int)$updateDocument['project_consultant_id']===(int)$c['id'])?'selected':''?>><?=uch($c['consultant_code'].' · '.$c['consultant_name'])?></option><?php endforeach?></select></label>
</div>
<?php if(!$consultants):?><p class="error"><?=qltk_t('Project chưa có danh mục TVTK. Chủ nhiệm cần khai báo mã và tên TVTK trước khi Chuyên viên tiếp nhận.')?></p><?php endif?>
<?php if($isAdmin||$isLead):?><p class="muted"><a href="consultant_catalog.php"><?=qltk_t('Mở danh bạ TVTK dùng chung')?></a></p><?php endif?>
<?php else:?><p class="muted"><?=qltk_t('Chọn Project được phân công để hiển thị cấu trúc đã xác nhận từ MPP.')?></p><?php endif?>
</section>
<?php if($canUpload&&$projectId):?>
<section class="card">
<h2><?=qltk_t('2. Chọn PDF nguồn từ TVTK / nhà thầu')?></h2>
<p class="muted" id="uploadScopeHint"><?=qltk_t('Có thể chọn nhiều PDF. Với hồ sơ thiết kế, có thể tách trang hoặc giữ nguyên PDF; với Shop Drawing, mỗi PDF được tiếp nhận nguyên bộ, không tách trang.')?></p>
<label id="splitPdfLabel" style="display:<?= $updateDocument ? 'none' : 'flex' ?>;align-items:center;gap:8px"><input type="checkbox" id="splitPdfPages" <?= $updateDocument ? '' : 'checked' ?> style="width:auto;margin:0"> <?=qltk_t('Tách PDF thành từng trang riêng')?></label>
<input type="file" id="pdfInput" accept="application/pdf,.pdf" multiple style="display:none"><button type="button" id="addPdfButton" class="secondary"><?=qltk_t('＋ Thêm PDF')?></button> <button type="button" id="addOneDrivePdfButton" class="secondary"><?=qltk_t('☁ Chọn từ OneDrive')?></button><div id="oneDrivePicker" class="draft-panel cloud-picker-scroll" hidden><div style="display:flex;justify-content:space-between;align-items:center;gap:8px"><b id="oneDrivePickerTitle"><?=qltk_t('Chọn PDF trên OneDrive')?></b><button type="button" id="closeOneDrivePicker" class="secondary"><?=qltk_t('Đóng')?></button></div><p id="oneDrivePickerStatus" class="notice" role="status" aria-live="polite" style="position:sticky;top:0;z-index:4;margin:8px 0"><?=qltk_t('Chọn tệp để liên kết với bản vẽ.')?></p><div id="oneDrivePickerPath" class="scrollnote"><?=qltk_t('Thư mục QLTK')?></div><div id="oneDrivePickerList" class="draft-list"></div></div><p class="scrollnote" id="uploadFileHint"><?=qltk_t('Có thể chọn nhiều PDF trong cùng một lần; các trang đã chọn và nội dung đã nhập sẽ được giữ nguyên.')?></p>
<p class="scrollnote" id="uploadProcessHint"><?=qltk_t('Thư viện xử lý PDF chạy trên trình duyệt; file được tách thành từng trang trước khi gửi lên máy chủ. Mỗi trang sẽ được gửi riêng để tránh giới hạn tổng dung lượng của một lần upload.')?></p>
<div class="draft-panel"><h3><?=qltk_t('Bản nháp đang soạn')?></h3><p class="scrollnote"><?=qltk_t('QLTK tự lưu PDF sau khi chọn xong. PDF từng trang và file nguồn được giữ trong khu vực 0. BẢN NHÁP; nháp chưa gửi sẽ tự dọn khi quá 3 ngày kể từ lần cập nhật cuối và CV mở lại màn hình này. Bản đã gửi một phần được giữ nguyên.')?></p><button type="button" id="saveDraft" class="secondary" disabled><?=qltk_t('Lưu bản nháp')?></button><span id="draftState" class="muted"></span><div id="draftList" class="draft-list"></div><div id="draftRecovery" class="draft-recovery"></div></div><div id="processing" class="muted" role="status" aria-live="polite"></div><div class="progress-wrap" id="progressWrap" hidden><div class="progress-track"><div class="progress-fill" id="progressFill"></div></div><div class="progress-meta"><span id="progressStep"><?=qltk_t('Đang chuẩn bị…')?></span><span id="progressCount">0%</span></div></div><div id="pageRows"></div>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:12px"><button type="button" id="uploadAll" disabled><?=qltk_t('Trình duyệt tổng')?></button><span id="overallState" class="muted"></span></div>
</section>
<?php endif?>
<section class="card"><h2><?=qltk_t('Quy tắc tên file và phiên bản')?></h2>
<p><b><?=qltk_t('Tên file')?>:</b> <?=qltk_t('MãDA_Khuvuc_Congtrinh_Bomon_GiaiDoan_TVTK_TenBV_vN.pdf')?></p>
<p><b><?=qltk_t('Ví dụ')?>:</b> DA01_KV01_KS01_ARCH_TKKT_ABC_MB_tang_1_v2.pdf</p>
<ul><li><?=qltk_t('Các thành phần mã được lấy từ Project và danh mục đã xác nhận; Chuyên viên không phải gõ lại.')?></li><li><?=qltk_t('Tên bản vẽ chỉ cần ngắn gọn, đúng nội dung, ví dụ “MB tầng 1”; không bắt buộc một cách viết cứng nhắc.')?></li><li><?=qltk_t('Mô tả và ghi chú thay đổi là thông tin bổ trợ để Chủ nhiệm/GĐB hiểu nội dung.')?></li><li><?=qltk_t('Mỗi lần gửi duyệt thành công sẽ tăng số phiên bản. Bản bị trả lại vẫn giữ số; lần nộp tiếp theo tăng tiếp.')?></li><li><?=qltk_t('Chỉ phiên bản được GĐB duyệt mới trở thành CURRENT. Các bản chờ duyệt hoặc bị trả lại không thay đổi bản chính thức.')?></li></ul>
<p class="muted"><?=qltk_t('File editable là tệp nguồn tham chiếu cho phối hợp bộ môn, không thay thế PDF đã được duyệt. Mỗi phiên bản PDF có thể liên kết nhiều file editable; file của phiên bản cũ vẫn được giữ nguyên trong lịch sử.')?></p>
</section>
</main>
<script src="https://cdn.jsdelivr.net/npm/pdf-lib@1.17.1/dist/pdf-lib.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
<script>
(function(){
 const input=document.getElementById('pdfInput');if(!input)return;
 const addButton=document.getElementById('addPdfButton');
 const cloudButton=document.getElementById('addOneDrivePdfButton'),cloudPanel=document.getElementById('oneDrivePicker'),cloudList=document.getElementById('oneDrivePickerList'),cloudStatus=document.getElementById('oneDrivePickerStatus'),cloudPath=document.getElementById('oneDrivePickerPath');
 let cloudMode='pdf',cloudTargetPageIndex=-1;const cloudStack=[];const cloudOverlay=document.createElement('div');cloudOverlay.className='cloud-picker-overlay';cloudOverlay.hidden=true;cloudOverlay.setAttribute('role','presentation');document.body.appendChild(cloudOverlay);cloudOverlay.appendChild(cloudPanel);cloudPanel.classList.add('cloud-picker-modal');cloudPanel.setAttribute('role','dialog');cloudPanel.setAttribute('aria-modal','true');cloudPanel.setAttribute('aria-labelledby','oneDrivePickerTitle');function openCloudPicker(){cloudOverlay.hidden=false;cloudPanel.hidden=false;document.body.style.overflow='hidden';const close=document.getElementById('closeOneDrivePicker');if(close)close.focus();}function closeCloudPicker(){cloudPanel.hidden=true;cloudOverlay.hidden=true;document.body.style.overflow='';}cloudOverlay.addEventListener('click',function(e){if(e.target===cloudOverlay)closeCloudPicker();});cloudPanel.addEventListener('click',function(e){e.stopPropagation();});document.addEventListener('keydown',function(e){if(e.key==='Escape'&&!cloudOverlay.hidden)closeCloudPicker();});const cloudStorageKey='qltk_onedrive_folder_stack_'+<?=json_encode($projectId)?>;
 function saveCloudStack(){try{localStorage.setItem(cloudStorageKey,JSON.stringify(cloudStack));}catch(e){}}
 function restoreCloudStack(){try{const saved=JSON.parse(localStorage.getItem(cloudStorageKey)||'[]');return Array.isArray(saved)?saved.filter(x=>x&&typeof x.id==='string'&&typeof x.name==='string'):[];}catch(e){return [];}} 
 async function cloudPost(action,extra){const fd=new FormData();fd.append('action',action);fd.append('csrf',csrf);Object.keys(extra||{}).forEach(k=>fd.append(k,extra[k]));const res=await fetch('onedrive_cloud_picker.php',{method:'POST',body:fd,credentials:'same-origin'});const j=await res.json();if(!res.ok||!j.ok)throw new Error(j.message||<?=json_encode(qltk_t("Không đọc được OneDrive."))?>);return j;}
 async function loadCloudFolder(folderId){cloudList.innerHTML='';cloudStatus.textContent=<?=json_encode(qltk_t("Đang đọc OneDrive…"))?>;try{const j=await cloudPost(cloudMode==='editable'?'list_editable':'list',{folder_id:folderId||''});cloudList.innerHTML='';if(cloudStack.length){const back=document.createElement('button');back.type='button';back.className='secondary';back.textContent=<?=json_encode(qltk_t("← Thư mục trước"))?>;back.addEventListener('click',()=>{cloudStack.pop();saveCloudStack();loadCloudFolder(cloudStack.length?cloudStack[cloudStack.length-1].id:'');});cloudList.appendChild(back);}cloudPath.textContent='OneDrive / '+cloudStack.map(x=>x.name).join(' / ');j.items.forEach(item=>{const row=document.createElement('div');row.className='draft-item';if(item.folder){const label=document.createElement('button');label.type='button';label.className='cloud-folder-link';label.textContent='📁 '+item.name;label.addEventListener('click',()=>{cloudStack.push({id:item.id,name:item.name});saveCloudStack();loadCloudFolder(item.id);});row.appendChild(label);}else{const label=document.createElement('span');label.textContent='📄 '+item.name+' · '+(item.size/1048576).toFixed(2)+' MB';row.appendChild(label);const btn=document.createElement('button');btn.type='button';btn.textContent=cloudMode==='editable'?<?=json_encode(qltk_t("Chọn file nguồn"))?>:<?=json_encode(qltk_t("Chọn PDF"))?>;btn.addEventListener('click',async()=>{
  if(cloudMode==='editable'){
   btn.disabled=true;const originalButtonText=btn.textContent;btn.textContent=<?=json_encode(qltk_t("Đang liên kết…"))?>;cloudStatus.setAttribute('aria-live','polite');cloudStatus.textContent=<?=json_encode(qltk_t("Bước 1/3 · Đang kiểm tra bản nháp…"))?>;
   try{
    const targetIndex=cloudTargetPageIndex,targetPage=pages[targetIndex],targetRow=rows.querySelector('[data-index="'+targetIndex+'"]');
    if(!targetPage||!targetRow)throw new Error(<?=json_encode(qltk_t("Không xác định được bản vẽ cần gắn file nguồn."))?>);
    while(draftBusy){cloudStatus.textContent=<?=json_encode(qltk_t("Bước 1/3 · Đang chờ lượt tự lưu hiện tại hoàn tất…"))?>;await new Promise(resolve=>setTimeout(resolve,200));}
    if(!targetPage.draftPageId||!targetPage.draftSaved||targetPage.draftDirty){
     cloudStatus.textContent=<?=json_encode(qltk_t("Bước 1/3 · Đang lưu PDF/trang nháp lên OneDrive…"))?>;
     const prepared=await saveDraftAll();
     if(!prepared)throw new Error(<?=json_encode(qltk_t("Không lưu được bản nháp. Kiểm tra trạng thái ở dòng bản vẽ rồi thử lại."))?>);
    }
    if(!activeDraftId||!targetPage.draftPageId||!targetPage.draftSaved)throw new Error(<?=json_encode(qltk_t("PDF trang chưa được lưu trên OneDrive nên chưa thể gắn file nguồn."))?>);
    cloudStatus.textContent=<?=json_encode(qltk_t("Bước 2/2 · Đang xác nhận và liên kết trực tiếp file trên OneDrive…"))?>;
    const fd=new FormData();fd.append('action','save_draft_editable_cloud');fd.append('csrf',csrf);fd.append('draft_id',activeDraftId);fd.append('draft_page_id',targetPage.draftPageId);fd.append('item_id',item.id);
    const saved=await postCompose(fd,840000);
    renderSavedEditable(targetRow,{id:saved.editable_id,name:saved.file_name,size:saved.file_size||item.size,url:saved.onedrive_url});
    targetRow.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Đã liên kết file nguồn: "))?>+saved.file_name;targetRow.querySelector('.page-state').className='page-state success';
    cloudStatus.textContent=<?=json_encode(qltk_t("Hoàn tất · Đã liên kết "))?>+saved.file_name+<?=json_encode(qltk_t(" với bản vẽ."))?>;
    await refreshDrafts();closeCloudPicker();
   }catch(e){cloudStatus.textContent=<?=json_encode(qltk_t("Không hoàn tất: "))?>+(e&&e.message?e.message:String(e));btn.disabled=false;btn.textContent=originalButtonText;}
   return;
  }
 btn.disabled=true;cloudStatus.textContent=<?=json_encode(qltk_t("Đang yêu cầu OneDrive cấp liên kết tải trực tiếp…"))?>;try{const selected=await cloudPost('download_url',{item_id:item.id});if(!selected.download_url||!selected.selection_token)throw new Error(<?=json_encode(qltk_t("OneDrive không trả liên kết tải trực tiếp hợp lệ."))?>);cloudStatus.textContent=<?=json_encode(qltk_t("Đang tải trực tiếp từ OneDrive về trình duyệt…"))?>;let response;try{response=await fetch(selected.download_url,{method:'GET',mode:'cors',credentials:'omit',cache:'no-store'});}catch(fetchError){throw new Error(<?=json_encode(qltk_t("Trình duyệt/WebView không cho phép tải trực tiếp từ OneDrive (CORS hoặc mạng). PDF chưa đi qua hosting. Hãy thử Chrome hoặc kiểm tra quyền truy cập mạng."))?>);}if(!response.ok)throw new Error(<?=json_encode(qltk_t("Không tải được PDF trực tiếp từ OneDrive (HTTP "))?>+response.status+<?=json_encode(qltk_t("). Hãy chọn lại tệp để lấy liên kết mới."))?>);const blob=await response.blob();if(blob.size!==Number(selected.size))throw new Error(<?=json_encode(qltk_t("Dung lượng PDF tải trực tiếp không khớp OneDrive."))?>);const signature=await blob.slice(0,5).text();if(signature!=='%PDF-')throw new Error(<?=json_encode(qltk_t("Nội dung tải trực tiếp không phải PDF hợp lệ."))?>);const file=new File([blob],selected.name||item.name,{type:'application/pdf',lastModified:Date.now()});file.__qltkCloudSelectionToken=selected.selection_token;const dt=new DataTransfer();dt.items.add(file);input.files=dt.files;input.dispatchEvent(new Event('change',{bubbles:true}));closeCloudPicker();cloudStatus.textContent=<?=json_encode(qltk_t("Đã lấy "))?>+file.name+<?=json_encode(qltk_t(" trực tiếp từ OneDrive về trình duyệt. Khi lưu nháp, trình duyệt sẽ upload trực tiếp lên OneDrive QLTK."))?>;}catch(e){cloudStatus.textContent=e.message;btn.disabled=false;}});row.appendChild(btn);}cloudList.appendChild(row);});cloudStatus.textContent=j.items.length?(cloudMode==='editable'?<?=json_encode(qltk_t("Nhấn tên thư mục để mở hoặc chọn file nguồn."))?>:<?=json_encode(qltk_t("Nhấn tên thư mục để mở hoặc chọn PDF."))?>):<?=json_encode(qltk_t("Thư mục này chưa có tệp phù hợp hoặc thư mục con."))?>;}catch(e){cloudStatus.textContent=e.message;}}
 cloudButton.addEventListener('click',()=>{cloudMode='pdf';cloudTargetPageIndex=-1;document.getElementById('oneDrivePickerTitle').textContent=<?=json_encode(qltk_t('Chọn PDF trên OneDrive'))?>;openCloudPicker();const saved=restoreCloudStack();cloudStack.splice(0,cloudStack.length,...saved);loadCloudFolder(cloudStack.length?cloudStack[cloudStack.length-1].id:'');});
 document.getElementById('closeOneDrivePicker').addEventListener('click',closeCloudPicker);

 const splitPdfPages=document.getElementById('splitPdfPages');
 const rows=document.getElementById('pageRows'),processing=document.getElementById('processing'),send=document.getElementById('uploadAll'),overall=document.getElementById('overallState');
 const csrf=<?=json_encode(uc_csrf())?>,projectId=<?=json_encode($projectId)?>,stageDisciplineOptions=<?=json_encode($stageDisciplineOptions??[],JSON_UNESCAPED_UNICODE)?>,consultantScopeOptions=<?=json_encode($consultantScopeOptions??[],JSON_UNESCAPED_UNICODE)?>;let updateDocumentId=<?=json_encode($updateDocumentId)?>,lockedTitle=<?=json_encode((string)($updateDocument['title']??''))?>;const updateDocuments=<?=json_encode(array_map(static function($d){return ['id'=>(int)$d['id'],'title'=>(string)$d['title'],'revision'=>(string)$d['current_file_revision']];},$updateDocuments),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
 const pages=[];let activeDraftId=0,draftBusy=false;const draftClientKey=(window.crypto&&crypto.randomUUID?crypto.randomUUID():'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,function(c){const r=Math.random()*16|0;return(c==='x'?r:(r&3|8)).toString(16)}));
 const saveDraftButton=document.getElementById('saveDraft'),draftState=document.getElementById('draftState'),draftList=document.getElementById('draftList'),draftRecovery=document.getElementById('draftRecovery');
 if(window.pdfjsLib)pdfjsLib.GlobalWorkerOptions.workerSrc='https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
 function esc(s){return String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
 function pUpdateTarget(index,doc){const row=rows.querySelector('[data-index="'+index+'"]');if(!row||!doc)return;pages[index].updateDocumentId=Number(doc.id);const title=row.querySelector('.ptitle');title.value=String(doc.title||'');pages[index].title=title.value;pages[index].draftDirty=true;}
 function addRow(file,label,bundle){
  
  const sourceMeta=bundle.sourceMeta||bundle;
  // In a multi-drawing update batch, assign each newly added PDF to the next
  // unassigned CURRENT drawing by default. The specialist can still change it.
  const assignedUpdateIds=new Set(pages.map(function(p){return Number(p.updateDocumentId||0);}).filter(function(id){return id>0;}));
  const nextUpdateDocument=updateDocuments.find(function(d){return !assignedUpdateIds.has(Number(d.id));})||updateDocuments[0]||null;
  const initialUpdateDocumentId=updateDocuments.length>1?Number(nextUpdateDocument&&nextUpdateDocument.id||0):(updateDocumentId||0);
  const idx=pages.push({file:file,title:'',description:'',changeNote:'',status:<?=json_encode(qltk_t("Chưa gửi"))?>,bundleKey:bundle.key,sourceName:bundle.name,pageNo:Number(bundle.pageNo||0),pageCount:Number(bundle.pageCount||0),wholePdf:!!bundle.wholePdf,sourceIndex:bundle.sourceIndex,sourceMeta:sourceMeta,updateDocumentId:initialUpdateDocumentId})-1;
  const row=document.createElement('div');row.className='page-row';row.dataset.index=idx;
  const constructionScope=document.getElementById('scope_type').value==='construction';
  row.innerHTML='<div class="thumb"><span class="muted">'+(constructionScope?<?=json_encode(qltk_t("Bộ hồ sơ"))?>:'Trang '+(idx+1))+'</span></div><div><b>'+esc(label)+'</b><div class="page-fields">'+(updateDocuments.length>1?'<label class="wide">'+<?=json_encode(qltk_t('Bản vẽ CURRENT cần thay thế *'))?>+'<select class="ptarget" required>'+updateDocuments.map(d=>'<option value="'+d.id+'">'+esc(d.title)+' · '+esc(d.revision)+'</option>').join('')+'</select></label>':'')+'<label>'+(constructionScope?<?=json_encode(qltk_t("Tên bộ hồ sơ *"))?>:<?=json_encode(qltk_t("Tên bản vẽ ngắn gọn *"))?>)+'<input class="ptitle" maxlength="80" placeholder="'+(constructionScope?<?=json_encode(qltk_t("VD: Shop Drawing hệ thống điều hòa"))?>:<?=json_encode(qltk_t("VD: MB tầng 1"))?>)+'" required></label><label>'+(constructionScope?<?=json_encode(qltk_t("Nội dung nhà thầu trình / comment"))?>:<?=json_encode(qltk_t("Mô tả nội dung"))?>)+'<textarea class="pdesc" rows="2" placeholder="'+(constructionScope?<?=json_encode(qltk_t("Tóm tắt nội dung trình, phạm vi và đề nghị KSTK xem xét"))?>:<?=json_encode(qltk_t("Mô tả ngắn nội dung bản vẽ"))?>)+'"></textarea></label><label class="wide">'+(constructionScope?<?=json_encode(qltk_t("Ghi chú / phản hồi cần lưu ý"))?>:<?=json_encode(qltk_t("Thay đổi so với phiên bản trước"))?>)+'<textarea class="pchange" rows="2" placeholder="'+(constructionScope?<?=json_encode(qltk_t("Ghi chú thêm (nếu có)"))?>:<?=json_encode(qltk_t("VD: Điều chỉnh vị trí lõi thang, cập nhật kích thước..."))?>)+'"></textarea></label><label class="wide">'+<?=json_encode(qltk_t('File nguồn / tài liệu kèm theo (không bắt buộc)'))?>+'<input class="editable-input" type="file" multiple accept=".dwg,.dxf,.psd,.ai,.indd,.rvt,.rfa,.ifc,.pln,.pla,.skp,.3dm,.3ds,.step,.stp,.iges,.igs,.xlsx,.xls,.docx,.doc,.pptx,.ppt,.zip,.7z,.rar,.csv,.txt,.xml"><span class="scrollnote">'+<?=json_encode(qltk_t('Có thể đính kèm nhiều file nguồn như DWG, PSD, RVT, IFC… Các file được lưu trên OneDrive và liên kết với phiên bản PDF này.'))?>+'</span><span class="editable-saved"></span></label></div><div class="page-state">'+<?=json_encode(qltk_t('Sẵn sàng xử lý'))?>+'</div><div class="row-actions"><button type="button" class="retry-one" hidden>'+<?=json_encode(qltk_t('Kiểm tra / thử lại'))?>+'</button></div></div>';
  const editableInput=row.querySelector('.editable-input');const clearLocalButton=document.createElement('button');clearLocalButton.type='button';clearLocalButton.className='secondary clear-editable-local';clearLocalButton.textContent=<?=json_encode(qltk_t("Bỏ file đã chọn trên thiết bị"))?>;editableInput.insertAdjacentElement('afterend',clearLocalButton);
  const editableCloudButton=document.createElement('button');editableCloudButton.type='button';editableCloudButton.className='secondary add-cloud-editable';editableCloudButton.textContent=<?=json_encode(qltk_t("☁ Chọn file nguồn trên OneDrive"))?>;row.querySelector('.editable-input').closest('label').insertAdjacentElement('afterend',editableCloudButton);
  if(updateDocumentId){const titleInput=row.querySelector('.ptitle');const targetSelect=row.querySelector('.ptarget');const selected=updateDocuments.find(d=>Number(d.id)===Number(pages[idx].updateDocumentId))||updateDocuments[0];if(targetSelect){targetSelect.value=String(selected.id);pages[idx].updateDocumentId=Number(selected.id);titleInput.value=String(selected.title||'');pages[idx].title=titleInput.value;targetSelect.addEventListener('change',function(){const chosen=updateDocuments.find(d=>Number(d.id)===Number(targetSelect.value));if(chosen)pUpdateTarget(idx,chosen);});}else{titleInput.value=lockedTitle;pages[idx].updateDocumentId=updateDocumentId;}titleInput.readOnly=true;titleInput.title=<?=json_encode(qltk_t("Tên bản vẽ được khóa theo hồ sơ CURRENT đã chọn"))?>;row.querySelector('.retry-one').hidden=true;}rows.appendChild(row);if(saveDraftButton)saveDraftButton.disabled=false;return row;
 }
 async function uploadPdfInChunks(file,draftId,onProgress){
  // Smaller chunks are more reliable on mobile networks and shared hosting.
  const chunkSize=4*1024*1024,total=Math.ceil(file.size/chunkSize),uploadId=(window.crypto&&crypto.randomUUID)?crypto.randomUUID():'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const r=Math.random()*16|0;return(c==='x'?r:(r&3|8)).toString(16)});
  let offset=0;
  for(let index=0;index<total;index++){
   const chunk=file.slice(offset,Math.min(file.size,offset+chunkSize)),fd=new FormData();
   fd.append('action','chunk_upload');fd.append('csrf',csrf);fd.append('draft_id',draftId);fd.append('chunk_upload_id',uploadId);fd.append('chunk_index',index);fd.append('chunk_offset',offset);fd.append('chunk_total',total);fd.append('chunk_file',chunk,file.name+'.part');
   let lastError=null,uploaded=false;
   for(let attempt=1;attempt<=4;attempt++){
    try{
     await postCompose(fd,60000);uploaded=true;break;
    }catch(err){
     lastError=err;
     if(/HTTP 4\\d\\d/.test(String(err.message||''))||attempt===4)break;
     if(onProgress)onProgress(index+1,total,<?=json_encode(qltk_t("Mạng chậm, đang thử lại lần "))?>+attempt+'/3…');
     await new Promise(resolve=>setTimeout(resolve,Math.min(1500*attempt,5000)));
    }
   }
   if(!uploaded)throw new Error(<?=json_encode(qltk_t("Không tải được phần "))?>+(index+1)+'/'+total+<?=json_encode(qltk_t(" sau 4 lần thử. "))?>+(lastError?lastError.message:''));
   offset+=chunk.size;if(onProgress)onProgress(index+1,total,'');
  }
  return uploadId;
 }
 async function uploadDirectToOneDrive(file,uploadUrl,onProgress){
  // 10 MiB is an exact multiple of Microsoft's 320 KiB upload quantum.
  const chunkSize=10*1024*1024,total=Math.ceil(file.size/chunkSize);let offset=0,lastItem=null;
  for(let index=0;index<total;index++){
   const end=Math.min(file.size,offset+chunkSize),blob=file.slice(offset,end);let response=null,lastError=null;
   for(let attempt=1;attempt<=4;attempt++){
    try{
     response=await fetch(uploadUrl,{method:'PUT',headers:{'Content-Range':'bytes '+offset+'-'+(end-1)+'/'+file.size,'Content-Type':'application/octet-stream'},body:blob});
     if(!response.ok&&response.status!==202)throw new Error('OneDrive HTTP '+response.status+<?=json_encode(qltk_t(" khi gửi phần "))?>+(index+1)+'/'+total+'.');
     const raw=await response.text();let data={};try{data=raw?JSON.parse(raw):{};}catch(_){}
     if(response.status===200||response.status===201)lastItem=data;
     lastError=null;break;
    }catch(err){lastError=err;if(attempt<4)await new Promise(resolve=>setTimeout(resolve,Math.min(1500*attempt,6000)));}
   }
   if(lastError)throw new Error(<?=json_encode(qltk_t("Không kết nối trực tiếp được tới OneDrive ở phần "))?>+(index+1)+'/'+total+'. '+lastError.message+<?=json_encode(qltk_t(" Có thể trình duyệt/WebView không cho phép CORS tới URL upload của Microsoft."))?>);
   offset=end;if(onProgress)onProgress(index+1,total);
  }
  if(!lastItem||!lastItem.id)throw new Error(<?=json_encode(qltk_t("OneDrive chưa trả thông tin tệp sau khi nhận đủ dữ liệu."))?>);
  return lastItem;
 }
 async function postCompose(data,timeoutMs=120000){
  const controller=typeof AbortController!=='undefined'?new AbortController():null;
  let timer=null;
  try{
   if(controller)timer=setTimeout(()=>controller.abort(),timeoutMs);
   const response=await fetch('upload_compose.php',{method:'POST',body:data,credentials:'same-origin',signal:controller?controller.signal:undefined});
   const raw=await response.text();
   let result=null;
   try{result=JSON.parse(raw);}catch(parseError){
    const preview=raw.replace(/\\s+/g,' ').slice(0,260);
    throw new Error(<?=json_encode(qltk_t("Máy chủ không trả JSON (HTTP "))?>+response.status+', '+(response.headers.get('content-type')||<?=json_encode(qltk_t("không rõ kiểu dữ liệu"))?>)+', URL '+response.url+<?=json_encode(qltk_t("). Nội dung đầu: "))?>+preview);
   }
   if(!response.ok||!result.ok)throw new Error(result.message||<?=json_encode(qltk_t("Không thực hiện được thao tác (HTTP "))?>+response.status+').');
   return result;
  }catch(err){
   if(err&&err.name==='AbortError')throw new Error(<?=json_encode(qltk_t("Quá thời gian chờ phản hồi từ máy chủ. Chưa thể kết luận thao tác đã thất bại; hãy mở lại bản nháp và kiểm tra trạng thái trước khi thử lại để tránh tải trùng."))?>);
   if(err instanceof TypeError)throw new Error(<?=json_encode(qltk_t("Mất kết nối khi gọi hosting (Failed to fetch). Có thể phiên đăng nhập/WebView hoặc kết nối mạng bị gián đoạn. Hãy mở lại bản nháp để kiểm tra file đã lưu, tránh gửi trùng."))?>);
   throw err;
  }finally{if(timer)clearTimeout(timer);}
 }
 function selectedScope(){
  const construction=document.getElementById('scope_type').value==='construction';
  return {project_id:projectId,scope_type:construction?'construction':'design',area_id:document.getElementById('area_id').value,building_id:document.getElementById('building_id').value,discipline_id:document.getElementById('discipline_id').value,stage_id:construction?'0':document.getElementById('stage_id').value,consultant_id:construction?'0':document.getElementById('consultant_id').value,contract_package_id:construction?document.getElementById('contract_package_id').value:'0',contractor_id:construction?document.getElementById('contractor_id').value:'0'};
 }
 function updateScopeFields(){
  const construction=document.getElementById('scope_type').value==='construction';
  document.querySelectorAll('.design-scope-field').forEach(el=>{el.style.display=construction?'none':'';});
  document.getElementById('contract_package_id').parentElement.style.display=construction?'':'none';
  document.getElementById('contractor_id').parentElement.style.display=construction?'':'none';
  document.getElementById('area_id').parentElement.style.display=construction?'none':'';
  document.getElementById('building_id').parentElement.style.display=construction?'none':'';
  document.getElementById('stage_id').required=!construction;document.getElementById('consultant_id').required=!construction;
  document.getElementById('contract_package_id').required=construction;document.getElementById('contractor_id').required=construction;
  // Design submissions may be split; Shop Drawing is always one complete PDF per submission.
  const splitLabel=document.getElementById('splitPdfLabel'),splitHint=document.getElementById('uploadProcessHint'),scopeHint=document.getElementById('uploadScopeHint'),fileHint=document.getElementById('uploadFileHint');
  splitPdfPages.disabled=construction||!!updateDocumentId;if(construction||updateDocumentId)splitPdfPages.checked=false;
  splitLabel.style.display=(construction||updateDocumentId)?'none':'flex';
  if(updateDocumentId){input.multiple=updateDocuments.length>1;addButton.textContent=updateDocuments.length>1?<?=json_encode(qltk_t("＋ Chọn nhiều PDF cập nhật"))?>:<?=json_encode(qltk_t("＋ Chọn PDF cập nhật"))?>;}else{input.multiple=true;}
  splitHint.textContent=construction?<?=json_encode(qltk_t("Shop Drawing được giữ nguyên PDF nhiều trang; không tách thành các bản vẽ con."))?>:<?=json_encode(qltk_t('Thư viện xử lý PDF chạy trên trình duyệt; file được tách thành từng trang trước khi gửi lên máy chủ. Mỗi trang sẽ được gửi riêng để tránh giới hạn tổng dung lượng của một lần upload.'))?>;
  scopeHint.textContent=construction?<?=json_encode(qltk_t("Mỗi lần trình Shop Drawing là một bộ hồ sơ: một PDF nguyên bộ nhiều trang kèm các file nguồn/tài liệu như DWG, PSD…"))?>:<?=json_encode(qltk_t("Có thể chọn nhiều PDF. Với hồ sơ thiết kế, có thể tách trang hoặc giữ nguyên PDF như một hồ sơ thống nhất."))?>;
  fileHint.textContent=construction?<?=json_encode(qltk_t("Chọn PDF trình của nhà thầu; các file CAD/PSD và tài liệu liên quan sẽ đính kèm ở mục File nguồn / tài liệu kèm theo."))?>:(updateDocumentId&&updateDocuments.length>1?<?=json_encode(qltk_t("Có thể chọn nhiều PDF cùng lúc. QLTK tự gán lần lượt mỗi PDF cho một bản vẽ CURRENT đã chọn; hãy kiểm tra tên bản vẽ đích ở từng dòng trước khi gửi."))?>:<?=json_encode(qltk_t('Có thể chọn nhiều PDF trong cùng một lần; các trang đã chọn và nội dung đã nhập sẽ được giữ nguyên.'))?>);
  send.textContent=<?=json_encode(qltk_t('Trình duyệt tổng'))?>;
 }
 document.getElementById('contract_package_id').addEventListener('change',function(){
  const opt=this.options[this.selectedIndex],assigned=Number(opt&&opt.dataset.contractor||0),contractor=document.getElementById('contractor_id');
  contractor.value=assigned?String(assigned):'';contractor.disabled=!!assigned;
 });
 async function assignSelectedContractor(){
  const packageId=document.getElementById('contract_package_id').value,contractor=document.getElementById('contractor_id'),contractorId=contractor.value,disciplineId=document.getElementById('discipline_id').value;
  if(!packageId||!contractorId||!disciplineId)return;
  const fd=new FormData();fd.append('action','assign_package_contractor');fd.append('csrf',csrf);fd.append('project_id',projectId);fd.append('discipline_id',disciplineId);fd.append('contract_package_id',packageId);fd.append('contractor_id',contractorId);
  try{await postCompose(fd);document.querySelector('#contract_package_id option:checked').dataset.contractor=contractorId;contractor.disabled=true;}catch(err){alert(err.message);contractor.value='';}
 }
 document.getElementById('contractor_id').addEventListener('change',assignSelectedContractor);
 const addContractorButton=document.getElementById('addContractor');
 if(addContractorButton)addContractorButton.addEventListener('click',async function(){
  const disciplineId=document.getElementById('discipline_id').value;if(!disciplineId){alert(<?=json_encode(qltk_t("Hãy chọn bộ môn trước khi thêm nhà thầu."))?>);return;}
  const code=prompt(<?=json_encode(qltk_t("Mã viết tắt nhà thầu (ví dụ AND):"))?>);if(code===null||!code.trim())return;
  const name=prompt(<?=json_encode(qltk_t("Tên đầy đủ nhà thầu:"))?>);if(name===null||!name.trim())return;
  const fd=new FormData();fd.append('action','create_project_contractor');fd.append('csrf',csrf);fd.append('project_id',projectId);fd.append('discipline_id',disciplineId);fd.append('contractor_code',code.trim());fd.append('contractor_name',name.trim());
  addContractorButton.disabled=true;
  try{const result=await postCompose(fd);const item=result.contractor;let option=Array.from(document.getElementById('contractor_id').options).find(o=>o.value===String(item.id));if(!option){option=new Option(item.code+' · '+item.name,String(item.id));document.getElementById('contractor_id').add(option);}document.getElementById('contractor_id').value=String(item.id);await assignSelectedContractor();alert(item.existing?<?=json_encode(qltk_t("Nhà thầu đã có trong danh mục, đã chọn lại."))?>:<?=json_encode(qltk_t("Đã thêm nhà thầu vào danh mục dùng chung của Project."))?>);}catch(err){alert(err.message);}finally{addContractorButton.disabled=false;}
 });
 document.getElementById('scope_type').addEventListener('change',updateScopeFields);updateScopeFields();
 function lockDraftScope(){
  document.querySelectorAll('#metadataFields select').forEach(el=>{el.disabled=!!activeDraftId||!!updateDocumentId;});
  updateScopeFields();
  if(splitPdfPages&&updateDocumentId){splitPdfPages.disabled=true;splitPdfPages.checked=false;}
 }
 lockDraftScope();
 async function refreshDrafts(){
  if(!draftList)return;
  const fd=new FormData();fd.append('action','list_drafts');fd.append('csrf',csrf);fd.append('project_id',projectId);
  try{
   const result=await postCompose(fd);draftList.innerHTML='';
   if(!result.drafts.length){draftList.innerHTML='<span class="scrollnote"><?=htmlspecialchars(qltk_t('Chưa có bản nháp nào của Project này.'),ENT_QUOTES,'UTF-8')?></span>';return;}
   result.drafts.forEach(d=>{
    const item=document.createElement('div');item.className='draft-item';
    const info=document.createElement('div');info.innerHTML='<b>Nháp #'+d.id+' · '+esc(d.discipline_code)+' · '+(d.scope_type==='construction'?<?=json_encode(qltk_t('Shop Drawing'))?>:<?=json_encode(qltk_t("Giai đoạn "))?>+esc(d.stage_code))+'</b><small>'+(d.scope_type==='construction'?<?=json_encode(qltk_t("Gói thầu "))?>+esc(d.package_code||'')+<?=json_encode(qltk_t(" · Nhà thầu "))?>+esc(d.contractor_code||''):'TVTK '+esc(d.consultant_code||''))+' · '+Number(d.page_count)+<?=json_encode(qltk_t(" trang · cập nhật "))?>+esc(d.updated_at)+'</small>';
    const actions=document.createElement('div');actions.style.display='flex';actions.style.gap='6px';actions.style.flexWrap='wrap';
    const btn=document.createElement('button');btn.type='button';btn.className='secondary open-draft';btn.dataset.id=d.id;btn.textContent=<?=json_encode(qltk_t("Mở bản nháp"))?>;
    const recover=document.createElement('button');recover.type='button';recover.className='secondary recover-draft';recover.dataset.id=d.id;recover.textContent=<?=json_encode(qltk_t("Bổ sung PDF nguồn"))?>;
    const del=document.createElement('button');del.type='button';del.className='secondary delete-draft';del.dataset.id=d.id;del.textContent=<?=json_encode(qltk_t("Xóa nháp"))?>;del.style.color='#a12626';
    actions.appendChild(btn);actions.appendChild(recover);actions.appendChild(del);item.appendChild(info);item.appendChild(actions);draftList.appendChild(item);
   });
  }catch(e){draftList.textContent=<?=json_encode(qltk_t("Không tải được danh sách bản nháp: "))?>+e.message;}
 }
 function renderSavedEditable(row,item){
  const line=document.createElement('div');line.className='scrollnote editable-saved-item';line.dataset.editableId=String(item.id||'');
  const link=document.createElement('a');link.href=item.url||'#';link.target='_blank';link.rel='noopener';link.textContent=String(item.name||'File nguồn')+' · '+Math.round(Number(item.size||0)/1024)+' KB';line.appendChild(link);
  if(item.id&&item.allowRemove!==false){const remove=document.createElement('button');remove.type='button';remove.className='secondary remove-draft-editable';remove.dataset.editableId=String(item.id);remove.textContent=<?=json_encode(qltk_t("Bỏ file này"))?>;line.appendChild(remove);}
  row.querySelector('.editable-saved').appendChild(line);return line;
 }
 async function saveDraftAll(){
  if(draftBusy||!pages.length)return;
  const scope=selectedScope();if(!updateDocumentId&&(!scope.discipline_id||(scope.scope_type==='design'&&(!scope.stage_id||!scope.consultant_id))||(scope.scope_type==='construction'&&(!scope.contract_package_id||!scope.contractor_id)))){draftState.textContent=scope.scope_type==='construction'?<?=json_encode(qltk_t("Hãy chọn bộ môn, gói thầu và nhà thầu thi công."))?>:<?=json_encode(qltk_t("Hãy chọn bộ môn, giai đoạn và TVTK."))?>;return;}
  draftBusy=true;saveDraftButton.disabled=true;send.disabled=true;addButton.disabled=true;draftState.textContent=<?=json_encode(qltk_t("Đang lưu bản nháp lên OneDrive…"))?>;
  let saved=0,failed=0;const sourceGroupsEnsured=new Set(),saveErrors=[];
  try{
   if(!activeDraftId){
    const fd=new FormData();fd.append('action','create_draft');fd.append('csrf',csrf);fd.append('draft_client_key',draftClientKey);fd.append('update_document_id',String(updateDocumentId||0));Object.keys(scope).forEach(k=>fd.append(k,scope[k]));
    const created=await postCompose(fd);activeDraftId=Number(created.draft_id);lockDraftScope();
   }
   for(let i=0;i<pages.length;i++){
    const p=pages[i],row=rows.querySelector('[data-index="'+i+'"]');
    if(p.uploaded){saved++;continue;}
    const editableInput=row&&row.querySelector('.editable-input'),hasNewEditables=!!(editableInput&&editableInput.files&&editableInput.files.length);
    const sourceReady=!p.sourceMeta||!!p.sourceMeta.draftSourceSaved;
    if(p.draftPageId&&p.draftSaved&&!p.draftDirty&&sourceReady&&!hasNewEditables){saved++;continue;}
    draftState.textContent=<?=json_encode(qltk_t("Đang lưu bản vẽ "))?>+(i+1)+'/'+pages.length+' · '+p.sourceName+'…';
    const fd=new FormData();fd.append('action','save_draft_page');fd.append('csrf',csrf);fd.append('draft_id',activeDraftId);fd.append('source_group_key',p.bundleKey);fd.append('source_name',p.sourceName);fd.append('page_original_name',p.originalPageName||(p.file?p.file.name:p.sourceName));fd.append('page_no',p.pageNo);fd.append('page_count',p.pageCount);fd.append('is_whole_pdf',p.wholePdf?'1':'0');const cloudToken=(p.sourceMeta&&!p.sourceMeta.cloudSourceRecorded&&p.sourceMeta.sourceFile&&p.sourceMeta.sourceFile.__qltkCloudSelectionToken)?p.sourceMeta.sourceFile.__qltkCloudSelectionToken:((p.file&&p.file.__qltkCloudSelectionToken)?p.file.__qltkCloudSelectionToken:'');if(cloudToken)fd.append('cloud_selection_token',cloudToken);fd.append('short_title',row.querySelector('.ptitle').value.trim());fd.append('description',row.querySelector('.pdesc').value);fd.append('change_note',row.querySelector('.pchange').value);if(updateDocumentId)fd.append('update_document_id',String(p.updateDocumentId||updateDocumentId));
    try{
     let result=null;
     if(p.file&&!p.draftSaved){
      const sf=new FormData();for(const [key,value] of fd.entries())sf.append(key,value);
      sf.set('action','create_draft_page_upload_session');sf.append('direct_prepare_only','1');sf.append('file_size',p.file.size);
      draftState.textContent=<?=json_encode(qltk_t("Đang tạo phiên tải trực tiếp lên OneDrive…"))?>;
      const session=await postCompose(sf);p.draftPageId=Number(session.draft_page_id);
      if(session.already_submitted){markPageUploaded(p,row,session);saved++;await yieldToBrowser();continue;}
      draftState.textContent=<?=json_encode(qltk_t("Đang tải trực tiếp PDF lên OneDrive…"))?>;
      const item=await uploadDirectToOneDrive(p.file,session.upload_url,(n,total)=>{draftState.textContent=<?=json_encode(qltk_t("Đang tải trực tiếp OneDrive: "))?>+n+'/'+total+<?=json_encode(qltk_t(" phần ("))?>+Math.round(n/total*100)+'%)…';});
      const done=new FormData();done.append('action','complete_direct_page_upload');done.append('csrf',csrf);done.append('draft_id',activeDraftId);done.append('draft_page_id',p.draftPageId);done.append('file_size',p.file.size);done.append('item_id',item.id);if(cloudToken)done.append('cloud_selection_token',cloudToken);
      result=await postCompose(done);p.draftSaved=!!result.page_file_saved;if(cloudToken&&p.sourceMeta)p.sourceMeta.cloudSourceRecorded=true;
     }else{
      if(p.file&&!p.draftSaved){const uploadId=await uploadPdfInChunks(p.file,activeDraftId,(n,total,retry)=>{draftState.textContent=<?=json_encode(qltk_t("Đang tải PDF "))?>+p.sourceName+<?=json_encode(qltk_t(" lên hosting: "))?>+n+'/'+total+<?=json_encode(qltk_t(" phần… "))?>+(retry||'');});fd.append('chunk_upload_id',uploadId);fd.append('chunk_file_name',p.file.name);fd.append('chunk_file_size',p.file.size);}
      result=await postCompose(fd,840000);p.draftPageId=Number(result.draft_page_id);p.draftSaved=!!result.page_file_saved;if(cloudToken&&p.sourceMeta)p.sourceMeta.cloudSourceRecorded=true;
      if(result.already_submitted){markPageUploaded(p,row,result);saved++;await yieldToBrowser();continue;}
     }
     p.draftDirty=false;
     if(!result.page_file_saved)throw new Error(<?=json_encode(qltk_t("PDF trang chưa được lưu lên OneDrive."))?>);
     if(p.sourceMeta){
      // Recovered browser flags can be stale. If a source PDF is present, ensure it is persisted.
      if(p.sourceMeta.sourceFile&&!p.sourceMeta.draftSourceSaved&&!sourceGroupsEnsured.has(p.bundleKey)){
       draftState.textContent=<?=json_encode(qltk_t("Đang xác nhận PDF gốc "))?>+p.sourceName+<?=json_encode(qltk_t(" trên OneDrive…"))?>;
       if(p.wholePdf){p.sourceMeta.draftSourceSaved=true;p.sourceMeta.sourceItemId='same-as-page';}
       else{const sourceFile=p.sourceMeta.sourceFile;const sourcePrepare=new FormData();sourcePrepare.append('action','create_draft_source_upload_session');sourcePrepare.append('csrf',csrf);sourcePrepare.append('draft_id',activeDraftId);sourcePrepare.append('source_group_key',p.bundleKey);sourcePrepare.append('source_name',p.sourceName);sourcePrepare.append('page_count',p.pageCount);sourcePrepare.append('file_name',sourceFile.name);sourcePrepare.append('file_size',sourceFile.size);draftState.textContent=<?=json_encode(qltk_t("Đang tạo phiên upload PDF nguồn trực tiếp lên OneDrive…"))?>;const sourceSession=await postCompose(sourcePrepare);const sourceItem=await uploadDirectToOneDrive(sourceFile,sourceSession.upload_url,(n,total)=>{draftState.textContent=<?=json_encode(qltk_t("Đang upload trực tiếp PDF nguồn "))?>+p.sourceName+': '+n+'/'+total+<?=json_encode(qltk_t(" phần…"))?>;});const sourceDone=new FormData();sourceDone.append('action','complete_direct_source_upload');sourceDone.append('csrf',csrf);sourceDone.append('draft_id',activeDraftId);sourceDone.append('source_group_key',p.bundleKey);sourceDone.append('source_name',p.sourceName);sourceDone.append('page_count',p.pageCount);sourceDone.append('file_size',sourceFile.size);sourceDone.append('item_id',sourceItem.id);await postCompose(sourceDone);}
sourceGroupsEnsured.add(p.bundleKey);p.sourceMeta.draftSourceSaved=true;p.sourceMeta.sourceItemId='saved';
       if(p.sourceMeta.recoveryInputAdded){const recover=rows.querySelector('[data-index="'+i+'"] .source-pdf-recover');if(recover)recover.disabled=true;}
      }else if(!p.sourceMeta.draftSourceSaved){
       throw new Error(<?=json_encode(qltk_t("Cần bổ sung PDF gốc của nhóm này trước khi lưu nháp hoàn chỉnh."))?>);
      }
     }
     const editableInput=row.querySelector('.editable-input'),newEditables=Array.from(editableInput.files||[]);
     for(let ei=0;ei<newEditables.length;ei++){
      const file=newEditables[ei];draftState.textContent=<?=json_encode(qltk_t("Đang tải file nguồn "))?>+(ei+1)+'/'+newEditables.length+': '+file.name+'…';
      const ef=new FormData();ef.append('action','save_draft_editable');ef.append('csrf',csrf);ef.append('draft_id',activeDraftId);ef.append('draft_page_id',p.draftPageId);ef.append('editable_file',file,file.name);
      const savedEditable=await postCompose(ef,180000);renderSavedEditable(row,{id:savedEditable.editable_id,name:savedEditable.file_name||file.name,size:savedEditable.file_size||file.size});
     }
     if(newEditables.length)editableInput.value='';
     row.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Đã lưu nháp trên OneDrive · PDF và file nguồn đã được đồng bộ"))?>;row.querySelector('.page-state').className='page-state success';saved++;
    }catch(e){p.draftDirty=true;const detail=(e&&e.message)?e.message:String(e||<?=json_encode(qltk_t("Lỗi không xác định"))?>);row.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Lỗi lưu nháp: "))?>+detail;row.querySelector('.page-state').className='page-state fail';failed++;saveErrors.push('Trang '+(i+1)+': '+detail);}
    draftState.textContent=<?=json_encode(qltk_t("Đã lưu "))?>+saved+'/'+pages.length+' trang'+(failed?<?=json_encode(qltk_t(" · lỗi "))?>+failed+' — '+saveErrors.join(' | '):'')+'.';
    await yieldToBrowser();
   }
   if(!failed)draftState.textContent=<?=json_encode(qltk_t("Đã lưu bản nháp #"))?>+activeDraftId+' · '+saved+<?=json_encode(qltk_t(" trang. Bạn có thể đóng màn hình và tiếp tục sau."))?>;
   await refreshDrafts();
  }catch(e){failed++;draftState.textContent=<?=json_encode(qltk_t("Không lưu được bản nháp: "))?>+e.message;}
  finally{draftBusy=false;saveDraftButton.disabled=pages.length===0;addButton.disabled=false;lockDraftScope();refreshOverall();}
  return failed===0;
 }
 async function openDraft(draftId){
  if(pages.length&&!confirm(<?=json_encode(qltk_t("Mở bản nháp sẽ thay thế danh sách bản vẽ đang hiển thị. Bạn đã lưu các thay đổi hiện tại chưa?"))?>))return;
  const fd=new FormData();fd.append('action','load_draft');fd.append('csrf',csrf);fd.append('draft_id',draftId);
  draftState.textContent=<?=json_encode(qltk_t("Đang mở bản nháp…"))?>;
  try{
   const result=await postCompose(fd);const d=result.draft;activeDraftId=Number(d.id);
   if(Number(d.update_document_id||0)>0){updateDocumentId=Number(d.update_document_id);lockedTitle=String(d.update_document_title||'');}
   else{updateDocumentId=0;lockedTitle='';}
   const scopeType=document.getElementById('scope_type');if(scopeType){scopeType.value=d.scope_type||'design';updateScopeFields();}
   ['area_id','building_id','discipline_id','stage_id','consultant_id','contract_package_id','contractor_id'].forEach(k=>{const el=document.getElementById(k);if(el)el.value=String(d[k]||0);});
   const pkg=document.getElementById('contract_package_id');if(pkg){const opt=pkg.options[pkg.selectedIndex],assigned=Number(opt&&opt.dataset.contractor||0),ct=document.getElementById('contractor_id');if(assigned){ct.value=String(assigned);ct.disabled=true;}else{ct.disabled=false;}}
   rows.innerHTML='';pages.splice(0,pages.length);
   const groups={},existingByGroup={};
   result.pages.forEach(function(page){const targetId=Number(page.update_document_id||0);if(targetId>0&&!updateDocuments.some(function(d){return Number(d.id)===targetId;}))updateDocuments.push({id:targetId,title:String(page.update_document_title||page.short_title||''),revision:String(page.update_document_revision||'CURRENT')});});
   result.pages.forEach((page,index)=>{
    let sourceMeta=groups[page.source_group_key];
    if(!sourceMeta){sourceMeta={key:page.source_group_key,name:page.source_pdf_name||page.source_name||page.original_page_name,pageNo:Number(page.source_page_no),pageCount:Number(page.source_page_count),sourceIndex:index,sourceFile:null,sourceUploaded:false,draftSourceSaved:!!page.source_item_id,sourceSha256:page.source_file_sha256||'',sourceItemId:page.source_item_id||'',splitPages:!Boolean(Number(page.is_whole_pdf||0)),pageNos:new Set()};groups[page.source_group_key]=sourceMeta;existingByGroup[page.source_group_key]=[];}
    sourceMeta.pageNos.add(Number(page.source_page_no));
    const wholePdf=!!Number(page.is_whole_pdf||0);const row=addRow(null,wholePdf?(page.source_pdf_name||page.source_name||page.original_page_name)+<?=json_encode(qltk_t(" · PDF nguyên bộ ("))?>+page.source_page_count+' trang)':(page.source_pdf_name||page.source_name||page.original_page_name)+' · trang '+page.source_page_no+'/'+page.source_page_count,{key:page.source_group_key,name:page.source_pdf_name||page.source_name||page.original_page_name,pageNo:Number(page.source_page_no),pageCount:Number(page.source_page_count),wholePdf:wholePdf,sourceIndex:index,sourceMeta:sourceMeta});
    if(page.thumbnail_url){const thumbImg=document.createElement('img');thumbImg.src=page.thumbnail_url;thumbImg.alt=<?=json_encode(qltk_t("Xem trước trang "))?>+page.source_page_no;thumbImg.loading='lazy';row.querySelector('.thumb').replaceChildren(thumbImg);}
    const p=pages[pages.length-1];p.draftPageId=Number(page.id);
    if(!p.draftSaved&&!p.uploaded){
     const recoverPage=document.createElement('label');recoverPage.className='wide';recoverPage.textContent=<?=json_encode(qltk_t("Bổ sung PDF trang đã tách (chưa lưu thành công)"))?>;
     const pageInput=document.createElement('input');pageInput.type='file';pageInput.accept='application/pdf,.pdf';pageInput.className='page-pdf-recover';
     pageInput.addEventListener('change',function(){p.file=pageInput.files&&pageInput.files[0]?pageInput.files[0]:null;p.originalPageName=p.file?p.file.name:p.originalPageName;p.draftDirty=true;});
     recoverPage.appendChild(pageInput);row.querySelector('.page-fields').appendChild(recoverPage);
    }p.draftSaved=!!page.page_onedrive_item_id;p.draftDirty=false;p.uploaded=page.status==='submitted';p.originalPageName=page.original_page_name||'';p.title=page.short_title||'';p.description=page.description||'';p.changeNote=page.change_note||'';
    row.querySelector('.ptitle').value=p.title;row.querySelector('.pdesc').value=p.description;row.querySelector('.pchange').value=p.changeNote;if(Number(page.update_document_id||0)){p.updateDocumentId=Number(page.update_document_id);if(row.querySelector('.ptarget'))row.querySelector('.ptarget').value=String(p.updateDocumentId);}
    row.querySelector('.page-state').textContent=p.uploaded?<?=json_encode(qltk_t("Đã gửi vào hàng đợi duyệt"))?>:(!p.draftSaved?<?=json_encode(qltk_t("Thiếu PDF trang · cần bổ sung file đã tách"))?>:(!sourceMeta.draftSourceSaved?<?=json_encode(qltk_t("Thiếu PDF gốc · cần bổ sung trước khi gửi"))?>:<?=json_encode(qltk_t("Đã lưu nháp trên OneDrive · PDF sẵn sàng"))?>));if(p.uploaded){row.querySelector('.page-state').className='page-state success';row.querySelectorAll('input,textarea').forEach(el=>el.disabled=true);}
    if(page.editables&&page.editables.length){page.editables.forEach(x=>renderSavedEditable(row,{id:x.id,name:x.original_filename,size:x.file_size,url:x.onedrive_url,allowRemove:!p.uploaded}));}
    existingByGroup[page.source_group_key].push({pageNo:Number(page.source_page_no),row:row});
   });
   Object.keys(groups).forEach(groupKey=>{
    const meta=groups[groupKey],first=existingByGroup[groupKey][0];if(!first)return;
    const control=document.createElement('label');control.className='source-recover-block scrollnote';control.textContent=<?=json_encode(qltk_t("PDF nguồn: "))?>+meta.name+' · '+meta.pageCount+' trang';
    const picker=document.createElement('input');picker.type='file';picker.accept='application/pdf,.pdf';picker.className='source-recover-input';
    picker.addEventListener('change',async function(){
     const file=picker.files&&picker.files[0];if(!file)return;
     try{
      draftState.textContent=<?=json_encode(qltk_t("Đang đối chiếu PDF nguồn…"))?>;
      const bytes=await file.arrayBuffer(),pdf=await PDFLib.PDFDocument.load(bytes),count=pdf.getPageCount();
      if(count!==meta.pageCount)throw new Error(<?=json_encode(qltk_t("Số trang không khớp PDF nguồn trong bản nháp."))?>);
      if(meta.sourceItemId){
       const verify=new FormData();verify.append('action','verify_draft_source');verify.append('csrf',csrf);verify.append('draft_id',activeDraftId);verify.append('source_group_key',groupKey);verify.append('page_count',count);verify.append('source_pdf',file,file.name);await postCompose(verify);
      }else{
       const saveSource=new FormData();saveSource.append('action','save_draft_source');saveSource.append('csrf',csrf);saveSource.append('draft_id',activeDraftId);saveSource.append('source_group_key',groupKey);saveSource.append('source_name',meta.name);saveSource.append('page_count',count);saveSource.append('source_pdf',file,file.name);await postCompose(saveSource);
      }
      meta.sourceFile=file;meta.draftSourceSaved=true;meta.sourceItemId='saved';
      if(!meta.splitPages){
       const wholeIndex=pages.findIndex(p=>p.bundleKey===groupKey&&p.wholePdf);
       if(wholeIndex>=0){const wholePage=pages[wholeIndex];wholePage.file=file;wholePage.originalPageName=file.name;if(!wholePage.draftSaved)wholePage.draftDirty=true;wholePage.sourceMeta.sourceFile=file;wholePage.sourceMeta.draftSourceSaved=true;const wholeRow=rows.querySelector('[data-index="'+wholeIndex+'"]');wholeRow.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Đã đối chiếu PDF nguyên bộ · nhấn Lưu bản nháp để lưu lại PDF"))?>;}
       draftState.textContent=<?=json_encode(qltk_t("Đã đối chiếu PDF nguyên bộ ("))?>+count+<?=json_encode(qltk_t(" trang). Nhấn Lưu bản nháp để lưu lại PDF nếu cần."))?>;saveDraftButton.disabled=false;refreshOverall();return;
      }
      // Add missing page rows before attempting optional PDF.js thumbnails.
      // PDF.js may be unavailable/blocked by CDN; that must never prevent page recovery.
      let thumbDoc=null,addedCount=0;
      try{if(window.pdfjsLib)thumbDoc=await pdfjsLib.getDocument({data:bytes.slice(0)}).promise;}catch(thumbnailInitError){console.warn('PDF.js thumbnail init failed',thumbnailInitError);}
      for(let pn=1;pn<=count;pn++){
       let existing=pages.findIndex(p=>p.bundleKey===groupKey&&Number(p.pageNo)===pn);
       if(existing<0){
        const one=await PDFLib.PDFDocument.create();const copied=await one.copyPages(pdf,[pn-1]);one.addPage(copied[0]);const out=await one.save();
        const base=file.name.replace(/\.pdf$/i,'');const pageFile=new File([out],base+'_trang_'+String(pn).padStart(3,'0')+'.pdf',{type:'application/pdf'});
        const row=addRow(pageFile,file.name+' · trang '+pn+'/'+count,{key:groupKey,name:meta.name,pageNo:pn,pageCount:count,sourceIndex:meta.sourceIndex,sourceMeta:meta});
        const p=pages[pages.length-1];p.originalPageName=pageFile.name;p.draftSaved=false;p.draftDirty=true;meta.pageNos.add(pn);addedCount++;
        existing=pages.length-1;
       }
       const row=rows.querySelector('[data-index="'+existing+'"]');
       if(thumbDoc){try{const page=await thumbDoc.getPage(pn),base=page.getViewport({scale:1}),scale=Math.min(.18,110/base.width,150/base.height),vp=page.getViewport({scale:Math.max(.04,scale)}),canvas=document.createElement('canvas');canvas.width=Math.ceil(vp.width);canvas.height=Math.ceil(vp.height);const ctx=canvas.getContext('2d',{alpha:false});if(ctx){await page.render({canvasContext:ctx,viewport:vp}).promise;const box=row.querySelector('.thumb');box.innerHTML='';box.appendChild(canvas);}page.cleanup();}catch(thumbnailError){}}
      }
      const groupRows=Array.from(rows.querySelectorAll('.page-row')).filter(r=>pages[Number(r.dataset.index)]&&pages[Number(r.dataset.index)].bundleKey===groupKey).sort((a,b)=>Number(pages[Number(a.dataset.index)].pageNo)-Number(pages[Number(b.dataset.index)].pageNo));
      groupRows.forEach(r=>rows.appendChild(r));
      if(thumbDoc){try{thumbDoc.destroy();}catch(e){}}
      first.row.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Đã đối chiếu PDF nguồn · thumbnail đã khôi phục"))?>;draftState.textContent=<?=json_encode(qltk_t("Đã khôi phục thumbnail cho "))?>+count+<?=json_encode(qltk_t(" trang; bổ sung "))?>+addedCount+<?=json_encode(qltk_t(" trang còn thiếu. Nhấn Lưu bản nháp để lưu các trang mới."))?>;
      saveDraftButton.disabled=false;refreshOverall();
     }catch(e){draftState.textContent=<?=json_encode(qltk_t("Không thể khôi phục PDF nguồn: "))?>+e.message;picker.value='';}
    });
    picker.setAttribute('aria-label',<?=json_encode(qltk_t("Chọn PDF nguồn "))?>+meta.name);control.appendChild(picker);if(draftRecovery)draftRecovery.appendChild(control);
   });
   lockDraftScope();saveDraftButton.disabled=!pages.length;send.disabled=!pages.length;refreshOverall();if(draftRecovery&&draftRecovery.children.length){draftRecovery.hidden=false;draftRecovery.insertAdjacentHTML('afterbegin','<b>'+<?=json_encode(qltk_t('Khôi phục PDF nguồn cho bản nháp #'))?>+activeDraftId+'</b><p class="scrollnote"><?=htmlspecialchars(qltk_t('Chọn PDF tương ứng từng nguồn để khôi phục ảnh xem trước và tự bổ sung những trang còn thiếu.'),ENT_QUOTES,'UTF-8')?></p>');}draftState.textContent=<?=json_encode(qltk_t("Đã mở bản nháp #"))?>+activeDraftId+<?=json_encode(qltk_t(". Chọn PDF nguồn tại khu vực Bản nháp đang soạn để khôi phục thumbnail hoặc bổ sung trang còn thiếu."))?>;
  }catch(e){draftState.textContent=<?=json_encode(qltk_t("Không mở được bản nháp: "))?>+e.message;}
 }
 saveDraftButton.addEventListener('click',saveDraftAll);
 draftList.addEventListener('click',async function(e){
  const open=e.target.closest('.open-draft');if(open){openDraft(Number(open.dataset.id));return;}
  const recover=e.target.closest('.recover-draft');if(recover){const id=Number(recover.dataset.id);if(activeDraftId===id&&draftRecovery){const picker=draftRecovery.querySelector('input[type="file"]');if(picker){picker.click();return;}}await openDraft(id);if(activeDraftId===id&&draftRecovery){draftRecovery.scrollIntoView({behavior:'smooth',block:'center'});draftState.textContent=<?=json_encode(qltk_t("Đã mở bản nháp. Chọn PDF nguồn tương ứng trong khu vực khôi phục ngay bên dưới danh sách bản nháp."))?>;}return;}
  const del=e.target.closest('.delete-draft');if(!del)return;
  const id=Number(del.dataset.id);const item=del.closest('.draft-item');const small=item?item.querySelector('small'):null;
  if(!confirm(<?=json_encode(qltk_t("Xóa bản nháp #"))?>+id+'?\n\n'+<?=json_encode(qltk_t('QLTK sẽ xóa các PDF trang, PDF nguồn và file editable còn nằm trong khu vực 0. BẢN NHÁP trên OneDrive. Các trang đã gửi duyệt và file đã chuyển sang hồ sơ chính thức sẽ được giữ nguyên. Không thể hoàn tác.'))?>))return;
  del.disabled=true;del.textContent=<?=json_encode(qltk_t("Đang xóa…"))?>;
  try{const fd=new FormData();fd.append('action','delete_draft');fd.append('csrf',csrf);fd.append('draft_id',id);const result=await postCompose(fd);
   if(activeDraftId===id){activeDraftId=0;rows.innerHTML='';pages.splice(0,pages.length);lockDraftScope();saveDraftButton.disabled=true;send.disabled=true;}
   draftState.textContent=<?=json_encode(qltk_t("Đã xóa bản nháp #"))?>+id+<?=json_encode(qltk_t(" và "))?>+Number(result.deleted_files||0)+<?=json_encode(qltk_t(" tệp OneDrive."))?>;await refreshDrafts();
  }catch(err){draftState.textContent=<?=json_encode(qltk_t("Chưa xóa hết bản nháp: "))?>+err.message+<?=json_encode(qltk_t(" Bạn có thể thử xóa lại để tiếp tục dọn các tệp còn lại."))?>;del.disabled=false;del.textContent=<?=json_encode(qltk_t("Thử xóa lại"))?>;}
 });
 function yieldToBrowser(){return new Promise(resolve=>requestAnimationFrame(()=>setTimeout(resolve,0)));}
 function setProgress(percent,step){const wrap=document.getElementById('progressWrap'),fill=document.getElementById('progressFill'),stepEl=document.getElementById('progressStep'),countEl=document.getElementById('progressCount');wrap.hidden=false;fill.style.width=Math.max(0,Math.min(100,percent))+'%';stepEl.textContent=step;countEl.textContent=Math.round(percent)+'%';}
 addButton.addEventListener('click',function(){if(!input.disabled&&!addButton.disabled)input.click();});
 input.addEventListener('change',async function(){
  const files=Array.from(input.files||[]);input.value='';if(!files.length)return;
  send.disabled=true;overall.textContent='';processing.textContent='';
  const progressWrap=document.getElementById('progressWrap');progressWrap.hidden=true;
  if(!window.PDFLib){processing.textContent=<?=json_encode(qltk_t("Không tải được thư viện tách PDF. Kiểm tra kết nối Internet rồi tải lại trang."))?>;return;}
  input.disabled=true;addButton.disabled=true;
  try{
   let totalPages=0;
   for(let fi=0;fi<files.length;fi++){
    const source=files[fi];const sourceIndex=pages.length;processing.textContent=<?=json_encode(qltk_t("Đang đọc cấu trúc "))?>+source.name+' ('+(fi+1)+'/'+files.length+')…';
    setProgress((fi/files.length)*10,<?=json_encode(qltk_t("Đang đọc PDF"))?>);
    const bytes=await source.arrayBuffer();
    source.__qltkPdfBytes=bytes;
    const pdf=await PDFLib.PDFDocument.load(bytes);
    const count=pdf.getPageCount();
    if(count>200)throw new Error(source.name+<?=json_encode(qltk_t(" có hơn 200 trang; hãy chia thành các phần nhỏ hơn."))?>);
    if(count<1)throw new Error(source.name+<?=json_encode(qltk_t(" không có trang PDF hợp lệ."))?>);
    totalPages+=count;
    const bundleKey=source.__qltkBundleKey||(source.__qltkBundleKey=(window.crypto&&crypto.randomUUID?crypto.randomUUID():('xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,function(ch){const r=Math.random()*16|0;return(ch==='x'?r:(r&3|8)).toString(16)}))));
    const sourceMeta={key:bundleKey,name:source.name,pageNo:0,pageCount:count,sourceIndex:sourceIndex,sourceFile:source,sourceUploaded:false,splitPages:splitPdfPages.checked};
    if(!splitPdfPages.checked){
     processing.textContent=<?=json_encode(qltk_t("Đang giữ nguyên PDF "))?>+source.name+' ('+count+' trang)…';setProgress(10+(((fi+1)/files.length)*65),<?=json_encode(qltk_t("Đang chuẩn bị PDF nguyên bộ"))?>);
     const row=addRow(source,source.name+<?=json_encode(qltk_t(" · PDF nguyên bộ ("))?>+count+' trang)',{key:bundleKey,name:source.name,pageNo:1,pageCount:count,wholePdf:true,sourceIndex:sourceIndex,sourceMeta:sourceMeta});
     const p=pages[pages.length-1];p.originalPageName=source.name;p.draftSaved=false;p.draftDirty=true;
     row.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Sẵn sàng · giữ nguyên toàn bộ PDF"))?>;await yieldToBrowser();continue;
    }
    for(let p=0;p<count;p++){
     processing.textContent=<?=json_encode(qltk_t("Đang tách "))?>+source.name+' · trang '+(p+1)+'/'+count+'…';
     setProgress(10+(((fi+(p+1)/count)/files.length)*65),<?=json_encode(qltk_t("Đang tách trang "))?>+(p+1)+'/'+count);
     const one=await PDFLib.PDFDocument.create();
     const copied=await one.copyPages(pdf,[p]);one.addPage(copied[0]);
     const out=await one.save();
     const base=source.name.replace(/\.pdf$/i,'');
     const pageFile=new File([out],base+'_trang_'+String(p+1).padStart(3,'0')+'.pdf',{type:'application/pdf'});
     sourceMeta.pageNo=p+1;
     const row=addRow(pageFile,source.name+' · trang '+(p+1)+'/'+count,sourceMeta);
     row.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Đã tách PDF · đang tạo ảnh xem trước"))?>;
     await yieldToBrowser();
    }
   }
   send.disabled=pages.length===0;
   processing.textContent=<?=json_encode(qltk_t("Đã tách "))?>+pages.length+<?=json_encode(qltk_t(" trang. Đang tạo ảnh xem trước độ phân giải thấp; bạn có thể bắt đầu nhập tên bản vẽ."))?>;
   await yieldToBrowser();
   let rendered=0;
   for(let fi=0;fi<files.length;fi++){
    let thumbPdf=null;
    try{thumbPdf=await pdfjsLib.getDocument({data:files[fi].__qltkPdfBytes.slice(0)}).promise;}catch(e){/* Không để lỗi thumbnail chặn việc tiếp nhận PDF */ }
    const sourceIndex=pages.findIndex(p=>p.sourceMeta&&p.sourceMeta.sourceFile===files[fi]);
    const matching=Array.from(rows.querySelectorAll('.page-row')).filter(row=>pages[Number(row.dataset.index)].sourceIndex===sourceIndex);
    if(!thumbPdf){
     for(let p=0;p<matching.length;p++){matching[p].querySelector('.page-state').textContent=<?=json_encode(qltk_t("Sẵn sàng · không tạo được ảnh xem trước"))?>;rendered++;setProgress(75+(rendered/Math.max(pages.length,1))*25,<?=json_encode(qltk_t("Đang hoàn tất "))?>+rendered+'/'+pages.length);await yieldToBrowser();}
     continue;
    }
    for(let p=0;p<matching.length;p++){
     const row=matching[p];
     try{
      const page=await thumbPdf.getPage(p+1);
      const baseViewport=page.getViewport({scale:1});
      const scale=Math.min(.18,110/baseViewport.width,150/baseViewport.height);
      const viewport=page.getViewport({scale:Math.max(.04,scale)});
      const canvas=document.createElement('canvas');canvas.width=Math.max(1,Math.ceil(viewport.width));canvas.height=Math.max(1,Math.ceil(viewport.height));
      const context=canvas.getContext('2d',{alpha:false});
      if(context){await page.render({canvasContext:context,viewport}).promise;const thumb=row.querySelector('.thumb');thumb.innerHTML='';thumb.appendChild(canvas);}
      page.cleanup();
     }catch(e){/* Ảnh xem trước là tùy chọn; PDF trang vẫn dùng được */}
     row.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Sẵn sàng · trang PDF đã tách"))?>;
     rendered++;
     setProgress(75+(rendered/Math.max(pages.length,1))*25,<?=json_encode(qltk_t("Đang tạo ảnh xem trước "))?>+rendered+'/'+pages.length);
     await yieldToBrowser();
    }
    try{thumbPdf.destroy();}catch(e){}
   }
   processing.textContent=<?=json_encode(qltk_t("Hoàn tất: "))?>+pages.length+<?=json_encode(qltk_t(" trang PDF đã sẵn sàng. QLTK đang tự lưu bản nháp lên OneDrive…"))?>;
   setProgress(100,<?=json_encode(qltk_t("Hoàn tất xử lý PDF"))?>);
   if(pages.length){
    const autoSaved=await saveDraftAll();
    if(autoSaved)processing.textContent=<?=json_encode(qltk_t("Đã tự động lưu bản nháp #"))?>+activeDraftId+' · '+pages.length+<?=json_encode(qltk_t(" trang PDF và PDF nguồn đã được đồng bộ. Bạn có thể tiếp tục nhập tên, mô tả và file nguồn."))?>;
    else processing.textContent=<?=json_encode(qltk_t("PDF đã được xử lý nhưng bản nháp chưa lưu đủ. Kiểm tra thông báo ở mục Bản nháp đang soạn và thử lưu lại."))?>;
   }
  }catch(e){
   processing.textContent=<?=json_encode(qltk_t("Không xử lý được PDF: "))?>+e.message;
   send.disabled=pages.length===0;
  }finally{input.disabled=false;addButton.disabled=false;}
 });
 rows.addEventListener('input',function(e){const row=e.target.closest('.page-row');if(!row)return;const p=pages[Number(row.dataset.index)];if(!p)return;p.title=row.querySelector('.ptitle').value;p.description=row.querySelector('.pdesc').value;p.changeNote=row.querySelector('.pchange').value;p.draftDirty=true;});
 rows.addEventListener('change',function(e){if(!e.target.matches('.editable-input'))return;const row=e.target.closest('.page-row');if(row){const p=pages[Number(row.dataset.index)];if(p)p.draftDirty=true;}});
 let uploadBusy=false,batchRunning=false;
 function counts(){let done=0,failed=0,pending=0,uncertain=0;pages.forEach(p=>{if(p.uploaded)done++;else if(p.uncertain)uncertain++;else if(p.failed)failed++;else pending++;});return {done,failed,pending,uncertain,total:pages.length};}
 function refreshOverall(){
  const c=counts();
  if(uploadBusy||batchRunning){send.textContent=<?=json_encode(qltk_t("Đang tải lên…"))?>;send.disabled=true;overall.textContent=<?=json_encode(qltk_t("Đã gửi "))?>+c.done+'/'+c.total+<?=json_encode(qltk_t(" bản vẽ · còn "))?>+(c.pending+c.failed+c.uncertain)+<?=json_encode(qltk_t(" bản vẽ"))?>;return;}
  if(c.total&&c.done===c.total){send.textContent=updateDocumentId?<?=json_encode(qltk_t("Đã gửi bản cập nhật"))?>:<?=json_encode(qltk_t("Đã gửi tất cả bản vẽ"))?>;send.disabled=true;overall.textContent=<?=json_encode(qltk_t("Hoàn tất "))?>+c.done+'/'+c.total+<?=json_encode(qltk_t(" bản vẽ. Các PDF và file editable đã được tiếp nhận."))?>;return;}
  if(c.uncertain){send.textContent=<?=json_encode(qltk_t("Cần kiểm tra trạng thái"))?>;send.disabled=true;overall.textContent=<?=json_encode(qltk_t("Đã gửi "))?>+c.done+'/'+c.total+' · '+c.uncertain+<?=json_encode(qltk_t(" trang chưa rõ kết quả. Hãy kiểm tra trạng thái từng trang; QLTK đang khóa gửi lại để tránh trùng."))?>;return;}
  if(c.failed){send.textContent=<?=json_encode(qltk_t("Trình duyệt tổng (có hồ sơ lỗi)"))?>;overall.textContent=<?=json_encode(qltk_t("Đã gửi "))?>+c.done+'/'+c.total+<?=json_encode(qltk_t(" · lỗi "))?>+c.failed+<?=json_encode(qltk_t(" · chưa gửi "))?>+c.pending;}
  else{send.textContent='Trình duyệt tổng';overall.textContent=c.done?<?=json_encode(qltk_t("Đã gửi "))?>+c.done+'/'+c.total+<?=json_encode(qltk_t(" · còn "))?>+c.pending+<?=json_encode(qltk_t(" bản vẽ"))?>:<?=json_encode(qltk_t("Sẵn sàng gửi "))?>+c.total+<?=json_encode(qltk_t(" bản vẽ"))?>;}
  send.disabled=c.total===0||(c.pending===0&&c.failed===0);
 }
 async function reconcileLegacyPage(p){
  const fd=new FormData();fd.append('action','reconcile_upload_page');fd.append('csrf',csrf);fd.append('submission_group_key',p.bundleKey);fd.append('submission_page_no',String(p.pageNo));
  return await postCompose(fd,20000);
 }
 function isAmbiguousUploadError(e){
  const m=String(e&&e.message||e);
  return /Failed to fetch|Quá thời gian|Network is unreachable|Could not resolve host|Failed to connect|timed? out|HTTP 5\d\d|Microsoft Graph.*(kết nối|connect|resolve|network|timeout)|không thể yêu cầu Microsoft/i.test(m);
 }
 function markPageUploaded(p,row,result){
  const state=row.querySelector('.page-state');
  state.textContent=<?=json_encode(qltk_t("Đã gửi "))?>+result.revision+' · '+result.file_name+(result.editable_count?' · '+result.editable_count+<?=json_encode(qltk_t(" file nguồn"))?>:'');
  state.className='page-state success';p.uploaded=true;p.failed=false;p.uncertain=false;
  if(p.sourceMeta)p.sourceMeta.sourceUploaded=true;
  row.querySelectorAll('input,textarea').forEach(el=>el.disabled=true);
  row.querySelector('.retry-one').hidden=true;
 }
 async function waitForLegacyPage(p,tries){
  let state=null;
  for(let n=0;n<tries;n++){state=await reconcileLegacyPage(p);if(state.state!=='processing')return state;await new Promise(resolve=>setTimeout(resolve,1500));}
  return state;
 }
 async function sendOne(i,fromBatch=false){
  const p=pages[i],row=rows.querySelector('[data-index="'+i+'"]'),state=row.querySelector('.page-state'),retry=row.querySelector('.retry-one');
  if(!p||p.uploaded||uploadBusy||(batchRunning&&!fromBatch))return;
  const constructionScope=document.getElementById('scope_type').value==='construction';
  // Shop Drawing must use Compose Draft so it can resolve package/contractor
  // and OneDrive folders; the legacy direct-upload endpoint is design-only.
  // For an individually retried Shop Drawing, always persist the current
  // form first. This also uploads newly selected editable files on an
  // already-open draft; draftPageId alone does not mean the row is up to date.
  if(!fromBatch){
   state.textContent=<?=json_encode(qltk_t("Đang đồng bộ PDF và file nguồn lên OneDrive…"))?>;
   const prepared=await saveDraftAll();
   if(!prepared||!p.draftPageId||!p.draftSaved){
    state.textContent=<?=json_encode(qltk_t("Chưa đồng bộ đủ bản nháp lên OneDrive. Hãy kiểm tra PDF nguồn/file đính kèm rồi thử lại."))?>;
    state.className='page-state fail';p.failed=true;retry.hidden=!!updateDocumentId;return;
   }
  }
  if(p.uncertain){
   const state=row.querySelector('.page-state'),retry=row.querySelector('.retry-one');uploadBusy=true;retry.disabled=true;state.textContent=<?=json_encode(qltk_t("Đang kiểm tra trạng thái trên máy chủ…"))?>;refreshOverall();
   try{const check=await waitForLegacyPage(p,5);if(check.state==='submitted'){markPageUploaded(p,row,check);return;}if(check.state==='processing'){state.textContent=<?=json_encode(qltk_t("Máy chủ vẫn đang xử lý. Chưa gửi lại để tránh tạo phiên bản trùng."))?>;retry.textContent=<?=json_encode(qltk_t("Kiểm tra trạng thái"))?>;return;}p.uncertain=false;p.failed=false;}
   catch(checkError){state.textContent=<?=json_encode(qltk_t("Chưa kết nối được để kiểm tra. QLTK khóa gửi lại; hãy kiểm tra lại sau."))?>;p.uncertain=true;retry.textContent=<?=json_encode(qltk_t("Kiểm tra trạng thái"))?>;return;}
   finally{uploadBusy=false;retry.disabled=false;refreshOverall();}
  }
  // A fresh submission already holds the original PDF in memory and sends it once
  // with the first page. Require a persisted source only when working in Draft mode.
  if(activeDraftId&&p.sourceMeta&&!p.sourceMeta.draftSourceSaved){state.textContent=<?=json_encode(qltk_t("Thiếu PDF nguồn gốc trong bản nháp. Hãy bổ sung PDF nguồn và lưu nháp trước khi gửi."))?>;state.className='page-state fail';p.failed=true;retry.hidden=!!updateDocumentId;return;}
  if(p.draftPageId&&!p.draftSaved){state.textContent=<?=json_encode(qltk_t("Thiếu PDF trang trên OneDrive. Hãy bổ sung PDF trang và lưu bản nháp trước khi gửi."))?>;state.className='page-state fail';p.failed=true;retry.hidden=!!updateDocumentId;return;}
  const title=row.querySelector('.ptitle').value.trim();
  if(!p.draftPageId&&!p.file){state.textContent=<?=json_encode(qltk_t("Thiếu PDF trang. Hãy chọn lại PDF hoặc mở bản nháp đã lưu."))?>;state.className='page-state fail';p.failed=true;retry.hidden=!!updateDocumentId;return;}
  if(!title){row.querySelector('.ptitle').focus();overall.textContent=<?=json_encode(qltk_t("Hãy nhập tên cho bản vẽ này trước khi gửi."))?>;return;}
  const area=document.getElementById('area_id').value,building=document.getElementById('building_id').value,discipline=document.getElementById('discipline_id').value,stage=document.getElementById('stage_id').value,consultant=document.getElementById('consultant_id').value;
  if(!updateDocumentId&&(!discipline||(!constructionScope&&(!stage||!consultant)))){overall.textContent=constructionScope?<?=json_encode(qltk_t("Hãy chọn bộ môn, gói thầu và nhà thầu thi công."))?>:<?=json_encode(qltk_t("Hãy chọn bộ môn, giai đoạn và TVTK."))?>;return;}
  uploadBusy=true;input.disabled=true;addButton.disabled=true;send.disabled=true;retry.disabled=true;retry.hidden=true;
  state.textContent=<?=json_encode(qltk_t("Đang tải lên…"))?>;state.className='page-state';refreshOverall();
  const fd=new FormData();
  if(p.draftPageId){fd.append('action','submit_draft_page');fd.append('csrf',csrf);fd.append('draft_id',activeDraftId);fd.append('draft_page_id',p.draftPageId);}
  else{
   fd.append('action','upload_page');fd.append('csrf',csrf);fd.append('project_id',projectId);fd.append('area_id',area);fd.append('building_id',building);fd.append('discipline_id',discipline);fd.append('stage_id',stage);fd.append('consultant_id',consultant);fd.append('submission_group_key',p.bundleKey);fd.append('submission_source_name',p.sourceName);fd.append('submission_page_no',p.pageNo);fd.append('submission_page_count',p.pageCount);fd.append('is_whole_pdf',p.wholePdf?'1':'0');
   if(p.sourceMeta&&!p.sourceMeta.sourceUploaded)fd.append('source_pdf',p.sourceMeta.sourceFile,p.sourceMeta.sourceFile.name);
   fd.append('short_title',title);fd.append('description',row.querySelector('.pdesc').value);fd.append('change_note',row.querySelector('.pchange').value);fd.append('page_file',p.file,p.file.name);
   Array.from(row.querySelector('.editable-input').files||[]).forEach(file=>fd.append('editable_files[]',file,file.name));
  }
  let result=null,lastError=null;
  try{
   for(let attempt=1;attempt<=2;attempt++){
    try{result=await postCompose(fd,840000);lastError=null;break;}
    catch(e){lastError=e;if(attempt>=2||!/HTTP 303\b/.test(String(e&&e.message||'')))break;state.textContent=<?=json_encode(qltk_t("Microsoft Graph chuyển hướng tạm thời · QLTK đang thử lại lần 2…"))?>;await new Promise(resolve=>setTimeout(resolve,1000));}
   }
   if(lastError)throw lastError;
   markPageUploaded(p,row,result);
  }catch(e){
   let recovered=false;
   if(!p.draftPageId&&isAmbiguousUploadError(e)){
    try{
     state.textContent=<?=json_encode(qltk_t("Mạng gián đoạn · QLTK đang kiểm tra máy chủ đã tiếp nhận trang này chưa…"))?>;
     const check=await waitForLegacyPage(p,6);
     if(check.state==='submitted'){markPageUploaded(p,row,check);recovered=true;}
     else if(check.state==='processing'){p.uncertain=true;p.failed=false;state.textContent=<?=json_encode(qltk_t("Máy chủ vẫn đang xử lý. QLTK chưa gửi lại để tránh trùng."))?>;state.className='page-state fail';retry.textContent=<?=json_encode(qltk_t("Kiểm tra trạng thái"))?>;retry.hidden=!!updateDocumentId;recovered=true;}
     else{
      state.textContent=<?=json_encode(qltk_t("Máy chủ xác nhận chưa ghi nhận · QLTK tự thử gửi lại một lần…"))?>;
      try{result=await postCompose(fd,840000);markPageUploaded(p,row,result);recovered=true;}
      catch(retryError){
       const finalCheck=await waitForLegacyPage(p,6);
       if(finalCheck.state==='submitted'){markPageUploaded(p,row,finalCheck);recovered=true;}
       else if(finalCheck.state==='processing'){p.uncertain=true;p.failed=false;state.textContent=<?=json_encode(qltk_t("Lượt gửi lại vẫn đang được máy chủ xử lý. QLTK khóa gửi tiếp để tránh trùng."))?>;state.className='page-state fail';retry.textContent=<?=json_encode(qltk_t("Kiểm tra trạng thái"))?>;retry.hidden=!!updateDocumentId;recovered=true;}
       else lastError=retryError;
      }
     }
    }catch(reconcileError){p.uncertain=true;p.failed=false;state.textContent=<?=json_encode(qltk_t("Không xác định được kết quả lưu. QLTK khóa gửi lại để tránh tạo phiên bản trùng; hãy kiểm tra trạng thái sau."))?>;state.className='page-state fail';retry.textContent=<?=json_encode(qltk_t("Kiểm tra trạng thái"))?>;retry.hidden=!!updateDocumentId;recovered=true;}
   }
   if(!recovered){state.textContent=<?=json_encode(qltk_t("Chưa gửi: "))?>+(lastError?lastError.message:e.message);state.className='page-state fail';p.failed=true;retry.textContent=<?=json_encode(qltk_t("Thử lại bản vẽ này"))?>;retry.hidden=!!updateDocumentId;retry.disabled=false;}

  }finally{
   uploadBusy=false;input.disabled=false;addButton.disabled=false;retry.disabled=false;refreshOverall();
  }
 }
 send.addEventListener('click',async function(){
  if(uploadBusy||batchRunning)return;
  const selected=Array.from(rows.querySelectorAll('.page-row')).filter(row=>{const p=pages[Number(row.dataset.index)];return p&&!p.uploaded;});
  if(!selected.length){overall.textContent=<?=json_encode(qltk_t("Không có hồ sơ nào cần trình duyệt."))?>;return;}
  const missing=selected.find(row=>!row.querySelector('.ptitle').value.trim());
  if(missing){missing.querySelector('.ptitle').focus();overall.textContent=<?=json_encode(qltk_t("Còn bản vẽ được chọn chưa nhập tên. Hãy bổ sung trước khi gửi."))?>;return;}
  const discipline=document.getElementById('discipline_id').value,stage=document.getElementById('stage_id').value,consultant=document.getElementById('consultant_id').value,constructionScope=document.getElementById('scope_type').value==='construction';
  if(!updateDocumentId&&(!discipline||(!constructionScope&&(!stage||!consultant)))){overall.textContent=constructionScope?<?=json_encode(qltk_t("Hãy chọn bộ môn, gói thầu và nhà thầu thi công."))?>:<?=json_encode(qltk_t("Hãy chọn bộ môn, giai đoạn và TVTK."))?>;return;}
  // Keep the duplicate guard, then submit each checked page through the exact
  // same sendOne() path used by its individual button (including HTTP 303 retry).
  const seenDraftIds=new Set(),seenSourcePages=new Set(),seenUpdateDocuments=new Set();
  for(const row of selected){
   const p=pages[Number(row.dataset.index)];
   if(updateDocumentId){const targetId=Number(p&&p.updateDocumentId||0);if(!targetId){overall.textContent=<?=json_encode(qltk_t("Đã dừng: có PDF chưa được gán cho bản vẽ CURRENT đích."))?>;return;}if(seenUpdateDocuments.has(targetId)){overall.textContent=<?=json_encode(qltk_t("Đã dừng: một bản vẽ CURRENT đang được gán cho nhiều PDF trong cùng đợt. Mỗi bản vẽ chỉ nhận một PDF mỗi đợt."))?>;return;}seenUpdateDocuments.add(targetId);}
   if(p.draftPageId){if(seenDraftIds.has(Number(p.draftPageId))){overall.textContent=<?=json_encode(qltk_t("Đã dừng: nhiều dòng đang trỏ tới cùng một trang bản nháp. Hãy tải lại bản nháp sau khi cập nhật QLTK."))?>;return;}seenDraftIds.add(Number(p.draftPageId));}
   const sourcePage=String(p.bundleKey)+'|'+String(p.pageNo);
   if(seenSourcePages.has(sourcePage)){overall.textContent=<?=json_encode(qltk_t("Đã dừng: PDF nguồn có số trang bị lặp trong danh sách. Chưa có hồ sơ nào được gửi."))?>;return;}
   seenSourcePages.add(sourcePage);
  }
  // Persist every design and Shop Drawing submission as a draft first.
  // PDFs use direct/chunked OneDrive upload; CAD/editable files are uploaded
  // separately, so large source PDFs never share one oversized PHP request.
  {
   overall.textContent=<?=json_encode(qltk_t("Đang lưu PDF và các file nguồn lên OneDrive trước khi gửi…"))?>;
   const prepared=await saveDraftAll();
   if(!prepared){
    overall.textContent=<?=json_encode(qltk_t("Chưa gửi: bản nháp chưa đồng bộ đủ. Kiểm tra thông báo lưu nháp và bổ sung PDF nguồn nếu được yêu cầu."))?>;
    return;
   }
   const notReady=selected.find(row=>{const p=pages[Number(row.dataset.index)];return !p||!p.draftPageId||!p.draftSaved||!p.sourceMeta||!p.sourceMeta.draftSourceSaved;});
   if(notReady){
    const p=pages[Number(notReady.dataset.index)];
    overall.textContent=<?=json_encode(qltk_t("Chưa gửi: "))?>+(p&&p.sourceMeta&&!p.sourceMeta.draftSourceSaved?<?=json_encode(qltk_t("PDF nguồn gốc chưa được lưu trong bản nháp."))?>:<?=json_encode(qltk_t("PDF trang chưa được lưu trong bản nháp."))?>);
    return;
   }
  }
  batchRunning=true;input.disabled=true;addButton.disabled=true;send.disabled=true;
  let sentThisRun=0;
  try{
   for(let n=0;n<selected.length;n++){
    const row=selected[n],i=Number(row.dataset.index);
    if(pages[i]&&pages[i].uploaded)continue;
    overall.textContent=<?=json_encode(qltk_t("Đang gửi trang đã chọn "))?>+(n+1)+'/'+selected.length+' · '+(row.querySelector('.ptitle').value.trim());
    await sendOne(i,true);
    if(pages[i]&&pages[i].uploaded)sentThisRun++;
   }
  }catch(e){
   overall.textContent=<?=json_encode(qltk_t("Đợt gửi gặp lỗi ngoài dự kiến: "))?>+(e&&e.message?e.message:String(e))+<?=json_encode(qltk_t(". Các trang đã gửi thành công vẫn được giữ nguyên; bạn có thể gửi lại các trang còn lỗi."))?>;
  }finally{
   batchRunning=false;uploadBusy=false;input.disabled=false;addButton.disabled=false;refreshOverall();
   const c=counts();overall.textContent=<?=json_encode(qltk_t("Đợt này gửi thành công "))?>+sentThisRun+'/'+selected.length+<?=json_encode(qltk_t(" trang · tổng cộng đã gửi "))?>+c.done+'/'+c.total+<?=json_encode(qltk_t(" · còn "))?>+(c.pending+c.failed)+' trang.';
  }
 });
 rows.addEventListener('click',function(e){
  const clearLocal=e.target.closest('.clear-editable-local');if(clearLocal){e.preventDefault();e.stopPropagation();const localRow=clearLocal.closest('.page-row');if(!localRow)return;const localInput=localRow.querySelector('.editable-input');if(localInput){localInput.value='';draftState.textContent=<?=json_encode(qltk_t("Đã bỏ các file nguồn vừa chọn trên thiết bị. Các file đã lưu trên OneDrive không bị ảnh hưởng."))?>;}return;}
  const removeEditable=e.target.closest('.remove-draft-editable');if(removeEditable){e.preventDefault();e.stopPropagation();if(uploadBusy||batchRunning||draftBusy)return;const line=removeEditable.closest('.editable-saved-item'),removeRow=removeEditable.closest('.page-row');if(!line||!removeRow||!activeDraftId)return;if(!confirm(<?=json_encode(qltk_t("Bỏ file nguồn này khỏi bản nháp? File gốc trên OneDrive sẽ được giữ nguyên."))?>))return;removeEditable.disabled=true;removeEditable.textContent=<?=json_encode(qltk_t("Đang bỏ…"))?>;const fd=new FormData();fd.append('action','remove_draft_editable');fd.append('csrf',csrf);fd.append('draft_id',activeDraftId);fd.append('draft_page_id',pages[Number(removeRow.dataset.index)].draftPageId);fd.append('editable_id',removeEditable.dataset.editableId);postCompose(fd).then(function(){line.remove();removeRow.querySelector('.page-state').textContent=<?=json_encode(qltk_t("Đã bỏ file nguồn khỏi bản nháp. File gốc không bị xóa."))?>;removeRow.querySelector('.page-state').className='page-state success';}).catch(function(err){removeEditable.disabled=false;removeEditable.textContent=<?=json_encode(qltk_t("Bỏ file này"))?>;draftState.textContent=<?=json_encode(qltk_t("Không bỏ được file nguồn: "))?>+(err&&err.message?err.message:String(err));});return;}
  const cloudSource=e.target.closest('.add-cloud-editable');if(cloudSource){if(input.disabled||draftBusy){cloudStatus.textContent=<?=json_encode(qltk_t("Đợi QLTK xử lý và tự lưu PDF xong rồi hãy chọn file nguồn."))?>;return;}const row=cloudSource.closest('.page-row');if(!row)return;cloudTargetPageIndex=Number(row.dataset.index);cloudMode='editable';document.getElementById('oneDrivePickerTitle').textContent=<?=json_encode(qltk_t('Chọn file nguồn trên OneDrive'))?>;openCloudPicker();const saved=restoreCloudStack();cloudStack.splice(0,cloudStack.length,...saved);loadCloudFolder(cloudStack.length?cloudStack[cloudStack.length-1].id:'');cloudStatus.textContent=<?=json_encode(qltk_t("Chọn file nguồn cần gắn với bản vẽ này."))?>;return;}
  const retry=e.target.closest('.retry-one');if(!retry||uploadBusy||batchRunning)return;
  const row=retry.closest('.page-row');if(!row)return;
  const p=pages[Number(row.dataset.index)];if(p&&p.uncertain)retry.textContent=<?=json_encode(qltk_t("Đang kiểm tra…"))?>;
  sendOne(Number(row.dataset.index));
 });
 refreshDrafts();
 const resumeDraftId=<?=max(0,(int)($_GET['resume_draft']??0))?>;
 if(resumeDraftId>0){openDraft(resumeDraftId);}
 const area=document.getElementById('area_id'),building=document.getElementById('building_id');
 if(area&&building)area.addEventListener('change',function(){Array.from(building.options).forEach((o,i)=>{if(i===0)return;o.hidden=!!o.dataset.area&&o.dataset.area!==area.value;});if(building.selectedOptions[0]&&building.selectedOptions[0].hidden)building.value='0';});
 const stage=document.getElementById('stage_id'),discipline=document.getElementById('discipline_id'),consultant=document.getElementById('consultant_id');
 function refreshStructureChoices(){if(stage&&discipline){const ids=stageDisciplineOptions[String(stage.value)]||[];Array.from(discipline.options).forEach(function(o,i){if(i===0)return;o.hidden=ids.length>0&&ids.indexOf(Number(o.value))<0;});if(discipline.selectedOptions[0]&&discipline.selectedOptions[0].hidden)discipline.value='';}if(consultant){const a=area?Number(area.value):0,b=building?Number(building.value):0,s=stage?Number(stage.value):0,d=discipline?Number(discipline.value):0;Array.from(consultant.options).forEach(function(o,i){if(i===0)return;const rows=consultantScopeOptions[String(o.value)]||[];const match=!rows.length||rows.some(function(x){return(!x.area_id||x.area_id===a)&&(!x.building_id||x.building_id===b)&&(!x.stage_id||x.stage_id===s)&&(!x.discipline_id||x.discipline_id===d);});o.hidden=!match;});if(consultant.selectedOptions[0]&&consultant.selectedOptions[0].hidden)consultant.value='';}}
 [stage,discipline,area,building].forEach(function(el){if(el)el.addEventListener('change',refreshStructureChoices);});refreshStructureChoices();
})();
</script></body></html>
