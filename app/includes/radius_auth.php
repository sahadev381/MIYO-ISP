<?php
session_start();
include("db_connection.php");

// Get input
$username = $_POST['username'] ?? '';
$password = $_POST['password'] ?? '';

// ? Get MAC from MikroTik / Radius
$user_mac = $_POST['mac'] ?? $_POST['Calling-Station-Id'] ?? '';

if (empty($username) || empty($password)) {
    die("Username and password required");
}

// Fetch user
$query = "SELECT * FROM users WHERE username = ?";
$stmt = $conn->prepare($query);
$stmt->bind_param("s", $username);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();

// Check user exists
if (!$user) {
    die("Invalid username or password");
}

// Verify password
if (!password_verify($password, $user['password'])) {
    die("Invalid username or password");
}

// ?? MAC LOCK LOGIC
if ($user['mac_lock'] == 1) {

    // FIRST LOGIN ? SAVE MAC
    if (empty($user['mac_address'])) {

        if (empty($user_mac)) {
            die("MAC address not detected");
        }

        $update = "UPDATE users SET mac_address = ? WHERE id = ?";
        $stmt2 = $conn->prepare($update);
        $stmt2->bind_param("si", $user_mac, $user['id']);
        $stmt2->execute();
    }

    // NEXT LOGIN ? CHECK MAC
    elseif ($user['mac_address'] !== $user_mac) {
        header("Location: login.php?error=mac_mismatch");
        exit;
    }
}

// ? SESSION CONTROL (basic)
$_SESSION['user_id'] = $user['id'];
$_SESSION['username'] = $user['username'];

// Redirect after login
header("Location: dashboard.php");
exit;
?>
