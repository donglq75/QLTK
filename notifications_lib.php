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
