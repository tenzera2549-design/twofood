<?php
session_start();
require_once 'condb.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];

// ดึงออเดอร์ของลูกค้า รวมอาหารในออเดอร์เดียวกัน
try {
    $stmt = $conn->prepare("
        SELECT 
            o.order_id,
            o.total_amount,
            o.status,
            o.pickup_time,
            o.slip_image,
            o.created_at,
            r.review_id,
            r.rating,
            r.comment AS review_comment,
            GROUP_CONCAT(CONCAT(f.food_name, ' x', od.quantity) ORDER BY f.food_name SEPARATOR '||') AS items
        FROM orders o
        JOIN order_details od ON o.order_id = od.order_id
        JOIN foods f ON od.food_id = f.food_id
        LEFT JOIN reviews r ON o.order_id = r.order_id AND o.user_id = r.user_id
        WHERE o.user_id = ?
        GROUP BY o.order_id, o.total_amount, o.status, o.pickup_time, o.slip_image, o.created_at, r.review_id, r.rating, r.comment
        ORDER BY o.order_id DESC
    ");
    $stmt->execute([$user_id]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $orders = [];
}

// นับแยกสถานะ
$count_active    = count(array_filter($orders, fn($o) => in_array($o['status'], ['pending','paid','cooking'])));
$count_completed = count(array_filter($orders, fn($o) => $o['status'] === 'completed'));
$count_cancelled = count(array_filter($orders, fn($o) => $o['status'] === 'cancelled'));
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ติดตามออเดอร์ของฉัน - TwoFood</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Prompt', sans-serif;
            background: #f8fafc;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        /* ===== TOPBAR ===== */
        .myorder-topbar {
            background: #fff;
            border-bottom: 1px solid #e2e8f0;
            padding: 14px 0;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 1px 8px rgba(0,0,0,.06);
        }
        .brand-logo {
            font-size: 1.4rem;
            font-weight: 800;
            text-decoration: none;
            color: #1e293b;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .brand-logo span.red { color: #ef4444; }

        /* ===== SUMMARY PILLS ===== */
        .summary-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 18px;
            border-radius: 999px;
            font-size: .85rem;
            font-weight: 700;
            border: 1.5px solid transparent;
        }
        .sp-active   { background: #fff7ed; border-color: #fed7aa; color: #c2410c; }
        .sp-done     { background: #f0fdf4; border-color: #bbf7d0; color: #15803d; }
        .sp-cancel   { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }

        /* ===== ORDER CARD ===== */
        .order-card {
            background: #fff;
            border-radius: 20px;
            border: 1.5px solid #e2e8f0;
            box-shadow: 0 2px 12px rgba(0,0,0,.05);
            margin-bottom: 20px;
            overflow: hidden;
            transition: box-shadow .2s, transform .2s;
        }
        .order-card:hover {
            box-shadow: 0 8px 28px rgba(0,0,0,.1);
            transform: translateY(-2px);
        }

        /* Header stripe */
        .oc-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 14px 20px;
            flex-wrap: wrap;
            gap: 10px;
            border-bottom: 1px solid #f1f5f9;
        }
        .oc-head.h-pending  { background: #fffbeb; }
        .oc-head.h-cooking  { background: #eff6ff; }
        .oc-head.h-done     { background: #f0fdf4; }
        .oc-head.h-cancel   { background: #fef2f2; }

        .order-num {
            font-size: 1.1rem;
            font-weight: 800;
            color: #1e293b;
        }
        .order-meta-badge {
            font-size: .8rem;
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #e2e8f0;
            border-radius: 999px;
            padding: 3px 12px;
            font-weight: 600;
        }

        /* Status pill */
        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            border-radius: 999px;
            padding: 5px 14px;
            font-size: .82rem;
            font-weight: 700;
        }
        .sp-pill-pending  { background: #fef3c7; color: #92400e; }
        .sp-pill-cooking  { background: #dbeafe; color: #1e40af; }
        .sp-pill-done     { background: #d1fae5; color: #065f46; }
        .sp-pill-cancel   { background: #fee2e2; color: #991b1b; }

        /* ===== PROGRESS STEPPER ===== */
        .stepper {
            display: flex;
            align-items: center;
            padding: 18px 20px 12px;
            gap: 0;
        }
        .step {
            display: flex;
            flex-direction: column;
            align-items: center;
            flex: 1;
            position: relative;
        }
        .step::before {
            content: '';
            position: absolute;
            top: 19px;
            left: -50%;
            right: 50%;
            height: 3.5px;
            background: #e2e8f0;
            z-index: 0;
            transition: background 0.3s ease;
        }
        .step:first-child::before { display: none; }
        .step.done::before, .step.active::before { background: #10b981; }

        .step-circle {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            font-weight: 700;
            position: relative;
            z-index: 1;
            border: 2.5px solid #cbd5e1;
            background: #fff;
            color: #94a3b8;
            transition: all .3s ease;
        }
        
        /* Completed Step (Green) */
        .step.done .step-circle {
            background: #10b981;
            border-color: #10b981;
            color: #fff;
        }
        .step.done .step-label {
            color: #059669;
            font-weight: 700;
        }

        /* Active Pending (Amber) */
        .step.active-pending .step-circle {
            background: #f59e0b;
            border-color: #f59e0b;
            color: #fff;
            box-shadow: 0 0 0 4px rgba(245, 158, 11, 0.25);
        }
        .step.active-pending .step-label {
            color: #d97706;
            font-weight: 800;
        }

        /* Active Cooking (Blue) */
        .step.active-cooking .step-circle {
            background: #3b82f6;
            border-color: #3b82f6;
            color: #fff;
            box-shadow: 0 0 0 4px rgba(59, 130, 246, 0.25);
        }
        .step.active-cooking .step-label {
            color: #2563eb;
            font-weight: 800;
        }

        /* Active Completed (Green) */
        .step.active-completed .step-circle {
            background: #10b981;
            border-color: #10b981;
            color: #fff;
            box-shadow: 0 0 0 4px rgba(16, 185, 129, 0.25);
        }
        .step.active-completed .step-label {
            color: #059669;
            font-weight: 800;
        }

        .step-label {
            font-size: .75rem;
            margin-top: 6px;
            color: #94a3b8;
            font-weight: 600;
            text-align: center;
        }

        /* ===== FOOD LIST ===== */
        .food-list-box {
            background: #f8fafc;
            border-radius: 12px;
            padding: 12px 16px;
            font-size: .9rem;
        }
        .food-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 4px 0;
            color: #334155;
        }
        .food-row + .food-row { border-top: 1px dashed #e2e8f0; margin-top: 4px; padding-top: 8px; }
        .food-qty-badge {
            background: #ef4444;
            color: #fff;
            border-radius: 999px;
            padding: 1px 8px;
            font-size: .75rem;
            font-weight: 700;
        }

        /* ===== SLIP THUMBNAIL ===== */
        .slip-thumb-wrap { text-align: center; }
        .slip-thumb {
            width: 70px;
            height: 60px;
            object-fit: cover;
            border-radius: 10px;
            border: 2px solid #e2e8f0;
            cursor: pointer;
            transition: transform .2s, box-shadow .2s;
        }
        .slip-thumb:hover {
            transform: scale(1.12);
            box-shadow: 0 4px 14px rgba(0,0,0,.18);
        }

        /* ===== PRICE ===== */
        .price-big {
            font-size: 1.4rem;
            font-weight: 800;
            color: #ef4444;
        }

        /* ===== REVIEW SECTION ===== */
        .review-section {
            background: linear-gradient(90deg, #fffbeb, #fefce8);
            border-radius: 12px;
            padding: 12px 16px;
            border: 1px dashed #fde68a;
            margin-top: 12px;
        }

        /* ===== STAR RATING ===== */
        .star-rating i { transition: transform .15s; cursor: pointer; }
        .star-rating i:hover { transform: scale(1.25); }

        /* ===== EMPTY STATE ===== */
        .empty-state {
            text-align: center;
            padding: 80px 24px;
            color: #94a3b8;
        }
        .empty-icon { font-size: 5rem; opacity: .35; margin-bottom: 16px; }

        /* ===== REFRESH INDICATOR ===== */
        .blink-dot {
            width: 8px; height: 8px;
            border-radius: 50%;
            background: #10b981;
            animation: blink 1.6s infinite;
            display: inline-block;
        }
        @keyframes blink { 0%,100%{opacity:1} 50%{opacity:.25} }

        /* ===== MODAL ===== */
        .modal-content { border-radius: 20px; border: none; }
        .slip-full-img {
            border-radius: 14px;
            box-shadow: 0 6px 24px rgba(0,0,0,.14);
            max-height: 70vh;
            width: 100%;
            object-fit: contain;
        }
    </style>
</head>
<body>

    <!-- ===== TOPBAR ===== -->
    <div class="myorder-topbar">
        <div class="container d-flex align-items-center justify-content-between flex-wrap gap-2">
            <a href="index.php" class="brand-logo">
                🍔 Two<span class="red">Food</span>
            </a>
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted small d-flex align-items-center gap-2">
                    <span class="blink-dot"></span> อัปเดตสดอัตโนมัติ
                </span>
                <a href="index.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3">
                    <i class="bi bi-house me-1"></i> หน้าหลัก
                </a>
                <a href="cart.php" class="btn btn-sm btn-danger rounded-pill px-3 text-white">
                    <i class="bi bi-cart me-1"></i> ตะกร้า
                </a>
            </div>
        </div>
    </div>

    <!-- ===== CONTENT ===== -->
    <div class="container my-4 flex-grow-1" style="max-width:880px;">

        <!-- Page Header -->
        <div class="mb-4">
            <h2 class="fw-bold mb-1" style="color:#1e293b;">
                <i class="bi bi-receipt-cutoff text-danger me-2"></i> ออเดอร์ของฉัน
            </h2>
            <p class="text-muted mb-3">ติดตามสถานะและประวัติการสั่งซื้อทั้งหมด</p>

            <!-- Summary Pills -->
            <div class="d-flex flex-wrap gap-2">
                <span class="summary-pill sp-active">
                    <i class="bi bi-fire"></i> กำลังดำเนินการ <?= $count_active ?> รายการ
                </span>
                <span class="summary-pill sp-done">
                    <i class="bi bi-check-circle-fill"></i> เสร็จสิ้น <?= $count_completed ?> รายการ
                </span>
                <?php if ($count_cancelled > 0): ?>
                <span class="summary-pill sp-cancel">
                    <i class="bi bi-x-circle"></i> ยกเลิก <?= $count_cancelled ?> รายการ
                </span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Flash Messages -->
        <?php if (isset($_SESSION['review_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm fw-semibold mb-4">
            <i class="bi bi-check-circle-fill me-2"></i> <?= htmlspecialchars($_SESSION['review_success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['review_success']); endif; ?>

        <?php if (isset($_SESSION['review_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm fw-semibold mb-4">
            <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($_SESSION['review_error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['review_error']); endif; ?>

        <!-- ===== ORDER LIST ===== -->
        <?php if (count($orders) > 0): ?>
            <?php foreach ($orders as $row):
                $raw_status   = trim((string)($row['status'] ?? 'pending'));
                $status_clean = strtolower($raw_status);

                // เช็คสถานะภาษาอังกฤษและภาษาไทยอย่างรัดกุม
                $is_pending   = in_array($status_clean, ['pending', 'paid', 'รอดำเนินการ', 'รอตรวจสอบสลิป', 'รอร้านรับออเดอร์']);
                $is_cooking   = in_array($status_clean, ['cooking', 'processing', 'กำลังทำ', 'กำลังปรุง']);
                $is_completed = in_array($status_clean, ['completed', 'finished', 'done', 'เสร็จแล้ว', 'พร้อมรับ']);
                $is_cancelled = in_array($status_clean, ['cancelled', 'canceled', 'ยกเลิก']);

                if ($is_cooking) {
                    $headClass = 'h-cooking';
                    $pillClass = 'sp-pill-cooking';
                    $pillText  = '🍳 กำลังทำ';
                } elseif ($is_completed) {
                    $headClass = 'h-done';
                    $pillClass = 'sp-pill-done';
                    $pillText  = '✅ เสร็จแล้ว';
                } elseif ($is_cancelled) {
                    $headClass = 'h-cancel';
                    $pillClass = 'sp-pill-cancel';
                    $pillText  = '❌ ยกเลิกแล้ว';
                } else {
                    $headClass = 'h-pending';
                    $pillClass = 'sp-pill-pending';
                    $pillText  = '⏳ รอดำเนินการ';
                }

                // แยกรายการอาหาร
                $food_items = [];
                if (!empty($row['items'])) {
                    foreach (explode('||', $row['items']) as $item) {
                        if (preg_match('/^(.+) x(\d+)$/', trim($item), $m)) {
                            $food_items[] = ['name' => $m[1], 'qty' => $m[2]];
                        } else {
                            $food_items[] = ['name' => trim($item), 'qty' => 1];
                        }
                    }
                }
            ?>
            <div class="order-card">
                <!-- Header -->
                <div class="oc-head <?= $headClass ?>">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="order-num">ออเดอร์ <span style="color:#ef4444;">#<?= $row['order_id'] ?></span></span>
                        <?php if (!empty($row['created_at'])): ?>
                        <span class="order-meta-badge">
                            <i class="bi bi-calendar3 me-1"></i><?= date('d/m/Y H:i', strtotime($row['created_at'])) ?> น.
                        </span>
                        <?php endif; ?>
                        <?php if (!empty($row['pickup_time'])): ?>
                        <span class="order-meta-badge" style="background:#fef3c7;border-color:#fde68a;color:#92400e;">
                            <i class="bi bi-clock me-1"></i>รับ <?= date('H:i', strtotime($row['pickup_time'])) ?> น.
                        </span>
                        <?php endif; ?>
                    </div>
                    <span class="status-pill <?= $pillClass ?>"><?= $pillText ?></span>
                </div>

                <!-- Progress Stepper Tracker (ไม่แสดงถ้ายกเลิก) -->
                <?php if (!$is_cancelled): ?>
                <?php 
                    // Step 1: รอดำเนินการ (Active เมื่อเป็น pending, Done เมื่อเข้าสู่ cooking หรือ completed)
                    $s1_done   = ($is_cooking || $is_completed);
                    $s1_active = !$s1_done;
                    $s1_class  = $s1_done ? 'done' : ($s1_active ? 'active active-pending' : '');

                    // Step 2: กำลังทำ (Active เมื่อเป็น cooking, Done เมื่อเป็น completed)
                    $s2_done   = $is_completed;
                    $s2_active = $is_cooking;
                    $s2_class  = $s2_done ? 'done' : ($s2_active ? 'active active-cooking' : '');

                    // Step 3: เสร็จแล้ว (Active/Done เมื่อเป็น completed เท่านั้น)
                    $s3_active = $is_completed;
                    $s3_class  = $s3_active ? 'done active active-completed' : '';
                ?>
                <div class="stepper">
                    <!-- Step 1: รอดำเนินการ -->
                    <div class="step <?= $s1_class ?>">
                        <div class="step-circle">
                            <?= $s1_done ? '<i class="bi bi-check2"></i>' : '<i class="bi bi-hourglass-split"></i>' ?>
                        </div>
                        <div class="step-label">รอดำเนินการ</div>
                    </div>
                    <!-- Step 2: กำลังทำ -->
                    <div class="step <?= $s2_class ?>">
                        <div class="step-circle">
                            <?= $s2_done ? '<i class="bi bi-check2"></i>' : '<i class="bi bi-egg-fried"></i>' ?>
                        </div>
                        <div class="step-label">กำลังทำ</div>
                    </div>
                    <!-- Step 3: เสร็จแล้ว -->
                    <div class="step <?= $s3_class ?>">
                        <div class="step-circle">
                            <i class="bi bi-check2-circle"></i>
                        </div>
                        <div class="step-label">เสร็จแล้ว</div>
                    </div>
                </div>
                <?php else: ?>
                <div class="px-4 py-3">
                    <div class="alert alert-danger py-2 mb-0 rounded-3 small fw-semibold">
                        <i class="bi bi-info-circle me-1"></i> ออเดอร์นี้ถูกยกเลิกแล้ว กรุณาติดต่อร้านหากต้องการข้อมูลเพิ่มเติม
                    </div>
                </div>
                <?php endif; ?>

                <!-- Body -->
                <div class="px-4 pb-4 pt-2">
                    <div class="row g-3 align-items-start">
                        <!-- รายการอาหาร -->
                        <div class="col-md-7">
                            <div class="fw-bold text-muted small text-uppercase mb-2">
                                <i class="bi bi-list-ul me-1"></i> รายการอาหาร
                            </div>
                            <div class="food-list-box">
                                <?php if (!empty($food_items)): ?>
                                    <?php foreach ($food_items as $fi): ?>
                                    <div class="food-row">
                                        <span class="fw-semibold"><?= htmlspecialchars($fi['name']) ?></span>
                                        <span class="food-qty-badge">x<?= $fi['qty'] ?></span>
                                    </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="text-muted small">ไม่พบรายการ</div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- ราคา + สลิป -->
                        <div class="col-md-5">
                            <div class="fw-bold text-muted small text-uppercase mb-2">
                                <i class="bi bi-cash-stack me-1"></i> ยอดรวม & สลิป
                            </div>
                            <div class="d-flex align-items-center justify-content-between mb-3">
                                <span class="price-big"><?= number_format($row['total_amount'], 2) ?> ฿</span>
                                <?php if (!empty($row['slip_image'])): ?>
                                <div class="slip-thumb-wrap">
                                    <button type="button" class="btn btn-link p-0 border-0"
                                            onclick="showSlipModal('uploads/slips/<?= htmlspecialchars($row['slip_image']) ?>', '<?= $row['order_id'] ?>')">
                                        <img src="uploads/slips/<?= htmlspecialchars($row['slip_image']) ?>" 
                                             alt="สลิป" class="slip-thumb">
                                    </button>
                                    <div class="text-success" style="font-size:.72rem;font-weight:600;margin-top:3px;">
                                        <i class="bi bi-zoom-in me-1"></i>ดูสลิป
                                    </div>
                                </div>
                                <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary border" style="font-size:.75rem;">ไม่มีสลิป</span>
                                <?php endif; ?>
                            </div>

                            <?php if ($is_completed): ?>
                            <!-- Review -->
                            <div class="review-section">
                                <?php if (!empty($row['review_id'])): ?>
                                <div class="d-flex align-items-center justify-content-between">
                                    <div>
                                        <div class="fw-bold text-dark" style="font-size:.88rem;">⭐ ให้คะแนนแล้ว <?= $row['rating'] ?>/5</div>
                                        <?php if (!empty($row['review_comment'])): ?>
                                        <div class="text-muted small mt-1">"<?= htmlspecialchars($row['review_comment']) ?>"</div>
                                        <?php endif; ?>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-3"
                                            onclick="openReviewModal('<?= $row['order_id'] ?>', <?= $row['rating'] ?>, '<?= htmlspecialchars(addslashes($row['review_comment'] ?? '')) ?>')">
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                </div>
                                <?php else: ?>
                                <div class="d-flex align-items-center justify-content-between">
                                    <div class="small fw-semibold text-dark"><i class="bi bi-chat-heart text-danger me-1"></i> รีวิวอาหารด้วยนะ!</div>
                                    <button type="button" class="btn btn-sm btn-warning rounded-pill px-3 fw-bold"
                                            onclick="openReviewModal('<?= $row['order_id'] ?>', 5, '')">
                                        <i class="bi bi-star-fill me-1"></i> ให้คะแนน
                                    </button>
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>

        <?php else: ?>
        <div class="empty-state">
            <div class="empty-icon"><i class="bi bi-receipt-cutoff"></i></div>
            <h5 class="fw-bold text-slate-600" style="color:#475569;">ยังไม่มีออเดอร์</h5>
            <p class="text-muted mb-4">คุณยังไม่เคยสั่งอาหารกับเราเลย ลองเริ่มสั่งเลยดีกว่า!</p>
            <a href="index.php" class="btn btn-danger rounded-pill px-5 py-2 fw-bold shadow-sm">
                🍔 สั่งอาหารเลย
            </a>
        </div>
        <?php endif; ?>
    </div>

    <!-- ===== FOOTER ===== -->
    <footer class="py-3 text-center mt-auto" style="background:#f1f5f9;border-top:1px solid #e2e8f0;">
        <small class="text-muted">&copy; <?= date('Y') ?> TwoFood. All rights reserved.</small>
    </footer>

    <!-- ===== Slip Modal ===== -->
    <div class="modal fade" id="slipModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow-lg">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold" id="slipModalTitle">สลิปการโอนเงิน</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center p-4">
                    <img id="modalSlipImage" src="" class="slip-full-img" alt="สลิปโอนเงิน">
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">ปิด</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ===== Review Modal ===== -->
    <div class="modal fade" id="reviewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow-lg overflow-hidden">
                <form action="save_review.php" method="POST">
                    <div style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:20px 24px;">
                        <h5 class="fw-bold m-0 d-flex align-items-center gap-2">
                            <span class="fs-4">⭐</span> ให้คะแนน & รีวิวอาหาร
                        </h5>
                        <p class="mb-0 small mt-1" style="opacity:.8;">แบ่งปันความประทับใจของคุณ</p>
                    </div>
                    <div class="modal-body p-4 text-center">
                        <input type="hidden" name="order_id" id="review_order_id" value="">
                        <input type="hidden" name="rating" id="review_rating" value="5">
                        <input type="hidden" name="save_review" value="1">
                        <p class="text-muted small mb-2">ออเดอร์ <strong id="modal_order_num" class="text-danger">#</strong></p>
                        <div class="star-rating mb-2 d-flex justify-content-center gap-2" style="font-size:2.4rem;">
                            <i class="bi bi-star-fill text-warning star-btn" data-value="1"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="2"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="3"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="4"></i>
                            <i class="bi bi-star-fill text-warning star-btn" data-value="5"></i>
                        </div>
                        <div id="star_rating_text" class="fw-bold mb-3" style="color:#d97706;">ดีมาก (5 ดาว)</div>
                        <textarea name="comment" id="review_comment" class="form-control rounded-3" rows="3"
                                  placeholder="เขียนรีวิว เช่น อาหารอร่อยมาก สดใหม่ คุ้มค่า..."></textarea>
                    </div>
                    <div class="modal-footer border-0 bg-light p-3 justify-content-between">
                        <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">ยกเลิก</button>
                        <button type="submit" class="btn btn-warning rounded-pill px-5 fw-bold text-dark shadow-sm">
                            <i class="bi bi-send-fill me-1"></i> บันทึกรีวิว
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function showSlipModal(src, id) {
            document.getElementById('modalSlipImage').src = src;
            document.getElementById('slipModalTitle').innerText = 'สลิปโอนเงิน (ออเดอร์ #' + id + ')';
            new bootstrap.Modal(document.getElementById('slipModal')).show();
        }

        const starLabels = { 1:'ควรปรับปรุง (1 ดาว)', 2:'พอใช้ (2 ดาว)', 3:'ปานกลาง (3 ดาว)', 4:'ดี (4 ดาว)', 5:'ดีมาก (5 ดาว)' };

        function setRatingStars(val) {
            document.getElementById('review_rating').value = val;
            document.getElementById('star_rating_text').innerText = starLabels[val] || val + ' ดาว';
            document.querySelectorAll('.star-btn').forEach((s, i) => {
                s.className = i < val ? 'bi bi-star-fill text-warning star-btn' : 'bi bi-star text-muted star-btn';
            });
        }

        function openReviewModal(orderId, rating = 5, comment = '') {
            document.getElementById('review_order_id').value = orderId;
            document.getElementById('modal_order_num').innerText = '#' + orderId;
            document.getElementById('review_comment').value = comment;
            setRatingStars(rating);
            new bootstrap.Modal(document.getElementById('reviewModal')).show();
        }

        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.star-btn').forEach(s => {
                s.addEventListener('click', function() {
                    setRatingStars(parseInt(this.getAttribute('data-value')));
                });
            });

            // Auto-refresh หน้าจอทุก 5 วินาที (หากไม่มี Modal แจ้งเตือนเปิดค้างอยู่)
            setInterval(() => {
                if (!document.getElementById('foodReadyModal')) {
                    window.location.reload();
                }
            }, 5000);
        });
    </script>
    <script src="assets/js/customer-notifications.js"></script>
</body>
</html>