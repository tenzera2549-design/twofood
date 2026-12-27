<?php
/**
 * api_realtime_state.php - ดึงสถานะล่าสุดของร้าน เมนู และประกาศ
 * ใช้สำหรับซิงค์ข้อมูลครั้งแรกและตอน Reconnect จากอินเทอร์เน็ตหลุด
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/condb.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/store_status.php';
require_once __DIR__ . '/announcements.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $store = get_store_status($conn, true);

    $stmtFoods = $conn->query("
        SELECT food_id, food_name, description, price, original_price, image, category,
               COALESCE(is_available, 1) AS is_available
        FROM foods
        ORDER BY CASE WHEN category = 'set' THEN 1 ELSE 0 END, food_id DESC
    ");
    $foods = $stmtFoods->fetchAll(PDO::FETCH_ASSOC);
    foreach ($foods as &$f) {
        $f['food_id']        = (int)$f['food_id'];
        $f['price']          = (float)$f['price'];
        $f['original_price'] = $f['original_price'] !== null ? (float)$f['original_price'] : null;
        $f['is_available']   = (int)$f['is_available'];
        $f['image_url']      = get_food_image_url($f['image'] ?? '');
    }
    unset($f);

    $announcements = get_active_announcements($conn, 10);

    echo json_encode([
        'success'       => true,
        'store'         => $store,
        'foods'         => $foods,
        'announcements' => $announcements,
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    error_log('api_realtime_state error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถดึงข้อมูลล่าสุดได้'], JSON_UNESCAPED_UNICODE);
}
