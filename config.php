<?php
/**
 * config.php - การตั้งค่าระบบสำหรับ Production (Production Security Configuration)
 * TwoFood Security Module
 */

// 1. ปิดการแสดงผลข้อผิดพลาดหน้าเว็บ และเปิดการบันทึกข้อผิดพลาดลงไฟล์ Log
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// กำหนดตำแหน่งบันทึก Error Log ส่วนกลาง (เก็บในโฟลเดอร์ logs/)
$log_dir = __DIR__ . '/logs';
if (!is_dir($log_dir)) {
    @mkdir($log_dir, 0755, true);
}
if (is_dir($log_dir) && is_writable($log_dir)) {
    ini_set('error_log', $log_dir . '/app_error_' . date('Y-m') . '.log');
}

// 2. ตั้งค่า Timezone ประจำประเทศไทย
date_default_timezone_set('Asia/Bangkok');

// 2.1 กำหนดระยะเวลาแจ้งเตือนล่วงหน้าก่อนถึงเวลารับอาหาร (นาที)
if (!defined('PICKUP_ALERT_MINUTES')) {
    define('PICKUP_ALERT_MINUTES', 3);
}

// 3. กำหนด Security Headers พื้นฐาน
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-XSS-Protection: 1; mode=block');
}

// 4. ตั้งค่า Session Cookie Security ก่อนเริ่มต้น session_start()
if (session_status() === PHP_SESSION_NONE) {
    $is_https = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $is_https,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

// 5. Base path / asset_url helper (รองรับทั้ง root domain บน Render และ subfolder บน localhost)
if (!function_exists('app_base_path')) {
    function app_base_path(): string {
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
        if ($dir === '.' || $dir === '') {
            return '';
        }
        return $dir;
    }
}

if (!function_exists('asset_url')) {
    function asset_url(string $path): string {
        $clean = ltrim($path, '/');
        $base  = app_base_path();
        $fullPath = __DIR__ . '/' . $clean;
        $ver = is_file($fullPath) ? ('?v=' . filemtime($fullPath)) : '';
        return ($base !== '' ? $base : '') . '/' . $clean . $ver;
    }
}

