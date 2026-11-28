<?php
/*
 * cron_mac_lock.php — auto MAC lock, scheduled every minute from
 * /etc/cron.d/isp-system (runs as www-data).
 *
 * For every live PPPoE session it binds the account to the MAC that is
 * actually connected. A customer whose radcheck Calling-Station-Id was never
 * written (legacy / imported mac_address) is re-bound to the first MAC seen,
 * so the lock becomes real. Verified locks are never overwritten.
 *
 * After an admin clicks "Unlock MAC" the account is re-armed: this cron
 * ignores the session(s) that were already online at unlock time and binds
 * to the FIRST new connection instead (see includes/mac_lock.php).
 *
 * Detail lines go to logs/mac_lock.log; a one-line summary goes to stdout
 * (which the crontab redirects into logs/cron_mac_lock.log).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("This script is CLI-only.\n"); }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/mac_lock.php';

$ts  = date('Y-m-d H:i:s');
$log = __DIR__ . '/logs/mac_lock.log';

/* Repeat violations are reported once a day per (user, mac) instead of every
   single minute, so one shared account cannot flood the log. */
$stateFile = __DIR__ . '/logs/.mac_lock_violations.json';
$VIOLATION_TTL = 86400;
$now = time();

$seen = [];
if (is_file($stateFile)) {
    $decoded = json_decode((string)@file_get_contents($stateFile), true);
    if (is_array($decoded)) $seen = $decoded;
}

$users = $conn->query("
    SELECT DISTINCT username
    FROM radacct
    WHERE acctstoptime IS NULL
      AND callingstationid IS NOT NULL
      AND callingstationid <> ''
");

if ($users === false) {
    $line = "$ts — MAC lock cron FAILED: " . $conn->error . "\n";
    echo $line;
    @file_put_contents($log, $line, FILE_APPEND);
    exit(1);
}

$counts  = [];
$detail  = [];
$checked = 0;
$errors  = 0;

while ($row = $users->fetch_assoc()) {
    $checked++;
    $username = $row['username'];

    try {
        $res = liveMacAutoLock($conn, $username);
    } catch (\Throwable $e) {
        $res = ['action' => 'error', 'message' => $e->getMessage()];
    }

    $action = $res['action'] ?? 'error';
    $counts[$action] = ($counts[$action] ?? 0) + 1;
    if ($action === 'error') $errors++;

    if ($action === 'violation') {
        $prev = $seen[$username] ?? null;
        if ($prev && ($prev['mac'] ?? '') === ($res['mac'] ?? '') && ($now - (int)($prev['ts'] ?? 0)) < $VIOLATION_TTL) {
            continue;   /* already reported recently */
        }
        $seen[$username] = ['mac' => $res['mac'] ?? '', 'ts' => $now];
    }

    if (in_array($action, ['locked_first', 'locked_recapture', 'mirrored', 'violation', 'error'], true)) {
        $detail[] = sprintf("%s  %-17s %-24s %s", $ts, $action, $username, $res['message'] ?? '');
    }
}

/* Drop violation memory older than a week so the file cannot grow forever. */
$seen = array_filter($seen, fn($v) => ($now - (int)($v['ts'] ?? 0)) < 604800);
@file_put_contents($stateFile, json_encode($seen), LOCK_EX);

$summaryParts = [];
foreach (['locked_first', 'locked_recapture', 'mirrored', 'kept', 'violation',
          'waiting_new_mac', 'no_session', 'not_armed', 'disabled',
          'no_customer', 'error'] as $k) {
    if (!empty($counts[$k])) $summaryParts[] = "$k={$counts[$k]}";
}

echo "$ts — MAC lock cron: checked=$checked " . implode(' ', $summaryParts) . " errors=$errors\n";

if ($detail) {
    @file_put_contents($log, implode("\n", $detail) . "\n", FILE_APPEND);
}

/* Keep the detail log from growing without bound (1 MB). */
if (is_file($log) && filesize($log) > 1048576) {
    @rename($log, $log . '.1');
}

exit($errors > 0 ? 1 : 0);
