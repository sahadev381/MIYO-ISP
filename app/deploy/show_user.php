<?php
/** deploy/show_user.php — print a few customer columns for a given username. */
require '/var/www/html/isp-system/config.php';
$u = $argv[1] ?? '';
if ($u === '') { echo "usage: show_user.php <username>\n"; exit(1); }
$st = $conn->prepare("SELECT id, username, branch_id, phone, email, address, expiry, status, blocked
                      FROM customers WHERE username = ? LIMIT 1");
$st->bind_param('s', $u);
$st->execute();
$x = $st->get_result()->fetch_assoc();
if (!$x) { echo "not found: $u\n"; exit(1); }
foreach ($x as $k => $v) printf("  %-10s %s\n", $k, $v === null ? '(null)' : (string)$v);
