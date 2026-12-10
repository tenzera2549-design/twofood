<?php
/**
 * admin_addons.php - จัดการตัวเลือกเสริม (Add-on) สำหรับเมนูอาหาร
 * TwoFood Admin Module
 */
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once __DIR__ . '/condb.php';
require_once __DIR__ . '/csrf.php';

$success_msg = '';
$error_msg   = '';

// --- จัดการ POST Actions (เพิ่ม / แก้ไข / ลบ / สลับสถานะ) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = trim($_POST['action'] ?? '');

    // 1. เพิ่มตัวเลือกเสริมใหม่
    if ($action === 'create') {
        $name    = trim($_POST['name'] ?? '');
        $price   = floatval($_POST['price'] ?? 0);
        $menu_id = !empty($_POST['menu_id']) ? intval($_POST['menu_id']) : null;
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        if (empty($name)) {
            $error_msg = 'กรุณาระบุชื่อตัวเลือกเสริม';
        } elseif ($price < 0 || $price > 500) {
            $error_msg = 'ราคาต้องอยู่ระหว่าง 0 ถึง 500 บาท';
        } else {
            try {
                $stmt = $conn->prepare("INSERT INTO menu_addons (menu_id, name, price, is_active) VALUES (?, ?, ?, ?)");
                $stmt->execute([$menu_id, $name, $price, $is_active]);
                $success_msg = 'เพิ่มตัวเลือกเสริม "' . htmlspecialchars($name) . '" เรียบร้อยแล้ว';
            } catch (Exception $e) {
                error_log("Create addon error: " . $e->getMessage());
                $error_msg = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล';
            }
        }
    }

    // 2. แก้ไขตัวเลือกเสริม
    elseif ($action === 'update') {
        $id      = intval($_POST['id'] ?? 0);
        $name    = trim($_POST['name'] ?? '');
        $price   = floatval($_POST['price'] ?? 0);
        $menu_id = !empty($_POST['menu_id']) ? intval($_POST['menu_id']) : null;
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        if ($id <= 0 || empty($name)) {
            $error_msg = 'ข้อมูลไม่ครบถ้วนหรือไม่ถูกต้อง';
        } elseif ($price < 0 || $price > 500) {
            $error_msg = 'ราคาต้องอยู่ระหว่าง 0 ถึง 500 บาท';
        } else {
            try {
                $stmt = $conn->prepare("UPDATE menu_addons SET menu_id = ?, name = ?, price = ?, is_active = ? WHERE id = ?");
                $stmt->execute([$menu_id, $name, $price, $is_active, $id]);
                $success_msg = 'อัปเดตตัวเลือกเสริมเรียบร้อยแล้ว';
            } catch (Exception $e) {
                error_log("Update addon error: " . $e->getMessage());
                $error_msg = 'เกิดข้อผิดพลาดในการแก้ไขข้อมูล';
            }
        }
    }

    // 3. สลับสถานะ เปิด/ปิดใช้งาน (Toggle)
    elseif ($action === 'toggle_active') {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            try {
                $stmt = $conn->prepare("UPDATE menu_addons SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE id = ?");
                $stmt->execute([$id]);
                $success_msg = 'เปลี่ยนสถานะการใช้งานเรียบร้อยแล้ว';
            } catch (Exception $e) {
                $error_msg = 'เกิดข้อผิดพลาดในการเปลี่ยนสถานะ';
            }
        }
    }

    // 4. ลบตัวเลือกเสริม
    elseif ($action === 'delete') {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            try {
                $stmt = $conn->prepare("DELETE FROM menu_addons WHERE id = ?");
                $stmt->execute([$id]);
                $success_msg = 'ลบตัวเลือกเสริมเรียบร้อยแล้ว';
            } catch (Exception $e) {
                $error_msg = 'เกิดข้อผิดพลาดในการลบข้อมูล';
            }
        }
    }
}

// --- ดึงรายชื่ออาหารสำหรับตัวเลือกเมนู ---
$foods = [];
try {
    $stmt_f = $conn->query("SELECT food_id, food_name, price FROM foods ORDER BY food_name ASC");
    $foods = $stmt_f->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// --- ดึงรายการตัวเลือกเสริมทั้งหมด ---
$addons = [];
try {
    $stmt_a = $conn->query("
        SELECT a.*, f.food_name 
        FROM menu_addons a
        LEFT JOIN foods f ON a.menu_id = f.food_id
        ORDER BY a.menu_id ASC NULLS FIRST, a.price ASC, a.name ASC
    ");
    $addons = $stmt_a->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>จัดการตัวเลือกเสริม (Add-ons) - TwoFood Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body {
            font-family: 'Prompt', sans-serif;
            background-color: #f8fafc;
            color: #1e1b4b;
        }
        .adm-navbar {
            background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 45%, #7c3aed 100%);
            padding: 14px 24px;
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 4px 20px rgba(76, 29, 149, 0.25);
        }
        .adm-brand {
            font-family: 'Kanit', sans-serif;
            font-size: 1.45rem;
            font-weight: 800;
            color: #ffffff;
            text-decoration: none;
        }
        .addon-card {
            background: #ffffff;
            border-radius: 18px;
            border: 1.5px solid #ede9fe;
            box-shadow: 0 4px 15px rgba(0,0,0,0.03);
            padding: 24px;
            margin-bottom: 24px;
        }
        .btn-purple {
            background: linear-gradient(135deg, #7c3aed, #6d28d9);
            color: #ffffff;
            border: none;
            font-weight: 700;
            border-radius: 999px;
            padding: 8px 20px;
        }
        .btn-purple:hover {
            background: linear-gradient(135deg, #6d28d9, #5b21b6);
            color: #ffffff;
        }
        .table-custom {
            vertical-align: middle;
        }
        .table-custom th {
            background: #f1f5f9;
            color: #475569;
            font-weight: 700;
            font-size: 0.88rem;
            border: none;
            padding: 12px 16px;
        }
        .table-custom td {
            padding: 12px 16px;
            border-bottom: 1px solid #f1f5f9;
        }
        .scope-badge {
            font-size: 0.78rem;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 999px;
        }
        .scope-global {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fbbf24;
        }
        .scope-specific {
            background: #ede9fe;
            color: #6b21a8;
            border: 1px solid #c4b5fd;
        }
    </style>
</head>
<body>

    <!-- Top Navbar -->
    <header class="adm-navbar">
        <a href="admin_foods.php" class="adm-brand">
            🍱 TwoFood <span style="font-size:0.8rem; background:#f59e0b; color:#1e1b4b; padding:3px 10px; border-radius:999px;">จัดการตัวเลือกเสริม (Add-on)</span>
        </a>
        <div class="d-flex align-items-center gap-2">
            <a href="admin_foods.php" class="btn btn-sm btn-outline-light rounded-pill px-3 fw-bold">
                <i class="bi bi-arrow-left me-1"></i> กลับหน้าจัดการเมนู
            </a>
            <a href="admin_dashboard.php" class="btn btn-sm btn-outline-light rounded-pill px-3 fw-bold">
                แดชบอร์ด
            </a>
        </div>
    </header>

    <div class="container my-4" style="max-width: 1050px;">
        <?php if ($success_msg): ?>
            <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm" role="alert">
                <i class="bi bi-check-circle-fill me-2"></i> <?= htmlspecialchars($success_msg) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($error_msg): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($error_msg) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <div class="row g-4">
            <!-- ฟอร์มเพิ่มตัวเลือกเสริม (ด้านซ้าย) -->
            <div class="col-lg-4">
                <div class="addon-card">
                    <h5 class="fw-bold mb-3 text-dark d-flex align-items-center gap-2">
                        <i class="bi bi-plus-circle-fill text-primary"></i> เพิ่มตัวเลือกเสริมใหม่
                    </h5>
                    <form method="POST" action="admin_addons.php">
                        <?= csrf_field(); ?>
                        <input type="hidden" name="action" value="create">

                        <div class="mb-3">
                            <label class="form-label fw-bold small text-muted">ชื่อตัวเลือกเสริม *</label>
                            <input type="text" name="name" class="form-control rounded-3" placeholder="เช่น เพิ่มข้าว, ไข่ดาว, พิเศษ" required maxlength="100">
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small text-muted">ราคาบวกเพิ่ม (บาท) *</label>
                            <div class="input-group">
                                <input type="number" step="0.25" min="0" max="500" name="price" class="form-control rounded-start-3" placeholder="เช่น 5 หรือ 10" required>
                                <span class="input-group-text rounded-end-3">฿</span>
                            </div>
                            <small class="text-muted" style="font-size:0.75rem;">(ระบุ 0 ได้ หากไม่มีค่าใช้จ่ายเพิ่ม)</small>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small text-muted">การผูกกับเมนูอาหาร</label>
                            <select name="menu_id" class="form-select rounded-3">
                                <option value="">🌐 ใช้ได้กับทุกเมนูอาหาร (Global)</option>
                                <optgroup label="ผูกเฉพาะเมนู:">
                                    <?php foreach ($foods as $f): ?>
                                        <option value="<?= $f['food_id'] ?>"><?= htmlspecialchars($f['food_name']) ?> (<?= number_format($f['price'], 2) ?> ฿)</option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                        </div>

                        <div class="form-check form-switch mb-4">
                            <input class="form-check-input" type="checkbox" name="is_active" id="createActive" value="1" checked>
                            <label class="form-check-label fw-bold small" for="createActive">เปิดใช้งานทันที</label>
                        </div>

                        <button type="submit" class="btn btn-purple w-100 py-2">
                            <i class="bi bi-save me-1"></i> บันทึกตัวเลือกเสริม
                        </button>
                    </form>
                </div>
            </div>

            <!-- ตารางแสดงรายการตัวเลือกเสริม (ด้านขวา) -->
            <div class="col-lg-8">
                <div class="addon-card p-0 overflow-hidden">
                    <div class="p-3 border-bottom d-flex align-items-center justify-content-between bg-light">
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-list-check me-1 text-primary"></i> รายการตัวเลือกเสริมทั้งหมด (<?= count($addons) ?>)
                        </h6>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-custom table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>ชื่อตัวเลือกเสริม</th>
                                    <th>ราคาบวกเพิ่ม</th>
                                    <th>เมนูที่ผูก</th>
                                    <th>สถานะ</th>
                                    <th class="text-end">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($addons)): ?>
                                    <tr>
                                        <td colspan="5" class="text-center py-5 text-muted">
                                            <i class="bi bi-inbox fs-2 d-block mb-2 text-secondary"></i>
                                            ยังไม่มีตัวเลือกเสริมในระบบ
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($addons as $ad): ?>
                                        <tr>
                                            <td class="fw-bold text-dark">
                                                <?= htmlspecialchars($ad['name']) ?>
                                            </td>
                                            <td class="fw-bold text-success font-monospace">
                                                +<?= number_format($ad['price'], 2) ?> ฿
                                            </td>
                                            <td>
                                                <?php if (empty($ad['menu_id'])): ?>
                                                    <span class="scope-badge scope-global">🌐 ทุกเมนูอาหาร</span>
                                                <?php else: ?>
                                                    <span class="scope-badge scope-specific">
                                                        <i class="bi bi-tag-fill me-1"></i><?= htmlspecialchars($ad['food_name'] ?? 'เมนู #' . $ad['menu_id']) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <form method="POST" action="admin_addons.php" style="display:inline;">
                                                    <?= csrf_field(); ?>
                                                    <input type="hidden" name="action" value="toggle_active">
                                                    <input type="hidden" name="id" value="<?= $ad['id'] ?>">
                                                    <button type="submit" class="btn btn-sm rounded-pill px-2 py-1 <?= $ad['is_active'] ? 'btn-success' : 'btn-secondary' ?>" style="font-size:0.75rem;" title="คลิกเพื่อสลับเปิด/ปิด">
                                                        <?= $ad['is_active'] ? 'เปิดใช้งาน' : 'ปิดอยู่' ?>
                                                    </button>
                                                </form>
                                            </td>
                                            <td class="text-end">
                                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-2 py-1 me-1" 
                                                        onclick="openEditModal(<?= htmlspecialchars(json_encode($ad)) ?>)">
                                                    <i class="bi bi-pencil-square"></i>
                                                </button>
                                                <form method="POST" action="admin_addons.php" style="display:inline;" onsubmit="return confirm('ยืนยันลบตัวเลือกเสริมนี้?');">
                                                    <?= csrf_field(); ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= $ad['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-2 py-1">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal แก้ไขตัวเลือกเสริม -->
    <div class="modal fade" id="editAddonModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 border-0 shadow-lg">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold text-dark">
                        <i class="bi bi-pencil-square text-primary me-1"></i> แก้ไขตัวเลือกเสริม
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="admin_addons.php">
                    <?= csrf_field(); ?>
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" id="editId">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-muted">ชื่อตัวเลือกเสริม *</label>
                            <input type="text" name="name" id="editName" class="form-control rounded-3" required maxlength="100">
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-muted">ราคาบวกเพิ่ม (บาท) *</label>
                            <div class="input-group">
                                <input type="number" step="0.25" min="0" max="500" name="price" id="editPrice" class="form-control rounded-start-3" required>
                                <span class="input-group-text rounded-end-3">฿</span>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-muted">การผูกกับเมนูอาหาร</label>
                            <select name="menu_id" id="editMenuId" class="form-select rounded-3">
                                <option value="">🌐 ใช้ได้กับทุกเมนูอาหาร (Global)</option>
                                <optgroup label="ผูกเฉพาะเมนู:">
                                    <?php foreach ($foods as $f): ?>
                                        <option value="<?= $f['food_id'] ?>"><?= htmlspecialchars($f['food_name']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            </select>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="is_active" id="editActive" value="1">
                            <label class="form-check-label fw-bold small" for="editActive">เปิดใช้งาน</label>
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">ยกเลิก</button>
                        <button type="submit" class="btn btn-purple px-4">บันทึกการแก้ไข</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function openEditModal(ad) {
            document.getElementById('editId').value = ad.id;
            document.getElementById('editName').value = ad.name;
            document.getElementById('editPrice').value = parseFloat(ad.price);
            document.getElementById('editMenuId').value = ad.menu_id ? ad.menu_id : '';
            document.getElementById('editActive').checked = (parseInt(ad.is_active, 10) === 1);
            new bootstrap.Modal(document.getElementById('editAddonModal')).show();
        }
    </script>
</body>
</html>

