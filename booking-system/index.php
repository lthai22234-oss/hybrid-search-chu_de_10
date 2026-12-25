<?php
require_once 'config/database.php';
require_once 'includes/auth.php';

if (!empty($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'admin') {
        header("Location: " . BASE_URL . "/admin/bookings.php");
    } else {
        header("Location: " . BASE_URL . "/user/book.php");
    }
    exit;
}

header("Location: " . BASE_URL . "/auth/login.php");
exit;