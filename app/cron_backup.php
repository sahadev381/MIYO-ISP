<?php
/*
 * cron_backup.php
 * Run DAILY (03:00): 0 3 * * * www-data php /var/www/html/isp-system/cron_backup.php
 *
 * Why this file exists
 * --------------------
 * backup_restore.php is a WEB page: it starts with csrf_verify() and
 * isSuperAdmin(). Running it from cron fails (no session, no CSRF token).
 * This script performs the same mysqldump job head-less, from the CLI only.
 *
 * Output: /var/www/html/isp-system/backups/backup_<db>_auto_<Ymd_His>.sql
 * Retention: auto backups older than RETENTION_DAYS are deleted.
 * Manual backups (created from the web UI) are NEVER touched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script is CLI-only.\n");
}

require_once __DIR__ . '/config.php';

define('RETENTION_DAYS', 14);
define('MIN_VALID_BYTES', 1024);

$backupDir = __DIR__ . '/backups';
$logDir    = __DIR__ . '/logs';
@mkdir($backupDir, 0755, true);
@mkdir($logDir, 0755, true);

function blog(string $msg): void
{
    $line = date('Y-m-d H:i:s') . ' — ' . $msg . "\n";
    @file_put_contents(__DIR__ . '/logs/cron_backup.log', $line, FILE_APPEND);
    echo $line;
}

/* ── Sanity: mysqldump available? ── */
$dumpBin = trim((string) shell_exec('command -v mysqldump 2>/dev/null'));
if ($dumpBin === '') {
    blog('ERROR: mysqldump not found in PATH');
    exit(1);
}

$filename = sprintf('backup_%s_auto_%s.sql', DB_NAME, date('Ymd_His'));
$filepath = $backupDir . '/' . $filename;

/* ── Credentials file (0600, outside the web root) ── */
$cnf = tempnam(sys_get_temp_dir(), 'my');
if ($cnf === false) {
    blog('ERROR: could not create temp credentials file');
    exit(1);
}
file_put_contents($cnf, "[client]\nhost=" . DB_HOST . "\nuser=" . DB_USER . "\npassword=" . DB_PASS . "\n");
chmod($cnf, 0600);

$cmd = $dumpBin
     . ' --defaults-file=' . escapeshellarg($cnf)
     . ' --single-transaction --quick --routines --triggers --events'
     . ' --default-character-set=utf8mb4'
     . ' ' . escapeshellarg(DB_NAME)
     . ' > ' . escapeshellarg($filepath)
     . ' 2>&1';

exec($cmd, $out, $code);
@unlink($cnf);

if ($code !== 0) {
    blog('ERROR: mysqldump exited ' . $code . ' — ' . implode(' | ', array_slice($out, 0, 5)));
    if (file_exists($filepath)) {
        @unlink($filepath);
    }
    exit(1);
}

clearstatcache(true, $filepath);
$size = file_exists($filepath) ? filesize($filepath) : 0;

if ($size < MIN_VALID_BYTES) {
    blog('ERROR: dump too small (' . $size . ' bytes) — discarded');
    if (file_exists($filepath)) {
        @unlink($filepath);
    }
    exit(1);
}

blog('OK: ' . $filename . ' (' . round($size / 1048576, 2) . ' MB)');

/* ── Retention: prune auto backups older than RETENTION_DAYS ── */
$cutoff  = time() - (RETENTION_DAYS * 86400);
$removed = 0;
foreach (glob($backupDir . '/backup_*_auto_*.sql') ?: [] as $f) {
    if (filemtime($f) < $cutoff) {
        if (@unlink($f)) {
            $removed++;
        }
    }
}
if ($removed > 0) {
    blog('Pruned ' . $removed . ' auto backup(s) older than ' . RETENTION_DAYS . ' days');
}

exit(0);
