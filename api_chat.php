<?php
/**
 * api_chat.php - ระบบ Backend API แชทระหว่างลูกค้ากับร้านค้า/แอดมิน
 * TwoFood Chat Security & Messaging Controller (รองรับทั้งแชทออเดอร์และแชทติดต่อร้านทั่วไป)
 */
require_once __DIR__ . '/auth_check.php';
require_login();
require_once __DIR__ . '/condb.php';
require_once __DIR__ . '/csrf.php';

header('Content-Type: application/json; charset=utf-8');

$user_id = (int)($_SESSION['user_id'] ?? 0);
$raw_role = strtolower(trim((string)($_SESSION['role'] ?? 'customer')));
$role = in_array($raw_role, ['admin', 'kitchen'], true) ? $raw_role : 'customer';

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? ''));
$chat_type = trim((string)($_GET['chat_type'] ?? $_POST['chat_type'] ?? ''));

// ปลดล็อก Session ทันทีสำหรับ Request อ่านข้อมูล (fetch, unread_summary, inbox_list)
// เพื่อไม่ให้ Background Polling บล็อกการเปิดหน้าเว็บอื่นๆ ของผู้ใช้
if ($action !== 'send') {
    session_write_close();
}

/**
 * ฟังก์ชันตรวจสอบสิทธิ์การเข้าถึงออเดอร์และการปิดแชท
 */
function verify_order_chat_access(PDO $conn, int $order_id, int $user_id, string $role): array {
    if ($order_id <= 0) {
        return ['error' => 'รหัสออเดอร์ไม่ถูกต้อง', 'code' => 400];
    }

    try {
        $stmt = $conn->prepare("SELECT order_id, user_id, status, created_at FROM orders WHERE order_id = ?");
        $stmt->execute([$order_id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            return ['error' => 'ไม่พบข้อมูลออเดอร์ที่ระบุ', 'code' => 404];
        }

        // ลูกค้าเปิดได้เฉพาะออเดอร์ของตนเองเท่านั้น (IDOR Protection)
        if ($role === 'customer' && (int)$order['user_id'] !== $user_id) {
            return ['error' => 'คุณไม่มีสิทธิ์เข้าถึงการสนทนาของออเดอร์นี้', 'code' => 403];
        }

        // ตรวจสอบเงื่อนไขปิดแชท: หากสถานะเสร็จสิ้นหรือยกเลิกเกิน 24 ชั่วโมง
        $status_clean = strtolower(trim((string)($order['status'] ?? '')));
        $is_closed_status = in_array($status_clean, [
            'completed', 'finished', 'done', 'เสร็จแล้ว', 'พร้อมรับ',
            'cancelled', 'canceled', 'ยกเลิก'
        ], true);

        $order_time = !empty($order['created_at']) ? strtotime($order['created_at']) : 0;
        $is_expired = ($is_closed_status && ($order_time > 0) && (time() - $order_time > 86400));

        return [
            'order' => $order,
            'is_closed' => $is_expired
        ];
    } catch (Exception $e) {
        error_log("verify_order_chat_access error: " . $e->getMessage());
        return ['error' => 'เกิดข้อผิดพลาดในการตรวจสอบข้อมูลออเดอร์', 'code' => 500];
    }
}

// -------------------------------------------------------------
// 1. ดึงข้อความแชท (FETCH MESSAGES)
// -------------------------------------------------------------
if ($action === 'fetch') {
    $order_id = intval($_GET['order_id'] ?? 0);
    $is_general = ($chat_type === 'general' || $order_id <= 0);

    if ($is_general) {
        // --- แชทติดต่อแอดมินทั่วไป (General Chat) ---
        // ห้องติดต่อแอดมินอนุญาตเฉพาะ customer (ห้องตัวเอง) และ admin เท่านั้น (ไม่ปนกับ kitchen)
        if ($role === 'kitchen') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'ห้องแชทติดต่อแอดมินสำหรับผู้ดูแลระบบเท่านั้น'], JSON_UNESCAPED_UNICODE);
            exit();
        }
        // หากเป็นลูกค้า ดึงจาก session 100% ห้ามรับจาก client
        if ($role === 'customer') {
            $target_customer_id = $user_id;
        } else {
            // หากเป็นร้านค้า/แอดมิน ดึงตาม customer_id ที่เลือกลูกค้า
            $target_customer_id = intval($_GET['customer_id'] ?? 0);
            if ($target_customer_id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'กรุณาระบุรหัสลูกค้า'], JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        try {
            // อัปเดตสถานะอ่านแล้ว (read_at) สำหรับข้อความที่คู่สนทนาส่งมา
            $stmtRead = $conn->prepare("
                UPDATE chat_messages
                SET read_at = CURRENT_TIMESTAMP
                WHERE order_id IS NULL
                  AND customer_id = ?
                  AND read_at IS NULL
                  AND sender_id != ?
            ");
            $stmtRead->execute([$target_customer_id, $user_id]);

            // ดึงข้อความในห้องติดต่อร้านของลูกค้ารายนี้
            $stmt = $conn->prepare("
                SELECT 
                    c.id,
                    c.order_id,
                    c.customer_id,
                    c.sender_id,
                    c.sender_role,
                    c.message,
                    c.created_at,
                    c.read_at,
                    u.fullname AS sender_name
                FROM chat_messages c
                LEFT JOIN users u ON c.sender_id = u.user_id
                WHERE c.order_id IS NULL
                  AND c.customer_id = ?
                ORDER BY c.created_at ASC
            ");
            $stmt->execute([$target_customer_id]);
            $raw_messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $messages = [];
            foreach ($raw_messages as $m) {
                $sender_display = 'ลูกค้า';
                if ($m['sender_role'] === 'admin') {
                    $sender_display = 'แอดมิน TwoFood';
                } elseif ($m['sender_role'] === 'kitchen') {
                    $sender_display = 'ห้องครัว / ร้านค้า';
                } elseif (!empty($m['sender_name'])) {
                    $sender_display = $m['sender_name'];
                }

                $messages[] = [
                    'id'          => (int)$m['id'],
                    'order_id'    => null,
                    'customer_id' => (int)$m['customer_id'],
                    'sender_id'   => (int)$m['sender_id'],
                    'sender_role' => $m['sender_role'],
                    'sender_name' => $sender_display,
                    'message'     => $m['message'],
                    'created_at'  => $m['created_at'],
                    'time_formatted' => !empty($m['created_at']) ? date('H:i', strtotime($m['created_at'])) : '',
                    'date_formatted' => !empty($m['created_at']) ? date('d/m/Y', strtotime($m['created_at'])) : '',
                    'is_read'     => !empty($m['read_at']),
                    'is_self'     => ((int)$m['sender_id'] === $user_id)
                ];
            }

            echo json_encode([
                'success'     => true,
                'chat_type'   => 'general',
                'customer_id' => $target_customer_id,
                'is_closed'   => false,
                'messages'    => $messages
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            error_log("api_chat fetch general error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'ไม่สามารถโหลดข้อความได้: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit();

    } else {
        // --- แชทผูกกับออเดอร์เดิม (Order Chat) คงการทำงานเดิม 100% ---
        $access = verify_order_chat_access($conn, $order_id, $user_id, $role);

        if (isset($access['error'])) {
            http_response_code($access['code'] ?? 400);
            echo json_encode(['success' => false, 'message' => $access['error']], JSON_UNESCAPED_UNICODE);
            exit();
        }

        try {
            $stmtRead = $conn->prepare("
                UPDATE chat_messages
                SET read_at = CURRENT_TIMESTAMP
                WHERE order_id = ?
                  AND read_at IS NULL
                  AND sender_id != ?
            ");
            $stmtRead->execute([$order_id, $user_id]);

            $stmt = $conn->prepare("
                SELECT 
                    c.id,
                    c.order_id,
                    c.sender_id,
                    c.sender_role,
                    c.message,
                    c.created_at,
                    c.read_at,
                    u.fullname AS sender_name
                FROM chat_messages c
                LEFT JOIN users u ON c.sender_id = u.user_id
                WHERE c.order_id = ?
                ORDER BY c.created_at ASC
            ");
            $stmt->execute([$order_id]);
            $raw_messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $messages = [];
            foreach ($raw_messages as $m) {
                $sender_display = 'ลูกค้า';
                if ($m['sender_role'] === 'admin') {
                    $sender_display = 'แอดมิน TwoFood';
                } elseif ($m['sender_role'] === 'kitchen') {
                    $sender_display = 'ห้องครัว / ร้านค้า';
                } elseif (!empty($m['sender_name'])) {
                    $sender_display = $m['sender_name'];
                }

                $messages[] = [
                    'id'          => (int)$m['id'],
                    'order_id'    => (int)$m['order_id'],
                    'customer_id' => !empty($m['customer_id']) ? (int)$m['customer_id'] : null,
                    'sender_id'   => (int)$m['sender_id'],
                    'sender_role' => $m['sender_role'],
                    'sender_name' => $sender_display,
                    'message'     => $m['message'],
                    'created_at'  => $m['created_at'],
                    'time_formatted' => !empty($m['created_at']) ? date('H:i', strtotime($m['created_at'])) : '',
                    'date_formatted' => !empty($m['created_at']) ? date('d/m/Y', strtotime($m['created_at'])) : '',
                    'is_read'     => !empty($m['read_at']),
                    'is_self'     => ((int)$m['sender_id'] === $user_id)
                ];
            }

            echo json_encode([
                'success'   => true,
                'chat_type' => 'order',
                'order_id'  => $order_id,
                'is_closed' => $access['is_closed'],
                'messages'  => $messages
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            error_log("api_chat fetch order error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'ไม่สามารถโหลดข้อความได้: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }
}

// -------------------------------------------------------------
// 2. ส่งข้อความใหม่ (SEND MESSAGE)
// -------------------------------------------------------------
if ($action === 'send') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    csrf_verify();
    session_write_close();

    $order_id = intval($_POST['order_id'] ?? 0);
    $is_general = ($chat_type === 'general' || $order_id <= 0);
    $message = trim((string)($_POST['message'] ?? ''));

    // ตรวจสอบความถูกต้องของข้อความ
    $msg_len = mb_strlen($message, 'UTF-8');
    if ($msg_len === 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'กรุณากรอกข้อความ (ห้ามส่งข้อความว่าง)'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($msg_len > 500) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ข้อความมีความยาวเกินกำหนด (จำกัดไม่เกิน 500 ตัวอักษร)'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // ควบคุมอัตราการส่ง (Rate Limiting): ไม่เกิน 10 ข้อความต่อนาทีต่อผู้ใช้งาน
    if (!isset($_SESSION['chat_rate_timestamps']) || !is_array($_SESSION['chat_rate_timestamps'])) {
        $_SESSION['chat_rate_timestamps'] = [];
    }
    $current_time = time();
    $_SESSION['chat_rate_timestamps'] = array_filter(
        $_SESSION['chat_rate_timestamps'],
        fn($t) => ($current_time - $t) < 60
    );

    if (count($_SESSION['chat_rate_timestamps']) >= 10) {
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'message' => 'คุณส่งข้อความเร็วเกินไป กรุณารอสักครู่ (จำกัดไม่เกิน 10 ข้อความต่อนาที)'
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($is_general) {
        // --- ส่งข้อความห้องติดต่อแอดมินทั่วไป ---
        if ($role === 'kitchen') {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'ห้องแชทติดต่อแอดมินสำหรับผู้ดูแลระบบเท่านั้น'], JSON_UNESCAPED_UNICODE);
            exit();
        }
        if ($role === 'customer') {
            $target_customer_id = $user_id;
        } else {
            $target_customer_id = intval($_POST['customer_id'] ?? 0);
            if ($target_customer_id <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'กรุณาระบุรหัสลูกค้า'], JSON_UNESCAPED_UNICODE);
                exit();
            }
        }

        try {
            $stmtInsert = $conn->prepare("
                INSERT INTO chat_messages (order_id, customer_id, sender_id, sender_role, message, created_at)
                VALUES (NULL, ?, ?, ?, ?, CURRENT_TIMESTAMP)
            ");
            $stmtInsert->execute([$target_customer_id, $user_id, $role, $message]);

            $_SESSION['chat_rate_timestamps'][] = $current_time;

            echo json_encode([
                'success'     => true,
                'chat_type'   => 'general',
                'customer_id' => $target_customer_id,
                'message'     => 'ส่งข้อความสำเร็จ'
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            error_log("api_chat send general error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'ไม่สามารถส่งข้อความได้: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit();

    } else {
        // --- ส่งข้อความแชทออเดอร์เดิม ---
        $access = verify_order_chat_access($conn, $order_id, $user_id, $role);
        if (isset($access['error'])) {
            http_response_code($access['code'] ?? 400);
            echo json_encode(['success' => false, 'message' => $access['error']], JSON_UNESCAPED_UNICODE);
            exit();
        }

        if ($access['is_closed']) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'การสนทนาสำหรับออเดอร์นี้สิ้นสุดแล้ว (ปิดระบบแชทเนื่องจากออเดอร์เสร็จสิ้นหรือยกเลิกเกิน 24 ชม.)'
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $order_customer_id = (int)$access['order']['user_id'];

        try {
            try {
                $stmtInsert = $conn->prepare("
                    INSERT INTO chat_messages (order_id, customer_id, sender_id, sender_role, message, created_at)
                    VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
                ");
                $stmtInsert->execute([$order_id, $order_customer_id, $user_id, $role, $message]);
            } catch (Exception $colEx) {
                // Fallback กรณีตารางยังไม่มีคอลัมน์ customer_id
                $stmtInsert = $conn->prepare("
                    INSERT INTO chat_messages (order_id, sender_id, sender_role, message, created_at)
                    VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
                ");
                $stmtInsert->execute([$order_id, $user_id, $role, $message]);
            }

            $_SESSION['chat_rate_timestamps'][] = $current_time;

            echo json_encode([
                'success'  => true,
                'chat_type'=> 'order',
                'order_id' => $order_id,
                'message'  => 'ส่งข้อความสำเร็จ'
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            error_log("api_chat send order error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'ไม่สามารถส่งข้อความได้: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }
}

// -------------------------------------------------------------
// 3. ดึงรายการกล่องข้อความสำหรับร้านค้า/แอดมิน (INBOX LIST - รวมทั้งแชทออเดอร์และแชททั่วไป)
// -------------------------------------------------------------
if ($action === 'inbox_list') {
    // จำกัดสิทธิ์เฉพาะ kitchen และ admin เท่านั้น (ความปลอดภัย 100%)
    if (!in_array($role, ['admin', 'kitchen'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $search = trim((string)($_GET['q'] ?? ''));
    $filter_type = trim((string)($_GET['type'] ?? 'all')); // 'all', 'order', 'general'

    // แยกแชทแม่ค้า (kitchen) กับแอดมิน (admin):
    // kitchen เห็นเฉพาะแชทตามออเดอร์เท่านั้น ไม่ปนกับแชทติดต่อแอดมิน
    if ($role === 'kitchen') {
        $filter_type = 'order';
    }

    try {
        $inbox_items = [];
        $total_order_chats = 0;
        $total_general_chats = 0;

        // 3.1 ดึงรายการแชทตามออเดอร์ (ORDER CHATS)
        if ($filter_type === 'all' || $filter_type === 'order') {
            $sqlOrder = "
                SELECT 
                    c.order_id,
                    o.user_id AS customer_id,
                    COALESCE(NULLIF(TRIM(o.customer_name), ''), NULLIF(TRIM(u.fullname), ''), u.phone, 'ลูกค้าทั่วไป') AS customer_name,
                    u.phone AS customer_phone,
                    u.profile_image,
                    o.status AS order_status,
                    MAX(c.created_at) AS last_message_at,
                    (
                        SELECT c2.message 
                        FROM chat_messages c2 
                        WHERE c2.order_id = c.order_id 
                        ORDER BY c2.id DESC LIMIT 1
                    ) AS last_message,
                    (
                        SELECT c3.sender_role 
                        FROM chat_messages c3 
                        WHERE c3.order_id = c.order_id 
                        ORDER BY c3.id DESC LIMIT 1
                    ) AS last_sender_role,
                    COUNT(CASE WHEN c.read_at IS NULL AND c.sender_role = 'customer' THEN 1 END) AS unread_count
                FROM chat_messages c
                JOIN orders o ON c.order_id = o.order_id
                LEFT JOIN users u ON o.user_id = u.user_id
                WHERE c.order_id IS NOT NULL
            ";
            $paramsOrder = [];

            if (!empty($search)) {
                $sqlOrder .= " AND (u.fullname ILIKE ? OR u.phone ILIKE ? OR o.customer_name ILIKE ? OR CAST(c.order_id AS TEXT) ILIKE ?)";
                $paramsOrder[] = "%$search%";
                $paramsOrder[] = "%$search%";
                $paramsOrder[] = "%$search%";
                $paramsOrder[] = "%$search%";
            }

            $sqlOrder .= " GROUP BY c.order_id, o.user_id, o.customer_name, u.fullname, u.phone, u.profile_image, o.status ORDER BY last_message_at DESC";

            $stmtOrder = $conn->prepare($sqlOrder);
            $stmtOrder->execute($paramsOrder);
            $orderRows = $stmtOrder->fetchAll(PDO::FETCH_ASSOC);

            foreach ($orderRows as $r) {
                $total_order_chats++;
                $time_ts = !empty($r['last_message_at']) ? strtotime($r['last_message_at']) : 0;
                $formatted_time = '';
                if ($time_ts > 0) {
                    $is_today = (date('Y-m-d', $time_ts) === date('Y-m-d'));
                    $formatted_time = $is_today ? date('H:i น.', $time_ts) : date('H:i d/m', $time_ts);
                }

                $inbox_items[] = [
                    'type'            => 'order',
                    'order_id'        => (int)$r['order_id'],
                    'order_status'    => $r['order_status'] ?? 'pending',
                    'customer_id'     => (int)($r['customer_id'] ?? 0),
                    'customer_name'   => $r['customer_name'],
                    'customer_phone'  => !empty($r['customer_phone']) ? $r['customer_phone'] : '-',
                    'profile_image'   => $r['profile_image'] ?? '',
                    'last_message'    => $r['last_message'] ?? '',
                    'last_sender_role'=> $r['last_sender_role'] ?? 'customer',
                    'unread_count'    => (int)$r['unread_count'],
                    'last_message_at' => $r['last_message_at'] ?? '',
                    'time_ts'         => $time_ts,
                    'time_formatted'  => $formatted_time
                ];
            }
        }

        // 3.2 ดึงรายการแชทติดต่อร้านทั่วไป (GENERAL CHATS)
        if ($filter_type === 'all' || $filter_type === 'general') {
            $sqlGen = "
                SELECT 
                    u.user_id AS customer_id,
                    u.fullname,
                    u.phone,
                    u.profile_image,
                    MAX(c.created_at) AS last_message_at,
                    (
                        SELECT c2.message 
                        FROM chat_messages c2 
                        WHERE c2.order_id IS NULL AND c2.customer_id = u.user_id 
                        ORDER BY c2.id DESC LIMIT 1
                    ) AS last_message,
                    (
                        SELECT c3.sender_role 
                        FROM chat_messages c3 
                        WHERE c3.order_id IS NULL AND c3.customer_id = u.user_id 
                        ORDER BY c3.id DESC LIMIT 1
                    ) AS last_sender_role,
                    COUNT(CASE WHEN c.read_at IS NULL AND c.sender_role = 'customer' THEN 1 END) AS unread_count
                FROM chat_messages c
                JOIN users u ON c.customer_id = u.user_id
                WHERE c.order_id IS NULL
            ";
            $paramsGen = [];

            if (!empty($search)) {
                $sqlGen .= " AND (u.fullname ILIKE ? OR u.phone ILIKE ?)";
                $paramsGen[] = "%$search%";
                $paramsGen[] = "%$search%";
            }

            $sqlGen .= " GROUP BY u.user_id, u.fullname, u.phone, u.profile_image ORDER BY last_message_at DESC";

            $stmtGen = $conn->prepare($sqlGen);
            $stmtGen->execute($paramsGen);
            $genRows = $stmtGen->fetchAll(PDO::FETCH_ASSOC);

            foreach ($genRows as $r) {
                $total_general_chats++;
                $time_ts = !empty($r['last_message_at']) ? strtotime($r['last_message_at']) : 0;
                $formatted_time = '';
                if ($time_ts > 0) {
                    $is_today = (date('Y-m-d', $time_ts) === date('Y-m-d'));
                    $formatted_time = $is_today ? date('H:i น.', $time_ts) : date('H:i d/m', $time_ts);
                }

                $inbox_items[] = [
                    'type'            => 'general',
                    'order_id'        => null,
                    'order_status'    => null,
                    'customer_id'     => (int)$r['customer_id'],
                    'customer_name'   => !empty($r['fullname']) ? $r['fullname'] : 'ลูกค้า #' . $r['customer_id'],
                    'customer_phone'  => !empty($r['phone']) ? $r['phone'] : '-',
                    'profile_image'   => $r['profile_image'] ?? '',
                    'last_message'    => $r['last_message'] ?? '',
                    'last_sender_role'=> $r['last_sender_role'] ?? 'customer',
                    'unread_count'    => (int)$r['unread_count'],
                    'last_message_at' => $r['last_message_at'] ?? '',
                    'time_ts'         => $time_ts,
                    'time_formatted'  => $formatted_time
                ];
            }
        }

        // เรียงลำดับรายการแชททั้งหมดตามเวลาข้อความล่าสุด (จากใหม่ไปเก่า)
        usort($inbox_items, function ($a, $b) {
            return ($b['time_ts'] <=> $a['time_ts']);
        });

        echo json_encode([
            'success' => true,
            'filter'  => $filter_type,
            'counts'  => [
                'all'     => count($inbox_items),
                'order'   => $total_order_chats,
                'general' => $total_general_chats
            ],
            'inbox'   => $inbox_items
        ], JSON_UNESCAPED_UNICODE);

    } catch (Exception $e) {
        error_log("api_chat inbox_list error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการโหลดกล่องข้อความ'], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

// -------------------------------------------------------------
// 4. สรุปจำนวนข้อความที่ยังไม่ได้อ่าน (UNREAD SUMMARY)
// -------------------------------------------------------------
if ($action === 'unread_summary') {
    try {
        $unread_map = [];
        $general_unread = 0;

        if ($role === 'customer') {
            // นับข้อความออเดอร์ที่ยังไม่อ่าน
            $stmt = $conn->prepare("
                SELECT c.order_id, COUNT(*) AS unread_count
                FROM chat_messages c
                JOIN orders o ON c.order_id = o.order_id
                WHERE o.user_id = ?
                  AND c.order_id IS NOT NULL
                  AND c.read_at IS NULL
                  AND c.sender_role IN ('admin', 'kitchen')
                GROUP BY c.order_id
            ");
            $stmt->execute([$user_id]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $unread_map[(string)$r['order_id']] = (int)$r['unread_count'];
            }

            // นับข้อความติดต่อร้านทั่วไปที่ยังไม่ได้อ่าน
            $stmtGen = $conn->prepare("
                SELECT COUNT(*) FROM chat_messages
                WHERE order_id IS NULL
                  AND customer_id = ?
                  AND read_at IS NULL
                  AND sender_role IN ('admin', 'kitchen')
            ");
            $stmtGen->execute([$user_id]);
            $general_unread = (int)$stmtGen->fetchColumn();

            // ดึงข้อความล่าสุดที่ยังไม่ได้อ่านที่ส่งมาจาก admin/kitchen (ทั้งออเดอร์และติดต่อร้าน)
            $stmtLatest = $conn->prepare("
                SELECT c.id, c.order_id, c.customer_id, c.sender_role, c.message, c.created_at, u.fullname AS sender_name
                FROM chat_messages c
                LEFT JOIN users u ON c.sender_id = u.user_id
                LEFT JOIN orders o ON c.order_id = o.order_id
                WHERE c.read_at IS NULL
                  AND c.sender_role IN ('admin', 'kitchen')
                  AND (
                      (c.order_id IS NOT NULL AND o.user_id = ?)
                      OR
                      (c.order_id IS NULL AND c.customer_id = ?)
                  )
                ORDER BY c.id DESC
                LIMIT 1
            ");
            $stmtLatest->execute([$user_id, $user_id]);
            $latest_msg_row = $stmtLatest->fetch(PDO::FETCH_ASSOC);

        } elseif ($role === 'kitchen') {
            // แม่ค้า (kitchen): นับเฉพาะข้อความออเดอร์เท่านั้น (ไม่นับแชทติดต่อแอดมิน)
            $stmt = $conn->query("
                SELECT c.order_id, COUNT(*) AS unread_count
                FROM chat_messages c
                WHERE c.order_id IS NOT NULL
                  AND c.read_at IS NULL
                  AND c.sender_role = 'customer'
                GROUP BY c.order_id
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $unread_map[(string)$r['order_id']] = (int)$r['unread_count'];
            }

            $general_unread = 0;

            $stmtLatest = $conn->query("
                SELECT c.id, c.order_id, c.customer_id, c.sender_role, c.message, c.created_at, u.fullname AS sender_name
                FROM chat_messages c
                LEFT JOIN users u ON c.sender_id = u.user_id
                WHERE c.order_id IS NOT NULL
                  AND c.read_at IS NULL
                  AND c.sender_role = 'customer'
                ORDER BY c.id DESC
                LIMIT 1
            ");
            $latest_msg_row = $stmtLatest->fetch(PDO::FETCH_ASSOC);

        } else {
            // แอดมิน (admin): นับข้อความห้องติดต่อแอดมินเป็นหลัก และนับออเดอร์แยกด้วย
            $stmt = $conn->query("
                SELECT c.order_id, COUNT(*) AS unread_count
                FROM chat_messages c
                WHERE c.order_id IS NOT NULL
                  AND c.read_at IS NULL
                  AND c.sender_role = 'customer'
                GROUP BY c.order_id
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $unread_map[(string)$r['order_id']] = (int)$r['unread_count'];
            }

            // แอดมิน: นับข้อความห้องติดต่อแอดมินรวมทั้งหมด
            $stmtGen = $conn->query("
                SELECT COUNT(*) FROM chat_messages
                WHERE order_id IS NULL
                  AND read_at IS NULL
                  AND sender_role = 'customer'
            ");
            $general_unread = (int)$stmtGen->fetchColumn();

            // แอดมิน: ดึงข้อความล่าสุดที่ยังไม่ได้อ่าน (เน้นห้องติดต่อแอดมินก่อน)
            $stmtLatest = $conn->query("
                SELECT c.id, c.order_id, c.customer_id, c.sender_role, c.message, c.created_at, u.fullname AS sender_name
                FROM chat_messages c
                LEFT JOIN users u ON c.sender_id = u.user_id
                WHERE c.order_id IS NULL
                  AND c.read_at IS NULL
                  AND c.sender_role = 'customer'
                ORDER BY c.id DESC
                LIMIT 1
            ");
            $latest_msg_row = $stmtLatest->fetch(PDO::FETCH_ASSOC);
        }

        $latest_message = null;
        if (!empty($latest_msg_row)) {
            $sender_display = 'ลูกค้า';
            if ($latest_msg_row['sender_role'] === 'admin') {
                $sender_display = 'แอดมิน TwoFood';
            } elseif ($latest_msg_row['sender_role'] === 'kitchen') {
                $sender_display = 'ห้องครัว / ร้านค้า';
            } elseif (!empty($latest_msg_row['sender_name'])) {
                $sender_display = $latest_msg_row['sender_name'];
            }

            $is_gen = empty($latest_msg_row['order_id']);
            $latest_message = [
                'id'          => (int)$latest_msg_row['id'],
                'chat_type'   => $is_gen ? 'general' : 'order',
                'order_id'    => !empty($latest_msg_row['order_id']) ? (int)$latest_msg_row['order_id'] : null,
                'customer_id' => !empty($latest_msg_row['customer_id']) ? (int)$latest_msg_row['customer_id'] : null,
                'sender_name' => $sender_display,
                'sender_role' => $latest_msg_row['sender_role'],
                'message'     => mb_substr($latest_msg_row['message'], 0, 60, 'UTF-8'),
                'created_at'  => $latest_msg_row['created_at']
            ];
        }

        $total_unread = array_sum($unread_map) + $general_unread;

        echo json_encode([
            'success'        => true,
            'unread'         => $unread_map,
            'general_unread' => $general_unread,
            'total_unread'   => $total_unread,
            'latest_message' => $latest_message
        ], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        error_log("api_chat unread_summary error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'unread' => [], 'general_unread' => 0], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

// กรณี action ไม่ตรง
http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid action parameter'], JSON_UNESCAPED_UNICODE);
exit();
