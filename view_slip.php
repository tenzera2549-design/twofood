<?php
/**
 * view_slip.php - ระบบแสดงสลิปโอนเงินอย่างปลอดภัย (Protected Payment Slip Gateway)
 * TwoFood Security Module
 * 
 * ป้องกันไม่ให้บุคคลภายนอกเข้าถึงไฟล์สลิปโดยตรงผ่าน URL
 * อนุญาตเฉพาะ Admin, Kitchen หรือเจ้าของออเดอร์นั้นๆ เท่านั้น
 */

require_once __DIR__ . '/auth_check.php';
require_login();
require_once 'condb.php';
require_once __DIR__ . '/storage.php';

$order_id = intval($_GET['order_id'] ?? 0);
if ($order_id <= 0) {
    http_response_code(400);
    exit('คำขอไม่ถูกต้อง: ไม่ได้ระบุหมายเลขออเดอร์');
}

try {
    $stmt = $conn->prepare("SELECT user_id, slip_image FROM orders WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order || empty($order['slip_image'])) {
        http_response_code(404);
        exit('ไม่พบข้อมูลสลิปการโอนเงินของออเดอร์นี้');
    }

    $current_user_id = (int)$_SESSION['user_id'];
    $current_role    = $_SESSION['role'] ?? 'user';

    // ตรวจสอบสิทธิ์: เฉพาะ Admin, Kitchen หรือผู้สั่งซื้อออเดอร์นี้เท่านั้น
    $is_staff = in_array($current_role, ['admin', 'kitchen'], true);
    $is_owner = ((int)$order['user_id'] === $current_user_id);

    if (!$is_staff && !$is_owner) {
        http_response_code(403);
        exit('ปฏิเสธการเข้าถึง: คุณไม่มีสิทธิ์ดูสลิปของออเดอร์นี้');
    }

    $filename = basename($order['slip_image']);
    $body = '';

    if (storage_is_configured()) {
        $res = storage_download_bytes(storage_private_bucket(), 'slips/' . $filename);
        if ($res['success']) {
            $body = $res['body'];
        }
    }

    // Fallback อ่านไฟล์เดิมในเครื่องกรณีสลิปเก่ายังไม่ได้ย้ายขึ้น Storage
    if ($body === '') {
        $filepath = __DIR__ . '/uploads/slips/' . $filename;
        if (file_exists($filepath) && is_file($filepath)) {
            $localBytes = @file_get_contents($filepath);
            if ($localBytes !== false) {
                $body = $localBytes;
            }
        }
    }

    if ($body === '') {
        http_response_code(404);
        exit('ไม่พบไฟล์สลิปบนเซิร์ฟเวอร์');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($body) ?: 'image/jpeg';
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
    http_response_code(500);
    exit('เกิดข้อผิดพลาดในการโหลดสลิป');
}

