<?php
/**
 * plans.php — Internet Plans, single Add/Edit popup modal.
 *
 * Same pattern as branches.php / nas.php / olt.php / splitters.php:
 *   - one modal, one save handler, hidden id=0 means "Add"
 *   - ?edit=N deep link opens the popup prefilled
 *   - failed saves re-render inline and reopen with the typed values intact
 *   - delete is POST + CSRF and refuses plans still used by customers
 *   - row JSON is built per row, so every Edit popup shows ITS OWN prices
 *     (the old page reused loop variables and showed the last plan's prices)
 */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/entity_modal.php';
csrf_verify();

$page_title = "Internet Plans";
$active     = "plans";

requireView('plans');

$msg      = '';
$msg_type = 'success';
$form     = null;   // when set, the popup reopens prefilled on DOMContentLoaded

$RESET_OPTIONS = ['monthly', 'weekly', 'daily'];

/**
 * Normalize one DB row into the plain object the shared modal JS expects.
 * Used for BOTH the per-row Edit JSON and the ?edit=N deep link, which is
 * what guarantees the correct prices in every popup.
 */
if (!function_exists('plan_form_data')) {
function plan_form_data(array $p): array
{
    $one = ($p['price_1m'] !== null && $p['price_1m'] !== '')
        ? (float)$p['price_1m'] : (float)($p['price'] ?? 0);

    return [
        'id'        => (int)$p['id'],
        'name'      => (string)($p['name'] ?? ''),
        'speed'     => (string)($p['speed'] ?? ''),
        'validity'  => (int)($p['validity'] ?? 30),
        'price_1m'  => (string)$one,
        'price_3m'  => $p['price_3m']  !== null ? (string)(float)$p['price_3m']  : '',
        'price_6m'  => $p['price_6m']  !== null ? (string)(float)$p['price_6m']  : '',
        'price_12m' => $p['price_12m'] !== null ? (string)(float)$p['price_12m'] : '',
        'fup_reset' => (string)($p['fup_reset'] ?? 'monthly'),
        'fup1_limit' => (int)($p['fup1_limit'] ?? 0),
        'fup1_speed' => (string)($p['fup1_speed'] ?? ''),
        'fup2_limit' => (int)($p['fup2_limit'] ?? 0),
        'fup2_speed' => (string)($p['fup2_speed'] ?? ''),
        'fup3_limit' => (int)($p['fup3_limit'] ?? 0),
        'fup3_speed' => (string)($p['fup3_speed'] ?? ''),
    ];
}
}

/* ══════════════════════════════════════════════════════════
   SAVE (add or update) — one handler, id 0 = create
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['save_plan'])) {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) { requireEdit('plans'); } else { requireAdd('plans'); }

    $reset_raw = (string)($_POST['fup_reset'] ?? 'monthly');
    $d = [
        'id'         => $id,
        'name'       => trim((string)($_POST['name'] ?? '')),
        'speed'      => trim((string)($_POST['speed'] ?? '')),
        'validity'   => (int)($_POST['validity'] ?? 30),
        'price_1m'   => trim((string)($_POST['price_1m'] ?? '')),
        'price_3m'   => trim((string)($_POST['price_3m'] ?? '')),
        'price_6m'   => trim((string)($_POST['price_6m'] ?? '')),
        'price_12m'  => trim((string)($_POST['price_12m'] ?? '')),
        'fup_reset'  => in_array($reset_raw, $RESET_OPTIONS, true) ? $reset_raw : 'monthly',
        'fup1_limit' => (int)($_POST['fup1_limit'] ?? 0),
        'fup1_speed' => trim((string)($_POST['fup1_speed'] ?? '')),
        'fup2_limit' => (int)($_POST['fup2_limit'] ?? 0),
        'fup2_speed' => trim((string)($_POST['fup2_speed'] ?? '')),
        'fup3_limit' => (int)($_POST['fup3_limit'] ?? 0),
        'fup3_speed' => trim((string)($_POST['fup3_speed'] ?? '')),
    ];
    $form = $d;   // keep typed values if anything below fails

    $fail = null;
    if ($d['name'] === '' || $d['speed'] === '') {
        $fail = 'Plan Name and Speed are required.';
    } elseif (strlen($d['name']) > 50 || strlen($d['speed']) > 50) {
        $fail = 'Plan Name and Speed must be 50 characters or fewer.';
    } elseif (!is_numeric($d['price_1m']) || (float)$d['price_1m'] <= 0) {
        $fail = 'The 1 Month price must be a number greater than zero.';
    } elseif ($d['validity'] < 1) {
        $fail = 'Validity must be at least 1 day.';
    } else {
        foreach (['price_3m' => '3 Months', 'price_6m' => '6 Months', 'price_12m' => '12 Months'] as $k => $lbl) {
            if ($d[$k] !== '' && (!is_numeric($d[$k]) || (float)$d[$k] < 0)) {
                $fail = $lbl . ' price must be a positive number, or blank.';
                break;
            }
        }
        foreach (['fup1_speed', 'fup2_speed', 'fup3_speed'] as $k) {
            if (strlen($d[$k]) > 20) {
                $fail = 'FUP speeds must be 20 characters or fewer.';
                break;
            }
        }
    }

    /* No unique index on plans.name — enforce it here before MySQL complains. */
    if ($fail === null) {
        $chk = $conn->prepare("SELECT id FROM plans WHERE LOWER(name)=LOWER(?) AND id <> ? LIMIT 1");
        $chk->bind_param('si', $d['name'], $id);
        $chk->execute();
        if ($chk->get_result()->fetch_assoc()) {
            $fail = 'A plan named "' . $d['name'] . '" already exists. Pick a different name.';
        }
    }

    if ($fail === null) {
        /* `price` mirrors the 1-month price for older code that still reads it. */
        $one = (float)$d['price_1m'];
        $opt = function (string $v) { return $v !== '' ? (float)$v : null; };

        $cols = [
            'name'       => [$d['name'], 's'],
            'speed'      => [$d['speed'], 's'],
            'price'      => [$one, 'd'],
            'price_1m'   => [$one, 'd'],
            'validity'   => [$d['validity'], 'i'],
            'fup_reset'  => [$d['fup_reset'], 's'],
            'price_3m'   => [$opt($d['price_3m']), 'd'],
            'price_6m'   => [$opt($d['price_6m']), 'd'],
            'price_12m'  => [$opt($d['price_12m']), 'd'],
            'fup1_limit' => [$d['fup1_limit'], 'i'],
            'fup1_speed' => [$d['fup1_speed'], 's'],
            'fup2_limit' => [$d['fup2_limit'], 'i'],
            'fup2_speed' => [$d['fup2_speed'], 's'],
            'fup3_limit' => [$d['fup3_limit'], 'i'],
            'fup3_speed' => [$d['fup3_speed'], 's'],
        ];

        if ($id > 0) {
            $sql = 'UPDATE plans SET '
                 . implode(', ', array_map(fn($k) => "$k=?", array_keys($cols)))
                 . ' WHERE id=?';
            $cols['__id'] = [$id, 'i'];
            $act = 'updated';
        } else {
            $sql = 'INSERT INTO plans (' . implode(', ', array_keys($cols)) . ') VALUES ('
                 . implode(', ', array_fill(0, count($cols), '?')) . ')';
            $act = 'added';
        }

        $stmt = $conn->prepare($sql);
        if ($stmt === false) {
            $fail = 'Could not prepare the save: ' . $conn->error;
        } else {
            $types = ''; $vals = [];
            foreach ($cols as $pair) { $types .= $pair[1]; $vals[] = $pair[0]; }
            $args = [&$types];
            foreach ($vals as $k => $v) $args[] = &$vals[$k];
            call_user_func_array([$stmt, 'bind_param'], $args);

            if ($stmt->execute()) {
                header('Location: plans.php?ok=' . $act);
                exit;
            }
            $fail = 'Could not save the plan: ' . $stmt->error;
        }
    }

    $msg      = $fail;
    $msg_type = 'danger';
}

/* ══════════════════════════════════════════════════════════
   DELETE (POST + CSRF — was an unguarded GET link before)
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['delete_plan'])) {
    requireDelete('plans');
    $id = (int)($_POST['id'] ?? 0);

    $in_use = (int)($conn->query("SELECT COUNT(*) c FROM customers WHERE plan_id=$id")->fetch_assoc()['c'] ?? 0);
    if ($in_use > 0) {
        header('Location: plans.php?err=inuse&n=' . $in_use);
        exit;
    }
    $conn->query("DELETE FROM plans WHERE id=$id");
    header('Location: plans.php?ok=deleted');
    exit;
}

/* Flash messages — never clobber a save error */
if ($msg === '') {
    if (isset($_GET['ok'])) {
        $ok  = is_string($_GET['ok']) ? $_GET['ok'] : '';
        $map = [
            'added'   => 'Plan added successfully.',
            'updated' => 'Plan updated successfully.',
            'deleted' => 'Plan deleted.',
        ];
        $msg = $map[$ok] ?? 'Done.';
    } elseif (isset($_GET['err'])) {
        $msg_type = 'danger';
        $msg = $_GET['err'] === 'inuse'
            ? 'This plan still has ' . (int)($_GET['n'] ?? 0) . ' customer(s) attached. Move them first.'
            : 'Could not complete that action. Please try again.';
    }
}

/* ── Data ── */
$rows = [];
$res = $conn->query("
    SELECT p.*, (SELECT COUNT(*) FROM customers WHERE plan_id=p.id) AS customer_count
    FROM plans p ORDER BY p.price ASC, p.name ASC
");
while ($r = $res->fetch_assoc()) $rows[] = $r;

/* ?edit=N opens the popup prefilled */
if (!$form && isset($_GET['edit']) && canEdit('plans')) {
    $eid = (int)$_GET['edit'];
    foreach ($rows as $p) {
        if ((int)$p['id'] === $eid) { $form = plan_form_data($p); break; }
    }
}

$show_actions = canEdit('plans') || canDelete('plans');
$total     = count($rows);
$with_fup  = 0;
$assigned  = 0;
$with_long = 0;
foreach ($rows as $p) {
    if ($p['fup1_limit'] > 0 || $p['fup2_limit'] > 0 || $p['fup3_limit'] > 0) $with_fup++;
    $assigned += (int)$p['customer_count'];
    if ($p['price_12m'] !== null) $with_long++;
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';

entity_modal_css();
?>
<style>
/* Plans-specific bits on top of the shared em-* chrome */
.pl-tname { font-weight:700;font-size:13px;color:var(--ds-ink);display:flex;align-items:center;gap:8px;line-height:1.3; }
.pl-tname .dot { width:8px;height:8px;border-radius:50%;flex-shrink:0; }
.pl-tid { font-size:10.5px;color:var(--ds-ink-3);font-weight:600;margin-top:2px; }
.pl-speed-chip { display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:7px;
    background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);font-size:11.5px;font-weight:700;white-space:nowrap; }
.pl-price { font-weight:700;font-variant-numeric:tabular-nums;white-space:nowrap; }
.pl-price.none { color:var(--ds-ink-3);font-weight:500; }
.pl-fup-badge { display:inline-flex;align-items:center;padding:1px 7px;border-radius:20px;font-size:10px;font-weight:700;white-space:nowrap; }
.fup1-b { background:var(--ds-brand-soft);color:var(--ds-brand-active); } .fup2-b { background:var(--ds-success-soft);color:var(--ds-success); } .fup3-b { background:var(--ds-warning-soft);color:var(--ds-warning); }
.reset-badge { display:inline-flex;align-items:center;gap:4px;background:color-mix(in srgb, var(--ds-violet) 10%, transparent);color:var(--ds-violet);padding:1px 7px;border-radius:10px;font-size:10px;font-weight:700; }
.pl-fup-none { color:var(--ds-ink-3);font-size:11.5px; }
.pl-cust-chip2 { display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:20px;
    background:var(--bg-table-row-alt,var(--ds-surface-2));border:1px solid var(--ds-line);
    font-size:11.5px;font-weight:700;color:var(--ds-ink-2);white-space:nowrap; }
.pl-empty { text-align:center;padding:50px 20px;color:var(--ds-ink-3); }
.pl-empty i { font-size:44px;display:block;margin-bottom:14px;color:var(--ds-line-strong); }
.pl-sec-note { font-size:11px;color:var(--ds-ink-3);margin:-6px 0 0; }
</style>

<div class="main" role="main">
<div class="table-box em-wrap" style="max-width:1300px;">

    <div class="em-page-head">
        <div>
            <h2><i class="fa fa-list-check" style="color:var(--ds-brand);"></i> Internet Plans</h2>
            <p>Manage plans with multi-period pricing and FUP policies.</p>
        </div>
        <div class="em-head-acts">
            <a href="plan_items.php" class="btn btn-secondary" style="text-decoration:none;"><i class="fa fa-box" style="color:var(--ds-violet);"></i> One-Time Items</a>
            <a href="fup_test.php" class="btn btn-secondary" style="text-decoration:none;"><i class="fa fa-vial" style="color:var(--ds-success);"></i> Test FUP</a>
            <?php if (canAdd('plans')): ?>
            <button class="btn btn-primary" onclick="openEntityModal()">
                <i class="fa fa-plus"></i> Add New Plan
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($msg): ?>
    <div class="em-flash <?= $msg_type === 'success' ? 'ok' : 'err' ?>">
        <i class="fa fa-<?= $msg_type === 'success' ? 'circle-check' : 'circle-exclamation' ?>"></i>
        <?= htmlspecialchars($msg) ?>
    </div>
    <?php endif; ?>

    <div class="em-stats">
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand);"><i class="fa fa-list-check"></i></div>
            <div><div class="em-stat-val"><?= $total ?></div><div class="em-stat-lbl">Total Plans</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-users"></i></div>
            <div><div class="em-stat-val"><?= number_format($assigned) ?></div><div class="em-stat-lbl">Assigned Customers</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);"><i class="fa fa-chart-bar"></i></div>
            <div><div class="em-stat-val"><?= $with_fup ?></div><div class="em-stat-lbl">FUP Enabled</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-violet) 12%, transparent);color:var(--ds-violet);"><i class="fa fa-calendar"></i></div>
            <div><div class="em-stat-val"><?= $with_long ?></div><div class="em-stat-lbl">12-Month Price Set</div></div>
        </div>
    </div>

    <div class="em-card">
        <div class="em-card-head">
            <h3><i class="fa fa-table-list" style="color:var(--ds-brand);"></i> Plan List</h3>
            <div class="spacer em-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="text" id="planFilter" placeholder="Search plan name, speed or ID…"
                       autocomplete="off" spellcheck="false" aria-label="Filter plans"
                       oninput="plFilter(this.value)">
            </div>
            <span class="pl-cust-chip2" id="planCount"><?= $total ?> plan<?= $total !== 1 ? 's' : '' ?></span>
        </div>
        <div style="overflow-x:auto;">
        <table class="em-table" id="planTable">
            <thead>
                <tr>
                    <th style="width:24%;">Plan</th>
                    <th>Speed</th>
                    <th style="text-align:right;">Validity</th>
                    <th style="text-align:right;">1 Month</th>
                    <th style="text-align:right;">3 Months</th>
                    <th style="text-align:right;">6 Months</th>
                    <th style="text-align:right;">12 Months</th>
                    <th>FUP</th>
                    <th style="text-align:right;">Customers</th>
                    <?php if ($show_actions): ?><th style="width:96px;text-align:right;">Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
            <tr><td colspan="<?= $show_actions ? 10 : 9 ?>" class="pl-empty">
                <i class="fa fa-list-check"></i>
                <strong style="font-size:16px;display:block;margin-bottom:6px;color:var(--text-primary);">No plans yet</strong>
                Click <strong>Add New Plan</strong> to create your first plan.
            </td></tr>
            <?php endif; ?>
            <?php
            $gradients = [['#2563eb','#7c3aed'],['#0891b2','#2563eb'],['#16a34a','#0891b2'],
                          ['#dc2626','#9333ea'],['#c2410c','#dc2626'],['#7c3aed','#db2777']];
            $jsonFlags = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;
            $gi = 0;
            foreach ($rows as $p):
                $g       = $gradients[$gi++ % count($gradients)];
                $cu      = (int)$p['customer_count'];
                $has_fup = ($p['fup1_limit'] > 0 || $p['fup2_limit'] > 0 || $p['fup3_limit'] > 0);
                $one     = (float)(($p['price_1m'] !== null && $p['price_1m'] !== '') ? $p['price_1m'] : $p['price']);
                $p3      = $p['price_3m']  !== null ? (float)$p['price_3m']  : null;
                $p6      = $p['price_6m']  !== null ? (float)$p['price_6m']  : null;
                $p12     = $p['price_12m'] !== null ? (float)$p['price_12m'] : null;
                $data    = plan_form_data($p);
                $search  = strtolower(($p['name'] ?? '') . ' ' . ($p['speed'] ?? '') . ' #' . $p['id']);
            ?>
            <tr data-search="<?= htmlspecialchars($search) ?>">
                <td>
                    <div class="pl-tname"><span class="dot" style="background:<?= $g[0] ?>;"></span><?= htmlspecialchars($p['name']) ?></div>
                    <div class="pl-tid">ID #<?= (int)$p['id'] ?></div>
                </td>
                <td><span class="pl-speed-chip"><i class="fa fa-gauge-high" style="font-size:9px;"></i><?= htmlspecialchars($p['speed']) ?></span></td>
                <td style="text-align:right;white-space:nowrap;"><?= (int)$p['validity'] ?> days</td>
                <td style="text-align:right;"><span class="pl-price <?= $one <= 0 ? 'none' : '' ?>"><?= $one > 0 ? 'Rs '.number_format($one) : '&mdash;' ?></span></td>
                <td style="text-align:right;"><span class="pl-price <?= $p3 === null ? 'none' : '' ?>"><?= $p3 !== null ? 'Rs '.number_format($p3) : '&mdash;' ?></span></td>
                <td style="text-align:right;"><span class="pl-price <?= $p6 === null ? 'none' : '' ?>"><?= $p6 !== null ? 'Rs '.number_format($p6) : '&mdash;' ?></span></td>
                <td style="text-align:right;"><span class="pl-price <?= $p12 === null ? 'none' : '' ?>"><?= $p12 !== null ? 'Rs '.number_format($p12) : '&mdash;' ?></span></td>
                <td>
                    <?php if ($has_fup): ?>
                    <span class="reset-badge" title="Auto reset <?= htmlspecialchars($p['fup_reset'] ?? 'monthly') ?>"><i class="fa fa-rotate" style="font-size:8px;"></i><?= ucfirst($p['fup_reset'] ?? 'monthly') ?></span>
                    <div style="margin-top:4px;display:flex;gap:4px;flex-wrap:wrap;">
                        <?php if ($p['fup1_limit'] > 0): ?><span class="pl-fup-badge fup1-b" title="After <?= (int)$p['fup1_limit'] ?>GB &rarr; <?= htmlspecialchars($p['fup1_speed']) ?>">FUP1 <?= (int)$p['fup1_limit'] ?>GB</span><?php endif; ?>
                        <?php if ($p['fup2_limit'] > 0): ?><span class="pl-fup-badge fup2-b" title="After <?= (int)$p['fup2_limit'] ?>GB &rarr; <?= htmlspecialchars($p['fup2_speed']) ?>">FUP2 <?= (int)$p['fup2_limit'] ?>GB</span><?php endif; ?>
                        <?php if ($p['fup3_limit'] > 0): ?><span class="pl-fup-badge fup3-b" title="After <?= (int)$p['fup3_limit'] ?>GB &rarr; <?= htmlspecialchars($p['fup3_speed']) ?>">FUP3 <?= (int)$p['fup3_limit'] ?>GB</span><?php endif; ?>
                    </div>
                    <?php else: ?>
                    <span class="pl-fup-none">Disabled</span>
                    <?php endif; ?>
                </td>
                <td style="text-align:right;">
                    <?php if ($cu > 0): ?><span class="pl-cust-chip2"><i class="fa fa-user" style="font-size:9px;"></i><?= number_format($cu) ?></span>
                    <?php else: ?><span class="pl-fup-none">&mdash;</span><?php endif; ?>
                </td>
                <?php if ($show_actions): ?>
                <td>
                    <div class="em-acts">
                        <?php if (canEdit('plans')): ?>
                        <button class="em-ib edit" title="Edit plan"
                            onclick='openEntityModal(<?= json_encode($data, $jsonFlags) ?>)'>
                            <i class="fa fa-pen"></i>
                        </button>
                        <?php endif; ?>
                        <?php if (canDelete('plans')): ?>
                        <form method="post" action="plans.php" style="margin:0;"
                            onsubmit='return confirm(<?= json_encode('Delete plan "' . ($p['name'] ?? '') . '"? This cannot be undone.', $jsonFlags) ?>)'>
                            <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <button type="submit" name="delete_plan" class="em-ib del" title="Delete plan">
                                <i class="fa fa-trash"></i>
                            </button>
                            <?php echo csrf_field(); ?>
                        </form>
                        <?php endif; ?>
                    </div>
                </td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

</div><!-- /em-wrap -->
</div><!-- /main -->

<!-- ══════════════ ADD / EDIT MODAL (single, shared) ══════════════ -->
<div class="em-modal" id="planModal" onclick="if(event.target===this)closeEntityModal()">
    <div class="em-modal-box">
        <div class="em-modal-head">
            <h3><i class="fa fa-list-check" style="color:var(--ds-brand);"></i> <span id="planModalTitle">Add New Plan</span></h3>
            <button class="em-modal-x" onclick="closeEntityModal()" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="plans.php" id="planForm">
            <div class="em-modal-body">
                <input type="hidden" name="id" id="f_id" value="0">

                <div class="em-sec">Plan Details</div>
                <div class="em-row3">
                    <div class="em-field">
                        <label>Plan Name <span class="req">*</span></label>
                        <input type="text" name="name" id="f_name" class="em-inp" required maxlength="50" placeholder="e.g. FTTH 100 Mbps">
                    </div>
                    <div class="em-field">
                        <label>Speed <span class="req">*</span></label>
                        <input type="text" name="speed" id="f_speed" class="em-inp" required maxlength="50" placeholder="100M/100M">
                    </div>
                    <div class="em-field">
                        <label>Validity (Days)</label>
                        <input type="number" name="validity" id="f_validity" class="em-inp" min="1" data-default="30">
                    </div>
                </div>

                <div class="em-sec">Pricing per Period (Rs)</div>
                <p class="pl-sec-note">Leave an optional period blank and the billing code falls back to 1 Month &times; number of months.</p>
                <div class="em-row2">
                    <div class="em-field">
                        <label>1 Month <span class="req">*</span></label>
                        <input type="number" name="price_1m" id="f_price_1m" class="em-inp" required min="0" step="0.01" placeholder="1500">
                    </div>
                    <div class="em-field">
                        <label>3 Months</label>
                        <input type="number" name="price_3m" id="f_price_3m" class="em-inp" min="0" step="0.01" placeholder="blank = 3 &times; 1M">
                    </div>
                    <div class="em-field">
                        <label>6 Months</label>
                        <input type="number" name="price_6m" id="f_price_6m" class="em-inp" min="0" step="0.01" placeholder="blank = 6 &times; 1M">
                    </div>
                    <div class="em-field">
                        <label>12 Months</label>
                        <input type="number" name="price_12m" id="f_price_12m" class="em-inp" min="0" step="0.01" placeholder="blank = 12 &times; 1M">
                    </div>
                </div>

                <div class="em-sec">Fair Usage Policy (FUP)</div>
                <div class="em-row3">
                    <div class="em-field">
                        <label>FUP Reset Period</label>
                        <select name="fup_reset" id="f_fup_reset" class="em-inp" data-default="monthly">
                            <?php foreach ($RESET_OPTIONS as $fr): ?>
                            <option value="<?= $fr ?>"><?= ucfirst($fr) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="em-field">
                        <label>FUP1 Limit (GB)</label>
                        <input type="number" name="fup1_limit" id="f_fup1_limit" class="em-inp" min="0" data-default="0">
                    </div>
                    <div class="em-field">
                        <label>FUP1 Speed</label>
                        <input type="text" name="fup1_speed" id="f_fup1_speed" class="em-inp" maxlength="20" placeholder="50M/50M">
                    </div>
                    <div class="em-field">
                        <label>FUP2 Limit (GB)</label>
                        <input type="number" name="fup2_limit" id="f_fup2_limit" class="em-inp" min="0" data-default="0">
                    </div>
                    <div class="em-field">
                        <label>FUP2 Speed</label>
                        <input type="text" name="fup2_speed" id="f_fup2_speed" class="em-inp" maxlength="20" placeholder="20M/20M">
                    </div>
                    <div class="em-field">
                        <label>FUP3 Limit (GB)</label>
                        <input type="number" name="fup3_limit" id="f_fup3_limit" class="em-inp" min="0" data-default="0">
                    </div>
                    <div class="em-field">
                        <label>FUP3 Speed</label>
                        <input type="text" name="fup3_speed" id="f_fup3_speed" class="em-inp" maxlength="20" placeholder="5M/5M">
                    </div>
                </div>
            </div>
            <div class="em-modal-foot">
                <button type="submit" name="save_plan" class="btn btn-primary" id="planSaveBtn">
                    <i class="fa fa-plus"></i> Add Plan
                </button>
                <button type="button" class="btn btn-secondary" onclick="closeEntityModal()">
                    <i class="fa fa-xmark"></i> Cancel
                </button>
                <?php echo csrf_field(); ?>
            </div>
        </form>
    </div>
</div>

<?php
entity_modal_js([
    'modal'     => 'planModal',
    'form'      => 'planForm',
    'title'     => 'planModalTitle',
    'save'      => 'planSaveBtn',
    'idField'   => 'f_id',
    'fields'    => [
        'name'       => 'f_name',
        'speed'      => 'f_speed',
        'validity'   => 'f_validity',
        'price_1m'   => 'f_price_1m',
        'price_3m'   => 'f_price_3m',
        'price_6m'   => 'f_price_6m',
        'price_12m'  => 'f_price_12m',
        'fup_reset'  => 'f_fup_reset',
        'fup1_limit' => 'f_fup1_limit',
        'fup1_speed' => 'f_fup1_speed',
        'fup2_limit' => 'f_fup2_limit',
        'fup2_speed' => 'f_fup2_speed',
        'fup3_limit' => 'f_fup3_limit',
        'fup3_speed' => 'f_fup3_speed',
    ],
    'addTitle'  => 'Add New Plan',
    'editTitle' => 'Edit Plan: ',
    'labelKey'  => 'name',
    'addLabel'  => '<i class="fa fa-plus"></i> Add Plan',
    'editLabel' => '<i class="fa fa-floppy-disk"></i> Update Plan',
    'focus'     => 'f_name',
    'table'     => 'planTable',
]);
?>

<script>
/* Live filter, with a running count (shared emFilterRows does not update labels). */
function plFilter(q) {
    q = (q || '').toLowerCase().trim();
    var rows  = document.querySelectorAll('#planTable tbody tr[data-search]');
    var shown = 0;
    rows.forEach(function (tr) {
        var hit = !q || (tr.dataset.search.indexOf(q) !== -1) || (tr.textContent.toLowerCase().indexOf(q) !== -1);
        tr.style.display = hit ? '' : 'none';
        if (hit) shown++;
    });
    var label = document.getElementById('planCount');
    if (label) {
        label.textContent = q === ''
            ? rows.length + ' plan' + (rows.length !== 1 ? 's' : '')
            : shown + ' of ' + rows.length + ' plan' + (rows.length !== 1 ? 's' : '');
    }
}
document.addEventListener('keydown', function (e) {
    var box = document.getElementById('planFilter');
    if (box && e.key === 'Escape' && document.activeElement === box) { box.value = ''; plFilter(''); }
});
</script>

<?php if ($form): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    openEntityModal(<?= json_encode($form, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
});
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
