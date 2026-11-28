<?php
require_once __DIR__ . '/../config.php';

echo "=== admins ===\n";
$r = $conn->query("SELECT id, username, role, branch_id FROM admins ORDER BY id");
$n = 0;
while ($x = $r->fetch_assoc()) {
    $n++;
    printf("  #%-3s %-14s role=%-12s branch=%s\n", $x['id'], $x['username'], $x['role'], $x['branch_id'] ?? '-');
}
echo "  total: $n\n";

echo "\n=== auth_logs: latest 8 ===\n";
$r = $conn->query("SELECT id, user_id, username, event, status, ip_address, created_at
                   FROM auth_logs ORDER BY created_at DESC, id DESC LIMIT 8");
while ($x = $r->fetch_assoc()) {
    printf("  #%-4s uid=%-4s %-12s %-7s %-8s %-16s %s\n",
        $x['id'], $x['user_id'], $x['username'], $x['event'], $x['status'], $x['ip_address'], $x['created_at']);
}

echo "\n=== auth_logs: rows whose username is not a current admin ===\n";
$r = $conn->query("SELECT DISTINCT username FROM auth_logs
                   WHERE username NOT IN (SELECT username FROM admins)");
while ($x = $r->fetch_assoc()) echo "  " . $x['username'] . "\n";
