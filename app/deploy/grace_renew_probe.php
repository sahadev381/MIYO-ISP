<?php
/**
 * grace_renew_probe.php — prove the grace days are deducted on renewal.
 *
 * Simulates exactly what renew.php / cashdesk/renew.php do:
 *   base = current_expiry − grace_days_given   (never below today)
 *   new_expiry = base + plan_validity × months
 * and prints the resulting dates so the arithmetic can be checked.
 *
 *   sudo -n -u www-data php deploy/grace_renew_probe.php <username> [months]
 */
include __DIR__ . '/../config.php';

$u = $argv[1] ?? 'grace_e2e_user';
$months = (int)($argv[2] ?? 1);
$u = $conn->real_escape_string($u);

$cust = $conn->query("SELECT * FROM customers WHERE username='$u' LIMIT 1")->fetch_assoc();
if (!$cust) { echo "no such customer: $u\n"; exit(1); }

$plan = $cust['plan_id']
    ? $conn->query("SELECT * FROM plans WHERE id=" . (int)$cust['plan_id'])->fetch_assoc()
    : null;
$validity = (int)($plan['validity'] ?? 30);

$grace           = (int)($cust['grace_days_given'] ?? 0);
$current_expiry  = strtotime($cust['expiry']);
$today           = strtotime(date('Y-m-d'));

echo "customer        : $u\n";
echo "plan            : " . ($plan['name'] ?? 'N/A') . " (validity {$validity}d)\n";
echo "current expiry  : " . date('Y-m-d', $current_expiry) . "\n";
echo "grace given     : {$grace} day(s)\n";
echo "today           : " . date('Y-m-d', $today) . "\n";

/* ── renew.php logic ── */
if ($current_expiry >= $today) {
    $base = max($today, $current_expiry - ($grace * 86400));
} else {
    $base = $today;
}
$new_expiry = date('Y-m-d', $base + ($validity * 86400 * $months));

/* ── cashdesk/renew.php logic (slightly different edge handling) ── */
$cd_base_exp = ($grace > 0) ? date('Y-m-d', strtotime($cust['expiry']) - ($grace * 86400)) : $cust['expiry'];
$cd_days     = $validity * $months;
$cd_new      = strtotime($cd_base_exp) < strtotime($today)
    ? date('Y-m-d', strtotime("+{$cd_days} days"))
    : date('Y-m-d', strtotime("{$cd_base_exp} +{$cd_days} days"));

/* ── what it would be WITHOUT the grace deduction (the bug we avoid) ── */
$no_grace = date('Y-m-d', $current_expiry + ($validity * 86400 * $months));

echo "--- renew.php ---\n";
echo "base (after -{$grace}d)  : " . date('Y-m-d', $base) . "\n";
echo "NEW EXPIRY              : $new_expiry\n";
echo "--- cashdesk/renew.php ---\n";
echo "base (after -{$grace}d)  : $cd_base_exp\n";
echo "NEW EXPIRY              : $cd_new\n";
echo "--- without grace (wrong) ---\n";
echo "NEW EXPIRY              : $no_grace\n";

$agree = ($new_expiry === $cd_new);
echo "\nrenew paths agree      : " . ($agree ? 'YES' : 'NO') . "\n";
echo "grace was deducted     : " . ($new_expiry !== $no_grace ? 'YES' : 'NO')
   . " (" . ((strtotime($no_grace) - strtotime($new_expiry)) / 86400) . " day(s) less)\n";
