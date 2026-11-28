<?php
/*
 * user_graph.php — Usage Graph tab
 * Included inside user_view.php tab system.
 * $username is available from the parent scope.
 */
if (!isset($username)) {
    $username = $_GET['user'] ?? '';
}
if (!$username) { echo "<p>No user specified.</p>"; return; }

/* Quick stats for summary cards */
$u  = $conn->real_escape_string($username);

$stats_today = $conn->query("
    SELECT
        ROUND(COALESCE(SUM(acctoutputoctets),0)/1073741824, 3) AS dl_gb,
        ROUND(COALESCE(SUM(acctinputoctets), 0)/1073741824, 3) AS ul_gb
    FROM radacct
    WHERE username='$u' AND DATE(acctstarttime) = CURDATE()
")->fetch_assoc();

$stats_month = $conn->query("
    SELECT
        ROUND(COALESCE(SUM(acctoutputoctets),0)/1073741824, 3) AS dl_gb,
        ROUND(COALESCE(SUM(acctinputoctets), 0)/1073741824, 3) AS ul_gb
    FROM radacct
    WHERE username='$u'
      AND MONTH(acctstarttime)=MONTH(NOW())
      AND YEAR(acctstarttime)=YEAR(NOW())
")->fetch_assoc();

$stats_total = $conn->query("
    SELECT
        ROUND(COALESCE(SUM(acctoutputoctets),0)/1073741824, 3) AS dl_gb,
        ROUND(COALESCE(SUM(acctinputoctets), 0)/1073741824, 3) AS ul_gb,
        COUNT(*) AS sessions
    FROM radacct WHERE username='$u'
")->fetch_assoc();

$first_seen = $conn->query("
    SELECT MIN(acctstarttime) AS first FROM radacct WHERE username='$u'
")->fetch_assoc()['first'] ?? null;
?>

<style>
.ug-wrap { font-family: var(--font-sans, 'Inter', sans-serif); }

/* Summary cards */
.ug-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}

.ug-card {
    background: var(--bg-card, #fff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 12px;
    padding: 14px 16px;
    display: flex;
    align-items: center;
    gap: 12px;
}

.ug-card-icon {
    width: 40px; height: 40px;
    border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: 16px; flex-shrink: 0;
}

.ug-card-label {
    font-size: 10.5px; font-weight: 700;
    text-transform: uppercase; letter-spacing: 0.5px;
    color: var(--text-muted, #94a3b8);
    margin-bottom: 4px;
}

.ug-card-value {
    font-size: 18px; font-weight: 700;
    color: var(--text-primary, #1e293b);
    line-height: 1.1;
}

.ug-card-sub {
    font-size: 11px;
    color: var(--text-muted, #94a3b8);
    margin-top: 2px;
}

/* Controls bar */
.ug-controls {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 16px;
    padding: 12px 16px;
    background: var(--bg-card, #fff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 12px;
}

.ug-range-btn {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 7px 14px;
    border-radius: 8px;
    border: 1.5px solid var(--border-color, #e2e8f0);
    background: transparent;
    color: var(--text-secondary, #64748b);
    font-size: 12.5px; font-weight: 600;
    cursor: pointer;
    transition: all 0.18s;
    font-family: inherit;
}

.ug-range-btn:hover {
    background: #f0f7ff;
    color: #2563eb;
    border-color: #bfdbfe;
}

.ug-range-btn.active {
    background: #2563eb;
    color: #fff;
    border-color: #2563eb;
}

.ug-day-select {
    padding: 7px 10px;
    border-radius: 8px;
    border: 1.5px solid var(--border-color, #e2e8f0);
    background: var(--bg-input, #f8fafc);
    color: var(--text-primary, #1e293b);
    font-size: 12.5px;
    font-family: inherit;
    cursor: pointer;
    outline: none;
}

.ug-day-select:focus {
    border-color: #3b82f6;
    box-shadow: 0 0 0 3px rgba(59,130,246,0.13);
}

/* Chart card */
.ug-chart-card {
    background: var(--bg-card, #fff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 14px;
    overflow: hidden;
    margin-bottom: 16px;
}

.ug-chart-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 18px;
    border-bottom: 1px solid var(--border-color, #e2e8f0);
}

.ug-chart-title {
    font-size: 14px; font-weight: 700;
    color: var(--text-primary, #1e293b);
    display: flex; align-items: center; gap: 8px;
}

.ug-chart-legend {
    display: flex; gap: 14px; align-items: center;
    font-size: 11.5px; color: var(--text-secondary, #64748b);
}

.ug-legend-dot {
    width: 10px; height: 10px;
    border-radius: 50%;
    display: inline-block;
    margin-right: 4px;
}

.ug-chart-body {
    padding: 16px 18px;
    position: relative;
    min-height: 320px;
}

/* Loading / empty states */
.ug-state {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 60px 20px;
    color: var(--text-muted, #94a3b8);
    font-size: 13px;
    gap: 10px;
}

.ug-state i { font-size: 36px; color: #cbd5e1; }

/* Data table below chart */
.ug-data-table {
    width: 100%; border-collapse: collapse; font-size: 12.5px;
}
.ug-data-table th {
    padding: 9px 13px; text-align: left;
    background-color:transparent;background-image:var(--ds-grad-table-head); color:var(--ds-brand-active);
    font-size: 11px; font-weight: 700;
    text-transform: uppercase; letter-spacing: 0.4px;
}
.ug-data-table td {
    padding: 9px 13px;
    border-bottom: 1px solid var(--border-table, #f1f5f9);
    color: var(--text-table, #1e293b);
    background: var(--bg-table-row, #fff);
}
.ug-data-table tr:last-child td { border-bottom: none; }
.ug-data-table tr:hover td { background: var(--bg-table-row-hover, #f0f7ff); }
</style>

<div class="ug-wrap">

<!-- Summary cards -->
<div class="ug-cards">
    <div class="ug-card">
        <div class="ug-card-icon" style="background:#dbeafe;color:#1d4ed8;">
            <i class="fa fa-arrow-down"></i>
        </div>
        <div>
            <div class="ug-card-label">Today Download</div>
            <div class="ug-card-value"><?= number_format($stats_today['dl_gb'] ?? 0, 2) ?> GB</div>
            <div class="ug-card-sub">Upload: <?= number_format($stats_today['ul_gb'] ?? 0, 2) ?> GB</div>
        </div>
    </div>
    <div class="ug-card">
        <div class="ug-card-icon" style="background:#dcfce7;color:#16a34a;">
            <i class="fa fa-calendar"></i>
        </div>
        <div>
            <div class="ug-card-label">This Month DL</div>
            <div class="ug-card-value"><?= number_format($stats_month['dl_gb'] ?? 0, 2) ?> GB</div>
            <div class="ug-card-sub">Upload: <?= number_format($stats_month['ul_gb'] ?? 0, 2) ?> GB</div>
        </div>
    </div>
    <div class="ug-card">
        <div class="ug-card-icon" style="background:#ede9fe;color:#6d28d9;">
            <i class="fa fa-database"></i>
        </div>
        <div>
            <div class="ug-card-label">All Time Total</div>
            <div class="ug-card-value"><?= number_format(($stats_total['dl_gb'] ?? 0) + ($stats_total['ul_gb'] ?? 0), 2) ?> GB</div>
            <div class="ug-card-sub"><?= $stats_total['sessions'] ?? 0 ?> sessions</div>
        </div>
    </div>
    <div class="ug-card">
        <div class="ug-card-icon" style="background:#ffedd5;color:#c2410c;">
            <i class="fa fa-clock-rotate-left"></i>
        </div>
        <div>
            <div class="ug-card-label">First Session</div>
            <div class="ug-card-value" style="font-size:14px;">
                <?= $first_seen ? date('d M Y', strtotime($first_seen)) : 'No data' ?>
            </div>
            <div class="ug-card-sub"><?= $first_seen ? date('H:i', strtotime($first_seen)) : '—' ?></div>
        </div>
    </div>
</div>

<!-- Controls -->
<div class="ug-controls">
    <span style="font-size:12px;font-weight:600;color:var(--text-muted);margin-right:4px;">
        <i class="fa fa-chart-bar" style="margin-right:4px;"></i> View:
    </span>
    <button class="ug-range-btn active" data-range="daily" onclick="loadChart('daily',this)">
        <i class="fa fa-calendar-day"></i> Daily
    </button>
    <button class="ug-range-btn" data-range="weekly" onclick="loadChart('weekly',this)">
        <i class="fa fa-calendar-week"></i> Weekly
    </button>
    <button class="ug-range-btn" data-range="monthly" onclick="loadChart('monthly',this)">
        <i class="fa fa-calendar"></i> Monthly
    </button>
    <button class="ug-range-btn" data-range="yearly" onclick="loadChart('yearly',this)">
        <i class="fa fa-calendar-alt"></i> Yearly
    </button>

    <!-- Days selector (daily only) -->
    <div id="daysWrap" style="display:flex;align-items:center;gap:6px;margin-left:6px;">
        <label style="font-size:12px;color:var(--text-muted);font-weight:500;">Last:</label>
        <select id="daysSelect" class="ug-day-select" onchange="loadChart('daily', document.querySelector('.ug-range-btn.active'))">
            <option value="7">7 days</option>
            <option value="14">14 days</option>
            <option value="30" selected>30 days</option>
            <option value="60">60 days</option>
            <option value="90">90 days</option>
            <option value="180">180 days</option>
            <option value="365">1 year</option>
        </select>
    </div>

    <!-- Chart type toggle -->
    <div style="margin-left:auto;display:flex;gap:6px;">
        <button class="ug-range-btn active" id="typeBar" onclick="setChartType('bar',this)" style="padding:5px 10px;font-size:11px;">
            <i class="fa fa-chart-bar"></i> Bar
        </button>
        <button class="ug-range-btn" id="typeLine" onclick="setChartType('line',this)" style="padding:5px 10px;font-size:11px;">
            <i class="fa fa-chart-line"></i> Line
        </button>
    </div>
</div>

<!-- Chart -->
<div class="ug-chart-card">
    <div class="ug-chart-head">
        <div class="ug-chart-title">
            <i class="fa fa-chart-bar" style="color:#3b82f6;"></i>
            <span id="chartTitle">Daily Usage</span>
        </div>
        <div class="ug-chart-legend">
            <span><span class="ug-legend-dot" style="background:#3b82f6;"></span>Download</span>
            <span><span class="ug-legend-dot" style="background:#10b981;"></span>Upload</span>
            <span><span class="ug-legend-dot" style="background:#f59e0b;"></span>Total</span>
        </div>
    </div>
    <div class="ug-chart-body">
        <div id="ugLoading" class="ug-state">
            <i class="fa fa-spinner fa-spin"></i>
            Loading usage data…
        </div>
        <div id="ugEmpty" class="ug-state" style="display:none;">
            <i class="fa fa-chart-area"></i>
            <strong>No session data found</strong>
            <span style="font-size:12px;">This user has no recorded sessions in the selected period.</span>
        </div>
        <canvas id="usageChart" style="display:none;max-height:360px;"></canvas>
    </div>
</div>

<!-- Data table -->
<div class="ug-chart-card" id="dataTableWrap" style="display:none;">
    <div class="ug-chart-head">
        <div class="ug-chart-title">
            <i class="fa fa-table" style="color:#8b5cf6;"></i>
            <span id="tableTitle">Data Table</span>
        </div>
        <span id="tableRowCount" style="font-size:12px;color:var(--text-muted);"></span>
    </div>
    <div style="overflow-x:auto;">
    <table class="ug-data-table" id="dataTable">
        <thead>
            <tr>
                <th>#</th>
                <th><i class="fa fa-calendar" style="margin-right:4px;"></i>Period</th>
                <th><i class="fa fa-arrow-down" style="margin-right:4px;color:#86efac;"></i>Download (MB)</th>
                <th><i class="fa fa-arrow-up" style="margin-right:4px;color:#c4b5fd;"></i>Upload (MB)</th>
                <th><i class="fa fa-database" style="margin-right:4px;"></i>Total (MB)</th>
                <th><i class="fa fa-chart-pie" style="margin-right:4px;"></i>Total (GB)</th>
            </tr>
        </thead>
        <tbody id="dataTableBody"></tbody>
    </table>
    </div>
</div>

</div><!-- /ug-wrap -->

<script>
(function () {
    /* ── Config ── */
    const USERNAME = <?= json_encode($username) ?>;
    const BASE_URL = '/isp-system/user_graph_data.php';

    let chartInstance = null;
    let currentType   = 'bar';
    let currentRange  = 'daily';
    let currentData   = null;

    /* ── Colour scheme ── */
    const COLORS = {
        dl:    { border: '#3b82f6', bg: 'rgba(59,130,246,0.15)' },
        ul:    { border: '#10b981', bg: 'rgba(16,185,129,0.15)' },
        total: { border: '#f59e0b', bg: 'rgba(245,158,11,0.12)' },
    };

    /* ── Title map ── */
    const TITLES = {
        daily:   'Daily Usage',
        weekly:  'Weekly Usage',
        monthly: 'Monthly Usage',
        yearly:  'Yearly Usage',
    };

    /* ── Load chart ── */
    window.loadChart = function (range, btn) {
        currentRange = range;

        /* Update active button */
        document.querySelectorAll('.ug-range-btn[data-range]').forEach(function(b) {
            b.classList.remove('active');
        });
        if (btn) btn.classList.add('active');

        /* Show/hide days selector */
        document.getElementById('daysWrap').style.display =
            (range === 'daily') ? 'flex' : 'none';

        /* Show loading */
        document.getElementById('ugLoading').style.display = 'flex';
        document.getElementById('ugEmpty').style.display   = 'none';
        document.getElementById('usageChart').style.display = 'none';
        document.getElementById('dataTableWrap').style.display = 'none';

        /* Build URL */
        var days   = document.getElementById('daysSelect').value || 30;
        var url    = BASE_URL + '?user=' + encodeURIComponent(USERNAME)
                   + '&range=' + encodeURIComponent(range)
                   + '&days='  + encodeURIComponent(days);

        fetch(url)
            .then(function (r) { return r.json(); })
            .then(function (data) {
                document.getElementById('ugLoading').style.display = 'none';

                if (!data.labels || data.labels.length === 0) {
                    document.getElementById('ugEmpty').style.display = 'flex';
                    return;
                }

                currentData = data;
                renderChart(data);
                renderTable(data);

                /* Update title */
                document.getElementById('chartTitle').textContent = TITLES[range] || range;
                document.getElementById('tableTitle').textContent = TITLES[range] + ' — Data Table';
                document.getElementById('tableRowCount').textContent = data.labels.length + ' records';
            })
            .catch(function (err) {
                document.getElementById('ugLoading').style.display = 'none';
                document.getElementById('ugEmpty').style.display   = 'flex';
                document.getElementById('ugEmpty').innerHTML =
                    '<i class="fa fa-circle-exclamation" style="font-size:36px;color:#ef4444;"></i>' +
                    '<strong>Error loading data</strong>' +
                    '<span style="font-size:12px;color:#ef4444;">' + err.message + '</span>';
                console.error('Graph fetch error:', err);
            });
    };

    /* ── Render chart ── */
    function renderChart(data) {
        var canvas = document.getElementById('usageChart');
        canvas.style.display = 'block';

        if (chartInstance) {
            chartInstance.destroy();
            chartInstance = null;
        }

        var ctx = canvas.getContext('2d');

        var datasets = [
            {
                label:           'Download (MB)',
                data:            data.download,
                borderColor:     COLORS.dl.border,
                backgroundColor: currentType === 'bar' ? COLORS.dl.bg : COLORS.dl.bg,
                borderWidth:     currentType === 'bar' ? 0 : 2,
                fill:            currentType === 'line',
                tension:         0.35,
                borderRadius:    currentType === 'bar' ? 4 : 0,
                order:           3,
            },
            {
                label:           'Upload (MB)',
                data:            data.upload,
                borderColor:     COLORS.ul.border,
                backgroundColor: COLORS.ul.bg,
                borderWidth:     currentType === 'bar' ? 0 : 2,
                fill:            currentType === 'line',
                tension:         0.35,
                borderRadius:    currentType === 'bar' ? 4 : 0,
                order:           2,
            },
            {
                label:           'Total (MB)',
                data:            data.total,
                borderColor:     COLORS.total.border,
                backgroundColor: COLORS.total.bg,
                borderWidth:     2,
                fill:            false,
                tension:         0.35,
                borderDash:      currentType === 'bar' ? [4, 3] : [],
                type:            'line',       /* always line even in bar chart */
                order:           1,
                pointRadius:     data.labels.length > 60 ? 0 : 3,
                pointHoverRadius: 5,
            }
        ];

        chartInstance = new Chart(ctx, {
            type: currentType,
            data: {
                labels:   data.labels,
                datasets: datasets,
            },
            options: {
                responsive:          true,
                maintainAspectRatio: true,
                interaction: {
                    mode:      'index',
                    intersect: false,
                },
                plugins: {
                    legend: {
                        display:  true,
                        position: 'top',
                        labels: {
                            boxWidth:  10,
                            boxHeight: 10,
                            padding:   16,
                            font:      { size: 12 },
                            color:     getComputedStyle(document.documentElement)
                                           .getPropertyValue('--text-secondary') || '#64748b',
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label: function (ctx) {
                                var val = ctx.parsed.y;
                                if (val >= 1024) return ctx.dataset.label.split(' (')[0] + ': ' + (val / 1024).toFixed(2) + ' GB';
                                return ctx.dataset.label.split(' (')[0] + ': ' + val.toFixed(1) + ' MB';
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid:  { display: false },
                        ticks: {
                            maxRotation: data.labels.length > 20 ? 45 : 0,
                            font: { size: 11 },
                            color: '#94a3b8',
                            maxTicksLimit: 20,
                        }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: 'rgba(100,116,139,0.1)' },
                        ticks: {
                            font: { size: 11 },
                            color: '#94a3b8',
                            callback: function (val) {
                                if (val >= 1024) return (val / 1024).toFixed(1) + ' GB';
                                return val + ' MB';
                            }
                        }
                    }
                }
            }
        });
    }

    /* ── Render table ── */
    function renderTable(data) {
        var tbody = document.getElementById('dataTableBody');
        tbody.innerHTML = '';

        var totalDL = 0, totalUL = 0;

        data.labels.forEach(function (label, i) {
            var dl    = data.download[i] || 0;
            var ul    = data.upload[i]   || 0;
            var tot   = data.total[i]    || 0;
            totalDL  += dl;
            totalUL  += ul;

            var tr = document.createElement('tr');
            tr.innerHTML = ''
                + '<td style="color:var(--text-muted);font-size:11px;font-weight:700;">' + (i + 1) + '</td>'
                + '<td style="font-weight:600;">' + label + '</td>'
                + '<td style="color:#2563eb;font-weight:600;">'   + fmtMB(dl)  + '</td>'
                + '<td style="color:#7c3aed;font-weight:600;">'   + fmtMB(ul)  + '</td>'
                + '<td style="font-weight:600;">'                 + fmtMB(tot) + '</td>'
                + '<td style="color:#16a34a;font-weight:700;">'   + (tot / 1024).toFixed(3) + ' GB</td>';
            tbody.appendChild(tr);
        });

        /* Totals row — all colour comes from `.is-total` in ds/skin.css, so the
           summary matches the tfoot treatment on every other page. */
        var totRow = document.createElement('tr');
        totRow.className = 'is-total';
        totRow.innerHTML = ''
            + '<td colspan="2" style="padding:10px 13px;font-size:12px;">Total</td>'
            + '<td style="padding:10px 13px;">' + fmtMB(totalDL) + '</td>'
            + '<td style="padding:10px 13px;">' + fmtMB(totalUL) + '</td>'
            + '<td style="padding:10px 13px;">' + fmtMB(totalDL + totalUL) + '</td>'
            + '<td style="padding:10px 13px;">' + ((totalDL + totalUL) / 1024).toFixed(3) + ' GB</td>';
        tbody.appendChild(totRow);

        document.getElementById('dataTableWrap').style.display = 'block';
    }

    function fmtMB(mb) {
        if (mb >= 1024) return (mb / 1024).toFixed(2) + ' GB';
        return mb.toFixed(1) + ' MB';
    }

    /* ── Chart type switch ── */
    window.setChartType = function (type, btn) {
        currentType = type;
        document.getElementById('typeBar').classList.toggle('active', type === 'bar');
        document.getElementById('typeLine').classList.toggle('active', type === 'line');
        if (currentData) renderChart(currentData);
    };

    /* ── Initial load ── */
    loadChart('daily', document.querySelector('.ug-range-btn[data-range="daily"]'));

})();
</script>
