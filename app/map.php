<?php
include 'config.php';
include 'includes/auth.php';
requireView('map');

$page_title = "Interactive FTTH Infrastructure Map";
$active = "map";

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<!-- Leaflet & Draw -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.css" />

<style>
    #map-wrapper { position:relative; height:calc(100vh - 80px); width:100%; }
    #map { height:100%; width:100%; }
    
    .map-toolbar { position:absolute; top:80px; left:10px; z-index:1000; background:var(--ds-surface); padding:10px; border-radius:12px; box-shadow:0 4px 20px rgba(0,0,0,0.15); width:150px; }
    .tool-btn { display:flex; align-items:center; gap:5px; width:100%; padding:10px; margin-bottom:8px; border:1px solid var(--ds-line); border-radius:8px; background:var(--ds-surface-2); cursor:pointer; transition:all 0.2s; font-size:13px; font-weight:600; text-align:left; color:var(--ds-ink-2); }
    .tool-btn:hover { background:var(--ds-brand-soft); border-color:var(--ds-accent); }
    .tool-btn.active { background:var(--ds-accent) !important; color:var(--ds-ink-inverse) !important; border-color:var(--ds-brand); }
    
    .ftth-modal { display:none; position:fixed; z-index:2000; left:0; top:0; width:100%; height:100%; background:rgba(0,0,0,0.5); backdrop-filter:blur(3px); }
    .ftth-modal-content { background:var(--ds-surface); margin:2% auto; padding:25px; border-radius:15px; width:95%; max-width:900px; box-shadow:0 20px 40px rgba(0,0,0,0.2); max-height:90vh; overflow-y:auto; }
    .modal-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; position:sticky; top:-25px; background:var(--ds-surface); z-index:10; padding:10px 0; border-bottom:1px solid var(--ds-line-soft); }
    
    .modal-body label { display:block; margin-bottom:8px; font-weight:600; font-size:12px; color:var(--ds-ink-2); }
    .modal-body select, .modal-body input, .modal-body textarea { width:100%; padding:8px; border:1px solid var(--ds-line); border-radius:6px; margin-bottom:10px; font-size:12px; }
    
    .splicing-table { width:100%; border-collapse:collapse; font-size:11px; }
    .splicing-table th { background:var(--ds-surface-2); padding:8px; border:1px solid var(--ds-line); text-align:left; }
    .splicing-table td { padding:5px; border:1px solid var(--ds-line); vertical-align:middle; }
    
    /* Dynamic Color Dropdown Styling */
    .color-select { font-weight:bold; border:2px solid transparent !important; transition:all 0.2s; }
    .color-select option { background:white; color:black; }

    .popup-actions { display:flex; flex-direction:column; gap:5px; margin-top:10px; border-top:1px solid var(--ds-line-soft); padding-top:10px; }
    .btn-action-sm { padding:6px; border-radius:6px; border:1px solid var(--ds-line); cursor:pointer; font-size:12px; font-weight:600; display:flex; align-items:center; justify-content:center; gap:5px; width:100%; text-decoration:none; }
</style>
<div class="main" role="main">

<div id="map-wrapper">
    <div id="map"></div>
    <div class="map-toolbar">
        <h4 style="margin:0 0 15px 0; font-size: 14px; color:var(--ds-ink);">Infrastructure Editor</h4>
        <button class="tool-btn" data-type="OLT" onclick="setMode('add_node', this)"><i class="fa fa-server" style="color:var(--ds-danger);"></i> OLT Node</button>
        <button class="tool-btn" data-type="POLE" onclick="setMode('add_node', this)"><i class="fa fa-broadcast-tower" style="color:var(--ds-ink-3);"></i> Pole</button>
        <button class="tool-btn" data-type="MASTER_BOX" onclick="setMode('add_node', this)"><i class="fa fa-box" style="color:var(--ds-warning);"></i> Master Box</button>
        <button class="tool-btn" data-type="DB_BOX" onclick="setMode('add_node', this)"><i class="fa fa-boxes" style="color:var(--ds-accent);"></i> DB Box</button>
        <button class="tool-btn" data-type="ENCLOSURE" onclick="setMode('add_node', this)"><i class="fa fa-shield-halved" style="color:var(--ds-violet);"></i> Enclosure</button>
        <button class="tool-btn" data-type="JOINT" onclick="setMode('add_node', this)"><i class="fa fa-link" style="color:var(--ds-success);"></i> Joint / Tiffin</button>
        <hr style="border:0; border-top:1px solid var(--ds-line-soft); margin:10px 0;">
        <button class="tool-btn" id="fiberBtn" onclick="toggleFiberDrawing()"><i class="fa fa-pen-nib"></i> Trace Fiber</button>
        <button class="tool-btn" onclick="refreshData()" style="background:var(--ds-ink-inverse);"><i class="fa fa-sync"></i> Refresh</button>
    </div>
</div>

<div id="nodeModal" class="ftth-modal">
    <div class="ftth-modal-content">
        <div class="modal-header"><h3 id="modalTitle">Asset Manager</h3><span onclick="closeModal('nodeModal')" style="font-size:24px; cursor:pointer;">&times;</span></div>
        <div class="modal-body">
            <input type="hidden" id="nodeId"><input type="hidden" id="nodeLat"><input type="hidden" id="nodeLng"><input type="hidden" id="nodeType">
            
            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:15px;">
                <div><label>Asset Name / ID</label><input type="text" id="nodeName"></div>
                <div><label>Capacity</label><select id="nodeCapacity" onchange="handleCapacityChange()"></select></div>
            </div>

            <div style="margin-top:10px; background:var(--ds-surface-2); padding:15px; border-radius:10px; border:1px solid var(--ds-line);">
                <label id="connectionLabel" style="font-size:13px; margin-bottom:10px; color:var(--ds-ink);">Port & Fiber Mapping</label>
                <div id="splicingMatrix" style="overflow-x:auto;">
                    <table class="splicing-table">
                        <thead>
                            <tr id="tableHeader">
                                <th>Port / Link Name</th>
                                <th>Out Color</th>
                                <th style="text-align:center;">Splice</th>
                                <th>In Color</th>
                                <th>Target / User</th>
                            </tr>
                        </thead>
                        <tbody id="connectionBody"></tbody>
                    </table>
                </div>
            </div>

            <button class="btn btn-primary" onclick="saveNode()" style="width:100%; padding:12px; font-weight:700; margin-top:20px;"><i class="fa fa-save"></i> Save Infrastructure</button>
        </div>
    </div>
</div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet.draw/1.0.4/leaflet.draw.js"></script>

<script>
    const fiberColors = {
        "Blue": "#0000FF", "Orange": "#FF8C00", "Green": "#008000", "Brown": "#8B4513", 
        "Slate": "#808080", "White": "#FFFFFF", "Red": "#FF0000", "Black": "#000000", 
        "Yellow": "#FFFF00", "Violet": "#EE82EE", "Rose": "#FFC0CB", "Aqua": "#00FFFF"
    };

    var map = L.map('map').setView([27.7172, 85.3240], 15);

    // RESTORE MAP LAYERS
    var googleStreets = L.tileLayer('http://{s}.google.com/vt/lyrs=m&x={x}&y={y}&z={z}',{maxZoom: 20, subdomains:['mt0','mt1','mt2','mt3'], attribution: 'Google'});
    var googleHybrid = L.tileLayer('http://{s}.google.com/vt/lyrs=s,h&x={x}&y={y}&z={z}',{maxZoom: 20, subdomains:['mt0','mt1','mt2','mt3'], attribution: 'Google'});
    var googleTerrain = L.tileLayer('http://{s}.google.com/vt/lyrs=p&x={x}&y={y}&z={z}',{maxZoom: 20, subdomains:['mt0','mt1','mt2','mt3'], attribution: 'Google'});
    googleHybrid.addTo(map);
    L.control.layers({"Satellite": googleHybrid, "Roadmap": googleStreets, "Terrain": googleTerrain}).addTo(map);

    var markersLayer = L.layerGroup().addTo(map), routesLayer = L.layerGroup().addTo(map), currentMode = null, currentNodeType = null, allNodes = [];

    var drawControl = new L.Control.Draw({ draw: { polyline: { shapeOptions: { color: '#3b82f6', weight: 4 } }, polygon: false, circle: false, rectangle: false, marker: false, circlemarker: false } });
    map.addControl(drawControl);

    function updateDropdownColor(sel) {
        let color = fiberColors[sel.value] || 'white';
        sel.style.backgroundColor = color;
        sel.style.color = (sel.value === 'Black' || sel.value === 'Blue' || sel.value === 'Brown' || sel.value === 'Red') ? 'white' : 'black';
    }

    function setMode(mode, btn) {
        currentMode = mode; currentNodeType = btn ? btn.getAttribute('data-type') : null;
        document.querySelectorAll('.tool-btn').forEach(b => b.classList.remove('active'));
        if(btn) btn.classList.add('active');
    }

    function toggleFiberDrawing() { new L.Draw.Polyline(map, drawControl.options.draw.polyline).enable(); }

    map.on('click', function(e) { if (currentMode === 'add_node') openManager(null, currentNodeType, e.latlng); });

    function openManager(id, type, latlng) {
        document.getElementById('nodeId').value = id || '';
        document.getElementById('nodeType').value = type;
        document.getElementById('nodeLat').value = latlng ? latlng.lat : '';
        document.getElementById('nodeLng').value = latlng ? latlng.lng : '';
        document.getElementById('modalTitle').innerText = (id ? "Edit " : "Add ") + type;
        
        let sel = document.getElementById('nodeCapacity'); sel.innerHTML = '';
        if(type === 'OLT') [4, 8, 16, 32, 48, 64].forEach(v => sel.add(new Option(v + " Ports", v)));
        else if(type === 'MASTER_BOX' || type === 'DB_BOX') [4, 8, 16].forEach(v => sel.add(new Option(v + " Ports", v)));
        else if(['ENCLOSURE', 'JOINT'].includes(type)) [2, 4, 6, 12, 24, 48].forEach(v => sel.add(new Option(v + " Cores", v)));
        else sel.add(new Option("N/A", 0));

        if (id) {
            fetch('map_api.php?action=get_node_details&id=' + id).then(r => r.json()).then(data => {
                document.getElementById('nodeName').value = data.node.name;
                document.getElementById('nodeCapacity').value = data.node.capacity;
                handleCapacityChange(data.ports, JSON.parse(data.node.metadata || '{}'));
                document.getElementById('nodeModal').style.display = 'block';
            });
        } else {
            document.getElementById('nodeName').value = '';
            handleCapacityChange();
            document.getElementById('nodeModal').style.display = 'block';
        }
    }

    function handleCapacityChange(existingPorts = [], metadata = {}) {
        let type = document.getElementById('nodeType').value, cap = document.getElementById('nodeCapacity').value;
        let body = document.getElementById('connectionBody'), h = '';
        let colorNames = Object.keys(fiberColors);
        
        for(let i=1; i<=cap; i++) {
            let pData = existingPorts.find(p => p.port_number == i);
            let inCol = pData?.in_color || colorNames[(i-1)%12];
            let outCol = pData?.out_color || colorNames[(i-1)%12];
            let pName = pData?.port_name || '';
            
            h += `<tr>`;
            // PORT NAME / LABEL
            h += `<td><input type="text" class="p-name" data-port="${i}" value="${pName}" placeholder="P${i} Name"></td>`;
            
            // OUT COLOR
            h += `<td><select class="color-select p-out-col" data-port="${i}" onchange="updateDropdownColor(this)">${colorNames.map(c=>`<option value="${c}" ${outCol==c?'selected':''}>${c}</option>`).join('')}</select></td>`;

            h += `<td style="text-align:center;">&rarr;</td>`;

            // IN COLOR
            h += `<td><select class="color-select p-in-col" data-port="${i}" onchange="updateDropdownColor(this)">${colorNames.map(c=>`<option value="${c}" ${inCol==c?'selected':''}>${c}</option>`).join('')}</select></td>`;

            // TARGET (USER OR LINK)
            if(type === 'DB_BOX') {
                h += `<td><input type="text" class="p-user" data-port="${i}" value="${pData?.customer_username || ''}" placeholder="Username"></td>`;
            } else if(type === 'OLT' || type === 'MASTER_BOX') {
                let targetType = (type === 'OLT') ? 'MASTER_BOX' : 'DB_BOX';
                let options = allNodes.filter(n => n.type === targetType).map(n => `<option value="${n.id}" ${pData?.linked_node_id == n.id ? 'selected' : ''}>${n.name}</option>`).join('');
                h += `<td><select class="p-link" data-port="${i}"><option value="">-- Link --</option>${options}</select></td>`;
            } else {
                h += `<td>Spliced</td>`;
            }
            h += `</tr>`;
        }
        body.innerHTML = h;
        // Trigger initial color update
        document.querySelectorAll('.color-select').forEach(updateDropdownColor);
    }

    function saveNode() {
        let id = document.getElementById('nodeId').value, type = document.getElementById('nodeType').value;
        let fd = new FormData();
        fd.append('id', id); fd.append('name', document.getElementById('nodeName').value); fd.append('type', type);
        fd.append('lat', document.getElementById('nodeLat').value); fd.append('lng', document.getElementById('nodeLng').value);
        fd.append('capacity', document.getElementById('nodeCapacity').value);

        fetch('map_api.php?action=' + (id ? 'update_node_data' : 'add_node'), { method: 'POST', body: fd }).then(r => r.json()).then(data => {
            let newNodeId = id || data.id;
            let promises = [];
            for(let i=1; i<=document.getElementById('nodeCapacity').value; i++) {
                let pfd = new FormData();
                pfd.append('node_id', newNodeId); pfd.append('port_number', i);
                
                let pNameInp = document.querySelector(`.p-name[data-port="${i}"]`);
                let outColSel = document.querySelector(`.p-out-col[data-port="${i}"]`);
                let inColSel = document.querySelector(`.p-in-col[data-port="${i}"]`);
                let linkSel = document.querySelector(`.p-link[data-port="${i}"]`);
                let userInp = document.querySelector(`.p-user[data-port="${i}"]`);

                if(pNameInp) pfd.append('port_name', pNameInp.value);
                if(outColSel) pfd.append('out_color', outColSel.value);
                if(inColSel) pfd.append('in_color', inColSel.value);
                if(linkSel) pfd.append('linked_node_id', linkSel.value);
                if(userInp) pfd.append('username', userInp.value);

                promises.push(fetch('map_api.php?action=update_port', { method: 'POST', body: pfd }));
            }
            Promise.all(promises).then(() => { closeModal('nodeModal'); refreshData(); });
        });
    }

    function refreshData() {
        fetch('map_api.php?action=get_data').then(r => r.json()).then(data => {
            allNodes = data.nodes; markersLayer.clearLayers(); routesLayer.clearLayers();
            data.nodes.forEach(n => {
                let colors = { 'OLT': '#ef4444', 'POLE': '#64748b', 'MASTER_BOX': '#f59e0b', 'DB_BOX': '#3b82f6', 'ENCLOSURE': '#8b5cf6', 'JOINT': '#10b981' };
                let icons = { 'OLT': 'fa-server', 'POLE': 'fa-broadcast-tower', 'MASTER_BOX': 'fa-box', 'DB_BOX': 'fa-boxes', 'ENCLOSURE': 'fa-shield-halved', 'JOINT': 'fa-link' };
                let m = L.marker([n.lat, n.lng], { draggable: true, icon: L.divIcon({ className: '', html: `<div style="background-color:${colors[n.type]}; width:24px; height:24px; border-radius:50%; border:2px solid white; box-shadow:0 0 8px rgba(0,0,0,0.4); display:flex; align-items:center; justify-content:center; color:white; font-size:12px;"><i class="fa ${icons[n.type]}"></i></div>`, iconSize: [24, 24], iconAnchor: [12, 12] }) }).addTo(markersLayer);
                m.on('dragend', (e) => {
                    let fd = new FormData(); fd.append('id', n.id); fd.append('lat', e.target.getLatLng().lat); fd.append('lng', e.target.getLatLng().lng);
                    fetch('map_api.php?action=update_node_pos', { method: 'POST', body: fd });
                });
                m.bindPopup(`<b>${n.type}: ${n.name}</b><div class="popup-actions"><button class="btn-action-sm btn-view" onclick="openManager(${n.id}, '${n.type}', null)"><i class="fa fa-edit"></i> View / Edit</button><button class="btn-action-sm btn-del" onclick="deleteNode(${n.id})"><i class="fa fa-trash"></i> Delete</button></div>`);
            });
            data.routes.forEach(r => L.polyline(JSON.parse(r.path_data), { color: '#3b82f6', weight: 4 }).addTo(routesLayer).bindPopup(`<b>Fiber: ${r.name}</b><br><button class="btn-del" onclick="deleteRoute(${r.id})">Delete</button>`));
            data.customers.forEach(c => L.circleMarker([c.lat, c.lng], { radius: 5, fillColor: c.status==='active'?'#10b981':'#ef4444', color: "#fff", weight: 2, fillOpacity: 1 }).addTo(map).bindPopup(`<div style="text-align:center;"><b>${c.full_name}</b><br>@${c.username}<br><a href="user_view.php?user=${c.username}" class="btn-action-sm btn-view" target="_blank">View Profile</a></div>`));
        });
    }

    function deleteNode(id) { if(confirm('Delete?')) fetch('map_api.php?action=delete_node', { method: 'POST', body: new URLSearchParams({id}) }).then(() => refreshData()); }
    function deleteRoute(id) { if(confirm('Delete?')) fetch('map_api.php?action=delete_route', { method: 'POST', body: new URLSearchParams({id}) }).then(() => refreshData()); }
    function closeModal(id) { document.getElementById(id).style.display = 'none'; setMode(null, null); }

    map.on(L.Draw.Event.CREATED, function (e) {
        let name = prompt("Fiber Name:");
        if (name) {
            let fd = new FormData(); fd.append('name', name); fd.append('path', JSON.stringify(e.layer.getLatLngs()));
            fetch('map_api.php?action=save_route', { method: 'POST', body: fd }).then(() => refreshData());
        }
    });

    window.onload = refreshData;
</script>

<?php include 'includes/footer.php'; ?>
