<?php
/**
 * inventory/items.php — the stock register (the old inventory.php body).
 *
 * Registers hardware against the Products catalogue, issues it to customers,
 * and handles returns / faulty marking. The category <select> that used to be
 * hard-coded here is now driven by inventory_products.
 */
require '../config.php';
require '../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
csrf_verify();
requireView('inventory');

$page_title = 'Stock List';
$active     = 'inventory';

/* ── 1. Register new stock (against a product) ── */
if (isset($_POST['add_stock'])) {
    $product_id = !empty($_POST['product_id']) ? (int)$_POST['product_id'] : null;
    $name  = trim($_POST['item_name'] ?? '');
    $brand = trim($_POST['brand'] ?? '');
    $sn    = trim($_POST['serial_number'] ?? '');
    $mac   = trim($_POST['mac_address'] ?? '');

    /* A product was chosen → carry its name/brand unless overridden. */
    if ($product_id) {
        $pr = $conn->query("SELECT name, brand FROM inventory_products WHERE id=$product_id")->fetch_assoc();
        if ($pr) {
            $name  = $name ?: $pr['name'];
            $brand = $brand ?: $pr['brand'];
        }
    }

    $stmt = $conn->prepare("
        INSERT INTO inventory_items (product_id, item_name, brand, serial_number, mac_address, status)
        VALUES (?, ?, ?, ?, ?, 'in_stock')
    ");
    $stmt->bind_param("issss", $product_id, $name, $brand, $sn, $mac);
    $stmt->execute();
    header("Location: items.php?msg=registered");
    exit;
}

/* ── 2. Issue stock to a customer ── */
if (isset($_POST['issue_stock'])) {
    $id   = (int)($_POST['item_id'] ?? 0);
    $user = trim($_POST['customer_user'] ?? '');
    if ($id > 0 && $user !== '') {
        $stmt = $conn->prepare("UPDATE inventory_items SET status='issued', issued_to_user=? WHERE id=?");
        $stmt->bind_param("si", $user, $id);
        $stmt->execute();
        $conn->query("UPDATE customers SET onu_mac = (SELECT mac_address FROM inventory_items WHERE id=$id) WHERE username='$user'");
        header("Location: items.php?msg=issued");
        exit;
    }
    header("Location: items.php?msg=issue_required");
    exit;
}

/* ── 3. Return ── */
if (isset($_GET['return'])) {
    $id = (int)$_GET['return'];
    $conn->query("UPDATE inventory_items SET status='in_stock', issued_to_user=NULL WHERE id=$id");
    header("Location: items.php?msg=returned");
    exit;
}

/* ── 4. Mark faulty ── */
if (isset($_GET['faulty'])) {
    $id = (int)$_GET['faulty'];
    $conn->query("UPDATE inventory_items SET status='faulty' WHERE id=$id");
    header("Location: items.php?msg=faulty");
    exit;
}

/* ── Data for the table + the register form ── */
$products = $conn->query("SELECT id, category, name, brand FROM inventory_products ORDER BY category ASC, name ASC");
$has_products = $products && $products->num_rows > 0;

$status_stats = $conn->query("SELECT status, COUNT(*) c FROM inventory_items GROUP BY status");
$status_map = [];
while ($status_stats && ($r = $status_stats->fetch_assoc())) {
    $status_map[$r['status']] = (int)$r['c'];
}

$items = $conn->query("SELECT * FROM inventory_items ORDER BY status ASC, created_at DESC");
$total_items = (int)($conn->query("SELECT COUNT(*) v FROM inventory_items")->fetch_assoc()['v'] ?? 0);

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>

<style>
.inv-wrap{display:flex;flex-direction:column;gap:18px;}
.inv-head{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;}
.inv-title{font-size:20px;font-weight:800;color:var(--ds-ink);margin:0;display:flex;align-items:center;gap:9px;}
.inv-sub{font-size:12.5px;color:var(--ds-ink-3);margin:5px 0 0;}
.inv-actions{display:flex;gap:8px;flex-wrap:wrap;}
.inv-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 16px;border-radius:9px;font-size:12.5px;font-weight:700;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.inv-btn:hover{text-decoration:none;transform:translateY(-1px);}
.inv-btn--primary{background:var(--ds-warning);border-color:var(--ds-warning);color:var(--ds-ink-inverse);}
.inv-btn--primary:hover{background:var(--ds-warning);color:var(--ds-ink-inverse);}

.inv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:13px;}
.inv-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:15px 17px;display:flex;align-items:center;gap:12px;box-shadow:var(--ds-shadow-sm);}
.inv-ico{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;}
.inv-val{font-size:21px;font-weight:800;color:var(--ds-ink);line-height:1.1;}
.inv-lbl{font-size:10.5px;font-weight:700;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.45px;margin-top:3px;}

.inv-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;box-shadow:var(--ds-shadow-sm);overflow:hidden;}
.inv-card-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:700;color:var(--ds-ink);}
.inv-card-body{padding:16px 18px;}
.inv-card-body--flush{padding:0;}

.inv-table{width:100%;border-collapse:collapse;font-size:12.5px;}
.inv-table th{text-align:left;padding:10px 12px;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);border-bottom:1px solid var(--ds-line);white-space:nowrap;}
.inv-table td{padding:11px 12px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle;}
.inv-table tr:last-child td{border-bottom:none;}
.inv-table tr:hover td{background:var(--bg-input,var(--ds-surface-2));}
.inv-name{font-weight:600;}
.inv-user{font-size:11.5px;color:var(--ds-ink-3);}
.inv-mono{font-size:11px;color:var(--ds-ink-2);}

.inv-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.inv-green{background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);}
.inv-blue{background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand-active);}
.inv-red{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}
.inv-gray{background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);}

.inv-empty{padding:34px 20px;text-align:center;color:var(--ds-ink-3);font-size:13px;}
.inv-empty i{font-size:26px;display:block;margin-bottom:9px;opacity:.45;}

.inv-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;align-items:end;}
.inv-field{display:flex;flex-direction:column;gap:5px;}
.inv-field label{font-size:11px;font-weight:700;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.3px;}
.inv-input{width:100%;padding:9px 11px;border:1px solid var(--ds-line);border-radius:8px;background:var(--bg-input,var(--ds-surface-2));color:var(--ds-ink);font-size:13px;}
.inv-input:focus{outline:none;border-color:var(--ds-warning);}

.inv-msg{padding:10px 14px;border-radius:9px;font-size:12.5px;font-weight:600;margin-bottom:4px;}
.inv-msg--ok{background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);}
.inv-msg--warn{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}

.inv-action-btn{display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:7px;font-size:11.5px;font-weight:700;text-decoration:none;border:none;cursor:pointer;}
.inv-action-btn--issue{background:var(--ds-brand);color:var(--ds-ink-inverse);}
.inv-action-btn--return{background:var(--ds-ink-3);color:var(--ds-ink-inverse);}
.inv-action-del{color:var(--ds-danger);padding:5px 7px;}

/* Modal */
.inv-modal{display:none;position:fixed;z-index:9999;left:0;top:0;width:100%;height:100%;background:rgba(0,0,0,.5);backdrop-filter:blur(3px);}
.inv-modal-box{background:var(--ds-surface);margin:6% auto;padding:24px;border-radius:15px;width:420px;max-width:92%;box-shadow:0 20px 40px rgba(0,0,0,.2);}
.inv-modal-box h3{margin:0 0 16px;font-size:16px;color:var(--ds-ink);}
</style>

<div class="main" role="main">
<div class="inv-wrap">

    <div class="inv-head">
        <div>
            <h2 class="inv-title"><i class="fa fa-list" style="color:var(--ds-warning);"></i> Stock List</h2>
            <p class="inv-sub">Every hardware unit on the books — in the warehouse, issued, faulty or retired.</p>
        </div>
        <div class="inv-actions">
            <a href="dashboard.php" class="inv-btn"><i class="fa fa-gauge-high"></i> Dashboard</a>
            <a href="products.php" class="inv-btn"><i class="fa fa-tags"></i> Products</a>
            <button onclick="document.getElementById('addStockModal').style.display='block'" class="inv-btn inv-btn--primary"><i class="fa fa-plus-circle"></i> Register Stock</button>
        </div>
    </div>

    <?php if (isset($_GET['msg'])):
        $msgs = [
            'registered' => ['ok', 'Stock registered to the warehouse.'],
            'issued'     => ['ok', 'Hardware issued to the customer.'],
            'returned'   => ['ok', 'Hardware returned to the warehouse.'],
            'faulty'     => ['ok', 'Marked as faulty.'],
            'issue_required' => ['warn', 'Pick a customer to issue the hardware to.'],
        ];
        $m = $msgs[$_GET['msg']] ?? null;
        if ($m): ?>
        <div class="inv-msg inv-msg--<?= $m[0] ?>"><i class="fa fa-circle-info"></i> <?= $m[1] ?></div>
        <?php endif; endif; ?>

    <div class="inv-grid">
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-boxes-stacked"></i></div><div><div class="inv-val"><?= number_format($total_items) ?></div><div class="inv-lbl">Total units</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-warehouse"></i></div><div><div class="inv-val"><?= number_format($status_map['in_stock'] ?? 0) ?></div><div class="inv-lbl">In stock</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand-active);"><i class="fa fa-right-long"></i></div><div><div class="inv-val"><?= number_format($status_map['issued'] ?? 0) ?></div><div class="inv-lbl">Issued</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-triangle-exclamation"></i></div><div><div class="inv-val"><?= number_format($status_map['faulty'] ?? 0) ?></div><div class="inv-lbl">Faulty</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-box-archive"></i></div><div><div class="inv-val"><?= number_format($status_map['retired'] ?? 0) ?></div><div class="inv-lbl">Retired</div></div></div>
    </div>

    <div class="inv-card">
        <div class="inv-card-head">
            <span><i class="fa fa-table" style="color:var(--ds-warning);margin-right:6px;"></i> Hardware (<?= number_format($total_items) ?>)</span>
            <a href="products.php" class="inv-link"><i class="fa fa-tags"></i> Manage products</a>
        </div>
        <?php if ($items && $items->num_rows > 0): ?>
        <div class="inv-card-body inv-card-body--flush">
        <table class="inv-table">
            <thead>
                <tr>
                    <th>Hardware</th><th>SN / MAC</th><th>Status</th><th>Location</th><th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php while ($i = $items->fetch_assoc()):
                $st = $i['status'];
                $st_cls = $st === 'in_stock' ? 'inv-green' : ($st === 'issued' ? 'inv-blue' : ($st === 'faulty' ? 'inv-red' : 'inv-gray'));
            ?>
                <tr>
                    <td>
                        <div class="inv-name"><?= htmlspecialchars($i['item_name']) ?></div>
                        <div class="inv-user"><?= htmlspecialchars($i['brand'] ?: '—') ?></div>
                    </td>
                    <td class="inv-mono">SN: <?= htmlspecialchars($i['serial_number'] ?: '—') ?><br>MAC: <?= htmlspecialchars($i['mac_address'] ?: '—') ?></td>
                    <td><span class="inv-pill <?= $st_cls ?>"><?= strtoupper($st) ?></span></td>
                    <td><?= $i['issued_to_user'] ? htmlspecialchars($i['issued_to_user']) : '<span class="inv-user">Warehouse</span>' ?></td>
                    <td>
                        <div style="display:flex;gap:5px;align-items:center;">
                            <?php if ($st === 'in_stock'): ?>
                                <button onclick="openIssueModal(<?= $i['id'] ?>, <?= htmlspecialchars(json_encode($i['item_name'])) ?>)" class="inv-action-btn inv-action-btn--issue"><i class="fa fa-right-long"></i> Issue</button>
                            <?php else: ?>
                                <a href="?return=<?= $i['id'] ?>" class="inv-action-btn inv-action-btn--return">Return</a>
                            <?php endif; ?>
                            <a href="?faulty=<?= $i['id'] ?>" class="inv-action-del" title="Mark faulty"><i class="fa fa-triangle-exclamation"></i></a>
                        </div>
                    </td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
        <div class="inv-empty">
            <i class="fa fa-box-open"></i>
            No hardware registered yet. Click <b>Register Stock</b> to add units — pick a product from the catalogue, or enter a name manually.
        </div>
        <?php endif; ?>
    </div>

</div>
</div>

<!-- Register Stock modal -->
<div id="addStockModal" class="inv-modal">
    <div class="inv-modal-box">
        <h3>Register New Hardware</h3>
        <form method="POST">
            <?php if ($has_products): ?>
            <div class="inv-field" style="margin-bottom:14px;">
                <label>Product (from catalogue)</label>
                <select name="product_id" id="productSelect" class="inv-input" onchange="onProductChange()">
                    <option value="">— manual entry —</option>
                    <?php
                    $products->data_seek(0);
                    while ($p = $products->fetch_assoc()): ?>
                    <option value="<?= $p['id'] ?>" data-name="<?= htmlspecialchars($p['name'], ENT_QUOTES) ?>" data-brand="<?= htmlspecialchars($p['brand'], ENT_QUOTES) ?>">
                        <?= htmlspecialchars(trim(($p['category'] ? $p['category'] . ' — ' : '') . $p['name'])) ?>
                    </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <?php else: ?>
            <div class="inv-empty" style="padding:14px;border:1px dashed var(--border-color);border-radius:9px;margin-bottom:14px;">
                <i class="fa fa-tags"></i>
                No products in the catalogue yet. <a href="products.php" class="inv-link">Add one first</a>, or enter details manually below.
            </div>
            <?php endif; ?>

            <div class="inv-field" style="margin-bottom:14px;">
                <label>Hardware / Item name</label>
                <input type="text" name="item_name" id="itemName" class="inv-input" placeholder="e.g. XPON ONU Huawei HG8546M">
            </div>
            <div class="inv-field" style="margin-bottom:14px;">
                <label>Brand</label>
                <input type="text" name="brand" id="itemBrand" class="inv-input" placeholder="e.g. Huawei">
            </div>
            <div class="inv-field" style="margin-bottom:14px;">
                <label>Serial Number *</label>
                <input type="text" name="serial_number" class="inv-input" required>
            </div>
            <div class="inv-field" style="margin-bottom:14px;">
                <label>MAC Address</label>
                <input type="text" name="mac_address" class="inv-input">
            </div>
            <button type="submit" name="add_stock" class="inv-btn inv-btn--primary" style="width:100%;justify-content:center;margin-bottom:10px;"><i class="fa fa-save"></i> Save to Warehouse</button>
            <button type="button" onclick="document.getElementById('addStockModal').style.display='none'" class="inv-btn" style="width:100%;justify-content:center;">Cancel</button>
            <?= csrf_field() ?>
        </form>
    </div>
</div>

<!-- Issue modal -->
<div id="issueModal" class="inv-modal">
    <div class="inv-modal-box">
        <h3>Issue Hardware</h3>
        <p id="issueItemName" style="color:var(--text-muted);font-weight:600;"></p>
        <form method="POST">
            <input type="hidden" name="item_id" id="issueItemId">
            <div class="inv-field" style="margin-bottom:16px;">
                <label>Customer Username</label>
                <input type="text" name="customer_user" class="inv-input" placeholder="e.g. bsd001" required>
            </div>
            <button type="submit" name="issue_stock" class="inv-btn inv-btn--primary" style="width:100%;justify-content:center;margin-bottom:10px;"><i class="fa fa-right-long"></i> Complete Assignment</button>
            <button type="button" onclick="document.getElementById('issueModal').style.display='none'" class="inv-btn" style="width:100%;justify-content:center;">Cancel</button>
            <?= csrf_field() ?>
        </form>
    </div>
</div>

<script>
(function () {
    var sel = document.getElementById('productSelect');
    if (!sel) return;
    window.onProductChange = function () {
        var opt = sel.options[sel.selectedIndex];
        var name = opt.getAttribute('data-name') || '';
        var brand = opt.getAttribute('data-brand') || '';
        // Only auto-fill the manual fields when a real product is chosen; leave
        // them alone for the "manual entry" option so typed values survive.
        if (sel.value) {
            document.getElementById('itemName').value = name;
            document.getElementById('itemBrand').value = brand;
        }
    };
})();

function openIssueModal(id, name) {
    document.getElementById('issueItemId').value = id;
    document.getElementById('issueItemName').innerText = name;
    document.getElementById('issueModal').style.display = 'block';
}
window.addEventListener('click', function (e) {
    ['addStockModal', 'issueModal'].forEach(function (id) {
        var m = document.getElementById(id);
        if (e.target === m) m.style.display = 'none';
    });
});
</script>

<?php include '../includes/footer.php'; ?>
