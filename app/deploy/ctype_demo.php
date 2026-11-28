<?php
/**
 * ctype_demo.php — assign the 'Corporate' type to one real customer so the
 * Customer Type row on the profile page shows a real chip. Idempotent.
 *   sudo -n -u www-data php deploy/ctype_demo.php <username>
 */
include __DIR__ . '/../config.php';

$u = $argv[1] ?? 'ncs';
$u = $conn->real_escape_string($u);

$t = $conn->query("SELECT id, name, color FROM customer_types WHERE name='Corporate' LIMIT 1")->fetch_assoc();
if (!$t) { echo "no Corporate type\n"; exit(1); }

$conn->query("UPDATE customers SET customer_type_id = " . (int)$t['id'] . " WHERE username = '$u'");
if ($conn->error) { echo "ERR " . $conn->error . "\n"; exit(1); }
echo "assigned '{$t['name']}' (#{$t['id']}, {$t['color']}) to {$u}\n";
