<?php
declare(strict_types=1);

/**
 * Sends an email through the hosting PHP mail transport and records the
 * transport result. "sent" means accepted by the local mail transport,
 * not a guarantee that the recipient mailbox delivered it.
 */
function qltk_notify_user(PDO $db, int $userId, string $subject, string $body): bool {
    $q=$db->prepare('SELECT id,email,name FROM users WHERE id=? AND active=1 LIMIT 1');
    $q->execute([$userId]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user || !filter_var($user['email'],FILTER_VALIDATE_EMAIL)) return false;
    $status='failed';$error='';
    if(!function_exists('mail')){$error='PHP mail() is not available on this hosting.';}
    else {
        $encodedSubject='=?UTF-8?B?'.base64_encode($subject).'?=';
        $headers="MIME-Version: 1.0\r\n";
        $headers.="Content-Type: text/plain; charset=UTF-8\r\n";
        $headers.="From: QLTK <no-reply@pm.ezc.vn>\r\n";
        try {
            $ok=@mail($user['email'],$encodedSubject,$body,$headers);
            if($ok){$status='sent';}else{$error='PHP mail() returned false; hosting mail transport did not accept the message.';}
        } catch(Throwable $e){$error=substr($e->getMessage(),0,480);}
    }
    $log=$db->prepare('INSERT INTO email_notifications(user_id,recipient_email,subject,body,delivery_status,error_text) VALUES(?,?,?,?,?,?)');
    $log->execute([(int)$user['id'],$user['email'],$subject,$body,$status,$error]);
    return $status==='sent';
}

function qltk_notify_users(PDO $db, array $userIds, string $subject, string $body): void {
    foreach(array_unique(array_map('intval',$userIds)) as $userId) {
        if($userId>0) qltk_notify_user($db,$userId,$subject,$body);
    }
}
