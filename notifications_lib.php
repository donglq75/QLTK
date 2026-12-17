<?php
declare(strict_types=1);
require_once __DIR__.'/smtp_mailer_lib.php';
require_once __DIR__.'/qltk_i18n.php';
/** Fail-closed email pilot: only the single CN selected by Admin can receive automated mail. */
function qltk_notify_translate_for_language(string $text,string $language):string {
    $previous=$_SESSION['ui_language']??null;
    $_SESSION['ui_language']=in_array($language,['vi','en','zh'],true)?$language:'vi';
    $translated=qltk_t($text);
    if($previous===null)unset($_SESSION['ui_language']);else $_SESSION['ui_language']=$previous;
    return $translated;
}
function qltk_notify_localize_body(string $body,string $language):string {
    $labels=['Dự án: ','Hồ sơ: ','Phiên bản: ','Mở hồ sơ cần duyệt: ','Mở QLTK để xem chi tiết: ','Tổng số hồ sơ đang chờ: ','Tổng số gói/bản vẽ cần đánh giá: ','Gói: ','Phần bộ môn đang chờ bạn: '];
    foreach($labels as $label){$translated=qltk_notify_translate_for_language($label,$language);$body=str_replace($label,$translated,$body);}
    $lines=preg_split('/(\\r\\n|\\n)/',$body);
    foreach($lines as &$line){$trim=trim($line);if($trim!=='')$line=str_replace($trim,qltk_notify_translate_for_language($trim,$language),$line);}
    unset($line);
    return implode("\\n",$lines);
}
function qltk_notify_user(PDO $db, int $userId, string $subject, string $body, ?string $htmlBody = null): bool {
    $smtp=qltk_smtp_read_config();
    if($userId<1 || empty($smtp['email_enabled']) || empty($smtp['app_password']) || (int)($smtp['test_recipient_user_id']??0)!==$userId) return false;
    $q=$db->prepare("SELECT id,email,name,COALESCE(ui_language,'vi') ui_language FROM users WHERE id=? AND active=1 LIMIT 1");$q->execute([$userId]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user || !filter_var($user['email'],FILTER_VALIDATE_EMAIL))return false;
    $language=(string)($user['ui_language']??'vi');
    $subject=qltk_notify_translate_for_language($subject,$language);
    if(strpos($subject,'QLTK: ')===0)$subject='QLTK: '.qltk_notify_translate_for_language(substr($subject,6),$language);
    $body=qltk_notify_localize_body($body,$language);
    if($htmlBody!==null){
        $href='';
        if(preg_match('/href="([^"]+)"/',$htmlBody,$match))$href=$match[1];
        $cta=qltk_notify_translate_for_language('Mở chi tiết trên QLTK',$language);
        if(strpos($href,'document_review.php')!==false)$cta=qltk_notify_translate_for_language('Mở hồ sơ cần duyệt',$language);
        $htmlBody='<p>'.nl2br(htmlspecialchars($body,ENT_QUOTES,'UTF-8')).'</p>';
        if($href!=='')$htmlBody.='<p><a href="'.htmlspecialchars($href,ENT_QUOTES,'UTF-8').'" style="display:inline-block;padding:12px 18px;background:#1556a2;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold">'.htmlspecialchars($cta,ENT_QUOTES,'UTF-8').'</a></p>';
    }
    $subject=function_exists('mb_substr')?mb_substr($subject,0,220,'UTF-8'):substr($subject,0,220);
    $status='failed';$error='';
    try{qltk_smtp_send_email($smtp,(string)$user['email'],$subject,$body,$htmlBody);$status='sent';}
    catch(Throwable $e){$error=substr($e->getMessage(),0,480);error_log('[QLTK_EMAIL] '.$error);}
    try{$log=$db->prepare('INSERT INTO email_notifications(user_id,recipient_email,subject,body,delivery_status,error_text) VALUES(?,?,?,?,?,?)');$log->execute([(int)$user['id'],$user['email'],$subject,$body,$status,$error]);}
    catch(Throwable $logError){error_log('[QLTK_EMAIL_LOG] '.$logError->getMessage());}
    return $status==='sent';
}
/**
 * Catch up actionable pending-review email after a project lead enables email.
 * The delivery ledger makes retries idempotent for each pending document.
 */
function qltk_notify_pending_review_backlog(PDO $db, int $projectId, int $userId): int {
    if ($projectId < 1 || $userId < 1) return 0;
    $db->exec("CREATE TABLE IF NOT EXISTS email_event_delivery_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INT NOT NULL, user_id INT NOT NULL, event_key VARCHAR(64) NOT NULL,
        source_type VARCHAR(64) NOT NULL, source_id BIGINT NOT NULL,
        recipient_email VARCHAR(254) NOT NULL, subject VARCHAR(220) NOT NULL,
        body MEDIUMTEXT NOT NULL, delivery_status VARCHAR(20) NOT NULL DEFAULT 'pending',
        error_text VARCHAR(500) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        sent_at DATETIME NULL,
        UNIQUE KEY uq_email_event_recipient (project_id,user_id,event_key,source_type,source_id),
        KEY idx_email_event_status (user_id,delivery_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pref=$db->prepare("SELECT usr.email FROM users usr
        JOIN project_user_roles r ON r.user_id=usr.id AND r.project_id=? AND r.role_key='project_lead' AND r.active=1
        JOIN project_directory_members m ON m.project_id=? AND m.user_id=usr.id AND m.active=1
        JOIN project_directory_units u ON u.id=m.unit_id AND u.project_id=m.project_id AND u.active=1
        JOIN project_notification_preferences p ON p.project_id=m.project_id AND p.member_id=m.id
          AND p.event_key='action_required' AND p.channel_key='email' AND p.enabled=1
        WHERE usr.id=? AND usr.active=1 LIMIT 1");
    $pref->execute([$projectId,$projectId,$userId]);
    $email=(string)$pref->fetchColumn();
    if(!filter_var($email,FILTER_VALIDATE_EMAIL))return 0;
    $smtp=qltk_smtp_read_config();
    if(empty($smtp['email_enabled'])||empty($smtp['app_password'])||(int)($smtp['test_recipient_user_id']??0)!==$userId)return 0;

    $q=$db->prepare("SELECT f.id,f.revision,d.doc_code,d.title,p.code project_code,p.name project_name
        FROM document_files f JOIN documents d ON d.id=f.document_id JOIN projects p ON p.id=d.project_id
        WHERE d.project_id=? AND f.review_status='pending_lead' ORDER BY f.uploaded_at,f.id");
    $q->execute([$projectId]);
    $insert=$db->prepare("INSERT IGNORE INTO email_event_delivery_log
        (project_id,user_id,event_key,source_type,source_id,recipient_email,subject,body,delivery_status)
        VALUES(?,?,'action_required','document_file',?,?,?,?,'pending')");
    $find=$db->prepare("SELECT id,delivery_status FROM email_event_delivery_log
        WHERE project_id=? AND user_id=? AND event_key='action_required' AND source_type='document_file' AND source_id=? LIMIT 1");
    $mark=$db->prepare("UPDATE email_event_delivery_log SET delivery_status=?,error_text=?,sent_at=IF(?='sent',NOW(),sent_at) WHERE id=?");
    $sent=0;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $subject='QLTK: Có bản vẽ mới chờ Chủ nhiệm duyệt';
        $body="Dự án: ".$row['project_code']." · ".$row['project_name']."\n".
            "Hồ sơ: ".$row['doc_code']." · ".$row['title']."\n".
            "Phiên bản: ".$row['revision']."\n\nMở hồ sơ cần duyệt: https://pm.ezc.vn/document_review.php";
        $insert->execute([$projectId,$userId,(int)$row['id'],$email,$subject,$body]);
        $find->execute([$projectId,$userId,(int)$row['id']]);$log=$find->fetch(PDO::FETCH_ASSOC);
        if(!$log||$log['delivery_status']==='sent')continue;
        try{
            $reviewUrl='https://pm.ezc.vn/document_review.php';
            $html='<p>'.nl2br(htmlspecialchars($body,ENT_QUOTES,'UTF-8')).'</p><p><a href="'.$reviewUrl.'" style="display:inline-block;padding:12px 18px;background:#1556a2;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold">Mở hồ sơ cần duyệt</a></p>';
            $ok=qltk_notify_user($db,$userId,$subject,$body,$html);
            $mark->execute([$ok?'sent':'failed',$ok?'':'SMTP gửi email không thành công hoặc bị chặn bởi chính sách pilot.',$ok?'sent':'failed',(int)$log['id']]);
            if($ok)$sent++;
        }catch(Throwable $e){
            $mark->execute(['failed',substr($e->getMessage(),0,500),'failed',(int)$log['id']]);
            error_log('[QLTK_EMAIL_BACKLOG] '.$e->getMessage());
        }
    }
    return $sent;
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
    $absoluteUrl='https://pm.ezc.vn/'.ltrim(trim($targetUrl),'/');
    $plain=trim($body)."\n\nMở QLTK để xem chi tiết: ".$absoluteUrl;
    $html='<p>'.nl2br(htmlspecialchars(trim($body),ENT_QUOTES,'UTF-8')).'</p><p><a href="'.htmlspecialchars($absoluteUrl,ENT_QUOTES,'UTF-8').'" style="display:inline-block;padding:12px 18px;background:#1556a2;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold">Mở chi tiết trên QLTK</a></p>';
    foreach($eligible as $recipientId) qltk_notify_user($db,$recipientId,'QLTK: '.$title,$plain,$html);
}
