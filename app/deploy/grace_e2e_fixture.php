<?php
/**
 * grace_e2e_fixture.php — throwaway customer for the Admin Grace test.
 *   sudo -n -u www-data php deploy/grace_e2e_fixture.php create
 *   sudo -n -u www-data php deploy/grace_e2e_fixture.php drop
 */
include __DIR__ . '/../config.php';

$u = 'grace_e2e_user';
$action = $argv[1] ?? 'create';

$conn->query("DELETE FROM customers WHERE username = '$u'");

if ($action === 'drop') { echo "fixture removed\n"; exit; }

$plan = $conn->query("SELECT id FROM plans LIMIT 1")->fetch_assoc();
$br   = $conn->query("SELECT id FROM branches LIMIT 1")->fetch_assoc();

/* Give it a fixed known expiry so the grace arithmetic is checkable. */
$expiry = date('Y-m-d', strtotime('+10 days'));

$sql = "INSERT INTO customers
          (username, password, full_name, phone, address, plan_id, branch_id,
           status, expiry, grace_used, grace_days_given, created_at)
        VALUES ('$u', 'x', 'Grace E2E Fixture', '9800000001', 'Grace Fixture Address',
                " . ($plan ? (int)$plan['id'] : 'NULL') . ",
                " . ($br ? (int)$br['id'] : 'NULL') . ",
                'active', '$expiry', 0, 0, NOW())";

if ($conn->query($sql)) {
    echo "fixture created id=" . $conn->insert_id . " expiry=$expiry\n";
} else {
    echo "ERR " . $conn->error . "\n";
    exit(1);
}
