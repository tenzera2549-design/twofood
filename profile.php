<?php
require_once __DIR__ . '/auth_check.php';
require_login();
require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';

$user_id = (int)$_SESSION['user_id'];
$user_name = $_SESSION['fullname'] ?? 'สมาชิก TwoFood';
$user_phone = $_SESSION['phone'] ?? '093-552-6861';
$user_profile_img = null;

if ($user_id) {
    try {
        // DDL (ALTER TABLE users) ย้ายไปอยู่ใน migrations/001_schema_baseline.sql แล้ว — รันใน Supabase ครั้งเดียว
        $stmt_user = $conn->prepare("SELECT fullname, phone, profile_image FROM users WHERE user_id = ?");
        $stmt_user->execute([$user_id]);
        $ud = $stmt_user->fetch(PDO::FETCH_ASSOC);
        if ($ud) {
            if (!empty($ud['fullname'])) $user_name = $ud['fullname'];
            if (!empty($ud['phone'])) $user_phone = $ud['phone'];
            if (!empty($ud['profile_image'])) {
                $user_profile_img = $ud['profile_image'];
                $_SESSION['profile_image'] = $user_profile_img;
            }
        }
    } catch (Exception $e) {}
}

// Calculate cart count
$cart_count = 0;
if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) {
        $cart_count += $qty;
    }
}

// Helper function to resolve valid image URL
function getFoodImageUrl($img_filename, $default_fallback) {
    if (empty($img_filename)) {
        return $default_fallback;
    }
    if (strpos($img_filename, 'http') === 0) {
        return $img_filename;
    }
    if (file_exists(__DIR__ . '/assets/img/foods/' . $img_filename)) {
        return 'assets/img/foods/' . $img_filename;
    }
    return get_food_image_url($img_filename);
}

// Fetch orders for user if logged in
$db_orders = [];
if ($user_id) {
    try {
        $stmt_orders = $conn->prepare("
            SELECT o.order_id, o.total_amount, o.status, o.created_at,
                   f.food_name, f.image, od.quantity, f.price
            FROM orders o
            JOIN order_details od ON o.order_id = od.order_id
            JOIN foods f ON od.food_id = f.food_id
            WHERE o.user_id = ?
            ORDER BY o.order_id DESC
            LIMIT 5
        ");
        $stmt_orders->execute([$user_id]);
        $db_orders = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $db_orders = [];
    }
}

// Fallback sample order list
$sample_orders = [
    [
        'title' => 'ข้าวกะเพราหมูสับ',
        'qty_info' => '1 รายการ | 50.00 ฿',
        'datetime' => '18 ก.ย. 2568 เวลา 11:32 น.',
        'price' => '50.00 ฿',
        'status' => 'กำลังจัดเตรียม',
        'status_type' => 'preparing',
        'image' => 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&w=200&q=80'
    ],
    [
        'title' => 'ข้าวไก่เทอริยากิ',
        'qty_info' => '1 รายการ | 60.00 ฿',
        'datetime' => '16 ก.ย. 2568 เวลา 12:10 น.',
        'price' => '60.00 ฿',
        'status' => 'สำเร็จแล้ว',
        'status_type' => 'completed',
        'image' => 'https://images.unsplash.com/photo-1512058564366-18510be2db19?auto=format&fit=crop&w=200&q=80'
    ],
    [
        'title' => 'ก๋วยเตี๋ยวหมูน้ำใส',
        'qty_info' => '1 รายการ | 40.00 ฿',
        'datetime' => '14 ก.ย. 2568 เวลา 11:45 น.',
        'price' => '40.00 ฿',
        'status' => 'สำเร็จแล้ว',
        'status_type' => 'completed',
        'image' => 'https://images.unsplash.com/photo-1569718212165-3a8278d5f624?auto=format&fit=crop&w=200&q=80'
    ]
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title>บัญชีผู้ใช้ - TwoFood</title>
    <!-- Google Fonts: Prompt & Kanit -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/chat.css">
    <style>
        :root {
            --primary-purple: #7c3aed;
            --primary-purple-dark: #6d28d9;
            --primary-pink: #D946EF;
            --dark-navy: #111827;
            --light-purple: #ede9fe;
            --success-green: #22C55E;
            --red-badge: #ef4444;
            --text-dark: #1e293b;
            --text-gray: #64748b;
        }

        html, body {
            width: 100%;
            max-width: 100%;
            overflow-x: hidden;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        * { box-sizing: border-box; }

        body {
            font-family: 'Prompt', sans-serif;
            background-color: #f8fafc;
            color: var(--text-dark);
            padding-bottom: 80px;
        }

        /* ===== MOBILE HEADER ===== */
        .mobile-header-purple {
            background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 50%, #7c3aed 100%);
            color: #ffffff;
            padding: 12px 16px;
            position: sticky;
            top: 0;
            z-index: 1040;
            box-shadow: 0 4px 18px rgba(109, 40, 217, 0.3);
        }

        /* ===== PROFILE MAIN CONTAINER ===== */
        .tf-profile-main {
            width: 100%;
            max-width: 100%;
            margin: 0;
            padding: 0 14px;
            box-sizing: border-box;
        }

        /* Profile Banner Card */
        .profile-hero-card {
            background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 50%, #7c3aed 100%);
            border-radius: 20px;
            padding: 20px;
            color: #ffffff;
            box-shadow: 0 8px 24px rgba(109, 40, 217, 0.3);
            position: relative;
            overflow: hidden;
            margin-top: 14px;
            width: 100%;
        }

        /* Avatar Circle Wrap with Change Button */
        .avatar-circle-wrap {
            position: relative;
            width: 76px;
            height: 76px;
            flex-shrink: 0;
            cursor: pointer;
        }
        .avatar-circle {
            width: 76px;
            height: 76px;
            border-radius: 50%;
            border: 3px solid rgba(255, 255, 255, 0.5);
            background: #4c1d95;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.4rem;
            box-shadow: 0 4px 12px rgba(0,0,0,0.25);
            overflow: hidden;
            position: relative;
            transition: transform 0.2s ease, border-color 0.2s ease;
        }
        .avatar-circle-wrap:hover .avatar-circle {
            transform: scale(1.04);
            border-color: #FCD34D;
        }
        .avatar-img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .avatar-camera-btn {
            position: absolute;
            bottom: 2px;
            right: 2px;
            width: 26px;
            height: 26px;
            background: #7C3AED;
            border: 2px solid #ffffff;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.72rem;
            color: #fff;
            box-shadow: 0 2px 6px rgba(0,0,0,0.3);
            transition: background 0.2s ease, transform 0.2s ease;
        }
        .avatar-circle-wrap:hover .avatar-camera-btn {
            background: #EC4899;
            transform: scale(1.1);
        }

        .user-tier-badge {
            background: rgba(255, 255, 255, 0.2);
            backdrop-filter: blur(8px);
            color: #ffffff;
            font-size: 0.75rem;
            font-weight: 600;
            padding: 4px 12px;
            border-radius: 50px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            border: 1px solid rgba(255, 255, 255, 0.3);
        }

        /* User Statistics Bar */
        .user-stats-card {
            background: #ffffff;
            border-radius: 18px;
            padding: 16px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.04);
            margin-top: 14px;
            border: 1px solid #f1f5f9;
            width: 100%;
        }
        .stat-icon-circle {
            width: 42px;
            height: 42px;
            border-radius: 14px;
            background: var(--light-purple);
            color: var(--primary-purple);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
            flex-shrink: 0;
        }
        .stat-divider {
            width: 1px;
            background-color: #f1f5f9;
            margin: 0 10px;
            align-self: stretch;
        }

        /* Section Title with Red Bar */
        .section-header-title {
            font-weight: 700;
            font-size: 1.1rem;
            color: var(--dark-navy);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .section-header-title::before {
            content: '';
            display: inline-block;
            width: 4px;
            height: 18px;
            background: #ef4444;
            border-radius: 4px;
        }

        /* Filter Tabs */
        .tabs-scroll-wrapper {
            display: flex;
            align-items: center;
            gap: 8px;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            padding-bottom: 4px;
            width: 100%;
            scrollbar-width: none;
        }
        .tabs-scroll-wrapper::-webkit-scrollbar { display: none; }
        .filter-tab-pill {
            padding: 7px 18px;
            font-size: 0.82rem;
            font-weight: 600;
            border-radius: 50px;
            border: 1.5px solid #e9d5ff;
            background: #ffffff;
            color: #581c87;
            text-decoration: none;
            white-space: nowrap;
            transition: all .2s;
            flex-shrink: 0;
        }
        .filter-tab-pill.active {
            background: linear-gradient(135deg, #7c3aed, #9333ea);
            color: #ffffff;
            border-color: #7c3aed;
            box-shadow: 0 4px 12px rgba(124, 58, 237, 0.35);
        }

        /* Order Cards */
        .order-history-card {
            background: #ffffff;
            border-radius: 16px;
            padding: 14px;
            border: 1px solid #f1f5f9;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.03);
            margin-bottom: 12px;
            width: 100%;
        }
        .order-food-img {
            width: 70px;
            height: 70px;
            border-radius: 12px;
            object-fit: cover;
            flex-shrink: 0;
            border: 1px solid #f1f5f9;
            background-color: #f1f5f9;
        }
        .badge-status-preparing {
            background: var(--light-purple);
            color: var(--primary-purple);
            font-size: 0.72rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 50px;
            white-space: nowrap;
        }
        .badge-status-completed {
            background: #DCFCE7;
            color: #15803D;
            font-size: 0.72rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 50px;
            white-space: nowrap;
        }

        /* Account Menu List */
        .account-menu-card {
            background: #ffffff;
            border-radius: 20px;
            border: 1px solid #f1f5f9;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.03);
            overflow: hidden;
            margin-bottom: 16px;
            width: 100%;
        }
        .account-menu-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 16px 18px;
            text-decoration: none;
            color: var(--dark-navy);
            border-bottom: 1px solid #f8fafc;
            transition: background .2s;
        }
        .account-menu-item:last-child { border-bottom: none; }
        .account-menu-item:hover { background: #faf5ff; }
        .menu-icon-circle {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--light-purple);
            color: var(--primary-purple);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            flex-shrink: 0;
        }

        /* Logout Button */
        .btn-logout-custom {
            background: var(--light-purple);
            color: var(--primary-purple);
            font-weight: 700;
            border-radius: 25px;
            padding: 14px;
            border: none;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            width: 100%;
            text-decoration: none;
            transition: all .2s;
        }
        .btn-logout-custom:hover {
            background: #ddd6fe;
            color: #5b21b6;
        }

        /* ===== BOTTOM NAV ===== */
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
            color: #94a3b8;
            text-decoration: none;
            font-size: 0.65rem;
            font-weight: 600;
            position: relative;
            flex: 1;
            gap: 2px;
            transition: color 0.15s ease;
        }
        .mobile-nav-item i { font-size: 1.3rem; }
        .mobile-nav-item.active { color: #7C3AED; font-weight: 700; }
        .mobile-nav-item.active::after {
            content: ''; position: absolute; bottom: -8px; left: 50%;
            transform: translateX(-50%); width: 24px; height: 3px;
            background: linear-gradient(135deg, #7C3AED, #EC4899); border-radius: 999px;
        }
        .mobile-nav-badge {
            position: absolute; top: -2px; right: 18%;
            background: #ef4444; color: #fff;
            font-size: 0.58rem; font-weight: 800;
            min-width: 16px; height: 16px; border-radius: 999px;
            display: flex; align-items: center; justify-content: center;
            padding: 0 4px; box-shadow: 0 2px 6px rgba(239,68,68,0.4);
        }

        @media (min-width: 768px) {
            .tf-profile-main {
                max-width: 650px;
                margin: 0 auto;
                padding: 20px 0;
            }
            .mobile-bottom-nav { display: none !important; }
        }
    </style>
</head>
<body>

    <!-- 1. HEADER (Purple Gradient) -->
    <header class="mobile-header-purple d-flex align-items-center justify-content-between">
        <a href="index.php" class="text-white text-decoration-none d-flex align-items-center gap-2">
            <span class="fs-3">🍔</span>
            <span class="fw-bold fs-4" style="letter-spacing: -0.5px;">Two<span class="text-warning">Food</span></span>
        </a>
        <div class="d-flex align-items-center gap-2">
            <a href="cart.php" class="text-white position-relative p-2 text-decoration-none" title="ตะกร้าสินค้า">
                <i class="bi bi-cart-fill fs-5"></i>
                <?php if ($cart_count > 0): ?>
                    <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:0.6rem;min-width:16px;">
                        <?= $cart_count; ?>
                    </span>
                <?php endif; ?>
            </a>
            <a href="my_orders.php" class="text-white position-relative p-2 text-decoration-none" title="ติดตามออเดอร์">
                <i class="bi bi-bell-fill fs-5"></i>
            </a>
        </div>
    </header>

    <!-- MAIN PROFILE CONTAINER -->
    <main class="tf-profile-main">

        <!-- 2. PROFILE CARD -->
        <div class="profile-hero-card">
            <div class="d-flex align-items-center gap-3">
                <div class="avatar-circle-wrap" onclick="triggerProfileImageSelect()" title="คลิกเพื่อเปลี่ยนรูปโปรไฟล์">
                    <div class="avatar-circle" id="avatarCircle">
                        <?php if (!empty($user_profile_img)): ?>
                            <img src="view_profile_img.php?user_id=<?= (int)$user_id; ?>&v=<?= time(); ?>" class="avatar-img" id="userAvatarImg" alt="รูปโปรไฟล์" onerror="this.style.display='none';">
                        <?php else: ?>
                            <i class="bi bi-person-fill" id="userAvatarIcon"></i>
                        <?php endif; ?>
                    </div>
                    <div class="avatar-camera-btn">
                        <i class="bi bi-camera-fill"></i>
                    </div>
                </div>
                <!-- Hidden File Input -->
                <input type="file" id="profileImageInput" accept="image/jpeg,image/png,image/jpg,image/webp" style="display:none;" onchange="handleProfileImageSelect(this)">

                <div>
                    <h4 class="fw-bold mb-0 text-white">ยินดีต้อนรับ</h4>
                    <div class="text-white-50 small mb-2"><?= htmlspecialchars($user_name); ?></div>
                    <span class="user-tier-badge" onclick="triggerProfileImageSelect()" style="cursor:pointer;" title="เปลี่ยนรูปโปรไฟล์">
                        <i class="bi bi-camera-fill text-warning me-1"></i> เปลี่ยนรูปโปรไฟล์
                    </span>
                </div>
            </div>
        </div>

        <!-- 3. USER STATISTICS -->
        <div class="user-stats-card d-flex align-items-center justify-content-between">
            <div class="d-flex align-items-center gap-3 flex-fill">
                <div class="stat-icon-circle">
                    <i class="bi bi-star-fill"></i>
                </div>
                <div>
                    <div class="text-muted small">คะแนนสะสม</div>
                    <div class="fw-bold text-dark fs-6">120 <span class="small font-normal">แต้ม</span></div>
                </div>
            </div>
            <div class="stat-divider"></div>
            <a href="my_orders.php" class="d-flex align-items-center gap-2 flex-fill text-decoration-none text-dark">
                <div class="stat-icon-circle">
                    <i class="bi bi-gift-fill"></i>
                </div>
                <div class="flex-grow-1">
                    <div class="text-muted small">รายการสั่งซื้อทั้งหมด</div>
                    <div class="fw-bold text-dark fs-6">12 <span class="small font-normal">รายการ</span></div>
                </div>
                <i class="bi bi-chevron-right text-muted me-1"></i>
            </a>
        </div>

        <!-- 4. ORDER HISTORY -->
        <div class="mt-4">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h2 class="section-header-title mb-0">ประวัติการสั่งซื้อ</h2>
                <a href="my_orders.php" class="text-decoration-none fw-semibold small" style="color: var(--primary-purple);">
                    ดูทั้งหมด <i class="bi bi-chevron-right"></i>
                </a>
            </div>

            <!-- Filter Tabs -->
            <div class="tabs-scroll-wrapper mb-3">
                <a href="#" class="filter-tab-pill active">ทั้งหมด</a>
                <a href="#" class="filter-tab-pill">กำลังจัดเตรียม</a>
                <a href="#" class="filter-tab-pill">กำลังจัดส่ง</a>
                <a href="#" class="filter-tab-pill">สำเร็จแล้ว</a>
            </div>

            <!-- 5. ORDER CARDS -->
            <?php if (!empty($db_orders)): ?>
                <?php foreach ($db_orders as $ord): ?>
                    <?php
                        $st_class = ($ord['status'] === 'completed') ? 'badge-status-completed' : 'badge-status-preparing';
                        $st_text  = ($ord['status'] === 'completed') ? 'สำเร็จแล้ว' : 'กำลังจัดเตรียม';
                        $default_img = 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';
                        $img_src  = getFoodImageUrl($ord['image'] ?? '', $default_img);
                        $date_str = date('d ก.ย. Y เวลา H:i น.', strtotime($ord['created_at']));
                    ?>
                    <div class="order-history-card">
                        <div class="d-flex gap-3 align-items-center">
                            <img src="<?= htmlspecialchars($img_src); ?>" 
                                 alt="Food" 
                                 class="order-food-img"
                                 onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                            <div class="flex-grow-1 min-w-0">
                                <div class="d-flex justify-content-between align-items-start mb-1 gap-2">
                                    <h6 class="fw-bold text-dark mb-0 text-truncate" style="max-width: 180px;"><?= htmlspecialchars($ord['food_name']); ?></h6>
                                    <span class="<?= $st_class; ?>"><?= $st_text; ?></span>
                                </div>
                                <div class="text-muted small mb-1"><?= $ord['quantity']; ?> รายการ | <?= number_format($ord['price'], 2); ?> ฿</div>
                                <div class="d-flex justify-content-between align-items-center mt-2">
                                    <span class="text-muted small"><i class="bi bi-calendar3 me-1"></i> <?= $date_str; ?></span>
                                    <span class="fw-bold text-dark fs-6"><?= number_format($ord['total_amount'], 2); ?> ฿</span>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <?php foreach ($sample_orders as $item): ?>
                    <div class="order-history-card">
                        <div class="d-flex gap-3 align-items-center">
                            <img src="<?= $item['image']; ?>" 
                                 alt="<?= htmlspecialchars($item['title']); ?>" 
                                 class="order-food-img"
                                 onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                            <div class="flex-grow-1 min-w-0">
                                <div class="d-flex justify-content-between align-items-start mb-1 gap-2">
                                    <h6 class="fw-bold text-dark mb-0 text-truncate" style="max-width: 180px;"><?= htmlspecialchars($item['title']); ?></h6>
                                    <span class="<?= ($item['status_type'] === 'completed') ? 'badge-status-completed' : 'badge-status-preparing'; ?>">
                                        <?= $item['status']; ?>
                                    </span>
                                </div>
                                <div class="text-muted small mb-1"><?= $item['qty_info']; ?></div>
                                <div class="d-flex justify-content-between align-items-center mt-2">
                                    <span class="text-muted small"><i class="bi bi-calendar3 me-1"></i> <?= $item['datetime']; ?></span>
                                    <span class="fw-bold text-dark fs-6"><?= $item['price']; ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- 6. ACCOUNT MENU -->
        <div class="mt-4">
            <h2 class="section-header-title mb-3">เมนูจัดการบัญชี</h2>
            <div class="account-menu-card">
                <a href="javascript:void(0)" onclick="triggerProfileImageSelect()" class="account-menu-item">
                    <div class="d-flex align-items-center gap-3">
                        <div class="menu-icon-circle">
                            <i class="bi bi-camera-fill"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">เปลี่ยนรูปโปรไฟล์</div>
                            <div class="text-muted small" style="font-size:0.75rem;">อัปโหลดรูปภาพใหม่สำหรับบัญชีของคุณ</div>
                        </div>
                    </div>
                    <i class="bi bi-chevron-right text-muted"></i>
                </a>
                <a href="my_orders.php" class="account-menu-item">
                    <div class="d-flex align-items-center gap-3">
                        <div class="menu-icon-circle">
                            <i class="bi bi-bell-fill"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">การแจ้งเตือน</div>
                            <div class="text-muted small" style="font-size:0.75rem;">จัดการการแจ้งเตือนและโปรโมชั่น</div>
                        </div>
                    </div>
                    <i class="bi bi-chevron-right text-muted"></i>
                </a>
                <a href="javascript:void(0)" onclick="openGeneralChat()" class="account-menu-item">
                    <div class="d-flex align-items-center gap-3">
                        <div class="menu-icon-circle">
                            <i class="bi bi-question-circle-fill"></i>
                        </div>
                        <div>
                            <div class="fw-bold text-dark">ช่วยเหลือ / ติดต่อเรา</div>
                            <div class="text-muted small" style="font-size:0.75rem;">สอบถามเรื่องทั่วไป หรือแอดมิน TwoFood</div>
                        </div>
                    </div>
                    <i class="bi bi-chevron-right text-muted"></i>
                </a>
            </div>
        </div>

        <!-- 7. LOGOUT -->
        <div class="my-4">
            <a href="logout.php" class="btn-logout-custom shadow-sm">
                <i class="bi bi-box-arrow-right fs-5"></i> ออกจากระบบ
            </a>
        </div>

    </main>

    <!-- 8. BOTTOM NAVIGATION -->
    <nav class="mobile-bottom-nav">
        <a href="index.php" class="mobile-nav-item">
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
        <a href="profile.php" class="mobile-nav-item active">
            <i class="bi bi-person-fill"></i>
            <span>โปรไฟล์</span>
        </a>
    </nav>

    <!-- ===== Profile Image Preview & Save Modal ===== -->
    <div class="modal fade" id="avatarPreviewModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered" style="max-width:380px;">
            <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
                <div style="background:linear-gradient(135deg,#4c1d95,#7c3aed);color:#fff;padding:16px 20px;" class="d-flex align-items-center justify-content-between">
                    <h5 class="fw-bold m-0 fs-6 d-flex align-items-center gap-2">
                        <i class="bi bi-camera-fill text-warning"></i> เปลี่ยนรูปโปรไฟล์
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4 text-center">
                    <div class="position-relative d-inline-block mb-3">
                        <img id="previewAvatarImage" src="" alt="ตัวอย่างรูปโปรไฟล์" style="width:130px;height:130px;border-radius:50%;object-fit:cover;border:4px solid #7C3AED;box-shadow:0 8px 24px rgba(124,58,237,0.3);">
                    </div>
                    <div id="previewFileName" class="fw-bold text-dark small text-truncate" style="max-width:280px;margin:0 auto;"></div>
                    <div id="previewFileSize" class="text-muted small mt-1"></div>
                    <div id="uploadAlertMsg" class="alert alert-danger py-2 mt-3 mb-0 small d-none"></div>
                </div>
                <div class="modal-footer bg-light border-0 p-3 justify-content-between">
                    <button type="button" class="btn btn-outline-secondary rounded-pill px-4 fw-semibold small" data-bs-dismiss="modal">
                        ยกเลิก
                    </button>
                    <button type="button" class="btn rounded-pill px-4 fw-bold text-white shadow-sm small" id="btnSaveProfileImg" onclick="uploadProfileImage()" style="background:linear-gradient(135deg,#7C3AED,#EC4899);">
                        <i class="bi bi-cloud-arrow-up-fill me-1"></i> บันทึกรูปภาพ
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        let selectedProfileFile = null;

        function triggerProfileImageSelect() {
            document.getElementById('profileImageInput').click();
        }

        function handleProfileImageSelect(input) {
            if (!input.files || !input.files[0]) return;
            const file = input.files[0];

            // Client side validation
            const allowedTypes = ['image/jpeg', 'image/png', 'image/jpg', 'image/webp'];
            if (!allowedTypes.includes(file.type.toLowerCase())) {
                showToastError('กรุณาเลือกไฟล์รูปภาพประเภท JPG, PNG หรือ WEBP เท่านั้น');
                input.value = '';
                return;
            }

            if (file.size > 5 * 1024 * 1024) {
                showToastError('ขนาดไฟล์ต้องไม่เกิน 5 MB');
                input.value = '';
                return;
            }

            selectedProfileFile = file;

            const reader = new FileReader();
            reader.onload = function(e) {
                document.getElementById('previewAvatarImage').src = e.target.result;
                document.getElementById('previewFileName').textContent = file.name;
                document.getElementById('previewFileSize').textContent = (file.size / (1024 * 1024)).toFixed(2) + ' MB';
                document.getElementById('uploadAlertMsg').classList.add('d-none');

                const previewModal = new bootstrap.Modal(document.getElementById('avatarPreviewModal'));
                previewModal.show();
            };
            reader.readAsDataURL(file);
        }

        function uploadProfileImage() {
            if (!selectedProfileFile) return;

            const saveBtn = document.getElementById('btnSaveProfileImg');
            const alertMsg = document.getElementById('uploadAlertMsg');

            saveBtn.disabled = true;
            saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>กำลังบันทึก...';
            alertMsg.classList.add('d-none');

            const formData = new FormData();
            formData.append('profile_image', selectedProfileFile);
            formData.append('csrf_token', '<?= csrf_token(); ?>');

            fetch('upload_profile_img.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                saveBtn.disabled = false;
                saveBtn.innerHTML = '<i class="bi bi-cloud-arrow-up-fill me-1"></i> บันทึกรูปภาพ';

                if (data.success) {
                    // Update profile avatar image on page
                    const avatarCircle = document.getElementById('avatarCircle');
                    const sep = data.image_url.includes('?') ? '&' : '?';
                    const newUrl = data.image_url + sep + 'v=' + new Date().getTime();
                    avatarCircle.textContent = '';
                    const imgEl = document.createElement('img');
                    imgEl.src = newUrl;
                    imgEl.className = 'avatar-img';
                    imgEl.id = 'userAvatarImg';
                    imgEl.alt = 'รูปโปรไฟล์';
                    avatarCircle.appendChild(imgEl);

                    // Close modal
                    const modalEl = document.getElementById('avatarPreviewModal');
                    const modalInstance = bootstrap.Modal.getInstance(modalEl);
                    if (modalInstance) modalInstance.hide();

                    showToastSuccess(data.message || 'บันทึกรูปโปรไฟล์สำเร็จ!');
                    document.getElementById('profileImageInput').value = '';
                    selectedProfileFile = null;
                } else {
                    alertMsg.textContent = data.message || 'เกิดข้อผิดพลาดในการอัปโหลด';
                    alertMsg.classList.remove('d-none');
                }
            })
            .catch(err => {
                saveBtn.disabled = false;
                saveBtn.innerHTML = '<i class="bi bi-cloud-arrow-up-fill me-1"></i> บันทึกรูปภาพ';
                alertMsg.textContent = 'เกิดข้อผิดพลาดในการเชื่อมต่อเซิร์ฟเวอร์';
                alertMsg.classList.remove('d-none');
            });
        }

        function showToastSuccess(msg) {
            let toast = document.getElementById('profileToastNotification');
            if (!toast) {
                toast = document.createElement('div');
                toast.id = 'profileToastNotification';
                toast.style.cssText = 'position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:linear-gradient(135deg,#7C3AED,#EC4899);color:#fff;padding:12px 24px;border-radius:999px;font-weight:700;font-size:0.88rem;box-shadow:0 6px 20px rgba(124,58,237,0.4);z-index:9999;transition:all 0.3s ease;display:flex;align-items:center;gap:8px;';
                document.body.appendChild(toast);
            }
            toast.innerHTML = '<i class="bi bi-check-circle-fill text-warning"></i> ' + msg;
            toast.style.opacity = '1';
            toast.style.transform = 'translate(-50%, 0)';
            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transform = 'translate(-50%, 20px)';
            }, 3500);
        }

        function showToastError(msg) {
            let toast = document.getElementById('profileToastNotification');
            if (!toast) {
                toast = document.createElement('div');
                toast.id = 'profileToastNotification';
                toast.style.cssText = 'position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:linear-gradient(135deg,#EF4444,#DC2626);color:#fff;padding:12px 24px;border-radius:999px;font-weight:700;font-size:0.88rem;box-shadow:0 6px 20px rgba(239,68,68,0.4);z-index:9999;transition:all 0.3s ease;display:flex;align-items:center;gap:8px;';
                document.body.appendChild(toast);
            }
            toast.innerHTML = '<i class="bi bi-exclamation-triangle-fill"></i> ' + msg;
            toast.style.opacity = '1';
            toast.style.transform = 'translate(-50%, 0)';
            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transform = 'translate(-50%, 20px)';
            }, 3500);
        }
    </script>
    <script src="assets/js/chat.js"></script>
</body>
</html>
