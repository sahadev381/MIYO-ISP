<?php
/**
 * Shared ticket-assignment model.
 *
 * The assignment columns are additive and nullable, so all existing ticket
 * writers (admin, customer portal, call center) keep working unchanged.
 *
 *   assigned_to  INT NULL        — admin currently responsible
 *   assigned_by  INT NULL        — admin who made the last assignment change
 *   assigned_at  DATETIME NULL   — when that change happened
 *
 * No foreign key is added: deleting an admin must never delete or block a
 * ticket. Assignment is validated in PHP before writing.
 */

function _ticket_schema_alter(mysqli $conn, string $sql): void
{
    if ($conn->query($sql)) return;
    /* A second request may have added the column/index first. */
    if (stripos((string)$conn->error, 'duplicate') !== false) return;
    error_log('ticket_assignment schema: ' . $conn->error . ' :: ' . $sql);
}

/** Idempotent, cheap self-healing schema check. Safe on every ticket request. */
function ticket_ensure_assignment_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $cols = [];
    $res = $conn->query('SHOW COLUMNS FROM tickets');
    if ($res) {
        while ($row = $res->fetch_assoc()) $cols[$row['Field']] = true;
    }

    if (!isset($cols['assigned_to'])) {
        _ticket_schema_alter($conn,
            'ALTER TABLE tickets ADD COLUMN assigned_to INT NULL DEFAULT NULL AFTER branch_id');
    }
    if (!isset($cols['assigned_by'])) {
        _ticket_schema_alter($conn,
            'ALTER TABLE tickets ADD COLUMN assigned_by INT NULL DEFAULT NULL AFTER assigned_to');
    }
    if (!isset($cols['assigned_at'])) {
        _ticket_schema_alter($conn,
            'ALTER TABLE tickets ADD COLUMN assigned_at DATETIME NULL DEFAULT NULL AFTER assigned_by');
    }

    $indexes = [];
    $ir = $conn->query('SHOW INDEX FROM tickets');
    if ($ir) {
        while ($row = $ir->fetch_assoc()) $indexes[$row['Key_name']] = true;
    }
    if (!isset($indexes['idx_tickets_assigned_to'])) {
        _ticket_schema_alter($conn,
            'ALTER TABLE tickets ADD INDEX idx_tickets_assigned_to (assigned_to)');
    }
}

function _ticket_is_superadmin(): bool
{
    if (function_exists('isSuperAdmin')) return isSuperAdmin();
    return (($_SESSION['role'] ?? '') === 'superadmin');
}

function _ticket_branch_clause(): string
{
    if (function_exists('branchWhere')) return branchWhere('');
    if (_ticket_is_superadmin()) return '1=1';
    return 'branch_id = ' . (int)($_SESSION['branch_id'] ?? 0);
}

/**
 * Admins that may be assigned to a ticket.
 *
 * Superadmins see every admin. A branch-scoped admin sees superadmins plus
 * admins from the ticket's branch, never another branch's staff.
 */
function ticket_assignable_admins(mysqli $conn, ?int $branchId = null): array
{
    ticket_ensure_assignment_schema($conn);

    $sql = "SELECT id, username, role, branch_id
              FROM admins
             WHERE username IS NOT NULL AND username <> ''";
    $types = '';
    $params = [];

    if (!_ticket_is_superadmin()) {
        $bid = $branchId ?? (int)($_SESSION['branch_id'] ?? 0);
        $sql .= " AND (branch_id = ? OR (branch_id IS NULL AND role = 'superadmin'))";
        $types .= 'i';
        $params[] = $bid;
    }
    $sql .= " ORDER BY FIELD(role,'superadmin','manager','support'), username ASC";

    $stmt = $conn->prepare($sql);
    if (!$stmt) return [];
    if ($params) $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($res && ($row = $res->fetch_assoc())) {
        $row['id'] = (int)$row['id'];
        $out[] = $row;
    }
    $stmt->close();
    return $out;
}

/** id => admin row for display, without branch filtering. */
function ticket_admin_map(mysqli $conn): array
{
    $out = [];
    $res = $conn->query('SELECT id, username, role, branch_id FROM admins');
    while ($res && ($row = $res->fetch_assoc())) {
        $out[(int)$row['id']] = $row;
    }
    return $out;
}

/**
 * Assign, reassign, or unassign a ticket.
 *
 * $advanceStatus is used by Take Ticket: an Open ticket becomes In Progress.
 * Explicit reassignment leaves the current status untouched.
 */
function ticket_assign(
    mysqli $conn,
    int $ticketId,
    ?int $assigneeId,
    int $actorId,
    bool $advanceStatus = false
): array {
    ticket_ensure_assignment_schema($conn);
    if ($ticketId <= 0 || $actorId <= 0) {
        return ['ok' => false, 'error' => 'Invalid ticket or actor.'];
    }

    if ($assigneeId !== null) {
        $chk = $conn->prepare('SELECT id FROM admins WHERE id = ? LIMIT 1');
        $chk->bind_param('i', $assigneeId);
        $chk->execute();
        $found = (bool)$chk->get_result()->fetch_assoc();
        $chk->close();
        if (!$found) return ['ok' => false, 'error' => 'Selected admin no longer exists.'];
    }

    /* Branch scoping is enforced here too, not just by the calling page. */
    $where = _ticket_branch_clause();
    $exists = $conn->prepare("SELECT id FROM tickets WHERE id = ? AND $where LIMIT 1");
    $exists->bind_param('i', $ticketId);
    $exists->execute();
    if (!$exists->get_result()->fetch_assoc()) {
        $exists->close();
        return ['ok' => false, 'error' => 'Ticket not found in your branch.'];
    }
    $exists->close();

    if ($assigneeId === null) {
        $stmt = $conn->prepare(
            "UPDATE tickets
                SET assigned_to = NULL, assigned_by = ?, assigned_at = NOW()
              WHERE id = ? AND $where"
        );
        $stmt->bind_param('ii', $actorId, $ticketId);
    } else {
        $statusSql = $advanceStatus
            ? ", status = CASE WHEN status = 'Open' THEN 'In Progress' ELSE status END"
            : '';
        $stmt = $conn->prepare(
            "UPDATE tickets
                SET assigned_to = ?, assigned_by = ?, assigned_at = NOW()$statusSql
              WHERE id = ? AND $where"
        );
        $stmt->bind_param('iii', $assigneeId, $actorId, $ticketId);
    }

    $ok = $stmt->execute();
    $error = $ok ? '' : (string)$stmt->error;
    $stmt->close();
    return $ok
        ? ['ok' => true, 'assigned_to' => $assigneeId]
        : ['ok' => false, 'error' => $error];
}

/** Claim a ticket for the current admin and move Open -> In Progress. */
function ticket_claim(mysqli $conn, int $ticketId, int $actorId): array
{
    return ticket_assign($conn, $ticketId, $actorId, $actorId, true);
}
