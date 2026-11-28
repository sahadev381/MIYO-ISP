<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
if (!class_exists('Logger')) { require_once 'includes/logger.php'; }
if (isset($conn)) Logger::setDB($conn);

$page_title = "Customer Types";
$active     = "customer_types";

requireView('customers');

$can_edit = canEdit('customers');

$flash      = $_SESSION['ct_msg']      ?? '';
$flash_type = $_SESSION['ct_msg_type'] ?? 'success';
unset($_SESSION['ct_msg'], $_SESSION['ct_msg_type']);

/* ── Table guard ── */
$has_tbl = $conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows > 0;

$PRESETS = ['#2563eb', '#16a34a', '#0891b2', '#f59e0b', '#dc2626', '#7c3aed', '#db2777', '#64748b'];

/* ── Normalise / validate a submitted type ── */
function ct_read_input(array $presets) {
    $name = trim($_POST['name'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $col  = strtolower(trim($_POST['color'] ?? ''));
    if (!preg_match('/^#[0-9a-f]{6}$/', $col)) $col = $presets[0];
    $status = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
    $order  = (int)($_POST['sort_order'] ?? 0);
    return [$name, $desc, $col, $status, $order];
}

/* ── Add ── */
if ($has_tbl && $can_edit && isset($_POST['add'])) {
    [$name, $desc, $col, $status, $order] = ct_read_input($PRESETS);
    if ($name === '') {
        $_SESSION['ct_msg'] = 'Type name is required.';
        $_SESSION['ct_msg_type'] = 'danger';
    } else {
        $st = $conn->prepare("INSERT INTO customer_types (name, description, color, status, sort_order)
                              VALUES (?,?,?,?,?)");
        if ($st === false) {
            $_SESSION['ct_msg'] = 'Database error: ' . $conn->error;
            $_SESSION['ct_msg_type'] = 'danger';
        } else {
            $st->bind_param('ssssi', $name, $desc, $col, $status, $order);
            if ($st->execute() === false) {
                $_SESSION['ct_msg'] = ($st->errno === 1062)
                    ? 'A customer type named "' . htmlspecialchars($name) . '" already exists.'
                    : 'Could not add type: ' . $st->error;
                $_SESSION['ct_msg_type'] = 'danger';
            } else {
                Logger::activity($_SESSION['user_id'] ?? 0, $_SESSION['username'] ?? 'Unknown',
                    "CustomerType", "CREATE", (string)$st->insert_id, "Added customer type $name");
                $_SESSION['ct_msg'] = 'Customer type <strong>' . htmlspecialchars($name) . '</strong> added.';
                $_SESSION['ct_msg_type'] = 'success';
            }
            $st->close();
        }
    }
    header('Location: customer_types.php'); exit;
}

/* ── Edit ── */
if ($has_tbl && $can_edit && isset($_POST['edit'])) {
    $id = (int)($_POST['id'] ?? 0);
    [$name, $desc, $col, $status, $order] = ct_read_input($PRESETS);
    if ($id <= 0 || $name === '') {
        $_SESSION['ct_msg'] = 'Type name is required.';
        $_SESSION['ct_msg_type'] = 'danger';
    } else {
        $st = $conn->prepare("UPDATE customer_types
                              SET name=?, description=?, color=?, status=?, sort_order=?
                              WHERE id=?");
        if ($st === false) {
            $_SESSION['ct_msg'] = 'Database error: ' . $conn->error;
            $_SESSION['ct_msg_type'] = 'danger';
        } else {
            $st->bind_param('ssssii', $name, $desc, $col, $status, $order, $id);
            if ($st->execute() === false) {
                $_SESSION['ct_msg'] = ($st->errno === 1062)
                    ? 'Another customer type already uses that name.'
                    : 'Could not update type: ' . $st->error;
                $_SESSION['ct_msg_type'] = 'danger';
            } else {
                Logger::activity($_SESSION['user_id'] ?? 0, $_SESSION['username'] ?? 'Unknown',
                    "CustomerType", "UPDATE", (string)$id, "Updated customer type $name");
                $_SESSION['ct_msg'] = 'Customer type <strong>' . htmlspecialchars($name) . '</strong> updated.';
                $_SESSION['ct_msg_type'] = 'success';
            }
            $st->close();
        }
    }
    header('Location: customer_types.php'); exit;
}

/* ── Delete (refused while customers still use the type) ── */
if ($has_tbl && $can_edit && isset($_POST['del'])) {
    $id = (int)$_POST['del'];
    $in_use = 0;
    if ($id > 0) {
        $st = $conn->prepare("SELECT COUNT(*) c FROM customers WHERE customer_type_id = ?");
        $st->bind_param('i', $id); $st->execute();
        $in_use = (int)$st->get_result()->fetch_assoc()['c'];
        $st->close();
    }
    if ($in_use > 0) {
        $_SESSION['ct_msg'] = "Cannot delete — <strong>$in_use</strong> customer(s) still use this type. "
            . 'Reassign them first, or set the type to <em>Inactive</em>.';
        $_SESSION['ct_msg_type'] = 'danger';
    } else {
        $st = $conn->prepare("DELETE FROM customer_types WHERE id = ?");
        $st->bind_param('i', $id);
        if ($st->execute() === false) {
            $_SESSION['ct_msg'] = 'Could not delete type: ' . $st->error;
            $_SESSION['ct_msg_type'] = 'danger';
        } else {
            $_SESSION['ct_msg'] = 'Customer type deleted.';
            $_SESSION['ct_msg_type'] = 'success';
        }
        $st->close();
    }
    header('Location: customer_types.php'); exit;
}

/* ── Fetch ── */
$types = [];
$total_customers_with_type = 0;
if ($has_tbl) {
    $r = $conn->query("SELECT t.*,
                              (SELECT COUNT(*) FROM customers c WHERE c.customer_type_id = t.id) AS customer_count
                       FROM customer_types t
                       ORDER BY t.sort_order, t.name");
    if ($r) while ($x = $r->fetch_assoc()) { $types[] = $x; $total_customers_with_type += (int)$x['customer_count']; }
}
$unassigned = 0;
$r = $conn->query("SELECT COUNT(*) c FROM customers WHERE customer_type_id IS NULL");
if ($r) $unassigned = (int)$r->fetch_assoc()['c'];
include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.ct-card { background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:14px;overflow:hidden;box-shadow:var(--ds-shadow-sm);margin-bottom:18px; }
.ct-head { display:flex;align-items:center;gap:10px;padding:13px 18px;border-bottom:1px solid var(--ds-line);background:var(--bg-table-header,var(--ds-surface-2));font-size:13.5px;font-weight:700;color:var(--ds-ink); }
.ct-table { width:100%;border-collapse:collapse;font-size:12.5px; }
.ct-table thead th { background:var(--bg-table-header,var(--ds-surface-2));color:var(--ds-ink-3);font-size:10.5px;font-weight:800;
    letter-spacing:.5px;text-transform:uppercase;text-align:left;padding:9px 16px;border-bottom:1px solid var(--ds-line);white-space:nowrap; }
.ct-table tbody td { padding:11px 16px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle; }
.ct-table tbody tr:last-child td { border-bottom:none; }
.ct-table tbody tr:hover { background:var(--bg-table-row-hover,color-mix(in srgb, var(--ds-brand) 4%, transparent)); }
.ct-table .ta-r { text-align:right; }
.ct-name { display:flex;align-items:center;gap:9px;font-weight:700;font-size:13px; }
.ct-dot { width:10px;height:10px;border-radius:50%;flex-shrink:0; }
.ct-desc { font-size:11.5px;color:var(--ds-ink-3);margin-top:2px;font-weight:400; }
.ct-chip { display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:20px;
    background:var(--bg-table-row-alt,var(--ds-surface-2));border:1px solid var(--ds-line);font-size:11.5px;font-weight:700;color:var(--ds-ink-2);text-decoration:none; }
.ct-chip:hover { border-color:var(--ds-brand);color:var(--ds-brand); }
.ct-badge { display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.3px; }
.ct-on  { background:var(--ds-success-soft);color:var(--ds-success); }
.ct-off { background:var(--ds-surface-2);color:var(--ds-ink-3); }
.ct-btn { display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;
    border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);
    cursor:pointer;font-size:12px;transition:all .15s;text-decoration:none;padding:0;font-family:inherit; }
.ct-btn:hover { border-color:var(--ds-brand);color:var(--ds-brand);text-decoration:none; }
.ct-btn.danger:hover { border-color:var(--ds-danger);color:var(--ds-danger);background:color-mix(in srgb, var(--ds-danger) 6%, transparent); }
.ct-actions { display:flex;gap:6px;justify-content:flex-end; }

.ct-form { display:none; }
.ct-form.open { display:block; }
.ct-grid { display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;padding:16px 18px; }
.ct-field label { display:block;font-size:11.5px;font-weight:700;color:var(--ds-ink-2);margin-bottom:5px; }
.ct-input { width:100%;height:36px;padding:0 11px;border-radius:9px;border:1.5px solid var(--ds-line);
    background:var(--ds-surface);color:var(--ds-ink);font-size:12.5px;font-family:inherit;outline:none;transition:border-color .15s; }
.ct-input:focus { border-color:var(--ds-brand); }
textarea.ct-input { height:auto;padding:9px 11px;resize:vertical;min-height:60px; }
.ct-swatches { display:flex;gap:7px;flex-wrap:wrap;padding-top:3px; }
.ct-swatches input { position:absolute;opacity:0;pointer-events:none; }
.ct-swatches label { width:24px;height:24px;border-radius:50%;cursor:pointer;border:2px solid transparent;
    box-shadow:0 0 0 1px var(--ds-line);margin:0;transition:transform .12s; }
.ct-swatches label:hover { transform:scale(1.12); }
.ct-swatches input:checked + label { border-color:var(--ds-ink-inverse);box-shadow:0 0 0 2px var(--ds-brand); }
.ct-foot { padding:12px 18px;border-top:1px solid var(--ds-line);display:flex;gap:8px;align-items:center; }
.ct-alert { padding:11px 16px;border-radius:10px;margin-bottom:16px;font-size:13px;display:flex;align-items:center;gap:10px;border:1px solid; }
.cta-success { background:color-mix(in srgb, var(--ds-success) 10%, transparent);color:var(--ds-success);border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }
.cta-danger  { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); border-color:color-mix(in srgb, var(--ds-danger) 25%, transparent); }
.ct-empty { text-align:center;padding:50px 20px;color:var(--ds-ink-3); }
.ct-empty i { font-size:44px;display:block;margin-bottom:14px;color:var(--ds-line-strong); }

.ct-modal { position:fixed;inset:0;background:color-mix(in srgb, var(--ds-ink) 55%, transparent);display:none;align-items:center;justify-content:center;z-index:1000;padding:20px; }
.ct-modal.open { display:flex; }
.ct-modal-box { background:var(--ds-surface);border-radius:16px;width:min(560px,94vw);max-height:90vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,.25); }
.ct-modal-head { padding:15px 20px;display:flex;align-items:center;justify-content:space-between;border-radius:16px 16px 0 0;
    background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet)); }
.ct-modal-head h3 { margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px; }
.ct-modal-close { background:rgba(255,255,255,.15);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center; }
</style>

<div class="main" role="main">

    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;">
        <div>
            <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
                <i class="fa fa-tags" style="color:var(--ds-brand);"></i> Customer Types
            </h2>
            <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">
                Classify customers as Home, Corporate, SOHO, Tender… and filter the customer list by type.
            </p>
        </div>
        <?php if ($can_edit && $has_tbl): ?>
        <button type="button" onclick="toggleAdd()" id="btnAdd"
            style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);font-size:12.5px;font-weight:700;cursor:pointer;font-family:inherit;">
            <i class="fa fa-plus"></i> Add Type
        </button>
        <?php endif; ?>
    </div>

    <?php if ($flash): ?>
    <div class="ct-alert cta-<?= $flash_type === 'danger' ? 'danger' : 'success' ?>">
        <i class="fa fa-<?= $flash_type === 'danger' ? 'circle-exclamation' : 'check-circle' ?>"></i>
        <div><?= $flash ?></div>
    </div>
    <?php endif; ?>

    <?php if (!$has_tbl): ?>
    <div class="ct-card"><div class="ct-empty">
        <i class="fa fa-database"></i>
        <strong style="display:block;margin-bottom:6px;color:var(--text-primary);">customer_types table is missing</strong>
        Run <code>php deploy/customer_types_migration.php</code> on the server.
    </div></div>
    <?php else: ?>

    <?php if ($can_edit): ?>
    <form method="post" class="ct-card ct-form" id="addCard">
        <div class="ct-head"><i class="fa fa-plus-circle" style="color:var(--ds-brand);"></i> New Customer Type</div>
        <div class="ct-grid">
            <div class="ct-field">
                <label>Type Name <span style="color:var(--ds-danger);">*</span></label>
                <input type="text" name="name" class="ct-input" placeholder="e.g. Corporate" required maxlength="60">
            </div>
            <div class="ct-field">
                <label>Description</label>
                <input type="text" name="description" class="ct-input" placeholder="Optional note" maxlength="255">
            </div>
            <div class="ct-field">
                <label>Status</label>
                <select name="status" class="ct-input">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
            <div class="ct-field">
                <label>Sort Order</label>
                <input type="number" name="sort_order" class="ct-input" value="0" min="0" step="10">
            </div>
            <div class="ct-field" style="grid-column:1/-1;">
                <label>Colour</label>
                <div class="ct-swatches">
                    <?php foreach ($PRESETS as $i => $c): ?>
                    <input type="radio" name="color" id="addcol<?= $i ?>" value="<?= $c ?>" <?= $i === 0 ? 'checked' : '' ?>>
                    <label for="addcol<?= $i ?>" style="background:<?= $c ?>;"></label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="ct-foot">
            <button type="submit" name="add"
                style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;">
                <i class="fa fa-plus-circle"></i> Add Type
            </button>
            <button type="button" onclick="toggleAdd()"
                style="display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-secondary);font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                <i class="fa fa-xmark"></i> Cancel
            </button>
        </div>
        <?php echo csrf_field(); ?>
    </form>
    <?php endif; ?>

    <div class="ct-card">
        <?php if (!$types): ?>
        <div class="ct-empty">
            <i class="fa fa-tags"></i>
            <strong style="display:block;margin-bottom:6px;color:var(--text-primary);">No customer types yet</strong>
            <?= $can_edit ? 'Click <strong>Add Type</strong> to create the first one.' : 'Ask an administrator to create one.' ?>
        </div>
        <?php else: ?>
        <table class="ct-table">
            <thead>
                <tr>
                    <th style="width:40%;">Type</th>
                    <th class="ta-r">Customers</th>
                    <th>Status</th>
                    <th>Created</th>
                    <?php if ($can_edit): ?><th class="ta-r">Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($types as $t): $cu = (int)$t['customer_count']; ?>
                <tr>
                    <td>
                        <div class="ct-name">
                            <span class="ct-dot" style="background:<?= htmlspecialchars($t['color'] ?: 'var(--ds-ink-3)') ?>;"></span>
                            <?= htmlspecialchars($t['name']) ?>
                        </div>
                        <?php if (!empty($t['description'])): ?>
                        <div class="ct-desc"><?= htmlspecialchars($t['description']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="ta-r">
                        <?php if ($cu > 0): ?>
                        <a href="users.php?filter_type=<?= (int)$t['id'] ?>" class="ct-chip" title="Show these customers">
                            <i class="fa fa-user" style="font-size:9px;"></i><?= number_format($cu) ?>
                        </a>
                        <?php else: ?>
                        <span style="color:var(--text-muted);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="ct-badge <?= $t['status'] === 'active' ? 'ct-on' : 'ct-off' ?>">
                            <i class="fa fa-<?= $t['status'] === 'active' ? 'circle-check' : 'circle-pause' ?>" style="font-size:9px;"></i>
                            <?= htmlspecialchars($t['status']) ?>
                        </span>
                    </td>
                    <td style="color:var(--text-muted);font-size:11.5px;white-space:nowrap;">
                        <?= $t['created_at'] ? date('d M Y', strtotime($t['created_at'])) : '—' ?>
                    </td>
                    <?php if ($can_edit): ?>
                    <td class="ta-r">
                        <div class="ct-actions">
                            <button type="button" class="ct-btn" title="Edit type" onclick="openEdit(<?= (int)$t['id'] ?>)">
                                <i class="fa fa-pen-to-square"></i>
                            </button>
                            <form method="post" style="display:inline;margin:0;"
                                  onsubmit="return confirm('Delete customer type \'<?= htmlspecialchars(addslashes($t['name'])) ?>\'?')">
                                <?= csrf_field() ?>
                                <button type="submit" name="del" value="<?= (int)$t['id'] ?>"
                                        class="ct-btn danger" title="Delete type">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <p style="font-size:12px;color:var(--text-muted);margin:0;">
        <i class="fa fa-circle-info"></i>
        <?= number_format($total_customers_with_type) ?> customer(s) have a type,
        <strong><?= number_format($unassigned) ?></strong> are unassigned.
        <?php if ($unassigned > 0): ?>
        Assign a type from <a href="user_edit.php" style="color:var(--ds-brand);">customer edit</a>.
        <?php endif; ?>
    </p>

    <?php if ($can_edit): ?>
    <?php foreach ($types as $t): ?>
    <div class="ct-modal" id="ctModal<?= (int)$t['id'] ?>" onclick="if(event.target===this)closeEdit(<?= (int)$t['id'] ?>)">
        <div class="ct-modal-box">
            <div class="ct-modal-head">
                <h3><i class="fa fa-pen-to-square"></i> Edit — <?= htmlspecialchars($t['name']) ?></h3>
                <button type="button" class="ct-modal-close" onclick="closeEdit(<?= (int)$t['id'] ?>)"><i class="fa fa-xmark"></i></button>
            </div>
            <form method="post">
                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                <div class="ct-grid">
                    <div class="ct-field">
                        <label>Type Name <span style="color:var(--ds-danger);">*</span></label>
                        <input type="text" name="name" class="ct-input" value="<?= htmlspecialchars($t['name']) ?>" required maxlength="60">
                    </div>
                    <div class="ct-field">
                        <label>Description</label>
                        <input type="text" name="description" class="ct-input" value="<?= htmlspecialchars($t['description'] ?? '') ?>" maxlength="255">
                    </div>
                    <div class="ct-field">
                        <label>Status</label>
                        <select name="status" class="ct-input">
                            <option value="active"   <?= $t['status'] === 'active'   ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $t['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                    <div class="ct-field">
                        <label>Sort Order</label>
                        <input type="number" name="sort_order" class="ct-input" value="<?= (int)$t['sort_order'] ?>" min="0" step="10">
                    </div>
                    <div class="ct-field" style="grid-column:1/-1;">
                        <label>Colour</label>
                        <div class="ct-swatches">
                            <?php $cur = strtolower($t['color'] ?: ''); $inPreset = in_array($cur, $PRESETS, true); ?>
                            <?php foreach ($PRESETS as $i => $c): ?>
                            <input type="radio" name="color" id="edcol<?= (int)$t['id'] ?>_<?= $i ?>" value="<?= $c ?>"
                                <?= ($inPreset ? $cur === $c : $i === 0) ? 'checked' : '' ?>>
                            <label for="edcol<?= (int)$t['id'] ?>_<?= $i ?>" style="background:<?= $c ?>;"></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <div class="ct-foot">
                    <button type="submit" name="edit"
                        style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;">
                        <i class="fa fa-floppy-disk"></i> Save
                    </button>
                    <button type="button" onclick="closeEdit(<?= (int)$t['id'] ?>)"
                        style="display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-secondary);font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                        <i class="fa fa-xmark"></i> Cancel
                    </button>
                </div>
                <?php echo csrf_field(); ?>
            </form>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>

    <?php endif; ?>
</div>

<script>
function toggleAdd() {
    var card = document.getElementById('addCard');
    var btn  = document.getElementById('btnAdd');
    if (!card) return;
    card.classList.toggle('open');
    if (btn) btn.innerHTML = card.classList.contains('open')
        ? '<i class="fa fa-xmark"></i> Cancel'
        : '<i class="fa fa-plus"></i> Add Type';
}
function openEdit(id)  { var m = document.getElementById('ctModal' + id); if (m) { m.classList.add('open'); document.body.style.overflow = 'hidden'; } }
function closeEdit(id) { var m = document.getElementById('ctModal' + id); if (m) { m.classList.remove('open'); document.body.style.overflow = ''; } }
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        document.querySelectorAll('.ct-modal.open').forEach(function (m) { m.classList.remove('open'); });
        document.body.style.overflow = '';
    }
});
</script>

<?php include 'includes/footer.php'; ?>
