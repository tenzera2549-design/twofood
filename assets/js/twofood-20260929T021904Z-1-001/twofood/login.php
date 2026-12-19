<?php
session_start();
require_once 'condb.php';
$message = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $phone = trim($_POST['phone']);
    $password = trim($_POST['password']);

    // ดึงข้อมูลผู้ใช้ด้วยเบอร์โทรศัพท์ (หรือ username)
    try {
        $stmt = $conn->prepare("SELECT * FROM users WHERE phone = ? OR username = ?");
        $stmt->execute([$phone, $phone]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$phone]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // ตรวจสอบว่าพบผู้ใช้ และ รหัสผ่านถูกต้องไหม
    if ($user && password_verify($password, $user['password'])) {
        
        // เช็กสถานะถ้ามีการระบุ
        if (isset($user['status']) && $user['status'] === 'rejected') {
            $message = '<div class="alert alert-danger border-0 shadow-sm rounded-3"><i class="bi bi-x-circle me-2"></i>บัญชีของคุณถูกระงับการใช้งาน กรุณาติดต่อแอดมิน</div>';
        } else {
            // บันทึกข้อมูลลง Session และเข้าใช้งานตามปกติ
            $_SESSION['user_id'] = $user['user_id'];
            $_SESSION['fullname'] = !empty($user['fullname']) ? $user['fullname'] : ($user['phone'] ?? $user['username']);
            $_SESSION['role'] = $user['role'];

            // ถ้าเป็น Admin ให้ไปหน้าแอดมิน ถ้าเป็น Customer ให้ไปหน้าแรก
            if ($user['role'] == 'admin') {
                header("Location: admin_dashboard.php");
            } else {
                header("Location: index.php");
            }
            exit();
        }

    } else {
        $message = '<div class="alert alert-danger border-0 shadow-sm rounded-3"><i class="bi bi-exclamation-triangle-fill me-2"></i>เบอร์โทรศัพท์ หรือ รหัสผ่านไม่ถูกต้อง!</div>';
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>เข้าสู่ระบบ - TwoFood</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="bg-light align-items-center justify-content-center">

    <div class="container my-5">
        <div class="row justify-content-center">
            <div class="col-12 col-md-8 col-lg-5">
                
                <div class="text-center mb-4">
                    <a href="index.php" class="navbar-brand navbar-brand-logo justify-content-center fs-1">
                        <span>🍔</span>
                        <span>Two<span style="color: var(--dark);">Food</span></span>
                    </a>
                    <p class="text-muted mt-2">เข้าสู่ระบบด้วยเบอร์โทรศัพท์เพื่อสั่งอาหาร</p>
                </div>

                <div class="card shadow-lg border-0 rounded-4 p-4 p-md-5 bg-white">
                    <h4 class="fw-bold text-center mb-4">เข้าสู่ระบบ</h4>
                    
                    <?= $message; ?>
                    
                    <form method="POST" action="">
                        <div class="mb-3">
                            <label class="form-label fw-semibold text-dark">📱 เบอร์โทรศัพท์</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-telephone-fill"></i></span>
                                <input type="text" name="phone" class="form-control bg-light border-start-0 py-2" placeholder="กรอกเบอร์โทรศัพท์" required>
                            </div>
                        </div>
                        
                        <div class="mb-4">
                            <label class="form-label fw-semibold text-dark">🔒 รหัสผ่าน</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-lock-fill"></i></span>
                                <input type="password" name="password" class="form-control bg-light border-start-0 py-2" placeholder="กรอกรหัสผ่าน" required>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary-custom w-100 py-3 fw-bold mb-3 fs-6">
                            <i class="bi bi-box-arrow-in-right me-2"></i> เข้าสู่ระบบ
                        </button>
                    </form>

                    <div class="text-center mt-3 pt-3 border-top">
                        <p class="mb-0 text-muted small">ยังไม่มีบัญชีสมาชิก? 
                            <a href="register.php" class="fw-bold text-danger text-decoration-none">สมัครสมาชิกด้วยเบอร์โทร</a>
                        </p>
                        <a href="index.php" class="text-secondary small text-decoration-none mt-2 d-inline-block">
                            <i class="bi bi-arrow-left me-1"></i> ย้อนกลับไปหน้าหลัก
                        </a>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>