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
function qltk_od_http(string $url, array $headers = [], ?string $body = null, string $method = 'GET'): array {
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
