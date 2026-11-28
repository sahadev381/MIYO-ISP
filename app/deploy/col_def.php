<?php
/** deploy/col_def.php — print the DDL fragment for a given column. */
require '/var/www/html/isp-system/config.php';
$table = $argv[1] ?? 'customers';
$col   = $argv[2] ?? 'branch_id';
$r = $conn->query("SHOW COLUMNS FROM `$table` LIKE '" . $conn->real_escape_string($col) . "'");
if (!$r || !$r->num_rows) { echo "no such column\n"; exit(1); }
$x = $r->fetch_assoc();
foreach ($x as $k => $v) printf("  %-10s %s\n", $k, $v);
echo "\nsql_mode: ";
$m = $conn->query("SELECT @@sql_mode")->fetch_row()[0];
echo ($m ?: '(empty)') . "\n";
echo "nulls in $table.$col: ";
$n = $conn->query("SELECT COUNT(*) FROM `$table` WHERE `$col` IS NULL")->fetch_row()[0];
echo $n . "\n";
echo "zeros in $table.$col: ";
$n = $conn->query("SELECT COUNT(*) FROM `$table` WHERE `$col` = 0")->fetch_row()[0];
echo $n . "\n";
