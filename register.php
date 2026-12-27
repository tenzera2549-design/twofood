<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'condb.php';
require_once 'csrf.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrf_verify();
    $phone = trim($_POST['phone']);
    $fullname = trim($_POST['fullname'] ?? '');
    $password = $_POST['password'];

    // 1. ตรวจสอบว่ากรอกข้อมูลครบไหม และความยาวรหัสผ่าน
    if (empty($phone) || empty($password)) {
        $error = 'กรุณากรอกเบอร์โทรศัพท์และรหัสผ่านให้ครบถ้วน';
    } elseif (mb_strlen($password) < 8) {
        $error = 'รหัสผ่านต้องมีความยาวอย่างน้อย 8 ตัวอักษร';
    } else {
        // 2. เช็กว่าเบอร์โทรศัพท์นี้สมัครไปแล้วหรือยัง
        $stmt_check = $conn->prepare("SELECT user_id FROM users WHERE username = ? OR phone = ?");
        $stmt_check->execute([$phone, $phone]);
        
        if ($stmt_check->rowCount() > 0) {
            $error = 'เบอร์โทรศัพท์นี้ถูกใช้งานในการสมัครสมาชิกแล้ว';
        } else {
            // 3. บันทึกข้อมูลลงฐานข้อมูล (กำหนด status เป็น approved ทันที พร้อมเข้ารหัสผ่านด้วย password_hash)
            $display_fullname = !empty($fullname) ? $fullname : $phone;
            $hashed_password  = password_hash($password, PASSWORD_DEFAULT);
            
            // เช็กโครงสร้างตารางก่อนบันทึก
            try {
                $stmt = $conn->prepare("INSERT INTO users (username, phone, password, fullname, status, role) VALUES (?, ?, ?, ?, 'approved', 'customer')");
                $stmt->execute([$phone, $phone, $hashed_password, $display_fullname]);
            } catch (Exception $e) {
                // กรณีตารางเดิมไม่มีคอลัมน์ phone ให้ fallback ใส่ username
                $stmt = $conn->prepare("INSERT INTO users (username, password, fullname, status, role) VALUES (?, ?, ?, 'approved', 'customer')");
                $stmt->execute([$phone, $hashed_password, $display_fullname]);
            }
            
            // ดึง ID ของผู้ใช้ที่เพิ่งสมัคร เพื่อทำการเข้าสู่ระบบทันที
            $stmt_get = $conn->prepare("SELECT user_id FROM users WHERE phone = ? OR username = ? ORDER BY user_id DESC LIMIT 1");
            $stmt_get->execute([$phone, $phone]);
            $new_user = $stmt_get->fetch(PDO::FETCH_ASSOC);

            if ($new_user) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = $new_user['user_id'];
                $_SESSION['fullname'] = $display_fullname;
                $_SESSION['role'] = 'customer';
                $_SESSION['phone'] = $phone;
                remember_me_issue($conn, (int)$new_user['user_id']);
            }

            $success = 'สมัครสมาชิกสำเร็จ! กำลังเข้าสู่ระบบและนำคุณไปยังหน้าหลัก...';
            header("refresh:1.5;url=index.php");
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
    <style>
        body.purple-theme {
            background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 45%, #7c3aed 100%) !important;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Prompt', sans-serif;
            margin: 0;
            padding: 30px 15px;
        }

        .register-logo {
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            font-size: 2.8rem;
            font-weight: 900;
            letter-spacing: -0.5px;
            transition: transform 0.2s ease;
        }
        .register-logo:hover {
            transform: scale(1.04);
        }
        .register-logo .logo-icon {
            font-size: 3rem;
            filter: drop-shadow(0 4px 10px rgba(0, 0, 0, 0.3));
        }
        .register-logo .logo-two {
            color: #ffffff !important;
            font-weight: 900;
            text-shadow: 2px 3px 6px rgba(0, 0, 0, 0.4);
        }
        .register-logo .logo-food {
            color: #facc15 !important;
            font-weight: 900;
            text-shadow: 2px 3px 6px rgba(0, 0, 0, 0.4);
        }

        .sub-heading {
            color: rgba(255, 255, 255, 0.9) !important;
            font-weight: 500;
            font-size: 1rem;
            text-shadow: 0 2px 4px rgba(0,0,0,0.2);
        }

        .register-card {
            border: none !important;
            border-radius: 24px !important;
            background: #ffffff !important;
            box-shadow: 0 25px 60px rgba(0, 0, 0, 0.35) !important;
        }

        .purple-input-group .input-group-text {
            background-color: #f3e8ff !important;
            border-color: #d8b4fe !important;
            color: #7c3aed !important;
        }

        .purple-input-group .form-control {
            background-color: #f3e8ff !important;
            border-color: #d8b4fe !important;
            color: #3b0764 !important;
            font-weight: 500;
            transition: all 0.25s ease;
        }

        .purple-input-group .form-control:focus {
            background-color: #ffffff !important;
            border-color: #7c3aed !important;
            box-shadow: 0 0 0 0.25rem rgba(124, 58, 237, 0.25) !important;
        }

        .purple-input-group .form-control::placeholder {
            color: #a78bfa !important;
            opacity: 0.7;
        }

        .btn-purple-custom {
            background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%) !important;
            color: #ffffff !important;
            border: none !important;
            border-radius: 14px !important;
            font-weight: 700 !important;
            letter-spacing: 0.3px;
            box-shadow: 0 8px 20px rgba(124, 58, 237, 0.4) !important;
            transition: all 0.3s ease !important;
        }

        .btn-purple-custom:hover {
            background: linear-gradient(135deg, #6d28d9 0%, #4c1d95 100%) !important;
            color: #ffffff !important;
            transform: translateY(-2px);
            box-shadow: 0 12px 28px rgba(124, 58, 237, 0.55) !important;
        }

        .btn-purple-custom:active {
            transform: translateY(0);
        }
    </style>
</head>
<body class="purple-theme">

    <div class="container my-5">
        <div class="row justify-content-center">
            <div class="col-12 col-md-8 col-lg-5">
                
                <div class="text-center mb-4">
                    <a href="index.php" class="register-logo justify-content-center">
                        <span class="logo-icon">🍔</span>
                        <span class="logo-two">Two</span><span class="logo-food">Food</span>
                    </a>
                    <p class="sub-heading mt-2">สมัครสมาชิกง่ายๆ เพียงกรอกเบอร์โทรศัพท์</p>
                </div>

                <div class="card register-card p-4 p-md-5">
                    <h4 class="fw-bold text-center mb-4" style="color: #3b0764;">สมัครสมาชิกใหม่</h4>

                    <?php if (!empty($error)): ?>
                        <div class="alert alert-danger border-0 shadow-sm rounded-3 py-2 px-3 small">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($success)): ?>
                        <div class="alert alert-success border-0 shadow-sm rounded-3 py-2 px-3 small">
                            <i class="bi bi-check-circle-fill me-2"></i><?= $success; ?>
                        </div>
                        <script>
                            setTimeout(function() {
                                window.location.href = 'index.php';
                            }, 1500);
                        </script>
                    <?php endif; ?>

                    <form action="register.php" method="POST">
                        <?= csrf_field(); ?>
                        
                        <!-- 1. เบอร์โทรศัพท์ -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold small" style="color: #4c1d95;">📱 เบอร์โทรศัพท์ <span class="text-danger">*</span></label>
                            <div class="input-group purple-input-group">
                                <span class="input-group-text border-end-0"><i class="bi bi-telephone-fill"></i></span>
                                <input type="tel" name="phone" class="form-control border-start-0 py-2 fs-6" placeholder="เช่น 0812345678" pattern="[0-9]{9,10}" title="กรุณากรอกเบอร์โทรศัพท์ 9-10 หลัก" required>
                            </div>
                        </div>

                        <!-- 2. ชื่อ-นามสกุล (ระบุหรือไม่ก็ได้) -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold small" style="color: #4c1d95;">👤 ชื่อ-นามสกุล / ชื่อเรียก</label>
                            <div class="input-group purple-input-group">
                                <span class="input-group-text border-end-0"><i class="bi bi-person-fill"></i></span>
                                <input type="text" name="fullname" class="form-control border-start-0 py-2 fs-6" placeholder="ระบุชื่อสำหรับรับอาหาร (เลือกกรอกหรือไม่ก็ได้)">
                            </div>
                        </div>

                        <!-- 3. Password -->
                        <div class="mb-4">
                            <label class="form-label fw-semibold small" style="color: #4c1d95;">🔒 รหัสผ่าน (อย่างน้อย 8 ตัวอักษร) <span class="text-danger">*</span></label>
                            <div class="input-group purple-input-group">
                                <span class="input-group-text border-end-0"><i class="bi bi-lock-fill"></i></span>
                                <input type="password" name="password" minlength="8" class="form-control border-start-0 py-2 fs-6" placeholder="ตั้งรหัสผ่านอย่างน้อย 8 ตัวอักษร" required>
                            </div>
                        </div>

                        <!-- ปุ่มกดยืนยัน -->
                        <button type="submit" class="btn btn-purple-custom w-100 py-3 fw-bold mb-3 fs-6">
                            <i class="bi bi-person-check-fill me-2"></i> สมัครสมาชิกทันที
                        </button>

                    </form>

                    <div class="text-center mt-3 pt-3 border-top" style="border-color: #f3e8ff !important;">
                        <p class="mb-0 small" style="color: #6b21a8;">มีบัญชีผู้ใช้อยู่แล้ว? 
                            <a href="login.php" class="fw-bold text-decoration-none" style="color: #7c3aed;">เข้าสู่ระบบด้วยเบอร์โทร</a>
                        </p>
                        <a href="index.php" class="small text-decoration-none mt-2 d-inline-block" style="color: #8b5cf6;">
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