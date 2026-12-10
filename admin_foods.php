<?php
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once 'condb.php';
require_once 'csrf.php';

// DDL (ALTER TABLE foods) ย้ายไปอยู่ใน migrations/001_schema_baseline.sql แล้ว — รันใน Supabase ครั้งเดียว

// --- 1. สลับสถานะ แสดงผล / ซ่อนเมนู (Toggle Availability) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle') {
    csrf_verify();
    $food_id = intval($_POST['food_id'] ?? 0);
    
    // ดึงสถานะปัจจุบันจากฐานข้อมูลโดยตรง ป้องกันปัญหา URL Mismatch
    $stmt_chk = $conn->prepare("SELECT is_available FROM foods WHERE food_id = ?");
    $stmt_chk->execute([$food_id]);
    $curr_status = $stmt_chk->fetchColumn();

    // สลับสถานะ (ถ้า 1 ให้เป็น 0, ถ้าเป็นอื่น ให้เป็น 1)
    $new_status = ($curr_status == 1 || $curr_status === '1' || $curr_status === true) ? 0 : 1;

    $stmt = $conn->prepare("UPDATE foods SET is_available = ? WHERE food_id = ?");
    $stmt->execute([$new_status, $food_id]);

    // ถ้าเป็นการเรียกผ่าน AJAX ให้ส่ง JSON ตอบกลับทันที (ไม่ต้อง Reload หน้า)
    if ((!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'food_id' => $food_id, 'is_available' => $new_status]);
        exit();
    }

    $redirect_url = "admin_foods.php?msg=toggled";
    if (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], 'admin_combo.php') !== false) {
        $redirect_url = "admin_combo.php?msg=toggled";
    }
    header("Location: " . $redirect_url);
    exit();
}

/**
 * ฟังก์ชันประมวลผลรูปภาพเมนูอาหาร: แก้ไข EXIF Orientation, Crop สัดส่วน 4:3, ย่อขนาดเป็น 800x600 px และบันทึกเป็น WebP / JPG
 */
function process_and_save_food_image(string $tmp_file, string $detected_mime, string $prefix = 'food_'): ?string {
    if (!is_dir('uploads')) {
        @mkdir('uploads', 0755, true);
    }

    // หากเซิร์ฟเวอร์ไม่ได้เปิดใช้งาน GD extension ให้บันทึกไฟล์ต้นฉบับตรงๆ (Fallback)
    if (!extension_loaded('gd')) {
        $allowed_mimes = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        $ext = $allowed_mimes[$detected_mime] ?? 'jpg';
        $filename = $prefix . bin2hex(random_bytes(16)) . '.' . $ext;
        return move_uploaded_file($tmp_file, 'uploads/' . $filename) ? $filename : null;
    }

    // โหลดรูปภาพเข้า GD ตาม MIME
    $src_img = null;
    if ($detected_mime === 'image/jpeg') {
        $src_img = @imagecreatefromjpeg($tmp_file);
        // แก้ไขปัญหา EXIF Orientation สำหรับรูปจากกล้องมือถือ
        if ($src_img && function_exists('exif_read_data')) {
            $exif = @exif_read_data($tmp_file);
            if (!empty($exif['Orientation'])) {
                switch ((int)$exif['Orientation']) {
                    case 3:
                        $src_img = imagerotate($src_img, 180, 0);
                        break;
                    case 6:
                        $src_img = imagerotate($src_img, -90, 0);
                        break;
                    case 8:
                        $src_img = imagerotate($src_img, 90, 0);
                        break;
                }
            }
        }
    } elseif ($detected_mime === 'image/png') {
        $src_img = @imagecreatefrompng($tmp_file);
    } elseif ($detected_mime === 'image/webp') {
        if (function_exists('imagecreatefromwebp')) {
            $src_img = @imagecreatefromwebp($tmp_file);
        }
    }

    if (!$src_img) {
        return null;
    }

    $orig_w = imagesx($src_img);
    $orig_h = imagesy($src_img);
    if ($orig_w <= 0 || $orig_h <= 0) {
        imagedestroy($src_img);
        return null;
    }

    // คำนวณ Center Crop สัดส่วน 4:3
    $target_ratio = 4 / 3;
    $current_ratio = $orig_w / $orig_h;

    if ($current_ratio > $target_ratio) {
        // รูปกว้างกว่า 4:3 -> ตัดขอบซ้ายขวาออก
        $crop_h = $orig_h;
        $crop_w = (int)round($orig_h * $target_ratio);
        $src_x  = (int)round(($orig_w - $crop_w) / 2);
        $src_y  = 0;
    } else {
        // รูปสูงกว่า 4:3 -> ตัดขอบบนล่างออก
        $crop_w = $orig_w;
        $crop_h = (int)round($orig_w / $target_ratio);
        $src_x  = 0;
        $src_y  = (int)round(($orig_h - $crop_h) / 2);
    }

    // ย่อขนาดเป็น 800x600 พิกเซล
    $target_w = 800;
    $target_h = 600;
    $dst_img = imagecreatetruecolor($target_w, $target_h);

    // รองรับพื้นหลังโปร่งใสสำหรับ PNG / WebP
    imagealphablending($dst_img, false);
    imagesavealpha($dst_img, true);

    imagecopyresampled($dst_img, $src_img, 0, 0, $src_x, $src_y, $target_w, $target_h, $crop_w, $crop_h);

    // บันทึกเป็น WebP (คุณภาพ 82) ถ้าเซิร์ฟเวอร์รองรับ ถ้าไม่รองรับให้เป็น JPG (คุณภาพ 82)
    $saved = false;
    $filename = '';
    if (function_exists('imagewebp')) {
        $filename = $prefix . bin2hex(random_bytes(16)) . '.webp';
        $saved = imagewebp($dst_img, 'uploads/' . $filename, 82);
    } else {
        $filename = $prefix . bin2hex(random_bytes(16)) . '.jpg';
        $saved = imagejpeg($dst_img, 'uploads/' . $filename, 82);
    }

    imagedestroy($src_img);
    imagedestroy($dst_img);

    return $saved ? $filename : null;
}

// --- 2. ระบบเพิ่มเมนูอาหารใหม่ ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'add') {
    csrf_verify();
    $food_name = trim($_POST['food_name']);
    $description = trim($_POST['description']);
    $price = floatval($_POST['price']);
    $original_price = (isset($_POST['original_price']) && $_POST['original_price'] !== '') ? floatval($_POST['original_price']) : null;
    $category = $_POST['category'] ?? 'main';
    $image_name = '';

    $upload_error = '';
    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $upload_errors = [
                UPLOAD_ERR_INI_SIZE   => 'ขนาดไฟล์รูปภาพใหญ่เกินขีดจำกัดของเซิร์ฟเวอร์',
                UPLOAD_ERR_FORM_SIZE  => 'ขนาดไฟล์รูปภาพใหญ่เกินกำหนด',
                UPLOAD_ERR_PARTIAL    => 'การอัปโหลดไฟล์รูปภาพไม่สมบูรณ์',
                UPLOAD_ERR_NO_TMP_DIR => 'ไม่พบโฟลเดอร์ชั่วคราวสำหรับอัปโหลด',
                UPLOAD_ERR_CANT_WRITE => 'ไม่สามารถบันทึกไฟล์รูปภาพลงเซิร์ฟเวอร์ได้',
                UPLOAD_ERR_EXTENSION  => 'การอัปโหลดไฟล์ถูกระงับโดยระบบเซิร์ฟเวอร์',
            ];
            $upload_error = $upload_errors[$_FILES['image']['error']] ?? 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์รูปภาพ';
        } else {
            $tmp_file  = $_FILES['image']['tmp_name'];
            $file_size = (int)$_FILES['image']['size'];
            $max_size  = 3 * 1024 * 1024;

            if ($file_size <= 0 || $file_size > $max_size) {
                $upload_error = 'ขนาดไฟล์รูปภาพต้องไม่เกิน 3MB';
            } else {
                $allowed_mimes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $detected_mime = $finfo->file($tmp_file);

                if (!array_key_exists($detected_mime, $allowed_mimes)) {
                    $upload_error = 'รูปแบบไฟล์ไม่ถูกต้อง อนุญาตเฉพาะไฟล์รูปภาพ JPG, PNG หรือ WebP เท่านั้น';
                } elseif (@getimagesize($tmp_file) === false) {
                    $upload_error = 'ไฟล์ที่อัปโหลดไม่ใช่ไฟล์รูปภาพที่ถูกต้อง';
                } else {
                    $saved_name = process_and_save_food_image($tmp_file, $detected_mime, 'food_');
                    if (!$saved_name) {
                        $upload_error = 'ไม่สามารถประมวลผลหรือบันทึกไฟล์รูปภาพได้ กรุณาลองใหม่อีกครั้ง';
                    } else {
                        $image_name = $saved_name;
                    }
                }
            }
        }
    }

    if (!empty($upload_error)) {
        $_SESSION['flash_error'] = $upload_error;
        header("Location: admin_foods.php");
        exit();
    }

    $stmt = $conn->prepare("INSERT INTO foods (food_name, description, price, original_price, image, category, is_available) VALUES (?, ?, ?, ?, ?, ?, 1)");
    $stmt->execute([$food_name, $description, $price, $original_price, $image_name, $category]);
    header("Location: admin_foods.php?msg=added");
    exit();
}

// --- 3. ระบบแก้ไขเมนูอาหาร ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'edit') {
    csrf_verify();
    $food_id = intval($_POST['food_id']);
    $food_name = trim($_POST['food_name']);
    $description = trim($_POST['description']);
    $price = floatval($_POST['price']);
    $original_price = (isset($_POST['original_price']) && $_POST['original_price'] !== '') ? floatval($_POST['original_price']) : null;
    $category = $_POST['category'] ?? 'main';

    $upload_error = '';
    $image_name = null;

    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            $upload_errors = [
                UPLOAD_ERR_INI_SIZE   => 'ขนาดไฟล์รูปภาพใหญ่เกินขีดจำกัดของเซิร์ฟเวอร์',
                UPLOAD_ERR_FORM_SIZE  => 'ขนาดไฟล์รูปภาพใหญ่เกินกำหนด',
                UPLOAD_ERR_PARTIAL    => 'การอัปโหลดไฟล์รูปภาพไม่สมบูรณ์',
                UPLOAD_ERR_NO_TMP_DIR => 'ไม่พบโฟลเดอร์ชั่วคราวสำหรับอัปโหลด',
                UPLOAD_ERR_CANT_WRITE => 'ไม่สามารถบันทึกไฟล์รูปภาพลงเซิร์ฟเวอร์ได้',
                UPLOAD_ERR_EXTENSION  => 'การอัปโหลดไฟล์ถูกระงับโดยระบบเซิร์ฟเวอร์',
            ];
            $upload_error = $upload_errors[$_FILES['image']['error']] ?? 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์รูปภาพ';
        } else {
            $tmp_file  = $_FILES['image']['tmp_name'];
            $file_size = (int)$_FILES['image']['size'];
            $max_size  = 3 * 1024 * 1024;

            if ($file_size <= 0 || $file_size > $max_size) {
                $upload_error = 'ขนาดไฟล์รูปภาพต้องไม่เกิน 3MB';
            } else {
                $allowed_mimes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $detected_mime = $finfo->file($tmp_file);

                if (!array_key_exists($detected_mime, $allowed_mimes)) {
                    $upload_error = 'รูปแบบไฟล์ไม่ถูกต้อง อนุญาตเฉพาะไฟล์รูปภาพ JPG, PNG หรือ WebP เท่านั้น';
                } elseif (@getimagesize($tmp_file) === false) {
                    $upload_error = 'ไฟล์ที่อัปโหลดไม่ใช่ไฟล์รูปภาพที่ถูกต้อง';
                } else {
                    $saved_name = process_and_save_food_image($tmp_file, $detected_mime, 'food_');
                    if (!$saved_name) {
                        $upload_error = 'ไม่สามารถประมวลผลหรือบันทึกไฟล์รูปภาพได้ กรุณาลองใหม่อีกครั้ง';
                    } else {
                        $image_name = $saved_name;
                        $stmt_old = $conn->prepare("SELECT image FROM foods WHERE food_id = ?");
                        $stmt_old->execute([$food_id]);
                        $old_img = $stmt_old->fetchColumn();
                        if ($old_img && file_exists('uploads/' . $old_img)) {
                            @unlink('uploads/' . $old_img);
                        }
                    }
                }
            }
        }
    }

    if (!empty($upload_error)) {
        $_SESSION['flash_error'] = $upload_error;
        header("Location: admin_foods.php");
        exit();
    }

    if ($image_name !== null) {
        $stmt = $conn->prepare("UPDATE foods SET food_name = ?, description = ?, price = ?, original_price = ?, category = ?, image = ? WHERE food_id = ?");
        $stmt->execute([$food_name, $description, $price, $original_price, $category, $image_name, $food_id]);
    } else {
        $stmt = $conn->prepare("UPDATE foods SET food_name = ?, description = ?, price = ?, original_price = ?, category = ? WHERE food_id = ?");
        $stmt->execute([$food_name, $description, $price, $original_price, $category, $food_id]);
    }

    header("Location: admin_foods.php?msg=updated");
    exit();
}

// --- 4. ระบบลบเมนูอาหาร ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    csrf_verify();
    $delete_id = intval($_POST['food_id'] ?? 0);
    if ($delete_id <= 0) {
        $_SESSION['flash_error'] = 'ไม่พบรหัสเมนูที่ต้องการลบ';
        header("Location: admin_foods.php");
        exit();
    }

    try {
        $stmt_img = $conn->prepare("SELECT image FROM foods WHERE food_id = ?");
        $stmt_img->execute([$delete_id]);
        $img = $stmt_img->fetchColumn();

        $stmt = $conn->prepare("DELETE FROM foods WHERE food_id = ?");
        $stmt->execute([$delete_id]);

        if ($stmt->rowCount() > 0 && $img && file_exists('uploads/' . $img)) {
            @unlink('uploads/' . $img);
        }

        header("Location: admin_foods.php?msg=deleted");
        exit();
    } catch (PDOException $e) {
        error_log('admin_foods delete error: ' . $e->getMessage());
        if ($e->getCode() === '23503') {
            $_SESSION['flash_error'] = 'ไม่สามารถลบเมนูนี้ได้ เนื่องจากมีประวัติการสั่งซื้อในระบบแล้ว (แนะนำให้กดปุ่ม "ปิดขาย" แทน)';
        } else {
            $_SESSION['flash_error'] = 'เกิดข้อผิดพลาดในการลบเมนูอาหาร กรุณาลองใหม่อีกครั้ง';
        }
        header("Location: admin_foods.php");
        exit();
    }
}

// --- 5. ดึงข้อมูลเมนูทั้งหมด ---
$stmt = $conn->prepare("SELECT * FROM foods ORDER BY food_id DESC");
$stmt->execute();
$foods = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title>จัดการเมนูอาหาร & ราคาโปรโมชั่น - TwoFood Admin</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/chat.css">
    <style>
        /* ============================================================
           MOBILE-ONLY STYLES (<= 767px) FOR ADMIN_FOODS.PHP
           ============================================================ */
        @media (max-width: 767px) {
            html, body {
                font-family: 'Prompt', sans-serif;
                background: #F4F0FF;
                overflow-x: hidden;
                margin: 0; padding: 0;
            }
            body {
                padding-bottom: calc(76px + env(safe-area-inset-bottom, 0px));
                position: relative;
            }
            .adm-desktop-wrap { display: none !important; }
            .adm-mobile-wrap { display: block !important; }

            /* Background Blobs */
            body::after {
                content: ''; position: fixed; bottom: 60px; left: -60px;
                width: 220px; height: 220px;
                background: radial-gradient(circle, rgba(167,139,250,0.18) 0%, rgba(236,72,153,0.10) 60%, transparent 100%);
                border-radius: 50%; pointer-events: none; z-index: 0;
            }
            body::before {
                content: ''; position: fixed; bottom: 40px; right: -70px;
                width: 200px; height: 200px;
                background: radial-gradient(circle, rgba(236,72,153,0.13) 0%, rgba(167,139,250,0.10) 60%, transparent 100%);
                border-radius: 50%; pointer-events: none; z-index: 0;
            }

            /* === HEADER === */
            .adm-m-header {
                background: linear-gradient(135deg, #5B21D8 0%, #7C3AED 100%);
                padding: 10px 14px;
                display: flex; align-items: center; justify-content: space-between;
                position: sticky; top: 0; z-index: 1040;
                box-shadow: 0 4px 18px rgba(91,33,216,0.30);
                box-sizing: border-box;
            }
            .adm-m-header .header-left {
                display: flex; align-items: center; gap: 8px; min-width: 0;
            }
            .adm-m-header .btn-hamburger {
                background: rgba(255,255,255,0.2); border: none; color: #fff;
                border-radius: 10px; width: 34px; height: 34px;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.25rem; line-height: 1; flex-shrink: 0;
            }
            .adm-m-header .brand-link {
                display: flex; align-items: center; gap: 6px; text-decoration: none; min-width: 0;
            }
            .adm-m-header .brand-text {
                font-family: 'Kanit', sans-serif;
                font-size: 1.1rem; font-weight: 700; color: #fff; letter-spacing: -0.3px; white-space: nowrap;
            }
            .adm-m-header .brand-text span { color: #FCD34D; }
            .adm-m-header .header-right {
                display: flex; align-items: center; gap: 8px; flex-shrink: 0; position: relative;
            }
            .adm-m-header .btn-bell-wrap {
                position: relative; color: #fff; font-size: 1.2rem; text-decoration: none; padding: 4px; line-height: 1;
                display: flex; align-items: center; justify-content: center;
            }
            .adm-m-header .bell-badge {
                position: absolute; top: -2px; right: -2px;
                background: #ef4444; color: #fff; font-size: 0.58rem; font-weight: 800;
                min-width: 15px; height: 15px; border-radius: 999px;
                display: flex; align-items: center; justify-content: center; padding: 0 3px;
            }
            .adm-m-header .btn-avatar {
                width: 32px; height: 32px; background: #FCD34D; color: #1e1b4b;
                border-radius: 50%; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.88rem; text-decoration: none;
                box-shadow: 0 2px 8px rgba(252,211,77,0.4);
            }

            @keyframes mobileBellShake {
                0% { transform: rotate(0); }
                15% { transform: rotate(18deg); }
                30% { transform: rotate(-18deg); }
                45% { transform: rotate(12deg); }
                60% { transform: rotate(-12deg); }
                75% { transform: rotate(6deg); }
                85% { transform: rotate(-6deg); }
                100% { transform: rotate(0); }
            }
            .adm-m-header .btn-bell-wrap.bell-shaking i {
                animation: mobileBellShake 1.2s ease-in-out infinite;
                color: #FCD34D !important;
                display: inline-block;
            }
            .mobile-notif-dropdown {
                position: absolute;
                top: calc(100% + 8px);
                right: 12px;
                width: calc(100vw - 24px);
                max-width: 360px;
                background: #ffffff;
                border-radius: 16px;
                box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2), 0 2px 8px rgba(0, 0, 0, 0.08);
                border: 1px solid rgba(0, 0, 0, 0.08);
                z-index: 1050;
                display: none;
                overflow: hidden;
                animation: mobileNotifSlideDown 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            }
            @keyframes mobileNotifSlideDown {
                from { opacity: 0; transform: translateY(-10px); }
                to { opacity: 1; transform: translateY(0); }
            }
            .mobile-notif-header {
                display: flex; align-items: center; justify-content: space-between;
                padding: 12px 16px; background: #FAF5FF; border-bottom: 1px solid #F3E8FF;
            }
            .mobile-notif-title {
                font-weight: 700; font-size: 0.95rem; color: #1E1B4B;
                display: flex; align-items: center; gap: 6px; margin: 0;
            }
            .mobile-notif-tag {
                background: #EF4444; color: #ffffff; font-size: 0.68rem;
                font-weight: 700; padding: 3px 8px; border-radius: 999px;
            }
            .mobile-notif-body {
                max-height: 350px; overflow-y: auto; padding: 10px 12px;
                display: flex; flex-direction: column; gap: 8px; -webkit-overflow-scrolling: touch;
            }
            .mobile-order-card {
                border-radius: 12px; padding: 12px; border: 1px solid #E5E7EB;
                transition: all 0.2s ease; text-decoration: none; color: inherit; display: block;
            }
            .mobile-order-card.unread { background-color: #F3E8FF !important; border-color: #D8B4FE !important; }
            .mobile-order-card.read { background-color: #FFFFFF !important; border-color: #F3F4F6 !important; }
            .mobile-order-card-header {
                display: flex; align-items: center; justify-content: space-between;
                margin-bottom: 6px; font-weight: 700; font-size: 0.88rem; color: #1E1B4B;
            }
            .mobile-order-card-time { font-size: 0.75rem; color: #6B7280; font-weight: 500; }
            .mobile-order-card-detail { font-size: 0.8rem; color: #374151; line-height: 1.45; }
            .mobile-order-card-detail div { margin-bottom: 2px; }
            .mobile-order-status-badge {
                display: inline-block; padding: 2px 8px; border-radius: 6px;
                font-size: 0.72rem; font-weight: 700; background-color: #FEF3C7; color: #92400E;
            }
            .mobile-notif-footer { padding: 10px 12px; border-top: 1px solid #F3F4F6; background: #FFFFFF; text-align: center; }
            .mobile-notif-btn-all {
                display: block; width: 100%; padding: 9px 0; background: #DC2626; color: #FFFFFF !important;
                font-weight: 700; font-size: 0.85rem; border-radius: 999px; text-decoration: none; transition: background 0.2s ease;
            }
            .mobile-notif-btn-all:active { background: #B91C1C; }-2px;
                background: #ef4444; color: #fff; font-size: 0.58rem; font-weight: 800;
                min-width: 15px; height: 15px; border-radius: 999px;
                display: flex; align-items: center; justify-content: center; padding: 0 3px;
            }
            .adm-m-header .btn-avatar {
                width: 32px; height: 32px; background: #FCD34D; color: #1e1b4b;
                border-radius: 50%; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.88rem; text-decoration: none;
                box-shadow: 0 2px 8px rgba(252,211,77,0.4); flex-shrink: 0;
            }

            /* === OFFCANVAS SIDEBAR (Dark Navy Mobile Sidebar) === */
            #adminSidebarOffcanvas.offcanvas {
                background: #0f172a !important; /* Dark Navy */
                color: #ffffff !important;
                width: 285px !important;
                border-right: 1px solid rgba(255, 255, 255, 0.08);
                box-shadow: 10px 0 30px rgba(0,0,0,0.5);
                z-index: 1090 !important;
            }
            #adminSidebarOffcanvas .offcanvas-header {
                padding: 16px 20px; background: #0f172a;
                border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
                display: flex; align-items: center; justify-content: space-between;
            }
            #adminSidebarOffcanvas .offcanvas-title {
                font-family: 'Kanit', sans-serif;
                font-size: 1.15rem; font-weight: 700; color: #ffffff; letter-spacing: -0.3px; margin: 0;
            }
            #adminSidebarOffcanvas .offcanvas-title span { color: #FCD34D; }
            #adminSidebarOffcanvas .btn-close-white { opacity: 0.8; font-size: 0.9rem; padding: 8px; transition: opacity 0.2s ease; }
            #adminSidebarOffcanvas .btn-close-white:hover { opacity: 1; }
            #adminSidebarOffcanvas .offcanvas-body { padding: 12px 0 24px 0 !important; overflow-y: auto; max-height: 100vh; }
            #adminSidebarOffcanvas .adm-m-menu-list { display: flex; flex-direction: column; gap: 2px; }
            #adminSidebarOffcanvas .adm-m-menu-item {
                display: flex; align-items: center; gap: 14px; padding: 14px 22px;
                color: rgba(255, 255, 255, 0.65); text-decoration: none; font-size: 0.92rem; font-weight: 500;
                transition: all 0.2s ease; border-left: 4px solid transparent;
            }
            #adminSidebarOffcanvas .adm-m-menu-item i {
                font-size: 1.2rem; width: 24px; text-align: center; color: rgba(255, 255, 255, 0.45); transition: color 0.2s ease;
            }
            #adminSidebarOffcanvas .adm-m-menu-item:hover,
            #adminSidebarOffcanvas .adm-m-menu-item:focus { background: rgba(255, 255, 255, 0.05); color: #ffffff; }
            #adminSidebarOffcanvas .adm-m-menu-item.active {
                background: linear-gradient(90deg, rgba(124, 58, 237, 0.28) 0%, rgba(124, 58, 237, 0.05) 100%);
                color: #ffffff !important; font-weight: 700; border-left-color: #FCD34D;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.active i { color: #FCD34D !important; }
            #adminSidebarOffcanvas .adm-m-menu-item.logout-item {
                color: #f87171; margin-top: 16px; border-top: 1px solid rgba(255, 255, 255, 0.1); padding-top: 18px;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.logout-item i { color: #f87171; }

            /* === MAIN AREA === */
            .adm-m-main { padding: 12px 12px 0; position: relative; z-index: 1; box-sizing: border-box; width: 100%; }

            /* === TITLE BLOCK === */
            .adm-m-title-card {
                background: #fff; border-radius: 20px; border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                padding: 12px 14px; margin-bottom: 12px;
                display: flex; flex-direction: column; gap: 10px; width: 100%; box-sizing: border-box;
            }
            .adm-m-title-top { display: flex; align-items: center; gap: 10px; width: 100%; min-width: 0; }
            .adm-m-title-icon {
                width: 40px; height: 40px; background: linear-gradient(135deg, #EC4899, #F43F5E);
                border-radius: 12px; color: #fff; font-size: 1.2rem;
                display: flex; align-items: center; justify-content: center;
                box-shadow: 0 4px 12px rgba(236,72,153,0.3); flex-shrink: 0;
            }
            .adm-m-title-text { flex: 1; min-width: 0; }
            .adm-m-title-text h2 {
                font-size: 0.95rem; font-weight: 800; color: #1e1b4b; margin: 0; line-height: 1.25;
                white-space: normal; word-break: break-word;
            }
            .adm-m-title-text p { font-size: 0.68rem; color: #8B5CF6; margin: 2px 0 0; font-weight: 500; }

            /* 3 Action Buttons Row */
            .adm-m-btn-group {
                display: flex; align-items: center; gap: 6px; flex-wrap: wrap; width: 100%; margin-top: 4px;
            }
            .adm-m-btn-action {
                border-radius: 999px; padding: 5px 10px; font-size: 0.68rem; font-weight: 700;
                text-decoration: none; display: inline-flex; align-items: center; gap: 4px;
                white-space: nowrap; transition: transform 0.1s ease;
            }
            .adm-m-btn-action.white {
                background: #F5F3FF; border: 1px solid #DDD6FE; color: #6D28D9;
            }
            .adm-m-btn-action.dark {
                background: #1e1b4b; border: 1px solid #312e81; color: #ffffff;
            }
            .adm-m-btn-action.yellow {
                background: #FCD34D; border: 1px solid #F59E0B; color: #1e1b4b;
            }

            /* === ADD FOOD FORM CARD === */
            .adm-m-form-card {
                background: #fff; border-radius: 20px; border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                overflow: hidden; margin-bottom: 14px; width: 100%; box-sizing: border-box;
            }
            .adm-m-form-header {
                background: linear-gradient(135deg, #EF4444 0%, #EC4899 100%);
                padding: 12px 14px; color: #fff; font-size: 0.9rem; font-weight: 800;
                display: flex; align-items: center; gap: 8px;
            }
            .adm-m-form-body { padding: 14px; }
            .adm-m-form-group { margin-bottom: 12px; }
            .adm-m-form-group label {
                font-size: 0.75rem; font-weight: 700; color: #334155; margin-bottom: 4px; display: block;
            }
            .adm-m-form-group .form-control,
            .adm-m-form-group .form-select {
                border-radius: 12px; border: 1px solid #E2E8F0; font-size: 0.82rem; padding: 8px 12px;
                background: #F8FAFC; color: #1e1b4b;
            }
            .adm-m-form-group .form-control:focus,
            .adm-m-form-group .form-select:focus {
                border-color: #EC4899; box-shadow: 0 0 0 3px rgba(236,72,153,0.15); background: #fff;
            }
            .adm-m-btn-submit {
                background: linear-gradient(135deg, #EF4444 0%, #EC4899 100%);
                color: #fff; font-weight: 800; font-size: 0.88rem; border: none;
                border-radius: 999px; padding: 10px; width: 100%; display: flex;
                align-items: center; justify-content: center; gap: 6px;
                box-shadow: 0 4px 14px rgba(236,72,153,0.35); margin-top: 6px;
            }

            /* === FOOD LIST CARD & ITEMS === */
            .adm-m-list-card {
                background: #fff; border-radius: 20px; border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                padding: 14px; margin-bottom: 16px; width: 100%; box-sizing: border-box;
            }
            .adm-m-list-header {
                font-size: 0.9rem; font-weight: 800; color: #1e1b4b;
                display: flex; align-items: center; gap: 8px; margin-bottom: 12px;
                padding-bottom: 10px; border-bottom: 1px dashed #EDE9FE;
            }

            .adm-m-food-table { width: 100%; border-collapse: separate; border-spacing: 0 8px; }
            .adm-m-food-table th {
                font-size: 0.68rem; font-weight: 700; color: #64748b; padding: 6px 4px;
                border-bottom: 1px solid #EDE9FE; text-align: left;
            }
            .adm-m-food-table td {
                padding: 8px 4px; vertical-align: middle; border-bottom: 1px solid #F1F5F9;
            }
            .adm-m-food-img {
                width: 50px; height: 50px;
                aspect-ratio: 1 / 1;
                border-radius: 12px;
                object-fit: cover;
                object-position: center;
                box-shadow: 0 2px 8px rgba(0,0,0,0.08);
                flex-shrink: 0;
            }
            .adm-m-food-title {
                font-size: 0.82rem; font-weight: 800; color: #1e1b4b; line-height: 1.2; margin-bottom: 2px;
            }
            .adm-m-cat-badge {
                font-size: 0.6rem; font-weight: 700; padding: 2px 6px; border-radius: 999px; display: inline-block; margin-bottom: 2px;
            }
            .adm-m-food-desc {
                font-size: 0.65rem; color: #94a3b8; line-height: 1.2;
                display: -webkit-box; -webkit-line-clamp: 1; -webkit-box-orient: vertical; overflow: hidden;
            }
            .adm-m-price-box { display: flex; flex-direction: column; align-items: flex-start; gap: 1px; }
            .adm-m-price-curr { font-size: 0.82rem; font-weight: 800; color: #EF4444; line-height: 1; }
            .adm-m-price-orig { font-size: 0.62rem; color: #94a3b8; text-decoration: line-through; }
            .adm-m-disc-badge {
                font-size: 0.58rem; font-weight: 800; background: #EF4444; color: #fff;
                padding: 1px 5px; border-radius: 999px; display: inline-block; margin-top: 1px;
            }
            .adm-m-status-btn {
                font-size: 0.62rem; font-weight: 700; padding: 4px 8px; border-radius: 999px;
                text-decoration: none; display: inline-flex; align-items: center; gap: 3px; white-space: nowrap;
            }
            .adm-m-status-btn.on { background: #10B981; color: #fff; }
            .adm-m-status-btn.off { background: #64748b; color: #fff; }
            .adm-m-action-btn {
                width: 28px; height: 28px; border-radius: 50%; border: 1.5px solid;
                display: inline-flex; align-items: center; justify-content: center;
                font-size: 0.75rem; text-decoration: none; transition: background 0.15s ease;
            }
            .adm-m-action-btn.edit { border-color: #3B82F6; color: #3B82F6; background: #F0F9FF; }
            .adm-m-action-btn.delete { border-color: #EF4444; color: #EF4444; background: #FEF2F2; }

            /* === BOTTOM NAVIGATION === */
            .adm-m-bottom-nav {
                position: fixed; bottom: 0; left: 0; right: 0;
                height: calc(62px + env(safe-area-inset-bottom, 0px));
                background: #fff; border-radius: 25px 25px 0 0;
                box-shadow: 0 -4px 24px rgba(109,40,217,0.10);
                border-top: 1px solid #EDE9FE;
                display: flex; align-items: flex-start; justify-content: space-around;
                z-index: 1050; padding: 10px 6px 0; box-sizing: border-box;
            }
            .adm-m-nav-item {
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                color: #94a3b8; text-decoration: none; font-size: 0.65rem; font-weight: 600;
                position: relative; flex: 1; gap: 2px; transition: color 0.15s ease;
            }
            .adm-m-nav-item i { font-size: 1.3rem; }
            .adm-m-nav-item.active { color: #7C3AED; font-weight: 700; }
            .adm-m-nav-item.active::after {
                content: ''; position: absolute; bottom: -8px; left: 50%;
                transform: translateX(-50%); width: 24px; height: 3px;
                background: linear-gradient(135deg, #7C3AED, #EC4899); border-radius: 999px;
            }
        @media (min-width: 768px) {
            .adm-mobile-wrap { display: none !important; }
            .adm-desktop-wrap { display: flex !important; flex-direction: column; min-height: 100vh; background-color: #F8F6FC; font-family: 'Prompt', sans-serif; color: #1E1B4B; margin: 0; padding: 0; }

            /* 1. TOP NAVBAR */
            .adm-d-navbar {
                background: linear-gradient(135deg, #6C2BD9 0%, #7C3AED 100%);
                box-shadow: 0 4px 20px rgba(108, 43, 217, 0.2);
                position: sticky; top: 0; z-index: 1000;
                padding: 0 28px; height: 72px;
                display: flex; align-items: center;
            }
            .adm-d-nav-container {
                width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 20px;
            }
            .adm-d-brand {
                display: flex; align-items: center; gap: 10px; text-decoration: none; color: #FFFFFF;
            }
            .adm-d-brand:hover { color: #FFFFFF; }
            .adm-d-brand-logo { font-size: 1.8rem; line-height: 1; }
            .adm-d-brand-text {
                font-family: 'Kanit', sans-serif; font-size: 1.45rem; font-weight: 700; color: #FFFFFF; letter-spacing: -0.3px; white-space: nowrap;
            }
            .adm-d-brand-badge {
                background: rgba(255, 255, 255, 0.2); color: #FCD34D; font-size: 0.82rem; padding: 3px 10px; border-radius: 8px; font-weight: 600; margin-left: 6px;
            }
            .adm-d-nav-center { flex: 1; max-width: 460px; }
            .adm-d-search-box { position: relative; width: 100%; }
            .adm-d-search-box .search-icon {
                position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: rgba(255, 255, 255, 0.75); font-size: 1.05rem;
            }
            .adm-d-search-input {
                width: 100%; background: rgba(255, 255, 255, 0.18); border: 1px solid rgba(255, 255, 255, 0.3);
                border-radius: 999px; padding: 9px 16px 9px 44px; color: #FFFFFF; font-size: 0.9rem; outline: none; transition: all 0.2s ease;
            }
            .adm-d-search-input::placeholder { color: rgba(255, 255, 255, 0.75); }
            .adm-d-search-input:focus {
                background: rgba(255, 255, 255, 0.28); border-color: #FFFFFF; box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.25);
            }
            .adm-d-nav-right { display: flex; align-items: center; gap: 18px; }
            .adm-d-notif-btn {
                position: relative; color: #FFFFFF; font-size: 1.3rem;
                width: 42px; height: 42px; border-radius: 50%; background: rgba(255, 255, 255, 0.15);
                display: flex; align-items: center; justify-content: center; transition: background 0.2s ease;
                cursor: pointer; border: none; outline: none;
            }
            .adm-d-notif-btn:hover { background: rgba(255, 255, 255, 0.28); color: #FFFFFF; }
            .adm-d-notif-badge {
                position: absolute; top: 2px; right: 2px; background: #EF4444; color: #FFFFFF;
                font-size: 0.68rem; font-weight: 800; min-width: 18px; height: 18px; border-radius: 999px;
                display: none; align-items: center; justify-content: center; border: 2px solid #6C2BD9;
            }
            #admin-notif-wrap { position: relative; }
            #admin-notif-dropdown {
                display: none; position: absolute; top: calc(100% + 14px); right: 0;
                width: 340px; background: #ffffff; border-radius: 18px;
                box-shadow: 0 20px 50px rgba(0,0,0,0.18), 0 4px 12px rgba(108,43,217,0.08);
                border: 1px solid #EDE9FE; z-index: 9999; overflow: hidden;
                animation: notifSlideDown 0.22s cubic-bezier(0.16, 1, 0.3, 1);
            }
            @keyframes notifSlideDown { from{opacity:0;transform:translateY(-10px);} to{opacity:1;transform:translateY(0);} }
            .admin-notif-dropdown-header { display:flex; align-items:center; justify-content:space-between; padding:14px 18px; background:linear-gradient(135deg,#F3E8FF,#EDE9FE); border-bottom:1px solid #DDD6FE; }
            .admin-notif-dropdown-title { font-size:0.9rem; font-weight:800; color:#1e1b4b; display:flex; align-items:center; gap:6px; margin:0; }
            .admin-notif-clear-btn { font-size:0.72rem; color:#7C3AED; background:none; border:none; cursor:pointer; font-weight:600; padding:0; font-family:'Prompt',sans-serif; }
            #admin-notif-list { max-height:320px; overflow-y:auto; }
            .admin-notif-dropdown-footer { padding:12px 18px; border-top:1px solid #F3E8FF; text-align:center; }
            .admin-notif-view-all { display:inline-block; background:linear-gradient(135deg,#7C3AED,#6C2BD9); color:#fff; border-radius:10px; padding:8px 20px; font-size:0.82rem; font-weight:700; text-decoration:none; }
            .admin-notif-view-all:hover { opacity:0.88; color:#fff; }
            .adm-d-profile-dropdown {
                display: flex; align-items: center; gap: 10px; cursor: pointer; background: rgba(255, 255, 255, 0.12);
                padding: 5px 14px 5px 6px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, 0.2); transition: background 0.2s ease;
            }
            .adm-d-profile-dropdown:hover { background: rgba(255, 255, 255, 0.22); }
            .adm-d-avatar {
                width: 36px; height: 36px; border-radius: 50%; background: #FCD34D; color: #1E1B4B;
                font-weight: 800; display: flex; align-items: center; justify-content: center; font-size: 1rem;
                box-shadow: 0 2px 8px rgba(0,0,0,0.15);
            }
            .adm-d-user-info { display: flex; flex-direction: column; }
            .adm-d-user-name { font-size: 0.88rem; font-weight: 700; color: #FFFFFF; line-height: 1.2; }
            .adm-d-user-role { font-size: 0.72rem; color: rgba(255, 255, 255, 0.8); font-weight: 400; }
            .adm-d-drop-icon { color: rgba(255, 255, 255, 0.8); font-size: 0.8rem; }

            /* LAYOUT BODY */
            .adm-d-layout { display: flex; flex: 1; min-height: calc(100vh - 72px - 56px); }

            /* 2. SIDEBAR */
            .adm-d-sidebar {
                width: 260px; background: #FFFFFF; border-right: 1px solid #EDE9FE;
                display: flex; flex-direction: column; justify-content: space-between;
                padding: 24px 16px; box-shadow: 4px 0 20px rgba(108, 43, 217, 0.03); flex-shrink: 0;
            }
            .adm-d-sidebar-menu { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
            .adm-d-menu-item a {
                display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px;
                text-decoration: none; color: #64748B; font-size: 0.95rem; font-weight: 500; transition: all 0.2s ease;
            }
            .adm-d-menu-item a i {
                font-size: 1.2rem; width: 24px; text-align: center; color: #94A3B8; transition: color 0.2s ease;
            }
            .adm-d-menu-badge {
                margin-left: auto; background: #EF4444; color: #FFFFFF; font-size: 0.72rem; font-weight: 700;
                padding: 2px 8px; border-radius: 999px;
            }
            .adm-d-menu-badge:empty { display: none !important; }
            .adm-d-menu-item a:hover { background: #F5F3FF; color: #7C3AED; }
            .adm-d-menu-item a:hover i { color: #7C3AED; }
            .adm-d-menu-item.active a { background: #F3E8FF; color: #7C3AED; font-weight: 700; }
            .adm-d-menu-item.active a i { color: #7C3AED; }
            .adm-d-nav-badge {
                margin-left: auto;
                background: #EF4444;
                color: #fff;
                font-size: 0.68rem;
                font-weight: 800;
                padding: 2px 7px;
                border-radius: 999px;
            }

            /* Promo Banner Bottom */
            .adm-d-promo-box {
                background: linear-gradient(135deg, #F3E8FF 0%, #EDE9FE 100%);
                border-radius: 16px;
                padding: 16px;
                text-align: center;
                border: 1px solid #DDD6FE;
                margin-top: 20px;
                position: relative;
                overflow: hidden;
            }
            .adm-d-promo-box h6 {
                font-weight: 800;
                color: #6D28D9;
                font-size: 0.95rem;
                margin-bottom: 2px;
            }
            .adm-d-promo-box p {
                font-size: 0.78rem;
                color: #7C3AED;
                margin: 0;
            }

            /* --- Main Body Content --- */
            .adm-d-main-wrapper {
                flex: 1;
                display: flex;
                flex-direction: column;
                min-width: 0;
                background: #F5F3FF;
            }
            .adm-d-main {
                padding: 24px 28px;
                flex: 1;
            }

            /* Main Header Box */
            .adm-d-header-card {
                background: #FFFFFF;
                border-radius: 16px;
                padding: 18px 24px;
                box-shadow: 0 4px 16px rgba(124, 58, 237, 0.04);
                border: 1px solid #EDE9FE;
                display: flex;
                align-items: center;
                justify-content: space-between;
                margin-bottom: 24px;
            }
            .adm-d-header-left {
                display: flex;
                align-items: center;
                gap: 16px;
            }
            .adm-d-header-icon {
                width: 48px;
                height: 48px;
                border-radius: 14px;
                background: linear-gradient(135deg, #7C3AED 0%, #5B21B6 100%);
                color: #fff;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 1.4rem;
                box-shadow: 0 4px 12px rgba(124, 58, 237, 0.25);
            }
            .adm-d-header-title {
                font-size: 1.3rem;
                font-weight: 800;
                color: #1E1B4B;
                margin: 0;
                line-height: 1.25;
            }
            .adm-d-header-sub {
                font-size: 0.83rem;
                color: #64748B;
                margin-top: 2px;
            }

            /* Header Action Buttons */
            .btn-add-food {
                background: #FBBF24;
                color: #78350F;
                font-weight: 700;
                font-size: 0.88rem;
                padding: 9px 20px;
                border-radius: 999px;
                border: none;
                box-shadow: 0 4px 14px rgba(251, 191, 36, 0.35);
                transition: all 0.2s ease;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                text-decoration: none;
                cursor: pointer;
            }
            .btn-add-food:hover {
                background: #F59E0B;
                color: #78350F;
                transform: translateY(-1px);
                box-shadow: 0 6px 18px rgba(245, 158, 11, 0.45);
            }
            .btn-back-dash {
                background: #FFFFFF;
                color: #475569;
                font-weight: 600;
                font-size: 0.88rem;
                padding: 9px 18px;
                border-radius: 999px;
                border: 1px solid #CBD5E1;
                transition: all 0.2s ease;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                text-decoration: none;
            }
            .btn-back-dash:hover {
                background: #F8FAFC;
                color: #1E293B;
                border-color: #94A3B8;
            }
            .btn-combo-set {
                background: linear-gradient(135deg, #8B5CF6, #EC4899);
                color: #FFFFFF;
                font-weight: 700;
                font-size: 0.88rem;
                padding: 9px 20px;
                border-radius: 999px;
                border: none;
                box-shadow: 0 4px 14px rgba(139, 92, 246, 0.35);
                transition: all 0.2s ease;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                text-decoration: none;
                cursor: pointer;
            }
            .btn-combo-set:hover {
                background: linear-gradient(135deg, #7C3AED, #DB2777);
                color: #FFFFFF;
                transform: translateY(-1px);
                box-shadow: 0 6px 18px rgba(124, 58, 237, 0.45);
            }

            /* Form Card (Left Column) */
            .adm-d-card-form {
                background: #FFFFFF;
                border-radius: 18px;
                border: 1px solid #EDE9FE;
                box-shadow: 0 4px 20px rgba(124, 58, 237, 0.05);
                overflow: hidden;
            }
            .adm-d-card-form-header {
                background: linear-gradient(135deg, #7C3AED 0%, #5B21B6 100%);
                color: #fff;
                padding: 16px 20px;
                font-weight: 800;
                font-size: 1.02rem;
                display: flex;
                align-items: center;
                justify-content: space-between;
            }
            .adm-d-card-form-body {
                padding: 22px 20px;
            }
            .adm-d-card-form .form-label {
                font-size: 0.83rem;
                font-weight: 700;
                color: #334155;
                margin-bottom: 6px;
            }
            .adm-d-card-form .form-control,
            .adm-d-card-form .form-select {
                border-radius: 10px;
                border: 1.5px solid #E2E8F0;
                font-size: 0.88rem;
                padding: 9px 12px;
                background: #FAFAFA;
                color: #1E1B4B;
                transition: all 0.2s ease;
            }
            .adm-d-card-form .form-control:focus,
            .adm-d-card-form .form-select:focus {
                border-color: #7C3AED;
                box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.12);
                background: #FFFFFF;
            }
            .btn-save-food {
                background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
                color: #fff;
                font-weight: 700;
                font-size: 0.92rem;
                padding: 12px;
                border-radius: 12px;
                border: none;
                box-shadow: 0 4px 16px rgba(124, 58, 237, 0.35);
                transition: all 0.2s ease;
                width: 100%;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                cursor: pointer;
            }
            .btn-save-food:hover {
                transform: translateY(-1px);
                box-shadow: 0 6px 22px rgba(124, 58, 237, 0.45);
                color: #fff;
            }

            /* List Card (Right Column) */
            .adm-d-card-list {
                background: #FFFFFF;
                border-radius: 18px;
                border: 1px solid #EDE9FE;
                box-shadow: 0 4px 20px rgba(124, 58, 237, 0.05);
                overflow: hidden;
            }
            .adm-d-card-list-header {
                padding: 16px 24px;
                border-bottom: 1px solid #F3E8FF;
                display: flex;
                align-items: center;
                justify-content: space-between;
                background: #FFFFFF;
            }
            .adm-d-card-list-title {
                font-weight: 800;
                font-size: 1.05rem;
                color: #1E1B4B;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .adm-d-list-search {
                position: relative;
                width: 220px;
            }
            .adm-d-list-search input {
                border-radius: 999px;
                border: 1.5px solid #E2E8F0;
                padding: 6px 14px 6px 34px;
                font-size: 0.82rem;
                width: 100%;
                outline: none;
                transition: border-color 0.2s;
            }
            .adm-d-list-search input:focus {
                border-color: #7C3AED;
            }
            .adm-d-list-search i {
                position: absolute;
                left: 12px;
                top: 50%;
                transform: translateY(-50%);
                color: #94A3B8;
                font-size: 0.85rem;
            }

            /* Table Design */
            .adm-d-table-wrapper {
                max-height: calc(100vh - 280px);
                overflow-y: auto;
            }
            .adm-d-table-wrapper::-webkit-scrollbar { width: 5px; height: 5px; }
            .adm-d-table-wrapper::-webkit-scrollbar-thumb { background: #DDD6FE; border-radius: 999px; }

            .adm-d-table {
                width: 100%;
                margin: 0;
                border-collapse: separate;
                border-spacing: 0;
            }
            .adm-d-table th {
                background: #F8F6FC;
                color: #64748B;
                font-size: 0.78rem;
                font-weight: 700;
                padding: 12px 18px;
                border-bottom: 2px solid #EDE9FE;
                text-transform: uppercase;
                letter-spacing: 0.3px;
                position: sticky;
                top: 0;
                z-index: 2;
            }
            .adm-d-table td {
                padding: 14px 18px;
                vertical-align: middle;
                border-bottom: 1px solid #F3E8FF;
                font-size: 0.88rem;
            }
            .adm-d-table tr:hover td {
                background: #FAF8FF;
            }
            .adm-d-food-img {
                width: 52px;
                height: 52px;
                aspect-ratio: 1 / 1;
                border-radius: 12px;
                object-fit: cover;
                object-position: center;
                border: 1px solid #EDE9FE;
                box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
                flex-shrink: 0;
            }
            .adm-d-food-title {
                font-weight: 700;
                color: #1E1B4B;
                font-size: 0.92rem;
            }
            .adm-d-food-desc {
                font-size: 0.78rem;
                color: #64748B;
            }
            .adm-d-price-sale {
                font-weight: 800;
                color: #EF4444;
                font-size: 0.95rem;
            }
            .adm-d-price-old {
                font-size: 0.78rem;
                color: #94A3B8;
                text-decoration: line-through;
            }
            .adm-d-discount-tag {
                background: #EF4444;
                color: #fff;
                font-size: 0.7rem;
                font-weight: 700;
                padding: 2px 7px;
                border-radius: 999px;
                display: inline-block;
                margin-left: 4px;
            }
            .btn-status-toggle {
                border-radius: 999px;
                padding: 5px 14px;
                font-size: 0.78rem;
                font-weight: 700;
                border: none;
                display: inline-flex;
                align-items: center;
                gap: 5px;
                text-decoration: none;
                transition: all 0.2s ease;
                cursor: pointer;
            }
            .btn-status-toggle.on {
                background: #10B981;
                color: #fff;
            }
            .btn-status-toggle.off {
                background: #94A3B8;
                color: #fff;
            }
            .btn-action-edit {
                width: 34px;
                height: 34px;
                border-radius: 50%;
                border: 1px solid #C4B5FD;
                background: #F5F3FF;
                color: #7C3AED;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                transition: all 0.2s ease;
                cursor: pointer;
            }
            .btn-action-edit:hover {
                background: #7C3AED;
                color: #fff;
            }
            .btn-action-del {
                width: 34px;
                height: 34px;
                border-radius: 50%;
                border: 1px solid #FCA5A5;
                background: #FEF2F2;
                color: #EF4444;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                transition: all 0.2s ease;
                text-decoration: none;
            }
            .btn-action-del:hover {
                background: #EF4444;
                color: #fff;
            }

            /* --- Footer --- */
            .adm-d-footer {
                background: #1E1B4B;
                color: rgba(255, 255, 255, 0.65);
                text-align: center;
                padding: 14px 20px;
                font-size: 0.8rem;
                margin-top: auto;
            }

            /* Modal Edit override */
            .adm-desktop-wrap .modal-content.rounded-4 {
                border-radius: 20px !important;
                overflow: hidden;
            }
            .adm-desktop-wrap .modal-header.bg-dark {
                background: linear-gradient(135deg, #7C3AED 0%, #5B21B6 100%) !important;
                border-radius: 20px 20px 0 0 !important;
                padding: 18px 24px !important;
            }
            .adm-desktop-wrap .modal-body.p-4 {
                padding: 24px !important;
            }
            .adm-desktop-wrap .modal-body .form-control,
            .adm-desktop-wrap .modal-body .form-select {
                border-radius: 10px;
                border: 1.5px solid #E2E8F0;
                font-size: 0.9rem;
                padding: 9px 14px;
                transition: border-color 0.2s ease;
            }
            .adm-desktop-wrap .modal-body .form-control:focus,
            .adm-desktop-wrap .modal-body .form-select:focus {
                border-color: #7C3AED;
                box-shadow: 0 0 0 3px rgba(124,58,237,0.12);
            }
            .adm-desktop-wrap .modal-footer .btn-primary-custom {
                background: linear-gradient(135deg, #7C3AED 0%, #6C2BD9 100%);
                border: none;
                border-radius: 12px;
                font-weight: 700;
                font-size: 0.9rem;
                padding: 10px 24px;
                color: #fff;
                box-shadow: 0 4px 14px rgba(124,58,237,0.3);
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .adm-desktop-wrap .modal-footer .btn-primary-custom:hover {
                transform: translateY(-1px);
                box-shadow: 0 6px 20px rgba(124,58,237,0.4);
            }
            .adm-desktop-wrap .modal-footer .btn-outline-secondary {
                border-radius: 12px;
                font-size: 0.9rem;
                padding: 10px 20px;
                color: #475569;
                border-color: #CBD5E1;
            }
        }
            .adm-desktop-wrap .navbar .nav-link {
                font-size: 0.9rem;
                padding: 6px 12px;
                border-radius: 8px;
                transition: background 0.2s ease, color 0.2s ease;
                font-weight: 500;
            }
            .adm-desktop-wrap .navbar .nav-link:hover { background: rgba(255,255,255,0.08); }
            .adm-desktop-wrap .navbar .nav-link.active {
                background: rgba(239,68,68,0.18) !important;
                color: #fca5a5 !important;
                font-weight: 700;
            }
            .adm-desktop-wrap .navbar .btn-outline-warning {
                font-size: 0.82rem;
                border-radius: 20px;
                padding: 6px 14px;
            }
            .adm-desktop-wrap .navbar .btn-outline-light {
                font-size: 0.82rem;
                border-radius: 20px;
                padding: 6px 14px;
            }

            /* --- Main container --- */
            .adm-desktop-wrap .main-content {
                max-width: 1400px !important;
                margin-left: auto !important;
                margin-right: auto !important;
                padding: 0 24px;
            }

            /* --- Page header row --- */
            .adm-desktop-wrap .main-content > .d-flex:first-child h3 {
                font-size: 1.5rem;
                font-weight: 800;
                color: #1e1b4b;
            }
            .adm-desktop-wrap .main-content > .d-flex:first-child small {
                font-size: 0.88rem;
                color: #64748b;
            }
            .adm-desktop-wrap .main-content > .d-flex:first-child .btn-warning {
                background: linear-gradient(135deg, #F59E0B, #FBBF24);
                border: none;
                font-size: 0.88rem;
                padding: 8px 18px;
                border-radius: 12px;
                font-weight: 700;
                box-shadow: 0 4px 14px rgba(245,158,11,0.3);
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .adm-desktop-wrap .main-content > .d-flex:first-child .btn-warning:hover {
                transform: translateY(-1px);
                box-shadow: 0 6px 18px rgba(245,158,11,0.4);
            }
            .adm-desktop-wrap .main-content > .d-flex:first-child .btn-outline-secondary {
                font-size: 0.88rem;
                padding: 8px 18px;
                border-radius: 12px;
                border-color: #CBD5E1;
                color: #475569;
                transition: all 0.15s ease;
            }
            .adm-desktop-wrap .main-content > .d-flex:first-child .btn-outline-secondary:hover {
                background: #F1F5F9;
            }

            /* --- Alert --- */
            .adm-desktop-wrap .alert-success {
                background: #ECFDF5;
                border-left: 4px solid #10B981 !important;
                border-radius: 12px !important;
                font-size: 0.9rem;
            }

            /* --- 2-column grid --- */
            .adm-desktop-wrap .row.g-4 > .col-lg-4 { flex: 0 0 auto; width: 33.333%; }
            .adm-desktop-wrap .row.g-4 > .col-lg-8 { flex: 0 0 auto; width: 66.666%; }

            /* ---- LEFT CARD: Add Food Form ---- */
            .adm-desktop-wrap .col-lg-4 .card {
                border-radius: 20px !important;
                border: 1px solid #EDE9FE !important;
                box-shadow: 0 4px 24px rgba(108,43,217,0.07) !important;
                transition: box-shadow 0.2s ease;
                overflow: hidden;
                position: sticky;
                top: 80px;
            }
            .adm-desktop-wrap .col-lg-4 .card:hover {
                box-shadow: 0 8px 32px rgba(108,43,217,0.12) !important;
            }
            .adm-desktop-wrap .col-lg-4 .card-header.bg-danger {
                background: linear-gradient(135deg, #EF4444 0%, #EC4899 100%) !important;
                border-radius: 20px 20px 0 0 !important;
                padding: 16px 20px !important;
                font-size: 1rem;
                font-weight: 800;
                letter-spacing: -0.2px;
            }
            .adm-desktop-wrap .col-lg-4 .card-body {
                padding: 24px 22px !important;
            }
            .adm-desktop-wrap .col-lg-4 .form-label {
                font-size: 0.82rem;
                font-weight: 700;
                color: #374151;
                margin-bottom: 6px;
            }
            .adm-desktop-wrap .col-lg-4 .form-control,
            .adm-desktop-wrap .col-lg-4 .form-select {
                border-radius: 10px;
                border: 1.5px solid #E2E8F0;
                font-size: 0.9rem;
                padding: 9px 14px;
                background: #FAFAFA;
                color: #1e1b4b;
                transition: border-color 0.2s ease, box-shadow 0.2s ease;
            }
            .adm-desktop-wrap .col-lg-4 .form-control:focus,
            .adm-desktop-wrap .col-lg-4 .form-select:focus {
                border-color: #EC4899;
                box-shadow: 0 0 0 3px rgba(236,72,153,0.12);
                background: #fff;
            }
            .adm-desktop-wrap .col-lg-4 .input-group-text {
                border-radius: 0 10px 10px 0;
                border: 1.5px solid #E2E8F0;
                border-left: none;
                background: #F1F5F9;
                color: #64748b;
                font-size: 0.88rem;
            }
            .adm-desktop-wrap .col-lg-4 .btn-primary-custom {
                background: linear-gradient(135deg, #EF4444 0%, #EC4899 100%);
                color: #fff;
                border: none;
                border-radius: 12px !important;
                font-size: 0.95rem;
                font-weight: 800;
                padding: 12px 0;
                box-shadow: 0 4px 14px rgba(236,72,153,0.32);
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .adm-desktop-wrap .col-lg-4 .btn-primary-custom:hover {
                transform: translateY(-2px);
                box-shadow: 0 6px 20px rgba(236,72,153,0.42);
            }

            /* ---- RIGHT CARD: Food List ---- */
            .adm-desktop-wrap .col-lg-8 .card {
                border-radius: 20px !important;
                border: 1px solid #EDE9FE !important;
                box-shadow: 0 4px 24px rgba(108,43,217,0.07) !important;
                overflow: hidden;
            }
            .adm-desktop-wrap .col-lg-8 .card-header {
                background: #fff !important;
                border-bottom: 1px solid #F3E8FF !important;
                padding: 18px 24px !important;
                border-radius: 20px 20px 0 0 !important;
            }
            .adm-desktop-wrap .col-lg-8 .card-header .fs-5 {
                font-size: 1.05rem !important;
                font-weight: 800;
                color: #1e1b4b;
            }
            .adm-desktop-wrap .col-lg-8 .card-body { padding: 0 !important; }

            /* --- Table overrides --- */
            .adm-desktop-wrap .table {
                font-family: 'Prompt', sans-serif;
                font-size: 0.88rem;
                margin: 0;
            }
            .adm-desktop-wrap .table thead.table-light th {
                background: #F8F6FC !important;
                color: #64748b;
                font-size: 0.8rem;
                font-weight: 700;
                padding: 14px 16px;
                border-bottom: 2px solid #EDE9FE;
                white-space: nowrap;
                letter-spacing: 0.2px;
                text-transform: uppercase;
            }
            .adm-desktop-wrap .table tbody tr {
                border-bottom: 1px solid #F3E8FF;
                transition: background 0.15s ease;
            }
            .adm-desktop-wrap .table tbody tr:hover {
                background: #FAF8FF !important;
                transform: none;
            }
            .adm-desktop-wrap .table tbody tr:last-child { border-bottom: none; }
            .adm-desktop-wrap .table td {
                padding: 14px 16px;
                vertical-align: middle;
                border-bottom: none;
            }
            .adm-desktop-wrap .table td.ps-4 { padding-left: 20px !important; }
            .adm-desktop-wrap .table td .fw-bold.text-dark {
                font-size: 0.92rem;
                font-weight: 700;
                color: #1e1b4b !important;
                margin-bottom: 2px;
            }
            .adm-desktop-wrap .table td .text-muted.text-decoration-line-through { font-size: 0.8rem; }
            .adm-desktop-wrap .table td .fw-bold.text-danger.font-monospace {
                font-size: 1.05rem;
                font-weight: 800;
                color: #EF4444 !important;
            }
            .adm-desktop-wrap .table td small.text-muted {
                font-size: 0.78rem;
                color: #94a3b8 !important;
                line-height: 1.4;
                display: -webkit-box;
                -webkit-line-clamp: 2;
                -webkit-box-orient: vertical;
                overflow: hidden;
            }

            /* Food image in table */
            .adm-desktop-wrap .table td img.rounded-3 {
                width: 58px !important;
                height: 58px !important;
                object-fit: cover;
                border-radius: 14px !important;
                box-shadow: 0 2px 10px rgba(0,0,0,0.1);
                border: 2px solid #EDE9FE;
                transition: transform 0.2s ease;
            }
            .adm-desktop-wrap .table tr:hover td img.rounded-3 { transform: scale(1.05); }

            /* Category badge */
            .adm-desktop-wrap .table td .badge {
                font-size: 0.72rem !important;
                font-weight: 700;
                padding: 4px 10px !important;
                border-radius: 20px !important;
                margin-bottom: 4px;
            }

            /* Discount badge */
            .adm-desktop-wrap .table td .badge.bg-danger.rounded-pill {
                font-size: 0.7rem !important;
                padding: 3px 8px !important;
            }

            /* Toggle status button */
            .adm-desktop-wrap .table td .btn-success.rounded-pill,
            .adm-desktop-wrap .table td .btn-secondary.rounded-pill {
                font-size: 0.8rem !important;
                padding: 6px 14px !important;
                border-radius: 20px !important;
                font-weight: 700;
                min-width: 110px;
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .adm-desktop-wrap .table td .btn-success.rounded-pill {
                background: linear-gradient(135deg, #10B981, #059669) !important;
                border: none !important;
                box-shadow: 0 2px 8px rgba(16,185,129,0.3);
            }
            .adm-desktop-wrap .table td .btn-success.rounded-pill:hover {
                transform: translateY(-1px);
                box-shadow: 0 4px 12px rgba(16,185,129,0.4);
            }
            .adm-desktop-wrap .table td .btn-secondary.rounded-pill {
                background: #64748b !important;
                border: none !important;
            }

            /* Edit / Delete action buttons */
            .adm-desktop-wrap .table td .btn-outline-primary.rounded-circle {
                width: 36px; height: 36px;
                padding: 0 !important;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                border-radius: 50% !important;
                border: 1.5px solid #3B82F6;
                color: #3B82F6;
                background: #EFF6FF;
                font-size: 0.82rem;
                transition: all 0.15s ease;
            }
            .adm-desktop-wrap .table td .btn-outline-primary.rounded-circle:hover {
                background: #3B82F6;
                color: #fff;
                transform: scale(1.1);
            }
            .adm-desktop-wrap .table td .btn-outline-danger.rounded-circle {
                width: 36px; height: 36px;
                padding: 0 !important;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                border-radius: 50% !important;
                border: 1.5px solid #EF4444;
                color: #EF4444;
                background: #FEF2F2;
                font-size: 0.82rem;
                transition: all 0.15s ease;
            }
            .adm-desktop-wrap .table td .btn-outline-danger.rounded-circle:hover {
                background: #EF4444;
                color: #fff;
                transform: scale(1.1);
            }

            /* Disabled/closed row */
            .adm-desktop-wrap .table tbody tr.bg-light.opacity-75 td img.rounded-3 { filter: grayscale(60%); opacity: 0.75; }
            .adm-desktop-wrap .table tbody tr.bg-light.opacity-75 td .fw-bold.text-dark { opacity: 0.6; }

            /* Empty state */
            .adm-desktop-wrap .table td[colspan="5"] {
                padding: 60px 20px !important;
                color: #94a3b8;
            }
            .adm-desktop-wrap .table td[colspan="5"] .bi-inbox { color: #CBD5E1; }

            /* Scrollable list area */
            .adm-desktop-wrap .col-lg-8 .table-responsive {
                max-height: calc(100vh - 230px);
                overflow-y: auto;
                overflow-x: auto;
            }
            .adm-desktop-wrap .col-lg-8 .table-responsive::-webkit-scrollbar { width: 5px; height: 5px; }
            .adm-desktop-wrap .col-lg-8 .table-responsive::-webkit-scrollbar-thumb { background: #DDD6FE; border-radius: 999px; }
            .adm-desktop-wrap .col-lg-8 .table-responsive::-webkit-scrollbar-track { background: transparent; }

            /* Sticky table header inside scroll */
            .adm-desktop-wrap .col-lg-8 .table thead.table-light th { position: sticky; top: 0; z-index: 2; }

            /* Edit Modal override */
            .adm-desktop-wrap .modal-content.rounded-4 {
                border-radius: 20px !important;
                overflow: hidden;
            }
            .adm-desktop-wrap .modal-header.bg-dark {
                background: linear-gradient(135deg, #1e1b4b 0%, #312e81 100%) !important;
                border-radius: 20px 20px 0 0 !important;
                padding: 18px 24px !important;
            }
            .adm-desktop-wrap .modal-body.p-4 {
                padding: 24px !important;
            }
            .adm-desktop-wrap .modal-body .form-control,
            .adm-desktop-wrap .modal-body .form-select {
                border-radius: 10px;
                border: 1.5px solid #E2E8F0;
                font-size: 0.9rem;
                padding: 9px 14px;
                transition: border-color 0.2s ease;
            }
            .adm-desktop-wrap .modal-body .form-control:focus,
            .adm-desktop-wrap .modal-body .form-select:focus {
                border-color: #7C3AED;
                box-shadow: 0 0 0 3px rgba(124,58,237,0.12);
            }
            .adm-desktop-wrap .modal-footer .btn-primary-custom {
                background: linear-gradient(135deg, #7C3AED 0%, #6C2BD9 100%);
                border: none;
                border-radius: 12px;
                font-weight: 700;
                font-size: 0.9rem;
                padding: 10px 24px;
                color: #fff;
                box-shadow: 0 4px 14px rgba(124,58,237,0.3);
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .adm-desktop-wrap .modal-footer .btn-primary-custom:hover {
                transform: translateY(-1px);
                box-shadow: 0 6px 20px rgba(124,58,237,0.4);
            }
            .adm-desktop-wrap .modal-footer .btn-outline-secondary {
                border-radius: 12px;
                font-size: 0.9rem;
                padding: 10px 20px;
                color: #475569;
                border-color: #CBD5E1;
            }

            /* my-5 override for desktop spacing */
            .adm-desktop-wrap .my-5 { margin-top: 36px !important; margin-bottom: 36px !important; }
        }
    </style>
</head>
<body class="bg-light">

    <!-- ============================================================
         DESKTOP UI (>= 768px) — REDESIGNED TWOFOOD ADMIN FOODS
         ============================================================ -->
    <div class="adm-desktop-wrap">
        <!-- 1. TOP NAVBAR -->
        <header class="adm-d-navbar">
            <div class="adm-d-nav-container">
                <div class="adm-d-nav-left">
                    <a href="admin_dashboard.php" class="adm-d-brand">
                        <span class="adm-d-brand-logo">🍔</span>
                        <span class="adm-d-brand-text">TwoFood <span class="adm-d-brand-badge">Admin</span></span>
                    </a>
                </div>
                <div class="adm-d-nav-center">
                    <div class="adm-d-search-box">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" id="headerFoodSearchInput" placeholder="ค้นหาเมนู, หมวดหมู่, หรือรหัสสินค้า..." class="adm-d-search-input">
                    </div>
                </div>
                <div class="adm-d-nav-right">
                    <div id="admin-notif-wrap">
                    <button class="adm-d-notif-btn" id="admin-notif-btn" onclick="toggleAdminNotifCenter()" title="การแจ้งเตือน">
                        <i class="bi bi-bell-fill"></i>
                        <span class="adm-d-notif-badge" id="admin-notif-count-badge"></span>
                    </button>
                    <div id="admin-notif-dropdown">
                        <div class="admin-notif-dropdown-header">
                            <h6 class="admin-notif-dropdown-title"><i class="bi bi-bell-fill" style="color:#7C3AED;"></i> การแจ้งเตือน</h6>
                            <button class="admin-notif-clear-btn" onclick="clearAdminNotifHistory()">ล้างทั้งหมด</button>
                        </div>
                        <div id="admin-notif-list">
                            <div id="admin-notif-empty" style="text-align:center;padding:32px 20px;color:#94a3b8;font-size:0.85rem;">
                                <i class="bi bi-bell-slash" style="font-size:1.8rem;display:block;margin-bottom:8px;opacity:0.4;"></i>
                                ยังไม่มีการแจ้งเตือน
                            </div>
                        </div>
                        <div class="admin-notif-dropdown-footer">
                            <a href="admin_orders.php" class="admin-notif-view-all">ดูออเดอร์ทั้งหมด &rarr;</a>
                        </div>
                    </div>
                </div>
                    <div class="adm-d-profile-dropdown">
                        <div class="adm-d-avatar">
                            <?= mb_substr($_SESSION['fullname'] ?? 'แ', 0, 1, 'UTF-8'); ?>
                        </div>
                        <div class="adm-d-user-info">
                            <span class="adm-d-user-name"><?= htmlspecialchars($_SESSION['fullname'] ?? 'แอดมิน'); ?></span>
                            <span class="adm-d-user-role">ผู้ดูแลระบบ</span>
                        </div>
                        <i class="bi bi-chevron-down adm-d-drop-icon"></i>
                    </div>
                </div>
            </div>
        </header>

        <!-- LAYOUT CONTAINER (SIDEBAR + MAIN CONTENT) -->
        <div class="adm-d-layout">
            <!-- 2. SIDEBAR -->
            <aside class="adm-d-sidebar">
                <ul class="adm-d-sidebar-menu">
                    <li class="adm-d-menu-item">
                        <a href="admin_dashboard.php">
                            <i class="bi bi-house-door-fill"></i>
                            <span>หน้าหลัก</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="index.php" target="_blank" style="color: #7c3aed; font-weight: 600;">
                            <i class="bi bi-shop-window" style="color: #7c3aed;"></i>
                            <span>ไปดูหน้าร้าน</span>
                            <i class="bi bi-box-arrow-up-right ms-auto small text-muted"></i>
                        </a>
                    </li>
                    <li class="adm-d-menu-item active">
                        <a href="admin_foods.php">
                            <i class="bi bi-shop"></i>
                            <span>จัดการเมนูอาหาร</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_combo.php">
                            <i class="bi bi-gift-fill"></i>
                            <span>จัดเซ็ตสุดคุ้ม</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_orders.php" target="_blank">
                            <i class="bi bi-box-arrow-up-right" style="color:#f59e0b;"></i>
                            <span>ระบบออเดอร์แม่ค้า</span>
                            <span class="badge bg-warning text-dark rounded-pill ms-auto fw-bold" style="font-size:0.65rem;">แม่ค้า</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_inbox.php">
                            <i class="bi bi-chat-dots-fill" style="color:#8b5cf6;"></i>
                            <span>กล่องข้อความลูกค้า</span>
                            <span class="chat-unread-dot admin-inbox-badge badge bg-danger rounded-pill ms-auto fw-bold" style="display:none; font-size:0.65rem;">0</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_students.php">
                            <i class="bi bi-people-fill"></i>
                            <span>จัดการผู้ใช้</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_finance.php">
                            <i class="bi bi-bar-chart-line-fill"></i>
                            <span>รายงานและสถิติ</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="javascript:void(0);" class="adm-sidebar-notif-btn" onclick="toggleAdminNotifCenter(event);">
                            <i class="bi bi-bell-fill"></i>
                            <span>แจ้งเตือน</span>
                            <span class="adm-d-menu-badge"></span>
                        </a>
                    </li>
                </ul>
            </aside>

            <!-- Main Content Area Right -->
            <div class="adm-d-main-wrapper">
                <main class="adm-d-main-content">
                    
                    <!-- Top Page Title Header Box -->
                    <div class="adm-d-header-card">
                        <div class="adm-d-header-left">
                            <div class="adm-d-header-icon">
                                <i class="bi bi-shop"></i>
                            </div>
                            <div>
                                <h3 class="adm-d-header-title">จัดการเมนูอาหาร &amp; ราคาโปรโมชั่นส่วนลด</h3>
                                <div class="adm-d-header-sub">เพิ่ม / แก้ไขรายการอาหาร กำหนดราคาโปรโมชั่น และจัดการเมนูในร้านของคุณ</div>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <a href="admin_addons.php" class="btn btn-warning rounded-pill px-3 py-2 fw-bold text-dark shadow-sm d-flex align-items-center gap-1" style="font-size:0.85rem; text-decoration:none;">
                                <i class="bi bi-plus-circle-fill"></i> ตัวเลือกเสริม (Add-on)
                            </a>
                            <a href="admin_combo.php" class="btn-combo-set">
                                <i class="bi bi-gift-fill"></i> จัดเซ็ตสุดคุ้ม
                            </a>
                            <a href="#addFoodFormCard" class="btn-add-food">
                                <i class="bi bi-plus-lg"></i> เพิ่มเมนูอาหาร
                            </a>
                            <a href="admin_dashboard.php" class="btn-back-dash">
                                <i class="bi bi-arrow-left"></i> กลับ Dashboard
                            </a>
                        </div>
                    </div>

                    <?php if (!empty($_SESSION['flash_error'])): ?>
                        <div class="alert alert-danger border-0 shadow-sm rounded-3 py-2 px-3 mb-4 d-flex align-items-center gap-2">
                            <i class="bi bi-exclamation-triangle-fill text-danger fs-5"></i>
                            <div><?= htmlspecialchars($_SESSION['flash_error']); ?></div>
                        </div>
                        <?php unset($_SESSION['flash_error']); ?>
                    <?php endif; ?>

                    <?php if (isset($_GET['msg'])): ?>
                        <div class="alert alert-success border-0 shadow-sm rounded-3 py-2 px-3 mb-4 d-flex align-items-center gap-2">
                            <i class="bi bi-check-circle-fill text-success fs-5"></i>
                            <div>
                                <?php if ($_GET['msg'] === 'added'): ?>
                                    บันทึกเพิ่มเมนูอาหารใหม่เรียบร้อยแล้ว!
                                <?php elseif ($_GET['msg'] === 'updated'): ?>
                                    อัปเดตข้อมูลเมนูอาหารและราคาเรียบร้อยแล้ว!
                                <?php elseif ($_GET['msg'] === 'deleted'): ?>
                                    ลบเมนูอาหารออกจากระบบเรียบร้อยแล้ว!
                                <?php elseif ($_GET['msg'] === 'toggled'): ?>
                                    สลับสถานะเปิด/ปิด ขายอาหารเรียบร้อยแล้ว!
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- 2 Column Layout Grid -->
                    <div class="row g-4">
                        
                        <!-- Left Column: Form Add Food -->
                        <div class="col-lg-4" id="addFoodFormCard">
                            <div class="adm-d-card-form">
                                <div class="adm-d-card-form-header">
                                    <span><i class="bi bi-stars me-2"></i> เพิ่มเมนูอาหารใหม่</span>
                                    <i class="bi bi-sparkles opacity-75"></i>
                                </div>
                                <div class="adm-d-card-form-body">
                                    <form action="admin_foods.php" method="POST" enctype="multipart/form-data">
                                        <?= csrf_field(); ?>
                                        <input type="hidden" name="action" value="add">
                                        
                                        <div class="mb-3">
                                            <label class="form-label">ชื่อเมนูอาหาร <span class="text-danger">*</span></label>
                                            <input type="text" name="food_name" class="form-control" placeholder="เช่น ข้าวกะเพราหมูกรอบ ไข่ดาว" required>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label">รายละเอียด / คำอธิบาย</label>
                                            <textarea name="description" class="form-control" rows="2" placeholder="เช่น ผัดเผ็ดใบยงย, เสิร์ฟพร้อมน้ำซุปร้อนๆ"></textarea>
                                        </div>

                                        <div class="row g-2 mb-3">
                                            <div class="col-6">
                                                <label class="form-label">ราคาขายจริง <span class="text-danger">*</span></label>
                                                <div class="input-group">
                                                    <input type="number" step="0.01" name="price" class="form-control" placeholder="70.00" required>
                                                    <span class="input-group-text bg-light text-muted" style="border-radius: 0 10px 10px 0;">฿</span>
                                                </div>
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label">ราคาปกติ (ขีดฆ่า)</label>
                                                <div class="input-group">
                                                    <input type="number" step="0.01" name="original_price" class="form-control" placeholder="100.00">
                                                    <span class="input-group-text bg-light text-muted" style="border-radius: 0 10px 10px 0;">฿</span>
                                                </div>
                                                <small class="text-muted d-block mt-1" style="font-size: 0.7rem;">* เช่น 100 เหลือ 70</small>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label">หมวดหมู่อาหาร <span class="text-danger">*</span></label>
                                            <select name="category" class="form-select">
                                                <option value="main">🍳 อาหารตามสั่ง / ข้าวราด</option>
                                                <option value="noodle">🍜 ก๋วยเตี๋ยว / เส้น</option>
                                                <option value="set">🎁 เซ็ตสุดคุ้ม</option>
                                                <option value="snack">🍟 สแน็ค / ทานเล่น</option>
                                                <option value="drink">🥤 น้ำ / เครื่องดื่ม</option>
                                                <option value="dessert">🧁 ของหวาน</option>
                                            </select>
                                        </div>

                                        <div class="mb-4">
                                            <label class="form-label">รูปภาพประกอบเมนู</label>
                                            <input type="file" name="image" class="form-control" accept="image/*" onchange="previewFood(event)">
                                            <img id="foodPreview" class="img-fluid rounded-3 mt-3 shadow-sm d-none" style="max-height: 140px; width: 100%; object-fit: cover;">
                                        </div>

                                        <button type="submit" class="btn-save-food">
                                            <i class="bi bi-box-arrow-in-down me-1"></i> บันทึกเมนูอาหารใหม่
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <!-- Right Column: Food List Table -->
                        <div class="col-lg-8">
                            <div class="adm-d-card-list">
                                <div class="adm-d-card-list-header">
                                    <div class="adm-d-card-list-title">
                                        <i class="bi bi-list-task text-purple fs-5"></i>
                                        <span>รายการเมนูทั้งหมด (<?= count($foods); ?> รายการ)</span>
                                    </div>
                                    <div class="adm-d-list-search">
                                        <i class="bi bi-search"></i>
                                        <input type="text" id="desktopFoodSearchInput" placeholder="ค้นหาเมนู...">
                                    </div>
                                </div>
                                <div class="adm-d-table-wrapper">
                                    <table class="adm-d-table">
                                        <thead>
                                            <tr>
                                                <th style="width: 70px;">รูปภาพ</th>
                                                <th>ชื่อเมนู &amp; รายละเอียด</th>
                                                <th>ราคาขาย / ปกติ</th>
                                                <th class="text-center">สถานะหน้าร้าน</th>
                                                <th class="text-center">จัดการ</th>
                                            </tr>
                                        </thead>
                                        <tbody id="desktopFoodTableBody">
                                            <?php if (count($foods) > 0): ?>
                                                <?php foreach ($foods as $food): 
                                                    $is_on = ($food['is_available'] ?? 1) == 1;
                                                    $has_discount = !empty($food['original_price']) && (float)$food['original_price'] > (float)$food['price'];
                                                ?>
                                                    <tr class="<?= $is_on ? '' : 'opacity-75'; ?>">
                                                        <td>
                                                            <img src="<?= !empty($food['image']) ? (str_starts_with($food['image'], 'http') ? htmlspecialchars($food['image']) : 'uploads/' . htmlspecialchars($food['image'])) : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop'; ?>" 
                                                                 class="adm-d-food-img" alt="food"
                                                                 onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                                                        </td>
                                                        <td>
                                                            <div class="adm-d-food-title"><?= htmlspecialchars($food['food_name']); ?></div>
                                                            <?php
                                                            $catInfo = [
                                                                'main'    => ['🍳 อาหารตามสั่ง', 'bg-warning-subtle text-dark'],
                                                                'noodle'  => ['🍜 ก๋วยเตี๋ยว', 'bg-danger-subtle text-dark'],
                                                                'set'     => ['🎁 เซ็ตสุดคุ้ม', 'bg-purple-subtle text-dark'],
                                                                'snack'   => ['🍟 ทานเล่น', 'bg-secondary-subtle text-dark'],
                                                                'drink'   => ['🥤 เครื่องดื่ม', 'bg-info-subtle text-dark'],
                                                                'dessert' => ['🧁 ของหวาน', 'bg-pink-subtle text-dark'],
                                                            ];
                                                            $cat = $food['category'] ?? 'main';
                                                            [$catLabel, $catClass] = $catInfo[$cat] ?? ['🍳 อาหารตามสั่ง', 'bg-warning-subtle text-dark'];
                                                            ?>
                                                            <span class="badge <?= $catClass ?> border px-2 py-1 rounded-pill small mt-1"><?= $catLabel ?></span>
                                                            <div class="adm-d-food-desc mt-1"><?= htmlspecialchars($food['description'] ?? ''); ?></div>
                                                        </td>
                                                        <td>
                                                            <div class="adm-d-price-sale"><?= number_format($food['price'], 2); ?> ฿</div>
                                                            <?php if ($has_discount): 
                                                                $disc_val = (float)$food['original_price'] - (float)$food['price'];
                                                                $disc_pct = round(($disc_val / (float)$food['original_price']) * 100);
                                                            ?>
                                                                <div class="adm-d-price-old">
                                                                    <?= number_format($food['original_price'], 2); ?> ฿
                                                                    <span class="adm-d-discount-tag">ลด <?= $disc_pct ?>%</span>
                                                                </div>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-center">
                                                            <a href="javascript:void(0)" 
                                                               class="btn-status-toggle <?= $is_on ? 'on' : 'off'; ?>"
                                                               id="toggle-btn-desktop-<?= $food['food_id']; ?>"
                                                               onclick="toggleFoodStatus(event, <?= $food['food_id']; ?>)">
                                                                <i class="bi <?= $is_on ? 'bi-check-circle-fill' : 'bi-eye-slash-fill'; ?>"></i>
                                                                <span><?= $is_on ? 'เปิดขาย' : 'ปิดขาย'; ?></span>
                                                            </a>
                                                        </td>
                                                        <td class="text-center">
                                                            <div class="d-flex align-items-center justify-content-center gap-1">
                                                                <button type="button" 
                                                                        class="btn-action-edit" 
                                                                        title="แก้ไขเมนู"
                                                                        onclick='openEditModal(<?= json_encode($food, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                                                    <i class="bi bi-pencil-fill"></i>
                                                                </button>
                                                                <form method="POST" action="admin_foods.php" style="display:inline;" onsubmit="return confirm('ยืนยันว่าต้องการลบเมนูนี้ออกจากระบบถาวร?');">
                                                                    <?= csrf_field(); ?>
                                                                    <input type="hidden" name="action" value="delete">
                                                                    <input type="hidden" name="food_id" value="<?= $food['food_id']; ?>">
                                                                    <button type="submit" class="btn-action-del border-0" title="ลบรายการ">
                                                                        <i class="bi bi-trash-fill"></i>
                                                                    </button>
                                                                </form>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="5" class="text-center py-5 text-muted">
                                                        <i class="bi bi-inbox fs-1 d-block mb-2 text-secondary"></i>
                                                        ยังไม่มีรายการอาหารในระบบ
                                                    </td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                    </div>
                </main>

                <!-- Footer -->
                <footer class="adm-d-footer">
                    © 2026 TwoFood Admin. All rights reserved.
                </footer>
            </div>
        </div>

        <!-- Modal แก้ไขเมนูอาหาร & ตั้งราคาโปรโมชั่นส่วนลด -->
        <div class="modal fade" id="editFoodModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content rounded-4 border-0 shadow-lg">
                    <div class="modal-header bg-dark text-white py-3 px-4 rounded-top-4 border-0">
                        <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square text-warning me-2"></i> แก้ไขเมนู &amp; กำหนดส่วนลดราคา</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <form action="admin_foods.php" method="POST" enctype="multipart/form-data">
                        <div class="modal-body p-4">
                            <?= csrf_field(); ?>
                            <input type="hidden" name="action" value="edit">
                            <input type="hidden" name="food_id" id="edit_food_id">

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">ชื่อเมนูอาหาร <span class="text-danger">*</span></label>
                                <input type="text" name="food_name" id="edit_food_name" class="form-control" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">รายละเอียด / คำอธิบาย</label>
                                <textarea name="description" id="edit_description" class="form-control" rows="2"></textarea>
                            </div>

                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label fw-semibold text-dark small">ราคาขายจริง <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <input type="number" step="0.01" name="price" id="edit_price" class="form-control" placeholder="70.00" required>
                                        <span class="input-group-text bg-light text-muted">฿</span>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold text-dark small">ราคาปกติ (ขีดฆ่า)</label>
                                    <div class="input-group">
                                        <input type="number" step="0.01" name="original_price" id="edit_original_price" class="form-control" placeholder="100.00">
                                        <span class="input-group-text bg-light text-muted">฿</span>
                                    </div>
                                    <small class="text-muted d-block mt-1" style="font-size:0.7rem;">* เช่น จากปกติ 100 เหลือ 70</small>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">หมวดหมู่อาหาร</label>
                                <select name="category" id="edit_category" class="form-select">
                                    <option value="main">🍚 ของคาว / อาหารหลัก</option>
                                    <option value="drink">🥤 น้ำ / เครื่องดื่ม</option>
                                    <option value="dessert">🧁 ของหวาน</option>
                                    <option value="snack">🍟 สแน็ค / ทานเล่น</option>
                                    <option value="set">🎁 เซ็ตสุดคุ้ม</option>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">เปลี่ยนรูปภาพประกอบ (เว้นว่างไว้หากไม่เปลี่ยน)</label>
                                <input type="file" name="image" class="form-control" accept="image/*">
                            </div>
                        </div>
                        <div class="modal-footer border-0 p-4 pt-0">
                            <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">ยกเลิก</button>
                            <button type="submit" class="btn btn-primary-custom rounded-pill px-4 fw-bold">บันทึกการเปลี่ยนแปลง</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

    </div><!-- /adm-desktop-wrap -->

    <!-- ============================================================
         MOBILE UI (<= 767px) — REDESIGNED TO MATCH REFERENCE MOCKUP
         ============================================================ -->
    <div class="adm-mobile-wrap" style="display:none;">

        <!-- Offcanvas Sidebar Menu (Dark Navy Mobile Sidebar) -->
        <div class="offcanvas offcanvas-start" tabindex="-1" id="adminSidebarOffcanvas" aria-labelledby="adminSidebarOffcanvasLabel">
            <div class="offcanvas-header">
                <h5 class="offcanvas-title" id="adminSidebarOffcanvasLabel">
                    🍔 Two<span>Food Admin</span>
                </h5>
                <button type="button" class="btn-close btn-close-white shadow-none" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body">
                <nav class="adm-m-menu-list">
                    <a href="admin_dashboard.php" class="adm-m-menu-item">
                        <i class="bi bi-speedometer2"></i>
                        <span>Dashboard</span>
                    </a>
                    <a href="admin_foods.php" class="adm-m-menu-item active">
                        <i class="bi bi-card-list"></i>
                        <span>จัดการเมนูอาหาร</span>
                    </a>
                    <a href="admin_combo.php" class="adm-m-menu-item">
                        <i class="bi bi-gift-fill"></i>
                        <span>เซ็ตสุดคุ้ม</span>
                    </a>
                    <a href="admin_students.php" class="adm-m-menu-item">
                        <i class="bi bi-people-fill"></i>
                        <span>รายชื่อสมาชิก</span>
                    </a>
                    <a href="admin_reviews.php" class="adm-m-menu-item">
                        <i class="bi bi-star-fill"></i>
                        <span>รีวิวจากลูกค้า</span>
                    </a>
                </nav>
            </div>
        </div>

        <!-- Mobile Header -->
        <header class="adm-m-header">
            <div class="header-left">
                <button class="btn-hamburger" type="button" data-bs-toggle="offcanvas" data-bs-target="#adminSidebarOffcanvas">
                    <i class="bi bi-list"></i>
                </button>
                <a href="admin_dashboard.php" class="brand-link">
                    <span style="font-size:1.4rem;">🍔</span>
                    <span class="brand-text">Two<span>Food Admin</span></span>
                </a>
            </div>
            <div class="header-right" style="position: relative; display: flex; align-items: center; gap: 8px;">
                <a href="index.php" target="_blank" class="btn btn-warning rounded-pill py-1 px-2 d-flex align-items-center gap-1 shadow-sm text-decoration-none fw-bold" style="font-size: 0.72rem; color: #1e1b4b; white-space: nowrap;">
                    <i class="bi bi-shop-window"></i>
                    <span>หน้าร้าน</span>
                </a>
                <button type="button" class="btn-bell-wrap border-0 bg-transparent" id="mobileBellBtn" title="ออเดอร์" style="cursor: pointer;">
                    <i class="bi bi-bell-fill"></i>
                    <span class="bell-badge" id="mobileBellBadge" style="display: none;">0</span>
                </button>
                <div class="btn-avatar">
                    <?= mb_substr($_SESSION['fullname'] ?? 'ก', 0, 1, 'UTF-8'); ?>
                </div>

                <!-- Notification Dropdown Panel for Mobile -->
                <div class="mobile-notif-dropdown" id="mobileNotifDropdown">
                    <div class="mobile-notif-header">
                        <h6 class="mobile-notif-title">
                            <i class="bi bi-bell-fill text-warning"></i> การแจ้งเตือน
                        </h6>
                        <span class="mobile-notif-tag">ออเดอร์ใหม่</span>
                    </div>
                    <div class="mobile-notif-body" id="mobileNotifBody">
                        <div class="text-center py-4 text-muted" style="font-size: 0.85rem;">
                            <i class="bi bi-arrow-repeat spin d-block mb-1" style="font-size: 1.2rem;"></i>
                            กำลังโหลดข้อมูล...
                        </div>
                    </div>
                    <div class="mobile-notif-footer">
                        <a href="admin_orders.php" class="mobile-notif-btn-all">
                            ดูออเดอร์ทั้งหมด <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Mobile Content -->
        <div class="adm-m-main">

            <!-- Title Block & 3 Action Buttons -->
            <div class="adm-m-title-card">
                <div class="adm-m-title-top">
                    <div class="adm-m-title-icon">
                        <i class="bi bi-list-task"></i>
                    </div>
                    <div class="adm-m-title-text">
                        <h2>จัดการเมนูอาหาร &amp; ราคาโปรโมชั่นส่วนลด</h2>
                        <p>เพิ่ม/แก้ไขรายการอาหาร กำหนดราคาปกติ (ตัวอย่าง) และราคาโปรโมชั่นหน้าร้าน</p>
                    </div>
                </div>
                <div class="adm-m-btn-group">
                    <a href="admin_dashboard.php" class="adm-m-btn-action white">
                        <i class="bi bi-arrow-left"></i> กลับ Dashboard
                    </a>
                    <a href="admin_combo.php" class="adm-m-btn-action dark">
                        <i class="bi bi-gift-fill"></i> เซ็ตสุดคุ้ม
                    </a>
                    <a href="admin_combo.php" class="adm-m-btn-action yellow">
                        <i class="bi bi-gift-fill"></i> จัดเซ็ตสุดคุ้ม (จับคู่ลดราคา)
                    </a>
                </div>
            </div>

            <?php if (!empty($_SESSION['flash_error'])): ?>
                <div class="alert alert-danger border-0 shadow-sm rounded-3 py-2 px-3 mb-3 d-flex align-items-center gap-2" style="font-size:0.85rem;">
                    <i class="bi bi-exclamation-triangle-fill text-danger"></i>
                    <div><?= htmlspecialchars($_SESSION['flash_error']); ?></div>
                </div>
                <?php unset($_SESSION['flash_error']); ?>
            <?php endif; ?>

            <!-- Add Food Form Card -->
            <div class="adm-m-form-card">
                <div class="adm-m-form-header">
                    <i class="bi bi-plus-circle-fill"></i> เพิ่มเมนูอาหารใหม่
                </div>
                <div class="adm-m-form-body">
                    <form action="admin_foods.php" method="POST" enctype="multipart/form-data">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="action" value="add">

                        <div class="adm-m-form-group">
                            <label>ชื่อเมนูอาหาร <span class="text-danger">*</span></label>
                            <input type="text" name="food_name" class="form-control" placeholder="เช่น ข้าวกะเพราหมูกรอบ ไข่ดาว" required>
                        </div>

                        <div class="adm-m-form-group">
                            <label>รายละเอียด / คำอธิบาย</label>
                            <textarea name="description" class="form-control" rows="2" placeholder="เช่น เผ็ดน้อย, เสิร์ฟพร้อมน้ำซุปร้อนๆหรือผัก"></textarea>
                        </div>

                        <div class="row g-2">
                            <div class="col-6">
                                <div class="adm-m-form-group">
                                    <label>ราคาขายจริง <span class="text-danger">*</span></label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" step="0.01" name="price" class="form-control" placeholder="70.00" required>
                                        <span class="input-group-text bg-light text-muted">฿</span>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="adm-m-form-group">
                                    <label>ราคาปกติ (ผู้ต้นทุน)</label>
                                    <div class="input-group input-group-sm">
                                        <input type="number" step="0.01" name="original_price" class="form-control" placeholder="100.00">
                                        <span class="input-group-text bg-light text-muted">฿</span>
                                    </div>
                                    <small class="text-muted d-block mt-1" style="font-size:0.65rem;">* เช่น 100 เหลือ 70</small>
                                </div>
                            </div>
                        </div>

                        <div class="adm-m-form-group">
                            <label>หมวดหมู่อาหาร <span class="text-danger">*</span></label>
                            <select name="category" class="form-select">
                                <option value="main">🍚 ของคาว / อาหารหลัก</option>
                                <option value="drink">🥤 น้ำ / เครื่องดื่ม</option>
                                <option value="dessert">🧁 ของหวาน</option>
                                <option value="snack">🍟 สแน็ค / ทานเล่น</option>
                                <option value="set">🎁 เซ็ตสุดคุ้ม</option>
                            </select>
                        </div>

                        <div class="adm-m-form-group">
                            <label>รูปภาพประกอบเมนู</label>
                            <input type="file" name="image" class="form-control" accept="image/*" onchange="previewFoodM(event)">
                            <img id="foodPreviewM" class="img-fluid rounded-3 mt-2 shadow-sm d-none" style="max-height: 120px; width: 100%; object-fit: cover;">
                        </div>

                        <button type="submit" class="adm-m-btn-submit">
                            <i class="bi bi-save-fill"></i> บันทึกเมนูอาหารใหม่
                        </button>
                    </form>
                </div>
            </div>

            <!-- Food List Card -->
            <div class="adm-m-list-card">
                <div class="adm-m-list-header">
                    <i class="bi bi-list-stars text-danger"></i> รายการเมนูทั้งหมด (<?= count($foods); ?> รายการ)
                </div>

                <div class="table-responsive">
                    <table class="adm-m-food-table">
                        <thead>
                            <tr>
                                <th style="width: 55px;">รูปภาพ</th>
                                <th>ชื่อเมนู &amp; รายละเอียด</th>
                                <th>ราคาขาย / ปกติ</th>
                                <th class="text-center">สถานะหน้าร้าน</th>
                                <th class="text-center">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($foods) > 0): ?>
                                <?php foreach ($foods as $food):
                                    $is_on = ($food['is_available'] ?? 1) == 1;
                                    $has_discount = !empty($food['original_price']) && (float)$food['original_price'] > (float)$food['price'];
                                    $catInfo = [
                                        'main'    => ['🍚 ของคาว', 'bg-warning-subtle text-dark'],
                                        'drink'   => ['🥤 น้ำ', 'bg-info-subtle text-dark'],
                                        'dessert' => ['🧁 ของหวาน', 'bg-pink-subtle text-dark'],
                                        'snack'   => ['🍟 สแน็ค', 'bg-secondary-subtle text-dark'],
                                        'set'     => ['🎁 เซ็ตสุดคุ้ม', 'bg-danger text-white fw-bold'],
                                    ];
                                    $cat = $food['category'] ?? 'main';
                                    [$catLabel, $catClass] = $catInfo[$cat] ?? ['🍚 ของคาว', 'bg-warning-subtle text-dark'];
                                ?>
                                    <tr>
                                        <td>
                                            <img src="<?= !empty($food['image']) ? 'uploads/' . htmlspecialchars($food['image']) : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop'; ?>"
                                                 class="adm-m-food-img" alt="food"
                                                 onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                                        </td>
                                        <td>
                                            <div class="adm-m-food-title"><?= htmlspecialchars($food['food_name']); ?></div>
                                            <span class="adm-m-cat-badge <?= $catClass ?>"><?= $catLabel ?></span>
                                            <div class="adm-m-food-desc"><?= htmlspecialchars($food['description'] ?? ''); ?></div>
                                        </td>
                                        <td>
                                            <div class="adm-m-price-box">
                                                <span class="adm-m-price-curr"><?= number_format($food['price'], 2); ?> ฿</span>
                                                <?php if ($has_discount):
                                                    $disc_val = (float)$food['original_price'] - (float)$food['price'];
                                                    $disc_pct = round(($disc_val / (float)$food['original_price']) * 100);
                                                ?>
                                                    <span class="adm-m-price-orig"><?= number_format($food['original_price'], 2); ?> ฿</span>
                                                    <span class="adm-m-disc-badge">ลด <?= $disc_pct ?>%</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <a href="javascript:void(0)"
                                               class="adm-m-status-btn <?= $is_on ? 'on' : 'off'; ?>"
                                               id="toggle-btn-mobile-<?= $food['food_id']; ?>"
                                               onclick="toggleFoodStatus(event, <?= $food['food_id']; ?>)">
                                                <i class="bi <?= $is_on ? 'bi-check-circle-fill' : 'bi-eye-slash-fill'; ?>"></i>
                                                <span><?= $is_on ? 'เปิดขายอยู่' : 'ปิดซ่อน'; ?></span>
                                            </a>
                                        </td>
                                        <td class="text-center">
                                            <div class="d-flex align-items-center justify-content-center gap-1">
                                                <button type="button"
                                                        class="adm-m-action-btn edit"
                                                        title="แก้ไขเมนู"
                                                        onclick='openEditModal(<?= json_encode($food, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                                    <i class="bi bi-pencil-fill"></i>
                                                </button>
                                                <form method="POST" action="admin_foods.php" style="display:inline;" onsubmit="return confirm('ยืนยันว่าต้องการลบเมนูนี้ออกจากระบบถาวร?');">
                                                    <?= csrf_field(); ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="food_id" value="<?= $food['food_id']; ?>">
                                                    <button type="submit" class="adm-m-action-btn delete border-0" title="ลบรายการ">
                                                        <i class="bi bi-trash-fill"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" class="text-center py-4 text-muted small">ยังไม่มีรายการอาหารในระบบ</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div><!-- /adm-m-main -->

        <!-- Mobile Bottom Navigation (Dashboard, จัดการเมนู, แชทลูกค้า, ผู้ใช้/สมาชิก, ไปหน้าร้าน) -->
        <nav class="adm-m-bottom-nav">
            <a href="admin_dashboard.php" class="adm-m-nav-item">
                <i class="bi bi-bar-chart-line-fill"></i>
                <span>Dashboard</span>
            </a>
            <a href="admin_foods.php" class="adm-m-nav-item active">
                <i class="bi bi-card-list"></i>
                <span>จัดการเมนู</span>
            </a>
            <a href="admin_inbox.php?mode=admin" class="adm-m-nav-item position-relative">
                <i class="bi bi-chat-dots-fill"></i>
                <span>แชทลูกค้า</span>
                <span class="chat-unread-dot admin-inbox-badge position-absolute top-1 start-50 translate-middle badge rounded-pill bg-danger" style="display:none; font-size:0.6rem;">0</span>
            </a>
            <a href="admin_students.php" class="adm-m-nav-item">
                <i class="bi bi-people-fill"></i>
                <span>ผู้ใช้/สมาชิก</span>
            </a>
            <a href="index.php" target="_blank" class="adm-m-nav-item" style="color: #f59e0b;">
                <i class="bi bi-shop-window"></i>
                <span style="font-weight: 700;">ไปหน้าร้าน</span>
            </a>
        </nav>

    </div><!-- /adm-mobile-wrap -->

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function previewFood(event) {
            const preview = document.getElementById('foodPreview');
            const file = event.target.files[0];
            if (file) {
                preview.src = URL.createObjectURL(file);
                preview.classList.remove('d-none');
            }
        }

        function previewFoodM(event) {
            const preview = document.getElementById('foodPreviewM');
            const file = event.target.files[0];
            if (file) {
                preview.src = URL.createObjectURL(file);
                preview.classList.remove('d-none');
            }
        }

        function openEditModal(food) {
            document.getElementById('edit_food_id').value = food.food_id;
            document.getElementById('edit_food_name').value = food.food_name;
            document.getElementById('edit_description').value = food.description || '';
            document.getElementById('edit_price').value = food.price;
            document.getElementById('edit_original_price').value = food.original_price ? food.original_price : '';
            document.getElementById('edit_category').value = food.category || 'main';

            const modal = new bootstrap.Modal(document.getElementById('editFoodModal'));
            modal.show();
        }

        // AJAX Toggle: เปิด/ปิดอาหารโดยไม่ Reload หน้า
        function toggleFoodStatus(event, foodId) {
            event.preventDefault();

            const btnDesktop = document.getElementById('toggle-btn-desktop-' + foodId);
            const btnMobile  = document.getElementById('toggle-btn-mobile-'  + foodId);

            // แสดงสถานะกำลังโหลด
            [btnDesktop, btnMobile].forEach(btn => {
                if (btn) btn.style.opacity = '0.5';
            });

            const formData = new FormData();
            formData.append('action', 'toggle');
            formData.append('food_id', foodId);
            formData.append('ajax', '1');
            formData.append('csrf_token', '<?= csrf_token(); ?>');

            fetch('admin_foods.php', {
                method: 'POST',
                headers: { 
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': '<?= csrf_token(); ?>'
                },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (!data.success) return;

                const isOn = data.is_available == 1;

                // อัปเดต Desktop Button
                if (btnDesktop) {
                    btnDesktop.className = 'btn btn-sm ' + (isOn ? 'btn-success' : 'btn-secondary') + ' rounded-pill px-3 fw-semibold';
                    btnDesktop.querySelector('i').className = 'bi ' + (isOn ? 'bi-check-circle-fill' : 'bi-eye-slash-fill') + ' me-1';
                    btnDesktop.querySelector('span').textContent = isOn ? 'เปิดขายอยู่' : 'ปิดซ่อนเมนู';
                    btnDesktop.style.opacity = '1';
                }

                // อัปเดต Mobile Button
                if (btnMobile) {
                    btnMobile.className = 'adm-m-status-btn ' + (isOn ? 'on' : 'off');
                    btnMobile.querySelector('i').className = 'bi ' + (isOn ? 'bi-check-circle-fill' : 'bi-eye-slash-fill');
                    btnMobile.querySelector('span').textContent = isOn ? 'เปิดขายอยู่' : 'ปิดซ่อน';
                    btnMobile.style.opacity = '1';
                }

                // แสดง Toast แจ้งเตือนเล็กๆ
                showToast(isOn ? '✅ เปิดขายอาหารแล้ว' : '🔒 ปิดซ่อนเมนูแล้ว');
            })
            .catch(() => {
                [btnDesktop, btnMobile].forEach(btn => {
                    if (btn) btn.style.opacity = '1';
                });
                alert('เกิดข้อผิดพลาด กรุณาลองใหม่');
            });
        }

        // Toast notification ขนาดเล็ก
        function showToast(msg) {
            let toast = document.getElementById('adminToast');
            if (!toast) {
                toast = document.createElement('div');
                toast.id = 'adminToast';
                toast.style.cssText = 'position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:#1e1b4b;color:#fff;padding:8px 18px;border-radius:999px;font-size:0.82rem;font-weight:600;z-index:9999;box-shadow:0 4px 14px rgba(0,0,0,0.3);transition:opacity 0.3s ease;pointer-events:none;';
                document.body.appendChild(toast);
            }
            toast.textContent = msg;
            toast.style.opacity = '1';
            clearTimeout(toast._t);
            toast._t = setTimeout(() => { toast.style.opacity = '0'; }, 2000);
        }
    </script>
    <script src="assets/js/admin-notifications.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const mobileBellBtn = document.getElementById('mobileBellBtn');
        const mobileBellBadge = document.getElementById('mobileBellBadge');
        const mobileNotifDropdown = document.getElementById('mobileNotifDropdown');
        const mobileNotifBody = document.getElementById('mobileNotifBody');

        if (!mobileBellBtn || !mobileNotifDropdown) return;

        let lastReadOrderId = parseInt(localStorage.getItem('mobile_last_read_order_id') || '0', 10);
        let cachedOrders = [];
        let isPanelOpen = false;

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function renderOrdersList(orders) {
            if (!orders || orders.length === 0) {
                mobileNotifBody.innerHTML = `
                    <div class="text-center py-4 text-muted" style="font-size: 0.85rem;">
                        <i class="bi bi-bell-slash fs-3 d-block mb-2 text-secondary"></i>
                        ไม่มีออเดอร์ใหม่
                    </div>
                `;
                return;
            }

            let html = '';
            orders.forEach(ord => {
                const isUnread = ord.order_id > lastReadOrderId;
                const bgClass = isUnread ? 'unread' : 'read';

                html += `
                    <div class="mobile-order-card ${bgClass}">
                        <div class="mobile-order-card-header">
                            <span>🛎️ ออเดอร์ใหม่ #${ord.order_id}</span>
                            <span class="mobile-order-card-time">${escapeHtml(ord.time_str || '')}</span>
                        </div>
                        <div class="mobile-order-card-detail">
                            <div><strong>ลูกค้า:</strong> ${escapeHtml(ord.customer_name)}</div>
                            <div><strong>รายการ:</strong> ${escapeHtml(ord.items_summary)}</div>
                            <div><strong>ยอดรวม:</strong> <span style="color:#DC2626; font-weight:700;">฿${ord.total_amount}</span></div>
                            <div style="margin-top:4px;">
                                <strong>สถานะ:</strong> <span class="mobile-order-status-badge">${escapeHtml(ord.status)}</span>
                            </div>
                        </div>
                    </div>
                `;
            });
            mobileNotifBody.innerHTML = html;
        }

        function fetchMobileNotifications() {
            if (window.innerWidth > 767) return;

            fetch('api_check_new_orders.php', { cache: 'no-store' })
                .then(res => res.json())
                .then(data => {
                    if (!data || !data.success) return;
                    cachedOrders = data.orders || [];

                    let unreadCount = cachedOrders.filter(o => o.order_id > lastReadOrderId).length;

                    if (isPanelOpen) {
                        if (cachedOrders.length > 0) {
                            const maxId = Math.max(...cachedOrders.map(o => o.order_id));
                            if (maxId > lastReadOrderId) {
                                lastReadOrderId = maxId;
                                localStorage.setItem('mobile_last_read_order_id', maxId);
                            }
                        }
                        unreadCount = 0;
                    }

                    if (unreadCount > 0) {
                        mobileBellBadge.textContent = unreadCount > 99 ? '99+' : unreadCount;
                        mobileBellBadge.style.display = 'flex';
                        mobileBellBtn.classList.add('bell-shaking');
                    } else {
                        mobileBellBadge.style.display = 'none';
                        mobileBellBtn.classList.remove('bell-shaking');
                    }

                    renderOrdersList(cachedOrders);
                })
                .catch(err => console.warn('Mobile notification fetch error:', err));
        }

        mobileBellBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpen = mobileNotifDropdown.style.display === 'block';
            if (isOpen) {
                mobileNotifDropdown.style.display = 'none';
                isPanelOpen = false;
            } else {
                mobileNotifDropdown.style.display = 'block';
                isPanelOpen = true;

                if (cachedOrders.length > 0) {
                    const maxId = Math.max(...cachedOrders.map(o => o.order_id));
                    if (maxId > lastReadOrderId) {
                        lastReadOrderId = maxId;
                        localStorage.setItem('mobile_last_read_order_id', maxId);
                    }
                }
                mobileBellBadge.style.display = 'none';
                mobileBellBtn.classList.remove('bell-shaking');

                renderOrdersList(cachedOrders);
            }
        });

        document.addEventListener('click', (e) => {
            if (!mobileNotifDropdown.contains(e.target) && !mobileBellBtn.contains(e.target)) {
                mobileNotifDropdown.style.display = 'none';
                isPanelOpen = false;
            }
        });

        fetchMobileNotifications();
        setInterval(fetchMobileNotifications, 6000);
    });

    // Desktop Food Table Live Search
    document.addEventListener('DOMContentLoaded', () => {
        const searchInput = document.getElementById('desktopFoodSearchInput');
        const headerSearchInput = document.getElementById('headerFoodSearchInput');
        
        function filterFoodTable(query) {
            const rows = document.querySelectorAll('#desktopFoodTableBody tr');
            const q = query.toLowerCase().trim();
            rows.forEach(row => {
                const text = row.textContent.toLowerCase();
                row.style.display = text.includes(q) ? '' : 'none';
            });
        }

        if (searchInput) {
            searchInput.addEventListener('input', function() {
                filterFoodTable(this.value);
                if (headerSearchInput) headerSearchInput.value = this.value;
            });
        }

        if (headerSearchInput) {
            headerSearchInput.addEventListener('input', function() {
                filterFoodTable(this.value);
                if (searchInput) searchInput.value = this.value;
            });
        }
    });
    </script>
    <script src="assets/js/chat.js"></script>
</body>
</html>