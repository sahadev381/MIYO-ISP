<?php
/* sidebar.php — permission-aware navigation.
   Presentation lives entirely in assets/css/ds/shell.css. There used to be a
   ~200 line inline <style> block here that re-declared every .sb-* rule with
   its own hex colours, which is why the sidebar ignored the design system and
   why mobile overrides could never win. Do not add styles back to this file. */

/* Read logo: try config_key row first (reliable), fallback to column */
$logo = null;
$lr1  = $conn->query("SELECT config_value FROM system_config WHERE config_key='logo' AND config_value!='' LIMIT 1");
if ($lr1 && $lr1->num_rows > 0) {
    $logo = $lr1->fetch_assoc()['config_value'];
}
if (!$logo) {
    $lr2 = $conn->query("SELECT logo FROM system_config WHERE logo IS NOT NULL AND logo!='' LIMIT 1");
    if ($lr2 && $lr2->num_rows > 0) $logo = $lr2->fetch_assoc()['logo'];
}
$_active  = $active ?? '';

/* ── Accordion metadata ─────────────────────────────────────────────────────
   Each group declares which $active values belong to it. The same map drives
   both the server-rendered default `open` class and the data attribute the
   accordion script reads, so the two can never drift apart.

   Reports, Logs and Settings previously had no condition at all, so those
   groups never opened on their own pages: you clicked a sub-link, the page
   reloaded, and the menu you came from was collapsed again. Customers,
   Finances and Network did open — which is why the sidebar behaved
   differently depending on which section you were in. */
$_here = basename($_SERVER['PHP_SELF']);

$_sb_groups = [
    'customers' => ['main_dashboard', 'dashboard', 'users', 'user_add', 'import'],
    'finances'  => ['financial'],
    'network'   => ['nas', 'olt', 'splitters', 'map', 'ip_management'],
    'reports'   => ['reports'],
    'logs'      => ['logs'],
    'settings'  => ['admin', 'plans', 'settings', 'design_system'],
];

/* A few pages never declare $active, so they are matched by filename. */
$_sb_by_file = [
    'call_report.php' => 'reports',
    'branches.php'    => 'settings',
    'system_info.php' => 'settings',
];

$_sb_current = $_sb_by_file[$_here] ?? null;
if ($_sb_current === null) {
    foreach ($_sb_groups as $_sb_key => $_sb_vals) {
        if (in_array($_active, $_sb_vals, true)) { $_sb_current = $_sb_key; break; }
    }
}

/* ` open` + the two data attributes for one group. */
$_sb_open  = fn(string $g): string => $_sb_current === $g ? ' open' : '';
$_sb_flags = fn(string $g): string => ' data-sb-group="' . $g . '"'
                                   . ' data-sb-active="' . ($_sb_current === $g ? '1' : '0') . '"';
/* ` active` for a sub-link, matched by filename. */
$_sb_sub   = fn(string ...$files): string => in_array($_here, $files, true) ? ' active' : '';
?>


<div class="novsidebar">
<div id="sidebar1" class="sidebar">

    <!-- Logo -->
    <div class="sb-logo">
        <?php
        /* Verify file actually exists on disk before rendering img */
        $logo_path = $logo ?? '';
        $logo_abs  = $logo_path ? __DIR__ . '/../uploads/' . $logo_path : '';
        $logo_ok   = $logo_path && file_exists($logo_abs) && filesize($logo_abs) > 0;
        $logo_src  = $logo_ok ? '/isp-system/uploads/' . htmlspecialchars($logo_path) . '?v=' . filemtime($logo_abs) : '';
        ?>
        <?php if ($logo_ok): ?>
        <img src="<?= $logo_src ?>" alt="ISP System">
        <?php else: ?>
        <div class="sb-logo-fallback">
            <i class="fa fa-tower-broadcast"></i>
            <span>ISP System</span>
        </div>
        <?php endif; ?>
    </div>

    <!-- Navigation -->
    <div class="sb-nav">
    <ul style="list-style:none;padding:0;margin:0;">

        <?php if (canView('dashboard')): ?>
        <li class="sb-item">
            <a href="/isp-system/main_dashboard.php"
               class="sb-link <?= $_active === 'main_dashboard' ? 'active' : '' ?>" data-tip="Dashboard">
                <i class="fa fa-gauge-high sb-icon"></i>
                <span class="sb-label">Dashboard</span>
            </a>
        </li>
        <?php endif; ?>

        <?php if (canView('customers')): ?>
        <li class="sb-item<?= $_sb_open('customers') ?>"<?= $_sb_flags('customers') ?>>
            <div class="sb-link" data-tip="Customers">
                <i class="fa fa-users sb-icon"></i>
                <span class="sb-label">Customers</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li>
                    <a href="/isp-system/dashboard.php"
                       class="sb-sub-link <?= $_active === 'dashboard' ? 'active' : '' ?>">
                        <i class="fa fa-chart-pie" style="font-size:11px;color:var(--ds-ink-3);"></i> Overview
                    </a>
                </li>
                <li>
                    <a href="/isp-system/users.php"
                       class="sb-sub-link <?= $_active === 'users' ? 'active' : '' ?>">
                        <i class="fa fa-list" style="font-size:11px;color:var(--ds-ink-3);"></i> User List
                    </a>
                </li>
                <?php if (canEdit('customers')): ?>
                <li>
                    <a href="/isp-system/user_add.php"
                       class="sb-sub-link <?= $_active === 'user_add' ? 'active' : '' ?>">
                        <i class="fa fa-user-plus" style="font-size:11px;color:var(--ds-ink-3);"></i> Add Customer
                    </a>
                </li>
                <?php endif; ?>
                <?php if (canEdit('import')): ?>
                <li>
                    <a href="/isp-system/import_customers.php" class="sb-sub-link<?= $_sb_sub('import_customers.php') ?>">
                        <i class="fa fa-file-import" style="font-size:11px;color:var(--ds-ink-3);"></i> Import CSV
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('financial')): ?>
        <li class="sb-item<?= $_sb_open('finances') ?>"<?= $_sb_flags('finances') ?>>
            <div class="sb-link" data-tip="Finances">
                <i class="fa fa-credit-card sb-icon"></i>
                <span class="sb-label">Finances</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li>
                    <a href="/isp-system/finance_dashboard.php"
                       class="sb-sub-link <?= $_active === 'financial' && (basename($_SERVER['PHP_SELF'])==='finance_dashboard.php' || basename($_SERVER['PHP_SELF'])==='financial.php') ? 'active' : '' ?>">
                        <i class="fa fa-gauge-high" style="font-size:11px;color:var(--ds-ink-3);"></i> Dashboard
                    </a>
                </li>
                <li>
                    <a href="/isp-system/finance_invoices.php"
                       class="sb-sub-link <?= basename($_SERVER['PHP_SELF'])==='finance_invoices.php' ? 'active' : '' ?>">
                        <i class="fa fa-file-invoice" style="font-size:11px;color:var(--ds-ink-3);"></i> Invoices
                    </a>
                </li>
                <li>
                    <a href="/isp-system/finance_collection.php"
                       class="sb-sub-link <?= basename($_SERVER['PHP_SELF'])==='finance_collection.php' ? 'active' : '' ?>">
                        <i class="fa fa-calendar-check" style="font-size:11px;color:var(--ds-ink-3);"></i> Collection
                    </a>
                </li>
                <li>
                    <a href="/isp-system/finance_balances.php"
                       class="sb-sub-link <?= basename($_SERVER['PHP_SELF'])==='finance_balances.php' ? 'active' : '' ?>">
                        <i class="fa fa-wallet" style="font-size:11px;color:var(--ds-ink-3);"></i> Balances
                    </a>
                </li>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('tickets')): ?>
        <li class="sb-item">
            <a href="/isp-system/tickets.php"
               class="sb-link <?= $_active === 'tickets' ? 'active' : '' ?>" data-tip="Tickets">
                <i class="fa fa-headset sb-icon"></i>
                <span class="sb-label">Tickets</span>
            </a>
        </li>
        <?php endif; ?>

        <?php if (canView('online')): ?>
        <li class="sb-item">
            <a href="/isp-system/online.php"
               class="sb-link <?= $_active === 'online' ? 'active' : '' ?>" data-tip="Online Users">
                <i class="fa fa-signal sb-icon"></i>
                <span class="sb-label">Online Users</span>
            </a>
        </li>
        <?php endif; ?>

        <?php if (canView('fup')): ?>
        <li class="sb-item">
            <a href="/isp-system/fup_status.php"
               class="sb-link <?= $_active === 'fup' ? 'active' : '' ?>" data-tip="Fair Usage Policy">
                <i class="fa fa-arrows-left-right sb-icon"></i>
                <span class="sb-label">Fair Usage Policy</span>
            </a>
        </li>
        <?php endif; ?>

        <?php if (canView('call_center')): ?>
        <li class="sb-item">
            <a href="/isp-system/call_center/index.php"
               class="sb-link <?= $_active === 'call_center' ? 'active' : '' ?>" data-tip="Call Center">
                <i class="fa fa-phone-volume sb-icon"></i>
                <span class="sb-label">Call Center</span>
            </a>
        </li>
        <?php endif; ?>

        <?php if (canView('network')): ?>
        <li class="sb-item<?= $_sb_open('network') ?>"<?= $_sb_flags('network') ?>>
            <div class="sb-link" data-tip="Network">
                <i class="fa fa-network-wired sb-icon"></i>
                <span class="sb-label">Network</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li>
                    <a href="/isp-system/nas.php"
                       class="sb-sub-link <?= $_active === 'nas' ? 'active' : '' ?>">
                        <i class="fa fa-server" style="font-size:11px;color:var(--ds-ink-3);"></i> NAS / Routers
                    </a>
                </li>
                <li>
                    <a href="/isp-system/olt.php"
                       class="sb-sub-link <?= $_active === 'olt' ? 'active' : '' ?>">
                        <i class="fa fa-tower-cell" style="font-size:11px;color:var(--ds-ink-3);"></i> OLTs
                    </a>
                </li>
                <li>
                    <a href="/isp-system/splitters.php"
                       class="sb-sub-link <?= $_active === 'splitters' ? 'active' : '' ?>">
                        <i class="fa fa-code-branch" style="font-size:11px;color:var(--ds-ink-3);"></i> Splitters
                    </a>
                </li>
                <li>
                    <a href="/isp-system/map.php"
                       class="sb-sub-link <?= $_active === 'map' ? 'active' : '' ?>">
                        <i class="fa fa-map-location-dot" style="font-size:11px;color:var(--ds-ink-3);"></i> Fiber Map
                    </a>
                </li>
                <li>
                    <a href="/isp-system/ip_management.php"
                       class="sb-sub-link <?= $_active === 'ip_management' ? 'active' : '' ?>">
                        <i class="fa fa-network-wired" style="font-size:11px;color:var(--ds-ink-3);"></i> IP Management
                    </a>
                </li>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('inventory')): ?>
        <li class="sb-item">
            <a href="/isp-system/inventory.php"
               class="sb-link <?= $_active === 'inventory' ? 'active' : '' ?>" data-tip="Inventory">
                <i class="fa fa-boxes-stacked sb-icon"></i>
                <span class="sb-label">Inventory</span>
            </a>
        </li>
        <?php endif; ?>

        <?php if (canView('reports')): ?>
        <li class="sb-item<?= $_sb_open('reports') ?>"<?= $_sb_flags('reports') ?>>
            <div class="sb-link" data-tip="Reports">
                <i class="fa fa-chart-bar sb-icon"></i>
                <span class="sb-label">Reports</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li><a href="/isp-system/report/expired_users.php" class="sb-sub-link<?= $_sb_sub('expired_users.php') ?>">
                    <i class="fa fa-user-xmark" style="font-size:11px;color:var(--ds-ink-3);"></i> Expired Users</a></li>
                <li><a href="/isp-system/report/expiring_users.php" class="sb-sub-link<?= $_sb_sub('expiring_users.php') ?>">
                    <i class="fa fa-clock" style="font-size:11px;color:var(--ds-ink-3);"></i> Expiring Users</a></li>
                <li><a href="/isp-system/report/new_users.php" class="sb-sub-link<?= $_sb_sub('new_users.php') ?>">
                    <i class="fa fa-user-plus" style="font-size:11px;color:var(--ds-ink-3);"></i> New Users</a></li>
                <li><a href="/isp-system/report/active_users.php" class="sb-sub-link<?= $_sb_sub('active_users.php') ?>">
                    <i class="fa fa-wifi" style="font-size:11px;color:var(--ds-ink-3);"></i> Active Users</a></li>
                <?php if (canView('call_center')): ?>
                <li><a href="/isp-system/report/call_report.php" class="sb-sub-link<?= $_sb_sub('call_report.php') ?>">
                    <i class="fa fa-phone" style="font-size:11px;color:var(--ds-ink-3);"></i> Call Report</a></li>
                <?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('logs')): ?>
        <li class="sb-item<?= $_sb_open('logs') ?>"<?= $_sb_flags('logs') ?>>
            <div class="sb-link" data-tip="Logs">
                <i class="fa fa-scroll sb-icon"></i>
                <span class="sb-label">Logs</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li><a href="/isp-system/report/auth_log_view.php" class="sb-sub-link<?= $_sb_sub('auth_log_view.php') ?>">
                    <i class="fa fa-shield" style="font-size:11px;color:var(--ds-ink-3);"></i> Auth Logs</a></li>
                <li><a href="/isp-system/report/activity_log_view.php" class="sb-sub-link<?= $_sb_sub('activity_log_view.php') ?>">
                    <i class="fa fa-clock-rotate-left" style="font-size:11px;color:var(--ds-ink-3);"></i> Activity Logs</a></li>
                <li><a href="/isp-system/report/radius_logs.php" class="sb-sub-link<?= $_sb_sub('radius_logs.php') ?>">
                    <i class="fa fa-terminal" style="font-size:11px;color:var(--ds-ink-3);"></i> RADIUS Logs</a></li>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('settings') || canView('plans') || canView('admin_users')): ?>
        <li class="sb-item<?= $_sb_open('settings') ?>"<?= $_sb_flags('settings') ?>>
            <div class="sb-link" data-tip="Settings">
                <i class="fa fa-sliders sb-icon"></i>
                <span class="sb-label">Settings</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <?php if (canView('admin_users')): ?>
                <li><a href="/isp-system/admin.php" class="sb-sub-link<?= $_sb_sub('admin.php') ?>">
                    <i class="fa fa-users-gear" style="font-size:11px;color:var(--ds-ink-3);"></i> Admin Users</a></li>
                <li><a href="/isp-system/roles.php" class="sb-sub-link<?= $_sb_sub('roles.php') ?>">
                    <i class="fa fa-shield-halved" style="font-size:11px;color:var(--ds-ink-3);"></i> Role Templates</a></li>
                <?php endif; ?>
                <?php if (isSuperAdmin()): ?>
                <li><a href="/isp-system/branches.php" class="sb-sub-link<?= $_sb_sub('branches.php') ?>">
                    <i class="fa fa-sitemap" style="font-size:11px;color:var(--ds-ink-3);"></i> Branches</a></li>
                <?php endif; ?>
                <?php if (canView('plans')): ?>
                <li><a href="/isp-system/plans.php" class="sb-sub-link<?= $_sb_sub('plans.php') ?>">
                    <i class="fa fa-list-check" style="font-size:11px;color:var(--ds-ink-3);"></i> Plans</a></li>
                <?php endif; ?>
                <?php if (canView('settings')): ?>
                <li><a href="/isp-system/system_config.php" class="sb-sub-link<?= $_sb_sub('system_config.php') ?>">
                    <i class="fa fa-gear" style="font-size:11px;color:var(--ds-ink-3);"></i> System Config</a></li>
                <li><a href="/isp-system/system_info.php" class="sb-sub-link<?= $_sb_sub('system_info.php') ?>">
                    <i class="fa fa-circle-info" style="font-size:11px;color:var(--ds-ink-3);"></i> System Info</a></li>
                <?php endif; ?>
                <?php if (isSuperAdmin()): ?>
                <li><a href="/isp-system/backup_restore.php" class="sb-sub-link<?= $_sb_sub('backup_restore.php') ?>">
                    <i class="fa fa-database" style="font-size:11px;color:var(--ds-ink-3);"></i> Backup &amp; Restore</a></li>
                <li><a href="/isp-system/ai_settings.php" class="sb-sub-link<?= $_sb_sub('ai_settings.php') ?>">
                    <i class="fa fa-robot" style="font-size:11px;color:var(--ds-ink-3);"></i> AI Assistant</a></li>
                <li><a href="/isp-system/design-system.php" class="sb-sub-link<?= $_sb_sub('design-system.php') ?>">
                    <i class="fa fa-swatchbook" style="font-size:11px;color:var(--ds-ink-3);"></i> Design System</a></li>
                <?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <li>
            <hr class="sb-divider">
        </li>

        <li class="sb-item">
            <a href="/isp-system/logout.php" class="sb-link sb-logout" data-tip="Logout">
                <i class="fa fa-right-from-bracket sb-icon"></i>
                <span class="sb-label">Logout</span>
            </a>
        </li>

    </ul>
    </div><!-- /sb-nav -->

</div>
</div><!-- /novsidebar -->
