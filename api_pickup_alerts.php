<?php
/**
 * api_pickup_alerts.php - Endpoint ตรวจสอบออเดอร์ที่ใกล้ถึงเวลารับประทาน/ตักอาหาร
 * TwoFood Kitchen Alert Engine (GET Only, Role-checked)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_check.php';
require_kitchen_or_admin();
// ปลดล็อก Session ทันทีเพื่อไม่ให้บล็อกการโหลดหน้าอื่นๆ
session_write_close();
require_once __DIR__ . '/condb.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// อนุญาตเฉพาะเมธอด GET เท่านั้น
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Method Not Allowed'
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    // กำหนด Timezone ประเทศไทยและดึงค่าคงที่เวลาแจ้งเตือน
    date_default_timezone_set('Asia/Bangkok');
    $alert_minutes = defined('PICKUP_ALERT_MINUTES') ? (int)PICKUP_ALERT_MINUTES : 3;
    if ($alert_minutes <= 0) {
        $alert_minutes = 3;
    }
    $threshold_seconds = $alert_minutes * 60;

    $now_ts     = time();
    $today_date = date('Y-m-d');
    $start_today = $today_date . ' 00:00:00';
    $end_today   = $today_date . ' 23:59:59';

    // ดึงออเดอร์ของวันนี้ที่ยังไม่เสร็จ/ไม่ยกเลิก และมีเวลารับ
    $sql = "
        SELECT 
            o.order_id,
            o.status,
            o.pickup_time,
            o.created_at,
            COALESCE(NULLIF(TRIM(o.customer_name), ''), NULLIF(TRIM(u.fullname), ''), u.phone, 'ลูกค้า') AS customer_name
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.user_id
        WHERE o.created_at >= ? AND o.created_at <= ?
          AND o.pickup_time IS NOT NULL 
          AND TRIM(o.pickup_time) != ''
          AND (
              o.status IS NULL 
              OR LOWER(o.status) IN ('pending', 'paid', 'cooking', 'รอดำเนินการ', 'กำลังทำ', 'รอรับออเดอร์')
          )
          AND LOWER(COALESCE(o.status, '')) NOT IN ('completed', 'cancelled', 'finished', 'done', 'เสร็จแล้ว', 'ยกเลิก')
        ORDER BY o.pickup_time ASC, o.order_id ASC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute([$start_today, $end_today]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ดึงรายการอาหารและตัวเลือกเพิ่มของออเดอร์
    $order_items_map = [];
    if (!empty($rows)) {
        $alert_oids = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'order_id')))));
        if (!empty($alert_oids)) {
            $p_oids = implode(',', array_fill(0, count($alert_oids), '?'));
            $stm_items = $conn->prepare("
                SELECT od.order_id, od.food_id, f.food_name, od.quantity
                FROM order_details od
                JOIN foods f ON od.food_id = f.food_id
                WHERE od.order_id IN ($p_oids)
                ORDER BY f.food_name ASC
            ");
            $stm_items->execute($alert_oids);
            $raw_items = $stm_items->fetchAll(PDO::FETCH_ASSOC);

            // ดึง addons
            $ad_map = [];
            try {
                $stm_ad = $conn->prepare("
                    SELECT order_id, food_id, addon_name 
                    FROM order_item_addons 
                    WHERE order_id IN ($p_oids)
                    ORDER BY id ASC
                ");
                $stm_ad->execute($alert_oids);
                $raw_addons = $stm_ad->fetchAll(PDO::FETCH_ASSOC);
                foreach ($raw_addons as $ad) {
                    $ad_map[(int)$ad['order_id']][(int)$ad['food_id']][] = $ad['addon_name'];
                }
            } catch (Exception $e) {}

            foreach ($raw_items as $it) {
                $oid = (int)$it['order_id'];
                $fid = (int)$it['food_id'];
                $str = $it['food_name'] . ' x' . $it['quantity'];
                if (!empty($ad_map[$oid][$fid])) {
                    $str .= ' (+' . implode(', ', $ad_map[$oid][$fid]) . ')';
                }
                $order_items_map[$oid][] = $str;
            }
        }
    }

    $alert_orders = [];
    $all_card_states = [];

    foreach ($rows as $r) {
        $pickup_raw = trim($r['pickup_time']);
        if ($pickup_raw === '') {
            continue;
        }

        // จัดการฟอร์แมตเวลา pickup_time (รองรับ HH:MM หรือ HH:MM:SS)
        $time_parts = explode(':', $pickup_raw);
        if (count($time_parts) < 2) {
            continue;
        }
        $hour   = str_pad((int)$time_parts[0], 2, '0', STR_PAD_LEFT);
        $minute = str_pad((int)$time_parts[1], 2, '0', STR_PAD_LEFT);
        $second = isset($time_parts[2]) ? str_pad((int)$time_parts[2], 2, '0', STR_PAD_LEFT) : '00';
        $formatted_pickup = "{$hour}:{$minute}";

        $pickup_dt_str = "{$today_date} {$hour}:{$minute}:{$second}";
        $pickup_ts = strtotime($pickup_dt_str);
        if ($pickup_ts === false) {
            continue;
        }

        // คำนวณวินาทีที่เหลือก่อนถึงเวลารับ
        $seconds_left = $pickup_ts - $now_ts;

        // เงื่อนไข: วินาทีที่เหลือ <= threshold (เช่น 3 นาที = 180 วินาที)
        if ($seconds_left <= $threshold_seconds) {
            $is_overdue = ($seconds_left < 0);
            $state       = $is_overdue ? 'overdue' : 'near';
            $state_label = $is_overdue ? 'เลยเวลา' : 'ใกล้ถึงเวลาตัก';
            $oid = (int)$r['order_id'];
            $food_summary_str = !empty($order_items_map[$oid]) ? implode(', ', $order_items_map[$oid]) : 'ไม่มีรายการอาหาร';

            $item_data = [
                'order_id'      => $oid,
                'customer_name' => (string)$r['customer_name'],
                'pickup_time'   => $formatted_pickup,
                'food_items'    => $food_summary_str,
                'seconds_left'  => (int)$seconds_left,
                'state'         => $state,
                'state_label'   => $state_label,
                'raw_status'    => (string)$r['status']
            ];

            $alert_orders[] = $item_data;
            $all_card_states[(string)$r['order_id']] = [
                'state'        => $state,
                'label'        => $state_label,
                'seconds_left' => (int)$seconds_left
            ];
        }
    }

    echo json_encode([
        'success'           => true,
        'server_time'       => date('H:i:s'),
        'alert_minutes'     => $alert_minutes,
        'threshold_seconds' => $threshold_seconds,
        'count'             => count($alert_orders),
        'orders'            => $alert_orders,
        'card_states'       => $all_card_states
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    error_log("api_pickup_alerts error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'เกิดข้อผิดพลาดในการตรวจสอบเวลาตักอาหาร'
    ], JSON_UNESCAPED_UNICODE);
}

