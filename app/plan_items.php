<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

$page_title = "One-Time Items";
$active     = "plans";

requireView('plans');

$flash      = $_SESSION['item_msg']      ?? '';
$flash_type = $_SESSION['item_msg_type'] ?? 'success';
unset($_SESSION['item_msg'], $_SESSION['item_msg_type']);

/* ── Fetch all plans for price-per-plan table ── */
$all_plans = $conn->query("SELECT id, name FROM plans ORDER BY name")->fetch_all(MYSQLI_ASSOC);

/* ── Add item ── */
if (isset($_POST['add'])) {
    $name     = $conn->real_escape_string(trim($_POST['name']        ?? ''));
    $desc     = $conn->real_escape_string(trim($_POST['description'] ?? ''));
    $price    = max(0, (float)($_POST['price']    ?? 0));
    $category = $conn->real_escape_string(trim($_POST['category']    ?? 'General'));

    if ($name) {
        $conn->query("INSERT INTO plan_items (name,description,price,category) VALUES ('$name','$desc','$price','$category')");
        $new_id = $conn->insert_id;

        /* Save per-plan prices */
        foreach ($all_plans as $pl) {
            $pid = (int)$pl['id'];
            $key = "plan_price_$pid";
            if (isset($_POST[$key]) && $_POST[$key] !== '') {
                $pp = max(0, (float)$_POST[$key]);
                $conn->query("INSERT INTO plan_item_prices (item_id,plan_id,price) VALUES ($new_id,$pid,'$pp')
                    ON DUPLICATE KEY UPDATE price='$pp'");
            }
        }

        $_SESSION['item_msg']      = "Item <strong>".htmlspecialchars($name)."</strong> added.";
        $_SESSION['item_msg_type'] = 'success';
    } else {
        $_SESSION['item_msg']      = 'Name is required.';
        $_SESSION['item_msg_type'] = 'danger';
    }
    header('Location: plan_items.php'); exit;
}

/* ── Edit item ── */
if (isset($_POST['edit'])) {
    $id       = (int)$_POST['id'];
    $name     = $conn->real_escape_string(trim($_POST['name']        ?? ''));
    $desc     = $conn->real_escape_string(trim($_POST['description'] ?? ''));
    $price    = max(0, (float)($_POST['price']    ?? 0));
    $category = $conn->real_escape_string(trim($_POST['category']    ?? 'General'));
    $status   = in_array($_POST['status']??'active', ['active','inactive']) ? $_POST['status'] : 'active';

    $conn->query("UPDATE plan_items SET name='$name',description='$desc',price='$price',category='$category',status='$status' WHERE id=$id");

    /* Save per-plan prices */
    foreach ($all_plans as $pl) {
        $pid = (int)$pl['id'];
        $key = "plan_price_$pid";
        if (isset($_POST[$key]) && $_POST[$key] !== '') {
            $pp = max(0, (float)$_POST[$key]);
            $conn->query("INSERT INTO plan_item_prices (item_id,plan_id,price) VALUES ($id,$pid,'$pp')
                ON DUPLICATE KEY UPDATE price='$pp'");
        } else {
            /* Blank = remove override */
            $conn->query("DELETE FROM plan_item_prices WHERE item_id=$id AND plan_id=$pid");
        }
    }

    $_SESSION['item_msg']      = "Item updated.";
    $_SESSION['item_msg_type'] = 'success';
    header('Location: plan_items.php'); exit;
}

/* ── Delete item ── */
if (isset($_GET['del'])) {
    $id = (int)$_GET['del'];
    $conn->query("DELETE FROM plan_item_prices WHERE item_id=$id");
    $conn->query("DELETE FROM plan_items WHERE id=$id");
    $_SESSION['item_msg']      = 'Item deleted.';
    $_SESSION['item_msg_type'] = 'success';
    header('Location: plan_items.php'); exit;
}

/* ── Toggle status ── */
if (isset($_GET['toggle'])) {
    $id  = (int)$_GET['toggle'];
    $cur = $conn->query("SELECT status FROM plan_items WHERE id=$id")->fetch_assoc()['status'] ?? 'active';
    $new = ($cur === 'active') ? 'inactive' : 'active';
    $conn->query("UPDATE plan_items SET status='$new' WHERE id=$id");
    header('Location: plan_items.php'); exit;
}

/* ── Fetch items with per-plan prices ── */
$items = $conn->query("SELECT * FROM plan_items ORDER BY category, name")->fetch_all(MYSQLI_ASSOC);

/* Build price overrides map: [item_id][plan_id] => price */
$price_overrides = [];
$pr_res = $conn->query("SELECT * FROM plan_item_prices");
if ($pr_res) while ($pr = $pr_res->fetch_assoc())
    $price_overrides[$pr['item_id']][$pr['plan_id']] = $pr['price'];

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.it-wrap { max-width:1200px; }

/* Alert */
.it-alert { padding:11px 16px;border-radius:10px;margin-bottom:14px;font-size:13px;display:flex;align-items:center;gap:10px;border:1px solid; }
.ita-success { background:color-mix(in srgb, var(--ds-success) 10%, transparent);color:var(--ds-success);border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }
.ita-danger  { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); border-color:color-mix(in srgb, var(--ds-danger) 25%, transparent); }

/* Add form */
.it-form-card { background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:14px;overflow:hidden;margin-bottom:18px;box-shadow:var(--ds-shadow-sm);display:none; }
.it-form-card.open { display:block; }
.it-form-head { padding:13px 20px;border-bottom:1px solid var(--ds-line);font-size:14px;font-weight:700;color:var(--ds-ink);background:linear-gradient(90deg,color-mix(in srgb, var(--ds-violet) 7%, transparent),transparent);display:flex;align-items:center;gap:9px; }
.it-field { display:flex;flex-direction:column;gap:5px; }
.it-label { font-size:11.5px;font-weight:700;color:var(--ds-ink-2);text-transform:uppercase;letter-spacing:.4px;display:flex;align-items:center;gap:5px; }
.it-label i { font-size:10px;color:var(--ds-ink-3); }
.it-input { padding:9px 12px;border-radius:8px;border:1.5px solid var(--border-input,var(--ds-line-strong));background:var(--bg-input,var(--ds-surface-2));color:var(--ds-ink);font-size:13px;font-family:inherit;outline:none;transition:border-color .15s;width:100%;box-sizing:border-box; }
.it-input:focus { border-color:var(--ds-violet);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-violet) 13%, transparent); }
.it-input-sm { padding:6px 9px;font-size:12.5px;border-radius:7px; }

/* Plan prices grid */
.plan-price-grid { display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:8px; }
.plan-price-cell { background:var(--bg-input,var(--ds-surface-2));border:1px solid var(--ds-line);border-radius:9px;padding:10px 12px; }
.plan-price-cell-name { font-size:11px;font-weight:700;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis; }
.plan-price-cell-hint { font-size:10.5px;color:var(--ds-ink-3);margin-top:4px; }

/* Items table */
.it-table-wrap { overflow-x:auto;border-radius:12px;border:1px solid var(--ds-line);box-shadow:var(--ds-shadow-sm); }
.it-table { width:100%;border-collapse:collapse;font-size:12.5px; }
.it-table th { padding:10px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap; }
.it-table td { padding:10px 14px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:top; }
.it-table tr:last-child td { border-bottom:none; }
.it-table tbody tr:hover td { background:color-mix(in srgb, var(--ds-brand) 3%, transparent); }

.it-badge { display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700; }
.ib-green { background:var(--ds-success-soft);color:var(--ds-success); }
.ib-gray  { background:var(--ds-surface-2);color:var(--ds-ink-3); }
.ib-purple{ background:var(--ds-violet-soft);color:var(--ds-violet); }

.it-btn { display:inline-flex;align-items:center;gap:5px;padding:5px 11px;border-radius:8px;font-size:11.5px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s; }
.it-btn:hover { filter:brightness(.92);text-decoration:none; }
.itb-blue { background:var(--ds-brand);color:var(--ds-ink-inverse); }
.itb-red  { background:var(--ds-danger);color:var(--ds-ink-inverse); }
.itb-gray { background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line); }

/* Per-plan price pills in table */
.pp-pill { display:inline-flex;flex-direction:column;align-items:center;padding:4px 10px;border-radius:8px;border:1px solid var(--ds-line);background:var(--bg-input,var(--ds-surface-2));font-size:11px;margin:2px; }
.pp-pill-plan { font-weight:700;color:var(--ds-ink-3);font-size:10px;text-transform:uppercase;letter-spacing:.3px; }
.pp-pill-price { font-weight:800;color:var(--ds-brand);font-size:13px;margin-top:1px; }
.pp-pill-default { color:var(--ds-ink-3);font-size:11px; }

/* Modal */
.it-modal { display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center; }
.it-modal.open { display:flex; }
.it-modal-box { background:var(--ds-surface);border-radius:16px;width:min(640px,94vw);max-height:90vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,.25);animation:mIn .2s ease; }
@keyframes mIn { from{opacity:0;transform:scale(.95) translateY(-10px)} to{opacity:1;transform:scale(1) translateY(0)} }
.it-modal-head { padding:14px 20px;background:linear-gradient(135deg,var(--ds-violet),var(--ds-brand));border-radius:16px 16px 0 0;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:1; }
.it-modal-close { background:rgba(255,255,255,.15);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center; }
.it-modal-close:hover { background:rgba(255,255,255,.28); }
</style>

<div class="main" role="main">
<div class="it-wrap">

<!-- Header -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-box" style="color:var(--ds-violet);"></i> One-Time Cost Items
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">
            Charged once on first invoice — set different prices per plan
        </p>
    </div>
    <div style="display:flex;gap:8px;">
        <a href="plans.php" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-secondary);font-size:12.5px;font-weight:600;text-decoration:none;">
            <i class="fa fa-arrow-left"></i> Back to Plans
        </a>
        <button id="btnAdd" onclick="document.getElementById('addCard').classList.toggle('open');this.innerHTML=document.getElementById('addCard').classList.contains('open')?'<i class=\'fa fa-xmark\'></i> Cancel':'<i class=\'fa fa-plus\'></i> Add Item';"
            style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;border:none;background:var(--ds-violet);color:var(--ds-ink-inverse);font-size:12.5px;font-weight:700;cursor:pointer;font-family:inherit;">
            <i class="fa fa-plus"></i> Add Item
        </button>
    </div>
</div>

<?php if ($flash): ?>
<div class="it-alert ita-<?= $flash_type ?>">
    <i class="fa fa-<?= $flash_type==='success'?'check-circle':'circle-exclamation' ?>"></i>
    <?= $flash ?>
</div>
<?php endif; ?>

<!-- ── Add Form ── -->
<div class="it-form-card" id="addCard">
    <div class="it-form-head"><i class="fa fa-plus-circle" style="color:var(--ds-violet);"></i> New One-Time Item</div>
    <form method="post" style="padding:18px 20px;">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:16px;">
            <div class="it-field" style="grid-column:1/-1;max-width:340px;">
                <label class="it-label"><i class="fa fa-tag"></i> Item Name <span style="color:var(--ds-danger);">*</span></label>
                <input type="text" name="name" class="it-input" placeholder="e.g. ONT Device, Installation Charge" required>
            </div>
            <div class="it-field">
                <label class="it-label"><i class="fa fa-money-bill-wave"></i> Default Price (Rs)</label>
                <input type="number" name="price" class="it-input" placeholder="0" min="0" step="0.01">
                <span style="font-size:10.5px;color:var(--text-muted);">Used when no plan-specific price is set</span>
            </div>
            <div class="it-field">
                <label class="it-label"><i class="fa fa-folder"></i> Category</label>
                <input type="text" name="category" class="it-input" placeholder="Device / Installation / Other" value="General">
            </div>
            <div class="it-field" style="grid-column:1/-1;max-width:500px;">
                <label class="it-label"><i class="fa fa-align-left"></i> Description</label>
                <input type="text" name="description" class="it-input" placeholder="Short description (optional)">
            </div>
        </div>

        <?php if ($all_plans): ?>
        <!-- Per-plan prices -->
        <div style="margin-bottom:16px;">
            <div style="font-size:11.5px;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.4px;margin-bottom:10px;display:flex;align-items:center;gap:7px;">
                <i class="fa fa-list-check" style="color:var(--ds-brand);"></i> Price per Plan
                <span style="font-size:10.5px;font-weight:400;color:var(--text-muted);text-transform:none;letter-spacing:0;">(leave blank to use default price)</span>
            </div>
            <div class="plan-price-grid">
                <?php foreach ($all_plans as $pl): ?>
                <div class="plan-price-cell">
                    <div class="plan-price-cell-name" title="<?= htmlspecialchars($pl['name']) ?>">
                        <i class="fa fa-wifi" style="color:var(--ds-brand);font-size:10px;margin-right:3px;"></i>
                        <?= htmlspecialchars($pl['name']) ?>
                    </div>
                    <input type="number" name="plan_price_<?= $pl['id'] ?>"
                        class="it-input it-input-sm"
                        placeholder="Rs —" min="0" step="0.01">
                    <div class="plan-price-cell-hint">Leave blank = default</div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <button type="submit" name="add" style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;border-radius:9px;border:none;background:var(--ds-violet);color:var(--ds-ink-inverse);font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;">
            <i class="fa fa-plus-circle"></i> Add Item
        </button>
    <?php echo csrf_field(); ?>
</form>
</div>

<!-- ── Items Table ── -->
<?php if ($items): ?>
<div class="it-table-wrap">
<table class="it-table">
    <thead><tr>
        <th style="width:40px;">#</th>
        <th><i class="fa fa-tag"></i> Name</th>
        <th><i class="fa fa-folder"></i> Category</th>
        <th><i class="fa fa-align-left"></i> Description</th>
        <th><i class="fa fa-money-bill"></i> Default</th>
        <th><i class="fa fa-list-check"></i> Price per Plan</th>
        <th><i class="fa fa-circle-dot"></i> Status</th>
        <th><i class="fa fa-gear"></i></th>
    </tr></thead>
    <tbody>
    <?php $rn=1; foreach ($items as $it):
        $it_overrides = $price_overrides[$it['id']] ?? [];
    ?>
    <tr>
        <td style="color:var(--text-muted);font-size:11.5px;font-weight:700;"><?= $rn++ ?></td>
        <td style="font-weight:700;font-size:13px;"><?= htmlspecialchars($it['name']) ?></td>
        <td><span class="it-badge ib-purple"><?= htmlspecialchars($it['category']) ?></span></td>
        <td style="font-size:12px;color:var(--text-muted);max-width:160px;"><?= htmlspecialchars($it['description'] ?: '—') ?></td>
        <td>
            <span style="font-weight:700;color:var(--text-primary);font-size:14px;">
                Rs <?= number_format($it['price']) ?>
            </span>
        </td>
        <td>
            <?php if ($it_overrides): ?>
            <div style="display:flex;flex-wrap:wrap;gap:4px;">
                <?php foreach ($all_plans as $pl):
                    if (!isset($it_overrides[$pl['id']])) continue;
                    $op = $it_overrides[$pl['id']];
                ?>
                <div class="pp-pill">
                    <span class="pp-pill-plan"><?= htmlspecialchars($pl['name']) ?></span>
                    <span class="pp-pill-price">Rs <?= number_format($op) ?></span>
                </div>
                <?php endforeach; ?>
                <?php
                $covered = count($it_overrides);
                $total   = count($all_plans);
                $missing = $total - $covered;
                if ($missing > 0): ?>
                <div class="pp-pill">
                    <span class="pp-pill-plan"><?= $missing ?> other<?= $missing>1?'s':'' ?></span>
                    <span class="pp-pill-default">default</span>
                </div>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <span style="font-size:12px;color:var(--text-muted);">All plans → default price</span>
            <?php endif; ?>
        </td>
        <td>
            <a href="?toggle=<?= $it['id'] ?>" class="it-badge <?= $it['status']==='active'?'ib-green':'ib-gray' ?>" style="text-decoration:none;cursor:pointer;">
                <i class="fa fa-circle" style="font-size:7px;"></i>
                <?= ucfirst($it['status']) ?>
            </a>
        </td>
        <td>
            <div style="display:flex;gap:6px;">
                <button class="it-btn itb-blue" onclick="openEdit(<?= $it['id'] ?>)">
                    <i class="fa fa-pen"></i> Edit
                </button>
                <a href="?del=<?= $it['id'] ?>" class="it-btn itb-red"
                   onclick="return confirm('Delete \'<?= htmlspecialchars(addslashes($it['name'])) ?>\'?')">
                    <i class="fa fa-trash"></i>
                </a>
            </div>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php else: ?>
<div style="text-align:center;padding:50px 20px;background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;color:var(--text-muted);">
    <i class="fa fa-box" style="font-size:42px;display:block;margin-bottom:12px;color:var(--ds-line-strong);"></i>
    <strong style="font-size:15px;display:block;margin-bottom:5px;color:var(--text-primary);">No items yet</strong>
    <p style="font-size:13px;margin:0;">Click <strong>Add Item</strong> to create your first one-time cost item.</p>
</div>
<?php endif; ?>

<div style="margin-top:16px;padding:13px 16px;background:color-mix(in srgb, var(--ds-accent) 6%, transparent);border:1px solid color-mix(in srgb, var(--ds-accent) 15%, transparent);border-radius:10px;font-size:12.5px;color:var(--text-secondary);">
    <i class="fa fa-circle-info" style="color:var(--ds-accent);margin-right:6px;"></i>
    Items appear when creating the <strong>first invoice</strong> for a customer. The price shown is plan-specific if set, otherwise the default price is used.
</div>
</div>
</div>

<!-- ── Edit Modal (generated per item) ── -->
<?php foreach ($items as $it):
    $it_overrides = $price_overrides[$it['id']] ?? [];
?>
<div class="it-modal" id="editModal<?= $it['id'] ?>" onclick="if(event.target===this)closeEdit(<?= $it['id'] ?>)">
    <div class="it-modal-box">
        <div class="it-modal-head">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:8px;">
                <i class="fa fa-pen"></i> Edit — <?= htmlspecialchars($it['name']) ?>
            </h3>
            <button class="it-modal-close" onclick="closeEdit(<?= $it['id'] ?>)"><i class="fa fa-xmark"></i></button>
        </div>
        <form method="post" style="padding:20px;">
            <input type="hidden" name="id" value="<?= $it['id'] ?>">

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
                <div class="it-field" style="grid-column:1/-1;">
                    <label class="it-label"><i class="fa fa-tag"></i> Name</label>
                    <input type="text" name="name" class="it-input" value="<?= htmlspecialchars($it['name']) ?>" required>
                </div>
                <div class="it-field">
                    <label class="it-label"><i class="fa fa-money-bill-wave"></i> Default Price (Rs)</label>
                    <input type="number" name="price" class="it-input" value="<?= $it['price'] ?>" min="0" step="0.01">
                    <span style="font-size:10.5px;color:var(--text-muted);">Used when no plan-specific price is set</span>
                </div>
                <div class="it-field">
                    <label class="it-label"><i class="fa fa-folder"></i> Category</label>
                    <input type="text" name="category" class="it-input" value="<?= htmlspecialchars($it['category']) ?>">
                </div>
                <div class="it-field" style="grid-column:1/-1;">
                    <label class="it-label"><i class="fa fa-align-left"></i> Description</label>
                    <input type="text" name="description" class="it-input" value="<?= htmlspecialchars($it['description']) ?>">
                </div>
                <div class="it-field">
                    <label class="it-label"><i class="fa fa-circle-dot"></i> Status</label>
                    <select name="status" class="it-input">
                        <option value="active"   <?= $it['status']==='active'  ?'selected':'' ?>>Active</option>
                        <option value="inactive" <?= $it['status']==='inactive'?'selected':'' ?>>Inactive</option>
                    </select>
                </div>
            </div>

            <?php if ($all_plans): ?>
            <!-- Per-plan prices -->
            <div style="margin-bottom:16px;">
                <div style="font-size:11.5px;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.4px;margin-bottom:10px;display:flex;align-items:center;gap:7px;">
                    <i class="fa fa-list-check" style="color:var(--ds-brand);"></i> Price per Plan
                    <span style="font-size:10.5px;font-weight:400;color:var(--text-muted);text-transform:none;letter-spacing:0;">(blank = use default)</span>
                </div>
                <div class="plan-price-grid">
                    <?php foreach ($all_plans as $pl):
                        $cur_pp = $it_overrides[$pl['id']] ?? '';
                    ?>
                    <div class="plan-price-cell">
                        <div class="plan-price-cell-name" title="<?= htmlspecialchars($pl['name']) ?>">
                            <i class="fa fa-wifi" style="color:var(--ds-brand);font-size:10px;margin-right:3px;"></i>
                            <?= htmlspecialchars($pl['name']) ?>
                        </div>
                        <input type="number" name="plan_price_<?= $pl['id'] ?>"
                            class="it-input it-input-sm"
                            value="<?= $cur_pp !== '' ? $cur_pp : '' ?>"
                            placeholder="Rs <?= number_format($it['price']) ?>"
                            min="0" step="0.01">
                        <div class="plan-price-cell-hint">
                            <?= $cur_pp !== '' ? '<span style="color:var(--ds-success);font-weight:600;">✓ Custom set</span>' : 'Blank = default' ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div style="display:flex;gap:10px;">
                <button type="submit" name="edit" style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;">
                    <i class="fa fa-floppy-disk"></i> Save Changes
                </button>
                <button type="button" onclick="closeEdit(<?= $it['id'] ?>)" style="display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-secondary);font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                    <i class="fa fa-xmark"></i> Cancel
                </button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
</div>
<?php endforeach; ?>

<script>
function openEdit(id)  { document.getElementById('editModal'+id).classList.add('open'); document.body.style.overflow='hidden'; }
function closeEdit(id) { document.getElementById('editModal'+id).classList.remove('open'); document.body.style.overflow=''; }
document.addEventListener('keydown',function(e){ if(e.key==='Escape'){document.querySelectorAll('.it-modal.open').forEach(m=>m.classList.remove('open'));document.body.style.overflow='';} });
</script>

<?php include 'includes/footer.php'; ?>
