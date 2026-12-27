<?php
require_once __DIR__ . '/auth_check.php';
require_kitchen_or_admin();
require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/store_status.php';

$store_status_info = get_store_status($conn);
$is_store_open = (bool)$store_status_info['is_open'];

// --- AJAX Get Today Foods List Handler (ดึงรายการอาหารอัปเดตล่าสุดสำหรับ Modal) ---
if (isset($_GET['ajax_get_today_foods']) || isset($_POST['ajax_get_today_foods'])) {
    header('Content-Type: application/json');
    try {
        $stmt = $conn->query("SELECT * FROM foods WHERE (is_available = 1 OR is_available IS NULL) ORDER BY category ASC, food_id DESC");
        $foods = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['success' => true, 'foods' => $foods]);
    } catch (Exception $e) {
        error_log("ajax_get_today_foods error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการโหลดรายการอาหาร']);
    }
    exit();
}

// --- AJAX Toggle Food Availability Handler (เปิด/ปิดเมนูประจำวัน) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_toggle_food_availability'])) {
    csrf_verify();
    header('Content-Type: application/json');
    $food_id = intval($_POST['food_id'] ?? 0);
    $is_available = intval($_POST['is_available'] ?? 0);

    if ($food_id > 0) {
        try {
            $stmt = $conn->prepare("UPDATE foods SET is_available = ? WHERE food_id = ?");
            $stmt->execute([$is_available, $food_id]);
            echo json_encode(['success' => true, 'food_id' => $food_id, 'is_available' => $is_available]);
        } catch (Exception $e) {
            error_log("ajax_toggle_food_availability error: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการเปลี่ยนสถานะเมนู']);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
    }
    exit();
}

// --- AJAX Update Status Handler (เปลี่ยนสถานะออเดอร์) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_update_status'])) {
    csrf_verify();
    header('Content-Type: application/json');
    $order_id   = intval($_POST['order_id'] ?? 0);
    $new_status = trim($_POST['status'] ?? '');

    $allowed = ['pending', 'cooking', 'completed', 'cancelled'];
    if ($order_id > 0 && in_array($new_status, $allowed)) {
        try {
            $stmt = $conn->prepare("UPDATE orders SET status = ? WHERE order_id = ?");
            $stmt->execute([$new_status, $order_id]);
            echo json_encode(['success' => true, 'order_id' => $order_id, 'status' => $new_status]);
        } catch (Exception $e) {
            error_log("ajax_update_status error: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการเปลี่ยนสถานะออเดอร์']);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
    }
    exit();
}

// --- Traditional POST Update Status Handler ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    csrf_verify();
    $order_id   = intval($_POST['order_id'] ?? 0);
    $new_status = trim($_POST['status'] ?? '');
    $allowed_statuses = ['pending', 'cooking', 'completed', 'cancelled'];

    if ($order_id > 0 && in_array($new_status, $allowed_statuses, true)) {
        $stmt = $conn->prepare("UPDATE orders SET status = ? WHERE order_id = ?");
        $stmt->execute([$new_status, $order_id]);
    }

    $redirect_tab = $_POST['current_tab'] ?? 'pending';
    $redirect_sort = $_POST['current_sort'] ?? 'pickup';
    header("Location: admin_orders.php?tab=" . urlencode($redirect_tab) . "&sort=" . urlencode($redirect_sort) . "&filter_date=" . urlencode($_POST['filter_date'] ?? 'all') . "&custom_date=" . urlencode($_POST['custom_date'] ?? ''));
    exit();
}

// --- Tab filter handling ---
$current_tab = strtolower(trim($_GET['tab'] ?? 'active'));
$allowed_tabs = ['active', 'pending', 'cooking', 'completed', 'cancelled', 'all'];
if (!in_array($current_tab, $allowed_tabs)) {
    $current_tab = 'active';
}

// --- Sort mode handling (ค่าเริ่มต้นเรียงตามเวลาสั่งซื้อ: เก่าก่อน เพื่อป้องกันออเดอร์ตกหล่น) ---
$explicit_sort = isset($_GET['sort']);
$current_sort = strtolower(trim($_GET['sort'] ?? 'order'));
if (!in_array($current_sort, ['order', 'pickup', 'newest'], true)) {
    $current_sort = 'order';
}

$order_by_sql = "o.created_at ASC, o.order_id ASC";
if ($current_sort === 'pickup') {
    $order_by_sql = "o.pickup_time ASC NULLS LAST, o.created_at ASC, o.order_id ASC";
} elseif ($current_sort === 'newest' || (!$explicit_sort && in_array($current_tab, ['completed', 'cancelled', 'all'], true))) {
    $order_by_sql = "o.created_at DESC, o.order_id DESC";
}

$where_clause = "";
if ($current_tab === 'active') {
    $where_clause = "WHERE o.status IS NULL OR LOWER(o.status) NOT IN ('completed', 'cancelled', 'finished', 'done', 'เสร็จแล้ว')";
} elseif ($current_tab === 'pending') {
    $where_clause = "WHERE o.status IS NULL OR LOWER(o.status) IN ('pending', 'paid', 'รอดำเนินการ')";
} elseif ($current_tab === 'cooking') {
    $where_clause = "WHERE LOWER(o.status) IN ('cooking', 'กำลังทำ')";
} elseif ($current_tab === 'completed') {
    $where_clause = "WHERE LOWER(o.status) IN ('completed', 'finished', 'done', 'เสร็จแล้ว')";
} elseif ($current_tab === 'cancelled') {
    $where_clause = "WHERE LOWER(o.status) IN ('cancelled', 'ยกเลิก')";
} elseif ($current_tab === 'all') {
    $where_clause = ""; // ดูทั้งหมดทุกสถานะ
}

// --- Query ดึงออเดอร์ตามแท็บที่เลือก ---
$sql_orders = "SELECT 
    o.order_id,
    o.status,
    o.pickup_time,
    o.slip_image,
    o.created_at,
    o.total_amount,
    o.total_price AS order_total_price,
    COALESCE(o.delivery_type, 'pickup') AS delivery_type,
    o.delivery_lat,
    o.delivery_lng,
    o.delivery_note,
    o.delivery_phone,
    u.phone AS user_phone,
    COALESCE(o.delivery_fee, 0) AS delivery_fee,
    CASE 
        WHEN o.customer_name IS NOT NULL AND o.customer_name != '' THEN o.customer_name
        WHEN u.fullname IS NOT NULL AND u.fullname != '' THEN u.fullname
        ELSE 'ลูกค้าทั่วไป'
    END AS display_name,
    COALESCE(o.total_amount, o.total_price, SUM(od.quantity * od.price)) AS total_price
FROM orders o
LEFT JOIN users u ON o.user_id = u.user_id
LEFT JOIN order_details od ON o.order_id = od.order_id
$where_clause
GROUP BY o.order_id, o.status, o.pickup_time, o.slip_image, o.created_at, o.total_amount, o.total_price, o.customer_name, u.fullname, u.phone, o.delivery_type, o.delivery_lat, o.delivery_lng, o.delivery_note, o.delivery_phone, o.delivery_fee
ORDER BY $order_by_sql";

try {
    $stmt_orders = $conn->query($sql_orders);
    $orders_active = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("admin_orders sql_orders fallback: " . $e->getMessage());
    // Fallback กรณีที่ยังไม่ได้รัน SQL migration สำหรับคอลัมน์ delivery
    try {
        $sql_fallback = "SELECT 
            o.order_id,
            o.status,
            o.pickup_time,
            o.slip_image,
            o.created_at,
            o.total_amount,
            o.total_price AS order_total_price,
            'pickup' AS delivery_type,
            NULL AS delivery_lat,
            NULL AS delivery_lng,
            NULL AS delivery_note,
            NULL AS delivery_phone,
            u.phone AS user_phone,
            0 AS delivery_fee,
            CASE 
                WHEN o.customer_name IS NOT NULL AND o.customer_name != '' THEN o.customer_name
                WHEN u.fullname IS NOT NULL AND u.fullname != '' THEN u.fullname
                ELSE 'ลูกค้าทั่วไป'
            END AS display_name,
            COALESCE(o.total_amount, o.total_price, SUM(od.quantity * od.price)) AS total_price
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.user_id
        LEFT JOIN order_details od ON o.order_id = od.order_id
        $where_clause
        GROUP BY o.order_id, o.status, o.pickup_time, o.slip_image, o.created_at, o.total_amount, o.total_price, o.customer_name, u.fullname, u.phone
        ORDER BY $order_by_sql";
        $stmt_orders = $conn->query($sql_fallback);
        $orders_active = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e2) {
        $orders_active = [];
    }
}

// ดึงรายการอาหารและ Add-ons สำหรับออเดอร์ทั้งหมดที่โหลดมา (ดึงรายเมนูจริงจาก order_details + foods)
$order_items_map = [];
$order_addons_map = [];
if (!empty($orders_active)) {
    $order_ids_list = array_values(array_unique(array_filter(array_map('intval', array_column($orders_active, 'order_id')))));
    if (!empty($order_ids_list)) {
        $p_order_ids = implode(',', array_fill(0, count($order_ids_list), '?'));
        try {
            $stmt_items = $conn->prepare("
                SELECT od.id, od.order_id, od.food_id, od.quantity, od.price,
                       f.food_name, f.image AS food_image
                FROM order_details od
                LEFT JOIN foods f ON od.food_id = f.food_id
                WHERE od.order_id IN ($p_order_ids)
                ORDER BY od.id ASC
            ");
            $stmt_items->execute($order_ids_list);
            foreach ($stmt_items->fetchAll(PDO::FETCH_ASSOC) as $item_row) {
                $oid = (int)$item_row['order_id'];
                $order_items_map[$oid][] = $item_row;
            }
        } catch (Exception $e) {
            error_log("admin_orders fetch items error: " . $e->getMessage());
        }

        try {
            $stmt_ad_orders = $conn->prepare("
                SELECT order_id, food_id, addon_name, addon_price, qty 
                FROM order_item_addons 
                WHERE order_id IN ($p_order_ids)
                ORDER BY id ASC
            ");
            $stmt_ad_orders->execute($order_ids_list);
            $fetched_ad = $stmt_ad_orders->fetchAll(PDO::FETCH_ASSOC);
            foreach ($fetched_ad as $ad_row) {
                $oid = (int)$ad_row['order_id'];
                $fid = (int)$ad_row['food_id'];
                $order_addons_map[$oid][$fid][] = $ad_row['addon_name'];
            }
        } catch (Exception $e) {}
    }
}

// นับจำนวนของแต่ละสถานะเพื่อแสดงบนแท็บ
$count_pending = 0;
$count_cooking = 0;
$count_completed = 0;
$count_cancelled = 0;
$count_all = 0;

try {
    $stmt_counts = $conn->query("
        SELECT 
            COUNT(CASE WHEN status IS NULL OR LOWER(status) IN ('pending', 'paid', 'รอดำเนินการ') THEN 1 END) AS count_pending,
            COUNT(CASE WHEN LOWER(status) IN ('cooking', 'กำลังทำ') THEN 1 END) AS count_cooking,
            COUNT(CASE WHEN LOWER(status) IN ('completed', 'finished', 'done', 'เสร็จแล้ว') THEN 1 END) AS count_completed,
            COUNT(CASE WHEN LOWER(status) IN ('cancelled', 'ยกเลิก') THEN 1 END) AS count_cancelled,
            COUNT(*) AS count_all
        FROM orders
    ");
    if ($counts_row = $stmt_counts->fetch(PDO::FETCH_ASSOC)) {
        $count_pending   = (int)$counts_row['count_pending'];
        $count_cooking   = (int)$counts_row['count_cooking'];
        $count_completed = (int)$counts_row['count_completed'];
        $count_cancelled = (int)$counts_row['count_cancelled'];
        $count_all       = (int)$counts_row['count_all'];
    }
} catch (Exception $e) {}

$count_active = $count_pending + $count_cooking;
$count_done   = $count_completed;

// ดึงรายการอาหารสำหรับ Modal ติ๊กเลือกเมนูเปิดขายประจำวัน (เฉพาะเมนูที่ไม่ได้ถูกปิดซ่อนใน admin_foods)
try {
    $stmt_foods_list = $conn->query("SELECT * FROM foods WHERE is_available = 1 ORDER BY category ASC, food_id DESC");
    $all_foods_list = $stmt_foods_list->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $all_foods_list = [];
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title>📋 ระบบจัดการออเดอร์ห้องครัว - TwoFood</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/chat.css">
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
        :root {
            --pending-color: #f59e0b;
            --cooking-color: #3b82f6;
            --completed-color: #10b981;
            --cancelled-color: #ef4444;
        }

        body {
            font-family: 'Prompt', sans-serif;
            background: #f1f5f9;
        }
        /* --- Desktop Unified Navbar & Sidebar --- */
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
        .adm-d-search-input { width: 100%; background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.3); border-radius: 999px; padding: 99px 16px 9px 44px; padding: 9px 16px 9px 44px; color: #FFFFFF; font-size: 0.9rem; outline: none; transition: all 0.2s ease; }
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
        .adm-d-profile-dropdown::after { display: none !important; }
        .adm-d-avatar { width: 36px; height: 36px; border-radius: 50%; background: #FCD34D; color: #1E1B4B; font-weight: 800; display: flex; align-items: center; justify-content: center; font-size: 1rem; box-shadow: 0 2px 8px rgba(0,0,0,0.15); }
        .adm-d-user-info { display: flex; flex-direction: column; }
        .adm-d-user-name { font-size: 0.88rem; font-weight: 700; color: #FFFFFF; line-height: 1.2; }
        .adm-d-user-role { font-size: 0.72rem; color: rgba(255,255,255,0.8); font-weight: 400; }
        .adm-d-drop-icon { color: rgba(255,255,255,0.8); font-size: 0.8rem; }
        .adm-d-layout { display: flex; flex: 1; min-height: calc(100vh - 72px); }
        .adm-d-sidebar { width: 260px; background: #FFFFFF; border-right: 1px solid #EDE9FE; display: flex; flex-direction: column; justify-content: space-between; padding: 24px 16px; box-shadow: 4px 0 20px rgba(108,43,217,0.03); flex-shrink: 0; }
        .adm-d-sidebar-menu { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
        .adm-d-menu-item a { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px; text-decoration: none; color: #64748B; font-size: 0.95rem; font-weight: 500; transition: all 0.2s ease; }
        .adm-d-menu-item a i { font-size: 1.2rem; width: 24px; text-align: center; color: #94A3B8; transition: color 0.2s ease; }
        .adm-d-menu-item a:hover { background: #F5F3FF; color: #7C3AED; }
        .adm-d-menu-item a:hover i { color: #7C3AED; }
        .adm-d-menu-item.active a { background: #F3E8FF; color: #7C3AED; font-weight: 700; }
        .adm-d-menu-item.active a i { color: #7C3AED; }
        .adm-d-menu-badge { margin-left: auto; background: #EF4444; color: #FFFFFF; font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
        .adm-d-main-wrapper { flex: 1; display: flex; flex-direction: column; min-width: 0; background: #F5F3FF; }
        .adm-d-main-content { padding: 28px 32px; flex: 1; }

        /* ===== TOP BAR (KITCHEN STANDALONE) ===== */
        .orders-topbar {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            padding: 14px 0;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: 0 2px 20px rgba(0,0,0,.35);
        }
        .orders-topbar .brand {
            font-size: 1.4rem;
            font-weight: 800;
            color: #fff;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .orders-topbar .brand .badge-tag {
            background: #ef4444;
            color: #fff;
            font-size: .75rem;
            padding: 3px 10px;
            border-radius: 999px;
            font-weight: 700;
        }

        /* ===== SUMMARY STRIP ===== */
        .summary-strip {
            background: #fff;
            border-bottom: 1px solid #e2e8f0;
            padding: 12px 0;
        }
        .summary-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 6px 16px;
        }
        .summary-icon {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
        }
        .summary-icon.amber  { background: #fef3c7; color: #d97706; }
        .summary-icon.blue   { background: #dbeafe; color: #2563eb; }
        .summary-icon.green  { background: #d1fae5; color: #059669; }
        .summary-icon.purple { background: #ede9fe; color: #7c3aed; }

        /* ===== STATUS TABS ===== */
        .status-tabs-wrap {
            background: #fff;
            border-bottom: 2px solid #e2e8f0;
            padding: 0 24px;
        }
        .status-tab-btn {
            position: relative;
            padding: 16px 24px;
            font-size: 1rem;
            font-weight: 700;
            font-family: 'Prompt', sans-serif;
            border: none;
            background: none;
            color: #64748b;
            cursor: pointer;
            transition: all .2s;
            border-bottom: 3px solid transparent;
            margin-bottom: -2px;
        }
        .status-tab-btn:hover { color: #1e293b; }
        .status-tab-btn.active-pending { color: #d97706; border-bottom-color: #f59e0b; }
        .status-tab-btn.active-cooking { color: #2563eb; border-bottom-color: #3b82f6; }
        .status-tab-btn.active-done    { color: #059669; border-bottom-color: #10b981; }
        .status-tab-btn.active-all     { color: #475569; border-bottom-color: #475569; }

        .tab-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 24px;
            height: 24px;
            border-radius: 999px;
            font-size: .8rem;
            font-weight: 800;
            padding: 0 8px;
            margin-left: 6px;
        }
        .tab-badge.pending   { background: #fef3c7; color: #d97706; }
        .tab-badge.cooking   { background: #dbeafe; color: #2563eb; }
        .tab-badge.done      { background: #d1fae5; color: #059669; }
        .tab-badge.all       { background: #f1f5f9; color: #475569; }

        /* ===== ORDER ROW CARD (เรียงลงมา 1 แถวต่อ 1 ออเดอร์) ===== */
        .order-row-card {
            background: #fff;
            border-radius: 18px;
            border: 2px solid #e2e8f0;
            box-shadow: 0 4px 16px rgba(0,0,0,.04);
            margin-bottom: 16px;
            overflow: hidden;
            transition: all .2s ease;
        }
        .order-row-card:hover {
            box-shadow: 0 8px 24px rgba(0,0,0,.08);
            border-color: #cbd5e1;
        }

        .order-row-card.status-pending   { border-left: 8px solid #f59e0b; }
        .order-row-card.status-cooking   { border-left: 8px solid #3b82f6; }
        .order-row-card.status-completed { border-left: 8px solid #10b981; }
        .order-row-card.status-cancelled { border-left: 8px solid #ef4444; opacity: .75; }

        .order-header-strip {
            padding: 12px 20px;
            background: #f8fafc;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
        }

        .order-id-badge {
            font-size: 1.15rem;
            font-weight: 800;
            color: #0f172a;
        }
        .customer-pill {
            background: #fff;
            border: 1px solid #cbd5e1;
            padding: 4px 12px;
            border-radius: 999px;
            font-size: .88rem;
            font-weight: 700;
            color: #334155;
        }
        .time-badge {
            font-size: .82rem;
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 999px;
            padding: 4px 12px;
            font-weight: 600;
            color: #64748b;
        }
        .time-badge.pickup {
            background: #fef3c7;
            border-color: #fde68a;
            color: #92400e;
            font-weight: 700;
        }

        .order-body-content {
            padding: 18px 20px;
        }

        /* Food List Box */
        .food-items-summary {
            font-size: 1.05rem;
            font-weight: 600;
            color: #1e293b;
            line-height: 1.6;
        }
        .food-tag {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #f1f5f9;
            border: 1px solid #e2e8f0;
            padding: 4px 12px;
            border-radius: 10px;
            margin-right: 6px;
            margin-bottom: 6px;
            font-size: .95rem;
        }
        .food-tag .qty {
            background: #ef4444;
            color: #fff;
            font-weight: 800;
            border-radius: 999px;
            padding: 1px 8px;
            font-size: .82rem;
        }

        /* ===== QUICK STATUS TICKER (การติ๊กสถานะแบบง่ายๆ) ===== */
        .status-ticker-group {
            display: inline-flex;
            background: #f1f5f9;
            padding: 4px;
            border-radius: 14px;
            gap: 4px;
            border: 1px solid #e2e8f0;
        }

        .status-tick-btn {
            border: none;
            background: none;
            padding: 8px 16px;
            border-radius: 10px;
            font-size: .88rem;
            font-weight: 700;
            color: #64748b;
            cursor: pointer;
            transition: all .2s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .status-tick-btn:hover {
            background: rgba(255,255,255,.7);
            color: #1e293b;
        }

        .status-tick-btn.active-pending {
            background: #f59e0b;
            color: #fff;
            box-shadow: 0 2px 8px rgba(245,158,11,.4);
        }
        .status-tick-btn.active-cooking {
            background: #3b82f6;
            color: #fff;
            box-shadow: 0 2px 8px rgba(59,130,246,.4);
        }
        .status-tick-btn.active-completed {
            background: #10b981;
            color: #fff;
            box-shadow: 0 2px 8px rgba(16,185,129,.4);
        }
        .status-tick-btn.active-cancelled {
            background: #ef4444;
            color: #fff;
            box-shadow: 0 2px 8px rgba(239,68,68,.4);
        }

        .slip-preview-btn {
            border: none;
            background: none;
            padding: 0;
            cursor: pointer;
        }
        .slip-preview-img {
            width: 50px;
            height: 50px;
            object-fit: cover;
            border-radius: 10px;
            border: 2px solid #cbd5e1;
            transition: transform .2s;
        }
        .slip-preview-img:hover {
            transform: scale(1.15);
        }

        .refresh-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #10b981;
            animation: blink 1.8s infinite;
            display: inline-block;
        }
        @keyframes blink {
            0%, 100% { opacity: 1; }
            50% { opacity: .3; }
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            background: #fff;
            border-radius: 20px;
            border: 2px dashed #cbd5e1;
        }
        .empty-icon {
            font-size: 4rem;
            margin-bottom: 10px;
        }

        /* ============================================================
           DESKTOP-ONLY THEME (>= 768px) — TWOFOOD PURPLE / LAVENDER
           ============================================================ */
        @media (min-width: 768px) {
            body {
                background-color: #f3effe !important;
                position: relative;
            }

            body::before {
                content: '';
                position: fixed;
                bottom: -60px;
                left: -60px;
                width: 380px;
                height: 380px;
                background: radial-gradient(circle, rgba(167, 139, 250, 0.35) 0%, rgba(221, 214, 254, 0.15) 60%, transparent 80%);
                border-radius: 50%;
                pointer-events: none;
                z-index: 0;
            }

            body::after {
                content: '';
                position: fixed;
                bottom: -80px;
                right: -80px;
                width: 450px;
                height: 450px;
                background: radial-gradient(circle, rgba(139, 92, 246, 0.3) 0%, rgba(196, 181, 253, 0.12) 60%, transparent 80%);
                border-radius: 50%;
                pointer-events: none;
                z-index: 0;
            }

            .orders-topbar {
                z-index: 1000 !important;
            }
            .container {
                position: relative;
                z-index: 1;
            }

            /* Header Topbar Gradient */
            .orders-topbar {
                background: linear-gradient(135deg, #3b0764 0%, #5b21b6 45%, #7c3aed 100%) !important;
                box-shadow: 0 4px 25px rgba(91, 33, 182, 0.3) !important;
                padding: 14px 0;
            }

            .orders-topbar .brand {
                color: #ffffff !important;
                font-weight: 800;
            }

            .orders-topbar .brand .badge-tag {
                background: linear-gradient(135deg, #ef4444 0%, #ec4899 100%) !important;
                color: #ffffff !important;
                box-shadow: 0 2px 8px rgba(239, 68, 68, 0.4);
                padding: 4px 12px;
                font-size: 0.75rem;
                border-radius: 999px;
            }

            /* Topbar Buttons */
            .orders-topbar .btn-outline-success {
                background: rgba(16, 185, 129, 0.2) !important;
                border: 1.5px solid rgba(16, 185, 129, 0.6) !important;
                color: #ffffff !important;
                backdrop-filter: blur(4px);
                transition: all 0.2s ease;
            }
            .orders-topbar .btn-outline-success:hover {
                background: rgba(16, 185, 129, 0.4) !important;
                border-color: #10b981 !important;
                transform: translateY(-1px);
            }

            .orders-topbar .btn-warning {
                background: linear-gradient(135deg, #f59e0b 0%, #fbbf24 100%) !important;
                border: none !important;
                color: #1e1b4b !important;
                font-weight: 700 !important;
                box-shadow: 0 3px 12px rgba(245, 158, 11, 0.35) !important;
                transition: all 0.2s ease;
            }
            .orders-topbar .btn-warning:hover {
                background: linear-gradient(135deg, #d97706 0%, #f59e0b 100%) !important;
                color: #ffffff !important;
                transform: translateY(-1px);
            }

            .orders-topbar .btn-outline-warning {
                background: rgba(255, 255, 255, 0.15) !important;
                border: 1.5px solid rgba(255, 255, 255, 0.3) !important;
                color: #ffffff !important;
                backdrop-filter: blur(4px);
                transition: all 0.2s ease;
            }
            .orders-topbar .btn-outline-warning:hover {
                background: rgba(255, 255, 255, 0.28) !important;
                border-color: rgba(255, 255, 255, 0.6) !important;
                transform: translateY(-1px);
            }

            .orders-topbar .btn-outline-light {
                background: rgba(255, 255, 255, 0.12) !important;
                border: 1.5px solid rgba(255, 255, 255, 0.25) !important;
                color: #ffffff !important;
                backdrop-filter: blur(4px);
                transition: all 0.2s ease;
            }
            .orders-topbar .btn-outline-light:hover {
                background: rgba(239, 68, 68, 0.85) !important;
                border-color: #ef4444 !important;
                color: #ffffff !important;
                transform: translateY(-1px);
            }

            /* Order Cards */
            .order-row-card {
                background: #ffffff !important;
                border-radius: 22px !important;
                border: 2px solid #ede9fe !important;
                box-shadow: 0 10px 28px rgba(109, 40, 217, 0.07), 0 2px 6px rgba(0, 0, 0, 0.02) !important;
                margin-bottom: 20px !important;
                overflow: hidden;
                transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1) !important;
            }
            .order-row-card:hover {
                box-shadow: 0 14px 36px rgba(109, 40, 217, 0.13) !important;
                border-color: #ddd6fe !important;
                transform: translateY(-2px);
            }

            .order-row-card.status-pending { border-left: 8px solid #7c3aed !important; }
            .order-row-card.status-cooking { border-left: 8px solid #3b82f6 !important; }
            .order-row-card.status-completed { border-left: 8px solid #10b981 !important; }
            .order-row-card.status-cancelled { border-left: 8px solid #ef4444 !important; }

            /* Header Strip inside Card */
            .order-header-strip {
                background: #faf8ff !important;
                border-bottom: 1px solid #f3e8ff !important;
                padding: 14px 22px !important;
            }

            .order-id-badge {
                color: #5b21b6 !important;
                font-size: 1.25rem !important;
                font-weight: 800 !important;
            }

            .customer-pill {
                background: #ede9fe !important;
                border: 1px solid #ddd6fe !important;
                color: #5b21b6 !important;
                font-weight: 700 !important;
                padding: 5px 14px !important;
                border-radius: 999px !important;
            }

            .time-badge {
                background: #ede9fe !important;
                border: 1px solid #ddd6fe !important;
                color: #6d28d9 !important;
                font-weight: 600 !important;
                padding: 5px 14px !important;
                border-radius: 999px !important;
            }
            .time-badge.pickup {
                background: #fef3c7 !important;
                border-color: #fde68a !important;
                color: #b45309 !important;
                font-weight: 700 !important;
            }

            .order-body-content {
                padding: 20px 22px !important;
            }

            /* Food Tags */
            .food-tag {
                background: #f3e8ff !important;
                border: 1px solid #e9d5ff !important;
                color: #5b21b6 !important;
                font-weight: 700 !important;
                padding: 6px 14px !important;
                border-radius: 12px !important;
                margin-right: 8px !important;
                margin-bottom: 8px !important;
                font-size: 0.98rem !important;
                display: inline-flex;
                align-items: center;
                gap: 8px;
            }

            .food-tag .qty {
                background: linear-gradient(135deg, #ec4899, #ef4444) !important;
                color: #ffffff !important;
                font-weight: 800 !important;
                border-radius: 999px !important;
                padding: 2px 9px !important;
                font-size: 0.82rem !important;
            }

            /* Price */
            .order-header-strip .text-danger {
                color: #6d28d9 !important;
                font-size: 1.25rem !important;
                font-weight: 800 !important;
            }

            /* Quick Status Ticker Group */
            .status-ticker-group {
                background: #f4f0ff !important;
                border: 1.5px solid #e9d5ff !important;
                border-radius: 16px !important;
                padding: 5px !important;
                gap: 6px !important;
            }

            .status-tick-btn {
                padding: 9px 18px !important;
                border-radius: 12px !important;
                font-size: 0.9rem !important;
                font-weight: 700 !important;
                color: #6d28d9 !important;
                transition: all 0.2s ease !important;
            }
            .status-tick-btn:hover {
                background: #ffffff !important;
                color: #4c1d95 !important;
                box-shadow: 0 3px 10px rgba(109, 40, 217, 0.12) !important;
            }

            .status-tick-btn.active-pending {
                background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%) !important;
                color: #ffffff !important;
                box-shadow: 0 4px 14px rgba(124, 58, 237, 0.4) !important;
            }
            .status-tick-btn.active-cooking {
                background: linear-gradient(135deg, #3b82f6 0%, #1d4ed8 100%) !important;
                color: #ffffff !important;
                box-shadow: 0 4px 14px rgba(59, 130, 246, 0.4) !important;
            }
            .status-tick-btn.active-completed {
                background: linear-gradient(135deg, #10b981 0%, #059669 100%) !important;
                color: #ffffff !important;
                box-shadow: 0 4px 14px rgba(16, 185, 129, 0.4) !important;
            }
            .status-tick-btn.active-cancelled {
                background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%) !important;
                color: #ffffff !important;
                box-shadow: 0 4px 14px rgba(239, 68, 68, 0.4) !important;
            }

            /* Empty state */
            .empty-state {
                background: #ffffff !important;
                border: 2px dashed #ddd6fe !important;
                border-radius: 24px !important;
                box-shadow: 0 8px 24px rgba(124, 58, 237, 0.05) !important;
            }

            /* Modals on Desktop */
            #todayMenuModal .modal-header,
            #slipModal .modal-header {
                background: linear-gradient(135deg, #3b0764 0%, #5b21b6 50%, #7c3aed 100%) !important;
                color: #ffffff !important;
            }
            #todayMenuModal .modal-body {
                background: #f8f6ff !important;
            }
            #todayMenuModal .card {
                border: 1px solid #e9d5ff !important;
                border-radius: 16px !important;
                box-shadow: 0 4px 12px rgba(124, 58, 237, 0.05) !important;
            }
        }

        /* ============================================================
           MOBILE RESPONSIVE (max-width: 767px)
           ============================================================ */
        @media (max-width: 767px) {
            body {
                background: #f8f7ff !important;
                padding-bottom: 80px; /* space for bottom nav */
            }

            /* ซ่อน desktop navbar บนมือถือ */
            .adm-d-navbar {
                padding: 0 14px;
                height: 58px;
            }
            .adm-d-nav-center {
                display: none !important;
            }
            .adm-d-brand-text {
                font-size: 1.1rem !important;
            }
            .adm-d-brand-badge {
                display: none !important;
            }
            .adm-d-nav-right > a.btn {
                /* ปุ่มไปดูหน้าร้านซ่อนบน navbar มือถือ */
                display: none !important;
            }
            .adm-d-user-info {
                display: none !important;
            }
            .adm-d-drop-icon {
                display: none !important;
            }
            .adm-d-profile-dropdown {
                padding: 5px 8px !important;
            }
            #admin-notif-dropdown {
                position: fixed !important;
                top: 64px !important;
                left: 10px !important;
                right: auto !important;
                width: calc(100vw - 20px) !important;
                max-width: calc(100vw - 20px) !important;
                animation: none !important;
                transform: none !important;
                z-index: 10040 !important;
            }

            /* Main layout */
            .adm-d-layout {
                min-height: calc(100vh - 58px);
            }
            .adm-d-main-content {
                padding: 12px 12px 0 12px !important;
            }

            /* Summary row ด้านบน */
            .d-flex.align-items-center.justify-content-between.mb-4 {
                gap: 8px;
                flex-wrap: wrap;
            }

            /* Tab filter pills */
            .adm-d-main-content {
                padding: 10px 10px 16px !important;
            }
            .adm-d-main-content > .d-flex.mb-4 {
                margin-bottom: 10px !important;
            }
            .card.border-0.rounded-4.shadow-sm.mb-4.p-2 {
                overflow-x: auto;
                white-space: nowrap;
                padding: 6px !important;
                margin-bottom: 10px !important;
                scrollbar-width: none;
                -ms-overflow-style: none;
                -webkit-overflow-scrolling: touch;
            }
            .card.border-0.rounded-4.shadow-sm.mb-4.p-2::-webkit-scrollbar {
                display: none;
            }
            .card.border-0.rounded-4.shadow-sm.mb-4.p-2 .d-flex {
                flex-wrap: nowrap !important;
            }
            .adm-sort-filter-bar {
                gap: 6px !important;
                margin-bottom: 10px !important;
            }
            .adm-sort-filter-bar .btn-sm {
                font-size: 0.72rem !important;
                padding: 4px 10px !important;
            }

            /* Container */
            .container {
                padding-left: 2px !important;
                padding-right: 2px !important;
                margin-top: 6px !important;
            }

            /* Order Cards mobile */
            .order-row-card {
                border-radius: 16px !important;
                margin-bottom: 12px !important;
                box-shadow: 0 4px 14px rgba(109,40,217,0.08) !important;
                border: 1.5px solid #ede9fe !important;
            }
            .order-row-card.status-pending { border-left: 6px solid #7c3aed !important; }
            .order-row-card.status-cooking { border-left: 6px solid #3b82f6 !important; }
            .order-row-card.status-completed { border-left: 6px solid #10b981 !important; }
            .order-row-card.status-cancelled { border-left: 6px solid #ef4444 !important; }

            .order-header-strip {
                padding: 10px 14px !important;
                gap: 6px !important;
            }
            .order-id-badge {
                font-size: 1rem !important;
                color: #5b21b6 !important;
            }
            .customer-pill {
                font-size: 0.8rem !important;
                padding: 3px 10px !important;
                background: #ede9fe !important;
                border-color: #ddd6fe !important;
                color: #5b21b6 !important;
            }
            .time-badge {
                font-size: 0.75rem !important;
                padding: 3px 9px !important;
            }

            /* ราคาบน mobile */
            .order-header-strip .fw-bold.fs-5.text-danger {
                font-size: 1rem !important;
                color: #6d28d9 !important;
            }

            .order-body-content {
                padding: 12px 14px !important;
                flex-direction: column !important;
                gap: 12px !important;
            }

            /* Food tags compact */
            .food-tag {
                font-size: 0.85rem !important;
                padding: 4px 10px !important;
                margin-right: 4px !important;
                margin-bottom: 4px !important;
                background: #f3e8ff !important;
                border-color: #e9d5ff !important;
                color: #5b21b6 !important;
            }
            .food-tag .qty {
                font-size: 0.75rem !important;
                padding: 1px 7px !important;
            }

            /* Status ticker buttons on mobile */
            .status-ticker-group {
                width: 100% !important;
                display: grid !important;
                grid-template-columns: 1fr 1fr !important;
                gap: 5px !important;
                padding: 5px !important;
                background: #f4f0ff !important;
                border-radius: 12px !important;
                border: 1.5px solid #e9d5ff !important;
            }
            .status-tick-btn {
                padding: 8px 4px !important;
                font-size: 0.8rem !important;
                border-radius: 10px !important;
                justify-content: center !important;
                width: 100% !important;
                color: #6d28d9 !important;
            }

            /* ป้าย label ติ๊กสถานะ */
            .small.fw-bold.text-muted.mb-1 {
                font-size: 0.78rem !important;
            }

            /* Slip preview image */
            .slip-preview-img {
                width: 40px !important;
                height: 40px !important;
            }

            /* Buttons row ด้านบน content */
            .adm-d-main-content > .d-flex {
                gap: 6px !important;
            }
            .adm-d-main-content .btn-sm {
                font-size: 0.74rem !important;
                padding: 5px 10px !important;
            }
            .delivery-order-card {
                padding: 10px 12px !important;
                margin-top: 8px !important;
            }

            /* Mobile Bottom Navigation Bar */
            .mobile-bottom-nav {
                display: flex !important;
            }
        }

        /* Mobile Bottom Navigation Bar — hidden on desktop */
        .mobile-bottom-nav {
            display: none;
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            z-index: 9999;
            background: linear-gradient(135deg, #3b0764 0%, #5b21b6 50%, #7c3aed 100%);
            box-shadow: 0 -4px 20px rgba(91,33,182,0.25);
            padding: 8px 0 calc(8px + env(safe-area-inset-bottom));
            justify-content: space-around;
            align-items: center;
        }
        .mob-nav-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 3px;
            color: rgba(255,255,255,0.65);
            font-size: 0.68rem;
            font-weight: 600;
            text-decoration: none;
            padding: 4px 6px;
            border-radius: 12px;
            transition: all 0.2s ease;
            min-width: 54px;
        }
        .mob-nav-item i {
            font-size: 1.3rem;
            display: block;
        }
        .mob-nav-item.active {
            color: #FCD34D;
            background: rgba(255,255,255,0.12);
        }
        .mob-nav-item:hover {
            color: #fff;
        }
        .mob-nav-badge {
            position: absolute;
            top: -4px;
            right: -4px;
            background: #ef4444;
            color: #fff;
            font-size: 0.6rem;
            font-weight: 800;
            min-width: 16px;
            height: 16px;
            border-radius: 999px;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1.5px solid #5b21b6;
            padding: 0 3px;
        }
        .mob-nav-icon-wrap {
            position: relative;
            display: inline-flex;
        }
        .mob-nav-store-btn {
            background: linear-gradient(135deg, #FCD34D 0%, #F59E0B 100%);
            color: #1e1b4b !important;
            border-radius: 14px;
            padding: 6px 10px !important;
            font-weight: 800;
        }
        .mob-nav-store-btn i {
            font-size: 1.2rem !important;
        }
        @keyframes pulseAlert {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
        }
        .badge-pickup-alert {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 0.78rem;
            font-weight: 800;
            padding: 4px 10px;
            border-radius: 999px;
            animation: pulseAlert 2s infinite ease-in-out;
        }
        .badge-pickup-near {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fbbf24;
        }
        .badge-pickup-overdue {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #f87171;
        }
        @keyframes pulseBorder {
            0% { box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.25), 0 4px 12px rgba(0,0,0,0.05); }
            50% { box-shadow: 0 0 0 6px rgba(245, 158, 11, 0.45), 0 8px 24px rgba(245, 158, 11, 0.25); }
            100% { box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.25), 0 4px 12px rgba(0,0,0,0.05); }
        }
        .order-row-card.pickup-alert-active {
            border: 2px solid #f59e0b !important;
            animation: pulseBorder 2.5s infinite ease-in-out;
        }

        /* =====================================================================
           REDESIGNED MERCHANT ORDER UI (Mobile-First Purple/White Theme)
           ===================================================================== */
        body {
            background: #f5f3ff !important;
            color: #1e293b;
        }
        .adm-d-main-wrapper {
            background: #f5f3ff !important;
        }
        .adm-d-main-content {
            padding: 14px 12px 96px !important;
        }
        @media (min-width: 768px) {
            .adm-d-main-content {
                padding: 24px 28px 48px !important;
            }
        }
        /* Top Navbar */
        .adm-d-navbar {
            background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%) !important;
            border-radius: 0 0 22px 22px;
            box-shadow: 0 6px 24px rgba(109, 40, 217, 0.22) !important;
        }
        @media (max-width: 767px) {
            .adm-d-navbar {
                height: auto !important;
                min-height: 64px;
                padding: 10px 14px !important;
            }
            .adm-d-nav-center {
                display: none !important;
            }
            .adm-d-brand-text {
                font-size: 1.18rem !important;
            }
            .adm-d-brand-sub {
                display: block;
                font-size: 0.75rem;
                font-weight: 500;
                color: rgba(255,255,255,0.85);
                line-height: 1.1;
            }
            .adm-d-desktop-only-btn {
                display: none !important;
            }
            .adm-d-user-info, .adm-d-drop-icon {
                display: none !important;
            }
            .adm-d-profile-dropdown {
                padding: 2px !important;
                background: transparent !important;
                border: none !important;
            }
        }

        /* Filter Pill Bar */
        .tf-filter-shell {
            background: #ffffff;
            border-radius: 999px;
            padding: 6px;
            box-shadow: 0 4px 16px rgba(109, 40, 217, 0.08);
            border: 1px solid #ede9fe;
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 12px;
        }
        .tf-filter-scroll {
            display: flex;
            align-items: center;
            gap: 6px;
            overflow-x: auto;
            scrollbar-width: none;
            -ms-overflow-style: none;
            flex: 1;
            min-width: 0;
        }
        .tf-filter-scroll::-webkit-scrollbar { display: none; }
        .tf-filter-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 0.84rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
            color: #475569;
            background: #f8fafc;
            border: 1px solid transparent;
            transition: all 0.2s ease;
        }
        .tf-filter-pill:hover {
            background: #f3e8ff;
            color: #6d28d9;
        }
        .tf-filter-pill.is-active {
            background: linear-gradient(135deg, #7c3aed, #6d28d9);
            color: #ffffff;
            box-shadow: 0 4px 12px rgba(109, 40, 217, 0.28);
        }
        .tf-filter-pill .tf-pill-count {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 20px;
            height: 20px;
            padding: 0 6px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 800;
            background: #e2e8f0;
            color: #334155;
        }
        .tf-filter-pill.is-active .tf-pill-count {
            background: #ffffff;
            color: #6d28d9;
        }
        .tf-search-toggle-btn {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            border: 1px solid #ede9fe;
            background: #f8fafc;
            color: #475569;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .tf-search-toggle-btn.active,
        .tf-search-toggle-btn:hover {
            background: #ede9fe;
            color: #6d28d9;
        }
        .tf-inline-search-wrap {
            display: none;
            margin-bottom: 12px;
        }
        .tf-inline-search-wrap.show {
            display: block;
        }
        .tf-inline-search-box {
            position: relative;
        }
        .tf-inline-search-box i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #7c3aed;
        }
        .tf-inline-search-input {
            width: 100%;
            border: 1.5px solid #ddd6fe;
            border-radius: 999px;
            padding: 9px 38px 9px 38px;
            font-size: 0.88rem;
            background: #ffffff;
            outline: none;
            box-shadow: 0 2px 10px rgba(109, 40, 217, 0.06);
        }
        .tf-inline-search-input:focus {
            border-color: #7c3aed;
            box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.15);
        }

        /* Order Card */
        .order-row-card {
            background: #ffffff !important;
            border-radius: 20px !important;
            padding: 14px 16px !important;
            margin-bottom: 14px !important;
            box-shadow: 0 4px 18px rgba(109, 40, 217, 0.08) !important;
            border: 1px solid #ede9fe !important;
            border-left-width: 6px !important;
            transition: transform 0.18s ease, box-shadow 0.18s ease;
        }
        .order-row-card.status-pending,
        .order-row-card.status-paid { border-left-color: #7c3aed !important; }
        .order-row-card.status-cooking { border-left-color: #3b82f6 !important; }
        .order-row-card.status-completed { border-left-color: #10b981 !important; opacity: 1 !important; }
        .order-row-card.status-cancelled { border-left-color: #ef4444 !important; opacity: 0.88 !important; }

        .tf-card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }
        .tf-card-top-left {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .tf-order-id-pill {
            background: #ede9fe;
            color: #6d28d9;
            font-weight: 800;
            font-size: 0.92rem;
            padding: 4px 12px;
            border-radius: 999px;
        }
        .tf-customer-pill {
            background: #f1f5f9;
            color: #334155;
            font-weight: 600;
            font-size: 0.82rem;
            padding: 4px 11px;
            border-radius: 999px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .tf-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 12px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            white-space: nowrap;
        }
        .tf-status-pill.is-pending { background: #fef3c7; color: #92400e; }
        .tf-status-pill.is-cooking { background: #dbeafe; color: #1d4ed8; }
        .tf-status-pill.is-completed { background: #dcfce7; color: #15803d; }
        .tf-status-pill.is-cancelled { background: #fee2e2; color: #b91c1c; }

        .tf-card-main {
            display: flex;
            align-items: flex-start;
            gap: 12px;
        }
        .tf-order-thumb {
            width: 76px;
            height: 76px;
            border-radius: 14px;
            object-fit: cover;
            flex-shrink: 0;
            background: #f1f5f9;
            border: 1px solid #ede9fe;
        }
        @media (min-width: 768px) {
            .tf-order-thumb {
                width: 88px;
                height: 88px;
            }
        }
        .tf-items-panel {
            flex: 1;
            min-width: 0;
        }
        .tf-items-heading {
            font-size: 0.84rem;
            font-weight: 700;
            color: #334155;
            margin-bottom: 5px;
        }
        .tf-item-line {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 10px;
            font-size: 0.88rem;
            line-height: 1.45;
            color: #1e293b;
            padding: 2px 0;
        }
        .tf-item-name {
            font-weight: 500;
            word-break: break-word;
        }
        .tf-item-qty {
            color: #64748b;
            font-weight: 600;
            margin-left: 4px;
        }
        .tf-item-price {
            font-weight: 700;
            color: #334155;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        .tf-item-addons {
            font-size: 0.76rem;
            color: #7c3aed;
            font-weight: 600;
            padding-left: 14px;
            margin-bottom: 2px;
        }
        .tf-total-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-top: 1px solid #f1f5f9;
            margin-top: 7px;
            padding-top: 7px;
            font-weight: 800;
            font-size: 0.96rem;
            color: #6d28d9;
        }

        .tf-contact-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            margin-top: 11px;
        }
        .tf-contact-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 12px;
            border-radius: 999px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            color: #334155;
            font-size: 0.8rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            position: relative;
            transition: all 0.15s ease;
        }
        .tf-contact-pill:hover {
            background: #f3e8ff;
            border-color: #ddd6fe;
            color: #6d28d9;
        }
        .tf-contact-pill.is-phone { color: #2563eb; }
        .tf-contact-pill.is-map { color: #059669; }
        .tf-contact-pill.is-slip { color: #7c3aed; }

        .tf-status-action-wrap {
            margin-top: 12px;
        }
        .tf-status-dropdown-btn {
            width: 100%;
            min-height: 44px;
            border: none;
            border-radius: 999px;
            background: linear-gradient(135deg, #7c3aed, #6d28d9);
            color: #ffffff;
            font-weight: 700;
            font-size: 0.92rem;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-shadow: 0 4px 14px rgba(109, 40, 217, 0.28);
            transition: opacity 0.18s ease, transform 0.15s ease;
        }
        .tf-status-dropdown-btn:hover,
        .tf-status-dropdown-btn:focus {
            color: #ffffff;
            opacity: 0.95;
        }
        .tf-status-dropdown-menu {
            width: 100%;
            border-radius: 16px !important;
            border: 1px solid #ede9fe !important;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.14) !important;
            padding: 6px !important;
        }
        .tf-status-option {
            border-radius: 11px !important;
            padding: 10px 14px !important;
            font-weight: 700 !important;
            font-size: 0.9rem !important;
            display: flex !important;
            align-items: center !important;
            justify-content: space-between !important;
        }
        .tf-status-option.is-active {
            background: #f5f3ff !important;
            color: #6d28d9 !important;
        }

        /* Mobile Bottom Bar matching mockup */
        @media (max-width: 767px) {
            .mobile-bottom-nav {
                background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%) !important;
                border-radius: 20px 20px 0 0;
                box-shadow: 0 -4px 20px rgba(109, 40, 217, 0.22) !important;
                padding: 8px 6px calc(8px + env(safe-area-inset-bottom)) !important;
            }
            .mob-nav-item {
                color: rgba(255,255,255,0.78) !important;
            }
            .mob-nav-item.active {
                color: #fde047 !important;
            }
        }
    </style>
</head>
<body>

    <!-- Top Navbar for Kitchen/Vendor -->
    <header class="adm-d-navbar">
        <div class="adm-d-nav-container">
            <div class="adm-d-nav-left">
                <a href="admin_orders.php" class="adm-d-brand">
                    <span class="adm-d-brand-logo">🍳</span>
                    <div>
                        <span class="adm-d-brand-text">TwoFood <span class="adm-d-brand-badge d-none d-md-inline" style="background:#F59E0B;color:#1E1B4B;font-weight:800;border-radius:999px;padding:4px 12px;">ระบบออเดอร์ห้องครัว (แม่ค้า)</span></span>
                        <span class="adm-d-brand-sub d-md-none">ร้านค้าของคุณ</span>
                    </div>
                </a>
            </div>
            <div class="adm-d-nav-center">
                <div class="adm-d-search-box">
                    <i class="bi bi-search search-icon"></i>
                    <input type="text" id="desktopOrderSearch" placeholder="ค้นหาออเดอร์, ชื่อลูกค้า, หรือรายการอาหาร..." class="adm-d-search-input" oninput="syncOrderSearch(this.value)">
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

                <!-- ปุ่มกล่องข้อความลูกค้า (Desktop) -->
                <a href="admin_inbox.php" class="adm-d-desktop-only-btn btn btn-outline-light rounded-pill px-3 py-2 position-relative fw-bold d-flex align-items-center gap-2" style="font-size:0.85rem; border-color: rgba(255,255,255,0.4); text-decoration:none;">
                    <i class="bi bi-chat-dots-fill text-warning"></i>
                    <span>กล่องข้อความลูกค้า</span>
                    <span class="chat-unread-dot admin-inbox-badge position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" id="admin-inbox-badge" style="display:none; font-size:0.65rem;">0</span>
                </a>

                <!-- ปุ่มไปดูหน้าร้าน (Desktop) -->
                <a href="index.php" target="_blank" class="adm-d-desktop-only-btn btn btn-warning fw-bold rounded-pill px-3 py-2 d-flex align-items-center gap-2 shadow-sm" style="font-size: 0.85rem; color: #1e1b4b; text-decoration: none; transition: transform 0.2s ease;">
                    <i class="bi bi-shop-window fs-6"></i>
                    <span>ไปดูหน้าร้าน</span>
                </a>

                <div class="dropdown">
                    <div class="adm-d-profile-dropdown dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" style="cursor:pointer;">
                        <div class="adm-d-avatar" style="background:#FACC15;color:#1E1B4B;"><?= mb_substr($_SESSION['fullname'] ?? 'ม', 0, 1, 'UTF-8'); ?></div>
                        <div class="adm-d-user-info">
                            <span class="adm-d-user-name"><?= htmlspecialchars($_SESSION['fullname'] ?? 'แม่ค้า TwoFood'); ?></span>
                            <span class="adm-d-user-role"><?= ($_SESSION['role'] ?? '') === 'admin' ? 'แอดมิน / เจ้าของร้าน' : 'ห้องครัว / ร้านค้า' ?></span>
                        </div>
                        <i class="bi bi-chevron-down adm-d-drop-icon ms-1"></i>
                    </div>
                    <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 mt-2 p-2" style="min-width: 210px;">
                        <li class="px-3 py-2 border-bottom mb-1">
                            <div class="small text-muted">เข้าสู่ระบบในชื่อ</div>
                            <div class="fw-bold text-dark"><?= htmlspecialchars($_SESSION['username'] ?? $_SESSION['fullname'] ?? 'admina') ?></div>
                        </li>
                        <li>
                            <a class="dropdown-item rounded-3 py-2 fw-semibold" href="index.php" target="_blank">
                                <i class="bi bi-shop-window me-2 text-primary"></i> ไปดูหน้าร้าน
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item rounded-3 py-2 fw-semibold" href="admin_inbox.php">
                                <i class="bi bi-chat-dots-fill me-2 text-warning"></i> กล่องข้อความลูกค้า
                            </a>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <li>
                            <a class="dropdown-item rounded-3 py-2 fw-semibold text-danger" href="logout.php">
                                <i class="bi bi-box-arrow-right me-2"></i> ออกจากระบบ
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </header>

    <!-- ===== MOBILE BOTTOM NAVIGATION BAR ===== -->
    <nav class="mobile-bottom-nav" id="mobileBottomNav">
        <a href="admin_orders.php?tab=active" class="mob-nav-item <?= in_array($current_tab, ['active', 'pending', 'cooking'], true) ? 'active' : '' ?>">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-receipt-cutoff"></i>
                <?php if ($count_active > 0): ?>
                <span class="mob-nav-badge"><?= $count_active ?></span>
                <?php endif; ?>
            </div>
            <span>คำสั่งซื้อ</span>
        </a>

        <a href="<?= ($_SESSION['role'] ?? '') === 'admin' ? 'admin_finance.php' : 'admin_orders_done.php' ?>" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-bar-chart-line-fill"></i>
            </div>
            <span>ยอดขาย</span>
        </a>

        <a href="admin_inbox.php" class="mob-nav-item position-relative">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-chat-dots-fill"></i>
                <span class="chat-unread-dot admin-inbox-badge position-absolute top-1 start-50 translate-middle badge rounded-pill bg-danger" style="display:none; font-size:0.6rem;">0</span>
            </div>
            <span>แชทลูกค้า</span>
        </a>

        <a href="index.php" target="_blank" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-shop-window"></i>
            </div>
            <span>หน้าร้าน</span>
        </a>
    </nav>

    <!-- Layout: Standalone Main Workspace for Kitchen/Vendor -->
    <div class="adm-d-layout">
        <!-- Main Content (Full Width for Kitchen) -->
        <div class="adm-d-main-wrapper" style="width:100%;">
            <main class="adm-d-main-content">
                <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="text-muted small d-flex align-items-center gap-2 me-2">
                            <span class="refresh-dot"></span> อัปเดตสดทุก 5 วิ
                        </span>
                        <a href="admin_orders_done.php" class="btn btn-outline-success btn-sm fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1">
                            <i class="bi bi-check2-circle fs-6"></i> ออเดอร์เสร็จสิ้น
                            <span class="badge bg-success text-white rounded-pill ms-1" id="count-done-badge"><?= $count_done ?></span>
                        </a>
                        <button type="button"
                                id="storeStatusToggleBtn"
                                data-is-open="<?= $is_store_open ? '1' : '0' ?>"
                                onclick="toggleStoreOpenStatus(this)"
                                class="btn btn-sm fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1 <?= $is_store_open ? 'btn-success' : 'btn-danger' ?>">
                            <i class="bi <?= $is_store_open ? 'bi-shop' : 'bi-shop-window' ?>"></i>
                            <span><?= $is_store_open ? '🟢 ร้านเปิดอยู่ (กดปิดร้าน)' : '🔴 ร้านปิดอยู่ (กดเปิดร้าน)' ?></span>
                        </button>
                        <button type="button" class="btn btn-outline-primary btn-sm fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" onclick="sendRealtimeAnnouncementPrompt()">
                            <i class="bi bi-megaphone-fill"></i> 📢 ส่งประกาศ
                        </button>
                        <button type="button" class="btn btn-warning btn-sm fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#todayMenuModal">
                            <i class="bi bi-card-checklist fs-6"></i> 🍱 ติ๊กเลือกเมนูขายวันนี้
                        </button>
                        <button id="btn-admin-sound-test" class="btn btn-outline-warning btn-sm fw-semibold rounded-pill px-3" title="ทดสอบเสียงแจ้งเตือน">
                            <i class="bi bi-volume-up-fill me-1"></i> 🔊 ทดสอบเสียง
                        </button>
                    </div>
                    <div class="small fw-semibold text-muted d-none d-md-flex align-items-center gap-1 bg-white px-3 py-1 rounded-pill shadow-sm border" style="font-size:0.8rem; color:#7c3aed !important;">
                        <i class="bi bi-bell-fill text-warning"></i> เปิดหน้านี้ไว้เพื่อรับแจ้งเตือนเวลาตักอาหาร
                    </div>
                </div>

    <!-- ===== MAIN CONTENT CONTAINER ===== -->
    <div class="container my-4" style="max-width: 1000px;">

        <!-- Status Filter Tabs (แถบเลือกดูออเดอร์ตามสถานะ + ปุ่มค้นหา) -->
        <div id="ordersTabsBar">
            <div class="tf-filter-shell">
                <div class="tf-filter-scroll">
                    <a href="admin_orders.php?tab=active&sort=<?= $current_sort ?>" class="tf-filter-pill <?= $current_tab === 'active' ? 'is-active' : '' ?>">
                        <i class="bi bi-clock-fill"></i>
                        <span>กำลังดำเนินการ</span>
                        <span class="tf-pill-count"><?= $count_active ?></span>
                    </a>
                    <a href="admin_orders.php?tab=pending&sort=<?= $current_sort ?>" class="tf-filter-pill <?= $current_tab === 'pending' ? 'is-active' : '' ?>">
                        <span>⏳ รอดำเนินการ</span>
                        <span class="tf-pill-count"><?= $count_pending ?></span>
                    </a>
                    <a href="admin_orders.php?tab=cooking&sort=<?= $current_sort ?>" class="tf-filter-pill <?= $current_tab === 'cooking' ? 'is-active' : '' ?>">
                        <span>🍳 กำลังทำ</span>
                        <span class="tf-pill-count"><?= $count_cooking ?></span>
                    </a>
                    <a href="admin_orders.php?tab=completed&sort=<?= $current_sort ?>" class="tf-filter-pill <?= $current_tab === 'completed' ? 'is-active' : '' ?>">
                        <span>✅ เสร็จแล้ว</span>
                        <span class="tf-pill-count"><?= $count_completed ?></span>
                    </a>
                    <a href="admin_orders.php?tab=cancelled&sort=<?= $current_sort ?>" class="tf-filter-pill <?= $current_tab === 'cancelled' ? 'is-active' : '' ?>">
                        <span>❌ ยกเลิก</span>
                        <span class="tf-pill-count"><?= $count_cancelled ?></span>
                    </a>
                    <a href="admin_orders.php?tab=all&sort=<?= $current_sort ?>" class="tf-filter-pill <?= $current_tab === 'all' ? 'is-active' : '' ?>">
                        <span>ทั้งหมด</span>
                        <span class="tf-pill-count"><?= $count_all ?></span>
                    </a>
                </div>
                <button type="button" class="tf-search-toggle-btn" id="tfSearchToggleBtn" onclick="toggleInlineOrderSearch()" title="ค้นหาออเดอร์">
                    <i class="bi bi-search"></i>
                </button>
            </div>
        </div>

        <!-- Inline Search Bar (เปิดเมื่อกดปุ่มค้นหา) -->
        <div class="tf-inline-search-wrap" id="tfInlineSearchWrap">
            <div class="tf-inline-search-box">
                <i class="bi bi-search"></i>
                <input type="text" id="mobileOrderSearch" class="tf-inline-search-input adm-d-search-input" placeholder="ค้นหาเลขออเดอร์, ชื่อลูกค้า, เบอร์โทร หรือชื่ออาหาร..." oninput="syncOrderSearch(this.value)">
            </div>
        </div>

        <!-- Sort & Delivery Type Dropdowns -->
        <?php
        $sort_labels = [
            'order'  => '🕒 เวลาสั่ง (เก่า→ใหม่)',
            'pickup' => '⏰ เวลารับ',
            'newest' => '🔽 ใหม่สุด',
        ];
        $active_sort_label = $sort_labels[$current_sort] ?? $sort_labels['order'];
        ?>
        <div class="d-flex align-items-center justify-content-between gap-2 mb-3 adm-sort-filter-bar">
            <div class="dropdown flex-fill">
                <button class="btn btn-sm w-100 rounded-pill fw-bold px-3 py-2 text-white shadow-sm dropdown-toggle d-flex align-items-center justify-content-between"
                        type="button" data-bs-toggle="dropdown" aria-expanded="false"
                        style="background:linear-gradient(135deg,#7c3aed,#6d28d9);border:none;font-size:0.82rem;">
                    <span class="text-truncate"><?= $active_sort_label ?></span>
                </button>
                <ul class="dropdown-menu shadow border-0 rounded-4 p-1 w-100">
                    <li>
                        <a class="dropdown-item rounded-3 py-2 fw-semibold d-flex align-items-center justify-content-between <?= $current_sort === 'order' ? 'active' : '' ?>"
                           href="admin_orders.php?tab=<?= $current_tab ?>&sort=order"
                           style="<?= $current_sort === 'order' ? 'background:#f5f3ff;color:#6d28d9;' : '' ?>">
                            <span>🕒 เวลาสั่ง (เก่า→ใหม่)</span>
                            <?php if ($current_sort === 'order'): ?><i class="bi bi-check-lg"></i><?php endif; ?>
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item rounded-3 py-2 fw-semibold d-flex align-items-center justify-content-between <?= $current_sort === 'pickup' ? 'active' : '' ?>"
                           href="admin_orders.php?tab=<?= $current_tab ?>&sort=pickup"
                           style="<?= $current_sort === 'pickup' ? 'background:#f5f3ff;color:#6d28d9;' : '' ?>">
                            <span>⏰ เวลารับ</span>
                            <?php if ($current_sort === 'pickup'): ?><i class="bi bi-check-lg"></i><?php endif; ?>
                        </a>
                    </li>
                    <li>
                        <a class="dropdown-item rounded-3 py-2 fw-semibold d-flex align-items-center justify-content-between <?= $current_sort === 'newest' ? 'active' : '' ?>"
                           href="admin_orders.php?tab=<?= $current_tab ?>&sort=newest"
                           style="<?= $current_sort === 'newest' ? 'background:#f5f3ff;color:#6d28d9;' : '' ?>">
                            <span>🔽 ใหม่สุด</span>
                            <?php if ($current_sort === 'newest'): ?><i class="bi bi-check-lg"></i><?php endif; ?>
                        </a>
                    </li>
                </ul>
            </div>

            <div class="dropdown flex-fill" id="deliveryTypeFilterGroup">
                <button class="btn btn-sm w-100 rounded-pill fw-bold px-3 py-2 bg-white text-dark border shadow-sm dropdown-toggle d-flex align-items-center justify-content-between"
                        type="button" id="deliveryFilterDropdownBtn" data-bs-toggle="dropdown" aria-expanded="false"
                        style="border-color:#ddd6fe !important;font-size:0.82rem;">
                    <span id="deliveryFilterBtnLabel" class="text-truncate">📦 ทั้งหมด</span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-4 p-1 w-100">
                    <li>
                        <button type="button" class="dropdown-item rounded-3 py-2 fw-semibold d-flex align-items-center justify-content-between" data-del-filter="all" onclick="setDeliveryFilter('all')">
                            <span>📦 ทั้งหมด</span>
                            <i class="bi bi-check-lg del-check-icon" style="display:none;"></i>
                        </button>
                    </li>
                    <li>
                        <button type="button" class="dropdown-item rounded-3 py-2 fw-semibold d-flex align-items-center justify-content-between" data-del-filter="delivery" onclick="setDeliveryFilter('delivery')">
                            <span>🛵 เฉพาะส่ง</span>
                            <i class="bi bi-check-lg del-check-icon" style="display:none;"></i>
                        </button>
                    </li>
                    <li>
                        <button type="button" class="dropdown-item rounded-3 py-2 fw-semibold d-flex align-items-center justify-content-between" data-del-filter="pickup" onclick="setDeliveryFilter('pickup')">
                            <span>🏪 เฉพาะรับเอง</span>
                            <i class="bi bi-check-lg del-check-icon" style="display:none;"></i>
                        </button>
                    </li>
                </ul>
            </div>
        </div>

        <!-- Helper Function to Render an Order Row (เรียงลงมา) -->
        <?php
        function renderOrderRow($row, $current_filter, $custom_date) {
            global $order_items_map, $order_addons_map;
            $order_id   = (int)$row['order_id'];
            $raw_status = strtolower(trim((string)($row['status'] ?? 'pending')));
            if (in_array($raw_status, ['', 'paid', 'รอดำเนินการ'], true)) {
                $status = 'pending';
            } elseif (in_array($raw_status, ['cooking', 'กำลังทำ'], true)) {
                $status = 'cooking';
            } elseif (in_array($raw_status, ['completed', 'finished', 'done', 'เสร็จแล้ว'], true)) {
                $status = 'completed';
            } elseif (in_array($raw_status, ['cancelled', 'ยกเลิก'], true)) {
                $status = 'cancelled';
            } else {
                $status = $raw_status;
            }

            $cust_name  = htmlspecialchars($row['display_name']);
            $pickup     = !empty($row['pickup_time']) ? date('H:i', strtotime($row['pickup_time'])) : '';
            $created    = !empty($row['created_at']) ? date('H:i', strtotime($row['created_at'])) : '';
            $slip_img   = $row['slip_image'] ?? '';
            $del_type   = (($row['delivery_type'] ?? 'pickup') === 'delivery') ? 'delivery' : 'pickup';
            $phone      = trim((string)($row['delivery_phone'] ?? ''));
            if ($phone === '') {
                $phone = trim((string)($row['user_phone'] ?? ''));
            }

            $items = $order_items_map[$order_id] ?? [];
            $items_count = count($items);
            $computed_items_sum = 0.0;
            foreach ($items as $it) {
                $computed_items_sum += ((float)($it['price'] ?? 0)) * ((int)($it['quantity'] ?? 1));
            }
            $raw_total = $row['total_amount'] ?? $row['order_total_price'] ?? $row['total_price'] ?? $computed_items_sum;
            $total_price = number_format((float)$raw_total, 2);

            $thumb_url = FOOD_IMAGE_PLACEHOLDER;
            if (!empty($items[0]['food_image'])) {
                $thumb_url = get_food_image_url($items[0]['food_image']);
            }

            $del_lat = !empty($row['delivery_lat']) ? (float)$row['delivery_lat'] : null;
            $del_lng = !empty($row['delivery_lng']) ? (float)$row['delivery_lng'] : null;
            $del_fee = (float)($row['delivery_fee'] ?? 0);
            $del_note_raw = trim((string)($row['delivery_note'] ?? ''));
            $del_village  = '';
            $del_address  = $del_note_raw;
            if (preg_match('/^\[([^\]]+)\]\s*(.*)$/su', $del_note_raw, $vm)) {
                $del_village = trim($vm[1]);
                $del_address = trim($vm[2]);
            }

            $food_search_names = implode(' ', array_map(fn($it) => (string)($it['food_name'] ?? ''), $items));
            $search_haystack = mb_strtolower(
                '#' . $order_id . ' ' . $order_id . ' ' . ($row['display_name'] ?? '') . ' ' . $phone . ' ' . $food_search_names,
                'UTF-8'
            );
            $card_sig = md5($status . '|' . $del_type . '|' . $total_price . '|' . $pickup . '|' . $del_note_raw . '|' . $phone . '|' . $items_count);

            $status_badge_map = [
                'pending'   => ['class' => 'is-pending',   'icon' => 'bi-clock-fill',       'label' => $created ? 'เวลาสั่ง ' . $created . ' น.' : 'รอดำเนินการ'],
                'cooking'   => ['class' => 'is-cooking',   'icon' => 'bi-fire',             'label' => 'กำลังทำ'],
                'completed' => ['class' => 'is-completed', 'icon' => 'bi-check-circle-fill','label' => 'เสร็จแล้ว'],
                'cancelled' => ['class' => 'is-cancelled', 'icon' => 'bi-x-circle-fill',    'label' => 'ยกเลิก'],
            ];
            $badge_info = $status_badge_map[$status] ?? $status_badge_map['pending'];
            ?>
            <div class="order-row-card status-<?= htmlspecialchars($status) ?>" id="order-card-<?= $order_id ?>" data-order-id="<?= $order_id ?>" data-status="<?= htmlspecialchars($status) ?>" data-delivery-type="<?= $del_type ?>" data-search="<?= htmlspecialchars($search_haystack) ?>" data-sig="<?= $card_sig ?>">
                <!-- ส่วนที่ 1: ข้อมูลออเดอร์ -->
                <div class="tf-card-top">
                    <div class="tf-card-top-left">
                        <span class="tf-order-id-pill">#<?= $order_id ?></span>
                        <span class="tf-customer-pill"><i class="bi bi-person-fill"></i> คุณ <?= $cust_name ?></span>
                        <?php if ($del_type === 'delivery'): ?>
                            <span class="badge rounded-pill text-white fw-bold px-2 py-1" style="background:linear-gradient(135deg,#7c3aed,#ec4899);font-size:0.72rem;">🛵 ส่ง</span>
                        <?php else: ?>
                            <span class="badge rounded-pill bg-light text-secondary border fw-semibold px-2 py-1" style="font-size:0.72rem;">🏪 รับเอง</span>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex align-items-center gap-1 flex-wrap">
                        <?php if ($pickup): ?>
                            <span class="tf-status-pill" style="background:#f5f3ff;color:#6d28d9;"><i class="bi bi-alarm"></i> รับ <?= $pickup ?> น.</span>
                        <?php endif; ?>
                        <span class="tf-status-pill <?= $badge_info['class'] ?>">
                            <i class="bi <?= $badge_info['icon'] ?>"></i> <?= htmlspecialchars($badge_info['label']) ?>
                        </span>
                    </div>
                </div>

                <!-- ส่วนที่ 2: รูปเมนู + รายการอาหารที่ลูกค้าสั่ง -->
                <div class="tf-card-main">
                    <img src="<?= htmlspecialchars($thumb_url) ?>" class="tf-order-thumb" alt="เมนู" onerror="this.onerror=null;this.src='<?= htmlspecialchars(FOOD_IMAGE_PLACEHOLDER) ?>';">
                    <div class="tf-items-panel">
                        <div class="tf-items-heading">รายการที่สั่ง (<?= $items_count ?> รายการ)</div>
                        <?php if (!empty($items)): ?>
                            <?php foreach ($items as $idx => $it):
                                $qty = max(1, (int)($it['quantity'] ?? 1));
                                $unit_price = (float)($it['price'] ?? 0);
                                $line_total = $unit_price * $qty;
                                $fid = (int)($it['food_id'] ?? 0);
                                $item_addons = $order_addons_map[$order_id][$fid] ?? [];
                            ?>
                                <div class="tf-item-line">
                                    <div class="tf-item-name">
                                        <?= ($idx + 1) ?>. <?= htmlspecialchars($it['food_name'] ?? 'เมนูอาหาร') ?>
                                        <span class="tf-item-qty">×<?= $qty ?></span>
                                    </div>
                                    <div class="tf-item-price"><?= number_format($line_total, 2) ?> ฿</div>
                                </div>
                                <?php if (!empty($item_addons)): ?>
                                    <div class="tf-item-addons">+ <?= htmlspecialchars(implode(', ', $item_addons)) ?></div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="text-muted small">ไม่พบรายละเอียดรายการอาหาร</div>
                        <?php endif; ?>

                        <?php if ($del_village !== '' || $del_address !== '' || $del_fee > 0): ?>
                            <div class="mt-2 p-2 rounded-3" style="background:#faf5ff;border:1px solid #ede9fe;font-size:0.78rem;">
                                <?php if ($del_village !== ''): ?>
                                    <div class="fw-bold" style="color:#5b21b6;"><i class="bi bi-houses-fill me-1"></i><?= htmlspecialchars($del_village) ?></div>
                                <?php endif; ?>
                                <?php if ($del_address !== ''): ?>
                                    <div class="text-dark"><span class="text-muted fw-semibold">หมายเหตุ/ที่อยู่:</span> <?= htmlspecialchars($del_address) ?></div>
                                <?php endif; ?>
                                <?php if ($del_fee > 0): ?>
                                    <div class="text-muted">ค่าจัดส่ง: <?= number_format($del_fee, 2) ?> ฿</div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class="tf-total-row">
                            <span>รวมทั้งหมด</span>
                            <span><?= $total_price ?> ฿</span>
                        </div>
                    </div>
                </div>

                <!-- ส่วนที่ 3: ข้อมูลติดต่อลูกค้า & เครื่องมือ -->
                <div class="tf-contact-row">
                    <button type="button" class="tf-contact-pill" onclick="openChat(<?= $order_id ?>, 'ออเดอร์ #<?= $order_id ?> - <?= addslashes($cust_name) ?>')">
                        <i class="bi bi-chat-dots-fill"></i> แชทกับลูกค้า
                        <span class="chat-unread-dot" data-order-id="<?= $order_id ?>" style="display:none;"></span>
                    </button>

                    <?php if ($phone !== ''): ?>
                        <a href="tel:<?= htmlspecialchars($phone) ?>" class="tf-contact-pill is-phone">
                            <i class="bi bi-telephone-fill"></i> <?= htmlspecialchars($phone) ?>
                        </a>
                    <?php endif; ?>

                    <?php if ($del_lat !== null && $del_lng !== null): ?>
                        <button type="button"
                                class="tf-contact-pill is-map"
                                data-cust="<?= htmlspecialchars($row['display_name']) ?>"
                                onclick="toggleOrderMiniMap(<?= $order_id ?>, <?= $del_lat ?>, <?= $del_lng ?>, this.dataset.cust)">
                            <i class="bi bi-geo-alt-fill"></i> แผนที่
                        </button>
                        <a href="https://www.google.com/maps/dir/?api=1&destination=<?= urlencode($del_lat . ',' . $del_lng) ?>"
                           target="_blank"
                           rel="noopener noreferrer"
                           class="tf-contact-pill is-map">
                            <i class="bi bi-cursor-fill"></i> นำทาง
                        </a>
                    <?php endif; ?>

                    <?php if (!empty($slip_img)): ?>
                        <button type="button" class="tf-contact-pill is-slip" onclick="showSlip('view_slip.php?order_id=<?= $order_id; ?>', '<?= $order_id; ?>', '<?= addslashes($cust_name) ?>')">
                            <i class="bi bi-receipt"></i> ดูสลิป
                        </button>
                    <?php endif; ?>
                </div>

                <?php if ($del_lat !== null && $del_lng !== null): ?>
                    <div id="mini_map_<?= $order_id ?>" class="mini-order-map d-none mt-2 rounded-3 border" style="height:220px; width:100%; z-index:1;"></div>
                <?php endif; ?>

                <!-- ส่วนที่ 4: ปุ่มเปลี่ยนสถานะ (แสดงเฉพาะออเดอร์ที่ยังไม่เสร็จสิ้นหรือยกเลิก) -->
                <?php if (!in_array($status, ['completed', 'cancelled'], true)): ?>
                <div class="tf-status-action-wrap dropdown">
                    <button type="button" class="tf-status-dropdown-btn dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-send-fill"></i>
                        <span>เปลี่ยนสถานะ</span>
                    </button>
                    <ul class="dropdown-menu tf-status-dropdown-menu">
                        <li>
                            <button type="button" class="dropdown-item tf-status-option <?= $status === 'pending' ? 'is-active' : '' ?>" onclick="quickUpdateStatus(<?= $order_id ?>, 'pending', this)">
                                <span><span class="badge rounded-pill me-2" style="background:#7c3aed;">&nbsp;</span>⏳ รอดำเนินการ</span>
                                <?php if ($status === 'pending'): ?><i class="bi bi-check-lg"></i><?php endif; ?>
                            </button>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item tf-status-option <?= $status === 'cooking' ? 'is-active' : '' ?>" onclick="quickUpdateStatus(<?= $order_id ?>, 'cooking', this)">
                                <span><span class="badge rounded-pill me-2" style="background:#3b82f6;">&nbsp;</span>🍳 กำลังทำ</span>
                                <?php if ($status === 'cooking'): ?><i class="bi bi-check-lg"></i><?php endif; ?>
                            </button>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item tf-status-option" onclick="quickUpdateStatus(<?= $order_id ?>, 'completed', this)">
                                <span><span class="badge rounded-pill me-2" style="background:#10b981;">&nbsp;</span>✅ เสร็จแล้ว</span>
                            </button>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <li>
                            <button type="button" class="dropdown-item tf-status-option text-danger" onclick="quickUpdateStatus(<?= $order_id ?>, 'cancelled', this)">
                                <span><span class="badge rounded-pill me-2" style="background:#ef4444;">&nbsp;</span>❌ ยกเลิก</span>
                            </button>
                        </li>
                    </ul>
                </div>
                <?php endif; ?>
            </div>
            <?php
        }
        ?>

        <div id="ordersListContainer">
        <?php if (empty($orders_active)): ?>
        <div class="empty-state">
            <div class="empty-icon">
                <?php
                    if ($current_tab === 'cooking') echo '🍳';
                    elseif ($current_tab === 'completed') echo '✅';
                    elseif ($current_tab === 'cancelled') echo '❌';
                    elseif ($current_tab === 'pending') echo '⏳';
                    else echo '📋';
                ?>
            </div>
            <h5 class="fw-bold text-dark mb-1">
                <?php
                    if ($current_tab === 'cooking') echo 'ไม่มีออเดอร์ที่กำลังปรุงอยู่';
                    elseif ($current_tab === 'completed') echo 'ยังไม่มีออเดอร์ที่เสร็จแล้ว';
                    elseif ($current_tab === 'cancelled') echo 'ไม่มีออเดอร์ที่ถูกยกเลิก';
                    elseif ($current_tab === 'pending') echo 'ไม่มีออเดอร์ที่รอดำเนินการ';
                    else echo 'ไม่มีออเดอร์ที่ค้างอยู่';
                ?>
            </h5>
            <p class="text-muted small m-0">
                <?php
                    if ($current_tab === 'cooking') echo 'เมื่อแม่ค้ากด "กำลังทำ" รายการจะมาแสดงที่หน้านี้';
                    elseif ($current_tab === 'completed') echo 'เมื่อทำอาหารเสร็จและกด "เสร็จแล้ว" รายการจะถูกบันทึกที่นี่';
                    elseif ($current_tab === 'cancelled') echo 'รายการออเดอร์ที่มีการกดยกเลิกจะแสดงในแท็บนี้';
                    else echo 'ออเดอร์ใหม่จะแสดงเรียงที่นี่ทันทีเมื่อมีคำสั่งซื้อเข้ามา';
                ?>
            </p>
        </div>
        <?php else: ?>
            <?php foreach ($orders_active as $row) renderOrderRow($row, null, null); ?>
        <?php endif; ?>
        </div>

    </div>
    </main>
    </div>
    </div>

    <!-- ===== MODAL: ติ๊กเลือกเมนูเปิดขายประจำวัน ===== -->
    <div class="modal fade" id="todayMenuModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content rounded-4 border-0 shadow-lg overflow-hidden">
                <div class="modal-header bg-dark text-white border-0 py-3">
                    <h5 class="modal-title fw-bold m-0 d-flex align-items-center gap-2">
                        <span>🍱</span> ติ๊กเลือกเมนูอาหารเปิดขายวันนี้
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4 bg-light">
                    <div class="alert alert-info border-0 rounded-3 mb-3 small d-flex align-items-center gap-2">
                        <i class="bi bi-info-circle-fill fs-5 text-info"></i>
                        <div>เมนูที่ถูกสวิตช์ปิดจะถูกซ่อนออกจากหน้าร้านทันที สะดวกสำหรับแจ้งของหมดประจำวัน</div>
                    </div>
                    
                    <div class="row g-3" id="today-foods-list-container">
                        <?php 
                        $category_labels = [
                            'main'    => '🍚 ของคาว / อาหารหลัก',
                            'drink'   => '🥤 น้ำ / เครื่องดื่ม',
                            'dessert' => '🧁 ของหวาน',
                            'snack'   => '🍟 สแน็ค / ทานเล่น',
                        ];
                        if (!empty($all_foods_list)):
                            foreach ($all_foods_list as $f): 
                                $fid = $f['food_id'];
                                $fname = htmlspecialchars($f['food_name']);
                                $fprice = number_format($f['price'], 2);
                                $fimg = htmlspecialchars(get_food_image_url($f['image'] ?? ''));
                                $is_on = ($f['is_available'] ?? 1) == 1;
                                $cat_name = $category_labels[$f['category'] ?? 'main'] ?? '🍽️ เมนูทั่วไป';
                        ?>
                        <div class="col-12 col-md-6">
                            <div class="card border-0 shadow-sm rounded-3 p-3 bg-white d-flex flex-row align-items-center justify-content-between gap-3">
                                <div class="d-flex align-items-center gap-3">
                                    <img src="<?= $fimg ?>" class="rounded-3" style="width:48px; height:48px; object-fit:cover;" onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                                    <div>
                                        <div class="fw-bold text-dark fs-6"><?= $fname ?></div>
                                        <div class="d-flex align-items-center gap-2 mt-1">
                                            <span class="text-danger fw-bold font-monospace small"><?= $fprice ?> ฿</span>
                                            <span class="badge bg-light text-muted border px-2" style="font-size:.68rem;"><?= $cat_name ?></span>
                                        </div>
                                    </div>
                                </div>
                                <div class="form-check form-switch fs-4 mb-0 me-1">
                                    <input class="form-check-input cursor-pointer" type="checkbox" role="switch" id="food-switch-<?= $fid ?>"
                                           <?= $is_on ? 'checked' : '' ?> onchange="toggleFoodAvailability(<?= $fid ?>, this)">
                                    <label class="form-check-label d-block text-center mt-1" id="food-switch-label-<?= $fid ?>" style="font-size:.72rem; font-weight:700;">
                                        <?= $is_on ? '<span class="text-success">เปิดขาย</span>' : '<span class="text-secondary">ปิดขาย</span>' ?>
                                    </label>
                                </div>
                            </div>
                        </div>
                        <?php 
                            endforeach; 
                        else:
                        ?>
                        <div class="col-12 text-center py-4 text-muted">ไม่พบรายการอาหารในระบบ</div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="modal-footer border-0 p-3 bg-white justify-content-end">
                    <button type="button" class="btn btn-dark rounded-pill px-4 fw-bold" data-bs-dismiss="modal">
                        <i class="bi bi-check-lg me-1"></i> เสร็จสิ้น
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== SLIP MODAL ===== -->
    <div class="modal fade" id="slipModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content rounded-4 border-0 shadow-lg">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="slipModalTitle">ตรวจสอบสลิปโอนเงิน</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body text-center p-4">
                    <img id="slipModalImg" src="" style="max-height:70vh; width:100%; object-fit:contain; border-radius:14px; box-shadow:0 8px 32px rgba(0,0,0,.15);" alt="สลิปโอนเงิน">
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">ปิดหน้าต่าง</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Switch Tab Function (จำ tab ล่าสุดลงใน localStorage และ URL)
        function switchTab(tabName) {
            localStorage.setItem('orders_active_tab', tabName);

            const url = new URL(window.location.href);
            url.searchParams.set('tab', tabName);
            window.history.replaceState({}, '', url.toString());

            document.querySelectorAll('.tab-pane').forEach(el => el.style.display = 'none');
            document.querySelectorAll('.status-tab-btn').forEach(btn => {
                btn.classList.remove('active-pending', 'active-cooking');
            });

            const targetPane = document.getElementById('tab-' + tabName);
            if (targetPane) targetPane.style.display = 'block';

            const btnMap = { pending: 0, cooking: 1 };
            const btns = document.querySelectorAll('.status-tab-btn');
            if (btns[btnMap[tabName]] !== undefined) {
                btns[btnMap[tabName]].classList.add('active-' + tabName);
            }
        }

        function getCsrfToken() {
            const meta = document.querySelector('meta[name="csrf-token"]');
            return (meta && meta.getAttribute('content')) || '<?= csrf_token(); ?>';
        }

        async function parseJsonSafe(res) {
            const text = await res.text();
            try {
                return JSON.parse(text);
            } catch (e) {
                return { success: false, status: res.status, message: res.status === 401 || res.status === 403 ? 'Session หมดอายุ กรุณารีเฟรชหน้าเว็บแล้วลองใหม่' : 'เซิร์ฟเวอร์ตอบกลับผิดพลาด (HTTP ' + res.status + ')' };
            }
        }

        // Quick Update Status via AJAX (ติ๊กเปลี่ยนสถานะทันที)
        function quickUpdateStatus(orderId, newStatus, btnElement) {
            if (newStatus === 'cancelled' && !confirm('ยืนยันยกเลิกออเดอร์ #' + orderId + '?')) {
                return;
            }

            const token = getCsrfToken();
            const formData = new FormData();
            formData.append('ajax_update_status', '1');
            formData.append('order_id', orderId);
            formData.append('status', newStatus);
            formData.append('csrf_token', token);

            fetch('admin_orders.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-Token': token,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: formData
            })
            .then(parseJsonSafe)
            .then(data => {
                if (data && data.success) {
                    if (btnElement) {
                        const group = btnElement.closest('.status-ticker-group');
                        if (group) {
                            group.querySelectorAll('.status-tick-btn').forEach(b => {
                                b.classList.remove('active-pending', 'active-cooking', 'active-completed', 'active-cancelled');
                            });
                        }
                        btnElement.classList.add('active-' + newStatus);
                    } else {
                        const card = document.getElementById('order-card-' + orderId);
                        if (card) {
                            const btnTarget = card.querySelector('.status-btn-' + newStatus);
                            if (btnTarget) {
                                const group = btnTarget.closest('.status-ticker-group');
                                if (group) {
                                    group.querySelectorAll('.status-tick-btn').forEach(b => {
                                        b.classList.remove('active-pending', 'active-cooking', 'active-completed', 'active-cancelled');
                                    });
                                }
                                btnTarget.classList.add('active-' + newStatus);
                            }
                        }
                    }

                    // ลบแจ้งเตือนเวลาตักอาหารของออเดอร์นี้ออกทันทีเมื่อเสร็จแล้ว
                    if (newStatus === 'completed' && window.dismissPickupAlert) {
                        window.dismissPickupAlert(orderId);
                    }

                    const card = document.getElementById('order-card-' + orderId);
                    if (card) {
                        card.className = 'order-row-card status-' + newStatus;
                        
                        // ตรวจสอบว่าแท็บปัจจุบันคืออะไร
                        const urlParams = new URLSearchParams(window.location.search);
                        const currentTab = (urlParams.get('tab') || 'active').toLowerCase();

                        let shouldRemove = false;
                        if (currentTab === 'active' && (newStatus === 'completed' || newStatus === 'cancelled')) {
                            shouldRemove = true;
                        } else if (currentTab === 'pending' && newStatus !== 'pending') {
                            shouldRemove = true;
                        } else if (currentTab === 'cooking' && newStatus !== 'cooking') {
                            shouldRemove = true;
                        } else if (currentTab === 'completed' && newStatus !== 'completed') {
                            shouldRemove = true;
                        } else if (currentTab === 'cancelled' && newStatus !== 'cancelled') {
                            shouldRemove = true;
                        }

                        if (shouldRemove) {
                            card.style.transition = 'all 0.35s ease';
                            card.style.opacity = '0';
                            card.style.transform = 'scale(0.96)';
                            setTimeout(() => {
                                card.remove();
                                if (document.querySelectorAll('.order-row-card').length === 0) {
                                    window.location.reload();
                                } else {
                                    refreshOrdersSmart();
                                }
                            }, 350);
                        } else {
                            refreshOrdersSmart();
                        }
                    }

                    if (window.playFoodReadySound && newStatus === 'completed') {
                        window.playFoodReadySound();
                    }
                } else {
                    alert('เกิดข้อผิดพลาดในการอัปเดตสถานะ: ' + (data.message || ''));
                }
            })
            .catch(err => {
                console.error("AJAX Update error:", err);
                alert("ไม่สามารถเชื่อมต่อระบบได้");
            });
        }

        function sendRealtimeAnnouncementPrompt() {
            const title = prompt('หัวข้อประกาศถึงลูกค้า (เช่น แจ้งโปรโมชั่น / แจ้งคิวอาหาร):', '📢 ประกาศจากร้าน TwoFood');
            if (!title || !title.trim()) return;
            const message = prompt('ข้อความประกาศ:');
            if (!message || !message.trim()) return;
            const token = getCsrfToken();
            const fd = new FormData();
            fd.append('action', 'create');
            fd.append('title', title.trim());
            fd.append('message', message.trim());
            fd.append('level', 'info');
            fd.append('csrf_token', token);
            fetch('announcements.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-Token': token,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: fd
            })
            .then(parseJsonSafe)
            .then(data => {
                if (data && data.success) {
                    alert('✅ ส่งประกาศถึงลูกค้าแบบ Real-time เรียบร้อยแล้ว');
                } else {
                    alert((data && data.message) || 'ไม่สามารถส่งประกาศได้');
                }
            })
            .catch(() => alert('ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้'));
        }

        function toggleStoreOpenStatus(btn) {
            if (!btn) return;
            const currentlyOpen = btn.getAttribute('data-is-open') === '1';
            const nextOpen = !currentlyOpen;
            if (!nextOpen && !confirm('ยืนยันปิดร้านชั่วคราว? ลูกค้าจะไม่สามารถกดสั่งอาหารใหม่ได้จนกว่าจะเปิดร้านอีกครั้ง')) {
                return;
            }
            btn.disabled = true;
            const token = getCsrfToken();
            const fd = new FormData();
            fd.append('is_open', nextOpen ? '1' : '0');
            fd.append('csrf_token', token);

            fetch('store_status.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-Token': token,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: fd
            })
            .then(parseJsonSafe)
            .then(data => {
                if (data && data.success) {
                    const isOpen = !!data.is_open;
                    btn.setAttribute('data-is-open', isOpen ? '1' : '0');
                    btn.classList.toggle('btn-success', isOpen);
                    btn.classList.toggle('btn-danger', !isOpen);
                    const iconEl = btn.querySelector('i');
                    const spanEl = btn.querySelector('span');
                    if (iconEl) iconEl.className = 'bi ' + (isOpen ? 'bi-shop' : 'bi-shop-window');
                    if (spanEl) spanEl.textContent = isOpen ? '🟢 ร้านเปิดอยู่ (กดปิดร้าน)' : '🔴 ร้านปิดอยู่ (กดเปิดร้าน)';
                } else {
                    alert((data && data.message) || 'ไม่สามารถเปลี่ยนสถานะร้านได้');
                }
            })
            .catch(() => alert('ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้'))
            .finally(() => { btn.disabled = false; });
        }

        // Toggle Food Availability via AJAX (เปิด/ปิดเมนูประจำวัน)
        function toggleFoodAvailability(foodId, checkboxEl) {
            const isAvailable = checkboxEl.checked ? 1 : 0;
            const labelEl = document.getElementById('food-switch-label-' + foodId);

            if (labelEl) {
                labelEl.innerHTML = isAvailable ? '<span class="text-success">เปิดขาย</span>' : '<span class="text-secondary">ปิดขาย</span>';
            }

            const formData = new FormData();
            formData.append('ajax_toggle_food_availability', '1');
            formData.append('food_id', foodId);
            formData.append('is_available', isAvailable);
            formData.append('csrf_token', '<?= csrf_token(); ?>');

            fetch('admin_orders.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': '<?= csrf_token(); ?>' },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    alert('เกิดข้อผิดพลาดในการเปลี่ยนสถานะเมนู');
                    checkboxEl.checked = !checkboxEl.checked;
                }
            })
            .catch(err => {
                console.error("Toggle food availability error:", err);
                checkboxEl.checked = !checkboxEl.checked;
            });
        }

        // Show slip modal
        function showSlip(imgSrc, orderId, name) {
            if (typeof window.openTwoFoodSlipViewer === 'function') {
                window.openTwoFoodSlipViewer(imgSrc, orderId, name);
                return;
            }
            document.getElementById('slipModalImg').src = imgSrc;
            document.getElementById('slipModalTitle').innerText = 'สลิปออเดอร์ #' + orderId + ' - คุณ' + name;
            new bootstrap.Modal(document.getElementById('slipModal')).show();
        }

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }

        const categoryLabelsMap = {
            'main': '🍚 ของคาว / อาหารหลัก',
            'drink': '🥤 น้ำ / เครื่องดื่ม',
            'dessert': '🧁 ของหวาน',
            'snack': '🍟 สแน็ค / ทานเล่น',
            'set': '🎁 เซ็ตสุดคุ้ม'
        };

        function reloadTodayMenuModal() {
            fetch('admin_orders.php?ajax_get_today_foods=1')
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    renderTodayMenuModalContent(data.foods);
                }
            })
            .catch(err => console.error("Error reloading modal foods:", err));
        }

        function renderTodayMenuModalContent(foods) {
            const container = document.getElementById('today-foods-list-container');
            if (!container) return;

            if (!foods || foods.length === 0) {
                container.innerHTML = '<div class="col-12 text-center py-4 text-muted">ไม่พบรายการอาหารในระบบ</div>';
                return;
            }

            const foodImgBase = <?= json_encode(get_food_image_base_url()); ?>;
            const foodImgPlaceholder = <?= json_encode(FOOD_IMAGE_PLACEHOLDER); ?>;
            let html = '';
            foods.forEach(f => {
                const fid = f.food_id;
                const fname = escapeHtml(f.food_name);
                const fprice = parseFloat(f.price).toFixed(2);
                let fimg = foodImgPlaceholder;
                if (f.image && f.image.trim() !== '') {
                    const rawImg = f.image.trim();
                    fimg = rawImg.startsWith('http') ? rawImg : (foodImgBase.replace(/\/+$/, '') + '/' + encodeURIComponent(rawImg.split('/').pop()));
                }
                const isOn = (f.is_available == 1 || f.is_available === null || f.is_available === undefined);
                const catName = categoryLabelsMap[f.category] || '🍽️ เมนูทั่วไป';

                html += `
                <div class="col-12 col-md-6">
                    <div class="card border-0 shadow-sm rounded-3 p-3 bg-white d-flex flex-row align-items-center justify-content-between gap-3">
                        <div class="d-flex align-items-center gap-3">
                            <img src="${fimg}" class="rounded-3" style="width:48px; height:48px; aspect-ratio:1/1; object-fit:cover; object-position:center;" onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                            <div>
                                <div class="fw-bold text-dark fs-6">${fname}</div>
                                <div class="d-flex align-items-center gap-2 mt-1">
                                    <span class="text-danger fw-bold font-monospace small">${fprice} ฿</span>
                                    <span class="badge bg-light text-muted border px-2" style="font-size:.68rem;">${catName}</span>
                                </div>
                            </div>
                        </div>
                        <div class="form-check form-switch fs-4 mb-0 me-1">
                            <input class="form-check-input cursor-pointer" type="checkbox" role="switch" id="food-switch-${fid}"
                                   ${isOn ? 'checked' : ''} onchange="toggleFoodAvailability(${fid}, this)">
                            <label class="form-check-label d-block text-center mt-1" id="food-switch-label-${fid}" style="font-size:.72rem; font-weight:700;">
                                ${isOn ? '<span class="text-success">เปิดขาย</span>' : '<span class="text-secondary">ปิดขาย</span>'}
                            </label>
                        </div>
                    </div>
                </div>`;
            });
            container.innerHTML = html;
        }

        // =========================================================================
        // UI State Persistence (จำแผนที่ย่อที่เปิด, ตำแหน่ง/ซูม, ตัวกรองส่ง/รับเอง, scroll)
        // =========================================================================
        const UI_STATE_KEY = 'twofood_admin_orders_ui_v1';
        const orderMiniMaps = {};

        function loadUiState() {
            try {
                const raw = sessionStorage.getItem(UI_STATE_KEY);
                const parsed = raw ? JSON.parse(raw) : {};
                return {
                    openMaps: parsed.openMaps && typeof parsed.openMaps === 'object' ? parsed.openMaps : {},
                    deliveryFilter: ['all', 'delivery', 'pickup'].includes(parsed.deliveryFilter) ? parsed.deliveryFilter : 'all',
                    scrollY: typeof parsed.scrollY === 'number' ? parsed.scrollY : 0
                };
            } catch (e) {
                return { openMaps: {}, deliveryFilter: 'all', scrollY: 0 };
            }
        }

        function saveUiState(state) {
            try {
                sessionStorage.setItem(UI_STATE_KEY, JSON.stringify(state));
            } catch (e) {}
        }

        let currentOrderSearch = '';

        function toggleInlineOrderSearch() {
            const wrap = document.getElementById('tfInlineSearchWrap');
            const btn = document.getElementById('tfSearchToggleBtn');
            const input = document.getElementById('mobileOrderSearch');
            if (!wrap) return;
            const willShow = !wrap.classList.contains('show');
            wrap.classList.toggle('show', willShow);
            if (btn) btn.classList.toggle('active', willShow);
            if (willShow && input) {
                setTimeout(() => input.focus(), 50);
            } else if (!willShow && input && input.value !== '') {
                syncOrderSearch('');
            }
        }

        function syncOrderSearch(val) {
            currentOrderSearch = (val || '').trim().toLowerCase();
            const desktopInput = document.getElementById('desktopOrderSearch');
            const mobileInput = document.getElementById('mobileOrderSearch');
            if (desktopInput && desktopInput.value !== val) desktopInput.value = val;
            if (mobileInput && mobileInput.value !== val) mobileInput.value = val;
            applyDeliveryFilter();
        }

        function setDeliveryFilter(filterType) {
            const state = loadUiState();
            state.deliveryFilter = filterType;
            saveUiState(state);
            applyDeliveryFilter();
        }

        function applyDeliveryFilter() {
            const state = loadUiState();
            const activeFilter = state.deliveryFilter || 'all';
            const delLabelMap = {
                'all': '📦 ทั้งหมด',
                'delivery': '🛵 เฉพาะส่ง',
                'pickup': '🏪 เฉพาะรับเอง'
            };

            const btnLabelEl = document.getElementById('deliveryFilterBtnLabel');
            if (btnLabelEl) {
                btnLabelEl.textContent = delLabelMap[activeFilter] || '📦 ทั้งหมด';
            }

            document.querySelectorAll('#deliveryTypeFilterGroup [data-del-filter]').forEach(btn => {
                const f = btn.getAttribute('data-del-filter');
                const chk = btn.querySelector('.del-check-icon');
                if (f === activeFilter) {
                    btn.style.background = '#f5f3ff';
                    btn.style.color = '#6d28d9';
                    if (chk) chk.style.display = 'inline';
                } else {
                    btn.style.background = '';
                    btn.style.color = '';
                    if (chk) chk.style.display = 'none';
                }
            });

            document.querySelectorAll('#ordersListContainer .order-row-card').forEach(card => {
                const dt = card.getAttribute('data-delivery-type') || 'pickup';
                const haystack = (card.getAttribute('data-search') || '').toLowerCase();
                const matchDelivery = (activeFilter === 'all' || dt === activeFilter);
                const matchSearch = (currentOrderSearch === '' || haystack.includes(currentOrderSearch));
                if (matchDelivery && matchSearch) {
                    card.style.display = '';
                } else {
                    card.style.display = 'none';
                }
            });
        }

        function buildPopupNode(custName) {
            const wrap = document.createElement('div');
            const label = document.createElement('strong');
            label.textContent = 'จัดส่งให้: ';
            const nameSpan = document.createElement('span');
            nameSpan.textContent = custName || 'ลูกค้า';
            wrap.appendChild(label);
            wrap.appendChild(nameSpan);
            return wrap;
        }

        function openOrderMiniMap(orderId, lat, lng, custName, viewLat, viewLng, viewZoom) {
            const mapEl = document.getElementById('mini_map_' + orderId);
            if (!mapEl) return;

            mapEl.classList.remove('d-none');

            const state = loadUiState();
            const saved = state.openMaps[orderId];
            const initLat = (typeof viewLat === 'number') ? viewLat : (saved && typeof saved.viewLat === 'number' ? saved.viewLat : lat);
            const initLng = (typeof viewLng === 'number') ? viewLng : (saved && typeof saved.viewLng === 'number' ? saved.viewLng : lng);
            const initZoom = (typeof viewZoom === 'number') ? viewZoom : (saved && typeof saved.zoom === 'number' ? saved.zoom : 16);

            state.openMaps[orderId] = {
                lat: lat,
                lng: lng,
                custName: custName || 'ลูกค้า',
                viewLat: initLat,
                viewLng: initLng,
                zoom: initZoom
            };
            saveUiState(state);

            if (!orderMiniMaps[orderId] && !mapEl._leaflet_id && typeof L !== 'undefined') {
                setTimeout(() => {
                    if (orderMiniMaps[orderId] || mapEl._leaflet_id) return;
                    try {
                        const m = L.map('mini_map_' + orderId, { maxZoom: 19 }).setView([initLat, initLng], initZoom);
                        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom: 19,
                            attribution: '&copy; OpenStreetMap contributors'
                        }).addTo(m);
                        const marker = L.marker([lat, lng]).addTo(m);
                        marker.bindPopup(buildPopupNode(custName)).openPopup();

                        const persistView = () => {
                            const s = loadUiState();
                            if (s.openMaps[orderId]) {
                                const c = m.getCenter();
                                s.openMaps[orderId].viewLat = c.lat;
                                s.openMaps[orderId].viewLng = c.lng;
                                s.openMaps[orderId].zoom = m.getZoom();
                                saveUiState(s);
                            }
                        };
                        m.on('moveend', persistView);
                        m.on('zoomend', persistView);

                        orderMiniMaps[orderId] = m;
                    } catch (e) {
                        console.error('Error init mini map:', e);
                    }
                }, 80);
            } else if (orderMiniMaps[orderId]) {
                setTimeout(() => { orderMiniMaps[orderId].invalidateSize(); }, 80);
            }
        }

        // ฟังก์ชันเปิด/ปิดแผนที่ย่อสำหรับออเดอร์จัดส่ง
        function toggleOrderMiniMap(orderId, lat, lng, custName) {
            const mapEl = document.getElementById('mini_map_' + orderId);
            if (!mapEl) return;
            if (mapEl.classList.contains('d-none')) {
                openOrderMiniMap(orderId, lat, lng, custName);
            } else {
                mapEl.classList.add('d-none');
                const state = loadUiState();
                delete state.openMaps[orderId];
                saveUiState(state);
            }
        }

        function restoreOpenMiniMaps() {
            const state = loadUiState();
            Object.keys(state.openMaps).forEach(oid => {
                const info = state.openMaps[oid];
                const mapEl = document.getElementById('mini_map_' + oid);
                if (mapEl && info) {
                    openOrderMiniMap(oid, info.lat, info.lng, info.custName, info.viewLat, info.viewLng, info.zoom);
                }
            });
        }

        function destroyMiniMap(orderId) {
            if (orderMiniMaps[orderId]) {
                try { orderMiniMaps[orderId].remove(); } catch (e) {}
                delete orderMiniMaps[orderId];
            }
        }

        // Smart Differential Refresh: อัปเดตเฉพาะการ์ดที่เปลี่ยน ไม่ทำลายแผนที่ย่อที่เปิดค้างไว้
        let isRefreshingOrders = false;
        async function refreshOrdersSmart() {
            if (isRefreshingOrders) return;
            isRefreshingOrders = true;
            try {
                const res = await fetch(window.location.href, {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (!res.ok) return;
                const htmlText = await res.text();
                const doc = new DOMParser().parseFromString(htmlText, 'text/html');

                const newCsrfMeta = doc.querySelector('meta[name="csrf-token"]');
                const curCsrfMeta = document.querySelector('meta[name="csrf-token"]');
                if (newCsrfMeta && curCsrfMeta && newCsrfMeta.getAttribute('content')) {
                    curCsrfMeta.setAttribute('content', newCsrfMeta.getAttribute('content'));
                }

                // อัปเดตตัวเลขและแท็บสถานะ
                const newTabs = doc.getElementById('ordersTabsBar');
                const curTabs = document.getElementById('ordersTabsBar');
                if (newTabs && curTabs && curTabs.innerHTML !== newTabs.innerHTML) {
                    curTabs.innerHTML = newTabs.innerHTML;
                }
                const newDoneBadge = doc.getElementById('count-done-badge');
                const curDoneBadge = document.getElementById('count-done-badge');
                if (newDoneBadge && curDoneBadge) {
                    curDoneBadge.textContent = newDoneBadge.textContent;
                }

                // เปรียบเทียบการ์ดออเดอร์ทีละใบ
                const newList = doc.getElementById('ordersListContainer');
                const curList = document.getElementById('ordersListContainer');
                if (!newList || !curList) return;

                const newCards = Array.from(newList.querySelectorAll(':scope > .order-row-card'));
                if (newCards.length === 0) {
                    Object.keys(orderMiniMaps).forEach(destroyMiniMap);
                    curList.innerHTML = newList.innerHTML;
                    return;
                }

                // ลบ empty-state เดิมถ้ามีออเดอร์เข้ามาใหม่
                const oldEmpty = curList.querySelector(':scope > .empty-state');
                if (oldEmpty) oldEmpty.remove();

                const newIds = new Set(newCards.map(c => c.getAttribute('data-order-id')));
                // ลบการ์ดที่ไม่อยู่ในแท็บนี้แล้ว
                Array.from(curList.querySelectorAll(':scope > .order-row-card')).forEach(oldCard => {
                    const oid = oldCard.getAttribute('data-order-id');
                    if (!newIds.has(oid)) {
                        destroyMiniMap(oid);
                        oldCard.remove();
                    }
                });

                // แทรกหรืออัปเดตเฉพาะการ์ดที่เปลี่ยนจริง
                let prevNode = null;
                newCards.forEach(newCard => {
                    const oid = newCard.getAttribute('data-order-id');
                    const newSig = newCard.getAttribute('data-sig');
                    const existing = curList.querySelector(':scope > .order-row-card[data-order-id="' + oid + '"]');

                    let nodeToKeep;
                    if (existing && existing.getAttribute('data-sig') === newSig) {
                        // ข้อมูลไม่เปลี่ยน: คง DOM เดิมไว้ (แผนที่ที่เปิดอยู่จะไม่กระพริบหรือปิด)
                        nodeToKeep = existing;
                    } else {
                        if (existing) {
                            destroyMiniMap(oid);
                            const imported = document.importNode(newCard, true);
                            existing.replaceWith(imported);
                            nodeToKeep = imported;
                        } else {
                            nodeToKeep = document.importNode(newCard, true);
                        }
                    }

                    // จัดลำดับให้ตรงกับผลลัพธ์ล่าสุด
                    if (prevNode === null) {
                        if (curList.firstElementChild !== nodeToKeep) {
                            curList.insertBefore(nodeToKeep, curList.firstElementChild);
                        }
                    } else if (prevNode.nextElementSibling !== nodeToKeep) {
                        curList.insertBefore(nodeToKeep, prevNode.nextElementSibling);
                    }
                    prevNode = nodeToKeep;
                });

                applyDeliveryFilter();
                restoreOpenMiniMaps();
            } catch (e) {
                console.warn('Smart refresh error:', e);
            } finally {
                isRefreshingOrders = false;
            }
        }

        // Auto refresh ทุก 5 วินาที (หากไม่ได้เปิดแชท, Modal หรือกำลังพิมพ์ค้นหาค้างอยู่)
        document.addEventListener('DOMContentLoaded', () => {
            const todayModal = document.getElementById('todayMenuModal');
            if (todayModal) {
                todayModal.addEventListener('show.bs.modal', reloadTodayMenuModal);
            }

            applyDeliveryFilter();
            restoreOpenMiniMaps();

            const notifDropdownEl = document.getElementById('admin-notif-dropdown');
            if (notifDropdownEl && window.innerWidth <= 767 && notifDropdownEl.parentElement !== document.body) {
                document.body.appendChild(notifDropdownEl);
            }

            const savedState = loadUiState();
            if (savedState.scrollY > 0) {
                setTimeout(() => { window.scrollTo(0, savedState.scrollY); }, 60);
            }

            let scrollTimer = null;
            window.addEventListener('scroll', () => {
                clearTimeout(scrollTimer);
                scrollTimer = setTimeout(() => {
                    const s = loadUiState();
                    s.scrollY = window.scrollY || 0;
                    saveUiState(s);
                }, 150);
            }, { passive: true });

            setInterval(() => {
                const isChatActive = document.getElementById('tf-chat-drawer') && document.getElementById('tf-chat-drawer').classList.contains('active');
                const isModalOpen = !!document.querySelector('.modal.show');
                const isSearching = document.activeElement && document.activeElement.classList.contains('adm-d-search-input');
                if (!isChatActive && !isModalOpen && !isSearching) {
                    refreshOrdersSmart();
                }
            }, 5000);
        });
    </script>
    <script src="<?= htmlspecialchars(asset_url('assets/js/slip-viewer.js')); ?>"></script>
    <script src="assets/js/chat.js?v=20261210"></script>
    <script src="assets/js/admin-notifications.js?v=20261210"></script>
    <script src="assets/js/admin-pickup-alerts.js?v=20261210"></script>
</body>
</html>