<?php
/**
 * cleanup_admin.php — delete a throwaway admin and every row it left behind.
 *
 *   php deploy/cleanup_admin.php <username> [--dry-run]
 *
 * Touches only rows keyed by that admin username. No customer, invoice or
 * recharge data is ever modified, which is what makes it safe to run against
 * the live database after a UI test.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$args = array_slice($argv, 1);
$dry  = in_array('--dry-run', $args, true);
$args = array_values(array_filter($args, fn($a) => $a !== '--dry-run'));
$name = $args[0] ?? '';

if (!preg_match('/^[a-z0-9_]{3,24}$/', $name)) { fwrite(STDERR, "bad username\n"); exit(2); }

$tables = ['activity_logs', 'auth_logs', 'login_attempts'];
$count  = function (string $t) use ($conn, $name): int {
    $r = $conn->query("SELECT COUNT(*) FROM $t WHERE username = '$name'");
    return $r ? (int)$r->fetch_row()[0] : -1;
};

echo "=== $name ===\n";
printf("  %-16s %d\n", 'admins', $count('admins'));
foreach ($tables as $t) printf("  %-16s %d\n", $t, $count($t));

if ($dry) { echo "\n(dry run — nothing deleted)\n"; exit; }

echo "\n=== deleting ===\n";
foreach (array_merge($tables, ['admins']) as $t) {
    $conn->query("DELETE FROM $t WHERE username = '$name'");
    printf("  %-16s %d row(s)\n", $t, $conn->affected_rows);
}
