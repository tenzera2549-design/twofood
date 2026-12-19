<?php
session_start();
require_once 'condb.php';

// ตรวจสิทธิ์ Admin
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// เพิ่ม category column หากยังไม่มี
try {
    $conn->exec("ALTER TABLE foods ADD COLUMN IF NOT EXISTS category ENUM('main','drink','dessert','snack') NOT NULL DEFAULT 'main'");
} catch (Exception $e) { /* column อาจมีอยู่แล้ว */ }

// --- 1. สลับสถานะ แสดงผล / ซ่อนเมนู (Toggle Availability) ---
if (isset($_GET['toggle_id'])) {
    $food_id = intval($_GET['toggle_id']);
    $current_status = intval($_GET['status']);
    $new_status = ($current_status == 1) ? 0 : 1;

    $stmt = $conn->prepare("UPDATE foods SET is_available = ? WHERE food_id = ?");
    $stmt->execute([$new_status, $food_id]);
    header("Location: admin_foods.php");
    exit();
}

// --- 2. ระบบเพิ่มเมนูอาหารใหม่ ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'add') {
    $food_name = trim($_POST['food_name']);
    $description = trim($_POST['description']);
    $price = floatval($_POST['price']);
    $image_name = '';

    if (isset($_FILES['image']) && $_FILES['image']['error'] == 0) {
        $ext = pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION);
        $image_name = 'food_' . time() . '.' . $ext;
        if (!is_dir('uploads')) { mkdir('uploads', 0777, true); }
        move_uploaded_file($_FILES['image']['tmp_name'], 'uploads/' . $image_name);
    }

    $stmt = $conn->prepare("INSERT INTO foods (food_name, description, price, image, category, is_available) VALUES (?, ?, ?, ?, ?, 1)");
    $stmt->execute([$food_name, $description, $price, $image_name, $_POST['category'] ?? 'main']);
    header("Location: admin_foods.php?msg=added");
    exit();
}

// --- 3. ระบบลบเมนูอาหาร ---
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $stmt_img = $conn->prepare("SELECT image FROM foods WHERE food_id = ?");
    $stmt_img->execute([$delete_id]);
    $img = $stmt_img->fetchColumn();
    if ($img && file_exists('uploads/' . $img)) { unlink('uploads/' . $img); }

    $stmt = $conn->prepare("DELETE FROM foods WHERE food_id = ?");
    $stmt->execute([$delete_id]);
    header("Location: admin_foods.php?msg=deleted");
    exit();
}

// --- 4. ดึงข้อมูลเมนูทั้งหมด ---
$stmt = $conn->prepare("SELECT * FROM foods ORDER BY food_id DESC");
$stmt->execute();
$foods = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการเมนูอาหาร - TwoFood Admin</title>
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
                        <a class="nav-link text-white fw-bold active" href="admin_foods.php"><i class="bi bi-card-list me-1"></i> จัดการเมนูอาหาร</a>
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

    <div class="container my-5 main-content">
        
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
            <div>
                <h3 class="fw-bold m-0 text-dark"><i class="bi bi-card-list text-danger me-2"></i> จัดการเมนูอาหาร</h3>
                <small class="text-muted">เพิ่มรายการอาหารใหม่ หรือสลับเปิด/ปิดการจำหน่ายหน้าร้าน</small>
            </div>
            <a href="admin_dashboard.php" class="btn btn-outline-secondary rounded-pill px-3 btn-sm"><i class="bi bi-arrow-left me-1"></i> กลับ Dashboard</a>
        </div>

        <div class="row g-4">
            <!-- ฟอร์มเพิ่มเมนูอาหาร -->
            <div class="col-lg-4">
                <div class="card shadow-sm border-0 rounded-4 bg-white">
                    <div class="card-header bg-danger text-white fw-bold py-3 px-4 rounded-top-4 border-0">
                        <i class="bi bi-plus-circle-fill me-2"></i> เพิ่มเมนูอาหารใหม่
                    </div>
                    <div class="card-body p-4">
                        <form action="admin_foods.php" method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="add">
                            
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">ชื่อเมนูอาหาร <span class="text-danger">*</span></label>
                                <input type="text" name="food_name" class="form-control" placeholder="เช่น ข้าวกะเพราหมูกรอบ ไข่ดาว" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">รายละเอียด / คำอธิบาย</label>
                                <textarea name="description" class="form-control" rows="2" placeholder="เช่น เผ็ดน้อย, เสิร์ฟพร้อมน้ำซุปร้อนๆ"></textarea>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">ราคา (บาท) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="number" step="0.01" name="price" class="form-control" placeholder="50.00" required>
                                    <span class="input-group-text bg-light text-muted">บาท</span>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-dark small">หมวดหมู่อาหาร <span class="text-danger">*</span></label>
                                <select name="category" class="form-select">
                                    <option value="main">🍚 ของคาว / อาหารหลัก</option>
                                    <option value="drink">🥤 น้ำ / เครื่องดื่ม</option>
                                    <option value="dessert">🧁 ของหวาน</option>
                                    <option value="snack">🍟 สแน็ค / ทานเล่น</option>
                                </select>
                            </div>

                            <div class="mb-4">
                                <label class="form-label fw-semibold text-dark small">รูปภาพประกอบเมนู</label>
                                <input type="file" name="image" class="form-control" accept="image/*" onchange="previewFood(event)">
                                <img id="foodPreview" class="img-fluid rounded-3 mt-3 shadow-sm d-none" style="max-height: 140px; width: 100%; object-fit: cover;">
                            </div>

                            <button type="submit" class="btn btn-primary-custom w-100 fw-bold py-3">
                                <i class="bi bi-save me-2"></i> บันทึกเมนูอาหารใหม่
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- ตารางแสดงเมนูพร้อมปุ่มเปิด/ปิด -->
            <div class="col-lg-8">
                <div class="card shadow-sm border-0 rounded-4 bg-white overflow-hidden">
                    <div class="card-header bg-white fw-bold d-flex justify-content-between align-items-center py-3 px-4 border-0">
                        <span class="fs-5"><i class="bi bi-list-stars text-danger me-2"></i> รายการเมนูทั้งหมด (<?= count($foods); ?> รายการ)</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-4" style="width: 80px;">รูปภาพ</th>
                                        <th>ชื่อเมนู & รายละเอียด</th>
                                        <th>ราคา</th>
                                        <th class="text-center">สถานะหน้าร้าน</th>
                                        <th class="text-center pe-4">จัดการ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($foods) > 0): ?>
                                        <?php foreach ($foods as $food): 
                                            $is_on = ($food['is_available'] ?? 1) == 1;
                                        ?>
                                            <tr class="<?= $is_on ? '' : 'bg-light opacity-75'; ?>">
                                                <td class="ps-4">
                                                    <img src="<?= !empty($food['image']) ? 'uploads/' . htmlspecialchars($food['image']) : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop'; ?>" 
                                                         class="rounded-3 shadow-sm" style="width: 55px; height: 55px; object-fit: cover;" alt="food"
                                                         onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                                                </td>
                                                <td>
                                                    <div class="fw-bold text-dark"><?= htmlspecialchars($food['food_name']); ?></div>
                                                    <?php
                                                    $catInfo = [
                                                        'main'    => ['🍚 ของคาว', 'bg-warning-subtle text-dark'],
                                                        'drink'   => ['🥤 น้ำ', 'bg-info-subtle text-dark'],
                                                        'dessert' => ['🧁 ของหวาน', 'bg-pink-subtle text-dark'],
                                                        'snack'   => ['🍟 สแน็ค', 'bg-secondary-subtle text-dark'],
                                                    ];
                                                    $cat = $food['category'] ?? 'main';
                                                    [$catLabel, $catClass] = $catInfo[$cat] ?? ['🍚 ของคาว', 'bg-warning-subtle text-dark'];
                                                    ?>
                                                    <span class="badge <?= $catClass ?> border px-2 py-1 rounded-pill small"><?= $catLabel ?></span>
                                                    <div><small class="text-muted"><?= htmlspecialchars($food['description'] ?? ''); ?></small></div>
                                                </td>
                                                <td class="fw-bold text-danger font-monospace fs-6"><?= number_format($food['price'], 2); ?> ฿</td>
                                                
                                                <!-- ปุ่มสวิตช์ ติ๊กเปิด/ปิด การแสดงผล -->
                                                <td class="text-center">
                                                    <a href="admin_foods.php?toggle_id=<?= $food['food_id']; ?>&status=<?= $food['is_available'] ?? 1; ?>" 
                                                       class="btn btn-sm <?= $is_on ? 'btn-success' : 'btn-secondary'; ?> rounded-pill px-3 fw-semibold">
                                                        <i class="bi <?= $is_on ? 'bi-check-circle-fill' : 'bi-eye-slash-fill'; ?> me-1"></i>
                                                        <?= $is_on ? 'เปิดขายอยู่' : 'ปิดซ่อนเมนู'; ?>
                                                    </a>
                                                </td>

                                                <td class="text-center pe-4">
                                                    <a href="admin_foods.php?delete_id=<?= $food['food_id']; ?>" 
                                                       class="btn btn-outline-danger btn-sm rounded-circle p-2"
                                                       title="ลบรายการเมนูนี้"
                                                       onclick="return confirm('ยืนยันว่าต้องการลบเมนูนี้ออกจากระบบถาวร?');">
                                                        <i class="bi bi-trash-fill"></i>
                                                    </a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="5" class="text-center py-5 text-muted">
                                                <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                                                ยังไม่มีรายการอาหารในระบบ
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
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
    <script>
        function previewFood(event) {
            const preview = document.getElementById('foodPreview');
            const file = event.target.files[0];
            if (file) {
                preview.src = URL.createObjectURL(file);
                preview.classList.remove('d-none');
            }
        }
    </script>
    <script src="assets/js/admin-notifications.js"></script>
</body>
</html>