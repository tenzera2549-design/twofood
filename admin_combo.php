<?php
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once "condb.php";
require_once "csrf.php";

// DDL (CREATE TABLE combo_items) ย้ายไปอยู่ใน migrations/001_schema_baseline.sql แล้ว — รันใน Supabase ครั้งเดียว

$errors = [];
$success = "";

if (!function_exists('process_and_save_food_image')) {
    /**
     * ฟังก์ชันประมวลผลรูปภาพเมนูอาหาร/เซ็ต: แก้ไข EXIF Orientation, Crop สัดส่วน 4:3, ย่อขนาดเป็น 800x600 px และบันทึกเป็น WebP / JPG
     */
    function process_and_save_food_image(string $tmp_file, string $detected_mime, string $prefix = 'combo_'): ?string {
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
}

// --- เพิ่ม / ลบ เซ็ต ---
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    csrf_verify();

    if (isset($_POST["action"]) && $_POST["action"] === "add_combo") {
        $combo_name   = trim($_POST["combo_name"] ?? "");
        $description  = trim($_POST["description"] ?? "");
        $discount_pct = floatval($_POST["discount_pct"] ?? 0);
        $item_ids_raw = $_POST["item_ids"] ?? [];
        $item_ids     = array_values(array_filter(array_map('intval', (array)$item_ids_raw), fn($id) => $id > 0));
        $image_name   = "";

    if (empty($combo_name))    $errors[] = "กรุณากรอกชื่อเซ็ต";
    if (empty($item_ids))      $errors[] = "กรุณาเลือกรายการอาหารอย่างน้อย 1 รายการ";
    if ($discount_pct < 0 || $discount_pct >= 100) $errors[] = "ส่วนลดต้องอยู่ระหว่าง 0-99%";

    if (empty($errors)) {
        $placeholders = implode(",", array_fill(0, count($item_ids), "?"));
        $stmt = $conn->prepare("SELECT SUM(price) FROM foods WHERE food_id IN ($placeholders)");
        $stmt->execute($item_ids);
        $total_price = floatval($stmt->fetchColumn());
        $final_price = round($total_price * (1 - $discount_pct / 100), 2);

        if (isset($_FILES["image"]) && $_FILES["image"]["error"] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES["image"]["error"] !== UPLOAD_ERR_OK) {
                $upload_errors = [
                    UPLOAD_ERR_INI_SIZE   => "ขนาดไฟล์รูปภาพใหญ่เกินขีดจำกัดของเซิร์ฟเวอร์",
                    UPLOAD_ERR_FORM_SIZE  => "ขนาดไฟล์รูปภาพใหญ่เกินกำหนด",
                    UPLOAD_ERR_PARTIAL    => "การอัปโหลดไฟล์รูปภาพไม่สมบูรณ์",
                    UPLOAD_ERR_NO_TMP_DIR => "ไม่พบโฟลเดอร์ชั่วคราวสำหรับอัปโหลด",
                    UPLOAD_ERR_CANT_WRITE => "ไม่สามารถบันทึกไฟล์รูปภาพลงเซิร์ฟเวอร์ได้",
                    UPLOAD_ERR_EXTENSION  => "การอัปโหลดไฟล์ถูกระงับโดยระบบเซิร์ฟเวอร์",
                ];
                $errors[] = $upload_errors[$_FILES["image"]["error"]] ?? "เกิดข้อผิดพลาดในการอัปโหลดไฟล์รูปภาพ";
            } else {
                $tmp_file  = $_FILES["image"]["tmp_name"];
                $file_size = (int)$_FILES["image"]["size"];
                $max_size  = 3 * 1024 * 1024;

                if ($file_size <= 0 || $file_size > $max_size) {
                    $errors[] = "ขนาดไฟล์รูปภาพต้องไม่เกิน 3MB";
                } else {
                    $allowed_mimes = [
                        "image/jpeg" => "jpg",
                        "image/png"  => "png",
                        "image/webp" => "webp",
                    ];
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $detected_mime = $finfo->file($tmp_file);

                    if (!array_key_exists($detected_mime, $allowed_mimes)) {
                        $errors[] = "รูปแบบไฟล์ไม่ถูกต้อง อนุญาตเฉพาะไฟล์รูปภาพ JPG, PNG หรือ WebP เท่านั้น";
                    } elseif (@getimagesize($tmp_file) === false) {
                        $errors[] = "ไฟล์ที่อัปโหลดไม่ใช่ไฟล์รูปภาพที่ถูกต้อง";
                    } else {
                        $saved_name = process_and_save_food_image($tmp_file, $detected_mime, "combo_");
                        if (!$saved_name) {
                            $errors[] = "ไม่สามารถประมวลผลหรือบันทึกไฟล์รูปภาพได้ กรุณาลองใหม่อีกครั้ง";
                        } else {
                            $image_name = $saved_name;
                        }
                    }
                }
            }
        }

        if (empty($errors)) {
            // ครอบ INSERT foods + combo_items ด้วย transaction เพื่อให้ rollback ได้ถ้า INSERT items ล้มเหลว
            try {
                $conn->beginTransaction();

                $stmt = $conn->prepare("INSERT INTO foods (food_name, description, price, original_price, image, category, is_available) VALUES (?, ?, ?, ?, ?, 'set', 1) RETURNING food_id");
                $stmt->execute([$combo_name, $description, $final_price, $total_price, $image_name]);
                $combo_food_id = $stmt->fetchColumn();

                $stmt_rel = $conn->prepare("INSERT INTO combo_items (combo_food_id, item_food_id) VALUES (?, ?)");
                foreach ($item_ids as $item_id) {
                    $stmt_rel->execute([$combo_food_id, intval($item_id)]);
                }

                $conn->commit();
                $success = "สร้างเซ็ต " . htmlspecialchars($combo_name) . " เรียบร้อย! ราคาต้นทุน " . number_format($total_price, 2) . " -> ราคาขาย " . number_format($final_price, 2);
            } catch (Exception $e_tx) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                // ลบไฟล์รูปที่ upload ไปแล้วถ้า DB ล้มเหลว
                if (!empty($image_name) && file_exists("uploads/" . $image_name)) {
                    @unlink("uploads/" . $image_name);
                }
                $errors[] = "ไม่สามารถบันทึกเซ็ตได้: " . $e_tx->getMessage();
            }
        }
    }
} elseif (isset($_POST["action"]) && $_POST["action"] === "delete") {
        $del_id = intval($_POST["food_id"] ?? 0);
        $stmt = $conn->prepare("DELETE FROM combo_items WHERE combo_food_id = ?");
        $stmt->execute([$del_id]);
        $stmt_img = $conn->prepare("SELECT image FROM foods WHERE food_id = ?");
        $stmt_img->execute([$del_id]);
        $img = $stmt_img->fetchColumn();
        if ($img && file_exists("uploads/" . $img)) { @unlink("uploads/" . $img); }
        $stmt = $conn->prepare("DELETE FROM foods WHERE food_id = ? AND category = 'set'");
        $stmt->execute([$del_id]);
        header("Location: admin_combo.php?msg=deleted");
        exit();
    }
}

// ดึง foods ที่ไม่ใช่ set (ดึง image ด้วย)
$stmt = $conn->prepare("SELECT food_id, food_name, price, image, category FROM foods WHERE category != 'set' AND is_available = 1 ORDER BY category, food_name");
$stmt->execute();
$available_foods = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ฟังก์ชันดึง URL รูปภาพจริงของอาหาร
if (!function_exists('get_combo_food_img_url')) {
    function get_combo_food_img_url(?string $img): string {
        if (!empty($img)) {
            if (str_starts_with($img, 'http://') || str_starts_with($img, 'https://')) {
                return $img;
            }
            if (file_exists(__DIR__ . '/uploads/' . $img)) {
                return 'uploads/' . htmlspecialchars($img);
            }
        }
        return 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=120&auto=format&fit=crop';
    }
}

// ดึงเซ็ตทั้งหมด
$stmt = $conn->prepare("SELECT f.food_id, f.food_name, f.description, f.price, f.image, f.is_available,
    COALESCE((SELECT SUM(fi.price) FROM combo_items ci JOIN foods fi ON ci.item_food_id = fi.food_id WHERE ci.combo_food_id = f.food_id), 0) AS original_price,
    COALESCE((SELECT string_agg(fi.food_name, ' + ' ORDER BY fi.food_name) FROM combo_items ci JOIN foods fi ON ci.item_food_id = fi.food_id WHERE ci.combo_food_id = f.food_id), '') AS items_list
    FROM foods f WHERE f.category = 'set' ORDER BY f.food_id DESC");
$stmt->execute();
$combos = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เซ็ตสุดคุ้ม - TwoFood Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        body { font-family: "Prompt", sans-serif; }
        .food-card-select {
            border-radius: 10px; padding: 9px 12px; cursor: pointer; transition: all 0.22s ease;
            display: flex; align-items: center; gap: 10px; user-select: none; margin-bottom: 6px;
            border: 1.5px solid #E2E8F0; background: #F8FAFC;
        }
        .food-card-select:hover { background: #F0EBFF; border-color: #A78BFA; }
        .food-card-select.selected { background: #EDE9FE; border-color: #7C3AED; box-shadow: 0 0 0 2px rgba(124,58,237,0.15); }
        .food-card-select input[type="checkbox"] { display: none; }
        .check-indicator {
            width: 22px; height: 22px; border-radius: 50%; border: 2px solid #CBD5E1;
            display: flex; align-items: center; justify-content: center; font-size: 12px;
            flex-shrink: 0; transition: all 0.2s; color: transparent;
        }
        .food-card-select.selected .check-indicator { background: #7C3AED; border-color: #7C3AED; color: white; }
        .food-price-tag { margin-left: auto; font-weight: 700; color: #7C3AED; font-size: 0.88rem; white-space: nowrap; }
        .category-group-label { font-size: 0.68rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #94A3B8; padding: 8px 0 4px; }
        .price-preview-box {
            background: #F5F3FF; border: 2px dashed #DDD6FE; border-radius: 14px;
            padding: 1.25rem; text-align: center; transition: all 0.3s ease;
        }
        .price-preview-box.active { border-color: #7C3AED; background: linear-gradient(135deg, #F5F3FF, #EDE9FE); }
        .price-original { font-size: 0.9rem; color: #94A3B8; text-decoration: line-through; }
        .price-final { font-size: 2.2rem; font-weight: 800; color: #7C3AED; line-height: 1; }
        .price-saving { font-size: 0.82rem; color: #10B981; font-weight: 600; }
        .discount-slider-wrap input[type="range"] {
            -webkit-appearance: none; width: 100%; height: 5px; border-radius: 3px;
            background: linear-gradient(to right, #7C3AED 0%, #7C3AED var(--pct, 0%), #E2E8F0 var(--pct, 0%), #E2E8F0 100%);
            outline: none; cursor: pointer;
        }
        .discount-slider-wrap input[type="range"]::-webkit-slider-thumb {
            -webkit-appearance: none; width: 20px; height: 20px; border-radius: 50%;
            background: #7C3AED; box-shadow: 0 0 6px rgba(124,58,237,0.5); cursor: pointer;
        }
        .combo-card { background: white; border-radius: 16px; border: 1px solid #EDE9FE; box-shadow: 0 4px 20px rgba(108,43,217,0.07); transition: all 0.25s ease; overflow: hidden; }
        .combo-card:hover { transform: translateY(-3px); box-shadow: 0 8px 28px rgba(108,43,217,0.13); }
        .badge-set { background: linear-gradient(135deg, #7C3AED, #A855F7); color: white; border-radius: 20px; padding: 4px 12px; font-size: 0.72rem; font-weight: 700; }
        .savings-pill { background: #ECFDF5; color: #059669; border-radius: 20px; padding: 3px 10px; font-size: 0.73rem; font-weight: 700; }
        .items-chain { font-size: 0.78rem; color: #6D28D9; background: #F5F3FF; border-radius: 8px; padding: 4px 10px; }
        .discount-badge-circle { position:absolute; top:10px; right:10px; background: linear-gradient(135deg,#7C3AED,#A855F7); color:white; border-radius:50%; width:46px; height:46px; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:0.78rem; box-shadow:0 3px 10px rgba(124,58,237,0.45); }

        /* ================================================================
           DESKTOP-ONLY STYLES (>= 768px)
           ================================================================ */
        @media (max-width: 767px) {
            .adm-desktop-wrap { display: none !important; }
            .adm-mobile-wrap  { display: block !important; }
        }
        @media (min-width: 768px) {
            html, body { margin: 0; padding: 0; background: #F8F6FC; }
            .adm-mobile-wrap  { display: none !important; }
            .adm-desktop-wrap { display: flex !important; flex-direction: column; min-height: 100vh; background: #F8F6FC; font-family: 'Prompt', sans-serif; color: #1E1B4B; }

            /* --- Top Navbar --- */
            .adm-d-navbar {
                background: linear-gradient(135deg, #6C2BD9 0%, #7C3AED 100%);
                box-shadow: 0 4px 20px rgba(108,43,217,0.2);
                position: sticky; top: 0; z-index: 1000;
                padding: 0 28px; height: 72px;
                display: flex; align-items: center;
            }
            .adm-d-nav-container { width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 20px; }
            .adm-d-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #FFFFFF; }
            .adm-d-brand:hover { color: #FFFFFF; }
            .adm-d-brand-logo { font-size: 1.8rem; line-height: 1; }
            .adm-d-brand-text { font-family: 'Kanit', sans-serif; font-size: 1.45rem; font-weight: 700; color: #FFFFFF; letter-spacing: -0.3px; white-space: nowrap; }
            .adm-d-brand-badge { background: rgba(255,255,255,0.2); color: #FCD34D; font-size: 0.82rem; padding: 3px 10px; border-radius: 8px; font-weight: 600; margin-left: 6px; }
            .adm-d-nav-center { flex: 1; max-width: 460px; }
            .adm-d-search-box { position: relative; width: 100%; }
            .adm-d-search-box .search-icon { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.75); font-size: 1.05rem; }
            .adm-d-search-input { width: 100%; background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.3); border-radius: 999px; padding: 9px 16px 9px 44px; color: #FFFFFF; font-size: 0.9rem; outline: none; transition: all 0.2s ease; }
            .adm-d-search-input::placeholder { color: rgba(255,255,255,0.75); }
            .adm-d-search-input:focus { background: rgba(255,255,255,0.28); border-color: #FFFFFF; box-shadow: 0 0 0 3px rgba(255,255,255,0.25); }
            .adm-d-nav-right { display: flex; align-items: center; gap: 18px; }
            .adm-d-notif-btn { position: relative; color: #FFFFFF; font-size: 1.3rem; width: 42px; height: 42px; border-radius: 50%; background: rgba(255,255,255,0.15); display: flex; align-items: center; justify-content: center; transition: background 0.2s ease; cursor: pointer; border: none; outline: none; }
            .adm-d-notif-btn:hover { background: rgba(255,255,255,0.28); color: #FFFFFF; }
            .adm-d-notif-badge { position: absolute; top: 2px; right: 2px; background: #EF4444; color: #FFFFFF; font-size: 0.68rem; font-weight: 800; min-width: 18px; height: 18px; border-radius: 999px; display: none; align-items: center; justify-content: center; border: 2px solid #6C2BD9; }
            #admin-notif-wrap { position: relative; }
            #admin-notif-dropdown { display:none; position:absolute; top:calc(100% + 14px); right:0; width:340px; background:#fff; border-radius:18px; box-shadow:0 20px 50px rgba(0,0,0,0.18),0 4px 12px rgba(108,43,217,0.08); border:1px solid #EDE9FE; z-index:9999; overflow:hidden; animation:notifSlideDown 0.22s cubic-bezier(0.16,1,0.3,1); }
            @keyframes notifSlideDown { from{opacity:0;transform:translateY(-10px);} to{opacity:1;transform:translateY(0);} }
            .admin-notif-dropdown-header { display:flex; align-items:center; justify-content:space-between; padding:14px 18px; background:linear-gradient(135deg,#F3E8FF,#EDE9FE); border-bottom:1px solid #DDD6FE; }
            .admin-notif-dropdown-title { font-size:0.9rem; font-weight:800; color:#1e1b4b; display:flex; align-items:center; gap:6px; margin:0; }
            .admin-notif-clear-btn { font-size:0.72rem; color:#7C3AED; background:none; border:none; cursor:pointer; font-weight:600; padding:0; font-family:'Prompt',sans-serif; }
            #admin-notif-list { max-height:320px; overflow-y:auto; }
            .admin-notif-dropdown-footer { padding:12px 18px; border-top:1px solid #F3E8FF; text-align:center; }
            .admin-notif-view-all { display:inline-block; background:linear-gradient(135deg,#7C3AED,#6C2BD9); color:#fff; border-radius:10px; padding:8px 20px; font-size:0.82rem; font-weight:700; text-decoration:none; }
            .admin-notif-view-all:hover { opacity:0.88; color:#fff; }
            .adm-d-profile-dropdown { display: flex; align-items: center; gap: 10px; cursor: pointer; background: rgba(255,255,255,0.12); padding: 5px 14px 5px 6px; border-radius: 999px; border: 1px solid rgba(255,255,255,0.2); transition: background 0.2s ease; }
            .adm-d-profile-dropdown:hover { background: rgba(255,255,255,0.22); }
            .adm-d-avatar { width: 36px; height: 36px; border-radius: 50%; background: #FCD34D; color: #1E1B4B; font-weight: 800; display: flex; align-items: center; justify-content: center; font-size: 1rem; box-shadow: 0 2px 8px rgba(0,0,0,0.15); }
            .adm-d-user-info { display: flex; flex-direction: column; }
            .adm-d-user-name { font-size: 0.88rem; font-weight: 700; color: #FFFFFF; line-height: 1.2; }
            .adm-d-user-role { font-size: 0.72rem; color: rgba(255,255,255,0.8); font-weight: 400; }
            .adm-d-drop-icon { color: rgba(255,255,255,0.8); font-size: 0.8rem; }

            /* --- Layout Body --- */
            .adm-d-layout { display: flex; flex: 1; min-height: calc(100vh - 72px); }

            /* --- Sidebar --- */
            .adm-d-sidebar { width: 260px; background: #FFFFFF; border-right: 1px solid #EDE9FE; display: flex; flex-direction: column; justify-content: space-between; padding: 24px 16px; box-shadow: 4px 0 20px rgba(108,43,217,0.03); flex-shrink: 0; }
            .adm-d-sidebar-menu { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
            .adm-d-menu-item a { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px; text-decoration: none; color: #64748B; font-size: 0.95rem; font-weight: 500; transition: all 0.2s ease; }
            .adm-d-menu-item a i { font-size: 1.2rem; width: 24px; text-align: center; color: #94A3B8; transition: color 0.2s ease; }
            .adm-d-menu-item a:hover { background: #F5F3FF; color: #7C3AED; }
            .adm-d-menu-item a:hover i { color: #7C3AED; }
            .adm-d-menu-item.active a { background: #F3E8FF; color: #7C3AED; font-weight: 700; }
            .adm-d-menu-item.active a i { color: #7C3AED; }
            .adm-d-menu-badge { margin-left: auto; background: #EF4444; color: #FFFFFF; font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
            .adm-d-menu-badge:empty { display: none !important; }
            .adm-d-sidebar-footer { padding-top: 16px; border-top: 1px solid #F3E8FF; margin-top: 16px; }
            .adm-d-logout-btn { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px; text-decoration: none; color: #EF4444; font-size: 0.95rem; font-weight: 600; transition: all 0.2s ease; }
            .adm-d-logout-btn:hover { background: #FEF2F2; color: #DC2626; }
            .adm-d-main-wrapper { flex: 1; display: flex; flex-direction: column; min-width: 0; background: #F5F3FF; }
            .adm-d-main-content { padding: 28px 32px; flex: 1; }

            /* --- Page Header Card --- */
            .adm-d-header-card { background: #FFFFFF; border-radius: 20px; box-shadow: 0 2px 16px rgba(108,43,217,0.07); padding: 20px 24px; margin-bottom: 24px; display: flex; align-items: center; justify-content: space-between; }
            .adm-d-header-left { display: flex; align-items: center; gap: 16px; }
            .adm-d-header-icon { width: 52px; height: 52px; background: linear-gradient(135deg,#7C3AED,#A855F7); border-radius: 16px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 1.5rem; box-shadow: 0 6px 18px rgba(124,58,237,0.3); }
            .adm-d-header-title { font-size: 1.35rem; font-weight: 800; color: #1E1B4B; margin: 0; }
            .adm-d-header-sub { font-size: 0.85rem; color: #64748B; margin-top: 2px; }
            .btn-back-dash { background: #FFFFFF; color: #475569; font-weight: 600; font-size: 0.88rem; padding: 9px 18px; border-radius: 999px; border: 1px solid #CBD5E1; transition: all 0.2s ease; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; }
            .btn-back-dash:hover { background: #F8FAFC; color: #1E293B; border-color: #94A3B8; }
            .btn-create-new { background: linear-gradient(135deg,#7C3AED,#A855F7); color: #FFFFFF; font-weight: 700; font-size: 0.88rem; padding: 9px 20px; border-radius: 999px; border: none; box-shadow: 0 4px 14px rgba(124,58,237,0.35); transition: all 0.2s ease; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; cursor: pointer; }
            .btn-create-new:hover { background: linear-gradient(135deg,#6D28D9,#9333EA); color: #FFFFFF; transform: translateY(-1px); box-shadow: 0 6px 18px rgba(124,58,237,0.45); }

            /* --- Alerts --- */
            .adm-d-alert-danger { border-radius: 12px; border-left: 4px solid #EF4444; background: #FEF2F2; padding: 12px 16px; margin-bottom: 18px; font-size: 0.9rem; color: #991B1B; }
            .adm-d-alert-success { border-radius: 12px; border-left: 4px solid #10B981; background: #ECFDF5; padding: 12px 16px; margin-bottom: 18px; font-size: 0.9rem; color: #065F46; }
            .adm-d-alert-info { border-radius: 12px; border-left: 4px solid #3B82F6; background: #EFF6FF; padding: 12px 16px; margin-bottom: 18px; font-size: 0.9rem; color: #1E40AF; }

            /* --- 3-Column Grid --- */
            .adm-d-combo-grid { display: grid; grid-template-columns: 380px 1fr 300px; gap: 20px; align-items: start; }

            /* --- Form Card (Left Column) --- */
            .adm-d-form-card { background: #FFFFFF; border-radius: 20px; box-shadow: 0 4px 20px rgba(108,43,217,0.08); border: 1px solid #EDE9FE; overflow: hidden; }
            .adm-d-form-card-header { background: linear-gradient(135deg,#7C3AED,#A855F7); padding: 16px 20px; display: flex; align-items: center; gap: 10px; }
            .adm-d-form-card-header i { color: #fff; font-size: 1.1rem; }
            .adm-d-form-card-title { font-weight: 700; font-size: 1rem; color: #FFFFFF; margin: 0; }
            .adm-d-form-card-body { padding: 20px; }
            .adm-d-form-label { font-size: 0.82rem; font-weight: 700; color: #374151; margin-bottom: 5px; display: block; }
            .adm-d-form-control { width: 100%; border: 1.5px solid #E2E8F0; border-radius: 10px; padding: 9px 12px; font-size: 0.88rem; color: #1E1B4B; background: #F8FAFC; outline: none; transition: all 0.2s ease; font-family: 'Prompt', sans-serif; box-sizing: border-box; }
            .adm-d-form-control:focus { border-color: #7C3AED; box-shadow: 0 0 0 3px rgba(124,58,237,0.12); background: #fff; }
            .adm-d-form-textarea { resize: vertical; min-height: 70px; }
            .adm-d-upload-area { border: 2px dashed #DDD6FE; border-radius: 14px; padding: 24px; text-align: center; cursor: pointer; transition: all 0.2s ease; background: #FAFAFF; }
            .adm-d-upload-area:hover { border-color: #7C3AED; background: #F5F3FF; }
            .adm-d-upload-area i { font-size: 2rem; color: #A78BFA; display: block; margin-bottom: 6px; }
            .adm-d-upload-area .upload-text { font-size: 0.8rem; color: #64748B; }
            .adm-d-upload-area .upload-hint { font-size: 0.72rem; color: #94A3B8; margin-top: 3px; }
            .adm-d-upload-preview { width: 100%; max-height: 110px; object-fit: cover; border-radius: 10px; margin-top: 10px; }

            /* Discount Slider */
            .adm-d-discount-wrap { background: #F5F3FF; border-radius: 12px; padding: 14px 16px; }
            .adm-d-discount-pct { font-size: 1.8rem; font-weight: 800; color: #7C3AED; line-height: 1; }
            .adm-d-discount-label { font-size: 0.75rem; color: #94A3B8; margin-top: 2px; }

            /* Price Summary Box */
            .adm-d-price-box { background: linear-gradient(135deg,#F5F3FF,#EDE9FE); border: 1.5px solid #DDD6FE; border-radius: 14px; padding: 16px; }
            .adm-d-price-box.active { border-color: #7C3AED; }
            .adm-d-price-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
            .adm-d-price-label { font-size: 0.8rem; color: #64748B; }
            .adm-d-price-original { font-size: 0.9rem; color: #94A3B8; text-decoration: line-through; }
            .adm-d-price-final { font-size: 1.6rem; font-weight: 800; color: #7C3AED; }
            .adm-d-price-save { font-size: 0.8rem; color: #10B981; font-weight: 700; background: #ECFDF5; border-radius: 6px; padding: 2px 8px; }

            /* Submit Button */
            .adm-d-btn-submit { background: linear-gradient(135deg,#7C3AED,#A855F7); border: none; color: white; font-weight: 700; border-radius: 12px; padding: 13px; width: 100%; font-size: 0.95rem; transition: all 0.2s; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px; font-family: 'Prompt', sans-serif; }
            .adm-d-btn-submit:hover:not(:disabled) { background: linear-gradient(135deg,#6D28D9,#9333EA); transform: translateY(-1px); box-shadow: 0 6px 20px rgba(124,58,237,0.4); }
            .adm-d-btn-submit:disabled { opacity: 0.45; cursor: not-allowed; transform: none; }

            /* --- Food Selection Card (Center Column) --- */
            .adm-d-select-card { background: #FFFFFF; border-radius: 20px; box-shadow: 0 4px 20px rgba(108,43,217,0.08); border: 1px solid #EDE9FE; overflow: hidden; }
            .adm-d-select-header { background: linear-gradient(135deg,#7C3AED,#A855F7); padding: 16px 20px; display: flex; align-items: center; justify-content: space-between; }
            .adm-d-select-header-left { display: flex; align-items: center; gap: 10px; }
            .adm-d-select-header-left i { color: #fff; font-size: 1.1rem; }
            .adm-d-select-header-title { font-weight: 700; font-size: 1rem; color: #FFFFFF; margin: 0; }
            .adm-d-select-search { background: rgba(255,255,255,0.2); border: 1px solid rgba(255,255,255,0.3); border-radius: 999px; padding: 7px 14px 7px 36px; color: #fff; font-size: 0.82rem; outline: none; font-family: 'Prompt', sans-serif; width: 200px; }
            .adm-d-select-search::placeholder { color: rgba(255,255,255,0.7); }
            .adm-d-search-wrap { position: relative; }
            .adm-d-search-wrap i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.7); font-size: 0.85rem; }
            .adm-d-select-body { padding: 16px 18px; max-height: 480px; overflow-y: auto; }
            .adm-d-select-body::-webkit-scrollbar { width: 4px; }
            .adm-d-select-body::-webkit-scrollbar-track { background: #F5F3FF; }
            .adm-d-select-body::-webkit-scrollbar-thumb { background: #DDD6FE; border-radius: 4px; }
            .adm-d-select-footer { padding: 12px 18px; border-top: 1px solid #EDE9FE; display: flex; align-items: center; justify-content: space-between; background: #FAFAFF; }
            .adm-d-select-count { font-size: 0.82rem; color: #64748B; }
            .adm-d-btn-clear { background: none; border: 1.5px solid #CBD5E1; border-radius: 999px; color: #475569; font-size: 0.78rem; padding: 5px 14px; cursor: pointer; transition: all 0.15s ease; font-family: 'Prompt', sans-serif; }
            .adm-d-btn-clear:hover { background: #F1F5F9; border-color: #94A3B8; }

            /* Food Row Items */
            .adm-d-food-item { display: flex; align-items: center; gap: 12px; padding: 10px 12px; border-radius: 10px; cursor: pointer; transition: all 0.18s ease; border: 1.5px solid transparent; margin-bottom: 6px; user-select: none; background: #F8FAFC; }
            .adm-d-food-item:hover { background: #F0EBFF; border-color: #C4B5FD; }
            .adm-d-food-item.selected { background: #EDE9FE; border-color: #7C3AED; box-shadow: 0 0 0 2px rgba(124,58,237,0.12); }
            .adm-d-food-img { width: 44px; height: 44px; aspect-ratio: 1 / 1; border-radius: 10px; object-fit: cover; object-position: center; flex-shrink: 0; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }
            .adm-d-food-name { font-size: 0.88rem; font-weight: 600; color: #1E1B4B; flex: 1; min-width: 0; }
            .adm-d-food-price { font-size: 0.88rem; font-weight: 700; color: #7C3AED; white-space: nowrap; }
            .adm-d-food-check { width: 22px; height: 22px; border-radius: 50%; border: 2px solid #CBD5E1; display: flex; align-items: center; justify-content: center; font-size: 11px; color: transparent; flex-shrink: 0; transition: all 0.18s ease; }
            .adm-d-food-item.selected .adm-d-food-check { background: #7C3AED; border-color: #7C3AED; color: #fff; }

            /* --- Preview + Summary (Right Column) --- */
            .adm-d-preview-card { background: linear-gradient(135deg,#1E1B4B 0%, #312E81 60%, #4C1D95 100%); border-radius: 20px; box-shadow: 0 8px 30px rgba(30,27,75,0.35); overflow: hidden; }
            .adm-d-preview-img-wrap { position: relative; width: 100%; aspect-ratio: 4 / 3; overflow: hidden; }
            .adm-d-preview-img { width: 100%; height: 100%; object-fit: cover; object-position: center; opacity: 0.75; }
            .adm-d-preview-overlay { position: absolute; inset: 0; background: linear-gradient(to bottom, transparent 40%, rgba(30,27,75,0.85) 100%); }
            .adm-d-preview-disc { position: absolute; top: 12px; right: 12px; background: linear-gradient(135deg,#7C3AED,#A855F7); color: #fff; border-radius: 50%; width: 48px; height: 48px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.82rem; box-shadow: 0 4px 14px rgba(124,58,237,0.5); }
            .adm-d-preview-crown { position: absolute; bottom: 12px; left: 16px; }
            .adm-d-preview-body { padding: 16px; }
            .adm-d-preview-name { font-size: 1.05rem; font-weight: 800; color: #FFFFFF; margin: 0 0 4px; }
            .adm-d-preview-items { font-size: 0.75rem; color: rgba(255,255,255,0.6); margin-bottom: 10px; }
            .adm-d-preview-price { font-size: 1.8rem; font-weight: 900; color: #FCD34D; line-height: 1; margin-bottom: 2px; }
            .adm-d-preview-orig { font-size: 0.82rem; color: rgba(255,255,255,0.45); text-decoration: line-through; }
            .adm-d-preview-btn { display: block; width: 100%; background: linear-gradient(135deg,#7C3AED,#A855F7); color: #fff; font-weight: 700; font-size: 0.85rem; border: none; border-radius: 10px; padding: 11px; cursor: pointer; font-family: 'Prompt', sans-serif; transition: all 0.2s ease; text-align: center; text-decoration: none; margin-top: 14px; }
            .adm-d-preview-btn:hover { background: linear-gradient(135deg,#6D28D9,#9333EA); color: #fff; }

            /* Summary Stats Box */
            .adm-d-stats-card { background: #FFFFFF; border-radius: 16px; border: 1px solid #EDE9FE; padding: 16px; margin-top: 16px; box-shadow: 0 2px 12px rgba(108,43,217,0.06); }
            .adm-d-stats-row { display: flex; justify-content: space-between; align-items: center; padding: 7px 0; border-bottom: 1px dashed #F3E8FF; }
            .adm-d-stats-row:last-child { border-bottom: none; }
            .adm-d-stats-label { font-size: 0.8rem; color: #64748B; }
            .adm-d-stats-value { font-size: 0.88rem; font-weight: 700; color: #1E1B4B; }
            .adm-d-stats-header { font-size: 0.82rem; font-weight: 800; color: #1E1B4B; margin-bottom: 8px; display: flex; align-items: center; gap: 6px; }

            /* Tip Box */
            .adm-d-tip-box { background: #FFFBEB; border: 1px solid #FDE68A; border-radius: 12px; padding: 12px 14px; margin-top: 14px; font-size: 0.78rem; color: #92400E; }
            .adm-d-tip-box i { color: #F59E0B; }

            /* --- Combo List Section --- */
            .adm-d-section-header { display: flex; align-items: center; gap: 10px; margin: 28px 0 16px; }
            .adm-d-section-title { font-size: 1.1rem; font-weight: 800; color: #1E1B4B; }
            .adm-d-section-count { font-size: 0.8rem; color: #64748B; background: #F5F3FF; border-radius: 999px; padding: 3px 12px; font-weight: 600; }
            .adm-d-section-line { flex: 1; border: none; border-top: 1px solid #EDE9FE; }

            /* Combo List Cards */
            .adm-d-combo-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 18px; }
            .adm-d-combo-item { background: #FFFFFF; border-radius: 18px; border: 1px solid #EDE9FE; box-shadow: 0 4px 20px rgba(108,43,217,0.07); overflow: hidden; transition: all 0.25s ease; }
            .adm-d-combo-item:hover { transform: translateY(-4px); box-shadow: 0 10px 32px rgba(108,43,217,0.13); }
            .adm-d-combo-img-wrap { position: relative; height: 150px; overflow: hidden; }
            .adm-d-combo-img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.4s ease; }
            .adm-d-combo-item:hover .adm-d-combo-img { transform: scale(1.05); }
            .adm-d-combo-disc-badge { position: absolute; top: 10px; right: 10px; background: linear-gradient(135deg,#7C3AED,#A855F7); color: white; border-radius: 50%; width: 44px; height: 44px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.75rem; box-shadow: 0 3px 10px rgba(124,58,237,0.4); }
            .adm-d-combo-hidden-overlay { position: absolute; inset: 0; background: rgba(0,0,0,0.5); display: flex; align-items: center; justify-content: center; }
            .adm-d-combo-body { padding: 14px 16px; }
            .adm-d-combo-name { font-size: 0.95rem; font-weight: 800; color: #1E1B4B; margin: 0 0 6px; }
            .adm-d-combo-items-tag { font-size: 0.75rem; color: #6D28D9; background: #F5F3FF; border-radius: 8px; padding: 4px 10px; margin-bottom: 8px; display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .adm-d-combo-price-row { display: flex; align-items: center; gap: 8px; margin-bottom: 4px; }
            .adm-d-combo-price { font-size: 1.1rem; font-weight: 800; color: #7C3AED; }
            .adm-d-combo-orig-price { font-size: 0.82rem; color: #94A3B8; text-decoration: line-through; }
            .adm-d-combo-save { background: #ECFDF5; color: #059669; font-size: 0.72rem; font-weight: 700; border-radius: 12px; padding: 2px 8px; }
            .adm-d-combo-desc { font-size: 0.78rem; color: #64748B; margin-bottom: 10px; }
            .adm-d-combo-actions { display: flex; gap: 8px; }
            .adm-d-combo-btn-toggle { flex: 1; font-size: 0.78rem; font-weight: 700; padding: 7px 10px; border-radius: 999px; border: none; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 4px; transition: all 0.15s ease; }
            .adm-d-combo-btn-toggle.on { background: linear-gradient(135deg,#10B981,#059669); color: #fff; }
            .adm-d-combo-btn-toggle.off { background: #E2E8F0; color: #64748B; }
            .adm-d-combo-btn-del { width: 34px; height: 34px; border-radius: 50%; border: 1.5px solid #EF4444; color: #EF4444; background: #FEF2F2; display: flex; align-items: center; justify-content: center; font-size: 0.85rem; cursor: pointer; transition: all 0.15s ease; text-decoration: none; flex-shrink: 0; }
            .adm-d-combo-btn-del:hover { background: #EF4444; color: #fff; }
            .adm-d-empty-state { text-align: center; padding: 60px 20px; color: #94A3B8; }
            .adm-d-empty-state i { font-size: 3.5rem; color: #DDD6FE; display: block; margin-bottom: 12px; }
        }
        .combo-builder {
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 40%, #0f3460 100%);
            border-radius: 20px; padding: 2rem; color: white; position: relative; overflow: hidden;
        }
        .combo-builder::before {
            content: ""; position: absolute; top: -50%; right: -10%; width: 350px; height: 350px;
            background: radial-gradient(circle, rgba(255,69,0,0.15) 0%, transparent 70%);
            border-radius: 50%; pointer-events: none;
        }
        .food-card-select {
            background: rgba(255,255,255,0.07); border: 2px solid rgba(255,255,255,0.1);
            border-radius: 14px; padding: 0.8rem 1rem; cursor: pointer; transition: all 0.25s ease;
            display: flex; align-items: center; gap: 0.75rem; user-select: none; margin-bottom: 0.5rem;
        }
        .food-card-select:hover { background: rgba(255,255,255,0.13); border-color: rgba(255,140,0,0.5); transform: translateX(4px); }
        .food-card-select.selected { background: linear-gradient(135deg, rgba(255,69,0,0.3), rgba(255,140,0,0.2)); border-color: #ff8c00; box-shadow: 0 0 15px rgba(255,140,0,0.25); }
        .food-card-select input[type="checkbox"] { display: none; }
        .check-indicator { width: 26px; height: 26px; border-radius: 50%; border: 2px solid rgba(255,255,255,0.3); display: flex; align-items: center; justify-content: center; font-size: 14px; flex-shrink: 0; transition: all 0.2s; }
        .food-card-select.selected .check-indicator { background: #ff8c00; border-color: #ff8c00; color: white; }
        .food-price-tag { margin-left: auto; font-weight: 600; color: #ffc107; font-size: 0.9rem; white-space: nowrap; }
        .price-preview-box { background: rgba(255,255,255,0.08); border: 2px dashed rgba(255,255,255,0.2); border-radius: 16px; padding: 1.5rem; text-align: center; transition: all 0.3s ease; }
        .price-preview-box.active { border-color: #ff8c00; background: rgba(255,140,0,0.1); }
        .price-original { font-size: 1.1rem; color: rgba(255,255,255,0.5); text-decoration: line-through; }
        .price-final { font-size: 2.5rem; font-weight: 700; color: #ff8c00; line-height: 1; }
        .price-saving { font-size: 0.85rem; color: #4caf50; font-weight: 500; }
        .discount-slider-wrap input[type="range"] { -webkit-appearance: none; width: 100%; height: 6px; border-radius: 3px; background: linear-gradient(to right, #ff8c00 0%, #ff8c00 var(--pct, 0%), rgba(255,255,255,0.15) var(--pct, 0%), rgba(255,255,255,0.15) 100%); outline: none; cursor: pointer; }
        .discount-slider-wrap input[type="range"]::-webkit-slider-thumb { -webkit-appearance: none; width: 22px; height: 22px; border-radius: 50%; background: #ff8c00; box-shadow: 0 0 8px rgba(255,140,0,0.6); cursor: pointer; }
        .combo-card { background: white; border-radius: 16px; border: none; box-shadow: 0 4px 20px rgba(0,0,0,0.07); transition: all 0.25s ease; overflow: hidden; }
        .combo-card:hover { transform: translateY(-3px); box-shadow: 0 8px 30px rgba(0,0,0,0.12); }
        .badge-set { background: linear-gradient(135deg, #ff4500, #ff8c00); color: white; border-radius: 20px; padding: 4px 12px; font-size: 0.75rem; font-weight: 600; }
        .savings-pill { background: #e8f5e9; color: #2e7d32; border-radius: 20px; padding: 3px 10px; font-size: 0.75rem; font-weight: 600; }
        .items-chain { font-size: 0.8rem; color: #666; background: #f8f9fa; border-radius: 8px; padding: 0.4rem 0.8rem; }
        .section-divider { display: flex; align-items: center; gap: 1rem; margin: 2.5rem 0 1.5rem; }
        .section-divider hr { flex: 1; border-color: #dee2e6; margin: 0; }
        .section-divider span { font-weight: 600; font-size: 1.05rem; color: #333; white-space: nowrap; }
        .category-group-label { font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; color: rgba(255,255,255,0.4); padding: 0.3rem 0 0.2rem; }
        .btn-create-set { background: linear-gradient(135deg, #ff4500, #ff8c00); border: none; color: white; font-weight: 600; border-radius: 12px; padding: 0.85rem 1.5rem; width: 100%; font-size: 1rem; transition: all 0.25s; }
        .btn-create-set:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(255,69,0,0.4); color: white; }
        .btn-create-set:disabled { opacity: 0.5; cursor: not-allowed; transform: none; }

        /* ============================================================
           MOBILE-ONLY STYLES (<= 767px) FOR ADMIN_COMBO.PHP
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
            .adm-m-header .header-left { display: flex; align-items: center; gap: 8px; min-width: 0; }
            .adm-m-header .btn-hamburger {
                background: rgba(255,255,255,0.2); border: none; color: #fff;
                border-radius: 10px; width: 34px; height: 34px;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.25rem; line-height: 1; flex-shrink: 0;
            }
            .adm-m-header .brand-link { display: flex; align-items: center; gap: 6px; text-decoration: none; min-width: 0; }
            .adm-m-header .brand-text {
                font-family: 'Kanit', sans-serif;
                font-size: 1.1rem; font-weight: 700; color: #fff; letter-spacing: -0.3px; white-space: nowrap;
            }
            .adm-m-header .brand-text span { color: #FCD34D; }
            .adm-m-header .header-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; position: relative; }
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
                box-shadow: 0 2px 8px rgba(252,211,77,0.4); flex-shrink: 0;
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
            .mobile-notif-btn-all:active { background: #B91C1C; }

            /* === OFFCANVAS SIDEBAR (Dark Navy Mobile Sidebar) === */
            #adminSidebarOffcanvas.offcanvas {
                background: #0f172a !important; color: #ffffff !important;
                width: 285px !important; border-right: 1px solid rgba(255, 255, 255, 0.08);
                box-shadow: 10px 0 30px rgba(0,0,0,0.5); z-index: 1090 !important;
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

            .adm-m-btn-group {
                display: flex; align-items: center; gap: 6px; flex-wrap: wrap; width: 100%; margin-top: 4px;
            }
            .adm-m-btn-action {
                border-radius: 999px; padding: 5px 10px; font-size: 0.68rem; font-weight: 700;
                text-decoration: none; display: inline-flex; align-items: center; gap: 4px;
                white-space: nowrap; transition: transform 0.1s ease;
            }
            .adm-m-btn-action.white { background: #F5F3FF; border: 1px solid #DDD6FE; color: #6D28D9; }
            .adm-m-btn-action.dark { background: #1e1b4b; border: 1px solid #312e81; color: #ffffff; }

            /* === MOBILE COMBO BUILDER CARD (Dark Navy Theme) === */
            .adm-m-combo-card {
                background: #0f172a; border-radius: 20px;
                border: 1.5px solid #1e293b;
                box-shadow: 0 10px 30px rgba(15,23,42,0.4);
                padding: 16px 14px; margin-bottom: 14px;
                color: #ffffff; width: 100%; box-sizing: border-box;
            }
            .adm-m-combo-header {
                display: flex; align-items: center; gap: 10px; margin-bottom: 14px;
            }
            .adm-m-combo-header i {
                font-size: 1.3rem; color: #ff8c00;
                background: rgba(255,140,0,0.15); width: 36px; height: 36px;
                border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
            }
            .adm-m-combo-title { font-size: 0.98rem; font-weight: 800; color: #ff8c00; margin: 0; line-height: 1.2; }
            .adm-m-combo-subtitle { font-size: 0.68rem; color: #94a3b8; margin: 2px 0 0; }

            .adm-m-form-group-dark { margin-bottom: 12px; }
            .adm-m-form-group-dark label {
                font-size: 0.72rem; font-weight: 700; color: #cbd5e1; margin-bottom: 4px; display: block;
            }
            .adm-m-input-wrap { position: relative; width: 100%; }
            .adm-m-input-icon {
                position: absolute; left: 12px; top: 50%; transform: translateY(-50%);
                color: #64748b; font-size: 0.9rem; pointer-events: none;
            }
            .adm-m-dark-input {
                background: #1e293b !important; border: 1px solid #334155 !important;
                color: #ffffff !important; border-radius: 14px !important;
                padding: 9px 12px 9px 36px !important; font-size: 0.82rem !important;
                width: 100%; box-sizing: border-box;
            }
            .adm-m-dark-input::placeholder { color: #64748b !important; }
            .adm-m-dark-input:focus {
                border-color: #ff8c00 !important; box-shadow: 0 0 0 3px rgba(255,140,0,0.2) !important;
            }
            textarea.adm-m-dark-input { padding-top: 10px !important; }

            .adm-m-item-select-list {
                display: flex; flex-direction: column; gap: 8px;
                max-height: 320px; overflow-y: auto; padding-right: 2px; margin-bottom: 12px;
            }
            .adm-m-item-card {
                background: #1e293b; border: 1.5px solid #334155;
                border-radius: 14px; padding: 10px 12px; cursor: pointer;
                display: flex; align-items: center; justify-content: space-between;
                transition: all 0.2s ease; user-select: none;
            }
            .adm-m-item-card.selected {
                background: linear-gradient(135deg, rgba(255,69,0,0.25) 0%, rgba(255,140,0,0.15) 100%);
                border-color: #ff8c00; box-shadow: 0 0 12px rgba(255,140,0,0.25);
            }
            .adm-m-item-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
            .adm-m-check-circle {
                width: 24px; height: 24px; border-radius: 50%;
                border: 2px solid #475569; display: flex; align-items: center;
                justify-content: center; font-size: 0.75rem; color: transparent;
                flex-shrink: 0; transition: all 0.2s ease;
            }
            .adm-m-item-card.selected .adm-m-check-circle {
                background: #ff8c00; border-color: #ff8c00; color: #ffffff;
            }
            .adm-m-item-name {
                font-size: 0.82rem; font-weight: 600; color: #ffffff;
                white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            }
            .adm-m-item-price { font-size: 0.85rem; font-weight: 800; color: #f59e0b; flex-shrink: 0; }

            .adm-m-btn-submit-combo {
                background: linear-gradient(135deg, #ff4500 0%, #ff8c00 100%);
                color: #ffffff; font-weight: 800; font-size: 0.9rem; border: none;
                border-radius: 999px; padding: 12px; width: 100%; display: flex;
                align-items: center; justify-content: center; gap: 8px;
                box-shadow: 0 6px 20px rgba(255,69,0,0.4); margin-top: 10px;
                transition: opacity 0.2s ease;
            }
            .adm-m-btn-submit-combo:disabled { opacity: 0.4; cursor: not-allowed; box-shadow: none; }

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
        }
        @media (min-width: 768px) {
            .adm-mobile-wrap { display: none !important; }
            .adm-desktop-wrap { display: block !important; }

            /* ================================================================
               DESKTOP OVERRIDE — admin_combo.php — TwoFood Admin Purple/Orange
               All rules scoped inside @media (min-width:768px) — Mobile safe
               ================================================================ */

            body { background: #F5F3FF !important; font-family: 'Prompt', sans-serif; }

            /* --- Navbar --- */
            .adm-desktop-wrap .navbar.bg-dark {
                background: linear-gradient(135deg, #1e1b4b 0%, #2d2360 100%) !important;
                border-bottom: 1px solid rgba(255,255,255,0.06);
                box-shadow: 0 4px 20px rgba(0,0,0,0.25) !important;
                padding-top: 0 !important;
                padding-bottom: 0 !important;
                min-height: 68px;
            }
            .adm-desktop-wrap .navbar .container {
                max-width: 1440px;
                padding: 0 28px;
                min-height: 68px;
                display: flex;
                align-items: center;
            }
            .adm-desktop-wrap .navbar-brand {
                font-size: 1.4rem !important;
                letter-spacing: -0.5px;
                gap: 8px;
                padding: 0;
                margin-right: 28px;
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
            .adm-desktop-wrap .navbar .btn-outline-light {
                font-size: 0.82rem;
                border-radius: 20px;
                padding: 6px 14px;
            }

            /* --- Container --- */
            .adm-desktop-wrap .container.my-5 {
                max-width: 1400px !important;
                margin-top: 36px !important;
                margin-bottom: 36px !important;
            }

            /* --- Page header --- */
            .adm-desktop-wrap .container.my-5 > .d-flex:first-child h3 {
                font-size: 1.5rem;
                font-weight: 800;
                color: #1e1b4b;
            }
            .adm-desktop-wrap .container.my-5 > .d-flex:first-child small { font-size: 0.88rem; color: #64748b; }
            .adm-desktop-wrap .container.my-5 > .d-flex:first-child .btn-outline-secondary {
                font-size: 0.88rem;
                padding: 8px 18px;
                border-radius: 12px;
                border-color: #CBD5E1;
                color: #475569;
                transition: all 0.15s ease;
            }
            .adm-desktop-wrap .container.my-5 > .d-flex:first-child .btn-outline-secondary:hover { background: #F1F5F9; }

            /* --- Alert messages --- */
            .adm-desktop-wrap .alert-danger {
                border-radius: 12px !important;
                border-left: 4px solid #EF4444 !important;
                background: #FEF2F2;
            }
            .adm-desktop-wrap .alert-success {
                border-radius: 12px !important;
                border-left: 4px solid #10B981 !important;
                background: #ECFDF5;
            }
            .adm-desktop-wrap .alert-info {
                border-radius: 12px !important;
                border-left: 4px solid #3B82F6 !important;
            }

            /* --- Combo Builder card override --- */
            .adm-desktop-wrap .combo-builder {
                background: linear-gradient(135deg, #1a1a2e 0%, #16213e 40%, #0f3460 100%) !important;
                border-radius: 24px !important;
                padding: 2rem !important;
                border: 1px solid rgba(255,255,255,0.06);
                box-shadow: 0 8px 40px rgba(15,23,42,0.35) !important;
            }

            /* Form controls inside combo builder */
            .adm-desktop-wrap .combo-builder .form-control {
                border-radius: 10px !important;
                padding: 10px 14px !important;
                font-size: 0.9rem;
                transition: border-color 0.2s ease, box-shadow 0.2s ease;
            }
            .adm-desktop-wrap .combo-builder .form-control:focus {
                box-shadow: 0 0 0 3px rgba(255,140,0,0.25) !important;
                border-color: #ff8c00 !important;
            }

            /* Food selection list */
            .adm-desktop-wrap .combo-builder .food-card-select {
                background: rgba(255,255,255,0.06) !important;
                border-radius: 12px !important;
                padding: 10px 14px !important;
                transition: all 0.2s ease;
            }
            .adm-desktop-wrap .combo-builder .food-card-select:hover {
                background: rgba(255,255,255,0.12) !important;
                border-color: rgba(255,140,0,0.6) !important;
            }
            .adm-desktop-wrap .combo-builder .food-card-select.selected {
                background: linear-gradient(135deg, rgba(255,69,0,0.28), rgba(255,140,0,0.18)) !important;
                border-color: #ff8c00 !important;
                box-shadow: 0 0 16px rgba(255,140,0,0.22) !important;
            }

            /* Price preview box */
            .adm-desktop-wrap .price-preview-box {
                border-radius: 16px !important;
                padding: 1.5rem !important;
            }

            /* Create button */
            .adm-desktop-wrap .btn-create-set {
                border-radius: 14px !important;
                padding: 14px !important;
                font-size: 1rem !important;
                font-weight: 800 !important;
                box-shadow: 0 6px 24px rgba(255,69,0,0.35) !important;
                transition: transform 0.15s ease, box-shadow 0.15s ease !important;
            }
            .adm-desktop-wrap .btn-create-set:hover:not(:disabled) {
                transform: translateY(-2px) !important;
                box-shadow: 0 10px 28px rgba(255,69,0,0.45) !important;
            }

            /* --- Section divider --- */
            .adm-desktop-wrap .section-divider {
                margin: 2.5rem 0 1.5rem !important;
            }
            .adm-desktop-wrap .section-divider hr { border-color: #DDD6FE !important; }
            .adm-desktop-wrap .section-divider span {
                font-size: 1rem !important;
                font-weight: 800 !important;
                color: #1e1b4b !important;
            }

            /* --- Combo cards (list) --- */
            .adm-desktop-wrap .combo-card {
                border-radius: 20px !important;
                border: 1px solid #EDE9FE !important;
                box-shadow: 0 4px 24px rgba(108,43,217,0.07) !important;
                transition: transform 0.2s ease, box-shadow 0.2s ease !important;
            }
            .adm-desktop-wrap .combo-card:hover {
                transform: translateY(-4px) !important;
                box-shadow: 0 10px 32px rgba(108,43,217,0.13) !important;
            }
            .adm-desktop-wrap .combo-card > div:last-child { padding: 18px 18px 16px !important; }
            .adm-desktop-wrap .combo-card h6.fw-bold { font-size: 0.98rem !important; color: #1e1b4b !important; }
            .adm-desktop-wrap .combo-card .fw-bold.text-danger.fs-6 {
                font-size: 1.1rem !important;
                font-weight: 800 !important;
                color: #EF4444 !important;
            }
            .adm-desktop-wrap .combo-card .items-chain {
                font-size: 0.78rem;
                background: #F5F3FF;
                border-radius: 8px;
                color: #6D28D9;
                padding: 5px 10px;
            }
            .adm-desktop-wrap .combo-card .savings-pill {
                background: #ECFDF5;
                color: #059669;
                font-weight: 700;
                border-radius: 20px;
                padding: 3px 10px;
                font-size: 0.75rem;
            }
            .adm-desktop-wrap .combo-card .btn-success.rounded-pill {
                background: linear-gradient(135deg, #10B981, #059669) !important;
                border: none !important;
                font-weight: 700;
                transition: transform 0.15s ease;
            }
            .adm-desktop-wrap .combo-card .btn-success.rounded-pill:hover { transform: translateY(-1px); }
            .adm-desktop-wrap .combo-card .btn-outline-danger.rounded-pill {
                border: 1.5px solid #EF4444;
                color: #EF4444;
                transition: all 0.15s ease;
            }
            .adm-desktop-wrap .combo-card .btn-outline-danger.rounded-pill:hover {
                background: #EF4444;
                color: #fff;
            }

            /* Image area on combo card */
            .adm-desktop-wrap .combo-card > div:first-child {
                height: 170px !important;
                overflow: hidden;
                border-radius: 20px 20px 0 0;
            }
            .adm-desktop-wrap .combo-card > div:first-child img {
                transition: transform 0.4s ease;
            }
            .adm-desktop-wrap .combo-card:hover > div:first-child img {
                transform: scale(1.06);
            }

            /* Empty state */
            .adm-desktop-wrap .text-center.py-5.text-muted .bi-gift {
                color: #DDD6FE !important;
            }
        }
    </style>
</head>
<body>

<!-- DESKTOP WRAPPER (>= 768px) -->
<div class="adm-desktop-wrap">
    <!-- Top Navbar -->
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
                    <input type="text" placeholder="ค้นหาเมนู, หมวดหมู่, หรือรหัสสินค้า..." class="adm-d-search-input">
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
                    <div class="adm-d-avatar"><?= mb_substr($_SESSION['fullname'] ?? 'แ', 0, 1, 'UTF-8'); ?></div>
                    <div class="adm-d-user-info">
                        <span class="adm-d-user-name"><?= htmlspecialchars($_SESSION['fullname'] ?? 'Admin TwoFood'); ?></span>
                        <span class="adm-d-user-role">ผู้ดูแลระบบ</span>
                    </div>
                    <i class="bi bi-chevron-down adm-d-drop-icon"></i>
                </div>
            </div>
        </div>
    </header>

    <!-- Layout: Sidebar + Main -->
    <div class="adm-d-layout">
        <!-- Sidebar -->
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
                <li class="adm-d-menu-item">
                    <a href="admin_foods.php">
                        <i class="bi bi-shop"></i>
                        <span>จัดการเมนูอาหาร</span>
                    </a>
                </li>
                <li class="adm-d-menu-item active">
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

        <!-- Main Content -->
        <div class="adm-d-main-wrapper">
            <main class="adm-d-main-content">

                <!-- Page Header -->
                <div class="adm-d-header-card">
                    <div class="adm-d-header-left">
                        <div class="adm-d-header-icon"><i class="bi bi-gift-fill"></i></div>
                        <div>
                            <h3 class="adm-d-header-title">จัดเซ็ตสุดคุ้ม</h3>
                            <div class="adm-d-header-sub">สร้างและจัดการเซ็ตเมนูสุดคุ้ม เพิ่มยอดขายได้มากขึ้น</div>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <a href="#createForm" class="btn-create-new">
                            <i class="bi bi-plus-lg"></i> สร้างเซ็ตใหม่
                        </a>
                        <a href="admin_dashboard.php" class="btn-back-dash">
                            <i class="bi bi-arrow-left"></i> กลับ Dashboard
                        </a>
                    </div>
                </div>

                <?php if (!empty($errors)): ?>
                    <div class="adm-d-alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
                <?php endif; ?>
                <?php if ($success): ?>
                    <div class="adm-d-alert-success">✅ <?= htmlspecialchars($success) ?></div>
                <?php endif; ?>
                <?php if (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
                    <div class="adm-d-alert-info"><i class="bi bi-trash-fill me-2"></i>ลบเซ็ตเรียบร้อยแล้ว</div>
                <?php endif; ?>

                <!-- 3-Column Grid: Form | Food Selection | Preview -->
                <div class="adm-d-combo-grid" id="createForm">

                    <!-- LEFT: Form Card -->
                    <div class="adm-d-form-card">
                        <div class="adm-d-form-card-header">
                            <i class="bi bi-pencil-square"></i>
                            <h5 class="adm-d-form-card-title">สร้าง / แก้ไขเซ็ตสุดคุ้ม</h5>
                        </div>
                        <div class="adm-d-form-card-body">
                            <form action="admin_combo.php" method="POST" enctype="multipart/form-data" id="comboForm">
                                <?= csrf_field(); ?>
                                <input type="hidden" name="action" value="add_combo">

                                <!-- ชื่อเซ็ต -->
                                <div style="margin-bottom:14px;">
                                    <label class="adm-d-form-label">ชื่อเซ็ต <span style="color:#EF4444;">*</span></label>
                                    <div style="position:relative;">
                                        <i class="bi bi-tag" style="position:absolute;left:11px;top:50%;transform:translateY(-50%);color:#A78BFA;font-size:0.9rem;"></i>
                                        <input type="text" name="combo_name" id="combo_name" class="adm-d-form-control" placeholder="เช่น เซ็ตข้าวผัด + น้ำอัดลม" style="padding-left:34px;" maxlength="50" oninput="updatePricePreview()">
                                    </div>
                                    <small style="color:#94A3B8;font-size:0.72rem;float:right;"><span id="nameCount">0</span>/50</small>
                                </div>

                                <!-- คำอธิบาย -->
                                <div style="margin-bottom:14px;">
                                    <label class="adm-d-form-label">คำอธิบาย (ไม่บังคับ)</label>
                                    <textarea name="description" class="adm-d-form-control adm-d-form-textarea" rows="2" placeholder="เช่น เซ็ตนี้ครบรส อร่อยมาก ฟินทุกคำ" maxlength="100"></textarea>
                                    <small style="color:#94A3B8;font-size:0.72rem;">0/100</small>
                                </div>

                                <!-- อัปโหลดรูปภาพ -->
                                <div style="margin-bottom:14px;">
                                    <label class="adm-d-form-label">รูปภาพเซ็ต (ไม่บังคับ) <span style="background:#7C3AED;color:#fff;font-size:0.68rem;padding:2px 8px;border-radius:999px;cursor:pointer;" onclick="document.getElementById('imageUpload').click()">+ เลือกรูป</span></label>
                                    <div class="adm-d-upload-area" onclick="document.getElementById('imageUpload').click()" id="uploadArea">
                                        <i class="bi bi-cloud-upload-fill"></i>
                                        <div class="upload-text">คลิกเพื่ออัปโหลดรูปภาพ</div>
                                        <div class="upload-hint">หรือ ลากและวางไฟล์ (JPG, PNG) ขนาดไม่เกิน 5MB</div>
                                        <img id="comboPreview" class="adm-d-upload-preview d-none">
                                    </div>
                                    <input type="file" name="image" id="imageUpload" class="d-none" accept="image/*" onchange="previewCombo(event)">
                                </div>

                                <!-- ส่วนลด -->
                                <div style="margin-bottom:14px;">
                                    <label class="adm-d-form-label">ส่วนลด (%)</label>
                                    <div class="adm-d-discount-wrap">
                                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                                            <div>
                                                <div class="adm-d-discount-pct" id="discountDisplay">1%</div>
                                                <div class="adm-d-discount-label">เปอร์เซ็นต์ส่วนลด</div>
                                            </div>
                                            <div style="text-align:right;">
                                                <div style="font-size:0.72rem;color:#94A3B8;">1%</div>
                                                <div style="font-size:0.72rem;color:#94A3B8;">min</div>
                                            </div>
                                            <div style="text-align:right;">
                                                <div style="font-size:0.72rem;color:#94A3B8;">50%</div>
                                                <div style="font-size:0.72rem;color:#94A3B8;">max</div>
                                            </div>
                                        </div>
                                        <div class="discount-slider-wrap">
                                            <input type="range" name="discount_pct" id="discountSlider" min="1" max="99" step="1" value="1">
                                        </div>
                                    </div>
                                </div>

                                <!-- ราคารวม Preview -->
                                <div class="adm-d-price-box" id="pricePreview" style="margin-bottom:14px;">
                                    <div class="adm-d-price-row">
                                        <span class="adm-d-price-label">ราคารวมก่อนลด</span>
                                        <span class="adm-d-price-original" id="priceOriginal">—</span>
                                    </div>
                                    <div class="adm-d-price-row" style="border-bottom:none;margin-bottom:0;">
                                        <span class="adm-d-price-label" style="font-weight:700;color:#1E1B4B;">ราคาเซ็ตหลังลด</span>
                                        <span class="adm-d-price-final" id="priceFinal">฿0</span>
                                    </div>
                                    <div style="text-align:right;margin-top:4px;">
                                        <span class="adm-d-price-save" id="priceSaving"></span>
                                    </div>
                                </div>

                                <!-- Submit -->
                                <button type="submit" class="adm-d-btn-submit" id="submitBtn" disabled>
                                    <i class="bi bi-floppy-fill"></i> บันทึกเซ็ตสุดคุ้ม
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- CENTER: Food Selection Card -->
                    <div class="adm-d-select-card">
                        <div class="adm-d-select-header">
                            <div class="adm-d-select-header-left">
                                <i class="bi bi-list-check"></i>
                                <h5 class="adm-d-select-header-title">รายการในเซ็ต</h5>
                            </div>
                            <div class="adm-d-search-wrap">
                                <i class="bi bi-search"></i>
                                <input type="text" class="adm-d-select-search" placeholder="ค้นหาเมนู..." oninput="filterFoodItems(this.value)" id="foodSearchInput">
                            </div>
                        </div>
                        <div class="adm-d-select-body" id="foodSelectBody">
                            <?php
                            $grouped = [];
                            foreach ($available_foods as $f) { $grouped[$f['category']][] = $f; }
                            $catLabels = ['main'=>'🍚 ของคาว / อาหารหลัก','drink'=>'🥤 น้ำ / เครื่องดื่ม','dessert'=>'🧁 ของหวาน','snack'=>'🍟 สแน็ค / ทานเล่น'];
                            foreach ($grouped as $cat => $items):
                            ?>
                                <div class="category-group-label"><?= $catLabels[$cat] ?? $cat ?></div>
                                <?php foreach ($items as $item): 
                                    $item_thumb = get_combo_food_img_url($item['image'] ?? null);
                                ?>
                                    <div class="adm-d-food-item" id="label_<?= $item['food_id'] ?>" data-name="<?= mb_strtolower(htmlspecialchars($item['food_name']), 'UTF-8') ?>" onclick="toggleItem(<?= $item['food_id'] ?>, <?= $item['price'] ?>, '<?= addslashes($item_thumb) ?>', '<?= addslashes(htmlspecialchars($item['food_name'])) ?>')">
                                        <input type="checkbox" name="item_ids[]" value="<?= $item['food_id'] ?>" id="chk_<?= $item['food_id'] ?>" style="display:none;" form="comboForm">
                                        <div class="adm-d-food-check" id="chk_ind_<?= $item['food_id'] ?>"><i class="bi bi-check"></i></div>
                                        <img src="<?= $item_thumb ?>" class="adm-d-food-img" alt="<?= htmlspecialchars($item['food_name']) ?>" onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=80&auto=format&fit=crop'">
                                        <span class="adm-d-food-name"><?= htmlspecialchars($item['food_name']) ?></span>
                                        <span class="adm-d-food-price">฿<?= number_format($item['price'], 0) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </div>
                        <div class="adm-d-select-footer">
                            <span class="adm-d-select-count" id="selectedCount">เลือก 0 รายการ</span>
                            <button type="button" class="adm-d-btn-clear" onclick="clearSelection()"><i class="bi bi-x-circle me-1"></i>ล้างการเลือก</button>
                        </div>
                    </div>

                    <!-- RIGHT: Preview + Stats -->
                    <div>
                        <!-- Preview Card -->
                        <div class="adm-d-preview-card">
                            <div class="adm-d-preview-img-wrap">
                                <img id="previewCardImg" src="https://images.unsplash.com/photo-1565299585323-38d6b0865b47?q=80&w=400&auto=format&fit=crop" class="adm-d-preview-img" alt="preview">
                                <div class="adm-d-preview-overlay"></div>
                                <div class="adm-d-preview-disc" id="previewDiscBadge">-1%</div>
                                <div class="adm-d-preview-crown">👑</div>
                            </div>
                            <div class="adm-d-preview-body">
                                <h4 class="adm-d-preview-name" id="previewName">ชื่อเซ็ต...</h4>
                                <div class="adm-d-preview-items" id="previewItems">กรอกชื่อเซ็ตและเลือกรายการ</div>
                                <div class="adm-d-preview-price" id="previewPrice">฿0</div>
                                <div class="adm-d-preview-orig" id="previewOrig"></div>
                                <button class="adm-d-preview-btn"><i class="bi bi-eye me-1"></i> ดูรายละเอียด</button>
                            </div>
                        </div>

                        <!-- Summary Stats -->
                        <div class="adm-d-stats-card">
                            <div class="adm-d-stats-header"><i class="bi bi-bar-chart-fill" style="color:#7C3AED;"></i> สรุปรายการเซ็ต</div>
                            <?php
                            $totalCombos  = count($combos);
                            $totalRevenue = array_sum(array_column($combos, 'price'));
                            $totalSavings = array_sum(array_map(fn($c) => max(0, $c['original_price'] - $c['price']), $combos));
                            $totalOrders  = $totalRevenue; // placeholder
                            ?>
                            <div class="adm-d-stats-row">
                                <span class="adm-d-stats-label">จำนวนเซ็ตทั้งหมด</span>
                                <span class="adm-d-stats-value"><?= $totalCombos ?></span>
                            </div>
                            <div class="adm-d-stats-row">
                                <span class="adm-d-stats-label">ยอดขายรวม</span>
                                <span class="adm-d-stats-value">฿<?= number_format($totalRevenue, 0) ?></span>
                            </div>
                            <div class="adm-d-stats-row">
                                <span class="adm-d-stats-label">ส่วนลดรวม</span>
                                <span class="adm-d-stats-value" style="color:#10B981;">฿<?= number_format($totalSavings, 0) ?></span>
                            </div>
                            <div class="adm-d-stats-row">
                                <span class="adm-d-stats-label">ยอดสั่งซื้อจากเซ็ต</span>
                                <span class="adm-d-stats-value">฿<?= number_format($totalRevenue, 0) ?></span>
                            </div>
                        </div>

                        <!-- Tip Box -->
                        <div class="adm-d-tip-box">
                            <i class="bi bi-lightbulb-fill me-1"></i>
                            ควรเลือกเมนูที่ขายดีและเป็นคู่กันเพื่อดึงดูดลูกค้า เพิ่มความคุ้มค่าให้กับเซ็ตของคุณ
                        </div>
                    </div>
                </div>

                <!-- Combo List Section -->
                <div class="adm-d-section-header">
                    <i class="bi bi-collection-fill" style="color:#7C3AED;font-size:1.15rem;"></i>
                    <span class="adm-d-section-title">รายการเซ็ตสุดคุ้ม</span>
                    <span class="adm-d-section-count"><?= count($combos) ?> เซ็ต</span>
                    <hr class="adm-d-section-line">
                </div>

                <?php if (empty($combos)): ?>
                    <div class="adm-d-empty-state">
                        <i class="bi bi-gift"></i>
                        <p>ยังไม่มีเซ็ตสุดคุ้ม — ลองสร้างเซ็ตแรกด้านบน!</p>
                    </div>
                <?php else: ?>
                    <div class="adm-d-combo-list">
                        <?php foreach ($combos as $combo):
                            $disc_pct = $combo['original_price'] > 0 ? round((1 - $combo['price'] / $combo['original_price']) * 100) : 0;
                            $saving   = $combo['original_price'] - $combo['price'];
                            $is_on    = ($combo['is_available'] ?? 1) == 1;
                        ?>
                        <div class="adm-d-combo-item">
                            <div class="adm-d-combo-img-wrap">
                                <img src="<?= !empty($combo['image']) ? 'uploads/'.htmlspecialchars($combo['image']) : 'https://images.unsplash.com/photo-1565299585323-38d6b0865b47?q=80&w=400&auto=format&fit=crop' ?>"
                                     class="adm-d-combo-img" alt="<?= htmlspecialchars($combo['food_name']) ?>"
                                     onerror="this.src='https://images.unsplash.com/photo-1565299585323-38d6b0865b47?q=80&w=400&auto=format&fit=crop';">
                                <?php if ($disc_pct > 0): ?>
                                    <div class="adm-d-combo-disc-badge">-<?= $disc_pct ?>%</div>
                                <?php endif; ?>
                                <?php if (!$is_on): ?>
                                    <div class="adm-d-combo-hidden-overlay">
                                        <span class="badge bg-secondary">ปิดซ่อน</span>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="adm-d-combo-body">
                                <h5 class="adm-d-combo-name"><?= htmlspecialchars($combo['food_name']) ?></h5>
                                <?php if (!empty($combo['items_list'])): ?>
                                    <span class="adm-d-combo-items-tag"><i class="bi bi-link-45deg me-1"></i><?= htmlspecialchars($combo['items_list']) ?></span>
                                <?php endif; ?>
                                <div class="adm-d-combo-price-row">
                                    <span class="adm-d-combo-price">฿<?= number_format($combo['price'], 0) ?></span>
                                    <?php if ($combo['original_price'] > $combo['price']): ?>
                                        <span class="adm-d-combo-orig-price">฿<?= number_format($combo['original_price'], 0) ?></span>
                                    <?php endif; ?>
                                    <?php if ($saving > 0): ?>
                                        <span class="adm-d-combo-save">ประหยัด ฿<?= number_format($saving, 0) ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($combo['description'])): ?>
                                    <p class="adm-d-combo-desc"><?= htmlspecialchars($combo['description']) ?></p>
                                <?php endif; ?>
                                <div class="adm-d-combo-actions">
                                    <form method="POST" action="admin_foods.php" style="display:inline;">
                                        <?= csrf_field(); ?>
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="food_id" value="<?= $combo['food_id']; ?>">
                                        <button type="submit" class="adm-d-combo-btn-toggle <?= $is_on ? 'on' : 'off' ?>" style="border:none;">
                                            <i class="bi <?= $is_on ? 'bi-check-circle-fill' : 'bi-eye-slash-fill' ?>"></i>
                                            <?= $is_on ? 'เปิดขายอยู่' : 'ปิดซ่อนอยู่' ?>
                                        </button>
                                    </form>
                                    <form method="POST" action="admin_combo.php" style="display:inline;" onsubmit="return confirm('ยืนยันลบเซ็ตนี้?');">
                                        <?= csrf_field(); ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="food_id" value="<?= $combo['food_id']; ?>">
                                        <button type="submit" class="adm-d-combo-btn-del border-0" title="ลบเซ็ตนี้">
                                            <i class="bi bi-trash-fill"></i>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

            </main>
        </div>
    </div>
</div>
<!-- /DESKTOP WRAPPER -->

<!-- MOBILE WRAPPER (<= 767px) -->
<div class="adm-mobile-wrap">
    <!-- Header -->
    <header class="adm-m-header">
        <div class="header-left">
            <button class="btn-hamburger" type="button" data-bs-toggle="offcanvas" data-bs-target="#adminSidebarOffcanvas" aria-controls="adminSidebarOffcanvas">
                <i class="bi bi-list"></i>
            </button>
            <a href="admin_dashboard.php" class="brand-link">
                <span class="brand-text">🍔 TwoFood <span>Admin</span></span>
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

    <!-- Offcanvas Sidebar -->
    <div class="offcanvas offcanvas-start" tabindex="-1" id="adminSidebarOffcanvas" aria-labelledby="adminSidebarOffcanvasLabel">
        <div class="offcanvas-header">
            <h5 class="offcanvas-title" id="adminSidebarOffcanvasLabel">🍔 TwoFood <span>Admin</span></h5>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body">
            <div class="adm-m-menu-list">
                <a href="admin_dashboard.php" class="adm-m-menu-item">
                    <i class="bi bi-speedometer2"></i>
                    <span>Dashboard</span>
                </a>
                <a href="admin_foods.php" class="adm-m-menu-item">
                    <i class="bi bi-card-list"></i>
                    <span>จัดการเมนูอาหาร</span>
                </a>
                <a href="admin_combo.php" class="adm-m-menu-item active">
                    <i class="bi bi-gift-fill"></i>
                    <span>เซ็ตสุดคุ้ม</span>
                </a>
                <a href="admin_students.php" class="adm-m-menu-item">
                    <i class="bi bi-people"></i>
                    <span>รายชื่อสมาชิก</span>
                </a>
                <a href="admin_reviews.php" class="adm-m-menu-item">
                    <i class="bi bi-star"></i>
                    <span>รีวิวจากลูกค้า</span>
                </a>
            </div>
        </div>
    </div>

    <!-- Main Container -->
    <main class="adm-m-main">
        <!-- Title Block -->
        <div class="adm-m-title-card">
            <div class="adm-m-title-top">
                <div class="adm-m-title-icon">
                    <i class="bi bi-gift-fill"></i>
                </div>
                <div class="adm-m-title-text">
                    <h2>แก้ไขสินค้า</h2>
                    <p>สร้างเมนู สินค้า ปรับข้อมูลสินค้า และตั้งค่ารายละเอียดต่าง ๆ</p>
                </div>
            </div>
            <div class="adm-m-btn-group">
                <a href="admin_dashboard.php" class="adm-m-btn-action white">
                    <i class="bi bi-arrow-left"></i> กลับ Dashboard
                </a>
                <a href="admin_foods.php" class="adm-m-btn-action dark">
                    <i class="bi bi-gift-fill"></i> จัดการเมนูอาหาร
                </a>
            </div>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger rounded-3 mb-3 p-2 small">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <?= implode("<br>", array_map("htmlspecialchars", $errors)) ?>
            </div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert-success rounded-3 mb-3 p-2 small">✅ <?= $success ?></div>
        <?php endif; ?>

        <!-- Dark Navy Combo Card -->
        <div class="adm-m-combo-card">
            <div class="adm-m-combo-header">
                <i class="bi bi-pencil-square"></i>
                <div>
                    <h3 class="adm-m-combo-title">ข้อมูลเซ็ต</h3>
                    <p class="adm-m-combo-subtitle">กรอกซื้อ + เลือกส่วนลด แล้วระบุรายละเอียดสินค้า</p>
                </div>
            </div>

            <form action="admin_combo.php" method="POST" enctype="multipart/form-data" id="comboFormM">
                <?= csrf_field(); ?>
                <input type="hidden" name="action" value="add_combo">

                <!-- Field 1: ชื่อเซ็ต -->
                <div class="adm-m-form-group-dark">
                    <label>ชื่อเซ็ต <span class="text-danger">*</span></label>
                    <div class="adm-m-input-wrap">
                        <i class="bi bi-tag adm-m-input-icon"></i>
                        <input type="text" name="combo_name" id="combo_name_m" class="adm-m-dark-input" placeholder="เช่น เซ็ตข้าวกะเพราหมูกรอบ ไข่ดาว" oninput="updatePricePreview()">
                    </div>
                </div>

                <!-- Field 2: คำอธิบาย -->
                <div class="adm-m-form-group-dark">
                    <label>คำอธิบาย (ไม่บังคับ)</label>
                    <div class="adm-m-input-wrap">
                        <i class="bi bi-file-earmark-text adm-m-input-icon"></i>
                        <textarea name="description" class="adm-m-dark-input" rows="2" placeholder="เช่น เซ็ตนี้อร่อย, เสิร์ฟพร้อมน้ำซุป ร้อนๆ หรือผัก"></textarea>
                    </div>
                </div>

                <!-- Field 3 & 4: ราคาปกติ & ราคาขายจริง -->
                <div class="row g-2 adm-m-form-group-dark">
                    <div class="col-6">
                        <label>ราคาปกติ (ผู้ต้นทุน)</label>
                        <div class="adm-m-input-wrap">
                            <i class="bi bi-coins adm-m-input-icon"></i>
                            <input type="text" id="priceOriginalM" class="adm-m-dark-input" value="100.00" readonly style="padding-right:26px !important;">
                            <span style="position:absolute; right:10px; top:50%; transform:translateY(-50%); color:#64748b; font-size:0.8rem; font-weight:700;">฿</span>
                        </div>
                    </div>
                    <div class="col-6">
                        <label>ราคาขายจริง <span class="text-danger">*</span></label>
                        <div class="adm-m-input-wrap">
                            <i class="bi bi-coins adm-m-input-icon"></i>
                            <input type="text" id="priceFinalM" class="adm-m-dark-input" value="70.00" readonly style="padding-right:26px !important;">
                            <span style="position:absolute; right:10px; top:50%; transform:translateY(-50%); color:#64748b; font-size:0.8rem; font-weight:700;">฿</span>
                        </div>
                    </div>
                    <div class="col-12">
                        <small id="priceSavingTextM" style="color:#94a3b8; font-size:0.68rem;">* เซ็ต 100 เหลือ 70</small>
                    </div>
                </div>

                <!-- Slider ส่วนลด -->
                <div class="adm-m-form-group-dark">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="mb-0">ส่วนลด (%)</label>
                        <span class="badge" style="background:rgba(255,140,0,0.3);color:#ff8c00; font-size:0.75rem;" id="discountDisplayM">10%</span>
                    </div>
                    <div class="discount-slider-wrap">
                        <input type="range" name="discount_pct" id="discountSliderM" min="1" max="99" value="10" step="1" oninput="syncSliderM(this.value)">
                    </div>
                </div>

                <!-- Field 5: หมวดหมู่อาหาร -->
                <div class="adm-m-form-group-dark">
                    <label>หมวดหมู่อาหาร <span class="text-danger">*</span></label>
                    <div class="adm-m-input-wrap">
                        <i class="bi bi-cup-hot adm-m-input-icon"></i>
                        <select class="adm-m-dark-input" style="appearance:none; padding-right:30px !important;">
                            <option value="main">ของคาว / อาหารหลัก</option>
                        </select>
                        <i class="bi bi-chevron-right" style="position:absolute; right:12px; top:50%; transform:translateY(-50%); color:#64748b; pointer-events:none; font-size:0.85rem;"></i>
                    </div>
                </div>

                <!-- Field 6: รูปภาพประกอบเมนู -->
                <div class="adm-m-form-group-dark">
                    <label>รูปภาพประกอบเมนู</label>
                    <div class="adm-m-input-wrap">
                        <i class="bi bi-image adm-m-input-icon"></i>
                        <div class="adm-m-dark-input d-flex align-items-center justify-content-between" style="padding: 6px 12px 6px 36px !important;">
                            <label for="image_m" class="btn btn-sm px-3 py-1 fw-bold text-white mb-0" style="background:#6D28D9; border-radius:10px; font-size:0.72rem; cursor:pointer;">เลือกไฟล์</label>
                            <span id="fileNameM" class="text-truncate small" style="color:#94a3b8; max-width:130px; font-size:0.72rem;">ไม่ได้เลือกไฟล์ใด</span>
                            <input type="file" name="image" id="image_m" class="d-none" accept="image/*" onchange="previewComboM(event)">
                        </div>
                    </div>
                </div>

                <!-- Preview Box -->
                <div class="text-center p-3 my-3" style="border: 1.5px dashed #334155; border-radius:16px; background: rgba(30,41,59,0.5);">
                    <div class="small" style="color:#94a3b8; font-size:0.75rem;"><i class="bi bi-image me-1"></i> ตัวอย่างรูปภาพ</div>
                    <div class="my-1 text-white-50" style="font-size:0.75rem;">-</div>
                    <img id="comboPreviewM" class="img-fluid rounded-3 my-2 d-none" style="width:100%; aspect-ratio:4/3; object-fit:cover; object-position:center;">
                    <div id="pricePreviewM" class="fw-bold fs-2" style="color:#ff8c00; font-family:'Kanit', sans-serif;">฿0</div>
                </div>

                <!-- Header Selection & Clear -->
                <div class="d-flex justify-content-between align-items-center my-2">
                    <span class="small fw-bold" id="selectedCountM" style="color:#cbd5e1; font-size:0.78rem;">เลือก 0 รายการ</span>
                    <button type="button" class="btn btn-sm text-white-50 p-0 text-decoration-none" style="font-size:0.75rem;" onclick="clearSelection()">
                        <i class="bi bi-x-circle me-1"></i> ล้างการเลือก
                    </button>
                </div>

                <!-- Items List -->
                <div class="adm-m-item-select-list">
                    <?php foreach ($available_foods as $item): 
                        $m_thumb = get_combo_food_img_url($item['image'] ?? null);
                    ?>
                        <div class="adm-m-item-card" id="m_card_<?= $item["food_id"] ?>" onclick="toggleItem(<?= $item["food_id"] ?>, <?= $item["price"] ?>, '<?= addslashes($m_thumb) ?>', '<?= addslashes(htmlspecialchars($item['food_name'])) ?>')">
                            <input type="checkbox" name="item_ids[]" value="<?= $item["food_id"] ?>" id="m_chk_<?= $item["food_id"] ?>" style="display:none;">
                            <div class="adm-m-item-left">
                                <div class="adm-m-check-circle"><i class="bi bi-check"></i></div>
                                <img src="<?= $m_thumb ?>" class="rounded-2 me-2" style="width:36px;height:36px;aspect-ratio:1/1;object-fit:cover;object-position:center;flex-shrink:0;" alt="" onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=80&auto=format&fit=crop';">
                                <div class="adm-m-item-name"><?= htmlspecialchars($item["food_name"]) ?></div>
                            </div>
                            <div class="adm-m-item-price">฿<?= number_format($item["price"], 0) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Submit Button -->
                <button type="submit" class="adm-m-btn-submit-combo" id="submitBtnM" disabled>
                    <i class="bi bi-floppy-fill"></i> สร้างเซ็ตสุดคุ้ม
                </button>
            </form>
        </div>

        <!-- Combos List Mobile -->
        <?php if (!empty($combos)): ?>
            <div class="d-flex align-items-center gap-2 mb-3 mt-4">
                <i class="bi bi-collection-fill text-danger"></i>
                <span class="fw-bold text-dark" style="font-size:0.9rem;">เซ็ตที่สร้างไว้แล้ว (<?= count($combos) ?> เซ็ต)</span>
            </div>
            <div class="d-flex flex-column gap-3 mb-4">
                <?php foreach ($combos as $combo):
                    $discount_pct = $combo["original_price"] > 0 ? round((1 - $combo["price"] / $combo["original_price"]) * 100) : 0;
                    $saving = $combo["original_price"] - $combo["price"];
                    $is_on = ($combo["is_available"] ?? 1) == 1;
                ?>
                <div class="bg-white rounded-4 p-3 shadow-sm border border-light">
                    <div class="d-flex gap-3 align-items-center mb-2">
                        <img src="<?= !empty($combo["image"]) ? "uploads/" . htmlspecialchars($combo["image"]) : "https://images.unsplash.com/photo-1565299585323-38d6b0865b47?q=80&w=400&auto=format&fit=crop" ?>"
                             class="rounded-3" style="width:65px; height:65px; aspect-ratio:1/1; object-fit:cover; object-position:center;"
                             onerror="this.src='https://images.unsplash.com/photo-1565299585323-38d6b0865b47?q=80&w=400&auto=format&fit=crop';">
                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex justify-content-between align-items-start">
                                <h6 class="fw-bold mb-0 text-dark text-truncate" style="font-size:0.88rem;"><?= htmlspecialchars($combo["food_name"]) ?></h6>
                                <span class="badge bg-danger rounded-pill" style="font-size:0.65rem;">🎁 เซ็ต</span>
                            </div>
                            <?php if (!empty($combo["items_list"])): ?>
                                <small class="text-muted d-block text-truncate" style="font-size:0.72rem;"><?= htmlspecialchars($combo["items_list"]) ?></small>
                            <?php endif; ?>
                            <div class="d-flex align-items-center gap-2 mt-1">
                                <?php if ($combo["original_price"] > $combo["price"]): ?>
                                    <small class="text-muted text-decoration-line-through" style="font-size:0.72rem;">฿<?= number_format($combo["original_price"], 0) ?></small>
                                <?php endif; ?>
                                <span class="fw-bold text-danger" style="font-size:0.88rem;">฿<?= number_format($combo["price"], 0) ?></span>
                            </div>
                        </div>
                    </div>
                    <div class="d-flex gap-2 mt-2">
                        <form method="POST" action="admin_foods.php" class="flex-fill">
                            <?= csrf_field(); ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="food_id" value="<?= $combo["food_id"] ?>">
                            <button type="submit" class="btn btn-sm <?= $is_on ? "btn-success" : "btn-secondary" ?> rounded-pill w-100 fw-bold border-0" style="font-size:0.72rem;">
                                <i class="bi <?= $is_on ? "bi-check-circle-fill" : "bi-eye-slash-fill" ?> me-1"></i>
                                <?= $is_on ? "เปิดขายอยู่" : "ปิดซ่อนอยู่" ?>
                            </button>
                        </form>
                        <form method="POST" action="admin_combo.php" onsubmit="return confirm('ยืนยันลบเซ็ตนี้?');">
                            <?= csrf_field(); ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="food_id" value="<?= $combo["food_id"] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3" style="font-size:0.72rem;">
                                <i class="bi bi-trash-fill"></i>
                            </button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>

    <!-- Bottom Navigation Bar (5 items) -->
    <nav class="adm-m-bottom-nav">
        <a href="admin_dashboard.php" class="adm-m-nav-item">
            <i class="bi bi-bar-chart-fill"></i>
            <span>Dashboard</span>
        </a>
        <a href="admin_foods.php" class="adm-m-nav-item active">
            <i class="bi bi-list-task"></i>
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
</div>
<!-- /MOBILE WRAPPER -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
let selectedItems = {};
let selectedItemDetails = {};
let hasCustomComboImage = false;

function toggleItem(foodId, price, imgUrl, foodName) {
    price = parseFloat(price);
    if (selectedItems[foodId] !== undefined) {
        delete selectedItems[foodId];
        delete selectedItemDetails[foodId];
        // หากไม่มีรูปอัปโหลด ให้เอารูปของรายการแรกที่เหลืออยู่
        if (!hasCustomComboImage) {
            const remaining = Object.values(selectedItemDetails);
            const previewCardImg = document.getElementById("previewCardImg");
            if (previewCardImg) {
                previewCardImg.src = remaining.length > 0 && remaining[0].imgUrl 
                    ? remaining[0].imgUrl 
                    : "https://images.unsplash.com/photo-1565299585323-38d6b0865b47?q=80&w=400&auto=format&fit=crop";
            }
        }
    } else {
        selectedItems[foodId] = price;
        selectedItemDetails[foodId] = { price, imgUrl, foodName };
        if (!hasCustomComboImage && imgUrl) {
            const previewCardImg = document.getElementById("previewCardImg");
            if (previewCardImg) previewCardImg.src = imgUrl;
        }
    }
    
    // Sync Desktop UI
    const chkDesktop = document.getElementById("chk_" + foodId);
    const labelDesktop = document.getElementById("label_" + foodId);
    if (chkDesktop && labelDesktop) {
        const isSel = selectedItems[foodId] !== undefined;
        chkDesktop.checked = isSel;
        if (isSel) labelDesktop.classList.add("selected");
        else labelDesktop.classList.remove("selected");
    }

    // Sync Mobile UI
    const chkMobile = document.getElementById("m_chk_" + foodId);
    const cardMobile = document.getElementById("m_card_" + foodId);
    if (chkMobile && cardMobile) {
        const isSel = selectedItems[foodId] !== undefined;
        chkMobile.checked = isSel;
        if (isSel) cardMobile.classList.add("selected");
        else cardMobile.classList.remove("selected");
    }

    updatePricePreview();
}

function clearSelection() {
    selectedItems = {};
    selectedItemDetails = {};
    document.querySelectorAll("[id^='chk_']").forEach(c => c.checked = false);
    document.querySelectorAll(".food-card-select").forEach(l => l.classList.remove("selected"));
    document.querySelectorAll("[id^='m_chk_']").forEach(c => c.checked = false);
    document.querySelectorAll(".adm-m-item-card").forEach(l => l.classList.remove("selected"));
    if (!hasCustomComboImage) {
        const previewCardImg = document.getElementById("previewCardImg");
        if (previewCardImg) previewCardImg.src = "https://images.unsplash.com/photo-1565299585323-38d6b0865b47?q=80&w=400&auto=format&fit=crop";
    }
    updatePricePreview();
}

function syncSliderM(val) {
    const sliderDesktop = document.getElementById("discountSlider");
    if (sliderDesktop) {
        sliderDesktop.value = val;
        const gradientPct = ((val - 1) / 98 * 100).toFixed(1);
        sliderDesktop.style.setProperty("--pct", gradientPct + "%");
    }
    const dispM = document.getElementById("discountDisplayM");
    if (dispM) dispM.textContent = val + "%";
    const dispD = document.getElementById("discountDisplay");
    if (dispD) dispD.textContent = val + "%";
    updatePricePreview();
}

function updatePricePreview() {
    const total = Object.values(selectedItems).reduce((a, b) => a + parseFloat(b), 0);
    const sliderD = document.getElementById("discountSlider");
    const sliderM = document.getElementById("discountSliderM");
    const discount = sliderM ? parseInt(sliderM.value) : (sliderD ? parseInt(sliderD.value) : 10);
    const final = total * (1 - discount / 100);
    const saving = total - final;
    const count = Object.keys(selectedItems).length;

    // Desktop Updates
    const selCount = document.getElementById("selectedCount");
    if (selCount) selCount.textContent = "เลือก " + count + " รายการ";
    
    const comboNameD = document.getElementById("combo_name");
    const submitBtn = document.getElementById("submitBtn");
    if (submitBtn && comboNameD) submitBtn.disabled = count === 0 || !comboNameD.value.trim();

    const priceBox = document.getElementById("pricePreview");
    if (priceBox) {
        if (total > 0) {
            priceBox.classList.add("active");
            document.getElementById("priceOriginal").textContent = discount > 0 ? "฿" + total.toFixed(2) : "";
            document.getElementById("priceFinal").textContent = "฿" + final.toFixed(2);
            document.getElementById("priceSaving").textContent = saving > 0 ? "ประหยัด ฿" + saving.toFixed(2) + " (" + discount + "%)" : "";
        } else {
            priceBox.classList.remove("active");
            document.getElementById("priceOriginal").textContent = "—";
            document.getElementById("priceFinal").textContent = "฿0";
            document.getElementById("priceSaving").textContent = "";
        }
    }

    // Preview Card Updates (ฝั่งขวา)
    const previewName = document.getElementById("previewName");
    const previewItems = document.getElementById("previewItems");
    const previewPrice = document.getElementById("previewPrice");
    const previewDisc = document.getElementById("previewDiscBadge");
    const previewOrig = document.getElementById("previewOrig");

    if (previewName && comboNameD) {
        previewName.textContent = comboNameD.value.trim() || "ชื่อเซ็ต...";
    }
    if (previewItems) {
        const names = Object.values(selectedItemDetails).map(d => d.foodName).filter(Boolean);
        previewItems.textContent = names.length > 0 ? names.join(" + ") : "เลือกรายการอาหาร";
    }
    if (previewPrice) {
        previewPrice.textContent = "฿" + (total > 0 ? final.toFixed(0) : "0");
    }
    if (previewOrig) {
        previewOrig.textContent = (total > 0 && discount > 0) ? "฿" + total.toFixed(0) : "";
    }
    if (previewDisc) {
        previewDisc.textContent = "-" + discount + "%";
    }

    // Mobile Updates
    const selCountM = document.getElementById("selectedCountM");
    if (selCountM) selCountM.textContent = "เลือก " + count + " รายการ";

    const comboNameM = document.getElementById("combo_name_m");
    const submitBtnM = document.getElementById("submitBtnM");
    if (submitBtnM && comboNameM) submitBtnM.disabled = count === 0 || !comboNameM.value.trim();

    const priceOrigM = document.getElementById("priceOriginalM");
    const priceFinalM = document.getElementById("priceFinalM");
    const priceSavingTextM = document.getElementById("priceSavingTextM");
    const pricePreviewM = document.getElementById("pricePreviewM");

    if (priceOrigM) priceOrigM.value = total > 0 ? total.toFixed(2) : "0.00";
    if (priceFinalM) priceFinalM.value = total > 0 ? final.toFixed(2) : "0.00";
    if (priceSavingTextM) {
        priceSavingTextM.textContent = total > 0 ? "* เซ็ต " + total.toFixed(0) + " เหลือ " + final.toFixed(0) : "* เลือกรายการอาหารเพื่อรวมราคา";
    }
    if (pricePreviewM) {
        pricePreviewM.textContent = "฿" + final.toFixed(0);
    }
}

const slider = document.getElementById("discountSlider");
if (slider) {
    slider.addEventListener("input", function() {
        const pct = parseInt(this.value);
        document.getElementById("discountDisplay").textContent = pct + "%";
        const gradientPct = ((pct - 1) / 98 * 100).toFixed(1);
        this.style.setProperty("--pct", gradientPct + "%");
        const sliderM = document.getElementById("discountSliderM");
        if (sliderM) sliderM.value = pct;
        const dispM = document.getElementById("discountDisplayM");
        if (dispM) dispM.textContent = pct + "%";
        updatePricePreview();
    });
    (function() {
        const pct = parseInt(slider.value);
        const gradientPct = ((pct - 1) / 98 * 100).toFixed(1);
        slider.style.setProperty("--pct", gradientPct + "%");
    })();
}

function previewCombo(event) {
    const preview = document.getElementById("comboPreview");
    const previewCard = document.getElementById("previewCardImg");
    const file = event.target.files[0];
    if (file) {
        const url = URL.createObjectURL(file);
        if (preview) { preview.src = url; preview.classList.remove("d-none"); }
        if (previewCard) { previewCard.src = url; }
        hasCustomComboImage = true;
    }
}

function previewComboM(event) {
    const preview = document.getElementById("comboPreviewM");
    const previewCard = document.getElementById("previewCardImg");
    const file = event.target.files[0];
    const nameSpan = document.getElementById("fileNameM");
    if (file) {
        const url = URL.createObjectURL(file);
        if (nameSpan) nameSpan.textContent = file.name;
        if (preview) { preview.src = url; preview.classList.remove("d-none"); }
        if (previewCard) { previewCard.src = url; }
        hasCustomComboImage = true;
    }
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
</script>
<script src="assets/js/chat.js"></script>
</body>
</html>

