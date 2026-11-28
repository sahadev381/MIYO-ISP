<?php
$page_title = 'My Usage';
include '../user-config.php';
include '../includes/customer.php';
include '../includes/user-header.php';

$cid  = (int)$_SESSION['customer_id'];
$cu   = $conn->query("SELECT username FROM customers WHERE id=$cid")->fetch_assoc();
$u    = $conn->real_escape_string($cu['username'] ?? '');

$today  = $conn->query("SELECT ROUND(SUM(acctoutputoctets)/1073741824,2) dl,ROUND(SUM(acctinputoctets)/1073741824,2) ul FROM radacct WHERE username='$u' AND DATE(acctstarttime)=CURDATE()")->fetch_assoc();
$month  = $conn->query("SELECT ROUND(SUM(acctoutputoctets)/1073741824,2) dl,ROUND(SUM(acctinputoctets)/1073741824,2) ul FROM radacct WHERE username='$u' AND MONTH(acctstarttime)=MONTH(NOW()) AND YEAR(acctstarttime)=YEAR(NOW())")->fetch_assoc();
$total  = $conn->query("SELECT ROUND(SUM(acctoutputoctets)/1073741824,2) dl,ROUND(SUM(acctinputoctets)/1073741824,2) ul,COUNT(*) sess FROM radacct WHERE username='$u'")->fetch_assoc();

/* Daily last 30 days */
$daily  = $conn->query("SELECT DATE_FORMAT(acctstarttime,'%d %b') lbl,ROUND(SUM(acctoutputoctets)/1048576,1) dl_mb,ROUND(SUM(acctinputoctets)/1048576,1) ul_mb FROM radacct WHERE username='$u' AND acctstarttime>=DATE_SUB(NOW(),INTERVAL 30 DAY) GROUP BY DATE(acctstarttime),lbl ORDER BY DATE(acctstarttime) ASC");

$labels=[]; $dl_data=[]; $ul_data=[];
if ($daily) while ($d=$daily->fetch_assoc()) { $labels[]=$d['lbl']; $dl_data[]=$d['dl_mb']; $ul_data[]=$d['ul_mb']; }

/* Recent sessions */
$sessions = $conn->query("SELECT acctstarttime,acctstoptime,framedipaddress,ROUND(acctoutputoctets/1048576,1) dl_mb,ROUND(acctinputoctets/1048576,1) ul_mb,IF(acctstoptime IS NULL,TIMESTAMPDIFF(SECOND,acctstarttime,NOW()),TIMESTAMPDIFF(SECOND,acctstarttime,acctstoptime)) dur_sec FROM radacct WHERE username='$u' ORDER BY acctstarttime DESC LIMIT 20");
?>
<div class="cp-page-header">
    <h2><i class="fa fa-chart-bar" style="color:var(--ds-brand);margin-right:8px;"></i>My Usage</h2>
    <p>Data usage overview for your account</p>
</div>

<!-- Stat chips -->
<div class="cp-stat-grid" style="margin-bottom:20px;">
    <?php
    $items = [
        [($today['dl']??0).' GB','Today Download','#dbeafe','#1d4ed8','fa-arrow-down'],
        [($today['ul']??0).' GB','Today Upload','#dcfce7','#16a34a','fa-arrow-up'],
        [($month['dl']??0).' GB','Month Download','#ede9fe','#6d28d9','fa-calendar'],
        [($month['ul']??0).' GB','Month Upload','#cffafe','#0e7490','fa-calendar'],
        [(($total['dl']??0)+($total['ul']??0)).' GB','All Time Total','#ffedd5','#c2410c','fa-database'],
        [($total['sess']??0).' sessions','Total Sessions','#f1f5f9','#64748b','fa-list'],
    ];
    foreach ($items as [$val,$lbl,$bg,$col,$ico]): ?>
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:<?=$bg?>;color:<?=$col?>;"><i class="fa <?=$ico?>"></i></div>
        <div><div class="cp-stat-val" style="font-size:15px;"><?=$val?></div><div class="cp-stat-lbl"><?=$lbl?></div></div>
    </div>
    <?php endforeach; ?>
</div>

<!-- Chart -->
<?php if ($labels): ?>
<div class="cp-card" style="margin-bottom:16px;">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-brand);">
        <span><i class="fa fa-chart-bar" style="color:var(--ds-brand);"></i> Daily Usage — Last 30 Days</span>
    </div>
    <div style="padding:16px 18px;">
        <canvas id="usageChart" style="max-height:280px;"></canvas>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
new Chart(document.getElementById('usageChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode($labels) ?>,
        datasets: [
            { label:'Download (MB)', data: <?= json_encode($dl_data) ?>, backgroundColor:'rgba(37,99,235,0.2)', borderColor:'#2563eb', borderWidth:1.5, borderRadius:4 },
            { label:'Upload (MB)',   data: <?= json_encode($ul_data) ?>, backgroundColor:'rgba(16,185,129,0.2)', borderColor:'#10b981', borderWidth:1.5, borderRadius:4 }
        ]
    },
    options: {
        responsive:true, maintainAspectRatio:true,
        plugins:{ legend:{ position:'top', labels:{ boxWidth:10, font:{size:12} } } },
        scales:{
            x:{ grid:{display:false}, ticks:{maxRotation:45,font:{size:11}} },
            y:{ beginAtZero:true, grid:{color:'rgba(100,116,139,0.1)'}, ticks:{font:{size:11},callback:v=>v>1024?(v/1024).toFixed(1)+'GB':v+'MB'} }
        }
    }
});
</script>
<?php endif; ?>

<!-- Recent sessions -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-success);">
        <span><i class="fa fa-list" style="color:var(--ds-success);"></i> Recent Sessions</span>
    </div>
    <div style="overflow-x:auto;">
    <table class="cp-table">
        <thead><tr>
            <th>#</th><th>Login Time</th><th>Duration</th><th>IP</th><th>Download</th><th>Upload</th><th>Status</th>
        </tr></thead>
        <tbody>
        <?php $rn=1; if ($sessions && $sessions->num_rows>0): while ($s=$sessions->fetch_assoc()):
            $online = empty($s['acctstoptime']);
            $dur = (int)$s['dur_sec'];
            $h=floor($dur/3600);$m=floor(($dur%3600)/60);
            $dur_str = $h ? "{$h}h {$m}m" : "{$m}m";
        ?>
        <tr>
            <td style="color:var(--text-muted);font-size:11px;"><?=$rn++?></td>
            <td style="font-size:12px;white-space:nowrap;"><?=date('d M H:i',strtotime($s['acctstarttime']))?></td>
            <td style="font-family:monospace;font-size:12px;color:var(--ds-warning);"><?=$dur_str?></td>
            <td><code style="font-size:11.5px;background:color-mix(in srgb, var(--ds-brand) 8%, transparent);color:var(--ds-brand);padding:1px 6px;border-radius:4px;"><?=htmlspecialchars($s['framedipaddress']??'—')?></code></td>
            <td style="color:var(--ds-brand);font-weight:600;"><?=$s['dl_mb']?> MB</td>
            <td style="color:var(--ds-success);font-weight:600;"><?=$s['ul_mb']?> MB</td>
            <td><span class="cp-badge <?=$online?'cb-green':'cb-gray'?>"><?=$online?'Online':'Done'?></span></td>
        </tr>
        <?php endwhile; else: ?>
        <tr><td colspan="7" style="padding:30px;text-align:center;color:var(--text-muted);">No session data found.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

</main></body></html>
