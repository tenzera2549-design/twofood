<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_GET['id'])) {
    header("Location: index.php");
    exit();
}

require_once 'condb.php';
require_once __DIR__ . '/store_status.php';

$store_status_info = get_store_status($conn);
if (!$store_status_info['is_open']) {
    header("Location: cart.php");
    exit();
}

$food_id = (int)$_GET['id'];

// ตรวจสอบว่าสินค้ามีอยู่จริงและเปิดขายอยู่หรือไม่
$stmt_check = $conn->prepare("SELECT food_id, is_available FROM foods WHERE food_id = ?");
$stmt_check->execute([$food_id]);
$food_item = $stmt_check->fetch(PDO::FETCH_ASSOC);

if (!$food_item || (int)($food_item['is_available'] ?? 0) !== 1) {
    header("Location: cart.php");
    exit();
}

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}
if (!isset($_SESSION['cart_addons'])) {
    $_SESSION['cart_addons'] = [];
}

// ตรวจสอบ Addon และหมายเหตุ (ถ้าส่งมา)
$addon_ids = [];
if (!empty($_POST['addon_ids']) && is_array($_POST['addon_ids'])) {
    $addon_ids = array_slice(array_unique(array_filter(array_map('intval', $_POST['addon_ids']))), 0, 5);
}
$item_note = trim((string)($_POST['item_note'] ?? ''));
$item_note = preg_replace('/\s+/u', ' ', $item_note);
if (mb_strlen($item_note, 'UTF-8') > 120) {
    $item_note = mb_substr($item_note, 0, 120, 'UTF-8');
}

if (!empty($addon_ids) || $item_note !== '') {
    sort($addon_ids);
    $item_key = $food_id . '_' . substr(md5(implode(',', $addon_ids) . '|' . $item_note), 0, 8);
    $_SESSION['cart_addons'][$item_key] = [
        'food_id'   => $food_id,
        'addon_ids' => $addon_ids,
        'note'      => $item_note
    ];
} else {
    $item_key = (string)$food_id;
}

$_SESSION['cart'][$item_key] = ($_SESSION['cart'][$item_key] ?? 0) + 1;

header("Location: cart.php");
exit();
