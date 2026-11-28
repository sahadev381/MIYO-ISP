<?php
/**
 * ticket_view.php — one ticket: conversation, status and admin ownership.
 *
 * Rebuilt on the shared ts-* design tokens. Fixes the old page's unvalidated
 * `$_POST['status']` SQL interpolation, missing branch scoping, missing CSRF
 * ordering, nonstandard include order and absent footer.
 *
 * Every write is POST + CSRF, permission-gated, validated, and redirects back
 * (PRG) so a browser refresh cannot duplicate a reply.
 */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/ticket_assignment.php';
require_once __DIR__ . '/includes/ticket_ui.php';

requireView('tickets');
csrf_verify();
ticket_ensure_assignment_schema($conn);

$page_title = 'Ticket';
$active     = 'tickets';
$me         = (int)($_SESSION['user_id'] ?? 0);
$bwT        = branchWhere('t');      /* SELECT ... FROM tickets t */
$bwPlain    = branchWhere('');       /* UPDATE tickets has no table alias */
$statuses   = ['Open', 'In Progress', 'Closed'];

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    header('Location: tickets.php?err=' . urlencode('Invalid ticket ID.'));
    exit;
}

/** Fetch a ticket the current admin is allowed to see. */
function tv_load_ticket(mysqli $conn, int $id, string $bw): ?array
{
    $res = $conn->query(
        "SELECT t.*, c.username, c.full_name, c.phone, c.email, c.expiry,
                c.plan_id, b.name AS branch_name, p.name AS plan_name
           FROM tickets t
           LEFT JOIN customers c ON c.id = t.customer_id
           LEFT JOIN branches  b ON b.id = c.branch_id
           LEFT JOIN plans     p ON p.id = c.plan_id
          WHERE t.id = $id AND $bw
          LIMIT 1"
    );
    return $res ? ($res->fetch_assoc() ?: null) : null;
}

$ticket = tv_load_ticket($conn, $id, $bwT);
if (!$ticket) {
    header('Location: tickets.php?err=' . urlencode('Ticket not found in your branch.'));
    exit;
}
$page_title = 'Ticket #' . $id;

$okMessages = [
    'created'  => 'Ticket created successfully.',
    'replied'  => 'Your reply was added.',
    'status'   => 'Ticket status updated.',
    'assigned' => 'Ticket assignment updated.',
    'claimed'  => 'Ticket claimed for you and moved to In Progress.',
];

/* ── POST actions, all before output ───────────────────────────────────── */
function tv_redirect(int $id, string $key, string $err = ''): void
{
    if ($err !== '') {
        header('Location: ticket_view.php?id=' . $id . '&err=' . urlencode($err));
    } else {
        header('Location: ticket_view.php?id=' . $id . '&ok=' . urlencode($key));
    }
    exit;
}

if (isset($_POST['reply'])) {
    requireEdit('tickets');
    $msg    = trim((string)($_POST['message'] ?? ''));
    $status = (string)($_POST['status'] ?? '');
    if (!in_array($status, $statuses, true)) $status = (string)$ticket['status'];

    if ($msg === '') {
        tv_redirect($id, '', 'A reply message is required.');
    }

    $conn->begin_transaction();
    $ok = true;

    $s1 = $conn->prepare('UPDATE tickets SET status = ? WHERE id = ? AND ' . $bwPlain);
    $s1->bind_param('si', $status, $id);
    $ok = $ok && $s1->execute();
    $s1->close();

    $s2 = $conn->prepare(
        "INSERT INTO ticket_replies (ticket_id, sender, message) VALUES (?, 'Admin', ?)"
    );
    $s2->bind_param('is', $id, $msg);
    $ok = $ok && $s2->execute();
    $s2->close();

    if ($ok) { $conn->commit(); tv_redirect($id, 'replied'); }
    $conn->rollback();
    tv_redirect($id, '', 'Could not save the reply. Please try again.');
}

if (isset($_POST['update_status'])) {
    requireEdit('tickets');
    $status = (string)($_POST['status'] ?? '');
    if (!in_array($status, $statuses, true)) {
        tv_redirect($id, '', 'Invalid status.');
    }
    $stmt = $conn->prepare('UPDATE tickets SET status = ? WHERE id = ? AND ' . $bwPlain);
    $stmt->bind_param('si', $status, $id);
    $ok = $stmt->execute();
    $err = $stmt->error;
    $stmt->close();
    if ($ok) tv_redirect($id, 'status');
    tv_redirect($id, '', $err ?: 'Could not update the status.');
}

if (isset($_POST['assign_ticket'])) {
    requireEdit('tickets');
    $raw = (string)($_POST['assigned_to'] ?? '');
    $assignee = ($raw === 'me') ? $me
              : (ctype_digit($raw) && (int)$raw > 0 ? (int)$raw : null);
    $state = ticket_assign($conn, $id, $assignee, $me, false);
    if ($state['ok']) tv_redirect($id, 'assigned');
    tv_redirect($id, '', (string)($state['error'] ?? 'Assignment failed.'));
}

if (isset($_POST['claim_ticket'])) {
    requireEdit('tickets');
    $state = ticket_claim($conn, $id, $me);
    if ($state['ok']) tv_redirect($id, 'claimed');
    tv_redirect($id, '', (string)($state['error'] ?? 'Could not claim the ticket.'));
}

/* ── Read data for display ─────────────────────────────────────────────── */
$adminMap        = ticket_admin_map($conn);
$assignableAdmins = ticket_assignable_admins($conn, (int)($ticket['branch_id'] ?? 0) ?: null);
$meta            = ticket_assignment_meta($ticket['assigned_to'] ?? null, $adminMap, $me);
$assignerName    = '';
if (!empty($ticket['assigned_by']) && isset($adminMap[(int)$ticket['assigned_by']])) {
    $assignerName = (string)$adminMap[(int)$ticket['assigned_by']]['username'];
}

$replies = [];
$rr = $conn->query('SELECT id, sender, message, created_at FROM ticket_replies WHERE ticket_id = ' . $id . ' ORDER BY id ASC');
while ($rr && ($row = $rr->fetch_assoc())) $replies[] = $row;

$flash = '';
$flashType = 'ok';
if (isset($_GET['ok']) && isset($okMessages[$_GET['ok']])) {
    $flash = $okMessages[$_GET['ok']];
} elseif (isset($_GET['err']) && trim((string)$_GET['err']) !== '') {
    $flash = 'Could not complete the action: ' . trim((string)$_GET['err']);
    $flashType = 'err';
}

$createdAt = (string)($ticket['created_at'] ?? '');
$ageDays   = $createdAt ? (int)floor((time() - strtotime($createdAt)) / 86400) : 0;

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
ticket_ui_css();
?>
<style>
.tv-title { font-size:18px; font-weight:800; color:var(--ds-ink); margin:0 0 8px; line-height:1.35; word-break:break-word; }
.tv-badges { display:flex; gap:7px; flex-wrap:wrap; align-items:center; }
.tv-id { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px; font-weight:800; color:var(--ds-ink-3); }
.tv-customer-link { color:var(--ds-brand); text-decoration:none; font-weight:700; }
.tv-customer-link:hover { text-decoration:underline; }
.tv-reply-body { min-height:110px; }
.tv-first-msg { border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); background:color-mix(in srgb, var(--ds-success) 6%, transparent); }
.tv-status-form { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.tv-status-form .ts-select { width:auto; min-width:155px; }
.tv-assign-form { display:flex; flex-direction:column; gap:8px; }
.tv-assign-form .ts-select { width:100%; }
.tv-quick { display:flex; flex-direction:column; gap:8px; }
.tv-quick .ts-btn { width:100%; justify-content:flex-start; }
.tv-quick form { margin:0; }
.tv-mini { font-size:10.5px; color:var(--ds-ink-3); }
</style>

<div class="main" role="main">
<div class="table-box ts-wrap">

    <div class="ts-head">
        <div>
            <h2 class="ts-title"><i class="fa fa-headset" style="color:var(--ds-brand);"></i> Ticket Detail</h2>
            <p class="ts-sub">Conversation, status and ownership for ticket <span class="tv-id">#<?= $id ?></span>.</p>
        </div>
        <div class="ts-actions">
            <a href="tickets.php" class="ts-btn"><i class="fa fa-arrow-left"></i> Back to queue</a>
            <?php if (canAdd('tickets')): ?>
            <a href="ticket_new.php?customer_id=<?= (int)$ticket['customer_id'] ?>" class="ts-btn ts-btn--primary">
                <i class="fa fa-plus"></i> New Ticket
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash !== ''): ?>
    <div class="ts-flash ts-flash--<?= $flashType ?>">
        <i class="fa <?= $flashType === 'ok' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
        <?= ticket_h($flash) ?>
    </div>
    <?php endif; ?>

    <div class="ts-detail-grid">

        <!-- ── Conversation column ── -->
        <div class="ts-side">

            <div class="ts-card">
                <div class="ts-card-head">
                    <h3><i class="fa fa-comment-dots" style="color:var(--ds-brand);"></i> Conversation</h3>
                    <span class="ts-muted"><?= count($replies) ?> <?= count($replies) === 1 ? 'reply' : 'replies' ?></span>
                </div>
                <div class="ts-card-body">

                    <h1 class="tv-title"><?= ticket_h($ticket['subject']) ?></h1>
                    <div class="tv-badges" style="margin-bottom:16px;">
                        <span class="ts-pill <?= ticket_status_class((string)$ticket['status']) ?>"><?= ticket_h($ticket['status']) ?></span>
                        <span class="ts-pill <?= ticket_priority_class((string)$ticket['priority']) ?>"><?= ticket_h($ticket['priority']) ?> priority</span>
                        <span class="ts-pill ts-closed">#<?= $id ?></span>
                        <span class="ts-pill ts-closed"><?= $ageDays === 0 ? 'today' : $ageDays . 'd old' ?></span>
                    </div>

                    <div class="ts-conversation">
                        <div class="ts-msg tv-first-msg">
                            <div class="ts-msg-head">
                                <span><b>Customer</b>
                                    <?php if (!empty($ticket['full_name'])): ?>
                                    · <?= ticket_h($ticket['full_name']) ?>
                                    <?php endif; ?>
                                </span>
                                <span><?= date('M d, Y · H:i', strtotime($createdAt)) ?></span>
                            </div>
                            <div class="ts-msg-body"><?= ticket_h($ticket['message']) ?></div>
                        </div>

                        <?php foreach ($replies as $r): ?>
                        <div class="ts-msg <?= $r['sender'] === 'Admin' ? 'ts-msg--admin' : 'ts-msg--customer' ?>">
                            <div class="ts-msg-head">
                                <span>
                                    <b><?= ticket_h($r['sender']) ?></b>
                                    <?php if ($r['sender'] === 'Admin'): ?>
                                    <i class="fa fa-shield-halved" style="margin-left:5px;color:var(--ds-brand);"></i>
                                    <?php endif; ?>
                                </span>
                                <span><?= date('M d, Y · H:i', strtotime((string)$r['created_at'])) ?></span>
                            </div>
                            <div class="ts-msg-body"><?= ticket_h($r['message']) ?></div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if (canEdit('tickets')): ?>
                    <form method="post" id="tvReplyForm">
                        <?= csrf_field() ?>
                        <div class="ts-divider"></div>
                        <label class="ts-label" for="tvMessage">Add a reply</label>
                        <textarea name="message" id="tvMessage" class="ts-textarea tv-reply-body" required
                                  placeholder="Write your response to the customer…"></textarea>
                        <div class="ts-reply-row">
                            <select name="status" class="ts-select" aria-label="Status after reply">
                                <?php foreach ($statuses as $s): ?>
                                <option value="<?= ticket_h($s) ?>" <?= (string)$ticket['status'] === $s ? 'selected' : '' ?>>
                                    <?= ticket_h($s) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" name="reply" value="1" class="ts-btn ts-btn--primary">
                                <i class="fa fa-paper-plane"></i> Send Reply
                            </button>
                            <span class="ts-footnote">Replying also saves the selected status.</span>
                        </div>
                    </form>
                    <?php else: ?>
                    <div class="ts-divider"></div>
                    <p class="ts-footnote">You have view-only access to tickets.</p>
                    <?php endif; ?>

                </div>
            </div>

        </div>

        <!-- ── Sidebar column ── -->
        <div class="ts-side">

            <div class="ts-card">
                <div class="ts-card-head">
                    <h3><i class="fa fa-user-check" style="color:var(--ds-success);"></i> Assignment</h3>
                </div>
                <div class="ts-card-body">
                    <div class="ts-assign-card <?= ticket_h($meta['class']) ?>"
                         style="display:flex;flex-direction:column;align-items:center;text-align:center;gap:0;max-width:none;">
                        <span class="ts-avatar" style="margin-left:auto;margin-right:auto;"><?= ticket_h($meta['initials']) ?></span>
                        <div class="ts-assign-name"><?= ticket_h($meta['label']) ?></div>
                        <div class="ts-assign-meta">
                            <?php if ($meta['is_me']): ?>
                                <i class="fa fa-circle-check" style="color:var(--ds-success);"></i> You own this ticket
                            <?php elseif ($meta['id'] > 0): ?>
                                Owned by <?= ticket_h($meta['label']) ?>
                            <?php else: ?>
                                Nobody has claimed this ticket yet
                            <?php endif; ?>
                            <?php if (!empty($ticket['assigned_at'])): ?>
                            <br>Assigned <?= date('M d, Y · H:i', strtotime((string)$ticket['assigned_at'])) ?>
                            <?php if ($assignerName !== ''): ?> by <?= ticket_h($assignerName) ?><?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (canEdit('tickets')): ?>
                    <div class="ts-divider"></div>
                    <form method="post" class="tv-assign-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="assign_ticket" value="1">
                        <label class="ts-label" for="tvAssignee">Reassign to</label>
                        <select name="assigned_to" id="tvAssignee" class="ts-select">
                            <option value="">Unassigned</option>
                            <?php foreach ($assignableAdmins as $a): ?>
                            <option value="<?= (int)$a['id'] ?>"
                                <?= (int)($ticket['assigned_to'] ?? 0) === (int)$a['id'] ? 'selected' : '' ?>>
                                <?= ticket_h($a['username']) ?><?= (int)$a['id'] === $me ? ' (me)' : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="ts-btn"><i class="fa fa-user-pen"></i> Save assignment</button>
                    </form>

                    <?php if (!$meta['is_me']): ?>
                    <form method="post" style="margin-top:8px;">
                        <?= csrf_field() ?>
                        <button type="submit" name="claim_ticket" value="1" class="ts-btn ts-btn--primary" style="width:100%;">
                            <i class="fa fa-hand"></i> Take Ticket
                        </button>
                    </form>
                    <div class="ts-hint">Claiming sets the ticket to <b>In Progress</b> and assigns it to you.</div>
                    <?php else: ?>
                    <div class="ts-hint"><i class="fa fa-circle-check" style="color:var(--ds-success);"></i> This ticket is assigned to you.</div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="ts-card">
                <div class="ts-card-head">
                    <h3><i class="fa fa-circle-info" style="color:var(--ds-brand);"></i> Ticket info</h3>
                </div>
                <div class="ts-card-body">
                    <dl class="ts-kv">
                        <dt>Customer</dt>
                        <dd>
                            <?php if (!empty($ticket['username'])): ?>
                            <a class="tv-customer-link" href="user_view.php?user=<?= urlencode($ticket['username']) ?>">
                                <?= ticket_h($ticket['full_name'] ?: $ticket['username']) ?>
                            </a>
                            <?php else: ?>
                            Customer #<?= (int)$ticket['customer_id'] ?>
                            <?php endif; ?>
                        </dd>
                        <dt>Username</dt><dd><?= ticket_h($ticket['username'] ?? '—') ?></dd>
                        <dt>Phone</dt><dd><?= ticket_h($ticket['phone'] ?? '—') ?></dd>
                        <dt>Branch</dt><dd><?= ticket_h($ticket['branch_name'] ?? '—') ?></dd>
                        <dt>Plan</dt><dd><?= ticket_h($ticket['plan_name'] ?? '—') ?></dd>
                        <dt>Created</dt><dd><?= date('M d, Y · H:i', strtotime($createdAt)) ?></dd>
                    </dl>

                    <?php if (canEdit('tickets')): ?>
                    <div class="ts-divider"></div>
                    <label class="ts-label">Change status without replying</label>
                    <form method="post" class="tv-status-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="update_status" value="1">
                        <select name="status" class="ts-select" aria-label="Ticket status">
                            <?php foreach ($statuses as $s): ?>
                            <option value="<?= ticket_h($s) ?>" <?= (string)$ticket['status'] === $s ? 'selected' : '' ?>><?= ticket_h($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="ts-btn ts-btn--sm">Update</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

            <div class="ts-card">
                <div class="ts-card-head">
                    <h3><i class="fa fa-bolt" style="color:var(--ds-warning);"></i> Quick actions</h3>
                </div>
                <div class="ts-card-body tv-quick">
                    <?php if (!empty($ticket['username'])): ?>
                    <a href="user_view.php?user=<?= urlencode($ticket['username']) ?>" class="ts-btn">
                        <i class="fa fa-user"></i> Open customer profile
                    </a>
                    <a href="tickets.php?q=<?= urlencode($ticket['username']) ?>" class="ts-btn">
                        <i class="fa fa-list"></i> All tickets for this customer
                    </a>
                    <?php endif; ?>
                    <?php if (canAdd('tickets')): ?>
                    <a href="ticket_new.php?customer_id=<?= (int)$ticket['customer_id'] ?>" class="ts-btn">
                        <i class="fa fa-plus"></i> New ticket for this customer
                    </a>
                    <?php endif; ?>
                    <div class="tv-mini">Ticket #<?= $id ?> · last change reflected above.</div>
                </div>
            </div>

        </div>
    </div>

</div>
</div>

<?php include 'includes/footer.php'; ?>
