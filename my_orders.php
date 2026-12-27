<?php
require_once __DIR__ . '/auth_check.php';
require_login();
require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';

$user_id = (int)$_SESSION['user_id'];

// ยกเลิกออเดอร์โดยลูกค้า (ทำได้เฉพาะออเดอร์ของตัวเองที่ยังอยู่ในสถานะรอดำเนินการ)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_order') {
    csrf_verify();
    $cancel_order_id = (int)($_POST['order_id'] ?? 0);
    if ($cancel_order_id > 0) {
        try {
            $stmt_cancel = $conn->prepare("
                UPDATE orders
                SET status = 'cancelled'
                WHERE order_id = ?
                  AND user_id = ?
                  AND LOWER(TRIM(status)) IN ('pending', 'paid', 'รอดำเนินการ', 'รอตรวจสอบสลิป', 'รอร้านรับออเดอร์')
            ");
            $stmt_cancel->execute([$cancel_order_id, $user_id]);
            if ($stmt_cancel->rowCount() > 0) {
                $_SESSION['flash_success'] = "ยกเลิกออเดอร์ #{$cancel_order_id} เรียบร้อยแล้ว";
            } else {
                $_SESSION['flash_error'] = "ไม่สามารถยกเลิกออเดอร์ #{$cancel_order_id} ได้ (ร้านอาจเริ่มทำอาหารแล้ว หรือออเดอร์ถูกดำเนินการไปแล้ว)";
            }
        } catch (Exception $e) {
            error_log("my_orders cancel_order error: " . $e->getMessage());
            $_SESSION['flash_error'] = "เกิดข้อผิดพลาดในการยกเลิกออเดอร์ กรุณาลองใหม่อีกครั้ง";
        }
    }
    header("Location: my_orders.php");
    exit();
}

// ดึงออเดอร์ของลูกค้า รวมอาหารในออเดอร์เดียวกัน
try {
    $stmt = $conn->prepare("
        SELECT 
            o.order_id,
            o.total_amount,
            o.status,
            o.pickup_time,
            o.slip_image,
            o.created_at,
            COALESCE(o.delivery_type, 'pickup') AS delivery_type,
            o.delivery_lat,
            o.delivery_lng,
            o.delivery_note,
            o.delivery_phone,
            COALESCE(o.delivery_fee, 0) AS delivery_fee,
            r.review_id,
            r.rating,
            r.comment AS review_comment,
            STRING_AGG(CONCAT(f.food_name, ' x', od.quantity), '||' ORDER BY f.food_name) AS items
        FROM orders o
        JOIN order_details od ON o.order_id = od.order_id
        JOIN foods f ON od.food_id = f.food_id
        LEFT JOIN reviews r ON o.order_id = r.order_id AND o.user_id = r.user_id
        WHERE o.user_id = ?
        GROUP BY o.order_id, o.total_amount, o.status, o.pickup_time, o.slip_image, o.created_at, o.delivery_type, o.delivery_lat, o.delivery_lng, o.delivery_note, o.delivery_phone, o.delivery_fee, r.review_id, r.rating, r.comment
        ORDER BY o.order_id DESC
    ");
    $stmt->execute([$user_id]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("my_orders sql error: " . $e->getMessage());
    // กรณีที่ฐานข้อมูลยังไม่ได้รัน migration คอลัมน์ delivery ให้ fallback ใช้ query เดิม
    try {
        $stmt = $conn->prepare("
            SELECT 
                o.order_id,
                o.total_amount,
                o.status,
                o.pickup_time,
                o.slip_image,
                o.created_at,
                'pickup' AS delivery_type,
                NULL AS delivery_lat,
                NULL AS delivery_lng,
                NULL AS delivery_note,
                NULL AS delivery_phone,
                0 AS delivery_fee,
                r.review_id,
                r.rating,
                r.comment AS review_comment,
                STRING_AGG(CONCAT(f.food_name, ' x', od.quantity), '||' ORDER BY f.food_name) AS items
            FROM orders o
            JOIN order_details od ON o.order_id = od.order_id
            JOIN foods f ON od.food_id = f.food_id
            LEFT JOIN reviews r ON o.order_id = r.order_id AND o.user_id = r.user_id
            WHERE o.user_id = ?
            GROUP BY o.order_id, o.total_amount, o.status, o.pickup_time, o.slip_image, o.created_at, r.review_id, r.rating, r.comment
            ORDER BY o.order_id DESC
        ");
        $stmt->execute([$user_id]);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e2) {
        $orders = [];
    }
}

// ดึงรายละเอียดรายการอาหารและ Add-ons ของแต่ละออเดอร์
$user_order_items = [];
if (!empty($orders)) {
    $my_oids = array_values(array_unique(array_filter(array_map('intval', array_column($orders, 'order_id')))));
    if (!empty($my_oids)) {
        try {
            $p_oids = implode(',', array_fill(0, count($my_oids), '?'));

            $st_items = $conn->prepare("
                SELECT od.order_id, od.food_id, f.food_name, od.quantity, od.price
                FROM order_details od
                JOIN foods f ON od.food_id = f.food_id
                WHERE od.order_id IN ($p_oids)
                ORDER BY f.food_name ASC
            ");
            $st_items->execute($my_oids);
            $all_my_items = $st_items->fetchAll(PDO::FETCH_ASSOC);

            $ad_map = [];
            try {
                $st_ad = $conn->prepare("
                    SELECT order_id, food_id, addon_name, addon_price, qty
                    FROM order_item_addons
                    WHERE order_id IN ($p_oids)
                    ORDER BY id ASC
                ");
                $st_ad->execute($my_oids);
                $all_my_addons = $st_ad->fetchAll(PDO::FETCH_ASSOC);
                foreach ($all_my_addons as $ad) {
                    $ad_map[(int)$ad['order_id']][(int)$ad['food_id']][] = [
                        'name'  => $ad['addon_name'],
                        'price' => (float)$ad['addon_price'],
                        'qty'   => (int)$ad['qty']
                    ];
                }
            } catch (Exception $e) {}

            foreach ($all_my_items as $it) {
                $oid = (int)$it['order_id'];
                $fid = (int)$it['food_id'];
                $user_order_items[$oid][] = [
                    'name'   => $it['food_name'],
                    'qty'    => (int)$it['quantity'],
                    'price'  => (float)$it['price'],
                    'addons' => $ad_map[$oid][$fid] ?? []
                ];
            }
        } catch (Exception $e) {}
    }
}

// นับแยกสถานะ
$count_active    = count(array_filter($orders, fn($o) => in_array(strtolower(trim($o['status'] ?? '')), ['pending','paid','cooking','รอดำเนินการ','รอตรวจสอบสลิป','รอร้านรับออเดอร์','กำลังทำ','กำลังปรุง'])));
$count_completed = count(array_filter($orders, fn($o) => in_array(strtolower(trim($o['status'] ?? '')), ['completed','finished','done','เสร็จแล้ว','พร้อมรับ'])));
$count_cancelled = count(array_filter($orders, fn($o) => in_array(strtolower(trim($o['status'] ?? '')), ['cancelled','canceled','ยกเลิก'])));

// Cart count for nav badge
$cart_count = 0;
if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) {
        $cart_count += $qty;
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <meta name="tf-logged-in" content="<?= isset($_SESSION['user_id']) ? '1' : '0' ?>">
    <meta name="tf-user-id" content="<?= (int)($_SESSION['user_id'] ?? 0) ?>">
    <title>ติดตามออเดอร์ของฉัน - TwoFood</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('assets/css/chat.css')); ?>">
    <style>
        /* ============================================================
           DESKTOP STYLES (>= 768px) — PURPLE THEME & HIGHLIGHTED SIDEBAR
           ============================================================ */
        @media (min-width: 768px) {
            * { box-sizing: border-box; }
            body {
                font-family: 'Prompt', sans-serif;
                background-color: #f5f3ff;
                color: #1e1b4b;
                min-height: 100vh;
                display: flex;
                flex-direction: column;
            }
            .mo-mobile-only { display: none !important; }
            .mo-desktop-only { display: block !important; }

            /* Desktop Top Header Bar */
            .dt-header {
                background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 45%, #7c3aed 100%);
                padding: 12px 28px;
                position: sticky;
                top: 0;
                z-index: 1030;
                box-shadow: 0 4px 20px rgba(76, 29, 149, 0.25);
            }
            .dt-header-logo {
                font-family: 'Kanit', sans-serif;
                font-size: 1.65rem;
                font-weight: 800;
                color: #ffffff;
                text-decoration: none;
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .dt-header-logo span.logo-gold {
                color: #fbbf24;
            }
            .dt-search-box {
                background: rgba(255, 255, 255, 0.2);
                border: 1px solid rgba(255, 255, 255, 0.3);
                border-radius: 999px;
                padding: 7px 18px;
                display: flex;
                align-items: center;
                width: 100%;
                max-width: 440px;
                backdrop-filter: blur(8px);
                transition: all 0.2s ease;
            }
            .dt-search-box:focus-within {
                background: rgba(255, 255, 255, 0.95);
                box-shadow: 0 4px 16px rgba(0, 0, 0, 0.15);
            }
            .dt-search-box input {
                border: none;
                outline: none;
                background: transparent;
                color: #ffffff;
                font-size: 0.9rem;
                width: 100%;
                font-family: 'Prompt', sans-serif;
            }
            .dt-search-box:focus-within input {
                color: #1e1b4b;
            }
            .dt-search-box input::placeholder {
                color: rgba(255, 255, 255, 0.75);
            }
            .dt-search-box:focus-within input::placeholder {
                color: #94a3b8;
            }
            .dt-search-box i {
                color: rgba(255, 255, 255, 0.85);
            }
            .dt-search-box:focus-within i {
                color: #7c3aed;
            }
            .dt-header-btn {
                background: rgba(255, 255, 255, 0.15);
                color: #ffffff;
                border: 1px solid rgba(255, 255, 255, 0.2);
                border-radius: 999px;
                padding: 8px 18px;
                font-size: 0.88rem;
                font-weight: 600;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                transition: all 0.2s ease;
            }
            .dt-header-btn:hover {
                background: rgba(255, 255, 255, 0.3);
                color: #ffffff;
            }

            /* Desktop Main Wrapper (Sidebar + Main Area) */
            .dt-main-wrapper {
                display: grid;
                grid-template-columns: 240px 1fr;
                gap: 24px;
                max-width: 1400px;
                margin: 24px auto;
                padding: 0 24px;
                flex: 1;
            }
            @media (max-width: 1199.98px) {
                .dt-main-wrapper {
                    grid-template-columns: 220px 1fr;
                    gap: 18px;
                    padding: 0 16px;
                }
            }

            /* Left Sidebar Navigation */
            .dt-sidebar {
                background: #ffffff;
                border-radius: 20px;
                padding: 18px 12px;
                box-shadow: 0 4px 20px rgba(124, 58, 237, 0.06);
                height: fit-content;
                position: sticky;
                top: 85px;
            }
            .dt-nav-list {
                list-style: none;
                padding: 0;
                margin: 0;
                display: flex;
                flex-direction: column;
                gap: 6px;
            }
            .dt-nav-link {
                display: flex;
                align-items: center;
                gap: 12px;
                padding: 10px 14px;
                border-radius: 14px;
                color: #475569;
                font-weight: 600;
                font-size: 0.9rem;
                text-decoration: none;
                transition: all 0.2s ease;
            }
            .dt-nav-link i {
                font-size: 1.15rem;
                color: #8b5cf6;
                width: 22px;
                text-align: center;
            }
            .dt-nav-link:hover {
                background: #f3e8ff;
                color: #6b21a8;
            }

            /* HIGHLIGHT ACTIVE MENU ITEM ("ประวัติการสั่งซื้อ") */
            .dt-nav-link.active {
                background: #ede9fe !important;
                color: #6d28d9 !important;
                font-weight: 700 !important;
                box-shadow: 0 2px 8px rgba(109, 40, 217, 0.08);
            }
            .dt-nav-link.active i {
                color: #6d28d9 !important;
            }

            /* Sidebar Random Button */
            .dt-sidebar-random-btn {
                background: linear-gradient(135deg, #7c3aed 0%, #9333ea 100%);
                color: #ffffff !important;
                border: none;
                border-radius: 14px;
                padding: 12px 16px;
                font-size: 0.92rem;
                font-weight: 700;
                width: 100%;
                margin-top: 12px;
                cursor: pointer;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                box-shadow: 0 4px 14px rgba(124, 58, 237, 0.35);
                transition: all 0.2s ease;
            }
            .dt-sidebar-random-btn:hover {
                transform: translateY(-2px);
                box-shadow: 0 6px 18px rgba(124, 58, 237, 0.45);
            }

            /* Sidebar Promo Widget */
            .dt-sidebar-promo {
                background: linear-gradient(135deg, #faf5ff 0%, #f3e8ff 100%);
                border: 1px dashed #c084fc;
                border-radius: 16px;
                padding: 14px 10px;
                margin-top: 18px;
                text-align: center;
            }

            /* Page Title & Filter Tabs */
            .dt-page-header {
                display: flex;
                align-items: center;
                gap: 14px;
                margin-bottom: 20px;
            }
            .dt-page-icon {
                width: 50px;
                height: 50px;
                background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
                border-radius: 16px;
                display: flex;
                align-items: center;
                justify-content: center;
                color: #ffffff;
                font-size: 1.45rem;
                box-shadow: 0 4px 14px rgba(109, 40, 217, 0.25);
                flex-shrink: 0;
            }
            .dt-page-title h2 {
                font-size: 1.45rem;
                font-weight: 800;
                color: #1e1b4b;
                margin: 0;
            }
            .dt-page-title p {
                font-size: 0.83rem;
                color: #64748b;
                margin: 2px 0 0;
            }

            /* Filter Tabs */
            .dt-filter-bar {
                display: flex;
                align-items: center;
                gap: 8px;
                margin-bottom: 22px;
                flex-wrap: wrap;
            }
            .dt-filter-btn {
                padding: 8px 18px;
                border-radius: 999px;
                font-size: 0.84rem;
                font-weight: 700;
                border: 1.5px solid transparent;
                background: #ffffff;
                color: #475569;
                cursor: pointer;
                transition: all 0.2s ease;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                box-shadow: 0 2px 8px rgba(0, 0, 0, 0.03);
            }
            .dt-filter-btn:hover {
                transform: translateY(-1px);
            }
            .dt-filter-btn.active-all {
                background: #6d28d9;
                color: #ffffff;
                border-color: #6d28d9;
                box-shadow: 0 3px 12px rgba(109, 40, 217, 0.25);
            }
            .dt-filter-btn.sp-pending {
                background: #fff7ed;
                border-color: #fed7aa;
                color: #c2410c;
            }
            .dt-filter-btn.sp-pending.active {
                background: #c2410c; color: #fff; border-color: #c2410c;
            }
            .dt-filter-btn.sp-done {
                background: #f0fdf4;
                border-color: #bbf7d0;
                color: #15803d;
            }
            .dt-filter-btn.sp-done.active {
                background: #15803d; color: #fff; border-color: #15803d;
            }
            .dt-filter-btn.sp-cancel {
                background: #fef2f2;
                border-color: #fecaca;
                color: #b91c1c;
            }
            .dt-filter-btn.sp-cancel.active {
                background: #b91c1c; color: #fff; border-color: #b91c1c;
            }

            /* Order Card Styling */
            .dt-order-card {
                background: #ffffff;
                border-radius: 20px;
                border: 1.5px solid #ede9fe;
                box-shadow: 0 4px 20px rgba(109, 40, 217, 0.05);
                margin-bottom: 20px;
                overflow: hidden;
                transition: box-shadow .2s, transform .2s;
            }
            .dt-order-card:hover {
                box-shadow: 0 8px 28px rgba(109, 40, 217, 0.12);
                transform: translateY(-2px);
            }

            .dt-oc-head {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding: 14px 20px;
                flex-wrap: wrap;
                gap: 10px;
                border-bottom: 1px solid #f1f5f9;
            }
            .dt-oc-head.h-pending { background: #fffbeb; }
            .dt-oc-head.h-cooking { background: #eff6ff; }
            .dt-oc-head.h-done    { background: #f0fdf4; }
            .dt-oc-head.h-cancel  { background: #fef2f2; }

            .dt-order-num {
                font-size: 1.1rem;
                font-weight: 800;
                color: #1e1b4b;
            }
            .dt-order-num span { color: #6d28d9; }
            .dt-order-badge {
                font-size: 0.8rem;
                background: #f1f5f9;
                color: #475569;
                border: 1px solid #e2e8f0;
                border-radius: 999px;
                padding: 3px 12px;
                font-weight: 600;
            }
            .dt-status-pill {
                display: inline-flex;
                align-items: center;
                gap: 5px;
                border-radius: 999px;
                padding: 5px 14px;
                font-size: 0.82rem;
                font-weight: 700;
            }
            .sp-pill-pending { background: #fef3c7; color: #92400e; }
            .sp-pill-cooking { background: #dbeafe; color: #1e40af; }
            .sp-pill-done    { background: #d1fae5; color: #065f46; }
            .sp-pill-cancel  { background: #fee2e2; color: #991b1b; }

            /* Desktop Stepper */
            .dt-stepper { display: flex; align-items: center; padding: 18px 20px 12px; gap: 0; }
            .dt-step { display: flex; flex-direction: column; align-items: center; flex: 1; position: relative; }
            .dt-step::before {
                content: ''; position: absolute; top: 19px; left: -50%; right: 50%;
                height: 3.5px; background: #e2e8f0; z-index: 0; transition: background 0.3s ease;
            }
            .dt-step:first-child::before { display: none; }
            .dt-step.done::before, .dt-step.active::before { background: #10b981; }

            .dt-step-circle {
                width: 38px; height: 38px; border-radius: 50%; display: flex; align-items: center;
                justify-content: center; font-size: 1.1rem; font-weight: 700; position: relative;
                z-index: 1; border: 2.5px solid #cbd5e1; background: #fff; color: #94a3b8;
                transition: all .3s ease;
            }
            .dt-step.done .dt-step-circle { background: #10b981; border-color: #10b981; color: #fff; }
            .dt-step.done .dt-step-label { color: #059669; font-weight: 700; }
            .dt-step.active-pending .dt-step-circle { background: #f59e0b; border-color: #f59e0b; color: #fff; box-shadow: 0 0 0 4px rgba(245,158,11,.25); }
            .dt-step.active-pending .dt-step-label { color: #d97706; font-weight: 800; }
            .dt-step.active-cooking .dt-step-circle { background: #3b82f6; border-color: #3b82f6; color: #fff; box-shadow: 0 0 0 4px rgba(59,130,246,.25); }
            .dt-step.active-cooking .dt-step-label { color: #2563eb; font-weight: 800; }
            .dt-step.active-completed .dt-step-circle { background: #10b981; border-color: #10b981; color: #fff; box-shadow: 0 0 0 4px rgba(16,185,129,.25); }
            .dt-step.active-completed .dt-step-label { color: #059669; font-weight: 800; }

            .dt-step-label { font-size: .75rem; margin-top: 6px; color: #94a3b8; font-weight: 600; text-align: center; }

            .dt-food-list-box { background: #f8fafc; border-radius: 14px; padding: 14px 18px; font-size: .9rem; border: 1px solid #f1f5f9; }
            .dt-food-row { display: flex; justify-content: space-between; align-items: center; padding: 5px 0; color: #334155; }
            .dt-food-row + .dt-food-row { border-top: 1px dashed #e2e8f0; margin-top: 4px; padding-top: 8px; }
            .dt-food-qty-badge { background: #ef4444; color: #fff; border-radius: 999px; padding: 2px 10px; font-size: .75rem; font-weight: 700; }

            .dt-price-box {
                background: #FAF5FF; border-radius: 16px; padding: 16px; border: 1px solid #F3E8FF;
            }
            .dt-price-big { font-size: 1.5rem; font-weight: 800; color: #6d28d9; }

            .dt-empty-state {
                background: #ffffff; border-radius: 24px; border: 1.5px solid #ede9fe;
                box-shadow: 0 4px 20px rgba(109, 40, 217, 0.05); padding: 70px 24px; text-align: center;
            }
            .dt-empty-icon { font-size: 4.5rem; color: #c4b5fd; margin-bottom: 16px; opacity: 0.7; }

            .blink-dot { width: 8px; height: 8px; border-radius: 50%; background: #10b981; animation: blink 1.6s infinite; display: inline-block; }
            @keyframes blink { 0%,100%{opacity:1} 50%{opacity:.25} }

            /* Desktop Footer */
            .dt-footer {
                background: linear-gradient(135deg, #2e1065 0%, #3b0764 100%);
                color: rgba(255, 255, 255, 0.7);
                padding: 24px 0;
                margin-top: auto;
                text-align: center;
            }
        }

        /* ============================================================
           MOBILE STYLES (<= 767px)
           ============================================================ */
        @media (max-width: 767px) {
            html, body {
                font-family: 'Prompt', sans-serif;
                background: #F4F0FF;
                overflow-x: hidden;
                margin: 0; padding: 0;
            }
            body {
                padding-bottom: calc(72px + env(safe-area-inset-bottom, 0px));
                position: relative;
            }
            .mo-desktop-only { display: none !important; }
            .mo-mobile-only { display: block !important; }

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
            .mo-header {
                background: linear-gradient(135deg, #5B21D8 0%, #7C3AED 100%);
                padding: 12px 16px;
                display: flex; align-items: center; justify-content: space-between;
                position: sticky; top: 0; z-index: 1040;
                box-shadow: 0 4px 18px rgba(91,33,216,0.30);
            }
            .mo-header .brand-link {
                display: flex; align-items: center; gap: 8px; text-decoration: none;
            }
            .mo-header .brand-text {
                font-family: 'Kanit', sans-serif;
                font-size: 1.25rem; font-weight: 700; color: #fff; letter-spacing: -0.3px;
            }
            .mo-header .brand-text span { color: #FCD34D; }
            .mo-header .header-right {
                display: flex; align-items: center; gap: 8px;
            }
            .mo-header .btn-random-food {
                background: #FCD34D; color: #1e1b4b;
                border-radius: 999px; padding: 4px 10px;
                font-size: 0.75rem; font-weight: 700;
                text-decoration: none; display: flex; align-items: center; gap: 4px;
                box-shadow: 0 2px 6px rgba(252,211,77,0.3);
                position: relative; z-index: 10; cursor: pointer; pointer-events: auto;
            }
            .mo-header .btn-bell {
                color: #fff; font-size: 1.25rem; text-decoration: none; padding: 4px; line-height: 1;
            }
            .mo-header .btn-avatar {
                width: 32px; height: 32px; background: #FCD34D; color: #1e1b4b;
                border-radius: 50%; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.88rem; text-decoration: none;
                box-shadow: 0 2px 8px rgba(252,211,77,0.4);
            }

            /* === TOP SWITCHER (TABS) === */
            .mo-switcher-container {
                padding: 12px 14px 4px;
                position: relative; z-index: 1;
            }
            .mo-switcher {
                background: #EDE9FE;
                border-radius: 999px;
                padding: 4px;
                display: flex;
                align-items: center;
                gap: 4px;
                box-shadow: 0 2px 8px rgba(109,40,217,0.06);
            }
            .mo-switcher-btn {
                flex: 1; text-align: center; padding: 8px 12px;
                border-radius: 999px; font-size: 0.82rem; font-weight: 600;
                color: #6D28D9; text-decoration: none; transition: all 0.2s ease;
                display: flex; align-items: center; justify-content: center; gap: 5px;
            }
            .mo-switcher-btn.active {
                background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
                color: #ffffff; font-weight: 700;
                box-shadow: 0 3px 10px rgba(109,40,217,0.25);
            }

            /* === MAIN AREA === */
            .mo-main {
                padding: 12px 14px 0; position: relative; z-index: 1;
            }

            /* === TITLE BLOCK === */
            .mo-title-block {
                display: flex; align-items: center; gap: 12px; margin-bottom: 14px;
            }
            .mo-title-icon {
                width: 48px; height: 48px;
                background: linear-gradient(135deg, #EC4899, #7C3AED);
                border-radius: 16px;
                display: flex; align-items: center; justify-content: center;
                color: #fff; font-size: 1.4rem;
                box-shadow: 0 4px 14px rgba(236,72,153,0.3); flex-shrink: 0;
            }
            .mo-title-text h2 {
                font-size: 1.25rem; font-weight: 800; color: #1e1b4b; margin: 0; line-height: 1.1;
            }
            .mo-title-text p {
                font-size: 0.78rem; color: #A78BFA; margin: 3px 0 0; font-weight: 500;
            }

            /* === STATUS CHIPS === */
            .mo-chips-row {
                display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 18px;
            }
            .mo-chip {
                display: inline-flex; align-items: center; gap: 6px;
                padding: 6px 14px; border-radius: 999px;
                font-size: 0.78rem; font-weight: 700;
                border: 1.5px solid transparent; white-space: nowrap;
            }
            .mo-chip-active {
                background: #FFF7ED; border-color: #FED7AA; color: #EA580C;
            }
            .mo-chip-done {
                background: #F0FDF4; border-color: #BBF7D0; color: #16A34A;
            }
            .mo-chip-cancel {
                background: #FEF2F2; border-color: #FECACA; color: #DC2626;
            }

            /* === ORDER CARD === */
            .mo-card {
                background: #fff; border-radius: 22px;
                border: 1.5px solid #EDE9FE;
                box-shadow: 0 8px 28px rgba(109,40,217,0.08);
                overflow: hidden; margin-bottom: 16px;
                padding: 16px; position: relative;
            }
            .mo-card-header {
                display: flex; align-items: center; justify-content: space-between;
                gap: 8px; margin-bottom: 10px;
            }
            .mo-order-num {
                font-size: 1.15rem; font-weight: 800; color: #1e1b4b;
            }
            .mo-order-num span { color: #EC4899; }
            .mo-order-date {
                background: #EDE9FE; color: #6D28D9; border-radius: 999px;
                padding: 3px 10px; font-size: 0.72rem; font-weight: 600;
                display: inline-flex; align-items: center; gap: 4px;
            }
            .mo-status-badge {
                padding: 5px 12px; border-radius: 999px; font-size: 0.75rem; font-weight: 700;
                display: inline-flex; align-items: center; gap: 4px;
            }
            .mo-status-active { background: #FFF7ED; color: #EA580C; }
            .mo-status-done { background: #F0FDF4; color: #16A34A; }
            .mo-status-cancel { background: #FEF2F2; color: #DC2626; }

            /* Pickup & Storage Pills */
            .mo-pickup-row {
                display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 16px;
            }
            .mo-pickup-pill {
                background: #FEF9C3; color: #CA8A04; border-radius: 999px;
                padding: 4px 12px; font-size: 0.75rem; font-weight: 700;
                display: inline-flex; align-items: center; gap: 4px;
            }

            /* Progress Tracker Stepper (Mobile) */
            .mo-stepper {
                display: flex; align-items: center; justify-content: space-between;
                margin-bottom: 18px; padding: 4px 8px; position: relative;
            }
            .mo-step-item {
                display: flex; flex-direction: column; align-items: center; gap: 6px;
                flex: 1; z-index: 1; position: relative;
            }
            .mo-step-circle {
                width: 36px; height: 36px; border-radius: 50%;
                background: #F3E8FF; border: 2.5px solid #DDD6FE; color: #C4B5FD;
                display: flex; align-items: center; justify-content: center;
                font-size: 1rem; transition: all 0.2s ease;
            }
            .mo-step-label {
                font-size: 0.72rem; font-weight: 700; color: #94a3b8; text-align: center;
            }
            /* Stepper Line */
            .mo-stepper-line {
                position: absolute; top: 22px; left: 18%; right: 18%; height: 3px;
                background: #EDE9FE; z-index: 0;
            }
            .mo-stepper-progress {
                height: 100%; background: linear-gradient(90deg, #10B981, #34D399); transition: width 0.3s ease;
            }

            /* Stepper Active States */
            .mo-step-item.is-active .mo-step-circle {
                background: linear-gradient(135deg, #F59E0B, #D97706);
                border-color: #F59E0B; color: #fff;
                box-shadow: 0 4px 12px rgba(245,158,11,0.35);
            }
            .mo-step-item.is-active .mo-step-label { color: #D97706; }
            .mo-step-item.is-done .mo-step-circle {
                background: linear-gradient(135deg, #10B981, #059669);
                border-color: #10B981; color: #fff;
                box-shadow: 0 4px 12px rgba(16,185,129,0.35);
            }
            .mo-step-item.is-done .mo-step-label { color: #059669; }

            /* Food Items Box */
            .mo-food-section {
                margin-bottom: 14px;
            }
            .mo-food-title {
                font-size: 0.78rem; font-weight: 700; color: #1e1b4b;
                display: flex; align-items: center; gap: 6px; margin-bottom: 8px;
            }
            .mo-food-box {
                background: #F5F3FF; border-radius: 16px; padding: 10px 14px;
                display: flex; flex-direction: column; gap: 8px;
            }
            .mo-food-item {
                display: flex; align-items: center; justify-content: space-between; gap: 8px;
            }
            .mo-food-name-wrap {
                display: flex; align-items: center; gap: 6px; font-size: 0.82rem; font-weight: 700; color: #1e1b4b;
                min-width: 0; overflow: hidden;
            }
            .mo-food-name-wrap span {
                overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
            }
            .mo-qty-badge {
                background: #EC4899; color: #fff; border-radius: 999px;
                padding: 2px 8px; font-size: 0.7rem; font-weight: 800; flex-shrink: 0;
            }

            /* Price & Slip Box */
            .mo-price-slip-row {
                display: flex; align-items: center; justify-content: space-between;
                background: #FAF5FF; border-radius: 16px; padding: 12px 14px;
                border: 1px solid #F3E8FF; margin-bottom: 12px;
            }
            .mo-price-wrap .mo-price-label {
                font-size: 0.72rem; font-weight: 600; color: #7C3AED; margin-bottom: 2px;
                display: flex; align-items: center; gap: 4px;
            }
            .mo-price-wrap .mo-price-amount {
                font-size: 1.45rem; font-weight: 800; color: #EC4899; line-height: 1;
            }
            .mo-slip-box {
                display: flex; flex-direction: column; align-items: flex-end; gap: 4px;
            }
            .mo-slip-img {
                width: 54px; height: 38px; border-radius: 8px;
                object-fit: cover; object-position: center;
                border: 1.5px solid #DDD6FE; box-shadow: 0 2px 6px rgba(0,0,0,0.1);
            }
            .mo-slip-btn {
                font-size: 0.72rem; font-weight: 700; color: #7C3AED;
                text-decoration: none; display: flex; align-items: center; gap: 3px;
                background: none; border: none; padding: 0;
            }

            /* Review Box */
            .mo-review-box {
                background: linear-gradient(135deg, #FEFCE8, #FFFBEB);
                border-radius: 14px; border: 1.5px dashed #FDE68A; padding: 10px 14px;
                display: flex; align-items: center; justify-content: space-between; gap: 8px;
            }

            /* Empty state */
            .mo-empty-card {
                background: #fff; border-radius: 24px; border: 1.5px solid #EDE9FE;
                box-shadow: 0 8px 28px rgba(109,40,217,0.08); padding: 40px 20px; text-align: center;
            }
            .mo-empty-icon {
                font-size: 3.5rem; color: #C4B5FD; margin-bottom: 12px;
            }

            /* Bottom nav */
            .m-bottom-nav {
                position: fixed; bottom: 0; left: 0; right: 0;
                height: calc(62px + env(safe-area-inset-bottom, 0px));
                background: #fff; border-radius: 25px 25px 0 0;
                box-shadow: 0 -4px 24px rgba(109,40,217,0.10);
                border-top: 1px solid #EDE9FE;
                display: flex; align-items: flex-start; justify-content: space-around;
                z-index: 1050; padding: 10px 6px 0;
            }
            .m-nav-item {
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                color: #94a3b8; text-decoration: none; font-size: 0.65rem; font-weight: 600;
                position: relative; flex: 1; gap: 2px; transition: color 0.15s ease;
            }
            .m-nav-item i { font-size: 1.3rem; }
            .m-nav-item.active { color: #7C3AED; font-weight: 700; }
            .m-nav-item.active::after {
                content: ''; position: absolute; bottom: -10px; left: 50%;
                transform: translateX(-50%); width: 24px; height: 3px;
                background: linear-gradient(135deg, #7C3AED, #EC4899); border-radius: 999px;
            }
            .m-nav-badge {
                position: absolute; top: -2px; right: 18%;
                background: #ef4444; color: #fff; font-size: 0.58rem; font-weight: 800;
                min-width: 16px; height: 16px; border-radius: 999px;
                display: flex; align-items: center; justify-content: center;
                padding: 0 4px; box-shadow: 0 2px 6px rgba(239,68,68,0.4);
            }
        }
    </style>
</head>
<body>

    <!-- ============================================================
         DESKTOP UI (>= 768px) — WITH HIGHLIGHTED SIDEBAR
         ============================================================ -->
    <div class="mo-desktop-only">
        <!-- 1. Top Header Bar -->
        <header class="dt-header">
            <div class="container-fluid d-flex align-items-center justify-content-between px-3" style="max-width: 1400px; margin: 0 auto;">
                <!-- Brand Logo -->
                <a href="index.php" class="dt-header-logo">
                    <span>🍔 Two</span><span class="logo-gold">Food</span>
                </a>

                <!-- Search Input Box -->
                <div class="dt-search-box">
                    <i class="bi bi-search me-2"></i>
                    <input type="text" placeholder="ค้นหาเมนูอาหาร..." onkeyup="if(event.key==='Enter'){window.location.href='index.php?search='+encodeURIComponent(this.value);}">
                </div>

                <!-- Right Actions -->
                <div class="d-flex align-items-center gap-3">
                    <?php if (isset($_SESSION['user_id'])): ?>
                        <!-- Notification Bell Dropdown -->
                        <div class="position-relative" id="notif-bell-wrap">
                            <button id="notif-bell-btn" onclick="toggleNotifCenter()" title="การแจ้งเตือน" class="dt-header-btn position-relative border-0" style="padding: 8px 12px;">
                                <i class="bi bi-bell-fill fs-5"></i>
                                <span id="notif-unread-dot" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.62rem;min-width:16px;display:none;">0</span>
                            </button>
                            <div id="notif-center" style="display:none;position:absolute;right:0;top:calc(100% + 10px);width:320px;background:#fff;border-radius:18px;box-shadow:0 12px 36px rgba(88,28,135,.2);z-index:9999;font-family:'Prompt',sans-serif;overflow:hidden;">
                                <div style="background:linear-gradient(135deg,#6d28d9,#7c3aed);color:#fff;padding:12px 16px;font-weight:700;font-size:.95rem;display:flex;align-items:center;justify-content:space-between;">
                                    <span><i class="bi bi-bell-fill me-2"></i>การแจ้งเตือนออเดอร์</span>
                                    <button onclick="clearNotifHistory()" style="background:rgba(255,255,255,.2);border:none;color:#fff;border-radius:8px;padding:2px 8px;font-size:.72rem;cursor:pointer;">ล้าง</button>
                                </div>
                                <div id="notif-list" style="max-height:340px;overflow-y:auto;padding:8px 0;">
                                    <div class="text-center py-4 text-muted small" id="notif-empty"><i class="bi bi-check2-all d-block fs-3 mb-1"></i>ยังไม่มีการแจ้งเตือน</div>
                                </div>
                                <div style="border-top:1px solid #f1f5f9;padding:8px 16px;text-align:center;">
                                    <a href="my_orders.php" style="font-size:.82rem;color:#7c3aed;text-decoration:none;font-weight:600;">ดูประวัติออเดอร์ทั้งหมด →</a>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Cart Button -->
                    <a href="cart.php" class="dt-header-btn text-decoration-none">
                        <i class="bi bi-cart-fill text-warning"></i>
                        <span>ตะกร้าสินค้า <?= $cart_count > 0 ? "({$cart_count})" : "" ?></span>
                    </a>

                    <!-- User Profile Dropdown -->
                    <?php if (isset($_SESSION['user_id'])): ?>
                        <div class="dropdown">
                            <button class="dt-header-btn dropdown-toggle border-0" type="button" data-bs-toggle="dropdown">
                                <div class="bg-warning text-dark fw-bold rounded-circle d-flex align-items-center justify-content-center overflow-hidden shadow-sm" style="width: 28px; height: 28px; font-size: 0.85rem;">
                                    <?php if (!empty($_SESSION['profile_image'])): ?>
                                        <img src="view_profile_img.php?user_id=<?= (int)$_SESSION['user_id']; ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;" onerror="this.style.display='none';">
                                    <?php else: ?>
                                        <?= mb_substr($_SESSION['fullname'] ?? 'U', 0, 1, 'UTF-8'); ?>
                                    <?php endif; ?>
                                </div>
                                <span><?= htmlspecialchars($_SESSION['fullname'] ?? 'บัญชีผู้ใช้'); ?></span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 mt-2">
                                <li><a class="dropdown-item py-2 fw-semibold" style="color:#6d28d9;" href="my_orders.php"><i class="bi bi-receipt me-2"></i> ประวัติการสั่งซื้อ</a></li>
                                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                                    <li><a class="dropdown-item py-2 fw-semibold" style="color:#6d28d9;" href="admin_orders.php"><i class="bi bi-receipt-cutoff me-2"></i> ระบบออเดอร์ห้องครัว</a></li>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item py-2 text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i> ออกจากระบบ</a></li>
                            </ul>
                        </div>
                    <?php else: ?>
                        <a href="login.php" class="dt-header-btn text-decoration-none">เข้าสู่ระบบ</a>
                        <a href="register.php" class="btn btn-warning rounded-pill px-3 py-1 fw-bold text-dark" style="font-size:0.88rem;">สมัครสมาชิก</a>
                    <?php endif; ?>
                </div>
            </div>
        </header>

        <!-- 2. Main Wrapper with Left Sidebar and Main Content -->
        <div class="dt-main-wrapper">
            <!-- LEFT SIDEBAR NAVIGATION -->
            <aside class="dt-sidebar">
                <ul class="dt-nav-list">
                    <li>
                        <a href="index.php" class="dt-nav-link">
                            <i class="bi bi-house-door-fill"></i>
                            <span>หน้าหลัก</span>
                        </a>
                    </li>
                    <li>
                        <a href="index.php#foodGridSection" class="dt-nav-link">
                            <i class="bi bi-cup-hot-fill"></i>
                            <span>เมนูอาหาร</span>
                        </a>
                    </li>
                    <li>
                        <a href="my_orders.php" class="dt-nav-link active">
                            <i class="bi bi-clock-history"></i>
                            <span>ประวัติการสั่งซื้อ</span>
                        </a>
                    </li>
                    <li>
                        <a href="javascript:void(0)" onclick="toggleNotifCenter()" class="dt-nav-link">
                            <i class="bi bi-bell-fill"></i>
                            <span>แจ้งเตือน</span>
                        </a>
                    </li>
                    <li>
                        <a href="javascript:void(0)" onclick="openGeneralChat()" class="dt-nav-link">
                            <i class="bi bi-chat-dots-fill"></i>
                            <span>ติดต่อแอดมิน</span>
                            <span class="chat-unread-dot general-chat-unread-badge" style="display:none;"></span>
                        </a>
                    </li>
                </ul>

                <!-- ปุ่ม สุ่มอาหาร บน Sidebar -->
                <button class="dt-sidebar-random-btn" onclick="if(typeof startRandomSpinner === 'function'){startRandomSpinner();}else{startGlobalRandom();}">
                    <i class="bi bi-dice-5-fill fs-5"></i>
                    <span>🎲 สุ่มอาหาร</span>
                </button>

                <!-- Sidebar Promo Widget -->
                <div class="dt-sidebar-promo">
                    <div class="fs-2 mb-1">👩‍🍳</div>
                    <div class="fw-bold text-purple-900 small mb-1" style="color:#4c1d95;">สั่งง่าย ได้ไว</div>
                    <div class="text-muted" style="font-size: 0.75rem;">อร่อยทุกเมนู ที่ TwoFood</div>
                </div>
            </aside>

            <!-- RIGHT MAIN CONTENT: ORDER HISTORY -->
            <main>
                <!-- Page Title Block -->
                <div class="dt-page-header">
                    <div class="dt-page-icon">
                        <i class="bi bi-file-earmark-text-fill"></i>
                    </div>
                    <div class="dt-page-title">
                        <h2>ประวัติการสั่งซื้อ</h2>
                        <p>ติดตามสถานะและดูรายการสั่งซื้อที่ท่านสั่ง</p>
                    </div>
                </div>

                <?php if (!empty($_SESSION['flash_success'])): ?>
                    <div class="alert alert-success border-0 shadow-sm rounded-4 py-2 px-3 mb-3 d-flex align-items-center gap-2">
                        <i class="bi bi-check-circle-fill text-success fs-5"></i>
                        <div><?= htmlspecialchars($_SESSION['flash_success']); ?></div>
                    </div>
                <?php endif; ?>
                <?php if (!empty($_SESSION['flash_error'])): ?>
                    <div class="alert alert-danger border-0 shadow-sm rounded-4 py-2 px-3 mb-3 d-flex align-items-center gap-2">
                        <i class="bi bi-exclamation-triangle-fill text-danger fs-5"></i>
                        <div><?= htmlspecialchars($_SESSION['flash_error']); ?></div>
                    </div>
                <?php endif; ?>

                <!-- Filter Chips / Tabs Bar -->
                <div class="dt-filter-bar">
                    <button type="button" class="dt-filter-btn active-all" onclick="dtFilterOrders('all', this)">
                        <i class="bi bi-grid-fill"></i> ทั้งหมด
                    </button>
                    <button type="button" class="dt-filter-btn sp-pending" onclick="dtFilterOrders('pending', this)">
                        <i class="bi bi-clock-history"></i> กำลังดำเนินการ (<?= $count_active ?>)
                    </button>
                    <button type="button" class="dt-filter-btn sp-done" onclick="dtFilterOrders('completed', this)">
                        <i class="bi bi-check-circle-fill"></i> เสร็จสิ้น (<?= $count_completed ?>)
                    </button>
                    <?php if ($count_cancelled > 0): ?>
                    <button type="button" class="dt-filter-btn sp-cancel" onclick="dtFilterOrders('cancelled', this)">
                        <i class="bi bi-x-circle-fill"></i> ยกเลิก (<?= $count_cancelled ?>)
                    </button>
                    <?php endif; ?>
                </div>

                <!-- Order List Cards -->
                <?php if (count($orders) > 0): ?>
                    <div id="dt-orders-container">
                        <?php foreach ($orders as $row):
                            $raw_status   = trim((string)($row['status'] ?? 'pending'));
                            $status_clean = strtolower($raw_status);
                            $is_pending   = in_array($status_clean, ['pending', 'paid', 'รอดำเนินการ', 'รอตรวจสอบสลิป', 'รอร้านรับออเดอร์']);
                            $is_cooking   = in_array($status_clean, ['cooking', 'processing', 'กำลังทำ', 'กำลังปรุง']);
                            $is_completed = in_array($status_clean, ['completed', 'finished', 'done', 'เสร็จแล้ว', 'พร้อมรับ']);
                            $is_cancelled = in_array($status_clean, ['cancelled', 'canceled', 'ยกเลิก']);

                            if ($is_cooking) {
                                $headClass = 'h-cooking'; $pillClass = 'sp-pill-cooking'; $pillText = '🍳 กำลังทำ'; $dt_group = 'pending';
                            } elseif ($is_completed) {
                                $headClass = 'h-done'; $pillClass = 'sp-pill-done'; $pillText = '✅ เสร็จแล้ว'; $dt_group = 'completed';
                            } elseif ($is_cancelled) {
                                $headClass = 'h-cancel'; $pillClass = 'sp-pill-cancel'; $pillText = '❌ ยกเลิกแล้ว'; $dt_group = 'cancelled';
                            } else {
                                $headClass = 'h-pending'; $pillClass = 'sp-pill-pending'; $pillText = '⏳ รอดำเนินการ'; $dt_group = 'pending';
                            }

                            if (!empty($user_order_items[(int)$row['order_id']])) {
                                $food_items = $user_order_items[(int)$row['order_id']];
                            } else {
                                $food_items = [];
                                if (!empty($row['items'])) {
                                    foreach (explode('||', $row['items']) as $item) {
                                        if (preg_match('/^(.+) x(\d+)$/', trim($item), $m)) {
                                            $food_items[] = ['name' => $m[1], 'qty' => $m[2], 'addons' => []];
                                        } else {
                                            $food_items[] = ['name' => trim($item), 'qty' => 1, 'addons' => []];
                                        }
                                    }
                                }
                            }
                        ?>
                        <div class="dt-order-card dt-order-item" data-order-id="<?= (int)$row['order_id'] ?>" data-group="<?= $dt_group ?>">
                            <div class="dt-oc-head <?= $headClass ?>">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <span class="dt-order-num">ออเดอร์ <span>#<?= $row['order_id'] ?></span></span>
                                    <?php if (!empty($row['created_at'])): ?>
                                    <span class="dt-order-badge">
                                        <i class="bi bi-calendar3 me-1"></i><?= date('d/m/Y H:i', strtotime($row['created_at'])) ?> น.
                                    </span>
                                    <?php endif; ?>
                                    <?php if (!empty($row['pickup_time'])): ?>
                                    <span class="dt-order-badge" style="background:#fef3c7;border-color:#fde68a;color:#92400e;">
                                        <i class="bi bi-clock me-1"></i><?= ($row['delivery_type'] ?? 'pickup') === 'delivery' ? 'เวลาส่ง' : 'เวลารับ' ?> <?= date('H:i', strtotime($row['pickup_time'])) ?> น.
                                    </span>
                                    <?php endif; ?>
                                    <?php if (($row['delivery_type'] ?? 'pickup') === 'delivery'): ?>
                                    <span class="dt-order-badge" style="background:#f3e8ff;border-color:#d8b4fe;color:#6b21a8;">
                                        <i class="bi bi-bicycle me-1"></i>ให้ไปส่ง <?= ((float)($row['delivery_fee'] ?? 0) > 0) ? '(ค่าส่ง ' . number_format((float)$row['delivery_fee'], 2) . ' ฿)' : '(ส่งฟรี)' ?>
                                    </span>
                                    <?php else: ?>
                                    <span class="dt-order-badge">
                                        <i class="bi bi-shop me-1"></i>รับเองที่ร้าน
                                    </span>
                                    <?php endif; ?>
                                </div>
                                <span class="dt-status-pill <?= $pillClass ?>"><?= $pillText ?></span>
                            </div>

                            <?php if (!$is_cancelled): ?>
                            <?php 
                                $s1_done   = ($is_cooking || $is_completed);
                                $s1_active = !$s1_done;
                                $s1_class  = $s1_done ? 'done' : ($s1_active ? 'active active-pending' : '');
                                $s2_done   = $is_completed;
                                $s2_active = $is_cooking;
                                $s2_class  = $s2_done ? 'done' : ($s2_active ? 'active active-cooking' : '');
                                $s3_active = $is_completed;
                                $s3_class  = $s3_active ? 'done active active-completed' : '';
                            ?>
                            <div class="dt-stepper">
                                <div class="dt-step <?= $s1_class ?>">
                                    <div class="dt-step-circle"><?= $s1_done ? '<i class="bi bi-check2"></i>' : '<i class="bi bi-hourglass-split"></i>' ?></div>
                                    <div class="dt-step-label">รอดำเนินการ</div>
                                </div>
                                <div class="dt-step <?= $s2_class ?>">
                                    <div class="dt-step-circle"><?= $s2_done ? '<i class="bi bi-check2"></i>' : '<i class="bi bi-egg-fried"></i>' ?></div>
                                    <div class="dt-step-label">กำลังทำ</div>
                                </div>
                                <div class="dt-step <?= $s3_class ?>">
                                    <div class="dt-step-circle"><i class="bi bi-check2-circle"></i></div>
                                    <div class="dt-step-label">เสร็จแล้ว</div>
                                </div>
                            </div>
                            <?php else: ?>
                            <div class="px-4 py-3">
                                <div class="alert alert-danger py-2 mb-0 rounded-3 small fw-semibold">
                                    <i class="bi bi-info-circle me-1"></i> ออเดอร์นี้ถูกยกเลิกแล้ว
                                </div>
                            </div>
                            <?php endif; ?>

                            <div class="px-4 pb-4 pt-2">
                                <div class="row g-3 align-items-start">
                                    <div class="col-md-7">
                                        <div class="fw-bold text-muted small text-uppercase mb-2"><i class="bi bi-list-ul me-1"></i> รายการอาหาร</div>
                                        <div class="dt-food-list-box">
                                            <?php foreach ($food_items as $fi): ?>
                                            <div class="dt-food-row">
                                                <div>
                                                    <span class="fw-semibold"><?= htmlspecialchars($fi['name']) ?></span>
                                                    <?php if (!empty($fi['addons'])): ?>
                                                        <div class="text-muted small mt-0.5" style="font-size:0.78rem; font-weight:normal;">
                                                            <i class="bi bi-plus-circle text-primary me-1"></i><?= htmlspecialchars(implode(', ', array_map(function($a) { return $a['name'] . ' (+' . number_format($a['price'], 0) . '฿)'; }, $fi['addons']))) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                <span class="dt-food-qty-badge">x<?= $fi['qty'] ?></span>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if (($row['delivery_type'] ?? 'pickup') === 'delivery' && !empty($row['delivery_note'])): ?>
                                        <div class="mt-2.5 p-2.5 rounded-3 text-muted small" style="background:#f8fafc; border:1px solid #e2e8f0; font-size:0.8rem;">
                                            <div><i class="bi bi-geo-alt-fill text-purple me-1"></i><strong>ที่อยู่จัดส่ง:</strong> <?= htmlspecialchars($row['delivery_note']) ?></div>
                                            <?php if (!empty($row['delivery_phone'])): ?>
                                            <div class="mt-1"><i class="bi bi-telephone-fill text-muted me-1"></i><strong>เบอร์ติดต่อ:</strong> <?= htmlspecialchars($row['delivery_phone']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-md-5">
                                        <div class="fw-bold text-muted small text-uppercase mb-2"><i class="bi bi-cash-stack me-1"></i> ยอดรวม & สลิป</div>
                                        <div class="dt-price-box">
                                            <div class="d-flex align-items-center justify-content-between mb-2">
                                                <span class="dt-price-big"><?= number_format($row['total_amount'], 2) ?> ฿</span>
                                                <?php if (!empty($row['slip_image'])): ?>
                                                <div class="text-center">
                                                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 fw-bold" onclick="showSlipModal('view_slip.php?order_id=<?= (int)$row['order_id']; ?>', '<?= (int)$row['order_id']; ?>')">
                                                        <i class="bi bi-search me-1"></i> ดูสลิป
                                                    </button>
                                                </div>
                                                <?php else: ?>
                                                <span class="badge bg-secondary-subtle text-secondary border" style="font-size:.75rem;">ไม่มีสลิป</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="mt-2 pt-2 border-top d-flex justify-content-end gap-2 flex-wrap">
                                                <?php if ($is_pending): ?>
                                                <form method="POST" action="my_orders.php" style="display:inline;" onsubmit="return confirm('ยืนยันว่าต้องการยกเลิกออเดอร์ #<?= (int)$row['order_id'] ?> ใช่หรือไม่?');">
                                                    <?= csrf_field(); ?>
                                                    <input type="hidden" name="action" value="cancel_order">
                                                    <input type="hidden" name="order_id" value="<?= (int)$row['order_id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-bold">
                                                        <i class="bi bi-x-circle me-1"></i> ยกเลิกออเดอร์
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                                <button type="button" class="btn-order-chat" onclick="openChat(<?= (int)$row['order_id'] ?>, 'ออเดอร์ #<?= (int)$row['order_id'] ?>')">
                                                    <i class="bi bi-chat-dots-fill"></i> แชทกับร้านค้า
                                                    <span class="chat-unread-dot" data-order-id="<?= (int)$row['order_id'] ?>" style="display:none;"></span>
                                                </button>
                                            </div>
                                            <?php if ($is_completed): ?>
                                            <div class="mt-3 pt-2 border-top">
                                                <?php if (!empty($row['review_id'])): ?>
                                                <div class="d-flex align-items-center justify-content-between">
                                                    <div>
                                                        <div class="fw-bold text-dark" style="font-size:.85rem;">⭐ ให้คะแนนแล้ว <?= $row['rating'] ?>/5</div>
                                                        <?php if (!empty($row['review_comment'])): ?>
                                                        <div class="text-muted small mt-1">"<?= htmlspecialchars($row['review_comment']) ?>"</div>
                                                        <?php endif; ?>
                                                    </div>
                                                    <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-3" onclick="openReviewModal('<?= $row['order_id'] ?>', <?= $row['rating'] ?>, '<?= htmlspecialchars(addslashes($row['review_comment'] ?? '')) ?>')">
                                                        <i class="bi bi-pencil-square"></i>
                                                    </button>
                                                </div>
                                                <?php else: ?>
                                                <div class="d-flex align-items-center justify-content-between">
                                                    <div class="small fw-semibold text-dark"><i class="bi bi-chat-heart text-danger me-1"></i> รีวิวอาหารด้วยนะ!</div>
                                                    <button type="button" class="btn btn-sm btn-warning rounded-pill px-3 fw-bold text-dark" onclick="openReviewModal('<?= $row['order_id'] ?>', 5, '')">
                                                        <i class="bi bi-star-fill me-1"></i> ให้คะแนน
                                                    </button>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="dt-empty-state">
                        <div class="dt-empty-icon"><i class="bi bi-receipt-cutoff"></i></div>
                        <h4 class="fw-bold text-dark mb-2">ยังไม่มีออเดอร์</h4>
                        <p class="text-muted mb-4">คุณยังไม่เคยสั่งอาหารกับเราเลย ลองเลือกอาหารจานโปรดแล้วเริ่มสั่งเลย!</p>
                        <a href="index.php" class="btn btn-warning rounded-pill px-5 py-2.5 fw-bold text-dark shadow" style="background:#fbbf24; border:none; font-size: 1rem;">🍔 สั่งอาหารเลย</a>
                    </div>
                <?php endif; ?>
            </main>
        </div>

        <!-- 3. Desktop Footer -->
        <footer class="dt-footer">
            <div class="container text-center">
                <div class="dt-header-logo justify-content-center mb-2" style="font-size: 1.4rem;">
                    <span>🍔 Two</span><span class="logo-gold">Food</span>
                </div>
                <p class="small mb-1 opacity-75">บริการสั่งอาหารออนไลน์ สะดวก รวดเร็ว อร่อยทุกมื้อ</p>
                <small class="opacity-50">&copy; <?= date('Y') ?> TwoFood. All rights reserved.</small>
            </div>
        </footer>
    </div>

    <!-- ============================================================
         MOBILE UI (<= 767px) — REDESIGNED BASED ON REFERENCE IMAGE
         ============================================================ -->
    <div class="mo-mobile-only">
        <!-- Header -->
        <header class="mo-header">
            <a href="index.php" class="brand-link">
                <span style="font-size:1.5rem;line-height:1;">🍔</span>
                <span class="brand-text">Two<span>Food</span></span>
            </a>
            <div class="header-right">
                <a href="javascript:void(0)" onclick="startGlobalRandom()" class="btn-random-food" title="สุ่มอาหาร">
                    <i class="bi bi-dice-5-fill"></i> สุ่ม
                </a>
                <a href="my_orders.php" class="btn-bell" title="ออเดอร์">
                    <i class="bi bi-bell-fill"></i>
                </a>
                <?php if (isset($_SESSION['user_id'])): ?>
                    <a href="profile.php" class="btn-avatar" title="โปรไฟล์" style="overflow:hidden;">
                        <?php if (!empty($_SESSION['profile_image'])): ?>
                            <img src="view_profile_img.php?user_id=<?= (int)$_SESSION['user_id']; ?>" style="width:100%;height:100%;object-fit:cover;" onerror="this.style.display='none';">
                        <?php else: ?>
                            <?= mb_substr($_SESSION['fullname'] ?? 'U', 0, 1, 'UTF-8'); ?>
                        <?php endif; ?>
                    </a>
                <?php else: ?>
                    <a href="login.php" style="background:#fff;color:#5B21D8;border-radius:999px;padding:5px 14px;font-size:0.78rem;font-weight:700;text-decoration:none;">เข้าสู่ระบบ</a>
                <?php endif; ?>
            </div>
        </header>

        <!-- Top Segment Switcher -->
        <div class="mo-switcher-container">
            <div class="mo-switcher">
                <a href="my_orders.php" class="mo-switcher-btn active">
                    <i class="bi bi-clipboard-check-fill"></i> ออเดอร์ของฉัน
                </a>
                <a href="cart.php" class="mo-switcher-btn">
                    <i class="bi bi-cart-fill"></i> ตะกร้าสินค้า
                </a>
            </div>
        </div>

        <!-- Main Content -->
        <div class="mo-main">

            <!-- Title Block -->
            <div class="mo-title-block">
                <div class="mo-title-icon">
                    <i class="bi bi-receipt-cutoff"></i>
                </div>
                <div class="mo-title-text">
                    <h2>ออเดอร์ของฉัน</h2>
                    <p>ติดตามสถานะและประวัติการสั่งซื้อทั้งหมด</p>
                </div>
            </div>

            <?php if (!empty($_SESSION['flash_success'])): ?>
                <div class="alert alert-success border-0 shadow-sm rounded-4 py-2 px-3 mb-3 d-flex align-items-center gap-2" style="font-size:0.85rem;">
                    <i class="bi bi-check-circle-fill text-success"></i>
                    <div><?= htmlspecialchars($_SESSION['flash_success']); ?></div>
                </div>
                <?php unset($_SESSION['flash_success']); ?>
            <?php endif; ?>
            <?php if (!empty($_SESSION['flash_error'])): ?>
                <div class="alert alert-danger border-0 shadow-sm rounded-4 py-2 px-3 mb-3 d-flex align-items-center gap-2" style="font-size:0.85rem;">
                    <i class="bi bi-exclamation-triangle-fill text-danger"></i>
                    <div><?= htmlspecialchars($_SESSION['flash_error']); ?></div>
                </div>
                <?php unset($_SESSION['flash_error']); ?>
            <?php endif; ?>

            <!-- Status Summary Chips -->
            <div class="mo-chips-row">
                <div class="mo-chip mo-chip-active">
                    <i class="bi bi-fire"></i> กำลังดำเนินการ <?= $count_active ?> รายการ
                </div>
                <div class="mo-chip mo-chip-done">
                    <i class="bi bi-check-circle-fill"></i> เสร็จสิ้น <?= $count_completed ?> รายการ
                </div>
                <?php if ($count_cancelled > 0): ?>
                <div class="mo-chip mo-chip-cancel">
                    <i class="bi bi-x-circle-fill"></i> ยกเลิก <?= $count_cancelled ?> รายการ
                </div>
                <?php endif; ?>
            </div>

            <!-- Orders List -->
            <?php if (count($orders) > 0): ?>
                <?php foreach ($orders as $row):
                    $raw_status   = trim((string)($row['status'] ?? 'pending'));
                    $status_clean = strtolower($raw_status);
                    $is_pending   = in_array($status_clean, ['pending', 'paid', 'รอดำเนินการ', 'รอตรวจสอบสลิป', 'รอร้านรับออเดอร์']);
                    $is_cooking   = in_array($status_clean, ['cooking', 'processing', 'กำลังทำ', 'กำลังปรุง']);
                    $is_completed = in_array($status_clean, ['completed', 'finished', 'done', 'เสร็จแล้ว', 'พร้อมรับ']);
                    $is_cancelled = in_array($status_clean, ['cancelled', 'canceled', 'ยกเลิก']);

                    if (!empty($user_order_items[(int)$row['order_id']])) {
                        $food_items = $user_order_items[(int)$row['order_id']];
                    } else {
                        $food_items = [];
                        if (!empty($row['items'])) {
                            foreach (explode('||', $row['items']) as $item) {
                                if (preg_match('/^(.+) x(\d+)$/', trim($item), $m)) {
                                    $food_items[] = ['name' => $m[1], 'qty' => $m[2], 'addons' => []];
                                } else {
                                    $food_items[] = ['name' => trim($item), 'qty' => 1, 'addons' => []];
                                }
                            }
                        }
                    }
                ?>
                <div class="mo-card" data-order-id="<?= (int)$row['order_id'] ?>">
                    <!-- Order Header -->
                    <div class="mo-card-header">
                        <div>
                            <span class="mo-order-num">ออเดอร์ <span>#<?= $row['order_id'] ?></span></span>
                            <?php if (!empty($row['created_at'])): ?>
                            <div class="mo-order-date mt-1">
                                <i class="bi bi-calendar3"></i> <?= date('d/m/Y H:i', strtotime($row['created_at'])) ?> น.
                            </div>
                            <?php endif; ?>
                        </div>
                        <div>
                            <?php if ($is_cooking): ?>
                                <span class="mo-status-badge mo-status-active"><i class="bi bi-fire"></i> กำลังดำเนินการ</span>
                            <?php elseif ($is_completed): ?>
                                <span class="mo-status-badge mo-status-done"><i class="bi bi-check-circle-fill"></i> เสร็จสิ้น</span>
                            <?php elseif ($is_cancelled): ?>
                                <span class="mo-status-badge mo-status-cancel"><i class="bi bi-x-circle-fill"></i> ยกเลิก</span>
                            <?php else: ?>
                                <span class="mo-status-badge mo-status-active"><i class="bi bi-fire"></i> กำลังดำเนินการ</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Pickup & Storage / Delivery Pills -->
                    <div class="mo-pickup-row flex-wrap gap-1">
                        <?php if (!empty($row['pickup_time'])): ?>
                        <span class="mo-pickup-pill">
                            <i class="bi bi-clock-history"></i> <?= ($row['delivery_type'] ?? 'pickup') === 'delivery' ? 'เวลาส่ง' : 'เวลารับ' ?> <?= date('H:i', strtotime($row['pickup_time'])) ?> น.
                        </span>
                        <?php endif; ?>
                        <?php if (($row['delivery_type'] ?? 'pickup') === 'delivery'): ?>
                        <span class="mo-pickup-pill" style="background:#f3e8ff;color:#6b21a8;border-color:#d8b4fe;">
                            <i class="bi bi-bicycle"></i> ให้ไปส่ง <?= ((float)($row['delivery_fee'] ?? 0) > 0) ? '(ค่าส่ง ' . number_format((float)$row['delivery_fee'], 2) . ' ฿)' : '(ส่งฟรี)' ?>
                        </span>
                        <?php else: ?>
                        <span class="mo-pickup-pill">
                            <i class="bi bi-shop"></i> รับเองที่ร้าน
                        </span>
                        <?php endif; ?>
                    </div>
                    <?php if (($row['delivery_type'] ?? 'pickup') === 'delivery' && !empty($row['delivery_note'])): ?>
                    <div class="mt-2 p-2 rounded-3 text-muted small" style="background:#FAF5FF;border:1px solid #F3E8FF;font-size:0.75rem;">
                        <div><i class="bi bi-geo-alt-fill text-purple me-1"></i><strong>ที่อยู่จัดส่ง:</strong> <?= htmlspecialchars($row['delivery_note']) ?></div>
                        <?php if (!empty($row['delivery_phone'])): ?>
                        <div class="mt-0.5"><i class="bi bi-telephone-fill me-1"></i><strong>เบอร์:</strong> <?= htmlspecialchars($row['delivery_phone']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Progress Stepper (Mobile) -->
                    <?php if (!$is_cancelled): ?>
                    <?php 
                        $s1_done = ($is_cooking || $is_completed);
                        $s2_done = $is_completed;
                        $progress_pct = $is_completed ? '100%' : ($is_cooking ? '50%' : '0%');
                    ?>
                    <div class="mo-stepper">
                        <div class="mo-stepper-line">
                            <div class="mo-stepper-progress" style="width: <?= $progress_pct ?>;"></div>
                        </div>

                        <!-- Step 1 -->
                        <div class="mo-step-item <?= $s1_done ? 'is-done' : 'is-active' ?>">
                            <div class="mo-step-circle">
                                <?= $s1_done ? '<i class="bi bi-check-lg"></i>' : '<i class="bi bi-hourglass-split"></i>' ?>
                            </div>
                            <div class="mo-step-label">รอดำเนินการ</div>
                        </div>

                        <!-- Step 2 -->
                        <div class="mo-step-item <?= $s2_done ? 'is-done' : ($is_cooking ? 'is-active' : '') ?>">
                            <div class="mo-step-circle">
                                <?= $s2_done ? '<i class="bi bi-check-lg"></i>' : '<i class="bi bi-egg-fried"></i>' ?>
                            </div>
                            <div class="mo-step-label">กำลังทำ</div>
                        </div>

                        <!-- Step 3 -->
                        <div class="mo-step-item <?= $is_completed ? 'is-done' : '' ?>">
                            <div class="mo-step-circle">
                                <i class="bi bi-check2-circle"></i>
                            </div>
                            <div class="mo-step-label">เสร็จแล้ว</div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Food Items List -->
                    <div class="mo-food-section">
                        <div class="mo-food-title">
                            <i class="bi bi-list-stars" style="color:#7C3AED;font-size:1rem;"></i> รายการอาหาร
                        </div>
                        <div class="mo-food-box">
                            <?php foreach ($food_items as $fi): ?>
                            <div class="mo-food-item">
                                <div class="mo-food-name-wrap">
                                    <span>🍔 <?= htmlspecialchars($fi['name']) ?></span>
                                    <?php if (!empty($fi['addons'])): ?>
                                        <div class="text-muted" style="font-size:0.72rem; margin-top:2px; margin-left:22px;">
                                            + <?= htmlspecialchars(implode(', ', array_map(function($a) { return $a['name'] . ' (+' . number_format($a['price'], 0) . '฿)'; }, $fi['addons']))) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <span class="mo-qty-badge">x<?= $fi['qty'] ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Total Amount & Slip -->
                    <div class="mo-price-slip-row">
                        <div class="mo-price-wrap">
                            <div class="mo-price-label">
                                <i class="bi bi-camera-fill"></i> ยอดรวม & สลิป
                            </div>
                            <div class="mo-price-amount">
                                <?= number_format($row['total_amount'], 2) ?> ฿
                            </div>
                        </div>
                        <div class="mo-slip-box">
                            <?php if (!empty($row['slip_image'])): ?>
                                <button type="button" class="mo-slip-btn" onclick="showSlipModal('view_slip.php?order_id=<?= (int)$row['order_id']; ?>', '<?= (int)$row['order_id']; ?>')">
                                    <i class="bi bi-receipt"></i> ดูสลิป
                                </button>
                            <?php else: ?>
                                <span style="font-size:0.72rem;color:#94a3b8;font-weight:600;">ไม่มีสลิป</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Chat & Cancel Buttons (Mobile) -->
                    <div class="d-flex justify-content-end gap-2 flex-wrap mb-2">
                        <?php if ($is_pending): ?>
                        <form method="POST" action="my_orders.php" style="display:inline;" onsubmit="return confirm('ยืนยันว่าต้องการยกเลิกออเดอร์ #<?= (int)$row['order_id'] ?> ใช่หรือไม่?');">
                            <?= csrf_field(); ?>
                            <input type="hidden" name="action" value="cancel_order">
                            <input type="hidden" name="order_id" value="<?= (int)$row['order_id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3 fw-bold">
                                <i class="bi bi-x-circle me-1"></i> ยกเลิกออเดอร์
                            </button>
                        </form>
                        <?php endif; ?>
                        <button type="button" class="btn-order-chat" onclick="openChat(<?= (int)$row['order_id'] ?>, 'ออเดอร์ #<?= (int)$row['order_id'] ?>')">
                            <i class="bi bi-chat-dots-fill"></i> แชทกับร้านค้า
                            <span class="chat-unread-dot" data-order-id="<?= (int)$row['order_id'] ?>" style="display:none;"></span>
                        </button>
                    </div>

                    <!-- Review Section if Completed -->
                    <?php if ($is_completed): ?>
                    <div class="mo-review-box">
                        <?php if (!empty($row['review_id'])): ?>
                            <div style="font-size:0.78rem;font-weight:700;color:#1e1b4b;">
                                ⭐ ให้คะแนนแล้ว <?= $row['rating'] ?>/5
                                <?php if (!empty($row['review_comment'])): ?>
                                    <div style="font-size:0.7rem;color:#64748b;font-weight:500;" class="text-truncate">"<?= htmlspecialchars($row['review_comment']) ?>"</div>
                                <?php endif; ?>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-3 py-1 fw-bold" style="font-size:0.72rem;" onclick="openReviewModal('<?= $row['order_id'] ?>', <?= $row['rating'] ?>, '<?= htmlspecialchars(addslashes($row['review_comment'] ?? '')) ?>')">
                                <i class="bi bi-pencil-square"></i> แก้ไข
                            </button>
                        <?php else: ?>
                            <div style="font-size:0.78rem;font-weight:700;color:#D97706;">
                                <i class="bi bi-chat-heart-fill text-danger me-1"></i> ให้คะแนนความอร่อย
                            </div>
                            <button type="button" class="btn btn-sm btn-warning rounded-pill px-3 py-1 fw-bold text-dark" style="font-size:0.72rem;" onclick="openReviewModal('<?= $row['order_id'] ?>', 5, '')">
                                ⭐ ให้คะแนน
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="mo-empty-card">
                    <div class="mo-empty-icon"><i class="bi bi-receipt-cutoff"></i></div>
                    <h5 style="font-weight:800;color:#1e1b4b;margin-bottom:6px;">ยังไม่มีออเดอร์</h5>
                    <p style="font-size:0.82rem;color:#A78BFA;margin-bottom:20px;">คุณยังไม่มีรายการสั่งซื้อ ลองเลือกเมนูอร่อยแล้วสั่งเลย!</p>
                    <a href="index.php" class="btn btn-warning rounded-pill px-4 py-2 fw-bold" style="background:linear-gradient(135deg,#7C3AED,#EC4899);color:#fff;border:none;">
                        🍔 สั่งซื้ออาหารเลย
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <!-- Bottom Navigation -->
        <nav class="m-bottom-nav">
            <a href="index.php" class="m-nav-item">
                <i class="bi bi-house-door-fill"></i>
                <span>หน้าแรก</span>
            </a>
            <a href="leaderboard.php" class="m-nav-item">
                <i class="bi bi-trophy-fill"></i>
                <span>ลีดเดอร์บอร์ด</span>
            </a>
            <a href="cart.php" class="m-nav-item active">
                <i class="bi bi-cart-fill"></i>
                <span>ตะกร้า</span>
                <?php if ($cart_count > 0): ?>
                    <span class="m-nav-badge"><?= $cart_count; ?></span>
                <?php endif; ?>
            </a>
            <a href="profile.php" class="m-nav-item">
                <i class="bi bi-person-fill"></i>
                <span>โปรไฟล์</span>
            </a>
        </nav>
    </div>

    <!-- ===== Shared Slip Modal ===== -->
    <div class="modal fade" id="slipModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow-lg">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="slipModalTitle">สลิปการโอนเงิน</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center p-4">
                    <img id="modalSlipImage" src="" class="slip-full-img" alt="สลิปโอนเงิน" style="display:none;">
                    <div id="modalSlipError" class="py-4 text-muted" style="display:none;">
                        <i class="bi bi-file-earmark-x fs-1 d-block mb-2 text-secondary"></i>
                        <div class="fw-bold text-dark">ไม่พบไฟล์สลิปการโอนเงิน</div>
                        <div class="small">ไฟล์สลิปของออเดอร์เก่าอาจถูกลบจากการรีสตาร์ทเซิร์ฟเวอร์</div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">ปิด</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== Shared Review Modal ===== -->
    <div class="modal fade" id="reviewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow-lg overflow-hidden">
                <form action="save_review.php" method="POST">
                    <?= csrf_field(); ?>
                    <div style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:20px 24px;">
                        <h5 class="fw-bold m-0 d-flex align-items-center gap-2">
                            <span class="fs-4">⭐</span> ให้คะแนน & รีวิวอาหาร
                        </h5>
                        <p class="mb-0 small mt-1" style="opacity:.8;">แบ่งปันความประทับใจของคุณ</p>
                    </div>
                    <div class="modal-body p-4 text-center">
                        <input type="hidden" name="order_id" id="review_order_id" value="">
                        <input type="hidden" name="rating" id="review_rating" value="5">
                        <input type="hidden" name="save_review" value="1">
                        <p class="text-muted small mb-2">ออเดอร์ <strong id="modal_order_num" class="text-danger">#</strong></p>
                        <div class="star-rating mb-2 d-flex justify-content-center gap-2" style="font-size:2.4rem;">
                            <i class="bi bi-star-fill text-warning star-btn" data-value="1"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="2"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="3"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="4"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="5"></i>
                        </div>
                        <div id="star_rating_text" class="fw-bold mb-3" style="color:#d97706;">ดีมาก (5 ดาว)</div>
                        <textarea name="comment" id="review_comment" class="form-control rounded-3" rows="3"
                                  placeholder="เขียนรีวิว เช่น อาหารอร่อยมาก สดใหม่ คุ้มค่า..."></textarea>
                    </div>
                    <div class="modal-footer border-0 bg-light p-3 justify-content-between">
                        <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">ยกเลิก</button>
                        <button type="submit" class="btn btn-warning rounded-pill px-5 fw-bold text-dark shadow-sm">
                            <i class="bi bi-send-fill me-1"></i> บันทึกรีวิว
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <?php include 'random_modal.php'; ?>
    <script>
        function dtFilterOrders(group, btn) {
            document.querySelectorAll('.dt-filter-btn').forEach(b => {
                b.classList.remove('active-all', 'active');
            });
            if (group === 'all') {
                btn.classList.add('active-all');
            } else {
                btn.classList.add('active');
            }
            
            document.querySelectorAll('.dt-order-item').forEach(item => {
                if (group === 'all' || item.getAttribute('data-group') === group) {
                    item.style.display = 'block';
                } else {
                    item.style.display = 'none';
                }
            });
        }

        function showSlipModal(src, id) {
            if (typeof window.openTwoFoodSlipViewer === 'function') {
                window.openTwoFoodSlipViewer(src, id);
                return;
            }
            const imgEl = document.getElementById('modalSlipImage');
            const errEl = document.getElementById('modalSlipError');
            if (errEl) errEl.style.display = 'none';
            if (imgEl) {
                imgEl.style.display = 'block';
                imgEl.onerror = function () {
                    imgEl.style.display = 'none';
                    if (errEl) errEl.style.display = 'block';
                };
                imgEl.src = src;
            }
            document.getElementById('slipModalTitle').innerText = 'สลิปโอนเงิน (ออเดอร์ #' + id + ')';
            const modalEl = document.getElementById('slipModal');
            if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        }

        document.addEventListener('DOMContentLoaded', function () {
            ['slipModal', 'reviewModal'].forEach(function (modalId) {
                const el = document.getElementById(modalId);
                if (el) {
                    el.addEventListener('hide.bs.modal', function () {
                        if (document.activeElement && el.contains(document.activeElement)) {
                            document.activeElement.blur();
                        }
                    });
                }
            });
        });

        const starLabels = { 1:'ควรปรับปรุง (1 ดาว)', 2:'พอใช้ (2 ดาว)', 3:'ปานกลาง (3 ดาว)', 4:'ดี (4 ดาว)', 5:'ดีมาก (5 ดาว)' };

        function setRatingStars(val) {
            document.getElementById('review_rating').value = val;
            document.getElementById('star_rating_text').innerText = starLabels[val] || val + ' ดาว';
            document.querySelectorAll('.star-btn').forEach((s, i) => {
                s.className = i < val ? 'bi bi-star-fill text-warning star-btn' : 'bi bi-star text-muted star-btn';
            });
        }

        function openReviewModal(orderId, rating = 5, comment = '') {
            document.getElementById('review_order_id').value = orderId;
            document.getElementById('modal_order_num').innerText = '#' + orderId;
            document.getElementById('review_comment').value = comment;
            setRatingStars(rating);
            new bootstrap.Modal(document.getElementById('reviewModal')).show();
        }

        // ===== Notification Center =====
        const NOTIF_STORAGE_KEY = 'twofood_notif_history';
        let notifOpen = false;

        function toggleNotifCenter(e) {
            const evt = e || window.event;
            if (evt && evt.stopPropagation) {
                evt.stopPropagation();
            }

            const center = document.getElementById('notif-center');
            if (!center) {
                alert('กรุณาเข้าสู่ระบบเพื่อดูการแจ้งเตือนออเดอร์ของคุณ');
                return;
            }

            notifOpen = !notifOpen;
            center.style.display = notifOpen ? 'block' : 'none';
            if (notifOpen) {
                renderNotifList();
                localStorage.setItem('twofood_notif_unread', '0');
                updateNotifDot();

                const header = document.querySelector('.dt-header');
                if (header && window.scrollY > 100) {
                    header.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
                const bellBtn = document.getElementById('notif-bell-btn');
                if (bellBtn) {
                    bellBtn.style.transform = 'scale(1.15)';
                    setTimeout(() => { bellBtn.style.transform = 'none'; }, 300);
                }
            }
        }

        document.addEventListener('click', function(e) {
            const wrap = document.getElementById('notif-bell-wrap');
            const isToggleBtn = e.target && e.target.closest && e.target.closest('[onclick*="toggleNotifCenter"]');
            if (wrap && !wrap.contains(e.target) && !isToggleBtn && notifOpen) {
                notifOpen = false;
                const center = document.getElementById('notif-center');
                if (center) center.style.display = 'none';
            }
        });

        function getNotifHistory() {
            try { return JSON.parse(localStorage.getItem(NOTIF_STORAGE_KEY) || '[]'); }
            catch(e) { return []; }
        }

        function clearNotifHistory() {
            localStorage.removeItem(NOTIF_STORAGE_KEY);
            localStorage.setItem('twofood_notif_unread', '0');
            renderNotifList();
            updateNotifDot();
        }

        function updateNotifDot() {
            const unread = parseInt(localStorage.getItem('twofood_notif_unread') || '0');
            const dot = document.getElementById('notif-unread-dot');
            if (!dot) return;
            if (unread > 0) {
                dot.textContent = unread;
                dot.style.display = 'inline-block';
            } else {
                dot.style.display = 'none';
            }
        }

        function renderNotifList() {
            const list = document.getElementById('notif-list');
            const empty = document.getElementById('notif-empty');
            if (!list) return;
            const history = getNotifHistory();
            list.querySelectorAll('.notif-item').forEach(el => el.remove());
            if (history.length === 0) {
                if (empty) empty.style.display = 'block';
                return;
            }
            if (empty) empty.style.display = 'none';
            [...history].reverse().forEach(n => {
                const statusColor = { pending:'#f59e0b', cooking:'#3b82f6', completed:'#10b981', cancelled:'#ef4444' };
                const statusLabel = { pending:'⏳ รอดำเนินการ', cooking:'🍳 กำลังทำ', completed:'✅ พร้อมรับแล้ว!', cancelled:'❌ ยกเลิกแล้ว' };
                const el = document.createElement('div');
                el.className = 'notif-item';
                el.style.cssText = 'display:flex;align-items:flex-start;gap:10px;padding:10px 16px;border-bottom:1px solid #f8fafc;';
                el.innerHTML = `
                    <div style="width:10px;height:10px;border-radius:50%;background:${statusColor[n.status]||'#94a3b8'};margin-top:5px;flex-shrink:0;"></div>
                    <div style="flex:1;min-width:0;">
                        <div style="font-weight:700;font-size:.88rem;color:#1e293b;">ออเดอร์ #${n.order_id}</div>
                        <div style="font-size:.82rem;color:#64748b;margin-top:2px;">${statusLabel[n.status]||n.status}</div>
                        <div style="font-size:.75rem;color:#94a3b8;margin-top:2px;">${n.items||''}</div>
                        <div style="font-size:.7rem;color:#cbd5e1;margin-top:2px;">${n.time||''}</div>
                    </div>
                `;
                list.appendChild(el);
            });
        }

        document.addEventListener('DOMContentLoaded', () => {
            updateNotifDot();
            document.querySelectorAll('.star-btn').forEach(s => {
                s.addEventListener('click', function() {
                    setRatingStars(parseInt(this.getAttribute('data-value')));
                });
            });

            // ฟัง event เมื่อสถานะออเดอร์เปลี่ยนจาก Supabase Realtime / customer-notifications.js (อัปเดต Timeline ทันทีโดยไม่รีโหลดทั้งหน้า)
            function applyRealtimeOrderStatusToMyOrders(orderId, rawStatus) {
                const s = String(rawStatus || 'pending').trim().toLowerCase();
                const norm = ['cooking', 'กำลังทำ', 'กำลังปรุง'].includes(s) ? 'cooking'
                    : (['completed', 'finished', 'done', 'เสร็จแล้ว', 'พร้อมรับ'].includes(s) ? 'completed'
                    : (['cancelled', 'canceled', 'ยกเลิก'].includes(s) ? 'cancelled' : 'pending'));

                const isCooking   = (norm === 'cooking');
                const isCompleted = (norm === 'completed');
                const isCancelled = (norm === 'cancelled');

                // 1. อัปเดตการ์ดฝั่ง Desktop
                document.querySelectorAll('.dt-order-card[data-order-id="' + orderId + '"]').forEach(card => {
                    card.setAttribute('data-group', isCompleted ? 'completed' : (isCancelled ? 'cancelled' : 'active'));

                    const head = card.querySelector('.dt-oc-head');
                    if (head) {
                        head.classList.remove('active', 'completed', 'cancelled');
                        head.classList.add(isCompleted ? 'completed' : (isCancelled ? 'cancelled' : 'active'));
                    }

                    const pill = card.querySelector('.dt-status-pill');
                    if (pill) {
                        pill.classList.remove('pill-pending', 'pill-cooking', 'pill-completed', 'pill-cancelled');
                        if (isCooking) {
                            pill.classList.add('pill-cooking');
                            pill.textContent = '🍳 กำลังทำอาหาร';
                        } else if (isCompleted) {
                            pill.classList.add('pill-completed');
                            pill.textContent = '✅ พร้อมรับ / เสร็จแล้ว';
                        } else if (isCancelled) {
                            pill.classList.add('pill-cancelled');
                            pill.textContent = '❌ ยกเลิกแล้ว';
                        } else {
                            pill.classList.add('pill-pending');
                            pill.textContent = '⏳ รอดำเนินการ';
                        }
                    }

                    const stepper = card.querySelector('.dt-stepper');
                    if (stepper) {
                        if (isCancelled) {
                            stepper.style.display = 'none';
                        } else {
                            stepper.style.display = '';
                            const steps = stepper.querySelectorAll('.dt-step');
                            if (steps.length >= 3) {
                                const s1Done = isCooking || isCompleted;
                                const s2Done = isCompleted;

                                steps[0].className = 'dt-step ' + (s1Done ? 'done' : 'active active-pending');
                                const c0 = steps[0].querySelector('.dt-step-circle');
                                if (c0) c0.innerHTML = s1Done ? '<i class="bi bi-check2"></i>' : '<i class="bi bi-hourglass-split"></i>';

                                steps[1].className = 'dt-step ' + (s2Done ? 'done' : (isCooking ? 'active active-cooking' : ''));
                                const c1 = steps[1].querySelector('.dt-step-circle');
                                if (c1) c1.innerHTML = s2Done ? '<i class="bi bi-check2"></i>' : '<i class="bi bi-egg-fried"></i>';

                                steps[2].className = 'dt-step ' + (isCompleted ? 'done active active-completed' : '');
                                const c2 = steps[2].querySelector('.dt-step-circle');
                                if (c2) c2.innerHTML = '<i class="bi bi-check2-circle"></i>';
                            }
                        }
                    }

                    if (norm !== 'pending') {
                        const cancelForm = card.querySelector('form input[name="action"][value="cancel_order"]')?.closest('form');
                        if (cancelForm) cancelForm.remove();
                    }
                });

                // 2. อัปเดตการ์ดฝั่ง Mobile
                document.querySelectorAll('.mo-card[data-order-id="' + orderId + '"]').forEach(card => {
                    const badge = card.querySelector('.mo-status-badge');
                    if (badge) {
                        badge.classList.remove('mo-status-active', 'mo-status-done', 'mo-status-cancel');
                        if (isCompleted) {
                            badge.classList.add('mo-status-done');
                            badge.innerHTML = '<i class="bi bi-check-circle-fill"></i> เสร็จสิ้น';
                        } else if (isCancelled) {
                            badge.classList.add('mo-status-cancel');
                            badge.innerHTML = '<i class="bi bi-x-circle-fill"></i> ยกเลิก';
                        } else if (isCooking) {
                            badge.classList.add('mo-status-active');
                            badge.innerHTML = '<i class="bi bi-egg-fried"></i> กำลังทำอาหาร';
                        } else {
                            badge.classList.add('mo-status-active');
                            badge.innerHTML = '<i class="bi bi-fire"></i> กำลังดำเนินการ';
                        }
                    }

                    const stepper = card.querySelector('.mo-stepper');
                    if (stepper) {
                        if (isCancelled) {
                            stepper.style.display = 'none';
                        } else {
                            stepper.style.display = '';
                            const prog = stepper.querySelector('.mo-stepper-progress');
                            if (prog) {
                                prog.style.width = isCompleted ? '100%' : (isCooking ? '50%' : '0%');
                            }
                            const items = stepper.querySelectorAll('.mo-step-item');
                            if (items.length >= 3) {
                                const s1Done = isCooking || isCompleted;
                                const s2Done = isCompleted;

                                items[0].className = 'mo-step-item ' + (s1Done ? 'is-done' : 'is-active');
                                const mc0 = items[0].querySelector('.mo-step-circle');
                                if (mc0) mc0.innerHTML = s1Done ? '<i class="bi bi-check-lg"></i>' : '<i class="bi bi-hourglass-split"></i>';

                                items[1].className = 'mo-step-item ' + (s2Done ? 'is-done' : (isCooking ? 'is-active' : ''));
                                const mc1 = items[1].querySelector('.mo-step-circle');
                                if (mc1) mc1.innerHTML = s2Done ? '<i class="bi bi-check-lg"></i>' : '<i class="bi bi-egg-fried"></i>';

                                items[2].className = 'mo-step-item ' + (isCompleted ? 'is-done' : '');
                                const mc2 = items[2].querySelector('.mo-step-circle');
                                if (mc2) mc2.innerHTML = '<i class="bi bi-check2-circle"></i>';
                            }
                        }
                    }

                    if (norm !== 'pending') {
                        const cancelForm = card.querySelector('form input[name="action"][value="cancel_order"]')?.closest('form');
                        if (cancelForm) cancelForm.remove();
                    }
                });
            }

            window.addEventListener('tf:orderStatusUpdated', function (e) {
                const ord = e && e.detail ? e.detail : null;
                if (!ord || !ord.order_id) return;
                applyRealtimeOrderStatusToMyOrders(Number(ord.order_id), ord.status);
            });
        });
    </script>
    <?php
    $sb_frontend_cfg = supabase_frontend_config();
    ?>
    <script>
        window.TWOFOOD_REALTIME_CONFIG = <?= json_encode([
            'enabled' => $sb_frontend_cfg['enabled'],
            'url'     => $sb_frontend_cfg['url'],
            'anonKey' => $sb_frontend_cfg['anonKey'],
            'userId'  => (int)($_SESSION['user_id'] ?? 0),
        ], JSON_UNESCAPED_UNICODE); ?>;
    </script>
    <?php if ($sb_frontend_cfg['enabled']): ?>
    <script src="https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2"></script>
    <?php endif; ?>
    <script src="<?= htmlspecialchars(asset_url('assets/js/slip-viewer.js')); ?>"></script>
    <script src="<?= htmlspecialchars(asset_url('assets/js/supabase-realtime.js')); ?>"></script>
    <script src="<?= htmlspecialchars(asset_url('assets/js/chat.js')); ?>"></script>
    <script src="<?= htmlspecialchars(asset_url('assets/js/customer-notifications.js')); ?>"></script>
</body>
</html>