<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
require_once __DIR__.'/qltk_i18n.php';
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$cfg=require $cfgFile;require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/notifications_lib.php';require_once __DIR__.'/app_nav.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function rrh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rrsegment(string $v):string{$v=trim($v);$v=str_replace([chr(92),'/',':','*','?','"','<','>','|'],'_',$v);$v=preg_replace('/\\s+/u','_',$v);$v=preg_replace('/_+/','_',$v);return trim((string)$v,'_.- ');}
function rrcsrf():string{if(empty($_SESSION['resubmit_rejected_csrf']))$_SESSION['resubmit_rejected_csrf']=bin2hex(random_bytes(32));return $_SESSION['resubmit_rejected_csrf'];}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');$error='';$notice=$_SESSION['resubmit_rejected_notice']??'';unset($_SESSION['resubmit_rejected_notice']);
$roleQ=$db->prepare("SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1");$roleQ->execute([$userId]);$roles=$roleQ->fetchAll(PDO::FETCH_COLUMN);$canSpecialist=in_array('specialist',$roles,true)||$isAdmin;
if(!$canSpecialist){http_response_code(403);exit(qltk_t('Chức năng này dành cho Chuyên viên được phân công.'));}

if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['resubmit_rejected_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  $documentId=(int)($_POST['document_id']??0);if($documentId<1)throw new RuntimeException(qltk_t('Thiếu mã hồ sơ cần nộp lại.'));
  $db->beginTransaction();
  $dq=$db->prepare('SELECT d.*,p.code project_code,p.name project_name,a.code area_code,b.code building_code,ps.stage_code,di.code discipline_code,di.name discipline_name,pc.consultant_code,pc.consultant_name,cp.package_code,cp.package_name,ct.contractor_code,ct.contractor_name FROM documents d JOIN projects p ON p.id=d.project_id LEFT JOIN project_areas a ON a.id=d.project_area_id LEFT JOIN project_buildings b ON b.id=d.project_building_id LEFT JOIN project_stages ps ON ps.id=d.project_stage_id LEFT JOIN disciplines di ON di.id=d.discipline_id LEFT JOIN project_consultants pc ON pc.id=d.project_consultant_id LEFT JOIN project_contract_packages cp ON cp.id=d.project_contract_package_id LEFT JOIN project_contractors ct ON ct.id=d.project_contractor_id WHERE d.id=? AND p.archived_at IS NULL FOR UPDATE');
  $dq->execute([$documentId]);$doc=$dq->fetch();if(!$doc)throw new RuntimeException(qltk_t('Không tìm thấy hồ sơ.'));
  if(!$isAdmin){$perm=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='specialist' AND discipline_id=? AND active=1 LIMIT 1");$perm->execute([$userId,(int)$doc['project_id'],(int)$doc['discipline_id']]);if(!$perm->fetchColumn())throw new RuntimeException(qltk_t('Bạn không được phân công vào dự án/bộ môn của hồ sơ này.'));}
  $lq=$db->prepare('SELECT * FROM document_files WHERE document_id=? ORDER BY sequence_no DESC,id DESC LIMIT 1 FOR UPDATE');$lq->execute([$documentId]);$last=$lq->fetch();
  if(!$last||!in_array($last['review_status'],['rejected_lead','rejected_director'],true))throw new RuntimeException(qltk_t('Chỉ hồ sơ có phiên bản mới nhất bị trả lại mới được nộp lại. Bản đang chờ hoặc đã duyệt không thể sửa.'));
  if(empty($_FILES['replacement_pdf'])||(int)($_FILES['replacement_pdf']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException(qltk_t('Chưa chọn được PDF mới. Sau khi chỉnh sửa và lưu file, hãy chọn lại file vừa lưu trên thiết bị.'));
  $tmp=(string)$_FILES['replacement_pdf']['tmp_name'];$size=(int)$_FILES['replacement_pdf']['size'];$original=basename((string)$_FILES['replacement_pdf']['name']);
  if($size<1||$size>50*1024*1024)throw new RuntimeException(qltk_t('PDF rỗng hoặc vượt giới hạn 50 MB.'));
  $fh=@fopen($tmp,'rb');$sig=$fh?fread($fh,5):'';if($fh)fclose($fh);if($sig!=='%PDF-')throw new RuntimeException(qltk_t('Tệp thay thế không phải PDF hợp lệ.'));
  $od=qltk_od_read();if(empty($od['access_token']))throw new RuntimeException(qltk_t('OneDrive chưa kết nối.'));
  $parts=[rrsegment((string)$doc['project_code']),rrsegment((string)$doc['area_code']),rrsegment((string)$doc['building_code']),rrsegment((string)$doc['discipline_code']),rrsegment((string)(!empty($doc['project_contract_package_id'])?'SHOP':$doc['stage_code'])),rrsegment((string)(!empty($doc['project_contract_package_id'])?$doc['package_code']:$doc['consultant_code'])),rrsegment((string)(!empty($doc['project_contract_package_id'])?$doc['contractor_code']:'')),rrsegment((string)($doc['short_title']?:$doc['title']))];
  $parts=array_values(array_filter($parts,static function($v){return $v!=='';}));$base=implode('_',$parts);
  $sequence=(int)$last['sequence_no']+1;$revision='v'.$sequence;$fileName=$base.'_'.$revision.'.pdf';
  $pending=(string)$last['pending_folder_id'];$official=(string)$last['official_folder_id'];$archive=(string)$last['archive_folder_id'];
  if($pending===''||$official===''||$archive==='')throw new RuntimeException(qltk_t('Thiếu thông tin thư mục OneDrive của hồ sơ. Hãy báo Admin kiểm tra.'));
  $uploaded=qltk_od_upload_to_folder($tmp,$fileName,$pending,$od);$sha=hash_file('sha256',$tmp)?:'';$mime='application/pdf';
  $ins=$db->prepare("INSERT INTO document_files(document_id,revision,sequence_no,file_name,original_filename,short_title,description,change_note,file_size,mime_type,file_sha256,onedrive_item_id,onedrive_url,uploaded_by,review_status,is_current,pending_folder_id,official_folder_id,archive_folder_id,submitted_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending_lead',0,?,?,?,NOW())");
  $ins->execute([$documentId,$revision,$sequence,(string)($uploaded['name']??$fileName),$original,(string)($doc['short_title']?:$doc['title']),(string)($doc['description']??''),trim((string)($_POST['change_note']??'')),(int)($uploaded['size']??$size),$mime,$sha,(string)($uploaded['id']??''),(string)($uploaded['webUrl']??''),$userId,$pending,$official,$archive]);
  $fileId=(int)$db->lastInsertId();$db->prepare('UPDATE documents SET last_sequence_no=? WHERE id=?')->execute([$sequence,$documentId]);
  $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'resubmitted',?,?,?,?)")->execute([$fileId,(string)$last['review_status'],'pending_lead',$userId,qltk_t('Nộp lại sau khi bị trả; QLTK tự tăng phiên bản và sinh tên file: ').$fileName]);
  $db->commit();
  $nq=$db->prepare("SELECT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1 AND user_id<>?");$nq->execute([(int)$doc['project_id'],$userId]);$ids=array_map('intval',$nq->fetchAll(PDO::FETCH_COLUMN));
  if($ids){try{qltk_notify_project_event($db,(int)$doc['project_id'],'action_required',$ids,qltk_t('Bản vẽ đã được nộp lại'),qltk_t("Dự án: ").$doc['project_name']."\n".qltk_t("Bản vẽ: ").$doc['title']."\n".qltk_t("Phiên bản: ").$revision."\n".qltk_t("Tệp: ").$fileName,'document_review.php');}catch(Throwable $e){error_log('QLTK resubmit notification: '.$e->getMessage());}}
  $_SESSION['resubmit_rejected_notice']=qltk_t('Đã nộp lại').' '.$revision.' '.qltk_t('vào hàng chờ Chủ nhiệm duyệt. Phiên bản bị trả lại vẫn được giữ trong lịch sử.');
  header('Location: resubmit_rejected.php');exit;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=qltk_t($e->getMessage());}
}

if($isAdmin){$sql="SELECT d.id,d.doc_code,d.title,d.stage,d.discipline,d.short_title,d.description,p.code project_code,p.name project_name,f.revision,f.file_name,f.onedrive_url,f.review_status,f.review_note,f.uploaded_at FROM documents d JOIN projects p ON p.id=d.project_id LEFT JOIN document_files f ON f.id=(SELECT f2.id FROM document_files f2 WHERE f2.document_id=d.id ORDER BY f2.sequence_no DESC,f2.id DESC LIMIT 1) WHERE p.archived_at IS NULL ORDER BY p.name,d.id";}
else{$sql="SELECT d.id,d.doc_code,d.title,d.stage,d.discipline,d.short_title,d.description,p.code project_code,p.name project_name,f.revision,f.file_name,f.onedrive_url,f.review_status,f.review_note,f.uploaded_at FROM documents d JOIN projects p ON p.id=d.project_id LEFT JOIN document_files f ON f.id=(SELECT f2.id FROM document_files f2 WHERE f2.document_id=d.id ORDER BY f2.sequence_no DESC,f2.id DESC LIMIT 1) WHERE p.archived_at IS NULL AND EXISTS(SELECT 1 FROM project_user_roles r WHERE r.user_id=? AND r.project_id=d.project_id AND r.role_key='specialist' AND r.discipline_id=d.discipline_id AND r.active=1) ORDER BY p.name,d.id";}
$q=$db->prepare($sql);$q->execute($isAdmin?[]:[$userId]);$drawings=$q->fetchAll();
$labels=['legacy_approved'=>qltk_t('Bản cũ / đã có'),'pending_lead'=>qltk_t('Chờ Chủ nhiệm'),'pending_director'=>qltk_t('Chờ Giám đốc'),'approved'=>qltk_t('Đã duyệt – khóa'),'rejected_lead'=>qltk_t('Bị trả lại bởi Chủ nhiệm'),'rejected_director'=>qltk_t('Bị trả lại bởi Giám đốc'),'withdrawn_specialist'=>qltk_t('Đã thu hồi bởi Chuyên viên')];
?><!doctype html><html lang="<?=rrh(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=rrh(qltk_t('Nộp lại bản vẽ · QLTK'))?></title><style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}main{max-width:1150px;margin:22px auto;padding:0 15px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:16px;margin:12px 0}.muted{color:var(--muted);font-size:13px}.notice{padding:11px;background:#edf6ff;border-radius:8px}.error{padding:11px;background:#fff0f0;color:#8e2525;border-radius:8px}.tablewrap{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top;font-size:13px}th{background:#f7f9fc;color:#52657c}.status{font-weight:bold}.rejected{color:#a12626}.approved{color:#187247}.pending{color:#8a6500}input,textarea{width:100%;padding:9px;border:1px solid #cbd6e3;border-radius:7px;margin:5px 0;font:14px Arial}button{background:var(--blue);color:#fff;border:0;border-radius:7px;padding:9px 12px;font-weight:bold;cursor:pointer}.locked{color:#7b8796}.resubmit{min-width:220px}.resubmit form{min-width:220px}.small{font-size:12px;color:var(--muted)}@media(max-width:700px){th,td{padding:8px;min-width:100px}.resubmit{min-width:230px}}
</style></head><body>
<?php qltk_render_app_nav($db,'resubmit',(string)($cfg['app_name']??'QLTK')); qltk_render_document_tabs('resubmit'); ?>
<main><h1><?=qltk_t('Danh sách bản vẽ và nộp lại')?></h1>
<p class="muted"><?=qltk_t('Danh sách được sắp theo dự án, giai đoạn, bộ môn và mã hồ sơ. Chỉ bản vẽ có phiên bản mới nhất bị trả lại mới được chọn PDF thay thế. Bản đang chờ duyệt và bản đã duyệt được khóa, không sửa đè.')?></p>
<?php if($notice):?><p class="notice"><?=rrh($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=rrh($error)?></p><?php endif?>
<section class="card"><div class="tablewrap"><table><thead><tr><th><?=qltk_t('STT')?></th><th><?=qltk_t('Dự án / Bản vẽ')?></th><th><?=qltk_t('Giai đoạn / Bộ môn')?></th><th><?=qltk_t('Phiên bản mới nhất')?></th><th><?=qltk_t('Trạng thái / Ý kiến')?></th><th><?=qltk_t('Thao tác')?></th></tr></thead><tbody>
<?php foreach($drawings as $i=>$d):$st=(string)($d['review_status']??'');$isRejected=in_array($st,['rejected_lead','rejected_director'],true);$isApproved=in_array($st,['approved','legacy_approved'],true);?><tr><td><?=($i+1)?></td><td><b><?=rrh($d['project_code'].' · '.$d['doc_code'])?></b><br><?=rrh($d['short_title']?:$d['title'])?><?php if(!empty($d['onedrive_url'])):?><div><a href="<?=rrh($d['onedrive_url'])?>" target="_blank" rel="noopener"><?=qltk_t('Mở PDF hiện tại')?></a></div><?php endif?><div class="small"><?=rrh($d['project_name'])?></div></td><td><?=rrh($d['stage'])?><br><?=rrh($d['discipline'])?></td><td><?=rrh($d['revision']??qltk_t('Chưa có phiên bản'))?><br><span class="small"><?=rrh($d['file_name']??'')?></span></td><td><span class="status <?=$isRejected?'rejected':($isApproved?'approved':'pending')?>"><?=rrh($labels[$st]??($st===''?qltk_t('Chưa nộp'):$st))?></span><?php if($isRejected&&trim((string)$d['review_note'])!==''):?><p><?=nl2br(rrh($d['review_note']))?></p><?php endif?></td><td class="resubmit">
<?php if($isRejected):?><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=rrh(rrcsrf())?>"><input type="hidden" name="document_id" value="<?=rrh($d['id'])?>"><label class="small"><?=qltk_t('Chọn PDF đã chỉnh sửa')?><input type="file" name="replacement_pdf" accept="application/pdf,.pdf" required></label><textarea name="change_note" rows="2" placeholder="<?=qltk_t('Ghi chú nội dung đã chỉnh sửa (khuyến nghị)')?>"></textarea><button type="submit"><?=qltk_t('Nộp lại bản vẽ')?></button></form>
<?php elseif($isApproved):?><span class="locked"><?=qltk_t('Đã duyệt – chỉ xem, không sửa hoặc nộp đè.')?></span>
<?php elseif($st==='pending_lead'||$st==='pending_director'):?><span class="locked"><?=qltk_t('Đang trong quy trình duyệt – chờ kết quả.')?></span>
<?php else:?><span class="locked"><?=qltk_t('Chưa có lịch sử nộp.')?></span><?php endif?>
</td></tr><?php endforeach?>
<?php if(!$drawings):?><tr><td colspan="6" class="muted"><?=qltk_t('Chưa có bản vẽ trong phạm vi phân công.')?></td></tr><?php endif?>
</tbody></table></div></section>
<p><a href="upload_compose.php"><?=qltk_t('← Quay lại tiếp nhận PDF mới')?></a></p>
</main></body></html>