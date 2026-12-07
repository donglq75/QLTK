<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) { http_response_code(503); exit('Chưa cấu hình QLTK.'); }
$cfg = require $cfgFile;
require_once __DIR__ . '/onedrive_lib.php';
require_once __DIR__ . '/notifications_lib.php';
try {
    $db = new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
} catch (Throwable $e) { http_response_code(503); exit('Không kết nối được database QLTK.'); }
function dh($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function dcsrf(): string {
    if (empty($_SESSION['document_library_csrf'])) $_SESSION['document_library_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['document_library_csrf'];
}
if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }
$isSystemAdmin = (($_SESSION['role'] ?? '') === 'admin');
$roleCheck = $db->prepare("SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1");
$roleCheck->execute([(int)$_SESSION['uid']]);
$userRoleKeys = $roleCheck->fetchAll(PDO::FETCH_COLUMN);
if (!$isSystemAdmin && !$userRoleKeys) { http_response_code(403); exit('Tài khoản chưa được phân công vào dự án.'); }
$error = '';
$notice = $_SESSION['document_library_notice'] ?? '';
unset($_SESSION['document_library_notice']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals((string)($_SESSION['document_library_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Phiên biểu mẫu hết hạn. Hãy tải lại trang.');
        }
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'withdraw_submission') {
            $fileId = (int)($_POST['file_id'] ?? 0);
            $reason = trim((string)($_POST['withdraw_reason'] ?? ''));
            if ($fileId < 1 || $reason === '') throw new RuntimeException('Hãy nhập lý do thu hồi hồ sơ.');
            if (mb_strlen($reason, 'UTF-8') > 1000) throw new RuntimeException('Lý do thu hồi tối đa 1.000 ký tự.');

            $db->beginTransaction();
            $lookup = $db->prepare('SELECT document_id FROM document_files WHERE id=?');
            $lookup->execute([$fileId]);
            $withdrawDocumentId = (int)$lookup->fetchColumn();
            if ($withdrawDocumentId < 1) throw new RuntimeException('Không tìm thấy phiên bản hồ sơ cần thu hồi.');
            $lockDoc = $db->prepare('SELECT id FROM documents WHERE id=? FOR UPDATE');
            $lockDoc->execute([$withdrawDocumentId]);
            $lockFile = $db->prepare('SELECT f.*,d.project_id,d.discipline_id,d.doc_code,d.title,p.code project_code,p.name project_name FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id WHERE f.id=? FOR UPDATE');
            $lockFile->execute([$fileId]);
            $file = $lockFile->fetch();
            if (!$file) throw new RuntimeException('Không tìm thấy phiên bản hồ sơ.');
            if ((int)$file['uploaded_by'] !== (int)$_SESSION['uid']) throw new RuntimeException('Chỉ Chuyên viên đã trình hồ sơ này mới được thu hồi.');
            if (!$isSystemAdmin) {
                $permission = $db->prepare("SELECT id FROM project_user_roles WHERE user_id=? AND project_id=? AND role_key='specialist' AND discipline_id=? AND active=1 LIMIT 1");
                $permission->execute([(int)$_SESSION['uid'],(int)$file['project_id'],(int)$file['discipline_id']]);
                if (!$permission->fetchColumn()) throw new RuntimeException('Bạn không còn được phân công vào dự án/bộ môn của hồ sơ này.');
            }
            if ((string)$file['review_status'] !== 'pending_lead') throw new RuntimeException('Chỉ hồ sơ đang Chờ Chủ nhiệm duyệt mới được thu hồi. Hồ sơ đã chuyển cấp hoặc đã có quyết định không thể thu hồi.');
            $db->prepare("UPDATE document_files SET review_status='withdrawn_specialist',review_note=? WHERE id=? AND review_status='pending_lead'")->execute([$reason,$fileId]);
            $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'withdrawn_by_specialist','pending_lead','withdrawn_specialist',?,?)")
                ->execute([$fileId,(int)$_SESSION['uid'],$reason]);
            $db->commit();

            $leadQ = $db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1 AND user_id<>?");
            $leadQ->execute([(int)$file['project_id'],(int)$_SESSION['uid']]);
            $leadIds = array_map('intval',$leadQ->fetchAll(PDO::FETCH_COLUMN));
            if ($leadIds) {
                try {
                    qltk_notify_users($db,$leadIds,'QLTK: Chuyên viên đã thu hồi hồ sơ trình duyệt',
                        "Dự án: ".$file['project_code']." · ".$file['project_name']."\nHồ sơ: ".$file['doc_code']." · ".$file['title']."\nPhiên bản: ".$file['revision']."\nLý do: ".$reason."\nHồ sơ đã được rút khỏi hàng chờ Chủ nhiệm duyệt.");
                } catch (Throwable $notifyError) { error_log('QLTK withdrawal notification: '.$notifyError->getMessage()); }
            }
            $_SESSION['document_library_notice'] = 'Đã thu hồi phiên bản '.$file['revision'].' khỏi hàng chờ Chủ nhiệm. Tệp và lịch sử vẫn được giữ nguyên; bạn có thể chỉnh sửa rồi trình lại.';
            header('Location: document_library.php'); exit;
        }

        throw new RuntimeException('Đường tải phiên bản cũ đã ngừng sử dụng. Hãy vào Tiếp nhận & quản lý hồ sơ để nộp bản vẽ.');
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}
if ($isSystemAdmin || $isDirector) {
    $files = $db->query('SELECT f.*,d.doc_code,d.title,d.stage,d.discipline,p.id project_id,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by ORDER BY f.uploaded_at DESC LIMIT 200')->fetchAll();
} elseif (in_array('project_lead',$userRoleKeys,true)) {
    $q = $db->prepare("SELECT f.*,d.doc_code,d.title,d.stage,d.discipline,p.id project_id,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by WHERE EXISTS (SELECT 1 FROM project_user_roles r WHERE r.user_id=? AND r.project_id=d.project_id AND r.role_key='project_lead' AND r.active=1) ORDER BY f.uploaded_at DESC LIMIT 200");
    $q->execute([(int)$_SESSION['uid']]); $files = $q->fetchAll();
} else {
    $q = $db->prepare("SELECT f.*,d.doc_code,d.title,d.stage,d.discipline,p.id project_id,p.name project_name,u.name uploader FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id JOIN users u ON u.id=f.uploaded_by WHERE EXISTS (SELECT 1 FROM project_user_roles r JOIN disciplines x ON x.id=r.discipline_id WHERE r.user_id=? AND r.project_id=d.project_id AND r.role_key='specialist' AND r.active=1 AND x.name=d.discipline) ORDER BY f.uploaded_at DESC LIMIT 200");
    $q->execute([(int)$_SESSION['uid']]); $files = $q->fetchAll();
}
?><!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Kho hồ sơ · QLTK</title>
<style>
:root{--blue:#1556a2;--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px}header a{color:var(--blue)}main{max-width:1200px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:14px}.cols{display:grid;grid-template-columns:1fr 1fr;gap:14px}label{display:block;font-size:13px;font-weight:bold;margin:10px 0;color:#455971}input,select{width:100%;padding:10px;margin-top:5px;border:1px solid #cbd6e3;border-radius:7px;font:14px Arial;color:var(--ink);background:#fff}button{background:var(--blue);color:white;border:0;border-radius:7px;padding:10px 14px;font-weight:bold;cursor:pointer;margin-top:8px}.muted{color:var(--muted)}.notice{background:#fff7df;border:1px solid #f1d88b;padding:11px 14px;border-radius:9px;margin-bottom:14px}.error{background:#fff0f0;color:#8e2525;padding:10px;border-radius:8px}.scroll{overflow:auto}table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;color:#52657c;background:#f7f9fc}td{font-size:13px}a{color:var(--blue)}@media(max-width:700px){.cols{grid-template-columns:1fr}}
</style>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'library', (string)($cfg['app_name'] ?? 'QLTK')); ?>
<main><h1>Quản lý tệp và phiên bản hồ sơ</h1><p><a href="resubmit_rejected.php">Danh sách bản vẽ · nộp lại bản bị trả</a> · <a href="upload_compose.php">Tiếp nhận PDF mới</a></p><p class="muted">Thông tin hồ sơ được quản lý trong QLTK; tệp gốc được lưu trực tiếp trên OneDrive. Tệp mới vào PENDING_REVIEW và phải qua chủ nhiệm rồi Giám đốc trước khi trở thành bản chính thức.</p>
<?php if ($notice): ?><p class="notice"><?=dh($notice)?></p><?php endif ?>
<?php if ($error): ?><p class="error"><?=dh($error)?></p><?php endif ?>
<div class="cols"><section class="card"><h2>Tải tệp lên hồ sơ</h2>
<?php if(!$canUpload): ?><p class="muted">Tài khoản này có quyền theo dõi/duyệt hồ sơ, không có quyền tải phiên bản mới.</p><?php else: ?>
<?php if (empty($od['access_token'])): ?><p class="error">OneDrive chưa kết nối. Hãy kết nối trước khi tải tệp.</p><?php endif ?>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=dh(dcsrf())?>">
<label>Hồ sơ<select name="document_id" required><option value="">-- Chọn hồ sơ --</option><?php foreach($docs as $d): ?><option value="<?=dh($d['id'])?>"><?=dh($d['project_code'].' · '.$d['doc_code'].' · '.$d['title'].' ['.$d['stage'].' / '.$d['discipline'].']')?></option><?php endforeach ?></select></label>
<label>Phiên bản<input name="revision" required placeholder="VD: A, B, C hoặc 01, 02"></label>
<label>Chọn tệp (PDF, DWG, RVT, DOCX, XLSX, ZIP... · tối đa 4 MB)<input type="file" name="document_file" required></label>
<button type="submit" <?=empty($od['access_token'])?'disabled':''?>>Tải lên OneDrive và ghi phiên bản</button></form><?php endif ?></section>
<section class="card"><h2>Nguyên tắc lưu trữ</h2><p>Thư mục đích được tạo theo cấu trúc:</p><p><b>QLTK_test / 01_DU_AN / Dự án / 1. HS thiết kế / Giai đoạn / Bộ môn / PENDING_REVIEW · CURRENT · ARCHIVE</b></p><p>Khu vực và công trình nằm trong metadata Project và tên file, không tạo thêm tầng thư mục. Bản phát hành được lưu riêng tại <b>2. PHÁT HÀNH / Giai đoạn / Đơn vị nhận / Đợt phát hành</b>.</p><p class="muted">Giới hạn 4 MB là giới hạn tạm thời của bản thử nghiệm hiện tại. Chưa hỗ trợ tải tệp lớn theo từng phần.</p></section></div>
<section class="card"><h2>Lịch sử tệp đã tải lên</h2><div class="scroll"><table><tr><th>Dự án</th><th>Mã / Hồ sơ</th><th>Giai đoạn / Bộ môn</th><th>Phiên bản</th><th>Trạng thái duyệt</th><th>Tệp</th><th>Ngày tải</th><th>Người tải</th></tr>
<?php foreach($files as $f): ?><tr><td><?=dh($f['project_name'])?></td><td><b><?=dh($f['doc_code'])?></b><br><?=dh($f['title'])?></td><td><?=dh($f['stage'])?><br><?=dh($f['discipline'])?></td><td><?=dh($f['revision'])?></td><td><?=dh($statusLabels[$f['review_status']]??$f['review_status'])?></td><td><a href="<?=dh($f['onedrive_url'])?>" target="_blank" rel="noopener"><?=dh($f['file_name'])?></a><br><span class="muted"><?=number_format((int)$f['file_size'])?> bytes</span></td><td><?=dh($f['uploaded_at'])?></td><td><?=dh($f['uploader'])?><?php if($f['review_status']==='pending_lead' && (int)$f['uploaded_by']===(int)$_SESSION['uid']): ?><form method="post" style="min-width:190px;margin-top:8px" onsubmit="return confirm('Thu hồi phiên bản này khỏi hàng chờ Chủ nhiệm duyệt? Tệp vẫn được giữ trong lịch sử.');"><input type="hidden" name="csrf" value="<?=dh(dcsrf())?>"><input type="hidden" name="action" value="withdraw_submission"><input type="hidden" name="file_id" value="<?=dh($f['id'])?>"><input name="withdraw_reason" maxlength="1000" required placeholder="Lý do thu hồi" style="width:100%;padding:7px;margin:5px 0;border:1px solid #cbd6e3;border-radius:6px"><button type="submit" style="background:#8d3434;padding:7px 10px">Thu hồi trình duyệt</button></form><?php endif ?></td></tr><?php endforeach ?>
<?php if (!$files): ?><tr><td colspan="8" class="muted">Chưa có phiên bản hồ sơ trong phạm vi được phép xem.</td></tr><?php endif ?></table></div></section></main></html>
