<?php
/**
 * includes/design_system.php
 * ----------------------------------------------------------------------------
 * Global Design-System customisation store + runtime CSS emitter.
 *
 * Persistence : a single JSON blob in the existing `system_config` key/value
 *               table (config_key = 'design_system'). No new table required.
 *
 * Rendering   : ds_render_custom_css() emits :root / body.dark overrides. The
 *               runtime <style id="ds-custom"> is injected by includes/header.php
 *               AFTER classic.css, so these values win the cascade without
 *               touching any shipped stylesheet. Nothing here can break the
 *               base theme — if the blob is missing the defaults are returned
 *               and the page renders exactly as classic.css defines it.
 *
 * Editable surface (per mode): brand, brand-hover, on-brand text, soft brand
 * bg, page canvas, card surface, border line, text ink, muted text, base font
 * size, corner radius, UI font family. A few dependent variables (surface-2/3,
 * glass, line-soft/strong, brand-2/3, gradients) are derived from the chosen
 * values so a single colour choice stays internally consistent.
 * ----------------------------------------------------------------------------
 */

if (!function_exists('ds_defaults')) {

    /* Mirror classic.css :root (light) and body.dark token values. */
    function ds_defaults(): array
    {
        return [
            'light' => [
                'brand'       => '#1e4e8c',
                'brand_hover' => '#153c6e',
                'brand_ink'   => '#ffffff',
                'brand_soft'  => '#eaf1f9',
                'canvas'      => '#f3f6fa',
                'surface'     => '#ffffff',
                'line'        => '#dce3ec',
                'ink'         => '#16233a',
                'ink_2'       => '#48586e',
                'radius'      => '8',
                'font_size'   => '16',
                'font_family' => 'inter',
                /* Buttons */
                'btn_bg'      => '#1e4e8c',
                'btn_ink'     => '#ffffff',
                'btn_hover'   => '#153c6e',
                'btn_radius'  => '6',
                'btn_style'   => 'solid',
                'btn_weight'  => '700',
                'btn_size'    => 'normal',
                /* Tables */
                'table_head_bg'  => '#f7f9fc',
                'table_head_ink' => '#48586e',
                'table_stripe'   => '#f7f9fc',
                'table_hover'    => '#f2f6fb',
                'table_border'   => '#dce3ec',
                'table_ink'      => '#16233a',
                /* Links & inputs */
                'link'         => '#1e4e8c',
                'input_bg'     => '#ffffff',
                'input_border' => '#c3cedd',
                /* Status colours */
                'success'       => '#1e7a52',
                'success_soft'  => '#e7f4ed',
                'success_line'  => '#bcdcc9',
                'warning'       => '#a86412',
                'warning_soft'  => '#fbf1df',
                'warning_line'  => '#ecd6a4',
                'danger'        => '#b43535',
                'danger_soft'   => '#fbe9e9',
                'danger_line'   => '#ecc2c2',
                /* Depth */
                'shadow' => 'default',
            ],
            'dark' => [
                'brand'       => '#7fb0ee',
                'brand_hover' => '#a8cdf6',
                'brand_ink'   => '#0f1721',
                'brand_soft'  => '#1c2f47',
                'canvas'      => '#0f1721',
                'surface'     => '#18232f',
                'line'        => '#2a3949',
                'ink'         => '#e9eff7',
                'ink_2'       => '#b3c0d0',
                'radius'      => '8',
                'font_size'   => '16',
                'font_family' => 'inter',
                /* Buttons */
                'btn_bg'      => '#7fb0ee',
                'btn_ink'     => '#0f1721',
                'btn_hover'   => '#a8cdf6',
                'btn_radius'  => '6',
                'btn_style'   => 'solid',
                'btn_weight'  => '700',
                'btn_size'    => 'normal',
                /* Tables */
                'table_head_bg'  => '#1f2c3a',
                'table_head_ink' => '#b3c0d0',
                'table_stripe'   => '#1f2c3a',
                'table_hover'    => '#22303f',
                'table_border'   => '#2a3949',
                'table_ink'      => '#e9eff7',
                /* Links & inputs */
                'link'         => '#7fb0ee',
                'input_bg'     => '#18232f',
                'input_border' => '#3b4c5f',
                /* Status colours */
                'success'       => '#6cc79a',
                'success_soft'  => '#17332a',
                'success_line'  => '#2b5643',
                'warning'       => '#e0b064',
                'warning_soft'  => '#382d18',
                'warning_line'  => '#5d4a24',
                'danger'        => '#ea8b8b',
                'danger_soft'   => '#3a2024',
                'danger_line'   => '#613438',
                /* Depth */
                'shadow' => 'default',
            ],
        ];
    }

    /* UI font stacks keyed by the select option value. */
    function ds_font_stack(string $key): string
    {
        $stacks = [
            'inter'   => '"Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
            'jakarta' => '"Plus Jakarta Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif',
            'system'  => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
            'roboto'  => '"Roboto", -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif',
            'georgia' => 'Georgia, "Times New Roman", Times, serif',
            'mono'    => '"JetBrains Mono", ui-monospace, SFMono-Regular, Consolas, monospace',
        ];
        return $stacks[$key] ?? $stacks['inter'];
    }

    function ds_font_label(string $key): string
    {
        return [
            'inter'   => 'Inter (default)',
            'jakarta' => 'Plus Jakarta Sans',
            'system'  => 'System UI',
            'roboto'  => 'Roboto',
            'georgia' => 'Georgia (serif)',
            'mono'    => 'JetBrains Mono',
        ][$key] ?? 'Inter (default)';
    }

    function ds_font_keys(): array
    {
        return ['inter', 'jakarta', 'system', 'roboto', 'georgia', 'mono'];
    }

    /* ── Colour helpers ──────────────────────────────────────────────────── */
    function ds_norm_hex(string $h): string
    {
        $h = strtolower(ltrim($h, '#'));
        if (strlen($h) === 3) {
            $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
        }
        return preg_match('/^[0-9a-f]{6}$/', $h) ? '#' . $h : '#000000';
    }

    function ds_is_hex(string $h): bool
    {
        return (bool) preg_match('/^#?[0-9a-fA-F]{3}$|^#?[0-9a-fA-F]{6}$/', $h);
    }

    /* Linear blend of two hex colours. $t=0 → $a, $t=1 → $b. */
    function ds_blend(string $a, string $b, float $t): string
    {
        $a = ds_norm_hex($a);
        $b = ds_norm_hex($b);
        $ar = hexdec(substr($a, 1, 2)); $ag = hexdec(substr($a, 3, 2)); $ab = hexdec(substr($a, 5, 2));
        $br = hexdec(substr($b, 1, 2)); $bg = hexdec(substr($b, 3, 2)); $bb = hexdec(substr($b, 5, 2));
        $r = (int) round($ar + ($br - $ar) * $t);
        $g = (int) round($ag + ($bg - $ag) * $t);
        $bl = (int) round($ab + ($bb - $ab) * $t);
        $clamp = fn($v) => max(0, min(255, $v));
        return sprintf('#%02x%02x%02x', $clamp($r), $clamp($g), $clamp($bl));
    }

    /* ── Read merged settings (defaults ← stored) ─────────────────────────── */
    function ds_get_settings(): array
    {
        global $conn;
        $defaults = ds_defaults();
        $stored = null;
        try {
            if (!empty($conn) && is_object($conn)) {
                $res = $conn->query("SELECT config_value FROM system_config WHERE config_key='design_system' LIMIT 1");
                if ($res && $res->num_rows) {
                    $row = $res->fetch_assoc();
                    $dec = json_decode($row['config_value'], true);
                    if (is_array($dec)) {
                        $stored = $dec;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('ds_get_settings: ' . $e->getMessage());
        }
        if (!$stored) {
            return $defaults;
        }
        foreach (['light', 'dark'] as $mode) {
            if (!isset($stored[$mode]) || !is_array($stored[$mode])) {
                $stored[$mode] = [];
            }
            $stored[$mode] = array_merge($defaults[$mode], $stored[$mode]);
        }
        return $stored;
    }

    /* ── Shadow intensity presets ─────────────────────────────────────────── */
    function ds_shadow_preset(string $key, string $mode): array
    {
        $presets = [
            'none' => ['xs' => 'none', 'sm' => 'none', 'md' => 'none', 'lg' => 'none'],
            'subtle' => [
                'xs' => '0 1px 1px rgba(16,32,56,.04)',
                'sm' => '0 1px 2px rgba(16,32,56,.05)',
                'md' => '0 3px 10px -6px rgba(16,32,56,.10)',
                'lg' => '0 10px 30px -12px rgba(16,32,56,.14)',
            ],
            'default' => [
                'light' => [
                    'xs' => '0 1px 2px rgba(16, 32, 56, 0.06)',
                    'sm' => '0 1px 2px rgba(16, 32, 56, 0.06), 0 1px 8px rgba(16, 32, 56, 0.04)',
                    'md' => '0 6px 18px -8px rgba(16, 32, 56, 0.18), 0 1px 3px rgba(16, 32, 56, 0.06)',
                    'lg' => '0 24px 60px -18px rgba(16, 32, 56, 0.28), 0 8px 20px -10px rgba(16, 32, 56, 0.16)',
                ],
                'dark' => [
                    'xs' => '0 1px 2px rgba(0, 0, 0, 0.30)',
                    'sm' => '0 1px 3px rgba(0, 0, 0, 0.32)',
                    'md' => '0 8px 22px -10px rgba(0, 0, 0, 0.60)',
                    'lg' => '0 24px 60px -20px rgba(0, 0, 0, 0.75)',
                ],
            ],
            'strong' => [
                'xs' => '0 1px 3px rgba(16,32,56,.10)',
                'sm' => '0 2px 6px rgba(16,32,56,.10), 0 1px 2px rgba(16,32,56,.06)',
                'md' => '0 10px 28px -8px rgba(16,32,56,.28)',
                'lg' => '0 30px 70px -18px rgba(16,32,56,.40)',
            ],
        ];
        if ($key === 'default') {
            return $presets['default'][$mode] ?? $presets['default']['light'];
        }
        return $presets[$key] ?? $presets['default'][$mode] ?? $presets['default']['light'];
    }

    /* ── Build one mode block (:root or body.dark) ────────────────────────── */
    function ds_build_block(array $v, string $mode = 'light'): string
    {
        $lines = [];

        /* Direct-mapped colour variables */
        $direct = [
            'brand'       => ['--ds-brand'],
            'brand_hover' => ['--ds-brand-hover', '--ds-brand-active', '--ds-accent'],
            'brand_ink'   => ['--ds-brand-ink'],
            'brand_soft'  => ['--ds-brand-soft', '--ds-brand-soft-line', '--ds-violet-soft'],
            'canvas'      => ['--ds-canvas'],
            'surface'     => ['--ds-surface'],
            'line'        => ['--ds-line'],
            'ink'         => ['--ds-ink', '--ds-ink-inverse'],
            'ink_2'       => ['--ds-ink-2', '--ds-ink-3'],
            /* Buttons */
            'btn_bg'      => ['--ds-btn-bg'],
            'btn_ink'     => ['--ds-btn-ink'],
            'btn_hover'   => ['--ds-btn-hover'],
            /* Tables */
            'table_head_bg'  => ['--ds-table-head-bg'],
            'table_head_ink' => ['--ds-table-head-ink'],
            'table_stripe'   => ['--ds-table-stripe'],
            'table_hover'    => ['--ds-table-hover'],
            'table_border'   => ['--ds-table-border'],
            'table_ink'      => ['--ds-table-ink'],
            /* Links & inputs */
            'link'         => ['--ds-link'],
            'input_bg'     => ['--ds-input-bg'],
            'input_border' => ['--ds-input-border'],
            /* Status colours */
            'success'       => ['--ds-success'],
            'success_soft'  => ['--ds-success-soft'],
            'success_line'  => ['--ds-success-line'],
            'warning'       => ['--ds-warning'],
            'warning_soft'  => ['--ds-warning-soft'],
            'warning_line'  => ['--ds-warning-line'],
            'danger'        => ['--ds-danger'],
            'danger_soft'   => ['--ds-danger-soft'],
            'danger_line'   => ['--ds-danger-line'],
        ];
        foreach ($direct as $ctrl => $vars) {
            if (!isset($v[$ctrl])) {
                continue;
            }
            $val = $v[$ctrl];
            foreach ($vars as $var) {
                $lines[] = "  $var: " . ds_norm_hex($val) . ';';
            }
        }

        /* Typography */
        $lines[] = '  --ds-text-base: ' . ((float) ($v['font_size'] ?? 16)) . 'px;';
        $lines[] = '  --ds-font-ui: ' . ds_font_stack($v['font_family'] ?? 'inter') . ';';

        /* Radius scale derived from the single chosen radius */
        $r = (float) ($v['radius'] ?? 8);
        $lines[] = '  --ds-radius: ' . $r . 'px;';
        $lines[] = '  --ds-radius-xs: ' . max(0, $r - 4) . 'px;';
        $lines[] = '  --ds-radius-sm: ' . max(0, $r - 2) . 'px;';
        $lines[] = '  --ds-radius-lg: ' . ($r + 2) . 'px;';
        $lines[] = '  --ds-radius-xl: ' . ($r + 4) . 'px;';
        $lines[] = '  --ds-radius-full: 999px;';

        /* Derived surfaces / glass (progressively toward the canvas) */
        $surface = ds_norm_hex($v['surface'] ?? '#ffffff');
        $canvas  = ds_norm_hex($v['canvas']  ?? '#f3f6fa');
        $line    = ds_norm_hex($v['line']    ?? '#dce3ec');
        $ink     = ds_norm_hex($v['ink']     ?? '#16233a');
        $brand   = ds_norm_hex($v['brand']       ?? '#1e4e8c');
        $brandHover = ds_norm_hex($v['brand_hover'] ?? '#153c6e');
        $brandSoft  = ds_norm_hex($v['brand_soft']  ?? '#eaf1f9');

        $s2 = ds_blend($surface, $canvas, 0.35);
        $s3 = ds_blend($surface, $canvas, 0.65);
        $lines[] = "  --ds-surface-2: $s2;";
        $lines[] = "  --ds-surface-3: $s3;";
        $lines[] = "  --ds-glass: $surface;";
        $lines[] = "  --ds-glass-2: $s2;";
        $lines[] = "  --ds-glass-line: $line;";

        /* Lines: soft blends toward canvas, strong blends toward ink.
           This keeps the right light/dark relationship in both modes. */
        $lines[] = '  --ds-line-soft: ' . ds_blend($line, $canvas, 0.40) . ';';
        $lines[] = '  --ds-line-strong: ' . ds_blend($line, $ink, 0.25) . ';';
        $lines[] = "  --ds-table-head-rule: $line;";

        /* Brand variants + flat gradients */
        $lines[] = "  --ds-brand-2: $brandHover;";
        $lines[] = "  --ds-brand-3: $brand;";
        $lines[] = "  --ds-grad-brand: linear-gradient(135deg, $brand 0%, $brand 100%);";
        $lines[] = "  --ds-grad-brand-soft: linear-gradient(135deg, $brandSoft 0%, $brandSoft 100%);";
        $lines[] = "  --ds-grad-violet: linear-gradient(135deg, $brand 0%, $brand 100%);";
        $lines[] = "  --ds-grad-cyan: linear-gradient(135deg, $brand 0%, $brand 100%);";

        /* ── Button design (style / radius / weight / size) ─────────────────── */
        $bgRaw  = ds_norm_hex($v['btn_bg']    ?? '#1e4e8c');
        $ink    = ds_norm_hex($v['btn_ink']   ?? '#ffffff');
        $hover  = ds_norm_hex($v['btn_hover'] ?? '#153c6e');
        $style  = $v['btn_style'] ?? 'solid';

        if ($style === 'soft') {
            $bg    = 'var(--ds-brand-soft)';
            $ink   = 'var(--ds-brand)';
            $hover = 'var(--ds-brand-soft-line)';
            $bd    = 'var(--ds-brand-soft-line)';
        } elseif ($style === 'outline') {
            $bg    = 'transparent';
            $ink   = $bgRaw;
            $hover = 'var(--ds-brand-soft)';
            $bd    = $bgRaw;
        } else { /* solid (default) */
            $bg    = $bgRaw;
            $bd    = $bgRaw;
        }
        $lines[] = "  --ds-btn-bg: $bg;";
        $lines[] = "  --ds-btn-ink: $ink;";
        $lines[] = "  --ds-btn-hover: $hover;";
        $lines[] = "  --ds-btn-border: $bd;";

        $br = (float) ($v['btn_radius'] ?? 6);
        $lines[] = '  --ds-btn-radius: ' . $br . 'px;';
        $lines[] = '  --ds-btn-weight: ' . ((int) ($v['btn_weight'] ?? 700)) . ';';

        $sizePad = [
            'compact' => [7, 11],
            'normal'  => [12, 14],
            'large'   => [15, 18],
        ][$v['btn_size'] ?? 'normal'] ?? [12, 14];
        $lines[] = '  --ds-btn-pad-y: ' . $sizePad[0] . 'px;';
        $lines[] = '  --ds-btn-pad-x: ' . $sizePad[1] . 'px;';

        /* ── Shadow intensity (none / subtle / default / strong) ────────────── */
        $shadow = ds_shadow_preset($v['shadow'] ?? 'default', $mode);
        $lines[] = "  --ds-shadow-xs: {$shadow['xs']};";
        $lines[] = "  --ds-shadow-sm: {$shadow['sm']};";
        $lines[] = "  --ds-shadow-md: {$shadow['md']};";
        $lines[] = "  --ds-shadow-lg: {$shadow['lg']};";

        return implode("\n", $lines);
    }

    /* True only when a superadmin has actually saved a customisation. Until
       then ds-custom stays empty so the Phase-1 "remove one link" rollback
       (which disables classic.css) fully reverts — the shipped defaults live
       in classic.css, not in this override layer. */
    function ds_has_custom(): bool
    {
        global $conn;
        try {
            if (!empty($conn) && is_object($conn)) {
                $res = $conn->query("SELECT 1 FROM system_config WHERE config_key='design_system' LIMIT 1");
                if ($res && $res->num_rows) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            error_log('ds_has_custom: ' . $e->getMessage());
        }
        return false;
    }

    /* ── Full runtime CSS string ──────────────────────────────────────────── */
    function ds_render_custom_css(): string
    {
        if (!ds_has_custom()) {
            return '';
        }
        $s = ds_get_settings();
        $light = ds_build_block($s['light'], 'light');
        $dark  = ds_build_block($s['dark'], 'dark');

        /* Force form controls + tables to follow the chosen base size.
           theme.css hard-codes !important sizes on these, so we must beat it
           with our own !important that points at the variable.
           Tables track --ds-text-table, not --ds-text-base: a twelve-column
           customer list set in 16px could not show its last column without a
           sideways scroll, and the density scale is derived from the same
           base so the font-size control still moves them together. */
        $force = "body input,\nbody select,\nbody textarea,\nbody .form-control,\nbody .form-select {\n  font-size: var(--ds-text-base) !important;\n}\n"
               . "body table,\nbody table td {\n  font-size: var(--ds-text-table) !important;\n}\n"
               . "body table th {\n  font-size: var(--ds-text-table-head) !important;\n}";

        return ":root {\n$light\n}\n\n"
             . "body.dark,\nhtml[data-ds-theme=\"dark\"] {\n$dark\n}\n\n"
             . $force . "\n";
    }

    /* ── Save posted settings (validated) ─────────────────────────────────── */
    function ds_save_settings(array $post): array
    {
        global $conn;
        $defaults = ds_defaults();
        $hexCtrls = [
            'brand', 'brand_hover', 'brand_ink', 'brand_soft', 'canvas', 'surface', 'line', 'ink', 'ink_2',
            'btn_bg', 'btn_ink', 'btn_hover',
            'table_head_bg', 'table_head_ink', 'table_stripe', 'table_hover', 'table_border', 'table_ink',
            'link', 'input_bg', 'input_border',
            'success', 'success_soft', 'success_line', 'warning', 'warning_soft', 'warning_line',
            'danger', 'danger_soft', 'danger_line',
        ];
        $numCtrls = ['radius', 'font_size', 'btn_radius'];
        $selectMap = [
            'font_family' => ds_font_keys(),
            'btn_style'   => ['solid', 'soft', 'outline'],
            'btn_weight'  => ['500', '600', '700'],
            'btn_size'    => ['compact', 'normal', 'large'],
            'shadow'      => ['none', 'subtle', 'default', 'strong'],
        ];
        $out = ['light' => [], 'dark' => []];

        foreach (['light', 'dark'] as $mode) {
            $src = $post[$mode] ?? [];
            foreach ($defaults[$mode] as $ctrl => $def) {
                $val = $src[$ctrl] ?? $def;
                if (in_array($ctrl, $hexCtrls, true)) {
                    $val = '#' . ltrim((string) $val, '#');
                    if (!ds_is_hex($val)) {
                        return ['ok' => false, 'msg' => "Invalid colour for $mode / $ctrl"];
                    }
                } elseif (in_array($ctrl, $numCtrls, true)) {
                    $val = (string) ((float) $val);
                    $n = (float) $val;
                    if ($n < 0 || $n > 40) {
                        return ['ok' => false, 'msg' => "Size out of range for $mode / $ctrl (0–40)"];
                    }
                } elseif (array_key_exists($ctrl, $selectMap)) {
                    if (!in_array((string) $val, $selectMap[$ctrl], true)) {
                        return ['ok' => false, 'msg' => "Invalid option for $mode / $ctrl"];
                    }
                }
                $out[$mode][$ctrl] = $val;
            }
        }

        $json = json_encode($out);
        try {
            if (empty($conn) || !is_object($conn)) {
                return ['ok' => false, 'msg' => 'Database connection unavailable'];
            }
            $esc = $conn->real_escape_string($json);
            $conn->query("INSERT INTO system_config (config_key, config_value, updated_at)
                          VALUES ('design_system', '$esc', NOW())
                          ON DUPLICATE KEY UPDATE config_value='$esc', updated_at=NOW()");
            if (!empty($conn->error)) {
                return ['ok' => false, 'msg' => $conn->error];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
        return ['ok' => true, 'msg' => 'Design system saved'];
    }

    /* ── Reset to shipped defaults ────────────────────────────────────────── */
    function ds_reset_settings(): array
    {
        global $conn;
        try {
            if (!empty($conn) && is_object($conn)) {
                $conn->query("DELETE FROM system_config WHERE config_key='design_system'");
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
        return ['ok' => true, 'msg' => 'Reset to default theme'];
    }
}
