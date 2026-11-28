<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/entity_modal.php';
csrf_verify();

requireView('nas');

$page_title = "NAS / MikroTik Routers";
$active     = "nas";

$msg      = '';
$msg_type = 'success';
$form     = null;   /* posted values used to re-open the modal after a failed save */

$SNMP_VERSIONS = ['1', '2c', '3'];

/* ══════════════════════════════════════════════════════════
   SAVE (add or update) — one handler, id 0 = create
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['save_nas'])) {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) { requireEdit('nas'); } else { requireAdd('nas'); }

    $d = [
        'id'             => $id,
        'shortname'      => trim($_POST['shortname'] ?? ''),
        'nasname'        => trim($_POST['nasname'] ?? ''),
        'ip_address'     => trim($_POST['ip_address'] ?? ''),
        'secret'         => trim($_POST['secret'] ?? ''),
        'ports'          => (int)($_POST['ports'] ?? 1812),
        'wan_interface'  => trim($_POST['wan_interface'] ?? ''),
        'api_user'       => trim($_POST['api_user'] ?? ''),
        'api_pass'       => trim($_POST['api_pass'] ?? ''),
        'api_port'       => (int)($_POST['api_port'] ?? 8728),
        'snmp_community' => trim($_POST['snmp_community'] ?? 'public'),
        'snmp_version'   => in_array($_POST['snmp_version'] ?? '2c', $SNMP_VERSIONS, true) ? $_POST['snmp_version'] : '2c',
        'status'         => (($_POST['status'] ?? '1') === '0') ? 0 : 1,
    ];
    $form = $d;

    $fail = null;
    if ($d['shortname'] === '' || $d['nasname'] === '') {
        $fail = 'Device Name and NAS IP are both required.';
    } elseif ($id === 0 && $d['secret'] === '') {
        $fail = 'RADIUS Secret is required when adding a device.';
    } else {
        $chk = $conn->prepare("SELECT id FROM nas WHERE nasname=? AND id <> ? LIMIT 1");
        $chk->bind_param('si', $d['nasname'], $id);
        $chk->execute();
        if ($chk->get_result()->fetch_assoc()) {
            $fail = 'A NAS device with IP ' . $d['nasname'] . ' already exists. Pick a different IP.';
        }
    }

    if ($fail === null) {
        /* Build the column list once so type strings can never drift from SQL.
           Blank secrets on an UPDATE mean "keep the stored value". */
        $cols = [
            'shortname'      => [$d['shortname'], 's'],
            'nasname'        => [$d['nasname'], 's'],
            'ip_address'     => [$d['ip_address'] !== '' ? $d['ip_address'] : $d['nasname'], 's'],
            'ports'          => [$d['ports'], 'i'],
            'wan_interface'  => [$d['wan_interface'], 's'],
            'api_user'       => [$d['api_user'], 's'],
            'api_port'       => [$d['api_port'], 'i'],
            'snmp_community' => [$d['snmp_community'], 's'],
            'snmp_version'   => [$d['snmp_version'], 's'],
            'status'         => [$d['status'], 'i'],
        ];
        if ($d['secret'] !== '')   $cols['secret']   = [$d['secret'], 's'];
        if ($d['api_pass'] !== '') $cols['api_pass'] = [$d['api_pass'], 's'];

        if ($id > 0) {
            $sql = 'UPDATE nas SET ' . implode(', ', array_map(function ($k) { return "$k=?"; }, array_keys($cols))) . ' WHERE id=?';
            $cols['__id'] = [$id, 'i'];
            $act = 'updated';
        } else {
            $cols['server'] = ['', 's'];
            $sql = 'INSERT INTO nas (' . implode(', ', array_keys($cols)) . ') VALUES ('
                 . implode(', ', array_fill(0, count($cols), '?')) . ')';
            $act = 'added';
        }

        $stmt = $conn->prepare($sql);
        if ($stmt === false) {
            $fail = 'Could not prepare the save: ' . $conn->error;
        } else {
            /* bind_param wants references — build the argument list explicitly. */
            $types = '';
            $vals  = [];
            foreach ($cols as $p) { $types .= $p[1]; $vals[] = $p[0]; }
            $args = [&$types];
            foreach ($vals as $k => $v) $args[] = &$vals[$k];
            call_user_func_array([$stmt, 'bind_param'], $args);

            if ($stmt->execute()) {
                header('Location: nas.php?ok=' . $act);
                exit;
            }
            $fail = 'Could not save the device: ' . $stmt->error;
        }
    }

    $msg = $fail;
    $msg_type = 'danger';
}

/* ══════════════════════════════════════════════════════════
   DELETE (POST + CSRF — was a GET link before)
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['delete_nas'])) {
    requireDelete('nas');
    $id = (int)($_POST['id'] ?? 0);
    $conn->query("DELETE FROM nas WHERE id=$id");
    header('Location: nas.php?ok=deleted');
    exit;
}

/* ══════════════════════════════════════════════════════════
   TOGGLE STATUS (POST + CSRF — was a GET link before)
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['toggle_nas'])) {
    requireEdit('nas');
    $id = (int)($_POST['id'] ?? 0);
    $conn->query("UPDATE nas SET status = 1 - COALESCE(status,0) WHERE id=$id");
    header('Location: nas.php?ok=toggled');
    exit;
}

/* ══════════════════════════════════════════════════════════
   RESTART FREERADIUS
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['restart_radius'])) {
    requireEdit('nas');
    $out = []; $code = 0;
    exec('/usr/bin/sudo -n /usr/bin/systemctl restart freeradius 2>&1', $out, $code);
    if ($code === 0) {
        $msg = 'FreeRADIUS restarted successfully.'; $msg_type = 'success';
    } else {
        $detail = trim(implode(' ', $out));
        $msg = 'Failed to restart FreeRADIUS (exit ' . $code . ')' . ($detail !== '' ? ': ' . $detail : '.');
        $msg_type = 'danger';
    }
}

/* Flash messages — never clobber a save error */
if ($msg === '' && isset($_GET['ok'])) {
    $map = [
        'added'   => 'NAS device added successfully.',
        'updated' => 'NAS device updated successfully.',
        'deleted' => 'NAS device deleted.',
        'toggled' => 'Device status changed.',
    ];
    $msg = $map[$_GET['ok']] ?? 'Done.';
}

/* ── Data ── */
$rows = [];
$res = $conn->query("SELECT * FROM nas ORDER BY id DESC");
while ($r = $res->fetch_assoc()) $rows[] = $r;

/* ?edit=N opens the popup prefilled (also used by legacy nas_edit.php) */
if (!$form && isset($_GET['edit']) && canEdit('nas')) {
    $eid = (int)$_GET['edit'];
    foreach ($rows as $n) {
        if ((int)$n['id'] === $eid) {
            $form = [
                'id'             => (int)$n['id'],
                'shortname'      => $n['shortname'] ?? '',
                'nasname'        => $n['nasname'] ?? '',
                'ip_address'     => $n['ip_address'] ?? '',
                'ports'          => (int)($n['ports'] ?? 1812),
                'wan_interface'  => $n['wan_interface'] ?? '',
                'api_user'       => $n['api_user'] ?? '',
                'api_port'       => (int)($n['api_port'] ?? 8728),
                'snmp_community' => $n['snmp_community'] ?? 'public',
                'snmp_version'   => $n['snmp_version'] ?? '2c',
                'status'         => (int)($n['status'] ?? 1),
            ];
            break;
        }
    }
}

$total = count($rows);
$activeN = 0; $disabledN = 0;
foreach ($rows as $n) { if ($n['status']) $activeN++; else $disabledN++; }

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';

entity_modal_css();
?>

<div class="main" role="main">
<div class="form-page em-wrap" style="max-width:1300px;">

    <div class="em-page-head">
        <div>
            <h2><i class="fa fa-server" style="color:var(--ds-accent);"></i> NAS / MikroTik Routers</h2>
            <p>RADIUS clients, API credentials and SNMP settings for every network device.</p>
        </div>
        <div class="em-head-acts">
            <?php if (canEdit('nas')): ?>
            <form method="post" style="margin:0;"
                  onsubmit='return confirm("Restart the FreeRADIUS service now? Active sessions may briefly drop.")'>
                <button type="submit" name="restart_radius" class="btn btn-secondary" title="Restart FreeRADIUS">
                    <i class="fa fa-rotate"></i> Radius Restart
                </button>
                <?php echo csrf_field(); ?>
            </form>
            <?php endif; ?>
            <?php if (canAdd('nas')): ?>
            <button class="btn btn-primary" onclick="openEntityModal()">
                <i class="fa fa-plus"></i> Add Device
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
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand);"><i class="fa fa-server"></i></div>
            <div><div class="em-stat-val"><?= $total ?></div><div class="em-stat-lbl">Total Devices</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-circle-check"></i></div>
            <div><div class="em-stat-val"><?= $activeN ?></div><div class="em-stat-lbl">Active</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent);color:var(--ds-ink-3);"><i class="fa fa-circle-pause"></i></div>
            <div><div class="em-stat-val"><?= $disabledN ?></div><div class="em-stat-lbl">Disabled</div></div>
        </div>
    </div>

    <div class="em-card">
        <div class="em-card-head">
            <h3><i class="fa fa-list" style="color:var(--ds-accent);"></i> Network Device List</h3>
            <div class="spacer em-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="text" id="nasSearch" placeholder="Search name, IP, WAN…" oninput="emFilterRows(this.value)">
            </div>
        </div>
        <div style="overflow-x:auto;">
        <table class="em-table" id="nasTable">
            <thead>
            <tr>
                <th style="width:55px;">#</th>
                <th>NAS IP</th>
                <th>Name</th>
                <th>API IP</th>
                <th>API Port</th>
                <th>WAN</th>
                <th>RADIUS</th>
                <th>Status</th>
                <th style="width:120px;text-align:right;">Action</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
            <tr><td colspan="9" style="text-align:center;padding:34px;color:var(--text-muted);">
                <i class="fa fa-server" style="font-size:30px;display:block;margin-bottom:10px;color:var(--ds-line-strong);"></i>
                No devices yet. Click <strong>Add Device</strong> to create one.
            </td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $n):
                $search = strtolower(($n['shortname'] ?? '') . ' ' . ($n['nasname'] ?? '') . ' '
                        . ($n['ip_address'] ?? '') . ' ' . ($n['wan_interface'] ?? '') . ' ' . ($n['api_user'] ?? ''));
                $data = [
                    'id'             => (int)$n['id'],
                    'shortname'      => $n['shortname'] ?? '',
                    'nasname'        => $n['nasname'] ?? '',
                    'ip_address'     => $n['ip_address'] ?? '',
                    'ports'          => (int)($n['ports'] ?? 1812),
                    'wan_interface'  => $n['wan_interface'] ?? '',
                    'api_user'       => $n['api_user'] ?? '',
                    'api_port'       => (int)($n['api_port'] ?? 8728),
                    'snmp_community' => $n['snmp_community'] ?? 'public',
                    'snmp_version'   => $n['snmp_version'] ?? '2c',
                    'status'         => (int)($n['status'] ?? 1),
                ];
                $jsonFlags = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;
            ?>
            <tr data-search="<?= htmlspecialchars($search) ?>">
                <td style="color:var(--text-muted);font-size:12px;"><?= (int)$n['id'] ?></td>
                <td><span class="em-code"><?= htmlspecialchars($n['nasname']) ?></span></td>
                <td><b><?= htmlspecialchars($n['shortname']) ?></b></td>
                <td style="font-size:12.5px;color:var(--text-secondary);"><?= htmlspecialchars($n['ip_address'] ?? '—') ?></td>
                <td><?= htmlspecialchars($n['api_port'] ?? '8728') ?></td>
                <td style="font-size:12.5px;"><?= htmlspecialchars($n['wan_interface'] ?? '—') ?></td>
                <td style="font-size:12.5px;"><?= htmlspecialchars($n['ports'] ?? '1812') ?></td>
                <td>
                    <?php if ($n['status']): ?>
                        <span class="em-pill on"><i class="fa fa-circle" style="font-size:6px;"></i> Active</span>
                    <?php else: ?>
                        <span class="em-pill off"><i class="fa fa-circle" style="font-size:6px;"></i> Disabled</span>
                    <?php endif; ?>
                </td>
                <td>
                    <div class="em-acts">
                        <?php if (canEdit('nas')): ?>
                        <button class="em-ib edit" title="Edit device"
                            onclick='openEntityModal(<?= json_encode($data, $jsonFlags) ?>)'>
                            <i class="fa fa-pen"></i>
                        </button>
                        <form method="post" style="margin:0;">
                            <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                            <button type="submit" name="toggle_nas" class="em-ib power" title="Toggle status">
                                <i class="fa fa-power-off"></i>
                            </button>
                            <?php echo csrf_field(); ?>
                        </form>
                        <?php endif; ?>
                        <?php if (canDelete('nas')): ?>
                        <form method="post" style="margin:0;"
                            onsubmit='return confirm(<?= json_encode('Delete NAS device "' . ($n['shortname'] ?? '') . '"? This cannot be undone.', $jsonFlags) ?>)'>
                            <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                            <button type="submit" name="delete_nas" class="em-ib del" title="Delete device">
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

</div><!-- /em-wrap -->
</div><!-- /main -->

<!-- ══════════════ ADD / EDIT MODAL ══════════════ -->
<div class="em-modal" id="nasModal" onclick="if(event.target===this)closeEntityModal()">
    <div class="em-modal-box">
        <div class="em-modal-head">
            <h3><i class="fa fa-server" style="color:var(--ds-accent);"></i> <span id="nasModalTitle">Add New Device</span></h3>
            <button class="em-modal-x" onclick="closeEntityModal()" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="nas.php" id="nasForm">
            <div class="em-modal-body">
                <input type="hidden" name="id" id="f_id" value="0">

                <div class="em-sec">Device Identity</div>
                <div class="em-row2">
                    <div class="em-field">
                        <label>Device Name <span class="req">*</span></label>
                        <input type="text" name="shortname" id="f_shortname" class="em-inp" required maxlength="32" placeholder="e.g. MikroTik-HQ">
                    </div>
                    <div class="em-field">
                        <label>NAS IP / RADIUS Client IP <span class="req">*</span></label>
                        <input type="text" name="nasname" id="f_nasname" class="em-inp" required maxlength="128" placeholder="192.168.1.1">
                    </div>
                </div>
                <div class="em-row3">
                    <div class="em-field">
                        <label>MikroTik API IP</label>
                        <input type="text" name="ip_address" id="f_ip_address" class="em-inp" maxlength="50" placeholder="Same as NAS IP">
                    </div>
                    <div class="em-field">
                        <label>Status</label>
                        <select name="status" id="f_status" class="em-inp" data-default="1">
                            <option value="1">Active</option>
                            <option value="0">Disabled</option>
                        </select>
                    </div>
                    <div class="em-field">
                        <label>WAN Interface</label>
                        <input type="text" name="wan_interface" id="f_wan_interface" class="em-inp" maxlength="64" placeholder="ether1 / pppoe-out1">
                    </div>
                </div>

                <div class="em-sec">RADIUS Settings</div>
                <div class="em-row2">
                    <div class="em-field">
                        <label>RADIUS Secret <span class="req">*</span></label>
                        <div class="em-pass">
                            <input type="password" name="secret" id="f_secret" class="em-inp" maxlength="60" placeholder="••••••••" autocomplete="new-password">
                            <button type="button" class="em-pass-eye" onclick="emTogglePass('f_secret',this)"><i class="fa fa-eye"></i></button>
                        </div>
                        <div class="em-hint">Required when adding. On edit, leave blank to keep the current secret.</div>
                    </div>
                    <div class="em-field">
                        <label>RADIUS Port</label>
                        <input type="number" name="ports" id="f_ports" class="em-inp" data-default="1812" min="1" max="65535">
                    </div>
                </div>

                <div class="em-sec">MikroTik API Settings</div>
                <div class="em-row3">
                    <div class="em-field">
                        <label>API Username</label>
                        <input type="text" name="api_user" id="f_api_user" class="em-inp" maxlength="50" placeholder="admin" autocomplete="off">
                    </div>
                    <div class="em-field">
                        <label>API Password</label>
                        <div class="em-pass">
                            <input type="password" name="api_pass" id="f_api_pass" class="em-inp" maxlength="50" placeholder="••••••••" autocomplete="new-password">
                            <button type="button" class="em-pass-eye" onclick="emTogglePass('f_api_pass',this)"><i class="fa fa-eye"></i></button>
                        </div>
                    </div>
                    <div class="em-field">
                        <label>API Port</label>
                        <input type="number" name="api_port" id="f_api_port" class="em-inp" data-default="8728" min="1" max="65535">
                    </div>
                </div>

                <div class="em-sec">SNMP Settings</div>
                <div class="em-row2">
                    <div class="em-field">
                        <label>SNMP Community</label>
                        <input type="text" name="snmp_community" id="f_snmp_community" class="em-inp" data-default="public" maxlength="100">
                    </div>
                    <div class="em-field">
                        <label>SNMP Version</label>
                        <select name="snmp_version" id="f_snmp_version" class="em-inp" data-default="2c">
                            <option value="1">v1</option>
                            <option value="2c">v2c</option>
                            <option value="3">v3</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="em-modal-foot">
                <button type="submit" name="save_nas" class="btn btn-primary" id="nasSaveBtn">
                    <i class="fa fa-plus"></i> Add Device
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
    'modal'     => 'nasModal',
    'form'      => 'nasForm',
    'title'     => 'nasModalTitle',
    'save'      => 'nasSaveBtn',
    'fields'    => [
        'shortname' => 'f_shortname', 'nasname' => 'f_nasname', 'ip_address' => 'f_ip_address',
        'status' => 'f_status', 'wan_interface' => 'f_wan_interface', 'secret' => 'f_secret',
        'ports' => 'f_ports', 'api_user' => 'f_api_user', 'api_pass' => 'f_api_pass',
        'api_port' => 'f_api_port', 'snmp_community' => 'f_snmp_community', 'snmp_version' => 'f_snmp_version',
    ],
    'addTitle'  => 'Add New Device',
    'editTitle' => 'Edit Device: ',
    'labelKey'  => 'shortname',
    'addLabel'  => '<i class="fa fa-plus"></i> Add Device',
    'editLabel' => '<i class="fa fa-floppy-disk"></i> Update Device',
    'focus'          => 'f_shortname',
    'table'          => 'nasTable',
    'optionalOnEdit' => ['secret'],
    'defaults'       => [],
]);
?>

<?php if ($form): ?>
<script>
/* Save failed — reopen the popup with what the user typed (or ?edit=N). */
document.addEventListener('DOMContentLoaded', function () {
    openEntityModal(<?= json_encode($form, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
});
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
