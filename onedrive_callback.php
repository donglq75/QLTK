<?php
declare(strict_types=1);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$isHttps,'httponly'=>true,'samesite'=>'Lax']);
session_start();
require_once __DIR__ . '/qltk_i18n.php';
require_once __DIR__ . '/onedrive_lib.php';
function od_callback_exit(string $message, bool $ok=false): void {
    $color = $ok ? '#166534' : '#991b1b';
    echo '<!doctype html><html lang="'.htmlspecialchars(qltk_language()==='zh'?'zh-CN':qltk_language(),ENT_QUOTES,'UTF-8').'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>OneDrive · QLTK</title><body style="font:16px Arial;background:#f3f6fb;color:#18304e;padding:28px"><main style="max-width:620px;margin:8vh auto;background:white;padding:26px;border-radius:14px"><h2 style="color:'.$color.'">'.htmlspecialchars(qltk_t('Kết nối OneDrive'),ENT_QUOTES,'UTF-8').'</h2><p>'.htmlspecialchars(qltk_t($message),ENT_QUOTES,'UTF-8').'</p><p><a href="index.php?page=onedrive">'.htmlspecialchars(qltk_t('Quay lại QLTK'),ENT_QUOTES,'UTF-8').'</a></p></main></body></html>';
    exit;
}
if (empty($_SESSION['uid']) || ($_SESSION['role'] ?? '') !== 'admin') od_callback_exit(qltk_t('Phiên đăng nhập không hợp lệ. Hãy đăng nhập QLTK bằng tài khoản quản trị rồi thử lại.'));
if (!empty($_GET['error'])) od_callback_exit(qltk_t('Microsoft từ chối cấp quyền: ') . (string)($_GET['error_description'] ?? $_GET['error']));
$state = (string)($_GET['state'] ?? '');
if (empty($_SESSION['od_oauth_state']) || !hash_equals((string)$_SESSION['od_oauth_state'], $state)) od_callback_exit(qltk_t('Mã xác thực không hợp lệ hoặc đã hết hạn. Hãy kết nối lại.'));
unset($_SESSION['od_oauth_state']);
$code = (string)($_GET['code'] ?? '');
if ($code === '') od_callback_exit(qltk_t('Microsoft không trả mã xác thực. Hãy kết nối lại.'));
$data = qltk_od_read();
if (empty($data['client_secret'])) od_callback_exit(qltk_t('Chưa lưu Client Secret trong cấu hình QLTK.'));
try {
    $post = http_build_query([
        'client_id' => QLTK_ONEDRIVE_CLIENT_ID,
        'client_secret' => $data['client_secret'],
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => QLTK_ONEDRIVE_REDIRECT_URI,
        'scope' => 'offline_access Files.ReadWrite User.Read',
    ]);
    $ch = curl_init('https://login.microsoftonline.com/organizations/oauth2/v2.0/token');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$post,CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],CURLOPT_CONNECTTIMEOUT=>20,CURLOPT_TIMEOUT=>45]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if ($response === false) throw new RuntimeException(qltk_t('Không kết nối được Microsoft: ') . $curlError);
    $token = json_decode((string)$response, true);
    if ($status < 200 || $status >= 300 || !is_array($token) || empty($token['access_token'])) {
        $detail = is_array($token) ? ($token['error_description'] ?? $token['error'] ?? 'HTTP '.$status) : 'HTTP '.$status;
        throw new RuntimeException(qltk_t('Microsoft không cấp token: ') . (string)$detail);
    }
    $data['access_token'] = $token['access_token'];
    $data['refresh_token'] = $token['refresh_token'] ?? '';
    $data['expires_at'] = time() + (int)($token['expires_in'] ?? 3600);
    $data['connected_at'] = date('c');
    $data['account'] = '';
    qltk_od_write($data);
    od_callback_exit(qltk_t('Đã xác thực thành công. Bạn quay lại trang OneDrive trong QLTK để thử tải tệp lên thư mục QLTK_test.'), true);
} catch (Throwable $e) {
    od_callback_exit($e->getMessage());
}
