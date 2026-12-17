<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();require_once __DIR__.'/qltk_i18n.php';
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$cfg=require $cfgFile;
require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/app_nav.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function cch($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$roleQ=$db->prepare("SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1");$roleQ->execute([$userId]);$roles=$roleQ->fetchAll(PDO::FETCH_COLUMN);
$isLead=in_array('project_lead',$roles,true);
// All authenticated project roles may view the shared directory; write actions are role-gated below.
if(empty($_SESSION['consultant_catalog_csrf']))$_SESSION['consultant_catalog_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['consultant_catalog_csrf'];$error='';$notice='';
$selectedCompany=(int)($_GET['company_id']??($_POST['company_id']??0));
try{
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!hash_equals($csrf,(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  $action=(string)($_POST['action']??'');
  if($action==='create_company'){
   if(!$isAdmin)throw new RuntimeException(qltk_t('Chỉ Admin được tạo hồ sơ TVTK dùng chung.'));
   $code=strtoupper(trim((string)($_POST['company_code']??'')));$name=trim((string)($_POST['company_name']??''));
   if(!preg_match('/^[A-Z0-9_-]{2,60}$/',$code))throw new RuntimeException(qltk_t('Mã TVTK chỉ gồm chữ không dấu, số, gạch ngang hoặc gạch dưới (2–60 ký tự).'));
   if($name===''||strlen($name)>190)throw new RuntimeException(qltk_t('Tên TVTK bắt buộc và tối đa 190 ký tự.'));
   $q=$db->prepare('INSERT INTO consultant_companies(company_code,company_name,legal_name,tax_code,website,contact_name,contact_email,contact_phone,address,notes,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())');
   $q->execute([$code,$name,trim((string)($_POST['legal_name']??''))?:null,trim((string)($_POST['tax_code']??''))?:null,trim((string)($_POST['website']??''))?:null,trim((string)($_POST['contact_name']??''))?:null,trim((string)($_POST['contact_email']??''))?:null,trim((string)($_POST['contact_phone']??''))?:null,trim((string)($_POST['address']??''))?:null,trim((string)($_POST['notes']??''))?:null,$userId]);
   $selectedCompany=(int)$db->lastInsertId();
   $company=['company_code'=>$code,'company_name'=>$name];
   try{$od=qltk_od_read();if(!empty($od['access_token'])){$f=qltk_od_create_consultant_company_folder($company,$od);$db->prepare('UPDATE consultant_companies SET drive_folder_id=?,drive_folder_url=?,updated_at=NOW() WHERE id=?')->execute([$f['folder_id'],$f['folder_url'],$selectedCompany]);}}
   catch(Throwable $folderError){$notice=qltk_t('Đã tạo hồ sơ TVTK. Chưa tạo được thư mục OneDrive: ').$folderError->getMessage();}
   if($notice==='')$notice=qltk_t('Đã tạo hồ sơ TVTK dùng chung.');
  }elseif($action==='assign_project'){
   $companyId=(int)($_POST['company_id']??0);$projectId=(int)($_POST['project_id']??0);
   if($companyId<1||$projectId<1)throw new RuntimeException(qltk_t('Chọn TVTK và Project cần liên kết.'));
   $activeProjectQ=$db->prepare('SELECT id FROM projects WHERE id=? AND archived_at IS NULL');$activeProjectQ->execute([$projectId]);if(!$activeProjectQ->fetchColumn())throw new RuntimeException(qltk_t('Project không tồn tại hoặc đã được lưu trữ.'));
   if(!$isAdmin){$q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$q->execute([$userId,$projectId]);if(!$q->fetchColumn())throw new RuntimeException(qltk_t('Project không thuộc phạm vi Chủ nhiệm được phân công.'));}
   $q=$db->prepare('SELECT id,company_code,company_name FROM consultant_companies WHERE id=? AND active=1');$q->execute([$companyId]);$company=$q->fetch();if(!$company)throw new RuntimeException(qltk_t('Không tìm thấy TVTK đang hoạt động.'));
   $q=$db->prepare('SELECT id FROM project_consultants WHERE project_id=? AND (company_id=? OR consultant_code=? OR consultant_name=?) ORDER BY (company_id IS NOT NULL) DESC,id ASC LIMIT 1');$q->execute([$projectId,$companyId,$company['company_code'],$company['company_name']]);$existingId=(int)$q->fetchColumn();
   if(!$existingId){$q=$db->prepare('INSERT INTO project_consultants(project_id,company_id,consultant_code,consultant_name,created_by) VALUES(?,?,?,?,?)');$q->execute([$projectId,$companyId,$company['company_code'],$company['company_name'],$userId]);}
   else{$db->prepare('UPDATE project_consultants SET company_id=?,consultant_code=?,consultant_name=?,active=1 WHERE id=?')->execute([$companyId,$company['company_code'],$company['company_name'],$existingId]);}
   $selectedCompany=$companyId;$notice=qltk_t('Đã liên kết TVTK với Project. Chuyên viên của Project có thể chọn đơn vị này khi tiếp nhận hồ sơ.');
  }elseif($action==='upload_profile'){
   if(!$isAdmin)throw new RuntimeException(qltk_t('Chỉ Admin được cập nhật Company Profile dùng chung.'));
   $companyId=(int)($_POST['company_id']??0);$selectedCompany=$companyId;
   $q=$db->prepare('SELECT id,company_code,company_name FROM consultant_companies WHERE id=? AND active=1');$q->execute([$companyId]);$company=$q->fetch();if(!$company)throw new RuntimeException(qltk_t('Không tìm thấy TVTK.'));
   if(empty($_FILES['company_profile'])||!is_array($_FILES['company_profile']))throw new RuntimeException(qltk_t('Chọn file Company Profile dạng PDF.'));
   $file=$_FILES['company_profile'];if((int)$file['error']!==UPLOAD_ERR_OK)throw new RuntimeException(qltk_t('PHP không nhận được file (mã lỗi ').$file['error'].qltk_t('). Kiểm tra giới hạn upload của hosting.'));
   $size=(int)$file['size'];if($size<1||$size>104857600)throw new RuntimeException(qltk_t('Company Profile phải có dung lượng từ 1 byte đến 100 MB.'));
   $ext=strtolower(pathinfo((string)$file['name'],PATHINFO_EXTENSION));$mime=function_exists('mime_content_type')?(string)mime_content_type((string)$file['tmp_name']):'';
   if($ext!=='pdf'||$mime!=='application/pdf')throw new RuntimeException(qltk_t('Hiện chỉ nhận Company Profile định dạng PDF.'));
   $od=qltk_od_read();if(empty($od['access_token']))throw new RuntimeException(qltk_t('OneDrive chưa kết nối. Hãy kết nối trước khi upload Company Profile.'));
   $folder=qltk_od_create_consultant_company_folder($company,$od);
   $q=$db->prepare('SELECT COALESCE(MAX(revision_no),0)+1 FROM consultant_company_profiles WHERE company_id=?');$q->execute([$companyId]);$revision=(int)$q->fetchColumn();
   $stored='Company_Profile_v'.str_pad((string)$revision,2,'0',STR_PAD_LEFT).'_'.date('Ymd_His').'.pdf';
   $uploaded=qltk_od_upload_to_folder((string)$file['tmp_name'],$stored,$folder['profile_folder_id'],$od);
   if(empty($uploaded['id']))throw new RuntimeException(qltk_t('OneDrive chưa xác nhận file đã được lưu.'));
   $db->prepare('UPDATE consultant_companies SET drive_folder_id=?,drive_folder_url=?,updated_at=NOW() WHERE id=?')->execute([$folder['folder_id'],$folder['folder_url'],$companyId]);
   $db->prepare('INSERT INTO consultant_company_profiles(company_id,revision_no,original_filename,stored_filename,file_size,mime_type,file_sha256,onedrive_item_id,onedrive_url,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$companyId,$revision,basename((string)$file['name']),$uploaded['name'],$size,'application/pdf',hash_file('sha256',(string)$file['tmp_name'])?:'',(string)$uploaded['id'],(string)($uploaded['webUrl']??''),$userId]);
   $notice=qltk_t('Đã tải Company Profile phiên bản').' v'.$revision.' '.qltk_t('lên thư mục TVTK dùng chung.');
  }else{throw new RuntimeException(qltk_t('Thao tác không hợp lệ.'));}
 }
}catch(Throwable $e){$error=$e->getMessage();}
if(isset($_GET['created']))$notice=qltk_t('Đã tạo hồ sơ TVTK dùng chung.');
if($isAdmin){$projects=$db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();}
else{$q=$db->prepare("SELECT DISTINCT p.id,p.code,p.name FROM projects p JOIN project_user_roles r ON r.project_id=p.id WHERE r.user_id=? AND r.role_key='project_lead' AND r.active=1 AND p.archived_at IS NULL ORDER BY p.name");$q->execute([$userId]);$projects=$q->fetchAll();}
$companies=$db->query('SELECT c.*, (SELECT COUNT(*) FROM project_consultants pc WHERE pc.company_id=c.id AND pc.active=1) project_count, (SELECT COUNT(*) FROM consultant_company_profiles cp WHERE cp.company_id=c.id) profile_count FROM consultant_companies c ORDER BY c.active DESC,c.company_name')->fetchAll();
if($selectedCompany<1&&$companies)$selectedCompany=(int)$companies[0]['id'];
$company=null;$profiles=[];$linkedProjects=[];
if($selectedCompany){$q=$db->prepare('SELECT * FROM consultant_companies WHERE id=?');$q->execute([$selectedCompany]);$company=$q->fetch()?:null;
 if($company){$q=$db->prepare('SELECT * FROM consultant_company_profiles WHERE company_id=? ORDER BY revision_no DESC');$q->execute([$selectedCompany]);$profiles=$q->fetchAll();
 $q=$db->prepare('SELECT p.id,p.code,p.name,pc.active FROM project_consultants pc JOIN projects p ON p.id=pc.project_id WHERE pc.company_id=? AND p.archived_at IS NULL ORDER BY p.name');$q->execute([$selectedCompany]);$linkedProjects=$q->fetchAll();}}
?><!doctype html><html lang="<?=cch(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Hồ sơ TVTK · QLTK')?></title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}main{max-width:1180px;margin:22px auto;padding:0 15px}.layout{display:grid;grid-template-columns:minmax(260px,340px) minmax(0,1fr);gap:14px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:17px;margin-bottom:14px}label{display:block;font-size:13px;font-weight:700;margin:9px 0}input,select,textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:8px;margin-top:5px;font:14px Arial}textarea{min-height:65px}.btn,button{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:8px;padding:10px 14px;font-weight:700;text-decoration:none;cursor:pointer}.muted{color:var(--muted);font-size:13px}.notice{background:#edf6ff;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:11px;border-radius:8px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);font-size:13px}th{color:#52657c;background:#f7f9fc}.company-link{display:block;padding:10px;border-bottom:1px solid var(--line);text-decoration:none;color:var(--ink)}.company-link.active{background:#eaf2fc;color:#1556a2;font-weight:700}.tablewrap{overflow:auto}@media(max-width:760px){.layout{grid-template-columns:1fr}.grid{grid-template-columns:1fr}}
</style></head><body>
<?php qltk_render_app_nav($db,'consultants',(string)($cfg['app_name']??'QLTK')); ?>
<main><h1><?=qltk_t('Hồ sơ nhà tư vấn thiết kế (TVTK)')?></h1>
<p class="muted"><?=qltk_t('Danh bạ TVTK dùng chung toàn hệ thống. Company Profile được lưu ngoài các thư mục Project tại OneDrive / QLTK_test / 00_TVTK; mỗi lần cập nhật tạo phiên bản mới, không ghi đè bản cũ.')?></p>
<?php if($notice):?><p class="notice"><?=cch($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=cch($error)?></p><?php endif?>
<div class="layout"><aside>
<section class="card"><h2><?=qltk_t('Danh bạ TVTK')?></h2><?php foreach($companies as $c):?><a class="company-link <?=$selectedCompany===(int)$c['id']?'active':''?>" href="consultant_catalog.php?company_id=<?=cch($c['id'])?>"><?=cch($c['company_name'])?><div class="muted"><?=cch($c['company_code'])?> · <?=cch($c['project_count'])?> Project · <?=cch($c['profile_count'])?> Company Profile</div></a><?php endforeach?><?php if(!$companies):?><p class="muted"><?=qltk_t('Chưa có hồ sơ TVTK.')?></p><?php endif?></section>
<?php if($isAdmin):?><section class="card"><h3><?=qltk_t('Thêm TVTK mới')?></h3><form method="post"><input type="hidden" name="csrf" value="<?=cch($csrf)?>"><input type="hidden" name="action" value="create_company"><label><?=qltk_t('Mã TVTK')?><input name="company_code" required maxlength="60" placeholder="<?=cch(qltk_t(&quot;Ví dụ: ABC&quot;))?>"></label><label><?=qltk_t('Tên hiển thị')?><input name="company_name" required maxlength="190"></label><label><?=qltk_t('Tên pháp lý')?><input name="legal_name" maxlength="190"></label><label><?=qltk_t('Mã số thuế')?><input name="tax_code" maxlength="40"></label><label><?=qltk_t('Website')?><input name="website" maxlength="190"></label><label><?=qltk_t('Người liên hệ')?><input name="contact_name" maxlength="120"></label><div class="grid"><label><?=qltk_t('Email')?><input type="email" name="contact_email" maxlength="190"></label><label><?=qltk_t('Điện thoại')?><input name="contact_phone" maxlength="60"></label></div><label><?=qltk_t('Địa chỉ')?><textarea name="address"></textarea></label><label><?=qltk_t('Ghi chú')?><textarea name="notes"></textarea></label><button type="submit"><?=qltk_t('Tạo hồ sơ TVTK')?></button></form></section><?php endif?>
</aside><section>
<?php if($company):?><section class="card"><h2><?=cch($company['company_name'])?></h2><p class="muted"><?=qltk_t('Mã')?> <?=cch($company['company_code'])?> · <?=((int)$company['active']===1)?qltk_t('Đang hoạt động'):qltk_t('Ngừng hoạt động')?></p>
<div class="grid"><div><b><?=qltk_t('Tên pháp lý')?></b><div><?=cch($company['legal_name']?:'—')?></div></div><div><b><?=qltk_t('Mã số thuế')?></b><div><?=cch($company['tax_code']?:'—')?></div></div><div><b><?=qltk_t('Website')?></b><div><?=cch($company['website']?:'—')?></div></div><div><b><?=qltk_t('Đầu mối')?></b><div><?=cch($company['contact_name']?:'—')?> · <?=cch($company['contact_phone']?:'')?></div><div><?=cch($company['contact_email']?:'')?></div></div><div><b><?=qltk_t('Địa chỉ')?></b><div><?=nl2br(cch($company['address']?:'—'))?></div></div></div>
<?php if(!empty($company['drive_folder_url'])):?><p><a href="<?=cch($company['drive_folder_url'])?>" target="_blank" rel="noopener"><?=qltk_t('Mở thư mục TVTK trên OneDrive')?></a></p><?php endif?>
</section>
<section class="card"><h3><?=qltk_t('Company Profile')?></h3><p class="muted"><?=qltk_t('Tải PDF hồ sơ năng lực. QLTK lưu từng phiên bản để tra cứu lịch sử, không ghi đè bản cũ.')?></p>
<?php if($isAdmin):?><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=cch($csrf)?>"><input type="hidden" name="action" value="upload_profile"><input type="hidden" name="company_id" value="<?=cch($company['id'])?>"><label><?=qltk_t('Chọn Company Profile (PDF, tối đa 100 MB)')?><input type="file" name="company_profile" accept="application/pdf,.pdf" required></label><button type="submit"><?=qltk_t('Upload Company Profile')?></button></form><?php else:?><p class="muted"><?=qltk_t('Chỉ Admin được cập nhật hồ sơ năng lực dùng chung.')?></p><?php endif?>
<div class="tablewrap"><table><tr><th><?=qltk_t('Phiên bản')?></th><th><?=qltk_t('Tên tệp')?></th><th><?=qltk_t('Dung lượng')?></th><th><?=qltk_t('Ngày tải')?></th><th></th></tr><?php foreach($profiles as $p):?><tr><td>v<?=cch($p['revision_no'])?></td><td><?=cch($p['original_filename'])?></td><td><?=number_format((int)$p['file_size']/1048576,2)?> MB</td><td><?=cch($p['uploaded_at'])?></td><td><?php if($p['onedrive_url']):?><a href="<?=cch($p['onedrive_url'])?>" target="_blank" rel="noopener"> <?=qltk_t('Mở PDF')?></a><?php endif?></td></tr><?php endforeach?><?php if(!$profiles):?><tr><td colspan="5" class="muted"><?=qltk_t('Chưa có Company Profile.')?></td></tr><?php endif?></table></div></section>
<section class="card"><h3><?=qltk_t('Project đang sử dụng TVTK này')?></h3><?php if($projects):?><form method="post" class="grid"><input type="hidden" name="csrf" value="<?=cch($csrf)?>"><input type="hidden" name="action" value="assign_project"><input type="hidden" name="company_id" value="<?=cch($company['id'])?>"><label><?=qltk_t('Liên kết với Project')?><select name="project_id" required><option value=""><?=qltk_t('-- Chọn Project --')?></option><?php foreach($projects as $p):?><option value="<?=cch($p['id'])?>"><?=cch($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label><div style="align-self:end"><button type="submit"><?=qltk_t('Thêm TVTK vào Project')?></button></div></form><?php endif?><div class="tablewrap"><table><tr><th><?=qltk_t('Project')?></th><th><?=qltk_t('Trạng thái liên kết')?></th></tr><?php foreach($linkedProjects as $p):?><tr><td><?=cch($p['code'].' · '.$p['name'])?></td><td><?=((int)$p['active']===1)?qltk_t('Đang sử dụng'):qltk_t('Ngừng sử dụng')?></td></tr><?php endforeach?><?php if(!$linkedProjects):?><tr><td colspan="2" class="muted"><?=qltk_t('TVTK chưa được liên kết với Project nào.')?></td></tr><?php endif?></table></div></section>
<?php else:?><section class="card"><p class="muted"><?=qltk_t('Chọn một TVTK ở danh bạ để xem Company Profile và các Project liên quan.')?></p></section><?php endif?>
</section></div></main></body></html>