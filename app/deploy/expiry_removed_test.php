<?php
/**
 * expiry_removed_test.php — DB side of the "expiry is not editable" test.
 *   php expiry_removed_test.php setup      create throwaway customer
 *   php expiry_removed_test.php show       print current expiry + a few fields
 *   php expiry_removed_test.php teardown   delete throwaway customer + radius rows
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

$U = 'zzexptest01';
$mode = $argv[1] ?? 'show';

if ($mode === 'setup') {
    foreach (['customers', 'radcheck', 'radreply', 'radusergroup'] as $t) {
        $s = $conn->prepare("DELETE FROM $t WHERE username = ?");
        $s->bind_param('s', $U); $s->execute(); $s->close();
    }

    $branch = 1;
    if ($r = $conn->query("SELECT id FROM branches ORDER BY id LIMIT 1")) {
        if ($row = $r->fetch_row()) $branch = (int)$row[0];
    }
    $plan = null;
    if ($r = $conn->query("SELECT id FROM plans ORDER BY id LIMIT 1")) {
        if ($row = $r->fetch_row()) $plan = (int)$row[0];
    }

    $pass  = password_hash('TestPass!2026', PASSWORD_DEFAULT);
    $name  = 'Expiry Test User';
    $phone = '9800000077';
    $email = 'expiry@example.com';
    $addr  = 'Expiry Test Address';
    $exp   = date('Y-m-d', strtotime('+45 days'));

    $s = $conn->prepare("INSERT INTO customers
        (username, password, full_name, phone, email, address, plan_id, branch_id, expiry, status)
        VALUES (?,?,?,?,?,?,?,?,?,'active')");
    if ($s === false) { echo "prepare failed: " . $conn->error . "\n"; exit(1); }
    $s->bind_param('ssssssiis', $U, $pass, $name, $phone, $email, $addr, $plan, $branch, $exp);
    if ($s->execute() === false) { echo "insert failed: " . $s->error . "\n"; exit(1); }
    echo "created $U expiry=$exp email=$email branch=$branch plan=" . var_export($plan, true) . "\n";
    $s->close();
    exit(0);
}

if ($mode === 'teardown') {
    foreach (['customers', 'radcheck', 'radreply', 'radusergroup'] as $t) {
        $s = $conn->prepare("DELETE FROM $t WHERE username = ?");
        $s->bind_param('s', $U); $s->execute();
        echo "$t deleted: " . $s->affected_rows . "\n";
        $s->close();
    }
    exit(0);
}

$s = $conn->prepare("SELECT username, full_name, phone, email, expiry, olt, olt_port, db_port, vlan,
                            branch_id, plan_id, status
                     FROM customers WHERE username = ?");
$s->bind_param('s', $U);
$s->execute();
$row = $s->get_result()->fetch_assoc();
$s->close();
if (!$row) { echo "NOT FOUND\n"; exit(1); }
foreach ($row as $k => $v) printf("%-12s %s\n", $k, $v === null ? '(NULL)' : $v);
