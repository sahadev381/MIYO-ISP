<?php
/** apply_inventory_migration.php — apply inventory_products migration via app credentials (CLI only) */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

echo "DB: " . DB_NAME . "\n\n";

/* 1. product catalogue table */
$sql1 = "CREATE TABLE IF NOT EXISTS inventory_products (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    category    VARCHAR(100) NOT NULL DEFAULT '',
    name        VARCHAR(150) NOT NULL,
    brand       VARCHAR(100) NOT NULL DEFAULT '',
    model       VARCHAR(100) NOT NULL DEFAULT '',
    cost_price  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    sale_price  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    unit        VARCHAR(20)  NOT NULL DEFAULT 'pcs',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if ($conn->query($sql1)) {
    echo "[OK]   inventory_products table ready\n";
} else {
    echo "[FAIL] create table: " . $conn->error . "\n";
}

/* 2. product_id column on inventory_items */
$r = $conn->query("SELECT COUNT(*) FROM information_schema.COLUMNS
                   WHERE TABLE_SCHEMA = DATABASE()
                     AND TABLE_NAME   = 'inventory_items'
                     AND COLUMN_NAME  = 'product_id'");
$has = $r ? (int)$r->fetch_row()[0] : -1;

if ($has === 0) {
    if ($conn->query("ALTER TABLE inventory_items ADD COLUMN product_id INT NULL AFTER issued_to_staff")) {
        echo "[OK]   inventory_items.product_id added\n";
    } else {
        echo "[FAIL] alter table: " . $conn->error . "\n";
    }
} elseif ($has === 1) {
    echo "[SKIP] inventory_items.product_id already exists\n";
} else {
    echo "[FAIL] could not inspect information_schema\n";
}

/* 3. verify */
echo "\n--- verification ---\n";
$r = $conn->query("SHOW COLUMNS FROM inventory_items LIKE 'product_id'");
echo "inventory_items.product_id: " . ($r && $r->num_rows ? "present" : "MISSING") . "\n";

$r = $conn->query("SELECT COUNT(*) FROM inventory_products");
if ($r) { echo "inventory_products rows: " . $r->fetch_row()[0] . "\n"; }

$r = $conn->query("SELECT COUNT(*) FROM inventory_items");
if ($r) { echo "inventory_items rows: " . $r->fetch_row()[0] . "\n"; }
