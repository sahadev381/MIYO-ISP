<?php
/** deploy/restore_addr.php — one-off: put pnt_test.address back after the
 *  user_edit branch_id regression test overwrote it with EDIT-TEST-ADDR. */
require '/var/www/html/isp-system/config.php';
$st = $conn->prepare("UPDATE customers SET address = ? WHERE username = ? AND address = 'EDIT-TEST-ADDR'");
$val = 'Panauti';
$usr = 'pnt_test';
$st->bind_param('ss', $val, $usr);
$st->execute();
echo "rows updated: {$st->affected_rows}\n";
$q = $conn->prepare("SELECT username, branch_id, address FROM customers WHERE username = ?");
$q->bind_param('s', $usr);
$q->execute();
print_r($q->get_result()->fetch_assoc());
