<?php
require_once __DIR__ . '/auth_check.php';
require_kitchen_or_admin();
header('Content-Type: application/json; charset=utf-8');
require_once 'condb.php';

try {
    // 1. หา order_id สูงสุด และจำนวนออเดอร์ทั้งหมด/ค้างดำเนินการ
    $stmt_max = $conn->query("
        SELECT 
            COALESCE(MAX(order_id), 0) AS max_order_id,
            COUNT(*) AS total_orders,
            COUNT(CASE WHEN status = 'pending' OR status IS NULL OR status = 'รอรับออเดอร์' THEN 1 END) AS pending_count
        FROM orders
    ");
    $stats = $stmt_max->fetch(PDO::FETCH_ASSOC);

    $max_order_id  = (int)($stats['max_order_id'] ?? 0);
    $total_orders  = (int)($stats['total_orders'] ?? 0);
    $pending_count = (int)($stats['pending_count'] ?? 0);

    // 2. ดึงรายการออเดอร์ล่าสุด 10 รายการ พร้อมรายละเอียดสินค้า
    $stmt_orders = $conn->query("
        SELECT 
            o.order_id,
            o.total_amount,
            o.status,
            o.created_at,
            COALESCE(NULLIF(o.customer_name, ''), NULLIF(u.fullname, ''), u.phone, 'ลูกค้าทั่วไป') AS display_name,
            COALESCE(
                STRING_AGG(CONCAT(f.food_name, ' × ', od.quantity), ', ' ORDER BY f.food_name),
                'ไม่มีรายละเอียดสินค้า'
            ) AS items_summary
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.user_id
        LEFT JOIN order_details od ON o.order_id = od.order_id
        LEFT JOIN foods f ON od.food_id = f.food_id
        GROUP BY o.order_id, o.status, o.total_amount, o.created_at, o.customer_name, u.fullname, u.phone
        ORDER BY o.created_at DESC, o.order_id DESC
        LIMIT 10
    ");
    $raw_orders = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);

    // ดึงรายละเอียดและ Addons สำหรับ 10 ออเดอร์ล่าสุด
    $order_items_map = [];
    if (!empty($raw_orders)) {
        $recent_oids = array_values(array_unique(array_filter(array_map('intval', array_column($raw_orders, 'order_id')))));
        if (!empty($recent_oids)) {
            $p_oids = implode(',', array_fill(0, count($recent_oids), '?'));
            $stm_items = $conn->prepare("
                SELECT od.order_id, od.food_id, f.food_name, od.quantity
                FROM order_details od
                JOIN foods f ON od.food_id = f.food_id
                WHERE od.order_id IN ($p_oids)
                ORDER BY f.food_name ASC
            ");
            $stm_items->execute($recent_oids);
            $raw_items = $stm_items->fetchAll(PDO::FETCH_ASSOC);

            $ad_map = [];
            try {
                $stm_ad = $conn->prepare("
                    SELECT order_id, food_id, addon_name 
                    FROM order_item_addons 
                    WHERE order_id IN ($p_oids)
                    ORDER BY id ASC
                ");
                $stm_ad->execute($recent_oids);
                $raw_addons = $stm_ad->fetchAll(PDO::FETCH_ASSOC);
                foreach ($raw_addons as $ad) {
                    $ad_map[(int)$ad['order_id']][(int)$ad['food_id']][] = $ad['addon_name'];
                }
            } catch (Exception $e) {}

            foreach ($raw_items as $it) {
                $oid = (int)$it['order_id'];
                $fid = (int)$it['food_id'];
                $str = $it['food_name'] . ' × ' . $it['quantity'];
                if (!empty($ad_map[$oid][$fid])) {
                    $str .= ' (+' . implode(', ', $ad_map[$oid][$fid]) . ')';
                }
                $order_items_map[$oid][] = $str;
            }
        }
    }

    $orders_list = [];
    foreach ($raw_orders as $ord) {
        $oid = (int)$ord['order_id'];
        $status_raw = strtolower(trim((string)($ord['status'] ?? '')));
        $status_text = 'รอรับออเดอร์';
        if ($status_raw === 'cooking' || $ord['status'] === 'กำลังทำ') {
            $status_text = 'กำลังทำ';
        } elseif ($status_raw === 'completed' || $status_raw === 'finished' || $status_raw === 'done' || $ord['status'] === 'เสร็จแล้ว') {
            $status_text = 'เสร็จแล้ว';
        } elseif ($status_raw === 'cancelled' || $ord['status'] === 'ยกเลิก') {
            $status_text = 'ยกเลิก';
        } elseif (!empty($ord['status'])) {
            $status_text = $ord['status'];
        }

        $time_str = '';
        if (!empty($ord['created_at'])) {
            $time_str = date('H:i น.', strtotime($ord['created_at']));
        }

        $summary = !empty($order_items_map[$oid]) ? implode(', ', $order_items_map[$oid]) : $ord['items_summary'];

        $orders_list[] = [
            'order_id'      => $oid,
            'customer_name' => $ord['display_name'],
            'items_summary' => $summary,
            'total_amount'  => number_format((float)$ord['total_amount'], 0),
            'time_str'      => $time_str,
            'status'        => $status_text,
            'raw_status'    => $ord['status'],
            'created_at'    => $ord['created_at']
        ];
    }

    $latest_order = !empty($orders_list) ? [
        'order_id'     => $orders_list[0]['order_id'],
        'total_amount' => $orders_list[0]['total_amount'],
        'status'       => $orders_list[0]['status'],
        'created_at'   => $orders_list[0]['created_at'],
        'display_name' => $orders_list[0]['customer_name']
    ] : null;

    echo json_encode([
        'success'       => true,
        'max_order_id'  => $max_order_id,
        'total_orders'  => $total_orders,
        'pending_count' => $pending_count,
        'latest_order'  => $latest_order,
        'orders'        => $orders_list
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    error_log("api_check_new_orders error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'เกิดข้อผิดพลาดในการโหลดข้อมูลออเดอร์'
    ], JSON_UNESCAPED_UNICODE);
}
?>
