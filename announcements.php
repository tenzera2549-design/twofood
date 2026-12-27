<?php
/**
 * announcements.php - ระบบประกาศแจ้งเตือนลูกค้าแบบ Real-time (ผ่าน Supabase Realtime)
 * ใช้ได้ทั้ง require_once เพื่อดึงประกาศ และ POST ผ่าน AJAX จากหน้าแม่ค้า/แอดมิน
 */

if (!function_exists('ensure_announcements_table')) {
    function ensure_announcements_table(PDO $conn): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $conn->exec("
                CREATE TABLE IF NOT EXISTS public.store_announcements (
                    id SERIAL PRIMARY KEY,
                    title VARCHAR(160) NOT NULL,
                    message TEXT NOT NULL,
                    level VARCHAR(24) NOT NULL DEFAULT 'info',
                    is_active BOOLEAN NOT NULL DEFAULT TRUE,
                    created_by INTEGER NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )
            ");
        } catch (Exception $e) {
            error_log('ensure_announcements_table error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('get_active_announcements')) {
    function get_active_announcements(PDO $conn, int $limit = 10): array {
        ensure_announcements_table($conn);
        $limit = max(1, min(50, $limit));
        try {
            $stmt = $conn->prepare("
                SELECT id, title, message, level, is_active, created_at
                FROM public.store_announcements
                WHERE is_active = TRUE
                ORDER BY id DESC
                LIMIT ?
            ");
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('get_active_announcements error: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('create_store_announcement')) {
    function create_store_announcement(PDO $conn, string $title, string $message, string $level = 'info', int $userId = 0): ?array {
        ensure_announcements_table($conn);
        $title   = trim(preg_replace('/\s+/u', ' ', $title));
        $message = trim(preg_replace('/\s+/u', ' ', $message));
        if ($title === '' || $message === '') {
            return null;
        }
        if (mb_strlen($title, 'UTF-8') > 160) {
            $title = mb_substr($title, 0, 160, 'UTF-8');
        }
        if (!in_array($level, ['info', 'warning', 'promo', 'urgent'], true)) {
            $level = 'info';
        }
        $uid = $userId > 0 ? $userId : null;

        $stmt = $conn->prepare("
            INSERT INTO public.store_announcements (title, message, level, is_active, created_by)
            VALUES (?, ?, ?, TRUE, ?)
            RETURNING id, title, message, level, is_active, created_at
        ");
        $stmt->execute([$title, $message, $level, $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'announcements.php') {
    require_once __DIR__ . '/auth_check.php';
    require_once __DIR__ . '/condb.php';
    require_once __DIR__ . '/csrf.php';

    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_kitchen_or_admin();
        csrf_verify();

        $action = trim((string)($_POST['action'] ?? 'create'));
        if ($action === 'deactivate') {
            $id = intval($_POST['id'] ?? 0);
            if ($id > 0) {
                ensure_announcements_table($conn);
                $conn->prepare("UPDATE public.store_announcements SET is_active = FALSE WHERE id = ?")->execute([$id]);
                echo json_encode(['success' => true, 'id' => $id], JSON_UNESCAPED_UNICODE);
                exit();
            }
            echo json_encode(['success' => false, 'message' => 'รหัสประกาศไม่ถูกต้อง'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $title   = trim((string)($_POST['title'] ?? ''));
        $message = trim((string)($_POST['message'] ?? ''));
        $level   = trim((string)($_POST['level'] ?? 'info'));
        $uid     = (int)($_SESSION['user_id'] ?? 0);

        if ($title === '' || $message === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'กรุณากรอกหัวข้อและข้อความประกาศ'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        try {
            $created = create_store_announcement($conn, $title, $message, $level, $uid);
            echo json_encode(['success' => true, 'announcement' => $created], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            error_log('announcements POST error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'ไม่สามารถส่งประกาศได้'], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    echo json_encode([
        'success'       => true,
        'announcements' => get_active_announcements($conn, 10),
    ], JSON_UNESCAPED_UNICODE);
    exit();
}
