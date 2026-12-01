<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit('Chưa cấu hình QLTK.');}
$cfg=require $cfgFile;require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/notifications_lib.php';require_once __DIR__.'/app_nav.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function uh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function ucsrf():string{if(empty($_SESSION['upload_composer_csrf']))$_SESSION['upload_composer_csrf']=bin2hex(random_bytes(32));return $_SESSION['upload_composer_csrf'];}
function u_slug(string $value):string{
 $value=trim($value);
 if(function_exists('iconv')){$converted=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value);if(is_string($converted)&&$converted!=='')$value=$converted;}
 $value=strtoupper($value);$value=preg_replace('/[^A-Z0-9]+/','-',$value);return trim((string)$value,'-')?:'NA';
}
function u_files(string $field):array{
 if(empty($_FILES[$field])||!isset($_FILES[$field]['name']))return [];
 $f=$_FILES[$field];$out=[];
 if(is_array($f['name'])){foreach($f['name'] as $i=>$name){$out[]=['name'=>$name,'type'=>$f['type'][$i]??'','tmp_name'=>$f['tmp_name'][$i]??'','error'=>$f['error'][$i]??UPLOAD_ERR_NO_FILE,'size'=>$f['size'][$i]??0];}}
 else $out[]=$f;
 return $out;
}
$userId=(int)$_SESSION['uid'];$roles=qltk_nav_roles($db);$isAdmin=$roles['admin'];
$error='';$notice=$_SESSION['upload_composer_notice']??'';unset($_SESSION['upload_composer_notice']);
$draftId=(int)($_GET['draft_id']??$_POST['draft_id']??0);
$od=qltk_od_read();
function u_can_project(PDO $db,int $userId,bool $isAdmin,int $projectId,int $disciplineId):bool{
 if($isAdmin)return true;
 $q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='specialist' AND discipline_id=? AND active=1 LIMIT 1");
 $q->execute([$userId,$projectId,$disciplineId]);return (bool)$q->fetchColumn();
}
function u_meta(PDO $db,int $projectId,int $areaId,int $buildingId,int $stageId,int $disciplineId):array{
 $p=$db->prepare('SELECT id,code,name FROM projects WHERE id=?');$p->execute([$projectId]);$project=$p->fetch();
 if(!$project)throw new RuntimeException('Không tìm thấy Project.');
 $area=[];$building=[];
 if($areaId){$q=$db->prepare('SELECT id,code,name FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$projectId]);$area=$q->fetch()?:[];if(!$area)throw new RuntimeException('Khu vực không thuộc Project đã chọn.');}
 if($buildingId){$q=$db->prepare('SELECT id,area_id,code,name FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$projectId]);$building=$q->fetch()?:[];if(!$building)throw new RuntimeException('Công trình không thuộc Project đã chọn.');if(!empty($building['area_id'])&&$areaId!==(int)$building['area_id'])throw new RuntimeException('Công trình không thuộc khu vực đã chọn.');}
 $s=$db->prepare('SELECT id,stage_code,stage_name FROM project_stages WHERE id=? AND project_id=? AND active=1');$s->execute([$stageId,$projectId]);$stage=$s->fetch();if(!$stage)throw new RuntimeException('Giai đoạn không thuộc Project hoặc chưa được kích hoạt.');
 $d=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');$d->execute([$disciplineId,$projectId]);$discipline=$d->fetch();if(!$discipline)throw new RuntimeException('Bộ môn chưa được kích hoạt cho Project.');
 return [$project,$area,$building,$stage,$discipline];
}
function u_doc_code(array $project,array $area,array $building,array $stage,array $discipline,string $consultant,string $title):string{
 $parts=[u_slug((string)$project['code'])];
 if($area)$parts[]=u_slug((string)$area['code']);
 if($building)$parts[]=u_slug((string)$building['code']);
 $parts[]=u_slug((string)$discipline['code']);$parts[]=u_slug((string)$stage['stage_code']);
 if(trim($consultant)!=='')$parts[]=u_slug($consultant);
 $parts[]=u_slug($title);
 return implode('_',$parts);
}
function u_project_folder(array $project):array{return [QLTK_ONEDRIVE_FOLDER,'01_DU_AN',qltk_od_folder_name((string)$project['code'].' - '.(string)$project['name'])];}
function u_save_draft(PDO $db,int $userId,bool $isAdmin,int $draftId,array $post,array $files,array $od):int{
 $pid=(int)($post['project_id']??0);$areaId=(int)($post['project_area_id']??0);$buildingId=(int)($post['project_building_id']??0);$stageId=(int)($post['project_stage_id']??0);$disciplineId=(int)($post['discipline_id']??0);$consultant=trim((string)($post['consultant']??''));
 if(!u_can_project($db,$userId,$isAdmin,$pid,$disciplineId))throw new RuntimeException('Bạn chưa được phân công upload cho Project/bộ môn này.');
 list($project,$area,$building,$stage,$discipline)=u_meta($db,$pid,$areaId,$buildingId,$stageId,$disciplineId);
 if(empty($od['access_token']))throw new RuntimeException('OneDrive chưa kết nối. Hãy kết nối trước khi lưu bản nháp.');
 $draft=null;
 if($draftId>0){$q=$db->prepare("SELECT * FROM document_upload_drafts WHERE id=? AND user_id=? AND status='draft'");$q->execute([$draftId,$userId]);$draft=$q->fetch();if(!$draft)throw new RuntimeException('Không tìm thấy bản nháp hoặc bản nháp không thuộc tài khoản này.');}
 if(!$draftId){$q=$db->prepare("INSERT INTO document_upload_drafts(user_id,project_id,project_area_id,project_building_id,project_stage_id,discipline_id,consultant) VALUES(?,?,?,?,?,?,?)");$q->execute([$userId,$pid,$areaId?:null,$buildingId?:null,$stageId,$disciplineId,$consultant]);$draftId=(int)$db->lastInsertId();}
 else{$q=$db->prepare("UPDATE document_upload_drafts SET project_id=?,project_area_id=?,project_building_id=?,project_stage_id=?,discipline_id=?,consultant=? WHERE id=? AND user_id=? AND status='draft'");$q->execute([$pid,$areaId?:null,$buildingId?:null,$stageId,$disciplineId,$consultant,$draftId,$userId]);}
 $draftFolder=qltk_od_ensure_folder(array_merge(u_project_folder($project),['0. BẢN NHÁP']),$od);
 // Update metadata on already staged draft items.
 $itemsQ=$db->prepare("SELECT id FROM document_upload_draft_items WHERE draft_id=? AND status='draft'");$itemsQ->execute([$draftId]);$validIds=array_map('intval',$itemsQ->fetchAll(PDO::FETCH_COLUMN));
 foreach($validIds as $id){
  $title=trim((string)($post['item_title'][$id]??''));if($title==='')continue;
  $target=(int)($post['item_target'][$id]??0);
  if($target){$check=$db->prepare('SELECT id,project_id,project_area_id,project_building_id,project_stage_id,discipline_id FROM documents WHERE id=?');$check->execute([$target]);$doc=$check->fetch();if(!$doc||(int)$doc['project_id']!==$pid||(int)$doc['discipline_id']!==$disciplineId||(int)$doc['project_stage_id']!==$stageId||(int)($doc['project_area_id']??0)!==$areaId||(int)($doc['project_building_id']??0)!==$buildingId)throw new RuntimeException('Bản vẽ cập nhật phải thuộc đúng Project/khu vực/công trình/bộ môn/giai đoạn đã chọn.');}
  $up=$db->prepare('UPDATE document_upload_draft_items SET target_document_id=?,short_title=?,description=?,change_summary=? WHERE id=? AND draft_id=?');
  $up->execute([$target?:null,$title,trim((string)($post['item_description'][$id]??'')),trim((string)($post['item_change'][$id]??'')),$id,$draftId]);
  $sourceFiles=u_files('source_files_'.$id);
  foreach($sourceFiles as $sf){
   if((int)$sf['error']===UPLOAD_ERR_NO_FILE)continue;
   if((int)$sf['error']!==UPLOAD_ERR_OK)throw new RuntimeException('Có file nguồn tải lên bị lỗi: '.$sf['name']);
   $ext=strtolower(pathinfo((string)$sf['name'],PATHINFO_EXTENSION));$allowed=['dwg','dxf','rvt','rfa','ifc','doc','docx','xls','xlsx','ppt','pptx','zip','7z','psd','ai','skp','3dm','jpg','jpeg','png'];
   if(!in_array($ext,$allowed,true))throw new RuntimeException('Định dạng file nguồn chưa được hỗ trợ: '.$sf['name']);
   if((int)$sf['size']<1||(int)$sf['size']>4194304)throw new RuntimeException('Mỗi file nguồn hiện giới hạn tối đa 4 MB: '.$sf['name']);
   $uploaded=qltk_od_upload_to_folder((string)$sf['tmp_name'],(string)$sf['name'],(string)$draftFolder['id'],$od);
   $ins=$db->prepare('INSERT INTO document_upload_draft_item_sources(draft_item_id,file_name,file_size,mime_type,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?)');
   $mime=function_exists('mime_content_type')?(mime_content_type((string)$sf['tmp_name'])?:'application/octet-stream'):'application/octet-stream';
   $ins->execute([$id,(string)$sf['name'],(int)$sf['size'],$mime,(string)($uploaded['id']??''),(string)($uploaded['webUrl']??'')]);
  }
 }
 // Add new PDF pages selected in this batch. Original filenames are retained only as source metadata.
 foreach($files as $i=>$f){
  if((int)$f['error']===UPLOAD_ERR_NO_FILE)continue;
  if((int)$f['error']!==UPLOAD_ERR_OK)throw new RuntimeException('Không tải được PDF: '.$f['name']);
  if(strtolower(pathinfo((string)$f['name'],PATHINFO_EXTENSION))!=='pdf')throw new RuntimeException('Chỉ nhận PDF ở bước nộp bản vẽ. File nguồn editable được chọn riêng bên dưới.');
  if((int)$f['size']<1||(int)$f['size']>4194304)throw new RuntimeException('Mỗi PDF hiện giới hạn tối đa 4 MB: '.$f['name']);
  $title=trim((string)($post['new_title'][$i]??''));if($title==='')throw new RuntimeException('Hãy ghi tên ngắn gọn cho từng bản vẽ PDF.');
  $target=(int)($post['new_target'][$i]??0);
  if($target){$check=$db->prepare('SELECT id,project_id,project_area_id,project_building_id,project_stage_id,discipline_id FROM documents WHERE id=?');$check->execute([$target]);$doc=$check->fetch();if(!$doc||(int)$doc['project_id']!==$pid||(int)$doc['discipline_id']!==$disciplineId||(int)$doc['project_stage_id']!==$stageId||(int)($doc['project_area_id']??0)!==$areaId||(int)($doc['project_building_id']??0)!==$buildingId)throw new RuntimeException('Bản vẽ cập nhật phải thuộc đúng Project/khu vực/công trình/bộ môn/giai đoạn đã chọn.');}
  $uploaded=qltk_od_upload_to_folder((string)$f['tmp_name'],(string)$f['name'],(string)$draftFolder['id'],$od);
  $mime=function_exists('mime_content_type')?(mime_content_type((string)$f['tmp_name'])?:'application/pdf'):'application/pdf';
  $ins=$db->prepare("INSERT INTO document_upload_draft_items(draft_id,target_document_id,short_title,description,change_summary,original_file_name,file_size,mime_type,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?,?,?)");
  $ins->execute([$draftId,$target?:null,$title,trim((string)($post['new_description'][$i]??'')),trim((string)($post['new_change'][$i]??'')),(string)$f['name'],(int)$f['size'],$mime,(string)($uploaded['id']??''),(string)($uploaded['webUrl']??'')]);
  $itemId=(int)$db->lastInsertId();
  $sourceFiles=u_files('source_files_new_'.$i);
  foreach($sourceFiles as $sf){
   if((int)$sf['error']===UPLOAD_ERR_NO_FILE)continue;
   if((int)$sf['error']!==UPLOAD_ERR_OK)throw new RuntimeException('Có file nguồn tải lên bị lỗi: '.$sf['name']);
   $ext=strtolower(pathinfo((string)$sf['name'],PATHINFO_EXTENSION));$allowed=['dwg','dxf','rvt','rfa','ifc','doc','docx','xls','xlsx','ppt','pptx','zip','7z','psd','ai','skp','3dm','jpg','jpeg','png'];
   if(!in_array($ext,$allowed,true))throw new RuntimeException('Định dạng file nguồn chưa được hỗ trợ: '.$sf['name']);
   if((int)$sf['size']<1||(int)$sf['size']>4194304)throw new RuntimeException('Mỗi file nguồn hiện giới hạn tối đa 4 MB: '.$sf['name']);
   $src=qltk_od_upload_to_folder((string)$sf['tmp_name'],(string)$sf['name'],(string)$draftFolder['id'],$od);
   $smime=function_exists('mime_content_type')?(mime_content_type((string)$sf['tmp_name'])?:'application/octet-stream'):'application/octet-stream';
   $si=$db->prepare('INSERT INTO document_upload_draft_item_sources(draft_item_id,file_name,file_size,mime_type,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?)');
   $si->execute([$itemId,(string)$sf['name'],(int)$sf['size'],$smime,(string)($src['id']??''),(string)($src['webUrl']??'')]);
  }
 }
 return $draftId;
}
function u_submit_draft(PDO $db,int $userId,bool $isAdmin,int $draftId,array $post,array $od):int{
 $q=$db->prepare("SELECT * FROM document_upload_drafts WHERE id=? AND user_id=? AND status='draft' FOR UPDATE");$q->execute([$draftId,$userId]);$draft=$q->fetch();if(!$draft)throw new RuntimeException('Không tìm thấy bản nháp cần gửi.');
 $pid=(int)$draft['project_id'];$disciplineId=(int)$draft['discipline_id'];
 if(!u_can_project($db,$userId,$isAdmin,$pid,$disciplineId))throw new RuntimeException('Bạn không còn quyền upload cho Project/bộ môn này.');
 list($project,$area,$building,$stage,$discipline)=u_meta($db,$pid,(int)$draft['project_area_id'],(int)$draft['project_building_id'],(int)$draft['project_stage_id'],$disciplineId);
 if(empty($od['access_token']))throw new RuntimeException('OneDrive chưa kết nối.');
 $itemsQ=$db->prepare("SELECT * FROM document_upload_draft_items WHERE draft_id=? AND status='draft' ORDER BY id FOR UPDATE");$itemsQ->execute([$draftId]);$items=$itemsQ->fetchAll();if(!$items)throw new RuntimeException('Bản nháp chưa có trang PDF nào.');
 $stageRowsQ=$db->prepare('SELECT stage_code,stage_name FROM project_stages WHERE project_id=? AND active=1 ORDER BY sort_order,id');$stageRowsQ->execute([$pid]);$projectStages=$stageRowsQ->fetchAll();
 $odData=$od;$notices=[];$created=0;
 foreach($items as $item){
  $title=trim((string)$item['short_title']);if($title==='')throw new RuntimeException('Có trang PDF chưa đặt tên bản vẽ ngắn gọn.');
  $documentId=(int)($item['target_document_id']??0);
  if($documentId>0){
   $lock=$db->prepare('SELECT * FROM documents WHERE id=? AND project_id=? FOR UPDATE');$lock->execute([$documentId,$pid]);$doc=$lock->fetch();
   if(!$doc||(int)$doc['discipline_id']!==$disciplineId||(int)$doc['project_stage_id']!==(int)$draft['project_stage_id']||(int)($doc['project_area_id']??0)!==(int)($draft['project_area_id']??0)||(int)($doc['project_building_id']??0)!==(int)($draft['project_building_id']??0))throw new RuntimeException('Bản vẽ cập nhật không còn khớp metadata của bản nháp.');
  }else{
   $baseCode=u_doc_code($project,$area,$building,$stage,$discipline,(string)$draft['consultant'],$title);$docCode=$baseCode;$suffix=1;
   $exists=$db->prepare('SELECT id FROM documents WHERE project_id=? AND doc_code=? LIMIT 1');
   while(true){$exists->execute([$pid,$docCode]);if(!$exists->fetchColumn())break;$suffix++;$docCode=$baseCode.'-'.str_pad((string)$suffix,2,'0',STR_PAD_LEFT);if($suffix>99)throw new RuntimeException('Không tạo được mã bản vẽ duy nhất.');}
   $insDoc=$db->prepare('INSERT INTO documents(project_id,project_area_id,project_building_id,project_stage_id,discipline_id,doc_code,title,stage,discipline,current_revision,consultant,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
   $insDoc->execute([$pid,$draft['project_area_id']?:null,$draft['project_building_id']?:null,$draft['project_stage_id'],$disciplineId,$docCode,$title,$stage['stage_code'],$discipline['name'],'', (string)$draft['consultant'],'Tạo tự động từ luồng upload QLTK.']);
   $documentId=(int)$db->lastInsertId();
   $doc=['id'=>$documentId,'doc_code'=>$docCode,'title'=>$title];
  }
  $countQ=$db->prepare('SELECT GREATEST(COALESCE(MAX(version_number),0),COUNT(*)) FROM document_files WHERE document_id=?');$countQ->execute([$documentId]);$nextVersion=(int)$countQ->fetchColumn()+1;
  $revision='v'.$nextVersion;
  $folder=qltk_od_create_document_folder($project,(string)$stage['stage_code'],$discipline,(string)$doc['doc_code'],$title,$odData,$projectStages,$area,$building);
  $pending=(string)($folder['pending_folder_id']??'');if($pending===''||empty($folder['official_folder_id'])||empty($folder['archive_folder_id']))throw new RuntimeException('Không tạo đủ thư mục PENDING_REVIEW/CURRENT/ARCHIVE.');
  $safeCode=u_slug((string)$doc['doc_code']);$finalName=$safeCode.'_'.$revision.'.pdf';
  $moved=qltk_od_move_rename_item((string)$item['onedrive_item_id'],$pending,$finalName,$odData);
  $mime=(string)$item['mime_type'];
  $insFile=$db->prepare("INSERT INTO document_files(document_id,revision,version_number,file_name,generated_file_name,file_size,mime_type,onedrive_item_id,onedrive_url,uploaded_by,review_status,is_current,review_note,pending_folder_id,official_folder_id,archive_folder_id,short_description,change_summary) VALUES(?,?,?,?,?,?,?,?,?,?,'pending_lead',0,NULL,?,?,?,?,?)");
  $insFile->execute([$documentId,$revision,$nextVersion,$finalName,$finalName,(int)$item['file_size'],$mime,(string)$item['onedrive_item_id'],(string)($moved['webUrl']??$item['onedrive_url']),$userId,$pending,(string)$folder['official_folder_id'],(string)$folder['archive_folder_id'],(string)$item['description'],(string)$item['change_summary']]);
  $fileId=(int)$db->lastInsertId();
  $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'uploaded','draft','pending_lead',?,?)")->execute([$fileId,$userId,'Gửi duyệt '.$revision.'. '.$item['change_summary']]);
  $srcQ=$db->prepare('SELECT * FROM document_upload_draft_item_sources WHERE draft_item_id=? ORDER BY id');$srcQ->execute([(int)$item['id']]);
  foreach($srcQ->fetchAll() as $src){
   $sourceFolderPath=array_merge(u_project_folder($project),['1. HS thiết kế',qltk_od_stage_folder((string)$stage['stage_code'],$projectStages),qltk_od_folder_name((string)$discipline['code'].' - '.(string)$discipline['name']),'SOURCE']);
   $sourceFolder=qltk_od_ensure_folder($sourceFolderPath,$odData);
   $sourceName=basename((string)$src['file_name']);$sourceName=preg_replace('/[^A-Za-z0-9._-]+/','_',$sourceName);$sourceName=date('Ymd_His').'_'.$sourceName;
   $sourceMoved=qltk_od_move_rename_item((string)$src['onedrive_item_id'],(string)$sourceFolder['id'],$sourceName,$odData);
   $assetQ=$db->prepare('INSERT INTO document_source_assets(project_id,file_name,file_size,mime_type,onedrive_item_id,onedrive_url,uploaded_by) VALUES(?,?,?,?,?,?,?)');
   $assetQ->execute([$pid,$sourceName,(int)$src['file_size'],(string)$src['mime_type'],(string)$src['onedrive_item_id'],(string)($sourceMoved['webUrl']??$src['onedrive_url']),$userId]);
   $assetId=(int)$db->lastInsertId();
   $db->prepare('INSERT INTO document_file_source_links(document_file_id,source_asset_id,linked_by) VALUES(?,?,?)')->execute([$fileId,$assetId,$userId]);
  }
  $db->prepare('UPDATE documents SET current_revision=?,current_status=?,onedrive_url=?,onedrive_folder_url=? WHERE id=?')->execute([$revision,'Chờ duyệt',$moved['webUrl']??'',$folder['webUrl']??'',$documentId]);
  $db->prepare("UPDATE document_upload_draft_items SET status='submitted',created_document_file_id=? WHERE id=?")->execute([$fileId,(int)$item['id']]);
  $created++;$notices[]=$doc['doc_code'].' '.$revision;
 }
 $db->prepare("UPDATE document_upload_drafts SET status='submitted',submitted_at=NOW() WHERE id=?")->execute([$draftId]);
 $notify=$db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE (project_id=? OR (project_id IS NULL AND role_key='director')) AND active=1");$notify->execute([$pid]);
 $ids=array_values(array_filter(array_map('intval',$notify->fetchAll(PDO::FETCH_COLUMN)),function($id)use($userId){return $id!==$userId;}));
 qltk_notify_users($db,$ids,'QLTK: Có bản vẽ mới chờ duyệt',"Project: ".$project['code']." · ".$project['name']."\nSố trang/bản vẽ gửi: ".$created."\nBản vẽ: ".implode(', ',$notices)."\nĐăng nhập QLTK để duyệt.");
 return $created;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['upload_composer_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn. Hãy tải lại trang.');
  $action=(string)($_POST['action']??'');
  if($action==='save_draft'){
   $newFiles=u_files('pdf_files');
   $draftId=u_save_draft($db,$userId,$isAdmin,$draftId,$_POST,$newFiles,$od);
   $_SESSION['upload_composer_notice']='Đã lưu bản nháp. Bạn có thể quay lại để bổ sung hoặc chỉnh sửa trước khi gửi duyệt.';
   header('Location: document_upload.php?draft_id='.$draftId);exit;
  }
  if($action==='submit_draft'){
   if($draftId<1)throw new RuntimeException('Thiếu mã bản nháp.');
   $db->beginTransaction();$created=u_submit_draft($db,$userId,$isAdmin,$draftId,$_POST,$od);$db->commit();
   $_SESSION['upload_composer_notice']='Đã gửi '.$created.' bản vẽ vào hàng chờ Chủ nhiệm. Phiên bản được tự động cấp số và bản CURRENT hiện tại chưa thay đổi.';
   header('Location: document_upload.php');exit;
  }
  if($action==='remove_item'){
   $itemId=(int)($_POST['item_id']??0);$q=$db->prepare("UPDATE document_upload_draft_items i JOIN document_upload_drafts d ON d.id=i.draft_id SET i.status='removed' WHERE i.id=? AND i.draft_id=? AND d.user_id=? AND d.status='draft'");$q->execute([$itemId,$draftId,$userId]);
   $_SESSION['upload_composer_notice']='Đã bỏ trang này khỏi bản nháp.';header('Location: document_upload.php?draft_id='.$draftId);exit;
  }
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e->getMessage();}
}
$projectRows=[];
if($isAdmin){$projectRows=$db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();}
else{$q=$db->prepare("SELECT DISTINCT p.id,p.code,p.name FROM projects p JOIN project_user_roles r ON r.project_id=p.id WHERE r.user_id=? AND r.role_key='specialist' AND r.active=1 ORDER BY p.name");$q->execute([$userId]);$projectRows=$q->fetchAll();}
$projectId=(int)($_GET['project_id']??$_POST['project_id']??0);$areaId=(int)($_POST['project_area_id']??0);$buildingId=(int)($_POST['project_building_id']??0);$stageId=(int)($_POST['project_stage_id']??0);$disciplineId=(int)($_POST['discipline_id']??0);$consultant=(string)($_POST['consultant']??'');
$draft=null;$draftItems=[];$draftSources=[];
if($draftId>0){
 $q=$db->prepare("SELECT * FROM document_upload_drafts WHERE id=? AND user_id=? AND status='draft'");$q->execute([$draftId,$userId]);$draft=$q->fetch();
 if(!$draft){$error=$error?:'Không tìm thấy bản nháp.';$draftId=0;}
 else{$projectId=(int)$draft['project_id'];$areaId=(int)$draft['project_area_id'];$buildingId=(int)$draft['project_building_id'];$stageId=(int)$draft['project_stage_id'];$disciplineId=(int)$draft['discipline_id'];$consultant=(string)$draft['consultant'];
  $q=$db->prepare("SELECT * FROM document_upload_draft_items WHERE draft_id=? AND status='draft' ORDER BY id");$q->execute([$draftId]);$draftItems=$q->fetchAll();
  foreach($draftItems as $it){$sq=$db->prepare('SELECT * FROM document_upload_draft_item_sources WHERE draft_item_id=? ORDER BY id');$sq->execute([(int)$it['id']]);$draftSources[(int)$it['id']]=$sq->fetchAll();}
 }
}
$areas=[];$buildings=[];$stages=[];$disciplines=[];$existingDocs=[];$consultants=[];
if($projectId){
 $q=$db->prepare('SELECT id,code,name FROM project_areas WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$areas=$q->fetchAll();
 $q=$db->prepare('SELECT id,area_id,code,name FROM project_buildings WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$buildings=$q->fetchAll();
 $q=$db->prepare('SELECT id,stage_code,stage_name FROM project_stages WHERE project_id=? AND active=1 ORDER BY sort_order,id');$q->execute([$projectId]);$stages=$q->fetchAll();
 if($isAdmin){$q=$db->prepare('SELECT id,code,name FROM disciplines WHERE active=1 AND id IN (SELECT discipline_id FROM project_disciplines WHERE project_id=?) ORDER BY sort_order,name');$q->execute([$projectId]);}
 else{$q=$db->prepare("SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id JOIN project_user_roles r ON r.discipline_id=d.id AND r.project_id=pd.project_id WHERE pd.project_id=? AND r.user_id=? AND r.role_key='specialist' AND r.active=1 AND d.active=1 GROUP BY d.id ORDER BY d.sort_order,d.name");$q->execute([$projectId,$userId]);}
 $disciplines=$q->fetchAll();
 $q=$db->prepare('SELECT id,doc_code,title FROM documents WHERE project_id=? AND (?=0 OR project_area_id<=>?) AND (?=0 OR project_building_id<=>?) AND (?=0 OR project_stage_id=?) AND (?=0 OR discipline_id=?) ORDER BY doc_code');
 $q->execute([$projectId,$areaId,$areaId,$buildingId,$buildingId,$stageId,$stageId,$disciplineId,$disciplineId]);$existingDocs=$q->fetchAll();
 $q=$db->prepare('SELECT consultant FROM consultant_packages WHERE project_id=? AND consultant<>\'\' ORDER BY consultant');$q->execute([$projectId]);$consultants=$q->fetchAll(PDO::FETCH_COLUMN);
}
$myDrafts=$db->prepare("SELECT d.id,d.updated_at,p.code,p.name,st.stage_name,di.name discipline FROM document_upload_drafts d JOIN projects p ON p.id=d.project_id JOIN project_stages st ON st.id=d.project_stage_id JOIN disciplines di ON di.id=d.discipline_id WHERE d.user_id=? AND d.status='draft' ORDER BY d.updated_at DESC");$myDrafts->execute([$userId]);$myDraftRows=$myDrafts->fetchAll();
?><!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Nộp bản vẽ · QLTK</title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial;color:var(--ink)}main{max-width:1180px;margin:22px auto;padding:0 15px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px}h1{font-size:22px;margin:0 0 7px}h2{font-size:17px;margin:0 0 12px}.muted{color:var(--muted)}label{display:block;font-size:13px;font-weight:bold;margin:10px 0}input,select,textarea{width:100%;padding:10px;margin-top:5px;border:1px solid #cbd6e3;border-radius:8px;font:14px Arial;color:var(--ink);background:white}textarea{resize:vertical}button,.btn{display:inline-block;background:var(--blue);color:white;border:0;border-radius:8px;padding:10px 14px;font-weight:bold;cursor:pointer;text-decoration:none}.secondary{background:#eef4fb;color:var(--blue);border:1px solid #d5e2f0}.danger{background:#8c3535}.cols{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.notice{background:#edf7f0;border:1px solid #cde7d4;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8d2424;padding:11px;border-radius:8px}.item{border:1px solid var(--line);border-radius:10px;padding:13px;margin:12px 0;background:#fbfcfe}.item h3{margin:0 0 7px;font-size:14px}.small{font-size:12px;color:var(--muted)}.row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.row>*{flex:1}.actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}.draftlink{display:block;padding:9px 0;border-top:1px solid #edf1f5}@media(max-width:700px){.cols{grid-template-columns:1fr}main{margin:14px auto}.card{padding:14px}}
</style></head><body>
<?php qltk_render_app_nav($db,'library',(string)($cfg['app_name']??'QLTK'));?>
<main><h1>Nộp bản vẽ thiết kế</h1><p class="muted">Chọn đúng Project và metadata đã xác nhận. Mỗi PDF là một bản vẽ; tên ngắn do chuyên viên ghi, mã file và phiên bản do QLTK tự sinh. Có thể lưu nháp rồi quay lại.</p>
<?php if($notice):?><p class="notice"><?=uh($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=uh($error)?></p><?php endif?>
<?php if(empty($od['access_token'])):?><p class="error">OneDrive chưa kết nối. Chưa thể lưu PDF lên hệ thống.</p><?php endif?>
<form method="post" enctype="multipart/form-data" id="uploadForm"><input type="hidden" name="csrf" value="<?=uh(ucsrc())?>"><input type="hidden" name="draft_id" value="<?=uh($draftId)?>">
<section class="card"><h2>1. Thông tin Project</h2><div class="cols">
<label>Project<select name="project_id" id="projectSelect" required><option value="">-- Chọn Project --</option><?php foreach($projectRows as $p):?><option value="<?=uh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=uh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label>
<label>Khu vực<select name="project_area_id"><option value="0">-- Không chọn / không áp dụng --</option><?php foreach($areas as $a):?><option value="<?=uh($a['id'])?>" <?=$areaId===(int)$a['id']?'selected':''?>><?=uh($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></label>
<label>Công trình<select name="project_building_id"><option value="0">-- Không chọn / không áp dụng --</option><?php foreach($buildings as $b):?><option value="<?=uh($b['id'])?>" <?=$buildingId===(int)$b['id']?'selected':''?>><?=uh($b['code'].' · '.$b['name'])?></option><?php endforeach?></select></label>
<label>Giai đoạn<select name="project_stage_id" required><option value="">-- Chọn giai đoạn --</option><?php foreach($stages as $s):?><option value="<?=uh($s['id'])?>" <?=$stageId===(int)$s['id']?'selected':''?>><?=uh($s['stage_code'].' · '.$s['stage_name'])?></option><?php endforeach?></select></label>
<label>Bộ môn<select name="discipline_id" required><option value="">-- Chọn bộ môn --</option><?php foreach($disciplines as $d):?><option value="<?=uh($d['id'])?>" <?=$disciplineId===(int)$d['id']?'selected':''?>><?=uh($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></label>
<label>TVTK<input name="consultant" list="consultantList" value="<?=uh($consultant)?>" placeholder="Chọn / nhập tên TVTK"><datalist id="consultantList"><?php foreach($consultants as $c):?><option value="<?=uh($c)?>"></datalist><?php endforeach?></label>
</div><p class="small">Các trường này được kiểm tra theo cấu trúc Project và phân quyền chuyên viên. Mỗi trang trong đợt nộp sẽ dùng chung bộ metadata này.</p></section>
<section class="card"><h2>2. Các trang PDF / bản vẽ</h2><p class="muted">TVTK có thể gửi file PDF nhiều trang; chuyên viên tách thành từng PDF trước khi chọn. Tên file gốc không cần theo quy chuẩn.</p>
<label>Chọn một hoặc nhiều PDF<input type="file" id="pdfPicker" name="pdf_files[]" accept="application/pdf,.pdf" multiple></label>
<div id="newItems"></div>
<?php foreach($draftItems as $it):?><div class="item"><h3>Đã lưu trong nháp: <?=uh($it['original_file_name'])?></h3><div class="small">File trên OneDrive · <?=number_format((int)$it['file_size'])?> bytes</div>
<label>Tên bản vẽ ngắn<input name="item_title[<?=uh($it['id'])?>]" value="<?=uh($it['short_title'])?>" required placeholder="VD: MB tầng 1"></label>
<label>Bản vẽ đang cập nhật<select name="item_target[<?=uh($it['id'])?>]"><option value="0">Bản vẽ mới</option><?php foreach($existingDocs as $ed):?><option value="<?=uh($ed['id'])?>" <?=((int)$it['target_document_id']===(int)$ed['id'])?'selected':''?>><?=uh($ed['doc_code'].' · '.$ed['title'])?></option><?php endforeach?></select></label>
<label>Mô tả nội dung<textarea name="item_description[<?=uh($it['id'])?>]" rows="2"><?=uh($it['description'])?></textarea></label>
<label>Thay đổi so với phiên bản trước<textarea name="item_change[<?=uh($it['id'])?>]" rows="2"><?=uh($it['change_summary'])?></textarea></label>
<label>Thêm file nguồn editable cho bản vẽ này<input type="file" name="source_files_<?=uh($it['id'])?>[]" multiple></label>
<?php foreach(($draftSources[(int)$it['id']]??[]) as $src):?><div class="small">File nguồn đã lưu: <?=uh($src['file_name'])?></div><?php endforeach?>
<div class="actions"><button class="danger" type="submit" name="action" value="remove_item" formaction="document_upload.php?draft_id=<?=uh($draftId)?>" onclick="document.getElementById('removeId').value='<?=uh($it['id'])?>'">Bỏ khỏi nháp</button></div></div><?php endforeach?>
<div id="existingTargetTemplate" hidden><?php foreach($existingDocs as $ed):?><option value="<?=uh($ed['id'])?>"><?=uh($ed['doc_code'].' · '.$ed['title'])?></option><?php endforeach?></div>
</section>
<section class="card"><h2>3. Lưu nháp hoặc gửi duyệt</h2><p class="small">Khi gửi duyệt, QLTK tự cấp v1, v2, v3… theo từng bản vẽ. Số phiên bản đã cấp không được dùng lại, kể cả khi phiên bản trước bị trả lại. Bản nháp chưa có số phiên bản và không ảnh hưởng CURRENT.</p>
<div class="actions"><button type="submit" name="action" value="save_draft" class="secondary">Lưu nháp / cập nhật nháp</button><button type="submit" name="action" value="submit_draft" onclick="return confirm('Gửi toàn bộ các bản vẽ trong nháp vào quy trình duyệt?')">Gửi Chủ nhiệm duyệt</button><a class="btn secondary" href="document_library.php">Quay lại kho hồ sơ</a></div></section>
</form>
<?php if($myDraftRows):?><section class="card"><h2>Bản nháp đang làm</h2><?php foreach($myDraftRows as $dr):?><a class="draftlink" href="document_upload.php?draft_id=<?=uh($dr['id'])?>"><b><?=uh($dr['code'].' · '.$dr['name'])?></b> · <?=uh($dr['stage_name'].' / '.$dr['discipline'])?> <span class="small">· Cập nhật <?=uh($dr['updated_at'])?></span></a><?php endforeach?></section><?php endif?>
</main>
<script>
(function(){
 var picker=document.getElementById('pdfPicker'),target=document.getElementById('newItems'),form=document.getElementById('uploadForm');
 var template=document.getElementById('existingTargetTemplate');
 if(!picker||!target)return;
 picker.addEventListener('change',function(){
  target.innerHTML='';
  Array.prototype.forEach.call(picker.files,function(file,i){
   var box=document.createElement('div');box.className='item';
   var title=document.createElement('h3');title.textContent='PDF '+(i+1)+': '+file.name;box.appendChild(title);
   function makeLabel(text,name,tag){
    var label=document.createElement('label');label.textContent=text;
    var input=document.createElement(tag||'input');input.name=name;
    if(tag==='textarea'){input.rows=2;}else if(tag!=='select'){input.type='text';}
    label.appendChild(input);box.appendChild(label);return input;
   }
   makeLabel('Tên bản vẽ ngắn (bắt buộc)','new_title[]').placeholder='VD: MB tầng 1';
   var label=document.createElement('label');label.textContent='Bản vẽ đang cập nhật';
   var select=document.createElement('select');select.name='new_target[]';
   var blank=document.createElement('option');blank.value='0';blank.textContent='Bản vẽ mới';select.appendChild(blank);
   if(template)Array.prototype.forEach.call(template.querySelectorAll('option'),function(o){select.appendChild(o.cloneNode(true));});
   label.appendChild(select);box.appendChild(label);
   makeLabel('Mô tả nội dung','new_description[]','textarea');
   makeLabel('Thay đổi so với phiên bản trước','new_change[]','textarea');
   var sl=document.createElement('label');sl.textContent='File nguồn editable (DWG/RVT/DOCX…), nếu có';
   var sf=document.createElement('input');sf.type='file';sf.multiple=true;sf.name='source_files_new_'+i+'[]';sl.appendChild(sf);box.appendChild(sl);
   var info=document.createElement('div');info.className='small';info.textContent='Dung lượng PDF hiện tối đa 4 MB mỗi file.';box.appendChild(info);
   target.appendChild(box);
  });
 });
})();
</script></body></html>
