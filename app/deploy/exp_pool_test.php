<?php
/**
 * exp_pool_test.php — isolated fixture for the EXPIRED-pool routing test.
 *
 * Creates two throwaway customers + radcheck entries:
 *   exp_pool_test      expiry = yesterday  → must get Framed-Pool=EXPIRED
 *   exp_pool_live      expiry = tomorrow   → must NOT get Framed-Pool
 *
 * Usage: php deploy/exp_pool_test.php create|drop|status
 */
require_once __DIR__ . '/../config.php';

$action = $argv[1] ?? 'status';
$users  = ['exp_pool_test', 'exp_pool_today', 'exp_pool_live'];
$pass   = 'ExpPoolTest!2026';

function drop_users($conn, array $users)
{
    foreach ($users as $u) {
        $conn->query("DELETE FROM radcheck  WHERE username='$u'");
        $conn->query("DELETE FROM radreply  WHERE username='$u'");
        $conn->query("DELETE FROM radusergroup WHERE username='$u'");
        $conn->query("DELETE FROM customers  WHERE username='$u'");
        echo "  dropped $u\n";
    }
}

if ($action === 'drop') {
    drop_users($conn, $users);
    exit;
}

/* Helper actions for the Expiration-override matrix. */
if ($action === 'expiration-add') {
    $conn->query("DELETE FROM radcheck WHERE username='exp_pool_test' AND attribute='Expiration'");
    $conn->query("INSERT INTO radcheck (username, attribute, op, value)
                  VALUES ('exp_pool_test','Expiration',':=','01 Jan 2020 00:00:00')");
    echo "  Expiration (past) added to exp_pool_test\n";
    exit;
}
if ($action === 'expiration-past') {
    $conn->query("DELETE FROM radcheck WHERE username='exp_pool_live' AND attribute='Expiration'");
    $conn->query("INSERT INTO radcheck (username, attribute, op, value)
                  VALUES ('exp_pool_live','Expiration',':=','01 Jan 2020 00:00:00')");
    echo "  Expiration (past) added to exp_pool_live (NOT expired by expiry date)\n";
    exit;
}
if ($action === 'expiration-drop') {
    $conn->query("DELETE FROM radcheck WHERE attribute='Expiration'
                    AND username IN ('exp_pool_test','exp_pool_live')");
    echo "  Expiration rows removed from fixtures\n";
    exit;
}

if ($action === 'create') {
    drop_users($conn, $users);

    $plan = $conn->query("SELECT id FROM plans LIMIT 1")->fetch_assoc();
    $br   = $conn->query("SELECT id FROM branches LIMIT 1")->fetch_assoc();
    $planId = $plan ? (int)$plan['id'] : 'NULL';
    $brId   = $br   ? (int)$br['id']   : 'NULL';

    $rows = [
        ['exp_pool_test',  'Expired Yesterday Fixture', 'DATE_SUB(CURDATE(), INTERVAL 1 DAY)'],
        ['exp_pool_today', 'Expires Today Fixture',     'CURDATE()'],
        ['exp_pool_live',  'Live Pool Fixture',         'DATE_ADD(CURDATE(), INTERVAL 1 DAY)'],
    ];

    foreach ($rows as [$u, $name, $exp]) {
        $sql = "INSERT INTO customers
                  (username, password, full_name, phone, address, plan_id, branch_id,
                   status, expiry, blocked, created_at)
                VALUES ('$u', 'x', '$name', '9800000000', 'Fixture', $planId, $brId,
                        'active', $exp, 0, NOW())";
        if ($conn->query($sql) === false) { echo "ERR customers $u: " . $conn->error . "\n"; exit(1); }

        $st = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value)
                              VALUES (?, 'Cleartext-Password', ':=', ?)");
        $st->bind_param('ss', $u, $pass);
        if ($st->execute() === false) { echo "ERR radcheck $u: " . $st->error . "\n"; exit(1); }
        $st->close();
        echo "  created $u\n";
    }
    echo "done\n";
}

echo "=== fixture status ===\n";
foreach ($users as $u) {
    $r = $conn->query("SELECT username, expiry, status, blocked, on_hold FROM customers WHERE username='$u'")->fetch_assoc();
    if (!$r) { echo "  $u: (missing)\n"; continue; }
    $expired = ($r['expiry'] < date('Y-m-d')) ? 'EXPIRED' : 'live';
    printf("  %-16s expiry=%s  %s  status=%s blocked=%s on_hold=%s\n",
        $r['username'], $r['expiry'], $expired, $r['status'], $r['blocked'], $r['on_hold'] ?? '-');
}
