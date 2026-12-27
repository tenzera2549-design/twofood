<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'condb.php';
require_once 'csrf.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/store_status.php';

$store_status_info = get_store_status($conn);
$is_store_open = (bool)$store_status_info['is_open'];
$store_close_msg = (string)$store_status_info['close_message'];

// ลบรายการออกจากตะกร้า
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete' && isset($_POST['id'])) {
    csrf_verify();
    $id = trim((string)$_POST['id']);
    if ($id !== '') {
        unset($_SESSION['cart'][$id]);
        unset($_SESSION['cart_addons'][$id]);
    }
    header("Location: cart.php");
    exit();
}

// คำนวณจำนวนสินค้าในตะกร้า
$cart_count = 0;
if (!empty($_SESSION['cart'])) {
    foreach ($_SESSION['cart'] as $qty) {
        $cart_count += $qty;
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
    <title>ตะกร้าสินค้า - TwoFood</title>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700;800&family=Kanit:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/chat.css">
    <style>
        /* ============================================================
           MOBILE-ONLY STYLES — max-width 767px
           ============================================================ */
        @media (max-width: 767px) {
            html, body {
                font-family: 'Prompt', sans-serif;
                background: #F4F0FF;
                overflow-x: hidden;
                margin: 0; padding: 0;
            }
            body {
                padding-bottom: calc(72px + env(safe-area-inset-bottom, 0px));
                position: relative;
            }
            /* Background Blob decorations */
            body::after {
                content: '';
                position: fixed;
                bottom: 60px; left: -60px;
                width: 220px; height: 220px;
                background: radial-gradient(circle, rgba(167,139,250,0.18) 0%, rgba(236,72,153,0.10) 60%, transparent 100%);
                border-radius: 50%;
                pointer-events: none;
                z-index: 0;
            }
            body::before {
                content: '';
                position: fixed;
                bottom: 40px; right: -70px;
                width: 200px; height: 200px;
                background: radial-gradient(circle, rgba(236,72,153,0.13) 0%, rgba(167,139,250,0.10) 60%, transparent 100%);
                border-radius: 50%;
                pointer-events: none;
                z-index: 0;
            }

            /* === MOBILE HEADER === */
            .m-cart-header {
                background: linear-gradient(135deg, #5B21D8 0%, #7C3AED 100%);
                padding: 12px 16px;
                display: flex; align-items: center; justify-content: space-between;
                position: sticky; top: 0; z-index: 1040;
                box-shadow: 0 4px 18px rgba(91,33,216,0.30);
            }
            .m-cart-header .brand-link {
                display: flex; align-items: center; gap: 8px; text-decoration: none;
            }
            .m-cart-header .brand-text {
                font-family: 'Kanit', sans-serif;
                font-size: 1.25rem; font-weight: 700; color: #fff; letter-spacing: -0.3px;
            }
            .m-cart-header .brand-text span { color: #FCD34D; }
            .m-cart-header .header-right {
                display: flex; align-items: center; gap: 8px;
            }
            .m-cart-header .btn-random-food {
                background: #FCD34D; color: #1e1b4b;
                border-radius: 999px; padding: 4px 10px;
                font-size: 0.75rem; font-weight: 700;
                text-decoration: none; display: flex; align-items: center; gap: 4px;
                box-shadow: 0 2px 6px rgba(252,211,77,0.3);
                position: relative; z-index: 10; cursor: pointer; pointer-events: auto;
            }
            .m-cart-header .btn-bell {
                color: #fff; font-size: 1.25rem; text-decoration: none; padding: 4px; line-height: 1;
            }
            .m-cart-header .btn-avatar {
                width: 32px; height: 32px; background: #FCD34D; color: #1e1b4b;
                border-radius: 50%; font-weight: 800;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.88rem; text-decoration: none;
                box-shadow: 0 2px 8px rgba(252,211,77,0.4);
            }

            /* === TOP SEGMENT SWITCHER (TAB BAR) === */
            .m-top-switcher-container {
                padding: 12px 14px 4px;
                position: relative; z-index: 1;
            }
            .m-top-switcher {
                background: #EDE9FE;
                border-radius: 999px;
                padding: 4px;
                display: flex;
                align-items: center;
                gap: 4px;
                box-shadow: 0 2px 8px rgba(109,40,217,0.06);
            }
            .m-switcher-btn {
                flex: 1;
                text-align: center;
                padding: 8px 12px;
                border-radius: 999px;
                font-size: 0.82rem;
                font-weight: 600;
                color: #6D28D9;
                text-decoration: none;
                transition: all 0.2s ease;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 5px;
            }
            .m-switcher-btn.active {
                background: linear-gradient(135deg, #7C3AED 0%, #6D28D9 100%);
                color: #ffffff;
                font-weight: 700;
                box-shadow: 0 3px 10px rgba(109,40,217,0.25);
            }

            /* === MAIN AREA === */
            .m-cart-main {
                padding: 12px 14px 0; position: relative; z-index: 1;
            }

            /* === TITLE ROW === */
            .m-cart-title {
                display: flex; align-items: center; justify-content: space-between;
                margin-bottom: 14px;
            }
            .m-cart-title .title-left {
                display: flex; align-items: center; gap: 10px;
            }
            .m-cart-title .icon-wrap {
                width: 42px; height: 42px;
                background: linear-gradient(135deg, #F0EBFF, #FCE7F3);
                border-radius: 14px;
                display: flex; align-items: center; justify-content: center;
                box-shadow: 0 3px 10px rgba(124,58,237,0.12);
            }
            .m-cart-title h2 {
                font-size: 1.05rem; font-weight: 800; color: #1e1b4b; margin: 0; line-height: 1.2;
            }
            .m-cart-title .back-link {
                font-size: 0.8rem; font-weight: 700; color: #EC4899; text-decoration: none;
                white-space: nowrap; display: flex; align-items: center; gap: 2px;
            }

            /* === TABLE CARD === */
            .m-cart-card {
                background: #fff; border-radius: 20px;
                border: 1.5px solid #EDE9FE;
                box-shadow: 0 8px 28px rgba(109,40,217,0.08);
                overflow: hidden; margin-bottom: 14px;
            }
            .m-cart-card table { table-layout: fixed; width: 100%; }
            .m-cart-card thead th {
                background: #F5F3FF; color: #6D28D9;
                font-size: 0.72rem; font-weight: 700;
                padding: 10px 6px; border-bottom: 1.5px solid #EDE9FE;
                text-align: center; white-space: nowrap;
            }
            .m-cart-card thead th:first-child { text-align: left; padding-left: 12px; }
            .m-cart-card tbody tr { border-bottom: 1px solid #F5F3FF; }
            .m-cart-card tbody tr:last-child { border-bottom: none; }
            .m-cart-card tbody td { padding: 10px 6px; font-size: 0.78rem; vertical-align: middle; }
            .m-cart-card tbody td:first-child { padding-left: 12px; }
            .m-food-img {
                width: 44px; height: 44px;
                aspect-ratio: 1 / 1;
                border-radius: 10px;
                object-fit: cover;
                object-position: center;
                border: 1.5px solid #EDE9FE;
                flex-shrink: 0;
            }
            .m-food-name {
                font-weight: 700; font-size: 0.75rem; color: #1e1b4b; line-height: 1.2;
                max-width: 75px;
                display: -webkit-box; -webkit-line-clamp: 2;
                -webkit-box-orient: vertical; overflow: hidden;
            }
            .m-price-col { color: #7C3AED; font-weight: 700; font-size: 0.75rem; text-align: center; }
            .m-qty-badge {
                background: #F5F3FF; color: #6D28D9; border-radius: 999px;
                font-weight: 700; font-size: 0.78rem; padding: 3px 9px; display: inline-block;
            }
            .m-sub-col { color: #EC4899; font-weight: 800; font-size: 0.82rem; text-align: right; }
            .m-del-btn {
                background: #FEE2E2; color: #DC2626; border: none; border-radius: 50%;
                width: 28px; height: 28px;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.75rem; margin: 0 auto; text-decoration: none;
            }

            /* === TOTAL + CHECKOUT === */
            .m-cart-total {
                background: #fff; border-radius: 20px;
                border: 1.5px solid #EDE9FE;
                box-shadow: 0 8px 28px rgba(109,40,217,0.08);
                padding: 16px; margin-bottom: 16px;
                display: flex; flex-direction: column; gap: 12px;
            }
            .m-cart-total .total-label { font-size: 0.78rem; color: #94a3b8; font-weight: 600; }
            .m-cart-total .total-amount {
                font-size: 1.6rem; font-weight: 800;
                background: linear-gradient(135deg, #7C3AED, #EC4899);
                -webkit-background-clip: text; -webkit-text-fill-color: transparent; line-height: 1;
            }
            .m-cart-total .total-amount span {
                font-size: 0.88rem; font-weight: 600; background: none; -webkit-text-fill-color: #64748b;
            }
            .m-checkout-btn {
                background: linear-gradient(135deg, #7C3AED 0%, #EC4899 100%);
                color: #fff !important; border: none; border-radius: 999px;
                padding: 14px; font-size: 1rem; font-weight: 700;
                text-align: center; text-decoration: none; display: block;
                box-shadow: 0 6px 20px rgba(124,58,237,0.35);
            }

            /* === EMPTY CART === */
            .m-empty-card {
                background: #fff; border-radius: 24px;
                border: 1.5px solid #EDE9FE;
                box-shadow: 0 8px 28px rgba(109,40,217,0.08);
                overflow: hidden; margin-bottom: 20px;
            }
            .m-empty-thead {
                background: #F5F3FF; padding: 10px 14px;
                display: flex; gap: 0;
            }
            .m-empty-thead span {
                font-size: 0.71rem; font-weight: 700; color: #6D28D9;
                flex: 1; text-align: center;
            }
            .m-empty-thead span:first-child { text-align: left; }
            .m-empty-body { padding: 28px 20px; text-align: center; }
            .m-empty-illustration {
                margin: 0 auto 18px; width: 120px; height: 120px;
                background: radial-gradient(circle, #EDE9FE 60%, #FDF2F8 100%);
                border-radius: 50%;
                display: flex; align-items: center; justify-content: center;
                position: relative;
            }
            .m-empty-illustration svg { width: 66px; height: 66px; }
            .m-empty-heart {
                position: absolute; top: 8px; right: 8px;
                width: 28px; height: 28px;
                background: linear-gradient(135deg, #EC4899, #F472B6);
                border-radius: 50%;
                display: flex; align-items: center; justify-content: center;
                font-size: 0.82rem; box-shadow: 0 2px 8px rgba(236,72,153,0.4);
            }
            .m-empty-plus {
                position: absolute; color: #C4B5FD; font-weight: 800;
            }
            .m-empty-card h4 { font-size: 1.1rem; font-weight: 800; color: #1e1b4b; margin-bottom: 8px; }
            .m-empty-card p { font-size: 0.85rem; color: #A78BFA; line-height: 1.55; margin-bottom: 22px; }
            .m-btn-order {
                background: linear-gradient(135deg, #7C3AED 0%, #EC4899 100%);
                color: #fff; border: none; border-radius: 999px;
                padding: 13px 32px; font-size: 1rem; font-weight: 700;
                text-decoration: none;
                display: inline-flex; align-items: center; gap: 8px;
                box-shadow: 0 6px 20px rgba(124,58,237,0.35);
            }

            /* === BOTTOM NAV === */
            .m-bottom-nav {
                position: fixed; bottom: 0; left: 0; right: 0;
                height: calc(62px + env(safe-area-inset-bottom, 0px));
                background: #fff; border-radius: 25px 25px 0 0;
                box-shadow: 0 -4px 24px rgba(109,40,217,0.10);
                border-top: 1px solid #EDE9FE;
                display: flex; align-items: flex-start; justify-content: space-around;
                z-index: 1050; padding: 10px 6px 0;
            }
            .m-nav-item {
                display: flex; flex-direction: column; align-items: center; justify-content: center;
                color: #94a3b8; text-decoration: none;
                font-size: 0.65rem; font-weight: 600;
                position: relative; flex: 1; gap: 2px;
                transition: color 0.15s ease;
            }
            .m-nav-item i { font-size: 1.3rem; }
            .m-nav-item.active { color: #7C3AED; font-weight: 700; }
            .m-nav-item.active::after {
                content: ''; position: absolute; bottom: -10px; left: 50%;
                transform: translateX(-50%); width: 24px; height: 3px;
                background: linear-gradient(135deg, #7C3AED, #EC4899); border-radius: 999px;
            }
            .m-nav-badge {
                position: absolute; top: -2px; right: 18%;
                background: #ef4444; color: #fff;
                font-size: 0.58rem; font-weight: 800;
                min-width: 16px; height: 16px; border-radius: 999px;
                display: flex; align-items: center; justify-content: center;
                padding: 0 4px; box-shadow: 0 2px 6px rgba(239,68,68,0.4);
            }
        }

        /* Show/Hide guards */
        @media (max-width: 767px) {
            .tf-desktop-cart,
            .tf-desktop-footer { display: none !important; }
            .tf-mobile-cart { display: block !important; }
        }
        @media (min-width: 768px) {
            .tf-mobile-cart { display: none !important; }
            .tf-desktop-cart,
            .tf-desktop-footer { display: block !important; }
            .m-bottom-nav { display: none !important; }

            /* ============================================================
               DESKTOP CART STYLES — min-width: 768px
               ============================================================ */

            body {
                background-color: #f5f3ff;
                color: #1e1b4b;
                font-family: 'Prompt', sans-serif;
                margin: 0; padding: 0;
            }

            /* ── HEADER ── */
            .dt-cart-header {
                background: linear-gradient(135deg, #4c1d95 0%, #6d28d9 45%, #7c3aed 100%);
                padding: 0 28px;
                height: 70px;
                position: sticky;
                top: 0;
                z-index: 1030;
                box-shadow: 0 4px 20px rgba(76, 29, 149, 0.25);
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 20px;
            }
            .dt-cart-header-logo {
                font-family: 'Kanit', sans-serif;
                font-size: 1.6rem;
                font-weight: 800;
                color: #ffffff;
                text-decoration: none;
                display: flex;
                align-items: center;
                gap: 8px;
                white-space: nowrap;
                flex-shrink: 0;
            }
            .dt-cart-header-logo .logo-gold { color: #fbbf24; }

            .dt-cart-search-box {
                background: rgba(255,255,255,0.18);
                border: 1px solid rgba(255,255,255,0.28);
                border-radius: 999px;
                padding: 7px 18px;
                display: flex;
                align-items: center;
                width: 100%;
                max-width: 420px;
                backdrop-filter: blur(8px);
                transition: all 0.2s ease;
            }
            .dt-cart-search-box input {
                border: none; outline: none;
                background: transparent;
                color: #ffffff;
                font-size: 0.9rem; width: 100%;
                font-family: 'Prompt', sans-serif;
            }
            .dt-cart-search-box input::placeholder { color: rgba(255,255,255,0.75); }
            .dt-cart-search-box i { color: rgba(255,255,255,0.85); }

            .dt-cart-hdr-btn {
                background: rgba(255,255,255,0.15);
                color: #ffffff;
                border: 1px solid rgba(255,255,255,0.22);
                border-radius: 999px;
                padding: 7px 16px;
                font-size: 0.88rem;
                font-weight: 600;
                text-decoration: none;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                transition: all 0.2s ease;
                white-space: nowrap;
                cursor: pointer;
            }
            .dt-cart-hdr-btn:hover {
                background: rgba(255,255,255,0.28);
                color: #ffffff;
            }
            .dt-cart-hdr-notif-badge {
                position: absolute;
                top: -4px; right: -4px;
                background: #ef4444;
                color: #fff;
                font-size: 0.6rem; font-weight: 800;
                min-width: 16px; height: 16px;
                border-radius: 999px;
                display: flex; align-items: center; justify-content: center;
                padding: 0 3px;
            }

            /* ── PAGE WRAPPER (Sidebar + Main) ── */
            .dt-cart-wrapper {
                display: grid;
                grid-template-columns: 240px 1fr;
                gap: 24px;
                max-width: 1440px;
                margin: 24px auto;
                padding: 0 24px;
                align-items: start;
            }

            /* ── LEFT SIDEBAR ── */
            .dt-cart-sidebar {
                background: #ffffff;
                border-radius: 20px;
                padding: 20px 14px;
                box-shadow: 0 4px 20px rgba(124,58,237,0.07);
                position: sticky;
                top: 90px;
            }
            .dt-cart-nav-list {
                list-style: none; padding: 0; margin: 0;
                display: flex; flex-direction: column; gap: 4px;
            }
            .dt-cart-nav-link {
                display: flex; align-items: center; gap: 12px;
                padding: 11px 14px; border-radius: 14px;
                color: #475569; font-weight: 600; font-size: 0.9rem;
                text-decoration: none; transition: all 0.2s ease;
            }
            .dt-cart-nav-link i { font-size: 1.1rem; color: #8b5cf6; }
            .dt-cart-nav-link:hover { background: #f3e8ff; color: #6b21a8; }
            .dt-cart-nav-link.active {
                background: #f3e8ff; color: #6b21a8; font-weight: 700;
            }
            .dt-cart-nav-link.active i { color: #7c3aed; }
            .dt-cart-sidebar-random-btn {
                background: linear-gradient(135deg, #7c3aed 0%, #9333ea 100%);
                color: #fff; border: none; border-radius: 14px;
                padding: 12px 16px; font-size: 0.9rem; font-weight: 700;
                width: 100%; margin-top: 12px; cursor: pointer;
                display: flex; align-items: center; justify-content: center; gap: 8px;
                transition: all 0.2s ease;
            }
            .dt-cart-sidebar-random-btn:hover { opacity: 0.9; transform: translateY(-1px); }
            .dt-cart-sidebar-promo {
                background: linear-gradient(135deg, #faf5ff 0%, #f3e8ff 100%);
                border: 1px dashed #c084fc; border-radius: 16px;
                padding: 14px 10px; margin-top: 18px; text-align: center;
            }

            /* ── MAIN CONTENT ── */
            .dt-cart-main { display: flex; flex-direction: column; gap: 0; min-width: 0; }

            /* Page Title Row */
            .dt-cart-page-title {
                display: flex; align-items: flex-start;
                justify-content: space-between; margin-bottom: 22px; gap: 12px;
            }
            .dt-cart-page-title h2 {
                font-size: 1.55rem; font-weight: 800;
                color: #1e1b4b; margin: 0; line-height: 1.2;
                display: flex; align-items: center; gap: 10px;
            }
            .dt-cart-page-title h2 .page-icon {
                width: 46px; height: 46px;
                background: linear-gradient(135deg, #f0ebff, #fce7f3);
                border-radius: 14px; display: flex; align-items: center; justify-content: center;
                box-shadow: 0 3px 10px rgba(124,58,237,0.12); flex-shrink: 0;
            }
            .dt-cart-page-title .subtitle {
                font-size: 0.88rem; color: #64748b; font-weight: 500; margin-top: 4px;
            }
            .dt-cart-back-btn {
                display: inline-flex; align-items: center; gap: 6px;
                padding: 10px 20px; border-radius: 999px;
                background: #ffffff; border: 1.5px solid #e9d5ff;
                color: #6d28d9; font-weight: 700; font-size: 0.88rem;
                text-decoration: none; transition: all 0.2s ease;
                box-shadow: 0 2px 8px rgba(109,40,217,0.06);
                white-space: nowrap; flex-shrink: 0;
            }
            .dt-cart-back-btn:hover {
                background: #f3e8ff; border-color: #c084fc; color: #6b21a8;
            }

            /* Two-column layout: items + summary */
            .dt-cart-layout {
                display: grid;
                grid-template-columns: 1fr 340px;
                gap: 20px;
                align-items: start;
            }

            /* ── ITEMS COLUMN ── */
            .dt-cart-items-col { display: flex; flex-direction: column; gap: 12px; }

            /* Items header band */
            .dt-cart-items-header {
                background: #ffffff; border-radius: 16px 16px 0 0;
                padding: 14px 20px;
                border: 1.5px solid #ede9fe; border-bottom: none;
                display: flex; align-items: center; gap: 8px;
            }
            .dt-cart-items-header .section-title {
                font-size: 0.95rem; font-weight: 700; color: #1e1b4b;
                display: flex; align-items: center; gap: 8px;
            }
            .dt-cart-items-header .items-count {
                background: #f3e8ff; color: #7c3aed;
                border-radius: 999px; padding: 2px 10px;
                font-size: 0.78rem; font-weight: 700;
            }

            /* Item card */
            .dt-cart-item-card {
                background: #ffffff;
                border: 1.5px solid #ede9fe;
                border-top: none;
                padding: 16px 20px;
                display: flex; align-items: center; gap: 16px;
                transition: background 0.15s ease;
            }
            .dt-cart-item-card:last-child {
                border-radius: 0 0 16px 16px;
            }
            .dt-cart-item-card:hover { background: #faf8ff; }
            .dt-cart-item-card .item-img {
                width: 72px; height: 72px;
                aspect-ratio: 1 / 1;
                border-radius: 14px;
                object-fit: cover;
                object-position: center;
                flex-shrink: 0;
                border: 2px solid #ede9fe;
                box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            }
            .dt-cart-item-card .item-info { flex: 1; min-width: 0; }
            .dt-cart-item-card .item-name {
                font-weight: 700; font-size: 1rem;
                color: #1e1b4b; margin-bottom: 4px;
            }
            .dt-cart-item-card .item-desc {
                font-size: 0.8rem; color: #94a3b8; margin-bottom: 6px;
                display: -webkit-box; -webkit-line-clamp: 1;
                -webkit-box-orient: vertical; overflow: hidden;
            }
            .dt-cart-item-card .item-price {
                font-size: 1rem; font-weight: 800; color: #7c3aed;
            }
            .dt-cart-item-card .item-rating {
                font-size: 0.78rem; color: #f59e0b; font-weight: 600;
                display: inline-flex; align-items: center; gap: 3px;
            }
            .dt-cart-item-card .item-meta {
                display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
            }
            .dt-cart-item-card .item-sub {
                font-weight: 800; font-size: 1.05rem;
                color: #ec4899; white-space: nowrap;
                min-width: 90px; text-align: right;
            }

            /* Qty controls */
            .dt-cart-qty-ctrl {
                display: flex; align-items: center; gap: 0;
                background: #f5f3ff; border-radius: 999px;
                border: 1.5px solid #ede9fe;
                overflow: hidden;
            }
            .dt-cart-qty-btn {
                background: none; border: none;
                width: 34px; height: 34px;
                display: flex; align-items: center; justify-content: center;
                font-size: 1.05rem; font-weight: 800; color: #6d28d9;
                cursor: pointer; transition: background 0.15s ease;
                text-decoration: none;
            }
            .dt-cart-qty-btn:hover { background: #ede9fe; color: #4c1d95; }
            .dt-cart-qty-num {
                min-width: 36px; text-align: center;
                font-weight: 700; font-size: 0.95rem; color: #1e1b4b;
            }

            /* Delete btn */
            .dt-cart-del-btn {
                width: 36px; height: 36px; border-radius: 50%;
                background: #fef2f2; color: #ef4444;
                border: none; display: flex; align-items: center; justify-content: center;
                font-size: 0.9rem; text-decoration: none;
                transition: all 0.2s ease; flex-shrink: 0;
            }
            .dt-cart-del-btn:hover { background: #fee2e2; transform: scale(1.1); color: #dc2626; }

            /* ── ORDER SUMMARY CARD ── */
            .dt-cart-summary {
                background: #ffffff; border-radius: 20px;
                border: 1.5px solid #ede9fe;
                box-shadow: 0 6px 24px rgba(109,40,217,0.07);
                padding: 22px;
                position: sticky; top: 100px;
            }
            .dt-cart-summary .summary-title {
                font-size: 1.05rem; font-weight: 800; color: #1e1b4b;
                margin-bottom: 18px;
                display: flex; align-items: center; gap: 8px;
            }
            .dt-cart-summary .summary-title i { color: #7c3aed; }
            .dt-cart-summary .summary-row {
                display: flex; align-items: center;
                justify-content: space-between;
                font-size: 0.88rem; color: #64748b; font-weight: 500;
                margin-bottom: 12px;
            }
            .dt-cart-summary .summary-row.discount .val { color: #22c55e; font-weight: 700; }
            .dt-cart-summary .summary-divider {
                border: none; border-top: 1.5px dashed #e9d5ff; margin: 14px 0;
            }
            .dt-cart-summary .summary-total-row {
                display: flex; align-items: center;
                justify-content: space-between; margin-bottom: 20px;
            }
            .dt-cart-summary .summary-total-row .total-label {
                font-size: 1rem; font-weight: 700; color: #1e1b4b;
            }
            .dt-cart-summary .summary-total-row .total-amount {
                font-size: 1.6rem; font-weight: 800;
                background: linear-gradient(135deg, #7c3aed, #ec4899);
                -webkit-background-clip: text; -webkit-text-fill-color: transparent;
                line-height: 1;
            }
            .dt-cart-summary .checkout-btn {
                display: flex; align-items: center; justify-content: center; gap: 8px;
                width: 100%; padding: 14px;
                background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
                color: #ffffff; border: none; border-radius: 999px;
                font-size: 1rem; font-weight: 700;
                text-decoration: none; cursor: pointer;
                box-shadow: 0 6px 20px rgba(124,58,237,0.35);
                transition: all 0.2s ease;
            }
            .dt-cart-summary .checkout-btn:hover {
                background: linear-gradient(135deg, #6d28d9 0%, #5b21b6 100%);
                transform: translateY(-2px);
                box-shadow: 0 8px 24px rgba(124,58,237,0.45);
                color: #ffffff;
            }

            /* ── EMPTY STATE ── */
            .dt-cart-empty {
                background: #ffffff; border-radius: 20px;
                border: 1.5px solid #ede9fe;
                box-shadow: 0 4px 18px rgba(109,40,217,0.06);
                padding: 60px 40px;
                text-align: center;
            }
            .dt-cart-empty .empty-icon {
                width: 120px; height: 120px;
                background: radial-gradient(circle, #ede9fe 60%, #fdf2f8 100%);
                border-radius: 50%;
                display: flex; align-items: center; justify-content: center;
                margin: 0 auto 24px; font-size: 3rem;
                box-shadow: 0 4px 18px rgba(124,58,237,0.12);
            }
            .dt-cart-empty h3 {
                font-size: 1.4rem; font-weight: 800;
                color: #1e1b4b; margin-bottom: 10px;
            }
            .dt-cart-empty p {
                font-size: 0.9rem; color: #94a3b8; margin-bottom: 28px; line-height: 1.6;
            }
            .dt-cart-empty .empty-btn {
                display: inline-flex; align-items: center; gap: 8px;
                padding: 14px 32px; border-radius: 999px;
                background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
                color: #ffffff; font-size: 1rem; font-weight: 700;
                text-decoration: none;
                box-shadow: 0 6px 20px rgba(124,58,237,0.35);
                transition: all 0.2s ease;
            }
            .dt-cart-empty .empty-btn:hover {
                transform: translateY(-2px);
                box-shadow: 0 8px 24px rgba(124,58,237,0.45);
                color: #ffffff;
            }

            /* ── FOOTER ── */
            .dt-cart-footer {
                background: linear-gradient(135deg, #3b0764 0%, #4c1d95 60%, #5b21b6 100%);
                padding: 18px 28px;
                text-align: center; color: #ffffff;
                position: fixed;
                bottom: 0; left: 0; right: 0;
                width: 100%;
                z-index: 1020;
                box-shadow: 0 -4px 20px rgba(76,29,149,0.25);
            }
            body {
                padding-bottom: 90px;
            }
            .dt-cart-footer .footer-logo {
                font-family: 'Kanit', sans-serif;
                font-size: 1.5rem; font-weight: 800; color: #ffffff;
                display: inline-flex; align-items: center; gap: 8px;
                text-decoration: none; margin-bottom: 8px;
            }
            .dt-cart-footer .footer-logo .logo-gold { color: #fbbf24; }
            .dt-cart-footer .footer-tagline {
                font-size: 0.85rem; color: rgba(255,255,255,0.7);
                margin-bottom: 14px;
            }
            .dt-cart-footer .footer-copy {
                font-size: 0.78rem; color: rgba(255,255,255,0.45);
            }
        }

        /* ── UNAVAILABLE / CLOSED FOOD WARNING STYLES ── */
        .cart-alert-unavailable {
            background: linear-gradient(135deg, #FFF1F2 0%, #FFE4E6 100%);
            border: 2px solid #FDA4AF;
            border-left: 6px solid #E11D48;
            border-radius: 16px;
            padding: 16px 20px;
            margin-bottom: 20px;
            box-shadow: 0 4px 16px rgba(225, 29, 72, 0.08);
            animation: fadeInDown 0.3s ease;
        }
        .cart-alert-unavailable h5 {
            color: #BE123C;
            font-size: 1.05rem;
            font-weight: 800;
            margin-bottom: 8px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .cart-alert-unavailable ul {
            margin: 0;
            padding-left: 20px;
            color: #9F1239;
            font-size: 0.88rem;
            font-weight: 600;
        }
        .cart-alert-unavailable ul li {
            margin-bottom: 4px;
        }
        .cart-alert-unavailable ul li:last-child {
            margin-bottom: 0;
        }
        .cart-alert-unavailable .alert-tip {
            margin-top: 10px;
            font-size: 0.8rem;
            color: #E11D48;
            font-weight: 500;
        }

        /* Desktop unavailable item card styling */
        .dt-cart-item-card.is-unavailable {
            background: #FFF1F2 !important;
            border-color: #FECDD3 !important;
            box-shadow: inset 0 0 0 1.5px #FDA4AF;
            position: relative;
        }
        .dt-cart-item-card.is-unavailable .item-name {
            color: #9F1239;
            text-decoration: line-through;
            opacity: 0.85;
        }
        .dt-cart-item-card.is-unavailable .item-img {
            filter: grayscale(85%) opacity(75%);
            border-color: #FECDD3;
        }
        .badge-food-disabled {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: #E11D48;
            color: #ffffff;
            font-size: 0.72rem;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
            margin-left: 6px;
            vertical-align: middle;
            box-shadow: 0 2px 6px rgba(225, 29, 72, 0.25);
        }

        /* Mobile unavailable row styling */
        tr.m-item-unavailable {
            background-color: #FFF1F2 !important;
            border-left: 4px solid #E11D48;
        }
        tr.m-item-unavailable .m-food-name {
            color: #9F1239 !important;
            text-decoration: line-through;
        }
        tr.m-item-unavailable .m-food-img {
            filter: grayscale(80%) opacity(75%);
        }
        .m-badge-disabled {
            background: #E11D48;
            color: #fff;
            font-size: 0.62rem;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 4px;
            display: inline-block;
            margin-top: 2px;
        }

        /* Disabled checkout button */
        .checkout-btn.btn-disabled,
        .m-checkout-btn.btn-disabled {
            background: #94A3B8 !important;
            color: #E2E8F0 !important;
            box-shadow: none !important;
            cursor: not-allowed !important;
            pointer-events: none;
            opacity: 0.7;
        }

    </style>
</head>
<body>

<!-- ===================== DESKTOP (>= 768px) ===================== -->
<div class="tf-desktop-cart" style="display:none;">

    <!-- Header -->
    <header class="dt-cart-header">
        <!-- Left: Logo -->
        <a href="index.php" class="dt-cart-header-logo">
            <span style="font-size:1.8rem;color:#fbbf24;">🍔</span>
            <span>Two<span class="logo-gold">Food</span></span>
        </a>

        <!-- Center: Search -->
        <div class="dt-cart-search-box mx-auto">
            <i class="bi bi-search me-2 fs-6"></i>
            <input type="text" placeholder="ค้นหาเมนูอาหาร..." onkeyup="window.location='index.php?search='+this.value" aria-label="ค้นหาเมนูอาหาร">
        </div>

        <!-- Right: Actions -->
        <div style="display:flex;align-items:center;gap:10px;flex-shrink:0;">
            <!-- Notification -->
            <?php if (isset($_SESSION['user_id'])): ?>
            <div style="position:relative;">
                <a href="my_orders.php" class="dt-cart-hdr-btn" title="การแจ้งเตือน">
                    <i class="bi bi-bell-fill fs-5"></i>
                </a>
            </div>
            <?php endif; ?>

            <!-- Cart Button (active) -->
            <a href="cart.php" class="dt-cart-hdr-btn" style="background:rgba(255,255,255,0.28);border-color:rgba(255,255,255,0.5);">
                <i class="bi bi-cart-fill" style="color:#fbbf24;"></i>
                <span>ตะกร้าสินค้า <?= $cart_count > 0 ? "({$cart_count})" : "" ?></span>
            </a>

            <!-- Profile -->
            <?php if (isset($_SESSION['user_id'])): ?>
            <div class="dropdown">
                <button class="dt-cart-hdr-btn dropdown-toggle border-0" type="button" data-bs-toggle="dropdown" style="background:rgba(255,255,255,0.15);">
                    <div class="bg-warning text-dark fw-bold rounded-circle d-flex align-items-center justify-content-center overflow-hidden shadow-sm" style="width:28px;height:28px;font-size:0.85rem;">
                        <?php if (!empty($_SESSION['profile_image'])): ?>
                            <img src="view_profile_img.php?user_id=<?= (int)$_SESSION['user_id']; ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;" onerror="this.style.display='none';">
                        <?php else: ?>
                            <?= mb_substr($_SESSION['fullname'] ?? 'U', 0, 1, 'UTF-8'); ?>
                        <?php endif; ?>
                    </div>
                    <span><?= htmlspecialchars($_SESSION['fullname'] ?? 'บัญชีผู้ใช้'); ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 mt-2">
                    <li><a class="dropdown-item py-2" href="my_orders.php"><i class="bi bi-receipt me-2 text-purple"></i> ประวัติการสั่งซื้อ</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item py-2 text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i> ออกจากระบบ</a></li>
                </ul>
            </div>
            <?php else: ?>
                <a href="login.php" class="dt-cart-hdr-btn text-decoration-none">เข้าสู่ระบบ</a>
            <?php endif; ?>
        </div>
    </header>

    <!-- Page Wrapper: Sidebar + Main -->
    <div class="dt-cart-wrapper">

        <!-- Left Sidebar -->
        <aside class="dt-cart-sidebar">
            <ul class="dt-cart-nav-list">
                <li>
                    <a href="index.php" class="dt-cart-nav-link">
                        <i class="bi bi-house-door-fill"></i>
                        <span>หน้าหลัก</span>
                    </a>
                </li>
                <li>
                    <a href="index.php#foodGridSection" class="dt-cart-nav-link">
                        <i class="bi bi-cup-hot-fill"></i>
                        <span>เมนูอาหาร</span>
                    </a>
                </li>
                <li>
                    <a href="my_orders.php" class="dt-cart-nav-link">
                        <i class="bi bi-clock-history"></i>
                        <span>ประวัติการสั่งซื้อ</span>
                    </a>
                </li>
                <li>
                    <a href="my_orders.php" class="dt-cart-nav-link">
                        <i class="bi bi-bell-fill"></i>
                        <span>แจ้งเตือน</span>
                    </a>
                </li>
                <li>
                    <a href="cart.php" class="dt-cart-nav-link active">
                        <i class="bi bi-cart-fill"></i>
                        <span>ตะกร้าสินค้า</span>
                    </a>
                </li>
                <li>
                    <a href="javascript:void(0)" onclick="alert('ติดต่อแอดมิน LINE: @twofood')" class="dt-cart-nav-link">
                        <i class="bi bi-chat-dots-fill"></i>
                        <span>ติดต่อแอดมิน</span>
                    </a>
                </li>
            </ul>

            <button class="dt-cart-sidebar-random-btn" onclick="startGlobalRandom()">
                <i class="bi bi-dice-5-fill fs-5"></i>
                <span>🎲 สุ่มอาหาร</span>
            </button>

            <div class="dt-cart-sidebar-promo">
                <div style="font-size:2rem;margin-bottom:4px;">👩‍🍳</div>
                <div class="fw-bold small mb-1" style="color:#581c87;">สั่งง่าย ได้ไว</div>
                <div class="text-muted" style="font-size:0.75rem;">อร่อยทุกเมนู ที่ TwoFood</div>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="dt-cart-main">

            <!-- Page Title Row -->
            <div class="dt-cart-page-title">
                <div>
                    <h2>
                        <div class="page-icon">
                            <i class="bi bi-cart-fill" style="color:#7c3aed;font-size:1.3rem;"></i>
                        </div>
                        ตะกร้าสินค้าของคุณ
                    </h2>
                    <div class="subtitle">ตรวจสอบรายการอาหารก่อนดำเนินการสั่งซื้อ</div>
                </div>
                <a href="index.php" class="dt-cart-back-btn">
                    <i class="bi bi-arrow-left"></i> เลือกอาหารเพิ่ม
                </a>
            </div>

            <?php
            // Compute cart items for desktop
            $dt_total            = 0;
            $dt_items            = [];
            $dt_discount         = 0;
            $dt_unavailable_items = [];
            $dt_available_count  = 0;

            if (!empty($_SESSION['cart'])) {
                foreach ($_SESSION['cart'] as $fid => $qty) {
                    $food_id = intval(explode('_', (string)$fid)[0]);
                    $s = $conn->prepare("SELECT * FROM foods WHERE food_id = ?");
                    $s->execute([$food_id]);
                    $f = $s->fetch(PDO::FETCH_ASSOC);
                    if ($f) {
                        $is_on = ((int)($f['is_available'] ?? 0) === 1);
                        
                        // ดึง Add-ons ของ item นี้
                        $addons_list = [];
                        $addons_sum = 0;
                        if (!empty($_SESSION['cart_addons'][$fid]['addon_ids'])) {
                            $ad_ids = $_SESSION['cart_addons'][$fid]['addon_ids'];
                            if (is_array($ad_ids) && count($ad_ids) > 0) {
                                $q_marks = implode(',', array_fill(0, count($ad_ids), '?'));
                                $st_ad = $conn->prepare("SELECT id, name, price FROM menu_addons WHERE id IN ($q_marks) AND is_active = 1");
                                $st_ad->execute($ad_ids);
                                $addons_list = $st_ad->fetchAll(PDO::FETCH_ASSOC);
                                foreach ($addons_list as $ar) {
                                    $addons_sum += (float)$ar['price'];
                                }
                            }
                        }

                        $effective_unit_price = (float)$f['price'] + $addons_sum;
                        $sub = $effective_unit_price * $qty;

                        if ($is_on) {
                            $dt_total += $sub;
                            // accumulate discount if original_price set
                            if (!empty($f['original_price']) && (float)$f['original_price'] > (float)$f['price']) {
                                $dt_discount += ((float)$f['original_price'] - (float)$f['price']) * $qty;
                            }
                            $dt_available_count += $qty;
                        } else {
                            $dt_unavailable_items[] = $f['food_name'];
                        }

                        $dt_items[] = [
                            'food'            => $f,
                            'qty'             => $qty,
                            'sub'             => $sub,
                            'effective_price' => $effective_unit_price,
                            'addons'          => $addons_list,
                            'item_note'       => trim((string)($_SESSION['cart_addons'][$fid]['note'] ?? '')),
                            'id'              => (string)$fid,
                            'is_available'    => $is_on
                        ];
                    }
                }
            }
            $dt_net = $dt_total; // already discounted pricing
            $has_unavailable = !empty($dt_unavailable_items);
            ?>

            <?php if (!empty($dt_items)): ?>

            <?php if ($has_unavailable): ?>
            <!-- Alert Banner for Unavailable Foods -->
            <div class="cart-alert-unavailable">
                <h5>
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    มีสินค้าบางรายการหมดหรือปิดขายแล้ว
                </h5>
                <ul>
                    <?php foreach ($dt_unavailable_items as $u_name): ?>
                        <li><?= htmlspecialchars($u_name); ?> — สินค้าหมด/ร้านค้าปิดรับออเดอร์เมนูนี้แล้ว ไม่สามารถสั่งซื้อได้</li>
                    <?php endforeach; ?>
                </ul>
                <div class="alert-tip">
                    <i class="bi bi-info-circle-fill me-1"></i> กรุณากดปุ่มถังขยะ <i class="bi bi-trash-fill"></i> เพื่อนำสินค้าที่ปิดขายออกจากตะกร้าก่อนดำเนินการสั่งซื้อ
                </div>
            </div>
            <?php endif; ?>

            <!-- 2-column: Items + Summary -->
            <div class="dt-cart-layout">

                <!-- Left: Item Cards -->
                <div class="dt-cart-items-col">
                    <!-- Section Header -->
                    <div class="dt-cart-items-header">
                        <i class="bi bi-bag-fill" style="color:#7c3aed;font-size:1.1rem;"></i>
                        <div class="section-title">
                            รายการอาหาร
                            <span class="items-count"><?= count($dt_items); ?> รายการ</span>
                        </div>
                    </div>

                    <?php foreach ($dt_items as $item):
                        $f    = $item['food'];
                        $is_avail = $item['is_available'];
                        $isrc = htmlspecialchars(get_food_image_url($f['image'] ?? ''));
                        $hasDiscount = !empty($f['original_price']) && (float)$f['original_price'] > (float)$f['price'];
                    ?>
                    <div class="dt-cart-item-card <?= !$is_avail ? 'is-unavailable' : ''; ?> <?= $item === end($dt_items) ? 'last-item' : ''; ?>">
                        <!-- Image -->
                        <img src="<?= $isrc; ?>" class="item-img"
                             onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';"
                             alt="<?= htmlspecialchars($f['food_name']); ?>">

                        <!-- Info -->
                        <div class="item-info">
                            <div class="item-name">
                                <?= htmlspecialchars($f['food_name']); ?>
                                <?php if (!$is_avail): ?>
                                    <span class="badge-food-disabled">
                                        <i class="bi bi-slash-circle"></i> ปิดขาย / หมด
                                    </span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($item['addons'])): ?>
                            <div class="text-muted small mt-1" style="font-size:0.82rem;">
                                <i class="bi bi-plus-circle text-primary me-1"></i><?= htmlspecialchars(implode(', ', array_map(function($a) { return $a['name'] . ' (+' . number_format($a['price'], 0) . '฿)'; }, $item['addons']))); ?>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($item['item_note'])): ?>
                            <div class="small mt-1 fw-semibold" style="font-size:0.82rem; color:#7c3aed;">
                                <i class="bi bi-chat-left-text-fill me-1"></i>หมายเหตุ: <?= htmlspecialchars($item['item_note']); ?>
                            </div>
                            <?php endif; ?>
                            <?php if (!$is_avail): ?>
                                <div class="text-danger small fw-bold mb-1">
                                    <i class="bi bi-exclamation-circle-fill"></i> ร้านค้าปิดรับออเดอร์เมนูนี้แล้ว ยอดเงินไม่ถูกคิดรวม
                                </div>
                            <?php elseif (!empty($f['description'])): ?>
                            <div class="item-desc"><?= htmlspecialchars($f['description']); ?></div>
                            <?php endif; ?>
                            <div class="item-meta">
                                <div>
                                    <?php if ($hasDiscount): ?>
                                    <small class="text-muted text-decoration-line-through me-1" style="font-size:0.78rem;"><?= number_format($f['original_price'],2); ?> ฿</small>
                                    <?php endif; ?>
                                    <span class="item-price"><?= number_format($item['effective_price'],2); ?> ฿</span>
                                </div>
                                <span class="item-rating">
                                    <i class="bi bi-star-fill"></i> 4.8
                                </span>
                            </div>
                        </div>

                        <!-- Qty Controls -->
                        <?php if ($is_avail): ?>
                        <div class="dt-cart-qty-ctrl" id="qty-ctrl-<?= $item['id']; ?>">
                            <button class="dt-cart-qty-btn dt-qty-change" data-id="<?= $item['id']; ?>" data-action="minus" title="ลด">−</button>
                            <span class="dt-cart-qty-num" id="qty-num-<?= $item['id']; ?>"><?= $item['qty']; ?></span>
                            <button class="dt-cart-qty-btn dt-qty-change" data-id="<?= $item['id']; ?>" data-action="plus" title="เพิ่ม">+</button>
                        </div>
                        <?php else: ?>
                        <div class="dt-cart-qty-ctrl" style="opacity: 0.5; cursor: not-allowed;" title="ไม่สามารถเปลี่ยนจำนวนได้เนื่องจากสินค้าปิดขายแล้ว">
                            <button class="dt-cart-qty-btn" disabled style="cursor: not-allowed; opacity: 0.5;">−</button>
                            <span class="dt-cart-qty-num text-muted"><?= $item['qty']; ?></span>
                            <button class="dt-cart-qty-btn" disabled style="cursor: not-allowed; opacity: 0.5;">+</button>
                        </div>
                        <?php endif; ?>

                        <!-- Sub total -->
                        <div class="item-sub" id="sub-<?= $item['id']; ?>">
                            <?php if ($is_avail): ?>
                                <?= number_format($item['sub'],2); ?> ฿
                            <?php else: ?>
                                <span class="text-muted text-decoration-line-through" style="font-size:0.85rem;"><?= number_format($item['sub'],2); ?> ฿</span>
                            <?php endif; ?>
                        </div>

                        <!-- Delete -->
                        <form method="POST" action="cart.php" style="display:inline;">
                            <?= csrf_field(); ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= $item['id']; ?>">
                            <button type="submit" class="dt-cart-del-btn border-0" title="ลบรายการนี้ออกจากตะกร้า">
                                <i class="bi bi-trash-fill"></i>
                            </button>
                        </form>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Right: Order Summary -->
                <div class="dt-cart-summary">
                    <div class="summary-title">
                        <i class="bi bi-receipt-cutoff fs-5"></i>
                        สรุปคำสั่งซื้อ
                    </div>

                    <div class="summary-row">
                        <span>ยอดรวมสินค้า</span>
                        <span class="val fw-semibold" id="sum-gross"><?= number_format($dt_total + $dt_discount, 2); ?> ฿</span>
                    </div>
                    <?php if ($dt_discount > 0): ?>
                    <div class="summary-row discount">
                        <span>ส่วนลด</span>
                        <span class="val" id="sum-discount">−<?= number_format($dt_discount, 2); ?> ฿</span>
                    </div>
                    <?php else: ?>
                    <div class="summary-row">
                        <span>ส่วนลด</span>
                        <span class="val" id="sum-discount">−0.00 ฿</span>
                    </div>
                    <?php endif; ?>

                    <hr class="summary-divider">

                    <div class="summary-total-row">
                        <span class="total-label">ยอดสุทธิ</span>
                        <span class="total-amount" id="sum-net"><?= number_format($dt_net, 2); ?> ฿</span>
                    </div>

                    <div class="alert alert-danger p-2 mb-3 rounded-3 small text-center fw-semibold tf-rt-store-closed-banner" style="display:<?= !$is_store_open ? 'flex' : 'none' ?>; align-items:center; justify-content:center; gap:6px;">
                        <span>🔴</span><span class="tf-rt-store-closed-msg"><?= htmlspecialchars($store_close_msg); ?></span>
                    </div>
                    <div class="alert alert-success p-2 mb-3 rounded-3 small text-center fw-semibold tf-rt-store-open-banner" style="display:none; align-items:center; justify-content:center; gap:6px;">
                        <span>🟢 ร้านเปิดให้บริการแล้ว สามารถดำเนินการสั่งซื้อได้</span>
                    </div>
                    <?php if (!$is_store_open): ?>
                        <a href="javascript:void(0);" class="checkout-btn btn-disabled tf-rt-cart-checkout-btn" title="ร้านปิดให้บริการชั่วคราว">
                            <i class="bi bi-lock-fill me-1"></i> ร้านปิดให้บริการชั่วคราว
                        </a>
                    <?php elseif ($has_unavailable): ?>
                        <div class="alert alert-danger p-2 mb-3 rounded-3 small text-center fw-semibold">
                            ⚠️ กรุณานำสินค้าที่ปิดขายออกจากตะกร้าก่อนสั่งซื้อ
                        </div>
                        <a href="javascript:void(0);" class="checkout-btn btn-disabled" title="มีสินค้าปิดขายอยู่ในตะกร้า">
                            <i class="bi bi-slash-circle me-1"></i> มีสินค้าที่ปิดขายในตะกร้า
                        </a>
                    <?php elseif ($dt_available_count == 0): ?>
                        <a href="javascript:void(0);" class="checkout-btn btn-disabled">
                            <i class="bi bi-cart-x me-1"></i> ไม่มีสินค้าที่สั่งซื้อได้
                        </a>
                    <?php else: ?>
                        <a href="checkout.php" class="checkout-btn tf-rt-cart-checkout-btn">
                            <i class="bi bi-bag-check-fill"></i>
                            ดำเนินการสั่งซื้อ →
                        </a>
                    <?php endif; ?>
                </div>

            </div><!-- /.dt-cart-layout -->

            <?php else: ?>

            <!-- Empty Cart -->
            <div class="dt-cart-empty">
                <div class="empty-icon">🛒</div>
                <h3>ตะกร้าของคุณยังว่าง</h3>
                <p>เลือกเมนูอาหารที่ชอบเพื่อเพิ่มลงตะกร้าได้เลย</p>
                <a href="index.php" class="empty-btn">
                    🍴 เลือกอาหาร
                </a>
            </div>

            <?php endif; ?>

        </main>
    </div><!-- /.dt-cart-wrapper -->

</div><!-- /.tf-desktop-cart -->

<!-- Desktop Footer -->
<footer class="dt-cart-footer tf-desktop-footer" style="display:none;">
    <a href="index.php" class="footer-logo">
        <span style="font-size:1.6rem;">🍔</span>
        <span>Two<span class="logo-gold">Food</span></span>
    </a>
    <div class="footer-tagline">บริการสั่งอาหารออนไลน์ สะดวก รวดเร็ว อร่อยทุกคำสั่ง</div>
    <div class="footer-copy">© <?= date('Y'); ?> TwoFood. All rights reserved.</div>
</footer>



<!-- ===================== MOBILE (<= 767px) ===================== -->
<div class="tf-mobile-cart" style="display:none;">

    <!-- Header -->
    <header class="m-cart-header">
        <a href="index.php" class="brand-link">
            <span style="font-size:1.5rem;line-height:1;">🍔</span>
            <span class="brand-text">Two<span>Food</span></span>
        </a>
        <div class="header-right">
            <a href="javascript:void(0)" onclick="startGlobalRandom()" class="btn-random-food" title="สุ่มอาหาร">
                <i class="bi bi-dice-5-fill"></i> สุ่ม
            </a>
            <a href="my_orders.php" class="btn-bell" title="ออเดอร์">
                <i class="bi bi-bell-fill"></i>
            </a>
            <?php if (isset($_SESSION['user_id'])): ?>
                <a href="profile.php" class="btn-avatar" title="โปรไฟล์" style="overflow:hidden;">
                    <?php if (!empty($_SESSION['profile_image'])): ?>
                        <img src="view_profile_img.php?user_id=<?= (int)$_SESSION['user_id']; ?>" style="width:100%;height:100%;object-fit:cover;" onerror="this.style.display='none';">
                    <?php else: ?>
                        <?= mb_substr($_SESSION['fullname'] ?? 'U', 0, 1, 'UTF-8'); ?>
                    <?php endif; ?>
                </a>
            <?php else: ?>
                <a href="login.php" style="background:#fff;color:#5B21D8;border-radius:999px;padding:5px 14px;font-size:0.78rem;font-weight:700;text-decoration:none;">เข้าสู่ระบบ</a>
            <?php endif; ?>
        </div>
    </header>

    <!-- Top Segment Switcher -->
    <div class="m-top-switcher-container">
        <div class="m-top-switcher">
            <a href="my_orders.php" class="m-switcher-btn">
                <i class="bi bi-clipboard-check-fill"></i> ออเดอร์ของฉัน
            </a>
            <a href="cart.php" class="m-switcher-btn active">
                <i class="bi bi-cart-fill"></i> ตะกร้าสินค้า
            </a>
        </div>
    </div>

    <!-- Main Content -->
    <div class="m-cart-main">

        <!-- Title Row -->
        <div class="m-cart-title">
            <div class="title-left">
                <div class="icon-wrap">
                    <i class="bi bi-cart-fill" style="color:#7C3AED;font-size:1.25rem;"></i>
                </div>
                <h2>ตะกร้าสินค้าของคุณ</h2>
            </div>
            <a href="index.php" class="back-link">กลับไปหน้าเมนู <i class="bi bi-chevron-right"></i></a>
        </div>

        <?php
        // Fetch cart items for mobile section
        $m_total            = 0;
        $m_items            = [];
        $m_unavailable_items = [];
        $m_available_count  = 0;

        if (!empty($_SESSION['cart'])) {
            foreach ($_SESSION['cart'] as $fid => $q) {
                $food_id = intval(explode('_', (string)$fid)[0]);
                $stm = $conn->prepare("SELECT * FROM foods WHERE food_id = ?");
                $stm->execute([$food_id]);
                $fd = $stm->fetch(PDO::FETCH_ASSOC);
                if ($fd) {
                    $is_on = ((int)($fd['is_available'] ?? 0) === 1);
                    $base_price = (float)$fd['price'];
                    
                    // ดึง Add-on ที่ผูกกับรายการนี้
                    $m_addons_list = [];
                    $m_addons_price = 0;
                    if (!empty($_SESSION['cart_addons'][$fid]['addon_ids'])) {
                        $m_ad_ids = $_SESSION['cart_addons'][$fid]['addon_ids'];
                        if (is_array($m_ad_ids) && count($m_ad_ids) > 0) {
                            $m_placeholders = implode(',', array_fill(0, count($m_ad_ids), '?'));
                            $m_ad_stmt = $conn->prepare("SELECT id, name, price FROM menu_addons WHERE id IN ($m_placeholders) AND is_active = 1");
                            $m_ad_stmt->execute($m_ad_ids);
                            $m_addons_list = $m_ad_stmt->fetchAll(PDO::FETCH_ASSOC);
                            foreach ($m_addons_list as $m_ad) {
                                $m_addons_price += (float)$m_ad['price'];
                            }
                        }
                    }

                    $effective_unit_price = $base_price + $m_addons_price;
                    $sm = $effective_unit_price * $q;

                    if ($is_on) {
                        $m_total += $sm;
                        $m_available_count += $q;
                    } else {
                        $m_unavailable_items[] = $fd['food_name'];
                    }

                    $m_items[] = [
                        'food'            => $fd,
                        'qty'             => $q,
                        'sum'             => $sm,
                        'effective_price' => $effective_unit_price,
                        'addons'          => $m_addons_list,
                        'item_note'       => trim((string)($_SESSION['cart_addons'][$fid]['note'] ?? '')),
                        'id'              => (string)$fid,
                        'is_available'    => $is_on
                    ];
                }
            }
        }
        $m_has_unavailable = !empty($m_unavailable_items);
        ?>

        <?php if (!empty($m_items)): ?>

        <?php if ($m_has_unavailable): ?>
        <!-- Mobile Unavailable Foods Alert -->
        <div class="cart-alert-unavailable" style="padding: 12px 14px; margin-bottom: 14px; border-radius: 14px;">
            <h5 style="font-size: 0.92rem; margin-bottom: 6px;">
                <i class="bi bi-exclamation-triangle-fill"></i>
                มีสินค้าบางรายการหมดหรือปิดขายแล้ว
            </h5>
            <ul style="padding-left: 18px; font-size: 0.8rem;">
                <?php foreach ($m_unavailable_items as $mu_name): ?>
                    <li><?= htmlspecialchars($mu_name); ?> — สินค้าหมด/ปิดขายแล้ว</li>
                <?php endforeach; ?>
            </ul>
            <div class="alert-tip" style="font-size: 0.74rem; margin-top: 6px;">
                <i class="bi bi-trash-fill"></i> กรุณากดปุ่มลบรายการสีแดงเพื่อนำสินค้าที่ปิดขายออกจากตะกร้า
            </div>
        </div>
        <?php endif; ?>

        <!-- Table Card with items -->
        <div class="m-cart-card">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th style="width:36%;">รายการอาหาร</th>
                        <th style="width:18%;">ราคา/ชิ้น</th>
                        <th style="width:14%;">จำนวน</th>
                        <th style="width:19%;">ราคารวม</th>
                        <th style="width:13%;">ลบ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($m_items as $it):
                        $f = $it['food'];
                        $is_avail = $it['is_available'];
                        $isrc = htmlspecialchars(get_food_image_url($f['image'] ?? ''));
                    ?>
                    <tr class="<?= !$is_avail ? 'm-item-unavailable' : ''; ?>">
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <img src="<?= $isrc; ?>" class="m-food-img"
                                     onerror="this.src='https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=200&auto=format&fit=crop';">
                                <div>
                                    <div class="m-food-name"><?= htmlspecialchars($f['food_name']); ?></div>
                                    <?php if (!empty($it['addons'])): ?>
                                        <div class="text-muted" style="font-size:0.7rem;line-height:1.2;">
                                            + <?= htmlspecialchars(implode(', ', array_map(function($a) { return $a['name']; }, $it['addons']))); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($it['item_note'])): ?>
                                        <div style="font-size:0.7rem;line-height:1.2;color:#7c3aed;">
                                            <i class="bi bi-chat-left-text me-1"></i><?= htmlspecialchars($it['item_note']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!$is_avail): ?>
                                        <span class="m-badge-disabled">หมด / ปิดขาย</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td class="m-price-col">
                            <?php if (!empty($f['original_price']) && (float)$f['original_price'] > (float)$f['price']): ?>
                                <small class="text-muted text-decoration-line-through d-block" style="font-size:0.63rem;"><?= number_format($f['original_price'],2); ?>฿</small>
                            <?php endif; ?>
                            <?= number_format($it['effective_price'],2); ?>฿
                        </td>
                        <td class="text-center">
                            <span class="m-qty-badge" <?= !$is_avail ? 'style="opacity:0.6;background:#fee2e2;color:#dc2626;"' : ''; ?>><?= $it['qty']; ?></span>
                        </td>
                        <td class="m-sub-col">
                            <?php if ($is_avail): ?>
                                <?= number_format($it['sum'],2); ?>฿
                            <?php else: ?>
                                <span class="text-muted text-decoration-line-through" style="font-size:0.75rem;"><?= number_format($it['sum'],2); ?>฿</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <form method="POST" action="cart.php" style="display:inline;">
                                <?= csrf_field(); ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $it['id']; ?>">
                                <button type="submit" class="m-del-btn border-0" title="ลบรายการนี้">
                                    <i class="bi bi-trash-fill"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Total + Checkout -->
        <div class="m-cart-total">
            <div>
                <div class="total-label">ยอดรวมทั้งหมด (เฉพาะรายการที่เปิดขาย)</div>
                <div class="total-amount"><?= number_format($m_total,2); ?> <span>บาท</span></div>
            </div>
            <div class="alert alert-danger p-2 mb-0 rounded-3 small text-center fw-semibold tf-rt-store-closed-banner" style="display:<?= !$is_store_open ? 'flex' : 'none' ?>; align-items:center; justify-content:center; gap:6px; font-size:0.78rem;">
                <span>🔴</span><span class="tf-rt-store-closed-msg"><?= htmlspecialchars($store_close_msg); ?></span>
            </div>
            <div class="alert alert-success p-2 mb-0 rounded-3 small text-center fw-semibold tf-rt-store-open-banner" style="display:none; align-items:center; justify-content:center; gap:6px; font-size:0.78rem;">
                <span>🟢 ร้านเปิดให้บริการแล้ว</span>
            </div>
            <?php if (!$is_store_open): ?>
                <a href="javascript:void(0);" class="m-checkout-btn btn-disabled tf-rt-cart-checkout-btn">
                    <i class="bi bi-lock-fill me-1"></i> ร้านปิดให้บริการชั่วคราว
                </a>
            <?php elseif ($m_has_unavailable): ?>
                <div class="alert alert-danger p-2 mb-0 rounded-3 small text-center fw-semibold" style="font-size:0.78rem;">
                    ⚠️ มีสินค้าปิดขายในตะกร้า กรุณากดลบออกก่อนสั่งซื้อ
                </div>
                <a href="javascript:void(0);" class="m-checkout-btn btn-disabled">
                    <i class="bi bi-slash-circle me-1"></i> มีสินค้าที่ปิดขายในตะกร้า
                </a>
            <?php elseif ($m_available_count == 0): ?>
                <a href="javascript:void(0);" class="m-checkout-btn btn-disabled">
                    <i class="bi bi-cart-x me-1"></i> ไม่มีสินค้าที่สั่งซื้อได้
                </a>
            <?php else: ?>
                <a href="checkout.php" class="m-checkout-btn tf-rt-cart-checkout-btn">
                    <i class="bi bi-bag-check-fill me-2"></i> ดำเนินการสั่งซื้อสินค้า
                </a>
            <?php endif; ?>
        </div>

        <?php else: ?>

        <!-- Empty Cart -->
        <div class="m-empty-card">
            <!-- Table header matching reference -->
            <div class="m-empty-thead">
                <span>รายการอาหาร</span>
                <span>ราคา/<br>ชิ้น</span>
                <span>จำนวน</span>
                <span>ราคา<br>รวม</span>
                <span>จัดการ</span>
            </div>
            <div class="m-empty-body">
                <!-- Cute Cart Illustration -->
                <div class="m-empty-illustration">
                    <span class="m-empty-plus" style="top:10px;left:8px;font-size:0.75rem;">+</span>
                    <span class="m-empty-plus" style="top:16px;right:6px;font-size:1rem;">+</span>
                    <span class="m-empty-plus" style="bottom:12px;left:6px;font-size:1rem;">+</span>
                    <span class="m-empty-plus" style="bottom:8px;right:8px;font-size:0.75rem;">+</span>
                    <!-- Cart SVG -->
                    <svg viewBox="0 0 80 80" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <rect x="14" y="28" width="48" height="30" rx="8" fill="#C4B5FD"/>
                        <ellipse cx="40" cy="36" rx="14" ry="8" fill="#DDD6FE" opacity="0.7"/>
                        <ellipse cx="33" cy="36" rx="3" ry="3.5" fill="#7C3AED"/>
                        <ellipse cx="47" cy="36" rx="3" ry="3.5" fill="#7C3AED"/>
                        <path d="M34 44 Q40 50 46 44" stroke="#7C3AED" stroke-width="2" stroke-linecap="round" fill="none"/>
                        <path d="M22 28 L18 18 Q16 14 20 14 L22 14" stroke="#7C3AED" stroke-width="2.5" stroke-linecap="round" fill="none"/>
                        <path d="M58 28 L62 18 Q64 14 60 14 L58 14" stroke="#7C3AED" stroke-width="2.5" stroke-linecap="round" fill="none"/>
                        <circle cx="28" cy="63" r="5" fill="#7C3AED"/>
                        <circle cx="52" cy="63" r="5" fill="#7C3AED"/>
                        <circle cx="28" cy="63" r="2.5" fill="#EDE9FE"/>
                        <circle cx="52" cy="63" r="2.5" fill="#EDE9FE"/>
                    </svg>
                    <div class="m-empty-heart">❤️</div>
                </div>
                <h4>ไม่มีสินค้าในตะกร้าของคุณ</h4>
                <p>ลองเลือกเมนูอร่อย ๆ ที่คุณชื่นชอบ<br>แล้วมาสั่งกันเลย!</p>
                <a href="index.php" class="m-btn-order">
                    <i class="bi bi-flower2"></i> เลือกซื้ออาหารเลย
                </a>
            </div>
        </div>

        <?php endif; ?>
    </div><!-- /m-cart-main -->

    <!-- Bottom Nav -->
    <nav class="m-bottom-nav">
        <a href="index.php" class="m-nav-item">
            <i class="bi bi-house-door-fill"></i>
            <span>หน้าแรก</span>
        </a>
        <a href="leaderboard.php" class="m-nav-item">
            <i class="bi bi-trophy-fill"></i>
            <span>ลีดเดอร์บอร์ด</span>
        </a>
        <a href="cart.php" class="m-nav-item active">
            <i class="bi bi-cart-fill"></i>
            <span>ตะกร้า</span>
            <?php if ($cart_count > 0): ?>
                <span class="m-nav-badge"><?= $cart_count; ?></span>
            <?php endif; ?>
        </a>
        <?php if (isset($_SESSION['user_id'])): ?>
            <a href="profile.php" class="m-nav-item">
                <i class="bi bi-person-fill"></i>
                <span>โปรไฟล์</span>
            </a>
        <?php else: ?>
            <a href="login.php" class="m-nav-item">
                <i class="bi bi-box-arrow-in-right"></i>
                <span>เข้าสู่ระบบ</span>
            </a>
        <?php endif; ?>
    </nav>

</div><!-- /tf-mobile-cart -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<?php include 'random_modal.php'; ?>
<script>
/* ── Desktop Cart AJAX qty controls ── */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.dt-qty-change').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var id     = this.dataset.id;
            var action = this.dataset.action;

            // Disable buttons momentarily to prevent double-click
            var ctrl = document.getElementById('qty-ctrl-' + id);
            if (ctrl) ctrl.querySelectorAll('button').forEach(b => b.disabled = true);

            fetch('cart_update.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': '<?= csrf_token(); ?>'
                },
                body: 'id=' + encodeURIComponent(id) + '&action=' + encodeURIComponent(action) + '&csrf_token=' + encodeURIComponent('<?= csrf_token(); ?>')
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.ok) {
                        alert(data.error || 'ไม่สามารถดำเนินการได้ เนื่องจากสินค้านี้ปิดขายแล้ว');
                        window.location.reload();
                        return;
                    }

                    if (data.removed) {
                        // Animate and remove the card
                        var card = ctrl ? ctrl.closest('.dt-cart-item-card') : null;
                        if (card) {
                            card.style.transition = 'opacity 0.3s ease, max-height 0.3s ease';
                            card.style.opacity    = '0';
                            card.style.overflow   = 'hidden';
                            card.style.maxHeight  = card.offsetHeight + 'px';
                            setTimeout(function () {
                                card.style.maxHeight = '0';
                                card.style.padding   = '0';
                                card.style.border    = 'none';
                            }, 10);
                            setTimeout(function () {
                                card.remove();
                                if (data.isEmpty) {
                                    // Reload to show empty state
                                    window.location.reload();
                                }
                            }, 320);
                        }
                    } else {
                        // Update qty display
                        var qtyEl = document.getElementById('qty-num-' + id);
                        if (qtyEl) qtyEl.textContent = data.newQty;

                        // Update sub-total for this item
                        var subEl = document.getElementById('sub-' + id);
                        if (subEl) subEl.textContent = data.subTotal + ' ฿';

                        // Re-enable buttons
                        if (ctrl) ctrl.querySelectorAll('button').forEach(b => b.disabled = false);
                    }

                    // Update summary panel
                    var grossEl    = document.getElementById('sum-gross');
                    var discEl     = document.getElementById('sum-discount');
                    var netEl      = document.getElementById('sum-net');
                    var hdrBadge   = document.querySelector('.dt-cart-hdr-btn span');

                    if (grossEl)  grossEl.textContent    = data.grandTotal + ' ฿';
                    if (discEl)   discEl.textContent      = '−' + data.discount + ' ฿';
                    if (netEl)    netEl.textContent       = data.net + ' ฿';

                    // Update header cart count button
                    document.querySelectorAll('.dt-cart-hdr-btn span').forEach(function (el) {
                        if (el.textContent.includes('ตะกร้า')) {
                            el.textContent = 'ตะกร้าสินค้า' + (data.cartCount > 0 ? ' (' + data.cartCount + ')' : '');
                        }
                    });
                })
                .catch(function () {
                    // On error fall back to page reload
                    window.location.reload();
                });
        });
        window.addEventListener('cartUpdated', function () {
            window.location.reload();
        });
    });

<?php
$sb_frontend_cfg = supabase_frontend_config();
?>
<script>
    window.TWOFOOD_REALTIME_CONFIG = <?= json_encode([
        'enabled'             => $sb_frontend_cfg['enabled'],
        'url'                 => $sb_frontend_cfg['url'],
        'anonKey'             => $sb_frontend_cfg['anonKey'],
        'foodImgBase'         => get_food_image_base_url(),
        'placeholderImg'      => FOOD_IMAGE_PLACEHOLDER,
        'initialStoreOpen'    => $is_store_open,
        'initialCloseMessage' => $store_close_msg,
    ], JSON_UNESCAPED_UNICODE); ?>;
    window.addEventListener('tf:realtimeStoreUpdated', function (e) {
        if (e && e.detail && e.detail.is_open !== undefined) {
            const isOpen = !!e.detail.is_open;
            document.querySelectorAll('.tf-rt-cart-checkout-btn').forEach(btn => {
                if (!isOpen) {
                    btn.classList.add('btn-disabled');
                    btn.setAttribute('href', 'javascript:void(0);');
                    btn.innerHTML = '<i class="bi bi-lock-fill me-1"></i> ร้านปิดให้บริการชั่วคราว';
                } else {
                    btn.classList.remove('btn-disabled');
                    btn.setAttribute('href', 'checkout.php');
                    btn.innerHTML = btn.classList.contains('m-checkout-btn')
                        ? '<i class="bi bi-bag-check-fill me-2"></i> ดำเนินการสั่งซื้อสินค้า'
                        : '<i class="bi bi-bag-check-fill"></i> ดำเนินการสั่งซื้อ →';
                }
            });
        }
    });
</script>
<?php if ($sb_frontend_cfg['enabled']): ?>
<script src="https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2"></script>
<?php endif; ?>
<script src="<?= htmlspecialchars(asset_url('assets/js/supabase-realtime.js')); ?>"></script>
<script src="assets/js/chat.js"></script>
</body>
</html>