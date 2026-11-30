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
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT => 90,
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
        throw new RuntimeException('Microsoft Graph trả lỗi: ' . (is_string($message) ? $message : 'HTTP ' . $status));
    }
    return ['status' => $status, 'json' => is_array($decoded) ? $decoded : [], 'body' => (string)$response];
}
function qltk_od_token(array $data): array {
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
function qltk_od_upload(string $localPath, string $fileName, array $data): array {
    $data = qltk_od_token($data);
    $size = @filesize($localPath);
    if ($size === false || $size > 4194304) throw new RuntimeException('Bản thử nghiệm chỉ nhận tệp tối đa 4 MB.');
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
 * Create the standard folder tree for a project.
 * Folder names deliberately include numbers and readable Vietnamese labels so
 * the structure remains understandable when browsing OneDrive outside QLTK.
 */
function qltk_od_create_project_tree(array $project, array $disciplines, array $data, array $projectStages = [], array $projectAreas = [], array $projectBuildings = []): array {
    // Refresh once and pass the fresh token through the folder-creation loop.
    $data = qltk_od_token($data);
    $projectFolder = qltk_od_folder_name((string)$project['code'] . ' - ' . (string)$project['name']);
    $base = [QLTK_ONEDRIVE_FOLDER, '01_DU_AN', $projectFolder];
    $root = qltk_od_ensure_folder($base, $data);
    $stages = [];
    if ($projectStages) {
        foreach ($projectStages as $stageRow) {
            $stageCode = trim((string)($stageRow['stage_code'] ?? ''));
            $stageName = trim((string)($stageRow['stage_name'] ?? ''));
            if ($stageCode === '' && $stageName === '') continue;
            $stages[] = [$stageCode, qltk_od_folder_name($stageCode . ' - ' . $stageName)];
        }
    }
    if (!$stages) {
        $stages = [
            ['01_CONCEPT', '01_CONCEPT - Thiet ke y tuong'],
            ['02_TKCS_BCNCKT', '02_TKCS_BCNCKT - Thiet ke co so'],
            ['03_TKKT', '03_TKKT - Thiet ke ky thuat'],
            ['04_BVTC', '04_BVTC - Ban ve thi cong'],
            ['05_PHAP_LY', '05_PHAP_LY - Ho so phap ly va tham dinh'],
        ];
    }
    $createDisciplineFolders = function(array $stagePath) use ($disciplines, $data) {
        qltk_od_ensure_folder($stagePath, $data);
        foreach ($disciplines as $discipline) {
            $code = trim((string)($discipline['code'] ?? ''));
            $name = trim((string)($discipline['name'] ?? ''));
            if ($code === '' && $name === '') continue;
            qltk_od_ensure_folder(array_merge($stagePath, [qltk_od_folder_name($code . ' - ' . $name)]), $data);
        }
    };
    $designRoots = [];
    if ($projectAreas) {
        foreach ($projectAreas as $area) {
            $areaFolder = qltk_od_folder_name(trim((string)$area['code']) . ' - ' . trim((string)$area['name']));
            $areaPath = array_merge($base, ['01_HO_SO_THIET_KE', $areaFolder]);
            qltk_od_ensure_folder($areaPath, $data);
            $areaBuildings = array_values(array_filter($projectBuildings, function($b) use ($area) {
                return (int)($b['area_id'] ?? 0) === (int)$area['id'];
            }));
            if ($areaBuildings) {
                foreach ($areaBuildings as $building) {
                    $buildingPath = array_merge($areaPath, [qltk_od_folder_name(trim((string)$building['code']) . ' - ' . trim((string)$building['name']))]);
                    qltk_od_ensure_folder($buildingPath, $data);
                    foreach ($stages as $stage) {
                        $stagePath = array_merge($buildingPath, [$stage[1]]);
                        $createDisciplineFolders($stagePath);
                    }
                }
            } else {
                foreach ($stages as $stage) {
                    $stagePath = array_merge($areaPath, [$stage[1]]);
                    $createDisciplineFolders($stagePath);
                }
            }
            $designRoots[] = $areaFolder;
        }
    } else {
        foreach ($stages as $stage) {
            $stagePath = array_merge($base, ['01_HO_SO_THIET_KE', $stage[1]]);
            $createDisciplineFolders($stagePath);
        }
    }
    foreach ($stages as $stage) {
        qltk_od_ensure_folder(array_merge($base, ['02_HO_SO_TRINH_DUYET', $stage[1]]), $data);
        qltk_od_ensure_folder(array_merge($base, ['03_BO_PHAT_HANH', $stage[1]]), $data);
    }
    qltk_od_ensure_folder(array_merge($base, ['04_TAI_LIEU_THAM_CHIEU']), $data);
    qltk_od_ensure_folder(array_merge($base, ['05_HO_SO_KHAC']), $data);
    return [
        'name' => $root['name'] ?? $projectFolder,
        'webUrl' => $root['webUrl'] ?? '',
        'id' => $root['id'] ?? '',
    ];
}


function qltk_od_stage_folder(string $stage, array $projectStages = []): string {
    foreach ($projectStages as $stageRow) {
        $code = trim((string)($stageRow['stage_code'] ?? ''));
        $name = trim((string)($stageRow['stage_name'] ?? ''));
        if ($code !== '' && stripos($stage, $code) !== false) return qltk_od_folder_name($code . ' - ' . $name);
        if ($name !== '' && stripos($stage, $name) !== false) return qltk_od_folder_name($code . ' - ' . $name);
    }
    $value = strtoupper($stage);
    if (strpos($value, 'CONCEPT') !== false || strpos($value, 'Ý TƯỞNG') !== false) return '01_CONCEPT - Thiet ke y tuong';
    if (strpos($value, 'TKCS') !== false || strpos($value, 'BCNCKT') !== false) return '02_TKCS_BCNCKT - Thiet ke co so';
    if (strpos($value, 'TKKT') !== false) return '03_TKKT - Thiet ke ky thuat';
    if (strpos($value, 'BVTC') !== false) return '04_BVTC - Ban ve thi cong';
    return '05_PHAP_LY - Ho so phap ly va tham dinh';
}

/** Return a document-specific folder URL beneath its project/stage/discipline. */
function qltk_od_create_document_folder(array $project, string $stage, array $discipline, string $docCode, string $title, array $data, array $projectStages = [], array $area = [], array $building = []): array {
    $projectFolder = qltk_od_folder_name((string)$project['code'] . ' - ' . (string)$project['name']);
    $disciplineFolder = qltk_od_folder_name((string)($discipline['code'] ?? '') . ' - ' . (string)($discipline['name'] ?? ''));
    $documentFolder = qltk_od_folder_name($docCode . ' - ' . $title);
    $path = [QLTK_ONEDRIVE_FOLDER, '01_DU_AN', $projectFolder, '01_HO_SO_THIET_KE'];
    if ($area) $path[] = qltk_od_folder_name(trim((string)($area['code'] ?? '')) . ' - ' . trim((string)($area['name'] ?? '')));
    if ($building) $path[] = qltk_od_folder_name(trim((string)($building['code'] ?? '')) . ' - ' . trim((string)($building['name'] ?? '')));
    $path[] = qltk_od_stage_folder($stage, $projectStages);
    $path[] = $disciplineFolder;
    $path[] = $documentFolder;
    $item = qltk_od_ensure_folder($path, $data);
    $pending = qltk_od_ensure_folder(array_merge($path, ['PENDING_REVIEW']), $data);
    $current = qltk_od_ensure_folder(array_merge($path, ['CURRENT']), $data);
    $archive = qltk_od_ensure_folder(array_merge($path, ['ARCHIVE']), $data);
    return [
        'name' => $item['name'] ?? $documentFolder,
        'webUrl' => $item['webUrl'] ?? '',
        'id' => $item['id'] ?? '',
        'pending_folder_id' => $pending['id'] ?? '',
        'official_folder_id' => $current['id'] ?? '',
        'archive_folder_id' => $archive['id'] ?? '',
        'document_folder_id' => $item['id'] ?? '',
    ];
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

/** Move a Drive item to another folder using Microsoft Graph. */
function qltk_od_move_item(string $itemId, string $targetFolderId, array $data): array {
    $data = qltk_od_token($data);
    $url = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($itemId);
    $payload = json_encode(['parentReference'=>['id'=>$targetFolderId]], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $result = qltk_od_http($url, ['Authorization: Bearer '.$data['access_token'],'Content-Type: application/json'], $payload, 'PATCH');
    return $result['json'];
}

/**
 * Upload one document version into an existing OneDrive document folder.
 * The first MVP uses Graph's simple upload endpoint and is limited to 4 MB.
 */
function qltk_od_upload_to_folder(string $localPath, string $originalName, string $folderId, array $data): array {
    $data = qltk_od_token($data);
    $size = @filesize($localPath);
    if ($size === false || $size < 1 || $size > 4194304) {
        throw new RuntimeException('Bản thử nghiệm hiện giới hạn mỗi tệp tối đa 4 MB.');
    }
    $baseName = basename($originalName);
    $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $baseName);
    $safeName = trim((string)$safeName, '._');
    if ($safeName === '') $safeName = 'ho_so';
    $stamp = date('Ymd_His');
    $dot = strrpos($safeName, '.');
    if ($dot !== false && $dot > 0) {
        $safeName = substr($safeName, 0, $dot) . '_' . $stamp . substr($safeName, $dot);
    } else {
        $safeName .= '_' . $stamp;
    }
    $url = 'https://graph.microsoft.com/v1.0/me/drive/items/' . rawurlencode($folderId) . ':/' . rawurlencode($safeName) . ':/content';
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
