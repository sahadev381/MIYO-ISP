<?php
/**
 * One-off migration: add customers.mac_lock_rearm_id.
 *
 * Idempotent. Records the highest radacctid of sessions that were already
 * online when an admin clicked "Unlock MAC", so the auto-lock engine can
 * ignore those old sessions and bind only to the FIRST genuinely new one.
 *
 * Run as www-data (it owns read access to /var/www/db_credentials.php):
 *   sudo -u www-data php migrate_mac_rearm.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once '/var/www/html/isp-system/config.php';

$col = $conn->query("SHOW COLUMNS FROM customers LIKE 'mac_lock_rearm_id'");
if ($col === false) { fwrite(STDERR, "SHOW COLUMNS failed: " . $conn->error . "\n"); exit(1); }

$before = (int)$conn->query("SELECT COUNT(*) AS c FROM customers")->fetch_assoc()['c'];
$disarmed = (int)$conn->query("SELECT COUNT(*) AS c FROM customers WHERE mac_lock=0")->fetch_assoc()['c'];

if ($col->num_rows > 0) {
    echo "SKIP: customers.mac_lock_rearm_id already exists.\n";
} else {
    $sql = "ALTER TABLE customers
            ADD COLUMN mac_lock_rearm_id BIGINT NULL DEFAULT NULL";
    if ($conn->query($sql) === false) {
        fwrite(STDERR, "ALTER TABLE failed: " . $conn->error . "\n");
        exit(1);
    }
    echo "OK: added customers.mac_lock_rearm_id.\n";
}

$check = $conn->query("SHOW COLUMNS FROM customers LIKE 'mac_lock_rearm_id'")->fetch_assoc();
$after = (int)$conn->query("SELECT COUNT(*) AS c FROM customers")->fetch_assoc()['c'];
$nonnull = (int)$conn->query("SELECT COUNT(*) AS c FROM customers WHERE mac_lock_rearm_id IS NOT NULL")->fetch_assoc()['c'];

echo "column: " . ($check ? $check['Field'] . ' ' . $check['Type'] . ' null=' . $check['Null'] . ' default=' . var_export($check['Default'], true) : 'MISSING') . "\n";
echo "customer rows before/after: $before / $after\n";
echo "rows with a marker (should be 0 on first run): $nonnull\n";
echo "customers currently disarmed (mac_lock=0) — reported, NOT changed: $disarmed\n";

exit($check ? 0 : 1);
