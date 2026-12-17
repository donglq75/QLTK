<?php
declare(strict_types=1);
require_once __DIR__.'/qltk_i18n.php';

/* Compose draft persistence. Draft files live in OneDrive and never enter review folders. */

function ucd_fail(string $message): void {
    throw new RuntimeException($message);
}


/** Store one small browser-uploaded chunk in a private temporary file. */
function ucd_store_upload_chunk(int $userId, int $draftId, array $post, array $files): array {
    $uploadId=trim((string)($post['chunk_upload_id']??''));
    $index=(int)($post['chunk_index']??-1);
    $offset=(int)($post['chunk_offset']??-1);
    $total=(int)($post['chunk_total']??0);
    if(!preg_match('/^[a-f0-9-]{36}$/i',$uploadId)||$index<0||$total<1||$index>=$total||$offset<0) ucd_fail(qltk_t('Thông tin phần tải lên không hợp lệ.'));
    $file=$files['chunk_file']??[];
    if((int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) ucd_fail(qltk_t('Không nhận được phần dữ liệu PDF. Hãy thử lưu nháp lại.'));
    $tmp=(string)($file['tmp_name']??'');$size=(int)($file['size']??0);
    if($size<1||$size>10*1024*1024||!is_uploaded_file($tmp)) ucd_fail(qltk_t('Mỗi phần tải lên phải có dung lượng từ 1 đến 10 MB.'));
    $prefix=sys_get_temp_dir().DIRECTORY_SEPARATOR.'qltk_compose_'.$userId.'_'.$draftId.'_';
    foreach(glob($prefix.'*.part')?:[] as $stale){if(is_file($stale)&&filemtime($stale)<time()-86400)@unlink($stale);}
    $path=$prefix.strtolower($uploadId).'.part';
    $current=is_file($path)?(int)filesize($path):0;
    // Idempotency: a prior request may have reached the server even if its response was lost.
    if($current===$offset+$size){
        $existing=@fopen($path,'rb');$incoming=@fopen($tmp,'rb');
        if(!$existing||!$incoming){if($existing)fclose($existing);if($incoming)fclose($incoming);ucd_fail(qltk_t('Không thể xác minh phần tải lên đã nhận.'));}
        fseek($existing,$offset);$same=true;
        while(!feof($incoming)){$a=fread($existing,1024*1024);$b=fread($incoming,1024*1024);if($a!==$b){$same=false;break;}}
        fclose($existing);fclose($incoming);
        if($same)return ['received_bytes'=>$current,'chunk_index'=>$index,'chunk_total'=>$total,'complete'=>($index+1===$total),'duplicate'=>true];
    }
    if($current!==$offset) ucd_fail(qltk_t('Thứ tự các phần tải lên không khớp. Hãy thử lưu nháp lại từ đầu.'));
    $in=@fopen($tmp,'rb');$out=@fopen($path,$index===0?'wb':'ab');
    if(!$in||!$out){if($in)fclose($in);if($out)fclose($out);ucd_fail(qltk_t('Hosting không tạo/ghi được tệp tạm. Kiểm tra dung lượng ổ đĩa và quyền ghi.'));}
    try{if(stream_copy_to_stream($in,$out)!==$size)ucd_fail(qltk_t('Hosting chỉ ghi được một phần dữ liệu.'));}
    finally{fclose($in);fclose($out);}
    return ['received_bytes'=>$current+$size,'chunk_index'=>$index,'chunk_total'=>$total,'complete'=>($index+1===$total)];
}

/** Resolve a completed chunk upload only within the current user's draft. */
function ucd_chunked_file(int $userId,int $draftId,array $post,string $field='chunk_upload_id'): array {
    $id=trim((string)($post[$field]??''));$name=basename((string)($post['chunk_file_name']??'PDF.pdf'));
    $expected=(int)($post['chunk_file_size']??0);
    if(!preg_match('/^[a-f0-9-]{36}$/i',$id)||$expected<1||$expected>500*1024*1024) ucd_fail(qltk_t('Thiếu thông tin tệp PDF đã tải theo từng phần.'));
    $path=sys_get_temp_dir().DIRECTORY_SEPARATOR.'qltk_compose_'.$userId.'_'.$draftId.'_'.strtolower($id).'.part';
    if(!is_file($path)||(int)filesize($path)!==$expected) ucd_fail(qltk_t('Tệp PDF tải theo từng phần chưa hoàn tất hoặc đã hết hạn. Hãy tải lại PDF.'));
    $fh=@fopen($path,'rb');$sig=$fh?fread($fh,5):'';if($fh)fclose($fh);
    if($sig!=='%PDF-') ucd_fail(qltk_t('Tệp tải lên không có định dạng PDF hợp lệ.'));
    return ['error'=>UPLOAD_ERR_OK,'tmp_name'=>$path,'name'=>$name,'size'=>$expected,'chunked'=>true];
}

function ucd_remove_chunked_file(int $userId,int $draftId,array $post): void {
    $id=trim((string)($post['chunk_upload_id']??''));
    if(!preg_match('/^[a-f0-9-]{36}$/i',$id))return;
    $path=sys_get_temp_dir().DIRECTORY_SEPARATOR.'qltk_compose_'.$userId.'_'.$draftId.'_'.strtolower($id).'.part';
    if(is_file($path))@unlink($path);
}

function ucd_get_owned_draft(PDO $db, int $draftId, int $userId): array {
    $q=$db->prepare("SELECT * FROM compose_drafts WHERE id=? AND user_id=? LIMIT 1");
    $q->execute([$draftId,$userId]);
    $draft=$q->fetch();
    if(!$draft) ucd_fail(qltk_t('Không tìm thấy bản nháp hoặc bạn không có quyền truy cập.'));
    return $draft;
}

function ucd_validate_scope(PDO $db, int $userId, bool $isAdmin, array $input): array {
    $projectId=(int)($input['project_id']??0);$areaId=(int)($input['area_id']??0);$buildingId=(int)($input['building_id']??0);
    $disciplineId=(int)($input['discipline_id']??0);$scopeType=(string)($input['scope_type']??'design');
    $stageId=(int)($input['stage_id']??0);$consultantId=(int)($input['consultant_id']??0);
    $packageId=(int)($input['contract_package_id']??0);$contractorId=(int)($input['contractor_id']??0);
    if($projectId<1||$disciplineId<1)ucd_fail(qltk_t('Hãy chọn Project và bộ môn.'));
    if(!uc_can_project($db,$userId,$isAdmin,$projectId,$disciplineId))ucd_fail(qltk_t('Bạn không được phân công vào Project/bộ môn đã chọn.'));
    $q=$db->prepare('SELECT id,code,name FROM projects WHERE id=?');$q->execute([$projectId]);$project=$q->fetch();if(!$project)ucd_fail(qltk_t('Project không tồn tại.'));
    $q=$db->prepare('SELECT d.id,d.code,d.name FROM disciplines d JOIN project_disciplines pd ON pd.discipline_id=d.id WHERE d.id=? AND pd.project_id=? AND d.active=1');$q->execute([$disciplineId,$projectId]);$discipline=$q->fetch();if(!$discipline)ucd_fail(qltk_t('Bộ môn chưa được xác nhận trong cấu trúc Project.'));
    $area=[];$building=[];
    if($scopeType==='construction'){
        if($packageId<1||$contractorId<1)ucd_fail(qltk_t('Shop Drawing cần chọn gói thầu và nhà thầu thi công.'));
        $q=$db->prepare("SELECT cp.*,pc.contractor_code,pc.contractor_name,pc.id AS selected_contractor_id FROM project_contract_packages cp JOIN project_contractors pc ON pc.id=? AND pc.project_id=cp.project_id AND pc.active=1 WHERE cp.id=? AND cp.project_id=? AND cp.active=1 AND (cp.contractor_id IS NULL OR cp.contractor_id=pc.id)");
        $q->execute([$contractorId,$packageId,$projectId]);$package=$q->fetch();if(!$package)ucd_fail(qltk_t('Gói thầu hoặc nhà thầu không thuộc Project, đã ngừng sử dụng, hoặc nhà thầu chưa được gán cho gói.'));
        // A package may be a general / cross-discipline Shop Drawing scope.
        // Enforce WBS discipline membership only when the package has at least
        // one active discipline explicitly mapped; an unmapped package remains
        // valid and the submitting specialist's own discipline is retained.
        $mappedQ=$db->prepare('SELECT COUNT(*) FROM project_package_disciplines WHERE project_id=? AND package_id=? AND active=1');
        $mappedQ->execute([$projectId,$packageId]);
        if((int)$mappedQ->fetchColumn()>0){
            $q=$db->prepare('SELECT COUNT(*) FROM project_package_disciplines WHERE project_id=? AND package_id=? AND discipline_id=? AND active=1');
            $q->execute([$projectId,$packageId,$disciplineId]);
            if(!(int)$q->fetchColumn())ucd_fail(qltk_t('Bộ môn này chưa được xác nhận tham gia gói thầu trong cấu trúc WBS. Hãy kiểm tra ánh xạ bộ môn của gói thầu.'));
        }
        $areaId=(int)($package['area_id']??0);$buildingId=(int)($package['building_id']??0);
        if($buildingId){
            $q=$db->prepare('SELECT id,code,name,area_id FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$projectId]);$building=$q->fetch()?:[];
            if(!$building)ucd_fail(qltk_t('Công trình gắn với gói thầu không thuộc Project hiện tại.'));
            if($areaId&&(int)($building['area_id']??0)!==$areaId)ucd_fail(qltk_t('Khu vực và công trình gắn với gói thầu không khớp nhau.'));
            if(!$areaId)$areaId=(int)($building['area_id']??0);
        }
        if($areaId){
            $q=$db->prepare('SELECT id,code,name FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$projectId]);$area=$q->fetch()?:[];
            if(!$area)ucd_fail(qltk_t('Khu vực gắn với gói thầu không thuộc Project hiện tại.'));
        }
        $stage=['id'=>null,'stage_code'=>'SHOP','stage_name'=>'Shop Drawing'];
        $consultant=['id'=>null,'consultant_code'=>$package['contractor_code'],'consultant_name'=>$package['contractor_name']];
        return ['scope_type'=>'construction','project_id'=>$projectId,'area_id'=>$areaId?:null,'building_id'=>$buildingId?:null,'discipline_id'=>$disciplineId,'stage_id'=>null,'consultant_id'=>null,'contract_package_id'=>$packageId,'contractor_id'=>$contractorId,'package'=>$package,'contractor'=>['id'=>$contractorId,'contractor_code'=>$package['contractor_code'],'contractor_name'=>$package['contractor_name']],'project'=>$project,'stage'=>$stage,'discipline'=>$discipline,'consultant'=>$consultant,'area'=>$area,'building'=>$building];
    }
    if($stageId<1||$consultantId<1)ucd_fail(qltk_t('Hãy chọn giai đoạn thiết kế và đơn vị TVTK.'));
    $q=$db->prepare("SELECT ps.id,ps.stage_code,ps.stage_name FROM project_stages ps WHERE ps.id=? AND ps.project_id=? AND ps.active=1 AND EXISTS (SELECT 1 FROM project_wbs_mappings wm WHERE wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id)");$q->execute([$stageId,$projectId]);$stage=$q->fetch();if(!$stage)ucd_fail(qltk_t('Giai đoạn chưa được xác nhận trong ánh xạ WBS.'));
    $q=$db->prepare('SELECT id,consultant_code,consultant_name FROM project_consultants WHERE id=? AND project_id=? AND active=1');$q->execute([$consultantId,$projectId]);$consultant=$q->fetch();if(!$consultant)ucd_fail(qltk_t('Đơn vị TVTK không thuộc Project hoặc đã ngừng sử dụng.'));
    if($areaId){$q=$db->prepare('SELECT id,code,name FROM project_areas WHERE id=? AND project_id=?');$q->execute([$areaId,$projectId]);$area=$q->fetch()?:[];if(!$area)ucd_fail(qltk_t('Khu vực không thuộc Project đã chọn.'));}
    if($buildingId){$q=$db->prepare('SELECT id,code,name,area_id FROM project_buildings WHERE id=? AND project_id=?');$q->execute([$buildingId,$projectId]);$building=$q->fetch()?:[];if(!$building)ucd_fail(qltk_t('Công trình không thuộc Project đã chọn.'));if($areaId&&(int)$building['area_id']!==$areaId)ucd_fail(qltk_t('Công trình không nằm trong khu vực đã chọn.'));if(!$areaId&&!empty($building['area_id']))ucd_fail(qltk_t('Hãy chọn khu vực cha của công trình.'));}
    return ['scope_type'=>'design','project_id'=>$projectId,'area_id'=>$areaId?:null,'building_id'=>$buildingId?:null,'discipline_id'=>$disciplineId,'stage_id'=>$stageId,'consultant_id'=>$consultantId,'contract_package_id'=>null,'contractor_id'=>null,'project'=>$project,'stage'=>$stage,'discipline'=>$discipline,'consultant'=>$consultant,'area'=>$area,'building'=>$building];
}

function ucd_create_draft(PDO $db, int $userId, bool $isAdmin, array $input, array $od): array {
    $updateDocumentId=(int)($input['update_document_id']??0);
    if($updateDocumentId>0){
        // CURRENT update: the database record is authoritative. Never require
        // disabled browser selects to be posted or trust client-supplied scope.
        $currentQ=$db->prepare("SELECT d.id,d.project_id,d.project_area_id,d.project_building_id,d.project_stage_id,d.discipline_id,d.project_consultant_id,d.project_contract_package_id,d.project_contractor_id,d.title
            FROM documents d WHERE d.id=? LIMIT 1");
        $currentQ->execute([$updateDocumentId]);$current=$currentQ->fetch(PDO::FETCH_ASSOC);
        if(!$current)ucd_fail(qltk_t('Không tìm thấy bản vẽ CURRENT cần cập nhật.'));
        $projectId=(int)$current['project_id'];$disciplineId=(int)$current['discipline_id'];
        if(!uc_can_project($db,$userId,$isAdmin,$projectId,$disciplineId))ucd_fail(qltk_t('Bạn không được phân công Project/bộ môn của bản vẽ CURRENT này.'));
        $approvedQ=$db->prepare("SELECT id FROM document_files WHERE document_id=? AND is_current=1 AND review_status IN ('approved','legacy_approved') LIMIT 1");
        $approvedQ->execute([$updateDocumentId]);if(!$approvedQ->fetchColumn())ucd_fail(qltk_t('Chỉ được cập nhật bản vẽ đang CURRENT và đã duyệt.'));
        $isConstruction=(int)($current['project_contract_package_id']??0)>0;
        $scopeInput=[
            'project_id'=>$projectId,'scope_type'=>$isConstruction?'construction':'design',
            'area_id'=>(int)($current['project_area_id']??0),'building_id'=>(int)($current['project_building_id']??0),
            'discipline_id'=>$disciplineId,'stage_id'=>(int)($current['project_stage_id']??0),
            'consultant_id'=>(int)($current['project_consultant_id']??0),
            'contract_package_id'=>(int)($current['project_contract_package_id']??0),
            'contractor_id'=>(int)($current['project_contractor_id']??0)
        ];
        $scope=ucd_validate_scope($db,$userId,$isAdmin,$scopeInput);
    }else{
        $scope=ucd_validate_scope($db,$userId,$isAdmin,$input);
    }
    $clientKey=trim((string)($input['draft_client_key']??''));
    if(!preg_match('/^[a-f0-9-]{36}$/i',$clientKey))ucd_fail(qltk_t('Thiếu mã nhận diện bản nháp. Hãy tải lại trang và thử lại.'));
    $existingQ=$db->prepare('SELECT id,onedrive_url FROM compose_drafts WHERE user_id=? AND client_key=? LIMIT 1');$existingQ->execute([$userId,$clientKey]);$existing=$existingQ->fetch();
    if($existing)return ['draft_id'=>(int)$existing['id'],'folder_url'=>(string)$existing['onedrive_url'],'already_created'=>true];
    $ins=$db->prepare("INSERT INTO compose_drafts(user_id,client_key,project_id,scope_type,area_id,building_id,discipline_id,stage_id,consultant_id,contract_package_id,contractor_id,update_document_id,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,'draft')");
    $ins->execute([$userId,$clientKey,$scope['project_id'],$scope['scope_type'],$scope['area_id'],$scope['building_id'],$scope['discipline_id'],$scope['stage_id'],$scope['consultant_id'],$scope['contract_package_id'],$scope['contractor_id'],$updateDocumentId?:null]);
    $draftId=(int)$db->lastInsertId();
    try{
        if(($scope['scope_type']??'design')==='construction'){
            $package=$scope['package'];$contractor=$scope['contractor'];
            $draftPath=[QLTK_ONEDRIVE_FOLDER,'01_DU_AN',qltk_od_folder_name((string)$scope['project']['code'].' - '.(string)$scope['project']['name']),'2. HS thi cong'];
            if(!empty($scope['area']['code']))$draftPath[]=qltk_od_folder_name((string)$scope['area']['code'].' - '.(string)$scope['area']['name']);
            if(!empty($scope['building']['code']))$draftPath[]=qltk_od_folder_name((string)$scope['building']['code'].' - '.(string)$scope['building']['name']);
            $draftPath[]=qltk_od_folder_name((string)$package['package_code'].' - '.(string)$package['package_name']);
            $draftPath[]=qltk_od_folder_name((string)$contractor['contractor_code'].' - '.(string)$contractor['contractor_name']);
            $draftPath[]='0. BẢN NHÁP';$draftPath[]='DRAFT_'.$draftId.'_'.date('Ymd_His');
            $folder=qltk_od_ensure_folder($draftPath,$od);
        }else{
            $stageQ=$db->prepare("SELECT DISTINCT ps.stage_code,ps.stage_name,ps.sort_order,ps.id FROM project_stages ps INNER JOIN project_wbs_mappings wm ON wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id WHERE ps.project_id=? AND ps.active=1 AND TRIM(ps.stage_code)<>'' AND TRIM(ps.stage_name)<>'' ORDER BY ps.sort_order,ps.id");$stageQ->execute([$scope['project_id']]);$projectStages=$stageQ->fetchAll();
            $path=qltk_od_project_discipline_path($scope['project'],(string)$scope['stage']['stage_name'],$scope['discipline'],$projectStages);
            $folder=qltk_od_ensure_folder(array_merge($path,['0. BẢN NHÁP','DRAFT_'.$draftId.'_'.date('Ymd_His')]),$od);
        }
        if(empty($folder['id']))ucd_fail(qltk_t('OneDrive không trả về mã thư mục bản nháp.'));
        $db->prepare('UPDATE compose_drafts SET onedrive_folder_id=?,onedrive_url=? WHERE id=?')->execute([(string)($folder['id']??''),(string)($folder['webUrl']??''),$draftId]);
        return ['draft_id'=>$draftId,'folder_url'=>(string)($folder['webUrl']??'')];
    }catch(Throwable $e){
        $db->prepare('DELETE FROM compose_drafts WHERE id=?')->execute([$draftId]);
        throw $e;
    }
}

function ucd_upload_input_file(array $file, string $kind, string $draftFolderId, array $od, string $targetName): array {
    if($draftFolderId==='')ucd_fail(qltk_t('Thiếu thư mục OneDrive lưu bản nháp.'));
    $error=(int)($file['error']??UPLOAD_ERR_NO_FILE);
    if($error!==UPLOAD_ERR_OK) {
        $reason=[
            UPLOAD_ERR_INI_SIZE=>'tệp vượt upload_max_filesize của hosting',
            UPLOAD_ERR_FORM_SIZE=>'tệp vượt giới hạn dung lượng của biểu mẫu',
            UPLOAD_ERR_PARTIAL=>'hosting chỉ nhận được một phần tệp',
            UPLOAD_ERR_NO_FILE=>'trình duyệt không gửi tệp lên máy chủ',
            UPLOAD_ERR_NO_TMP_DIR=>'hosting thiếu thư mục tạm để nhận tệp',
            UPLOAD_ERR_CANT_WRITE=>'hosting không ghi được tệp tạm (kiểm tra dung lượng/quyền ghi)',
            UPLOAD_ERR_EXTENSION=>'một tiện ích PHP đã chặn việc tải tệp'
        ][$error]??('mã lỗi upload '.$error);
        ucd_fail('Không nhận được '.$kind.': '.$reason.'.');
    }
    $tmp=(string)($file['tmp_name']??'');$size=(int)($file['size']??0);
    if($size<1||$size>500*1024*1024) ucd_fail($kind.' rỗng hoặc vượt giới hạn 500 MB.');
    if(empty($file['chunked'])&&!is_uploaded_file($tmp)) ucd_fail('Tệp '.$kind.' không hợp lệ.');
    return qltk_od_upload_to_folder($tmp,$targetName,$draftFolderId,$od);
}

function ucd_save_page(PDO $db, int $userId, bool $isAdmin, int $draftId, array $post, array $files, array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);
    ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft') ucd_fail(qltk_t('Bản nháp này đã được phát hành hoặc không còn ở trạng thái chỉnh sửa.'));
    $group=trim((string)($post['source_group_key']??''));
    $pageNo=(int)($post['page_no']??0);$pageCount=(int)($post['page_count']??0);$isWholePdf=!empty($post['is_whole_pdf']);
    $sourceName=basename((string)($post['source_name']??''));$pageOriginalName=basename((string)($post['page_original_name']??''));
    $title=trim((string)($post['short_title']??''));$description=trim((string)($post['description']??''));$change=trim((string)($post['change_note']??''));
    $pageUpdateDocumentId=(int)($post['update_document_id']??0);
    if($pageUpdateDocumentId>0){
        $targetQ=$db->prepare("SELECT d.id,d.project_id,d.project_area_id,d.project_building_id,d.project_stage_id,d.discipline_id,d.project_consultant_id,d.project_contract_package_id,d.project_contractor_id
            FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved')
            WHERE d.id=? AND d.project_id=? LIMIT 1");
        $targetQ->execute([$pageUpdateDocumentId,(int)$draft['project_id']]);$target=$targetQ->fetch(PDO::FETCH_ASSOC);
        if(!$target)ucd_fail(qltk_t('Bản vẽ được chọn không còn CURRENT hoặc không thuộc Project của đợt cập nhật.'));
        if(!uc_can_project($db,$userId,$isAdmin,(int)$target['project_id'],(int)$target['discipline_id']))ucd_fail(qltk_t('Bạn không được phân công bộ môn của bản vẽ được chọn.'));
        foreach(['project_area_id'=>'area_id','project_building_id'=>'building_id','project_stage_id'=>'stage_id','discipline_id'=>'discipline_id','project_consultant_id'=>'consultant_id','project_contract_package_id'=>'contract_package_id','project_contractor_id'=>'contractor_id'] as $dbKey=>$draftKey){
            if((int)($target[$dbKey]??0)!==(int)($draft[$draftKey]??0))ucd_fail(qltk_t('Các bản vẽ trong cùng một đợt phải cùng phạm vi khu vực, công trình, giai đoạn, bộ môn và TVTK/nhà thầu.'));
        }
    }elseif(!empty($draft['update_document_id'])){$pageUpdateDocumentId=(int)$draft['update_document_id'];}
    if(!preg_match('/^[a-f0-9-]{36}$/i',$group)||$pageNo<1||$pageCount<1||$pageNo>$pageCount||$pageCount>200||($isWholePdf&&$pageNo!==1))ucd_fail(qltk_t('Thông tin nhóm PDF/trang không hợp lệ.'));
    if(function_exists('mb_strlen')&&mb_strlen($title,'UTF-8')>80)ucd_fail(qltk_t('Tên bản vẽ tối đa 80 ký tự.'));
    $existingPageQ=$db->prepare('SELECT id,status,document_file_id FROM compose_draft_pages WHERE draft_id=? AND source_group_key=? AND source_page_no=?');$existingPageQ->execute([$draftId,$group,$pageNo]);$existingPage=$existingPageQ->fetch();if($existingPage&&(string)$existingPage['status']==='submitted'){$submittedFileQ=$db->prepare('SELECT id,revision,file_name FROM document_files WHERE id=?');$submittedFileQ->execute([(int)$existingPage['document_file_id']]);$submittedFile=$submittedFileQ->fetch()?:[];return ['draft_page_id'=>(int)$existingPage['id'],'already_submitted'=>true,'document_file_id'=>(int)($submittedFile['id']??$existingPage['document_file_id']),'revision'=>(string)($submittedFile['revision']??''),'file_name'=>(string)($submittedFile['file_name']??'')];}
    $db->prepare("INSERT INTO compose_draft_pages(draft_id,update_document_id,source_group_key,source_pdf_name,source_page_no,source_page_count,original_page_name,short_title,description,change_note,is_whole_pdf,status) VALUES(?,?,?,?,?,?,?,?,?,?,?, 'draft') ON DUPLICATE KEY UPDATE update_document_id=IF(status='submitted',update_document_id,VALUES(update_document_id)),source_pdf_name=IF(status='submitted',source_pdf_name,VALUES(source_pdf_name)),source_page_count=IF(status='submitted',source_page_count,VALUES(source_page_count)),original_page_name=IF(status='submitted',original_page_name,VALUES(original_page_name)),short_title=IF(status='submitted',short_title,VALUES(short_title)),description=IF(status='submitted',description,VALUES(description)),change_note=IF(status='submitted',change_note,VALUES(change_note)),is_whole_pdf=IF(status='submitted',is_whole_pdf,VALUES(is_whole_pdf)),updated_at=IF(status='submitted',updated_at,NOW())")
       ->execute([$draftId,$pageUpdateDocumentId?:null,$group,$sourceName,$pageNo,$pageCount,($pageOriginalName!==''?$pageOriginalName:$sourceName),$title,$description,$change,$isWholePdf?1:0]);
    $q=$db->prepare('SELECT * FROM compose_draft_pages WHERE draft_id=? AND source_group_key=? AND source_page_no=?');
    $q->execute([$draftId,$group,$pageNo]);$page=$q->fetch();
    if(!$page)ucd_fail(qltk_t('Không lưu được thông tin trang nháp.'));
    if((string)$page['status']==='submitted'){$submittedFileQ=$db->prepare('SELECT id,revision,file_name FROM document_files WHERE id=?');$submittedFileQ->execute([(int)$page['document_file_id']]);$submittedFile=$submittedFileQ->fetch()?:[];return ['draft_page_id'=>(int)$page['id'],'already_submitted'=>true,'document_file_id'=>(int)($submittedFile['id']??$page['document_file_id']),'revision'=>(string)($submittedFile['revision']??''),'file_name'=>(string)($submittedFile['file_name']??'')];}
    $pageId=(int)$page['id'];
    if(!empty($post['direct_prepare_only'])){
        return ['draft_page_id'=>$pageId,'page_file_saved'=>false,'direct_upload_ready'=>true];
    }
    if(empty($page['page_onedrive_item_id'])){
        $pageFile=!empty($post['chunk_upload_id'])?ucd_chunked_file($userId,$draftId,$post):($files['page_file']??['error'=>UPLOAD_ERR_NO_FILE]);
        $tmp=(string)($pageFile['tmp_name']??'');
        $fh=@fopen($tmp,'rb');$sig=$fh?fread($fh,5):'';if($fh)fclose($fh);if($sig!=='%PDF-')ucd_fail(qltk_t('Tệp trang không phải PDF hợp lệ.'));
        $pageStored='DRAFT_'.$draftId.'_PAGE_'.$pageId.'_'.preg_replace('/[^A-Za-z0-9._-]+/','_',basename((string)$pageFile['name']));
        $pageUploaded=ucd_upload_input_file($pageFile,'PDF trang',(string)$draft['onedrive_folder_id'],$od,$pageStored);
        $pageSha=hash_file('sha256',$tmp)?:'';
        $db->prepare('UPDATE compose_draft_pages SET page_file_name=?,page_file_size=?,page_file_sha256=?,page_onedrive_item_id=?,page_onedrive_url=? WHERE id=?')
           ->execute([(string)($pageUploaded['name']??$pageStored),(int)($pageUploaded['size']??$pageFile['size']),$pageSha,(string)($pageUploaded['id']??''),(string)($pageUploaded['webUrl']??''),$pageId]);
        if($isWholePdf){
            $sourceQ=$db->prepare('SELECT id FROM compose_draft_sources WHERE draft_id=? AND source_group_key=?');
            $sourceQ->execute([$draftId,$group]);$sourceId=(int)$sourceQ->fetchColumn();
            if($sourceId){
                $db->prepare('UPDATE compose_draft_sources SET source_name=?,page_count=?,file_name=?,file_size=?,file_sha256=?,onedrive_item_id=?,onedrive_url=? WHERE id=?')
                    ->execute([$sourceName?:$pageFile['name'],$pageCount,(string)($pageUploaded['name']??$pageStored),(int)($pageUploaded['size']??$pageFile['size']),$pageSha,(string)($pageUploaded['id']??''),(string)($pageUploaded['webUrl']??''),$sourceId]);
            }else{
                $db->prepare('INSERT INTO compose_draft_sources(draft_id,source_group_key,source_name,page_count,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?,?)')
                    ->execute([$draftId,$group,$sourceName?:$pageFile['name'],$pageCount,(string)($pageUploaded['name']??$pageStored),(int)($pageUploaded['size']??$pageFile['size']),$pageSha,(string)($pageUploaded['id']??''),(string)($pageUploaded['webUrl']??'')]);
            }
        }
        if(!empty($post['chunk_upload_id']))ucd_remove_chunked_file($userId,$draftId,$post);
    }
    if($isWholePdf){
        $savedQ=$db->prepare('SELECT page_file_name,page_file_size,page_file_sha256,page_onedrive_item_id,page_onedrive_url FROM compose_draft_pages WHERE id=?');
        $savedQ->execute([$pageId]);$savedPage=$savedQ->fetch()?:[];
        if(!empty($savedPage['page_onedrive_item_id'])){
            $sourceQ=$db->prepare('SELECT id FROM compose_draft_sources WHERE draft_id=? AND source_group_key=?');
            $sourceQ->execute([$draftId,$group]);$sourceId=(int)$sourceQ->fetchColumn();
            $sourceValues=[$sourceName?:$pageOriginalName,$pageCount,(string)($savedPage['page_file_name']??''),(int)($savedPage['page_file_size']??0),(string)($savedPage['page_file_sha256']??''),(string)$savedPage['page_onedrive_item_id'],(string)($savedPage['page_onedrive_url']??'')];
            if($sourceId){
                $db->prepare('UPDATE compose_draft_sources SET source_name=?,page_count=?,file_name=?,file_size=?,file_sha256=?,onedrive_item_id=?,onedrive_url=? WHERE id=?')->execute(array_merge($sourceValues,[$sourceId]));
            }else{
                $db->prepare('INSERT INTO compose_draft_sources(draft_id,source_group_key,source_name,page_count,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?,?)')->execute(array_merge([$draftId,$group],$sourceValues));
            }
        }
    }
    $q=$db->prepare('SELECT COUNT(*) FROM compose_draft_editables WHERE draft_page_id=?');$q->execute([$pageId]);$editableCount=(int)$q->fetchColumn();
    $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
    return ['draft_page_id'=>$pageId,'editable_count'=>$editableCount,'page_file_saved'=>!empty($page['page_onedrive_item_id'])||!empty($pageUploaded['id']),'saved'=>true];
}


/** Attach a verified direct-to-OneDrive upload to a whole-PDF draft page. */
function ucd_finalize_direct_page(PDO $db,int $userId,bool $isAdmin,int $draftId,int $pageId,array $item): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
    $q=$db->prepare('SELECT * FROM compose_draft_pages WHERE id=? AND draft_id=? LIMIT 1');$q->execute([$pageId,$draftId]);$page=$q->fetch();
    if(!$page)ucd_fail(qltk_t('Không tìm thấy trang PDF trong bản nháp.'));
    if(!empty($page['page_onedrive_item_id'])&&(string)$page['page_onedrive_item_id']!==(string)$item['id'])ucd_fail(qltk_t('Trang nháp đã liên kết với một tệp OneDrive khác.'));
    $name=(string)($item['name']??$page['original_page_name']);$size=(int)($item['size']??0);$id=(string)($item['id']??'');$web=(string)($item['webUrl']??'');
    if($id===''||$size<1||$web==='')ucd_fail(qltk_t('Thông tin tệp OneDrive hoàn tất chưa đầy đủ.'));
    $db->prepare('UPDATE compose_draft_pages SET page_file_name=?,page_file_size=?,page_file_sha256=?,page_onedrive_item_id=?,page_onedrive_url=?,updated_at=NOW() WHERE id=?')
       ->execute([$name,$size,'',(string)$id,$web,$pageId]);
    // A whole-PDF page is itself the original source. For split PDFs, do not
    // mark the first extracted page as the original PDF; save the real source
    // separately through ucd_save_source after the page upload completes.
    if(!empty($page['is_whole_pdf'])){
        $sourceName=(string)$page['source_pdf_name'];$group=(string)$page['source_group_key'];$pageCount=(int)$page['source_page_count'];
        $sourceQ=$db->prepare('SELECT id FROM compose_draft_sources WHERE draft_id=? AND source_group_key=?');$sourceQ->execute([$draftId,$group]);$sourceId=(int)$sourceQ->fetchColumn();
        $vals=[$sourceName,$pageCount,$name,$size,'',$id,$web];
        if($sourceId)$db->prepare('UPDATE compose_draft_sources SET source_name=?,page_count=?,file_name=?,file_size=?,file_sha256=?,onedrive_item_id=?,onedrive_url=? WHERE id=?')->execute(array_merge($vals,[$sourceId]));
        else $db->prepare('INSERT INTO compose_draft_sources(draft_id,source_group_key,source_name,page_count,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?,?)')->execute(array_merge([$draftId,$group],$vals));
    }
    $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
    return ['draft_page_id'=>$pageId,'page_file_saved'=>true,'saved'=>true,'file_name'=>$name,'file_size'=>$size,'onedrive_item_id'=>$id];
}

function ucd_verify_source(PDO $db,int $userId,bool $isAdmin,int $draftId,array $post,array $files): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
    $group=trim((string)($post['source_group_key']??''));$pageCount=(int)($post['page_count']??0);
    if(!preg_match('/^[a-f0-9-]{36}$/i',$group)||$pageCount<1||$pageCount>200)ucd_fail(qltk_t('Thông tin PDF nguồn không hợp lệ.'));
    if(empty($files['source_pdf'])||(int)($files['source_pdf']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)ucd_fail(qltk_t('Chưa nhận được PDF cần đối chiếu.'));
    $file=$files['source_pdf'];$tmp=(string)$file['tmp_name'];$fh=@fopen($tmp,'rb');$sig=$fh?fread($fh,5):'';if($fh)fclose($fh);
    if($sig!=='%PDF-')ucd_fail(qltk_t('Tệp được chọn không phải PDF hợp lệ.'));
    $sha=hash_file('sha256',$tmp)?:'';
    $q=$db->prepare('SELECT file_sha256,page_count FROM compose_draft_sources WHERE draft_id=? AND source_group_key=? LIMIT 1');$q->execute([$draftId,$group]);$source=$q->fetch();
    if(!$source)ucd_fail(qltk_t('Không tìm thấy PDF nguồn đã lưu cho nhóm này.'));
    if(!hash_equals((string)$source['file_sha256'],$sha))ucd_fail(qltk_t('PDF được chọn không trùng khớp file nguồn đã lưu. Không bổ sung trang để tránh ghép nhầm hồ sơ.'));
    if((int)$source['page_count']!==$pageCount)ucd_fail(qltk_t('Số trang PDF không khớp dữ liệu bản nháp.'));
    return ['verified'=>true,'sha256'=>$sha,'page_count'=>$pageCount];
}

function ucd_save_source(PDO $db,int $userId,bool $isAdmin,int $draftId,array $post,array $files,array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
    $group=trim((string)($post['source_group_key']??''));$sourceName=basename((string)($post['source_name']??''));$pageCount=(int)($post['page_count']??0);
    if(!preg_match('/^[a-f0-9-]{36}$/i',$group)||$pageCount<1||$pageCount>200)ucd_fail(qltk_t('Thông tin PDF nguồn không hợp lệ.'));
    $q=$db->prepare('SELECT id,onedrive_item_id FROM compose_draft_sources WHERE draft_id=? AND source_group_key=?');$q->execute([$draftId,$group]);$existing=$q->fetch();
    if($existing&&!empty($existing['onedrive_item_id']))return ['saved'=>true,'already_saved'=>true];
    $file=!empty($post['chunk_upload_id'])?ucd_chunked_file($userId,$draftId,$post):($files['source_pdf']??['error'=>UPLOAD_ERR_NO_FILE]);
    if((int)($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)ucd_fail(qltk_t('Chưa nhận được PDF nguồn.'));$tmp=(string)$file['tmp_name'];$fh=@fopen($tmp,'rb');$sig=$fh?fread($fh,5):'';if($fh)fclose($fh);if($sig!=='%PDF-')ucd_fail(qltk_t('Tệp nguồn không phải PDF hợp lệ.'));
    $original=basename((string)$file['name']);$stored='DRAFT_'.$draftId.'_SOURCE_'.$group.'_'.preg_replace('/[^A-Za-z0-9._-]+/','_',$original);
    $uploaded=ucd_upload_input_file($file,'PDF nguồn',(string)$draft['onedrive_folder_id'],$od,$stored);
    if($existing){
        $ins=$db->prepare('UPDATE compose_draft_sources SET source_name=?,page_count=?,file_name=?,file_size=?,file_sha256=?,onedrive_item_id=?,onedrive_url=? WHERE id=?');
        $ins->execute([$sourceName?:$original,$pageCount,(string)($uploaded['name']??$stored),(int)($uploaded['size']??$file['size']),hash_file('sha256',$tmp)?:'',(string)($uploaded['id']??''),(string)($uploaded['webUrl']??''),(int)$existing['id']]);
    }else{
        $ins=$db->prepare('INSERT INTO compose_draft_sources(draft_id,source_group_key,source_name,page_count,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?,?)');
        $ins->execute([$draftId,$group,$sourceName?:$original,$pageCount,(string)($uploaded['name']??$stored),(int)($uploaded['size']??$file['size']),hash_file('sha256',$tmp)?:'',(string)($uploaded['id']??''),(string)($uploaded['webUrl']??'')]);
    }
    if(!empty($post['chunk_upload_id']))ucd_remove_chunked_file($userId,$draftId,$post);
    $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
    return ['saved'=>true];
}

/** Find a completed draft file by its deterministic name after an interrupted request. */
function ucd_find_draft_editable_item(string $folderId,string $storedName,int $expectedSize,array $od): array {
    if($folderId===''||$storedName==='')ucd_fail(qltk_t('Thiếu thông tin thư mục hoặc tên file editable.'));
    $token=qltk_od_token($od);
    $safeName=str_replace(' ', '_', qltk_od_folder_name(basename($storedName)));
    $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($folderId).':/'.rawurlencode($safeName). '?$select=id,name,size,webUrl,parentReference,file';
    $result=qltk_od_http($url,['Authorization: Bearer '.$token['access_token']],null,'GET',true);
    if((int)$result['status']===404)return [];
    $item=$result['json'];
    if((string)($item['parentReference']['id']??'')!==$folderId)ucd_fail(qltk_t('File cùng tên được tìm thấy nhưng không thuộc đúng thư mục bản nháp.'));
    if((int)($item['size']??0)!==$expectedSize)ucd_fail(qltk_t('File cùng tên đã tồn tại trên OneDrive nhưng dung lượng không khớp file đang chọn. QLTK dừng để tránh ghi nhận nhầm.'));
    if(empty($item['id']))ucd_fail(qltk_t('File đã có trên OneDrive nhưng thiếu mã item để đồng bộ vào QLTK.'));
    return ['id'=>(string)$item['id'],'name'=>(string)($item['name']??$safeName),'size'=>(int)$item['size'],'webUrl'=>(string)($item['webUrl']??''),'reused_existing'=>true];
}

function ucd_save_editable(PDO $db,int $userId,bool $isAdmin,int $draftId,int $pageId,array $files,array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
    $page=ucd_get_owned_draft_page($db,$draftId,$pageId);
    if((string)$page['status']==='submitted')ucd_fail(qltk_t('Trang này đã gửi duyệt, không thể bổ sung file nguồn.'));
    if(empty($files['editable_file'])||(int)($files['editable_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)ucd_fail(qltk_t('Không nhận được file nguồn editable.'));
    $file=$files['editable_file'];$tmp=(string)$file['tmp_name'];$size=(int)$file['size'];$original=basename((string)$file['name']);$ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
    $allowed=['dwg','dxf','rvt','rfa','ifc','pln','pla','skp','3dm','3ds','step','stp','iges','igs','xlsx','xls','docx','doc','pptx','ppt','zip','7z','rar','csv','txt','xml'];
    if(!in_array($ext,$allowed,true))ucd_fail('Định dạng editable không hỗ trợ: '.$original);
    if($size<1||$size>500*1024*1024||!is_uploaded_file($tmp))ucd_fail('File editable rỗng, quá lớn hoặc không hợp lệ: '.$original);
    $sha=hash_file('sha256',$tmp)?:'';if($sha==='')ucd_fail(qltk_t('Không thể kiểm tra nội dung file editable.'));
    $check=$db->prepare('SELECT id,onedrive_item_id FROM compose_draft_editables WHERE draft_page_id=? AND file_sha256=? LIMIT 1');$check->execute([$pageId,$sha]);$known=$check->fetch();
    if($known)return ['saved'=>true,'duplicate'=>true,'already_recorded'=>true,'editable_id'=>(int)$known['id'],'file_name'=>(string)($known['original_filename']??$original),'file_size'=>(int)($known['file_size']??$size)];
    $lockName='qltk_edit_'.substr(hash('sha256',$draftId.'|'.$pageId.'|'.$sha),0,48);
    $lockQ=$db->prepare('SELECT GET_LOCK(?,10)');$lockQ->execute([$lockName]);
    if((int)$lockQ->fetchColumn()!==1)ucd_fail(qltk_t('File nguồn này đang được đồng bộ. Hãy đợi một chút rồi kiểm tra lại bản nháp.'));
    try{
        // Recheck after acquiring the per-file lock to make concurrent retries safe.
        $check->execute([$pageId,$sha]);$known=$check->fetch();
        if($known)return ['saved'=>true,'duplicate'=>true,'already_recorded'=>true];
        $countQ=$db->prepare('SELECT COUNT(*) FROM compose_draft_editables WHERE draft_page_id=?');$countQ->execute([$pageId]);if((int)$countQ->fetchColumn()>=10)ucd_fail(qltk_t('Mỗi bản vẽ tối đa 10 file editable.'));
        $safe=preg_replace('/[^A-Za-z0-9._-]+/','_',$original);$stored='DRAFT_'.$draftId.'_PAGE_'.$pageId.'_SRC_'.substr($sha,0,12).'_'.$safe;
        // If OneDrive completed the previous request but PHP/DB timed out, reuse that item.
        $uploaded=ucd_find_draft_editable_item((string)$draft['onedrive_folder_id'],$stored,$size,$od);
        if(!$uploaded)$uploaded=qltk_od_upload_to_folder($tmp,$stored,(string)$draft['onedrive_folder_id'],$od,'replace');
        if((int)($uploaded['size']??0)!==$size)ucd_fail(qltk_t('OneDrive xác nhận dung lượng file không khớp; chưa ghi nhận file nguồn.'));
        $mime=function_exists('mime_content_type')?(mime_content_type($tmp)?:'application/octet-stream'):'application/octet-stream';
        $ins=$db->prepare('INSERT INTO compose_draft_editables(draft_page_id,original_filename,file_extension,file_size,mime_type,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?)');
        $ins->execute([$pageId,$original,$ext,$size,$mime,$sha,(string)($uploaded['id']??''),(string)($uploaded['webUrl']??'')]);
        $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
        return ['saved'=>true,'duplicate'=>false,'reused_existing'=>!empty($uploaded['reused_existing']),'editable_id'=>(int)$db->lastInsertId(),'file_name'=>$original,'file_size'=>$size];
    }finally{
        $release=$db->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);
    }
}


/** Copy a selected OneDrive source file into this draft and attach it to one PDF page. */
function ucd_save_cloud_editable(PDO $db,int $userId,bool $isAdmin,int $draftId,int $pageId,array $selection,array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
    $page=ucd_get_owned_draft_page($db,$draftId,$pageId);
    if((string)$page['status']==='submitted')ucd_fail(qltk_t('Trang này đã gửi duyệt, không thể bổ sung file nguồn.'));
    $original=basename((string)($selection['name']??''));$itemId=(string)($selection['item_id']??'');$size=(int)($selection['size']??0);
    $ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
    $allowed=['dwg','dxf','rvt','rfa','ifc','pln','pla','skp','3dm','3ds','step','stp','iges','igs','xlsx','xls','docx','doc','pptx','ppt','zip','7z','rar','csv','txt','xml'];
    if($itemId===''||$original===''||!in_array($ext,$allowed,true))ucd_fail(qltk_t('Tệp OneDrive không thuộc định dạng nguồn được hỗ trợ.'));
    if($size<1||$size>500*1024*1024)ucd_fail(qltk_t('File nguồn rỗng hoặc vượt giới hạn 500 MB.'));
    $fingerprint=hash('sha256','onedrive|'.$itemId.'|'.$size.'|'.(string)($selection['modified']??''));
    $check=$db->prepare('SELECT id,original_filename,file_size,onedrive_url FROM compose_draft_editables WHERE draft_page_id=? AND file_sha256=? LIMIT 1');$check->execute([$pageId,$fingerprint]);$known=$check->fetch();
    if($known)return ['saved'=>true,'duplicate'=>true,'already_recorded'=>true,'editable_id'=>(int)$known['id'],'file_name'=>(string)$known['original_filename'],'file_size'=>(int)$known['file_size'],'onedrive_url'=>(string)$known['onedrive_url']];
    $countQ=$db->prepare('SELECT COUNT(*) FROM compose_draft_editables WHERE draft_page_id=?');$countQ->execute([$pageId]);
    if((int)$countQ->fetchColumn()>=10)ucd_fail(qltk_t('Mỗi bản vẽ tối đa 10 file nguồn.'));
    $safe=preg_replace('/[^A-Za-z0-9._-]+/','_',$original);
    $stored='DRAFT_'.$draftId.'_PAGE_'.$pageId.'_SRC_'.substr($fingerprint,0,12).'_'.$safe;
    $copied=ucd_od_copy_item($itemId,(string)$draft['onedrive_folder_id'],$stored,$od);
    if((int)($copied['size']??0)!==$size)ucd_fail(qltk_t('Dung lượng file sao chép từ OneDrive không khớp tệp đã chọn.'));
    $mime=(string)($selection['mime_type']??'application/octet-stream');
    $ins=$db->prepare('INSERT INTO compose_draft_editables(draft_page_id,original_filename,file_extension,file_size,mime_type,file_sha256,onedrive_item_id,onedrive_url) VALUES(?,?,?,?,?,?,?,?)');
    $ins->execute([$pageId,$original,$ext,$size,$mime,$fingerprint,(string)$copied['id'],(string)($copied['webUrl']??'')]);
    $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
    return ['saved'=>true,'duplicate'=>false,'editable_id'=>(int)$db->lastInsertId(),'file_name'=>$original,'file_size'=>$size,'onedrive_item_id'=>(string)$copied['id'],'onedrive_url'=>(string)($copied['webUrl']??'')];
}

/** Remove one editable attachment from an owned, still-editable draft. Only the draft's copied OneDrive item is deleted; the original source is untouched. */
function ucd_remove_editable(PDO $db,int $userId,bool $isAdmin,int $draftId,int $pageId,int $editableId,array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp không còn ở trạng thái chỉnh sửa.'));
    $page=ucd_get_owned_draft_page($db,$draftId,$pageId);
    if((string)$page['status']==='submitted')ucd_fail(qltk_t('Trang này đã gửi duyệt, không thể bỏ file nguồn.'));
    $q=$db->prepare('SELECT id,original_filename,onedrive_item_id FROM compose_draft_editables WHERE id=? AND draft_page_id=? LIMIT 1');
    $q->execute([$editableId,$pageId]);$editable=$q->fetch();
    if(!$editable)ucd_fail(qltk_t('Không tìm thấy file nguồn trong bản nháp.'));
    $itemId=(string)($editable['onedrive_item_id']??'');
    if($itemId!==''){
        $token=qltk_od_token($od);$auth='Authorization: Bearer '.$token['access_token'];
        $metaResult=qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId). '?$select=id,parentReference',[$auth],null,'GET',true);
        if((int)$metaResult['status']!==404){
            $meta=$metaResult['json'];
            if((string)($meta['parentReference']['id']??'')!==(string)$draft['onedrive_folder_id'])ucd_fail(qltk_t('File không nằm trong thư mục bản nháp; QLTK không thực hiện xóa.'));
            qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId),[$auth],null,'DELETE',true);
        }
    }
    $db->prepare('DELETE FROM compose_draft_editables WHERE id=? AND draft_page_id=?')->execute([$editableId,$pageId]);
    $db->prepare('UPDATE compose_drafts SET updated_at=NOW() WHERE id=?')->execute([$draftId]);
    return ['removed'=>true,'editable_id'=>$editableId,'file_name'=>(string)$editable['original_filename']];
}

/** Delete untouched drafts after three days. Partially submitted drafts are never eligible. */
function ucd_cleanup_expired_drafts(PDO $db,array $od,int $limit=10): array {
    $limit=max(1,min(50,$limit));
    $q=$db->query("SELECT d.id,d.user_id FROM compose_drafts d
        WHERE d.status='draft' AND d.updated_at < DATE_SUB(NOW(),INTERVAL 3 DAY)
        AND NOT EXISTS (SELECT 1 FROM compose_draft_pages p WHERE p.draft_id=d.id AND p.status='submitted')
        ORDER BY d.updated_at ASC LIMIT ".$limit);
    $expired=$q->fetchAll();$deleted=0;$errors=[];
    foreach($expired as $row){
        try{ucd_delete_draft($db,(int)$row['user_id'],(int)$row['id'],$od);$deleted++;}
        catch(Throwable $e){$errors[]='Nháp #'.(int)$row['id'].': '.$e->getMessage();error_log('QLTK expired compose draft cleanup: '.$e->getMessage());}
    }
    return ['checked'=>count($expired),'deleted'=>$deleted,'errors'=>$errors];
}

function ucd_get_owned_draft_page(PDO $db,int $draftId,int $pageId): array {
    $q=$db->prepare('SELECT p.* FROM compose_draft_pages p JOIN compose_drafts d ON d.id=p.draft_id WHERE p.id=? AND p.draft_id=?');
    $q->execute([$pageId,$draftId]);$page=$q->fetch();if(!$page)ucd_fail(qltk_t('Không tìm thấy trang trong bản nháp.'));return $page;
}

function ucd_list_drafts(PDO $db,int $userId,int $projectId=0): array {
    $sql="SELECT d.id,d.project_id,d.scope_type,d.contract_package_id,d.contractor_id,d.status,d.updated_at,p.code AS project_code,p.name AS project_name,di.code AS discipline_code,di.name AS discipline_name,COALESCE(ps.stage_code,'SHOP') AS stage_code,COALESCE(ps.stage_name,'Shop Drawing') AS stage_name,COALESCE(pc.consultant_code,ct.contractor_code) AS consultant_code,COALESCE(pc.consultant_name,ct.contractor_name) AS consultant_name,cp.package_code,cp.package_name,(SELECT COUNT(*) FROM compose_draft_pages x WHERE x.draft_id=d.id) AS page_count,(SELECT COUNT(*) FROM compose_draft_pages x WHERE x.draft_id=d.id AND x.status='submitted') AS submitted_count FROM compose_drafts d JOIN projects p ON p.id=d.project_id JOIN disciplines di ON di.id=d.discipline_id LEFT JOIN project_stages ps ON ps.id=d.stage_id LEFT JOIN project_consultants pc ON pc.id=d.consultant_id LEFT JOIN project_contractors ct ON ct.id=d.contractor_id LEFT JOIN project_contract_packages cp ON cp.id=d.contract_package_id WHERE d.user_id=? AND d.status='draft'";
    $args=[$userId];if($projectId>0){$sql.=' AND d.project_id=?';$args[]=$projectId;}$sql.=' ORDER BY d.updated_at DESC';
    $q=$db->prepare($sql);$q->execute($args);return $q->fetchAll();
}

function ucd_od_thumbnail_url(string $itemId,array $od): string {
    if($itemId==='')return '';
    try{
        $token=qltk_od_token($od);
        $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'/thumbnails';
        $r=qltk_od_http($url,['Authorization: Bearer '.$token['access_token']]);
        $thumb=$r['json']['value'][0]??[];
        return (string)($thumb['small']['url']??$thumb['medium']['url']??$thumb['large']['url']??'');
    }catch(Throwable $e){error_log('QLTK draft thumbnail: '.$e->getMessage());return '';}
}

function ucd_load_draft(PDO $db,int $userId,bool $isAdmin,int $draftId,array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);
    ucd_validate_scope($db,$userId,$isAdmin,$draft);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp này không còn ở trạng thái chỉnh sửa.'));
    if(!empty($draft['update_document_id'])){
        $titleQ=$db->prepare('SELECT title FROM documents WHERE id=? AND project_id=? LIMIT 1');
        $titleQ->execute([(int)$draft['update_document_id'],(int)$draft['project_id']]);
        $draft['update_document_title']=(string)($titleQ->fetchColumn()?:'');
    }
    $q=$db->prepare("SELECT p.*,s.source_name,s.page_count AS source_file_page_count,s.file_sha256 AS source_file_sha256,s.file_name AS source_stored_name,s.onedrive_item_id AS source_item_id,s.onedrive_url AS source_url,ud.title AS update_document_title,(SELECT uf.revision FROM document_files uf WHERE uf.document_id=ud.id AND uf.is_current=1 AND uf.review_status IN ('approved','legacy_approved') ORDER BY uf.sequence_no DESC LIMIT 1) AS update_document_revision FROM compose_draft_pages p LEFT JOIN compose_draft_sources s ON s.draft_id=p.draft_id AND s.source_group_key=p.source_group_key LEFT JOIN documents ud ON ud.id=p.update_document_id WHERE p.draft_id=? ORDER BY p.source_group_key,p.source_page_no");
    $q->execute([$draftId]);$pages=$q->fetchAll();
    foreach($pages as &$page){
        $e=$db->prepare('SELECT id,original_filename,file_extension,file_size,onedrive_url FROM compose_draft_editables WHERE draft_page_id=? ORDER BY id');$e->execute([(int)$page['id']]);$page['editables']=$e->fetchAll();$page['thumbnail_url']=ucd_od_thumbnail_url((string)($page['page_onedrive_item_id']??''),$od);
    }unset($page);
    return ['draft'=>$draft,'pages'=>$pages];
}


function ucd_od_move_rename(string $itemId,string $folderId,string $name,array $od): array {
    if($itemId===''||$folderId==='')ucd_fail(qltk_t('Thiếu mã tệp hoặc thư mục OneDrive khi chuyển bản nháp.'));
    $token=qltk_od_token($od);$auth='Authorization: Bearer '.$token['access_token'];
    // Idempotency: a prior request may have moved the same item to its target
    // folder even though PHP timed out before committing the database transaction.
    // Recognize that exact item instead of attempting the same move again.
    $targetUrl='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($folderId).':/'.rawurlencode($name);
    $target=qltk_od_http($targetUrl,[$auth],null,'GET',true);
    if((int)$target['status']===200){
        $existing=$target['json'];
        if((string)($existing['id']??'')===$itemId&&(string)($existing['parentReference']['id']??'')===$folderId)return $existing;
        ucd_fail('OneDrive đã có một tệp khác cùng tên "'.$name.'" trong thư mục đích. QLTK dừng để tránh ghi đè hồ sơ; hãy kiểm tra thư mục nhận trước khi gửi lại.');
    }
    $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId);
    $payload=json_encode(['name'=>$name,'parentReference'=>['id'=>$folderId]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    try{
        $r=qltk_od_http($url,[$auth,'Content-Type: application/json'],$payload,'PATCH');
        return $r['json'];
    }catch(Throwable $e){
        // Close the race where Graph completed the move just before returning
        // a timeout/conflict response to the caller.
        $retry=qltk_od_http($targetUrl,[$auth],null,'GET',true);
        if((int)$retry['status']===200&&(string)($retry['json']['id']??'')===$itemId)return $retry['json'];
        throw $e;
    }
}

function ucd_delete_draft(PDO $db,int $userId,int $draftId,array $od): array {
    $draft=ucd_get_owned_draft($db,$draftId,$userId);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Chỉ có thể xóa bản nháp còn ở trạng thái chỉnh sửa.'));
    $token=qltk_od_token($od);$headers=['Authorization: Bearer '.$token['access_token']];
    $deleted=0;$skipped=0;
    $q=$db->prepare("SELECT id,page_onedrive_item_id FROM compose_draft_pages WHERE draft_id=? AND status<>'submitted'");$q->execute([$draftId]);$pages=$q->fetchAll();
    foreach($pages as $page){
        if(!empty($page['page_onedrive_item_id'])){
            qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode((string)$page['page_onedrive_item_id']),$headers,null,'DELETE',true);$deleted++;
        }
        $e=$db->prepare('SELECT onedrive_item_id FROM compose_draft_editables WHERE draft_page_id=?');$e->execute([(int)$page['id']]);
        foreach($e->fetchAll(PDO::FETCH_COLUMN) as $itemId){if($itemId!==''){qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode((string)$itemId),$headers,null,'DELETE',true);$deleted++;}}
    }
    $sources=$db->prepare("SELECT s.onedrive_item_id FROM compose_draft_sources s WHERE s.draft_id=? AND NOT EXISTS (SELECT 1 FROM document_submission_sources x WHERE x.submission_group_key=s.source_group_key)");
    $sources->execute([$draftId]);
    foreach($sources->fetchAll(PDO::FETCH_COLUMN) as $itemId){if($itemId!==''){qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode((string)$itemId),$headers,null,'DELETE',true);$deleted++;}}
    // Remove the dedicated folder only after its draft-owned contents have been deleted.
    if(!empty($draft['onedrive_folder_id'])){
        qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode((string)$draft['onedrive_folder_id']),$headers,null,'DELETE',true);
    }
    $db->prepare('DELETE FROM compose_cloud_source_records WHERE draft_id=?')->execute([$draftId]);
    $db->prepare('DELETE FROM compose_drafts WHERE id=? AND user_id=?')->execute([$draftId,$userId]);
    return ['deleted'=>true,'deleted_files'=>$deleted,'skipped_submitted_pages'=>$skipped];
}

/** Copy a OneDrive item and wait for Microsoft Graph's asynchronous copy operation. */
function ucd_od_copy_item(string $itemId,string $folderId,string $name,array $od): array {
    if($itemId===''||$folderId==='')ucd_fail(qltk_t('Thiếu mã tệp nguồn hoặc thư mục đích khi sao chép OneDrive.'));
    $token=qltk_od_token($od);
    $auth='Authorization: Bearer '.$token['access_token'];
    $folderUrl='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($folderId).'?$select=id,parentReference';
    $folder=qltk_od_http($folderUrl,[$auth],null,'GET')['json'];
    $driveId=(string)($folder['parentReference']['driveId']??'');
    if($driveId==='')ucd_fail(qltk_t('Không xác định được OneDrive driveId của thư mục nhận bản sao.'));

    // Idempotency: a previous Graph copy may have completed even if the
    // browser request timed out before the operation resourceId was recorded.
    // Reuse that exact destination file on retry instead of creating a name conflict.
    $sourceUrl='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'?$select=id,name,size';
    $sourceMeta=qltk_od_http($sourceUrl,[$auth],null,'GET')['json'];
    $sourceSize=(int)($sourceMeta['size']??0);
    if($sourceSize<1)ucd_fail(qltk_t('Không xác định được dung lượng PDF nguồn trước khi sao chép.'));
    $existingUrl='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($folderId).':/'.rawurlencode($name). '?$select=id,name,size,webUrl,parentReference';
    $existingResult=qltk_od_http($existingUrl,[$auth],null,'GET',true);
    if($existingResult['status']===200){
        $existing=$existingResult['json'];
        if((string)($existing['parentReference']['id']??'')!==$folderId)ucd_fail(qltk_t('Tìm thấy tệp trùng tên nhưng không thuộc đúng thư mục chờ duyệt.'));
        if((int)($existing['size']??0)!==$sourceSize)ucd_fail(qltk_t('Đã có PDF trùng tên trong PENDING_REVIEW nhưng dung lượng khác PDF nguồn. Mình dừng để tránh dùng nhầm bản vẽ.'));
        if(empty($existing['id'])||empty($existing['webUrl']))ucd_fail(qltk_t('PDF đã có trong PENDING_REVIEW nhưng thông tin OneDrive chưa đầy đủ.'));
        return ['id'=>(string)$existing['id'],'name'=>(string)($existing['name']??$name),'size'=>(int)$existing['size'],'webUrl'=>(string)$existing['webUrl'],'reused_existing'=>true];
    }

    $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'/copy';
    $payload=json_encode(['parentReference'=>['driveId'=>$driveId,'id'=>$folderId],'name'=>$name],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $headers=['Location'=>''];
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_POST=>true,
        CURLOPT_POSTFIELDS=>$payload,
        CURLOPT_HTTPHEADER=>[$auth,'Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT=>20,
        CURLOPT_TIMEOUT=>90,
        CURLOPT_HEADERFUNCTION=>static function($curl,string $line)use(&$headers): int {
            $length=strlen($line);$parts=explode(':',$line,2);
            if(count($parts)===2&&strtolower(trim($parts[0]))==='location')$headers['Location']=trim($parts[1]);
            return $length;
        },
    ]);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$error=curl_error($ch);curl_close($ch);
    if($response===false)ucd_fail('Không thể yêu cầu Microsoft sao chép PDF nguồn: '.$error);
    if($status!==202||$headers['Location']===''){
        $decoded=json_decode((string)$response,true);$message=(string)($decoded['error']['message']??('HTTP '.$status));
        ucd_fail('Microsoft không chấp nhận sao chép PDF nguồn: '.$message);
    }
    $monitor=$headers['Location'];
    if(strpos($monitor,'https://')!==0)ucd_fail(qltk_t('Microsoft trả về địa chỉ theo dõi sao chép không hợp lệ.'));

    // Personal OneDrive may return a legacy SharePoint operation-monitor URL.
    // Polling that URL can produce HTTP 303 to the personal site root instead
    // of an operation-status document. The destination item path is stable and
    // can be checked directly through Microsoft Graph, without following that
    // cross-host redirect or risking forwarding the bearer token.
    $copy=[];
    for($attempt=0;$attempt<45;$attempt++){
        if($attempt>0)usleep(700000);
        $check=qltk_od_http($existingUrl,[$auth],null,'GET',true);
        if((int)$check['status']===200){
            $copy=$check['json'];
            break;
        }
    }
    if(empty($copy)){
        ucd_fail(qltk_t('Quá thời gian chờ OneDrive tạo bản sao file nguồn. Bản nháp vẫn được giữ nguyên; hãy thử lại sau.'));
    }
    if((string)($copy['parentReference']['id']??'')!==$folderId)ucd_fail(qltk_t('Bản sao file nguồn chưa nằm trong đúng thư mục bản nháp.'));
    if(empty($copy['id'])||(int)($copy['size']??0)!==$sourceSize||empty($copy['webUrl']))ucd_fail(qltk_t('OneDrive đã tạo bản sao nhưng thông tin tệp chưa đầy đủ hoặc dung lượng không khớp.'));
    return ['id'=>(string)$copy['id'],'name'=>(string)($copy['name']??$name),'size'=>(int)$copy['size'],'webUrl'=>(string)$copy['webUrl']];
}

function ucd_submit_draft_page(PDO $db,int $userId,bool $isAdmin,int $draftId,int $pageId,array $od): array {
    @set_time_limit(840);@ignore_user_abort(true);
    $draft=ucd_get_owned_draft($db,$draftId,$userId);
    if((string)$draft['status']!=='draft')ucd_fail(qltk_t('Bản nháp này đã được phát hành hoặc không còn hiệu lực.'));
    $page=ucd_get_owned_draft_page($db,$draftId,$pageId);
    if((string)$page['status']==='submitted' && !empty($page['document_file_id'])){
        $doneQ=$db->prepare('SELECT revision,file_name FROM document_files WHERE id=?');$doneQ->execute([(int)$page['document_file_id']]);$done=$doneQ->fetch()?:[];
        $countQ=$db->prepare('SELECT COUNT(*) FROM document_file_editables WHERE document_file_id=?');$countQ->execute([(int)$page['document_file_id']]);
        return ['ok'=>true,'document_file_id'=>(int)$page['document_file_id'],'revision'=>(string)($done['revision']??''),'file_name'=>(string)($done['file_name']??''),'editable_count'=>(int)$countQ->fetchColumn(),'already_submitted'=>true];
    }
    if(empty($page['page_onedrive_item_id']))ucd_fail(qltk_t('Trang này chưa có PDF lưu trên OneDrive. Hãy lưu nháp trước.'));
    if(trim((string)$page['short_title'])==='')ucd_fail(qltk_t('Hãy nhập tên bản vẽ trước khi gửi duyệt.'));
    $scope=ucd_validate_scope($db,$userId,$isAdmin,$draft);
    $group=(string)$page['source_group_key'];
    $q=$db->prepare('SELECT * FROM compose_draft_sources WHERE draft_id=? AND source_group_key=?');
    $q->execute([$draftId,$group]);$source=$q->fetch();
    if(!$source||empty($source['onedrive_item_id']))ucd_fail(qltk_t('Không tìm thấy PDF nguồn của nhóm trang này trong bản nháp.'));
    $title=trim((string)$page['short_title']);$description=(string)($page['description']??'');$changeNote=(string)($page['change_note']??'');
    $identity=($draft['scope_type']??'design')==='construction'
        ?hash('sha256',implode('|',['construction',(int)$draft['project_id'],(int)($draft['area_id']??0),(int)($draft['building_id']??0),(int)$draft['discipline_id'],(int)$draft['contract_package_id'],(int)$draft['contractor_id'],uc_normalize_title($title)]))
        :hash('sha256',implode('|',[(int)$draft['project_id'],(int)($draft['area_id']??0),(int)($draft['building_id']??0),(int)$draft['stage_id'],(int)$draft['discipline_id'],(int)$draft['consultant_id'],uc_normalize_title($title)]));
    $updateDocumentId=(int)($page['update_document_id']??$draft['update_document_id']??0);
    if($updateDocumentId>0){
        $lockedQ=$db->prepare("SELECT d.id,d.document_identity_key FROM documents d JOIN document_files f ON f.document_id=d.id AND f.is_current=1 AND f.review_status IN ('approved','legacy_approved') WHERE d.id=? AND d.project_id=? LIMIT 1");
        $lockedQ->execute([$updateDocumentId,(int)$draft['project_id']]);$locked=$lockedQ->fetch(PDO::FETCH_ASSOC);
        if(!$locked||(string)$locked['document_identity_key']!==$identity)ucd_fail(qltk_t('Không thể thay đổi định danh bản vẽ khi tạo phiên bản cập nhật. Hãy chọn đúng hồ sơ CURRENT tương ứng với PDF này.'));
    }
    $requestKey=hash('sha256','compose_draft_page|'.$userId.'|'.$draftId.'|'.$pageId);
    $requestLockName='qltk_req_'.substr($requestKey,0,48);
    $requestLockQ=$db->prepare('SELECT GET_LOCK(?,10)');$requestLockQ->execute([$requestLockName]);
    if((int)$requestLockQ->fetchColumn()!==1)ucd_fail(qltk_t('Trang bản vẽ này đang được gửi. Hãy đợi kết quả trước khi thử lại.'));
    $lockName='qltk_doc_'.substr($identity,0,48);
    try{$lockQ=$db->prepare('SELECT GET_LOCK(?,10)');$lockQ->execute([$lockName]);}
    catch(Throwable $lockError){$releaseRequest=$db->prepare('SELECT RELEASE_LOCK(?)');$releaseRequest->execute([$requestLockName]);throw $lockError;}
    if((int)$lockQ->fetchColumn()!==1){$releaseRequest=$db->prepare('SELECT RELEASE_LOCK(?)');$releaseRequest->execute([$requestLockName]);ucd_fail(qltk_t('Đang có người khác nộp cùng bản vẽ. Vui lòng thử lại sau ít phút.'));}
    $moved=[];$createdCopies=[];
    try{
        $existingRequestQ=$db->prepare('SELECT id,revision,file_name FROM document_files WHERE submission_request_key=? LIMIT 1');
        $existingRequestQ->execute([$requestKey]);$existingRequest=$existingRequestQ->fetch();
        if($existingRequest){
            $countQ=$db->prepare('SELECT COUNT(*) FROM document_file_editables WHERE document_file_id=?');$countQ->execute([(int)$existingRequest['id']]);
            return ['ok'=>true,'document_file_id'=>(int)$existingRequest['id'],'revision'=>(string)$existingRequest['revision'],'file_name'=>(string)$existingRequest['file_name'],'editable_count'=>(int)$countQ->fetchColumn(),'already_submitted'=>true];
        }
        $db->beginTransaction();
        $pageLockQ=$db->prepare('SELECT status,document_file_id FROM compose_draft_pages WHERE id=? AND draft_id=? FOR UPDATE');
        $pageLockQ->execute([$pageId,$draftId]);$lockedPage=$pageLockQ->fetch();
        if(!$lockedPage)ucd_fail(qltk_t('Trang bản nháp không còn tồn tại.'));
        if((string)$lockedPage['status']==='submitted')ucd_fail(qltk_t('Trang này đã được gửi nhưng chưa tìm thấy bản ghi tiếp nhận tương ứng. Hãy liên hệ quản trị viên để kiểm tra, không gửi lại.'));
        if((string)$lockedPage['status']!=='draft')ucd_fail(qltk_t('Trang bản nháp không còn ở trạng thái có thể gửi.'));
        if($updateDocumentId>0){
            $q=$db->prepare('SELECT * FROM documents WHERE id=? AND project_id=? FOR UPDATE');
            $q->execute([$updateDocumentId,(int)$draft['project_id']]);$doc=$q->fetch();
            if(!$doc)ucd_fail(qltk_t('Không tìm thấy hồ sơ CURRENT đích trong lúc gửi cập nhật.'));
        }else{
            $q=$db->prepare('SELECT * FROM documents WHERE project_id=? AND document_identity_key=? FOR UPDATE');
            $q->execute([(int)$draft['project_id'],$identity]);$doc=$q->fetch();
        }
        $isConstruction=(string)($draft['scope_type']??'design')==='construction';
        $baseParts=[uc_segment((string)$scope['project']['code']),uc_segment((string)($scope['area']['code']??'')),uc_segment((string)($scope['building']['code']??'')),uc_segment((string)$scope['discipline']['code']),uc_segment((string)($isConstruction?'SHOP':$scope['stage']['stage_code'])),uc_segment((string)$scope['consultant']['consultant_code']),uc_segment($title)];
        $baseParts=array_values(array_filter($baseParts,static function($v){return $v!=='';}));$baseName=implode('_',$baseParts);$docCode=substr($baseName,0,100);
        if(!$doc){
            $ins=$db->prepare("INSERT INTO documents(project_id,doc_code,title,stage,discipline,consultant,current_revision,current_status,project_area_id,project_building_id,project_stage_id,discipline_id,project_consultant_id,document_identity_key,submission_group_key,submission_source_name,submission_page_no,submission_page_count,short_title,description,last_sequence_no,project_contract_package_id,project_contractor_id) VALUES(?,?,?,?,?,?, '', 'Chưa nộp',?,?,?,?,?,?,?,?,?,?,?,?,0,?,?)");
            $ins->execute([(int)$draft['project_id'],$docCode,$title,(string)$scope['stage']['stage_name'],(string)$scope['discipline']['name'],(string)$scope['consultant']['consultant_name'],$draft['area_id']?:null,$draft['building_id']?:null,$isConstruction?null:(int)$draft['stage_id'],(int)$draft['discipline_id'],$isConstruction?null:(int)$draft['consultant_id'],$identity,$group,(string)$page['original_page_name'],(int)$page['source_page_no'],(int)$page['source_page_count'],$title,$description,$isConstruction?(int)$draft['contract_package_id']:null,$isConstruction?(int)$draft['contractor_id']:null]);
            $documentId=(int)$db->lastInsertId();$lastSequence=0;
        }else{$documentId=(int)$doc['id'];$maxSeqQ=$db->prepare('SELECT COALESCE(MAX(sequence_no),0) FROM document_files WHERE document_id=?');$maxSeqQ->execute([$documentId]);$lastSequence=(int)$maxSeqQ->fetchColumn();}
        $sequence=$lastSequence+1;$revision='v'.$sequence;$fileName=$docCode.'_'.$revision.'.pdf';
        if($isConstruction){
            $folder=qltk_od_create_construction_document_folder(['code'=>$scope['project']['code'],'name'=>$scope['project']['name']],$scope['package'],$scope['contractor'],['code'=>$scope['discipline']['code'],'name'=>$scope['discipline']['name']],$od,$scope['area'],$scope['building']);
        }else{
            $stageQ=$db->prepare("SELECT DISTINCT ps.stage_code,ps.stage_name,ps.sort_order,ps.id FROM project_stages ps INNER JOIN project_wbs_mappings wm ON wm.project_id=ps.project_id AND wm.target_type='stage' AND wm.mapping_status='confirmed' AND wm.target_id=ps.id WHERE ps.project_id=? AND ps.active=1 AND TRIM(ps.stage_code)<>'' AND TRIM(ps.stage_name)<>'' ORDER BY ps.sort_order,ps.id");
            $stageQ->execute([(int)$draft['project_id']]);$projectStages=$stageQ->fetchAll();
            $folder=qltk_od_create_document_folder(['code'=>$scope['project']['code'],'name'=>$scope['project']['name']],(string)$scope['stage']['stage_name'],['code'=>$scope['discipline']['code'],'name'=>$scope['discipline']['name']],$docCode,$title,$od,$projectStages,$scope['area'],$scope['building']);
        }
        $byFolder=(string)($folder['by_tvtk_folder_id']??'');$pendingFolder=(string)($folder['pending_folder_id']??'');$officialFolder=(string)($folder['official_folder_id']??'');$archiveFolder=(string)($folder['archive_folder_id']??'');
        if($byFolder===''||$pendingFolder===''||$officialFolder===''||$archiveFolder==='')ucd_fail(qltk_t('Không tạo đủ thư mục hồ sơ trên OneDrive.'));
        $sourceCheck=$db->prepare('SELECT id FROM document_submission_sources WHERE submission_group_key=? LIMIT 1');$sourceCheck->execute([$group]);
        $sourceAlreadyFiled=(bool)$sourceCheck->fetchColumn();
        $sourceItemId=(string)$source['onedrive_item_id'];
        $pageItemId=(string)$page['page_onedrive_item_id'];
        $sameSourceAndPage=($sourceItemId!==''&&$sourceItemId===$pageItemId);
        if(!$sourceAlreadyFiled){
            $sourceOldName=(string)$source['file_name'];$sourceNewName=basename((string)$source['source_name']);
            $sourceTargetFolder=$byFolder;
            if(($draft['scope_type']??'design')==='construction'){$sourceGroupFolder=qltk_od_ensure_child_folder($byFolder,'HS_'.$group,$od);$sourceTargetFolder=(string)($sourceGroupFolder['id']??'');if($sourceTargetFolder==='')ucd_fail(qltk_t('Không tạo được thư mục lưu bộ file gốc của nhà thầu.'));}
            $sourceMoved=ucd_od_move_rename($sourceItemId,$sourceTargetFolder,$sourceNewName,$od);
            $moved[]=['id'=>$sourceItemId,'folder'=>(string)$draft['onedrive_folder_id'],'name'=>$sourceOldName];
            $sourceItemId=(string)($sourceMoved['id']??$sourceItemId);
            $si=$db->prepare('INSERT INTO document_submission_sources(submission_group_key,project_id,source_name,file_name,file_size,file_sha256,onedrive_item_id,onedrive_url,onedrive_folder_id,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
            $si->execute([$group,(int)$draft['project_id'],(string)$source['source_name'],(string)($sourceMoved['name']??$sourceNewName),(int)$source['file_size'],(string)$source['file_sha256'],$sourceItemId,(string)($sourceMoved['webUrl']??$source['onedrive_url']),$sourceTargetFolder,$userId]);
        }
        if($sameSourceAndPage){
            // Whole-PDF mode: keep the original in the source folder (BY TVTK or BY NHA THAU) and submit a separate copy.
            $pageMoved=ucd_od_copy_item($sourceItemId,$pendingFolder,$fileName,$od);
            $createdCopies[]=(string)$pageMoved['id'];
        }else{
            $pageOldName=(string)$page['page_file_name'];
            $pageMoved=ucd_od_move_rename($pageItemId,$pendingFolder,$fileName,$od);
            $moved[]=['id'=>$pageItemId,'folder'=>(string)$draft['onedrive_folder_id'],'name'=>$pageOldName];
        }
        $ins=$db->prepare("INSERT INTO document_files(document_id,revision,sequence_no,file_name,original_filename,short_title,description,change_note,file_size,mime_type,file_sha256,submission_request_key,submission_batch_key,onedrive_item_id,onedrive_url,uploaded_by,review_status,is_current,pending_folder_id,official_folder_id,archive_folder_id,submitted_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending_lead',0,?,?,?,NOW())");
        $ins->execute([$documentId,$revision,$sequence,(string)($pageMoved['name']??$fileName),(string)$page['original_page_name'],$title,$description,$changeNote,(int)$page['page_file_size'],'application/pdf',(string)$page['page_file_sha256'],$requestKey,substr(hash('sha256','compose_draft_batch|'.$draftId),0,36),(string)($pageMoved['id']??$page['page_onedrive_item_id']),(string)($pageMoved['webUrl']??$page['page_onedrive_url']),$userId,$pendingFolder,$officialFolder,$archiveFolder]);
        $fileId=(int)$db->lastInsertId();
        $editQ=$db->prepare('SELECT * FROM compose_draft_editables WHERE draft_page_id=? ORDER BY id');$editQ->execute([$pageId]);$editables=$editQ->fetchAll();
        foreach($editables as $editable){
            $safe=preg_replace('/[^A-Za-z0-9._-]+/','_',basename((string)$editable['original_filename']));
            $editableName='SRC_'.$docCode.'_'.$revision.'_'.substr((string)$editable['file_sha256'],0,8).'_'.$safe;
            $editableMoved=ucd_od_move_rename((string)$editable['onedrive_item_id'],$byFolder,$editableName,$od);
            $moved[]=['id'=>(string)$editable['onedrive_item_id'],'folder'=>(string)$draft['onedrive_folder_id'],'name'=>'DRAFT_'.$draftId.'_PAGE_'.$pageId.'_SRC_'.substr((string)$editable['file_sha256'],0,12).'_'.$safe];
            $ei=$db->prepare('INSERT INTO document_file_editables(document_file_id,file_name,original_filename,file_extension,file_size,mime_type,file_sha256,onedrive_item_id,onedrive_url,by_tvtk_folder_id,official_folder_id,archive_folder_id,uploaded_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $ei->execute([$fileId,(string)($editableMoved['name']??$editableName),(string)$editable['original_filename'],(string)$editable['file_extension'],(int)$editable['file_size'],(string)$editable['mime_type'],(string)$editable['file_sha256'],(string)($editableMoved['id']??$editable['onedrive_item_id']),(string)($editableMoved['webUrl']??$editable['onedrive_url']),$byFolder,$officialFolder,$archiveFolder,$userId]);
        }
        $db->prepare('UPDATE documents SET last_sequence_no=?,short_title=?,description=? WHERE id=?')->execute([$sequence,$title,$description,$documentId]);
        $details='Hồ sơ được phát hành từ Compose Draft #'.$draftId.'; PDF nguồn: '.(string)$source['source_name'].(!empty($page['is_whole_pdf'])?' (giữ nguyên toàn bộ PDF, '.$page['source_page_count'].' trang)':' (đã tách trang)').'. File editable: '.count($editables);
        $db->prepare("INSERT INTO document_file_events(document_file_id,event_key,from_status,to_status,actor_id,details) VALUES(?,'uploaded','', 'pending_lead', ?, ?)")->execute([$fileId,$userId,$details]);
        $db->prepare("UPDATE compose_draft_pages SET status='submitted',document_file_id=? WHERE id=?")->execute([$fileId,$pageId]);
        $remaining=$db->prepare("SELECT COUNT(*) FROM compose_draft_pages WHERE draft_id=? AND status<>'submitted'");$remaining->execute([$draftId]);
        if((int)$remaining->fetchColumn()===0)$db->prepare("UPDATE compose_drafts SET status='submitted',updated_at=NOW() WHERE id=?")->execute([$draftId]);
        $db->commit();
        $notify=$db->prepare("SELECT DISTINCT user_id FROM project_user_roles WHERE project_id=? AND role_key='project_lead' AND active=1 AND user_id<>?");
        $notify->execute([(int)$draft['project_id'],$userId]);$leadIds=array_map('intval',$notify->fetchAll(PDO::FETCH_COLUMN));
        if($leadIds){
            $scopeNotice=$isConstruction
                ? "Gói thầu: ".$scope['package']['package_name']."\nNhà thầu: ".$scope['contractor']['contractor_name']
                : "Giai đoạn: ".$scope['stage']['stage_name'];
            try{qltk_notify_project_event($db,(int)$draft['project_id'],'action_required',$leadIds,'Có bản vẽ mới chờ Chủ nhiệm duyệt',"Dự án: ".$scope['project']['code']." · ".$scope['project']['name']."\nBản vẽ: ".$title."\nBộ môn: ".$scope['discipline']['name']."\n".$scopeNotice."\nPhiên bản: ".$revision."\nTệp: ".$fileName,'document_review.php');}
            catch(Throwable $ne){error_log('QLTK draft submission notification: '.$ne->getMessage());}
        }
        return ['ok'=>true,'document_file_id'=>$fileId,'revision'=>$revision,'file_name'=>$fileName,'editable_count'=>count($editables)];
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        foreach(array_reverse($createdCopies) as $copyId){try{$token=qltk_od_token($od);qltk_od_http('https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($copyId),['Authorization: Bearer '.$token['access_token']],null,'DELETE',true);}catch(Throwable $copyRollbackError){error_log('QLTK draft copied PDF cleanup: '.$copyRollbackError->getMessage());}}
        foreach(array_reverse($moved) as $move){try{ucd_od_move_rename($move['id'],$move['folder'],$move['name'],$od);}catch(Throwable $rollbackError){error_log('QLTK draft OneDrive rollback: '.$rollbackError->getMessage());}}
        throw $e;
    }finally{
        $release=$db->prepare('SELECT RELEASE_LOCK(?)');$release->execute([$lockName]);
        $releaseRequest=$db->prepare('SELECT RELEASE_LOCK(?)');$releaseRequest->execute([$requestLockName]);
    }
}
