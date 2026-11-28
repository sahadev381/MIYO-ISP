<?php
/** admin_list.php — list admin accounts (CLI only, no password hashes shown) */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$r = $conn->query("SELECT id, username, role, branch_id, LEFT(password,7) ph FROM admins ORDER BY id");
if (!$r) { echo "query failed: " . $conn->error . "\n"; exit(1); }
printf("%-4s %-16s %-14s %-8s %s\n", 'id', 'username', 'role', 'branch', 'hash-prefix');
while ($x = $r->fetch_assoc()) {
    printf("%-4s %-16s %-14s %-8s %s\n",
        $x['id'], $x['username'], (string)$x['role'],
        (string)$x['branch_id'], $x['ph']);
}
echo "\ntotal: " . $r->num_rows . " admin(s)\n";
