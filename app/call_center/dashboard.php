<?php
/**
 * call_center/dashboard.php — the outbound calling queue at a glance.
 *
 * Reads the same tables as the two work lists it links to (call_logs for
 * follow-ups, customers for expiries) so the numbers here always match what
 * the agent sees when they click through.
 */
require '../config.php';
require '../includes/auth.php';
requireModule('call_center');

$page_title = 'Call Center Dashboard';
$active     = 'call_center';

$q = fn(string $sql) => $conn->query($sql)->fetch_assoc();

/* ── Today's activity ── */
$calls_today = (int)($q("SELECT COUNT(*) v FROM call_logs WHERE DATE(call_time)=CURDATE()")['v'] ?? 0);
$fu_today    = (int)($q("SELECT COUNT(*) v FROM call_logs WHERE follow_up_date=CURDATE()")['v'] ?? 0);

/* A follow-up is only "overdue" if nobody has called that customer since the
   date came due — otherwise every historical follow-up would count forever. */
$fu_overdue = (int)($q("
    SELECT COUNT(DISTINCT f.customer_username) v
      FROM call_logs f
     WHERE f.follow_up_date IS NOT NULL
       AND f.follow_up_date < CURDATE()
       AND NOT EXISTS (
             SELECT 1 FROM call_logs n
              WHERE n.customer_username = f.customer_username
                AND n.call_time >= f.follow_up_date)
")['v'] ?? 0);

/* ── Expiry pressure ── */
/* Canonical rule (mirrors FreeRADIUS + users.php): a customer is expired from
   00:00 on their expiry date, i.e. expiry <= CURDATE(). "Expiring" therefore
   starts at expiry > CURDATE() and never includes today. */
$exp_7   = (int)($q("SELECT COUNT(*) v FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)")['v'] ?? 0);
$exp_today = (int)($q("SELECT COUNT(*) v FROM customers WHERE expiry = CURDATE()")['v'] ?? 0);
$expired_7 = (int)($q("SELECT COUNT(*) v FROM customers WHERE expiry BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND CURDATE()")['v'] ?? 0);
$expired_all = (int)($q("SELECT COUNT(*) v FROM customers WHERE expiry <= CURDATE()")['v'] ?? 0);

$open_tickets = (int)($q("SELECT COUNT(*) v FROM tickets WHERE status='Open'")['v'] ?? 0);

/* ── Calls logged per day, last 14 days ── */
$by_day = [];
$dr = $conn->query("
    SELECT DATE(call_time) d, COUNT(*) c
      FROM call_logs
     WHERE call_time >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
     GROUP BY DATE(call_time)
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

/* ── Outcome mix, last 7 days ── */
$outcome = ['Solved' => 0, 'Pending' => 0, 'Open' => 0];
$or = $conn->query("
    SELECT COALESCE(NULLIF(call_status,''), 'Unspecified') s, COUNT(*) c
      FROM call_logs
     WHERE call_time >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
     GROUP BY s
");
while ($or && ($row = $or->fetch_assoc())) {
    $outcome[$row['s']] = (int)$row['c'];
}
$outcome_max = max(1, max($outcome));

/* ── The two work lists, trimmed ── */
$today_list = $conn->query("
    SELECT c.username, c.full_name, c.phone, l.notes, l.follow_up_date
      FROM call_logs l
      JOIN customers c ON c.username = l.customer_username
     WHERE l.follow_up_date = CURDATE()
     ORDER BY l.call_time DESC
     LIMIT 6
");

$expiring_list = $conn->query("
    SELECT username, full_name, phone, expiry,
           DATEDIFF(expiry, CURDATE()) AS days_left
      FROM customers
     WHERE expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
     ORDER BY expiry ASC
     LIMIT 6
");

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>
<style>
.ccd-wrap{display:flex;flex-direction:column;gap:18px;}
.ccd-head{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;}
.ccd-title{font-size:20px;font-weight:800;color:var(--ds-ink);margin:0;display:flex;align-items:center;gap:9px;}
.ccd-sub{font-size:12.5px;color:var(--ds-ink-3);margin:5px 0 0;}
.ccd-actions{display:flex;gap:8px;flex-wrap:wrap;}
.ccd-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 16px;border-radius:9px;font-size:12.5px;font-weight:700;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.ccd-btn:hover{text-decoration:none;transform:translateY(-1px);}
.ccd-btn--primary{background:var(--ds-brand);border-color:var(--ds-brand);color:var(--ds-ink-inverse);}
.ccd-btn--primary:hover{background:var(--ds-brand-active);color:var(--ds-ink-inverse);}

.ccd-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(168px,1fr));gap:13px;}
.ccd-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:15px 17px;display:flex;align-items:center;gap:12px;box-shadow:var(--ds-shadow-sm);transition:transform .15s,box-shadow .15s;}
.ccd-stat:hover{transform:translateY(-2px);box-shadow:var(--ds-shadow-md);}
.ccd-ico{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;font-size:17px;flex-shrink:0;}
.ccd-val{font-size:21px;font-weight:800;color:var(--ds-ink);line-height:1.1;}
.ccd-lbl{font-size:10.5px;font-weight:700;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.45px;margin-top:3px;}

.ccd-cols{display:grid;grid-template-columns:1.55fr 1fr;gap:16px;align-items:start;}
@media (max-width:1100px){.ccd-cols{grid-template-columns:1fr;}}
.ccd-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;box-shadow:var(--ds-shadow-sm);overflow:hidden;}
.ccd-card-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:700;color:var(--ds-ink);}
.ccd-card-head a{font-size:11.5px;font-weight:600;color:var(--ds-brand);text-decoration:none;}
.ccd-card-body{padding:16px 18px;}
.ccd-chart{position:relative;height:190px;}

.ccd-bar{margin-bottom:13px;}
.ccd-bar:last-child{margin-bottom:0;}
.ccd-bar-top{display:flex;justify-content:space-between;font-size:12px;font-weight:600;color:var(--ds-ink-2);margin-bottom:5px;}
.ccd-track{height:8px;border-radius:20px;background:var(--bg-input,var(--ds-surface-2));overflow:hidden;}
.ccd-fill{height:100%;border-radius:20px;transition:width .4s;}

.ccd-table{width:100%;border-collapse:collapse;font-size:12.5px;}
.ccd-table th{text-align:left;padding:9px 12px;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);border-bottom:1px solid var(--ds-line);white-space:nowrap;}
.ccd-table td{padding:10px 12px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle;}
.ccd-table tr:last-child td{border-bottom:none;}
.ccd-table tr:hover td{background:var(--bg-input,var(--ds-surface-2));}
.ccd-name{font-weight:600;}
.ccd-user{font-size:11.5px;color:var(--ds-ink-3);}
.ccd-phone{color:var(--ds-brand);font-weight:600;text-decoration:none;white-space:nowrap;}

.ccd-pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.ccd-red{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}
.ccd-amber{background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);}
.ccd-green{background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);}
.ccd-gray{background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);}

.ccd-empty{padding:30px 20px;text-align:center;color:var(--ds-ink-3);font-size:13px;}
.ccd-empty i{font-size:24px;display:block;margin-bottom:9px;opacity:.45;}
.ccd-note{font-size:11.5px;color:var(--ds-ink-3);}
</style>

<div class="main" role="main">
<div class="ccd-wrap">

    <div class="ccd-head">
        <div>
            <h2 class="ccd-title"><i class="fa fa-phone-volume" style="color:var(--ds-brand);"></i> Call Center Dashboard</h2>
            <p class="ccd-sub"><?= date('l, d F Y') ?> — what needs calling today, and how the queue looked this week.</p>
        </div>
        <div class="ccd-actions">
            <a href="today_followup.php" class="ccd-btn"><i class="fa fa-calendar-check"></i> Today Follow Up</a>
            <a href="expiry_followup.php" class="ccd-btn ccd-btn--primary"><i class="fa fa-calendar-xmark"></i> Expiry Follow Up</a>
        </div>
    </div>

    <div class="ccd-grid">
        <div class="ccd-stat">
            <div class="ccd-ico" style="background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);"><i class="fa fa-phone"></i></div>
            <div><div class="ccd-val"><?= number_format($calls_today) ?></div><div class="ccd-lbl">Calls today</div></div>
        </div>
        <div class="ccd-stat">
            <div class="ccd-ico" style="background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);"><i class="fa fa-calendar-check"></i></div>
            <div><div class="ccd-val"><?= number_format($fu_today) ?></div><div class="ccd-lbl">Follow-ups today</div></div>
        </div>
        <div class="ccd-stat">
            <div class="ccd-ico" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-clock-rotate-left"></i></div>
            <div><div class="ccd-val"><?= number_format($fu_overdue) ?></div><div class="ccd-lbl">Overdue</div></div>
        </div>
        <div class="ccd-stat">
            <div class="ccd-ico" style="background:color-mix(in srgb, var(--ds-warning) 12%, transparent);color:var(--ds-warning);"><i class="fa fa-hourglass-half"></i></div>
            <div><div class="ccd-val"><?= number_format($exp_7) ?></div><div class="ccd-lbl">Expiring 7 days</div></div>
        </div>
        <div class="ccd-stat">
            <div class="ccd-ico" style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);"><i class="fa fa-calendar-xmark"></i></div>
            <div><div class="ccd-val"><?= number_format($expired_7) ?></div><div class="ccd-lbl">Expired 7 days</div></div>
        </div>
        <div class="ccd-stat">
            <div class="ccd-ico" style="background:color-mix(in srgb, var(--ds-violet) 10%, transparent);color:var(--ds-violet);"><i class="fa fa-headset"></i></div>
            <div><div class="ccd-val"><?= number_format($open_tickets) ?></div><div class="ccd-lbl">Open tickets</div></div>
        </div>
    </div>

    <div class="ccd-cols">

        <div class="ccd-card">
            <div class="ccd-card-head">
                <span><i class="fa fa-chart-column" style="color:var(--ds-brand);margin-right:6px;"></i> Calls logged — last 14 days</span>
                <span class="ccd-note"><?= max($day_counts) > 0 ? 'peak ' . number_format($max_day) . '/day' : 'no calls logged yet' ?></span>
            </div>
            <div class="ccd-card-body">
                <div class="ccd-chart"><canvas id="ccCalls"></canvas></div>
            </div>
        </div>

        <div class="ccd-card">
            <div class="ccd-card-head">
                <span><i class="fa fa-circle-nodes" style="color:var(--ds-violet);margin-right:6px;"></i> Outcomes — last 7 days</span>
            </div>
            <div class="ccd-card-body">
                <?php
                $out_meta = [
                    'Solved'  => ['#10b981', 'Solved'],
                    'Pending' => ['#f59e0b', 'Pending'],
                    'Open'    => ['#dc2626', 'Open'],
                ];
                foreach ($out_meta as $k => [$colour, $label]): ?>
                <div class="ccd-bar">
                    <div class="ccd-bar-top"><span><?= $label ?></span><span><?= number_format($outcome[$k]) ?></span></div>
                    <div class="ccd-track"><div class="ccd-fill" style="width:<?= round($outcome[$k] / $outcome_max * 100) ?>%;background:<?= $colour ?>;"></div></div>
                </div>
                <?php endforeach; ?>

                <div class="ccd-note" style="margin-top:14px;border-top:1px solid var(--border-color);padding-top:12px;">
                    <i class="fa fa-calendar-xmark" style="color:var(--ds-danger);"></i>
                    <a href="expiry_followup.php?scope=expired_all" style="color:var(--ds-brand);text-decoration:none;font-weight:600;">
                        <?= number_format($expired_all) ?> accounts already expired
                    </a> — most are legacy.
                </div>
            </div>
        </div>
    </div>

    <div class="ccd-card">
        <div class="ccd-card-head">
            <span><i class="fa fa-calendar-check" style="color:var(--ds-warning);margin-right:6px;"></i> Today's follow-ups</span>
            <a href="today_followup.php">Open list →</a>
        </div>
        <?php if ($today_list && $today_list->num_rows > 0): ?>
        <table class="ccd-table">
            <thead><tr><th>Customer</th><th>Phone</th><th>Notes</th><th></th></tr></thead>
            <tbody>
            <?php while ($c = $today_list->fetch_assoc()): ?>
                <tr>
                    <td>
                        <div class="ccd-name"><?= htmlspecialchars($c['full_name'] ?: $c['username']) ?></div>
                        <div class="ccd-user">@<?= htmlspecialchars($c['username']) ?></div>
                    </td>
                    <td><a class="ccd-phone" href="tel:<?= htmlspecialchars($c['phone']) ?>"><i class="fa fa-phone" style="font-size:10px;margin-right:4px;"></i><?= htmlspecialchars($c['phone'] ?: '—') ?></a></td>
                    <td style="max-width:280px;font-size:12px;color:var(--text-secondary);"><?= htmlspecialchars(mb_substr((string)$c['notes'], 0, 90)) ?: '—' ?></td>
                    <td><a href="profile.php?user=<?= urlencode($c['username']) ?>" class="ccd-btn" style="padding:5px 11px;font-size:11.5px;">Call</a></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="ccd-empty">
            <i class="fa fa-check-circle" style="color:var(--ds-success);"></i>
            No follow-ups scheduled for today.
        </div>
        <?php endif; ?>
    </div>

    <div class="ccd-card">
        <div class="ccd-card-head">
            <span><i class="fa fa-hourglass-half" style="color:var(--ds-danger);margin-right:6px;"></i> Expiring within 7 days</span>
            <a href="expiry_followup.php">Open list →</a>
        </div>
        <?php if ($expiring_list && $expiring_list->num_rows > 0): ?>
        <table class="ccd-table">
            <thead><tr><th>Customer</th><th>Phone</th><th>Expiry</th><th></th></tr></thead>
            <tbody>
            <?php while ($u = $expiring_list->fetch_assoc()):
                $dl = (int)$u['days_left'];
                $cls = $dl <= 1 ? 'ccd-red' : ($dl <= 3 ? 'ccd-amber' : 'ccd-green');
                $when = $dl === 0 ? 'today' : ($dl . 'd left');
            ?>
                <tr>
                    <td>
                        <div class="ccd-name"><?= htmlspecialchars($u['full_name'] ?: $u['username']) ?></div>
                        <div class="ccd-user">@<?= htmlspecialchars($u['username']) ?></div>
                    </td>
                    <td><a class="ccd-phone" href="tel:<?= htmlspecialchars($u['phone']) ?>"><i class="fa fa-phone" style="font-size:10px;margin-right:4px;"></i><?= htmlspecialchars($u['phone'] ?: '—') ?></a></td>
                    <td>
                        <span class="ccd-pill <?= $cls ?>"><?= date('d M Y', strtotime($u['expiry'])) ?></span>
                        <span class="ccd-note" style="margin-left:6px;"><?= $when ?></span>
                    </td>
                    <td><a href="profile.php?user=<?= urlencode($u['username']) ?>" class="ccd-btn" style="padding:5px 11px;font-size:11.5px;">Call</a></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="ccd-empty">
            <i class="fa fa-check-circle" style="color:var(--ds-success);"></i>
            Nobody expires in the next 7 days.
        </div>
        <?php endif; ?>
    </div>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function () {
    var el = document.getElementById('ccCalls');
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
                tooltip: { callbacks: { label: c => c.parsed.y + (c.parsed.y === 1 ? ' call' : ' calls') } }
            },
            scales: {
                x: { grid: { display: false }, ticks: { font: { size: 10 }, color: textC, maxRotation: 45 } },
                y: { beginAtZero: true, grid: { color: gridC }, ticks: { font: { size: 10 }, color: textC, precision: 0 } }
            }
        }
    });
})();
</script>

<!-- Inbound call popup (polls inbound_poll.php every 5s) -->
<div id="inboundPopup" style="display:none;position:fixed;bottom:24px;right:24px;z-index:9999;
     max-width:360px;background:var(--ds-surface);border:1px solid var(--ds-line);
     border-radius:12px;box-shadow:0 12px 40px rgba(0,0,0,.18);padding:16px 18px;">
    <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;">
        <div style="width:36px;height:36px;border-radius:10px;background:var(--ds-brand-soft);color:var(--ds-brand);
                    display:flex;align-items:center;justify-content:center;font-size:16px;">
            <i class="fa fa-phone-volume"></i>
        </div>
        <div>
            <div style="font-weight:700;font-size:14px;">Incoming call</div>
            <div id="ibNum" style="font-size:12px;color:var(--ds-ink-3);"></div>
        </div>
        <button onclick="document.getElementById('inboundPopup').style.display='none'"
                style="margin-left:auto;background:none;border:none;font-size:16px;cursor:pointer;color:var(--ds-ink-3);">&times;</button>
    </div>
    <div id="ibCust" style="font-size:13px;margin-bottom:10px;"></div>
    <div style="display:flex;gap:8px;">
        <a id="ibCall" href="#" class="btn btn-primary btn-sm" style="flex:1;text-align:center;">
            <i class="fa fa-phone"></i> Call back
        </a>
        <a id="ibView" href="#" class="btn btn-secondary btn-sm" style="flex:1;text-align:center;">
            <i class="fa fa-user"></i> View customer
        </a>
    </div>
</div>
<script>
(function(){
    const seen = new Set(JSON.parse(sessionStorage.getItem('ibSeen') || '[]'));
    function saveSeen(){ sessionStorage.setItem('ibSeen', JSON.stringify([...seen].slice(-50))); }
    async function poll(){
        try {
            const r = await fetch('inbound_poll.php', {credentials:'same-origin'});
            const j = await r.json();
            if (!j.ok || !j.calls) return;
            for (const c of j.calls) {
                if (seen.has(c.id)) continue;
                seen.add(c.id); saveSeen();
                document.getElementById('ibNum').textContent = c.number + '  ·  ' + c.time;
                const cust = c.customer;
                const box = document.getElementById('ibCust');
                if (cust) {
                    box.innerHTML = '<strong>' + (cust.name || cust.username) + '</strong>'
                        + '<br><span style="color:var(--ds-ink-3);font-size:12px;">' + cust.username + ' · expires ' + (cust.expiry || '—') + '</span>';
                    document.getElementById('ibView').href = '../user_view.php?user=' + encodeURIComponent(cust.username);
                    document.getElementById('ibView').style.display = '';
                } else {
                    box.innerHTML = '<span style="color:var(--ds-ink-3);">No matching customer in the database.</span>';
                    document.getElementById('ibView').style.display = 'none';
                }
                document.getElementById('inboundPopup').style.display = 'block';
                setTimeout(() => { document.getElementById('inboundPopup').style.display = 'none'; }, 15000);
            }
        } catch (e) { /* silent */ }
    }
    setInterval(poll, 5000);
    poll();
})();
</script>

<?php include '../includes/footer.php'; ?>
