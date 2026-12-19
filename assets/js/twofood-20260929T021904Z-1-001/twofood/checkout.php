<?php
session_start();
require_once 'condb.php';

if (!isset($_SESSION['user_id']) || empty($_SESSION['cart'])) {
    header("Location: index.php");
    exit();
}

// ====================================================================
// การตั้งค่า EasySlip API & บัญชีรับเงิน
// ====================================================================
define('EASYSLIP_API_KEY', 'YOUR_EASYSLIP_API_KEY'); // ใส่ API Key จาก https://developer.easyslip.com
define('EASYSLIP_API_URL', 'https://developer.easyslip.com/api/v1/verify');
define('RECEIVER_PHONE',   'xxx-xxx-6861');   // เบอร์พร้อมเพย์ของร้าน
define('RECEIVER_ACCOUNT', '0201xxxx6306');  // เลขบัญชี (masked)
define('RECEIVER_NAME',    'นาย นฤพล ศรีพันธ์ลำ'); // ชื่อเจ้าของบัญชี

// ====================================================================
// ฟังก์ชันตรวจสลิปด้วย EasySlip API (ส่งรูปเป็น Base64)
// ====================================================================
function verifySlipWithEasySlip(string $imagePath, float $expectedAmount): array {
    // อ่านไฟล์และแปลงเป็น base64
    if (!file_exists($imagePath)) {
        return ['success' => false, 'message' => 'ไม่พบไฟล์สลิปแล้ว'];
    }

    $imageData   = file_get_contents($imagePath);
    $base64Image = base64_encode($imageData);
    $mime        = mime_content_type($imagePath);

    $payload = json_encode([
        'image' => 'data:' . $mime . ';base64,' . $base64Image,
    ]);

    $ch = curl_init(EASYSLIP_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: APIKEY ' . EASYSLIP_API_KEY,
            'Content-Type: application/json',
        ],
    ]);

    $response  = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($ch) ? curl_error($ch) : null;
    curl_close($ch);

    if ($curlError) {
        return ['success' => false, 'message' => 'ไม่สามารถเชื่อมต่อ EasySlip API: ' . $curlError];
    }

    $result = json_decode($response, true);

    if ($httpCode !== 200 || !isset($result['data'])) {
        $msg = $result['message'] ?? ('ตรวจสอบไม่สำเร็จ (HTTP ' . $httpCode . ')');
        return ['success' => false, 'message' => $msg, 'raw' => $result];
    }

    $data = $result['data'];

    // ตรวจสอบยอดเงิน
    $slipAmount   = (float)($data['amount']['amount'] ?? 0);
    $amountMatch  = abs($slipAmount - $expectedAmount) < 0.01; // ยอมให้ error 1 สตางค์

    // ตรวจสอบบัญชีผู้รับเงิน (ชื่อ / บัญชี)
    $receiverName = $data['receiver']['name'] ?? '';
    $receiverAcct = $data['receiver']['account']['value'] ?? '';
    $accountMatch = (
        str_contains(strtolower($receiverName), 'นฤพล') ||
        str_contains($receiverAcct, '0201') ||
        str_contains($receiverAcct, '6306')
    );

    return [
        'success'      => true,
        'amount_match' => $amountMatch,
        'account_match'=> $accountMatch,
        'slip_amount'  => $slipAmount,
        'receiver'     => $receiverName,
        'ref'          => $data['transRef'] ?? '',
        'data'         => $data,
    ];
}

// ตรวจสอบและเพิ่มคอลัมน์ slip_image ในตาราง orders อัตโนมัติ
// เพิ่ม slip_verified_at และ payment_ref ถ้ายังไม่มี
try { $conn->exec("ALTER TABLE orders ADD COLUMN slip_image VARCHAR(255) DEFAULT NULL"); } catch (Exception $e) {}
try { $conn->exec("ALTER TABLE orders ADD COLUMN slip_verified_at DATETIME DEFAULT NULL"); } catch (Exception $e) {}
try { $conn->exec("ALTER TABLE orders ADD COLUMN payment_ref VARCHAR(100) DEFAULT NULL"); } catch (Exception $e) {}

$stmt = $conn->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

// คำนวณราคารวม
$total_amount = 0;
$order_items  = [];
foreach ($_SESSION['cart'] as $food_id => $qty) {
    $stmt_f = $conn->prepare("SELECT * FROM foods WHERE food_id = ?");
    $stmt_f->execute([$food_id]);
    $f = $stmt_f->fetch(PDO::FETCH_ASSOC);
    if ($f) {
        $subtotal = $f['price'] * $qty;
        $total_amount += $subtotal;
        $order_items[] = [
            'name'     => $f['food_name'],
            'qty'      => $qty,
            'price'    => $f['price'],
            'subtotal' => $subtotal,
        ];
    }
}

$error          = '';
$slip_verify_msg = ''; // ข้อความสถานะการตรวจสลิป
$slip_status    = '';  // 'auto_verified' | 'pending_review' | 'failed'

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        $customer_name   = !empty($_POST['customer_name']) ? trim($_POST['customer_name']) : ($user['fullname'] ?? 'ลูกค้าทั่วไป');
        $pickup_time     = $_POST['pickup_time'] ?? null;
        $slip_image_name = '';
        $order_status    = 'pending'; // ค่าเริ่มต้น — จะเปลี่ยนเป็น 'paid' ถ้าผ่านการตรวจสอบ
        $payment_ref     = null;
        $verified_at     = null;
        $slip_saved_path = '';

        // --- 1. ตรวจสอบและสำรองไฟล์สลิป ---
        if (isset($_FILES['slip_image']) && $_FILES['slip_image']['error'] == 0) {
            $ext             = pathinfo($_FILES['slip_image']['name'], PATHINFO_EXTENSION);
            $slip_image_name = 'slip_' . time() . '_' . rand(1000, 9999) . '.' . strtolower($ext);

            if (!is_dir('uploads/slips')) {
                mkdir('uploads/slips', 0777, true);
            }

            $slip_saved_path = 'uploads/slips/' . $slip_image_name;
            move_uploaded_file($_FILES['slip_image']['tmp_name'], $slip_saved_path);
        } else {
            $error = 'กรุณาอัปโหลดสลิปการโอนเงินเพื่อยืนยันการชำระเงิน';
        }

        if (empty($error)) {

            // --- 2. ตรวจสอบสลิปด้วย EasySlip API ---
            if (EASYSLIP_API_KEY !== 'YOUR_EASYSLIP_API_KEY') {
                $verify = verifySlipWithEasySlip($slip_saved_path, (float)$total_amount);

                if (!$verify['success']) {
                    // API ตอบกลับเสีย — บันทึกไว้และให้ Admin ตรวจสอบเอง
                    $order_status    = 'pending';
                    $slip_verify_msg = '⚠️ ' . $verify['message'] . ' — อยู่ระหว่าง Admin ตรวจสอบสลิป';
                    $slip_status     = 'pending_review';
                } elseif (!$verify['amount_match']) {
                    // ยอดเงินไม่ตรงกัน — block ไม่ให้สั่ง
                    @unlink($slip_saved_path);
                    $error = '❌ ยอดเงินในสลิป (' . number_format($verify['slip_amount'], 2) . ' ฿) ไม่ตรงกับยอดที่ต้องชำระ (' . number_format($total_amount, 2) . ' ฿) — กรุณาโอนให้ครบแล้วอัปโหลดใหม่';
                } elseif (!$verify['account_match']) {
                    // เลขบัญชีผู้รับไม่ใช่ของเรา
                    @unlink($slip_saved_path);
                    $error = '❌ สลิปโอนเงินไปยังบัญชีอื่นที่ไม่ใช่ของ TwoFood — กรุณาสแกน QR Code ในหน้านี้เท่านั้น';
                } else {
                    // ✅ ผ่านการตรวจสอบสำเร็จ!
                    $order_status    = 'paid';
                    $payment_ref     = $verify['ref'];
                    $verified_at     = date('Y-m-d H:i:s');
                    $slip_verify_msg = '✅ ตรวจสอบสลิปสำเร็จ! ยอดเงิน ' . number_format($verify['slip_amount'], 2) . ' ฿ — ref: ' . $payment_ref;
                    $slip_status     = 'auto_verified';
                }
            } else {
                // ยังไม่ได้ตั้งค่า API Key — fallback เป็น manual review
                $order_status    = 'pending';
                $slip_verify_msg = '⚠️ EasySlip API Key ยังไม่ได้ตั้งค่า — Admin จะตรวจสอบสลิปด้วยตนเอง';
                $slip_status     = 'pending_review';
            }

            // --- 3. บันทึกคำสั่งซื้อลง DB (ถ้าไม่มี error) ---
            if (empty($error)) {
                $conn->beginTransaction();

                $stmt_order = $conn->prepare(
                    "INSERT INTO orders (user_id, customer_name, total_amount, pickup_time, slip_image, slip_verified_at, payment_ref, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt_order->execute([
                    $_SESSION['user_id'],
                    $customer_name,
                    $total_amount,
                    $pickup_time,
                    $slip_image_name,
                    $verified_at,
                    $payment_ref,
                    $order_status,
                ]);
                $order_id = $conn->lastInsertId();

                // บันทึก order_details
                $stmt_detail = $conn->prepare("INSERT INTO order_details (order_id, food_id, quantity, price) VALUES (?, ?, ?, ?)");
                foreach ($_SESSION['cart'] as $food_id => $qty) {
                    $stmt_f2 = $conn->prepare("SELECT price FROM foods WHERE food_id = ?");
                    $stmt_f2->execute([$food_id]);
                    $f2 = $stmt_f2->fetch(PDO::FETCH_ASSOC);
                    $stmt_detail->execute([$order_id, $food_id, $qty, $f2['price']]);
                }

                $conn->commit();
                unset($_SESSION['cart']);

                // ขึ้นอยู่กับสถานะ
                if ($order_status === 'paid') {
                    $msg = '✅ แนบสลิปสำเร็จ! ยืนยันการชำระเงินอัตโนมัติแล้ว — สั่งซื้อ #' . $order_id . ' เรียบร้อย!';
                } else {
                    $msg = 'ส่งสลิปเรียบร้อย! อยู่ระหว่าง Admin ตรวจสอป (Order #' . $order_id . ')';
                }

                echo "<script>
                    alert('" . addslashes($msg) . "');
                    window.location.href = 'my_orders.php';
                </script>";
                exit();
            }
        }

    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        $error = 'เกิดข้อผิดพลาดในการสั่งซื้อ: ' . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ชำระเงินและยืนยันการสั่งซื้อ - TwoFood</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

    <!-- Header Navigation -->
    <nav class="navbar navbar-custom sticky-top shadow-sm py-3">
        <div class="container">
            <a class="navbar-brand navbar-brand-logo" href="index.php">
                <span class="fs-2">🍔</span>
                <span>Two<span style="color: var(--dark);">Food</span></span>
            </a>
            <a href="cart.php" class="btn btn-outline-secondary rounded-pill px-4 fw-semibold">
                <i class="bi bi-arrow-left me-1"></i> ย้อนกลับไปตะกร้า
            </a>
        </div>
    </nav>

    <div class="container my-5 main-content" style="max-width: 900px;">
        
        <!-- Checkout Stepper -->
        <div class="card shadow-sm border-0 rounded-4 mb-4 p-4">
            <div class="d-flex justify-content-between text-center position-relative">
                <div class="flex-fill">
                    <span class="badge bg-success rounded-circle p-2 mb-1"><i class="bi bi-check-lg"></i></span>
                    <div class="small fw-semibold">เลือกรายการ</div>
                </div>
                <div class="flex-fill">
                    <span class="badge bg-danger rounded-circle p-2 mb-1"><i class="bi bi-qr-code-scan"></i></span>
                    <div class="small fw-bold text-danger">ชำระเงินก่อนสั่งซื้อ</div>
                </div>
                <div class="flex-fill opacity-50">
                    <span class="badge bg-secondary rounded-circle p-2 mb-1"><i class="bi bi-bag-check"></i></span>
                    <div class="small">สำเร็จ</div>
                </div>
            </div>
        </div>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger border-0 shadow-sm rounded-3 py-2 px-3 mb-4">
                <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error; ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="" enctype="multipart/form-data">
            <div class="row g-4">
                
                <!-- ฝั่งซ้าย: ข้อมูลชำระเงินด้วย PromptPay QR -->
                <div class="col-lg-6">
                    <div class="card shadow-lg border-0 rounded-4 p-4 bg-white h-100">
                        <div class="text-center mb-3">
                            <span class="badge bg-danger text-white px-3 py-2 rounded-pill fs-6 mb-2">
                                <i class="bi bi-shield-check me-1"></i> ชำระเงินผ่าน PromptPay / สแกน QR
                            </span>
                            <h4 class="fw-bold text-dark m-0">สแกนชำระเงินก่อนสั่งซื้อ</h4>
                        </div>

                        <!-- PromptPay Box -->
                        <div class="p-4 bg-light rounded-4 text-center border border-2 border-danger border-opacity-25 my-3">
                            <img src="https://promptpay.io/0812345678/<?= number_format($total_amount, 2, '.', ''); ?>.png" 
                                 alt="PromptPay QR Code" 
                                 class="img-fluid rounded-3 shadow-sm mb-3" 
                                 style="max-width: 220px;"
                                 onerror="this.src='https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=PROMPTPAY_0812345678_<?= $total_amount; ?>';">
                            
                            <div class="fw-bold fs-5 text-dark">ยอดที่ต้องชำระ: <span class="text-danger fs-3"><?= number_format($total_amount, 2); ?></span> บาท</div>
                            <div class="small text-muted mt-2">
                                <div><strong>ชื่อบัญชี:</strong> นาย นฤพล ศรีพันธ์ลำ</div>
                                <div><strong>พร้อมเพย์ (PromptPay):</strong>093-552-6861</div>
                                <div><strong>ธนาคาร:</strong> ออมสิน (MyMo)</div>
                            </div>
                        </div>

                        <div class="mt-3">
                            <label class="form-label fw-bold text-dark">
                                📸 แนบสลิปการโอนเงิน <span class="text-danger">* (จำเป็นต้องแนบ)</span>
                            </label>
                            <div class="border border-2 border-dashed border-danger rounded-3 p-3 text-center bg-white">
                                <i class="bi bi-file-earmark-image fs-1 text-danger mb-2 d-block"></i>
                                <input type="file" name="slip_image" id="slipInput" class="form-control" accept="image/*" onchange="previewSlip(event)" required>
                                <small class="text-muted d-block mt-2">อัปโหลดภาพถ่ายสลิปหรือหลักฐานการโอนเงิน</small>
                                <img id="slipPreview" class="img-fluid rounded-3 mt-3 shadow-sm d-none" style="max-height: 180px; object-fit: contain;">
                            </div>

                            <!-- EasySlip Status Banner -->
                            <div id="easyslipBanner" class="d-none mt-3 p-3 rounded-3 border d-flex align-items-start gap-2" style="font-size:0.88rem;">
                                <span id="easyslipIcon" style="font-size:1.3rem;"></span>
                                <div>
                                    <div id="easyslipTitle" class="fw-bold"></div>
                                    <div id="easyslipDesc" class="text-muted small"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ฝั่งขวา: ข้อมูลผู้รับ และรายการสั่งซื้อ -->
                <div class="col-lg-6">
                    <div class="card shadow-lg border-0 rounded-4 p-4 bg-white h-100 d-flex flex-column">
                        <h5 class="fw-bold mb-4 border-bottom pb-3"><i class="bi bi-person-lines-fill text-danger me-2"></i> ข้อมูลผู้รับอาหาร & สรุปรายการ</h5>

                        <!-- ชื่อผู้รับ -->
                        <div class="mb-3">
                            <label for="customer_name" class="form-label fw-semibold text-dark small">👤 ชื่อผู้สั่งซื้อ / ชื่อรับอาหาร</label>
                            <input type="text" 
                                   name="customer_name" 
                                   id="customer_name" 
                                   class="form-control bg-light py-2" 
                                   value="<?= htmlspecialchars($user['fullname'] ?? $user['phone'] ?? ''); ?>" 
                                   placeholder="ระบุชื่อสำหรับรับอาหาร" 
                                   required>
                        </div>

                        <!-- เวลาเข้ามารับอาหาร -->
                        <div class="mb-4">
                            <label for="pickup_time" class="form-label fw-semibold text-dark small">⏰ ระบุเวลารับอาหารที่สะดวก</label>
                            <input type="time" 
                                   name="pickup_time" 
                                   id="pickup_time" 
                                   class="form-control bg-light py-2" 
                                   required>
                        </div>

                        <!-- ตารางรายการอาหารที่สั่ง -->
                        <div class="p-3 bg-light rounded-3 mb-4 flex-grow-1">
                            <h6 class="fw-bold small text-muted text-uppercase mb-3">รายการอาหารที่เลือก:</h6>
                            <?php foreach ($order_items as $item): ?>
                                <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom border-secondary-subtle small">
                                    <span><?= htmlspecialchars($item['name']); ?> <strong class="text-danger">x<?= $item['qty']; ?></strong></span>
                                    <span class="fw-bold"><?= number_format($item['subtotal'], 2); ?> ฿</span>
                                </div>
                            <?php endforeach; ?>
                            <div class="d-flex justify-content-between align-items-center pt-2 fw-bold text-dark fs-5">
                                <span>ราคารวมทั้งสิ้น:</span>
                                <span class="text-danger"><?= number_format($total_amount, 2); ?> ฿</span>
                            </div>
                        </div>

                        <button type="submit" id="submitBtn" class="btn btn-primary-custom w-100 py-3 fw-bold fs-5 shadow">
                            <i class="bi bi-shield-check me-2"></i> ยืนยันสลิป &amp; สั่งซื้อ
                        </button>
                        <!-- Loading Indicator -->
                        <div id="verifyLoader" class="d-none text-center py-3">
                            <div class="spinner-border text-danger" role="status"></div>
                            <p class="text-muted small mt-2">🔍 กำลังตรวจสอบสลิปด้วย EasySlip API...</p>
                        </div>
                    </div>
                </div>

            </div>
        </form>
    </div>

    <!-- Footer -->
    <footer class="py-4 text-center mt-auto">
        <div class="container">
            <small>&copy; <?= date('Y'); ?> TwoFood. All rights reserved.</small>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Set default time to +20 mins from now
        const now = new Date();
        now.setMinutes(now.getMinutes() + 20);
        const hours = String(now.getHours()).padStart(2, '0');
        const minutes = String(now.getMinutes()).padStart(2, '0');
        document.getElementById('pickup_time').value = `${hours}:${minutes}`;

        function previewSlip(event) {
            const preview = document.getElementById('slipPreview');
            const file = event.target.files[0];
            if (file) {
                preview.src = URL.createObjectURL(file);
                preview.classList.remove('d-none');
                showEasySlipBanner('info', '🔍 พร้อมตรวจสอบสลิปอัตโนมัติ', 'เมื่อกดยืนยัน EasySlip API จะตรวจสอบยอดเงินและบัญชีผู้รับทันที — ใช่เวลาไม่กี่วินาที');
            }
        }

        function showEasySlipBanner(type, title, desc) {
            const banner = document.getElementById('easyslipBanner');
            const icon   = document.getElementById('easyslipIcon');
            const tEl    = document.getElementById('easyslipTitle');
            const dEl    = document.getElementById('easyslipDesc');

            banner.className = 'mt-3 p-3 rounded-3 border d-flex align-items-start gap-2';

            if (type === 'success') {
                banner.classList.add('bg-success-subtle', 'border-success');
                icon.textContent = '✅';
            } else if (type === 'error') {
                banner.classList.add('bg-danger-subtle', 'border-danger');
                icon.textContent = '❌';
            } else {
                banner.classList.add('bg-info-subtle', 'border-info');
                icon.textContent = '🔍';
            }

            tEl.textContent = title;
            dEl.textContent = desc;
        }

        // แสดง Loading เมื่อ Submit
        document.querySelector('form').addEventListener('submit', function () {
            const submitBtn    = document.getElementById('submitBtn');
            const loader       = document.getElementById('verifyLoader');
            if (submitBtn) submitBtn.classList.add('d-none');
            if (loader)    loader.classList.remove('d-none');
        });
    </script>
    <script src="assets/js/theme-customizer.js"></script>
</body>
</html>