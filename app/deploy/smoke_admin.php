<?php
/**
 * smoke_admin.php — create or delete a temporary admin used for smoke tests.
 * Usage:  php smoke_admin.php create
 *         php smoke_admin.php delete
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$action = $argv[1] ?? '';
$user   = 'smokecheck';
$pass   = 'SmokeCheck!2026';

if ($action === 'delete') {
    $stmt = $conn->prepare("DELETE FROM admins WHERE username = ?");
    $stmt->bind_param('s', $user);
    $stmt->execute();
    echo "deleted rows: " . $stmt->affected_rows . "\n";
    $stmt->close();
    exit(0);
}

if ($action !== 'create') {
    echo "usage: php smoke_admin.php create|delete\n";
    exit(1);
}

/* make sure it does not already exist */
$stmt = $conn->prepare("SELECT id FROM admins WHERE username = ? LIMIT 1");
$stmt->bind_param('s', $user);
$stmt->execute();
$stmt->bind_result($existing);
$found = $stmt->fetch();
$stmt->close();

if ($found) {
    echo "already exists (id=$existing) — resetting password\n";
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("UPDATE admins SET password = ? WHERE username = ?");
    $stmt->bind_param('ss', $hash, $user);
    if ($stmt->execute() === false) { echo "UPDATE failed: " . $stmt->error . "\n"; exit(1); }
    echo "updated\n";
    exit(0);
}

$hash   = password_hash($pass, PASSWORD_DEFAULT);
$role   = 'superadmin';
$branch = 1;

/* branch_id may be NULL-able; find a real branch if branch 1 is absent */
$r = $conn->query("SELECT id FROM branches ORDER BY id LIMIT 1");
if ($r && $row = $r->fetch_row()) { $branch = (int)$row[0]; }

$stmt = $conn->prepare("INSERT INTO admins (username, password, role, branch_id) VALUES (?, ?, ?, ?)");
if ($stmt === false) { echo "prepare failed: " . $conn->error . "\n"; exit(1); }
$stmt->bind_param('sssi', $user, $hash, $role, $branch);
if ($stmt->execute() === false) { echo "INSERT failed: " . $stmt->error . "\n"; exit(1); }
echo "created id=" . $stmt->insert_id . " branch=$branch\n";
$stmt->close();
