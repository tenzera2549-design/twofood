<?php
session_start();
require_once 'condb.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $phone = trim($_POST['phone']);
    $fullname = trim($_POST['fullname'] ?? '');
    $password = $_POST['password'];

    // 1. ตรวจสอบว่ากรอกข้อมูลครบไหม
    if (empty($phone) || empty($password)) {
        $error = 'กรุณากรอกเบอร์โทรศัพท์และรหัสผ่านให้ครบถ้วน';
    } else {
        // 2. เช็กว่าเบอร์โทรศัพท์นี้สมัครไปแล้วหรือยัง
        $stmt_check = $conn->prepare("SELECT user_id FROM users WHERE username = ? OR phone = ?");
        $stmt_check->execute([$phone, $phone]);
        
        if ($stmt_check->rowCount() > 0) {
            $error = 'เบอร์โทรศัพท์นี้ถูกใช้งานในการสมัครสมาชิกแล้ว';
        } else {
            // 3. บันทึกข้อมูลลงฐานข้อมูล (กำหนด status เป็น approved ทันที)
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);
            $display_fullname = !empty($fullname) ? $fullname : $phone;
            
            // เช็กโครงสร้างตารางก่อนบันทึก
            try {
                $stmt = $conn->prepare("INSERT INTO users (username, phone, password, fullname, status, role) VALUES (?, ?, ?, ?, 'approved', 'customer')");
                $stmt->execute([$phone, $phone, $hashed_password, $display_fullname]);
            } catch (Exception $e) {
                // กรณีตารางเดิมไม่มีคอลัมน์ phone ให้ fallback ใส่ username
                $stmt = $conn->prepare("INSERT INTO users (username, password, fullname, status, role) VALUES (?, ?, ?, 'approved', 'customer')");
                $stmt->execute([$phone, $hashed_password, $display_fullname]);
            }
            
            $success = 'สมัครสมาชิกสำเร็จ! กำลังนำคุณไปหน้าเข้าสู่ระบบ...';
            header("refresh:2;url=login.php");
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สมัครสมาชิกด้วยเบอร์โทรศัพท์ - TwoFood</title>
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
                    <p class="text-muted mt-2">สมัครสมาชิกง่ายๆ เพียงกรอกเบอร์โทรศัพท์</p>
                </div>

                <div class="card shadow-lg border-0 rounded-4 p-4 p-md-5 bg-white">
                    <h4 class="fw-bold text-center mb-4">สมัครสมาชิกใหม่</h4>

                    <?php if (!empty($error)): ?>
                        <div class="alert alert-danger border-0 shadow-sm rounded-3 py-2 px-3 small">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($success)): ?>
                        <div class="alert alert-success border-0 shadow-sm rounded-3 py-2 px-3 small">
                            <i class="bi bi-check-circle-fill me-2"></i><?= $success; ?>
                        </div>
                    <?php endif; ?>

                    <form action="register.php" method="POST">
                        
                        <!-- 1. เบอร์โทรศัพท์ -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold text-dark small">📱 เบอร์โทรศัพท์ <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-telephone-fill"></i></span>
                                <input type="tel" name="phone" class="form-control bg-light border-start-0 py-2 fs-6" placeholder="เช่น 0812345678" pattern="[0-9]{9,10}" title="กรุณากรอกเบอร์โทรศัพท์ 9-10 หลัก" required>
                            </div>
                        </div>

                        <!-- 2. ชื่อ-นามสกุล (ระบุหรือไม่ก็ได้) -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold text-dark small">👤 ชื่อ-นามสกุล / ชื่อเรียก</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-person-fill"></i></span>
                                <input type="text" name="fullname" class="form-control bg-light border-start-0 py-2 fs-6" placeholder="ระบุชื่อสำหรับรับอาหาร (เลือกกรอกหรือไม่ก็ได้)">
                            </div>
                        </div>

                        <!-- 3. Password -->
                        <div class="mb-4">
                            <label class="form-label fw-semibold text-dark small">🔒 รหัสผ่าน <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-lock-fill"></i></span>
                                <input type="password" name="password" class="form-control bg-light border-start-0 py-2 fs-6" placeholder="ตั้งรหัสผ่านสำหรับเข้าสู่ระบบ" required>
                            </div>
                        </div>

                        <!-- ปุ่มกดยืนยัน -->
                        <button type="submit" class="btn btn-primary-custom w-100 py-3 fw-bold mb-3 fs-6">
                            <i class="bi bi-person-check-fill me-2"></i> สมัครสมาชิกทันที
                        </button>

                    </form>

                    <div class="text-center mt-3 pt-3 border-top">
                        <p class="mb-0 text-muted small">มีบัญชีผู้ใช้อยู่แล้ว? 
                            <a href="login.php" class="fw-bold text-danger text-decoration-none">เข้าสู่ระบบด้วยเบอร์โทร</a>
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