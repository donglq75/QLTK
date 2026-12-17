<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
require_once __DIR__.'/qltk_i18n.php';

$cfgFile = __DIR__ . '/config.php';
if (!file_exists($cfgFile)) { http_response_code(503); exit(qltk_t('Chưa cấu hình QLTK.')); }
$cfg = require $cfgFile;
try {
    $db = new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
} catch (Throwable $e) { http_response_code(503); exit(qltk_t('Không kết nối được database.')); }

function ch($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function coord_csrf() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }
$isAdmin = (($_SESSION['role'] ?? '') === 'admin');
if (!$isAdmin) { http_response_code(403); exit(qltk_t('Chức năng phối hợp bản vẽ cũ đang được rà soát trong kiến trúc QLTK mới.')); }
$error = '';
$notice = $_SESSION['coord_notice'] ?? '';
unset($_SESSION['coord_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        $error = qltk_t('Phiên biểu mẫu hết hạn; vui lòng tải lại trang.');
    } elseif (!$isAdmin) {
        $error = qltk_t('Tài khoản hiện chỉ có quyền xem.');
    } else {
        $action = (string)($_POST['action'] ?? '');
        $projectId = (int)($_POST['project_id'] ?? 0);
        try {
            $activeProjectQ = $db->prepare('SELECT id FROM projects WHERE id=? AND archived_at IS NULL');
            $activeProjectQ->execute([$projectId]);
            if (!$activeProjectQ->fetchColumn()) throw new RuntimeException(qltk_t('Project không tồn tại hoặc đã được lưu trữ.'));
            if ($action === 'add_link') {
                $sourceId = (int)($_POST['source_document_id'] ?? 0);
                $referenceIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['reference_document_ids'] ?? [])))));
                if ($projectId < 1 || $sourceId < 1 || !$referenceIds) throw new RuntimeException(qltk_t('Hãy chọn bản vẽ phụ thuộc và ít nhất một bản vẽ căn cứ.'));
                if (in_array($sourceId, $referenceIds, true)) throw new RuntimeException(qltk_t('Không thể chọn chính bản vẽ nguồn làm bản vẽ căn cứ.'));
                $q = $db->prepare('SELECT id,current_revision FROM documents WHERE id=? AND project_id=?');
                $q->execute([$sourceId,$projectId]); $source = $q->fetch();
                if (!$source) throw new RuntimeException(qltk_t('Bản vẽ nguồn không thuộc dự án đã chọn.'));
                $sourceRevision = trim((string)($_POST['source_revision'] ?? ''));
                if ($sourceRevision === '') $sourceRevision = (string)$source['current_revision'];
                $ins = $db->prepare('INSERT INTO document_coordination_links(project_id,source_document_id,source_revision,reference_document_id,reference_revision,status,note,created_by) VALUES(?,?,?,?,?,?,?,?)');
                $added = 0; $skipped = 0;
                foreach ($referenceIds as $referenceId) {
                    $q->execute([$referenceId,$projectId]); $reference = $q->fetch();
                    if (!$reference) throw new RuntimeException(qltk_t('Có bản vẽ căn cứ không thuộc dự án đã chọn.'));
                    $referenceRevision = (string)$reference['current_revision'];
                    $dup = $db->prepare('SELECT id FROM document_coordination_links WHERE project_id=? AND source_document_id=? AND source_revision=? AND reference_document_id=? AND reference_revision=? LIMIT 1');
                    $dup->execute([$projectId,$sourceId,$sourceRevision,$referenceId,$referenceRevision]);
                    if ($dup->fetchColumn()) { $skipped++; continue; }
                    $ins->execute([$projectId,$sourceId,$sourceRevision,$referenceId,$referenceRevision,'pending',trim((string)($_POST['note'] ?? '')),(int)$_SESSION['uid']]);
                    $added++;
                }
                if ($added === 0) throw new RuntimeException(qltk_t('Các quan hệ đã chọn đều đã được khai báo ở revision hiện tại.'));
                $_SESSION['coord_notice'] = qltk_t('Đã thêm').' '.$added.' '.qltk_t('quan hệ phối hợp riêng biệt').($skipped ? '; '.qltk_t('bỏ qua').' '.$skipped.' '.qltk_t('quan hệ đã tồn tại') : '').'. '.qltk_t('Mỗi bản vẽ căn cứ có trạng thái rà soát riêng.');
                header('Location: coordination.php?project_id='.$projectId); exit;
            } elseif ($action === 'update_status') {
                $linkId = (int)($_POST['link_id'] ?? 0);
                $status = (string)($_POST['status'] ?? 'pending');
                $allowed = ['pending','confirmed','not_affected','needs_update'];
                if (!in_array($status,$allowed,true)) throw new RuntimeException(qltk_t('Trạng thái không hợp lệ.'));
                $q = $db->prepare('UPDATE document_coordination_links SET status=?,review_note=? WHERE id=? AND project_id=?');
                $q->execute([$status,trim((string)($_POST['review_note'] ?? '')),$linkId,$projectId]);
                if (!$q->rowCount()) {
                    $check = $db->prepare('SELECT id FROM document_coordination_links WHERE id=? AND project_id=?');
                    $check->execute([$linkId,$projectId]);
                    if (!$check->fetchColumn()) throw new RuntimeException(qltk_t('Không tìm thấy quan hệ phối hợp.'));
                }
                $_SESSION['coord_notice'] = qltk_t('Đã cập nhật kết quả rà soát phối hợp.');
                header('Location: coordination.php?project_id='.$projectId); exit;
            }
        } catch (Throwable $e) {
            $error = $e instanceof RuntimeException ? qltk_t($e->getMessage()) : qltk_t('Không lưu được. Kiểm tra dữ liệu và đã chạy migration v4 chưa.');
        }
    }
}

$projects = $db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();
$projectId = (int)($_GET['project_id'] ?? ($projects ? $projects[0]['id'] : 0));
$projectExists = false;
foreach ($projects as $p) if ((int)$p['id'] === $projectId) $projectExists = true;
if (!$projectExists) $projectId = $projects ? (int)$projects[0]['id'] : 0;
$docs = [];
$links = [];
if ($projectId > 0) {
    $q = $db->prepare('SELECT id,doc_code,title,discipline,stage,current_revision,current_status FROM documents WHERE project_id=? ORDER BY discipline,doc_code');
    $q->execute([$projectId]); $docs = $q->fetchAll();
    $q = $db->prepare("SELECT l.*, sd.doc_code source_code,sd.title source_title,sd.discipline source_discipline,sd.current_revision source_current_revision,
        rd.doc_code reference_code,rd.title reference_title,rd.discipline reference_discipline,rd.current_revision reference_current_revision
        FROM document_coordination_links l
        JOIN documents sd ON sd.id=l.source_document_id
        JOIN documents rd ON rd.id=l.reference_document_id
        WHERE l.project_id=? ORDER BY l.updated_at DESC,l.id DESC");
    $q->execute([$projectId]); $links = $q->fetchAll();
}
$statusLabels = ['pending'=>qltk_t('Chờ xác nhận'),'confirmed'=>qltk_t('Đã xác nhận phối hợp'),'not_affected'=>qltk_t('Đã rà soát – không ảnh hưởng'),'needs_update'=>qltk_t('Yêu cầu cập nhật')];
?><!doctype html>
<html lang="<?=ch(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=ch(qltk_t('Phối hợp bản vẽ · QLTK'))?></title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:14px 22px;display:flex;justify-content:space-between;align-items:center}main{max-width:1250px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:16px;box-shadow:0 3px 14px #17375e08}h1{font-size:21px;margin:0}h2{font-size:18px;margin:0 0 12px}h3{font-size:15px}.muted{color:var(--muted);font-size:13px}.cols{display:grid;grid-template-columns:1fr 1fr;gap:14px}label{display:block;font-size:13px;font-weight:bold;margin:9px 0;color:var(--ink)}input,select,textarea{display:block;width:100%;padding:10px;border:1px solid #cbd6e3;border-radius:8px;margin-top:5px;font:14px Arial;color:var(--ink);background:#fff}button,.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:8px;padding:10px 15px;font-weight:bold;text-decoration:none;cursor:pointer}.btn.secondary{background:#e9f0f8;color:var(--blue)}.scroll{overflow:auto}table{width:100%;border-collapse:collapse;min-width:850px}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top;font-size:13px}th{background:#f7f9fc}.notice{padding:11px 13px;border-radius:8px;background:#edf5ff;color:#174b85;margin-bottom:12px}.error{padding:11px 13px;background:#fff0f0;color:#9b1c1c;border-radius:8px}.warning{color:#9a5a00;font-weight:bold}.good{color:#187247;font-weight:bold}.statusform{min-width:220px}.statusform button{margin-top:7px}.topnav{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 14px}.topnav a{color:var(--blue);text-decoration:none;padding:8px 10px;background:#fff;border:1px solid var(--line);border-radius:8px}@media(max-width:720px){.cols{grid-template-columns:1fr}header{padding:12px}main{margin:12px auto}.card{padding:13px}}
</style></head><body>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'coordination', (string)($cfg['app_name'] ?? 'QLTK')); ?>
<main>
<div class="topnav"><a href="index.php?page=documents"><?=qltk_t('Danh mục hồ sơ')?></a><a href="index.php?page=approvals"><?=qltk_t('TTr & phát hành')?></a></div>
<?php if ($notice): ?><div class="notice"><?=ch($notice)?></div><?php endif ?>
<?php if ($error): ?><div class="error"><?=ch($error)?></div><?php endif ?>
<section class="card">
<h2><?=qltk_t('Quan hệ phối hợp theo dự án')?></h2>
<form method="get"><label><?=qltk_t('Dự án')?><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=ch($p['id'])?>" <?=((int)$p['id']===$projectId?'selected':'')?>><?=ch($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></label></form>
<p class="muted"><?=qltk_t('Một bản vẽ có thể liên kết với nhiều bản vẽ căn cứ thuộc nhiều bộ môn. Mỗi căn cứ được lưu thành một quan hệ riêng để theo dõi revision và trạng thái rà soát độc lập. QLTK lưu lại revision của cả hai tại thời điểm khai báo. Khi revision của bản vẽ căn cứ thay đổi, hệ thống tự cảnh báo cần rà soát.')?></p>
</section>
<?php if ($isAdmin && $projectId > 0): ?>
<section class="card">
<h2><?=qltk_t('Thêm quan hệ phối hợp')?></h2>
<?php if (count($docs) < 2): ?><p class="muted"><?=qltk_t('Dự án cần có ít nhất hai bản vẽ trong Danh mục hồ sơ trước khi khai báo quan hệ.')?></p><?php else: ?>
<form method="post"><input type="hidden" name="csrf" value="<?=ch(coord_csrf())?>"><input type="hidden" name="action" value="add_link"><input type="hidden" name="project_id" value="<?=ch($projectId)?>">
<div class="cols">
<div><h3><?=qltk_t('Bản vẽ cần phát hành / bản vẽ phụ thuộc')?></h3><label><?=qltk_t('Chọn bản vẽ')?><select name="source_document_id" id="source_doc" required><?php foreach($docs as $d):?><option value="<?=ch($d['id'])?>"><?=ch($d['discipline'].' · '.$d['doc_code'].' · '.$d['title'].' [Rev '.($d['current_revision'] ?: '—').']')?></option><?php endforeach?></select></label><label><?=qltk_t('Revision của bản vẽ này')?><input name="source_revision" placeholder="<?=ch(qltk_t('Để trống sẽ lấy revision hiện tại'))?>"></label></div>
<div><h3><?=qltk_t('Bản vẽ căn cứ phối hợp')?></h3><label><?=qltk_t('Chọn các bản vẽ căn cứ')?> <span class="muted">(<?=qltk_t('có thể chọn nhiều bản vẽ, thuộc nhiều bộ môn')?>)</span><select name="reference_document_ids[]" id="reference_docs" multiple size="9" required><?php $groupedDocs=[]; foreach($docs as $d){$groupedDocs[$d['discipline'] ?: qltk_t('Chưa phân bộ môn')][]=$d;} foreach($groupedDocs as $discipline=>$items):?><optgroup label="<?=ch($discipline)?>"><?php foreach($items as $d):?><option value="<?=ch($d['id'])?>"><?=ch($d['doc_code'].' · '.$d['title'].' [Rev '.($d['current_revision'] ?: '—').']')?></option><?php endforeach?></optgroup><?php endforeach?></select><small class="muted"><?=qltk_t('Giữ Ctrl (Windows) hoặc Cmd (Mac) để chọn nhiều bản vẽ. Trên điện thoại, chạm chọn hoặc bỏ chọn từng mục.')?></small></label><p class="muted"><?=qltk_t('Revision căn cứ được ghi riêng theo revision hiện tại của từng bản vẽ tại thời điểm lưu.')?></p></div>
</div>
<label><?=qltk_t('Nội dung phối hợp / hạng mục liên quan')?><textarea name="note" rows="2" placeholder="<?=ch(qltk_t('VD: vị trí dầm, lỗ mở sàn, cao độ trần, tuyến ống...'))?>"></textarea></label><button><?=qltk_t('Lưu quan hệ phối hợp')?></button>
</form><?php endif ?>
</section>
<?php endif ?>
<section class="card">
<h2><?=qltk_t('Ma trận phối hợp bản vẽ')?> <span class="muted">(<?=count($links)?> <?=qltk_t('quan hệ')?>)</span></h2>
<?php if (!$links): ?><p class="muted"><?=qltk_t('Chưa có quan hệ phối hợp. Hãy thêm quan hệ đầu tiên ở biểu mẫu phía trên.')?></p><?php else: ?>
<div class="scroll"><table><tr><th><?=qltk_t('Bản vẽ phụ thuộc')?></th><th><?=qltk_t('Bản vẽ căn cứ')?></th><th><?=qltk_t('Trạng thái phối hợp')?></th><th><?=qltk_t('Ghi chú')?></th><th><?=qltk_t('Rà soát')?></th></tr>
<?php foreach($links as $l): $stale = (string)$l['reference_current_revision'] !== (string)$l['reference_revision']; ?>
<tr>
<td><b><?=ch($l['source_discipline'].' · '.$l['source_code'])?></b><br><?=ch($l['source_title'])?><br><span class="muted"><?=qltk_t('Revision liên kết')?>: <?=ch($l['source_revision'] ?: '—')?> · <?=qltk_t('Hiện tại')?>: <?=ch($l['source_current_revision'] ?: '—')?></span></td>
<td><b><?=ch($l['reference_discipline'].' · '.$l['reference_code'])?></b><br><?=ch($l['reference_title'])?><br><span class="muted"><?=qltk_t('Revision đã phối hợp')?>: <?=ch($l['reference_revision'] ?: '—')?> · <?=qltk_t('Hiện tại')?>: <?=ch($l['reference_current_revision'] ?: '—')?></span></td>
<td><?php if($stale && $l['status']==='not_affected'): ?><span class="good"><?=qltk_t('Căn cứ đã đổi – đã xác nhận không ảnh hưởng')?></span><?php elseif($stale && $l['status']==='needs_update'): ?><span class="warning"><?=qltk_t('Căn cứ đã đổi – yêu cầu cập nhật')?></span><?php elseif($stale): ?><span class="warning"><?=qltk_t('Căn cứ đã đổi revision – cần rà soát')?></span><?php else: ?><b><?=ch($statusLabels[$l['status']] ?? $l['status'])?></b><?php endif ?></td>
<td><?=nl2br(ch($l['note']))?><?php if($l['review_note']):?><br><span class="muted"><?=qltk_t('Kết quả rà soát')?>: <?=nl2br(ch($l['review_note']))?></span><?php endif?></td>
<td><?php if($isAdmin): ?><form class="statusform" method="post"><input type="hidden" name="csrf" value="<?=ch(coord_csrf())?>"><input type="hidden" name="action" value="update_status"><input type="hidden" name="project_id" value="<?=ch($projectId)?>"><input type="hidden" name="link_id" value="<?=ch($l['id'])?>"><select name="status"><?php foreach($statusLabels as $key=>$label):?><option value="<?=ch($key)?>" <?=($l['status']===$key?'selected':'')?>><?=ch($label)?></option><?php endforeach?></select><input name="review_note" placeholder="<?=ch(qltk_t('Ý kiến xử lý / lý do giữ nguyên'))?>" value="<?=ch($l['review_note'])?>"><button><?=qltk_t('Lưu rà soát')?></button></form><?php else: ?><span class="muted"><?=qltk_t('Chỉ xem')?></span><?php endif ?></td>
</tr><?php endforeach ?>
</table></div><?php endif ?>
</section>
<section class="card"><h2><?=qltk_t('Quy tắc sử dụng trong bản thử nghiệm')?></h2><ul><li><?=qltk_t('Chưa tự động chặn phát hành; cảnh báo hiện tại giúp PM rà soát bằng mắt.')?></li><li><?=qltk_t('Trạng thái “Đã xác nhận” hoặc “Không ảnh hưởng” là xác nhận của người quản lý, không phải kết luận kỹ thuật do hệ thống tự đưa ra.')?></li><li><?=qltk_t('Liên kết ghi nhận theo revision; khi bản vẽ căn cứ tăng revision, liên kết cũ vẫn được giữ để tra cứu và được đánh dấu cần rà soát.')?></li></ul></section>
</main></body></html>