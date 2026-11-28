<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

/* Superadmin, or anyone granted the "roles" module */
if (!isSuperAdmin() && !canView('roles')) {
    http_response_code(403);
    include 'includes/header.php';
    include 'includes/sidebar.php';
    include 'includes/topbar.php';
    echo '<div class="main" role="main"><div style="display:flex;align-items:center;justify-content:center;height:60vh;">
        <div style="text-align:center;">
            <i class="fa fa-lock" style="font-size:48px;color:var(--ds-danger);margin-bottom:16px;display:block;"></i>
            <h3 style="color:var(--text-primary);">Access Denied</h3>
            <p style="color:var(--text-muted);">You do not have permission to manage role templates.</p>
            <a href="admin.php" class="btn btn-primary" style="margin-top:12px;">Back to Admin Users</a>
        </div></div></div>';
    include 'includes/footer.php';
    exit;
}

$page_title = "Role Templates";
$active     = "admin";

require_once __DIR__ . '/includes/permission_ui.php';

/* ── Catalogue-derived flat map: key => [label, icon, color] ──
   Built from includes/permissions_catalogue.php so this page can never drift
   from admin.php again (it previously knew 15 modules vs admin.php's 17). */
$ALL_MODULES = [];
foreach (isp_perm_catalogue()['groups'] as $g) {
    foreach ($g['items'] as $it) {
        $ALL_MODULES[$it['key']] = [$it['label'], $g['icon'], $g['color']];
    }
}

$msg = ''; $msg_type = '';

/* ── SAVE ROLE (add or update) ── */
if (isset($_POST['save_role'])) {
    $role_id   = (int)($_POST['role_id'] ?? 0);
    if ($role_id > 0 && !canEdit('roles')) die('Permission denied');
    if ($role_id <= 0 && !canAdd('roles')) die('Permission denied');
    $name      = trim($_POST['role_name']);
    $desc      = trim($_POST['role_desc']);
    $color     = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['color']) ? $_POST['color'] : '#3b82f6';
    $icon      = preg_replace('/[^a-z0-9\-]/', '', $_POST['role_icon'] ?? 'fa-user-gear');
    $cashdesk  = isset($_POST['cashdesk']) ? 1 : 0;

    /* System role carried by this template */
    $base_role = strtolower(trim($_POST['base_role'] ?? 'support'));
    if (!in_array($base_role, ['superadmin', 'manager', 'support'], true)) $base_role = 'support';
    /* Only a superadmin may mint a superadmin-producing template */
    if ($base_role === 'superadmin' && !isSuperAdmin()) $base_role = 'manager';

    if (!$name) { $msg = 'Role name is required.'; $msg_type = 'danger'; goto SHOW; }

    /* 5 verbs + tabs + actions, shared with admin.php */
    $perms_json = $conn->real_escape_string(isp_perm_build_from_post());
    $name_s = $conn->real_escape_string($name);
    $desc_s = $conn->real_escape_string($desc);
    $color_s = $conn->real_escape_string($color);
    $icon_s  = $conn->real_escape_string('fa-' . ltrim($icon, 'fa-'));
    $base_s  = $conn->real_escape_string($base_role);

    if ($role_id > 0) {
        $existing = $conn->query("SELECT name, is_system FROM admin_roles WHERE id=$role_id")->fetch_assoc();
        if (!$existing) { $msg = 'Role not found.'; $msg_type = 'danger'; goto SHOW; }
        /* System templates keep their name — they are referenced by seed logic */
        $name_clause = $existing['is_system'] ? '' : "name='$name_s', ";
        $shown = $existing['is_system'] ? $existing['name'] : $name;
        $conn->query("UPDATE admin_roles SET {$name_clause}description='$desc_s', color='$color_s', icon='$icon_s', base_role='$base_s', permissions='$perms_json' WHERE id=$role_id");
        $msg = "Role <strong>" . htmlspecialchars($shown) . "</strong> updated successfully.";
    } else {
        $conn->query("INSERT INTO admin_roles (name,description,color,icon,base_role,permissions,is_system) VALUES ('$name_s','$desc_s','$color_s','$icon_s','$base_s','$perms_json',0)");
        $role_id = $conn->insert_id;
        $msg = "Role <strong>" . htmlspecialchars($name) . "</strong> created successfully.";
    }
    $msg_type = 'success';
}

/* ── DELETE ROLE ── */
if (isset($_GET['del'])) {
    if (!canDelete('roles')) die('Permission denied');
    $id = (int)$_GET['del'];
    $row = $conn->query("SELECT name, is_system FROM admin_roles WHERE id=$id")->fetch_assoc();
    if (!$row) { $msg = 'Role not found.'; $msg_type = 'danger'; }
    elseif ($row['is_system']) { $msg = 'System roles cannot be deleted.'; $msg_type = 'danger'; }
    else {
        $conn->query("DELETE FROM admin_roles WHERE id=$id");
        $msg = "Role <strong>" . htmlspecialchars($row['name']) . "</strong> deleted.";
        $msg_type = 'success';
    }
}

/* ── APPLY ROLE TO ADMIN (AJAX) ── */
if (isset($_POST['apply_role'])) {
    header('Content-Type: application/json');

    $admin_id = (int)($_POST['admin_id'] ?? 0);
    $r_id     = (int)($_POST['r_id'] ?? 0);

    /* Applying a template rewrites another admin's permissions — that is an
       edit of admin_users, not a read of roles. */
    if (!isSuperAdmin() && !canEdit('roles') && !canEdit('admin_users')) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'msg' => 'You do not have permission to change admin permissions.']);
        exit;
    }
    if ($admin_id <= 0 || $r_id <= 0) {
        echo json_encode(['status' => 'error', 'msg' => 'Missing admin or role.']);
        exit;
    }

    $target = $conn->query("SELECT id, username, role FROM admins WHERE id=$admin_id")->fetch_assoc();
    if (!$target) {
        echo json_encode(['status' => 'error', 'msg' => 'Admin not found.']);
        exit;
    }
    /* Never let a template demote or rewrite a superadmin unless you are one */
    if ($target['role'] === 'superadmin' && !isSuperAdmin()) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'msg' => 'Only a Super Admin can modify a Super Admin account.']);
        exit;
    }

    $rrow = $conn->query("SELECT name, base_role, permissions FROM admin_roles WHERE id=$r_id")->fetch_assoc();
    if (!$rrow) {
        echo json_encode(['status' => 'error', 'msg' => 'Role template not found.']);
        exit;
    }

    $base_role = $rrow['base_role'] ?: 'support';
    if (!in_array($base_role, ['superadmin', 'manager', 'support'], true)) $base_role = 'support';
    /* A non-superadmin can never grant superadmin through a template */
    if ($base_role === 'superadmin' && !isSuperAdmin()) $base_role = 'manager';

    $perms = $conn->real_escape_string($rrow['permissions']);
    $role_s = $conn->real_escape_string($base_role);
    $conn->query("UPDATE admins SET permissions='$perms', role_id=$r_id, role='$role_s' WHERE id=$admin_id");

    /* Clear cached permissions if applying to your own account */
    if ($admin_id == $USER_ID) unset($_SESSION['permissions_loaded']);

    echo json_encode([
        'status'    => 'ok',
        'role'      => $base_role,
        'template'  => $rrow['name'],
        'username'  => $target['username'],
    ]);
    exit;
}

SHOW:
/* ── Fetch all roles ── */
$roles_res = $conn->query("SELECT * FROM admin_roles ORDER BY is_system DESC, name ASC");
$roles = [];
while ($r = $roles_res->fetch_assoc()) $roles[] = $r;

/* ── Fetch admins for apply-role panel ── */
$admins_res = $conn->query("
    SELECT a.id, a.username, a.role, a.role_id, ar.name AS role_template_name
    FROM admins a
    LEFT JOIN admin_roles ar ON a.role_id = ar.id
    ORDER BY a.role, a.username
");
$admins = [];
while ($a = $admins_res->fetch_assoc()) $admins[] = $a;

/* Role being edited */
$edit_role = null;
if (isset($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    /* MySQLi may hand back the id as a string — compare loosely or the form
       silently stays closed and the page looks like "Edit does nothing". */
    foreach ($roles as $r) { if ((int)$r['id'] === $eid) { $edit_role = $r; break; } }
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>
/* ── Role page specific ── */
.roles-wrap { max-width:1300px; }

/* Role cards grid */
.role-cards {
    display:grid;
    grid-template-columns:repeat(auto-fill, minmax(300px, 1fr));
    gap:16px;
    margin-bottom:24px;
}

.role-card {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:14px;
    overflow:hidden;
    transition:transform 0.2s, box-shadow 0.2s;
    box-shadow:var(--ds-shadow-sm);
}

.role-card:hover { transform:translateY(-2px); box-shadow:var(--ds-shadow-md); }

.role-card-top {
    padding:18px 20px;
    display:flex;
    align-items:flex-start;
    gap:14px;
}

.role-card-icon {
    width:46px; height:46px;
    border-radius:12px;
    display:flex; align-items:center; justify-content:center;
    font-size:18px; color:var(--ds-ink-inverse);
    flex-shrink:0;
}

.role-card-info { flex:1; min-width:0; }
.role-card-name { font-size:15px; font-weight:700; color:var(--ds-ink); margin-bottom:3px; }
.role-card-desc { font-size:12px; color:var(--ds-ink-3); line-height:1.4; }

.role-card-badges {
    display:flex;
    gap:5px;
    flex-wrap:wrap;
    padding:0 20px 14px;
}

.role-module-badge {
    display:inline-flex; align-items:center; gap:4px;
    padding:3px 8px;
    border-radius:20px;
    font-size:10px;
    font-weight:600;
    background:color-mix(in srgb, var(--ds-accent) 10%, transparent);
    color:var(--ds-brand);
    border:1px solid color-mix(in srgb, var(--ds-accent) 18%, transparent);
}

.role-module-badge.edit-perm { background:color-mix(in srgb, var(--ds-success) 10%, transparent); color:var(--ds-success); border-color:color-mix(in srgb, var(--ds-success) 20%, transparent); }
.role-module-badge.view-only { background:color-mix(in srgb, var(--ds-ink-3) 10%, transparent); color:var(--ds-ink-3); border-color:color-mix(in srgb, var(--ds-ink-3) 18%, transparent); }

.role-card-actions {
    padding:12px 20px;
    border-top:1px solid var(--ds-line);
    display:flex;
    gap:8px;
    background:var(--ds-table-stripe);
}

/* Module permission grid in form */
.perm-grid {
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:8px;
}

.perm-row {
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:9px 14px;
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:9px;
    gap:10px;
    transition:background 0.12s;
}

.perm-row:hover { background:var(--ds-table-hover); }

.perm-module-label {
    display:flex;
    align-items:center;
    gap:9px;
    font-size:12.5px;
    font-weight:500;
    color:var(--ds-ink);
    flex:1;
}

.perm-module-label i { width:15px; text-align:center; font-size:13px; }

.perm-toggles {
    display:flex;
    gap:8px;
    align-items:center;
    flex-shrink:0;
}

.perm-check-wrap {
    display:flex;
    flex-direction:column;
    align-items:center;
    gap:2px;
}

.perm-check-wrap label {
    font-size:9px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:0.4px;
    color:var(--ds-ink-3);
}

.perm-toggle {
    position:relative;
    width:38px; height:20px;
    display:inline-block;
}

.perm-toggle input { opacity:0; width:0; height:0; }

.perm-slider {
    position:absolute;
    inset:0;
    border-radius:20px;
    background:var(--ds-line-strong);
    cursor:pointer;
    transition:0.25s;
}

.perm-slider::before {
    content:'';
    position:absolute;
    width:14px; height:14px;
    left:3px; top:3px;
    background:var(--ds-surface);
    border-radius:50%;
    transition:0.25s;
}

.perm-toggle input:checked + .perm-slider { background:var(--ds-accent); }
.perm-toggle.edit-toggle input:checked + .perm-slider { background:var(--ds-success); }
.perm-toggle input:checked + .perm-slider::before { transform:translateX(18px); }

/* Apply role section */
.apply-table-wrap { overflow-x:auto; }

.role-pill {
    display:inline-flex; align-items:center; gap:6px;
    padding:3px 10px;
    border-radius:20px;
    font-size:11px;
    font-weight:600;
    color:var(--ds-ink-inverse);
}

/* Slide-in form panel */
.role-form-panel {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:16px;
    margin-bottom:24px;
    overflow:hidden;
    box-shadow:var(--ds-shadow-md);
}

.rfp-head {
    padding:16px 22px;
    border-bottom:1px solid var(--ds-line);
    display:flex;
    align-items:center;
    justify-content:space-between;
    background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 8%, transparent), transparent);
}

.rfp-head h3 { margin:0; font-size:15px; color:var(--ds-ink); }
</style>
<?= isp_perm_ui_css() ?>

<div class="main" role="main">
<div class="roles-wrap">

<!-- Page header -->
<div class="form-page-header" style="margin-bottom:20px;">
    <div>
        <h2 style="margin:0;font-size:20px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-shield-halved" style="color:var(--ds-violet);"></i> Role Templates
        </h2>
        <p style="color:var(--text-muted);margin:4px 0 0;font-size:13px;">
            Define permission presets and apply them to admin users in one click.
        </p>
    </div>
    <div style="display:flex;gap:10px;">
        <button class="btn btn-primary" onclick="toggleForm(true)" id="btnNewRole">
            <i class="fa fa-plus"></i> New Role
        </button>
        <a href="admin.php" class="btn btn-secondary">
            <i class="fa fa-users-gear"></i> Admin Users
        </a>
    </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msg_type ?>" style="margin-bottom:16px;padding:11px 16px;border-radius:10px;
    background:<?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 10%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 10%, transparent)' ?>;
    border:1px solid <?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 30%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 30%, transparent)' ?>;
    color:<?= $msg_type === 'success' ? 'var(--ds-success)' : 'var(--ds-danger)' ?>;font-size:13.5px;display:flex;align-items:center;gap:10px;">
    <i class="fa fa-<?= $msg_type === 'success' ? 'check-circle' : 'circle-exclamation' ?>"></i>
    <?= $msg ?>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════════════
     CREATE / EDIT ROLE FORM
══════════════════════════════════════════ -->
<div class="role-form-panel" id="roleFormPanel" style="display:<?= $edit_role ? 'block' : 'none' ?>;">
    <div class="rfp-head">
        <h3>
            <i class="fa fa-<?= $edit_role ? 'pen-to-square' : 'plus-circle' ?>" style="color:var(--ds-accent);margin-right:8px;"></i>
            <span id="formTitle"><?= $edit_role ? 'Edit Role: ' . htmlspecialchars($edit_role['name']) : 'Create New Role' ?></span>
        </h3>
        <button class="btn btn-secondary" style="padding:5px 12px;font-size:12px;" onclick="toggleForm(false)">
            <i class="fa fa-xmark"></i> Cancel
        </button>
    </div>

    <form method="post" id="roleForm" style="padding:20px;">
        <input type="hidden" name="role_id" id="fRoleId" value="<?= $edit_role['id'] ?? 0 ?>">

        <!-- Basic info row -->
        <div style="display:grid;grid-template-columns:1fr 1fr 180px 140px 140px;gap:14px;margin-bottom:20px;">
            <div class="form-field">
                <label><i class="fa fa-tag"></i> Role Name <span class="req">*</span></label>
                <input type="text" name="role_name" id="fName" class="finput"
                    value="<?= htmlspecialchars($edit_role['name'] ?? '') ?>"
                    placeholder="e.g. Support Staff" required>
            </div>
            <div class="form-field">
                <label><i class="fa fa-align-left"></i> Description</label>
                <input type="text" name="role_desc" id="fDesc" class="finput"
                    value="<?= htmlspecialchars($edit_role['description'] ?? '') ?>"
                    placeholder="What can this role do?">
            </div>
            <div class="form-field">
                <label><i class="fa fa-user-shield"></i> Admin Role <span class="req">*</span></label>
                <select name="base_role" id="fBaseRole" class="finput" required
                    title="System role this template grants when applied">
                    <?php
                    $__br = $edit_role['base_role'] ?? 'support';
                    foreach ([
                        'support'    => 'Support',
                        'manager'    => 'Manager',
                        'superadmin' => 'Super Admin',
                    ] as $__bv => $__bl):
                        /* Only a superadmin may create a superadmin template */
                        if ($__bv === 'superadmin' && !isSuperAdmin()) continue;
                    ?>
                    <option value="<?= $__bv ?>" <?= $__br === $__bv ? 'selected' : '' ?>><?= $__bl ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label><i class="fa fa-palette"></i> Badge Color</label>
                <div style="display:flex;align-items:center;gap:8px;">
                    <input type="color" name="color" id="fColor"
                        value="<?= htmlspecialchars($edit_role['color'] ?? '#3b82f6') ?>"
                        style="width:40px;height:34px;border:1.5px solid var(--border-color);border-radius:7px;cursor:pointer;padding:2px;">
                    <input type="text" id="fColorText"
                        value="<?= htmlspecialchars($edit_role['color'] ?? '#3b82f6') ?>"
                        style="flex:1;" class="finput" maxlength="7" placeholder="#3b82f6"
                        oninput="document.getElementById('fColor').value=this.value">
                </div>
            </div>
            <div class="form-field">
                <label><i class="fa fa-icons"></i> Icon (FA class)</label>
                <div style="display:flex;align-items:center;gap:8px;">
                    <div id="iconPreview" style="width:34px;height:34px;border-radius:7px;background:var(--bg-table-row);
                        display:flex;align-items:center;justify-content:center;border:1.5px solid var(--border-color);">
                        <i class="fa <?= htmlspecialchars($edit_role['icon'] ?? 'fa-user-gear') ?>" id="iconPreviewI"></i>
                    </div>
                    <input type="text" name="role_icon" id="fIcon" class="finput"
                        value="<?= htmlspecialchars(ltrim($edit_role['icon'] ?? 'fa-user-gear', 'fa-')) ?>"
                        placeholder="user-gear"
                        oninput="document.getElementById('iconPreviewI').className='fa fa-'+this.value">
                </div>
            </div>
        </div>

        <!-- Cashdesk toggle -->
        <div style="margin-bottom:18px;padding:12px 16px;background:var(--bg-table-row);border-radius:10px;border:1px solid var(--border-color);display:flex;align-items:center;gap:14px;">
            <label class="perm-toggle">
                <input type="checkbox" name="cashdesk" id="fCashdesk"
                    <?= !empty(json_decode($edit_role['permissions'] ?? '{}', true)['cashdesk']) ? 'checked' : '' ?>>
                <span class="perm-slider"></span>
            </label>
            <div>
                <div style="font-size:13px;font-weight:600;color:var(--text-primary);">
                    <i class="fa fa-cash-register" style="color:var(--ds-success);margin-right:6px;"></i> Cash Desk Access
                </div>
                <div style="font-size:11px;color:var(--text-muted);">Allow this role to process payments and manage cash desk</div>
            </div>
        </div>

        <?php
        $edit_modules = []; $edit_tabs = null; $edit_actions = null;
        if ($edit_role) {
            $ep = json_decode($edit_role['permissions'], true) ?: [];
            $edit_modules = $ep['modules'] ?? [];
            $edit_tabs    = array_key_exists('tabs', $ep) ? $ep['tabs'] : null;
            $edit_actions = array_key_exists('actions', $ep) ? $ep['actions'] : null;
        }
        /* legacy defaults mirror auth.php */
        $tabs_existing = is_array($edit_tabs)
            ? $edit_tabs
            : array_fill_keys(array_column(isp_perm_catalogue()['tabs'], 'key'), 1);
        $legacy_act = !empty($edit_modules['customers']['edit']);
        $actions_existing = is_array($edit_actions)
            ? $edit_actions
            : array_fill_keys(array_column(isp_perm_catalogue()['actions'], 'key'), $legacy_act ? 1 : 0);
        ?>

        <!-- Page permissions grid -->
        <div style="margin-bottom:18px;">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
                <div style="font-size:13px;font-weight:700;color:var(--text-primary);">
                    <i class="fa fa-shield-halved" style="color:var(--ds-violet);margin-right:7px;"></i> Page Permissions
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="button" onclick="setAllPerms(1)"
                        style="padding:5px 12px;border-radius:7px;border:none;background:var(--ds-success-soft);color:var(--ds-success);font-size:12px;font-weight:600;cursor:pointer;">
                        <i class="fa fa-check-double"></i> Grant All
                    </button>
                    <button type="button" onclick="setAllPerms(0)"
                        style="padding:5px 12px;border-radius:7px;border:none;background:var(--ds-danger-soft);color:var(--ds-danger);font-size:12px;font-weight:600;cursor:pointer;">
                        <i class="fa fa-ban"></i> Revoke All
                    </button>
                    <button type="button" onclick="setAllViewOnly()"
                        style="padding:5px 12px;border-radius:7px;border:none;background:var(--ds-brand-soft);color:var(--ds-brand-active);font-size:12px;font-weight:600;cursor:pointer;">
                        <i class="fa fa-eye"></i> View Only
                    </button>
                </div>
            </div>
            <div class="pm-legend">V = View &nbsp;·&nbsp; A = Add &nbsp;·&nbsp; E = Edit &nbsp;·&nbsp; D = Delete &nbsp;·&nbsp; X = Export &nbsp;·&nbsp; <b>·</b> = not applicable</div>
            <?= renderModuleGrid('r', $edit_modules) ?>
        </div>

        <!-- Customer profile tabs -->
        <div style="margin-bottom:18px;">
            <div style="font-size:13px;font-weight:700;color:var(--text-primary);margin-bottom:10px;">
                <i class="fa fa-table-columns" style="color:var(--ds-info);margin-right:7px;"></i> Customer Profile Tabs
            </div>
            <?= renderToggleGrid('tabs', 'r', $tabs_existing) ?>
        </div>

        <!-- Customer actions -->
        <div style="margin-bottom:18px;">
            <div style="font-size:13px;font-weight:700;color:var(--text-primary);margin-bottom:10px;">
                <i class="fa fa-bolt" style="color:var(--ds-violet);margin-right:7px;"></i> Customer Actions
            </div>
            <?= renderToggleGrid('actions', 'r', $actions_existing) ?>
        </div>

        <div style="display:flex;gap:10px;">
            <button type="submit" name="save_role" class="btn btn-primary btn-lg">
                <i class="fa fa-floppy-disk"></i> Save Role
            </button>
            <button type="button" class="btn btn-secondary btn-lg" onclick="toggleForm(false)">
                <i class="fa fa-xmark"></i> Cancel
            </button>
        </div>
    <?php echo csrf_field(); ?>
</form>
</div>

<!-- ══════════════════════════════════════════
     ROLE CARDS
══════════════════════════════════════════ -->
<div class="role-cards">
<?php foreach ($roles as $role):
    $rp = json_decode($role['permissions'], true) ?: [];
    $mods = $rp['modules'] ?? [];
    $has_cashdesk = !empty($rp['cashdesk']);
    $view_count = 0; $edit_count = 0;
    foreach ($mods as $m) { if (!empty($m['view'])) $view_count++; if (!empty($m['edit'])) $edit_count++; }

    /* Tabs / actions counts (legacy roles default to all tabs + customers-edit actions) */
    $tab_count = (array_key_exists('tabs', $rp) && is_array($rp['tabs']))
        ? (int)array_sum(array_map('intval', $rp['tabs']))
        : count(isp_perm_catalogue()['tabs']);
    $legacy_act = !empty($mods['customers']['edit']);
    $act_count = (array_key_exists('actions', $rp) && is_array($rp['actions']))
        ? (int)array_sum(array_map('intval', $rp['actions']))
        : ($legacy_act ? count(isp_perm_catalogue()['actions']) : 0);

    /* Count admins using this template */
    $usage_res = $conn->query("SELECT COUNT(*) c FROM admins WHERE role_id=" . $role['id']);
    $usage_count = $usage_res ? $usage_res->fetch_assoc()['c'] : 0;

    $base_role  = $role['base_role'] ?? 'support';
    $br_meta    = [
        'superadmin' => ['Super Admin', '#6d28d9', 'fa-crown'],
        'manager'    => ['Manager',     '#0891b2', 'fa-user-tie'],
        'support'    => ['Support',     '#64748b', 'fa-headset'],
    ][$base_role] ?? ['Support', '#64748b', 'fa-headset'];
?>
<div class="role-card">
    <div class="role-card-top">
        <div class="role-card-icon" style="background:<?= htmlspecialchars($role['color']) ?>;">
            <i class="fa <?= htmlspecialchars($role['icon']) ?>"></i>
        </div>
        <div class="role-card-info">
            <div class="role-card-name">
                <?= htmlspecialchars($role['name']) ?>
                <?php if ($role['is_system']): ?>
                <span style="background:rgba(109,40,217,0.12);color:var(--ds-violet);padding:1px 7px;border-radius:10px;font-size:9px;font-weight:700;margin-left:4px;">SYSTEM</span>
                <?php endif; ?>
            </div>
            <div style="margin:5px 0 2px;">
                <span class="role-base-badge" data-role="<?= $base_role ?>"
                    style="display:inline-flex;align-items:center;gap:5px;background:<?= $br_meta[1] ?>14;
                    color:<?= $br_meta[1] ?>;border:1px solid <?= $br_meta[1] ?>33;padding:2px 9px;border-radius:20px;
                    font-size:10px;font-weight:700;">
                    <i class="fa <?= $br_meta[2] ?>" style="font-size:9px;"></i> <?= $br_meta[0] ?>
                </span>
            </div>
            <div class="role-card-desc"><?= htmlspecialchars($role['description']) ?></div>
            <div style="display:flex;gap:10px;margin-top:7px;font-size:11px;color:var(--text-muted);">
                <span><i class="fa fa-eye" style="color:var(--ds-accent);margin-right:3px;"></i><?= $view_count ?> view</span>
                <span><i class="fa fa-pen" style="color:var(--ds-success);margin-right:3px;"></i><?= $edit_count ?> edit</span>
                <span><i class="fa fa-table-columns" style="color:var(--ds-info);margin-right:3px;"></i><?= $tab_count ?> tabs</span>
                <span><i class="fa fa-bolt" style="color:var(--ds-violet);margin-right:3px;"></i><?= $act_count ?> actions</span>
                <?php if ($has_cashdesk): ?>
                <span><i class="fa fa-cash-register" style="color:var(--ds-success);margin-right:3px;"></i>CashDesk</span>
                <?php endif; ?>
                <?php if ($usage_count > 0): ?>
                <span><i class="fa fa-users" style="color:var(--ds-violet);margin-right:3px;"></i><?= $usage_count ?> admin<?= $usage_count > 1 ? 's' : '' ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Module badges -->
    <div class="role-card-badges">
        <?php foreach ($mods as $mk => $mv):
            if (empty($mv['view'])) continue;
            $legacy_lbl = ['network' => 'Network Devices', 'financial_dashboard' => 'Finance Dashboard', 'import' => 'Import Customers'];
            $mlabel = $ALL_MODULES[$mk][0] ?? $legacy_lbl[$mk] ?? $mk;
            $has_edit = !empty($mv['edit']);
        ?>
        <span class="role-module-badge <?= $has_edit ? 'edit-perm' : 'view-only' ?>">
            <i class="fa <?= $ALL_MODULES[$mk][1] ?? 'fa-circle' ?>" style="font-size:8px;"></i>
            <?= $mlabel ?>
            <?= $has_edit ? '<i class="fa fa-pen" style="font-size:7px;opacity:0.7;"></i>' : '' ?>
        </span>
        <?php endforeach; ?>
    </div>

    <div class="role-card-actions">
        <a href="roles.php?edit=<?= $role['id'] ?>"
            style="display:inline-flex;align-items:center;gap:6px;padding:6px 13px;border-radius:8px;
                   background:var(--ds-brand-soft);color:var(--ds-brand);font-size:12px;font-weight:600;text-decoration:none;border:1px solid var(--ds-brand-soft-line);">
            <i class="fa fa-pen-to-square"></i> Edit
        </a>
        <button onclick="openApplyModal(<?= $role['id'] ?>, '<?= htmlspecialchars(addslashes($role['name'])) ?>')"
            style="display:inline-flex;align-items:center;gap:6px;padding:6px 13px;border-radius:8px;
                   background:var(--ds-success-soft);color:var(--ds-success);font-size:12px;font-weight:600;cursor:pointer;border:1px solid var(--ds-success-line);">
            <i class="fa fa-user-check"></i> Apply to Admin
        </button>
        <?php if (!$role['is_system']): ?>
        <a href="roles.php?del=<?= $role['id'] ?>"
            onclick="return confirm('Delete role \'<?= htmlspecialchars(addslashes($role['name'])) ?>\'? This cannot be undone.')"
            style="display:inline-flex;align-items:center;gap:6px;padding:6px 13px;border-radius:8px;
                   background:var(--ds-danger-soft);color:var(--ds-danger);font-size:12px;font-weight:600;text-decoration:none;border:1px solid var(--ds-danger-line);margin-left:auto;">
            <i class="fa fa-trash"></i>
        </a>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
</div>

<!-- ══════════════════════════════════════════
     ADMIN → ROLE ASSIGNMENT TABLE
══════════════════════════════════════════ -->
<div class="form-card" style="margin-top:0;">
    <div class="form-card-header">
        <i class="fa fa-users-gear" style="color:var(--ds-accent);"></i> Admin Users — Current Role Templates
        <a href="admin.php" style="margin-left:auto;font-size:12px;color:var(--ds-accent);text-decoration:none;">Manage Admins →</a>
    </div>
    <div style="overflow-x:auto;padding:10px;">
    <table>
        <thead>
        <tr>
            <th style="text-align:left;padding:10px 14px;">Admin Username</th>
            <th>System Role</th>
            <th>Applied Template</th>
            <th>Quick Apply Template</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($admins as $adm):
            $sys_colors = ['superadmin' => '#6d28d9', 'manager' => '#0891b2', 'support' => '#64748b'];
            $sc = $sys_colors[$adm['role']] ?? '#64748b';
        ?>
        <tr>
            <td style="text-align:left;font-weight:600;">
                <i class="fa fa-user" style="color:var(--ds-ink-3);margin-right:6px;"></i>
                <?= htmlspecialchars($adm['username']) ?>
            </td>
            <td>
                <span class="role-pill" style="background:<?= $sc ?>;">
                    <?= htmlspecialchars(ucfirst($adm['role'])) ?>
                </span>
            </td>
            <td>
                <?php if ($adm['role_template_name']): ?>
                <span style="background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;">
                    <i class="fa fa-shield-halved"></i> <?= htmlspecialchars($adm['role_template_name']) ?>
                </span>
                <?php else: ?>
                <span style="color:var(--text-muted);font-size:12px;">Custom / None</span>
                <?php endif; ?>
            </td>
            <td>
                <div style="display:flex;align-items:center;gap:8px;">
                    <select id="roleSelect<?= $adm['id'] ?>"
                        style="padding:5px 10px;border-radius:7px;border:1.5px solid var(--border-color);
                               background:var(--bg-input);color:var(--text-primary);font-size:12px;min-width:160px;">
                        <option value="">— Select Template —</option>
                        <?php foreach ($roles as $r): ?>
                        <option value="<?= $r['id'] ?>" <?= $adm['role_id'] == $r['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($r['name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <button onclick="applyRole(<?= $adm['id'] ?>, '<?= htmlspecialchars(addslashes($adm['username'])) ?>')"
                        style="padding:6px 12px;border-radius:7px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);
                               font-size:12px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:5px;">
                        <i class="fa fa-check"></i> Apply
                    </button>
                </div>
                <div id="applyMsg<?= $adm['id'] ?>" style="font-size:11px;margin-top:4px;display:none;"></div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

</div><!-- /roles-wrap -->
</div><!-- /main -->

<!-- Apply modal (quick open) -->
<div id="applyModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.6);z-index:9999;align-items:center;justify-content:center;">
    <div style="background:var(--bg-card-solid);border:1px solid var(--border-color);border-radius:16px;
                width:min(92vw,460px);box-shadow:var(--shadow-lg);overflow:hidden;">
        <div style="padding:18px 22px;border-bottom:1px solid var(--border-color);display:flex;justify-content:space-between;align-items:center;">
            <h3 style="margin:0;font-size:15px;color:var(--text-primary);">
                <i class="fa fa-user-check" style="color:var(--ds-success);margin-right:8px;"></i>
                Apply Role: <span id="modalRoleName" style="color:var(--ds-brand);"></span>
            </h3>
            <span onclick="document.getElementById('applyModal').style.display='none'"
                style="cursor:pointer;font-size:20px;color:var(--text-muted);">&times;</span>
        </div>
        <div style="padding:20px 22px;">
            <p style="color:var(--text-muted);font-size:13px;margin-bottom:14px;">
                Select which admin user should receive this role template. Their permissions will be replaced.
            </p>
            <label style="font-size:12.5px;font-weight:600;color:var(--text-primary);display:block;margin-bottom:6px;">
                Choose Admin:
            </label>
            <select id="modalAdminSelect"
                style="width:100%;padding:9px 12px;border-radius:8px;border:1.5px solid var(--border-color);
                       background:var(--bg-input);color:var(--text-primary);font-size:13px;margin-bottom:16px;">
                <option value="">— Select Admin —</option>
                <?php foreach ($admins as $adm): ?>
                <option value="<?= $adm['id'] ?>">
                    <?= htmlspecialchars($adm['username']) ?> (<?= ucfirst($adm['role']) ?>)
                </option>
                <?php endforeach; ?>
            </select>
            <div id="modalMsg" style="display:none;margin-bottom:12px;font-size:13px;"></div>
            <div style="display:flex;gap:10px;">
                <button onclick="applyModalRole()"
                    style="flex:1;padding:10px;border-radius:8px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);
                           font-size:13px;font-weight:600;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:6px;">
                    <i class="fa fa-check"></i> Apply Role
                </button>
                <button onclick="document.getElementById('applyModal').style.display='none'"
                    style="flex:1;padding:10px;border-radius:8px;border:1.5px solid var(--border-color);
                           background:var(--bg-card);color:var(--text-primary);font-size:13px;font-weight:600;cursor:pointer;">
                    Cancel
                </button>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>

<?= isp_perm_ui_js() ?>
<script>
/* CSRF token for the AJAX apply calls — without it csrf_verify() kills the POST */
var CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;

/* ── Form toggle ── */
function toggleForm(show) {
    var panel = document.getElementById('roleFormPanel');
    panel.style.display = show ? 'block' : 'none';
    if (show && !<?= $edit_role ? 'true' : 'false' ?>) {
        /* reset for new role */
        document.getElementById('fRoleId').value = 0;
        document.getElementById('fName').value   = '';
        document.getElementById('fDesc').value   = '';
        document.getElementById('fColor').value  = '#3b82f6';
        document.getElementById('fColorText').value = '#3b82f6';
        document.getElementById('fIcon').value   = 'user-gear';
        document.getElementById('iconPreviewI').className = 'fa fa-user-gear';
        var br = document.getElementById('fBaseRole');
        if (br) br.value = 'support';
        document.getElementById('formTitle').textContent = 'Create New Role';
        setAllPerms(0);
    }
    if (show) panel.scrollIntoView({behavior:'smooth', block:'start'});
}

/* ── Sync colour picker ↔ text ── */
document.getElementById('fColor').addEventListener('input', function() {
    document.getElementById('fColorText').value = this.value;
});

/* ── Bulk presets for the 5-verb grid ── */
function setAllPerms(val) {
    document.querySelectorAll('input[name^="mod_"]').forEach(function(cb){ cb.checked = !!val; });
    document.querySelectorAll('input[name^="tab_"]').forEach(function(cb){ cb.checked = !!val; });
    document.querySelectorAll('input[name^="act_"]').forEach(function(cb){ cb.checked = !!val; });
    document.querySelectorAll('.pm-group-toggle').forEach(function(t){ t.checked = !!val; t.indeterminate = false; });
}

function setAllViewOnly() {
    document.querySelectorAll('input[name^="mod_"]').forEach(function(cb){ cb.checked = false; });
    document.querySelectorAll('.pm-view').forEach(function(cb){ cb.checked = true; });
    document.querySelectorAll('input[name^="tab_"]').forEach(function(cb){ cb.checked = true; });
    document.querySelectorAll('input[name^="act_"]').forEach(function(cb){ cb.checked = false; });
    document.querySelectorAll('.pm-group-toggle').forEach(function(t){ t.checked = false; t.indeterminate = false; });
}

/* ── Apply role from table row ── */
function applyRole(adminId, username) {
    var sel = document.getElementById('roleSelect' + adminId);
    var roleId = sel ? sel.value : '';
    if (!roleId) { alert('Please select a role template first.'); return; }

    var label = sel.options[sel.selectedIndex].text;
    if (!confirm('Apply role "' + label + '" to admin "' + username + '"?\n\nThis replaces their permissions AND sets their admin role to the template\'s role.')) return;

    var fd = new FormData();
    fd.append('apply_role', 1);
    fd.append('admin_id', adminId);
    fd.append('r_id', roleId);
    fd.append('csrf_token', CSRF_TOKEN);

    fetch('roles.php', { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            var msg = document.getElementById('applyMsg' + adminId);
            msg.style.display = 'block';
            if (data.status === 'ok') {
                msg.innerHTML = '<i class="fa fa-check-circle" style="color:var(--ds-success);"></i> <span style="color:var(--ds-success);">Applied! Now ' + (data.role || '') + '</span>';
                setTimeout(function() { location.reload(); }, 1200);
            } else {
                msg.innerHTML = '<span style="color:var(--ds-danger);">Error: ' + (data.msg || 'Unknown') + '</span>';
            }
        })
        .catch(function() {
            alert('Network error. Please try again.');
        });
}

/* ── Apply modal ── */
var _modalRoleId = 0;

function openApplyModal(roleId, roleName) {
    _modalRoleId = roleId;
    document.getElementById('modalRoleName').textContent = roleName;
    document.getElementById('modalAdminSelect').value = '';
    document.getElementById('modalMsg').style.display = 'none';
    document.getElementById('applyModal').style.display = 'flex';
}

function applyModalRole() {
    var adminId = document.getElementById('modalAdminSelect').value;
    if (!adminId) { alert('Please select an admin user.'); return; }

    var adminName = document.getElementById('modalAdminSelect').options[
        document.getElementById('modalAdminSelect').selectedIndex
    ].text;

    var fd = new FormData();
    fd.append('apply_role', 1);
    fd.append('admin_id', adminId);
    fd.append('r_id', _modalRoleId);
    fd.append('csrf_token', CSRF_TOKEN);

    fetch('roles.php', { method: 'POST', body: fd })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            var msg = document.getElementById('modalMsg');
            msg.style.display = 'block';
            if (data.status === 'ok') {
                msg.innerHTML = '<i class="fa fa-check-circle" style="color:var(--ds-success);"></i> <span style="color:var(--ds-success);">Applied to ' + adminName + ' — now ' + (data.role || '') + '!</span>';
                setTimeout(function() { location.reload(); }, 1200);
            } else {
                msg.innerHTML = '<span style="color:var(--ds-danger);">Error: ' + (data.msg || 'Unknown') + '</span>';
            }
        })
        .catch(function() { alert('Network error.'); });
}

/* Close modal on outside click */
document.getElementById('applyModal').addEventListener('click', function(e) {
    if (e.target === this) this.style.display = 'none';
});

/* If editing a role, scroll form into view */
<?php if ($edit_role): ?>
document.getElementById('roleFormPanel').scrollIntoView({behavior:'smooth', block:'start'});
<?php endif; ?>
</script>
