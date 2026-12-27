<?php
require_once __DIR__ . '/config.php';
/**
 * ฟังก์ชันอ่านและโหลดค่าจากไฟล์ .env เข้าสู่ $_ENV และ getenv()
 */
if (!function_exists('loadEnvFile')) {
    function loadEnvFile(string $filePath): void {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return;
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            // ตัด UTF-8 BOM ที่อาจติดมาตัวแรกสุด และ trim ช่องว่าง
            $line = preg_replace('/^\xEF\xBB\xBF/', '', trim($line));

            // ข้าม comment และบรรทัดว่าง
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }

            if (str_contains($line, '=')) {
                [$name, $value] = explode('=', $line, 2);
                $name  = trim($name);
                $value = trim($value);

                // ตัดคำว่า export นำหน้า (ถ้ามี)
                if (str_starts_with(strtolower($name), 'export ')) {
                    $name = trim(substr($name, 7));
                }

                // ตัดเครื่องหมายคำพูดครอบ (ถ้ามี)
                if ((str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                    (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
                    $value = substr($value, 1, -1);
                }

                // กำหนดค่าลงใน $_ENV และ putenv เสมอหากยังไม่มีค่าหรือเป็นค่าว่าง (รองรับทั้งตัวพิมพ์เล็กและใหญ่)
                $upper_name = strtoupper($name);
                if (!isset($_ENV[$name]) || $_ENV[$name] === '') {
                    $_ENV[$name] = $value;
                }
                if (!isset($_ENV[$upper_name]) || $_ENV[$upper_name] === '') {
                    $_ENV[$upper_name] = $value;
                }
                putenv("$name=$value");
                putenv("$upper_name=$value");
            }
        }
    }
}

// ซิงค์สร้างไฟล์ .env จาก .env.example อัตโนมัติ (หากยังไม่มี .env)
if (!file_exists(__DIR__ . '/.env') && file_exists(__DIR__ . '/.env.example')) {
    @copy(__DIR__ . '/.env.example', __DIR__ . '/.env');
}

// ค้นหาไฟล์ .env โดยตรวจไฟล์ในโปรเจกต์ก่อน แล้วค่อย fallback ไปโฟลเดอร์ภายนอก
$env_paths = [
    __DIR__ . '/.env.local',       // ภายในโปรเจกต์ (.env.local)
    __DIR__ . '/.env',             // ภายในโปรเจกต์ (.env)
    __DIR__ . '/.env.example',     // กรณีบันทึกค่าไว้ใน .env.example
    __DIR__ . '/.env.txt',         // เผื่อกรณี Windows ซ่อนนามสกุล .txt
    dirname(__DIR__) . '/.env.local',
    dirname(__DIR__) . '/.env',    // นอกโฟลเดอร์โปรเจกต์ (c:/xampp/htdocs/.env)
    dirname(__DIR__, 2) . '/.env.local',
    dirname(__DIR__, 2) . '/.env', // นอก web root (เช่น c:/xampp/.env หรือ c:/.env)
];

$paths_checked = [];
foreach ($env_paths as $p) {
    $exists = file_exists($p);
    if ($exists) {
        loadEnvFile($p);
    }
    $paths_checked[] = basename(dirname($p)) . '/' . basename($p) . ' (exists: ' . ($exists ? '1' : '0') . ')';
}

// รองรับทั้ง DB_HOST / DB_HOSTNAME
$host     = $_ENV['DB_HOST'] ?? $_ENV['DB_HOSTNAME'] ?? getenv('DB_HOST') ?: getenv('DB_HOSTNAME') ?: '';
$port     = $_ENV['DB_PORT'] ?? getenv('DB_PORT') ?: '5432';
// รองรับทั้ง DB_NAME / DB_DATABASE
$dbname   = $_ENV['DB_NAME'] ?? $_ENV['DB_DATABASE'] ?? getenv('DB_NAME') ?: getenv('DB_DATABASE') ?: 'postgres';
// รองรับทั้ง DB_USER / DB_USERNAME
$user     = $_ENV['DB_USER'] ?? $_ENV['DB_USERNAME'] ?? getenv('DB_USER') ?: getenv('DB_USERNAME') ?: '';
// รองรับทั้ง DB_PASSWORD / DB_PASS
$password = $_ENV['DB_PASSWORD'] ?? $_ENV['DB_PASS'] ?? getenv('DB_PASSWORD') ?: getenv('DB_PASS') ?: '';

// กรณีระบุเป็น DATABASE_URL เช่น postgresql://user:pass@host:5432/dbname
if (empty($host) || empty($user)) {
    $db_url = $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: '';
    if (!empty($db_url)) {
        $parsed = parse_url($db_url);
        if ($parsed) {
            $host     = $host ?: ($parsed['host'] ?? '');
            $port     = $port ?: (string)($parsed['port'] ?? '5432');
            $user     = $user ?: ($parsed['user'] ?? '');
            $password = $password ?: ($parsed['pass'] ?? '');
            $dbname   = $dbname ?: ltrim($parsed['path'] ?? '', '/');
        }
    }
}

try {
    if (empty($host) || empty($user)) {
        $env_keys = array_keys($_ENV);
        $db_keys = array_values(array_filter($env_keys, fn($k) => str_starts_with(strtoupper($k), 'DB_') || str_starts_with(strtoupper($k), 'PG')));
        $debug_info = "Paths: [" . implode(', ', $paths_checked) . "], DB Keys found: [" . implode(', ', $db_keys) . "], host_empty: " . (empty($host) ? 'yes' : 'no') . ", user_empty: " . (empty($user) ? 'yes' : 'no');
        throw new PDOException("ไม่พบการตั้งค่าฐานข้อมูลในไฟล์ .env ($debug_info)");
    }

    if (!extension_loaded('pdo_pgsql')) {
        throw new PDOException("Extension pdo_pgsql ไม่ได้ถูกเปิดใช้งานใน PHP กรุณาเปิด extension=pdo_pgsql ใน php.ini");
    }

    $conn = new PDO("pgsql:host=$host;port=$port;dbname=$dbname", $user, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
} catch(PDOException $e) {
    error_log('DB ERROR: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit("ระบบขัดข้องชั่วคราว ไม่สามารถเชื่อมต่อฐานข้อมูลได้ กรุณาลองใหม่อีกครั้งในภายหลัง");
}

// ==============================================================================
// การตั้งค่าระบบจัดส่งสินค้า (Delivery Configuration)
// ==============================================================================
if (!defined('DELIVERY_ENABLED')) {
    $del_enabled_raw = $_ENV['DELIVERY_ENABLED'] ?? getenv('DELIVERY_ENABLED') ?: 'false';
    $del_enabled = filter_var($del_enabled_raw, FILTER_VALIDATE_BOOLEAN);
    define('DELIVERY_ENABLED', $del_enabled);
}
if (!defined('SHOP_LAT')) {
    $raw_shop_lat = $_ENV['SHOP_LAT'] ?? getenv('SHOP_LAT');
    define('SHOP_LAT', ($raw_shop_lat !== null && $raw_shop_lat !== '' && is_numeric($raw_shop_lat)) ? (float)$raw_shop_lat : 16.7114296);
}
if (!defined('SHOP_LNG')) {
    $raw_shop_lng = $_ENV['SHOP_LNG'] ?? getenv('SHOP_LNG');
    define('SHOP_LNG', ($raw_shop_lng !== null && $raw_shop_lng !== '' && is_numeric($raw_shop_lng)) ? (float)$raw_shop_lng : 102.6785529);
}
if (!defined('DELIVERY_MAX_KM')) {
    define('DELIVERY_MAX_KM', (float)($_ENV['DELIVERY_MAX_KM'] ?? getenv('DELIVERY_MAX_KM') ?: 2.5));
}
if (!defined('DELIVERY_BASE_FEE')) {
    define('DELIVERY_BASE_FEE', (float)($_ENV['DELIVERY_BASE_FEE'] ?? getenv('DELIVERY_BASE_FEE') ?: 0.00));
}
if (!defined('DELIVERY_FEE_PER_KM')) {
    define('DELIVERY_FEE_PER_KM', (float)($_ENV['DELIVERY_FEE_PER_KM'] ?? getenv('DELIVERY_FEE_PER_KM') ?: 0.00));
}
if (!defined('DELIVERY_ALLOWED_VILLAGES')) {
    define('DELIVERY_ALLOWED_VILLAGES', ['บ้านห้วยยาง', 'บ้านแหลมทอง']);
}
if (!defined('VILLAGE_COORDS')) {
    $hy_lat = $_ENV['VILLAGE_HUAIYANG_LAT'] ?? getenv('VILLAGE_HUAIYANG_LAT');
    $hy_lng = $_ENV['VILLAGE_HUAIYANG_LNG'] ?? getenv('VILLAGE_HUAIYANG_LNG');
    $lt_lat = $_ENV['VILLAGE_LAEMTHONG_LAT'] ?? getenv('VILLAGE_LAEMTHONG_LAT');
    $lt_lng = $_ENV['VILLAGE_LAEMTHONG_LNG'] ?? getenv('VILLAGE_LAEMTHONG_LNG');

    define('VILLAGE_COORDS', [
        'บ้านห้วยยาง' => [
            'lat' => ($hy_lat !== null && $hy_lat !== '' && is_numeric($hy_lat)) ? (float)$hy_lat : SHOP_LAT,
            'lng' => ($hy_lng !== null && $hy_lng !== '' && is_numeric($hy_lng)) ? (float)$hy_lng : SHOP_LNG,
        ],
        'บ้านแหลมทอง' => [
            'lat' => ($lt_lat !== null && $lt_lat !== '' && is_numeric($lt_lat)) ? (float)$lt_lat : SHOP_LAT,
            'lng' => ($lt_lng !== null && $lt_lng !== '' && is_numeric($lt_lng)) ? (float)$lt_lng : SHOP_LNG,
        ],
    ]);
}

/**
 * คำนวณระยะทางระหว่าง 2 พิกัด (กิโลเมตร) ด้วยสูตร Haversine
 */
if (!function_exists('calculateHaversineDistance')) {
    function calculateHaversineDistance(float $lat1, float $lon1, float $lat2, float $lon2): float {
        $earthRadius = 6371.0; // กิโลเมตร
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return round($earthRadius * $c, 2);
    }
}

/**
 * คำนวณค่าจัดส่งจากระยะทาง (กิโลเมตร) — ส่งฟรีเฉพาะในหมู่บ้านที่กำหนด
 */
if (!function_exists('calculateDeliveryFee')) {
    function calculateDeliveryFee(float $distanceKm): float {
        $baseFee = defined('DELIVERY_BASE_FEE') ? (float)DELIVERY_BASE_FEE : 0.00;
        $perKm   = defined('DELIVERY_FEE_PER_KM') ? (float)DELIVERY_FEE_PER_KM : 0.00;
        $fee = $baseFee + ($distanceKm * $perKm);
        return round(max(0.00, $fee), 2);
    }
}

require_once __DIR__ . '/remember_me.php';
if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['user_id']) && !empty($_COOKIE[REMEMBER_ME_COOKIE_NAME])) {
    remember_me_restore($conn);
}
?>