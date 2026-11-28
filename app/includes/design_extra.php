<?php
/**
 * includes/design_extra.php — extra Design System options (sidebar, table layout).
 *
 * Stored as one JSON blob in system_config (config_key = 'ds_extra'), separate
 * from includes/design_system.php so the existing options are untouched.
 * An EMPTY option means "keep the shipped theme", so nothing here can break the
 * base look. Buckets: light / dark (colours) and all (sizes, weights, spacing).
 */

function dsx_groups(): array
{
    $w = [['', 'Default'], ['400', 'Regular'], ['500', 'Medium'], ['600', 'Semibold'], ['700', 'Bold'], ['800', 'Extra bold']];
    return [
        ['title' => 'Sidebar colours', 'tab' => 'sidebar', 'tab_label' => 'Sidebar', 'icon' => 'bars-staggered', 'scope' => 'mode', 'fields' => [
            ['sb_bg',         'Sidebar background',      'color'],
            ['sb_logo_bg',    'Logo area background',    'color'],
            ['sb_ink',        'Menu text colour',        'color'],
            ['sb_icon',       'Menu icon colour',        'color'],
            ['sb_hover_bg',   'Hover background',        'color'],
            ['sb_hover_ink',  'Hover text colour',       'color'],
            ['sb_active_bg',  'Active item background',  'color'],
            ['sb_active_ink', 'Active item text colour', 'color'],
            ['sb_sub_bg',     'Sub-menu background',     'color'],
            ['sb_sub_ink',    'Sub-menu text colour',    'color'],
            ['sb_sub_icon',   'Sub-menu icon colour',    'color'],
            ['sb_line',       'Divider / border colour', 'color'],
        ]],
        ['title' => 'Sidebar type & spacing', 'tab' => 'sidebar', 'tab_label' => 'Sidebar', 'icon' => 'text-height', 'scope' => 'all', 'fields' => [
            ['sb_font_size',     'Menu font size (px)',     'number', [11, 20]],
            ['sb_sub_font_size', 'Sub-menu font size (px)', 'number', [10, 18]],
            ['sb_weight',        'Menu font weight',        'select', $w],
            ['sb_item_pad',      'Menu item height',        'select', [['', 'Default'], ['compact', 'Compact'], ['roomy', 'Roomy']]],
        ]],
        ['title' => 'Table layout', 'tab' => 'table-layout', 'tab_label' => 'Table layout', 'icon' => 'table-cells', 'scope' => 'all', 'fields' => [
            ['t_borders',     'Border style',                      'select', [['', 'Default'], ['grid', 'Full grid'], ['rows', 'Row lines only'], ['none', 'No borders']]],
        ]],
    ];
}

/* -- storage -- */
function dsx_kv_get(string $key): string
{
    global $conn;
    $st = $conn->prepare("SELECT config_value FROM system_config WHERE config_key=? LIMIT 1");
    if (!$st) return '';
    $st->bind_param('s', $key);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    return (string) ($row['config_value'] ?? '');
}
function dsx_kv_set(string $key, string $val): bool
{
    global $conn;
    $st = $conn->prepare("INSERT INTO system_config (config_key, config_value) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)");
    if (!$st) return false;
    $st->bind_param('ss', $key, $val);
    return $st->execute();
}

/* -- validation -- */
function dsx_clean_value(array $f, $v): ?string
{
    $v = trim((string) $v);
    if ($v === '') return null;
    switch ($f[2]) {
        case 'color':
            if (preg_match('/^#?([0-9a-fA-F]{3})$/', $v, $m)) {
                $h = $m[1];
                return '#' . strtolower($h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2]);
            }
            if (preg_match('/^#?([0-9a-fA-F]{6})$/', $v, $m)) return '#' . strtolower($m[1]);
            return null;
        case 'number':
            if (!is_numeric($v)) return null;
            return (string) max($f[3][0], min($f[3][1], (int) round((float) $v)));
        case 'select':
            foreach ($f[3] as $o) if ((string) $o[0] === $v && $v !== '') return $v;
            return null;
    }
    return null;
}
function dsx_clean(array $in): array
{
    $out = ['light' => [], 'dark' => [], 'all' => []];
    foreach (dsx_groups() as $g) {
        $buckets = $g['scope'] === 'mode' ? ['light', 'dark'] : ['all'];
        foreach ($g['fields'] as $f) {
            foreach ($buckets as $b) {
                $raw = (isset($in[$b]) && is_array($in[$b])) ? ($in[$b][$f[0]] ?? '') : '';
                $c = dsx_clean_value($f, $raw);
                if ($c !== null) $out[$b][$f[0]] = $c;
            }
        }
    }
    return $out;
}
function dsx_get(): array
{
    $j = json_decode(dsx_kv_get('ds_extra'), true);
    return dsx_clean(is_array($j) ? $j : []);
}
function dsx_save(array $post): bool
{
    $in = [
        'light' => is_array($post['xlight'] ?? null) ? $post['xlight'] : [],
        'dark'  => is_array($post['xdark']  ?? null) ? $post['xdark']  : [],
        'all'   => is_array($post['xall']   ?? null) ? $post['xall']   : [],
    ];
    return dsx_kv_set('ds_extra', json_encode(dsx_clean($in)));
}
function dsx_reset(): bool
{
    return dsx_kv_set('ds_extra', '{}');
}

/* -- CSS output -- */
function dsx_css_block(string $scope, array $v): string
{
    if (!$v) return '';
    /* Every surface that shows a table has to follow the table-layout
       options - the admin shell, the customer portal and the cashdesk.
       They used to be written against `.main table` only, so the portal
       and the cashdesk kept the layout the administrator had chosen for
       somebody else. */
    $TABLES = [
        '.main table:not(.ds-prev-table):not(.ct-table)',
        '.cp-main table:not(.ds-prev-table)',
        '.cd-wrap table:not(.ds-prev-table)',
    ];
    $ac = '.sidebar .sb-link.active';
    /* defined BEFORE $rules: the array literal below interpolates it at
       build time, so an undefined $hv leaked empty selectors into the CSS
       (caught at runtime as "Undefined variable $hv"). */
    $hv = '.sidebar .sb-link:not(.sb-logout):hover';
    $rules = [
        'sb_bg'         => [['.sidebar', '.novsidebar'], 'background:{v} !important'],
        'sb_logo_bg'    => [['.sidebar .sb-logo'], 'background:{v} !important'],
        'sb_ink'        => [['.sidebar .sb-link:not(.sb-logout)', '.sidebar .sb-link:not(.sb-logout) .sb-label'], 'color:{v} !important'],
        'sb_icon'       => [['.sidebar .sb-link:not(.sb-logout) .sb-icon', '.sidebar .sb-chevron'], 'color:{v} !important'],
        'sb_hover_bg'   => [[$hv, '.sidebar .sb-sub-link:hover'], 'background:{v} !important'],
        'sb_hover_ink'  => [[$hv, "$hv .sb-label", "$hv .sb-icon", '.sidebar .sb-sub-link:hover', '.sidebar .sb-sub-link:hover i'], 'color:{v} !important'],
        'sb_active_bg'  => [[$ac, '.sidebar .sb-sub-link.active'], 'background:{v} !important'],
        'sb_active_ink' => [[$ac, "$ac .sb-label", "$ac .sb-icon", '.sidebar .sb-sub-link.active', '.sidebar .sb-sub-link.active i'], 'color:{v} !important'],
        'sb_sub_bg'     => [['.sidebar .sb-sub'], 'background:{v} !important'],
        'sb_sub_ink'    => [['.sidebar .sb-sub-link'], 'color:{v} !important'],
        'sb_sub_icon'   => [['.sidebar .sb-sub-link i'], 'color:{v} !important'],
        'sb_line'       => [['.sidebar', '.sidebar .sb-divider', '.sidebar .sb-logo'], 'border-color:{v} !important'],
        'sb_font_size'     => [['.sidebar .sb-link', '.sidebar .sb-link .sb-label'], 'font-size:{v}px !important'],
        'sb_sub_font_size' => [['.sidebar .sb-sub-link'], 'font-size:{v}px !important'],
        'sb_weight'     => [['.sidebar .sb-link .sb-label'], 'font-weight:{v} !important'],
        /* table rules are added per table container in the $TABLES loop
           below — they must not sit in this array, where $T is not in
           scope yet ("Undefined variable $T" + empty selectors in CSS). */
    ];
    /* the table rules apply to every table container */
    foreach ($TABLES as $T) {
        $rules['t_font_size:' . $T]   = [[$T, "$T td"], 'font-size:{v}px !important'];
        $rules['t_head_size:' . $T]   = [["$T thead th"], 'font-size:{v}px !important'];
        $rules['t_head_weight:' . $T] = [["$T thead th"], 'font-weight:{v} !important'];
        $rules['t_head_case:' . $T]   = [["$T thead th"], 'text-transform:{v} !important'];
        $rules['t_pad_y:' . $T]       = [["$T th", "$T td"], 'padding-top:{v}px !important;padding-bottom:{v}px !important'];
        $rules['t_pad_x:' . $T]       = [["$T th", "$T td"], 'padding-left:{v}px !important;padding-right:{v}px !important'];
    }
    $line = 'var(--ds-table-border,#e2e8f0)';
    $css = '';
    $emit = function (array $sels, string $decl) use ($scope, &$css) {
        $css .= implode(',', array_map(fn($s) => $scope . ' ' . $s, $sels)) . '{' . $decl . '}' . "\n";
    };
    foreach ($rules as $key => [$sels, $tpl]) {
        if (!isset($v[$key])) continue;
        $emit($sels, str_replace('{v}', $v[$key], $tpl));
    }
    if (isset($v['sb_item_pad'])) {
        $p = $v['sb_item_pad'] === 'compact' ? 6 : 13;
        $emit(['.sidebar .sb-link'], "padding-top:{$p}px !important;padding-bottom:{$p}px !important");
    }
    if (isset($v['t_borders'])) {
        /* every table container, like the other table rules — this used to
           use whatever $T the loop above left behind (the LAST table), so
           the chosen border style reached only the cashdesk. */
        foreach ($TABLES as $T) {
            if ($v['t_borders'] === 'grid') $emit(["$T th", "$T td"], "border:1px solid $line !important");
            if ($v['t_borders'] === 'rows') $emit(["$T th", "$T td"], "border:0 !important;border-bottom:1px solid $line !important");
            if ($v['t_borders'] === 'none') $emit(["$T th", "$T td", "$T tr"], "border:0 !important");
        }
    }
    return $css;
}
function dsx_render_css(): string
{
    try {
        $x = dsx_get();
        return dsx_css_block('body', $x['all'])
             . dsx_css_block('body:not(.dark)', $x['light'])
             . dsx_css_block('body.dark', $x['dark']);
    } catch (Throwable $e) {
        error_log('design_extra: ' . $e->getMessage());
        return '';
    }
}
