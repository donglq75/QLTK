<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
$cfgFile = __DIR__ . '/config.php';
if (!file_exists($cfgFile)) { http_response_code(503); exit('Chưa cấu hình QLTK.'); }
$cfg = require $cfgFile;
try {
    $db = new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) { http_response_code(503); exit('Không kết nối được database QLTK.'); }
function sh($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function schedule_csrf() {
    if (empty($_SESSION['schedule_csrf'])) $_SESSION['schedule_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['schedule_csrf'];
}
if (empty($_SESSION['uid'])) { header('Location: index.php'); exit; }
$isSystemAdmin = (($_SESSION['role'] ?? '') === 'admin');
$roleQ = $db->prepare("SELECT project_id FROM project_user_roles WHERE user_id=? AND role_key='project_lead' AND active=1 AND project_id IS NOT NULL");
$roleQ->execute([(int)$_SESSION['uid']]);
$leadProjectIds = array_values(array_unique(array_map('intval', $roleQ->fetchAll(PDO::FETCH_COLUMN))));
$directorQ = $db->prepare("SELECT COUNT(*) FROM project_user_roles WHERE user_id=? AND role_key='director' AND active=1");
$directorQ->execute([(int)$_SESSION['uid']]);
$isDirector = (int)$directorQ->fetchColumn() > 0;
$canManageProject = count($leadProjectIds) > 0;
$canViewAllProjects = $isSystemAdmin || $isDirector;
$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)($_SESSION['schedule_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
        $error = 'Phiên biểu mẫu hết hạn. Hãy tải lại trang.';
    } elseif (in_array((string)($_POST['action'] ?? ''), ['approve_schedule','reject_schedule'], true) && !$isDirector) {
        $error = 'Chỉ GĐB được phê duyệt hoặc từ chối tiến độ MPP.';
    } elseif (!in_array((string)($_POST['action'] ?? ''), ['approve_schedule','reject_schedule'], true) && !$canManageProject) {
        $error = 'Chỉ CNDA được phân công dự án mới được khởi tạo, điều chỉnh tiến độ và liên kết hồ sơ.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'submit_schedule') {
                $projectId = (int)($_POST['project_id'] ?? 0);
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                if (!in_array($projectId, $leadProjectIds, true)) throw new RuntimeException('Bạn không được quản lý Project này.');
                $q = $db->prepare('SELECT approval_status FROM project_schedules WHERE id=? AND project_id=?');
                $q->execute([$scheduleId, $projectId]); $status = $q->fetchColumn();
                if (!$status) throw new RuntimeException('Không tìm thấy phiên MPP.');
                if (!in_array($status, ['draft','rejected'], true)) throw new RuntimeException('Chỉ phiên MPP ở trạng thái Nháp hoặc Bị từ chối mới được trình GĐB.');
                $db->beginTransaction();
                $db->prepare("UPDATE project_schedules SET approval_status='pending_approval',submitted_by=?,submitted_at=NOW(),approved_by=NULL,approved_at=NULL,approval_note='' WHERE id=?")->execute([(int)$_SESSION['uid'],$scheduleId]);
                $db->prepare("INSERT INTO project_schedule_approval_events(schedule_id,event_key,actor_id,note) VALUES(?,'submitted',?,?)")->execute([$scheduleId,(int)$_SESSION['uid'],trim((string)($_POST['approval_note']??''))]);
                $db->commit();
                header('Location: schedule.php?project_id='.$projectId.'&schedule_id='.$scheduleId.'&submitted=1'); exit;
            } elseif ($action === 'approve_schedule' || $action === 'reject_schedule') {
                $scheduleId = (int)($_POST['schedule_id'] ?? 0);
                $q = $db->prepare('SELECT project_id,approval_status FROM project_schedules WHERE id=?');
                $q->execute([$scheduleId]); $row = $q->fetch();
                if (!$row) throw new RuntimeException('Không tìm thấy phiên MPP.');
                if ($row['approval_status'] !== 'pending_approval') throw new RuntimeException('Phiên MPP không ở trạng thái chờ GĐB phê duyệt.');
                $decision = $action === 'approve_schedule' ? 'approved' : 'rejected';
                $note = trim((string)($_POST['approval_note'] ?? ''));
                if ($decision === 'rejected' && $note === '') throw new RuntimeException('GĐB cần ghi rõ lý do từ chối để CNDA hoàn thiện.');
                $db->beginTransaction();
                if ($decision === 'approved') {
                // Promote the reviewed WBS mappings into canonical Project master data only after GĐB approval.
                $mappingQ = $db->prepare("SELECT m.*,t.external_uid,t.sort_order FROM project_wbs_mappings m JOIN project_schedule_tasks t ON t.id=m.schedule_task_id WHERE t.schedule_id=? AND m.mapping_status='confirmed' ORDER BY t.sort_order");
                $mappingQ->execute([$scheduleId]);
                foreach ($mappingQ->fetchAll() as $mapping) {
                    $type = (string)$mapping['target_type'];
                    $code = trim((string)$mapping['target_code']);
                    $name = trim((string)$mapping['target_name']);
                    $targetId = null;
                    if ($type === 'area' && $code !== '' && $name !== '') {
                        $up = $db->prepare('INSERT INTO project_areas(project_id,code,name,sort_order) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)');
                        $up->execute([(int)$row['project_id'],$code,$name,(int)$mapping['sort_order']]);
                        $find = $db->prepare('SELECT id FROM project_areas WHERE project_id=? AND code=?');
                        $find->execute([(int)$row['project_id'],$code]); $targetId = (int)$find->fetchColumn();
                    } elseif ($type === 'building' && $code !== '' && $name !== '') {
                        $areaId = null;
                        if (trim((string)$mapping['parent_code']) !== '') {
                            $findArea = $db->prepare('SELECT id FROM project_areas WHERE project_id=? AND code=?');
                            $findArea->execute([(int)$row['project_id'],trim((string)$mapping['parent_code'])]);
                            $areaId = $findArea->fetchColumn() ?: null;
                        }
                        $up = $db->prepare('INSERT INTO project_buildings(project_id,area_id,code,name,sort_order) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE area_id=VALUES(area_id),name=VALUES(name)');
                        $up->execute([(int)$row['project_id'],$areaId,$code,$name,(int)$mapping['sort_order']]);
                        $find = $db->prepare('SELECT id FROM project_buildings WHERE project_id=? AND code=?');
                        $find->execute([(int)$row['project_id'],$code]); $targetId = (int)$find->fetchColumn();
                    } elseif ($type === 'stage' && $code !== '' && $name !== '') {
                        $up = $db->prepare('INSERT INTO project_stages(project_id,stage_code,stage_name,sort_order,source_schedule_id,source_task_uid) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE stage_name=VALUES(stage_name),source_schedule_id=VALUES(source_schedule_id),source_task_uid=VALUES(source_task_uid)');
                        $up->execute([(int)$row['project_id'],$code,$name,(int)$mapping['sort_order'],$scheduleId,(string)$mapping['external_uid']]);
                        $find = $db->prepare('SELECT id FROM project_stages WHERE project_id=? AND stage_code=?');
                        $find->execute([(int)$row['project_id'],$code]); $targetId = (int)$find->fetchColumn();
                    } elseif ($type === 'discipline' && (int)$mapping['target_id'] > 0) {
                        $db->prepare('INSERT IGNORE INTO project_disciplines(project_id,discipline_id) VALUES(?,?)')->execute([(int)$row['project_id'],(int)$mapping['target_id']]);
                        $targetId = (int)$mapping['target_id'];
                    } elseif (($type === 'consultant' || $type === 'contractor') && $code !== '' && $name !== '') {
                        $table = $type === 'consultant' ? 'project_consultants' : 'project_contractors';
                        $up = $db->prepare("INSERT INTO {$table}(project_id,code,name,source_schedule_id,source_task_uid) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name),source_schedule_id=VALUES(source_schedule_id),source_task_uid=VALUES(source_task_uid)");
                        $up->execute([(int)$row['project_id'],$code,$name,$scheduleId,(string)$mapping['external_uid']]);
                        $find = $db->prepare("SELECT id FROM {$table} WHERE project_id=? AND code=?");
                        $find->execute([(int)$row['project_id'],$code]); $targetId = (int)$find->fetchColumn();
                    }
                    if ($targetId !== null) {
                        $db->prepare('UPDATE project_wbs_mappings SET target_id=? WHERE schedule_task_id=?')->execute([$targetId,(int)$mapping['schedule_task_id']]);
                    }
                }
                }
                $db->prepare('UPDATE project_schedules SET approval_status=?,approved_by=?,approved_at=NOW(),approval_note=? WHERE id=?')->execute([$decision,(int)$_SESSION['uid'],$note,$scheduleId]);
                $db->prepare('INSERT INTO project_schedule_approval_events(schedule_id,event_key,actor_id,note) VALUES(?,?,?,?)')->execute([$scheduleId,$decision === 'approved' ? 'approved' : 'rejected',(int)$_SESSION['uid'],$note]);
                $db->commit();
                header('Location: schedule.php?project_id='.(int)$row['project_id'].'&schedule_id='.$scheduleId.'&decision='.$decision); exit;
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
                $projectCheck = $db->prepare('SELECT id FROM projects WHERE id=?');
                $projectCheck->execute([$projectId]);
                if (!$projectCheck->fetchColumn()) throw new RuntimeException('Hãy chọn dự án hợp lệ.');
                if (!in_array($projectId, $leadProjectIds, true)) throw new RuntimeException('Bạn không được phân công quản lý Project này.');
                if (empty($_FILES['schedule_xml']) || ($_FILES['schedule_xml']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Chưa chọn được file XML tiến độ.');
                if ((int)$_FILES['schedule_xml']['size'] > 10485760) throw new RuntimeException('File XML tối đa 10 MB.');
                $filename = (string)$_FILES['schedule_xml']['name'];
                if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'xml') throw new RuntimeException('Microsoft Project cần được xuất thành XML trước khi nhập.');
                $diagStage = 'before_xml_parse';
                $diagLog($diagStage, ['filename' => basename($filename), 'upload_size' => (int)$_FILES['schedule_xml']['size']]);
                if (!function_exists('simplexml_load_file')) throw new RuntimeException('Hosting chưa bật PHP SimpleXML. Hãy bật extension SimpleXML trong DirectAdmin.');
                libxml_use_internal_errors(true);
                $xml = @simplexml_load_file((string)$_FILES['schedule_xml']['tmp_name'], 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
                if (!$xml) {
                    $xmlErrors = [];
                    foreach (array_slice(libxml_get_errors(), 0, 5) as $xmlError) {
                        $xmlErrors[] = ['code' => $xmlError->code, 'line' => $xmlError->line, 'message' => trim($xmlError->message)];
                    }
                    $diagLog('xml_parse_failed', ['xml_errors' => json_encode($xmlErrors, JSON_UNESCAPED_UNICODE)]);
                    throw new RuntimeException('Không đọc được XML. Hãy xuất lại từ Microsoft Project bằng định dạng XML.');
                }
                libxml_clear_errors();
                $diagStage = 'xml_parsed';
                $diagLog($diagStage);
                $ns = 'http://schemas.microsoft.com/project';
                $xml->registerXPathNamespace('m', $ns);
                $taskNodes = $xml->xpath('/m:Project/m:Tasks/m:Task');
                if (!$taskNodes || count($taskNodes) < 1) throw new RuntimeException('XML không có danh sách công việc Microsoft Project.');
                $diagStage = 'tasks_detected';
                $diagLog($diagStage, ['task_nodes' => count($taskNodes)]);
                $read = function($node, $field) use ($ns) {
                    $children = $node->children($ns);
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
                $ins = $db->prepare("INSERT INTO project_schedules(project_id,source_filename,source_title,source_hash,source_start,source_finish,task_count,link_count,imported_by,approval_status) VALUES(?,?,?,?,?,?,?,?,?,'draft')");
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
                }
                $diagStage = 'before_commit';
                $diagLog($diagStage, ['tasks_inserted' => $order, 'links_inserted' => $linkCount, 'schedule_id' => $scheduleId]);
                $db->prepare('UPDATE project_schedules SET link_count=? WHERE id=?')->execute([$linkCount, $scheduleId]);
                $db->commit();
                $diagStage = 'committed';
                $diagLog($diagStage, ['tasks_inserted' => $order, 'links_inserted' => $linkCount, 'schedule_id' => $scheduleId]);
                header('Location: schedule.php?project_id='.$projectId.'&schedule_id='.$scheduleId.'&imported=1');
                exit;
            } elseif ($action === 'link_documents' || $action === 'link_document') {
                $taskId = (int)($_POST['task_id'] ?? 0);
                $documentIds = isset($_POST['document_ids']) && is_array($_POST['document_ids'])
                    ? array_values(array_unique(array_filter(array_map('intval', $_POST['document_ids']))))
                    : [];
                if ($action === 'link_document' && (int)($_POST['document_id'] ?? 0) > 0) $documentIds[] = (int)$_POST['document_id'];
                $q = $db->prepare('SELECT s.project_id FROM project_schedule_tasks t JOIN project_schedules s ON s.id=t.schedule_id WHERE t.id=?');
                $q->execute([$taskId]);
                $projectId = (int)$q->fetchColumn();
                if (!$projectId) throw new RuntimeException('Không tìm thấy đầu việc Project.');
                if (!$isSystemAdmin && !in_array($projectId, $leadProjectIds, true)) throw new RuntimeException('Bạn không được phân công quản lý Project này.');
                if ($documentIds) {
                    $marks = implode(',', array_fill(0, count($documentIds), '?'));
                    $check = $db->prepare('SELECT COUNT(*) FROM documents WHERE project_id=? AND id IN ('.$marks.')');
                    $check->execute(array_merge([$projectId], $documentIds));
                    if ((int)$check->fetchColumn() !== count($documentIds)) throw new RuntimeException('Tất cả hồ sơ liên kết phải thuộc cùng dự án với tiến độ.');
                }
                $db->beginTransaction();
                $db->prepare('DELETE FROM project_schedule_task_documents WHERE schedule_task_id=?')->execute([$taskId]);
                $insLink = $db->prepare('INSERT INTO project_schedule_task_documents(schedule_task_id,document_id,linked_by) VALUES(?,?,?)');
                foreach ($documentIds as $documentId) $insLink->execute([$taskId,$documentId,(int)$_SESSION['uid']]);
                $db->prepare('UPDATE project_schedule_tasks SET document_id=? WHERE id=?')->execute([$documentIds[0] ?? null,$taskId]);
                $db->commit();
                header('Location: schedule.php?project_id='.$projectId.'&schedule_id='.(int)($_POST['schedule_id'] ?? 0).'#task-'.$taskId);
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
if ($canViewAllProjects) {
    $projects = $db->query('SELECT id,code,name FROM projects ORDER BY name')->fetchAll();
} elseif ($leadProjectIds) {
    $marks = implode(',', array_fill(0, count($leadProjectIds), '?'));
    $q = $db->prepare('SELECT id,code,name FROM projects WHERE id IN ('.$marks.') ORDER BY name');
    $q->execute($leadProjectIds); $projects = $q->fetchAll();
} else {
    $projects = [];
}
$projectId = (int)($_GET['project_id'] ?? ($projects[0]['id'] ?? 0));
$project = null;
foreach ($projects as $p) if ((int)$p['id'] === $projectId) $project = $p;
$schedules = [];
if ($project) {
    $q = $db->prepare('SELECT * FROM project_schedules WHERE project_id=? ORDER BY imported_at DESC,id DESC');
    $q->execute([$projectId]); $schedules = $q->fetchAll();
}
$scheduleId = (int)($_GET['schedule_id'] ?? ($schedules[0]['id'] ?? 0));
$schedule = null;
foreach ($schedules as $s) if ((int)$s['id'] === $scheduleId) $schedule = $s;
$tasks = []; $linksBySuccessor = []; $documents = []; $linkTypeCounts = []; $taskDocumentMap = [];
if ($schedule) {
    $q = $db->prepare('SELECT t.*,d.doc_code,d.title doc_title FROM project_schedule_tasks t LEFT JOIN documents d ON d.id=t.document_id WHERE t.schedule_id=? ORDER BY t.sort_order');
    $q->execute([$scheduleId]); $tasks = $q->fetchAll();
    $q = $db->prepare('SELECT td.schedule_task_id,td.document_id,d.doc_code,d.title FROM project_schedule_task_documents td JOIN project_schedule_tasks t ON t.id=td.schedule_task_id JOIN documents d ON d.id=td.document_id WHERE t.schedule_id=? ORDER BY d.doc_code');
    $q->execute([$scheduleId]);
    foreach ($q->fetchAll() as $td) $taskDocumentMap[(int)$td['schedule_task_id']][] = $td;
    $q = $db->prepare('SELECT l.*,p.task_name predecessor_name FROM project_schedule_links l LEFT JOIN project_schedule_tasks p ON p.schedule_id=l.schedule_id AND p.external_uid=l.predecessor_uid WHERE l.schedule_id=?');
    $q->execute([$scheduleId]);
    foreach ($q->fetchAll() as $link) $linksBySuccessor[$link['successor_uid']][] = $link;
    $q = $db->prepare('SELECT link_type,COUNT(*) AS total FROM project_schedule_links WHERE schedule_id=? GROUP BY link_type ORDER BY link_type');
    $q->execute([$scheduleId]); $linkTypeCounts = $q->fetchAll();
    $q = $db->prepare('SELECT id,doc_code,title,stage,discipline,current_revision,current_status FROM documents WHERE project_id=? ORDER BY stage,discipline,doc_code');
    $q->execute([$projectId]); $documents = $q->fetchAll();
}
$scheduleDiff = null;
if ($schedule && count($schedules) > 1) {
    $currentIndex = -1;
    foreach ($schedules as $i => $row) if ((int)$row['id'] === $scheduleId) { $currentIndex = $i; break; }
    if ($currentIndex >= 0 && isset($schedules[$currentIndex + 1])) {
        $previousScheduleId = (int)$schedules[$currentIndex + 1]['id'];
        $q = $db->prepare('SELECT external_uid,outline_number,task_name,is_summary,start_at,finish_at,duration_text FROM project_schedule_tasks WHERE schedule_id=?');
        $q->execute([$previousScheduleId]); $previousTasks = $q->fetchAll();
        $q->execute([$scheduleId]); $currentTasks = $q->fetchAll();
        $previousMap = []; foreach ($previousTasks as $row) $previousMap[(string)$row['external_uid']] = $row;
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
if (isset($_GET['imported'])) $notice = 'Đã nhập tiến độ Project ở trạng thái Nháp. CNDA cần rà soát WBS và trình GĐB phê duyệt.';
if (isset($_GET['submitted'])) $notice = 'Đã trình phiên MPP cho GĐB phê duyệt.';
if (isset($_GET['decision']) && $_GET['decision']==='approved') $notice = 'GĐB đã phê duyệt phiên MPP.';
if (isset($_GET['decision']) && $_GET['decision']==='rejected') $notice = 'GĐB đã từ chối phiên MPP. CNDA có thể chỉnh sửa và trình lại.';
?>
<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tiến độ Project · QLTK</title>
<style>
:root{--blue:#1458a6;--ink:#18304e;--muted:#63758a;--line:#dce4ee;--bg:#f3f6fb}
*{box-sizing:border-box}body{margin:0;background:var(--bg);font:14px Arial,sans-serif;color:var(--ink)}header{background:#fff;border-bottom:1px solid var(--line);padding:15px 22px;display:flex;justify-content:space-between;align-items:center;gap:12px}main{max-width:1400px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin-bottom:15px;box-shadow:0 3px 12px #17375e08}h1{font-size:21px;margin:0 0 4px}h2{font-size:17px;margin:0 0 12px}.muted{color:var(--muted)}label{display:block;font-weight:600;margin:10px 0 5px}input,select{width:100%;padding:10px;border:1px solid #cbd6e4;border-radius:8px;background:#fff;color:var(--ink)}button,.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:8px;padding:10px 14px;font-weight:600;text-decoration:none;cursor:pointer}button.secondary,.btn.secondary{background:#eef4fb;color:var(--blue);border:1px solid #d3e1f1}.row{display:flex;gap:12px;align-items:end;flex-wrap:wrap}.row>div{flex:1;min-width:190px}.notice{padding:11px 13px;background:#eef6ff;border:1px solid #d2e4fa;border-radius:9px;margin:10px 0}.error{padding:11px 13px;background:#fff0f0;color:#8e2525;border-radius:9px;margin:10px 0}.stats{display:flex;gap:10px;flex-wrap:wrap;margin:12px 0}.stat{padding:9px 12px;border:1px solid var(--line);border-radius:9px;background:#fafcff}.tablewrap{overflow:auto;max-height:70vh;border:1px solid var(--line);border-radius:9px}table{width:100%;border-collapse:collapse;min-width:950px}th,td{padding:9px 10px;border-bottom:1px solid #edf1f6;text-align:left;vertical-align:top}th{position:sticky;top:0;background:#f6f8fb;z-index:1;color:#52657c;font-size:12px}td{font-size:13px}.small{font-size:12px;color:var(--muted)}.taskname{min-width:290px}.summary{font-weight:700;background:#f9fbfe}.indent{display:inline-block}.tag{display:inline-block;padding:3px 7px;border-radius:6px;background:#f0f4f8;color:#53667c;font-size:11px}.linked{color:#187044;font-weight:600}.unlinked{color:#9a6a16}.taskform{display:flex;gap:5px;min-width:290px}.taskform select{min-width:190px;padding:6px}.taskform button{padding:7px 9px;font-size:12px}@media(max-width:650px){header{padding:12px;align-items:flex-start;flex-direction:column}main{margin:12px auto}.card{padding:13px}}
</style></head><body>
<?php require_once __DIR__.'/app_nav.php'; qltk_render_app_nav($db, 'project_control', (string)($cfg['app_name'] ?? 'QLTK')); qltk_render_project_control_tabs('schedule'); ?>
<main>
<?php if($error):?><div class="error"><?=sh($error)?></div><?php endif?>
<?php if($notice):?><div class="notice"><?=sh($notice)?></div><?php endif?>
<section class="card"><h2>1. Nhập tiến độ Microsoft Project</h2><p class="muted">Xuất file từ Microsoft Project dưới định dạng XML rồi nhập vào dự án tương ứng. QLTK lưu các đầu việc, WBS, ngày kế hoạch và quan hệ predecessor; không tự coi phần trăm hoàn thành trong file là tiến độ thực tế.</p>
<?php if($canManageProject):?>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="import_schedule">
<div class="row"><div><label>Dự án QLTK</label><select name="project_id" required><?php foreach($projects as $p):?><option value="<?=sh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=sh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div><div><label>File tiến độ XML</label><input type="file" name="schedule_xml" accept=".xml,text/xml,application/xml" required></div><div style="flex:0 0 auto"><button type="submit">Nhập tiến độ</button></div></div>
</form>
<?php else:?><p class="muted">Tài khoản hiện tại có quyền xem.</p><?php endif?>
</section>
<section class="card"><h2>2. Tiến độ đã nhập</h2>
<form method="get" class="row"><div><label>Chọn dự án</label><select name="project_id" onchange="this.form.submit()"><?php foreach($projects as $p):?><option value="<?=sh($p['id'])?>" <?=$projectId===(int)$p['id']?'selected':''?>><?=sh($p['code'].' · '.$p['name'])?></option><?php endforeach?></select></div>
<?php if($schedules):?><div><label>Lần nhập</label><select name="schedule_id" onchange="this.form.submit()"><?php foreach($schedules as $s):?><option value="<?=sh($s['id'])?>" <?=$scheduleId===(int)$s['id']?'selected':''?>><?=sh(date('d/m/Y H:i',strtotime($s['imported_at'])).' · '.$s['source_filename'])?></option><?php endforeach?></select></div><?php endif?></form>
<?php if(!$project):?><p class="muted">Chưa có dự án. Hãy tạo dự án trước.</p>
<?php elseif(!$schedule):?><p class="muted">Dự án này chưa có tiến độ Project được nhập.</p>
<?php else:?>
<div class="stats"><div class="stat"><b>Trạng thái: <?=sh(['draft'=>'Nháp','pending_approval'=>'Chờ GĐB phê duyệt','approved'=>'Đã phê duyệt','rejected'=>'Bị từ chối'][$schedule['approval_status']??'draft']??'Nháp')?></b></div><div class="stat"><b><?=sh($schedule['task_count'])?></b> đầu việc / dòng WBS</div><div class="stat"><b><?=sh($schedule['link_count'])?></b> quan hệ trước–sau<?php if($linkTypeCounts):?><div class="small"><?php foreach($linkTypeCounts as $lt):?><?=sh($lt['total'].' '.$lt['link_type'])?> · <?php endforeach?></div><?php endif?></div><div class="stat"><b><?=sh($schedule['source_start']?date('d/m/Y',strtotime($schedule['source_start'])):'—')?></b> → <b><?=sh($schedule['source_finish']?date('d/m/Y',strtotime($schedule['source_finish'])):'—')?></b></div></div>
<?php if($canManageProject && in_array(($schedule['approval_status']??'draft'),['draft','rejected'],true)):?><form method="post" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;margin:10px 0"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="submit_schedule"><input type="hidden" name="project_id" value="<?=sh($projectId)?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><div style="flex:1;min-width:220px"><label>Ghi chú khi trình GĐB</label><input name="approval_note" placeholder="Tóm tắt nội dung cập nhật / điểm cần lưu ý"></div><button type="submit" onclick="return confirm('Trình phiên MPP và WBS này cho GĐB phê duyệt? Sau khi trình, CNDA không thể sửa cho đến khi có kết quả.')">Trình GĐB phê duyệt</button></form><?php elseif($isDirector && ($schedule['approval_status']??'')==='pending_approval'):?><form method="post" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;margin:10px 0"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><div style="flex:1;min-width:220px"><label>Ý kiến phê duyệt / lý do từ chối</label><input name="approval_note" placeholder="Bắt buộc ghi lý do nếu từ chối"></div><button name="action" value="approve_schedule" type="submit" onclick="return confirm('Phê duyệt phiên MPP và WBS này?')">GĐB phê duyệt</button><button class="secondary" name="action" value="reject_schedule" type="submit" onclick="return confirm('Từ chối và yêu cầu CNDA hoàn thiện?')">Từ chối</button></form><?php endif?>
<p class="small">Nguồn: <?=sh($schedule['source_title'] ?: $schedule['source_filename'])?> · Nhập lúc <?=sh(date('d/m/Y H:i',strtotime($schedule['imported_at'])))?> · Dữ liệu kế hoạch từ Project.</p>
<?php if($scheduleDiff):?><div class="notice"><b>So sánh với lần nhập trước:</b> <?=sh($scheduleDiff['previous'])?><div class="stats"><div class="stat"><b><?=sh($scheduleDiff['added'])?></b> đầu việc mới</div><div class="stat"><b><?=sh($scheduleDiff['changed'])?></b> đầu việc thay đổi</div><div class="stat"><b><?=sh($scheduleDiff['removed'])?></b> đầu việc không còn trong bản mới</div></div><span class="small">Đây là đối chiếu theo UID của Microsoft Project. QLTK vẫn giữ nguyên các phiên bản MPP cũ và không tự xóa cấu trúc/hồ sơ đã xác nhận.</span></div><?php endif?>
<div class="tablewrap"><table><thead><tr><th>WBS</th><th>Đầu việc / giai đoạn / bộ môn</th><th>Kế hoạch</th><th>Quan hệ predecessor</th><th>Hồ sơ QLTK liên kết</th></tr></thead><tbody>
<?php foreach($tasks as $t):?><tr id="task-<?=sh($t['id'])?>" class="<?=$t['is_summary']?'summary':''?>"><td><?=sh($t['outline_number'])?></td><td class="taskname"><span class="indent" style="width:<?=min(8,(int)$t['outline_level'])*15?>px"></span><?=sh($t['task_name'])?><?php if($t['is_summary']):?> <span class="tag">Nhóm</span><?php endif?></td><td><?=sh($t['start_at']?date('d/m/Y',strtotime($t['start_at'])):'—')?> – <?=sh($t['finish_at']?date('d/m/Y',strtotime($t['finish_at'])):'—')?><div class="small"><?=sh($t['duration_text'])?></div></td><td><?php $preds=$linksBySuccessor[$t['external_uid']]??[];if(!$preds):?><span class="small">—</span><?php else:foreach($preds as $ln):?><div class="small"><?=sh($ln['predecessor_uid'])?> · <?=sh($ln['predecessor_name']??'UID ngoài')?> <span class="tag"><?=sh($ln['link_type'])?></span></div><?php endforeach;endif?></td><td>
<?php $linkedDocs=$taskDocumentMap[(int)$t['id']]??[];if(!$linkedDocs && !empty($t['document_id']) && !empty($t['doc_code']))$linkedDocs=[['document_id'=>$t['document_id'],'doc_code'=>$t['doc_code'],'title'=>$t['doc_title']]];?>
<?php if($t['is_summary']):?><span class="small">Nhóm tiến độ</span>
<?php elseif($canManageProject):?><form class="taskform" method="post"><input type="hidden" name="csrf" value="<?=sh(schedule_csrf())?>"><input type="hidden" name="action" value="link_documents"><input type="hidden" name="task_id" value="<?=sh($t['id'])?>"><input type="hidden" name="schedule_id" value="<?=sh($scheduleId)?>"><select name="document_ids[]" multiple size="3" title="Có thể chọn nhiều hồ sơ"><?php foreach($documents as $d):?><option value="<?=sh($d['id'])?>" <?php foreach($linkedDocs as $ld){if((int)$ld['document_id']===(int)$d['id']){echo 'selected';break;}}?>><?=sh($d['doc_code'].' · '.$d['title'])?></option><?php endforeach?></select><button type="submit">Lưu</button></form><div class="small muted">Giữ Ctrl để chọn nhiều hồ sơ</div>
<?php elseif($linkedDocs):?><?php foreach($linkedDocs as $ld):?><div class="linked"><?=sh($ld['doc_code'].' · '.$ld['title'])?></div><?php endforeach?><?php else:?><span class="unlinked">Chưa liên kết</span><?php endif?>
</td></tr><?php endforeach?>
</tbody></table></div>
<p class="small">Gợi ý: dùng cột “Hồ sơ QLTK liên kết” để nối từng đầu việc trong Project với hồ sơ được quản lý ở Danh mục hồ sơ. Mỗi lần nhập tiến độ mới được lưu thành một phiên bản nguồn riêng.</p>
<?php endif?></section>
</main></body></html>
