<?php
/**
 * ticket_subjects.php — manage the subject catalogue offered on New Ticket.
 *
 * Uses the shared entity_modal popup chrome (Add and Edit are one modal) and
 * the app's design tokens. Every state change is POST + CSRF and gated by the
 * 5-verb permission model plus branch-manageability checks.
 *
 * POST handling runs before any output so PRG redirects and inline error
 * re-renders both work. A failed save reopens the modal with the typed values.
 */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/ticket_subjects.php';
require_once __DIR__ . '/includes/ticket_ui.php';
require_once __DIR__ . '/includes/entity_modal.php';

requireView('ticket_subjects');
csrf_verify();
ticket_ensure_subject_schema($conn);

$page_title = 'Ticket Subjects';
$active     = 'tickets';

$canAdd    = canAdd('ticket_subjects');
$canEdit   = canEdit('ticket_subjects');
$canDelete = canDelete('ticket_subjects');

$form_error = '';
$reopen     = null;

/** Normalise the modal POST into a validated array. */
function tsub_read_post(): array
{
    $name  = trim((string)($_POST['name'] ?? ''));
    $desc  = trim((string)($_POST['description'] ?? ''));
    $prio  = (string)($_POST['default_priority'] ?? 'Medium');
    $act   = (string)($_POST['is_active'] ?? '1') === '0' ? 0 : 1;
    $order = (int)($_POST['sort_order'] ?? 0);
    $raw   = (string)($_POST['branch_id'] ?? '');

    if (!in_array($prio, ticket_subject_priorities(), true)) $prio = 'Medium';
    if ($order < 0) $order = 0;
    if ($order > 9999) $order = 9999;

    /* NULL (option value "") is a global subject; only superadmins may make
       one. A branch admin is always forced to its own branch. */
    $branch = null;
    if (!ticket_subject_is_superadmin()) {
        $branch = (int)($_SESSION['branch_id'] ?? 0);
    } elseif ($raw !== '' && ctype_digit($raw) && (int)$raw > 0) {
        $branch = (int)$raw;
    }

    return [
        'id'               => (int)($_POST['id'] ?? 0),
        'name'             => $name,
        'description'      => $desc,
        'default_priority' => $prio,
        'is_active'        => $act,
        'sort_order'       => $order,
        'branch_id'        => $branch,
    ];
}

/** Duplicate names are rejected within the same scope (global / one branch). */
function tsub_duplicate(mysqli $conn, array $v): bool
{
    $branchParam = $v['branch_id'] ?? 0;
    $stmt = $conn->prepare(
        "SELECT id FROM ticket_subjects
          WHERE name = ? AND branch_id <=> NULLIF(?, 0) AND id <> ? LIMIT 1"
    );
    if (!$stmt) return false;
    $id = (int)$v['id'];
    $stmt->bind_param('sii', $v['name'], $branchParam, $id);
    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $found;
}

/* ── POST: add / edit ─────────────────────────────────────────────────── */
if (isset($_POST['save_subject'])) {
    $v = tsub_read_post();
    $isEdit = $v['id'] > 0;
    if ($isEdit) requireEdit('ticket_subjects'); else requireAdd('ticket_subjects');

    $existing = $isEdit ? ticket_subject_find($conn, $v['id'], false) : null;
    if ($isEdit && !$existing) {
        $form_error = 'That subject is no longer available.';
    } elseif ($existing && !ticket_subject_can_manage($existing)) {
        $form_error = 'Global subjects can only be changed by a superadmin.';
    } elseif ($v['name'] === '') {
        $form_error = 'Subject name is required.';
    } elseif (strlen($v['name']) > 120 || strlen($v['description']) > 255) {
        $form_error = 'The name or description is too long.';
    } elseif (!$isEdit && !ticket_subject_is_superadmin() && !$v['branch_id']) {
        $form_error = 'Your account has no branch. Ask a superadmin to create a global subject.';
    } elseif (tsub_duplicate($conn, $v)) {
        $form_error = 'A subject with that name already exists in this scope.';
    } else {
        $branchParam = $v['branch_id'] ?? 0;
        if ($isEdit) {
            $scope = ticket_subject_visible_sql('');
            $stmt = $conn->prepare(
                "UPDATE ticket_subjects
                    SET name = ?, description = ?, default_priority = ?,
                        is_active = ?, sort_order = ?, branch_id = NULLIF(?, 0)
                  WHERE id = ? AND $scope"
            );
            if ($stmt) {
                $stmt->bind_param(
                    'sssiiii', $v['name'], $v['description'], $v['default_priority'],
                    $v['is_active'], $v['sort_order'], $branchParam, $v['id']
                );
            }
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO ticket_subjects
                    (name, description, default_priority, is_active, sort_order, branch_id)
                 VALUES (?, ?, ?, ?, ?, NULLIF(?, 0))"
            );
            if ($stmt) {
                $stmt->bind_param(
                    'sssiii', $v['name'], $v['description'], $v['default_priority'],
                    $v['is_active'], $v['sort_order'], $branchParam
                );
            }
        }

        if (!$stmt) {
            $form_error = 'Database error: ' . $conn->error;
        } elseif (!$stmt->execute()) {
            $form_error = ($stmt->errno === 1062)
                ? 'A subject with that name already exists in this scope.'
                : 'Could not save the subject: ' . $stmt->error;
            $stmt->close();
        } else {
            $stmt->close();
            header('Location: ticket_subjects.php?ok=' . ($isEdit ? 'updated' : 'added'));
            exit;
        }
    }

    /* Inline error: keep the modal open with everything the admin typed. */
    $reopen = $v;
    $reopen['id'] = $v['id'];
}

/* ── POST: enable / disable ───────────────────────────────────────────── */
if (isset($_POST['toggle_subject'])) {
    requireEdit('ticket_subjects');
    $id  = (int)($_POST['id'] ?? 0);
    $row = ticket_subject_find($conn, $id, false);
    if (!$row || !ticket_subject_can_manage($row)) {
        header('Location: ticket_subjects.php?err=not_manageable'); exit;
    }
    $scope = ticket_subject_visible_sql('');
    $stmt = $conn->prepare("UPDATE ticket_subjects SET is_active = 1 - is_active WHERE id = ? AND $scope");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    header('Location: ticket_subjects.php?ok=toggled'); exit;
}

/* ── POST: delete (refused while tickets still reference the subject) ──── */
if (isset($_POST['delete_subject'])) {
    requireDelete('ticket_subjects');
    $id  = (int)($_POST['id'] ?? 0);
    $row = ticket_subject_find($conn, $id, false);
    if (!$row || !ticket_subject_can_manage($row)) {
        header('Location: ticket_subjects.php?err=not_manageable'); exit;
    }
    $chk = $conn->prepare('SELECT COUNT(*) c FROM tickets WHERE subject_id = ?');
    $chk->bind_param('i', $id);
    $chk->execute();
    $used = (int)($chk->get_result()->fetch_assoc()['c'] ?? 0);
    $chk->close();
    if ($used > 0) {
        header('Location: ticket_subjects.php?err=in_use&used=' . $used); exit;
    }
    $scope = ticket_subject_visible_sql('');
    $stmt = $conn->prepare("DELETE FROM ticket_subjects WHERE id = ? AND $scope");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    header('Location: ticket_subjects.php?ok=deleted'); exit;
}

/* ── Fetch ────────────────────────────────────────────────────────────── */
$rows      = ticket_subjects_all($conn, false);
$branches  = ticket_subject_is_superadmin() ? ticket_subject_branch_choices($conn) : [];
$activeCnt = 0;
$linkedCnt = 0;
foreach ($rows as $r) if ($r['is_active']) $activeCnt++;

$bwT = branchWhere('t');
$lr = $conn->query("SELECT COUNT(*) c FROM tickets t WHERE t.subject_id IS NOT NULL AND $bwT");
if ($lr) $linkedCnt = (int)($lr->fetch_assoc()['c'] ?? 0);

$okMessages = [
    'added'   => 'Ticket subject added. It is now available on the New Ticket form.',
    'updated' => 'Ticket subject updated.',
    'toggled' => 'Subject availability updated.',
    'deleted' => 'Ticket subject deleted.',
];
$flash = '';
$flashType = 'ok';
if (isset($_GET['ok']) && isset($okMessages[$_GET['ok']])) {
    $flash = $okMessages[$_GET['ok']];
} elseif (isset($_GET['err'])) {
    $err = (string)$_GET['err'];
    if ($err === 'in_use') {
        $flash = 'Cannot delete: ' . (int)($_GET['used'] ?? 0) . ' ticket(s) still use this subject. '
               . 'Disable it instead so the picker stays clean without losing history.';
    } elseif ($err === 'not_manageable') {
        $flash = 'That subject is outside your editable scope.';
    } else {
        $flash = 'The action could not be completed.';
    }
    $flashType = 'err';
}

/* Deep link ?edit=N opens the modal prefilled (only for editable rows). */
$editRow = null;
if (isset($_GET['edit']) && $canEdit) {
    $candidate = ticket_subject_find($conn, (int)$_GET['edit'], false);
    if ($candidate && ticket_subject_can_manage($candidate)) $editRow = $candidate;
}

/** Build the plain object entity_modal_js() expects. */
function tsub_modal_data(array $r): array
{
    return [
        'id'               => (int)$r['id'],
        'name'             => (string)($r['name'] ?? ''),
        'description'      => (string)($r['description'] ?? ''),
        'default_priority' => (string)($r['default_priority'] ?? 'Medium'),
        'is_active'        => (string)(int)($r['is_active'] ?? 1),
        'sort_order'       => (string)(int)($r['sort_order'] ?? 0),
        'branch_id'        => ($r['branch_id'] === null || $r['branch_id'] === '') ? '' : (string)(int)$r['branch_id'],
    ];
}

$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
entity_modal_css();
ticket_ui_css();
?>
<style>
.tsub-note { display:flex; align-items:flex-start; gap:9px; margin-top:16px; padding:11px 14px;
    border:1px solid var(--ds-line); border-radius:10px; background:var(--ds-table-stripe);
    font-size:11.8px; color:var(--ds-ink-2); line-height:1.5; }
.tsub-note i { color:var(--ds-brand); margin-top:2px; }
.tsub-scope { display:inline-flex; align-items:center; gap:5px; font-size:11px; color:var(--ds-ink-3); }
.tsub-prio { display:inline-flex; align-items:center; gap:5px; padding:2px 9px; border-radius:20px;
    font-size:10.5px; font-weight:800; }
.tsub-prio.high   { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); }
.tsub-prio.medium { background:color-mix(in srgb, var(--ds-warning) 12%, transparent); color:var(--ds-warning); }
.tsub-prio.low    { background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent); color:var(--ds-ink-2); }
.tsub-usage { font-variant-numeric:tabular-nums; font-weight:700; }
.tsub-lock { color:var(--ds-ink-3); font-size:11px; }
.tsub-empty { padding:44px 20px; text-align:center; color:var(--ds-ink-3); }
.tsub-empty i { display:block; font-size:38px; margin-bottom:12px; color:var(--ds-line-strong); }
</style>

<div class="main" role="main">
<div class="table-box em-wrap">

    <div class="em-page-head">
        <div>
            <h2><i class="fa fa-tags" style="color:var(--ds-brand);"></i> Ticket Subjects</h2>
            <p>Define the subjects staff choose from when creating a ticket. Consistent subjects make the queue searchable and reportable.</p>
        </div>
        <div class="em-head-acts">
            <a href="tickets.php" class="ts-btn"><i class="fa fa-arrow-left"></i> Back to queue</a>
            <?php if ($canAdd): ?>
            <button type="button" class="ts-btn ts-btn--primary" onclick="openEntityModal()">
                <i class="fa fa-plus"></i> Add Subject
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash !== ''): ?>
    <div class="em-flash <?= $flashType === 'ok' ? 'ok' : 'err' ?>">
        <i class="fa fa-<?= $flashType === 'ok' ? 'circle-check' : 'circle-exclamation' ?>"></i>
        <?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?>
    </div>
    <?php endif; ?>
    <?php if ($form_error !== ''): ?>
    <div class="em-flash err"><i class="fa fa-circle-exclamation"></i>
        <?= htmlspecialchars($form_error, ENT_QUOTES, 'UTF-8') ?>
    </div>
    <?php endif; ?>

    <div class="em-stats">
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);"><i class="fa fa-tags"></i></div>
            <div><div class="em-stat-val"><?= count($rows) ?></div><div class="em-stat-lbl">Total subjects</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-circle-check"></i></div>
            <div><div class="em-stat-val"><?= $activeCnt ?></div><div class="em-stat-lbl">In the picker</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-circle-pause"></i></div>
            <div><div class="em-stat-val"><?= count($rows) - $activeCnt ?></div><div class="em-stat-lbl">Disabled</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-violet) 10%, transparent);color:var(--ds-violet);"><i class="fa fa-link"></i></div>
            <div><div class="em-stat-val"><?= number_format($linkedCnt) ?></div><div class="em-stat-lbl">Tickets linked</div></div>
        </div>
    </div>

    <div class="em-card">
        <div class="em-card-head">
            <h3><i class="fa fa-list" style="color:var(--ds-brand);"></i> Subject catalogue</h3>
            <span class="spacer"></span>
            <div class="em-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="search" placeholder="Search subjects…" aria-label="Search subjects"
                       onkeyup="emFilterRows(this.value)" oninput="emFilterRows(this.value)">
            </div>
        </div>

        <table class="em-table" id="tsubTable">
            <thead>
                <tr>
                    <th style="width:34%;">Subject</th>
                    <th>Suggested priority</th>
                    <th>Scope</th>
                    <th style="text-align:center;">Tickets</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="6"><div class="tsub-empty">
                    <i class="fa fa-tags"></i>
                    <strong style="display:block;margin-bottom:6px;color:var(--text-primary);">No ticket subjects yet</strong>
                    Add one so the New Ticket form has a subject to choose.
                </div></td></tr>
            <?php else: ?>
                <?php foreach ($rows as $r):
                    $manage = ticket_subject_can_manage($r);
                    $p      = (string)$r['default_priority'];
                    $pCls   = strtolower($p);
                    $search = strtolower($r['name'] . ' ' . (string)($r['description'] ?? ''));
                ?>
                <tr data-search="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
                    <td>
                        <div style="font-weight:700;font-size:13px;color:var(--text-primary);">
                            <?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?>
                        </div>
                        <?php if (trim((string)($r['description'] ?? '')) !== ''): ?>
                        <div class="em-hint"><?= htmlspecialchars($r['description'], ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </td>
                    <td><span class="tsub-prio <?= $pCls ?>">
                        <i class="fa fa-<?= $p === 'High' ? 'bolt' : ($p === 'Low' ? 'arrow-down' : 'minus') ?>"></i>
                        <?= htmlspecialchars($p, ENT_QUOTES, 'UTF-8') ?>
                    </span></td>
                    <td>
                        <?php if ($r['is_global']): ?>
                        <span class="tsub-scope"><i class="fa fa-globe"></i> All branches</span>
                        <?php else: ?>
                        <span class="tsub-scope"><i class="fa fa-code-branch"></i>
                            <?= htmlspecialchars($r['branch_name'] ?: ('Branch #' . (int)$r['branch_id']), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:center;">
                        <?php if ($r['ticket_count'] > 0): ?>
                        <a class="tsub-usage" style="color:var(--ds-brand);text-decoration:none;"
                           href="tickets.php?subject=<?= (int)$r['id'] ?>"
                           title="Show tickets using this subject"><?= number_format($r['ticket_count']) ?></a>
                        <?php else: ?>
                        <span style="color:var(--text-muted);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="em-pill <?= $r['is_active'] ? 'on' : 'off' ?>">
                            <i class="fa fa-<?= $r['is_active'] ? 'circle-check' : 'circle-pause' ?>"></i>
                            <?= $r['is_active'] ? 'In picker' : 'Disabled' ?>
                        </span>
                    </td>
                    <td>
                        <div class="em-acts">
                            <?php if (!$manage): ?>
                            <span class="tsub-lock" title="Only a superadmin can change global subjects">
                                <i class="fa fa-lock"></i> Read only
                            </span>
                            <?php else: ?>
                                <?php if ($canEdit): ?>
                                <button type="button" class="em-ib edit" title="Edit subject"
                                        onclick='openEntityModal(<?= json_encode(tsub_modal_data($r), $jsonFlags) ?>)'>
                                    <i class="fa fa-pen"></i>
                                </button>
                                <form method="post" style="margin:0;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" name="toggle_subject" value="1"
                                            class="em-ib power" title="<?= $r['is_active'] ? 'Disable' : 'Enable' ?> subject">
                                        <i class="fa fa-<?= $r['is_active'] ? 'ban' : 'circle-check' ?>"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                <form method="post" style="margin:0;"
                                      onsubmit='return confirm(<?= json_encode('Delete subject "' . $r['name'] . '"? This cannot be undone.', $jsonFlags) ?>)'>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                    <button type="submit" name="delete_subject" value="1" class="em-ib del" title="Delete subject">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="tsub-note">
        <i class="fa fa-circle-info"></i>
        <span><b>How it works:</b> only active subjects appear in the New Ticket picker, ordered by sort order.
        Each can suggest a priority for staff. Tickets keep the subject text as a snapshot, so disabling or
        deleting an unused subject never changes existing tickets.</span>
    </div>

</div>
</div>

<!-- ── Shared Add/Edit popup ──────────────────────────────────────────── -->
<div class="em-modal" id="tsubModal" onclick="if(event.target===this)closeEntityModal()">
    <div class="em-modal-box">
        <div class="em-modal-head">
            <h3><i class="fa fa-tags"></i> <span id="tsubTitle">Add Ticket Subject</span></h3>
            <button type="button" class="em-modal-x" onclick="closeEntityModal()" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="ticket_subjects.php" id="tsubForm" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="f_id" value="0">
            <div class="em-modal-body">
                <div class="em-field">
                    <label for="f_name">Subject name <span class="req">*</span></label>
                    <input type="text" name="name" id="f_name" class="em-inp" required
                           maxlength="120" placeholder="e.g. No Internet / Connection Down">
                    <div class="em-hint">This exact text is stored on the ticket.</div>
                </div>
                <div class="em-field">
                    <label for="f_description">Short description</label>
                    <input type="text" name="description" id="f_description" class="em-inp"
                           maxlength="255" placeholder="Optional note shown in the catalogue">
                </div>
                <div class="em-row2">
                    <div class="em-field">
                        <label for="f_default_priority">Suggested priority</label>
                        <select name="default_priority" id="f_default_priority" class="em-inp" data-default="Medium">
                            <option value="Low">Low — normal issue</option>
                            <option value="Medium">Medium — needs attention</option>
                            <option value="High">High — service down</option>
                        </select>
                    </div>
                    <div class="em-field">
                        <label for="f_sort_order">Sort order</label>
                        <input type="number" name="sort_order" id="f_sort_order" class="em-inp"
                               min="0" max="9999" step="1" data-default="0">
                    </div>
                </div>
                <div class="em-row2">
                    <div class="em-field">
                        <label for="f_is_active">Availability</label>
                        <select name="is_active" id="f_is_active" class="em-inp" data-default="1">
                            <option value="1">In picker (active)</option>
                            <option value="0">Disabled</option>
                        </select>
                    </div>
                    <div class="em-field">
                        <label for="f_branch_id">Scope</label>
                        <?php if (ticket_subject_is_superadmin()): ?>
                        <select name="branch_id" id="f_branch_id" class="em-inp" data-default="">
                            <option value="">All branches (global)</option>
                            <?php foreach ($branches as $b): ?>
                            <option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php else: ?>
                        <select id="f_branch_id" class="em-inp" disabled>
                            <option value="">This branch only</option>
                        </select>
                        <input type="hidden" name="branch_id" value="<?= (int)($_SESSION['branch_id'] ?? 0) ?>">
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="em-modal-foot" style="justify-content:flex-end;">
                <button type="button" class="ts-btn" onclick="closeEntityModal()">Cancel</button>
                <button type="submit" name="save_subject" value="1" id="tsubSave" class="ts-btn ts-btn--primary">
                    <i class="fa fa-plus"></i> Add Subject
                </button>
            </div>
        </form>
    </div>
</div>

<?php
entity_modal_js([
    'modal'     => 'tsubModal',
    'form'      => 'tsubForm',
    'title'     => 'tsubTitle',
    'save'      => 'tsubSave',
    'idField'   => 'f_id',
    'fields'    => [
        'name'             => 'f_name',
        'description'      => 'f_description',
        'default_priority' => 'f_default_priority',
        'is_active'        => 'f_is_active',
        'sort_order'       => 'f_sort_order',
        'branch_id'        => 'f_branch_id',
    ],
    'addTitle'  => 'Add Ticket Subject',
    'editTitle' => 'Edit — ',
    'labelKey'  => 'name',
    'addLabel'  => '<i class="fa fa-plus"></i> Add Subject',
    'editLabel' => '<i class="fa fa-floppy-disk"></i> Save Changes',
    'focus'     => 'f_name',
    'table'     => 'tsubTable',
]);
?>
<script>
(function () {
    'use strict';
    <?php if ($reopen !== null): ?>
    /* Failed save: reopen with the submitted values instead of losing them. */
    openEntityModal(<?= json_encode(tsub_modal_data($reopen), $jsonFlags) ?>);
    <?php elseif ($editRow !== null): ?>
    /* Deep link ?edit=N. */
    openEntityModal(<?= json_encode(tsub_modal_data($editRow), $jsonFlags) ?>);
    <?php endif; ?>
})();
</script>

<?php include 'includes/footer.php'; ?>
