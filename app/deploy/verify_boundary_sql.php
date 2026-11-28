<?php
/**
 * deploy/verify_boundary_sql.php — execute the exact expiry queries used by the
 * pages touched in the boundary sweep, so a SQL error cannot hide behind a
 * passing `php -l`.
 */
require '/var/www/html/isp-system/config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$today = date('Y-m-d');

$checks = [
  'call_center/dashboard exp_7' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)",
  'call_center/dashboard exp_today' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry = CURDATE()",
  'call_center/dashboard expired_7' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND CURDATE()",
  'call_center/dashboard expired_all' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry <= CURDATE()",

  'call_center/expiry_followup expiring7' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)",
  'call_center/expiry_followup expiring30' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)",
  'call_center/expiry_followup expired7' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND CURDATE()",
  'call_center/expiry_followup expired30' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND CURDATE()",
  'call_center/expiry_followup expired_all' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry <= CURDATE()",

  'call_center/expiry_followup tab counts' =>
    "SELECT SUM(expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY))  c7,
            SUM(expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)) c30,
            SUM(expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY)  AND CURDATE()) e7,
            SUM(expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND CURDATE()) e30,
            SUM(expiry <= CURDATE()) eall
     FROM customers",

  'finance/collection expired' =>
    "SELECT COUNT(*) v FROM customers c WHERE c.expiry <= '$today' AND c.status='active'",

  'welcome active_users' =>
    "SELECT COUNT(*) c FROM customers WHERE status='active' AND (expiry IS NULL OR expiry > CURDATE())",
  'welcome expired_users' =>
    "SELECT COUNT(*) c FROM customers WHERE (expiry <= CURDATE() OR status='expired')",
  'welcome expiring_soon' =>
    "SELECT COUNT(*) c FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)",

  'report/export_expired_users' =>
    "SELECT u.username FROM customers u WHERE (u.expiry <= CURDATE() OR u.status='expired') LIMIT 1",

  'scripts/auto_disable_expired' =>
    "SELECT COUNT(*) v FROM customers WHERE expiry <= '$today' AND status='Active'",

  'users.php active filter' =>
    "SELECT COUNT(*) c FROM customers c WHERE (c.status='active' AND (c.expiry IS NULL OR c.expiry > CURDATE()))",
  'users.php expired filter' =>
    "SELECT COUNT(*) c FROM customers c WHERE (c.expiry <= CURDATE() OR c.status='expired')",

  'finance expired list (300 cap)' =>
    "SELECT COUNT(*) v FROM customers c WHERE c.expiry <= '$today' AND c.status <> 'inactive'",
  'finance expired_total' =>
    "SELECT COUNT(*) v FROM customers c WHERE c.expiry <= '$today' AND c.status <> 'inactive'",
  'finance overdue_total' =>
    "SELECT COALESCE(SUM(COALESCE(p.price_1m, p.price)), 0) v
     FROM customers c LEFT JOIN plans p ON c.plan_id = p.id
     WHERE c.expiry <= '$today' AND c.status <> 'inactive'",
  'finance expiring (month, excl. today)' =>
    "SELECT COUNT(*) v FROM customers c
     WHERE c.expiry > '$today' AND c.expiry <= LAST_DAY('$today')",
];

$fail = 0;
foreach ($checks as $label => $sql) {
    try {
        $r = $conn->query($sql);
        $row = $r->fetch_assoc();
        $vals = [];
        foreach ($row as $k => $v) $vals[] = "$k=" . ($v === null ? 'null' : $v);
        printf("  OK   %-42s %s\n", $label, implode(' ', $vals));
    } catch (\Throwable $e) {
        $fail++;
        printf("  FAIL %-42s %s\n", $label, $e->getMessage());
    }
}
echo "\n" . ($fail ? "$fail FAILURE(S)\n" : "all queries execute cleanly\n");
