<?php
require_once __DIR__ . '/config.php';
/**
 * auth_check.php - ระบบตรวจสอบสิทธิ์ส่วนกลาง (Centralized Authentication & Authorization)
 * TwoFood Security Module
 */

// เริ่มต้น Session อย่างปลอดภัย และไม่เริ่มซ้ำหากมี Session ทำงานอยู่แล้ว
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * ตรวจสอบว่าเป็น Request ประเภท AJAX / API หรือไม่
 */
function is_api_request(): bool {
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        return true;
    }
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (strpos($accept, 'application/json') !== false) {
        return true;
    }
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (str_starts_with($script, 'api_')) {
        return true;
    }
    return false;
}

/**
 * ส่งการปฏิเสธการเข้าถึง (Unauthorized / Forbidden)
 */
function reject_unauthorized(string $message = 'สิทธิ์การเข้าถึงไม่ถูกต้อง กรุณาเข้าสู่ระบบ'): void {
    if (is_api_request()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => $message
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // หากเป็นการเรียกผ่านเบราว์เซอร์ปกติ ให้นำทางไปยังหน้า login.php ทันที
    header("Location: login.php");
    exit();
}

function reject_forbidden(string $message = 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้'): void {
    if (is_api_request()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => $message
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    header("Location: login.php");
    exit();
}

function ensure_remembered_session(): void {
    if (!empty($_SESSION['user_id'])) {
        return;
    }
    if (!empty($_COOKIE['twofood_remember'])) {
        require_once __DIR__ . '/condb.php';
        require_once __DIR__ . '/remember_me.php';
        if (isset($conn) && $conn instanceof PDO) {
            remember_me_restore($conn);
        }
    }
}

/**
 * ตรวจสอบว่าผู้ใช้ล็อกอินแล้วหรือไม่ (สำหรับสมาชิกลูกค้าทั่วไป)
 */
function require_login(): void {
    ensure_remembered_session();
    if (empty($_SESSION['user_id'])) {
        reject_unauthorized('กรุณาเข้าสู่ระบบก่อนทำรายการ');
    }
}

/**
 * ตรวจสอบสิทธิ์เฉพาะผู้ดูแลระบบ (Admin)
 */
function require_admin(): void {
    ensure_remembered_session();
    // ต้องมี user_id ใน Session
    if (empty($_SESSION['user_id'])) {
        reject_unauthorized('กรุณาเข้าสู่ระบบก่อนทำรายการ');
    }

    // ตรวจสอบ role ต้องเป็น admin เท่านั้น
    $role = $_SESSION['role'] ?? '';
    if ($role !== 'admin') {
        reject_forbidden('เฉพาะผู้ดูแลระบบ (Admin) เท่านั้นที่ได้รับอนุญาต');
    }
}

/**
 * ตรวจสอบสิทธิ์สำหรับหน้าออเดอร์/ห้องครัว (อนุญาตเฉพาะ admin และ kitchen)
 */
function require_kitchen_or_admin(): void {
    ensure_remembered_session();
    // ต้องมี user_id ใน Session
    if (empty($_SESSION['user_id'])) {
        reject_unauthorized('กรุณาเข้าสู่ระบบก่อนทำรายการ');
    }

    // ตรวจสอบ role ต้องเป็น admin หรือ kitchen เท่านั้น
    $role = $_SESSION['role'] ?? '';
    if (!in_array($role, ['admin', 'kitchen'], true)) {
        reject_forbidden('เฉพาะผู้ดูแลระบบหรือฝ่ายห้องครัวเท่านั้นที่ได้รับอนุญาต');
    }
}
