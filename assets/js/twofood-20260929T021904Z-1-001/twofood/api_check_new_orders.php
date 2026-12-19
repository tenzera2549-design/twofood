<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once 'condb.php';

// ตรวจสอบสิทธิ์ Admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized access'
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    // 1. หา order_id สูงสุด และจำนวนออเดอร์ทั้งหมด/ค้างดำเนินการ
    $stmt_max = $conn->query("
        SELECT 
            COALESCE(MAX(order_id), 0) AS max_order_id,
            COUNT(*) AS total_orders,
            COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending_count
        FROM orders
    ");
    $stats = $stmt_max->fetch(PDO::FETCH_ASSOC);

    $max_order_id  = (int)($stats['max_order_id'] ?? 0);
    $total_orders  = (int)($stats['total_orders'] ?? 0);
    $pending_count = (int)($stats['pending_count'] ?? 0);

    // 2. ดึงข้อมูลออเดอร์ล่าสุด 1 รายการ
    $latest_order = null;
    if ($max_order_id > 0) {
        $stmt_latest = $conn->query("
            SELECT 
                o.order_id,
                o.total_amount,
                o.status,
                o.created_at,
                COALESCE(u.fullname, o.customer_name, u.phone, 'ลูกค้าทั่วไป') AS display_name
            FROM orders o
            LEFT JOIN users u ON o.user_id = u.user_id
            WHERE o.order_id = $max_order_id
            LIMIT 1
        ");
        $latest_order = $stmt_latest->fetch(PDO::FETCH_ASSOC);
    }

    echo json_encode([
        'success'       => true,
        'max_order_id'  => $max_order_id,
        'total_orders'  => $total_orders,
        'pending_count' => $pending_count,
        'latest_order'  => $latest_order
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
?>
