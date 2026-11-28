<?php
include 'config.php';
require_once __DIR__ . '/includes/auth.php';

/* Was completely unauthenticated: anyone with the URL could deactivate a customer. */
requireAction('activate');

$raw_user = (string)($_GET['user'] ?? '');
$status   = (string)($_GET['status'] ?? '');
if ($raw_user === '' || !in_array($status, ['active', 'inactive', 'blocked'], true)) {
    http_response_code(400);
    die("Username and a valid status are required");
}

$user = $conn->real_escape_string($raw_user);

// Update query: use the correct column name
$conn->query("UPDATE customers SET status='$status' WHERE username='$user'");

// Redirect back
header("Location: user_view.php?user=" . urlencode($raw_user));
exit;
?>

