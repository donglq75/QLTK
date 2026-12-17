<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
// Prevent authenticated pages and the login screen from being restored from browser cache after logout.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
$cfgFile=__DIR__.'/config.php'; if(!file_exists($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình. Làm theo README.md.'));}
$cfg=require $cfgFile;
require_once __DIR__ . '/onedrive_lib.php';
if (isset($_GET['od_connect'])) {
 if (empty($_SESSION['uid']) || ($_SESSION['role'] ?? '') !== 'admin') { http_response_code(403); exit(qltk_t('Không có quyền.')); }
 $od=qltk_od_read();
 if (!qltk_od_ready($od)) { header('Location: index.php?page=onedrive'); exit; }
 $_SESSION['od_oauth_state']=bin2hex(random_bytes(24));
 $params=http_build_query(['client_id'=>QLTK_ONEDRIVE_CLIENT_ID,'response_type'=>'code','redirect_uri'=>QLTK_ONEDRIVE_REDIRECT_URI,'response_mode'=>'query','scope'=>'offline_access Files.ReadWrite User.Read','state'=>$_SESSION['od_oauth_state'],'prompt'=>'select_account']);
 header('Location: https://login.microsoftonline.com/organizations/oauth2/v2.0/authorize?'.$params); exit;
}
try{$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}catch(Throwable $e){http_response_code(503);exit(qltk_t('Không kết nối được database. Kiểm tra cấu hình hosting.'));}
require_once __DIR__ . '/qltk_i18n.php';
function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function safe_url($v){$u=trim((string)$v);$scheme=strtolower((string)parse_url($u,PHP_URL_SCHEME));return in_array($scheme,['http','https'],true)?h($u):'';}
function csrf(){if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));return $_SESSION['csrf'];}
function need_login(){if(empty($_SESSION['uid'])){header('Location: index.php');exit;}}
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals($_SESSION['csrf']??'',(string)($_POST['csrf']??''))){$error=qltk_t('Phiên biểu mẫu hết hạn; vui lòng thử lại.');}
 elseif(isset($_POST['login'])){$q=$db->prepare('SELECT * FROM users WHERE email=? AND active=1');$q->execute([trim($_POST['email']??'')]);$u=$q->fetch();if($u&&password_verify((string)($_POST['password']??''),$u['password_hash'])){$guestLanguage=(string)($_SESSION['ui_language']??'vi');$guestSelected=!empty($_SESSION['ui_language_guest_selected']);session_regenerate_id(true);$_SESSION['uid']=$u['id'];$_SESSION['name']=$u['name'];$_SESSION['role']=$u['role'];$savedLanguage=(string)($u['ui_language']??'vi');$loginLanguage=$guestSelected?$guestLanguage:$savedLanguage;if(!in_array($loginLanguage,['vi','en','zh'],true))$loginLanguage='vi';$_SESSION['ui_language']=$loginLanguage;unset($_SESSION['ui_language_guest_selected']);if($guestSelected){try{$langSave=$db->prepare('UPDATE users SET ui_language=? WHERE id=?');$langSave->execute([$loginLanguage,(int)$u['id']]);}catch(Throwable $ignore){}}header('Location: index.php');exit;}else $error=qltk_t('Email hoặc mật khẩu không đúng.');}
 elseif(isset($_POST['logout'])){$_SESSION=[];if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']);}session_destroy();header('Location: index.php?screen=login',true,303);exit;}
 else{need_login();if(($_SESSION['role']??'')!=='admin'){$error=qltk_t('Tài khoản hiện chỉ có quyền xem; cần quyền quản trị để thay đổi dữ liệu.');}else{$action=$_POST['action']??'';try{
  if($action==='onedrive_save'){
   $secret=trim((string)($_POST['client_secret']??''));
   $od=qltk_od_read();
   if($secret!==''){
    if(strlen($secret)<20||strlen($secret)>500)throw new RuntimeException(qltk_t('Client Secret không hợp lệ.'));
    $od['client_secret']=$secret;
   }
   if(empty($od['client_secret']))throw new RuntimeException(qltk_t('Bạn cần nhập Client Secret lần đầu.'));
   qltk_od_write($od);
   $_SESSION['od_notice']=qltk_t('Đã lưu cấu hình bảo mật OneDrive trên hosting.');
   header('Location: index.php?page=onedrive');exit;
  }
  elseif($action==='onedrive_storage_save'){
   $od=qltk_od_read();
   $limit=(float)($_POST['storage_limit_gb']??0);
   $threshold=(int)($_POST['storage_alert_percent']??95);
   if($limit<1||$limit>100000)throw new RuntimeException(qltk_t('Giới hạn lưu trữ phải từ 1 đến 100.000 GB.'));
   if($threshold<50||$threshold>100)throw new RuntimeException(qltk_t('Ngưỡng cảnh báo phải từ 50% đến 100%.'));
   $od['storage_limit_gb']=$limit;
   $od['storage_alert_percent']=$threshold;
   qltk_od_write($od);
   $_SESSION['od_notice']=qltk_t('Đã lưu giới hạn dung lượng QLTK và ngưỡng cảnh báo.');
   header('Location: index.php?page=onedrive');exit;
  }
  elseif($action==='onedrive_storage_refresh'){
   $od=qltk_od_read();
   if(empty($od['access_token']))throw new RuntimeException(qltk_t('Bạn cần kết nối OneDrive trước khi cập nhật dung lượng.'));
   $usage=qltk_od_storage_usage($od,true);
   $_SESSION['od_notice']=qltk_t('Đã cập nhật dung lượng QLTK trên OneDrive.');
   header('Location: index.php?page=onedrive');exit;
  }
  elseif($action==='onedrive_upload'){
   $od=qltk_od_read();
   if(empty($od['access_token']))throw new RuntimeException(qltk_t('Bạn cần kết nối OneDrive trước khi tải tệp.'));
   if(empty($_FILES['od_file'])||($_FILES['od_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException(qltk_t('Chưa chọn được tệp hoặc tải tệp lên bị lỗi.'));
   if((int)$_FILES['od_file']['size']>4194304)throw new RuntimeException(qltk_t('Tệp thử nghiệm tối đa 4 MB.'));
   $uploaded=qltk_od_upload((string)$_FILES['od_file']['tmp_name'],(string)$_FILES['od_file']['name'],$od);
   $_SESSION['od_last_upload']=$uploaded;
   $_SESSION['od_notice']=qltk_t('Tải tệp lên OneDrive thành công.');
   header('Location: index.php?page=onedrive');exit;
  }
  elseif($action==='onedrive_create_tree'){
   throw new RuntimeException(qltk_t('Không còn cho phép đồng bộ trực tiếp. Hãy tạo đề xuất, chờ GĐB duyệt và thực hiện tại trang Đề xuất cấu trúc OneDrive.'));
  }
  elseif($action==='onedrive_archive_old_versions'){
   $pid=(int)($_POST['project_id']??0);$od=qltk_od_read();
   if(empty($od['access_token']))throw new RuntimeException(qltk_t('Bạn cần kết nối OneDrive trước khi rà soát ARCHIVE.'));
   $pq=$db->prepare('SELECT id,code,name FROM projects WHERE id=?');$pq->execute([$pid]);$project=$pq->fetch();
   if(!$project)throw new RuntimeException(qltk_t('Không tìm thấy dự án.'));
   $docsQ=$db->prepare('SELECT id FROM documents WHERE project_id=?');$docsQ->execute([$pid]);
   $currentQ=$db->prepare('SELECT * FROM document_files WHERE document_id=? AND is_current=1 ORDER BY sequence_no DESC,id DESC LIMIT 1');
   $oldQ=$db->prepare('SELECT * FROM document_files WHERE document_id=? AND sequence_no<? ORDER BY sequence_no,id');
   $moved=0;$skipped=0;$errors=[];
   foreach($docsQ->fetchAll(PDO::FETCH_COLUMN) as $did){
    $currentQ->execute([(int)$did]);$current=$currentQ->fetch();if(!$current)continue;
    $archive=(string)($current['archive_folder_id']??'');if($archive===''){$skipped++;continue;}
    $oldQ->execute([(int)$did,(int)$current['sequence_no']]);
    foreach($oldQ->fetchAll() as $old){
     if(empty($old['onedrive_item_id'])){$skipped++;continue;}
     try{$parent=qltk_od_item_parent((string)$old['onedrive_item_id'],$od);if($parent!==$archive){qltk_od_move_item((string)$old['onedrive_item_id'],$archive,$od);$moved++;}}
     catch(Throwable $moveError){$errors[]=(string)$old['file_name'].': '.$moveError->getMessage();}
    }
   }
   $_SESSION['od_notice']=qltk_t('Rà soát').' '.$project['code'].' '.qltk_t('hoàn tất: đã chuyển').' '.$moved.' '.qltk_t('phiên bản cũ vào ARCHIVE; bỏ qua').' '.$skipped.' '.qltk_t('mục. ').(count($errors)?qltk_t('Có').' '.count($errors).' '.qltk_t('lỗi cần kiểm tra.'):qltk_t('Không có lỗi.'));
   if($errors)error_log('[QLTK_ARCHIVE_SWEEP] '.implode(' | ',$errors));
   header('Location: index.php?page=onedrive');exit;
  }
  elseif($action==='archive_project'){
   $pid=(int)($_POST['project_id']??0);
   if($pid<1)throw new RuntimeException(qltk_t('Project không hợp lệ.'));
   $q=$db->prepare('SELECT id,code,name,archived_at FROM projects WHERE id=? FOR UPDATE');$q->execute([$pid]);$p=$q->fetch();
   if(!$p)throw new RuntimeException(qltk_t('Không tìm thấy Project.'));
   if($p['archived_at']!==null)throw new RuntimeException(qltk_t('Project đã được lưu trữ trước đó.'));
   $db->prepare('UPDATE projects SET archived_at=NOW(),archived_by=? WHERE id=? AND archived_at IS NULL')->execute([$_SESSION['uid'],$pid]);
   $_SESSION['project_archive_notice']=qltk_t('Đã lưu trữ').' '.$p['code'].' · '.$p['name'].'. '.qltk_t('Dữ liệu QLTK và OneDrive được giữ nguyên.');
   header('Location: index.php?page=projects');exit;
  }
  elseif($action==='restore_project'){
   $pid=(int)($_POST['project_id']??0);
   if($pid<1)throw new RuntimeException(qltk_t('Project không hợp lệ.'));
   $q=$db->prepare('SELECT id,code,name,archived_at FROM projects WHERE id=? FOR UPDATE');$q->execute([$pid]);$p=$q->fetch();
   if(!$p||$p['archived_at']===null)throw new RuntimeException(qltk_t('Không tìm thấy Project đang lưu trữ.'));
   $db->prepare('UPDATE projects SET archived_at=NULL,archived_by=NULL WHERE id=? AND archived_at IS NOT NULL')->execute([$pid]);
   $_SESSION['project_archive_notice']=qltk_t('Đã khôi phục').' '.$p['code'].' · '.$p['name'].' '.qltk_t('về danh sách dự án đang thực hiện.');
   header('Location: index.php?page=projects');exit;
  }
  elseif($action==='delete_project'){
   $pid=(int)($_POST['project_id']??0);$typedCode=trim((string)($_POST['confirm_project_code']??''));
   if($pid<1||$typedCode==='')throw new RuntimeException(qltk_t('Bạn cần nhập lại chính xác mã dự án để xác nhận xóa.'));
   $db->beginTransaction();
   $lock=$db->prepare('SELECT id,code,name FROM projects WHERE id=? FOR UPDATE');$lock->execute([$pid]);$projectToDelete=$lock->fetch();
   if(!$projectToDelete)throw new RuntimeException(qltk_t('Dự án không còn tồn tại.'));
   if(!hash_equals((string)$projectToDelete['code'],$typedCode))throw new RuntimeException(qltk_t('Mã dự án xác nhận không khớp. Chưa có dữ liệu nào bị xóa.'));
   $del=$db->prepare('DELETE FROM projects WHERE id=?');$del->execute([$pid]);
   $db->commit();
   $_SESSION['project_delete_notice']=qltk_t('Đã xóa dự án').' '.$projectToDelete['code'].' · '.$projectToDelete['name'].' '.qltk_t('và dữ liệu QLTK liên quan. Thư mục/tệp OneDrive vẫn được giữ nguyên.');
   header('Location: index.php?page=projects');exit;
  }
  elseif($action==='project'){$q=$db->prepare('INSERT INTO projects(code,name,project_type,owner_company,description,created_by) VALUES(?,?,?,?,?,?)');$q->execute([trim($_POST['code']),trim($_POST['name']),trim($_POST['project_type']),trim($_POST['owner_company']),trim($_POST['description']),$_SESSION['uid']]);$newProjectId=(int)$db->lastInsertId();$core=$db->query('SELECT id FROM disciplines WHERE is_core=1 AND active=1')->fetchAll();$link=$db->prepare('INSERT IGNORE INTO project_disciplines(project_id,discipline_id) VALUES(?,?)');foreach($core as $item){$link->execute([$newProjectId,(int)$item['id']]);}$defaults=[['project','Mã dự án','project_code',10,1,1],['area','Khu vực','area_code',20,0,0],['building','Công trình','building_code',30,0,0],['discipline','Bộ môn','discipline_code',40,1,1],['stage','Giai đoạn','stage_text',50,1,1],['title','Tên bản vẽ','title_text',60,1,1],['revision','Phiên bản','revision_text',70,1,0]];$cq=$db->prepare('INSERT INTO project_code_components(project_id,component_key,label,source_type,sort_order,separator_after,enabled,required) VALUES(?,?,?,?,?,\'_\',1,?)');foreach($defaults as $c){$cq->execute([$newProjectId,$c[0],$c[1],$c[2],$c[3],$c[5]]);}}
  elseif($action==='discipline_update'){
   $disciplineId=(int)($_POST['discipline_id']??0);
   $code=strtoupper(trim((string)($_POST['code']??'')));
   $name=trim((string)($_POST['name']??''));
   if($disciplineId<1||$code===''||$name==='')throw new RuntimeException(qltk_t('Mã và tên bộ môn không được để trống.'));
   if(!preg_match('/^[A-Z0-9_]{2,20}$/',$code))throw new RuntimeException(qltk_t('Mã bộ môn chỉ gồm chữ in hoa, số và dấu gạch dưới; dài 2–20 ký tự.'));
   $check=$db->prepare('SELECT id FROM disciplines WHERE code=? AND id<>? LIMIT 1');$check->execute([$code,$disciplineId]);
   if($check->fetchColumn())throw new RuntimeException(qltk_t('Mã bộ môn đã được sử dụng.'));
   $oldQ=$db->prepare('SELECT code,name FROM disciplines WHERE id=?');$oldQ->execute([$disciplineId]);$oldDiscipline=$oldQ->fetch();
   if(!$oldDiscipline)throw new RuntimeException(qltk_t('Không tìm thấy bộ môn.'));
   $db->beginTransaction();
   try{
    $db->prepare('UPDATE disciplines SET code=?,name=? WHERE id=?')->execute([$code,$name,$disciplineId]);
    // Keep WBS mapping labels synchronized while preserving stable discipline IDs.
    $db->prepare("UPDATE project_wbs_mappings SET target_code=?,target_name=? WHERE target_type='discipline' AND target_id=?")->execute([$code,$name,$disciplineId]);
    // Documents retain their discipline_id; refresh the legacy text label only.
    $db->prepare('UPDATE documents SET discipline=? WHERE discipline_id=?')->execute([$name,$disciplineId]);
    $db->commit();
   }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
  }
  elseif($action==='project_area'){$pid=(int)($_POST['project_id']??0);$code=trim($_POST['code']??'');$name=trim($_POST['name']??'');if($pid<1||$code===''||$name==='')throw new RuntimeException(qltk_t('Thiếu mã hoặc tên khu vực.'));$q=$db->prepare('INSERT INTO project_areas(project_id,code,name,sort_order) VALUES(?,?,?,?)');$q->execute([$pid,$code,$name,(int)($_POST['sort_order']??0)]);}
  elseif($action==='project_area_update'){$id=(int)($_POST['area_id']??0);$pid=(int)($_POST['project_id']??0);$code=trim($_POST['code']??'');$name=trim($_POST['name']??'');if($id<1||$pid<1||$code===''||$name==='')throw new RuntimeException(qltk_t('Thiếu mã hoặc tên khu vực.'));$q=$db->prepare('UPDATE project_areas SET code=?,name=?,sort_order=? WHERE id=? AND project_id=?');$q->execute([$code,$name,(int)($_POST['sort_order']??0),$id,$pid]);if(!$q->rowCount()&&$q->errorCode()!=='00000')throw new RuntimeException(qltk_t('Không cập nhật được khu vực.'));}
  elseif($action==='project_building_update'){$id=(int)($_POST['building_id']??0);$pid=(int)($_POST['project_id']??0);$areaId=(int)($_POST['area_id']??0);$code=trim($_POST['code']??'');$name=trim($_POST['name']??'');if($id<1||$pid<1||$code===''||$name==='')throw new RuntimeException(qltk_t('Thiếu mã hoặc tên công trình.'));if($areaId>0){$check=$db->prepare('SELECT id FROM project_areas WHERE id=? AND project_id=?');$check->execute([$areaId,$pid]);if(!$check->fetchColumn())throw new RuntimeException(qltk_t('Khu vực không thuộc dự án.'));}$q=$db->prepare('UPDATE project_buildings SET area_id=?,code=?,name=?,sort_order=? WHERE id=? AND project_id=?');$q->execute([$areaId?:null,$code,$name,(int)($_POST['sort_order']??0),$id,$pid]);}
  elseif($action==='project_component_update'){$id=(int)($_POST['component_id']??0);$pid=(int)($_POST['project_id']??0);$label=trim($_POST['label']??'');if($id<1||$pid<1||$label==='')throw new RuntimeException(qltk_t('Tên thành phần không được để trống.'));$q=$db->prepare('UPDATE project_code_components SET label=? WHERE id=? AND project_id=?');$q->execute([$label,$id,$pid]);}
  elseif($action==='project_building'){$pid=(int)($_POST['project_id']??0);$areaId=(int)($_POST['area_id']??0);$code=trim($_POST['code']??'');$name=trim($_POST['name']??'');if($pid<1||$code===''||$name==='')throw new RuntimeException(qltk_t('Thiếu mã hoặc tên công trình.'));if($areaId>0){$check=$db->prepare('SELECT id FROM project_areas WHERE id=? AND project_id=?');$check->execute([$areaId,$pid]);if(!$check->fetchColumn())throw new RuntimeException(qltk_t('Khu vực không thuộc dự án.'));}$q=$db->prepare('INSERT INTO project_buildings(project_id,area_id,code,name,sort_order) VALUES(?,?,?,?,?)');$q->execute([$pid,$areaId?:null,$code,$name,(int)($_POST['sort_order']??0)]);}
  elseif($action==='project_code_config'){$pid=(int)($_POST['project_id']??0);$keys=(isset($_POST['component_keys'])&&is_array($_POST['component_keys']))?array_unique(array_map('strval',$_POST['component_keys'])):[];$orders=(isset($_POST['sort_order'])&&is_array($_POST['sort_order']))?$_POST['sort_order']:[];$required=(isset($_POST['required'])&&is_array($_POST['required']))?$_POST['required']:[];$labels=(isset($_POST['labels'])&&is_array($_POST['labels']))?$_POST['labels']:[];$db->beginTransaction();try{$q=$db->prepare('UPDATE project_code_components SET enabled=0 WHERE project_id=?');$q->execute([$pid]);$u=$db->prepare('UPDATE project_code_components SET enabled=1,sort_order=?,required=? WHERE project_id=? AND component_key=?');$lu=$db->prepare('UPDATE project_code_components SET label=? WHERE project_id=? AND component_key=?');foreach($labels as $key=>$label){$label=trim((string)$label);if($label!=='')$lu->execute([$label,$pid,(string)$key]);}foreach($keys as $key){$u->execute([(int)($orders[$key]??0),isset($required[$key])?1:0,$pid,$key]);}$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}}
  elseif($action==='project_component_add'){$pid=(int)($_POST['project_id']??0);$label=trim($_POST['label']??'');if($pid<1||$label==='')throw new RuntimeException(qltk_t('Nhập tên thành phần mã.'));$key='custom_'.bin2hex(random_bytes(4));$q=$db->prepare("INSERT INTO project_code_components(project_id,component_key,label,source_type,sort_order,enabled,required) VALUES(?,?,?,'manual',?,1,0)");$q->execute([$pid,$key,$label,(int)($_POST['sort_order']??80)]);}
  elseif($action==='project_disciplines'){$pid=(int)($_POST['project_id']??0);$ids=(isset($_POST['discipline_ids'])&&is_array($_POST['discipline_ids']))?array_unique(array_map('intval',$_POST['discipline_ids'])):[];$coreIds=$db->query('SELECT id FROM disciplines WHERE is_core=1 AND active=1')->fetchAll(PDO::FETCH_COLUMN);$ids=array_values(array_unique(array_merge($ids,array_map('intval',$coreIds))));$db->beginTransaction();try{$db->prepare('DELETE FROM project_disciplines WHERE project_id=?')->execute([$pid]);$link=$db->prepare('INSERT INTO project_disciplines(project_id,discipline_id) SELECT ?,id FROM disciplines WHERE id=? AND active=1');foreach($ids as $did){if($did>0)$link->execute([$pid,$did]);}$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}}
  elseif($action==='document'){
   $pid=(int)($_POST['project_id']??0);$disciplineId=(int)($_POST['discipline_id']??0);
   $dq=$db->prepare('SELECT d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE pd.project_id=? AND d.id=? AND d.active=1');$dq->execute([$pid,$disciplineId]);$disciplineRow=$dq->fetch();
   if(!$disciplineRow)throw new RuntimeException(qltk_t('Bộ môn không được kích hoạt cho dự án đã chọn.'));
   $areaId=(int)($_POST['project_area_id']??0);$buildingId=(int)($_POST['project_building_id']??0);$stageId=(int)($_POST['project_stage_id']??0);
   $areaRow=[];$buildingRow=[];$stageRow=[];
   if($areaId){$aq=$db->prepare('SELECT id,code,name FROM project_areas WHERE id=? AND project_id=?');$aq->execute([$areaId,$pid]);$areaRow=$aq->fetch();if(!$areaRow)throw new RuntimeException(qltk_t('Khu vực không thuộc dự án.'));}
   if($buildingId){$bq=$db->prepare('SELECT id,area_id,code,name FROM project_buildings WHERE id=? AND project_id=?');$bq->execute([$buildingId,$pid]);$buildingRow=$bq->fetch();if(!$buildingRow)throw new RuntimeException(qltk_t('Công trình không thuộc dự án.'));if(!empty($buildingRow['area_id'])&&$areaId!==(int)$buildingRow['area_id'])throw new RuntimeException(qltk_t('Hãy chọn đúng khu vực cha của công trình.'));}
   if($stageId){$sq=$db->prepare('SELECT id,stage_code,stage_name FROM project_stages WHERE id=? AND project_id=? AND active=1');$sq->execute([$stageId,$pid]);$stageRow=$sq->fetch();if(!$stageRow)throw new RuntimeException(qltk_t('Giai đoạn không thuộc dự án.'));}
   $docCode=trim($_POST['doc_code']);$docTitle=trim($_POST['title']);$docStage=$stageRow?(string)$stageRow['stage_code']:trim($_POST['stage']);
   $q=$db->prepare('INSERT INTO documents(project_id,project_area_id,project_building_id,project_stage_id,discipline_id,doc_code,title,stage,discipline,current_revision,consultant,onedrive_url,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
   $q->execute([$pid,$areaId?:null,$buildingId?:null,$stageId?:null,$disciplineId,$docCode,$docTitle,$docStage,$disciplineRow['name'],trim($_POST['revision']),trim($_POST['consultant']),trim($_POST['url']),trim($_POST['notes'])]);
   $newDocId=(int)$db->lastInsertId();$od=qltk_od_read();
   if(!empty($od['access_token'])){try{$pq=$db->prepare('SELECT * FROM projects WHERE id=?');$pq->execute([$pid]);$projectRow=$pq->fetch();$sq=$db->prepare('SELECT stage_code,stage_name FROM project_stages WHERE project_id=? AND active=1 ORDER BY sort_order,id');$sq->execute([$pid]);$projectStages=$sq->fetchAll();$folder=qltk_od_create_document_folder($projectRow,$docStage,$disciplineRow,$docCode,$docTitle,$od,$projectStages,$areaRow,$buildingRow);if(!empty($folder['webUrl']))$db->prepare('UPDATE documents SET onedrive_folder_url=? WHERE id=?')->execute([$folder['webUrl'],$newDocId]);$_SESSION['doc_notice']=qltk_t('Đã lưu hồ sơ và tạo thư mục OneDrive riêng:').' '.$docCode.' · '.$docTitle.'.';}catch(Throwable $folderError){$_SESSION['doc_notice']=qltk_t('Hồ sơ đã lưu trong QLTK nhưng chưa tạo được thư mục OneDrive: ').$folderError->getMessage();}}
  }
  elseif($action==='submission'){$did=(int)$_POST['document_id'];$rev=trim($_POST['revision']);$q=$db->prepare('INSERT INTO submissions(document_id,revision,submitted_at,status,onedrive_url,notes,created_by) VALUES(?,?,?,?,?,?,?)');$q->execute([$did,$rev,$_POST['submitted_at']?:null,trim($_POST['status']),trim($_POST['url']),trim($_POST['notes']),$_SESSION['uid']]);$db->prepare('UPDATE documents SET current_revision=?,current_status=? WHERE id=?')->execute([$rev,trim($_POST['status']),$did]);}
  elseif($action==='review'){$q=$db->prepare('INSERT INTO reviews(submission_id,discipline,criterion_text,reviewer,result,comments,due_date) VALUES(?,?,?,?,?,?,?)');$q->execute([(int)$_POST['submission_id'],trim($_POST['discipline']),trim($_POST['criterion_text']),trim($_POST['reviewer']),trim($_POST['result']),trim($_POST['comments']),$_POST['due_date']?:null]);}
  elseif($action==='approval'){$q=$db->prepare('INSERT INTO approvals(project_id,package_title,stage,ttr_number,ttr_date,status,decision_ref,decision_date,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?)');$q->execute([(int)$_POST['project_id'],trim($_POST['package_title']),trim($_POST['stage']),trim($_POST['ttr_number']),$_POST['ttr_date']?:null,trim($_POST['status']),trim($_POST['decision_ref']),$_POST['decision_date']?:null,trim($_POST['notes']),$_SESSION['uid']]);}
  elseif($action==='release'){$q=$db->prepare('INSERT INTO releases(approval_id,release_code,released_at,recipients,purpose,bundle_url,notes) VALUES(?,?,?,?,?,?,?)');$q->execute([(int)$_POST['approval_id'],trim($_POST['release_code']),$_POST['released_at']?:null,trim($_POST['recipients']),trim($_POST['purpose']),trim($_POST['bundle_url']),trim($_POST['notes'])]);}
  elseif($action==='package'){$q=$db->prepare('INSERT INTO consultant_packages(project_id,consultant,tor_url,tender_schedule,design_stages,fee_breakdown,contract_ref,contract_value,status,notes) VALUES(?,?,?,?,?,?,?,?,?,?)');$q->execute([(int)$_POST['project_id'],trim($_POST['consultant']),trim($_POST['tor_url']),trim($_POST['tender_schedule']),trim($_POST['design_stages']),trim($_POST['fee_breakdown']),trim($_POST['contract_ref']),$_POST['contract_value']!==''?$_POST['contract_value']:null,trim($_POST['status']),trim($_POST['notes'])]);}
  elseif($action==='payment'){$q=$db->prepare('INSERT INTO payments(package_id,stage,milestone,contract_percent,amount,product_status,request_date,status,notes) VALUES(?,?,?,?,?,?,?,?,?)');$q->execute([(int)$_POST['package_id'],trim($_POST['stage']),trim($_POST['milestone']),$_POST['contract_percent']!==''?$_POST['contract_percent']:null,$_POST['amount']!==''?$_POST['amount']:null,trim($_POST['product_status']),$_POST['request_date']?:null,trim($_POST['status']),trim($_POST['notes'])]);}
  elseif($action==='tender_score'){$q=$db->prepare('INSERT INTO tender_scores(project_id,bidder,criterion,max_score,score,comment,evaluated_by) VALUES(?,?,?,?,?,?,?)');$q->execute([(int)$_POST['project_id'],trim($_POST['bidder']),trim($_POST['criterion']),$_POST['max_score'],$_POST['score'],trim($_POST['comment']),$_SESSION['name']]);}
  header('Location: index.php?page='.rawurlencode($_POST['return_page']??'home'));exit;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=(strpos((string)$action,'onedrive_')===0||$action==='delete_project')?$e->getMessage():qltk_t('Không lưu được. Kiểm tra dữ liệu nhập và mã dự án/hồ sơ.');}}}
}
$page=$_GET['page']??'home';
if(in_array((string)$page,['disciplines','project_setup','project_definition'],true)){header('Location: project_structure.php');exit;}
require_once __DIR__.'/app_nav.php';
$navRoles=qltk_nav_roles($db);
if(empty($_SESSION['uid'])){ /* login form is rendered below */ }
elseif(!$navRoles['admin']){
 if($navRoles['director']||$navRoles['project_lead']||$navRoles['specialist']){header('Location: dashboard.php');exit;}
 http_response_code(403);exit(qltk_t('Tài khoản chưa được phân công chức năng trong QLTK.'));
}
$docNotice=$_SESSION['doc_notice']??'';unset($_SESSION['doc_notice']);
if($page==='onedrive' && !$navRoles['admin']){http_response_code(403);exit(qltk_t('Chỉ Admin hệ thống được cấu hình OneDrive.'));}
$odPageData=qltk_od_read();
$odConnected=!empty($odPageData['access_token']);
$odStorageUsage=null;$odStorageError='';
if($page==='onedrive'&&$odConnected){try{$odStorageUsage=qltk_od_storage_usage($odPageData,false);}catch(Throwable $storageError){$odStorageError=$storageError->getMessage();}}
$odStorageLimit=(float)($odPageData['storage_limit_gb']??250);$odStorageAlert=(int)($odPageData['storage_alert_percent']??95);
$odNotice=$_SESSION['od_notice']??'';unset($_SESSION['od_notice']);
$odLastUpload=$_SESSION['od_last_upload']??null;unset($_SESSION['od_last_upload']);
if(empty($_SESSION['uid'])){if(($_GET['screen']??'')!=='login'&&$_SERVER['REQUEST_METHOD']!=='POST'){header('Location: index.php?screen=login',true,302);exit;}$loginLang=qltk_language();?><!doctype html><html lang="<?=h($loginLang==='zh'?'zh-CN':$loginLang)?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h(qltk_t('Đăng nhập'))?> · QLTK</title><style>body{font:16px Arial;background:#f3f6fb;color:#17304e}.box{max-width:420px;margin:10vh auto;background:#fff;padding:30px;border-radius:16px;box-shadow:0 8px 32px #17375e18}input{box-sizing:border-box;width:100%;padding:12px;margin:7px 0 16px;border:1px solid #c9d5e5;border-radius:8px}button{background:#1458a6;color:white;border:0;padding:12px 18px;border-radius:8px;font-weight:bold}.err{color:#9b1c1c}.lang{display:flex;justify-content:flex-end;margin-bottom:12px}.lang select{padding:7px 10px;border:1px solid #c9d5e5;border-radius:8px;background:#fff;color:#17304e}</style><div class="box"><form class="lang" method="post" action="set_language.php"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="return_to" value="index.php?screen=login"><select name="ui_language" aria-label="Language" onchange="this.form.submit()"><option value="vi"<?=$loginLang==='vi'?' selected':''?>><?=qltk_t('🇻🇳 Tiếng Việt')?></option><option value="en"<?=$loginLang==='en'?' selected':''?>>🇬🇧 English</option><option value="zh"<?=$loginLang==='zh'?' selected':''?>>🇨🇳 中文</option></select></form><h1><?=h($cfg['app_name'])?></h1><p><?=h(qltk_t('Đăng nhập để quản lý hồ sơ dự án.'))?></p><?php if($error):?><p class="err"><?=h(qltk_t($error))?></p><?php endif?><form method="post" action="index.php?screen=login" autocomplete="off"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><label><?=h(qltk_t('Email'))?></label><input type="email" name="email" autocomplete="off" autocapitalize="none" spellcheck="false" required><label><?=h(qltk_t('Mật khẩu'))?></label><input type="password" name="password" autocomplete="off" required><button name="login" value="1"><?=h(qltk_t('Đăng nhập'))?></button></form><p><a href="forgot_password.php"><?=h(qltk_t('Quên mật khẩu?'))?></a></p></div></html><?php exit;}
$projects=$db->query('SELECT * FROM projects WHERE archived_at IS NULL ORDER BY created_at DESC')->fetchAll();
$archivedProjects=$db->query('SELECT p.*,u.name archived_by_name FROM projects p LEFT JOIN users u ON u.id=p.archived_by WHERE p.archived_at IS NOT NULL ORDER BY p.archived_at DESC')->fetchAll();
$projectAreas=$db->query('SELECT a.*,p.code project_code,p.name project_name FROM project_areas a JOIN projects p ON p.id=a.project_id WHERE p.archived_at IS NULL ORDER BY p.name,a.sort_order,a.name')->fetchAll();
$projectBuildings=$db->query('SELECT b.*,a.name area_name,p.code project_code,p.name project_name FROM project_buildings b JOIN projects p ON p.id=b.project_id LEFT JOIN project_areas a ON a.id=b.area_id WHERE p.archived_at IS NULL ORDER BY p.name,a.sort_order,b.sort_order,b.name')->fetchAll();
$projectStages=$db->query('SELECT s.*,p.code project_code,p.name project_name FROM project_stages s JOIN projects p ON p.id=s.project_id WHERE s.active=1 AND p.archived_at IS NULL ORDER BY p.name,s.sort_order,s.id')->fetchAll();
$projectCodeComponents=$db->query('SELECT c.*,p.name project_name FROM project_code_components c JOIN projects p ON p.id=c.project_id WHERE p.archived_at IS NULL ORDER BY p.name,c.sort_order,c.id')->fetchAll();
$disciplines=$db->query('SELECT * FROM disciplines WHERE active=1 ORDER BY sort_order,name')->fetchAll();
$projectDisciplineRows=$db->query('SELECT pd.project_id,d.id AS discipline_id FROM project_disciplines pd JOIN disciplines d ON d.id=pd.discipline_id JOIN projects p ON p.id=pd.project_id WHERE p.archived_at IS NULL ORDER BY d.sort_order,d.name')->fetchAll();
$projectDisciplineMap=[];foreach($projectDisciplineRows as $pdr){$projectDisciplineMap[(int)$pdr['project_id']][]=(int)$pdr['discipline_id'];}
$disciplineNames=[];foreach($disciplines as $disciplineRow){$disciplineNames[(int)$disciplineRow['id']]=$disciplineRow['name'];}
$projectDisciplineOptions=[];foreach($projectDisciplineMap as $projectId=>$disciplineIds){foreach($disciplineIds as $disciplineId){if(isset($disciplineNames[$disciplineId]))$projectDisciplineOptions[$projectId][]=['id'=>$disciplineId,'name'=>$disciplineNames[$disciplineId]];}}
$docs=$db->query('SELECT d.*,p.name project_name FROM documents d JOIN projects p ON p.id=d.project_id WHERE p.archived_at IS NULL ORDER BY d.updated_at DESC')->fetchAll();
$subs=$db->query('SELECT s.*,d.title,d.doc_code,d.discipline,d.stage,p.name project_name FROM submissions s JOIN documents d ON d.id=s.document_id JOIN projects p ON p.id=d.project_id WHERE p.archived_at IS NULL ORDER BY s.created_at DESC')->fetchAll();
$approvals=$db->query('SELECT a.*,p.name project_name FROM approvals a JOIN projects p ON p.id=a.project_id WHERE p.archived_at IS NULL ORDER BY a.created_at DESC')->fetchAll();
$packages=$db->query('SELECT c.*,p.name project_name FROM consultant_packages c JOIN projects p ON p.id=c.project_id WHERE p.archived_at IS NULL ORDER BY c.created_at DESC')->fetchAll();
$reviews=$db->query('SELECT r.*,s.revision,d.title,d.doc_code FROM reviews r JOIN submissions s ON s.id=r.submission_id JOIN documents d ON d.id=s.document_id ORDER BY r.reviewed_at DESC')->fetchAll();
function options($rows,$id,$label){foreach($rows as $r)echo '<option value="'.h($r[$id]).'">'.h($r[$label]).'</option>';}
function field($label,$name,$type='text',$required=false,$placeholder=''){echo '<label>'.h($label).'<input type="'.h($type).'" name="'.h($name).'" '.($required?'required':'').' placeholder="'.h($placeholder).'"></label>';}
function area($label,$name){echo '<label>'.h($label).'<textarea name="'.h($name).'" rows="2"></textarea></label>';}
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($cfg['app_name'])?></title><style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}header{background:white;border-bottom:1px solid var(--line);padding:15px 22px;display:flex;justify-content:space-between;align-items:center;position:sticky;top:0;z-index:3}header strong{font-size:19px;color:var(--blue)}header small{color:var(--muted)}.wrap{max-width:1250px;margin:22px auto;padding:0 16px}.nav{display:flex;gap:8px;overflow:auto;margin-bottom:18px}.nav a{white-space:nowrap;text-decoration:none;background:#fff;color:var(--ink);padding:10px 13px;border-radius:9px;border:1px solid var(--line)}.nav a.active{background:var(--blue);color:white}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px;box-shadow:0 2px 9px #17375e08}.card h2,.card h3{margin:0 0 14px}.stat{font-size:26px;font-weight:bold;color:var(--blue)}.muted{color:var(--muted)}form label{display:block;font-size:13px;font-weight:bold;margin:10px 0;color:#455971}input,select,textarea{width:100%;padding:10px;margin-top:5px;border:1px solid #cbd6e3;border-radius:7px;font:14px Arial;color:var(--ink);background:#fff}button,.btn{background:var(--blue);color:white;border:0;border-radius:7px;padding:10px 14px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block;margin-top:7px}table{border-collapse:collapse;width:100%;background:#fff}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;color:#52657c;background:#f7f9fc}td{font-size:13px}a{color:var(--blue)}.scroll{overflow:auto}.notice{background:#fff7df;border:1px solid #f1d88b;padding:11px 14px;border-radius:9px;margin-bottom:14px}.error{background:#fff0f0;color:#8e2525;padding:10px;border-radius:8px}.cols{display:grid;grid-template-columns:1fr 1fr;gap:14px}@media(max-width:700px){.cols{grid-template-columns:1fr}header{padding:12px}.wrap{margin:14px auto}.card{padding:14px}}
</style><?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, $page, (string)($cfg['app_name'] ?? 'QLTK')); ?><main class="wrap">
<?php if($page==='onedrive'):?>
<section class="card">
<h2><?=qltk_t('Kết nối OneDrive')?></h2>
<p class="muted"><?=qltk_t('QLTK chỉ sử dụng thư mục thử nghiệm')?> <b>QLTK_test</b><?=qltk_t('. Tệp được gửi trực tiếp từ trình duyệt qua hosting tới OneDrive; không lưu thành tệp hồ sơ trên hosting.')?></p>
<?php if($odNotice):?><p class="notice"><?=h(qltk_t($odNotice))?></p><?php endif?>
<?php if($error):?><p class="error"><?=h(qltk_t($error))?></p><?php endif?>
<p><?=qltk_t('Trạng thái:')?> <b><?= $odConnected ? qltk_t('Đã kết nối Microsoft') : qltk_t('Chưa kết nối') ?></b></p>
<div class="cols">
<div>
<h3><?=qltk_t('1. Cấu hình ứng dụng Microsoft')?></h3>
<p class="muted"><?=qltk_t('Client ID đã được tích hợp trong bản thử nghiệm. Nhập Client Secret vào ô bên dưới. Giá trị được gửi bằng POST và lưu ngoài thư mục public_html; không hiển thị lại trên màn hình.')?></p>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="action" value="onedrive_save">
<input type="hidden" name="return_page" value="onedrive">
<label>Client Secret<input type="password" name="client_secret" autocomplete="new-password" placeholder="<?=!empty($odPageData['client_secret'])?qltk_t('Đã lưu — chỉ nhập khi cần thay mới'):qltk_t('Dán Client Secret Value vào đây')?>"></label>
<button type="submit"><?=qltk_t('Lưu cấu hình an toàn')?></button>
</form>
</div>
<div>
<h3><?=qltk_t('2. Xác thực tài khoản OneDrive')?></h3>
<p class="muted"><?=qltk_t('Sau khi lưu Client Secret, nhấn nút dưới đây và đăng nhập tài khoản Microsoft đã tạo ứng dụng. QLTK xin quyền Files.ReadWrite để tải tệp lên.')?></p>
<?php if(!empty($odPageData['client_secret'])):?><a class="btn" href="index.php?od_connect=1"><?=qltk_t('Kết nối / cấp quyền Microsoft')?></a><?php else:?><p class="muted"><?=qltk_t('Hãy hoàn thành bước 1 trước.')?></p><?php endif?>
</div>
</div>
</section>
<section class="card">
<h2><?=qltk_t('3. Dung lượng lưu trữ dành riêng cho QLTK')?></h2>
<p class="muted"><?=qltk_t('Chỉ tính dữ liệu bên trong thư mục')?> <b>QLTK_test</b><?=qltk_t('; không tính tệp cá nhân hoặc dữ liệu khác trong OneDrive.')?></p>
<form method="post" class="cols" style="align-items:end">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="action" value="onedrive_storage_save">
<label><?=qltk_t('Giới hạn QLTK (GB)')?><input type="number" name="storage_limit_gb" min="1" max="100000" step="1" value="<?=h($odStorageLimit)?>" required></label>
<label><?=qltk_t('Cảnh báo khi sử dụng đạt (%)')?><input type="number" name="storage_alert_percent" min="50" max="100" step="1" value="<?=h($odStorageAlert)?>" required></label>
<div><button type="submit"><?=qltk_t('Lưu giới hạn')?></button></div>
</form>
<?php if($odConnected):?>
<?php if($odStorageUsage):$usedBytes=(int)$odStorageUsage['used_bytes'];$limitBytes=max(1,(int)round($odStorageUsage['limit_gb']*1073741824));$usedPercent=100*$usedBytes/$limitBytes;$isStorageAlert=$usedPercent>=$odStorageUsage['alert_percent'];?>
<div style="margin-top:14px;padding:14px;border:1px solid <?=$isStorageAlert?'#d97706':'#dbe4ef'?>;border-radius:10px">
<div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap"><b><?=qltk_t('Đã sử dụng')?></b><b><?=h(number_format($usedBytes/1073741824,2))?> GB / <?=h(number_format($odStorageUsage['limit_gb'],0))?> GB (<?=h(number_format($usedPercent,1))?>%)</b></div>
<div style="height:12px;background:#e8edf4;border-radius:20px;overflow:hidden;margin:10px 0"><div style="height:100%;width:<?=h(min(100,$usedPercent))?>%;background:<?=$isStorageAlert?'#d97706':'#16845b'?>"></div></div>
<?php if($isStorageAlert):?><p class="error"><b><?=qltk_t('Cảnh báo dung lượng:')?></b> <?=qltk_t('QLTK đã sử dụng')?> <?=h(number_format($usedPercent,1))?><?=qltk_t('%, đạt/vượt ngưỡng')?> <?=h($odStorageUsage['alert_percent'])?><?=qltk_t('%. Cần tăng hạn mức hoặc dọn dữ liệu trong thư mục QLTK.')?></p><?php else:?><p class="muted"><?=qltk_t('Còn')?> <?=h(number_format(max(0,$limitBytes-$usedBytes)/1073741824,2))?> <?=qltk_t('GB trước khi chạm giới hạn. Ngưỡng cảnh báo:')?> <?=h($odStorageUsage['alert_percent'])?>%.</p><?php endif?>
<p class="muted"><?=qltk_t('Cập nhật lúc')?> <?=h(date('d/m/Y H:i:s',(int)$odStorageUsage['checked_at']))?>.</p>
</div>
<?php elseif($odStorageError):?><p class="error"><?=qltk_t('Không đọc được dung lượng:')?> <?=h($odStorageError)?></p><?php endif?>
<form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="onedrive_storage_refresh"><button class="secondary" type="submit"><?=qltk_t('Cập nhật dung lượng ngay')?></button></form>
<?php else:?><p class="muted"><?=qltk_t('Kết nối OneDrive để xem dung lượng đã sử dụng.')?></p><?php endif?>
</section>
<section class="card">
<h2><?=qltk_t('4. Thử tải tệp lên thư mục QLTK_test')?></h2>
<?php if($odConnected):?>
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="action" value="onedrive_upload">
<label><?=qltk_t('Chọn tệp (tối đa 4 MB)')?><input type="file" name="od_file" required></label>
<button type="submit"><?=qltk_t('Tải lên OneDrive')?></button>
</form>
<?php else:?><p class="muted"><?=qltk_t('Cần kết nối Microsoft thành công trước khi thử tải tệp.')?></p><?php endif?>
<?php if(is_array($odLastUpload)):?>
<p class="notice"><?=qltk_t('Đã tải lên:')?> <b><?=h($odLastUpload['name']??'')?></b> · <?=h(number_format((int)($odLastUpload['size']??0)))?> bytes</p>
<?php if(!empty($odLastUpload['webUrl'])):?><p><a href="<?=h($odLastUpload['webUrl'])?>" target="_blank" rel="noopener"><?=qltk_t('Mở tệp trên OneDrive')?></a></p><?php endif?>
<?php endif?>
</section>
<section class="card">
<h2><?=qltk_t('5. Cấu trúc thư mục OneDrive theo dự án')?></h2>
<p class="muted"><?=qltk_t('Tạo thư mục theo cùng logic QLTK: dự án → hồ sơ thiết kế → giai đoạn → bộ môn; tách riêng hồ sơ trình duyệt và bộ phát hành. Tên thư mục có số thứ tự và tên tiếng Việt không dấu để dễ nhận biết khi mở OneDrive trực tiếp.')?></p>
<div class="notice"><b>QLTK_test / 01_DU_AN / MÃ DỰ ÁN - TÊN DỰ ÁN</b><br>
&nbsp;&nbsp;1. HS thiết kế / Giai đoạn / Bộ môn / BY TVTK · PENDING_REVIEW · CURRENT · ARCHIVE<br>
&nbsp;&nbsp;2. PHÁT HÀNH / Giai đoạn / Đơn vị nhận / Đợt phát hành<br>
&nbsp;&nbsp;0. BẢN NHÁP · 3. TÀI LIỆU THAM CHIẾU · 4. HỒ SƠ KHÁC</div>
<?php if($odConnected):?>
<?php foreach($projects as $p):?><div style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;border-top:1px solid #e5ebf2;padding:10px 0">
<div><b><?=h($p['code'].' · '.$p['name'])?></b><?php if(!empty($p['onedrive_folder_url'])):?> · <a href="<?=safe_url($p['onedrive_folder_url'])?>" target="_blank" rel="noopener"><?=qltk_t('Mở thư mục dự án')?></a><?php endif?></div>
<div style="display:flex;gap:7px;flex-wrap:wrap"><a class="btn" href="onedrive_structure_requests.php"><?=qltk_t('Xem đề xuất đã duyệt / thực hiện')?></a><form method="post" onsubmit="return confirm('Chuyển các phiên bản cũ hơn CURRENT của dự án này từ PENDING_REVIEW/CURRENT sang ARCHIVE? Phiên bản mới hơn đang chờ duyệt sẽ được giữ nguyên.');"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="onedrive_archive_old_versions"><input type="hidden" name="project_id" value="<?=h($p['id'])?>"><button class="secondary" type="submit"><?=qltk_t('Rà soát phiên bản cũ → ARCHIVE')?></button></form></div>
</div><?php endforeach?>
<?php else:?><p class="muted"><?=qltk_t('Kết nối OneDrive thành công để tạo cấu trúc thư mục.')?></p><?php endif?>
</section>
<?php elseif($page==='home'):?><div class="grid"><section class="card"><div class="muted"><?=qltk_t('Dự án')?></div><div class="stat"><?=count($projects)?></div></section><section class="card"><div class="muted"><?=qltk_t('Hồ sơ trong danh mục')?></div><div class="stat"><?=count($docs)?></div></section><section class="card"><div class="muted"><?=qltk_t('Lần nộp')?></div><div class="stat"><?=count($subs)?></div></section><section class="card"><div class="muted"><?=qltk_t('Bộ trình/phê duyệt')?></div><div class="stat"><?=count($approvals)?></div></section></div><section class="card"><h2><?=qltk_t('Tiến độ hồ sơ gần đây')?></h2><div class="scroll"><table><tr><th><?=qltk_t('Dự án')?></th><th><?=qltk_t('Mã/Tên hồ sơ')?></th><th><?=qltk_t('Giai đoạn')?></th><th><?=qltk_t('Bộ môn')?></th><th><?=qltk_t('Phiên bản')?></th><th><?=qltk_t('Trạng thái')?></th></tr><?php foreach(array_slice($docs,0,12) as $d):?><tr><td><?=h($d['project_name'])?></td><td><?=h($d['doc_code'].' · '.$d['title'])?></td><td><?=h($d['stage'])?></td><td><?=h($d['discipline'])?></td><td><?=h($d['current_revision'])?></td><td><?=h($d['current_status'])?></td></tr><?php endforeach?></table></div></section>
<?php elseif($page==='projects'):?><div class="cols"><section class="card"><h2><?=qltk_t('Tạo dự án')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project"><input type="hidden" name="return_page" value="projects"><?php field('Mã dự án','code','text',true);field('Tên dự án','name','text',true);field('Loại hình','project_type','text',false,'Nhà ở / khách sạn / công nghiệp');field('Đơn vị đề xuất','owner_company');area('Mô tả','description');?><button><?=qltk_t('Lưu dự án')?></button></form></section><section class="card"><h2><?=qltk_t('Dự án đang thực hiện')?></h2><p class="muted"><?=qltk_t('Lưu trữ dự án đã hoàn thành sẽ ẩn dự án khỏi các màn hình nghiệp vụ và danh sách chọn Project. Toàn bộ dữ liệu QLTK và thư mục OneDrive vẫn được giữ nguyên; có thể khôi phục bất cứ lúc nào.')?></p><?php $archiveNotice=$_SESSION['project_archive_notice']??'';unset($_SESSION['project_archive_notice']);if($archiveNotice):?><p class="notice"><?=h($archiveNotice)?></p><?php endif?><?php $deleteNotice=$_SESSION['project_delete_notice']??'';unset($_SESSION['project_delete_notice']);if($deleteNotice):?><p class="notice"><?=h($deleteNotice)?></p><?php endif?><?php foreach($projects as $p):?><div style="border-bottom:1px solid var(--line);padding:12px 0"><b><?=h($p['code'])?> · <?=h($p['name'])?></b><br><span class="muted"><?=h($p['project_type'])?> · <?=h($p['status'])?></span><form method="post" style="margin-top:9px;display:inline-block" onsubmit="return confirm('Lưu trữ dự án <?=h($p['code'])?>? Dữ liệu không bị xóa và dự án sẽ ẩn khỏi các màn hình nghiệp vụ.');"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="archive_project"><input type="hidden" name="project_id" value="<?=h($p['id'])?>"><button type="submit" class="secondary"><?=qltk_t('Đưa vào lưu trữ')?></button></form><details style="margin-top:9px"><summary style="color:#9b1c1c;cursor:pointer;font-weight:bold"><?=qltk_t('Xóa vĩnh viễn (chỉ dùng cho dữ liệu thử nghiệm)…')?></summary><form method="post" style="margin-top:10px" onsubmit="return confirm('CẢNH BÁO: Xóa vĩnh viễn dự án <?=h($p['code'])?> và toàn bộ dữ liệu QLTK liên quan? Thư mục OneDrive sẽ không bị xóa.');"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="delete_project"><input type="hidden" name="project_id" value="<?=h($p['id'])?>"><label><?=qltk_t('Nhập lại chính xác mã dự án')?> <b><?=h($p['code'])?></b> <?=qltk_t('để xác nhận')?><input name="confirm_project_code" required autocomplete="off" placeholder="<?=h($p['code'])?>"></label><button type="submit" style="background:#a52828"><?=qltk_t('Xóa vĩnh viễn dữ liệu QLTK')?></button></form></details></div><?php endforeach?><?php if(!$projects):?><p class="muted"><?=qltk_t('Không có dự án đang thực hiện.')?></p><?php endif?></section><section class="card"><h2><?=qltk_t('Dự án lưu trữ')?></h2><p class="muted"><?=qltk_t('Dự án lưu trữ không xuất hiện trong các danh sách chọn hoặc công việc đang xử lý.')?></p><?php foreach($archivedProjects as $p):?><div style="border-bottom:1px solid var(--line);padding:12px 0"><b><?=h($p['code'])?> · <?=h($p['name'])?></b><br><span class="muted"><?=h($p['project_type'])?> · <?=qltk_t('· Lưu trữ lúc')?> <?=h($p['archived_at'])?><?=!empty($p['archived_by_name'])?' · Bởi '.h($p['archived_by_name']):''?></span><form method="post" style="margin-top:9px" onsubmit="return confirm('Khôi phục dự án <?=h($p['code'])?>? Dự án sẽ xuất hiện lại trong các màn hình nghiệp vụ.');"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="restore_project"><input type="hidden" name="project_id" value="<?=h($p['id'])?>"><button type="submit"><?=qltk_t('Khôi phục dự án')?></button></form></div><?php endforeach?><?php if(!$archivedProjects):?><p class="muted"><?=qltk_t('Chưa có dự án nào được lưu trữ.')?></p><?php endif?></section></div>
<?php elseif($page==='disciplines'):?>
<section class="card"><h2><?=qltk_t('Danh mục bộ môn')?></h2><p class="muted"><?=qltk_t('Admin hệ thống có thể đổi mã và tên hiển thị. Mã/ tên mới sẽ áp dụng cho các lần lập hồ sơ và cấu hình tiếp theo; ID bộ môn được giữ nguyên để bảo toàn phân công và liên kết dữ liệu. Ví dụ: AR – Kiến trúc, ST – Kết cấu.')?></p></section>
<section class="card"><div class="scroll"><table><tr><th><?=qltk_t('Mã bộ môn')?></th><th><?=qltk_t('Tên hiển thị')?></th><th><?=qltk_t('Phạm vi')?></th><th><?=qltk_t('Cập nhật')?></th></tr>
<?php foreach($disciplines as $d):?><tr><td colspan="4"><form method="post" style="display:grid;grid-template-columns:minmax(90px,150px) minmax(160px,1fr) minmax(90px,130px) auto;gap:8px;align-items:center"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="discipline_update"><input type="hidden" name="return_page" value="disciplines"><input type="hidden" name="discipline_id" value="<?=h($d['id'])?>"><input name="code" value="<?=h($d['code'])?>" required maxlength="20" pattern="[A-Za-z0-9_]{2,20}" title="2–20 ký tự: chữ, số, gạch dưới"><input name="name" value="<?=h($d['name'])?>" required maxlength="140"><span class="muted"><?=((int)$d['is_core']===1)?'Bộ môn cốt lõi':'Bộ môn mở rộng'?></span><button type="submit"><?=qltk_t('Lưu')?></button></form></td></tr><?php endforeach?></table></div></section>
<?php elseif($page==='project_setup'):?><section class="card"><h2><?=qltk_t('Cấu hình bộ môn theo dự án')?></h2><p class="muted"><?=qltk_t('Mỗi dự án mặc định có Kiến trúc, Kết cấu và Cơ điện. Có thể bật thêm các bộ môn cần thiết cho từng dự án.')?></p></section><div class="grid"><?php foreach($projects as $p):$activeIds=$projectDisciplineMap[(int)$p['id']]??[];?><section class="card"><h3><?=h($p['code'].' · '.$p['name'])?></h3><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project_disciplines"><input type="hidden" name="return_page" value="project_setup"><input type="hidden" name="project_id" value="<?=h($p['id'])?>"><div class="grid"><?php foreach($disciplines as $d):?><label style="display:flex;align-items:center;gap:8px;font-weight:normal;margin:5px 0"><input style="width:auto;margin:0" type="checkbox" name="discipline_ids[]" value="<?=h($d['id'])?>" <?=in_array((int)$d['id'],$activeIds,true)?'checked':''?>><?=h($d['name'])?><?php if((int)$d['is_core']===1):?> <small class="muted"><?=qltk_t('(cốt lõi)')?></small><?php endif?></label><?php endforeach?></div><button><?=qltk_t('Lưu bộ môn dự án')?></button></form></section><?php endforeach?></div>
<?php elseif($page==='project_definition'):?>
<section class="card"><h2><?=qltk_t('Định nghĩa dự án')?></h2><p class="muted"><?=qltk_t('Khai báo cấu trúc khu vực – công trình và cấu hình các thành phần ghép mã hồ sơ riêng cho từng dự án. Khu vực có thể để trống; công trình có thể gắn trực tiếp với dự án hoặc nằm trong một khu vực.')?></p></section>
<?php foreach($projects as $p):$pid=(int)$p['id'];$areasForProject=array_values(array_filter($projectAreas,function($x)use($pid){return (int)$x['project_id']===$pid;}));$buildingsForProject=array_values(array_filter($projectBuildings,function($x)use($pid){return (int)$x['project_id']===$pid;}));$componentsForProject=array_values(array_filter($projectCodeComponents,function($x)use($pid){return (int)$x['project_id']===$pid;}));?>
<section class="card"><h2><?=h($p['code'].' · '.$p['name'])?></h2>
<div class="cols">
<div><h3><?=qltk_t('Khu vực trong dự án')?></h3><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project_area"><input type="hidden" name="return_page" value="project_definition"><input type="hidden" name="project_id" value="<?=h($pid)?>"><?php field('Mã khu vực','code','text',true,'VD: KV01');field('Tên khu vực','name','text',true,'VD: Khu nghỉ dưỡng phía Bắc');field('Thứ tự','sort_order','number');?><button><?=qltk_t('Thêm khu vực')?></button></form>
<?php if($areasForProject):?><div class="scroll"><table><tr><th><?=qltk_t('Sửa mã/tên khu vực')?></th><th><?=qltk_t('Thứ tự')?></th><th></th></tr><?php foreach($areasForProject as $a):?><tr><td><form method="post" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project_area_update"><input type="hidden" name="return_page" value="project_definition"><input type="hidden" name="project_id" value="<?=h($pid)?>"><input type="hidden" name="area_id" value="<?=h($a['id'])?>"><input style="width:90px" name="code" value="<?=h($a['code'])?>" required><input style="min-width:150px;flex:1" name="name" value="<?=h($a['name'])?>" required></td><td><input style="width:65px" type="number" name="sort_order" value="<?=h($a['sort_order'])?>"></td><td><button type="submit"><?=qltk_t('Lưu sửa')?></button></form></td></tr><?php endforeach?></table></div><?php else:?><p class="muted"><?=qltk_t('Chưa khai báo khu vực. Có thể bỏ qua nếu dự án không chia khu vực.')?></p><?php endif?></div>
<div><h3><?=qltk_t('Công trình')?></h3><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project_building"><input type="hidden" name="return_page" value="project_definition"><input type="hidden" name="project_id" value="<?=h($pid)?>"><label><?=qltk_t('Khu vực (không bắt buộc)')?><select name="area_id"><option value="0"><?=qltk_t('-- Không thuộc khu vực --')?></option><?php foreach($areasForProject as $a):?><option value="<?=h($a['id'])?>"><?=h($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></label><?php field('Mã công trình','code','text',true,'VD: CT01');field('Tên công trình','name','text',true,'VD: Khách sạn chính');field('Thứ tự','sort_order','number');?><button><?=qltk_t('Thêm công trình')?></button></form>
<?php if($buildingsForProject):?><div class="scroll"><table><tr><th><?=qltk_t('Sửa công trình')?></th><th><?=qltk_t('Khu vực')?></th><th><?=qltk_t('Thứ tự')?></th><th></th></tr><?php foreach($buildingsForProject as $b):?><tr><td><form method="post" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project_building_update"><input type="hidden" name="return_page" value="project_definition"><input type="hidden" name="project_id" value="<?=h($pid)?>"><input type="hidden" name="building_id" value="<?=h($b['id'])?>"><input style="width:90px" name="code" value="<?=h($b['code'])?>" required><input style="min-width:150px;flex:1" name="name" value="<?=h($b['name'])?>" required></td><td><select name="area_id" style="min-width:130px"><option value="0"><?=qltk_t('-- Không thuộc KV --')?></option><?php foreach($areasForProject as $a):?><option value="<?=h($a['id'])?>" <?=((int)$b['area_id']===(int)$a['id'])?'selected':''?>><?=h($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></td><td><input style="width:65px" type="number" name="sort_order" value="<?=h($b['sort_order'])?>"></td><td><button type="submit"><?=qltk_t('Lưu sửa')?></button></form></td></tr><?php endforeach?></table></div><?php else:?><p class="muted"><?=qltk_t('Chưa khai báo công trình.')?></p><?php endif?></div>
</div><div style="border-top:1px solid var(--line);margin-top:18px;padding-top:14px"><h3><?=qltk_t('Cấu trúc thành phần mã hồ sơ')?></h3><p class="muted"><?=qltk_t('Bật các thành phần cần dùng và đặt thứ tự. Thành phần mới có thể thêm theo yêu cầu của dự án.')?></p>
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project_code_config"><input type="hidden" name="return_page" value="project_definition"><input type="hidden" name="project_id" value="<?=h($pid)?>"><div class="scroll"><table><tr><th><?=qltk_t('Dùng')?></th><th><?=qltk_t('Thành phần')?></th><th><?=qltk_t('Nguồn dữ liệu')?></th><th><?=qltk_t('Thứ tự')?></th><th><?=qltk_t('Bắt buộc')?></th></tr><?php foreach($componentsForProject as $c):?><tr><td><input style="width:auto" type="checkbox" name="component_keys[]" value="<?=h($c['component_key'])?>" <?=$c['enabled']?'checked':''?>></td><td><input style="min-width:120px" name="labels[<?=h($c['component_key'])?>]" value="<?=h($c['label'])?>" required></td><td><?=h($c['source_type']==='manual'?'Nhập thủ công':$c['source_type'])?></td><td><input style="width:75px" type="number" name="sort_order[<?=h($c['component_key'])?>]" value="<?=h($c['sort_order'])?>"></td><td><input style="width:auto" type="checkbox" name="required[<?=h($c['component_key'])?>]" value="1" <?=$c['required']?'checked':''?>></td></tr><?php endforeach?></table></div><button><?=qltk_t('Lưu cấu trúc mã')?></button></form>
<form method="post" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;margin-top:10px"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="project_component_add"><input type="hidden" name="return_page" value="project_definition"><input type="hidden" name="project_id" value="<?=h($pid)?>"><div style="flex:1;min-width:200px"><?php field('Thêm thành phần mới','label','text',true,'VD: Gói thầu / phân khu chức năng');?></div><div style="width:100px"><?php field('Thứ tự','sort_order','number',false,'80');?></div><button><?=qltk_t('Thêm thành phần')?></button></form>
</div></section><?php endforeach?>
<?php elseif($page==='documents'):?><?php if($docNotice):?><p class="notice"><?=h($docNotice)?></p><?php endif?><div class="cols"><section class="card"><h2><?=qltk_t('Thêm hồ sơ vào danh mục')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="document"><input type="hidden" name="return_page" value="documents"><label><?=qltk_t('Dự án')?><select id="document_project_id" name="project_id" required><option value=""><?=qltk_t('-- Chọn dự án --')?></option><?php options($projects,'id','name')?></select></label><?php field('Mã hồ sơ','doc_code','text',true);field('Tên hồ sơ','title','text',true);field('Giai đoạn (nếu chưa ánh xạ MPP)','stage','text',false,'Nhập mã giai đoạn nếu chưa chọn bên dưới');?>
<label><?=qltk_t('Khu vực')?><select name="project_area_id"><option value="0"><?=qltk_t('-- Chọn khu vực --')?></option><?php foreach($projectAreas as $a):?><option value="<?=h($a['id'])?>"><?=h($a['project_code'].' · '.$a['code'].' · '.$a['name'])?></option><?php endforeach?></select></label>
<label><?=qltk_t('Công trình')?><select name="project_building_id"><option value="0"><?=qltk_t('-- Chọn công trình --')?></option><?php foreach($projectBuildings as $b):?><option value="<?=h($b['id'])?>"><?=h($b['project_code'].' · '.$b['code'].' · '.$b['name'])?></option><?php endforeach?></select></label>
<label><?=qltk_t('Giai đoạn từ MPP')?><select name="project_stage_id"><option value="0"><?=qltk_t('-- Chọn giai đoạn --')?></option><?php foreach($projectStages as $s):?><option value="<?=h($s['id'])?>"><?=h($s['project_code'].' · '.$s['stage_code'].' · '.$s['stage_name'])?></option><?php endforeach?></select></label>
<label><?=qltk_t('Bộ môn')?><select id="document_discipline_id" name="discipline_id" required disabled><option value=""><?=qltk_t('-- Chọn dự án trước --')?></option></select></label><?php field('Phiên bản hiện tại','revision');field('TVTK','consultant');field('Liên kết OneDrive','url','url');area('Ghi chú','notes');?><button><?=qltk_t('Lưu hồ sơ')?></button></form></section><section class="card"><h2><?=qltk_t('Ghi nhận lần nộp/cập nhật')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="submission"><input type="hidden" name="return_page" value="documents"><label><?=qltk_t('Hồ sơ')?><select name="document_id" required><?php foreach($docs as $d):?><option value="<?=h($d['id'])?>"><?=h($d['doc_code'].' · '.$d['title'].' ('.$d['project_name'].')')?></option><?php endforeach?></select></label><?php field('Phiên bản nộp','revision','text',true);field('Ngày nhận','submitted_at','date');?><label><?=qltk_t('Trạng thái')?><select name="status"><option><?=qltk_t('Đã nhận')?></option><option><?=qltk_t('Đang rà soát')?></option><option><?=qltk_t('Đạt')?></option><option><?=qltk_t('Đạt có điều kiện')?></option><option><?=qltk_t('Chưa đạt')?></option><option><?=qltk_t('Đã trình')?></option><option><?=qltk_t('Đã phát hành')?></option></select></label><?php field('Liên kết OneDrive','url','url');area('Ghi chú','notes');?><button><?=qltk_t('Ghi nhận lần nộp')?></button></form></section></div><section class="card"><h2><?=qltk_t('Danh mục hồ sơ')?></h2><div class="scroll"><table><tr><th><?=qltk_t('Dự án')?></th><th><?=qltk_t('Mã/Tên')?></th><th><?=qltk_t('Giai đoạn')?></th><th><?=qltk_t('Bộ môn')?></th><th><?=qltk_t('Phiên bản')?></th><th><?=qltk_t('Trạng thái')?></th><th><?=qltk_t('Tệp / Thư mục')?></th></tr><?php foreach($docs as $d):?><tr><td><?=h($d['project_name'])?></td><td><?=h($d['doc_code'].' · '.$d['title'])?></td><td><?=h($d['stage'])?></td><td><?=h($d['discipline'])?></td><td><?=h($d['current_revision'])?></td><td><?=h($d['current_status'])?></td><td><?php if($d['onedrive_url']):?><a target="_blank" rel="noopener" href="<?=safe_url($d['onedrive_url'])?>"><?=qltk_t('Tệp')?></a><?php endif?><?php if($d['onedrive_folder_url']):?> <a target="_blank" rel="noopener" href="<?=safe_url($d['onedrive_folder_url'])?>"><?=qltk_t('Thư mục')?></a><?php endif?></td></tr><?php endforeach?></table></div><h3><?=qltk_t('Lịch sử lần nộp')?></h3><div class="scroll"><table><tr><th><?=qltk_t('Hồ sơ')?></th><th><?=qltk_t('Phiên bản')?></th><th><?=qltk_t('Ngày nhận')?></th><th><?=qltk_t('Trạng thái')?></th><th><?=qltk_t('Liên kết')?></th></tr><?php foreach($subs as $s):?><tr><td><?=h($s['doc_code'].' · '.$s['title'])?></td><td><?=h($s['revision'])?></td><td><?=h($s['submitted_at'])?></td><td><?=h($s['status'])?></td><td><?php if($s['onedrive_url']):?><a target="_blank" rel="noopener" href="<?=safe_url($s['onedrive_url'])?>"><?=qltk_t('Mở')?></a><?php endif?></td></tr><?php endforeach?></table></div></section>
<?php elseif($page==='reviews'):?><div class="cols"><section class="card"><h2><?=qltk_t('Ghi nhận kết quả rà soát')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="review"><input type="hidden" name="return_page" value="reviews"><label><?=qltk_t('Lần nộp')?><select name="submission_id" required><?php foreach($subs as $s):?><option value="<?=h($s['id'])?>"><?=h($s['project_name'].' · '.$s['doc_code'].' · '.$s['revision'])?></option><?php endforeach?></select></label><?php field('Bộ môn','discipline','text',true);field('Tiêu chí rà soát','criterion_text');field('Người rà soát','reviewer','text',true);?><label><?=qltk_t('Kết luận')?><select name="result"><option><?=qltk_t('Đạt')?></option><option><?=qltk_t('Đạt có điều kiện')?></option><option><?=qltk_t('Chưa đạt')?></option></select></label><?php area('Ý kiến/yêu cầu chỉnh sửa','comments');field('Hạn xử lý','due_date','date');?><button><?=qltk_t('Lưu kết quả rà soát')?></button></form></section><section class="card"><h2><?=qltk_t('Kết quả đã ghi')?></h2><div class="scroll"><table><tr><th><?=qltk_t('Hồ sơ/phiên bản')?></th><th><?=qltk_t('Bộ môn')?></th><th><?=qltk_t('Tiêu chí')?></th><th><?=qltk_t('Người rà')?></th><th><?=qltk_t('Kết luận')?></th><th><?=qltk_t('Ý kiến')?></th></tr><?php foreach($reviews as $r):?><tr><td><?=h($r['doc_code'].' '.$r['title'].' · '.$r['revision'])?></td><td><?=h($r['discipline'])?></td><td><?=h($r['criterion_text'])?></td><td><?=h($r['reviewer'])?></td><td><?=h($r['result'])?></td><td><?=h($r['comments'])?></td></tr><?php endforeach?></table></div></section></div>
<?php elseif($page==='approvals'):?><div class="cols"><section class="card"><h2><?=qltk_t('Tạo hồ sơ trình Chủ tịch')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="approval"><input type="hidden" name="return_page" value="approvals"><label><?=qltk_t('Dự án')?><select name="project_id" required><?php options($projects,'id','name')?></select></label><?php field('Tên bộ hồ sơ/gói trình','package_title','text',true);field('Giai đoạn','stage','text',true);field('Số TTr','ttr_number');field('Ngày TTr','ttr_date','date');?><label><?=qltk_t('Trạng thái')?><select name="status"><option><?=qltk_t('Đang chuẩn bị TTr')?></option><option><?=qltk_t('Đã trình Chủ tịch')?></option><option><?=qltk_t('Đã phê duyệt')?></option><option><?=qltk_t('Phê duyệt có điều kiện')?></option><option><?=qltk_t('Yêu cầu chỉnh sửa')?></option></select></label><?php field('Số/ký hiệu phê duyệt','decision_ref');field('Ngày phê duyệt','decision_date','date');area('Ghi chú/điều kiện','notes');?><button><?=qltk_t('Lưu hồ sơ trình')?></button></form></section><section class="card"><h2><?=qltk_t('Tạo bộ phát hành')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="release"><input type="hidden" name="return_page" value="approvals"><label><?=qltk_t('Hồ sơ đã trình')?><select name="approval_id" required><?php foreach($approvals as $a):?><option value="<?=h($a['id'])?>"><?=h($a['project_name'].' · '.$a['package_title'].' · '.$a['status'])?></option><?php endforeach?></select></label><?php field('Mã phát hành','release_code','text',true);field('Ngày phát hành','released_at','date');field('Đơn vị/người nhận','recipients');field('Mục đích sử dụng','purpose');field('Liên kết bộ hồ sơ OneDrive','bundle_url','url');area('Ghi chú/email phát hành','notes');?><button><?=qltk_t('Ghi bộ phát hành')?></button></form></section></div><section class="card"><h2><?=qltk_t('Trình duyệt')?></h2><div class="scroll"><table><tr><th><?=qltk_t('Dự án')?></th><th><?=qltk_t('Bộ hồ sơ')?></th><th><?=qltk_t('Giai đoạn')?></th><th>TTr</th><th><?=qltk_t('Trạng thái')?></th><th><?=qltk_t('Phê duyệt')?></th></tr><?php foreach($approvals as $a):?><tr><td><?=h($a['project_name'])?></td><td><?=h($a['package_title'])?></td><td><?=h($a['stage'])?></td><td><?=h($a['ttr_number'].' '.$a['ttr_date'])?></td><td><?=h($a['status'])?></td><td><?=h($a['decision_ref'].' '.$a['decision_date'])?></td></tr><?php endforeach?></table></div><h3><?=qltk_t('Phát hành')?></h3><div class="scroll"><table><tr><th><?=qltk_t('Mã')?></th><th><?=qltk_t('Ngày')?></th><th><?=qltk_t('Người nhận')?></th><th><?=qltk_t('Mục đích')?></th><th><?=qltk_t('Bộ hồ sơ')?></th></tr><?php foreach($db->query('SELECT r.*,a.package_title FROM releases r JOIN approvals a ON a.id=r.approval_id ORDER BY r.created_at DESC') as $r):?><tr><td><?=h($r['release_code'])?></td><td><?=h($r['released_at'])?></td><td><?=h($r['recipients'])?></td><td><?=h($r['purpose'])?></td><td><?php if($r['bundle_url']):?><a target="_blank" rel="noopener" href="<?=safe_url($r['bundle_url'])?>"><?=qltk_t('Mở link')?></a><?php endif?></td></tr><?php endforeach?></table></div></section>
<?php elseif($page==='consultants'):?><div class="cols"><section class="card"><h2><?=qltk_t('Gói mời thầu/lựa chọn TVTK')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="package"><input type="hidden" name="return_page" value="consultants"><label><?=qltk_t('Dự án')?><select name="project_id" required><?php options($projects,'id','name')?></select></label><?php field('TVTK','consultant');field('Liên kết TOR','tor_url','url');area('Tiến độ mời thầu/thực hiện','tender_schedule');area('Giai đoạn thiết kế','design_stages');area('Tỷ lệ chi phí theo giai đoạn','fee_breakdown');field('Số hợp đồng','contract_ref');field('Giá trị hợp đồng','contract_value','number');?><label><?=qltk_t('Trạng thái')?><select name="status"><option><?=qltk_t('Chuẩn bị mời thầu')?></option><option><?=qltk_t('Đang mời thầu')?></option><option><?=qltk_t('Đang chấm kỹ thuật')?></option><option><?=qltk_t('Đã lựa chọn TVTK')?></option><option><?=qltk_t('Đang thực hiện')?></option><option><?=qltk_t('Hoàn thành')?></option></select></label><?php area('Ghi chú','notes');?><button><?=qltk_t('Lưu gói TVTK')?></button></form></section><section class="card"><h2><?=qltk_t('Đề nghị tạm ứng/thanh toán')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="payment"><input type="hidden" name="return_page" value="consultants"><label><?=qltk_t('Gói TVTK')?><select name="package_id" required><?php options($packages,'id','consultant')?></select></label><?php field('Giai đoạn','stage','text',true);field('Mốc/điều kiện','milestone');field('Tỷ lệ hợp đồng (%)','contract_percent','number');field('Số tiền','amount','number');field('Trạng thái sản phẩm','product_status');field('Ngày đề nghị','request_date','date');?><label><?=qltk_t('Trạng thái thanh toán')?><select name="status"><option><?=qltk_t('Chưa đề nghị')?></option><option><?=qltk_t('Đã đề nghị')?></option><option><?=qltk_t('Đang kiểm tra')?></option><option><?=qltk_t('Đủ điều kiện')?></option><option><?=qltk_t('Đã thanh toán')?></option><option><?=qltk_t('Yêu cầu bổ sung')?></option></select></label><?php area('Ghi chú/hồ sơ kèm theo','notes');?><button><?=qltk_t('Lưu đợt thanh toán')?></button></form></section></div><section class="card"><h2><?=qltk_t('Gói TVTK')?></h2><div class="scroll"><table><tr><th><?=qltk_t('Dự án')?></th><th>TVTK</th><th><?=qltk_t('Hợp đồng')?></th><th><?=qltk_t('Giá trị')?></th><th><?=qltk_t('Trạng thái')?></th><th>TOR</th></tr><?php foreach($packages as $p):?><tr><td><?=h($p['project_name'])?></td><td><?=h($p['consultant'])?></td><td><?=h($p['contract_ref'])?></td><td><?=h($p['contract_value'])?></td><td><?=h($p['status'])?></td><td><?php if($p['tor_url']):?><a target="_blank" rel="noopener" href="<?=safe_url($p['tor_url'])?>"><?=qltk_t('Mở')?></a><?php endif?></td></tr><?php endforeach?></table></div><h3><?=qltk_t('Thanh toán')?></h3><div class="scroll"><table><tr><th><?=qltk_t('Giai đoạn')?></th><th><?=qltk_t('Mốc')?></th><th>%</th><th><?=qltk_t('Số tiền')?></th><th><?=qltk_t('Sản phẩm')?></th><th><?=qltk_t('Ngày đề nghị')?></th><th><?=qltk_t('Trạng thái')?></th></tr><?php foreach($db->query('SELECT x.*,c.consultant FROM payments x JOIN consultant_packages c ON c.id=x.package_id ORDER BY x.created_at DESC') as $x):?><tr><td><?=h($x['stage'])?></td><td><?=h($x['milestone'])?></td><td><?=h($x['contract_percent'])?></td><td><?=h($x['amount'])?></td><td><?=h($x['product_status'])?></td><td><?=h($x['request_date'])?></td><td><?=h($x['status'])?></td></tr><?php endforeach?></table></div></section><?php else:?><section class="card"><h2><?=qltk_t('Chọn mục ở thanh điều hướng')?></h2></section><?php endif?></main><script>
(function(){
 var projectSelect=document.getElementById('document_project_id');
 var disciplineSelect=document.getElementById('document_discipline_id');
 if(!projectSelect||!disciplineSelect)return;
 var projectDisciplines=<?php echo json_encode($projectDisciplineOptions,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT); ?>;
 function refreshDisciplines(){
  var list=projectDisciplines[projectSelect.value]||[];
  disciplineSelect.innerHTML='';
  var first=document.createElement('option');
  first.value='';
  first.textContent=list.length?<?=json_encode(qltk_t('-- Chọn bộ môn --'),JSON_UNESCAPED_UNICODE)?>:<?=json_encode(qltk_t('-- Dự án chưa có bộ môn được kích hoạt --'),JSON_UNESCAPED_UNICODE)?>;
  disciplineSelect.appendChild(first);
  list.forEach(function(item){
   var option=document.createElement('option');
   option.value=item.id;
   option.textContent=item.name;
   disciplineSelect.appendChild(option);
  });
  disciplineSelect.disabled=list.length===0;
 }
 projectSelect.addEventListener('change',refreshDisciplines);
 refreshDisciplines();
})();
</script></html>
