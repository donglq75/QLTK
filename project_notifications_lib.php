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

        $pendingLead = $db->prepare("SELECT f.id,f.revision,d.project_id,d.doc_code,d.title,p.code project_code,p.name project_name
            FROM document_files f
            JOIN documents d ON d.id=f.document_id
            JOIN projects p ON p.id=d.project_id
            WHERE d.project_id=? AND f.review_status='pending_lead'
            ORDER BY f.uploaded_at,f.id");
        $pendingDirector = $db->prepare("SELECT f.id,f.revision,d.project_id,d.doc_code,d.title,p.code project_code,p.name project_name
            FROM document_files f
            JOIN documents d ON d.id=f.document_id
            JOIN projects p ON p.id=d.project_id
            WHERE f.review_status='pending_director'
            ORDER BY f.uploaded_at,f.id");
        $exists = $db->prepare("SELECT id FROM project_notifications
            WHERE user_id=? AND event_key='action_required'
              AND source_type IN ('document_file','pending_document_review') AND source_id=? LIMIT 1");
        $insert = $db->prepare("INSERT INTO project_notifications
            (project_id,user_id,event_key,title,body,target_url,source_type,source_id)
            VALUES(?,?,'action_required',?,?,?,'document_file',?)");
        $created = 0;
        $seen = [];
        foreach ($roles as $role) {
            if ($role['role_key'] === 'project_lead') {
                $pendingLead->execute([(int)$role['project_id']]);
                $rows = $pendingLead->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $pendingDirector->execute();
                $rows = $pendingDirector->fetchAll(PDO::FETCH_ASSOC);
            }
            foreach ($rows as $row) {
                $fileId = (int)$row['id'];
                if (isset($seen[$fileId])) continue;
                $seen[$fileId] = true;
                $exists->execute([$userId,$fileId]);
                if ($exists->fetchColumn()) continue;
                $title = 'Hồ sơ chờ bạn duyệt: '.$row['doc_code'];
                $body = $row['project_code'].' · '.$row['project_name']."\n".
                    $row['doc_code'].' · '.$row['title']."\n".
                    'Phiên bản: '.$row['revision']."\n".
                    'Trạng thái: '.($role['role_key']==='project_lead'?'Chờ Chủ nhiệm duyệt':'Chờ GĐB duyệt');
                $insert->execute([(int)$row['project_id'],$userId,mb_substr($title,0,220,'UTF-8'),
                    $body,'document_review.php?file_id='.$fileId,$fileId]);
                $created++;
            }
        }
        // Reconcile legacy inbox rows against the user's current review responsibility.
        // A CN no longer needs the "pending CN" alert once the file moves to GĐB;
        // a GĐB no longer needs any actionable alert once the file leaves pending_director.
        foreach ($roles as $role) {
            if ($role['role_key'] === 'project_lead') {
                $reconcile = $db->prepare("UPDATE project_notifications n
                    JOIN document_files f ON f.id=n.source_id
                    JOIN documents d ON d.id=f.document_id
                    SET n.read_at=COALESCE(n.read_at,NOW())
                    WHERE n.user_id=? AND d.project_id=?
                      AND n.event_key='action_required'
                      AND n.source_type IN ('document_file','pending_document_review')
                      AND f.review_status<>'pending_lead'");
                $reconcile->execute([$userId,(int)$role['project_id']]);
                // Older builds sent the CN a result notice for the CN's own transition to GĐB.
                $ownResult = $db->prepare("UPDATE project_notifications n
                    JOIN document_files f ON f.id=n.source_id
                    JOIN documents d ON d.id=f.document_id
                    SET n.read_at=COALESCE(n.read_at,NOW())
                    WHERE n.user_id=? AND d.project_id=? AND n.event_key='review_result'
                      AND n.source_type='document_file' AND f.review_status='pending_director'");
                $ownResult->execute([$userId,(int)$role['project_id']]);
            } else {
                $reconcile = $db->prepare("UPDATE project_notifications n
                    JOIN document_files f ON f.id=n.source_id
                    SET n.read_at=COALESCE(n.read_at,NOW())
                    WHERE n.user_id=? AND n.event_key='action_required'
                      AND n.source_type IN ('document_file','pending_document_review')
                      AND (
                        f.review_status<>'pending_director'
                        OR (n.source_type='pending_document_review' AND EXISTS(
                            SELECT 1 FROM project_notifications canonical
                            WHERE canonical.user_id=n.user_id AND canonical.event_key='action_required'
                              AND canonical.source_type='document_file' AND canonical.source_id=n.source_id
                        ))
                      )");
                $reconcile->execute([$userId]);
                // The director is the final action owner; legacy "review_result" rows
                // were duplicates of the actionable alert sent at the CN approval step.
                $ownResult = $db->prepare("UPDATE project_notifications
                    SET read_at=COALESCE(read_at,NOW())
                    WHERE user_id=? AND event_key='review_result' AND source_type='document_file'");
                $ownResult->execute([$userId]);
            }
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

function qltk_unread_notification_count(PDO $db, int $userId): int {
    try {
        $q = $db->prepare('SELECT COUNT(*) FROM project_notifications WHERE user_id=? AND read_at IS NULL');
        $q->execute([$userId]);
        return (int)$q->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}
