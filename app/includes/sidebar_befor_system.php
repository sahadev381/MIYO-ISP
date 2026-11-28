<?php
/* sidebar.php — permission-aware navigation, light theme */
$logo_res = $conn->query("SELECT logo FROM system_config LIMIT 1");
$logo     = ($logo_res && $lr = $logo_res->fetch_assoc()) ? $lr['logo'] : null;
$_active  = $active ?? '';
?>

<style>
/* ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
   SIDEBAR — CLEAN LIGHT STYLE
   Works in both dark-page and light-page modes
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━ */
.sidebar {
 /*   background: #ffffff !important; */
    border-right: 1px solid #e2e8f0 !important;
    box-shadow: 2px 0 12px rgba(0,0,0,0.06) !important;
}

/* Logo strip */
.sb-logo {
    padding: 18px 20px 16px;
    border-bottom: 1px solid #f1f5f9;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 62px;
    background: var(--sidebar-bg);
}
body.dark .sb-logo { background: linear-gradient(135deg, #0c1727, #0f1c2e); }

.sb-logo img {
    max-height: 38px;
    max-width: 180px;
    object-fit: contain;
}

.sb-logo-fallback {
    display: none;
    align-items: center;
    gap: 9px;
    font-weight: 800;
    font-size: 17px;
    color: #1e293b;
    letter-spacing: -0.3px;
}

.sb-logo-fallback i { color: #3b82f6; font-size: 24px; }

/* Scroll area */
.sb-nav {
    padding: 10px 10px 20px;
    overflow-y: auto;
    overflow-x: hidden;
    scrollbar-width: thin;
    scrollbar-color: #e2e8f0 transparent;
    flex: 1;
}

/* Section label */
.sb-section-label {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 1px;
    color: #94a3b8;
    padding: 10px 12px 4px;
    margin-top: 4px;
}

/* Nav item wrapper */
.sb-item { margin-bottom: 2px; }

/* Direct link */
.sb-link {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 9px 12px;
    border-radius: 9px;
    text-decoration: none;
    color: #475569;
    font-size: 13px;
    font-weight: 500;
    transition: all 0.15s ease;
    cursor: pointer;
    border: none;
    background: transparent;
    width: 100%;
    position: relative;
}

.sb-link:hover {
    background: #f0f7ff;
    color: #2563eb;
    text-decoration: none;
}

.sb-link:hover .sb-icon { color: #3b82f6; }

.sb-link.active {
    background: linear-gradient(135deg, #eff6ff, #e0eaff);
    color: #1d4ed8;
    font-weight: 600;
    box-shadow: inset 3px 0 0 #3b82f6;
}

.sb-link.active .sb-icon { color: #2563eb; }

/* Icon */
.sb-icon {
    width: 17px;
    text-align: center;
    font-size: 14px;
    color: #94a3b8;
    flex-shrink: 0;
    transition: color 0.15s;
}

/* Label */
.sb-label { flex: 1; }

/* Dropdown chevron */
.sb-chevron {
    font-size: 9px;
    color: #cbd5e1;
    transition: transform 0.22s;
    margin-left: auto;
}

.sb-item.open > .sb-link .sb-chevron { transform: rotate(180deg); }
.sb-item.open > .sb-link { color: #2563eb; background: #f0f7ff; }
.sb-item.open > .sb-link .sb-icon { color: #3b82f6; }

/* Submenu */
.sb-sub {
    display: none;
    list-style: none;
    padding: 3px 0 4px 16px;
    margin: 0;
}

.sb-item.open > .sb-sub { display: block; }

.sb-sub-link {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 7px 10px;
    border-radius: 7px;
    text-decoration: none;
    color: #64748b;
    font-size: 12.5px;
    font-weight: 400;
    transition: all 0.15s;
    margin-bottom: 1px;
}

.sb-sub-link::before {
    content: '';
    width: 5px; height: 5px;
    border-radius: 50%;
    background: #cbd5e1;
    flex-shrink: 0;
    transition: background 0.15s;
}

.sb-sub-link:hover {
    background: #f0f7ff;
    color: #2563eb;
    text-decoration: none;
}

.sb-sub-link:hover::before { background: #3b82f6; }

.sb-sub-link.active {
    background: #eff6ff;
    color: #1d4ed8;
    font-weight: 600;
}

.sb-sub-link.active::before { background: #3b82f6; }

/* Divider */
.sb-divider {
    border: none;
    border-top: 1px solid #f1f5f9;
    margin: 8px 12px;
}

/* Logout */
.sb-logout {
    color: #ef4444 !important;
}
.sb-logout:hover { background: #fff1f2 !important; color: #dc2626 !important; }
.sb-logout .sb-icon { color: #ef4444 !important; }

/* Badge (ticket count etc) */
.sb-badge {
    background: #fee2e2;
    color: #dc2626;
    font-size: 10px;
    font-weight: 700;
    padding: 1px 6px;
    border-radius: 20px;
    min-width: 18px;
    text-align: center;
}
</style>

<div class="novsidebar">
<div id="sidebar1" class="sidebar active" style="display:flex;flex-direction:column;">

    <!-- Logo -->
    <div class="sb-logo">
        <img src="/isp-system/uploads/<?= htmlspecialchars($logo ?? 'default_logo.png') ?>"
             alt="ISP System"
             onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
        <div class="sb-logo-fallback">
            <i class="fa fa-tower-broadcast"></i>
            <span>ISP System</span>
        </div>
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
        <li class="sb-item <?= in_array($_active, ['dashboard','users','user_add']) ? 'open' : '' ?>">
            <div class="sb-link" data-tip="Customers">
                <i class="fa fa-users sb-icon"></i>
                <span class="sb-label">Customers</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li>
                    <a href="/isp-system/dashboard.php"
                       class="sb-sub-link <?= $_active === 'dashboard' ? 'active' : '' ?>">
                        <i class="fa fa-chart-pie" style="font-size:11px;color:#94a3b8;"></i> Overview
                    </a>
                </li>
                <li>
                    <a href="/isp-system/users.php"
                       class="sb-sub-link <?= $_active === 'users' ? 'active' : '' ?>">
                        <i class="fa fa-list" style="font-size:11px;color:#94a3b8;"></i> User List
                    </a>
                </li>
                <?php if (canEdit('customers')): ?>
                <li>
                    <a href="/isp-system/user_add.php"
                       class="sb-sub-link <?= $_active === 'user_add' ? 'active' : '' ?>">
                        <i class="fa fa-user-plus" style="font-size:11px;color:#94a3b8;"></i> Add Customer
                    </a>
                </li>
                <?php endif; ?>
                <?php if (canEdit('import')): ?>
                <li>
                    <a href="/isp-system/import_customers.php" class="sb-sub-link">
                        <i class="fa fa-file-import" style="font-size:11px;color:#94a3b8;"></i> Import CSV
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('financial')): ?>
        <li class="sb-item">
            <a href="/isp-system/financial.php"
               class="sb-link <?= $_active === 'financial' ? 'active' : '' ?>" data-tip="Finances">
                <i class="fa fa-credit-card sb-icon"></i>
                <span class="sb-label">Finances</span>
            </a>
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
        <li class="sb-item <?= in_array($_active, ['nas','olt','splitters','map']) ? 'open' : '' ?>">
            <div class="sb-link" data-tip="Network">
                <i class="fa fa-network-wired sb-icon"></i>
                <span class="sb-label">Network</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li>
                    <a href="/isp-system/nas.php"
                       class="sb-sub-link <?= $_active === 'nas' ? 'active' : '' ?>">
                        <i class="fa fa-server" style="font-size:11px;color:#94a3b8;"></i> NAS / Routers
                    </a>
                </li>
                <li>
                    <a href="/isp-system/olt.php"
                       class="sb-sub-link <?= $_active === 'olt' ? 'active' : '' ?>">
                        <i class="fa fa-tower-cell" style="font-size:11px;color:#94a3b8;"></i> OLTs
                    </a>
                </li>
                <li>
                    <a href="/isp-system/splitters.php"
                       class="sb-sub-link <?= $_active === 'splitters' ? 'active' : '' ?>">
                        <i class="fa fa-code-branch" style="font-size:11px;color:#94a3b8;"></i> Splitters
                    </a>
                </li>
                <li>
                    <a href="/isp-system/map.php"
                       class="sb-sub-link <?= $_active === 'map' ? 'active' : '' ?>">
                        <i class="fa fa-map-location-dot" style="font-size:11px;color:#94a3b8;"></i> Fiber Map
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
        <li class="sb-item">
            <div class="sb-link" data-tip="Reports">
                <i class="fa fa-chart-bar sb-icon"></i>
                <span class="sb-label">Reports</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li><a href="/isp-system/report/expired_users.php" class="sb-sub-link">
                    <i class="fa fa-user-xmark" style="font-size:11px;color:#94a3b8;"></i> Expired Users</a></li>
                <li><a href="/isp-system/report/expiring_users.php" class="sb-sub-link">
                    <i class="fa fa-clock" style="font-size:11px;color:#94a3b8;"></i> Expiring Users</a></li>
                <li><a href="/isp-system/report/new_users.php" class="sb-sub-link">
                    <i class="fa fa-user-plus" style="font-size:11px;color:#94a3b8;"></i> New Users</a></li>
                <li><a href="/isp-system/report/active_users.php" class="sb-sub-link">
                    <i class="fa fa-wifi" style="font-size:11px;color:#94a3b8;"></i> Active Users</a></li>
                <?php if (canView('call_center')): ?>
                <li><a href="/isp-system/report/call_report.php" class="sb-sub-link">
                    <i class="fa fa-phone" style="font-size:11px;color:#94a3b8;"></i> Call Report</a></li>
                <?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('logs')): ?>
        <li class="sb-item">
            <div class="sb-link" data-tip="Logs">
                <i class="fa fa-scroll sb-icon"></i>
                <span class="sb-label">Logs</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <li><a href="/isp-system/report/auth_log_view.php" class="sb-sub-link">
                    <i class="fa fa-shield" style="font-size:11px;color:#94a3b8;"></i> Auth Logs</a></li>
                <li><a href="/isp-system/report/activity_log_view.php" class="sb-sub-link">
                    <i class="fa fa-clock-rotate-left" style="font-size:11px;color:#94a3b8;"></i> Activity Logs</a></li>
                <li><a href="/isp-system/report/radius_logs.php" class="sb-sub-link">
                    <i class="fa fa-terminal" style="font-size:11px;color:#94a3b8;"></i> RADIUS Logs</a></li>
            </ul>
        </li>
        <?php endif; ?>

        <?php if (canView('settings') || canView('plans') || canView('admin_users')): ?>
        <li class="sb-item">
            <div class="sb-link" data-tip="Settings">
                <i class="fa fa-sliders sb-icon"></i>
                <span class="sb-label">Settings</span>
                <i class="fa fa-chevron-down sb-chevron"></i>
            </div>
            <ul class="sb-sub">
                <?php if (canView('admin_users')): ?>
                <li><a href="/isp-system/admin.php" class="sb-sub-link">
                    <i class="fa fa-users-gear" style="font-size:11px;color:#94a3b8;"></i> Admin Users</a></li>
                <li><a href="/isp-system/roles.php" class="sb-sub-link">
                    <i class="fa fa-shield-halved" style="font-size:11px;color:#94a3b8;"></i> Role Templates</a></li>
                <?php endif; ?>
                <?php if (isSuperAdmin()): ?>
                <li><a href="/isp-system/branches.php" class="sb-sub-link">
                    <i class="fa fa-sitemap" style="font-size:11px;color:#94a3b8;"></i> Branches</a></li>
                <?php endif; ?>
                <?php if (canView('plans')): ?>
                <li><a href="/isp-system/plans.php" class="sb-sub-link">
                    <i class="fa fa-list-check" style="font-size:11px;color:#94a3b8;"></i> Plans</a></li>
                <?php endif; ?>
                <?php if (canView('settings')): ?>
                <li><a href="/isp-system/system_config.php" class="sb-sub-link">
                    <i class="fa fa-gear" style="font-size:11px;color:#94a3b8;"></i> System Config</a></li>
                <li><a href="/isp-system/system_info.php" class="sb-sub-link">
                    <i class="fa fa-circle-info" style="font-size:11px;color:#94a3b8;"></i> System Info</a></li>
                <?php endif; ?>
                <?php if (isSuperAdmin()): ?>
                <li><a href="/isp-system/backup_restore.php" class="sb-sub-link">
                    <i class="fa fa-database" style="font-size:11px;color:#94a3b8;"></i> Backup &amp; Restore</a></li>
                <li><a href="/isp-system/ai_settings.php" class="sb-sub-link">
                    <i class="fa fa-robot" style="font-size:11px;color:#94a3b8;"></i> AI Assistant</a></li>
                <?php endif; ?>
            </ul>
        </li>
        <?php endif; ?>

        <li style="padding:8px 12px;">
            <div style="border-top:1px solid #f1f5f9;"></div>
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

<script>
(function () {
    /* ── Submenu accordion ── */
    document.querySelectorAll('.sb-link').forEach(function (link) {
        var chevron = link.querySelector('.sb-chevron');
        var li      = link.parentElement;
        var sub     = li ? li.querySelector('.sb-sub') : null;
        if (!chevron || !sub) return;
        link.style.cursor = 'pointer';
        link.addEventListener('click', function (e) {
            /* In icon-only mode — don't open submenus, navigate to first child instead */
            if (document.body.classList.contains('sb-icons')) return;
            e.preventDefault();
            var isOpen = li.classList.contains('open');
            document.querySelectorAll('.sb-item.open').forEach(function (el) { el.classList.remove('open'); });
            if (!isOpen) li.classList.add('open');
        });
    });
})();
</script>
