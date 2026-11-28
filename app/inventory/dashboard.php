<?php
/**
 * inventory/dashboard.php — the stock picture at a glance.
 *
 * Ported out of the old monolithic inventory.php: the analytics (distribution,
 * warehouse health, recent activity) now live here, while the register table
 * moved to inventory/items.php and the catalogue to inventory/products.php.
 */
require '../config.php';
require '../includes/auth.php';
requireView('inventory');

$page_title = 'Inventory Dashboard';
$active     = 'inventory';

$q = fn(string $sql) => $conn->query($sql)->fetch_assoc();

/* ── Headline counts ── */
$total_units = (int)($q("SELECT COUNT(*) v FROM inventory_items")['v'] ?? 0);
$in_stock    = (int)($q("SELECT COUNT(*) v FROM inventory_items WHERE status='in_stock'")['v'] ?? 0);
$issued      = (int)($q("SELECT COUNT(*) v FROM inventory_items WHERE status='issued'")['v'] ?? 0);
$faulty      = (int)($q("SELECT COUNT(*) v FROM inventory_items WHERE status='faulty'")['v'] ?? 0);
$retired     = (int)($q("SELECT COUNT(*) v FROM inventory_items WHERE status='retired'")['v'] ?? 0);
$product_cnt = (int)($q("SELECT COUNT(*) v FROM inventory_products")['v'] ?? 0);

/* ── Stock distribution by hardware type ── */
$type_stats = $conn->query("SELECT item_name, COUNT(*) c FROM inventory_items GROUP BY item_name ORDER BY c DESC");
$type_labels = [];
$type_counts = [];
while ($type_stats && ($r = $type_stats->fetch_assoc())) {
    $type_labels[] = $r['item_name'];
    $type_counts[] = (int)$r['c'];
}
$type_max = max(1, max($type_counts ?: [0]));

/* ── Warehouse health (status mix) ── */
$status_meta = [
    'in_stock' => ['#10b981', 'In stock'],
    'issued'   => ['#2563eb', 'Issued'],
    'faulty'   => ['#dc2626', 'Faulty'],
    'retired'  => ['#64748b', 'Retired'],
];
$status_counts = [
    'in_stock' => $in_stock,
    'issued'   => $issued,
    'faulty'   => $faulty,
    'retired'  => $retired,
];
$status_max = max(1, max($status_counts));

/* ── Recent activity ── */
$recent = $conn->query("
    SELECT item_name, brand, status, issued_to_user, created_at
      FROM inventory_items
     WHERE status <> 'in_stock'
     ORDER BY created_at DESC
     LIMIT 6
");

/* ── Recently registered (last 6 in_stock) ── */
$recent_in = $conn->query("
    SELECT item_name, brand, serial_number, created_at
      FROM inventory_items
     WHERE status = 'in_stock'
     ORDER BY created_at DESC
     LIMIT 6
");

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

.inv-cols{display:grid;grid-template-columns:1.55fr 1fr;gap:16px;align-items:start;}
@media (max-width:1100px){.inv-cols{grid-template-columns:1fr;}}
.inv-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;box-shadow:var(--ds-shadow-sm);overflow:hidden;}
.inv-card-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:700;color:var(--ds-ink);}
.inv-card-head a{font-size:11.5px;font-weight:600;color:var(--ds-warning);text-decoration:none;}
.inv-card-body{padding:16px 18px;}
.inv-chart{position:relative;height:200px;}

.inv-bar{margin-bottom:13px;}
.inv-bar:last-child{margin-bottom:0;}
.inv-bar-top{display:flex;justify-content:space-between;font-size:12px;font-weight:600;color:var(--ds-ink-2);margin-bottom:5px;}
.inv-track{height:8px;border-radius:20px;background:var(--bg-input,var(--ds-surface-2));overflow:hidden;}
.inv-fill{height:100%;border-radius:20px;transition:width .4s;}

.inv-table{width:100%;border-collapse:collapse;font-size:12.5px;}
.inv-table th{text-align:left;padding:9px 12px;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);border-bottom:1px solid var(--ds-line);white-space:nowrap;}
.inv-table td{padding:10px 12px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle;}
.inv-table tr:last-child td{border-bottom:none;}
.inv-table tr:hover td{background:var(--bg-input,var(--ds-surface-2));}
.inv-name{font-weight:600;}
.inv-user{font-size:11.5px;color:var(--ds-ink-3);}

.inv-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.inv-green{background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);}
.inv-blue{background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand-active);}
.inv-red{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}
.inv-gray{background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);}

.inv-empty{padding:30px 20px;text-align:center;color:var(--ds-ink-3);font-size:13px;}
.inv-empty i{font-size:24px;display:block;margin-bottom:9px;opacity:.45;}
.inv-note{font-size:11.5px;color:var(--ds-ink-3);}
</style>

<div class="main" role="main">
<div class="inv-wrap">

    <div class="inv-head">
        <div>
            <h2 class="inv-title"><i class="fa fa-boxes-stacked" style="color:var(--ds-warning);"></i> Inventory Dashboard</h2>
            <p class="inv-sub"><?= date('l, d F Y') ?> — warehouse status and recent hardware movement.</p>
        </div>
        <div class="inv-actions">
            <a href="items.php" class="inv-btn"><i class="fa fa-list"></i> Stock List</a>
            <a href="products.php" class="inv-btn inv-btn--primary"><i class="fa fa-tags"></i> Products</a>
        </div>
    </div>

    <div class="inv-grid">
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-boxes-stacked"></i></div><div><div class="inv-val"><?= number_format($total_units) ?></div><div class="inv-lbl">Total units</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-warehouse"></i></div><div><div class="inv-val"><?= number_format($in_stock) ?></div><div class="inv-lbl">In stock</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand-active);"><i class="fa fa-right-long"></i></div><div><div class="inv-val"><?= number_format($issued) ?></div><div class="inv-lbl">Issued</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-triangle-exclamation"></i></div><div><div class="inv-val"><?= number_format($faulty) ?></div><div class="inv-lbl">Faulty</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-box-archive"></i></div><div><div class="inv-val"><?= number_format($retired) ?></div><div class="inv-lbl">Retired</div></div></div>
        <div class="inv-stat"><div class="inv-ico" style="background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);"><i class="fa fa-tags"></i></div><div><div class="inv-val"><?= number_format($product_cnt) ?></div><div class="inv-lbl">Products</div></div></div>
    </div>

    <div class="inv-cols">
        <div class="inv-card">
            <div class="inv-card-head">
                <span><i class="fa fa-chart-column" style="color:var(--ds-warning);margin-right:6px;"></i> Stock distribution by type</span>
                <span class="inv-note"><?= $total_units > 0 ? number_format($type_max) . ' max / type' : 'no stock yet' ?></span>
            </div>
            <div class="inv-card-body">
                <div class="inv-chart"><canvas id="invDist"></canvas></div>
            </div>
        </div>

        <div class="inv-card">
            <div class="inv-card-head">
                <span><i class="fa fa-heart-pulse" style="color:var(--ds-danger);margin-right:6px;"></i> Warehouse health</span>
            </div>
            <div class="inv-card-body">
                <?php foreach ($status_meta as $k => [$colour, $label]): ?>
                <div class="inv-bar">
                    <div class="inv-bar-top"><span><?= $label ?></span><span><?= number_format($status_counts[$k]) ?></span></div>
                    <div class="inv-track"><div class="inv-fill" style="width:<?= round($status_counts[$k] / $status_max * 100) ?>%;background:<?= $colour ?>;"></div></div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="inv-cols">
        <div class="inv-card">
            <div class="inv-card-head">
                <span><i class="fa fa-right-long" style="color:var(--ds-brand);margin-right:6px;"></i> Recently issued / faulty</span>
                <a href="items.php">Open list →</a>
            </div>
            <?php if ($recent && $recent->num_rows > 0): ?>
            <table class="inv-table">
                <thead><tr><th>Hardware</th><th>Status</th><th>Location</th><th>When</th></tr></thead>
                <tbody>
                <?php while ($r = $recent->fetch_assoc()):
                    $st = $r['status'];
                    $cls = $st === 'issued' ? 'inv-blue' : ($st === 'faulty' ? 'inv-red' : 'inv-gray');
                ?>
                    <tr>
                        <td><div class="inv-name"><?= htmlspecialchars($r['item_name']) ?></div><div class="inv-user"><?= htmlspecialchars($r['brand'] ?: '—') ?></div></td>
                        <td><span class="inv-pill <?= $cls ?>"><?= strtoupper($st) ?></span></td>
                        <td><?= $r['issued_to_user'] ? htmlspecialchars($r['issued_to_user']) : '<span class="inv-user">Warehouse</span>' ?></td>
                        <td class="inv-user"><?= date('d M Y', strtotime($r['created_at'])) ?></td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="inv-empty"><i class="fa fa-circle-check" style="color:var(--ds-success);"></i> Nothing issued or flagged yet.</div>
            <?php endif; ?>
        </div>

        <div class="inv-card">
            <div class="inv-card-head">
                <span><i class="fa fa-plus-circle" style="color:var(--ds-success);margin-right:6px;"></i> Recently registered</span>
                <a href="items.php">Open list →</a>
            </div>
            <?php if ($recent_in && $recent_in->num_rows > 0): ?>
            <table class="inv-table">
                <thead><tr><th>Hardware</th><th>SN</th><th>When</th></tr></thead>
                <tbody>
                <?php while ($r = $recent_in->fetch_assoc()): ?>
                    <tr>
                        <td><div class="inv-name"><?= htmlspecialchars($r['item_name']) ?></div><div class="inv-user"><?= htmlspecialchars($r['brand'] ?: '—') ?></div></td>
                        <td class="inv-user"><?= htmlspecialchars($r['serial_number'] ?: '—') ?></td>
                        <td class="inv-user"><?= date('d M Y', strtotime($r['created_at'])) ?></td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="inv-empty"><i class="fa fa-box-open"></i> No stock registered yet.</div>
            <?php endif; ?>
        </div>
    </div>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function () {
    var el = document.getElementById('invDist');
    if (!el || typeof Chart === 'undefined') return;

    var css = getComputedStyle(document.documentElement);
    var gridC = css.getPropertyValue('--border-color').trim() || '#e2e8f0';
    var textC = css.getPropertyValue('--text-muted').trim() || '#94a3b8';

    new Chart(el, {
        type: 'bar',
        data: {
            labels: <?= json_encode($type_labels) ?>,
            datasets: [{
                data: <?= json_encode($type_counts) ?>,
                backgroundColor: 'rgba(217,119,6,.16)',
                borderColor: '#d97706',
                borderWidth: 1.5,
                borderRadius: 4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: c => c.parsed.y + (c.parsed.y === 1 ? ' unit' : ' units') } }
            },
            scales: {
                x: { grid: { display: false }, ticks: { font: { size: 10 }, color: textC, maxRotation: 45 } },
                y: { beginAtZero: true, grid: { color: gridC }, ticks: { font: { size: 10 }, color: textC, precision: 0 } }
            }
        }
    });
})();
</script>

<?php include '../includes/footer.php'; ?>
