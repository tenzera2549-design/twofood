<?php
require_once __DIR__ . '/auth_check.php';
require_login();
require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/store_status.php';

$store_status_info = get_store_status($conn);
$is_store_open = (bool)$store_status_info['is_open'];
$store_close_msg = (string)$store_status_info['close_message'];

// คัดลอก QR Code ไปยัง assets/images (ทำครั้งเดียว)
$qr_src = 'C:/Users/tenze/.gemini/antigravity/brain/465bfad3-ff56-4567-a92b-8d2b78c4b195/.user_uploaded/media_1793880794025_b9d78549.png';
$qr_dest = __DIR__ . '/assets/images/promptpay_qr.png';
if (!file_exists($qr_dest) && file_exists($qr_src)) {
    @mkdir(dirname($qr_dest), 0777, true);
    @copy($qr_src, $qr_dest);
}

// ตรวจสอบและสำรองไฟล์ Leaflet Map ไว้ใน assets/vendor/leaflet (Local-first / Offline-capable)
$leaflet_dir = __DIR__ . '/assets/vendor/leaflet';
if (!file_exists($leaflet_dir . '/leaflet.js')) {
    @mkdir($leaflet_dir . '/images', 0755, true);
    $ctx = stream_context_create(['http' => ['timeout' => 4], 'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $l_css = @file_get_contents('https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', false, $ctx);
    if ($l_css) { @file_put_contents($leaflet_dir . '/leaflet.css', $l_css); }
    $l_js  = @file_get_contents('https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', false, $ctx);
    if ($l_js)  { @file_put_contents($leaflet_dir . '/leaflet.js', $l_js); }
    foreach (['marker-icon.png', 'marker-icon-2x.png', 'marker-shadow.png'] as $img) {
        $l_img = @file_get_contents('https://unpkg.com/leaflet@1.9.4/dist/images/' . $img, false, $ctx);
        if ($l_img) { @file_put_contents($leaflet_dir . '/images/' . $img, $l_img); }
    }
}

if (empty($_SESSION['cart'])) {
    header("Location: cart.php");
    exit();
}

// ====================================================================
// การตั้งค่า EasySlip API & บัญชีรับเงิน (อ่านจาก environment variable / .env)
// ====================================================================
define('EASYSLIP_API_KEY', $_ENV['EASYSLIP_API_KEY'] ?? getenv('EASYSLIP_API_KEY') ?: '');
define('EASYSLIP_API_URL', $_ENV['EASYSLIP_API_URL'] ?? getenv('EASYSLIP_API_URL') ?: 'https://developer.easyslip.com/api/v1/verify');

$payment_name      = trim((string)($_ENV['PAYMENT_NAME'] ?? getenv('PAYMENT_NAME') ?: ($_ENV['RECEIVER_NAME'] ?? getenv('RECEIVER_NAME') ?: '')));
$payment_promptpay = trim((string)($_ENV['PAYMENT_PROMPTPAY'] ?? getenv('PAYMENT_PROMPTPAY') ?: ($_ENV['RECEIVER_PHONE'] ?? getenv('RECEIVER_PHONE') ?: '')));
$payment_bank      = trim((string)($_ENV['PAYMENT_BANK'] ?? getenv('PAYMENT_BANK') ?: ''));
$payment_account   = trim((string)($_ENV['PAYMENT_ACCOUNT'] ?? getenv('PAYMENT_ACCOUNT') ?: ($_ENV['RECEIVER_ACCOUNT'] ?? getenv('RECEIVER_ACCOUNT') ?: '')));

$has_payment_channel = (!empty($payment_name) || !empty($payment_promptpay) || !empty($payment_bank) || !empty($payment_account) || file_exists($qr_dest));

define('RECEIVER_PHONE',   $payment_promptpay);
define('RECEIVER_ACCOUNT', $payment_account);
define('RECEIVER_NAME',    $payment_name);

// ====================================================================
// ฟังก์ชันตรวจสลิปด้วย EasySlip API (ส่งรูปเป็น Base64)
// ====================================================================
function verifySlipWithEasySlip(string $imageData, string $mime, float $expectedAmount): array {
    if ($imageData === '') {
        return ['success' => false, 'message' => 'ไม่พบข้อมูลไฟล์สลิป'];
    }

    $base64Image = base64_encode($imageData);

    $payload = json_encode([
        'image' => 'data:' . $mime . ';base64,' . $base64Image,
    ]);

    $ch = curl_init(EASYSLIP_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: APIKEY ' . EASYSLIP_API_KEY,
            'Content-Type: application/json',
        ],
    ]);

    $response  = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($ch) ? curl_error($ch) : null;
    curl_close($ch);

    if ($curlError) {
        return ['success' => false, 'message' => 'ไม่สามารถเชื่อมต่อ EasySlip API: ' . $curlError];
    }

    $result = json_decode($response, true);

    if ($httpCode !== 200 || !isset($result['data'])) {
        $msg = $result['message'] ?? ('ตรวจสอบไม่สำเร็จ (HTTP ' . $httpCode . ')');
        return ['success' => false, 'message' => $msg, 'raw' => $result];
    }

    $data = $result['data'];

    // ตรวจสอบยอดเงิน
    $slipAmount   = (float)($data['amount']['amount'] ?? 0);
    $amountMatch  = abs($slipAmount - $expectedAmount) < 0.01;

    // ตรวจสอบบัญชีผู้รับเงิน (ชื่อ / บัญชี / พร้อมเพย์) จากค่าที่ตั้งใน .env
    $receiverName = mb_strtolower((string)($data['receiver']['name'] ?? ''), 'UTF-8');
    $receiverAcct = (string)($data['receiver']['account']['value'] ?? '');
    $receiverPhone = (string)($data['receiver']['phone']['value'] ?? '');

    $accountMatch = false;
    $hasExpectedReceiver = false;

    if (defined('RECEIVER_NAME') && trim(RECEIVER_NAME) !== '') {
        $hasExpectedReceiver = true;
        $expectedParts = array_filter(explode(' ', trim(RECEIVER_NAME)));
        foreach ($expectedParts as $part) {
            $part = trim($part);
            if (mb_strlen($part, 'UTF-8') >= 3 && mb_strpos($receiverName, mb_strtolower($part, 'UTF-8')) !== false) {
                $accountMatch = true;
                break;
            }
        }
    }

    if (!$accountMatch && defined('RECEIVER_ACCOUNT') && trim(RECEIVER_ACCOUNT) !== '' && $receiverAcct !== '') {
        $hasExpectedReceiver = true;
        $cleanExpectedAcct = preg_replace('/[^0-9]/', '', RECEIVER_ACCOUNT);
        $cleanActualAcct   = preg_replace('/[^0-9]/', '', $receiverAcct);
        if ($cleanExpectedAcct !== '' && (str_contains($cleanActualAcct, $cleanExpectedAcct) || str_contains($cleanExpectedAcct, $cleanActualAcct))) {
            $accountMatch = true;
        }
    }

    if (!$accountMatch && defined('RECEIVER_PHONE') && trim(RECEIVER_PHONE) !== '') {
        $hasExpectedReceiver = true;
        $cleanExpectedPhone = preg_replace('/[^0-9]/', '', RECEIVER_PHONE);
        $cleanActualPhone   = preg_replace('/[^0-9]/', '', $receiverPhone . $receiverAcct);
        if ($cleanExpectedPhone !== '' && str_contains($cleanActualPhone, $cleanExpectedPhone)) {
            $accountMatch = true;
        }
    }

    // หากไม่ได้กำหนดข้อมูลผู้รับใน .env ถือว่าผ่านตามยอดเงิน
    if (!$hasExpectedReceiver) {
        $accountMatch = true;
    }

    return [
        'success'      => true,
        'amount_match' => $amountMatch,
        'account_match'=> $accountMatch,
        'slip_amount'  => $slipAmount,
        'receiver'     => $receiverName,
        'ref'          => $data['transRef'] ?? '',
        'data'         => $data,
    ];
}

// DDL (ALTER TABLE) ย้ายไปอยู่ใน migrations/001_schema_baseline.sql แล้ว — รันใน Supabase ครั้งเดียว

$stmt = $conn->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

// ดึงข้อมูลจัดส่งล่าสุดของลูกค้า (หมู่บ้าน, ที่อยู่, เบอร์โทร, พิกัด) เพื่อกรอกให้อัตโนมัติ ไม่ต้องพิมพ์ใหม่ทุกรอบ
$last_delivery_village = 'บ้านห้วยยาง';
$last_delivery_note    = '';
$last_delivery_phone   = $user['phone'] ?? '';
$last_delivery_lat     = '';
$last_delivery_lng     = '';
try {
    $stmt_last_del = $conn->prepare("
        SELECT delivery_note, delivery_phone, delivery_lat, delivery_lng
        FROM orders
        WHERE user_id = ?
          AND delivery_type = 'delivery'
          AND delivery_note IS NOT NULL
          AND delivery_note != ''
        ORDER BY order_id DESC
        LIMIT 1
    ");
    $stmt_last_del->execute([$_SESSION['user_id']]);
    if ($last_del = $stmt_last_del->fetch(PDO::FETCH_ASSOC)) {
        $raw_last_note = trim((string)$last_del['delivery_note']);
        if (preg_match('/^\[([^\]]+)\]\s*(.*)$/su', $raw_last_note, $vm)) {
            $v_name = trim($vm[1]);
            $allowed_v = defined('DELIVERY_ALLOWED_VILLAGES') ? DELIVERY_ALLOWED_VILLAGES : ['บ้านห้วยยาง', 'บ้านแหลมทอง'];
            if (in_array($v_name, $allowed_v, true)) {
                $last_delivery_village = $v_name;
            }
            $last_delivery_note = trim($vm[2]);
        } else {
            $last_delivery_note = $raw_last_note;
        }
        if (!empty($last_del['delivery_phone'])) {
            $last_delivery_phone = $last_del['delivery_phone'];
        }
        if (!empty($last_del['delivery_lat']) && !empty($last_del['delivery_lng'])) {
            $last_delivery_lat = (string)$last_del['delivery_lat'];
            $last_delivery_lng = (string)$last_del['delivery_lng'];
        }
    }
} catch (Exception $e_last_del) {}

// คำนวณราคารวมและจำนวนตะกร้า พร้อมตรวจสอบสถานะสินค้าล่าสุดจากฐานข้อมูล (Real-time DB Check)
$total_amount       = 0;
$cart_count         = 0;
$order_items        = [];
$unavailable_items  = [];
$available_items_count = 0;

if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $item_key => $qty) {
        $qty_int = (int)$qty;
        if ($qty_int <= 0) continue;

        $food_id = intval(explode('_', (string)$item_key)[0]);
        $stmt_f = $conn->prepare("SELECT food_id, food_name, price, image, is_available FROM foods WHERE food_id = ?");
        $stmt_f->execute([$food_id]);
        $f = $stmt_f->fetch(PDO::FETCH_ASSOC);
        if ($f) {
            $is_on = ((int)($f['is_available'] ?? 0) === 1);
            $base_price = (float)$f['price'];

            // ดึง Add-on ที่ผูกกับ item_key นี้จาก DB อย่างปลอดภัย (ฝั่ง client ส่งแค่ addon_id)
            $addons_list = [];
            $addons_unit_price = 0;
            if (!empty($_SESSION['cart_addons'][$item_key]['addon_ids'])) {
                $ad_ids = $_SESSION['cart_addons'][$item_key]['addon_ids'];
                if (is_array($ad_ids) && count($ad_ids) > 0) {
                    $ad_ids = array_slice(array_unique(array_filter(array_map('intval', $ad_ids))), 0, 5);
                    if (!empty($ad_ids)) {
                        $placeholders = implode(',', array_fill(0, count($ad_ids), '?'));
                        $ad_stmt = $conn->prepare("
                            SELECT id, name, price 
                            FROM menu_addons 
                            WHERE id IN ($placeholders) 
                              AND (menu_id IS NULL OR menu_id = ?) 
                              AND is_active = 1
                            ORDER BY id ASC
                        ");
                        $ad_stmt->execute(array_merge($ad_ids, [$food_id]));
                        $addons_list = $ad_stmt->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($addons_list as $ad) {
                            $addons_unit_price += (float)$ad['price'];
                        }
                    }
                }
            }

            $effective_unit_price = $base_price + $addons_unit_price;
            $subtotal = $effective_unit_price * $qty_int;

            if ($is_on) {
                $total_amount += $subtotal;
                $cart_count += $qty_int;
                $available_items_count++;
            } else {
                $unavailable_items[] = $f['food_name'];
            }

            $order_items[] = [
                'item_key'     => (string)$item_key,
                'food_id'      => $f['food_id'],
                'name'         => $f['food_name'],
                'qty'          => $qty_int,
                'price'        => $effective_unit_price,
                'base_price'   => $base_price,
                'addons'       => $addons_list,
                'item_note'    => trim((string)($_SESSION['cart_addons'][$item_key]['note'] ?? '')),
                'subtotal'     => $subtotal,
                'is_available' => $is_on,
            ];
        }
    }
}

$has_unavailable = !empty($unavailable_items);
$error           = '';
$slip_verify_msg = '';
$slip_status     = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrf_verify();
    try {
        // --- 0. ตรวจสอบสินค้าที่ปิดขายก่อนเป็นอันดับแรก (Server-side Guard) ---
        $server_unavailable = [];
        if (!empty($_SESSION['cart'])) {
            foreach ($_SESSION['cart'] as $item_key => $q) {
                $fid = intval(explode('_', (string)$item_key)[0]);
                $stmt_chk_db = $conn->prepare("SELECT food_id, food_name, is_available FROM foods WHERE food_id = ?");
                $stmt_chk_db->execute([$fid]);
                $fchk = $stmt_chk_db->fetch(PDO::FETCH_ASSOC);
                if (!$fchk || (int)($fchk['is_available'] ?? 0) !== 1) {
                    $server_unavailable[] = $fchk['food_name'] ?? ('สินค้า ID ' . $fid);
                }
            }
        }

        $latest_store_status = get_store_status($conn, true);
        if (!$latest_store_status['is_open']) {
            $error = '🔴 ' . $latest_store_status['close_message'];
        } elseif (!empty($server_unavailable)) {
            $error = '❌ ไม่สามารถสั่งซื้อได้เนื่องจากสินค้าปิดขายหรือหมด: ' . implode(', ', $server_unavailable) . ' กรุณากลับไปที่ตะกร้าและนำรายการดังกล่าวออกก่อนดำเนินการชำระเงิน';
        }

        if (empty($error)) {
            $customer_name   = !empty($_POST['customer_name']) ? trim($_POST['customer_name']) : ($user['fullname'] ?? 'ลูกค้าทั่วไป');
            $pickup_time_raw = trim((string)($_POST['pickup_time'] ?? ''));

            // ตรวจสอบรูปแบบการรับอาหาร (delivery_type: ต้องเป็น 'pickup' หรือ 'delivery' เท่านั้น)
            $delivery_type_raw = trim((string)($_POST['delivery_type'] ?? ''));
            if (!in_array($delivery_type_raw, ['pickup', 'delivery'], true)) {
                $error = 'กรุณาเลือกรูปแบบการรับอาหารให้ถูกต้อง (รับเองที่ร้าน หรือ ให้ไปส่ง)';
                $delivery_type = 'pickup';
            } else {
                $delivery_type = $delivery_type_raw;
            }

            $delivery_fee   = 0.00;
            $delivery_lat   = null;
            $delivery_lng   = null;
            $delivery_note  = null;
            $delivery_phone = null;

            if ($delivery_type === 'delivery') {
                if (!DELIVERY_ENABLED) {
                    $error = '❌ ขออภัย ร้านค้ายังไม่เปิดให้บริการจัดส่งในขณะนี้ กรุณาเลือกรับเองที่ร้าน';
                } else {
                    $raw_lat     = trim((string)($_POST['delivery_lat'] ?? ''));
                    $raw_lng     = trim((string)($_POST['delivery_lng'] ?? ''));
                    $raw_village = trim((string)($_POST['delivery_village'] ?? ''));
                    $raw_note    = trim((string)($_POST['delivery_note'] ?? ''));
                    $raw_phone   = trim((string)($_POST['delivery_phone'] ?? ''));

                    // ตรวจสอบการเลือกหมู่บ้านปลายทาง (เฉพาะบ้านห้วยยาง และ บ้านแหลมทอง)
                    $allowed_villages = defined('DELIVERY_ALLOWED_VILLAGES') ? DELIVERY_ALLOWED_VILLAGES : ['บ้านห้วยยาง', 'บ้านแหลมทอง'];
                    if (empty($raw_village) || !in_array($raw_village, $allowed_villages, true)) {
                        $error = 'ขออภัย ทางร้านให้บริการจัดส่งเฉพาะพื้นที่ "บ้านห้วยยาง" และ "บ้านแหลมทอง" เท่านั้น กรุณาเลือกหมู่บ้านของคุณ';
                    }

                    // 1. ตรวจสอบพิกัด
                    if (empty($error)) {
                        if ($raw_lat === '' || $raw_lng === '' || !is_numeric($raw_lat) || !is_numeric($raw_lng)) {
                            $error = 'กรุณาปักหมุดตำแหน่งที่ต้องการให้จัดส่งบนแผนที่';
                        } else {
                            $lat_f = (float)$raw_lat;
                            $lng_f = (float)$raw_lng;
                            if ($lat_f < -90.0 || $lat_f > 90.0 || $lng_f < -180.0 || $lng_f > 180.0) {
                                $error = 'พิกัดตำแหน่งจัดส่งไม่ถูกต้อง';
                            } else {
                                // คำนวณระยะทางจริงจากพิกัดร้านด้วย Haversine ฝั่งเซิร์ฟเวอร์
                                $dist_km = calculateHaversineDistance(SHOP_LAT, SHOP_LNG, $lat_f, $lng_f);
                                if ($dist_km > DELIVERY_MAX_KM) {
                                    $error = 'ขออภัย ตำแหน่งที่คุณเลือกอยู่นอกพื้นที่จัดส่ง (บริการจัดส่งฟรีเฉพาะบ้านห้วยยาง และ บ้านแหลมทอง เท่านั้น) กรุณาเลือกจุดใหม่อยู่ในหมู่บ้าน หรือเลือกรับเองที่ร้าน';
                                } else {
                                    $delivery_lat = $lat_f;
                                    $delivery_lng = $lng_f;
                                    // จัดส่งฟรีเฉพาะในหมู่บ้าน ไม่คิดค่าส่ง
                                    $delivery_fee = calculateDeliveryFee($dist_km);
                                }
                            }
                        }
                    }

                    // 2. ตรวจสอบรายละเอียดที่อยู่ (บังคับ และไม่เกิน 300 ตัวอักษร)
                    if (empty($error)) {
                        if (empty($raw_note)) {
                            $error = 'กรุณาระบุรายละเอียดที่อยู่สำหรับจัดส่ง (เช่น บ้านเลขที่ ซอย/คุ้ม จุดสังเกตในหมู่บ้าน)';
                        } elseif (mb_strlen($raw_note, 'UTF-8') > 300) {
                            $error = 'รายละเอียดที่อยู่ต้องมีความยาวไม่เกิน 300 ตัวอักษร';
                        } else {
                            $delivery_note = '[' . $raw_village . '] ' . $raw_note;
                        }
                    }

                    // 3. ตรวจสอบเบอร์โทรศัพท์ติดต่อ (บังคับ ตรวจรูปแบบเบอร์ไทย 10 หลัก)
                    if (empty($error)) {
                        $clean_phone = preg_replace('/[^0-9]/', '', $raw_phone);
                        if (empty($clean_phone) || !preg_match('/^0[689]\d{8}$/', $clean_phone)) {
                            $error = 'กรุณาระบุเบอร์โทรศัพท์ติดต่อสำหรับจัดส่งให้ถูกต้อง (เบอร์มือถือ 10 หลัก เช่น 0812345678)';
                        } else {
                            $delivery_phone = $clean_phone;
                        }
                    }
                }
            }

            // รวมค่าส่งเข้ายอดรวมที่เซิร์ฟเวอร์
            if (empty($error) && $delivery_fee > 0) {
                $total_amount += $delivery_fee;
            }

            // ตรวจสอบความถูกต้องของเวลารับอาหาร (Server-side validation ใน timezone Asia/Bangkok)
            if (empty($error)) {
            $tz_bkk = new DateTimeZone('Asia/Bangkok');
            $server_now_check = new DateTime('now', $tz_bkk);

            if ($delivery_type === 'pickup') {
                if (empty($pickup_time_raw) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $pickup_time_raw)) {
                    $error = 'กรุณาระบุเวลารับอาหารให้ถูกต้องในรูปแบบ ชั่วโมง:นาที (เช่น 12:30)';
                } else {
                    [$p_h, $p_m] = explode(':', $pickup_time_raw);
                    $pickup_dt_check = (clone $server_now_check)->setTime((int)$p_h, (int)$p_m, 0);

                    if ($pickup_dt_check < $server_now_check) {
                        $error = 'ไม่สามารถเลือกเวลารับอาหารย้อนหลังได้ กรุณาระบุเวลาที่ยังไม่ถึง (เวลาปัจจุบันของร้าน: ' . $server_now_check->format('H:i') . ' น.)';
                    } else {
                        $pickup_time = $pickup_time_raw;
                    }
                }
            } else {
                // สำหรับออเดอร์จัดส่ง: ถ้าลูกค้าระบุเวลามา ให้ตรวจสอบว่าไม่ย้อนหลัง หากไม่ระบุให้ใช้เวลาปัจจุบัน + 20 นาที
                if (!empty($pickup_time_raw) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $pickup_time_raw)) {
                    [$p_h, $p_m] = explode(':', $pickup_time_raw);
                    $del_dt_check = (clone $server_now_check)->setTime((int)$p_h, (int)$p_m, 0);
                    if ($del_dt_check >= $server_now_check) {
                        $pickup_time = $pickup_time_raw;
                    } else {
                        $pickup_time = (clone $server_now_check)->modify('+20 minutes')->format('H:i');
                    }
                } else {
                    $pickup_time = (clone $server_now_check)->modify('+20 minutes')->format('H:i');
                }
            }
            }
            $slip_image_name = '';
            $order_status    = 'pending';
            $payment_ref     = null;
            $verified_at     = null;
            $slip_saved_path = '';

            // --- 1. ตรวจสอบและสำรองไฟล์สลิปอย่างปลอดภัย ---
            if (!isset($_FILES['slip_image']) || $_FILES['slip_image']['error'] === UPLOAD_ERR_NO_FILE) {
                $error = 'กรุณาอัปโหลดสลิปการโอนเงินเพื่อยืนยันการชำระเงิน';
            } elseif ($_FILES['slip_image']['error'] !== UPLOAD_ERR_OK) {
                $upload_errors = [
                    UPLOAD_ERR_INI_SIZE   => 'ขนาดไฟล์สลิปใหญ่เกินขีดจำกัดของเซิร์ฟเวอร์',
                    UPLOAD_ERR_FORM_SIZE  => 'ขนาดไฟล์สลิปใหญ่เกินกำหนด',
                    UPLOAD_ERR_PARTIAL    => 'การอัปโหลดไฟล์สลิปไม่สมบูรณ์ กรุณาลองใหม่อีกครั้ง',
                    UPLOAD_ERR_NO_TMP_DIR => 'ไม่พบโฟลเดอร์ชั่วคราวสำหรับอัปโหลด กรุณาติดต่อผู้ดูแลระบบ',
                    UPLOAD_ERR_CANT_WRITE => 'ไม่สามารถบันทึกไฟล์สลิปลงเซิร์ฟเวอร์ได้ กรุณาลองใหม่อีกครั้ง',
                    UPLOAD_ERR_EXTENSION  => 'การอัปโหลดไฟล์ถูกระงับโดยระบบเซิร์ฟเวอร์',
                ];
                $error = $upload_errors[$_FILES['slip_image']['error']] ?? 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์สลิป (รหัสข้อผิดพลาด: ' . (int)$_FILES['slip_image']['error'] . ')';
            } else {
                $tmp_file  = $_FILES['slip_image']['tmp_name'];
                $file_size = (int)$_FILES['slip_image']['size'];

                // 1.1 จำกัดขนาดไฟล์ไม่เกิน 3MB (3 * 1024 * 1024 = 3,145,728 bytes)
                $max_size = 3 * 1024 * 1024;
                if ($file_size <= 0 || $file_size > $max_size) {
                    $error = 'ขนาดไฟล์สลิปต้องไม่เกิน 3MB';
                }

                // 1.2 ตรวจสอบ MIME type จากเนื้อหาไฟล์จริงด้วย finfo (ไม่พึ่งพานามสกุลหรือ header จากผู้ใช้)
                $allowed_mimes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];

                $detected_ext = null;
                if (empty($error)) {
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $detected_mime = $finfo->file($tmp_file);

                    if (!array_key_exists($detected_mime, $allowed_mimes)) {
                        $error = 'รูปแบบไฟล์ไม่ถูกต้อง อนุญาตเฉพาะไฟล์รูปภาพ JPG, PNG หรือ WebP เท่านั้น';
                    } else {
                        $detected_ext = $allowed_mimes[$detected_mime];
                    }
                }

                // 1.3 ตรวจสอบยืนยันเนื้อหาว่าเป็นไฟล์รูปภาพจริงด้วย getimagesize()
                if (empty($error)) {
                    $image_info = @getimagesize($tmp_file);
                    if ($image_info === false) {
                        $error = 'ไฟล์ที่อัปโหลดไม่ใช่ไฟล์รูปภาพที่ถูกต้อง กรุณาอัปโหลดรูปภาพสลิปจริง';
                    }
                }

                // 1.4 ย่อรูปสลิปในหน่วยความจำและสร้างชื่อไฟล์สุ่มด้วย bin2hex(random_bytes(16))
                $slip_binary = '';
                $slip_mime   = 'image/jpeg';
                if (empty($error) && $detected_ext !== null) {
                    $processedSlip = process_private_image_to_memory($tmp_file, $detected_mime, 'slip_', 1200, 82, false);
                    if (!$processedSlip) {
                        $error = 'ไม่สามารถประมวลผลไฟล์สลิปได้ กรุณาลองใหม่อีกครั้ง';
                    } else {
                        $slip_image_name = $processedSlip['filename'];
                        $slip_binary     = $processedSlip['binary'];
                        $slip_mime       = $processedSlip['mime'];
                    }
                }
            }

            if (empty($error)) {
                // --- 2. ตรวจสอบสลิปด้วย EasySlip API ---
                if (EASYSLIP_API_KEY !== 'YOUR_EASYSLIP_API_KEY') {
                    $verify = verifySlipWithEasySlip($slip_binary, $slip_mime, (float)$total_amount);

                    if (!$verify['success']) {
                        $order_status    = 'pending';
                        $slip_verify_msg = '⚠️ ' . $verify['message'] . ' — อยู่ระหว่าง Admin ตรวจสอบสลิป';
                        $slip_status     = 'pending_review';
                    } elseif (!$verify['amount_match']) {
                        $error = '❌ ยอดเงินในสลิป (' . number_format($verify['slip_amount'], 2) . ' ฿) ไม่ตรงกับยอดที่ต้องชำระ (' . number_format($total_amount, 2) . ' ฿) — กรุณาโอนให้ครบแล้วอัปโหลดใหม่';
                    } elseif (!$verify['account_match']) {
                        $error = '❌ สลิปโอนเงินไปยังบัญชีอื่นที่ไม่ใช่ของ TwoFood — กรุณาสแกน QR Code ในหน้านี้เท่านั้น';
                    } else {
                        $order_status    = 'paid';
                        $payment_ref     = $verify['ref'];
                        $verified_at     = date('Y-m-d H:i:s');
                        $slip_verify_msg = '✅ ตรวจสอบสลิปสำเร็จ! ยอดเงิน ' . number_format($verify['slip_amount'], 2) . ' ฿ — ref: ' . $payment_ref;
                        $slip_status     = 'auto_verified';
                    }
                } else {
                    $order_status    = 'pending';
                    $slip_verify_msg = '⚠️ Admin จะตรวจสอบสลิปการชำระเงินด้วยตนเอง';
                    $slip_status     = 'pending_review';
                }

                // อัปโหลดสลิปขึ้น Supabase Storage (private bucket) เมื่อผ่านการตรวจสอบเบื้องต้น
                $slip_uploaded_to_storage = false;
                if (empty($error)) {
                    $uploadRes = storage_upload_bytes(storage_private_bucket(), 'slips/' . $slip_image_name, $slip_binary, $slip_mime);
                    if (!$uploadRes['success']) {
                        $error = $uploadRes['error'];
                    } else {
                        $slip_uploaded_to_storage = true;
                    }
                }

                // --- 3. บันทึกคำสั่งซื้อลง DB ---
                if (empty($error)) {
                    // ตรวจสอบโครงสร้างตาราง orders ว่ามีคอลัมน์จัดส่งครบทั้ง 6 คอลัมน์หรือไม่
                    $has_delivery_cols = false;
                    try {
                        $chk_col = $conn->query("
                            SELECT COUNT(*)
                            FROM information_schema.columns
                            WHERE table_schema = current_schema()
                              AND table_name = 'orders'
                              AND column_name IN ('delivery_type', 'delivery_lat', 'delivery_lng', 'delivery_note', 'delivery_phone', 'delivery_fee')
                        ");
                        if ($chk_col && (int)$chk_col->fetchColumn() === 6) {
                            $has_delivery_cols = true;
                        }
                    } catch (Exception $e_chk) {
                        error_log("checkout column check error: " . $e_chk->getMessage());
                        $has_delivery_cols = false;
                    }

                    // ห้ามแอบบันทึกเป็น pickup เงียบๆ หากลูกค้าเลือกให้ไปส่งแต่ฐานข้อมูลยังไม่รองรับคอลัมน์จัดส่ง
                    if ($delivery_type === 'delivery' && !$has_delivery_cols) {
                        if ($slip_uploaded_to_storage) {
                            storage_delete_object(storage_private_bucket(), 'slips/' . $slip_image_name);
                        }
                        error_log("checkout delivery aborted: orders table missing delivery columns");
                        $error = 'ขออภัย ระบบจัดส่งยังไม่พร้อมใช้งานชั่วคราว (ฐานข้อมูลยังไม่มีคอลัมน์จัดส่ง) กรุณาติดต่อผู้ดูแลระบบ หรือเลือกรับเองที่ร้าน';
                    }
                }

                if (empty($error)) {
                    $conn->beginTransaction();

                    if ($has_delivery_cols) {
                        $conn->exec("SAVEPOINT sp_order_insert");
                        try {
                            $stmt_order = $conn->prepare(
                                "INSERT INTO orders (user_id, customer_name, total_amount, pickup_time, slip_image, slip_verified_at, payment_ref, status, delivery_type, delivery_lat, delivery_lng, delivery_note, delivery_phone, delivery_fee)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING order_id"
                            );
                            $stmt_order->execute([
                                $_SESSION['user_id'],
                                $customer_name,
                                $total_amount,
                                $pickup_time,
                                $slip_image_name,
                                $verified_at,
                                $payment_ref,
                                $order_status,
                                $delivery_type,
                                $delivery_lat,
                                $delivery_lng,
                                $delivery_note,
                                $delivery_phone,
                                $delivery_fee,
                            ]);
                            $conn->exec("RELEASE SAVEPOINT sp_order_insert");
                        } catch (Exception $e_col) {
                            $conn->exec("ROLLBACK TO SAVEPOINT sp_order_insert");
                            error_log("checkout delivery INSERT error: " . $e_col->getMessage());
                            if ($delivery_type === 'delivery') {
                                $conn->rollBack();
                                if ($slip_uploaded_to_storage) {
                                    storage_delete_object(storage_private_bucket(), 'slips/' . $slip_image_name);
                                }
                                $error = 'ไม่สามารถบันทึกข้อมูลการจัดส่งได้ กรุณาลองใหม่อีกครั้งหรือติดต่อร้านค้า';
                            } else {
                                // Fallback เฉพาะกรณีรับเองที่ร้าน
                                $stmt_order = $conn->prepare(
                                    "INSERT INTO orders (user_id, customer_name, total_amount, pickup_time, slip_image, slip_verified_at, payment_ref, status)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING order_id"
                                );
                                $stmt_order->execute([
                                    $_SESSION['user_id'],
                                    $customer_name,
                                    $total_amount,
                                    $pickup_time,
                                    $slip_image_name,
                                    $verified_at,
                                    $payment_ref,
                                    $order_status,
                                ]);
                            }
                        }
                    } else {
                        // กรณีรับเองที่ร้านและฐานข้อมูลยังไม่มีคอลัมน์ delivery
                        $stmt_order = $conn->prepare(
                            "INSERT INTO orders (user_id, customer_name, total_amount, pickup_time, slip_image, slip_verified_at, payment_ref, status)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING order_id"
                        );
                        $stmt_order->execute([
                            $_SESSION['user_id'],
                            $customer_name,
                            $total_amount,
                            $pickup_time,
                            $slip_image_name,
                            $verified_at,
                            $payment_ref,
                            $order_status,
                        ]);
                    }
                    if (empty($error)) {
                    $order_id = $stmt_order->fetchColumn();

                    // บันทึก order_details และ order_item_addons (เฉพาะสินค้าที่เปิดขายและมีอยู่จริง)
                    $stmt_detail = $conn->prepare("INSERT INTO order_details (order_id, food_id, quantity, price) VALUES (?, ?, ?, ?)");
                    $stmt_addon  = $conn->prepare("INSERT INTO order_item_addons (order_id, food_id, addon_name, addon_price, qty) VALUES (?, ?, ?, ?, ?)");

                    foreach ($_SESSION['cart'] as $item_key => $qty) {
                        $qty_int = (int)$qty;
                        if ($qty_int <= 0) continue;
                        $food_id = intval(explode('_', (string)$item_key)[0]);

                        $stmt_f2 = $conn->prepare("SELECT price, is_available FROM foods WHERE food_id = ?");
                        $stmt_f2->execute([$food_id]);
                        $f2 = $stmt_f2->fetch(PDO::FETCH_ASSOC);

                        if ($f2 && (int)($f2['is_available'] ?? 0) === 1) {
                            $base_price = (float)$f2['price'];

                            // ดึงและคำนวณ Add-ons จาก DB อย่างปลอดภัย ณ ตอนสั่ง
                            $addons_for_item = [];
                            $addons_unit_sum = 0;
                            if (!empty($_SESSION['cart_addons'][$item_key]['addon_ids'])) {
                                $ad_ids = $_SESSION['cart_addons'][$item_key]['addon_ids'];
                                if (is_array($ad_ids) && count($ad_ids) > 0) {
                                    $ad_ids = array_slice(array_unique(array_filter(array_map('intval', $ad_ids))), 0, 5);
                                    if (!empty($ad_ids)) {
                                        $placeholders = implode(',', array_fill(0, count($ad_ids), '?'));
                                        $stmt_ad_insert = $conn->prepare("
                                            SELECT id, name, price 
                                            FROM menu_addons 
                                            WHERE id IN ($placeholders) 
                                              AND (menu_id IS NULL OR menu_id = ?) 
                                              AND is_active = 1
                                            ORDER BY id ASC
                                        ");
                                        $stmt_ad_insert->execute(array_merge($ad_ids, [$food_id]));
                                        $addons_for_item = $stmt_ad_insert->fetchAll(PDO::FETCH_ASSOC);
                                        foreach ($addons_for_item as $adi) {
                                            $addons_unit_sum += (float)$adi['price'];
                                        }
                                    }
                                }
                            }

                            $effective_price = $base_price + $addons_unit_sum;
                            // บันทึก order_details ด้วย effective_price
                            $stmt_detail->execute([$order_id, $food_id, $qty_int, $effective_price]);

                            // บันทึก order_item_addons (snapshot ชื่อและราคา ณ ตอนสั่ง)
                            foreach ($addons_for_item as $adi) {
                                $addon_qty = min(max(1, $qty_int), 5);
                                $stmt_addon->execute([
                                    $order_id,
                                    $food_id,
                                    $adi['name'],
                                    $adi['price'],
                                    $addon_qty
                                ]);
                            }

                            // บันทึกคำสั่งเสริม/หมายเหตุของเมนู (ถ้ามี)
                            $item_note = trim((string)($_SESSION['cart_addons'][$item_key]['note'] ?? ''));
                            $item_note = preg_replace('/\s+/u', ' ', $item_note);
                            if ($item_note !== '') {
                                if (mb_strlen($item_note, 'UTF-8') > 120) {
                                    $item_note = mb_substr($item_note, 0, 120, 'UTF-8');
                                }
                                $stmt_addon->execute([
                                    $order_id,
                                    $food_id,
                                    'หมายเหตุ: ' . $item_note,
                                    0,
                                    1
                                ]);
                            }
                        }
                    }

                    $conn->commit();
                    unset($_SESSION['cart']);
                    unset($_SESSION['cart_addons']);

                    if ($order_status === 'paid') {
                        $msg = '✅ แนบสลิปสำเร็จ! ยืนยันการชำระเงินอัตโนมัติแล้ว — สั่งซื้อ #' . $order_id . ' เรียบร้อย!';
                    } else {
                        $msg = 'ส่งสลิปเรียบร้อย! อยู่ระหว่าง Admin ตรวจสอบ (Order #' . $order_id . ')';
                    }

                    echo "<script>
                        alert('" . addslashes($msg) . "');
                        window.location.href = 'my_orders.php';
                    </script>";
                    exit();
                    }
                }
            }
        }

    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        $error = 'เกิดข้อผิดพลาดในการสั่งซื้อ: ' . $e->getMessage();
    }
}

// คำนวณเวลารับอาหารเริ่มต้นและค่าขั้นต่ำจากเซิร์ฟเวอร์ (Asia/Bangkok = ปัจจุบัน + 5 นาที)
$tz_bkk = new DateTimeZone('Asia/Bangkok');
$server_now_bkk = new DateTime('now', $tz_bkk);
$server_min_bkk = (clone $server_now_bkk)->modify('+5 minutes');

$default_pickup_time = $server_min_bkk->format('H:i');
$server_min_time     = $default_pickup_time;
$server_timestamp    = $server_now_bkk->getTimestamp();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="tf-logged-in" content="<?= isset($_SESSION['user_id']) ? '1' : '0' ?>">
    <meta name="tf-user-id" content="<?= (int)($_SESSION['user_id'] ?? 0) ?>">
    <title>ชำระเงินและยืนยันการสั่งซื้อ - TwoFood</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <!-- Leaflet Map Assets (Local-first with CDN fallback) -->
    <link rel="stylesheet" href="assets/vendor/leaflet/leaflet.css" onerror="this.onerror=null;this.href='https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';">
    <script src="assets/vendor/leaflet/leaflet.js"></script>
    <script>
    if (typeof L === 'undefined') {
        document.write('<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"><\/script>');
        document.write('<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">');
    }
    </script>
    <style>
        .delivery-type-btn {
            background: #ffffff;
            color: #475569;
            border: 1.5px solid #e2e8f0;
            border-radius: 12px;
            padding: 10px 14px;
            font-size: 0.88rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            user-select: none;
        }
        .delivery-type-btn:hover {
            color: #7c3aed;
            border-color: #c4b5fd;
        }
        .delivery-type-btn.active {
            background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
            color: #ffffff;
            border-color: #7c3aed;
            box-shadow: 0 4px 14px rgba(124, 58, 237, 0.28);
        }
        /* ============================================================
           MOBILE / TABLET STYLES (< 1024px) — REDESIGNED TO MATCH REFERENCE
           ============================================================ */
        @media (max-width: 1023.98px) {
            .chk-desktop-only { display: none !important; }
            .chk-mobile-only { display: block !important; }

            body {
                background: #f4f6fa;
                font-family: 'Prompt', sans-serif;
                color: #1e293b;
                margin: 0;
                padding: 0;
            }

            /* 1. Mobile Header */
            .mb-chk-header {
                background: #ffffff;
                position: sticky;
                top: 0;
                z-index: 1030;
                padding: 10px 16px;
                border-bottom: 1px solid #f1f5f9;
                box-shadow: 0 1px 6px rgba(0, 0, 0, 0.03);
                display: flex;
                align-items: center;
                justify-content: space-between;
            }
            .mb-chk-header .navbar-brand-logo {
                font-size: 1.35rem;
                font-weight: 800;
                display: flex;
                align-items: center;
                gap: 6px;
                text-decoration: none;
                color: #7c3aed;
                background: none;
                -webkit-text-fill-color: initial;
            }
            .mb-chk-header .brand-title {
                color: #7c3aed;
                font-weight: 800;
            }
            .mb-chk-header .btn-back {
                background: #f5f3ff;
                color: #6d28d9;
                border: 1px solid #ddd6fe;
                border-radius: 999px;
                padding: 5px 14px;
                font-size: 0.8rem;
                font-weight: 600;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 4px;
                transition: all 0.2s ease;
            }
            .mb-chk-header .btn-back:hover {
                background: #ede9fe;
                color: #5b21b6;
            }

            /* Container */
            .mb-chk-container {
                padding: 14px 14px 40px 14px;
                max-width: 480px;
                margin: 0 auto;
            }

            /* Generic Card */
            .mb-chk-card {
                background: #ffffff;
                border-radius: 18px;
                padding: 16px;
                box-shadow: 0 4px 16px rgba(109, 40, 217, 0.05);
                border: 1px solid #f3e8ff;
                margin-bottom: 14px;
            }

            /* 2. Step Progress Bar Card */
            .mb-step-card {
                padding: 14px 10px;
            }
            .mb-step-grid {
                display: grid;
                grid-template-columns: 1fr 1fr 1fr;
                gap: 4px;
                text-align: center;
            }
            .mb-step-item {
                display: flex;
                flex-direction: column;
                align-items: center;
                gap: 5px;
            }
            .mb-step-circle {
                width: 32px;
                height: 32px;
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 0.95rem;
            }
            .mb-step-circle.done {
                background: #10b981;
                color: #ffffff;
            }
            .mb-step-circle.current {
                background: linear-gradient(135deg, #7c3aed, #6d28d9);
                color: #ffffff;
                box-shadow: 0 3px 8px rgba(124, 58, 237, 0.35);
            }
            .mb-step-circle.disabled {
                background: #94a3b8;
                color: #ffffff;
            }
            .mb-step-title {
                font-size: 0.72rem;
                font-weight: 600;
                line-height: 1.25;
            }
            .mb-step-title.done {
                color: #1e293b;
            }
            .mb-step-title.current {
                color: #6d28d9;
                font-weight: 700;
            }
            .mb-step-title.disabled {
                color: #64748b;
            }

            /* 3. PromptPay Payment Card */
            .mb-badge-promptpay {
                background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
                color: #ffffff;
                font-size: 0.76rem;
                font-weight: 700;
                padding: 6px 14px;
                border-radius: 999px;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                box-shadow: 0 4px 12px rgba(124, 58, 237, 0.28);
            }
            .mb-promptpay-title {
                font-size: 1.18rem;
                font-weight: 800;
                color: #0f172a;
                margin-top: 10px;
                margin-bottom: 12px;
                letter-spacing: -0.3px;
            }
            .mb-qr-box {
                background: #ffffff;
                border: 1.5px solid #ede9fe;
                border-radius: 16px;
                padding: 18px 14px;
                text-align: center;
                box-shadow: 0 4px 14px rgba(109, 40, 217, 0.04);
            }
            .mb-qr-img {
                width: 175px;
                height: 175px;
                object-fit: contain;
                border-radius: 10px;
                border: 1px solid #f1f5f9;
                margin-bottom: 12px;
                background: #ffffff;
            }
            .mb-amount-title {
                font-size: 1.05rem;
                font-weight: 700;
                color: #1e293b;
                margin-bottom: 6px;
            }
            .mb-amount-val {
                color: #7c3aed;
                font-weight: 800;
                font-size: 1.25rem;
            }
            .mb-account-info {
                font-size: 0.76rem;
                color: #475569;
                line-height: 1.6;
                margin-top: 6px;
            }
            .mb-account-info strong {
                color: #1e293b;
            }

            /* 4. Slip Upload Card */
            .mb-section-title {
                font-size: 0.92rem;
                font-weight: 700;
                color: #1e293b;
                display: flex;
                align-items: center;
                gap: 6px;
                margin-bottom: 10px;
            }
            .mb-section-title .req-star {
                color: #7c3aed;
            }
            .mb-upload-dropzone {
                border: 1.5px solid #ede9fe;
                background: #ffffff;
                border-radius: 14px;
                padding: 16px 12px;
                text-align: center;
                position: relative;
                cursor: pointer;
                transition: border-color 0.2s ease;
            }
            .mb-upload-dropzone:hover {
                border-color: #c4b5fd;
            }
            .mb-upload-icon-circle {
                width: 38px;
                height: 38px;
                border-radius: 8px;
                background: #f5f3ff;
                color: #7c3aed;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 1.2rem;
                margin-bottom: 10px;
            }
            .mb-file-btn-wrapper {
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 8px;
                display: flex;
                align-items: center;
                padding: 4px;
                max-width: 100%;
                overflow: hidden;
            }
            .mb-fake-choose-btn {
                background: #ede9fe;
                color: #6d28d9;
                font-size: 0.8rem;
                font-weight: 600;
                padding: 6px 14px;
                border-radius: 6px;
                white-space: nowrap;
                cursor: pointer;
            }
            .mb-fake-file-text {
                font-size: 0.78rem;
                color: #64748b;
                padding: 0 10px;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
                flex: 1;
                text-align: left;
            }
            .mb-upload-hint {
                font-size: 0.72rem;
                color: #94a3b8;
                margin-top: 8px;
            }

            /* 5. Customer Info & Summary Card */
            .mb-input-label {
                font-size: 0.8rem;
                font-weight: 700;
                color: #334155;
                margin-bottom: 5px;
                display: flex;
                align-items: center;
                gap: 5px;
            }
            .mb-input-group {
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 10px;
                padding: 8px 12px;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .mb-input-group:focus-within {
                background: #ffffff;
                border-color: #7c3aed;
                box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.12);
            }
            .mb-input-group i {
                color: #64748b;
                font-size: 0.95rem;
            }
            .mb-input-group input {
                border: none;
                outline: none;
                background: transparent;
                width: 100%;
                font-size: 0.85rem;
                font-family: 'Prompt', sans-serif;
                color: #1e293b;
            }

            /* Summary Box */
            .mb-order-summary-box {
                background: #f8fafc;
                border-radius: 12px;
                padding: 12px;
                margin-top: 14px;
                margin-bottom: 14px;
            }
            .mb-summary-head {
                font-size: 0.78rem;
                font-weight: 700;
                color: #1e293b;
                margin-bottom: 8px;
            }
            .mb-summary-row {
                display: flex;
                align-items: center;
                justify-content: space-between;
                font-size: 0.8rem;
                color: #334155;
                margin-bottom: 4px;
            }
            .mb-summary-total-row {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding-top: 8px;
                border-top: 1px dashed #cbd5e1;
                margin-top: 8px;
                font-size: 0.95rem;
                font-weight: 800;
                color: #0f172a;
            }
            .mb-summary-total-row .total-price {
                color: #7c3aed;
                font-size: 1.18rem;
            }

            /* 6. Confirm Order Submit Button */
            .mb-confirm-btn {
                background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
                color: #ffffff;
                border: none;
                border-radius: 12px;
                padding: 12px 16px;
                font-size: 0.95rem;
                font-weight: 700;
                width: 100%;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                box-shadow: 0 4px 14px rgba(124, 58, 237, 0.35);
                transition: all 0.2s ease;
                cursor: pointer;
            }
            .mb-confirm-btn:active {
                transform: scale(0.98);
                box-shadow: 0 2px 8px rgba(124, 58, 237, 0.25);
            }
        }

        /* ============================================================
           DESKTOP STYLES (>= 1024px) — MODERN PURPLE THEME DESIGN
           ============================================================ */
        @media (min-width: 1024px) {
            * { box-sizing: border-box; }
            body {
                font-family: 'Prompt', sans-serif;
                background-color: #f5f3ff;
                color: #1e1b4b;
                min-height: 100vh;
                display: flex;
                flex-direction: column;
            }
            .chk-mobile-only { display: none !important; }
            .chk-desktop-only { display: block !important; }

            /* Header 70px Height */
            .dt-header {
                background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 45%, #7c3aed 100%);
                height: 70px;
                padding: 0 28px;
                position: sticky;
                top: 0;
                z-index: 1030;
                box-shadow: 0 4px 20px rgba(76, 29, 149, 0.25);
                display: flex;
                align-items: center;
            }
            .dt-header-logo {
                font-family: 'Kanit', sans-serif;
                font-size: 1.65rem;
                font-weight: 800;
                color: #ffffff;
                text-decoration: none;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .dt-header-logo span.logo-gold { color: #fbbf24; }
            .dt-search-box {
                background: rgba(255, 255, 255, 0.2);
                border: 1px solid rgba(255, 255, 255, 0.3);
                border-radius: 999px;
                padding: 7px 18px;
                display: flex;
                align-items: center;
                width: 100%;
                max-width: 440px;
                backdrop-filter: blur(8px);
                transition: all 0.2s ease;
            }
            .dt-search-box:focus-within {
                background: rgba(255, 255, 255, 0.95);
                box-shadow: 0 4px 16px rgba(0, 0, 0, 0.15);
            }
            .dt-search-box input {
                border: none; outline: none; background: transparent; color: #ffffff;
                font-size: 0.9rem; width: 100%; font-family: 'Prompt', sans-serif;
            }
            .dt-search-box:focus-within input { color: #1e1b4b; }
            .dt-search-box input::placeholder { color: rgba(255, 255, 255, 0.75); }
            .dt-search-box:focus-within input::placeholder { color: #94a3b8; }
            .dt-search-box i { color: rgba(255, 255, 255, 0.85); }
            .dt-search-box:focus-within i { color: #7c3aed; }
            .dt-header-btn {
                background: rgba(255, 255, 255, 0.15);
                color: #ffffff;
                border: 1px solid rgba(255, 255, 255, 0.2);
                border-radius: 999px;
                padding: 8px 18px;
                font-size: 0.88rem;
                font-weight: 600;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                transition: all 0.2s ease;
            }
            .dt-header-btn:hover { background: rgba(255, 255, 255, 0.3); color: #ffffff; }

            /* Main Layout Container */
            .dt-checkout-container {
                max-width: 1240px;
                margin: 24px auto;
                padding: 0 20px;
                flex: 1;
                width: 100%;
            }

            /* 2. Page Header Bar Card */
            .dt-page-card {
                background: #ffffff;
                border-radius: 18px;
                padding: 18px 24px;
                box-shadow: 0 4px 20px rgba(109, 40, 217, 0.05);
                border: 1.5px solid #ede9fe;
                display: flex;
                align-items: center;
                justify-content: space-between;
                margin-bottom: 20px;
            }
            .dt-page-title-left {
                display: flex;
                align-items: center;
                gap: 14px;
            }
            .dt-page-icon-box {
                width: 46px;
                height: 46px;
                background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
                border-radius: 14px;
                display: flex;
                align-items: center;
                justify-content: center;
                color: #ffffff;
                font-size: 1.35rem;
                box-shadow: 0 4px 14px rgba(109, 40, 217, 0.25);
                flex-shrink: 0;
            }
            .dt-page-title-text h2 {
                font-size: 1.4rem;
                font-weight: 800;
                color: #1e1b4b;
                margin: 0;
            }
            .dt-page-title-text p {
                font-size: 0.83rem;
                color: #64748b;
                margin: 2px 0 0;
            }

            /* 3. Progress Stepper Card */
            .dt-stepper-card {
                background: #ffffff;
                border-radius: 18px;
                padding: 18px 40px;
                box-shadow: 0 4px 20px rgba(109, 40, 217, 0.05);
                border: 1.5px solid #ede9fe;
                margin-bottom: 24px;
                display: flex;
                align-items: center;
                justify-content: space-around;
            }
            .dt-step-item {
                display: flex;
                align-items: center;
                gap: 10px;
            }
            .dt-step-badge {
                width: 32px;
                height: 32px;
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                font-weight: 800;
                font-size: 0.88rem;
            }
            .dt-step-badge.done { background: #10b981; color: #ffffff; }
            .dt-step-badge.active { background: #7c3aed; color: #ffffff; box-shadow: 0 0 0 4px rgba(124, 58, 237, 0.2); }
            .dt-step-badge.disabled { background: #e2e8f0; color: #64748b; }

            .dt-step-text { font-size: 0.9rem; font-weight: 700; }
            .dt-step-text.done { color: #059669; }
            .dt-step-text.active { color: #6d28d9; }
            .dt-step-text.disabled { color: #94a3b8; font-weight: 600; }

            /* 4. Main 2-Column Grid */
            .dt-grid {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 24px;
                align-items: start;
            }
            .dt-card {
                background: #ffffff;
                border-radius: 20px;
                padding: 26px;
                border: 1.5px solid #ede9fe;
                box-shadow: 0 4px 20px rgba(109, 40, 217, 0.05);
                height: 100%;
                display: flex;
                flex-direction: column;
            }
            .dt-qr-box {
                background: #FAF5FF;
                border-radius: 16px;
                padding: 24px;
                border: 1.5px solid #F3E8FF;
                text-align: center;
                margin-bottom: 20px;
            }
            .dt-qr-img {
                max-width: 200px;
                border-radius: 12px;
                box-shadow: 0 4px 16px rgba(124, 58, 237, 0.12);
                border: 2px solid #ffffff;
            }

            /* Upload Drop Area */
            .dt-upload-area {
                background: #ffffff;
                border: 2px dashed #DDD6FE;
                border-radius: 16px;
                padding: 20px;
                text-align: center;
            }

            /* Footer */
            .dt-footer {
                background: linear-gradient(135deg, #2e1065 0%, #3b0764 100%);
                color: rgba(255, 255, 255, 0.7);
                padding: 24px 0;
                margin-top: 50px;
                text-align: center;
            }
            /* Marker Styling for Delivery Map */
            .shop-marker-icon, .customer-marker-icon {
                background: transparent !important;
                border: none !important;
            }
        }
        /* Delivery Map Enhanced Controls (Desktop & Mobile) */
        .shop-marker-icon, .customer-marker-icon {
            background: transparent !important;
            border: none !important;
        }
        .delivery-map-wrapper {
            position: relative;
            width: 100%;
            border-radius: 14px;
            overflow: hidden;
            background: #e2e8f0;
        }
        .delivery-map-wrapper.is-fullscreen {
            position: fixed !important;
            inset: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            z-index: 10050 !important;
            border-radius: 0 !important;
            margin: 0 !important;
        }
        .delivery-map-wrapper.is-fullscreen .delivery-map-canvas {
            height: 100% !important;
            width: 100% !important;
        }
        .map-crosshair-overlay {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            z-index: 500;
            pointer-events: none;
            display: none;
            width: 36px;
            height: 36px;
        }
        .delivery-map-wrapper.crosshair-active .map-crosshair-overlay {
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .map-crosshair-ring {
            width: 32px;
            height: 32px;
            border: 2.5px solid #ef4444;
            border-radius: 50%;
            background: rgba(239, 68, 68, 0.12);
            box-shadow: 0 0 0 2px rgba(255,255,255,0.85);
            position: relative;
        }
        .map-crosshair-ring::after {
            content: '';
            position: absolute;
            top: 50%;
            left: 50%;
            width: 6px;
            height: 6px;
            background: #ef4444;
            border-radius: 50%;
            transform: translate(-50%, -50%);
        }
        .map-floating-tools {
            position: absolute;
            bottom: 12px;
            left: 10px;
            right: 10px;
            z-index: 500;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            flex-wrap: wrap;
            pointer-events: none;
        }
        .map-floating-tools .map-tool-btn {
            pointer-events: auto;
            background: rgba(255, 255, 255, 0.96);
            border: 1px solid #cbd5e1;
            color: #1e1b4b;
            border-radius: 999px;
            padding: 5px 11px;
            font-size: 0.74rem;
            font-weight: 700;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.18);
            display: inline-flex;
            align-items: center;
            gap: 4px;
            cursor: pointer;
        }
        .map-floating-tools .map-tool-btn.btn-confirm-pin {
            background: linear-gradient(135deg, #7c3aed, #6d28d9);
            border-color: #6d28d9;
            color: #fff;
        }
    </style>
</head>
<body>

    <!-- ============================================================
         DESKTOP UI (>= 1024px)
         ============================================================ -->
    <div class="chk-desktop-only">
        <!-- 1. Top Header -->
        <header class="dt-header">
            <div class="container-fluid d-flex align-items-center justify-content-between px-2" style="max-width: 1360px; margin: 0 auto; width:100%;">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn p-0 border-0 text-white fs-4 me-1" style="line-height:1;" title="เมนู">☰</button>
                    <a href="index.php" class="dt-header-logo">
                        <span>🍔 Two</span><span class="logo-gold">Food</span>
                    </a>
                </div>

                <div class="dt-search-box">
                    <i class="bi bi-search me-2"></i>
                    <input type="text" placeholder="ค้นหาเมนูอาหาร..." onkeyup="if(event.key==='Enter'){window.location.href='index.php?search='+encodeURIComponent(this.value);}">
                </div>

                <div class="d-flex align-items-center gap-3">
                    <?php if (isset($_SESSION['user_id'])): ?>
                        <div class="position-relative" id="notif-bell-wrap">
                            <button id="notif-bell-btn" onclick="toggleNotifCenter(event)" title="การแจ้งเตือน" class="dt-header-btn position-relative border-0" style="padding: 8px 12px;">
                                <i class="bi bi-bell-fill fs-5"></i>
                                <span id="notif-unread-dot" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.62rem;min-width:16px;display:none;">0</span>
                            </button>
                            <div id="notif-center" style="display:none;position:absolute;right:0;top:calc(100% + 10px);width:320px;background:#fff;border-radius:18px;box-shadow:0 12px 36px rgba(88,28,135,.2);z-index:9999;font-family:'Prompt',sans-serif;overflow:hidden;">
                                <div style="background:linear-gradient(135deg,#6d28d9,#7c3aed);color:#fff;padding:12px 16px;font-weight:700;font-size:.95rem;display:flex;align-items:center;justify-content:space-between;">
                                    <span><i class="bi bi-bell-fill me-2"></i>การแจ้งเตือนออเดอร์</span>
                                    <button onclick="clearNotifHistory()" style="background:rgba(255,255,255,.2);border:none;color:#fff;border-radius:8px;padding:2px 8px;font-size:.72rem;cursor:pointer;">ล้าง</button>
                                </div>
                                <div id="notif-list" style="max-height:340px;overflow-y:auto;padding:8px 0;">
                                    <div class="text-center py-4 text-muted small" id="notif-empty"><i class="bi bi-check2-all d-block fs-3 mb-1"></i>ยังไม่มีการแจ้งเตือน</div>
                                </div>
                                <div style="border-top:1px solid #f1f5f9;padding:8px 16px;text-align:center;">
                                    <a href="my_orders.php" style="font-size:.82rem;color:#7c3aed;text-decoration:none;font-weight:600;">ดูประวัติออเดอร์ทั้งหมด →</a>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <a href="cart.php" class="dt-header-btn text-decoration-none">
                        <i class="bi bi-cart-fill text-warning"></i>
                        <span>ตะกร้าสินค้า <?= $cart_count > 0 ? "({$cart_count})" : "" ?></span>
                    </a>

                    <?php if (isset($_SESSION['user_id'])): ?>
                        <div class="dropdown">
                            <button class="dt-header-btn dropdown-toggle border-0" type="button" data-bs-toggle="dropdown">
                                <div class="bg-warning text-dark fw-bold rounded-circle d-flex align-items-center justify-content-center overflow-hidden shadow-sm" style="width: 28px; height: 28px; font-size: 0.85rem;">
                                    <?php if (!empty($_SESSION['profile_image']) && file_exists(__DIR__ . '/uploads/profiles/' . $_SESSION['profile_image'])): ?>
                                        <img src="uploads/profiles/<?= htmlspecialchars($_SESSION['profile_image']); ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;">
                                    <?php else: ?>
                                        <?= mb_substr($_SESSION['fullname'] ?? $user['fullname'] ?? 'U', 0, 1, 'UTF-8'); ?>
                                    <?php endif; ?>
                                </div>
                                <span><?= htmlspecialchars($_SESSION['fullname'] ?? $user['fullname'] ?? 'ลูกค้า'); ?></span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 mt-2">
                                <li><a class="dropdown-item py-2 fw-semibold" style="color:#6d28d9;" href="my_orders.php"><i class="bi bi-receipt me-2"></i> ประวัติการสั่งซื้อ</a></li>
                                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                                    <li><a class="dropdown-item py-2 fw-semibold" style="color:#6d28d9;" href="admin_orders.php"><i class="bi bi-receipt-cutoff me-2"></i> ระบบออเดอร์ห้องครัว</a></li>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item py-2 text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i> ออกจากระบบ</a></li>
                            </ul>
                        </div>
                    <?php else: ?>
                        <a href="login.php" class="dt-header-btn text-decoration-none">เข้าสู่ระบบ</a>
                        <a href="register.php" class="btn btn-warning rounded-pill px-3 py-1 fw-bold text-dark" style="font-size:0.88rem;">สมัครสมาชิก</a>
                    <?php endif; ?>
                </div>
            </div>
        </header>

        <!-- Main Desktop Container -->
        <div class="dt-checkout-container">
            <!-- 2. Page Header Bar -->
            <div class="dt-page-card">
                <div class="dt-page-title-left">
                    <div class="dt-page-icon-box">
                        <i class="bi bi-credit-card-fill"></i>
                    </div>
                    <div class="dt-page-title-text">
                        <h2>ชำระเงินและยืนยันการสั่งซื้อ</h2>
                        <p>กรุณาชำระเงินตามช่องทางที่เลือก เพื่อยืนยันการสั่งซื้อ</p>
                    </div>
                </div>
                <a href="cart.php" class="btn btn-outline-purple rounded-pill px-4 fw-semibold" style="border: 1.5px solid #ddd6fe; color: #6d28d9; background: #fff; font-size: 0.85rem;">
                    <i class="bi bi-arrow-left me-1"></i> ย้อนกลับไปตะกร้า
                </a>
            </div>

            <!-- 3. Progress Stepper -->
            <div class="dt-stepper-card">
                <div class="dt-step-item">
                    <span class="dt-step-badge done"><i class="bi bi-check-lg"></i></span>
                    <span class="dt-step-text done">เลือกอาหาร</span>
                </div>
                <div class="text-muted opacity-25 fs-5">›</div>
                <div class="dt-step-item">
                    <span class="dt-step-badge active">2</span>
                    <span class="dt-step-text active">ชำระเงินและยืนยันสั่งซื้อ</span>
                </div>
                <div class="text-muted opacity-25 fs-5">›</div>
                <div class="dt-step-item">
                    <span class="dt-step-badge disabled">3</span>
                    <span class="dt-step-text disabled">สำเร็จ</span>
                </div>
            </div>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger border-0 shadow-sm rounded-4 py-3 px-4 mb-4">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if ($has_unavailable): ?>
                <div class="alert alert-danger border-2 border-danger rounded-4 py-3 px-4 mb-4 shadow-sm" style="background:#FFF1F2; color:#9F1239;">
                    <h5 class="fw-bold mb-2"><i class="bi bi-exclamation-octagon-fill text-danger me-2"></i>⚠️ มีสินค้าบางรายการหมดหรือปิดขายแล้ว ไม่สามารถสั่งซื้อได้</h5>
                    <ul class="mb-2 ps-3 fw-semibold">
                        <?php foreach ($unavailable_items as $u_name): ?>
                            <li><?= htmlspecialchars($u_name); ?> — สินค้าหมด/ปิดขายแล้ว</li>
                        <?php endforeach; ?>
                    </ul>
                    <a href="cart.php" class="btn btn-sm btn-danger rounded-pill px-3 py-1 fw-bold">
                        <i class="bi bi-cart me-1"></i> กลับไปนำสินค้าออกจากตะกร้า
                    </a>
                </div>
            <?php endif; ?>

            <!-- 4. Main 2-Column Form -->
            <form method="POST" action="" enctype="multipart/form-data" id="checkoutForm_dt">
                <?= csrf_field(); ?>
                <div class="dt-grid">
                    
                    <!-- LEFT COLUMN: PromptPay QR & Slip Attachment -->
                    <div class="dt-card">
                        <div class="mb-3">
                            <span class="badge rounded-pill text-white px-3 py-2 fw-bold" style="background: linear-gradient(135deg, #7c3aed 0%, #9333ea 100%); font-size: 0.82rem;">
                                <i class="bi bi-qr-code-scan me-1.5"></i> ชำระเงินผ่าน PromptPay / สแกน QR
                            </span>
                            <h4 class="fw-bold text-dark mt-3 mb-2" style="font-size: 1.35rem;">สแกนชำระเงินก่อนสั่งซื้อ</h4>
                        </div>

                        <!-- PromptPay QR Box -->
                        <div class="dt-qr-box">
                            <?php if (!$has_payment_channel): ?>
                                <div class="text-center py-4">
                                    <div class="text-warning fs-1 mb-2"><i class="bi bi-exclamation-circle-fill"></i></div>
                                    <div class="fw-bold text-danger fs-6 mb-1">ร้านยังไม่ตั้งค่าช่องทางชำระเงิน</div>
                                    <small class="text-muted">กรุณาติดต่อร้านค้าเพื่อสอบถามช่องทางการชำระเงิน</small>
                                </div>
                            <?php else: ?>
                                <?php if (!empty($payment_promptpay)): 
                                    $clean_pp = preg_replace('/[^0-9]/', '', $payment_promptpay);
                                ?>
                                    <img src="assets/images/promptpay_qr.png" 
                                         alt="PromptPay QR Code" 
                                         class="img-fluid dt-qr-img mb-3"
                                         onerror="this.src='https://promptpay.io/<?= htmlspecialchars($clean_pp); ?>/<?= number_format($total_amount, 2, '.', ''); ?>.png';">
                                <?php else: ?>
                                    <img src="assets/images/promptpay_qr.png" 
                                         alt="PromptPay QR Code" 
                                         class="img-fluid dt-qr-img mb-3"
                                         onerror="this.style.display='none';">
                                <?php endif; ?>
                                
                                <div class="fw-bold text-dark fs-5">
                                    ยอดที่ต้องชำระ: <span id="promptpay_amount_dt" style="color:#6d28d9; font-size:1.75rem; font-weight:800;"><?= number_format($total_amount, 2); ?></span> บาท
                                </div>
                                <div class="small text-muted mt-2 d-flex flex-column gap-1" style="font-size: 0.83rem;">
                                    <?php if (!empty($payment_name)): ?>
                                        <div><strong>ชื่อบัญชี:</strong> <?= htmlspecialchars($payment_name); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($payment_promptpay)): ?>
                                        <div>
                                            <strong>พร้อมเพย์ (PromptPay):</strong> <?= htmlspecialchars($payment_promptpay); ?>
                                            <button type="button" class="btn btn-sm btn-link p-0 border-0 ms-1 text-purple" style="color:#7c3aed;" onclick="navigator.clipboard.writeText('<?= htmlspecialchars(preg_replace('/[^0-9]/', '', $payment_promptpay)); ?>');alert('คัดลอกเบอร์พร้อมเพย์เรียบร้อย');" title="คัดลอก">
                                                <i class="bi bi-copy"></i>
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($payment_account)): ?>
                                        <div><strong>เลขบัญชี:</strong> <?= htmlspecialchars($payment_account); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($payment_bank)): ?>
                                        <div><strong>ธนาคาร:</strong> <?= htmlspecialchars($payment_bank); ?></div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Slip Upload Box -->
                        <div class="mt-auto">
                            <label class="form-label fw-bold text-dark mb-2" style="font-size:0.92rem;">
                                <i class="bi bi-camera-fill text-purple me-1" style="color:#7c3aed;"></i> แนบสลิปการโอนเงิน <span style="color:#ef4444;">* (จำเป็นต้องแนบ)</span>
                            </label>
                            <div class="dt-upload-area">
                                <div class="mb-2">
                                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle" style="width:48px;height:48px;background:#f3e8ff;color:#7c3aed;font-size:1.4rem;">
                                        <i class="bi bi-file-earmark-arrow-up"></i>
                                    </div>
                                </div>
                                
                                <div class="d-flex align-items-center justify-content-center gap-2 flex-wrap mb-2">
                                    <label for="slipInput_dt" class="btn text-white rounded-pill px-4 py-2 fw-bold mb-0" style="background: linear-gradient(135deg, #7c3aed, #6d28d9); font-size:0.85rem; cursor:pointer;">
                                        <i class="bi bi-person me-1"></i> เลือกไฟล์
                                    </label>
                                    <span id="fileNameDisplay_dt" class="text-muted small px-3 py-1.5 rounded-pill bg-light border" style="font-size:0.8rem;">ไม่ได้เลือกไฟล์ใด</span>
                                    <input type="file" name="slip_image" id="slipInput_dt" class="d-none" accept="image/*" onchange="previewSlipDt(event)" required>
                                </div>
                                
                                <small class="text-muted d-block" style="font-size:0.75rem;">อัปโหลดภาพถ่ายสลิปหรือหลักฐานการโอนเงิน</small>
                                <img id="slipPreview_dt" class="img-fluid rounded-3 mt-3 shadow-sm d-none" style="max-height: 180px; object-fit: contain;">
                            </div>

                            <div id="easyslipBanner_dt" class="d-none mt-3 p-3 rounded-3 border d-flex align-items-start gap-2" style="font-size:0.88rem;"></div>
                        </div>
                    </div>

                    <!-- RIGHT COLUMN: Receiver Info & Order Summary -->
                    <div class="dt-card">
                        <h5 class="fw-bold text-dark mb-4 d-flex align-items-center gap-2" style="font-size:1.15rem;">
                            <i class="bi bi-people-fill" style="color:#7c3aed;"></i> ข้อมูลผู้รับอาหาร &amp; สรุปรายการ
                        </h5>

                        <div class="mb-3">
                            <label for="customer_name_dt" class="form-label fw-semibold text-dark small">👤 ชื่อผู้สั่งซื้อ / ชื่อรับอาหาร</label>
                            <input type="text" 
                                   name="customer_name" 
                                   id="customer_name_dt" 
                                   class="form-control border-0 py-2.5 px-3 rounded-3" 
                                   style="background: #F8FAFC; font-size: 0.9rem;"
                                   value="<?= htmlspecialchars($user['fullname'] ?? $user['phone'] ?? ''); ?>" 
                                   placeholder="ระบุชื่อสำหรับรับอาหาร" 
                                   required>
                        </div>

                        <!-- Delivery Option Selector (รับเอง / ให้ไปส่ง) -->
                        <?php if (DELIVERY_ENABLED): ?>
                        <div class="mb-3">
                            <label class="form-label fw-bold text-dark small d-flex align-items-center gap-1.5 mb-2">
                                <i class="bi bi-geo-alt-fill text-purple"></i> รูปแบบการรับอาหาร <span class="text-danger">*</span>
                            </label>
                            <div class="d-flex gap-2 p-1 rounded-3" style="background:#f1f5f9; border:1px solid #e2e8f0;">
                                <label class="delivery-type-btn flex-fill text-center active" id="btn_type_pickup_dt" onclick="selectDeliveryType('pickup', 'dt', event)">
                                    <input type="radio" name="delivery_type" value="pickup" class="d-none" checked>
                                    <i class="bi bi-shop me-1.5"></i> รับเองที่ร้าน
                                </label>
                                <label class="delivery-type-btn flex-fill text-center" id="btn_type_delivery_dt" onclick="selectDeliveryType('delivery', 'dt', event)">
                                    <input type="radio" name="delivery_type" value="delivery" class="d-none">
                                    <i class="bi bi-bicycle me-1.5"></i> ให้ไปส่ง
                                </label>
                            </div>
                        </div>

                        <!-- Delivery Details Section (แสดงเมื่อเลือก ให้ไปส่ง) -->
                        <div id="delivery_section_dt" class="mb-3 d-none">
                            <div class="p-3 rounded-4" style="background:#FAF5FF; border:1.5px solid #E9D5FF;">
                                
                                <!-- Village Selection (เฉพาะบ้านห้วยยาง & บ้านแหลมทอง) -->
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-dark small mb-1.5 d-flex align-items-center justify-content-between">
                                        <span><i class="bi bi-houses-fill text-purple me-1"></i> เลือกหมู่บ้านปลายทาง <span class="text-danger">*</span></span>
                                        <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1" style="font-size:0.75rem;"><i class="bi bi-gift-fill me-1"></i>ส่งฟรี</span>
                                    </label>
                                    <div class="d-flex gap-2">
                                        <label class="btn btn-sm flex-fill rounded-3 text-center py-2 fw-bold active village-btn-dt" id="btn_vil_hy_dt" style="font-size:0.85rem; border:1.5px solid #7c3aed; background:linear-gradient(135deg, #7c3aed, #6d28d9); color:#fff; cursor:pointer;" onclick="selectVillage('บ้านห้วยยาง', 'dt')">
                                            <input type="radio" name="delivery_village" value="บ้านห้วยยาง" class="d-none" checked>
                                            🏡 บ้านห้วยยาง
                                        </label>
                                        <label class="btn btn-sm flex-fill rounded-3 text-center py-2 fw-bold village-btn-dt" id="btn_vil_lt_dt" style="font-size:0.85rem; border:1.5px solid #e2e8f0; background:#fff; color:#475569; cursor:pointer;" onclick="selectVillage('บ้านแหลมทอง', 'dt')">
                                            <input type="radio" name="delivery_village" value="บ้านแหลมทอง" class="d-none">
                                            🏡 บ้านแหลมทอง
                                        </label>
                                    </div>
                                    <small class="text-muted d-block mt-1" style="font-size:0.75rem;">* บริการจัดส่งฟรีเฉพาะผู้พักอาศัยในบ้านห้วยยาง และ บ้านแหลมทอง เท่านั้น</small>
                                </div>

                                <div class="d-flex align-items-center justify-content-between mb-2">
                                    <label class="form-label fw-bold text-dark small mb-0">
                                        <i class="bi bi-pin-map-fill text-purple me-1"></i> ปักหมุดตำแหน่งจัดส่ง <span class="text-danger">*</span>
                                    </label>
                                    <button type="button" class="btn btn-sm rounded-pill px-3 py-1 fw-bold" style="font-size:0.75rem; color:#7c3aed; border:1px solid #d8b4fe; background:#fff;" onclick="getCurrentLocation('dt')">
                                        <i class="bi bi-crosshair me-1"></i> ใช้ตำแหน่งปัจจุบัน
                                    </button>
                                </div>

                                <!-- Leaflet Map Box (Desktop) -->
                                <div class="delivery-map-wrapper border shadow-sm mb-2" id="delivery_map_wrap_dt">
                                    <div id="delivery_map_dt" class="delivery-map-canvas" style="height:380px; width:100%; z-index:1;"></div>
                                    <div class="map-floating-tools">
                                        <button type="button" class="map-tool-btn" onclick="recenterDeliveryMap('dt')" title="กลับไปที่ร้าน/หมู่บ้าน">
                                            <i class="bi bi-compass-fill text-purple"></i> กลับไปที่ร้าน/หมู่บ้าน
                                        </button>
                                        <button type="button" class="map-tool-btn" id="btn_map_fs_dt" onclick="toggleMapFullscreen('dt')" title="ขยายแผนที่เต็มจอ">
                                            <i class="bi bi-arrows-fullscreen"></i> เต็มจอ
                                        </button>
                                    </div>
                                </div>

                                <!-- Privacy Notice -->
                                <div class="text-muted d-flex align-items-center gap-1.5 mb-2.5" style="font-size:0.75rem;">
                                    <i class="bi bi-shield-check text-success"></i> ตำแหน่งนี้ร้านจะเห็นเพื่อจัดส่งเท่านั้น
                                </div>

                                <!-- Hidden Lat/Lng Inputs -->
                                <input type="hidden" name="delivery_lat" id="delivery_lat_dt" value="<?= htmlspecialchars($last_delivery_lat); ?>">
                                <input type="hidden" name="delivery_lng" id="delivery_lng_dt" value="<?= htmlspecialchars($last_delivery_lng); ?>">

                                <!-- Delivery Fee & Distance Status Banner -->
                                <div id="delivery_calc_box_dt" class="p-2.5 rounded-3 mb-2.5 d-none" style="background:#fff; border:1px solid #ddd6fe;">
                                    <div class="d-flex align-items-center justify-content-between flex-wrap small">
                                        <span id="delivery_dist_text_dt" class="fw-semibold text-secondary"></span>
                                        <span id="delivery_fee_text_dt" class="fw-bold" style="color:#10b981; font-size:0.95rem;"></span>
                                    </div>
                                    <div id="delivery_radius_error_dt" class="text-danger small mt-1 fw-bold d-none"></div>
                                </div>

                                <!-- Address details note (บังคับ ไม่เกิน 300 ตัวอักษร) -->
                                <div class="mb-2.5">
                                    <label for="delivery_note_dt" class="form-label fw-semibold text-dark small mb-1">
                                        🏠 รายละเอียดที่อยู่จัดส่ง <span class="text-danger">*</span>
                                    </label>
                                    <textarea name="delivery_note" 
                                              id="delivery_note_dt" 
                                              rows="2" 
                                              maxlength="300" 
                                              class="form-control border-0 py-2 px-3 rounded-3" 
                                              style="background:#fff; font-size:0.85rem;" 
                                              placeholder="ระบุบ้านเลขที่ ซอย/คุ้ม จุดสังเกตในหมู่บ้าน (ไม่เกิน 300 ตัวอักษร)"><?= htmlspecialchars($last_delivery_note); ?></textarea>
                                </div>

                                <!-- Contact phone for delivery (บังคับ รูปแบบเบอร์ไทย) -->
                                <div>
                                    <label for="delivery_phone_dt" class="form-label fw-semibold text-dark small mb-1">
                                        📞 เบอร์โทรศัพท์ติดต่อสำหรับจัดส่ง <span class="text-danger">*</span>
                                    </label>
                                    <input type="tel" 
                                           name="delivery_phone" 
                                           id="delivery_phone_dt" 
                                           maxlength="10" 
                                           class="form-control border-0 py-2 px-3 rounded-3" 
                                           style="background:#fff; font-size:0.85rem;" 
                                           value="<?= htmlspecialchars($last_delivery_phone); ?>" 
                                           placeholder="เบอร์มือถือ 10 หลัก (เช่น 0812345678)">
                                </div>
                            </div>
                        </div>
                        <?php else: ?>
                            <input type="hidden" name="delivery_type" value="pickup">
                        <?php endif; ?>

                        <div class="mb-4" id="pickup_time_group_dt">
                            <label for="pickup_time_dt" class="form-label fw-semibold text-dark small" id="pickup_time_label_dt">⏰ ระบุเวลารับอาหารที่สะดวก</label>
                            <input type="time" 
                                   name="pickup_time" 
                                   id="pickup_time_dt" 
                                   class="form-control border-0 py-2.5 px-3 rounded-3" 
                                   style="background: #F8FAFC; font-size: 0.9rem;"
                                   value="<?= htmlspecialchars($default_pickup_time); ?>"
                                   min="<?= htmlspecialchars($server_min_time); ?>"
                                   required>
                            <div id="pickup_time_error_dt" class="text-danger small mt-1.5 fw-bold d-none">
                                <i class="bi bi-exclamation-circle-fill me-1"></i> กรุณาเลือกเวลาที่ยังไม่ถึง
                            </div>
                        </div>

                        <!-- Food Items Summary -->
                        <div class="p-3.5 rounded-4 mb-4 flex-grow-1" style="background: #F8FAFC; border: 1px solid #f1f5f9;">
                            <h6 class="fw-bold small text-muted text-uppercase mb-3">รายการอาหารที่สั่งซื้อ</h6>
                            <?php foreach ($order_items as $item): ?>
                                <div class="py-2 border-bottom text-dark fw-semibold" style="font-size:0.88rem; border-color:#f1f5f9 !important; <?= !$item['is_available'] ? 'background:#fff1f2; padding-left:8px; padding-right:8px; border-radius:8px;' : ''; ?>">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span>
                                            <?= htmlspecialchars($item['name']); ?> 
                                            <strong style="color:#6d28d9;">x<?= $item['qty']; ?></strong>
                                            <?php if (!$item['is_available']): ?>
                                                <span class="badge bg-danger rounded-pill ms-1" style="font-size:0.7rem;">ปิดขาย / หมด</span>
                                            <?php endif; ?>
                                        </span>
                                        <span class="fw-bold <?= !$item['is_available'] ? 'text-decoration-line-through text-muted' : ''; ?>">
                                            <?= number_format($item['subtotal'], 2); ?> ฿
                                        </span>
                                    </div>
                                    <?php if (!empty($item['addons'])): ?>
                                        <div class="text-muted small mt-1" style="font-size:0.8rem; font-weight:normal;">
                                            <i class="bi bi-plus-circle text-primary me-1"></i><?= htmlspecialchars(implode(', ', array_map(function($a) { return $a['name'] . ' (+' . number_format($a['price'], 0) . '฿)'; }, $item['addons']))); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($item['item_note'])): ?>
                                        <div class="small mt-1 fw-semibold" style="font-size:0.8rem; color:#7c3aed;">
                                            <i class="bi bi-chat-left-text-fill me-1"></i>หมายเหตุ: <?= htmlspecialchars($item['item_note']); ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="d-flex justify-content-between align-items-center py-1.5 text-muted small" id="summary_delivery_row_dt" style="display:none !important;">
                                <span><i class="bi bi-bicycle me-1 text-purple"></i>ค่าจัดส่ง (ในหมู่บ้าน):</span>
                                <span class="fw-bold text-success" id="summary_delivery_fee_dt">ฟรี (0.00 ฿)</span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center pt-3 fw-bold text-dark fs-5">
                                <span>ราคารวมทั้งสิ้น (เฉพาะที่เปิดขาย):</span>
                                <span style="color:#6d28d9; font-size:1.65rem; font-weight:800;" id="total_amount_display_dt"><?= number_format($total_amount, 2); ?> ฿</span>
                            </div>
                        </div>

                        <!-- Big Submit Button -->
                        <div class="alert alert-danger rounded-3 p-2.5 small fw-semibold mb-2 tf-rt-store-closed-banner" style="display:<?= !$is_store_open ? 'flex' : 'none' ?>; align-items:center; gap:8px;">
                            <span>🔴</span><span class="tf-rt-store-closed-msg"><?= htmlspecialchars($store_close_msg); ?></span>
                        </div>
                        <div class="alert alert-success rounded-3 p-2.5 small fw-semibold mb-2 tf-rt-store-open-banner" style="display:none; align-items:center; gap:8px;">
                            <span>🟢 ร้านเปิดให้บริการแล้ว สามารถกดยืนยันสั่งซื้อได้</span>
                        </div>
                        <?php if ($has_unavailable): ?>
                            <button type="button" class="btn btn-secondary w-100 py-3 rounded-4 fw-bold fs-5 shadow-sm mt-auto" disabled style="cursor:not-allowed; opacity:0.75;">
                                <i class="bi bi-slash-circle me-2"></i> มีสินค้าปิดขายในตะกร้า (ไม่สามารถสั่งได้)
                            </button>
                            <div class="text-center mt-2">
                                <a href="cart.php" class="text-danger small fw-bold text-decoration-none">
                                    <i class="bi bi-arrow-left me-1"></i> คลิกที่นี่เพื่อไปลบสินค้าที่ปิดขายออกจากตะกร้า
                                </a>
                            </div>
                        <?php elseif ($available_items_count == 0): ?>
                            <button type="button" class="btn btn-secondary w-100 py-3 rounded-4 fw-bold fs-5 shadow-sm mt-auto" disabled>
                                <i class="bi bi-cart-x me-2"></i> ไม่มีรายการอาหารที่สั่งซื้อได้
                            </button>
                        <?php elseif (!$has_payment_channel): ?>
                            <button type="button" class="btn btn-secondary w-100 py-3 rounded-4 fw-bold fs-5 shadow-sm mt-auto" disabled style="background:#94a3b8;cursor:not-allowed;">
                                <i class="bi bi-exclamation-triangle me-2"></i> ร้านยังไม่ตั้งค่าช่องทางชำระเงิน
                            </button>
                        <?php else: ?>
                            <button type="submit" id="submitBtn_dt" class="btn text-white w-100 py-3 rounded-4 fw-bold fs-5 shadow-sm mt-auto" style="background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%); border: none;">
                                <i class="bi bi-shield-check me-2"></i> ยืนยันสลิป &amp; สั่งซื้อ
                            </button>
                        <?php endif; ?>
                        
                        <div id="verifyLoader_dt" class="d-none text-center py-3">
                            <div class="spinner-border" style="color:#7c3aed;" role="status"></div>
                            <p class="text-muted small mt-2">🔍 กำลังตรวจสอบสลิปและบันทึกข้อมูล...</p>
                        </div>
                    </div>

                </div>
            </form>
        </div>

        <!-- 6. Desktop Footer -->
        <footer class="dt-footer">
            <div class="container text-center">
                <div class="dt-header-logo justify-content-center mb-2" style="font-size: 1.4rem;">
                    <span>🍔 Two</span><span class="logo-gold">Food</span>
                </div>
                <p class="small mb-1 opacity-75">บริการสั่งอาหารออนไลน์ สะดวก รวดเร็ว อร่อยทุกมื้อ</p>
                <small class="opacity-50">&copy; <?= date('Y'); ?> TwoFood. All rights reserved.</small>
            </div>
        </footer>
    </div>

    <!-- ============================================================
         MOBILE UI (< 1024px) — REDESIGNED TO MATCH REFERENCE IMAGE
         ============================================================ -->
    <div class="chk-mobile-only">
        <!-- 1. Mobile Header -->
        <header class="mb-chk-header">
            <a class="navbar-brand-logo" href="index.php">
                <span class="fs-4">🍔</span>
                <span class="brand-title">TwoFood</span>
                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                    <span class="badge rounded-pill bg-warning text-dark fw-bold ms-1" style="font-size:0.65rem;">Admin</span>
                <?php endif; ?>
            </a>
            <a href="cart.php" class="btn-back">
                <i class="bi bi-arrow-left"></i> ย้อนกลับ
            </a>
        </header>

        <div class="mb-chk-container">
            <!-- 2. Step Progress Bar Card -->
            <div class="mb-chk-card mb-step-card">
                <div class="mb-step-grid">
                    <!-- Step 1: Done -->
                    <div class="mb-step-item">
                        <div class="mb-step-circle done">
                            <i class="bi bi-check-lg"></i>
                        </div>
                        <span class="mb-step-title done">เลือกรายการ</span>
                    </div>

                    <!-- Step 2: Current -->
                    <div class="mb-step-item">
                        <div class="mb-step-circle current">
                            <i class="bi bi-qr-code-scan"></i>
                        </div>
                        <span class="mb-step-title current">ชำระเงินก่อนสั่งซื้อ</span>
                    </div>

                    <!-- Step 3: Disabled -->
                    <div class="mb-step-item">
                        <div class="mb-step-circle disabled">
                            <i class="bi bi-clipboard-check"></i>
                        </div>
                        <span class="mb-step-title disabled">สำเร็จ</span>
                    </div>
                </div>
            </div>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger border-0 shadow-sm rounded-4 py-2 px-3 mb-3" style="font-size:0.85rem;">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i><?= htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if ($has_unavailable): ?>
                <div class="alert alert-danger border-2 border-danger rounded-4 py-3 px-3 mb-3 shadow-sm" style="background:#FFF1F2; color:#9F1239; font-size:0.85rem;">
                    <div class="fw-bold mb-1 d-flex align-items-center gap-1">
                        <i class="bi bi-exclamation-octagon-fill text-danger fs-6"></i>
                        <span>มีสินค้าบางรายการหมดหรือปิดขายแล้ว</span>
                    </div>
                    <ul class="mb-2 ps-3 fw-semibold small">
                        <?php foreach ($unavailable_items as $u_name): ?>
                            <li><?= htmlspecialchars($u_name); ?> — ปิดขายแล้ว</li>
                        <?php endforeach; ?>
                    </ul>
                    <a href="cart.php" class="btn btn-sm btn-danger rounded-pill px-3 py-1 fw-bold w-100 text-center" style="font-size:0.78rem;">
                        <i class="bi bi-cart me-1"></i> กลับไปนำสินค้าออกจากตะกร้า
                    </a>
                </div>
            <?php endif; ?>

            <form method="POST" action="" enctype="multipart/form-data" id="checkoutForm_mb">
                <?= csrf_field(); ?>
                <!-- 3. PromptPay Payment Card -->
                <div class="mb-chk-card text-center mb-3">
                    <div>
                        <span class="mb-badge-promptpay">
                            <i class="bi bi-shield-check"></i> ชำระเงินผ่าน PromptPay / สแกน QR
                        </span>
                    </div>
                    <div class="mb-promptpay-title">สแกนชำระเงินก่อนสั่งซื้อ</div>

                    <!-- QR Code Box -->
                    <div class="mb-qr-box">
                        <?php if (!$has_payment_channel): ?>
                            <div class="text-center py-4">
                                <div class="text-warning fs-1 mb-2"><i class="bi bi-exclamation-circle-fill"></i></div>
                                <div class="fw-bold text-danger fs-6 mb-1">ร้านยังไม่ตั้งค่าช่องทางชำระเงิน</div>
                                <small class="text-muted">กรุณาติดต่อร้านค้าเพื่อสอบถามช่องทางการชำระเงิน</small>
                            </div>
                        <?php else: ?>
                            <?php if (!empty($payment_promptpay)): 
                                $clean_pp = preg_replace('/[^0-9]/', '', $payment_promptpay);
                            ?>
                                <img src="assets/images/promptpay_qr.png" 
                                     alt="PromptPay QR Code" 
                                     class="mb-qr-img shadow-sm"
                                     onerror="this.src='https://promptpay.io/<?= htmlspecialchars($clean_pp); ?>/<?= number_format($total_amount, 2, '.', ''); ?>.png';">
                            <?php else: ?>
                                <img src="assets/images/promptpay_qr.png" 
                                     alt="PromptPay QR Code" 
                                     class="mb-qr-img shadow-sm"
                                     onerror="this.style.display='none';">
                            <?php endif; ?>
                            
                            <div class="mb-amount-title">
                                ยอดที่ต้องชำระ: <span id="promptpay_amount_mb" class="mb-amount-val"><?= number_format($total_amount, 2); ?></span> บาท
                            </div>
                            <div class="mb-account-info">
                                <?php if (!empty($payment_name)): ?>
                                    <div><strong>ชื่อบัญชี:</strong> <?= htmlspecialchars($payment_name); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($payment_promptpay)): ?>
                                    <div><strong>พร้อมเพย์ (PromptPay):</strong> <?= htmlspecialchars($payment_promptpay); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($payment_account)): ?>
                                    <div><strong>เลขบัญชี:</strong> <?= htmlspecialchars($payment_account); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($payment_bank)): ?>
                                    <div><strong>ธนาคาร:</strong> <?= htmlspecialchars($payment_bank); ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- 4. Slip Upload Card -->
                <div class="mb-chk-card mb-3">
                    <div class="mb-section-title">
                        <span>🧾 แนบสลิปการโอนเงิน</span>
                        <span class="req-star">* (จำเป็นต้องแนบ)</span>
                    </div>

                    <div class="mb-upload-dropzone" onclick="document.getElementById('slipInput').click()">
                        <div>
                            <span class="mb-upload-icon-circle">
                                <i class="bi bi-image"></i>
                            </span>
                        </div>

                        <!-- Styled File Selection Area -->
                        <div class="mb-file-btn-wrapper">
                            <div class="mb-fake-choose-btn">เลือกไฟล์</div>
                            <div class="mb-fake-file-text" id="mbFileNameDisplay">ไม่ได้เลือกไฟล์ใด</div>
                        </div>

                        <input type="file" name="slip_image" id="slipInput" class="d-none" accept="image/*" onchange="previewSlip(event)" required>
                        <div class="mb-upload-hint">อัปโหลดภาพสลิปหลักฐานการโอนเงิน</div>

                        <img id="slipPreview" class="img-fluid rounded-3 mt-3 shadow-sm d-none" style="max-height: 180px; object-fit: contain;">

                        <!-- EasySlip Status Banner -->
                        <div id="easyslipBanner" class="d-none mt-3 p-2 rounded-3 border text-start d-flex align-items-start gap-2" style="font-size:0.82rem;">
                            <span id="easyslipIcon" style="font-size:1.15rem;"></span>
                            <div>
                                <div id="easyslipTitle" class="fw-bold"></div>
                                <div id="easyslipDesc" class="text-muted small"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 5. Customer Info & Summary Card -->
                <div class="mb-chk-card mb-3">
                    <div class="mb-section-title mb-3">
                        <i class="bi bi-person-fill fs-5" style="color:#7c3aed;"></i>
                        <span>ข้อมูลผู้รับอาหาร & สรุปรายการ</span>
                    </div>

                    <!-- Customer Name -->
                    <div class="mb-3">
                        <label for="customer_name" class="mb-input-label">
                            <i class="bi bi-person"></i> ชื่อผู้สั่งซื้อ / ชื่อรับอาหาร
                        </label>
                        <div class="mb-input-group">
                            <i class="bi bi-person"></i>
                            <input type="text" 
                                   name="customer_name" 
                                   id="customer_name" 
                                   value="<?= htmlspecialchars($user['fullname'] ?? $user['phone'] ?? ''); ?>" 
                                   placeholder="ระบุชื่อสำหรับรับอาหาร" 
                                   required>
                        </div>
                    </div>

                    <!-- Delivery Option Selector (Mobile) -->
                    <?php if (DELIVERY_ENABLED): ?>
                    <div class="mb-3">
                        <label class="mb-input-label d-flex align-items-center gap-1.5 mb-2">
                            <i class="bi bi-geo-alt-fill text-purple"></i> รูปแบบการรับอาหาร <span class="text-danger">*</span>
                        </label>
                        <div class="d-flex gap-2 p-1 rounded-3" style="background:#f1f5f9; border:1px solid #e2e8f0;">
                            <label class="delivery-type-btn flex-fill text-center active" id="btn_type_pickup_mb" onclick="selectDeliveryType('pickup', 'mb', event)">
                                <input type="radio" name="delivery_type" value="pickup" class="d-none" checked>
                                <i class="bi bi-shop me-1"></i> รับเองที่ร้าน
                            </label>
                            <label class="delivery-type-btn flex-fill text-center" id="btn_type_delivery_mb" onclick="selectDeliveryType('delivery', 'mb', event)">
                                <input type="radio" name="delivery_type" value="delivery" class="d-none">
                                <i class="bi bi-bicycle me-1"></i> ให้ไปส่ง
                            </label>
                        </div>
                    </div>

                    <!-- Delivery Details Section (Mobile) -->
                    <div id="delivery_section_mb" class="mb-3 d-none">
                        <div class="p-2.5 rounded-4" style="background:#FAF5FF; border:1.5px solid #E9D5FF;">
                            
                            <!-- Village Selection (Mobile) -->
                            <div class="mb-2.5">
                                <label class="mb-input-label mb-1 d-flex align-items-center justify-content-between">
                                    <span><i class="bi bi-houses-fill text-purple"></i> เลือกหมู่บ้านปลายทาง <span class="text-danger">*</span></span>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-0.5" style="font-size:0.7rem;"><i class="bi bi-gift-fill me-1"></i>ส่งฟรี</span>
                                </label>
                                <div class="d-flex gap-2">
                                    <label class="btn btn-sm flex-fill rounded-3 text-center py-1.5 fw-bold active village-btn-mb" id="btn_vil_hy_mb" style="font-size:0.8rem; border:1.5px solid #7c3aed; background:linear-gradient(135deg, #7c3aed, #6d28d9); color:#fff; cursor:pointer;" onclick="selectVillage('บ้านห้วยยาง', 'mb')">
                                        <input type="radio" name="delivery_village" value="บ้านห้วยยาง" class="d-none" checked>
                                        🏡 บ้านห้วยยาง
                                    </label>
                                    <label class="btn btn-sm flex-fill rounded-3 text-center py-1.5 fw-bold village-btn-mb" id="btn_vil_lt_mb" style="font-size:0.8rem; border:1.5px solid #e2e8f0; background:#fff; color:#475569; cursor:pointer;" onclick="selectVillage('บ้านแหลมทอง', 'mb')">
                                        <input type="radio" name="delivery_village" value="บ้านแหลมทอง" class="d-none">
                                        🏡 บ้านแหลมทอง
                                    </label>
                                </div>
                                <small class="text-muted d-block mt-1" style="font-size:0.7rem;">* บริการจัดส่งฟรีเฉพาะบ้านห้วยยาง และ บ้านแหลมทอง เท่านั้น</small>
                            </div>

                            <div class="d-flex align-items-center justify-content-between mb-2">
                                <label class="fw-bold text-dark small mb-0">
                                    <i class="bi bi-pin-map-fill text-purple me-1"></i> ปักหมุดที่อยู่จัดส่ง <span class="text-danger">*</span>
                                </label>
                                <button type="button" class="btn btn-sm rounded-pill px-2.5 py-0.5 fw-bold" style="font-size:0.72rem; color:#7c3aed; border:1px solid #d8b4fe; background:#fff;" onclick="getCurrentLocation('mb')">
                                    <i class="bi bi-crosshair me-1"></i> ใช้ตำแหน่งฉัน
                                </button>
                            </div>

                            <!-- Mobile Leaflet Map Box -->
                            <div class="delivery-map-wrapper crosshair-active border shadow-sm mb-2" id="delivery_map_wrap_mb">
                                <div id="delivery_map_mb" class="delivery-map-canvas" style="height:340px; width:100%; z-index:1;"></div>
                                <div class="map-crosshair-overlay" aria-hidden="true">
                                    <div class="map-crosshair-ring"></div>
                                </div>
                                <div class="map-floating-tools">
                                    <button type="button" class="map-tool-btn" onclick="recenterDeliveryMap('mb')" title="กลับไปที่ร้าน/หมู่บ้าน">
                                        <i class="bi bi-compass-fill text-purple"></i> ร้าน/หมู่บ้าน
                                    </button>
                                    <button type="button" class="map-tool-btn btn-confirm-pin" onclick="confirmCenterPin('mb')">
                                        <i class="bi bi-geo-alt-fill"></i> ยืนยันตำแหน่งนี้
                                    </button>
                                    <button type="button" class="map-tool-btn" id="btn_map_fs_mb" onclick="toggleMapFullscreen('mb')" title="ขยายแผนที่เต็มจอ">
                                        <i class="bi bi-arrows-fullscreen"></i> เต็มจอ
                                    </button>
                                </div>
                            </div>

                            <!-- Privacy Notice -->
                            <div class="text-muted d-flex align-items-center gap-1 mb-2" style="font-size:0.72rem;">
                                <i class="bi bi-shield-check text-success"></i> ตำแหน่งนี้ร้านจะเห็นเพื่อจัดส่งเท่านั้น
                            </div>

                            <!-- Hidden Lat/Lng Inputs -->
                            <input type="hidden" name="delivery_lat" id="delivery_lat_mb" value="<?= htmlspecialchars($last_delivery_lat); ?>">
                            <input type="hidden" name="delivery_lng" id="delivery_lng_mb" value="<?= htmlspecialchars($last_delivery_lng); ?>">

                            <!-- Fee & Distance Banner -->
                            <div id="delivery_calc_box_mb" class="p-2 rounded-3 mb-2 d-none" style="background:#fff; border:1px solid #ddd6fe; font-size:0.8rem;">
                                <div class="d-flex align-items-center justify-content-between flex-wrap">
                                    <span id="delivery_dist_text_mb" class="fw-semibold text-secondary"></span>
                                    <span id="delivery_fee_text_mb" class="fw-bold" style="color:#10b981;"></span>
                                </div>
                                <div id="delivery_radius_error_mb" class="text-danger small mt-1 fw-bold d-none"></div>
                            </div>

                            <!-- Address Note -->
                            <div class="mb-2">
                                <label for="delivery_note_mb" class="mb-input-label mb-1">
                                    🏠 รายละเอียดที่อยู่จัดส่ง <span class="text-danger">*</span>
                                </label>
                                <textarea name="delivery_note" 
                                          id="delivery_note_mb" 
                                          rows="2" 
                                          maxlength="300" 
                                          class="form-control border-0 py-2 px-2.5 rounded-3" 
                                          style="background:#fff; font-size:0.82rem;" 
                                          placeholder="ระบุบ้านเลขที่ ซอย/คุ้ม จุดสังเกตในหมู่บ้าน (ไม่เกิน 300 ตัวอักษร)"><?= htmlspecialchars($last_delivery_note); ?></textarea>
                            </div>

                            <!-- Contact Phone -->
                            <div>
                                <label for="delivery_phone_mb" class="mb-input-label mb-1">
                                    📞 เบอร์โทรติดต่อสำหรับส่ง <span class="text-danger">*</span>
                                </label>
                                <input type="tel" 
                                       name="delivery_phone" 
                                       id="delivery_phone_mb" 
                                       maxlength="10" 
                                       class="form-control border-0 py-2 px-2.5 rounded-3" 
                                       style="background:#fff; font-size:0.82rem;" 
                                       value="<?= htmlspecialchars($last_delivery_phone); ?>" 
                                       placeholder="เบอร์มือถือ 10 หลัก">
                            </div>
                        </div>
                    </div>
                    <?php else: ?>
                        <input type="hidden" name="delivery_type" value="pickup">
                    <?php endif; ?>

                    <!-- Pickup Time -->
                    <div class="mb-3" id="pickup_time_group_mb">
                        <label for="pickup_time" class="mb-input-label" id="pickup_time_label_mb">
                            <i class="bi bi-alarm"></i> ระบุเวลารับอาหารที่สะดวก
                        </label>
                        <div class="mb-input-group">
                            <input type="time" 
                                   name="pickup_time" 
                                   id="pickup_time" 
                                   value="<?= htmlspecialchars($default_pickup_time); ?>"
                                   min="<?= htmlspecialchars($server_min_time); ?>"
                                   required>
                            <i class="bi bi-clock text-muted"></i>
                        </div>
                        <div id="pickup_time_error" class="text-danger small mt-1.5 fw-bold d-none">
                            <i class="bi bi-exclamation-circle-fill me-1"></i> กรุณาเลือกเวลาที่ยังไม่ถึง
                        </div>
                    </div>

                    <!-- Summary Box -->
                    <div class="mb-order-summary-box">
                        <div class="mb-summary-head">รายการอาหารที่เลือก:</div>
                        <?php foreach ($order_items as $item): ?>
                            <div class="mb-summary-row flex-column align-items-start" style="<?= !$item['is_available'] ? 'background:#fff1f2; padding:4px 8px; border-radius:6px; border:1px solid #fecdd3;' : ''; ?>">
                                <div class="d-flex justify-content-between align-items-center w-100">
                                    <span>
                                        <?= htmlspecialchars($item['name']); ?> 
                                        <strong>x<?= $item['qty']; ?></strong>
                                        <?php if (!$item['is_available']): ?>
                                            <span class="badge bg-danger ms-1" style="font-size:0.65rem;">ปิดขาย / หมด</span>
                                        <?php endif; ?>
                                    </span>
                                    <span class="fw-semibold <?= !$item['is_available'] ? 'text-decoration-line-through text-muted' : ''; ?>">
                                        <?= number_format($item['subtotal'], 2); ?> ฿
                                    </span>
                                </div>
                                <?php if (!empty($item['addons'])): ?>
                                    <div class="text-muted" style="font-size:0.72rem; margin-top:2px;">
                                        + <?= htmlspecialchars(implode(', ', array_map(function($a) { return $a['name'] . ' (+' . number_format($a['price'], 0) . '฿)'; }, $item['addons']))); ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($item['item_note'])): ?>
                                    <div style="font-size:0.72rem; margin-top:2px; color:#7c3aed; font-weight:600;">
                                        <i class="bi bi-chat-left-text me-1"></i>หมายเหตุ: <?= htmlspecialchars($item['item_note']); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <div class="mb-summary-row justify-content-between align-items-center py-1 text-muted small" id="summary_delivery_row_mb" style="display:none !important;">
                            <span><i class="bi bi-bicycle me-1 text-purple"></i>ค่าจัดส่ง (ในหมู่บ้าน):</span>
                            <span class="fw-bold text-success" id="summary_delivery_fee_mb">ฟรี (0.00 ฿)</span>
                        </div>
                        <div class="mb-summary-total-row">
                            <span>ราคารวมทั้งสิ้น (เฉพาะที่เปิดขาย):</span>
                            <span class="total-price" id="total_amount_display_mb"><?= number_format($total_amount, 2); ?> ฿</span>
                        </div>
                    </div>

                    <!-- 6. Confirm Order Submit Button -->
                    <div class="alert alert-danger rounded-3 p-2 small fw-semibold mb-2 tf-rt-store-closed-banner" style="display:<?= !$is_store_open ? 'flex' : 'none' ?>; align-items:center; gap:6px; font-size:0.78rem;">
                        <span>🔴</span><span class="tf-rt-store-closed-msg"><?= htmlspecialchars($store_close_msg); ?></span>
                    </div>
                    <div class="alert alert-success rounded-3 p-2 small fw-semibold mb-2 tf-rt-store-open-banner" style="display:none; align-items:center; gap:6px; font-size:0.78rem;">
                        <span>🟢 ร้านเปิดให้บริการแล้ว</span>
                    </div>
                    <?php if ($has_unavailable): ?>
                        <button type="button" class="mb-confirm-btn" disabled style="background:#94a3b8 !important; box-shadow:none !important; cursor:not-allowed !important; opacity:0.8;">
                            <i class="bi bi-slash-circle fs-5"></i> มีสินค้าปิดขายในตะกร้า
                        </button>
                        <div class="text-center mt-2">
                            <a href="cart.php" class="text-danger small fw-bold text-decoration-none" style="font-size:0.78rem;">
                                <i class="bi bi-arrow-left me-1"></i> ไปที่ตะกร้าเพื่อลบสินค้าที่ปิดขาย
                            </a>
                        </div>
                    <?php elseif ($available_items_count == 0): ?>
                        <button type="button" class="mb-confirm-btn" disabled style="background:#94a3b8 !important; box-shadow:none !important; cursor:not-allowed !important; opacity:0.8;">
                            <i class="bi bi-cart-x fs-5"></i> ไม่มีรายการอาหารที่สั่งซื้อได้
                        </button>
                    <?php elseif (!$has_payment_channel): ?>
                        <button type="button" class="mb-confirm-btn" disabled style="background:#94a3b8 !important; box-shadow:none !important; cursor:not-allowed !important; opacity:0.8;">
                            <i class="bi bi-exclamation-triangle fs-5"></i> ร้านยังไม่ตั้งค่าช่องทางชำระเงิน
                        </button>
                    <?php else: ?>
                        <button type="submit" id="submitBtn" class="mb-confirm-btn">
                            <i class="bi bi-shield-check fs-5"></i> ยืนยันสลิป &amp; สั่งซื้อ
                        </button>
                    <?php endif; ?>

                    <!-- Loading Indicator -->
                    <div id="verifyLoader" class="d-none text-center py-3">
                        <div class="spinner-border text-danger" role="status"></div>
                        <p class="text-muted small mt-2">🔍 กำลังตรวจสอบสลิปและบันทึกข้อมูล...</p>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // ระบบจัดการเวลารับอาหาร (Server Time - Asia/Bangkok)
        let serverTimestamp = <?= (int)$server_timestamp ?>;
        const pageLoadClientTime = Date.now();
        let currentMinTime = '<?= $server_min_time ?>';

        // คำนวณเวลาปัจจุบันของเซิร์ฟเวอร์โดยนับต่อจาก timestamp (ไม่พึ่งพานาฬิกาเครื่องลูกค้า)
        function getCurrentServerDate() {
            const elapsedMs = Date.now() - pageLoadClientTime;
            return new Date((serverTimestamp * 1000) + elapsedMs);
        }

        function formatHHMM(date) {
            const h = String(date.getHours()).padStart(2, '0');
            const m = String(date.getMinutes()).padStart(2, '0');
            return `${h}:${m}`;
        }

        function calculateServerMinTime() {
            const serverDate = getCurrentServerDate();
            serverDate.setMinutes(serverDate.getMinutes() + 5);
            return formatHHMM(serverDate);
        }

        function validatePickupTime() {
            const isDesktop = window.innerWidth >= 1024;
            const dtInput = document.getElementById('pickup_time_dt');
            const mbInput = document.getElementById('pickup_time');
            const dtErr   = document.getElementById('pickup_time_error_dt');
            const mbErr   = document.getElementById('pickup_time_error');
            const dtBtn   = document.getElementById('submitBtn_dt');
            const mbBtn   = document.getElementById('submitBtn');

            const activeInput = isDesktop ? dtInput : mbInput;
            let isPast = false;

            if (activeInput && activeInput.value) {
                // ถ้าค่าที่เลือกน้อยกว่า currentMinTime
                if (activeInput.value < currentMinTime) {
                    isPast = true;
                }
            }

            // แสดง/ซ่อนข้อความเตือนสีแดง และเปิด/ปิดปุ่มยืนยันสั่งซื้อ
            if (isPast) {
                if (dtErr) dtErr.classList.remove('d-none');
                if (mbErr) mbErr.classList.remove('d-none');
                if (dtBtn) {
                    dtBtn.disabled = true;
                    dtBtn.style.opacity = '0.5';
                    dtBtn.style.cursor = 'not-allowed';
                }
                if (mbBtn) {
                    mbBtn.disabled = true;
                    mbBtn.style.opacity = '0.5';
                    mbBtn.style.cursor = 'not-allowed';
                }
            } else {
                if (dtErr) dtErr.classList.add('d-none');
                if (mbErr) mbErr.classList.add('d-none');
                if (dtBtn) {
                    dtBtn.disabled = false;
                    dtBtn.style.opacity = '1';
                    dtBtn.style.cursor = 'pointer';
                }
                if (mbBtn) {
                    mbBtn.disabled = false;
                    mbBtn.style.opacity = '1';
                    mbBtn.style.cursor = 'pointer';
                }
            }
            return !isPast;
        }

        function updateMinPickupTime() {
            currentMinTime = calculateServerMinTime();
            const dtInput = document.getElementById('pickup_time_dt');
            const mbInput = document.getElementById('pickup_time');

            if (dtInput) {
                dtInput.min = currentMinTime;
                if (!dtInput.value || dtInput.value < currentMinTime) {
                    dtInput.value = currentMinTime;
                }
            }
            if (mbInput) {
                mbInput.min = currentMinTime;
                if (!mbInput.value || mbInput.value < currentMinTime) {
                    mbInput.value = currentMinTime;
                }
            }
            validatePickupTime();
        }

        // อัปเดต min อัตโนมัติทุกๆ 1 นาที (นับต่อจากเวลาเซิร์ฟเวอร์)
        setInterval(updateMinPickupTime, 60000);

        // ดักจับเหตุการณ์พิมพ์หรือเลือกเวลา
        ['pickup_time_dt', 'pickup_time'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('input', validatePickupTime);
                el.addEventListener('change', validatePickupTime);
            }
        });

        // Form Validation Adjuster based on Screen Width
        function adjustFormValidation() {
            const isDesktop = window.innerWidth >= 1024;
            
            const dtFileInput = document.getElementById('slipInput_dt');
            const mbFileInput = document.getElementById('slipInput');
            const dtNameInput = document.getElementById('customer_name_dt');
            const mbNameInput = document.getElementById('customer_name');
            const dtTimeInput = document.getElementById('pickup_time_dt');
            const mbTimeInput = document.getElementById('pickup_time');

            if (dtFileInput && mbFileInput) {
                dtFileInput.disabled = !isDesktop;
                dtFileInput.required = isDesktop;
                mbFileInput.disabled = isDesktop;
                mbFileInput.required = !isDesktop;
            }
            if (dtNameInput && mbNameInput) {
                dtNameInput.disabled = !isDesktop;
                dtNameInput.required = isDesktop;
                mbNameInput.disabled = isDesktop;
                mbNameInput.required = !isDesktop;
            }
            if (dtTimeInput && mbTimeInput) {
                dtTimeInput.disabled = !isDesktop;
                dtTimeInput.required = isDesktop;
                mbTimeInput.disabled = isDesktop;
                mbTimeInput.required = !isDesktop;
            }

            const dtDelNote  = document.getElementById('delivery_note_dt');
            const mbDelNote  = document.getElementById('delivery_note_mb');
            const dtDelPhone = document.getElementById('delivery_phone_dt');
            const mbDelPhone = document.getElementById('delivery_phone_mb');
            const isDel = (currentDeliveryType === 'delivery');

            if (dtDelNote && mbDelNote) {
                dtDelNote.disabled = !isDesktop;
                dtDelNote.required = isDesktop && isDel;
                mbDelNote.disabled = isDesktop;
                mbDelNote.required = !isDesktop && isDel;
            }
            if (dtDelPhone && mbDelPhone) {
                dtDelPhone.disabled = !isDesktop;
                dtDelPhone.required = isDesktop && isDel;
                mbDelPhone.disabled = isDesktop;
                mbDelPhone.required = !isDesktop && isDel;
            }

            const dtVilRadios = document.querySelectorAll('#delivery_section_dt input[name="delivery_village"]');
            const mbVilRadios = document.querySelectorAll('#delivery_section_mb input[name="delivery_village"]');
            dtVilRadios.forEach(r => { r.disabled = !isDesktop; });
            mbVilRadios.forEach(r => { r.disabled = isDesktop; });

            const dtTypeRadios = document.querySelectorAll('#checkoutForm_dt input[name="delivery_type"]');
            const mbTypeRadios = document.querySelectorAll('#checkoutForm input[name="delivery_type"]');
            dtTypeRadios.forEach(r => { r.disabled = !isDesktop; });
            mbTypeRadios.forEach(r => { r.disabled = isDesktop; });
        }
        window.addEventListener('resize', () => {
            adjustFormValidation();
            if (mapDt && typeof mapDt.invalidateSize === 'function') mapDt.invalidateSize();
            if (mapMb && typeof mapMb.invalidateSize === 'function') mapMb.invalidateSize();
        });
        document.addEventListener('DOMContentLoaded', adjustFormValidation);

        // Mobile Slip Preview
        function previewSlip(event) {
            const preview = document.getElementById('slipPreview');
            const nameDisplay = document.getElementById('mbFileNameDisplay');
            const file = event.target.files[0];
            if (file) {
                preview.src = URL.createObjectURL(file);
                preview.classList.remove('d-none');
                if (nameDisplay) {
                    nameDisplay.textContent = file.name;
                    nameDisplay.classList.add('text-dark', 'fw-semibold');
                }
                showEasySlipBanner('info', '📸 แนบรูปสลิปเรียบร้อยแล้ว', 'กดปุ่ม "ยืนยันสลิป & สั่งซื้อ" เพื่อส่งคำสั่งซื้อของคุณ');
            }
        }

        // Desktop Slip Preview
        function previewSlipDt(event) {
            const preview = document.getElementById('slipPreview_dt');
            const nameDisplay = document.getElementById('fileNameDisplay_dt');
            const file = event.target.files[0];
            if (file) {
                if (preview) {
                    preview.src = URL.createObjectURL(file);
                    preview.classList.remove('d-none');
                }
                if (nameDisplay) {
                    nameDisplay.textContent = file.name;
                    nameDisplay.classList.add('text-purple', 'fw-bold');
                }
                showEasySlipBannerDt('info', '📸 แนบรูปสลิปเรียบร้อยแล้ว', 'กดปุ่ม "ยืนยันสลิป & สั่งซื้อ" เพื่อส่งคำสั่งซื้อของคุณ');
            }
        }

        function showEasySlipBanner(type, title, desc) {
            const banner = document.getElementById('easyslipBanner');
            const icon   = document.getElementById('easyslipIcon');
            const tEl    = document.getElementById('easyslipTitle');
            const dEl    = document.getElementById('easyslipDesc');

            if (!banner) return;
            banner.className = 'mt-3 p-3 rounded-3 border d-flex align-items-start gap-2';

            if (type === 'success') {
                banner.classList.add('bg-success-subtle', 'border-success');
                icon.textContent = '✅';
            } else if (type === 'error') {
                banner.classList.add('bg-danger-subtle', 'border-danger');
                icon.textContent = '❌';
            } else {
                banner.classList.add('bg-info-subtle', 'border-info');
                icon.textContent = 'ℹ️';
            }

            tEl.textContent = title;
            dEl.textContent = desc;
        }

        function showEasySlipBannerDt(type, title, desc) {
            const banner = document.getElementById('easyslipBanner_dt');
            if (!banner) return;
            banner.className = 'mt-3 p-3 rounded-3 border d-flex align-items-start gap-2';
            let icon = 'ℹ️';
            if (type === 'success') {
                banner.classList.add('bg-success-subtle', 'border-success');
                icon = '✅';
            } else if (type === 'error') {
                banner.classList.add('bg-danger-subtle', 'border-danger');
                icon = '❌';
            } else {
                banner.classList.add('bg-info-subtle', 'border-info');
                icon = 'ℹ️';
            }
            banner.innerHTML = `<span style="font-size:1.3rem;">${icon}</span><div><div class="fw-bold">${title}</div><div class="text-muted small">${desc}</div></div>`;
            banner.classList.remove('d-none');
        }

        // ====================================================================
        // ระบบแผนที่และคำนวณค่าจัดส่ง (Delivery & Leaflet Map System)
        // ====================================================================
        const SHOP_LAT = <?= json_encode((float)SHOP_LAT); ?>;
        const SHOP_LNG = <?= json_encode((float)SHOP_LNG); ?>;
        const VILLAGE_COORDS = <?= json_encode(defined('VILLAGE_COORDS') ? VILLAGE_COORDS : []); ?>;
        const DELIVERY_MAX_KM = <?= json_encode((float)DELIVERY_MAX_KM); ?>;
        const DELIVERY_BASE_FEE = <?= json_encode((float)DELIVERY_BASE_FEE); ?>;
        const DELIVERY_FEE_PER_KM = <?= json_encode((float)DELIVERY_FEE_PER_KM); ?>;
        const FOOD_TOTAL_AMOUNT = <?= json_encode((float)$total_amount); ?>;
        const PROMPTPAY_CLEAN = <?= json_encode(preg_replace('/[^0-9]/', '', $payment_promptpay ?? '')); ?>;

        let currentDeliveryType = 'pickup';
        let currentDeliveryFee = 0.00;
        let currentDeliveryDistKm = 0.00;
        let isDeliveryRadiusValid = true;

        let mapDt = null;
        let markerDt = null;
        let mapMb = null;
        let markerMb = null;
        let mapInitializingDt = false;
        let mapInitializingMb = false;

        let currentVillage = <?= json_encode($last_delivery_village); ?>;
        const SAVED_DELIVERY_KEY = 'twofood_saved_delivery_' + <?= (int)$_SESSION['user_id']; ?>;

        function saveDeliveryPrefs() {
            try {
                const isDesktop = window.innerWidth >= 1024;
                const noteEl  = document.getElementById(isDesktop ? 'delivery_note_dt' : 'delivery_note_mb');
                const phoneEl = document.getElementById(isDesktop ? 'delivery_phone_dt' : 'delivery_phone_mb');
                const latEl   = document.getElementById(isDesktop ? 'delivery_lat_dt' : 'delivery_lat_mb');
                const lngEl   = document.getElementById(isDesktop ? 'delivery_lng_dt' : 'delivery_lng_mb');

                const payload = {
                    village: currentVillage,
                    note: noteEl ? noteEl.value : '',
                    phone: phoneEl ? phoneEl.value : '',
                    lat: latEl ? latEl.value : '',
                    lng: lngEl ? lngEl.value : ''
                };
                localStorage.setItem(SAVED_DELIVERY_KEY, JSON.stringify(payload));
            } catch (e) {}
        }

        function restoreDeliveryPrefs() {
            try {
                const raw = localStorage.getItem(SAVED_DELIVERY_KEY);
                const saved = raw ? JSON.parse(raw) : null;

                const dtNote  = document.getElementById('delivery_note_dt');
                const mbNote  = document.getElementById('delivery_note_mb');
                const dtPhone = document.getElementById('delivery_phone_dt');
                const mbPhone = document.getElementById('delivery_phone_mb');
                const dtLat   = document.getElementById('delivery_lat_dt');
                const mbLat   = document.getElementById('delivery_lat_mb');
                const dtLng   = document.getElementById('delivery_lng_dt');
                const mbLng   = document.getElementById('delivery_lng_mb');

                if (saved) {
                    if (saved.village) {
                        selectVillage(saved.village, 'init');
                    } else {
                        selectVillage(currentVillage, 'init');
                    }
                    if (saved.note && dtNote && !dtNote.value.trim()) {
                        dtNote.value = saved.note;
                        if (mbNote) mbNote.value = saved.note;
                    }
                    if (saved.phone && dtPhone && !dtPhone.value.trim()) {
                        dtPhone.value = saved.phone;
                        if (mbPhone) mbPhone.value = saved.phone;
                    }
                    if (saved.lat && saved.lng && dtLat && !dtLat.value) {
                        dtLat.value = saved.lat;
                        dtLng.value = saved.lng;
                        if (mbLat) mbLat.value = saved.lat;
                        if (mbLng) mbLng.value = saved.lng;
                    }
                } else {
                    selectVillage(currentVillage, 'init');
                }

                // ซิงค์ข้อความระหว่าง Desktop และ Mobile พร้อมบันทึกอัตโนมัติเมื่อพิมพ์
                if (dtNote && mbNote) {
                    dtNote.addEventListener('input', () => { mbNote.value = dtNote.value; saveDeliveryPrefs(); });
                    mbNote.addEventListener('input', () => { dtNote.value = mbNote.value; saveDeliveryPrefs(); });
                }
                if (dtPhone && mbPhone) {
                    dtPhone.addEventListener('input', () => { mbPhone.value = dtPhone.value; saveDeliveryPrefs(); });
                    mbPhone.addEventListener('input', () => { dtPhone.value = mbPhone.value; saveDeliveryPrefs(); });
                }
            } catch (e) {}
        }

        document.addEventListener('DOMContentLoaded', restoreDeliveryPrefs);

        function getVillageCenter(vilName) {
            const v = VILLAGE_COORDS && VILLAGE_COORDS[vilName];
            if (v && typeof v.lat === 'number' && typeof v.lng === 'number') {
                return [v.lat, v.lng];
            }
            return [SHOP_LAT, SHOP_LNG];
        }

        function selectVillage(vilName, src) {
            currentVillage = vilName;
            ['dt', 'mb'].forEach(s => {
                const btnHy = document.getElementById('btn_vil_hy_' + s);
                const btnLt = document.getElementById('btn_vil_lt_' + s);
                if (vilName === 'บ้านห้วยยาง') {
                    if (btnHy) {
                        btnHy.classList.add('active');
                        btnHy.style.border = '1.5px solid #7c3aed';
                        btnHy.style.background = 'linear-gradient(135deg, #7c3aed, #6d28d9)';
                        btnHy.style.color = '#fff';
                    }
                    if (btnLt) {
                        btnLt.classList.remove('active');
                        btnLt.style.border = '1.5px solid #e2e8f0';
                        btnLt.style.background = '#fff';
                        btnLt.style.color = '#475569';
                    }
                } else {
                    if (btnLt) {
                        btnLt.classList.add('active');
                        btnLt.style.border = '1.5px solid #7c3aed';
                        btnLt.style.background = 'linear-gradient(135deg, #7c3aed, #6d28d9)';
                        btnLt.style.color = '#fff';
                    }
                    if (btnHy) {
                        btnHy.classList.remove('active');
                        btnHy.style.border = '1.5px solid #e2e8f0';
                        btnHy.style.background = '#fff';
                        btnHy.style.color = '#475569';
                    }
                }
            });

            document.querySelectorAll('input[name="delivery_village"]').forEach(r => {
                r.checked = (r.value === vilName);
            });

            if (src !== 'init') {
                saveDeliveryPrefs();
            }

            // เลื่อนแผนที่ไปยังพิกัดของหมู่บ้านที่เลือก
            if (currentDeliveryType === 'delivery') {
                const center = getVillageCenter(vilName);
                if (mapDt && typeof mapDt.flyTo === 'function') {
                    mapDt.flyTo(center, 16, { duration: 0.7 });
                }
                if (mapMb && typeof mapMb.flyTo === 'function') {
                    mapMb.flyTo(center, 16, { duration: 0.7 });
                }
            }
        }

        function calcHaversineKm(lat1, lon1, lat2, lon2) {
            const R = 6371.0;
            const dLat = (lat2 - lat1) * Math.PI / 180;
            const dLon = (lon2 - lon1) * Math.PI / 180;
            const a = Math.sin(dLat/2) * Math.sin(dLat/2) +
                      Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
                      Math.sin(dLon/2) * Math.sin(dLon/2);
            const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
            return parseFloat((R * c).toFixed(2));
        }

        function calcDeliveryFee(km) {
            return 0.00; // จัดส่งฟรีเฉพาะบ้านห้วยยาง และ บ้านแหลมทอง
        }

        function selectDeliveryType(type, src, ev) {
            // ป้องกัน Double Event จากการคลิก label ที่ครอบ input radio
            if (ev && ev.target && ev.target.tagName === 'INPUT') {
                return;
            }

            currentDeliveryType = type;

            // อัปเดต radio และปุ่มสำหรับทั้ง Desktop และ Mobile
            ['dt', 'mb'].forEach(s => {
                const btnPickup = document.getElementById('btn_type_pickup_' + s);
                const btnDel    = document.getElementById('btn_type_delivery_' + s);
                const secDel    = document.getElementById('delivery_section_' + s);
                const pLabel    = document.getElementById('pickup_time_label_' + s);

                if (type === 'delivery') {
                    if (btnPickup) btnPickup.classList.remove('active');
                    if (btnDel) btnDel.classList.add('active');
                    if (secDel) secDel.classList.remove('d-none');
                    if (pLabel) pLabel.innerHTML = '<i class="bi bi-alarm"></i> เวลาที่ต้องการให้จัดส่ง (โดยประมาณ)';
                } else {
                    if (btnPickup) btnPickup.classList.add('active');
                    if (btnDel) btnDel.classList.remove('active');
                    if (secDel) secDel.classList.add('d-none');
                    if (pLabel) pLabel.innerHTML = '<i class="bi bi-alarm"></i> ระบุเวลารับอาหารที่สะดวก';
                }
            });

            // อัปเดตค่าใน input radio
            document.querySelectorAll('input[name="delivery_type"]').forEach(r => {
                r.checked = (r.value === type);
            });

            if (type === 'delivery') {
                // รอให้แผนที่และหมุดสร้างเสร็จสมบูรณ์ ก่อนเรียก onLocationPinned
                initDeliveryMap(src, function() {
                    const latVal = document.getElementById('delivery_lat_' + src)?.value;
                    const lngVal = document.getElementById('delivery_lng_' + src)?.value;
                    if (latVal && lngVal && !isNaN(parseFloat(latVal))) {
                        onLocationPinned(parseFloat(latVal), parseFloat(lngVal));
                    } else {
                        onLocationPinned(SHOP_LAT, SHOP_LNG);
                    }
                });
            } else {
                currentDeliveryFee = 0.00;
                isDeliveryRadiusValid = true;
                updateTotalsAndQR();
            }

            adjustFormValidation();
            validatePickupTime();
        }

        function initDeliveryMap(mode, callback) {
            const isDesktop = (mode === 'dt');
            const containerId = isDesktop ? 'delivery_map_dt' : 'delivery_map_mb';
            const container = document.getElementById(containerId);
            if (!container) return;

            if (typeof L === 'undefined') {
                setTimeout(() => initDeliveryMap(mode, callback), 200);
                return;
            }

            let existingMap = isDesktop ? mapDt : mapMb;
            // ถ้าเคยสร้างแผนที่แล้ว ให้ invalidateSize และเรียก callback (ไม่สร้างซ้ำ)
            if (existingMap && container._leaflet_id) {
                setTimeout(() => {
                    existingMap.invalidateSize();
                    if (typeof callback === 'function') callback();
                }, 60);
                return;
            }

            // ป้องกันการสร้างซ้ำซ้อนระหว่างที่ setTimeout ยังทำงานไม่เสร็จ
            if (isDesktop ? mapInitializingDt : mapInitializingMb) {
                return;
            }
            if (isDesktop) mapInitializingDt = true; else mapInitializingMb = true;

            // ถ้า container เคยมี _leaflet_id ตกค้าง แต่ตัวแปร map เป็น null ให้เคลียร์ก่อน
            if (container._leaflet_id && !existingMap) {
                try {
                    delete container._leaflet_id;
                } catch(e) {
                    container._leaflet_id = undefined;
                }
            }

            setTimeout(() => {
                try {
                    // ตรวจซ้ำก่อนสร้าง ป้องกัน error "Map container is already initialized"
                    if (container._leaflet_id) {
                        const mapRef = isDesktop ? mapDt : mapMb;
                        if (mapRef) {
                            mapRef.invalidateSize();
                            if (typeof callback === 'function') callback();
                        }
                        return;
                    }

                    const initCenter = getVillageCenter(currentVillage);
                    const map = L.map(containerId, { maxZoom: 19 }).setView(initCenter, 16);

                    const streetLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        maxZoom: 19,
                        attribution: '&copy; OpenStreetMap contributors'
                    });
                    const satelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
                        maxZoom: 19,
                        attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics, and the GIS User Community'
                    });

                    streetLayer.addTo(map);
                    L.control.layers(
                        { '🗺️ แผนที่': streetLayer, '🛰️ ดาวเทียม': satelliteLayer },
                        null,
                        { position: 'topright' }
                    ).addTo(map);

                    // วาดรัศมีบริการรอบร้าน (บ้านห้วยยาง & บ้านแหลมทอง)
                    // สำคัญมาก: กำหนด interactive: false เพื่อให้คลิก/แตะปักหมุดบ้านทะลุลงแผนที่ได้ ไม่โดนวงกลมบัง
                    L.circle([SHOP_LAT, SHOP_LNG], {
                        radius: DELIVERY_MAX_KM * 1000,
                        color: '#10b981',
                        fillColor: '#34d399',
                        fillOpacity: 0.12,
                        weight: 2,
                        dashArray: '5, 5',
                        interactive: false
                    }).addTo(map);

                    // หมุดร้าน TwoFood (ไอคอนร้านค้าสีม่วง ชัดเจน)
                    const shopIcon = L.divIcon({
                        html: '<div style="background:#7c3aed;color:#fff;border-radius:50%;width:30px;height:30px;display:flex;align-items:center;justify-content:center;font-size:16px;box-shadow:0 2px 6px rgba(0,0,0,0.3);border:2px solid #fff;">🏪</div>',
                        className: 'shop-marker-icon',
                        iconSize: [30, 30],
                        iconAnchor: [15, 15]
                    });
                    L.marker([SHOP_LAT, SHOP_LNG], { icon: shopIcon, zIndexOffset: 100 }).addTo(map).bindPopup('🏪 <b>ร้าน TwoFood</b><br><small class="text-muted">จุดเริ่มต้นส่งอาหาร</small>');

                    // หมุดลูกค้าสำหรับระบุบ้าน (หมุดสีแดง ชัดเจน ลากได้ และอยู่ชั้นบนสุด zIndexOffset: 1000)
                    const customerIcon = L.divIcon({
                        html: '<div style="background:#ef4444;color:#fff;border-radius:50%;width:34px;height:34px;display:flex;align-items:center;justify-content:center;font-size:18px;box-shadow:0 3px 8px rgba(239,68,68,0.45);border:2.5px solid #fff;cursor:grab;">📍</div>',
                        className: 'customer-marker-icon',
                        iconSize: [34, 34],
                        iconAnchor: [17, 30]
                    });
                    const marker = L.marker([SHOP_LAT, SHOP_LNG], { 
                        draggable: true,
                        icon: customerIcon,
                        zIndexOffset: 1000 
                    }).addTo(map);

                    marker.bindPopup('📍 <b>ตำแหน่งบ้านของคุณ</b><br><small class="text-muted">คลิกบนแผนที่หรือลากหมุดนี้เพื่อระบุตำแหน่งบ้าน</small>');

                    marker.on('dragend', function(e) {
                        const pos = e.target.getLatLng();
                        onLocationPinned(pos.lat, pos.lng);
                    });

                    // คลิกที่ใดก็ได้บนแผนที่เพื่อย้ายหมุดมายังตำแหน่งบ้านทันที
                    map.on('click', function(e) {
                        marker.setLatLng(e.latlng);
                        onLocationPinned(e.latlng.lat, e.latlng.lng);
                    });

                    if (isDesktop) {
                        mapDt = map;
                        markerDt = marker;
                    } else {
                        mapMb = map;
                        markerMb = marker;
                    }

                    // บังคับให้แผนที่คำนวณขนาดใหม่ทันที เพื่อให้กระเบื้องแผนที่ (Tiles) แสดงผลเต็มกล่อง
                    setTimeout(() => {
                        map.invalidateSize();
                        if (typeof callback === 'function') callback();
                    }, 100);
                    setTimeout(() => { map.invalidateSize(); }, 350);

                } catch(err) {
                    console.error('Error init delivery map:', err);
                } finally {
                    if (isDesktop) mapInitializingDt = false; else mapInitializingMb = false;
                }
            }, 60);
        }

        function recenterDeliveryMap(src) {
            const targetMap = (src === 'dt') ? mapDt : mapMb;
            const center = getVillageCenter(currentVillage);
            if (targetMap && typeof targetMap.flyTo === 'function') {
                targetMap.flyTo(center, 16, { duration: 0.6 });
            }
        }

        function toggleMapFullscreen(src) {
            const wrap = document.getElementById('delivery_map_wrap_' + src);
            const btn  = document.getElementById('btn_map_fs_' + src);
            const targetMap = (src === 'dt') ? mapDt : mapMb;
            if (!wrap) return;

            const isNowFs = wrap.classList.toggle('is-fullscreen');
            if (btn) {
                btn.innerHTML = isNowFs
                    ? '<i class="bi bi-fullscreen-exit"></i> ย่อหน้าจอ'
                    : '<i class="bi bi-arrows-fullscreen"></i> เต็มจอ';
            }
            if (targetMap && typeof targetMap.invalidateSize === 'function') {
                setTimeout(() => { targetMap.invalidateSize(); }, 120);
            }
        }

        function confirmCenterPin(src) {
            const targetMap = (src === 'dt') ? mapDt : mapMb;
            if (!targetMap) return;
            const center = targetMap.getCenter();
            onLocationPinned(center.lat, center.lng);

            // แจ้งเตือนสั้นๆ บนปุ่มว่าปักหมุดแล้ว
            const wrap = document.getElementById('delivery_map_wrap_' + src);
            const btn = wrap ? wrap.querySelector('.btn-confirm-pin') : null;
            if (btn) {
                const orig = btn.innerHTML;
                btn.innerHTML = '<i class="bi bi-check-circle-fill"></i> ปักหมุดแล้ว!';
                setTimeout(() => { btn.innerHTML = orig; }, 1200);
            }
        }

        function onLocationPinned(lat, lng) {
            ['dt', 'mb'].forEach(s => {
                const inLat = document.getElementById('delivery_lat_' + s);
                const inLng = document.getElementById('delivery_lng_' + s);
                if (inLat) inLat.value = lat.toFixed(7);
                if (inLng) inLng.value = lng.toFixed(7);
            });
            saveDeliveryPrefs();

            if (markerDt && typeof markerDt.setLatLng === 'function') {
                markerDt.setLatLng([lat, lng]);
            }
            if (markerMb && typeof markerMb.setLatLng === 'function') {
                markerMb.setLatLng([lat, lng]);
            }

            const distKm = calcHaversineKm(SHOP_LAT, SHOP_LNG, lat, lng);
            currentDeliveryDistKm = distKm;

            ['dt', 'mb'].forEach(s => {
                const box    = document.getElementById('delivery_calc_box_' + s);
                const distEl = document.getElementById('delivery_dist_text_' + s);
                const feeEl  = document.getElementById('delivery_fee_text_' + s);
                const errEl  = document.getElementById('delivery_radius_error_' + s);

                if (box) box.classList.remove('d-none');
                if (distEl) distEl.textContent = '📏 ระยะทาง: ' + distKm.toFixed(2) + ' กม.';

                if (distKm > DELIVERY_MAX_KM) {
                    isDeliveryRadiusValid = false;
                    currentDeliveryFee = 0.00;
                    if (feeEl) feeEl.innerHTML = '<span class="text-danger fw-bold">❌ อยู่นอกพื้นที่จัดส่ง</span>';
                    if (errEl) {
                        errEl.classList.remove('d-none');
                        errEl.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i> เกินเขตบริการบ้านห้วยยาง &amp; บ้านแหลมทอง (' + DELIVERY_MAX_KM + ' กม.) บริการจัดส่งฟรีเฉพาะใน 2 หมู่บ้านนี้เท่านั้น';
                    }
                } else {
                    isDeliveryRadiusValid = true;
                    currentDeliveryFee = 0.00;
                    if (feeEl) feeEl.innerHTML = '<span class="badge bg-success text-white px-2.5 py-1" style="font-size:0.82rem;"><i class="bi bi-gift-fill me-1"></i>ส่งฟรีเฉพาะในหมู่บ้าน (0 ฿)</span>';
                    if (errEl) errEl.classList.add('d-none');
                }
            });

            updateTotalsAndQR();
        }

        function updateTotalsAndQR() {
            const isDelivery = (currentDeliveryType === 'delivery');
            const newTotal = isDelivery ? (FOOD_TOTAL_AMOUNT + currentDeliveryFee) : FOOD_TOTAL_AMOUNT;

            // อัปเดตฝั่ง Desktop
            const dtSumRow   = document.getElementById('summary_delivery_row_dt');
            const dtSumFee   = document.getElementById('summary_delivery_fee_dt');
            const dtTotalDisp= document.getElementById('total_amount_display_dt');
            const dtQrAmount = document.getElementById('promptpay_amount_dt');
            const dtBtn      = document.getElementById('submitBtn_dt');

            if (dtSumRow) dtSumRow.style.display = isDelivery ? 'flex' : 'none';
            if (dtSumFee) dtSumFee.innerHTML = '<span class="text-success fw-bold">ฟรี (0.00 ฿)</span>';
            if (dtTotalDisp) dtTotalDisp.textContent = newTotal.toFixed(2) + ' ฿';
            if (dtQrAmount) dtQrAmount.textContent = newTotal.toFixed(2);

            // อัปเดตฝั่ง Mobile
            const mbSumRow   = document.getElementById('summary_delivery_row_mb');
            const mbSumFee   = document.getElementById('summary_delivery_fee_mb');
            const mbTotalDisp= document.getElementById('total_amount_display_mb');
            const mbQrAmount = document.getElementById('promptpay_amount_mb');
            const mbBtn      = document.getElementById('submitBtn');

            if (mbSumRow) mbSumRow.style.display = isDelivery ? 'flex' : 'none';
            if (mbSumFee) mbSumFee.innerHTML = '<span class="text-success fw-bold">ฟรี (0.00 ฿)</span>';
            if (mbTotalDisp) mbTotalDisp.textContent = newTotal.toFixed(2) + ' ฿';
            if (mbQrAmount) mbQrAmount.textContent = newTotal.toFixed(2);

            // อัปเดต URL รูป QR Code สำรอง
            if (PROMPTPAY_CLEAN) {
                const qrUrl = 'https://promptpay.io/' + PROMPTPAY_CLEAN + '/' + newTotal.toFixed(2) + '.png';
                document.querySelectorAll('.dt-qr-img, .mb-qr-img').forEach(img => {
                    img.setAttribute('onerror', "this.src='" + qrUrl + "';");
                });
            }

            // ตรวจสอบสถานะการเปิด/ปิดปุ่มยืนยัน
            if (isDelivery && !isDeliveryRadiusValid) {
                if (dtBtn) { dtBtn.disabled = true; dtBtn.style.opacity = '0.5'; dtBtn.style.cursor = 'not-allowed'; }
                if (mbBtn) { mbBtn.disabled = true; mbBtn.style.opacity = '0.5'; mbBtn.style.cursor = 'not-allowed'; }
            } else {
                validatePickupTime();
            }
        }

        function getCurrentLocation(src) {
            if (!navigator.geolocation) {
                alert('เบราว์เซอร์ของคุณไม่รองรับการระบุตำแหน่งอัตโนมัติ กรุณาคลิกปักหมุดบนแผนที่');
                return;
            }
            const btn = event?.currentTarget;
            let origHtml = '';
            if (btn) {
                origHtml = btn.innerHTML;
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> กำลังระบุ...';
            }

            navigator.geolocation.getCurrentPosition(
                pos => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = origHtml || '<i class="bi bi-crosshair me-1"></i> ใช้ตำแหน่งปัจจุบัน';
                    }
                    const lat = pos.coords.latitude;
                    const lng = pos.coords.longitude;
                    onLocationPinned(lat, lng);
                    if (src === 'dt' && mapDt) {
                        mapDt.setView([lat, lng], 15);
                        mapDt.invalidateSize();
                    }
                    if (src === 'mb' && mapMb) {
                        mapMb.setView([lat, lng], 15);
                        mapMb.invalidateSize();
                    }
                },
                err => {
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = origHtml || '<i class="bi bi-crosshair me-1"></i> ใช้ตำแหน่งปัจจุบัน';
                    }
                    let msg = 'ไม่สามารถดึงตำแหน่งปัจจุบันได้ กรุณาคลิกปักหมุดบนแผนที่ด้วยตนเอง';
                    if (err.code === err.PERMISSION_DENIED) {
                        msg = 'เบราว์เซอร์ไม่ได้รับอนุญาตให้เข้าถึงตำแหน่ง กรุณาคลิกปักหมุดตำแหน่งจัดส่งบนแผนที่ด้วยตนเอง';
                    } else if (err.code === err.TIMEOUT) {
                        msg = 'หมดเวลารอพิกัดตำแหน่ง กรุณาคลิกปักหมุดบนแผนที่';
                    }
                    alert(msg);
                },
                { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
            );
        }

        document.querySelectorAll('form').forEach(form => {
            form.addEventListener('submit', function (e) {
                const isDesktop = window.innerWidth >= 1024;

                // ตรวจสอบความถูกต้องของเวลารับ/ส่ง
                if (!validatePickupTime()) {
                    e.preventDefault();
                    e.stopPropagation();
                    alert('กรุณาเลือกเวลาที่ยังไม่ถึง (เวลาขั้นต่ำคือ ' + currentMinTime + ' น.)');
                    return false;
                }

                // ตรวจสอบกรณีเลือกให้ไปส่ง
                if (currentDeliveryType === 'delivery') {
                    const latVal = document.getElementById(isDesktop ? 'delivery_lat_dt' : 'delivery_lat_mb')?.value;
                    const lngVal = document.getElementById(isDesktop ? 'delivery_lng_dt' : 'delivery_lng_mb')?.value;
                    const noteEl = document.getElementById(isDesktop ? 'delivery_note_dt' : 'delivery_note_mb');
                    const phoneEl= document.getElementById(isDesktop ? 'delivery_phone_dt' : 'delivery_phone_mb');

                    // ตรวจสอบการเลือกหมู่บ้าน
                    const vilChecked = document.querySelector(isDesktop ? '#delivery_section_dt input[name="delivery_village"]:checked' : '#delivery_section_mb input[name="delivery_village"]:checked');
                    if (!vilChecked || !vilChecked.value) {
                        e.preventDefault();
                        e.stopPropagation();
                        alert('กรุณาเลือกหมู่บ้านปลายทาง (บ้านห้วยยาง หรือ บ้านแหลมทอง)');
                        return false;
                    }

                    if (!latVal || !lngVal || isNaN(parseFloat(latVal))) {
                        e.preventDefault();
                        e.stopPropagation();
                        alert('กรุณาปักหมุดตำแหน่งที่ต้องการให้จัดส่งบนแผนที่');
                        return false;
                    }
                    if (!isDeliveryRadiusValid) {
                        e.preventDefault();
                        e.stopPropagation();
                        alert('ตำแหน่งที่เลือกอยู่นอกพื้นที่จัดส่ง (บริการจัดส่งฟรีเฉพาะบ้านห้วยยาง และ บ้านแหลมทอง เท่านั้น) กรุณาปักหมุดในหมู่บ้าน หรือเลือกรับเองที่ร้าน');
                        return false;
                    }
                    if (!noteEl || !noteEl.value.trim()) {
                        e.preventDefault();
                        e.stopPropagation();
                        alert('กรุณาระบุรายละเอียดที่อยู่สำหรับจัดส่ง');
                        if (noteEl) noteEl.focus();
                        return false;
                    }
                    const cleanP = phoneEl ? phoneEl.value.replace(/[^0-9]/g, '') : '';
                    if (!cleanP || !/^0[689]\d{8}$/.test(cleanP)) {
                        e.preventDefault();
                        e.stopPropagation();
                        alert('กรุณาระบุเบอร์โทรศัพท์ติดต่อสำหรับจัดส่งให้ถูกต้อง (เบอร์มือถือ 10 หลัก เช่น 0812345678)');
                        if (phoneEl) phoneEl.focus();
                        return false;
                    }
                }

                const btnMb = document.getElementById('submitBtn');
                const loaderMb = document.getElementById('verifyLoader');
                if (btnMb) btnMb.classList.add('d-none');
                if (loaderMb) loaderMb.classList.remove('d-none');

                const btnDt = document.getElementById('submitBtn_dt');
                const loaderDt = document.getElementById('verifyLoader_dt');
                if (btnDt) btnDt.classList.add('d-none');
                if (loaderDt) loaderDt.classList.remove('d-none');
            });
        });

        window.addEventListener('tf:realtimeStoreUpdated', function (e) {
            if (!e || !e.detail) return;
            const isOpen = !!e.detail.is_open;
            ['submitBtn', 'submitBtn_dt'].forEach(id => {
                const btn = document.getElementById(id);
                if (!btn) return;
                if (!isOpen) {
                    btn.disabled = true;
                    btn.innerHTML = '<i class="bi bi-lock-fill me-1"></i> ร้านปิดให้บริการชั่วคราว';
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-shield-check me-2"></i> ยืนยันสลิป &amp; สั่งซื้อ';
                }
            });
        });

        document.addEventListener('submit', function (e) {
            if (window.TwoFoodRealtime && window.TwoFoodRealtime.state && !window.TwoFoodRealtime.state.storeOpen) {
                e.preventDefault();
                alert(window.TwoFoodRealtime.state.closeMessage || 'ขณะนี้ร้านปิดให้บริการชั่วคราว');
            }
        }, true);
    </script>
    <?php $sb_frontend_cfg = supabase_frontend_config(); ?>
    <script>
        window.TWOFOOD_REALTIME_CONFIG = <?= json_encode([
            'enabled'             => $sb_frontend_cfg['enabled'],
            'url'                 => $sb_frontend_cfg['url'],
            'anonKey'             => $sb_frontend_cfg['anonKey'],
            'foodImgBase'         => get_food_image_base_url(),
            'placeholderImg'      => FOOD_IMAGE_PLACEHOLDER,
            'initialStoreOpen'    => $is_store_open,
            'initialCloseMessage' => $store_close_msg,
        ], JSON_UNESCAPED_UNICODE); ?>;
    </script>
    <?php if ($sb_frontend_cfg['enabled']): ?>
    <script src="https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2"></script>
    <?php endif; ?>
    <script src="<?= htmlspecialchars(asset_url('assets/js/supabase-realtime.js')); ?>"></script>
    <script src="<?= htmlspecialchars(asset_url('assets/js/customer-notifications.js')); ?>"></script>
</body>
</html>