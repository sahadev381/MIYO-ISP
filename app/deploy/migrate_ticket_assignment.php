<?php
/**
 * migrate_ticket_assignment.php — add ticket ownership columns.
 *
 * Idempotent and safe to run repeatedly. The app also self-heals via
 * ticket_ensure_assignment_schema(), but running this once keeps web requests
 * free of DDL.
 *
 *   php deploy/migrate_ticket_assignment.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ticket_assignment.php';

ticket_ensure_assignment_schema($conn);

$cols = [];
$res = $conn->query('SHOW COLUMNS FROM tickets');
while ($res && ($row = $res->fetch_assoc())) $cols[] = $row['Field'];

$idx = [];
$ir = $conn->query("SHOW INDEX FROM tickets WHERE Key_name = 'idx_tickets_assigned_to'");
while ($ir && ($row = $ir->fetch_assoc())) $idx[] = $row['Key_name'];

$required = ['assigned_to', 'assigned_by', 'assigned_at'];
$missing  = array_values(array_diff($required, $cols));

echo 'tickets columns: ' . implode(', ', $cols) . PHP_EOL;
echo 'assignment index: ' . ($idx ? 'present' : 'MISSING') . PHP_EOL;
echo 'assignment columns: ' . ($missing ? 'MISSING ' . implode(', ', $missing) : 'all present') . PHP_EOL;

if ($missing || !$idx) {
    fwrite(STDERR, "Migration did not complete.\n");
    exit(1);
}
echo "migration OK\n";
