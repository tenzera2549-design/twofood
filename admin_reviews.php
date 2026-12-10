<?php
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once 'condb.php';
require_once 'csrf.php';

// สร้างตาราง reviews หากยังไม่มีในฐานข้อมูล
try {
    $conn->exec("
        CREATE TABLE IF NOT EXISTS reviews (
            review_id SERIAL PRIMARY KEY,
            order_id INT NOT NULL,
            user_id INT NOT NULL,
            rating SMALLINT NOT NULL CHECK (rating >= 1 AND rating <= 5),
            comment TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT unique_user_order UNIQUE (user_id, order_id)
        );
    ");
} catch (Exception $e) {}

// --- จัดการการลบรีวิว ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_review'])) {
    csrf_verify();
    $review_id = (int)$_POST['review_id'];
    try {
        $stmt_del = $conn->prepare("DELETE FROM reviews WHERE review_id = ?");
        $stmt_del->execute([$review_id]);
        $_SESSION['admin_success'] = "ลบรีวิวเรียบร้อยแล้ว";
    } catch (Exception $e) {
        error_log("admin_reviews delete error: " . $e->getMessage());
        $_SESSION['admin_error'] = "เกิดข้อผิดพลาดในการลบรีวิว กรุณาลองใหม่อีกครั้ง";
    }
    header("Location: admin_reviews.php");
    exit();
}

// Helper function รูปภาพอาหารสำหรับหน้า Mobile Card
if (!function_exists('getReviewFoodImg')) {
    function getReviewFoodImg($img) {
        if (!empty($img) && file_exists(__DIR__ . '/uploads/' . $img)) {
            return 'uploads/' . htmlspecialchars($img);
        }
        return 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';
    }
}

// --- ดึงข้อมูลสถิติการรีวิว ---
try {
    // 1. คะแนนเฉลี่ย
    $stmt_avg = $conn->query("SELECT AVG(rating), COUNT(*) FROM reviews");
    $row_avg = $stmt_avg->fetch(PDO::FETCH_NUM);
    $avg_rating  = round((float)($row_avg[0] ?? 0), 1);
    $total_count = (int)($row_avg[1] ?? 0);

    // 2. สัดส่วนแยกตามจำนวนดาว (5, 4, 3, 2, 1 ดาว)
    $star_counts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
    if ($total_count > 0) {
        $stmt_stars = $conn->query("SELECT rating, COUNT(*) FROM reviews GROUP BY rating");
        while ($row = $stmt_stars->fetch(PDO::FETCH_NUM)) {
            $star_counts[(int)$row[0]] = (int)$row[1];
        }
    }

    // 3. รายการรีวิวทั้งหมด (พร้อมดึงรูปภาพอาหารตัวอย่าง)
    $stmt_list = $conn->query("
        SELECT 
            r.review_id,
            r.order_id,
            r.rating,
            r.comment,
            r.created_at,
            COALESCE(u.fullname, o.customer_name, u.phone, 'ลูกค้าทั่วไป') AS display_name,
            STRING_AGG(CONCAT(f.food_name, ' x', od.quantity), ', ') AS item_summary,
            MAX(f.image) AS food_image
        FROM reviews r
        LEFT JOIN orders o ON r.order_id = o.order_id
        LEFT JOIN users u ON r.user_id = u.user_id
        LEFT JOIN order_details od ON o.order_id = od.order_id
        LEFT JOIN foods f ON od.food_id = f.food_id
        GROUP BY r.review_id, r.order_id, r.rating, r.comment, r.created_at, u.fullname, o.customer_name, u.phone
        ORDER BY r.review_id DESC
    ");
    $reviews = $stmt_list->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    $avg_rating  = 0;
    $total_count = 0;
    $star_counts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
    $reviews     = [];
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการรีวิว & ความคิดเห็น - TwoFood Admin</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">

    <style>
        /* ============================================================
           RESPONSIVE VIEW SWITCHING (Desktop >= 768px / Mobile <= 767px)
           ============================================================ */
        .adm-desktop-only { display: block; }
        .adm-mobile-only  { display: none; }

        @media (max-width: 767px) {
            .adm-desktop-only { display: none !important; }
            .adm-mobile-only  { display: block !important; }

            body {
                background-color: #f4f6fc !important;
                font-family: 'Prompt', sans-serif;
                overflow-x: hidden;
                margin: 0;
                padding: 0;
            }

            /* Mobile Header Styles */
            .adm-m-header {
                background: linear-gradient(135deg, #2563eb, #7c3aed, #db2777);
                padding: 12px 16px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                position: sticky;
                top: 0;
                z-index: 1040;
                box-shadow: 0 4px 18px rgba(124,58,237,0.25);
                box-sizing: border-box;
            }
            .adm-m-header .header-left {
                display: flex; align-items: center; gap: 10px; min-width: 0;
            }
            .adm-m-header .btn-hamburger {
                background: rgba(255,255,255,0.2); border: none; color: #fff;
                border-radius: 10px; width: 36px; height: 36px;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.3rem; line-height: 1; flex-shrink: 0; cursor: pointer;
            }
            .adm-m-header .brand-link {
                display: flex; align-items: center; gap: 6px; text-decoration: none; min-width: 0;
            }
            .adm-m-header .brand-text {
                font-size: 1.15rem; font-weight: 700; color: #fff; letter-spacing: -0.3px; white-space: nowrap;
            }
            .adm-m-header .brand-text span { color: #FCD34D; }
            .adm-m-header .header-right {
                display: flex; align-items: center; gap: 10px; flex-shrink: 0; position: relative;
            }
            .adm-m-header .btn-bell-wrap {
                position: relative; color: #fff; font-size: 1.25rem; text-decoration: none; padding: 4px; line-height: 1;
                display: flex; align-items: center; justify-content: center; background: transparent; border: none;
            }
            .adm-m-header .bell-badge {
                position: absolute; top: -2px; right: -2px;
                background: #ef4444; color: #fff; font-size: 0.58rem; font-weight: 800;
                min-width: 15px; height: 15px; border-radius: 999px;
                display: flex; align-items: center; justify-content: center; padding: 0 3px;
            }
            .adm-m-header .btn-avatar {
                width: 34px; height: 34px; background: #FCD34D; color: #1e1b4b;
                border-radius: 50%; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.9rem; text-decoration: none;
                box-shadow: 0 2px 8px rgba(252,211,77,0.4); flex-shrink: 0;
            }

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
                display: flex; align-items: center; justify-content: space-between;
                padding: 12px 16px; background: #FAF5FF; border-bottom: 1px solid #F3E8FF;
            }
            .mobile-notif-title {
                font-weight: 700; font-size: 0.95rem; color: #1E1B4B;
                display: flex; align-items: center; gap: 6px; margin: 0;
            }
            .mobile-notif-tag {
                background: #EF4444; color: #ffffff; font-size: 0.68rem;
                font-weight: 700; padding: 3px 8px; border-radius: 999px;
            }
            .mobile-notif-body {
                max-height: 350px; overflow-y: auto; padding: 10px 12px;
                display: flex; flex-direction: column; gap: 8px; -webkit-overflow-scrolling: touch;
            }
            .mobile-order-card {
                border-radius: 12px; padding: 12px; border: 1px solid #E5E7EB;
                transition: all 0.2s ease; text-decoration: none; color: inherit; display: block;
            }
            .mobile-order-card.unread { background-color: #F3E8FF !important; border-color: #D8B4FE !important; }
            .mobile-order-card.read { background-color: #FFFFFF !important; border-color: #F3F4F6 !important; }
            .mobile-order-card-header {
                display: flex; align-items: center; justify-content: space-between;
                margin-bottom: 6px; font-weight: 700; font-size: 0.88rem; color: #1E1B4B;
            }
            .mobile-order-card-time { font-size: 0.75rem; color: #6B7280; font-weight: 500; }
            .mobile-order-card-detail { font-size: 0.8rem; color: #374151; line-height: 1.45; }
            .mobile-order-card-detail div { margin-bottom: 2px; }
            .mobile-order-status-badge {
                display: inline-block; padding: 2px 8px; border-radius: 6px;
                font-size: 0.72rem; font-weight: 700; background-color: #FEF3C7; color: #92400E;
            }
            .mobile-notif-footer { padding: 10px 12px; border-top: 1px solid #F3F4F6; background: #FFFFFF; text-align: center; }
            .mobile-notif-btn-all {
                display: block; width: 100%; padding: 9px 0; background: #DC2626; color: #FFFFFF !important;
                font-weight: 700; font-size: 0.85rem; border-radius: 999px; text-decoration: none; transition: background 0.2s ease;
            }
            .mobile-notif-btn-all:active { background: #B91C1C; }

            /* Mobile Offcanvas Sidebar */
            #adminSidebarOffcanvas.offcanvas {
                background: #0f172a !important; color: #ffffff !important;
                width: 285px !important;
                box-shadow: 10px 0 30px rgba(0,0,0,0.5); z-index: 1090 !important;
            }
            #adminSidebarOffcanvas .offcanvas-header {
                padding: 18px 20px; background: #0f172a;
                border-bottom: 1px solid rgba(255,255,255,0.1) !important;
            }
            #adminSidebarOffcanvas .offcanvas-title {
                font-size: 1.15rem; font-weight: 700; color: #fff; margin: 0;
            }
            #adminSidebarOffcanvas .offcanvas-title span { color: #FCD34D; }
            #adminSidebarOffcanvas .adm-m-menu-list {
                display: flex; flex-direction: column; gap: 4px; padding: 14px 10px;
            }
            #adminSidebarOffcanvas .adm-m-menu-item {
                display: flex; align-items: center; gap: 14px; padding: 12px 16px;
                border-radius: 12px; color: #94a3b8; text-decoration: none;
                font-weight: 600; font-size: 0.95rem; transition: all 0.2s ease;
            }
            #adminSidebarOffcanvas .adm-m-menu-item:hover,
            #adminSidebarOffcanvas .adm-m-menu-item.active {
                background: rgba(255,255,255,0.1); color: #ffffff;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.active i { color: #FCD34D; }
            #adminSidebarOffcanvas .adm-m-menu-item.logout-item {
                color: #f87171; margin-top: 20px; border-top: 1px solid rgba(255,255,255,0.08); padding-top: 16px;
            }

            /* Main Content Container */
            .adm-m-content {
                padding: 16px 14px 40px;
                box-sizing: border-box;
            }

            /* Title Card */
            .adm-m-title-card {
                background: #ffffff;
                border-radius: 20px;
                padding: 16px;
                box-shadow: 0 4px 18px rgba(0,0,0,0.03);
                display: flex;
                align-items: flex-start;
                gap: 14px;
                margin-bottom: 14px;
                border: 1px solid rgba(226,232,240,0.8);
            }
            .adm-m-title-icon {
                width: 48px;
                height: 48px;
                background: #fff8e1;
                border-radius: 14px;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 1.6rem;
                color: #f59e0b;
                flex-shrink: 0;
            }
            .adm-m-title-text h2 {
                font-size: 1.05rem;
                font-weight: 700;
                color: #1e1b4b;
                margin: 0 0 2px 0;
                line-height: 1.3;
            }
            .adm-m-title-text p {
                font-size: 0.78rem;
                color: #64748b;
                margin: 0;
            }

            /* Analytics Grid */
            .adm-m-analytics-grid {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 10px;
                margin-bottom: 16px;
            }
            .adm-m-score-card {
                background: #ffffff;
                border-radius: 18px;
                padding: 14px 8px;
                box-shadow: 0 4px 16px rgba(0,0,0,0.03);
                text-align: center;
                display: flex;
                flex-direction: column;
                justify-content: center;
                align-items: center;
                border: 1px solid rgba(226,232,240,0.8);
            }
            .adm-m-score-title {
                font-size: 0.75rem;
                font-weight: 700;
                color: #1e1b4b;
                margin-bottom: 6px;
            }
            .adm-m-score-number {
                font-size: 2.3rem;
                font-weight: 800;
                color: #f59e0b;
                line-height: 1;
                margin-bottom: 4px;
            }
            .adm-m-score-stars {
                color: #f59e0b;
                font-size: 0.88rem;
                letter-spacing: 1px;
                margin-bottom: 4px;
            }
            .adm-m-score-count {
                font-size: 0.7rem;
                color: #64748b;
            }

            .adm-m-breakdown-card {
                background: #ffffff;
                border-radius: 18px;
                padding: 12px;
                box-shadow: 0 4px 16px rgba(0,0,0,0.03);
                border: 1px solid rgba(226,232,240,0.8);
            }
            .adm-m-breakdown-title {
                font-size: 0.75rem;
                font-weight: 700;
                color: #1e1b4b;
                margin-bottom: 8px;
                white-space: nowrap;
                display: flex;
                align-items: center;
                gap: 4px;
            }
            .adm-m-star-row {
                display: flex;
                align-items: center;
                gap: 6px;
                margin-bottom: 4px;
            }
            .adm-m-star-row:last-child {
                margin-bottom: 0;
            }
            .adm-m-star-label {
                font-size: 0.68rem;
                color: #334155;
                font-weight: 600;
                width: 28px;
                flex-shrink: 0;
            }
            .adm-m-progress-bar {
                height: 8px;
                background: #e2e8f0;
                border-radius: 999px;
                overflow: hidden;
                flex-grow: 1;
            }
            .adm-m-progress-fill {
                height: 100%;
                background: #f59e0b;
                border-radius: 999px;
            }
            .adm-m-star-val {
                font-size: 0.65rem;
                color: #64748b;
                text-align: right;
                width: 44px;
                flex-shrink: 0;
            }

            /* Review Card Item */
            .adm-m-review-card {
                background: #ffffff;
                border-radius: 20px;
                padding: 16px;
                box-shadow: 0 4px 18px rgba(0,0,0,0.03);
                margin-bottom: 14px;
                border: 1px solid rgba(226,232,240,0.8);
            }
            .adm-m-rev-header {
                display: flex;
                align-items: center;
                justify-content: space-between;
                padding-bottom: 12px;
                margin-bottom: 12px;
                border-bottom: 1px dashed #e2e8f0;
            }
            .adm-m-rev-header-left {
                display: flex;
                align-items: center;
                gap: 10px;
                min-width: 0;
            }
            .adm-m-order-badge {
                background: #e0e7ff;
                color: #4338ca;
                font-size: 0.85rem;
                font-weight: 800;
                padding: 6px 12px;
                border-radius: 10px;
                flex-shrink: 0;
            }
            .adm-m-food-img {
                width: 44px;
                height: 44px;
                border-radius: 12px;
                object-fit: cover;
                flex-shrink: 0;
                box-shadow: 0 2px 6px rgba(0,0,0,0.08);
            }
            .adm-m-rev-order-info {
                min-width: 0;
            }
            .adm-m-rev-order-info .ord-lbl {
                font-size: 0.82rem;
                font-weight: 700;
                color: #1e1b4b;
                line-height: 1.2;
            }
            .adm-m-rev-order-info .cust-lbl {
                font-size: 0.82rem;
                font-weight: 700;
                color: #1e1b4b;
                line-height: 1.2;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
                max-width: 110px;
            }

            .adm-m-rev-header-right {
                display: flex;
                align-items: center;
                gap: 10px;
                flex-shrink: 0;
            }
            .adm-m-rating-pill {
                background: #fef3c7;
                color: #d97706;
                font-size: 0.82rem;
                font-weight: 800;
                padding: 6px 12px;
                border-radius: 999px;
                border: 1px solid #fde68a;
                white-space: nowrap;
                display: flex;
                align-items: center;
                gap: 4px;
            }
            .adm-m-date-box {
                font-size: 0.72rem;
                color: #64748b;
                text-align: right;
                line-height: 1.3;
            }

            /* Detail Rows */
            .adm-m-detail-row {
                display: flex;
                align-items: flex-start;
                margin-bottom: 8px;
                font-size: 0.83rem;
            }
            .adm-m-detail-row:last-child {
                margin-bottom: 0;
            }
            .adm-m-detail-lbl {
                width: 120px;
                color: #475569;
                font-weight: 600;
                flex-shrink: 0;
                display: flex;
                align-items: center;
                gap: 6px;
            }
            .adm-m-detail-lbl i {
                color: #6366f1;
                font-size: 0.95rem;
            }
            .adm-m-detail-val {
                color: #0f172a;
                font-weight: 600;
                flex-grow: 1;
                word-break: break-word;
            }

            /* Action Row */
            .adm-m-action-row {
                display: flex;
                justify-content: flex-end;
                margin-top: 12px;
                padding-top: 10px;
            }
            .btn-mob-delete-review {
                background: linear-gradient(135deg, #ff4b6e, #ff2a55);
                color: #ffffff !important;
                border: none;
                border-radius: 999px;
                padding: 9px 24px;
                font-size: 0.85rem;
                font-weight: 700;
                box-shadow: 0 4px 14px rgba(255, 42, 85, 0.35);
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                text-decoration: none;
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .btn-mob-delete-review:active {
                transform: scale(0.96);
            }
        }
    </style>
</head>
<body class="bg-light">

    <!-- ============================================================
         DESKTOP UI (>= 768px) - 100% UNTOUCHED ORIGINAL
         ============================================================ -->
    <div class="adm-desktop-only">
        <!-- Admin Top Navbar -->
        <nav class="navbar navbar-expand-lg navbar-dark bg-dark sticky-top shadow-sm py-3">
            <div class="container">
                <a class="navbar-brand fw-bold fs-4 text-danger d-flex align-items-center gap-2" href="admin_dashboard.php">
                    <span>🍔 TwoFood Admin</span>
                </a>
                
                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#adminNavbar">
                    <span class="navbar-toggler-icon"></span>
                </button>

                <div class="collapse navbar-collapse" id="adminNavbar">
                    <ul class="navbar-nav me-auto ms-3 gap-1">
                        <li class="nav-item">
                            <a class="nav-link text-white-50" href="admin_dashboard.php"><i class="bi bi-speedometer2 me-1"></i> Dashboard</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link text-white-50" href="admin_foods.php"><i class="bi bi-card-list me-1"></i> จัดการเมนูอาหาร</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link text-white-50" href="admin_students.php"><i class="bi bi-people me-1"></i> รายชื่อสมาชิก</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link text-white-50" href="admin_combo.php"><i class="bi bi-gift-fill me-1"></i> เซ็ตสุดคุ้ม</a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link text-white fw-bold active" href="admin_reviews.php"><i class="bi bi-star me-1"></i> รีวิวจากลูกค้า</a>
                        </li>
                    </ul>

                    <div class="d-flex align-items-center gap-2">
                        <button id="btn-admin-sound-test" class="btn btn-outline-warning btn-sm fw-semibold rounded-pill px-3" title="คลิกเพื่อทดสอบเสียงกระดิ่งแจ้งเตือน">
                            <i class="bi bi-bell-fill me-1"></i> 🔊 ทดสอบเสียงปิ้งป่อง
                        </button>
                        <a href="logout.php" class="btn btn-outline-light btn-sm rounded-pill px-3"><i class="bi bi-box-arrow-right"></i> ออกจากระบบ</a>
                    </div>
                </div>
            </div>
        </nav>

        <!-- Main Container -->
        <div class="container my-5 main-content">
            
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
                <div>
                    <h3 class="fw-bold m-0 text-dark"><i class="bi bi-star-fill text-warning me-2"></i> สถิติและรายการรีวิวจากลูกค้า (Customer Reviews)</h3>
                    <small class="text-muted">ตรวจสอบความพึงพอใจและเสียงตอบรับจากลูกค้าที่สั่งอาหาร</small>
                </div>
            </div>

            <?php if (isset($_SESSION['admin_success'])): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm fw-semibold mb-4" role="alert">
                    <i class="bi bi-check-circle-fill me-2"></i> <?= htmlspecialchars($_SESSION['admin_success']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (isset($_SESSION['admin_error'])): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm fw-semibold mb-4" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($_SESSION['admin_error']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Overall Review Analytics Grid -->
            <div class="row g-4 mb-4">
                <!-- Score Card -->
                <div class="col-12 col-md-4">
                    <div class="card border-0 shadow-sm rounded-4 p-4 text-center bg-white h-100 d-flex flex-column justify-content-center align-items-center">
                        <div class="text-muted small fw-bold text-uppercase mb-2">คะแนนความพึงพอใจเฉลี่ย</div>
                        <div class="display-3 fw-bold text-warning mb-1">
                            <?= $avg_rating > 0 ? $avg_rating : '0.0'; ?>
                        </div>
                        <div class="fs-4 text-warning mb-2">
                            <?php for($i=1; $i<=5; $i++): ?>
                                <i class="bi bi-star<?= $i <= round($avg_rating) ? '-fill' : ''; ?>"></i>
                            <?php endfor; ?>
                        </div>
                        <div class="text-muted small">จากทั้งหมด <strong><?= number_format($total_count); ?></strong> รีวิว</div>
                    </div>
                </div>

                <!-- Star Breakdown -->
                <div class="col-12 col-md-8">
                    <div class="card border-0 shadow-sm rounded-4 p-4 bg-white h-100">
                        <h6 class="fw-bold text-dark mb-3"><i class="bi bi-bar-chart-line-fill text-danger me-2"></i> สัดส่วนการให้คะแนนดาว</h6>
                        <?php for ($star = 5; $star >= 1; $star--): 
                            $count = $star_counts[$star];
                            $percent = $total_count > 0 ? round(($count / $total_count) * 100) : 0;
                        ?>
                            <div class="d-flex align-items-center mb-2 gap-2">
                                <span class="fw-bold text-dark small style-width-50" style="width: 50px;"><?= $star; ?> ดาว</span>
                                <div class="progress flex-grow-1" style="height: 12px; border-radius: 10px;">
                                    <div class="progress-bar bg-warning" role="progressbar" style="width: <?= $percent; ?>%;"></div>
                                </div>
                                <span class="text-muted small fw-semibold style-width-70" style="width: 70px; text-align: right;"><?= $count; ?> (<?= $percent; ?>%)</span>
                            </div>
                        <?php endfor; ?>
                    </div>
                </div>
            </div>

            <!-- Reviews Table -->
            <div class="card shadow-sm border-0 rounded-4 overflow-hidden bg-white">
                <div class="card-header bg-dark text-white py-3 px-4 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="m-0 fw-bold"><i class="bi bi-chat-left-text-fill me-2"></i> รายการรีวิวทั้งหมด (<?= count($reviews); ?>)</h5>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-4" style="width: 100px;">ออเดอร์</th>
                                    <th>ชื่อลูกค้า</th>
                                    <th style="width: 130px;">คะแนนดาว</th>
                                    <th>ข้อความรีวิว</th>
                                    <th>รายการอาหาร</th>
                                    <th style="width: 140px;">วันที่รีวิว</th>
                                    <th class="text-center pe-4" style="width: 100px;">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($reviews) > 0): ?>
                                    <?php foreach ($reviews as $rev): ?>
                                        <tr>
                                            <td class="ps-4"><strong class="fs-6 text-primary">#<?= $rev['order_id']; ?></strong></td>
                                            <td class="fw-bold text-dark"><?= htmlspecialchars($rev['display_name']); ?></td>
                                            <td>
                                                <span class="badge bg-warning text-dark px-3 py-2 rounded-pill fw-bold fs-6">
                                                    ⭐ <?= $rev['rating']; ?> / 5
                                                </span>
                                            </td>
                                            <td>
                                                <?php if (!empty($rev['comment'])): ?>
                                                    <span class="text-dark">"<?= htmlspecialchars($rev['comment']); ?>"</span>
                                                <?php else: ?>
                                                    <span class="text-muted italic small">(ไม่ได้ระบุข้อความ)</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="small text-muted font-monospace">
                                                <?= htmlspecialchars($rev['item_summary'] ?? '-'); ?>
                                            </td>
                                            <td class="small text-muted">
                                                <?= date('d/m/Y H:i', strtotime($rev['created_at'])); ?> น.
                                            </td>
                                            <td class="text-center pe-4">
                                                <form action="admin_reviews.php" method="POST" onsubmit="return confirm('คุณแน่ใจหรือไม่ว่าต้องการลบรีวิวนี้?');">
                                                    <?= csrf_field(); ?>
                                                    <input type="hidden" name="review_id" value="<?= $rev['review_id']; ?>">
                                                    <input type="hidden" name="delete_review" value="1">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm rounded-circle p-2" title="ลบรีวิวนี้">
                                                        <i class="bi bi-trash-fill"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="text-center py-5 text-muted">
                                            <i class="bi bi-chat-square-star fs-1 d-block mb-2 text-warning"></i>
                                            ยังไม่มีรีวิวจากลูกค้าในขณะนี้
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>

        <!-- Footer -->
        <footer class="py-4 text-center mt-auto">
            <div class="container">
                <small>&copy; <?= date('Y'); ?> TwoFood Administration Panel. All rights reserved.</small>
            </div>
        </footer>
    </div><!-- /adm-desktop-only -->


    <!-- ============================================================
         MOBILE UI (<= 767px) - REDESIGNED TO MATCH REFERENCE MOCKUP
         ============================================================ -->
    <div class="adm-mobile-only">
        
        <!-- Offcanvas Sidebar -->
        <div class="offcanvas offcanvas-start" tabindex="-1" id="adminSidebarOffcanvas" aria-labelledby="adminSidebarLabel">
            <div class="offcanvas-header">
                <h5 class="offcanvas-title" id="adminSidebarLabel">🍔 TwoFood <span>Admin</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body p-0">
                <div class="adm-m-menu-list">
                    <a href="admin_dashboard.php" class="adm-m-menu-item"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
                    <a href="admin_foods.php"     class="adm-m-menu-item"><i class="bi bi-card-list"></i><span>จัดการเมนูอาหาร</span></a>
                    <a href="admin_combo.php"     class="adm-m-menu-item"><i class="bi bi-gift-fill"></i><span>เซ็ตสุดคุ้ม</span></a>
                    <a href="admin_students.php"  class="adm-m-menu-item"><i class="bi bi-people-fill"></i><span>รายชื่อสมาชิก</span></a>
                    <a href="admin_reviews.php"   class="adm-m-menu-item active"><i class="bi bi-star-fill"></i><span>รีวิวจากลูกค้า</span></a>
                    <a href="logout.php"          class="adm-m-menu-item logout-item"><i class="bi bi-box-arrow-right"></i><span>ออกจากระบบ</span></a>
                </div>
            </div>
        </div>

        <!-- Mobile Header -->
        <header class="adm-m-header">
            <div class="header-left">
                <button class="btn-hamburger" type="button" data-bs-toggle="offcanvas" data-bs-target="#adminSidebarOffcanvas">
                    <i class="bi bi-list"></i>
                </button>
                <a href="admin_dashboard.php" class="brand-link">
                    <span class="brand-text">🍔 TwoFood <span>Admin</span></span>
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
                    <?= mb_substr($_SESSION['fullname'] ?? 'A', 0, 1, 'UTF-8'); ?>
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

        <!-- Main Content Area -->
        <main class="adm-m-content">

            <?php if (isset($_SESSION['admin_success'])): ?>
                <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm fw-semibold mb-3 small" role="alert">
                    <i class="bi bi-check-circle-fill me-2"></i> <?= htmlspecialchars($_SESSION['admin_success']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (isset($_SESSION['admin_error'])): ?>
                <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm fw-semibold mb-3 small" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($_SESSION['admin_error']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- 1. Title Card -->
            <div class="adm-m-title-card">
                <div class="adm-m-title-icon">
                    <i class="bi bi-star-fill"></i>
                </div>
                <div class="adm-m-title-text">
                    <h2>สถิติและรายการรีวิวจากลูกค้า (Customer Reviews)</h2>
                    <p>ตรวจสอบความพึงพอใจและเสียงตอบรับจากลูกค้าที่สั่งอาหาร</p>
                </div>
            </div>

            <!-- 2. Summary Analytics Cards -->
            <div class="adm-m-analytics-grid">
                <!-- Score Card -->
                <div class="adm-m-score-card">
                    <div class="adm-m-score-title">คะแนนความพึงพอใจเฉลี่ย</div>
                    <div class="adm-m-score-number"><?= $avg_rating > 0 ? $avg_rating : '0.0'; ?></div>
                    <div class="adm-m-score-stars">
                        <?php for($i=1; $i<=5; $i++): ?>
                            <i class="bi bi-star<?= $i <= round($avg_rating) ? '-fill' : ''; ?>"></i>
                        <?php endfor; ?>
                    </div>
                    <div class="adm-m-score-count">จากทั้งหมด <?= number_format($total_count); ?> รีวิว</div>
                </div>

                <!-- Star Breakdown Card -->
                <div class="adm-m-breakdown-card">
                    <div class="adm-m-breakdown-title">
                        <i class="bi bi-bar-chart-line-fill text-danger"></i> สัดส่วนการให้คะแนนดาว
                    </div>
                    <?php for ($star = 5; $star >= 1; $star--): 
                        $count = $star_counts[$star];
                        $percent = $total_count > 0 ? round(($count / $total_count) * 100) : 0;
                    ?>
                        <div class="adm-m-star-row">
                            <span class="adm-m-star-label"><?= $star; ?> ดาว</span>
                            <div class="adm-m-progress-bar">
                                <div class="adm-m-progress-fill" style="width: <?= $percent; ?>%;"></div>
                            </div>
                            <span class="adm-m-star-val"><?= $count; ?> (<?= $percent; ?>%)</span>
                        </div>
                    <?php endfor; ?>
                </div>
            </div>

            <!-- 3. Review Cards List -->
            <div class="adm-m-reviews-list">
                <?php if (count($reviews) > 0): ?>
                    <?php foreach ($reviews as $rev): ?>
                        <div class="adm-m-review-card">
                            <!-- Card Header Row -->
                            <div class="adm-m-rev-header">
                                <div class="adm-m-rev-header-left">
                                    <div class="adm-m-order-badge">#<?= $rev['order_id']; ?></div>
                                    <img src="<?= getReviewFoodImg($rev['food_image'] ?? ''); ?>" 
                                         alt="Food" 
                                         class="adm-m-food-img"
                                         onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                                    <div class="adm-m-rev-order-info">
                                        <div class="ord-lbl">ออเดอร์</div>
                                        <div class="cust-lbl"><?= htmlspecialchars($rev['display_name']); ?></div>
                                    </div>
                                </div>
                                <div class="adm-m-rev-header-right">
                                    <div class="adm-m-rating-pill">
                                        ⭐ <?= $rev['rating']; ?> / 5
                                    </div>
                                    <div class="adm-m-date-box">
                                        <div><?= date('d/m/Y', strtotime($rev['created_at'])); ?></div>
                                        <div><?= date('H:i', strtotime($rev['created_at'])); ?> น.</div>
                                    </div>
                                </div>
                            </div>

                            <!-- Card Body Rows -->
                            <div class="adm-m-detail-row">
                                <div class="adm-m-detail-lbl">
                                    <i class="bi bi-person-fill"></i> ชื่อลูกค้า
                                </div>
                                <div class="adm-m-detail-val">
                                    <?= htmlspecialchars($rev['display_name']); ?>
                                </div>
                            </div>

                            <div class="adm-m-detail-row">
                                <div class="adm-m-detail-lbl">
                                    <i class="bi bi-chat-left-text-fill"></i> คะแนนดาว
                                </div>
                                <div class="adm-m-detail-val">
                                    "<?= htmlspecialchars(!empty($rev['comment']) ? $rev['comment'] : 'ให้ ' . $rev['rating'] . ' ดาว'); ?>"
                                </div>
                            </div>

                            <?php if (!empty($rev['comment'])): ?>
                                <div class="adm-m-detail-row">
                                    <div class="adm-m-detail-lbl">
                                        <i class="bi bi-chat-square-quote-fill"></i> ข้อความรีวิว
                                    </div>
                                    <div class="adm-m-detail-val">
                                        "<?= htmlspecialchars($rev['comment']); ?>"
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div class="adm-m-detail-row">
                                <div class="adm-m-detail-lbl">
                                    <i class="bi bi-basket-fill"></i> รายการอาหาร
                                </div>
                                <div class="adm-m-detail-val">
                                    <?= htmlspecialchars($rev['item_summary'] ?? 'x1'); ?>
                                </div>
                            </div>

                            <!-- Delete Action Button -->
                            <div class="adm-m-action-row">
                                <form action="admin_reviews.php" method="POST" onsubmit="return confirm('คุณแน่ใจหรือไม่ว่าต้องการลบรีวิวนี้?');">
                                    <?= csrf_field(); ?>
                                    <input type="hidden" name="review_id" value="<?= $rev['review_id']; ?>">
                                    <input type="hidden" name="delete_review" value="1">
                                    <button type="submit" class="btn-mob-delete-review">
                                        <i class="bi bi-trash-fill"></i> ลบรีวิวนี้
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="adm-m-review-card text-center py-5">
                        <i class="bi bi-chat-square-star fs-1 d-block mb-2 text-warning"></i>
                        <div class="fw-bold text-muted">ยังไม่มีรีวิวจากลูกค้าในขณะนี้</div>
                    </div>
                <?php endif; ?>
            </div>

        </main>
    </div><!-- /adm-mobile-only -->

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/admin-notifications.js"></script>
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
</body>
</html>
