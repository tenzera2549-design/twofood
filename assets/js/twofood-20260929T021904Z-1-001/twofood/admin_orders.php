<?php
session_start();
require_once 'condb.php';

// ตรวจสอบสิทธิ์ Admin (สำหรับเปิดใช้งานหน้าออเดอร์ห้องครัว)
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    if (isset($_POST['ajax_update_status']) || isset($_POST['ajax_toggle_food_availability'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit();
    }
    header("Location: login.php");
    exit();
}

// --- AJAX Toggle Food Availability Handler (เปิด/ปิดเมนูประจำวัน) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_toggle_food_availability'])) {
    header('Content-Type: application/json');
    $food_id = intval($_POST['food_id'] ?? 0);
    $is_available = intval($_POST['is_available'] ?? 0);

    if ($food_id > 0) {
        try {
            $stmt = $conn->prepare("UPDATE foods SET is_available = ? WHERE food_id = ?");
            $stmt->execute([$is_available, $food_id]);
            echo json_encode(['success' => true, 'food_id' => $food_id, 'is_available' => $is_available]);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
    }
    exit();
}

// --- AJAX Update Status Handler (เปลี่ยนสถานะออเดอร์) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_update_status'])) {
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
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
    }
    exit();
}

// --- Traditional POST Update Status Handler ---
if (isset($_POST['update_status'])) {
    $order_id   = intval($_POST['order_id']);
    $new_status = $_POST['status'];

    $stmt = $conn->prepare("UPDATE orders SET status = ? WHERE order_id = ?");
    $stmt->execute([$new_status, $order_id]);

    $redirect_tab = $_POST['current_tab'] ?? 'pending';
    header("Location: admin_orders.php?tab=" . urlencode($redirect_tab) . "&filter_date=" . urlencode($_POST['filter_date'] ?? 'all') . "&custom_date=" . urlencode($_POST['custom_date'] ?? ''));
    exit();
}

// --- Query ดึงออเดอร์ที่ยังทำไม่เสร็จทั้งหมด (pending, paid, cooking) โดยไม่จำกัดวันที่ ---
$sql_active = "SELECT 
    o.order_id,
    o.status,
    o.pickup_time,
    o.slip_image,
    o.created_at,
    o.total_amount,
    CASE 
        WHEN o.customer_name IS NOT NULL AND o.customer_name != '' THEN o.customer_name
        WHEN u.fullname IS NOT NULL AND u.fullname != '' THEN u.fullname
        ELSE 'ลูกค้าทั่วไป'
    END AS display_name,
    GROUP_CONCAT(f.food_name ORDER BY f.food_name SEPARATOR ', ') AS food_items,
    GROUP_CONCAT(CONCAT(od.quantity) ORDER BY f.food_name SEPARATOR ', ') AS quantities,
    SUM(od.quantity * od.price) AS total_price
FROM orders o
LEFT JOIN users u ON o.user_id = u.user_id
LEFT JOIN order_details od ON o.order_id = od.order_id
LEFT JOIN foods f ON od.food_id = f.food_id
WHERE o.status IS NULL OR LOWER(o.status) NOT IN ('completed', 'cancelled', 'finished', 'done', 'เสร็จแล้ว')
GROUP BY o.order_id, o.status, o.pickup_time, o.slip_image, o.created_at, o.total_amount, o.customer_name, u.fullname
ORDER BY o.created_at ASC";

try {
    $stmt_active = $conn->query($sql_active);
    $orders_active = $stmt_active->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $orders_active = [];
}

// นับจำนวนออเดอร์ที่ทำเสร็จแล้วเพื่อแสดงบน Badge ปุ่ม Topbar
try {
    $stmt_done_count = $conn->query("SELECT COUNT(DISTINCT order_id) FROM orders WHERE status IN ('completed', 'cancelled')");
    $count_done = (int)$stmt_done_count->fetchColumn();
} catch (Exception $e) {
    $count_done = 0;
}

// ดึงรายการอาหารทั้งหมดสำหรับ Modal ติ๊กเลือกเมนูเปิดขายประจำวัน
try {
    $stmt_foods_list = $conn->query("SELECT * FROM foods ORDER BY category ASC, food_id DESC");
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
    <title>📋 ระบบจัดการออเดอร์ห้องครัว - TwoFood</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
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
            min-height: 100vh;
        }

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
    </style>
</head>
<body>

    <!-- ===== TOP BAR ===== -->
    <div class="orders-topbar">
        <div class="container d-flex align-items-center justify-content-between flex-wrap gap-2">
            <a href="admin_orders.php" class="brand">
                🍔 TwoFood <span class="badge-tag">ระบบจัดการออเดอร์</span>
            </a>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="text-white-50 small d-flex align-items-center gap-2 me-2">
                    <span class="refresh-dot"></span> อัปเดตสดทุก 30 วิ
                </span>

                <!-- ปุ่มเปิดหน้าออเดอร์เสร็จสิ้น -->
                <a href="admin_orders_done.php" class="btn btn-outline-success btn-sm fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1">
                    <i class="bi bi-check2-circle fs-6"></i> ออเดอร์เสร็จสิ้น
                    <span class="badge bg-success text-white rounded-pill ms-1" id="count-done-badge"><?= $count_done ?></span>
                </a>

                <!-- ปุ่มติ๊กเลือกเมนูประจำวัน -->
                <button type="button" class="btn btn-warning btn-sm fw-bold rounded-pill px-3 shadow-sm d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#todayMenuModal">
                    <i class="bi bi-card-checklist fs-6"></i> 🍱 ติ๊กเลือกเมนูขายวันนี้
                </button>

                <!-- Admin Notification Bell -->
                <div class="position-relative" id="admin-notif-wrap">
                    <button id="admin-notif-btn" onclick="toggleAdminNotifCenter()" class="btn btn-outline-warning btn-sm fw-semibold rounded-pill px-3 position-relative" title="การแจ้งเตือนออเดอร์เข้า">
                        <i class="bi bi-bell-fill me-1"></i> แจ้งเตือน
                        <span id="admin-notif-count-badge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.65rem;display:none;">0</span>
                    </button>
                    <!-- Notification Dropdown Menu -->
                    <div id="admin-notif-dropdown" style="display:none; position:absolute; right:0; top:calc(100% + 8px); width:340px; background:#fff; border-radius:16px; box-shadow:0 8px 32px rgba(0,0,0,.25); z-index:99999; font-family:'Prompt',sans-serif; overflow:hidden;">
                        <div style="background:linear-gradient(135deg,#0f172a,#1e293b); color:#fff; padding:12px 16px; font-weight:700; font-size:.95rem; display:flex; align-items:center; justify-content:space-between;">
                            <span><i class="bi bi-bell-fill text-warning me-2"></i>การแจ้งเตือนออเดอร์ใหม่</span>
                            <button onclick="clearAdminNotifHistory()" style="background:rgba(255,255,255,.15); border:none; color:#fff; border-radius:6px; padding:2px 8px; font-size:.72rem; cursor:pointer;">ล้าง</button>
                        </div>
                        <div id="admin-notif-list" style="max-height:340px; overflow-y:auto; padding:6px 0;">
                            <div class="text-center py-4 text-muted small" id="admin-notif-empty"><i class="bi bi-check2-all d-block fs-3 mb-1"></i>ไม่มีการแจ้งเตือนใหม่</div>
                        </div>
                    </div>
                </div>

                <button id="btn-admin-sound-test" class="btn btn-outline-warning btn-sm fw-semibold rounded-pill px-3" title="ทดสอบเสียงแจ้งเตือน">
                    <i class="bi bi-volume-up-fill me-1"></i> 🔊 ทดสอบเสียง
                </button>
                
                <a href="logout.php" class="btn btn-outline-light btn-sm rounded-pill px-3">
                    <i class="bi bi-box-arrow-right"></i> ออกจากระบบ
                </a>
            </div>
        </div>
    </div>

    <!-- ===== MAIN CONTENT CONTAINER ===== -->
    <div class="container my-4" style="max-width: 1000px;">

        <!-- Helper Function to Render an Order Row (เรียงลงมา) -->
        <?php
        function renderOrderRow($row, $current_filter, $custom_date) {
            $order_id   = $row['order_id'];
            $status     = $row['status'];
            $cust_name  = htmlspecialchars($row['display_name']);
            $pickup     = !empty($row['pickup_time']) ? date('H:i', strtotime($row['pickup_time'])) : '';
            $created    = !empty($row['created_at']) ? date('H:i', strtotime($row['created_at'])) : '';
            $total_price= number_format($row['total_price'] ?? $row['total_amount'], 2);
            $slip_img   = $row['slip_image'] ?? '';

            // อาหารรวมกันในบรรทัดเดียวกัน
            $foods = explode(', ', $row['food_items'] ?? '');
            $qtys  = explode(', ', $row['quantities'] ?? '');
            ?>
            <div class="order-row-card status-<?= $status ?>" id="order-card-<?= $order_id ?>">
                <!-- Header Strip -->
                <div class="order-header-strip">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="order-id-badge">#<?= $order_id ?></span>
                        <span class="customer-pill"><i class="bi bi-person-fill text-muted me-1"></i><?= $cust_name ?></span>
                        <?php if ($pickup): ?>
                        <span class="time-badge pickup">
                            <i class="bi bi-clock-fill me-1"></i>เวลารับ <?= $pickup ?> น.
                        </span>
                        <?php endif; ?>
                        <?php if ($created): ?>
                        <span class="time-badge">
                            <i class="bi bi-calendar3 me-1"></i>สั่งเมื่อ <?= $created ?> น.
                        </span>
                        <?php endif; ?>
                    </div>

                    <!-- Slip & Total Price -->
                    <div class="d-flex align-items-center gap-3">
                        <div class="fw-bold fs-5 text-danger font-monospace"><?= $total_price ?> ฿</div>
                        <?php if (!empty($slip_img)): ?>
                        <button type="button" class="slip-preview-btn" onclick="showSlip('uploads/slips/<?= htmlspecialchars($slip_img) ?>', '<?= $order_id ?>', '<?= addslashes($cust_name) ?>')">
                            <img src="uploads/slips/<?= htmlspecialchars($slip_img) ?>" class="slip-preview-img" title="คลิกเพื่อดูสลิป">
                        </button>
                        <?php else: ?>
                        <span class="badge bg-secondary-subtle text-secondary border small">ไม่มีสลิป</span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Body Content -->
                <div class="order-body-content d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                    <!-- Food items list -->
                    <div class="flex-grow-1">
                        <div class="food-items-summary">
                            <?php foreach ($foods as $i => $fname): $q = $qtys[$i] ?? 1; ?>
                                <span class="food-tag">
                                    <span><?= htmlspecialchars($fname) ?></span>
                                    <span class="qty">x<?= $q ?></span>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Quick Status Ticker (ติ๊กเลือกสถานะแบบง่ายๆ) -->
                    <div class="flex-shrink-0">
                        <div class="small fw-bold text-muted mb-1 text-md-end"><i class="bi bi-check2-square me-1"></i> ติ๊กเปลี่ยนสถานะ:</div>
                        <div class="status-ticker-group">
                            <button type="button" class="status-tick-btn status-btn-pending <?= in_array($status, ['pending','paid']) ? 'active-pending' : '' ?>"
                                    onclick="quickUpdateStatus(<?= $order_id ?>, 'pending', this)">
                                ⏳ รอดำเนินการ
                            </button>
                            <button type="button" class="status-tick-btn status-btn-cooking <?= $status === 'cooking' ? 'active-cooking' : '' ?>"
                                    onclick="quickUpdateStatus(<?= $order_id ?>, 'cooking', this)">
                                🍳 กำลังทำ
                            </button>
                            <button type="button" class="status-tick-btn status-btn-completed <?= $status === 'completed' ? 'active-completed' : '' ?>"
                                    onclick="quickUpdateStatus(<?= $order_id ?>, 'completed', this)">
                                ✅ เสร็จแล้ว
                            </button>
                            <button type="button" class="status-tick-btn status-btn-cancelled <?= $status === 'cancelled' ? 'active-cancelled' : '' ?>"
                                    onclick="quickUpdateStatus(<?= $order_id ?>, 'cancelled', this)">
                                ❌ ยกเลิก
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <?php
        }
        ?>

        <?php if (empty($orders_active)): ?>
        <div class="empty-state">
            <div class="empty-icon">📋</div>
            <h5 class="fw-bold text-dark mb-1">ไม่มีออเดอร์ที่ค้างอยู่</h5>
            <p class="text-muted small m-0">ออเดอร์ใหม่จะแสดงเรียงที่นี่ทันทีเมื่อมีคำสั่งซื้อเข้ามา</p>
        </div>
        <?php else: ?>
            <?php foreach ($orders_active as $row) renderOrderRow($row, null, null); ?>
        <?php endif; ?>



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
                    
                    <div class="row g-3">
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
                                $fimg = !empty($f['image']) ? 'uploads/' . htmlspecialchars($f['image']) : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';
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

        // Quick Update Status via AJAX (ติ๊กเปลี่ยนสถานะทันที)
        function quickUpdateStatus(orderId, newStatus, btnElement) {
            if (newStatus === 'cancelled' && !confirm('ยืนยันยกเลิกออเดอร์ #' + orderId + '?')) {
                return;
            }

            const formData = new FormData();
            formData.append('ajax_update_status', '1');
            formData.append('order_id', orderId);
            formData.append('status', newStatus);

            fetch('admin_orders.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    const group = btnElement.closest('.status-ticker-group');
                    group.querySelectorAll('.status-tick-btn').forEach(b => {
                        b.classList.remove('active-pending', 'active-cooking', 'active-completed', 'active-cancelled');
                    });
                    btnElement.classList.add('active-' + newStatus);

                    const card = document.getElementById('order-card-' + orderId);
                    if (card) {
                        card.className = 'order-row-card status-' + newStatus;
                        // เมื่อกด "เสร็จแล้ว" หรือ "ยกเลิก" ให้จางหายออกจากหน้างานปัจจุบัน (ย้ายไปหน้าออเดอร์เสร็จสิ้น)
                        if (newStatus === 'completed' || newStatus === 'cancelled') {
                            card.style.transition = 'all 0.4s ease';
                            card.style.opacity = '0';
                            card.style.transform = 'scale(0.96)';
                            setTimeout(() => {
                                card.remove();
                                if (document.querySelectorAll('.order-row-card').length === 0) {
                                    window.location.reload();
                                }
                            }, 400);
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

            fetch('admin_orders.php', {
                method: 'POST',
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
            document.getElementById('slipModalImg').src = imgSrc;
            document.getElementById('slipModalTitle').innerText = 'สลิปออเดอร์ #' + orderId + ' - คุณ' + name;
            new bootstrap.Modal(document.getElementById('slipModal')).show();
        }

        // Auto refresh ทุก 30 วินาที
        document.addEventListener('DOMContentLoaded', () => {
            setTimeout(() => {
                window.location.reload();
            }, 30000);
        });
    </script>
    <script src="assets/js/admin-notifications.js"></script>
</body>
</html>