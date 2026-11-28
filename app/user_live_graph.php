<?php
require_once 'config.php';
require_once 'includes/auth.php';
requireView('customers');

$username = $_GET['user'] ?? '';
if (!$username) die('User not specified');
$u_safe = $conn->real_escape_string($username);

$user = $conn->query("
    SELECT c.username, c.connection_type, c.static_ip,
           p.speed, p.name plan_name,
           p.fup1_limit, p.fup1_speed,
           p.fup2_limit, p.fup2_speed,
           p.fup3_limit, p.fup3_speed
    FROM customers c
    LEFT JOIN plans p ON c.plan_id = p.id
    WHERE c.username = '$u_safe'
")->fetch_assoc();

$conn_type_lg = $user['connection_type'] ?? 'pppoe';
$static_ip_lg = $user['static_ip']       ?? '';

if (!$user) die('User not found');

/* Parse speed: "100M/50M" → down=100, up=50 */
$speed_raw = $user['speed'] ?? '10M/10M';
preg_match('/^(\d+)[Mm]?\s*\/\s*(\d+)[Mm]?/', $speed_raw, $sm);
$plan_down = (int)($sm[1] ?? 10);
$plan_up   = (int)($sm[2] ?? $sm[1] ?? 10);
$max_speed = max($plan_down, $plan_up, 1);
?>
<style>
.lg-wrap { padding:2px 0; }
.lg-stats { display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px;margin-bottom:14px; }
.lg-stat  { background:var(--bg-input,#f8fafc);border:1px solid var(--border-color);border-radius:10px;padding:10px 13px;display:flex;align-items:center;gap:9px; }
.lg-stat-icon { width:32px;height:32px;border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:13px;flex-shrink:0; }
.lg-stat-val  { font-size:15px;font-weight:800;color:var(--text-primary);line-height:1.1; }
.lg-stat-lbl  { font-size:10.5px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;margin-top:2px; }

.lg-card { background:var(--bg-card);border:1px solid var(--border-color);border-radius:12px;overflow:hidden;box-shadow:var(--shadow-sm); }
.lg-card-head { padding:11px 16px;border-bottom:1px solid var(--border-color);display:flex;align-items:center;justify-content:space-between;background:linear-gradient(90deg,rgba(37,99,235,.05),transparent); }
.lg-card-title { font-size:13px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px; }

.lg-live-dot { width:8px;height:8px;border-radius:50%;background:#16a34a;display:inline-block;animation:lgPulse 1.5s infinite; }
@keyframes lgPulse { 0%,100%{opacity:1;transform:scale(1)} 50%{opacity:.5;transform:scale(.85)} }

.lg-legend { display:flex;gap:14px;align-items:center;flex-wrap:wrap;font-size:11.5px;font-weight:600; }
.lg-leg-dot { width:10px;height:10px;border-radius:50%; }

.lg-meters { display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:12px 16px;border-bottom:1px solid var(--border-color); }
.lg-meter-lbl { font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);margin-bottom:5px;display:flex;align-items:center;justify-content:space-between; }
.lg-meter-bar { height:8px;background:var(--border-color);border-radius:20px;overflow:hidden;margin-top:5px; }
.lg-meter-fill { height:100%;border-radius:20px;transition:width .5s ease; }

.lg-offline { display:none;padding:12px 16px;font-size:12.5px;font-weight:600;color:#f59e0b;align-items:center;gap:8px;border-top:1px solid var(--border-color);background:rgba(245,158,11,.06); }
</style>

<div class="lg-wrap">

<!-- Stat chips -->
<div class="lg-stats">
    <div class="lg-stat">
        <div class="lg-stat-icon" style="background:#dbeafe;color:#1d4ed8;"><i class="fa fa-wifi"></i></div>
        <div>
            <div class="lg-stat-val" style="font-size:12px;max-width:100px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars($user['plan_name'] ?? '—') ?></div>
            <div class="lg-stat-lbl">Plan</div>
        </div>
    </div>
    <div class="lg-stat">
        <div class="lg-stat-icon" style="background:#dcfce7;color:#16a34a;"><i class="fa fa-arrow-down"></i></div>
        <div><div class="lg-stat-val"><?= $plan_down ?>M</div><div class="lg-stat-lbl">Down limit</div></div>
    </div>
    <div class="lg-stat">
        <div class="lg-stat-icon" style="background:#ede9fe;color:#7c3aed;"><i class="fa fa-arrow-up"></i></div>
        <div><div class="lg-stat-val"><?= $plan_up ?>M</div><div class="lg-stat-lbl">Up limit</div></div>
    </div>
    <div class="lg-stat">
        <div class="lg-stat-icon" id="statusIcon" style="background:#dcfce7;color:#16a34a;"><i class="fa fa-circle-check"></i></div>
        <div><div class="lg-stat-val" id="statusVal">Online</div><div class="lg-stat-lbl">Session</div></div>
    </div>
</div>

<!-- Chart card -->
<div class="lg-card">
    <div class="lg-card-head">
        <div class="lg-card-title">
            <span class="lg-live-dot"></span>
            Live Traffic — <?= htmlspecialchars($username) ?>
        </div>
        <div class="lg-legend">
            <div style="display:flex;align-items:center;gap:5px;"><div class="lg-leg-dot" style="background:#3b82f6;"></div> <span>Download</span></div>
            <div style="display:flex;align-items:center;gap:5px;"><div class="lg-leg-dot" style="background:#8b5cf6;"></div> <span>Upload</span></div>
            <span style="color:var(--text-muted);font-weight:400;font-size:11px;">3s refresh</span>
        </div>
    </div>

    <!-- Meter bars -->
    <div class="lg-meters">
        <div>
            <div class="lg-meter-lbl">
                <span><i class="fa fa-arrow-down" style="color:#3b82f6;margin-right:4px;"></i> Download</span>
                <span id="dlVal" style="font-size:16px;font-weight:800;font-family:monospace;color:#3b82f6;">—</span>
            </div>
            <div style="font-size:10px;color:var(--text-muted);margin-bottom:4px;">Mbps · max <?= $plan_down ?> Mbps</div>
            <div class="lg-meter-bar">
                <div class="lg-meter-fill" id="dlBar" style="width:0%;background:linear-gradient(90deg,#3b82f6,#2563eb);"></div>
            </div>
        </div>
        <div>
            <div class="lg-meter-lbl">
                <span><i class="fa fa-arrow-up" style="color:#8b5cf6;margin-right:4px;"></i> Upload</span>
                <span id="ulVal" style="font-size:16px;font-weight:800;font-family:monospace;color:#8b5cf6;">—</span>
            </div>
            <div style="font-size:10px;color:var(--text-muted);margin-bottom:4px;">Mbps · max <?= $plan_up ?> Mbps</div>
            <div class="lg-meter-bar">
                <div class="lg-meter-fill" id="ulBar" style="width:0%;background:linear-gradient(90deg,#8b5cf6,#7c3aed);"></div>
            </div>
        </div>
    </div>

    <!-- Canvas -->
    <div style="padding:14px 16px 10px;">
        <canvas id="liveChart" height="100"></canvas>
    </div>

    <!-- Offline warning -->
    <div class="lg-offline" id="offlineBar">
        <i class="fa fa-circle-exclamation"></i>
        <?php if ($conn_type_lg === 'static'): ?>
        Static user — no Simple Queue found for IP <strong><?= htmlspecialchars($static_ip_lg) ?></strong>.
        Create a Simple Queue on MikroTik named <strong><?= htmlspecialchars($username) ?></strong>
        with target <strong><?= htmlspecialchars($static_ip_lg) ?>/32</strong>
        <?php else: ?>
        No active PPPoE session found — user may be offline
        <?php endif; ?>
    </div>

    <div style="padding:6px 16px 12px;font-size:11px;color:var(--text-muted);text-align:center;">
        <i class="fa fa-database" style="margin-right:3px;"></i>
        Source: <span id="dataSource">connecting…</span> · speed from byte counter delta
    </div>
</div>

</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
const username   = <?= json_encode($username) ?>;
const PLAN_DOWN  = <?= $plan_down ?>;
const PLAN_UP    = <?= $plan_up ?>;
const MAX_SPEED  = <?= $max_speed ?>;
const MAX_PTS    = 30;

/* ── Chart ── */
const isDark  = document.body.classList.contains('dark');
const gridCol = isDark ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.06)';
const txtCol  = isDark ? '#94a3b8' : '#64748b';

const ctx = document.getElementById('liveChart').getContext('2d');
const chart = new Chart(ctx, {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            {
                label: 'Download (Mbps)',
                data: [],
                borderColor: '#3b82f6',
                backgroundColor: 'rgba(59,130,246,.1)',
                fill: true, tension: 0.4, pointRadius: 0, borderWidth: 2,
            },
            {
                label: 'Upload (Mbps)',
                data: [],
                borderColor: '#8b5cf6',
                backgroundColor: 'rgba(139,92,246,.1)',
                fill: true, tension: 0.4, pointRadius: 0, borderWidth: 2,
            }
        ]
    },
    options: {
        responsive: true,
        animation: false,
        interaction: { intersect: false, mode: 'index' },
        plugins: {
            legend: { display: false },
            tooltip: {
                backgroundColor: isDark ? '#1e293b' : '#fff',
                titleColor: txtCol,
                bodyColor: txtCol,
                borderColor: isDark ? '#334155' : '#e2e8f0',
                borderWidth: 1,
                padding: 10,
                callbacks: {
                    label: ctx => ' ' + ctx.dataset.label + ': ' + parseFloat(ctx.parsed.y).toFixed(2) + ' Mbps'
                }
            }
        },
        scales: {
            x: {
                grid: { display: false },
                ticks: { color: txtCol, font: { size: 10 }, maxTicksLimit: 8 }
            },
            y: {
                beginAtZero: true,
                suggestedMax: MAX_SPEED,
                grid: { color: gridCol },
                ticks: {
                    color: txtCol, font: { size: 10 },
                    callback: v => v.toFixed(0) + 'M'
                }
            }
        }
    }
});

/* ── State ── */
var lastIn   = 0;
var lastOut  = 0;
var lastTime = 0;

/* ── Meters update ── */
function updateMeters(dl, ul) {
    var dlPct = Math.min(100, (dl / PLAN_DOWN * 100));
    var ulPct = Math.min(100, (ul / PLAN_UP   * 100));

    document.getElementById('dlVal').textContent = dl.toFixed(2);
    document.getElementById('ulVal').textContent = ul.toFixed(2);
    document.getElementById('dlBar').style.width = dlPct.toFixed(1) + '%';
    document.getElementById('ulBar').style.width = ulPct.toFixed(1) + '%';

    var dlCol = dlPct > 90 ? '#ef4444' : dlPct > 70 ? '#f59e0b' : '#3b82f6';
    var ulCol = ulPct > 90 ? '#ef4444' : ulPct > 70 ? '#f59e0b' : '#8b5cf6';
    document.getElementById('dlBar').style.background = 'linear-gradient(90deg,' + dlCol + ',' + dlCol + 'cc)';
    document.getElementById('ulBar').style.background = 'linear-gradient(90deg,' + ulCol + ',' + ulCol + 'cc)';
}

/* ── Push to chart ── */
function pushChart(dl, ul) {
    var ts = new Date().toLocaleTimeString('en-GB', { hour:'2-digit', minute:'2-digit', second:'2-digit' });
    chart.data.labels.push(ts);
    chart.data.datasets[0].data.push(parseFloat(dl.toFixed(2)));
    chart.data.datasets[1].data.push(parseFloat(ul.toFixed(2)));
    if (chart.data.labels.length > MAX_PTS) {
        chart.data.labels.shift();
        chart.data.datasets[0].data.shift();
        chart.data.datasets[1].data.shift();
    }
    chart.update('none');
}

/* ── Status chip ── */
function setStatus(online) {
    var icon = document.getElementById('statusIcon');
    var val  = document.getElementById('statusVal');
    var bar  = document.getElementById('offlineBar');
    if (online) {
        icon.style.background = '#dcfce7'; icon.style.color = '#16a34a';
        icon.innerHTML = '<i class="fa fa-circle-check"></i>';
        val.textContent = 'Online';
        bar.style.display = 'none';
    } else {
        icon.style.background = '#fee2e2'; icon.style.color = '#dc2626';
        icon.innerHTML = '<i class="fa fa-circle-xmark"></i>';
        val.textContent = 'Offline';
        bar.style.display = 'flex';
    }
}

/* ── Fetch from radacct via user_live_graph_data.php ── */
function fetchLive() {
    fetch('user_live_graph_data.php?user=' + encodeURIComponent(username))
        .then(function(r) { return r.json(); })
        .then(function(d) {
            if (d.offline || !d.time) {
                setStatus(false);
                return;
            }

            /* First run — init counters, don't draw yet */
            if (lastTime === 0) {
                lastIn   = d.in;
                lastOut  = d.out;
                lastTime = d.time;
                setStatus(true);
                return;
            }

            var dt = d.time - lastTime;
            if (dt <= 0) return;

            /* Bytes delta → Mbps
               radacct: acctinputoctets  = traffic INTO router (upload from user)
                        acctoutputoctets = traffic OUT of router (download to user) */
            var dl = Math.max(0, ((d.out - lastOut) * 8) / dt / 1024 / 1024);
            var ul = Math.max(0, ((d.in  - lastIn)  * 8) / dt / 1024 / 1024);

            /* Cap at plan speed */
            dl = Math.min(dl, PLAN_DOWN);
            ul = Math.min(ul, PLAN_UP);

            pushChart(dl, ul);
            updateMeters(dl, ul);
            setStatus(true);
            var src = d.source || 'radacct';
            var srcLabels = { 'api':'RouterOS API', 'queue':'MikroTik Queue', 'arp_only':'ARP (no queue)', 'snmp':'MikroTik SNMP', 'radacct':'RADIUS radacct' };
            var srcEl = document.getElementById('dataSource');
            if (srcEl) srcEl.textContent = srcLabels[src] || src;

            lastIn   = d.in;
            lastOut  = d.out;
            lastTime = d.time;
        })
        .catch(function(e) {
            console.error('Live graph fetch error:', e);
            setStatus(false);
        });
}

/* ── Start ── */
fetchLive();
setInterval(fetchLive, 3000);
</script>
