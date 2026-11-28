<?php
/**
 * Shared Add/Edit popup chrome for NAS / OLT / Splitter pages.
 *
 * Render:
 *   require_once __DIR__ . '/includes/entity_modal.php';
 *   entity_modal_css();                 // in <head> or top of body
 *   ... HTML: <div class="em-modal" id="nasModal" onclick="if(event.target===this)closeEntityModal()"> ...
 *       form controls must use id="f_<key>" and may carry data-default="…"
 *       hidden primary key must be id="f_id"
 *   entity_modal_js([...]);            // after the modal markup
 *
 * The controller fills every control listed in `fields` from a plain object
 * passed to openEntityModal(). A positive `id` means "edit"; id=0 means "add".
 * Passing an object with id=0 still fills its values — that is how a failed
 * create reopens with the user's typing intact.
 *
 * SECURITY: always put json_encode() inside a SINGLE-QUOTED HTML attribute
 * (with JSON_HEX_APOS). The JSON string's own double quotes would otherwise
 * terminate a double-quoted attribute and produce a broken inline script.
 */

if (!function_exists('entity_modal_css')) {
function entity_modal_css(): void { ?>
<style>
.em-wrap { max-width:1300px; }

.em-page-head { display:flex; justify-content:space-between; align-items:center; gap:14px; margin-bottom:20px; flex-wrap:wrap; }
.em-page-head h2 { margin:0; font-size:20px; color:var(--text-primary); display:flex; align-items:center; gap:10px; }
.em-page-head p { margin:4px 0 0; font-size:12.5px; color:var(--text-muted); }
.em-head-acts { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }

.em-flash { display:flex; align-items:center; gap:10px; padding:11px 16px; border-radius:10px;
    margin-bottom:16px; font-size:13px; }
.em-flash.ok  { background:color-mix(in srgb, var(--ds-success) 9%, transparent); border:1px solid color-mix(in srgb, var(--ds-success) 28%, transparent); color:var(--ds-success); }
.em-flash.err { background:color-mix(in srgb, var(--ds-danger) 9%, transparent);  border:1px solid color-mix(in srgb, var(--ds-danger) 28%, transparent);  color:var(--ds-danger); }

.em-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(175px,1fr)); gap:14px; margin-bottom:20px; }
.em-stat { display:flex; align-items:center; gap:13px; padding:15px 18px; background:var(--bg-card);
    border:1px solid var(--border-color); border-radius:13px; box-shadow:var(--shadow-sm); }
.em-stat-ic { width:40px; height:40px; border-radius:11px; display:flex; align-items:center;
    justify-content:center; font-size:15px; flex-shrink:0; }
.em-stat-val { font-size:20px; font-weight:800; color:var(--text-primary); line-height:1.1; }
.em-stat-lbl { font-size:11px; font-weight:600; color:var(--text-muted); text-transform:uppercase; letter-spacing:.4px; }

.em-card { background:var(--bg-card); border:1px solid var(--border-color); border-radius:14px;
    overflow:hidden; box-shadow:var(--shadow-sm); margin-bottom:18px; }
.em-card-head { display:flex; align-items:center; gap:12px; padding:14px 18px;
    border-bottom:1px solid var(--border-color);
    background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 6%, transparent), transparent); flex-wrap:wrap; }
.em-card-head h3 { margin:0; font-size:15px; color:var(--text-primary); display:flex; align-items:center; gap:9px; }
.em-card-head .spacer { margin-left:auto; }

.em-search { position:relative; }
.em-search input { padding:8px 12px 8px 32px; border-radius:9px; border:1.5px solid var(--border-color);
    background:var(--bg-input); color:var(--text-primary); font-size:12.5px; width:230px; font-family:inherit; }
.em-search i { position:absolute; left:11px; top:50%; transform:translateY(-50%); font-size:12px; color:var(--text-muted); }

.em-table { width:100%; border-collapse:collapse; }
.em-table thead th { text-align:left; padding:11px 16px; font-size:11px; font-weight:800; text-transform:uppercase;
    letter-spacing:.5px; color:var(--text-muted); background:var(--bg-table-row-alt);
    border-bottom:1px solid var(--border-color); white-space:nowrap; }
.em-table tbody td { padding:12px 16px; font-size:13px; color:var(--text-primary);
    border-bottom:1px solid var(--border-color); vertical-align:middle; }
.em-table tbody tr:last-child td { border-bottom:none; }
.em-table tbody tr:hover { background:var(--bg-table-row-hover); }

.em-code { font-family:ui-monospace,monospace; font-size:11.5px; font-weight:700; padding:2px 8px;
    border-radius:6px; background:color-mix(in srgb, var(--ds-brand) 10%, transparent); color:var(--ds-brand); border:1px solid color-mix(in srgb, var(--ds-brand) 18%, transparent); }
.em-pill { display:inline-flex; align-items:center; gap:5px; padding:3px 10px; border-radius:20px;
    font-size:11px; font-weight:700; }
.em-pill.on   { background:color-mix(in srgb, var(--ds-success) 12%, transparent); color:var(--ds-success); border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent); }
.em-pill.off  { background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent); color:var(--ds-ink-3); border:1px solid color-mix(in srgb, var(--ds-ink-3) 22%, transparent); }
.em-pill.warn { background:color-mix(in srgb, var(--ds-warning) 12%, transparent); color:var(--ds-warning); border:1px solid color-mix(in srgb, var(--ds-warning) 25%, transparent); }

.em-acts { display:flex; gap:6px; justify-content:flex-end; }
.em-ib { width:32px; height:32px; display:inline-flex; align-items:center; justify-content:center;
    border-radius:8px; border:1px solid transparent; cursor:pointer; font-size:12.5px;
    background:none; transition:.13s; text-decoration:none; }
.em-ib.edit   { background:color-mix(in srgb, var(--ds-brand) 10%, transparent); color:var(--ds-brand); border-color:color-mix(in srgb, var(--ds-brand) 20%, transparent); }
.em-ib.edit:hover   { background:var(--ds-brand); color:var(--ds-ink-inverse); }
.em-ib.del    { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); border-color:color-mix(in srgb, var(--ds-danger) 20%, transparent); }
.em-ib.del:hover    { background:var(--ds-danger); color:var(--ds-ink-inverse); }
.em-ib.power  { background:color-mix(in srgb, var(--ds-warning) 12%, transparent); color:var(--ds-warning); border-color:color-mix(in srgb, var(--ds-warning) 25%, transparent); }
.em-ib.power:hover  { background:var(--ds-warning); color:var(--ds-ink-inverse); }

/* ── Modal ── */
.em-modal { display:none; position:fixed; inset:0; background:color-mix(in srgb, var(--ds-ink) 62%, transparent); z-index:9999;
    align-items:flex-start; justify-content:center; padding:36px 16px; overflow-y:auto;
    backdrop-filter:blur(2px); }
.em-modal.open { display:flex; }
.em-modal-box { background:var(--bg-card-solid); border:1px solid var(--border-color); border-radius:16px;
    width:min(94vw,720px); box-shadow:0 24px 70px rgba(0,0,0,.35); overflow:hidden; }
.em-modal-head { display:flex; align-items:center; justify-content:space-between; padding:16px 22px;
    border-bottom:1px solid var(--border-color);
    background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 10%, transparent), color-mix(in srgb, var(--ds-success) 6%, transparent)); }
.em-modal-head h3 { margin:0; font-size:15.5px; color:var(--text-primary); display:flex; align-items:center; gap:9px; }
.em-modal-x { background:none; border:none; font-size:22px; line-height:1; color:var(--text-muted);
    cursor:pointer; padding:0 4px; }
.em-modal-x:hover { color:var(--ds-danger); }
.em-modal-body { padding:20px 22px; display:grid; gap:14px; max-height:calc(100vh - 210px); overflow-y:auto; }
.em-modal-foot { padding:14px 22px; border-top:1px solid var(--border-color); display:flex; gap:10px;
    background:var(--bg-table-row-alt); }

.em-sec { font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.55px;
    color:var(--text-muted); border-bottom:1px solid var(--border-color); padding-bottom:6px; margin:2px 0 -2px; }
.em-sec:first-child { margin-top:0; }
.em-field label { display:block; font-size:11px; font-weight:800; text-transform:uppercase;
    letter-spacing:.5px; color:var(--text-muted); margin-bottom:6px; }
.em-field .req { color:var(--ds-danger); }
.em-inp { width:100%; padding:9px 12px; border-radius:9px; border:1.5px solid var(--border-color);
    background:var(--bg-input); color:var(--text-primary); font-size:13px; font-family:inherit;
    box-sizing:border-box; }
.em-inp:focus { outline:none; border-color:var(--ds-brand); box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-brand) 13%, transparent); }
.em-row2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
.em-row3 { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; }
.em-hint { font-size:11.5px; color:var(--text-muted); margin-top:5px; }
.em-pass { position:relative; }
.em-pass .em-inp { padding-right:38px; }
.em-pass-eye { position:absolute; right:6px; top:50%; transform:translateY(-50%); background:none;
    border:none; color:var(--text-muted); cursor:pointer; padding:5px 7px; font-size:12px; }
.em-pass-eye:hover { color:var(--ds-brand); }
@media (max-width:620px) { .em-row2, .em-row3 { grid-template-columns:1fr; } }
</style>
<?php
}
}

if (!function_exists('entity_modal_js')) {
/**
 * @param array $o [
 *   modal, form, title, save, idField,
 *   fields   => ['<data key>' => '<element id>'],
 *   addTitle, editTitle, labelKey, addLabel, editLabel, focus, table
 * ]
 */
function entity_modal_js(array $o): void {
    $cfg = [
        'modal'     => $o['modal'],
        'form'      => $o['form'],
        'title'     => $o['title'],
        'save'      => $o['save'],
        'idField'   => $o['idField'] ?? 'f_id',
        'fields'    => $o['fields'],
        'addTitle'  => $o['addTitle'],
        'editTitle' => $o['editTitle'],
        'labelKey'  => $o['labelKey'],
        'addLabel'  => $o['addLabel'],
        'editLabel' => $o['editLabel'],
        'focus'          => $o['focus'] ?? '',
        'table'          => $o['table'] ?? '',
        'optionalOnEdit' => $o['optionalOnEdit'] ?? [],
    ];

    /* "" keeps the field empty on edit (used for write-only secrets). */
    $defaults = $o['defaults'] ?? [];
    $json = json_encode($cfg, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
    $jsonDefaults = json_encode($defaults, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<script>
var EM_CFG = <?= $json ?>;
var EM_BLANK = <?= $jsonDefaults ?>;

function emById(id) { return document.getElementById(id); }

function openEntityModal(data) {
    var hasData = !!(data && typeof data === 'object');
    var id      = hasData ? (parseInt(data.id, 10) || 0) : 0;
    var isEdit  = id > 0;

    Object.keys(EM_CFG.fields).forEach(function (key) {
        var el = emById(EM_CFG.fields[key]);
        if (!el) return;
        var v = '';
        if (hasData && data[key] !== undefined && data[key] !== null) {
            v = (isEdit && EM_BLANK.indexOf(key) !== -1) ? '' : data[key];
        } else if (el.dataset && el.dataset.default !== undefined) {
            v = el.dataset.default;
        }
        el.value = v;
    });

    var idEl = emById(EM_CFG.idField);
    if (idEl) idEl.value = isEdit ? id : 0;

    /* Write-only secrets: required on add, optional (blank = keep) on edit. */
    (EM_CFG.optionalOnEdit || []).forEach(function (key) {
        var el = emById(EM_CFG.fields[key]);
        if (!el) return;
        if (isEdit) el.removeAttribute('required');
        else el.setAttribute('required', 'required');
    });

    var t = emById(EM_CFG.title);
    if (t) t.textContent = isEdit
        ? EM_CFG.editTitle + (hasData ? (data[EM_CFG.labelKey] || '') : '')
        : EM_CFG.addTitle;

    var s = emById(EM_CFG.save);
    if (s) s.innerHTML = isEdit ? EM_CFG.editLabel : EM_CFG.addLabel;

    var m = emById(EM_CFG.modal);
    if (m) m.classList.add('open');
    document.body.style.overflow = 'hidden';
    setTimeout(function () { var f = emById(EM_CFG.focus); if (f) f.focus(); }, 60);
}

function closeEntityModal() {
    var m = emById(EM_CFG.modal);
    if (m) m.classList.remove('open');
    document.body.style.overflow = '';
}

function emFilterRows(q) {
    q = (q || '').toLowerCase().trim();
    var rows = document.querySelectorAll('#' + EM_CFG.table + ' tbody tr[data-search]');
    rows.forEach(function (tr) {
        tr.style.display = (!q || tr.dataset.search.indexOf(q) !== -1) ? '' : 'none';
    });
}

function emTogglePass(inputId, btn) {
    var f = emById(inputId);
    if (!f) return;
    f.type = f.type === 'password' ? 'text' : 'password';
    btn.innerHTML = f.type === 'password' ? '<i class="fa fa-eye"></i>' : '<i class="fa fa-eye-slash"></i>';
}

document.addEventListener('keydown', function (e) {
    var m = emById(EM_CFG.modal);
    if (!m || !m.classList.contains('open')) return;
    if (e.key === 'Escape') { closeEntityModal(); }
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        var f = emById(EM_CFG.form);
        if (!f) return;
        /* requestSubmit() with NO argument uses the <form> as submitter, so
         * name="save_*" on the button is NOT posted and the handler never
         * fires. Pass the actual submit button so its value is included. */
        var btn = f.querySelector('button[type="submit"], input[type="submit"]');
        if (btn) f.requestSubmit(btn); else f.requestSubmit();
    }
});
</script>
<?php
}
}
