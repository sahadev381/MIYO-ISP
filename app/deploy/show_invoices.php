<?php
require_once __DIR__ . '/../config.php';
$u = $argv[1] ?? 'pnt_test';
$st = $conn->prepare("SELECT id, months, amount, final_amount, expiry_date, status, payment_method, admin, created_at
                      FROM invoices WHERE username = ? ORDER BY id DESC LIMIT 12");
$st->bind_param('s', $u); $st->execute();
$r = $st->get_result(); $st->close();
printf("%-5s %-7s %-9s %-12s %-8s %-12s %-10s %s\n", 'id','months','amount','final','expiry','status','admin','created');
while ($x = $r->fetch_assoc())
    printf("%-5s %-7s %-9s %-12s %-8s %-12s %-10s %s\n",
        $x['id'], $x['months'], $x['amount'], $x['final_amount'],
        $x['expiry_date'], $x['status'], (string)$x['admin'], $x['created_at']);

echo "\n-- recharge --\n";
$r2 = $conn->query("SELECT id, username, amount, months, created_at FROM recharge WHERE username='$u' ORDER BY id DESC LIMIT 12");
while ($x = $r2->fetch_assoc())
    printf("%-5s %-9s %-8s %s\n", $x['id'], $x['amount'], $x['months'], $x['created_at']);
