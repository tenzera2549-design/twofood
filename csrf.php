<?php
/**
 * csrf.php - โมดูลป้องกัน Cross-Site Request Forgery (CSRF Protection)
 * TwoFood Security Module
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * ดึงหรือสร้าง CSRF Token ประจำ Session
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * สร้าง HTML input hidden สำหรับใส่ในแบบฟอร์ม POST
 */
function csrf_field(): string {
    $token = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * ตรวจสอบความถูกต้องของ CSRF Token (ตรวจทั้ง $_POST และ HTTP Header)
 * หากไม่ถูกต้องให้ตอบกลับ 403 Forbidden และยุติการทำงานทันที
 */
function csrf_verify(): void {
    // ตรวจสอบเฉพาะ Request ที่เป็น State-changing (POST, PUT, DELETE, PATCH)
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array(strtoupper($method), ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
        return;
    }

    $session_token = $_SESSION['csrf_token'] ?? '';
    if (empty($session_token)) {
        csrf_reject('Session หมดอายุหรือไม่พบ CSRF Token กรุณารีเฟรชหน้าเว็บและลองใหม่อีกครั้ง');
    }

    // ดึง Token จาก $_POST หรือ HTTP Headers
    $submitted_token = $_POST['csrf_token'] 
        ?? $_SERVER['HTTP_X_CSRF_TOKEN'] 
        ?? $_SERVER['HTTP_X_XSRF_TOKEN'] 
        ?? '';

    // หากรับข้อมูลเป็น JSON raw payload
    if (empty($submitted_token)) {
        $raw_input = file_get_contents('php://input');
        if (!empty($raw_input)) {
            $json_data = json_decode($raw_input, true);
            if (is_array($json_data) && !empty($json_data['csrf_token'])) {
                $submitted_token = $json_data['csrf_token'];
            }
        }
    }

    if (empty($submitted_token) || !hash_equals($session_token, (string)$submitted_token)) {
        csrf_reject('คำขอไม่ถูกต้องหรือหมดอายุ (CSRF Token mismatch) กรุณารีเฟรชหน้าเว็บและลองใหม่อีกครั้ง');
    }
}

/**
 * ส่งการปฏิเสธคำขอเมื่อ CSRF ล้มเหลว
 */
function csrf_reject(string $message = 'Forbidden'): void {
    http_response_code(403);
    
    // ตรวจสอบว่าเป็นคำขอแบบ AJAX / JSON หรือไม่
    $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || !empty($_SERVER['HTTP_X_CSRF_TOKEN'])
        || (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json'))
        || (str_starts_with(basename($_SERVER['SCRIPT_NAME'] ?? ''), 'api_'))
        || (str_starts_with(basename($_SERVER['SCRIPT_NAME'] ?? ''), 'upload_'))
        || (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'cart_update.php');

    if ($is_ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error'   => $message,
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // แสดงหน้าข้อผิดพลาด 403 แบบเป็นมิตร
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html>
    <html lang="th">
    <head>
        <meta charset="UTF-8">
        <title>403 ไม่ได้รับอนุญาต - TwoFood Security</title>
        <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@400;600;700&display=swap" rel="stylesheet">
        <style>
            body { font-family: "Prompt", sans-serif; background: #FAF5FF; color: #1E1B4B; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 20px; box-sizing: border-box; }
            .card { background: #fff; border-radius: 20px; padding: 32px; max-width: 480px; width: 100%; text-align: center; box-shadow: 0 10px 30px rgba(124,58,237,0.12); border: 1.5px solid #EDE9FE; }
            .icon { font-size: 3rem; margin-bottom: 12px; }
            h2 { margin: 0 0 10px; font-weight: 700; color: #7C3AED; }
            p { color: #64748B; font-size: 0.95rem; line-height: 1.5; margin: 0 0 24px; }
            a { display: inline-block; background: linear-gradient(135deg, #7C3AED, #6D28D9); color: #fff; text-decoration: none; padding: 10px 24px; border-radius: 999px; font-weight: 600; font-size: 0.9rem; }
        </style>
    </head>
    <body>
        <div class="card">
            <div class="icon">🛡️</div>
            <h2>คำขอนี้ถูกปฏิเสธ (403 Forbidden)</h2>
            <p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>
            <a href="javascript:history.back()">← กลับไปหน้าที่แล้ว</a>
        </div>
    </body>
    </html>';
    exit();
}

