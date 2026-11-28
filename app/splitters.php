<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/entity_modal.php';
csrf_verify();

requireView('splitters');

$active     = "splitters";
$page_title = "Splitter Management";

$msg      = '';
$msg_type = 'success';
$form     = null;

/* OLTs for the dropdown */
$olts = [];
$or = $conn->query("SELECT id, name FROM olts ORDER BY name");
while ($o = $or->fetch_assoc()) $olts[] = $o;

/* ══════════════════════════════════════════════════════════
   SAVE (add or update) — one handler, id 0 = create
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['save_splitter'])) {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) { requireEdit('splitters'); } else { requireAdd('splitters'); }

    $olt_raw = trim($_POST['olt_id'] ?? '');
    $d = [
        'id'        => $id,
        'name'      => trim($_POST['name'] ?? ''),
        'olt_id'    => $olt_raw !== '' && ctype_digit($olt_raw) ? (int)$olt_raw : null,
        'latitude'  => trim($_POST['latitude'] ?? ''),
        'longitude' => trim($_POST['longitude'] ?? ''),
        'ratio'     => trim($_POST['ratio'] ?? ''),
    ];
    $form = $d;

    $fail = null;
    if ($d['name'] === '') {
        $fail = 'Splitter Name is required.';
    } else {
        $chk = $conn->prepare("SELECT id FROM splitters WHERE name=? AND id <> ? LIMIT 1");
        $chk->bind_param('si', $d['name'], $id);
        $chk->execute();
        if ($chk->get_result()->fetch_assoc()) {
            $fail = 'A splitter named ' . $d['name'] . ' already exists. Pick a different name.';
        }
    }

    if ($fail === null) {
        $cols = [
            'name' => [$d['name'], 's'],
            'olt_id' => [$d['olt_id'], 'i'],
            'latitude' => [$d['latitude'], 's'],
            'longitude' => [$d['longitude'], 's'],
            'ratio' => [$d['ratio'], 's'],
        ];
        if ($id > 0) {
            $sql = 'UPDATE splitters SET ' . implode(', ', array_map(function ($k) { return "$k=?"; }, array_keys($cols))) . ' WHERE id=?';
            $cols['__id'] = [$id, 'i'];
            $act = 'updated';
        } else {
            /* Let the column default to NULL rather than binding null as an int. */
            if ($d['olt_id'] === null) unset($cols['olt_id']);
            $sql = 'INSERT INTO splitters (' . implode(', ', array_keys($cols)) . ') VALUES ('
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
                header('Location: splitters.php?ok=' . $act);
                exit;
            }
            $fail = 'Could not save the splitter: ' . $stmt->error;
        }
    }

    $msg = $fail;
    $msg_type = 'danger';
}

/* ══════════════════════════════════════════════════════════
   DELETE (POST + CSRF — was a GET link before)
   ═════════════════════════════════════════════════════════ */
if (isset($_POST['delete_splitter'])) {
    requireDelete('splitters');
    $id = (int)($_POST['id'] ?? 0);

    $used = 0;
    $hasCol = $conn->query("SHOW COLUMNS FROM customers LIKE 'splitter_id'")->num_rows > 0;
    if ($hasCol) {
        $used = (int)($conn->query("SELECT COUNT(*) c FROM customers WHERE splitter_id=$id")->fetch_assoc()['c'] ?? 0);
    }
    if ($used > 0) {
        header('Location: splitters.php?err=inuse&n=' . $used);
        exit;
    }
    $conn->query("DELETE FROM splitters WHERE id=$id");
    header('Location: splitters.php?ok=deleted');
    exit;
}

/* Flash messages — never clobber a save error */
if ($msg === '') {
    if (isset($_GET['ok'])) {
        $map = ['added' => 'Splitter added successfully.', 'updated' => 'Splitter updated successfully.', 'deleted' => 'Splitter deleted.'];
        $msg = $map[$_GET['ok']] ?? 'Done.';
    } elseif (isset($_GET['err'])) {
        $msg_type = 'danger';
        $msg = $_GET['err'] === 'inuse'
            ? 'This splitter still has ' . (int)($_GET['n'] ?? 0) . ' customer(s) attached. Move them first.'
            : 'Could not complete that action. Please try again.';
    }
}

/* ── Data ── */
$rows = [];
$res = $conn->query("SELECT s.*, o.name AS olt_name FROM splitters s LEFT JOIN olts o ON s.olt_id=o.id ORDER BY s.name");
while ($r = $res->fetch_assoc()) $rows[] = $r;

/* ?edit=N opens the popup prefilled (used by legacy splitter_edit.php) */
if (!$form && isset($_GET['edit']) && canEdit('splitters')) {
    $eid = (int)$_GET['edit'];
    foreach ($rows as $s) {
        if ((int)$s['id'] === $eid) {
            $form = [
                'id' => (int)$s['id'], 'name' => $s['name'] ?? '',
                'olt_id' => $s['olt_id'] !== null ? (int)$s['olt_id'] : '',
                'latitude' => $s['latitude'] ?? '', 'longitude' => $s['longitude'] ?? '',
                'ratio' => $s['ratio'] ?? '',
            ];
            break;
        }
    }
}

$total = count($rows);
$linked = 0; $withCoords = 0;
foreach ($rows as $s) {
    if ($s['olt_id'] !== null) $linked++;
    if (($s['latitude'] ?? '') !== '' && ($s['longitude'] ?? '') !== '') $withCoords++;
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
            <h2><i class="fa fa-split" style="color:var(--ds-violet);"></i> Splitter Management</h2>
            <p>Optical splitters, their parent OLT and where they sit on the map.</p>
        </div>
        <div class="em-head-acts">
            <?php if (canAdd('splitters')): ?>
            <button class="btn btn-primary" onclick="openEntityModal()">
                <i class="fa fa-plus"></i> Add New Splitter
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
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-violet) 12%, transparent);color:var(--ds-violet);"><i class="fa fa-split"></i></div>
            <div><div class="em-stat-val"><?= $total ?></div><div class="em-stat-lbl">Total Splitters</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-success) 12%, transparent);color:var(--ds-success);"><i class="fa fa-link"></i></div>
            <div><div class="em-stat-val"><?= $linked ?></div><div class="em-stat-lbl">Linked to OLT</div></div>
        </div>
        <div class="em-stat">
            <div class="em-stat-ic" style="background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand);"><i class="fa fa-location-dot"></i></div>
            <div><div class="em-stat-val"><?= $withCoords ?></div><div class="em-stat-lbl">With Coordinates</div></div>
        </div>
    </div>

    <div class="em-card">
        <div class="em-card-head">
            <h3><i class="fa fa-list" style="color:var(--ds-violet);"></i> Splitter List</h3>
            <div class="spacer em-search">
                <i class="fa fa-magnifying-glass"></i>
                <input type="text" id="splitterSearch" placeholder="Search name, OLT, ratio…" oninput="emFilterRows(this.value)">
            </div>
        </div>
        <div style="overflow-x:auto;">
        <table class="em-table" id="splitterTable">
            <thead>
            <tr>
                <th style="width:55px;">#</th>
                <th>Name</th>
                <th>OLT</th>
                <th>Ratio</th>
                <th>Latitude</th>
                <th>Longitude</th>
                <th style="width:90px;text-align:right;">Action</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
            <tr><td colspan="7" style="text-align:center;padding:34px;color:var(--text-muted);">
                <i class="fa fa-split" style="font-size:30px;display:block;margin-bottom:10px;color:var(--ds-line-strong);"></i>
                No splitters yet. Click <strong>Add New Splitter</strong> to create one.
            </td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $s):
                $search = strtolower(($s['name'] ?? '') . ' ' . ($s['olt_name'] ?? '') . ' '
                        . ($s['ratio'] ?? '') . ' ' . ($s['latitude'] ?? '') . ' ' . ($s['longitude'] ?? ''));
                $data = [
                    'id' => (int)$s['id'], 'name' => $s['name'] ?? '',
                    'olt_id' => $s['olt_id'] !== null ? (string)$s['olt_id'] : '',
                    'latitude' => $s['latitude'] ?? '', 'longitude' => $s['longitude'] ?? '',
                    'ratio' => $s['ratio'] ?? '',
                ];
                $jsonFlags = JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP;
            ?>
            <tr data-search="<?= htmlspecialchars($search) ?>">
                <td style="color:var(--text-muted);font-size:12px;"><?= (int)$s['id'] ?></td>
                <td><b><?= htmlspecialchars($s['name']) ?></b></td>
                <td>
                    <?php if ($s['olt_name']): ?>
                        <span class="em-code"><?= htmlspecialchars($s['olt_name']) ?></span>
                    <?php else: ?>
                        <span style="color:var(--text-muted);">—</span>
                    <?php endif; ?>
                </td>
                <td style="font-size:12.5px;"><?= htmlspecialchars($s['ratio'] ?? '—') ?></td>
                <td style="font-size:12.5px;color:var(--text-secondary);"><?= htmlspecialchars($s['latitude'] ?? '—') ?></td>
                <td style="font-size:12.5px;color:var(--text-secondary);"><?= htmlspecialchars($s['longitude'] ?? '—') ?></td>
                <td>
                    <div class="em-acts">
                        <?php if (canEdit('splitters')): ?>
                        <button class="em-ib edit" title="Edit splitter"
                            onclick='openEntityModal(<?= json_encode($data, $jsonFlags) ?>)'>
                            <i class="fa fa-pen"></i>
                        </button>
                        <?php endif; ?>
                        <?php if (canDelete('splitters')): ?>
                        <form method="post" style="margin:0;"
                            onsubmit='return confirm(<?= json_encode('Delete splitter "' . ($s['name'] ?? '') . '"? This cannot be undone.', $jsonFlags) ?>)'>
                            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                            <button type="submit" name="delete_splitter" class="em-ib del" title="Delete splitter">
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
<div class="em-modal" id="splitterModal" onclick="if(event.target===this)closeEntityModal()">
    <div class="em-modal-box">
        <div class="em-modal-head">
            <h3><i class="fa fa-split" style="color:var(--ds-violet);"></i> <span id="splitterModalTitle">Add New Splitter</span></h3>
            <button class="em-modal-x" onclick="closeEntityModal()" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="splitters.php" id="splitterForm">
            <div class="em-modal-body">
                <input type="hidden" name="id" id="f_id" value="0">

                <div class="em-sec">Splitter Details</div>
                <div class="em-row2">
                    <div class="em-field">
                        <label>Splitter Name <span class="req">*</span></label>
                        <input type="text" name="name" id="f_name" class="em-inp" required maxlength="50" placeholder="e.g. SPL-KTM-01">
                    </div>
                    <div class="em-field">
                        <label>Parent OLT</label>
                        <select name="olt_id" id="f_olt_id" class="em-inp" data-default="">
                            <option value="">— No OLT —</option>
                            <?php foreach ($olts as $o): ?>
                            <option value="<?= (int)$o['id'] ?>"><?= htmlspecialchars($o['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="em-row3">
                    <div class="em-field">
                        <label>Ratio</label>
                        <input type="text" name="ratio" id="f_ratio" class="em-inp" maxlength="10" placeholder="1:8 / 1:16">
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
            </div>
            <div class="em-modal-foot">
                <button type="submit" name="save_splitter" class="btn btn-primary" id="splitterSaveBtn">
                    <i class="fa fa-plus"></i> Add Splitter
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
    'modal'     => 'splitterModal',
    'form'      => 'splitterForm',
    'title'     => 'splitterModalTitle',
    'save'      => 'splitterSaveBtn',
    'fields'    => [
        'name' => 'f_name', 'olt_id' => 'f_olt_id', 'ratio' => 'f_ratio',
        'latitude' => 'f_latitude', 'longitude' => 'f_longitude',
    ],
    'addTitle'  => 'Add New Splitter',
    'editTitle' => 'Edit Splitter: ',
    'labelKey'  => 'name',
    'addLabel'  => '<i class="fa fa-plus"></i> Add Splitter',
    'editLabel' => '<i class="fa fa-floppy-disk"></i> Update Splitter',
    'focus'     => 'f_name',
    'table'     => 'splitterTable',
]);
?>

<?php if ($form): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    openEntityModal(<?= json_encode($form, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>);
});
</script>
<?php endif; ?>

<?php include 'includes/footer.php'; ?>
