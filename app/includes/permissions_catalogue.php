<?php
/**
 * permissions_catalogue.php — ONE source of truth for the permission editor.
 *
 * Both admin.php (per-admin) and roles.php (templates) read this file, which
 * ends the old drift where admin.php knew 17 modules and roles.php only 15
 * (so saving a template silently wiped financial_dashboard + plan_items).
 *
 * Each module item:
 *   key    — storage key inside admins.permissions.modules
 *   label  — human label
 *   perms  — which verbs apply (view/add/edit/delete/export)
 *   parent — legacy fallback: if `key` is absent from stored JSON, inherit
 *            the parent's permissions (keeps pre-upgrade accounts working)
 *   hot    — destructive / high-risk badge
 *   sa     — superadmin-only (hidden from non-superadmin editors)
 *
 * Storage shape (admins.permissions):
 * {
 *   "cashdesk": 1,
 *   "modules": { "customers": {"view":1,"add":1,"edit":1,"delete":0,"export":1}, ... },
 *   "tabs":    { "overview":1, "renew":0, ... },
 *   "actions": { "change_plan":1, "delete_customer":0, ... }
 * }
 */

if (!function_exists('isp_perm_catalogue')) {

    function isp_perm_catalogue(): array
    {
        return [
            'groups' => [
                ['name' => 'Dashboard', 'icon' => 'fa-gauge-high', 'color' => '#2563eb', 'items' => [
                    ['key' => 'dashboard', 'label' => 'Main Dashboard', 'perms' => ['view'], 'note' => 'KPI overview'],
                ]],

                ['name' => 'Customers', 'icon' => 'fa-users', 'color' => '#16a34a', 'items' => [
                    ['key' => 'customers',      'label' => 'Customer List',       'perms' => ['view','add','edit','delete','export']],
                    ['key' => 'customer_types', 'label' => 'Customer Types',      'perms' => ['view','add','edit','delete'], 'parent' => 'customers'],
                    ['key' => 'import',         'label' => 'Import CSV',          'perms' => ['view','add']],
                    ['key' => 'bulk_edit',      'label' => 'Bulk Edit Customers', 'perms' => ['view','edit'], 'parent' => 'customers', 'hot' => true],
                ]],

                ['name' => 'Finances', 'icon' => 'fa-credit-card', 'color' => '#0d9488', 'items' => [
                    ['key' => 'financial',          'label' => 'Finance Dashboard', 'perms' => ['view']],
                    ['key' => 'finance_invoices',   'label' => 'Invoices',          'perms' => ['view','add','edit','delete'], 'parent' => 'financial'],
                    ['key' => 'finance_collection', 'label' => 'Collection',        'perms' => ['view','add'], 'parent' => 'financial'],
                    ['key' => 'finance_balances',   'label' => 'Balances',          'perms' => ['view','edit'], 'parent' => 'financial'],
                    ['key' => 'cashdesk',           'label' => 'Cash Desk Access',  'perms' => ['view']],
                ]],

                ['name' => 'Tickets', 'icon' => 'fa-headset', 'color' => '#dc2626', 'items' => [
                    ['key' => 'tickets',         'label' => 'Ticket List & Replies', 'perms' => ['view','add','edit','delete']],
                    ['key' => 'ticket_subjects', 'label' => 'Ticket Subjects',      'perms' => ['view','add','edit','delete'], 'parent' => 'tickets'],
                ]],

                ['name' => 'Online Users', 'icon' => 'fa-signal', 'color' => '#0891b2', 'items' => [
                    ['key' => 'online', 'label' => 'Online Sessions', 'perms' => ['view','delete'], 'note' => 'disconnect = delete'],
                ]],

                ['name' => 'Fair Usage Policy', 'icon' => 'fa-arrows-left-right', 'color' => '#7c3aed', 'items' => [
                    ['key' => 'fup', 'label' => 'FUP Status & Apply', 'perms' => ['view','edit']],
                ]],

                ['name' => 'Call Center', 'icon' => 'fa-phone-volume', 'color' => '#0891b2', 'items' => [
                    ['key' => 'call_center', 'label' => 'Call Center Panel', 'perms' => ['view','add','edit']],
                ]],

                ['name' => 'Network', 'icon' => 'fa-network-wired', 'color' => '#c2410c', 'items' => [
                    ['key' => 'nas',           'label' => 'NAS / Routers', 'perms' => ['view','add','edit','delete'], 'parent' => 'network'],
                    ['key' => 'olt',           'label' => 'OLTs',          'perms' => ['view','add','edit','delete'], 'parent' => 'network'],
                    ['key' => 'splitters',     'label' => 'Splitters',     'perms' => ['view','add','edit','delete'], 'parent' => 'network'],
                    ['key' => 'map',           'label' => 'Fiber Map',     'perms' => ['view','add','edit'], 'parent' => 'network'],
                    ['key' => 'ip_management', 'label' => 'IP Management', 'perms' => ['view','add','edit','delete'], 'parent' => 'network'],
                    ['key' => 'tr069',         'label' => 'TR-069 / ACS',  'perms' => ['view','edit'], 'parent' => 'network'],
                ]],

                ['name' => 'Inventory', 'icon' => 'fa-boxes-stacked', 'color' => '#92400e', 'items' => [
                    ['key' => 'inventory', 'label' => 'Inventory & Stock', 'perms' => ['view','add','edit','delete']],
                ]],

                ['name' => 'Reports', 'icon' => 'fa-chart-bar', 'color' => '#1d4ed8', 'items' => [
                    ['key' => 'reports', 'label' => 'Reports', 'perms' => ['view','export']],
                ]],

                ['name' => 'Logs', 'icon' => 'fa-scroll', 'color' => '#475569', 'items' => [
                    ['key' => 'logs', 'label' => 'Auth / Activity / RADIUS Logs', 'perms' => ['view']],
                ]],

                ['name' => 'Plans', 'icon' => 'fa-list-check', 'color' => '#0891b2', 'items' => [
                    ['key' => 'plans',      'label' => 'Plans',      'perms' => ['view','add','edit','delete']],
                    ['key' => 'plan_items', 'label' => 'Plan Items', 'perms' => ['view','add','edit','delete'], 'parent' => 'plans'],
                ]],

                ['name' => 'Admin Users', 'icon' => 'fa-users-gear', 'color' => '#6d28d9', 'items' => [
                    ['key' => 'admin_users', 'label' => 'Admin Users',    'perms' => ['view','add','edit','delete']],
                    ['key' => 'roles',       'label' => 'Role Templates', 'perms' => ['view','add','edit','delete']],
                ]],

                ['name' => 'Settings', 'icon' => 'fa-sliders', 'color' => '#64748b', 'items' => [
                    ['key' => 'settings',      'label' => 'System Config',    'perms' => ['view','edit']],
                    ['key' => 'modules',       'label' => 'Modules',          'perms' => ['view','edit'], 'parent' => 'settings'],
                    ['key' => 'notifications', 'label' => 'Notifications',    'perms' => ['view','edit'], 'parent' => 'settings'],
                    ['key' => 'system_info',   'label' => 'System Info',      'perms' => ['view'],        'parent' => 'settings'],
                    ['key' => 'branches',      'label' => 'Branches',         'perms' => ['view','add','edit','delete'], 'parent' => 'settings', 'sa' => true],
                    ['key' => 'backup',        'label' => 'Backup & Restore', 'perms' => ['view','edit'], 'parent' => 'settings', 'sa' => true],
                    ['key' => 'ai',            'label' => 'AI Assistant',     'perms' => ['view','edit'], 'parent' => 'settings', 'sa' => true],
                    ['key' => 'design_system', 'label' => 'Design System',    'perms' => ['view','edit'], 'parent' => 'settings', 'sa' => true],
                    ['key' => 'portal',         'label' => 'Portal & Domains', 'perms' => ['view','edit'], 'parent' => 'settings', 'sa' => true],
                    ['key' => 'api_keys',       'label' => 'Payment API Keys', 'perms' => ['view','edit'], 'parent' => 'settings', 'sa' => true],
                    ['key' => 'integration_keys','label' => 'Integration Keys', 'perms' => ['view','edit'], 'parent' => 'settings', 'sa' => true],
                ]],
            ],

            /* ── Customer Profile tabs (user_view.php) ─────────────────── */
            'tabs' => [
                ['key' => 'overview',    'label' => 'Overview',     'icon' => 'fa-gauge'],
                ['key' => 'renew',       'label' => 'Renew',        'icon' => 'fa-bolt'],
                ['key' => 'invoice',     'label' => 'Invoices',     'icon' => 'fa-file-invoice'],
                ['key' => 'usage',       'label' => 'Usage',        'icon' => 'fa-chart-area'],
                ['key' => 'log',         'label' => 'Auth Log',     'icon' => 'fa-list'],
                ['key' => 'live-graph',  'label' => 'Live Graph',   'icon' => 'fa-chart-line'],
                ['key' => 'graph-usage', 'label' => 'Usage Graph',  'icon' => 'fa-chart-bar'],
                ['key' => 'router',      'label' => 'Router Info',  'icon' => 'fa-microchip'],
                ['key' => 'ticket',      'label' => 'Tickets',      'icon' => 'fa-headset'],
                ['key' => 'edit',        'label' => 'Edit',         'icon' => 'fa-pen-to-square'],
                ['key' => 'activity',    'label' => 'Activity Log', 'icon' => 'fa-clock-rotate-left'],
            ],

            /* ── Customer actions (Actions menu + inline buttons) ──────── */
            'actions' => [
                ['key' => 'change_plan',     'label' => 'Change Plan',            'icon' => 'fa-wifi'],
                ['key' => 'change_password', 'label' => 'Change Password',        'icon' => 'fa-key'],
                ['key' => 'change_expiry',   'label' => 'Change Expiry',          'icon' => 'fa-calendar-days'],
                ['key' => 'grace',           'label' => 'Admin Grace',            'icon' => 'fa-shield-halved'],
                ['key' => 'hold',            'label' => 'Hold / Unhold',          'icon' => 'fa-pause-circle'],
                ['key' => 'activate',        'label' => 'Activate / Deactivate',  'icon' => 'fa-circle-check'],
                ['key' => 'disconnect',      'label' => 'Disconnect PPPoE',       'icon' => 'fa-power-off'],
                ['key' => 'conn_type',       'label' => 'Change Connection Type', 'icon' => 'fa-ethernet'],
                ['key' => 'static_ip',       'label' => 'Set Static IP',          'icon' => 'fa-network-wired'],
                ['key' => 'mac_lock',        'label' => 'MAC Lock / Unlock',      'icon' => 'fa-lock'],
                ['key' => 'ip_pool',         'label' => 'Set IP Pool',            'icon' => 'fa-layer-group'],
                ['key' => 'delete_customer', 'label' => 'Delete Customer',        'icon' => 'fa-trash', 'danger' => true],
                ['key' => 'bulk_edit',       'label' => 'Bulk Edit Customers',    'icon' => 'fa-layer-group', 'danger' => true],
            ],
        ];
    }

    /** Flat [key => ['label'=>..,'perms'=>..,'parent'=>..,'hot'=>..,'sa'=>..]] */
    function isp_perm_module_map(): array
    {
        static $map = null;
        if ($map !== null) return $map;
        $map = [];
        foreach (isp_perm_catalogue()['groups'] as $g) {
            foreach ($g['items'] as $it) $map[$it['key']] = $it;
        }
        return $map;
    }

    /** Children of a virtual parent key (used for legacy fallback). */
    function isp_perm_children(string $parent): array
    {
        $out = [];
        foreach (isp_perm_module_map() as $k => $it) {
            if (($it['parent'] ?? null) === $parent) $out[] = $k;
        }
        return $out;
    }

    /** Every module key in catalogue order. */
    function isp_perm_all_keys(): array
    {
        return array_keys(isp_perm_module_map());
    }

    /** All verbs a module supports. */
    function isp_perm_verbs(string $key): array
    {
        return isp_perm_module_map()[$key]['perms'] ?? ['view'];
    }

    /**
     * Build the permissions JSON from the submitted form.
     * Shared by admin.php (per-admin) and roles.php (templates) so the two
     * editors can never drift apart again.
     */
    function isp_perm_build_from_post(): string
    {
        $modules = [];
        foreach (isp_perm_all_keys() as $key) {
            $node = [];
            foreach (isp_perm_verbs($key) as $verb)
                $node[$verb] = isset($_POST['mod_'.$verb.'_'.$key]) ? 1 : 0;

            /* View is the parent verb */
            if (!empty($node['add']) || !empty($node['edit']) || !empty($node['delete']) || !empty($node['export']))
                $node['view'] = 1;
            if (empty($node['view']))
                foreach (['add','edit','delete','export'] as $v) if (isset($node[$v])) $node[$v] = 0;

            $modules[$key] = $node;
        }

        $tabs = [];
        foreach (isp_perm_catalogue()['tabs'] as $t)
            $tabs[$t['key']] = isset($_POST['tab_'.$t['key']]) ? 1 : 0;

        $actions = [];
        foreach (isp_perm_catalogue()['actions'] as $a)
            $actions[$a['key']] = isset($_POST['act_'.$a['key']]) ? 1 : 0;

        $cash = (!empty($modules['cashdesk']['view']) || !empty($_POST['cashdesk'])) ? 1 : 0;
        if (isset($modules['cashdesk'])) $modules['cashdesk']['view'] = $cash;

        return json_encode([
            'cashdesk' => $cash,
            'modules'  => $modules,
            'tabs'     => $tabs,
            'actions'  => $actions,
        ]);
    }
}
