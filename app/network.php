<?php
include 'config.php';
include 'includes/auth.php';
requireView('map');
$page_title = "Fiber Network Map";
include "includes/header.php";
include "includes/topbar.php";
include "includes/sidebar.php";

?>
<title>ISP Network Map & Topology</title>

<!-- Main Content -->
<div class="main" role="main">
    <h2 style="margin:25px 0 15px;">Fiber Network Map</h2>
    <div id="fiberMap" style="height:600px;"></div>

    <h2 style="margin:25px 0 15px;">Network Topology</h2>
    <div id="topology" style="height:500px;"></div>
</div>
</div>

<script>
// Fiber Map
var map = L.map('fiberMap').setView([7.8731,80.7718],7);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19}).addTo(map);
var featureGroup = new L.FeatureGroup();
map.addLayer(featureGroup);
var drawControl = new L.Control.Draw({edit:{featureGroup}, draw:{polygon:false, rectangle:false, circle:false, marker:true, polyline:true}});
map.addControl(drawControl);

// Load network data
fetch('api/get_network.php')
.then(res=>res.json())
.then(data=>{
    data.olts.forEach(o=>L.marker([o.latitude,o.longitude],{icon:L.icon({iconUrl:'icons/olt.png',iconSize:[30,30]})})
        .bindPopup("OLT: "+o.name+"<br>IP: "+o.ip).addTo(map));
    data.splitters.forEach(s=>L.marker([s.latitude,s.longitude],{icon:L.icon({iconUrl:'icons/splitter.png',iconSize:[25,25]})})
        .bindPopup("Splitter: "+s.name).addTo(map));
    data.customers.forEach(c=>L.marker([c.latitude,c.longitude],{icon:L.icon({iconUrl:'icons/customer.png',iconSize:[20,20]})})
        .bindPopup("Customer: "+c.name+"<br>"+c.phone).addTo(map));
    data.fibers.forEach(f=>L.polyline(JSON.parse(f.coordinates),{color:'red',weight:3}).addTo(map));
});

// Draw new fiber
map.on(L.Draw.Event.CREATED, e=>{
    var layer = e.layer; featureGroup.addLayer(layer);
    var geoJson = layer.toGeoJSON();
    var name = prompt("Enter Fiber Name:");
    fetch('api/save_fiber.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({name:name,coordinates:geoJson.geometry.coordinates})})
    .then(res=>res.json()).then(r=>alert("Saved!"));
});

// Network Topology
fetch('api/get_network.php')
.then(res=>res.json())
.then(data=>{
    const treeData = data.olts.map(o=>({name:o.name, children: data.splitters.filter(s=>s.olt_id==o.id).map(s=>({name:s.name, children:data.customers.filter(c=>c.splitter_id==s.id).map(c=>({name:c.name}))}))}));
    const width=800, height=500;
    const svg=d3.select("#topology").append("svg").attr("width",width).attr("height",height);
    const root=d3.hierarchy({children:treeData});
    const treeLayout=d3.tree().size([width-40,height-40]); treeLayout(root);
    svg.selectAll('lines').data(root.links()).enter().append('line').attr('x1',d=>d.source.x).attr('y1',d=>d.source.y).attr('x2',d=>d.target.x).attr('y2',d=>d.target.y).attr('stroke','black');
    svg.selectAll('nodes').data(root.descendants()).enter().append('circle').attr('cx',d=>d.x).attr('cy',d=>d.y).attr('r',10).attr('fill','steelblue');
    svg.selectAll('labels').data(root.descendants()).enter().append('text').attr('x',d=>d.x+12).attr('y',d=>d.y+4).text(d=>d.data.name);
});
</script>
<?php include "includes/footer.php";?>
