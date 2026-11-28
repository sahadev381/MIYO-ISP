<?php
include 'config.php';
include 'includes/auth.php';
requireView('financial');
$page_title = "Finance Dashboard";
$active     = "financial";

$today       = date('Y-m-d');
$month_start = date('Y-m-01');
$month_end   = date('Y-m-t');
$prev_start  = date('Y-m-01', strtotime('-1 month'));
$prev_end    = date('Y-m-t',  strtotime('-1 month'));

$q = fn($sql) => $conn->query($sql)->fetch_assoc();

/* ── Key stats ── */
$today_rev   = (float)$q("SELECT COALESCE(SUM(final_amount),0) v FROM invoices WHERE DATE(created_at)='$today' AND status='paid'")['v'];
$month_rev   = (float)$q("SELECT COALESCE(SUM(final_amount),0) v FROM invoices WHERE created_at BETWEEN '$month_start' AND '$month_end 23:59:59' AND status='paid'")['v'];
$prev_rev    = (float)$q("SELECT COALESCE(SUM(final_amount),0) v FROM invoices WHERE created_at BETWEEN '$prev_start' AND '$prev_end 23:59:59' AND status='paid'")['v'];
$unpaid_amt  = (float)$q("SELECT COALESCE(SUM(final_amount),0) v FROM invoices WHERE status='unpaid'")['v'];
$credit_amt  = (float)$q("SELECT COALESCE(SUM(final_amount),0) v FROM invoices WHERE status='credit'")['v'];
$month_cnt   = (int)  $q("SELECT COUNT(*) v FROM invoices WHERE created_at BETWEEN '$month_start' AND '$month_end 23:59:59'")['v'];
$paid_cnt    = (int)  $q("SELECT COUNT(*) v FROM invoices WHERE created_at BETWEEN '$month_start' AND '$month_end 23:59:59' AND status='paid'")['v'];
$rev_growth  = $prev_rev > 0 ? round(($month_rev - $prev_rev) / $prev_rev * 100, 1) : 0;

/* ── Daily last 30 days ── */
$dr = $conn->query("SELECT DATE_FORMAT(MIN(created_at),'%d %b') lbl, SUM(final_amount) amt FROM invoices WHERE status='paid' AND created_at >= DATE_SUB(NOW(),INTERVAL 30 DAY) GROUP BY DATE(created_at) ORDER BY DATE(created_at)");
$dlabels = []; $damts = [];
while ($r = $dr->fetch_assoc()) { $dlabels[] = $r['lbl']; $damts[] = (float)$r['amt']; }

/* ── Monthly last 12 months ── */
$mr = $conn->query("SELECT DATE_FORMAT(MIN(created_at),'%b %Y') lbl, SUM(final_amount) amt FROM invoices WHERE status='paid' AND created_at >= DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY DATE_FORMAT(created_at,'%Y-%m') ORDER BY MIN(created_at)");
$mlabels = []; $mamts = [];
while ($r = $mr->fetch_assoc()) { $mlabels[] = $r['lbl']; $mamts[] = (float)$r['amt']; }

/* ── Payment methods this month ── */
$pm_res = $conn->query("SELECT payment_method, COUNT(*) cnt, SUM(final_amount) amt FROM invoices WHERE status='paid' AND created_at BETWEEN '$month_start' AND '$month_end 23:59:59' GROUP BY payment_method ORDER BY amt DESC");
$pm_data = $pm_res->fetch_all(MYSQLI_ASSOC);

/* ── Top admins this month ── */
$ar = $conn->query("SELECT admin, COUNT(*) cnt, SUM(final_amount) amt FROM invoices WHERE status='paid' AND created_at BETWEEN '$month_start' AND '$month_end 23:59:59' GROUP BY admin ORDER BY amt DESC LIMIT 8");
$admin_data = $ar->fetch_all(MYSQLI_ASSOC);

/* ── Top plans this month ── */
$pr = $conn->query("SELECT plan_name, COUNT(*) cnt, SUM(final_amount) amt FROM invoices WHERE status='paid' AND created_at BETWEEN '$month_start' AND '$month_end 23:59:59' GROUP BY plan_name ORDER BY amt DESC LIMIT 8");
$plan_data = $pr->fetch_all(MYSQLI_ASSOC);

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.fn-nav{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;}
.fn-nav-link{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;font-size:12.5px;font-weight:600;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.fn-nav-link:hover{border-color:var(--ds-brand);color:var(--ds-brand);text-decoration:none;}
.fn-nav-link.active{background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);}
.fn-stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:14px;margin-bottom:20px;}
.fn-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:16px 18px;display:flex;align-items:center;gap:12px;box-shadow:var(--ds-shadow-sm);transition:transform .15s;}
.fn-stat:hover{transform:translateY(-2px);box-shadow:var(--ds-shadow-md);}
.fn-stat-icon{width:44px;height:44px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;}
.fn-stat-val{font-size:19px;font-weight:800;color:var(--ds-ink);line-height:1.1;}
.fn-stat-lbl{font-size:11px;font-weight:600;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.4px;margin-top:3px;}
.fn-stat-sub{font-size:11.5px;margin-top:3px;}
.fn-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;overflow:hidden;box-shadow:var(--ds-shadow-sm);}
.fn-card-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);font-size:14px;font-weight:700;color:var(--ds-ink);border-left:4px solid transparent;display:flex;align-items:center;justify-content:space-between;}
</style>

<div class="main" role="main">
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-chart-line" style="color:var(--ds-success);"></i> Finance Dashboard
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);"><?= date('F Y') ?> overview</p>
    </div>
</div>

<div class="fn-nav">
    <a href="/isp-system/finance_dashboard.php" class="fn-nav-link"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <a href="/isp-system/finance_invoices.php" class="fn-nav-link"><i class="fa fa-file-invoice"></i> Invoices</a>
    <a href="/isp-system/finance_collection.php" class="fn-nav-link"><i class="fa fa-calendar-check"></i> Collection</a>
    <a href="/isp-system/finance_balances.php" class="fn-nav-link"><i class="fa fa-wallet"></i> Balances</a>
</div>


<!-- Stats -->
<div class="fn-stat-grid">
    <div class="fn-stat">
        <div class="fn-stat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-money-bill-wave"></i></div>
        <div>
            <div class="fn-stat-val">Rs <?= number_format($month_rev) ?></div>
            <div class="fn-stat-lbl">This Month Collected</div>
            <div class="fn-stat-sub" style="color:<?= $rev_growth>=0?'var(--ds-success)':'var(--ds-danger)' ?>;">
                <i class="fa fa-arrow-<?= $rev_growth>=0?'up':'down' ?>" style="font-size:9px;"></i>
                <?= abs($rev_growth) ?>% vs last month
            </div>
        </div>
    </div>
    <div class="fn-stat">
        <div class="fn-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-calendar-day"></i></div>
        <div><div class="fn-stat-val">Rs <?= number_format($today_rev) ?></div><div class="fn-stat-lbl">Today Collected</div></div>
    </div>
    <div class="fn-stat">
        <div class="fn-stat-icon" style="background:var(--ds-danger-soft);color:var(--ds-danger);"><i class="fa fa-clock"></i></div>
        <div><div class="fn-stat-val">Rs <?= number_format($unpaid_amt) ?></div><div class="fn-stat-lbl">Unpaid Amount</div></div>
    </div>
    <div class="fn-stat">
        <div class="fn-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-file-invoice"></i></div>
        <div><div class="fn-stat-val">Rs <?= number_format($credit_amt) ?></div><div class="fn-stat-lbl">Credit Given</div></div>
    </div>
    <div class="fn-stat">
        <div class="fn-stat-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);"><i class="fa fa-receipt"></i></div>
        <div>
            <div class="fn-stat-val"><?= $paid_cnt ?>/<?= $month_cnt ?></div>
            <div class="fn-stat-lbl">Paid / Total Invoices</div>
            <div class="fn-stat-sub" style="color:var(--text-muted);"><?= $month_cnt>0?round($paid_cnt/$month_cnt*100):0 ?>% rate</div>
        </div>
    </div>
    <div class="fn-stat">
        <div class="fn-stat-icon" style="background:var(--ds-info-soft);color:var(--ds-info);"><i class="fa fa-arrow-trend-up"></i></div>
        <div><div class="fn-stat-val">Rs <?= number_format($prev_rev) ?></div><div class="fn-stat-lbl">Last Month</div></div>
    </div>
</div>

<!-- Charts -->
<div style="display:grid;grid-template-columns:2fr 1fr;gap:16px;margin-bottom:16px;">
    <div class="fn-card">
        <div class="fn-card-head" style="border-left-color:var(--ds-success);"><span><i class="fa fa-chart-bar" style="color:var(--ds-success);margin-right:8px;"></i> Daily Revenue — Last 30 Days</span></div>
        <div style="padding:16px;"><canvas id="dailyChart" height="80"></canvas></div>
    </div>
    <div class="fn-card">
        <div class="fn-card-head" style="border-left-color:var(--ds-accent);"><span><i class="fa fa-credit-card" style="color:var(--ds-accent);margin-right:8px;"></i> Payment Methods</span></div>
        <div style="padding:14px;">
        <?php if ($pm_data):
            $total_pm = array_sum(array_column($pm_data,'amt')) ?: 1;
            $pm_cols  = ['cash'=>'#16a34a','bank'=>'#2563eb','khalti'=>'#7c3aed','esewa'=>'#16a34a','cheque'=>'#f59e0b'];
            foreach ($pm_data as $pm):
                $pct = round($pm['amt']/$total_pm*100);
                $col = $pm_cols[$pm['payment_method']] ?? '#64748b';
        ?>
        <div style="margin-bottom:11px;">
            <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:4px;">
                <span style="font-weight:600;color:var(--text-primary);">
                    <i class="fa fa-circle" style="color:<?=$col?>;font-size:8px;margin-right:5px;"></i>
                    <?= ucfirst($pm['payment_method']) ?>
                    <span style="color:var(--text-muted);font-weight:400;">(<?=$pm['cnt']?>)</span>
                </span>
                <span style="font-weight:700;">Rs <?= number_format($pm['amt']) ?></span>
            </div>
            <div style="height:7px;background:var(--border-color);border-radius:20px;overflow:hidden;">
                <div style="height:100%;width:<?=$pct?>%;background:<?=$col?>;border-radius:20px;"></div>
            </div>
        </div>
        <?php endforeach; else: ?><p style="text-align:center;color:var(--text-muted);padding:20px;">No data</p><?php endif; ?>
        </div>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:16px;">
    <div class="fn-card">
        <div class="fn-card-head" style="border-left-color:var(--ds-violet);"><span><i class="fa fa-chart-line" style="color:var(--ds-violet);margin-right:8px;"></i> Monthly Trend (12 mo)</span></div>
        <div style="padding:16px;"><canvas id="monthlyChart" height="120"></canvas></div>
    </div>
    <div class="fn-card">
        <div class="fn-card-head" style="border-left-color:var(--ds-warning);"><span><i class="fa fa-user-shield" style="color:var(--ds-warning);margin-right:8px;"></i> Top Collectors</span></div>
        <div>
        <?php $max_a = !empty($admin_data) ? (float)$admin_data[0]['amt'] : 1;
        foreach ($admin_data as $i => $a): $pct=round($a['amt']/$max_a*100); ?>
        <div style="padding:9px 16px;border-bottom:1px solid var(--border-color);display:flex;align-items:center;gap:10px;">
            <span style="font-size:11px;font-weight:800;color:var(--text-muted);width:16px;"><?=$i+1?></span>
            <div style="flex:1;min-width:0;">
                <div style="font-size:12.5px;font-weight:600;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?=htmlspecialchars($a['admin'])?></div>
                <div style="height:5px;background:var(--border-color);border-radius:10px;margin-top:3px;overflow:hidden;"><div style="height:100%;width:<?=$pct?>%;background:var(--ds-warning);border-radius:10px;"></div></div>
            </div>
            <div style="text-align:right;flex-shrink:0;">
                <div style="font-size:13px;font-weight:800;color:var(--ds-success);">Rs <?=number_format($a['amt'])?></div>
                <div style="font-size:10.5px;color:var(--text-muted);"><?=$a['cnt']?> inv</div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
    <div class="fn-card">
        <div class="fn-card-head" style="border-left-color:var(--ds-info);"><span><i class="fa fa-wifi" style="color:var(--ds-info);margin-right:8px;"></i> Top Plans</span></div>
        <div>
        <?php $max_p = !empty($plan_data) ? (float)$plan_data[0]['amt'] : 1;
        foreach ($plan_data as $i => $p): $pct=round($p['amt']/$max_p*100); ?>
        <div style="padding:9px 16px;border-bottom:1px solid var(--border-color);display:flex;align-items:center;gap:10px;">
            <span style="font-size:11px;font-weight:800;color:var(--text-muted);width:16px;"><?=$i+1?></span>
            <div style="flex:1;min-width:0;">
                <div style="font-size:12.5px;font-weight:600;color:var(--text-primary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?=htmlspecialchars($p['plan_name']??'—')?></div>
                <div style="height:5px;background:var(--border-color);border-radius:10px;margin-top:3px;overflow:hidden;"><div style="height:100%;width:<?=$pct?>%;background:var(--ds-info);border-radius:10px;"></div></div>
            </div>
            <div style="text-align:right;flex-shrink:0;">
                <div style="font-size:13px;font-weight:800;color:var(--ds-success);">Rs <?=number_format($p['amt'])?></div>
                <div style="font-size:10.5px;color:var(--text-muted);"><?=$p['cnt']?> inv</div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>

</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
const gridC = 'rgba(0,0,0,0.06)', textC = '#64748b';
new Chart(document.getElementById('dailyChart'),{type:'bar',data:{labels:<?=json_encode($dlabels)?>,datasets:[{data:<?=json_encode($damts)?>,backgroundColor:'rgba(22,163,74,.18)',borderColor:'#16a34a',borderWidth:1.5,borderRadius:4}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{x:{grid:{display:false},ticks:{font:{size:10},color:textC,maxRotation:45}},y:{beginAtZero:true,grid:{color:gridC},ticks:{font:{size:10},color:textC,callback:v=>'Rs '+v.toLocaleString()}}}}});
new Chart(document.getElementById('monthlyChart'),{type:'line',data:{labels:<?=json_encode($mlabels)?>,datasets:[{data:<?=json_encode($mamts)?>,borderColor:'#8b5cf6',backgroundColor:'rgba(139,92,246,.1)',borderWidth:2,fill:true,tension:.4,pointRadius:3}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{x:{grid:{display:false},ticks:{font:{size:10},color:textC}},y:{beginAtZero:true,grid:{color:gridC},ticks:{font:{size:10},color:textC,callback:v=>'Rs '+v.toLocaleString()}}}}});
</script>
<?php include 'includes/footer.php'; ?>
