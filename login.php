<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'condb.php';
require_once 'csrf.php';
$message = '';

// หากล็อกอินอยู่แล้ว (หรือเพิ่งกู้คืน session จาก Remember-Me) ให้เข้าสู่หน้าที่เหมาะสมทันที
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_SESSION['user_id'])) {
    $sessRole = $_SESSION['role'] ?? 'customer';
    if ($sessRole === 'admin') {
        header("Location: admin_dashboard.php");
    } elseif ($sessRole === 'kitchen' || ($_SESSION['username'] ?? '') === 'admina') {
        header("Location: admin_orders.php");
    } else {
        header("Location: index.php");
    }
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrf_verify();
    $phone = trim($_POST['phone'] ?? '');
    $password = trim($_POST['password'] ?? '');

    // ระบบจำกัดการล็อกอินผิดพลาด: สูงสุด 5 ครั้ง ต่อเบอร์/IP ให้รอ 10 นาที (600 วินาที)
    $client_ip    = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $attempt_key  = md5($client_ip . '|' . $phone);
    $lockout_time = 10 * 60; // 10 นาที
    $max_attempts = 5;

    if (!isset($_SESSION['login_attempts'])) {
        $_SESSION['login_attempts'] = [];
    }

    $attempt_data = $_SESSION['login_attempts'][$attempt_key] ?? ['count' => 0, 'last_attempt' => 0];

    // ตรวจสอบว่าถูกล็อคอยู่หรือไม่
    if ($attempt_data['count'] >= $max_attempts) {
        $time_passed = time() - $attempt_data['last_attempt'];
        if ($time_passed < $lockout_time) {
            $remaining_minutes = ceil(($lockout_time - $time_passed) / 60);
            $message = '<div class="alert alert-danger border-0 shadow-sm rounded-3"><i class="bi bi-shield-lock-fill me-2"></i>เข้าสู่ระบบไม่สำเร็จเกิน ' . $max_attempts . ' ครั้ง กรุณารออีก ' . $remaining_minutes . ' นาที ก่อนลองใหม่อีกครั้ง</div>';
        } else {
            // หมดเวลาหน่วงแล้ว รีเซ็ตตัวนับใหม่
            $_SESSION['login_attempts'][$attempt_key] = ['count' => 0, 'last_attempt' => 0];
            $attempt_data = ['count' => 0, 'last_attempt' => 0];
        }
    }

    if (empty($message)) {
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

        $is_password_valid = false;
        $needs_rehash      = false;

        if ($user && !empty($user['password'])) {
            $db_password = (string)$user['password'];

            // ตรวจสอบว่าเป็น Hash หรือไม่ (ขึ้นต้นด้วย $2y$ หรือ $argon)
            $is_already_hashed = str_starts_with($db_password, '$2y$') || str_starts_with($db_password, '$argon');

            if ($is_already_hashed) {
                // สำหรับรหัสที่แฮชแล้ว ใช้ password_verify()
                if (password_verify($password, $db_password)) {
                    $is_password_valid = true;
                    if (password_needs_rehash($db_password, PASSWORD_DEFAULT)) {
                        $needs_rehash = true;
                    }
                }
            } else {
                // สำหรับผู้ใช้เก่าที่รหัสผ่านยังเป็น plaintext ใช้ hash_equals() เปรียบเทียบ
                if (hash_equals($db_password, $password)) {
                    $is_password_valid = true;
                    $needs_rehash      = true; // ต้องแฮชทับทันที
                }
            }
        }

        // กรณีตรวจสอบผ่าน
        if ($user && $is_password_valid) {
            // หากเป็นผู้ใช้เก่าหรืออัลกอริทึมล้าสมัย ให้แฮชทับลงฐานข้อมูลทันที
            if ($needs_rehash) {
                try {
                    $new_hashed = password_hash($password, PASSWORD_DEFAULT);
                    $stmt_update = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ?");
                    $stmt_update->execute([$new_hashed, $user['user_id']]);
                } catch (Exception $e) { /* ละเว้นกรณีมีปัญหาอัปเดตเพื่อไม่ให้บล็อกการล็อกอิน */ }
            }

            // ล้างประวัติการพยายามล็อกอินผิดพลาด
            unset($_SESSION['login_attempts'][$attempt_key]);

            // เช็กสถานะถ้ามีการระบุ
            if (isset($user['status']) && $user['status'] === 'rejected') {
                $message = '<div class="alert alert-danger border-0 shadow-sm rounded-3"><i class="bi bi-x-circle me-2"></i>บัญชีของคุณถูกระงับการใช้งาน กรุณาติดต่อแอดมิน</div>';
            } else {
                // ป้องกันปัญหา Session Fixation
                session_regenerate_id(true);

                // บันทึกข้อมูลลง Session และเข้าใช้งานตามปกติ
                $_SESSION['user_id'] = $user['user_id'];
                $_SESSION['username'] = $user['username'] ?? '';
                $_SESSION['fullname'] = !empty($user['fullname']) ? $user['fullname'] : ($user['phone'] ?? $user['username']);
                $_SESSION['role'] = $user['role'];
                $_SESSION['profile_image'] = $user['profile_image'] ?? null;

                // จดจำการเข้าสู่ระบบอัตโนมัติ (30 วัน)
                if (!isset($_POST['remember_me']) || $_POST['remember_me'] === '1') {
                    remember_me_issue($conn, (int)$user['user_id']);
                }

                // ตรวจสอบสิทธิ์และนำทางไปยังหน้าที่เหมาะสม
                if ($user['role'] == 'admin') {
                    header("Location: admin_dashboard.php");
                } elseif ($user['role'] == 'kitchen' || ($user['username'] ?? '') === 'admina') {
                    // บัญชีแม่ค้า / ห้องครัว แยกต่างหาก
                    header("Location: admin_orders.php");
                } else {
                    header("Location: index.php");
                }
                exit();
            }

        } else {
            // บันทึกจำนวนครั้งที่ล็อกอินผิดพลาด
            $attempt_data['count']++;
            $attempt_data['last_attempt'] = time();
            $_SESSION['login_attempts'][$attempt_key] = $attempt_data;

            // ใช้ข้อความเดียวกันเสมอ ไม่เปิดเผยว่าเบอร์หรือรหัสผ่านที่ผิด
            $message = '<div class="alert alert-danger border-0 shadow-sm rounded-3"><i class="bi bi-exclamation-triangle-fill me-2"></i>เบอร์โทรหรือรหัสผ่านไม่ถูกต้อง</div>';
        }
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
                    <p class="sub-heading mt-2">เข้าสู่ระบบด้วยเบอร์โทรศัพท์เพื่อสั่งอาหาร</p>
                </div>

                <div class="card register-card p-4 p-md-5">
                    <h4 class="fw-bold text-center mb-4" style="color: #3b0764;">เข้าสู่ระบบ</h4>
                    
                    <?= $message; ?>
                    
                    <form method="POST" action="">
                        <?= csrf_field(); ?>
                        <div class="mb-3">
                            <label class="form-label fw-semibold small" style="color: #4c1d95;">📱 เบอร์โทรศัพท์ หรือ ชื่อผู้ใช้</label>
                            <div class="input-group purple-input-group">
                                <span class="input-group-text border-end-0"><i class="bi bi-person-fill"></i></span>
                                <input type="text" name="phone" class="form-control border-start-0 py-2 fs-6" placeholder="กรอกเบอร์โทรศัพท์ หรือ ชื่อผู้ใช้" required>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label fw-semibold small" style="color: #4c1d95;">🔒 รหัสผ่าน</label>
                            <div class="input-group purple-input-group">
                                <span class="input-group-text border-end-0"><i class="bi bi-lock-fill"></i></span>
                                <input type="password" name="password" class="form-control border-start-0 py-2 fs-6" placeholder="กรอกรหัสผ่าน" required>
                            </div>
                        </div>

                        <div class="form-check mb-4">
                            <input type="hidden" name="remember_me" value="0">
                            <input class="form-check-input" type="checkbox" name="remember_me" value="1" id="rememberMeCheck" checked style="accent-color:#7c3aed;">
                            <label class="form-check-label small fw-semibold" for="rememberMeCheck" style="color:#4c1d95;">
                                จดจำการเข้าสู่ระบบไว้ (ไม่ต้องใส่รหัสใหม่รอบหน้า)
                            </label>
                        </div>

                        <button type="submit" class="btn btn-purple-custom w-100 py-3 fw-bold mb-3 fs-6">
                            <i class="bi bi-box-arrow-in-right me-2"></i> เข้าสู่ระบบ
                        </button>
                    </form>

                    <div class="text-center mt-3 pt-3 border-top" style="border-color: #f3e8ff !important;">
                        <p class="mb-0 small" style="color: #6b21a8;">ยังไม่มีบัญชีสมาชิก? 
                            <a href="register.php" class="fw-bold text-decoration-none" style="color: #7c3aed;">สมัครสมาชิกด้วยเบอร์โทร</a>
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