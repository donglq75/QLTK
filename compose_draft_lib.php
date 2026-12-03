<?php
declare(strict_types=1);

/* Compose draft persistence. Draft files live in OneDrive and never enter review folders. */

function ucd_fail(string $message): void {
    throw new RuntimeException($message);
}

function ucd_get_owned_draft(PDO $db, int $draftId, int $userId): array {
    $q=$db->prepare("SELECT * FROM compose_drafts WHERE id=? AND user_id=? LIMIT 1");
    $q->execute([$draftId,$userId]);
    $draft=$q->fetch();
    if(!$draft) ucd_fail('Không tìm thấy bản nháp hoặc bạn không có quyền truy cập.');
    return $draft;
}

function ucd_validate_scope(PDO $db, int $userId, bool $isAdmin, array $input): array {
    $projectId=(int)($input['project_id']??0);
    $areaId=(int)($input['area_id']??0);
    $buildingId=(int)($input['building_id']??0);
    $disciplineId=(int)($input['discipline_id']??0);
    $stageId=(int)($input['stage_id']??0);
    $consultantId=(int)($input['consultant_id']??0);
    if($projectId<1||$disciplineId<1||$stageId<1||$consultantId<1) ucd_fail('Hãy chọn Project, bộ môn, giai đoạn và đơn vị TVTK trước khi lưu nháp.');
    if(!uc_can_project($db,$userId,$isAdmin,$projectId,$disciplineId)) ucd_fail('Bạn không được phân công vào Project/bộ môn đã chọn.');
    $q=$db->prepare('SELECT id,code,name FROM projects WHERE id=?');$q->execute([$projectId]);$project=$q->fetch();
    if(!$project) ucd_fail('Project không tồn tại.');
    $q=$db->prepare("SELECT ps.id,ps.stage_code,ps.stage_name FROM project_stages ps WHERE ps.id=? AND ps.project_id=? AND ps.active=1 AND EXISTS (SELECT 1 FROM project_wbs_mappings wm WHERE wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id)");
    $q->execute([$stageId,$projectId]);$stage=$q->fetch();
    if(!$stage) ucd_fail('Giai đoạn chưa được xác nhận trong ánh xạ WBS.');
    $q=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');
    $q->execute([$disciplineId,$projectId]);$discipline=$q->fetch();
    if(!$discipline) ucd_fail('Bộ môn chưa được xác nhận trong cấu trúc Project.');
    $q=$db->prepare('SELECT id,consultant_code,consultant_name FROM project_consultants WHERE id=? AND project_id=? AND active=1');
    $q->execute([$consultantId,$projectId]);$consultant=$q->fetch();
    if(!$consultant) ucd_fail('Đơn vị TVTK không thuộc Project hoặc đã ngừng sử dụng.');
    $area=[];$building=[];
    if($areaId){$q=$db->prepare('SELECT id,code,name FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$projectId]);$area=$q->fetch()?:[];if(!$area)ucd_fail('Khu vực không thuộc Project đã chọn.');}
    if($buildingId){$q=$db->prepare('SELECT id,code,name,area_id FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$projectId]);$building=$q->fetch()?:[];if(!$building)ucd_fail('Công trình không thuộc Project đã chọn.');if($areaId&&(int)$building['area_id']!==$areaId)ucd_fail('Công trình không nằm trong khu vực đã chọn.');if(!$areaId&&!empty($building['area_id']))ucd_fail('Hãy chọn khu vực cha của công trình.');}
    return ['project_id'=>$projectId,'area_id'=>$areaId?:null,'building_id'=>$buildingId?:null,'discipline_id'=>$disciplineId,'stage_id'=>$stageId,'consultant_id'=>$consultantId,'project'=>$project,'stage'=>$stage,'discipline'=>$discipline,'consultant'=>$consultant,'area'=>$area,'building'=>$building];
}

function ucd_create_draft(PDO $db, int $userId, bool $isAdmin, array $input, array $od): array {
    $scope=ucd_validate_scope($db,$userId,$isAdmin,$input);
    $ins=$db->prepare("INSERT INTO compose_drafts(user_id,project_id,area_id,building_id,discipline_id,stage_id,consultant_id,status) VALUES(?,?,?,?,?,?,?,'draft')");
    $ins->execute([$userId,$scope['project_id'],$scope['area_id'],$scope['building_id'],$scope['discipline_id'],$scope['stage_id'],$scope['consultant_id']]);
    $draftId=(int)$db->lastInsertId();
    try{
        $path=qltk_od_project_discipline_path($scope['project'],(string)$scope['stage']['stage_name'],$scope['discipline'],[]);
        $folder=qltk_od_ensure_folder(array_merge($path,['0. BẢN NHÁP','DRAFT_'.$draftId.'_'.date('Ymd_His')]),$od);
        $db->prepare('UPDATE compose_drafts SET onedrive_folder_id=?,onedrive_url=? WHERE id=?')->execute([(string)($folder['id']??''),(string)($folder['webUrl']??''),$draftId]);
        return ['draft_id'=>$draftId,'folder_url'=>(string)($folder['webUrl']??'')];
    }catch(Throwable $e){
        $db->prepare('DELETE FROM compose_drafts WHERE id=?')->execute([$draftId]);
        throw $e;
    }
}

function ucd_upload_input_file(array $file, string $kind, string $draftFolderId, array $od, string $targetName): array {
    $error=(int)($file['error']??UPLOAD_ERR_NO_FILE);
    if($error!==UPLOAD_ERR_OK) ucd_fail('Không nhận được '.$kind.'. Kiểm tra giới hạn upload của hosting.');
    $tmp=(string)($file['tmp_name']??'');$size=(int)($file['size']??0);
    if($size<1||$size>500*1024*1024) ucd_fail($kind.' rỗng hoặc vượt giới hạn 500 MB.');
    if(!is_uploaded_file($tmp)) ucd_fail('Tệp '.$kind.' không hợp lệ.');
    return qltk_od_upload_to_folder($tmp,$targetName,$draftFolderId,$od);
}

function ucd_save_page(PDO $db, int $userId, int $draftId, array $post, array $files, array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);
    if((string)$draft['status']!=='draft') ucd_fail('Bản nháp này đã được phát hành hoặc không còn ở trạng thái chỉnh sửa.');
    $group=trim((string)($post['source_group_key']??''));
    $pageNo=(int)($post['page_no']??0);$pageCount=(int)($post['page_count']??0);
    $sourceName=basename((string)($post['source_name']??''));
    $title=trim((string)($post['short_title']??''));$description=trim((string)($post['description']??''));$change=trim((string)($post['change_note']??''));
    if(!preg_match('/^[a-f0-9-]{36}$/i',$group)||$pageNo<1||$pageCount<1||$pageNo>$pageCount||$pageCount>200)ucd_fail('Thông tin nhóm PDF/trang không hợp lệ.');
    if(function_exists('mb_strlen')&&mb_strlen($title,'UTF-8')>80)ucd_fail('Tên bản vẽ tối đa 80 ký tự.');
    $db->prepare("INSERT INTO compose_draft_pages(draft_id,source_group_key,source_page_no,source_page_count,original_page_name,short_title,description,change_note,status) VALUES(?,?,?,?,?,?,?,?,'draft') ON DUPLICATE KEY UPDATE source_page_count=VALUES(source_page_count),original_page_name=VALUES(original_page_name),short_title=VALUES(short_title),description=VALUES(description),change_note=VALUES(change_note),updated_at=NOW()")
       ->execute([$draftId,$group,$pageNo,$pageCount,$sourceName,$title,$description,$change]);
    $q=$db->prepare('SELECT * FROM compose_draft_pages WHERE draft_id=? AND source_group_key=? AND source_page_no=?');
    $q->execute([$draftId,$group,$pageNo]);$page=$q->fetch();
    if(!$page)ucd_fail('Không lưu được thông tin trang nháp.');
    $pageId=(int)$page['id'];
    $q=$db->prepare('SELECT * FROM compose_draft_sources WHERE draft_id=? AND source_group_key=?');
    $q->execute([$draftId,$group]);$source=$q->fetch();
    if(!$source){
        if(empty($files['source_pdf'])||(int)($files['source_pdf']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)ucd_fail('Chưa lưu được PDF nguồn. Hãy giữ file PDF gốc và thử lưu nháp lại.');
        $sourceFile=$files['source_pdf'];$sourceOriginal=basename((string)$sourceFile['name']);
        $sourceNameStored='DRAFT_'.$draftId.'_SOURCE_'.$group.'_'.preg_replace('/[^A-Za-z0-9._-]+/','_',$sourceOriginal);
        $sourceUploaded=ucd_upload_input_file($sourceFile,'PDF nguồn',$draft['onedrive_folder_id'],$od,$sourceNameStored);
        $sourceTmp=(string)$sourceFile['tmp_name'];
        $si=$db->prepare('INSERT INTO compose_draft_sources(draft_id,source_group_key,source_name,page_count,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?,?)');
        $si->execute([$draftId,$group,$sourceOriginal,$pageCount,(string)($sourceUploaded['name']??$sourceNameStored),(int)($sourceUploaded['size']??$sourceFile['size']),hash_file('sha256',$sourceTmp)?:'',(string)($sourceUploaded['id']??''),(string)($sourceUploaded['webUrl']??'')]);
    }else{
        $db->prepare('UPDATE compose_draft_sources SET page_count=?,source_name=? WHERE id=?')->execute([$pageCount,$sourceName?:$source['source_name'],(int)$source['id']]);
    }
    $page=ucd_get_owned_draft_page($db,$draftId,$pageId);
    if(empty($page['page_onedrive_item_id'])){
        if(empty($files['page_file'])||(int)($files['page_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)ucd_fail('Chưa lưu được PDF trang '.$pageNo.'. Hãy thử lưu nháp lại.');
        $pageFile=$files['page_file'];$pdf=$tmp=(string)$pageFile['tmp_name'];
        $fh=@fopen($tmp,'rb');$sig=$fh?fread($fh,5):'';if($fh)fclose($fh);if($sig!=='%PDF-')ucd_fail('Tệp trang không phải PDF hợp lệ.');
        $pageStored='DRAFT_'.$draftId.'_PAGE_'.$pageId.'_'.preg_replace('/[^A-Za-z0-9._-]+/','_',basename((string)$pageFile['name']));
        $pageUploaded=ucd_upload_input_file($pageFile,'PDF trang',$draft['onedrive_folder_id'],$od,$pageStored);
        $db->prepare('UPDATE compose_draft_pages SET page_file_name=?,page_file_size=?,page_file_sha256=?,page_onedrive_item_id=?,page_onedrive_url=? WHERE id=?')
           ->execute([(string)($pageUploaded['name']??$pageStored),(int)($pageUploaded['size']??$pageFile['size']),hash_file('sha256',$tmp)?:'',(string)($pageUploaded['id']??''),(string)($pageUploaded['webUrl']??''),$pageId]);
    }
    $allowed=['dwg','dxf','rvt','rfa','ifc','pln','pla','skp','3dm','3ds','step','stp','iges','igs','xlsx','xls','docx','doc','pptx','ppt','zip','7z','rar','csv','txt','xml'];
    if(isset($files['editable_files'])&&is_array($files['editable_files']['name']??null)){
        if(count($files['editable_files']['name'])>10)ucd_fail('Mỗi bản vẽ tối đa 10 file editable.');
        foreach($files['editable_files']['name'] as $i=>$original){
            $err=(int)($files['editable_files']['error'][$i]??UPLOAD_ERR_NO_FILE);if($err===UPLOAD_ERR_NO_FILE)continue;if($err!==UPLOAD_ERR_OK)ucd_fail('Không nhận được file editable thứ '.($i+1).'.');
            $tmp=(string)$files['editable_files']['tmp_name'][$i];$size=(int)$files['editable_files']['size'][$i];$original=basename((string)$original);$ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
            if(!in_array($ext,$allowed,true))ucd_fail('Định dạng editable không hỗ trợ: '.$original);
            if($size<1||$size>500*1024*1024||!is_uploaded_file($tmp))ucd_fail('File editable rỗng, quá lớn hoặc không hợp lệ: '.$original);
            $sha=hash_file('sha256',$tmp)?:'';$check=$db->prepare('SELECT id FROM compose_draft_editables WHERE draft_page_id=? AND file_sha256=? LIMIT 1');$check->execute([$pageId,$sha]);if($check->fetchColumn())continue;
            $safe=preg_replace('/[^A-Za-z0-9._-]+/','_',$original);$stored='DRAFT_'.$draftId.'_PAGE_'.$pageId.'_SRC_'.substr($sha,0,12).'_'.$safe;
            $uploaded=qltk_od_upload_to_folder($tmp,$stored,(string)$draft['onedrive_folder_id'],$od);
            $mime=function_exists('mime_content_type')?(mime_content_type($tmp)?:'application/octet-stream'):'application/octet-stream';
            $ins=$db->prepare('INSERT INTO compose_draft_editables(draft_page_id,original_filename,file_extension,file_size,mime_type,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?)');
            $ins->execute([$pageId,$original,$ext,(int)($uploaded['size']??$size),$mime,$sha,(string)($uploaded['id']??''),(string)($uploaded['webUrl']??'')]);
        }
    }
    $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
    $q=$db->prepare('SELECT COUNT(*) FROM compose_draft_editables WHERE draft_page_id=?');$q->execute([$pageId]);$editableCount=(int)$q->fetchColumn();
    return ['draft_page_id'=>$pageId,'editable_count'=>$editableCount,'saved'=>true];
}

function ucd_get_owned_draft_page(PDO $db,int $draftId,int $pageId): array {
    $q=$db->prepare('SELECT p.* FROM compose_draft_pages p JOIN compose_drafts d ON d.id=p.draft_id WHERE p.id=? AND p.draft_id=?');
    $q->execute([$pageId,$draftId]);$page=$q->fetch();if(!$page)ucd_fail('Không tìm thấy trang trong bản nháp.');return $page;
}

function ucd_list_drafts(PDO $db,int $userId,int $projectId=0): array {
    $sql="SELECT d.id,d.project_id,d.status,d.updated_at,p.code AS project_code,p.name AS project_name,di.code AS discipline_code,di.name AS discipline_name,ps.stage_code,ps.stage_name,pc.consultant_code,pc.consultant_name,(SELECT COUNT(*) FROM compose_draft_pages x WHERE x.draft_id=d.id) AS page_count,(SELECT COUNT(*) FROM compose_draft_pages x WHERE x.draft_id=d.id AND x.status='submitted') AS submitted_count FROM compose_drafts d JOIN projects p ON p.id=d.project_id JOIN disciplines di ON di.id=d.discipline_id JOIN project_stages ps ON ps.id=d.stage_id JOIN project_consultants pc ON pc.id=d.consultant_id WHERE d.user_id=? AND d.status='draft'";
    $args=[$userId];if($projectId>0){$sql.=' AND d.project_id=?';$args[]=$projectId;}$sql.=' ORDER BY d.updated_at DESC';
    $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll();
}

function ucd_load_draft(PDO $db,int $userId,int $draftId): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);
    if((string)$draft['status']!=='draft')ucd_fail('Bản nháp này không còn ở trạng thái chỉnh sửa.');
    $q=$db->prepare('SELECT p.*,s.source_name,s.page_count AS source_page_count,s.onedrive_item_id AS source_item_id,s.onedrive_url AS source_url FROM compose_draft_pages p LEFT JOIN compose_draft_sources s ON s.draft_id=p.draft_id AND s.source_group_key=p.source_group_key WHERE p.draft_id=? ORDER BY p.id');
    $q->execute([$draftId]);$pages=$q->fetchAll();
    foreach($pages as &$page){
        $e=$db->prepare('SELECT id,original_filename,file_extension,file_size,onedrive_url FROM compose_draft_editables WHERE draft_page_id=? ORDER BY id');$e->execute([(int)$page['id']]);$page['editables']=$e->fetchAll();
    }unset($page);
    return ['draft'=>$draft,'pages'=>$pages];
}
