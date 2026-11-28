<?php
require_once __DIR__ . '/../config.php';

$user = $argv[1] ?? 'pnt_test';
$date = $argv[2] ?? '2026-11-02';

echo "=== BEFORE ===\n";
$st = $conn->prepare("SELECT username, expiry, status, blocked, on_hold, grace_used, grace_days_given FROM customers WHERE username=?");
$st->bind_param('s', $user); $st->execute();
print_r($st->get_result()->fetch_assoc());

$st = $conn->prepare("UPDATE customers SET expiry=? WHERE username=?");
$st->bind_param('ss', $date, $user);
$ok = $st->execute();
echo "UPDATE execute: " . ($ok ? 'true' : 'false') . " affected=" . $conn->affected_rows . "\n";

echo "=== AFTER ===\n";
$st = $conn->prepare("SELECT username, expiry FROM customers WHERE username=?");
$st->bind_param('s', $user); $st->execute();
print_r($st->get_result()->fetch_assoc());

echo "=== recent activity log for $user ===\n";
$has = $conn->query("SHOW TABLES LIKE 'activity_log'")->num_rows;
if ($has) {
    $st = $conn->prepare("SELECT * FROM activity_log WHERE details LIKE ? OR username LIKE ? ORDER BY id DESC LIMIT 8");
    $like = "%$user%";
    $st->bind_param('ss', $like, $like);
    $st->execute();
    $rs = $st->get_result();
    $n = 0;
    while ($x = $rs->fetch_assoc()) { $n++; echo "  " . json_encode($x) . "\n"; }
    if (!$n) echo "  (none)\n";
} else {
    echo "  (no activity_log table)\n";
}
