<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit('Chưa cấu hình QLTK.');}$cfg=require $cfgFile;require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/notifications_lib.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function rh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function rcsrf():string{if(empty($_SESSION['document_review_csrf']))$_SESSION['document_review_csrf']=bin2hex(random_bytes(32));return $_SESSION['document_review_csrf'];}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');$error='';$notice=$_SESSION['document_review_notice']??'';unset($_SESSION['document_review_notice']);
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['document_review_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn.');
  $fileId=(int)($_POST['file_id']??0);$decision=(string)($_POST['decision']??'');$comments=trim((string)($_POST['comments']??''));
  if(!in_array($decision,['approved','rejected'],true))throw new RuntimeException('Quyết định không hợp lệ.');
  $q=$db->prepare('SELECT f.*,d.project_id,d.doc_code,d.title,d.discipline,d.current_revision,p.code project_code,p.name project_name FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id WHERE f.id=?');
  $q->execute([$fileId]);$file=$q->fetch();if(!$file)throw new RuntimeException('Không tìm thấy phiên bản hồ sơ.');
  $roleStage='';
  if($file['review_status']==='pending_lead'){
   $check=$db->prepare("SELECT r.id FROM project_user_roles r JOIN disciplines x ON x.id=r.discipline_id WHERE r.user_id=? AND r.project_id=? AND r.role_key='discipline_lead' AND r.active=1 AND x.name=? LIMIT 1");
   $check->execute([$userId,(int)$file['project_id'],(string)$file['discipline']]);
   if(!$check->fetchColumn())throw new RuntimeException('Bạn không phải chủ nhiệm được phân công cho dự án/bộ môn này.');
   $roleStage='discipline_lead';$next=$decision==='approved'?'pending_director':'rejected_lead';
  } elseif($file['review_status']==='pending_director'){
   $check=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");
   $check->execute([$userId]);if(!$check->fetchColumn())throw new RuntimeException('Chỉ Giám đốc Ban được duyệt cấp cuối.');
   $roleStage='director';$next=$decision==='approved'?'approved':'rejected_director';
  } else throw new RuntimeException('Phiên bản này không ở trạng thái chờ duyệt.');
  $od=qltk_od_read();
  if($roleStage==='director'&&$decision==='approved'){
   if(empty($od['access_token']))throw new RuntimeException('Cần kết nối OneDrive để đưa phiên bản được duyệt vào thư mục chính thức.');
   $officialFolder=(string)$file['official_folder_id'];if($officialFolder==='')throw new RuntimeException('Thiếu thư mục hồ sơ chính thức trên OneDrive.');
   $oldQ=$db->prepare('SELECT * FROM document_files WHERE document_id=? AND is_current=1 AND id<>?');$oldQ->execute([(int)$file['document_id'],$fileId]);$oldFiles=$oldQ->fetchAll();
   if($oldFiles){
    $archive=qltk_od_ensure_child_folder($officialFolder,'ARCHIVE',$od);
    foreach($oldFiles as $old){if(!empty($old['onedrive_item_id']))qltk_od_move_item((string)$old['onedrive_item_id'],(string)$archive['id'],$od);}
   }
   if(empty($file['onedrive_item_id']))throw new RuntimeException('Không có OneDrive item ID để phát hành phiên bản.');
   $moved=qltk_od_move_item((string)$file['onedrive_item_id'],$officialFolder,$od);
  }
  $db->beginTransaction();
  $db->prepare('INSERT INTO document_file_reviews(document_file_id,review_stage,decision,reviewer_id,comments) VALUES(?,?,?,?,?)')->execute([$fileId,$roleStage,$decision,$userId,$comments]);
  $db->prepare('INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,?,?,?,?,?)')->execute([$fileId,$decision,$file['review_status'],$next,$userId,$comments]);
  if($roleStage==='director'&&$decision==='approved'){
   $db->prepare('UPDATE document_files SET is_current=0 WHERE document_id=?')->execute([(int)$file['document_id']]);
   $db->prepare("UPDATE document_files SET review_status='approved',is_current=1,reviewed_by=?,reviewed_at=NOW(),review_note=?,onedrive_url=? WHERE id=?")->execute([$userId,$comments,(string)($moved['webUrl']??$file['onedrive_url']),$fileId]);
   $db->prepare("UPDATE documents SET current_revision=?,current_status='Đã duyệt phát hành',onedrive_url=? WHERE id=?")->execute([$file['revision'],(string)($moved['webUrl']??$file['onedrive_url']),(int)$file['document_id']]);
  } else {
   $db->prepare('UPDATE document_files SET review_status=?,reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=?')->execute([$next,$userId,$comments,$fileId]);
  }
  $db->commit();
  $mailSubject='QLTK: Cập nhật duyệt hồ sơ '.$file['doc_code'];
  $mailBody="Dự án: ".$file['project_code']." · ".$file['project_name']."\nHồ sơ: ".$file['doc_code']." · ".$file['title']."\nPhiên bản: ".$file['revision']."\nQuyết định: ".($decision==='approved'?'Đã duyệt':'Trả lại')."\nCấp duyệt: ".($roleStage==='discipline_lead'?'Chủ nhiệm bộ môn':'Giám đốc Ban')."\nÝ kiến: ".$comments."\nĐăng nhập QLTK để xem chi tiết.";
  if($roleStage==='discipline_lead' && $decision==='approved'){
   $notify=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND project_id IS NULL AND active=1");
   $notify->execute();qltk_notify_users($db,array_map('intval',$notify->fetchAll(PDO::FETCH_COLUMN)),'QLTK: Hồ sơ chờ Giám đốc Ban duyệt',$mailBody);
  } elseif($roleStage==='discipline_lead' && $decision==='rejected'){
   qltk_notify_user($db,(int)$file['uploaded_by'],$mailSubject,$mailBody);
  } else {
   qltk_notify_user($db,(int)$file['uploaded_by'],$mailSubject,$mailBody);
   $leadNotify=$db->prepare("SELECT r.user_id FROM project_user_roles r JOIN disciplines d ON d.id=r.discipline_id WHERE r.project_id=? AND r.role_key='discipline_lead' AND r.active=1 AND d.name=?");
   $leadNotify->execute([(int)$file['project_id'],(string)$file['discipline']]);
   qltk_notify_users($db,array_map('intval',$leadNotify->fetchAll(PDO::FETCH_COLUMN)),$mailSubject,$mailBody);
  }
  $_SESSION['document_review_notice']=$decision==='approved'?($roleStage==='discipline_lead'?'Đã duyệt cấp chủ nhiệm; hồ sơ chuyển Giám đốc Ban.':'Đã duyệt cấp cuối; phiên bản mới trở thành bản chính thức và bản cũ được chuyển vào ARCHIVE.'):'Đã trả lại phiên bản hồ sơ; bản chính thức hiện tại không thay đổi.';
  header('Location: document_review.php');exit;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e->getMessage();}
}
$q=$db->query("SELECT f.id,f.document_id,f.revision,f.file_name,f.file_size,f.onedrive_url,f.review_status,f.uploaded_at,d.project_id,d.doc_code,d.title,d.stage,d.discipline,p.code project_code,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by WHERE f.review_status IN ('pending_lead','pending_director') ORDER BY f.uploaded_at");
$pending=$q->fetchAll();$visible=[];
$leadCheck=$db->prepare("SELECT r.id FROM project_user_roles r JOIN disciplines x ON x.id=r.discipline_id WHERE r.user_id=? AND r.project_id=? AND r.role_key='discipline_lead' AND r.active=1 AND x.name=? LIMIT 1");
$directorCheck=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND role_key='director' AND project_id IS NULL AND active=1 LIMIT 1");$directorCheck->execute([$userId]);$isDirector=(bool)$directorCheck->fetchColumn();
foreach($pending as $p){
 $can=false;
 if($p['review_status']==='pending_director')$can=$isDirector;
 else{$leadCheck->execute([$userId,(int)$p['project_id'],(string)$p['discipline']]);$can=(bool)$leadCheck->fetchColumn();}
 if($can)$visible[]=$p;
}
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Duyệt hồ sơ · QLTK</title><style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}main{max-width:1150px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px}label{display:block;font-size:13px;font-weight:bold;margin:10px 0}textarea{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:7px;font:14px Arial}button,.btn{background:var(--blue);color:#fff;border:0;border-radius:7px;padding:10px 14px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.reject{background:#8d3434}.muted{color:var(--muted)}.notice{background:#eef6ff;border:1px solid #d2e4fa;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:11px;border-radius:8px}.meta{display:flex;gap:14px;flex-wrap:wrap;font-size:13px}.actions{display:flex;gap:8px;flex-wrap:wrap}a{color:var(--blue)}</style>
<header><b>QLTK · Duyệt hồ sơ</b>　<a href="index.php">Trở về QLTK</a> · <a href="document_library.php">Kho hồ sơ</a></header><main><h1>Hồ sơ chờ duyệt</h1><p class="muted">Quy trình: Chuyên viên tải lên → Chủ nhiệm bộ môn → Giám đốc Ban. Chỉ khi Giám đốc duyệt, tệp mới thành bản chính thức; phiên bản chính thức trước đó được chuyển vào ARCHIVE.</p>
<?php if($notice):?><p class="notice"><?=rh($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=rh($error)?></p><?php endif?>
<?php foreach($visible as $p):?><section class="card"><h2><?=rh($p['project_code'].' · '.$p['doc_code'].' · '.$p['title'])?></h2><div class="meta"><span><?=rh($p['stage'])?> / <?=rh($p['discipline'])?></span><span>Phiên bản: <b><?=rh($p['revision'])?></b></span><span>Người tải: <?=rh($p['uploader'])?></span><span><?=rh($p['uploaded_at'])?></span><span><?=rh($p['review_status']==='pending_lead'?'Chờ chủ nhiệm':'Chờ Giám đốc Ban')?></span></div><p><a href="<?=rh($p['onedrive_url'])?>" target="_blank" rel="noopener">Mở tệp trên OneDrive: <?=rh($p['file_name'])?></a></p><form method="post"><input type="hidden" name="csrf" value="<?=rh(rcsrf())?>"><input type="hidden" name="file_id" value="<?=rh($p['id'])?>"><label>Ý kiến duyệt / lý do trả lại<textarea name="comments" rows="2"></textarea></label><div class="actions"><button name="decision" value="approved">Duyệt</button><button class="reject" name="decision" value="rejected">Trả lại</button></div></form></section><?php endforeach?>
<?php if(!$visible):?><section class="card"><p class="muted">Hiện không có hồ sơ chờ duyệt trong phạm vi phân công của tài khoản này.</p></section><?php endif?></main></html>
