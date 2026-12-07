<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit('Chưa cấu hình QLTK.');}
$cfg=require $cfgFile;
require_once __DIR__.'/app_nav.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function cch($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$roleQ=$db->prepare("SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1");$roleQ->execute([$userId]);$roles=$roleQ->fetchAll(PDO::FETCH_COLUMN);
$isLead=in_array('project_lead',$roles,true);
if(!$isAdmin&&!$isLead){http_response_code(403);exit('Chức năng này dành cho Chủ nhiệm Project hoặc Admin.');}
if(empty($_SESSION['consultant_catalog_csrf']))$_SESSION['consultant_catalog_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['consultant_catalog_csrf'];$error='';$notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!hash_equals($csrf,(string)($_POST['csrf']??'')))throw new RuntimeException('Phiên biểu mẫu hết hạn. Hãy tải lại trang.');
  $pid=(int)($_POST['project_id']??0);$code=strtoupper(trim((string)($_POST['consultant_code']??'')));$name=trim((string)($_POST['consultant_name']??''));
  if($pid<1||$code===''||$name==='')throw new RuntimeException('Nhập Project, mã và tên đơn vị TVTK.');
  if(!preg_match('/^[A-Z0-9_-]{2,60}$/',$code))throw new RuntimeException('Mã TVTK chỉ gồm chữ không dấu, số, gạch ngang hoặc gạch dưới (2–60 ký tự).');
  if(strlen($name)>190)throw new RuntimeException('Tên đơn vị TVTK tối đa 190 ký tự.');
  if(!$isAdmin){$q=$db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='project_lead' AND active=1 LIMIT 1");$q->execute([$userId,$pid]);if(!$q->fetchColumn())throw new RuntimeException('Project không thuộc phạm vi Chủ nhiệm được phân công.');}
  $q=$db->prepare('SELECT id FROM project_consultants WHERE project_id=? AND consultant_code=? LIMIT 1');$q->execute([$pid,$code]);
  if($q->fetchColumn())throw new RuntimeException('Mã TVTK này đã tồn tại trong Project.');
  $q=$db->prepare('INSERT INTO project_consultants(project_id,consultant_code,consultant_name,created_by) VALUES(?,?,?,?)');$q->execute([$pid,$code,$name,$userId]);
  header('Location: consultant_catalog.php?project_id='.$pid.'&added=1');exit;
 }catch(Throwable $e){$error=$e->getMessage();}
}
if(isset($_GET['added']))$notice='Đã thêm đơn vị TVTK vào danh mục Project.';
if($isAdmin){$projects=$db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();}
else{$q=$db->prepare("SELECT DISTINCT p.id,p.code,p.name FROM projects p JOIN project_user_roles r ON r.project_id=p.id WHERE r.user_id=? AND r.role_key='project_lead' AND r.active=1 ORDER BY p.name");$q->execute([$userId]);$projects=$q->fetchAll();}
$projectId=(int)($_GET['project_id']??($projects[0]['id']??0));
if($projectId&&!array_filter($projects,static function($p)use($projectId){return (int)$p['id']===$projectId;}))$projectId=0;
$consultants=[];
if($projectId){$q=$db->prepare('SELECT id,consultant_code,consultant_name,active,created_at FROM project_consultants WHERE project_id=? ORDER BY active DESC,consultant_name');$q->execute([$projectId]);$consultants=$q->fetchAll();}
?><!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Danh mục TVTK · QLTK</title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}main{max-width:1050px;margin:22px auto;padding:0 15px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:17px;margin-bottom:14px}label{display:block;font-size:13px;font-weight:700;margin:9px 0}input,select{width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:8px;margin-top:5px;font:14px Arial}button,.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:8px;padding:10px 14px;font-weight:700;text-decoration:none;cursor:pointer}.muted{color:var(--muted);font-size:13px}.notice{background:#edf6ff;padding:11px;border-radius:8px}.error{background:#fff0f0;color:#8e2525;padding:11px;border-radius:8px}.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line)}th{font-size:12px;color:#52657c;background:#f7f9fc}td{font-size:13px}@media(max-width:650px){.grid{grid-template-columns:1fr}table{min-width:520px}.tablewrap{overflow:auto}}
</style></head><body>
<?php qltk_render_app_nav($db,'consultants',(string)($cfg['app_name']??'QLTK')); ?>
<main><h1>Danh mục đơn vị tư vấn thiết kế</h1>
<p class="muted">Danh mục TVTK thuộc từng Project, dùng chung khi Chuyên viên tiếp nhận hồ sơ. Việc khai báo tại đây không thay đổi hồ sơ đã nộp.</p>
<?php if($notice):?><p class="notice"><?=cch($notice)?></p><?php endif?><?php if($error):?><p class="error"><?=cch($error)?></p><?php endif?>
<section class="card"><form method="get"><label>Project<select name="project_id" onchange="this.form.submit()"><option value="">-- Chọn Project --</option><?php foreach($projects as $p):?><option value="<?=cch($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=cch($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label></form>
<?php if($projectId):?><form method="post"><input type="hidden" name="csrf" value="<?=cch($csrf)?>"><input type="hidden" name="project_id" value="<?=cch($projectId)?>"><div class="grid"><label>Mã TVTK<input name="consultant_code" maxlength="60" placeholder="VD: ABC" required></label><label>Tên đơn vị TVTK<input name="consultant_name" maxlength="190" placeholder="Tên công ty tư vấn" required></label><div style="align-self:end"><button type="submit">Thêm đơn vị TVTK</button></div></div></form>
<?php else:?><p class="muted">Chọn Project được phân công để quản lý danh mục.</p><?php endif?></section>
<section class="card"><h2>Danh sách TVTK</h2><div class="tablewrap"><table><tr><th>Mã</th><th>Tên đơn vị</th><th>Trạng thái</th><th>Ngày khai báo</th></tr>
<?php foreach($consultants as $c):?><tr><td><b><?=cch($c['consultant_code'])?></b></td><td><?=cch($c['consultant_name'])?></td><td><?=((int)$c['active']===1)?'Đang sử dụng':'Ngừng sử dụng'?></td><td><?=cch($c['created_at']??'')?></td></tr><?php endforeach?>
<?php if(!$consultants):?><tr><td colspan="4" class="muted">Project chưa có đơn vị TVTK.</td></tr><?php endif?></table></div></section>
<p><a href="upload_compose.php?project_id=<?=cch($projectId)?>">← Quay lại tiếp nhận hồ sơ</a></p>
</main></body></html>