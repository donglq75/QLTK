<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
if(empty($_SESSION['uid'])){header('Location: index.php');exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Chưa cấu hình QLTK.'));}
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
require_once __DIR__.'/app_nav.php';
$roles=qltk_nav_roles($db);
if(!$roles['admin']&&!$roles['project_lead']){http_response_code(403);exit(qltk_t('Chỉ Chủ nhiệm được phân công Project hoặc Admin hệ thống được xem trang này.'));}
if($roles['admin']){
 $q=$db->query("SELECT p.id,p.code,p.name,p.project_type,p.status,
  (SELECT s.imported_at FROM project_schedules s WHERE s.project_id=p.id ORDER BY s.imported_at DESC,s.id DESC LIMIT 1) latest_import,
  (SELECT COUNT(*) FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE s.project_id=p.id) task_count,
  (SELECT COUNT(*) FROM project_stages st WHERE st.project_id=p.id AND st.active=1) stage_count,
  (SELECT COUNT(*) FROM project_disciplines pd WHERE pd.project_id=p.id) discipline_count
  FROM projects p WHERE p.archived_at IS NULL ORDER BY p.created_at DESC");
 $projects=$q->fetchAll();
}else{
 $q=$db->prepare("SELECT p.id,p.code,p.name,p.project_type,p.status,
  (SELECT s.imported_at FROM project_schedules s WHERE s.project_id=p.id ORDER BY s.imported_at DESC,s.id DESC LIMIT 1) latest_import,
  (SELECT COUNT(*) FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE s.project_id=p.id) task_count,
  (SELECT COUNT(*) FROM project_stages st WHERE st.project_id=p.id AND st.active=1) stage_count,
  (SELECT COUNT(*) FROM project_disciplines pd WHERE pd.project_id=p.id) discipline_count
  FROM projects p JOIN project_user_roles r ON r.project_id=p.id
  WHERE r.user_id=? AND r.role_key='project_lead' AND r.active=1 AND p.archived_at IS NULL
  GROUP BY p.id ORDER BY p.name");
 $q->execute([(int)$_SESSION['uid']]);$projects=$q->fetchAll();
}
function pwh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
?><!doctype html><html lang="<?= qltk_language()==="zh"?"zh-CN":qltk_language() ?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Project của tôi · QLTK')?></title>
<style>
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}
*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}
main{max-width:1200px;margin:24px auto;padding:0 16px}h1{margin:0 0 8px}.muted{color:var(--muted)}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(290px,1fr));gap:14px;margin-top:20px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;box-shadow:0 2px 10px rgba(24,48,78,.04)}
.card h2{font-size:18px;margin:0 0 5px}.code{color:var(--blue);font-size:12px;font-weight:bold;letter-spacing:.04em}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:16px 0}
.stat{background:#f5f8fc;border-radius:9px;padding:10px}.stat strong{display:block;font-size:20px}.stat span{font-size:11px;color:var(--muted)}
.actions{display:flex;gap:8px;flex-wrap:wrap}.btn{display:inline-block;padding:10px 12px;border-radius:8px;text-decoration:none;background:var(--blue);color:#fff;font-weight:bold;font-size:13px}.btn.secondary{background:#edf3fa;color:var(--blue)}
.empty{background:#fff;border:1px dashed #bdc9d8;border-radius:12px;padding:28px;text-align:center;color:var(--muted)}
@media(max-width:500px){main{margin:18px auto}.card{padding:15px}}
</style>
<?php qltk_render_app_nav($db,'workspace',(string)($cfg['app_name']??'QLTK')); ?>
<main>
<h1><?= pwh(qltk_t('Project được phân công')) ?></h1>
<p class="muted"><?= pwh(qltk_t('Mỗi Project là không gian làm việc riêng. Cấu trúc khu vực, công trình, giai đoạn và bộ môn được hình thành từ MPP đã nhập và các ánh xạ được xác nhận.')) ?></p>
<?php if($projects):?><div class="cards">
<?php foreach($projects as $p):?><section class="card">
<div class="code"><?=pwh($p['code'])?></div><h2><?=pwh($p['name'])?></h2><p class="muted"><?=pwh(qltk_t($p['project_type']?:'Dự án thiết kế'))?> · <?=pwh($p['status'])?></p>
<div class="stats">
<div class="stat"><strong><?=number_format((int)$p['task_count'])?></strong><span><?= pwh(qltk_t('Đầu việc MPP')) ?></span></div>
<div class="stat"><strong><?=number_format((int)$p['stage_count'])?></strong><span><?= pwh(qltk_t('Giai đoạn')) ?></span></div>
<div class="stat"><strong><?=number_format((int)$p['discipline_count'])?></strong><span><?= pwh(qltk_t('Bộ môn')) ?></span></div>
</div>
<p class="muted"><?=qltk_t('Lần nhập MPP gần nhất:')?> <b><?=!empty($p['latest_import'])?pwh(date('d/m/Y H:i',strtotime($p['latest_import']))):'Chưa nhập'?></b></p>
<div class="actions"><a class="btn" href="schedule.php?project_id=<?=pwh($p['id'])?>"><?= pwh(qltk_t('Tiến độ MPP')) ?></a><a class="btn secondary" href="project_structure.php?project_id=<?=pwh($p['id'])?>"><?= pwh(qltk_t('Cấu trúc WBS')) ?></a></div>
</section><?php endforeach?>
</div><?php else:?><div class="empty"><?= pwh(qltk_t('Tài khoản chưa được phân công làm Chủ nhiệm dự án nào.')) ?></div><?php endif?>
</main></html>
