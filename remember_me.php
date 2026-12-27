<?php
/**
 * remember_me.php - ระบบจดจำการเข้าสู่ระบบอัตโนมัติ (Persistent Remember-Me Token)
 * ใช้คู่ selector:validator (เก็บ SHA-256 hash ใน PostgreSQL + HttpOnly Cookie อายุ 30 วัน)
 */

if (!defined('REMEMBER_ME_COOKIE_NAME')) {
    define('REMEMBER_ME_COOKIE_NAME', 'twofood_remember');
}
if (!defined('REMEMBER_ME_TTL_SECONDS')) {
    define('REMEMBER_ME_TTL_SECONDS', 30 * 24 * 60 * 60); // 30 วัน
}

if (!function_exists('remember_me_is_https')) {
    function remember_me_is_https(): bool {
        return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    }
}

if (!function_exists('remember_me_set_cookie')) {
    function remember_me_set_cookie(string $value, int $expiresAt): void {
        if (headers_sent()) return;
        setcookie(REMEMBER_ME_COOKIE_NAME, $value, [
            'expires'  => $expiresAt,
            'path'     => '/',
            'domain'   => '',
            'secure'   => remember_me_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

if (!function_exists('ensure_remember_tokens_table')) {
    function ensure_remember_tokens_table(PDO $conn): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $conn->exec("
                CREATE TABLE IF NOT EXISTS user_remember_tokens (
                    selector VARCHAR(32) PRIMARY KEY,
                    user_id INTEGER NOT NULL,
                    token_hash VARCHAR(64) NOT NULL,
                    expires_at TIMESTAMP NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )
            ");
        } catch (Exception $e) {
            error_log('ensure_remember_tokens_table error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('remember_me_issue')) {
    function remember_me_issue(PDO $conn, int $userId): void {
        if ($userId <= 0) return;
        try {
            ensure_remember_tokens_table($conn);

            $selector  = bin2hex(random_bytes(9));  // 18 chars
            $validator = bin2hex(random_bytes(32)); // 64 chars
            $tokenHash = hash('sha256', $validator);
            $expiresTs = time() + REMEMBER_ME_TTL_SECONDS;
            $expiresAt = date('Y-m-d H:i:s', $expiresTs);

            // ล้าง token เก่าที่หมดอายุของผู้ใช้นี้
            $conn->prepare("DELETE FROM user_remember_tokens WHERE user_id = ? AND expires_at <= CURRENT_TIMESTAMP")
                 ->execute([$userId]);

            $stmt = $conn->prepare("
                INSERT INTO user_remember_tokens (selector, user_id, token_hash, expires_at)
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$selector, $userId, $tokenHash, $expiresAt]);

            remember_me_set_cookie($selector . ':' . $validator, $expiresTs);
        } catch (Exception $e) {
            error_log('remember_me_issue error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('remember_me_restore')) {
    function remember_me_restore(PDO $conn): bool {
        if (!empty($_SESSION['user_id'])) {
            return true;
        }
        $rawCookie = (string)($_COOKIE[REMEMBER_ME_COOKIE_NAME] ?? '');
        if ($rawCookie === '' || !str_contains($rawCookie, ':')) {
            return false;
        }

        [$selector, $validator] = explode(':', $rawCookie, 2);
        if (!preg_match('/^[a-f0-9]{18}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
            remember_me_set_cookie('', time() - 3600);
            return false;
        }

        try {
            ensure_remember_tokens_table($conn);
            $stmt = $conn->prepare("
                SELECT t.selector, t.user_id, t.token_hash, t.expires_at,
                       u.username, u.fullname, u.phone, u.role, u.status, u.profile_image
                FROM user_remember_tokens t
                JOIN users u ON t.user_id = u.user_id
                WHERE t.selector = ?
                  AND t.expires_at > CURRENT_TIMESTAMP
                LIMIT 1
            ");
            $stmt->execute([$selector]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || (isset($row['status']) && $row['status'] === 'rejected')) {
                remember_me_set_cookie('', time() - 3600);
                return false;
            }

            $calcHash = hash('sha256', $validator);
            if (!hash_equals((string)$row['token_hash'], $calcHash)) {
                // Token mismatch: ลบ token นี้ทิ้งเพื่อความปลอดภัย
                $conn->prepare("DELETE FROM user_remember_tokens WHERE selector = ?")->execute([$selector]);
                remember_me_set_cookie('', time() - 3600);
                return false;
            }

            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            if (!headers_sent()) {
                session_regenerate_id(true);
            }

            $_SESSION['user_id']       = (int)$row['user_id'];
            $_SESSION['username']      = $row['username'] ?? '';
            $_SESSION['fullname']      = !empty($row['fullname']) ? $row['fullname'] : ($row['phone'] ?? $row['username']);
            $_SESSION['role']          = $row['role'] ?? 'customer';
            $_SESSION['profile_image'] = $row['profile_image'] ?? null;
            if (!empty($row['phone'])) {
                $_SESSION['phone'] = $row['phone'];
            }

            // ต่ออายุ token เพิ่มอีก 30 วันแบบ sliding expiration
            $newExpiresTs = time() + REMEMBER_ME_TTL_SECONDS;
            $conn->prepare("UPDATE user_remember_tokens SET expires_at = ? WHERE selector = ?")
                 ->execute([date('Y-m-d H:i:s', $newExpiresTs), $selector]);
            remember_me_set_cookie($selector . ':' . $validator, $newExpiresTs);

            return true;
        } catch (Exception $e) {
            error_log('remember_me_restore error: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('remember_me_clear')) {
    function remember_me_clear(?PDO $conn = null): void {
        $rawCookie = (string)($_COOKIE[REMEMBER_ME_COOKIE_NAME] ?? '');
        if ($conn !== null && $rawCookie !== '' && str_contains($rawCookie, ':')) {
            [$selector] = explode(':', $rawCookie, 2);
            if (preg_match('/^[a-f0-9]{18}$/', $selector)) {
                try {
                    ensure_remember_tokens_table($conn);
                    $conn->prepare("DELETE FROM user_remember_tokens WHERE selector = ?")->execute([$selector]);
                } catch (Exception $e) {}
            }
        }
        remember_me_set_cookie('', time() - 3600);
        unset($_COOKIE[REMEMBER_ME_COOKIE_NAME]);
    }
}
