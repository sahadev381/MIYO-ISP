<?php
session_start();

// Include database connection & logger
include 'config.php';
include 'includes/logger.php';

// Connect logger to DB
Logger::setDB($conn);

// Only log if user is logged in
if (isset($_SESSION['user_id'], $_SESSION['username'])) {
    Logger::auth(
        (int)$_SESSION['user_id'],
        $_SESSION['username'],
        "LOGOUT",
        "SUCCESS"
    );
}

// Destroy session
session_unset();
session_destroy();

// Redirect to login page
//header("Location: /index.php");
//exit;

define('BASE_URL', '/isp-system/');
header("Location: " . BASE_URL . "index.php");
exit;
