<?php

include 'config.php';
include 'includes/genieacs_api.php';

$page_title = "Main Dashboard";
$active = "dashboard";

include 'includes/auth.php';
requireView('dashboard');

// Main stats
$total_users   = $conn->query("SELECT COUNT(*) c FROM customers")->fetch_assoc()['c'] ?? 0;
$active_users  = $conn->query("SELECT COUNT(*) c FROM customers WHERE status='active'")->fetch_assoc()['c'] ?? 0;
$expired_users = $conn->query("SELECT COUNT(*) c FROM customers WHERE expiry <= CURDATE()")->fetch_assoc()['c'] ?? 0;
$online_users  = $conn->query("SELECT COUNT(*) c FROM radacct WHERE acctstoptime IS NULL")->fetch_assoc()['c'] ?? 0;

// Financial stats
$today_revenue = $conn->query("SELECT COALESCE(SUM(amount), 0) as total FROM invoices WHERE DATE(created_at) = CURDATE()")->fetch_assoc()['total'] ?? 0;
$month_revenue = $conn->query("SELECT COALESCE(SUM(amount), 0) as total FROM invoices WHERE MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())")->fetch_assoc()['total'] ?? 0;

// Revenue trend - last 12 months (Splynx-style chart)
$rev_labels = [];
$rev_values = [];
$rev_res = $conn->query("
    SELECT DATE_FORMAT(created_at, '%b %Y') AS lbl,
           COALESCE(SUM(amount), 0) AS total
      FROM invoices
     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
     GROUP BY DATE_FORMAT(created_at, '%Y-%m'), lbl
     ORDER BY MIN(created_at) ASC
");
if ($rev_res) while ($r = $rev_res->fetch_assoc()) { $rev_labels[] = $r['lbl']; $rev_values[] = (float)$r['total']; }
if (count($rev_labels) < 2) { $rev_labels = [date('M Y', strtotime('-1 month')), date('M Y')]; $rev_values = [0.0, (float)$month_revenue]; }

// Expiring soon
$expiring_soon = $conn->query("SELECT COUNT(*) c FROM customers WHERE expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)")->fetch_assoc()['c'] ?? 0;
$total_tickets = $conn->query("SELECT COUNT(*) c FROM tickets WHERE status='Open'")->fetch_assoc()['c'] ?? 0;

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>
/* Dashboard-local components, on design-system tokens.
   The previous version hard-coded #fff / #f1f5f9 / #94a3b8 / #3b82f6, which
   meant the Infrastructure Monitor stayed light in dark mode and never matched
   the rest of the panel. Everything below resolves through --ds-* now. */

/* ── Page headings ─────────────────────────────────────────────────────────
   These were inline `style="color:var(--ds-ink)"` on every <h3>, so they stayed navy
   in dark mode. One class instead. */
.dash-head { margin-bottom:var(--ds-space-4); }
.dash-head h3 {
  margin:0;
  color:var(--ds-ink);
  font-size:var(--ds-text-lg);
  font-weight:var(--ds-weight-bold);
  letter-spacing:var(--ds-tracking-tight);
}
.dash-head p {
  margin:4px 0 0;
  color:var(--ds-ink-3);
  font-size:var(--ds-text-sm);
}

/* ── Monitor grid ──────────────────────────────────────────────────────────
   300px minimum: below that a label and a value start colliding on one line,
   which is what made the old 280px cards feel congested. Under 300px available
   width the card takes the full row instead of squeezing.
   `align-items: start` stops every card in a row from being stretched to the
   height of the tallest one — the Call Center and NAS cards carry two rows of
   data, and stretching them to match Server Resources left them two-thirds
   empty. */
.monitor-grid {
  display:grid;
  grid-template-columns:repeat(auto-fit, minmax(min(100%, 300px), 1fr));
  align-items:start;
  gap:var(--ds-space-4);
  margin-bottom:var(--ds-space-5);
}

/* Same glass surface as .ds-card, so the row above the KPI cards does not look
   like a different product. Flex column so the stats can sit at the top and any
   trailing note is pushed to the bottom edge. */
.monitor-card {
  position:relative;
  display:flex;
  flex-direction:column;
  overflow:hidden;
  padding:var(--ds-space-5);
  border:1px solid transparent;
  border-radius:var(--ds-radius-lg);
  background:linear-gradient(180deg, var(--ds-surface) 0%, var(--ds-glass) 100%) padding-box,
      linear-gradient(150deg,
          var(--ds-glass-line) 0%,
          var(--ds-line) 55%,
          var(--ds-brand-soft-line) 100%) border-box;
  box-shadow:var(--ds-shadow-sm);
  color:var(--ds-ink);
}

/* The card heading was 11px uppercase with wide tracking — the same shouty
   micro-label that made the KPI cards look like a template. A plain 13px
   label in ink-2 reads as a heading and leaves the numbers to be the
   thing you notice. */
.monitor-card h4 {
  display:flex;
  align-items:center;
  gap:var(--ds-space-2);
  margin:0 0 var(--ds-space-3);
  font-size:var(--ds-text-label);
  font-weight:600;
  letter-spacing:0;
  text-transform:none;
  color:var(--ds-ink-2);
  white-space:nowrap;
  overflow:hidden;
  text-overflow:ellipsis;
}

/* ── Stat row ──────────────────────────────────────────────────────────────
   `min-width: 0` on both halves is what stops the collision: without it a flex
   item refuses to shrink below its content and the value pushes the label out. */
.monitor-stat {
  display:flex;
  align-items:baseline;
  justify-content:space-between;
  gap:var(--ds-space-3);
  min-width:0;
  padding-block:3px;
  font-size:var(--ds-text-sm);
}

.monitor-stat label {
  flex:0 1 auto;
  min-width:0;
  color:var(--ds-ink-3);
  font-weight:var(--ds-weight-medium);
  white-space:nowrap;
}

.monitor-stat span {
  flex:0 1 auto;
  min-width:0;
  max-width:66%;
  color:var(--ds-ink);
  font-weight:var(--ds-weight-bold);
  font-family:var(--ds-font-data);
  font-variant-numeric:tabular-nums;
  text-align:right;
  white-space:nowrap;
  overflow:hidden;
  text-overflow:ellipsis;
}

/* A status pill used as a stat value keeps pill metrics, not the mono/ellipsis
   treatment meant for numbers. */
.monitor-stat span.status-box {
  max-width:none;
  font-family:var(--ds-font-ui);
  font-weight:var(--ds-weight-bold);
  overflow:visible;
  text-overflow:clip;
}

.monitor-note {
  margin-top:auto;
  padding-top:var(--ds-space-2);
  font-size:var(--ds-text-2xs);
  color:var(--ds-ink-3);
  white-space:nowrap;
  overflow:hidden;
  text-overflow:ellipsis;
}

/* Empty state, so a card with no data reads as "nothing configured" rather
   than "still loading" forever. */
.monitor-empty {
  display:flex;
  align-items:center;
  gap:var(--ds-space-2);
  margin:var(--ds-space-2) 0 0;
  font-size:var(--ds-text-xs);
  color:var(--ds-ink-3);
}

.status-dot {
    display:inline-block;
    width:8px;
    height:8px;
    margin-right:5px;
    border-radius:50%;
}
.dot-online  { background:var(--ds-success); box-shadow:0 0 8px -1px var(--ds-success); }
.dot-offline { background:var(--ds-danger); }

/* Status pill */
.status-box {
    display:inline-flex;
    align-items:center;
    gap:4px;
    padding:5px 12px;
    border-radius:var(--ds-radius-full);
    font-size:var(--ds-text-xs);
    font-weight:var(--ds-weight-bold);
    background:var(--ds-surface-3);
    color:var(--ds-ink-2);
}
.status-box.online  { background:var(--ds-success-soft); color:var(--ds-success); }
.status-box.offline { background:var(--ds-danger-soft);  color:var(--ds-danger); }

/* Utilisation bar */
.prog-bar {
    height:6px;
    margin:2px 0 var(--ds-space-3);
    border-radius:var(--ds-radius-full);
    background:var(--ds-surface-3);
    overflow:hidden;
}
.prog-fill {
    height:100%;
    width:0%;
    border-radius:var(--ds-radius-full);
    background-image:var(--ds-grad-brand);
    transition:width 0.5s var(--ds-ease), background-image var(--ds-dur) ease;
}
/* Threshold states are classes so they inherit the theme; the old code wrote
   #ef4444 / #f59e0b inline and ignored dark mode entirely. */
.prog-fill.warn   { background-image:var(--ds-grad-amber); }
.prog-fill.danger { background-image:var(--ds-grad-rose); }

/* ── KPI cards ─────────────────────────────────────────────────────────────
   "NPR 0" used to render as one string at full display size, which read as a
   jumbled token. The currency is now a proper prefix. */
.card-value .cur {
  margin-right:4px;
  font-size:0.56em;
  font-weight:var(--ds-weight-medium);
  letter-spacing:0.02em;
  vertical-align:0.22em;
  color:var(--ds-ink-3);
}

/* ── Bottom panels ─────────────────────────────────────────────────────────
   These used to be `class="table"`, which is Bootstrap's table component. On a
   <div> that pulls in `.table > :not(caption) > * > *` and paints every row
   white — invisible in light mode, a white slab in dark mode. Renamed so the
   Bootstrap component cannot apply. */
.dash-panel {
  border:1px solid var(--ds-line);
  border-radius:var(--ds-radius-lg);
  background:var(--ds-surface);
  box-shadow:var(--ds-shadow-sm);
  overflow:hidden;
}
.dash-panel-head {
  padding:var(--ds-space-4) var(--ds-space-5);
  border-bottom:1px solid var(--ds-line);
}
.dash-panel-head h3 {
  margin:0;
  color:var(--ds-ink);
  font-size:var(--ds-text-sm);
  font-weight:var(--ds-weight-bold);
  letter-spacing:var(--ds-tracking-tight);
}
.dash-panel-body { padding:var(--ds-space-4); }
/* The panel already draws the border and radius; the table must not repeat it. */
.dash-panel table {
  border:0;
  border-radius:0;
  background:transparent;
}

/* Quick Control tiles, on tokens instead of four hard-coded pastels. */
.qc-grid {
  display:grid;
  grid-template-columns:repeat(auto-fit, minmax(min(100%, 140px), 1fr));
  gap:var(--ds-space-3);
  padding:var(--ds-space-4);
}
.qc-tile {
  display:flex;
  align-items:center;
  gap:var(--ds-space-2);
  padding:var(--ds-space-4);
  border:1px solid var(--ds-line);
  border-radius:var(--ds-radius);
  background:var(--ds-surface-2);
  color:var(--ds-ink-2);
  font-size:var(--ds-text-sm);
  font-weight:var(--ds-weight-medium);
  text-decoration:none;
  transition:border-color var(--ds-dur) ease, background var(--ds-dur) ease,
              color var(--ds-dur) ease;
}
.qc-tile:hover {
  border-color:var(--ds-brand-soft-line);
  background:var(--ds-brand-soft);
  color:var(--ds-brand-active);
  text-decoration:none;
}
.qc-tile i { color:var(--ds-brand); }
</style>

<script src="https://cdn.jsdelivr.net/npm/raphael@2.3.0/raphael.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/justgage@1.3.5/justgage.min.js"></script>

<div class="main" role="main">
    <div class="dash-head">
        <h3>Infrastructure Monitor</h3>
        <p>Real-time backend service analytics</p>
    </div>

    <!-- Real-time Detailed Monitors -->
    <div class="monitor-grid">
        <!-- Database Card -->
        <div class="monitor-card">
            <h4><i class="fa fa-database" style="color: var(--ds-brand);"></i> Database Server</h4>
            <div class="monitor-stat">
                <label>Status</label>
                <span id="db-status"><span class="status-dot dot-online"></span> Online</span>
            </div>
            <div class="monitor-stat">
                <label>Uptime</label>
                <span id="db-uptime">&mdash;</span>
            </div>
            <div class="monitor-stat">
                <label>Version</label>
                <span id="db-version">&mdash;</span>
            </div>
        </div>

        <!-- RADIUS Card -->
        <div class="monitor-card">
            <h4><i class="fa fa-shield-alt" style="color: var(--ds-violet);"></i>RADIUS Engine</h4>
            <div class="monitor-stat">
                <label>Auth Today</label>
                <span id="rad-auth" style="color: var(--ds-success);">0 Success</span>
            </div>
            <div class="monitor-stat">
                <label>Rejections</label>
                <span id="rad-fail" style="color: var(--ds-danger);">0 Failed</span>
            </div>
            <div class="monitor-stat">
                <label>Process</label>
                <span id="rad-status">&mdash;</span>
            </div>
        </div>

        <!-- GenieACS Card -->
        <div class="monitor-card">
            <h4><i class="fa fa-microchip" style="color: var(--ds-warning);"></i>ACS API</h4>
            <div class="monitor-stat">
                <label>Connection</label>
                <span id="acs-status">&mdash;</span>
            </div>
            <div class="monitor-stat">
                <label>Task Queue</label>
                <span id="acs-tasks">0 Pending</span>
            </div>
            <div class="monitor-stat">
                <label>API Latency</label>
                <span id="acs-lat">Stable</span>
            </div>
        </div>

        <!-- System Resources Card -->
        <div class="monitor-card">
            <h4><i class="fa fa-server" style="color: var(--ds-ink-3);"></i> Server Resources</h4>
            <div class="monitor-stat">
                <label>CPU Load</label>
                <span id="sys-cpu">0.00</span>
            </div>
            <div class="prog-bar">
                <div id="cpu-bar" class="prog-fill"></div>
            </div>
            <div class="monitor-stat">
                <label>RAM Usage</label>
                <span id="sys-mem">0%</span>
            </div>
            <div class="prog-bar">
                <div id="mem-bar" class="prog-fill"></div>
            </div>
            <div class="monitor-note" id="sys-uptime">Uptime &mdash;</div>
        </div>

<!-- Asterisk Status -->   
<div class="monitor-card">
<h4><i class="fa fa-phone" style="color: var(--ds-ink-3);"></i>Call Center</h4>
<div class="monitor-stat">
    <label>Engine</label>
    <span>Asterisk AMI</span>
</div>
<div class="monitor-stat">
    <label>Status</label>
    <span id="asteriskStatus" class="status-box">Checking&hellip;</span>
</div>
</div>

<!-- Nas Live Traffic-->
<div class="monitor-card">
<h4><i class="fa fa-server" style="color: var(--ds-ink-3);"></i> NAS Live Traffic</h4>
<div id="routers"><p class="monitor-empty">Loading routers&hellip;</p></div>
</div>


</div>

    <!-- Main Stats Section -->
    <div class="dash-head">
        <h3>Business Summary</h3>
    </div>

    <div class="cards" style="margin-bottom: 25px;">
        <div class="card"><div class="card-header" onclick="location.href='users.php'"><div><div class="card-title">Total Customers</div><div class="card-value"><?= number_format($total_users) ?></div></div><div class="card-icon blue"><i class="fa fa-users"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='report/active_users.php'"><div><div class="card-title">Active Users</div><div class="card-value"><?= number_format($active_users) ?></div></div><div class="card-icon green"><i class="fa fa-user-check"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='online.php'"><div><div class="card-title">Online Now</div><div class="card-value"><?= number_format($online_users) ?></div></div><div class="card-icon cyan"><i class="fa fa-wifi"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='report/expired_users.php'"><div><div class="card-title">Expired Users</div><div class="card-value"><?= number_format($expired_users) ?></div></div><div class="card-icon red"><i class="fa fa-user-xmark"></i></div></div></div>
    </div>

    <div class="cards" style="margin-bottom: 25px;">
        <div class="card"><div class="card-header"><div><div class="card-title">Today's Revenue</div><div class="card-value"><span class="cur">NPR</span><?= number_format($today_revenue) ?></div></div><div class="card-icon green"><i class="fa fa-sack-dollar"></i></div></div></div>
        <div class="card"><div class="card-header"><div><div class="card-title">Monthly Revenue</div><div class="card-value"><span class="cur">NPR</span><?= number_format($month_revenue) ?></div></div><div class="card-icon blue"><i class="fa fa-calendar"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='report/expiring_users.php'"><div><div class="card-title">Expiring Soon</div><div class="card-value"><?= $expiring_soon ?></div></div><div class="card-icon orange"><i class="fa fa-clock"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='tickets.php'"><div><div class="card-title">Open Tickets</div><div class="card-value"><?= $total_tickets ?></div></div><div class="card-icon red"><i class="fa fa-headset"></i></div></div></div>
    </div>

    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Recent Network Activity</h3></div>
            <table style="width:100%;">
                <thead><tr><th>User</th><th>Action</th><th>Time</th></tr></thead>
                <tbody>
                    <?php
                    $logs = $conn->query("SELECT * FROM radacct ORDER BY radacctid DESC LIMIT 5");
                    if ($logs && $logs->num_rows > 0):
                        while($l = $logs->fetch_assoc()):
                    ?>
                    <tr>
                        <td style="font-weight:600;"><?= htmlspecialchars($l['username']) ?></td>
                        <td><span class="badge <?= empty($l['acctstoptime']) ? 'active' : 'expired' ?>"><?= empty($l['acctstoptime']) ? 'Online' : 'Offline' ?></span></td>
                        <td style="font-size:12px; color: var(--ds-ink-3);"><?= date('h:i A', strtotime($l['acctstarttime'])) ?></td>
                    </tr>
                    <?php
                        endwhile;
                    else:
                    ?>
                    <tr>
                        <td colspan="3" class="ds-table-empty">No network activity recorded yet</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Revenue Trend (12 months)</h3></div>
            <div style="padding:14px 18px;">
                <canvas id="revChart" height="120"></canvas>
            </div>
        </div>

        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Quick Control</h3></div>
            <div class="qc-grid">
                <a href="users.php" class="qc-tile"><i class="fa fa-users"></i> User List</a>
                <a href="quick_renew.php" class="qc-tile"><i class="fa fa-bolt"></i> Quick Renew</a>
                <?php if (moduleEnabled('tr069')): ?>
                <a href="genieacs_devices.php" class="qc-tile"><i class="fa fa-microchip"></i> ACS Panel</a>
                <?php endif; ?>
                <a href="online.php" class="qc-tile"><i class="fa fa-wifi"></i> Live PPP</a>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
function updateMonitor() {
    $.getJSON('api_status.php', function(data) {
        // Database
        $('#db-status').html(data.database.status ? '<span class="status-dot dot-online"></span> Online' : '<span class="status-dot dot-offline"></span> Offline');
        $('#db-uptime').text(data.database.uptime);
        $('#db-version').text(data.database.version).attr('title', data.database.version_full || data.database.version);

        // Radius
        $('#rad-status').html(data.radius.status ? '<span class="status-dot dot-online"></span> Running' : '<span class="status-dot dot-offline"></span> Stopped');
        $('#rad-auth').text(data.radius.success_today + ' Success');
        $('#rad-fail').text(data.radius.failed_today + ' Failed');

        // ACS
        $('#acs-status').html(data.acs.status ? '<span class="status-dot dot-online"></span> Linked' : '<span class="status-dot dot-offline"></span> Error');
        $('#acs-tasks').text(data.acs.pending_tasks + ' Pending Tasks');

        // System
        /* cpu_load is a 1-minute load average, not a percentage — it used to be
           printed raw (0.14697265625) and fed straight into the bar width, so
           the bar was effectively invisible. Show the tidy figure and drive the
           bar from cpu_pct, which the API divides by core count. */
        var load = Number(data.system.cpu_load) || 0;
        var pct  = Number(data.system.cpu_pct);
        if (isNaN(pct)) pct = 0;

        $('#sys-cpu').text(load.toFixed(2))
                    .attr('title', pct + '% of ' + (data.system.cores || 1) + ' core(s)');

        setBar($('#cpu-bar'), pct);
        $('#sys-mem').text(data.system.mem_usage + '%');
        setBar($('#mem-bar'), Number(data.system.mem_usage) || 0);

        var up = (data.system.uptime || '').trim();
        $('#sys-uptime').text(up ? 'Up ' + up : 'Uptime unavailable');
    });
}

/* Bar colour comes from a class, not an inline hex, so it follows dark mode. */
function setBar($el, pct) {
    var v = Math.max(0, Math.min(100, pct));
    $el.css('width', v + '%');
    $el.toggleClass('warn', v > 60 && v <= 80);
    $el.toggleClass('danger', v > 80);
}

$(document).ready(function() {
    updateMonitor();
    setInterval(updateMonitor, 10000); // Update every 10 seconds
});

function checkAsterisk(){

    fetch("asterisk_status.php")
    .then(res => res.json())
    .then(data => {

        let box = document.getElementById("asteriskStatus");

        /* The row already has a "Status" label, so the pill carries only the
           state — "Status Connected" next to "Status" read as a stutter. */
        if(data.status === "up"){
            box.className = "status-box online";
            box.innerHTML = "Connected";
        } else {
            box.className = "status-box offline";
            box.innerHTML = "Down";
        }

    })
    .catch(err => {
        let box = document.getElementById("asteriskStatus");
        box.className = "status-box";
        box.innerHTML = "No response";
    });
}

// check every 5 seconds
checkAsterisk();
setInterval(checkAsterisk, 5000);


function esc(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
  });
}

function updateRouters() {
  fetch('api_multi.php')
  .then(r => r.json())
  .then(data => {

    const list = Array.isArray(data.routers) ? data.routers : [];
    const box  = document.getElementById("routers");

    /* Nothing configured is a normal state on a fresh install — say so instead
       of leaving "Loading routers" on screen forever. */
    if (!list.length) {
      box.innerHTML = '<p class="monitor-empty">No routers configured</p>';
      return;
    }

    let html = "";
    list.slice(0, 3).forEach(r => {
      const up   = r.status === "UP";
      const rx   = (Number(r.rx) / 1000000 || 0).toFixed(1);
      const tx   = (Number(r.tx) / 1000000 || 0).toFixed(1);
      html += `
        <div class="monitor-stat">
          <label><span class="status-dot ${up ? 'dot-online' : 'dot-offline'}"></span>${esc(r.name)}</label>
          <span title="down ${rx} Mbps / up ${tx} Mbps">&darr;${rx} &uarr;${tx}</span>
        </div>
      `;
    });

    if (list.length > 3) {
      html += `<p class="monitor-note">+${list.length - 3} more &middot; Mbps down / up</p>`;
    } else {
      html += `<p class="monitor-note">Mbps down / up</p>`;
    }

    box.innerHTML = html;
  })
  .catch(() => {
    document.getElementById("routers").innerHTML =
      '<p class="monitor-empty">Traffic source unavailable</p>';
  });
}

updateRouters();
setInterval(updateRouters, 5000);

</script>

<script>
(function(){
  var el = document.getElementById('revChart');
  if (!el || typeof Chart === 'undefined') return;
  var css = getComputedStyle(document.documentElement);
  var gridC = css.getPropertyValue('--border-color').trim() || '#e2e8f0';
  var textC = css.getPropertyValue('--text-muted').trim() || '#94a3b8';
  new Chart(el, {
    type: 'line',
    data: {
      labels: <?= json_encode($rev_labels ?? []) ?>,
      datasets: [{
        label: 'Revenue',
        data: <?= json_encode($rev_values ?? []) ?>,
        borderColor: '#2563eb',
        backgroundColor: 'rgba(37,99,235,.12)',
        fill: true,
        tension: 0.35,
        pointRadius: 3,
        pointBackgroundColor: '#2563eb'
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => 'Rs ' + c.parsed.y.toLocaleString() } } },
      scales: {
        x: { grid: { display: false }, ticks: { font: { size: 10 }, color: textC, maxRotation: 45 } },
        y: { beginAtZero: true, grid: { color: gridC }, ticks: { font: { size: 10 }, color: textC, callback: v => 'Rs ' + v.toLocaleString() } }
      }
    }
  });
})();
</script>
<?php include 'includes/footer.php'; ?>
