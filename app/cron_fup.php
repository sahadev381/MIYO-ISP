<?php
/*
 * cron_fup.php — FUP Auto-Reset & Speed Enforcement
 *
 * Schedule it to run every 5 minutes, for example:
 *     php /var/www/html/isp-system/cron_fup.php >> /var/log/isp_fup.log 2>&1
 *
 * What it does each run, for every active customer on a FUP plan:
 *   1. Sums usage for the customer's CURRENT period (daily / weekly / monthly
 *      per the plan's fup_reset) straight from radacct.
 *   2. Picks the correct FUP tier speed for that usage.
 *   3. Writes the period usage back to user_usage (so the FUP page matches).
 *   4. Updates radreply + disconnects the live PPPoE session if the speed changed.
 *
 * "Auto-reset" is implicit: when a new day / week / month starts, the period
 * window moves forward, usage drops back to 0 and full speed is restored on the
 * next run — no destructive UPDATE required.
 */

require __DIR__ . '/config.php';
require_once __DIR__ . '/includes/fup.php';

$log = function (string $msg): void {
    echo "[" . date('Y-m-d H:i:s') . "] $msg\n";
};

$log("=== FUP Cron Start ===");

$stats = fup_run($conn, $log, true);

$log(sprintf(
    'checked=%d changed=%d disconnected=%d errors=%d',
    $stats['checked'], $stats['changed'], $stats['disconnected'], $stats['errors']
));
$log("=== FUP Cron Done ===");
