<?php
session_start();
require_once 'condb.php';

// ตรวจสอบว่าได้ล็อกอินและเป็น Admin หรือไม่
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

$message = '';

// ระบบระงับ/ยกเลิกระงับ บัญชีผู้ใช้
if (isset($_GET['action']) && isset($_GET['id'])) {
    $userId = $_GET['id'];
    $action = $_GET['action'];

    if ($action === 'approve') {
        $newStatus = 'approved';
        $msgText = 'ปลดระงับและอนุมัติบัญชีใช้งานเรียบร้อยแล้ว';
        $msgType = 'success';
    } elseif ($action === 'reject') {
        $newStatus = 'rejected';
        $msgText = 'ระงับการใช้งานบัญชีนี้เรียบร้อยแล้ว';
        $msgType = 'danger';
    }

    if (isset($newStatus)) {
        $stmt = $conn->prepare("UPDATE users SET status = ? WHERE user_id = ?");
        if ($stmt->execute([$newStatus, $userId])) {
            $_SESSION['flash_message'] = '<div class="alert alert-' . $msgType . ' border-0 shadow-sm rounded-3 alert-dismissible fade show mb-4" role="alert">' . $msgText . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
        }
    }
    header("Location: admin_students.php");
    exit();
}

// ดึงข้อความแจ้งเตือน (ถ้ามี)
if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    unset($_SESSION['flash_message']);
}

// ดึงรายชื่อสมาชิกทั้งหมด
$stmt = $conn->query("SELECT * FROM users WHERE role != 'admin' ORDER BY user_id DESC");
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>รายชื่อสมาชิก - TwoFood Admin</title>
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
                        <a class="nav-link text-white fw-bold active" href="admin_students.php"><i class="bi bi-people me-1"></i> รายชื่อสมาชิก</a>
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

    <div class="container my-5 main-content">
        
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
            <div>
                <h3 class="fw-bold m-0 text-dark"><i class="bi bi-people-fill text-danger me-2"></i> รายชื่อสมาชิกทั้งหมด</h3>
                <small class="text-muted">ตรวจสอบเบอร์โทรศัพท์ และสถานะการใช้งานของสมาชิก</small>
            </div>
            <a href="admin_dashboard.php" class="btn btn-outline-secondary rounded-pill px-3 btn-sm"><i class="bi bi-arrow-left me-1"></i> กลับ Dashboard</a>
        </div>

        <?= $message; ?>

        <div class="card shadow-sm border-0 rounded-4 overflow-hidden bg-white">
            <div class="card-header bg-white fw-bold d-flex justify-content-between align-items-center py-3 px-4 border-0">
                <span class="fs-5"><i class="bi bi-person-lines-fill text-danger me-2"></i> สมาชิกในระบบ (<?= count($students); ?> คน)</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-4" style="width: 60px;">#</th>
                                <th>ชื่อ-นามสกุล / ชื่อผู้รับ</th>
                                <th>📱 เบอร์โทรศัพท์</th>
                                <th class="text-center">สถานะใช้งาน</th>
                                <th class="text-center pe-4" style="width: 200px;">การจัดการ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($students) > 0): ?>
                                <?php foreach ($students as $index => $student): ?>
                                <tr>
                                    <td class="ps-4 fw-bold text-muted"><?= $index + 1; ?></td>
                                    <td>
                                        <div class="fw-bold text-dark fs-6"><?= htmlspecialchars(!empty($student['fullname']) ? $student['fullname'] : ($student['phone'] ?? $student['username'])); ?></div>
                                    </td>
                                    <td>
                                        <span class="font-monospace fw-bold text-primary fs-6"><i class="bi bi-telephone me-1"></i><?= htmlspecialchars($student['phone'] ?? $student['username']); ?></span>
                                    </td>
                                    <td class="text-center">
                                        <?php 
                                            $status = $student['status'] ?? 'approved';
                                            if ($status === 'approved') {
                                                echo '<span class="badge bg-success px-3 py-2 rounded-pill fw-semibold"><i class="bi bi-check-circle-fill me-1"></i> ใช้งานได้ปกติ</span>';
                                            } else {
                                                echo '<span class="badge bg-danger px-3 py-2 rounded-pill fw-semibold"><i class="bi bi-x-circle-fill me-1"></i> ถูกระงับใช้งาน</span>';
                                            }
                                        ?>
                                    </td>
                                    <td class="text-center pe-4">
                                        <?php if (($student['status'] ?? 'approved') === 'approved'): ?>
                                            <a href="admin_students.php?action=reject&id=<?= $student['user_id']; ?>" 
                                               class="btn btn-outline-danger btn-sm rounded-pill px-3 fw-semibold" 
                                               onclick="return confirm('ยืนยันการระงับการใช้งานบัญชีนี้?')">
                                               <i class="bi bi-slash-circle me-1"></i> ระงับใช้งาน
                                            </a>
                                        <?php else: ?>
                                            <a href="admin_students.php?action=approve&id=<?= $student['user_id']; ?>" 
                                               class="btn btn-success btn-sm rounded-pill px-3 fw-semibold" 
                                               onclick="return confirm('ปลดระงับใช้งานบัญชีนี้?')">
                                               <i class="bi bi-check-lg me-1"></i> ปลดระงับ
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" class="text-center py-5 text-muted">
                                        <i class="bi bi-people fs-1 d-block mb-2"></i>
                                        ยังไม่มีสมาชิกในระบบ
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