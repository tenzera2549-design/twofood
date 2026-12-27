<?php
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once 'condb.php';
require_once 'csrf.php';

$message = '';

// ระบบระงับ/ยกเลิกระงับ บัญชีผู้ใช้
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && isset($_POST['id'])) {
    csrf_verify();
    $userId = (int)$_POST['id'];
    $action = $_POST['action'];

    if ($userId > 0) {
        if ($action === 'approve') {
            $newStatus = 'approved';
            $msgText = 'ปลดระงับและอนุมัติบัญชีใช้งานเรียบร้อยแล้ว';
            $msgType = 'success';
        } elseif ($action === 'reject') {
            $newStatus = 'rejected';
            $msgText = 'ระงับการใช้งานบัญชีนี้เรียบร้อยแล้ว';
            $msgType = 'danger';
        }

        if (isset($newStatus)) {
            $stmt = $conn->prepare("UPDATE users SET status = ? WHERE user_id = ?");
            if ($stmt->execute([$newStatus, $userId])) {
                $_SESSION['flash_message'] = '<div class="alert alert-' . $msgType . ' border-0 shadow-sm rounded-3 alert-dismissible fade show mb-4" role="alert">' . $msgText . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
            }
        }
    }
    header("Location: admin_students.php");
    exit();
}

// ดึงข้อความแจ้งเตือน (ถ้ามี)
if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    unset($_SESSION['flash_message']);
}

// ดึงรายชื่อสมาชิกทั้งหมด
$stmt = $conn->query("SELECT * FROM users WHERE role != 'admin' ORDER BY user_id DESC");
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>รายชื่อสมาชิก - TwoFood Admin</title>
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        /* ============================================================
           MOBILE-ONLY STYLES (<= 767px) — ADMIN STUDENTS
           ============================================================ */
        @media (max-width: 767px) {
            html, body {
                font-family: 'Prompt', sans-serif;
                background: #F4F0FF;
                overflow-x: hidden;
                margin: 0; padding: 0;
            }
            body {
                padding-bottom: calc(76px + env(safe-area-inset-bottom, 0px));
            }

            /* Hide desktop elements */
            .adm-desktop-only { display: none !important; }
            .adm-mobile-only  { display: block !important; }

            /* Soft blobs */
            body::after {
                content: ''; position: fixed; bottom: 70px; left: -60px;
                width: 200px; height: 200px;
                background: radial-gradient(circle, rgba(167,139,250,0.18) 0%, transparent 70%);
                border-radius: 50%; pointer-events: none; z-index: 0;
            }
            body::before {
                content: ''; position: fixed; bottom: 50px; right: -60px;
                width: 180px; height: 180px;
                background: radial-gradient(circle, rgba(236,72,153,0.12) 0%, transparent 70%);
                border-radius: 50%; pointer-events: none; z-index: 0;
            }

            /* === HEADER === */
            .adm-m-header {
                background: linear-gradient(135deg, #5B21D8 0%, #7C3AED 100%);
                padding: 10px 14px;
                display: flex; align-items: center; justify-content: space-between;
                position: sticky; top: 0; z-index: 1040;
                box-shadow: 0 4px 18px rgba(91,33,216,0.30);
                box-sizing: border-box;
                border-radius: 0 0 20px 20px;
            }
            .adm-m-header .header-left { display: flex; align-items: center; gap: 8px; }
            .adm-m-header .btn-hamburger {
                background: rgba(255,255,255,0.2); border: none; color: #fff;
                border-radius: 10px; width: 34px; height: 34px;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.25rem; flex-shrink: 0; cursor: pointer;
            }
            .adm-m-header .brand-link { display: flex; align-items: center; gap: 6px; text-decoration: none; }
            .adm-m-header .brand-text {
                font-size: 1.05rem; font-weight: 700; color: #fff; white-space: nowrap;
            }
            .adm-m-header .brand-text span { color: #FCD34D; }
            .adm-m-header .header-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; position: relative; }
            .adm-m-header .btn-bell-wrap {
                position: relative; color: #fff; font-size: 1.2rem;
                text-decoration: none; padding: 4px;
                display: flex; align-items: center;
            }
            .adm-m-header .bell-badge {
                position: absolute; top: -2px; right: -2px;
                background: #ef4444; color: #fff; font-size: 0.58rem; font-weight: 800;
                min-width: 15px; height: 15px; border-radius: 999px;
                display: flex; align-items: center; justify-content: center; padding: 0 3px;
            }
            .adm-m-header .btn-avatar {
                width: 32px; height: 32px; background: #FCD34D; color: #1e1b4b;
                border-radius: 50%; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.88rem; text-decoration: none;
                box-shadow: 0 2px 8px rgba(252,211,77,0.4);
            }

            @keyframes mobileBellShake {
                0% { transform: rotate(0); }
                15% { transform: rotate(18deg); }
                30% { transform: rotate(-18deg); }
                45% { transform: rotate(12deg); }
                60% { transform: rotate(-12deg); }
                75% { transform: rotate(6deg); }
                85% { transform: rotate(-6deg); }
                100% { transform: rotate(0); }
            }
            .adm-m-header .btn-bell-wrap.bell-shaking i {
                animation: mobileBellShake 1.2s ease-in-out infinite;
                color: #FCD34D !important;
                display: inline-block;
            }
            .mobile-notif-dropdown {
                position: absolute;
                top: calc(100% + 8px);
                right: 12px;
                width: calc(100vw - 24px);
                max-width: 360px;
                background: #ffffff;
                border-radius: 16px;
                box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2), 0 2px 8px rgba(0, 0, 0, 0.08);
                border: 1px solid rgba(0, 0, 0, 0.08);
                z-index: 1050;
                display: none;
                overflow: hidden;
                animation: mobileNotifSlideDown 0.25s cubic-bezier(0.16, 1, 0.3, 1);
            }
            @keyframes mobileNotifSlideDown {
                from { opacity: 0; transform: translateY(-10px); }
                to { opacity: 1; transform: translateY(0); }
            }
            .mobile-notif-header {
                display: flex; align-items: center; justify-content: space-between;
                padding: 12px 16px; background: #FAF5FF; border-bottom: 1px solid #F3E8FF;
            }
            .mobile-notif-title {
                font-weight: 700; font-size: 0.95rem; color: #1E1B4B;
                display: flex; align-items: center; gap: 6px; margin: 0;
            }
            .mobile-notif-tag {
                background: #EF4444; color: #ffffff; font-size: 0.68rem;
                font-weight: 700; padding: 3px 8px; border-radius: 999px;
            }
            .mobile-notif-body {
                max-height: 350px; overflow-y: auto; padding: 10px 12px;
                display: flex; flex-direction: column; gap: 8px; -webkit-overflow-scrolling: touch;
            }
            .mobile-order-card {
                border-radius: 12px; padding: 12px; border: 1px solid #E5E7EB;
                transition: all 0.2s ease; text-decoration: none; color: inherit; display: block;
            }
            .mobile-order-card.unread { background-color: #F3E8FF !important; border-color: #D8B4FE !important; }
            .mobile-order-card.read { background-color: #FFFFFF !important; border-color: #F3F4F6 !important; }
            .mobile-order-card-header {
                display: flex; align-items: center; justify-content: space-between;
                margin-bottom: 6px; font-weight: 700; font-size: 0.88rem; color: #1E1B4B;
            }
            .mobile-order-card-time { font-size: 0.75rem; color: #6B7280; font-weight: 500; }
            .mobile-order-card-detail { font-size: 0.8rem; color: #374151; line-height: 1.45; }
            .mobile-order-card-detail div { margin-bottom: 2px; }
            .mobile-order-status-badge {
                display: inline-block; padding: 2px 8px; border-radius: 6px;
                font-size: 0.72rem; font-weight: 700; background-color: #FEF3C7; color: #92400E;
            }
            .mobile-notif-footer { padding: 10px 12px; border-top: 1px solid #F3F4F6; background: #FFFFFF; text-align: center; }
            .mobile-notif-btn-all {
                display: block; width: 100%; padding: 9px 0; background: #DC2626; color: #FFFFFF !important;
                font-weight: 700; font-size: 0.85rem; border-radius: 999px; text-decoration: none; transition: background 0.2s ease;
            }
            .mobile-notif-btn-all:active { background: #B91C1C; }

            /* === OFFCANVAS SIDEBAR === */
            #adminSidebarOffcanvas.offcanvas {
                background: #0f172a !important; color: #fff !important;
                width: 285px !important;
                box-shadow: 10px 0 30px rgba(0,0,0,0.5); z-index: 1090 !important;
            }
            #adminSidebarOffcanvas .offcanvas-header {
                padding: 16px 20px; background: #0f172a;
                border-bottom: 1px solid rgba(255,255,255,0.1) !important;
            }
            #adminSidebarOffcanvas .offcanvas-title {
                font-size: 1.1rem; font-weight: 700; color: #fff; margin: 0;
            }
            #adminSidebarOffcanvas .offcanvas-title span { color: #FCD34D; }
            #adminSidebarOffcanvas .btn-close-white { opacity: 0.8; }
            #adminSidebarOffcanvas .offcanvas-body { padding: 12px 0 24px 0 !important; }
            #adminSidebarOffcanvas .adm-m-menu-list { display: flex; flex-direction: column; gap: 2px; }
            #adminSidebarOffcanvas .adm-m-menu-item {
                display: flex; align-items: center; gap: 14px; padding: 14px 22px;
                color: rgba(255,255,255,0.65); text-decoration: none; font-size: 0.9rem; font-weight: 500;
                transition: all 0.2s; border-left: 4px solid transparent;
            }
            #adminSidebarOffcanvas .adm-m-menu-item i { font-size: 1.2rem; width: 24px; color: rgba(255,255,255,0.45); }
            #adminSidebarOffcanvas .adm-m-menu-item.active {
                background: linear-gradient(90deg, rgba(124,58,237,0.28), rgba(124,58,237,0.05));
                color: #fff !important; font-weight: 700; border-left-color: #FCD34D;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.active i { color: #FCD34D !important; }
            #adminSidebarOffcanvas .adm-m-menu-item.logout-item {
                color: #f87171; margin-top: 16px; border-top: 1px solid rgba(255,255,255,0.1); padding-top: 18px;
            }
            #adminSidebarOffcanvas .adm-m-menu-item.logout-item i { color: #f87171; }

            /* === MAIN AREA === */
            .adm-m-main {
                padding: 14px 12px 0; position: relative; z-index: 1;
                box-sizing: border-box; width: 100%;
            }

            /* === TITLE CARD === */
            .adm-m-title-card {
                background: #fff; border-radius: 20px; border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                padding: 12px 14px; margin-bottom: 14px;
                display: flex; align-items: center; gap: 12px;
                width: 100%; box-sizing: border-box;
            }
            .adm-m-title-icon {
                width: 44px; height: 44px;
                background: linear-gradient(135deg, #EC4899, #F43F5E);
                border-radius: 14px; color: #fff; font-size: 1.25rem;
                display: flex; align-items: center; justify-content: center;
                box-shadow: 0 4px 12px rgba(236,72,153,0.3); flex-shrink: 0;
            }
            .adm-m-title-text { flex: 1; min-width: 0; }
            .adm-m-title-text h2 {
                font-size: 0.95rem; font-weight: 800; color: #1e1b4b;
                margin: 0 0 2px; line-height: 1.25;
            }
            .adm-m-title-text p { font-size: 0.68rem; color: #8B5CF6; margin: 0; font-weight: 500; }
            .adm-m-btn-back {
                background: #F5F3FF; border: 1.5px solid #DDD6FE; color: #6D28D9;
                border-radius: 999px; padding: 5px 12px; font-size: 0.68rem; font-weight: 700;
                text-decoration: none; display: inline-flex; align-items: center; gap: 4px;
                white-space: nowrap; flex-shrink: 0;
            }

            /* === MEMBER LIST CARD === */
            .adm-m-members-card {
                background: #fff; border-radius: 20px; border: 1.5px solid #EDE9FE;
                box-shadow: 0 6px 20px rgba(109,40,217,0.06);
                overflow: hidden; margin-bottom: 16px;
                width: 100%; box-sizing: border-box;
            }
            .adm-m-members-header {
                background: linear-gradient(135deg, #EC4899 0%, #7C3AED 100%);
                padding: 14px 16px;
                display: flex; align-items: center; gap: 10px;
                color: #fff; font-size: 1rem; font-weight: 800;
            }
            .adm-m-members-header i { font-size: 1.3rem; }

            /* === MEMBER CARD LAYOUT (replaces broken grid) === */

            /* Wrapper list — no horizontal overflow */
            .adm-m-member-list {
                padding: 10px 12px 6px;
                display: flex; flex-direction: column; gap: 10px;
                width: 100%; box-sizing: border-box;
            }

            /* One card per member */
            .adm-m-member-card {
                background: #FAFBFF;
                border: 1.5px solid #EDE9FE;
                border-radius: 16px;
                padding: 12px 14px;
                width: 100%; box-sizing: border-box;
                display: flex; flex-direction: column; gap: 8px;
            }

            /* Top row: number badge + name */
            .adm-m-card-top {
                display: flex; align-items: center; gap: 10px;
            }
            .adm-m-member-num {
                flex-shrink: 0;
                width: 26px; height: 26px;
                background: linear-gradient(135deg, #7C3AED, #EC4899);
                color: #fff; border-radius: 8px;
                font-size: 0.75rem; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
            }
            .adm-m-member-name {
                flex: 1; min-width: 0;
                font-size: 0.92rem; font-weight: 700; color: #1e1b4b;
                white-space: normal; word-break: break-word; line-height: 1.35;
            }

            /* Phone row */
            .adm-m-member-phone {
                display: flex; align-items: center; gap: 6px;
                font-size: 0.82rem; font-weight: 700; color: #3B82F6;
                white-space: nowrap;
            }
            .adm-m-member-phone i { font-size: 0.82rem; flex-shrink: 0; }

            /* Bottom row: status + action */
            .adm-m-card-bottom {
                display: flex; align-items: center; justify-content: space-between;
                gap: 8px; flex-wrap: wrap;
            }

            /* Status badges */
            .adm-m-status-badge-ok {
                background: #10B981; color: #fff;
                border-radius: 999px; padding: 5px 12px;
                font-size: 0.72rem; font-weight: 700;
                display: inline-flex; align-items: center; gap: 5px;
                white-space: nowrap;
            }
            .adm-m-status-badge-ban {
                background: #EF4444; color: #fff;
                border-radius: 999px; padding: 5px 12px;
                font-size: 0.72rem; font-weight: 700;
                display: inline-flex; align-items: center; gap: 5px;
                white-space: nowrap;
            }

            /* Action buttons */
            .adm-m-action-reject {
                border: 1.5px solid #EF4444; color: #EF4444;
                background: transparent; border-radius: 999px;
                padding: 5px 14px; font-size: 0.72rem; font-weight: 700;
                text-decoration: none; display: inline-flex; align-items: center;
                gap: 5px; white-space: nowrap; cursor: pointer;
            }
            .adm-m-action-approve {
                border: 1.5px solid #10B981; color: #fff;
                background: #10B981; border-radius: 999px;
                padding: 5px 14px; font-size: 0.72rem; font-weight: 700;
                text-decoration: none; display: inline-flex; align-items: center;
                gap: 5px; white-space: nowrap; cursor: pointer;
            }

            /* === BOTTOM NAVIGATION === */
            .adm-m-bottom-nav {
                position: fixed; bottom: 0; left: 0; right: 0;
                height: calc(62px + env(safe-area-inset-bottom, 0px));
                background: #fff; border-radius: 25px 25px 0 0;
                box-shadow: 0 -4px 24px rgba(109,40,217,0.10);
                border-top: 1px solid #EDE9FE;
                display: flex; align-items: flex-start; justify-content: space-around;
                z-index: 1050; padding: 10px 6px 0; box-sizing: border-box;
            }
            .adm-m-nav-item {
                display: flex; flex-direction: column; align-items: center;
                color: #94a3b8; text-decoration: none; font-size: 0.65rem; font-weight: 600;
                position: relative; flex: 1; gap: 2px; transition: color 0.15s ease;
            }
            .adm-m-nav-item i { font-size: 1.3rem; }
            .adm-m-nav-item.active { color: #7C3AED; font-weight: 700; }
            .adm-m-nav-item.active::after {
                content: ''; position: absolute; bottom: -8px; left: 50%;
                transform: translateX(-50%); width: 24px; height: 3px;
                background: linear-gradient(135deg, #7C3AED, #EC4899); border-radius: 999px;
            }

            /* Footer: Hide on mobile */
            footer { display: none !important; }
        }

        @media (min-width: 768px) {
            .adm-mobile-only { display: none !important; }
            .adm-m-bottom-nav { display: none !important; }

            /* ── Desktop Students Page Specific ── */
            .std-page-header {
                display: flex; align-items: center; justify-content: space-between;
                margin-bottom: 24px; gap: 16px; flex-wrap: wrap;
            }
            .std-page-header-left { display: flex; align-items: center; gap: 16px; }
            .std-page-icon {
                width: 56px; height: 56px;
                background: linear-gradient(135deg, #7C3AED, #A855F7);
                border-radius: 18px; color: #fff; font-size: 1.5rem;
                display: flex; align-items: center; justify-content: center;
                box-shadow: 0 6px 18px rgba(124,58,237,0.28); flex-shrink: 0;
            }
            .std-page-title { font-size: 1.5rem; font-weight: 800; color: #1e1b4b; margin: 0; line-height: 1.2; }
            .std-page-subtitle { font-size: 0.82rem; color: #7C3AED; margin: 2px 0 0; font-weight: 500; }
            .std-btn-add {
                background: linear-gradient(135deg, #7C3AED, #6C2BD9);
                color: #fff; border: none; border-radius: 14px;
                padding: 11px 22px; font-size: 0.9rem; font-weight: 700;
                cursor: pointer; display: inline-flex; align-items: center; gap: 8px;
                text-decoration: none; box-shadow: 0 4px 14px rgba(124,58,237,0.35);
                transition: all 0.2s ease;
            }
            .std-btn-add:hover { transform: translateY(-1px); box-shadow: 0 6px 20px rgba(124,58,237,0.45); color: #fff; }
            .std-btn-back {
                background: #f8fafc; color: #64748b; border: 1.5px solid #e2e8f0;
                border-radius: 12px; padding: 9px 18px; font-size: 0.85rem; font-weight: 600;
                cursor: pointer; display: inline-flex; align-items: center; gap: 6px;
                text-decoration: none; transition: all 0.2s ease;
            }
            .std-btn-back:hover { background: #f1f5f9; color: #475569; }
            .std-header-actions { display: flex; align-items: center; gap: 10px; }

            /* Content Card */
            .std-content-card {
                background: #fff; border-radius: 20px;
                box-shadow: 0 4px 20px rgba(108,43,217,0.06);
                border: 1.5px solid #EDE9FE; overflow: hidden;
            }

            /* Search + Filter bar */
            .std-toolbar {
                display: flex; align-items: center; gap: 12px;
                padding: 18px 24px; border-bottom: 1px solid #f1f5f9;
                flex-wrap: wrap;
            }
            .std-search-wrap {
                flex: 1; min-width: 240px; position: relative;
            }
            .std-search-wrap .bi-search {
                position: absolute; left: 14px; top: 50%; transform: translateY(-50%);
                color: #94a3b8; font-size: 1rem;
            }
            .std-search-input {
                width: 100%; border: 1.5px solid #e2e8f0; border-radius: 12px;
                padding: 10px 16px 10px 40px; font-size: 0.88rem; color: #1e293b;
                outline: none; transition: border-color 0.2s ease; font-family: 'Prompt', sans-serif;
                background: #fafbff;
            }
            .std-search-input:focus { border-color: #7C3AED; box-shadow: 0 0 0 3px rgba(124,58,237,0.1); }
            .std-search-input::placeholder { color: #94a3b8; }
            .std-filter-select {
                border: 1.5px solid #e2e8f0; border-radius: 12px;
                padding: 10px 36px 10px 14px; font-size: 0.88rem; color: #475569;
                background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' fill='%2394a3b8' viewBox='0 0 16 16'%3E%3Cpath d='M7.247 11.14L2.451 5.658C1.885 5.013 2.345 4 3.204 4h9.592a1 1 0 0 1 .753 1.659l-4.796 5.48a1 1 0 0 1-1.506 0z'/%3E%3C/svg%3E") no-repeat right 12px center;
                appearance: none; -webkit-appearance: none;
                outline: none; cursor: pointer; font-family: 'Prompt', sans-serif;
                transition: border-color 0.2s ease; min-width: 140px;
            }
            .std-filter-select:focus { border-color: #7C3AED; box-shadow: 0 0 0 3px rgba(124,58,237,0.1); }
            .std-filter-icon { color: #94a3b8; font-size: 1.1rem; }

            /* Table header */
            .std-table-header {
                padding: 16px 24px;
                display: flex; align-items: center; gap: 10px;
            }
            .std-table-title {
                font-size: 0.95rem; font-weight: 800; color: #1e1b4b;
                display: flex; align-items: center; gap: 8px;
            }
            .std-table-title i { color: #7C3AED; }
            .std-count-badge {
                background: #F3E8FF; color: #7C3AED;
                font-size: 0.78rem; font-weight: 700;
                padding: 3px 10px; border-radius: 999px;
            }

            /* Table */
            .std-table { width: 100%; border-collapse: collapse; }
            .std-table thead tr { border-bottom: 1.5px solid #f1f5f9; }
            .std-table thead th {
                padding: 12px 20px; font-size: 0.78rem; font-weight: 700;
                color: #64748b; background: #f8fafc; text-transform: uppercase;
                letter-spacing: 0.04em;
            }
            .std-table tbody tr { border-bottom: 1px solid #f8fafc; transition: background 0.15s ease; }
            .std-table tbody tr:last-child { border-bottom: none; }
            .std-table tbody tr:hover { background: #faf8ff; }
            .std-table td { padding: 14px 20px; font-size: 0.88rem; color: #334155; vertical-align: middle; }
            .std-row-num { color: #94a3b8; font-weight: 700; font-size: 0.82rem; }

            /* Member avatar + name */
            .std-member-cell { display: flex; align-items: center; gap: 12px; }
            .std-avatar {
                width: 38px; height: 38px; border-radius: 50%;
                background: linear-gradient(135deg, #7C3AED, #A855F7);
                color: #fff; font-weight: 800; font-size: 0.9rem;
                display: flex; align-items: center; justify-content: center;
                flex-shrink: 0; box-shadow: 0 2px 8px rgba(124,58,237,0.2);
            }
            .std-member-name { font-weight: 700; color: #1e1b4b; font-size: 0.92rem; }

            /* Phone */
            .std-phone { display: flex; align-items: center; gap: 6px; color: #3B82F6; font-weight: 700; }
            .std-phone i { font-size: 0.85rem; }

            /* Status badges */
            .std-badge-ok {
                background: #D1FAE5; color: #065F46;
                border-radius: 999px; padding: 5px 14px;
                font-size: 0.78rem; font-weight: 700;
                display: inline-flex; align-items: center; gap: 5px;
            }
            .std-badge-ban {
                background: #FEE2E2; color: #991B1B;
                border-radius: 999px; padding: 5px 14px;
                font-size: 0.78rem; font-weight: 700;
                display: inline-flex; align-items: center; gap: 5px;
            }

            /* Action buttons */
            .std-actions { display: flex; align-items: center; gap: 8px; }
            .std-btn-edit {
                background: #fff; color: #7C3AED;
                border: 1.5px solid #DDD6FE; border-radius: 10px;
                padding: 6px 14px; font-size: 0.8rem; font-weight: 700;
                cursor: pointer; display: inline-flex; align-items: center;
                gap: 5px; text-decoration: none; transition: all 0.2s ease;
            }
            .std-btn-edit:hover { background: #F3E8FF; border-color: #C4B5FD; color: #6D28D9; }
            .std-btn-suspend {
                background: #fff; color: #EF4444;
                border: 1.5px solid #FECACA; border-radius: 10px;
                padding: 6px 14px; font-size: 0.8rem; font-weight: 700;
                cursor: pointer; display: inline-flex; align-items: center;
                gap: 5px; text-decoration: none; transition: all 0.2s ease;
            }
            .std-btn-suspend:hover { background: #FEF2F2; border-color: #FCA5A5; color: #DC2626; }
            .std-btn-restore {
                background: #10B981; color: #fff;
                border: 1.5px solid #10B981; border-radius: 10px;
                padding: 6px 14px; font-size: 0.8rem; font-weight: 700;
                cursor: pointer; display: inline-flex; align-items: center;
                gap: 5px; text-decoration: none; transition: all 0.2s ease;
            }
            .std-btn-restore:hover { background: #059669; border-color: #059669; color: #fff; }

            /* Empty state */
            .std-empty {
                text-align: center; padding: 60px 20px;
                color: #94a3b8;
            }
            .std-empty i { font-size: 3rem; display: block; margin-bottom: 12px; opacity: 0.35; }
            .std-empty p { font-size: 0.95rem; font-weight: 600; margin: 0; }

            /* Footer */
            .std-footer {
                padding: 20px 24px;
                border-top: 1px solid #f1f5f9;
                text-align: center; font-size: 0.82rem; color: #94a3b8;
            }

            /* --- Desktop Unified Navbar & Sidebar --- */
            .adm-d-navbar {
                background: linear-gradient(135deg, #6C2BD9 0%, #7C3AED 100%);
                box-shadow: 0 4px 20px rgba(108,43,217,0.2);
                position: sticky; top: 0; z-index: 1000;
                padding: 0 28px; height: 72px;
                display: flex; align-items: center;
            }
            .adm-d-nav-container { width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 20px; }
            .adm-d-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #FFFFFF; }
            .adm-d-brand:hover { color: #FFFFFF; }
            .adm-d-brand-logo { font-size: 1.8rem; line-height: 1; }
            .adm-d-brand-text { font-family: 'Kanit', sans-serif; font-size: 1.45rem; font-weight: 700; color: #FFFFFF; letter-spacing: -0.3px; white-space: nowrap; }
            .adm-d-brand-badge { background: rgba(255,255,255,0.2); color: #FCD34D; font-size: 0.82rem; padding: 3px 10px; border-radius: 8px; font-weight: 600; margin-left: 6px; }
            .adm-d-nav-center { flex: 1; max-width: 460px; }
            .adm-d-search-box { position: relative; width: 100%; }
            .adm-d-search-box .search-icon { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); color: rgba(255,255,255,0.75); font-size: 1.05rem; }
            .adm-d-search-input { width: 100%; background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.3); border-radius: 999px; padding: 9px 16px 9px 44px; color: #FFFFFF; font-size: 0.9rem; outline: none; transition: all 0.2s ease; }
            .adm-d-search-input::placeholder { color: rgba(255,255,255,0.75); }
            .adm-d-search-input:focus { background: rgba(255,255,255,0.28); border-color: #FFFFFF; box-shadow: 0 0 0 3px rgba(255,255,255,0.25); }
            .adm-d-nav-right { display: flex; align-items: center; gap: 18px; }
            .adm-d-notif-btn { position: relative; color: #FFFFFF; font-size: 1.3rem; width: 42px; height: 42px; border-radius: 50%; background: rgba(255,255,255,0.15); display: flex; align-items: center; justify-content: center; transition: background 0.2s ease; cursor: pointer; border: none; outline: none; }
            .adm-d-notif-btn:hover { background: rgba(255,255,255,0.28); color: #FFFFFF; }
            .adm-d-notif-badge { position: absolute; top: 2px; right: 2px; background: #EF4444; color: #FFFFFF; font-size: 0.68rem; font-weight: 800; min-width: 18px; height: 18px; border-radius: 999px; display: none; align-items: center; justify-content: center; border: 2px solid #6C2BD9; }
            #admin-notif-wrap { position: relative; }
            #admin-notif-dropdown { display:none; position:absolute; top:calc(100% + 14px); right:0; width:340px; background:#fff; border-radius:18px; box-shadow:0 20px 50px rgba(0,0,0,0.18),0 4px 12px rgba(108,43,217,0.08); border:1px solid #EDE9FE; z-index:9999; overflow:hidden; animation:notifSlideDown 0.22s cubic-bezier(0.16,1,0.3,1); }
            @keyframes notifSlideDown { from{opacity:0;transform:translateY(-10px);} to{opacity:1;transform:translateY(0);} }
            .admin-notif-dropdown-header { display:flex; align-items:center; justify-content:space-between; padding:14px 18px; background:linear-gradient(135deg,#F3E8FF,#EDE9FE); border-bottom:1px solid #DDD6FE; }
            .admin-notif-dropdown-title { font-size:0.9rem; font-weight:800; color:#1e1b4b; display:flex; align-items:center; gap:6px; margin:0; }
            .admin-notif-clear-btn { font-size:0.72rem; color:#7C3AED; background:none; border:none; cursor:pointer; font-weight:600; padding:0; font-family:'Prompt',sans-serif; }
            #admin-notif-list { max-height:320px; overflow-y:auto; }
            .admin-notif-dropdown-footer { padding:12px 18px; border-top:1px solid #F3E8FF; text-align:center; }
            .admin-notif-view-all { display:inline-block; background:linear-gradient(135deg,#7C3AED,#6C2BD9); color:#fff; border-radius:10px; padding:8px 20px; font-size:0.82rem; font-weight:700; text-decoration:none; }
            .admin-notif-view-all:hover { opacity:0.88; color:#fff; }
            .adm-d-profile-dropdown { display: flex; align-items: center; gap: 10px; cursor: pointer; background: rgba(255,255,255,0.12); padding: 5px 14px 5px 6px; border-radius: 999px; border: 1px solid rgba(255,255,255,0.2); transition: background 0.2s ease; }
            .adm-d-profile-dropdown:hover { background: rgba(255,255,255,0.22); }
            .adm-d-avatar { width: 36px; height: 36px; border-radius: 50%; background: #FCD34D; color: #1E1B4B; font-weight: 800; display: flex; align-items: center; justify-content: center; font-size: 1rem; box-shadow: 0 2px 8px rgba(0,0,0,0.15); }
            .adm-d-user-info { display: flex; flex-direction: column; }
            .adm-d-user-name { font-size: 0.88rem; font-weight: 700; color: #FFFFFF; line-height: 1.2; }
            .adm-d-user-role { font-size: 0.72rem; color: rgba(255,255,255,0.8); font-weight: 400; }
            .adm-d-drop-icon { color: rgba(255,255,255,0.8); font-size: 0.8rem; }
            .adm-d-layout { display: flex; flex: 1; min-height: calc(100vh - 72px); }
            .adm-d-sidebar { width: 260px; background: #FFFFFF; border-right: 1px solid #EDE9FE; display: flex; flex-direction: column; justify-content: space-between; padding: 24px 16px; box-shadow: 4px 0 20px rgba(108,43,217,0.03); flex-shrink: 0; }
            .adm-d-sidebar-menu { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 6px; }
            .adm-d-menu-item a { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-radius: 14px; text-decoration: none; color: #64748B; font-size: 0.95rem; font-weight: 500; transition: all 0.2s ease; }
            .adm-d-menu-item a i { font-size: 1.2rem; width: 24px; text-align: center; color: #94A3B8; transition: color 0.2s ease; }
            .adm-d-menu-item a:hover { background: #F5F3FF; color: #7C3AED; }
            .adm-d-menu-item a:hover i { color: #7C3AED; }
            .adm-d-menu-item.active a { background: #F3E8FF; color: #7C3AED; font-weight: 700; }
            .adm-d-menu-item.active a i { color: #7C3AED; }
            .adm-d-menu-badge { margin-left: auto; background: #EF4444; color: #FFFFFF; font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; }
            .adm-d-menu-badge:empty { display: none !important; }
            .adm-d-main-wrapper { flex: 1; display: flex; flex-direction: column; min-width: 0; background: #F5F3FF; }
            .adm-d-main-content { padding: 28px 32px; flex: 1; }
        }
    </style>
</head>
<body class="bg-light">

    <!-- ============================================================
         DESKTOP LAYOUT (>= 768px) — UNCHANGED
         ============================================================ -->
    <div class="adm-desktop-only">
    <!-- Top Navbar -->
    <header class="adm-d-navbar">
        <div class="adm-d-nav-container">
            <div class="adm-d-nav-left">
                <a href="admin_dashboard.php" class="adm-d-brand">
                    <span class="adm-d-brand-logo">🍔</span>
                    <span class="adm-d-brand-text">TwoFood <span class="adm-d-brand-badge">Admin</span></span>
                </a>
            </div>
            <div class="adm-d-nav-center">
                <div class="adm-d-search-box">
                    <i class="bi bi-search search-icon"></i>
                    <input type="text" placeholder="ค้นหาเมนู, หมวดหมู่, หรือรหัสสินค้า..." class="adm-d-search-input">
                </div>
            </div>
            <div class="adm-d-nav-right">
                <div id="admin-notif-wrap">
                    <button class="adm-d-notif-btn" id="admin-notif-btn" onclick="toggleAdminNotifCenter()" title="การแจ้งเตือน">
                        <i class="bi bi-bell-fill"></i>
                        <span class="adm-d-notif-badge" id="admin-notif-count-badge"></span>
                    </button>
                    <div id="admin-notif-dropdown">
                        <div class="admin-notif-dropdown-header">
                            <h6 class="admin-notif-dropdown-title"><i class="bi bi-bell-fill" style="color:#7C3AED;"></i> การแจ้งเตือน</h6>
                            <button class="admin-notif-clear-btn" onclick="clearAdminNotifHistory()">ล้างทั้งหมด</button>
                        </div>
                        <div id="admin-notif-list">
                            <div id="admin-notif-empty" style="text-align:center;padding:32px 20px;color:#94a3b8;font-size:0.85rem;">
                                <i class="bi bi-bell-slash" style="font-size:1.8rem;display:block;margin-bottom:8px;opacity:0.4;"></i>
                                ยังไม่มีการแจ้งเตือน
                            </div>
                        </div>
                        <div class="admin-notif-dropdown-footer">
                            <a href="admin_orders.php" class="admin-notif-view-all">ดูออเดอร์ทั้งหมด &rarr;</a>
                        </div>
                    </div>
                </div>
                <div class="adm-d-profile-dropdown">
                    <div class="adm-d-avatar"><?= mb_substr($_SESSION['fullname'] ?? 'แ', 0, 1, 'UTF-8'); ?></div>
                    <div class="adm-d-user-info">
                        <span class="adm-d-user-name"><?= htmlspecialchars($_SESSION['fullname'] ?? 'Admin TwoFood'); ?></span>
                        <span class="adm-d-user-role">ผู้ดูแลระบบ</span>
                    </div>
                    <i class="bi bi-chevron-down adm-d-drop-icon"></i>
                </div>
            </div>
        </div>
    </header>

    <!-- Layout Container: Sidebar + Main Content -->
    <div class="adm-d-layout">
        <aside class="adm-d-sidebar">
            <ul class="adm-d-sidebar-menu">
                <li class="adm-d-menu-item">
                    <a href="admin_dashboard.php"><i class="bi bi-house-door-fill"></i><span>หน้าหลัก</span></a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="index.php" target="_blank" style="color: #7c3aed; font-weight: 600;">
                        <i class="bi bi-shop-window" style="color: #7c3aed;"></i>
                        <span>ไปดูหน้าร้าน</span>
                        <i class="bi bi-box-arrow-up-right ms-auto small text-muted"></i>
                    </a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="admin_foods.php"><i class="bi bi-shop"></i><span>จัดการเมนูอาหาร</span></a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="admin_combo.php"><i class="bi bi-gift-fill"></i><span>จัดเซ็ตสุดคุ้ม</span></a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="admin_orders.php" target="_blank">
                        <i class="bi bi-box-arrow-up-right" style="color:#f59e0b;"></i>
                        <span>ระบบออเดอร์แม่ค้า</span>
                        <span class="badge bg-warning text-dark rounded-pill ms-auto fw-bold" style="font-size:0.65rem;">แม่ค้า</span>
                    </a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="admin_inbox.php">
                        <i class="bi bi-chat-dots-fill" style="color:#8b5cf6;"></i>
                        <span>กล่องข้อความลูกค้า</span>
                        <span class="chat-unread-dot admin-inbox-badge badge bg-danger rounded-pill ms-auto fw-bold" style="display:none; font-size:0.65rem;">0</span>
                    </a>
                </li>
                <li class="adm-d-menu-item active">
                    <a href="admin_students.php"><i class="bi bi-people-fill"></i><span>จัดการผู้ใช้</span></a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="admin_finance.php"><i class="bi bi-bar-chart-line-fill"></i><span>รายงานและสถิติ</span></a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="admin_qrcode.php"><i class="bi bi-qr-code-scan"></i><span>สร้าง QR Code</span></a>
                </li>
                <li class="adm-d-menu-item">
                    <a href="javascript:void(0);" class="adm-sidebar-notif-btn" onclick="toggleAdminNotifCenter(event);"><i class="bi bi-bell-fill"></i><span>แจ้งเตือน</span><span class="adm-d-menu-badge"></span></a>
                </li>
            </ul>
        </aside>

        <div class="adm-d-main-wrapper">
            <main class="adm-d-main-content">

                <?= $message; ?>

                <!-- Page Header -->
                <div class="std-page-header">
                    <div class="std-page-header-left">
                        <div class="std-page-icon"><i class="bi bi-people-fill"></i></div>
                        <div>
                            <h1 class="std-page-title">รายชื่อสมาชิกทั้งหมด</h1>
                            <p class="std-page-subtitle">ตรวจสอบเบอร์โทรศัพท์ และสถานะการใช้งานของสมาชิก</p>
                        </div>
                    </div>
                    <div class="std-header-actions">
                        <button class="std-btn-add" onclick="alert('ฟีเจอร์เพิ่มสมาชิกกำลังพัฒนา')"><i class="bi bi-plus-lg"></i> เพิ่มสมาชิก</button>
                        <a href="admin_dashboard.php" class="std-btn-back"><i class="bi bi-arrow-left"></i> กลับ Dashboard</a>
                    </div>
                </div>

                <!-- Main Content Card -->
                <div class="std-content-card">

                    <!-- Search + Filter Toolbar -->
                    <div class="std-toolbar">
                        <div class="std-search-wrap">
                            <i class="bi bi-search"></i>
                            <input type="text" class="std-search-input" id="stdSearchInput"
                                   placeholder="ค้นหาชื่อ, เบอร์โทรศัพท์ หรืออีเมล...">
                        </div>
                        <i class="bi bi-funnel std-filter-icon"></i>
                        <select class="std-filter-select" id="stdFilterStatus">
                            <option value="all">ทั้งหมด</option>
                            <option value="approved">ใช้งานได้ปกติ</option>
                            <option value="rejected">ถูกระงับ</option>
                        </select>
                    </div>

                    <!-- Table Header -->
                    <div class="std-table-header">
                        <div class="std-table-title">
                            <i class="bi bi-person-lines-fill"></i>
                            สมาชิกในระบบ
                        </div>
                        <span class="std-count-badge"><?= count($students); ?> คน</span>
                    </div>

                    <!-- Table -->
                    <div style="overflow-x: auto;">
                        <table class="std-table" id="stdTable">
                            <thead>
                                <tr>
                                    <th style="width:56px;">#</th>
                                    <th>ชื่อ-นามสกุล / ชื่อผู้รับ</th>
                                    <th>เบอร์โทรศัพท์</th>
                                    <th style="text-align:center;">สถานะใช้งาน</th>
                                    <th style="text-align:center; width:220px;">การจัดการ</th>
                                </tr>
                            </thead>
                            <tbody id="stdTableBody">
                                <?php if (count($students) > 0): ?>
                                    <?php foreach ($students as $index => $student):
                                        $status = $student['status'] ?? 'approved';
                                        $isApproved = ($status === 'approved');
                                        $displayName = !empty($student['fullname']) ? $student['fullname'] : ($student['phone'] ?? $student['username']);
                                        $phone = $student['phone'] ?? $student['username'];
                                        $avatarLetter = mb_strtoupper(mb_substr($displayName, 0, 1, 'UTF-8'), 'UTF-8');
                                    ?>
                                    <tr data-name="<?= htmlspecialchars(strtolower($displayName)); ?>" data-phone="<?= htmlspecialchars($phone); ?>" data-status="<?= $status; ?>">
                                        <td><span class="std-row-num"><?= $index + 1; ?></span></td>
                                        <td>
                                            <div class="std-member-cell">
                                                <div class="std-avatar"><?= $avatarLetter; ?></div>
                                                <div class="std-member-name"><?= htmlspecialchars($displayName); ?></div>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="std-phone">
                                                <i class="bi bi-telephone-fill"></i>
                                                <?= htmlspecialchars($phone); ?>
                                            </div>
                                        </td>
                                        <td style="text-align:center;">
                                            <?php if ($isApproved): ?>
                                                <span class="std-badge-ok"><i class="bi bi-check-circle-fill"></i> ใช้งานได้ปกติ</span>
                                            <?php else: ?>
                                                <span class="std-badge-ban"><i class="bi bi-x-circle-fill"></i> ถูกระงับใช้งาน</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="text-align:center;">
                                            <div class="std-actions" style="justify-content:center;">
                                                <a href="#" class="std-btn-edit" onclick="alert('ฟีเจอร์แก้ไขสมาชิกกำลังพัฒนา'); return false;">
                                                    <i class="bi bi-pencil-fill"></i> แก้ไข
                                                </a>
                                                <?php if ($isApproved): ?>
                                                    <form method="POST" action="admin_students.php" style="display:inline;" onsubmit="return confirm('ยืนยันการระงับการใช้งานบัญชีนี้?');">
                                                        <?= csrf_field(); ?>
                                                        <input type="hidden" name="action" value="reject">
                                                        <input type="hidden" name="id" value="<?= $student['user_id']; ?>">
                                                        <button type="submit" class="std-btn-suspend border-0">
                                                            <i class="bi bi-slash-circle"></i> ระงับใช้งาน
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <form method="POST" action="admin_students.php" style="display:inline;" onsubmit="return confirm('ปลดระงับใช้งานบัญชีนี้?');">
                                                        <?= csrf_field(); ?>
                                                        <input type="hidden" name="action" value="approve">
                                                        <input type="hidden" name="id" value="<?= $student['user_id']; ?>">
                                                        <button type="submit" class="std-btn-restore border-0">
                                                            <i class="bi bi-check-lg"></i> ปลดระงับ
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5">
                                            <div class="std-empty">
                                                <i class="bi bi-people"></i>
                                                <p>ยังไม่มีสมาชิกในระบบ</p>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Footer -->
                    <div class="std-footer">&copy; <?= date('Y'); ?> TwoFood Administration Panel. All rights reserved.</div>

                </div><!-- /std-content-card -->

            </main>
        </div>
    </div><!-- /adm-d-layout -->
    </div><!-- /adm-desktop-only -->


    <!-- ============================================================
         MOBILE UI (<= 767px)
         ============================================================ -->
    <div class="adm-mobile-only">

        <!-- Offcanvas Sidebar -->
        <div class="offcanvas offcanvas-start" tabindex="-1" id="adminSidebarOffcanvas" aria-labelledby="adminSidebarLabel">
            <div class="offcanvas-header">
                <h5 class="offcanvas-title" id="adminSidebarLabel">🍔 TwoFood <span>Admin</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body">
                <div class="adm-m-menu-list">
                    <a href="admin_dashboard.php" class="adm-m-menu-item"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
                    <a href="admin_foods.php"     class="adm-m-menu-item"><i class="bi bi-card-list"></i><span>จัดการเมนูอาหาร</span></a>
                    <a href="admin_combo.php"     class="adm-m-menu-item"><i class="bi bi-gift-fill"></i><span>เซ็ตสุดคุ้ม</span></a>
                    <a href="admin_students.php"  class="adm-m-menu-item active"><i class="bi bi-people-fill"></i><span>รายชื่อสมาชิก</span></a>
                    <a href="admin_reviews.php"   class="adm-m-menu-item"><i class="bi bi-star-fill"></i><span>รีวิวจากลูกค้า</span></a>
                    <a href="logout.php"          class="adm-m-menu-item logout-item"><i class="bi bi-box-arrow-right"></i><span>ออกจากระบบ</span></a>
                </div>
            </div>
        </div>

        <!-- Mobile Header -->
        <header class="adm-m-header">
            <div class="header-left">
                <button class="btn-hamburger" type="button" data-bs-toggle="offcanvas" data-bs-target="#adminSidebarOffcanvas">
                    <i class="bi bi-list"></i>
                </button>
                <a href="admin_dashboard.php" class="brand-link">
                    <span class="brand-text">🍔 TwoFood <span>Admin</span></span>
                </a>
            </div>
            <div class="header-right" style="position: relative; display: flex; align-items: center; gap: 8px;">
                <a href="index.php" target="_blank" class="btn btn-warning rounded-pill py-1 px-2 d-flex align-items-center gap-1 shadow-sm text-decoration-none fw-bold" style="font-size: 0.72rem; color: #1e1b4b; white-space: nowrap;">
                    <i class="bi bi-shop-window"></i>
                    <span>หน้าร้าน</span>
                </a>
                <button type="button" class="btn-bell-wrap border-0 bg-transparent" id="mobileBellBtn" title="ออเดอร์" style="cursor: pointer;">
                    <i class="bi bi-bell-fill"></i>
                    <span class="bell-badge" id="mobileBellBadge" style="display: none;">0</span>
                </button>
                <div class="btn-avatar">
                    <?= mb_substr($_SESSION['fullname'] ?? 'A', 0, 1, 'UTF-8'); ?>
                </div>

                <!-- Notification Dropdown Panel for Mobile -->
                <div class="mobile-notif-dropdown" id="mobileNotifDropdown">
                    <div class="mobile-notif-header">
                        <h6 class="mobile-notif-title">
                            <i class="bi bi-bell-fill text-warning"></i> การแจ้งเตือน
                        </h6>
                        <span class="mobile-notif-tag">ออเดอร์ใหม่</span>
                    </div>
                    <div class="mobile-notif-body" id="mobileNotifBody">
                        <div class="text-center py-4 text-muted" style="font-size: 0.85rem;">
                            <i class="bi bi-arrow-repeat spin d-block mb-1" style="font-size: 1.2rem;"></i>
                            กำลังโหลดข้อมูล...
                        </div>
                    </div>
                    <div class="mobile-notif-footer">
                        <a href="admin_orders.php" class="mobile-notif-btn-all">
                            ดูออเดอร์ทั้งหมด <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                    </div>
                </div>
            </div>
        </header>

        <!-- Main Content -->
        <main style="padding: 14px 12px 0; position: relative; z-index: 1; box-sizing: border-box;">

            <?php if ($message): ?>
                <div class="alert alert-info rounded-3 py-2 px-3 mb-3 small"><?= $message; ?></div>
            <?php endif; ?>

            <!-- Title Card -->
            <div class="adm-m-title-card">
                <div class="adm-m-title-icon">
                    <i class="bi bi-people-fill"></i>
                </div>
                <div class="adm-m-title-text">
                    <h2>รายชื่อสมาชิกทั้งหมด</h2>
                    <p>ตรวจสอบเบอร์โทรศัพท์ และสถานะการใช้งานของสมาชิก</p>
                </div>
                <a href="admin_dashboard.php" class="adm-m-btn-back">
                    <i class="bi bi-arrow-left"></i> กลับ Dashboard
                </a>
            </div>

            <!-- Members Card -->
            <div class="adm-m-members-card">
                <div class="adm-m-members-header">
                    <i class="bi bi-people-fill"></i>
                    สมาชิกในระบบ (<?= count($students); ?> คน)
                </div>

                <!-- Member Cards (Mobile Card Layout) -->
                <div class="adm-m-member-list">
                <?php if (count($students) > 0): ?>
                    <?php foreach ($students as $index => $student):
                        $status = $student['status'] ?? 'approved';
                        $isApproved = ($status === 'approved');
                        $displayName = !empty($student['fullname']) ? $student['fullname'] : ($student['phone'] ?? $student['username']);
                        $phone = $student['phone'] ?? $student['username'];
                    ?>
                    <div class="adm-m-member-card">

                        <!-- Top: number + name -->
                        <div class="adm-m-card-top">
                            <div class="adm-m-member-num"><?= $index + 1; ?></div>
                            <div class="adm-m-member-name"><?= htmlspecialchars($displayName); ?></div>
                        </div>

                        <!-- Phone -->
                        <div class="adm-m-member-phone">
                            <i class="bi bi-telephone-fill"></i>
                            <?= htmlspecialchars($phone); ?>
                        </div>

                        <!-- Bottom: status + action -->
                        <div class="adm-m-card-bottom">
                            <?php if ($isApproved): ?>
                                <span class="adm-m-status-badge-ok">
                                    <i class="bi bi-check-circle-fill"></i> ใช้งานได้ปกติ
                                </span>
                                <form method="POST" action="admin_students.php" style="display:inline;" onsubmit="return confirm('ยืนยันการระงับการใช้งานบัญชีนี้?');">
                                    <?= csrf_field(); ?>
                                    <input type="hidden" name="action" value="reject">
                                    <input type="hidden" name="id" value="<?= $student['user_id']; ?>">
                                    <button type="submit" class="adm-m-action-reject border-0">
                                        <i class="bi bi-slash-circle"></i> ระงับใช้งาน
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="adm-m-status-badge-ban">
                                    <i class="bi bi-x-circle-fill"></i> ถูกระงับ
                                </span>
                                <form method="POST" action="admin_students.php" style="display:inline;" onsubmit="return confirm('ปลดระงับใช้งานบัญชีนี้?');">
                                    <?= csrf_field(); ?>
                                    <input type="hidden" name="action" value="approve">
                                    <input type="hidden" name="id" value="<?= $student['user_id']; ?>">
                                    <button type="submit" class="adm-m-action-approve border-0">
                                        <i class="bi bi-check-lg"></i> ปลดระงับ
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>

                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="text-center py-5 text-muted small">
                        <i class="bi bi-people fs-1 d-block mb-2 opacity-25"></i>
                        ยังไม่มีสมาชิกในระบบ
                    </div>
                <?php endif; ?>
                </div>
            </div>

        </main>

        <!-- Bottom Navigation (5 items) -->
        <nav class="adm-m-bottom-nav">
            <a href="admin_dashboard.php" class="adm-m-nav-item">
                <i class="bi bi-bar-chart-line-fill"></i>
                <span>Dashboard</span>
            </a>
            <a href="admin_foods.php" class="adm-m-nav-item">
                <i class="bi bi-card-list"></i>
                <span>จัดการเมนู</span>
            </a>
            <a href="admin_inbox.php?mode=admin" class="adm-m-nav-item position-relative">
                <i class="bi bi-chat-dots-fill"></i>
                <span>แชทลูกค้า</span>
                <span class="chat-unread-dot admin-inbox-badge position-absolute top-1 start-50 translate-middle badge rounded-pill bg-danger" style="display:none; font-size:0.6rem;">0</span>
            </a>
            <a href="admin_students.php" class="adm-m-nav-item active">
                <i class="bi bi-people-fill"></i>
                <span>ผู้ใช้/สมาชิก</span>
            </a>
            <a href="index.php" target="_blank" class="adm-m-nav-item" style="color: #f59e0b;">
                <i class="bi bi-shop-window"></i>
                <span style="font-weight: 700;">ไปหน้าร้าน</span>
            </a>
        </nav>

    </div><!-- /adm-mobile-only -->

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/admin-notifications.js"></script>
    <script>
    // Desktop search + filter
    (function() {
        const searchInput = document.getElementById('stdSearchInput');
        const filterSelect = document.getElementById('stdFilterStatus');
        const rows = document.querySelectorAll('#stdTableBody tr[data-name]');
        function applyFilter() {
            const q = (searchInput ? searchInput.value.toLowerCase() : '');
            const f = (filterSelect ? filterSelect.value : 'all');
            rows.forEach(function(row) {
                const name = row.getAttribute('data-name') || '';
                const phone = row.getAttribute('data-phone') || '';
                const status = row.getAttribute('data-status') || '';
                const matchQ = !q || name.includes(q) || phone.includes(q);
                const matchF = f === 'all' || status === f;
                row.style.display = (matchQ && matchF) ? '' : 'none';
            });
        }
        if (searchInput) searchInput.addEventListener('input', applyFilter);
        if (filterSelect) filterSelect.addEventListener('change', applyFilter);
    })();
    </script>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const mobileBellBtn = document.getElementById('mobileBellBtn');
        const mobileBellBadge = document.getElementById('mobileBellBadge');
        const mobileNotifDropdown = document.getElementById('mobileNotifDropdown');
        const mobileNotifBody = document.getElementById('mobileNotifBody');

        if (!mobileBellBtn || !mobileNotifDropdown) return;

        let lastReadOrderId = parseInt(localStorage.getItem('mobile_last_read_order_id') || '0', 10);
        let cachedOrders = [];
        let isPanelOpen = false;

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function renderOrdersList(orders) {
            if (!orders || orders.length === 0) {
                mobileNotifBody.innerHTML = `
                    <div class="text-center py-4 text-muted" style="font-size: 0.85rem;">
                        <i class="bi bi-bell-slash fs-3 d-block mb-2 text-secondary"></i>
                        ไม่มีออเดอร์ใหม่
                    </div>
                `;
                return;
            }

            let html = '';
            orders.forEach(ord => {
                const isUnread = ord.order_id > lastReadOrderId;
                const bgClass = isUnread ? 'unread' : 'read';

                html += `
                    <div class="mobile-order-card ${bgClass}">
                        <div class="mobile-order-card-header">
                            <span>🛎️ ออเดอร์ใหม่ #${ord.order_id}</span>
                            <span class="mobile-order-card-time">${escapeHtml(ord.time_str || '')}</span>
                        </div>
                        <div class="mobile-order-card-detail">
                            <div><strong>ลูกค้า:</strong> ${escapeHtml(ord.customer_name)}</div>
                            <div><strong>รายการ:</strong> ${escapeHtml(ord.items_summary)}</div>
                            <div><strong>ยอดรวม:</strong> <span style="color:#DC2626; font-weight:700;">฿${ord.total_amount}</span></div>
                            <div style="margin-top:4px;">
                                <strong>สถานะ:</strong> <span class="mobile-order-status-badge">${escapeHtml(ord.status)}</span>
                            </div>
                        </div>
                    </div>
                `;
            });
            mobileNotifBody.innerHTML = html;
        }

        function fetchMobileNotifications() {
            if (window.innerWidth > 767) return;

            fetch('api_check_new_orders.php', { cache: 'no-store' })
                .then(res => res.json())
                .then(data => {
                    if (!data || !data.success) return;
                    cachedOrders = data.orders || [];

                    let unreadCount = cachedOrders.filter(o => o.order_id > lastReadOrderId).length;

                    if (isPanelOpen) {
                        if (cachedOrders.length > 0) {
                            const maxId = Math.max(...cachedOrders.map(o => o.order_id));
                            if (maxId > lastReadOrderId) {
                                lastReadOrderId = maxId;
                                localStorage.setItem('mobile_last_read_order_id', maxId);
                            }
                        }
                        unreadCount = 0;
                    }

                    if (unreadCount > 0) {
                        mobileBellBadge.textContent = unreadCount > 99 ? '99+' : unreadCount;
                        mobileBellBadge.style.display = 'flex';
                        mobileBellBtn.classList.add('bell-shaking');
                    } else {
                        mobileBellBadge.style.display = 'none';
                        mobileBellBtn.classList.remove('bell-shaking');
                    }

                    renderOrdersList(cachedOrders);
                })
                .catch(err => console.warn('Mobile notification fetch error:', err));
        }

        mobileBellBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const isOpen = mobileNotifDropdown.style.display === 'block';
            if (isOpen) {
                mobileNotifDropdown.style.display = 'none';
                isPanelOpen = false;
            } else {
                mobileNotifDropdown.style.display = 'block';
                isPanelOpen = true;

                if (cachedOrders.length > 0) {
                    const maxId = Math.max(...cachedOrders.map(o => o.order_id));
                    if (maxId > lastReadOrderId) {
                        lastReadOrderId = maxId;
                        localStorage.setItem('mobile_last_read_order_id', maxId);
                    }
                }
                mobileBellBadge.style.display = 'none';
                mobileBellBtn.classList.remove('bell-shaking');

                renderOrdersList(cachedOrders);
            }
        });

        document.addEventListener('click', (e) => {
            if (!mobileNotifDropdown.contains(e.target) && !mobileBellBtn.contains(e.target)) {
                mobileNotifDropdown.style.display = 'none';
                isPanelOpen = false;
            }
        });

        fetchMobileNotifications();
        setInterval(fetchMobileNotifications, 6000);
    });
    </script>
    <script src="assets/js/chat.js"></script>
</body>
</html>