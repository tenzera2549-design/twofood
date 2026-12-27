<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['user_id'])) {
    session_write_close();
    echo json_encode([
        'success'   => false,
        'logged_in' => false,
        'message'   => 'Not logged in'
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

$user_id = (int)$_SESSION['user_id'];
// ปลดล็อก Session ทันทีเพื่อไม่ให้บล็อกการโหลดหน้าหลักและหน้าอื่นๆ
session_write_close();

require_once 'condb.php';

try {
    // ดึงรายการออเดอร์ของลูกค้าที่ล็อกอินอยู่ พร้อมเวลาอัปเดตแต่ละขั้นตอน
    $stmt = $conn->prepare("
        SELECT 
            o.order_id,
            o.total_amount,
            o.status,
            o.pickup_time,
            o.created_at,
            ose.ordered_at,
            ose.cooking_at,
            ose.completed_at,
            ose.updated_at,
            STRING_AGG(CONCAT(f.food_name, ' x', od.quantity), ', ') AS item_summary
        FROM orders o
        JOIN order_details od ON o.order_id = od.order_id
        JOIN foods f ON od.food_id = f.food_id
        LEFT JOIN public.order_status_events ose ON o.order_id = ose.order_id
        WHERE o.user_id = ?
        GROUP BY o.order_id, o.total_amount, o.status, o.pickup_time, o.created_at, ose.ordered_at, ose.cooking_at, ose.completed_at, ose.updated_at
        ORDER BY o.order_id DESC
    ");
    $stmt->execute([$user_id]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ส่งออกรายการออเดอร์ทั้งหมดเพื่อเช็กสถานะการเปลี่ยนแปลง (pending, cooking, completed, cancelled)
    echo json_encode([
        'success'          => true,
        'logged_in'        => true,
        'user_id'          => $user_id,
        'orders'           => $orders,
        'active_orders'    => $orders,
        'completed_orders' => array_values(array_filter($orders, fn($item) => $item['status'] === 'completed'))
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>
