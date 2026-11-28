<?php
/**
 * permission_ui.php — shared HTML/CSS for the permission editors.
 * Used by roles.php (and available to any other editor). admin.php carries its
 * own copies of the same markup, so the two stay visually identical.
 */
require_once __DIR__ . '/permissions_catalogue.php';

if (!function_exists('isp_perm_ui_css')) {
    function isp_perm_ui_css(): string
    {
        return <<<CSS
<style>
.pm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:12px;margin-top:8px;}
.pm-group{background:var(--bg-card);border:1px solid var(--border-color);border-radius:11px;overflow:hidden;}
.pm-group-head{display:flex;align-items:center;justify-content:space-between;padding:9px 13px;background:linear-gradient(90deg,color-mix(in srgb, var(--ds-brand) 7%, transparent),transparent);border-bottom:1px solid var(--border-color);}
.pm-item{display:flex;align-items:center;justify-content:space-between;padding:7px 13px 7px 16px;border-bottom:1px solid var(--border-color);transition:background .12s;}
.pm-item:last-child{border-bottom:none;}
.pm-item:hover{background:color-mix(in srgb, var(--ds-brand) 4%, transparent);}
.pm-item-label{font-size:12.5px;color:var(--text-secondary);flex:1;}
.pm-item-checks{display:grid;grid-template-columns:repeat(5,26px);gap:0;align-items:center;justify-items:center;margin-right:4px;flex-shrink:0;}
.pm-cols{display:grid;grid-template-columns:repeat(5,26px);gap:0;font-size:9.5px;font-weight:800;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;text-align:center;margin-right:4px;}
.pm-cb{width:15px;height:15px;cursor:pointer;margin:0;}
.pm-view{accent-color:var(--ds-brand);}.pm-add{accent-color:var(--ds-success);}.pm-edit{accent-color:var(--ds-warning);}.pm-delete{accent-color:var(--ds-danger);}.pm-export{accent-color:var(--ds-success);}
.pm-na{color:var(--ds-line-strong);font-weight:800;font-size:13px;}
.pm-hot{font-size:9px;font-weight:800;text-transform:uppercase;letter-spacing:.3px;color:var(--ds-danger);background:var(--ds-danger-soft);border:1px solid var(--ds-danger-line);padding:1px 5px;border-radius:999px;margin-left:4px;}
.pm-legend{font-size:11px;color:var(--text-muted);margin-bottom:10px;}
.pm-legend b{color:var(--ds-line-strong);}
.pm-toggle-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px;}
.pm-toggle-card{display:flex;align-items:center;gap:9px;padding:9px 12px;border:1px solid var(--border-color);border-radius:10px;background:var(--bg-table-row);cursor:pointer;transition:.12s;}
.pm-toggle-card:hover{border-color:var(--border-strong);background:var(--bg-table-row-hover);}
.pm-toggle-card.danger .pm-tc-ic{background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);}
.pm-tc-ic{width:28px;height:28px;border-radius:8px;background:color-mix(in srgb, var(--ds-brand) 9%, transparent);color:var(--ds-brand);display:flex;align-items:center;justify-content:center;font-size:11.5px;flex-shrink:0;}
.pm-tc-txt{flex:1;min-width:0;display:flex;flex-direction:column;}
.pm-tc-txt b{font-size:12px;font-weight:600;color:var(--text-primary);}
.pm-tc-txt small{font-size:9.5px;color:var(--text-muted);font-weight:600;}
.pm-sw{width:16px;height:16px;accent-color:var(--ds-brand);cursor:pointer;flex-shrink:0;}
</style>
CSS;
    }
}

if (!function_exists('renderModuleGrid')) {
    function renderModuleGrid(string $prefix, array $existing = []): string
    {
        $verbs = ['view'=>'V','add'=>'A','edit'=>'E','delete'=>'D','export'=>'X'];
        $html  = '<div class="pm-grid">';
        foreach (isp_perm_catalogue()['groups'] as $g) {
            $gid   = 'g'.$prefix.'_'.preg_replace('/[^a-z0-9]/i','_',strtolower($g['name']));
            $html .= '<div class="pm-group">';
            $html .= '<div class="pm-group-head">'
                   . '<label style="display:flex;align-items:center;gap:7px;cursor:pointer;">'
                   . '<input type="checkbox" class="pm-group-toggle" data-group="'.$gid.'" '
                   . 'onchange="toggleGroup(\''.$gid.'\',this.checked)" '
                   . 'style="width:15px;height:15px;accent-color:#2563eb;"> '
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
}

if (!function_exists('renderToggleGrid')) {
    function renderToggleGrid(string $kind, string $prefix, array $existing = []): string
    {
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
}

if (!function_exists('isp_perm_ui_js')) {
    function isp_perm_ui_js(): string
    {
        return <<<JS
<script>
function toggleGroup(groupId, checked) {
    document.querySelectorAll('[data-group="'+groupId+'"] input[type="checkbox"]').forEach(function(cb){ cb.checked = checked; });
}
function syncGroupToggle(groupId) {
    var items = document.querySelectorAll('[data-group="'+groupId+'"] input[type="checkbox"]');
    var toggle = document.querySelector('.pm-group-toggle[data-group="'+groupId+'"]');
    if (!toggle) return;
    var all = Array.from(items).every(function(cb){ return cb.checked; });
    var any = Array.from(items).some(function(cb){ return cb.checked; });
    toggle.checked = all; toggle.indeterminate = any && !all;
}
function syncVerbs(prefix, key, changed) {
    var v = document.getElementById(prefix + '_view_' + key);
    if (!v) return;
    var others = ['add','edit','delete','export']
        .map(function(x){ return document.getElementById(prefix + '_' + x + '_' + key); })
        .filter(Boolean);
    if (changed === 'view') {
        if (!v.checked) others.forEach(function(c){ c.checked = false; });
    } else if (others.some(function(c){ return c.checked; })) {
        v.checked = true;
    }
    var box = v.closest('.pm-item-checks');
    if (box) syncGroupToggle(box.dataset.group);
}
document.addEventListener('change', function(e){
    if (e.target.closest('.pm-item-checks')) {
        var g = e.target.closest('.pm-item-checks').dataset.group;
        if (g) syncGroupToggle(g);
    }
});
</script>
JS;
    }
}
