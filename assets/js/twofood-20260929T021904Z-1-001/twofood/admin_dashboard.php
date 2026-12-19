<?php
session_start();
require_once 'condb.php';

// ตรวจสอบว่าเป็น Admin หรือไม่
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// 1. คำนวณยอดขายรวม (ยกเว้นรายการที่ถูกยกเลิก)
$stmt_sales = $conn->query("SELECT SUM(total_amount) FROM orders WHERE status != 'cancelled'");
$total_sales = $stmt_sales->fetchColumn() ?: 0;

// 2. คำนวณจำนวนออเดอร์ทั้งหมด
$stmt_orders_count = $conn->query("SELECT COUNT(*) FROM orders");
$total_orders = $stmt_orders_count->fetchColumn() ?: 0;

// 3. คำนวณจำนวนสมาชิกทั้งหมด
$stmt_users_count = $conn->query("SELECT COUNT(*) FROM users WHERE role != 'admin'");
$total_users = $stmt_users_count->fetchColumn() ?: 0;

// 4. คำนวณเมนูอาหารที่เปิดขายอยู่
$stmt_active_foods = $conn->query("SELECT COUNT(*) FROM foods WHERE is_available = 1");
$active_foods = $stmt_active_foods->fetchColumn() ?: 0;

// 5. ดึงข้อมูล 5 เมนูที่ขายดีที่สุดสำหรับ Chart.js (Doughnut Chart)
try {
    $stmt_top5 = $conn->query("
        SELECT f.food_name, SUM(od.quantity) AS total_qty 
        FROM order_details od 
        JOIN foods f ON od.food_id = f.food_id 
        JOIN orders o ON od.order_id = o.order_id 
        WHERE o.status != 'cancelled' 
        GROUP BY od.food_id 
        ORDER BY total_qty DESC LIMIT 5
    ");
    $top5_foods = $stmt_top5->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $top5_foods = [];
}

// 6. ดึงข้อมูลรายได้ประจำสัปดาห์ (7 วันย้อนหลัง) สำหรับ Chart.js (Bar Chart)
try {
    $stmt_daily = $conn->query("
        SELECT DATE_FORMAT(created_at, '%d/%m') as order_date, SUM(total_amount) as daily_total 
        FROM orders 
        WHERE status != 'cancelled' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) 
        GROUP BY DATE(created_at) 
        ORDER BY DATE(created_at) ASC
    ");
    $daily_revenue = $stmt_daily->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $daily_revenue = [];
}

// ดึง 5 รายการออเดอร์ล่าสุด
try {
    $stmt_recent_orders = $conn->query("SELECT o.*, u.fullname FROM orders o LEFT JOIN users u ON o.user_id = u.user_id ORDER BY o.order_id DESC LIMIT 5");
    $recent_orders = $stmt_recent_orders->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $recent_orders = [];
}

// 7. ดึง Tier List ลูกค้าสั่งเยอะที่สุด TOP 10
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
        GROUP BY o.user_id, display_name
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TwoFood Admin - แผงควบคุมระบบหลังบ้าน & สถิติตลาด</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
                        <a class="nav-link text-white fw-bold active" href="admin_dashboard.php"><i class="bi bi-speedometer2 me-1"></i> Dashboard</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-white-50" href="admin_foods.php"><i class="bi bi-card-list me-1"></i> จัดการเมนูอาหาร</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-white-50" href="admin_students.php"><i class="bi bi-people me-1"></i> รายชื่อสมาชิก</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-white-50" href="admin_reviews.php"><i class="bi bi-star me-1"></i> รีวิวจากลูกค้า</a>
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

    <!-- Main Dashboard Container -->
    <div class="container my-5 main-content">
        
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
            <div>
                <h2 class="fw-bold m-0 text-dark">ภาพรวมระบบ & สถิติการขาย (Analytics Dashboard)</h2>
                <p class="text-muted mb-0">สรุปข้อมูลยอดขาย 5 เมนูปัจจุบันที่ขายดีที่สุด และรายได้รวมประจำสัปดาห์</p>
            </div>
            <div class="text-muted small bg-white px-3 py-2 rounded-pill shadow-sm border">
                <i class="bi bi-calendar3 text-danger me-1"></i> ข้อมูล ณ วันที่ <?= date('d/m/Y H:i'); ?> น.
            </div>
        </div>

        <!-- Metric Cards Grid -->
        <div class="row g-4 mb-4">
            <!-- 1. Total Sales -->
            <div class="col-12 col-sm-6 col-lg-3">
                <a href="admin_finance.php" class="text-decoration-none">
                <div class="metric-card" style="cursor:pointer; border: 1.5px solid transparent; transition: border-color .2s, box-shadow .2s;" onmouseover="this.style.borderColor='#10b981'; this.style.boxShadow='0 8px 24px rgba(16,185,129,.18)'" onmouseout="this.style.borderColor='transparent'; this.style.boxShadow=''">
                    <div class="metric-icon emerald">
                        <i class="bi bi-cash-stack"></i>
                    </div>
                    <div>
                        <div class="text-muted small fw-semibold">ยอดขายรวม <i class="bi bi-box-arrow-up-right text-success ms-1" style="font-size:.7rem;"></i></div>
                        <div class="fs-3 fw-bold text-dark"><?= number_format($total_sales, 2); ?> <small class="fs-6">฿</small></div>
                        <div style="font-size:.7rem; color:#10b981; margin-top:2px;">คลิกดูรายงานการเงิน →</div>
                    </div>
                </div>
                </a>
            </div>

            <!-- 2. Total Orders -->
            <div class="col-12 col-sm-6 col-lg-3">
                <a href="admin_finance.php?period=all" class="text-decoration-none">
                <div class="metric-card" style="cursor:pointer; border: 1.5px solid transparent; transition: border-color .2s, box-shadow .2s;" onmouseover="this.style.borderColor='#3b82f6'; this.style.boxShadow='0 8px 24px rgba(59,130,246,.18)'" onmouseout="this.style.borderColor='transparent'; this.style.boxShadow=''">
                    <div class="metric-icon blue">
                        <i class="bi bi-bag-check"></i>
                    </div>
                    <div>
                        <div class="text-muted small fw-semibold">ออเดอร์ทั้งหมด <i class="bi bi-box-arrow-up-right text-primary ms-1" style="font-size:.7rem;"></i></div>
                        <div class="fs-3 fw-bold text-dark"><?= number_format($total_orders); ?> <small class="fs-6">รายการ</small></div>
                    </div>
                </div>
                </a>
            </div>

            <!-- 3. Total Members -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="metric-card">
                    <div class="metric-icon amber">
                        <i class="bi bi-person-check-fill"></i>
                    </div>
                    <div>
                        <div class="text-muted small fw-semibold">สมาชิกในระบบ</div>
                        <div class="fs-3 fw-bold text-dark"><?= number_format($total_users); ?> <small class="fs-6">คน</small></div>
                    </div>
                </div>
            </div>

            <!-- 4. Active Menus -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="metric-card">
                    <div class="metric-icon red">
                        <i class="bi bi-egg-fried"></i>
                    </div>
                    <div>
                        <div class="text-muted small fw-semibold">เมนูเปิดขายปัจจุบัน</div>
                        <div class="fs-3 fw-bold text-dark"><?= number_format($active_foods); ?> <small class="fs-6">เมนู</small></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==================== Chart.js Analytics Section ==================== -->
        <div class="row g-4 mb-5">
            <!-- Doughnut Chart: 5 อันดับเมนูขายดีที่สุด -->
            <div class="col-12 col-lg-5">
                <div class="card shadow-sm border-0 rounded-4 bg-white p-4 h-100">
                    <h5 class="fw-bold mb-3 text-dark d-flex align-items-center justify-content-between">
                        <span><i class="bi bi-pie-chart-fill text-danger me-2"></i> 5 เมนูปัจจุบันที่ขายดีที่สุด</span>
                        <span class="badge bg-light text-muted border">Top 5</span>
                    </h5>
                    <div class="d-flex align-items-center justify-content-center p-2" style="min-height: 280px;">
                        <?php if (count($top5_foods) > 0): ?>
                            <canvas id="top5Chart"></canvas>
                        <?php else: ?>
                            <div class="text-center text-muted py-5">
                                <i class="bi bi-pie-chart fs-1 d-block mb-2"></i>
                                ยังไม่มีข้อมูลการสั่งซื้อเพียงพอ
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Bar Chart: รายได้รวมย้อนหลังประจำสัปดาห์ -->
            <div class="col-12 col-lg-7">
                <div class="card shadow-sm border-0 rounded-4 bg-white p-4 h-100">
                    <h5 class="fw-bold mb-3 text-dark d-flex align-items-center justify-content-between">
                        <span><i class="bi bi-bar-chart-line-fill text-primary me-2"></i> รายได้รวมย้อนหลังประจำสัปดาห์ (7 วัน)</span>
                        <span class="badge bg-light text-muted border">Revenue Trend</span>
                    </h5>
                    <div class="p-2" style="min-height: 280px;">
                        <?php if (count($daily_revenue) > 0): ?>
                            <canvas id="revenueChart"></canvas>
                        <?php else: ?>
                            <div class="text-center text-muted py-5">
                                <i class="bi bi-graph-up-arrow fs-1 d-block mb-2"></i>
                                ยังไม่มีข้อมูลรายได้ประจำสัปดาห์
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Quick Access Shortcuts & Recent Activity -->
        <div class="row g-4">
            
            <!-- Quick Management Navigation Cards -->
            <div class="col-12 col-lg-4">
                <div class="card shadow-sm border-0 rounded-4 p-4 bg-white h-100">
                    <h5 class="fw-bold mb-4"><i class="bi bi-grid-fill text-danger me-2"></i> เมนูลัดระบบหลังบ้าน</h5>
                    
                    <div class="d-grid gap-3">
                        <a href="admin_orders.php" class="btn btn-light border text-start p-3 rounded-3 d-flex align-items-center justify-content-between hover-shadow">
                            <div class="d-flex align-items-center gap-3">
                                <i class="bi bi-qr-code-scan fs-3 text-primary"></i>
                                <div>
                                    <div class="fw-bold text-dark">ออเดอร์ Real-Time & สลิป</div>
                                    <small class="text-muted">ตรวจสอบสลิปโอนเงิน และเปลี่ยนสถานะ</small>
                                </div>
                            </div>
                            <i class="bi bi-chevron-right text-muted"></i>
                        </a>

                        <a href="admin_foods.php" class="btn btn-light border text-start p-3 rounded-3 d-flex align-items-center justify-content-between hover-shadow">
                            <div class="d-flex align-items-center gap-3">
                                <i class="bi bi-card-list fs-3 text-danger"></i>
                                <div>
                                    <div class="fw-bold text-dark">จัดการเมนูอาหาร</div>
                                    <small class="text-muted">เพิ่ม ปรับราคา หรือเปิด/ปิดแสดงผล</small>
                                </div>
                            </div>
                            <i class="bi bi-chevron-right text-muted"></i>
                        </a>

                        <a href="admin_students.php" class="btn btn-light border text-start p-3 rounded-3 d-flex align-items-center justify-content-between hover-shadow">
                            <div class="d-flex align-items-center gap-3">
                                <i class="bi bi-people fs-3 text-warning"></i>
                                <div>
                                    <div class="fw-bold text-dark">รายชื่อสมาชิกทั้งหมด</div>
                                    <small class="text-muted">ดูข้อมูลเบอร์โทรศัพท์และผู้ใช้งาน</small>
                                </div>
                            </div>
                            <i class="bi bi-chevron-right text-muted"></i>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Recent Orders Feed Table -->
            <div class="col-12 col-lg-8">
                <div class="card shadow-sm border-0 rounded-4 bg-white h-100">
                    <div class="card-header bg-white py-3 px-4 d-flex justify-content-between align-items-center border-0">
                        <h5 class="fw-bold m-0"><i class="bi bi-clock-history text-danger me-2"></i> ออเดอร์ล่าสุด</h5>
                        <a href="admin_orders.php" class="btn btn-sm btn-outline-danger rounded-pill px-3">ดูออเดอร์ทั้งหมด</a>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-4">เลขออเดอร์</th>
                                        <th>ผู้สั่งซื้อ</th>
                                        <th>เวลารับ</th>
                                        <th class="text-end">ราคารวม</th>
                                        <th class="text-center pe-4">สถานะ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($recent_orders) > 0): ?>
                                        <?php foreach ($recent_orders as $order): ?>
                                            <tr>
                                                <td class="ps-4 fw-bold text-primary">#<?= $order['order_id']; ?></td>
                                                <td class="fw-semibold text-dark"><?= htmlspecialchars($order['customer_name'] ?? $order['fullname'] ?? 'ลูกค้าทั่วไป'); ?></td>
                                                <td>
                                                    <span class="badge bg-light text-dark border">
                                                        <?= !empty($order['pickup_time']) ? date('H:i', strtotime($order['pickup_time'])) . ' น.' : 'ไม่ระบุ'; ?>
                                                    </span>
                                                </td>
                                                <td class="text-end fw-bold text-danger"><?= number_format($order['total_amount'], 2); ?> ฿</td>
                                                <td class="text-center pe-4">
                                                    <?php if ($order['status'] == 'pending'): ?>
                                                        <span class="badge bg-warning text-dark">⏳ รอดำเนินการ</span>
                                                    <?php elseif ($order['status'] == 'cooking'): ?>
                                                        <span class="badge bg-info text-dark">🍳 กำลังปรุง</span>
                                                    <?php elseif ($order['status'] == 'completed'): ?>
                                                        <span class="badge bg-success">✅ เสร็จสิ้น</span>
                                                    <?php else: ?>
                                                        <span class="badge bg-danger">❌ ยกเลิก</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="5" class="text-center py-4 text-muted">ยังไม่มีรายการออเดอร์เข้ามา</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

        </div> <!-- End Row -->

        <!-- ==================== VIP TIER LIST ==================== -->
        <div class="mt-5 mb-5">
            <!-- Section Header -->
            <div class="tier-section-header">
                <div class="d-flex align-items-center gap-3">
                    <div>
                        <h4 class="fw-bold m-0" style="font-size:1.3rem;">🏆 Tier List ลูกค้า VIP สั่งเยอะที่สุด</h4>
                        <p class="m-0 opacity-75 small">จัดอันดับตามยอดเงินใช้จ่ายรวม — อัปเดตแบบ Real-Time</p>
                    </div>
                    <div class="ms-auto">
                        <span class="badge bg-white text-dark fw-bold px-3 py-2 rounded-pill" style="font-size:0.75rem;">
                            <?= count($vip_customers); ?> ราย
                        </span>
                    </div>
                </div>
            </div>

            <?php if (!empty($vip_customers)): ?>

            <!-- TOP 3 Hall of Fame Podium -->
            <div class="row g-3 mb-4">
                <?php
                $hof_ranks = [0 => 1, 1 => 2, 2 => 3];
                foreach ($hof_ranks as $idx => $hof_rank):
                    if (!isset($vip_customers[$idx])) continue;
                    $c = $vip_customers[$idx];
                    $letter = mb_substr($c['display_name'], 0, 1, 'UTF-8');
                    $crowns = ['👑', '🥈', '🥉'];
                ?>
                <div class="col-12 col-md-4">
                    <div class="hof-card hof-<?= $hof_rank ?>">
                        <span class="hof-crown"><?= $crowns[$idx] ?></span>
                        <div class="hof-avatar hof-av-<?= $hof_rank ?>"><?= htmlspecialchars($letter) ?></div>
                        <div class="fw-bold fs-5 text-dark mb-1"><?= htmlspecialchars($c['display_name']) ?></div>
                        <?php if (!empty($c['phone'])): ?>
                            <div class="text-muted small mb-2">📞 <?= htmlspecialchars($c['phone']) ?></div>
                        <?php endif; ?>
                        <div class="d-flex justify-content-center gap-3 mt-2">
                            <div class="text-center">
                                <div class="fw-bold text-danger fs-5"><?= number_format($c['total_spent'], 0) ?> ฿</div>
                                <div class="text-muted" style="font-size:0.7rem;">ยอดใช้จ่าย</div>
                            </div>
                            <div class="vr"></div>
                            <div class="text-center">
                                <div class="fw-bold text-primary fs-5"><?= $c['total_orders'] ?></div>
                                <div class="text-muted" style="font-size:0.7rem;">ออเดอร์</div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Full Leaderboard -->
            <div class="card border-0 shadow-sm rounded-4 bg-white">
                <div class="card-header bg-white border-0 px-4 pt-4 pb-2">
                    <h6 class="fw-bold text-dark m-0"><i class="bi bi-list-ol me-2 text-danger"></i>อันดับทั้งหมด (TOP <?= count($vip_customers) ?>)</h6>
                </div>
                <div class="card-body p-3">
                    <div class="d-flex flex-column gap-2" id="tierListContainer">
                        <?php foreach ($vip_customers as $i => $customer):
                            $rank = $i + 1;
                            $tier = getTierInfo($rank);
                            $spend_pct = $max_spent > 0 ? min(100, ($customer['total_spent'] / $max_spent) * 100) : 0;
                            $letter = mb_substr($customer['display_name'], 0, 1, 'UTF-8');
                            $medal_class = $rank <= 3 ? "rank-{$rank}" : 'rank-other';
                        ?>
                        <div class="tier-row <?= $tier['row'] ?>">
                            <!-- Rank Medal -->
                            <div class="rank-medal <?= $medal_class ?>">
                                <?= $rank <= 3 ? ['🥇','🥈','🥉'][$rank-1] : "#{$rank}" ?>
                            </div>

                            <!-- Avatar -->
                            <div class="customer-avatar" style="<?= $tier['av_color'] ?>">
                                <?= htmlspecialchars($letter) ?>
                            </div>

                            <!-- Customer Info -->
                            <div class="flex-grow-1 min-w-0">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <span class="fw-bold text-dark text-truncate"><?= htmlspecialchars($customer['display_name']) ?></span>
                                    <span class="tier-badge <?= $tier['class'] ?>"><?= $tier['label'] ?></span>
                                </div>
                                <?php if (!empty($customer['phone'])): ?>
                                    <div class="text-muted small">📞 <?= htmlspecialchars($customer['phone']) ?></div>
                                <?php endif; ?>
                                <!-- Spending Bar -->
                                <div class="spend-progress mt-1">
                                    <div class="spend-bar" style="width: <?= round($spend_pct) ?>%;"></div>
                                </div>
                            </div>

                            <!-- Stats -->
                            <div class="text-end flex-shrink-0">
                                <div class="fw-bold text-danger"><?= number_format($customer['total_spent'], 0) ?> ฿</div>
                                <div class="text-muted small"><?= $customer['total_orders'] ?> ออเดอร์</div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <?php else: ?>
            <div class="card border-0 shadow-sm rounded-4 bg-white p-5 text-center">
                <i class="bi bi-trophy fs-1 text-muted d-block mb-3"></i>
                <p class="text-muted fs-5">ยังไม่มีข้อมูลออเดอร์เพียงพอสำหรับจัดอันดับ</p>
            </div>
            <?php endif; ?>
        </div>

    </div>

    <!-- Footer -->
    <footer class="py-4 text-center mt-auto">
        <div class="container">
            <small>&copy; <?= date('Y'); ?> TwoFood Administration Panel. All rights reserved.</small>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Chart.js Initialization Script -->
    <script>
        // 1. Chart 1: 5 อันดับเมนูขายดีที่สุด (Doughnut Chart)
        <?php if (count($top5_foods) > 0): ?>
            const top5Labels = <?= json_encode(array_column($top5_foods, 'food_name')); ?>;
            const top5Data = <?= json_encode(array_column($top5_foods, 'total_qty')); ?>;

            const ctxTop5 = document.getElementById('top5Chart').getContext('2d');
            new Chart(ctxTop5, {
                type: 'doughnut',
                data: {
                    labels: top5Labels,
                    datasets: [{
                        data: top5Data,
                        backgroundColor: [
                            '#ff385c',
                            '#ffb000',
                            '#3b82f6',
                            '#10b981',
                            '#8b5cf6'
                        ],
                        borderWidth: 2,
                        borderColor: '#ffffff'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                font: { family: 'Prompt', size: 12 },
                                padding: 15
                            }
                        }
                    }
                }
            });
        <?php endif; ?>

        // 2. Chart 2: รายได้ประจำสัปดาห์ (Bar Chart)
        <?php if (count($daily_revenue) > 0): ?>
            const revenueLabels = <?= json_encode(array_column($daily_revenue, 'order_date')); ?>;
            const revenueData = <?= json_encode(array_column($daily_revenue, 'daily_total')); ?>;

            const ctxRevenue = document.getElementById('revenueChart').getContext('2d');
            new Chart(ctxRevenue, {
                type: 'bar',
                data: {
                    labels: revenueLabels,
                    datasets: [{
                        label: 'รายได้รวม (บาท)',
                        data: revenueData,
                        backgroundColor: 'rgba(255, 56, 92, 0.85)',
                        borderColor: '#ff385c',
                        borderWidth: 1,
                        borderRadius: 8
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                font: { family: 'Prompt' },
                                callback: function(value) { return value + ' ฿'; }
                            }
                        },
                        x: {
                            ticks: { font: { family: 'Prompt' } }
                        }
                    },
                    plugins: {
                        legend: { display: false }
                    }
                }
            });
        <?php endif; ?>
    </script>
    <script src="assets/js/admin-notifications.js"></script>
</body>
</html>
