<?php
/**
 * design-system.php — Settings ? Design System (superadmin only)
 *
 * Live, global customisation of the unified classic theme. Core options are
 * stored by includes/design_system.php; the extra sidebar / table-layout
 * options are stored by includes/design_extra.php. Both are injected as
 * runtime CSS by includes/header.php.
 *
 * UI: tabbed editor, light/dark switch, sticky live preview, presets,
 * search, per-field revert, import/export, contrast checker.
 */

include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

if (!isSuperAdmin()) {
    http_response_code(403);
    die('<!DOCTYPE html><html><head><title>Access denied</title></head>
         <body style="font-family:sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;background:var(--ds-surface-2);">
         <div style="text-align:center;background:var(--ds-ink-inverse);padding:40px;border-radius:12px;box-shadow:0 2px 10px rgba(0,0,0,0.1);">
         <h2 style="color:var(--ds-danger);">Access denied</h2>
         <p style="color:var(--ds-ink-3);">The Design System is available to super administrators only.</p>
         <a href="dashboard.php" style="color:var(--ds-brand);text-decoration:none;">Back to dashboard</a>
         </div></body></html>');
}

require_once __DIR__ . '/includes/design_system.php';
require_once __DIR__ . '/includes/design_extra.php';

$msg = '';
$msg_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['reset'])) {
        $r = ds_reset_settings();
        dsx_reset();
    } else {
        $r = ds_save_settings($_POST);
        if (!empty($r['ok']) && !dsx_save($_POST)) {
            $r = ['ok' => false, 'msg' => 'Core settings saved, but the sidebar / table options could not be stored.'];
        }
    }
    $msg = $r['msg'];
    $msg_type = $r['ok'] ? 'success' : 'error';
}

$settings = ds_get_settings();
$xs       = dsx_get();
$xgroups  = dsx_groups();
$active = 'settings';
$page_title = 'Design System';

/* Select options */
$opt = [
    'font_family' => array_map(fn($k) => [$k, ds_font_label($k)], ds_font_keys()),
    'btn_style'   => [['solid', 'Solid'], ['soft', 'Soft'], ['outline', 'Outline']],
    'btn_weight'  => [['500', 'Medium'], ['600', 'Semibold'], ['700', 'Bold']],
    'btn_size'    => [['compact', 'Compact'], ['normal', 'Normal'], ['large', 'Large']],
    'shadow'      => [['none', 'None'], ['subtle', 'Subtle'], ['default', 'Default'], ['strong', 'Strong']],
];

/* Groups: [control, label, type, options?] */
$groups = [
    'Brand & Accent' => [
        ['brand',       'Primary brand',        'color'],
        ['brand_hover', 'Brand hover / active', 'color'],
        ['brand_ink',   'Text on brand',        'color'],
        ['brand_soft',  'Soft brand surface',   'color'],
    ],
    'Surfaces & Text' => [
        ['canvas',  'Page background',  'color'],
        ['surface', 'Card surface',     'color'],
        ['line',    'Border / divider', 'color'],
        ['ink',     'Primary text',     'color'],
        ['ink_2',   'Muted text',       'color'],
    ],
    'Buttons' => [
        ['btn_bg',     'Button background',  'color'],
        ['btn_ink',    'Button text',        'color'],
        ['btn_hover',  'Button hover',       'color'],
        ['btn_radius', 'Button radius (px)', 'number'],
        ['btn_style',  'Button style',       'select', $opt['btn_style']],
        ['btn_weight', 'Button weight',      'select', $opt['btn_weight']],
        ['btn_size',   'Button size',        'select', $opt['btn_size']],
    ],
    'Tables' => [
        ['table_head_bg',  'Header background', 'color'],
        ['table_head_ink', 'Header text',       'color'],
        ['table_stripe',   'Zebra stripe',      'color'],
        ['table_hover',    'Row hover',         'color'],
        ['table_border',   'Border / divider',  'color'],
        ['table_ink',      'Cell text',         'color'],
    ],
    'Status colours' => [
        ['success',      'Success',      'color'],
        ['success_soft', 'Success soft', 'color'],
        ['success_line', 'Success line', 'color'],
        ['warning',      'Warning',      'color'],
        ['warning_soft', 'Warning soft', 'color'],
        ['warning_line', 'Warning line', 'color'],
        ['danger',       'Danger',       'color'],
        ['danger_soft',  'Danger soft',  'color'],
        ['danger_line',  'Danger line',  'color'],
    ],
    'Links & Inputs' => [
        ['link',         'Link colour',      'color'],
        ['input_bg',     'Input background', 'color'],
        ['input_border', 'Input border',     'color'],
    ],
    'Typography & Shape' => [
        ['font_family', 'UI font family',      'select', $opt['font_family']],
        ['font_size',   'Base font size (px)', 'number'],
        ['radius',      'Corner radius (px)',  'number'],
    ],
    'Depth' => [
        ['shadow', 'Shadow intensity', 'select', $opt['shadow']],
    ],
];

$group_icons = [
    'Brand & Accent' => 'palette', 'Surfaces & Text' => 'layer-group', 'Buttons' => 'computer-mouse',
    'Tables' => 'table', 'Status colours' => 'traffic-light', 'Links & Inputs' => 'link',
    'Typography & Shape' => 'font', 'Depth' => 'clone',
];

/* Slider ranges for numeric controls: [min, max] */
$ranges = ['font_size' => [11, 20], 'radius' => [0, 32], 'btn_radius' => [0, 32]];

function ds_slug(string $s): string
{
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
}

/* Render a single core control (colour / select / number) for one mode. */
function ds_control(string $mode, string $ctrl, string $label, string $type, $value, $opts = null, $range = null): string
{
    $id     = 'f_' . $mode . '_' . $ctrl;
    $name   = htmlspecialchars($mode . '[' . $ctrl . ']');
    $val    = htmlspecialchars((string) $value, ENT_QUOTES);
    $lbl    = htmlspecialchars($label);
    $search = htmlspecialchars(strtolower($label . ' ' . str_replace('_', ' ', $ctrl)), ENT_QUOTES);

    $h  = '<div class="dsf" data-label="' . $search . '">';
    $h .= '<div class="dsf-top"><label for="' . $id . '">' . $lbl . '</label>'
        . '<button type="button" class="dsf-reset" title="Revert to saved value" aria-label="Revert ' . $lbl . ' to saved value"><i class="fa fa-rotate-left"></i></button></div>';

    if ($type === 'color') {
        $h .= '<div class="dsf-color">'
            . '<input type="color" id="' . $id . '" name="' . $name . '" value="' . $val . '">'
            . '<input type="text" class="dsf-hex" value="' . $val . '" maxlength="7" spellcheck="false" autocomplete="off" aria-label="' . $lbl . ' hex value">'
            . '</div>';
    } elseif ($type === 'select') {
        $o = '';
        foreach ((array) $opts as $pair) {
            $k = $pair[0]; $t = $pair[1];
            $sel = ((string) $k === (string) $value) ? ' selected' : '';
            $o .= '<option value="' . htmlspecialchars((string) $k) . '"' . $sel . '>' . htmlspecialchars($t) . '</option>';
        }
        $h .= '<select id="' . $id . '" name="' . $name . '">' . $o . '</select>';
    } else {
        $h .= '<div class="dsf-num">';
        if (is_array($range)) {
            $h .= '<input type="range" class="dsf-range" min="' . (int) $range[0] . '" max="' . (int) $range[1] . '" step="1" value="' . $val . '" aria-label="' . $lbl . ' slider">';
        }
        $h .= '<input type="number" id="' . $id . '" min="0" max="40" step="1" name="' . $name . '" value="' . $val . '"></div>';
    }
    return $h . '</div>';
}

/* Render all core groups for one mode. */
function ds_mode_panel(string $mode, array $groups, array $settings, array $icons, array $ranges): string
{
    $out = '';
    foreach ($groups as $gname => $fields) {
        $slug = ds_slug($gname);
        $out .= '<section class="ds-group" data-mode="' . $mode . '" data-tab="' . $slug . '" data-title="' . htmlspecialchars($gname, ENT_QUOTES) . '">'
              . '<div class="ds-group-h"><i class="fa fa-' . ($icons[$gname] ?? 'circle') . '"></i> ' . htmlspecialchars($gname)
              . ' <span class="ds-mode-chip">' . ($mode === 'light' ? 'Light' : 'Dark') . '</span></div><div class="ds-grid">';
        foreach ($fields as $f) {
            $ctrl = $f[0]; $label = $f[1]; $type = $f[2];
            $opts = $f[3] ?? null;
            $out .= ds_control($mode, $ctrl, $label, $type, $settings[$mode][$ctrl] ?? '', $opts, $ranges[$ctrl] ?? null);
        }
        $out .= '</div></section>';
    }
    return $out;
}

/* Render one EXTRA control (sidebar / table layout). Empty value = theme default. */
function ds_x_control(string $bucket, array $f, string $value): string
{
    $key = $f[0]; $label = $f[1]; $type = $f[2]; $opts = $f[3] ?? null;
    $id     = 'x_' . $bucket . '_' . $key;
    $name   = htmlspecialchars('x' . $bucket . '[' . $key . ']');
    $val    = htmlspecialchars($value, ENT_QUOTES);
    $lbl    = htmlspecialchars($label);
    $search = htmlspecialchars(strtolower($label . ' ' . str_replace('_', ' ', $key)), ENT_QUOTES);

    $h  = '<div class="dsf dsf-x" data-label="' . $search . '">';
    $h .= '<div class="dsf-top"><label for="' . $id . '">' . $lbl . '</label><span class="dsf-btns">'
        . '<button type="button" class="dsf-clear" title="Use theme default" aria-label="Use theme default for ' . $lbl . '"><i class="fa fa-eraser"></i></button>'
        . '<button type="button" class="dsf-reset" title="Revert to saved value" aria-label="Revert ' . $lbl . ' to saved value"><i class="fa fa-rotate-left"></i></button>'
        . '</span></div>';

    if ($type === 'color') {
        $pv = $value !== '' ? $val : '#888888';
        $h .= '<div class="dsf-color">'
            . '<input type="color" class="dsx-pick" value="' . $pv . '" aria-label="' . $lbl . ' colour picker">'
            . '<input type="text" class="dsf-hex" id="' . $id . '" name="' . $name . '" value="' . $val . '" placeholder="Default" maxlength="7" spellcheck="false" autocomplete="off">'
            . '</div>';
    } elseif ($type === 'select') {
        $o = '';
        foreach ((array) $opts as $pair) {
            $sel = ((string) $pair[0] === $value) ? ' selected' : '';
            $o .= '<option value="' . htmlspecialchars((string) $pair[0]) . '"' . $sel . '>' . htmlspecialchars($pair[1]) . '</option>';
        }
        $h .= '<select id="' . $id . '" name="' . $name . '">' . $o . '</select>';
    } else {
        $h .= '<input type="number" id="' . $id . '" name="' . $name . '" min="' . (int) $opts[0] . '" max="' . (int) $opts[1] . '" step="1" placeholder="Default" value="' . $val . '">';
    }
    return $h . '</div>';
}

/* Render the extra groups. Colour groups appear per mode, the rest once for both. */
function ds_x_panels(array $xgroups, array $xs): string
{
    $out = '';
    foreach ($xgroups as $g) {
        $buckets = $g['scope'] === 'mode' ? ['light', 'dark'] : ['all'];
        foreach ($buckets as $b) {
            $chip = $b === 'all' ? 'Both modes' : ($b === 'light' ? 'Light' : 'Dark');
            $out .= '<section class="ds-group" data-mode="' . $b . '" data-tab="' . $g['tab'] . '" data-title="' . htmlspecialchars($g['title'], ENT_QUOTES) . '">'
                  . '<div class="ds-group-h"><i class="fa fa-' . $g['icon'] . '"></i> ' . htmlspecialchars($g['title'])
                  . ' <span class="ds-mode-chip">' . $chip . '</span></div>'
                  . '<p class="ds-hint">Leave a field empty to keep the theme default.</p><div class="ds-grid">';
            foreach ($g['fields'] as $f) $out .= ds_x_control($b, $f, $xs[$b][$f[0]] ?? '');
            $out .= '</div></section>';
        }
    }
    return $out;
}

/* Inner markup for a live-preview card (consumes --ds-* and --dsx-* variables). */
function ds_preview_inner(): string
{
    return <<<HTML
<div class="dsx-sb">
  <div class="dsx-sb-logo">ISP System</div>
  <div class="dsx-sb-link"><i class="fa fa-gauge-high"></i><span>Dashboard</span></div>
  <div class="dsx-sb-link act"><i class="fa fa-users"></i><span>Customers</span></div>
  <div class="dsx-sb-sub"><i class="fa fa-list"></i> User List</div>
  <div class="dsx-sb-sub act"><i class="fa fa-user-plus"></i> Add Customer</div>
  <div class="dsx-sb-link"><i class="fa fa-chart-bar"></i><span>Reports</span></div>
</div>
<div class="ds-prev-card">
  <h4>Account summary</h4>
  <p>Ram Sharma · Home 50 Mbps plan, renews next month.</p>
  <div class="ds-prev-row">
    <button type="button" class="ds-prev-btn primary">Primary</button>
    <button type="button" class="ds-prev-btn soft">Soft</button>
    <span class="ds-prev-badge">Active</span>
    <a href="#" class="ds-prev-link" onclick="return false;">A link</a>
  </div>
  <div class="ds-prev-row">
    <span class="ds-prev-pill ok">Paid</span>
    <span class="ds-prev-pill warn">Due</span>
    <span class="ds-prev-pill err">Suspended</span>
  </div>
  <input type="text" class="ds-prev-input" value="Search customers…" readonly>
  <table class="ds-prev-table">
    <thead><tr><th>Plan</th><th>Status</th><th>Expires</th></tr></thead>
    <tbody>
      <tr><td>Home 50</td><td>Online</td><td>2082-04-12</td></tr>
      <tr><td>Business 100</td><td>Expired</td><td>2082-03-18</td></tr>
      <tr><td>Home 20</td><td>Online</td><td>2082-05-02</td></tr>
    </tbody>
  </table>
</div>
HTML;
}

/* Extra tabs (unique), in order */
$x_tabs = [];
foreach ($xgroups as $g) if (!isset($x_tabs[$g['tab']])) $x_tabs[$g['tab']] = [$g['tab_label'], $g['icon']];

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.ds-wrap { max-width:1500px; margin:0 auto; }
.ds-head { margin-bottom:14px; }
.ds-head h2 { margin:0; font-size:19px; color:var(--ds-ink); display:flex; align-items:center; gap:10px; }
.ds-head p { margin:5px 0 0; font-size:12.5px; color:var(--ds-ink-3); max-width:900px; }

.ds-bar { display:flex; align-items:center; gap:8px; flex-wrap:wrap; background:var(--ds-surface); border:1px solid var(--ds-line);
  border-radius:12px; padding:10px 12px; margin-bottom:14px; position:sticky; top:8px; z-index:20; box-shadow:var(--ds-shadow-sm); }
.ds-btn { display:inline-flex; align-items:center; gap:7px; padding:8px 14px; border-radius:9px; border:1.5px solid transparent; font-size:12.5px; font-weight:700; cursor:pointer; font-family:inherit; line-height:1.2; }
.ds-btn-primary { background:var(--ds-brand, var(--ds-brand)); color:var(--ds-ink-inverse); }
.ds-btn-primary:hover { filter:brightness(.92); }
.ds-btn-ghost { background:transparent; color:var(--ds-ink-2); border-color:var(--ds-line); }
.ds-btn-ghost:hover { border-color:var(--ds-brand, var(--ds-brand)); color:var(--ds-brand, var(--ds-brand)); }
.ds-sep { width:1px; height:24px; background:var(--ds-line); margin:0 4px; }
.ds-dirty { margin-left:auto; font-size:12px; font-weight:700; padding:4px 11px; border-radius:999px; background:color-mix(in srgb, var(--ds-ink-3) 15%, transparent); color:var(--ds-ink-3); }
.ds-dirty.on { background:color-mix(in srgb, var(--ds-warning) 16%, transparent); color:var(--ds-warning); }

.ds-seg { display:inline-flex; border:1.5px solid var(--ds-line); border-radius:9px; overflow:hidden; }
.ds-seg button { border:none; background:transparent; color:var(--ds-ink-2); padding:7px 13px; font-size:12.5px; font-weight:700; cursor:pointer; font-family:inherit; display:inline-flex; align-items:center; gap:6px; }
.ds-seg button + button { border-left:1.5px solid var(--ds-line); }
.ds-seg button.on { background:var(--ds-brand, var(--ds-brand)); color:var(--ds-ink-inverse); }

.ds-presets { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
.ds-presets .lbl { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.5px; color:var(--ds-ink-3); margin-right:4px; }
.ds-preset { display:inline-flex; align-items:center; gap:8px; padding:6px 12px 6px 7px; border-radius:999px; border:1.5px solid var(--ds-line); background:var(--ds-surface);
  color:var(--ds-ink); font-size:12px; font-weight:600; cursor:pointer; font-family:inherit; }
.ds-preset:hover { border-color:var(--ds-brand, var(--ds-brand)); }
.ds-preset .sw { display:inline-flex; }
.ds-preset .sw i { width:14px; height:14px; border-radius:50%; border:2px solid var(--ds-surface); margin-left:-4px; }
.ds-preset .sw i:first-child { margin-left:0; }

.ds-layout { display:grid; grid-template-columns:minmax(0, 1fr) 410px; gap:18px; align-items:start; }
.ds-side { position:sticky; top:76px; max-height:calc(100vh - 90px); overflow-y:auto; }
@media (max-width: 1100px) { .ds-layout { grid-template-columns:1fr; } .ds-side { position:static; max-height:none; } }

.ds-card { background:var(--ds-surface); border:1px solid var(--ds-line); border-radius:14px; box-shadow:var(--ds-shadow-sm); overflow:hidden; }
.ds-tabs { display:flex; gap:4px; overflow-x:auto; padding:8px 10px; border-bottom:1px solid var(--ds-line); background:var(--bg-table-row-alt, color-mix(in srgb, var(--ds-ink-3) 6%, transparent)); }
.ds-tab { border:none; background:transparent; color:var(--ds-ink-2); padding:8px 12px; border-radius:8px; font-size:12.5px; font-weight:700; cursor:pointer; white-space:nowrap; font-family:inherit; display:inline-flex; align-items:center; gap:7px; }
.ds-tab:hover { background:color-mix(in srgb, var(--ds-ink-3) 14%, transparent); }
.ds-tab.on { background:var(--ds-brand, var(--ds-brand)); color:var(--ds-ink-inverse); }
.ds-search { display:flex; align-items:center; gap:8px; padding:10px 14px; border-bottom:1px solid var(--ds-line); }
.ds-search i { color:var(--ds-ink-3); font-size:13px; }
.ds-search input { flex:1; border:none; outline:none; background:transparent; color:var(--ds-ink); font-size:13px; font-family:inherit; }
.ds-body { padding:16px 18px 6px; }

.js .ds-group, .js #contrastPanel { display:none; }
.js .ds-group.show, .js #contrastPanel.show { display:block; }
.ds-group { margin-bottom:14px; }
.ds-group-h { font-size:13px; font-weight:700; color:var(--ds-ink); margin:0 0 12px; display:flex; align-items:center; gap:8px; }
.ds-group-h i { color:var(--ds-brand, var(--ds-brand)); }
.ds-hint { font-size:11.5px; color:var(--ds-ink-3); margin:-4px 0 10px; }
.ds-mode-chip { font-size:10px; text-transform:uppercase; letter-spacing:.5px; padding:2px 8px; border-radius:999px; background:color-mix(in srgb, var(--ds-ink-3) 18%, transparent); color:var(--ds-ink-3); }
.ds-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(230px, 1fr)); gap:14px 18px; }
.dsf { display:flex; flex-direction:column; gap:5px; padding:8px 10px; border-radius:10px; border:1px solid transparent; }
.dsf.changed { background:color-mix(in srgb, var(--ds-warning) 7%, transparent); border-color:color-mix(in srgb, var(--ds-warning) 30%, transparent); }
.dsf-top { display:flex; align-items:center; justify-content:space-between; gap:6px; }
.dsf-top label { font-size:11.5px; font-weight:700; color:var(--ds-ink-2); }
.dsf-btns { display:inline-flex; gap:2px; }
.dsf-reset, .dsf-clear { visibility:hidden; border:none; background:transparent; color:var(--ds-warning); cursor:pointer; font-size:12px; padding:2px 4px; border-radius:6px; }
.dsf-clear { color:var(--ds-ink-3); }
.dsf.changed .dsf-reset { visibility:visible; }
.dsf.hasval .dsf-clear { visibility:visible; }
.dsf-reset:hover { background:color-mix(in srgb, var(--ds-warning) 18%, transparent); }
.dsf-clear:hover { background:color-mix(in srgb, var(--ds-ink-3) 22%, transparent); }
.dsf-color { display:flex; gap:6px; align-items:center; }
.dsf-color input[type=color] { width:42px; height:34px; padding:0; border:1px solid var(--ds-line-strong); border-radius:8px; background:none; cursor:pointer; }
.dsf-hex { flex:1; min-width:0; padding:8px 9px; border-radius:8px; border:1.5px solid var(--ds-line-strong); background:var(--ds-surface-2); color:var(--ds-ink); font-size:12px; font-family:ui-monospace, monospace; outline:none; box-sizing:border-box; }
.dsf select, .dsf input[type=number] { padding:8px 10px; border-radius:8px; border:1.5px solid var(--ds-line-strong); background:var(--ds-surface-2); color:var(--ds-ink); font-size:13px; outline:none; box-sizing:border-box; width:100%; font-family:inherit; }
.dsf-num { display:flex; gap:10px; align-items:center; }
.dsf-num input[type=number] { width:78px; flex-shrink:0; }
.dsf-range { flex:1; min-width:0; accent-color:var(--ds-brand, var(--ds-brand)); }
.dsf-hex:focus, .dsf select:focus, .dsf input[type=number]:focus { border-color:var(--ds-accent); box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 13%, transparent); }

.ct-table { width:100%; border-collapse:collapse; font-size:12.5px; }
.ct-table th { text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:.4px; color:var(--ds-ink-3); padding:8px 10px; border-bottom:1px solid var(--ds-line); }
.ct-table td { padding:9px 10px; border-bottom:1px solid var(--ds-line); color:var(--ds-ink); vertical-align:middle; }
.ct-cell { display:flex; align-items:center; gap:8px; }
.ct-sw { width:34px; height:24px; border-radius:6px; border:1px solid var(--ds-line); display:inline-flex; align-items:center; justify-content:center; font-size:12px; font-weight:800; }
.ct-badge { font-size:10.5px; font-weight:800; padding:2px 8px; border-radius:999px; }
.ct-aaa { background:color-mix(in srgb, var(--ds-success) 15%, transparent); color:var(--ds-success); } .ct-aa { background:color-mix(in srgb, var(--ds-success) 12%, transparent); color:var(--ds-success); }
.ct-lg { background:color-mix(in srgb, var(--ds-warning) 16%, transparent); color:var(--ds-warning); } .ct-fail { background:color-mix(in srgb, var(--ds-danger) 14%, transparent); color:var(--ds-danger); }

/* Live preview */
.ds-prev { border-radius:14px; padding:16px; border:1px solid var(--ds-line, var(--ds-line)); background:var(--ds-canvas); color:var(--ds-ink); font-family:var(--ds-font-ui); margin-bottom:12px; }
.ds-prev-tag { font-size:11px; font-weight:700; color:var(--ds-ink-3); text-transform:uppercase; letter-spacing:.5px; margin-bottom:8px; display:block; }
.ds-prev-card { background:var(--ds-surface); color:var(--ds-ink); border:1px solid var(--ds-line); border-radius:var(--ds-radius); padding:14px; box-shadow:var(--ds-shadow-md, 0 6px 18px -8px color-mix(in srgb, var(--ds-ink) 18%, transparent)); }
.ds-prev-card h4 { margin:0 0 4px; font-size:calc(var(--ds-text-base) * .95); color:var(--ds-ink); }
.ds-prev-card p { margin:0 0 10px; font-size:calc(var(--ds-text-base) * .8); color:var(--ds-ink-2); }
.ds-prev-row { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:10px; }
.ds-prev-btn { border:1px solid transparent; border-radius:var(--ds-btn-radius); padding:var(--ds-btn-pad-y) var(--ds-btn-pad-x); font-size:calc(var(--ds-text-base) * .8); font-weight:var(--ds-btn-weight); cursor:pointer; font-family:inherit; }
.ds-prev-btn.primary { background:var(--ds-btn-bg); color:var(--ds-btn-ink); border-color:var(--ds-btn-border); }
.ds-prev-btn.primary:hover { background:var(--ds-btn-hover); }
.ds-prev-btn.soft { background:var(--ds-brand-soft); color:var(--ds-brand); }
.ds-prev-link { color:var(--ds-link); font-size:calc(var(--ds-text-base) * .8); font-weight:600; }
.ds-prev-badge { background:var(--ds-brand-soft); color:var(--ds-brand); border-radius:999px; padding:3px 10px; font-size:calc(var(--ds-text-base) * .7); font-weight:700; }
.ds-prev-pill { border-radius:999px; padding:3px 10px; font-size:calc(var(--ds-text-base) * .7); font-weight:700; }
.ds-prev-pill.ok { background:var(--ds-success-soft); color:var(--ds-success); }
.ds-prev-pill.warn { background:var(--ds-warning-soft); color:var(--ds-warning); }
.ds-prev-pill.err { background:var(--ds-danger-soft); color:var(--ds-danger); }
.ds-prev-input { width:100%; box-sizing:border-box; padding:8px 10px; border:1.5px solid var(--ds-input-border); background:var(--ds-input-bg); color:var(--ds-ink); border-radius:var(--ds-radius-sm); font-size:calc(var(--ds-text-base) * .8); font-family:inherit; }
.ds-prev-table { width:100%; border-collapse:collapse; margin-top:10px; font-size:var(--dsx-t-font, calc(var(--ds-text-base) * .75)); }
.ds-prev-table th { background:var(--ds-table-head-bg); color:var(--ds-table-head-ink); font-weight:var(--dsx-t-head-weight, 700); font-size:var(--dsx-t-head-size, inherit); text-transform:var(--dsx-t-case, none); }
.ds-prev-table th, .ds-prev-table td { border:solid var(--ds-table-border); border-width:var(--dsx-t-by, 1px) var(--dsx-t-bx, 1px); padding:var(--dsx-t-pady, 6px) var(--dsx-t-padx, 8px); text-align:left; color:var(--ds-table-ink); }
.ds-prev-table th { color:var(--ds-table-head-ink); }
.ds-prev-table tbody tr:nth-child(even) { background:var(--ds-table-stripe); }
.ds-prev-table tbody tr:hover { background:var(--ds-table-hover); }

/* Sidebar mock (uses the extra --dsx-* variables, falls back to the theme) */
.dsx-sb { width:220px; max-width:100%; background:var(--dsx-sb-bg, var(--ds-surface)); border:1px solid var(--dsx-sb-line, var(--ds-line)); border-radius:var(--ds-radius); overflow:hidden; margin-bottom:12px; }
.dsx-sb-logo { padding:10px 12px; font-weight:800; font-size:calc(var(--ds-text-base) * .85); color:var(--dsx-sb-ink, var(--ds-ink)); background:var(--dsx-sb-logo-bg, transparent); border-bottom:1px solid var(--dsx-sb-line, var(--ds-line)); }
.dsx-sb-link { display:flex; align-items:center; gap:9px; padding:var(--dsx-sb-pad, 8px) 12px; font-size:var(--dsx-sb-font, calc(var(--ds-text-base) * .85)); font-weight:var(--dsx-sb-weight, 600); color:var(--dsx-sb-ink, var(--ds-ink)); cursor:pointer; }
.dsx-sb-link i { width:14px; text-align:center; color:var(--dsx-sb-icon, var(--ds-ink-2)); }
.dsx-sb-link:hover { background:var(--dsx-sb-hover-bg, var(--ds-brand-soft)); color:var(--dsx-sb-hover-ink, var(--dsx-sb-ink, var(--ds-ink))); }
.dsx-sb-link.act { background:var(--dsx-sb-active-bg, var(--ds-brand-soft)); color:var(--dsx-sb-active-ink, var(--ds-brand)); }
.dsx-sb-link.act i { color:var(--dsx-sb-active-ink, var(--ds-brand)); }
.dsx-sb-sub { display:flex; gap:8px; align-items:center; padding:5px 12px 5px 35px; font-size:var(--dsx-sb-sub-font, calc(var(--ds-text-base) * .78)); color:var(--dsx-sb-sub-ink, var(--ds-ink-2)); background:var(--dsx-sb-sub-bg, transparent); }
.dsx-sb-sub i { font-size:10px; color:var(--dsx-sb-sub-icon, var(--ds-ink-3)); }
.dsx-sb-sub.act { background:var(--dsx-sb-active-bg, var(--ds-brand-soft)); color:var(--dsx-sb-active-ink, var(--ds-brand)); }
.dsx-sb-sub.act i { color:inherit; }

#dsToast { position:fixed; right:20px; bottom:20px; background:var(--ds-ink); color:var(--ds-ink-inverse); padding:11px 16px; border-radius:10px; font-size:13px; font-weight:600; box-shadow:0 10px 30px rgba(0,0,0,.3); opacity:0; transform:translateY(8px); transition:all .2s; pointer-events:none; z-index:9999; max-width:360px; }
#dsToast.on { opacity:1; transform:none; }
</style>

<div class="main" role="main">
<div class="ds-wrap">

  <div class="ds-head">
    <h2><i class="fa fa-swatchbook" style="color:var(--ds-brand,var(--ds-brand));"></i> Design System</h2>
    <p>Customise the unified classic theme for the whole application: brand colours, surfaces, text, fonts, buttons, tables, sidebar, status colours, links, inputs, shadows, size and shape. Changes apply globally to every page once saved. <em>Reset</em> restores the shipped defaults.</p>
  </div>

  <?php if ($msg): ?>
  <div style="padding:11px 16px;border-radius:10px;margin-bottom:14px;display:flex;align-items:center;gap:10px;font-size:13px;
       background:<?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 10%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 10%, transparent)' ?>;
       border:1px solid <?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 25%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 25%, transparent)' ?>;
       color:<?= $msg_type === 'success' ? 'var(--ds-success)' : 'var(--ds-danger)' ?>;">
    <i class="fa fa-<?= $msg_type === 'success' ? 'check-circle' : 'circle-exclamation' ?>"></i>
    <?= htmlspecialchars($msg) ?>
  </div>
  <?php endif; ?>

  <form method="post" id="dsForm" novalidate>

    <div class="ds-bar">
      <button type="submit" name="save" id="saveBtn" class="ds-btn ds-btn-primary"><i class="fa fa-floppy-disk"></i> Save changes</button>
      <button type="submit" name="reset" class="ds-btn ds-btn-ghost" onclick="return confirm('Reset the design system to the shipped defaults for both modes?');"><i class="fa fa-rotate-left"></i> Reset to defaults</button>
      <span class="ds-sep"></span>
      <div class="ds-seg" role="group" aria-label="Editing mode">
        <button type="button" data-edit="light" class="on"><i class="fa fa-sun"></i> Light</button>
        <button type="button" data-edit="dark"><i class="fa fa-moon"></i> Dark</button>
      </div>
      <span class="ds-sep"></span>
      <button type="button" class="ds-btn ds-btn-ghost" id="btnSync" title="Copy fonts, radius, button style and shadow from this mode to the other"><i class="fa fa-link"></i> Sync type &amp; shape</button>
      <button type="button" class="ds-btn ds-btn-ghost" id="btnCopy" title="Copy every core value from the other mode into this one"><i class="fa fa-clone"></i> <span id="btnCopyTxt">Copy from Dark</span></button>
      <span class="ds-sep"></span>
      <button type="button" class="ds-btn ds-btn-ghost" id="btnExport"><i class="fa fa-download"></i> Export</button>
      <button type="button" class="ds-btn ds-btn-ghost" id="btnImport"><i class="fa fa-upload"></i> Import</button>
      <input type="file" id="importFile" accept="application/json,.json" style="display:none;">
      <span class="ds-dirty" id="dirtyBadge">No unsaved changes</span>
    </div>

    <div class="ds-presets" id="presetRow"><span class="lbl">Quick presets</span></div>

    <div class="ds-layout">

      <div class="ds-card">
        <div class="ds-tabs" id="dsTabs">
          <?php $first = true; foreach ($groups as $gname => $_): ?>
          <button type="button" class="ds-tab<?= $first ? ' on' : '' ?>" data-tab="<?= ds_slug($gname) ?>"><i class="fa fa-<?= $group_icons[$gname] ?? 'circle' ?>"></i> <?= htmlspecialchars($gname) ?></button>
          <?php $first = false; endforeach; ?>
          <?php foreach ($x_tabs as $slug => $t): ?>
          <button type="button" class="ds-tab" data-tab="<?= $slug ?>"><i class="fa fa-<?= $t[1] ?>"></i> <?= htmlspecialchars($t[0]) ?></button>
          <?php endforeach; ?>
          <button type="button" class="ds-tab" data-tab="contrast"><i class="fa fa-universal-access"></i> Contrast check</button>
        </div>
        <div class="ds-search"><i class="fa fa-magnifying-glass"></i><input type="text" id="dsSearch" placeholder="Search any option (e.g. hover, border, sidebar, padding)…" autocomplete="off"></div>
        <div class="ds-body">
          <?= ds_mode_panel('light', $groups, $settings, $group_icons, $ranges) ?>
          <?= ds_mode_panel('dark',  $groups, $settings, $group_icons, $ranges) ?>
          <?= ds_x_panels($xgroups, $xs) ?>
          <div id="contrastPanel">
            <div class="ds-group-h"><i class="fa fa-universal-access"></i> Contrast check <span class="ds-mode-chip">WCAG</span></div>
            <p style="font-size:12px;color:var(--text-muted);margin:0 0 10px;">Text needs a ratio of at least 4.5 to meet AA (3 for large text). Results update as you edit, before saving. "n/a" means the option is left on the theme default.</p>
            <div style="overflow-x:auto;"><table class="ct-table"><thead><tr><th>Pair</th><th>Light mode</th><th>Dark mode</th></tr></thead><tbody id="contrastBody"></tbody></table></div>
          </div>
        </div>
      </div>

      <div class="ds-side">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;">
          <div style="font-size:13px;font-weight:700;color:var(--text-primary);">Live preview</div>
          <div class="ds-seg" role="group" aria-label="Preview mode" id="prevSeg">
            <button type="button" data-prev="light" class="on">Light</button>
            <button type="button" data-prev="dark">Dark</button>
            <button type="button" data-prev="split">Both</button>
          </div>
        </div>
        <div class="ds-prev" id="previewLight"><span class="ds-prev-tag">Light mode</span><?= ds_preview_inner() ?></div>
        <div class="ds-prev" id="previewDark"><span class="ds-prev-tag">Dark mode</span><?= ds_preview_inner() ?></div>
      </div>

    </div>

    <?= csrf_field() ?>
  </form>

</div>
</div>

<div id="dsToast" role="status" aria-live="polite"></div>

<?php include 'includes/footer.php'; ?>

<script>
document.documentElement.classList.add('js');

var DS_FONTS = {
  inter:   '"Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
  jakarta: '"Plus Jakarta Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif',
  system:  '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
  roboto:  '"Roboto", -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif',
  georgia: 'Georgia, "Times New Roman", Times, serif',
  mono:    '"JetBrains Mono", ui-monospace, SFMono-Regular, Consolas, monospace'
};
var DS_ALL = ['brand','brand_hover','brand_ink','brand_soft','canvas','surface','line','ink','ink_2',
  'btn_bg','btn_ink','btn_hover','table_head_bg','table_head_ink','table_stripe','table_hover','table_border','table_ink',
  'link','input_bg','input_border','success','success_soft','success_line','warning','warning_soft','warning_line','danger','danger_soft','danger_line'];
var NON_COLOR = ['font_family','font_size','radius','btn_radius','btn_style','btn_weight','btn_size','shadow'];
var DS_SHADOW = {
  none:   {xs:'none',sm:'none',md:'none',lg:'none'},
  subtle: {xs:'0 1px 1px rgba(16,32,56,.04)',sm:'0 1px 2px rgba(16,32,56,.05)',md:'0 3px 10px -6px rgba(16,32,56,.10)',lg:'0 10px 30px -12px rgba(16,32,56,.14)'},
  default:{light:{xs:'0 1px 2px rgba(16, 32, 56, 0.06)',sm:'0 1px 2px rgba(16, 32, 56, 0.06), 0 1px 8px rgba(16, 32, 56, 0.04)',md:'0 6px 18px -8px rgba(16, 32, 56, 0.18), 0 1px 3px rgba(16, 32, 56, 0.06)',lg:'0 24px 60px -18px rgba(16, 32, 56, 0.28), 0 8px 20px -10px rgba(16, 32, 56, 0.16)'},
           dark:{xs:'0 1px 2px rgba(0, 0, 0, 0.30)',sm:'0 1px 3px rgba(0, 0, 0, 0.32)',md:'0 8px 22px -10px rgba(0, 0, 0, 0.60)',lg:'0 24px 60px -20px rgba(0, 0, 0, 0.75)'}},
  strong: {xs:'0 1px 3px rgba(16,32,56,.10)',sm:'0 2px 6px rgba(16,32,56,.10), 0 1px 2px rgba(16,32,56,.06)',md:'0 10px 28px -8px rgba(16,32,56,.28)',lg:'0 30px 70px -18px rgba(16,32,56,.40)'}
};
/* extra colour options -> preview variable names */
var XC = {sb_bg:'sb-bg',sb_logo_bg:'sb-logo-bg',sb_ink:'sb-ink',sb_icon:'sb-icon',sb_hover_bg:'sb-hover-bg',sb_hover_ink:'sb-hover-ink',
  sb_active_bg:'sb-active-bg',sb_active_ink:'sb-active-ink',sb_sub_bg:'sb-sub-bg',sb_sub_ink:'sb-sub-ink',sb_sub_icon:'sb-sub-icon',sb_line:'sb-line'};

var PRESETS = {
  'Classic Blue': {
    light:{brand:'#1e4e8c',brand_hover:'#163a6b',brand_ink:'#ffffff',brand_soft:'#e8f0fa',link:'#1e4e8c',btn_bg:'#1e4e8c',btn_hover:'#163a6b',table_head_bg:'#1e4e8c',table_head_ink:'#ffffff'},
    dark: {brand:'#5b9bd5',brand_hover:'#7bb0e0',brand_ink:'#0b1220',brand_soft:'#14243a',link:'#7bb0e0',btn_bg:'#5b9bd5',btn_hover:'#7bb0e0',table_head_bg:'#1b2f4b',table_head_ink:'#e5edf7'}},
  'Emerald': {
    light:{brand:'#059669',brand_hover:'#047857',brand_ink:'#ffffff',brand_soft:'#d1fae5',link:'#047857',btn_bg:'#059669',btn_hover:'#047857',table_head_bg:'#059669',table_head_ink:'#ffffff'},
    dark: {brand:'#34d399',brand_hover:'#6ee7b7',brand_ink:'#052e22',brand_soft:'#0f2e25',link:'#6ee7b7',btn_bg:'#34d399',btn_hover:'#6ee7b7',table_head_bg:'#0f2e25',table_head_ink:'#d1fae5'}},
  'Violet': {
    light:{brand:'#7c3aed',brand_hover:'#6d28d9',brand_ink:'#ffffff',brand_soft:'#ede9fe',link:'#6d28d9',btn_bg:'#7c3aed',btn_hover:'#6d28d9',table_head_bg:'#7c3aed',table_head_ink:'#ffffff'},
    dark: {brand:'#a78bfa',brand_hover:'#c4b5fd',brand_ink:'#1e1033',brand_soft:'#2a1d4d',link:'#c4b5fd',btn_bg:'#a78bfa',btn_hover:'#c4b5fd',table_head_bg:'#2a1d4d',table_head_ink:'#ede9fe'}},
  'Rose': {
    light:{brand:'#e11d48',brand_hover:'#be123c',brand_ink:'#ffffff',brand_soft:'#ffe4e6',link:'#be123c',btn_bg:'#e11d48',btn_hover:'#be123c',table_head_bg:'#e11d48',table_head_ink:'#ffffff'},
    dark: {brand:'#fb7185',brand_hover:'#fda4af',brand_ink:'#2a0a13',brand_soft:'#3b1420',link:'#fda4af',btn_bg:'#fb7185',btn_hover:'#fda4af',table_head_bg:'#3b1420',table_head_ink:'#ffe4e6'}},
  'Amber': {
    light:{brand:'#b45309',brand_hover:'#92400e',brand_ink:'#ffffff',brand_soft:'#fef3c7',link:'#92400e',btn_bg:'#b45309',btn_hover:'#92400e',table_head_bg:'#b45309',table_head_ink:'#ffffff'},
    dark: {brand:'#fbbf24',brand_hover:'#fcd34d',brand_ink:'#2a1a02',brand_soft:'#3a2a0a',link:'#fcd34d',btn_bg:'#fbbf24',btn_hover:'#fcd34d',table_head_bg:'#3a2a0a',table_head_ink:'#fef3c7'}},
  'Slate': {
    light:{brand:'#334155',brand_hover:'#1e293b',brand_ink:'#ffffff',brand_soft:'#e2e8f0',link:'#334155',btn_bg:'#334155',btn_hover:'#1e293b',table_head_bg:'#334155',table_head_ink:'#ffffff'},
    dark: {brand:'#94a3b8',brand_hover:'#cbd5e1',brand_ink:'#0f172a',brand_soft:'#1e293b',link:'#cbd5e1',btn_bg:'#94a3b8',btn_hover:'#cbd5e1',table_head_bg:'#1e293b',table_head_ink:'#e2e8f0'}}
};

var PAIRS = [
  ['Body text on card','ink','surface'], ['Muted text on card','ink_2','surface'], ['Body text on page','ink','canvas'],
  ['Text on brand','brand_ink','brand'], ['Button text on button','btn_ink','btn_bg'], ['Brand on soft surface','brand','brand_soft'],
  ['Table header text','table_head_ink','table_head_bg'], ['Table cell text on card','table_ink','surface'], ['Link on card','link','surface'],
  ['Success on soft','success','success_soft'], ['Warning on soft','warning','warning_soft'], ['Danger on soft','danger','danger_soft'],
  ['Sidebar text on sidebar','sb_ink','sb_bg'], ['Sidebar active item','sb_active_ink','sb_active_bg'], ['Sub-menu text on sub-menu','sb_sub_ink','sb_sub_bg']
];

var form = document.getElementById('dsForm');
var curMode = 'light', curTab = document.querySelector('.ds-tab').dataset.tab, prevMode = 'light';
var INIT = {}, submitting = false, toastT;

function main(mode, ctrl) { return form.querySelector('[name="' + mode + '[' + ctrl + ']"]'); }
function val(mode, ctrl) { var e = main(mode, ctrl); return e ? e.value : ''; }
/* extra option: colour buckets are per mode, everything else is shared ("all") */
function xv(mode, key) {
  var e = main('x' + mode, key) || main('xall', key);
  return e ? e.value.trim() : '';
}
function gv(mode, ctrl) { var e = main(mode, ctrl); return e ? e.value : xv(mode, ctrl); }
function isHex(v) { return /^#[0-9a-fA-F]{6}$/.test(v); }
function expandHex(v) {
  v = (v || '').trim(); if (!v) return null; if (v.charAt(0) !== '#') v = '#' + v;
  if (/^#[0-9a-fA-F]{3}$/.test(v)) v = '#' + v[1] + v[1] + v[2] + v[2] + v[3] + v[3];
  return isHex(v) ? v.toLowerCase() : null;
}
function toast(t) { var el = document.getElementById('dsToast'); el.textContent = t; el.classList.add('on'); clearTimeout(toastT); toastT = setTimeout(function () { el.classList.remove('on'); }, 3200); }

function syncSiblings(m) {
  var wrap = m.closest('.dsf'); if (!wrap) return;
  var hex = wrap.querySelector('.dsf-hex'), rng = wrap.querySelector('.dsf-range'), pick = wrap.querySelector('.dsx-pick');
  if (hex && m.type === 'color') hex.value = m.value;
  if (pick && m.classList.contains('dsf-hex')) { var x = expandHex(m.value); if (x) pick.value = x; }
  if (rng && m.type === 'number') rng.value = m.value;
}
function setVal(mode, ctrl, v) {
  var e = main(mode, ctrl); if (!e) return false;
  var ext = mode.charAt(0) === 'x';
  if (ext && (v === '' || v === null || v === undefined)) { e.value = ''; syncSiblings(e); return true; }
  if (e.type === 'color' || (ext && e.type === 'text')) { v = expandHex(v); if (!v) return false; }
  else if (e.tagName === 'SELECT') { var ok = false; for (var i = 0; i < e.options.length; i++) if (e.options[i].value === String(v)) ok = true; if (!ok) return false; }
  else if (e.type === 'number') { if (isNaN(parseFloat(v))) return false; v = Math.max(0, Math.min(40, Math.round(parseFloat(v)))); }
  e.value = v; syncSiblings(e); return true;
}

/* -- Live preview -- */
function shadowVars(mode, key) {
  var p = (key === 'default') ? (DS_SHADOW['default'][mode] || DS_SHADOW['default'].light) : (DS_SHADOW[key] || DS_SHADOW['default'][mode] || DS_SHADOW['default'].light);
  return '--ds-shadow-xs:' + p.xs + ';--ds-shadow-sm:' + p.sm + ';--ds-shadow-md:' + p.md + ';--ds-shadow-lg:' + p.lg + ';';
}
function buildExtra(mode) {
  var s = '';
  Object.keys(XC).forEach(function (k) { var c = expandHex(xv(mode, k)); if (c) s += '--dsx-' + XC[k] + ':' + c + ';'; });
  function px(k, name) { var n = parseFloat(xv(mode, k)); if (!isNaN(n)) s += '--dsx-' + name + ':' + n + 'px;'; }
  px('sb_font_size', 'sb-font'); px('sb_sub_font_size', 'sb-sub-font');
  px('t_font_size', 't-font'); px('t_head_size', 't-head-size'); px('t_pad_y', 't-pady'); px('t_pad_x', 't-padx');
  var w = xv(mode, 'sb_weight'); if (w) s += '--dsx-sb-weight:' + w + ';';
  var hw = xv(mode, 't_head_weight'); if (hw) s += '--dsx-t-head-weight:' + hw + ';';
  var hc = xv(mode, 't_head_case'); if (hc) s += '--dsx-t-case:' + hc + ';';
  var ip = xv(mode, 'sb_item_pad'); if (ip) s += '--dsx-sb-pad:' + (ip === 'compact' ? 6 : 13) + 'px;';
  var bd = xv(mode, 't_borders');
  if (bd === 'grid') s += '--dsx-t-by:1px;--dsx-t-bx:1px;';
  else if (bd === 'rows') s += '--dsx-t-by:1px;--dsx-t-bx:0;';
  else if (bd === 'none') s += '--dsx-t-by:0;--dsx-t-bx:0;';
  return s;
}
function buildVars(mode) {
  var s = '';
  DS_ALL.forEach(function (c) { s += '--ds-' + c.replace(/_/g, '-') + ':' + val(mode, c) + ';'; });
  var base = parseFloat(val(mode, 'font_size')) || 14, rad = parseFloat(val(mode, 'radius')) || 8;
  s += '--ds-text-base:' + base + 'px;--ds-radius:' + rad + 'px;--ds-radius-sm:' + Math.max(rad - 4, 2) + 'px;';
  s += '--ds-ink-3:' + val(mode, 'ink_2') + ';';
  s += '--ds-brand-soft-line:color-mix(in srgb,' + val(mode, 'brand') + ' 30%,transparent);';
  s += '--ds-font-ui:' + (DS_FONTS[val(mode, 'font_family')] || DS_FONTS.inter) + ';';
  var bg = val(mode, 'btn_bg'), ik = val(mode, 'btn_ink'), style = val(mode, 'btn_style'), bd = bg, hv;
  if (style === 'soft') { bg = 'var(--ds-brand-soft)'; ik = 'var(--ds-brand)'; hv = 'var(--ds-brand-soft-line)'; bd = 'var(--ds-brand-soft-line)'; }
  else if (style === 'outline') { bg = 'transparent'; ik = val(mode, 'btn_bg'); hv = 'var(--ds-brand-soft)'; bd = val(mode, 'btn_bg'); }
  else { hv = val(mode, 'btn_hover'); }
  s += '--ds-btn-bg:' + bg + ';--ds-btn-ink:' + ik + ';--ds-btn-hover:' + hv + ';--ds-btn-border:' + bd + ';';
  s += '--ds-btn-radius:' + (parseFloat(val(mode, 'btn_radius')) || 0) + 'px;--ds-btn-weight:' + val(mode, 'btn_weight') + ';';
  var pad = ({compact: '7px 11px', normal: '12px 14px', large: '15px 18px'})[val(mode, 'btn_size')] || '12px 14px';
  s += '--ds-btn-pad-y:' + pad.split(' ')[0] + ';--ds-btn-pad-x:' + pad.split(' ')[1] + ';';
  return s + shadowVars(mode, val(mode, 'shadow')) + buildExtra(mode);
}
function applyPreview() {
  document.getElementById('previewLight').style.cssText = buildVars('light');
  document.getElementById('previewDark').style.cssText  = buildVars('dark');
  document.getElementById('previewLight').style.display = (prevMode === 'dark')  ? 'none' : '';
  document.getElementById('previewDark').style.display  = (prevMode === 'light') ? 'none' : '';
}

/* -- Contrast -- */
function lum(h) {
  var n = parseInt(h.slice(1), 16), c = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map(function (v) { v /= 255; return v <= .03928 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4); });
  return .2126 * c[0] + .7152 * c[1] + .0722 * c[2];
}
function ratio(a, b) { var l1 = lum(a), l2 = lum(b); if (l1 < l2) { var t = l1; l1 = l2; l2 = t; } return (l1 + .05) / (l2 + .05); }
function cell(mode, fg, bg) {
  var f = expandHex(gv(mode, fg)), b = expandHex(gv(mode, bg));
  if (!f || !b) return '<span style="color:var(--text-muted)">n/a</span>';
  var r = ratio(f, b), cls, txt;
  if (r >= 7) { cls = 'ct-aaa'; txt = 'AAA'; } else if (r >= 4.5) { cls = 'ct-aa'; txt = 'AA'; } else if (r >= 3) { cls = 'ct-lg'; txt = 'Large only'; } else { cls = 'ct-fail'; txt = 'Fail'; }
  return '<div class="ct-cell"><span class="ct-sw" style="background:' + b + ';color:' + f + '">Aa</span><strong>' + r.toFixed(2) + '</strong><span class="ct-badge ' + cls + '">' + txt + '</span></div>';
}
function renderContrast() {
  var h = '';
  PAIRS.forEach(function (p) { h += '<tr><td>' + p[0] + '</td><td>' + cell('light', p[1], p[2]) + '</td><td>' + cell('dark', p[1], p[2]) + '</td></tr>'; });
  document.getElementById('contrastBody').innerHTML = h;
}

/* -- Dirty tracking -- */
function named() { return Array.prototype.filter.call(form.elements, function (e) { return /^x?(light|dark|all)\[/.test(e.name || ''); }); }
function snapshot() { named().forEach(function (e) { INIT[e.name] = e.value; }); }
function refreshDirty() {
  var n = 0;
  named().forEach(function (e) {
    var ch = INIT[e.name] !== e.value, w = e.closest('.dsf');
    if (w) {
      w.classList.toggle('changed', ch);
      if (w.classList.contains('dsf-x')) w.classList.toggle('hasval', e.value !== '');
    }
    if (ch) n++;
  });
  var b = document.getElementById('dirtyBadge');
  b.textContent = n ? (n + ' unsaved change' + (n > 1 ? 's' : '')) : 'No unsaved changes';
  b.classList.toggle('on', n > 0);
  return n;
}
function update() { applyPreview(); renderContrast(); refreshDirty(); }

/* -- Visibility (mode / tab / search) -- */
function refresh() {
  var q = document.getElementById('dsSearch').value.trim().toLowerCase();
  document.querySelectorAll('.ds-group').forEach(function (g) {
    var any = false, titleHit = q && g.dataset.title.toLowerCase().indexOf(q) > -1;
    g.querySelectorAll('.dsf').forEach(function (f) {
      var m = !q || titleHit || f.dataset.label.indexOf(q) > -1;
      f.style.display = m ? '' : 'none'; if (m) any = true;
    });
    var modeOk = g.dataset.mode === curMode || g.dataset.mode === 'all';
    g.classList.toggle('show', modeOk && (q ? true : g.dataset.tab === curTab) && any);
  });
  document.getElementById('contrastPanel').classList.toggle('show', curTab === 'contrast' && !q);
  document.querySelectorAll('.ds-tab').forEach(function (t) { t.classList.toggle('on', !q && t.dataset.tab === curTab); });
  document.querySelectorAll('[data-edit]').forEach(function (b) { b.classList.toggle('on', b.dataset.edit === curMode); });
  document.getElementById('btnCopyTxt').textContent = 'Copy from ' + (curMode === 'light' ? 'Dark' : 'Light');
}

/* -- Events -- */
form.addEventListener('input', function (e) {
  var t = e.target;
  if (t.classList.contains('dsx-pick')) {
    t.closest('.dsf').querySelector('.dsf-hex').value = t.value;
  } else if (t.classList.contains('dsf-hex') && t.name) {
    syncSiblings(t);
  } else if (t.classList.contains('dsf-hex')) {
    var v = expandHex(t.value), c = t.closest('.dsf').querySelector('input[type=color]');
    if (v && c) c.value = v; else return;
  } else if (t.classList.contains('dsf-range')) {
    var n = t.closest('.dsf').querySelector('input[type=number]'); if (n) n.value = t.value;
  } else if (t.name) { syncSiblings(t); } else { return; }
  update();
});
form.addEventListener('change', function (e) { if (e.target.name) update(); });

form.addEventListener('click', function (e) {
  var cb = e.target.closest('.dsf-clear');
  if (cb) {
    var cm = cb.closest('.dsf').querySelector('[name]');
    cm.value = ''; update(); return;
  }
  var rb = e.target.closest('.dsf-reset');
  if (rb) {
    var m = rb.closest('.dsf').querySelector('[name]');
    m.value = INIT[m.name]; syncSiblings(m); update(); return;
  }
});

document.getElementById('dsTabs').addEventListener('click', function (e) {
  var t = e.target.closest('.ds-tab'); if (!t) return;
  curTab = t.dataset.tab; document.getElementById('dsSearch').value = ''; refresh();
});
document.querySelectorAll('[data-edit]').forEach(function (b) {
  b.addEventListener('click', function () { curMode = b.dataset.edit; if (prevMode !== 'split') prevMode = curMode; syncPrevSeg(); refresh(); applyPreview(); });
});
function syncPrevSeg() { document.querySelectorAll('[data-prev]').forEach(function (b) { b.classList.toggle('on', b.dataset.prev === prevMode); }); }
document.querySelectorAll('[data-prev]').forEach(function (b) {
  b.addEventListener('click', function () { prevMode = b.dataset.prev; syncPrevSeg(); applyPreview(); });
});
document.getElementById('dsSearch').addEventListener('input', refresh);

(function () {
  var row = document.getElementById('presetRow');
  Object.keys(PRESETS).forEach(function (name) {
    var p = PRESETS[name], b = document.createElement('button');
    b.type = 'button'; b.className = 'ds-preset';
    b.innerHTML = '<span class="sw"><i style="background:' + p.light.brand + '"></i><i style="background:' + p.dark.brand + '"></i></span>' + name;
    b.addEventListener('click', function () {
      ['light', 'dark'].forEach(function (m) { Object.keys(p[m]).forEach(function (k) { setVal(m, k, p[m][k]); }); });
      update(); toast(name + ' preset applied. Review it, then click Save changes.');
    });
    row.appendChild(b);
  });
})();

document.getElementById('btnSync').addEventListener('click', function () {
  var other = curMode === 'light' ? 'dark' : 'light';
  NON_COLOR.forEach(function (c) { setVal(other, c, val(curMode, c)); });
  update(); toast('Fonts, radius, button style and shadow copied to ' + other + ' mode.');
});
document.getElementById('btnCopy').addEventListener('click', function () {
  var other = curMode === 'light' ? 'dark' : 'light';
  if (!confirm('Copy ALL core values from ' + other + ' mode into ' + curMode + ' mode?')) return;
  DS_ALL.concat(NON_COLOR).forEach(function (c) { setVal(curMode, c, val(other, c)); });
  update(); toast('Copied from ' + other + ' mode. Not saved yet.');
});

/* Export / import (core options + extra sidebar/table options) */
document.getElementById('btnExport').addEventListener('click', function () {
  var o = {light: {}, dark: {}, ext: {}};
  ['light', 'dark'].forEach(function (m) { DS_ALL.concat(NON_COLOR).forEach(function (c) { o[m][c] = val(m, c); }); });
  named().forEach(function (e) { if (e.name.charAt(0) === 'x') o.ext[e.name] = e.value; });
  var a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([JSON.stringify(o, null, 2)], {type: 'application/json'}));
  a.download = 'design-system-' + new Date().toISOString().slice(0, 10) + '.json';
  document.body.appendChild(a); a.click(); a.remove();
});
document.getElementById('btnImport').addEventListener('click', function () { document.getElementById('importFile').click(); });
document.getElementById('importFile').addEventListener('change', function (e) {
  var f = e.target.files[0]; if (!f) return;
  var r = new FileReader();
  r.onload = function () {
    try {
      var o = JSON.parse(r.result), n = 0, bad = 0;
      ['light', 'dark'].forEach(function (m) { if (o[m]) Object.keys(o[m]).forEach(function (k) { if (main(m, k)) { setVal(m, k, o[m][k]) ? n++ : bad++; } }); });
      if (o.ext) Object.keys(o.ext).forEach(function (full) {
        var mm = full.match(/^(x[a-z]+)\[(.+)\]$/);
        if (mm && main(mm[1], mm[2])) { setVal(mm[1], mm[2], o.ext[full]) ? n++ : bad++; }
      });
      update(); toast('Imported ' + n + ' values' + (bad ? ' (' + bad + ' skipped as invalid)' : '') + '. Click Save changes to keep them.');
    } catch (err) { toast('That file is not valid design JSON.'); }
    e.target.value = '';
  };
  r.readAsText(f);
});

document.addEventListener('keydown', function (e) {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); document.getElementById('saveBtn').click(); }
});
form.addEventListener('submit', function () { submitting = true; });
window.addEventListener('beforeunload', function (e) { if (!submitting && refreshDirty() > 0) { e.preventDefault(); e.returnValue = ''; } });

document.addEventListener('DOMContentLoaded', function () { snapshot(); refresh(); update(); });
</script>
