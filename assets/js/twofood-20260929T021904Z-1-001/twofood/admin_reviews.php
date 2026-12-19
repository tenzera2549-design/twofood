<?php
session_start();
require_once 'condb.php';

// ตรวจสอบสิทธิ์ Admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// สร้างตาราง reviews หากยังไม่มีในฐานข้อมูล
try {
    $conn->exec("
        CREATE TABLE IF NOT EXISTS reviews (
            review_id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            user_id INT NOT NULL,
            rating TINYINT NOT NULL CHECK (rating >= 1 AND rating <= 5),
            comment TEXT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_user_order (user_id, order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
} catch (Exception $e) {}

// --- จัดการการลบรีวิว ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_review'])) {
    $review_id = (int)$_POST['review_id'];
    try {
        $stmt_del = $conn->prepare("DELETE FROM reviews WHERE review_id = ?");
        $stmt_del->execute([$review_id]);
        $_SESSION['admin_success'] = "ลบรีวิวเรียบร้อยแล้ว";
    } catch (Exception $e) {
        $_SESSION['admin_error'] = "เกิดข้อผิดพลาดในการลบรีวิว: " . $e->getMessage();
    }
    header("Location: admin_reviews.php");
    exit();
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

    // 3. รายการรีวิวทั้งหมด
    $stmt_list = $conn->query("
        SELECT 
            r.review_id,
            r.order_id,
            r.rating,
            r.comment,
            r.created_at,
            COALESCE(u.fullname, o.customer_name, u.phone, 'ลูกค้าทั่วไป') AS display_name,
            GROUP_CONCAT(CONCAT(f.food_name, ' x', od.quantity) SEPARATOR ', ') AS item_summary
        FROM reviews r
        LEFT JOIN orders o ON r.order_id = o.order_id
        LEFT JOIN users u ON r.user_id = u.user_id
        LEFT JOIN order_details od ON o.order_id = od.order_id
        LEFT JOIN foods f ON od.food_id = f.food_id
        GROUP BY r.review_id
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
</head>
<body class="bg-light">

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
                        <a class="nav-link text-white fw-bold active" href="admin_reviews.php"><i class="bi bi-star me-1"></i> รีวิวจากลูกค้า</a>
                    </li>
                </ul>

                <div class="d-flex align-items-center gap-2">
                    <a href="admin_orders.php" class="btn btn-danger btn-sm fw-bold rounded-pill px-3 d-flex align-items-center gap-1">
                        <i class="bi bi-receipt-cutoff"></i> จัดการออเดอร์
                    </a>
                    <button id="btn-admin-sound-test" class="btn btn-outline-warning btn-sm fw-semibold rounded-pill px-3" title="คลิกเพื่อทดสอบเสียงกระดิ่งแจ้งเตือน">
                        <i class="bi bi-bell-fill me-1"></i> 🔊 ทดสอบเสียงปิ้งป่อง
                    </button>
                    <a href="index.php" target="_blank" class="btn btn-warning btn-sm fw-semibold rounded-pill px-3"><i class="bi bi-shop me-1"></i> ไปหน้าร้าน</a>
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
            <?php unset($_SESSION['admin_success']); ?>
        <?php endif; ?>

        <?php if (isset($_SESSION['admin_error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm fw-semibold mb-4" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($_SESSION['admin_error']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php unset($_SESSION['admin_error']); ?>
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/admin-notifications.js"></script>
</body>
</html>
