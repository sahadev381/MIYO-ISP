<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

requireView('branches');

$page_title = "Branches";
$active     = "branches";

$msg = '';
$msg_type = 'success';
$form = null;   /* posted values to re-open the modal with, after a failed save */

/* ══════════════════════════════════════════════════════════
   SAVE (add or update) — one handler, branch_id 0 = create
══════════════════════════════════════════════════════════ */
if (isset($_POST['save_branch'])) {
    $id = (int)($_POST['branch_id'] ?? 0);
    if ($id > 0) { requireEdit('branches'); } else { requireAdd('branches'); }

    $name    = trim($_POST['name'] ?? '');
    $code    = trim($_POST['code'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $status  = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';

    /* keep the user's typing so the modal can reopen filled in */
    $form = [
        'id' => $id, 'name' => $name, 'code' => $code,
        'address' => $address, 'phone' => $phone, 'status' => $status,
    ];

    $fail = null;
    if ($name === '' || $code === '') {
        $fail = 'Branch name and code are both required.';
    } else {
        /* code is UNIQUE — catch it before MySQL throws */
        $code_s = $conn->real_escape_string($code);
        $dupe = $conn->query("SELECT id FROM branches WHERE code='$code_s' AND id <> $id LIMIT 1")->fetch_assoc();
        if ($dupe) $fail = 'That branch code is already in use (' . $code . '). Pick a different one.';
    }

    if ($fail === null) {
        if ($id > 0) {
            $stmt = $conn->prepare("UPDATE branches SET name=?, code=?, address=?, phone=?, status=? WHERE id=?");
            $stmt->bind_param('sssssi', $name, $code, $address, $phone, $status, $id);
            $ok  = $stmt->execute();
            $act = 'updated';
        } else {
            $stmt = $conn->prepare("INSERT INTO branches (name, code, address, phone, status) VALUES (?,?,?,?,?)");
            $stmt->bind_param('sssss', $name, $code, $address, $phone, $status);
            $ok  = $stmt->execute();
            $act = 'added';
        }
        if ($ok) {
            header('Location: branches.php?ok=' . $act);
            exit;
        }
        $fail = 'Could not save the branch. Please try again.';
    }

    $msg = $fail;
    $msg_type = 'danger';
}

/* ══════════════════════════════════════════════════════════
   DELETE
══════════════════════════════════════════════════════════ */
if (isset($_POST['delete_branch'])) {
    requireDelete('branches');
    $id = (int)($_POST['branch_id'] ?? 0);

    /* Refuse to orphan admins/customers that point at this branch */
    $used = 0;
    foreach (['customers', 'admins'] as $tbl) {
        $has = $conn->query("SHOW COLUMNS FROM `$tbl` LIKE 'branch_id'")->num_rows;
        if ($has) {
            $c = $conn->query("SELECT COUNT(*) c FROM `$tbl` WHERE branch_id=$id")->fetch_assoc()['c'] ?? 0;
            $used += (int)$c;
        }
    }
    if ($used > 0) {
        header('Location: branches.php?err=inuse&n=' . $used);
        exit;
    }

    $conn->query("DELETE FROM branches WHERE id=$id");
    header('Location: branches.php?ok=deleted');
    exit;
}

/* Flash messages (PRG). Never let a stale ?ok= clobber a save error. */
if ($msg === '') {
    if (isset($_GET['ok'])) {
        $map = [
            'added'   => 'Branch created successfully.',
            'updated' => 'Branch updated successfully.',
            'deleted' => 'Branch deleted.',
        ];
        $msg = $map[$_GET['ok']] ?? 'Done.';
    } elseif (isset($_GET['err'])) {
        $msg_type = 'danger';
        if ($_GET['err'] === 'inuse') {
            $msg = 'This branch still has ' . (int)($_GET['n'] ?? 0) . ' admin/customer record(s) attached. Move them first.';
        } else {
            $msg = 'Could not complete that action. Please try again.';
        }
    }
}

/* ── Data ── */
$branches = [];
$res = $conn->query("SELECT * FROM branches ORDER BY name ASC");
while ($r = $res->fetch_assoc()) $branches[] = $r;

/* ?edit=N opens the modal prefilled (also used by the legacy branch_edit.php) */
if (!$form && isset($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    foreach ($branches as $b) {
        if ((int)$b['id'] === $eid) {
            $form = [
                'id'      => (int)$b['id'],
                'name'    => $b['name'],
                'code'    => $b['code'],
                'address' => $b['address'] ?? '',
                'phone'   => $b['phone'] ?? '',
                'status'  => $b['status'],
            ];
            break;
        }
    }
}

/* customer count per branch */
$cust_by_branch = [];
$cr = $conn->query("SELECT branch_id, COUNT(*) c FROM customers GROUP BY branch_id");
while ($r = $cr->fetch_assoc()) $cust_by_branch[(int)$r['branch_id']] = (int)$r['c'];

$total   = count($branches);
$activeN = 0;
$inactiveN = 0;
$totalCust = 0;
foreach ($branches as $b) {
    if ($b['status'] === 'active') $activeN++; else $inactiveN++;
    $totalCust += $cust_by_branch[(int)$b['id']] ?? 0;
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>

.br-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:14px; margin-bottom:20px; }
.br-stat { display:flex; align-items:center; gap:13px; padding:15px 18px; background:var(--ds-surface);
    border:1px solid var(--ds-line); border-radius:13px; box-shadow:var(--ds-shadow-sm); }
.br-stat-ic { width:40px; height:40px; border-radius:11px; display:flex; align-items:center; justify-content:center; font-size:15px; flex-shrink:0; }
.br-stat-val { font-size:20px; font-weight:800; color:var(--ds-ink); line-height:1.1; }
.br-stat-lbl { font-size:11px; font-weight:600; color:var(--ds-ink-3); text-transform:uppercase; letter-spacing:.4px; }

.br-card { background:var(--ds-surface); border:1px solid var(--ds-line); border-radius:14px; overflow:hidden; box-shadow:var(--ds-shadow-sm); }
.br-card-head { display:flex; align-items:center; gap:12px; padding:14px 18px; border-bottom:1px solid var(--ds-line);
    background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 6%, transparent), transparent); flex-wrap:wrap; }
.br-card-head h3 { margin:0; font-size:15px; color:var(--ds-ink); display:flex; align-items:center; gap:9px; }

.br-search { margin-left:auto; position:relative; }
.br-search input { padding:8px 12px 8px 32px; border-radius:9px; border:1.5px solid var(--ds-line);
    background:var(--ds-surface-2); color:var(--ds-ink); font-size:12.5px; width:230px; font-family:inherit; }
.br-search i { position:absolute; left:11px; top:50%; transform:translateY(-50%); font-size:12px; color:var(--ds-ink-3); }

.br-table { width:100%; border-collapse:collapse; }
.br-table thead th { text-align:left; padding:11px 16px; font-size:11px; font-weight:800; text-transform:uppercase;
    letter-spacing:.5px; color:var(--ds-ink-3); background:var(--ds-table-stripe); border-bottom:1px solid var(--ds-line); white-space:nowrap; }
.br-table tbody td { padding:12px 16px; font-size:13px; color:var(--ds-ink); border-bottom:1px solid var(--ds-line); vertical-align:middle; }
.br-table tbody tr:last-child td { border-bottom:none; }
.br-table tbody tr:hover { background:var(--ds-table-hover); }

.br-code { font-family:ui-monospace,monospace; font-size:11.5px; font-weight:700; padding:2px 8px; border-radius:6px;
    background:color-mix(in srgb, var(--ds-brand) 10%, transparent); color:var(--ds-brand); border:1px solid color-mix(in srgb, var(--ds-brand) 18%, transparent); }
.br-pill { display:inline-flex; align-items:center; gap:5px; padding:3px 10px; border-radius:20px; font-size:11px; font-weight:700; }
.br-pill.on  { background:color-mix(in srgb, var(--ds-success) 12%, transparent); color:var(--ds-success); border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent); }
.br-pill.off { background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent); color:var(--ds-ink-3); border:1px solid color-mix(in srgb, var(--ds-ink-3) 22%, transparent); }
.br-cnt { display:inline-flex; align-items:center; gap:5px; font-size:12px; color:var(--ds-ink-2); }

.br-acts { display:flex; gap:6px; }
.br-ib { width:32px; height:32px; display:inline-flex; align-items:center; justify-content:center; border-radius:8px;
    border:1px solid transparent; cursor:pointer; font-size:12.5px; background:none; transition:.13s; }
.br-ib.edit { background:color-mix(in srgb, var(--ds-brand) 10%, transparent); color:var(--ds-brand); border-color:color-mix(in srgb, var(--ds-brand) 20%, transparent); }
.br-ib.edit:hover { background:var(--ds-brand); color:var(--ds-ink-inverse); }
.br-ib.del { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); border-color:color-mix(in srgb, var(--ds-danger) 20%, transparent); }
.br-ib.del:hover { background:var(--ds-danger); color:var(--ds-ink-inverse); }

/* ── Modal ── */
.br-modal { display:none; position:fixed; inset:0; background:color-mix(in srgb, var(--ds-ink) 62%, transparent); z-index:9999;
    align-items:flex-start; justify-content:center; padding:40px 16px; overflow-y:auto; backdrop-filter:blur(2px); }
.br-modal.open { display:flex; }
.br-modal-box { background:var(--ds-surface); border:1px solid var(--ds-line); border-radius:16px;
    width:min(94vw,560px); box-shadow:0 24px 70px rgba(0,0,0,.35); overflow:hidden; }
.br-modal-head { display:flex; align-items:center; justify-content:space-between; padding:16px 22px;
    border-bottom:1px solid var(--ds-line);
    background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 10%, transparent), color-mix(in srgb, var(--ds-success) 6%, transparent)); }
.br-modal-head h3 { margin:0; font-size:15.5px; color:var(--ds-ink); display:flex; align-items:center; gap:9px; }
.br-modal-x { background:none; border:none; font-size:22px; line-height:1; color:var(--ds-ink-3); cursor:pointer; padding:0 4px; }
.br-modal-x:hover { color:var(--ds-danger); }
.br-modal-body { padding:20px 22px; display:grid; gap:14px; }
.br-modal-foot { padding:14px 22px; border-top:1px solid var(--ds-line); display:flex; gap:10px;
    background:var(--ds-table-stripe); }

.br-field label { display:block; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.5px;
    color:var(--ds-ink-3); margin-bottom:6px; }
.br-field .req { color:var(--ds-danger); }
.br-inp { width:100%; padding:9px 12px; border-radius:9px; border:1.5px solid var(--ds-line);
    background:var(--ds-surface-2); color:var(--ds-ink); font-size:13px; font-family:inherit; box-sizing:border-box; }
.br-inp:focus { outline:none; border-color:var(--ds-brand); box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-brand) 13%, transparent); }
textarea.br-inp { resize:vertical; min-height:66px; }
.br-row2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
.br-hint { font-size:11.5px; color:var(--ds-ink-3); margin-top:5px; }
</style>

<div class="main" role="main">
<div class="br-wrap">

    <div class="form-page-header" style="display:flex;justify-content:space-between;align-items:center;gap:14px;margin-bottom:20px;flex-wrap:wrap;">
        <div>
            <h2 style="margin:0;font-size:20px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
                <i class="fa fa-code-branch" style="color:var(--ds-success);"></i> Branches
            </h2>
            <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">
                Offices, zones and the customers/admins assigned to each.
            </p>
        </div>
        <?php if (canAdd('branches')): ?>
        <button class="btn btn-primary" onclick="openBranchModal()">
            <i class="fa fa-plus"></i> Add Branch
        </button>
        <?php endif; ?>
    </div>

    <?php if ($msg): ?>
    <div style="display:flex;align-items:center;gap:10px;padding:11px 16px;border-radius:10px;margin-bottom:16px;font-size:13px;
        background:<?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 9%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 9%, transparent)' ?>;
        border:1px solid <?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 28%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 28%, transparent)' ?>;
        color:<?= $msg_type === 'success' ? 'var(--ds-success)' : 'var(--ds-danger)' ?>;">
        <i class="fa fa-<?= $msg_type === 'success' ? 'circle-check' : 'circle-exclamation' ?>"></i>
        <?= htmlspecialchars($msg) ?>
    </div>
    <?php endif; ?>

    <div class="br-stats">
        <div class="br-stat">
            <div class="br-stat-ic" style="background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand);"><i class="fa fa-code-branch"></i></div>
            <div><div class="br-stat-val"><?= number_format($total) ?></div><div class="br-stat-lbl">Total Branches</div></div>
        </div>
        <div class="br-stat">
            <div class="br-stat-ic" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-circle-check"></i></div>
            <div><div class="br-stat-val"><?= number_format($activeN) ?></div><div class="br-stat-lbl">Active</div></div>
        </div>
        <div class="br-stat">
            <div class="br-stat-ic" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-circle-pause"></i></div>
            <div><div class="br-stat-val"><?= number_format($inactiveN) ?></div><div class="br-stat-lbl">Inactive</div></div>
        </div>
        <div class="br-stat">
            <div class="br-stat-ic" style="background:color-mix(in srgb, var(--ds-violet) 12%, transparent);color:var(--ds-violet);"><i class="fa fa-users"></i></div>
            <div><div class="br-stat-val"><?= number_format($totalCust) ?></div><div class="br-stat-lbl">Customers</div></div>
        </div>
    </div>

    <div class="br-card">
        <div class="br-card-head">
            <h3><i class="fa fa-list" style="color:var(--ds-success);"></i> Branch List</h3>
            <div class="br-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="text" id="brSearch" placeholder="Search name, code, phone…" oninput="filterBranches(this.value)">
            </div>
        </div>
        <div style="overflow-x:auto;">
        <table class="br-table" id="brTable">
            <thead>
            <tr>
                <th style="width:60px;">#</th>
                <th>Branch Name</th>
                <th>Code</th>
                <th>Address</th>
                <th>Phone</th>
                <th style="text-align:center;">Customers</th>
                <th>Status</th>
                <th style="width:90px;text-align:right;">Action</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$branches): ?>
            <tr><td colspan="8" style="text-align:center;padding:34px;color:var(--text-muted);">
                <i class="fa fa-code-branch" style="font-size:30px;display:block;margin-bottom:10px;color:var(--ds-line-strong);"></i>
                No branches yet. Click <strong>Add Branch</strong> to create one.
            </td></tr>
            <?php endif; ?>
            <?php foreach ($branches as $b):
                $cnt = $cust_by_branch[(int)$b['id']] ?? 0;
                $isOn = ($b['status'] === 'active');
            ?>
            <tr data-search="<?= htmlspecialchars(strtolower($b['name'] . ' ' . $b['code'] . ' ' . ($b['phone'] ?? '') . ' ' . ($b['address'] ?? ''))) ?>">
                <td style="color:var(--text-muted);font-size:12px;"><?= (int)$b['id'] ?></td>
                <td><b><?= htmlspecialchars($b['name']) ?></b></td>
                <td><span class="br-code"><?= htmlspecialchars($b['code']) ?></span></td>
                <td style="color:var(--text-secondary);font-size:12.5px;"><?= $b['address'] !== '' && $b['address'] !== null ? htmlspecialchars($b['address']) : '—' ?></td>
                <td style="font-size:12.5px;"><?= $b['phone'] !== '' && $b['phone'] !== null ? htmlspecialchars($b['phone']) : '—' ?></td>
                <td style="text-align:center;">
                    <span class="br-cnt"><i class="fa fa-users" style="font-size:10px;color:var(--ds-violet);"></i> <?= number_format($cnt) ?></span>
                </td>
                <td>
                    <span class="br-pill <?= $isOn ? 'on' : 'off' ?>">
                        <i class="fa fa-circle" style="font-size:6px;"></i> <?= $isOn ? 'Active' : 'Inactive' ?>
                    </span>
                </td>
                <td>
                    <div class="br-acts" style="justify-content:flex-end;">
                        <?php if (canEdit('branches')): ?>
                        <button class="br-ib edit" title="Edit branch"
                            onclick='openBranchModal(<?= json_encode([
                                "id"      => (int)$b["id"],
                                "name"    => $b["name"],
                                "code"    => $b["code"],
                                "address" => $b["address"] ?? "",
                                "phone"   => $b["phone"] ?? "",
                                "status"  => $b["status"],
                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>
                            <i class="fa fa-pen"></i>
                        </button>
                        <?php endif; ?>
                        <?php if (canDelete('branches')): ?>
                        <form method="post" style="margin:0;"
                            onsubmit='return confirm(<?= json_encode('Delete branch "' . $b['name'] . '"? This cannot be undone.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>
                            <input type="hidden" name="branch_id" value="<?= (int)$b['id'] ?>">
                            <button type="submit" name="delete_branch" class="br-ib del" title="Delete branch">
                                <i class="fa fa-trash"></i>
                            </button>
                            <?php echo csrf_field(); ?>
                        </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

</div><!-- /br-wrap -->
</div><!-- /main -->

<!-- ══════════════ ADD / EDIT MODAL ══════════════ -->
<div class="br-modal" id="branchModal" onclick="if(event.target===this)closeBranchModal()">
    <div class="br-modal-box">
        <div class="br-modal-head">
            <h3>
                <i class="fa fa-code-branch" style="color:var(--ds-success);"></i>
                <span id="brModalTitle">Add New Branch</span>
            </h3>
            <button class="br-modal-x" onclick="closeBranchModal()" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="branches.php" id="branchForm">
            <div class="br-modal-body">
                <input type="hidden" name="branch_id" id="brId" value="0">

                <div class="br-row2">
                    <div class="br-field">
                        <label>Branch Name <span class="req">*</span></label>
                        <input type="text" name="name" id="brName" class="br-inp" placeholder="e.g. ULTRANET" required maxlength="100">
                    </div>
                    <div class="br-field">
                        <label>Branch Code <span class="req">*</span></label>
                        <input type="text" name="code" id="brCode" class="br-inp" placeholder="e.g. ULT" required maxlength="20"
                            style="text-transform:uppercase;">
                        <div class="br-hint">Must be unique.</div>
                    </div>
                </div>

                <div class="br-field">
                    <label>Address</label>
                    <textarea name="address" id="brAddress" class="br-inp" placeholder="Street, city" maxlength="255"></textarea>
                </div>

                <div class="br-row2">
                    <div class="br-field">
                        <label>Phone</label>
                        <input type="text" name="phone" id="brPhone" class="br-inp" placeholder="e.g. 01-4444444" maxlength="20">
                    </div>
                    <div class="br-field">
                        <label>Status</label>
                        <select name="status" id="brStatus" class="br-inp">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="br-modal-foot">
                <button type="submit" name="save_branch" class="btn btn-primary" id="brSaveBtn">
                    <i class="fa fa-floppy-disk"></i> Save Branch
                </button>
                <button type="button" class="btn btn-secondary" onclick="closeBranchModal()">
                    <i class="fa fa-xmark"></i> Cancel
                </button>
                <?php echo csrf_field(); ?>
            </div>
        </form>
    </div>
</div>

<script>
function openBranchModal(data) {
    /* `data` may be absent (fresh add), or present with id=0 (a failed add that
       must keep what the user typed). Only a positive id means "edit". */
    var hasData = !!(data && typeof data === 'object');
    var id      = hasData ? (parseInt(data.id, 10) || 0) : 0;
    var isEdit  = id > 0;

    document.getElementById('brModalTitle').textContent = isEdit ? ('Edit Branch: ' + data.name) : 'Add New Branch';
    document.getElementById('brSaveBtn').innerHTML = isEdit
        ? '<i class="fa fa-floppy-disk"></i> Update Branch'
        : '<i class="fa fa-plus"></i> Add Branch';

    document.getElementById('brId').value      = isEdit ? id : 0;
    document.getElementById('brName').value    = hasData ? (data.name || '') : '';
    document.getElementById('brCode').value    = hasData ? (data.code || '') : '';
    document.getElementById('brAddress').value = hasData ? (data.address || '') : '';
    document.getElementById('brPhone').value   = hasData ? (data.phone || '') : '';
    document.getElementById('brStatus').value  = (hasData && data.status) ? data.status : 'active';

    var m = document.getElementById('branchModal');
    m.classList.add('open');
    document.body.style.overflow = 'hidden';
    setTimeout(function(){ document.getElementById('brName').focus(); }, 60);
}

function closeBranchModal() {
    document.getElementById('branchModal').classList.remove('open');
    document.body.style.overflow = '';
}

function filterBranches(q) {
    q = (q || '').toLowerCase().trim();
    var rows = document.querySelectorAll('#brTable tbody tr[data-search]');
    rows.forEach(function (tr) {
        tr.style.display = (!q || tr.dataset.search.indexOf(q) !== -1) ? '' : 'none';
    });
}

/* Esc closes, Ctrl/Cmd+Enter saves */
document.addEventListener('keydown', function (e) {
    var m = document.getElementById('branchModal');
    if (!m || !m.classList.contains('open')) return;
    if (e.key === 'Escape') { closeBranchModal(); }
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        document.getElementById('branchForm').requestSubmit();
    }
});

/* Code is stored uppercase — mirror what the user types */
document.getElementById('brCode').addEventListener('input', function () {
    this.value = this.value.toUpperCase();
});

<?php if ($form): ?>
/* The save failed — reopen the modal with what the user typed */
document.addEventListener('DOMContentLoaded', function () {
    openBranchModal(<?= json_encode($form, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
});
<?php endif; ?>
</script>

<?php include 'includes/footer.php'; ?>
