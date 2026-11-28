<?php
/**
 * ticket_dashboard.php — the support queue at a glance.
 *
 * Reads the same `tickets` rows as tickets.php using the same status strings
 * AND the same branch scope, so the dashboard and the queue can never disagree
 * and a branch admin never sees another branch's customers here.
 */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/ticket_assignment.php';
requireView('tickets');
ticket_ensure_assignment_schema($conn);

$page_title = 'Ticket Dashboard';
$active     = 'tickets';
$me         = (int)($_SESSION['user_id'] ?? 0);
$bw         = branchWhere('t');

$q = fn(string $sql) => $conn->query($sql)->fetch_assoc();

/* ── Headline counts ── */
$total       = (int)($q("SELECT COUNT(*) v FROM tickets t WHERE $bw")['v'] ?? 0);
$open        = (int)($q("SELECT COUNT(*) v FROM tickets t WHERE $bw AND t.status='Open'")['v'] ?? 0);
$in_progress = (int)($q("SELECT COUNT(*) v FROM tickets t WHERE $bw AND t.status='In Progress'")['v'] ?? 0);
$closed      = (int)($q("SELECT COUNT(*) v FROM tickets t WHERE $bw AND t.status='Closed'")['v'] ?? 0);
$high_open   = (int)($q("SELECT COUNT(*) v FROM tickets t WHERE $bw AND t.status<>'Closed' AND t.priority='High'")['v'] ?? 0);
$unassigned  = (int)($q("SELECT COUNT(*) v FROM tickets t WHERE $bw AND t.status<>'Closed' AND t.assigned_to IS NULL")['v'] ?? 0);
$mine        = (int)($q("SELECT COUNT(*) v FROM tickets t WHERE $bw AND t.status<>'Closed' AND t.assigned_to=$me")['v'] ?? 0);

/* Live tickets nobody has replied to yet — the number that actually matters. */
$unanswered = (int)($q("
    SELECT COUNT(*) v FROM tickets t
     WHERE $bw AND t.status <> 'Closed'
       AND NOT EXISTS (SELECT 1 FROM ticket_replies r
                        WHERE r.ticket_id = t.id AND r.sender = 'Admin')
")['v'] ?? 0);

/* ── Live workload by assignee; each row links into the filtered queue ── */
$workload = [];
$wr = $conn->query("
    SELECT t.assigned_to, a.username, COUNT(*) c
      FROM tickets t
      JOIN admins a ON a.id = t.assigned_to
     WHERE $bw AND t.status <> 'Closed'
     GROUP BY t.assigned_to, a.username
     ORDER BY c DESC, a.username ASC
     LIMIT 6
");
while ($wr && ($row = $wr->fetch_assoc())) $workload[] = $row;
$workload_max = 1;
foreach ($workload as $w) $workload_max = max($workload_max, (int)$w['c']);

/* ── Priority split of everything still live ── */
$prio = ['High' => 0, 'Medium' => 0, 'Low' => 0];
$pr = $conn->query("SELECT t.priority, COUNT(*) c FROM tickets t WHERE $bw AND t.status <> 'Closed' GROUP BY t.priority");
while ($pr && ($row = $pr->fetch_assoc())) {
    $prio[$row['priority']] = (int)$row['c'];
}
$prio_max = max(1, max($prio));

/* ── Tickets created per day, last 14 days (gaps filled with 0) ── */
$by_day = [];
$dr = $conn->query("
    SELECT DATE(t.created_at) d, COUNT(*) c
      FROM tickets t
     WHERE $bw AND t.created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
     GROUP BY DATE(t.created_at)
");
while ($dr && ($row = $dr->fetch_assoc())) {
    $by_day[$row['d']] = (int)$row['c'];
}
$day_labels = [];
$day_counts = [];
for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i day"));
    $day_labels[] = date('d M', strtotime($d));
    $day_counts[] = $by_day[$d] ?? 0;
}
$max_day = max(1, max($day_counts));

/* ── Oldest tickets still open — the ones quietly going stale ── */
$oldest = $conn->query("
    SELECT t.id, t.subject, t.priority, t.status, t.created_at, t.assigned_to,
           c.username, c.full_name, a.username AS assignee,
           DATEDIFF(NOW(), t.created_at) AS age
      FROM tickets t
      LEFT JOIN customers c ON c.id = t.customer_id
      LEFT JOIN admins    a ON a.id = t.assigned_to
     WHERE $bw AND t.status <> 'Closed'
     ORDER BY t.created_at ASC
     LIMIT 8
");

/* ── Latest activity ── */
$recent = $conn->query("
    SELECT t.id, t.subject, t.priority, t.status, t.created_at, t.assigned_to,
           c.username, c.full_name, a.username AS assignee
      FROM tickets t
      LEFT JOIN customers c ON c.id = t.customer_id
      LEFT JOIN admins    a ON a.id = t.assigned_to
     WHERE $bw
     ORDER BY t.created_at DESC
     LIMIT 8
");

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.tk-wrap{display:flex;flex-direction:column;gap:18px;}
.tk-head{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;}
.tk-title{font-size:20px;font-weight:800;color:var(--ds-ink);margin:0;display:flex;align-items:center;gap:9px;}
.tk-sub{font-size:12.5px;color:var(--ds-ink-3);margin:5px 0 0;}
.tk-actions{display:flex;gap:8px;flex-wrap:wrap;}
.tk-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 16px;border-radius:9px;font-size:12.5px;font-weight:700;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.tk-btn:hover{text-decoration:none;transform:translateY(-1px);}
.tk-btn--primary{background:var(--ds-brand);border-color:var(--ds-brand);color:var(--ds-ink-inverse);}
.tk-btn--primary:hover{background:var(--ds-brand-active);color:var(--ds-ink-inverse);}

.tk-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(168px,1fr));gap:13px;}
.tk-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:15px 17px;display:flex;align-items:center;gap:12px;box-shadow:var(--ds-shadow-sm);transition:transform .15s,box-shadow .15s;}
.tk-stat:hover{transform:translateY(-2px);box-shadow:var(--ds-shadow-md);}
.tk-ico{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;}
.tk-val{font-size:21px;font-weight:800;color:var(--ds-ink);line-height:1.1;}
.tk-lbl{font-size:10.5px;font-weight:700;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.45px;margin-top:3px;}

.tk-cols{display:grid;grid-template-columns:1.55fr 1fr;gap:16px;align-items:start;}
@media (max-width:1100px){.tk-cols{grid-template-columns:1fr;}}
.tk-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;box-shadow:var(--ds-shadow-sm);overflow:hidden;}
.tk-card-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:700;color:var(--ds-ink);}
.tk-card-head a{font-size:11.5px;font-weight:600;color:var(--ds-brand);text-decoration:none;}
.tk-card-body{padding:16px 18px;}
.tk-chart{position:relative;height:190px;}

.tk-bar{margin-bottom:13px;}
.tk-bar:last-child{margin-bottom:0;}
.tk-bar-top{display:flex;justify-content:space-between;font-size:12px;font-weight:600;color:var(--ds-ink-2);margin-bottom:5px;}
.tk-track{height:8px;border-radius:20px;background:var(--bg-input,var(--ds-surface-2));overflow:hidden;}
.tk-fill{height:100%;border-radius:20px;transition:width .4s;}

.tk-table{width:100%;border-collapse:collapse;font-size:12.5px;}
.tk-table th{text-align:left;padding:9px 12px;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);border-bottom:1px solid var(--ds-line);white-space:nowrap;}
.tk-table td{padding:10px 12px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle;}
.tk-table tr:last-child td{border-bottom:none;}
.tk-table tr:hover td{background:var(--bg-input,var(--ds-surface-2));}
.tk-mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11.5px;color:var(--ds-ink-3);}
.tk-subj{max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:block;}

.tk-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10.5px;font-weight:700;letter-spacing:.2px;}
.tk-open{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}
.tk-prog{background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);}
.tk-closed{background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);}
.tk-p-high{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}
.tk-p-med{background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);}
.tk-p-low{background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);}

.tk-empty{padding:34px 20px;text-align:center;color:var(--ds-ink-3);font-size:13px;}
.tk-empty i{font-size:26px;display:block;margin-bottom:10px;opacity:.45;}
</style>

<div class="main" role="main">
<div class="tk-wrap">

    <div class="tk-head">
        <div>
            <h2 class="tk-title"><i class="fa fa-headset" style="color:var(--ds-brand);"></i> Ticket Dashboard</h2>
            <p class="tk-sub">Where the support queue stands right now — what's open, what's stale, what nobody has answered.</p>
        </div>
        <div class="tk-actions">
            <a href="tickets.php" class="tk-btn"><i class="fa fa-list"></i> Ticket List</a>
            <?php if (canAdd('tickets')): ?>
            <a href="ticket_new.php" class="tk-btn tk-btn--primary"><i class="fa fa-plus"></i> Add Ticket</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="tk-grid">
        <div class="tk-stat">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);"><i class="fa fa-ticket"></i></div>
            <div><div class="tk-val"><?= number_format($total) ?></div><div class="tk-lbl">Total tickets</div></div>
        </div>
        <div class="tk-stat">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-envelope-open"></i></div>
            <div><div class="tk-val"><?= number_format($open) ?></div><div class="tk-lbl">Open</div></div>
        </div>
        <div class="tk-stat">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);"><i class="fa fa-spinner"></i></div>
            <div><div class="tk-val"><?= number_format($in_progress) ?></div><div class="tk-lbl">In progress</div></div>
        </div>
        <div class="tk-stat">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-circle-check"></i></div>
            <div><div class="tk-val"><?= number_format($closed) ?></div><div class="tk-lbl">Closed</div></div>
        </div>
        <div class="tk-stat">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-bolt"></i></div>
            <div><div class="tk-val"><?= number_format($high_open) ?></div><div class="tk-lbl">High priority</div></div>
        </div>
        <div class="tk-stat">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-violet) 10%, transparent);color:var(--ds-violet);"><i class="fa fa-comment-dots"></i></div>
            <div><div class="tk-val"><?= number_format($unanswered) ?></div><div class="tk-lbl">Unanswered</div></div>
        </div>
        <a href="tickets.php?assignee=unassigned" class="tk-stat" style="text-decoration:none;">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--text-muted);"><i class="fa fa-user-slash"></i></div>
            <div><div class="tk-val"><?= number_format($unassigned) ?></div><div class="tk-lbl">Unassigned</div></div>
        </a>
        <a href="tickets.php?assignee=me" class="tk-stat" style="text-decoration:none;">
            <div class="tk-ico" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-user-check"></i></div>
            <div><div class="tk-val"><?= number_format($mine) ?></div><div class="tk-lbl">Assigned to me</div></div>
        </a>
    </div>

    <div class="tk-cols">

        <div class="tk-card">
            <div class="tk-card-head">
                <span><i class="fa fa-chart-column" style="color:var(--ds-brand);margin-right:6px;"></i> Tickets created — last 14 days</span>
                <span style="font-size:11.5px;font-weight:600;color:var(--text-muted);">
                    <?= max($day_counts) > 0 ? 'peak ' . number_format($max_day) . '/day' : 'no tickets yet' ?>
                </span>
            </div>
            <div class="tk-card-body">
                <div class="tk-chart"><canvas id="tkDaily"></canvas></div>
            </div>
        </div>

        <div class="tk-card">
            <div class="tk-card-head">
                <span><i class="fa fa-layer-group" style="color:var(--ds-warning);margin-right:6px;"></i> Open by priority</span>
                <span style="font-size:11.5px;font-weight:600;color:var(--text-muted);">
                    <?= number_format($open + $in_progress) ?> live
                </span>
            </div>
            <div class="tk-card-body">
                <?php
                $prio_meta = [
                    'High'   => ['#dc2626', 'High'],
                    'Medium' => ['#f59e0b', 'Medium'],
                    'Low'    => ['#10b981', 'Low'],
                ];
                foreach ($prio_meta as $key => [$colour, $label]): ?>
                <div class="tk-bar">
                    <div class="tk-bar-top">
                        <span><?= $label ?></span>
                        <span><?= number_format($prio[$key]) ?></span>
                    </div>
                    <div class="tk-track">
                        <div class="tk-fill" style="width:<?= round($prio[$key] / $prio_max * 100) ?>%;background:<?= $colour ?>;"></div>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if ($open + $in_progress === 0): ?>
                <div style="margin-top:14px;font-size:12px;color:var(--text-muted);">
                    <i class="fa fa-circle-check" style="color:var(--ds-success);"></i>
                    Nothing open — the queue is clear.
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="tk-card">
        <div class="tk-card-head">
            <span><i class="fa fa-user-group" style="color:var(--ds-success);margin-right:6px;"></i> Live workload by admin</span>
            <a href="tickets.php?assignee=unassigned"><?= number_format($unassigned) ?> unassigned →</a>
        </div>
        <div class="tk-card-body">
            <?php if (!$workload): ?>
            <div class="tk-empty" style="padding:22px 10px;">
                <i class="fa fa-user-slash"></i>
                No live ticket is assigned yet. Use <b>Take Ticket</b> in the queue to claim one.
            </div>
            <?php else: ?>
            <?php foreach ($workload as $w): $isMine = (int)$w['assigned_to'] === $me; ?>
            <a href="tickets.php?assignee=<?= (int)$w['assigned_to'] ?>" class="tk-bar" style="display:block;text-decoration:none;">
                <div class="tk-bar-top">
                    <span><?= htmlspecialchars($w['username']) ?><?= $isMine ? ' <span style="color:var(--ds-success);">(me)</span>' : '' ?></span>
                    <span><?= (int)$w['c'] ?> live</span>
                </div>
                <div class="tk-track">
                    <div class="tk-fill" style="width:<?= round((int)$w['c'] / $workload_max * 100) ?>%;background:<?= $isMine ? 'var(--ds-success)' : 'var(--ds-brand)' ?>;"></div>
                </div>
            </a>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="tk-card">
        <div class="tk-card-head">
            <span><i class="fa fa-hourglass-half" style="color:var(--ds-danger);margin-right:6px;"></i> Oldest still open</span>
            <a href="tickets.php">View all →</a>
        </div>
        <?php if ($oldest && $oldest->num_rows > 0): ?>
        <table class="tk-table">
            <thead>
                <tr>
                    <th>#</th><th>Customer</th><th>Subject</th>
                    <th>Priority</th><th>Status</th><th>Owner</th><th>Age</th><th></th>
                </tr>
            </thead>
            <tbody>
            <?php while ($t = $oldest->fetch_assoc()):
                $sc = $t['status'] === 'Open' ? 'tk-open' : ($t['status'] === 'In Progress' ? 'tk-prog' : 'tk-closed');
                $pc = $t['priority'] === 'High' ? 'tk-p-high' : ($t['priority'] === 'Medium' ? 'tk-p-med' : 'tk-p-low');
                $age = (int)$t['age'];
            ?>
                <tr>
                    <td class="tk-mono">#<?= (int)$t['id'] ?></td>
                    <td><?= htmlspecialchars($t['username'] ?? '—') ?></td>
                    <td><span class="tk-subj" title="<?= htmlspecialchars($t['subject']) ?>"><?= htmlspecialchars($t['subject']) ?></span></td>
                    <td><span class="tk-pill <?= $pc ?>"><?= htmlspecialchars($t['priority']) ?></span></td>
                    <td><span class="tk-pill <?= $sc ?>"><?= htmlspecialchars($t['status']) ?></span></td>
                    <td>
                        <?php if (!empty($t['assignee'])): ?>
                        <span style="font-size:11.5px;font-weight:700;color:<?= (int)($t['assigned_to'] ?? 0) === $me ? 'var(--ds-success)' : 'var(--text-secondary)' ?>;">
                            <?= htmlspecialchars($t['assignee']) ?>
                        </span>
                        <?php else: ?>
                        <a href="ticket_view.php?id=<?= (int)$t['id'] ?>" style="font-size:11px;color:var(--ds-danger);text-decoration:none;font-weight:700;">Unassigned</a>
                        <?php endif; ?>
                    </td>
                    <td style="font-weight:700;color:<?= $age >= 7 ? 'var(--ds-danger)' : ($age >= 3 ? 'var(--ds-warning)' : 'var(--text-secondary)') ?>;">
                        <?= $age === 0 ? 'today' : $age . 'd' ?>
                    </td>
                    <td><a href="ticket_view.php?id=<?= (int)$t['id'] ?>" class="tk-btn" style="padding:5px 11px;font-size:11.5px;">Open</a></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="tk-empty">
            <i class="fa fa-mug-hot"></i>
            No open tickets. Everything has been closed.
        </div>
        <?php endif; ?>
    </div>

    <div class="tk-card">
        <div class="tk-card-head">
            <span><i class="fa fa-clock-rotate-left" style="color:var(--ds-ink-3);margin-right:6px;"></i> Latest tickets</span>
            <a href="tickets.php">View all →</a>
        </div>
        <?php if ($recent && $recent->num_rows > 0): ?>
        <table class="tk-table">
            <thead>
                <tr>
                    <th>#</th><th>Customer</th><th>Subject</th>
                    <th>Priority</th><th>Status</th><th>Owner</th><th>Created</th><th></th>
                </tr>
            </thead>
            <tbody>
            <?php while ($t = $recent->fetch_assoc()):
                $sc = $t['status'] === 'Open' ? 'tk-open' : ($t['status'] === 'In Progress' ? 'tk-prog' : 'tk-closed');
                $pc = $t['priority'] === 'High' ? 'tk-p-high' : ($t['priority'] === 'Medium' ? 'tk-p-med' : 'tk-p-low');
            ?>
                <tr>
                    <td class="tk-mono">#<?= (int)$t['id'] ?></td>
                    <td><?= htmlspecialchars($t['username'] ?? '—') ?></td>
                    <td><span class="tk-subj" title="<?= htmlspecialchars($t['subject']) ?>"><?= htmlspecialchars($t['subject']) ?></span></td>
                    <td><span class="tk-pill <?= $pc ?>"><?= htmlspecialchars($t['priority']) ?></span></td>
                    <td><span class="tk-pill <?= $sc ?>"><?= htmlspecialchars($t['status']) ?></span></td>
                    <td>
                        <?php if (!empty($t['assignee'])): ?>
                        <span style="font-size:11.5px;font-weight:700;color:<?= (int)($t['assigned_to'] ?? 0) === $me ? 'var(--ds-success)' : 'var(--text-secondary)' ?>;">
                            <?= htmlspecialchars($t['assignee']) ?>
                        </span>
                        <?php else: ?>
                        <a href="ticket_view.php?id=<?= (int)$t['id'] ?>" style="font-size:11px;color:var(--ds-danger);text-decoration:none;font-weight:700;">Unassigned</a>
                        <?php endif; ?>
                    </td>
                    <td style="color:var(--text-muted);font-size:11.5px;"><?= date('d M Y, H:i', strtotime($t['created_at'])) ?></td>
                    <td><a href="ticket_view.php?id=<?= (int)$t['id'] ?>" class="tk-btn" style="padding:5px 11px;font-size:11.5px;">Open</a></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="tk-empty">
            <i class="fa fa-ticket"></i>
            No tickets yet.
            <?php if (canAdd('tickets')): ?>
            <div style="margin-top:14px;">
                <a href="ticket_new.php" class="tk-btn tk-btn--primary"><i class="fa fa-plus"></i> Create the first ticket</a>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function () {
    var el = document.getElementById('tkDaily');
    if (!el || typeof Chart === 'undefined') return;

    var css = getComputedStyle(document.documentElement);
    var gridC = css.getPropertyValue('--border-color').trim() || '#e2e8f0';
    var textC = css.getPropertyValue('--text-muted').trim() || '#94a3b8';

    new Chart(el, {
        type: 'bar',
        data: {
            labels: <?= json_encode($day_labels) ?>,
            datasets: [{
                data: <?= json_encode($day_counts) ?>,
                backgroundColor: 'rgba(37,99,235,.16)',
                borderColor: '#2563eb',
                borderWidth: 1.5,
                borderRadius: 4
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: function (c) {
                            return c.parsed.y + (c.parsed.y === 1 ? ' ticket' : ' tickets');
                        }
                    }
                }
            },
            scales: {
                x: { grid: { display: false }, ticks: { font: { size: 10 }, color: textC, maxRotation: 45 } },
                y: { beginAtZero: true, grid: { color: gridC }, ticks: { font: { size: 10 }, color: textC, precision: 0 } }
            }
        }
    });
})();
</script>

<?php include 'includes/footer.php'; ?>
