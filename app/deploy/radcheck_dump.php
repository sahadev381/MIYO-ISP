<?php
/** deploy/radcheck_dump.php — all radcheck/radreply rows for a user. */
require '/var/www/html/isp-system/config.php';
$u = $argv[1] ?? '';
foreach (['radcheck', 'radreply'] as $t) {
    echo "=== $t ===\n";
    $st = $conn->prepare("SELECT attribute, op, value FROM `$t` WHERE username = ?");
    $st->bind_param('s', $u);
    $st->execute();
    $r = $st->get_result();
    if (!$r->num_rows) { echo "  (none)\n"; continue; }
    while ($x = $r->fetch_assoc())
        printf("  %-26s %-3s %s\n", $x['attribute'], $x['op'], $x['value']);
}
$st = $conn->prepare("SELECT status, blocked, expiry, mac_lock, mac_address FROM customers WHERE username=?");
$st->bind_param('s', $u);
$st->execute();
echo "=== customer ===\n";
foreach ($st->get_result()->fetch_assoc() ?: [] as $k => $v) printf("  %-14s %s\n", $k, $v === null ? '(null)' : $v);
