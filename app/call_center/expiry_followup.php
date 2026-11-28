<?php
/**
 * call_center/expiry_followup.php — who to call about renewing, and who has
 * already lapsed.
 *
 * The customers table has ~5,900 rows whose expiry is in the past (legacy HMS
 * migration), so "show me every expired account" is not a useful default. The
 * page opens on the next 7 days and offers narrower/wider windows as tabs, with
 * pagination so the big one stays usable.
 */
require '../config.php';
require '../includes/auth.php';
requireModule('call_center');

$page_title = 'Expiry Follow Up';
$active     = 'call_center';

$SCOPES = [
    /* Canonical rule: expired from 00:00 on the expiry date, so expiry <= CURDATE()
       is expired and "expiring" starts strictly after today. */
    'expiring7'  => ['label' => 'Next 7 days',   'kind' => 'expiring', 'sql' => "expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)",   'order' => 'expiry ASC'],
    'expiring30' => ['label' => 'Next 30 days',  'kind' => 'expiring', 'sql' => "expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)",  'order' => 'expiry ASC'],
    'expired7'   => ['label' => 'Expired ≤7d',   'kind' => 'expired',  'sql' => "expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND CURDATE()",  'order' => 'expiry DESC'],
    'expired30'  => ['label' => 'Expired ≤30d',  'kind' => 'expired',  'sql' => "expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND CURDATE()", 'order' => 'expiry DESC'],
    'expired_all' => ['label' => 'All expired',  'kind' => 'expired',  'sql' => "expiry <= CURDATE()", 'order' => 'expiry DESC'],
];

$scope = (string)($_GET['scope'] ?? 'expiring7');
if (!isset($SCOPES[$scope])) $scope = 'expiring7';
$def = $SCOPES[$scope];

$search = trim((string)($_GET['q'] ?? ''));

/* ── Tab counts, one pass ── */
$cnt = $conn->query("
    SELECT
      SUM(expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY))  c7,
      SUM(expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)) c30,
      SUM(expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY)  AND CURDATE()) e7,
      SUM(expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND CURDATE()) e30,
      SUM(expiry <= CURDATE()) eall
    FROM customers
")->fetch_assoc();

$counts = [
    'expiring7'   => (int)$cnt['c7'],
    'expiring30'  => (int)$cnt['c30'],
    'expired7'    => (int)$cnt['e7'],
    'expired30'   => (int)$cnt['e30'],
    'expired_all' => (int)$cnt['eall'],
];

/* ── Filtered list ── */
$where = $def['sql'];
$params = [];
$types  = '';

if ($search !== '') {
    $where .= " AND (username LIKE ? OR full_name LIKE ? OR phone LIKE ?)";
    $like = '%' . $search . '%';
    $params = [$like, $like, $like];
    $types  = 'sss';
}

$stmt = $conn->prepare("SELECT COUNT(*) v FROM customers WHERE $where");
if ($params) $stmt->bind_param($types, ...$params);
$stmt->execute();
$total = (int)$stmt->get_result()->fetch_assoc()['v'];
$stmt->close();

$per_page = 25;
$pages    = max(1, (int)ceil($total / $per_page));
$page     = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$offset   = ($page - 1) * $per_page;

$sql = "
    SELECT username, full_name, phone, expiry, status,
           (SELECT MAX(l.call_time) FROM call_logs l WHERE l.customer_username = customers.username) AS last_call,
           (SELECT l2.call_status FROM call_logs l2 WHERE l2.customer_username = customers.username
             ORDER BY l2.call_time DESC LIMIT 1) AS last_status
      FROM customers
     WHERE $where
     ORDER BY {$def['order']}
     LIMIT $per_page OFFSET $offset
";
$stmt = $conn->prepare($sql);
if ($params) $stmt->bind_param($types, ...$params);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$qs = fn(array $over = []): string => '?' . http_build_query(array_merge(
    ['scope' => $scope, 'q' => $search, 'page' => $page],
    $over
));

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>
<style>
.cef-head{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:16px;}
.cef-title{font-size:20px;font-weight:800;color:var(--ds-ink);margin:0;display:flex;align-items:center;gap:9px;}
.cef-sub{font-size:12.5px;color:var(--ds-ink-3);margin:5px 0 0;}

.cef-tabs{display:flex;gap:7px;flex-wrap:wrap;margin-bottom:16px;}
.cef-tab{display:inline-flex;align-items:center;gap:7px;padding:8px 14px;border-radius:9px;font-size:12.5px;font-weight:600;
    text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.cef-tab:hover{text-decoration:none;border-color:var(--ds-brand);color:var(--ds-brand);}
.cef-tab.active{background:var(--ds-brand);border-color:var(--ds-brand);color:var(--ds-ink-inverse);}
.cef-tab-n{padding:1px 7px;border-radius:20px;font-size:10.5px;font-weight:800;background:color-mix(in srgb, var(--ds-ink-3) 14%, transparent);color:inherit;}
.cef-tab.active .cef-tab-n{background:rgba(255,255,255,.24);}
.cef-tab.is-expired .cef-tab-n{background:color-mix(in srgb, var(--ds-danger) 12%, transparent);color:var(--ds-danger);}
.cef-tab.is-expired.active .cef-tab-n{background:rgba(255,255,255,.24);color:var(--ds-ink-inverse);}

.cef-search{display:flex;gap:9px;margin-bottom:16px;flex-wrap:wrap;}
.cef-inp{flex:1;min-width:220px;padding:10px 14px;border-radius:9px;border:1.5px solid var(--border-input,var(--ds-line-strong));
    background:var(--ds-surface-2);color:var(--ds-ink);font-size:13px;font-family:inherit;outline:none;}
.cef-inp:focus{border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 13%, transparent);}
.cef-btn{display:inline-flex;align-items:center;gap:6px;padding:9px 16px;border-radius:9px;font-size:12.5px;font-weight:700;
    text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);cursor:pointer;font-family:inherit;}
.cef-btn:hover{text-decoration:none;}
.cef-btn--blue{background:var(--ds-brand);border-color:var(--ds-brand);color:var(--ds-ink-inverse);}
.cef-btn--green{background:var(--ds-success);border-color:var(--ds-success);color:var(--ds-ink-inverse);}

.cef-wrap{overflow-x:auto;border-radius:12px;border:1px solid var(--ds-line);box-shadow:var(--ds-shadow-sm);background:var(--ds-surface);}
.cef-table{width:100%;border-collapse:collapse;font-size:12.5px;}
.cef-table th{padding:10px 14px;text-align:left;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;
    color:var(--ds-ink-3);border-bottom:1px solid var(--ds-line);white-space:nowrap;}
.cef-table td{padding:10px 14px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle;}
.cef-table tr:last-child td{border-bottom:none;}
.cef-table tbody tr:hover td{background:color-mix(in srgb, var(--ds-brand) 4%, transparent);}
.cef-name{font-weight:600;}
.cef-user{font-size:11.5px;color:var(--ds-ink-3);}
.cef-phone{color:var(--ds-brand);font-weight:600;text-decoration:none;white-space:nowrap;}

.cef-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10.5px;font-weight:700;white-space:nowrap;}
.cef-red{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}
.cef-amber{background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);}
.cef-green{background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);}
.cef-gray{background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);}
.cef-none{color:var(--ds-ink-3);font-size:11.5px;}

.cef-foot{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:14px;font-size:12.5px;color:var(--ds-ink-3);}
.cef-pager{display:flex;gap:6px;flex-wrap:wrap;}
.cef-pg{display:inline-flex;align-items:center;justify-content:center;min-width:32px;height:32px;padding:0 10px;border-radius:8px;
    border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);text-decoration:none;font-weight:600;font-size:12px;}
.cef-pg:hover{text-decoration:none;border-color:var(--ds-brand);color:var(--ds-brand);}
.cef-pg.active{background:var(--ds-brand);border-color:var(--ds-brand);color:var(--ds-ink-inverse);}
.cef-pg.disabled{opacity:.4;pointer-events:none;}

.cef-note{background:color-mix(in srgb, var(--ds-brand) 5%, transparent);border:1px solid color-mix(in srgb, var(--ds-brand) 16%, transparent);border-radius:11px;padding:12px 16px;
    font-size:12px;color:var(--ds-ink-2);margin-bottom:16px;display:flex;gap:9px;align-items:flex-start;}
.cef-note i{color:var(--ds-brand);margin-top:2px;}
.cef-empty{padding:44px 20px;text-align:center;color:var(--ds-ink-3);font-size:13px;}
.cef-empty i{font-size:30px;display:block;margin-bottom:10px;opacity:.4;}
</style>

<div class="main" role="main">

    <div class="cef-head">
        <div>
            <h2 class="cef-title"><i class="fa fa-calendar-xmark" style="color:var(--ds-danger);"></i> Expiry Follow Up</h2>
            <p class="cef-sub">Call before the line lapses, and chase the ones that already have.</p>
        </div>
        <a href="dashboard.php" class="cef-btn"><i class="fa fa-arrow-left"></i> Dashboard</a>
    </div>

    <div class="cef-tabs">
        <?php foreach ($SCOPES as $key => $meta): ?>
        <a href="<?= htmlspecialchars($qs(['scope' => $key, 'page' => 1])) ?>"
           class="cef-tab <?= $scope === $key ? 'active' : '' ?> <?= $meta['kind'] === 'expired' ? 'is-expired' : '' ?>">
            <?= htmlspecialchars($meta['label']) ?>
            <span class="cef-tab-n"><?= number_format($counts[$key]) ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if ($scope === 'expired_all'): ?>
    <div class="cef-note">
        <i class="fa fa-circle-info"></i>
        <div>
            Most of these are legacy accounts carried over from the old system, not customers who lapsed this month.
            If you want a callable list, the <strong>Expired ≤7d</strong> and <strong>Expired ≤30d</strong> tabs are the ones to work from.
        </div>
    </div>
    <?php endif; ?>

    <form method="get" class="cef-search">
        <input type="hidden" name="scope" value="<?= htmlspecialchars($scope) ?>">
        <input class="cef-inp" type="text" name="q" value="<?= htmlspecialchars($search) ?>"
               placeholder="Search by name, username or phone…">
        <button class="cef-btn cef-btn--blue" type="submit"><i class="fa fa-magnifying-glass"></i> Search</button>
        <?php if ($search !== ''): ?>
        <a class="cef-btn" href="?scope=<?= urlencode($scope) ?>"><i class="fa fa-xmark"></i> Clear</a>
        <?php endif; ?>
    </form>

    <div class="cef-wrap">
        <table class="cef-table">
            <thead>
                <tr>
                    <th><i class="fa fa-user"></i> Customer</th>
                    <th><i class="fa fa-phone"></i> Phone</th>
                    <th><i class="fa fa-calendar"></i> Expiry</th>
                    <th><i class="fa fa-circle-dot"></i> Status</th>
                    <th><i class="fa fa-clock-rotate-left"></i> Last call</th>
                    <th><i class="fa fa-gear"></i></th>
                </tr>
            </thead>
            <tbody>
            <?php if ($rows): foreach ($rows as $r):
                $exp_ts  = strtotime($r['expiry']);
                $diff    = (int)round(($exp_ts - strtotime(date('Y-m-d'))) / 86400);
                $lapsed  = $diff < 0;

                if ($lapsed) {
                    $when = abs($diff) === 0 ? 'today' : abs($diff) . 'd ago';
                    $cls  = abs($diff) <= 3 ? 'cef-red' : 'cef-amber';
                } else {
                    $when = $diff === 0 ? 'today' : $diff . 'd left';
                    $cls  = $diff <= 1 ? 'cef-red' : ($diff <= 3 ? 'cef-amber' : 'cef-green');
                }

                $st = strtolower((string)$r['status']);
                $st_cls = $st === 'active' ? 'cef-green' : ($st === 'blocked' ? 'cef-red' : 'cef-gray');

                $lc = $r['last_call'];
                $ls = (string)($r['last_status'] ?? '');
                $ls_cls = in_array($ls, ['Solved', 'Answered'], true) ? 'cef-green'
                        : (in_array($ls, ['Pending', 'Busy'], true) ? 'cef-amber' : 'cef-red');
            ?>
                <tr>
                    <td>
                        <div class="cef-name"><?= htmlspecialchars($r['full_name'] ?: $r['username']) ?></div>
                        <div class="cef-user">@<?= htmlspecialchars($r['username']) ?></div>
                    </td>
                    <td>
                        <?php if ($r['phone']): ?>
                        <a class="cef-phone" href="tel:<?= htmlspecialchars($r['phone']) ?>">
                            <i class="fa fa-phone" style="font-size:10px;margin-right:4px;"></i><?= htmlspecialchars($r['phone']) ?>
                        </a>
                        <?php else: ?><span class="cef-none">no number</span><?php endif; ?>
                    </td>
                    <td>
                        <span class="cef-pill <?= $cls ?>"><?= date('d M Y', $exp_ts) ?></span>
                        <span class="cef-none" style="margin-left:6px;"><?= $when ?></span>
                    </td>
                    <td><span class="cef-pill <?= $st_cls ?>"><?= htmlspecialchars($r['status'] ?: '—') ?></span></td>
                    <td>
                        <?php if ($lc): ?>
                            <span class="cef-none"><?= date('d M', strtotime($lc)) ?></span>
                            <?php if ($ls !== ''): ?><span class="cef-pill <?= $ls_cls ?>" style="margin-left:5px;"><?= htmlspecialchars($ls) ?></span><?php endif; ?>
                        <?php else: ?>
                            <span class="cef-pill cef-gray">never called</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;">
                            <a href="profile.php?user=<?= urlencode($r['username']) ?>" class="cef-btn cef-btn--blue" style="padding:5px 11px;font-size:11.5px;">
                                <i class="fa fa-headset"></i> Call
                            </a>
                            <a href="../user_view.php?user=<?= urlencode($r['username']) ?>&tab=renew" class="cef-btn cef-btn--green" style="padding:5px 11px;font-size:11.5px;">
                                <i class="fa fa-rotate-right"></i> Renew
                            </a>
                        </div>
                    </td>
                </tr>
            <?php endforeach; else: ?>
                <tr>
                    <td colspan="6" class="cef-empty">
                        <i class="fa fa-check-circle" style="color:var(--ds-success);"></i>
                        <?= $search !== '' ? 'No match for “' . htmlspecialchars($search) . '” in this list.' : 'Nothing in this window.' ?>
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="cef-foot">
        <div>
            <?php if ($total > 0): ?>
            Showing <?= number_format($offset + 1) ?>–<?= number_format(min($offset + $per_page, $total)) ?>
            of <?= number_format($total) ?> · <?= htmlspecialchars($SCOPES[$scope]['label']) ?>
            <?php else: ?>0 results<?php endif; ?>
        </div>

        <?php if ($pages > 1): ?>
        <div class="cef-pager">
            <a class="cef-pg <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= htmlspecialchars($qs(['page' => max(1, $page - 1)])) ?>">‹</a>
            <?php
            $from = max(1, $page - 2);
            $to   = min($pages, $from + 4);
            $from = max(1, $to - 4);
            for ($i = $from; $i <= $to; $i++): ?>
            <a class="cef-pg <?= $i === $page ? 'active' : '' ?>" href="<?= htmlspecialchars($qs(['page' => $i])) ?>"><?= $i ?></a>
            <?php endfor; ?>
            <a class="cef-pg <?= $page >= $pages ? 'disabled' : '' ?>" href="<?= htmlspecialchars($qs(['page' => min($pages, $page + 1)])) ?>">›</a>
        </div>
        <?php endif; ?>
    </div>

</div>

<?php include '../includes/footer.php'; ?>
