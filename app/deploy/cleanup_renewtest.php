<?php
/**
 * cleanup_renewtest.php — remove everything the renewal E2E test created.
 *
 *   php deploy/cleanup_renewtest.php [--dry-run]
 *
 * Removes: the throwaway admin, the invoices it raised, the matching recharge
 * rows, and its rows in login_attempts / auth_logs / activity_logs.
 * The customer (pnt_test) and its expiry are left alone.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$args = array_slice($argv, 1);
$dry  = in_array('--dry-run', $args, true);
$args = array_values(array_filter($args, fn($a) => $a !== '--dry-run'));
$name = $args[0] ?? 'renewtest';   /* any throwaway admin username */

function show(mysqli $conn, string $sql): int
{
    $r = $conn->query($sql);
    return $r ? (int)$r->fetch_row()[0] : -1;
}

echo "=== what would go ===\n";
printf("  admins               : %d\n", show($conn, "SELECT COUNT(*) FROM admins WHERE username='$name'"));
printf("  invoices (test ids)  : %d\n", show($conn, "SELECT COUNT(*) FROM invoices WHERE id IN (60,61,62,63)"));
printf("  recharge (test rows) : %d\n", show($conn, "SELECT COUNT(*) FROM recharge WHERE username='pnt_test' AND created_at >= '2026-11-02 05:00:00'"));
printf("  auth_logs            : %d\n", show($conn, "SELECT COUNT(*) FROM auth_logs WHERE username='$name'"));
printf("  login_attempts       : %d\n", show($conn, "SELECT COUNT(*) FROM login_attempts WHERE username='$name'"));
printf("  activity_logs        : %d\n", show($conn, "SELECT COUNT(*) FROM activity_logs WHERE username='$name'"));

if ($dry) { echo "\n(dry run — nothing deleted)\n"; exit; }

echo "\n=== deleting ===\n";
$stmts = [
    "DELETE FROM activity_logs   WHERE username='$name'",
    "DELETE FROM auth_logs       WHERE username='$name'",
    "DELETE FROM login_attempts  WHERE username='$name'",
    /* Test invoices raised during the E2E run, by explicit id — renew.php used
       to stamp them with the column default 'admin', so filtering on admin
       would miss some. */
    "DELETE FROM invoices        WHERE id IN (60,61,62,63)",
    "DELETE FROM recharge        WHERE username='pnt_test' AND created_at >= '2026-11-02 05:00:00'",
    "DELETE FROM admins          WHERE username='$name'",
];
foreach ($stmts as $sql) {
    $conn->query($sql);
    printf("  %-52s %d row(s)\n", substr($sql, 0, 52), $conn->affected_rows);
}

echo "\n=== after ===\n";
printf("  admins remaining     : %d\n", show($conn, "SELECT COUNT(*) FROM admins WHERE username='$name'"));
printf("  test invoices left   : %d\n", show($conn, "SELECT COUNT(*) FROM invoices WHERE id IN (60,61,62,63)"));
