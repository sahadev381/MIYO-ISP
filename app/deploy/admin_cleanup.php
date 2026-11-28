<?php
/**
 * admin_cleanup.php — list / remove the temporary admin accounts created
 * purely for browser verification.
 *
 * Usage:
 *   php admin_cleanup.php            # list
 *   php admin_cleanup.php --delete   # delete smokecheck + hmscheck
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

$targets = ['smokecheck', 'hmscheck'];
$delete  = in_array('--delete', $argv, true);

$in = implode(',', array_fill(0, count($targets), '?'));
$stmt = $conn->prepare("SELECT id, username, role, branch_id FROM admins WHERE username IN ($in)");
if ($stmt === false) { fwrite(STDERR, "prepare failed: " . $conn->error . "\n"); exit(1); }
$stmt->bind_param(str_repeat('s', count($targets)), ...$targets);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

if (!$rows) { echo "No temp admins found.\n"; exit(0); }

echo "Found " . count($rows) . " temp admin(s):\n";
foreach ($rows as $r) {
    echo "  id={$r['id']}  {$r['username']}  role={$r['role']}  branch_id={$r['branch_id']}\n";
}

if (!$delete) { echo "\nDry run. Re-run with --delete to remove them.\n"; exit(0); }

$del = $conn->prepare("DELETE FROM admins WHERE username IN ($in)");
if ($del === false) { fwrite(STDERR, "prepare failed: " . $conn->error . "\n"); exit(1); }
$del->bind_param(str_repeat('s', count($targets)), ...$targets);
if ($del->execute() === false) { fwrite(STDERR, "delete failed: " . $del->error . "\n"); exit(1); }
echo "\nDeleted {$conn->affected_rows} row(s).\n";

$chk = $conn->query("SELECT COUNT(*) AS n FROM admins");
echo "Remaining admins: " . ($chk ? $chk->fetch_assoc()['n'] : '?') . "\n";
