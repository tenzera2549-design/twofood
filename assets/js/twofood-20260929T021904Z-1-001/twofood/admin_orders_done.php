<?php
session_start();
require_once 'condb.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// --- การจัดการตัวกรองวันที่ ---
$filter      = $_GET['filter_date'] ?? 'today';
$custom_date = trim($_GET['custom_date'] ?? '');
$where_date  = "";
$params      = [];

if (!empty($custom_date)) {
    $where_date = " AND DATE(o.created_at) = ?";
    $params[]   = $custom_date;
    $filter     = 'custom';
} elseif ($filter === 'today') {
    $where_date = " AND DATE(o.created_at) = CURDATE()";
} elseif ($filter === 'yesterday') {
    $where_date = " AND DATE(o.created_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
} elseif ($filter === '7days') {
    $where_date = " AND o.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
}

// --- Query ดึงเฉพาะออเดอร์ที่เสร็จสิ้นหรือยกเลิก ---
$base_sql = "SELECT 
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
WHERE o.status IN ('completed', 'cancelled')" . $where_date . "
GROUP BY o.order_id, o.status, o.pickup_time, o.slip_image, o.created_at, o.total_amount, o.customer_name, u.fullname
ORDER BY o.created_at DESC";

try {
    $stmt = $conn->prepare($base_sql);
    $stmt->execute($params);
    $orders_done = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $orders_done = [];
}

$count_completed = count(array_filter($orders_done, fn($o) => $o['status'] === 'completed'));
$count_cancelled = count(array_filter($orders_done, fn($o) => $o['status'] === 'cancelled'));
$revenue_done    = array_sum(array_column(array_filter($orders_done, fn($o) => $o['status'] === 'completed'), 'total_price'));
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>✅ ออเดอร์เสร็จสิ้น - TwoFood</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body { font-family: 'Prompt', sans-serif; background: #f1f5f9; min-height: 100vh; }

        /* ===== TOP BAR ===== */
        .orders-topbar {
            background: linear-gradient(135deg, #064e3b 0%, #065f46 100%);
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
            background: #10b981;
            color: #fff;
            font-size: .75rem;
            padding: 3px 10px;
            border-radius: 999px;
            font-weight: 700;
        }

        /* ===== STAT PILLS ===== */
        .stat-bar {
            background: #fff;
            border-bottom: 1px solid #e2e8f0;
            padding: 14px 0;
        }
        .stat-item {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .stat-icon {
            width: 42px; height: 42px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
            flex-shrink: 0;
        }
        .si-green  { background: #d1fae5; color: #059669; }
        .si-red    { background: #fee2e2; color: #dc2626; }
        .si-purple { background: #ede9fe; color: #7c3aed; }

        /* ===== FILTER BAR ===== */
        .filter-bar {
            background: #fff;
            border-radius: 16px;
            padding: 14px 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.05);
            margin-bottom: 20px;
        }

        /* ===== ORDER CARD ===== */
        .order-row-card {
            background: #fff;
            border-radius: 18px;
            border: 2px solid #e2e8f0;
            box-shadow: 0 2px 12px rgba(0,0,0,.04);
            margin-bottom: 14px;
            overflow: hidden;
            transition: box-shadow .2s;
        }
        .order-row-card:hover { box-shadow: 0 6px 20px rgba(0,0,0,.08); }
        .order-row-card.status-completed { border-left: 8px solid #10b981; }
        .order-row-card.status-cancelled { border-left: 8px solid #ef4444; opacity: .8; }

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
        .order-id-badge { font-size: 1.1rem; font-weight: 800; color: #0f172a; }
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
            background: #f1f5f9;
            border: 1px solid #e2e8f0;
            border-radius: 999px;
            padding: 3px 12px;
            font-weight: 600;
            color: #64748b;
        }
        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 5px 14px;
            font-size: .85rem;
            font-weight: 700;
        }
        .sp-completed { background: #d1fae5; color: #065f46; }
        .sp-cancelled { background: #fee2e2; color: #991b1b; }

        .order-body { padding: 16px 20px; }
        .food-items-list { font-size: 1rem; color: #1e293b; }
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
            font-size: .92rem;
        }
        .food-tag .qty {
            background: #10b981;
            color: #fff;
            font-weight: 800;
            border-radius: 999px;
            padding: 1px 8px;
            font-size: .78rem;
        }
        .food-tag.cancelled .qty { background: #ef4444; }

        .price-tag {
            font-size: 1.2rem;
            font-weight: 800;
            color: #10b981;
            font-family: monospace;
        }
        .price-tag.cancelled-price { color: #ef4444; text-decoration: line-through; }

        .slip-preview-btn { border: none; background: none; padding: 0; cursor: pointer; }
        .slip-preview-img {
            width: 50px; height: 50px;
            object-fit: cover;
            border-radius: 10px;
            border: 2px solid #cbd5e1;
            transition: transform .2s;
        }
        .slip-preview-img:hover { transform: scale(1.15); }

        .empty-state {
            text-align: center;
            padding: 80px 20px;
            background: #fff;
            border-radius: 20px;
            border: 2px dashed #cbd5e1;
        }
        .empty-icon { font-size: 4.5rem; opacity: .4; margin-bottom: 14px; }

        .back-btn {
            background: rgba(255,255,255,.15);
            border: 1.5px solid rgba(255,255,255,.3);
            color: #fff;
            border-radius: 999px;
            padding: 6px 18px;
            font-size: .9rem;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: background .2s;
        }
        .back-btn:hover { background: rgba(255,255,255,.25); color: #fff; }
    </style>
</head>
<body>

    <!-- ===== TOP BAR ===== -->
    <div class="orders-topbar">
        <div class="container d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div class="d-flex align-items-center gap-3">
                <a href="admin_orders.php" class="back-btn">
                    <i class="bi bi-arrow-left"></i> กลับหน้าออเดอร์
                </a>
                <span class="brand">
                    ✅ ออเดอร์เสร็จสิ้น <span class="badge-tag">ประวัติออเดอร์</span>
                </span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="logout.php" class="btn btn-sm rounded-pill px-3" style="background:rgba(255,255,255,.15);color:#fff;border:1.5px solid rgba(255,255,255,.3);">
                    <i class="bi bi-box-arrow-right me-1"></i> ออกจากระบบ
                </a>
            </div>
        </div>
    </div>

    <!-- ===== STAT BAR ===== -->
    <div class="stat-bar">
        <div class="container">
            <div class="d-flex flex-wrap align-items-center gap-4">
                <div class="stat-item">
                    <div class="stat-icon si-green"><i class="bi bi-check-circle-fill"></i></div>
                    <div>
                        <div class="text-muted" style="font-size:.72rem;font-weight:700;">เสร็จสิ้น</div>
                        <div class="fw-bold fs-5 text-success lh-1"><?= $count_completed ?> ออเดอร์</div>
                    </div>
                </div>
                <div style="width:1px;height:32px;background:#e2e8f0;"></div>
                <div class="stat-item">
                    <div class="stat-icon si-red"><i class="bi bi-x-circle-fill"></i></div>
                    <div>
                        <div class="text-muted" style="font-size:.72rem;font-weight:700;">ยกเลิก</div>
                        <div class="fw-bold fs-5 text-danger lh-1"><?= $count_cancelled ?> ออเดอร์</div>
                    </div>
                </div>
                <div style="width:1px;height:32px;background:#e2e8f0;"></div>
                <div class="stat-item">
                    <div class="stat-icon si-purple"><i class="bi bi-cash-stack"></i></div>
                    <div>
                        <div class="text-muted" style="font-size:.72rem;font-weight:700;">รายได้ (เสร็จ)</div>
                        <div class="fw-bold fs-5 lh-1" style="color:#7c3aed;"><?= number_format($revenue_done, 0) ?> ฿</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== CONTENT ===== -->
    <div class="container my-4" style="max-width: 1000px;">

        <!-- Date Filter Bar -->
        <div class="filter-bar d-flex flex-wrap align-items-center justify-content-between gap-3">
            <form action="admin_orders_done.php" method="GET" class="d-flex flex-wrap align-items-center gap-2 w-100 justify-content-between">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="fw-bold text-dark small"><i class="bi bi-calendar-range text-success me-1"></i> กรอง:</span>
                    <a href="admin_orders_done.php?filter_date=all" class="btn btn-sm <?= ($filter === 'all') ? 'btn-dark' : 'btn-outline-secondary' ?> rounded-pill px-3">🌐 ทั้งหมด</a>
                    <a href="admin_orders_done.php?filter_date=today" class="btn btn-sm <?= ($filter === 'today') ? 'btn-success fw-bold' : 'btn-outline-secondary' ?> rounded-pill px-3">📅 วันนี้</a>
                    <a href="admin_orders_done.php?filter_date=yesterday" class="btn btn-sm <?= ($filter === 'yesterday') ? 'btn-success fw-bold' : 'btn-outline-secondary' ?> rounded-pill px-3">📅 เมื่อวาน</a>
                    <a href="admin_orders_done.php?filter_date=7days" class="btn btn-sm <?= ($filter === '7days') ? 'btn-success fw-bold' : 'btn-outline-secondary' ?> rounded-pill px-3">📅 7 วันล่าสุด</a>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <input type="date" name="custom_date" value="<?= htmlspecialchars($custom_date) ?>" class="form-control form-control-sm rounded-pill px-3" style="max-width:160px;">
                    <button type="submit" class="btn btn-sm btn-success rounded-pill px-3 fw-bold">กรอง</button>
                </div>
            </form>
        </div>

        <!-- Order List -->
        <?php if (empty($orders_done)): ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-receipt"></i></div>
            <h5 class="fw-bold text-dark mb-1">ไม่พบออเดอร์ที่เสร็จสิ้น</h5>
            <p class="text-muted">ลองเลือกตัวกรองวันที่แบบอื่น หรือยังไม่มีออเดอร์เสร็จสิ้นในช่วงนี้</p>
            <a href="admin_orders.php" class="btn btn-success rounded-pill px-4 fw-bold">
                <i class="bi bi-arrow-left me-1"></i> กลับหน้าออเดอร์
            </a>
        </div>
        <?php else: ?>
            <?php foreach ($orders_done as $row):
                $oid      = $row['order_id'];
                $status   = $row['status'];
                $name     = htmlspecialchars($row['display_name']);
                $pickup   = !empty($row['pickup_time']) ? date('H:i', strtotime($row['pickup_time'])) : '';
                $created  = !empty($row['created_at']) ? date('d/m H:i', strtotime($row['created_at'])) : '';
                $price    = number_format($row['total_price'] ?? $row['total_amount'], 2);
                $slip     = $row['slip_image'] ?? '';
                $foods    = explode(', ', $row['food_items'] ?? '');
                $qtys     = explode(', ', $row['quantities'] ?? '');
            ?>
            <div class="order-row-card status-<?= $status ?>">
                <!-- Header -->
                <div class="order-header-strip">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="order-id-badge">#<?= $oid ?></span>
                        <span class="customer-pill"><i class="bi bi-person-fill text-muted me-1"></i><?= $name ?></span>
                        <?php if ($pickup): ?>
                        <span class="time-badge" style="background:#fef3c7;border-color:#fde68a;color:#92400e;">
                            <i class="bi bi-clock-fill me-1"></i>รับ <?= $pickup ?> น.
                        </span>
                        <?php endif; ?>
                        <?php if ($created): ?>
                        <span class="time-badge">
                            <i class="bi bi-calendar3 me-1"></i><?= $created ?> น.
                        </span>
                        <?php endif; ?>
                        <span class="status-pill <?= $status === 'completed' ? 'sp-completed' : 'sp-cancelled' ?>">
                            <?= $status === 'completed' ? '✅ เสร็จสิ้น' : '❌ ยกเลิก' ?>
                        </span>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="<?= $status === 'cancelled' ? 'price-tag cancelled-price' : 'price-tag' ?>"><?= $price ?> ฿</span>
                        <?php if (!empty($slip)): ?>
                        <button type="button" class="slip-preview-btn" onclick="showSlip('uploads/slips/<?= htmlspecialchars($slip) ?>', '<?= $oid ?>', '<?= addslashes($name) ?>')">
                            <img src="uploads/slips/<?= htmlspecialchars($slip) ?>" class="slip-preview-img" title="คลิกเพื่อดูสลิป">
                        </button>
                        <?php else: ?>
                        <span class="badge bg-secondary-subtle text-secondary border small">ไม่มีสลิป</span>
                        <?php endif; ?>
                    </div>
                </div>
                <!-- Body -->
                <div class="order-body">
                    <div class="food-items-list">
                        <?php foreach ($foods as $i => $fname): $q = $qtys[$i] ?? 1; ?>
                        <span class="food-tag <?= $status === 'cancelled' ? 'cancelled' : '' ?>">
                            <span><?= htmlspecialchars($fname) ?></span>
                            <span class="qty">x<?= $q ?></span>
                        </span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>

    </div>

    <!-- ===== SLIP MODAL ===== -->
    <div class="modal fade" id="slipModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content rounded-4 border-0 shadow-lg">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="slipModalTitle">ตรวจสอบสลิปโอนเงิน</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center p-4">
                    <img id="slipModalImg" src="" style="max-height:70vh; width:100%; object-fit:contain; border-radius:14px;" alt="สลิปโอนเงิน">
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">ปิด</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function showSlip(src, id, name) {
            document.getElementById('slipModalImg').src = src;
            document.getElementById('slipModalTitle').innerText = 'สลิปออเดอร์ #' + id + ' - คุณ' + name;
            new bootstrap.Modal(document.getElementById('slipModal')).show();
        }
    </script>
    <script src="assets/js/admin-notifications.js"></script>
</body>
</html>
