<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');

require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/store_status.php';

$raw_id = $_POST['id'] ?? $_GET['id'] ?? null;
$action = $_POST['action'] ?? $_GET['action'] ?? 'get';
$error_msg = null;

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}
if (!isset($_SESSION['cart_addons'])) {
    $_SESSION['cart_addons'] = [];
}

// Helper: ดึงข้อมูลและตรวจสอบ Addon จาก DB อย่างปลอดภัย (ไม่เชื่อถือค่าจาก client)
function getValidAddonsForFood($conn, $food_id, $raw_addon_ids) {
    if (!is_array($raw_addon_ids) || empty($raw_addon_ids)) {
        return [];
    }
    // จำกัดไม่เกิน 5 ชนิดต่อจาน
    $clean_ids = array_slice(array_unique(array_filter(array_map('intval', $raw_addon_ids))), 0, 5);
    if (empty($clean_ids)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($clean_ids), '?'));
    $params = array_merge([$food_id], $clean_ids);
    $stmt = $conn->prepare("
        SELECT id, name, price 
        FROM menu_addons 
        WHERE (menu_id IS NULL OR menu_id = ?) 
          AND is_active = 1 
          AND id IN ($placeholders)
        ORDER BY id ASC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

if ($raw_id !== null && $raw_id !== '') {
    if (in_array($action, ['plus', 'add', 'minus', 'delete'], true)) {
        csrf_verify();
    }

    $raw_id_str = trim((string)$raw_id);
    $food_id = intval(explode('_', $raw_id_str)[0]);
    $store_status_info = get_store_status($conn);

    if (in_array($action, ['add', 'plus'], true) && !$store_status_info['is_open']) {
        $error_msg = $store_status_info['close_message'];
    } elseif ($food_id > 0) {
        // ตรวจสอบสถานะอาหารจาก DB เสมอ
        $stmt_check = $conn->prepare("SELECT food_id, food_name, is_available FROM foods WHERE food_id = ?");
        $stmt_check->execute([$food_id]);
        $chk_food = $stmt_check->fetch(PDO::FETCH_ASSOC);

        if (!$chk_food || (int)($chk_food['is_available'] ?? 0) !== 1) {
            $error_msg = 'ขออภัย เมนู "' . ($chk_food['food_name'] ?? 'สินค้านี้') . '" หมดหรือปิดขายแล้ว';
        } else {
            if ($action === 'add') {
                $raw_addons = $_POST['addon_ids'] ?? [];
                if (is_string($raw_addons)) {
                    $decoded = json_decode($raw_addons, true);
                    if (is_array($decoded)) $raw_addons = $decoded;
                }

                $valid_addons = getValidAddonsForFood($conn, $food_id, $raw_addons);
                $item_note = trim((string)($_POST['item_note'] ?? ''));
                $item_note = preg_replace('/\s+/u', ' ', $item_note);
                if (mb_strlen($item_note, 'UTF-8') > 120) {
                    $item_note = mb_substr($item_note, 0, 120, 'UTF-8');
                }

                if (!empty($valid_addons) || $item_note !== '') {
                    $valid_ids = array_map(function($a) { return (int)$a['id']; }, $valid_addons);
                    sort($valid_ids);
                    $addon_hash = substr(md5(implode(',', $valid_ids) . '|' . $item_note), 0, 8);
                    $item_key = $food_id . '_' . $addon_hash;
                    $_SESSION['cart_addons'][$item_key] = [
                        'food_id'   => $food_id,
                        'addon_ids' => $valid_ids,
                        'note'      => $item_note
                    ];
                } else {
                    $item_key = (string)$food_id;
                    unset($_SESSION['cart_addons'][$item_key]);
                }

                $_SESSION['cart'][$item_key] = ($_SESSION['cart'][$item_key] ?? 0) + 1;
                $raw_id_str = $item_key;

            } elseif ($action === 'plus') {
                $item_key = $raw_id_str;
                if (isset($_SESSION['cart'][$item_key])) {
                    $_SESSION['cart'][$item_key]++;
                } else {
                    $_SESSION['cart'][$item_key] = 1;
                }
            } elseif ($action === 'minus') {
                $item_key = $raw_id_str;
                if (isset($_SESSION['cart'][$item_key])) {
                    $_SESSION['cart'][$item_key]--;
                    if ($_SESSION['cart'][$item_key] <= 0) {
                        unset($_SESSION['cart'][$item_key]);
                        unset($_SESSION['cart_addons'][$item_key]);
                    }
                }
            } elseif ($action === 'delete') {
                $item_key = $raw_id_str;
                unset($_SESSION['cart'][$item_key]);
                unset($_SESSION['cart_addons'][$item_key]);
            }
        }
    }
}

// Re-calculate totals and fetch cart items (คำนวณราคาจริงจาก DB ทั้งเมนูหลักและ Addons)
$grandTotal       = 0;
$discount         = 0;
$cartItems        = [];
$unavailableCount = 0;
$availableCount   = 0;

if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $item_key => $qty) {
        $qty = (int)$qty;
        if ($qty <= 0) continue;

        $food_id = intval(explode('_', (string)$item_key)[0]);
        $s = $conn->prepare("SELECT food_id, food_name, price, original_price, image, is_available FROM foods WHERE food_id = ?");
        $s->execute([$food_id]);
        $f = $s->fetch(PDO::FETCH_ASSOC);

        if ($f) {
            $is_available = ((int)($f['is_available'] ?? 0) === 1);
            $base_price   = (float)$f['price'];
            
            // ดึง Add-on ที่ผูกกับ item_key นี้จาก DB เสมอ
            $addons_list = [];
            $addons_unit_price = 0;
            if (!empty($_SESSION['cart_addons'][$item_key]['addon_ids'])) {
                $ad_ids = $_SESSION['cart_addons'][$item_key]['addon_ids'];
                if (is_array($ad_ids) && count($ad_ids) > 0) {
                    $q_marks = implode(',', array_fill(0, count($ad_ids), '?'));
                    $st_ad = $conn->prepare("SELECT id, name, price FROM menu_addons WHERE id IN ($q_marks) AND is_active = 1");
                    $st_ad->execute($ad_ids);
                    $addons_list = $st_ad->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($addons_list as $ad_row) {
                        $addons_unit_price += (float)$ad_row['price'];
                    }
                }
            }

            $effective_unit_price = $base_price + $addons_unit_price;
            $sub = $effective_unit_price * $qty;

            if ($is_available) {
                $grandTotal += $sub;
                if (!empty($f['original_price']) && (float)$f['original_price'] > $base_price) {
                    $discount += ((float)$f['original_price'] - $base_price) * $qty;
                }
                $availableCount += $qty;
            } else {
                $unavailableCount++;
            }

            $f['item_key']          = (string)$item_key;
            $f['qty']               = $qty;
            $f['base_price']        = $base_price;
            $f['addons_unit_price'] = $addons_unit_price;
            $f['effective_price']   = $effective_unit_price;
            $f['subtotal']          = $sub;
            $f['is_available']      = $is_available ? 1 : 0;
            $f['addons']            = $addons_list;
            $f['item_note']         = trim((string)($_SESSION['cart_addons'][$item_key]['note'] ?? ''));
            $f['image_url']         = get_food_image_url($f['image'] ?? '');
            $cartItems[]            = $f;
        }
    }
}

$cartCount = array_sum($_SESSION['cart']);
$targetKey = isset($item_key) ? $item_key : (string)$raw_id;
$newQty    = ($targetKey !== '' && isset($_SESSION['cart'][$targetKey])) ? $_SESSION['cart'][$targetKey] : 0;

echo json_encode([
    'ok'               => $error_msg === null,
    'error'            => $error_msg,
    'itemKey'          => $targetKey,
    'newQty'           => $newQty,
    'removed'          => $newQty <= 0,
    'grandTotal'       => number_format($grandTotal + $discount, 2),
    'discount'         => number_format($discount, 2),
    'net'              => number_format($grandTotal, 2),
    'cartCount'        => $cartCount,
    'availableCount'   => $availableCount,
    'unavailableCount' => $unavailableCount,
    'cartItems'        => $cartItems,
    'isEmpty'          => count($_SESSION['cart']) === 0,
], JSON_UNESCAPED_UNICODE);
