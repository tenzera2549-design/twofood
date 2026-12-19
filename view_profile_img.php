<?php
/**
 * view_profile_img.php - ระบบแสดงรูปโปรไฟล์อย่างปลอดภัย (Protected Profile Image Gateway)
 * TwoFood Cloud Storage Module
 *
 * ป้องกันไม่ให้บุคคลภายนอกเข้าถึงรูปโปรไฟล์จาก private bucket โดยตรง
 * อนุญาตเฉพาะเจ้าของบัญชี หรือ Admin / Kitchen เท่านั้น
 */

require_once __DIR__ . '/auth_check.php';
require_login();
require_once __DIR__ . '/condb.php';
require_once __DIR__ . '/storage.php';

$current_user_id = (int)$_SESSION['user_id'];
$current_role    = $_SESSION['role'] ?? 'user';
$target_user_id  = intval($_GET['user_id'] ?? $current_user_id);

if ($target_user_id <= 0) {
    $target_user_id = $current_user_id;
}

$is_staff = in_array($current_role, ['admin', 'kitchen'], true);
$is_owner = ($target_user_id === $current_user_id);

if (!$is_staff && !$is_owner) {
    http_response_code(403);
    exit('ปฏิเสธการเข้าถึงรูปโปรไฟล์');
}

function output_default_avatar_svg(string $initial = 'U'): void {
    $ch = htmlspecialchars(mb_strtoupper(mb_substr(trim($initial) !== '' ? $initial : 'U', 0, 1, 'UTF-8'), 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128">'
        . '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">'
        . '<stop offset="0%" stop-color="#facc15"/><stop offset="100%" stop-color="#f59e0b"/>'
        . '</linearGradient></defs>'
        . '<rect width="128" height="128" rx="64" fill="url(#g)"/>'
        . '<text x="64" y="80" text-anchor="middle" font-family="Prompt,Arial,sans-serif" font-size="54" font-weight="800" fill="#1e1b4b">' . $ch . '</text>'
        . '</svg>';
    header('Content-Type: image/svg+xml; charset=utf-8');
    header('Content-Length: ' . strlen($svg));
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    echo $svg;
    exit();
}

try {
    $stmt = $conn->prepare("SELECT profile_image, fullname FROM users WHERE user_id = ?");
    $stmt->execute([$target_user_id]);
    $user_row = $stmt->fetch(PDO::FETCH_ASSOC);
    $profile_image = $user_row['profile_image'] ?? '';
    $fallback_initial = (string)($user_row['fullname'] ?? ($_SESSION['fullname'] ?? 'U'));

    if (empty($profile_image)) {
        output_default_avatar_svg($fallback_initial);
    }

    $filename = basename((string)$profile_image);
    $body = '';

    if (storage_is_configured()) {
        $res = storage_download_bytes(storage_private_bucket(), 'profiles/' . $filename);
        if ($res['success']) {
            $body = $res['body'];
        }
    }

    // Fallback อ่านไฟล์เดิมในเครื่องกรณีไฟล์เก่ายังไม่ได้ย้ายขึ้น Storage
    if ($body === '') {
        $localPath = __DIR__ . '/uploads/profiles/' . $filename;
        if (file_exists($localPath) && is_file($localPath)) {
            $localBytes = @file_get_contents($localPath);
            if ($localBytes !== false) {
                $body = $localBytes;
            }
        }
    }

    if ($body === '') {
        output_default_avatar_svg($fallback_initial);
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->buffer($body) ?: 'image/jpeg';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        $mime = 'image/jpeg';
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit();
} catch (Exception $e) {
    error_log('view_profile_img error: ' . $e->getMessage());
    http_response_code(500);
    exit('เกิดข้อผิดพลาดในการโหลดรูปโปรไฟล์');
}
