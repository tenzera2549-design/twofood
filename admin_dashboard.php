<?php
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/store_status.php';

$store_status_info = get_store_status($conn);
$is_store_open = (bool)$store_status_info['is_open'];

// ============================================================
// DATE FILTER — รับค่าจาก GET, เริ่มต้น = 7 วันล่าสุด (Asia/Bangkok)
// ============================================================
$tz_bkk = new DateTimeZone('Asia/Bangkok');
$now_bkk = new DateTime('now', $tz_bkk);

// วันสิ้นสุด = ปัจจุบัน, วันเริ่มต้น = 7 วันก่อน (เที่ยงคืน)
$default_date_to   = $now_bkk->format('Y-m-d');
$default_date_from = (clone $now_bkk)->modify('-6 days')->format('Y-m-d');

// รับค่าจาก GET — ตรวจ format YYYY-MM-DD
$raw_from = trim((string)($_GET['date_from'] ?? ''));
$raw_to   = trim((string)($_GET['date_to']   ?? ''));

$date_from = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_from) && strtotime($raw_from)) ? $raw_from : $default_date_from;
$date_to   = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_to)   && strtotime($raw_to))   ? $raw_to   : $default_date_to;

// ให้ date_from <= date_to เสมอ
if ($date_from > $date_to) { [$date_from, $date_to] = [$date_to, $date_from]; }

// range ช่วงปัจจุบัน: เที่ยงคืนของ date_from ถึงสิ้นวัน date_to (UTC offset +7)
$range_start = $date_from . ' 00:00:00';  // Asia/Bangkok
$range_end   = $date_to   . ' 23:59:59';

// ช่วงก่อนหน้า (ความยาวเท่ากัน)
$days_diff = (int)(new DateTime($date_from))->diff(new DateTime($date_to))->days;
$prev_end   = (new DateTime($date_from, $tz_bkk))->modify('-1 day')->format('Y-m-d') . ' 23:59:59';
$prev_start = (new DateTime($date_from, $tz_bkk))->modify('-' . ($days_diff + 1) . ' days')->format('Y-m-d') . ' 00:00:00';

// label สำหรับ display
$label_from = (new DateTime($date_from))->format('d/m/Y');
$label_to   = (new DateTime($date_to))->format('d/m/Y');

// ============================================================
// HELPER: คำนวณ % เปลี่ยนแปลง
// คืน null ถ้าช่วงก่อนหน้าเป็น 0 (ซ่อน badge)
// ============================================================
function calcPct(float $current, float $previous): ?float {
    if ($previous == 0) return null;
    return round((($current - $previous) / $previous) * 100, 1);
}

// ============================================================
// 1. ยอดขายรวมในช่วงที่เลือก (ไม่นับ cancelled)
// ============================================================
$stmt_sales = $conn->prepare("
    SELECT COALESCE(SUM(total_amount), 0)
    FROM orders
    WHERE status != 'cancelled'
      AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
      AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
");
$stmt_sales->execute([$range_start, $range_end]);
$total_sales = (float)$stmt_sales->fetchColumn();

$stmt_sales_prev = $conn->prepare("
    SELECT COALESCE(SUM(total_amount), 0)
    FROM orders
    WHERE status != 'cancelled'
      AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
      AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
");
$stmt_sales_prev->execute([$prev_start, $prev_end]);
$prev_sales = (float)$stmt_sales_prev->fetchColumn();
$pct_sales  = calcPct($total_sales, $prev_sales);

// ============================================================
// 2. จำนวนออเดอร์ในช่วงที่เลือก
// ============================================================
$stmt_orders_count = $conn->prepare("
    SELECT COUNT(*)
    FROM orders
    WHERE status != 'cancelled'
      AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
      AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
");
$stmt_orders_count->execute([$range_start, $range_end]);
$total_orders = (int)$stmt_orders_count->fetchColumn();

$stmt_orders_prev = $conn->prepare("
    SELECT COUNT(*)
    FROM orders
    WHERE status != 'cancelled'
      AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
      AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
");
$stmt_orders_prev->execute([$prev_start, $prev_end]);
$prev_orders = (int)$stmt_orders_prev->fetchColumn();
$pct_orders  = calcPct($total_orders, $prev_orders);

// ============================================================
// 3. สมาชิกใหม่ในช่วงที่เลือก (registered_at หรือ created_at)
// ============================================================
try {
    $stmt_users_count = $conn->prepare("
        SELECT COUNT(*)
        FROM users
        WHERE role = 'customer'
          AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
          AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
    ");
    $stmt_users_count->execute([$range_start, $range_end]);
    $total_users = (int)$stmt_users_count->fetchColumn();

    $stmt_users_prev = $conn->prepare("
        SELECT COUNT(*)
        FROM users
        WHERE role = 'customer'
          AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
          AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
    ");
    $stmt_users_prev->execute([$prev_start, $prev_end]);
    $prev_users  = (int)$stmt_users_prev->fetchColumn();
    $pct_users   = calcPct($total_users, $prev_users);
} catch (Exception $e) {
    // fallback: ถ้าตาราง users ไม่มีคอลัมน์ created_at
    $stmt_users_count = $conn->query("SELECT COUNT(*) FROM users WHERE role = 'customer'");
    $total_users = (int)$stmt_users_count->fetchColumn();
    $pct_users = null;
}

// ============================================================
// 4. จำนวนเมนูที่เปิดขาย (ไม่กรองวันที่ — เป็น current state)
// ============================================================
$stmt_active_foods = $conn->query("SELECT COUNT(*) FROM foods WHERE is_available = 1");
$active_foods = (int)$stmt_active_foods->fetchColumn();

// ============================================================
// 5. ออเดอร์ที่ยกเลิก (ในช่วงที่เลือก)
// ============================================================
try {
    $stmt_cancelled = $conn->prepare("
        SELECT COUNT(*)
        FROM orders
        WHERE status = 'cancelled'
          AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
          AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
    ");
    $stmt_cancelled->execute([$range_start, $range_end]);
    $cancelled_orders = (int)$stmt_cancelled->fetchColumn();
} catch (Exception $e) {
    $cancelled_orders = 0;
}

// ============================================================
// 6. Top5 เมนูยอดนิยม — กรองตามช่วงวันที่
// ============================================================
try {
    $stmt_top5 = $conn->prepare("
        SELECT f.food_name,
               COALESCE(f.image, '') AS image,
               SUM(od.quantity) AS total_qty,
               COALESCE(SUM(od.price * od.quantity), 0) AS total_sales
        FROM order_details od
        JOIN foods f ON od.food_id = f.food_id
        JOIN orders o ON od.order_id = o.order_id
        WHERE o.status != 'cancelled'
          AND o.created_at AT TIME ZONE 'Asia/Bangkok' >= ?
          AND o.created_at AT TIME ZONE 'Asia/Bangkok' <= ?
        GROUP BY od.food_id, f.food_name, f.image
        ORDER BY total_qty DESC
        LIMIT 5
    ");
    $stmt_top5->execute([$range_start, $range_end]);
    $top5_foods = $stmt_top5->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $top5_foods = [];
}

// ============================================================
// 7. กราฟแท่งรายวัน — ใช้ช่วงวันที่ที่เลือก, เติม 0 วันที่ไม่มีออเดอร์
// ============================================================
try {
    $stmt_daily = $conn->prepare("
        SELECT CAST(created_at AT TIME ZONE 'Asia/Bangkok' AS DATE) AS order_day,
               SUM(total_amount) AS daily_total
        FROM orders
        WHERE status != 'cancelled'
          AND created_at AT TIME ZONE 'Asia/Bangkok' >= ?
          AND created_at AT TIME ZONE 'Asia/Bangkok' <= ?
        GROUP BY order_day
        ORDER BY order_day ASC
    ");
    $stmt_daily->execute([$range_start, $range_end]);
    $db_daily = $stmt_daily->fetchAll(PDO::FETCH_KEY_PAIR); // date => amount

    // สร้าง array ทุกวันในช่วง เติม 0 ถ้าไม่มีข้อมูล
    $daily_revenue = [];
    $cursor = new DateTime($date_from, $tz_bkk);
    $end_dt = new DateTime($date_to,   $tz_bkk);
    while ($cursor <= $end_dt) {
        $d_key   = $cursor->format('Y-m-d');
        $d_label = $cursor->format('d/m');
        $daily_revenue[] = [
            'order_date'  => $d_label,
            'daily_total' => isset($db_daily[$d_key]) ? (float)$db_daily[$d_key] : 0,
        ];
        $cursor->modify('+1 day');
    }
} catch (Exception $e) {
    $daily_revenue = [];
}

// ============================================================
// 7b. ยอดขายแยกหมวดหมู่ — กรองตามช่วงวันที่ (แทน hardcoded)
// ============================================================
try {
    $stmt_cat = $conn->prepare("
        SELECT
            COALESCE(f.category, 'อื่นๆ') AS category,
            COALESCE(SUM(od.price * od.quantity), 0) AS cat_sales
        FROM order_details od
        JOIN foods f ON od.food_id = f.food_id
        JOIN orders o ON od.order_id = o.order_id
        WHERE o.status != 'cancelled'
          AND o.created_at AT TIME ZONE 'Asia/Bangkok' >= ?
          AND o.created_at AT TIME ZONE 'Asia/Bangkok' <= ?
        GROUP BY f.category
        ORDER BY cat_sales DESC
    ");
    $stmt_cat->execute([$range_start, $range_end]);
    $cat_rows = $stmt_cat->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $cat_rows = [];
}

// สร้าง label/data สำหรับ Chart.js และ legend
$cat_total = array_sum(array_column($cat_rows, 'cat_sales')) ?: 1;
$cat_map   = ['main' => 'อาหารตามสั่ง', 'noodle' => 'ก๋วยเตี๋ยว', 'set' => 'เซ็ตสุดคุ้ม', 'drink' => 'เครื่องดื่ม', 'dessert' => 'ของหวาน'];
$cat_colors = ['#7C3AED','#3B82F6','#F59E0B','#EC4899','#10B981','#06B6D4','#8B5CF6','#F97316'];
$donut_labels = [];
$donut_data   = [];
$donut_colors = [];
$legend_rows  = [];
foreach ($cat_rows as $i => $cr) {
    $lbl   = $cat_map[$cr['category']] ?? htmlspecialchars($cr['category']);
    $val   = (float)$cr['cat_sales'];
    $pct   = round(($val / $cat_total) * 100, 1);
    $color = $cat_colors[$i % count($cat_colors)];
    $donut_labels[] = $lbl;
    $donut_data[]   = $val;
    $donut_colors[] = $color;
    $legend_rows[]  = ['label' => $lbl, 'pct' => $pct, 'color' => $color];
}

// ============================================================
// ดึง 5 รายการออเดอร์ล่าสุด (all-time — ไม่กรองวันที่ เหมาะสม)
// ============================================================
try {
    $stmt_recent_orders = $conn->query("
        SELECT o.order_id, o.total_amount, o.status, o.created_at,
               COALESCE(NULLIF(o.customer_name, ''), NULLIF(u.fullname, ''), u.phone, 'ลูกค้าทั่วไป') AS display_name,
               (
                   SELECT STRING_AGG(CONCAT(f.food_name, CASE WHEN od.quantity > 1 THEN CONCAT(' x', od.quantity) ELSE '' END), ' + ')
                   FROM order_details od
                   JOIN foods f ON od.food_id = f.food_id
                   WHERE od.order_id = o.order_id
               ) AS items_summary
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.user_id
        ORDER BY o.created_at DESC, o.order_id DESC
        LIMIT 5
    ");
    $recent_orders = $stmt_recent_orders->fetchAll(PDO::FETCH_ASSOC);

    // ดึง Add-ons สำหรับ 5 ออเดอร์ล่าสุด
    if (!empty($recent_orders)) {
        $r_oids = array_values(array_unique(array_filter(array_map('intval', array_column($recent_orders, 'order_id')))));
        if (!empty($r_oids)) {
            try {
                $p_oids = implode(',', array_fill(0, count($r_oids), '?'));
                $st_ad = $conn->prepare("
                    SELECT order_id, addon_name 
                    FROM order_item_addons 
                    WHERE order_id IN ($p_oids)
                    ORDER BY id ASC
                ");
                $st_ad->execute($r_oids);
                $all_ads = $st_ad->fetchAll(PDO::FETCH_ASSOC);
                $ad_map = [];
                foreach ($all_ads as $ad) {
                    $ad_map[(int)$ad['order_id']][] = $ad['addon_name'];
                }
                foreach ($recent_orders as &$ro) {
                    $oid = (int)$ro['order_id'];
                    if (!empty($ad_map[$oid])) {
                        $ro['items_summary'] .= ' (+' . implode(', ', array_unique($ad_map[$oid])) . ')';
                    }
                }
                unset($ro);
            } catch (Exception $e) {}
        }
    }
} catch (Exception $e) {
    $recent_orders = [];
}

// 8. ดึง Tier List ลูกค้าสั่งเยอะที่สุด TOP 10
try {
    $stmt_vip = $conn->query("
        SELECT
            o.user_id,
            COALESCE(u.fullname, o.customer_name, u.phone, 'ลูกค้าทั่วไป') AS display_name,
            u.phone,
            COUNT(DISTINCT o.order_id) AS total_orders,
            SUM(o.total_amount) AS total_spent
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.user_id
        WHERE o.status != 'cancelled'
        GROUP BY o.user_id, u.fullname, o.customer_name, u.phone
        ORDER BY total_spent DESC
        LIMIT 10
    ");
    $vip_customers = $stmt_vip->fetchAll(PDO::FETCH_ASSOC);
    $max_spent = !empty($vip_customers) ? (float)$vip_customers[0]['total_spent'] : 1;
} catch (Exception $e) {
    $vip_customers = [];
    $max_spent = 1;
}

// ฟังก์ชันกำหนด Tier
function getTierInfo(int $rank): array {
    return match(true) {
        $rank === 1       => ['class' => 'tier-sss', 'label' => '👑 SSS Mythic', 'row' => 'top-1', 'av_color' => 'background:linear-gradient(135deg,#7c3aed,#a855f7)'],
        $rank <= 3        => ['class' => 'tier-ss',  'label' => '💎 SS Diamond', 'row' => 'top-2', 'av_color' => 'background:linear-gradient(135deg,#06b6d4,#38bdf8)'],
        $rank <= 5        => ['class' => 'tier-s',   'label' => '🥇 S Gold',     'row' => 'top-3', 'av_color' => 'background:linear-gradient(135deg,#f59e0b,#fbbf24)'],
        $rank <= 7        => ['class' => 'tier-a',   'label' => '🥈 A Silver',   'row' => '',      'av_color' => 'background:linear-gradient(135deg,#94a3b8,#cbd5e1)'],
        default           => ['class' => 'tier-b',   'label' => '🥉 B Bronze',   'row' => '',      'av_color' => 'background:linear-gradient(135deg,#b45309,#d97706)'],
    };
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title>TwoFood Admin - แผงควบคุมระบบหลังบ้าน & สถิติตลาด</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/chat.css">
    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        /* ============================================================
           MOBILE-ONLY STYLES (<= 767px) — REDESIGNED BASED ON MOCKUP
           ============================================================ */
        @media (max-width: 767px) {
            html, body {
                font-family: 'Prompt', sans-serif;
                background: #F4F0FF;
                overflow-x: hidden;
                margin: 0; padding: 0;
            }
            body {
                padding-bottom: calc(76px + env(safe-area-inset-bottom, 0px));
                position: relative;
            }
            .adm-desktop-wrap { display: none !important; }
            .adm-mobile-wrap { display: block !important; }

            /* Background Blobs */
            body::after {
                content: ''; position: fixed; bottom: 60px; left: -60px;
                width: 220px; height: 220px;
                background: radial-gradient(circle, rgba(167,139,250,0.18) 0%, rgba(236,72,153,0.10) 60%, transparent 100%);
                border-radius: 50%; pointer-events: none; z-index: 0;
            }
            body::before {
                content: ''; position: fixed; bottom: 40px; right: -70px;
                width: 200px; height: 200px;
                background: radial-gradient(circle, rgba(236,72,153,0.13) 0%, rgba(167,139,250,0.10) 60%, transparent 100%);
                border-radius: 50%; pointer-events: none; z-index: 0;
            }

            /* === HEADER === */
            .adm-m-header {
                background: linear-gradient(135deg, #5B21D8 0%, #7C3AED 100%);
                padding: 10px 14px;
                display: flex; align-items: center; justify-content: space-between;
                position: sticky; top: 0; z-index: 1040;
                box-shadow: 0 4px 18px rgba(91,33,216,0.30);
                box-sizing: border-box;
            }
            .adm-m-header .header-left {
                display: flex; align-items: center; gap: 8px; min-width: 0;
            }
            .adm-m-header .btn-hamburger {
                background: rgba(255,255,255,0.2); border: none; color: #fff;
                border-radius: 10px; width: 34px; height: 34px;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.25rem; line-height: 1; flex-shrink: 0;
            }
            .adm-m-header .brand-link {
                display: flex; align-items: center; gap: 6px; text-decoration: none; min-width: 0;
            }
            .adm-m-header .brand-text {
                font-family: 'Kanit', sans-serif;
                font-size: 1.1rem; font-weight: 700; color: #fff; letter-spacing: -0.3px; white-space: nowrap;
            }
            .adm-m-header .brand-text span { color: #FCD34D; }
            .adm-m-header .header-right {
                display: flex; align-items: center; gap: 8px; flex-shrink: 0;
            }
            .adm-m-header .btn-bell-wrap {
                position: relative; color: #fff; font-size: 1.2rem; text-decoration: none; padding: 4px; line-height: 1;
                display: flex; align-items: center; justify-content: center;
            }
            .adm-m-header .bell-badge {
                position: absolute; top: -2px; right: -2px;
                background: #ef4444; color: #fff; font-size: 0.58rem; font-weight: 800;
                min-width: 15px; height: 15px; border-radius: 999px;
                display: flex; align-items: center; justify-content: center; padding: 0 3px;
            }
            .adm-m-header .btn-avatar {
                width: 32px; height: 32px; background: #FCD34D; color: #1e1b4b;
                border-radius: 50%; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.88rem; text-decoration: none;
                box-shadow: 0 2px 8px rgba(252,211,77,0.4); flex-shrink: 0;
            }

            /* Mobile Order Notification Panel */
            @keyframes mobileBellShake {
                0% { transform: rotate(0); }
                15% { transform: rotate(18deg); }
                30% { transform: rotate(-18deg); }
                45% { transform: rotate(12deg); }
                60% { transform: rotate(-12deg); }
                75% { transform: rotate(6deg); }
                85% { transform: rotate(-6deg); }
                100% { transform: rotate(0); }
            }
            .adm-m-header .btn-bell-wrap.bell-shaking i {
                animation: mobileBellShake 1.2s ease-in-out infinite;
                color: #FCD34D !important;
                display: inline-block;
            }
            .mobile-notif-dropdown {
                position: absolute;
                top: calc(100% + 8px);
                right: 12px;
                width: calc(100vw - 24px);
                max-width: 360px;
                background: #ffffff;
                border-radius: 16px;
                box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2), 0 2px 8px rgba(0, 0, 0, 0.08);
                border: 1px solid rgba(0, 0, 0, 0.08);
                z-index: 1050;
                display: none;
                overflow: hidden;
                animation: mobileNotifSlideDown 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            }
            @keyframes mobileNotifSlideDown {
                from { opacity: 0; transform: translateY(-10px); }
                to { opacity: 1; transform: translateY(0); }
            }
            .mobile-notif-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding: 12px 16px;
                background: #FAF5FF;
                border-bottom: 1px solid #F3E8FF;
            }
            .mobile-notif-title {
                font-weight: 700;
                font-size: 0.95rem;
                color: #1E1B4B;
                display: flex;
                align-items: center;
                gap: 6px;
                margin: 0;
            }
            .mobile-notif-tag {
                background: #EF4444;
                color: #ffffff;
                font-size: 0.68rem;
                font-weight: 700;
                padding: 3px 8px;
                border-radius: 999px;
            }
            .mobile-notif-body {
                max-height: 350px;
                overflow-y: auto;
                padding: 10px 12px;
                display: flex;
                flex-direction: column;
                gap: 8px;
                -webkit-overflow-scrolling: touch;
            }
            .mobile-order-card {
                border-radius: 12px;
                padding: 12px;
                border: 1px solid #E5E7EB;
                transition: all 0.2s ease;
                text-decoration: none;
                color: inherit;
                display: block;
            }
            .mobile-order-card.unread {
                background-color: #F3E8FF !important;
                border-color: #D8B4FE !important;
            }
            .mobile-order-card.read {
                background-color: #FFFFFF !important;
                border-color: #F3F4F6 !important;
            }
            .mobile-order-card-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                margin-bottom: 6px;
                font-weight: 700;
                font-size: 0.88rem;
                color: #1E1B4B;
            }
            .mobile-order-card-time {
                font-size: 0.75rem;
                color: #6B7280;
                font-weight: 500;
            }
            .mobile-order-card-detail {
                font-size: 0.8rem;
                color: #374151;
                line-height: 1.45;
            }
            .mobile-order-card-detail div {
                margin-bottom: 2px;
            }
            .mobile-order-status-badge {
                display: inline-block;
                padding: 2px 8px;
                border-radius: 6px;
                font-size: 0.72rem;
                font-weight: 700;
                background-color: #FEF3C7;
                color: #92400E;
            }
            .mobile-notif-footer {
                padding: 10px 12px;
                border-top: 1px solid #F3F4F6;
                background: #FFFFFF;
                text-align: center;
            }
            .mobile-notif-btn-all {
                display: block;
                width: 100%;
                padding: 9px 0;
                background: #DC2626;
                color: #FFFFFF !important;
                font-weight: 700;
                font-size: 0.85rem;
                border-radius: 999px;
                text-decoration: none;
                transition: background 0.2s ease;
            }
            .mobile-notif-btn-all:active {
                background: #B91C1C;
            }

            /* === OFFCANVAS SIDEBAR (Dark Navy Mobile Sidebar) === */
            #adminSidebarOffcanvas.offcanvas {
                background: #0f172a !important; /* Dark Navy */
                color: #ffffff !important;
                width: 285px !important;
                border-right: 1px solid rgba(255, 255, 255, 0.08);
                box-shadow: 10px 0 30px rgba(0,0,0,0.5);
                z-index: 1090 !important;
            }
            #adminSidebarOffcanvas .offcanvas-header {
                padding: 16px 20px;
                background: #0f172a;
                border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
                display: flex; align-items: center; justify-content: space-between;
            }
            #adminSidebarOffcanvas .offcanvas-title {
                font-family: 'Kanit', sans-serif;
                font-size: 1.15rem; font-weight: 700; color: #ffffff; letter-spacing: -0.3px; margin: 0;
            }
            #adminSidebarOffcanvas .offcanvas-title span {
                color: #FCD34D;
            }
            #adminSidebarOffcanvas .btn-close-white {
                opacity: 0.8; font-size: 0.9rem; padding: 8px; transition: opacity 0.2s ease;
            }
            #adminSidebarOffcanvas .btn-close-white:hover {
                opacity: 1;
            }
            #adminSidebarOffcanvas .offcanvas-body {
                padding: 12px 0 24px 0 !important;
                overflow-y: auto;
                max-height: 100vh;
            }
            #adminSidebarOffcanvas .adm-m-menu-list {
                display: flex; flex-direction: column; gap: 2px;
            }
            #adminSidebarOffcanvas .adm-m-menu-item {
                display: flex; align-items: center; gap: 14px;
                padding: 14px 22px;
                color: rgba(255, 255, 255, 0.65);
                text-decoration: none; font-size: 0.92rem; font-weight: 500;
                transition: all 0.2s ease;
                border-left: 4px solid transparent;
            }
            #adminSidebarOffcanvas .adm-m-menu-item i {
                font-size: 1.2rem; width: 24px; text-align: center;
                color: rgba(255, 255, 255, 0.45); transition: color 0.2s ease;
            }
            #adminSidebarOffcanvas .adm-m-menu-item:hover,
            #adminSidebarOffcanvas .adm-m-menu-item:focus {
                background: rgba(255, 255, 255, 0.05);
                color: #ffffff;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.active {
                background: linear-gradient(90deg, rgba(124, 58, 237, 0.28) 0%, rgba(124, 58, 237, 0.05) 100%);
                color: #ffffff !important; font-weight: 700;
                border-left-color: #FCD34D;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.active i {
                color: #FCD34D !important;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.logout-item {
                color: #f87171; margin-top: 16px;
                border-top: 1px solid rgba(255, 255, 255, 0.1); padding-top: 18px;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.logout-item i {
                color: #f87171;
            }

            /* === MAIN AREA === */
            .adm-m-main {
                padding: 12px 12px 0; position: relative; z-index: 1; box-sizing: border-box; width: 100%;
            }

            /* === TITLE BLOCK === */
            .adm-m-title-card {
                background: #fff; border-radius: 20px;
                border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                padding: 12px 14px; margin-bottom: 12px;
                display: flex; flex-direction: column; gap: 10px;
                box-sizing: border-box; width: 100%;
            }
            .adm-m-title-top {
                display: flex; align-items: center; gap: 12px; width: 100%; min-width: 0;
            }
            .adm-m-title-icon {
                width: 42px; height: 42px;
                background: linear-gradient(135deg, #7C3AED, #6D28D9);
                border-radius: 14px; color: #fff; font-size: 1.25rem;
                display: flex; align-items: center; justify-content: center;
                box-shadow: 0 4px 12px rgba(124,58,237,0.25); flex-shrink: 0;
            }
            .adm-m-title-text {
                flex: 1; min-width: 0;
            }
            .adm-m-title-text h2 {
                font-size: 0.98rem; font-weight: 800; color: #1e1b4b; margin: 0; line-height: 1.25;
                white-space: normal; word-break: break-word;
            }
            .adm-m-title-text p {
                font-size: 0.72rem; color: #8B5CF6; margin: 2px 0 0; font-weight: 500;
                white-space: normal;
            }
            .adm-m-date-btn {
                background: #F5F3FF; border: 1px solid #DDD6FE; border-radius: 999px;
                padding: 4px 10px; font-size: 0.68rem; font-weight: 600; color: #6D28D9;
                display: inline-flex; align-items: center; gap: 5px; align-self: flex-start;
                white-space: nowrap; max-width: 100%; overflow: hidden; text-overflow: ellipsis;
            }

            /* === 4 METRIC CARDS GRID (2 cols) === */
            .adm-m-metrics-grid {
                display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px;
                width: 100%; box-sizing: border-box;
            }
            .adm-m-metric-card {
                background: #fff; border-radius: 18px;
                border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                padding: 12px 10px; display: flex; flex-direction: column; justify-content: space-between;
                min-width: 0; box-sizing: border-box; height: 100%;
            }
            .adm-m-metric-card-link {
                text-decoration: none !important;
                color: inherit !important;
                cursor: pointer;
                transition: transform 0.15s ease, box-shadow 0.15s ease, border-color 0.15s ease;
            }
            .adm-m-metric-card-link:hover,
            .adm-m-metric-card-link:focus {
                border-color: #10B981 !important;
                box-shadow: 0 8px 24px rgba(16, 185, 129, 0.15) !important;
            }
            .adm-m-metric-card-link:active {
                transform: scale(0.97);
                box-shadow: 0 2px 8px rgba(16, 185, 129, 0.12) !important;
            }
            .adm-m-metric-top {
                display: flex; align-items: center; gap: 8px; width: 100%; min-width: 0;
            }
            .adm-m-metric-icon {
                width: 32px; height: 32px; border-radius: 10px;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.95rem; flex-shrink: 0;
            }
            .adm-m-metric-icon.emerald { background: #DCFCE7; color: #10B981; }
            .adm-m-metric-icon.purple  { background: #F3E8FF; color: #7C3AED; }
            .adm-m-metric-icon.amber   { background: #FEF9C3; color: #F59E0B; }
            .adm-m-metric-icon.pink    { background: #FCE7F3; color: #EC4899; }

            .adm-m-metric-label {
                font-size: 0.7rem; font-weight: 700; color: #64748b; line-height: 1.2;
                flex: 1; min-width: 0; word-break: break-word;
            }
            .adm-m-metric-value {
                font-size: 1.1rem; font-weight: 800; color: #1e1b4b; line-height: 1.2; margin-top: 6px;
                white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            }
            .adm-m-metric-value small {
                font-size: 0.72rem; font-weight: 600; color: #64748b;
            }
            .adm-m-metric-trend {
                font-size: 0.65rem; font-weight: 700; display: flex; align-items: center; gap: 2px; margin-top: 4px;
                white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            }
            .adm-m-metric-trend.up { color: #10B981; }
            .adm-m-metric-trend.down { color: #EF4444; }

            /* === ANALYTICS CHARTS CARDS === */
            .adm-m-chart-card {
                background: #fff; border-radius: 20px;
                border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                padding: 14px; margin-bottom: 12px;
                box-sizing: border-box; width: 100%; overflow: hidden;
            }
            .adm-m-chart-header {
                display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; min-width: 0;
            }
            .adm-m-chart-title {
                font-size: 0.88rem; font-weight: 800; color: #1e1b4b;
                display: flex; align-items: center; gap: 6px; min-width: 0;
            }
            .adm-m-chart-badge {
                background: #F5F3FF; color: #7C3AED; border: 1px solid #DDD6FE;
                border-radius: 999px; font-size: 0.65rem; font-weight: 700; padding: 2px 8px; flex-shrink: 0;
            }
            .adm-m-chart-box {
                position: relative; height: 180px; width: 100%; margin: 0 auto;
            }

            /* Legend List for Doughnut Chart */
            .adm-m-donut-legend {
                display: flex; flex-direction: column; gap: 6px; margin-top: 12px;
                border-top: 1px dashed #EDE9FE; padding-top: 10px;
            }
            .adm-m-legend-item {
                display: flex; align-items: center; justify-content: space-between;
                font-size: 0.72rem; font-weight: 600; color: #475569; min-width: 0;
            }
            .adm-m-legend-left {
                display: flex; align-items: center; gap: 6px; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
            }
            .adm-m-legend-dot {
                width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0;
            }

            /* === VIP SECTION === */
            .adm-m-vip-banner {
                background: linear-gradient(135deg, #7C3AED 0%, #EC4899 100%);
                border-radius: 18px; padding: 12px 14px; color: #fff;
                box-shadow: 0 6px 20px rgba(124,58,237,0.3);
                display: flex; align-items: center; justify-content: space-between; gap: 8px;
                margin-bottom: 12px; box-sizing: border-box; width: 100%;
            }
            .adm-m-vip-banner-left {
                display: flex; align-items: center; gap: 8px; min-width: 0;
            }
            .adm-m-vip-banner-left i { font-size: 1.4rem; color: #FCD34D; flex-shrink: 0; }
            .adm-m-vip-banner-text { min-width: 0; }
            .adm-m-vip-banner-text h3 {
                font-size: 0.88rem; font-weight: 800; margin: 0; color: #fff; line-height: 1.1;
                white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            }
            .adm-m-vip-banner-text p {
                font-size: 0.68rem; margin: 2px 0 0; opacity: 0.9; font-weight: 500;
                white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
            }
            .adm-m-vip-btn {
                background: #fff; color: #7C3AED; border-radius: 999px;
                padding: 4px 10px; font-size: 0.72rem; font-weight: 800; text-decoration: none;
                white-space: nowrap; flex-shrink: 0; box-shadow: 0 2px 6px rgba(0,0,0,0.1);
            }

            /* VIP Cards Grid (2 cols) */
            .adm-m-vip-grid {
                display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px;
                width: 100%; box-sizing: border-box;
            }
            .adm-m-vip-card {
                border-radius: 18px; padding: 12px 10px;
                display: flex; flex-direction: column; align-items: center; text-align: center;
                position: relative; box-shadow: 0 6px 20px rgba(0,0,0,0.04); min-width: 0; box-sizing: border-box;
            }
            .adm-m-vip-card.rank-1 {
                background: #FFFDF0; border: 1.5px solid #FDE68A;
            }
            .adm-m-vip-card.rank-2 {
                background: #F0F9FF; border: 1.5px solid #BAE6FD;
            }
            .adm-m-vip-crown {
                position: absolute; top: 6px; left: 10px; font-size: 1rem;
            }
            .adm-m-vip-badge {
                position: absolute; top: 6px; right: 8px;
                border-radius: 999px; font-size: 0.62rem; font-weight: 800; padding: 2px 7px; color: #fff;
            }
            .adm-m-vip-card.rank-1 .adm-m-vip-badge { background: #F59E0B; }
            .adm-m-vip-card.rank-2 .adm-m-vip-badge { background: #0284C7; }

            .adm-m-vip-avatar {
                width: 44px; height: 44px; border-radius: 50%; color: #fff; font-weight: 800;
                display: flex; align-items: center; justify-content: center; font-size: 1.1rem;
                margin: 6px 0 6px; box-shadow: 0 3px 10px rgba(0,0,0,0.15); flex-shrink: 0;
            }
            .adm-m-vip-card.rank-1 .adm-m-vip-avatar { background: #F59E0B; }
            .adm-m-vip-card.rank-2 .adm-m-vip-avatar { background: #0284C7; }

            .adm-m-vip-name {
                font-size: 0.78rem; font-weight: 800; color: #1e1b4b; line-height: 1.2;
                width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
            }
            .adm-m-vip-phone {
                font-size: 0.65rem; color: #94a3b8; font-weight: 500; margin-top: 2px;
                width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
            }
            .adm-m-vip-stats {
                display: flex; align-items: center; justify-content: space-around; width: 100%;
                border-top: 1px dashed rgba(0,0,0,0.08); margin-top: 8px; padding-top: 6px;
            }
            .adm-m-vip-stat-num {
                font-size: 0.82rem; font-weight: 800; color: #EC4899; line-height: 1;
            }
            .adm-m-vip-stat-num.blue { color: #7C3AED; }
            .adm-m-vip-stat-label {
                font-size: 0.58rem; color: #94a3b8; font-weight: 600; margin-top: 2px;
            }

            /* === BOTTOM NAVIGATION (Mobile Admin Only - 3 Items) === */
            .adm-m-bottom-nav {
                position: fixed; bottom: 0; left: 0; right: 0;
                height: calc(62px + env(safe-area-inset-bottom, 0px));
                background: #fff; border-radius: 25px 25px 0 0;
                box-shadow: 0 -4px 24px rgba(109,40,217,0.10);
                border-top: 1px solid #EDE9FE;
                display: flex; align-items: flex-start; justify-content: space-around;
                z-index: 1050; padding: 10px 6px 0; box-sizing: border-box;
            }
            .adm-m-nav-item {
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                color: #94a3b8; text-decoration: none;
                font-size: 0.65rem; font-weight: 600;
                position: relative; flex: 1; gap: 2px;
                transition: color 0.15s ease;
            }
            .adm-m-nav-item i { font-size: 1.3rem; }
            .adm-m-nav-item.active { color: #7C3AED; font-weight: 700; }
            .adm-m-nav-item.active::after {
                content: ''; position: absolute; bottom: -8px; left: 50%;
                transform: translateX(-50%); width: 24px; height: 3px;
                background: linear-gradient(135deg, #7C3AED, #EC4899); border-radius: 999px;
            }
        }

        @media (min-width: 768px) {
            .adm-mobile-wrap { display: none !important; }
            .adm-desktop-wrap { display: flex !important; flex-direction: column; min-height: 100vh; background-color: #F8F6FC; font-family: 'Prompt', sans-serif; color: #1E1B4B; margin: 0; padding: 0; }

            /* 1. TOP NAVBAR */
            .adm-d-navbar {
                background: linear-gradient(135deg, #6C2BD9 0%, #7C3AED 100%);
                box-shadow: 0 4px 20px rgba(108, 43, 217, 0.2);
                position: sticky; top: 0; z-index: 1000;
                padding: 0 28px; height: 72px;
                display: flex; align-items: center;
            }
            .adm-d-nav-container {
                width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 20px;
            }
            .adm-d-brand {
                display: flex; align-items: center; gap: 10px; text-decoration: none; color: #FFFFFF;
            }
            .adm-d-brand:hover { color: #FFFFFF; }
            .adm-d-brand-logo { font-size: 1.8rem; line-height: 1; }
            .adm-d-brand-text {
                font-family: 'Kanit', sans-serif; font-size: 1.45rem; font-weight: 700; color: #FFFFFF; letter-spacing: -0.3px; white-space: nowrap;
            }
            .adm-d-brand-badge {
                background: rgba(255, 255, 255, 0.2); color: #FCD34D; font-size: 0.82rem; padding: 3px 10px; border-radius: 8px; font-weight: 600; margin-left: 6px;
            }
            .adm-d-nav-center { flex: 1; max-width: 460px; }
            .adm-d-search-box { position: relative; width: 100%; }
            .adm-d-search-box .search-icon {
                position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: rgba(255, 255, 255, 0.75); font-size: 1.05rem;
            }
            .adm-d-search-input {
                width: 100%; background: rgba(255, 255, 255, 0.18); border: 1px solid rgba(255, 255, 255, 0.3);
                border-radius: 999px; padding: 9px 16px 9px 44px; color: #FFFFFF; font-size: 0.9rem; outline: none; transition: all 0.2s ease;
            }
            .adm-d-search-input::placeholder { color: rgba(255, 255, 255, 0.75); }
            .adm-d-search-input:focus {
                background: rgba(255, 255, 255, 0.28); border-color: #FFFFFF; box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.25);
            }
            .adm-d-nav-right { display: flex; align-items: center; gap: 18px; }
            .adm-d-notif-btn {
                position: relative; color: #FFFFFF; font-size: 1.3rem;
                width: 42px; height: 42px; border-radius: 50%; background: rgba(255, 255, 255, 0.15);
                display: flex; align-items: center; justify-content: center; transition: background 0.2s ease;
                cursor: pointer; border: none; outline: none;
            }
            .adm-d-notif-btn:hover { background: rgba(255, 255, 255, 0.28); color: #FFFFFF; }
            .adm-d-notif-badge {
                position: absolute; top: 2px; right: 2px; background: #EF4444; color: #FFFFFF;
                font-size: 0.68rem; font-weight: 800; min-width: 18px; height: 18px; border-radius: 999px;
                display: none; align-items: center; justify-content: center; border: 2px solid #6C2BD9;
            }
            /* Notification Dropdown */
            #admin-notif-wrap { position: relative; }
            #admin-notif-dropdown {
                display: none;
                position: absolute; top: calc(100% + 14px); right: 0;
                width: 340px; background: #ffffff;
                border-radius: 18px; box-shadow: 0 20px 50px rgba(0,0,0,0.18), 0 4px 12px rgba(108,43,217,0.08);
                border: 1px solid #EDE9FE; z-index: 9999;
                animation: notifSlideDown 0.22s cubic-bezier(0.16, 1, 0.3, 1);
                overflow: hidden;
            }
            @keyframes notifSlideDown {
                from { opacity: 0; transform: translateY(-10px); }
                to   { opacity: 1; transform: translateY(0); }
            }
            .admin-notif-dropdown-header {
                display: flex; align-items: center; justify-content: space-between;
                padding: 14px 18px; background: linear-gradient(135deg, #F3E8FF, #EDE9FE);
                border-bottom: 1px solid #DDD6FE;
            }
            .admin-notif-dropdown-title {
                font-size: 0.9rem; font-weight: 800; color: #1e1b4b;
                display: flex; align-items: center; gap: 6px; margin: 0;
            }
            .admin-notif-clear-btn {
                font-size: 0.72rem; color: #7C3AED; background: none;
                border: none; cursor: pointer; font-weight: 600; padding: 0;
                font-family: 'Prompt', sans-serif;
            }
            .admin-notif-clear-btn:hover { color: #5B21B6; }
            #admin-notif-list { max-height: 320px; overflow-y: auto; }
            #admin-notif-empty {
                text-align: center; padding: 32px 20px;
                color: #94a3b8; font-size: 0.85rem;
            }
            .admin-notif-dropdown-footer {
                padding: 12px 18px; border-top: 1px solid #F3E8FF; text-align: center;
            }
            .admin-notif-view-all {
                display: inline-block; background: linear-gradient(135deg, #7C3AED, #6C2BD9);
                color: #fff; border-radius: 10px; padding: 8px 20px;
                font-size: 0.82rem; font-weight: 700; text-decoration: none;
                transition: opacity 0.2s;
            }
            .admin-notif-view-all:hover { opacity: 0.88; color: #fff; }
            .adm-d-profile-dropdown {
                display: flex; align-items: center; gap: 10px; cursor: pointer; background: rgba(255, 255, 255, 0.12);
                padding: 5px 14px 5px 6px; border-radius: 999px; border: 1px solid rgba(255, 255, 255, 0.2); transition: background 0.2s ease;
            }
            .adm-d-profile-dropdown:hover { background: rgba(255, 255, 255, 0.22); }
            .adm-d-avatar {
                width: 36px; height: 36px; border-radius: 50%; background: #FCD34D; color: #1E1B4B;
                font-weight: 800; display: flex; align-items: center; justify-content: center; font-size: 1rem;
                box-shadow: 0 2px 8px rgba(0,0,0,0.15);
            }
            .adm-d-user-info { display: flex; flex-direction: column; }
            .adm-d-user-name { font-size: 0.88rem; font-weight: 700; color: #FFFFFF; line-height: 1.2; }
            .adm-d-user-role { font-size: 0.72rem; color: rgba(255, 255, 255, 0.8); font-weight: 400; }
            .adm-d-drop-icon { color: rgba(255, 255, 255, 0.8); font-size: 0.8rem; }

            /* LAYOUT BODY */
            .adm-d-layout { display: flex; flex: 1; min-height: calc(100vh - 72px - 56px); }

            /* 2. SIDEBAR */
            .adm-d-sidebar {
                width: 260px; background: #FFFFFF; border-right: 1px solid #EDE9FE;
                display: flex; flex-direction: column; justify-content: space-between;
                padding: 24px 16px; box-shadow: 4px 0 20px rgba(108, 43, 217, 0.03); flex-shrink: 0;
            }
            .adm-d-sidebar-menu { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
            .adm-d-menu-item a {
                display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px;
                text-decoration: none; color: #64748B; font-size: 0.95rem; font-weight: 500; transition: all 0.2s ease;
            }
            .adm-d-menu-item a i {
                font-size: 1.2rem; width: 24px; text-align: center; color: #94A3B8; transition: color 0.2s ease;
            }
            .adm-d-menu-badge {
                margin-left: auto; background: #EF4444; color: #FFFFFF; font-size: 0.72rem; font-weight: 700;
                padding: 2px 8px; border-radius: 999px;
            }
            .adm-d-menu-badge:empty { display: none !important; }
            .adm-d-menu-item a:hover { background: #F5F3FF; color: #7C3AED; }
            .adm-d-menu-item a:hover i { color: #7C3AED; }
            .adm-d-menu-item.active a { background: #F3E8FF; color: #7C3AED; font-weight: 700; }
            .adm-d-menu-item.active a i { color: #7C3AED; }

            .adm-d-sidebar-footer { padding-top: 16px; border-top: 1px solid #F3E8FF; }
            .adm-d-logout-btn {
                display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px;
                text-decoration: none; color: #EF4444; font-size: 0.95rem; font-weight: 600; transition: background 0.2s ease;
            }
            .adm-d-logout-btn:hover { background: #FEF2F2; color: #DC2626; }

            /* MAIN CONTENT */
            .adm-d-main-content { flex: 1; padding: 32px 36px; overflow-x: hidden; }

            /* 3. HEADER CONTENT */
            .adm-d-header-content { display: flex; align-items: center; justify-content: space-between; margin-bottom: 28px; }
            .adm-d-header-title-box { display: flex; align-items: center; gap: 16px; }
            .adm-d-header-icon {
                width: 52px; height: 52px; border-radius: 16px;
                background: linear-gradient(135deg, #7C3AED 0%, #6C2BD9 100%); color: #FFFFFF;
                font-size: 1.5rem; display: flex; align-items: center; justify-content: center;
                box-shadow: 0 6px 16px rgba(124, 58, 237, 0.25); flex-shrink: 0;
            }
            .adm-d-title { font-size: 1.45rem; font-weight: 800; color: #1E1B4B; margin: 0; line-height: 1.2; }
            .adm-d-subtitle { font-size: 0.88rem; color: #6B7280; margin: 4px 0 0; font-weight: 400; }
            .adm-d-date-picker {
                background: #FFFFFF; border: 1px solid #EDE9FE; border-radius: 14px; padding: 10px 18px;
                font-size: 0.88rem; font-weight: 600; color: #6C2BD9; box-shadow: 0 4px 12px rgba(108, 43, 217, 0.04);
                display: flex; align-items: center; gap: 8px; cursor: pointer; transition: all 0.2s ease; white-space: nowrap;
            }
            .adm-d-date-picker:hover { border-color: #C4B5FD; box-shadow: 0 6px 16px rgba(108, 43, 217, 0.08); }

            /* 4. STATISTIC CARDS (4 Cards Grid) */
            .adm-d-stats-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; margin-bottom: 28px; }
            .adm-d-stat-card {
                background: #FFFFFF; border-radius: 18px; border: 1px solid #EDE9FE; padding: 20px;
                box-shadow: 0 4px 20px rgba(108, 43, 217, 0.05); display: flex; flex-direction: column;
                justify-content: space-between; transition: transform 0.2s ease, box-shadow 0.2s ease; min-width: 0;
            }
            .adm-d-stat-card:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(108, 43, 217, 0.1); }
            .adm-d-stat-header { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
            .adm-d-stat-icon {
                width: 44px; height: 44px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.25rem; flex-shrink: 0;
            }
            .adm-d-stat-icon.emerald { background: #DCFCE7; color: #10B981; }
            .adm-d-stat-icon.blue    { background: #E0F2FE; color: #0284C7; }
            .adm-d-stat-icon.amber   { background: #FEF3C7; color: #F59E0B; }
            .adm-d-stat-icon.purple  { background: #F3E8FF; color: #7C3AED; }
            .adm-d-stat-label { font-size: 0.88rem; font-weight: 600; color: #64748B; flex: 1; min-width: 0; }
            .adm-d-stat-value { font-size: 1.65rem; font-weight: 800; color: #1E1B4B; line-height: 1.2; margin-bottom: 8px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .adm-d-stat-value .unit { font-size: 0.95rem; font-weight: 600; color: #64748B; margin-left: 2px; }
            .adm-d-stat-footer { display: flex; align-items: center; gap: 6px; font-size: 0.78rem; }
            .adm-d-trend-badge { font-weight: 700; display: inline-flex; align-items: center; padding: 2px 6px; border-radius: 6px; }
            .adm-d-trend-badge.up { background: #DCFCE7; color: #10B981; }
            .adm-d-trend-text { color: #94A3B8; font-weight: 500; }

            /* 5. CHART SECTION */
            .adm-d-charts-grid { display: grid; grid-template-columns: 5fr 7fr; gap: 20px; margin-bottom: 28px; }
            .adm-d-chart-card {
                background: #FFFFFF; border-radius: 20px; border: 1px solid #EDE9FE; padding: 24px;
                box-shadow: 0 4px 20px rgba(108, 43, 217, 0.05); display: flex; flex-direction: column; min-width: 0;
            }
            .adm-d-chart-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px; }
            .adm-d-chart-title { font-size: 1.05rem; font-weight: 800; color: #1E1B4B; margin: 0; display: flex; align-items: center; }
            .text-purple { color: #7C3AED; }
            .text-yellow { color: #F59E0B; }
            .adm-d-link-more { font-size: 0.82rem; font-weight: 600; color: #7C3AED; text-decoration: none; transition: color 0.2s ease; }
            .adm-d-link-more:hover { color: #6C2BD9; text-decoration: underline; }

            .adm-d-donut-body { display: flex; align-items: center; gap: 20px; height: 240px; }
            .adm-d-donut-canvas-container { position: relative; width: 200px; height: 200px; flex-shrink: 0; }
            .adm-d-donut-center-text {
                position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);
                text-align: center; pointer-events: none; display: flex; flex-direction: column; align-items: center; width: 120px;
            }
            .adm-d-donut-center-text .subtext { font-size: 0.72rem; color: #64748B; font-weight: 600; }
            .adm-d-donut-center-text .valtext { font-size: 0.88rem; color: #1E1B4B; font-weight: 800; }

            .adm-d-donut-legend-list { flex: 1; display: flex; flex-direction: column; gap: 10px; min-width: 0; }
            .adm-d-donut-legend-list .legend-item { display: flex; align-items: center; justify-content: space-between; font-size: 0.82rem; font-weight: 600; min-width: 0; }
            .adm-d-donut-legend-list .legend-item .label { color: #475569; flex: 1; margin-left: 8px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .adm-d-donut-legend-list .legend-item .pct { color: #1E1B4B; font-weight: 700; flex-shrink: 0; }
            .dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; flex-shrink: 0; }
            .dot-purple { background: #7C3AED; }
            .dot-blue   { background: #3B82F6; }
            .dot-yellow { background: #F59E0B; }
            .dot-pink   { background: #EC4899; }
            .dot-teal   { background: #10B981; }

            .adm-d-bar-body { position: relative; height: 240px; width: 100%; }

            /* 6. RECENT ORDERS & 7. POPULAR MENU GRID */
            .adm-d-bottom-grid { display: grid; grid-template-columns: 7fr 5fr; gap: 20px; }

            /* 6. RECENT ORDERS TABLE CARD */
            .adm-d-table-card {
                background: #FFFFFF; border-radius: 20px; border: 1px solid #EDE9FE; padding: 24px;
                box-shadow: 0 4px 20px rgba(108, 43, 217, 0.05); min-width: 0;
            }
            .adm-d-card-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; }
            .adm-d-card-title { font-size: 1.05rem; font-weight: 800; color: #1E1B4B; margin: 0; display: flex; align-items: center; }
            .adm-d-table { width: 100%; border-collapse: collapse; }
            .adm-d-table th {
                background: #F8F6FC; color: #64748B; font-size: 0.82rem; font-weight: 700; padding: 12px 14px; text-align: left; border-bottom: 2px solid #EDE9FE;
            }
            .adm-d-table th:first-child { border-top-left-radius: 10px; border-bottom-left-radius: 10px; }
            .adm-d-table th:last-child { border-top-right-radius: 10px; border-bottom-right-radius: 10px; }
            .adm-d-table td { padding: 14px 14px; font-size: 0.88rem; border-bottom: 1px solid #F3E8FF; vertical-align: middle; }
            .adm-d-table tr:last-child td { border-bottom: none; }
            .ord-id { font-weight: 700; color: #7C3AED; }
            .cust-name { font-weight: 600; color: #1E1B4B; }
            .food-items { color: #475569; font-size: 0.82rem; }
            .total-val { font-weight: 700; color: #1E1B4B; }
            .time-val { color: #94A3B8; font-size: 0.78rem; }

            .badge-status { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 0.75rem; font-weight: 700; }
            .status-cooking { background: #FFEDD5; color: #EA580C; }
            .status-pending { background: #E0F2FE; color: #0284C7; }
            .status-completed { background: #D1FAE5; color: #059669; }

            /* 7. POPULAR MENU CARD */
            .adm-d-popular-card {
                background: #FFFFFF; border-radius: 20px; border: 1px solid #EDE9FE; padding: 24px;
                box-shadow: 0 4px 20px rgba(108, 43, 217, 0.05); min-width: 0;
            }
            .adm-d-popular-list { display: flex; flex-direction: column; gap: 14px; }
            .popular-item { display: flex; align-items: center; gap: 12px; padding: 8px 10px; border-radius: 14px; transition: background 0.2s ease; }
            .popular-item:hover { background: #F8F6FC; }
            .rank-num {
                width: 28px; height: 28px; border-radius: 50%; background: #F1F5F9; color: #64748B;
                font-weight: 800; font-size: 0.85rem; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
            }
            .rank-num.rank-1 { background: #FEF3C7; color: #D97706; }
            .rank-num.rank-2 { background: #E0F2FE; color: #0284C7; }
            .rank-num.rank-3 { background: #FCE7F3; color: #DB2777; }

            .pop-img { width: 44px; height: 44px; border-radius: 12px; object-fit: cover; flex-shrink: 0; border: 1px solid #EDE9FE; }
            .pop-info { flex: 1; display: flex; flex-direction: column; min-width: 0; }
            .pop-title { font-size: 0.88rem; font-weight: 700; color: #1E1B4B; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .pop-count { font-size: 0.75rem; color: #94A3B8; font-weight: 500; }
            .pop-sales { font-size: 0.82rem; color: #64748B; text-align: right; white-space: nowrap; }
            .pop-sales strong { color: #7C3AED; font-weight: 800; }

            /* 8. FOOTER */
            .adm-d-footer {
                background: linear-gradient(90deg, #3B0764 0%, #5B21D8 50%, #6C2BD9 100%);
                color: #FFFFFF; text-align: center; padding: 16px 24px; font-size: 0.85rem; font-weight: 500; margin-top: auto;
            }

            @media (max-width: 1280px) {
                .adm-d-stats-grid { grid-template-columns: repeat(2, 1fr); }
                .adm-d-charts-grid { grid-template-columns: 1fr; }
                .adm-d-bottom-grid { grid-template-columns: 1fr; }
            }
        }
    </style>
</head>
<body>

    <!-- ============================================================
         DESKTOP UI (>= 768px) — NEW PURPLE THEME ADMIN DASHBOARD
         ============================================================ -->
    <div class="adm-desktop-wrap">
        <!-- 1. TOP NAVBAR -->
        <header class="adm-d-navbar">
            <div class="adm-d-nav-container">
                <div class="adm-d-nav-left">
                    <a href="admin_dashboard.php" class="adm-d-brand">
                        <span class="adm-d-brand-logo">🍔</span>
                        <span class="adm-d-brand-text">TwoFood <span class="adm-d-brand-badge">Admin</span></span>
                    </a>
                </div>
                <div class="adm-d-nav-center">
                    <div class="adm-d-search-box">
                        <i class="bi bi-search search-icon"></i>
                        <input type="text" placeholder="ค้นหาเมนู, หมวดหมู่, หรือรหัสสินค้า..." class="adm-d-search-input">
                    </div>
                </div>
                <div class="adm-d-nav-right">
                    <div id="admin-notif-wrap">
                        <button class="adm-d-notif-btn" id="admin-notif-btn" onclick="toggleAdminNotifCenter()" title="การแจ้งเตือน">
                            <i class="bi bi-bell-fill"></i>
                            <span class="adm-d-notif-badge" id="admin-notif-count-badge"></span>
                        </button>
                        <!-- Notification Dropdown -->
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

                    <!-- ปุ่มกล่องข้อความลูกค้า -->
                    <a href="admin_inbox.php?mode=admin" class="btn btn-outline-light position-relative fw-bold rounded-pill px-3 py-2 d-flex align-items-center gap-2" style="font-size: 0.85rem; border-color: rgba(255,255,255,0.4); text-decoration: none;">
                        <i class="bi bi-chat-dots-fill fs-6" style="color: #FCD34D;"></i>
                        <span>กล่องข้อความลูกค้า</span>
                        <span class="chat-unread-dot admin-inbox-badge position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" id="admin-inbox-badge" style="display:none; font-size:0.65rem;">0</span>
                    </a>

                    <!-- ปุ่มไปดูหน้าร้าน (สำหรับลูกค้า) -->
                    <a href="index.php" target="_blank" class="btn btn-warning fw-bold rounded-pill px-3 py-2 d-flex align-items-center gap-2 shadow-sm" style="font-size: 0.85rem; color: #1e1b4b; text-decoration: none; transition: transform 0.2s ease;">
                        <i class="bi bi-shop-window fs-6"></i>
                        <span>ไปดูหน้าร้าน</span>
                    </a>

                    <div class="adm-d-profile-dropdown">
                        <div class="adm-d-avatar">
                            <?= mb_substr($_SESSION['fullname'] ?? 'แ', 0, 1, 'UTF-8'); ?>
                        </div>
                        <div class="adm-d-user-info">
                            <span class="adm-d-user-name"><?= htmlspecialchars($_SESSION['fullname'] ?? 'แอดมิน'); ?></span>
                            <span class="adm-d-user-role">ผู้ดูแลระบบ</span>
                        </div>
                        <i class="bi bi-chevron-down adm-d-drop-icon"></i>
                    </div>
                </div>
            </div>
        </header>

        <!-- LAYOUT CONTAINER (SIDEBAR + MAIN CONTENT) -->
        <div class="adm-d-layout">
            <!-- 2. SIDEBAR -->
            <aside class="adm-d-sidebar">
                <ul class="adm-d-sidebar-menu">
                    <li class="adm-d-menu-item active">
                        <a href="admin_dashboard.php">
                            <i class="bi bi-house-door-fill"></i>
                            <span>หน้าหลัก</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="index.php" target="_blank" style="color: #7c3aed; font-weight: 600;">
                            <i class="bi bi-shop-window" style="color: #7c3aed;"></i>
                            <span>ไปดูหน้าร้าน</span>
                            <i class="bi bi-box-arrow-up-right ms-auto small text-muted"></i>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_foods.php">
                            <i class="bi bi-shop"></i>
                            <span>จัดการเมนูอาหาร</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_combo.php">
                            <i class="bi bi-gift-fill"></i>
                            <span>จัดเซ็ตสุดคุ้ม</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_orders.php" target="_blank">
                            <i class="bi bi-box-arrow-up-right" style="color:#f59e0b;"></i>
                            <span>ระบบออเดอร์แม่ค้า</span>
                            <span class="badge bg-warning text-dark rounded-pill ms-auto fw-bold" style="font-size:0.65rem;">แม่ค้า</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_inbox.php?mode=admin">
                            <i class="bi bi-chat-dots-fill" style="color:#8b5cf6;"></i>
                            <span>กล่องข้อความลูกค้า</span>
                            <span class="chat-unread-dot admin-inbox-badge badge bg-danger rounded-pill ms-auto fw-bold" style="display:none; font-size:0.65rem;">0</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_students.php">
                            <i class="bi bi-people-fill"></i>
                            <span>จัดการผู้ใช้</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_finance.php">
                            <i class="bi bi-bar-chart-line-fill"></i>
                            <span>รายงานและสถิติ</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="admin_qrcode.php">
                            <i class="bi bi-qr-code-scan"></i>
                            <span>สร้าง QR Code</span>
                        </a>
                    </li>
                    <li class="adm-d-menu-item">
                        <a href="javascript:void(0);" class="adm-sidebar-notif-btn" onclick="toggleAdminNotifCenter(event);">
                            <i class="bi bi-bell-fill"></i>
                            <span>แจ้งเตือน</span>
                            <span class="adm-d-menu-badge"></span>
                        </a>
                    </li>

                </ul>
            </aside>

            <!-- MAIN CONTENT AREA -->
            <main class="adm-d-main-content">
                <!-- 3. HEADER CONTENT -->
                <div class="adm-d-header-content">
                    <div class="adm-d-header-title-box">
                        <div class="adm-d-header-icon">
                            <i class="bi bi-bar-chart-fill"></i>
                        </div>
                        <div>
                            <h1 class="adm-d-title">ภาพรวมระบบ & สถิติการขาย</h1>
                            <p class="adm-d-subtitle">สรุปข้อมูลยอดขาย ออเดอร์ และสถิติที่สำคัญของร้าน TwoFood</p>
                        </div>
                    </div>
                    <!-- Store Open/Close, Broadcast & Date filter form (desktop) -->
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <button type="button"
                                onclick="sendAdminAnnouncementPrompt()"
                                class="btn btn-outline-primary fw-bold rounded-pill px-3 py-2 shadow-sm d-flex align-items-center gap-2">
                            <i class="bi bi-megaphone-fill"></i>
                            <span>📢 ส่งประกาศลูกค้า</span>
                        </button>
                        <button type="button"
                                id="adminStoreToggleBtn"
                                data-is-open="<?= $is_store_open ? '1' : '0' ?>"
                                onclick="toggleAdminStoreStatus(this)"
                                class="btn fw-bold rounded-pill px-3 py-2 shadow-sm d-flex align-items-center gap-2 <?= $is_store_open ? 'btn-success' : 'btn-danger' ?>">
                            <i class="bi <?= $is_store_open ? 'bi-shop' : 'bi-shop-window' ?>"></i>
                            <span><?= $is_store_open ? '🟢 ร้านเปิดอยู่ (กดปิดร้าน)' : '🔴 ร้านปิดอยู่ (กดเปิดร้าน)' ?></span>
                        </button>
                        <form method="GET" action="admin_dashboard.php" class="d-flex align-items-center gap-2 m-0" id="desktopDateForm">
                        <div class="adm-d-date-picker d-flex align-items-center gap-2 py-2 px-3">
                            <i class="bi bi-calendar3 text-primary"></i>
                            <input type="date" name="date_from" value="<?= htmlspecialchars($date_from); ?>" class="form-control form-control-sm border-0 bg-transparent p-0 fw-semibold text-primary" style="width: 125px;" onchange="this.form.submit()">
                            <span class="text-muted">ถึง</span>
                            <input type="date" name="date_to" value="<?= htmlspecialchars($date_to); ?>" class="form-control form-control-sm border-0 bg-transparent p-0 fw-semibold text-primary" style="width: 125px;" onchange="this.form.submit()">
                        </div>
                    </form>
                    </div>
                </div>

                <!-- 4. STATISTIC CARDS (4 Cards horizontally) -->
                <div class="adm-d-stats-grid">
                    <!-- Card 1: ยอดขายรวม -->
                    <a href="admin_finance.php" class="adm-d-stat-card text-decoration-none">
                        <div class="adm-d-stat-header">
                            <div class="adm-d-stat-icon emerald">
                                <i class="bi bi-wallet2"></i>
                            </div>
                            <span class="adm-d-stat-label">ยอดขายรวม</span>
                        </div>
                        <div class="adm-d-stat-value">
                            <?= number_format($total_sales, 2); ?> <span class="unit">฿</span>
                        </div>
                        <div class="adm-d-stat-footer">
                            <?php if ($pct_sales !== null): ?>
                                <span class="adm-d-trend-badge <?= $pct_sales >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $pct_sales >= 0 ? 'up' : 'down' ?>-short"></i> <?= abs($pct_sales); ?>%</span>
                                <span class="adm-d-trend-text">เทียบช่วงก่อนหน้า</span>
                            <?php else: ?>
                                <span class="adm-d-trend-text text-muted">-</span>
                            <?php endif; ?>
                        </div>
                    </a>

                    <!-- Card 2: ออเดอร์ทั้งหมด -->
                    <a href="admin_finance.php?period=all" class="adm-d-stat-card text-decoration-none">
                        <div class="adm-d-stat-header">
                            <div class="adm-d-stat-icon blue">
                                <i class="bi bi-file-earmark-text"></i>
                            </div>
                            <span class="adm-d-stat-label">ออเดอร์ทั้งหมด</span>
                        </div>
                        <div class="adm-d-stat-value">
                            <?= number_format($total_orders); ?> <span class="unit">รายการ</span>
                        </div>
                        <div class="adm-d-stat-footer">
                            <?php if ($pct_orders !== null): ?>
                                <span class="adm-d-trend-badge <?= $pct_orders >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $pct_orders >= 0 ? 'up' : 'down' ?>-short"></i> <?= abs($pct_orders); ?>%</span>
                                <span class="adm-d-trend-text">เทียบช่วงก่อนหน้า</span>
                            <?php else: ?>
                                <span class="adm-d-trend-text text-muted">-</span>
                            <?php endif; ?>
                        </div>
                    </a>

                    <!-- Card 3: สมาชิกใหม่ -->
                    <div class="adm-d-stat-card">
                        <div class="adm-d-stat-header">
                            <div class="adm-d-stat-icon amber">
                                <i class="bi bi-person-plus-fill"></i>
                            </div>
                            <span class="adm-d-stat-label">สมาชิกใหม่</span>
                        </div>
                        <div class="adm-d-stat-value">
                            <?= number_format($total_users); ?> <span class="unit">คน</span>
                        </div>
                        <div class="adm-d-stat-footer">
                            <?php if ($pct_users !== null): ?>
                                <span class="adm-d-trend-badge <?= $pct_users >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $pct_users >= 0 ? 'up' : 'down' ?>-short"></i> <?= abs($pct_users); ?>%</span>
                                <span class="adm-d-trend-text">เทียบช่วงก่อนหน้า</span>
                            <?php else: ?>
                                <span class="adm-d-trend-text text-muted">-</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Card 4: เมนูที่เปิดขาย -->
                    <div class="adm-d-stat-card">
                        <div class="adm-d-stat-header">
                            <div class="adm-d-stat-icon purple">
                                <i class="bi bi-shop"></i>
                            </div>
                            <span class="adm-d-stat-label">เมนูที่เปิดขาย</span>
                        </div>
                        <div class="adm-d-stat-value">
                            <?= number_format($active_foods); ?> <span class="unit">เมนู</span>
                        </div>
                        <div class="adm-d-stat-footer">
                            <span class="adm-d-trend-text text-muted">พร้อมสั่งซื้อหน้าร้าน</span>
                        </div>
                    </div>
                </div>

                <!-- 5. CHART SECTION -->
                <div class="adm-d-charts-grid">
                    <!-- Left Card: Donut Chart -->
                    <div class="adm-d-chart-card">
                        <div class="adm-d-chart-header">
                            <h3 class="adm-d-chart-title">
                                <i class="bi bi-pie-chart-fill text-purple me-2"></i> ยอดขายแยกตามหมวดหมู่
                            </h3>
                        </div>
                        <div class="adm-d-donut-body">
                            <div class="adm-d-donut-canvas-container">
                                <canvas id="dCategoryDonutChart"></canvas>
                                <div class="adm-d-donut-center-text">
                                    <span class="subtext">ยอดขายรวม</span>
                                    <span class="valtext"><?= number_format($total_sales, 2); ?> ฿</span>
                                </div>
                            </div>
                            <div class="adm-d-donut-legend-list">
                                <?php if (!empty($legend_rows)): ?>
                                    <?php foreach ($legend_rows as $lr): ?>
                                    <div class="legend-item">
                                        <span class="dot" style="background:<?= htmlspecialchars($lr['color']); ?>;"></span>
                                        <span class="label"><?= htmlspecialchars($lr['label']); ?></span>
                                        <span class="pct"><?= number_format($lr['pct'], 1); ?>%</span>
                                    </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="text-muted small py-4 text-center">ยังไม่มีข้อมูลยอดขายในช่วงนี้</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Right Card: Bar Chart -->
                    <div class="adm-d-chart-card">
                        <div class="adm-d-chart-header">
                            <h3 class="adm-d-chart-title">
                                <i class="bi bi-bar-chart-fill text-purple me-2"></i> สถิติยอดขายรายวัน (ตามช่วงเวลาที่เลือก)
                            </h3>
                            <a href="admin_finance.php" class="adm-d-link-more">ดูเพิ่มเติม →</a>
                        </div>
                        <div class="adm-d-bar-body">
                            <canvas id="dDailyBarChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- 6. RECENT ORDERS & 7. POPULAR MENU -->
                <div class="adm-d-bottom-grid">
                    <!-- 6. RECENT ORDERS -->
                    <div class="adm-d-table-card">
                        <div class="adm-d-card-header">
                            <h3 class="adm-d-card-title">
                                <i class="bi bi-clipboard-check-fill text-purple me-2"></i> รายการออเดอร์ล่าสุด
                            </h3>
                            <a href="admin_orders.php" class="adm-d-link-more">ดูทั้งหมด →</a>
                        </div>
                        <div class="table-responsive">
                            <table class="adm-d-table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>ลูกค้า</th>
                                        <th>เมนูที่สั่ง</th>
                                        <th>ยอดรวม</th>
                                        <th>เวลา</th>
                                        <th>สถานะ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($recent_orders)): ?>
                                        <?php foreach ($recent_orders as $ord): 
                                            $st = strtolower(trim((string)($ord['status'] ?? '')));
                                            $st_class = 'status-pending';
                                            $st_text = 'รอดำเนินการ';
                                            if ($st === 'cooking' || $ord['status'] === 'กำลังทำ') {
                                                $st_class = 'status-cooking';
                                                $st_text = 'กำลังทำ';
                                            } elseif ($st === 'completed' || $st === 'done' || $ord['status'] === 'เสร็จแล้ว') {
                                                $st_class = 'status-completed';
                                                $st_text = 'เสร็จแล้ว';
                                            }
                                            $time_str = !empty($ord['created_at']) ? date('H:i', strtotime($ord['created_at'])) . ' น.' : '-';
                                        ?>
                                        <tr>
                                            <td><span class="ord-id">#<?= $ord['order_id']; ?></span></td>
                                            <td><span class="cust-name"><?= htmlspecialchars($ord['display_name']); ?></span></td>
                                            <td><span class="food-items"><?= htmlspecialchars($ord['items_summary'] ?: 'ไม่มีรายละเอียดสินค้า'); ?></span></td>
                                            <td><span class="total-val"><?= number_format($ord['total_amount'], 2); ?> ฿</span></td>
                                            <td><span class="time-val"><?= $time_str; ?></span></td>
                                            <td><span class="badge-status <?= $st_class; ?>"><?= $st_text; ?></span></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="6" class="text-center text-muted py-4">
                                                <i class="bi bi-inbox fs-3 d-block mb-1 opacity-50"></i>
                                                ยังไม่มีรายการออเดอร์ในระบบ
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- 7. POPULAR MENU -->
                    <div class="adm-d-popular-card">
                        <div class="adm-d-card-header">
                            <h3 class="adm-d-card-title">
                                <i class="bi bi-star-fill text-yellow me-2"></i> เมนูยอดนิยม (ตามช่วงที่เลือก)
                            </h3>
                            <a href="admin_foods.php" class="adm-d-link-more">ดูทั้งหมด →</a>
                        </div>
                        <div class="adm-d-popular-list">
                            <?php if (!empty($top5_foods)):
                                foreach ($top5_foods as $idx => $tf):
                                    $rank = $idx + 1;
                                    $rank_class = $rank <= 3 ? "rank-{$rank}" : '';
                                    $img_src = get_food_image_url($tf['image'] ?? '');
                                    $sales_val = !empty($tf['total_sales']) ? (float)$tf['total_sales'] : 0.00;
                            ?>
                            <div class="popular-item">
                                <div class="rank-num <?= $rank_class ?>"><?= $rank ?></div>
                                <img src="<?= htmlspecialchars($img_src) ?>" alt="<?= htmlspecialchars($tf['food_name']) ?>" class="pop-img" onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop'">
                                <div class="pop-info">
                                    <span class="pop-title"><?= htmlspecialchars($tf['food_name']) ?></span>
                                    <span class="pop-count"><?= number_format($tf['total_qty']) ?> ออเดอร์</span>
                                </div>
                                <div class="pop-sales">ยอดขาย <strong><?= number_format($sales_val, 2) ?> ฿</strong></div>
                            </div>
                            <?php 
                                endforeach;
                            else: ?>
                            <div class="text-center text-muted py-5">
                                <i class="bi bi-star fs-1 d-block mb-2 opacity-50 text-warning"></i>
                                ยังไม่มีข้อมูลเมนูยอดนิยมในช่วงเวลานี้
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>

        <!-- 8. FOOTER -->
        <footer class="adm-d-footer">
            <p>© 2026 TwoFood Admin. All rights reserved.</p>
        </footer>
    </div>

    <!-- ============================================================
         MOBILE UI (<= 767px) — REDESIGNED TO MATCH REFERENCE IMAGE
         ============================================================ -->
    <div class="adm-mobile-wrap" style="display:none;">

        <!-- Offcanvas Sidebar Menu (Dark Navy Mobile Sidebar) -->
        <div class="offcanvas offcanvas-start" tabindex="-1" id="adminSidebarOffcanvas" aria-labelledby="adminSidebarOffcanvasLabel">
            <div class="offcanvas-header">
                <h5 class="offcanvas-title" id="adminSidebarOffcanvasLabel">
                    🍔 Two<span>Food Admin</span>
                </h5>
                <button type="button" class="btn-close btn-close-white shadow-none" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body">
                <nav class="adm-m-menu-list">
                    <a href="admin_dashboard.php" class="adm-m-menu-item active">
                        <i class="bi bi-speedometer2"></i>
                        <span>Dashboard</span>
                    </a>
                    <a href="index.php" target="_blank" class="adm-m-menu-item" style="color: #facc15; font-weight: 700;">
                        <i class="bi bi-shop-window" style="color: #facc15;"></i>
                        <span>ไปดูหน้าร้าน (ลูกค้า)</span>
                    </a>
                    <a href="admin_foods.php" class="adm-m-menu-item">
                        <i class="bi bi-card-list"></i>
                        <span>จัดการเมนูอาหาร</span>
                    </a>
                    <a href="admin_combo.php" class="adm-m-menu-item">
                        <i class="bi bi-gift-fill"></i>
                        <span>เซ็ตสุดคุ้ม</span>
                    </a>
                    <a href="admin_orders.php" target="_blank" class="adm-m-menu-item" style="color: #fbbf24; font-weight: 700;">
                        <i class="bi bi-receipt-cutoff" style="color: #fbbf24;"></i>
                        <span>ระบบออเดอร์แม่ค้า</span>
                    </a>
                    <a href="admin_students.php" class="adm-m-menu-item">
                        <i class="bi bi-people-fill"></i>
                        <span>รายชื่อสมาชิก</span>
                    </a>
                    <a href="admin_reviews.php" class="adm-m-menu-item">
                        <i class="bi bi-star-fill"></i>
                        <span>รีวิวจากลูกค้า</span>
                    </a>
                    <a href="admin_qrcode.php" class="adm-m-menu-item">
                        <i class="bi bi-qr-code-scan"></i>
                        <span>สร้าง QR Code</span>
                    </a>
                </nav>
            </div>
        </div>

        <!-- Header -->
        <header class="adm-m-header">
            <div class="header-left">
                <button class="btn-hamburger" type="button" data-bs-toggle="offcanvas" data-bs-target="#adminSidebarOffcanvas">
                    <i class="bi bi-list"></i>
                </button>
                <a href="admin_dashboard.php" class="brand-link">
                    <span style="font-size:1.4rem;">🍔</span>
                    <span class="brand-text">Two<span>Food Admin</span></span>
                </a>
            </div>
            <div class="header-right" style="position: relative; display: flex; align-items: center; gap: 8px;">
                <a href="index.php" target="_blank" class="btn btn-warning rounded-pill py-1 px-2 d-flex align-items-center gap-1 shadow-sm text-decoration-none fw-bold" style="font-size: 0.72rem; color: #1e1b4b; white-space: nowrap;">
                    <i class="bi bi-shop-window"></i>
                    <span>หน้าร้าน</span>
                </a>
                <button type="button" class="btn-bell-wrap border-0 bg-transparent" id="mobileBellBtn" title="ออเดอร์" style="cursor: pointer;">
                    <i class="bi bi-bell-fill"></i>
                    <span class="bell-badge" id="mobileBellBadge" style="display: none;">0</span>
                </button>
                <div class="btn-avatar">
                    <?= mb_substr($_SESSION['fullname'] ?? 'ก', 0, 1, 'UTF-8'); ?>
                </div>

                <!-- Notification Dropdown Panel for Mobile -->
                <div class="mobile-notif-dropdown" id="mobileNotifDropdown">
                    <div class="mobile-notif-header">
                        <h6 class="mobile-notif-title">
                            <i class="bi bi-bell-fill text-warning"></i> การแจ้งเตือน
                        </h6>
                        <span class="mobile-notif-tag">ออเดอร์ใหม่</span>
                    </div>
                    <div class="mobile-notif-body" id="mobileNotifBody">
                        <div class="text-center py-4 text-muted" style="font-size: 0.85rem;">
                            <i class="bi bi-arrow-repeat spin d-block mb-1" style="font-size: 1.2rem;"></i>
                            กำลังโหลดข้อมูล...
                        </div>
                    </div>
                    <div class="mobile-notif-footer">
                        <a href="admin_orders.php" class="mobile-notif-btn-all">
                            ดูออเดอร์ทั้งหมด <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Area -->
        <div class="adm-m-main">

            <!-- Title Block Card -->
            <div class="adm-m-title-card">
                <div class="adm-m-title-top">
                    <div class="adm-m-title-icon">
                        <i class="bi bi-bar-chart-fill"></i>
                    </div>
                    <div class="adm-m-title-text">
                        <h2>ภาพรวมระบบ & สถิติการขาย</h2>
                        <p>สรุปข้อมูลยอดขาย และข้อมูลสำคัญของระบบทั้งหมด</p>
                    </div>
                </div>
                <!-- Date Filter Form (Mobile) -->
                <form method="GET" action="admin_dashboard.php" class="mt-2" id="mobileDateForm">
                    <div class="d-flex align-items-center gap-1 p-2 bg-white rounded-3 shadow-sm border" style="font-size: 0.78rem;">
                        <i class="bi bi-calendar3 text-primary ms-1"></i>
                        <input type="date" name="date_from" value="<?= htmlspecialchars($date_from); ?>" class="form-control form-control-sm border-0 bg-transparent p-0 fw-bold" style="font-size: 0.78rem;" onchange="this.form.submit()">
                        <span class="text-muted small">ถึง</span>
                        <input type="date" name="date_to" value="<?= htmlspecialchars($date_to); ?>" class="form-control form-control-sm border-0 bg-transparent p-0 fw-bold" style="font-size: 0.78rem;" onchange="this.form.submit()">
                    </div>
                </form>
                <a href="admin_orders.php" target="_blank" class="btn w-100 rounded-3 fw-bold mt-2 py-2 d-flex align-items-center justify-content-center gap-2 shadow-sm text-decoration-none" style="background:linear-gradient(135deg, #f59e0b, #d97706); color:#1e1b4b; font-size:0.86rem;">
                    <i class="bi bi-receipt-cutoff"></i>
                    <span>ไปหน้าระบบออเดอร์แม่ค้า</span>
                    <i class="bi bi-box-arrow-up-right small"></i>
                </a>
            </div>

            <!-- 4 Metric Cards Grid (2 cols) -->
            <div class="adm-m-metrics-grid">
                <!-- Card 1: ยอดขายรวม -->
                <a href="admin_finance.php" class="adm-m-metric-card adm-m-metric-card-link">
                    <div class="adm-m-metric-top">
                        <div class="adm-m-metric-icon emerald"><i class="bi bi-currency-dollar"></i></div>
                        <div class="adm-m-metric-label">ยอดขายรวม</div>
                    </div>
                    <div class="adm-m-metric-value"><?= number_format($total_sales, 2); ?> <small>฿</small></div>
                    <?php if ($pct_sales !== null): ?>
                        <div class="adm-m-metric-trend <?= $pct_sales >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $pct_sales >= 0 ? 'up' : 'down' ?>-short"></i> <?= abs($pct_sales); ?>% เทียบช่วงก่อนหน้า</div>
                    <?php else: ?>
                        <div class="adm-m-metric-trend text-muted">-</div>
                    <?php endif; ?>
                </a>

                <!-- Card 2: จำนวนออเดอร์ทั้งหมด -->
                <div class="adm-m-metric-card">
                    <div class="adm-m-metric-top">
                        <div class="adm-m-metric-icon purple"><i class="bi bi-bag-fill"></i></div>
                        <div class="adm-m-metric-label">จำนวนออเดอร์ทั้งหมด</div>
                    </div>
                    <div class="adm-m-metric-value"><?= number_format($total_orders); ?> <small>รายการ</small></div>
                    <?php if ($pct_orders !== null): ?>
                        <div class="adm-m-metric-trend <?= $pct_orders >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $pct_orders >= 0 ? 'up' : 'down' ?>-short"></i> <?= abs($pct_orders); ?>% เทียบช่วงก่อนหน้า</div>
                    <?php else: ?>
                        <div class="adm-m-metric-trend text-muted">-</div>
                    <?php endif; ?>
                </div>

                <!-- Card 3: สมาชิกใหม่ -->
                <div class="adm-m-metric-card">
                    <div class="adm-m-metric-top">
                        <div class="adm-m-metric-icon amber"><i class="bi bi-person-fill"></i></div>
                        <div class="adm-m-metric-label">สมาชิกใหม่</div>
                    </div>
                    <div class="adm-m-metric-value"><?= number_format($total_users); ?> <small>คน</small></div>
                    <?php if ($pct_users !== null): ?>
                        <div class="adm-m-metric-trend <?= $pct_users >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $pct_users >= 0 ? 'up' : 'down' ?>-short"></i> <?= abs($pct_users); ?>% เทียบช่วงก่อนหน้า</div>
                    <?php else: ?>
                        <div class="adm-m-metric-trend text-muted">-</div>
                    <?php endif; ?>
                </div>

                <!-- Card 4: เมนูที่เปิดขาย -->
                <div class="adm-m-metric-card">
                    <div class="adm-m-metric-top">
                        <div class="adm-m-metric-icon purple"><i class="bi bi-shop"></i></div>
                        <div class="adm-m-metric-label">เมนูที่เปิดขาย</div>
                    </div>
                    <div class="adm-m-metric-value"><?= number_format($active_foods); ?> <small>เมนู</small></div>
                    <div class="adm-m-metric-trend text-muted">พร้อมสั่งซื้อหน้าร้าน</div>
                </div>
            </div>

            <!-- Charts Section (Top 5 & Revenue Trend) -->
            <div class="adm-m-chart-card">
                <div class="adm-m-chart-header">
                    <div class="adm-m-chart-title">
                        <i class="bi bi-fire text-danger"></i> 5 เมนูที่ขายดีที่สุด
                    </div>
                    <span class="adm-m-chart-badge">Top 5</span>
                </div>
                <?php if (!empty($top5_foods)): ?>
                <div class="adm-m-chart-box">
                    <canvas id="mTop5Chart"></canvas>
                </div>
                <div class="adm-m-donut-legend">
                    <?php
                    $colors = ['#EC4899', '#3B82F6', '#10B981', '#F59E0B', '#8B5CF6'];
                    $total_qty_sum = array_sum(array_column($top5_foods, 'total_qty')) ?: 1;
                    foreach ($top5_foods as $idx => $tf):
                        $pct = number_format(($tf['total_qty'] / $total_qty_sum) * 100, 1);
                        $clr = $colors[$idx % count($colors)];
                    ?>
                    <div class="adm-m-legend-item">
                        <div class="adm-m-legend-left">
                            <span class="adm-m-legend-dot" style="background:<?= $clr ?>;"></span>
                            <span class="text-truncate"><?= htmlspecialchars($tf['food_name']); ?></span>
                        </div>
                        <div class="fw-bold flex-shrink-0 ms-2"><?= $pct; ?>%</div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="text-center py-4 text-muted small">
                    <i class="bi bi-star fs-2 d-block mb-1 text-warning opacity-50"></i>
                    ยังไม่มีข้อมูลเมนูยอดนิยมในช่วงเวลานี้
                </div>
                <?php endif; ?>
            </div>

            <div class="adm-m-chart-card">
                <div class="adm-m-chart-header">
                    <div class="adm-m-chart-title">
                        <i class="bi bi-bar-chart-fill text-primary"></i> รายได้ตามช่วงเวลาที่เลือก
                    </div>
                    <span class="adm-m-chart-badge">Revenue Trend</span>
                </div>
                <?php if (!empty($daily_revenue) && array_sum(array_column($daily_revenue, 'daily_total')) > 0): ?>
                <div class="adm-m-chart-box" style="height:210px;">
                    <canvas id="mRevenueChart"></canvas>
                </div>
                <?php else: ?>
                <div class="text-center py-4 text-muted small">
                    <i class="bi bi-bar-chart fs-2 d-block mb-1 text-primary opacity-50"></i>
                    ยังไม่มีข้อมูลรายได้ในช่วงเวลานี้
                </div>
                <?php endif; ?>
            </div>

            <!-- VIP Section -->
            <div class="adm-m-vip-banner">
                <div class="adm-m-vip-banner-left">
                    <i class="bi bi-trophy-fill"></i>
                    <div class="adm-m-vip-banner-text">
                        <h3>Tier ลูกค้า VIP ยอดสั่งสูงสุด</h3>
                        <p>อันดับลูกค้าที่มียอดสั่งซื้อสูงสุด</p>
                    </div>
                </div>
                <a href="admin_students.php" class="adm-m-vip-btn">ดูทั้งหมด ></a>
            </div>

            <div class="adm-m-vip-grid">
                <!-- Rank 1 Card -->
                <?php if (isset($vip_customers[0])): $v1 = $vip_customers[0]; ?>
                <div class="adm-m-vip-card rank-1">
                    <span class="adm-m-vip-crown">👑</span>
                    <span class="adm-m-vip-badge">อันดับ 1</span>
                    <div class="adm-m-vip-avatar"><?= mb_substr($v1['display_name'], 0, 1, 'UTF-8'); ?></div>
                    <div class="adm-m-vip-name"><?= htmlspecialchars($v1['display_name']); ?></div>
                    <div class="adm-m-vip-phone">📞 <?= htmlspecialchars(!empty($v1['phone']) ? $v1['phone'] : '-'); ?></div>
                    <div class="adm-m-vip-stats">
                        <div>
                            <div class="adm-m-vip-stat-num"><?= number_format($v1['total_spent'], 0); ?> ฿</div>
                            <div class="adm-m-vip-stat-label">ยอดสั่งซื้อทั้งหมด</div>
                        </div>
                        <div>
                            <div class="adm-m-vip-stat-num blue"><?= $v1['total_orders']; ?></div>
                            <div class="adm-m-vip-stat-label">ออเดอร์ที่ทำ</div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Rank 2 Card -->
                <?php if (isset($vip_customers[1])): $v2 = $vip_customers[1]; ?>
                <div class="adm-m-vip-card rank-2">
                    <span class="adm-m-vip-crown">🥈</span>
                    <span class="adm-m-vip-badge">อันดับ 2</span>
                    <div class="adm-m-vip-avatar"><?= mb_substr($v2['display_name'], 0, 1, 'UTF-8'); ?></div>
                    <div class="adm-m-vip-name"><?= htmlspecialchars($v2['display_name']); ?></div>
                    <div class="adm-m-vip-phone">📞 <?= htmlspecialchars(!empty($v2['phone']) ? $v2['phone'] : '-'); ?></div>
                    <div class="adm-m-vip-stats">
                        <div>
                            <div class="adm-m-vip-stat-num"><?= number_format($v2['total_spent'], 0); ?> ฿</div>
                            <div class="adm-m-vip-stat-label">ยอดสั่งซื้อทั้งหมด</div>
                        </div>
                        <div>
                            <div class="adm-m-vip-stat-num blue"><?= $v2['total_orders']; ?></div>
                            <div class="adm-m-vip-stat-label">ออเดอร์ที่ทำ</div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

        </div><!-- /adm-m-main -->

        <!-- Bottom Navigation (Dashboard, จัดการเมนู, แชทลูกค้า, ผู้ใช้/สมาชิก, ไปหน้าร้าน) -->
        <nav class="adm-m-bottom-nav">
            <a href="admin_dashboard.php" class="adm-m-nav-item active">
                <i class="bi bi-bar-chart-line-fill"></i>
                <span>Dashboard</span>
            </a>
            <a href="admin_foods.php" class="adm-m-nav-item">
                <i class="bi bi-card-list"></i>
                <span>จัดการเมนู</span>
            </a>
            <a href="admin_inbox.php?mode=admin" class="adm-m-nav-item position-relative">
                <i class="bi bi-chat-dots-fill"></i>
                <span>แชทลูกค้า</span>
                <span class="chat-unread-dot admin-inbox-badge position-absolute top-1 start-50 translate-middle badge rounded-pill bg-danger" style="display:none; font-size:0.6rem;">0</span>
            </a>
            <a href="admin_students.php" class="adm-m-nav-item">
                <i class="bi bi-people-fill"></i>
                <span>ผู้ใช้/สมาชิก</span>
            </a>
            <a href="index.php" target="_blank" class="adm-m-nav-item" style="color: #f59e0b;">
                <i class="bi bi-shop-window"></i>
                <span style="font-weight: 700;">ไปหน้าร้าน</span>
            </a>
        </nav>

    </div><!-- /adm-mobile-wrap -->

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Chart.js Initialization Script -->
    <script>
        // Desktop Donut Chart (dCategoryDonutChart) — ข้อมูลจริงจากตาราง foods และ order_details
        const ctxDDonut = document.getElementById('dCategoryDonutChart');
        if (ctxDDonut) {
            new Chart(ctxDDonut.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: <?= json_encode(!empty($donut_labels) ? $donut_labels : ['ไม่มีข้อมูลยอดขาย']); ?>,
                    datasets: [{
                        data: <?= json_encode(!empty($donut_data) ? $donut_data : [1]); ?>,
                        backgroundColor: <?= json_encode(!empty($donut_colors) ? $donut_colors : ['#EDE9FE']); ?>,
                        borderWidth: 3,
                        borderColor: '#FFFFFF'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '72%',
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    <?php if (!empty($donut_data)): ?>
                                    return ' ' + context.label + ': ' + Number(context.raw).toLocaleString() + ' ฿';
                                    <?php else: ?>
                                    return ' ยังไม่มีข้อมูลยอดขายในช่วงนี้';
                                    <?php endif; ?>
                                }
                            }
                        }
                    }
                }
            });
        }

        // Desktop Bar Chart (dDailyBarChart) — ยอดขายรายวันจริงตามช่วงเวลา
        const ctxDBar = document.getElementById('dDailyBarChart');
        if (ctxDBar) {
            const ctx = ctxDBar.getContext('2d');
            const gradient = ctx.createLinearGradient(0, 0, 0, 240);
            gradient.addColorStop(0, '#7C3AED');
            gradient.addColorStop(1, '#A855F7');

            const barLabels = <?= json_encode(!empty($daily_revenue) ? array_column($daily_revenue, 'order_date') : []); ?>;
            const barData   = <?= json_encode(!empty($daily_revenue) ? array_column($daily_revenue, 'daily_total') : []); ?>;

            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: barLabels,
                    datasets: [{
                        label: 'ยอดขาย (บาท)',
                        data: barData,
                        backgroundColor: gradient,
                        borderRadius: 8,
                        borderSkipped: false,
                        barThickness: 28
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            grid: { color: '#F3E8FF' },
                            ticks: {
                                font: { family: 'Prompt', size: 11 },
                                color: '#64748B',
                                callback: function(val) { return Number(val).toLocaleString() + ' ฿'; }
                            }
                        },
                        x: {
                            grid: { display: false },
                            ticks: {
                                font: { family: 'Prompt', size: 11 },
                                color: '#64748B'
                            }
                        }
                    },
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function(ctx) { return ' ยอดขาย: ' + Number(ctx.raw).toLocaleString() + ' ฿'; }
                            }
                        }
                    }
                }
            });
        }

        // Mobile Doughnut Chart
        <?php if (count($top5_foods) > 0): ?>
            const top5Labels = <?= json_encode(array_column($top5_foods, 'food_name')); ?>;
            const top5Data = <?= json_encode(array_column($top5_foods, 'total_qty')); ?>;

            const ctxMTop5 = document.getElementById('mTop5Chart');
            if (ctxMTop5) {
                new Chart(ctxMTop5.getContext('2d'), {
                    type: 'doughnut',
                    data: {
                        labels: top5Labels,
                        datasets: [{
                            data: top5Data,
                            backgroundColor: ['#EC4899','#3B82F6','#10B981','#F59E0B','#8B5CF6'],
                            borderWidth: 3, borderColor: '#ffffff'
                        }]
                    },
                    options: {
                        responsive: true, maintainAspectRatio: false, cutout: '65%',
                        plugins: { legend: { display: false } }
                    }
                });
            }
        <?php endif; ?>

        // Mobile Bar Chart
        <?php if (count($daily_revenue) > 0): ?>
            const revenueLabels = <?= json_encode(array_column($daily_revenue, 'order_date')); ?>;
            const revenueData = <?= json_encode(array_column($daily_revenue, 'daily_total')); ?>;

            const ctxMRevenue = document.getElementById('mRevenueChart');
            if (ctxMRevenue) {
                new Chart(ctxMRevenue.getContext('2d'), {
                    type: 'bar',
                    data: {
                        labels: revenueLabels,
                        datasets: [{
                            label: 'รายได้ (บาท)',
                            data: revenueData,
                            backgroundColor: 'rgba(236, 72, 153, 0.85)',
                            borderColor: '#EC4899', borderWidth: 1, borderRadius: 6
                        }]
                    },
                    options: {
                        responsive: true, maintainAspectRatio: false,
                        scales: {
                            y: { beginAtZero: true, ticks: { font: { family: 'Prompt', size: 10 }, callback: function(v){ return v+' ฿'; } } },
                            x: { ticks: { font: { family: 'Prompt', size: 10 } } }
                        },
                        plugins: { legend: { display: false } }
                    }
                });
            }
        <?php endif; ?>
    </script>
    <script src="assets/js/admin-notifications.js"></script>

    <!-- Mobile Notification Panel Engine (<= 767px) -->
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const mobileBellBtn = document.getElementById('mobileBellBtn');
        const mobileBellBadge = document.getElementById('mobileBellBadge');
        const mobileNotifDropdown = document.getElementById('mobileNotifDropdown');
        const mobileNotifBody = document.getElementById('mobileNotifBody');

        if (!mobileBellBtn || !mobileNotifDropdown) return;

        let lastReadOrderId = parseInt(localStorage.getItem('mobile_last_read_order_id') || '0', 10);
        let cachedOrders = [];
        let isPanelOpen = false;

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function renderOrdersList(orders) {
            if (!orders || orders.length === 0) {
                mobileNotifBody.innerHTML = `
                    <div class="text-center py-4 text-muted" style="font-size: 0.85rem;">
                        <i class="bi bi-bell-slash fs-3 d-block mb-2 text-secondary"></i>
                        ไม่มีออเดอร์ใหม่
                    </div>
                `;
                return;
            }

            let html = '';
            orders.forEach(ord => {
                const isUnread = ord.order_id > lastReadOrderId;
                const bgClass = isUnread ? 'unread' : 'read';

                html += `
                    <div class="mobile-order-card ${bgClass}">
                        <div class="mobile-order-card-header">
                            <span>🛎️ ออเดอร์ใหม่ #${ord.order_id}</span>
                            <span class="mobile-order-card-time">${escapeHtml(ord.time_str || '')}</span>
                        </div>
                        <div class="mobile-order-card-detail">
                            <div><strong>ลูกค้า:</strong> ${escapeHtml(ord.customer_name)}</div>
                            <div><strong>รายการ:</strong> ${escapeHtml(ord.items_summary)}</div>
                            <div><strong>ยอดรวม:</strong> <span style="color:#DC2626; font-weight:700;">฿${ord.total_amount}</span></div>
                            <div style="margin-top:4px;">
                                <strong>สถานะ:</strong> <span class="mobile-order-status-badge">${escapeHtml(ord.status)}</span>
                            </div>
                        </div>
                    </div>
                `;
            });
            mobileNotifBody.innerHTML = html;
        }

        function fetchMobileNotifications() {
            if (window.innerWidth > 767) return;

            fetch('api_check_new_orders.php', { cache: 'no-store' })
                .then(res => res.json())
                .then(data => {
                    if (!data || !data.success) return;
                    cachedOrders = data.orders || [];

                    let unreadCount = cachedOrders.filter(o => o.order_id > lastReadOrderId).length;

                    if (isPanelOpen) {
                        if (cachedOrders.length > 0) {
                            const maxId = Math.max(...cachedOrders.map(o => o.order_id));
                            if (maxId > lastReadOrderId) {
                                lastReadOrderId = maxId;
                                localStorage.setItem('mobile_last_read_order_id', maxId);
                            }
                        }
                        unreadCount = 0;
                    }

                    if (unreadCount > 0) {
                        mobileBellBadge.textContent = unreadCount > 99 ? '99+' : unreadCount;
                        mobileBellBadge.style.display = 'flex';
                        mobileBellBtn.classList.add('bell-shaking');
                    } else {
                        mobileBellBadge.style.display = 'none';
                        mobileBellBtn.classList.remove('bell-shaking');
                    }

                    renderOrdersList(cachedOrders);
                })
                .catch(err => console.warn('Mobile notification fetch error:', err));
        }

        mobileBellBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpen = mobileNotifDropdown.style.display === 'block';
            if (isOpen) {
                mobileNotifDropdown.style.display = 'none';
                isPanelOpen = false;
            } else {
                mobileNotifDropdown.style.display = 'block';
                isPanelOpen = true;

                if (cachedOrders.length > 0) {
                    const maxId = Math.max(...cachedOrders.map(o => o.order_id));
                    if (maxId > lastReadOrderId) {
                        lastReadOrderId = maxId;
                        localStorage.setItem('mobile_last_read_order_id', maxId);
                    }
                }
                mobileBellBadge.style.display = 'none';
                mobileBellBtn.classList.remove('bell-shaking');

                renderOrdersList(cachedOrders);
            }
        });

        document.addEventListener('click', (e) => {
            if (!mobileNotifDropdown.contains(e.target) && !mobileBellBtn.contains(e.target)) {
                mobileNotifDropdown.style.display = 'none';
                isPanelOpen = false;
            }
        });

        fetchMobileNotifications();
        setInterval(fetchMobileNotifications, 6000);
    });
    </script>
    <script src="assets/js/chat.js"></script>
    <script>
        function sendAdminAnnouncementPrompt() {
            const title = prompt('หัวข้อประกาศถึงลูกค้า:', '📢 ประกาศจากร้าน TwoFood');
            if (!title || !title.trim()) return;
            const message = prompt('ข้อความประกาศ:');
            if (!message || !message.trim()) return;
            const fd = new FormData();
            fd.append('action', 'create');
            fd.append('title', title.trim());
            fd.append('message', message.trim());
            fd.append('level', 'info');
            fd.append('csrf_token', '<?= csrf_token(); ?>');
            fetch('announcements.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': '<?= csrf_token(); ?>' },
                body: fd
            })
            .then(r => r.json())
            .then(data => {
                if (data && data.success) {
                    alert('✅ ส่งประกาศถึงลูกค้าแบบ Real-time เรียบร้อยแล้ว');
                } else {
                    alert((data && data.message) || 'ไม่สามารถส่งประกาศได้');
                }
            })
            .catch(() => alert('ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้'));
        }

        function toggleAdminStoreStatus(btn) {
            if (!btn) return;
            const currentlyOpen = btn.getAttribute('data-is-open') === '1';
            const nextOpen = !currentlyOpen;
            if (!nextOpen && !confirm('ยืนยันปิดร้านชั่วคราว? ลูกค้าจะไม่สามารถกดสั่งอาหารใหม่ได้จนกว่าจะเปิดร้านอีกครั้ง')) {
                return;
            }
            btn.disabled = true;
            const fd = new FormData();
            fd.append('is_open', nextOpen ? '1' : '0');
            fd.append('csrf_token', '<?= csrf_token(); ?>');

            fetch('store_status.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': '<?= csrf_token(); ?>' },
                body: fd
            })
            .then(r => r.json())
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
    </script>
</body>
</html>
