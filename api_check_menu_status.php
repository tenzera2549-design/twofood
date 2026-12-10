<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once 'condb.php';

try {
    // ดึง food_id ทั้งหมดที่เปิดขายอยู่ (is_available = 1)
    $stmt = $conn->query("SELECT food_id, is_available FROM foods WHERE is_available = 1");
    $available_foods = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $available_ids = array_map(function($f) {
        return (int)$f['food_id'];
    }, $available_foods);
    
    sort($available_ids);
    
    // คำนวณ Hash หรือ Signature ของสถานะเมนูอาหาร
    $version_hash = md5(implode(',', $available_ids));

    echo json_encode([
        'success'         => true,
        'count'           => count($available_ids),
        'available_ids'   => $available_ids,
        'version_hash'    => $version_hash,
        'timestamp'       => time(),
    ]);
} catch (Exception $e) {
    error_log("api_check_menu_status error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'เกิดข้อผิดพลาดในการตรวจสอบสถานะเมนู'
    ]);
}
