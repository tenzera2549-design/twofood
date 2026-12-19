<?php
session_start();

if (!isset($_GET['id'])) {
    header("Location: index.php");
    exit();
}

$food_id = $_GET['id'];

// สร้างตะกร้าสินค้าใน Session (ถ้ายังไม่มี)
if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = array();
}

// ถ้ามีอาหารชิ้นนี้ในตะกร้าแล้ว ให้เพิ่มจำนวน (+1)
if (isset($_SESSION['cart'][$food_id])) {
    $_SESSION['cart'][$food_id]++;
} else {
    // ถ้ายังไม่มี ให้ใส่เข้าไป 1 ชิ้น
    $_SESSION['cart'][$food_id] = 1;
}

header("Location: cart.php");
exit();
?>