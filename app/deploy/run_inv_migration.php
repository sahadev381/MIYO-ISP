<?php
/**
 * run_inv_migration.php — applies deploy/inventory_products_migration.sql using
 * the application's own DB credentials (no need for MySQL root). Idempotent.
 */
require '/var/www/html/isp-system/config.php';

$sql = file_get_contents('/var/www/html/isp-system/deploy/inventory_products_migration.sql');
if ($sql === false) {
    echo "ERROR: cannot read migration SQL\n";
    exit(1);
}

if ($conn->multi_query($sql)) {
    do {
        if ($res = $conn->store_result()) { $res->free(); }
    } while ($conn->more_results() && $conn->next_result());
}

if ($conn->error) {
    echo "ERROR: " . $conn->error . "\n";
    exit(1);
}

// Confirm
$tbl = $conn->query("SHOW TABLES LIKE 'inventory_products'")->num_rows;
$col = $conn->query("SELECT COUNT(*) v FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='isp_system' AND TABLE_NAME='inventory_items' AND COLUMN_NAME='product_id'")->fetch_assoc()['v'];
echo "inventory_products table: " . ($tbl ? "OK" : "MISSING") . "\n";
echo "inventory_items.product_id column: " . ($col ? "OK" : "MISSING") . "\n";
echo "MIGRATION DONE\n";
