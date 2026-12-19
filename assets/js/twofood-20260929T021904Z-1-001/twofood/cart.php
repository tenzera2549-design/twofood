<?php
session_start();
require_once 'condb.php';

// ลบรายการออกจากตะกร้า
if (isset($_GET['action']) && $_GET['action'] == 'delete') {
    $id = $_GET['id'];
    unset($_SESSION['cart'][$id]);
    header("Location: cart.php");
    exit();
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ตะกร้าสินค้า - TwoFood</title>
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
            <a href="index.php" class="btn btn-outline-secondary rounded-pill px-4 fw-semibold">
                <i class="bi bi-arrow-left me-1"></i> เลือกอาหารเพิ่ม
            </a>
        </div>
    </nav>

    <div class="container my-5 main-content" style="max-width: 900px;">
        <div class="d-flex align-items-center justify-content-between mb-4">
            <h3 class="fw-bold m-0"><i class="bi bi-cart-fill text-danger me-2"></i> ตะกร้าสินค้าของคุณ</h3>
            <a href="index.php" class="text-danger text-decoration-none fw-semibold small">กลับไปหน้าเมนู <i class="bi bi-chevron-right"></i></a>
        </div>
        
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="py-3 ps-4">รายการอาหาร</th>
                                <th class="py-3 text-center">ราคา/ชิ้น</th>
                                <th class="py-3 text-center">จำนวน</th>
                                <th class="py-3 text-end">ราคารวม</th>
                                <th class="py-3 text-center pe-4">จัดการ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $total_price = 0;
                            if (!empty($_SESSION['cart'])) {
                                foreach ($_SESSION['cart'] as $food_id => $qty) {
                                    $stmt = $conn->prepare("SELECT * FROM foods WHERE food_id = ?");
                                    $stmt->execute([$food_id]);
                                    $food = $stmt->fetch(PDO::FETCH_ASSOC);

                                    if ($food) {
                                        $sum = $food['price'] * $qty;
                                        $total_price += $sum;
                            ?>
                                        <tr>
                                            <td class="py-3 ps-4">
                                                <div class="d-flex align-items-center gap-3">
                                                    <img src="<?= !empty($food['image']) ? 'uploads/' . htmlspecialchars($food['image']) : 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop'; ?>" 
                                                         class="rounded-3 shadow-sm" style="width: 55px; height: 55px; object-fit: cover;" 
                                                         onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                                                    <div>
                                                        <h6 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($food['food_name']); ?></h6>
                                                        <small class="text-muted"><?= htmlspecialchars($food['description'] ?? ''); ?></small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="text-center font-monospace fw-semibold"><?= number_format($food['price'], 2); ?> ฿</td>
                                            <td class="text-center">
                                                <span class="badge bg-light text-dark border px-3 py-2 fs-6 rounded-pill"><?= $qty; ?></span>
                                            </td>
                                            <td class="text-end fw-bold text-danger font-monospace fs-5"><?= number_format($sum, 2); ?> ฿</td>
                                            <td class="text-center pe-4">
                                                <a href="cart.php?action=delete&id=<?= $food_id; ?>" class="btn btn-outline-danger btn-sm rounded-circle p-2" title="ลบรายการนี้">
                                                    <i class="bi bi-trash-fill"></i>
                                                </a>
                                            </td>
                                        </tr>
                            <?php
                                    }
                                }
                            } else {
                                echo '<tr><td colspan="5" class="text-center text-muted py-5">
                                        <i class="bi bi-cart-x fs-1 d-block mb-2 text-secondary"></i>
                                        <p class="mb-2">ไม่มีสินค้าในตะกร้าของคุณ</p>
                                        <a href="index.php" class="btn btn-primary-custom rounded-pill btn-sm px-4">เลือกสั่งอาหารเลย</a>
                                      </td></tr>';
                            }
                            ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!empty($_SESSION['cart'])): ?>
                    <div class="p-4 bg-light d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 border-top">
                        <div>
                            <span class="text-muted d-block small">ยอดรวมทั้งหมด</span>
                            <h3 class="fw-bold m-0 text-danger"><?= number_format($total_price, 2); ?> <span class="fs-6 text-dark">บาท</span></h3>
                        </div>
                        <a href="checkout.php" class="btn btn-primary-custom btn-lg rounded-pill px-5 fw-bold shadow-sm">
                            ดำเนินการสั่งซื้อสินค้า <i class="bi bi-arrow-right ms-2"></i>
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <footer class="py-4 text-center mt-auto">
        <div class="container">
            <small>&copy; <?= date('Y'); ?> TwoFood. All rights reserved.</small>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/theme-customizer.js"></script>
</body>
</html>