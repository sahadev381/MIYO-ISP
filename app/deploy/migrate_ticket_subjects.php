<?php
/**
 * migrate_ticket_subjects.php — install the managed ticket subject catalogue.
 *
 * Idempotent and safe to run repeatedly. The app also self-heals through
 * ticket_ensure_subject_schema(), but running this once from the CLI keeps
 * web requests free of DDL and installs the starter subjects up front.
 *
 *   php deploy/migrate_ticket_subjects.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ticket_subjects.php';

ticket_ensure_subject_schema($conn);

$tbl = $conn->query("SHOW TABLES LIKE 'ticket_subjects'");
$hasTable = $tbl && $tbl->num_rows > 0;

$cols = [];
$res = $conn->query('SHOW COLUMNS FROM tickets');
while ($res && ($row = $res->fetch_assoc())) $cols[] = $row['Field'];

$idx = [];
$ir = $conn->query("SHOW INDEX FROM tickets WHERE Key_name = 'idx_tickets_subject_id'");
while ($ir && ($row = $ir->fetch_assoc())) $idx[] = $row['Key_name'];

$subCols = [];
$scr = $conn->query('SHOW COLUMNS FROM ticket_subjects');
while ($scr && ($row = $scr->fetch_assoc())) $subCols[] = $row['Field'];

$uniq = [];
$uir = $conn->query("SHOW INDEX FROM ticket_subjects WHERE Key_name = 'uniq_tsub_scope_name'");
while ($uir && ($row = $uir->fetch_assoc())) $uniq[] = $row['Key_name'];

$seeded = $hasTable
    ? (int)$conn->query('SELECT COUNT(*) c FROM ticket_subjects')->fetch_assoc()['c']
    : 0;
$distinct = $hasTable
    ? (int)$conn->query('SELECT COUNT(DISTINCT COALESCE(branch_id,0), name) c FROM ticket_subjects')->fetch_assoc()['c']
    : 0;

echo 'ticket_subjects table: ' . ($hasTable ? 'present' : 'MISSING') . PHP_EOL;
echo 'starter subjects: ' . $seeded . PHP_EOL;
echo 'distinct scope/name rows: ' . $distinct . PHP_EOL;
echo 'scope_key column: ' . (in_array('scope_key', $subCols, true) ? 'present' : 'MISSING') . PHP_EOL;
echo 'unique scope/name index: ' . ($uniq ? 'present' : 'MISSING') . PHP_EOL;
echo 'tickets.subject_id: ' . (in_array('subject_id', $cols, true) ? 'present' : 'MISSING') . PHP_EOL;
echo 'subject index: ' . ($idx ? 'present' : 'MISSING') . PHP_EOL;

if (!$hasTable || !in_array('subject_id', $cols, true) || !$idx
    || !in_array('scope_key', $subCols, true) || !$uniq
    || $seeded === 0 || $seeded !== $distinct) {
    fwrite(STDERR, "Migration did not complete.\n");
    exit(1);
}
echo "migration OK\n";
