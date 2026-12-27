<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/store_status.php';
require_once __DIR__ . '/announcements.php';

$store_status_info = get_store_status($conn);
$is_store_open = (bool)$store_status_info['is_open'];
$store_close_msg = (string)$store_status_info['close_message'];
$initial_announcements = get_active_announcements($conn, 10);
$sb_frontend_cfg = supabase_frontend_config();

// DDL (ALTER TABLE / CREATE TABLE) ย้ายไปอยู่ใน migrations/001_schema_baseline.sql แล้ว — รันใน Supabase ครั้งเดียว
if (!empty($_SESSION['user_id'])) {
    try {
        $stmt_cur_user = $conn->prepare("SELECT fullname, profile_image FROM users WHERE user_id = ?");
        $stmt_cur_user->execute([(int)$_SESSION['user_id']]);
        if ($cur_user = $stmt_cur_user->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($cur_user['fullname'])) {
                $_SESSION['fullname'] = $cur_user['fullname'];
            }
            $_SESSION['profile_image'] = $cur_user['profile_image'] ?? null;
        }
    } catch (Exception $e) {}
}

$stmt_foods = $conn->prepare("
    SELECT f.*,
        (SELECT string_agg(fi.food_name, ' + ' ORDER BY fi.food_name) 
         FROM combo_items ci 
         JOIN foods fi ON ci.item_food_id = fi.food_id 
         WHERE ci.combo_food_id = f.food_id) AS items_list
    FROM foods f 
    WHERE f.is_available = 1 
    ORDER BY f.food_id DESC
");
$stmt_foods->execute();
$foods = $stmt_foods->fetchAll(PDO::FETCH_ASSOC);

$all_active_addons = [];
try {
    // ถ้ายังไม่มีข้อมูลตัวเลือกเสริม ให้เพิ่มตัวเลือกเริ่มต้น (เพิ่มข้าว, ไข่ดาว, พิเศษ) อัตโนมัติ
    $chk_count = (int)$conn->query("SELECT COUNT(*) FROM menu_addons")->fetchColumn();
    if ($chk_count === 0) {
        $conn->exec("
            INSERT INTO menu_addons (menu_id, name, price, is_active) VALUES
            (NULL, 'เพิ่มข้าว', 5.00, 1),
            (NULL, 'ไข่ดาว', 10.00, 1),
            (NULL, 'พิเศษเพิ่มปริมาณ', 10.00, 1)
        ");
    }

    $stmt_ad = $conn->query("SELECT id, menu_id, name, price FROM menu_addons WHERE is_active = 1 ORDER BY price ASC, name ASC");
    $all_active_addons = $stmt_ad->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// คำนวณจำนวนสินค้าในตะกร้า
$cart_count = 0;
$dt_cart_items = [];
$dt_cart_total = 0;

if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) {
        $cart_count += (int)$qty;
    }

    $cart_food_ids = [];
    foreach (array_keys($_SESSION['cart']) as $k) {
        $f_id = (int)explode('_', (string)$k)[0];
        if ($f_id > 0) $cart_food_ids[$f_id] = $f_id;
    }

    if (!empty($cart_food_ids)) {
        $in_clause = implode(',', array_fill(0, count($cart_food_ids), '?'));
        $stmt_cart_foods = $conn->prepare("SELECT food_id, food_name, price, image, is_available FROM foods WHERE food_id IN ($in_clause)");
        $stmt_cart_foods->execute(array_values($cart_food_ids));
        $fetched_cart_foods = $stmt_cart_foods->fetchAll(PDO::FETCH_ASSOC);

        $food_lookup = [];
        foreach ($fetched_cart_foods as $cf) {
            $food_lookup[(int)$cf['food_id']] = $cf;
        }

        foreach ($_SESSION['cart'] as $item_key => $qty) {
            $fid_int = (int)explode('_', (string)$item_key)[0];
            $qty_int = (int)$qty;
            if (isset($food_lookup[$fid_int]) && $qty_int > 0) {
                $item = $food_lookup[$fid_int];
                $item['item_key'] = (string)$item_key;
                $item['qty'] = $qty_int;
                $is_on = ((int)($item['is_available'] ?? 0) === 1);
                $item['is_available'] = $is_on ? 1 : 0;
                
                // คำนวณ Addons
                $item_addons = [];
                $addon_sum = 0;
                if (!empty($_SESSION['cart_addons'][$item_key]['addon_ids'])) {
                    $ad_ids = $_SESSION['cart_addons'][$item_key]['addon_ids'];
                    if (is_array($ad_ids) && count($ad_ids) > 0) {
                        $q_marks = implode(',', array_fill(0, count($ad_ids), '?'));
                        $st_ad = $conn->prepare("SELECT id, name, price FROM menu_addons WHERE id IN ($q_marks) AND is_active = 1");
                        $st_ad->execute($ad_ids);
                        $item_addons = $st_ad->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($item_addons as $ad_row) {
                            $addon_sum += (float)$ad_row['price'];
                        }
                    }
                }
                $item['addons'] = $item_addons;
                $item['item_note'] = trim((string)($_SESSION['cart_addons'][$item_key]['note'] ?? ''));
                $item['effective_price'] = (float)$item['price'] + $addon_sum;
                $item['subtotal'] = $item['effective_price'] * $qty_int;
                if ($is_on) {
                    $dt_cart_total += $item['subtotal'];
                }
                $dt_cart_items[] = $item;
            }
        }
    }
}

// ดึง TOP 5 Tier List ลูกค้า VIP
try {
    $stmt_vip = $conn->query("
        SELECT
            o.user_id,
            COALESCE(u.fullname, o.customer_name, u.phone, 'นักสั่งไม่ระบุชื่อ') AS display_name,
            COUNT(DISTINCT o.order_id) AS total_orders,
            SUM(o.total_amount) AS total_spent
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.user_id
        WHERE o.status != 'cancelled'
        GROUP BY o.user_id, u.fullname, o.customer_name, u.phone
        ORDER BY total_spent DESC
        LIMIT 5
    ");
    $vip_customers = $stmt_vip->fetchAll(PDO::FETCH_ASSOC);
    $max_spent_idx = !empty($vip_customers) ? (float)$vip_customers[0]['total_spent'] : 0;
} catch (Exception $e) {
    error_log("index.php vip query error: " . $e->getMessage());
    $vip_customers = [];
    $max_spent_idx = 0;
}

// ดึงข้อมูลรีวิวสำหรับแสดงหน้าร้าน
try {
    $stmt_index_reviews = $conn->query("
        SELECT 
            r.rating,
            r.comment,
            r.created_at,
            COALESCE(u.fullname, o.customer_name, u.phone, 'ลูกค้า TwoFood') AS display_name
        FROM reviews r
        LEFT JOIN orders o ON r.order_id = o.order_id
        LEFT JOIN users u ON r.user_id = u.user_id
        ORDER BY r.review_id DESC
        LIMIT 6
    ");
    $recent_reviews = $stmt_index_reviews->fetchAll(PDO::FETCH_ASSOC);

    $stmt_avg_index = $conn->query("SELECT AVG(rating), COUNT(*) FROM reviews");
    $row_avg_idx = $stmt_avg_index->fetch(PDO::FETCH_NUM);
    $store_avg_rating = round((float)($row_avg_idx[0] ?? 5.0), 1);
    $store_review_count = (int)($row_avg_idx[1] ?? 0);
} catch (Exception $e) {
    $recent_reviews = [];
    $store_avg_rating = 5.0;
    $store_review_count = 0;
}

function getTierBadge(int $rank): array {
    return match(true) {
        $rank === 1  => ['class' => 'tier-sss', 'label' => '👑 SSS',  'av' => 'background:linear-gradient(135deg,#7c3aed,#a855f7)'],
        $rank === 2  => ['class' => 'tier-ss',  'label' => '💎 SS',   'av' => 'background:linear-gradient(135deg,#06b6d4,#38bdf8)'],
        $rank === 3  => ['class' => 'tier-s',   'label' => '🥇 S',    'av' => 'background:linear-gradient(135deg,#f59e0b,#fbbf24)'],
        $rank <= 5   => ['class' => 'tier-a',   'label' => '🥈 A',    'av' => 'background:linear-gradient(135deg,#94a3b8,#cbd5e1)'],
        default      => ['class' => 'tier-b',   'label' => '🥉 B',    'av' => 'background:linear-gradient(135deg,#b45309,#d97706)'],
    };
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="tf-logged-in" content="<?= isset($_SESSION['user_id']) ? '1' : '0' ?>">
    <meta name="tf-user-id" content="<?= (int)($_SESSION['user_id'] ?? 0) ?>">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title>TwoFood - สั่งอาหารออนไลน์ อร่อย สดใหม่ ส่งตรงถึงคุณ</title>
    
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <!-- Custom Style System -->
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('assets/css/style.css')); ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('assets/css/chat.css')); ?>">
    <style>
        /* ============================================================
           DESKTOP REDESIGN STYLES — min-width 768px (Purple Theme)
           ============================================================ */
        @media (min-width: 768px) {
            body {
                background-color: #f5f3ff;
                color: #1e1b4b;
                font-family: 'Prompt', sans-serif;
            }

            /* Top Desktop Header */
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

            /* 3 Column Main Layout */
            .dt-main-wrapper {
                display: grid;
                grid-template-columns: 220px 1fr 310px;
                gap: 20px;
                max-width: 1440px;
                margin: 20px auto;
                padding: 0 20px;
            }

            @media (max-width: 1199.98px) {
                .dt-main-wrapper {
                    grid-template-columns: 200px 1fr 280px;
                    gap: 16px;
                    padding: 0 12px;
                }
            }

            /* Left Sidebar */
            .dt-sidebar {
                background: #ffffff;
                border-radius: 20px;
                padding: 18px 12px;
                box-shadow: 0 4px 20px rgba(124, 58, 237, 0.06);
                height: fit-content;
                position: sticky;
                top: 80px;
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
            }
            .dt-nav-link:hover {
                background: #f3e8ff;
                color: #6b21a8;
            }
            .dt-nav-link.active {
                background: #f3e8ff;
                color: #6b21a8;
                font-weight: 700;
            }
            .dt-nav-link.active i {
                color: #7c3aed;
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
                margin-top: 10px;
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

            .dt-sidebar-promo {
                background: linear-gradient(135deg, #faf5ff 0%, #f3e8ff 100%);
                border: 1px dashed #c084fc;
                border-radius: 16px;
                padding: 14px 10px;
                margin-top: 18px;
                text-align: center;
            }

            /* Hero Banner Purple */
            .dt-hero-banner {
                background: linear-gradient(135deg, #3b0764 0%, #581c87 50%, #7e22ce 100%);
                border-radius: 22px;
                padding: 22px 30px;
                color: #ffffff;
                box-shadow: 0 8px 24px rgba(88, 28, 135, 0.2);
                position: relative;
                overflow: hidden;
                display: flex;
                align-items: center;
                justify-content: space-between;
            }
            .dt-hero-banner::after {
                content: '';
                position: absolute;
                right: -30px; bottom: -30px;
                width: 200px; height: 200px;
                background: radial-gradient(circle, rgba(251, 191, 36, 0.2) 0%, transparent 70%);
                pointer-events: none;
            }

            /* Category Bar */
            .dt-cat-bar {
                display: flex;
                align-items: center;
                gap: 8px;
                overflow-x: auto;
                padding: 6px 0 4px;
            }
            .dt-cat-btn {
                background: #ffffff;
                border: 1.5px solid #e9d5ff;
                border-radius: 999px;
                padding: 8px 18px;
                font-size: 0.88rem;
                font-weight: 600;
                color: #581c87;
                cursor: pointer;
                transition: all 0.2s ease;
                white-space: nowrap;
                display: inline-flex;
                align-items: center;
                gap: 6px;
            }
            .dt-cat-btn:hover {
                background: #f3e8ff;
                border-color: #c084fc;
                color: #6b21a8;
            }
            .dt-cat-btn.active {
                background: linear-gradient(135deg, #7c3aed 0%, #9333ea 100%);
                color: #ffffff;
                border-color: #7c3aed;
                box-shadow: 0 4px 14px rgba(124, 58, 237, 0.35);
            }

            /* Food Cards Purple */
            .dt-food-card {
                background: #ffffff;
                border-radius: 18px;
                border: 1px solid #f3e8ff;
                overflow: hidden;
                box-shadow: 0 4px 16px rgba(124, 58, 237, 0.05);
                transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
                display: flex;
                flex-direction: column;
                height: 100%;
            }
            .dt-food-card:hover {
                transform: translateY(-4px);
                box-shadow: 0 10px 24px rgba(124, 58, 237, 0.12);
                border-color: #c084fc;
            }
            .dt-food-img-wrap {
                position: relative;
                width: 100%;
                aspect-ratio: 4 / 3;
                overflow: hidden;
                background: #f3e8ff;
            }
            .dt-food-img-wrap img {
                width: 100%; height: 100%;
                object-fit: cover;
                object-position: center;
                transition: transform 0.4s ease;
            }
            .dt-food-card:hover .dt-food-img-wrap img {
                transform: scale(1.05);
            }
            .dt-price-tag {
                position: absolute;
                bottom: 8px; right: 8px;
                background: rgba(15, 23, 42, 0.88);
                backdrop-filter: blur(4px);
                color: #fbbf24;
                font-weight: 800;
                font-size: 0.9rem;
                padding: 3px 10px;
                border-radius: 999px;
            }
            .dt-add-cart-btn {
                background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
                color: #ffffff !important;
                border: none;
                border-radius: 999px;
                padding: 7px 14px;
                font-size: 0.82rem;
                font-weight: 700;
                width: 100%;
                text-align: center;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 5px;
                transition: all 0.2s ease;
                box-shadow: 0 3px 10px rgba(109, 40, 217, 0.2);
            }
            .dt-add-cart-btn:hover {
                background: linear-gradient(135deg, #6d28d9 0%, #5b21b6 100%);
                box-shadow: 0 5px 14px rgba(109, 40, 217, 0.3);
            }

            /* VIP Tier List Row */
            .dt-tier-card {
                background: #ffffff;
                border-radius: 16px;
                border: 1px solid #f3e8ff;
                padding: 16px 8px 12px;
                display: flex;
                flex-direction: column;
                align-items: center;
                text-align: center;
                position: relative;
                box-shadow: 0 4px 14px rgba(124, 58, 237, 0.05);
                transition: all 0.25s ease;
                height: 100%;
            }
            .dt-tier-card:hover {
                transform: translateY(-3px);
                box-shadow: 0 8px 20px rgba(124, 58, 237, 0.12);
            }
            .dt-tier-card.rank-1 {
                background: linear-gradient(145deg, #fffbeb 0%, #ffffff 100%);
                border: 2px solid #fde047;
                box-shadow: 0 6px 20px rgba(245, 158, 11, 0.18);
            }
            .dt-tier-card.rank-2 {
                background: linear-gradient(145deg, #f8fafc 0%, #ffffff 100%);
                border: 2px solid #cbd5e1;
            }
            .dt-tier-card.rank-3 {
                background: linear-gradient(145deg, #fff7ed 0%, #ffffff 100%);
                border: 2px solid #fdba74;
            }
            .dt-tier-badge {
                position: absolute;
                top: -10px;
                left: 50%;
                transform: translateX(-50%);
                font-size: 0.7rem;
                font-weight: 800;
                padding: 2px 10px;
                border-radius: 999px;
                color: #ffffff;
                box-shadow: 0 2px 6px rgba(0,0,0,0.15);
                white-space: nowrap;
                z-index: 2;
            }
            .rank-1 .dt-tier-badge { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); }
            .rank-2 .dt-tier-badge { background: linear-gradient(135deg, #64748b 0%, #475569 100%); }
            .rank-3 .dt-tier-badge { background: linear-gradient(135deg, #d97706 0%, #b45309 100%); }
            .rank-4 .dt-tier-badge, .rank-5 .dt-tier-badge { background: linear-gradient(135deg, #8b5cf6 0%, #7c3aed 100%); }

            .dt-tier-avatar {
                width: 44px; height: 44px;
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                font-weight: 800;
                font-size: 1.1rem;
                color: #ffffff;
                margin-top: 4px;
                margin-bottom: 6px;
                box-shadow: 0 3px 8px rgba(0,0,0,0.12);
                border: 2px solid #ffffff;
            }
            .rank-1 .dt-tier-avatar { background: linear-gradient(135deg, #f59e0b 0%, #fbbf24 100%); }
            .rank-2 .dt-tier-avatar { background: linear-gradient(135deg, #64748b 0%, #94a3b8 100%); }
            .rank-3 .dt-tier-avatar { background: linear-gradient(135deg, #d97706 0%, #f59e0b 100%); }
            .rank-4 .dt-tier-avatar, .rank-5 .dt-tier-avatar { background: linear-gradient(135deg, #7c3aed 0%, #a855f7 100%); }

            .dt-tier-name {
                font-size: 0.82rem;
                font-weight: 700;
                color: #1e1b4b;
                max-width: 100%;
                margin-bottom: 2px;
            }
            .dt-tier-spent {
                font-size: 0.8rem;
                font-weight: 800;
                color: #7c3aed;
            }
            .dt-tier-orders {
                font-size: 0.7rem;
                color: #64748b;
                font-weight: 600;
            }

            /* Right Sidebar Cart */
            .dt-cart-sidebar {
                background: #ffffff;
                border-radius: 20px;
                padding: 18px;
                box-shadow: 0 4px 20px rgba(124, 58, 237, 0.06);
                height: fit-content;
            }
            .dt-cart-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding-bottom: 12px;
                border-bottom: 1.5px solid #f3e8ff;
                margin-bottom: 14px;
            }
            .dt-cart-item {
                display: flex;
                align-items: center;
                gap: 10px;
                padding: 10px 0;
                border-bottom: 1px dashed #f1f5f9;
            }
            .dt-cart-item img {
                width: 44px; height: 44px;
                border-radius: 10px;
                object-fit: cover;
            }
            .dt-qty-btn {
                width: 22px; height: 22px;
                border-radius: 6px;
                border: 1px solid #e2e8f0;
                background: #f8fafc;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 0.75rem;
                font-weight: 700;
                color: #475569;
                text-decoration: none;
            }
            .dt-qty-btn:hover {
                background: #f3e8ff;
                color: #7c3aed;
                border-color: #c084fc;
            }
            .dt-checkout-btn {
                background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
                color: #ffffff !important;
                border: none;
                border-radius: 14px;
                padding: 12px;
                font-size: 0.95rem;
                font-weight: 700;
                width: 100%;
                text-align: center;
                text-decoration: none;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                box-shadow: 0 4px 16px rgba(124, 58, 237, 0.3);
                transition: all 0.2s ease;
            }
            .dt-checkout-btn:hover {
                background: linear-gradient(135deg, #6d28d9 0%, #5b21b6 100%);
                transform: translateY(-1px);
                box-shadow: 0 6px 20px rgba(124, 58, 237, 0.4);
            }
        }

        /* ===== MICRO LEADERBOARD DESIGN ===== */
        .micro-leaderboard-card {
            background: linear-gradient(135deg, #3b0764 0%, #581c87 100%);
            border-radius: 18px;
            padding: 16px 20px;
            color: #fff;
            box-shadow: 0 6px 20px rgba(88,28,135,0.15);
            margin-top: 24px;
        }
        .micro-rank-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: rgba(255,255,255,0.06);
            border: 1px solid rgba(255,255,255,0.08);
            border-radius: 10px;
            padding: 6px 12px;
            transition: background .2s;
        }
        .micro-rank-row:hover {
            background: rgba(255,255,255,0.12);
        }
        .micro-avatar {
            width: 24px; height: 24px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-weight: 800; font-size: .7rem; color: #fff;
            flex-shrink: 0;
        }

        /* ===== MOBILE ONLY APP-STYLE STYLING ===== */
        @media (max-width: 767.98px) {
            body {
                background-color: #f8fafc;
                padding-bottom: 75px;
            }
        }

        .mobile-header-purple {
            background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 50%, #7c3aed 100%);
            color: #ffffff;
            padding: 12px 16px;
            position: sticky;
            top: 0;
            z-index: 1040;
            box-shadow: 0 4px 18px rgba(109, 40, 217, 0.3);
        }

        .mobile-cat-scroll {
            display: flex;
            align-items: center;
            gap: 8px;
            overflow-x: auto;
            white-space: nowrap;
            padding: 10px 16px;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: none;
            -ms-overflow-style: none;
        }
        .mobile-cat-scroll::-webkit-scrollbar {
            display: none;
        }

        .mobile-cat-pill {
            background: #ffffff;
            border: 1.5px solid #e9d5ff;
            border-radius: 999px;
            padding: 7px 16px;
            font-size: 0.82rem;
            font-weight: 600;
            color: #581c87;
            white-space: nowrap;
            flex-shrink: 0;
            transition: all 0.2s ease;
            cursor: pointer;
        }
        .mobile-cat-pill.active {
            background: linear-gradient(135deg, #7c3aed, #9333ea);
            color: #ffffff;
            border-color: #7c3aed;
            box-shadow: 0 4px 12px rgba(124, 58, 237, 0.35);
        }

        .mobile-food-card {
            background: #ffffff;
            border-radius: 18px;
            overflow: hidden;
            border: 1px solid #f1f5f9;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.04);
            display: flex;
            flex-direction: column;
            height: 100%;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .mobile-food-card:active {
            transform: scale(0.98);
        }

        .mobile-food-img-wrap {
            position: relative;
            width: 100%;
            aspect-ratio: 4 / 3;
            overflow: hidden;
            background: #f1f5f9;
        }
        .mobile-food-img-wrap img {
            width: 100%; height: 100%;
            object-fit: cover;
            object-position: center;
            display: block;
        }

        .mobile-price-badge {
            position: absolute;
            bottom: 6px; right: 6px;
            background: rgba(15, 23, 42, 0.85);
            backdrop-filter: blur(4px);
            color: #ffffff;
            font-weight: 800;
            font-size: 0.78rem;
            padding: 2px 8px;
            border-radius: 999px;
            font-family: monospace;
        }

        .mobile-cat-tag {
            position: absolute;
            top: 6px; left: 6px;
            background: rgba(255, 255, 255, 0.95);
            color: #581c87;
            font-weight: 700;
            font-size: 0.65rem;
            padding: 2px 8px;
            border-radius: 999px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.12);
        }

        .mobile-food-body {
            padding: 10px;
            display: flex;
            flex-direction: column;
            flex-grow: 1;
        }

        .mobile-food-title {
            font-weight: 700;
            font-size: 0.88rem;
            color: #1e293b;
            margin-bottom: 4px;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            line-height: 1.25;
        }

        .mobile-add-btn {
            background: linear-gradient(135deg, #7c3aed, #6d28d9);
            color: #ffffff !important;
            border: none;
            border-radius: 999px;
            padding: 7px 10px;
            font-size: 0.78rem;
            font-weight: 700;
            width: 100%;
            text-align: center;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
            margin-top: auto;
            box-shadow: 0 3px 10px rgba(109, 40, 217, 0.25);
        }

        .mobile-bottom-nav {
            position: fixed;
            bottom: 0; left: 0; right: 0;
            height: 62px;
            background: #ffffff;
            border-top: 1px solid #f1f5f9;
            box-shadow: 0 -4px 20px rgba(0, 0, 0, 0.08);
            display: flex;
            align-items: center;
            justify-content: space-around;
            z-index: 1050;
            padding: 0 6px;
        }

        .mobile-nav-item {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            color: #64748b;
            text-decoration: none;
            font-size: 0.68rem;
            font-weight: 600;
            position: relative;
            flex: 1;
            padding: 4px 0;
            transition: color 0.15s ease;
        }
        .mobile-nav-item i {
            font-size: 1.25rem;
            margin-bottom: 1px;
        }
        .mobile-nav-item.active {
            color: #7c3aed;
            font-weight: 700;
        }

        .mobile-nav-badge {
            position: absolute;
            top: 2px;
            right: 20%;
            background: #ef4444;
            color: #ffffff;
            font-size: 0.62rem;
            font-weight: 800;
            min-width: 17px;
            height: 17px;
            border-radius: 999px;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 0 4px;
            box-shadow: 0 2px 6px rgba(239, 68, 68, 0.4);
        }
    </style>
</head>
<body>

    <!-- ==================== DESKTOP REDESIGN VIEW (Screens >= 768px) ==================== -->
    <div class="d-none d-md-block">
        <!-- 1. Header Desktop (Purple Theme) -->
        <header class="dt-header">
            <div class="d-flex align-items-center justify-content-between max-w-1440 mx-auto">
                <!-- Left: Logo -->
                <a href="index.php" class="dt-header-logo">
                    <span style="font-size: 1.8rem; color: #fbbf24;">🍔</span>
                    <span>Two<span class="logo-gold">Food</span></span>
                </a>

                <!-- Center: Live Search Box -->
                <div class="dt-search-box mx-auto">
                    <i class="bi bi-search me-2 fs-6"></i>
                    <input type="text" id="foodSearchInput" placeholder="ค้นหาอาหาร..." onkeyup="filterFoods()">
                </div>

                <!-- Right: Notification Bell, Cart, Profile -->
                <div class="d-flex align-items-center gap-3">
                    <?php if (isset($_SESSION['user_id'])): ?>
                        <!-- Notification Bell Dropdown -->
                        <div class="position-relative" id="notif-bell-wrap">
                            <button id="notif-bell-btn" onclick="toggleNotifCenter()" title="การแจ้งเตือน" class="dt-header-btn position-relative border-0" style="padding: 8px 12px;">
                                <i class="bi bi-bell-fill fs-5"></i>
                                <span id="notif-unread-dot" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.62rem;min-width:16px;display:none;">0</span>
                            </button>
                            <!-- Notification Center Dropdown -->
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

                    <!-- Profile Dropdown -->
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
                                <li><a class="dropdown-item py-2" href="my_orders.php"><i class="bi bi-receipt me-2 text-purple"></i> ประวัติการสั่งซื้อ</a></li>
                                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                                    <li><a class="dropdown-item py-2 text-purple fw-semibold" href="admin_orders.php"><i class="bi bi-receipt-cutoff me-2"></i> ระบบออเดอร์ห้องครัว</a></li>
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

        <!-- 2. Desktop 3-Column Main Content Layout -->
        <div class="dt-main-wrapper">
            <!-- LEFT COLUMN: Sidebar Navigation -->
            <aside class="dt-sidebar">
                <ul class="dt-nav-list">
                    <li>
                        <a href="index.php" class="dt-nav-link active">
                            <i class="bi bi-house-door-fill"></i>
                            <span>หน้าหลัก</span>
                        </a>
                    </li>
                    <li>
                        <a href="#foodGridSection" class="dt-nav-link" onclick="filterCategory('all', null)">
                            <i class="bi bi-cup-hot-fill"></i>
                            <span>เมนูอาหาร</span>
                        </a>
                    </li>
                    <li>
                        <a href="my_orders.php" class="dt-nav-link">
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
                <button class="dt-sidebar-random-btn" onclick="startRandomSpinner()">
                    <i class="bi bi-dice-5-fill fs-5"></i>
                    <span>🎲 สุ่มอาหาร</span>
                </button>

                <!-- Sidebar Promo Widget -->
                <div class="dt-sidebar-promo">
                    <div class="fs-2 mb-1">👩‍🍳</div>
                    <div class="fw-bold text-purple-900 small mb-1">สั่งง่าย ได้ไว</div>
                    <div class="text-muted" style="font-size: 0.75rem;">อร่อยทุกเมนู ที่ TwoFood</div>
                </div>
            </aside>

            <!-- CENTER COLUMN: Main Banner, Categories, Food Cards, Popular Menu -->
            <main>
                <!-- Hero Banner -->
                <div class="alert alert-danger border-0 rounded-4 shadow-sm align-items-center gap-3 mb-3 p-3 tf-rt-store-closed-banner" style="display:<?= $is_store_open ? 'none' : 'flex' ?>; background:#fef2f2; border:1.5px solid #fecaca !important; color:#991b1b;">
                    <i class="bi bi-shop-window fs-3 text-danger"></i>
                    <div>
                        <div class="fw-bold">🔴 ขณะนี้ร้านปิดให้บริการชั่วคราว</div>
                        <div class="small tf-rt-store-closed-msg"><?= htmlspecialchars($store_close_msg); ?></div>
                    </div>
                </div>
                <div class="alert alert-success border-0 rounded-4 shadow-sm align-items-center gap-3 mb-3 p-3 tf-rt-store-open-banner" style="display:none; background:#ecfdf5; border:1.5px solid #a7f3d0 !important; color:#065f46;">
                    <i class="bi bi-shop fs-3 text-success"></i>
                    <div>
                        <div class="fw-bold">🟢 ร้านเปิดให้บริการแล้ว</div>
                        <div class="small">สามารถเลือกเมนูและสั่งอาหารได้ตามปกติครับ</div>
                    </div>
                </div>
                <div class="dt-hero-banner mb-4">
                    <div style="max-width: 65%;">
                        <div class="badge bg-warning text-dark fw-bold px-3 py-1 rounded-pill mb-2" style="font-size: 0.78rem;">
                            ✨ อร่อยง่ายๆ แค่ปลายนิ้ว
                        </div>
                        <h2 class="fw-extrabold mb-2" style="font-weight: 800; font-size: 1.65rem; line-height: 1.25;">
                            สั่งอาหาร กับ TWOFOOD
                        </h2>
                        <div class="d-flex align-items-center gap-3 mt-2 flex-wrap" style="font-size: 0.8rem; color: rgba(255,255,255,0.9);">
                            <span><i class="bi bi-shield-check text-warning me-1"></i> เมนูหลากหลาย</span>
                            <span><i class="bi bi-coin text-warning me-1"></i> ราคาย่อมเยา</span>
                        </div>
                    </div>
                    <div class="text-center position-relative" style="z-index: 2;">
                        <img src="https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=300&auto=format&fit=crop" 
                             alt="TwoFood Special" class="rounded-4 shadow-lg" style="width: 120px; height: 120px; object-fit: cover; border: 3px solid rgba(255,255,255,0.3);">
                    </div>
                </div>

                <!-- Category Pills (Rounded) -->
                <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2" id="foodGridSection">
                    <div class="dt-cat-bar">
                        <button class="dt-cat-btn active" data-cat="all" onclick="filterCategory('all', this)">🍴 ทั้งหมด</button>
                        <button class="dt-cat-btn" data-cat="main" onclick="filterCategory('main', this)">🍳 อาหารตามสั่ง</button>
                        <button class="dt-cat-btn" data-cat="noodle" onclick="filterCategory('noodle', this)">🍜 ก๋วยเตี๋ยว</button>
                        <button class="dt-cat-btn" data-cat="set" onclick="filterCategory('set', this)">🎁 เซ็ตสุดคุ้ม</button>
                        <button class="dt-cat-btn" data-cat="snack" onclick="filterCategory('snack', this)">🍟 ทานเล่น</button>
                        <button class="dt-cat-btn" data-cat="drink" onclick="filterCategory('drink', this)">🥤 เครื่องดื่ม</button>
                        <button class="dt-cat-btn" data-cat="dessert" onclick="filterCategory('dessert', this)">🍰 ของหวาน</button>
                    </div>
                </div>

                <!-- Food Cards List Header -->
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h5 class="fw-bold m-0 text-dark d-flex align-items-center gap-2" style="font-size: 1.1rem;">
                        <i class="bi bi-shop text-purple"></i>
                        <span>เมนูอาหารทั้งหมด</span>
                    </h5>
                    <small class="text-muted">เลือกเมนูที่ชอบ แล้วสั่งได้เลย!</small>
                </div>

                <!-- Food Grid (3 Columns on Desktop) -->
                <div class="row g-3 mb-4" id="desktopFoodGrid">
                    <?php if (count($foods) > 0): ?>
                        <?php 
                        $cat_labels = [
                            'main'    => '🍳 อาหารตามสั่ง',
                            'noodle'  => '🍜 ก๋วยเตี๋ยว',
                            'drink'   => '🥤 เครื่องดื่ม',
                            'dessert' => '🍰 ของหวาน',
                            'snack'   => '🍟 ทานเล่น',
                            'set'     => '🎁 เซ็ตสุดคุ้ม',
                        ];
                        foreach ($foods as $food): 
                            $cat_code = $food['category'] ?? 'main';
                            $cat_title = $cat_labels[$cat_code] ?? '🍴 เมนูทั่วไป';
                            $has_discount = !empty($food['original_price']) && (float)$food['original_price'] > (float)$food['price'];
                            $food_img_src = htmlspecialchars(get_food_image_url($food['image'] ?? ''));
                        ?>
                            <div class="col-12 col-sm-6 col-lg-4 food-item-card" data-food-id="<?= (int)$food['food_id']; ?>" data-name="<?= mb_strtolower(htmlspecialchars($food['food_name']), 'UTF-8'); ?>" data-category="<?= htmlspecialchars($cat_code); ?>">
                                <div class="dt-food-card">
                                    <div class="dt-food-img-wrap">
                                        <img src="<?= $food_img_src; ?>" 
                                             alt="<?= htmlspecialchars($food['food_name']); ?>"
                                             onerror="this.onerror=null; this.src='<?= htmlspecialchars(FOOD_IMAGE_PLACEHOLDER); ?>';">
                                        
                                        <?php if ($has_discount): 
                                            $disc_val = (float)$food['original_price'] - (float)$food['price'];
                                            $disc_pct = round(($disc_val / (float)$food['original_price']) * 100);
                                        ?>
                                            <span class="badge bg-danger text-white position-absolute top-0 end-0 m-2 shadow-sm fw-bold px-2 py-1 rounded-pill" style="font-size:0.68rem;z-index:2;">
                                                🔥 ลด <?= $disc_pct ?>%
                                            </span>
                                        <?php else: ?>
                                            <span class="badge text-white position-absolute top-0 end-0 m-2 shadow-sm fw-bold px-2 py-1 rounded-pill" style="font-size:0.68rem;z-index:2;background:#7c3aed;">
                                                💜 ใหม่
                                            </span>
                                        <?php endif; ?>

                                        <div class="dt-price-tag">
                                            <?= number_format($food['price'], 2); ?> ฿
                                        </div>
                                    </div>

                                    <div class="p-3 d-flex flex-column flex-grow-1">
                                        <h6 class="fw-bold text-dark mb-1 text-truncate" style="font-size: 0.92rem;"><?= htmlspecialchars($food['food_name']); ?></h6>
                                        <p class="text-muted small mb-2 text-truncate-2" style="font-size: 0.78rem; height: 32px; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; margin-bottom: 6px;">
                                            <?= htmlspecialchars(!empty($food['description']) ? $food['description'] : 'อาหารอร่อย สดใหม่ ทำสดๆ ร้อนๆ ทุกวัน'); ?>
                                        </p>

                                        <div class="d-flex align-items-center justify-content-between mb-2" style="font-size: 0.78rem;">
                                            <span class="text-warning fw-bold"><i class="bi bi-star-fill me-1"></i>4.8</span>
                                            <?php if ($has_discount): ?>
                                                <span class="text-muted text-decoration-line-through"><?= number_format($food['original_price'], 2); ?> ฿</span>
                                            <?php endif; ?>
                                        </div>

                                        <button type="button"
                                                class="dt-add-cart-btn mt-auto tf-rt-order-btn"
                                                data-food-id="<?= (int)$food['food_id']; ?>"
                                                data-food-name="<?= htmlspecialchars($food['food_name'], ENT_QUOTES); ?>"
                                                data-food-price="<?= (float)$food['price']; ?>"
                                                onclick="handleOrderButtonClick(this)"
                                                <?= !$is_store_open ? 'disabled style="background:#cbd5e1; color:#64748b; cursor:not-allowed;"' : '' ?>>
                                            <?php if ($is_store_open): ?>
                                                <i class="bi bi-cart-plus-fill"></i> เพิ่มลงตะกร้า
                                            <?php else: ?>
                                                <i class="bi bi-lock-fill"></i> ร้านปิดชั่วคราว
                                            <?php endif; ?>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="col-12 text-center py-5">
                            <div class="p-4 bg-white rounded-4 shadow-sm">
                                <i class="bi bi-emoji-frown fs-1 text-muted"></i>
                                <p class="text-muted fs-6 mt-2">ขณะนี้ยังไม่มีเมนูอาหารเปิดขาย</p>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- VIP Tier List Section (Top Spenders) -->
                <div class="mb-4">
                    <div class="d-flex align-items-center justify-content-between mb-3">
                        <h6 class="fw-bold m-0 text-dark d-flex align-items-center gap-2" style="font-size: 1.05rem;">
                            <i class="bi bi-trophy-fill text-warning fs-5"></i>
                            <span>👑 เทียร์ลิสคนซื้อเยอะที่สุด</span>
                        </h6>
                        <a href="leaderboard.php" class="text-purple text-decoration-none small fw-bold d-flex align-items-center gap-1" style="color:#7c3aed;">
                            ดูลีดเดอร์บอร์ด <i class="bi bi-chevron-right"></i>
                        </a>
                    </div>

                    <?php if (!empty($vip_customers)): ?>
                    <div class="row row-cols-2 row-cols-sm-3 row-cols-md-5 g-2">
                        <?php 
                        $tier_badges = [
                            1 => ['label' => '👑 S+ Tier', 'class' => 'rank-1'],
                            2 => ['label' => '🥈 S Tier', 'class' => 'rank-2'],
                            3 => ['label' => '🥉 A Tier', 'class' => 'rank-3'],
                            4 => ['label' => '⭐ B Tier', 'class' => 'rank-4'],
                            5 => ['label' => '⭐ B Tier', 'class' => 'rank-5'],
                        ];
                        $rank_counter = 1;
                        foreach ($vip_customers as $cust): 
                            $badge_info = $tier_badges[$rank_counter] ?? ['label' => '⭐ VIP', 'class' => 'rank-5'];
                            $name_str = trim($cust['display_name'] ?? 'U');
                            $initial = mb_strtoupper(mb_substr($name_str, 0, 1, 'UTF-8'), 'UTF-8');
                        ?>
                            <div class="col">
                                <div class="dt-tier-card <?= $badge_info['class']; ?>">
                                    <div class="dt-tier-badge">
                                        <?= $badge_info['label']; ?>
                                    </div>
                                    <div class="dt-tier-avatar">
                                        <?= htmlspecialchars($initial); ?>
                                    </div>
                                    <div class="dt-tier-name text-truncate w-100" title="<?= htmlspecialchars($cust['display_name']); ?>">
                                        <?= htmlspecialchars($cust['display_name']); ?>
                                    </div>
                                    <div class="dt-tier-spent">
                                        <?= number_format($cust['total_spent']); ?> ฿
                                    </div>
                                    <div class="dt-tier-orders">
                                        <?= $cust['total_orders']; ?> ออเดอร์
                                    </div>
                                </div>
                            </div>
                        <?php 
                            $rank_counter++;
                        endforeach; 
                        ?>
                    </div>
                    <?php else: ?>
                    <div class="bg-white rounded-4 p-4 text-center text-muted border shadow-sm">
                        <i class="bi bi-trophy fs-2 d-block mb-2 text-warning opacity-75"></i>
                        <div class="fw-semibold">ยังไม่มีข้อมูลอันดับลูกค้าในระบบ</div>
                        <small>เมื่อมีออเดอร์เข้ามา อันดับลูกค้าจะแสดงที่นี่อัตโนมัติ</small>
                    </div>
                    <?php endif; ?>
                </div>
            </main>

            <!-- RIGHT COLUMN: Sticky Cart Sidebar & Promo Card -->
            <aside style="position: sticky; top: 80px; height: fit-content; align-self: start;">
                <!-- Cart Widget -->
                <div class="dt-cart-sidebar mb-3">
                    <div class="dt-cart-header">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-cart-fill text-purple fs-5" style="color:#7c3aed;"></i>
                            <h6 class="fw-bold m-0 text-dark">ตะกร้าสินค้า</h6>
                        </div>
                        <span id="dtCartItemCountBadge" class="badge rounded-pill fw-bold px-2 py-1" style="background:#f3e8ff;color:#7c3aed;font-size:0.75rem;">
                            <?= count($dt_cart_items); ?> รายการ
                        </span>
                    </div>

                    <div class="dt-cart-body" id="dtCartBody" style="max-height: 280px; overflow-y: auto;">
                        <?php if (empty($dt_cart_items)): ?>
                            <div class="text-center py-4 text-muted small">
                                <i class="bi bi-cart-x fs-2 d-block mb-1 text-purple-300" style="color:#c084fc;"></i>
                                ยังไม่มีสินค้าในตะกร้า
                            </div>
                        <?php else: ?>
                            <?php foreach ($dt_cart_items as $citem): 
                                $c_avail = ((int)($citem['is_available'] ?? 1) === 1);
                            ?>
                                <div class="dt-cart-item <?= !$c_avail ? 'border border-danger-subtle bg-danger-subtle bg-opacity-25' : ''; ?>">
                                    <img src="<?= htmlspecialchars(get_food_image_url($citem['image'] ?? '')); ?>" alt="<?= htmlspecialchars($citem['food_name']); ?>" onerror="this.onerror=null;this.src='<?= htmlspecialchars(FOOD_IMAGE_PLACEHOLDER); ?>';" <?= !$c_avail ? 'style="filter:grayscale(80%);"' : ''; ?>>
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="fw-bold text-dark text-truncate" style="font-size: 0.82rem;">
                                            <?= htmlspecialchars($citem['food_name']); ?>
                                            <?php if (!$c_avail): ?>
                                                <span class="badge bg-danger rounded-pill ms-1" style="font-size:0.6rem;">ปิดขาย</span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($citem['addons'])): ?>
                                            <div class="text-muted" style="font-size:0.68rem; line-height:1.2;">
                                                + <?= htmlspecialchars(implode(', ', array_map(function($a){ return $a['name']; }, $citem['addons']))) ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($citem['item_note'])): ?>
                                            <div class="text-purple" style="font-size:0.68rem; line-height:1.2; color:#7c3aed;">
                                                <i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($citem['item_note']) ?>
                                            </div>
                                        <?php endif; ?>
                                        <div class="text-purple fw-bold <?= !$c_avail ? 'text-decoration-line-through text-muted' : ''; ?>" style="font-size: 0.78rem; color: #7c3aed;"><?= number_format($citem['effective_price'] ?? $citem['price'], 2); ?> ฿</div>
                                    </div>
                                    <div class="d-flex align-items-center gap-1">
                                        <?php if ($c_avail): ?>
                                            <button type="button" onclick="updateCartItemAjax('<?= htmlspecialchars($citem['item_key'] ?? $citem['food_id']); ?>', 'minus')" class="dt-qty-btn border-0" style="cursor:pointer;">-</button>
                                            <span class="fw-bold px-1" style="font-size: 0.8rem;"><?= $citem['qty']; ?></span>
                                            <button type="button" onclick="updateCartItemAjax('<?= htmlspecialchars($citem['item_key'] ?? $citem['food_id']); ?>', 'plus')" class="dt-qty-btn border-0" style="cursor:pointer;">+</button>
                                        <?php else: ?>
                                            <span class="text-muted fw-bold px-1" style="font-size: 0.78rem;">x<?= $citem['qty']; ?></span>
                                        <?php endif; ?>
                                        <button type="button" onclick="updateCartItemAjax('<?= htmlspecialchars($citem['item_key'] ?? $citem['food_id']); ?>', 'delete')" class="text-danger ms-1 bg-transparent border-0 p-0" style="font-size: 0.85rem; cursor:pointer;" title="ลบรายการนี้"><i class="bi bi-trash"></i></button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <div class="pt-3 mt-2 border-top">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <span class="fw-bold text-muted small">ราคารวม</span>
                            <span id="dtCartTotalPrice" class="fw-extrabold text-purple fs-5" style="font-weight: 800; color: #7c3aed;"><?= number_format($dt_cart_total, 2); ?> ฿</span>
                        </div>

                        <a href="<?= $is_store_open ? 'cart.php' : 'javascript:void(0);' ?>" class="dt-checkout-btn tf-rt-sidebar-checkout-btn <?= !$is_store_open ? 'btn-disabled' : '' ?>" <?= !$is_store_open ? 'style="background:#cbd5e1; color:#64748b; cursor:not-allowed; pointer-events:none;"' : '' ?>>
                            <?php if ($is_store_open): ?>
                                <i class="bi bi-cart-check-fill me-1"></i>
                                <span>สั่งซื้อเลย →</span>
                            <?php else: ?>
                                <i class="bi bi-lock-fill me-1"></i>
                                <span>ร้านปิดชั่วคราว</span>
                            <?php endif; ?>
                        </a>
                    </div>
                </div>

                <!-- Promo Recommendation Card -->
                <div class="card border-0 rounded-4 p-3 text-white overflow-hidden position-relative shadow-sm" style="background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);">
                    <div class="badge bg-warning text-dark fw-bold rounded-pill px-2 py-1 mb-2" style="font-size: 0.68rem; width: fit-content;">
                        เมนูแนะนำสำหรับวันนี้
                    </div>
                    <h6 class="fw-bold mb-1">อร่อย คุ้มค่า ต้องลอง!</h6>
                    <p class="small text-white-50 mb-2" style="font-size: 0.75rem;">คัดสรรวัตถุดิบสดใหม่ ปรุงร้อนพร้อมเสิร์ฟ</p>
                    <div class="text-end">
                        <img src="https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=300&auto=format&fit=crop" class="rounded-3 shadow" style="width: 80px; height: 60px; object-fit: cover;">
                    </div>
                </div>
            </aside>
        </div>

        <!-- Footer Desktop -->
        <footer class="py-4 text-center mt-5" style="background:#3b0764;color:#fff;">
            <div class="container">
                <div class="mb-2">
                    <span class="fw-bold fs-4 text-white">🍔 TwoFood</span>
                </div>
                <p class="small text-white-50 mb-2">บริการสั่งอาหารออนไลน์ สะดวก รวดเร็ว อร่อยถูกใจทุกมื้อ</p>
                <small class="text-white-50">&copy; <?= date('Y'); ?> TwoFood. All rights reserved.</small>
            </div>
        </footer>
    </div>

    <!-- ==================== MOBILE APP VIEW (Screens < 768px) UNTOUCHED 100% ==================== -->
    <div class="d-block d-md-none">
        <!-- 1. Mobile Header (Purple Theme) -->
        <header class="mobile-header-purple d-flex align-items-center justify-content-between">
            <a href="index.php" class="text-white text-decoration-none d-flex align-items-center gap-2">
                <span class="fs-3">🍔</span>
                <span class="fw-bold fs-4" style="letter-spacing: -0.5px;">Two<span class="text-warning">Food</span></span>
            </a>
            
            <div class="d-flex align-items-center gap-2">
                <!-- Random Food Button -->
                <button class="btn btn-warning btn-sm rounded-pill fw-bold text-dark px-2 py-1 d-flex align-items-center gap-1" onclick="startRandomSpinner()" style="font-size: 0.75rem;">
                    <i class="bi bi-dice-5-fill"></i> สุ่ม
                </button>

                <?php if (isset($_SESSION['user_id'])): ?>
                    <!-- Chat with Shop -->
                    <button type="button" class="btn p-2 border-0 bg-transparent text-white position-relative" onclick="openGeneralChat()" title="แชทกับร้านค้า">
                        <i class="bi bi-chat-dots-fill fs-5"></i>
                        <span class="chat-unread-dot general-chat-unread-badge position-absolute top-0 end-0" style="display:none; font-size:0.6rem;"></span>
                    </button>
                    <!-- Notification Bell / Orders -->
                    <a href="my_orders.php" class="text-white position-relative p-2 text-decoration-none" title="ติดตามออเดอร์">
                        <i class="bi bi-bell-fill fs-5"></i>
                    </a>
                    <!-- Profile Avatar -->
                    <a href="profile.php" class="text-decoration-none" title="โปรไฟล์">
                        <div class="bg-warning text-dark fw-bold rounded-circle d-flex align-items-center justify-content-center shadow-sm overflow-hidden" style="width: 32px; height: 32px; font-size: 0.85rem;">
                            <?php if (!empty($_SESSION['profile_image'])): ?>
                                <img src="view_profile_img.php?user_id=<?= (int)$_SESSION['user_id']; ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;" onerror="this.style.display='none';">
                            <?php else: ?>
                                <?= mb_substr($_SESSION['fullname'] ?? 'U', 0, 1, 'UTF-8'); ?>
                            <?php endif; ?>
                        </div>
                    </a>
                <?php else: ?>
                    <a href="login.php" class="btn btn-light btn-sm rounded-pill fw-bold px-3 py-1" style="font-size: 0.78rem; color: #581c87;">
                        เข้าสู่ระบบ
                    </a>
                <?php endif; ?>
            </div>
        </header>

        <!-- Mobile Hero & Search Card -->
        <div class="p-3">
            <div class="alert alert-danger border-0 rounded-4 shadow-sm align-items-center gap-2 mb-2 p-2.5 tf-rt-store-closed-banner" style="display:<?= $is_store_open ? 'none' : 'flex' ?>; background:#fef2f2; border:1.5px solid #fecaca !important; color:#991b1b; font-size:0.82rem;">
                <i class="bi bi-shop-window fs-5 text-danger flex-shrink-0"></i>
                <div>
                    <div class="fw-bold">🔴 ขณะนี้ร้านปิดให้บริการชั่วคราว</div>
                    <div class="small tf-rt-store-closed-msg"><?= htmlspecialchars($store_close_msg); ?></div>
                </div>
            </div>
            <div class="alert alert-success border-0 rounded-4 shadow-sm align-items-center gap-2 mb-2 p-2.5 tf-rt-store-open-banner" style="display:none; background:#ecfdf5; border:1.5px solid #a7f3d0 !important; color:#065f46; font-size:0.82rem;">
                <i class="bi bi-shop fs-5 text-success flex-shrink-0"></i>
                <div>
                    <div class="fw-bold">🟢 ร้านเปิดให้บริการแล้ว</div>
                    <div class="small">สามารถสั่งอาหารได้ตามปกติครับ</div>
                </div>
            </div>
            <div class="card border-0 rounded-4 shadow-sm p-3 text-white" style="background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 50%, #7c3aed 100%);">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="badge bg-warning text-dark fw-bold rounded-pill px-2 py-1" style="font-size: 0.7rem;">🔥 พร้อมเสิร์ฟสดใหม่</span>
                    <small class="text-white-50" style="font-size: 0.72rem;">สั่งง่ายผ่านมือถือ</small>
                </div>
                <h5 class="fw-bold mb-1">อร่อยทันใจ สั่งได้ทุกเมนู</h5>
                <p class="small text-white-50 mb-3" style="font-size: 0.78rem;">คัดสรรวัตถุดิบสดใหม่ ส่งตรงถึงมือคุณ</p>

                <!-- Mobile Live Search -->
                <div class="input-group bg-white rounded-pill overflow-hidden p-1 shadow-sm">
                    <span class="input-group-text bg-transparent border-0 text-muted ps-3"><i class="bi bi-search"></i></span>
                    <input type="text" id="mobileFoodSearchInput" class="form-control bg-transparent border-0 shadow-none text-dark fs-6" placeholder="ค้นหาเมนูอาหาร..." onkeyup="filterFoods()">
                </div>
            </div>
        </div>

        <!-- 2. Mobile Category Pills (Horizontal Scroll overflow-x: auto) -->
        <div class="mobile-cat-scroll" id="mobileCatScroll">
            <button class="mobile-cat-pill active" data-cat="all" onclick="filterCategory('all', this)">🍽️ ทั้งหมด</button>
            <button class="mobile-cat-pill" data-cat="main" onclick="filterCategory('main', this)">🍳 อาหารตามสั่ง</button>
            <button class="mobile-cat-pill" data-cat="noodle" onclick="filterCategory('noodle', this)">🍜 ก๋วยเตี๋ยว</button>
            <button class="mobile-cat-pill" data-cat="set" onclick="filterCategory('set', this)">🎁 เซ็ตสุดคุ้ม</button>
            <button class="mobile-cat-pill" data-cat="snack" onclick="filterCategory('snack', this)">🍟 ทานเล่น</button>
            <button class="mobile-cat-pill" data-cat="drink" onclick="filterCategory('drink', this)">🥤 เครื่องดื่ม</button>
            <button class="mobile-cat-pill" data-cat="dessert" onclick="filterCategory('dessert', this)">🧁 ของหวาน</button>
        </div>

        <!-- 3. Food Grid (2 Columns col-6) -->
        <div class="p-3" id="mobileFoodGridSection">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h6 class="fw-bold m-0 text-dark border-start border-3 ps-2" style="border-color: #7c3aed !important;">รายการอาหารแนะนำ</h6>
                <small class="text-muted" style="font-size: 0.75rem;"><?= count($foods); ?> รายการ</small>
            </div>

            <div class="row g-2 g-sm-3" id="mobileFoodGrid">
                <?php if (count($foods) > 0): ?>
                    <?php 
                    if (!isset($cat_labels)) {
                        $cat_labels = [
                            'main'    => '🍳 อาหารตามสั่ง',
                            'noodle'  => '🍜 ก๋วยเตี๋ยว',
                            'drink'   => '🥤 เครื่องดื่ม',
                            'dessert' => '🧁 ของหวาน',
                            'snack'   => '🍟 ทานเล่น',
                            'set'     => '🎁 เซ็ตสุดคุ้ม',
                        ];
                    }
                    foreach ($foods as $food): 
                        $cat_code = $food['category'] ?? 'main';
                        $cat_title = $cat_labels[$cat_code] ?? '🍴 เมนูทั่วไป';
                        $has_discount = !empty($food['original_price']) && (float)$food['original_price'] > (float)$food['price'];
                        $food_img_src_m = htmlspecialchars(get_food_image_url($food['image'] ?? ''));
                    ?>
                        <div class="col-6 mobile-food-item-card" data-food-id="<?= (int)$food['food_id']; ?>" data-name="<?= mb_strtolower(htmlspecialchars($food['food_name']), 'UTF-8'); ?>" data-category="<?= htmlspecialchars($cat_code); ?>">
                            <div class="mobile-food-card">
                                <div class="mobile-food-img-wrap">
                                    <img src="<?= $food_img_src_m; ?>" 
                                         alt="<?= htmlspecialchars($food['food_name']); ?>"
                                         onerror="this.onerror=null; this.src='<?= htmlspecialchars(FOOD_IMAGE_PLACEHOLDER); ?>';">
                                    <span class="mobile-cat-tag"><?= $cat_title ?></span>
                                    <?php if ($has_discount): 
                                        $disc_val = (float)$food['original_price'] - (float)$food['price'];
                                        $disc_pct = round(($disc_val / (float)$food['original_price']) * 100);
                                    ?>
                                        <span class="badge bg-danger text-white position-absolute top-0 end-0 m-1 shadow-sm fw-bold px-2 py-1" style="font-size: 0.62rem; z-index: 2;">
                                            -<?= $disc_pct ?>%
                                        </span>
                                    <?php endif; ?>
                                    <div class="mobile-price-badge">
                                        <?= number_format($food['price'], 2); ?> ฿
                                    </div>
                                </div>
                                <div class="mobile-food-body">
                                    <h6 class="mobile-food-title"><?= htmlspecialchars($food['food_name']); ?></h6>
                                    <?php if (!empty($food['items_list'])): ?>
                                        <div class="text-warning-emphasis small mb-1 text-truncate" style="font-size: 0.68rem;">
                                            <i class="bi bi-box-seam-fill me-1"></i><?= htmlspecialchars($food['items_list']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($has_discount): ?>
                                        <div class="small text-muted text-decoration-line-through mb-1" style="font-size: 0.72rem;">
                                            <?= number_format($food['original_price'], 2); ?> ฿
                                        </div>
                                    <?php endif; ?>
                                    <button type="button"
                                            class="mobile-add-btn mt-2 tf-rt-order-btn"
                                            data-food-id="<?= (int)$food['food_id']; ?>"
                                            data-food-name="<?= htmlspecialchars($food['food_name'], ENT_QUOTES); ?>"
                                            data-food-price="<?= (float)$food['price']; ?>"
                                            onclick="handleOrderButtonClick(this)"
                                            <?= !$is_store_open ? 'disabled style="background:#cbd5e1; color:#64748b; cursor:not-allowed;"' : '' ?>>
                                        <?php if ($is_store_open): ?>
                                            <i class="bi bi-cart-plus-fill"></i> สั่งซื้อ
                                        <?php else: ?>
                                            <i class="bi bi-lock-fill"></i> ร้านปิด
                                        <?php endif; ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="col-12 text-center py-4">
                        <p class="text-muted small">ขณะนี้ยังไม่มีเมนูอาหารเปิดขาย</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 4. Mobile Bottom Navigation Bar (Fixed Bottom) -->
        <nav class="mobile-bottom-nav">
            <a href="index.php" class="mobile-nav-item active">
                <i class="bi bi-house-door-fill"></i>
                <span>หน้าแรก</span>
            </a>
            <a href="leaderboard.php" class="mobile-nav-item">
                <i class="bi bi-trophy-fill"></i>
                <span>ลีดเดอร์บอร์ด</span>
            </a>
            <a href="cart.php" class="mobile-nav-item">
                <i class="bi bi-cart-fill"></i>
                <span>ตะกร้า</span>
                <?php if ($cart_count > 0): ?>
                    <span class="mobile-nav-badge"><?= $cart_count; ?></span>
                <?php endif; ?>
            </a>
            <?php if (isset($_SESSION['user_id'])): ?>
                <a href="profile.php" class="mobile-nav-item">
                    <i class="bi bi-person-fill"></i>
                    <span>โปรไฟล์</span>
                </a>
            <?php else: ?>
                <a href="login.php" class="mobile-nav-item">
                    <i class="bi bi-box-arrow-in-right"></i>
                    <span>เข้าสู่ระบบ</span>
                </a>
            <?php endif; ?>
        </nav>
    </div>

    <!-- ==================== Random Food Spinner Modal ==================== -->
    <div class="modal fade" id="randomFoodModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 border-0 shadow-lg overflow-hidden">
                <div class="modal-header text-white border-0 py-3" style="background: linear-gradient(135deg, #6d28d9, #7c3aed);">
                    <h5 class="modal-title fw-bold m-0"><i class="bi bi-dice-5-fill me-2"></i> สุ่มเมนูอาหารทานวันนี้ <span id="randomModeLabel" class="ms-1 opacity-75" style="font-size:.8rem;font-weight:400;"></span></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                
                <div class="modal-body text-center p-4">
                    <!-- Spinning Roulette View -->
                    <div id="spinnerBox" class="py-4">
                        <div class="spinner-border text-purple mb-3" style="width: 3.5rem; height: 3.5rem; color: #7c3aed;" role="status"></div>
                        <h4 id="spinnerText" class="fw-bold text-dark mb-2">กำลังเลือกเมนูอร่อยๆ...</h4>
                        <img id="spinnerImage" src="https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop" 
                             class="rounded-4 shadow-sm my-2" style="width: 140px; height: 140px; object-fit: cover; transition: all 0.1s ease;">
                    </div>

                    <!-- Winner Card View (hidden initially) -->
                    <div id="resultBox" class="d-none animate-fadeIn">
                        <div class="badge bg-warning text-dark px-3 py-2 rounded-pill fs-6 mb-3 shadow-sm">
                            🎉 เมนูที่คุณได้ทานวันนี้คือ!
                        </div>
                        
                        <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-3">
                            <img id="resultImage" src="" class="card-img-top" style="width: 100%; aspect-ratio: 4 / 3; object-fit: cover; object-position: center;">
                            <div class="card-body p-4 text-start">
                                <h4 id="resultTitle" class="fw-bold text-dark mb-1"></h4>
                                <p id="resultDesc" class="text-muted small mb-3"></p>
                                <div class="fs-3 fw-bold text-purple" style="color: #7c3aed;" id="resultPrice"></div>
                            </div>
                        </div>

                        <div class="d-grid gap-2">
                            <button id="resultAddToCartBtn" type="button" onclick="addWinnerToCart()" class="btn btn-purple py-3 fs-5 fw-bold rounded-pill shadow text-white border-0 tf-rt-order-btn" style="background: linear-gradient(135deg, #7c3aed, #6d28d9); cursor: pointer;">
                                <i class="bi bi-cart-plus-fill me-2"></i> เพิ่มลงตะกร้าทันที!
                            </button>
                            <button class="btn btn-outline-secondary rounded-pill py-2 fw-semibold" onclick="spinFoodRoulette()">
                                <i class="bi bi-arrow-clockwise me-1"></i> สุ่มใหม่อีกรอบ
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ==================== Food Add-on Selection Modal ==================== -->
    <div class="modal fade" id="foodAddonModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 border-0 shadow-lg overflow-hidden">
                <div class="modal-header text-white border-0 py-3" style="background: linear-gradient(135deg, #6d28d9, #7c3aed);">
                    <h5 class="modal-title fw-bold m-0 d-flex align-items-center gap-2">
                        <i class="bi bi-plus-circle-fill"></i> เลือกตัวเลือกเพิ่มเติม
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="d-flex align-items-center justify-content-between pb-3 mb-3 border-bottom">
                        <div>
                            <h5 class="fw-bold text-dark mb-1" id="addonModalFoodName">ชื่อเมนู</h5>
                            <span class="text-muted small">ราคาเริ่มต้น: <span class="fw-bold text-dark font-monospace" id="addonModalBasePrice">0.00 ฿</span></span>
                        </div>
                    </div>
                    <div class="mb-3" id="addonModalOptionsSection">
                        <label class="form-label fw-bold text-dark small mb-2"><i class="bi bi-check2-square text-primary me-1"></i> ตัวเลือกเสริม (เลือกได้หลายอย่าง):</label>
                        <div id="addonModalList" style="max-height: 220px; overflow-y: auto;">
                            <!-- Checkbox items rendered via JS -->
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="addonModalNote" class="form-label fw-bold text-dark small mb-2">
                            <i class="bi bi-chat-left-text-fill me-1" style="color:#7c3aed;"></i> คำสั่งเสริมถึงร้าน <span class="text-muted fw-normal">(ไม่บังคับ)</span>
                        </label>
                        <div class="d-flex flex-wrap gap-1 mb-2">
                            <button type="button" class="btn btn-sm rounded-pill px-2.5 py-1 border" style="font-size:0.75rem; background:#f8fafc; color:#475569;" onclick="appendAddonNoteTag('ไม่เอาเผ็ด')">ไม่เอาเผ็ด</button>
                            <button type="button" class="btn btn-sm rounded-pill px-2.5 py-1 border" style="font-size:0.75rem; background:#f8fafc; color:#475569;" onclick="appendAddonNoteTag('เผ็ดน้อย')">เผ็ดน้อย</button>
                            <button type="button" class="btn btn-sm rounded-pill px-2.5 py-1 border" style="font-size:0.75rem; background:#f8fafc; color:#475569;" onclick="appendAddonNoteTag('ไม่ใส่ผัก')">ไม่ใส่ผัก</button>
                            <button type="button" class="btn btn-sm rounded-pill px-2.5 py-1 border" style="font-size:0.75rem; background:#f8fafc; color:#475569;" onclick="appendAddonNoteTag('ไม่ใส่ผงชูรส')">ไม่ใส่ผงชูรส</button>
                            <button type="button" class="btn btn-sm rounded-pill px-2.5 py-1 border" style="font-size:0.75rem; background:#f8fafc; color:#475569;" onclick="appendAddonNoteTag('แยกน้ำ')">แยกน้ำ</button>
                        </div>
                        <input type="text" id="addonModalNote" class="form-control rounded-3" maxlength="120" placeholder="เช่น ไม่เอาเผ็ด, ไม่ใส่ผัก, แยกน้ำ..." style="font-size:0.88rem; border:1.5px solid #e2e8f0;">
                    </div>
                    <div class="p-3 rounded-3 d-flex align-items-center justify-content-between mb-3" style="background: #f5f3ff; border: 1.5px solid #ddd6fe;">
                        <span class="fw-bold text-dark" style="font-size:0.95rem;">ราคารวมจานนี้:</span>
                        <span class="fs-4 fw-bold font-monospace text-purple" id="addonModalTotalPrice" style="color:#7c3aed;">0.00 ฿</span>
                    </div>
                    <button type="button" class="btn btn-purple w-100 py-3 rounded-pill fw-bold fs-6 text-white border-0 shadow" style="background: linear-gradient(135deg, #7c3aed, #6d28d9); cursor: pointer;" onclick="submitAddonModalSelection()">
                        <i class="bi bi-cart-plus-fill me-2"></i> ยืนยันใส่ตะกร้า
                    </button>
                </div>
            </div>
        </div>
    </div>

    <?php require_once 'random_modal.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <!-- Client-side filter & randomizer scripts -->
    <script>
        const availableFoods = <?= json_encode(array_map(function($f) {
            $f['image_url'] = get_food_image_url($f['image'] ?? '');
            return $f;
        }, $foods), JSON_UNESCAPED_UNICODE); ?>;
        let currentRandomMode = 'all';

        function filterFoods() {
            const desktopInput = document.getElementById('foodSearchInput');
            const mobileInput = document.getElementById('mobileFoodSearchInput');
            const query = ((desktopInput && desktopInput.value) || (mobileInput && mobileInput.value) || '').toLowerCase();
            
            // Sync search input values
            if (desktopInput && mobileInput) {
                if (document.activeElement === desktopInput) mobileInput.value = desktopInput.value;
                else if (document.activeElement === mobileInput) desktopInput.value = mobileInput.value;
            }

            const foodCards = document.querySelectorAll('.food-item-card, .mobile-food-item-card');
            foodCards.forEach(card => {
                const name = card.getAttribute('data-name') || '';
                card.style.display = name.includes(query) ? '' : 'none';
            });
        }

        function filterCategory(cat, element) {
            document.querySelectorAll('.cat-pill-btn, .mobile-cat-pill, .dt-cat-btn').forEach(pill => pill.classList.remove('active'));
            if (element) {
                element.classList.add('active');
            }
            document.querySelectorAll(`[data-cat="${cat}"]`).forEach(pill => pill.classList.add('active'));

            const foodCards = document.querySelectorAll('.food-item-card, .mobile-food-item-card');
            foodCards.forEach(card => {
                if (cat === 'all') {
                    card.style.display = '';
                } else {
                    card.style.display = (card.getAttribute('data-category') === cat) ? '' : 'none';
                }
            });
        }

        // ===== Random Mode =====
        function setRandomMode(mode, btn) {
            currentRandomMode = mode;
            document.querySelectorAll('.random-mode-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
        }

        function getFilteredFoods() {
            if (currentRandomMode === 'all') return availableFoods;
            return availableFoods.filter(f => (f.category || 'main') === currentRandomMode);
        }

        let randomModalInstance = null;

        function startRandomSpinner() {
            const pool = getFilteredFoods();
            if (!pool || pool.length === 0) {
                const modeNames = {all:'ทั้งหมด', main:'อาหารตามสั่ง', noodle:'ก๋วยเตี๋ยว', drink:'น้ำ', dessert:'ของหวาน', snack:'ทานเล่น', set:'เซ็ตสุดคุ้ม'};
                alert('ไม่มีเมนูในหมวด ' + (modeNames[currentRandomMode]||currentRandomMode) + ' ในระบบเลย');
                return;
            }
            if (!randomModalInstance) {
                randomModalInstance = new bootstrap.Modal(document.getElementById('randomFoodModal'));
            }
            const modeEmoji = {all:'🍽️ ทั้งหมด', main:'🍳 อาหารตามสั่ง', noodle:'🍜 ก๋วยเตี๋ยว', drink:'🥤 น้ำ', dessert:'🧁 ของหวาน', snack:'🍟 ทานเล่น', set:'🎁 เซ็ตสุดคุ้ม'};
            document.getElementById('randomModeLabel').textContent = '— โหมด ' + (modeEmoji[currentRandomMode] || currentRandomMode);
            randomModalInstance.show();
            spinFoodRoulette();
        }

        function spinFoodRoulette() {
            const pool = getFilteredFoods();
            if (!pool || pool.length === 0) return;
            const spinnerBox = document.getElementById('spinnerBox');
            const resultBox = document.getElementById('resultBox');
            const spinnerText = document.getElementById('spinnerText');
            const spinnerImage = document.getElementById('spinnerImage');

            spinnerBox.classList.remove('d-none');
            resultBox.classList.add('d-none');

            let counter = 0;
            const maxCycles = 22;

            const timer = setInterval(() => {
                const randomIdx = Math.floor(Math.random() * pool.length);
                const currentFood = pool[randomIdx];
                spinnerText.innerText = currentFood.food_name;
                spinnerImage.src = resolveFoodImgUrl(currentFood);
                counter++;
                if (counter >= maxCycles) {
                    clearInterval(timer);
                    showWinnerFood(currentFood);
                }
            }, 80);
        }

        let currentWinnerFoodId = null;

        const FOOD_IMAGE_BASE = <?= json_encode(get_food_image_base_url()); ?>;
        const FOOD_IMAGE_PLACEHOLDER = <?= json_encode(FOOD_IMAGE_PLACEHOLDER); ?>;
        function resolveFoodImgUrl(foodOrImg) {
            if (foodOrImg && typeof foodOrImg === 'object') {
                if (foodOrImg.image_url) return foodOrImg.image_url;
                foodOrImg = foodOrImg.image;
            }
            if (!foodOrImg) return FOOD_IMAGE_PLACEHOLDER;
            if (foodOrImg.startsWith('http://') || foodOrImg.startsWith('https://')) return foodOrImg;
            const file = String(foodOrImg).split('/').pop();
            return FOOD_IMAGE_BASE.replace(/\/+$/, '') + '/' + encodeURIComponent(file);
        }

        function showWinnerFood(food) {
            currentWinnerFoodId = food.food_id;
            document.getElementById('spinnerBox').classList.add('d-none');
            const resultBox = document.getElementById('resultBox');
            const resultImgEl = document.getElementById('resultImage');
            resultImgEl.onerror = function() {
                this.onerror = null;
                this.src = FOOD_IMAGE_PLACEHOLDER;
            };
            resultImgEl.src = resolveFoodImgUrl(food);
            document.getElementById('resultTitle').innerText = food.food_name;
            document.getElementById('resultDesc').innerText = food.description || 'อาหารอร่อย สดใหม่ ทำสดๆ ร้อนๆ ทุกวัน';
            document.getElementById('resultPrice').innerText = parseFloat(food.price).toFixed(2) + ' ฿';
            resultBox.classList.remove('d-none');
        }

        function addWinnerToCart() {
            if (window.TwoFoodRealtime && window.TwoFoodRealtime.state && !window.TwoFoodRealtime.state.storeOpen) {
                alert(window.TwoFoodRealtime.state.closeMessage || 'ขณะนี้ร้านปิดให้บริการชั่วคราว');
                return;
            }
            if (!currentWinnerFoodId) return;
            updateCartItemAjax(currentWinnerFoodId, 'add');
            const modalEl = document.getElementById('randomFoodModal');
            if (modalEl) {
                const modalInst = bootstrap.Modal.getInstance(modalEl) || randomModalInstance;
                if (modalInst) modalInst.hide();
            }
        }

        function renderDesktopCart(data) {
            if (!data) return;

            // Header cart text
            const headerCartSpan = document.querySelector('.dt-header-btn[href="cart.php"] span');
            if (headerCartSpan) {
                headerCartSpan.textContent = 'ตะกร้าสินค้า' + (data.cartCount > 0 ? ` (${data.cartCount})` : '');
            }

            // Mobile cart badge
            const mobileCartNav = document.querySelector('.mobile-bottom-nav a[href="cart.php"]');
            if (mobileCartNav) {
                let mobileBadge = mobileCartNav.querySelector('.mobile-nav-badge');
                if (data.cartCount > 0) {
                    if (!mobileBadge) {
                        mobileBadge = document.createElement('span');
                        mobileBadge.className = 'mobile-nav-badge';
                        mobileCartNav.appendChild(mobileBadge);
                    }
                    mobileBadge.textContent = data.cartCount;
                } else if (mobileBadge) {
                    mobileBadge.remove();
                }
            }

            // Desktop right sidebar cart header badge
            const dtBadge = document.getElementById('dtCartItemCountBadge');
            if (dtBadge) {
                dtBadge.textContent = `${data.cartItems ? data.cartItems.length : 0} รายการ`;
            }

            // Desktop right sidebar cart body
            const dtBody = document.getElementById('dtCartBody');
            if (dtBody) {
                if (!data.cartItems || data.cartItems.length === 0) {
                    dtBody.innerHTML = `
                        <div class="text-center py-4 text-muted small">
                            <i class="bi bi-cart-x fs-2 d-block mb-1 text-purple-300" style="color:#c084fc;"></i>
                            ยังไม่มีสินค้าในตะกร้า
                        </div>
                    `;
                } else {
                    let html = '';
                    data.cartItems.forEach(item => {
                        const imgUrl = resolveFoodImgUrl(item);
                        const priceFormatted = parseFloat(item.effective_price || item.price).toFixed(2);
                        const isAvail = (item.is_available == 1);
                        const itemKey = item.item_key || item.food_id;

                        let addonsHtml = '';
                        if (item.addons && item.addons.length > 0) {
                            const addonNames = item.addons.map(a => escapeHtml(a.name)).join(', ');
                            addonsHtml = `<div class="text-muted" style="font-size:0.68rem; line-height:1.2;">+ ${addonNames}</div>`;
                        }
                        let noteHtml = '';
                        if (item.item_note && item.item_note.trim() !== '') {
                            noteHtml = `<div style="font-size:0.68rem; line-height:1.2; color:#7c3aed;"><i class="bi bi-chat-left-text me-1"></i>${escapeHtml(item.item_note)}</div>`;
                        }

                        html += `
                            <div class="dt-cart-item ${!isAvail ? 'border border-danger-subtle bg-danger-subtle bg-opacity-25' : ''}">
                                <img src="${imgUrl}" alt="${escapeHtml(item.food_name)}" onerror="this.onerror=null;this.src=FOOD_IMAGE_PLACEHOLDER;" ${!isAvail ? 'style="filter:grayscale(80%);"' : ''}>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-bold text-dark text-truncate" style="font-size: 0.82rem;">
                                        ${escapeHtml(item.food_name)}
                                        ${!isAvail ? '<span class="badge bg-danger rounded-pill ms-1" style="font-size:0.6rem;">ปิดขาย</span>' : ''}
                                    </div>
                                    ${addonsHtml}
                                    ${noteHtml}
                                    <div class="text-purple fw-bold ${!isAvail ? 'text-decoration-line-through text-muted' : ''}" style="font-size: 0.78rem; color: #7c3aed;">${priceFormatted} ฿</div>
                                </div>
                                <div class="d-flex align-items-center gap-1">
                                    ${isAvail ? `
                                        <button type="button" onclick="updateCartItemAjax('${itemKey}', 'minus')" class="dt-qty-btn border-0" style="cursor:pointer;">-</button>
                                        <span class="fw-bold px-1" style="font-size: 0.8rem;">${item.qty}</span>
                                        <button type="button" onclick="updateCartItemAjax('${itemKey}', 'plus')" class="dt-qty-btn border-0" style="cursor:pointer;">+</button>
                                    ` : `
                                        <span class="text-muted fw-bold px-1" style="font-size: 0.78rem;">x${item.qty}</span>
                                    `}
                                    <button type="button" onclick="updateCartItemAjax('${itemKey}', 'delete')" class="text-danger ms-1 bg-transparent border-0 p-0" style="font-size: 0.85rem; cursor:pointer;" title="ลบรายการนี้"><i class="bi bi-trash"></i></button>
                                </div>
                            </div>
                        `;
                    });
                    dtBody.innerHTML = html;
                }
            }

            // Desktop right sidebar total price
            const dtTotal = document.getElementById('dtCartTotalPrice');
            if (dtTotal) {
                dtTotal.textContent = `${data.net} ฿`;
            }
        }

        const ALL_ACTIVE_ADDONS = <?= json_encode($all_active_addons, JSON_UNESCAPED_UNICODE) ?>;
        let currentAddonFood = null;

        function appendAddonNoteTag(tag) {
            const noteInput = document.getElementById('addonModalNote');
            if (!noteInput) return;
            const current = noteInput.value.trim();
            if (!current) {
                noteInput.value = tag;
            } else if (!current.split(',').map(s => s.trim()).includes(tag)) {
                noteInput.value = current + ', ' + tag;
            }
            noteInput.focus();
        }

        function handleOrderButtonClick(btn) {
            if (!btn) return;
            if (window.TwoFoodRealtime && window.TwoFoodRealtime.state && !window.TwoFoodRealtime.state.storeOpen) {
                alert(window.TwoFoodRealtime.state.closeMessage || 'ขณะนี้ร้านปิดให้บริการชั่วคราว');
                return;
            }
            const fid = parseInt(btn.getAttribute('data-food-id') || '0', 10);
            const fname = btn.getAttribute('data-food-name') || '';
            const fprice = parseFloat(btn.getAttribute('data-food-price') || '0');
            if (fid > 0) {
                handleAddToCartClick(fid, fname, fprice);
            }
        }

        function handleAddToCartClick(foodId, foodName, basePrice) {
            if (window.TwoFoodRealtime && window.TwoFoodRealtime.state && !window.TwoFoodRealtime.state.storeOpen) {
                alert(window.TwoFoodRealtime.state.closeMessage || 'ขณะนี้ร้านปิดให้บริการชั่วคราว');
                return;
            }
            const availableAddons = ALL_ACTIVE_ADDONS.filter(a => a.menu_id === null || a.menu_id === '' || a.menu_id === undefined || parseInt(a.menu_id, 10) === parseInt(foodId, 10));

            currentAddonFood = { id: foodId, name: foodName, basePrice: parseFloat(basePrice) };
            
            document.getElementById('addonModalFoodName').textContent = foodName;
            document.getElementById('addonModalBasePrice').textContent = parseFloat(basePrice).toFixed(2) + ' ฿';
            const noteInput = document.getElementById('addonModalNote');
            if (noteInput) noteInput.value = '';
            
            const optionsSection = document.getElementById('addonModalOptionsSection');
            const listEl = document.getElementById('addonModalList');
            listEl.innerHTML = '';

            if (availableAddons.length === 0) {
                if (optionsSection) optionsSection.style.display = 'none';
            } else {
                if (optionsSection) optionsSection.style.display = '';
                availableAddons.forEach(ad => {
                    const itemRow = document.createElement('label');
                    itemRow.className = 'addon-option-item';
                    itemRow.style.cssText = 'display:flex; align-items:center; justify-content:space-between; padding:10px 14px; background:#f8fafc; border:1.5px solid #e2e8f0; border-radius:12px; margin-bottom:8px; cursor:pointer; transition:all 0.2s ease;';

                    const leftWrap = document.createElement('div');
                    leftWrap.style.cssText = 'display:flex; align-items:center; gap:10px;';

                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.className = 'addon-checkbox form-check-input';
                    checkbox.value = ad.id;
                    checkbox.dataset.price = ad.price;
                    checkbox.addEventListener('change', updateAddonModalTotal);

                    const nameSpan = document.createElement('span');
                    nameSpan.className = 'fw-bold text-dark';
                    nameSpan.style.fontSize = '0.9rem';
                    nameSpan.textContent = ad.name;

                    leftWrap.appendChild(checkbox);
                    leftWrap.appendChild(nameSpan);

                    const priceSpan = document.createElement('span');
                    priceSpan.className = 'text-success fw-bold font-monospace';
                    priceSpan.style.fontSize = '0.85rem';
                    priceSpan.textContent = (parseFloat(ad.price) > 0 ? ('+' + parseFloat(ad.price).toFixed(2) + ' ฿') : 'ฟรี');

                    itemRow.appendChild(leftWrap);
                    itemRow.appendChild(priceSpan);
                    listEl.appendChild(itemRow);
                });
            }

            updateAddonModalTotal();
            const modalEl = document.getElementById('foodAddonModal');
            if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.show();
            }
        }

        function updateAddonModalTotal() {
            if (!currentAddonFood) return;
            let total = currentAddonFood.basePrice;
            const checkboxes = document.querySelectorAll('#addonModalList .addon-checkbox:checked');
            checkboxes.forEach(cb => {
                total += parseFloat(cb.dataset.price || 0);
            });
            document.getElementById('addonModalTotalPrice').textContent = total.toFixed(2) + ' ฿';
        }

        function submitAddonModalSelection() {
            if (!currentAddonFood) return;
            const checkboxes = document.querySelectorAll('#addonModalList .addon-checkbox:checked');
            const selectedIds = Array.from(checkboxes).map(cb => parseInt(cb.value, 10));
            const noteInput = document.getElementById('addonModalNote');
            const itemNote = noteInput ? noteInput.value.trim() : '';

            updateCartItemAjax(currentAddonFood.id, 'add', selectedIds, itemNote);

            const modalEl = document.getElementById('foodAddonModal');
            if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                if (document.activeElement && modalEl.contains(document.activeElement)) {
                    document.activeElement.blur();
                }
                const modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);
                if (modalInstance) modalInstance.hide();
            }
        }

        document.addEventListener('DOMContentLoaded', function () {
            const addonModalEl = document.getElementById('foodAddonModal');
            if (addonModalEl) {
                addonModalEl.addEventListener('hide.bs.modal', function () {
                    if (document.activeElement && addonModalEl.contains(document.activeElement)) {
                        document.activeElement.blur();
                    }
                });
            }
        });

        function escapeHtml(str) {
            if (!str) return '';
            const d = document.createElement('div');
            d.textContent = str;
            return d.innerHTML;
        }

        function updateCartItemAjax(foodId, action, addonIds = [], itemNote = '') {
            let options = { method: 'GET' };
            let url = 'cart_update.php';

            if (foodId !== null && action) {
                let bodyStr = 'id=' + encodeURIComponent(foodId) + '&action=' + encodeURIComponent(action) + '&csrf_token=' + encodeURIComponent('<?= csrf_token(); ?>');
                if (Array.isArray(addonIds) && addonIds.length > 0) {
                    bodyStr += '&addon_ids=' + encodeURIComponent(JSON.stringify(addonIds));
                }
                if (itemNote && itemNote.trim() !== '') {
                    bodyStr += '&item_note=' + encodeURIComponent(itemNote.trim());
                }
                options = {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'X-CSRF-Token': '<?= csrf_token(); ?>'
                    },
                    body: bodyStr
                };
            }

            fetch(url, options)
                .then(r => r.json())
                .then(data => {
                    if (data.ok) {
                        renderDesktopCart(data);
                        if (action === 'add' || action === 'plus') {
                            showToastNotification('เพิ่มอาหารลงตะกร้าเรียบร้อยแล้ว! 🛒');
                        }
                    } else if (data.error) {
                        showToastNotification('⚠️ ' + data.error);
                    }
                })
                .catch(err => console.error(err));
        }

        function showToastNotification(msg) {
            let toastContainer = document.getElementById('twofoodToastContainer');
            if (!toastContainer) {
                toastContainer = document.createElement('div');
                toastContainer.id = 'twofoodToastContainer';
                toastContainer.style.cssText = 'position:fixed;top:20px;right:20px;z-index:1090;display:flex;flex-direction:column;gap:10px;pointer-events:none;';
                document.body.appendChild(toastContainer);
            }
            const toast = document.createElement('div');
            toast.className = 'shadow-lg rounded-4 text-white px-4 py-3 d-flex align-items-center gap-2 animate-fadeIn';
            toast.style.cssText = 'background:linear-gradient(135deg,#7c3aed,#6d28d9);font-family:Prompt,sans-serif;font-weight:600;font-size:0.9rem;pointer-events:auto;box-shadow:0 10px 25px rgba(124,58,237,0.3);border:1px solid rgba(255,255,255,0.2);';
            toast.innerHTML = `<i class="bi bi-check-circle-fill text-warning fs-5"></i> <span>${msg}</span>`;
            toastContainer.appendChild(toast);
            setTimeout(() => {
                toast.style.transition = 'opacity 0.3s ease, transform 0.3s ease';
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-10px)';
                setTimeout(() => toast.remove(), 300);
            }, 2200);
        }

        window.addEventListener('cartUpdated', function(e) {
            if (e.detail) {
                renderDesktopCart(e.detail);
            }
        });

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
                const statusColor = { pending:'#f59e0b', cooking:'#3b82f6', completed:'#10b981', cancelled:'#ef4444', announcement:'#7c3aed' };
                const statusLabel = { pending:'⏳ รอดำเนินการ', cooking:'🍳 กำลังทำ', completed:'✅ พร้อมรับแล้ว!', cancelled:'❌ ยกเลิกแล้ว', announcement:'📢 ประกาศจากร้าน' };
                const headingText = n.status === 'announcement' ? (n.title || '📢 ประกาศจากร้าน') : ('ออเดอร์ #' + n.order_id);
                const el = document.createElement('div');
                el.className = 'notif-item';
                el.style.cssText = 'display:flex;align-items:flex-start;gap:10px;padding:10px 16px;border-bottom:1px solid #f8fafc;';
                el.innerHTML = `
                    <div style="width:10px;height:10px;border-radius:50%;background:${statusColor[n.status]||'#94a3b8'};margin-top:5px;flex-shrink:0;"></div>
                    <div style="flex:1;min-width:0;">
                        <div style="font-weight:700;font-size:.88rem;color:#1e293b;">${escapeHtml(headingText)}</div>
                        <div style="font-size:.82rem;color:#64748b;margin-top:2px;">${escapeHtml(statusLabel[n.status]||n.status)}</div>
                        <div style="font-size:.75rem;color:#94a3b8;margin-top:2px;">${escapeHtml(n.items||'')}</div>
                        <div style="font-size:.7rem;color:#cbd5e1;margin-top:2px;">${escapeHtml(n.time||'')}</div>
                    </div>
                `;
                list.appendChild(el);
            });
        }

        // ===== Supabase Realtime UI Updater (ไม่ใช้ setInterval หรือ reload หน้า) =====
        function buildDesktopFoodCardEl(food) {
            const fid = Number(food.food_id);
            const fname = String(food.food_name || '');
            const desc = String(food.description || 'อาหารอร่อย สดใหม่ ทำสดๆ ร้อนๆ ทุกวัน');
            const price = parseFloat(food.price || 0);
            const origPrice = food.original_price ? parseFloat(food.original_price) : 0;
            const hasDiscount = origPrice > price;
            const isAvail = Number(food.is_available ?? 1) === 1;
            const storeOpen = window.TwoFoodRealtime ? window.TwoFoodRealtime.state.storeOpen : <?= $is_store_open ? 'true' : 'false' ?>;
            const imgUrl = resolveFoodImgUrl(food);
            const discPct = hasDiscount ? Math.round(((origPrice - price) / origPrice) * 100) : 0;

            const col = document.createElement('div');
            col.className = 'col-12 col-sm-6 col-lg-4 food-item-card';
            col.setAttribute('data-food-id', String(fid));
            col.setAttribute('data-name', fname.toLowerCase());
            col.setAttribute('data-category', food.category || 'main');

            let badgeHtml = '';
            if (!isAvail) {
                badgeHtml = `<span class="badge bg-secondary text-white position-absolute top-0 end-0 m-2 shadow-sm fw-bold px-2 py-1 rounded-pill" style="font-size:0.68rem;z-index:2;">🚫 หมดชั่วคราว</span>`;
            } else if (hasDiscount) {
                badgeHtml = `<span class="badge bg-danger text-white position-absolute top-0 end-0 m-2 shadow-sm fw-bold px-2 py-1 rounded-pill" style="font-size:0.68rem;z-index:2;">🔥 ลด ${discPct}%</span>`;
            } else {
                badgeHtml = `<span class="badge text-white position-absolute top-0 end-0 m-2 shadow-sm fw-bold px-2 py-1 rounded-pill" style="font-size:0.68rem;z-index:2;background:#7c3aed;">💜 ใหม่</span>`;
            }

            let actionHtml = '';
            if (!isAvail) {
                actionHtml = `<button type="button" class="dt-add-cart-btn mt-auto" disabled style="background:#e2e8f0; color:#64748b; cursor:not-allowed;"><i class="bi bi-slash-circle"></i> สินค้าหมด</button>`;
            } else {
                actionHtml = `<button type="button" class="dt-add-cart-btn mt-auto tf-rt-order-btn" data-food-id="${fid}" data-food-name="${escapeHtml(fname)}" data-food-price="${price}" ${!storeOpen ? 'disabled style="background:#cbd5e1; color:#64748b; cursor:not-allowed;"' : ''}>${storeOpen ? '<i class="bi bi-cart-plus-fill"></i> เพิ่มลงตะกร้า' : '<i class="bi bi-lock-fill"></i> ร้านปิดชั่วคราว'}</button>`;
            }

            col.innerHTML = `
                <div class="dt-food-card" ${!isAvail ? 'style="opacity:0.75;"' : ''}>
                    <div class="dt-food-img-wrap">
                        <img src="${escapeHtml(imgUrl)}" alt="${escapeHtml(fname)}" onerror="this.onerror=null; this.src=FOOD_IMAGE_PLACEHOLDER;" ${!isAvail ? 'style="filter:grayscale(70%);"' : ''}>
                        ${badgeHtml}
                        <div class="dt-price-tag">${price.toFixed(2)} ฿</div>
                    </div>
                    <div class="p-3 d-flex flex-column flex-grow-1">
                        <h6 class="fw-bold text-dark mb-1 text-truncate" style="font-size: 0.92rem;">${escapeHtml(fname)}</h6>
                        <p class="text-muted small mb-2 text-truncate-2" style="font-size: 0.78rem; height: 32px; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; margin-bottom: 6px;">${escapeHtml(desc)}</p>
                        <div class="d-flex align-items-center justify-content-between mb-2" style="font-size: 0.78rem;">
                            <span class="text-warning fw-bold"><i class="bi bi-star-fill me-1"></i>4.8</span>
                            ${hasDiscount ? `<span class="text-muted text-decoration-line-through">${origPrice.toFixed(2)} ฿</span>` : ''}
                        </div>
                        ${actionHtml}
                    </div>
                </div>
            `;

            const addBtn = col.querySelector('.tf-rt-order-btn');
            if (addBtn) {
                addBtn.addEventListener('click', () => handleOrderButtonClick(addBtn));
            }
            return col;
        }

        function buildMobileFoodCardEl(food) {
            const fid = Number(food.food_id);
            const fname = String(food.food_name || '');
            const price = parseFloat(food.price || 0);
            const origPrice = food.original_price ? parseFloat(food.original_price) : 0;
            const hasDiscount = origPrice > price;
            const isAvail = Number(food.is_available ?? 1) === 1;
            const storeOpen = window.TwoFoodRealtime ? window.TwoFoodRealtime.state.storeOpen : <?= $is_store_open ? 'true' : 'false' ?>;
            const imgUrl = resolveFoodImgUrl(food);
            const discPct = hasDiscount ? Math.round(((origPrice - price) / origPrice) * 100) : 0;

            const col = document.createElement('div');
            col.className = 'col-6 col-sm-4 mobile-food-item-card';
            col.setAttribute('data-food-id', String(fid));
            col.setAttribute('data-name', fname.toLowerCase());
            col.setAttribute('data-category', food.category || 'main');

            let badgeHtml = '';
            if (!isAvail) {
                badgeHtml = `<span class="mobile-discount-badge" style="background:#64748b;">หมด</span>`;
            } else if (hasDiscount) {
                badgeHtml = `<span class="mobile-discount-badge">-${discPct}%</span>`;
            }

            let actionHtml = '';
            if (!isAvail) {
                actionHtml = `<button type="button" class="mobile-add-btn mt-2" disabled style="background:#e2e8f0; color:#64748b; cursor:not-allowed;"><i class="bi bi-slash-circle"></i> หมด</button>`;
            } else {
                actionHtml = `<button type="button" class="mobile-add-btn mt-2 tf-rt-order-btn" data-food-id="${fid}" data-food-name="${escapeHtml(fname)}" data-food-price="${price}" ${!storeOpen ? 'disabled style="background:#cbd5e1; color:#64748b; cursor:not-allowed;"' : ''}>${storeOpen ? '<i class="bi bi-cart-plus-fill"></i> สั่งซื้อ' : '<i class="bi bi-lock-fill"></i> ร้านปิด'}</button>`;
            }

            col.innerHTML = `
                <div class="mobile-food-card" ${!isAvail ? 'style="opacity:0.75;"' : ''}>
                    <div class="mobile-food-img-wrap">
                        <img src="${escapeHtml(imgUrl)}" alt="${escapeHtml(fname)}" onerror="this.onerror=null; this.src=FOOD_IMAGE_PLACEHOLDER;" ${!isAvail ? 'style="filter:grayscale(70%);"' : ''}>
                        ${badgeHtml}
                        <div class="mobile-price-badge">${price.toFixed(2)} ฿</div>
                    </div>
                    <div class="mobile-food-body">
                        <h6 class="mobile-food-title">${escapeHtml(fname)}</h6>
                        ${hasDiscount ? `<div class="small text-muted text-decoration-line-through mb-1" style="font-size: 0.72rem;">${origPrice.toFixed(2)} ฿</div>` : ''}
                        ${actionHtml}
                    </div>
                </div>
            `;

            const addBtn = col.querySelector('.tf-rt-order-btn');
            if (addBtn) {
                addBtn.addEventListener('click', () => handleOrderButtonClick(addBtn));
            }
            return col;
        }

        window.addEventListener('tf:realtimeFoodsUpdated', function (e) {
            const detail = e && e.detail ? e.detail : null;
            if (!detail) return;
            const dtGrid = document.getElementById('desktopFoodGrid');
            const mbGrid = document.getElementById('mobileFoodGrid');

            if (Array.isArray(detail.foods)) {
                availableFoods.length = 0;
                detail.foods.filter(f => Number(f.is_available ?? 1) === 1).forEach(f => availableFoods.push(f));
            }

            if (detail.eventType === 'SYNC' && Array.isArray(detail.foods)) {
                if (dtGrid) {
                    dtGrid.innerHTML = '';
                    detail.foods.forEach(f => dtGrid.appendChild(buildDesktopFoodCardEl(f)));
                }
                if (mbGrid) {
                    mbGrid.innerHTML = '';
                    detail.foods.forEach(f => mbGrid.appendChild(buildMobileFoodCardEl(f)));
                }
            } else if (detail.eventType === 'DELETE' && detail.food) {
                const fid = String(detail.food.food_id);
                document.querySelectorAll(`[data-food-id="${fid}"]`).forEach(el => el.remove());
            } else if (detail.food) {
                const f = detail.food;
                const fid = String(f.food_id);
                if (dtGrid) {
                    const existingDt = dtGrid.querySelector(`.food-item-card[data-food-id="${fid}"]`);
                    const newDt = buildDesktopFoodCardEl(f);
                    if (existingDt) existingDt.replaceWith(newDt);
                    else dtGrid.prepend(newDt);
                }
                if (mbGrid) {
                    const existingMb = mbGrid.querySelector(`.mobile-food-item-card[data-food-id="${fid}"]`);
                    const newMb = buildMobileFoodCardEl(f);
                    if (existingMb) existingMb.replaceWith(newMb);
                    else mbGrid.prepend(newMb);
                }
            }

            // คงสถานะการค้นหาและหมวดหมู่ที่เลือกอยู่
            const activeCatBtn = document.querySelector('.dt-cat-btn.active, .mobile-cat-pill.active');
            const activeCat = activeCatBtn ? activeCatBtn.getAttribute('data-cat') : 'all';
            if (activeCat && activeCat !== 'all') {
                filterCategory(activeCat, null);
            }
            filterFoods();
        });

        document.addEventListener('DOMContentLoaded', () => {
            updateNotifDot();
            updateCartItemAjax(null, 'get');
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('random') === '1' || urlParams.get('random') === 'true') {
                setTimeout(() => {
                    if (typeof startRandomSpinner === 'function') {
                        startRandomSpinner();
                    }
                }, 350);
            }
        });
    </script>
    <script>
        window.TWOFOOD_REALTIME_CONFIG = <?= json_encode([
            'enabled'             => $sb_frontend_cfg['enabled'],
            'url'                 => $sb_frontend_cfg['url'],
            'anonKey'             => $sb_frontend_cfg['anonKey'],
            'foodImgBase'         => get_food_image_base_url(),
            'placeholderImg'      => FOOD_IMAGE_PLACEHOLDER,
            'initialStoreOpen'    => $is_store_open,
            'initialCloseMessage' => $store_close_msg,
            'initialFoods'        => array_map(function($f) {
                $f['image_url'] = get_food_image_url($f['image'] ?? '');
                return $f;
            }, $foods),
            'initialAnnouncements'=> $initial_announcements,
        ], JSON_UNESCAPED_UNICODE); ?>;
    </script>
    <?php if ($sb_frontend_cfg['enabled']): ?>
    <script src="https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2"></script>
    <?php endif; ?>
    <script src="<?= htmlspecialchars(asset_url('assets/js/supabase-realtime.js')); ?>"></script>
    <script src="<?= htmlspecialchars(asset_url('assets/js/chat.js')); ?>"></script>
    <script src="<?= htmlspecialchars(asset_url('assets/js/customer-notifications.js')); ?>"></script>
</body>
</html>