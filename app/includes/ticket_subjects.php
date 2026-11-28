<?php
/**
 * Ticket subject catalogue — shared model.
 *
 * A ticket subject is a managed catalogue row, not free text typed into every
 * ticket. `tickets.subject` keeps the chosen NAME as a denormalised snapshot
 * (so renaming or deleting a subject never rewrites history), while the
 * additive nullable `tickets.subject_id` links new tickets to the catalogue
 * for filtering and usage counts.
 *
 *   ticket_subjects
 *     id, name, description, default_priority, is_active,
 *     sort_order, branch_id NULL, created_at
 *
 * `branch_id IS NULL` means a global subject shown to every branch. A
 * superadmin sees and manages everything; a branch admin sees global rows
 * (read-only) plus its own branch rows (manageable).
 *
 * No foreign key is added: deleting a subject must never delete or block a
 * ticket. The management page refuses to delete a subject that is in use.
 *
 * The schema is additive and self-healing, so every existing ticket writer
 * (customer portal, call center, direct SQL) keeps working unchanged.
 */

function ticket_subject_priorities(): array
{
    return ['Low', 'Medium', 'High'];
}

/** Subjects installed the first time the table is created. */
function ticket_subject_defaults(): array
{
    return [
        ['No Internet / Connection Down', 'Customer cannot browse at all',                 'High',   10],
        ['Slow Speed / FUP Throttling',  'Speed is below plan or FUP has been reached',   'Medium', 20],
        ['Intermittent Disconnection',   'Connection drops repeatedly',                   'Medium', 30],
        ['ONU / Router Light Issue',     'LOS, PON or red light on the customer device',  'High',   40],
        ['Billing / Payment Question',   'Invoice, payment or balance question',          'Low',    50],
        ['Plan Change / Upgrade',        'Customer wants a different package',            'Low',    60],
        ['New Connection / Installation','New installation or relocation request',        'Medium', 70],
        ['Password / Account Access',    'PPPoE password or portal access problem',       'Low',    80],
        ['Other Issue',                  'Anything not covered by the list above',        'Medium', 90],
    ];
}

function _ticket_subject_alter(mysqli $conn, string $sql): void
{
    if ($conn->query($sql)) return;
    /* A concurrent request may have created the column/index first. */
    if (stripos((string)$conn->error, 'duplicate') !== false) return;
    error_log('ticket_subject schema: ' . $conn->error . ' :: ' . $sql);
}

/** Insert the starter catalogue once, protected against concurrent first requests. */
function ticket_subject_seed(mysqli $conn): int
{
    $lr = $conn->query("SELECT GET_LOCK('isp_ticket_subject_seed', 10) AS l");
    if (!$lr || (int)($lr->fetch_assoc()['l'] ?? 0) !== 1) return 0;

    try {
        $r = $conn->query('SELECT COUNT(*) c FROM ticket_subjects');
        if ($r && (int)($r->fetch_assoc()['c'] ?? 0) > 0) return 0;

        $stmt = $conn->prepare(
            "INSERT INTO ticket_subjects
                (name, description, default_priority, is_active, sort_order, branch_id)
             VALUES (?, ?, ?, 1, ?, NULL)"
        );
        if (!$stmt) return 0;
        $n = 0;
        foreach (ticket_subject_defaults() as $d) {
            $name = $d[0];
            $desc = $d[1];
            $prio = $d[2];
            $ord  = (int)$d[3];
            $stmt->bind_param('sssi', $name, $desc, $prio, $ord);
            if ($stmt->execute()) $n++;
        }
        $stmt->close();
        return $n;
    } finally {
        $conn->query("SELECT RELEASE_LOCK('isp_ticket_subject_seed')");
    }
}

/** Idempotent, cheap self-healing schema check. Safe on every ticket request. */
function ticket_ensure_subject_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $tr = $conn->query("SHOW TABLES LIKE 'ticket_subjects'");
    if (!$tr || $tr->num_rows === 0) {
        $conn->query(
            "CREATE TABLE IF NOT EXISTS ticket_subjects (
                id               INT NOT NULL AUTO_INCREMENT,
                name             VARCHAR(120) NOT NULL,
                description      VARCHAR(255) NULL DEFAULT NULL,
                default_priority ENUM('Low','Medium','High') NOT NULL DEFAULT 'Medium',
                is_active        TINYINT(1) NOT NULL DEFAULT 1,
                sort_order       INT NOT NULL DEFAULT 0,
                branch_id        INT NULL DEFAULT NULL,
                scope_key        INT GENERATED ALWAYS AS (COALESCE(branch_id, 0)) STORED,
                created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_tsub_scope_name (scope_key, name),
                KEY idx_tsub_scope (branch_id, is_active, sort_order),
                KEY idx_tsub_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }

    /* Existing deployments: add the generated scope key and uniqueness guard.
       The generated column maps global rows to 0 so a UNIQUE index can also
       protect NULL branch_id rows (MySQL otherwise allows many NULLs). */
    $subCols = [];
    $scr = $conn->query('SHOW COLUMNS FROM ticket_subjects');
    while ($scr && ($row = $scr->fetch_assoc())) $subCols[$row['Field']] = true;
    if (!isset($subCols['scope_key'])) {
        _ticket_subject_alter($conn,
            'ALTER TABLE ticket_subjects ADD COLUMN scope_key INT GENERATED ALWAYS AS (COALESCE(branch_id, 0)) STORED');
    }

    $subIdx = [];
    $sir = $conn->query('SHOW INDEX FROM ticket_subjects');
    while ($sir && ($row = $sir->fetch_assoc())) $subIdx[$row['Key_name']] = true;
    if (!isset($subIdx['uniq_tsub_scope_name'])) {
        _ticket_subject_alter($conn,
            'ALTER TABLE ticket_subjects ADD UNIQUE KEY uniq_tsub_scope_name (scope_key, name)');
    }

    /* Idempotent: seed an existing-but-empty table too. */
    ticket_subject_seed($conn);

    $cols = [];
    $cr = $conn->query('SHOW COLUMNS FROM tickets');
    while ($cr && ($row = $cr->fetch_assoc())) $cols[$row['Field']] = true;
    if (!isset($cols['subject_id'])) {
        _ticket_subject_alter($conn,
            'ALTER TABLE tickets ADD COLUMN subject_id INT NULL DEFAULT NULL AFTER branch_id');
    }

    $idx = [];
    $ir = $conn->query('SHOW INDEX FROM tickets');
    while ($ir && ($row = $ir->fetch_assoc())) $idx[$row['Key_name']] = true;
    if (!isset($idx['idx_tickets_subject_id'])) {
        _ticket_subject_alter($conn,
            'ALTER TABLE tickets ADD INDEX idx_tickets_subject_id (subject_id)');
    }
}

function ticket_subject_is_superadmin(): bool
{
    if (function_exists('isSuperAdmin')) return isSuperAdmin();
    return (($_SESSION['role'] ?? '') === 'superadmin');
}

/** SQL predicate limiting catalogue rows to what this admin may see. */
function ticket_subject_visible_sql(string $alias = 's'): string
{
    if (ticket_subject_is_superadmin()) return '1=1';
    $bid = (int)($_SESSION['branch_id'] ?? 0);
    $col = $alias !== '' ? $alias . '.branch_id' : 'branch_id';
    if ($bid <= 0) return "$col IS NULL";
    return "($col IS NULL OR $col = $bid)";
}

/** Usage counts must never expose ticket totals from other branches. */
function ticket_subject_usage_scope_sql(): string
{
    if (ticket_subject_is_superadmin()) return '';
    $bid = (int)($_SESSION['branch_id'] ?? 0);
    return $bid > 0 ? ' AND t.branch_id = ' . $bid : ' AND 1=0';
}

/**
 * All subjects visible to this admin, with a live ticket usage count.
 * Ordered active-first, then by sort_order, then name.
 */
function ticket_subjects_all(mysqli $conn, bool $activeOnly = false): array
{
    ticket_ensure_subject_schema($conn);
    $vis = ticket_subject_visible_sql('s');
    $act = $activeOnly ? ' AND s.is_active = 1' : '';
    $usageScope = ticket_subject_usage_scope_sql();

    $r = $conn->query(
        "SELECT s.*, b.name AS branch_name,
                (SELECT COUNT(*) FROM tickets t WHERE t.subject_id = s.id$usageScope) AS ticket_count
           FROM ticket_subjects s
           LEFT JOIN branches b ON b.id = s.branch_id
          WHERE $vis $act
          ORDER BY s.is_active DESC, s.sort_order ASC, s.name ASC"
    );

    $out = [];
    while ($r && ($row = $r->fetch_assoc())) {
        $row['id']          = (int)$row['id'];
        $row['is_active']   = (int)$row['is_active'];
        $row['sort_order']  = (int)$row['sort_order'];
        $row['ticket_count']= (int)$row['ticket_count'];
        $row['branch_id']   = $row['branch_id'] === null ? null : (int)$row['branch_id'];
        $row['is_global']   = $row['branch_id'] === null;
        $out[] = $row;
    }
    return $out;
}

/** One visible subject by id, used to validate a submitted picker value. */
function ticket_subject_find(mysqli $conn, int $id, bool $activeOnly = true): ?array
{
    ticket_ensure_subject_schema($conn);
    if ($id <= 0) return null;

    $vis = ticket_subject_visible_sql('s');
    $act = $activeOnly ? ' AND s.is_active = 1' : '';
    $stmt = $conn->prepare("SELECT s.* FROM ticket_subjects s WHERE s.id = ? AND $vis $act LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if (!$row) return null;

    $row['id']         = (int)$row['id'];
    $row['branch_id']  = $row['branch_id'] === null ? null : (int)$row['branch_id'];
    $row['is_active']  = (int)$row['is_active'];
    $row['is_global']  = $row['branch_id'] === null;
    return $row;
}

/** Global subjects are superadmin-only; branch rows belong to their branch. */
function ticket_subject_can_manage(array $row): bool
{
    if (ticket_subject_is_superadmin()) return true;
    $bid = (int)($_SESSION['branch_id'] ?? 0);
    return $bid > 0
        && isset($row['branch_id'])
        && $row['branch_id'] !== null
        && (int)$row['branch_id'] === $bid;
}

/** Branch dropdown for the management modal. */
function ticket_subject_branch_choices(mysqli $conn): array
{
    $out = [];
    $r = $conn->query('SELECT id, name FROM branches ORDER BY name ASC');
    while ($r && ($row = $r->fetch_assoc())) {
        $out[] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
    }
    return $out;
}
