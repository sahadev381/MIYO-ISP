<?php
include 'config.php';
include 'includes/auth.php';
requireView('financial');
$page_title = "Estimated Collection";
$active     = "financial";

$today       = date('Y-m-d');
$month_start = date('Y-m-01');
$month_end   = date('Y-m-t');

/* ── This month collected ── */
$collected = (float)$conn->query("SELECT COALESCE(SUM(final_amount),0) v FROM invoices WHERE status='paid' AND created_at BETWEEN '$month_start' AND '$month_end 23:59:59'")->fetch_assoc()['v'];

/* ── Expiring this month ── */
$expiring = $conn->query("
    SELECT c.username,c.full_name,c.phone,c.expiry,c.status,
           p.name plan_name, COALESCE(p.price_1m,p.price) plan_price,
           b.name branch_name,
           (SELECT status FROM invoices WHERE username=c.username ORDER BY id DESC LIMIT 1) last_inv_status
    FROM customers c
    LEFT JOIN plans p ON c.plan_id=p.id
    LEFT JOIN branches b ON c.branch_id=b.id
    WHERE c.expiry > '$today' AND c.expiry <= '$month_end'
      /* strictly after today: expiry == today already counts as expired */
    ORDER BY c.expiry ASC
")->fetch_all(MYSQLI_ASSOC);

/* ── Expired not renewed ── */
$expired = $conn->query("
    SELECT c.username,c.full_name,c.phone,c.expiry,
           p.name plan_name, COALESCE(p.price_1m,p.price) plan_price,
           b.name branch_name,
           DATEDIFF('$today',c.expiry) days_expired
    FROM customers c
    LEFT JOIN plans p ON c.plan_id=p.id
    LEFT JOIN branches b ON c.branch_id=b.id
    WHERE c.expiry <= '$today' AND c.status <> 'inactive'
    ORDER BY c.expiry DESC LIMIT 300
")->fetch_all(MYSQLI_ASSOC);

$estimated = array_sum(array_column($expiring,'plan_price'));
$overdue   = array_sum(array_column($expired, 'plan_price'));

/* The table above is capped at 300 rows, and cron_block_expired.php rewrites
   expired customers to status='blocked' (so the old `status='active'` filter
   matched nothing and these two KPIs always read 0). Count the whole
   population separately so the cards show real numbers. */
$expired_total = (int)($conn->query(
    "SELECT COUNT(*) v FROM customers c
     WHERE c.expiry <= '$today' AND c.status <> 'inactive'"
)->fetch_assoc()['v'] ?? 0);
$overdue_total = (float)($conn->query(
    "SELECT COALESCE(SUM(COALESCE(p.price_1m, p.price)), 0) v
     FROM customers c LEFT JOIN plans p ON c.plan_id = p.id
     WHERE c.expiry <= '$today' AND c.status <> 'inactive'"
)->fetch_assoc()['v'] ?? 0);

/* ── Admin collection this month ── */
$admin_coll = $conn->query("SELECT admin, COUNT(*) cnt, SUM(final_amount) amt FROM invoices WHERE status='paid' AND created_at BETWEEN '$month_start' AND '$month_end 23:59:59' GROUP BY admin ORDER BY amt DESC")->fetch_all(MYSQLI_ASSOC);

/* ── Daily trend ── */
$daily  = $conn->query("SELECT DAY(MIN(created_at)) d, SUM(final_amount) amt FROM invoices WHERE status='paid' AND created_at BETWEEN '$month_start' AND '$month_end 23:59:59' GROUP BY DAY(created_at) ORDER BY d")->fetch_all(MYSQLI_ASSOC);
$dlbls  = array_column($daily,'d');
$damts  = array_map(fn($r)=>(float)$r['amt'], $daily);

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.fn-nav{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;}
.fn-nav-link{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;font-size:12.5px;font-weight:600;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.fn-nav-link:hover{border-color:var(--ds-brand);color:var(--ds-brand);text-decoration:none;}
.fn-nav-link.active{background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);}
.fc-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:14px;margin-bottom:20px;}
.fc-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:16px;display:flex;align-items:center;gap:12px;box-shadow:var(--ds-shadow-sm);}
.fc-stat-icon{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;}
.fc-stat-val{font-size:18px;font-weight:800;color:var(--ds-ink);line-height:1.1;}
.fc-stat-lbl{font-size:11px;font-weight:600;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.4px;margin-top:2px;}
.fc-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;overflow:hidden;box-shadow:var(--ds-shadow-sm);margin-bottom:16px;}
.fc-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);font-size:14px;font-weight:700;color:var(--ds-ink);border-left:4px solid transparent;display:flex;align-items:center;justify-content:space-between;}
.fc-t{width:100%;border-collapse:collapse;font-size:12.5px;}
.fc-t th{padding:9px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;}
.fc-t td{padding:9px 14px;border-bottom:1px solid var(--ds-line);vertical-align:middle;}
.fc-t tr:last-child td{border-bottom:none;}
.fc-t tbody tr:hover td{background:color-mix(in srgb, var(--ds-brand) 4%, transparent);}
.fc-badge{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:20px;font-size:10.5px;font-weight:700;}
.fcb-green{background:var(--ds-success-soft);color:var(--ds-success);}.fcb-red{background:var(--ds-danger-soft);color:var(--ds-danger);}
.fcb-amber{background:var(--ds-warning-soft);color:var(--ds-warning);}.fcb-blue{background:var(--ds-brand-soft);color:var(--ds-brand-active);}
</style>

<div class="main" role="main">
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-calendar-check" style="color:var(--ds-warning);"></i> Estimated Collection
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);"><?= date('F Y') ?> forecast</p>
    </div>
</div>

<div class="fn-nav">
    <a href="/isp-system/finance_dashboard.php" class="fn-nav-link"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <a href="/isp-system/finance_invoices.php" class="fn-nav-link"><i class="fa fa-file-invoice"></i> Invoices</a>
    <a href="/isp-system/finance_collection.php" class="fn-nav-link active"><i class="fa fa-calendar-check"></i> Collection</a>
    <a href="/isp-system/finance_balances.php" class="fn-nav-link"><i class="fa fa-wallet"></i> Balances</a>
</div>


<!-- Stats -->
<div class="fc-stats">
    <div class="fc-stat"><div class="fc-stat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-coins"></i></div><div><div class="fc-stat-val">Rs <?= number_format($collected) ?></div><div class="fc-stat-lbl">Collected This Month</div></div></div>
    <div class="fc-stat"><div class="fc-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-chart-line"></i></div><div><div class="fc-stat-val">Rs <?= number_format($estimated) ?></div><div class="fc-stat-lbl">Expected (Expiring)</div></div></div>
    <div class="fc-stat"><div class="fc-stat-icon" style="background:var(--ds-danger-soft);color:var(--ds-danger);"><i class="fa fa-triangle-exclamation"></i></div><div><div class="fc-stat-val">Rs <?= number_format($overdue_total) ?></div><div class="fc-stat-lbl">Overdue Potential</div></div></div>
    <div class="fc-stat"><div class="fc-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-users"></i></div><div><div class="fc-stat-val"><?= count($expiring) ?></div><div class="fc-stat-lbl">Expiring This Month</div></div></div>
    <div class="fc-stat"><div class="fc-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-calendar-xmark"></i></div><div><div class="fc-stat-val"><?= $expired_total ?></div><div class="fc-stat-lbl">Expired Pending</div></div></div>
    <?php if (!empty($admin_coll)): ?>
    <div class="fc-stat"><div class="fc-stat-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);"><i class="fa fa-user-shield"></i></div><div><div class="fc-stat-val"><?= htmlspecialchars($admin_coll[0]['admin']) ?></div><div class="fc-stat-lbl">Top · Rs <?= number_format($admin_coll[0]['amt']) ?></div></div></div>
    <?php endif; ?>
</div>

<!-- Daily chart + Admin collection -->
<div style="display:grid;grid-template-columns:2fr 1fr;gap:16px;margin-bottom:16px;">
    <div class="fc-card">
        <div class="fc-head" style="border-left-color:var(--ds-success);"><span><i class="fa fa-chart-bar" style="color:var(--ds-success);margin-right:8px;"></i> Daily Collection This Month</span></div>
        <div style="padding:16px;"><canvas id="dayChart" height="80"></canvas></div>
    </div>
    <div class="fc-card">
        <div class="fc-head" style="border-left-color:var(--ds-warning);"><span><i class="fa fa-user-shield" style="color:var(--ds-warning);margin-right:8px;"></i> Admin Collection</span></div>
        <div>
        <?php $maxA = !empty($admin_coll) ? (float)$admin_coll[0]['amt'] : 1;
        foreach ($admin_coll as $i => $a): $pct=round($a['amt']/$maxA*100); ?>
        <div style="padding:10px 16px;border-bottom:1px solid var(--border-color);display:flex;align-items:center;gap:10px;">
            <span style="font-size:11px;font-weight:800;color:var(--text-muted);width:16px;"><?=$i+1?></span>
            <div style="flex:1;min-width:0;">
                <div style="font-size:12.5px;font-weight:600;"><?=htmlspecialchars($a['admin'])?></div>
                <div style="height:5px;background:var(--border-color);border-radius:10px;margin-top:3px;overflow:hidden;"><div style="height:100%;width:<?=$pct?>%;background:var(--ds-warning);border-radius:10px;"></div></div>
            </div>
            <div style="text-align:right;">
                <div style="font-size:13px;font-weight:800;color:var(--ds-success);">Rs <?=number_format($a['amt'])?></div>
                <div style="font-size:10.5px;color:var(--text-muted);"><?=$a['cnt']?> inv</div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Expiring this month -->
<div class="fc-card">
    <div class="fc-head" style="border-left-color:var(--ds-brand);">
        <span><i class="fa fa-calendar-days" style="color:var(--ds-brand);margin-right:8px;"></i> Expiring This Month</span>
        <span style="font-size:12px;color:var(--text-muted);">Est. Rs <?= number_format($estimated) ?></span>
    </div>
    <div style="overflow-x:auto;">
    <table class="fc-t">
        <thead><tr>
            <th>Customer</th><th>Phone</th><th>Plan</th>
            <th>Est. Amount</th><th>Expiry</th><th>Last Invoice</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($expiring as $cu):
            $days = (int)ceil((strtotime($cu['expiry'])-time())/86400);
            $dcls = $days<=2?'fcb-red':($days<=7?'fcb-amber':'fcb-blue');
        ?>
        <tr>
            <td><a href="user_view.php?user=<?=urlencode($cu['username'])?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?=htmlspecialchars($cu['username'])?></a><?php if($cu['full_name']): ?><div style="font-size:11px;color:var(--text-muted);"><?=htmlspecialchars($cu['full_name'])?></div><?php endif; ?></td>
            <td><a href="tel:<?=htmlspecialchars($cu['phone']??'')?>" style="color:var(--ds-brand);text-decoration:none;"><?=htmlspecialchars($cu['phone']??'—')?></a></td>
            <td style="font-size:12px;"><?=htmlspecialchars($cu['plan_name']??'—')?></td>
            <td style="font-weight:700;color:var(--ds-success);">Rs <?=number_format($cu['plan_price'])?></td>
            <td><span style="font-weight:600;color:<?=$days<=2?'var(--ds-danger)':($days<=7?'var(--ds-warning)':'var(--ds-success)')?>"><?=$cu['expiry']?></span> <span class="fc-badge <?=$dcls?>"><?=$days?>d</span></td>
            <td><?php if($cu['last_inv_status']): ?><span class="fc-badge <?=$cu['last_inv_status']==='paid'?'fcb-green':($cu['last_inv_status']==='unpaid'?'fcb-red':'fcb-amber')?>"><?=ucfirst($cu['last_inv_status'])?></span><?php else: ?><span style="font-size:12px;color:var(--text-muted);">None</span><?php endif; ?></td>
            <td><a href="user_view.php?user=<?=urlencode($cu['username'])?>&tab=renew" class="fc-badge fcb-blue" style="text-decoration:none;"><i class="fa fa-rotate-right" style="font-size:9px;"></i> Renew</a></td>
        </tr>
        <?php endforeach; if(empty($expiring)): ?>
        <tr><td colspan="7" style="padding:30px;text-align:center;color:var(--text-muted);">No customers expiring this month.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<!-- Expired not renewed -->
<div class="fc-card">
    <div class="fc-head" style="border-left-color:var(--ds-danger);">
        <span><i class="fa fa-triangle-exclamation" style="color:var(--ds-danger);margin-right:8px;"></i> Expired — Not Yet Renewed</span>
        <span style="font-size:12px;color:var(--text-muted);">Overdue Rs <?= number_format($overdue_total) ?></span>
    </div>
    <div style="overflow-x:auto;">
    <table class="fc-t">
        <thead><tr><th>Customer</th><th>Phone</th><th>Plan</th><th>Est. Amount</th><th>Expired</th><th>Days Ago</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($expired as $cu): ?>
        <tr style="<?=$cu['days_expired']>30?'background:color-mix(in srgb, var(--ds-danger) 4%, transparent);':''?>">
            <td><a href="user_view.php?user=<?=urlencode($cu['username'])?>" style="color:var(--ds-danger);font-weight:600;text-decoration:none;"><?=htmlspecialchars($cu['username'])?></a><?php if($cu['full_name']): ?><div style="font-size:11px;color:var(--text-muted);"><?=htmlspecialchars($cu['full_name'])?></div><?php endif; ?></td>
            <td><a href="tel:<?=htmlspecialchars($cu['phone']??'')?>" style="color:var(--ds-brand);text-decoration:none;"><?=htmlspecialchars($cu['phone']??'—')?></a></td>
            <td style="font-size:12px;"><?=htmlspecialchars($cu['plan_name']??'—')?></td>
            <td style="font-weight:700;color:var(--ds-danger);">Rs <?=number_format($cu['plan_price'])?></td>
            <td style="color:var(--ds-danger);font-weight:600;"><?=$cu['expiry']?></td>
            <td><span class="fc-badge fcb-red"><?=$cu['days_expired']?>d ago</span></td>
            <td><a href="user_view.php?user=<?=urlencode($cu['username'])?>&tab=renew" class="fc-badge fcb-blue" style="text-decoration:none;"><i class="fa fa-rotate-right" style="font-size:9px;"></i> Renew</a></td>
        </tr>
        <?php endforeach; if(empty($expired)): ?>
        <tr><td colspan="7" style="padding:30px;text-align:center;color:var(--text-muted);"><i class="fa fa-check-circle" style="font-size:26px;display:block;margin-bottom:8px;color:var(--ds-success);"></i>No expired customers pending.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
new Chart(document.getElementById('dayChart'),{type:'bar',data:{labels:<?=json_encode($dlbls)?>,datasets:[{data:<?=json_encode($damts)?>,backgroundColor:'rgba(22,163,74,.2)',borderColor:'#16a34a',borderWidth:1.5,borderRadius:4}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{x:{grid:{display:false},ticks:{font:{size:11}}},y:{beginAtZero:true,ticks:{callback:v=>'Rs '+v.toLocaleString()}}}}});
</script>
<?php include 'includes/footer.php'; ?>
