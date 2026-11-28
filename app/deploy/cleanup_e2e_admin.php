<?php
/**
 * cleanup_e2e_admin.php — remove the throwaway E2E superadmin and every trace
 * of it from the audit tables. Only ever touches the hard-coded username.
 *
 * Usage: php deploy/cleanup_e2e_admin.php [--keep-account]
 */
require_once __DIR__ . '/../config.php';

$USER = 'e2echeck';
$keepAccount = in_array('--keep-account', $argv, true);

$st = $conn->prepare("SELECT id, username, role FROM admins WHERE username = ?");
$st->bind_param('s', $USER);
$st->execute();
$adm = $st->get_result()->fetch_assoc();

echo "=== before ===\n";
printf("  admins row        : %s\n", $adm ? "#{$adm['id']} {$adm['username']} ({$adm['role']})" : 'absent');
foreach (['auth_logs', 'login_attempts', 'activity_log'] as $t) {
    $q = $conn->prepare("SELECT COUNT(*) c FROM $t WHERE username = ?");
    $q->bind_param('s', $USER);
    $q->execute();
    printf("  %-17s: %d\n", $t, (int)$q->get_result()->fetch_assoc()['c']);
}

foreach (['auth_logs', 'login_attempts', 'activity_log'] as $t) {
    $q = $conn->prepare("DELETE FROM $t WHERE username = ?");
    $q->bind_param('s', $USER);
    $q->execute();
    printf("deleted %d row(s) from %s\n", $conn->affected_rows, $t);
}

if (!$keepAccount) {
    $q = $conn->prepare("DELETE FROM admins WHERE username = ?");
    $q->bind_param('s', $USER);
    $q->execute();
    printf("deleted %d admin row(s)\n", $conn->affected_rows);
} else {
    echo "admin account kept (--keep-account)\n";
}

echo "\n=== after ===\n";
foreach (['auth_logs', 'login_attempts', 'activity_log'] as $t) {
    $q = $conn->prepare("SELECT COUNT(*) c FROM $t WHERE username = ?");
    $q->bind_param('s', $USER);
    $q->execute();
    printf("  %-17s: %d\n", $t, (int)$q->get_result()->fetch_assoc()['c']);
}

echo "\n=== auth_logs distribution ===\n";
$r = $conn->query("SELECT event, status, COUNT(*) c FROM auth_logs GROUP BY event, status ORDER BY event, status");
while ($x = $r->fetch_assoc()) printf("  %-8s %-8s %d\n", $x['event'], $x['status'], $x['c']);

echo "\n=== admins remaining ===\n";
$r = $conn->query("SELECT id, username, role FROM admins ORDER BY id");
while ($x = $r->fetch_assoc()) printf("  #%-3s %-12s %s\n", $x['id'], $x['username'], $x['role']);
