<?php
/**
 * ticket_new.php — create a support ticket.
 *
 * Clean two-column layout on the app's design tokens. The customer is picked
 * through search_customers.php instead of a 7,000-row <select>, and the ticket
 * can be assigned to an admin at creation time.
 *
 * All state changes are POST + CSRF, branch-scoped, and gated by the 5-verb
 * permission model. POST handling happens before any HTML so redirects work.
 */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/notify.php';
require_once __DIR__ . '/includes/ticket_assignment.php';
require_once __DIR__ . '/includes/ticket_subjects.php';
require_once __DIR__ . '/includes/ticket_ui.php';
csrf_verify();

/* This page exists only to create tickets: both verbs are required, so a
   view-only admin cannot open the form by typing the URL directly. */
requireView('tickets');
requireAdd('tickets');
ticket_ensure_assignment_schema($conn);
ticket_ensure_subject_schema($conn);

$page_title = 'New Support Ticket';
$active     = 'tickets';
$me         = (int)($_SESSION['user_id'] ?? 0);
$bwPlain    = branchWhere('');

$priorities = ['Low', 'Medium', 'High'];

/* Values survive a failed submit so nothing typed is lost. */
$form = [
    'customer_id'    => (int)($_POST['customer_id'] ?? $_GET['customer_id'] ?? 0),
    'subject_id'     => (string)($_POST['subject_id'] ?? ''),
    'custom_subject' => trim((string)($_POST['custom_subject'] ?? '')),
    'subject'        => trim((string)($_POST['subject'] ?? '')),
    'message'        => trim((string)($_POST['message'] ?? '')),
    'priority'       => (string)($_POST['priority'] ?? 'Medium'),
    'status'         => (string)($_POST['status'] ?? 'Open'),
    'assigned_to'    => (string)($_POST['assigned_to'] ?? ''),
];
if (!in_array($form['priority'], $priorities, true)) $form['priority'] = 'Medium';
if (!in_array($form['status'], ['Open', 'In Progress'], true)) $form['status'] = 'Open';
if ($form['status'] === 'Closed') $form['status'] = 'Open';

$form_error = '';

/**
 * Resolve the submitted picker value into the text stored on the ticket.
 *
 * `tickets.subject` is a denormalised snapshot; `tickets.subject_id` links
 * new tickets to the catalogue for filtering. A plain `subject` POST is still
 * accepted so older integrations and no-JS clients keep working.
 *
 * @return array{name:string, id:?int, error:string}
 */
function tn_resolve_subject(mysqli $conn, array $form): array
{
    $choice = (string)($form['subject_id'] ?? '');
    $name   = '';
    $id     = null;
    $error  = '';

    if ($choice === 'custom') {
        $name = trim((string)($form['custom_subject'] ?? ''));
        if ($name === '') $error = 'Type a custom subject, or choose one from the list.';
    } elseif (ctype_digit($choice) && (int)$choice > 0) {
        $row = ticket_subject_find($conn, (int)$choice, true);
        if (!$row) {
            $error = 'That subject is no longer available. Please choose another one.';
        } else {
            $name = (string)$row['name'];
            $id   = (int)$row['id'];
        }
    } elseif (trim((string)($form['subject'] ?? '')) !== '') {
        $name = trim((string)$form['subject']);
    } else {
        $error = 'Please choose a ticket subject.';
    }

    if ($error === '' && strlen($name) > 255) {
        $error = 'The subject is too long. Please choose a shorter one.';
    }
    return ['name' => $name, 'id' => $id, 'error' => $error];
}

/** Fetch a customer visible in this admin's branch, with display context. */
function tn_load_customer(mysqli $conn, int $id, string $bw): ?array
{
    if ($id <= 0) return null;
    $res = $conn->query(
        "SELECT c.id, c.username, c.full_name, c.phone, c.email, c.expiry,
                c.status, c.branch_id, b.name AS branch_name, p.name AS plan_name
           FROM customers c
           LEFT JOIN branches b ON b.id = c.branch_id
           LEFT JOIN plans    p ON p.id = c.plan_id
          WHERE c.id = $id AND $bw
          LIMIT 1"
    );
    $row = $res ? $res->fetch_assoc() : null;
    if (!$row) return null;
    $row['id']        = (int)$row['id'];
    $row['branch_id'] = (int)($row['branch_id'] ?? 0);
    return $row;
}

/* ── POST: create the ticket ───────────────────────────────────────────── */
if (isset($_POST['create_ticket'])) {
    $cust = tn_load_customer($conn, (int)$form['customer_id'], $bwPlain);

    $resolved = tn_resolve_subject($conn, $form);
    $subjectName = $resolved['name'];
    $subjectId   = $resolved['id'];

    if (!$cust) {
        $form_error = 'Please choose a customer from the search results.';
    } elseif ($resolved['error'] !== '') {
        $form_error = $resolved['error'];
    } elseif ($subjectName === '' || $form['message'] === '') {
        $form_error = 'Subject and message are both required.';
    } else {
        $branch_id = (int)($cust['branch_id'] ?? 0);
        if (!$branch_id) $branch_id = (int)($_SESSION['branch_id'] ?? 0);

        if (!$branch_id) {
            /* tickets.branch_id is NOT NULL with no default under STRICT mode. */
            $form_error = 'This customer has no branch. Set the customer branch first, then create the ticket.';
        } else {
            $subjectIdParam = $subjectId ?? 0;
            $stmt = $conn->prepare(
                "INSERT INTO tickets (customer_id, subject, message, priority, status, branch_id, subject_id)
                 VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, 0))"
            );
            $stmt->bind_param(
                'issssii',
                $form['customer_id'], $subjectName, $form['message'],
                $form['priority'], $form['status'], $branch_id, $subjectIdParam
            );
            if (!$stmt->execute()) {
                $form_error = 'Could not create the ticket: ' . $stmt->error;
                $stmt->close();
            } else {
                $ticket_id = (int)$conn->insert_id;
                $stmt->close();

                /* Optional assignment at creation. 'me' resolves to this admin. */
                $raw = $form['assigned_to'];
                $assignee = ($raw === 'me') ? $me
                          : (ctype_digit($raw) && (int)$raw > 0 ? (int)$raw : null);
                if ($assignee !== null) {
                    ticket_assign($conn, $ticket_id, $assignee, $me, false);
                }

                /* Notification failures must never lose a created ticket. */
                try {
                    notify_event('ticket', $cust, [
                        'ticket_id'      => $ticket_id,
                        'ticket_subject' => $subjectName,
                    ]);
                } catch (Throwable $e) {
                    error_log('ticket_new.php: notify_event failed — ' . $e->getMessage());
                }

                header('Location: ticket_view.php?id=' . $ticket_id . '&ok=created');
                exit;
            }
        }
    }
}

$selectedCustomer = tn_load_customer($conn, (int)$form['customer_id'], $bwPlain);
$assignableAdmins = ticket_assignable_admins($conn, $selectedCustomer['branch_id'] ?? null);

/* Only active, branch-visible subjects are offered. Grouping makes global
   and branch-specific entries obvious to the operator. */
$subjectRows     = ticket_subjects_all($conn, true);
$globalSubjects  = array_values(array_filter($subjectRows, fn($s) => $s['is_global']));
$branchSubjects  = array_values(array_filter($subjectRows, fn($s) => !$s['is_global']));

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
ticket_ui_css();
?>
<style>
.tn-search-wrap { position:relative; }
.tn-search-wrap > i { position:absolute; left:12px; top:50%; transform:translateY(-50%);
    color:var(--ds-ink-3); font-size:12px; pointer-events:none; }
.tn-search-wrap .ts-input { padding-left:34px; }
/* .ts-card uses overflow:hidden for its rounded corners and the outer
   .table-box has overflow-y:hidden. Either one clips an absolutely-positioned
   dropdown, so the results list is portalled onto <body> and positioned fixed.
   No ancestor can clip it, and it stays above the cards below. */
#tnResults.tn-portal { position:fixed; z-index:9999; box-sizing:border-box;
    font-family:inherit; margin:0; right:auto; overscroll-behavior:contain; }
.tn-change { background:none; border:0; padding:0; color:var(--ds-brand); font-size:11.5px;
    font-weight:700; cursor:pointer; font-family:inherit; text-decoration:underline; }
.tn-change:hover { color:var(--ds-brand-active); }
.tn-custom { display:none; margin-top:9px; }
.tn-custom.open { display:block; }

.tn-ctx { margin-top:16px; border:1px solid var(--ds-line); border-radius:11px;
    background:var(--bg-table-row-alt,color-mix(in srgb, var(--ds-ink-3) 5%, transparent)); padding:14px 15px; display:none; }
.tn-ctx.open { display:block; }
.tn-ctx-head { display:flex; align-items:center; gap:8px; margin-bottom:12px;
    font-size:10.5px; font-weight:800; text-transform:uppercase; letter-spacing:.55px; color:var(--ds-ink-3); }
.tn-chips { display:flex; gap:6px; flex-wrap:wrap; margin-top:12px; }
.tn-chip { display:inline-flex; align-items:center; gap:5px; padding:3px 9px; border-radius:20px;
    font-size:10.5px; font-weight:700; background:var(--ds-surface); border:1px solid var(--ds-line);
    color:var(--ds-ink-2); }
.tn-chip--ok { background:color-mix(in srgb, var(--ds-success) 12%, transparent); color:var(--ds-success); border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }
.tn-chip--warn { background:color-mix(in srgb, var(--ds-warning) 12%, transparent); color:var(--ds-warning); border-color:color-mix(in srgb, var(--ds-warning) 25%, transparent); }

.tn-step { display:inline-flex; align-items:center; justify-content:center; width:19px; height:19px;
    border-radius:6px; background:color-mix(in srgb, var(--ds-brand) 12%, transparent); color:var(--ds-brand); font-size:10.5px; font-weight:800; }
.tn-assign-me { display:inline-flex; align-items:center; gap:6px; margin-top:9px; padding:0;
    background:none; border:0; color:var(--ds-brand); font-size:11.5px; font-weight:700;
    cursor:pointer; font-family:inherit; }
.tn-assign-me:hover { text-decoration:underline; }
.tn-tips { margin:0; padding:0; list-style:none; display:flex; flex-direction:column; gap:11px; }
.tn-tips li { display:flex; gap:10px; font-size:11.8px; line-height:1.5; color:var(--ds-ink-2); }
.tn-tips i { color:var(--ds-brand); margin-top:2px; width:14px; flex-shrink:0; }
.tn-actions-sticky { position:sticky; bottom:0; z-index:5; }
.ts-required-note { font-size:11px; color:var(--ds-ink-3); margin-right:auto; align-self:center; }
</style>

<div class="main" role="main">
<div class="table-box ts-wrap">

    <div class="ts-head">
        <div>
            <h2 class="ts-title"><i class="fa fa-ticket" style="color:var(--ds-brand);"></i> New Support Ticket</h2>
            <p class="ts-sub">Find the customer, describe the issue, and choose who owns it. Everything the team needs is on one screen.</p>
        </div>
        <div class="ts-actions">
            <a href="tickets.php" class="ts-btn"><i class="fa fa-arrow-left"></i> Back to queue</a>
        </div>
    </div>

    <?php if ($form_error !== ''): ?>
    <div class="ts-flash ts-flash--err">
        <i class="fa fa-circle-exclamation"></i> <?= ticket_h($form_error) ?>
    </div>
    <?php endif; ?>

    <form method="post" id="tnForm" autocomplete="off" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="create_ticket" value="1">
        <input type="hidden" name="customer_id" id="tnCustomerId" value="<?= (int)$form['customer_id'] ?>">

        <div class="ts-form-grid">

            <!-- ── Left column ── -->
            <div class="ts-side">

                <div class="ts-card">
                    <div class="ts-card-head">
                        <h3><span class="tn-step">1</span> Who is this for?</h3>
                        <span class="ts-muted">Required</span>
                    </div>
                    <div class="ts-card-body">
                        <div class="ts-picker" id="tnPicker">
                            <label class="ts-label" for="tnSearch">Search customer <span class="ts-req">*</span></label>
                            <div class="tn-search-wrap">
                                <i class="fa fa-magnifying-glass"></i>
                                <input type="search" id="tnSearch" class="ts-input"
                                       placeholder="Name, username, phone, email or user code…"
                                       autocomplete="off" aria-autocomplete="list"
                                       aria-controls="tnResults" aria-expanded="false">
                            </div>
                            <div class="ts-results" id="tnResults" role="listbox" aria-label="Customer search results"></div>
                        </div>

                        <div class="ts-selected" id="tnSelected">
                            <span class="ts-avatar" id="tnAvatar">?</span>
                            <div class="ts-selected-main">
                                <b id="tnSelName"></b>
                                <span id="tnSelSub"></span>
                            </div>
                            <button type="button" class="tn-change" id="tnChange">Change</button>
                        </div>

                        <div class="ts-hint" id="tnHint">Type at least 2 characters. Online customers appear first.</div>

                        <div class="tn-ctx" id="tnContext">
                            <div class="tn-ctx-head"><i class="fa fa-id-card"></i> Customer context</div>
                            <dl class="ts-kv" id="tnContextRows"></dl>
                            <div class="tn-chips" id="tnContextChips"></div>
                        </div>
                    </div>
                </div>

                <div class="ts-card">
                    <div class="ts-card-head">
                        <h3><span class="tn-step">2</span> Ticket details</h3>
                        <span class="ts-muted">What happened?</span>
                    </div>
                    <div class="ts-card-body">
                        <div class="ts-field">
                            <label class="ts-label" for="tnSubject">Subject <span class="ts-req">*</span></label>
                            <select id="tnSubject" name="subject_id" class="ts-select" required
                                    aria-describedby="tnSubjectHint">
                                <option value="">Choose a subject…</option>
                                <?php if ($globalSubjects): ?>
                                <optgroup label="General subjects">
                                    <?php foreach ($globalSubjects as $s): ?>
                                    <option value="<?= (int)$s['id'] ?>"
                                            data-priority="<?= ticket_h($s['default_priority']) ?>"
                                            <?= $form['subject_id'] === (string)$s['id'] ? 'selected' : '' ?>>
                                        <?= ticket_h($s['name']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </optgroup>
                                <?php endif; ?>
                                <?php if ($branchSubjects): ?>
                                <optgroup label="Your branch">
                                    <?php foreach ($branchSubjects as $s): ?>
                                    <option value="<?= (int)$s['id'] ?>"
                                            data-priority="<?= ticket_h($s['default_priority']) ?>"
                                            <?= $form['subject_id'] === (string)$s['id'] ? 'selected' : '' ?>>
                                        <?= ticket_h($s['name']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </optgroup>
                                <?php endif; ?>
                                <option value="custom" <?= $form['subject_id'] === 'custom' ? 'selected' : '' ?>>
                                    Other — type a custom subject…
                                </option>
                            </select>

                            <div class="tn-custom" id="tnCustomWrap">
                                <input type="text" id="tnCustomSubject" name="custom_subject" class="ts-input"
                                       maxlength="255" placeholder="Describe the issue in a few words"
                                       value="<?= ticket_h($form['custom_subject']) ?>">
                            </div>

                            <div class="ts-hint" id="tnSubjectHint">
                                Pick a managed subject so tickets stay consistent and reportable.
                                <?php if (canView('ticket_subjects')): ?>
                                <a href="ticket_subjects.php" style="color:var(--ds-brand);font-weight:700;">Manage subjects</a>
                                <?php endif; ?>
                            </div>
                            <div class="ts-hint" id="tnPrioritySuggest" style="color:var(--ds-brand);font-weight:600;"></div>
                        </div>

                        <div class="ts-field">
                            <label class="ts-label" for="tnMessage">Message <span class="ts-req">*</span></label>
                            <textarea id="tnMessage" name="message" class="ts-textarea" required
                                      placeholder="Describe the issue, what you already checked, and any error messages the customer sees…"><?= ticket_h($form['message']) ?></textarea>
                            <div class="ts-hint">This becomes the first message in the conversation.</div>
                        </div>

                        <div class="ts-field">
                            <label class="ts-label">Priority</label>
                            <div class="ts-priority-grid">
                                <?php
                                $prioMeta = [
                                    'Low'    => ['fa-arrow-down',      'Normal issue'],
                                    'Medium' => ['fa-minus',           'Needs attention'],
                                    'High'   => ['fa-bolt',            'Service down'],
                                ];
                                foreach ($prioMeta as $p => [$icon, $hint]): ?>
                                <label class="ts-priority">
                                    <input type="radio" name="priority" value="<?= $p ?>"
                                           <?= $form['priority'] === $p ? 'checked' : '' ?>>
                                    <span class="ts-priority-card">
                                        <i class="fa <?= $icon ?>"></i> <?= $p ?>
                                        <small><?= $hint ?></small>
                                    </span>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="ts-form-actions tn-actions-sticky">
                        <span class="ts-required-note"><span class="ts-req">*</span> Required fields</span>
                        <a href="tickets.php" class="ts-btn">Cancel</a>
                        <button type="submit" class="ts-btn ts-btn--primary" id="tnSubmit">
                            <i class="fa fa-paper-plane"></i> Create Ticket
                        </button>
                    </div>
                </div>

            </div>

            <!-- ── Right column ── -->
            <div class="ts-side">

                <div class="ts-card">
                    <div class="ts-card-head">
                        <h3><span class="tn-step">3</span> Assignment</h3>
                        <span class="ts-muted">Optional</span>
                    </div>
                    <div class="ts-card-body">
                        <label class="ts-label" for="tnAssignee">Assign to admin</label>
                        <select name="assigned_to" id="tnAssignee" class="ts-select">
                            <option value="" <?= $form['assigned_to'] === '' ? 'selected' : '' ?>>Unassigned — leave in queue</option>
                            <option value="me" <?= $form['assigned_to'] === 'me' ? 'selected' : '' ?>>Me (<?= ticket_h($_SESSION['username'] ?? 'current admin') ?>)</option>
                            <?php foreach ($assignableAdmins as $a): ?>
                            <option value="<?= (int)$a['id'] ?>" <?= $form['assigned_to'] === (string)$a['id'] ? 'selected' : '' ?>>
                                <?= ticket_h($a['username']) ?> · <?= ticket_h($a['role']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="ts-hint">Assigned tickets show up under <b>My Tickets</b> for that admin. Leave it unassigned and anyone can claim it with <b>Take Ticket</b>.</div>
                        <?php if (canEdit('tickets')): ?>
                        <button type="button" class="tn-assign-me" id="tnAssignMe">
                            <i class="fa fa-hand"></i> Assign to me
                        </button>
                        <?php endif; ?>

                        <div class="ts-divider"></div>

                        <label class="ts-label" for="tnStatus">Initial status</label>
                        <select name="status" id="tnStatus" class="ts-select">
                            <option value="Open" <?= $form['status'] === 'Open' ? 'selected' : '' ?>>Open — waiting for first response</option>
                            <option value="In Progress" <?= $form['status'] === 'In Progress' ? 'selected' : '' ?>>In Progress — already being worked</option>
                        </select>
                    </div>
                </div>

                <div class="ts-card">
                    <div class="ts-card-head">
                        <h3><i class="fa fa-lightbulb" style="color:var(--ds-warning);"></i> Good ticket checklist</h3>
                    </div>
                    <div class="ts-card-body">
                        <ul class="tn-tips">
                            <li><i class="fa fa-check"></i><span>Search by phone or user code if the customer does not know their username.</span></li>
                            <li><i class="fa fa-check"></i><span>Include the ONU/router light state and when the problem started.</span></li>
                            <li><i class="fa fa-check"></i><span>Use <b>High</b> only for a total outage or an SLA breach.</span></li>
                            <li><i class="fa fa-check"></i><span>Assigning immediately avoids a ticket sitting untouched in the queue.</span></li>
                        </ul>
                    </div>
                </div>

            </div>
        </div>
    </form>

</div>
</div>

<script>
(function () {
    'use strict';

    var input    = document.getElementById('tnSearch');
    var results  = document.getElementById('tnResults');
    var picker   = document.getElementById('tnPicker');
    var hidden   = document.getElementById('tnCustomerId');
    var selected = document.getElementById('tnSelected');
    var hint     = document.getElementById('tnHint');
    var ctx      = document.getElementById('tnContext');
    var ctxRows  = document.getElementById('tnContextRows');
    var ctxChips = document.getElementById('tnContextChips');
    var assignee = document.getElementById('tnAssignee');
    var form     = document.getElementById('tnForm');
    var anchor   = input.closest('.tn-search-wrap') || input;

    var subjectSel      = document.getElementById('tnSubject');
    var customWrap      = document.getElementById('tnCustomWrap');
    var customInput     = document.getElementById('tnCustomSubject');
    var prioritySuggest = document.getElementById('tnPrioritySuggest');

    var rows = [];
    var activeIndex = -1;
    var timer = null;
    var seq = 0;
    var positionQueued = false;
    var resizeObserver = null;

    /* The card and .table-box both clip overflow, so the list is moved to
       <body> once. Fixed positioning is then measured from the search field;
       no ancestor can cut off the rows or the trailing status pill. */
    function portalResults() {
        if (results.parentNode !== document.body) document.body.appendChild(results);
        results.classList.add('tn-portal');
    }

    function positionResults() {
        if (!results.classList.contains('open')) return;

        var rect   = anchor.getBoundingClientRect();
        var vw     = window.innerWidth || document.documentElement.clientWidth;
        var vh     = window.innerHeight || document.documentElement.clientHeight;
        var margin = 10;
        var gap    = 6;

        /* The app shell scrolls .main; hide the list if the field is off-screen. */
        if (rect.bottom < 0 || rect.top > vh) {
            results.style.visibility = 'hidden';
            return;
        }
        results.style.visibility = '';

        var maxWidth = Math.max(80, vw - margin * 2);
        var width    = Math.min(Math.max(120, rect.width || maxWidth), maxWidth);
        var left     = Math.max(margin, Math.min(rect.left, vw - width - margin));
        results.style.left  = left + 'px';
        results.style.right = 'auto';
        results.style.width = width + 'px';

        var below  = vh - rect.bottom - gap - margin;
        var above  = rect.top - gap - margin;
        var openUp = below < 150 && above > below;
        var space  = openUp ? above : below;
        var maxH   = Math.max(80, Math.min(280, space));
        results.style.maxHeight = maxH + 'px';

        if (openUp) {
            results.style.top = 'auto';
            results.style.bottom = Math.max(margin, Math.min(vh - rect.top + gap, vh - margin - maxH)) + 'px';
        } else {
            results.style.top = Math.max(margin, Math.min(rect.bottom + gap, vh - margin - maxH)) + 'px';
            results.style.bottom = 'auto';
        }
    }

    function openResults() {
        results.classList.add('open');
        input.setAttribute('aria-expanded', 'true');
        positionResults();
    }

    function queuePosition() {
        if (positionQueued) return;
        positionQueued = true;
        window.requestAnimationFrame(function () {
            positionQueued = false;
            positionResults();
        });
    }

    portalResults();
    window.addEventListener('resize', queuePosition);
    window.addEventListener('scroll', queuePosition, { capture:true, passive:true });
    document.addEventListener('scroll', queuePosition, { capture:true, passive:true });
    document.querySelectorAll('.main, .table-box').forEach(function (el) {
        el.addEventListener('scroll', queuePosition, { passive:true });
    });
    if (window.ResizeObserver) {
        resizeObserver = new ResizeObserver(queuePosition);
        resizeObserver.observe(anchor);
    }

    function escText(v) { return String(v == null ? '' : v); }

    function initials(name) {
        var s = escText(name).trim();
        return (s ? s.slice(0, 2) : '?').toUpperCase();
    }

    function chip(text, cls) {
        var el = document.createElement('span');
        el.className = 'tn-chip' + (cls ? ' ' + cls : '');
        el.textContent = text;
        return el;
    }

    function kv(label, value) {
        var dt = document.createElement('dt');
        dt.textContent = label;
        var dd = document.createElement('dd');
        dd.textContent = escText(value) || '—';
        ctxRows.appendChild(dt);
        ctxRows.appendChild(dd);
    }

    function renderSelected(row) {
        hidden.value = row.id;
        document.getElementById('tnAvatar').textContent = initials(row.full_name || row.username);
        document.getElementById('tnSelName').textContent = row.full_name || row.username || ('Customer #' + row.id);
        document.getElementById('tnSelSub').textContent =
            '@' + escText(row.username || row.id) + (row.phone ? '  ·  ' + escText(row.phone) : '');
        selected.classList.add('open');
        ctx.classList.add('open');
        hint.textContent = 'Customer linked to this ticket.';
        input.value = '';
        input.placeholder = 'Search again to change customer…';

        ctxRows.textContent = '';
        ctxChips.textContent = '';
        kv('Username', row.username);
        kv('Phone', row.phone);
        kv('Email', row.email);
        kv('Plan', row.plan_name);
        kv('Branch', row.branch_name);
        kv('Expires', row.expiry ? String(row.expiry).slice(0, 10) : '');

        ctxChips.appendChild(chip(
            (row.status ? String(row.status) : 'unknown').toUpperCase(),
            /active/i.test(String(row.status)) ? 'tn-chip--ok' : 'tn-chip--warn'
        ));
        if (row.is_online == 1 || row.is_online === '1') {
            var c = chip('Online now', 'tn-chip--ok');
            var ic = document.createElement('i');
            ic.className = 'fa fa-circle';
            ic.style.fontSize = '7px';
            c.insertBefore(ic, c.firstChild);
            ctxChips.appendChild(c);
        }
        if (row.branch_name) ctxChips.appendChild(chip(escText(row.branch_name)));
    }

    function closeResults() {
        results.classList.remove('open');
        results.style.visibility = '';
        results.textContent = '';
        input.setAttribute('aria-expanded', 'false');
        rows = [];
        activeIndex = -1;
    }

    function showMessage(text) {
        results.textContent = '';
        var d = document.createElement('div');
        d.className = 'ts-picker-empty';
        d.textContent = text;
        results.appendChild(d);
        openResults();
    }

    function highlight(i) {
        var items = results.querySelectorAll('.ts-result');
        if (!items.length) return;
        activeIndex = (i + items.length) % items.length;
        for (var k = 0; k < items.length; k++) {
            items[k].style.background = (k === activeIndex)
                ? 'var(--bg-table-row-alt,rgba(100,116,139,.08))' : '';
        }
        items[activeIndex].focus();
    }

    function renderResults(list) {
        results.textContent = '';
        rows = list;
        activeIndex = -1;
        if (!list.length) { showMessage('No customers found. Try a phone number or user code.'); return; }

        list.forEach(function (row, i) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ts-result';
            btn.setAttribute('role', 'option');
            btn.dataset.index = String(i);

            var left = document.createElement('div');
            var b = document.createElement('b');
            b.textContent = row.full_name || row.username || ('Customer #' + row.id);
            var small = document.createElement('span');
            var bits = ['@' + escText(row.username || row.id)];
            if (row.phone) bits.push(escText(row.phone));
            if (row.branch_name) bits.push(escText(row.branch_name));
            small.textContent = bits.join('  ·  ');
            left.appendChild(b);
            left.appendChild(small);

            var right = document.createElement('span');
            right.className = 'ts-pill ' + (/active/i.test(String(row.status)) ? 'ts-low' : 'ts-medium');
            right.textContent = (row.is_online == 1 || row.is_online === '1')
                ? 'Online' : escText(row.status || 'unknown');

            btn.appendChild(left);
            btn.appendChild(right);
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                renderSelected(row);
                closeResults();
            });
            results.appendChild(btn);
        });
        openResults();
    }

    function search(q) {
        var mine = ++seq;
        fetch('search_customers.php?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (mine !== seq) return;
                renderResults(Array.isArray(data) ? data : []);
            })
            .catch(function () {
                if (mine !== seq) return;
                showMessage('Search is unavailable right now. Please try again.');
            });
    }

    input.addEventListener('input', function () {
        var q = input.value.trim();
        clearTimeout(timer);
        if (q.length < 2) { closeResults(); return; }
        showMessage('Searching…');
        timer = setTimeout(function () { search(q); }, 220);
    });

    /* Keyboard listeners live on both the input and the portalled list, so
       arrow-key navigation keeps working after focus moves to a result. */
    function pickerKeydown(e) {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            highlight(activeIndex + 1);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            highlight(activeIndex - 1);
        } else if (e.key === 'Enter' && results.classList.contains('open')) {
            e.preventDefault();
            var idx = activeIndex;
            if (idx < 0 && e.target && e.target.dataset && e.target.dataset.index !== undefined) {
                idx = parseInt(e.target.dataset.index, 10);
            }
            if (idx >= 0 && rows[idx]) {
                renderSelected(rows[idx]);
                closeResults();
                input.focus();
            }
        } else if (e.key === 'Escape') {
            e.preventDefault();
            closeResults();
            input.focus();
        }
    }
    input.addEventListener('keydown', pickerKeydown);
    results.addEventListener('keydown', pickerKeydown);

    document.addEventListener('click', function (e) {
        if (!picker.contains(e.target) && !results.contains(e.target)) closeResults();
    });
    document.addEventListener('focusin', function (e) {
        if (results.classList.contains('open')
            && !picker.contains(e.target) && !results.contains(e.target)) closeResults();
    });

    document.getElementById('tnChange').addEventListener('click', function () {
        hidden.value = '0';
        selected.classList.remove('open');
        ctx.classList.remove('open');
        hint.textContent = 'Type at least 2 characters. Online customers appear first.';
        input.placeholder = 'Name, username, phone, email or user code…';
        input.focus();
    });

    var assignMe = document.getElementById('tnAssignMe');
    if (assignMe) assignMe.addEventListener('click', function () { assignee.value = 'me'; });

    /* Subject picker: "Other" reveals a free-text field; a catalogued
       subject also suggests its configured priority. The wipe flag keeps a
       re-posted custom value intact on initial load. */
    function syncSubject(wipeCustom) {
        var isCustom = subjectSel.value === 'custom';
        customWrap.classList.toggle('open', isCustom);
        if (isCustom) customInput.setAttribute('required', 'required');
        else customInput.removeAttribute('required');
        if (wipeCustom && !isCustom) customInput.value = '';
    }

    function suggestPriority() {
        prioritySuggest.textContent = '';
        var opt = subjectSel.options[subjectSel.selectedIndex];
        var p = (opt && opt.dataset && opt.dataset.priority) ? opt.dataset.priority : '';
        if (!p) return;
        var radio = form.querySelector('input[name="priority"][value="' + p + '"]');
        if (radio) radio.checked = true;
        prioritySuggest.textContent =
            'Suggested priority for this subject: ' + p + ' — you can still change it below.';
    }

    syncSubject(false);
    subjectSel.addEventListener('change', function () {
        syncSubject(true);
        suggestPriority();
    });

    /* Restore a prefilled / re-posted customer without a second lookup. */
    var initial = <?= json_encode($selectedCustomer, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (initial && initial.id) renderSelected(initial);

    form.addEventListener('submit', function (e) {
        if (!hidden.value || parseInt(hidden.value, 10) <= 0) {
            e.preventDefault();
            input.focus();
            hint.textContent = 'Choose a customer from the search results before creating the ticket.';
            hint.style.color = '#dc2626';
            return;
        }
        var subjectOk = subjectSel.value !== ''
            && (subjectSel.value !== 'custom' || customInput.value.trim() !== '');
        if (!subjectOk || !document.getElementById('tnMessage').value.trim()) {
            e.preventDefault();
            hint.textContent = 'Please choose a subject and write a message.';
            hint.style.color = '#dc2626';
        }
    });
})();
</script>

<?php include 'includes/footer.php'; ?>
