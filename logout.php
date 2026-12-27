<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/condb.php';
remember_me_clear($conn);
$_SESSION = [];
session_destroy();
header("Location: index.php");
exit();
?>