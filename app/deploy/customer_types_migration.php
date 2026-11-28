<?php
/**
 * customer_types_migration.php — schema for the Customer Types feature.
 *
 *   php customer_types_migration.php              # apply schema + seed types
 *   php customer_types_migration.php --classify   # also tag existing customers
 *                                                 # from their plan name prefix
 *   php customer_types_migration.php --status     # show current state
 *
 * Safe to re-run: every step checks before it acts.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

$applyClassify = in_array('--classify', $argv, true);
$showOnly      = in_array('--status', $argv, true);

function has_table($conn, $t) {
    $st = $conn->prepare("SELECT 1 FROM information_schema.tables
                          WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1");
    $st->bind_param('s', $t); $st->execute();
    $ok = (bool)$st->get_result()->fetch_row();
    $st->close();
    return $ok;
}
function has_column($conn, $t, $c) {
    $st = $conn->prepare("SELECT 1 FROM information_schema.columns
                          WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1");
    $st->bind_param('ss', $t, $c); $st->execute();
    $ok = (bool)$st->get_result()->fetch_row();
    $st->close();
    return $ok;
}
function has_index($conn, $t, $i) {
    $st = $conn->prepare("SELECT 1 FROM information_schema.statistics
                          WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1");
    $st->bind_param('ss', $t, $i); $st->execute();
    $ok = (bool)$st->get_result()->fetch_row();
    $st->close();
    return $ok;
}

if ($showOnly) {
    echo "customer_types table : " . (has_table($conn, 'customer_types') ? 'yes' : 'no') . "\n";
    echo "customers.customer_type_id : " . (has_column($conn, 'customers', 'customer_type_id') ? 'yes' : 'no') . "\n";
    if (has_table($conn, 'customer_types')) {
        $r = $conn->query("SELECT id, name, status FROM customer_types ORDER BY sort_order, name");
        while ($x = $r->fetch_assoc()) echo "  #{$x['id']} {$x['name']} ({$x['status']})\n";
        $n = $conn->query("SELECT COUNT(*) c FROM customers WHERE customer_type_id IS NOT NULL")->fetch_assoc()['c'];
        echo "customers with a type: $n\n";
    }
    exit(0);
}

/* ── 1. customer_types ──────────────────────────────────────────────────── */
if (!has_table($conn, 'customer_types')) {
    $sql = "CREATE TABLE customer_types (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        name        VARCHAR(60)  NOT NULL,
        description VARCHAR(255) DEFAULT NULL,
        color       VARCHAR(7)   DEFAULT '#2563eb',
        status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
        sort_order  INT NOT NULL DEFAULT 0,
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_customer_type_name (name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if ($conn->query($sql) === false) { fwrite(STDERR, "create table failed: " . $conn->error . "\n"); exit(1); }
    echo "created table customer_types\n";
} else {
    echo "customer_types already exists\n";
}

/* ── 2. customers.customer_type_id ──────────────────────────────────────── */
if (!has_column($conn, 'customers', 'customer_type_id')) {
    if ($conn->query("ALTER TABLE customers ADD COLUMN customer_type_id INT DEFAULT NULL AFTER branch_id") === false) {
        fwrite(STDERR, "add column failed: " . $conn->error . "\n"); exit(1);
    }
    echo "added customers.customer_type_id\n";
} else {
    echo "customers.customer_type_id already exists\n";
}

if (!has_index($conn, 'customers', 'idx_customer_type')) {
    if ($conn->query("ALTER TABLE customers ADD INDEX idx_customer_type (customer_type_id)") === false) {
        fwrite(STDERR, "add index failed: " . $conn->error . "\n"); exit(1);
    }
    echo "added index idx_customer_type\n";
} else {
    echo "index idx_customer_type already exists\n";
}

/* ── 3. seed default types (only when the table is empty) ───────────────── */
$count = (int)$conn->query("SELECT COUNT(*) c FROM customer_types")->fetch_assoc()['c'];
if ($count === 0) {
    $seed = [
        ['Home',       'Residential connection',              '#16a34a', 10],
        ['SOHO',       'Small office / home office',          '#0891b2', 20],
        ['Corporate',  'Business / corporate account',        '#2563eb', 30],
        ['Tender',     'Tender or project based connection',  '#f59e0b', 40],
        ['Institution', 'School, bank, government office',    '#7c3aed', 50],
    ];
    $st = $conn->prepare("INSERT INTO customer_types (name, description, color, sort_order) VALUES (?,?,?,?)");
    if ($st === false) { fwrite(STDERR, "prepare seed failed: " . $conn->error . "\n"); exit(1); }
    foreach ($seed as $s) {
        $st->bind_param('sssi', $s[0], $s[1], $s[2], $s[3]);
        if ($st->execute() === false) { fwrite(STDERR, "seed failed: " . $st->error . "\n"); exit(1); }
    }
    $st->close();
    echo "seeded " . count($seed) . " default customer types\n";
} else {
    echo "customer_types already has $count row(s) — not seeding\n";

    /* Self-heal: re-seed any DEFAULT type that went missing (e.g. after a
       cleanup script removed one by mistake). Never touches custom types. */
    $defaults = [
        ['Home',       'Residential connection',              '#16a34a', 10],
        ['SOHO',       'Small office / home office',          '#0891b2', 20],
        ['Corporate',  'Business / corporate account',        '#2563eb', 30],
        ['Tender',     'Tender or project based connection',  '#f59e0b', 40],
        ['Institution', 'School, bank, government office',    '#7c3aed', 50],
    ];
    $present = [];
    $r = $conn->query("SELECT name FROM customer_types");
    while ($x = $r->fetch_assoc()) $present[$x['name']] = true;
    $st = $conn->prepare("INSERT INTO customer_types (name, description, color, sort_order) VALUES (?,?,?,?)");
    $healed = 0;
    foreach ($defaults as $s) {
        if (isset($present[$s[0]])) continue;
        $st->bind_param('sssi', $s[0], $s[1], $s[2], $s[3]);
        if ($st->execute() !== false) { $healed++; echo "re-seeded missing default type: {$s[0]}\n"; }
    }
    $st->close();
    if ($healed > 0) echo "healed $healed missing default type(s)\n";
}

/* ── 4. optional: classify existing customers from their plan name ──────── */
if ($applyClassify) {
    $map = [
        'Home'        => ['Home'],
        'SOHO'        => ['SOHO'],
        'Corporate'   => ['Corporate'],
        'Tender'      => ['Tender'],
        'Institution' => ['School', 'Bank', 'Campus', 'College'],
    ];
    $ids = [];
    $r = $conn->query("SELECT id, name FROM customer_types");
    while ($x = $r->fetch_assoc()) $ids[$x['name']] = (int)$x['id'];

    $total = 0;
    foreach ($map as $typeName => $prefixes) {
        if (!isset($ids[$typeName])) continue;
        $tid = $ids[$typeName];
        foreach ($prefixes as $prefix) {
            $like = $conn->real_escape_string($prefix . '%');
            $sql = "UPDATE customers c
                    JOIN plans p ON p.id = c.plan_id
                    SET c.customer_type_id = $tid
                    WHERE c.customer_type_id IS NULL AND p.name LIKE '$like'";
            if ($conn->query($sql) === false) { fwrite(STDERR, "classify failed: " . $conn->error . "\n"); exit(1); }
            $total += $conn->affected_rows;
        }
    }
    echo "classified $total customer(s) from plan names\n";
    $left = (int)$conn->query("SELECT COUNT(*) c FROM customers WHERE customer_type_id IS NULL")->fetch_assoc()['c'];
    echo "$left customer(s) still unassigned\n";
}

$r = $conn->query("SELECT COUNT(*) c FROM customer_types")->fetch_assoc();
echo "\nDone. customer_types rows: {$r['c']}\n";
