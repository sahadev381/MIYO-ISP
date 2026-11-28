<?php
/*
 * fup_reset.php — manual FUP reset for one customer.
 *
 * The FUP engine computes usage from radacct for the current period, so zeroing
 * a cached counter was never enough. A manual reset works by stamping
 * user_usage.last_reset = NOW(): the effective window becomes
 * max(period_start, last_reset), so usage restarts from now *for this period
 * only* and expires automatically at the next period boundary.
 *
 * POST-only + CSRF + edit permission (was previously an unauthenticated GET).
 */

include __DIR__ . '/config.php';
include __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

csrf_verify();
requireEdit('fup');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['username'])) {
    header('Location: fup_status.php');
    exit;
}

$username = trim($_POST['username']);
$u        = $conn->real_escape_string($username);

/* Stamp the manual reset and clear the cached values. */
$conn->query("UPDATE user_usage SET usage_gb=0, current_speed=NULL, last_reset=NOW(), last_update=NOW() WHERE username='$u'");
$chk = $conn->query("SELECT 1 FROM user_usage WHERE username='$u' LIMIT 1");
if (!$chk || $chk->num_rows === 0) {
    $conn->query("INSERT INTO user_usage (username, usage_gb, current_speed, last_reset, last_update) VALUES ('$u', 0, NULL, NOW(), NOW())");
}

/* Restore the customer's base plan speed in RADIUS. */
$conn->query("
    UPDATE radreply r
    JOIN customers c ON r.username = c.username
    JOIN plans p     ON c.plan_id  = p.id
    SET r.value = p.speed
    WHERE r.username = '$u'
      AND r.attribute = 'Mikrotik-Rate-Limit'
");

header('Location: fup_status.php?reset=ok&u=' . urlencode($username));
exit;
