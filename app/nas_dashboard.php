<?php
include 'config.php';
include 'includes/auth.php';
requireView('nas');
$page_title = "NAS Dashboard";
include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';


?>

<div class="main" role="main">

<div class="nas-grid">

  <!-- Donut Chart -->
  <div class="nas-card">
    <h3>Online Subscriber Distribution</h3>
    <div class="chart-container">
      <canvas id="onlineSubscribersChart"></canvas>
      <div id="donut-center">
        <div id="center-label">NAS</div>
        <div id="center-value">0</div>
      </div>
    </div>
  </div>

  <!-- CPU Gauges -->
  <div class="nas-card">
    <h3>CPU Usage</h3>
    <div id="cpuUsageGauges" class="gauge-grid"></div>
  </div>

  <!-- Uptime -->
  <div class="nas-card">
    <h3>Up Time</h3>
    <canvas id="uptimeChart"></canvas>
  </div>

  <!-- Temperature -->
  <div class="nas-card">
    <h3>Temperature</h3>
    <canvas id="temperatureChart"></canvas>
  </div>

</div>
</div>

<script>
let onlineSubscribersChart, uptimeChart, temperatureChart;
let cpuGauges = {};

function initDashboard(data) {

    // DONUT CHART
    const ctx = document.getElementById('onlineSubscribersChart').getContext('2d');

    onlineSubscribersChart = new Chart(ctx, {
        type: 'doughnut',
        data: {
            labels: data.map(d => d.name),
            datasets: [{
                data: data.map(d => d.online_subscribers),
                backgroundColor: ['#3b82f6','#1d4ed8','#2563eb','#1e40af'],
                borderWidth: 2
            }]
        },
        options: {
            cutout: '70%',
            plugins: {
                legend: { display: false }
            }
        }
    });

    // Set center text (top NAS)
    updateCenter(data);

    // CPU GAUGES
    renderGauges(data);

    // UPTIME CHART
    uptimeChart = new Chart(document.getElementById('uptimeChart'), {
        type: 'bar',
        data: {
            labels: data.map(d => d.name),
            datasets: [{
                data: data.map(d => d.uptime),
                backgroundColor: '#1f5f8b'
            }]
        },
        options: {
            plugins: { legend: { display: false }},
            scales: { y: { beginAtZero: true }}
        }
    });

    // TEMPERATURE CHART
    temperatureChart = new Chart(document.getElementById('temperatureChart'), {
        type: 'bar',
        data: {
            labels: data.map(d => d.name),
            datasets: [{
                data: data.map(d => d.temperature),
                backgroundColor: '#1f5f8b'
            }]
        },
        options: {
            plugins: { legend: { display: false }},
            scales: { y: { beginAtZero: true }}
        }
    });
}

function renderGauges(data) {
    const container = document.getElementById('cpuUsageGauges');
    container.innerHTML = '';

    data.forEach(d => {
        const id = 'gauge-' + d.id;

        const div = document.createElement('div');
        div.innerHTML = `
            <div id="${id}" style="width:120px;height:100px;margin:auto;"></div>
            <div style="text-align:center;font-size:12px;margin-top:5px;">${d.name}</div>
        `;
        container.appendChild(div);

        cpuGauges[d.id] = new JustGage({
            id: id,
            value: d.cpu_usage,
            min: 0,
            max: 100,
            label: '%',
            pointer: true,
            gaugeWidthScale: 0.6,
            levelColors: ['#22c55e','#f59e0b','#ef4444']
        });
    });
}

function updateCenter(data) {
    let max = data.reduce((a,b)=> a.online_subscribers > b.online_subscribers ? a : b);
    document.getElementById('center-label').innerText = max.name;
    document.getElementById('center-value').innerText = max.online_subscribers;
}

function updateDashboard(data) {
    onlineSubscribersChart.data.datasets[0].data = data.map(d => d.online_subscribers);
    onlineSubscribersChart.update();

    uptimeChart.data.datasets[0].data = data.map(d => d.uptime);
    uptimeChart.update();

    temperatureChart.data.datasets[0].data = data.map(d => d.temperature);
    temperatureChart.update();

    data.forEach(d => {
        if(cpuGauges[d.id]) {
            cpuGauges[d.id].refresh(Math.min(100, d.cpu_usage));
        }
    });

    updateCenter(data);
}

function fetchNasData() {
    fetch('nas_status_api.php')
    .then(res => res.json())
    .then(data => {
        if(!onlineSubscribersChart) initDashboard(data);
        else updateDashboard(data);
    });
}

document.addEventListener('DOMContentLoaded', () => {
    fetchNasData();
    setInterval(fetchNasData, 10000);
});
</script>
