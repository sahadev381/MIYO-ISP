<?php
/**
 * ctype_e2e_fixture.php — create / remove the throwaway customer used by the
 * Customer Types end-to-end test. Never touches a real customer.
 *
 *   sudo -u www-data php deploy/ctype_e2e_fixture.php create
 *   sudo -u www-data php deploy/ctype_e2e_fixture.php drop
 */
include __DIR__ . '/../config.php';

$u = 'ctype_e2e_user';
$action = $argv[1] ?? 'create';

$conn->query("DELETE FROM customers WHERE username = '$u'");

if ($action === 'drop') {
    echo "fixture removed\n";
    exit;
}

$plan = $conn->query("SELECT id FROM plans LIMIT 1")->fetch_assoc();
$br   = $conn->query("SELECT id FROM branches LIMIT 1")->fetch_assoc();

$sql = "INSERT INTO customers
          (username, password, full_name, phone, address, plan_id, branch_id, status, expiry, created_at)
        VALUES ('$u', 'x', 'CTYPE E2E Fixture', '9800000000', 'Fixture Address',
                " . ($plan ? (int)$plan['id'] : 'NULL') . ",
                " . ($br ? (int)$br['id'] : 'NULL') . ",
                'active', DATE_ADD(CURDATE(), INTERVAL 30 DAY), NOW())";

if ($conn->query($sql)) {
    echo "fixture created id=" . $conn->insert_id . " plan=" . ($plan['id'] ?? 'NULL')
       . " branch=" . ($br['id'] ?? 'NULL') . "\n";
} else {
    echo "ERR " . $conn->error . "\n";
    exit(1);
}
