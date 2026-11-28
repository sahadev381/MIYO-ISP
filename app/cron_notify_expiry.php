<?php
/**
 * cron_notify_expiry.php — daily expiry reminders and expired notices.
 *
 * Run from cron (see /etc/cron.d/isp-system):
 *   15 9 * * * www-data php /var/www/html/isp-system/cron_notify_expiry.php
 *
 * Two jobs, both de-duplicated through notification_log's unique key, so running
 * this twice a day — or twice by accident — never double-sends:
 *
 *   expiry  → accounts expiring in exactly N days (N = Settings → Notifications)
 *   expired → accounts whose expiry has passed, once per expiry date
 *
 * Options: --dry-run  (report what would send, send nothing)
 *          --limit=N  (cap the number of customers per job, for a first run)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

include __DIR__ . '/config.php';
require_once __DIR__ . '/includes/notify.php';

$DRY   = in_array('--dry-run', $argv, true);
$LIMIT = 0;
foreach ($argv as $a) {
    if (preg_match('/^--limit=(\d+)$/', $a, $m)) $LIMIT = (int)$m[1];
}

$s = notify_settings(true);
if (($s['notify_enabled'] ?? '0') !== '1') {
    echo "notifications are switched off — nothing to do\n";
    exit(0);
}

$days   = max(1, (int)($s['notify_expiry_days'] ?? 3));
$target = date('Y-m-d', strtotime("+$days days"));

printf("notifications: expiry window = %d day(s) → %s%s\n",
    $days, $target, $DRY ? '   [DRY RUN]' : '');

$totalSent = 0; $totalFailed = 0; $totalSkipped = 0;

function notify_cron_report(string $label, array $res): void
{
    printf("  %-28s sent=%d failed=%d skipped=%d\n",
        $label, $res['sent'], $res['failed'], $res['skipped']);
    foreach ($res['results'] as $r) {
        if (!$r['ok'] && $r['detail'] !== 'already sent for this period') {
            printf("      %-6s %s\n", $r['channel'], $r['detail']);
        }
    }
}

/* ── 1. Expiry reminder ───────────────────────────────────────────────────── */
$sql = "
    SELECT c.id, c.username, c.full_name, c.phone, c.email, c.expiry, p.name AS plan_name
      FROM customers c
      LEFT JOIN plans p ON p.id = c.plan_id
     WHERE DATE(c.expiry) = '$target'
       AND c.status <> 'inactive'
     ORDER BY c.id
";
if ($LIMIT) $sql .= " LIMIT $LIMIT";

$res = $conn->query($sql);
echo "\nexpiry reminders ({$res->num_rows} candidate(s))\n";

while ($row = $res->fetch_assoc()) {
    $periodKey = 'exp-' . $days . 'd-' . $row['expiry'];

    if ($DRY) {
        printf("  would notify %-28s %s (%s)\n",
            $row['username'], $row['phone'] ?: 'no phone', $row['email'] ?: 'no email');
        continue;
    }

    $r = notify_event('expiry', $row, ['days' => $days, 'period_key' => $periodKey]);
    $totalSent    += $r['sent'];
    $totalFailed  += $r['failed'];
    $totalSkipped += $r['skipped'];
    if ($r['sent'] || $r['failed']) notify_cron_report($row['username'], $r);
}

/* ── 2. Expired notices ───────────────────────────────────────────────────── */
$sql2 = "
    SELECT c.id, c.username, c.full_name, c.phone, c.email, c.expiry, p.name AS plan_name
      FROM customers c
      LEFT JOIN plans p ON p.id = c.plan_id
     WHERE DATE(c.expiry) < CURDATE()
       AND c.status <> 'inactive'
       AND DATE(c.expiry) >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
     ORDER BY c.expiry DESC
";
if ($LIMIT) $sql2 .= " LIMIT $LIMIT";

$res2 = $conn->query($sql2);
echo "\nexpired notices, last 7 days ({$res2->num_rows} candidate(s))\n";

while ($row = $res2->fetch_assoc()) {
    $periodKey = 'expired-' . $row['expiry'];

    if ($DRY) {
        printf("  would notify %-28s %s\n", $row['username'], $row['phone'] ?: 'no phone');
        continue;
    }

    $r = notify_event('expired', $row, ['period_key' => $periodKey]);
    $totalSent    += $r['sent'];
    $totalFailed  += $r['failed'];
    $totalSkipped += $r['skipped'];
    if ($r['sent'] || $r['failed']) notify_cron_report($row['username'], $r);
}

printf("\nTOTAL sent=%d failed=%d skipped=%d%s\n",
    $totalSent, $totalFailed, $totalSkipped, $DRY ? '  (dry run — nothing sent)' : '');
