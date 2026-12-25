<?php
require_once '../config/database.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
session_destroy();
header("Location: " . BASE_URL . "/auth/login.php");
exit;