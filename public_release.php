<?php
declare(strict_types=1);
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, private');
$cfgFile=__DIR__.'/config.php';
if(!is_file($cfgFile)){http_response_code(503);exit(qltk_t('Dịch vụ chưa sẵn sàng.'));}
$cfg=require $cfgFile;
session_start();
if(isset($_GET['lang'])&&in_array((string)$_GET['lang'],['vi','en','zh'],true))$_SESSION['ui_language']=(string)$_GET['lang'];
require_once __DIR__.'/qltk_i18n.php';
$db=new PDO('mysql:host='.$cfg['db_host'].';dbname='.$cfg['db_name'].';charset=utf8mb4',$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function pubh($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
$token=trim((string)($_GET['t']??''));
if(!preg_match('/^[a-f0-9]{64}$/',$token)){http_response_code(404);exit(qltk_t('Không tìm thấy gói phát hành hoặc liên kết không còn hiệu lực.'));}
$q=$db->prepare("SELECT rp.*,p.code project_code,p.name project_name,d.name issuing_discipline
 FROM design_release_packages rp JOIN projects p ON p.id=rp.project_id
 JOIN disciplines d ON d.id=rp.issuing_discipline_id
 WHERE rp.public_token_hash=? AND rp.status='released' AND rp.public_link_revoked_at IS NULL LIMIT 1");
$q->execute([hash('sha256',$token)]);$pkg=$q->fetch();
if(!$pkg){http_response_code(404);exit(qltk_t('Liên kết không tồn tại, đã bị thu hồi hoặc gói chưa được phát hành.'));}
$latestUpdateUrl='';$latestUpdate=null;
$childrenQ=$db->prepare("SELECT newer.id,newer.package_code,newer.title,newer.package_version,newer.released_at,newer.public_token_hash,newer.public_token_ciphertext,newer.public_link_revoked_at
 FROM design_release_package_references rel
 JOIN design_release_packages newer ON newer.id=rel.package_id
 WHERE rel.referenced_package_id=? AND newer.status='released'
 ORDER BY newer.released_at DESC,newer.id DESC");
$frontier=[(int)$pkg['id']];$visited=[(int)$pkg['id']=>true];$updateCandidates=[];
while($frontier){
 $next=[];
 foreach($frontier as $sourcePackageId){
  $childrenQ->execute([$sourcePackageId]);
  foreach($childrenQ->fetchAll() as $child){
   $childId=(int)$child['id'];
   if(isset($visited[$childId]))continue;
   $visited[$childId]=true;$next[]=$childId;
   if(!empty($child['public_token_hash'])&&empty($child['public_link_revoked_at'])&&!empty($child['public_token_ciphertext']))$updateCandidates[]=$child;
  }
 }
 $frontier=$next;
}
if($updateCandidates&&function_exists('openssl_decrypt')){
 require_once __DIR__.'/onedrive_lib.php';$odConfig=qltk_od_read();$secret=(string)($odConfig['client_secret']??'');
 if($secret!==''){
  usort($updateCandidates,static function(array $a,array $b):int{$date=strcmp((string)$b['released_at'],(string)$a['released_at']);return $date!==0?$date:((int)$b['id']<=>(int)$a['id']);});
  foreach($updateCandidates as $candidate){
   $stored=base64_decode((string)$candidate['public_token_ciphertext'],true);
   if($stored===false||strlen($stored)<29)continue;
   $iv=substr($stored,0,12);$tag=substr($stored,12,16);$cipher=substr($stored,28);
   $newToken=openssl_decrypt($cipher,'aes-256-gcm',hash('sha256',$secret.'|QLTK public release token encryption v1',true),OPENSSL_RAW_DATA,$iv,$tag,'QLTK-public-link-v1');
   if(!is_string($newToken)||!preg_match('/^[a-f0-9]{64}$/',$newToken))continue;
   $host=(string)($_SERVER['HTTP_HOST']??'');
   if($host===''||preg_match('/[^a-zA-Z0-9.:-]/',$host))continue;
   $scheme=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';$basePath=rtrim(str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME']??'/'))),'/');
   $latestUpdateUrl=$scheme.'://'.$host.$basePath.'/public_release.php?t='.$newToken;
   $latestUpdate=$candidate;
   break;
  }
 }
}
$q=$db->prepare("SELECT i.id,i.snapshot_doc_code,i.snapshot_title,i.snapshot_stage,i.snapshot_discipline,i.snapshot_revision,i.item_note
 FROM design_release_package_items i WHERE i.package_id=? ORDER BY i.id");$q->execute([(int)$pkg['id']]);$items=$q->fetchAll();
$filesQ=$db->prepare("SELECT file_role,snapshot_file_name,public_share_url AS snapshot_onedrive_url,snapshot_revision
 FROM design_release_package_item_files WHERE package_item_id=? ORDER BY FIELD(file_role,'pdf','cad','other'),id");
$purpose=['coordination_internal'=>qltk_t('Phối hợp nội bộ'),'coordination_external'=>qltk_t('Phối hợp đơn vị ngoài'),'tender'=>qltk_t('Phục vụ đấu thầu'),'legal'=>qltk_t('Thủ tục pháp lý'),'quantity_survey'=>qltk_t('QS / tính khối lượng'),'construction'=>qltk_t('Phát hành thi công')];
?><!doctype html><html lang="<?=pubh(qltk_language())?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?=pubh($pkg['package_code'].' · '.$pkg['title'])?></title>
<style>
:root{--ink:#18304e;--muted:#64758b;--line:#dce4ee;--bg:#f3f6fb;--blue:#1556a2}*{box-sizing:border-box}body{margin:0;background:var(--bg);font:15px Arial,sans-serif;color:var(--ink)}main{max-width:920px;margin:26px auto;padding:0 14px}.card{background:#fff;border:1px solid var(--line);border-radius:13px;padding:18px;margin:14px 0}.muted{color:var(--muted)}.small{font-size:12px}.item{border:1px solid var(--line);border-radius:10px;padding:14px;margin:12px 0}.update-banner{padding:13px;border:1px solid #d8c99b;background:#fffaf0;border-radius:9px;margin-top:14px}.update-banner a{display:inline-block;margin-top:8px}.files{background:#f7f9fc;border-radius:9px;padding:10px;margin-top:10px}.file{display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid var(--line)}.file:last-child{border:0}.file-name{flex:1;min-width:0;overflow-wrap:anywhere}.role{font-size:11px;font-weight:bold;text-transform:uppercase;color:#31577f}.btn{display:inline-block;background:var(--blue);color:#fff;text-decoration:none;padding:9px 12px;border-radius:7px;font-size:13px;font-weight:bold}.meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.meta div{background:#f6f8fb;padding:10px;border-radius:8px}.meta span{display:block;color:var(--muted);font-size:11px;margin-bottom:4px}@media(max-width:600px){.meta{grid-template-columns:1fr}.card{padding:13px}}
</style></head><body><div class="language-picker" style="display:flex;justify-content:flex-end;gap:10px;max-width:920px;margin:12px auto 0;padding:0 14px;font-size:13px"><a href="?t=<?=pubh($token)?>&amp;lang=vi"><?=qltk_t('Tiếng Việt')?></a><a href="?t=<?=pubh($token)?>&amp;lang=en">English</a><a href="?t=<?=pubh($token)?>&amp;lang=zh">中文</a></div><main>
<div class="card"><div class="small muted"><?=qltk_t('HỒ SƠ PHÁT HÀNH QLTK')?></div><h1><?=pubh($pkg['package_code'].' · '.$pkg['title'])?></h1><div class="meta">
<div><span><?=qltk_t('Dự án')?></span><b><?=pubh($pkg['project_code'].' · '.$pkg['project_name'])?></b></div>
<div><span><?=qltk_t('Mục đích')?></span><b><?=pubh($purpose[$pkg['purpose']]??$pkg['purpose'])?></b></div>
<div><span><?=qltk_t('Bộ môn phát hành')?></span><b><?=pubh($pkg['issuing_discipline'])?></b></div>
<div><span><?=qltk_t('Ngày phát hành')?></span><b><?=pubh($pkg['released_at']??'')?></b></div>
</div>
<?php if(!empty($pkg['scope_description'])):?><p><b><?=qltk_t('Phạm vi:')?></b><br><?=nl2br(pubh($pkg['scope_description']))?></p><?php endif?>
<?php if(!empty($pkg['purpose_detail'])):?><p><b><?=qltk_t('Ghi chú:')?></b><br><?=nl2br(pubh($pkg['purpose_detail']))?></p><?php endif?>
<?php if($latestUpdateUrl!==''):?><div class="update-banner"><b><?=qltk_t('Gói này đã có phiên bản cập nhật mới')?></b><p class="small"><?=qltk_t('Phiên bản mới:')?> <?=pubh($latestUpdate['package_code'].' · '.$latestUpdate['title'].' · '.($latestUpdate['package_version']??''))?> · <?=qltk_t('Phát hành:')?> <?=pubh($latestUpdate['released_at']??'')?></p><a class="btn" href="<?=pubh($latestUpdateUrl)?>"> <?=qltk_t('Xem gói cập nhật mới')?></a><p class="small muted"><?=qltk_t('Liên kết này mở bản phát hành mới; nội dung gói hiện tại vẫn được lưu giữ như lịch sử.')?></p></div><?php endif?>
</div>
<div class="card"><h2><?=qltk_t('Danh mục bản vẽ và tệp đính kèm')?> (<?=count($items)?>)</h2>
<?php foreach($items as $it):?><section class="item"><div><b><?=pubh($it['snapshot_doc_code'].' · '.$it['snapshot_title'])?></b> <span class="role"><?=pubh($it['snapshot_revision'])?></span></div><div class="small muted"><?=pubh($it['snapshot_discipline'].' · '.$it['snapshot_stage'])?></div>
<?php if(!empty($it['item_note'])):?><p class="small"><?=nl2br(pubh($it['item_note']))?></p><?php endif?>
<div class="files"><?php $filesQ->execute([(int)$it['id']]);$files=$filesQ->fetchAll();if(!$files && !empty($it['snapshot_file_name'])):$files=[['file_role'=>'other','snapshot_file_name'=>$it['snapshot_file_name'],'snapshot_onedrive_url'=>'','snapshot_revision'=>$it['snapshot_revision']]];endif?>
<?php foreach($files as $file):?><div class="file"><div class="file-name"><div class="role"><?=pubh(['pdf'=>'PDF','cad'=>'CAD','other'=>qltk_t('Tệp')][$file['file_role']]??'Tệp')?></div><b><?=pubh($file['snapshot_file_name'])?></b></div><?php if(!empty($file['snapshot_onedrive_url'])):?><a class="btn" href="<?=pubh($file['snapshot_onedrive_url'])?>" target="_blank" rel="noopener noreferrer"> <?=qltk_t('Mở / tải')?></a><?php else:?><span class="small muted"> <?=qltk_t('Chưa có link tệp')?></span><?php endif?></div><?php endforeach?>
</div></section><?php endforeach?>
<?php if(!$items):?><p class="muted"><?=qltk_t('Gói chưa có bản vẽ thành phần.')?></p><?php endif?>
</div><p class="small muted"><?=qltk_t('Đây là bản danh mục được chia sẻ từ gói phát hành đã duyệt. Các tệp được mở từ kho lưu trữ được chỉ định trong hồ sơ.')?></p>
</main></body></html>