<?php
require_once __DIR__ . '/auth_check.php';
require_login();
header('Content-Type: application/json; charset=utf-8');

require_once 'condb.php';
require_once 'csrf.php';
csrf_verify();

$user_id = (int)$_SESSION['user_id'];

// Check database table has column profile_image
try {
    $conn->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS profile_image VARCHAR(255) DEFAULT NULL");
} catch (Exception $e) { /* ignore if already exists */ }

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_FILES['profile_image'])) {
    echo json_encode(['success' => false, 'message' => 'ไม่พบข้อมูลไฟล์ที่ส่งมา']);
    exit();
}

$file = $_FILES['profile_image'];

// Validate upload error
if ($file['error'] !== UPLOAD_ERR_OK) {
    $errors = [
        UPLOAD_ERR_INI_SIZE   => 'ขนาดไฟล์ใหญ่เกินขีดจำกัดของเซิร์ฟเวอร์',
        UPLOAD_ERR_FORM_SIZE  => 'ขนาดไฟล์ใหญ่เกินกำหนดในฟอร์ม',
        UPLOAD_ERR_PARTIAL    => 'อัปโหลดไฟล์ไม่สมบูรณ์',
        UPLOAD_ERR_NO_FILE    => 'ไม่มีไฟล์ถูกเลือก',
        UPLOAD_ERR_NO_TMP_DIR => 'ไม่พบไดเรกทอรีชั่วคราวสำหรับอัปโหลด',
        UPLOAD_ERR_CANT_WRITE => 'ไม่สามารถเขียนไฟล์ลงดิสก์ได้',
    ];
    $msg = $errors[$file['error']] ?? 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์';
    echo json_encode(['success' => false, 'message' => $msg]);
    exit();
}

// Validate file size <= 3 MB
$max_size = 3 * 1024 * 1024;
if ($file['size'] <= 0 || $file['size'] > $max_size) {
    echo json_encode(['success' => false, 'message' => 'ขนาดไฟล์ต้องไม่เกิน 3 MB']);
    exit();
}

// Validate MIME type on server-side with finfo
$tmp_path = $file['tmp_name'];
$allowed_mimes = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp'
];

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime_type = $finfo->file($tmp_path);

if (!$mime_type || !array_key_exists($mime_type, $allowed_mimes)) {
    echo json_encode(['success' => false, 'message' => 'รูปแบบไฟล์ไม่ถูกต้อง อนุญาตเฉพาะไฟล์รูปภาพ JPG, PNG และ WEBP เท่านั้น']);
    exit();
}

// Verify actual image with getimagesize
$img_info = @getimagesize($tmp_path);
if ($img_info === false) {
    echo json_encode(['success' => false, 'message' => 'ไฟล์ที่อัปโหลดไม่ใช่ไฟล์รูปภาพที่ถูกต้อง']);
    exit();
}

$ext = $allowed_mimes[$mime_type];

// Target directory
$target_dir = __DIR__ . '/uploads/profiles/';
if (!file_exists($target_dir)) {
    mkdir($target_dir, 0755, true);
}

// Generate random safe unique filename with bin2hex(random_bytes(16))
$new_filename = 'profile_' . bin2hex(random_bytes(16)) . '.' . $ext;
$target_filepath = $target_dir . $new_filename;

// Fetch old profile image to clean up
try {
    $stmt_old = $conn->prepare("SELECT profile_image FROM users WHERE user_id = ?");
    $stmt_old->execute([$user_id]);
    $old_img = $stmt_old->fetchColumn();

    if ($old_img) {
        $old_filepath = $target_dir . basename($old_img);
        if (file_exists($old_filepath) && is_file($old_filepath)) {
            @unlink($old_filepath);
        }
    }
} catch (Exception $e) { /* ignore error during old file deletion */ }

// Move uploaded file to target directory
if (!move_uploaded_file($tmp_path, $target_filepath)) {
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถบันทึกไฟล์รูปภาพไปยังเซิร์ฟเวอร์ได้']);
    exit();
}

// Update database record using prepared statement
try {
    $stmt_upd = $conn->prepare("UPDATE users SET profile_image = ? WHERE user_id = ?");
    $stmt_upd->execute([$new_filename, $user_id]);
    
    $_SESSION['profile_image'] = $new_filename;

    echo json_encode([
        'success'   => true,
        'message'   => 'บันทึกรูปโปรไฟล์สำเร็จ!',
        'image_url' => 'uploads/profiles/' . $new_filename,
        'filename'  => $new_filename
    ]);
} catch (Exception $e) {
    // Cleanup newly moved file on db failure
    if (file_exists($target_filepath)) {
        @unlink($target_filepath);
    }
    error_log("upload_profile_img db error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง']);
}
