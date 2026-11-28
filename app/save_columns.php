<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

/* Must be able to see the customer list to store a column preference for it. */
if (!canView('customers')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'msg' => 'Permission denied']);
    exit;
}

header('Content-Type: application/json');

$col   = trim($_POST['col']   ?? '');
$state = isset($_POST['state']) ? (int)$_POST['state'] : 0;
$state = $state ? 1 : 0;   /* normalise — only 0/1 ever reaches the JSON blob */

/* Must stay in step with $default_columns in users.php. Without this check any
   string could be written into the JSON blob, growing it without bound. */
$allowed = ['id','username','full_name','user_code','phone','address',
            'plan','ctype','branch','expiry','created'];

if (!$col || !$USER_ID) {
    echo json_encode(['status' => 'error', 'msg' => 'Missing params']);
    exit;
}
if (!in_array($col, $allowed, true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'msg' => 'Unknown column']);
    exit;
}

/* Ensure column_settings column exists */
$col_check = $conn->query("SHOW COLUMNS FROM admins LIKE 'column_settings'");
if ($col_check->num_rows === 0) {
    $conn->query("ALTER TABLE admins ADD COLUMN column_settings TEXT DEFAULT NULL");
}

/* Read current settings */
$res  = $conn->query("SELECT column_settings FROM admins WHERE id=" . (int)$USER_ID);
$row  = $res ? $res->fetch_assoc() : [];
$curr = json_decode($row['column_settings'] ?? '{}', true);
if (!is_array($curr)) $curr = [];

/* Update */
$curr[$col] = $state;
$json = $conn->real_escape_string(json_encode($curr));

if ($conn->query("UPDATE admins SET column_settings='$json' WHERE id=" . (int)$USER_ID)) {
    echo json_encode(['status' => 'ok', 'col' => $col, 'state' => $state]);
} else {
    echo json_encode(['status' => 'error', 'msg' => $conn->error]);
}
