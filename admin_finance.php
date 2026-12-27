<?php
require_once __DIR__ . '/auth_check.php';
require_admin();
require_once 'condb.php';

$allowed_periods = ['today', 'week', '7days', 'month', '30days', 'custom', 'all'];
$period = strtolower(trim($_GET['period'] ?? 'today'));
if (!in_array($period, $allowed_periods, true)) {
    $period = 'today';
}

$start_date_input = trim($_GET['start_date'] ?? '');
$end_date_input   = trim($_GET['end_date'] ?? '');
$params           = [];
$where_date       = "";

switch ($period) {
    case 'today':
        $where_date = "AND CAST(o.created_at AS DATE) = CURRENT_DATE";
        $period_label = 'วันนี้';
        break;
        
    case 'week':
    case '7days':
        $where_date = "AND o.created_at >= CURRENT_DATE - INTERVAL '7 days'";
        $period_label = '7 วันล่าสุด';
        $period = 'week';
        break;
    case 'month':
    case '30days':
        $where_date = "AND o.created_at >= CURRENT_DATE - INTERVAL '30 days'";
        $period_label = '30 วันล่าสุด';
        $period = 'month';
        break;
    case 'custom':
        // ตรวจสอบรูปแบบวันที่ YYYY-MM-DD อย่างปลอดภัย
        $d_start = DateTime::createFromFormat('Y-m-d', $start_date_input);
        $d_end   = DateTime::createFromFormat('Y-m-d', $end_date_input);

        if ($d_start && $d_start->format('Y-m-d') === $start_date_input &&
            $d_end && $d_end->format('Y-m-d') === $end_date_input) {
            $where_date = "AND CAST(o.created_at AS DATE) BETWEEN :start_date AND :end_date";
            $params = [
                ':start_date' => $start_date_input,
                ':end_date'   => $end_date_input,
            ];
            $period_label = $d_start->format('d/m/Y') . ' - ' . $d_end->format('d/m/Y');
        } else {
            $where_date = "";
            $period_label = 'กำหนดเอง';
        }
        break;
    default:
        $where_date = "";
        $period_label = 'ทั้งหมด';
        $period = 'all';
        break;
}

$stmt_total = $conn->prepare("SELECT SUM(total_amount) FROM orders o WHERE o.status NOT IN ('cancelled') $where_date");
$stmt_total->execute($params);
$period_total = (float)($stmt_total->fetchColumn() ?? 0);

$stmt_cnt = $conn->prepare("SELECT COUNT(*) FROM orders o WHERE 1=1 $where_date");
$stmt_cnt->execute($params);
$period_orders = (int)($stmt_cnt->fetchColumn() ?? 0);

$stmt_cnt_done = $conn->prepare("SELECT COUNT(*) FROM orders o WHERE o.status = 'completed' $where_date");
$stmt_cnt_done->execute($params);
$period_done = (int)($stmt_cnt_done->fetchColumn() ?? 0);

$stmt_cnt_cancel = $conn->prepare("SELECT COUNT(*) FROM orders o WHERE o.status = 'cancelled' $where_date");
$stmt_cnt_cancel->execute($params);
$period_cancelled = (int)($stmt_cnt_cancel->fetchColumn() ?? 0);

$stmt_by_status = $conn->prepare("SELECT status, COUNT(*) as cnt, SUM(total_amount) as total FROM orders o WHERE 1=1 $where_date GROUP BY status ORDER BY cnt DESC");
$stmt_by_status->execute($params);
$by_status = $stmt_by_status->fetchAll(PDO::FETCH_ASSOC);

$stmt_daily = $conn->query("SELECT TO_CHAR(created_at, 'DD/MM') as day_label, SUM(total_amount) as total, COUNT(*) as cnt FROM orders WHERE status NOT IN ('cancelled') AND created_at >= CURRENT_DATE - INTERVAL '30 days' GROUP BY CAST(created_at AS DATE), TO_CHAR(created_at, 'DD/MM') ORDER BY CAST(created_at AS DATE) ASC");
$daily_data = $stmt_daily->fetchAll(PDO::FETCH_ASSOC);

$stmt_orders = $conn->prepare("SELECT o.order_id, o.status, o.total_amount, o.created_at, COALESCE(u.fullname, o.customer_name, 'ลูกค้าทั่วไป') AS customer_name FROM orders o LEFT JOIN users u ON o.user_id = u.user_id WHERE 1=1 $where_date ORDER BY o.created_at DESC LIMIT 50");
$stmt_orders->execute($params);
$orders_list = $stmt_orders->fetchAll(PDO::FETCH_ASSOC);

$stmt_top = $conn->prepare("SELECT f.food_name, SUM(od.quantity) as qty, SUM(od.quantity * od.price) as revenue FROM order_details od JOIN foods f ON od.food_id = f.food_id JOIN orders o ON od.order_id = o.order_id WHERE o.status NOT IN ('cancelled') $where_date GROUP BY od.food_id, f.food_name ORDER BY revenue DESC LIMIT 5");
$stmt_top->execute($params);
$top_foods = $stmt_top->fetchAll(PDO::FETCH_ASSOC);

$status_labels = [
    'pending'   => ['label' => '⏳ รอดำเนินการ', 'color' => '#f59e0b', 'badge' => 's-pending'],
    'paid'      => ['label' => '💳 รอตรวจสลิป',  'color' => '#6366f1', 'badge' => 's-paid'],
    'cooking'   => ['label' => '🍳 กำลังทำ',     'color' => '#3b82f6', 'badge' => 's-cooking'],
    'completed' => ['label' => '✅ เสร็จแล้ว',   'color' => '#10b981', 'badge' => 's-completed'],
    'cancelled' => ['label' => '❌ ยกเลิก',      'color' => '#ef4444', 'badge' => 's-cancelled'],
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>💰 สรุปการเงิน & รายละเอียดยอดขาย - TwoFood Admin</title>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
* { font-family: 'Prompt', sans-serif; }

/* ============================================================
   RESPONSIVE VIEW SWITCHING (Desktop >= 768px / Mobile <= 767px)
   ============================================================ */
.adm-desktop-only { display: block; }
.adm-mobile-only  { display: none; }

/* Desktop Styles (ORIGINAL 100% UNTOUCHED) */
body { background: #f0f4f8; min-height: 100vh; }
.finance-topbar { background: linear-gradient(135deg, #0f172a, #1e293b); color: #fff; padding: 14px 0; position: sticky; top: 0; z-index: 999; box-shadow: 0 4px 16px rgba(0,0,0,.25); }
.topbar-brand { font-size: 1.1rem; font-weight: 800; color: #fff; text-decoration: none; display: flex; align-items: center; gap: 8px; }
.topbar-brand:hover { color: #fbbf24; }
.period-btn { padding: 7px 18px; border-radius: 999px; border: 1.5px solid #e2e8f0; background: #ffffff; color: #475569; font-size: .82rem; font-weight: 600; cursor: pointer; transition: all .2s; font-family: 'Prompt', sans-serif; text-decoration: none; display: inline-block; box-shadow: 0 2px 6px rgba(0,0,0,.04); }
.period-btn:hover { background: #f8fafc; color: #0f172a; border-color: #cbd5e1; transform: translateY(-1px); }
.period-btn.active { background: #ef4444; border-color: #ef4444; color: #fff; box-shadow: 0 4px 14px rgba(239,68,68,.35); font-weight: 700; }
.stat-card { background: #fff; border-radius: 20px; padding: 22px 20px; box-shadow: 0 4px 16px rgba(0,0,0,.06); border: 1.5px solid #f1f5f9; transition: transform .2s, box-shadow .2s; }
.stat-card:hover { transform: translateY(-3px); box-shadow: 0 8px 24px rgba(0,0,0,.1); }
.stat-icon { width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; margin-bottom: 10px; }
.stat-icon.green { background: #d1fae5; color: #059669; }
.stat-icon.blue  { background: #dbeafe; color: #2563eb; }
.stat-icon.orange{ background: #fed7aa; color: #ea580c; }
.stat-icon.red   { background: #fee2e2; color: #dc2626; }
.stat-value { font-size: 1.85rem; font-weight: 800; color: #0f172a; line-height: 1.1; }
.stat-label { font-size: .78rem; color: #64748b; font-weight: 600; margin-bottom: 4px; }
.chart-card { background: #fff; border-radius: 20px; padding: 20px 22px; box-shadow: 0 4px 16px rgba(0,0,0,.06); border: 1.5px solid #f1f5f9; }
.chart-title { font-size: .95rem; font-weight: 700; color: #0f172a; margin-bottom: 16px; display: flex; align-items: center; gap: 8px; }
.order-table th { font-size: .76rem; font-weight: 700; color: #64748b; border-bottom: 2px solid #f1f5f9; padding: 9px 12px; background: #f8fafc; }
.order-table td { font-size: .83rem; padding: 9px 12px; vertical-align: middle; border-bottom: 1px solid #f8fafc; }
.order-table tr:hover td { background: #fafbfc; }
.sbadge { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 999px; font-size: .7rem; font-weight: 700; }
.s-pending   { background: #fef3c7; color: #92400e; }
.s-paid      { background: #ede9fe; color: #6d28d9; }
.s-cooking   { background: #dbeafe; color: #1e40af; }
.s-completed { background: #d1fae5; color: #065f46; }
.s-cancelled { background: #fee2e2; color: #991b1b; }
.food-bar-row { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.food-bar-label { font-size: .82rem; font-weight: 600; min-width: 110px; color: #334155; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.food-bar-track { flex: 1; background: #f1f5f9; border-radius: 999px; height: 9px; overflow: hidden; }
.food-bar-fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #ef4444, #f97316); }
.food-bar-val { font-size: .76rem; color: #64748b; font-weight: 600; white-space: nowrap; min-width: 60px; text-align: right; }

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

@media (max-width: 767px) {
    .adm-desktop-only { display: none !important; }
    .adm-mobile-only  { display: block !important; }

    body {
        background-color: #f4f6fc !important;
        font-family: 'Prompt', sans-serif;
        overflow-x: hidden;
        margin: 0;
        padding: 0;
    }

    /* Mobile Header Styles */
    .adm-m-header {
        background: linear-gradient(135deg, #2563eb, #7c3aed, #db2777);
        padding: 12px 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        position: sticky;
        top: 0;
        z-index: 1040;
        box-shadow: 0 4px 18px rgba(124,58,237,0.25);
        box-sizing: border-box;
    }
    .adm-m-header .header-left {
        display: flex; align-items: center; gap: 10px; min-width: 0;
    }
    .adm-m-header .btn-hamburger {
        background: rgba(255,255,255,0.2); border: none; color: #fff;
        border-radius: 10px; width: 36px; height: 36px;
        display: flex; align-items: center; justify-content: center;
        font-size: 1.3rem; line-height: 1; flex-shrink: 0; cursor: pointer;
    }
    .adm-m-header .brand-link {
        display: flex; align-items: center; gap: 6px; text-decoration: none; min-width: 0;
    }
    .adm-m-header .brand-text {
        font-size: 1.15rem; font-weight: 700; color: #fff; letter-spacing: -0.3px; white-space: nowrap;
    }
    .adm-m-header .brand-text span { color: #FCD34D; }
    .adm-m-header .header-right {
        display: flex; align-items: center; gap: 10px; flex-shrink: 0; position: relative;
    }
    .adm-m-header .btn-bell-wrap {
        position: relative; color: #fff; font-size: 1.25rem; text-decoration: none; padding: 4px; line-height: 1;
        display: flex; align-items: center; justify-content: center; background: transparent; border: none;
    }
    .adm-m-header .bell-badge {
        position: absolute; top: -2px; right: -2px;
        background: #ef4444; color: #fff; font-size: 0.58rem; font-weight: 800;
        min-width: 15px; height: 15px; border-radius: 999px;
        display: flex; align-items: center; justify-content: center; padding: 0 3px;
    }
    .adm-m-header .btn-avatar {
        width: 34px; height: 34px; background: #FCD34D; color: #1e1b4b;
        border-radius: 50%; font-weight: 800;
        display: flex; align-items: center; justify-content: center;
        font-size: 0.9rem; text-decoration: none;
        box-shadow: 0 2px 8px rgba(252,211,77,0.4); flex-shrink: 0;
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

    /* Offcanvas Sidebar */
    #adminSidebarOffcanvas.offcanvas {
        background: #0f172a !important; color: #ffffff !important;
        width: 285px !important;
        box-shadow: 10px 0 30px rgba(0,0,0,0.5); z-index: 1090 !important;
    }
    #adminSidebarOffcanvas .offcanvas-header {
        padding: 18px 20px; background: #0f172a;
        border-bottom: 1px solid rgba(255,255,255,0.1) !important;
    }
    #adminSidebarOffcanvas .offcanvas-title {
        font-size: 1.15rem; font-weight: 700; color: #fff; margin: 0;
    }
    #adminSidebarOffcanvas .offcanvas-title span { color: #FCD34D; }
    #adminSidebarOffcanvas .adm-m-menu-list {
        display: flex; flex-direction: column; gap: 4px; padding: 14px 10px;
    }
    #adminSidebarOffcanvas .adm-m-menu-item {
        display: flex; align-items: center; gap: 14px; padding: 12px 16px;
        border-radius: 12px; color: #94a3b8; text-decoration: none;
        font-weight: 600; font-size: 0.95rem; transition: all 0.2s ease;
    }
    #adminSidebarOffcanvas .adm-m-menu-item:hover,
    #adminSidebarOffcanvas .adm-m-menu-item.active {
        background: rgba(255,255,255,0.1); color: #ffffff;
    }
    #adminSidebarOffcanvas .adm-m-menu-item.active i { color: #FCD34D; }

    /* Content Area */
    .adm-m-content {
        padding: 16px 14px 40px;
        box-sizing: border-box;
    }

    /* Back Button & Page Header */
    .adm-m-page-nav {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 12px;
    }
    .adm-m-back-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #ffffff;
        color: #4338ca;
        font-weight: 700;
        font-size: 0.82rem;
        padding: 8px 16px;
        border-radius: 999px;
        text-decoration: none;
        box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        border: 1px solid rgba(226,232,240,0.8);
        transition: all 0.2s ease;
    }
    .adm-m-back-btn:active {
        transform: scale(0.96);
    }

    .adm-m-page-title-box {
        margin-bottom: 16px;
    }
    .adm-m-page-title-box h2 {
        font-size: 1.25rem;
        font-weight: 800;
        color: #1e1b4b;
        margin: 0 0 2px 0;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .adm-m-page-title-box p {
        font-size: 0.8rem;
        color: #64748b;
        margin: 0;
    }

    /* Total Sales Hero Card */
    .adm-m-sales-hero-card {
        background: #ffffff;
        border-radius: 20px;
        padding: 20px 18px;
        box-shadow: 0 4px 18px rgba(0,0,0,0.03);
        display: flex;
        align-items: center;
        gap: 16px;
        margin-bottom: 16px;
        border: 1px solid rgba(226,232,240,0.8);
    }
    .adm-m-sales-hero-icon {
        width: 54px;
        height: 54px;
        background: #d1fae5;
        color: #059669;
        border-radius: 16px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.7rem;
        flex-shrink: 0;
    }
    .adm-m-sales-hero-info {
        min-width: 0;
        flex-grow: 1;
    }
    .adm-m-sales-hero-lbl {
        font-size: 0.82rem;
        font-weight: 700;
        color: #64748b;
        margin-bottom: 2px;
    }
    .adm-m-sales-hero-val {
        font-size: 2.1rem;
        font-weight: 800;
        color: #059669;
        line-height: 1.1;
        word-break: break-word;
    }

    /* Period Selector Section */
    .adm-m-period-sec {
        background: #ffffff;
        border-radius: 20px;
        padding: 16px;
        box-shadow: 0 4px 18px rgba(0,0,0,0.03);
        margin-bottom: 16px;
        border: 1px solid rgba(226,232,240,0.8);
    }
    .adm-m-period-title {
        font-size: 0.85rem;
        font-weight: 700;
        color: #1e1b4b;
        margin-bottom: 12px;
        display: flex;
        align-items: center;
        gap: 6px;
    }
    .adm-m-period-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 8px;
    }
    .adm-m-period-btn {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 10px 12px;
        border-radius: 14px;
        font-size: 0.82rem;
        font-weight: 700;
        text-decoration: none;
        transition: all 0.2s ease;
        border: 1.5px solid #ddd6fe;
        background: #ffffff;
        color: #6d28d9;
        box-sizing: border-box;
        cursor: pointer;
    }
    .adm-m-period-btn.active {
        background: linear-gradient(135deg, #7c3aed, #2563eb) !important;
        color: #ffffff !important;
        border-color: transparent !important;
        box-shadow: 0 4px 14px rgba(124,58,237,0.3);
    }

    /* 4-Stat Cards Grid (2 Cols) */
    .adm-m-stats-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 10px;
        margin-bottom: 16px;
    }
    @media (max-width: 350px) {
        .adm-m-stats-grid {
            grid-template-columns: 1fr;
        }
    }
    .adm-m-stat-card {
        background: #ffffff;
        border-radius: 18px;
        padding: 14px 12px;
        box-shadow: 0 4px 16px rgba(0,0,0,0.03);
        border: 1px solid rgba(226,232,240,0.8);
        display: flex;
        flex-direction: column;
        justify-content: space-between;
    }
    .adm-m-stat-card-hdr {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 8px;
    }
    .adm-m-stat-ic {
        width: 32px;
        height: 32px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.1rem;
        flex-shrink: 0;
    }
    .adm-m-stat-ic.green { background: #d1fae5; color: #059669; }
    .adm-m-stat-ic.blue  { background: #dbeafe; color: #2563eb; }
    .adm-m-stat-ic.orange{ background: #fed7aa; color: #ea580c; }
    .adm-m-stat-ic.red   { background: #fee2e2; color: #dc2626; }
    .adm-m-stat-lbl {
        font-size: 0.74rem;
        font-weight: 700;
        color: #64748b;
        line-height: 1.2;
    }
    .adm-m-stat-val {
        font-size: 1.3rem;
        font-weight: 800;
        color: #0f172a;
        line-height: 1.1;
        word-break: break-word;
    }

    /* Mobile Daily Revenue Chart Card */
    .adm-m-chart-card {
        background: #ffffff;
        border-radius: 20px;
        padding: 16px;
        box-shadow: 0 4px 18px rgba(0,0,0,0.03);
        margin-bottom: 16px;
        border: 1px solid rgba(226,232,240,0.8);
    }
    .adm-m-chart-hdr {
        font-size: 0.9rem;
        font-weight: 700;
        color: #1e1b4b;
        margin-bottom: 12px;
        display: flex;
        align-items: center;
        gap: 6px;
    }
    .adm-m-chart-wrapper {
        position: relative;
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    /* Orders Sales Transaction List */
    .adm-m-orders-sec {
        margin-bottom: 20px;
    }
    .adm-m-orders-hdr {
        font-size: 0.95rem;
        font-weight: 800;
        color: #1e1b4b;
        margin-bottom: 12px;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .adm-m-order-card-item {
        background: #ffffff;
        border-radius: 18px;
        padding: 14px 16px;
        box-shadow: 0 4px 16px rgba(0,0,0,0.03);
        margin-bottom: 10px;
        border: 1px solid rgba(226,232,240,0.8);
    }
    .adm-m-order-card-hdr {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding-bottom: 8px;
        margin-bottom: 8px;
        border-bottom: 1px dashed #e2e8f0;
    }
    .adm-m-order-id {
        font-size: 0.88rem;
        font-weight: 800;
        color: #4338ca;
        background: #e0e7ff;
        padding: 3px 10px;
        border-radius: 8px;
    }
    .adm-m-order-time {
        font-size: 0.72rem;
        color: #64748b;
    }
    .adm-m-order-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        font-size: 0.82rem;
        margin-bottom: 4px;
    }
    .adm-m-order-row:last-child {
        margin-bottom: 0;
    }
    .adm-m-order-cust {
        color: #334155;
        font-weight: 600;
    }
    .adm-m-order-amt {
        font-size: 0.92rem;
        font-weight: 800;
        color: #059669;
    }
}
</style>
</head>
<body>

<!-- ============================================================
     DESKTOP UI (>= 768px) - 100% UNTOUCHED ORIGINAL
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
        <li class="adm-d-menu-item">
          <a href="admin_students.php"><i class="bi bi-people-fill"></i><span>จัดการผู้ใช้</span></a>
        </li>
        <li class="adm-d-menu-item active">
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
        <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
          <div>
            <h4 class="fw-bold text-dark m-0">📊 รายงานสรุปการเงิน <span class="text-danger">(<?= $period_label ?>)</span></h4>
            <small class="text-muted">ข้อมูล ณ <?= date('d/m/Y H:i') ?> น.</small>
          </div>
          <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="?period=today"  class="period-btn <?= $period==='today'  ? 'active':'' ?>">📅 วันนี้</a>
            <a href="?period=week"   class="period-btn <?= $period==='week'   ? 'active':'' ?>">📆 7 วัน</a>
            <a href="?period=month"  class="period-btn <?= $period==='month'  ? 'active':'' ?>">🗓️ เดือนนี้</a>
            <a href="?period=all"    class="period-btn <?= $period==='all'    ? 'active':'' ?>">🌐 ทั้งหมด</a>
          </div>
        </div>

    <!-- Stat Cards -->
    <div class="row g-3 mb-4">
      <div class="col-6 col-lg-3">
        <div class="stat-card">
          <div class="stat-icon green"><i class="bi bi-cash-coin"></i></div>
          <div class="stat-label">รายได้รวม (<?= $period_label ?>)</div>
          <div class="stat-value text-success"><?= number_format($period_total, 2) ?></div>
          <div class="text-muted small mt-1">บาท</div>
        </div>
      </div>
      <div class="col-6 col-lg-3">
        <div class="stat-card">
          <div class="stat-icon blue"><i class="bi bi-bag-check-fill"></i></div>
          <div class="stat-label">ออเดอร์ทั้งหมด</div>
          <div class="stat-value"><?= number_format($period_orders) ?></div>
          <div class="text-muted small mt-1">รายการ</div>
        </div>
      </div>
      <div class="col-6 col-lg-3">
        <div class="stat-card">
          <div class="stat-icon orange"><i class="bi bi-check-circle-fill"></i></div>
          <div class="stat-label">ออเดอร์เสร็จสิ้น</div>
          <div class="stat-value text-success"><?= number_format($period_done) ?></div>
          <div class="text-muted small mt-1">รายการ</div>
        </div>
      </div>
      <div class="col-6 col-lg-3">
        <div class="stat-card">
          <div class="stat-icon red"><i class="bi bi-x-circle-fill"></i></div>
          <div class="stat-label">ออเดอร์ยกเลิก</div>
          <div class="stat-value text-danger"><?= number_format($period_cancelled) ?></div>
          <div class="text-muted small mt-1">รายการ</div>
        </div>
      </div>
    </div>

    <!-- Charts Row -->
    <div class="row g-3 mb-4">
      <div class="col-12 col-lg-8">
        <div class="chart-card">
          <div class="chart-title"><i class="bi bi-bar-chart-line-fill text-primary"></i> รายได้รายวัน (30 วันล่าสุด)</div>
          <canvas id="revenueChart" height="95"></canvas>
        </div>
      </div>
      <div class="col-12 col-lg-4">
        <div class="chart-card h-100">
          <div class="chart-title"><i class="bi bi-pie-chart-fill text-danger"></i> แยกตามสถานะ</div>
          <?php if (!empty($by_status)): ?>
          <canvas id="statusChart"></canvas>
          <?php else: ?>
          <div class="text-center text-muted py-4"><i class="bi bi-inbox fs-1 d-block mb-2"></i>ยังไม่มีข้อมูล</div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Top Foods + Order Table -->
    <div class="row g-3 mb-4">
      <div class="col-12 col-lg-4">
        <div class="chart-card h-100">
          <div class="chart-title"><i class="bi bi-fire text-danger"></i> 5 เมนูทำรายได้สูงสุด</div>
          <?php if (!empty($top_foods)):
            $max_rev = max(array_column($top_foods, 'revenue')) ?: 1;
            foreach ($top_foods as $idx => $tf):
              $pct = ($tf['revenue'] / $max_rev) * 100;
          ?>
          <div class="food-bar-row">
            <div class="food-bar-label" title="<?= htmlspecialchars($tf['food_name']) ?>"><?= ['🥇','🥈','🥉','4️⃣','5️⃣'][$idx] ?> <?= htmlspecialchars($tf['food_name']) ?></div>
            <div class="food-bar-track"><div class="food-bar-fill" style="width:<?= round($pct) ?>%"></div></div>
            <div class="food-bar-val"><?= number_format($tf['revenue'], 0) ?> ฿</div>
          </div>
          <?php endforeach; else: ?>
          <div class="text-center text-muted py-4"><i class="bi bi-inbox fs-1 d-block mb-2"></i>ยังไม่มีข้อมูล</div>
          <?php endif; ?>
        </div>
      </div>
      <div class="col-12 col-lg-8">
        <div class="chart-card">
          <div class="chart-title"><i class="bi bi-receipt-cutoff"></i> รายการออเดอร์ล่าสุด (<?= $period_label ?>)</div>
          <div class="table-responsive">
            <table class="table order-table mb-0">
              <thead><tr><th>#</th><th>ลูกค้า</th><th>วันที่</th><th>สถานะ</th><th class="text-end">ยอด (฿)</th></tr></thead>
              <tbody>
                <?php if (!empty($orders_list)): foreach ($orders_list as $ord):
                  $s = $ord['status'];
                  $slabel = $status_labels[$s]['label'] ?? $s;
                ?>
                <tr>
                  <td class="fw-bold text-danger font-monospace">#<?= $ord['order_id'] ?></td>
                  <td><?= htmlspecialchars($ord['customer_name']) ?></td>
                  <td class="text-muted"><?= date('d/m H:i', strtotime($ord['created_at'])) ?></td>
                  <td><span class="sbadge s-<?= $s ?>"><?= $slabel ?></span></td>
                  <td class="text-end fw-bold font-monospace"><?= number_format($ord['total_amount'], 2) ?></td>
                </tr>
                <?php endforeach; else: ?>
                <tr><td colspan="5" class="text-center text-muted py-4">ไม่มีออเดอร์ในช่วงเวลานี้</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </main>
    </div>
  </div>
</div><!-- /adm-desktop-only -->


<!-- ============================================================
     MOBILE UI (<= 767px) - REDESIGNED TO MATCH REFERENCE SPEC
     ============================================================ -->
<div class="adm-mobile-only">

  <!-- Offcanvas Sidebar -->
  <div class="offcanvas offcanvas-start" tabindex="-1" id="adminSidebarOffcanvas" aria-labelledby="adminSidebarLabel">
      <div class="offcanvas-header">
          <h5 class="offcanvas-title" id="adminSidebarLabel">🍔 TwoFood <span>Admin</span></h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Close"></button>
      </div>
      <div class="offcanvas-body p-0">
          <div class="adm-m-menu-list">
              <a href="admin_dashboard.php" class="adm-m-menu-item"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
              <a href="admin_foods.php"     class="adm-m-menu-item"><i class="bi bi-card-list"></i><span>จัดการเมนูอาหาร</span></a>
              <a href="admin_combo.php"     class="adm-m-menu-item"><i class="bi bi-gift-fill"></i><span>เซ็ตสุดคุ้ม</span></a>
              <a href="admin_students.php"  class="adm-m-menu-item"><i class="bi bi-people-fill"></i><span>รายชื่อสมาชิก</span></a>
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

  <!-- Mobile Main Content -->
  <main class="adm-m-content">

      <!-- Back Button Row -->
      <div class="adm-m-page-nav">
          <a href="admin_dashboard.php" class="adm-m-back-btn">
              <i class="bi bi-arrow-left"></i> กลับหน้าสรุปการเงิน
          </a>
      </div>

      <!-- Page Title Box -->
      <div class="adm-m-page-title-box">
          <h2>💰 ยอดขายรวม</h2>
          <p>รายละเอียดรายได้และยอดขายของร้าน (<?= $period_label ?>)</p>
      </div>

      <!-- 1. Total Sales Hero Card -->
      <div class="adm-m-sales-hero-card">
          <div class="adm-m-sales-hero-icon">
              <i class="bi bi-wallet2"></i>
          </div>
          <div class="adm-m-sales-hero-info">
              <div class="adm-m-sales-hero-lbl">ยอดขายรวม</div>
              <div class="adm-m-sales-hero-val"><?= number_format($period_total, 2); ?> ฿</div>
          </div>
      </div>

      <!-- 2. Period Selector Buttons -->
      <div class="adm-m-period-sec">
          <div class="adm-m-period-title">
              <i class="bi bi-calendar3 text-primary"></i> ช่วงเวลาที่ดู
          </div>
          <div class="adm-m-period-grid">
              <a href="?period=today" class="adm-m-period-btn <?= $period==='today' ? 'active':'' ?>">
                  📅 วันนี้
              </a>
              <a href="?period=week" class="adm-m-period-btn <?= $period==='week' ? 'active':'' ?>">
                  📆 7 วัน
              </a>
              <a href="?period=month" class="adm-m-period-btn <?= $period==='month' ? 'active':'' ?>">
                  🗓️ 30 วัน
              </a>
              <button type="button" class="adm-m-period-btn <?= $period==='custom' ? 'active':'' ?>" data-bs-toggle="modal" data-bs-target="#customDateModal">
                  ⏱️ เลือกวันที่
              </button>
          </div>
      </div>

      <!-- 3. Summary Stat Cards Grid (2 Cols) -->
      <div class="adm-m-stats-grid">
          <!-- Card 1: Total Revenue -->
          <div class="adm-m-stat-card">
              <div class="adm-m-stat-card-hdr">
                  <div class="adm-m-stat-ic green"><i class="bi bi-cash-coin"></i></div>
                  <div class="adm-m-stat-lbl">ยอดขายรวม</div>
              </div>
              <div class="adm-m-stat-val text-success"><?= number_format($period_total, 2); ?> ฿</div>
          </div>

          <!-- Card 2: Total Orders -->
          <div class="adm-m-stat-card">
              <div class="adm-m-stat-card-hdr">
                  <div class="adm-m-stat-ic blue"><i class="bi bi-bag-check-fill"></i></div>
                  <div class="adm-m-stat-lbl">จำนวนออเดอร์</div>
              </div>
              <div class="adm-m-stat-val"><?= number_format($period_orders); ?> รายการ</div>
          </div>

          <!-- Card 3: Completed Orders -->
          <div class="adm-m-stat-card">
              <div class="adm-m-stat-card-hdr">
                  <div class="adm-m-stat-ic green"><i class="bi bi-check-circle-fill"></i></div>
                  <div class="adm-m-stat-lbl">ออเดอร์สำเร็จ</div>
              </div>
              <div class="adm-m-stat-val text-success"><?= number_format($period_done); ?> รายการ</div>
          </div>

          <!-- Card 4: Cancelled Orders -->
          <div class="adm-m-stat-card">
              <div class="adm-m-stat-card-hdr">
                  <div class="adm-m-stat-ic red"><i class="bi bi-x-circle-fill"></i></div>
                  <div class="adm-m-stat-lbl">ออเดอร์ยกเลิก</div>
              </div>
              <div class="adm-m-stat-val text-danger"><?= number_format($period_cancelled); ?> รายการ</div>
          </div>
      </div>

      <!-- 4. Daily Revenue Chart Card -->
      <div class="adm-m-chart-card">
          <div class="adm-m-chart-hdr">
              <i class="bi bi-bar-chart-line-fill text-primary"></i> 📊 ยอดขายรายวัน
          </div>
          <div class="adm-m-chart-wrapper">
              <div style="height: 220px; min-width: 100%;">
                  <canvas id="mobRevenueChart"></canvas>
              </div>
          </div>
      </div>

      <!-- 5. Sales Transactions List -->
      <div class="adm-m-orders-sec">
          <div class="adm-m-orders-hdr">
              <span><i class="bi bi-receipt-cutoff me-1 text-primary"></i> รายการยอดขาย</span>
              <span class="badge bg-indigo-100 text-indigo-700 rounded-pill px-3 py-1" style="background:#e0e7ff; color:#4338ca; font-size:0.75rem;"><?= count($orders_list); ?> รายการ</span>
          </div>

          <?php if (!empty($orders_list)): ?>
              <?php foreach ($orders_list as $ord): 
                  $s = $ord['status'];
                  $sinfo = $status_labels[$s] ?? ['label' => $s, 'color' => '#64748b', 'badge' => 's-pending'];
              ?>
                  <div class="adm-m-order-card-item">
                      <div class="adm-m-order-card-hdr">
                          <span class="adm-m-order-id">#<?= $ord['order_id']; ?></span>
                          <span class="adm-m-order-time"><?= date('d/m/Y H:i', strtotime($ord['created_at'])); ?> น.</span>
                      </div>
                      <div class="adm-m-order-row">
                          <span class="adm-m-order-cust"><i class="bi bi-person me-1"></i> ลูกค้า: <?= htmlspecialchars($ord['customer_name']); ?></span>
                          <span class="sbadge <?= $sinfo['badge']; ?>"><?= $sinfo['label']; ?></span>
                      </div>
                      <div class="adm-m-order-row mt-2">
                          <span class="text-muted small">ยอดชำระสุทธิ</span>
                          <span class="adm-m-order-amt"><?= number_format($ord['total_amount'], 2); ?> ฿</span>
                      </div>
                  </div>
              <?php endforeach; ?>
          <?php else: ?>
              <div class="adm-m-order-card-item text-center py-4 text-muted">
                  <i class="bi bi-inbox fs-2 d-block mb-1"></i>
                  ไม่มีรายการออเดอร์ในช่วงเวลานี้
              </div>
          <?php endif; ?>
      </div>

  </main>
</div><!-- /adm-mobile-only -->

<!-- Date Range Picker Modal for Mobile -->
<div class="modal fade" id="customDateModal" tabindex="-1" aria-labelledby="customDateModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content rounded-4 border-0 shadow-lg">
      <div class="modal-header border-0 text-white rounded-top-4" style="background: linear-gradient(135deg, #7c3aed, #2563eb) !important; padding: 16px 20px;">
        <h5 class="modal-title fw-bold fs-6" id="customDateModalLabel"><i class="bi bi-calendar-range me-2"></i> เลือกช่วงเวลาที่ต้องการดู</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form action="admin_finance.php" method="GET">
        <input type="hidden" name="period" value="custom">
        <div class="modal-body p-4">
          <div class="mb-3">
            <label class="form-label fw-bold small text-dark"><i class="bi bi-calendar-event text-primary me-1"></i> วันที่เริ่มต้น</label>
            <input type="date" name="start_date" class="form-control form-control-lg rounded-3 fs-6" value="<?= htmlspecialchars(!empty($s_clean) ? $s_clean : date('Y-m-d', strtotime('-7 days'))); ?>" required>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold small text-dark"><i class="bi bi-calendar-event text-primary me-1"></i> วันที่สิ้นสุด</label>
            <input type="date" name="end_date" class="form-control form-control-lg rounded-3 fs-6" value="<?= htmlspecialchars(!empty($e_clean) ? $e_clean : date('Y-m-d')); ?>" required>
          </div>
        </div>
        <div class="modal-footer border-0 p-3 bg-light rounded-bottom-4 justify-content-between">
          <button type="button" class="btn btn-light rounded-pill px-4 fw-semibold border" data-bs-dismiss="modal">ยกเลิก</button>
          <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold shadow-sm" style="background: linear-gradient(135deg, #7c3aed, #2563eb); border: none;">ยืนยันช่วงเวลา</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/admin-notifications.js"></script>

<!-- Desktop Chart Script -->
<script>
<?php if (!empty($daily_data)): ?>
if (document.getElementById('revenueChart')) {
  new Chart(document.getElementById('revenueChart').getContext('2d'), {
    type: 'bar',
    data: {
      labels: <?= json_encode(array_column($daily_data, 'day_label')) ?>,
      datasets: [{ label: 'รายได้ (฿)', data: <?= json_encode(array_map(fn($r) => round($r['total'], 2), $daily_data)) ?>, backgroundColor: 'rgba(239,68,68,0.75)', borderRadius: 8, borderSkipped: false }]
    },
    options: { responsive: true, plugins: { legend: { display: false } }, scales: { y: { ticks: { callback: v => v.toLocaleString() + ' ฿' }, grid: { color: '#f1f5f9' } }, x: { grid: { display: false } } } }
  });
}
<?php endif; ?>
<?php if (!empty($by_status)): ?>
if (document.getElementById('statusChart')) {
  new Chart(document.getElementById('statusChart').getContext('2d'), {
    type: 'doughnut',
    data: {
      labels: <?= json_encode(array_map(fn($r) => $status_labels[$r['status']]['label'] ?? $r['status'], $by_status)) ?>,
      datasets: [{ data: <?= json_encode(array_column($by_status, 'cnt')) ?>, backgroundColor: <?= json_encode(array_map(fn($r) => $status_labels[$r['status']]['color'] ?? '#94a3b8', $by_status)) ?>, borderWidth: 2, borderColor: '#fff' }]
    },
    options: { responsive: true, cutout: '58%', plugins: { legend: { position: 'bottom', labels: { font: { family: 'Prompt', size: 11 }, padding: 10 } } } }
  });
}
<?php endif; ?>

<!-- Mobile Responsive Chart Script -->
<?php if (!empty($daily_data)): ?>
if (document.getElementById('mobRevenueChart')) {
  new Chart(document.getElementById('mobRevenueChart').getContext('2d'), {
    type: 'bar',
    data: {
      labels: <?= json_encode(array_column($daily_data, 'day_label')) ?>,
      datasets: [{
        label: 'ยอดขาย (฿)',
        data: <?= json_encode(array_map(fn($r) => round($r['total'], 2), $daily_data)) ?>,
        backgroundColor: 'rgba(124, 58, 237, 0.85)',
        hoverBackgroundColor: 'rgba(37, 99, 235, 1)',
        borderRadius: 8,
        borderSkipped: false
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: { display: false },
        tooltip: {
          callbacks: {
            label: function(context) {
              return ' ยอดขาย: ' + context.parsed.y.toLocaleString('th-TH', {minimumFractionDigits: 2}) + ' ฿';
            }
          }
        }
      },
      scales: {
        y: {
          ticks: {
            callback: v => v.toLocaleString() + ' ฿',
            font: { family: 'Prompt', size: 10 }
          },
          grid: { color: '#f1f5f9' }
        },
        x: {
          ticks: { font: { family: 'Prompt', size: 10 } },
          grid: { display: false }
        }
      }
    }
  });
}
<?php endif; ?>

<!-- Mobile Notification Dropdown Script -->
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
</body>
</html>
