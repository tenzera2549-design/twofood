<?php
/**
 * storage.php - ระบบจัดการไฟล์ผ่าน Supabase Storage REST API
 * TwoFood Cloud Storage Module
 *
 * - ใช้ SUPABASE_URL และ SUPABASE_SERVICE_KEY จาก environment variable (ฝั่ง PHP เท่านั้น)
 * - ห้ามส่ง service_role key ไปยัง JavaScript/HTML และห้าม log ค่า key
 */

if (!defined('FOOD_IMAGE_PLACEHOLDER')) {
    define('FOOD_IMAGE_PLACEHOLDER', 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=500&auto=format&fit=crop');
}

if (!function_exists('storage_env')) {
    function storage_env(string $key, string $default = ''): string {
        $val = $_ENV[$key] ?? getenv($key);
        if ($val === false || $val === null || $val === '') {
            return $default;
        }
        return trim((string)$val);
    }
}

if (!function_exists('storage_supabase_url')) {
    function storage_supabase_url(): string {
        $url = rtrim(storage_env('SUPABASE_URL', ''), '/');
        if ($url === '' || str_contains($url, 'YOUR_PROJECT_REF')) {
            return '';
        }
        return $url;
    }
}

if (!function_exists('storage_public_bucket')) {
    function storage_public_bucket(): string {
        return storage_env('SUPABASE_BUCKET_PUBLIC', 'food-images');
    }
}

if (!function_exists('storage_private_bucket')) {
    function storage_private_bucket(): string {
        return storage_env('SUPABASE_BUCKET_PRIVATE', 'private-uploads');
    }
}

if (!function_exists('storage_is_configured')) {
    function storage_is_configured(): bool {
        $serviceKey = storage_env('SUPABASE_SERVICE_KEY', '');
        if ($serviceKey === '' || str_starts_with($serviceKey, 'YOUR_SUPABASE_')) {
            return false;
        }
        return storage_supabase_url() !== '';
    }
}

if (!function_exists('storage_encode_path')) {
    function storage_encode_path(string $objectPath): string {
        $parts = array_filter(explode('/', ltrim($objectPath, '/')), fn($p) => $p !== '' && $p !== '.' && $p !== '..');
        return implode('/', array_map('rawurlencode', $parts));
    }
}

if (!function_exists('storage_public_base_url')) {
    function storage_public_base_url(): string {
        $base = storage_supabase_url();
        if ($base === '') {
            return '';
        }
        $bucket = rawurlencode(storage_public_bucket());
        return $base . '/storage/v1/object/public/' . $bucket;
    }
}

if (!function_exists('get_food_image_base_url')) {
    function get_food_image_base_url(): string {
        $publicBase = storage_public_base_url();
        return $publicBase !== '' ? $publicBase : 'uploads';
    }
}

if (!function_exists('resolve_local_upload_filename')) {
    function resolve_local_upload_filename(string $filename): ?string {
        $filename = basename($filename);
        if ($filename === '') {
            return null;
        }
        $uploadsDir = __DIR__ . '/uploads/';
        if (is_file($uploadsDir . $filename)) {
            return $filename;
        }
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        if ($stem !== '') {
            foreach (['webp', 'png', 'jpg', 'jpeg'] as $ext) {
                $candidate = $stem . '.' . $ext;
                if (is_file($uploadsDir . $candidate)) {
                    return $candidate;
                }
            }
        }
        return null;
    }
}

if (!function_exists('get_food_image_url')) {
    function get_food_image_url(?string $img): string {
        $img = trim((string)$img);
        if ($img === '') {
            return FOOD_IMAGE_PLACEHOLDER;
        }
        if (str_starts_with($img, 'http://') || str_starts_with($img, 'https://')) {
            return $img;
        }
        $filename = basename($img);
        $publicBase = storage_public_base_url();
        if ($publicBase !== '') {
            return $publicBase . '/' . rawurlencode($filename);
        }
        $resolved = resolve_local_upload_filename($filename);
        if ($resolved !== null) {
            return 'uploads/' . rawurlencode($resolved);
        }
        return FOOD_IMAGE_PLACEHOLDER;
    }
}

if (!function_exists('get_profile_image_url')) {
    function get_profile_image_url(?string $img, int $userId = 0): string {
        $img = trim((string)$img);
        if ($img === '') {
            return '';
        }
        if ($userId > 0) {
            return 'view_profile_img.php?user_id=' . $userId;
        }
        return 'view_profile_img.php';
    }
}

if (!function_exists('storage_upload_bytes')) {
    /**
     * อัปโหลดไฟล์ไบนารีไปยัง Supabase Storage
     * @return array{success: bool, error: string}
     */
    function storage_upload_bytes(string $bucket, string $objectPath, string $binary, string $mime): array {
        if (!storage_is_configured()) {
            error_log('Supabase storage upload skipped: SUPABASE_URL or SUPABASE_SERVICE_KEY is not configured');
            return ['success' => false, 'error' => 'ระบบจัดเก็บรูปภาพยังไม่ได้ตั้งค่า (SUPABASE_URL / SUPABASE_SERVICE_KEY)'];
        }
        if (!function_exists('curl_init')) {
            error_log('Supabase storage upload failed: cURL extension missing');
            return ['success' => false, 'error' => 'เซิร์ฟเวอร์ไม่รองรับ cURL สำหรับอัปโหลดไฟล์'];
        }

        $encodedPath = storage_encode_path($objectPath);
        if ($encodedPath === '') {
            return ['success' => false, 'error' => 'ชื่อไฟล์ปลายทางไม่ถูกต้อง'];
        }

        $url = storage_supabase_url() . '/storage/v1/object/' . rawurlencode($bucket) . '/' . $encodedPath;
        $serviceKey = storage_env('SUPABASE_SERVICE_KEY', '');

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $binary,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $serviceKey,
                'apikey: ' . $serviceKey,
                'Content-Type: ' . $mime,
                'x-upsert: true',
            ],
        ]);

        $respBody = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($respBody === false || $curlErr !== '') {
            error_log("Supabase storage upload cURL error (bucket={$bucket}, path={$encodedPath}): " . $curlErr);
            return ['success' => false, 'error' => 'ไม่สามารถเชื่อมต่อระบบจัดเก็บรูปภาพได้ กรุณาลองใหม่อีกครั้ง'];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            error_log("Supabase storage upload HTTP {$httpCode} (bucket={$bucket}, path={$encodedPath})");
            return ['success' => false, 'error' => 'อัปโหลดรูปภาพไปยัง Storage ไม่สำเร็จ (HTTP ' . $httpCode . ')'];
        }

        return ['success' => true, 'error' => ''];
    }
}

if (!function_exists('storage_download_bytes')) {
    /**
     * ดึงไฟล์จาก Supabase Storage (รองรับทั้ง public และ private bucket)
     * @return array{success: bool, body: string, content_type: string, status: int}
     */
    function storage_download_bytes(string $bucket, string $objectPath): array {
        if (!storage_is_configured() || !function_exists('curl_init')) {
            return ['success' => false, 'body' => '', 'content_type' => '', 'status' => 500];
        }

        $encodedPath = storage_encode_path($objectPath);
        if ($encodedPath === '') {
            return ['success' => false, 'body' => '', 'content_type' => '', 'status' => 400];
        }

        $url = storage_supabase_url() . '/storage/v1/object/' . rawurlencode($bucket) . '/' . $encodedPath;
        $serviceKey = storage_env('SUPABASE_SERVICE_KEY', '');

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET        => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $serviceKey,
                'apikey: ' . $serviceKey,
            ],
        ]);

        $body     = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ct       = (string)(curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'application/octet-stream');
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($body === false || $curlErr !== '') {
            error_log("Supabase storage download cURL error (bucket={$bucket}, path={$encodedPath}): " . $curlErr);
            return ['success' => false, 'body' => '', 'content_type' => '', 'status' => 502];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            return ['success' => false, 'body' => '', 'content_type' => '', 'status' => $httpCode];
        }

        return ['success' => true, 'body' => $body, 'content_type' => $ct, 'status' => $httpCode];
    }
}

if (!function_exists('storage_delete_object')) {
    /**
     * ลบไฟล์ออกจาก Supabase Storage
     */
    function storage_delete_object(string $bucket, string $objectPath): bool {
        if (!storage_is_configured() || !function_exists('curl_init')) {
            return false;
        }

        $encodedPath = storage_encode_path($objectPath);
        if ($encodedPath === '') {
            return false;
        }

        $url = storage_supabase_url() . '/storage/v1/object/' . rawurlencode($bucket) . '/' . $encodedPath;
        $serviceKey = storage_env('SUPABASE_SERVICE_KEY', '');

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $serviceKey,
                'apikey: ' . $serviceKey,
            ],
        ]);

        $resp     = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $curlErr !== '') {
            error_log("Supabase storage delete cURL error (bucket={$bucket}, path={$encodedPath}): " . $curlErr);
            return false;
        }

        return $httpCode >= 200 && $httpCode < 300;
    }
}

if (!function_exists('storage_create_signed_url')) {
    /**
     * สร้าง Signed URL อายุสั้น (ไม่เกิน 60 วินาที) สำหรับ private bucket
     */
    function storage_create_signed_url(string $bucket, string $objectPath, int $expiresIn = 60): ?string {
        if (!storage_is_configured() || !function_exists('curl_init')) {
            return null;
        }

        $expiresIn = max(1, min(60, $expiresIn));
        $encodedPath = storage_encode_path($objectPath);
        if ($encodedPath === '') {
            return null;
        }

        $url = storage_supabase_url() . '/storage/v1/object/sign/' . rawurlencode($bucket) . '/' . $encodedPath;
        $serviceKey = storage_env('SUPABASE_SERVICE_KEY', '');

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['expiresIn' => $expiresIn]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $serviceKey,
                'apikey: ' . $serviceKey,
                'Content-Type: application/json',
            ],
        ]);

        $resp     = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }

        $data = json_decode($resp, true);
        if (empty($data['signedURL'])) {
            return null;
        }
        $signed = $data['signedURL'];
        if (str_starts_with($signed, '/')) {
            return storage_supabase_url() . '/storage/v1' . $signed;
        }
        return $signed;
    }
}

if (!function_exists('storage_gd_load_image')) {
    function storage_gd_load_image(string $tmpFile, string $detectedMime) {
        $srcImg = null;
        if ($detectedMime === 'image/jpeg') {
            $srcImg = @imagecreatefromjpeg($tmpFile);
            if ($srcImg && function_exists('exif_read_data')) {
                $exif = @exif_read_data($tmpFile);
                if (!empty($exif['Orientation'])) {
                    switch ((int)$exif['Orientation']) {
                        case 3:
                            $srcImg = imagerotate($srcImg, 180, 0);
                            break;
                        case 6:
                            $srcImg = imagerotate($srcImg, -90, 0);
                            break;
                        case 8:
                            $srcImg = imagerotate($srcImg, 90, 0);
                            break;
                    }
                }
            }
        } elseif ($detectedMime === 'image/png') {
            $srcImg = @imagecreatefrompng($tmpFile);
        } elseif ($detectedMime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $srcImg = @imagecreatefromwebp($tmpFile);
        }
        return $srcImg ?: null;
    }
}

if (!function_exists('process_food_image_to_memory')) {
    /**
     * ประมวลผลรูปเมนู/เซ็ตในหน่วยความจำ: แก้ EXIF, Crop 4:3, ย่อ 800x600 WebP (quality 82) / JPG fallback
     * @return array{binary: string, filename: string, mime: string}|null
     */
    function process_food_image_to_memory(string $tmpFile, string $detectedMime, string $prefix = 'food_'): ?array {
        if (!extension_loaded('gd')) {
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $ext = $allowed[$detectedMime] ?? 'jpg';
            $bytes = @file_get_contents($tmpFile);
            if ($bytes === false) {
                return null;
            }
            return [
                'binary'   => $bytes,
                'filename' => $prefix . bin2hex(random_bytes(16)) . '.' . $ext,
                'mime'     => $detectedMime,
            ];
        }

        $srcImg = storage_gd_load_image($tmpFile, $detectedMime);
        if (!$srcImg) {
            return null;
        }

        $origW = imagesx($srcImg);
        $origH = imagesy($srcImg);
        if ($origW <= 0 || $origH <= 0) {
            imagedestroy($srcImg);
            return null;
        }

        $targetRatio  = 4 / 3;
        $currentRatio = $origW / $origH;
        if ($currentRatio > $targetRatio) {
            $cropH = $origH;
            $cropW = (int)round($origH * $targetRatio);
            $srcX  = (int)round(($origW - $cropW) / 2);
            $srcY  = 0;
        } else {
            $cropW = $origW;
            $cropH = (int)round($origW / $targetRatio);
            $srcX  = 0;
            $srcY  = (int)round(($origH - $cropH) / 2);
        }

        $targetW = 800;
        $targetH = 600;
        $dstImg = imagecreatetruecolor($targetW, $targetH);
        imagealphablending($dstImg, false);
        imagesavealpha($dstImg, true);
        imagecopyresampled($dstImg, $srcImg, 0, 0, $srcX, $srcY, $targetW, $targetH, $cropW, $cropH);

        ob_start();
        if (function_exists('imagewebp')) {
            $ok = imagewebp($dstImg, null, 82);
            $ext = 'webp';
            $mime = 'image/webp';
        } else {
            $ok = imagejpeg($dstImg, null, 82);
            $ext = 'jpg';
            $mime = 'image/jpeg';
        }
        $binary = ob_get_clean();

        imagedestroy($srcImg);
        imagedestroy($dstImg);

        if (!$ok || $binary === false || $binary === '') {
            return null;
        }

        return [
            'binary'   => $binary,
            'filename' => $prefix . bin2hex(random_bytes(16)) . '.' . $ext,
            'mime'     => $mime,
        ];
    }
}

if (!function_exists('process_private_image_to_memory')) {
    /**
     * ย่อรูป private (สลิป / โปรไฟล์) ให้เล็กลงก่อนอัปโหลด โดยรักษาสัดส่วนเดิม
     * @return array{binary: string, filename: string, mime: string}|null
     */
    function process_private_image_to_memory(
        string $tmpFile,
        string $detectedMime,
        string $prefix = 'slip_',
        int $maxDim = 1200,
        int $quality = 82,
        bool $preferWebp = false
    ): ?array {
        if (!extension_loaded('gd')) {
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $ext = $allowed[$detectedMime] ?? 'jpg';
            $bytes = @file_get_contents($tmpFile);
            if ($bytes === false) {
                return null;
            }
            return [
                'binary'   => $bytes,
                'filename' => $prefix . bin2hex(random_bytes(16)) . '.' . $ext,
                'mime'     => $detectedMime,
            ];
        }

        $srcImg = storage_gd_load_image($tmpFile, $detectedMime);
        if (!$srcImg) {
            return null;
        }

        $origW = imagesx($srcImg);
        $origH = imagesy($srcImg);
        if ($origW <= 0 || $origH <= 0) {
            imagedestroy($srcImg);
            return null;
        }

        $scale = min(1.0, $maxDim / max($origW, $origH));
        $newW  = max(1, (int)round($origW * $scale));
        $newH  = max(1, (int)round($origH * $scale));

        $dstImg = imagecreatetruecolor($newW, $newH);
        // พื้นหลังสีขาวสำหรับ JPEG กรณีต้นฉบับเป็น PNG/WebP โปร่งใส
        if (!$preferWebp || !function_exists('imagewebp')) {
            $white = imagecolorallocate($dstImg, 255, 255, 255);
            imagefill($dstImg, 0, 0, $white);
        } else {
            imagealphablending($dstImg, false);
            imagesavealpha($dstImg, true);
        }
        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $origW, $origH);

        ob_start();
        if ($preferWebp && function_exists('imagewebp')) {
            $ok = imagewebp($dstImg, null, $quality);
            $ext = 'webp';
            $mime = 'image/webp';
        } else {
            $ok = imagejpeg($dstImg, null, $quality);
            $ext = 'jpg';
            $mime = 'image/jpeg';
        }
        $binary = ob_get_clean();

        imagedestroy($srcImg);
        imagedestroy($dstImg);

        if (!$ok || $binary === false || $binary === '') {
            return null;
        }

        return [
            'binary'   => $binary,
            'filename' => $prefix . bin2hex(random_bytes(16)) . '.' . $ext,
            'mime'     => $mime,
        ];
    }
}
