<?php
/*
 * cron_clear_stale_sessions.php
 * Scheduled every minute from /etc/cron.d/isp-system (as www-data).
 *
 * Purpose
 * -------
 * 1. Close duplicate open sessions for the same user (NAS reboot, hard
 *    disconnect, user reconnecting) so Simultaneous-Use / session tracking
 *    does not lock people out.
 * 2. Close genuinely abandoned sessions — a NAS that crashed stops sending
 *    accounting, so nothing ever sets acctstoptime and the user looks
 *    "online" forever.
 * 3. Repair sessions this script previously closed by mistake.
 *
 * Why the idle window is not a fixed 5 minutes
 * --------------------------------------------
 * A session is only "stale" once it has missed at least one expected interim
 * accounting packet. MikroTik defaults to `interim-update=10m`, so a perfectly
 * healthy session sends nothing for 10 minutes at a time. Closing after 5
 * minutes killed every live user: radacct got acctstoptime + 'Lost-Carrier'
 * while the NAS kept sending interims, and FreeRADIUS's interim-update query
 * does NOT reset acctstoptime — so the row stayed closed and the dashboard
 * reported 0 online even though the user was connected.
 *
 * We therefore size the window from the interim interval the NAS actually
 * reports (`radacct.acctinterval`, in seconds):
 *      window = 2.5 x interval, floored at 15 min, capped at 60 min
 * With the default 10-minute interval that is 25 minutes.
 */
require_once __DIR__ . '/config.php';

@mkdir(__DIR__ . '/logs', 0755, true);

$ts = date('Y-m-d H:i:s');

/* ── How often does this NAS send interim accounting? ─────────────────── */
$interim = 600;                                   /* MikroTik default: 10 min */
$r = $conn->query("
    SELECT MAX(acctinterval) AS i
      FROM radacct
     WHERE acctinterval > 0
       AND acctstarttime > NOW() - INTERVAL 7 DAY
");
if ($r && ($row = $r->fetch_assoc()) && (int)$row['i'] > 0) {
    $interim = (int)$row['i'];
}

$stale_seconds = (int)max(900, min(3600, ceil($interim * 2.5)));
$stale_minutes = (int)round($stale_seconds / 60);

$closed   = 0;
$reopened = 0;
$errors   = [];

/* ── Repair 0: reopen sessions we wrongly closed ───────────────────────
   Signature of the bug: we set acctstoptime, then a later interim update
   arrived (acctupdatetime > acctstoptime). A genuinely dead session never
   has an update newer than its stop time.
   NOTE: acctterminatecause is `varchar(32) NOT NULL DEFAULT ''` and sql_mode
   includes STRICT_TRANS_TABLES, so it must be reset to '' — never NULL.
   Limited to the last 2 days so the scan stays cheap.                    */
if ($conn->query("
    UPDATE radacct
       SET acctstoptime       = NULL,
           acctterminatecause = ''
     WHERE acctstoptime IS NOT NULL
       AND acctterminatecause = 'Lost-Carrier'
       AND acctupdatetime > acctstoptime
       AND acctstarttime > NOW() - INTERVAL 2 DAY
") === false) {
    $errors[] = 'reopen: ' . $conn->error;
} else {
    $reopened += $conn->affected_rows;
}

/* ── Fix 1: close older sessions when the same user has a newer one ──── */
if ($conn->query("
    UPDATE radacct r1
    INNER JOIN (
        SELECT username, MAX(radacctid) max_id
        FROM radacct
        WHERE acctstoptime IS NULL
        GROUP BY username
        HAVING COUNT(*) > 1
    ) r2 ON r1.username = r2.username
    SET r1.acctstoptime       = NOW(),
        r1.acctterminatecause = 'Session-Timeout',
        r1.acctsessiontime    = TIMESTAMPDIFF(SECOND, r1.acctstarttime, NOW())
    WHERE r1.acctstoptime IS NULL
      AND r1.radacctid != r2.max_id
") === false) {
    $errors[] = 'duplicates: ' . $conn->error;
} else {
    $closed += $conn->affected_rows;
}

/* ── Fix 2: close sessions that missed at least one interim packet ───── */
if ($conn->query("
    UPDATE radacct SET
        acctstoptime       = NOW(),
        acctterminatecause = 'Lost-Carrier',
        acctsessiontime    = TIMESTAMPDIFF(SECOND, acctstarttime, NOW())
    WHERE acctstoptime IS NULL
      AND (
          acctupdatetime < DATE_SUB(NOW(), INTERVAL $stale_seconds SECOND)
          OR (acctupdatetime IS NULL AND acctstarttime < DATE_SUB(NOW(), INTERVAL $stale_seconds SECOND))
      )
      AND acctstarttime < DATE_SUB(NOW(), INTERVAL $stale_seconds SECOND)
") === false) {
    $errors[] = 'stale: ' . $conn->error;
} else {
    $closed += $conn->affected_rows;
}

$log = "$ts — stale-session sweep (interim={$interim}s, window={$stale_minutes}m): "
     . "closed=$closed reopened=$reopened";
if ($errors) {
    $log .= ' ERRORS: ' . implode(' | ', $errors);
}
$log .= "\n";
file_put_contents(__DIR__ . '/logs/stale_sessions.log', $log, FILE_APPEND);
echo $log;

/* -----------------------------------------------------------------------
 * login_attempts housekeeping — Security::clearOldAttempts() exists but is
 * never called from anywhere, so failed-login rows piled up forever. The
 * lockout queries only ever look at the last few minutes; everything older
 * is dead weight. Purged at the top of each hour, bounded per run so the
 * table can never make one DELETE take minutes.
 * -------------------------------------------------------------------- */
if (date('i') === '00') {
    $conn->query("
        DELETE FROM login_attempts
         WHERE attempt_time < DATE_SUB(NOW(), INTERVAL 30 DAY)
         LIMIT 5000
    ");
}
