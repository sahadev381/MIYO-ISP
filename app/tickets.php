<?php
/**
 * tickets.php — support queue with admin assignment.
 *
 * Rebuilt around the shared design tokens. State changes are POST + CSRF and
 * gated by the 5-verb permission model; the old GET ?delete= link is gone.
 */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/ticket_assignment.php';
require_once __DIR__ . '/includes/ticket_subjects.php';
require_once __DIR__ . '/includes/ticket_ui.php';

requireView('tickets');
ticket_ensure_assignment_schema($conn);
ticket_ensure_subject_schema($conn);
csrf_verify();

$page_title = 'Support Tickets';
$active     = 'tickets';

$me = (int)($_SESSION['user_id'] ?? 0);
$bw = branchWhere('t');
$bw_plain = branchWhere('');

/* Keep the current filters when a POST action redirects back. */
$get = $_GET;
unset($get['ok'], $get['err']);
$redirectBase = 'tickets.php' . ($get ? '?' . http_build_query($get) : '');
$redirectSep  = $get ? '&' : '?';

/* ── POST actions, all before any output ─────────────────────────────── */
if (isset($_POST['assign_ticket'])) {
    requireEdit('tickets');
    $id = (int)($_POST['ticket_id'] ?? 0);
    $raw = (string)($_POST['assigned_to'] ?? '');
    $assignee = ($raw === 'me') ? $me : (ctype_digit($raw) && (int)$raw > 0 ? (int)$raw : null);
    $state = ticket_assign($conn, $id, $assignee, $me, false);
    header('Location: ' . $redirectBase . $redirectSep
        . ($state['ok'] ? 'ok=assigned' : 'err=' . urlencode($state['error'] ?? 'assignment_failed')));
    exit;
}

if (isset($_POST['claim_ticket'])) {
    requireEdit('tickets');
    $id = (int)($_POST['ticket_id'] ?? 0);
    $state = ticket_claim($conn, $id, $me);
    header('Location: ' . $redirectBase . $redirectSep
        . ($state['ok'] ? 'ok=claimed' : 'err=' . urlencode($state['error'] ?? 'claim_failed')));
    exit;
}

if (isset($_POST['delete_ticket'])) {
    requireDelete('tickets');
    $id = (int)($_POST['ticket_id'] ?? 0);
    $chk = $conn->prepare("SELECT id FROM tickets WHERE id = ? AND $bw_plain LIMIT 1");
    $chk->bind_param('i', $id);
    $chk->execute();
    $found = (bool)$chk->get_result()->fetch_assoc();
    $chk->close();

    if ($found) {
        $conn->begin_transaction();
        $r1 = $conn->prepare('DELETE FROM ticket_replies WHERE ticket_id = ?');
        $r1->bind_param('i', $id);
        $r1->execute();
        $r1->close();
        $r2 = $conn->prepare("DELETE FROM tickets WHERE id = ? AND $bw_plain");
        $r2->bind_param('i', $id);
        $r2->execute();
        $r2->close();
        $conn->commit();
        header('Location: ' . $redirectBase . $redirectSep . 'ok=deleted');
    } else {
        header('Location: ' . $redirectBase . $redirectSep . 'err=' . urlencode('Ticket not found in your branch.'));
    }
    exit;
}

/* ── Filters ─────────────────────────────────────────────────────────── */
$statuses   = ['Open', 'In Progress', 'Closed'];
$priorities = ['Low', 'Medium', 'High'];

$statusFilter   = (string)($_GET['status'] ?? '');
$priorityFilter = (string)($_GET['priority'] ?? '');
$assigneeFilter = (string)($_GET['assignee'] ?? '');
$subjectFilter  = (string)($_GET['subject'] ?? '');
$q              = trim((string)($_GET['q'] ?? ''));

if (!in_array($statusFilter, $statuses, true)) $statusFilter = '';
if (!in_array($priorityFilter, $priorities, true)) $priorityFilter = '';
if (!ctype_digit($subjectFilter) || (int)$subjectFilter <= 0) $subjectFilter = '';

$where = $bw;
if ($statusFilter !== '')   $where .= " AND t.status = '" . $conn->real_escape_string($statusFilter) . "'";
if ($priorityFilter !== '') $where .= " AND t.priority = '" . $conn->real_escape_string($priorityFilter) . "'";
if ($assigneeFilter === 'me') {
    $where .= " AND t.assigned_to = $me";
} elseif ($assigneeFilter === 'unassigned') {
    $where .= ' AND t.assigned_to IS NULL';
} elseif (ctype_digit($assigneeFilter) && (int)$assigneeFilter > 0) {
    $where .= ' AND t.assigned_to = ' . (int)$assigneeFilter;
} else {
    $assigneeFilter = '';
}
if ($subjectFilter !== '') {
    $where .= ' AND t.subject_id = ' . (int)$subjectFilter;
}
if ($q !== '') {
    $like = '%' . $conn->real_escape_string($q) . '%';
    $where .= " AND (c.username LIKE '$like' OR c.full_name LIKE '$like'"
            . " OR t.subject LIKE '$like' OR CAST(t.id AS CHAR) LIKE '$like')";
}

$adminMap        = ticket_admin_map($conn);
$assignableAdmins = ticket_assignable_admins($conn, null);
$filterSubjects  = ticket_subjects_all($conn, false);

/* ── Stats (entire visible branch scope, independent of filters) ─────── */
$stat = function (string $extra = '') use ($conn, $bw): int {
    return (int)($conn->query("SELECT COUNT(*) c FROM tickets t WHERE $bw $extra")
        ->fetch_assoc()['c'] ?? 0);
};
$stats = [
    'total'      => $stat(),
    'open'       => $stat("AND t.status = 'Open'"),
    'progress'   => $stat("AND t.status = 'In Progress'"),
    'unassigned' => $stat('AND t.assigned_to IS NULL'),
    'mine'       => $stat("AND t.assigned_to = $me"),
    'high'       => $stat("AND t.status <> 'Closed' AND t.priority = 'High'"),
];

$ticketRows = [];
$res = $conn->query("
    SELECT t.*, c.username, c.full_name, c.phone
      FROM tickets t
      LEFT JOIN customers c ON c.id = t.customer_id
     WHERE $where
     ORDER BY CASE t.status WHEN 'Open' THEN 0 WHEN 'In Progress' THEN 1 ELSE 2 END,
              CASE t.priority WHEN 'High' THEN 0 WHEN 'Medium' THEN 1 ELSE 2 END,
              t.created_at DESC
");
while ($res && ($row = $res->fetch_assoc())) $ticketRows[] = $row;

$okMessages = [
    'assigned' => 'Ticket assignment updated.',
    'claimed'  => 'Ticket claimed for you and moved to In Progress.',
    'deleted'  => 'Ticket deleted.',
];
$flash = '';
$flashType = 'ok';
if (isset($_GET['ok']) && isset($okMessages[$_GET['ok']])) {
    $flash = $okMessages[$_GET['ok']];
} elseif (isset($_GET['err']) && trim((string)$_GET['err']) !== '') {
    $flash = 'Could not complete the action: ' . trim((string)$_GET['err']);
    $flashType = 'err';
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
ticket_ui_css();
?>

<div class="main" role="main">
<div class="table-box ts-wrap">

    <div class="ts-head">
        <div>
            <h2 class="ts-title"><i class="fa fa-headset" style="color:var(--ds-brand);"></i> Support Tickets</h2>
            <p class="ts-sub">Assign an admin, claim an unowned ticket, and work the queue without losing customer context.</p>
        </div>
        <div class="ts-actions">
            <a href="ticket_dashboard.php" class="ts-btn"><i class="fa fa-gauge-high"></i> Dashboard</a>
            <?php if (canAdd('tickets')): ?>
            <a href="ticket_new.php" class="ts-btn ts-btn--primary"><i class="fa fa-plus"></i> Add Ticket</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash !== ''): ?>
    <div class="ts-flash ts-flash--<?= $flashType ?>">
        <i class="fa <?= $flashType === 'ok' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
        <?= ticket_h($flash) ?>
    </div>
    <?php endif; ?>

    <div class="ts-stats">
        <div class="ts-stat">
            <div class="ts-stat-ic" style="background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);"><i class="fa fa-ticket"></i></div>
            <div><div class="ts-stat-val"><?= number_format($stats['total']) ?></div><div class="ts-stat-lbl">Total tickets</div></div>
        </div>
        <div class="ts-stat">
            <div class="ts-stat-ic" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-envelope-open"></i></div>
            <div><div class="ts-stat-val"><?= number_format($stats['open']) ?></div><div class="ts-stat-lbl">Open</div></div>
        </div>
        <div class="ts-stat">
            <div class="ts-stat-ic" style="background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);"><i class="fa fa-spinner"></i></div>
            <div><div class="ts-stat-val"><?= number_format($stats['progress']) ?></div><div class="ts-stat-lbl">In progress</div></div>
        </div>
        <div class="ts-stat">
            <div class="ts-stat-ic" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--text-muted);"><i class="fa fa-user-slash"></i></div>
            <div><div class="ts-stat-val"><?= number_format($stats['unassigned']) ?></div><div class="ts-stat-lbl">Unassigned</div></div>
        </div>
        <div class="ts-stat">
            <div class="ts-stat-ic" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-user-check"></i></div>
            <div><div class="ts-stat-val"><?= number_format($stats['mine']) ?></div><div class="ts-stat-lbl">Assigned to me</div></div>
        </div>
        <div class="ts-stat">
            <div class="ts-stat-ic" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-bolt"></i></div>
            <div><div class="ts-stat-val"><?= number_format($stats['high']) ?></div><div class="ts-stat-lbl">High priority</div></div>
        </div>
    </div>

    <div class="ts-card">
        <form method="get" class="ts-toolbar" id="tsFilterForm">
            <div class="ts-search-wrap">
                <i class="fa fa-magnifying-glass"></i>
                <input type="search" name="q" class="ts-input" placeholder="Search ID, customer or subject..."
                       value="<?= ticket_h($q) ?>" aria-label="Search tickets">
            </div>

            <select name="status" class="ts-select" onchange="this.form.submit()" aria-label="Filter by status">
                <option value="">All statuses</option>
                <?php foreach ($statuses as $s): ?>
                <option value="<?= ticket_h($s) ?>" <?= $statusFilter === $s ? 'selected' : '' ?>><?= ticket_h($s) ?></option>
                <?php endforeach; ?>
            </select>

            <select name="priority" class="ts-select" onchange="this.form.submit()" aria-label="Filter by priority">
                <option value="">All priorities</option>
                <?php foreach ($priorities as $p): ?>
                <option value="<?= ticket_h($p) ?>" <?= $priorityFilter === $p ? 'selected' : '' ?>><?= ticket_h($p) ?></option>
                <?php endforeach; ?>
            </select>

            <select name="subject" class="ts-select" onchange="this.form.submit()" aria-label="Filter by subject">
                <option value="">All subjects</option>
                <?php foreach ($filterSubjects as $s): ?>
                <option value="<?= (int)$s['id'] ?>" <?= $subjectFilter === (string)$s['id'] ? 'selected' : '' ?>>
                    <?= ticket_h($s['name']) ?><?= $s['is_active'] ? '' : ' (disabled)' ?>
                </option>
                <?php endforeach; ?>
            </select>

            <select name="assignee" class="ts-select" onchange="this.form.submit()" aria-label="Filter by assignee">
                <option value="">All assignees</option>
                <option value="unassigned" <?= $assigneeFilter === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
                <option value="me" <?= $assigneeFilter === 'me' ? 'selected' : '' ?>>Assigned to me</option>
                <?php foreach ($assignableAdmins as $a): ?>
                <option value="<?= (int)$a['id'] ?>" <?= $assigneeFilter === (string)$a['id'] ? 'selected' : '' ?>>
                    <?= ticket_h($a['username']) ?><?= (int)$a['id'] === $me ? ' (me)' : '' ?>
                </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="ts-btn ts-btn--sm"><i class="fa fa-filter"></i> Apply</button>
            <?php if ($q !== '' || $statusFilter !== '' || $priorityFilter !== '' || $assigneeFilter !== '' || $subjectFilter !== ''): ?>
            <a href="tickets.php" class="ts-btn ts-btn--sm ts-btn--ghost">Reset</a>
            <?php endif; ?>
            <span class="ts-filter-note"><?= count($ticketRows) ?> shown</span>
        </form>

        <div class="ts-table-scroll">
        <table class="ts-table" id="tsTicketTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Customer</th>
                    <th>Subject</th>
                    <th>Status</th>
                    <th>Priority</th>
                    <th>Assigned To</th>
                    <th>Created</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$ticketRows): ?>
                <tr><td colspan="8"><div class="ts-empty"><i class="fa fa-inbox"></i>No tickets match these filters.</div></td></tr>
            <?php else: ?>
                <?php foreach ($ticketRows as $t):
                    $meta = ticket_assignment_meta($t['assigned_to'] ?? null, $adminMap, $me);
                    $sid = (int)$t['id'];
                ?>
                <tr>
                    <td><span class="ts-id">#<?= $sid ?></span></td>
                    <td>
                        <div class="ts-customer">
                            <?php if (!empty($t['username'])): ?>
                            <a href="user_view.php?user=<?= urlencode($t['username']) ?>" class="ts-subject-link">
                                <?= ticket_h($t['full_name'] ?: $t['username']) ?>
                            </a>
                            <small><?= ticket_h($t['username']) ?></small>
                            <?php else: ?>
                            <span>Customer #<?= (int)$t['customer_id'] ?></span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td>
                        <a class="ts-subject ts-subject-link" href="ticket_view.php?id=<?= $sid ?>"
                           title="<?= ticket_h($t['subject']) ?>"><?= ticket_h($t['subject']) ?></a>
                    </td>
                    <td><span class="ts-pill <?= ticket_status_class((string)$t['status']) ?>"><?= ticket_h($t['status']) ?></span></td>
                    <td><span class="ts-pill <?= ticket_priority_class((string)$t['priority']) ?>"><?= ticket_h($t['priority']) ?></span></td>
                    <td>
                        <div class="ts-assignee <?= ticket_h($meta['class']) ?>">
                            <span class="ts-avatar ts-avatar--sm"><?= ticket_h($meta['initials']) ?></span>
                            <span class="ts-assignee-name"><?= ticket_h($meta['label']) ?></span>
                        </div>
                        <?php if (canEdit('tickets')): ?>
                        <form method="post" class="ts-inline-form" style="margin-top:7px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="ticket_id" value="<?= $sid ?>">
                            <input type="hidden" name="assign_ticket" value="1">
                            <select name="assigned_to" class="ts-select ts-assign-select"
                                    aria-label="Assign ticket <?= $sid ?>" onchange="this.form.requestSubmit()">
                                <option value="">Unassigned</option>
                                <?php foreach ($assignableAdmins as $a): ?>
                                <option value="<?= (int)$a['id'] ?>" <?= (int)($t['assigned_to'] ?? 0) === (int)$a['id'] ? 'selected' : '' ?>>
                                    <?= ticket_h($a['username']) ?><?= (int)$a['id'] === $me ? ' (me)' : '' ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <noscript><button type="submit" class="ts-btn ts-btn--sm">Save</button></noscript>
                        </form>
                        <?php endif; ?>
                    </td>
                    <td><span class="ts-date"><?= date('M d, Y', strtotime((string)$t['created_at'])) ?></span></td>
                    <td>
                        <div class="ts-row-actions">
                            <a href="ticket_view.php?id=<?= $sid ?>" class="ts-btn ts-btn--sm">Open</a>
                            <?php if (canEdit('tickets') && !$meta['is_me']): ?>
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="ticket_id" value="<?= $sid ?>">
                                <button type="submit" name="claim_ticket" value="1" class="ts-btn ts-btn--sm">
                                    <i class="fa fa-hand"></i> Take
                                </button>
                            </form>
                            <?php endif; ?>
                            <?php if (canDelete('tickets')): ?>
                            <form method="post" onsubmit="return confirm('Delete ticket #<?= $sid ?>? This removes its replies too.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="ticket_id" value="<?= $sid ?>">
                                <button type="submit" name="delete_ticket" value="1" class="ts-btn ts-btn--sm ts-btn--danger">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>

</div>
</div>

<?php include 'includes/footer.php'; ?>
