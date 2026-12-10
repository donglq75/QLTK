<?php
declare(strict_types=1);
require_once __DIR__.'/smtp_mailer_lib.php';
/** Fail-closed email pilot: only the single CN selected by Admin can receive automated mail. */
function qltk_notify_user(PDO $db, int $userId, string $subject, string $body): bool {
    $smtp=qltk_smtp_read_config();
    if($userId<1 || empty($smtp['email_enabled']) || empty($smtp['app_password']) || (int)($smtp['test_recipient_user_id']??0)!==$userId) return false;
    $q=$db->prepare('SELECT id,email,name FROM users WHERE id=? AND active=1 LIMIT 1');$q->execute([$userId]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user || !filter_var($user['email'],FILTER_VALIDATE_EMAIL))return false;
    $subject=function_exists('mb_substr')?mb_substr($subject,0,220,'UTF-8'):substr($subject,0,220);
    $status='failed';$error='';
    try{qltk_smtp_send_email($smtp,(string)$user['email'],$subject,$body);$status='sent';}
    catch(Throwable $e){$error=substr($e->getMessage(),0,480);error_log('[QLTK_EMAIL] '.$error);}
    try{$log=$db->prepare('INSERT INTO email_notifications(user_id,recipient_email,subject,body,delivery_status,error_text) VALUES(?,?,?,?,?,?)');$log->execute([(int)$user['id'],$user['email'],$subject,$body,$status,$error]);}
    catch(Throwable $logError){error_log('[QLTK_EMAIL_LOG] '.$logError->getMessage());}
    return $status==='sent';
}
function qltk_notify_users(PDO $db, array $userIds, string $subject, string $body): void {
    foreach(array_unique(array_map('intval',$userIds)) as $userId)if($userId>0)qltk_notify_user($db,$userId,$subject,$body);
}

/**
 * Route workflow email only to users who opted into this event in Project Directory.
 * The SMTP sender independently enforces the single-account pilot allow-list.
 */
function qltk_notify_project_event(PDO $db, int $projectId, string $eventKey, array $userIds, string $title, string $body, string $targetUrl): void {
    $allowedEvents=['coordination_release','document_update','action_required','review_result','external_release'];
    if($projectId<1 || !in_array($eventKey,$allowedEvents,true) || !$userIds) return;
    if($targetUrl==='' || preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:~i',$targetUrl) || strpos($targetUrl,'/')===0) return;
    $ids=array_values(array_unique(array_filter(array_map('intval',$userIds),static function($id){return $id>0;})));
    if(!$ids)return;
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $sql="SELECT DISTINCT usr.id
        FROM users usr
        LEFT JOIN project_directory_members m ON m.project_id=? AND m.user_id=usr.id
        LEFT JOIN project_directory_units u ON u.id=m.unit_id AND u.project_id=m.project_id
        LEFT JOIN project_notification_preferences pref
          ON pref.project_id=m.project_id AND pref.member_id=m.id
         AND pref.event_key=? AND pref.channel_key='email'
        WHERE usr.id IN ($marks) AND usr.active=1
          AND (m.id IS NULL OR (m.active=1 AND u.active=1 AND pref.id IS NOT NULL AND pref.enabled=1))";
    $q=$db->prepare($sql);
    $q->execute(array_merge([$projectId,$eventKey],$ids));
    $eligible=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if(!$eligible)return;
    qltk_notify_users($db,$eligible,'QLTK: '.$title,trim($body)."\n\nMở QLTK để xem chi tiết: ".trim($targetUrl));
}
