<?php
/*
 * fup_engine.php — manual "Run FUP Engine" trigger (from the FUP Status page).
 *
 * Uses the same period-aware engine as cron_fup.php, so a manual run applies
 * exactly what the cron would: current-period usage, correct tier speed, and a
 * session disconnect only when the speed actually changed.
 */

include __DIR__ . '/config.php';
include __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireEdit('fup');
require_once __DIR__ . '/includes/fup.php';

header('Content-Type: text/plain; charset=utf-8');

echo "Starting FUP Engine...\n";

$stats = fup_run($conn, function (string $m): void {
    echo $m . "\n";
}, true);

echo sprintf(
    "Checked: %d | Changed: %d | Disconnected: %d | Errors: %d\n",
    $stats['checked'], $stats['changed'], $stats['disconnected'], $stats['errors']
);
echo "FUP Engine Finished\n";
