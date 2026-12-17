<?php
declare(strict_types=1);
$isHttps=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
ini_set('session.use_strict_mode','1');ini_set('session.cookie_httponly','1');ini_set('session.cookie_samesite','Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
require_once __DIR__.'/qltk_i18n.php';
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('Method not allowed');}
$csrf=(string)($_SESSION['csrf']??'');
if($csrf===''||!hash_equals($csrf,(string)($_POST['csrf']??''))){http_response_code(403);exit(qltk_t('Phiên thao tác hết hạn.'));}
$lang=(string)($_POST['ui_language']??'vi');
if(!in_array($lang,['vi','en','zh'],true)){http_response_code(400);exit(qltk_t('Ngôn ngữ không hợp lệ.'));}
if(empty($_SESSION['uid'])){$_SESSION['ui_language']=$lang;$_SESSION['ui_language_guest_selected']=true;$return=(string)($_POST['return_to']??'index.php?screen=login');if($return===''||preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:~i',$return)||strpos($return,'\\\\')!==false)$return='index.php?screen=login';header('Location: '.$return);exit;}
$cfg=require __DIR__.'/config.php';
try{
 $db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $q=$db->prepare('UPDATE users SET ui_language=? WHERE id=? AND active=1');
 $q->execute([$lang,(int)$_SESSION['uid']]);
 if($q->rowCount()===0){$c=$db->prepare('SELECT id FROM users WHERE id=? AND active=1');$c->execute([(int)$_SESSION['uid']]);if(!$c->fetchColumn())throw new RuntimeException(qltk_t('Tài khoản không còn hoạt động.'));}
 $_SESSION['ui_language']=$lang;
}catch(Throwable $e){http_response_code(500);exit(qltk_t('Không lưu được ngôn ngữ. Kiểm tra migration v51 đã chạy chưa.'));}
$return=(string)($_POST['return_to']??'dashboard.php');
if($return===''||preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:~i',$return)||strpos($return,'\\')!==false)$return='dashboard.php';
header('Location: '.$return);exit;
