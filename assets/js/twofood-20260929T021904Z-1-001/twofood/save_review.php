<?php
session_start();
require_once 'condb.php';

// ตรวจสอบการล็อกอิน
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// สร้างตาราง reviews หากยังไม่มีในฐานข้อมูล
try {
    $conn->exec("
        CREATE TABLE IF NOT EXISTS reviews (
            review_id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            user_id INT NOT NULL,
            rating TINYINT NOT NULL CHECK (rating >= 1 AND rating <= 5),
            comment TEXT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_user_order (user_id, order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
} catch (Exception $e) {
    // ignore table creation error if exists
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_review'])) {
    $user_id  = (int)$_SESSION['user_id'];
    $order_id = (int)$_POST['order_id'];
    $rating   = (int)$_POST['rating'];
    $comment  = trim($_POST['comment'] ?? '');

    // ตรวจสอบความถูกต้องของดาว
    if ($rating < 1 || $rating > 5) {
        $_SESSION['review_error'] = 'กรุณาเลือกคะแนนดาว 1 - 5 ดาว';
        header("Location: my_orders.php");
        exit();
    }

    try {
        // ตรวจสอบว่าออเดอร์นี้เป็นของลูกค้ารายนี้จริง และสถานะเป็น completed
        $stmt_check = $conn->prepare("SELECT status FROM orders WHERE order_id = ? AND user_id = ?");
        $stmt_check->execute([$order_id, $user_id]);
        $order = $stmt_check->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $_SESSION['review_error'] = 'ไม่พบข้อมูลออเดอร์นี้ในระบบ';
            header("Location: my_orders.php");
            exit();
        }

        if ($order['status'] !== 'completed') {
            $_SESSION['review_error'] = 'สามารถให้คะแนนได้เฉพาะออเดอร์ที่ทำเสร็จแล้วเท่านั้น';
            header("Location: my_orders.php");
            exit();
        }

        // บันทึก หรือ อัปเดตรีวิว
        $stmt_insert = $conn->prepare("
            INSERT INTO reviews (order_id, user_id, rating, comment)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment), created_at = NOW()
        ");
        $stmt_insert->execute([$order_id, $user_id, $rating, $comment]);

        $_SESSION['review_success'] = 'บันทึกการให้คะแนนและรีวิวของคุณเรียบร้อยแล้ว ขอบคุณครับ! ⭐';

    } catch (Exception $e) {
        $_SESSION['review_error'] = 'เกิดข้อผิดพลาดในการบันทึกรีวิว: ' . $e->getMessage();
    }

    header("Location: my_orders.php");
    exit();
}

header("Location: my_orders.php");
exit();
?>
