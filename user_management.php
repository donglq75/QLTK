<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }
if (($_SESSION['role'] ?? '') !== 'admin') { http_response_code(403); exit('Chỉ quản trị viên hệ thống được quản lý tài khoản.'); }
$cfgFile=__DIR__.'/config.php';
if (!is_file($cfgFile)) { http_response_code(503); exit('Chưa cấu hình QLTK.'); }
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function uh($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function ucsrf(): string { if(empty($_SESSION['user_admin_csrf'])) $_SESSION['user_admin_csrf']=bin2hex(random_bytes(32)); return $_SESSION['user_admin_csrf']; }
$error=''; $notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals((string)($_SESSION['user_admin_csrf']??''),(string)($_POST['csrf']??''))) throw new RuntimeException('Phiên biểu mẫu hết hạn. Hãy tải lại trang.');
  // Serialize role assignments made through this admin screen. This protects the
  // single global Director and one-project-per-Lead rules from concurrent submits.
  $db->beginTransaction();
  $adminLock=$db->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND active=1 FOR UPDATE");
  $adminLock->execute([(int)$_SESSION['uid']]);
  if(!$adminLock->fetchColumn()) throw new RuntimeException('Phiên Admin không còn hiệu lực.');
  $action=(string)($_POST['action']??'');
  if($action==='create_user'){
   $name=trim((string)($_POST['name']??'')); $email=strtolower(trim((string)($_POST['email']??''))); $password=(string)($_POST['password']??'');
   if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12) throw new RuntimeException('Nhập tên, email hợp lệ và mật khẩu tối thiểu 12 ký tự.');
   $role=(string)($_POST['role_key']??'specialist');
   if(!in_array($role,['specialist','project_lead','director'],true)) throw new RuntimeException('Vai trò không hợp lệ.');
   $projectId=(int)($_POST['project_id']??0); $disciplineId=(int)($_POST['discipline_id']??0);
   if($role==='director'){
    $existingDirector=$db->query("SELECT user_id FROM project_user_roles WHERE role_key='director' AND active=1 LIMIT 1")->fetchColumn();
    if($existingDirector) throw new RuntimeException('QLTK chỉ cấu hình một Giám đốc Ban. Hãy gán vai trò cho tài khoản Giám đốc hiện có.');
    $projectId=0;$disciplineId=0;
   } elseif($role==='project_lead'){
    if($projectId<1) throw new RuntimeException('Chủ nhiệm phải được gán một dự án.');
    $disciplineId=0;
   } elseif($projectId<1||$disciplineId<1) throw new RuntimeException('Chuyên viên phải được gán dự án và bộ môn.');
   if($role==='specialist'){$check=$db->prepare('SELECT COUNT(*) FROM project_disciplines WHERE project_id=? AND discipline_id=?');$check->execute([$projectId,$disciplineId]);if(!(int)$check->fetchColumn())throw new RuntimeException('Bộ môn này chưa được kích hoạt trong dự án.');}
   $q=$db->prepare("INSERT INTO users(name,email,password_hash,role,active) VALUES(?,?,?,'member',1)");
   $q->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]);
   $userId=(int)$db->lastInsertId();
   $q=$db->prepare('INSERT INTO project_user_roles(user_id,project_id,role_key,discipline_id) VALUES(?,?,?,?)');
   $q->execute([$userId,$projectId?:null,$role,$disciplineId?:null]);
   $notice='Đã tạo tài khoản và gán vai trò. Tài khoản Admin hiện hữu được giữ nguyên.';
  } elseif($action==='assign_role'){
   $userId=(int)($_POST['user_id']??0); $role=(string)($_POST['role_key']??''); $projectId=(int)($_POST['project_id']??0); $disciplineId=(int)($_POST['discipline_id']??0);
   if($userId<1||!in_array($role,['specialist','project_lead','director'],true)) throw new RuntimeException('Thông tin gán vai trò không hợp lệ.');
   if($role==='director'){
    $existingDirector=$db->prepare("SELECT user_id FROM project_user_roles WHERE role_key='director' AND active=1 LIMIT 1");$existingDirector->execute();$directorUser=(int)$existingDirector->fetchColumn();
    if($directorUser && $directorUser!==$userId) throw new RuntimeException('QLTK chỉ cấu hình một Giám đốc Ban.');
    $projectId=0;$disciplineId=0;
   } elseif($role==='project_lead'){
    if($projectId<1) throw new RuntimeException('Chủ nhiệm phải được gán một dự án.');
    $existingLead=$db->prepare("SELECT project_id FROM project_user_roles WHERE user_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$existingLead->execute([$userId]);$leadProject=(int)$existingLead->fetchColumn();
    if($leadProject && $leadProject!==$projectId) throw new RuntimeException('Mỗi chủ nhiệm chỉ được phân công một dự án.');
    $disciplineId=0;
   } elseif($projectId<1||$disciplineId<1) throw new RuntimeException('Chuyên viên phải được gán dự án và bộ môn.');
   $systemUser=$db->prepare('SELECT role FROM users WHERE id=? AND active=1');$systemUser->execute([$userId]);$systemRole=$systemUser->fetchColumn();
   if($systemRole===false)throw new RuntimeException('Không tìm thấy tài khoản đang hoạt động.');
   if($systemRole==='admin')throw new RuntimeException('Tài khoản Admin hệ thống được giữ riêng, không gán làm Chủ nhiệm hoặc Giám đốc.');
   if($role==='specialist'){$check=$db->prepare('SELECT COUNT(*) FROM project_disciplines WHERE project_id=? AND discipline_id=?');$check->execute([$projectId,$disciplineId]);if(!(int)$check->fetchColumn())throw new RuntimeException('Bộ môn này chưa được kích hoạt trong dự án.');}
   $q=$db->prepare('SELECT id FROM project_user_roles WHERE user_id=? AND role_key=? AND IFNULL(project_id,0)=? AND IFNULL(discipline_id,0)=? AND active=1 LIMIT 1');
   $q->execute([$userId,$role,$projectId,$disciplineId]);
   if(!$q->fetchColumn()){
    $q=$db->prepare('INSERT INTO project_user_roles(user_id,project_id,role_key,discipline_id) VALUES(?,?,?,?)');
    $q->execute([$userId,$projectId?:null,$role,$disciplineId?:null]);
   }
   $notice='Đã cập nhật phân công vai trò.';
  } elseif($action==='deactivate_role'){
   $id=(int)($_POST['assignment_id']??0);
   $db->prepare('UPDATE project_user_roles SET active=0 WHERE id=?')->execute([$id]);
   $notice='Đã ngừng phân công vai trò; tài khoản không bị xóa.';
  }
  if($db->inTransaction())$db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?'Không lưu được. Có thể email đã tồn tại hoặc migration v7 chưa được chạy.':$e->getMessage();}
}
$users=$db->query('SELECT id,name,email,role,active FROM users ORDER BY active DESC,name')->fetchAll();
$projects=$db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();
$disciplines=$db->query('SELECT id,code,name FROM disciplines WHERE active=1 ORDER BY sort_order,name')->fetchAll();
$roles=$db->query("SELECT r.*,u.name user_name,u.email,p.code project_code,p.name project_name,d.code discipline_code,d.name discipline_name FROM project_user_roles r JOIN users u ON u.id=r.user_id LEFT JOIN projects p ON p.id=r.project_id LEFT JOIN disciplines d ON d.id=r.discipline_id WHERE r.active=1 ORDER BY u.name,r.role_key,p.name,d.name")->fetchAll();
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tài khoản & phân quyền · QLTK</title>
<style>:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}main{max-width:1150px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px}.cols{display:grid;grid-template-columns:1fr 1fr;gap:14px}label{display:block;font-size:13px;font-weight:bold;margin:10px 0;color:#455971}input,select{width:100%;padding:10px;margin-top:5px;border:1px solid #cbd6e3;border-radius:7px;background:#fff;color:var(--ink)}button,.btn{background:var(--blue);color:white;border:0;border-radius:7px;padding:10px 14px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.secondary{background:#eef4fb;color:var(--blue)}.muted{color:var(--muted)}.notice{background:#eef6ff;border:1px solid #d2e4fa;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:11px;border-radius:8px}.scroll{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;color:#52657c;background:#f7f9fc}td{font-size:13px}@media(max-width:750px){.cols{grid-template-columns:1fr}}</style>
<header><b>QLTK · Tài khoản & phân quyền</b>　<a href="index.php">Trở về QLTK</a></header><main><h1>Tài khoản và phân công</h1><p class="muted">Admin hệ thống vẫn là vai trò riêng. Chuyên viên được gán theo dự án/bộ môn; Chủ nhiệm theo một dự án; Giám đốc Ban là vai trò toàn cục.</p>
<?php if($notice):?><p class="notice"><?=uh($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=uh($error)?></p><?php endif?>
<div class="cols"><section class="card"><h2>Tạo tài khoản và phân vai</h2><form method="post"><input type="hidden" name="csrf" value="<?=uh(ucsrf())?>"><input type="hidden" name="action" value="create_user">
<label>Họ tên<input name="name" required></label><label>Email<input type="email" name="email" required></label><label>Mật khẩu tạm thời (tối thiểu 12 ký tự)<input type="password" name="password" minlength="12" required></label>
<label>Vai trò<select name="role_key" id="newRole" onchange="toggleRoleFields()"><option value="specialist">Chuyên viên</option><option value="project_lead">Chủ nhiệm dự án</option><option value="director">Giám đốc Ban (toàn bộ dự án)</option></select></label>
<div id="projectFields"><label>Dự án<select name="project_id"><option value="0">-- Chọn dự án --</option><?php foreach($projects as $p):?><option value="<?=uh($p['id'])?>"><?=uh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label><label>Bộ môn<select name="discipline_id"><option value="0">-- Chọn bộ môn --</option><?php foreach($disciplines as $d):?><option value="<?=uh($d['id'])?>"><?=uh($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></label></div><button type="submit">Tạo tài khoản</button></form></section>
<section class="card"><h2>Gán thêm vai trò</h2><form method="post"><input type="hidden" name="csrf" value="<?=uh(ucsrf())?>"><input type="hidden" name="action" value="assign_role">
<label>Tài khoản<select name="user_id" required><option value="">-- Chọn tài khoản --</option><?php foreach($users as $u):?><option value="<?=uh($u['id'])?>"><?=uh($u['name'].' · '.$u['email'])?></option><?php endforeach?></select></label>
<label>Vai trò<select name="role_key" id="assignRole" onchange="toggleAssignFields()"><option value="specialist">Chuyên viên</option><option value="project_lead">Chủ nhiệm dự án</option><option value="director">Giám đốc Ban</option></select></label><div id="assignFields"><label>Dự án<select name="project_id"><option value="0">-- Chọn dự án --</option><?php foreach($projects as $p):?><option value="<?=uh($p['id'])?>"><?=uh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label><label>Bộ môn<select name="discipline_id"><option value="0">-- Chọn bộ môn --</option><?php foreach($disciplines as $d):?><option value="<?=uh($d['id'])?>"><?=uh($d['code'].' · '.$d['name'])?></option><?php endforeach?></select></label></div><button type="submit">Gán vai trò</button></form></section></div>
<section class="card"><h2>Phân công đang hiệu lực</h2><div class="scroll"><table><tr><th>Người dùng</th><th>Vai trò</th><th>Phạm vi</th><th></th></tr><?php foreach($roles as $r):?><tr><td><b><?=uh($r['user_name'])?></b><br><?=uh($r['email'])?></td><td><?=uh(['specialist'=>'Chuyên viên','project_lead'=>'Chủ nhiệm dự án','director'=>'Giám đốc Ban'][$r['role_key']]??$r['role_key'])?></td><td><?= $r['role_key']==='director'?'Toàn bộ dự án':uh(($r['project_code']??'').' · '.($r['project_name']??'').($r['role_key']==='specialist'?' / '.($r['discipline_name']??'Chưa gán bộ môn'):'')) ?></td><td><form method="post" onsubmit="return confirm('Ngừng phân công này?')"><input type="hidden" name="csrf" value="<?=uh(ucsrf())?>"><input type="hidden" name="action" value="deactivate_role"><input type="hidden" name="assignment_id" value="<?=uh($r['id'])?>"><button class="secondary" type="submit">Ngừng</button></form></td></tr><?php endforeach?><?php if(!$roles):?><tr><td colspan="4" class="muted">Chưa có phân công.</td></tr><?php endif?></table></div></section>
<section class="card"><h2>Tài khoản hiện có</h2><div class="scroll"><table><tr><th>Họ tên</th><th>Email</th><th>Loại tài khoản hệ thống</th><th>Trạng thái</th></tr><?php foreach($users as $u):?><tr><td><?=uh($u['name'])?></td><td><?=uh($u['email'])?></td><td><?=uh($u['role']==='admin'?'Admin hệ thống':'Thành viên')?></td><td><?= $u['active']?'Đang hoạt động':'Đã khóa' ?></td></tr><?php endforeach?></table></div></section></main>
<script>function toggleRoleFields(){var r=document.getElementById('newRole').value;document.getElementById('projectFields').style.display=r==='director'?'none':'block';document.querySelector('#projectFields label:nth-child(2)').style.display=r==='specialist'?'block':'none'}function toggleAssignFields(){var r=document.getElementById('assignRole').value;document.getElementById('assignFields').style.display=r==='director'?'none':'block';document.querySelector('#assignFields label:nth-child(2)').style.display=r==='specialist'?'block':'none'}toggleRoleFields();toggleAssignFields();</script></html>
