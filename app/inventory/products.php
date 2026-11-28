<?php
/**
 * inventory/products.php — the hardware catalogue ("Produce").
 *
 * This is the master list of the product types the ISP buys and stocks
 * (ONUs, routers, fibre rolls, …). It replaces the hard-coded <select> that
 * used to live inside the stock-registration form: every unit registered in
 * inventory/items.php is now linked back to a row here via inventory_items.product_id.
 */
require '../config.php';
require '../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
csrf_verify();
requireView('inventory');

$page_title = 'Inventory Products';
$active     = 'inventory';

/* ── Add ── */
if (isset($_POST['add_product'])) {
    $category = trim($_POST['category'] ?? '');
    $name     = trim($_POST['name'] ?? '');
    $brand    = trim($_POST['brand'] ?? '');
    $model    = trim($_POST['model'] ?? '');
    $cost     = (float)($_POST['cost_price'] ?? 0);
    $sale     = (float)($_POST['sale_price'] ?? 0);
    $unit     = trim($_POST['unit'] ?? '') ?: 'pcs';

    if ($name !== '') {
        $stmt = $conn->prepare("
            INSERT INTO inventory_products (category, name, brand, model, cost_price, sale_price, unit)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("ssssdds", $category, $name, $brand, $model, $cost, $sale, $unit);
        $stmt->execute();
        header("Location: products.php?msg=added");
        exit;
    }
    header("Location: products.php?msg=name_required");
    exit;
}

/* ── Edit ── */
if (isset($_POST['edit_product'])) {
    $id       = (int)($_POST['id'] ?? 0);
    $category = trim($_POST['category'] ?? '');
    $name     = trim($_POST['name'] ?? '');
    $brand    = trim($_POST['brand'] ?? '');
    $model    = trim($_POST['model'] ?? '');
    $cost     = (float)($_POST['cost_price'] ?? 0);
    $sale     = (float)($_POST['sale_price'] ?? 0);
    $unit     = trim($_POST['unit'] ?? '') ?: 'pcs';

    if ($id > 0 && $name !== '') {
        $stmt = $conn->prepare("
            UPDATE inventory_products
               SET category=?, name=?, brand=?, model=?, cost_price=?, sale_price=?, unit=?
             WHERE id=?
        ");
        $stmt->bind_param("ssssddsi", $category, $name, $brand, $model, $cost, $sale, $unit, $id);
        $stmt->execute();
        header("Location: products.php?msg=updated");
        exit;
    }
    header("Location: products.php?msg=name_required");
    exit;
}

/* ── Delete (blocked if any stock unit references the product) ── */
if (isset($_GET['delete'])) {
    $id  = (int)$_GET['delete'];
    $used = (int)($conn->query("SELECT COUNT(*) v FROM inventory_items WHERE product_id=$id")->fetch_assoc()['v'] ?? 0);
    if ($used > 0) {
        header("Location: products.php?msg=inuse");
        exit;
    }
    $conn->query("DELETE FROM inventory_products WHERE id=$id");
    header("Location: products.php?msg=deleted");
    exit;
}

$products = $conn->query("SELECT * FROM inventory_products ORDER BY category ASC, name ASC");
$total_products = (int)($conn->query("SELECT COUNT(*) v FROM inventory_products")->fetch_assoc()['v'] ?? 0);

/* How many stock units each product currently has on the books. */
$stock_counts = [];
$sr = $conn->query("SELECT product_id, COUNT(*) v FROM inventory_items WHERE product_id IS NOT NULL GROUP BY product_id");
while ($sr && ($row = $sr->fetch_assoc())) {
    $stock_counts[$row['product_id']] = (int)$row['v'];
}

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

.inv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(168px,1fr));gap:13px;}
.inv-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:15px 17px;display:flex;align-items:center;gap:12px;box-shadow:var(--ds-shadow-sm);}
.inv-ico{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);}
.inv-val{font-size:21px;font-weight:800;color:var(--ds-ink);line-height:1.1;}
.inv-lbl{font-size:10.5px;font-weight:700;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.45px;margin-top:3px;}

.inv-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;box-shadow:var(--ds-shadow-sm);overflow:hidden;}
.inv-card-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:700;color:var(--ds-ink);}
.inv-card-body{padding:16px 18px;}

.inv-table{width:100%;border-collapse:collapse;font-size:12.5px;}
.inv-table th{text-align:left;padding:10px 12px;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);border-bottom:1px solid var(--ds-line);white-space:nowrap;}
.inv-table td{padding:11px 12px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle;}
.inv-table tr:last-child td{border-bottom:none;}
.inv-table tr:hover td{background:var(--bg-input,var(--ds-surface-2));}
.inv-name{font-weight:600;}
.inv-user{font-size:11.5px;color:var(--ds-ink-3);}
.inv-mono{font-size:11px;color:var(--ds-ink-2);}
.inv-price{font-weight:700;}
.inv-price--cost{color:var(--ds-ink-2);}
.inv-price--sale{color:var(--ds-success);}

.inv-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.inv-amber{background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);}
.inv-gray{background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);}

.inv-empty{padding:34px 20px;text-align:center;color:var(--ds-ink-3);font-size:13px;}
.inv-empty i{font-size:26px;display:block;margin-bottom:9px;opacity:.45;}

.inv-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;align-items:end;}
.inv-field{display:flex;flex-direction:column;gap:5px;}
.inv-field label{font-size:11px;font-weight:700;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.3px;}
.inv-input{width:100%;padding:9px 11px;border:1px solid var(--ds-line);border-radius:8px;background:var(--bg-input,var(--ds-surface-2));color:var(--ds-ink);font-size:13px;}
.inv-input:focus{outline:none;border-color:var(--ds-warning);}

.inv-msg{padding:10px 14px;border-radius:9px;font-size:12.5px;font-weight:600;margin-bottom:4px;}
.inv-msg--ok{background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);}
.inv-msg--warn{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}

.inv-link{color:var(--ds-warning);text-decoration:none;font-weight:600;font-size:11.5px;}
.inv-link:hover{text-decoration:underline;}

/* Modal */
.inv-modal{display:none;position:fixed;z-index:9999;left:0;top:0;width:100%;height:100%;background:rgba(0,0,0,.5);backdrop-filter:blur(3px);}
.inv-modal-box{background:var(--ds-surface);margin:6% auto;padding:24px;border-radius:15px;width:440px;max-width:92%;box-shadow:0 20px 40px rgba(0,0,0,.2);}
.inv-modal-box h3{margin:0 0 16px;font-size:16px;color:var(--ds-ink);}
</style>

<div class="main" role="main">
<div class="inv-wrap">

    <div class="inv-head">
        <div>
            <h2 class="inv-title"><i class="fa fa-boxes-stacked" style="color:var(--ds-warning);"></i> Inventory Products</h2>
            <p class="inv-sub">The catalogue of hardware types you buy and stock. Used by the Stock List when registering new units.</p>
        </div>
        <div class="inv-actions">
            <a href="dashboard.php" class="inv-btn"><i class="fa fa-gauge-high"></i> Dashboard</a>
            <a href="items.php" class="inv-btn"><i class="fa fa-list"></i> Stock List</a>
        </div>
    </div>

    <?php if (isset($_GET['msg'])):
        $msgs = [
            'added'   => ['ok', 'Product added to the catalogue.'],
            'updated' => ['ok', 'Product updated.'],
            'deleted' => ['ok', 'Product deleted.'],
            'inuse'   => ['warn', 'Cannot delete — stock units are still linked to this product.'],
            'name_required' => ['warn', 'A product name is required.'],
        ];
        $m = $msgs[$_GET['msg']] ?? null;
        if ($m): ?>
        <div class="inv-msg inv-msg--<?= $m[0] ?>"><i class="fa fa-circle-info"></i> <?= $m[1] ?></div>
        <?php endif; endif; ?>

    <div class="inv-grid">
        <div class="inv-stat">
            <div class="inv-ico"><i class="fa fa-tags"></i></div>
            <div><div class="inv-val"><?= number_format($total_products) ?></div><div class="inv-lbl">Products</div></div>
        </div>
    </div>

    <div class="inv-card">
        <div class="inv-card-head">
            <span><i class="fa fa-plus-circle" style="color:var(--ds-warning);margin-right:6px;"></i> Add Product</span>
        </div>
        <div class="inv-card-body">
            <form method="POST" class="inv-form">
                <div class="inv-field">
                    <label>Category</label>
                    <input type="text" name="category" class="inv-input" placeholder="e.g. ONU, Router, Fiber">
                </div>
                <div class="inv-field">
                    <label>Product Name *</label>
                    <input type="text" name="name" class="inv-input" placeholder="e.g. XPON ONU Huawei HG8546M" required>
                </div>
                <div class="inv-field">
                    <label>Brand</label>
                    <input type="text" name="brand" class="inv-input" placeholder="e.g. Huawei">
                </div>
                <div class="inv-field">
                    <label>Model</label>
                    <input type="text" name="model" class="inv-input" placeholder="e.g. HG8546M">
                </div>
                <div class="inv-field">
                    <label>Cost (Rs)</label>
                    <input type="number" step="0.01" min="0" name="cost_price" class="inv-input" placeholder="0.00">
                </div>
                <div class="inv-field">
                    <label>Sale (Rs)</label>
                    <input type="number" step="0.01" min="0" name="sale_price" class="inv-input" placeholder="0.00">
                </div>
                <div class="inv-field">
                    <label>Unit</label>
                    <input type="text" name="unit" class="inv-input" value="pcs">
                </div>
                <div class="inv-field">
                    <button type="submit" name="add_product" class="inv-btn inv-btn--primary" style="width:100%;justify-content:center;"><i class="fa fa-save"></i> Add Product</button>
                </div>
                <?= csrf_field() ?>
            </form>
        </div>
    </div>

    <div class="inv-card">
        <div class="inv-card-head">
            <span><i class="fa fa-list" style="color:var(--ds-warning);margin-right:6px;"></i> Catalogue (<?= number_format($total_products) ?>)</span>
        </div>
        <?php if ($products && $products->num_rows > 0): ?>
        <table class="inv-table">
            <thead>
                <tr>
                    <th>Category</th><th>Name</th><th>Brand / Model</th>
                    <th>Cost</th><th>Sale</th><th>Unit</th><th>In Stock</th><th></th>
                </tr>
            </thead>
            <tbody>
            <?php while ($p = $products->fetch_assoc()):
                $in_stock = $stock_counts[$p['id']] ?? 0;
            ?>
                <tr>
                    <td><?= $p['category'] ? '<span class="inv-pill inv-amber">'.htmlspecialchars($p['category']).'</span>' : '<span class="inv-user">—</span>' ?></td>
                    <td><div class="inv-name"><?= htmlspecialchars($p['name']) ?></div></td>
                    <td><span class="inv-user"><?= htmlspecialchars($p['brand'] ?: '—') ?></span><?= $p['model'] ? ' / <span class="inv-mono">'.htmlspecialchars($p['model']).'</span>' : '' ?></td>
                    <td class="inv-price inv-price--cost">Rs <?= number_format($p['cost_price'], 2) ?></td>
                    <td class="inv-price inv-price--sale">Rs <?= number_format($p['sale_price'], 2) ?></td>
                    <td><span class="inv-user"><?= htmlspecialchars($p['unit']) ?></span></td>
                    <td><?= $in_stock > 0 ? '<span class="inv-pill inv-gray">'.$in_stock.'</span>' : '<span class="inv-user">0</span>' ?></td>
                    <td style="white-space:nowrap;">
                        <a href="#" class="inv-link" onclick="openEdit(<?= $p['id'] ?>, <?= htmlspecialchars(json_encode($p['category'])) ?>, <?= htmlspecialchars(json_encode($p['name'])) ?>, <?= htmlspecialchars(json_encode($p['brand'])) ?>, <?= htmlspecialchars(json_encode($p['model'])) ?>, <?= (float)$p['cost_price'] ?>, <?= (float)$p['sale_price'] ?>, <?= htmlspecialchars(json_encode($p['unit'])) ?>);return false;">Edit</a>
                        &nbsp;·&nbsp;
                        <a href="?delete=<?= $p['id'] ?>" class="inv-link" style="color:var(--ds-danger);" onclick="return confirm('Delete this product? This cannot be undone if no stock references it.');">Delete</a>
                    </td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="inv-empty">
            <i class="fa fa-box-open"></i>
            No products yet. Add your first hardware type above — then register stock against it from the Stock List.
        </div>
        <?php endif; ?>
    </div>

</div>
</div>

<!-- Edit modal -->
<div id="editModal" class="inv-modal">
    <div class="inv-modal-box">
        <h3>Edit Product</h3>
        <form method="POST" class="inv-form">
            <input type="hidden" name="id" id="edId">
            <div class="inv-field">
                <label>Category</label>
                <input type="text" name="category" id="edCategory" class="inv-input">
            </div>
            <div class="inv-field">
                <label>Product Name *</label>
                <input type="text" name="name" id="edName" class="inv-input" required>
            </div>
            <div class="inv-field">
                <label>Brand</label>
                <input type="text" name="brand" id="edBrand" class="inv-input">
            </div>
            <div class="inv-field">
                <label>Model</label>
                <input type="text" name="model" id="edModel" class="inv-input">
            </div>
            <div class="inv-field">
                <label>Cost (Rs)</label>
                <input type="number" step="0.01" min="0" name="cost_price" id="edCost" class="inv-input">
            </div>
            <div class="inv-field">
                <label>Sale (Rs)</label>
                <input type="number" step="0.01" min="0" name="sale_price" id="edSale" class="inv-input">
            </div>
            <div class="inv-field">
                <label>Unit</label>
                <input type="text" name="unit" id="edUnit" class="inv-input">
            </div>
            <div class="inv-field" style="grid-column:1/-1;display:flex;gap:8px;">
                <button type="submit" name="edit_product" class="inv-btn inv-btn--primary" style="flex:1;justify-content:center;"><i class="fa fa-save"></i> Save</button>
                <button type="button" onclick="document.getElementById('editModal').style.display='none'" class="inv-btn" style="flex:1;justify-content:center;">Cancel</button>
            </div>
            <?= csrf_field() ?>
        </form>
    </div>
</div>

<script>
function openEdit(id, category, name, brand, model, cost, sale, unit) {
    document.getElementById('edId').value = id;
    document.getElementById('edCategory').value = category || '';
    document.getElementById('edName').value = name || '';
    document.getElementById('edBrand').value = brand || '';
    document.getElementById('edModel').value = model || '';
    document.getElementById('edCost').value = cost || 0;
    document.getElementById('edSale').value = sale || 0;
    document.getElementById('edUnit').value = unit || 'pcs';
    document.getElementById('editModal').style.display = 'block';
}
window.addEventListener('click', function(e){
    var m = document.getElementById('editModal');
    if (e.target === m) m.style.display = 'none';
});
</script>

<?php include '../includes/footer.php'; ?>
