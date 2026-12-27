<?php
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once __DIR__ . '/condb.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/store_status.php';

const TWOFOOD_DEFAULT_LIVE_URL = 'https://twofood-1.onrender.com/index.php';

function resolve_live_site_url(PDO $conn): string {
    // 1. ตรวจสอบค่าที่แอดมินบันทึกไว้ใน store_settings
    try {
        ensure_store_settings_table($conn);
        $stmt = $conn->prepare("SELECT setting_value FROM store_settings WHERE setting_key = 'store_qr_url' LIMIT 1");
        $stmt->execute();
        $saved = trim((string)$stmt->fetchColumn());
        if ($saved !== '' && filter_var($saved, FILTER_VALIDATE_URL) && !preg_match('/localhost|127\.0\.0\.1|::1/i', $saved)) {
            return $saved;
        }
    } catch (Exception $e) {}

    // 2. ตรวจสอบ ENV APP_URL / PUBLIC_SITE_URL
    $envUrl = trim((string)($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ($_ENV['PUBLIC_SITE_URL'] ?? getenv('PUBLIC_SITE_URL') ?: '')));
    if ($envUrl !== '' && filter_var($envUrl, FILTER_VALIDATE_URL) && !preg_match('/localhost|127\.0\.0\.1|::1/i', $envUrl)) {
        return rtrim($envUrl, '/') . (str_ends_with($envUrl, 'index.php') ? '' : '/index.php');
    }

    // 3. ตรวจสอบ Host ปัจจุบัน (หากไม่ใช่ localhost)
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($host !== '' && !preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/i', $host)) {
        return 'https://' . $host . '/index.php';
    }

    // 4. Fallback เป็น URL จริงที่ Deploy บน Render
    return TWOFOOD_DEFAULT_LIVE_URL;
}

$flash_msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = trim((string)($_POST['action'] ?? ''));
    if ($action === 'save_url') {
        $newUrl = trim((string)($_POST['qr_url'] ?? ''));
        if ($newUrl === '' || !filter_var($newUrl, FILTER_VALIDATE_URL) || preg_match('/localhost|127\.0\.0\.1|::1/i', $newUrl)) {
            $flash_msg = '<div class="alert alert-danger rounded-4 border-0 shadow-sm"><i class="bi bi-exclamation-triangle-fill me-2"></i>กรุณาระบุ URL เว็บไซต์จริงที่ถูกต้อง (ห้ามใช้ localhost)</div>';
        } else {
            ensure_store_settings_table($conn);
            $uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
            $conn->prepare("
                INSERT INTO store_settings (setting_key, setting_value, updated_at, updated_by)
                VALUES ('store_qr_url', ?, CURRENT_TIMESTAMP, ?)
                ON CONFLICT (setting_key)
                DO UPDATE SET setting_value = EXCLUDED.setting_value,
                              updated_at = CURRENT_TIMESTAMP,
                              updated_by = EXCLUDED.updated_by
            ")->execute([$newUrl, $uid]);
            $flash_msg = '<div class="alert alert-success rounded-4 border-0 shadow-sm"><i class="bi bi-check-circle-fill me-2"></i>อัปเดต URL และสร้าง QR Code ถาวรเรียบร้อยแล้ว</div>';
        }
    } elseif ($action === 'reset_url') {
        ensure_store_settings_table($conn);
        $conn->prepare("DELETE FROM store_settings WHERE setting_key = 'store_qr_url'")->execute();
        $flash_msg = '<div class="alert alert-success rounded-4 border-0 shadow-sm"><i class="bi bi-arrow-counterclockwise me-2"></i>คืนค่า URL หลักของเว็บไซต์เรียบร้อยแล้ว</div>';
    }
}

$qr_target_url = resolve_live_site_url($conn);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สร้าง QR Code - TwoFood Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body {
            font-family: 'Prompt', sans-serif;
            background: #f5f3ff;
            color: #1e1b4b;
            margin: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .adm-d-navbar {
            background: linear-gradient(135deg, #6C2BD9 0%, #7C3AED 100%);
            box-shadow: 0 4px 20px rgba(108,43,217,0.2);
            position: sticky; top: 0; z-index: 1000;
            padding: 0 24px; height: 68px;
            display: flex; align-items: center; justify-content: space-between;
        }
        .adm-d-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #fff; font-weight: 800; font-size: 1.35rem; }
        .adm-d-brand:hover { color: #fff; }
        .adm-d-brand-badge { background: rgba(255,255,255,0.2); color: #FCD34D; font-size: 0.78rem; padding: 3px 10px; border-radius: 8px; font-weight: 700; }
        .adm-d-layout { display: flex; flex: 1; min-height: calc(100vh - 68px); }
        .adm-d-sidebar {
            width: 260px; background: #fff; border-right: 1px solid #EDE9FE;
            padding: 22px 16px; flex-shrink: 0;
        }
        .adm-d-sidebar-menu { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
        .adm-d-menu-item a {
            display: flex; align-items: center; gap: 12px; padding: 11px 15px; border-radius: 14px;
            text-decoration: none; color: #64748B; font-size: 0.94rem; font-weight: 500; transition: all 0.2s;
        }
        .adm-d-menu-item a i { font-size: 1.15rem; width: 22px; text-align: center; color: #94A3B8; }
        .adm-d-menu-item a:hover { background: #F5F3FF; color: #7C3AED; }
        .adm-d-menu-item a:hover i { color: #7C3AED; }
        .adm-d-menu-item.active a { background: #F3E8FF; color: #7C3AED; font-weight: 700; }
        .adm-d-menu-item.active a i { color: #7C3AED; }
        .adm-d-main { flex: 1; padding: 28px; min-width: 0; }
        @media (max-width: 991px) {
            .adm-d-sidebar { display: none; }
            .adm-d-main { padding: 16px 14px 40px; }
        }

        /* Poster Card */
        .qr-poster-card {
            background: #ffffff;
            border-radius: 28px;
            border: 2px solid #ede9fe;
            box-shadow: 0 18px 45px rgba(109, 40, 217, 0.12);
            overflow: hidden;
            max-width: 460px;
            margin: 0 auto;
        }
        .qr-poster-head {
            background: linear-gradient(135deg, #6d28d9 0%, #7c3aed 100%);
            color: #ffffff;
            padding: 24px 20px 20px;
            text-align: center;
        }
        .qr-logo-pill {
            display: inline-flex; align-items: center; gap: 8px;
            background: rgba(255,255,255,0.16);
            border: 1px solid rgba(255,255,255,0.28);
            padding: 6px 16px; border-radius: 999px;
            font-family: 'Kanit', sans-serif; font-weight: 800; font-size: 1.25rem;
            margin-bottom: 8px;
        }
        .qr-poster-body {
            padding: 24px 22px;
            text-align: center;
            background: #ffffff;
        }
        .qr-canvas-frame {
            display: inline-flex; align-items: center; justify-content: center;
            padding: 14px;
            background: #ffffff;
            border-radius: 22px;
            border: 2px solid #ede9fe;
            box-shadow: 0 8px 24px rgba(109, 40, 217, 0.08);
            margin-bottom: 16px;
        }
        #qrPreviewCanvas {
            width: 280px; height: 280px;
            max-width: 100%; height: auto;
            display: block;
        }
        .qr-url-chip {
            background: #f5f3ff;
            border: 1px solid #ddd6fe;
            border-radius: 12px;
            padding: 10px 14px;
            font-size: 0.85rem;
            font-weight: 600;
            color: #5b21b6;
            word-break: break-all;
        }

        /* Print A4 Styles */
        @page { size: A4 portrait; margin: 12mm; }
        @media print {
            body { background: #ffffff !important; }
            .no-print, .adm-d-navbar, .adm-d-sidebar { display: none !important; }
            .adm-d-layout, .adm-d-main { display: block !important; padding: 0 !important; margin: 0 !important; }
            .qr-poster-card {
                max-width: 100% !important;
                width: 165mm !important;
                margin: 12mm auto !important;
                box-shadow: none !important;
                border: 2px solid #7c3aed !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .qr-poster-head {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            #qrPreviewCanvas { width: 105mm !important; height: 105mm !important; }
        }
    </style>
</head>
<body>

    <header class="adm-d-navbar no-print">
        <a href="admin_dashboard.php" class="adm-d-brand">
            <span>🍔</span>
            <span>TwoFood</span>
            <span class="adm-d-brand-badge">Admin</span>
        </a>
        <div class="d-flex align-items-center gap-2">
            <a href="admin_dashboard.php" class="btn btn-sm btn-outline-light rounded-pill px-3 fw-semibold">
                <i class="bi bi-arrow-left me-1"></i> กลับแดชบอร์ด
            </a>
            <a href="logout.php" class="btn btn-sm btn-warning rounded-pill px-3 fw-bold text-dark">
                <i class="bi bi-box-arrow-right me-1"></i> ออกจากระบบ
            </a>
        </div>
    </header>

    <div class="adm-d-layout">
        <aside class="adm-d-sidebar no-print">
            <ul class="adm-d-sidebar-menu">
                <li class="adm-d-menu-item"><a href="admin_dashboard.php"><i class="bi bi-grid-fill"></i><span>หน้าหลัก (ภาพรวม)</span></a></li>
                <li class="adm-d-menu-item"><a href="index.php" target="_blank"><i class="bi bi-shop-window"></i><span>ไปดูหน้าร้าน</span></a></li>
                <li class="adm-d-menu-item"><a href="admin_foods.php"><i class="bi bi-shop"></i><span>จัดการเมนูอาหาร</span></a></li>
                <li class="adm-d-menu-item"><a href="admin_combo.php"><i class="bi bi-gift-fill"></i><span>จัดเซ็ตสุดคุ้ม</span></a></li>
                <li class="adm-d-menu-item"><a href="admin_orders.php" target="_blank"><i class="bi bi-receipt-cutoff"></i><span>ระบบออเดอร์แม่ค้า</span></a></li>
                <li class="adm-d-menu-item"><a href="admin_inbox.php?mode=admin"><i class="bi bi-chat-dots-fill"></i><span>กล่องข้อความลูกค้า</span></a></li>
                <li class="adm-d-menu-item"><a href="admin_students.php"><i class="bi bi-people-fill"></i><span>จัดการผู้ใช้</span></a></li>
                <li class="adm-d-menu-item"><a href="admin_finance.php"><i class="bi bi-bar-chart-line-fill"></i><span>รายงานและสถิติ</span></a></li>
                <li class="adm-d-menu-item active"><a href="admin_qrcode.php"><i class="bi bi-qr-code-scan"></i><span>สร้าง QR Code</span></a></li>
            </ul>
        </aside>

        <main class="adm-d-main">
            <div class="container" style="max-width: 980px;">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4 no-print">
                    <div>
                        <h3 class="fw-bold m-0" style="color:#4c1d95;"><i class="bi bi-qr-code-scan me-2"></i>สร้าง QR Code ร้าน TwoFood</h3>
                        <p class="text-muted small m-0">QR Code ถาวรสำหรับติดหน้าร้านและสื่อประชาสัมพันธ์ สแกนเข้าเว็บไซต์โดยตรง</p>
                    </div>
                </div>

                <div class="no-print"><?= $flash_msg; ?></div>

                <div class="row g-4 align-items-start">
                    <!-- Left: Printable Poster & QR Code -->
                    <div class="col-12 col-lg-6">
                        <div class="qr-poster-card">
                            <div class="qr-poster-head">
                                <div class="qr-logo-pill">
                                    <span>🍔</span>
                                    <span>Two<span style="color:#facc15;">Food</span></span>
                                </div>
                                <h4 class="fw-bold mb-1" style="font-size:1.35rem;">สแกนเพื่อสั่งอาหาร</h4>
                                <div class="small" style="opacity:0.9;">เปิดกล้องมือถือสแกน เพื่อสั่งอาหารออนไลน์ได้ทันที</div>
                            </div>
                            <div class="qr-poster-body">
                                <div class="qr-canvas-frame">
                                    <canvas id="qrPreviewCanvas" width="1200" height="1200"></canvas>
                                </div>
                                <div class="qr-url-chip" id="qrDisplayUrl"><?= htmlspecialchars($qr_target_url); ?></div>
                                <div class="text-muted small mt-2">
                                    <i class="bi bi-phone me-1 text-purple"></i>รองรับกล้องมือถือ iPhone และ Android
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Right: Controls -->
                    <div class="col-12 col-lg-6 no-print">
                        <div class="card border-0 rounded-4 shadow-sm p-4 mb-3" style="border:1.5px solid #ede9fe !important;">
                            <h5 class="fw-bold mb-3" style="color:#4c1d95;"><i class="bi bi-tools me-2"></i>จัดการและดาวน์โหลด</h5>

                            <div class="d-grid gap-2 mb-4">
                                <button type="button" class="btn py-3 rounded-pill fw-bold text-white shadow-sm" style="background:linear-gradient(135deg,#7c3aed,#6d28d9);" onclick="downloadQrPosterPng()">
                                    <i class="bi bi-download me-2"></i> ดาวน์โหลด QR Code (PNG ความละเอียดสูง)
                                </button>
                                <button type="button" class="btn btn-outline-primary py-2.5 rounded-pill fw-bold" onclick="window.print()">
                                    <i class="bi bi-printer-fill me-2"></i> พิมพ์ QR Code (ขนาด A4)
                                </button>
                                <button type="button" class="btn btn-light border py-2.5 rounded-pill fw-bold text-dark" id="copyUrlBtn" onclick="copyQrUrl()">
                                    <i class="bi bi-clipboard-check me-2 text-primary"></i> คัดลอก URL เว็บไซต์
                                </button>
                            </div>

                            <hr class="my-3" style="border-color:#ede9fe;">

                            <form method="POST" action="admin_qrcode.php">
                                <?= csrf_field(); ?>
                                <input type="hidden" name="action" value="save_url">
                                <label class="form-label fw-bold small" style="color:#4c1d95;">
                                    <i class="bi bi-link-45deg me-1"></i> URL เป้าหมายของ QR Code (เว็บที่ Deploy จริง)
                                </label>
                                <input type="url" name="qr_url" id="qrUrlInput" class="form-control rounded-3 mb-2" value="<?= htmlspecialchars($qr_target_url); ?>" required placeholder="https://twofood-1.onrender.com/index.php">
                                <div class="d-flex gap-2 flex-wrap">
                                    <button type="submit" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" style="background:#7c3aed;border:none;">
                                        <i class="bi bi-arrow-repeat me-1"></i> สร้าง QR Code ใหม่
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-semibold" onclick="previewQrFromInput()">
                                        <i class="bi bi-eye me-1"></i> ดูตัวอย่าง
                                    </button>
                                </div>
                            </form>

                            <?php if ($qr_target_url !== TWOFOOD_DEFAULT_LIVE_URL): ?>
                            <form method="POST" action="admin_qrcode.php" class="mt-2">
                                <?= csrf_field(); ?>
                                <input type="hidden" name="action" value="reset_url">
                                <button type="submit" class="btn btn-link btn-sm text-muted p-0 text-decoration-none">
                                    <i class="bi bi-arrow-counterclockwise me-1"></i> คืนค่า URL หลัก (<?= htmlspecialchars(TWOFOOD_DEFAULT_LIVE_URL); ?>)
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>

                        <div class="alert alert-light border rounded-4 small text-muted mb-0" style="border-color:#ede9fe !important;">
                            <div class="fw-bold text-dark mb-1"><i class="bi bi-shield-check text-success me-1"></i> คุณภาพและความคงทนของ QR Code</div>
                            <ul class="mb-0 ps-3">
                                <li>ใช้ระดับการแก้ไขข้อผิดพลาดสูงสุด (<strong>Error Correction Level H - 30%</strong>) จึงวางโลโก้ TwoFood ตรงกลางได้อย่างปลอดภัยและสแกนติดง่าย</li>
                                <li>QR Code เป็นแบบถาวรจาก URL เว็บไซต์จริง ไม่เปลี่ยนค่าทุกครั้งที่เปิดหน้านี้</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js"></script>
    <script>
        const DEFAULT_QR_URL = <?= json_encode($qr_target_url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;

        function roundRectPath(ctx, x, y, w, h, r) {
            ctx.beginPath();
            ctx.moveTo(x + r, y);
            ctx.arcTo(x + w, y, x + w, y + h, r);
            ctx.arcTo(x + w, y + h, x, y + h, r);
            ctx.arcTo(x, y + h, x, y, r);
            ctx.arcTo(x, y, x + w, y, r);
            ctx.closePath();
        }

        function renderQrToCanvas(targetUrl) {
            const canvas = document.getElementById('qrPreviewCanvas');
            if (!canvas || typeof qrcode !== 'function') return;

            const qr = qrcode(0, 'H');
            qr.addData(targetUrl, 'Byte');
            qr.make();

            const count = qr.getModuleCount();
            const size  = 1200;
            const quiet = 64;
            const cell  = (size - quiet * 2) / count;

            canvas.width = size;
            canvas.height = size;
            const ctx = canvas.getContext('2d');

            // พื้นหลังขาวล้วนเพื่อความคมชัดสูงสุดในการสแกน
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, size, size);

            // วาดโมดูล QR สีม่วงเข้ม TwoFood (contrast สูง)
            ctx.fillStyle = '#2e1065';
            for (let r = 0; r < count; r++) {
                for (let c = 0; c < count; c++) {
                    if (qr.isDark(r, c)) {
                        const x = Math.floor(quiet + c * cell);
                        const y = Math.floor(quiet + r * cell);
                        const w = Math.ceil(cell);
                        ctx.fillRect(x, y, w, w);
                    }
                }
            }

            // วาดโลโก้ TwoFood ตรงกลาง (ขนาด ~17% เพื่อรักษาความสามารถในการสแกนระดับ H)
            const boxSize = Math.round(size * 0.19);
            const bx = Math.round((size - boxSize) / 2);
            const by = Math.round((size - boxSize) / 2);

            ctx.fillStyle = '#ffffff';
            roundRectPath(ctx, bx - 14, by - 14, boxSize + 28, boxSize + 28, 34);
            ctx.fill();

            const grad = ctx.createLinearGradient(bx, by, bx + boxSize, by + boxSize);
            grad.addColorStop(0, '#6d28d9');
            grad.addColorStop(1, '#7c3aed');
            ctx.fillStyle = grad;
            roundRectPath(ctx, bx, by, boxSize, boxSize, 26);
            ctx.fill();

            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.font = 'bold 84px "Segoe UI Emoji", "Apple Color Emoji", sans-serif';
            ctx.fillStyle = '#ffffff';
            ctx.fillText('🍔', size / 2, by + boxSize * 0.42);

            ctx.font = '800 34px Prompt, Arial, sans-serif';
            ctx.fillStyle = '#facc15';
            ctx.fillText('TwoFood', size / 2, by + boxSize * 0.78);
        }

        function previewQrFromInput() {
            const input = document.getElementById('qrUrlInput');
            const url = (input ? input.value.trim() : '') || DEFAULT_QR_URL;
            document.getElementById('qrDisplayUrl').textContent = url;
            renderQrToCanvas(url);
        }

        function downloadQrPosterPng() {
            const qrCanvas = document.getElementById('qrPreviewCanvas');
            if (!qrCanvas) return;

            // สร้างไฟล์ PNG ความละเอียดสูง 1400x1750 พร้อมหัว TwoFood และข้อความ "สแกนเพื่อสั่งอาหาร"
            const poster = document.createElement('canvas');
            poster.width = 1400;
            poster.height = 1750;
            const ctx = poster.getContext('2d');

            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, poster.width, poster.height);

            const headGrad = ctx.createLinearGradient(0, 0, poster.width, 320);
            headGrad.addColorStop(0, '#6d28d9');
            headGrad.addColorStop(1, '#7c3aed');
            ctx.fillStyle = headGrad;
            ctx.fillRect(0, 0, poster.width, 320);

            ctx.textAlign = 'center';
            ctx.fillStyle = '#facc15';
            ctx.font = '800 68px Prompt, Arial, sans-serif';
            ctx.fillText('🍔 TwoFood', poster.width / 2, 125);

            ctx.fillStyle = '#ffffff';
            ctx.font = '800 58px Prompt, Arial, sans-serif';
            ctx.fillText('สแกนเพื่อสั่งอาหาร', poster.width / 2, 235);

            ctx.drawImage(qrCanvas, 160, 380, 1080, 1080);

            ctx.fillStyle = '#5b21b6';
            ctx.font = '700 32px Prompt, Arial, sans-serif';
            const displayUrl = document.getElementById('qrDisplayUrl').textContent || DEFAULT_QR_URL;
            ctx.fillText(displayUrl, poster.width / 2, 1570);

            ctx.fillStyle = '#64748b';
            ctx.font = '500 26px Prompt, Arial, sans-serif';
            ctx.fillText('เปิดกล้องโทรศัพท์มือถือเพื่อสแกนเข้าเว็บไซต์', poster.width / 2, 1640);

            const link = document.createElement('a');
            link.download = 'TwoFood-QRCode.png';
            link.href = poster.toDataURL('image/png');
            link.click();
        }

        function copyQrUrl() {
            const url = document.getElementById('qrDisplayUrl').textContent || DEFAULT_QR_URL;
            navigator.clipboard.writeText(url).then(() => {
                const btn = document.getElementById('copyUrlBtn');
                if (btn) {
                    const orig = btn.innerHTML;
                    btn.innerHTML = '<i class="bi bi-check-circle-fill me-2 text-success"></i> คัดลอก URL แล้ว!';
                    setTimeout(() => { btn.innerHTML = orig; }, 2000);
                }
            }).catch(() => {
                prompt('คัดลอก URL นี้:', url);
            });
        }

        document.addEventListener('DOMContentLoaded', () => {
            renderQrToCanvas(DEFAULT_QR_URL);
        });
    </script>
</body>
</html>
