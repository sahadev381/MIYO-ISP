console.log('Live chart JS loaded');

const canvas = document.getElementById('liveChart');

if (!canvas) {
    console.error('Canvas not found');
    throw new Error('Canvas missing');
}

const ctx = canvas.getContext('2d');

/* Chart */
const chart = new Chart(ctx, {
    type: 'line',
    data: {
        labels: [],
        datasets: [
            { label: 'Download Mbps', data: [], borderColor: '#3498db', fill: false },
            { label: 'Upload Mbps', data: [], borderColor: '#f39c12', fill: false }
        ]
    },
    options: {
        animation: false,
        responsive: true,
        scales: {
            y: { beginAtZero: true }
        }
    }
});

/* Previous values */
let lastIn = 0;
let lastOut = 0;
let lastTime = 0;

/* Reset per page load (VERY IMPORTANT) */
function resetGraph() {
    lastIn = 0;
    lastOut = 0;
    lastTime = 0;
    chart.data.labels = [];
    chart.data.datasets[0].data = [];
    chart.data.datasets[1].data = [];
}

resetGraph();

/* Fetch live data */
function fetchLive() {

    fetch('user_live_graph_data.php?user=' + encodeURIComponent(username))
        .then(res => res.json())
        .then(d => {

            if (d.offline || !d.time) return;

            /* first run init */
            if (lastTime === 0) {
                lastIn = d.in;
                lastOut = d.out;
                lastTime = d.time;
                return;
            }

            let dt = d.time - lastTime;
            if (dt <= 0) return;

            /* speed calculation (Mbps) */
            let down = ((d.out - lastOut) * 8) / dt / 1024 / 1024;
            let up   = ((d.in - lastIn) * 8) / dt / 1024 / 1024;

            /* avoid negative spikes */
            down = Math.max(0, down);
            up   = Math.max(0, up);

            /* optional cap */
            down = Math.min(down, PLAN_SPEED);
            up   = Math.min(up, PLAN_SPEED);

            /* push to chart */
            chart.data.labels.push(new Date().toLocaleTimeString());
            chart.data.datasets[0].data.push(down.toFixed(2));
            chart.data.datasets[1].data.push(up.toFixed(2));

            /* keep last 20 points */
            if (chart.data.labels.length > 20) {
                chart.data.labels.shift();
                chart.data.datasets[0].data.shift();
                chart.data.datasets[1].data.shift();
            }

            chart.update();

            /* update memory */
            lastIn = d.in;
            lastOut = d.out;
            lastTime = d.time;
        })
        .catch(err => console.error('Fetch error:', err));
}

/* start */
fetchLive();
setInterval(fetchLive, 3000);
