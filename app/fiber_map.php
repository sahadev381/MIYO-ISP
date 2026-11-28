<?php
include 'config.php';
include 'includes/auth.php';
requireView('map');
$page_title = "Fiber Map";

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';

?>

<html>
<head>
<title>ISP Fiber Map</title>

<link rel="stylesheet" href="https://unpkg.com/leaflet/dist/leaflet.css"/>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.css"/>

<script src="https://unpkg.com/leaflet/dist/leaflet.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.js"></script>

<style>
#map { height:100vh; }
</style>

</head>
<body>
<div class="main" role="main">
<h2>Fiber Map</h2>
<div id="map"></div>

<script>

// Initialize map
var map = L.map('map').setView([27.7172, 85.3240], 13);

// Satellite base map (Esri)
L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
    attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics',
    maxZoom: 19
}).addTo(map);

// Layers
var fiberLayer = new L.FeatureGroup().addTo(map);
var markerLayer = new L.LayerGroup().addTo(map);

// Draw control
var drawControl = new L.Control.Draw({
    edit: { featureGroup: fiberLayer },
    draw: { polyline: true, polygon: false, rectangle: false, circle: false, marker: false }
});
map.addControl(drawControl);

// Store fiber lines for easy refresh
var fiberLines = [];

// Load all network nodes and links
function loadNetwork(){
    markerLayer.clearLayers();
    fiberLayer.clearLayers();
    fiberLines.forEach(line => map.removeLayer(line));
    fiberLines = [];

    // --- Load OLTs ---
    fetch('http://127.0.0.1:8000/olts')
    .then(r => r.json())
    .then(data => {
        data.forEach(o => {
            if(o.latitude && o.longitude){
                L.circleMarker([o.latitude,o.longitude],{
                    radius:8, color:'blue', fillColor:'blue', fillOpacity:0.8
                }).bindPopup(`<b>OLT:</b> ${o.name}<br>IP: ${o.ip}<br>Status: ${o.status||'online'}`)
                  .addTo(markerLayer);
            }
        });
    });

    // --- Load Switches ---
    fetch('http://127.0.0.1:8000/switches')
    .then(r => r.json())
    .then(data => {
        data.forEach(sw => {
            if(sw.latitude && sw.longitude){
                L.circleMarker([sw.latitude, sw.longitude],{
                    radius:6, color:'orange', fillColor:'orange', fillOpacity:0.8
                }).bindPopup(`<b>Switch:</b> ${sw.name}<br>Status: ${sw.status||'online'}`)
                  .addTo(markerLayer);
            }
        });
    });

    // --- Load Customers ---
    fetch('http://127.0.0.1:8000/customers')
    .then(r => r.json())
    .then(data => {
        data.forEach(c => {
            if(c.latitude && c.longitude){
                L.circleMarker([c.latitude, c.longitude],{
                    radius:5, color:'green', fillColor:'green', fillOpacity:0.8
                }).bindPopup(`<b>Customer:</b> ${c.name}<br>Status: ${c.status||'online'}`)
                  .addTo(markerLayer);
            }
        });
    });

    // --- Load Splitters ---
    fetch('http://127.0.0.1:8000/splitters')
    .then(r => r.json())
    .then(data => {
        data.forEach(s => {
            if(s.latitude && s.longitude){
                let color = s.status === "online" ? "purple" : "gray";
                L.circleMarker([s.latitude, s.longitude],{
                    radius:6, color:color, fillColor:color, fillOpacity:0.8
                }).bindPopup(`<b>Splitter:</b> ${s.name}<br>Status: ${s.status||'online'}`)
                  .addTo(markerLayer);
            }
        });
    });

    // --- Load Fiber Links ---
    fetch('http://127.0.0.1:8000/fiber_links')
    .then(r => r.json())
    .then(data => {
        data.forEach(f => {
            if(f.coordinates){
                let coords = JSON.parse(f.coordinates);
                let color = (f.status==="active" || f.status==="online") ? "green" : "red";
                let poly = L.polyline(coords, {color: color, weight:3})
                    .bindPopup(`<b>Fiber Link:</b> ${f.source_type} ${f.source_id} ? ${f.dest_type} ${f.dest_id}<br>Status: ${f.status}`);
                poly.addTo(fiberLayer);
                fiberLines.push(poly);
            }
        });
    });
}

function createDeviceMarker(device){
    let marker = L.circleMarker([device.latitude, device.longitude],{
        radius: 8,
        color: device.type==='OLT'?'blue':'orange',
        fillColor: device.type==='OLT'?'blue':'orange',
        fillOpacity: 0.8
    }).addTo(markerLayer);

    fetch(`http://127.0.0.1:8000/device_ports/${device.type}/${device.id}`)
    .then(r=>r.json())
    .then(ports=>{
        let portHtml = ports.map(p => `<b>${p.port}</b>: ${p.status}`).join("<br>");
        marker.bindPopup(`<b>${device.type}:</b> ${device.name}<br>${portHtml}`);
    });
}

// Initial load
loadNetwork();

// Auto-refresh every 30 seconds
setInterval(loadNetwork, 30000);

// Save new fiber line
map.on('draw:created', function(e){
    var layer = e.layer;
    fiberLayer.addLayer(layer);

    var coords = layer.getLatLngs().map(p => [p.lat, p.lng]);

    fetch('http://127.0.0.1:8000/fiber_links', {
        method:'POST',
        headers:{'Content-Type':'application/json'},
        body: JSON.stringify({
                source_type: startDevice.type,
            source_id: startDevice.id,
            source_port: "Auto",
            dest_type: endDevice.type,
            dest_id: endDevice.id,
            dest_port: "Auto",
            coordinates: coords.map(p=>[p.lat,p.lng]),
            status: "active"
        })
    })
    .then(res=>res.json())
    .then(d=>console.log("Saved:",d))
    .catch(err=>console.error("Error:",err));
});

</script>
</body>
</html>
</div>
