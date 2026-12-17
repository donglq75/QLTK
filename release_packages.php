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
require_once __DIR__.'/smtp_mailer_lib.php';
function rph($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rp_csrf():string{if(empty($_SESSION['release_package_csrf']))$_SESSION['release_package_csrf']=bin2hex(random_bytes(32));return $_SESSION['release_package_csrf'];}
function rp_fail(string $message):void{throw new RuntimeException($message);}
function rp_public_key():string{
 require_once __DIR__.'/onedrive_lib.php';
 $od=qltk_od_read();$secret=(string)($od['client_secret']??'');
 if($secret==='')throw new RuntimeException(qltk_t('Thiếu khóa bảo mật OneDrive để lưu link công khai. Hãy kiểm tra kết nối OneDrive.'));
 return hash('sha256',$secret.'|QLTK public release token encryption v1',true);
}
function rp_public_encrypt(string $token):string{
 if(!function_exists('openssl_encrypt'))throw new RuntimeException(qltk_t('Hosting chưa bật OpenSSL để bảo vệ link công khai.'));
 $iv=random_bytes(12);$tag='';
 $cipher=openssl_encrypt($token,'aes-256-gcm',rp_public_key(),OPENSSL_RAW_DATA,$iv,$tag,'QLTK-public-link-v1',16);
 if($cipher===false)throw new RuntimeException(qltk_t('Không mã hóa được link công khai.'));
 return base64_encode($iv.$tag.$cipher);
}
function rp_public_decrypt(?string $stored):string{
 if(!$stored||!function_exists('openssl_decrypt'))return '';
 $raw=base64_decode($stored,true);if($raw===false||strlen($raw)<29)return '';
 $iv=substr($raw,0,12);$tag=substr($raw,12,16);$cipher=substr($raw,28);
 $plain=openssl_decrypt($cipher,'aes-256-gcm',rp_public_key(),OPENSSL_RAW_DATA,$iv,$tag,'QLTK-public-link-v1');
 return is_string($plain)?$plain:'';
}
function rp_sync_external_recipients(PDO $db,int $projectId,int $packageId):void{
 $unitsQ=$db->prepare("SELECT DISTINCT directory_unit_id,MAX(recipient_note) recipient_note FROM design_release_recipients WHERE package_id=? AND recipient_kind='organization' AND directory_unit_id IS NOT NULL GROUP BY directory_unit_id ORDER BY directory_unit_id");
 $unitsQ->execute([$packageId]);$units=$unitsQ->fetchAll();
 $unitQ=$db->prepare("SELECT id,unit_name FROM project_directory_units WHERE id=? AND project_id=? AND unit_kind='external' AND active=1");
 $membersQ=$db->prepare("SELECT id,display_name,email,phone,role_title FROM project_directory_members WHERE project_id=? AND unit_id=? AND user_id IS NULL AND active=1 AND TRIM(email)<>'' ORDER BY display_name,id");
 $findQ=$db->prepare("SELECT id FROM design_release_recipients WHERE package_id=? AND recipient_kind='organization' AND directory_unit_id=? AND directory_member_id=? LIMIT 1");
 $insertQ=$db->prepare("INSERT INTO design_release_recipients(package_id,recipient_kind,organization_name,recipient_note,directory_unit_id,directory_member_id,snapshot_unit_name,snapshot_contact_name,snapshot_email,snapshot_phone,snapshot_role_title,email_status,public_link_email_status) VALUES(?,'organization',?,?,?,?,?,?,?,?,?,'not_sent','awaiting_public_link')");
 $updateQ=$db->prepare("UPDATE design_release_recipients SET organization_name=?,snapshot_unit_name=?,snapshot_contact_name=?,snapshot_email=?,snapshot_phone=?,snapshot_role_title=?,email_status='not_sent',email_error='',public_link_email_status='awaiting_public_link',public_link_email_error='' WHERE id=?");
 foreach($units as $unitRef){
  $unitId=(int)$unitRef['directory_unit_id'];$unitQ->execute([$unitId,$projectId]);$unit=$unitQ->fetch();if(!$unit)continue;
  $membersQ->execute([$projectId,$unitId]);
  foreach($membersQ->fetchAll() as $member){
   $email=trim((string)$member['email']);if(!filter_var($email,FILTER_VALIDATE_EMAIL))continue;
   $memberId=(int)$member['id'];$findQ->execute([$packageId,$unitId,$memberId]);$rowId=(int)$findQ->fetchColumn();
   if($rowId){$updateQ->execute([(string)$unit['unit_name'],(string)$unit['unit_name'],(string)$member['display_name'],$email,(string)$member['phone'],(string)$member['role_title'],$rowId]);}
   else{$insertQ->execute([$packageId,(string)$unit['unit_name'],(string)$unitRef['recipient_note'],$unitId,$memberId,(string)$unit['unit_name'],(string)$member['display_name'],$email,(string)$member['phone'],(string)$member['role_title']]);}
  }
 }
 $inactiveQ=$db->prepare("UPDATE design_release_recipients r LEFT JOIN project_directory_members m ON m.id=r.directory_member_id AND m.project_id=? LEFT JOIN project_directory_units u ON u.id=r.directory_unit_id AND u.project_id=? SET r.email_status='inactive_at_release',r.email_error='Đầu mối hoặc Ban/Phòng đã ngừng hoạt động hoặc không còn email hợp lệ.',r.public_link_email_status='inactive_at_release',r.public_link_email_error='Đầu mối hoặc Ban/Phòng đã ngừng hoạt động hoặc không còn email hợp lệ.' WHERE r.package_id=? AND r.recipient_kind='organization' AND r.directory_member_id IS NOT NULL AND (m.id IS NULL OR m.active<>1 OR u.id IS NULL OR u.active<>1 OR TRIM(COALESCE(m.email,''))='')");
 $inactiveQ->execute([$projectId,$projectId,$packageId]);
}
function rp_public_url(string $token):string{
 $host=(string)($_SERVER['HTTP_HOST']??'');if($host===''||preg_match('/[^a-zA-Z0-9.:-]/',$host))throw new RuntimeException(qltk_t('Không xác định được tên miền để gửi link public.'));
 $scheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
 $basePath=rtrim(str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/'))),'/');
 return $scheme.'://'.$host.$basePath.'/public_release.php?t='.$token;
}
function rp_send_public_link_emails(PDO $db,int $packageId,int $actorId):array{
 $q=$db->prepare("SELECT rp.public_token_ciphertext,rp.package_code,rp.title,rp.purpose,rp.released_at,p.code project_code,p.name project_name,(SELECT oldp.package_code FROM design_release_update_assessments ua JOIN design_release_packages oldp ON oldp.id=ua.package_id WHERE ua.update_package_id=rp.id ORDER BY ua.id LIMIT 1) source_package_code,(SELECT GROUP_CONCAT(CONCAT(d.doc_code,' (',oldf.revision,' → ',nf.revision,')') ORDER BY d.doc_code SEPARATOR '; ') FROM design_release_update_assessments ua JOIN design_release_package_items i ON i.id=ua.package_item_id JOIN documents d ON d.id=i.document_id JOIN document_files oldf ON oldf.id=ua.old_document_file_id JOIN document_files nf ON nf.id=ua.new_document_file_id WHERE ua.update_package_id=rp.id AND ua.status='needs_update') update_drawings FROM design_release_packages rp JOIN projects p ON p.id=rp.project_id WHERE rp.id=? AND rp.status='released' LIMIT 1");
 $q->execute([$packageId]);$pkg=$q->fetch();if(!$pkg||empty($pkg['public_token_ciphertext']))throw new RuntimeException(qltk_t('Gói chưa có link public đang hoạt động.'));
 $token=rp_public_decrypt((string)$pkg['public_token_ciphertext']);if($token==='')throw new RuntimeException(qltk_t('Không giải mã được link public. Hãy khôi phục mã link trước khi gửi email.'));
 $publicUrl=rp_public_url($token);$smtp=qltk_smtp_read_config();$sent=0;$failed=0;$addresses=[];
 if(empty($smtp['email_enabled'])){
  $db->prepare("UPDATE design_release_recipients SET public_link_email_status='not_configured',public_link_email_error='SMTP chưa được bật; chưa gửi email link.' WHERE package_id=? AND recipient_kind='organization' AND public_link_email_status IN ('not_sent','failed','awaiting_public_link','not_configured')")->execute([$packageId]);
 }else{
  $emailQ=$db->prepare("SELECT DISTINCT snapshot_email FROM design_release_recipients WHERE package_id=? AND recipient_kind='organization' AND public_link_email_status IN ('not_sent','failed','awaiting_public_link','not_configured') AND email_status<>'inactive_at_release' AND snapshot_email<>'' ORDER BY snapshot_email");
  $emailQ->execute([$packageId]);$addresses=$emailQ->fetchAll(PDO::FETCH_COLUMN);
  $purposeLabels=['coordination_external'=>qltk_t('Phối hợp với Ban/đơn vị khác'),'tender'=>qltk_t('Phục vụ đấu thầu'),'legal'=>qltk_t('Phục vụ thủ tục pháp lý'),'quantity_survey'=>qltk_t('Phục vụ QS / tính khối lượng'),'construction'=>qltk_t('Phát hành thi công')];
  foreach($addresses as $address){
   $address=(string)$address;if(!filter_var($address,FILTER_VALIDATE_EMAIL))continue;
   $db->prepare("UPDATE design_release_recipients SET public_link_email_status='sending',public_link_email_error='' WHERE package_id=? AND recipient_kind='organization' AND snapshot_email=? AND public_link_email_status IN ('not_sent','failed','awaiting_public_link','not_configured')")->execute([$packageId,$address]);
   try{
    $updateInfo=!empty($pkg['source_package_code'])?"\\r\\n".qltk_t('Đây là phiên bản cập nhật của gói: ').(string)$pkg['source_package_code']."\\r\\n".qltk_t('Bản vẽ cập nhật: ').(string)($pkg['update_drawings']??qltk_t('Xem danh mục trong gói mới')):"";
    $body=qltk_t('Kính gửi Quý Anh/Chị,')."\\r\\n\\r\\n".qltk_t('QLTK thông báo gói hồ sơ thiết kế đã được phê duyệt và phát hành.').$updateInfo."\\r\\n".qltk_t('Dự án: ').(string)$pkg['project_code']." · ".(string)$pkg['project_name']."\\r\\n".qltk_t('Mã gói: ').(string)$pkg['package_code']."\\r\\n".qltk_t('Tên gói: ').(string)$pkg['title']."\\r\\n".qltk_t('Mục đích: ').($purposeLabels[(string)$pkg['purpose']]??(string)$pkg['purpose'])."\\r\\n".qltk_t('Thời điểm phát hành: ').(string)$pkg['released_at']."\\r\\n\\r\\n".qltk_t('Liên kết xem/tải hồ sơ (không cần tài khoản QLTK):')."\\r\\n".$publicUrl."\\r\\n\\r\\n".qltk_t('Lưu ý: Link này có thể được thu hồi bởi Ban QLTK; vui lòng không chuyển tiếp ngoài các đơn vị liên quan.')."\\r\\n\\r\\n".qltk_t('Trân trọng,')."\\r\\nQLTK - ".qltk_t('Quản lý thiết kế');
    qltk_smtp_send_email($smtp,$address,qltk_t('QLTK · Link gói phát hành').' '.$pkg['package_code'].' · '.$pkg['title'],$body);
    $db->prepare("UPDATE design_release_recipients SET public_link_email_status='sent',public_link_email_sent_at=NOW(),public_link_email_error='' WHERE package_id=? AND recipient_kind='organization' AND snapshot_email=?")->execute([$packageId,$address]);$sent++;
   }catch(Throwable $mailError){
    $db->prepare("UPDATE design_release_recipients SET public_link_email_status='failed',public_link_email_error=? WHERE package_id=? AND recipient_kind='organization' AND snapshot_email=?")->execute([substr($mailError->getMessage(),0,500),$packageId,$address]);$failed++;error_log('[QLTK_PUBLIC_LINK_EMAIL] '.$address.' '.$mailError->getMessage());
   }
  }
 }
 $eventDetails='Email link thành công: '.$sent.'; lỗi: '.$failed.'; tổng địa chỉ đủ điều kiện: '.count($addresses).(empty($smtp['email_enabled'])?'; SMTP chưa bật.':'');
 try{$db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'public_link_email_dispatch','released','released',?,?)")->execute([$packageId,$actorId,$eventDetails]);}catch(Throwable $e){error_log('[QLTK_PUBLIC_LINK_EMAIL_EVENT] '.qltk_t($e->getMessage()));}
 return ['sent'=>$sent,'failed'=>$failed,'total'=>count($addresses),'configured'=>!empty($smtp['email_enabled'])];
}
function rp_create_public_link_for_package(PDO $db,int $packageId,int $actorId):array{
 $q=$db->prepare("SELECT id,status,public_token_hash,package_code FROM design_release_packages WHERE id=? LIMIT 1");$q->execute([$packageId]);$pkg=$q->fetch();
 if(!$pkg||$pkg['status']!=='released')throw new RuntimeException(qltk_t('Chỉ gói đã phát hành mới được tạo link công khai.'));
 if(!empty($pkg['public_token_hash']))return ['created'=>false,'delivery'=>rp_send_public_link_emails($db,$packageId,$actorId)];
 $pendingQ=$db->prepare("SELECT COUNT(*) FROM design_release_package_item_files WHERE package_item_id IN (SELECT id FROM design_release_package_items WHERE package_id=?) AND onedrive_permission_id<>''");
 $pendingQ->execute([$packageId]);if((int)$pendingQ->fetchColumn()>0)throw new RuntimeException(qltk_t('Gói còn quyền chia sẻ OneDrive chưa hoàn tất; cần kiểm tra trước khi tạo link.'));
 require_once __DIR__.'/onedrive_lib.php';
 $od=qltk_od_token(qltk_od_read());
 $filesQ=$db->prepare('SELECT id,onedrive_item_id FROM design_release_package_item_files WHERE package_item_id IN (SELECT id FROM design_release_package_items WHERE package_id=?) ORDER BY id');
 $filesQ->execute([$packageId]);$files=$filesQ->fetchAll();if(!$files)throw new RuntimeException(qltk_t('Gói chưa có tệp snapshot để chia sẻ.'));
 $created=[];$createdTokenHash='';$linkActivated=false;
 try{
  foreach($files as $file){
   $driveId=trim((string)$file['onedrive_item_id']);if($driveId==='')throw new RuntimeException(qltk_t('Có tệp snapshot thiếu mã OneDrive.'));
   $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($driveId).'/createLink';
   $result=qltk_od_http($url,['Authorization: Bearer '.$od['access_token'],'Content-Type: application/json'],json_encode(['type'=>'view','scope'=>'anonymous'],JSON_UNESCAPED_SLASHES),'POST');
   $shareUrl=(string)($result['json']['link']['webUrl']??'');$permissionId=(string)($result['json']['id']??'');
   if($shareUrl===''||strpos($shareUrl,'https://')!==0||$permissionId==='')throw new RuntimeException(qltk_t('Microsoft không trả về quyền chia sẻ ẩn danh hợp lệ.'));
   $db->prepare('UPDATE design_release_package_item_files SET public_share_url=?,onedrive_permission_id=? WHERE id=?')->execute([$shareUrl,$permissionId,(int)$file['id']]);
   $created[]=['id'=>(int)$file['id'],'drive_id'=>$driveId,'permission_id'=>$permissionId];
  }
  $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);$cipher=rp_public_encrypt($token);
  $tokenUpdate=$db->prepare("UPDATE design_release_packages SET public_token_hash=?,public_token_ciphertext=?,public_link_created_at=NOW(),public_link_revoked_at=NULL WHERE id=? AND status='released' AND public_token_hash IS NULL");$tokenUpdate->execute([$hash,$cipher,$packageId]);if($tokenUpdate->rowCount()!==1)throw new RuntimeException(qltk_t('Gói vừa được cấp link bởi thao tác khác; hãy tải lại trang.'));$createdTokenHash=$hash;$linkActivated=true;
  $db->prepare("UPDATE design_release_recipients SET public_link_email_status='not_sent',public_link_email_error='' WHERE package_id=? AND recipient_kind='organization' AND email_status<>'inactive_at_release'")->execute([$packageId]);
  $delivery=rp_send_public_link_emails($db,$packageId,$actorId);
  try{$db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'public_link_created','released','released',?,'Tự động tạo link public cho gói phát hành sau khi GĐB duyệt.')")->execute([$packageId,$actorId]);}catch(Throwable $eventError){error_log('[QLTK_UPDATE_LINK_EVENT] '.$eventError->getMessage());}
  return ['created'=>true,'delivery'=>$delivery];
 }catch(Throwable $e){
  if(!$linkActivated){
   if($createdTokenHash!=='')$db->prepare('UPDATE design_release_packages SET public_token_hash=NULL,public_token_ciphertext=NULL,public_link_revoked_at=NOW() WHERE id=? AND public_token_hash=?')->execute([$packageId,$createdTokenHash]);
   foreach($created as $share){
   try{$revoke='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($share['drive_id']).'/permissions/'.rawurlencode($share['permission_id']);qltk_od_http($revoke,['Authorization: Bearer '.$od['access_token']],null,'DELETE',true);$db->prepare("UPDATE design_release_package_item_files SET onedrive_permission_id='',public_share_url=NULL WHERE id=?")->execute([$share['id']]);}
   catch(Throwable $cleanupError){error_log('[QLTK_UPDATE_LINK_CLEANUP] '.$cleanupError->getMessage());}
   }
  }
  throw $e;
 }
}
$userId=(int)$_SESSION['uid'];
// Chuẩn hóa các gói phối hợp nội bộ đã được CN duyệt theo quy trình cũ.
$legacyInternalQ=$db->query("SELECT id,lead_reviewed_by FROM design_release_packages WHERE purpose='coordination_internal' AND status='pending_director' AND lead_decision='approved'");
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
$isAdmin=(($_SESSION['role']??'')==='admin');
$roleQ=$db->prepare('SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1');$roleQ->execute([$userId]);$roleKeys=$roleQ->fetchAll(PDO::FETCH_COLUMN);
$isLead=in_array('project_lead',$roleKeys,true);$isSpecialist=in_array('specialist',$roleKeys,true);
$directorQ=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");$directorQ->execute([$userId]);$isDirector=(bool)$directorQ->fetchColumn();
if(!$isAdmin&&!$isLead&&!$isSpecialist&&!$isDirector){http_response_code(403);exit(qltk_t('Tài khoản chưa được phân công quyền truy cập gói phát hành.'));}
$error='';$notice=qltk_t((string)($_SESSION['release_package_notice']??''));unset($_SESSION['release_package_notice']);
$formValues=$_SERVER['REQUEST_METHOD']==='POST'?$_POST:[];$rpCreateStep='';
$purposeLabels=['coordination_internal'=>qltk_t('Phối hợp giữa các bộ môn trong Ban'),'coordination_external'=>qltk_t('Phối hợp với Ban/đơn vị khác'),'tender'=>qltk_t('Phục vụ đấu thầu'),'legal'=>qltk_t('Phục vụ thủ tục pháp lý'),'quantity_survey'=>qltk_t('Phục vụ QS / tính khối lượng'),'construction'=>qltk_t('Phát hành thi công')];
$statusLabels=['draft'=>qltk_t('Đang lập gói'),'returned_to_specialist'=>qltk_t('Yêu cầu chỉnh sửa'),'pending_lead'=>qltk_t('Chờ Chủ nhiệm duyệt'),'pending_director'=>qltk_t('Chờ GĐB duyệt'),'approved_for_release'=>qltk_t('Đã duyệt, chờ phát hành'),'released'=>qltk_t('Đã phát hành'),'cancelled'=>qltk_t('Đã hủy')];
$projectId=(int)($_GET['project_id']??$_POST['project_id']??0);$packageId=(int)($_GET['package_id']??$_POST['package_id']??0);
function rp_can_project(PDO $db,int $uid,bool $admin,bool $director,int $projectId):bool{
 $activeQ=$db->prepare('SELECT id FROM projects WHERE id=? AND archived_at IS NULL');$activeQ->execute([$projectId]);if(!$activeQ->fetchColumn())return false;
 if($admin||$director)return true;
 $q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND active=1 AND role_key IN ('project_lead','specialist') LIMIT 1");$q->execute([$uid,$projectId]);return (bool)$q->fetchColumn();
}
function rp_can_lead(PDO $db,int $uid,bool $admin,int $projectId):bool{
 if($admin)return true;$q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$q->execute([$uid,$projectId]);return (bool)$q->fetchColumn();
}
function rp_can_specialist(PDO $db,int $uid,bool $admin,int $projectId,int $disciplineId):bool{
 if($admin)return true;$q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='specialist' AND discipline_id=? AND active=1 LIMIT 1");$q->execute([$uid,$projectId,$disciplineId]);return (bool)$q->fetchColumn();
}
function rp_package_discipline_ids(PDO $db,int $packageId,int $legacyDisciplineId):array{
 $q=$db->prepare('SELECT discipline_id FROM design_release_package_disciplines WHERE package_id=? ORDER BY id');$q->execute([$packageId]);$ids=array_values(array_unique(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN))));return $ids?:[$legacyDisciplineId];
}
function rp_can_package_specialist(PDO $db,int $uid,bool $admin,int $projectId,array $disciplineIds):bool{
 if($admin)return true;foreach($disciplineIds as $did){if(rp_can_specialist($db,$uid,false,$projectId,(int)$did))return true;}return false;
}
function rp_update_source_package_id(PDO $db,int $packageId):int{
 $q=$db->prepare("SELECT referenced_package_id FROM design_release_package_references WHERE package_id=? AND relationship_note LIKE 'Gói nguồn được cập nhật%' ORDER BY id LIMIT 1");
 $q->execute([$packageId]);return (int)$q->fetchColumn();
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['release_package_csrf']??''),(string)($_POST['csrf']??'')))rp_fail(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  $action=(string)($_POST['action']??'');
  if($action==='create_package'){
   if(!$isAdmin&&!$isLead)rp_fail(qltk_t('Chỉ Chủ nhiệm dự án hoặc Admin được tạo gói phát hành.'));
   $pid=(int)($_POST['project_id']??0);if($pid<1||!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Bạn không được phân công Chủ nhiệm dự án này.'));
   $title=trim((string)($_POST['title']??''));$purposeGroup=(string)($_POST['purpose_group']??'internal');$purpose=$purposeGroup==='internal'?'coordination_internal':(string)($_POST['external_purpose']??'');
   $disciplineIds=$_POST['package_discipline_ids']??[];if(!is_array($disciplineIds))$disciplineIds=[];
   $disciplineIds=array_values(array_unique(array_filter(array_map('intval',$disciplineIds),static function($v){return $v>0;})));
   if($title===''||!isset($purposeLabels[$purpose])||!$disciplineIds)rp_fail(qltk_t('Hãy nhập tên gói, mục đích và thêm ít nhất một bộ môn tham gia.'));
   $rpCreateStep='kiểm tra các bộ môn tham gia';$validDisciplines=[];$dq=$db->prepare('SELECT d.id,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');
   foreach($disciplineIds as $did){$dq->execute([$did,$pid]);$drow=$dq->fetch();if(!$drow)rp_fail(qltk_t('Có bộ môn chưa được xác nhận trong cấu trúc Project/WBS.'));$validDisciplines[]=$drow;}
   $disciplineIds=array_map(static function($d){return (int)$d['id'];},$validDisciplines);$disciplineId=$disciplineIds[0];$discipline=$validDisciplines[0];
   $areaId=(int)($_POST['project_area_id']??0);$buildingId=(int)($_POST['project_building_id']??0);$stageId=(int)($_POST['project_stage_id']??0);
   if($areaId){$rpCreateStep='kiểm tra khu vực WBS';$q=$db->prepare('SELECT id FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$pid]);if(!$q->fetchColumn())rp_fail(qltk_t('Khu vực không thuộc Project.'));}
   if($buildingId){$rpCreateStep='kiểm tra công trình WBS';$q=$db->prepare('SELECT id,area_id FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$pid]);$b=$q->fetch();if(!$b)rp_fail(qltk_t('Công trình không thuộc Project.'));if($areaId&&(int)$b['area_id']!==$areaId)rp_fail(qltk_t('Công trình không thuộc khu vực đã chọn.'));}
   if($stageId){$rpCreateStep='kiểm tra giai đoạn WBS';$q=$db->prepare("SELECT id FROM project_stages WHERE id=? AND project_id=? AND active=1");$q->execute([$stageId,$pid]);if(!$q->fetchColumn())rp_fail(qltk_t('Giai đoạn không thuộc Project hoặc đã ngừng sử dụng.'));}
   $designStage='';if($stageId){$stageQ=$db->prepare('SELECT stage_name FROM project_stages WHERE id=? AND project_id=? AND active=1');$stageQ->execute([$stageId,$pid]);$designStage=(string)$stageQ->fetchColumn();}else{$designStage='Toàn bộ giai đoạn';}
   $scope=trim((string)($_POST['scope_description']??''));$basis='';$consultantId=null;$packageVersion=trim((string)($_POST['package_version']??'v1'));if($packageVersion==='')$packageVersion='v1';if(strlen($packageVersion)>40)rp_fail(qltk_t('Phiên bản gói tối đa 40 ký tự.'));
   $implementation=(string)($_POST['implementation_status']??'not_issued');$allowedImplementation=['not_issued','tendering','tendered','contracted','under_construction','completed'];if(!in_array($implementation,$allowedImplementation,true))rp_fail(qltk_t('Trạng thái triển khai không hợp lệ.'));
   $recipientName='';
   $recipientDisciplines=$_POST['recipient_discipline_ids']??[];
   if(!is_array($recipientDisciplines))$recipientDisciplines=[];
   $recipientDisciplines=array_values(array_unique(array_filter(array_map('intval',$recipientDisciplines),static function($v){return $v>0;})));
   $recipientUnitIds=$_POST['recipient_unit_ids']??[];
   if(!is_array($recipientUnitIds))$recipientUnitIds=[];
   $recipientUnitIds=array_values(array_unique(array_filter(array_map('intval',$recipientUnitIds),static function($v){return $v>0;})));
   $externalRecipients=[];
   if($purpose==='coordination_internal'){
    if(!$recipientDisciplines)rp_fail(qltk_t('Hãy chọn ít nhất một bộ môn nhận phối hợp.'));
    $validRecipientIds=[];
    $rpCreateStep='kiểm tra bộ môn nhận';$rq=$db->prepare('SELECT d.id FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');
    foreach($recipientDisciplines as $recipientDiscipline){
     if(in_array($recipientDiscipline,$disciplineIds,true))rp_fail(qltk_t('Bộ môn đã tham gia tạo gói không thể đồng thời là bộ môn nhận phối hợp.'));
     $rq->execute([$recipientDiscipline,$pid]);if(!$rq->fetchColumn())rp_fail(qltk_t('Có bộ môn nhận chưa được xác nhận trong cấu trúc Project.'));
     $validRecipientIds[]=$recipientDiscipline;
    }
    $recipientDisciplines=$validRecipientIds;
   }else{
    if(!$recipientUnitIds)rp_fail(qltk_t('Hãy chọn ít nhất một Ban/đơn vị nhận từ Project Directory.'));
    $unitQ=$db->prepare("SELECT id,unit_name FROM project_directory_units WHERE id=? AND project_id=? AND unit_kind='external' AND active=1");
    $memberQ=$db->prepare("SELECT id,display_name,email,phone,role_title FROM project_directory_members WHERE project_id=? AND unit_id=? AND user_id IS NULL AND active=1 AND TRIM(email)<>'' ORDER BY display_name,id");
    $unitNames=[];
    foreach($recipientUnitIds as $unitId){
     $unitQ->execute([$unitId,$pid]);$unit=$unitQ->fetch();
     if(!$unit)rp_fail(qltk_t('Có Ban/đơn vị nhận không hợp lệ, không thuộc Project hoặc đã ngừng hoạt động.'));
     $memberQ->execute([$pid,$unitId]);$members=$memberQ->fetchAll();$validMembers=[];
     foreach($members as $member){if(filter_var((string)$member['email'],FILTER_VALIDATE_EMAIL))$validMembers[]=$member;}
     if(!$validMembers)rp_fail('Ban/đơn vị '.(string)$unit['unit_name'].' chưa có đầu mối đang hoạt động với email hợp lệ trong Project Directory.');
     $unitNames[]=(string)$unit['unit_name'];
     foreach($validMembers as $member){
      $externalRecipients[]=['unit_id'=>(int)$unit['id'],'unit_name'=>(string)$unit['unit_name'],'member_id'=>(int)$member['id'],'display_name'=>(string)$member['display_name'],'email'=>(string)$member['email'],'phone'=>(string)$member['phone'],'role_title'=>(string)$member['role_title']];
     }
    }
    $recipientName=implode(', ',array_values(array_unique($unitNames)));
   }
   $db->beginTransaction();
   $rpCreateStep='INSERT design_release_packages';
   $db->prepare("INSERT INTO design_release_packages(project_id,project_area_id,project_building_id,project_stage_id,project_consultant_id,package_version,package_code,title,purpose,purpose_detail,issuing_discipline_id,design_stage,scope_description,basis_notes,implementation_status,recipient_type,recipient_name,status,created_by) VALUES(?,?,?,?,?,?,'PENDING',?,?,?,?,?,?,?,?,?,?, 'draft',?)")
    ->execute([$pid,$areaId?:null,$buildingId?:null,$stageId?:null,$consultantId,$packageVersion,$title,$purpose,trim((string)($_POST['purpose_detail']??'')),$disciplineId,$designStage,$scope,$basis,$implementation,$purpose==='coordination_internal'?'internal_discipline':'external_organization',$recipientName,$userId]);
   $newId=(int)$db->lastInsertId();$code='PH-'.date('Ymd').'-'.str_pad((string)$newId,5,'0',STR_PAD_LEFT);
   $rpCreateStep='lưu bộ môn tham gia gói';$disciplineInsert=$db->prepare('INSERT INTO design_release_package_disciplines(package_id,discipline_id,created_by) VALUES(?,?,?)');$progressInsert=$db->prepare("INSERT INTO design_release_package_discipline_progress(package_id,discipline_id,status) VALUES(?,?,'pending')");foreach($disciplineIds as $did){$disciplineInsert->execute([$newId,$did,$userId]);$progressInsert->execute([$newId,$did]);}
   $rpCreateStep='UPDATE mã gói phát hành';$db->prepare('UPDATE design_release_packages SET package_code=? WHERE id=?')->execute([$code,$newId]);
   if($purpose==='coordination_internal'){
    $rpCreateStep='INSERT danh sách bộ môn nhận';$recipientInsert=$db->prepare("INSERT INTO design_release_recipients(package_id,recipient_kind,discipline_id,recipient_note) VALUES(?,'discipline',?,'')");
    foreach($recipientDisciplines as $recipientDiscipline)$recipientInsert->execute([$newId,$recipientDiscipline]);
   }else{
    $rpCreateStep='lưu đầu mối nhận từ Project Directory';
    $externalRecipientInsert=$db->prepare("INSERT INTO design_release_recipients(package_id,recipient_kind,organization_name,recipient_note,directory_unit_id,directory_member_id,snapshot_unit_name,snapshot_contact_name,snapshot_email,snapshot_phone,snapshot_role_title) VALUES(?,'organization',?,?,?,?,?,?,?,?,?)");
    foreach($externalRecipients as $externalRecipient){
     $externalRecipientInsert->execute([$newId,$externalRecipient['unit_name'],trim((string)($_POST['recipient_note']??'')),$externalRecipient['unit_id'],$externalRecipient['member_id'],$externalRecipient['unit_name'],$externalRecipient['display_name'],$externalRecipient['email'],$externalRecipient['phone'],$externalRecipient['role_title']]);
    }
   }
   $rpCreateStep='INSERT lịch sử sự kiện tạo gói';$db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'created','','draft',?,?)")->execute([$newId,$userId,'Tạo gói phát hành '.$code]);
   $db->commit();$_SESSION['release_package_notice']='Đã tạo gói '.$code.'. Chuyên viên bộ môn '.$discipline['name'].' có thể bổ sung hồ sơ.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$newId);exit;
  }
  $pid=(int)($_POST['project_id']??0);$id=(int)($_POST['package_id']??0);
  $q=$db->prepare('SELECT * FROM design_release_packages WHERE id=? AND project_id=?');$q->execute([$id,$pid]);$pkg=$q->fetch();if(!$pkg)rp_fail(qltk_t('Không tìm thấy gói phát hành.'));
  if(!rp_can_project($db,$userId,$isAdmin,$isDirector,$pid))rp_fail(qltk_t('Bạn không được truy cập Project này.'));
  if($action==='create_update_draft'){
   if($pkg['status']!=='released')rp_fail(qltk_t('Chỉ tạo gói cập nhật từ gói đã phát hành.'));
   $proposalApproved=($pkg['update_proposal_status']??'')==='approved';
   if(!rp_can_lead($db,$userId,$isAdmin,$pid)&&!($isDirector&&$proposalApproved))rp_fail(qltk_t('Chỉ CNDA/QLTK được khởi tạo gói cập nhật sau khi đề xuất đã được phê duyệt; chuyên viên mở gói cập nhật đã tạo để xử lý bộ môn.'));
   $sourceMetaQ=$db->prepare("SELECT rp.*,d.name issuing_discipline,COALESCE(pc.consultant_name,'') consultant_name FROM design_release_packages rp JOIN disciplines d ON d.id=rp.issuing_discipline_id LEFT JOIN project_consultants pc ON pc.id=rp.project_consultant_id WHERE rp.id=? AND rp.project_id=?");$sourceMetaQ->execute([$id,$pid]);$pkg=$sourceMetaQ->fetch();if(!$pkg)rp_fail(qltk_t('Không đọc được thông tin gói nguồn.'));
   $db->beginTransaction();
   $lock=$db->prepare('SELECT id,status,update_proposal_status FROM design_release_packages WHERE id=? AND project_id=? FOR UPDATE');
   $lock->execute([$id,$pid]);$locked=$lock->fetch();
   if(!$locked||$locked['status']!=='released')rp_fail(qltk_t('Gói nguồn không còn ở trạng thái đã phát hành.'));
   if($isDirector&&($locked['update_proposal_status']??'')!=='approved')rp_fail(qltk_t('GĐB chỉ được khởi tạo gói cập nhật sau khi đề xuất cập nhật đã được phê duyệt đầy đủ.'));
   $existingQ=$db->prepare("SELECT rp.id update_package_id,rp.status FROM design_release_package_references pr JOIN design_release_packages rp ON rp.id=pr.package_id WHERE pr.referenced_package_id=? AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%' AND rp.status IN ('draft','returned_to_specialist','pending_lead','pending_director','approved_for_release') ORDER BY rp.id DESC LIMIT 1");
   $existingQ->execute([$id]);$existing=$existingQ->fetch();
   if($existing&&$existing['update_package_id']){
    $db->commit();$_SESSION['release_package_notice']='Gói cập nhật đã được tạo trước đó. Mở bản nháp/gói cập nhật hiện có.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.(int)$existing['update_package_id']);exit;
   }
   $assessQ=$db->prepare("SELECT a.id assessment_id,a.package_item_id,a.discipline_id,a.new_document_file_id,
      i.document_id,i.snapshot_doc_code,i.snapshot_title,i.snapshot_stage,i.snapshot_discipline,i.snapshot_revision,i.snapshot_file_name,i.snapshot_onedrive_url,i.item_role,i.item_note,
      nf.id current_file_id,nf.revision current_revision,nf.file_name current_file_name,nf.onedrive_url current_onedrive_url,nf.onedrive_item_id current_onedrive_item_id,
      d.doc_code,d.title drawing_title,d.stage,d.discipline
      FROM design_release_update_assessments a
      JOIN design_release_package_items i ON i.id=a.package_item_id AND i.package_id=a.package_id
      JOIN documents d ON d.id=i.document_id
      JOIN document_files nf ON nf.id=a.new_document_file_id AND nf.document_id=i.document_id AND nf.is_current=1 AND nf.review_status IN ('approved','legacy_approved')
      WHERE a.package_id=? AND a.status='needs_update' AND a.update_package_id IS NULL
      AND nf.sequence_no=(SELECT MAX(f2.sequence_no) FROM document_files f2 WHERE f2.document_id=i.document_id AND f2.is_current=1 AND f2.review_status IN ('approved','legacy_approved'))
      ORDER BY a.id");
   $assessQ->execute([$id]);$updates=$assessQ->fetchAll();$isUpdateLead=rp_can_lead($db,$userId,$isAdmin,$pid)||($isDirector&&$proposalApproved);
   if(!$isAdmin&&!$isUpdateLead){$assignedQ=$db->prepare("SELECT discipline_id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='specialist' AND active=1");$assignedQ->execute([$userId,$pid]);$assignedIds=array_map('intval',$assignedQ->fetchAll(PDO::FETCH_COLUMN));$updates=array_values(array_filter($updates,static function($u)use($assignedIds){return in_array((int)$u['discipline_id'],$assignedIds,true);}));}
   if(!$updates)rp_fail(qltk_t('Bộ môn bạn được phân công chưa có bản vẽ nào được đánh giá CẦN CẬP NHẬT. Nếu bộ môn khác đã tạo gói cập nhật, hãy mở gói cập nhật hiện có để xác nhận phần của mình.'));
   foreach($updates as $u){if(!rp_can_specialist($db,$userId,$isAdmin,$pid,(int)$u['discipline_id'])&&!$isUpdateLead)rp_fail('Bạn không có quyền xử lý bản vẽ thuộc bộ môn '.$u['snapshot_discipline'].'.');$validQ=$db->prepare("SELECT id FROM document_files WHERE id=? AND document_id=? AND is_current=1 AND review_status IN ('approved','legacy_approved')");$validQ->execute([(int)$u['current_file_id'],(int)$u['document_id']]);if(!$validQ->fetchColumn())rp_fail(qltk_t('Có bản vẽ không còn là CURRENT mới nhất. Hãy tải lại danh sách đánh giá.'));}
   $sourceVersion=trim((string)($pkg['package_version']??'v1'));if($sourceVersion==='')$sourceVersion='v1';
   $newVersion=preg_match('/^v([0-9]+)$/i',$sourceVersion,$versionMatch)?'v'.((int)$versionMatch[1]+1):substr($sourceVersion.'-C1',0,40);
   $newTitle=trim((string)$pkg['title']).' – Cập nhật';
   $scope=trim((string)($pkg['scope_description']??''));
   $changeLines=[];foreach($updates as $u)$changeLines[]=$u['doc_code'].' · '.$u['drawing_title'].' ('.$u['snapshot_revision'].' → '.$u['current_revision'].')';
   $scopeUpdate="Gói cập nhật từ gói đã phát hành ".$pkg['package_code'].". Bản vẽ thay đổi:\n".implode("\n",$changeLines);
   $newScope=$scope!==''?$scope."\n\n".$scopeUpdate:$scopeUpdate;
   $db->prepare("INSERT INTO design_release_packages(project_id,project_area_id,project_building_id,project_stage_id,project_consultant_id,package_version,package_code,title,purpose,purpose_detail,issuing_discipline_id,design_stage,scope_description,basis_notes,implementation_status,implementation_notes,recipient_type,recipient_name,status,created_by) VALUES(?,?,?,?,?,?, 'PENDING',?,?,?,?,?,?,?,?,?,?,?,'draft',?)")
    ->execute([$pid,$pkg['project_area_id'],$pkg['project_building_id'],$pkg['project_stage_id'],$pkg['project_consultant_id'],$newVersion,$newTitle,$pkg['purpose'],$pkg['purpose_detail'],$pkg['issuing_discipline_id'],$pkg['design_stage'],$newScope,$pkg['basis_notes'],$pkg['implementation_status'],$pkg['implementation_notes'],$pkg['recipient_type'],$pkg['recipient_name'],$userId]);
   $newId=(int)$db->lastInsertId();$newCode='PH-'.date('Ymd').'-'.str_pad((string)$newId,5,'0',STR_PAD_LEFT);
   $db->prepare('UPDATE design_release_packages SET package_code=? WHERE id=?')->execute([$newCode,$newId]);
   $db->prepare('INSERT INTO design_release_package_disciplines(package_id,discipline_id,created_by) SELECT ?,discipline_id,? FROM design_release_package_disciplines WHERE package_id=?')->execute([$newId,$userId,$id]);
   $db->prepare("INSERT INTO design_release_package_discipline_progress(package_id,discipline_id,status,update_decision) SELECT ?,discipline_id,'pending',NULL FROM design_release_package_disciplines WHERE package_id=?")->execute([$newId,$newId]);
   $updatedDisciplineIds=array_values(array_unique(array_map('intval',array_column($updates,'discipline_id'))));$progressDecision=$db->prepare("UPDATE design_release_package_discipline_progress SET update_decision='needs_update',decision_by=?,decision_at=NOW() WHERE package_id=? AND discipline_id=?");foreach($updatedDisciplineIds as $updatedDid)$progressDecision->execute([$userId,$newId,$updatedDid]);
   $db->prepare("INSERT INTO design_release_recipients(package_id,recipient_kind,discipline_id,directory_unit_id,directory_member_id,organization_name,snapshot_unit_name,recipient_note,snapshot_contact_name,snapshot_email,snapshot_phone,snapshot_role_title,email_status,email_sent_at,email_error,public_link_email_status,public_link_email_sent_at,public_link_email_error)
      SELECT ?,recipient_kind,discipline_id,directory_unit_id,directory_member_id,organization_name,snapshot_unit_name,recipient_note,snapshot_contact_name,snapshot_email,snapshot_phone,snapshot_role_title,'not_sent',NULL,'','awaiting_public_link',NULL,'' FROM design_release_recipients WHERE package_id=?")->execute([$newId,$id]);
   $updateMap=[];foreach($updates as $u)$updateMap[(int)$u['package_item_id']]=$u;
   $oldItemsQ=$db->prepare('SELECT * FROM design_release_package_items WHERE package_id=? ORDER BY id');$oldItemsQ->execute([$id]);$oldItems=$oldItemsQ->fetchAll();
   $insertItem=$db->prepare('INSERT INTO design_release_package_items(package_id,document_id,document_file_id,snapshot_doc_code,snapshot_title,snapshot_stage,snapshot_discipline,snapshot_revision,snapshot_file_name,snapshot_onedrive_url,item_role,item_note) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
   foreach($oldItems as $oldItem){
    $oldItemId=(int)$oldItem['id'];$replacement=$updateMap[$oldItemId]??null;
    if($replacement){
     $fileId=(int)$replacement['current_file_id'];$revision=(string)$replacement['current_revision'];$fileName=(string)$replacement['current_file_name'];$fileUrl=(string)$replacement['current_onedrive_url'];
     $docCode=(string)$replacement['doc_code'];$docTitle=(string)$replacement['drawing_title'];$docStage=(string)$replacement['stage'];$docDiscipline=(string)$replacement['discipline'];
    }else{
     $fileId=(int)$oldItem['document_file_id'];$revision=(string)$oldItem['snapshot_revision'];$fileName=(string)$oldItem['snapshot_file_name'];$fileUrl=(string)$oldItem['snapshot_onedrive_url'];
     $docCode=(string)$oldItem['snapshot_doc_code'];$docTitle=(string)$oldItem['snapshot_title'];$docStage=(string)$oldItem['snapshot_stage'];$docDiscipline=(string)$oldItem['snapshot_discipline'];
    }
    $insertItem->execute([$newId,(int)$oldItem['document_id'],$fileId,$docCode,$docTitle,$docStage,$docDiscipline,$revision,$fileName,$fileUrl,$oldItem['item_role'],$oldItem['item_note']]);
    $newItemId=(int)$db->lastInsertId();
    $refQ=$db->prepare('INSERT INTO design_release_item_references(package_item_id,referenced_document_id,referenced_document_file_id,snapshot_doc_code,snapshot_title,snapshot_discipline,snapshot_revision,relationship_note) SELECT ?,referenced_document_id,referenced_document_file_id,snapshot_doc_code,snapshot_title,snapshot_discipline,snapshot_revision,relationship_note FROM design_release_item_references WHERE package_item_id=?');
    $refQ->execute([$newItemId,$oldItemId]);
    if(!$replacement){
     $copyFiles=$db->prepare("INSERT INTO design_release_package_item_files(package_item_id,document_file_id,source_editable_id,onedrive_item_id,onedrive_permission_id,public_share_url,file_role,snapshot_file_name,snapshot_onedrive_url,snapshot_revision)
       SELECT ?,document_file_id,source_editable_id,onedrive_item_id,'',NULL,file_role,snapshot_file_name,snapshot_onedrive_url,snapshot_revision FROM design_release_package_item_files WHERE package_item_id=?");
     $copyFiles->execute([$newItemId,$oldItemId]);
    }else{
     $ext=strtolower(pathinfo($fileName,PATHINFO_EXTENSION));$role=$ext==='pdf'?'pdf':(in_array($ext,['dwg','dxf','dgn','rvt','rfa','ifc','skp','pln','pla','3dm','step','stp','iges','igs'],true)?'cad':'other');
     $fileMetaQ=$db->prepare('SELECT onedrive_item_id FROM document_files WHERE id=?');$fileMetaQ->execute([$fileId]);$driveId=(string)$fileMetaQ->fetchColumn();
     $db->prepare('INSERT INTO design_release_package_item_files(package_item_id,document_file_id,source_editable_id,onedrive_item_id,file_role,snapshot_file_name,snapshot_onedrive_url,snapshot_revision) VALUES(?,?,NULL,?,?,?,?,?)')->execute([$newItemId,$fileId,$driveId,$role,$fileName,$fileUrl,$revision]);
     $editableQ=$db->prepare('SELECT id,file_name,file_extension,onedrive_item_id,onedrive_url FROM document_file_editables WHERE document_file_id=? ORDER BY id');$editableQ->execute([$fileId]);
     $editableInsert=$db->prepare('INSERT INTO design_release_package_item_files(package_item_id,document_file_id,source_editable_id,onedrive_item_id,file_role,snapshot_file_name,snapshot_onedrive_url,snapshot_revision) VALUES(?,?,?,?,?,?,?,?)');
     foreach($editableQ->fetchAll() as $ef){$ee=strtolower((string)$ef['file_extension']);$er=in_array($ee,['dwg','dxf','dgn','rvt','rfa','ifc','skp','pln','pla','3dm','step','stp','iges','igs'],true)?'cad':'other';$editableInsert->execute([$newItemId,$fileId,(int)$ef['id'],(string)$ef['onedrive_item_id'],$er,(string)$ef['file_name'],(string)$ef['onedrive_url'],$revision]);}
    }
   }
   $sourceRefItems=[];foreach($oldItems as $oi)$sourceRefItems[]=['snapshot_doc_code'=>$oi['snapshot_doc_code'],'snapshot_title'=>$oi['snapshot_title'],'snapshot_stage'=>$oi['snapshot_stage'],'snapshot_discipline'=>$oi['snapshot_discipline'],'snapshot_revision'=>$oi['snapshot_revision'],'snapshot_file_name'=>$oi['snapshot_file_name']];
   $snapshotJson=json_encode($sourceRefItems,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
   $db->prepare("INSERT INTO design_release_package_references(package_id,referenced_package_id,snapshot_package_code,snapshot_title,snapshot_package_version,snapshot_consultant,snapshot_purpose,snapshot_discipline,snapshot_design_stage,snapshot_scope,snapshot_basis_notes,snapshot_released_at,snapshot_items_json,relationship_note) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
    ->execute([$newId,$id,$pkg['package_code'],$pkg['title'],$sourceVersion,(string)($pkg['consultant_name']??''),$pkg['purpose'],(string)($pkg['issuing_discipline']??''),$pkg['design_stage'],$pkg['scope_description'],$pkg['basis_notes'],$pkg['released_at'],$snapshotJson,'Gói nguồn được cập nhật; giữ nguyên snapshot phát hành trước đó.']);
   $assessmentIds=array_values(array_unique(array_map('intval',array_column($updates,'assessment_id'))));$assessmentMarks=implode(',',array_fill(0,count($assessmentIds),'?'));
   $linkAssessment=$db->prepare('UPDATE design_release_update_assessments SET update_package_id=? WHERE package_id=? AND status=\'needs_update\' AND update_package_id IS NULL AND id IN ('.$assessmentMarks.')');$linkAssessment->execute(array_merge([$newId,$id],$assessmentIds));
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'update_draft_created','','draft',?,?)")->execute([$newId,$userId,'Tạo từ gói nguồn '.$pkg['package_code'].'; thay mới '.count($updates).' bản vẽ: '.implode(', ',array_slice($changeLines,0,12))]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'update_draft_created','released','released',?,?)")->execute([$id,$userId,'Đã tạo bản nháp cập nhật '.$newCode.' từ gói này. Snapshot gói phát hành cũ không thay đổi.']);
   $db->commit();
   try{$leadQ=$db->prepare("SELECT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1");$leadQ->execute([$pid]);$targets=array_map('intval',$leadQ->fetchAll(PDO::FETCH_COLUMN));$specialQ=$db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE project_id=? AND role_key='specialist' AND active=1 AND discipline_id IN (SELECT discipline_id FROM design_release_package_disciplines WHERE package_id=?)");$specialQ->execute([$pid,$newId]);$targets=array_values(array_unique(array_merge($targets,array_map('intval',$specialQ->fetchAll(PDO::FETCH_COLUMN)))));qltk_create_project_notifications($db,$pid,'action_required','Đã tạo bản nháp cập nhật '.$newCode,'Gói '.$newCode.' được tạo từ gói đã phát hành '.$pkg['package_code'].'. Vui lòng rà soát danh sách bản vẽ phiên bản mới.','release_packages.php?project_id='.$pid.'&package_id='.$newId,$targets,'release_package',$newId);}catch(Throwable $notifyError){error_log('[QLTK_RELEASE_UPDATE_DRAFT_NOTIFY] '.$notifyError->getMessage());}
   $_SESSION['release_package_notice']='Đã tạo bản nháp '.$newCode.' từ gói '.$pkg['package_code'].'. Các bản vẽ đã được thay bằng CURRENT mới nhất; bạn có thể rà soát và điều chỉnh trước khi trình duyệt.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$newId);exit;
  }
  if($action==='request_cancel'){
   $reason=trim((string)($_POST['cancel_reason']??''));
   if($reason==='')rp_fail(qltk_t('Bắt buộc ghi lý do đề xuất hủy gói.'));
   if(strlen($reason)>5000)rp_fail(qltk_t('Lý do đề xuất hủy tối đa 5.000 ký tự.'));
   $isAssignedSpecialist=rp_can_package_specialist($db,$userId,false,$pid,rp_package_discipline_ids($db,$id,(int)$pkg['issuing_discipline_id']));
   $isAssignedLead=rp_can_lead($db,$userId,false,$pid);
   if(!$isAssignedSpecialist&&!$isAssignedLead)rp_fail(qltk_t('Chỉ Chuyên viên được phân công hoặc Chủ nhiệm dự án mới được đề xuất hủy gói.'));
   $db->beginTransaction();
   $lockQ=$db->prepare('SELECT status,package_code,title FROM design_release_packages WHERE id=? AND project_id=? FOR UPDATE');
   $lockQ->execute([$id,$pid]);$lockedPackage=$lockQ->fetch();
   if(!$lockedPackage)rp_fail(qltk_t('Không tìm thấy gói phát hành.'));
   $cancellableStatuses=['draft','returned_to_specialist','pending_lead','pending_director','approved_for_release'];
   if(!in_array($lockedPackage['status'],$cancellableStatuses,true))rp_fail(qltk_t('Gói đã phát hành, đã hủy hoặc đã khóa nên không thể đề xuất hủy.'));
   $pendingQ=$db->prepare("SELECT id FROM design_release_package_cancellations WHERE package_id=? AND status='pending' LIMIT 1");
   $pendingQ->execute([$id]);if($pendingQ->fetchColumn())rp_fail(qltk_t('Gói đã có đề xuất hủy đang chờ duyệt.'));
   $insert=$db->prepare("INSERT INTO design_release_package_cancellations(package_id,requested_by,reason,status) VALUES(?,?,?,'pending')");
   $insert->execute([$id,$userId,$reason]);$cancelId=(int)$db->lastInsertId();
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'cancellation_requested',?,?,?,?)")
      ->execute([$id,$lockedPackage['status'],$lockedPackage['status'],$userId,'Đề xuất hủy · '.$reason]);
   $db->commit();
   try{
    if(in_array($lockedPackage['status'],['pending_director','approved_for_release'],true)){
     $approvers=$db->query("SELECT user_id FROM project_user_roles WHERE role_key='director' AND project_id IS NULL AND active=1")->fetchAll(PDO::FETCH_COLUMN);
     $target='GĐB';
    }else{
     $notifyQ=$db->prepare("SELECT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1");
     $notifyQ->execute([$pid]);$approvers=$notifyQ->fetchAll(PDO::FETCH_COLUMN);$target='Chủ nhiệm';
    }
    qltk_create_project_notifications($db,$pid,'action_required','Đề xuất hủy gói cần '.$target.' duyệt: '.$lockedPackage['package_code'],
     'Gói '.$lockedPackage['package_code'].' · '.$lockedPackage['title'].' có đề xuất hủy. Lý do: '.$reason,
     'release_packages.php?project_id='.$pid.'&package_id='.$id,array_map('intval',$approvers),'release_package_cancellation',$cancelId);
   }catch(Throwable $notifyError){error_log('[QLTK_PACKAGE_CANCELLATION_NOTIFY] '.$notifyError->getMessage());}
   $_SESSION['release_package_notice']='Đã gửi đề xuất hủy gói. Gói tạm khóa các thao tác khác trong khi chờ cấp có thẩm quyền quyết định.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='decide_cancel'){
   $cancelId=(int)($_POST['cancellation_id']??0);$decision=(string)($_POST['decision']??'');
   $reviewComment=trim((string)($_POST['cancel_review_comment']??''));
   if(!in_array($decision,['approved','rejected'],true))rp_fail(qltk_t('Quyết định hủy gói không hợp lệ.'));
   if($decision==='rejected'&&$reviewComment==='')rp_fail(qltk_t('Khi từ chối đề xuất hủy, bắt buộc ghi lý do.'));
   $db->beginTransaction();
   $cancelQ=$db->prepare("SELECT c.*,rp.status package_status,rp.package_code,rp.title,rp.created_by FROM design_release_package_cancellations c JOIN design_release_packages rp ON rp.id=c.package_id WHERE c.id=? AND c.package_id=? FOR UPDATE");
   $cancelQ->execute([$cancelId,$id]);$cancel=$cancelQ->fetch();
   if(!$cancel||$cancel['status']!=='pending')rp_fail(qltk_t('Đề xuất hủy không còn ở trạng thái chờ duyệt.'));
   if(in_array($cancel['package_status'],['pending_director','approved_for_release'],true)){
    if(!$isDirector)rp_fail(qltk_t('Gói đã chuyển tới cấp GĐB; chỉ GĐB được quyết định đề xuất hủy.'));
    $reviewLevel='director';
   }else{
    if(!rp_can_lead($db,$userId,false,$pid))rp_fail(qltk_t('Gói chưa chuyển tới GĐB; chỉ Chủ nhiệm dự án được quyết định đề xuất hủy.'));
    $reviewLevel='lead';
   }
   if(!in_array($cancel['package_status'],['draft','returned_to_specialist','pending_lead','pending_director','approved_for_release'],true))rp_fail(qltk_t('Gói đã phát hành/khóa nên không thể hủy.'));
   $nextStatus=$decision==='approved'?'cancelled':$cancel['package_status'];
   $db->prepare("UPDATE design_release_package_cancellations SET status=?,reviewed_by=?,reviewed_at=NOW(),review_comment=? WHERE id=? AND status='pending'")
      ->execute([$decision,$userId,$reviewComment,$cancelId]);
   if($decision==='approved'){
    $update=$db->prepare("UPDATE design_release_packages SET status='cancelled' WHERE id=? AND status=?");
    $update->execute([$id,$cancel['package_status']]);
    if($update->rowCount()!==1)rp_fail(qltk_t('Trạng thái gói đã thay đổi. Hãy tải lại và kiểm tra trước khi quyết định.'));
   }
   $eventDetails=($decision==='approved'?'Đã duyệt hủy. ':'Từ chối đề xuất hủy. ').'Lý do đề xuất: '.$cancel['reason'].($reviewComment!==''?' · Ý kiến duyệt: '.$reviewComment:'');
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,?,?,?,?,?)")
      ->execute([$id,$decision==='approved'?'cancellation_approved':'cancellation_rejected',$cancel['package_status'],$nextStatus,$userId,$eventDetails]);
   $db->commit();
   try{
    $recipients=array_values(array_unique([(int)$cancel['requested_by'],(int)$cancel['created_by']]));
    qltk_create_project_notifications($db,$pid,'review_result',($decision==='approved'?'Đề xuất hủy gói đã được duyệt: ':'Đề xuất hủy gói bị từ chối: ').$cancel['package_code'],
     'Gói '.$cancel['package_code'].' · '.$cancel['title'].'. '.($decision==='approved'?'Gói đã chuyển sang trạng thái Đã hủy.':'Gói tiếp tục ở trạng thái trước đó.').' '.$reviewComment,
     'release_packages.php?project_id='.$pid.'&package_id='.$id,$recipients,'release_package_cancellation',$cancelId);
   }catch(Throwable $notifyError){error_log('[QLTK_PACKAGE_CANCELLATION_RESULT_NOTIFY] '.$notifyError->getMessage());}
   $_SESSION['release_package_notice']=$decision==='approved'?'Đã duyệt hủy. Gói chuyển sang Đã hủy và toàn bộ hồ sơ/lịch sử được giữ nguyên.':'Đã từ chối đề xuất hủy. Gói tiếp tục ở trạng thái trước đó.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  $pendingCancelCheck=$db->prepare("SELECT id FROM design_release_package_cancellations WHERE package_id=? AND status='pending' LIMIT 1");
  $pendingCancelCheck->execute([$id]);if($pendingCancelCheck->fetchColumn())rp_fail(qltk_t('Gói đang chờ duyệt đề xuất hủy; tạm thời không thể thực hiện thao tác khác.'));
  $editable=in_array($pkg['status'],['draft','returned_to_specialist'],true);
  if($action==='update_implementation'){
   if($pkg['purpose']!=='coordination_internal')rp_fail(qltk_t('Trạng thái triển khai theo dõi tại gói phối hợp nội bộ.'));
   if(!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Chỉ Chủ nhiệm dự án hoặc Admin được cập nhật trạng thái triển khai.'));
   if($pkg['status']!=='released')rp_fail(qltk_t('Chỉ cập nhật trạng thái triển khai sau khi gói đã phát hành.'));
   $implementation=(string)($_POST['implementation_status']??'');$allowed=['not_issued','tendering','tendered','contracted','under_construction','completed'];
   if(!in_array($implementation,$allowed,true))rp_fail(qltk_t('Trạng thái triển khai không hợp lệ.'));
   $implementationNote=trim((string)($_POST['implementation_notes']??''));
   $db->prepare('UPDATE design_release_packages SET implementation_status=?,implementation_notes=? WHERE id=?')->execute([$implementation,$implementationNote,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'implementation_updated',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,$implementation.' · '.$implementationNote]);
   $_SESSION['release_package_notice']='Đã cập nhật trạng thái triển khai thực tế của gói.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='add_package_references'){
   if(!$editable)rp_fail(qltk_t('Gói đã trình duyệt hoặc phát hành, không thể thay đổi tham chiếu.'));
   if(!rp_can_package_specialist($db,$userId,$isAdmin,$pid,rp_package_discipline_ids($db,$id,(int)$pkg['issuing_discipline_id'])))rp_fail(qltk_t('Chỉ Chuyên viên thuộc bộ môn tham gia gói mới được bổ sung gói tham chiếu.'));
   $selected=$_POST['reference_package_ids']??[];if(!is_array($selected)||!$selected)rp_fail(qltk_t('Hãy chọn ít nhất một gói phát hành đã phát hành.'));
   $added=0;
   foreach(array_unique(array_map('intval',$selected)) as $refPackageId){
    if($refPackageId<1||$refPackageId===$id)continue;
    $rq=$db->prepare("SELECT rp.*,d.name issuing_discipline,COALESCE(pc.consultant_name,'') snapshot_consultant FROM design_release_packages rp JOIN disciplines d ON d.id=rp.issuing_discipline_id LEFT JOIN project_consultants pc ON pc.id=rp.project_consultant_id WHERE rp.id=? AND rp.project_id=? AND rp.status='released'");
    $rq->execute([$refPackageId,$pid]);$refPackage=$rq->fetch();
    if(!$refPackage)continue;
    $iq=$db->prepare('SELECT id,snapshot_doc_code,snapshot_title,snapshot_stage,snapshot_discipline,snapshot_revision,snapshot_file_name,snapshot_onedrive_url,item_note FROM design_release_package_items WHERE package_id=? ORDER BY id');$iq->execute([$refPackageId]);$snapshotItems=$iq->fetchAll();
    $ir=$db->prepare('SELECT snapshot_doc_code,snapshot_title,snapshot_discipline,snapshot_revision,relationship_note FROM design_release_item_references WHERE package_item_id=? ORDER BY id');
    foreach($snapshotItems as &$snapshotItem){$ir->execute([(int)$snapshotItem['id']]);$snapshotItem['references']=$ir->fetchAll();unset($snapshotItem['id']);}unset($snapshotItem);
    $snapshotJson=json_encode($snapshotItems,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $ins=$db->prepare('INSERT IGNORE INTO design_release_package_references(package_id,referenced_package_id,snapshot_package_code,snapshot_title,snapshot_package_version,snapshot_consultant,snapshot_purpose,snapshot_discipline,snapshot_design_stage,snapshot_scope,snapshot_basis_notes,snapshot_released_at,snapshot_items_json,relationship_note) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $ins->execute([$id,$refPackageId,$refPackage['package_code'],$refPackage['title'],$refPackage['package_version']??'v1',$refPackage['snapshot_consultant'],$refPackage['purpose'],$refPackage['issuing_discipline'],$refPackage['design_stage'],$refPackage['scope_description'],$refPackage['basis_notes'],$refPackage['released_at'],$snapshotJson,trim((string)($_POST['package_reference_note_'.$refPackageId]??$_POST['package_reference_note']??''))]);
    if($ins->rowCount()>0)$added++;
   }
   if($added<1)rp_fail(qltk_t('Không có gói tham chiếu hợp lệ mới được thêm. Chỉ chọn gói đã phát hành trong cùng Project và phạm vi WBS phù hợp.'));
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'package_reference_added',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,'Bổ sung '.$added.' gói phát hành tham chiếu']);
   $_SESSION['release_package_notice']='Đã lưu '.$added.' gói phát hành tham chiếu cùng snapshot danh mục hồ sơ.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='remove_package_reference'){
   if(!$editable)rp_fail(qltk_t('Gói đã trình duyệt hoặc phát hành, không thể thay đổi tham chiếu.'));
   if(!rp_can_package_specialist($db,$userId,$isAdmin,$pid,rp_package_discipline_ids($db,$id,(int)$pkg['issuing_discipline_id']))&&!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Bạn không có quyền bỏ gói tham chiếu.'));
   $referenceId=(int)($_POST['reference_id']??0);
   $db->prepare('DELETE FROM design_release_package_references WHERE id=? AND package_id=?')->execute([$referenceId,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'package_reference_removed',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,'Loại bỏ gói tham chiếu #'.$referenceId]);
   $_SESSION['release_package_notice']='Đã bỏ gói phát hành tham chiếu.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='decide_update_discipline'){
   $sourcePackageId=rp_update_source_package_id($db,$id);
   if(!$editable||!$sourcePackageId)rp_fail(qltk_t('Chỉ gói nháp cập nhật mới có bước xác nhận này.'));
   $did=(int)($_POST['discipline_id']??0);$decision=(string)($_POST['update_decision']??'');$expectedDays=(int)($_POST['expected_days']??0);$decisionNotes=trim((string)($_POST['decision_notes']??''));
   if(!in_array($decision,['needs_update','not_needed'],true))rp_fail(qltk_t('Lựa chọn cập nhật bộ môn không hợp lệ.'));
   if($decision==='needs_update'&&($expectedDays<1||$expectedDays>365))rp_fail(qltk_t('Khi chọn CẦN CẬP NHẬT, hãy nhập thời gian dự kiến từ 1 đến 365 ngày.'));
   if(strlen($decisionNotes)>2000)rp_fail(qltk_t('Ghi chú phạm vi cập nhật tối đa 2.000 ký tự.'));
   if(!in_array($did,rp_package_discipline_ids($db,$id,(int)$pkg['issuing_discipline_id']),true)||!rp_can_specialist($db,$userId,$isAdmin,$pid,$did))rp_fail(qltk_t('Bạn chỉ được xác nhận bộ môn được phân công.'));
   $db->beginTransaction();$packageLock=$db->prepare("SELECT status FROM design_release_packages WHERE id=? AND project_id=? FOR UPDATE");$packageLock->execute([$id,$pid]);$lockedPackageStatus=$packageLock->fetchColumn();if(!in_array($lockedPackageStatus,['draft','returned_to_specialist'],true))rp_fail(qltk_t('Gói vừa chuyển bước duyệt; hãy tải lại trang.'));$lock=$db->prepare("SELECT status FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=? FOR UPDATE");$lock->execute([$id,$did]);$progressStatus=$lock->fetchColumn();
   if($progressStatus===false||$progressStatus==='completed')rp_fail(qltk_t('Phần bộ môn đã hoàn thành hoặc không còn chờ xác nhận.'));
   $done=$decision==='not_needed';
   $db->prepare("UPDATE design_release_package_discipline_progress SET update_decision=?,status=?,completed_by=?,completed_at=?,decision_by=?,decision_at=NOW(),expected_days=?,decision_notes=? WHERE package_id=? AND discipline_id=?")->execute([$decision,$done?'completed':'pending',$done?$userId:null,$done?date('Y-m-d H:i:s'):null,$userId,$done?null:$expectedDays,$decisionNotes,$id,$did]);
   if($done)$db->prepare("UPDATE design_release_update_assessments SET status='not_needed',decision_at=NOW() WHERE package_id=? AND discipline_id=? AND status='needs_update' AND (update_package_id IS NULL OR update_package_id=?)")->execute([$sourcePackageId,$did,$id]);
   else $db->prepare("UPDATE design_release_update_assessments SET status='needs_update',decision_at=NOW() WHERE package_id=? AND discipline_id=? AND status='not_needed' AND update_package_id=?")->execute([$sourcePackageId,$did,$id]);
   $dnQ=$db->prepare('SELECT name FROM disciplines WHERE id=?');$dnQ->execute([$did]);$dn=(string)$dnQ->fetchColumn();
   $eventText=$done?'Bộ môn '.$dn.' xác nhận KHÔNG CẦN CẬP NHẬT.':'Bộ môn '.$dn.' xác nhận CẦN CẬP NHẬT; thời gian dự kiến '.$expectedDays.' ngày.'.($decisionNotes!==''?' Ghi chú: '.$decisionNotes:'');
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'update_discipline_decided',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,$eventText]);
   $remainingQ=$db->prepare("SELECT COUNT(*) FROM design_release_package_discipline_progress WHERE package_id=? AND status<>'completed'");$remainingQ->execute([$id]);$remaining=(int)$remainingQ->fetchColumn();
   if($remaining===0){$db->prepare("UPDATE design_release_packages SET status='pending_lead',submitted_by=? WHERE id=? AND status IN ('draft','returned_to_specialist')")->execute([$userId,$id]);$db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'all_disciplines_completed',?,?,?,?)")->execute([$id,$pkg['status'],'pending_lead',$userId,'Tất cả bộ môn đã xác nhận cập nhật hoặc không cần cập nhật; chuyển CNDA kiểm tra và phê duyệt.']);}
   $db->commit();
   if($remaining===0){try{$leadQ=$db->prepare("SELECT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1");$leadQ->execute([$pid]);qltk_create_project_notifications($db,$pid,'action_required','Gói cập nhật đã đủ xác nhận bộ môn: '.$pkg['package_code'],'Tất cả bộ môn đã hoàn thành phần cập nhật hoặc xác nhận không cần cập nhật cho gói '.$pkg['package_code'].'. Vui lòng kiểm tra và phê duyệt.','release_packages.php?project_id='.$pid.'&package_id='.$id,array_map('intval',$leadQ->fetchAll(PDO::FETCH_COLUMN)),'release_package',$id);}catch(Throwable $notifyError){error_log('[QLTK_RELEASE_UPDATE_DISCIPLINE_DONE] '.$notifyError->getMessage());}}
   $_SESSION['release_package_notice']=$remaining===0?'Tất cả bộ môn đã xác nhận. Gói cập nhật đã chuyển CNDA kiểm tra, phê duyệt.':($done?'Đã ghi nhận bộ môn '.$dn.' không cần cập nhật.':'Đã ghi nhận bộ môn '.$dn.' cần cập nhật. Hãy bổ sung bản vẽ CURRENT bị ảnh hưởng rồi hoàn thành phần mình.');
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='complete_discipline'){
   if(!$editable)rp_fail(qltk_t('Gói đã chuyển sang bước duyệt; không thể xác nhận bộ môn.'));
   $did=(int)($_POST['discipline_id']??0);$packageDisciplineIds=rp_package_discipline_ids($db,$id,(int)$pkg['issuing_discipline_id']);
   if(!in_array($did,$packageDisciplineIds,true)||!rp_can_specialist($db,$userId,$isAdmin,$pid,$did))rp_fail(qltk_t('Bạn chỉ được hoàn thành phần bộ môn được phân công trong gói.'));
   $updateSourceId=rp_update_source_package_id($db,$id);
   if($updateSourceId){
    $decisionQ=$db->prepare("SELECT update_decision FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=?");$decisionQ->execute([$id,$did]);
    if($decisionQ->fetchColumn()!=='needs_update')rp_fail(qltk_t('Bộ môn cần xác nhận CẦN CẬP NHẬT trước khi hoàn thành phần hồ sơ.'));
    $pendingAssessQ=$db->prepare("SELECT COUNT(*) FROM design_release_update_assessments a JOIN design_release_package_items oi ON oi.id=a.package_item_id AND oi.package_id=a.package_id JOIN document_files nf ON nf.id=a.new_document_file_id LEFT JOIN design_release_package_items ni ON ni.package_id=? AND ni.document_id=oi.document_id WHERE a.package_id=? AND a.discipline_id=? AND a.status='needs_update' AND (ni.id IS NULL OR ni.document_file_id<>a.new_document_file_id OR nf.is_current<>1 OR nf.review_status NOT IN ('approved','legacy_approved'))");
    $pendingAssessQ->execute([$id,$updateSourceId,$did]);if((int)$pendingAssessQ->fetchColumn()>0)rp_fail(qltk_t('Bộ môn còn bản vẽ đã đánh giá CẦN CẬP NHẬT nhưng chưa thay bằng đúng phiên bản CURRENT mới nhất.'));
    $changedQ=$db->prepare("SELECT COUNT(*) FROM design_release_package_items ni JOIN documents nd ON nd.id=ni.document_id WHERE ni.package_id=? AND nd.discipline_id=? AND (NOT EXISTS(SELECT 1 FROM design_release_package_items oi WHERE oi.package_id=? AND oi.document_id=ni.document_id) OR ni.document_file_id<>(SELECT oi.document_file_id FROM design_release_package_items oi WHERE oi.package_id=? AND oi.document_id=ni.document_id LIMIT 1))");
    $changedQ->execute([$id,$did,$updateSourceId,$updateSourceId]);if((int)$changedQ->fetchColumn()<1)rp_fail(qltk_t('Bạn đã chọn CẦN CẬP NHẬT nhưng chưa thay thế/bổ sung bản vẽ CURRENT nào.'));
   }
   $db->beginTransaction();$lockPackage=$db->prepare("SELECT id FROM design_release_packages WHERE id=? AND project_id=? AND status IN ('draft','returned_to_specialist') FOR UPDATE");$lockPackage->execute([$id,$pid]);if(!$lockPackage->fetchColumn())rp_fail(qltk_t('Gói vừa thay đổi trạng thái; hãy tải lại trang.'));$progressLock=$db->prepare('SELECT status FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=? FOR UPDATE');$progressLock->execute([$id,$did]);$currentProgress=$progressLock->fetchColumn();if($currentProgress===false)rp_fail(qltk_t('Không tìm thấy trạng thái bộ môn trong gói.'));if($currentProgress==='completed')rp_fail(qltk_t('Bộ môn này đã được xác nhận hoàn thành.'));$db->prepare("UPDATE design_release_package_discipline_progress SET status='completed',completed_by=?,completed_at=NOW() WHERE package_id=? AND discipline_id=?")->execute([$userId,$id,$did]);
   $nameQ=$db->prepare('SELECT name FROM disciplines WHERE id=?');$nameQ->execute([$did]);$disciplineName=(string)$nameQ->fetchColumn();
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'discipline_completed',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,'Đã hoàn thành phần bộ môn '.$disciplineName]);
   $remainingQ=$db->prepare("SELECT COUNT(*) FROM design_release_package_discipline_progress WHERE package_id=? AND status<>'completed'");$remainingQ->execute([$id]);$remaining=(int)$remainingQ->fetchColumn();
   if($remaining===0){$db->prepare("UPDATE design_release_packages SET status='pending_lead',submitted_by=? WHERE id=? AND status IN ('draft','returned_to_specialist')")->execute([$userId,$id]);$db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'all_disciplines_completed',?,?,?,?)")->execute([$id,$pkg['status'],'pending_lead',$userId,'Tất cả bộ môn đã hoàn thành; chuyển Chủ nhiệm dự án kiểm tra và phê duyệt.']);}
   $db->commit();
   if($remaining===0){try{$leadUsers=$db->prepare("SELECT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1");$leadUsers->execute([$pid]);qltk_create_project_notifications($db,$pid,'action_required','Gói phát hành đã đủ bộ môn: '.$pkg['package_code'],'Tất cả bộ môn đã hoàn thành gói '.$pkg['package_code'].' · '.$pkg['title'].'. Vui lòng kiểm tra và phê duyệt.','release_packages.php?project_id='.$pid.'&package_id='.$id,array_map('intval',$leadUsers->fetchAll(PDO::FETCH_COLUMN)),'release_package',$id);}catch(Throwable $notifyError){error_log('[QLTK_RELEASE_PACKAGE_DISCIPLINE_DONE] '.$notifyError->getMessage());}}
   $_SESSION['release_package_notice']=$remaining===0?'Tất cả bộ môn đã hoàn thành. Gói đã chuyển Chủ nhiệm kiểm tra, phê duyệt.':'Đã ghi nhận hoàn thành bộ môn '.$disciplineName.'. Còn '.$remaining.' bộ môn chưa hoàn thành.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='reopen_discipline'){
   if(!$editable||!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Chỉ CNDA được mở lại phần bộ môn khi gói còn ở trạng thái lập.'));
   $did=(int)($_POST['discipline_id']??0);if(!in_array($did,rp_package_discipline_ids($db,$id,(int)$pkg['issuing_discipline_id']),true))rp_fail(qltk_t('Bộ môn không thuộc phạm vi gói.'));
   $db->prepare("UPDATE design_release_package_discipline_progress SET status='pending',completed_by=NULL,completed_at=NULL,update_decision=NULL,decision_by=NULL,decision_at=NULL WHERE package_id=? AND discipline_id=?")->execute([$id,$did]);
   $nameQ=$db->prepare('SELECT name FROM disciplines WHERE id=?');$nameQ->execute([$did]);$dn=(string)$nameQ->fetchColumn();
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'discipline_reopened',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,'CNDA mở lại phần bộ môn '.$dn]);
   $_SESSION['release_package_notice']='Đã mở lại phần bộ môn '.$dn.'.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='add_item'){
   if(!$editable)rp_fail(qltk_t('Gói đã trình duyệt hoặc phát hành, không thể thay đổi thành phần.'));
   $packageDisciplineIds=rp_package_discipline_ids($db,$id,(int)$pkg['issuing_discipline_id']);if(!rp_can_package_specialist($db,$userId,$isAdmin,$pid,$packageDisciplineIds))rp_fail(qltk_t('Bạn chưa được phân công vào bộ môn nào thuộc phạm vi gói phát hành.'));$updateSourceForAdd=rp_update_source_package_id($db,$id);
   $selectedFiles=$_POST['document_file_ids']??[];
   if(!is_array($selectedFiles)||!$selectedFiles){$legacyFileId=(int)($_POST['document_file_id']??0);$selectedFiles=$legacyFileId>0?[$legacyFileId]:[];}
   $selectedFiles=array_values(array_unique(array_filter(array_map('intval',$selectedFiles),static function($v){return $v>0;})));
   if(!$selectedFiles)rp_fail(qltk_t('Hãy chọn ít nhất một hồ sơ CURRENT để bổ sung.'));
   if(count($selectedFiles)>200)rp_fail(qltk_t('Mỗi lần bổ sung tối đa 200 hồ sơ.'));
$packageStageId=(int)($pkg['project_stage_id']??0);
    $fileQuery=$db->prepare("SELECT f.id,f.document_id,f.revision,f.file_name,f.onedrive_url,f.onedrive_item_id,d.doc_code,d.title,d.stage,d.discipline,d.project_id,d.discipline_id,d.project_consultant_id FROM document_files f JOIN documents d ON d.id=f.document_id LEFT JOIN project_stages ps ON ps.id=? AND ps.project_id=d.project_id WHERE f.id=? AND d.project_id=? AND (?=0 OR LOWER(TRIM(d.stage)) IN (LOWER(TRIM(ps.stage_code)),LOWER(TRIM(ps.stage_name)))) AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')");
   $selectedDocs=[];
   foreach($selectedFiles as $selectedFileId){
    $fileQuery->execute([$packageStageId,$selectedFileId,$pid,$packageStageId]);$selectedDoc=$fileQuery->fetch();
    if(!$selectedDoc)rp_fail(qltk_t('Có hồ sơ không còn CURRENT/đã duyệt hoặc không thuộc Project này. Hãy tải lại danh sách rồi chọn lại.'));
    if(!in_array((int)$selectedDoc['discipline_id'],$packageDisciplineIds,true))rp_fail(qltk_t('Hồ sơ thuộc bộ môn chưa được khai báo trong phạm vi gói phát hành.'));if(!rp_can_specialist($db,$userId,$isAdmin,$pid,(int)$selectedDoc['discipline_id']))rp_fail(qltk_t('Bạn chỉ được bổ sung hồ sơ thuộc bộ môn mình được phân công.'));$doneQ=$db->prepare("SELECT status FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=?");$doneQ->execute([$id,(int)$selectedDoc['discipline_id']]);if($doneQ->fetchColumn()==='completed')rp_fail(qltk_t('Bộ môn này đã xác nhận hoàn thành. Hãy nhờ CNDA mở lại phần bộ môn trước khi bổ sung thêm hồ sơ.'));if($updateSourceForAdd){$decisionQ=$db->prepare("SELECT update_decision FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=?");$decisionQ->execute([$id,(int)$selectedDoc['discipline_id']]);if($decisionQ->fetchColumn()!=='needs_update')rp_fail(qltk_t('Bộ môn cần xác nhận CẦN CẬP NHẬT trước khi bổ sung hoặc thay thế hồ sơ.'));}
    $selectedDocs[]=$selectedDoc;
   }
   $refs=$_POST['reference_file_ids']??[];if(!is_array($refs))$refs=[];
   $refs=array_values(array_unique(array_filter(array_map('intval',$refs),static function($v){return $v>0;})));
   $referenceDocs=[];
   $referenceQuery=$db->prepare("SELECT f.id,f.document_id,f.revision,d.doc_code,d.title,d.discipline FROM document_files f JOIN documents d ON d.id=f.document_id WHERE f.id=? AND d.project_id=? AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')");
   foreach($refs as $refId){$referenceQuery->execute([$refId,$pid]);$refDoc=$referenceQuery->fetch();if($refDoc)$referenceDocs[$refId]=$refDoc;}
   $db->beginTransaction();
   $insertItem=$db->prepare('INSERT INTO design_release_package_items(package_id,document_id,document_file_id,snapshot_doc_code,snapshot_title,snapshot_stage,snapshot_discipline,snapshot_revision,snapshot_file_name,snapshot_onedrive_url,item_role,item_note) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
   $insertRef=$db->prepare('INSERT IGNORE INTO design_release_item_references(package_item_id,referenced_document_id,referenced_document_file_id,snapshot_doc_code,snapshot_title,snapshot_discipline,snapshot_revision,relationship_note) VALUES(?,?,?,?,?,?,?,?)');
   $existsItem=$db->prepare('SELECT id FROM design_release_package_items WHERE package_id=? AND document_file_id=? LIMIT 1');
   $updateSourceId=rp_update_source_package_id($db,$id);$addedDocs=[];$skipped=0;
   foreach($selectedDocs as $doc){
    $existsItem->execute([$id,(int)$doc['id']]);if($existsItem->fetchColumn()){$skipped++;continue;}
    $itemId=0;$sourceItemId=0;
    if($updateSourceId){
     $sameDocQ=$db->prepare('SELECT id FROM design_release_package_items WHERE package_id=? AND document_id=? ORDER BY id LIMIT 1');$sameDocQ->execute([$id,(int)$doc['document_id']]);$sameDocId=(int)$sameDocQ->fetchColumn();
     if($sameDocId){
      $itemId=$sameDocId;$sourceItemQ=$db->prepare('SELECT id,document_file_id FROM design_release_package_items WHERE package_id=? AND document_id=? ORDER BY id LIMIT 1');$sourceItemQ->execute([$updateSourceId,(int)$doc['document_id']]);$sourceItemRow=$sourceItemQ->fetch();$sourceItemId=(int)($sourceItemRow['id']??0);$sourceOldFileId=(int)($sourceItemRow['document_file_id']??0);
      $db->prepare('DELETE FROM design_release_package_item_files WHERE package_item_id=?')->execute([$itemId]);
      $db->prepare('UPDATE design_release_package_items SET document_file_id=?,snapshot_doc_code=?,snapshot_title=?,snapshot_stage=?,snapshot_discipline=?,snapshot_revision=?,snapshot_file_name=?,snapshot_onedrive_url=? WHERE id=? AND package_id=?')->execute([(int)$doc['id'],$doc['doc_code'],$doc['title'],$doc['stage'],$doc['discipline'],$doc['revision'],$doc['file_name'],$doc['onedrive_url'],$itemId,$id]);
     }
    }
    if(!$itemId){$insertItem->execute([$id,(int)$doc['document_id'],(int)$doc['id'],$doc['doc_code'],$doc['title'],$doc['stage'],$doc['discipline'],$doc['revision'],$doc['file_name'],$doc['onedrive_url'],'issued',trim((string)($_POST['item_note']??''))]);$itemId=(int)$db->lastInsertId();}
    $ext=strtolower(pathinfo((string)$doc['file_name'],PATHINFO_EXTENSION));$primaryRole=in_array($ext,['pdf'],true)?'pdf':(in_array($ext,['dwg','dxf','dgn','rvt','rfa','ifc','skp','pln','pla','3dm','step','stp','iges','igs'],true)?'cad':'other');
    $db->prepare('INSERT INTO design_release_package_item_files(package_item_id,document_file_id,source_editable_id,onedrive_item_id,file_role,snapshot_file_name,snapshot_onedrive_url,snapshot_revision) VALUES(?,?,NULL,?,?,?,?,?)')->execute([$itemId,(int)$doc['id'],(string)$doc['onedrive_item_id'],$primaryRole,$doc['file_name'],$doc['onedrive_url'],$doc['revision']]);
    $editableQ=$db->prepare('SELECT id,file_name,file_extension,onedrive_item_id,onedrive_url FROM document_file_editables WHERE document_file_id=? ORDER BY id');$editableQ->execute([(int)$doc['id']]);
    $editableInsert=$db->prepare('INSERT INTO design_release_package_item_files(package_item_id,document_file_id,source_editable_id,onedrive_item_id,file_role,snapshot_file_name,snapshot_onedrive_url,snapshot_revision) VALUES(?,?,?,?,?,?,?,?)');
    foreach($editableQ->fetchAll() as $editableFile){$editableExt=strtolower((string)$editableFile['file_extension']);$editableRole=in_array($editableExt,['dwg','dxf','dgn','rvt','rfa','ifc','skp','pln','pla','3dm','step','stp','iges','igs'],true)?'cad':'other';$editableInsert->execute([$itemId,(int)$doc['id'],(int)$editableFile['id'],(string)$editableFile['onedrive_item_id'],$editableRole,$editableFile['file_name'],$editableFile['onedrive_url'],$doc['revision']]);}
    foreach($referenceDocs as $refId=>$ref){if((int)$ref['id']===(int)$doc['id'])continue;$insertRef->execute([$itemId,(int)$ref['document_id'],(int)$ref['id'],$ref['doc_code'],$ref['title'],$ref['discipline'],$ref['revision'],trim((string)($_POST['reference_note']??''))]);}
    if($updateSourceId&&$sourceItemId){
     $assessFind=$db->prepare("SELECT id FROM design_release_update_assessments WHERE package_id=? AND package_item_id=? AND discipline_id=? AND (update_package_id IS NULL OR update_package_id=?) ORDER BY id DESC LIMIT 1");$assessFind->execute([$updateSourceId,$sourceItemId,(int)$doc['discipline_id'],$id]);$assessmentId=(int)$assessFind->fetchColumn();
     if($assessmentId)$db->prepare("UPDATE design_release_update_assessments SET new_document_file_id=?,status='needs_update',update_package_id=?,decision_at=NOW() WHERE id=?")->execute([(int)$doc['id'],$id,$assessmentId]);
     else $db->prepare("INSERT INTO design_release_update_assessments(project_id,package_id,package_item_id,old_document_file_id,new_document_file_id,discipline_id,status,decision_at,update_package_id) VALUES(?,?,?,?,?,?, 'needs_update',NOW(),?)")->execute([$pid,$updateSourceId,$sourceItemId,$sourceOldFileId,(int)$doc['id'],(int)$doc['discipline_id'],$id]);
    }
    $addedDocs[]=$doc['doc_code'].' ('.$doc['revision'].')';
   }
   if(!$addedDocs)rp_fail(qltk_t('Các hồ sơ đã có trong gói; không có hồ sơ mới để bổ sung.'));
   $details='Bổ sung '.count($addedDocs).' hồ sơ: '.implode(', ',array_slice($addedDocs,0,12)).(count($addedDocs)>12?' …':'');
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'items_added',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,$details]);
   $db->commit();
   $_SESSION['release_package_notice']='Đã bổ sung '.count($addedDocs).' hồ sơ vào gói'.($skipped?' · bỏ qua '.$skipped.' hồ sơ đã có':'').'.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='resend_public_link_email'){
    if($pkg['status']!=='released'||empty($pkg['public_token_hash'])||empty($pkg['public_token_ciphertext']))rp_fail(qltk_t('Gói chưa có link public đang hoạt động.'));
    if(!rp_can_lead($db,$userId,$isAdmin,$pid)&&!$isDirector)rp_fail(qltk_t('Chỉ Chủ nhiệm, GĐB hoặc Admin được gửi lại email link.'));
    $db->prepare("UPDATE design_release_recipients SET public_link_email_status='not_sent',public_link_email_error='' WHERE package_id=? AND recipient_kind='organization' AND email_status<>'inactive_at_release'")->execute([$id]);
    $delivery=rp_send_public_link_emails($db,$id,$userId);
    $_SESSION['release_package_notice']='Đã xử lý gửi lại link public: thành công '.$delivery['sent'].' địa chỉ'.($delivery['failed']?' · lỗi '.$delivery['failed']:'').(empty($delivery['configured'])?' · SMTP chưa bật.':'.');
    header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
   }
   if($action==='create_public_link'){
   if($pkg['status']!=='released')rp_fail(qltk_t('Chỉ gói đã phát hành mới được cấp link công khai.'));
   if(!rp_can_lead($db,$userId,$isAdmin,$pid)&&!$isDirector)rp_fail(qltk_t('Chỉ Chủ nhiệm, GĐB hoặc Admin được cấp link công khai.'));
   $pendingShareQ=$db->prepare("SELECT COUNT(*) FROM design_release_package_item_files WHERE package_item_id IN (SELECT id FROM design_release_package_items WHERE package_id=?) AND onedrive_permission_id<>''");
   $pendingShareQ->execute([$id]);
   if((int)$pendingShareQ->fetchColumn()>0)rp_fail(qltk_t('Gói còn quyền chia sẻ OneDrive cũ chưa thu hồi. Hãy hoàn tất thu hồi trước khi tạo link mới.'));
   $host=(string)($_SERVER['HTTP_HOST']??'');if($host===''||preg_match('/[^a-zA-Z0-9.:-]/',$host))rp_fail(qltk_t('Không xác định được tên miền để tạo link.'));
   // Create anonymous OneDrive view links for every immutable package file.
   // If tenant policy blocks anonymous sharing, do not issue a public QLTK URL.
   require_once __DIR__.'/onedrive_lib.php';
   $od=qltk_od_token(qltk_od_read());
   $filesQ=$db->prepare('SELECT id,onedrive_item_id FROM design_release_package_item_files WHERE package_item_id IN (SELECT id FROM design_release_package_items WHERE package_id=?) ORDER BY id');
   $filesQ->execute([$id]);$shareFiles=$filesQ->fetchAll();
   if(!$shareFiles)rp_fail(qltk_t('Gói chưa có tệp snapshot để chia sẻ.'));
   $shareUpdate=$db->prepare('UPDATE design_release_package_item_files SET public_share_url=?,onedrive_permission_id=? WHERE id=?');
   foreach($shareFiles as $shareFile){
    $driveItemId=trim((string)$shareFile['onedrive_item_id']);
    if($driveItemId==='')rp_fail(qltk_t('Có tệp snapshot thiếu mã OneDrive. Hãy kiểm tra dữ liệu file trước khi cấp link.'));
    $shareUrl='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($driveItemId).'/createLink';
    $shareBody=json_encode(['type'=>'view','scope'=>'anonymous'],JSON_UNESCAPED_SLASHES);
    $shareResult=qltk_od_http($shareUrl,['Authorization: Bearer '.$od['access_token'],'Content-Type: application/json'],$shareBody,'POST');
    $anonymousUrl=(string)($shareResult['json']['link']['webUrl']??'');
    if($anonymousUrl===''||strpos($anonymousUrl,'https://')!==0)rp_fail(qltk_t('Microsoft không trả về link chia sẻ ẩn danh hợp lệ. Kiểm tra chính sách chia sẻ OneDrive của tổ chức.'));
    $permissionId=(string)($shareResult['json']['id']??'');if($permissionId==='')rp_fail(qltk_t('Microsoft không trả về mã quyền chia sẻ để quản lý thu hồi.'));
    $shareUpdate->execute([$anonymousUrl,$permissionId,(int)$shareFile['id']]);
   }
   $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
   $tokenCipher=rp_public_encrypt($token);
   $db->prepare('UPDATE design_release_packages SET public_token_hash=?,public_token_ciphertext=?,public_link_created_at=NOW(),public_link_revoked_at=NULL WHERE id=? AND status=\'released\'')->execute([$hash,$tokenCipher,$id]);
   $scheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
   $basePath=rtrim(str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/'))),'/');
   $db->prepare("UPDATE design_release_recipients SET public_link_email_status='not_sent',public_link_email_error='' WHERE package_id=? AND recipient_kind='organization' AND email_status<>'inactive_at_release'")->execute([$id]);
    $delivery=rp_send_public_link_emails($db,$id,$userId);
    $_SESSION['release_package_notice']='Đã tạo link công khai. Email chứa link đã gửi '.$delivery['sent'].' địa chỉ'.($delivery['failed']?' · lỗi '.$delivery['failed']:'').(empty($delivery['configured'])?' · SMTP chưa bật, có thể gửi lại sau khi cấu hình.':'.');
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='restore_public_link'){
   if($pkg['status']!=='released'||empty($pkg['public_token_hash']))rp_fail(qltk_t('Gói chưa có link đang hoạt động để khôi phục.'));
   if(!rp_can_lead($db,$userId,$isAdmin,$pid)&&!$isDirector)rp_fail(qltk_t('Chỉ Chủ nhiệm, GĐB hoặc Admin được khôi phục link.'));
   $filesQ=$db->prepare("SELECT COUNT(*) total, SUM(CASE WHEN public_share_url IS NOT NULL AND public_share_url<>'' AND onedrive_permission_id<>'' THEN 1 ELSE 0 END) shared FROM design_release_package_item_files WHERE package_item_id IN (SELECT id FROM design_release_package_items WHERE package_id=?)");
   $filesQ->execute([$id]);$shareState=$filesQ->fetch();
   if((int)($shareState['total']??0)<1||(int)($shareState['shared']??0)!==(int)$shareState['total'])rp_fail(qltk_t('Các tệp chưa có đủ quyền chia sẻ OneDrive. Không thể khôi phục link cũ; hãy kiểm tra trạng thái chia sẻ trước.'));
   $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);$cipher=rp_public_encrypt($token);
   $db->prepare('UPDATE design_release_packages SET public_token_hash=?,public_token_ciphertext=? WHERE id=? AND status=\'released\'')->execute([$hash,$cipher,$id]);
   $db->prepare("UPDATE design_release_recipients SET public_link_email_status='not_sent',public_link_email_error='' WHERE package_id=? AND recipient_kind='organization' AND email_status<>'inactive_at_release'")->execute([$id]);
    $delivery=rp_send_public_link_emails($db,$id,$userId);
    $_SESSION['release_package_notice']='Đã khôi phục link QLTK và gửi email link tới '.$delivery['sent'].' địa chỉ'.($delivery['failed']?' · lỗi '.$delivery['failed']:'').(empty($delivery['configured'])?' · SMTP chưa bật, có thể gửi lại sau khi cấu hình.':'.');
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='revoke_public_link'){
   if($pkg['status']!=='released')rp_fail(qltk_t('Chỉ thao tác với gói đã phát hành.'));
   if(!rp_can_lead($db,$userId,$isAdmin,$pid)&&!$isDirector)rp_fail(qltk_t('Chỉ Chủ nhiệm, GĐB hoặc Admin được thu hồi link.'));
   // Revoke the QLTK token first. Even if Graph is temporarily unavailable,
   // the public landing page is immediately disabled and the page is refreshed.
   $hadPublicToken=!empty($pkg['public_token_hash']);
   $db->prepare('UPDATE design_release_packages SET public_token_hash=NULL,public_token_ciphertext=NULL,public_link_revoked_at=NOW() WHERE id=?')->execute([$id]);
    $db->prepare("UPDATE design_release_recipients SET public_link_email_status='link_revoked',public_link_email_error='Link public đã bị thu hồi.' WHERE package_id=? AND recipient_kind='organization' AND public_link_email_status='sent'")->execute([$id]);
   require_once __DIR__.'/onedrive_lib.php';
   $permQ=$db->prepare("SELECT id,onedrive_item_id,onedrive_permission_id FROM design_release_package_item_files WHERE package_item_id IN (SELECT id FROM design_release_package_items WHERE package_id=?) AND onedrive_permission_id<>''");
   $permQ->execute([$id]);$permissions=$permQ->fetchAll();
   $revokedCount=0;$revokeErrors=[];$od=null;
   if($permissions){
    try{$od=qltk_od_token(qltk_od_read());}
    catch(Throwable $tokenError){$revokeErrors[]='Không kết nối được OneDrive để hoàn tất thu hồi.';error_log('[QLTK_PUBLIC_REVOKE_TOKEN] '.$tokenError->getMessage());}
   }
   foreach($permissions as $permission){
    if(!$od)break;
    try{
     $revokeUrl='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode((string)$permission['onedrive_item_id']).'/permissions/'.rawurlencode((string)$permission['onedrive_permission_id']);
     // A 404 means the anonymous permission is already gone, which is a successful end state.
     qltk_od_http($revokeUrl,['Authorization: Bearer '.$od['access_token']],null,'DELETE',true);
     $db->prepare("UPDATE design_release_package_item_files SET onedrive_permission_id='',public_share_url=NULL WHERE id=?")->execute([(int)$permission['id']]);
     $revokedCount++;
    }catch(Throwable $revokeError){
     $revokeErrors[]='Một hoặc nhiều quyền OneDrive chưa thu hồi được.';
     error_log('[QLTK_PUBLIC_REVOKE_PERMISSION] file_row='.(int)$permission['id'].' '.$revokeError->getMessage());
    }
   }
   unset($_SESSION['release_public_link_url']);
   if($hadPublicToken||$permissions){
    try{
     $details='Đã vô hiệu hóa link QLTK; thu hồi OneDrive '.$revokedCount.'/'.count($permissions).' quyền.';
     $eventKey=$revokeErrors?'public_link_revocation_partial':'public_link_revoked';
     $event=$db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,?,'released','released',?,?)");
     $event->execute([$id,$eventKey,$userId,$details]);
    }catch(Throwable $eventError){error_log('[QLTK_PUBLIC_REVOKE_EVENT] '.$eventError->getMessage());}
   }
   $remaining=count($permissions)-$revokedCount;
   if($remaining>0){
    $_SESSION['release_package_notice']='Link QLTK đã bị vô hiệu hóa. Đã thu hồi '.$revokedCount.'/'.count($permissions).' quyền OneDrive; còn '.$remaining.' quyền cần thử thu hồi lại.';
   }else{
    $_SESSION['release_package_notice']='Đã thu hồi link công khai. Link QLTK và các quyền chia sẻ OneDrive đều đã bị vô hiệu hóa.';
   }
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='remove_related_file'){
   if(!$editable)rp_fail(qltk_t('Gói đã trình duyệt hoặc phát hành, không thể thay đổi file.'));
   $fileRowId=(int)($_POST['package_item_file_id']??0);$fileDisciplineQ=$db->prepare('SELECT d.discipline_id FROM design_release_package_item_files x JOIN design_release_package_items i ON i.id=x.package_item_id JOIN documents d ON d.id=i.document_id WHERE x.id=? AND i.package_id=?');$fileDisciplineQ->execute([$fileRowId,$id]);$fileDisciplineId=(int)$fileDisciplineQ->fetchColumn();if(!$fileDisciplineId||(!rp_can_specialist($db,$userId,$isAdmin,$pid,$fileDisciplineId)&&!rp_can_lead($db,$userId,$isAdmin,$pid)))rp_fail(qltk_t('Bạn chỉ được bỏ file thuộc bản vẽ của bộ môn mình được phân công.'));$doneQ=$db->prepare("SELECT status FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=?");$doneQ->execute([$id,$fileDisciplineId]);if($doneQ->fetchColumn()==='completed'&&!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Bộ môn đã xác nhận hoàn thành; hãy nhờ CNDA mở lại trước khi chỉnh sửa.'));
   $db->prepare('DELETE x FROM design_release_package_item_files x JOIN design_release_package_items i ON i.id=x.package_item_id WHERE x.id=? AND i.package_id=? AND x.source_editable_id IS NOT NULL')->execute([$fileRowId,$id]);if(rp_can_lead($db,$userId,$isAdmin,$pid))$db->prepare("UPDATE design_release_package_discipline_progress SET status='pending',completed_by=NULL,completed_at=NULL WHERE package_id=? AND discipline_id=?")->execute([$id,$fileDisciplineId]);
   $_SESSION['release_package_notice']='Đã bỏ file khỏi nhóm bản vẽ.';
   header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='remove_item'){
   if(!$editable)rp_fail(qltk_t('Gói đã trình duyệt hoặc phát hành, không thể thay đổi thành phần.'));
   $itemId=(int)($_POST['item_id']??0);$itemDisciplineQ=$db->prepare('SELECT d.discipline_id,i.document_id FROM design_release_package_items i JOIN documents d ON d.id=i.document_id WHERE i.id=? AND i.package_id=?');$itemDisciplineQ->execute([$itemId,$id]);$itemInfo=$itemDisciplineQ->fetch();$itemDisciplineId=(int)($itemInfo['discipline_id']??0);if(!$itemDisciplineId||(!rp_can_specialist($db,$userId,$isAdmin,$pid,$itemDisciplineId)&&!rp_can_lead($db,$userId,$isAdmin,$pid)))rp_fail(qltk_t('Bạn chỉ được bỏ hồ sơ thuộc bộ môn mình được phân công.'));$updateSourceId=rp_update_source_package_id($db,$id);if($updateSourceId){$sourceItemQ=$db->prepare('SELECT id FROM design_release_package_items WHERE package_id=? AND document_id=? LIMIT 1');$sourceItemQ->execute([$updateSourceId,(int)$itemInfo['document_id']]);if($sourceItemQ->fetchColumn())rp_fail(qltk_t('Không được xóa hồ sơ kế thừa từ gói phát hành gốc. Nếu cần thay đổi, hãy cập nhật phiên bản CURRENT của bản vẽ.'));}$doneQ=$db->prepare("SELECT status FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=?");$doneQ->execute([$id,$itemDisciplineId]);if($doneQ->fetchColumn()==='completed'&&!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Bộ môn đã xác nhận hoàn thành; hãy nhờ CNDA mở lại trước khi chỉnh sửa.'));
   $db->prepare('DELETE FROM design_release_package_items WHERE id=? AND package_id=?')->execute([$itemId,$id]);if(rp_can_lead($db,$userId,$isAdmin,$pid))$db->prepare("UPDATE design_release_package_discipline_progress SET status='pending',completed_by=NULL,completed_at=NULL WHERE package_id=? AND discipline_id=?")->execute([$id,$itemDisciplineId]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'item_removed',?,?,?,?)")->execute([$id,$pkg['status'],$pkg['status'],$userId,'Loại bỏ thành phần gói #'.$itemId]);
   $_SESSION['release_package_notice']='Đã bỏ hồ sơ khỏi gói.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='submit_package'){
   if(!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Chỉ CNDA được chuyển gói sang bước phê duyệt.'));
   if(!in_array($pkg['status'],['draft','returned_to_specialist'],true))rp_fail(qltk_t('Trạng thái gói không cho phép trình duyệt.'));
   $remainingQ=$db->prepare("SELECT COUNT(*) FROM design_release_package_discipline_progress WHERE package_id=? AND status<>'completed'");$remainingQ->execute([$id]);if((int)$remainingQ->fetchColumn()>0)rp_fail(qltk_t('Chưa thể trình duyệt: vẫn còn bộ môn chưa xác nhận hoàn thành.'));
   $countQ=$db->prepare('SELECT COUNT(*) FROM design_release_package_items WHERE package_id=?');$countQ->execute([$id]);if((int)$countQ->fetchColumn()<1)rp_fail(qltk_t('Gói chưa có hồ sơ nào.'));
   $db->prepare("UPDATE design_release_packages SET status='pending_lead',submitted_by=? WHERE id=?")->execute([$userId,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'submitted',?,?,?,?)")->execute([$id,$pkg['status'],'pending_lead',$userId,'Chuyên viên gửi gói phát hành cho Chủ nhiệm duyệt']);
   try {
    $leadUsers=$db->prepare("SELECT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1");
    $leadUsers->execute([$pid]);
    qltk_create_project_notifications($db,$pid,'action_required','Gói phát hành cần Chủ nhiệm duyệt: '.$pkg['package_code'],
     'Gói '.$pkg['package_code'].' · '.$pkg['title'].' đã được gửi trình Chủ nhiệm.','release_packages.php?project_id='.$pid.'&package_id='.$id,
     array_map('intval',$leadUsers->fetchAll(PDO::FETCH_COLUMN)),'release_package',$id);
   } catch(Throwable $notifyError) { error_log('[QLTK_IN_APP_PACKAGE_SUBMIT] '.$notifyError->getMessage()); }
   $_SESSION['release_package_notice']='Đã gửi gói phát hành cho Chủ nhiệm duyệt.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='lead_review'){
   if(!rp_can_lead($db,$userId,$isAdmin,$pid))rp_fail(qltk_t('Chỉ Chủ nhiệm dự án được duyệt bước này.'));
   if($pkg['status']!=='pending_lead')rp_fail(qltk_t('Gói không ở trạng thái chờ Chủ nhiệm duyệt.'));
   $decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));if(!in_array($decision,['approved','rejected'],true))rp_fail(qltk_t('Quyết định không hợp lệ.'));if($decision==='rejected'&&$comments==='')rp_fail(qltk_t('Khi trả về, bắt buộc nhập lý do để Chuyên viên chỉnh sửa.'));
   $isInternalCoordination=($pkg['purpose']==='coordination_internal');
   $next=$decision==='rejected'?'returned_to_specialist':($isInternalCoordination?'released':'pending_director');if($decision==='rejected')$db->prepare("UPDATE design_release_package_discipline_progress SET status='pending',completed_by=NULL,completed_at=NULL,update_decision=NULL,decision_by=NULL,decision_at=NULL WHERE package_id=?")->execute([$id]);
   if($isInternalCoordination&&$decision==='approved'){
    $db->prepare("UPDATE design_release_packages SET status='released',lead_reviewed_by=?,lead_reviewed_at=NOW(),lead_decision=?,lead_comments=?,released_by=?,released_at=NOW(),release_note=? WHERE id=?")
      ->execute([$userId,$decision,$comments,$userId,$comments,$id]);
   }else{
    $db->prepare('UPDATE design_release_packages SET status=?,lead_reviewed_by=?,lead_reviewed_at=NOW(),lead_decision=?,lead_comments=? WHERE id=?')->execute([$next,$userId,$decision,$comments,$id]);
   }
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'lead_reviewed',?,?,?,?)")->execute([$id,$pkg['status'],$next,$userId,$comments]);
   try {
    if($decision==='rejected'){
     qltk_create_project_notifications($db,$pid,'review_result','Gói bị yêu cầu chỉnh sửa: '.$pkg['package_code'],
      'Chủ nhiệm đã trả lại gói '.$pkg['package_code'].' · '.$pkg['title'].'. Lý do: '.$comments,
      'release_packages.php?project_id='.$pid.'&package_id='.$id,[(int)$pkg['created_by']],'release_package',$id);
    } elseif($isInternalCoordination) {
     $recipientUsers=$db->prepare("SELECT DISTINCT r.user_id FROM design_release_recipients rr JOIN project_user_roles r ON r.project_id=? AND r.discipline_id=rr.discipline_id AND r.role_key='specialist' AND r.active=1 WHERE rr.package_id=? AND rr.recipient_kind='discipline'");
     $recipientUsers->execute([$pid,$id]);
     qltk_create_project_notifications($db,$pid,'coordination_release','Gói phối hợp đã phát hành: '.$pkg['package_code'],
      'Chủ nhiệm đã duyệt và phát hành gói phối hợp '.$pkg['package_code'].' · '.$pkg['title'].'. '.$comments,
      'released_products.php?project_id='.$pid.'&package_id='.$id,
      array_map('intval',$recipientUsers->fetchAll(PDO::FETCH_COLUMN)),'release_package',$id);
    } else {
     $directorUsers=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND project_id IS NULL AND active=1");
     $directorUsers->execute();
     qltk_create_project_notifications($db,$pid,'action_required','Gói phát hành cần GĐB duyệt: '.$pkg['package_code'],
      'Chủ nhiệm đã duyệt gói '.$pkg['package_code'].' · '.$pkg['title'].'; gói đang chờ GĐB duyệt cuối.',
      'release_packages.php?project_id='.$pid.'&package_id='.$id,
      array_map('intval',$directorUsers->fetchAll(PDO::FETCH_COLUMN)),'release_package',$id);
    }
   } catch(Throwable $notifyError) { error_log('[QLTK_IN_APP_PACKAGE_LEAD] '.$notifyError->getMessage()); }
   $_SESSION['release_package_notice']=$decision==='rejected'?'CN yêu cầu Chuyên viên chỉnh sửa gói.':($isInternalCoordination?'CN đã duyệt cấp cuối; gói phối hợp nội bộ đã được phát hành.':'CN đã duyệt; gói phát hành cho đơn vị bên ngoài chuyển GĐB duyệt cuối.');header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  if($action==='director_review'){
   if($pkg['purpose']==='coordination_internal')rp_fail(qltk_t('Gói phối hợp nội bộ do Chủ nhiệm duyệt cấp cuối, không chuyển GĐB.'));
   if(!$isDirector&&!$isAdmin)rp_fail(qltk_t('Chỉ GĐB được duyệt cấp cuối.'));
   if($pkg['status']!=='pending_director')rp_fail(qltk_t('Gói không ở trạng thái chờ GĐB duyệt.'));
   $decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));if(!in_array($decision,['approved','rejected'],true))rp_fail(qltk_t('Quyết định không hợp lệ.'));
   $next=$decision==='approved'?'released':'returned_to_specialist';
   if($decision==='approved'){
    // Chốt snapshot danh sách đầu mối tại thời điểm phát hành, kể cả nhân sự mới được thêm sau khi tạo gói.
     rp_sync_external_recipients($db,$pid,$id);
   }
   $db->prepare('UPDATE design_release_packages SET status=?,director_reviewed_by=?,director_reviewed_at=NOW(),director_decision=?,director_comments=?,released_by=IF(?=\'released\',?,released_by),released_at=IF(?=\'released\',NOW(),released_at),release_note=IF(?=\'released\',?,release_note) WHERE id=?')->execute([$next,$userId,$decision,$comments,$next,$userId,$next,$next,$comments,$id]);
   $db->prepare("INSERT INTO design_release_package_events(package_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'director_reviewed',?,?,?,?)")->execute([$id,$pkg['status'],$next,$userId,$comments]);
   try {
    if($decision==='approved'){
     $projectUsers=$db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE project_id=? AND active=1");
     $projectUsers->execute([$pid]);
     qltk_create_project_notifications($db,$pid,'external_release','Gói phát hành bên ngoài đã được GĐB duyệt: '.$pkg['package_code'],
      'Gói '.$pkg['package_code'].' · '.$pkg['title'].' đã được GĐB phê duyệt và phát hành. '.$comments,
      'release_packages.php?project_id='.$pid.'&package_id='.$id,
      array_map('intval',$projectUsers->fetchAll(PDO::FETCH_COLUMN)),'release_package',$id);
    } else {
     qltk_create_project_notifications($db,$pid,'review_result','Gói bị GĐB yêu cầu chỉnh sửa: '.$pkg['package_code'],
      'GĐB đã trả lại gói '.$pkg['package_code'].' · '.$pkg['title'].'. Lý do: '.$comments,
      'release_packages.php?project_id='.$pid.'&package_id='.$id,[(int)$pkg['created_by']],'release_package',$id);
    }
   } catch(Throwable $notifyError) { error_log('[QLTK_IN_APP_PACKAGE_DIRECTOR] '.$notifyError->getMessage()); }
   $autoLinkNote='';
   if($decision==='approved'){
    // Mọi gói phát hành ra ngoài Ban QLTK đều phải có link public sau khi GĐB duyệt.
    // Gói phối hợp nội bộ đã bị chặn ở đầu action này và không đi vào nhánh cấp link.
    try{
     $autoLinkResult=rp_create_public_link_for_package($db,$id,$userId);
     $delivery=$autoLinkResult['delivery'];
     $autoLinkNote=($autoLinkResult['created']?' Đã tự động tạo link public.':' Link public đã tồn tại.')
      .' Email link: gửi thành công '.$delivery['sent'].' đầu mối'
      .($delivery['failed']?' · lỗi '.$delivery['failed']:'')
      .(empty($delivery['configured'])?'; SMTP chưa bật, có thể gửi lại sau.':'.');
    }catch(Throwable $linkError){
     $autoLinkNote=' Chưa tạo được link public tự động; gói vẫn đã phát hành. Hãy kiểm tra OneDrive và dùng chức năng Tạo link công khai/Gửi lại link sau khi khắc phục. Lỗi: '.$linkError->getMessage();
     error_log('[QLTK_AUTO_PUBLIC_LINK] package='.$id.' '.$linkError->getMessage());
    }
   }
   $_SESSION['release_package_notice']=$decision==='approved'?'GĐB đã phê duyệt; gói đã chính thức phát hành và khóa snapshot.'.$autoLinkNote:'GĐB yêu cầu Chuyên viên chỉnh sửa gói.';header('Location: release_packages.php?project_id='.$pid.'&package_id='.$id);exit;
  }
  rp_fail(qltk_t('Thao tác không hợp lệ.'));
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e->getMessage();if(($action??'')==='create_package'&&$e instanceof PDOException&&$rpCreateStep!=='')$error='Lỗi SQL tại bước '.$rpCreateStep.': '.$e->getMessage();}
}
if($isAdmin||$isDirector){$projects=$db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();}
else{$q=$db->prepare("SELECT DISTINCT p.id,p.code,p.name FROM projects p JOIN project_user_roles r ON r.project_id=p.id WHERE r.user_id=? AND r.active=1 AND r.role_key IN ('project_lead','specialist') AND p.archived_at IS NULL ORDER BY p.name");$q->execute([$userId]);$projects=$q->fetchAll();}
if(!$projectId&&$projects)$projectId=(int)$projects[0]['id'];
if($projectId&&!rp_can_project($db,$userId,$isAdmin,$isDirector,$projectId)){http_response_code(403);exit(qltk_t('Project không thuộc phạm vi phân công của bạn.'));}
$selectedProject=null;foreach($projects as $p){if((int)$p['id']===$projectId)$selectedProject=$p;}
$disciplines=[];$areas=[];$buildings=[];$stages=[];$consultants=[];$packages=[];$package=null;$items=[];$availableFiles=[];$referenceFiles=[];$availableReferencePackages=[];$packageReferences=[];$recipients=[];$events=[];
if($projectId){
 $q=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE pd.project_id=? AND d.active=1 ORDER BY d.sort_order,d.name');$q->execute([$projectId]);$disciplines=$q->fetchAll();
 $externalDirectoryUnitsQ=$db->prepare("SELECT u.id,u.unit_name,COUNT(m.id) contact_count,GROUP_CONCAT(CONCAT(m.display_name,' · ',m.email) ORDER BY m.display_name SEPARATOR '; ') contact_preview FROM project_directory_units u JOIN project_directory_members m ON m.unit_id=u.id AND m.project_id=u.project_id AND m.user_id IS NULL AND m.active=1 AND TRIM(m.email)<>'' WHERE u.project_id=? AND u.unit_kind='external' AND u.active=1 GROUP BY u.id,u.unit_name,u.sort_order ORDER BY u.sort_order,u.unit_name");
 $externalDirectoryUnitsQ->execute([$projectId]);$externalDirectoryUnits=$externalDirectoryUnitsQ->fetchAll();
 $q=$db->prepare('SELECT id,code,name FROM project_areas WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$areas=$q->fetchAll();
 $q=$db->prepare('SELECT id,code,name,area_id FROM project_buildings WHERE project_id=? ORDER BY sort_order,name');$q->execute([$projectId]);$buildings=$q->fetchAll();
 $q=$db->prepare('SELECT id,stage_code,stage_name FROM project_stages WHERE project_id=? AND active=1 ORDER BY sort_order,stage_code');$q->execute([$projectId]);$stages=$q->fetchAll();$q=$db->prepare('SELECT id,consultant_code,consultant_name FROM project_consultants WHERE project_id=? AND active=1 ORDER BY consultant_name');$q->execute([$projectId]);$consultants=$q->fetchAll();
 $q=$db->prepare("SELECT rp.*,COALESCE((SELECT GROUP_CONCAT(d2.code ORDER BY d2.sort_order,d2.name SEPARATOR ', ') FROM design_release_package_disciplines pd2 JOIN disciplines d2 ON d2.id=pd2.discipline_id WHERE pd2.package_id=rp.id),d.code) issuing_discipline,p.code project_code FROM design_release_packages rp JOIN disciplines d ON d.id=rp.issuing_discipline_id JOIN projects p ON p.id=rp.project_id WHERE rp.project_id=? ORDER BY rp.created_at DESC,rp.id DESC");$q->execute([$projectId]);$packages=$q->fetchAll();
 $priorityQ=$db->prepare("SELECT DISTINCT src.id source_id,src.package_code source_code,src.title source_title,up.id target_id,up.package_code target_code,up.title target_title,d.name discipline_name,pur.task_label
 FROM design_release_update_assessments a
 JOIN design_release_packages src ON src.id=a.package_id AND src.project_id=? AND src.status='released'
 JOIN document_files f ON f.id=a.new_document_file_id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')
 JOIN design_release_packages up ON up.id=a.update_package_id AND up.project_id=src.project_id AND up.status IN ('draft','returned_to_specialist')
 JOIN design_release_package_discipline_progress dp ON dp.package_id=up.id AND dp.discipline_id=a.discipline_id AND dp.status='pending' AND dp.update_decision='needs_update'
 JOIN disciplines d ON d.id=a.discipline_id
 JOIN (SELECT 'Cần cập nhật bản vẽ' task_label) pur
 WHERE a.status='needs_update'
 UNION
 SELECT DISTINCT src.id,src.package_code,src.title,up.id,up.package_code,up.title,d.name,'Chờ xác nhận cập nhật'
 FROM design_release_package_references pr
 JOIN design_release_packages up ON up.id=pr.package_id AND up.project_id=? AND up.status IN ('draft','returned_to_specialist') AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%'
 JOIN design_release_packages src ON src.id=pr.referenced_package_id AND src.status='released'
 JOIN design_release_package_discipline_progress dp ON dp.package_id=up.id AND dp.status='pending' AND (dp.update_decision IS NULL OR dp.update_decision='needs_update')
 JOIN project_user_roles ur ON ur.project_id=src.project_id AND ur.role_key='specialist' AND ur.active=1 AND ur.discipline_id=dp.discipline_id
 JOIN disciplines d ON d.id=dp.discipline_id
 WHERE ur.user_id=?
 UNION
 SELECT DISTINCT src.id,src.package_code,src.title,src.id,src.package_code,src.title,d.name,'Chờ tạo gói cập nhật'
 FROM design_release_update_assessments a
 JOIN design_release_packages src ON src.id=a.package_id AND src.project_id=? AND src.status='released'
 JOIN document_files f ON f.id=a.new_document_file_id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')
 JOIN project_user_roles ur ON ur.project_id=src.project_id AND ur.role_key='specialist' AND ur.active=1 AND ur.discipline_id=a.discipline_id AND ur.user_id=?
 JOIN disciplines d ON d.id=a.discipline_id
 WHERE a.status='needs_update' AND a.update_package_id IS NULL
 AND NOT EXISTS(SELECT 1 FROM design_release_package_references pr JOIN design_release_packages up ON up.id=pr.package_id AND up.status IN ('draft','returned_to_specialist','pending_lead','pending_director','approved_for_release') WHERE pr.referenced_package_id=src.id AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%')
 ORDER BY source_code,discipline_name");
 $priorityQ->execute([$projectId,$projectId,$userId,$projectId,$userId]);$priorityPackages=$priorityQ->fetchAll();

 if($packageId){$q=$db->prepare("SELECT rp.*,COALESCE((SELECT GROUP_CONCAT(d2.code ORDER BY d2.sort_order,d2.name SEPARATOR ', ') FROM design_release_package_disciplines pd2 JOIN disciplines d2 ON d2.id=pd2.discipline_id WHERE pd2.package_id=rp.id),d.code) issuing_discipline,p.code project_code,p.name project_name,pc.consultant_name,CONCAT(COALESCE(a.code,''),' · ',COALESCE(a.name,'')) area_label,CONCAT(COALESCE(b.code,''),' · ',COALESCE(b.name,'')) building_label,CONCAT(COALESCE(s.stage_code,''),' · ',COALESCE(s.stage_name,'')) wbs_stage_label FROM design_release_packages rp JOIN disciplines d ON d.id=rp.issuing_discipline_id JOIN projects p ON p.id=rp.project_id LEFT JOIN project_areas a ON a.id=rp.project_area_id LEFT JOIN project_buildings b ON b.id=rp.project_building_id LEFT JOIN project_stages s ON s.id=rp.project_stage_id LEFT JOIN project_consultants pc ON pc.id=rp.project_consultant_id WHERE rp.id=? AND rp.project_id=?");$q->execute([$packageId,$projectId]);$package=$q->fetch();
  if($package){
   $pendingPermissionQ=$db->prepare("SELECT COUNT(*) FROM design_release_package_item_files WHERE package_item_id IN (SELECT id FROM design_release_package_items WHERE package_id=?) AND onedrive_permission_id<>''");
   $pendingPermissionQ->execute([$packageId]);$package['public_pending_permission_count']=(int)$pendingPermissionQ->fetchColumn();
   $cancelHistoryQ=$db->prepare("SELECT c.*,u.name requester_name,ru.name reviewer_name FROM design_release_package_cancellations c LEFT JOIN users u ON u.id=c.requested_by LEFT JOIN users ru ON ru.id=c.reviewed_by WHERE c.package_id=? ORDER BY c.id DESC LIMIT 1");
   $cancelHistoryQ->execute([$packageId]);$latestCancellation=$cancelHistoryQ->fetch()?:null;
   $package['pending_cancellation']=$latestCancellation&&$latestCancellation['status']==='pending'?$latestCancellation:null;
  }
 }
 if($package){
  $q=$db->prepare('SELECT i.*,f.review_status,f.is_current,d.discipline_id item_discipline_id FROM design_release_package_items i JOIN document_files f ON f.id=i.document_file_id JOIN documents d ON d.id=i.document_id WHERE i.package_id=? ORDER BY i.id');$q->execute([$packageId]);$items=$q->fetchAll();
  $progressQ=$db->prepare("SELECT p.discipline_id,p.status,p.update_decision,p.completed_by,p.completed_at,p.expected_days,p.decision_notes,p.decision_by,p.decision_at,DATE_ADD(p.decision_at,INTERVAL p.expected_days DAY) expected_due_at,d.name discipline_name,u.name completed_by_name FROM design_release_package_discipline_progress p JOIN disciplines d ON d.id=p.discipline_id LEFT JOIN users u ON u.id=p.completed_by WHERE p.package_id=? ORDER BY d.sort_order,d.name");$progressQ->execute([$packageId]);$disciplineProgress=$progressQ->fetchAll();
  $updateSourceForAvailable=rp_update_source_package_id($db,$packageId);$packageDisciplineIds=rp_package_discipline_ids($db,$packageId,(int)$package['issuing_discipline_id']);$visibleDisciplineIds=[];foreach($disciplineProgress as $dp){$canWork=$dp['status']!=='completed'&&(!$updateSourceForAvailable||($dp['update_decision']??'')==='needs_update');if($canWork&&rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$dp['discipline_id']))$visibleDisciplineIds[]=(int)$dp['discipline_id'];}
    if($visibleDisciplineIds){$in=implode(',',array_fill(0,count($visibleDisciplineIds),'?'));$packageStageId=(int)($package['project_stage_id']??0);$q=$db->prepare("SELECT f.id,f.revision,f.file_name,d.doc_code,d.title,d.stage,d.discipline,d.discipline_id,COALESCE(pc.consultant_name,'Chưa xác định') consultant_name FROM document_files f JOIN documents d ON d.id=f.document_id LEFT JOIN project_consultants pc ON pc.id=d.project_consultant_id LEFT JOIN project_stages ps ON ps.id=? AND ps.project_id=d.project_id WHERE d.project_id=? AND d.discipline_id IN ($in) AND (?=0 OR LOWER(TRIM(d.stage)) IN (LOWER(TRIM(ps.stage_code)),LOWER(TRIM(ps.stage_name)))) AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') AND (?=0 OR EXISTS(SELECT 1 FROM design_release_package_items oi WHERE oi.package_id=? AND oi.document_id=d.id)) AND NOT EXISTS(SELECT 1 FROM design_release_package_items i WHERE i.package_id=? AND i.document_file_id=f.id) ORDER BY d.discipline,d.doc_code");$q->execute(array_merge([$packageStageId,$projectId],$visibleDisciplineIds,[$packageStageId,(int)$updateSourceForAvailable,(int)$updateSourceForAvailable,$packageId]));$availableFiles=$q->fetchAll();}
   $packageStageId=(int)($package['project_stage_id']??0);$q=$db->prepare("SELECT f.id,f.revision,d.doc_code,d.title,d.discipline FROM document_files f JOIN documents d ON d.id=f.document_id LEFT JOIN project_stages ps ON ps.id=? AND ps.project_id=d.project_id WHERE d.project_id=? AND (?=0 OR LOWER(TRIM(d.stage)) IN (LOWER(TRIM(ps.stage_code)),LOWER(TRIM(ps.stage_name)))) AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') ORDER BY d.discipline,d.doc_code");$q->execute([$packageStageId,$projectId,$packageStageId]);$referenceFiles=$q->fetchAll();
  $q=$db->prepare("SELECT rp.id,rp.package_code,rp.title,rp.purpose,rp.package_version,rp.design_stage,rp.scope_description,rp.released_at,d.name issuing_discipline,COALESCE(pc.consultant_name,'') consultant_name,CONCAT(COALESCE(a.code,''),' · ',COALESCE(a.name,'')) area_label,CONCAT(COALESCE(b.code,''),' · ',COALESCE(b.name,'')) building_label,CONCAT(COALESCE(ws.stage_code,''),' · ',COALESCE(ws.stage_name,'')) wbs_stage_label FROM design_release_packages rp JOIN disciplines d ON d.id=rp.issuing_discipline_id LEFT JOIN project_consultants pc ON pc.id=rp.project_consultant_id LEFT JOIN project_areas a ON a.id=rp.project_area_id LEFT JOIN project_buildings b ON b.id=rp.project_building_id LEFT JOIN project_stages ws ON ws.id=rp.project_stage_id WHERE rp.project_id=? AND rp.id<>? AND rp.status='released' AND NOT EXISTS(SELECT 1 FROM design_release_package_references pr WHERE pr.package_id=? AND pr.referenced_package_id=rp.id) ORDER BY rp.released_at DESC,rp.id DESC");
  $q->execute([$projectId,$packageId,$packageId]);$availableReferencePackages=$q->fetchAll();
  $q=$db->prepare("SELECT r.*,d.name discipline_name,COALESCE(NULLIF(r.snapshot_unit_name,''),r.organization_name) directory_unit_name FROM design_release_recipients r LEFT JOIN disciplines d ON d.id=r.discipline_id WHERE r.package_id=? ORDER BY r.id");$q->execute([$packageId]);$recipients=$q->fetchAll();
  $q=$db->prepare('SELECT r.*,rp.status source_status FROM design_release_package_references r JOIN design_release_packages rp ON rp.id=r.referenced_package_id WHERE r.package_id=? ORDER BY r.id');$q->execute([$packageId]);$packageReferences=$q->fetchAll();
  $q=$db->prepare('SELECT e.*,u.name actor_name FROM design_release_package_events e LEFT JOIN users u ON u.id=e.actor_id WHERE e.package_id=? ORDER BY e.created_at DESC,e.id DESC');$q->execute([$packageId]);$events=$q->fetchAll();
 }
}
$hasPendingCancellation=$package&&!empty($package['pending_cancellation']);
$editable=$package&&in_array($package['status'],['draft','returned_to_specialist'],true)&&!$hasPendingCancellation;
$canCreate=$selectedProject&&rp_can_lead($db,$userId,$isAdmin,$projectId);
$packageDisciplineIds=$package?rp_package_discipline_ids($db,$packageId,(int)$package['issuing_discipline_id']):[];
 $canAdd=$package&&!$hasPendingCancellation&&in_array($package['status'],['draft','returned_to_specialist'],true)&&rp_can_package_specialist($db,$userId,$isAdmin,$projectId,$packageDisciplineIds);
$canLead=$package&&!$hasPendingCancellation&&$package['status']==='pending_lead'&&rp_can_lead($db,$userId,$isAdmin,$projectId);
$canDirector=$package&&!$hasPendingCancellation&&$package['status']==='pending_director'&&($isDirector||$isAdmin);
$updateDraftState=null;
if($package&&$package['status']==='released'){
 $uq=$db->prepare("SELECT 'needs_update' status,rp.id update_package_id,rp.status update_package_status,rp.package_code update_package_code FROM design_release_package_references pr JOIN design_release_packages rp ON rp.id=pr.package_id WHERE pr.referenced_package_id=? AND pr.relationship_note LIKE 'Gói nguồn được cập nhật%' AND rp.status IN ('draft','returned_to_specialist','pending_lead','pending_director','approved_for_release') ORDER BY rp.id DESC LIMIT 1");
 $uq->execute([$packageId]);$updateDraftState=$uq->fetch()?:null;
 if(!$updateDraftState){$uq=$db->prepare("SELECT a.status,NULL update_package_id,NULL update_package_status,NULL update_package_code FROM design_release_update_assessments a JOIN document_files f ON f.id=a.new_document_file_id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') WHERE a.package_id=? AND a.status='needs_update' AND a.update_package_id IS NULL ORDER BY a.id DESC LIMIT 1");$uq->execute([$packageId]);$updateDraftState=$uq->fetch()?:null;}
}
$proposalAutoCreate=$package&&$package['status']==='released'&&($package['update_proposal_status']??'')==='approved'&&(rp_can_lead($db,$userId,$isAdmin,$projectId)||$isDirector);
$canViewUpdateDraft=$package&&$package['status']==='released'&&$updateDraftState;
$canCreateUpdateDraft=$canViewUpdateDraft&&(rp_can_lead($db,$userId,$isAdmin,$projectId)||$proposalAutoCreate);
$autoCreateUpdate=($proposalAutoCreate&&!empty($_GET['auto_create_update'])&&!empty($updateDraftState)&&empty($updateDraftState['update_package_id']));

?><!doctype html><html lang="<?=rph(qltk_language()==="zh"?"zh-CN":qltk_language())?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=rph(qltk_t("Gói phát hành"))?> · QLTK</title>
<style>
.section-title{font-size:14px;font-weight:bold;margin:4px 0 12px;color:#244d78}.card hr{border:0;border-top:1px solid var(--line);margin:14px 0}#internalFields,#externalFields{padding:10px 12px;border:1px solid var(--line);border-radius:10px;background:#fbfcfe;margin:10px 0}#externalFields[hidden]{display:none}.field textarea{min-height:64px}
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}main{max-width:1320px;margin:22px auto;padding:0 16px}h1{margin:0 0 8px}h2{font-size:18px;margin:0 0 12px}.muted{color:var(--muted)}.layout{display:grid;grid-template-columns:310px minmax(0,1fr);gap:16px;align-items:start}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:16px;margin-bottom:14px}.field{margin:10px 0}label{display:block;font-weight:bold;font-size:12px;margin-bottom:6px;color:#40546d}input,select,textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:8px;background:#fff;color:var(--ink);font:14px Arial}textarea{min-height:72px;resize:vertical}.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.recipient-checks{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;padding:9px;border:1px solid var(--line);border-radius:8px;background:#fbfcfe}.recipient-option{display:flex;align-items:center;gap:7px;margin:0;padding:7px;border-radius:6px;background:#fff;font-weight:normal}.recipient-option input{width:auto;margin:0;flex:0 0 auto}.btn,button{display:inline-block;border:0;border-radius:8px;padding:10px 13px;background:var(--blue);color:#fff;text-decoration:none;font-weight:bold;cursor:pointer;font-size:13px}.btn.secondary{background:#edf3fa;color:var(--blue)}.btn.danger{background:#8b3434}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.notice,.error{padding:11px;border-radius:8px;margin:12px 0}.notice{background:#eef6ff;border:1px solid #d2e4fa}.error{background:#fff0f0;color:#8e2525}.package-link{display:block;padding:11px;border:1px solid var(--line);border-radius:9px;text-decoration:none;color:var(--ink);margin:7px 0;background:#fff}.package-link.active{border-color:#7ba8df;background:#f1f6fd}.tag{display:inline-block;border-radius:20px;padding:4px 8px;background:#edf3fa;color:#31577f;font-size:11px;font-weight:bold}.item{padding:12px;border:1px solid var(--line);border-radius:9px;margin:9px 0}.file-pick-list{max-height:360px;overflow:auto;border:1px solid var(--line);border-radius:9px;padding:7px;background:#fbfcfe}.file-pick{display:flex;align-items:flex-start;gap:9px;padding:9px;margin:0;border-bottom:1px solid #e8edf3;background:#fff;font-weight:normal}.file-pick:last-child{border-bottom:0}.file-pick input{width:18px;min-width:18px;margin:2px 0 0}.file-pick span{display:flex;flex-direction:column;gap:4px}.file-pick small{font-size:11px;color:var(--muted)}.small{font-size:12px}.table{width:100%;border-collapse:collapse}.table td,.table th{text-align:left;padding:8px;border-bottom:1px solid var(--line);vertical-align:top}.table th{font-size:12px;color:var(--muted)}@media(max-width:850px){.layout{grid-template-columns:1fr}}@media(max-width:560px){.grid2{grid-template-columns:1fr}main{padding:0 10px}.card{padding:13px}}
</style>
<?php qltk_render_app_nav($db,'releases',(string)($cfg['app_name']??'QLTK')); ?>
<?php qltk_render_release_tabs('releases'); ?>
<main><h1><?=rph(qltk_t("Gói phát hành hồ sơ"))?></h1><p class="muted"><?=rph(qltk_t("Tách riêng gói phối hợp nội bộ và gói phát hành ra ngoài; thông tin chung được khai báo một lần."))?></p>
<?php if($notice):?><div class="notice"><?=rph($notice)?></div><?php endif?><?php if($error):?><div class="error"><?=rph(qltk_t($error))?></div><?php endif?>
<?php if(!$projects):?><section class="card"><?=rph(qltk_t("Tài khoản chưa được phân công vào Project nào."))?></section><?php else:?>
<form class="card" method="get"><div class="row"><div style="flex:1;min-width:220px"><label><?=rph(qltk_t("Project"))?></label><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=rph($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=rph($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><button type="submit" class="btn secondary"><?=rph(qltk_t("Mở Project"))?></button></div></form>
<?php if($selectedProject):?><div class="layout"><aside class="card"><?php if($priorityPackages):?><div class="item" style="border-color:#d8a64b;background:#fffaf0"><h2 style="margin:0 0 9px">⚠ <?=rph(qltk_t("Gói cần cập nhật"))?></h2><?php foreach($priorityPackages as $pp):?><a class="package-link" style="border-color:#e7c77f;background:#fff" href="release_packages.php?project_id=<?=$projectId?>&package_id=<?=(int)$pp['target_id']?>"><b><?=rph($pp['source_code'])?></b> · <?=rph($pp['discipline_name'])?><br><?=rph($pp['source_title'])?><br><span class="tag"><?=rph($pp['task_label'])?></span><?php if((int)$pp['target_id']!==(int)$pp['source_id']):?><br><span class="small muted"><?=qltk_t('Gói xử lý')?>: <?=rph($pp['target_code'])?></span><?php endif?></a><?php endforeach?></div><?php endif?><h2><?=rph(qltk_t("Danh sách gói"))?></h2><?php foreach($packages as $p):?><a class="package-link <?=$packageId===(int)$p['id']?'active':''?>" href="release_packages.php?project_id=<?=$projectId?>&package_id=<?=$p['id']?>"><b><?=rph($p['package_code'])?></b> <span class="small muted"><?=rph($p['package_version']??'v1')?></span><br><?=rph($p['title'])?><br><span class="tag"><?=rph($statusLabels[$p['status']]??$p['status'])?></span><span class="small muted"> · <?=rph($p['issuing_discipline'])?></span></a><?php endforeach?><?php if(!$packages):?><p class="muted"><?=rph(qltk_t("Project chưa có gói phát hành."))?></p><?php endif?></aside>
<section>
<?php if($canCreate):?><section class="card"><h2><?=rph(qltk_t("Tạo gói phát hành mới"))?></h2><form method="post"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="create_package"><input type="hidden" name="project_id" value="<?=$projectId?>">
<div class="section-title"><?=rph(qltk_t("Thông tin chung của gói"))?></div>
<div class="grid2">
<div class="field"><label><?=rph(qltk_t("Tên gói phát hành"))?></label><input name="title" required placeholder="Ví dụ: Kiến trúc Concept – Khu A" value="<?=rph($formValues['title']??'')?>"></div>
<div class="field"><label><?=rph(qltk_t("Bộ môn tham gia gói"))?></label><div id="packageDisciplines"><div class="discipline-row"><select name="package_discipline_ids[]" required><option value="">-- <?=rph(qltk_t("Chọn bộ môn"))?> --</option><?php foreach($disciplines as $d):?><option value="<?=$d['id']?>"><?=rph($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></div></div><button type="button" class="btn secondary" id="addPackageDiscipline">+ <?=rph(qltk_t("Thêm bộ môn"))?></button><div class="small muted"><?=rph(qltk_t("Gói có thể gồm nhiều bộ môn. Mỗi Chuyên viên chỉ được bổ sung hồ sơ thuộc bộ môn mình phụ trách."))?></div></div>
<div class="field"><label><?=rph(qltk_t("Khu vực"))?></label><select name="project_area_id"><option value=""><?=rph(qltk_t("Toàn Project"))?></option><?php foreach($areas as $a):?><option value="<?=$a['id']?>"><?=rph($a['code'].' · '.$a['name'])?></option><?php endforeach?></select></div>
<div class="field"><label><?=rph(qltk_t("Công trình"))?></label><select name="project_building_id"><option value=""><?=rph(qltk_t("Tất cả công trình"))?></option><?php foreach($buildings as $b):?><option value="<?=$b['id']?>"><?=rph($b['code'].' · '.$b['name'])?></option><?php endforeach?></select></div>
 <div class="field"><label><?=rph(qltk_t("Phiên bản gói phát hành"))?></label><input name="package_version" required maxlength="40" value="<?=rph($formValues['package_version']??'v1')?>" placeholder="v1 / v2 / Rev.01"></div>
<div class="field"><label><?=rph(qltk_t("Giai đoạn / mốc WBS áp dụng"))?></label><select name="project_stage_id" id="packageWbsStage"><option value=""><?=rph(qltk_t("Toàn bộ giai đoạn trong Project"))?></option><?php foreach($stages as $st):?><option value="<?=$st['id']?>"><?=rph($st['stage_code'].' · '.$st['stage_name'])?></option><?php endforeach?></select><div class="small muted"><?=rph(qltk_t("Mốc này giới hạn giai đoạn hồ sơ được phép bổ sung vào gói; để trống nếu gói bao gồm mọi giai đoạn."))?></div></div>
</div>
<hr>
<div class="field"><label><?=rph(qltk_t("Mục đích phát hành"))?></label><select name="purpose_group" id="purposeGroup"><option value="internal"><?=rph(qltk_t("1. Phối hợp giữa các bộ môn"))?></option><option value="external"><?=rph(qltk_t("2. Phát hành ra ngoài Ban QLTK"))?></option></select></div>
<div id="internalFields">
<div class="field"><label><?=rph(qltk_t("Bộ môn nhận phối hợp (chọn được nhiều)"))?></label><div class="recipient-checks"><?php foreach($disciplines as $d):?><label class="recipient-option"><input type="checkbox" name="recipient_discipline_ids[]" value="<?=$d['id']?>" <?=((string)$d['code']==='AR'?'disabled':'')?>><span><?=rph($d['code'].' · '.$d['name'])?></span></label><?php endforeach?></div><div class="small muted"><?=rph(qltk_t("Các bộ môn nhận sẽ thấy gói trên dashboard để rà soát và cập nhật thiết kế."))?></div></div>
<div class="grid2"><div class="field"><label><?=rph(qltk_t("Tình trạng triển khai"))?></label><select name="implementation_status"><option value="not_issued"><?=qltk_t('Chưa phát hành')?></option><option value="tendering"><?=qltk_t('Đang mời thầu')?></option><option value="tendered"><?=qltk_t('Đã đấu thầu')?></option><option value="contracted"><?=qltk_t('Đã ký hợp đồng')?></option><option value="under_construction"><?=qltk_t('Đang thi công')?></option><option value="completed"><?=qltk_t('Đã hoàn thành')?></option></select></div>
<div class="field"><label><?=rph(qltk_t("Nội dung thay đổi / ảnh hưởng cần phối hợp"))?></label><textarea name="scope_description" placeholder="Nêu thay đổi của bộ môn phát hành và các bộ môn cần rà soát, điều chỉnh..."><?=rph($formValues['scope_description']??'')?></textarea></div></div>
</div>
<div id="externalFields" hidden>
<div class="grid2"><div class="field"><label><?=rph(qltk_t("Mục đích cụ thể"))?></label><select name="external_purpose" id="externalPurpose"><option value="legal"><?=qltk_t('Pháp lý / thẩm định / phê duyệt')?></option><option value="quantity_survey"><?=qltk_t('QS / tính khối lượng')?></option><option value="tender"><?=qltk_t('Đấu thầu')?></option><option value="construction"><?=qltk_t('Thi công')?></option></select></div>
<div class="field"><label><?=rph(qltk_t("Ban / đơn vị nhận (chọn từ Project Directory)"))?></label><div class="recipient-checks"><?php foreach($externalDirectoryUnits as $unit):?><label class="recipient-option"><input type="checkbox" name="recipient_unit_ids[]" value="<?=$unit['id']?>"><span><b><?=rph($unit['unit_name'])?></b><small><?=rph($unit['contact_count'])?> <?=qltk_t('đầu mối')?> · <?=rph($unit['contact_preview'])?></small></span></label><?php endforeach?></div><?php if(!$externalDirectoryUnits):?><div class="small muted"><?=qltk_t('Project Directory chưa có Ban/Phòng bên ngoài đang hoạt động kèm email. Hãy cập nhật danh bạ trước khi lập gói.')?></div><?php else:?><div class="small muted"><?=qltk_t('Chọn một hoặc nhiều Ban/Phòng. Tất cả đầu mối đang hoạt động có email hợp lệ trong từng Ban/Phòng sẽ được lưu cùng ID danh bạ và thông tin snapshot.')?></div><?php endif?></div></div>
<div class="field"><label><?=rph(qltk_t("Ghi chú phát hành / yêu cầu sử dụng"))?></label><textarea name="purpose_detail" placeholder="Nêu phạm vi sử dụng, yêu cầu pháp lý, mốc đấu thầu hoặc thi công..."><?=rph($formValues['purpose_detail']??'')?></textarea></div>
</div>
<div class="field"><label><?=rph(qltk_t("Nội dung phát hành / thay đổi / ghi chú"))?></label><textarea name="scope_description" placeholder="Nêu phạm vi sử dụng, nội dung thay đổi, ảnh hưởng phối hợp và các lưu ý cho đơn vị nhận..."><?=rph($formValues['scope_description']??'')?></textarea></div>
<button type="submit"><?=rph(qltk_t("Tạo gói phát hành"))?></button></form></section><?php endif?>
<?php if($package):?><section class="card"><div class="row" style="justify-content:space-between"><div><span class="tag"><?=rph($statusLabels[$package['status']]??$package['status'])?></span><h2 style="margin-top:9px"><?=rph($package['package_code'].' · '.$package['title'])?></h2></div><span class="small muted"><?=rph($package['issuing_discipline'])?> · <?=rph($purposeLabels[$package['purpose']]??$package['purpose'])?></span></div>
<?php if(!empty($package['pending_cancellation'])):$pc=$package['pending_cancellation'];$cancelNeedsDirector=in_array($package['status'],['pending_director','approved_for_release'],true);$canDecideCancel=$cancelNeedsDirector?$isDirector:rp_can_lead($db,$userId,false,$projectId); ?>
<div class="item" style="border-color:#e7c98d;background:#fffaf0"><b><?=qltk_t('Đang chờ')?> <?=($cancelNeedsDirector?qltk_t('GĐB'):qltk_t('Chủ nhiệm'))?> <?=qltk_t('duyệt đề xuất hủy')?></b><p class="small"><?=qltk_t('Người đề xuất:')?> <?=rph($pc['requester_name']??'')?> · <?=rph($pc['created_at'])?></p><p><b><?=qltk_t('Lý do:')?></b><br><?=nl2br(rph($pc['reason']))?></p>
<?php if($canDecideCancel):?><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Xác nhận quyết định đối với đề xuất hủy gói này?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="decide_cancel"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="cancellation_id" value="<?=$pc['id']?>"><div class="field"><label><?=qltk_t('Ý kiến của cấp duyệt (bắt buộc nếu từ chối)')?></label><textarea name="cancel_review_comment" placeholder="Nêu căn cứ quyết định..."></textarea></div><div class="row"><button name="decision" value="approved" class="btn danger"><?=qltk_t('Duyệt hủy gói')?></button><button name="decision" value="rejected" class="btn secondary"><?=qltk_t('Từ chối đề xuất')?></button></div></form><?php endif?></div>
<?php elseif($package['status']==='cancelled'):?><div class="item" style="border-color:#e3b5b5;background:#fff5f5"><b><?=qltk_t('Gói đã hủy · nội dung được khóa')?></b><?php if($latestCancellation):?><p><b><?=qltk_t('Lý do đề xuất:')?></b><br><?=nl2br(rph($latestCancellation['reason']))?></p><p class="small muted"><?=qltk_t('Người đề xuất:')?> <?=rph($latestCancellation['requester_name']??'')?> · <?=qltk_t('· Người duyệt:')?> <?=rph($latestCancellation['reviewer_name']??'')?> · <?=rph($latestCancellation['reviewed_at']??'')?></p><?php if($latestCancellation['review_comment']):?><p><b><?=qltk_t('Ý kiến duyệt:')?></b><br><?=nl2br(rph($latestCancellation['review_comment']))?></p><?php endif?><?php endif?></div>
<?php elseif(in_array($package['status'],['draft','returned_to_specialist','pending_lead','pending_director','approved_for_release'],true)&&(rp_can_package_specialist($db,$userId,false,$projectId,$packageDisciplineIds)||rp_can_lead($db,$userId,false,$projectId))):?>
<div class="item"><h3><?=qltk_t('Đề xuất hủy gói')?></h3><p class="small muted"><?=qltk_t('Chỉ đề xuất khi gói không còn cần thiết.')?> <?=in_array($package['status'],['pending_director','approved_for_release'],true)?'Đề xuất sẽ do GĐB quyết định.':'Đề xuất sẽ do Chủ nhiệm dự án quyết định.'?> <?=qltk_t('Gói sẽ tạm khóa thao tác khác trong khi chờ duyệt.')?></p><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Gửi đề xuất hủy gói để cấp có thẩm quyền xem xét?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="request_cancel"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label><?=qltk_t('Lý do đề xuất hủy (bắt buộc)')?></label><textarea name="cancel_reason" required maxlength="5000" placeholder="Nêu lý do không tiếp tục gói phát hành này..."></textarea></div><button class="btn danger" type="submit"><?=qltk_t('Gửi đề xuất hủy')?></button></form></div>
<?php endif?>
<?php if($package['status']==='released'&&($isAdmin||$isDirector||rp_can_lead($db,$userId,$isAdmin,$projectId))):?><div class="item"><h3><?=qltk_t('Link chia sẻ công khai')?></h3><p class="small muted"><?=qltk_t('Ai có link đều có thể xem danh mục và mở/tải tệp, không cần tài khoản QLTK. Chuyển tiếp link đồng nghĩa chuyển tiếp quyền truy cập.')?></p>
<?php if(!empty($package['public_token_hash'])):?><?php $savedToken=rp_public_decrypt($package['public_token_ciphertext']??null);if($savedToken!==''):$scheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';$host=(string)($_SERVER['HTTP_HOST']??'');$basePath=rtrim(str_replace('\\\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/'))),'/');$savedPublicUrl=$scheme.'://'.$host.$basePath.'/public_release.php?t='.$savedToken;?><div class="notice"><b><?=qltk_t('Link công khai đang hoạt động:')?></b><input readonly value="<?=rph($savedPublicUrl)?>" onclick="this.select()"><button type="button" class="btn secondary" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.previousElementSibling.value).then(()=>alert(<?=json_encode(qltk_t('Đã sao chép link'))?>))"><?=qltk_t('Sao chép link')?></button></div><?php else:?><span class="tag"><?=qltk_t('Link đang hoạt động · chưa lưu được mã hiển thị')?></span><p class="small muted"><?=qltk_t('Link đã cấp trước bản sửa này. Khôi phục mã QLTK mới, giữ nguyên quyền chia sẻ OneDrive hiện có.')?></p><form method="post" style="margin-top:8px" onsubmit="return confirm(<?=json_encode(qltk_t('Tạo lại mã link QLTK? Các quyền chia sẻ OneDrive hiện có sẽ được giữ nguyên.'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="restore_public_link"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><button class="btn" type="submit"><?=qltk_t('Khôi phục link hiển thị')?></button></form><?php endif?><form method="post" style="margin-top:8px" onsubmit="if(!confirm(<?=json_encode(qltk_t('Thu hồi link hiện tại? Người đã nhận link sẽ không mở được nữa.'))?>))return false;var b=this.querySelector('button[type=submit]');if(b){b.disabled=true;b.textContent=<?=json_encode(qltk_t('Đang thu hồi…'))?>;}return true;"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="revoke_public_link"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><button class="btn danger" type="submit"><?=qltk_t('Thu hồi link')?></button></form><form method="post" style="margin-top:8px" onsubmit="return confirm(<?=json_encode(qltk_t('Gửi lại email có link public tới toàn bộ đầu mối đang hoạt động của Ban/đơn vị nhận?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="resend_public_link_email"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><button class="btn secondary" type="submit"><?=qltk_t('Gửi lại link qua email')?></button></form>
<?php elseif((int)($package['public_pending_permission_count']??0)>0):?><span class="tag"><?=qltk_t('Link QLTK đã thu hồi')?></span><p class="small muted"><?=qltk_t('Còn')?> <?=rph($package['public_pending_permission_count'])?> <?=qltk_t('quyền chia sẻ OneDrive chưa thu hồi được. Hãy hoàn tất thao tác này trước khi tạo link mới.')?></p><form method="post" style="margin-top:8px" onsubmit="if(!confirm(<?=json_encode(qltk_t('Thử thu hồi các quyền chia sẻ OneDrive còn lại?'))?>))return false;var b=this.querySelector('button[type=submit]');if(b){b.disabled=true;b.textContent='Đang thu hồi…';}return true;"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="revoke_public_link"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><button class="btn danger" type="submit"><?=qltk_t('Hoàn tất thu hồi OneDrive')?></button></form><?php else:?><span class="tag"><?=qltk_t('Chưa cấp link')?></span><form method="post" style="margin-top:8px" onsubmit="return confirm(<?=json_encode(qltk_t('Tạo link công khai: bất kỳ ai có link đều xem và tải được tài liệu?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="create_public_link"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><button class="btn" type="submit"><?=qltk_t('Tạo link công khai')?></button></form><?php endif?></div><?php endif?>\n<p class="small muted"><?=qltk_t('Giai đoạn từ WBS:')?> <?=rph($package['design_stage']?:qltk_t('Toàn bộ giai đoạn'))?> · <?=qltk_t('· Phiên bản gói:')?> <?=rph($package['package_version']??'v1')?></p><?php if($package['purpose']==='coordination_internal'):?><p class="small muted"><?=qltk_t('Tình trạng triển khai:')?> <?=rph(qltk_t($package['implementation_status']))?></p><?php endif?><p class="small muted">WBS: <?=rph($package['area_label']?:'Toàn Project')?> · <?=rph($package['building_label']?:'Không giới hạn công trình')?> · <?=rph($package['wbs_stage_label']?:'Không giới hạn giai đoạn')?></p><p><b><?=qltk_t('Nội dung phát hành / thay đổi / ghi chú:')?></b><br><?=nl2br(rph($package['scope_description']?:'Chưa khai báo'))?></p><?php if($recipients):?><p><b><?=qltk_t('Đơn vị/bộ môn nhận:')?></b></p><ul><?php foreach($recipients as $ri):?><li><?=rph($ri['discipline_name']?:($ri['directory_unit_name']?:$ri['organization_name']))?><?php if(!empty($ri['snapshot_contact_name'])):?> · <?=rph($ri['snapshot_contact_name'])?> &lt;<?=rph($ri['snapshot_email'])?>&gt; <span class="small muted">(<?=qltk_t('email phát hành:')?> <?=rph($ri['email_status']??'not_sent')?> · email link: <?=rph($ri['public_link_email_status']??'not_sent')?>)</span><?php endif?><?=!empty($ri['recipient_note'])?' · '.rph($ri['recipient_note']):''?></li><?php endforeach?></ul><?php endif?>
<?php if($packageReferences):?><h3><?=qltk_t('Gói phát hành được sử dụng làm tham chiếu')?> (<?=count($packageReferences)?>)</h3><?php foreach($packageReferences as $pr):?><div class="item"><b><?=rph($pr['snapshot_package_code'].' · '.$pr['snapshot_title'])?></b> <span class="tag"><?=rph($pr['snapshot_discipline'])?></span> <span class="tag"><?=rph($pr['snapshot_package_version']??'v1')?></span><div class="small muted"><?=rph($pr['snapshot_design_stage']?:'Chưa khai báo')?> · TVTK: <?=rph($pr['snapshot_consultant']??'Chưa khai báo')?> · <?=qltk_t('Phát hành:')?> <?=rph($pr['snapshot_released_at']?:'')?></div><div class="small"><?=qltk_t('Mục đích:')?> <?=rph(qltk_t($pr['snapshot_purpose']))?> · <?=qltk_t('· Phạm vi:')?> <?=rph($pr['snapshot_scope']?:qltk_t('Chưa khai báo'))?></div><?php if($pr['relationship_note']):?><div class="small"><?=qltk_t('Quan hệ:')?> <?=rph($pr['relationship_note'])?></div><?php endif?><?php if($editable&&(rp_can_package_specialist($db,$userId,$isAdmin,$projectId,$packageDisciplineIds)||rp_can_lead($db,$userId,$isAdmin,$projectId))):?><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Bỏ gói tham chiếu này?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="remove_package_reference"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="reference_id" value="<?=$pr['id']?>"><button class="btn danger" type="submit"><?=qltk_t('Bỏ tham chiếu')?></button></form><?php endif?><details><summary class="small"><?=qltk_t('Danh mục hồ sơ snapshot (')?><?=count(json_decode((string)$pr['snapshot_items_json'],true)?:[])?>)</summary><?php foreach((json_decode((string)$pr['snapshot_items_json'],true)?:[]) as $si):?><div class="small">↳ <?=rph(($si['snapshot_discipline']??'').' · '.($si['snapshot_doc_code']??'').' · '.($si['snapshot_title']??'').' · '.($si['snapshot_revision']??''))?></div><?php endforeach?></details></div><?php endforeach?><?php endif?>
<h3><?=qltk_t('Hồ sơ trong gói')?> (<?=count($items)?>)</h3>
<?php
$updateSourceForItems=rp_update_source_package_id($db,$packageId);
$updateableItems=[];$updateableGroups=[];
if($package['status']==='released'||($updateSourceForItems&&$editable)){
 $upQ=$db->prepare("SELECT DISTINCT d.id,d.doc_code,d.title,d.discipline_id,d.project_area_id,d.project_building_id,d.project_stage_id,d.project_consultant_id,d.project_contract_package_id,d.project_contractor_id,di.name discipline_name,f.revision
 FROM design_release_package_items i JOIN documents d ON d.id=i.document_id
 JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')
 LEFT JOIN disciplines di ON di.id=d.discipline_id
 WHERE i.package_id=? AND f.id=(SELECT MAX(f2.id) FROM document_files f2 WHERE f2.document_id=d.id AND f2.is_current=1 AND f2.review_status IN ('approved','legacy_approved'))
 ORDER BY di.name,d.doc_code");
 $upQ->execute([$updateSourceForItems?(int)$updateSourceForItems:$packageId]);
 foreach($upQ->fetchAll() as $uitem){
  if(!rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$uitem['discipline_id']))continue;
  if($updateSourceForItems){
   $decisionForListQ=$db->prepare("SELECT update_decision,status FROM design_release_package_discipline_progress WHERE package_id=? AND discipline_id=?");
   $decisionForListQ->execute([$packageId,(int)$uitem['discipline_id']]);$listDecision=$decisionForListQ->fetch();
   if(!$editable||!$listDecision||$listDecision['status']==='completed'||$listDecision['update_decision']!=='needs_update')continue;
  }
  $updateableItems[]=$uitem;
  $scopeKey=implode('|',[(int)$uitem['project_area_id'],(int)$uitem['project_building_id'],(int)$uitem['project_stage_id'],(int)$uitem['discipline_id'],(int)$uitem['project_consultant_id'],(int)$uitem['project_contract_package_id'],(int)$uitem['project_contractor_id']]);
  if(!isset($updateableGroups[$scopeKey]))$updateableGroups[$scopeKey]=['discipline_name'=>$uitem['discipline_name'],'items'=>[]];
  $updateableGroups[$scopeKey]['items'][]=$uitem;
 }
}
if($updateableGroups):?>
<div class="item" style="border-color:#c5d7ed;background:#f7faff">
<b><?=qltk_t('Cập nhật nhiều bản vẽ trong cùng một đợt')?></b>
<p class="small muted"><?=qltk_t('Chọn một hoặc nhiều bản vẽ thuộc cùng phạm vi/bộ môn. Mỗi bản vẽ có thể đang ở v1, v2 hoặc phiên bản cao hơn; QLTK sẽ tạo phiên bản tiếp theo từ CURRENT. Số lượng bản vẽ không bị giới hạn bởi số bản vẽ bộ môn khác đã cập nhật.')?></p>
<?php foreach($updateableGroups as $group):?>
<form method="get" action="upload_compose.php" style="padding:9px 0;border-top:1px solid var(--line)">
<input type="hidden" name="project_id" value="<?=$projectId?>">
<b><?=rph($group['discipline_name'])?> · <?=count($group['items'])?> <?=qltk_t('bản vẽ trong cùng phạm vi')?></b>
<div class="file-pick-list">
<?php foreach($group['items'] as $uitem):?><label class="file-pick"><input type="checkbox" name="update_document_ids[]" value="<?=(int)$uitem['id']?>"><span><b><?=rph($uitem['doc_code'].' · '.$uitem['title'])?></b><small>CURRENT <?=rph($uitem['revision'])?></small></span></label><?php endforeach?>
</div>
<button type="submit"><?=qltk_t('Tải phiên bản mới cho các bản vẽ đã chọn')?></button>
</form>
<?php endforeach?>
</div>
<?php endif?><?php $updateSourceForItems=rp_update_source_package_id($db,$packageId);foreach($items as $it):$isInheritedUpdateItem=false;if($updateSourceForItems){$inheritedItemQ=$db->prepare('SELECT id FROM design_release_package_items WHERE package_id=? AND document_id=? LIMIT 1');$inheritedItemQ->execute([$updateSourceForItems,(int)$it['document_id']]);$isInheritedUpdateItem=(bool)$inheritedItemQ->fetchColumn();}?><div class="item"><div class="row" style="justify-content:space-between"><b><?=rph($it['snapshot_doc_code'].' · '.$it['snapshot_title'])?></b><span class="tag"><?=rph($it['snapshot_revision'])?></span></div><div class="small muted"><?=rph($it['snapshot_discipline'])?> · <?=rph($it['snapshot_stage'])?> · <?=rph($it['snapshot_file_name'])?></div><?php if(!empty($it['item_note'])):?><div class="small"><?=qltk_t('Ghi chú:')?> <?=rph($it['item_note'])?></div><?php endif?>
<?php $fileListQ=$db->prepare('SELECT * FROM design_release_package_item_files WHERE package_item_id=? ORDER BY FIELD(file_role,\'pdf\',\'cad\',\'other\'),id');$fileListQ->execute([(int)$it['id']]);$linkedFiles=$fileListQ->fetchAll();?>
<div class="small" style="margin:8px 0"><b><?=qltk_t('Các tệp gắn với bản vẽ:')?></b><?php foreach($linkedFiles as $lf):?><div>↳ <?=rph(strtoupper($lf['file_role']).' · '.$lf['snapshot_file_name'])?> <?php if($lf['snapshot_onedrive_url']):?><a target="_blank" rel="noopener" href="<?=rph($lf['snapshot_onedrive_url'])?>"><?=qltk_t('Mở')?></a><?php endif?><?php if($editable&&!empty($lf['source_editable_id'])&&(rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$it['item_discipline_id'])||rp_can_lead($db,$userId,$isAdmin,$projectId))):?><form method="post" style="display:inline" onsubmit="return confirm(<?=json_encode(qltk_t('Bỏ file nguồn này khỏi gói phát hành?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="remove_related_file"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="package_item_file_id" value="<?=$lf['id']?>"><button class="btn danger" type="submit"><?=qltk_t('Bỏ')?></button></form><?php endif?></div><?php endforeach?></div>

<?php $rq=$db->prepare('SELECT * FROM design_release_item_references WHERE package_item_id=? ORDER BY id');$rq->execute([(int)$it['id']]);$refs=$rq->fetchAll();if($refs):?><div class="small" style="margin-top:8px"><b><?=qltk_t('Hồ sơ bộ môn liên quan:')?></b><?php foreach($refs as $ref):?><div>↳ <?=rph($ref['snapshot_discipline'].' · '.$ref['snapshot_doc_code'].' · '.$ref['snapshot_title'].' · '.$ref['snapshot_revision'])?> <?=rph($ref['relationship_note'])?></div><?php endforeach?></div><?php endif?>
<?php if($package['status']==='released'&&!$isInheritedUpdateItem&&rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$it['item_discipline_id'])):?><div class="row" style="margin-top:9px"><a class="btn" href="upload_compose.php?project_id=<?=$projectId?>&amp;update_document_id=<?=(int)$it['document_id']?>"><?=qltk_t('Cập nhật bản vẽ')?></a><span class="small muted"><?=qltk_t('Tạo phiên bản mới cho hồ sơ này; gói phát hành và link cũ được giữ nguyên.')?></span></div><?php endif?><?php if($editable&&!$isInheritedUpdateItem&&(rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$it['item_discipline_id'])||rp_can_lead($db,$userId,$isAdmin,$projectId))):?><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Bỏ hồ sơ này khỏi gói phát hành?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="remove_item"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="item_id" value="<?=$it['id']?>"><button class="btn danger" type="submit"><?=qltk_t('Bỏ khỏi gói')?></button></form><?php endif?></div><?php endforeach?>
<?php if(!$items):?><p class="muted"><?=qltk_t('Chưa có hồ sơ trong gói.')?></p><?php endif?>
<?php $updateSourceForDecision=rp_update_source_package_id($db,$packageId);if($updateSourceForDecision):?><div class="item"><h3><?=qltk_t('Xác nhận phạm vi cập nhật theo bộ môn')?></h3><p class="small muted"><?=qltk_t('Mỗi bộ môn trong gói gốc phải tự rà soát và xác nhận. Nếu cần cập nhật, chỉ bộ môn đó mới được thay thế/bổ sung bản vẽ của mình.')?></p><?php foreach($disciplineProgress as $ud):if($ud['status']!=='completed'&&empty($ud['update_decision'])&&rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$ud['discipline_id'])):?><div style="padding:9px 0;border-bottom:1px solid var(--line)"><b><?=rph($ud['discipline_name'])?></b><div class="row" style="margin-top:7px"><form method="post"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="decide_update_discipline"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="discipline_id" value="<?=$ud['discipline_id']?>"><input type="hidden" name="update_decision" value="needs_update"><label class="small"><?=qltk_t('Thời gian dự kiến hoàn thành (ngày)')?><input type="number" name="expected_days" min="1" max="365" required placeholder="Ví dụ: 7"></label><label class="small"><?=qltk_t('Ghi chú phạm vi (không bắt buộc)')?><input name="decision_notes" maxlength="2000" placeholder="Có thể bổ sung danh sách bản vẽ sau"></label><button type="submit"><?=qltk_t('Cần cập nhật')?></button></form><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Xác nhận bộ môn này đã rà soát và không cần cập nhật bản vẽ nào trong gói?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="decide_update_discipline"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="discipline_id" value="<?=$ud['discipline_id']?>"><input type="hidden" name="update_decision" value="not_needed"><button class="btn secondary" type="submit"><?=qltk_t('Không cần cập nhật')?></button></form></div></div><?php endif;endforeach?></div><?php endif?><?php if(!empty($disciplineProgress)):?><div class="item"><h3><?=qltk_t('Tiến độ hoàn thành theo bộ môn')?></h3><?php foreach($disciplineProgress as $dp):?><div class="row" style="justify-content:space-between;padding:7px 0;border-bottom:1px solid var(--line)"><span><b><?=rph($dp['discipline_name'])?></b> · <span class="tag"><?=($dp['status']==='completed'?'Đã hoàn thành':(($dp['update_decision']??'')==='needs_update'?'Cần cập nhật':'Chờ xác nhận'))?></span><?php if(($dp['update_decision']??'')==='needs_update'&&!empty($dp['expected_days'])):?><span class="small muted"> · <?=qltk_t('· Dự kiến')?> <?=$dp['expected_days']?> <?=qltk_t('ngày')?><?php if(!empty($dp['expected_due_at'])):?> · <?=qltk_t('· hạn dự kiến')?> <?=rph($dp['expected_due_at'])?><?php endif?></span><?php endif?><?php if(!empty($dp['decision_notes'])):?><div class="small muted"><?=qltk_t('Ghi chú phạm vi:')?> <?=rph($dp['decision_notes'])?></div><?php endif?><?php if($dp['status']==='completed'):?><span class="small muted"> · <?=rph($dp['completed_by_name']??'')?> · <?=rph($dp['completed_at']??'')?></span><?php endif?></span><?php if($dp['status']!=='completed'&&rp_can_specialist($db,$userId,$isAdmin,$projectId,(int)$dp['discipline_id'])&&(!$updateSourceForDecision||($dp['update_decision']??'')==='needs_update')):?><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Xác nhận đã hoàn thành toàn bộ hồ sơ thuộc bộ môn này trong gói?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="complete_discipline"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="discipline_id" value="<?=$dp['discipline_id']?>"><button type="submit"><?=qltk_t('Hoàn thành phần bộ môn')?></button></form><?php elseif($dp['status']==='completed'&&rp_can_lead($db,$userId,$isAdmin,$projectId)):?><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Mở lại phần bộ môn này để CV tiếp tục chỉnh sửa?'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="reopen_discipline"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><input type="hidden" name="discipline_id" value="<?=$dp['discipline_id']?>"><button class="btn secondary" type="submit"><?=qltk_t('Mở lại')?></button></form><?php endif?></div><?php endforeach?><p class="small muted"><?=qltk_t('Mỗi CV chỉ xác nhận hoàn thành bộ môn được phân công. Khi tất cả bộ môn hoàn thành, gói tự chuyển sang Chủ nhiệm kiểm tra và phê duyệt.')?></p></div><?php endif?>
<?php if($canAdd):?><div class="item"><h3><?=qltk_t('Chuyên viên bổ sung hồ sơ')?></h3><form method="post"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="add_item"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label><?=qltk_t('Hồ sơ CURRENT đã duyệt thuộc bộ môn trong gói (chọn nhiều)')?></label><div class="file-pick-list"><?php foreach($availableFiles as $f):?><label class="file-pick"><input type="checkbox" name="document_file_ids[]" value="<?=$f['id']?>"><span><b><?=rph($f['doc_code'].' · '.$f['title'])?></b><small><?=rph($f['discipline'].' · '.$f['revision'].' · '.$f['stage'].' · TVTK: '.$f['consultant_name'])?></small></span></label><?php endforeach?></div><?php if(!$availableFiles):?><span class="small muted"><?=qltk_t('Không còn hồ sơ CURRENT phù hợp chưa được thêm vào gói.')?></span><?php endif?><span class="small muted"><?=qltk_t('Chỉ hiển thị hồ sơ thuộc các bộ môn trong phạm vi gói mà bạn được phân công, đã duyệt và đang CURRENT. TVTK lấy từ từng bản vẽ.')?></span></div><div class="field"><label><?=qltk_t('Hồ sơ CURRENT liên quan (không bắt buộc)')?></label><select name="reference_file_ids[]" multiple size="6"><?php foreach($referenceFiles as $f):?><option value="<?=$f['id']?>"><?=rph($f['discipline'].' · '.$f['doc_code'].' · '.$f['title'].' · '.$f['revision'])?></option><?php endforeach?></select><span class="small muted"><?=qltk_t('Có thể chọn nhiều hồ sơ bộ môn khác làm cơ sở tham chiếu cho toàn bộ nhóm vừa chọn. Ví dụ: các bản vẽ kết cấu tham chiếu bộ hồ sơ kiến trúc CURRENT.')?></span></div><div class="field"><label><?=qltk_t('Ghi chú nhóm / cơ sở phối hợp')?></label><input name="item_note" placeholder="Ví dụ: Nhóm BVTC kết cấu cập nhật theo gói BVTC kiến trúc đã phát hành"></div><button type="submit" <?=!$availableFiles?'disabled':''?>><?=qltk_t('Bổ sung nhóm hồ sơ đã chọn')?></button></form></div><?php endif?>
<?php if($canAdd):?><div class="item"><h3><?=qltk_t('Gói phát hành liên quan')?></h3><?php if($availableReferencePackages):?><form method="post"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="add_package_references"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label><?=qltk_t('Chọn các gói đã phát hành trong cùng Project')?></label><select name="reference_package_ids[]" multiple size="7"><?php foreach($availableReferencePackages as $rp):?><option value="<?=$rp['id']?>"><?=rph($rp['package_code'].' · '.$rp['title'].' · '.$rp['issuing_discipline'].' · '.($rp['design_stage']?:'').' · '.($rp['package_version']?:'v1').' · '.($rp['area_label']?:'Toàn Project').' · '.($rp['building_label']?:'Tất cả công trình').' · '.($rp['wbs_stage_label']?:'Mọi mốc WBS'))?></option><?php endforeach?></select><span class="small muted"><?=qltk_t('Danh sách gồm mọi gói đã phát hành trong Project, không lọc cứng theo WBS. Hãy chọn các gói có quan hệ thực tế với gói đang lập; có thể chọn nhiều gói.')?></span></div><div class="field"><label><?=qltk_t('Ghi chú quan hệ / cơ sở kế thừa')?></label><input name="package_reference_note" placeholder="Ví dụ: Gói kết cấu đã phát hành làm cơ sở cập nhật kiến trúc và MEP"></div><button type="submit"><?=qltk_t('Lưu gói tham chiếu')?></button></form><?php else:?><p class="small muted"><?=qltk_t('Hiện chưa có gói phát hành nào khác đã phát hành trong Project để chọn làm tham chiếu.')?></p><?php endif?></div><?php endif?>
<?php if($package['status']==='draft'||$package['status']==='returned_to_specialist'):?><p class="small muted"><?=qltk_t('Gói đang chờ các bộ môn hoàn thành phần hồ sơ của mình. Khi tất cả bộ môn xác nhận xong, QLTK tự chuyển sang bước Chủ nhiệm kiểm tra và phê duyệt; CV không cần gửi toàn bộ gói.')?></p><?php endif?>
<?php if($canLead&&$package['status']==='pending_lead'):?><form class="item" method="post"><h3><?=qltk_t('Chủ nhiệm duyệt gói')?></h3><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="lead_review"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label><?=qltk_t('Ý kiến')?></label><textarea name="comments"></textarea></div><div class="row"><button name="decision" value="approved"><?=qltk_t('Duyệt')?></button><button class="btn danger" name="decision" value="rejected"><?=qltk_t('Yêu cầu chỉnh sửa')?></button></div></form><?php endif?>
<?php if($canDirector&&$package['status']==='pending_director'&&$package['purpose']!=='coordination_internal'):?><form class="item" method="post"><h3><?=qltk_t('GĐB duyệt cấp cuối (gói phát hành bên ngoài)')?></h3><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="director_review"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="field"><label><?=qltk_t('Ý kiến')?></label><textarea name="comments"></textarea></div><div class="row"><button name="decision" value="approved"><?=qltk_t('Duyệt')?></button><button class="btn danger" name="decision" value="rejected"><?=qltk_t('Yêu cầu chỉnh sửa')?></button></div></form><?php endif?>
<?php if($canViewUpdateDraft):?><div class="item" style="border-color:#d8c99b;background:#fffaf0"><b><?=qltk_t('Theo dõi cập nhật bản vẽ')?></b><p class="small muted"><?=qltk_t('Gói này có yêu cầu cập nhật hoặc đã có bản nháp cập nhật chung. QLTK giữ nguyên snapshot gói cũ; từng bộ môn chỉ xử lý phần được phân công.')?></p><?php if(!empty($updateDraftState['update_package_id'])):?><a class="btn" href="release_packages.php?project_id=<?=$projectId?>&package_id=<?=(int)$updateDraftState['update_package_id']?>"><?=qltk_t('Mở gói cập nhật')?> <?=rph($updateDraftState['update_package_code']??'')?></a><?php elseif($canCreateUpdateDraft):?><form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Tạo bản nháp cập nhật từ gói này? Gói cũ và link phát hành cũ sẽ được giữ nguyên.'))?>)"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="create_update_draft"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><button type="submit"><?=qltk_t('Tạo bản nháp gói cập nhật')?></button></form><?php else:?><span class="small muted"><?=qltk_t('Đề xuất đang chờ cấp có thẩm quyền khởi tạo gói cập nhật.')?></span><?php endif?></div><?php endif?><?php if($package['status']==='released'):?><div class="item" style="border-color:#b8d8c2;background:#f3faf5"><b><?=($package['purpose']==='coordination_internal'?'Gói phối hợp nội bộ đã được Chủ nhiệm phê duyệt và phát hành.':'Gói phát hành đã được GĐB phê duyệt và phát hành.')?> <?=qltk_t('Nội dung đã khóa.')?></b><p class="small muted"><?=qltk_t('Không còn thao tác duyệt, trả lại hoặc thu hồi đối với gói và các bản vẽ thuộc sản phẩm này. Nếu cần sửa đổi, hãy lập một gói phát hành mới và liên kết với sản phẩm trước đó.')?></p></div><?php endif?>
<?php if($package['status']==='released'&&$package['purpose']==='coordination_internal'&&rp_can_lead($db,$userId,$isAdmin,$projectId)):?><form class="item" method="post"><h3><?=qltk_t('Cập nhật trạng thái triển khai thực tế')?></h3><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="update_implementation"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"><div class="grid2"><div class="field"><label><?=qltk_t('Trạng thái')?></label><select name="implementation_status"><option value="not_issued" <?=$package['implementation_status']==='not_issued'?'selected':''?>><?=qltk_t('Chưa triển khai')?></option><option value="tendering" <?=$package['implementation_status']==='tendering'?'selected':''?>><?=qltk_t('Đang mời thầu')?></option><option value="tendered" <?=$package['implementation_status']==='tendered'?'selected':''?>><?=qltk_t('Đã đấu thầu')?></option><option value="contracted" <?=$package['implementation_status']==='contracted'?'selected':''?>><?=qltk_t('Đã ký hợp đồng')?></option><option value="under_construction" <?=$package['implementation_status']==='under_construction'?'selected':''?>><?=qltk_t('Đang thi công')?></option><option value="completed" <?=$package['implementation_status']==='completed'?'selected':''?>><?=qltk_t('Đã hoàn thành')?></option></select></div><div class="field"><label><?=qltk_t('Ghi chú tiến độ / thực tế')?></label><textarea name="implementation_notes"><?=rph($package['implementation_notes']??'')?></textarea></div></div><button type="submit"><?=qltk_t('Lưu trạng thái triển khai')?></button></form><?php endif?>

<h3><?=qltk_t('Lịch sử xử lý')?></h3><table class="table"><tr><th><?=qltk_t('Thời điểm')?></th><th><?=qltk_t('Sự kiện')?></th><th><?=qltk_t('Người thực hiện')?></th><th><?=qltk_t('Chi tiết')?></th></tr><?php foreach($events as $ev):?><tr><td class="small"><?=rph($ev['created_at'])?></td><td><?=rph($ev['event_key'])?></td><td><?=rph($ev['actor_name']??'')?></td><td><?=rph(qltk_t((string)$ev['details']))?></td></tr><?php endforeach?></table>
</section><?php elseif(!$canCreate):?><section class="card"><?=qltk_t('Chọn một gói phát hành ở danh sách bên trái. Chủ nhiệm dự án có thể tạo gói mới.')?></section><?php endif?>
</section></div><?php endif?>
<?php endif?>
<?php if(!empty($autoCreateUpdate)):?><form id="autoCreateUpdateForm" method="post" style="display:none"><input type="hidden" name="csrf" value="<?=rph(rp_csrf())?>"><input type="hidden" name="action" value="create_update_draft"><input type="hidden" name="project_id" value="<?=$projectId?>"><input type="hidden" name="package_id" value="<?=$packageId?>"></form><script>document.getElementById('autoCreateUpdateForm').submit();</script><?php endif?>
</main><script>
(function(){var host=document.getElementById('packageDisciplines'),add=document.getElementById('addPackageDiscipline');if(host&&add){var first=host.querySelector('select');if(first){var opts=first.innerHTML;add.addEventListener('click',function(){var row=document.createElement('div');row.className='discipline-row row';row.style.marginTop='7px';var sel=document.createElement('select');sel.name='package_discipline_ids[]';sel.required=true;sel.innerHTML=opts;var del=document.createElement('button');del.type='button';del.className='btn danger';del.textContent=<?=json_encode(qltk_t('Bỏ'))?>;del.addEventListener('click',function(){row.remove();});row.appendChild(sel);row.appendChild(del);host.appendChild(row);});}}})();
(function(){var group=document.getElementById('purposeGroup');if(!group)return;var internal=document.getElementById('internalFields'),external=document.getElementById('externalFields');function sync(){var isInternal=group.value==='internal';internal.hidden=!isInternal;external.hidden=isInternal;internal.querySelectorAll('input,select,textarea').forEach(function(el){el.disabled=!isInternal;});external.querySelectorAll('input,select,textarea').forEach(function(el){el.disabled=isInternal;});}group.addEventListener('change',sync);sync();})();
</script></html>
