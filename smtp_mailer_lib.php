<?php
declare(strict_types=1);

/**
 * Minimal SMTP client for the QLTK Google Workspace mailbox.
 * Credentials are read only from the private qltk_private directory.
 */
function qltk_smtp_storage_dir(): string {
    return dirname(dirname(__DIR__)) . '/qltk_private';
}
function qltk_smtp_config_file(): string {
    return qltk_smtp_storage_dir() . '/smtp.json';
}
function qltk_smtp_read_config(): array {
    $file=qltk_smtp_config_file();
    if(!is_file($file)) return [];
    $raw=@file_get_contents($file);
    $data=is_string($raw)?json_decode($raw,true):null;
    return is_array($data)?$data:[];
}
function qltk_smtp_write_config(string $password): void {
    $dir=qltk_smtp_storage_dir();
    if(!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) {
        throw new RuntimeException('Không tạo được thư mục cấu hình riêng bên ngoài web.');
    }
    $previous=qltk_smtp_read_config();
    $data=[
        'host'=>'smtp.gmail.com',
        'port'=>587,
        'encryption'=>'STARTTLS',
        'username'=>'qltk@ezc.vn',
        'from_email'=>'qltk@ezc.vn',
        'from_name'=>'QLTK - Quan ly thiet ke',
        'app_password'=>preg_replace('/\\s+/','',$password),
        'test_recipient_user_id'=>(int)($previous['test_recipient_user_id']??0),
        'updated_at'=>date('c')
    ];
    $json=json_encode($data,JSON_UNESCAPED_SLASHES);
    if($json===false) throw new RuntimeException('Không tạo được dữ liệu cấu hình SMTP.');
    $file=qltk_smtp_config_file();$tmp=$file.'.tmp';
    if(@file_put_contents($tmp,$json,LOCK_EX)===false) throw new RuntimeException('Không ghi được cấu hình SMTP. Kiểm tra quyền ghi thư mục qltk_private.');
    @chmod($tmp,0600);
    if(!@rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('Không hoàn tất lưu cấu hình SMTP.');}
    @chmod($file,0600);
}
function qltk_smtp_read_response($socket): array {
    $data='';$code=0;
    while(($line=fgets($socket,515))!==false){
        $data.=$line;
        if(strlen($line)>=3 && ctype_digit(substr($line,0,3))) $code=(int)substr($line,0,3);
        if(strlen($line)<4 || $line[3]===' ') break;
    }
    if($data==='' || $code===0) throw new RuntimeException('Máy chủ SMTP không trả lời hợp lệ.');
    return [$code,trim($data)];
}
function qltk_smtp_command($socket,string $command,array $expected): string {
    if(fwrite($socket,$command."\r\n")===false) throw new RuntimeException('Không gửi được lệnh SMTP.');
    [$code,$response]=qltk_smtp_read_response($socket);
    if(!in_array($code,$expected,true)) throw new RuntimeException('SMTP từ chối thao tác ('.$code.'): '.substr($response,0,300));
    return $response;
}
function qltk_smtp_set_test_recipient(int $userId): void {
    $cfg=qltk_smtp_read_config();$cfg['test_recipient_user_id']=max(0,$userId);$cfg['email_enabled']=false;$cfg['updated_at']=date('c');
    $dir=qltk_smtp_storage_dir();
    if(!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Không tạo được thư mục cấu hình riêng bên ngoài web.');
    $json=json_encode($cfg,JSON_UNESCAPED_SLASHES);if($json===false) throw new RuntimeException('Không tạo được dữ liệu cấu hình SMTP.');
    $file=qltk_smtp_config_file();$tmp=$file.'.tmp';
    if(@file_put_contents($tmp,$json,LOCK_EX)===false) throw new RuntimeException('Không ghi được cấu hình người nhận thử.');
    @chmod($tmp,0600);if(!@rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('Không cập nhật được người nhận thử.');}@chmod($file,0600);
}
function qltk_smtp_enable_email_pilot(): void {
    $cfg=qltk_smtp_read_config();
    if(empty($cfg['app_password']) || (int)($cfg['test_recipient_user_id']??0)<1) throw new RuntimeException('Chưa có cấu hình SMTP và người nhận thử hợp lệ.');
    $cfg['email_enabled']=true;$cfg['updated_at']=date('c');
    $dir=qltk_smtp_storage_dir();if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Không tạo được thư mục cấu hình riêng bên ngoài web.');
    $json=json_encode($cfg,JSON_UNESCAPED_SLASHES);$file=qltk_smtp_config_file();$tmp=$file.'.tmp';
    if($json===false||@file_put_contents($tmp,$json,LOCK_EX)===false)throw new RuntimeException('Không bật được email pilot.');
    @chmod($tmp,0600);if(!@rename($tmp,$file)){@unlink($tmp);throw new RuntimeException('Không hoàn tất bật email pilot.');}@chmod($file,0600);
}
function qltk_smtp_send_email(array $cfg,string $recipient,string $subjectText,string $body,?string $htmlBody=null): void {
    foreach(['host','port','username','app_password','from_email','from_name'] as $key) if(empty($cfg[$key])) throw new RuntimeException('Thiếu cấu hình SMTP: '.$key);
    if(!filter_var($recipient,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Địa chỉ email nhận không hợp lệ.');
    $errno=0;$errstr='';$socket=@stream_socket_client('tcp://'.$cfg['host'].':'.(int)$cfg['port'],$errno,$errstr,25,STREAM_CLIENT_CONNECT);
    if(!$socket) throw new RuntimeException('Không kết nối được SMTP: '.$errstr.' ('.$errno.').');stream_set_timeout($socket,25);
    try{
        [$code]=qltk_smtp_read_response($socket);if($code!==220)throw new RuntimeException('SMTP greeting không hợp lệ: '.$code);
        $hostName=gethostname()?:'pm.ezc.vn';qltk_smtp_command($socket,'EHLO '.$hostName,[250]);qltk_smtp_command($socket,'STARTTLS',[220]);
        $crypto=STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;if(defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT'))$crypto|=STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        if(!@stream_socket_enable_crypto($socket,true,$crypto))throw new RuntimeException('Không thiết lập được TLS với Google SMTP.');
        qltk_smtp_command($socket,'EHLO '.$hostName,[250]);qltk_smtp_command($socket,'AUTH LOGIN',[334]);
        qltk_smtp_command($socket,base64_encode($cfg['username']),[334]);qltk_smtp_command($socket,base64_encode($cfg['app_password']),[235]);
        qltk_smtp_command($socket,'MAIL FROM:<'.$cfg['from_email'].'>',[250]);qltk_smtp_command($socket,'RCPT TO:<'.$recipient.'>',[250,251]);qltk_smtp_command($socket,'DATA',[354]);
        $subject='=?UTF-8?B?'.base64_encode($subjectText).'?=';$fromName='=?UTF-8?B?'.base64_encode($cfg['from_name']).'?=';
        $headers=['Date: '.date(DATE_RFC2822),'From: '.$fromName.' <'.$cfg['from_email'].'>','To: <'.$recipient.'>','Subject: '.$subject,'MIME-Version: 1.0'];
        if($htmlBody!==null && trim($htmlBody)!==''){
            $boundary='qltk_'.bin2hex(random_bytes(12));
            $headers[]='Content-Type: multipart/alternative; boundary="'.$boundary.'"';
            $message=implode("\r\n",$headers)."\r\n\r\n";
            $message.='--'.$boundary."\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($body));
            $message.='--'.$boundary."\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($htmlBody));
            $message.='--'.$boundary."--\r\n";
        }else{
            $headers[]='Content-Type: text/plain; charset=UTF-8';$headers[]='Content-Transfer-Encoding: 8bit';
            $message=implode("\r\n",$headers)."\r\n\r\n".$body;
        }
        $message=preg_replace('/(?m)^\\./','..',$message);
        if(fwrite($socket,$message."\r\n.\r\n")===false)throw new RuntimeException('Không gửi được nội dung email.');
        [$dataCode,$dataResponse]=qltk_smtp_read_response($socket);if($dataCode!==250)throw new RuntimeException('Google SMTP chưa chấp nhận email: '.substr($dataResponse,0,300));
        qltk_smtp_command($socket,'QUIT',[221]);
    }finally{if(is_resource($socket))fclose($socket);}
}
function qltk_smtp_send_test(array $cfg,string $recipient): void {
    $body="Đây là email kiểm tra cấu hình SMTP của phần mềm QLTK.\r\n\r\nNếu bạn nhận được email này, kết nối Google Workspace SMTP đã hoạt động.\r\nThời điểm gửi: ".date('d/m/Y H:i:s')." (Asia/Ho_Chi_Minh).";
    qltk_smtp_send_email($cfg,$recipient,'Kiểm tra gửi email QLTK',$body);
}
