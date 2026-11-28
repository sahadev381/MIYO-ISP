<?php
/**
 * deploy/mk_bulk_fixtures.php — create / remove throwaway customers so the
 * multi-customer bulk path can be tested without touching real accounts.
 *
 *   php mk_bulk_fixtures.php create    # 3 customers zzbulk1..3
 *   php mk_bulk_fixtures.php list
 *   php mk_bulk_fixtures.php drop
 */
require '/var/www/html/isp-system/config.php';

$cmd = $argv[1] ?? 'list';
$PREFIX = 'zzbulk';

if ($cmd === 'create') {
    $made = 0;
    for ($i = 1; $i <= 3; $i++) {
        $u = $PREFIX . $i;

        $st = $conn->prepare("SELECT username FROM customers WHERE username = ?");
        $st->bind_param('s', $u);
        $st->execute();
        if ($st->get_result()->num_rows) { echo "  $u exists, skipped\n"; continue; }

        $plan = 10; $branch = 6; $expiry = date('Y-m-d', strtotime('+200 days'));
        $name = "Bulk Fixture $i";
        $addr = 'fixture';
        $st = $conn->prepare("INSERT INTO customers
                (username, password, plan_id, branch_id, expiry, status, blocked,
                 full_name, phone, address, created_at)
              VALUES (?, '', ?, ?, ?, 'active', 0, ?, '9800000000', ?, NOW())");
        $st->bind_param('siisss', $u, $plan, $branch, $expiry, $name, $addr);
        $st->execute();

        /* credentials so the account would really be able to authenticate */
        $conn->query("INSERT INTO radcheck (username, attribute, op, value)
                      VALUES ('$u', 'Cleartext-Password', ':=', 'fixturepass')");
        $conn->query("INSERT INTO radreply (username, attribute, op, value)
                      VALUES ('$u', 'Mikrotik-Rate-Limit', ':=', '10M/10M')");
        $made++;
    }
    echo "created $made fixture(s)\n";
    exit(0);
}

if ($cmd === 'drop') {
    $conn->query("DELETE FROM customers WHERE username LIKE '{$PREFIX}%'");
    $n1 = $conn->affected_rows;
    $conn->query("DELETE FROM radcheck WHERE username LIKE '{$PREFIX}%'");
    $conn->query("DELETE FROM radreply WHERE username LIKE '{$PREFIX}%'");
    echo "removed $n1 fixture customer(s)\n";
    exit(0);
}

$r = $conn->query("SELECT username, plan_id, branch_id, customer_type_id, expiry, status, blocked
                   FROM customers WHERE username LIKE '{$PREFIX}%' ORDER BY username");
if (!$r || !$r->num_rows) { echo "  (no fixtures)\n"; exit(0); }
printf("%-12s %-6s %-6s %-6s %-12s %-9s %s\n", 'username','plan','branch','type','expiry','status','blocked');
while ($x = $r->fetch_assoc())
    printf("%-12s %-6s %-6s %-6s %-12s %-9s %s\n",
        $x['username'], $x['plan_id'], $x['branch_id'],
        $x['customer_type_id'] ?? '-', $x['expiry'], $x['status'], $x['blocked']);
