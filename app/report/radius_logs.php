<?php
include '../config.php';
include '../includes/auth.php';
requireView('logs');
$page_title = "RADIUS Auth Logs";
$active     = "logs";

$f_user   = trim($_GET['user']   ?? '');
$f_reply  = $_GET['reply']       ?? '';
$f_date   = $_GET['date']        ?? '';

$wheres = ['1=1'];
if ($f_user)  { $s=$conn->real_escape_string($f_user);  $wheres[]="username LIKE '%$s%'"; }
if ($f_reply) { $s=$conn->real_escape_string($f_reply); $wheres[]="reply='$s'"; }
if ($f_date)  { $s=$conn->real_escape_string($f_date);  $wheres[]="DATE(authdate)='$s'"; }
$where = implode(' AND ', $wheres);

if (isset($_GET['export'])) {
    $rows = $conn->query("SELECT username,pass,reply,authdate FROM radpostauth WHERE $where ORDER BY authdate DESC LIMIT 5000");
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="radius_logs_'.date('Ymd').'.csv"');
    $o = fopen('php://output','w');
    fputcsv($o, ['Username','Reply','Time']);
    while ($r = $rows->fetch_assoc()) fputcsv($o, [$r['username'],$r['reply'],$r['authdate']]);
    fclose($o); exit;
}

$per_page = max(10,min(100,(int)($_GET['per_page']??50)));
$page     = max(1,(int)($_GET['page']??1));
$total    = (int)$conn->query("SELECT COUNT(*) c FROM radpostauth WHERE $where")->fetch_assoc()['c'];
$pages    = max(1,(int)ceil($total/$per_page)); $page=min($page,$pages); $offset=($page-1)*$per_page;
$result   = $conn->query("SELECT * FROM radpostauth WHERE $where ORDER BY authdate DESC LIMIT $per_page OFFSET $offset");

include '../includes/header.php'; include '../includes/sidebar.php'; include '../includes/topbar.php';
?>
<?php include __DIR__.'/report_styles.php'; ?>
<div class="main" role="main"><div class="rp-wrap">
<div class="rp-header">
    <div>
        <h2 class="rp-title"><i class="fa fa-terminal" style="color:var(--ds-info);"></i> RADIUS Auth Logs</h2>
        <p class="rp-subtitle">Live authentication attempts — <?=number_format($total)?> records</p>
    </div>
    <div class="rp-header-actions">
        <button onclick="location.reload()" class="rp-btn rp-btn-blue"><i class="fa fa-rotate-right"></i> Refresh</button>
        <a href="?<?=http_build_query(array_merge($_GET,['export'=>1]))?>" class="rp-btn rp-btn-green"><i class="fa fa-download"></i> Export CSV</a>
    </div>
</div>
<form method="get" class="rp-filters">
    <div class="rp-filter-field" style="flex:2;"><label>Username</label><input type="text" name="user" value="<?=htmlspecialchars($f_user)?>" placeholder="Filter by username…" class="rp-input"></div>
    <div class="rp-filter-field"><label>Reply</label>
        <select name="reply" class="rp-input" onchange="this.form.submit()">
            <option value="">All</option>
            <option value="Access-Accept" <?=$f_reply==='Access-Accept'?'selected':''?>>✅ Accept</option>
            <option value="Access-Reject"  <?=$f_reply==='Access-Reject' ?'selected':''?>>❌ Reject</option>
        </select></div>
    <div class="rp-filter-field"><label>Date</label><input type="date" name="date" value="<?=htmlspecialchars($f_date)?>" class="rp-input" onchange="this.form.submit()"></div>
    <select name="per_page" class="rp-input" style="max-width:110px;" onchange="this.form.submit()">
        <?php foreach([25,50,100] as $o): ?><option value="<?=$o?>" <?=$per_page==$o?'selected':''?>><?=$o?>/page</option><?php endforeach; ?>
    </select>
    <button type="submit" class="rp-btn rp-btn-blue"><i class="fa fa-filter"></i> Filter</button>
    <?php if ($f_user||$f_reply||$f_date): ?><a href="radius_logs.php" class="rp-btn rp-btn-gray"><i class="fa fa-xmark"></i> Clear</a><?php endif; ?>
<?php echo csrf_field(); ?>
</form>
<div class="rp-table-wrap"><table class="rp-table">
<thead><tr>
    <th style="width:50px;">#</th>
    <th><i class="fa fa-user"></i> Username</th>
    <th><i class="fa fa-circle-dot"></i> Reply</th>
    <th><i class="fa fa-clock"></i> Time</th>
</tr></thead>
<tbody>
<?php $rn=$offset+1; if ($result && $result->num_rows>0): while ($r=$result->fetch_assoc()):
    $ok = ($r['reply'] === 'Access-Accept');
?>
<tr>
    <td class="rp-num"><?=$rn++?></td>
    <td><a href="/isp-system/user_view.php?user=<?=urlencode($r['username'])?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;font-size:13px;"><?=htmlspecialchars($r['username'])?></a></td>
    <td>
        <span style="background:<?=$ok?'var(--ds-success-soft)':'var(--ds-danger-soft)'?>;color:<?=$ok?'var(--ds-success)':'var(--ds-danger)'?>;
            padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:5px;">
            <i class="fa <?=$ok?'fa-check-circle':'fa-times-circle'?>"></i>
            <?=htmlspecialchars($r['reply'])?>
        </span>
    </td>
    <td style="font-size:12.5px;"><?=$r['authdate']?date('d M Y H:i:s',strtotime($r['authdate'])):'—'?></td>
</tr>
<?php endwhile; else: ?>
<tr><td colspan="4" class="rp-empty"><i class="fa fa-terminal"></i> No RADIUS logs found.</td></tr>
<?php endif; ?>
</tbody></table></div>
<?php include __DIR__.'/pagination_helper.php'; ?>
</div></div>
<?php include '../includes/footer.php'; ?>
