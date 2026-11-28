<?php
/** id_range.php — show the id span of customers so a reversal can be reasoned about. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$r = $conn->query("SELECT MIN(id) mn, MAX(id) mx, COUNT(*) n FROM customers")->fetch_assoc();
printf("min=%s max=%s count=%s\n", $r['mn'], $r['mx'], $r['n']);
printf("span=%d  missing-in-range=%d\n", $r['mx'] - $r['mn'] + 1, ($r['mx'] - $r['mn'] + 1) - $r['n']);

echo "\nfirst 5 by id asc:\n";
$q = $conn->query("SELECT id, username FROM customers ORDER BY id ASC LIMIT 5");
while ($x = $q->fetch_assoc()) printf("  %5s  %s\n", $x['id'], $x['username']);

echo "\nfirst 5 by id desc:\n";
$q = $conn->query("SELECT id, username FROM customers ORDER BY id DESC LIMIT 5");
while ($x = $q->fetch_assoc()) printf("  %5s  %s\n", $x['id'], $x['username']);
