<?php
declare(strict_types=1);

/**
 * Create in-app notifications for workflow-selected users.
 * In-app delivery is enabled by default. An explicit disabled in_app
 * preference for an active Project Directory member suppresses delivery.
 * Email preferences do not control the in-app inbox.
 */
function qltk_create_project_notifications(PDO $db, int $projectId, string $eventKey, string $title, string $body, string $targetUrl, array $candidateUserIds, string $sourceType = '', ?int $sourceId = null): int {
    if ($projectId < 1 || !$candidateUserIds) return 0;
    $allowedEvents = ['coordination_release','document_update','action_required','review_result','external_release'];
    if (!in_array($eventKey, $allowedEvents, true)) return 0;
    if ($targetUrl === '' || preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:~i', $targetUrl) || strpos($targetUrl, '/') === 0) {
        throw new InvalidArgumentException('Notification target must be a local QLTK route.');
    }
    $candidateUserIds = array_values(array_unique(array_filter(array_map('intval', $candidateUserIds), static function ($id) { return $id > 0; })));
    if (!$candidateUserIds) return 0;
    $marks = implode(',', array_fill(0, count($candidateUserIds), '?'));
    $sql = "SELECT DISTINCT usr.id
        FROM users usr
        LEFT JOIN project_directory_members m ON m.project_id=? AND m.user_id=usr.id
        LEFT JOIN project_directory_units u ON u.id=m.unit_id AND u.project_id=m.project_id
        LEFT JOIN project_notification_preferences pref
          ON pref.project_id=m.project_id AND pref.member_id=m.id
         AND pref.event_key=? AND pref.channel_key='in_app'
        WHERE usr.id IN ($marks) AND usr.active=1
          AND (m.id IS NULL OR (m.active=1 AND u.active=1 AND (pref.id IS NULL OR pref.enabled=1)))";
    $q = $db->prepare($sql);
    $q->execute(array_merge([$projectId, $eventKey], $candidateUserIds));
    $recipients = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if (!$recipients) return 0;
    $insert = $db->prepare('INSERT INTO project_notifications(project_id,user_id,event_key,title,body,target_url,source_type,source_id) VALUES(?,?,?,?,?,?,?,?)');
    $count = 0;
    $duplicate = $db->prepare("SELECT id FROM project_notifications
        WHERE user_id=? AND event_key='action_required' AND source_id=?
          AND source_type IN ('document_file','pending_document_review') LIMIT 1");
    foreach ($recipients as $recipientId) {
        if ($eventKey === 'action_required' && $sourceType === 'document_file' && $sourceId !== null) {
            $duplicate->execute([$recipientId, $sourceId]);
            if ($duplicate->fetchColumn()) continue;
        }
        $insert->execute([$projectId,$recipientId,$eventKey,mb_substr($title,0,220,'UTF-8'),$body,$targetUrl,$sourceType,$sourceId]);
        $count++;
    }
    return $count;
}

/**
 * Backfill the current pending document queue into the inbox.
 * This makes pre-existing pending files visible after notification rollout.
 * A notification is created only once per user and pending file.
 */
function qltk_sync_pending_review_notifications(PDO $db, int $userId): int {
    if ($userId < 1) return 0;
    try {
        $rolesQ = $db->prepare("SELECT project_id,role_key FROM project_user_roles
            WHERE user_id=? AND active=1
              AND ((role_key='project_lead' AND project_id IS NOT NULL)
                OR (role_key='director' AND project_id IS NULL))");
        $rolesQ->execute([$userId]);
        $roles = $rolesQ->fetchAll(PDO::FETCH_ASSOC);
        if (!$roles) return 0;

        $pendingByProject = [];
        foreach ($roles as $role) {
            if ($role['role_key'] === 'project_lead') {
                $q = $db->prepare("SELECT f.id,f.revision,d.project_id,d.doc_code,d.title,p.code project_code,p.name project_name
                    FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id
                    WHERE d.project_id=? AND f.review_status='pending_lead'
                    ORDER BY f.uploaded_at,f.id");
                $q->execute([(int)$role['project_id']]);
            } else {
                $q = $db->query("SELECT f.id,f.revision,d.project_id,d.doc_code,d.title,p.code project_code,p.name project_name
                    FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id
                    WHERE f.review_status='pending_director'
                    ORDER BY p.code,f.uploaded_at,f.id");
            }
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $projectId = (int)$row['project_id'];
                if (!isset($pendingByProject[$projectId])) $pendingByProject[$projectId] = [];
                // A user may hold more than one eligible role; only retain the queue
                // that is actually actionable for that role.
                $pendingByProject[$projectId][$role['role_key']][(int)$row['id']] = $row;
            }
        }

        $created = 0;
        $find = $db->prepare("SELECT id FROM project_notifications
            WHERE user_id=? AND event_key='action_required'
              AND source_type='document_review_queue' AND source_id=? ORDER BY id DESC LIMIT 1");
        $insert = $db->prepare("INSERT INTO project_notifications
            (project_id,user_id,event_key,title,body,target_url,source_type,source_id)
            VALUES(?,?,'action_required',?,?,?,'document_review_queue',?)");
        $update = $db->prepare("UPDATE project_notifications SET title=?,body=?,target_url=?,read_at=NULL WHERE id=?");
        $closeOld = $db->prepare("UPDATE project_notifications SET read_at=COALESCE(read_at,NOW())
            WHERE user_id=? AND event_key='action_required'
              AND source_type IN ('document_file','pending_document_review')");
        $closeQueue = $db->prepare("UPDATE project_notifications SET read_at=COALESCE(read_at,NOW())
            WHERE user_id=? AND event_key='action_required'
              AND source_type='document_review_queue' AND source_id=?");

        // Retire legacy result alerts that were incorrectly sent to the next reviewer
        // for the same transition, so old 19+19 counts do not survive the upgrade.
        foreach ($roles as $role) {
            if ($role['role_key'] === 'project_lead') {
                $legacy = $db->prepare("UPDATE project_notifications n
                    JOIN document_files f ON f.id=n.source_id
                    JOIN documents d ON d.id=f.document_id
                    SET n.read_at=COALESCE(n.read_at,NOW())
                    WHERE n.user_id=? AND d.project_id=? AND n.event_key='review_result'
                      AND n.source_type='document_file' AND f.review_status='pending_director'");
                $legacy->execute([$userId,(int)$role['project_id']]);
            } else {
                $legacy = $db->prepare("UPDATE project_notifications
                    SET read_at=COALESCE(read_at,NOW())
                    WHERE user_id=? AND event_key='review_result' AND source_type='document_file'");
                $legacy->execute([$userId]);
            }
        }

        // Per-file alerts from earlier versions are retired; one live queue alert
        // is maintained per reviewer and project instead.
        $closeOld->execute([$userId]);
        $activeProjectIds = [];
        foreach ($pendingByProject as $projectId => $roleBuckets) {
            $rows = [];
            $queueLabel = '';
            foreach ($roleBuckets as $roleKey => $bucket) {
                foreach ($bucket as $row) $rows[(int)$row['id']] = $row;
                $queueLabel = $roleKey === 'project_lead' ? 'Chủ nhiệm' : 'Giám đốc Ban';
            }
            if (!$rows) continue;
            $activeProjectIds[] = (int)$projectId;
            $first = reset($rows);
            $count = count($rows);
            $lines = [];
            foreach (array_slice(array_values($rows), 0, 30) as $row) {
                $lines[] = $row['doc_code'].' · '.$row['title'].' · '.$row['revision'];
            }
            if ($count > 30) $lines[] = '… và '.($count - 30).' hồ sơ khác';
            $title = 'Có '.$count.' hồ sơ chờ '.$queueLabel.' duyệt · '.$first['project_code'];
            $body = $first['project_code'].' · '.$first['project_name']."\n".
                'Tổng số hồ sơ đang chờ: '.$count."\n".implode("\n",$lines);
            $target = 'document_review.php';
            $find->execute([$userId,(int)$projectId]);
            $existingId = (int)$find->fetchColumn();
            if ($existingId > 0) {
                $update->execute([mb_substr($title,0,220,'UTF-8'),$body,$target,$existingId]);
            } else {
                $insert->execute([(int)$projectId,$userId,mb_substr($title,0,220,'UTF-8'),$body,$target,(int)$projectId]);
                $created++;
            }
        }

        // Clear queue alerts for projects where this user no longer has pending work.
        $allQueue = $db->prepare("SELECT DISTINCT source_id FROM project_notifications
            WHERE user_id=? AND event_key='action_required' AND source_type='document_review_queue'");
        $allQueue->execute([$userId]);
        foreach ($allQueue->fetchAll(PDO::FETCH_COLUMN) as $projectId) {
            if (!in_array((int)$projectId,$activeProjectIds,true)) $closeQueue->execute([$userId,(int)$projectId]);
        }
        return $created;
    } catch (Throwable $e) {
        error_log('[QLTK_PENDING_NOTIFICATION_SYNC] '.$e->getMessage());
        return 0;
    }
}

/**
 * Resolve actionable document-review alerts for the reviewer after a successful decision.
 * This also clears legacy backfill alerts created before the canonical source key was used.
 */
function qltk_resolve_document_review_notifications(PDO $db, int $userId, int $fileId): void {
    if ($userId < 1 || $fileId < 1) return;
    try {
        $q = $db->prepare("UPDATE project_notifications
            SET read_at=COALESCE(read_at,NOW())
            WHERE user_id=? AND source_id=?
              AND (
                (source_type='pending_document_review' AND event_key='action_required')
                OR (source_type='document_file' AND event_key='action_required')
              )");
        $q->execute([$userId,$fileId]);
    } catch (Throwable $e) {
        error_log('[QLTK_RESOLVE_REVIEW_NOTIFICATION] '.$e->getMessage());
    }
}

/**
 * Aggregate review-result alerts into one unread digest per recipient, project and review stage.
 * A new digest is created after the previous one has been read.
 */
function qltk_upsert_review_result_notification(PDO $db, int $projectId, string $reviewStage, string $title, string $body, string $targetUrl, array $candidateUserIds, int $fileId): int {
    if ($projectId < 1 || $fileId < 1 || !$candidateUserIds) return 0;
    if (!in_array($reviewStage, ['project_lead','director'], true)) return 0;
    if ($targetUrl === '' || preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:~i', $targetUrl) || strpos($targetUrl, '/') === 0) {
        throw new InvalidArgumentException('Notification target must be a local QLTK route.');
    }
    $candidateUserIds = array_values(array_unique(array_filter(array_map('intval', $candidateUserIds), static function ($id) { return $id > 0; })));
    if (!$candidateUserIds) return 0;
    $marks = implode(',', array_fill(0, count($candidateUserIds), '?'));
    $sql = "SELECT DISTINCT usr.id
        FROM users usr
        LEFT JOIN project_directory_members m ON m.project_id=? AND m.user_id=usr.id
        LEFT JOIN project_directory_units u ON u.id=m.unit_id AND u.project_id=m.project_id
        LEFT JOIN project_notification_preferences pref
          ON pref.project_id=m.project_id AND pref.member_id=m.id
         AND pref.event_key='review_result' AND pref.channel_key='in_app'
        WHERE usr.id IN ($marks) AND usr.active=1
          AND (m.id IS NULL OR (m.active=1 AND u.active=1 AND (pref.id IS NULL OR pref.enabled=1)))";
    $q = $db->prepare($sql);
    $q->execute(array_merge([$projectId], $candidateUserIds));
    $recipients = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if (!$recipients) return 0;

    $sourceType = $reviewStage === 'project_lead' ? 'review_result_lead_queue' : 'review_result_director_queue';
    $legacyLike = $reviewStage === 'project_lead' ? '%Cấp duyệt: Chủ nhiệm dự án%' : '%Cấp duyệt: Giám đốc Ban%';
    $retireLegacy = $db->prepare("UPDATE project_notifications SET read_at=COALESCE(read_at,NOW())
        WHERE user_id=? AND project_id=? AND event_key='review_result'
          AND source_type='document_file' AND read_at IS NULL AND body LIKE ?");
    $find = $db->prepare("SELECT id,body FROM project_notifications
        WHERE user_id=? AND project_id=? AND event_key='review_result'
          AND source_type=? AND source_id=? AND read_at IS NULL
        ORDER BY id DESC LIMIT 1");
    $insert = $db->prepare("INSERT INTO project_notifications
        (project_id,user_id,event_key,title,body,target_url,source_type,source_id)
        VALUES(?,?,'review_result',?,?,?,?,?)");
    $update = $db->prepare("UPDATE project_notifications SET title=?,body=?,target_url=? WHERE id=?");
    $count = 0;
    $line = trim($body);
    // Keep a compact audit marker so repeated calls for the same file do not duplicate a digest entry.
    $marker = '[file:' . $fileId . ']';
    foreach ($recipients as $recipientId) {
        $retireLegacy->execute([$recipientId,$projectId,$legacyLike]);
        $find->execute([$recipientId,$projectId,$sourceType,$projectId]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $existingBody = (string)$existing['body'];
            if (strpos($existingBody, $marker) === false) {
                $combined = trim($existingBody) . "\n\n" . $marker . "\n" . $line;
                if (function_exists('mb_substr')) $combined = mb_substr($combined, -14000, null, 'UTF-8');
                else $combined = substr($combined, -14000);
                $entryCount=substr_count($combined,'[file:');
                $digestTitle=mb_substr($title,0,175,'UTF-8').' · '.$entryCount.' hồ sơ';
                $update->execute([$digestTitle,$combined,$targetUrl,(int)$existing['id']]);
            }
        } else {
            $digestBody = $marker . "\n" . $line;
            $digestTitle=mb_substr($title,0,175,'UTF-8').' · 1 hồ sơ';
            $insert->execute([$projectId,$recipientId,$digestTitle,$digestBody,$targetUrl,$sourceType,$projectId]);
        }
        $count++;
    }
    return $count;
}

function qltk_unread_notification_count(PDO $db, int $userId): int {
    try {
        $q = $db->prepare('SELECT COUNT(*) FROM project_notifications WHERE user_id=? AND read_at IS NULL');
        $q->execute([$userId]);
        return (int)$q->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}
