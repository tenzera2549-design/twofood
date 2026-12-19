<?php
session_start();
require_once 'condb.php';

// ดึงเฉพาะเมนูที่เปิดแสดงผล (is_available = 1) เท่านั้น
try {
    $conn->exec("ALTER TABLE foods ADD COLUMN IF NOT EXISTS category ENUM('main','drink','dessert','snack') NOT NULL DEFAULT 'main'");
} catch (Exception $e) { /* column อาจมีอยู่แล้ว */ }

$stmt_foods = $conn->prepare("SELECT * FROM foods WHERE is_available = 1 ORDER BY food_id DESC");
$stmt_foods->execute();
$foods = $stmt_foods->fetchAll(PDO::FETCH_ASSOC);

// คำนวณจำนวนสินค้าในตะกร้า
$cart_count = 0;
if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) {
        $cart_count += $qty;
    }
}

// ดึง TOP 5 Tier List ลูกค้า VIP (ปรับขนาดให้กระชับ Space-Efficient)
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
        GROUP BY o.user_id, display_name
        ORDER BY total_spent DESC
        LIMIT 5
    ");
    $vip_customers = $stmt_vip->fetchAll(PDO::FETCH_ASSOC);
    $max_spent_idx = !empty($vip_customers) ? (float)$vip_customers[0]['total_spent'] : 1;
} catch (Exception $e) {
    $vip_customers = [];
    $max_spent_idx = 1;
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
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        /* ===== HERO BANNER DESIGN ===== */
        .hero-banner-new {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 50%, #334155 100%);
            border-radius: 28px;
            padding: 40px 24px;
            color: #fff;
            box-shadow: 0 12px 32px rgba(15, 23, 42, 0.25);
            position: relative;
            overflow: hidden;
        }
        .hero-banner-new::before {
            content: '';
            position: absolute;
            top: -40%; right: -20%;
            width: 300px; height: 300px;
            background: radial-gradient(circle, rgba(239, 68, 68, 0.35) 0%, rgba(239, 68, 68, 0) 70%);
            border-radius: 50%;
            pointer-events: none;
        }
        .hero-search-box {
            background: rgba(255, 255, 255, 0.95);
            border-radius: 999px;
            padding: 6px 8px 6px 20px;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.2);
            max-width: 580px;
            margin: 0 auto;
            display: flex;
            align-items: center;
        }
        .hero-search-box input {
            border: none;
            outline: none;
            background: transparent;
            font-size: 1rem;
            width: 100%;
            color: #1e293b;
            font-family: 'Prompt', sans-serif;
        }

        .random-mode-btn {
            background: none; border: none; cursor: pointer; border-radius: 999px; padding: 6px 14px;
            font-family: 'Prompt', sans-serif; font-size: .82rem; font-weight: 600; color: #cbd5e1;
            transition: all .2s; white-space: nowrap;
        }
        .random-mode-btn.active {
            background: #ef4444; color: #fff; box-shadow: 0 2px 8px rgba(239,68,68,.35);
        }
        .random-mode-btn:hover:not(.active) { background: rgba(255,255,255,.15); color: #fff; }

        /* ===== CATEGORY FILTER PILLS ===== */
        .cat-filter-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
            overflow-x: auto;
            padding-bottom: 6px;
        }
        .cat-pill-btn {
            background: #fff;
            border: 1.5px solid #e2e8f0;
            border-radius: 999px;
            padding: 8px 18px;
            font-size: .88rem;
            font-weight: 600;
            color: #475569;
            cursor: pointer;
            transition: all .2s ease;
            white-space: nowrap;
        }
        .cat-pill-btn:hover { background: #f8fafc; border-color: #cbd5e1; color: #1e293b; }
        .cat-pill-btn.active {
            background: #ef4444;
            border-color: #ef4444;
            color: #fff;
            box-shadow: 0 4px 14px rgba(239, 68, 68, 0.3);
        }

        /* ===== FOOD CARD DESIGN ===== */
        .food-item-card .food-card {
            border: 1.5px solid #e2e8f0;
            border-radius: 22px;
            overflow: hidden;
            background: #fff;
            transition: all .3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .food-item-card .food-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.1);
            border-color: #fca5a5;
        }
        .food-img-container {
            position: relative;
            overflow: hidden;
            height: 200px;
        }
        .food-img-container img {
            width: 100%; height: 100%;
            object-fit: cover;
            transition: transform .4s ease;
        }
        .food-item-card .food-card:hover .food-img-container img {
            transform: scale(1.08);
        }
        .price-badge-overlay {
            position: absolute;
            bottom: 12px; right: 12px;
            background: rgba(15, 23, 42, 0.85);
            backdrop-filter: blur(6px);
            color: #fff;
            font-weight: 800;
            font-size: 1.05rem;
            padding: 5px 14px;
            border-radius: 999px;
            box-shadow: 0 4px 12px rgba(0,0,0,.2);
            font-family: monospace;
        }
        .cat-badge-overlay {
            position: absolute;
            top: 12px; left: 12px;
            background: #fff;
            color: #334155;
            font-weight: 700;
            font-size: .75rem;
            padding: 4px 12px;
            border-radius: 999px;
            box-shadow: 0 2px 8px rgba(0,0,0,.12);
        }

        /* ===== MICRO LEADERBOARD DESIGN (ย่อขนาดให้เล็ก กระชับ และซ่อนยอดเงิน) ===== */
        .micro-leaderboard-card {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            border-radius: 18px;
            padding: 16px 20px;
            color: #fff;
            box-shadow: 0 6px 20px rgba(0,0,0,.15);
            margin-top: 24px;
        }
        .micro-rank-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: rgba(255,255,255,0.05);
            border: 1px solid rgba(255,255,255,0.07);
            border-radius: 10px;
            padding: 6px 12px;
            transition: background .2s;
        }
        .micro-rank-row:hover {
            background: rgba(255,255,255,0.1);
        }
        .micro-avatar {
            width: 24px; height: 24px;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-weight: 800; font-size: .7rem; color: #fff;
            flex-shrink: 0;
        }
    </style>
</head>
<body>

    <!-- Navbar -->
    <nav class="navbar navbar-expand-lg navbar-custom sticky-top shadow-sm py-3">
        <div class="container">
            <a class="navbar-brand navbar-brand-logo" href="index.php">
                <span class="fs-2">🍔</span>
                <span>Two<span style="color: var(--dark);">Food</span></span>
            </a>
            
            <button class="navbar-toggler border-0 shadow-none" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto ms-lg-4 mb-2 mb-lg-0">
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom fw-semibold text-danger active" href="index.php"><i class="bi bi-house-door-fill me-1"></i> หน้าแรก</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="my_orders.php"><i class="bi bi-clock-history me-1"></i> ติดตามออเดอร์</a>
                    </li>
                    <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                        <li class="nav-item">
                            <a class="nav-link nav-link-custom text-danger fw-bold" href="admin_orders.php"><i class="bi bi-receipt-cutoff me-1"></i> ระบบออเดอร์ห้องครัว</a>
                        </li>
                    <?php endif; ?>
                </ul>

                <div class="d-flex align-items-center gap-3">

                    <?php if (isset($_SESSION['user_id'])): ?>
                    <!-- Notification Bell -->
                    <div class="position-relative" id="notif-bell-wrap">
                        <button id="notif-bell-btn" onclick="toggleNotifCenter()" title="การแจ้งเตือน"
                            style="background:none;border:none;cursor:pointer;position:relative;padding:6px 10px;border-radius:12px;transition:background .2s;"
                            onmouseover="this.style.background='rgba(0,0,0,.06)'" onmouseout="this.style.background='none'">
                            <i class="bi bi-bell-fill fs-5 text-dark"></i>
                            <span id="notif-unread-dot" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;min-width:16px;display:none;">0</span>
                        </button>
                        <!-- Notification Dropdown -->
                        <div id="notif-center" style="display:none;position:absolute;right:0;top:calc(100% + 8px);width:320px;background:#fff;border-radius:16px;box-shadow:0 8px 32px rgba(0,0,0,.15);z-index:9999;font-family:'Prompt',sans-serif;overflow:hidden;">
                            <div style="background:linear-gradient(135deg,#ef4444,#dc2626);color:#fff;padding:12px 16px;font-weight:700;font-size:.95rem;display:flex;align-items:center;justify-content:space-between;">
                                <span><i class="bi bi-bell-fill me-2"></i>การแจ้งเตือนออเดอร์</span>
                                <button onclick="clearNotifHistory()" style="background:rgba(255,255,255,.2);border:none;color:#fff;border-radius:8px;padding:2px 8px;font-size:.72rem;cursor:pointer;">ล้าง</button>
                            </div>
                            <div id="notif-list" style="max-height:340px;overflow-y:auto;padding:8px 0;">
                                <div class="text-center py-4 text-muted small" id="notif-empty"><i class="bi bi-check2-all d-block fs-3 mb-1"></i>ยังไม่มีการแจ้งเตือน</div>
                            </div>
                            <div style="border-top:1px solid #f1f5f9;padding:8px 16px;text-align:center;">
                                <a href="my_orders.php" style="font-size:.82rem;color:#ef4444;text-decoration:none;font-weight:600;">ดูประวัติออเดอร์ทั้งหมด →</a>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <a href="cart.php" class="btn btn-accent-custom d-flex align-items-center gap-2 position-relative">
                        <i class="bi bi-cart-fill fs-5"></i>
                        <span>ตะกร้าสินค้า</span>
                        <?php if ($cart_count > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger shadow-sm pulse-badge">
                                <?= $cart_count; ?>
                            </span>
                        <?php endif; ?>
                    </a>
                    
                    <?php if (isset($_SESSION['user_id'])): ?>
                        <div class="dropdown">
                            <button class="btn btn-outline-dark dropdown-toggle rounded-pill px-3 py-2 fw-semibold d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown">
                                <div class="bg-danger text-white rounded-circle d-flex align-items-center justify-content-center" style="width: 28px; height: 28px; font-size: 0.85rem;">
                                    <?= mb_substr($_SESSION['fullname'] ?? 'U', 0, 1, 'UTF-8'); ?>
                                </div>
                                <span><?= htmlspecialchars($_SESSION['fullname'] ?? 'ผู้ใช้งาน'); ?></span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0 rounded-4 mt-2">
                                <li><a class="dropdown-item py-2" href="my_orders.php"><i class="bi bi-receipt me-2 text-danger"></i> ประวัติการสั่งซื้อ</a></li>
                                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                                    <li><a class="dropdown-item py-2 text-danger fw-semibold" href="admin_orders.php"><i class="bi bi-receipt-cutoff me-2"></i> ระบบจัดการออเดอร์ห้องครัว</a></li>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item py-2 text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i> ออกจากระบบ</a></li>
                            </ul>
                        </div>
                    <?php else: ?>
                        <a href="login.php" class="btn btn-outline-danger rounded-pill px-4 fw-semibold">เข้าสู่ระบบ</a>
                        <a href="register.php" class="btn btn-primary-custom rounded-pill px-4">สมัครสมาชิก</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </nav>

    <!-- เนื้อหาหลัก -->
    <div class="container my-4 main-content">
        
        <!-- Hero Banner ต้อนรับ (ออกแบบใหม่ สวยหรู สไตล์โมเดิร์น) -->
        <div class="hero-banner-new text-center my-2">
            <span class="badge bg-white text-danger fw-bold px-3 py-2 rounded-pill mb-3 shadow-sm" style="font-size:.82rem;">
                🔥 TwoFood สั่งง่าย ได้ไว ร้อนๆ ทุกจาน
            </span>
            <h1 class="display-5 fw-extrabold mb-2" style="font-weight:800;">อร่อยทันใจ สั่งได้ทุกเมนู</h1>
            <p class="fs-6 mb-4 text-white-50">คัดสรรวัตถุดิบสดใหม่ ปรุงร้อนพร้อมเสิร์ฟถึงมือคุณ</p>
            
            <!-- Live Search Bar -->
            <div class="hero-search-box mb-4">
                <i class="bi bi-search text-muted fs-5 me-2"></i>
                <input type="text" id="foodSearchInput" placeholder="ค้นหาเมนูอาหารจานโปรด..." onkeyup="filterFoods()">
                <button class="btn btn-primary-custom rounded-pill px-4 ms-2" onclick="filterFoods()">ค้นหา</button>
            </div>

            <!-- ปุ่มสุ่มเมนูอาหาร + Mode selector -->
            <div class="d-flex flex-column align-items-center gap-3">
                <div style="background:rgba(255,255,255,.12);border-radius:999px;padding:4px;display:inline-flex;gap:4px;" id="randomModeTabs">
                    <button class="random-mode-btn active" data-mode="all" onclick="setRandomMode('all',this)">🍽️ ทั้งหมด</button>
                    <button class="random-mode-btn" data-mode="main" onclick="setRandomMode('main',this)">🍚 ของคาว</button>
                    <button class="random-mode-btn" data-mode="drink" onclick="setRandomMode('drink',this)">🥤 น้ำ</button>
                    <button class="random-mode-btn" data-mode="dessert" onclick="setRandomMode('dessert',this)">🧁 ของหวาน</button>
                    <button class="random-mode-btn" data-mode="snack" onclick="setRandomMode('snack',this)">🍟 สแน็ค</button>
                </div>
                <button class="btn btn-warning rounded-pill px-5 py-2 fw-bold shadow-lg text-dark d-flex align-items-center gap-2" onclick="startRandomSpinner()">
                    <i class="bi bi-dice-5-fill fs-5"></i> คิดไม่ออก? ให้เราสุ่มให้!
                </button>
            </div>
        </div>

        <!-- Filter & Header -->
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center my-4 gap-3">
            <div>
                <h3 class="fw-bold m-0 border-start border-4 border-danger ps-3" style="color:#1e293b;">เมนูอาหารทั้งหมด</h3>
                <small class="text-muted ps-3">เลือกชิมเมนูอร่อยทำสดใหม่ได้เลย</small>
            </div>
            
            <div class="cat-filter-wrap">
                <button class="cat-pill-btn category-pill active" onclick="filterCategory('all', this)">🍽️ ทั้งหมด</button>
                <button class="cat-pill-btn category-pill" onclick="filterCategory('main', this)">🍚 ของคาว</button>
                <button class="cat-pill-btn category-pill" onclick="filterCategory('drink', this)">🥤 น้ำ / เครื่องดื่ม</button>
                <button class="cat-pill-btn category-pill" onclick="filterCategory('dessert', this)">🧁 ของหวาน</button>
                <button class="cat-pill-btn category-pill" onclick="filterCategory('snack', this)">🍟 สแน็ค / ทานเล่น</button>
            </div>
        </div>

        <!-- รายการอาหาร Grid -->
        <div class="row g-4" id="foodGrid">
            <?php if (count($foods) > 0): ?>
                <?php 
                $cat_labels = [
                    'main' => '🍚 ของคาว',
                    'drink' => '🥤 เครื่องดื่ม',
                    'dessert' => '🧁 ของหวาน',
                    'snack' => '🍟 สแน็ค',
                ];
                foreach ($foods as $food): 
                    $cat_code = $food['category'] ?? 'main';
                    $cat_title = $cat_labels[$cat_code] ?? '🍽️ เมนูทั่วไป';
                ?>
                    <div class="col-12 col-sm-6 col-lg-4 food-item-card" data-name="<?= mb_strtolower(htmlspecialchars($food['food_name']), 'UTF-8'); ?>" data-category="<?= htmlspecialchars($cat_code); ?>">
                        <div class="card h-100 food-card shadow-sm border-0">
                            <div class="food-img-container">
                                <img src="<?= !empty($food['image']) ? 'uploads/' . htmlspecialchars($food['image']) : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop'; ?>" 
                                     alt="<?= htmlspecialchars($food['food_name']); ?>"
                                     onerror="this.onerror=null; this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop';">
                                <span class="cat-badge-overlay"><?= $cat_title ?></span>
                                <div class="price-badge-overlay">
                                    <?= number_format($food['price'], 2); ?> ฿
                                </div>
                            </div>
                            
                            <div class="card-body d-flex flex-column p-4">
                                <h5 class="card-title fw-bold text-dark mb-2"><?= htmlspecialchars($food['food_name']); ?></h5>
                                <p class="card-text text-muted small mb-3 flex-grow-1">
                                    <?= htmlspecialchars(!empty($food['description']) ? $food['description'] : 'อาหารอร่อย สดใหม่ ทำสดๆ ร้อนๆ ทุกวัน'); ?>
                                </p>
                                
                                <div class="pt-3 border-top d-flex justify-content-between align-items-center">
                                    <span class="text-success small fw-semibold"><i class="bi bi-check-circle-fill me-1"></i> พร้อมเสิร์ฟ</span>
                                    <a href="cart_add.php?id=<?= $food['food_id']; ?>" class="btn btn-primary-custom px-3 py-2 fs-6 rounded-pill">
                                        <i class="bi bi-cart-plus-fill me-1"></i> เพิ่มลงตะกร้า
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="col-12 text-center py-5">
                    <div class="p-5 bg-white rounded-4 shadow-sm">
                        <i class="bi bi-emoji-frown fs-1 text-muted"></i>
                        <p class="text-muted fs-5 mt-2">ขณะนี้ยังไม่มีเมนูอาหารเปิดขาย</p>
                    </div>
                </div>
            <?php endif; ?>
        </div> <!-- ปิด row -->

        <!-- ==================== MICRO LEADERBOARD (ย่อขนาดให้เล็ก กระชับ และซ่อนยอดเงิน) ==================== -->
        <?php if (!empty($vip_customers)): ?>
        <div class="micro-leaderboard-card">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="fs-5">🏆</span>
                    <h6 class="fw-bold m-0 text-white" style="font-size:.9rem;">VIP Leaderboard <span class="text-white-50 ms-1 fw-normal" style="font-size:.75rem;">(นักสั่งสูงสุดประจำร้าน)</span></h6>
                </div>
                <span class="badge bg-warning text-dark fw-bold rounded-pill px-2 py-1" style="font-size:.68rem;">TOP 5</span>
            </div>

            <!-- List 5 อันดับ แบบแถวเล็กเรียว ไม่บอกจำนวนเงิน -->
            <div class="d-flex flex-column gap-1">
                <?php foreach ($vip_customers as $i => $customer):
                    $rank = $i + 1;
                    $tier = getTierBadge($rank);
                    $letter = mb_substr($customer['display_name'], 0, 1, 'UTF-8');
                    $is_me = isset($_SESSION['user_id']) && $_SESSION['user_id'] == $customer['user_id'];
                    $rank_emojis = ['1' => '🥇', '2' => '🥈', '3' => '🥉'];
                    $rank_icon = $rank_emojis[$rank] ?? "#{$rank}";
                ?>
                <div class="micro-rank-row">
                    <div class="d-flex align-items-center gap-2 min-w-0">
                        <span class="fw-bold text-warning" style="width:20px;text-align:center;font-size:.85rem;"><?= $rank_icon ?></span>
                        <div class="micro-avatar" style="<?= $tier['av'] ?>"><?= htmlspecialchars($letter) ?></div>
                        <span class="fw-bold text-white small text-truncate" style="max-width:180px;"><?= htmlspecialchars($customer['display_name']) ?></span>
                        <span class="badge <?= $tier['class'] ?>" style="font-size:.6rem;"><?= $tier['label'] ?></span>
                        <?php if ($is_me): ?>
                            <span class="badge bg-danger rounded-pill px-2" style="font-size:.58rem;">คุณ</span>
                        <?php endif; ?>
                    </div>
                    <div class="flex-shrink-0 text-end">
                        <span class="badge text-white-50" style="font-size:.7rem;font-weight:600;background:rgba(255,255,255,0.08);padding:3px 10px;border-radius:999px;">
                            <?= $customer['total_orders'] ?> ออเดอร์
                        </span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Section: รีวิวจากลูกค้าจริง (Customer Feedback) -->
        <div class="my-5 pt-2">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
                <div>
                    <h3 class="fw-bold m-0 border-start border-4 border-warning ps-3">⭐ เสียงตอบรับจากลูกค้า</h3>
                    <small class="text-muted ps-3">ความประทับใจจริงจากผู้ใช้งาน TwoFood</small>
                </div>
                <div class="badge bg-warning text-dark px-3 py-2 rounded-pill fs-6 fw-bold shadow-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-star-fill text-dark"></i> คะแนนเฉลี่ยร้านค้า <?= $store_avg_rating; ?> / 5.0 (<?= $store_review_count; ?> รีวิว)
                </div>
            </div>

            <?php if (count($recent_reviews) > 0): ?>
                <div class="row g-3">
                    <?php foreach ($recent_reviews as $rev): ?>
                        <div class="col-12 col-md-6 col-lg-4">
                            <div class="card h-100 border-0 shadow-sm rounded-4 p-3 bg-white">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold text-dark fs-6"><i class="bi bi-person-circle text-danger me-1"></i> <?= htmlspecialchars($rev['display_name']); ?></span>
                                    <span class="badge bg-warning-subtle text-dark border border-warning px-2 py-1 rounded-pill small fw-bold">
                                        ⭐ <?= $rev['rating']; ?>/5
                                    </span>
                                </div>
                                <p class="card-text text-muted small flex-grow-1 mb-2">
                                    "<?= htmlspecialchars(!empty($rev['comment']) ? $rev['comment'] : 'อาหารอร่อย รวดเร็ว ประทับใจมากครับ'); ?>"
                                </p>
                                <small class="text-muted text-end d-block" style="font-size: 0.75rem;">
                                    <?= date('d/m/Y', strtotime($rev['created_at'])); ?>
                                </small>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="card border-0 shadow-sm rounded-4 p-4 text-center bg-white text-muted">
                    <i class="bi bi-star fs-2 text-warning d-block mb-2"></i>
                    ยังไม่มีรีวิว ร่วมสั่งอาหารและแบ่งปันความประทับใจได้เลยครับ!
                </div>
            <?php endif; ?>
        </div>

    </div> <!-- ปิด container -->

    <!-- Footer -->
    <footer class="py-4 text-center mt-5" style="background:#0f172a;color:#fff;">
        <div class="container">
            <div class="mb-2">
                <span class="fw-bold fs-4 text-white">🍔 TwoFood</span>
            </div>
            <p class="small text-white-50 mb-2">บริการสั่งอาหารออนไลน์ สะดวก รวดเร็ว อร่อยถูกใจทุกมื้อ</p>
            <small class="text-white-50">&copy; <?= date('Y'); ?> TwoFood. All rights reserved.</small>
        </div>
    </footer>

    <!-- ==================== Random Food Spinner Modal ==================== -->
    <div class="modal fade" id="randomFoodModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 border-0 shadow-lg overflow-hidden">
                <div class="modal-header bg-danger text-white border-0 py-3">
                    <h5 class="modal-title fw-bold m-0"><i class="bi bi-dice-5-fill me-2"></i> สุ่มเมนูอาหารทานวันนี้ <span id="randomModeLabel" class="ms-1 opacity-75" style="font-size:.8rem;font-weight:400;"></span></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                
                <div class="modal-body text-center p-4">
                    <!-- Spinning Roulette View -->
                    <div id="spinnerBox" class="py-4">
                        <div class="spinner-border text-danger mb-3" style="width: 3.5rem; height: 3.5rem;" role="status"></div>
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
                            <img id="resultImage" src="" class="card-img-top" style="height: 200px; object-fit: cover;">
                            <div class="card-body p-4 text-start">
                                <h4 id="resultTitle" class="fw-bold text-dark mb-1"></h4>
                                <p id="resultDesc" class="text-muted small mb-3"></p>
                                <div class="fs-3 fw-bold text-danger" id="resultPrice"></div>
                            </div>
                        </div>

                        <div class="d-grid gap-2">
                            <a id="resultAddToCartBtn" href="#" class="btn btn-primary-custom py-3 fs-5 fw-bold rounded-pill shadow">
                                <i class="bi bi-cart-plus-fill me-2"></i> เพิ่มลงตะกร้าทันที!
                            </a>
                            <button class="btn btn-outline-secondary rounded-pill py-2 fw-semibold" onclick="spinFoodRoulette()">
                                <i class="bi bi-arrow-clockwise me-1"></i> สุ่มใหม่อีกรอบ
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <!-- Client-side filter & randomizer scripts -->
    <script>
        const availableFoods = <?= json_encode($foods); ?>;
        let currentRandomMode = 'all';

        function filterFoods() {
            const input = document.getElementById('foodSearchInput').value.toLowerCase();
            const foodCards = document.querySelectorAll('.food-item-card');
            foodCards.forEach(card => {
                const name = card.getAttribute('data-name');
                card.style.display = name.includes(input) ? 'block' : 'none';
            });
        }

        function filterCategory(cat, element) {
            document.querySelectorAll('.cat-pill-btn').forEach(pill => pill.classList.remove('active'));
            element.classList.add('active');
            const foodCards = document.querySelectorAll('.food-item-card');
            foodCards.forEach(card => {
                if (cat === 'all') {
                    card.style.display = 'block';
                } else {
                    card.style.display = (card.getAttribute('data-category') === cat) ? 'block' : 'none';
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
                const modeNames = {all:'ทั้งหมด', main:'ของคาว', drink:'น้ำ', dessert:'ของหวาน', snack:'สแน็ค'};
                alert('ไม่มีเมนูในหมวด ' + (modeNames[currentRandomMode]||currentRandomMode) + ' ในระบบเลย');
                return;
            }
            if (!randomModalInstance) {
                randomModalInstance = new bootstrap.Modal(document.getElementById('randomFoodModal'));
            }
            const modeEmoji = {all:'🍽️ ทั้งหมด', main:'🍚 ของคาว', drink:'🥤 น้ำ', dessert:'🧁 ของหวาน', snack:'🍟 สแน็ค'};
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
                spinnerImage.src = currentFood.image ? 'uploads/' + currentFood.image : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop';
                counter++;
                if (counter >= maxCycles) {
                    clearInterval(timer);
                    showWinnerFood(currentFood);
                }
            }, 80);
        }

        function showWinnerFood(food) {
            document.getElementById('spinnerBox').classList.add('d-none');
            const resultBox = document.getElementById('resultBox');
            document.getElementById('resultImage').src = food.image ? 'uploads/' + food.image : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop';
            document.getElementById('resultTitle').innerText = food.food_name;
            document.getElementById('resultDesc').innerText = food.description || 'อาหารอร่อย สดใหม่ ทำสดๆ ร้อนๆ ทุกวัน';
            document.getElementById('resultPrice').innerText = parseFloat(food.price).toFixed(2) + ' ฿';
            document.getElementById('resultAddToCartBtn').href = 'cart_add.php?id=' + food.food_id;
            resultBox.classList.remove('d-none');
        }

        // ===== Notification Center =====
        const NOTIF_STORAGE_KEY = 'twofood_notif_history';
        let notifOpen = false;

        function toggleNotifCenter() {
            const center = document.getElementById('notif-center');
            notifOpen = !notifOpen;
            center.style.display = notifOpen ? 'block' : 'none';
            if (notifOpen) {
                renderNotifList();
                localStorage.setItem('twofood_notif_unread', '0');
                updateNotifDot();
            }
        }

        document.addEventListener('click', function(e) {
            const wrap = document.getElementById('notif-bell-wrap');
            if (wrap && !wrap.contains(e.target) && notifOpen) {
                notifOpen = false;
                document.getElementById('notif-center').style.display = 'none';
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
            const history = getNotifHistory();
            list.querySelectorAll('.notif-item').forEach(el => el.remove());
            if (history.length === 0) {
                empty.style.display = 'block';
                return;
            }
            empty.style.display = 'none';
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

        document.addEventListener('DOMContentLoaded', updateNotifDot);
    </script>
    <script src="assets/js/theme-customizer.js"></script>
    <script src="assets/js/customer-notifications.js"></script>
</body>
</html>