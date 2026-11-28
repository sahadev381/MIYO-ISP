<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/entity_modal.php';
csrf_verify();

requireView('olt');

$active     = "olt";
$page_title = "OLT Management";

$BRANDS = ['Huawei', 'VSOL', 'PhyHome', 'BDCOM', 'Other'];
$SNMPV  = ['v1', 'v2c', 'v3'];

$msg      = '';
$msg_type = 'success';
$form     = null;

/* ══════════════════════════════════════════════════════════
   SAVE (add or update) — one handler, id 0 = create
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['save_olt'])) {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) { requireEdit('olt'); } else { requireAdd('olt'); }

    $d = [
        'id'              => $id,
        'name'            => trim($_POST['name'] ?? ''),
        'ip'              => trim($_POST['ip'] ?? ''),
        'latitude'        => trim($_POST['latitude'] ?? ''),
        'longitude'       => trim($_POST['longitude'] ?? ''),
        'brand'           => in_array($_POST['brand'] ?? 'Other', $BRANDS, true) ? $_POST['brand'] : 'Other',
        'snmp_version'    => in_array($_POST['snmp_version'] ?? 'v2c', $SNMPV, true) ? $_POST['snmp_version'] : 'v2c',
        'snmp_community'  => trim($_POST['snmp_community'] ?? 'public'),
        'snmp_user'       => trim($_POST['snmp_user'] ?? ''),
        'snmp_auth_pass'  => trim($_POST['snmp_auth_pass'] ?? ''),
        'snmp_priv_pass'  => trim($_POST['snmp_priv_pass'] ?? ''),
    ];
    $form = $d;

    $fail = null;
    if ($d['name'] === '' || $d['ip'] === '') {
        $fail = 'OLT Name and IP Address are both required.';
    } else {
        $chk = $conn->prepare("SELECT id FROM olts WHERE name=? AND id <> ? LIMIT 1");
        $chk->bind_param('si', $d['name'], $id);
        $chk->execute();
        if ($chk->get_result()->fetch_assoc()) {
            $fail = 'An OLT named ' . $d['name'] . ' already exists. Pick a different name.';
        }
    }

    if ($fail === null) {
        $cols = [
            'name' => [$d['name'], 's'], 'ip' => [$d['ip'], 's'],
            'latitude' => [$d['latitude'], 's'], 'longitude' => [$d['longitude'], 's'],
            'brand' => [$d['brand'], 's'], 'snmp_version' => [$d['snmp_version'], 's'],
            'snmp_community' => [$d['snmp_community'], 's'], 'snmp_user' => [$d['snmp_user'], 's'],
            'snmp_auth_pass' => [$d['snmp_auth_pass'], 's'], 'snmp_priv_pass' => [$d['snmp_priv_pass'], 's'],
        ];
        if ($id > 0) {
            $sql = 'UPDATE olts SET ' . implode(', ', array_map(function ($k) { return "$k=?"; }, array_keys($cols))) . ' WHERE id=?';
            $cols['__id'] = [$id, 'i'];
            $act = 'updated';
        } else {
            $sql = 'INSERT INTO olts (' . implode(', ', array_keys($cols)) . ') VALUES ('
                 . implode(', ', array_fill(0, count($cols), '?')) . ')';
            $act = 'added';
        }

        $stmt = $conn->prepare($sql);
        if ($stmt === false) {
            $fail = 'Could not prepare the save: ' . $conn->error;
        } else {
            $types = ''; $vals = [];
            foreach ($cols as $p) { $types .= $p[1]; $vals[] = $p[0]; }
            $args = [&$types];
            foreach ($vals as $k => $v) $args[] = &$vals[$k];
            call_user_func_array([$stmt, 'bind_param'], $args);

            if ($stmt->execute()) {
                header('Location: olt.php?ok=' . $act);
                exit;
            }
            $fail = 'Could not save the OLT: ' . $stmt->error;
        }
    }

    $msg = $fail;
    $msg_type = 'danger';
}

/* ══════════════════════════════════════════════════════════
   DELETE (POST + CSRF; the old link pointed at a non-existent olts.php)
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['delete_olt'])) {
    requireDelete('olt');
    $id = (int)($_POST['id'] ?? 0);

    $used = (int)($conn->query("SELECT COUNT(*) c FROM splitters WHERE olt_id=$id")->fetch_assoc()['c'] ?? 0);
    if ($used > 0) {
        header('Location: olt.php?err=inuse&n=' . $used);
        exit;
    }
    $conn->query("DELETE FROM olts WHERE id=$id");
    header('Location: olt.php?ok=deleted');
    exit;
}

/* Flash messages — never clobber a save error */
if ($msg === '') {
    if (isset($_GET['ok'])) {
        $map = ['added' => 'OLT added successfully.', 'updated' => 'OLT updated successfully.', 'deleted' => 'OLT deleted.'];
        $msg = $map[$_GET['ok']] ?? 'Done.';
    } elseif (isset($_GET['err'])) {
        $msg_type = 'danger';
        $msg = $_GET['err'] === 'inuse'
            ? 'This OLT still has ' . (int)($_GET['n'] ?? 0) . ' splitter(s) attached. Reassign them first.'
            : 'Could not complete that action. Please try again.';
    }
}

/* ── Data ── */
$rows = [];
$res = $conn->query("SELECT * FROM olts ORDER BY name");
while ($r = $res->fetch_assoc()) $rows[] = $r;

$olt_counts = [];
$cr = $conn->query("SELECT olt_id, COUNT(*) c FROM splitters GROUP BY olt_id");
while ($r = $cr->fetch_assoc()) $olt_counts[(int)$r['olt_id']] = (int)$r['c'];

/* ?edit=N opens the popup prefilled (used by legacy olt_edit.php) */
if (!$form && isset($_GET['edit']) && canEdit('olt')) {
    $eid = (int)$_GET['edit'];
    foreach ($rows as $o) {
        if ((int)$o['id'] === $eid) {
            $form = [
                'id' => (int)$o['id'], 'name' => $o['name'] ?? '', 'ip' => $o['ip'] ?? '',
                'latitude' => $o['latitude'] ?? '', 'longitude' => $o['longitude'] ?? '',
                'brand' => $o['brand'] ?? 'Other', 'snmp_version' => $o['snmp_version'] ?? 'v2c',
                'snmp_community' => $o['snmp_community'] ?? 'public', 'snmp_user' => $o['snmp_user'] ?? '',
                'snmp_auth_pass' => $o['snmp_auth_pass'] ?? '', 'snmp_priv_pass' => $o['snmp_priv_pass'] ?? '',
            ];
            break;
        }
    }
}

/* Live SNMP status — only when the extension is available and an IP is set. */
function oltSnmpStatus($ip, $community = 'public') {
    if ($ip === '' || !function_exists('snmpget')) return 'unknown';
    try {
        $up = @snmpget($ip, $community, '.1.3.6.1.2.1.1.3.0', 300000);
        return ($up !== false && $up !== '') ? 'online' : 'offline';
    } catch (Throwable $e) {
        return 'offline';
    }
}

$total = count($rows);
$withCoords = 0; $totalSplitters = array_sum($olt_counts);
foreach ($rows as $o) {
    if (($o['latitude'] ?? '') !== '' && ($o['longitude'] ?? '') !== '') $withCoords++;
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';

entity_modal_css();
?>

<div class="main" role="main">
<div class="table-box em-wrap" style="max-width:1300px;">

    <div class="em-page-head">
        <div>
            <h2><i class="fa fa-tower-broadcast" style="color:var(--ds-success);"></i> OLT Management</h2>
            <p>Optical line terminals, SNMP credentials and their location on the map.</p>
        </div>
        <div class="em-head-acts">
            <?php if (canAdd('olt')): ?>
            <button class="btn btn-primary" onclick="openEntityModal()">
                <i class="fa fa-plus"></i> Add New OLT
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($msg): ?>
    <div class="em-flash <?= $msg_type === 'success' ? 'ok' : 'err' ?>">
        <i class="fa fa-<?= $msg_type === 'success' ? 'circle-check' : 'circle-exclamation' ?>"></i>
        <?= htmlspecialchars($msg) ?>
    </div>
    <?php endif; ?>

    <div class="em-stats">
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-tower-broadcast"></i></div>
            <div><div class="em-stat-val"><?= $total ?></div><div class="em-stat-lbl">Total OLTs</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand);"><i class="fa fa-location-dot"></i></div>
            <div><div class="em-stat-val"><?= $withCoords ?></div><div class="em-stat-lbl">With Coordinates</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-violet) 12%, transparent);color:var(--ds-violet);"><i class="fa fa-split"></i></div>
            <div><div class="em-stat-val"><?= $totalSplitters ?></div><div class="em-stat-lbl">Splitters</div></div>
        </div>
    </div>

    <div class="em-card">
        <div class="em-card-head">
            <h3><i class="fa fa-list" style="color:var(--ds-success);"></i> OLT List</h3>
            <div class="spacer em-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="text" id="oltSearch" placeholder="Search name, IP, brand…" oninput="emFilterRows(this.value)">
            </div>
        </div>
        <div style="overflow-x:auto;">
        <table class="em-table" id="oltTable">
            <thead>
            <tr>
                <th style="width:55px;">#</th>
                <th>Name</th>
                <th>IP</th>
                <th>Brand</th>
                <th>Latitude</th>
                <th>Longitude</th>
                <th style="text-align:center;">Splitters</th>
                <th>SNMP</th>
                <th style="width:90px;text-align:right;">Action</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
            <tr><td colspan="9" style="text-align:center;padding:34px;color:var(--text-muted);">
                <i class="fa fa-tower-broadcast" style="font-size:30px;display:block;margin-bottom:10px;color:var(--ds-line-strong);"></i>
                No OLTs yet. Click <strong>Add New OLT</strong> to create one.
            </td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $o):
                $search = strtolower(($o['name'] ?? '') . ' ' . ($o['ip'] ?? '') . ' ' . ($o['brand'] ?? '')
                        . ' ' . ($o['latitude'] ?? '') . ' ' . ($o['longitude'] ?? ''));
                $status = oltSnmpStatus((string)($o['ip'] ?? ''), (string)($o['snmp_community'] ?? 'public'));
                $data = [
                    'id' => (int)$o['id'], 'name' => $o['name'] ?? '', 'ip' => $o['ip'] ?? '',
                    'latitude' => $o['latitude'] ?? '', 'longitude' => $o['longitude'] ?? '',
                    'brand' => $o['brand'] ?? 'Other', 'snmp_version' => $o['snmp_version'] ?? 'v2c',
                    'snmp_community' => $o['snmp_community'] ?? 'public', 'snmp_user' => $o['snmp_user'] ?? '',
                    'snmp_auth_pass' => $o['snmp_auth_pass'] ?? '', 'snmp_priv_pass' => $o['snmp_priv_pass'] ?? '',
                ];
                $jsonFlags = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;
            ?>
            <tr data-search="<?= htmlspecialchars($search) ?>">
                <td style="color:var(--text-muted);font-size:12px;"><?= (int)$o['id'] ?></td>
                <td><b><?= htmlspecialchars($o['name']) ?></b></td>
                <td><span class="em-code"><?= htmlspecialchars($o['ip']) ?></span></td>
                <td style="font-size:12.5px;"><?= htmlspecialchars($o['brand'] ?? '—') ?></td>
                <td style="font-size:12.5px;color:var(--text-secondary);"><?= htmlspecialchars($o['latitude'] ?? '—') ?></td>
                <td style="font-size:12.5px;color:var(--text-secondary);"><?= htmlspecialchars($o['longitude'] ?? '—') ?></td>
                <td style="text-align:center;">
                    <span style="font-size:12px;color:var(--text-secondary);">
                        <i class="fa fa-split" style="font-size:10px;color:var(--ds-violet);"></i> <?= (int)($olt_counts[(int)$o['id']] ?? 0) ?>
                    </span>
                </td>
                <td>
                    <?php if ($status === 'online'): ?>
                        <span class="em-pill on"><i class="fa fa-circle" style="font-size:6px;"></i> Online</span>
                    <?php elseif ($status === 'offline'): ?>
                        <span class="em-pill off"><i class="fa fa-circle" style="font-size:6px;"></i> Offline</span>
                    <?php else: ?>
                        <span class="em-pill warn"><i class="fa fa-circle" style="font-size:6px;"></i> Unknown</span>
                    <?php endif; ?>
                </td>
                <td>
                    <div class="em-acts">
                        <?php if (canEdit('olt')): ?>
                        <button class="em-ib edit" title="Edit OLT"
                            onclick='openEntityModal(<?= json_encode($data, $jsonFlags) ?>)'>
                            <i class="fa fa-pen"></i>
                        </button>
                        <?php endif; ?>
                        <?php if (canDelete('olt')): ?>
                        <form method="post" style="margin:0;"
                            onsubmit='return confirm(<?= json_encode('Delete OLT "' . ($o['name'] ?? '') . '"? This cannot be undone.', $jsonFlags) ?>)'>
                            <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                            <button type="submit" name="delete_olt" class="em-ib del" title="Delete OLT">
                                <i class="fa fa-trash"></i>
                            </button>
                            <?php echo csrf_field(); ?>
                        </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

    <!-- ── Map (unchanged quick-placement flow) ── -->
    <div class="em-card">
        <div class="em-card-head">
            <h3><i class="fa fa-map-location-dot" style="color:var(--ds-success);"></i> OLT Locations Map</h3>
            <div class="spacer" style="display:flex;gap:8px;">
                <button class="btn btn-secondary" onclick="addMode='olt'"><i class="fa fa-location-dot"></i> Place OLT on Map</button>
                <button class="btn btn-secondary" onclick="addMode=''"><i class="fa fa-xmark"></i> Cancel Placement</button>
            </div>
        </div>
        <div id="map" style="height:560px;"></div>
    </div>

</div><!-- /em-wrap -->
</div><!-- /main -->

<!-- ══════════════ ADD / EDIT MODAL ══════════════ -->
<div class="em-modal" id="oltModal" onclick="if(event.target===this)closeEntityModal()">
    <div class="em-modal-box">
        <div class="em-modal-head">
            <h3><i class="fa fa-tower-broadcast" style="color:var(--ds-success);"></i> <span id="oltModalTitle">Add New OLT</span></h3>
            <button class="em-modal-x" onclick="closeEntityModal()" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="olt.php" id="oltForm">
            <div class="em-modal-body">
                <input type="hidden" name="id" id="f_id" value="0">

                <div class="em-sec">Device Identity</div>
                <div class="em-row2">
                    <div class="em-field">
                        <label>OLT Name <span class="req">*</span></label>
                        <input type="text" name="name" id="f_name" class="em-inp" required maxlength="50" placeholder="e.g. OLT-KTM-01">
                    </div>
                    <div class="em-field">
                        <label>IP Address <span class="req">*</span></label>
                        <input type="text" name="ip" id="f_ip" class="em-inp" required maxlength="20" placeholder="10.10.0.1">
                    </div>
                </div>
                <div class="em-row3">
                    <div class="em-field">
                        <label>Brand</label>
                        <select name="brand" id="f_brand" class="em-inp" data-default="Huawei">
                            <?php foreach ($BRANDS as $b): ?><option value="<?= $b ?>"><?= $b ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="em-field">
                        <label>Latitude</label>
                        <input type="text" name="latitude" id="f_latitude" class="em-inp" maxlength="50" placeholder="27.7172">
                    </div>
                    <div class="em-field">
                        <label>Longitude</label>
                        <input type="text" name="longitude" id="f_longitude" class="em-inp" maxlength="50" placeholder="85.3240">
                    </div>
                </div>

                <div class="em-sec">SNMP Settings</div>
                <div class="em-row3">
                    <div class="em-field">
                        <label>SNMP Version</label>
                        <select name="snmp_version" id="f_snmp_version" class="em-inp" data-default="v2c">
                            <?php foreach ($SNMPV as $v): ?><option value="<?= $v ?>"><?= $v ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="em-field">
                        <label>SNMP Community</label>
                        <input type="text" name="snmp_community" id="f_snmp_community" class="em-inp" data-default="public" maxlength="50">
                    </div>
                    <div class="em-field">
                        <label>SNMP User (v3)</label>
                        <input type="text" name="snmp_user" id="f_snmp_user" class="em-inp" maxlength="50">
                    </div>
                </div>
                <div class="em-row2">
                    <div class="em-field">
                        <label>SNMP Auth Password (v3)</label>
                        <input type="password" name="snmp_auth_pass" id="f_snmp_auth_pass" class="em-inp" maxlength="50" autocomplete="new-password">
                    </div>
                    <div class="em-field">
                        <label>SNMP Priv Password (v3)</label>
                        <input type="password" name="snmp_priv_pass" id="f_snmp_priv_pass" class="em-inp" maxlength="50" autocomplete="new-password">
                    </div>
                </div>
            </div>
            <div class="em-modal-foot">
                <button type="submit" name="save_olt" class="btn btn-primary" id="oltSaveBtn">
                    <i class="fa fa-plus"></i> Add OLT
                </button>
                <button type="button" class="btn btn-secondary" onclick="closeEntityModal()">
                    <i class="fa fa-xmark"></i> Cancel
                </button>
                <?php echo csrf_field(); ?>
            </div>
        </form>
    </div>
</div>

<?php
entity_modal_js([
    'modal'     => 'oltModal',
    'form'      => 'oltForm',
    'title'     => 'oltModalTitle',
    'save'      => 'oltSaveBtn',
    'fields'    => [
        'name' => 'f_name', 'ip' => 'f_ip', 'brand' => 'f_brand',
        'latitude' => 'f_latitude', 'longitude' => 'f_longitude',
        'snmp_version' => 'f_snmp_version', 'snmp_community' => 'f_snmp_community',
        'snmp_user' => 'f_snmp_user', 'snmp_auth_pass' => 'f_snmp_auth_pass',
        'snmp_priv_pass' => 'f_snmp_priv_pass',
    ],
    'addTitle'  => 'Add New OLT',
    'editTitle' => 'Edit OLT: ',
    'labelKey'  => 'name',
    'addLabel'  => '<i class="fa fa-plus"></i> Add OLT',
    'editLabel' => '<i class="fa fa-floppy-disk"></i> Update OLT',
    'focus'     => 'f_name',
    'table'     => 'oltTable',
]);
?>

<?php if ($form): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    openEntityModal(<?= json_encode($form, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
});
</script>
<?php endif; ?>

<!-- MarkerCluster (Leaflet itself is already loaded by includes/header.php) -->
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster/dist/MarkerCluster.css" />
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster/dist/MarkerCluster.Default.css" />
<script src="https://unpkg.com/leaflet.markercluster/dist/leaflet.markercluster.js"></script>

<script>
var addMode = "";
/* Guard against a CDN outage — the popup form must still work without a map. */
if (typeof L === 'undefined') {
    document.getElementById('map').innerHTML =
        '<p style="padding:24px;color:var(--text-muted);font-size:13px;">Map library unavailable. OLT management above still works.</p>';
} else {
var map = L.map('map').setView([28.3949, 84.1240], 7);
L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
    attribution: 'Tiles &copy; Esri &mdash; Source: Esri, Maxar, Earthstar Geographics', maxZoom: 19
}).addTo(map);

/* Click-to-place is a separate quick-add flow from the popup form above. */
map.on("click", function (e) {
    if (addMode === "") return;
    var name = prompt("Enter a name for the new " + addMode.toUpperCase());
    if (!name) return;
    fetch("map_add_device.php", {
        method: "POST", headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({type: addMode, name: name, lat: e.latlng.lat, lng: e.latlng.lng})
    }).then(function (r) { return r.text(); }).then(function () {
        alert("Device added successfully"); location.reload();
    });
});

var markers = (typeof L.markerClusterGroup === 'function') ? L.markerClusterGroup() : L.layerGroup();
map.addLayer(markers);

function loadOltStatus() {
    fetch('olt_status.php')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            markers.clearLayers();
            data.forEach(function (olt) {
                if (olt.latitude !== null && olt.longitude !== null) {
                    var color = olt.status === 'online' ? 'green' : (olt.status === 'offline' ? 'red' : 'gray');
                    var marker = L.circleMarker([olt.latitude, olt.longitude], {
                        radius: 8, color: color, fillColor: color, fillOpacity: 0.8
                    });
                    marker.bindPopup('<b>' + olt.name + '</b><br>IP: ' + olt.ip + '<br>Brand: ' + olt.brand
                        + '<br>SNMP: ' + olt.snmp_version + '<br>Status: <b>' + olt.status + '</b>');
                    markers.addLayer(marker);
                }
            });
        })
        .catch(function (err) { console.error(err); });
}
loadOltStatus();
setInterval(loadOltStatus, 30000);
}
</script>

<?php include 'includes/footer.php'; ?>
