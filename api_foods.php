<?php
session_start();
require_once 'condb.php';
header('Content-Type: application/json; charset=utf-8');

try {
    $stmt = $conn->query("SELECT food_id, food_name, description, price, original_price, image, category FROM foods ORDER BY food_id");
    $foods = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $foods = [];
}

echo json_encode($foods, JSON_UNESCAPED_UNICODE);
