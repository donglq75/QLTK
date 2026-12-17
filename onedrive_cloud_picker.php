<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);session_start();
require_once __DIR__.'/qltk_i18n.php';
if(empty($_SESSION['uid'])){http_response_code(401);exit(qltk_t('Unauthenticated'));}
require_once __DIR__.'/onedrive_lib.php';
function odcp_json(array $data,int $status=200):void{http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
$cfgFile=__DIR__.'/config.php';if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('QLTK chưa cấu hình'));}
$cfg=require $cfgFile;
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$userId=(int)$_SESSION['uid'];$isAdmin=(($_SESSION['role']??'')==='admin');
$rolesQ=$db->prepare("SELECT COUNT(*) FROM project_user_roles WHERE user_id=? AND active=1 AND role_key='specialist'");$rolesQ->execute([$userId]);
if(!$isAdmin&&!(int)$rolesQ->fetchColumn()){http_response_code(403);exit(qltk_t('Forbidden'));}
if($_SERVER['REQUEST_METHOD']!=='POST')odcp_json(['ok'=>false,'message'=>'Method not allowed'],405);
if(empty($_SESSION['upload_compose_csrf'])||!hash_equals((string)$_SESSION['upload_compose_csrf'],(string)($_POST['csrf']??'')))odcp_json(['ok'=>false,'message'=>qltk_t('Phiên làm việc hết hạn. Hãy tải lại trang.')],403);
try{
 $od=qltk_od_token(qltk_od_read());
 $action=(string)($_POST['action']??'');
 if($action==='list'||$action==='list_editable'){
  $folderId=trim((string)($_POST['folder_id']??''));
  if($folderId===''){
   $url='https://graph.microsoft.com/v1.0/me/drive/root/children?$select=id,name,size,folder,file,lastModifiedDateTime&$top=100';
  }else{
   if(!preg_match('/^[A-Za-z0-9!_.$-]{5,512}$/',$folderId))throw new RuntimeException(qltk_t('Mã thư mục không hợp lệ.'));
   $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($folderId).'/children?$select=id,name,size,folder,file,lastModifiedDateTime&$top=100';
  }
  $items=qltk_od_http($url,['Authorization: Bearer '.$od['access_token']])['json'];
  $out=[];
  foreach(($items['value']??[]) as $item){
   $isFolder=!empty($item['folder']);$name=(string)($item['name']??'');
   $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
   $editableExt=['dwg','dxf','rvt','rfa','ifc','pln','pla','skp','3dm','3ds','step','stp','iges','igs','xlsx','xls','docx','doc','pptx','ppt','zip','7z','rar','csv','txt','xml'];
   if($isFolder||($action==='list_editable'?in_array($ext,$editableExt,true):$ext==='pdf')){
    $out[]=['id'=>(string)($item['id']??''),'name'=>$name,'folder'=>$isFolder,'size'=>(int)($item['size']??0),'modified'=>(string)($item['lastModifiedDateTime']??'')];
   }
  }
  usort($out,static function($a,$b){return ($a['folder']!==$b['folder'])?($a['folder']?-1:1):strcasecmp($a['name'],$b['name']);});
  odcp_json(['ok'=>true,'items'=>$out,'folder_id'=>$folderId]);
 }

 if($action==='select_editable'){
  $itemId=trim((string)($_POST['item_id']??''));
  if(!preg_match('/^[A-Za-z0-9!_.$-]{5,512}$/',$itemId))throw new RuntimeException(qltk_t('Mã tệp không hợp lệ.'));
  $meta=qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'?$select=id,name,size,file,parentReference,lastModifiedDateTime',['Authorization: Bearer '.$od['access_token']])['json'];
  $name=basename((string)($meta['name']??''));$size=(int)($meta['size']??0);$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
  $allowed=['dwg','dxf','rvt','rfa','ifc','pln','pla','skp','3dm','3ds','step','stp','iges','igs','xlsx','xls','docx','doc','pptx','ppt','zip','7z','rar','csv','txt','xml'];
  if(empty($meta['file'])||!in_array($ext,$allowed,true))throw new RuntimeException(qltk_t('Chỉ chọn được file nguồn thuộc định dạng QLTK hỗ trợ.'));
  if($size<1||$size>500*1024*1024)throw new RuntimeException(qltk_t('File nguồn phải có dung lượng từ 1 byte đến 500 MB.'));
  if(!isset($_SESSION['qltk_cloud_selections'])||!is_array($_SESSION['qltk_cloud_selections']))$_SESSION['qltk_cloud_selections']=[];
  foreach($_SESSION['qltk_cloud_selections'] as $oldToken=>$oldSelection){if(!is_array($oldSelection)||((int)($oldSelection['created_epoch']??0)<time()-3600))unset($_SESSION['qltk_cloud_selections'][$oldToken]);}
  $selectionToken=bin2hex(random_bytes(32));
  $_SESSION['qltk_cloud_selections'][$selectionToken]=['user_id'=>$userId,'provider'=>'onedrive','item_id'=>(string)($meta['id']??$itemId),'name'=>$name,'size'=>$size,'modified'=>(string)($meta['lastModifiedDateTime']??''),'mime_type'=>(string)($meta['file']['mimeType']??'application/octet-stream'),'selected_at'=>date('Y-m-d H:i:s'),'created_epoch'=>time()];
  odcp_json(['ok'=>true,'name'=>$name,'size'=>$size,'selection_token'=>$selectionToken]);
 }
 if($action==='download_url'){
  // Return only a short-lived Microsoft pre-authenticated URL. PDF bytes must
  // travel from OneDrive directly to the user's browser, never through PHP.
  $itemId=trim((string)($_POST['item_id']??''));
  if(!preg_match('/^[A-Za-z0-9!_.$-]{5,512}$/',$itemId))throw new RuntimeException(qltk_t('Mã tệp không hợp lệ.'));
  $meta=qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'?$select=id,name,size,file,parentReference,lastModifiedDateTime',['Authorization: Bearer '.$od['access_token']])['json'];
  $name=basename((string)($meta['name']??''));$size=(int)($meta['size']??0);
  if(empty($meta['file'])||strtolower(pathinfo($name,PATHINFO_EXTENSION))!=='pdf')throw new RuntimeException(qltk_t('Chỉ hỗ trợ PDF từ OneDrive.'));
  if($size<1||$size>100*1024*1024)throw new RuntimeException(qltk_t('PDF phải có dung lượng từ 1 byte đến 100 MB ở giai đoạn kiểm thử.'));
  // Ask Graph for its redirect, but do not follow it or download the file here.
  $downloadUrl='';$ch=curl_init('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'/content');
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$od['access_token']],CURLOPT_CONNECTTIMEOUT=>20,CURLOPT_TIMEOUT=>30,CURLOPT_HEADERFUNCTION=>static function($curl,$line)use(&$downloadUrl){if(stripos($line,'Location:')===0)$downloadUrl=trim(substr($line,9));return strlen($line);}]);
  $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
  if($body===false||$status!==302||$downloadUrl===''||stripos($downloadUrl,'https://')!==0)throw new RuntimeException(qltk_t('Microsoft không cấp URL tải PDF trực tiếp (HTTP ').$status.'). '.($err?:''));
  if(!isset($_SESSION['qltk_cloud_selections'])||!is_array($_SESSION['qltk_cloud_selections']))$_SESSION['qltk_cloud_selections']=[];
  foreach($_SESSION['qltk_cloud_selections'] as $oldToken=>$oldSelection){if(!is_array($oldSelection)||((int)($oldSelection['created_epoch']??0)<time()-3600))unset($_SESSION['qltk_cloud_selections'][$oldToken]);}
  $selectionToken=bin2hex(random_bytes(32));
  $_SESSION['qltk_cloud_selections'][$selectionToken]=['user_id'=>$userId,'provider'=>'onedrive','item_id'=>(string)($meta['id']??$itemId),'name'=>$name,'size'=>$size,'modified'=>(string)($meta['lastModifiedDateTime']??''),'selected_at'=>date('Y-m-d H:i:s'),'created_epoch'=>time()];
  odcp_json(['ok'=>true,'download_url'=>$downloadUrl,'name'=>$name,'size'=>$size,'selection_token'=>$selectionToken]);
 }
 throw new RuntimeException(qltk_t('Thao tác không được hỗ trợ.'));
}catch(Throwable $e){odcp_json(['ok'=>false,'message'=>qltk_t($e->getMessage())],400);}
