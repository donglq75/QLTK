<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();require_once __DIR__.'/qltk_i18n.php';
if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }
$cfgFile=__DIR__.'/config.php';
if (!is_file($cfgFile)) { http_response_code(503); exit(qltk_t('Chưa cấu hình QLTK.')); }
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$isSystemAdmin = (($_SESSION['role'] ?? '') === 'admin');
if (!$isSystemAdmin) {
    // GĐB may assign project roles, but cannot create/delete accounts or alter system administrators.
    $check = $db->prepare("SELECT 1 FROM project_user_roles WHERE user_id=? AND role_key='director' AND active=1 LIMIT 1");
    $check->execute([(int)$_SESSION['uid']]);
    if (!$check->fetchColumn()) { http_response_code(403); exit(qltk_t('Chỉ Admin hệ thống hoặc GĐB được quản lý phân vai.')); }
}
function uh($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function ucsrf(): string { if(empty($_SESSION['user_admin_csrf'])) $_SESSION['user_admin_csrf']=bin2hex(random_bytes(32)); return $_SESSION['user_admin_csrf']; }
$error=''; $notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['user_admin_csrf']??''),(string)($_POST['csrf']??''))) throw new RuntimeException(qltk_t('Phiên biểu mẫu hết hạn. Hãy tải lại trang.'));
  // Serialize role assignments made through this admin screen. This protects the
  // single global Director and one-project-per-Lead rules from concurrent submits.
  $db->beginTransaction();
  $adminLock=$db->query("SELECT id FROM users WHERE role='admin' AND active=1 ORDER BY id LIMIT 1 FOR UPDATE");
  if(!$adminLock->fetchColumn()) throw new RuntimeException(qltk_t('Phiên Admin không còn hiệu lực.'));
  $action=(string)($_POST['action']??'');
  if($action==='create_user'){
   $name=trim((string)($_POST['name']??'')); $email=strtolower(trim((string)($_POST['email']??''))); $password=(string)($_POST['password']??'');
   if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12) throw new RuntimeException(qltk_t('Nhập tên, email hợp lệ và mật khẩu tối thiểu 12 ký tự.'));
   $role=(string)($_POST['role_key']??'specialist');
   if(!in_array($role,['specialist','project_lead','director'],true)) throw new RuntimeException(qltk_t('Vai trò không hợp lệ.'));
   $projectIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['project_ids']??[])),static function($v){return $v>0;})));
   $disciplineIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['discipline_ids']??[])),static function($v){return $v>0;})));
   if($role==='director'){
    $existingDirector=$db->query("SELECT user_id FROM project_user_roles WHERE role_key='director' AND active=1 LIMIT 1")->fetchColumn();
    if($existingDirector) throw new RuntimeException(qltk_t('QLTK chỉ cấu hình một Giám đốc Ban. Hãy gán vai trò cho tài khoản Giám đốc hiện có.'));
    $assignments=[[null,null]];
   } elseif($role==='project_lead'){
    if(!$projectIds) throw new RuntimeException(qltk_t('Chủ nhiệm phải được gán ít nhất một dự án.'));
    $assignments=array_map(static function($pid){return [$pid,null];},$projectIds);
   } else {
    if(!$projectIds||!$disciplineIds) throw new RuntimeException(qltk_t('Chuyên viên phải được gán ít nhất một dự án và bộ môn.'));
    $assignments=[];$check=$db->prepare('SELECT COUNT(*) FROM project_disciplines WHERE project_id=? AND discipline_id=?');
    foreach($projectIds as $pid)foreach($disciplineIds as $did){$check->execute([$pid,$did]);if((int)$check->fetchColumn())$assignments[]=[$pid,$did];}
    if(!$assignments)throw new RuntimeException(qltk_t('Không có cặp dự án/bộ môn nào đang được kích hoạt.'));
   }
   $q=$db->prepare("INSERT INTO users(name,email,password_hash,role,active) VALUES(?,?,?,'member',1)");
   $q->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
   $userId=(int)$db->lastInsertId();
   $q=$db->prepare('INSERT INTO project_user_roles(user_id,project_id,role_key,discipline_id) VALUES(?,?,?,?)');
   foreach($assignments as $assignment)$q->execute([$userId,$assignment[0],$role,$assignment[1]]);
   $notice=qltk_t('Đã tạo tài khoản và gán vai trò. Tài khoản Admin hiện hữu được giữ nguyên.');
  } elseif($action==='assign_role'){
   $userId=(int)($_POST['user_id']??0); $role=(string)($_POST['role_key']??'');
   $projectIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['project_ids']??[])),static function($v){return $v>0;})));
   $disciplineIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['discipline_ids']??[])),static function($v){return $v>0;})));
   if($userId<1||!in_array($role,['specialist','project_lead','director'],true)) throw new RuntimeException(qltk_t('Thông tin gán vai trò không hợp lệ.'));
   $systemUser=$db->prepare('SELECT role FROM users WHERE id=? AND active=1');$systemUser->execute([$userId]);$systemRole=$systemUser->fetchColumn();
   if($systemRole===false)throw new RuntimeException(qltk_t('Không tìm thấy tài khoản đang hoạt động.'));
   if($systemRole==='admin')throw new RuntimeException(qltk_t('Tài khoản Admin hệ thống được giữ riêng, không gán làm Chủ nhiệm hoặc Giám đốc.'));
   if($role==='director'){
    $existingDirector=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND active=1 LIMIT 1");$existingDirector->execute();$directorUser=(int)$existingDirector->fetchColumn();
    if($directorUser && $directorUser!==$userId) throw new RuntimeException(qltk_t('QLTK chỉ cấu hình một Giám đốc Ban.'));
    $assignments=[[null,null]];
   } elseif($role==='project_lead'){
    if(!$projectIds)throw new RuntimeException(qltk_t('Chủ nhiệm phải được gán ít nhất một dự án.'));
    $assignments=array_map(static function($pid){return [$pid,null];},$projectIds);
   } else {
    if(!$projectIds||!$disciplineIds)throw new RuntimeException(qltk_t('Chuyên viên phải được gán ít nhất một dự án và bộ môn.'));
    $assignments=[];$check=$db->prepare('SELECT COUNT(*) FROM project_disciplines WHERE project_id=? AND discipline_id=?');
    foreach($projectIds as $pid)foreach($disciplineIds as $did){$check->execute([$pid,$did]);if((int)$check->fetchColumn())$assignments[]=[$pid,$did];}
    if(!$assignments)throw new RuntimeException(qltk_t('Không có cặp dự án/bộ môn nào đang được kích hoạt.'));
   }
   $exists=$db->prepare('SELECT id FROM project_user_roles WHERE user_id=? AND role_key=? AND IFNULL(project_id,0)=? AND IFNULL(discipline_id,0)=? AND active=1 LIMIT 1');
   $insert=$db->prepare('INSERT INTO project_user_roles(user_id,project_id,role_key,discipline_id) VALUES(?,?,?,?)');
   foreach($assignments as $assignment){$exists->execute([$userId,$role,(int)($assignment[0]??0),(int)($assignment[1]??0)]);if(!$exists->fetchColumn())$insert->execute([$userId,$assignment[0],$role,$assignment[1]]);}
   $notice=qltk_t('Đã cập nhật phân công vai trò.');
  } elseif($action==='delete_user'){
   if(!$isSystemAdmin) throw new RuntimeException(qltk_t('Chỉ Admin hệ thống được xóa tài khoản.'));
   $userId=(int)($_POST['user_id']??0);$typedEmail=strtolower(trim((string)($_POST['confirm_email']??'')));
   if($userId<1||$typedEmail==='')throw new RuntimeException(qltk_t('Bạn cần nhập lại email tài khoản để xác nhận.'));
   $userQ=$db->prepare('SELECT id,name,email,role FROM users WHERE id=? FOR UPDATE');$userQ->execute([$userId]);$target=$userQ->fetch();
   if(!$target)throw new RuntimeException(qltk_t('Không tìm thấy tài khoản.'));
   if($target['role']==='admin')throw new RuntimeException(qltk_t('Không thể xóa tài khoản Admin hệ thống.'));
   if($userId===(int)$_SESSION['uid'])throw new RuntimeException(qltk_t('Không thể tự xóa tài khoản đang đăng nhập.'));
   if(!hash_equals(strtolower((string)$target['email']),$typedEmail))throw new RuntimeException(qltk_t('Email xác nhận không khớp. Chưa có dữ liệu nào bị xóa.'));
   // Preserve audit history: if this account is referenced by business records,
   // disable sign-in and all assignments instead of deleting the identity.
   $referenceChecks=[
    ['projects','created_by'],['submissions','created_by'],['approvals','created_by'],
    ['document_coordination_links','created_by'],['project_schedules','imported_by'],['document_files','uploaded_by'],
    ['project_schedule_task_documents','linked_by'],['document_file_reviews','reviewer_id']
   ];
   $references=0;
   foreach($referenceChecks as $checkRef){
    $q=$db->prepare('SELECT COUNT(*) FROM '.$checkRef[0].' WHERE '.$checkRef[1].'=?');$q->execute([$userId]);$references+=(int)$q->fetchColumn();
   }
   if($references>0){
    $db->prepare('UPDATE users SET active=0 WHERE id=?')->execute([$userId]);
    $db->prepare('UPDATE project_user_roles SET active=0 WHERE user_id=?')->execute([$userId]);
    $notice=qltk_t('Tài khoản').' '.$target['name'].' '.qltk_t('đã được vô hiệu hóa và gỡ toàn bộ phân công. Vì có').' '.$references.' '.qltk_t('bản ghi lịch sử liên quan, QLTK giữ danh tính để bảo toàn dấu vết hồ sơ/duyệt; không xóa cứng.');
   }else{
    $db->prepare('DELETE FROM users WHERE id=?')->execute([$userId]);
    $notice=qltk_t('Đã xóa vĩnh viễn tài khoản').' '.$target['name'].' ('.$target['email'].').';
   }
  } elseif($action==='deactivate_role'){
   $id=(int)($_POST['assignment_id']??0);
   $db->prepare('UPDATE project_user_roles SET active=0 WHERE id=?')->execute([$id]);
   $notice=qltk_t('Đã ngừng phân công vai trò; tài khoản không bị xóa.');
  }
  if($db->inTransaction())$db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?qltk_t('Không lưu được. Có thể email đã tồn tại hoặc migration v7 chưa được chạy.'):$e->getMessage();}
}
$users=$db->query('SELECT id,name,email,role,active FROM users ORDER BY active DESC,name')->fetchAll();
$projects=$db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();
$disciplines=$db->query('SELECT id,code,name FROM disciplines WHERE active=1 ORDER BY sort_order,name')->fetchAll();
$roles=$db->query("SELECT r.*,u.name user_name,u.email,p.code project_code,p.name project_name,d.code discipline_code,d.name discipline_name FROM project_user_roles r JOIN users u ON u.id=r.user_id LEFT JOIN projects p ON p.id=r.project_id LEFT JOIN disciplines d ON d.id=r.discipline_id WHERE r.active=1 ORDER BY u.name,r.role_key,p.name,d.name")->fetchAll();
?><!doctype html><html lang="<?=uh(qltk_language())?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Tài khoản & phân quyền · QLTK')?></title>
<style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}main{max-width:1150px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px}.cols{display:grid;grid-template-columns:1fr 1fr;gap:14px}label{display:block;font-size:13px;font-weight:bold;margin:10px 0;color:#455971}input,select{width:100%;padding:10px;margin-top:5px;border:1px solid #cbd6e3;border-radius:7px;background:#fff;color:var(--ink)}button,.btn{background:var(--blue);color:white;border:0;border-radius:7px;padding:10px 14px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.secondary{background:#eef4fb;color:var(--blue)}.muted{color:var(--muted)}.notice{background:#eef6ff;border:1px solid #d2e4fa;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:11px;border-radius:8px}.scroll{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;color:#52657c;background:#f7f9fc}td{font-size:13px}@media(max-width:750px){.cols{grid-template-columns:1fr}}</style>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'users', (string)($cfg['app_name'] ?? 'QLTK')); ?><main><h1><?=qltk_t('Tài khoản và phân công')?></h1><p class="muted"><?=qltk_t('Admin hệ thống vẫn là vai trò riêng. Chuyên viên được gán theo dự án/bộ môn; Chủ nhiệm có thể phụ trách nhiều dự án; Chuyên viên có thể phụ trách nhiều bộ môn theo từng dự án. Giám đốc Ban là vai trò toàn cục.')?></p>
<?php if(!$isSystemAdmin):?><p class="notice"><?=qltk_t('GĐB được phép tạo tài khoản thành viên, phân vai và ngừng phân công trong QLTK. Chỉ Admin hệ thống được xóa tài khoản hoặc quản trị tài khoản Admin hệ thống.')?></p><?php endif?>
<?php if($notice):?><p class="notice"><?=uh(qltk_t($notice))?></p><?php endif?><?php if($error):?><p class="error"><?=uh($error)?></p><?php endif?>
<div class="cols"><section class="card"><h2><?=qltk_t('Tạo tài khoản và phân vai')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=uh(ucsrf())?>"><input type="hidden" name="action" value="create_user">
<label><?=qltk_t('Họ tên')?><input name="name" required></label><label>Email<input type="email" name="email" required></label><label><?=qltk_t('Mật khẩu tạm thời (tối thiểu 12 ký tự)')?><input type="password" name="password" minlength="12" required></label>
<label><?=qltk_t('Vai trò')?><select name="role_key" id="newRole" onchange="toggleRoleFields()"><option value="specialist"><?=qltk_t('Chuyên viên')?></option><option value="project_lead"><?=qltk_t('Chủ nhiệm dự án')?></option><option value="director"><?=qltk_t('Giám đốc Ban (toàn bộ dự án)')?></option></select></label>
<div id="projectFields"><label><?=qltk_t('Dự án')?><select name="project_ids[]" multiple size="4"><?php foreach($projects as $p):?><option value="<?=uh($p['id'])?>"><?=uh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select><span class="muted"><?=qltk_t('Có thể chọn nhiều dự án.')?></span></label><label><?=qltk_t('Bộ môn')?><select name="discipline_ids[]" multiple size="5"><?php foreach($disciplines as $d):?><option value="<?=uh($d['id'])?>"><?=uh($d['code'].' · '.$d['name'])?></option><?php endforeach?></select><span class="muted"><?=qltk_t('Chọn một hoặc nhiều bộ môn.')?></span></label></div><button type="submit"><?=qltk_t('Tạo tài khoản')?></button></form></section>
<section class="card"><h2><?=qltk_t('Gán thêm vai trò')?></h2><form method="post"><input type="hidden" name="csrf" value="<?=uh(ucsrf())?>"><input type="hidden" name="action" value="assign_role">
<label><?=qltk_t('Tài khoản')?><select name="user_id" required><option value=""><?=qltk_t('-- Chọn tài khoản --')?></option><?php foreach($users as $u):if((int)$u['active']===1&&$u['role']!=='admin'):?><option value="<?=uh($u['id'])?>"><?=uh($u['name'].' · '.$u['email'])?></option><?php endif;endforeach?></select></label>
<label><?=qltk_t('Vai trò')?> <select name="role_key" id="assignRole" onchange="toggleAssignFields()"><option value="specialist"><?=qltk_t('Chuyên viên')?></option><option value="project_lead"><?=qltk_t('Chủ nhiệm dự án')?></option><option value="director"><?=qltk_t('Giám đốc Ban')?></option></select></label><div id="assignFields"><label><?=qltk_t('Dự án')?> <select name="project_ids[]" multiple size="4"><?php foreach($projects as $p):?><option value="<?=uh($p['id'])?>"><?=uh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select><span class="muted"><?=qltk_t('Có thể chọn nhiều dự án.')?></span></label><label><?=qltk_t('Bộ môn')?> <select name="discipline_ids[]" multiple size="5"><?php foreach($disciplines as $d):?><option value="<?=uh($d['id'])?>"><?=uh($d['code'].' · '.$d['name'])?></option><?php endforeach?></select><span class="muted"><?=qltk_t('Chọn một hoặc nhiều bộ môn.')?></span></label></div><button type="submit"><?=qltk_t('Gán vai trò')?></button></form></section></div>
<section class="card"><h2><?=qltk_t('Phân công đang hiệu lực')?></h2><div class="scroll"><table><tr><th><?=qltk_t('Người dùng')?></th><th><?=qltk_t('Vai trò')?></th><th><?=qltk_t('Phạm vi')?></th><th></th></tr><?php foreach($roles as $r):?><tr><td><b><?=uh($r['user_name'])?></b><br><?=uh($r['email'])?></td><td><?=uh(['specialist'=>qltk_t('Chuyên viên'),'project_lead'=>qltk_t('Chủ nhiệm dự án'),'director'=>qltk_t('Giám đốc Ban')][$r['role_key']]??$r['role_key'])?></td><td><?= $r['role_key']==='director'?qltk_t('Toàn bộ dự án'): uh(($r['project_code']??'').' · '.($r['project_name']??'').($r['role_key']==='specialist'?' / '.($r['discipline_name']??qltk_t('Chưa gán bộ môn')):'')) ?></td><td><form method="post" onsubmit="return confirm('<?=qltk_t('Ngừng phân công này?')?>')"><input type="hidden" name="csrf" value="<?=uh(ucsrf())?>"><input type="hidden" name="action" value="deactivate_role"><input type="hidden" name="assignment_id" value="<?=uh($r['id'])?>"><button class="secondary" type="submit"><?=qltk_t('Ngừng')?></button></form></td></tr><?php endforeach?><?php if(!$roles):?><tr><td colspan="4" class="muted"><?=qltk_t('Chưa có phân công.')?></td></tr><?php endif?></table></div></section>
<section class="card"><h2><?=qltk_t('Tài khoản hiện có')?></h2><p class="muted"><?=qltk_t('Xóa tài khoản có lịch sử sẽ tự động khóa đăng nhập và ngừng mọi phân công, nhưng vẫn giữ tên người thực hiện trong lịch sử hồ sơ.')?></p><div class="scroll"><table><tr><th><?=qltk_t('Họ tên')?></th><th>Email</th><th><?=qltk_t('Loại tài khoản hệ thống')?></th><th><?=qltk_t('Trạng thái')?></th><th><?=qltk_t('Thao tác')?></th></tr><?php foreach($users as $u):?><tr><td><?=uh($u['name'])?></td><td><?=uh($u['email'])?></td><td><?=uh($u['role']==='admin'?qltk_t('Admin hệ thống'):qltk_t('Thành viên'))?></td><td><?= $u['active']?qltk_t('Đang hoạt động'):qltk_t('Đã khóa / đã xóa') ?></td><td><?php if($isSystemAdmin && $u['role']!=='admin'&&(int)$u['id']!==(int)$_SESSION['uid']):?><details><summary style="color:#9b1c1c;cursor:pointer;font-weight:bold"> <?=qltk_t('Xóa…')?></summary><form method="post" style="min-width:230px;margin-top:8px" onsubmit="return confirm('<?=qltk_t('Xác nhận xóa tài khoản')?> <?=uh($u['name'])?>? <?=qltk_t('Nếu đã có lịch sử, hệ thống chỉ khóa tài khoản để giữ dấu vết.')?>');"><input type="hidden" name="csrf" value="<?=uh(ucsrf())?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?=uh($u['id'])?>"><label><?=qltk_t('Nhập lại email')?> <b><?=uh($u['email'])?></b><input type="email" name="confirm_email" required autocomplete="off" placeholder="<?=qltk_t('Nhập email để xác nhận')?>"></label><button type="submit" style="background:#a52828"><?=qltk_t('Xóa tài khoản')?></button></form></details><?php else:?><span class="muted"><?= $isSystemAdmin?qltk_t('Được bảo vệ'):qltk_t('Chỉ Admin hệ thống') ?></span><?php endif?></td></tr><?php endforeach?></table></div></section></main>
<script>function toggleRoleFields(){var r=document.getElementById('newRole').value;document.getElementById('projectFields').style.display=r==='director'?'none':'block';document.querySelector('#projectFields label:nth-child(2)').style.display=r==='specialist'?'block':'none'}function toggleAssignFields(){var r=document.getElementById('assignRole').value;document.getElementById('assignFields').style.display=r==='director'?'none':'block';document.querySelector('#assignFields label:nth-child(2)').style.display=r==='specialist'?'block':'none'}toggleRoleFields();toggleAssignFields();</script></html>
