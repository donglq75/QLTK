<?php
declare(strict_types=1);

/*
 * QLTK OneDrive helper.
 * Secrets and tokens are stored outside public_html in /domains/ezc.vn/qltk_private.
 */
const QLTK_ONEDRIVE_CLIENT_ID = 'f4e6d5c2-05b3-497b-abc4-3fc1c25f1fbf';
const QLTK_ONEDRIVE_REDIRECT_URI = 'https://pm.ezc.vn/onedrive_callback.php';
const QLTK_ONEDRIVE_FOLDER = 'QLTK_test';

function qltk_od_storage_dir(): string {
    return dirname(dirname(__DIR__)) . '/qltk_private';
}
function qltk_od_storage_file(): string {
    return qltk_od_storage_dir() . '/onedrive.json';
}
function qltk_od_read(): array {
    $file = qltk_od_storage_file();
    if (!is_file($file)) return [];
    $raw = @file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}
function qltk_od_write(array $data): void {
    $dir = qltk_od_storage_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Hosting không cho phép tạo thư mục lưu cấu hình OneDrive bên ngoài web.');
    }
    $file = qltk_od_storage_file();
    $tmp = $file . '.tmp';
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) === false) {
        throw new RuntimeException('Không lưu được cấu hình OneDrive. Kiểm tra quyền ghi thư mục hosting.');
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Không hoàn tất lưu cấu hình OneDrive.');
    }
    @chmod($file, 0600);
}
function qltk_od_ready(array $data): bool {
    return !empty($data['client_secret']);
}
function qltk_od_http(string $url, array $headers = [], ?string $body = null, string $method = 'GET', bool $allowNotFound = false): array {
    if (!function_exists('curl_init')) throw new RuntimeException('Hosting chưa bật PHP cURL.');
    $ch = curl_init($url);
    $responseHeaders = ['location' => ''];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HEADERFUNCTION => static function($curl, string $line) use (&$responseHeaders): int {
            $length = strlen($line);
            $parts = explode(':', $line, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === 'location') {
                $responseHeaders['location'] = trim($parts[1]);
            }
            return $length;
        },
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false) throw new RuntimeException('Lỗi kết nối Microsoft: ' . $error);
    $decoded = json_decode((string)$response, true);
    if ($allowNotFound && $status === 404) return ['status' => $status, 'json' => is_array($decoded) ? $decoded : [], 'body' => (string)$response];
    if ($status < 200 || $status >= 300) {
        $message = is_array($decoded) ? ($decoded['error_description'] ?? $decoded['error']['message'] ?? $decoded['error'] ?? 'HTTP ' . $status) : 'HTTP ' . $status;
        if ($status >= 300 && $status < 400) {
            $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
            $location = $responseHeaders['location'] !== '' ? ' Location: ' . $responseHeaders['location'] : '';
            $message = 'HTTP ' . $status . ' tại ' . strtoupper($method) . ' ' . $path . '.' . $location;
        }
        throw new RuntimeException('Microsoft Graph trả lỗi: ' . (is_string($message) ? $message : 'HTTP ' . $status));
    }
    return ['status' => $status, 'json' => is_array($decoded) ? $decoded : [], 'body' => (string)$response];
}
function qltk_od_token(array $data): array {
    // A single request may call several OneDrive helpers in sequence. If an
    // earlier helper refreshed the rotating refresh_token, callers can still
    // hold the old in-memory copy. Prefer the newest persisted token set.
    $stored = qltk_od_read();
    if (!empty($stored['access_token'])
        && (int)($stored['expires_at'] ?? 0) > (int)($data['expires_at'] ?? 0)) {
        $data = array_merge($data, $stored);
    }
    if (empty($data['access_token'])) throw new RuntimeException('Chưa kết nối OneDrive.');
    if (!empty($data['expires_at']) && (int)$data['expires_at'] > time() + 120) return $data;
    if (empty($data['refresh_token']) || empty($data['client_secret'])) throw new RuntimeException('Phiên OneDrive hết hạn. Hãy kết nối lại.');
    $post = http_build_query([
        'client_id' => QLTK_ONEDRIVE_CLIENT_ID,
        'client_secret' => $data['client_secret'],
        'grant_type' => 'refresh_token',
        'refresh_token' => $data['refresh_token'],
        'redirect_uri' => QLTK_ONEDRIVE_REDIRECT_URI,
        'scope' => 'offline_access Files.ReadWrite User.Read',
    ]);
    $result = qltk_od_http('https://login.microsoftonline.com/organizations/oauth2/v2.0/token', ['Content-Type: application/x-www-form-urlencoded'], $post, 'POST');
    $token = $result['json'];
    if (empty($token['access_token'])) throw new RuntimeException('Microsoft không cấp access token mới. Hãy kết nối lại.');
    $data['access_token'] = $token['access_token'];
    if (!empty($token['refresh_token'])) $data['refresh_token'] = $token['refresh_token'];
    $data['expires_at'] = time() + (int)($token['expires_in'] ?? 3600);
    qltk_od_write($data);
    return $data;
}


/** Calculate bytes used by files below the dedicated QLTK root folder. */
function qltk_od_storage_usage(array $data, bool $forceRefresh = false): array {
    $limitGb = max(1, min(100000, (float)($data['storage_limit_gb'] ?? 250)));
    $threshold = max(1, min(100, (int)($data['storage_alert_percent'] ?? 95)));
    $cached = $data['storage_usage_cache'] ?? [];
    if (!$forceRefresh && is_array($cached)
        && (int)($cached['checked_at'] ?? 0) > time() - 900
        && isset($cached['used_bytes'])) {
        return [
            'used_bytes' => (int)$cached['used_bytes'],
            'checked_at' => (int)$cached['checked_at'],
            'limit_gb' => $limitGb,
            'alert_percent' => $threshold,
        ];
    }

    $data = qltk_od_token($data);
    $root = qltk_od_http(
        'https://graph.microsoft.com/v1.0/me/drive/root:/' . rawurlencode(QLTK_ONEDRIVE_FOLDER) . '?$select=id,name,folder',
        ['Authorization: Bearer ' . $data['access_token']]
    )['json'];
    $rootId = (string)($root['id'] ?? '');
    if ($rootId === '' || empty($root['folder'])) {
        throw new RuntimeException('Không tìm thấy thư mục gốc ' . QLTK_ONEDRIVE_FOLDER . ' trên OneDrive.');
    }

    $queue = [$rootId];
    $used = 0;
    $visited = 0;
    while ($queue) {
        $folderId = array_pop($queue);
        $url = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($folderId) . '/children?$select=id,name,size,folder';
        do {
            $page = qltk_od_http($url, ['Authorization: Bearer ' . $data['access_token']])['json'];
            foreach (($page['value'] ?? []) as $item) {
                $visited++;
                if ($visited > 100000) throw new RuntimeException('Thư mục QLTK có quá nhiều mục để thống kê trong một lượt. Hãy thử lại sau.');
                if (isset($item['folder'])) {
                    $queue[] = (string)$item['id'];
                } else {
                    $used += max(0, (int)($item['size'] ?? 0));
                }
            }
            $url = (string)($page['@odata.nextLink'] ?? '');
        } while ($url !== '');
    }

    $checkedAt = time();
    $data['storage_usage_cache'] = ['used_bytes' => $used, 'checked_at' => $checkedAt];
    qltk_od_write($data);
    return [
        'used_bytes' => $used,
        'checked_at' => $checkedAt,
        'limit_gb' => $limitGb,
        'alert_percent' => $threshold,
    ];
}

/** Prevent QLTK uploads from exceeding its own configured storage allowance. */
function qltk_od_assert_storage_capacity(array $data, int $incomingBytes): void {
    // Reuse the 15-minute usage cache during sequential uploads. A forced full
    // OneDrive tree scan for every PDF makes batch upload latency grow sharply.
    $usage = qltk_od_storage_usage($data, false);
    $limitBytes = (int)round($usage['limit_gb'] * 1024 * 1024 * 1024);
    if ($usage['used_bytes'] + max(0, $incomingBytes) > $limitBytes) {
        $usedGb = $usage['used_bytes'] / 1073741824;
        throw new RuntimeException(
            'Không thể tải lên: dung lượng QLTK đã dùng ' . number_format($usedGb, 2) .
            ' GB; giới hạn ' . number_format($usage['limit_gb'], 0) .
            ' GB. Hãy tăng giới hạn hoặc dọn bớt dữ liệu trong thư mục QLTK trên OneDrive.'
        );
    }
}

function qltk_od_upload(string $localPath, string $fileName, array $data): array {
    $data = qltk_od_token($data);
    $size = @filesize($localPath);
    if ($size === false || $size > 4194304) throw new RuntimeException('Bản thử nghiệm chỉ nhận tệp tối đa 4 MB.');
    qltk_od_assert_storage_capacity($data, (int)$size);
    $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $fileName);
    $safeName = trim((string)$safeName, '._');
    if ($safeName === '') $safeName = 'tep_tai_len';
    $safeName = date('Ymd_His') . '_' . $safeName;
    $path = rawurlencode(QLTK_ONEDRIVE_FOLDER) . '/' . rawurlencode($safeName);
    $url = 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $path . ':/content';
    $content = @file_get_contents($localPath);
    if (!is_string($content)) throw new RuntimeException('Không đọc được tệp tải lên.');
    $mime = function_exists('mime_content_type') ? (mime_content_type($localPath) ?: 'application/octet-stream') : 'application/octet-stream';
    $result = qltk_od_http($url, [
        'Authorization: Bearer ' . $data['access_token'],
        'Content-Type: ' . $mime,
    ], $content, 'PUT');
    $item = $result['json'];
    return [
        'name' => $item['name'] ?? $safeName,
        'webUrl' => $item['webUrl'] ?? '',
        'size' => $item['size'] ?? $size,
        'id' => $item['id'] ?? '',
    ];
}


/** Make a readable OneDrive folder name while retaining Vietnamese text. */
function qltk_od_folder_name(string $name): string {
    $name = trim(preg_replace('/["*:<>?\\/\\\\|]+/u', '-', $name), " .-\t\n\r\0\x0B");
    return $name !== '' ? $name : 'Chua_phan_loai';
}

/** Create or find one folder under the supplied parent path. */
function qltk_od_ensure_folder(array $segments, array $data): array {
    $data = qltk_od_token($data);
    $clean = [];
    foreach ($segments as $segment) {
        $segment = qltk_od_folder_name((string)$segment);
        if ($segment !== '') $clean[] = $segment;
    }
    if (!$clean) throw new RuntimeException('Thiếu tên thư mục OneDrive.');
    $current = [];
    $item = [];
    foreach ($clean as $segment) {
        $current[] = $segment;
        $fullPath = implode('/', array_map('rawurlencode', $current));
        $getUrl = 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $fullPath;
        $found = qltk_od_http($getUrl, ['Authorization: Bearer ' . $data['access_token']], null, 'GET', true);
        if ($found['status'] === 200) {
            $item = $found['json'];
            continue;
        }
        $parent = array_slice($current, 0, -1);
        if (!$parent) {
            $postUrl = 'https://graph.microsoft.com/v1.0/me/drive/root/children';
        } else {
            $parentPath = implode('/', array_map('rawurlencode', $parent));
            $postUrl = 'https://graph.microsoft.com/v1.0/me/drive/root:/' . $parentPath . ':/children';
        }
        $payload = json_encode([
            'name' => $segment,
            'folder' => new stdClass(),
            '@microsoft.graph.conflictBehavior' => 'fail',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $created = qltk_od_http($postUrl, [
                'Authorization: Bearer ' . $data['access_token'],
                'Content-Type: application/json',
            ], $payload, 'POST');
            $item = $created['json'];
        } catch (Throwable $e) {
            // Another QLTK request may have created this folder moments earlier.
            $retry = qltk_od_http($getUrl, ['Authorization: Bearer ' . $data['access_token']], null, 'GET', true);
            if ($retry['status'] !== 200) throw $e;
            $item = $retry['json'];
        }
    }
    return $item;
}


/**
 * Create the shared consultant company folder outside all project folders.
 * Company profile files are versioned in 00_TVTK/<code - name>/01. COMPANY PROFILE.
 */
function qltk_od_create_consultant_company_folder(array $company, array $data): array {
    $code = trim((string)($company['company_code'] ?? ''));
    $name = trim((string)($company['company_name'] ?? ''));
    if ($code === '' || $name === '') throw new RuntimeException('Thiếu mã hoặc tên TVTK để tạo thư mục OneDrive.');
    $companyFolder = qltk_od_folder_name($code . ' - ' . $name);
    $root = qltk_od_ensure_folder([QLTK_ONEDRIVE_FOLDER, '00_TVTK'], $data);
    $folder = qltk_od_ensure_folder([QLTK_ONEDRIVE_FOLDER, '00_TVTK', $companyFolder], $data);
    $profile = qltk_od_ensure_folder([QLTK_ONEDRIVE_FOLDER, '00_TVTK', $companyFolder, '01. COMPANY PROFILE'], $data);
    return [
        'root_id' => (string)($root['id'] ?? ''),
        'folder_id' => (string)($folder['id'] ?? ''),
        'folder_url' => (string)($folder['webUrl'] ?? ''),
        'profile_folder_id' => (string)($profile['id'] ?? ''),
        'profile_folder_url' => (string)($profile['webUrl'] ?? ''),
        'folder_name' => $companyFolder,
    ];
}

/**
 * Create the standard folder tree for a project.
 * Folder names deliberately include numbers and readable Vietnamese labels so
 * the structure remains understandable when browsing OneDrive outside QLTK.
 */
function qltk_od_create_project_tree(array $project, array $disciplines, array $data, array $stagesInput = [], array $areasInput = [], array $buildingsInput = []): array {
    $data = qltk_od_token($data);
    $projectFolder = qltk_od_folder_name((string)$project['code'] . ' - ' . (string)$project['name']);
    $base = [QLTK_ONEDRIVE_FOLDER, '01_DU_AN', $projectFolder];
    $root = qltk_od_ensure_folder($base, $data);

    $stages = array_values(array_filter($stagesInput, static function ($stage): bool {
        return is_array($stage)
            && trim((string)($stage['stage_code'] ?? '')) !== ''
            && trim((string)($stage['stage_name'] ?? '')) !== '';
    }));
    if (!$stages) {
        throw new RuntimeException('Dự án chưa có giai đoạn hợp lệ được xác nhận. Hãy kiểm tra ánh xạ WBS trong Cấu trúc dự án trước khi tạo thư mục OneDrive.');
    }

    // Areas/buildings remain Project metadata and are encoded in file names,
    // not repeated as folder levels in OneDrive.
    $designRoot = array_merge($base, ['1. HS thiết kế']);
    $issueRoot = array_merge($base, ['2. PHÁT HÀNH']);
    qltk_od_ensure_folder($designRoot, $data);
    qltk_od_ensure_folder($issueRoot, $data);
    qltk_od_ensure_folder(array_merge($base, ['0. BẢN NHÁP']), $data);
    qltk_od_ensure_folder(array_merge($base, ['3. TÀI LIỆU THAM CHIẾU']), $data);
    qltk_od_ensure_folder(array_merge($base, ['4. HỒ SƠ KHÁC']), $data);

    foreach ($stages as $stage) {
        $stageLabel = qltk_od_folder_name((string)($stage['stage_code'] ?? 'STAGE') . ' - ' . (string)($stage['stage_name'] ?? 'Giai doan'));
        $designStagePath = array_merge($designRoot, [$stageLabel]);
        $issueStagePath = array_merge($issueRoot, [$stageLabel]);
        qltk_od_ensure_folder($designStagePath, $data);
        qltk_od_ensure_folder($issueStagePath, $data);
        foreach ($disciplines as $discipline) {
            $code = trim((string)($discipline['code'] ?? ''));
            $name = trim((string)($discipline['name'] ?? ''));
            if ($code === '' && $name === '') continue;
            $disciplinePath = qltk_od_project_discipline_path($project, (string)($stage['stage_name'] ?? ''), $discipline, $stages);
            qltk_od_ensure_folder($disciplinePath, $data);
            foreach (['BY TVTK','PENDING_REVIEW','CURRENT','ARCHIVE'] as $bucket) {
                qltk_od_ensure_folder(array_merge($disciplinePath, [$bucket]), $data);
            }
        }
    }

    return ['name'=>$root['name'] ?? $projectFolder, 'webUrl'=>$root['webUrl'] ?? '', 'id'=>$root['id'] ?? ''];
}

function qltk_od_stage_folder(string $stage, array $projectStages = []): string {
    foreach ($projectStages as $stageRow) {
        $code = trim((string)($stageRow['stage_code'] ?? ''));
        $name = trim((string)($stageRow['stage_name'] ?? ''));
        if ($code !== '' && strcasecmp(trim($stage), $code) === 0) return qltk_od_folder_name($code . ' - ' . $name);
        if ($name !== '' && strcasecmp(trim($stage), $name) === 0) return qltk_od_folder_name($code . ' - ' . $name);
    }
    throw new RuntimeException('Không tìm thấy giai đoạn "' . $stage . '" trong cấu trúc Project đã xác nhận. Hãy cập nhật ánh xạ WBS trước khi nộp hồ sơ hoặc tạo thư mục.');
}

/** Build the canonical path shared by Admin tree creation and document intake. */
function qltk_od_project_discipline_path(array $project, string $stage, array $discipline, array $projectStages = []): array {
    $projectFolder = qltk_od_folder_name((string)$project['code'] . ' - ' . (string)$project['name']);
    $disciplineFolder = qltk_od_folder_name((string)($discipline['code'] ?? '') . ' - ' . (string)($discipline['name'] ?? ''));
    return [QLTK_ONEDRIVE_FOLDER, '01_DU_AN', $projectFolder, '1. HS thiết kế', qltk_od_stage_folder($stage, $projectStages), $disciplineFolder];
}

/** Return a document-specific folder URL beneath its project/stage/discipline. */
function qltk_od_create_document_folder(array $project, string $stage, array $discipline, string $docCode, string $title, array $data, array $projectStages = [], array $area = [], array $building = []): array {
    $path = qltk_od_project_discipline_path($project, $stage, $discipline, $projectStages);
    $disciplineFolder = end($path);
    $item = qltk_od_ensure_folder($path, $data);
    $byTvtk = qltk_od_ensure_folder(array_merge($path, ['BY TVTK']), $data);
    $pending = qltk_od_ensure_folder(array_merge($path, ['PENDING_REVIEW']), $data);
    $current = qltk_od_ensure_folder(array_merge($path, ['CURRENT']), $data);
    $archive = qltk_od_ensure_folder(array_merge($path, ['ARCHIVE']), $data);
    return [
        'name' => $item['name'] ?? $disciplineFolder,
        'webUrl' => $item['webUrl'] ?? '',
        'id' => $item['id'] ?? '',
        'by_tvtk_folder_id' => $byTvtk['id'] ?? '',
        'pending_folder_id' => $pending['id'] ?? '',
        'official_folder_id' => $current['id'] ?? '',
        'archive_folder_id' => $archive['id'] ?? '',
        'document_folder_id' => $item['id'] ?? '',
    ];
}


/** Create the standard Shop Drawing folder tree under a construction package. */
function qltk_od_create_construction_document_folder(array $project,array $package,array $contractor,array $discipline,array $data,array $area=[],array $building=[]):array{
    $projectFolder=qltk_od_folder_name((string)$project['code'].' - '.(string)$project['name']);
    $path=[QLTK_ONEDRIVE_FOLDER,'01_DU_AN',$projectFolder,'2. HS thi cong'];
    if(!empty($area['code']))$path[]=qltk_od_folder_name((string)$area['code'].' - '.(string)($area['name']??''));
    if(!empty($building['code']))$path[]=qltk_od_folder_name((string)$building['code'].' - '.(string)($building['name']??''));
    $path[]=qltk_od_folder_name((string)$package['package_code'].' - '.(string)$package['package_name']);
    $path[]=qltk_od_folder_name((string)$contractor['contractor_code'].' - '.(string)$contractor['contractor_name']);
    $disciplineFolder=qltk_od_folder_name((string)$discipline['code'].' - '.(string)$discipline['name']);
    $path[]=$disciplineFolder;
    $item=qltk_od_ensure_folder($path,$data);
    $byTvtk=qltk_od_ensure_folder(array_merge($path,['BY NHA THAU']),$data);
    $pending=qltk_od_ensure_folder(array_merge($path,['PENDING_REVIEW']),$data);
    $current=qltk_od_ensure_folder(array_merge($path,['CURRENT']),$data);
    $archive=qltk_od_ensure_folder(array_merge($path,['ARCHIVE']),$data);
    return ['name'=>$item['name']??$disciplineFolder,'webUrl'=>$item['webUrl']??'','id'=>$item['id']??'','by_tvtk_folder_id'=>$byTvtk['id']??'','pending_folder_id'=>$pending['id']??'','official_folder_id'=>$current['id']??'','archive_folder_id'=>$archive['id']??'','document_folder_id'=>$item['id']??''];
}

/** Find or create a child folder beneath a known OneDrive item. */
function qltk_od_ensure_child_folder(string $parentId, string $name, array $data): array {
    $data = qltk_od_token($data);
    $name = qltk_od_folder_name($name);
    $url = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($parentId) . ':/' . rawurlencode($name);
    $found = qltk_od_http($url, ['Authorization: Bearer ' . $data['access_token']], null, 'GET', true);
    if ($found['status'] === 200) return $found['json'];
    $createUrl = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($parentId) . '/children';
    $payload = json_encode(['name'=>$name,'folder'=>new stdClass(),'@microsoft.graph.conflictBehavior'=>'fail'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    try {
        $created = qltk_od_http($createUrl, ['Authorization: Bearer '.$data['access_token'],'Content-Type: application/json'], $payload, 'POST');
        return $created['json'];
    } catch (Throwable $e) {
        $retry = qltk_od_http($url, ['Authorization: Bearer '.$data['access_token']], null, 'GET', true);
        if ($retry['status'] === 200) return $retry['json'];
        throw $e;
    }
}

/**
 * Upload a file to OneDrive. Files up to 4 MiB use simple upload; larger
 * files use Microsoft Graph upload sessions in 5 MiB (320 KiB aligned) chunks.
 */

/** Create a pre-authenticated OneDrive upload session for direct browser-to-OneDrive transfer. */
function qltk_od_create_browser_upload_session(string $folderId,string $fileName,int $size,array $data): array {
    if($folderId===''||$size<1||$size>500*1024*1024)throw new RuntimeException('Thiếu thư mục đích hoặc tệp vượt giới hạn 500 MB.');
    $data=qltk_od_token($data);
    qltk_od_assert_storage_capacity($data,$size);
    $safeName=qltk_od_folder_name(basename($fileName));
    if($safeName==='')$safeName='ho_so.pdf';
    $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($folderId).':/'.rawurlencode($safeName).':/createUploadSession';
    $payload=json_encode(['item'=>['@microsoft.graph.conflictBehavior'=>'rename','name'=>$safeName]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $result=qltk_od_http($url,['Authorization: Bearer '.$data['access_token'],'Content-Type: application/json'],$payload,'POST');
    $uploadUrl=(string)($result['json']['uploadUrl']??'');
    if($uploadUrl===''||strpos($uploadUrl,'https://')!==0)throw new RuntimeException('Microsoft không trả về URL upload session hợp lệ.');
    return ['upload_url'=>$uploadUrl,'expiration'=>$result['json']['expirationDateTime']??'','name'=>$safeName];
}

/** Verify a completed browser upload belongs to the intended QLTK draft folder. */
function qltk_od_verify_uploaded_item(string $itemId,string $folderId,int $expectedSize,array $data): array {
    if($itemId===''||$folderId===''||$expectedSize<1)throw new RuntimeException('Thiếu thông tin tệp OneDrive để xác minh.');
    $data=qltk_od_token($data);
    $url='https://graph.microsoft.com/v1.0/me/drive/items/'.rawurlencode($itemId).'?$select=id,name,size,webUrl,parentReference,file';
    $result=qltk_od_http($url,['Authorization: Bearer '.$data['access_token']],null,'GET');
    $item=$result['json'];
    if((int)($item['size']??0)!==$expectedSize)throw new RuntimeException('Dung lượng tệp trên OneDrive không khớp PDF đã chọn.');
    if((string)($item['parentReference']['id']??'')!==$folderId)throw new RuntimeException('Tệp vừa tải không nằm trong thư mục bản nháp QLTK.');
    if(empty($item['file']))throw new RuntimeException('Đối tượng OneDrive vừa tải không phải tệp.');
    return ['id'=>(string)$item['id'],'name'=>(string)($item['name']??''),'size'=>(int)$item['size'],'webUrl'=>(string)($item['webUrl']??''),'quickXorHash'=>(string)($item['file']['hashes']['quickXorHash']??'')];
}

function qltk_od_upload_to_folder(string $localPath, string $originalName, string $folderId, array $data, string $conflictBehavior = 'rename'): array {
    $data = qltk_od_token($data);
    $size = @filesize($localPath);
    if ($size === false || $size < 1) throw new RuntimeException('Tệp tải lên rỗng hoặc không đọc được.');
    qltk_od_assert_storage_capacity($data, (int)$size);
    $baseName = basename($originalName);
    $safeName = qltk_od_folder_name($baseName);
    $safeName = str_replace(' ', '_', $safeName);
    if ($safeName === '') $safeName = 'ho_so.pdf';
    $urlBase = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($folderId) . ':/' . rawurlencode($safeName);
    $mime = function_exists('mime_content_type') ? (mime_content_type($localPath) ?: 'application/octet-stream') : 'application/octet-stream';

    if ($size <= 4194304) {
        $content = @file_get_contents($localPath);
        if (!is_string($content)) throw new RuntimeException('Không đọc được nội dung tệp.');
        $result = qltk_od_http($urlBase . ':/content', [
            'Authorization: Bearer ' . $data['access_token'],
            'Content-Type: ' . $mime,
        ], $content, 'PUT');
        $item = $result['json'];
    } else {
        $session = qltk_od_http($urlBase . ':/createUploadSession', [
            'Authorization: Bearer ' . $data['access_token'],
            'Content-Type: application/json',
        ], json_encode(['item'=>['@microsoft.graph.conflictBehavior'=>($conflictBehavior==='replace'?'replace':'rename'),'name'=>$safeName]], JSON_UNESCAPED_SLASHES), 'POST');
        $uploadUrl = (string)($session['json']['uploadUrl'] ?? '');
        if ($uploadUrl === '') throw new RuntimeException('Microsoft không trả về đường dẫn upload session.');
        $chunkSize = 5 * 1024 * 1024;
        $handle = @fopen($localPath, 'rb');
        if (!$handle) throw new RuntimeException('Không mở được tệp để tải theo từng phần.');
        $item = [];
        $offset = 0;
        try {
            while ($offset < $size) {
                $length = min($chunkSize, $size - $offset);
                $chunk = fread($handle, $length);
                if (!is_string($chunk) || strlen($chunk) !== $length) throw new RuntimeException('Đọc tệp không đầy đủ khi tải lên OneDrive.');
                $last = $offset + $length - 1;
                $ch = curl_init($uploadUrl);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CUSTOMREQUEST => 'PUT',
                    CURLOPT_POSTFIELDS => $chunk,
                    CURLOPT_HTTPHEADER => [
                        'Content-Length: ' . $length,
                        'Content-Range: bytes ' . $offset . '-' . $last . '/' . $size,
                    ],
                    CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                    CURLOPT_TIMEOUT => 180,
                ]);
                $response = curl_exec($ch);
                $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);
                curl_close($ch);
                if ($response === false || !in_array($status, [200,201,202], true)) {
                    throw new RuntimeException('Upload session OneDrive lỗi HTTP ' . $status . ($error ? ': '.$error : '') . '.');
                }
                $decoded = json_decode((string)$response, true);
                if ($status === 200 || $status === 201) $item = is_array($decoded) ? $decoded : [];
                $offset += $length;
            }
        } finally {
            fclose($handle);
        }
    }
    return [
        'name' => $item['name'] ?? $safeName,
        'webUrl' => $item['webUrl'] ?? '',
        'size' => $item['size'] ?? $size,
        'id' => $item['id'] ?? '',
    ];
}

/** Read the current parent folder ID for safe OneDrive move/rollback handling. */
function qltk_od_item_parent(string $itemId, array $data): string {
    if ($itemId === '') return '';
    $data = qltk_od_token($data);
    $url = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($itemId) . '?$select=id,parentReference';
    $result = qltk_od_http($url, ['Authorization: Bearer ' . $data['access_token']], null, 'GET');
    return (string)($result['json']['parentReference']['id'] ?? '');
}

/** Move a Drive item to another folder without downloading its contents. */
function qltk_od_move_item(string $itemId, string $destinationFolderId, array $data): array {
    if ($itemId === '' || $destinationFolderId === '') throw new RuntimeException('Thiếu mã tệp hoặc thư mục đích OneDrive.');
    $data = qltk_od_token($data);
    $url = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($itemId);
    $payload = json_encode(['parentReference' => ['id' => $destinationFolderId]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $result = qltk_od_http($url, [
        'Authorization: Bearer ' . $data['access_token'],
        'Content-Type: application/json',
    ], $payload, 'PATCH');
    return $result['json'];
}
