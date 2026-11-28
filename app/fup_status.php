<?php

include 'config.php';
include 'includes/auth.php';
requireView('fup');
require_once __DIR__ . '/includes/fup.php';

$page_title = "FUP Status";
$active     = "fup";

$limit  = 50;
$page   = max(1, (int)($_GET['page']   ?? 1));
$search = trim($_GET['search'] ?? '');
$offset = ($page - 1) * $limit;

$where = $search ? "WHERE c.username LIKE '%" . $conn->real_escape_string($search) . "%'" : '';

$total = (int)$conn->query("SELECT COUNT(*) c FROM customers c $where")->fetch_assoc()['c'];
$total_pages = max(1, (int)ceil($total / $limit));
$page = min($page, $total_pages);

$result = $conn->query("
    SELECT c.username,
           IFNULL(u.usage_gb, 0)          AS usage_gb,
           IFNULL(u.current_speed, '')     AS current_speed,
           u.last_reset                    AS last_reset,
           IFNULL(r.value, '')             AS radius_speed,
           p.speed                         AS base_speed,
           p.fup_reset,
           p.fup1_limit, p.fup1_speed,
           p.fup2_limit, p.fup2_speed,
           p.fup3_limit, p.fup3_speed
    FROM customers c
    LEFT JOIN user_usage  u ON c.username = u.username
    LEFT JOIN radreply    r ON c.username = r.username AND r.attribute = 'Mikrotik-Rate-Limit'
    LEFT JOIN plans       p ON c.plan_id  = p.id
    $where
    ORDER BY c.username
    LIMIT $limit OFFSET $offset
");

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.fup-wrap { max-width:1600px; margin:0 auto; font-size:16px; }
.fup-search { display:flex;gap:10px;align-items:center;background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:12px;padding:12px 16px;margin-bottom:16px;box-shadow:var(--ds-shadow-sm); }
.fup-inp { flex:1;padding:10px 14px;border-radius:9px;border:1.5px solid var(--border-input,var(--ds-line-strong));background:var(--ds-surface-2);color:var(--ds-ink);font-size:16px !important;font-family:inherit;outline:none;transition:border-color .15s; }
.fup-inp:focus { border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 13%, transparent); }
.fup-btn { display:inline-flex;align-items:center;gap:6px;padding:10px 20px;border-radius:9px;font-size:16px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s; }
.fup-btn:hover { filter:brightness(.92);text-decoration:none; }
.fupb-blue { background:var(--ds-brand);color:var(--ds-ink-inverse); }
.fupb-gray { background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line); }
.fupb-sm   { padding:6px 12px;font-size:14px; }
.fupb-amber { background:var(--ds-warning);color:var(--ds-ink-inverse); }
.fupb-green { background:var(--ds-success);color:var(--ds-ink-inverse); }

.fup-table-wrap { overflow-x:auto;border-radius:12px;border:1px solid var(--ds-line);box-shadow:var(--ds-shadow-sm); }
.fup-table { width:100%;border-collapse:collapse;font-size:16px; }
.fup-table th { padding:12px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap; }
.fup-table td { padding:10px 14px;border-bottom:1px solid var(--ds-line);vertical-align:middle; }
.fup-table tr:last-child td { border-bottom:none; }
.fup-table tbody tr:hover td { background:color-mix(in srgb, var(--ds-brand) 4%, transparent); }

/* FUP tier progress bar */
.fup-bar-wrap { display:flex;align-items:center;gap:8px;min-width:160px; }
.fup-bar { flex:1;height:7px;background:var(--ds-line);border-radius:20px;overflow:hidden; }
.fup-bar-fill { height:100%;border-radius:20px;transition:width .4s; }

.fup-badge { display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:20px;font-size:12px;font-weight:700; }
.fb-green  { background:var(--ds-success-soft);color:var(--ds-success); }
.fb-yellow { background:var(--ds-warning-soft);color:var(--ds-warning); }
.fb-orange { background:var(--ds-warning-soft);color:var(--ds-warning); }
.fb-red    { background:var(--ds-danger-soft);color:var(--ds-danger); }
.fb-gray   { background:var(--ds-surface-2);color:var(--ds-ink-3); }
.fb-blue   { background:var(--ds-brand-soft);color:var(--ds-brand-active); }

/* Pagination */
.fup-pages { display:flex;gap:4px;justify-content:center;padding:14px 0; }
.fup-page-btn { display:inline-flex;align-items:center;justify-content:center;min-width:34px;height:38px;border-radius:7px;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink);text-decoration:none;font-size:16px;transition:all .15s; }
.fup-page-btn:hover { background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);text-decoration:none; }
.fup-page-btn.active { background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);font-weight:700; }
.fup-page-btn.disabled { opacity:.4;pointer-events:none; }
</style>

<div class="main" role="main">
<div class="fup-wrap">

<!-- Header -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-chart-bar" style="color:var(--ds-violet);"></i> FUP Status
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">
            <?= $total ?> customer<?= $total!=1?'s':'' ?> · Page <?= $page ?> of <?= $total_pages ?>
        </p>
    </div>
    <a href="fup_engine.php" class="fup-btn fupb-amber"
       onclick="return confirm('Run FUP engine now? This will update speeds and disconnect PPPoE sessions if needed.')">
        <i class="fa fa-bolt"></i> Run FUP Engine
    </a>
</div>

<?php if (($_GET['reset'] ?? '') === 'ok'): ?>
<div style="margin-bottom:16px;padding:11px 16px;border-radius:10px;background:color-mix(in srgb, var(--ds-success) 10%, transparent);border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent);color:var(--ds-success);font-size:13px;display:flex;align-items:center;gap:8px;">
    <i class="fa fa-circle-check"></i>
    FUP reset for <strong><?= htmlspecialchars($_GET['u'] ?? '') ?></strong> — usage restarted for this period and base speed restored.
</div>
<?php endif; ?>

<!-- Search -->
<form method="get" class="fup-search">
    <i class="fa fa-magnifying-glass" style="color:var(--ds-ink-3);font-size:15px;flex-shrink:0;"></i>
    <input type="text" name="search" class="fup-inp"
        placeholder="Search username…" value="<?= htmlspecialchars($search) ?>">
    <button type="submit" class="fup-btn fupb-blue"><i class="fa fa-search"></i> Search</button>
    <?php if ($search): ?>
    <a href="fup_status.php" class="fup-btn fupb-gray"><i class="fa fa-xmark"></i> Clear</a>
    <?php endif; ?>
<?php echo csrf_field(); ?>
</form>

<!-- Table -->
<div class="fup-table-wrap">
<table class="fup-table">
    <thead><tr>
        <th><i class="fa fa-user"></i> Username</th>
        <th><i class="fa fa-database"></i> Usage</th>
        <th><i class="fa fa-chart-bar"></i> FUP Progress</th>
        <th><i class="fa fa-tag"></i> FUP Level</th>
        <th><i class="fa fa-gauge-high"></i> Base Speed</th>
        <th><i class="fa fa-gauge"></i> Active Speed</th>
        <th><i class="fa fa-circle-dot"></i> Status</th>
        <th><i class="fa fa-gear"></i></th>
    </tr></thead>
    <tbody>
    <?php while ($row = $result->fetch_assoc()):
        /* Usage for the CURRENT FUP period (daily/weekly/monthly), computed live
           from radacct so it is correct even before the cron has run. A manual
           reset (last_reset) shortens the current period only. */
        $reset_type = $row['fup_reset'] ?: 'monthly';
        $usage = fup_period_usage_gb($conn, $row['username'], $reset_type, $row['last_reset'] ?? null);
        $f1l = (float)$row['fup1_limit'];
        $f2l = (float)$row['fup2_limit'];
        $f3l = (float)$row['fup3_limit'];
        $base = $row['base_speed'];

        /*
         * FUP LEVEL — correct logic: apply tier only when usage >= limit
         * Default (below all limits) = Normal / base speed
         */
        if ($f3l > 0 && $usage >= $f3l) {
            $fup_level   = 'FUP3';
            $fup_cls     = 'fb-red';
            $target_speed= $row['fup3_speed'];
            $max_limit   = $f3l;
        } elseif ($f2l > 0 && $usage >= $f2l) {
            $fup_level   = 'FUP2';
            $fup_cls     = 'fb-orange';
            $target_speed= $row['fup2_speed'];
            $max_limit   = $f2l;
        } elseif ($f1l > 0 && $usage >= $f1l) {
            $fup_level   = 'FUP1';
            $fup_cls     = 'fb-yellow';
            $target_speed= $row['fup1_speed'];
            $max_limit   = $f1l;
        } else {
            $fup_level   = 'Normal';
            $fup_cls     = 'fb-green';
            $target_speed= $base;
            $max_limit   = $f1l ?: 0;
        }

        /* Progress bar — towards next FUP threshold */
        $next_limit = 0;
        if ($fup_level === 'Normal' && $f1l > 0) $next_limit = $f1l;
        elseif ($fup_level === 'FUP1'   && $f2l > 0) $next_limit = $f2l;
        elseif ($fup_level === 'FUP2'   && $f3l > 0) $next_limit = $f3l;
        elseif ($fup_level === 'FUP3')                $next_limit = $f3l;

        $bar_start = match($fup_level) {
            'FUP1'   => $f1l,
            'FUP2'   => $f2l,
            'FUP3'   => $f3l,
            default  => 0,
        };

        /* Fill %: how far into current tier */
        if ($next_limit > 0 && $next_limit > $bar_start) {
            $fill_pct = min(100, round(($usage - $bar_start) / ($next_limit - $bar_start) * 100));
        } else {
            $fill_pct = $fup_level !== 'Normal' ? 100 : min(100, $f1l > 0 ? round($usage / $f1l * 100) : 0);
        }

        $bar_col = match($fup_level) {
            'Normal' => '#10b981',
            'FUP1'   => '#f59e0b',
            'FUP2'   => '#ef4444',
            'FUP3'   => '#7f1d1d',
            default  => '#64748b',
        };

        /* Status: is RADIUS speed in sync with what it should be? */
        $radius_speed = $row['radius_speed'];
        if ($radius_speed === '' || $radius_speed === $base) {
            $status_label = $fup_level === 'Normal' ? 'In Sync' : 'Needs Update';
            $status_cls   = $fup_level === 'Normal' ? 'fb-green' : 'fb-red';
        } elseif ($radius_speed === $target_speed) {
            $status_label = 'In Sync';
            $status_cls   = 'fb-green';
        } else {
            $status_label = 'Pending';
            $status_cls   = 'fb-blue';
        }

        /* Next threshold label */
        $next_lbl = '';
        if ($fup_level === 'Normal' && $f1l > 0)
            $next_lbl = number_format($f1l - $usage, 1) . ' GB to FUP1';
        elseif ($fup_level === 'FUP1' && $f2l > 0)
            $next_lbl = number_format($f2l - $usage, 1) . ' GB to FUP2';
        elseif ($fup_level === 'FUP2' && $f3l > 0)
            $next_lbl = number_format($f3l - $usage, 1) . ' GB to FUP3';
    ?>
    <tr>
        <td>
            <a href="user_view.php?user=<?= urlencode($row['username']) ?>"
               style="font-weight:700;color:var(--ds-brand);text-decoration:none;">
                <?= htmlspecialchars($row['username']) ?>
            </a>
        </td>
        <td>
            <span style="font-weight:700;color:var(--text-primary);"><?= number_format($usage, 2) ?> GB</span>
            <div style="font-size:10px;color:var(--text-muted);margin-top:2px;">
                <i class="fa fa-rotate" style="font-size:8px;"></i>
                <?= ucfirst($reset_type) ?> · since <?= date('d M', strtotime(fup_period_start($reset_type))) ?>
            </div>
            <?php if ($next_lbl): ?>
            <div style="font-size:10.5px;color:var(--text-muted);margin-top:2px;"><?= $next_lbl ?></div>
            <?php endif; ?>
        </td>
        <td>
            <div class="fup-bar-wrap">
                <div class="fup-bar" style="min-width:100px;">
                    <div class="fup-bar-fill" style="width:<?= $fill_pct ?>%;background:<?= $bar_col ?>;"></div>
                </div>
                <span style="font-size:13px;color:var(--text-muted);white-space:nowrap;"><?= $fill_pct ?>%</span>
            </div>
            <!-- Tier markers -->
            <div style="display:flex;gap:4px;margin-top:4px;flex-wrap:wrap;">
                <?php
                $tiers = [
                    [$f1l, 'FUP1', '#f59e0b'],
                    [$f2l, 'FUP2', '#ef4444'],
                    [$f3l, 'FUP3', '#7f1d1d'],
                ];
                foreach ($tiers as [$lim, $lbl, $col]):
                    if ($lim <= 0) continue;
                ?>
                <span style="font-size:12px;color:<?= $col ?>;font-weight:700;">
                    <?= $lbl ?>@<?= number_format($lim) ?>GB
                </span>
                <?php endforeach; ?>
            </div>
        </td>
        <td>
            <span class="fup-badge <?= $fup_cls ?>">
                <i class="fa fa-circle" style="font-size:7px;"></i>
                <?= $fup_level ?>
            </span>
        </td>
        <td>
            <span style="font-family:monospace;font-size:16px;font-weight:600;color:var(--text-primary);">
                <?= htmlspecialchars($base ?: '—') ?>
            </span>
        </td>
        <td>
            <?php if ($radius_speed && $radius_speed !== $base): ?>
            <span style="font-family:monospace;font-size:16px;font-weight:700;color:<?= $fup_level!=='Normal'?'var(--ds-danger)':'var(--ds-success)' ?>;">
                <?= htmlspecialchars($radius_speed) ?>
            </span>
            <?php else: ?>
            <span style="font-size:14px;color:var(--ds-success);font-weight:600;">
                <i class="fa fa-check" style="font-size:10px;"></i> Full speed
            </span>
            <?php endif; ?>
        </td>
        <td><span class="fup-badge <?= $status_cls ?>"><?= $status_label ?></span></td>
        <td>
            <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;">
                <?php if (canEdit('fup')): ?>
                <form method="post" action="fup_reset.php" style="display:inline;margin:0;"
                      onsubmit="return confirm('Reset FUP for <?= htmlspecialchars(addslashes($row['username'])) ?>?');">
                    <input type="hidden" name="username" value="<?= htmlspecialchars($row['username']) ?>">
                    <button type="submit" class="fup-btn fupb-green fupb-sm">
                        <i class="fa fa-rotate-right"></i> Reset
                    </button>
                    <?php echo csrf_field(); ?>
                </form>
                <?php endif; ?>
                <a href="reconnect_user.php?username=<?= urlencode($row['username']) ?>"
                   onclick="return confirm('Reconnect <?= htmlspecialchars(addslashes($row['username'])) ?>?')"
                   class="fup-btn fupb-blue fupb-sm">
                    <i class="fa fa-plug"></i>
                </a>
            </div>
        </td>
    </tr>
    <?php endwhile; ?>
    </tbody>
</table>
</div>

<!-- Pagination -->
<?php if ($total_pages > 1): ?>
<div class="fup-pages">
    <a href="?page=<?= $page-1 ?>&search=<?= urlencode($search) ?>" class="fup-page-btn <?= $page<=1?'disabled':'' ?>">
        <i class="fa fa-chevron-left" style="font-size:10px;"></i>
    </a>
    <?php
    $s = max(1,$page-2); $e = min($total_pages,$page+2);
    if ($s>1) { echo '<a href="?page=1&search='.urlencode($search).'" class="fup-page-btn">1</a>'; if($s>2) echo '<span class="fup-page-btn disabled">…</span>'; }
    for ($i=$s;$i<=$e;$i++) echo '<a href="?page='.$i.'&search='.urlencode($search).'" class="fup-page-btn'.($i===$page?' active':'').'">'.$i.'</a>';
    if ($e<$total_pages) { if($e<$total_pages-1) echo '<span class="fup-page-btn disabled">…</span>'; echo '<a href="?page='.$total_pages.'&search='.urlencode($search).'" class="fup-page-btn">'.$total_pages.'</a>'; }
    ?>
    <a href="?page=<?= $page+1 ?>&search=<?= urlencode($search) ?>" class="fup-page-btn <?= $page>=$total_pages?'disabled':'' ?>">
        <i class="fa fa-chevron-right" style="font-size:10px;"></i>
    </a>
</div>
<?php endif; ?>

</div>
</div>
<?php include 'includes/footer.php'; ?>
