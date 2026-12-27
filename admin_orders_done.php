<?php
require_once __DIR__ . '/auth_check.php';
require_kitchen_or_admin();
require_once 'condb.php';
require_once __DIR__ . '/storage.php';

// --- การจัดการตัวกรองวันที่ ---
$filter      = strtolower(trim($_GET['filter_date'] ?? 'today'));
$custom_date = trim($_GET['custom_date'] ?? '');
$status_filter = strtolower(trim($_GET['status'] ?? 'all'));
if (!in_array($status_filter, ['all', 'completed', 'cancelled'], true)) {
    $status_filter = 'all';
}

$allowed_filters = ['today', 'yesterday', '7days', 'month', 'all', 'custom'];
if (!in_array($filter, $allowed_filters, true)) {
    $filter = 'today';
}

$where_date = "";
$params     = [];
$period_label = 'วันนี้';

if ($custom_date !== '') {
    $where_date   = " AND CAST(o.created_at AS DATE) = ?";
    $params[]     = $custom_date;
    $filter       = 'custom';
    $period_label = 'วันที่ ' . date('d/m/Y', strtotime($custom_date));
} elseif ($filter === 'today') {
    $where_date   = " AND CAST(o.created_at AS DATE) = CURRENT_DATE";
    $period_label = 'วันนี้';
} elseif ($filter === 'yesterday') {
    $where_date   = " AND CAST(o.created_at AS DATE) = CURRENT_DATE - INTERVAL '1 day'";
    $period_label = 'เมื่อวาน';
} elseif ($filter === '7days') {
    $where_date   = " AND o.created_at >= CURRENT_DATE - INTERVAL '7 days'";
    $period_label = '7 วันล่าสุด';
} elseif ($filter === 'month') {
    $where_date   = " AND DATE_TRUNC('month', o.created_at) = DATE_TRUNC('month', CURRENT_DATE)";
    $period_label = 'เดือนนี้';
} else {
    $filter       = 'all';
    $period_label = 'ทั้งหมด';
}

// --- นับออเดอร์ค้างอยู่สำหรับ Badge บน Bottom Nav ---
$count_active = 0;
try {
    $count_active = (int)$conn->query("
        SELECT COUNT(*) FROM orders
        WHERE status IS NULL OR LOWER(status) NOT IN ('completed', 'cancelled', 'finished', 'done', 'เสร็จแล้ว')
    ")->fetchColumn();
} catch (Exception $e) {}

// --- Query ดึงเฉพาะออเดอร์ที่เสร็จสิ้นหรือยกเลิก ---
$base_sql = "SELECT 
    o.order_id,
    LOWER(COALESCE(o.status, '')) AS raw_status,
    o.pickup_time,
    o.slip_image,
    o.created_at,
    o.total_amount,
    o.total_price AS order_total_price,
    COALESCE(o.delivery_type, 'pickup') AS delivery_type,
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
WHERE LOWER(o.status) IN ('completed', 'finished', 'done', 'เสร็จแล้ว', 'cancelled', 'ยกเลิก')" . $where_date . "
GROUP BY o.order_id, o.status, o.pickup_time, o.slip_image, o.created_at, o.total_amount, o.total_price, o.delivery_type, o.delivery_fee, o.customer_name, u.fullname
ORDER BY o.created_at DESC, o.order_id DESC";

try {
    $stmt = $conn->prepare($base_sql);
    $stmt->execute($params);
    $orders_done = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("admin_orders_done query error: " . $e->getMessage());
    $orders_done = [];
}

// Normalize status + คำนวณสถิติรวมของช่วงเวลาที่เลือก
$count_completed = 0;
$count_cancelled = 0;
$count_delivery  = 0;
$count_pickup    = 0;
$revenue_done    = 0.0;
$completed_ids   = [];

foreach ($orders_done as &$ord) {
    $st = $ord['raw_status'];
    if (in_array($st, ['completed', 'finished', 'done', 'เสร็จแล้ว'], true)) {
        $ord['norm_status'] = 'completed';
        $count_completed++;
        $revenue_done += (float)($ord['total_price'] ?? 0);
        $completed_ids[] = (int)$ord['order_id'];
        if (($ord['delivery_type'] ?? 'pickup') === 'delivery') {
            $count_delivery++;
        } else {
            $count_pickup++;
        }
    } else {
        $ord['norm_status'] = 'cancelled';
        $count_cancelled++;
    }
}
unset($ord);

$avg_order = $count_completed > 0 ? ($revenue_done / $count_completed) : 0.0;

// --- ดึงรายการอาหารจริงและ Add-ons สำหรับออเดอร์ทั้งหมดที่โหลดมา ---
$order_items_map  = [];
$order_addons_map = [];
$top_menus        = [];

if (!empty($orders_done)) {
    $all_ids = array_values(array_unique(array_filter(array_map('intval', array_column($orders_done, 'order_id')))));
    if (!empty($all_ids)) {
        $ph = implode(',', array_fill(0, count($all_ids), '?'));
        $completed_lookup = array_flip($completed_ids);

        try {
            $stmt_items = $conn->prepare("
                SELECT od.id, od.order_id, od.food_id, od.quantity, od.price,
                       f.food_name, f.image AS food_image
                FROM order_details od
                LEFT JOIN foods f ON od.food_id = f.food_id
                WHERE od.order_id IN ($ph)
                ORDER BY od.id ASC
            ");
            $stmt_items->execute($all_ids);
            foreach ($stmt_items->fetchAll(PDO::FETCH_ASSOC) as $it) {
                $oid = (int)$it['order_id'];
                $order_items_map[$oid][] = $it;

                // สะสมยอดเมนูขายดีเฉพาะออเดอร์ที่เสร็จสิ้น
                if (isset($completed_lookup[$oid])) {
                    $fid = (int)$it['food_id'];
                    $fname = trim((string)($it['food_name'] ?? 'เมนูอาหาร'));
                    $key = $fid > 0 ? ('f_' . $fid) : ('n_' . $fname);
                    if (!isset($top_menus[$key])) {
                        $top_menus[$key] = [
                            'name'  => $fname,
                            'image' => $it['food_image'] ?? '',
                            'qty'   => 0,
                            'sales' => 0.0,
                        ];
                    }
                    $q = max(1, (int)$it['quantity']);
                    $top_menus[$key]['qty']   += $q;
                    $top_menus[$key]['sales'] += ((float)$it['price']) * $q;
                }
            }
        } catch (Exception $e) {}

        try {
            $stmt_ad = $conn->prepare("
                SELECT order_id, food_id, addon_name
                FROM order_item_addons
                WHERE order_id IN ($ph)
                ORDER BY id ASC
            ");
            $stmt_ad->execute($all_ids);
            foreach ($stmt_ad->fetchAll(PDO::FETCH_ASSOC) as $ad) {
                $order_addons_map[(int)$ad['order_id']][(int)$ad['food_id']][] = $ad['addon_name'];
            }
        } catch (Exception $e) {}
    }
}

if (!empty($top_menus)) {
    usort($top_menus, fn($a, $b) => $b['qty'] <=> $a['qty'] ?: ($b['sales'] <=> $a['sales']));
    $top_menus = array_slice($top_menus, 0, 5);
}

// กรองรายการที่จะแสดงตาม status_filter
$displayed_orders = $orders_done;
if ($status_filter !== 'all') {
    $displayed_orders = array_values(array_filter($orders_done, fn($o) => $o['norm_status'] === $status_filter));
}

function buildSalesUrl(array $overrides = []): string {
    global $filter, $custom_date, $status_filter;
    $q = [
        'filter_date' => $overrides['filter_date'] ?? $filter,
        'status'      => $overrides['status'] ?? $status_filter,
    ];
    $cd = array_key_exists('custom_date', $overrides) ? $overrides['custom_date'] : $custom_date;
    if ($cd !== '' && $q['filter_date'] === 'custom') {
        $q['custom_date'] = $cd;
    }
    return 'admin_orders_done.php?' . http_build_query($q);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>📊 ยอดขายของร้าน - TwoFood</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body {
            font-family: 'Prompt', sans-serif;
            background: #f5f3ff;
            color: #1e293b;
            min-height: 100vh;
            padding-bottom: 90px;
        }

        /* ===== TOP HEADER ===== */
        .tf-sales-navbar {
            background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
            border-radius: 0 0 22px 22px;
            box-shadow: 0 6px 24px rgba(109, 40, 217, 0.22);
            position: sticky;
            top: 0;
            z-index: 1000;
            padding: 12px 16px;
        }
        .tf-nav-inner {
            max-width: 1000px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .tf-brand-wrap {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: #fff;
        }
        .tf-brand-wrap:hover { color: #fff; }
        .tf-brand-title {
            font-size: 1.18rem;
            font-weight: 800;
            line-height: 1.15;
        }
        .tf-brand-sub {
            font-size: 0.74rem;
            color: rgba(255,255,255,0.85);
            font-weight: 500;
        }
        .tf-nav-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .tf-icon-btn {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: rgba(255,255,255,0.16);
            color: #fff;
            border: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            position: relative;
            cursor: pointer;
            text-decoration: none;
        }
        .tf-icon-btn:hover { background: rgba(255,255,255,0.28); color: #fff; }
        .adm-d-notif-badge {
            position: absolute;
            top: 1px;
            right: 1px;
            background: #ef4444;
            color: #fff;
            font-size: 0.65rem;
            font-weight: 800;
            min-width: 17px;
            height: 17px;
            border-radius: 999px;
            display: none;
            align-items: center;
            justify-content: center;
            border: 2px solid #6d28d9;
        }
        #admin-notif-wrap { position: relative; }
        #admin-notif-dropdown {
            display: none;
            position: absolute;
            top: calc(100% + 12px);
            right: 0;
            width: 320px;
            background: #fff;
            border-radius: 18px;
            box-shadow: 0 20px 50px rgba(0,0,0,0.18);
            border: 1px solid #ede9fe;
            z-index: 9999;
            overflow: hidden;
        }
        .admin-notif-dropdown-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px;
            background: linear-gradient(135deg,#f3e8ff,#ede9fe);
            border-bottom: 1px solid #ddd6fe;
        }
        .admin-notif-dropdown-title { font-size: 0.88rem; font-weight: 800; color: #1e1b4b; margin: 0; }
        .admin-notif-clear-btn { font-size: 0.72rem; color: #7c3aed; background: none; border: none; font-weight: 600; cursor: pointer; }
        #admin-notif-list { max-height: 280px; overflow-y: auto; }
        .admin-notif-dropdown-footer { padding: 10px 16px; border-top: 1px solid #f3e8ff; text-align: center; }
        .admin-notif-view-all { display: inline-block; background: linear-gradient(135deg,#7c3aed,#6d28d9); color: #fff; border-radius: 10px; padding: 7px 18px; font-size: 0.8rem; font-weight: 700; text-decoration: none; }

        .tf-avatar-btn {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: #facc15;
            color: #1e1b4b;
            font-weight: 800;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            border: none;
        }

        /* ===== MAIN CONTAINER ===== */
        .tf-page-container {
            max-width: 960px;
            margin: 16px auto 0;
            padding: 0 12px;
        }

        /* ===== HERO REVENUE CARD ===== */
        .tf-hero-sales {
            background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 65%, #9333ea 100%);
            color: #fff;
            border-radius: 22px;
            padding: 20px;
            box-shadow: 0 10px 28px rgba(109, 40, 217, 0.24);
            margin-bottom: 14px;
            position: relative;
            overflow: hidden;
        }
        .tf-hero-period {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255,255,255,0.18);
            padding: 4px 12px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 600;
            margin-bottom: 8px;
        }
        .tf-hero-amount {
            font-size: 2.1rem;
            font-weight: 800;
            line-height: 1.1;
            letter-spacing: -0.5px;
            margin-bottom: 14px;
        }
        .tf-hero-metrics {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
        }
        .tf-metric-box {
            background: rgba(255,255,255,0.14);
            border: 1px solid rgba(255,255,255,0.18);
            border-radius: 14px;
            padding: 10px 10px;
            text-align: center;
        }
        .tf-metric-label {
            font-size: 0.72rem;
            color: rgba(255,255,255,0.85);
            font-weight: 500;
        }
        .tf-metric-val {
            font-size: 1rem;
            font-weight: 800;
            margin-top: 2px;
        }

        /* ===== FILTER PILLS ===== */
        .tf-filter-shell {
            background: #fff;
            border-radius: 999px;
            padding: 6px;
            box-shadow: 0 4px 16px rgba(109, 40, 217, 0.08);
            border: 1px solid #ede9fe;
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 10px;
            overflow-x: auto;
            scrollbar-width: none;
        }
        .tf-filter-shell::-webkit-scrollbar { display: none; }
        .tf-pill-link {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
            color: #475569;
            background: #f8fafc;
            transition: all 0.18s ease;
        }
        .tf-pill-link:hover { background: #f3e8ff; color: #6d28d9; }
        .tf-pill-link.is-active {
            background: linear-gradient(135deg, #7c3aed, #6d28d9);
            color: #fff;
            box-shadow: 0 3px 10px rgba(109, 40, 217, 0.25);
        }

        .tf-subfilter-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }

        /* ===== TOP MENUS CARD ===== */
        .tf-section-card {
            background: #fff;
            border-radius: 20px;
            padding: 16px;
            box-shadow: 0 4px 18px rgba(109, 40, 217, 0.07);
            border: 1px solid #ede9fe;
            margin-bottom: 14px;
        }
        .tf-section-title {
            font-size: 0.95rem;
            font-weight: 800;
            color: #1e1b4b;
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
        }
        .tf-top-menu-row {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 8px 0;
            border-bottom: 1px solid #f1f5f9;
        }
        .tf-top-menu-row:last-child { border-bottom: none; padding-bottom: 0; }
        .tf-rank-badge {
            width: 24px;
            height: 24px;
            border-radius: 50%;
            background: #ede9fe;
            color: #6d28d9;
            font-size: 0.76rem;
            font-weight: 800;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .tf-rank-badge.top-1 { background: #fef3c7; color: #b45309; }
        .tf-top-thumb {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            object-fit: cover;
            flex-shrink: 0;
            border: 1px solid #ede9fe;
        }

        /* ===== ORDER HISTORY CARDS ===== */
        .tf-order-card {
            background: #fff;
            border-radius: 20px;
            padding: 14px 16px;
            margin-bottom: 12px;
            box-shadow: 0 4px 18px rgba(109, 40, 217, 0.07);
            border: 1px solid #ede9fe;
            border-left: 6px solid #10b981;
        }
        .tf-order-card.status-cancelled {
            border-left-color: #ef4444;
            opacity: 0.88;
        }
        .tf-card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
            margin-bottom: 10px;
        }
        .tf-order-id-pill {
            background: #ede9fe;
            color: #6d28d9;
            font-weight: 800;
            font-size: 0.9rem;
            padding: 4px 12px;
            border-radius: 999px;
        }
        .tf-customer-pill {
            background: #f1f5f9;
            color: #334155;
            font-weight: 600;
            font-size: 0.8rem;
            padding: 4px 10px;
            border-radius: 999px;
        }
        .tf-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 0.76rem;
            font-weight: 700;
        }
        .tf-status-pill.is-completed { background: #dcfce7; color: #15803d; }
        .tf-status-pill.is-cancelled { background: #fee2e2; color: #b91c1c; }

        .tf-card-main {
            display: flex;
            align-items: flex-start;
            gap: 12px;
        }
        .tf-order-thumb {
            width: 68px;
            height: 68px;
            border-radius: 14px;
            object-fit: cover;
            flex-shrink: 0;
            border: 1px solid #ede9fe;
        }
        .tf-item-line {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px;
            font-size: 0.86rem;
            padding: 2px 0;
        }
        .tf-total-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-top: 1px solid #f1f5f9;
            margin-top: 6px;
            padding-top: 6px;
            font-weight: 800;
            font-size: 0.94rem;
            color: #6d28d9;
        }
        .tf-total-row.is-cancelled {
            color: #ef4444;
            text-decoration: line-through;
        }

        /* ===== MOBILE BOTTOM NAV ===== */
        .mobile-bottom-nav {
            display: none;
        }
        @media (max-width: 767px) {
            .mobile-bottom-nav {
                display: flex;
                position: fixed;
                bottom: 0;
                left: 0;
                right: 0;
                background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
                border-radius: 20px 20px 0 0;
                box-shadow: 0 -4px 20px rgba(109, 40, 217, 0.22);
                padding: 8px 6px calc(8px + env(safe-area-inset-bottom));
                z-index: 1050;
                justify-content: space-around;
                align-items: center;
            }
            .mob-nav-item {
                display: flex;
                flex-direction: column;
                align-items: center;
                gap: 2px;
                text-decoration: none;
                color: rgba(255,255,255,0.78);
                font-size: 0.7rem;
                font-weight: 600;
                position: relative;
                padding: 4px 10px;
            }
            .mob-nav-item i { font-size: 1.25rem; }
            .mob-nav-item.active { color: #fde047; font-weight: 800; }
            .mob-nav-icon-wrap { position: relative; display: inline-flex; }
            .mob-nav-badge {
                position: absolute;
                top: -4px;
                right: -8px;
                background: #ef4444;
                color: #fff;
                font-size: 0.62rem;
                font-weight: 800;
                min-width: 17px;
                height: 17px;
                border-radius: 999px;
                display: flex;
                align-items: center;
                justify-content: center;
                border: 1.5px solid #6d28d9;
                padding: 0 3px;
            }
        }
    </style>
</head>
<body>

    <!-- ===== TOP HEADER ===== -->
    <header class="tf-sales-navbar">
        <div class="tf-nav-inner">
            <a href="admin_orders.php" class="tf-brand-wrap">
                <span style="font-size:1.6rem;line-height:1;">📊</span>
                <div>
                    <div class="tf-brand-title">TwoFood</div>
                    <div class="tf-brand-sub">ยอดขายและประวัติออเดอร์</div>
                </div>
            </a>

            <div class="tf-nav-actions">
                <a href="admin_orders.php" class="btn btn-sm rounded-pill fw-bold px-3 d-none d-md-inline-flex align-items-center gap-1" style="background:rgba(255,255,255,0.18);color:#fff;border:1px solid rgba(255,255,255,0.28);">
                    <i class="bi bi-arrow-left"></i> กลับหน้าออเดอร์
                </a>
                <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
                <a href="admin_finance.php" class="btn btn-sm btn-warning rounded-pill fw-bold px-3 d-none d-md-inline-flex align-items-center gap-1" style="color:#1e1b4b;">
                    <i class="bi bi-graph-up-arrow"></i> บัญชีละเอียด
                </a>
                <?php endif; ?>

                <div id="admin-notif-wrap">
                    <button class="tf-icon-btn" id="admin-notif-btn" onclick="toggleAdminNotifCenter()" title="การแจ้งเตือน">
                        <i class="bi bi-bell-fill"></i>
                        <span class="adm-d-notif-badge" id="admin-notif-count-badge"></span>
                    </button>
                    <div id="admin-notif-dropdown">
                        <div class="admin-notif-dropdown-header">
                            <h6 class="admin-notif-dropdown-title"><i class="bi bi-bell-fill" style="color:#7c3aed;"></i> การแจ้งเตือน</h6>
                            <button class="admin-notif-clear-btn" onclick="clearAdminNotifHistory()">ล้างทั้งหมด</button>
                        </div>
                        <div id="admin-notif-list">
                            <div id="admin-notif-empty" style="text-align:center;padding:24px 16px;color:#94a3b8;font-size:0.84rem;">
                                ยังไม่มีการแจ้งเตือน
                            </div>
                        </div>
                        <div class="admin-notif-dropdown-footer">
                            <a href="admin_orders.php" class="admin-notif-view-all">ไปหน้าออเดอร์ &rarr;</a>
                        </div>
                    </div>
                </div>

                <div class="dropdown">
                    <button type="button" class="tf-avatar-btn" data-bs-toggle="dropdown" aria-expanded="false">
                        <?= mb_substr($_SESSION['fullname'] ?? 'ม', 0, 1, 'UTF-8'); ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 mt-2 p-2" style="min-width:200px;">
                        <li class="px-3 py-2 border-bottom mb-1">
                            <div class="small text-muted">เข้าสู่ระบบในชื่อ</div>
                            <div class="fw-bold text-dark"><?= htmlspecialchars($_SESSION['fullname'] ?? $_SESSION['username'] ?? 'แม่ค้า TwoFood') ?></div>
                        </li>
                        <li><a class="dropdown-item rounded-3 py-2 fw-semibold" href="admin_orders.php"><i class="bi bi-receipt-cutoff me-2 text-primary"></i> จัดการออเดอร์</a></li>
                        <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
                        <li><a class="dropdown-item rounded-3 py-2 fw-semibold" href="admin_finance.php"><i class="bi bi-graph-up-arrow me-2 text-success"></i> สรุปบัญชีการเงิน</a></li>
                        <?php endif; ?>
                        <li><a class="dropdown-item rounded-3 py-2 fw-semibold" href="index.php" target="_blank"><i class="bi bi-shop-window me-2 text-warning"></i> ไปดูหน้าร้าน</a></li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <li><a class="dropdown-item rounded-3 py-2 fw-semibold text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i> ออกจากระบบ</a></li>
                    </ul>
                </div>
            </div>
        </div>
    </header>

    <!-- ===== MAIN CONTENT ===== -->
    <main class="tf-page-container">

        <!-- Hero Revenue Card -->
        <section class="tf-hero-sales">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <span class="tf-hero-period"><i class="bi bi-calendar-check"></i> ยอดขาย: <?= htmlspecialchars($period_label) ?></span>
                <span class="small" style="color:rgba(255,255,255,0.85);">
                    🛵 ส่ง <?= $count_delivery ?> · 🏪 รับเอง <?= $count_pickup ?>
                </span>
            </div>
            <div class="tf-hero-amount"><?= number_format($revenue_done, 2) ?> ฿</div>
            <div class="tf-hero-metrics">
                <div class="tf-metric-box">
                    <div class="tf-metric-label">ออเดอร์สำเร็จ</div>
                    <div class="tf-metric-val"><?= $count_completed ?></div>
                </div>
                <div class="tf-metric-box">
                    <div class="tf-metric-label">เฉลี่ย/ออเดอร์</div>
                    <div class="tf-metric-val"><?= number_format($avg_order, 0) ?> ฿</div>
                </div>
                <div class="tf-metric-box">
                    <div class="tf-metric-label">ยกเลิก</div>
                    <div class="tf-metric-val"><?= $count_cancelled ?></div>
                </div>
            </div>
        </section>

        <!-- Date Filter Pills -->
        <div class="tf-filter-shell">
            <a href="<?= htmlspecialchars(buildSalesUrl(['filter_date' => 'today', 'custom_date' => ''])) ?>" class="tf-pill-link <?= $filter === 'today' ? 'is-active' : '' ?>">📅 วันนี้</a>
            <a href="<?= htmlspecialchars(buildSalesUrl(['filter_date' => 'yesterday', 'custom_date' => ''])) ?>" class="tf-pill-link <?= $filter === 'yesterday' ? 'is-active' : '' ?>">เมื่อวาน</a>
            <a href="<?= htmlspecialchars(buildSalesUrl(['filter_date' => '7days', 'custom_date' => ''])) ?>" class="tf-pill-link <?= $filter === '7days' ? 'is-active' : '' ?>">7 วัน</a>
            <a href="<?= htmlspecialchars(buildSalesUrl(['filter_date' => 'month', 'custom_date' => ''])) ?>" class="tf-pill-link <?= $filter === 'month' ? 'is-active' : '' ?>">เดือนนี้</a>
            <a href="<?= htmlspecialchars(buildSalesUrl(['filter_date' => 'all', 'custom_date' => ''])) ?>" class="tf-pill-link <?= $filter === 'all' ? 'is-active' : '' ?>">ทั้งหมด</a>
        </div>

        <!-- Status Filter + Custom Date Picker -->
        <div class="tf-subfilter-row">
            <div class="d-flex align-items-center gap-1 flex-wrap">
                <a href="<?= htmlspecialchars(buildSalesUrl(['status' => 'all'])) ?>" class="btn btn-sm rounded-pill fw-bold px-3 <?= $status_filter === 'all' ? 'btn-dark' : 'btn-white bg-white border text-secondary' ?>">
                    ทั้งหมด (<?= $count_completed + $count_cancelled ?>)
                </a>
                <a href="<?= htmlspecialchars(buildSalesUrl(['status' => 'completed'])) ?>" class="btn btn-sm rounded-pill fw-bold px-3 <?= $status_filter === 'completed' ? 'btn-success' : 'btn-white bg-white border text-secondary' ?>">
                    ✅ สำเร็จ (<?= $count_completed ?>)
                </a>
                <a href="<?= htmlspecialchars(buildSalesUrl(['status' => 'cancelled'])) ?>" class="btn btn-sm rounded-pill fw-bold px-3 <?= $status_filter === 'cancelled' ? 'btn-danger' : 'btn-white bg-white border text-secondary' ?>">
                    ❌ ยกเลิก (<?= $count_cancelled ?>)
                </a>
            </div>
            <form action="admin_orders_done.php" method="GET" class="d-flex align-items-center gap-2">
                <input type="hidden" name="status" value="<?= htmlspecialchars($status_filter) ?>">
                <input type="date" name="custom_date" value="<?= htmlspecialchars($custom_date) ?>" class="form-control form-control-sm rounded-pill px-3 border" style="max-width:155px;">
                <button type="submit" class="btn btn-sm rounded-pill px-3 fw-bold text-white" style="background:#7c3aed;">ดูวัน</button>
            </form>
        </div>

        <!-- Top Selling Menus -->
        <?php if (!empty($top_menus)): ?>
        <section class="tf-section-card">
            <div class="tf-section-title">
                <span>🏆 เมนูขายดี (<?= htmlspecialchars($period_label) ?>)</span>
                <span class="small text-muted fw-normal">Top <?= count($top_menus) ?></span>
            </div>
            <?php foreach ($top_menus as $rank => $tm):
                $tm_img = !empty($tm['image']) ? get_food_image_url($tm['image']) : FOOD_IMAGE_PLACEHOLDER;
            ?>
            <div class="tf-top-menu-row">
                <span class="tf-rank-badge <?= $rank === 0 ? 'top-1' : '' ?>"><?= $rank + 1 ?></span>
                <img src="<?= htmlspecialchars($tm_img) ?>" class="tf-top-thumb" alt="" onerror="this.onerror=null;this.src='<?= htmlspecialchars(FOOD_IMAGE_PLACEHOLDER) ?>';">
                <div class="flex-grow-1 min-w-0">
                    <div class="fw-bold text-dark text-truncate" style="font-size:0.88rem;"><?= htmlspecialchars($tm['name']) ?></div>
                    <div class="text-muted" style="font-size:0.76rem;">ขายได้ <?= (int)$tm['qty'] ?> จาน/แก้ว</div>
                </div>
                <div class="fw-bold" style="color:#6d28d9;font-size:0.9rem;white-space:nowrap;">
                    <?= number_format((float)$tm['sales'], 2) ?> ฿
                </div>
            </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <!-- Order List -->
        <div class="d-flex align-items-center justify-content-between mb-2 px-1">
            <h6 class="fw-bold m-0 text-dark">📋 รายการออเดอร์ (<?= count($displayed_orders) ?>)</h6>
        </div>

        <?php if (empty($displayed_orders)): ?>
        <div class="tf-section-card text-center py-5">
            <div style="font-size:3rem;opacity:0.45;" class="mb-2">🧾</div>
            <h6 class="fw-bold text-dark mb-1">ยังไม่มีรายการในช่วงเวลานี้</h6>
            <p class="text-muted small mb-3">ลองเปลี่ยนตัวกรองวันที่เป็น "7 วัน" หรือ "ทั้งหมด"</p>
            <a href="admin_orders.php" class="btn btn-sm rounded-pill px-4 fw-bold text-white" style="background:linear-gradient(135deg,#7c3aed,#6d28d9);">
                <i class="bi bi-arrow-left me-1"></i> กลับหน้าจัดการออเดอร์
            </a>
        </div>
        <?php else: ?>
            <?php foreach ($displayed_orders as $row):
                $oid         = (int)$row['order_id'];
                $norm_status = $row['norm_status'];
                $name        = htmlspecialchars($row['display_name']);
                $created     = !empty($row['created_at']) ? date('d/m H:i', strtotime($row['created_at'])) : '';
                $price       = number_format((float)($row['total_price'] ?? $row['order_total_price'] ?? 0), 2);
                $slip        = $row['slip_image'] ?? '';
                $items       = $order_items_map[$oid] ?? [];
                $thumb_url   = !empty($items[0]['food_image']) ? get_food_image_url($items[0]['food_image']) : FOOD_IMAGE_PLACEHOLDER;
            ?>
            <div class="tf-order-card status-<?= $norm_status ?>">
                <div class="tf-card-top">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="tf-order-id-pill">#<?= $oid ?></span>
                        <span class="tf-customer-pill"><i class="bi bi-person-fill"></i> คุณ <?= $name ?></span>
                        <span class="badge rounded-pill bg-light text-secondary border" style="font-size:0.72rem;">
                            <?= ($row['delivery_type'] ?? 'pickup') === 'delivery' ? '🛵 ส่ง' : '🏪 รับเอง' ?>
                        </span>
                    </div>
                    <div class="d-flex align-items-center gap-1 flex-wrap">
                        <?php if ($created): ?>
                        <span class="small text-muted fw-semibold me-1" style="font-size:0.76rem;"><?= $created ?> น.</span>
                        <?php endif; ?>
                        <span class="tf-status-pill <?= $norm_status === 'completed' ? 'is-completed' : 'is-cancelled' ?>">
                            <?= $norm_status === 'completed' ? '✅ เสร็จแล้ว' : '❌ ยกเลิก' ?>
                        </span>
                    </div>
                </div>

                <div class="tf-card-main">
                    <img src="<?= htmlspecialchars($thumb_url) ?>" class="tf-order-thumb" alt="เมนู" onerror="this.onerror=null;this.src='<?= htmlspecialchars(FOOD_IMAGE_PLACEHOLDER) ?>';">
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-bold text-dark mb-1" style="font-size:0.84rem;">รายการที่สั่ง (<?= count($items) ?> รายการ)</div>
                        <?php foreach ($items as $idx => $it):
                            $q = max(1, (int)($it['quantity'] ?? 1));
                            $line_total = ((float)($it['price'] ?? 0)) * $q;
                            $fid = (int)($it['food_id'] ?? 0);
                            $addons = $order_addons_map[$oid][$fid] ?? [];
                        ?>
                        <div class="tf-item-line">
                            <span class="text-truncate"><?= ($idx + 1) ?>. <?= htmlspecialchars($it['food_name'] ?? 'เมนูอาหาร') ?> <span class="text-muted fw-semibold">×<?= $q ?></span></span>
                            <span class="fw-bold text-nowrap"><?= number_format($line_total, 2) ?> ฿</span>
                        </div>
                        <?php if (!empty($addons)): ?>
                        <div style="font-size:0.74rem;color:#7c3aed;font-weight:600;padding-left:12px;">+ <?= htmlspecialchars(implode(', ', $addons)) ?></div>
                        <?php endif; ?>
                        <?php endforeach; ?>

                        <div class="tf-total-row <?= $norm_status === 'cancelled' ? 'is-cancelled' : '' ?>">
                            <span>รวมทั้งหมด</span>
                            <span><?= $price ?> ฿</span>
                        </div>
                    </div>
                </div>

                <?php if (!empty($slip)): ?>
                <div class="mt-2 pt-2 border-top d-flex justify-content-end" style="border-color:#f1f5f9 !important;">
                    <button type="button" class="btn btn-sm rounded-pill px-3 fw-semibold" style="background:#f5f3ff;color:#6d28d9;border:1px solid #ede9fe;font-size:0.78rem;" onclick="showSlip('view_slip.php?order_id=<?= $oid; ?>', '<?= $oid; ?>', '<?= addslashes($name) ?>')">
                        <i class="bi bi-receipt me-1"></i> ดูสลิปโอนเงิน
                    </button>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>

    </main>

    <!-- ===== MOBILE BOTTOM NAVIGATION BAR ===== -->
    <nav class="mobile-bottom-nav">
        <a href="admin_orders.php?tab=active" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-receipt-cutoff"></i>
                <?php if ($count_active > 0): ?>
                <span class="mob-nav-badge"><?= $count_active ?></span>
                <?php endif; ?>
            </div>
            <span>คำสั่งซื้อ</span>
        </a>
        <a href="admin_orders_done.php" class="mob-nav-item active">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-bar-chart-line-fill"></i>
            </div>
            <span>ยอดขาย</span>
        </a>
        <a href="admin_inbox.php" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-chat-dots-fill"></i>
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
    <script src="<?= htmlspecialchars(asset_url('assets/js/slip-viewer.js')); ?>"></script>
    <script>
        function showSlip(src, id, name) {
            if (typeof window.openTwoFoodSlipViewer === 'function') {
                window.openTwoFoodSlipViewer(src, id, name);
                return;
            }
            document.getElementById('slipModalImg').src = src;
            document.getElementById('slipModalTitle').innerText = 'สลิปออเดอร์ #' + id + ' - คุณ' + name;
            new bootstrap.Modal(document.getElementById('slipModal')).show();
        }
    </script>
    <script src="assets/js/admin-notifications.js"></script>
</body>
</html>
