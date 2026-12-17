<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Ho_Chi_Minh');
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
require_once __DIR__ . '/qltk_i18n.php';
$cfgFile = __DIR__ . '/config.php';
if (!file_exists($cfgFile)) { http_response_code(503); exit(qltk_t('Chưa cấu hình QLTK.')); }
$cfg = require $cfgFile;
try {
    $db = new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) { http_response_code(503); exit(qltk_t('Không kết nối được database QLTK.')); }
function sh($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function schedule_csrf() {
    if (empty($_SESSION['schedule_csrf'])) $_SESSION['schedule_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['schedule_csrf'];
}

/** Create an immutable MPP snapshot and preserve task UIDs and all task relations. */
function schedule_clone_version(PDO $db, int $sourceScheduleId, int $projectId, int $userId): int {
    $q = $db->prepare('SELECT * FROM project_schedules WHERE id=? AND project_id=? LIMIT 1');
    $q->execute([$sourceScheduleId, $projectId]);
    $source = $q->fetch();
    if (!$source) throw new RuntimeException(qltk_t('Không tìm thấy phiên MPP cần cập nhật.'));

    $label = 'QLTK chỉnh sửa từ #' . $sourceScheduleId;
    $hash = sha1((string)$source['source_hash'] . '|' . microtime(true) . '|' . bin2hex(random_bytes(8)));
    $ins = $db->prepare('INSERT INTO project_schedules(project_id,source_filename,source_title,source_hash,source_start,source_finish,task_count,link_count,imported_by) VALUES(?,?,?,?,?,?,?,?,?)');
    $ins->execute([$projectId,substr($label,0,255),'Phiên chỉnh sửa trực tiếp từ MPP #'.$sourceScheduleId,$hash,$source['source_start'],$source['source_finish'],$source['task_count'],$source['link_count'],$userId]);
    $newId = (int)$db->lastInsertId();

    $db->prepare('INSERT INTO project_schedule_tasks(schedule_id,external_uid,outline_number,outline_level,task_name,is_summary,start_at,finish_at,duration_text,percent_complete,actual_percent_complete,actual_progress_at,document_id,sort_order)
        SELECT ?,external_uid,outline_number,outline_level,task_name,is_summary,start_at,finish_at,duration_text,percent_complete,actual_percent_complete,actual_progress_at,document_id,sort_order
        FROM project_schedule_tasks WHERE schedule_id=? ORDER BY sort_order')->execute([$newId,$sourceScheduleId]);

    $db->prepare('INSERT INTO project_wbs_mappings(schedule_task_id,project_id,target_type,target_id,target_code,target_name,parent_code,mapping_status,mapping_note,confirmed_by,confirmed_at)
        SELECT nt.id,m.project_id,m.target_type,m.target_id,m.target_code,m.target_name,m.parent_code,m.mapping_status,m.mapping_note,m.confirmed_by,m.confirmed_at
        FROM project_schedule_tasks ot JOIN project_schedule_tasks nt ON nt.schedule_id=? AND nt.external_uid=ot.external_uid
        JOIN project_wbs_mappings m ON m.schedule_task_id=ot.id WHERE ot.schedule_id=?')->execute([$newId,$sourceScheduleId]);

    $db->prepare('INSERT INTO project_schedule_task_documents(schedule_task_id,document_id,linked_by)
        SELECT nt.id,td.document_id,td.linked_by FROM project_schedule_tasks ot
        JOIN project_schedule_tasks nt ON nt.schedule_id=? AND nt.external_uid=ot.external_uid
        JOIN project_schedule_task_documents td ON td.schedule_task_id=ot.id WHERE ot.schedule_id=?')->execute([$newId,$sourceScheduleId]);

    $db->prepare('INSERT INTO project_schedule_links(schedule_id,predecessor_uid,successor_uid,link_type,lag_value)
        SELECT ?,predecessor_uid,successor_uid,link_type,lag_value FROM project_schedule_links WHERE schedule_id=?')
        ->execute([$newId,$sourceScheduleId]);

    $db->prepare('INSERT INTO project_schedule_task_packages(schedule_task_id,package_id,linked_by)
        SELECT nt.id,sp.package_id,? FROM project_schedule_tasks ot
        JOIN project_schedule_tasks nt ON nt.schedule_id=? AND nt.external_uid=ot.external_uid
        JOIN project_schedule_task_packages sp ON sp.schedule_task_id=ot.id WHERE ot.schedule_id=?')
        ->execute([$userId,$newId,$sourceScheduleId]);

    return $newId;
}

function schedule_duration_text(float $days): string {
    $value = rtrim(rtrim(number_format(round($days, 2), 2, '.', ''), '0'), '.');
    return $value . ' days';
}
function schedule_duration_days($startAt, $finishAt): string {
    if (!$startAt || !$finishAt) return '';
    $seconds = strtotime((string)$finishAt) - strtotime((string)$startAt);
    if ($seconds < 0) return '';
    return rtrim(rtrim(number_format($seconds / 86400, 2, '.', ''), '0'), '.');
}
function schedule_resolve_dates(?string $startAt, ?string $finishAt, string $durationInput): array {
    $durationInput = trim($durationInput);
    $days = null;
    if ($durationInput !== '') {
        if (!is_numeric($durationInput) || (float)$durationInput < 0 || (float)$durationInput > 36500) {
            throw new RuntimeException(qltk_t('Thời lượng phải là số ngày lịch từ 0 đến 36.500.'));
        }
        $days = (float)$durationInput;
    }
    if ($startAt && $finishAt) {
        $seconds = strtotime($finishAt) - strtotime($startAt);
        if ($seconds < 0) throw new RuntimeException(qltk_t('Ngày kết thúc không được trước ngày bắt đầu.'));
        $days = $seconds / 86400;
    } elseif ($startAt && $days !== null) {
        $finishAt = date('Y-m-d H:i:s', strtotime($startAt) + (int)round($days * 86400));
    }
    $durationText = $days !== null ? schedule_duration_text($days) : '';
    return [$startAt, $finishAt, $durationText];
}

function schedule_refresh_version_meta(PDO $db, int $scheduleId): void {
    $q = $db->prepare('SELECT COUNT(*) task_count,MIN(start_at) source_start,MAX(finish_at) source_finish FROM project_schedule_tasks WHERE schedule_id=?');
    $q->execute([$scheduleId]);
    $meta = $q->fetch();
    $l = $db->prepare('SELECT COUNT(*) FROM project_schedule_links WHERE schedule_id=?');
    $l->execute([$scheduleId]);
    $db->prepare('UPDATE project_schedules SET task_count=?,link_count=?,source_start=?,source_finish=? WHERE id=?')
        ->execute([(int)$meta['task_count'],(int)$l->fetchColumn(),$meta['source_start'],$meta['source_finish'],$scheduleId]);
}
if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }
$isSystemAdmin = (($_SESSION['role'] ?? '') === 'admin');
$directorQ = $db->prepare("SELECT 1 FROM project_user_roles WHERE user_id=? AND role_key='director' AND active=1 LIMIT 1");
$directorQ->execute([(int)$_SESSION['uid']]);
$isDirector = (bool)$directorQ->fetchColumn();
$roleQ = $db->prepare("SELECT project_id FROM project_user_roles WHERE user_id=? AND role_key='project_lead' AND active=1 AND project_id IS NOT NULL");
$roleQ->execute([(int)$_SESSION['uid']]);
$leadProjectIds = array_values(array_unique(array_map('intval', $roleQ->fetchAll(PDO::FETCH_COLUMN))));
$specialistQ = $db->prepare("SELECT DISTINCT project_id FROM project_user_roles WHERE user_id=? AND role_key='specialist' AND active=1 AND project_id IS NOT NULL");
$specialistQ->execute([(int)$_SESSION['uid']]);
$specialistProjectIds = array_values(array_unique(array_map('intval', $specialistQ->fetchAll(PDO::FETCH_COLUMN))));
$viewProjectIds = array_values(array_unique(array_merge($leadProjectIds, $specialistProjectIds)));
$canManageProject = count($leadProjectIds) > 0; // Chỉ CNDA được khởi tạo/điều chỉnh MPP; Admin chỉ xử lý cấu trúc OneDrive.
$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)($_SESSION['schedule_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        $error = 'Phiên biểu mẫu hết hạn. Hãy tải lại trang.';
    } elseif (!$canManageProject) {
        $error = 'Chỉ CNDA được phân công dự án mới được khởi tạo hoặc điều chỉnh tiến độ.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'create_native_schedule') {
                $projectId = (int)($_POST['project_id'] ?? 0);
                if ($projectId < 1 || !in_array($projectId, $leadProjectIds, true)) {
                    throw new RuntimeException(qltk_t('Chỉ CNDA được phân công dự án mới được tạo tiến độ.'));
                }
                $title = trim((string)($_POST['schedule_title'] ?? ''));
                if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
                    throw new RuntimeException(qltk_t('Tên tiến độ không được để trống và tối đa 255 ký tự.'));
                }
                $startRaw = trim((string)($_POST['source_start'] ?? ''));
                $finishRaw = trim((string)($_POST['source_finish'] ?? ''));
                $parseDate = static function(string $value): ?string {
                    if ($value === '') return null;
                    $date = DateTime::createFromFormat('!Y-m-d', $value);
                    if (!$date || $date->format('Y-m-d') !== $value) throw new RuntimeException(qltk_t('Ngày bắt đầu/kết thúc không hợp lệ.'));
                    return $date->format('Y-m-d 00:00:00');
                };
                $startAt = $parseDate($startRaw);
                $finishAt = $parseDate($finishRaw);
                if ($startAt && $finishAt && strtotime($finishAt) < strtotime($startAt)) {
                    throw new RuntimeException(qltk_t('Ngày kết thúc dự án không được trước ngày bắt đầu.'));
                }
                $hash = sha1('QLTK-NATIVE|' . $projectId . '|' . $title . '|' . microtime(true) . '|' . bin2hex(random_bytes(8)));
                $db->prepare('INSERT INTO project_schedules(project_id,source_filename,source_title,source_hash,source_start,source_finish,task_count,link_count,imported_by) VALUES(?,?,?,?,?,?,0,0,?)')
                    ->execute([$projectId, 'QLTK · ' . $title, $title, $hash, $startAt, $finishAt, (int)$_SESSION['uid']]);
                $scheduleId = (int)$db->lastInsertId();
                header('Location: schedule.php?project_id=' . $projectId . '&schedule_id=' . $scheduleId . '&created=1');
                exit;
            } elseif ($action === 'import_schedule') {
                // Diagnostic logging goes to the hosting PHP/Apache error log.
                // Never log credentials, XML contents, or user-submitted field values.
                $diagStage = 'request_received';
                $diagLog = function($stage, array $meta = []) {
                    $safe = [];
                    foreach ($meta as $key => $value) {
                        if (is_scalar($value) || $value === null) $safe[$key] = $value;
                    }
                    error_log('[QLTK_SCHEDULE_IMPORT] ' . json_encode([
                        'time' => date('c'),
                        'stage' => $stage,
                        'meta' => $safe
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                };
                register_shutdown_function(function() use (&$diagStage, $diagLog) {
                    $last = error_get_last();
                    if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                        $diagLog('fatal_shutdown', [
                            'stage_before_fatal' => $diagStage,
                            'error_type' => $last['type'],
                            'message' => substr((string)$last['message'], 0, 500),
                            'file' => basename((string)$last['file']),
                            'line' => $last['line']
                        ]);
                    }
                });
                $diagLog($diagStage, [
                    'php_version' => PHP_VERSION,
                    'upload_error' => $_FILES['schedule_xml']['error'] ?? UPLOAD_ERR_NO_FILE,
                    'upload_size' => $_FILES['schedule_xml']['size'] ?? 0
                ]);
                $projectId = (int)($_POST['project_id'] ?? 0);
                $projectCheck = $db->prepare('SELECT id FROM projects WHERE id=? AND archived_at IS NULL');
                $projectCheck->execute([$projectId]);
                if (!$projectCheck->fetchColumn()) throw new RuntimeException(qltk_t('Hãy chọn dự án hợp lệ.'));
                if (!in_array($projectId, $leadProjectIds, true)) throw new RuntimeException(qltk_t('Chỉ CNDA được phân công mới được quản lý tiến độ Project này.'));
                if (empty($_FILES['schedule_xml']) || ($_FILES['schedule_xml']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException(qltk_t('Chưa chọn được file XML tiến độ.'));
                if ((int)$_FILES['schedule_xml']['size'] > 10485760) throw new RuntimeException(qltk_t('File XML tối đa 10 MB.'));
                $filename = (string)$_FILES['schedule_xml']['name'];
                if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'xml') throw new RuntimeException(qltk_t('Microsoft Project cần được xuất thành XML trước khi nhập.'));
                $diagStage = 'before_xml_parse';
                $diagLog($diagStage, ['filename' => basename($filename), 'upload_size' => (int)$_FILES['schedule_xml']['size']]);
                if (!function_exists('simplexml_load_file')) throw new RuntimeException(qltk_t('Hosting chưa bật PHP SimpleXML. Hãy bật extension SimpleXML trong DirectAdmin.'));
                libxml_use_internal_errors(true);
                $xml = @simplexml_load_file((string)$_FILES['schedule_xml']['tmp_name'], 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
                if (!$xml) {
                    $xmlErrors = [];
                    foreach (array_slice(libxml_get_errors(), 0, 5) as $xmlError) {
                        $xmlErrors[] = ['code' => $xmlError->code, 'line' => $xmlError->line, 'message' => trim($xmlError->message)];
                    }
                    $diagLog('xml_parse_failed', ['xml_errors' => json_encode($xmlErrors, JSON_UNESCAPED_UNICODE)]);
                    throw new RuntimeException(qltk_t('Không đọc được XML. Hãy xuất lại từ Microsoft Project bằng định dạng XML.'));
                }
                libxml_clear_errors();
                $diagStage = 'xml_parsed';
                $diagLog($diagStage);
                $ns = 'http://schemas.microsoft.com/project';
                $xml->registerXPathNamespace('m', $ns);
                $taskNodes = $xml->xpath('/m:Project/m:Tasks/m:Task');
                if (!$taskNodes || count($taskNodes) < 1) throw new RuntimeException(qltk_t('XML không có danh sách công việc Microsoft Project.'));
                $diagStage = 'tasks_detected';
                $diagLog($diagStage, ['task_nodes' => count($taskNodes)]);
                $read = function($node, $field) use ($ns) {                    $children = $node->children($ns);
                    return isset($children->{$field}) ? trim((string)$children->{$field}) : '';
                };
                $sourceTitle = $read($xml, 'Title');
                $sourceStart = $read($xml, 'StartDate');
                $sourceFinish = $read($xml, 'FinishDate');
                $toDate = function($value) {
                    if ($value === '') return null;
                    $stamp = strtotime($value);
                    return $stamp ? date('Y-m-d H:i:s', $stamp) : null;
                };
                $previousQ=$db->prepare('SELECT id FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC LIMIT 1');
                $previousQ->execute([$projectId]);
                $previousScheduleId=(int)$previousQ->fetchColumn();
                $diagStage = 'before_db_transaction';
                $diagLog($diagStage, ['project_id' => $projectId, 'task_nodes' => count($taskNodes),'previous_schedule_id'=>$previousScheduleId]);
                $db->beginTransaction();
                $previousScheduleQ = $db->prepare('SELECT id FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC LIMIT 1');
                $previousScheduleQ->execute([$projectId]);
                $previousScheduleId = (int)$previousScheduleQ->fetchColumn();
                $previousMappingQ = $db->prepare('SELECT m.* FROM project_schedule_tasks t JOIN project_wbs_mappings m ON m.schedule_task_id=t.id WHERE t.schedule_id=? AND t.external_uid=? LIMIT 1');
                $mappingCopyInsert = $db->prepare('INSERT INTO project_wbs_mappings(schedule_task_id,project_id,target_type,target_id,target_code,target_name,parent_code,mapping_status,mapping_note,confirmed_by,confirmed_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
                $diagStage = 'db_transaction_started';
                $ins = $db->prepare('INSERT INTO project_schedules(project_id,source_filename,source_title,source_hash,source_start,source_finish,task_count,link_count,imported_by) VALUES(?,?,?,?,?,?,?,?,?)');
                $ins->execute([$projectId, substr(basename($filename),0,255), $sourceTitle, sha1_file((string)$_FILES['schedule_xml']['tmp_name']), $toDate($sourceStart), $toDate($sourceFinish), count($taskNodes), 0, (int)$_SESSION['uid']]);
                $scheduleId = (int)$db->lastInsertId();
                $diagStage = 'schedule_row_inserted';
                $diagLog($diagStage, ['schedule_id' => $scheduleId]);
                $taskInsert = $db->prepare('INSERT INTO project_schedule_tasks(schedule_id,external_uid,outline_number,outline_level,task_name,is_summary,start_at,finish_at,duration_text,percent_complete,sort_order) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
                $mappingInsert = $db->prepare("INSERT INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) VALUES(?,?,'unclassified','suggested')");
                $linkInsert = $db->prepare('INSERT INTO project_schedule_links(schedule_id,predecessor_uid,successor_uid,link_type,lag_value) VALUES(?,?,?,?,?)');
                $linkCount = 0;
                $typeMap = ['0'=>'FF','1'=>'FS','2'=>'SF','3'=>'SS'];
                $order = 0;
                foreach ($taskNodes as $node) {
                    $uid = $read($node, 'UID');
                    if ($uid === '') continue;
                    $outline = $read($node, 'OutlineNumber');
                    $level = (int)$read($node, 'OutlineLevel');
                    $summary = $read($node, 'Summary') === '1' ? 1 : 0;
                    $duration = $read($node, 'Duration');
                    $taskInsert->execute([
                        $scheduleId, $uid, $outline, $level, $read($node, 'Name'), $summary,
                        $toDate($read($node, 'Start')), $toDate($read($node, 'Finish')),
                        $duration, (float)($read($node, 'PercentComplete') ?: 0), $order++
                    ]);
                    $newTaskId = (int)$db->lastInsertId();
                    $previousMapping = null;
                    if ($previousScheduleId > 0) {
                        $previousMappingQ->execute([$previousScheduleId, $uid]);
                        $previousMapping = $previousMappingQ->fetch();
                    }
                    if ($previousMapping) {
                        $mappingCopyInsert->execute([
                            $newTaskId,$projectId,$previousMapping['target_type'],$previousMapping['target_id'],
                            $previousMapping['target_code'],$previousMapping['target_name'],$previousMapping['parent_code'],
                            $previousMapping['mapping_status'],$previousMapping['mapping_note'],$previousMapping['confirmed_by'],$previousMapping['confirmed_at']
                        ]);
                    } else {
                        $mappingInsert->execute([$newTaskId, $projectId]);
                    }
                    if ($order === 1 || $order % 25 === 0) {
                        $diagStage = 'tasks_inserting';
                        $diagLog($diagStage, ['tasks_inserted' => $order, 'task_nodes' => count($taskNodes)]);
                    }
                    $children = $node->children($ns);
                    if (isset($children->PredecessorLink)) {
                        foreach ($children->PredecessorLink as $pred) {
                            $pc = $pred->children($ns);
                            $predUid = isset($pc->PredecessorUID) ? trim((string)$pc->PredecessorUID) : '';
                            if ($predUid === '') continue;
                            $typeRaw = isset($pc->Type) ? trim((string)$pc->Type) : '1';
                            $linkInsert->execute([$scheduleId, $predUid, $uid, $typeMap[$typeRaw] ?? 'FS', (int)(isset($pc->LinkLag) ? (string)$pc->LinkLag : 0)]);
                            $linkCount++;
                        }
                    }
                }
                if ($previousScheduleId > 0) {
                    // Carry prior WBS classifications forward by stable Microsoft Project UID as suggestions.
                    // The new import remains a separate version and never silently overwrites confirmed project structure.
                    $carry=$db->prepare("INSERT IGNORE INTO project_wbs_mappings(schedule_task_id,project_id,target_type,target_id,target_code,target_name,parent_code,mapping_status,mapping_note)
                        SELECT nt.id,?,pm.target_type,pm.target_id,pm.target_code,pm.target_name,pm.parent_code,'suggested',
                               CONCAT('Gợi ý kế thừa từ phiên MPP #',?,'; cần kiểm tra lại.')
                        FROM project_schedule_tasks nt
                        JOIN project_schedule_tasks ot ON ot.external_uid=nt.external_uid AND ot.schedule_id=?
                        JOIN project_wbs_mappings pm ON pm.schedule_task_id=ot.id
                        WHERE nt.schedule_id=?");
                    $carry->execute([$projectId,$previousScheduleId,$previousScheduleId,$scheduleId]);
                    // Preserve package links across MPP versions by stable Microsoft Project UID.
                    $carryPackages=$db->prepare('INSERT IGNORE INTO project_schedule_task_packages(schedule_task_id,package_id,linked_by)
                        SELECT nt.id,sp.package_id,? FROM project_schedule_tasks nt
                        JOIN project_schedule_tasks ot ON ot.external_uid=nt.external_uid AND ot.schedule_id=?
                        JOIN project_schedule_task_packages sp ON sp.schedule_task_id=ot.id
                        WHERE nt.schedule_id=? AND nt.is_summary=0');
                    $carryPackages->execute([(int)$_SESSION['uid'],$previousScheduleId,$scheduleId]);
                }
                $diagStage = 'before_commit';
                $diagLog($diagStage, ['tasks_inserted' => $order, 'links_inserted' => $linkCount, 'schedule_id' => $scheduleId]);
                $db->prepare('UPDATE project_schedules SET link_count=? WHERE id=?')->execute([$linkCount, $scheduleId]);
                $db->commit();
                $diagStage = 'committed';
                $diagLog($diagStage, ['tasks_inserted' => $order, 'links_inserted' => $linkCount, 'schedule_id' => $scheduleId]);
                header('Location: schedule.php?project_id='.$projectId.'&schedule_id='.$scheduleId.'&imported=1');
                exit;
            } elseif (in_array($action, ['edit_task','add_task','delete_task'], true)) {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                $projectId = (int)($_POST['project_id'] ?? 0);
                $scopeQ = $db->prepare('SELECT id FROM project_schedules WHERE id=? AND project_id=?');
                $scopeQ->execute([$scheduleId,$projectId]);
                if (!$scopeQ->fetchColumn()) throw new RuntimeException(qltk_t('Phiên MPP không thuộc dự án đã chọn.'));
                if (!in_array($projectId,$leadProjectIds,true)) throw new RuntimeException(qltk_t('Chỉ CNDA được phân công mới được chỉnh sửa MPP của dự án này.'));
                $latestQ = $db->prepare('SELECT id FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC LIMIT 1');
                $latestQ->execute([$projectId]);
                if ((int)$latestQ->fetchColumn() !== $scheduleId) throw new RuntimeException(qltk_t('Chỉ được chỉnh sửa phiên MPP mới nhất. Hãy chọn phiên mới nhất trước.'));

                $sourceTask = null;
                $sourceParentUid = '';
                if (in_array($action,['edit_task','delete_task'],true)) {
                    $sourceTaskQ = $db->prepare('SELECT * FROM project_schedule_tasks WHERE id=? AND schedule_id=?');
                    $sourceTaskQ->execute([(int)($_POST['task_id'] ?? 0),$scheduleId]);
                    $sourceTask = $sourceTaskQ->fetch();
                    if (!$sourceTask) throw new RuntimeException(qltk_t('Không tìm thấy đầu việc cần thao tác trong phiên MPP đã chọn.'));
                } elseif ($action === 'add_task' && (int)($_POST['parent_task_id'] ?? 0) > 0) {
                    $sourceParentQ = $db->prepare('SELECT external_uid FROM project_schedule_tasks WHERE id=? AND schedule_id=?');
                    $sourceParentQ->execute([(int)$_POST['parent_task_id'],$scheduleId]);
                    $sourceParentUid = (string)$sourceParentQ->fetchColumn();
                    if ($sourceParentUid === '') throw new RuntimeException(qltk_t('WBS cha không hợp lệ hoặc không thuộc phiên MPP mới nhất.'));
                }

                $db->beginTransaction();
                $newScheduleId = schedule_clone_version($db,$scheduleId,$projectId,(int)$_SESSION['uid']);
                $toDateTime = function($value) {
                    if ($value === '') return null;
                    $dt = DateTime::createFromFormat('Y-m-d\TH:i',$value);
                    if (!$dt) throw new RuntimeException(qltk_t('Ngày giờ không hợp lệ.'));
                    return $dt->format('Y-m-d H:i:s');
                };

                if ($action === 'edit_task') {
                    $q = $db->prepare('SELECT * FROM project_schedule_tasks WHERE external_uid=? AND schedule_id=?');
                    $q->execute([$sourceTask['external_uid'],$newScheduleId]);
                    $task = $q->fetch();
                    if (!$task) throw new RuntimeException(qltk_t('Không tìm thấy đầu việc cần sửa.'));
                    $name = trim((string)($_POST['task_name'] ?? ''));
                    $durationInput = trim((string)($_POST['duration_days'] ?? ''));
                    $percent = filter_var($_POST['percent_complete'] ?? null,FILTER_VALIDATE_FLOAT);
                    if ($name === '' || mb_strlen($name,'UTF-8') > 500) throw new RuntimeException(qltk_t('Tên đầu việc không được để trống và tối đa 500 ký tự.'));
                    if ($percent === false || $percent < 0 || $percent > 100) throw new RuntimeException(qltk_t('MPP (%) phải nằm trong khoảng 0–100.'));
                    $startAt = $toDateTime(trim((string)($_POST['start_at'] ?? '')));
                    $finishAt = $toDateTime(trim((string)($_POST['finish_at'] ?? '')));
                    if ($durationInput === '' && (!$startAt || !$finishAt)) {
                        $duration = (string)$task['duration_text'];
                    } else {
                        [$startAt,$finishAt,$duration] = schedule_resolve_dates($startAt,$finishAt,$durationInput);
                    }
                    $reason = trim((string)($_POST['change_reason'] ?? ''));
                    if ($reason === '' || mb_strlen($reason,'UTF-8') > 2000) throw new RuntimeException(qltk_t('Hãy ghi lý do điều chỉnh (tối đa 2.000 ký tự).'));
                    $before = ['task_name'=>$task['task_name'],'start_at'=>$task['start_at'],'finish_at'=>$task['finish_at'],'duration_text'=>$task['duration_text'],'percent_complete'=>(float)$task['percent_complete']];
                    $after = ['task_name'=>$name,'start_at'=>$startAt,'finish_at'=>$finishAt,'duration_text'=>$duration,'percent_complete'=>(float)$percent];
                    $db->prepare('UPDATE project_schedule_tasks SET task_name=?,start_at=?,finish_at=?,duration_text=?,percent_complete=? WHERE id=? AND schedule_id=?')
                        ->execute([$name,$startAt,$finishAt,$duration,$percent,(int)$task['id'],$newScheduleId]);
                    $db->prepare('INSERT INTO project_schedule_change_log(project_id,schedule_id,source_schedule_id,task_uid,task_name,changed_by,change_reason,before_json,after_json) VALUES(?,?,?,?,?,?,?,?,?)')
                        ->execute([$projectId,$newScheduleId,$scheduleId,(string)$task['external_uid'],$name,(int)$_SESSION['uid'],$reason,json_encode($before,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),json_encode($after,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
                    $notice = 'Đã lưu chỉnh sửa thành phiên MPP mới và ghi nhật ký lý do điều chỉnh. Phiên trước vẫn được giữ nguyên.';
                } elseif ($action === 'add_task') {
                    $name = trim((string)($_POST['task_name'] ?? ''));
                    $parentId = (int)($_POST['parent_task_id'] ?? 0);
                    $durationInput = trim((string)($_POST['duration_days'] ?? ''));
                    $percent = filter_var($_POST['percent_complete'] ?? '0',FILTER_VALIDATE_FLOAT);
                    if ($name === '' || mb_strlen($name,'UTF-8') > 500) throw new RuntimeException(qltk_t('Tên đầu việc không được để trống và tối đa 500 ký tự.'));
                    if ($percent === false || $percent < 0 || $percent > 100) throw new RuntimeException(qltk_t('MPP (%) phải nằm trong khoảng 0–100.'));
                    $startAt = $toDateTime(trim((string)($_POST['start_at'] ?? '')));
                    $finishAt = $toDateTime(trim((string)($_POST['finish_at'] ?? '')));
                    [$startAt,$finishAt,$duration] = schedule_resolve_dates($startAt,$finishAt,$durationInput);

                    if ($parentId > 0) {
                        $pq = $db->prepare('SELECT * FROM project_schedule_tasks WHERE external_uid=? AND schedule_id=?');
                        $pq->execute([$sourceParentUid,$newScheduleId]);
                        $parent = $pq->fetch();
                        if (!$parent) throw new RuntimeException(qltk_t('Không tìm thấy WBS cha trong phiên MPP mới.'));
                        if ((int)$parent['is_summary'] !== 1) {
                            $packageCheck = $db->prepare('SELECT COUNT(*) FROM project_schedule_task_packages WHERE schedule_task_id=?');
                            $packageCheck->execute([(int)$parent['id']]);
                            if ((int)$packageCheck->fetchColumn() > 0 || !empty($parent['document_id'])) throw new RuntimeException(qltk_t('Không thể chuyển đầu việc đã gắn hồ sơ hoặc gói phát hành thành WBS cha. Hãy chọn đầu việc khác.'));
                            $docCheck = $db->prepare('SELECT COUNT(*) FROM project_schedule_task_documents WHERE schedule_task_id=?');
                            $docCheck->execute([(int)$parent['id']]);
                            if ((int)$docCheck->fetchColumn() > 0) throw new RuntimeException(qltk_t('Không thể chuyển đầu việc đã liên kết hồ sơ thành WBS cha. Hãy chọn đầu việc khác.'));
                            $db->prepare('UPDATE project_schedule_tasks SET is_summary=1 WHERE id=? AND schedule_id=?')->execute([(int)$parent['id'],$newScheduleId]);
                            $parent['is_summary'] = 1;
                        }
                        $level = (int)$parent['outline_level'] + 1;
                        $prefix = (string)$parent['outline_number'] . '.';
                        $q = $db->prepare('SELECT outline_number FROM project_schedule_tasks WHERE schedule_id=? AND outline_level=? AND outline_number LIKE ?');
                        $q->execute([$newScheduleId,$level,$prefix.'%']);
                        $next = 1;
                        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $outline) {
                            $tail = substr((string)$outline,strlen($prefix));
                            if (ctype_digit($tail)) $next = max($next,(int)$tail+1);
                        }
                        $outlineNumber = $prefix . $next;
                        $q = $db->prepare('SELECT MAX(sort_order) FROM project_schedule_tasks WHERE schedule_id=? AND outline_level>? AND outline_number LIKE ?');
                        $q->execute([$newScheduleId,(int)$parent['outline_level'],(string)$parent['outline_number'].'.%']);
                        $lastDesc = $q->fetchColumn();
                        $insertAfter = $lastDesc !== null ? max((int)$parent['sort_order'],(int)$lastDesc) : (int)$parent['sort_order'];
                        $db->prepare('UPDATE project_schedule_tasks SET sort_order=sort_order+1 WHERE schedule_id=? AND sort_order>?')
                            ->execute([$newScheduleId,$insertAfter]);
                        $sortOrder = $insertAfter + 1;
                    } else {
                        $level = 1;
                        $q = $db->prepare('SELECT outline_number FROM project_schedule_tasks WHERE schedule_id=? AND outline_level=1');
                        $q->execute([$newScheduleId]);
                        $next = 1;
                        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $outline) if (ctype_digit((string)$outline)) $next = max($next,(int)$outline+1);
                        $outlineNumber = (string)$next;
                        $q = $db->prepare('SELECT COALESCE(MAX(sort_order),-1)+1 FROM project_schedule_tasks WHERE schedule_id=?');
                        $q->execute([$newScheduleId]);
                        $sortOrder = (int)$q->fetchColumn();
                    }
                    $uid = 'QLTK-' . strtoupper(bin2hex(random_bytes(8)));
                    $db->prepare('INSERT INTO project_schedule_tasks(schedule_id,external_uid,outline_number,outline_level,task_name,is_summary,start_at,finish_at,duration_text,percent_complete,sort_order) VALUES(?,?,?,?,?,0,?,?,?,?,?)')
                        ->execute([$newScheduleId,$uid,$outlineNumber,$level,$name,$startAt,$finishAt,$duration,$percent,$sortOrder]);
                    $newTaskId = (int)$db->lastInsertId();
                    $db->prepare("INSERT INTO project_wbs_mappings(schedule_task_id,project_id,target_type,mapping_status) VALUES(?,?,'unclassified','suggested')")
                        ->execute([$newTaskId,$projectId]);
                    $notice = 'Đã thêm đầu việc mới vào WBS và tạo phiên MPP mới.';
                } else {
                    $q = $db->prepare('SELECT * FROM project_schedule_tasks WHERE external_uid=? AND schedule_id=?');
                    $q->execute([$sourceTask['external_uid'],$newScheduleId]);
                    $task = $q->fetch();
                    if (!$task) throw new RuntimeException(qltk_t('Không tìm thấy đầu việc cần xóa.'));
                    $q = $db->prepare('SELECT COUNT(*) FROM project_schedule_tasks WHERE schedule_id=? AND outline_level>? AND outline_number LIKE ?');
                    $q->execute([$newScheduleId,(int)$task['outline_level'],(string)$task['outline_number'].'.%']);
                    if ((int)$q->fetchColumn() > 0) throw new RuntimeException(qltk_t('Không thể xóa dòng nhóm còn đầu việc con. Hãy xử lý các đầu việc con trước.'));
                    $q = $db->prepare('SELECT COUNT(*) FROM project_schedule_task_packages WHERE schedule_task_id=?');
                    $q->execute([(int)$task['id']]);
                    if ((int)$q->fetchColumn() > 0) throw new RuntimeException(qltk_t('Đầu việc đang liên kết gói phát hành. Hãy gỡ liên kết gói trước khi xóa để tránh mất dấu vết hồ sơ.'));
                    $db->prepare('DELETE FROM project_schedule_links WHERE schedule_id=? AND (predecessor_uid=? OR successor_uid=?)')
                        ->execute([$newScheduleId,$task['external_uid'],$task['external_uid']]);
                    $db->prepare('DELETE FROM project_schedule_tasks WHERE id=? AND schedule_id=?')->execute([(int)$task['id'],$newScheduleId]);
                    $notice = 'Đã xóa đầu việc trong phiên MPP mới. Các phiên bản cũ vẫn được giữ nguyên.';
                }
                schedule_refresh_version_meta($db,$newScheduleId);
                $db->commit();
                header('Location: schedule.php?project_id='.$projectId.'&schedule_id='.$newScheduleId.'&edited=1');
                exit;
            } elseif (in_array($action, ['add_predecessor','remove_predecessor','update_actual_progress'], true)) {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                $projectId = (int)($_POST['project_id'] ?? 0);
                $taskId = (int)($_POST['task_id'] ?? 0);
                $scopeQ = $db->prepare('SELECT id FROM project_schedules WHERE id=? AND project_id=?');
                $scopeQ->execute([$scheduleId,$projectId]);
                if (!$scopeQ->fetchColumn()) throw new RuntimeException(qltk_t('Phiên MPP không thuộc dự án đã chọn.'));
                if (!in_array($projectId,$leadProjectIds,true)) throw new RuntimeException(qltk_t('Chỉ CNDA được phân công mới được cập nhật MPP của dự án này.'));
                $latestQ = $db->prepare('SELECT id FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC LIMIT 1');
                $latestQ->execute([$projectId]);
                if ((int)$latestQ->fetchColumn() !== $scheduleId) throw new RuntimeException(qltk_t('Chỉ được chỉnh sửa phiên MPP mới nhất.'));
                $sourceTaskQ = $db->prepare('SELECT * FROM project_schedule_tasks WHERE id=? AND schedule_id=?');
                $sourceTaskQ->execute([$taskId,$scheduleId]);
                $sourceTask = $sourceTaskQ->fetch();
                if (!$sourceTask) throw new RuntimeException(qltk_t('Không tìm thấy đầu việc cần cập nhật.'));
                $reason = trim((string)($_POST['change_reason'] ?? ''));
                if ($reason === '' || mb_strlen($reason,'UTF-8') > 2000) throw new RuntimeException(qltk_t('Hãy ghi lý do cập nhật (tối đa 2.000 ký tự).'));

                $db->beginTransaction();
                $newScheduleId = schedule_clone_version($db,$scheduleId,$projectId,(int)$_SESSION['uid']);
                $uid = (string)$sourceTask['external_uid'];
                $taskQ = $db->prepare('SELECT * FROM project_schedule_tasks WHERE schedule_id=? AND external_uid=?');
                $taskQ->execute([$newScheduleId,$uid]);
                $task = $taskQ->fetch();
                if (!$task) throw new RuntimeException(qltk_t('Không tìm thấy đầu việc trong phiên MPP mới.'));

                if ($action === 'update_actual_progress') {
                    $actual = filter_var($_POST['actual_percent_complete'] ?? null,FILTER_VALIDATE_FLOAT);
                    $asOfRaw = trim((string)($_POST['actual_progress_at'] ?? ''));
                    $asOf = DateTime::createFromFormat('!Y-m-d',$asOfRaw);
                    if ($actual === false || $actual < 0 || $actual > 100) throw new RuntimeException(qltk_t('Tiến độ thực tế phải nằm trong khoảng 0–100%.'));
                    if (!$asOf || $asOf->format('Y-m-d') !== $asOfRaw) throw new RuntimeException(qltk_t('Ngày chốt tiến độ thực tế không hợp lệ.'));
                    $before = ['actual_percent_complete'=>$task['actual_percent_complete'] === null ? null : (float)$task['actual_percent_complete'],'actual_progress_at'=>$task['actual_progress_at']];
                    $after = ['actual_percent_complete'=>(float)$actual,'actual_progress_at'=>$asOfRaw];
                    $db->prepare('UPDATE project_schedule_tasks SET actual_percent_complete=?,actual_progress_at=? WHERE id=? AND schedule_id=?')
                        ->execute([$actual,$asOfRaw,(int)$task['id'],$newScheduleId]);
                    $db->prepare('INSERT INTO project_schedule_change_log(project_id,schedule_id,source_schedule_id,task_uid,task_name,changed_by,change_reason,before_json,after_json) VALUES(?,?,?,?,?,?,?,?,?)')
                        ->execute([$projectId,$newScheduleId,$scheduleId,$uid,(string)$task['task_name'],(int)$_SESSION['uid'],$reason,json_encode($before,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),json_encode($after,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
                    $notice = 'Đã cập nhật tiến độ thực tế và lưu lịch sử; % hoàn thành trong dữ liệu MPP gốc không bị ghi đè.';
                } else {
                    if ((int)$task['is_summary'] === 1) throw new RuntimeException(qltk_t('Chỉ khai báo quan hệ cho đầu việc chi tiết, không dùng dòng nhóm WBS.'));
                    $predUid = trim((string)($_POST['predecessor_uid'] ?? ''));
                    $type = strtoupper(trim((string)($_POST['link_type'] ?? 'FS')));
                    if ($action === 'add_predecessor') {
                        if ($predUid === '' || $predUid === $uid) throw new RuntimeException(qltk_t('Hãy chọn một công việc tiền nhiệm khác công việc hiện tại.'));
                        if (!in_array($type,['FS','SS','FF','SF'],true)) throw new RuntimeException(qltk_t('Loại quan hệ không hợp lệ.'));
                        $predQ = $db->prepare('SELECT is_summary FROM project_schedule_tasks WHERE schedule_id=? AND external_uid=?');
                        $predQ->execute([$newScheduleId,$predUid]);
                        $predSummary = $predQ->fetchColumn();
                        if ($predSummary === false) throw new RuntimeException(qltk_t('Công việc tiền nhiệm không thuộc phiên MPP này.'));
                        if ((int)$predSummary === 1) throw new RuntimeException(qltk_t('Không chọn dòng nhóm WBS làm công việc tiền nhiệm.'));
                        // A new edge predecessor -> successor is invalid if successor already reaches predecessor.
                        $edgeQ = $db->prepare('SELECT predecessor_uid,successor_uid FROM project_schedule_links WHERE schedule_id=?');
                        $edgeQ->execute([$newScheduleId]);
                        $adj = [];
                        foreach ($edgeQ->fetchAll() as $edge) $adj[(string)$edge['predecessor_uid']][] = (string)$edge['successor_uid'];
                        $queue = [$uid]; $seen = [];
                        while ($queue) {
                            $current = array_shift($queue);
                            if ($current === $predUid) throw new RuntimeException(qltk_t('Quan hệ này tạo vòng lặp predecessor. Hãy chọn công việc khác.'));
                            if (isset($seen[$current])) continue;
                            $seen[$current] = true;
                            foreach (($adj[$current] ?? []) as $nextUid) if (!isset($seen[$nextUid])) $queue[] = $nextUid;
                        }
                        $beforeQ = $db->prepare('SELECT predecessor_uid,successor_uid,link_type,lag_value FROM project_schedule_links WHERE schedule_id=? AND successor_uid=? ORDER BY predecessor_uid');
                        $beforeQ->execute([$newScheduleId,$uid]); $before = $beforeQ->fetchAll();
                        $existingLagQ = $db->prepare('SELECT lag_value FROM project_schedule_links WHERE schedule_id=? AND predecessor_uid=? AND successor_uid=? LIMIT 1');
                        $existingLagQ->execute([$newScheduleId,$predUid,$uid]);
                        $existingLag = $existingLagQ->fetchColumn();
                        $lagValue = $existingLag === false ? 0 : (int)$existingLag;
                        $db->prepare('DELETE FROM project_schedule_links WHERE schedule_id=? AND predecessor_uid=? AND successor_uid=?')
                            ->execute([$newScheduleId,$predUid,$uid]);
                        $db->prepare('INSERT INTO project_schedule_links(schedule_id,predecessor_uid,successor_uid,link_type,lag_value) VALUES(?,?,?,?,?)')
                            ->execute([$newScheduleId,$predUid,$uid,$type,$lagValue]);
                        $afterQ = $db->prepare('SELECT predecessor_uid,successor_uid,link_type,lag_value FROM project_schedule_links WHERE schedule_id=? AND successor_uid=? ORDER BY predecessor_uid');
                        $afterQ->execute([$newScheduleId,$uid]); $after = $afterQ->fetchAll();
                        $notice = 'Đã cập nhật quan hệ trước–sau trong phiên MPP mới. Ngày kế hoạch không tự dịch chuyển.';
                    } else {
                        if ($predUid === '') throw new RuntimeException(qltk_t('Thiếu công việc tiền nhiệm cần gỡ.'));
                        $beforeQ = $db->prepare('SELECT predecessor_uid,successor_uid,link_type,lag_value FROM project_schedule_links WHERE schedule_id=? AND successor_uid=? ORDER BY predecessor_uid');
                        $beforeQ->execute([$newScheduleId,$uid]); $before = $beforeQ->fetchAll();
                        $del = $db->prepare('DELETE FROM project_schedule_links WHERE schedule_id=? AND predecessor_uid=? AND successor_uid=?');
                        $del->execute([$newScheduleId,$predUid,$uid]);
                        if ($del->rowCount() < 1) throw new RuntimeException(qltk_t('Quan hệ predecessor cần gỡ không còn tồn tại.'));
                        $afterQ = $db->prepare('SELECT predecessor_uid,successor_uid,link_type,lag_value FROM project_schedule_links WHERE schedule_id=? AND successor_uid=? ORDER BY predecessor_uid');
                        $afterQ->execute([$newScheduleId,$uid]); $after = $afterQ->fetchAll();
                        $notice = 'Đã gỡ quan hệ trước–sau trong phiên MPP mới.';
                    }
                    $db->prepare('INSERT INTO project_schedule_change_log(project_id,schedule_id,source_schedule_id,task_uid,task_name,changed_by,change_reason,before_json,after_json) VALUES(?,?,?,?,?,?,?,?,?)')
                        ->execute([$projectId,$newScheduleId,$scheduleId,$uid,(string)$task['task_name'],(int)$_SESSION['uid'],$reason,json_encode(['predecessors'=>$before],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),json_encode(['predecessors'=>$after],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
                }
                schedule_refresh_version_meta($db,$newScheduleId);
                $db->commit();
                header('Location: schedule.php?project_id='.$projectId.'&schedule_id='.$newScheduleId.'&edited=1#task-'.$taskId);
                exit;
            } elseif ($action === 'link_packages') {
                $taskId = (int)($_POST['task_id'] ?? 0);
                $packageIds = isset($_POST['package_ids']) && is_array($_POST['package_ids'])
                    ? array_values(array_unique(array_filter(array_map('intval', $_POST['package_ids']))))
                    : [];
                $q = $db->prepare('SELECT s.project_id,t.is_summary,t.schedule_id FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.id=?');
                $q->execute([$taskId]);
                $taskScope = $q->fetch();
                if (!$taskScope) throw new RuntimeException(qltk_t('Không tìm thấy đầu việc MPP.'));
                $projectId = (int)$taskScope['project_id'];
                if ((int)$taskScope['is_summary'] === 1) throw new RuntimeException(qltk_t('Chỉ liên kết gói với đầu việc chi tiết, không liên kết vào dòng nhóm WBS.'));
                if (!in_array($projectId, $leadProjectIds, true)) throw new RuntimeException(qltk_t('Chỉ CNDA được phân công mới được quản lý Project này.'));
                if ($packageIds) {
                    $marks = implode(',', array_fill(0, count($packageIds), '?'));
                    $check = $db->prepare('SELECT COUNT(*) FROM design_release_packages WHERE project_id=? AND id IN ('.$marks.')');
                    $check->execute(array_merge([$projectId], $packageIds));
                    if ((int)$check->fetchColumn() !== count($packageIds)) throw new RuntimeException(qltk_t('Tất cả gói liên kết phải thuộc cùng dự án với tiến độ MPP.'));
                }
                $db->beginTransaction();
                $db->prepare('DELETE FROM project_schedule_task_packages WHERE schedule_task_id=?')->execute([$taskId]);
                $insLink = $db->prepare('INSERT INTO project_schedule_task_packages(schedule_task_id,package_id,linked_by) VALUES(?,?,?)');
                foreach ($packageIds as $packageId) $insLink->execute([$taskId,$packageId,(int)$_SESSION['uid']]);
                $db->commit();
                header('Location: schedule.php?project_id='.$projectId.'&schedule_id='.(int)($_POST['schedule_id'] ?? $taskScope['schedule_id']).'#task-'.$taskId);
                exit;
            }
        } catch (Throwable $e) {
            if (isset($diagLog)) {
                $diagLog('exception_caught', [
                    'stage_before_exception' => $diagStage ?? 'unknown',
                    'exception_class' => get_class($e),
                    'message' => substr($e->getMessage(), 0, 700),
                    'file' => basename($e->getFile()),
                    'line' => $e->getLine()
                ]);
            }
            if ($db->inTransaction()) $db->rollBack();
            $error = $e->getMessage();
        }
    }
}
if ($isSystemAdmin || $isDirector) {
    // GĐB có quyền xem MPP của mọi dự án; quyền ghi vẫn chỉ dành cho Admin/CN.
    $projects = $db->query('SELECT id,code,name FROM projects WHERE archived_at IS NULL ORDER BY name')->fetchAll();
} elseif ($viewProjectIds) {
    // CN xem các dự án được giao; CV xem các dự án có phân công chuyên viên.
    // Việc xem MPP không phụ thuộc ánh xạ WBS và không cấp quyền nhập/sửa.
    $marks = implode(',', array_fill(0, count($viewProjectIds), '?'));
    $q = $db->prepare('SELECT id,code,name FROM projects WHERE id IN ('.$marks.') AND archived_at IS NULL ORDER BY name');
    $q->execute($viewProjectIds); $projects = $q->fetchAll();
} else {
    $projects = [];
}
$projectId = (int)($_GET['project_id'] ?? ($projects[0]['id'] ?? 0));
$project = null;
foreach ($projects as $p) if ((int)$p['id'] === $projectId) $project = $p;
if ($projectId > 0 && !$project) $projectId = 0;
$canEditSchedule = $projectId > 0 && in_array($projectId, $leadProjectIds, true);
$schedules = [];
if ($project) {
    $q = $db->prepare('SELECT * FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC');
    $q->execute([$projectId]); $schedules = $q->fetchAll();
}
$scheduleId = (int)($_GET['schedule_id'] ?? ($schedules[0]['id'] ?? 0));
$schedule = null;
foreach ($schedules as $s) if ((int)$s['id'] === $scheduleId) $schedule = $s;
$tasks = []; $linksBySuccessor = []; $linkTypeCounts = []; $taskPackages = []; $releasePackages = []; $changeLogsByUid = [];
if ($schedule) {
    $q = $db->prepare('SELECT t.* FROM project_schedule_tasks t WHERE t.schedule_id=? ORDER BY t.sort_order');
    $q->execute([$scheduleId]); $tasks = $q->fetchAll();
    $q = $db->prepare('SELECT sp.schedule_task_id,p.id package_id,p.package_code,p.title,p.status,p.released_at
        FROM project_schedule_task_packages sp
        JOIN project_schedule_tasks t ON t.id=sp.schedule_task_id
        JOIN design_release_packages p ON p.id=sp.package_id
        WHERE t.schedule_id=? ORDER BY p.created_at DESC,p.id DESC');
    $q->execute([$scheduleId]);
    foreach ($q->fetchAll() as $pkg) $taskPackages[(int)$pkg['schedule_task_id']][] = $pkg;
    $q = $db->prepare('SELECT id,package_code,title,status FROM design_release_packages WHERE project_id=? ORDER BY created_at DESC,id DESC');
    $q->execute([$projectId]); $releasePackages = $q->fetchAll();
    $q = $db->prepare('SELECT l.*,p.task_name predecessor_name FROM project_schedule_links l LEFT JOIN project_schedule_tasks p ON p.schedule_id=l.schedule_id AND p.external_uid=l.predecessor_uid WHERE l.schedule_id=?');
    $q->execute([$scheduleId]);
    foreach ($q->fetchAll() as $link) $linksBySuccessor[$link['successor_uid']][] = $link;
    $q = $db->prepare('SELECT link_type,COUNT(*) AS total FROM project_schedule_links WHERE schedule_id=? GROUP BY link_type ORDER BY link_type');
    $q->execute([$scheduleId]); $linkTypeCounts = $q->fetchAll();
    $q = $db->prepare('SELECT task_uid,task_name,changed_at,change_reason,before_json,after_json FROM project_schedule_change_log WHERE project_id=? ORDER BY changed_at DESC,id DESC LIMIT 200');
    $q->execute([$projectId]);
    foreach ($q->fetchAll() as $log) $changeLogsByUid[(string)$log['task_uid']][] = $log;
}
$scheduleDiff = null;
if ($schedule && count($schedules) > 1) {
    $currentIndex = -1;
    foreach ($schedules as $i => $row) if ((int)$row['id'] === $scheduleId) { $currentIndex = $i; break; }
    if ($currentIndex >= 0 && isset($schedules[$currentIndex + 1])) {
        $previousScheduleId = (int)$schedules[$currentIndex + 1]['id'];
        $q = $db->prepare('SELECT external_uid,outline_number,task_name,is_summary,start_at,finish_at,duration_text FROM project_schedule_tasks WHERE schedule_id=?');
        $q->execute([$previousScheduleId]); $previousTasks = $q->fetchAll();
        $q->execute([$scheduleId]); $currentTasks = $q->fetchAll();        $previousMap = []; foreach ($previousTasks as $row) $previousMap[(string)$row['external_uid']] = $row;
        $currentMap = []; foreach ($currentTasks as $row) $currentMap[(string)$row['external_uid']] = $row;
        $added = 0; $changed = 0; $removed = 0;
        foreach ($currentMap as $uid => $row) {
            if (!isset($previousMap[$uid])) { $added++; continue; }
            $oldRow = $previousMap[$uid];
            foreach (['outline_number','task_name','is_summary','start_at','finish_at','duration_text'] as $field) {
                if ((string)$row[$field] !== (string)$oldRow[$field]) { $changed++; break; }
            }
        }
        foreach ($previousMap as $uid => $row) if (!isset($currentMap[$uid])) $removed++;
        $scheduleDiff = ['previous'=>$schedules[$currentIndex + 1]['source_filename'],'added'=>$added,'changed'=>$changed,'removed'=>$removed];
    }
}
$lateTasks = []; $upcomingTasks = []; $unlinkedTasks = []; $actualMissingTasks = []; $actualReportedTasks = 0;
if ($schedule) {
    $today = date('Y-m-d');
    $soon = date('Y-m-d', strtotime('+14 days'));
    foreach ($tasks as $task) {
        if ((int)$task['is_summary'] === 1) continue;
        $finishDate = !empty($task['finish_at']) ? date('Y-m-d', strtotime($task['finish_at'])) : '';
        $percent = $task['actual_percent_complete'] !== null ? (float)$task['actual_percent_complete'] : (float)$task['percent_complete'];
        if ($task['actual_percent_complete'] !== null) $actualReportedTasks++; else $actualMissingTasks[] = $task;
        if ($finishDate !== '' && $finishDate < $today && $percent < 100) $lateTasks[] = $task;
        elseif ($finishDate !== '' && $finishDate >= $today && $finishDate <= $soon && $percent < 100) $upcomingTasks[] = $task;
        if (empty($taskPackages[(int)$task['id']])) $unlinkedTasks[] = $task;
    }
}
if (isset($_GET['created'])) $notice = 'Đã tạo khung tiến độ mới trong QLTK. Hãy thêm các nhóm WBS và đầu việc để hoàn thiện kế hoạch.';
if (isset($_GET['imported'])) $notice = 'Đã nhập tiến độ MPP. Các liên kết gói phát hành được kế thừa theo UID nếu đầu việc còn tồn tại; hãy rà soát các cảnh báo và liên kết mới.';
if (isset($_GET['edited'])) $notice = 'Đã cập nhật tiến độ trong một phiên MPP mới; lịch sử trước đó được giữ nguyên.';
?>
<!doctype html>
<html lang="<?=sh(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=qltk_t('Tiến độ Project · QLTK')?></title>
<style>
:root{--blue:#1458a6;--ink:#18304e;--muted:#63758a;--line:#dce4ee;--bg:#f3f6fb}
*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px;display:flex;justify-content:space-between;align-items:center;gap:12px}main{max-width:1400px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:15px;box-shadow:0 3px 12px #17375e08}h1{font-size:21px;margin:0 0 4px}h2{font-size:17px;margin:0 0 12px}.muted{color:var(--muted)}label{display:block;font-weight:600;margin:10px 0 5px}input,select{width:100%;padding:10px;border:1px solid #cbd6e4;border-radius:8px;background:#fff;color:var(--ink)}button,.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:8px;padding:10px 14px;font-weight:600;text-decoration:none;cursor:pointer}button.secondary,.btn.secondary{background:#eef4fb;color:var(--blue);border:1px solid #d3e1f1}.row{display:flex;gap:12px;align-items:end;flex-wrap:wrap}.row>div{flex:1;min-width:190px}.notice{padding:11px 13px;background:#eef6ff;border:1px solid #d2e4fa;border-radius:9px;margin:10px 0}.error{padding:11px 13px;background:#fff0f0;color:#8e2525;border-radius:9px;margin:10px 0}.stats{display:flex;gap:10px;flex-wrap:wrap;margin:12px 0}.stat{padding:9px 12px;border:1px solid var(--line);border-radius:9px;background:#fafcff}.tablewrap{overflow:auto;max-height:70vh;border:1px solid var(--line);border-radius:9px}table{width:100%;border-collapse:collapse;min-width:950px}th,td{padding:9px 10px;border-bottom:1px solid #edf1f6;text-align:left;vertical-align:top}th{position:sticky;top:0;background:#f6f8fb;z-index:1;color:#52657c;font-size:12px}td{font-size:13px}.small{font-size:12px;color:var(--muted)}.taskname{min-width:290px}.summary{font-weight:700;background:#f9fbfe}.indent{display:inline-block}.tag{display:inline-block;padding:3px 7px;border-radius:6px;background:#f0f4f8;color:#53667c;font-size:11px}.linked{color:#187044;font-weight:600}.linked a{color:#1458a6;text-decoration:none}.linked a:hover{text-decoration:underline}.unlinked{color:#9a6a16}details{margin-top:7px}details summary{cursor:pointer;color:#284766;padding:4px 0}.taskform{display:flex;gap:5px;min-width:290px}.taskform select{min-width:190px;padding:6px}.taskform button{padding:7px 9px;font-size:12px}@media(max-width:650px){header{padding:12px;align-items:flex-start;flex-direction:column}main{margin:12px auto}.card{padding:13px}}
</style></head><body>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'schedule', (string)($cfg['app_name'] ?? 'QLTK')); ?>
<main>
<?php if($error):?><div class="error"><?=sh($error)?></div><?php endif?>
<?php if($notice):?><div class="notice"><?=sh($notice)?></div><?php endif?>
<div class="row" style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap"><a class="btn" href="schedule.php?project_id=<?=sh($projectId)?>&amp;schedule_id=<?=sh($scheduleId)?>" aria-current="page" ><?=qltk_t('Tiến độ MPP')?></a><a class="btn secondary" href="project_structure.php?project_id=<?=sh($projectId)?>&amp;schedule_id=<?=sh($scheduleId)?>" ><?=qltk_t('Ánh xạ WBS &amp; cấu trúc')?></a></div>
<section class="card"><h2><?=qltk_t('1. Tạo tiến độ trực tiếp trong QLTK')?></h2>
<p class="muted"><?=qltk_t('Không cần Microsoft Project. Tạo khung tiến độ, sau đó thêm các nhóm WBS và đầu việc, khai báo thời gian, thời lượng, quan hệ trước–sau và tiến độ ngay trong QLTK.')?></p>
<?php if($canManageProject):?>
<form method="post"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="create_native_schedule">
<div class="row"><div><label><?=qltk_t('Dự án QLTK')?></label><select name="project_id" required><?php foreach($projects as $p):?><option value="<?=sh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=sh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div>
<div><label><?=qltk_t('Tên tiến độ')?></label><input name="schedule_title" maxlength="255" required placeholder="<?=htmlspecialchars(qltk_t('Ví dụ: Tiến độ tổng thể thiết kế'),ENT_QUOTES,'UTF-8')?>"></div>
<div><label><?=qltk_t('Ngày bắt đầu')?></label><input type="date" name="source_start"></div><div><label><?=qltk_t('Ngày kết thúc dự kiến')?></label><input type="date" name="source_finish"></div>
<div style="flex:0 0 auto"><button type="submit"><?=qltk_t('Tạo tiến độ QLTK')?></button></div></div></form>
<?php else:?><p class="muted"><?=qltk_t('Chỉ CNDA được phân công dự án mới có quyền tạo hoặc điều chỉnh tiến độ.')?></p><?php endif?>
</section>
<section class="card"><h2><?=qltk_t('2. Nhập tiến độ từ Microsoft Project (tùy chọn)')?></h2><p class="muted"><?=qltk_t('Nếu đã có file Microsoft Project, bạn vẫn có thể nhập XML để tiếp tục sử dụng dữ liệu hiện hữu. Đây là phương án chuyển đổi tùy chọn, không bắt buộc. QLTK lưu các đầu việc, WBS, ngày kế hoạch và quan hệ predecessor; không tự coi phần trăm hoàn thành trong file là tiến độ thực tế.')?></p>
<?php if($canManageProject):?>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="import_schedule">
<div class="row"><div><label>Dự án QLTK</label><select name="project_id" required><?php foreach($projects as $p):?><option value="<?=sh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=sh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><div><label><?=qltk_t('File tiến độ XML')?></label><input type="file" name="schedule_xml" accept=".xml,text/xml,application/xml" required></div><div style="flex:0 0 auto"><button type="submit"><?=qltk_t('Nhập tiến độ')?></button></div></div>
</form>
<?php else:?><p class="muted"><?=qltk_t('Tài khoản hiện tại có quyền xem.')?></p><?php endif?>
</section>
<section class="card"><h2><?=qltk_t('3. Danh sách phiên bản tiến độ')?></h2>
<form method="get" class="row"><div><label><?=qltk_t('Chọn dự án')?></label><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=sh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=sh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div>
<?php if($schedules):?><div><label><?=qltk_t('Phiên bản tiến độ')?></label><select name="schedule_id" onchange="this.form.submit()"><?php foreach($schedules as $s):?><option value="<?=sh($s['id'])?>" <?=$scheduleId===(int)$s['id']?'selected':''?>><?=sh(date('d/m/Y H:i',strtotime($s['imported_at'])).' · '.$s['source_filename'])?></option><?php endforeach?></select></div><?php endif?></form>
<?php if(!$project):?><p class="muted"><?=qltk_t('Chưa có dự án. Hãy tạo dự án trước.')?></p>
<?php elseif(!$schedule):?><p class="muted"><?=qltk_t('Dự án này chưa có phiên bản tiến độ nào.')?></p>
<?php else:?>
<div class="stats"><div class="stat"><b><?=sh($schedule['task_count'])?></b> <?=qltk_t('đầu việc / dòng WBS')?></div><div class="stat"><b><?=sh($schedule['link_count'])?></b> <?=qltk_t('quan hệ trước–sau')?><?php if($linkTypeCounts):?><div class="small"><?php foreach($linkTypeCounts as $lt):?><?=sh($lt['total'].' '.$lt['link_type'])?> · <?php endforeach?></div><?php endif?></div><div class="stat"><b><?=sh($schedule['source_start']?date('d/m/Y',strtotime($schedule['source_start'])):'—')?></b> → <b><?=sh($schedule['source_finish']?date('d/m/Y',strtotime($schedule['source_finish'])):'—')?></b></div></div>
<p class="small"><?=qltk_t('Nguồn:')?> <?=sh($schedule['source_title'] ?: $schedule['source_filename'])?> · <?=qltk_t('Tạo / nhập lúc')?> <?=sh(date('d/m/Y H:i',strtotime($schedule['imported_at'])))?>.</p>
<div class="notice"><b><?=qltk_t('Báo cáo cảnh báo tiến độ · lần nhập MPP đang xem')?></b><div class="stats"><div class="stat"><b><?=count($lateTasks)?></b> <?=qltk_t('đầu việc quá hạn, MPP ghi nhận chưa hoàn thành')?></div><div class="stat"><b><?=count($upcomingTasks)?></b> <?=qltk_t('đầu việc đến hạn trong 14 ngày')?></div><div class="stat"><b><?=count($unlinkedTasks)?></b> <?=qltk_t('đầu việc chi tiết chưa gắn gói phát hành')?></div><div class="stat"><b><?=$actualReportedTasks?></b> <?=qltk_t('đầu việc đã có tiến độ thực tế')?></div></div>
<div class="small"><?=qltk_t('Cảnh báo quá hạn ưu tiên % thực tế đã cập nhật; nếu chưa có, tạm dùng % từ file MPP và cần xác nhận. “Chưa gắn gói” là tín hiệu rà soát, không tự kết luận thiếu hồ sơ.')?></div>
<?php if($lateTasks):?><details open><summary><b><?=qltk_t('Đầu việc quá hạn')?></b></summary><?php foreach($lateTasks as $a):?><div class="small"><?=sh($a['outline_number'].' · '.$a['task_name'])?> — <?=qltk_t('Hạn:')?> <?=sh(date('d/m/Y',strtotime($a['finish_at'])))?> · <?=sh(number_format((float)$a['percent_complete'],0))?>%</div><?php endforeach?></details><?php endif?>
<?php if($upcomingTasks):?><details><summary><b><?=qltk_t('Đầu việc sắp đến hạn')?></b></summary><?php foreach($upcomingTasks as $a):?><div class="small"><?=sh($a['outline_number'].' · '.$a['task_name'])?> — hạn <?=sh(date('d/m/Y',strtotime($a['finish_at'])))?> · <?=sh(number_format((float)$a['percent_complete'],0))?>%</div><?php endforeach?></details><?php endif?>
<?php if($unlinkedTasks):?><details><summary><b><?=qltk_t('Đầu việc chưa gắn gói phát hành (rà soát)')?></b></summary><?php foreach($unlinkedTasks as $a):?><div class="small"><a href="#task-<?=sh($a['id'])?>"><?=sh($a['outline_number'].' · '.$a['task_name'])?></a> — <?=sh($a['finish_at']?date('d/m/Y',strtotime($a['finish_at'])):qltk_t('chưa có hạn'))?></div><?php endforeach?></details><?php endif?><?php if($actualMissingTasks):?><details><summary><b><?=qltk_t('Chưa cập nhật tiến độ thực tế')?> (<?=count($actualMissingTasks)?>)</b></summary><?php foreach($actualMissingTasks as $a):?><div class="small"><a href="#task-<?=sh($a['id'])?>"><?=sh($a['outline_number'].' · '.$a['task_name'])?></a></div><?php endforeach?></details><?php endif?></div>
<?php if($scheduleDiff):?><div class="notice"><b><?=qltk_t('So sánh với lần nhập trước:')?></b> <?=sh($scheduleDiff['previous'])?><div class="stats"><div class="stat"><b><?=sh($scheduleDiff['added'])?></b> <?=qltk_t('đầu việc mới')?></div><div class="stat"><b><?=sh($scheduleDiff['changed'])?></b> <?=qltk_t('đầu việc thay đổi')?></div><div class="stat"><b><?=sh($scheduleDiff['removed'])?></b> <?=qltk_t('đầu việc không còn trong bản mới')?></div></div><span class="small"><?=qltk_t('Đây là đối chiếu theo UID của Microsoft Project. QLTK vẫn giữ nguyên các phiên bản MPP cũ và không tự xóa cấu trúc/hồ sơ đã xác nhận.')?></span></div><?php endif?>

<?php if($canEditSchedule && $schedule && (int)$schedule['id']===(int)($schedules[0]['id']??0)):?>
<div class="notice"><b><?=qltk_t('Chỉnh sửa trực tiếp trong QLTK')?></b><div class="small"><?=qltk_t('Mỗi lần lưu sẽ tạo một phiên MPP mới; phiên cũ không bị ghi đè. UID, ánh xạ WBS và liên kết gói phát hành được kế thừa.')?></div>
<form method="post" class="row" style="margin-top:10px;align-items:end">
<input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="add_task"><input type="hidden" name="project_id" value="<?=sh($projectId)?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>">
<div style="flex:2"><label><?=qltk_t('Tên đầu việc mới')?></label><input name="task_name" maxlength="500" required placeholder="<?=htmlspecialchars(qltk_t('Ví dụ: Triển khai bản vẽ mặt bằng tầng 1'),ENT_QUOTES,'UTF-8')?>"></div>
<div><label><?=qltk_t('WBS cha')?></label><select name="parent_task_id"><option value="0"><?=qltk_t('Đầu việc cấp cao nhất')?></option><?php foreach($tasks as $pt):if(empty($taskPackages[(int)$pt['id']]) && empty($pt['document_id'])):?><option value="<?=sh($pt['id'])?>"><?=sh($pt['outline_number'].' · '.$pt['task_name'])?><?=((int)$pt['is_summary']===1?' · Nhóm':' · Chuyển thành nhóm khi thêm con')?></option><?php endif;endforeach?></select></div>
<div><label><?=qltk_t('Bắt đầu')?></label><input type="datetime-local" name="start_at"></div><div><label><?=qltk_t('Kết thúc')?></label><input type="datetime-local" name="finish_at"></div>
<div><label><?=qltk_t('Thời lượng (ngày lịch)')?></label><input type="number" name="duration_days" min="0" max="36500" step="0.01" placeholder="Ví dụ: 10"></div><div><label><?=qltk_t('MPP (%)')?></label><input type="number" name="percent_complete" min="0" max="100" step="0.01" value="0"></div>
<div style="flex:0 0 auto"><button type="submit"><?=qltk_t('+ Thêm đầu việc')?></button></div>
</form></div>
<?php endif?>
<div class="tablewrap"><table><thead><tr><th>WBS</th><th><?=qltk_t('Đầu việc / giai đoạn / bộ môn')?></th><th><?=qltk_t('Kế hoạch')?></th><th><?=qltk_t('MPP nhập (%)')?></th><th><?=qltk_t('Thực tế (%)')?></th><th><?=qltk_t('Quan hệ predecessor')?></th><th><?=qltk_t('Gói phát hành thiết kế liên kết')?></th></tr></thead><tbody>
<?php foreach($tasks as $t):?><tr id="task-<?=sh($t['id'])?>" class="<?=$t['is_summary']?'summary':''?>"><td><?=sh($t['outline_number'])?></td><td class="taskname"><span class="indent" style="width:<?=min(8,(int)$t['outline_level'])*15?>px"></span><?=sh($t['task_name'])?><?php if($t['is_summary']):?> <span class="tag"><?=qltk_t('Nhóm')?></span><?php endif?>
<?php if($canEditSchedule && (int)$schedule['id']===(int)($schedules[0]['id']??0)):?>
<details><summary><?=qltk_t('Sửa đầu việc')?></summary><form method="post" style="min-width:250px">
<input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="edit_task"><input type="hidden" name="project_id" value="<?=sh($projectId)?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><input type="hidden" name="task_id" value="<?=sh($t['id'])?>">
<label><?=qltk_t('Tên đầu việc')?></label><input name="task_name" maxlength="500" required value="<?=sh($t['task_name'])?>">
<label><?=qltk_t('Bắt đầu')?></label><input type="datetime-local" name="start_at" value="<?=sh($t['start_at']?date('Y-m-d\TH:i',strtotime($t['start_at'])):'')?>">
<label><?=qltk_t('Kết thúc')?></label><input type="datetime-local" name="finish_at" value="<?=sh($t['finish_at']?date('Y-m-d\TH:i',strtotime($t['finish_at'])):'')?>">
<label><?=qltk_t('Thời lượng (ngày lịch)')?></label><input type="number" name="duration_days" min="0" max="36500" step="0.01" value="<?=sh(schedule_duration_days($t['start_at'],$t['finish_at']))?>">
<label>MPP (%)</label><input type="number" name="percent_complete" min="0" max="100" step="0.01" value="<?=sh($t['percent_complete'])?>">
<label><?=qltk_t('Lý do điều chỉnh')?></label><textarea name="change_reason" rows="2" maxlength="2000" required style="width:100%;padding:9px;border:1px solid #cbd6e4;border-radius:8px" placeholder="<?=htmlspecialchars(qltk_t('Ví dụ: Chậm thanh toán nên phải điều chỉnh tiến độ...'),ENT_QUOTES,'UTF-8')?>"></textarea>
<button type="submit"><?=qltk_t('Lưu phiên mới')?></button></form></details>
<form method="post" onsubmit="return confirm(<?=json_encode(qltk_t('Xóa đầu việc này trong phiên MPP mới? Quan hệ predecessor/successor của nó cũng bị gỡ trong phiên mới; các phiên bản cũ vẫn được giữ.'))?>);" style="margin-top:6px">
<input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="delete_task"><input type="hidden" name="project_id" value="<?=sh($projectId)?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><input type="hidden" name="task_id" value="<?=sh($t['id'])?>">
<button type="submit" class="secondary"><?=qltk_t('Xóa đầu việc')?></button></form>
<?php $taskLogs=$changeLogsByUid[(string)$t['external_uid']]??[];if($taskLogs):?><details><summary><?=qltk_t('Lịch sử điều chỉnh')?> (<?=count($taskLogs)?>)</summary><?php foreach($taskLogs as $log):?><div class="small" style="padding:5px 0;border-top:1px solid #edf1f6"><b><?=sh(date('d/m/Y H:i',strtotime($log['changed_at'])))?></b> — <?=sh($log['change_reason'])?><div><?=qltk_t('Trước:')?> <?=sh($log['before_json'])?></div><div><?=qltk_t('Sau:')?> <?=sh($log['after_json'])?></div></div><?php endforeach?></details><?php endif?>
<?php endif?></td><td><?=sh($t['start_at']?date('d/m/Y H:i',strtotime($t['start_at'])):'—')?> – <?=sh($t['finish_at']?date('d/m/Y H:i',strtotime($t['finish_at'])):'—')?><div class="small"><?=sh($t['duration_text'])?></div></td><td><?=sh(number_format((float)$t['percent_complete'],0))?>%</td><td><?php if($t['actual_percent_complete'] !== null):?><b><?=sh(number_format((float)$t['actual_percent_complete'],0))?>%</b><div class="small"><?=qltk_t('Chốt')?> <?=sh($t['actual_progress_at']?date('d/m/Y',strtotime($t['actual_progress_at'])):'—')?></div><?php else:?><span class="small"><?=qltk_t('Chưa cập nhật')?></span><?php endif?><?php if($canEditSchedule && (int)$schedule['id']===(int)($schedules[0]['id']??0) && (int)$t['is_summary']===0):?><details><summary><?=qltk_t('Cập nhật thực tế')?></summary><form method="post" style="min-width:190px"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="update_actual_progress"><input type="hidden" name="project_id" value="<?=sh($projectId)?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><input type="hidden" name="task_id" value="<?=sh($t['id'])?>"><label><?=qltk_t('Hoàn thành thực tế (%)')?></label><input type="number" name="actual_percent_complete" min="0" max="100" step="0.01" required value="<?=sh($t['actual_percent_complete'] !== null ? $t['actual_percent_complete'] : $t['percent_complete'])?>"><label><?=qltk_t('Ngày chốt')?></label><input type="date" name="actual_progress_at" required value="<?=sh($t['actual_progress_at'] ?: date('Y-m-d'))?>"><label><?=qltk_t('Lý do / ghi chú')?></label><textarea name="change_reason" rows="2" maxlength="2000" required style="width:100%;padding:8px;border:1px solid #cbd6e4;border-radius:8px" placeholder="<?=htmlspecialchars(qltk_t('Ví dụ: Đã hoàn thành hồ sơ TKCS bộ môn kiến trúc...'),ENT_QUOTES,'UTF-8')?>"></textarea><button type="submit"><?=qltk_t('Lưu tiến độ thực tế')?></button></form></details><?php endif?></td><td><?php $preds=$linksBySuccessor[$t['external_uid']]??[];if(!$preds):?><span class="small">—</span><?php else:foreach($preds as $ln):?><div class="small"><?=sh($ln['predecessor_name']??$ln['predecessor_uid'])?> <span class="tag"><?=sh($ln['link_type'])?></span><?php if($canEditSchedule && (int)$schedule['id']===(int)($schedules[0]['id']??0)):?><form method="post" style="display:inline" onsubmit="return confirm(<?=json_encode(qltk_t('Gỡ quan hệ predecessor này trong phiên MPP mới?'))?>)"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="remove_predecessor"><input type="hidden" name="project_id" value="<?=sh($projectId)?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><input type="hidden" name="task_id" value="<?=sh($t['id'])?>"><input type="hidden" name="predecessor_uid" value="<?=sh($ln['predecessor_uid'])?>"><input type="hidden" name="change_reason" value="Gỡ quan hệ predecessor theo rà soát tiến độ"><button type="submit" class="secondary" style="padding:3px 6px;font-size:11px"><?=qltk_t('Gỡ')?></button></form><?php endif?></div><?php endforeach;endif?><?php if($canEditSchedule && (int)$schedule['id']===(int)($schedules[0]['id']??0) && (int)$t['is_summary']===0):?><details><summary><?=qltk_t('Thêm / sửa predecessor')?></summary><form method="post" style="min-width:220px"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="add_predecessor"><input type="hidden" name="project_id" value="<?=sh($projectId)?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><input type="hidden" name="task_id" value="<?=sh($t['id'])?>"><label><?=qltk_t('Công việc tiền nhiệm')?></label><select name="predecessor_uid" required><option value=""><?=qltk_t('Chọn công việc')?></option><?php foreach($tasks as $candidate):if((int)$candidate['is_summary']===0 && (string)$candidate['external_uid']!==(string)$t['external_uid']):?><option value="<?=sh($candidate['external_uid'])?>"><?=sh($candidate['outline_number'].' · '.$candidate['task_name'])?></option><?php endif;endforeach?></select><label><?=qltk_t('Loại quan hệ')?></label><select name="link_type"><option value="FS">FS · <?=qltk_t('Kết thúc – Bắt đầu')?></option><option value="SS">SS · <?=qltk_t('Bắt đầu – Bắt đầu')?></option><option value="FF">FF · <?=qltk_t('Kết thúc – Kết thúc')?></option><option value="SF">SF · <?=qltk_t('Bắt đầu – Kết thúc')?></option></select><label><?=qltk_t('Lý do điều chỉnh')?></label><input name="change_reason" maxlength="2000" required placeholder="<?=htmlspecialchars(qltk_t('Ví dụ: Điều chỉnh trình tự triển khai'),ENT_QUOTES,'UTF-8')?>"><button type="submit"><?=qltk_t('Lưu quan hệ')?></button></form></details><?php endif?></td><td>
<?php $linkedPackages=$taskPackages[(int)$t['id']]??[];?>
<?php if($t['is_summary']):?><span class="small"><?=qltk_t('Nhóm tiến độ')?></span>
<?php else:?>
<?php if($linkedPackages):foreach($linkedPackages as $lp):?><div class="linked"><a href="release_packages.php?project_id=<?=sh($projectId)?>&package_id=<?=sh($lp['package_id'])?>"><?=sh($lp['package_code'].' · '.$lp['title'])?></a> <span class="tag"><?=sh($lp['status'])?></span></div><?php endforeach;else:?><span class="unlinked"><?=qltk_t('Chưa liên kết gói')?></span><?php endif?>
<?php if($canManageProject):?><form class="taskform" method="post"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="link_packages"><input type="hidden" name="task_id" value="<?=sh($t['id'])?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><select name="package_ids[]" multiple size="3" title="Có thể liên kết nhiều gói"><?php foreach($releasePackages as $rp):?><option value="<?=sh($rp['id'])?>" <?php foreach($linkedPackages as $lp){if((int)$lp['package_id']===(int)$rp['id']){echo 'selected';break;}}?>><?=sh($rp['package_code'].' · '.$rp['title'].' · '.$rp['status'])?></option><?php endforeach?></select><button type="submit"><?=qltk_t('Lưu gói')?></button></form><div class="small muted"><?=qltk_t('Có thể chọn nhiều gói; giữ Ctrl để chọn nhiều. Lưu danh sách mới sẽ thay thế liên kết hiện tại.')?></div><?php endif?>
<?php endif?>
</td></tr><?php endforeach?>
</tbody></table></div>
<p class="small"><?=qltk_t('MPP liên kết ở cấp gói phát hành, không liên kết trực tiếp từng bản vẽ. Nhấn mã/tên gói để mở trang chi tiết; một đầu việc có thể gắn nhiều gói và một gói có thể gắn nhiều đầu việc.')?></p>
<?php endif?></section>
</main>
<script>
(function(){
  function bindScheduleDates(form){
    var start=form.querySelector('[name="start_at"]');
    var finish=form.querySelector('[name="finish_at"]');
    var duration=form.querySelector('[name="duration_days"]');
    if(!start||!finish||!duration)return;
    function updateDuration(){
      if(!start.value||!finish.value)return;
      var a=new Date(start.value).getTime(), b=new Date(finish.value).getTime();
      if(!isFinite(a)||!isFinite(b)||b<a)return;
      duration.value=String(Number(((b-a)/86400000).toFixed(2)));
    }
    function updateFinish(){
      if(!start.value||duration.value==='')return;
      var a=new Date(start.value).getTime(), days=Number(duration.value);
      if(!isFinite(a)||!isFinite(days)||days<0)return;
      var d=new Date(a+days*86400000);
      var pad=function(v){return String(v).padStart(2,'0');};
      finish.value=d.getFullYear()+'-'+pad(d.getMonth()+1)+'-'+pad(d.getDate())+'T'+pad(d.getHours())+':'+pad(d.getMinutes());
    }
    start.addEventListener('change',function(){if(finish.value)updateDuration();else updateFinish();});
    finish.addEventListener('change',updateDuration);
    duration.addEventListener('input',updateFinish);
  }
  document.querySelectorAll('form').forEach(bindScheduleDates);
})();
</script>
</body></html>