<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/lang.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: /isp-system/index.php");
    exit;
}

$USER_ID   = $_SESSION['user_id'];
$ROLE      = $_SESSION['role'] ?? '';
$BRANCH_ID = $_SESSION['branch_id'] ?? null;

/* Branch check for non-superadmin */
if ($ROLE !== 'superadmin' && $BRANCH_ID === null) {
    die("Branch not assigned to your account. Please contact Super Admin.");
}

/* ==================================================
   IDLE AUTO-LOGOUT  (Settings -> System Configuration -> login_timeout)
   The settings page has always promised "Admins auto-logged out after
   this idle time" — the timer existed nowhere. Implemented here, where
   every admin page already passes: after login_timeout minutes with no
   request, the session is destroyed and the admin lands on the login
   screen. 0 (the default) keeps the old behaviour: no auto-logout.
   Every request refreshes the timestamp, so it measures true inactivity.
   ================================================== */
$__idle_min = 0;
if (isset($GLOBALS['__ISP_SETTINGS']['login_timeout'])) {
    $__idle_min = (int)$GLOBALS['__ISP_SETTINGS']['login_timeout'];
} elseif (isset($conn) && $conn instanceof mysqli) {
    /* config.php was not included first (should not happen, but pages are
       hand-assembled) — fall back to a direct read rather than skipping. */
    $__q = @$conn->query("SELECT config_value FROM system_config WHERE config_key='login_timeout' LIMIT 1");
    if ($__q && $__q->num_rows) $__idle_min = (int)$__q->fetch_assoc()['config_value'];
}
if ($__idle_min > 0) {
    $__last = $_SESSION['last_activity'] ?? null;
    if ($__last !== null && (time() - (int)$__last) > $__idle_min * 60) {
        session_unset();
        session_destroy();
        header("Location: /isp-system/index.php?err=idle");
        exit;
    }
    $_SESSION['last_activity'] = time();
}
unset($__idle_min, $__last, $__q);

/* ==================================================
   PERMISSIONS SYSTEM
   permissions JSON stored in admins.permissions
   Structure:
   {
     "cashdesk": 1,
     "modules": {
       "dashboard":    {"view":1,"edit":0},
       "customers":    {"view":1,"edit":1},
       "financial":    {"view":0,"edit":0},
       "plans":        {"view":1,"edit":0},
       "network":      {"view":1,"edit":0},
       "reports":      {"view":1,"edit":0},
       "tickets":      {"view":1,"edit":1},
       "online":       {"view":1,"edit":0},
       "inventory":    {"view":0,"edit":0},
       "call_center":  {"view":0,"edit":0},
       "fup":          {"view":1,"edit":0},
       "import":       {"view":0,"edit":0},
       "logs":         {"view":0,"edit":0},
       "admin_users":  {"view":0,"edit":0},
       "settings":     {"view":0,"edit":0}
     }
   }
================================================== */

/* Load admin permissions from DB (cached in session) */
if (!isset($_SESSION['permissions_loaded']) || $_SESSION['permissions_loaded'] !== $USER_ID) {
    $prow = $conn->query("SELECT permissions FROM admins WHERE id=" . (int)$USER_ID)->fetch_assoc();
    $pdata = json_decode($prow['permissions'] ?? '{}', true);
    $_SESSION['user_permissions'] = $pdata;
    $_SESSION['permissions_loaded'] = $USER_ID;
}

$_PERMISSIONS = $_SESSION['user_permissions'] ?? [];

/* Shared catalogue — one source of truth for admin.php + roles.php */
require_once __DIR__ . '/permissions_catalogue.php';

/* ==================================================
   HELPER FUNCTIONS
================================================== */

function isSuperAdmin() {
    return ($_SESSION['role'] ?? '') === 'superadmin';
}

function isBranchAdmin() {
    return ($_SESSION['role'] ?? '') === 'manager';
}

/* ==================================================
   PERMISSION RESOLUTION
   View is the parent verb: Add/Edit/Delete/Export imply View.
   Backward compatibility for accounts saved before the 5-verb model:
     • a missing add/delete/export key is derived from edit (export from view)
     • a missing sub-module key inherits its catalogue parent
     • a virtual parent (e.g. "network") aggregates its children
================================================== */

function _perm_node($module) {
    global $_PERMISSIONS;
    $mods = $_PERMISSIONS['modules'] ?? [];

    if (isset($mods[$module]) && is_array($mods[$module])) return $mods[$module];

    /* walk up the catalogue parent chain */
    $map = isp_perm_module_map();
    $p   = $map[$module]['parent'] ?? null;
    while ($p) {
        if (isset($mods[$p]) && is_array($mods[$p])) return $mods[$p];
        $p = $map[$p]['parent'] ?? null;
    }

    /* virtual parent — aggregate children (legacy "network"/"financial" etc.) */
    $children = isp_perm_children($module);
    if ($children) {
        $agg   = ['view' => 0, 'add' => 0, 'edit' => 0, 'delete' => 0, 'export' => 0];
        $found = false;
        foreach ($children as $c) {
            if (isset($mods[$c]) && is_array($mods[$c])) {
                $found = true;
                foreach ($agg as $v => $_) if (!empty($mods[$c][$v])) $agg[$v] = 1;
            }
        }
        if ($found) return $agg;
    }
    return null;
}

function _perm_has($module, $verb) {
    if (isSuperAdmin()) return true;
    $node = _perm_node($module);
    if ($node === null) return false;
    if ($verb === 'view') return !empty($node['view']);
    if (array_key_exists($verb, $node)) return !empty($node[$verb]);
    /* legacy derivation */
    if ($verb === 'export') return !empty($node['view']);
    return !empty($node['edit']);           /* add / delete */
}

function canView($module)   { return _perm_has($module, 'view'); }
function canEdit($module)   { return _perm_has($module, 'edit'); }
function canAdd($module)    { return _perm_has($module, 'add'); }
function canDelete($module) { return _perm_has($module, 'delete'); }
function canExport($module) { return _perm_has($module, 'export'); }

/** Customer Profile tab — defaults to visible for pre-upgrade accounts. */
function canTab($tab) {
    global $_PERMISSIONS;
    if (isSuperAdmin()) return true;
    if (!isset($_PERMISSIONS['tabs']) || !is_array($_PERMISSIONS['tabs'])) return true;
    return !empty($_PERMISSIONS['tabs'][$tab]);
}

/** Customer action — pre-upgrade accounts fall back to the old canEdit('customers'). */
function canAction($action) {
    global $_PERMISSIONS;
    if (isSuperAdmin()) return true;
    if (!isset($_PERMISSIONS['actions']) || !is_array($_PERMISSIONS['actions'])) {
        return canEdit('customers');
    }
    return !empty($_PERMISSIONS['actions'][$action]);
}

/** Shared 403 renderer — JSON for AJAX, HTML for page loads. */
function _deny_perm($msg = 'You do not have permission to perform this action.') {
    http_response_code(403);
    $wantsJson = (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
        || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest')
        || (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false);
    if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Permission denied', 'message' => $msg]);
        exit;
    }
    echo "<!DOCTYPE html><html><head><title>Access Denied</title>
    <link rel='stylesheet' href='/isp-system/assets/css/theme.css'>
    </head><body style='display:flex;align-items:center;justify-content:center;height:100vh;'>
    <div style='text-align:center;background:var(--bg-card);padding:40px;border-radius:16px;border:1px solid var(--border-color);'>
    <i class='fa fa-lock' style='font-size:48px;color:#ef4444;margin-bottom:20px;display:block;'></i>
    <h2 style='color:var(--text-main);'>Access Denied</h2>
    <p style='color:var(--text-muted);'>" . htmlspecialchars($msg) . "</p>
    <a href='javascript:history.back()' style='background:#3b82f6;color:#fff;padding:10px 20px;border-radius:8px;text-decoration:none;display:inline-block;margin-top:15px;'>Go Back</a>
    </div></body></html>";
    exit;
}

function requireView($module)   { if (!canView($module))   _deny_perm('You do not have permission to view this module.'); }
function requireEdit($module)   { if (!canEdit($module))   _deny_perm('You do not have permission to edit this module.'); }
function requireAdd($module)    { if (!canAdd($module))    _deny_perm('You do not have permission to add records here.'); }
function requireDelete($module) { if (!canDelete($module)) _deny_perm('You do not have permission to delete records here.'); }
function requireExport($module) { if (!canExport($module)) _deny_perm('You do not have permission to export this data.'); }
function requireTab($tab)       { if (!canTab($tab))       _deny_perm('You do not have permission to view this tab.'); }
function requireAction($action) { if (!canAction($action)) _deny_perm('You do not have permission to perform this action.'); }

/**
 * Check cashdesk permission
 */
function hasCashDesk() {
    global $_PERMISSIONS;
    if (isSuperAdmin()) return true;
    if (!empty($_PERMISSIONS['cashdesk'])) return true;
    return !empty($_PERMISSIONS['modules']['cashdesk']['view']);
}

/**
 * Apply branch filter to SQL queries
 * For non-superadmin, filter by their branch_id
 */
function branchWhere($tableAlias = '') {
    if (isSuperAdmin()) return '1=1';
    $branch_id = (int)($_SESSION['branch_id'] ?? 0);
    $col = $tableAlias ? "$tableAlias.branch_id" : "branch_id";
    return "$col = $branch_id";
}

/**
 * Apply branch WHERE clause (returns "WHERE ..." or "AND ...")
 */
function branchFilter($tableAlias = '', $hasWhere = false) {
    if (isSuperAdmin()) return '';
    $branch_id = (int)($_SESSION['branch_id'] ?? 0);
    $col = $tableAlias ? "$tableAlias.branch_id" : "branch_id";
    return ($hasWhere ? " AND " : " WHERE ") . "$col = $branch_id";
}

/**
 * Get branch_id for INSERT operations
 */
function getBranchId() {
    if (isSuperAdmin()) return null; // superadmin can assign any branch
    return (int)($_SESSION['branch_id'] ?? 0);
}

/* ==================================================
   MODULE SWITCHES
   Global on/off flags (Settings → Modules) — a different axis from the
   per-admin permissions above. Loaded here so every authenticated page can
   call moduleEnabled() / requireModule() without its own require.
================================================== */
require_once __DIR__ . '/modules.php';
