<?php
declare(strict_types=1);

$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
require_once __DIR__.'/qltk_i18n.php';

if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }
$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) { http_response_code(503); exit(qltk_t('Chưa cấu hình QLTK.')); }
$cfg = require $cfgFile;
$db = new PDO(
    'mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',
    $cfg['db_user'],
    $cfg['db_pass'],
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]
);
require_once __DIR__.'/app_nav.php';
require_once __DIR__.'/project_notifications_lib.php';

function rphx($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

$userId = (int)$_SESSION['uid'];
$isAdmin = (($_SESSION['role'] ?? '') === 'admin');
$roleQ = $db->prepare('SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1');
$roleQ->execute([$userId]);
$roles = array_map('strval', $roleQ->fetchAll(PDO::FETCH_COLUMN));
$isDirector = in_array('director', $roles, true);
$isLead = in_array('project_lead', $roles, true);
$isSpecialist = in_array('specialist', $roles, true);
$releaseVisibilityScope = '';
$releaseVisibilityParams = [];
if (!$isAdmin && !$isDirector && !$isLead && $isSpecialist) {
    $releaseVisibilityScope = " AND (
        EXISTS(SELECT 1 FROM project_user_roles issuer_role
            WHERE issuer_role.user_id=? AND issuer_role.project_id=rp.project_id
              AND issuer_role.role_key='specialist' AND issuer_role.discipline_id=rp.issuing_discipline_id
              AND issuer_role.active=1)
        OR EXISTS(SELECT 1 FROM design_release_recipients rr
            JOIN project_user_roles recipient_role ON recipient_role.discipline_id=rr.discipline_id
            WHERE rr.package_id=rp.id AND rr.recipient_kind='discipline'
              AND recipient_role.project_id=rp.project_id AND recipient_role.user_id=?
              AND recipient_role.role_key='specialist' AND recipient_role.active=1
              AND rp.purpose='coordination_internal')
    )";
    $releaseVisibilityParams = [$userId, $userId];
}

if (!$isAdmin && !$isDirector && !in_array('project_lead', $roles, true) && !in_array('specialist', $roles, true)) {
    http_response_code(403);
    exit(qltk_t('Tài khoản chưa được phân công quyền xem sản phẩm phát hành.'));
}

$projectId = (int)($_GET['project_id'] ?? 0);
$packageId = (int)($_GET['package_id'] ?? 0);

if ($isAdmin || $isDirector) {
    $projects = $db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();
} else {
    $q = $db->prepare("SELECT DISTINCT p.id,p.code,p.name
        FROM projects p JOIN project_user_roles r ON r.project_id=p.id
        WHERE r.user_id=? AND r.active=1 AND r.role_key IN ('project_lead','specialist') AND p.archived_at IS NULL
        ORDER BY p.name");
    $q->execute([$userId]);
    $projects = $q->fetchAll();
}
if (!$projectId && $projects) $projectId = (int)$projects[0]['id'];
$allowedProjectIds = array_map(static function($p){ return (int)$p['id']; }, $projects);
if ($projectId && !in_array($projectId, $allowedProjectIds, true)) {
    http_response_code(403);
    exit(qltk_t('Project không thuộc phạm vi phân công của tài khoản.'));
}

$selectedProject = null;
foreach ($projects as $p) if ((int)$p['id'] === $projectId) $selectedProject = $p;

$products = [];
$product = null;
$items = [];
$recipients = [];
$references = [];
$events = [];

if ($projectId) {
    $q = $db->prepare("SELECT rp.id,rp.package_code,rp.title,rp.purpose,rp.purpose_detail,
            rp.design_stage,rp.scope_description,rp.basis_notes,rp.implementation_status,
            rp.recipient_name,rp.released_at,rp.release_note,rp.created_at,
            d.name AS issuing_discipline,p.code AS project_code,p.name AS project_name,
            u.name AS released_by_name,
            CONCAT(COALESCE(a.code,''),' · ',COALESCE(a.name,'')) AS area_label,
            CONCAT(COALESCE(b.code,''),' · ',COALESCE(b.name,'')) AS building_label,
            CONCAT(COALESCE(s.stage_code,''),' · ',COALESCE(s.stage_name,'')) AS wbs_stage_label
        FROM design_release_packages rp
        JOIN disciplines d ON d.id=rp.issuing_discipline_id
        JOIN projects p ON p.id=rp.project_id
        LEFT JOIN users u ON u.id=rp.released_by
        LEFT JOIN project_areas a ON a.id=rp.project_area_id
        LEFT JOIN project_buildings b ON b.id=rp.project_building_id
        LEFT JOIN project_stages s ON s.id=rp.project_stage_id
        WHERE rp.project_id=? AND rp.status='released'{$releaseVisibilityScope}
        ORDER BY rp.released_at DESC,rp.id DESC");
    $q->execute(array_merge([$projectId], $releaseVisibilityParams));
    $products = $q->fetchAll();

    if ($packageId) {
        $q = $db->prepare("SELECT rp.*,d.name AS issuing_discipline,p.code AS project_code,p.name AS project_name,
                u.name AS released_by_name,
                CONCAT(COALESCE(a.code,''),' · ',COALESCE(a.name,'')) AS area_label,
                CONCAT(COALESCE(b.code,''),' · ',COALESCE(b.name,'')) AS building_label,
                CONCAT(COALESCE(s.stage_code,''),' · ',COALESCE(s.stage_name,'')) AS wbs_stage_label
            FROM design_release_packages rp
            JOIN disciplines d ON d.id=rp.issuing_discipline_id
            JOIN projects p ON p.id=rp.project_id
            LEFT JOIN users u ON u.id=rp.released_by
            LEFT JOIN project_areas a ON a.id=rp.project_area_id
            LEFT JOIN project_buildings b ON b.id=rp.project_building_id
            LEFT JOIN project_stages s ON s.id=rp.project_stage_id
            WHERE rp.id=? AND rp.project_id=? AND rp.status='released'{$releaseVisibilityScope} LIMIT 1");
        $q->execute(array_merge([$packageId,$projectId], $releaseVisibilityParams));
        $product = $q->fetch() ?: null;
        if ($product) {
            $q = $db->prepare('SELECT * FROM design_release_package_items WHERE package_id=? ORDER BY id');
            $q->execute([$packageId]);
            $items = $q->fetchAll();

            $q = $db->prepare('SELECT r.*,d.name AS discipline_name
                FROM design_release_recipients r
                LEFT JOIN disciplines d ON d.id=r.discipline_id
                WHERE r.package_id=? ORDER BY r.id');
            $q->execute([$packageId]);
            $recipients = $q->fetchAll();

            $q = $db->prepare('SELECT * FROM design_release_package_references WHERE package_id=? ORDER BY id');
            $q->execute([$packageId]);
            $references = $q->fetchAll();

            // A first open by an assigned recipient specialist is an individual receipt acknowledgement.
            // Keep the released package immutable; only record this user's first-open receipt.
            if ($product['purpose'] === 'coordination_internal' && $isSpecialist) {
                $recipientCheck = $db->prepare("SELECT d.name
                    FROM design_release_recipients rr
                    JOIN disciplines d ON d.id=rr.discipline_id
                    JOIN project_user_roles r ON r.discipline_id=rr.discipline_id
                    WHERE rr.package_id=? AND rr.recipient_kind='discipline'
                      AND r.project_id=? AND r.user_id=? AND r.role_key='specialist' AND r.active=1
                    LIMIT 1");
                $recipientCheck->execute([$packageId, $projectId, $userId]);
                $recipientDisciplineName = $recipientCheck->fetchColumn();
                if ($recipientDisciplineName !== false) {
                    try {
                        $db->beginTransaction();
                        $readInsert = $db->prepare("INSERT IGNORE INTO design_release_recipient_reads(package_id,user_id,first_opened_at)
                            VALUES(?,?,NOW())");
                        $readInsert->execute([$packageId, $userId]);
                        if ($readInsert->rowCount() > 0) {
                            $readerName = (string)($_SESSION['name'] ?? qltk_t('Chuyên viên'));
                            $eventDetails = $readerName.' · '.$recipientDisciplineName.' '.qltk_t('đã mở gói phối hợp lần đầu.');
                            $eventInsert = $db->prepare("INSERT INTO design_release_package_events
                                (package_id,event_key,from_status,to_status,actor_id,details)
                                VALUES(?,'recipient_opened','released','released',?,?)");
                            $eventInsert->execute([$packageId, $userId, $eventDetails]);

                            $originUsers = [(int)($product['submitted_by'] ?? 0)];
                            $leadUsersQ = $db->prepare("SELECT user_id FROM project_user_roles
                                WHERE project_id=? AND role_key='project_lead' AND active=1");
                            $leadUsersQ->execute([$projectId]);
                            $originUsers = array_merge($originUsers, array_map('intval', $leadUsersQ->fetchAll(PDO::FETCH_COLUMN)));
                            $originUsers = array_values(array_unique(array_filter($originUsers, static function($id) use ($userId) {
                                return $id > 0 && $id !== $userId;
                            })));
                            qltk_create_project_notifications(
                                $db,
                                $projectId,
                                'coordination_release',
                                qltk_t('Đã tiếp nhận gói phối hợp: ').$product['package_code'],
                                $eventDetails.' '.qltk_t('Gói').' '.$product['package_code'].' · '.$product['title'].'.',
                                'released_products.php?project_id='.$projectId.'&package_id='.$packageId,
                                $originUsers,
                                'release_package_recipient_read',
                                $packageId
                            );
                        }
                        $db->commit();
                    } catch (Throwable $receiptError) {
                        if ($db->inTransaction()) $db->rollBack();
                        error_log('[QLTK_RELEASE_RECIPIENT_READ] '.$receiptError->getMessage());
                    }
                }
            }

            $q = $db->prepare('SELECT e.*,u.name AS actor_name
                FROM design_release_package_events e
                LEFT JOIN users u ON u.id=e.actor_id
                WHERE e.package_id=? ORDER BY e.created_at,e.id');
            $q->execute([$packageId]);
            $events = $q->fetchAll();
        } else {
            $packageId = 0;
        }
    }
}

$purposeLabels = [
    'coordination_internal'=>qltk_t('Phối hợp giữa các bộ môn trong Ban'),
    'coordination_external'=>qltk_t('Phối hợp với Ban/đơn vị khác'),
    'tender'=>qltk_t('Phục vụ chào thầu'),
    'legal'=>qltk_t('Phục vụ thủ tục pháp lý'),
    'construction'=>qltk_t('Phát hành thi công')
];
$implementationLabels = [
    'not_issued'=>qltk_t('Chưa triển khai'),
    'tendering'=>qltk_t('Đang mời thầu'),
    'tendered'=>qltk_t('Đã đấu thầu'),
    'contracted'=>qltk_t('Đã ký hợp đồng'),
    'under_construction'=>qltk_t('Đang thi công'),
    'completed'=>qltk_t('Đã hoàn thành')
];
?><!doctype html>
<html lang="<?=rphx(qltk_language())?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=qltk_t('Sản phẩm phát hành · QLTK')?></title>
<style>
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}
*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}
main{max-width:1280px;margin:22px auto;padding:0 16px}h1{margin:0 0 8px}h2{font-size:18px;margin:0 0 12px}h3{font-size:15px;margin:20px 0 9px}
.muted{color:var(--muted)}.small{font-size:12px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:16px;margin:14px 0}
.row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.row .grow{flex:1;min-width:220px}
select{width:100%;padding:11px;border:1px solid #cbd6e3;border-radius:8px;background:#fff;color:var(--ink);font:14px Arial}
.btn{display:inline-block;padding:10px 13px;border-radius:8px;background:var(--blue);color:#fff;text-decoration:none;font-weight:bold;font-size:13px}
.btn.secondary{background:#edf3fa;color:var(--blue)}
.layout{display:grid;grid-template-columns:340px minmax(0,1fr);gap:15px;align-items:start}
.product-link{display:block;padding:12px;border:1px solid var(--line);border-radius:9px;margin:8px 0;text-decoration:none;color:var(--ink);background:#fff}
.product-link.active{border-color:#7ba8df;background:#f1f6fd}
.code{font-weight:bold;color:var(--blue);font-size:12px}.tag{display:inline-block;padding:4px 8px;border-radius:20px;background:#edf3fa;color:#31577f;font-size:11px;font-weight:bold}
.meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:14px 0}
.meta div{padding:10px;background:#f6f8fb;border-radius:8px}.meta span{display:block;color:var(--muted);font-size:11px;margin-bottom:4px}
.item{padding:12px;border:1px solid var(--line);border-radius:9px;margin:9px 0}
.table{width:100%;border-collapse:collapse}.table td,.table th{text-align:left;padding:8px;border-bottom:1px solid var(--line);vertical-align:top}.table th{font-size:12px;color:var(--muted)}
.notice{padding:12px;border:1px solid #d6e5f5;background:#f3f8fe;border-radius:9px;margin:12px 0}
.empty{padding:25px;text-align:center;color:var(--muted);border:1px dashed #bdc9d8;border-radius:10px;background:#fff}
@media(max-width:850px){.layout{grid-template-columns:1fr}}@media(max-width:560px){main{padding:0 10px}.meta{grid-template-columns:1fr}.card{padding:13px}}
</style>
</head>
<body>
<?php qltk_render_app_nav($db,'products',(string)($cfg['app_name']??'QLTK')); ?>
<?php qltk_render_release_tabs('products'); ?>
<main>
<h1><?=qltk_t('Sản phẩm phát hành')?></h1>
<p class="muted"><?=qltk_t('Danh mục gồm các gói đã phát hành: gói phối hợp nội bộ do CN phê duyệt và gói phát hành cho đơn vị bên ngoài do GĐB phê duyệt. Nội dung sản phẩm được xem ở chế độ chỉ đọc; trạng thái triển khai thực tế vẫn được theo dõi riêng trong hồ sơ gói.')?></p>
<form class="card" method="get"><div class="row"><div class="grow"><label for="project_id">Project</label><select id="project_id" name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=rphx($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=rphx($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><button class="btn secondary" type="submit"> <?=qltk_t('Mở Project')?></button></div></form>

<?php if(!$projects):?>
<div class="empty"><?=qltk_t('Tài khoản chưa được phân công vào Project nào.')?></div>
<?php elseif(!$selectedProject):?>
<div class="empty"><?=qltk_t('Không tìm thấy Project trong phạm vi được phân công.')?></div>
<?php else:?>
<div class="layout">
<aside class="card">
<h2><?=qltk_t('Sản phẩm đã phát hành')?></h2>
<?php foreach($products as $p):?>
<a class="product-link <?=$packageId===(int)$p['id']?'active':''?>" href="released_products.php?project_id=<?=$projectId?>&package_id=<?=$p['id']?>">
<span class="code"><?=rphx($p['package_code'])?></span>
<div><b><?=rphx($p['title'])?></b></div>
<div class="small muted"><?=rphx($p['issuing_discipline'])?> · <?=rphx($p['design_stage']?:qltk_t('Chưa khai báo giai đoạn'))?></div>
<div class="small muted"><?=qltk_t('Phát hành:')?> <?=rphx($p['released_at']?:'')?></div>
</a>
<?php endforeach?>
<?php if(!$products):?><p class="muted"><?=qltk_t('Project chưa có sản phẩm phát hành chính thức.')?></p><?php endif?>
</aside>

<section>
<?php if(!$product):?>
<div class="card"><h2><?=qltk_t('Chọn một sản phẩm')?></h2><p class="muted"><?=qltk_t('Các gói đang lập hoặc đang chờ duyệt không xuất hiện tại đây. Bạn có thể tiếp tục theo dõi chúng trong mục Gói phát hành.')?></p><a class="btn secondary" href="release_packages.php?project_id=<?=$projectId?>"> <?=qltk_t('Mở Gói phát hành')?></a></div>
<?php else:?>
<div class="card">
<div class="row"><div class="grow"><span class="tag"> <?=qltk_t('ĐÃ PHÁT HÀNH · CHỈ ĐỌC')?></span><h2 style="margin:10px 0 4px"><?=rphx($product['package_code'].' · '.$product['title'])?></h2><div class="small muted"><?=rphx($product['project_code'].' · '.$product['project_name'])?></div></div><a class="btn secondary" href="release_packages.php?project_id=<?=$projectId?>&package_id=<?=$packageId?>"> <?=qltk_t('Xem hồ sơ xử lý')?></a></div>
<div class="meta">
<div><span><?=qltk_t('Bộ môn phát hành')?></span><b><?=rphx($product['issuing_discipline'])?></b></div>
<div><span><?=qltk_t('Mục đích')?></span><b><?=rphx($purposeLabels[$product['purpose']]??$product['purpose'])?></b></div>
<div><span><?=qltk_t('Giai đoạn thiết kế')?></span><b><?=rphx($product['design_stage']?:qltk_t('Chưa khai báo'))?></b></div>
<div><span><?=qltk_t('Ngày phát hành')?></span><b><?=rphx($product['released_at']?:'')?></b></div>
<div><span><?=qltk_t('Người duyệt cuối / phát hành')?></span><b><?=rphx($product['released_by_name']?:'')?></b></div>
<div><span><?=qltk_t('Trạng thái triển khai (theo dõi riêng)')?></span><b><?=rphx($implementationLabels[$product['implementation_status']]??$product['implementation_status'])?></b></div>
<div><span><?=qltk_t('Khu vực')?></span><b><?=rphx($product['area_label']?:qltk_t('Toàn Project'))?></b></div>
<div><span><?=qltk_t('Công trình')?></span><b><?=rphx($product['building_label']?:qltk_t('Không giới hạn'))?></b></div>
<div><span><?=qltk_t('Mốc WBS')?></span><b><?=rphx($product['wbs_stage_label']?:'Không giới hạn')?></b></div>
<div><span><?=qltk_t('Đơn vị nhận khai báo khi lập gói')?></span><b><?=rphx($product['recipient_name']?:qltk_t('Theo danh sách người nhận'))?></b></div>
</div>
<p><b><?=qltk_t('Phạm vi:')?></b><br><?=nl2br(rphx($product['scope_description']?:'Chưa khai báo'))?></p>
<p><b><?=qltk_t('Cơ sở thiết kế:')?></b><br><?=nl2br(rphx($product['basis_notes']?:'Chưa khai báo'))?></p>
<?php if($product['purpose_detail']):?><p><b><?=qltk_t('Ghi chú mục đích:')?></b> <?=rphx($product['purpose_detail'])?></p><?php endif?>
<?php if($product['release_note']):?><p><b><?=qltk_t('Ý kiến khi phát hành:')?></b><br><?=nl2br(rphx($product['release_note']))?></p><?php endif?>
</div>

<div class="card">
<h3 style="margin-top:0"><?=qltk_t('Danh mục hồ sơ thuộc sản phẩm')?> (<?=count($items)?>)</h3>
<?php foreach($items as $it):?>
<div class="item">
<div class="row"><b><?=rphx($it['snapshot_doc_code'].' · '.$it['snapshot_title'])?></b><span class="tag"><?=rphx($it['snapshot_revision'])?></span></div>
<div class="small muted"><?=rphx($it['snapshot_discipline'])?> · <?=rphx($it['snapshot_stage'])?> · <?=rphx($it['snapshot_file_name'])?></div>
<?php if($it['item_note']):?><p class="small"><?=nl2br(rphx($it['item_note']))?></p><?php endif?>
<?php $fileListQ=$db->prepare('SELECT file_role,snapshot_file_name,snapshot_onedrive_url FROM design_release_package_item_files WHERE package_item_id=? ORDER BY FIELD(file_role,\'pdf\',\'cad\',\'other\'),id');$fileListQ->execute([(int)$it['id']]);$linkedFiles=$fileListQ->fetchAll();if(!$linkedFiles):?><span class="small muted"><?=qltk_t('Chưa có liên kết tệp.')?></span><?php else:?><div class="small" style="margin-top:8px"><b><?=qltk_t('Tệp thuộc bản vẽ này:')?></b><?php foreach($linkedFiles as $lf):?><div>↳ <?=rphx(strtoupper($lf['file_role']).' · '.$lf['snapshot_file_name'])?> <?php if($lf['snapshot_onedrive_url']):?><a href="<?=rphx($lf['snapshot_onedrive_url'])?>" target="_blank" rel="noopener"> <?=qltk_t('Mở / tải')?></a><?php endif?></div><?php endforeach?></div><?php endif?>
</div>
<?php endforeach?>
<?php if(!$items):?><p class="muted"><?=qltk_t('Sản phẩm chưa có hồ sơ thành phần.')?></p><?php endif?>
</div>

<?php if($recipients):?><div class="card"><h3 style="margin-top:0"><?=qltk_t('Đơn vị/bộ môn nhận theo hồ sơ phát hành')?></h3><?php foreach($recipients as $r):?><div class="item"><b><?=rphx($r['discipline_name']?:$r['organization_name']?:qltk_t('Chưa xác định'))?></b><?php if($r['recipient_note']):?><div class="small muted"><?=rphx($r['recipient_note'])?></div><?php endif?></div><?php endforeach?></div><?php endif?>

<?php if($references):?><div class="card"><h3 style="margin-top:0"><?=qltk_t('Các sản phẩm phát hành được viện dẫn')?></h3><?php foreach($references as $r):?><div class="item"><b><?=rphx($r['snapshot_package_code'].' · '.$r['snapshot_title'])?></b><div class="small muted"><?=rphx($r['snapshot_discipline'])?> · <?=rphx($r['snapshot_design_stage'])?> · <?=rphx($r['snapshot_released_at'])?></div><?php if($r['relationship_note']):?><div class="small"><?=rphx($r['relationship_note'])?></div><?php endif?></div><?php endforeach?></div><?php endif?>

<div class="card">
<h3 style="margin-top:0"><?=qltk_t('Lịch sử sản phẩm')?></h3>
<table class="table"><thead><tr><th><?=qltk_t('Thời điểm')?></th><th><?=qltk_t('Sự kiện')?></th><th><?=qltk_t('Người thực hiện')?></th><th><?=qltk_t('Chi tiết')?></th></tr></thead><tbody>
<?php $eventLabels=['recipient_opened'=>qltk_t('Bộ môn nhận đã tiếp nhận')]; foreach($events as $ev):?><tr><td class="small"><?=rphx($ev['created_at'])?></td><td><?=rphx($eventLabels[$ev['event_key']]??$ev['event_key'])?></td><td><?=rphx($ev['actor_name']?:'')?></td><td><?=nl2br(rphx($ev['details']?:''))?></td></tr><?php endforeach?>
</tbody></table>
</div>
<div class="notice"><b><?=qltk_t('Lưu ý về tính toàn vẹn:')?></b> This page displays a read-only snapshot of approved documents. PDF and source files are grouped by drawing. To share with external recipients, the Project Lead or Board can create a public link under Release Packages; QLTK generates anonymous OneDrive links for individual files. Independent archival copies and SHA-256 package hashes remain a separate planned enhancement.</div>
<?php endif?>
</section>
</div>
<?php endif?>
</main>
</body></html>
