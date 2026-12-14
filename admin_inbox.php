<?php
require_once __DIR__ . '/auth_check.php';
$inbox_mode = (($_GET['mode'] ?? '') === 'admin') ? 'admin' : 'kitchen';
if ($inbox_mode === 'admin') {
    require_admin();
} else {
    require_kitchen_or_admin();
}
require_once 'condb.php';
require_once 'csrf.php';
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token()) ?>">
    <title>💬 กล่องข้อความลูกค้า - TwoFood Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/chat.css">
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Prompt', sans-serif;
            background-color: #f8fafc;
            color: #1e1b4b;
            margin: 0; padding: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        /* Top Navbar */
        .adm-navbar {
            background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 45%, #7c3aed 100%);
            padding: 12px 24px;
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 4px 20px rgba(76, 29, 149, 0.25);
            position: sticky;
            top: 0;
            z-index: 1030;
        }
        .adm-brand {
            font-family: 'Kanit', sans-serif;
            font-size: 1.45rem;
            font-weight: 800;
            color: #ffffff;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .adm-brand-badge {
            background: #f59e0b;
            color: #1e1b4b;
            font-size: 0.75rem;
            font-weight: 800;
            padding: 3px 10px;
            border-radius: 999px;
            font-family: 'Prompt', sans-serif;
        }

        /* Main Container */
        .inbox-wrapper {
            max-width: 900px;
            width: 100%;
            margin: 24px auto;
            padding: 0 16px;
            flex: 1;
        }

        /* Header Card */
        .inbox-header-card {
            background: #ffffff;
            border-radius: 20px;
            padding: 20px 24px;
            border: 1.5px solid #ede9fe;
            box-shadow: 0 4px 20px rgba(109, 40, 217, 0.05);
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 14px;
        }
        .inbox-header-title {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .inbox-header-icon {
            width: 48px;
            height: 48px;
            border-radius: 16px;
            background: linear-gradient(135deg, #7c3aed, #a855f7);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            box-shadow: 0 4px 14px rgba(124, 58, 237, 0.25);
        }
        .inbox-header-title h4 {
            margin: 0;
            font-weight: 800;
            font-size: 1.25rem;
            color: #1e1b4b;
        }
        .inbox-header-title p {
            margin: 2px 0 0;
            font-size: 0.82rem;
            color: #64748b;
        }

        /* Search input */
        .inbox-search-box {
            position: relative;
            width: 100%;
            max-width: 320px;
        }
        .inbox-search-box input {
            width: 100%;
            border-radius: 999px;
            border: 1.5px solid #e2e8f0;
            padding: 8px 16px 8px 38px;
            font-size: 0.88rem;
            outline: none;
            transition: all 0.2s ease;
            background: #f8fafc;
        }
        .inbox-search-box input:focus {
            border-color: #7c3aed;
            background: #ffffff;
            box-shadow: 0 0 0 3px rgba(124, 58, 237, 0.12);
        }
        .inbox-search-box i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
        }

        /* Inbox list items */
        .inbox-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .inbox-item-card {
            background: #ffffff;
            border-radius: 18px;
            padding: 16px 20px;
            border: 1.5px solid #ede9fe;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.03);
            display: flex;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
            transition: all 0.2s ease;
            text-decoration: none;
            color: inherit;
        }
        .inbox-item-card:hover {
            transform: translateY(-2px);
            border-color: #c4b5fd;
            box-shadow: 0 8px 24px rgba(124, 58, 237, 0.1);
            background: #faf8ff;
        }
        .inbox-item-card.has-unread {
            background: #fdf4ff;
            border-color: #f0abfc;
        }

        .inbox-user-info {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
            flex: 1;
        }
        .inbox-avatar {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            background: linear-gradient(135deg, #7c3aed, #ec4899);
            color: #ffffff;
            font-weight: 800;
            font-size: 1.15rem;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            box-shadow: 0 3px 10px rgba(124, 58, 237, 0.2);
            overflow: hidden;
        }
        .inbox-avatar img {
            width: 100%; height: 100%; object-fit: cover;
        }

        .inbox-text-wrap {
            min-width: 0;
            flex: 1;
        }
        .inbox-cust-name {
            font-weight: 700;
            font-size: 0.98rem;
            color: #1e1b4b;
            margin-bottom: 2px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .inbox-cust-phone {
            font-size: 0.75rem;
            color: #94a3b8;
            font-weight: 500;
        }
        .inbox-msg-preview {
            font-size: 0.85rem;
            color: #64748b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 420px;
        }
        .inbox-item-card.has-unread .inbox-msg-preview {
            color: #1e1b4b;
            font-weight: 600;
        }

        .inbox-meta-wrap {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 6px;
            flex-shrink: 0;
            margin-left: 12px;
        }
        .inbox-time {
            font-size: 0.75rem;
            color: #94a3b8;
            font-weight: 500;
        }
        .inbox-unread-count {
            background: #ef4444;
            color: #ffffff;
            font-size: 0.72rem;
            font-weight: 800;
            padding: 2px 8px;
            border-radius: 999px;
            box-shadow: 0 2px 6px rgba(239, 68, 68, 0.35);
        }

        /* Empty state */
        .inbox-empty {
            background: #ffffff;
            border-radius: 20px;
            border: 1.5px solid #ede9fe;
            padding: 60px 20px;
            text-align: center;
            color: #94a3b8;
        }
        .inbox-empty i {
            font-size: 3.5rem;
            color: #c4b5fd;
            display: block;
            margin-bottom: 12px;
        }

        /* Filter Tabs */
        .inbox-filter-tabs {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 16px;
            overflow-x: auto;
            padding-bottom: 4px;
        }
        .inbox-tab-btn {
            border: 1.5px solid #e2e8f0;
            background: #ffffff;
            color: #64748b;
            padding: 8px 18px;
            border-radius: 999px;
            font-size: 0.88rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
        }
        .inbox-tab-btn:hover {
            border-color: #c4b5fd;
            color: #7c3aed;
            background: #fdf4ff;
        }
        .inbox-tab-btn.active {
            background: linear-gradient(135deg, #7c3aed, #6d28d9);
            color: #ffffff;
            border-color: #7c3aed;
            box-shadow: 0 4px 14px rgba(124, 58, 237, 0.25);
        }
        .inbox-tab-badge {
            background: #f1f5f9;
            color: #475569;
            font-size: 0.72rem;
            font-weight: 800;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .inbox-tab-btn.active .inbox-tab-badge {
            background: rgba(255, 255, 255, 0.28);
            color: #ffffff;
        }

        /* Type Badges */
        .inbox-type-badge {
            font-size: 0.72rem;
            font-weight: 800;
            padding: 3px 8px;
            border-radius: 6px;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .inbox-type-badge.order {
            background: #f3e8ff;
            color: #6b21a8;
            border: 1px solid #d8b4fe;
        }
        .inbox-type-badge.general {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
        }

        /* Nav buttons */
        .btn-nav-back {
            background: rgba(255, 255, 255, 0.15);
            color: #ffffff;
            border: 1px solid rgba(255, 255, 255, 0.25);
            border-radius: 999px;
            padding: 6px 14px;
            font-size: 0.82rem;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.2s ease;
        }
        .btn-nav-back:hover {
            background: rgba(255, 255, 255, 0.3);
            color: #ffffff;
        }
        .adm-mobile-nav-actions,
        .mobile-bottom-nav {
            display: none;
        }

        /* ============================================================
           MOBILE RESPONSIVE STYLES (<= 767px) — Desktop stays intact
           ============================================================ */
        @media (max-width: 767px) {
            body {
                padding-bottom: calc(76px + env(safe-area-inset-bottom, 0px));
            }
            .adm-navbar {
                padding: 10px 14px;
                gap: 8px;
            }
            .adm-brand {
                font-size: 1.15rem;
                white-space: nowrap;
                min-width: 0;
            }
            .adm-brand-badge {
                font-size: 0.65rem;
                padding: 2px 8px;
                white-space: nowrap;
            }
            .adm-desktop-nav-actions {
                display: none !important;
            }
            .adm-mobile-nav-actions {
                display: flex !important;
                align-items: center;
                gap: 8px;
                flex-shrink: 0;
            }
            .adm-m-hdr-icon {
                width: 38px;
                height: 38px;
                border-radius: 50%;
                background: rgba(255, 255, 255, 0.16);
                color: #ffffff;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                text-decoration: none;
                font-size: 1.05rem;
                white-space: nowrap;
            }
            .adm-m-hdr-avatar {
                width: 36px;
                height: 36px;
                border-radius: 50%;
                background: #fcd34d;
                color: #1e1b4b;
                font-weight: 800;
                font-size: 0.88rem;
                display: inline-flex;
                align-items: center;
                justify-content: center;
            }

            .inbox-wrapper {
                margin: 12px auto;
                padding: 0 10px;
            }
            .inbox-header-card {
                padding: 12px 14px;
                border-radius: 16px;
                margin-bottom: 12px;
                gap: 10px;
            }
            .inbox-header-icon {
                width: 38px;
                height: 38px;
                border-radius: 12px;
                font-size: 1.1rem;
                flex-shrink: 0;
            }
            .inbox-header-title h4 {
                font-size: 1.02rem;
            }
            .inbox-header-title p {
                font-size: 0.74rem;
            }
            .inbox-search-box {
                max-width: 100%;
            }
            .inbox-search-box input {
                font-size: 0.84rem;
                min-height: 44px;
                padding: 8px 14px 8px 36px;
            }

            .inbox-filter-tabs {
                gap: 8px;
                margin-bottom: 12px;
                padding: 2px 24px 6px 2px;
                scrollbar-width: none;
                -ms-overflow-style: none;
                -webkit-overflow-scrolling: touch;
                mask-image: linear-gradient(to right, #000 88%, transparent 100%);
                -webkit-mask-image: linear-gradient(to right, #000 88%, transparent 100%);
            }
            .inbox-filter-tabs::-webkit-scrollbar {
                display: none;
            }
            .inbox-tab-btn {
                min-height: 44px;
                padding: 8px 14px;
                font-size: 0.82rem;
                flex-shrink: 0;
                white-space: nowrap;
            }

            .inbox-item-card {
                padding: 12px 12px;
                border-radius: 16px;
                min-height: 66px;
                gap: 10px;
            }
            .inbox-user-info {
                gap: 10px;
                width: 100%;
            }
            .inbox-avatar {
                width: 44px;
                height: 44px;
                font-size: 1rem;
            }
            .inbox-text-wrap {
                display: flex;
                flex-direction: column;
                gap: 4px;
                min-width: 0;
                flex: 1;
            }
            .inbox-row-top {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                min-width: 0;
            }
            .inbox-cust-name {
                font-size: 0.92rem;
                margin-bottom: 0;
                min-width: 0;
                flex: 1;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
                display: block;
            }
            .inbox-cust-phone {
                display: none !important;
            }
            .inbox-row-bottom {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                min-width: 0;
            }
            .inbox-bottom-left {
                display: flex;
                align-items: center;
                gap: 6px;
                min-width: 0;
                flex: 1;
            }
            .inbox-type-badge {
                font-size: 0.68rem;
                padding: 2px 7px;
                flex-shrink: 0;
                white-space: nowrap;
            }
            .inbox-msg-preview {
                font-size: 0.8rem;
                max-width: none;
                min-width: 0;
                flex: 1;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }
            .inbox-time {
                font-size: 0.72rem;
                white-space: nowrap;
                flex-shrink: 0;
            }
            .inbox-unread-count {
                min-width: 22px;
                height: 22px;
                padding: 0 6px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                flex-shrink: 0;
            }
            .inbox-meta-wrap {
                display: none !important;
            }

            /* Mobile Bottom Navigation (ชุดเดียวกับ admin_orders.php) */
            .mobile-bottom-nav {
                display: flex !important;
                position: fixed;
                bottom: 0;
                left: 0;
                right: 0;
                z-index: 9990;
                background: linear-gradient(135deg, #3b0764 0%, #5b21b6 50%, #7c3aed 100%);
                box-shadow: 0 -4px 20px rgba(91, 33, 182, 0.25);
                padding: 8px 0 calc(8px + env(safe-area-inset-bottom, 0px));
                justify-content: space-around;
                align-items: center;
            }
            .mob-nav-item {
                display: flex;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: 3px;
                color: rgba(255, 255, 255, 0.65);
                font-size: 0.68rem;
                font-weight: 600;
                text-decoration: none;
                padding: 4px 6px;
                min-height: 44px;
                min-width: 54px;
                border-radius: 12px;
                white-space: nowrap;
                transition: all 0.2s ease;
            }
            .mob-nav-item i {
                font-size: 1.3rem;
                line-height: 1;
                display: block;
            }
            .mob-nav-item.active {
                color: #fcd34d;
                background: rgba(255, 255, 255, 0.12);
            }
            .mob-nav-icon-wrap {
                position: relative;
                display: inline-flex;
            }
            .mob-nav-store-btn {
                background: linear-gradient(135deg, #fcd34d 0%, #f59e0b 100%);
                color: #1e1b4b !important;
                border-radius: 14px;
                padding: 6px 10px !important;
                font-weight: 800;
            }
            .mob-nav-store-btn i {
                font-size: 1.2rem !important;
            }
            /* Light Theme Bottom Nav for Admin Mode (matches admin_dashboard.php) */
            .mobile-bottom-nav.admin-light-nav {
                background: #ffffff;
                border-radius: 25px 25px 0 0;
                box-shadow: 0 -4px 24px rgba(109, 40, 217, 0.10);
                border-top: 1px solid #EDE9FE;
                padding: 8px 6px calc(8px + env(safe-area-inset-bottom, 0px));
            }
            .mobile-bottom-nav.admin-light-nav .mob-nav-item {
                color: #94a3b8;
                background: transparent;
                position: relative;
            }
            .mobile-bottom-nav.admin-light-nav .mob-nav-item.active {
                color: #7C3AED;
                background: transparent;
                font-weight: 700;
            }
            .mobile-bottom-nav.admin-light-nav .mob-nav-item.active::after {
                content: '';
                position: absolute;
                bottom: 0;
                left: 50%;
                transform: translateX(-50%);
                width: 24px;
                height: 3px;
                background: linear-gradient(135deg, #7C3AED, #EC4899);
                border-radius: 999px;
            }
            .mobile-bottom-nav.admin-light-nav .mob-nav-store-btn {
                background: transparent !important;
                color: #F59E0B !important;
                padding: 4px 6px !important;
                font-weight: 700;
            }
            .mobile-bottom-nav.admin-light-nav .mob-nav-store-btn i {
                font-size: 1.3rem !important;
            }
        }
    </style>
</head>
<body>

    <!-- Top Navbar -->
    <header class="adm-navbar">
        <a href="<?= $inbox_mode === 'admin' ? 'admin_dashboard.php' : 'admin_orders.php'; ?>" class="adm-brand">
            <span>💬 TwoFood</span>
            <span class="adm-brand-badge"><?= $inbox_mode === 'admin' ? 'กล่องข้อความแอดมิน' : 'กล่องข้อความแม่ค้า'; ?></span>
        </a>
        <div class="d-flex align-items-center gap-2 adm-desktop-nav-actions">
            <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
            <a href="admin_dashboard.php" class="btn-nav-back">
                <i class="bi bi-bar-chart-line-fill"></i> แดชบอร์ด
            </a>
            <?php endif; ?>
            <a href="admin_orders.php" class="btn-nav-back">
                <i class="bi bi-receipt"></i> ดูออเดอร์
            </a>
            <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
            <a href="admin_foods.php" class="btn-nav-back">
                <i class="bi bi-shop"></i> จัดการเมนู
            </a>
            <?php endif; ?>
            <a href="index.php" target="_blank" class="btn-nav-back" style="background:#f59e0b;color:#1e1b4b;border:none;">
                <i class="bi bi-shop-window"></i> หน้าร้าน
            </a>
        </div>
        <div class="adm-mobile-nav-actions">
            <a href="<?= $inbox_mode === 'admin' ? 'admin_dashboard.php' : 'admin_orders.php'; ?>" class="adm-m-hdr-icon" title="กลับหน้าหลัก">
                <i class="bi bi-bell-fill"></i>
            </a>
            <div class="adm-m-hdr-avatar" title="<?= htmlspecialchars($_SESSION['fullname'] ?? 'แอดมิน'); ?>">
                <?= htmlspecialchars(mb_substr($_SESSION['fullname'] ?? 'แ', 0, 1, 'UTF-8')); ?>
            </div>
        </div>
    </header>

    <!-- Main Content -->
    <main class="inbox-wrapper">
        <!-- Header Card -->
        <div class="inbox-header-card">
            <div class="inbox-header-title">
                <div class="inbox-header-icon">
                    <i class="bi bi-chat-heart-fill"></i>
                </div>
                <div>
                    <h4><?= $inbox_mode === 'admin' ? 'กล่องข้อความแอดมิน' : 'กล่องข้อความแม่ค้า'; ?></h4>
                    <p><?= $inbox_mode === 'admin' ? 'แชทติดต่อแอดมินโดยตรงจากลูกค้า' : 'ศูนย์รวมแชทตามออเดอร์กับลูกค้า'; ?></p>
                </div>
            </div>
            <div class="inbox-search-box">
                <i class="bi bi-search"></i>
                <input type="text" id="inboxSearchInput" placeholder="ค้นหาชื่อลูกค้า, เบอร์โทร, หรือเลขที่ออเดอร์..." oninput="handleSearch(this.value)">
            </div>
        </div>

        <!-- Filter Tabs -->
        <div class="inbox-filter-tabs">
            <?php if ($inbox_mode === 'admin'): ?>
                <button type="button" class="inbox-tab-btn active" data-filter="general" onclick="changeInboxTab('general', this)">
                    <i class="bi bi-person-lines-fill"></i> แชทติดต่อแอดมิน
                    <span class="inbox-tab-badge" id="tab-count-general">0</span>
                </button>
                <button type="button" class="inbox-tab-btn" data-filter="order" onclick="changeInboxTab('order', this)">
                    <i class="bi bi-receipt"></i> แชทออเดอร์ (แม่ค้า)
                    <span class="inbox-tab-badge" id="tab-count-order">0</span>
                </button>
            <?php else: ?>
                <button type="button" class="inbox-tab-btn active" data-filter="order" onclick="changeInboxTab('order', this)">
                    <i class="bi bi-receipt"></i> แชทออเดอร์ (แม่ค้า)
                    <span class="inbox-tab-badge" id="tab-count-order">0</span>
                </button>
            <?php endif; ?>
        </div>

        <!-- Inbox List Container -->
        <div id="inboxListContainer" class="inbox-list">
            <div class="inbox-empty">
                <i class="bi bi-arrow-repeat spin"></i>
                <h5>กำลังโหลดข้อความ...</h5>
            </div>
        </div>
    </main>

    <!-- Mobile Bottom Navigation Bar -->
    <?php if ($inbox_mode === 'admin'): ?>
    <nav class="mobile-bottom-nav admin-light-nav" id="mobileBottomNav" aria-label="เมนูมือถือแอดมิน">
        <a href="admin_dashboard.php" class="mob-nav-item">
            <div class="mob-nav-icon-wrap"><i class="bi bi-bar-chart-line-fill"></i></div>
            <span>Dashboard</span>
        </a>
        <a href="admin_foods.php" class="mob-nav-item">
            <div class="mob-nav-icon-wrap"><i class="bi bi-card-list"></i></div>
            <span>จัดการเมนู</span>
        </a>
        <a href="admin_inbox.php?mode=admin" class="mob-nav-item active position-relative">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-chat-dots-fill"></i>
                <span class="chat-unread-dot admin-inbox-badge position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="display:none; font-size:0.6rem;">0</span>
            </div>
            <span>แชทลูกค้า</span>
        </a>
        <a href="admin_students.php" class="mob-nav-item">
            <div class="mob-nav-icon-wrap"><i class="bi bi-people-fill"></i></div>
            <span>ผู้ใช้/สมาชิก</span>
        </a>
        <a href="index.php" target="_blank" class="mob-nav-item mob-nav-store-btn">
            <div class="mob-nav-icon-wrap"><i class="bi bi-shop-window"></i></div>
            <span>ไปหน้าร้าน</span>
        </a>
    </nav>
    <?php else: ?>
    <nav class="mobile-bottom-nav" id="mobileBottomNav" aria-label="เมนูมือถือแม่ค้า">
        <a href="admin_orders.php?tab=active" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-receipt"></i>
            </div>
            <span>ค้างอยู่</span>
        </a>
        <a href="admin_orders.php?tab=pending" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-hourglass-split"></i>
            </div>
            <span>รอ</span>
        </a>
        <a href="admin_orders.php?tab=cooking" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-fire"></i>
            </div>
            <span>ทำอยู่</span>
        </a>
        <a href="admin_orders.php?tab=completed" class="mob-nav-item">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-check-circle"></i>
            </div>
            <span>เสร็จ</span>
        </a>
        <a href="admin_inbox.php" class="mob-nav-item active position-relative">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-chat-dots-fill"></i>
                <span class="chat-unread-dot admin-inbox-badge position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="display:none; font-size:0.6rem;">0</span>
            </div>
            <span>แชทลูกค้า</span>
        </a>
        <a href="index.php" target="_blank" class="mob-nav-item mob-nav-store-btn">
            <div class="mob-nav-icon-wrap">
                <i class="bi bi-shop-window"></i>
            </div>
            <span>หน้าร้าน</span>
        </a>
    </nav>
    <?php endif; ?>

    <script src="assets/js/chat.js"></script>
    <script>
        let currentFilter = <?= $inbox_mode === 'admin' ? "'general'" : "'order'" ?>;
        let searchDebounceTimer = null;

        function changeInboxTab(filterType, btnEl) {
            currentFilter = filterType;
            document.querySelectorAll('.inbox-tab-btn').forEach(b => b.classList.remove('active'));
            if (btnEl) btnEl.classList.add('active');
            const input = document.getElementById('inboxSearchInput');
            loadInbox(input ? input.value.trim() : '');
        }

        function loadInbox(query = '') {
            const container = document.getElementById('inboxListContainer');
            const url = `api_chat.php?action=inbox_list&type=${encodeURIComponent(currentFilter)}&q=${encodeURIComponent(query)}`;
            fetch(url, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    container.innerHTML = `
                        <div class="inbox-empty text-danger">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <h5>${data.message || 'ไม่สามารถโหลดข้อความได้'}</h5>
                        </div>
                    `;
                    return;
                }

                if (data.counts) {
                    const allEl = document.getElementById('tab-count-all');
                    const orderEl = document.getElementById('tab-count-order');
                    const genEl = document.getElementById('tab-count-general');
                    if (allEl && data.counts.all !== undefined) allEl.textContent = data.counts.all;
                    if (orderEl && data.counts.order !== undefined) orderEl.textContent = data.counts.order;
                    if (genEl && data.counts.general !== undefined) genEl.textContent = data.counts.general;
                }

                const list = data.inbox || [];
                if (list.length === 0) {
                    let emptyMsg = 'ยังไม่มีข้อความติดต่อเข้ามา';
                    if (currentFilter === 'order') emptyMsg = 'ยังไม่มีข้อความแชทเกี่ยวกับออเดอร์';
                    else if (currentFilter === 'general') emptyMsg = 'ยังไม่มีข้อความติดต่อร้านทั่วไป';
                    if (query) emptyMsg = 'ไม่พบข้อความที่ตรงกับคำค้นหา "' + escapeHtml(query) + '"';

                    container.innerHTML = `
                        <div class="inbox-empty">
                            <i class="bi bi-chat-square-dots"></i>
                            <h5 class="fw-bold text-dark mb-1">${emptyMsg}</h5>
                            <p class="text-muted small mb-0">เมื่อมีลูกค้าทักเข้ามา รายชื่อและบทสนทนาจะแสดงขึ้นที่นี่อัตโนมัติ</p>
                        </div>
                    `;
                    return;
                }

                container.textContent = '';
                list.forEach(item => {
                    const card = document.createElement('div');
                    card.className = `inbox-item-card ${item.unread_count > 0 ? 'has-unread' : ''}`;

                    const isOrder = (item.type === 'order');
                    card.onclick = () => {
                        if (isOrder) {
                            openChat(item.order_id, `ออเดอร์ #${item.order_id} - ${item.customer_name || ''}`, item.customer_phone || '');
                        } else {
                            openAdminCustomerChat(item.customer_id, item.customer_name || '', item.customer_phone || '');
                        }
                    };

                    const initial = (item.customer_name || 'U').charAt(0);
                    const userInfo = document.createElement('div');
                    userInfo.className = 'inbox-user-info';

                    const avatar = document.createElement('div');
                    avatar.className = 'inbox-avatar';
                    if (item.profile_image && item.customer_id) {
                        const img = document.createElement('img');
                        img.src = 'view_profile_img.php?user_id=' + encodeURIComponent(item.customer_id);
                        img.alt = '';
                        img.onerror = function () {
                            this.onerror = null;
                            avatar.textContent = initial;
                        };
                        avatar.appendChild(img);
                    } else {
                        avatar.textContent = initial;
                    }

                    const textWrap = document.createElement('div');
                    textWrap.className = 'inbox-text-wrap';

                    // บรรทัดบน: ชื่อลูกค้า + ป้ายประเภท/เบอร์ (บนคอม) / เวลา (บนมือถือ)
                    const rowTop = document.createElement('div');
                    rowTop.className = 'inbox-row-top';

                    const custNameEl = document.createElement('div');
                    custNameEl.className = 'inbox-cust-name';
                    const nameSpan = document.createElement('span');
                    nameSpan.textContent = item.customer_name || '';
                    custNameEl.appendChild(nameSpan);

                    const badgeDesktop = document.createElement('span');
                    badgeDesktop.className = `inbox-type-badge d-none d-md-inline-flex ${isOrder ? 'order' : 'general'}`;
                    badgeDesktop.textContent = isOrder ? `🧾 ออเดอร์ #${item.order_id}` : '💬 ติดต่อร้าน';
                    custNameEl.appendChild(badgeDesktop);

                    if (item.customer_phone) {
                        const phoneEl = document.createElement('span');
                        phoneEl.className = 'inbox-cust-phone';
                        phoneEl.textContent = `📞 ${item.customer_phone}`;
                        custNameEl.appendChild(phoneEl);
                    }

                    const mobileTimeEl = document.createElement('span');
                    mobileTimeEl.className = 'inbox-time d-md-none';
                    mobileTimeEl.textContent = item.time_formatted || '';

                    rowTop.appendChild(custNameEl);
                    rowTop.appendChild(mobileTimeEl);

                    // บรรทัดล่าง: ป้ายประเภท (มือถือ) + ข้อความล่าสุด + ตัวเลขยังไม่อ่าน (มือถือ)
                    const rowBottom = document.createElement('div');
                    rowBottom.className = 'inbox-row-bottom';

                    const bottomLeft = document.createElement('div');
                    bottomLeft.className = 'inbox-bottom-left';

                    const badgeMobile = document.createElement('span');
                    badgeMobile.className = `inbox-type-badge d-inline-flex d-md-none ${isOrder ? 'order' : 'general'}`;
                    badgeMobile.textContent = isOrder ? `ออเดอร์ #${item.order_id}` : 'ติดต่อร้าน';

                    const isFromStaff = (item.last_sender_role === 'kitchen' || item.last_sender_role === 'admin');
                    const lastSenderPrefix = isFromStaff ? 'คุณ: ' : '';
                    const msgPreview = document.createElement('div');
                    msgPreview.className = 'inbox-msg-preview';
                    msgPreview.textContent = lastSenderPrefix + (item.last_message || '');

                    bottomLeft.appendChild(badgeMobile);
                    bottomLeft.appendChild(msgPreview);
                    rowBottom.appendChild(bottomLeft);

                    if (item.unread_count > 0) {
                        const mobileUnread = document.createElement('span');
                        mobileUnread.className = 'inbox-unread-count d-inline-flex d-md-none';
                        mobileUnread.textContent = item.unread_count > 99 ? '99+' : String(item.unread_count);
                        rowBottom.appendChild(mobileUnread);
                    }

                    textWrap.appendChild(rowTop);
                    textWrap.appendChild(rowBottom);
                    userInfo.appendChild(avatar);
                    userInfo.appendChild(textWrap);

                    // Meta ฝั่งขวา (สำหรับ Desktop)
                    const metaWrap = document.createElement('div');
                    metaWrap.className = 'inbox-meta-wrap';
                    const desktopTime = document.createElement('span');
                    desktopTime.className = 'inbox-time';
                    desktopTime.textContent = item.time_formatted || '';
                    metaWrap.appendChild(desktopTime);
                    if (item.unread_count > 0) {
                        const desktopUnread = document.createElement('span');
                        desktopUnread.className = 'inbox-unread-count';
                        desktopUnread.textContent = item.unread_count > 99 ? '99+' : String(item.unread_count);
                        metaWrap.appendChild(desktopUnread);
                    }

                    card.appendChild(userInfo);
                    card.appendChild(metaWrap);
                    container.appendChild(card);
                });
            })
            .catch(err => {
                console.error(err);
            });
        }

        function escapeHtml(str) {
            if (!str) return '';
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML;
        }

        function handleSearch(val) {
            clearTimeout(searchDebounceTimer);
            searchDebounceTimer = setTimeout(() => {
                loadInbox(val.trim());
            }, 300);
        }

        // เชื่อมโยงเพื่อให้ chat.js เรียก reload ได้เมื่อปิดแชท
        window.reloadInboxList = function() {
            const input = document.getElementById('inboxSearchInput');
            loadInbox(input ? input.value.trim() : '');
        };

        document.addEventListener('DOMContentLoaded', () => {
            loadInbox();
            // Polling รีเฟรชรายการลูกค้าทุก 15 วินาที
            setInterval(() => {
                const isChatActive = document.getElementById('tf-chat-drawer') && document.getElementById('tf-chat-drawer').classList.contains('active');
                if (!isChatActive) {
                    reloadInboxList();
                }
            }, 15000);
        });
    </script>
</body>
</html>

