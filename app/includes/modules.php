<?php
/**
 * modules.php — system-wide feature toggles ("Modules").
 *
 * A *module* here is a whole product area an ISP may or may not run: Customer
 * management, the Cashdesk panel, TR-069/ACS, Call Center. This is different
 * from per-user permissions in `admins.permissions` — those decide what one
 * admin may see. Module flags are global: they hide the module from every
 * sidebar and block direct URL access for everyone, superadmin included.
 *
 * The only page exempt from these gates is module_settings.php, otherwise
 * disabling a module would be a one-way door.
 *
 * Storage: system_config rows, config_key = 'module_<key>', config_value '1'|'0'.
 * A *missing* row means enabled, so upgrading an existing install changes
 * nothing until someone deliberately flips a switch.
 */

if (!function_exists('isp_modules')) {

    /**
     * The module catalogue. Order here is the order shown on the settings page.
     */
    function isp_modules(): array
    {
        return [
            'customers' => [
                'label' => 'Customers',
                'icon'  => 'fa-users',
                'color' => '#16a34a',
                'desc'  => 'Customer list, add/edit customer, CSV import and the customer overview page.',
                'pages' => ['dashboard.php', 'users.php', 'user_add.php', 'user_edit.php',
                            'user_view.php', 'import_customers.php'],
                'core'  => true,
            ],
            'cashdesk' => [
                'label' => 'Cashdesk',
                'icon'  => 'fa-cash-register',
                'color' => '#f59e0b',
                'desc'  => 'The separate cashier panel at /cashdesk — counter renewals, receipts and daily collection.',
                'pages' => ['cashdesk/index.php', 'cashdesk/renew.php', 'cashdesk/invoice.php',
                            'cashdesk/report.php', 'cashdesk/search.php'],
                'core'  => false,
            ],
            'tr069' => [
                'label' => 'TR-069 / ACS',
                'icon'  => 'fa-microchip',
                'color' => '#8b5cf6',
                'desc'  => 'GenieACS device panel, router parameters and remote CPE provisioning.',
                'pages' => ['genieacs_devices.php', 'routerinfo.php'],
                'core'  => false,
            ],
            'call_center' => [
                'label' => 'Call Center',
                'icon'  => 'fa-phone-volume',
                'color' => '#0891b2',
                'desc'  => 'Asterisk click-to-call panel, inbound call popup and call reports.',
                'pages' => ['call_center/index.php', 'call_center/profile.php',
                            'call_center/today_followup.php', 'report/call_report.php'],
                'core'  => false,
            ],
        ];
    }

    /**
     * Current on/off state of every module, keyed by module key.
     *
     * Reads all flags in one query and memoises them for the request. Pass
     * $reload = true after writing a flag so the rest of the request sees it.
     */
    function module_flags(bool $reload = false): array
    {
        static $flags = null;
        if ($flags !== null && !$reload) {
            return $flags;
        }

        $flags = [];
        foreach (array_keys(isp_modules()) as $key) {
            $flags[$key] = true;   // default: on
        }

        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli)) {
            return $flags;         // no DB handle yet — behave as all-on
        }

        $keys = [];
        foreach (array_keys($flags) as $key) {
            $keys[] = "'module_" . $conn->real_escape_string($key) . "'";
        }

        $res = @$conn->query(
            "SELECT config_key, config_value FROM system_config
              WHERE config_key IN (" . implode(',', $keys) . ")"
        );
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $key = substr($row['config_key'], strlen('module_'));
                if (array_key_exists($key, $flags)) {
                    $flags[$key] = ((string)$row['config_value'] === '1');
                }
            }
        }

        return $flags;
    }

    /** Is one module switched on? Unknown keys are treated as enabled. */
    function moduleEnabled(string $key): bool
    {
        $flags = module_flags();
        return $flags[$key] ?? true;
    }

    /** Persist one flag. Returns true when the row was written. */
    function module_set(string $key, bool $on): bool
    {
        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli)) {
            return false;
        }

        $k = $conn->real_escape_string('module_' . $key);
        $v = $on ? '1' : '0';

        $ok = $conn->query(
            "INSERT INTO system_config (config_key, config_value) VALUES ('$k','$v')
             ON DUPLICATE KEY UPDATE config_value='$v'"
        );
        if ($ok) {
            module_flags(true);   // refresh the memoised copy
        }
        return (bool)$ok;
    }

    /**
     * Hard gate: stop the request with a friendly 403 when a module is off.
     * Call this right after auth so a disabled module is never reachable by URL.
     */
    function requireModule(string $key): void
    {
        if (moduleEnabled($key)) {
            return;
        }

        $mods  = isp_modules();
        $mod   = $mods[$key] ?? ['label' => $key, 'icon' => 'fa-plug', 'color' => '#64748b'];
        $label = htmlspecialchars($mod['label']);
        $icon  = htmlspecialchars($mod['icon']);
        $color = htmlspecialchars($mod['color']);

        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>' . $label . ' is disabled</title>'
           . '<link rel="stylesheet" href="/isp-system/assets/css/ds/tokens.css">'
           . '<link rel="stylesheet" href="/isp-system/assets/css/ds/base.css">'
           . '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">'
           . '</head><body style="margin:0;min-height:100vh;display:flex;align-items:center;'
           . 'justify-content:center;padding:24px;background:var(--ds-canvas);'
           . 'font-family:var(--ds-font-ui);">'
           . '<div style="max-width:460px;width:100%;text-align:center;background:var(--ds-surface);'
           . 'border:1px solid var(--ds-line);border-radius:var(--ds-radius-lg);'
           . 'box-shadow:var(--ds-shadow-md);padding:36px 32px;">'
           . '<div style="width:56px;height:56px;margin:0 auto 18px;border-radius:16px;'
           . 'display:flex;align-items:center;justify-content:center;background:' . $color . '1a;'
           . 'color:' . $color . ';font-size:22px;">'
           . '<i class="fa ' . $icon . '"></i></div>'
           . '<h1 style="margin:0 0 8px;font-size:19px;color:var(--ds-ink);">'
           . $label . ' module is switched off</h1>'
           . '<p style="margin:0 0 22px;font-size:13.5px;line-height:1.6;color:var(--ds-ink-2);">'
           . 'This area has been disabled from Settings &rarr; Modules. '
           . 'An administrator can switch it back on at any time.</p>'
           . '<a href="/isp-system/module_settings.php" style="display:inline-flex;align-items:center;'
           . 'gap:8px;padding:10px 20px;border-radius:var(--ds-radius-sm);background:var(--ds-brand);'
           . 'color:var(--ds-brand-ink);font-size:13px;font-weight:600;text-decoration:none;'
           . 'margin-right:8px;"><i class="fa fa-sliders"></i> Module settings</a>'
           . '<a href="/isp-system/main_dashboard.php" style="display:inline-flex;align-items:center;'
           . 'gap:8px;padding:10px 20px;border-radius:var(--ds-radius-sm);'
           . 'border:1px solid var(--ds-line-strong);color:var(--ds-ink-2);'
           . 'font-size:13px;font-weight:600;text-decoration:none;">'
           . '<i class="fa fa-arrow-left"></i> Dashboard</a>'
           . '</div></body></html>';

        exit;
    }
}
