<?php
session_start();
require_once 'condb.php';
require_once __DIR__ . '/storage.php';
header('Content-Type: application/json; charset=utf-8');

try {
    $stmt = $conn->query("SELECT food_id, food_name, description, price, original_price, image, category FROM foods ORDER BY food_id");
    $foods = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($foods as &$f) {
        $f['image_url'] = get_food_image_url($f['image'] ?? '');
    }
    unset($f);
} catch (Exception $e) {
    $foods = [];
}

echo json_encode($foods, JSON_UNESCAPED_UNICODE);
