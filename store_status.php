<?php
/**
 * store_status.php - ระบบเปิด/ปิดร้านสำหรับแม่ค้า (kitchen) และแอดมิน (admin)
 * ใช้ได้ทั้งการ require_once เพื่ออ่านสถานะร้าน และเรียก POST ผ่าน AJAX เพื่อสลับสถานะ
 */

if (!function_exists('ensure_store_settings_table')) {
    function ensure_store_settings_table(PDO $conn): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $conn->exec("
                CREATE TABLE IF NOT EXISTS store_settings (
                    setting_key VARCHAR(64) PRIMARY KEY,
                    setting_value TEXT NOT NULL DEFAULT '',
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_by INTEGER NULL
                )
            ");
        } catch (Exception $e) {
            error_log('ensure_store_settings_table error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('get_store_status')) {
    /**
     * อ่านสถานะเปิด/ปิดร้านปัจจุบัน
     * @return array{is_open: bool, close_message: string, updated_at: ?string}
     */
    function get_store_status(PDO $conn, bool $fresh = false): array {
        static $cached = null;
        if ($cached !== null && !$fresh) {
            return $cached;
        }

        $defaultMsg = 'ขณะนี้ร้านปิดให้บริการชั่วคราว กรุณากลับมาสั่งใหม่อีกครั้ง';
        $result = [
            'is_open'       => true,
            'close_message' => $defaultMsg,
            'updated_at'    => null,
        ];

        try {
            ensure_store_settings_table($conn);
            $stmt = $conn->query("SELECT setting_key, setting_value, updated_at FROM store_settings WHERE setting_key IN ('store_is_open', 'store_close_message')");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                if ($r['setting_key'] === 'store_is_open') {
                    $val = strtolower(trim((string)$r['setting_value']));
                    $result['is_open'] = !in_array($val, ['0', 'false', 'closed', 'off'], true);
                    $result['updated_at'] = $r['updated_at'] ?? null;
                } elseif ($r['setting_key'] === 'store_close_message' && trim((string)$r['setting_value']) !== '') {
                    $result['close_message'] = trim((string)$r['setting_value']);
                }
            }
        } catch (Exception $e) {
            error_log('get_store_status error: ' . $e->getMessage());
        }

        $cached = $result;
        return $result;
    }
}

if (!function_exists('set_store_status')) {
    function set_store_status(PDO $conn, bool $isOpen, string $closeMessage = '', int $userId = 0): bool {
        ensure_store_settings_table($conn);
        $val = $isOpen ? '1' : '0';
        $uid = $userId > 0 ? $userId : null;

        $stmt = $conn->prepare("
            INSERT INTO store_settings (setting_key, setting_value, updated_at, updated_by)
            VALUES (?, ?, CURRENT_TIMESTAMP, ?)
            ON CONFLICT (setting_key)
            DO UPDATE SET setting_value = EXCLUDED.setting_value,
                          updated_at = CURRENT_TIMESTAMP,
                          updated_by = EXCLUDED.updated_by
        ");
        $stmt->execute(['store_is_open', $val, $uid]);

        $msg = trim($closeMessage);
        if ($msg !== '') {
            $msg = preg_replace('/\s+/u', ' ', $msg);
            if (mb_strlen($msg, 'UTF-8') > 200) {
                $msg = mb_substr($msg, 0, 200, 'UTF-8');
            }
            $stmt->execute(['store_close_message', $msg, $uid]);
        }
        return true;
    }
}

// หากเรียกไฟล์นี้โดยตรง (AJAX POST / GET status)
if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'store_status.php') {
    require_once __DIR__ . '/auth_check.php';
    require_once __DIR__ . '/condb.php';
    require_once __DIR__ . '/csrf.php';

    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_kitchen_or_admin();
        csrf_verify();

        $rawOpen = trim((string)($_POST['is_open'] ?? ''));
        $isOpen  = in_array(strtolower($rawOpen), ['1', 'true', 'open', 'on'], true);
        $msg     = trim((string)($_POST['close_message'] ?? ''));
        $uid     = (int)($_SESSION['user_id'] ?? 0);

        try {
            set_store_status($conn, $isOpen, $msg, $uid);
            $latest = get_store_status($conn, true);
            echo json_encode([
                'success'       => true,
                'is_open'       => $latest['is_open'],
                'close_message' => $latest['close_message'],
            ], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            error_log('store_status POST error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'ไม่สามารถบันทึกสถานะร้านได้'], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    $latest = get_store_status($conn, true);
    echo json_encode([
        'success'       => true,
        'is_open'       => $latest['is_open'],
        'close_message' => $latest['close_message'],
    ], JSON_UNESCAPED_UNICODE);
    exit();
}
