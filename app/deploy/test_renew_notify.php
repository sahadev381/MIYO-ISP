<?php
/**
 * test_renew_notify.php — prove the renewal receipt actually leaves the server.
 *
 *   php deploy/test_renew_notify.php <username> [amount] [months]
 *
 * Calls notify_event('renew', …) exactly the way renew.php does, prints the
 * per-channel result, then shows the notification_log rows it created.
 * Read-only apart from the notification_log insert that a real send performs.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/notify.php';

$user   = $argv[1] ?? 'pnt_test';
$amount = $argv[2] ?? '1380';
$months = (int)($argv[3] ?? 1);

$st = $conn->prepare("SELECT c.*, p.name AS plan_name
                      FROM customers c LEFT JOIN plans p ON p.id = c.plan_id
                      WHERE c.username = ? LIMIT 1");
$st->bind_param('s', $user);
$st->execute();
$cust = $st->get_result()->fetch_assoc();
$st->close();
if (!$cust) { fwrite(STDERR, "no such customer: $user\n"); exit(1); }

printf("customer  : %s (%s)\n", $cust['username'], $cust['full_name']);
printf("email     : %s\n", $cust['email'] ?: '(none)');
printf("plan      : %s\n", $cust['plan_name'] ?: '(none)');
printf("expiry    : %s\n", $cust['expiry']);
echo "notify_ev_renew_on = " . (notify_settings()['notify_ev_renew_on'] ?? '?') . "\n";
echo "notify_ev_renew_ch = " . (notify_settings()['notify_ev_renew_ch'] ?? '?') . "\n\n";

$t0  = microtime(true);
$res = notify_event('renew', $cust, [
    'amount'     => number_format((float)$amount, 0),
    'months'     => $months,
    'invoice_id' => 0,
    'period_key' => 'selftest-' . date('YmdHis'),   // unique → never deduped away
]);
$dur = microtime(true) - $t0;

echo "=== notify_event('renew') — " . number_format($dur, 2) . "s ===\n";
echo "sent={$res['sent']} failed={$res['failed']} skipped={$res['skipped']}\n";
foreach ($res['results'] as $r) {
    printf("  [%s] %-6s %s\n", !empty($r['ok']) ? 'OK  ' : 'FAIL', $r['channel'] ?: '-', $r['detail']);
}

echo "\n=== notification_log (latest 5) ===\n";
$r = $conn->query("SELECT id, event, channel, recipient, status, LEFT(COALESCE(detail,''),90) det, created_at
                   FROM notification_log ORDER BY id DESC LIMIT 5");
while ($x = $r->fetch_assoc()) {
    printf("  #%s %-7s %-6s %-28s %-7s %s\n     %s\n",
        $x['id'], $x['event'], $x['channel'], substr((string)$x['recipient'], 0, 28),
        $x['status'], $x['created_at'], $x['det']);
}

echo "\n=== VERDICT ===\n";
if ($res['sent'] > 0 && $res['failed'] === 0) echo "  PASS — receipt queued and delivered to the mail server\n";
elseif ($res['skipped'] > 0)                  echo "  SKIPPED — see the detail above\n";
else                                          echo "  FAIL — see the detail above\n";
