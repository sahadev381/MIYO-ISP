<?php
include 'config.php';

$page_title = "Admin Users";
$active = "admin";

include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

/* Only superadmin or those with admin_users view */
if (!isSuperAdmin() && !canView('admin_users')) {
    die("Access Denied");
}

/* ── Permission catalogue — shared with roles.php (one source of truth) ── */
$CATALOGUE    = isp_perm_catalogue();
$MODULE_MAP   = isp_perm_module_map();
$ALL_MODULES  = isp_perm_all_keys();          /* flat keys, catalogue order */
$MODULE_VERBS = ['view','add','edit','delete','export'];

$msg = '';

/** Build the permissions JSON from the submitted form — shared with roles.php. */
function build_permissions_from_post(): string {
    return isp_perm_build_from_post();
}

/** Module grid — 5 verbs per page, grouped. */
function renderModuleGrid(string $prefix, array $existing = []): string {
    $verbs = ['view'=>'V','add'=>'A','edit'=>'E','delete'=>'D','export'=>'X'];
    $html  = '<div class="pm-grid">';
    foreach (isp_perm_catalogue()['groups'] as $g) {
        $gid   = 'g'.$prefix.'_'.preg_replace('/[^a-z0-9]/i','_',strtolower($g['name']));
        $html .= '<div class="pm-group">';
        $html .= '<div class="pm-group-head">'
               . '<label style="display:flex;align-items:center;gap:7px;cursor:pointer;">'
               . '<input type="checkbox" class="pm-group-toggle" data-group="'.$gid.'" '
               . 'onchange="toggleGroup(\''.$gid.'\',this.checked)" '
               . 'style="width:15px;height:15px;accent-color:var(--ds-brand);"> '
               . '<span style="font-size:12.5px;font-weight:700;color:var(--text-primary);">'.htmlspecialchars($g['name']).'</span>'
               . '</label>'
               . '<div class="pm-cols"><span>V</span><span>A</span><span>E</span><span>D</span><span>X</span></div>'
               . '</div>';
        foreach ($g['items'] as $it) {
            $k = $it['key'];
            $p = $existing[$k] ?? [];
            $html .= '<div class="pm-item"><span class="pm-item-label">'.htmlspecialchars($it['label']);
            if (!empty($it['hot'])) $html .= ' <span class="pm-hot">risk</span>';
            $html .= '</span><div class="pm-item-checks" data-group="'.$gid.'">';
            foreach ($verbs as $verb => $abbr) {
                if (!in_array($verb, $it['perms'], true)) { $html .= '<span class="pm-na">·</span>'; continue; }
                $id  = $prefix.'_'.$verb.'_'.$k;
                $chk = !empty($p[$verb]) ? 'checked' : '';
                $html .= '<input type="checkbox" class="pm-cb pm-'.$verb.'" '
                       . 'name="mod_'.$verb.'_'.$k.'" id="'.$id.'" '.$chk.' title="'.$verb.'" '
                       . 'onchange="syncVerbs(\''.$prefix.'\',\''.$k.'\',\''.$verb.'\')">';
            }
            $html .= '</div></div>';
        }
        $html .= '</div>';
    }
    return $html.'</div>';
}

/** Tabs / actions grid — one toggle card per item. */
function renderToggleGrid(string $kind, string $prefix, array $existing = []): string {
    $items = $kind === 'tabs' ? isp_perm_catalogue()['tabs'] : isp_perm_catalogue()['actions'];
    $name  = $kind === 'tabs' ? 'tab_' : 'act_';
    $html  = '<div class="pm-toggle-grid">';
    foreach ($items as $it) {
        $id   = $prefix.'_'.$kind.'_'.$it['key'];
        $chk  = !empty($existing[$it['key']]) ? 'checked' : '';
        $dang = !empty($it['danger']) ? ' danger' : '';
        $html .= '<label class="pm-toggle-card'.$dang.'" for="'.$id.'">'
               . '<span class="pm-tc-ic"><i class="fa '.$it['icon'].'"></i></span>'
               . '<span class="pm-tc-txt"><b>'.htmlspecialchars($it['label']).'</b>'
               . '<small>'.($kind==='tabs'?'Profile tab':'Customer action').'</small></span>'
               . '<input type="checkbox" class="pm-sw" name="'.$name.$it['key'].'" id="'.$id.'" '.$chk.'>'
               . '</label>';
    }
    return $html.'</div>';
}

/* Fetch branches */
$branches = $conn->query("SELECT id, name FROM branches WHERE status='active'");

/* ===========================
   ADD ADMIN
=========================== */
if (isset($_POST['add_admin'])) {
    if (!isSuperAdmin() && !canAdd('admin_users')) die("Permission denied");

    $username  = trim($_POST['username']);
    $password  = trim($_POST['password']);
    $role      = strtolower($_POST['role'] ?? 'support');
    $branch_id = $_POST['branch_id'] ?: null;

    $allowed_roles = ['superadmin','manager','support'];
    if (!in_array($role, $allowed_roles)) die("Invalid role");

    $password_hash = password_hash($password, PASSWORD_DEFAULT);

    /* Build permissions JSON (5 verbs + tabs + actions) */
    $permissions = build_permissions_from_post();

    $call_center_enabled = isset($_POST['call_center_enabled']) ? 1 : 0;
    $sip_ext = trim($_POST['sip_ext'] ?? '');
    if (!$call_center_enabled) $sip_ext = null;
    if ($call_center_enabled && empty($sip_ext)) die("SIP Extension required");

    $balance = (int)($_POST['balance'] ?? 0);
    $role_id = (int)($_POST['role_id'] ?? 0);
    if ($role_id > 0) {
        $chk = $conn->query("SELECT id FROM admin_roles WHERE id=$role_id")->num_rows;
        if (!$chk) $role_id = 0;
    }

    $stmt = $conn->prepare("
        INSERT INTO admins (username, password, role, branch_id, permissions, balance, call_center_enabled, sip_ext, role_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param("sssisissi", $username, $password_hash, $role, $branch_id, $permissions, $balance, $call_center_enabled, $sip_ext, $role_id);

    if ($stmt->execute()) {
        $msg = "<span style='color:#10b981;'>✅ Admin added successfully!</span>";
    } else {
        $msg = "<span style='color:#ef4444;'>❌ Error: " . $stmt->error . "</span>";
    }
}

/* ===========================
   UPDATE PERMISSIONS
=========================== */
if (isset($_POST['update_permissions'])) {
    if (!isSuperAdmin() && !canEdit('admin_users')) die("Permission denied");

    $id = (int)$_POST['admin_id'];

    // Protect superadmin
    $check = $conn->query("SELECT role FROM admins WHERE id=$id")->fetch_assoc();
    if ($check['role'] === 'superadmin' && !isSuperAdmin()) die("Cannot modify superadmin");

    $permissions = build_permissions_from_post();

    $role      = strtolower($_POST['role'] ?? 'support');
    $branch_id = $_POST['branch_id'] ?: null;
    $username  = trim($_POST['username']);
    $call_center_enabled = isset($_POST['call_center_enabled']) ? 1 : 0;
    $sip_ext = trim($_POST['sip_ext'] ?? '');
    if (!$call_center_enabled) $sip_ext = null;

    $stmt = $conn->prepare("
        UPDATE admins SET username=?, role=?, branch_id=?, permissions=?, call_center_enabled=?, sip_ext=?, role_id=?
        WHERE id=?
    ");
    $role_id = (int)($_POST['role_id'] ?? 0);
    if ($role_id > 0 && !$conn->query("SELECT id FROM admin_roles WHERE id=$role_id")->num_rows) $role_id = 0;
    $stmt->bind_param("ssisssii", $username, $role, $branch_id, $permissions, $call_center_enabled, $sip_ext, $role_id, $id);

    if ($stmt->execute()) {
        // Clear cached permissions if editing own account
        if ($id == $USER_ID) {
            unset($_SESSION['permissions_loaded']);
        }
        $msg = "<span style='color:#10b981;'>✅ Admin updated successfully!</span>";
    } else {
        $msg = "<span style='color:#ef4444;'>❌ Error: " . $stmt->error . "</span>";
    }
}

/* ===========================
   CHANGE PASSWORD
=========================== */
if (isset($_POST['change_password'])) {
    if (!isSuperAdmin() && !canEdit('admin_users')) die("Permission denied");
    $id = (int)$_POST['admin_id'];
    $check = $conn->query("SELECT role FROM admins WHERE id=$id")->fetch_assoc();
    if ($check['role'] === 'superadmin' && !isSuperAdmin()) die("Cannot change superadmin password");

    $np = $_POST['new_password'];
    $cp = $_POST['confirm_password'];
    if ($np !== $cp) {
        $msg = "<span style='color:#ef4444;'>❌ Passwords do not match!</span>";
    } else {
        $hash = password_hash($np, PASSWORD_DEFAULT);
        $stmt_pw = $conn->prepare("UPDATE admins SET password=? WHERE id=?");
        $stmt_pw->bind_param("si", $hash, $id);
        $stmt_pw->execute();
        $msg = "<span style='color:#10b981;'>✅ Password changed successfully!</span>";
    }
}

/* ===========================
   DELETE ADMIN
=========================== */
if (isset($_GET['del'])) {
    if (!isSuperAdmin() && !canDelete('admin_users')) die("Permission denied");
    $id = (int)$_GET['del'];
    if ($id != $USER_ID) {
        $check = $conn->query("SELECT role FROM admins WHERE id=$id")->fetch_assoc();
        if ($check['role'] === 'superadmin') die("Cannot delete superadmin");
        $stmt_del = $conn->prepare("DELETE FROM admins WHERE id=?");
        $stmt_del->bind_param("i", $id);
        $stmt_del->execute();
        $msg = "<span style='color:#10b981;'>✅ Admin deleted!</span>";
    }
}

/* ===========================
   TOGGLE CASHDESK
=========================== */
if (isset($_GET['toggle_cashdesk'])) {
    if (!isSuperAdmin() && !canEdit('admin_users')) die("Permission denied");
    $id = (int)$_GET['toggle_cashdesk'];
    $row = $conn->query("SELECT permissions FROM admins WHERE id=$id")->fetch_assoc();
    $perm = json_decode($row['permissions'] ?? '{}', true);
    if (!is_array($perm)) $perm = [];
    /* New shape keeps cashdesk under modules{}; mirror it into the legacy
       top-level key so both readers (hasCashDesk + _perm_node) agree. */
    $on = empty($perm['modules']['cashdesk']['view']) ? 1 : 0;
    if (!isset($perm['modules']) || !is_array($perm['modules'])) $perm['modules'] = [];
    $perm['modules']['cashdesk'] = ['view' => $on];
    $perm['cashdesk'] = $on;
    $newPerm = json_encode($perm);
    $stmt_tc = $conn->prepare("UPDATE admins SET permissions=? WHERE id=?");
    $stmt_tc->bind_param("si", $newPerm, $id);
    $stmt_tc->execute();
    if ($id == $USER_ID) unset($_SESSION['permissions_loaded']);
    header("Location: admin.php");
    exit;
}

/* ===========================
   BALANCE OPERATIONS (AJAX)
=========================== */

/* Fetch all admins with branch name */
$admins_result = $conn->query("
    SELECT a.*, b.name AS branch_name,
           ar.name AS template_name, ar.base_role AS template_base_role, ar.color AS template_color
    FROM admins a
    LEFT JOIN branches b ON a.branch_id = b.id
    LEFT JOIN admin_roles ar ON a.role_id = ar.id
    ORDER BY a.id DESC
");

$branches_list = [];
$br = $conn->query("SELECT id, name FROM branches WHERE status='active'");
while ($row = $br->fetch_assoc()) {
    $branches_list[] = $row;
}

/* Role templates for the "prefill from template" pickers */
$role_templates = [];
$rt = $conn->query("SELECT id, name, base_role, color, icon, permissions FROM admin_roles ORDER BY is_system DESC, name ASC");
while ($row = $rt->fetch_assoc()) {
    $row['perms'] = json_decode($row['permissions'] ?? '{}', true) ?: [];
    $role_templates[] = $row;
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
/* ── Permission Grid ── */
.pm-grid {
    display:grid;
    grid-template-columns:repeat(auto-fill, minmax(280px, 1fr));
    gap:12px;
    margin-top:8px;
}
.pm-group {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:11px;
    overflow:hidden;
}
.pm-group-head {
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:9px 13px;
    background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 7%, transparent), transparent);
    border-bottom:1px solid var(--ds-line);
}
.pm-item {
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:7px 13px 7px 27px;
    border-bottom:1px solid var(--ds-line);
    transition:background .12s;
}
.pm-item:last-child { border-bottom:none; }
.pm-item:hover { background:color-mix(in srgb, var(--ds-brand) 4%, transparent); }
.pm-item-label {
    font-size:12.5px;
    color:var(--ds-ink-2);
    flex:1;
}
.pm-item-checks {
    display:grid;
    grid-template-columns:repeat(5, 26px);
    gap:0;
    align-items:center;
    justify-items:center;
    margin-right:4px;
    flex-shrink:0;
}
.pm-cols {
    display:grid;
    grid-template-columns:repeat(5, 26px);
    gap:0;
    font-size:9.5px;
    font-weight:800;
    color:var(--ds-ink-3);
    text-transform:uppercase;
    letter-spacing:.4px;
    text-align:center;
    margin-right:4px;
}
.pm-cb { width:15px; height:15px; cursor:pointer; margin:0; }
.pm-view   { accent-color:var(--ds-brand); }
.pm-add    { accent-color:var(--ds-success); }
.pm-edit   { accent-color:var(--ds-warning); }
.pm-delete { accent-color:var(--ds-danger); }
.pm-export { accent-color:var(--ds-success); }
.pm-na { color:var(--ds-line-strong); font-weight:800; font-size:13px; }
.pm-hot {
    font-size:9px; font-weight:800; text-transform:uppercase; letter-spacing:.3px;
    color:var(--ds-danger); background:var(--ds-danger-soft); border:1px solid var(--ds-danger-line);
    padding:1px 5px; border-radius:999px; margin-left:4px;
}
.pm-legend { font-size:11px; color:var(--ds-ink-3); margin-bottom:10px; }
.pm-legend b { color:var(--ds-line-strong); }

.pm-toggle-grid {
    display:grid;
    grid-template-columns:repeat(auto-fill, minmax(210px, 1fr));
    gap:8px;
}
.pm-toggle-card {
    display:flex; align-items:center; gap:9px;
    padding:9px 12px;
    border:1px solid var(--ds-line);
    border-radius:10px;
    background:var(--ds-surface);
    cursor:pointer;
    transition:.12s;
}
.pm-toggle-card:hover { border-color:var(--ds-line-strong); background:var(--ds-table-hover); }
.pm-toggle-card.danger .pm-tc-ic { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); }
.pm-tc-ic {
    width:28px; height:28px; border-radius:8px;
    background:color-mix(in srgb, var(--ds-brand) 9%, transparent); color:var(--ds-brand);
    display:flex; align-items:center; justify-content:center;
    font-size:11.5px; flex-shrink:0;
}
.pm-tc-txt { flex:1; min-width:0; display:flex; flex-direction:column; }
.pm-tc-txt b { font-size:12px; font-weight:600; color:var(--ds-ink); }
.pm-tc-txt small { font-size:9.5px; color:var(--ds-ink-3); font-weight:600; }
.pm-sw { width:16px; height:16px; accent-color:var(--ds-brand); cursor:pointer; flex-shrink:0; }

/* Admin table */
.ad-table-wrap { overflow-x:auto;border-radius:12px;border:1px solid var(--ds-line);box-shadow:var(--ds-shadow-sm);margin-top:16px; }
.ad-table { width:100%;border-collapse:collapse;font-size:13px; }
.ad-table th { padding:10px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap; }
.ad-table td { padding:10px 14px;border-bottom:1px solid var(--ds-line);vertical-align:middle; }
.ad-table tr:last-child td { border-bottom:none; }
.ad-table tbody tr:hover td { background:color-mix(in srgb, var(--ds-brand) 4%, transparent); }
.ad-badge { display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700; }
.adb-purple { background:var(--ds-violet-soft);color:var(--ds-violet); }
.adb-blue   { background:var(--ds-brand-soft);color:var(--ds-brand-active); }
.adb-gray   { background:var(--ds-surface-2);color:var(--ds-ink-3); }
.adb-green  { background:var(--ds-success-soft);color:var(--ds-success); }
.adb-red    { background:var(--ds-danger-soft);color:var(--ds-danger); }
</style>

<script>
function toggleGroup(groupId, checked) {
    document.querySelectorAll('[data-group="'+groupId+'"] input[type="checkbox"]').forEach(function(cb) {
        cb.checked = checked;
    });
}
/* Keep group header toggle in sync */
function syncGroupToggle(groupId) {
    var items = document.querySelectorAll('[data-group="'+groupId+'"] input[type="checkbox"]');
    var toggle = document.querySelector('.pm-group-toggle[data-group="'+groupId+'"]');
    if (!toggle) return;
    var allChecked = Array.from(items).every(function(cb){ return cb.checked; });
    var anyChecked = Array.from(items).some(function(cb){ return cb.checked; });
    toggle.checked = allChecked;
    toggle.indeterminate = anyChecked && !allChecked;
}
/* View is the parent verb: checking Add/Edit/Delete/Export turns View on;
   clearing View clears the rest. `changed` tells us which one moved. */
function syncVerbs(prefix, key, changed) {
    var v = document.getElementById(prefix + '_view_' + key);
    if (!v) return;
    var others = ['add','edit','delete','export']
        .map(function(x){ return document.getElementById(prefix + '_' + x + '_' + key); })
        .filter(Boolean);

    if (changed === 'view') {
        if (!v.checked) others.forEach(function(c){ c.checked = false; });
    } else {
        if (others.some(function(c){ return c.checked; })) v.checked = true;
    }
    var box = v.closest('.pm-item-checks');
    if (box) syncGroupToggle(box.dataset.group);
}

document.addEventListener('change', function(e) {
    if (e.target.closest('.pm-item-checks')) {
        var groupId = e.target.closest('.pm-item-checks').dataset.group;
        if (groupId) syncGroupToggle(groupId);
    }
});
</script>

<div class="main" role="main">
<?php if ($msg): ?>
<div style="background:var(--bg-card);border:1px solid var(--border-color);padding:12px 16px;border-radius:10px;margin-bottom:15px;">
    <?= $msg ?>
</div>
<?php endif; ?>

<!-- ===== ADD ADMIN FORM ===== -->
<div id="addAdminBox" style="display:none;margin-bottom:20px;">
<div class="table-box">
<h3 style="margin-bottom:15px;color:var(--text-main);">Add New Admin</h3>
<form method="post">

<div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;margin-bottom:15px;">
    <div>
        <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">Username</label>
        <input class="input" name="username" required placeholder="Enter username">
    </div>
    <div>
        <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">Password</label>
        <input class="input" type="password" name="password" required placeholder="Enter password">
    </div>
    <div>
        <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">Role</label>
        <select class="input" name="role" id="addRole">
            <option value="support">Support</option>
            <option value="manager">Manager</option>
            <?php if(isSuperAdmin()): ?><option value="superadmin">Super Admin</option><?php endif; ?>
        </select>
    </div>
    <div>
        <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">Branch</label>
        <select class="input" name="branch_id">
            <option value="">All Branches (Superadmin)</option>
            <?php foreach($branches_list as $b): ?>
            <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <input type="hidden" name="role_id" id="addRoleId" value="">
    <div>
        <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">CashDesk Balance (Rs)</label>
        <input class="input" type="number" name="balance" value="0" min="0">
    </div>
    <div style="display:flex;align-items:center;gap:15px;margin-top:20px;">
        <label style="color:var(--text-main);display:flex;align-items:center;gap:8px;cursor:pointer;">
            <input type="checkbox" name="cashdesk" id="addCashdesk"> Cash Desk Access
        </label>
        <label style="color:var(--text-main);display:flex;align-items:center;gap:8px;cursor:pointer;">
            <input type="checkbox" name="call_center_enabled" id="cc_add" onchange="toggleSIP('sip_add','cc_add')"> Call Center
        </label>
    </div>
</div>

<div id="sip_add" style="display:none;margin-bottom:15px;">
    <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">SIP Extension</label>
    <input class="input" name="sip_ext" placeholder="e.g. 1001" style="max-width:200px;">
</div>

<!-- ROLE TEMPLATE QUICK-FILL -->
<div style="margin-top:20px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;padding:12px 16px;
    border:1px solid color-mix(in srgb, var(--ds-brand) 30%, transparent);background:color-mix(in srgb, var(--ds-brand) 7%, transparent);border-radius:11px;">
    <span style="display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:700;color:var(--text-main);white-space:nowrap;">
        <i class="fa fa-wand-magic-sparkles" style="color:var(--ds-brand);"></i> Role Template
    </span>
    <select class="input" id="addTemplate" onchange="applyTemplate('add', this.value)" style="max-width:340px;">
        <option value="">— No template (start from scratch) —</option>
        <?php foreach ($role_templates as $t): ?>
        <option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['name']) ?> · <?= htmlspecialchars(ucfirst($t['base_role'] ?? 'support')) ?></option>
        <?php endforeach; ?>
    </select>
    <span style="font-size:11.5px;color:var(--text-muted);">
        Picking one sets the role and ticks every box below — adjust afterwards if needed.
    </span>
</div>

<!-- MODULE PERMISSIONS -->
<div style="margin-top:20px;">
    <h4 style="color:var(--text-main);margin-bottom:6px;">
        <i class="fa fa-shield-alt" style="color:var(--ds-accent);margin-right:8px;"></i>Page Permissions
    </h4>
    <div class="pm-legend">V = View &nbsp;·&nbsp; A = Add &nbsp;·&nbsp; E = Edit &nbsp;·&nbsp; D = Delete &nbsp;·&nbsp; X = Export &nbsp;·&nbsp; <b>·</b> = not applicable</div>
    <?= renderModuleGrid('add', []) ?>
</div>

<div style="margin-top:24px;">
    <h4 style="color:var(--text-main);margin-bottom:10px;">
        <i class="fa fa-table-columns" style="color:var(--ds-info);margin-right:8px;"></i>Customer Profile Tabs
    </h4>
    <?= renderToggleGrid('tabs', 'add', []) ?>
</div>

<div style="margin-top:24px;">
    <h4 style="color:var(--text-main);margin-bottom:10px;">
        <i class="fa fa-bolt" style="color:var(--ds-violet);margin-right:8px;"></i>Customer Actions
    </h4>
    <?= renderToggleGrid('actions', 'add', []) ?>
</div>

<div style="margin-top:20px;">
    <button class="btn" name="add_admin"><i class="fa fa-user-plus"></i> Add Admin</button>
    <button type="button" class="btn" onclick="document.getElementById('addAdminBox').style.display='none'"
        style="background:var(--ds-ink-3);margin-left:10px;">Cancel</button>
</div>
<?php echo csrf_field(); ?>
</form>
</div>
</div>

<!-- ===== ADMIN LIST TABLE ===== -->
<div class="table-box">
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
    <h3 style="color:var(--text-main);margin:0;"><i class="fa fa-users-gear" style="margin-right:8px;color:var(--ds-accent);"></i>Admin Users</h3>
    <div style="display:flex;gap:10px;">
    <a href="roles.php" class="btn" style="background:var(--ds-violet);text-decoration:none;display:inline-flex;align-items:center;gap:6px;">
        <i class="fa fa-shield-halved"></i> Role Templates
    </a>
    <?php if(isSuperAdmin() || canAdd('admin_users')): ?>
    <button class="btn" onclick="document.getElementById('addAdminBox').style.display=document.getElementById('addAdminBox').style.display==='none'?'block':'none'">
        <i class="fa fa-user-plus"></i> Add Admin
    </button>
    <?php endif; ?>
    </div>
</div>

<!-- Balance Modal -->
<div id="balanceModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.7);z-index:9999;">
    <div style="background:var(--bg-card-solid);color:var(--text-main);padding:25px;border-radius:14px;width:380px;margin:100px auto;position:relative;border:1px solid var(--border-color);">
        <span style="position:absolute;top:12px;right:18px;cursor:pointer;font-size:20px;color:var(--text-muted);" onclick="document.getElementById('balanceModal').style.display='none'">&times;</span>
        <h4 style="margin-bottom:15px;">💰 Manage CashDesk Balance</h4>
        <p style="margin:5px 0;">Admin: <b id="balanceAdminName"></b></p>
        <p style="margin:5px 0;">Current Balance: Rs <b id="balanceCurrent"></b></p>
        <input type="hidden" id="balanceAdminId">
        <input type="hidden" id="balanceCurrentValue">
        <input class="input" type="number" id="balanceAmount" placeholder="Enter amount" min="1" style="margin-top:12px;">
        <div style="margin-top:15px;display:flex;gap:10px;">
            <button class="btn" onclick="submitBalance('deposit')" style="background:var(--ds-success);">Deposit</button>
            <button class="btn" onclick="submitBalance('deduct')" style="background:var(--ds-danger);">Pay Back</button>
        </div>
    </div>
</div>

<div style="overflow-x:auto;">
<table>
    <thead>
    <tr>
        <th>ID</th>
        <th>Username</th>
        <th>Role</th>
        <th>Role Template</th>
        <th>Branch</th>
        <th>Call Center</th>
        <th>SIP</th>
        <th>Balance</th>
        <th>CashDesk</th>
        <th>Actions</th>
    </tr>
    </thead>
    <tbody>
    <?php while ($a = $admins_result->fetch_assoc()):
        $perm = json_decode($a['permissions'] ?? '{}', true);
        $isSelf = ($a['id'] == $USER_ID);
        $isSuper = ($a['role'] === 'superadmin');
    ?>
    <tr>
        <td><?= $a['id'] ?></td>
        <td><b><?= htmlspecialchars($a['username']) ?></b></td>
        <td>
            <?php
            $roleColors = ['superadmin'=>'#ef4444','manager'=>'#f59e0b','support'=>'#3b82f6'];
            $rc = $roleColors[$a['role']] ?? '#64748b';
            echo "<span style='background:{$rc}22;color:{$rc};padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;text-transform:uppercase;'>" . htmlspecialchars($a['role']) . "</span>";
            ?>
        </td>
        <td>
            <?php if (!empty($a['template_name'])): ?>
            <span style="display:inline-flex;align-items:center;gap:5px;background:<?= htmlspecialchars($a['template_color'] ?: 'var(--ds-accent)') ?>1a;
                color:<?= htmlspecialchars($a['template_color'] ?: 'var(--ds-accent)') ?>;border:1px solid <?= htmlspecialchars($a['template_color'] ?: 'var(--ds-accent)') ?>33;
                padding:3px 9px;border-radius:20px;font-size:11px;font-weight:600;white-space:nowrap;">
                <i class="fa fa-shield-halved" style="font-size:9px;"></i> <?= htmlspecialchars($a['template_name']) ?>
            </span>
            <?php else: ?>
            <span style="color:var(--text-muted);font-size:11.5px;">Custom</span>
            <?php endif; ?>
        </td>
        <td><?= htmlspecialchars($a['branch_name'] ?? 'All Branches') ?></td>
        <td>
            <?= !empty($a['call_center_enabled'])
                ? '<span style="color:var(--ds-success);font-weight:600;"> Enabled</span>'
                : '<span style="color:var(--ds-ink-3);">Disabled</span>' ?>
        </td>
        <td><?= !empty($a['sip_ext']) ? htmlspecialchars($a['sip_ext']) : '-' ?></td>
        <td>Rs <?= number_format($a['balance']) ?></td>
        <td>
            <?= !empty($perm['cashdesk'])
                ? '<span class="badge active">Enabled</span>'
                : '<span class="badge offline">Disabled</span>' ?>
        </td>
        <td>
            <?php if ($isSelf): ?>
                <span class="badge active">You</span>
            <?php elseif ($isSuper && !isSuperAdmin()): ?>
                <span class="badge" style="background:var(--ds-danger-soft);color:var(--ds-danger);">Protected</span>
            <?php else: ?>
                <!-- Edit Permissions -->
                <button class="btn-icon btn-edit" onclick="openEditModal(<?= $a['id'] ?>)"
                    title="Edit Admin & Permissions" style="margin:2px;">
                    <i class="fa fa-user-gear"></i>
                </button>
                <!-- Toggle CashDesk -->
                <a class="btn-icon btn-edit" href="?toggle_cashdesk=<?= $a['id'] ?>"
                    title="Toggle CashDesk" style="margin:2px;">
                    <i class="fa fa-credit-card"></i>
                </a>
                <!-- Manage Balance -->
                <button class="btn-icon btn-view" title="Manage Balance" style="margin:2px;"
                    onclick="openBalanceModal(<?= $a['id'] ?>,'<?= htmlspecialchars($a['username']) ?>','<?= $a['balance'] ?>')">
                    <i class="fa fa-wallet"></i>
                </button>
                <!-- Change Password -->
                <button class="btn-icon btn-view" title="Change Password" style="margin:2px;"
                    onclick="document.getElementById('changePass<?= $a['id'] ?>').style.display='flex'">
                    <i class="fa fa-key"></i>
                </button>
                <!-- Delete -->
                <?php if(isSuperAdmin() || canDelete('admin_users')): ?>
                <a class="btn-icon btn-delete" href="?del=<?= $a['id'] ?>"
                    onclick="return confirm('Delete admin <?= htmlspecialchars($a['username']) ?>?')"
                    title="Delete" style="margin:2px;">
                    <i class="fa fa-trash"></i>
                </a>
                <?php endif; ?>

                <!-- Change Password Modal -->
                <div id="changePass<?= $a['id'] ?>"
                     style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.7);z-index:9999;align-items:center;justify-content:center;">
                    <div style="background:var(--bg-card-solid);color:var(--text-main);padding:25px;border-radius:14px;width:340px;position:relative;border:1px solid var(--border-color);">
                        <span style="position:absolute;top:12px;right:18px;cursor:pointer;font-size:20px;"
                            onclick="this.parentElement.parentElement.style.display='none'">&times;</span>
                        <h4>🔑 Change Password</h4>
                        <form method="post" style="margin-top:15px;">
                            <input type="hidden" name="admin_id" value="<?= $a['id'] ?>">
                            <input class="input" type="password" name="new_password" placeholder="New Password" required style="margin-bottom:10px;">
                            <input class="input" type="password" name="confirm_password" placeholder="Confirm Password" required>
                            <button class="btn" name="change_password" style="margin-top:12px;width:100%;">
                                <i class="fa fa-key"></i> Save Password
                            </button>
                        <?php echo csrf_field(); ?>
</form>
                    </div>
                </div>
            <?php endif; ?>
        </td>
    </tr>
    <?php endwhile; ?>
    </tbody>
</table>
</div>
</div>

<!-- ===== EDIT ADMIN MODAL (with full permissions) ===== -->
<div id="editAdminModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.75);z-index:9999;overflow-y:auto;">
    <div style="background:var(--bg-card-solid);color:var(--text-main);margin:30px auto;border-radius:16px;width:min(95vw,780px);border:1px solid var(--border-color);box-shadow:0 20px 60px rgba(0,0,0,0.4);">

        <!-- Modal Header -->
        <div style="display:flex;justify-content:space-between;align-items:center;padding:20px 25px;border-bottom:1px solid var(--border-color);">
            <h3 style="margin:0;"><i class="fa fa-user-gear" style="color:var(--ds-accent);margin-right:10px;"></i>Edit Admin & Permissions</h3>
            <span onclick="document.getElementById('editAdminModal').style.display='none'"
                style="cursor:pointer;font-size:22px;color:var(--text-muted);">&times;</span>
        </div>

        <!-- Modal Body -->
        <form method="post" id="editAdminForm" style="padding:25px;">
            <input type="hidden" name="admin_id" id="editAdminId">

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;margin-bottom:20px;">
                <div>
                    <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">Username</label>
                    <input class="input" name="username" id="editUsername" required>
                </div>
                <div>
                    <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">Role</label>
                    <select class="input" name="role" id="editRole">
                        <option value="support">Support</option>
                        <option value="manager">Manager</option>
                        <?php if(isSuperAdmin()): ?><option value="superadmin">Super Admin</option><?php endif; ?>
                    </select>
                </div>
                <div>
                    <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">Branch</label>
                    <select class="input" name="branch_id" id="editBranch">
                        <option value="">All Branches</option>
                        <?php foreach($branches_list as $b): ?>
                        <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <input type="hidden" name="role_id" id="editRoleId" value="">
                <div style="display:flex;flex-direction:column;justify-content:flex-end;gap:10px;padding-bottom:5px;">
                    <label style="color:var(--text-main);display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="cashdesk" id="editCashdesk"> Cash Desk Access
                    </label>
                    <label style="color:var(--text-main);display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="call_center_enabled" id="cc_edit" onchange="toggleSIP('sip_edit','cc_edit')"> Call Center
                    </label>
                </div>
            </div>

            <div id="sip_edit" style="display:none;margin-bottom:15px;">
                <label style="color:var(--text-muted);font-size:13px;display:block;margin-bottom:5px;">SIP Extension</label>
                <input class="input" name="sip_ext" id="editSipExt" placeholder="e.g. 1001" style="max-width:200px;">
            </div>

            <!-- ROLE TEMPLATE QUICK-FILL -->
            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:0 0 18px;padding:12px 16px;
                border:1px solid color-mix(in srgb, var(--ds-brand) 30%, transparent);background:color-mix(in srgb, var(--ds-brand) 7%, transparent);border-radius:11px;">
                <span style="display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:700;color:var(--text-main);white-space:nowrap;">
                    <i class="fa fa-wand-magic-sparkles" style="color:var(--ds-brand);"></i> Role Template
                </span>
                <select class="input" id="editTemplate" onchange="applyTemplate('e', this.value)" style="max-width:340px;">
                    <option value="">— No template (keep current permissions) —</option>
                    <?php foreach ($role_templates as $t): ?>
                    <option value="<?= (int)$t['id'] ?>"><?= htmlspecialchars($t['name']) ?> · <?= htmlspecialchars(ucfirst($t['base_role'] ?? 'support')) ?></option>
                    <?php endforeach; ?>
                </select>
                <span style="font-size:11.5px;color:var(--text-muted);">
                    Picking one sets the role and ticks every box below.
                </span>
            </div>

            <!-- MODULE PERMISSIONS GRID -->
            <div style="margin-top:10px;">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                    <h4 style="margin:0;color:var(--text-main);">
                        <i class="fa fa-shield-alt" style="color:var(--ds-accent);margin-right:8px;"></i>Page Permissions
                    </h4>
                    <div style="display:flex;gap:10px;">
                        <button type="button" onclick="setAllPerms(1)" class="btn" style="font-size:12px;padding:5px 12px;background:var(--ds-success);">
                            <i class="fa fa-check-double"></i> Grant All
                        </button>
                        <button type="button" onclick="setAllPerms(0)" class="btn" style="font-size:12px;padding:5px 12px;background:var(--ds-danger);">
                            <i class="fa fa-ban"></i> Revoke All
                        </button>
                    </div>
                </div>

                <div id="permTableBody">
                    <div class="pm-legend">V = View &nbsp;·&nbsp; A = Add &nbsp;·&nbsp; E = Edit &nbsp;·&nbsp; D = Delete &nbsp;·&nbsp; X = Export &nbsp;·&nbsp; <b>·</b> = not applicable</div>
                    <?= renderModuleGrid('e', []) ?>
                </div><!-- /#permTableBody -->
                <p style="color:var(--text-muted);font-size:12px;margin-top:8px;">
                    <i class="fa fa-info-circle"></i> View is the parent: Add/Edit/Delete/Export imply View. Disabling View hides the sidebar item and blocks the page for that admin.
                </p>

                <div style="margin-top:22px;">
                    <h4 style="margin:0 0 10px;color:var(--text-main);">
                        <i class="fa fa-table-columns" style="color:var(--ds-info);margin-right:8px;"></i>Customer Profile Tabs
                    </h4>
                    <?= renderToggleGrid('tabs', 'e', []) ?>
                </div>

                <div style="margin-top:22px;">
                    <h4 style="margin:0 0 10px;color:var(--text-main);">
                        <i class="fa fa-bolt" style="color:var(--ds-violet);margin-right:8px;"></i>Customer Actions
                    </h4>
                    <?= renderToggleGrid('actions', 'e', []) ?>
                </div>
            </div>

            <div style="margin-top:20px;display:flex;gap:10px;">
                <button class="btn" name="update_permissions" style="background:var(--ds-accent);">
                    <i class="fa fa-save"></i> Save Changes
                </button>
                <button type="button" class="btn" onclick="document.getElementById('editAdminModal').style.display='none'"
                    style="background:var(--ds-ink-3);">Cancel</button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
</div>

</div><!-- /main -->

<?php include 'includes/footer.php'; ?>

<script>
/* Admin data from PHP */
const adminData = {
<?php
$admins_result2 = $conn->query("SELECT a.*, b.name AS branch_name FROM admins a LEFT JOIN branches b ON a.branch_id = b.id");
$admin_js = [];
while ($a = $admins_result2->fetch_assoc()) {
    $perm = json_decode($a['permissions'] ?? '{}', true);
    $admin_js[$a['id']] = [
        'id'                   => $a['id'],
        'username'             => $a['username'],
        'role'                 => $a['role'],
        'branch_id'            => $a['branch_id'],
        'cashdesk'             => !empty($perm['cashdesk']) ? 1 : 0,
        'call_center_enabled'  => !empty($a['call_center_enabled']) ? 1 : 0,
        'sip_ext'              => $a['sip_ext'] ?? '',
        'modules'              => $perm['modules'] ?? (object)[],
        'tabs'                 => array_key_exists('tabs', $perm) ? $perm['tabs'] : null,
        'actions'              => array_key_exists('actions', $perm) ? $perm['actions'] : null,
        'role_id'              => (int)($a['role_id'] ?? 0),
    ];
}
foreach ($admin_js as $id => $data) {
    echo $id . ': ' . json_encode($data) . ",\n";
}
?>
};

const ALL_MODULES  = <?= json_encode($ALL_MODULES) ?>;
const ALL_TABS     = <?= json_encode(array_column($CATALOGUE['tabs'], 'key')) ?>;
const ALL_ACTIONS  = <?= json_encode(array_column($CATALOGUE['actions'], 'key')) ?>;

/* Role templates: { id: { name, base_role, modules:{}, tabs:{}, actions:{} } } */
const ROLE_TEMPLATES = <?php
    $tpl_js = [];
    foreach ($role_templates as $t) {
        $p = $t['perms'];
        $tpl_js[$t['id']] = [
            'name'      => $t['name'],
            'base_role' => $t['base_role'] ?? 'support',
            'modules'   => $p['modules'] ?? [],
            'tabs'      => array_key_exists('tabs', $p) ? $p['tabs'] : null,
            'actions'   => array_key_exists('actions', $p) ? $p['actions'] : null,
            'cashdesk'  => !empty($p['cashdesk']) ? 1 : 0,
        ];
    }
    echo json_encode($tpl_js);
?>;

/**
 * Prefill a permission form from a role template.
 *   prefix 'add' → Add Admin form, 'e' → Edit Admin modal.
 * Passing an empty id only clears the hidden role_id (leaves the grid alone).
 */
function applyTemplate(prefix, roleId) {
    const hidden = document.getElementById(prefix === 'add' ? 'addRoleId' : 'editRoleId');
    if (hidden) hidden.value = roleId || '';

    if (!roleId) return;
    const t = ROLE_TEMPLATES[roleId];
    if (!t) return;

    /* base system role */
    const roleSel = document.getElementById(prefix === 'add' ? 'addRole' : 'editRole');
    if (roleSel && t.base_role) roleSel.value = t.base_role;

    /* 5-verb grid — same legacy derivation the server uses */
    ALL_MODULES.forEach(function(key) {
        const node = (t.modules && t.modules[key]) || {};
        ['view','add','edit','delete','export'].forEach(function(verb){
            const el = document.getElementById(prefix + '_' + verb + '_' + key);
            if (!el) return;
            let val = node[verb];
            if (val === undefined || val === null) {
                if (verb === 'export')                       val = node.view;
                else if (verb === 'add' || verb === 'delete') val = node.edit;
            }
            el.checked = !!val;
        });
    });

    /* tabs — null means "legacy: all on" */
    ALL_TABS.forEach(function(k){
        const el = document.getElementById(prefix + '_tabs_' + k);
        if (!el) return;
        el.checked = (t.tabs === null || t.tabs === undefined) ? true : !!t.tabs[k];
    });

    /* actions — null means "legacy: follow customers.edit" */
    const legacyAct = !!(t.modules && t.modules.customers && t.modules.customers.edit);
    ALL_ACTIONS.forEach(function(k){
        const el = document.getElementById(prefix + '_actions_' + k);
        if (!el) return;
        el.checked = (t.actions === null || t.actions === undefined) ? legacyAct : !!t.actions[k];
    });

    /* cashdesk */
    const cd = document.getElementById(prefix === 'add' ? 'addCashdesk' : 'editCashdesk');
    if (cd) cd.checked = !!t.cashdesk;
}

function openEditModal(adminId) {
    const a = adminData[adminId];
    if (!a) return;

    document.getElementById('editAdminId').value    = a.id;
    document.getElementById('editUsername').value   = a.username;
    document.getElementById('editRole').value       = a.role;
    document.getElementById('editBranch').value     = a.branch_id || '';
    document.getElementById('editCashdesk').checked = !!a.cashdesk;
    var __tpl = document.getElementById('editTemplate');
    if (__tpl) __tpl.value = a.role_id ? String(a.role_id) : '';
    var __rid = document.getElementById('editRoleId');
    if (__rid) __rid.value = a.role_id ? String(a.role_id) : '';
    document.getElementById('cc_edit').checked      = !!a.call_center_enabled;
    document.getElementById('editSipExt').value     = a.sip_ext || '';
    document.getElementById('sip_edit').style.display = a.call_center_enabled ? 'block' : 'none';

    /* Modules — set each verb, mirroring auth.php's legacy derivation */
    const mods = a.modules || {};
    ALL_MODULES.forEach(function(key) {
        const node = mods[key] || {};
        ['view','add','edit','delete','export'].forEach(function(verb){
            const el = document.getElementById('e_' + verb + '_' + key);
            if (!el) return;
            let val = node[verb];
            if (val === undefined || val === null) {
                if (verb === 'export')                 val = node.view;
                else if (verb === 'add' || verb === 'delete') val = node.edit;
            }
            el.checked = !!val;
        });
    });

    /* Tabs — null means "pre-upgrade account", so show all */
    const tabs = a.tabs;
    ALL_TABS.forEach(function(k){
        const el = document.getElementById('e_tabs_' + k);
        if (el) el.checked = (tabs === null || tabs === undefined) ? true : !!tabs[k];
    });

    /* Actions — null means legacy, which was gated by canEdit('customers') */
    const acts = a.actions;
    const legacyAct = !!(mods['customers'] && mods['customers'].edit);
    ALL_ACTIONS.forEach(function(k){
        const el = document.getElementById('e_actions_' + k);
        if (el) el.checked = (acts === null || acts === undefined) ? legacyAct : !!acts[k];
    });

    /* Sync group header toggles */
    document.querySelectorAll('.pm-group-toggle').forEach(function(toggle) {
        syncGroupToggle(toggle.dataset.group);
    });

    document.getElementById('editAdminModal').style.display = 'block';
}

function setAllPerms(val) {
    ALL_MODULES.forEach(function(key) {
        ['view','add','edit','delete','export'].forEach(function(verb){
            const el = document.getElementById('e_' + verb + '_' + key);
            if (el) el.checked = !!val;
        });
    });
    ALL_TABS.forEach(function(k){ const el = document.getElementById('e_tabs_'+k); if (el) el.checked = !!val; });
    ALL_ACTIONS.forEach(function(k){ const el = document.getElementById('e_actions_'+k); if (el) el.checked = !!val; });
    document.querySelectorAll('.pm-group-toggle').forEach(function(t) { t.checked = !!val; t.indeterminate = false; });
}

function toggleSIP(rowId, checkId) {
    const chk = document.getElementById(checkId);
    const row = document.getElementById(rowId);
    if (chk && row) row.style.display = chk.checked ? 'block' : 'none';
}

/* Balance Modal */
function openBalanceModal(adminId, username, balance) {
    document.getElementById('balanceAdminId').value    = adminId;
    document.getElementById('balanceAdminName').innerText = username;
    document.getElementById('balanceCurrent').innerText   = balance;
    document.getElementById('balanceCurrentValue').value  = balance;
    document.getElementById('balanceAmount').value = '';
    document.getElementById('balanceModal').style.display = 'block';
}

function submitBalance(type) {
    const adminId = document.getElementById('balanceAdminId').value;
    const amount  = parseFloat(document.getElementById('balanceAmount').value);
    const current = parseFloat(document.getElementById('balanceCurrentValue').value);

    if (isNaN(amount) || amount <= 0) { alert('Enter a valid amount'); return; }
    if (type === 'deduct' && amount > current) {
        alert('Cannot pay back more than current balance (Rs ' + current + ')'); return;
    }

    const fd = new FormData();
    fd.append('admin_id', adminId);
    fd.append('amount', amount);
    fd.append('csrf_token', '<?= csrf_token() ?>');

    fetch(type === 'deposit' ? 'deposit.php' : 'deduct.php', { method:'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.status === 'success') {
                alert('✅ ' + (type==='deposit'?'Deposit':'Pay Back') + ' successful. New balance: Rs ' + data.new_balance);
                location.reload();
            } else {
                alert('❌ Error: ' + data.message);
            }
        })
        .catch(() => alert('❌ Network error. Try again.'));
}
</script>
