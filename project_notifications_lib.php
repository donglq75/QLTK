<?php
declare(strict_types=1);

/**
 * Create in-app notifications only for active Project Directory members who
 * explicitly enabled the matching event on the in_app channel.
 * Candidate IDs are the workflow-responsible users; preferences never grant
 * access or expand the underlying workflow audience.
 */
function qltk_create_project_notifications(PDO $db, int $projectId, string $eventKey, string $title, string $body, string $targetUrl, array $candidateUserIds, string $sourceType = '', ?int $sourceId = null): int {
    if ($projectId < 1 || !$candidateUserIds) return 0;
    $allowedEvents = ['coordination_release','document_update','action_required','review_result','external_release'];
    if (!in_array($eventKey, $allowedEvents, true)) return 0;
    // Only local QLTK routes are accepted; no external or protocol-relative redirects.
    if ($targetUrl === '' || preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:~i', $targetUrl) || strpos($targetUrl, '/') === 0) {
        throw new InvalidArgumentException('Notification target must be a local QLTK route.');
    }
    $candidateUserIds = array_values(array_unique(array_filter(array_map('intval', $candidateUserIds), static function ($id) { return $id > 0; })));
    if (!$candidateUserIds) return 0;
    $marks = implode(',', array_fill(0, count($candidateUserIds), '?'));
    $sql = "SELECT DISTINCT m.user_id
        FROM project_notification_preferences pref
        JOIN project_directory_members m ON m.id=pref.member_id AND m.project_id=pref.project_id AND m.active=1
        JOIN project_directory_units u ON u.id=m.unit_id AND u.project_id=m.project_id AND u.active=1
        JOIN users usr ON usr.id=m.user_id AND usr.active=1
        WHERE pref.project_id=? AND pref.event_key=? AND pref.channel_key='in_app' AND pref.enabled=1
          AND m.user_id IN ($marks)";
    $q = $db->prepare($sql);
    $q->execute(array_merge([$projectId, $eventKey], $candidateUserIds));
    $recipients = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if (!$recipients) return 0;
    $insert = $db->prepare('INSERT INTO project_notifications(project_id,user_id,event_key,title,body,target_url,source_type,source_id) VALUES(?,?,?,?,?,?,?,?)');
    $count = 0;
    foreach ($recipients as $recipientId) {
        $insert->execute([$projectId,$recipientId,$eventKey,mb_substr($title,0,220,'UTF-8'),$body,$targetUrl,$sourceType,$sourceId]);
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
        // Safe during staged deployment before migration v24 is applied.
        return 0;
    }
}
