<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();require_once __DIR__.'/qltk_i18n.php';
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}$cfg=require $cfgFile;
require_once __DIR__.'/onedrive_lib.php';require_once __DIR__.'/notifications_lib.php';require_once __DIR__.'/app_nav.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function os_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function os_csrf():string{if(empty($_SESSION['odsr_csrf']))$_SESSION['odsr_csrf']=bin2hex(random_bytes(32));return $_SESSION['odsr_csrf'];}
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$uid=(int)$_SESSION['uid'];$role=(string)($_SESSION['role']??'');
$admin=$role==='admin';
$leadQ=$db->prepare("SELECT project_id FROM project_user_roles WHERE user_id=? AND role_key='project_lead' AND active=1 AND project_id IS NOT NULL");
$leadQ->execute([$uid]);$leadIds=array_values(array_unique(array_map('intval',$leadQ->fetchAll(PDO::FETCH_COLUMN))));
$directorQ=$db->prepare("SELECT COUNT(*) FROM project_user_roles WHERE user_id=? AND role_key='director' AND active=1 AND project_id IS NULL");
$directorQ->execute([$uid]);$director=(int)$directorQ->fetchColumn()>0;
if(!$admin&&!$director&&!$leadIds){http_response_code(403);exit(qltk_t('Bạn chưa được phân công chức năng phù hợp.'));}
function os_structure(PDO $db,int $pid):array{
 $q=$db->prepare('SELECT id,code,name,project_type,owner_company,description FROM projects WHERE id=? AND archived_at IS NULL');$q->execute([$pid]);$p=$q->fetch();if(!$p)throw new RuntimeException(qltk_t('Không tìm thấy dự án.'));
 $q=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE pd.project_id=? AND d.active=1 ORDER BY d.sort_order,d.name,d.id');$q->execute([$pid]);$disc=$q->fetchAll();
 $q=$db->prepare("SELECT DISTINCT ps.id,ps.stage_code,ps.stage_name,ps.sort_order FROM project_stages ps JOIN project_wbs_mappings wm ON wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id WHERE ps.project_id=? AND ps.active=1 AND TRIM(ps.stage_code)<>'' AND TRIM(ps.stage_name)<>'' ORDER BY ps.sort_order,ps.id");$q->execute([$pid]);$stages=$q->fetchAll();
 $q=$db->prepare('SELECT id,code,name,sort_order FROM project_areas WHERE project_id=? ORDER BY sort_order,name,id');$q->execute([$pid]);$areas=$q->fetchAll();
 $q=$db->prepare('SELECT id,area_id,code,name,sort_order FROM project_buildings WHERE project_id=? ORDER BY sort_order,name,id');$q->execute([$pid]);$buildings=$q->fetchAll();
 if(!$disc)throw new RuntimeException(qltk_t('Dự án chưa có bộ môn được xác nhận.'));
 if(!$stages)throw new RuntimeException(qltk_t('Dự án chưa có giai đoạn được xác nhận ánh xạ WBS.'));
 return ['project'=>$p,'disciplines'=>$disc,'stages'=>$stages,'areas'=>$areas,'buildings'=>$buildings];
}
function os_json(array $data):string{return json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
function os_notify(PDO $db,int $pid,array $users,string $title,string $body,int $sourceId):void{
 $q=$db->prepare("INSERT INTO project_notifications(project_id,user_id,event_key,title,body,target_url,source_type,source_id) VALUES(?,?,'action_required',?,?,?,'onedrive_structure_request',?)");
 $targets=array_values(array_unique(array_filter(array_map('intval',$users),static function($id){return $id>0;})));
 foreach($targets as $to)$q->execute([$pid,$to,mb_substr($title,0,220,'UTF-8'),$body,'onedrive_structure_requests.php',$sourceId]);
 try{qltk_notify_project_event($db,$pid,'action_required',$targets,$title,$body,'onedrive_structure_requests.php');}
 catch(Throwable $e){error_log('[QLTK_EMAIL_ONEDRIVE_STRUCTURE] '.$e->getMessage());}
}
$error='';$notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['odsr_csrf']??''),(string)($_POST['csrf']??'')))throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn; vui lòng tải lại trang.'));
  $action=(string)($_POST['action']??'');$rid=(int)($_POST['request_id']??0);
  if($action==='propose'){
   if($admin||!in_array((int)($_POST['project_id']??0),$leadIds,true))throw new RuntimeException(qltk_t('Chỉ CN được phân công dự án mới có quyền đề xuất.'));
   $pid=(int)$_POST['project_id'];$reason=trim((string)($_POST['reason']??''));if($reason==='')throw new RuntimeException(qltk_t('Vui lòng nêu lý do và nội dung thay đổi.'));
   if(strlen($reason)>10000)throw new RuntimeException(qltk_t('Lý do tối đa 10.000 ký tự.'));
   $snapshot=os_json(os_structure($db,$pid));
   $db->beginTransaction();
   $lock=$db->prepare("SELECT id FROM onedrive_structure_requests WHERE project_id=? AND status IN ('pending_director','approved_pending_admin') FOR UPDATE");$lock->execute([$pid]);
   if($lock->fetchColumn())throw new RuntimeException(qltk_t('Dự án đã có đề xuất cấu trúc đang xử lý. Hãy hoàn tất đề xuất đó trước.'));
   $ins=$db->prepare("INSERT INTO onedrive_structure_requests(project_id,requested_by,reason,structure_snapshot,snapshot_sha256,status) VALUES(?,?,?,?,?,'pending_director')");
   $ins->execute([$pid,$uid,$reason,$snapshot,hash('sha256',$snapshot)]);$newId=(int)$db->lastInsertId();
   $d=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND active=1 AND project_id IS NULL");$d->execute();$directorIds=array_map('intval',$d->fetchAll(PDO::FETCH_COLUMN));
   os_notify($db,$pid,$directorIds,qltk_t('Đề xuất cập nhật cấu trúc OneDrive'),qltk_t('Có đề xuất mới cần GĐB xem xét. Lý do: ').$reason,$newId);
   $db->commit();$notice=qltk_t('Đã gửi đề xuất đến GĐB. Cấu trúc OneDrive chưa thay đổi.');
  }elseif($action==='review'){
   if(!$director)throw new RuntimeException(qltk_t('Chỉ GĐB được phân công mới có quyền duyệt đề xuất.'));
   $decision=(string)($_POST['decision']??'');$comment=trim((string)($_POST['review_comment']??''));
   if(!in_array($decision,['approve','reject'],true))throw new RuntimeException(qltk_t('Quyết định không hợp lệ.'));
   if($decision==='reject'&&$comment==='')throw new RuntimeException(qltk_t('Khi từ chối phải ghi rõ lý do.'));
   $db->beginTransaction();$q=$db->prepare("SELECT * FROM onedrive_structure_requests WHERE id=? FOR UPDATE");$q->execute([$rid]);$req=$q->fetch();
   if(!$req||$req['status']!=='pending_director')throw new RuntimeException(qltk_t('Đề xuất không còn ở trạng thái chờ GĐB duyệt.'));
   $status=$decision==='approve'?'approved_pending_admin':'rejected';
   $db->prepare('UPDATE onedrive_structure_requests SET status=?,reviewed_by=?,reviewed_at=NOW(),review_comment=? WHERE id=?')->execute([$status,$uid,$comment,$rid]);
   $targets=[(int)$req['requested_by']];
   if($decision==='approve'){$a=$db->prepare("SELECT id FROM users WHERE active=1 AND role='admin'");$a->execute();$targets=array_merge($targets,array_map('intval',$a->fetchAll(PDO::FETCH_COLUMN)));}
   os_notify($db,(int)$req['project_id'],$targets,qltk_t($decision==='approve'?'Đề xuất OneDrive đã được GĐB duyệt':'Đề xuất OneDrive bị từ chối'),$decision==='approve'?qltk_t('Đề xuất đã được duyệt và đang chờ System Admin thực hiện.'):qltk_t('Lý do từ chối: ').$comment,$rid);
   $db->commit();$notice=qltk_t($decision==='approve'?'Đã duyệt. Đề xuất đang chờ System Admin thực hiện.':'Đã từ chối và lưu lý do.');
  }elseif($action==='execute'){
   if(!$admin)throw new RuntimeException(qltk_t('Chỉ System Admin được thực hiện đồng bộ OneDrive.'));
   $db->beginTransaction();$q=$db->prepare("SELECT r.*,p.code,p.name FROM onedrive_structure_requests r JOIN projects p ON p.id=r.project_id WHERE r.id=? AND p.archived_at IS NULL FOR UPDATE");$q->execute([$rid]);$req=$q->fetch();
   if(!$req||$req['status']!=='approved_pending_admin')throw new RuntimeException(qltk_t('Đề xuất chưa được GĐB duyệt hoặc đã được xử lý.'));
   $snapshot=json_decode((string)$req['structure_snapshot'],true);if(!is_array($snapshot)||!isset($snapshot['project'],$snapshot['disciplines'],$snapshot['stages']))throw new RuntimeException(qltk_t('Ảnh chụp cấu trúc đề xuất không hợp lệ.'));
   $current=os_json(os_structure($db,(int)$req['project_id']));
   if(!hash_equals((string)$req['snapshot_sha256'],hash('sha256',$current)))throw new RuntimeException(qltk_t('Cấu trúc Project đã thay đổi sau khi GĐB duyệt. Không đồng bộ; CN cần lập đề xuất mới để GĐB duyệt lại.'));
   $od=qltk_od_read();if(empty($od['access_token']))throw new RuntimeException(qltk_t('OneDrive chưa kết nối. Hãy kết nối OneDrive trước.'));
   $tree=qltk_od_create_project_tree($snapshot['project'],$snapshot['disciplines'],$od,$snapshot['stages'],$snapshot['areas']??[],$snapshot['buildings']??[]);
   $db->prepare('UPDATE projects SET onedrive_folder_url=? WHERE id=?')->execute([(string)($tree['webUrl']??''),(int)$req['project_id']]);
   $db->prepare("UPDATE onedrive_structure_requests SET status='executed',executed_by=?,executed_at=NOW(),execution_note=? WHERE id=?")->execute([$uid,'OneDrive tree ensured; no existing folders/files were deleted or moved.',$rid]);
   $db->commit();$notice=qltk_t('Đã tạo/cập nhật thư mục OneDrive cho').' '.$req['code'].' · '.$req['name'].'. '.qltk_t('Không xóa hoặc di chuyển dữ liệu cũ.');
  }else throw new RuntimeException(qltk_t('Thao tác không hợp lệ.'));
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e->getMessage();}
}
if($admin){$q=$db->query("SELECT r.*,p.code project_code,p.name project_name,u.name requester,rv.name reviewer,ex.name executor FROM onedrive_structure_requests r JOIN projects p ON p.id=r.project_id AND p.archived_at IS NULL JOIN users u ON u.id=r.requested_by LEFT JOIN users rv ON rv.id=r.reviewed_by LEFT JOIN users ex ON ex.id=r.executed_by WHERE p.archived_at IS NULL ORDER BY FIELD(r.status,'pending_director','approved_pending_admin','rejected','executed'),r.created_at DESC");$requests=$q->fetchAll();}
elseif($director){$q=$db->query("SELECT r.*,p.code project_code,p.name project_name,u.name requester,rv.name reviewer,ex.name executor FROM onedrive_structure_requests r JOIN projects p ON p.id=r.project_id AND p.archived_at IS NULL JOIN users u ON u.id=r.requested_by LEFT JOIN users rv ON rv.id=r.reviewed_by LEFT JOIN users ex ON ex.id=r.executed_by ORDER BY FIELD(r.status,'pending_director','approved_pending_admin','rejected','executed'),r.created_at DESC");$requests=$q->fetchAll();}
else{$marks=implode(',',array_fill(0,count($leadIds),'?'));$q=$db->prepare("SELECT r.*,p.code project_code,p.name project_name,u.name requester,rv.name reviewer,ex.name executor FROM onedrive_structure_requests r JOIN projects p ON p.id=r.project_id JOIN users u ON u.id=r.requested_by LEFT JOIN users rv ON rv.id=r.reviewed_by LEFT JOIN users ex ON ex.id=r.executed_by WHERE r.project_id IN ($marks) AND p.archived_at IS NULL ORDER BY r.created_at DESC");$q->execute($leadIds);$requests=$q->fetchAll();}
$projects=[];if(!$admin&&!$director&&$leadIds){$marks=implode(',',array_fill(0,count($leadIds),'?'));$q=$db->prepare("SELECT id,code,name FROM projects WHERE id IN ($marks) AND archived_at IS NULL ORDER BY code");$q->execute($leadIds);$projects=$q->fetchAll();}
?><!doctype html><html lang="<?=os_h(qltk_language())?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Đề xuất cập nhật cấu trúc OneDrive · QLTK')?></title>
<style>body{margin:0;background:#f3f6fb;color:#18304e;font:14px Arial}.wrap{max-width:1100px;margin:20px auto;padding:0 14px}.card{background:#fff;border:1px solid #dce4ee;border-radius:12px;padding:16px;margin:12px 0}.muted{color:#64758b}.notice{background:#eef6ff;padding:10px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:10px;border-radius:8px}input,select,textarea{box-sizing:border-box;width:100%;padding:9px;border:1px solid #cbd6e3;border-radius:7px;margin:5px 0 10px}textarea{min-height:90px}button{background:#1556a2;color:#fff;border:0;border-radius:7px;padding:9px 13px;font-weight:bold;cursor:pointer}.danger{background:#9b2525}.item{border-top:1px solid #e2e8f0;padding:14px 0}.meta{font-size:12px;color:#64758b;line-height:1.7}.pill{display:inline-block;padding:4px 8px;border-radius:20px;background:#eef2f7;font-size:12px}</style>
<?php qltk_render_app_nav($db,'onedrive_requests',(string)($cfg['app_name']??'QLTK')); ?>
<main class="wrap"><h1><?=qltk_t('Đề xuất cập nhật cấu trúc OneDrive')?></h1><p class="muted"><?=qltk_t('CN đề xuất → GĐB duyệt → System Admin thực hiện. Việc đồng bộ chỉ bổ sung/đảm bảo thư mục; không xóa hoặc di chuyển thư mục và tệp hiện có.')?></p>
<?php if($notice):?><p class="notice"><?=os_h(qltk_t($notice))?></p><?php endif?><?php if($error):?><p class="error"><?=os_h($error)?></p><?php endif?>
<?php if($projects):?><section class="card"><h2><?=qltk_t('Tạo đề xuất mới')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=os_h(os_csrf())?>"><input type="hidden" name="action" value="propose"><label><?=qltk_t('Dự án')?></label><select name="project_id" required><?php foreach($projects as $p):?><option value="<?=os_h($p['id'])?>"><?=os_h($p['code'].' · '.$p['name'])?></option><?php endforeach?></select><label><?=qltk_t('Lý do và nội dung thay đổi')?></label><textarea name="reason" required maxlength="10000" placeholder="<?=qltk_t('Nêu rõ cấu trúc cần cập nhật, ví dụ thêm giai đoạn Duyệt shop drawing...')?>"></textarea><button type="submit"><?=qltk_t('Gửi GĐB duyệt')?></button></form></section><?php endif?>
<section class="card"><h2><?= $admin?qltk_t('Danh sách đề xuất chờ và lịch sử'):($director?qltk_t('Đề xuất chờ GĐB duyệt'):qltk_t('Đề xuất của các dự án được giao')) ?></h2>
<?php if(!$requests):?><p class="muted"><?=qltk_t('Chưa có đề xuất nào.')?></p><?php endif?>
<?php foreach($requests as $r):$snapView=json_decode((string)$r['structure_snapshot'],true)?:[];?><article class="item"><h3><?=os_h($r['project_code'].' · '.$r['project_name'])?> <span class="pill"><?=os_h(['pending_director'=>qltk_t('Chờ GĐB duyệt'),'approved_pending_admin'=>qltk_t('Đã duyệt · Chờ System Admin'),'rejected'=>qltk_t('Đã từ chối'),'executed'=>qltk_t('Đã thực hiện')][$r['status']]??$r['status'])?></span></h3><div class="meta" ><?=qltk_t('Đề xuất bởi')?> <?=os_h($r['requester'])?> · <?=os_h($r['created_at'])?><?php if($r['reviewer']):?> · <?=qltk_t('· GĐB:')?> <?=os_h($r['reviewer'])?> · <?=os_h($r['reviewed_at'])?><?php endif?><?php if($r['executor']):?> · <?=qltk_t('· Thực hiện:')?> <?=os_h($r['executor'])?> · <?=os_h($r['executed_at'])?><?php endif?></div><p><b><?=qltk_t('Lý do / nội dung:')?></b><br><?=nl2br(os_h($r['reason']))?></p><details><summary><b><?=qltk_t('Xem cấu trúc đã gửi GĐB duyệt')?></b></summary><div class="meta"><b><?=qltk_t('Giai đoạn:')?></b> <?=os_h(implode(' · ',array_map(static function($x){return (string)($x['stage_code']??'').' - '.(string)($x['stage_name']??'');},$snapView['stages']??[])))?><br><b><?=qltk_t('Bộ môn:')?></b> <?=os_h(implode(' · ',array_map(static function($x){return (string)($x['code']??'').' - '.(string)($x['name']??'');},$snapView['disciplines']??[])))?><br><b><?=qltk_t('Khu vực:')?></b> <?=os_h(implode(' · ',array_map(static function($x){return (string)($x['code']??'').' - '.(string)($x['name']??'');},$snapView['areas']??[])))?><br><b><?=qltk_t('Công trình:')?></b> <?=os_h(implode(' · ',array_map(static function($x){return (string)($x['code']??'').' - '.(string)($x['name']??'');},$snapView['buildings']??[])))?></div></details><?php if($r['review_comment']):?><p><b><?=qltk_t('Ý kiến GĐB:')?></b><br><?=nl2br(os_h($r['review_comment']))?></p><?php endif?>
<?php if($director&&$r['status']==='pending_director'):?><form method="post"><input type="hidden" name="csrf" value="<?=os_h(os_csrf())?>"><input type="hidden" name="action" value="review"><input type="hidden" name="request_id" value="<?=os_h($r['id'])?>"><label><?=qltk_t('Ý kiến GĐB (bắt buộc nếu từ chối)')?></label><textarea name="review_comment"></textarea><button name="decision" value="approve" onclick="return confirm('<?=qltk_t('Duyệt đề xuất này? System Admin sẽ được phép thực hiện cập nhật OneDrive.')?>');"> <?=qltk_t('Duyệt đề xuất')?></button> <button class="danger" name="decision" value="reject" onclick="return confirm('<?=qltk_t('Từ chối đề xuất? Phải ghi rõ lý do.')?>');"> <?=qltk_t('Từ chối')?></button></form><?php endif?>
<?php if($admin&&$r['status']==='approved_pending_admin'):?><form method="post" onsubmit="return confirm('<?=qltk_t('Thực hiện tạo/cập nhật cấu trúc OneDrive theo đúng nội dung GĐB đã duyệt? Không xóa hoặc di chuyển dữ liệu hiện có.')?>');"><input type="hidden" name="csrf" value="<?=os_h(os_csrf())?>"><input type="hidden" name="action" value="execute"><input type="hidden" name="request_id" value="<?=os_h($r['id'])?>"><button type="submit"> <?=qltk_t('System Admin thực hiện OneDrive')?></button></form><?php endif?>
<?php if($r['status']==='executed'&&$r['execution_note']):?><p class="meta"><?=os_h($r['execution_note'])?></p><?php endif?></article><?php endforeach?></section></main></html>