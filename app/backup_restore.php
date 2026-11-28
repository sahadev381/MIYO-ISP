<?php
require_once 'config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
if (!isSuperAdmin()) { header('Location: index.php'); exit; }

$page_title = "Backup & Restore";
$active     = "settings";

/* DB credentials now loaded via config.php -> db_credentials.php (outside web root) */
$db_host = DB_HOST;
$db_user = DB_USER;
$db_pass = DB_PASS;
$db_name = DB_NAME;

$msg = ''; $msg_type = 'success';
$backup_dir = __DIR__ . '/backups/';
if (!is_dir($backup_dir)) @mkdir($backup_dir, 0755, true);

/* ── Create Backup ── */
if (isset($_POST['create_backup'])) {
    $label    = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($_POST['label'] ?? 'manual')) ?: 'manual';
    $filename = "backup_{$db_name}_{$label}_" . date('Ymd_His') . ".sql";
    $filepath = $backup_dir . $filename;
    $cnf      = tempnam(sys_get_temp_dir(), 'my');
    file_put_contents($cnf, "[client]\nhost={$db_host}\nuser={$db_user}\npassword={$db_pass}\n");
    chmod($cnf, 0600);
    $out = shell_exec("mysqldump --defaults-file=" . escapeshellarg($cnf) .
        " --single-transaction --routines --triggers " .
        escapeshellarg($db_name) . " > " . escapeshellarg($filepath) . " 2>&1");
    unlink($cnf);
    if (file_exists($filepath) && filesize($filepath) > 1000) {
        $msg = "Backup created: <strong>$filename</strong> (" . round(filesize($filepath)/1048576,2) . " MB)";
    } else {
        $msg = "Backup failed. Output: " . htmlspecialchars($out ?? 'empty'); $msg_type='danger';
        if (file_exists($filepath)) unlink($filepath);
    }
}

/* ── Download ── */
if (isset($_GET['download'])) {
    $path = $backup_dir . basename($_GET['download']);
    if (file_exists($path) && str_ends_with($path, '.sql')) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path); exit;
    }
}

/* ── Delete ── */
if (isset($_POST['delete_backup'])) {
    $path = $backup_dir . basename($_POST['filename']);
    if (file_exists($path)) { unlink($path); $msg = "Deleted."; }
}

/* ── Restore ── */
if (isset($_POST['restore_backup'])) {
    if ($_POST['confirm_restore'] !== 'RESTORE') {
        $msg = "Type RESTORE to confirm."; $msg_type='danger';
    } elseif (empty($_FILES['sql_file']['tmp_name'])) {
        $msg = "No file uploaded."; $msg_type='danger';
    } else {
        $cnf = tempnam(sys_get_temp_dir(), 'my');
        file_put_contents($cnf, "[client]\nhost={$db_host}\nuser={$db_user}\npassword={$db_pass}\n");
        chmod($cnf, 0600);
        $out = shell_exec("mysql --defaults-file=" . escapeshellarg($cnf) .
            " " . escapeshellarg($db_name) .
            " < " . escapeshellarg($_FILES['sql_file']['tmp_name']) . " 2>&1");
        unlink($cnf);
        $msg = empty($out) ? "Database restored successfully." : "Restore error: " . htmlspecialchars($out);
        if (!empty($out)) $msg_type = 'danger';
    }
}

/* ── List ── */
$backups = [];
foreach (glob($backup_dir . '*.sql') ?: [] as $f)
    $backups[] = ['name'=>basename($f),'size'=>filesize($f),'time'=>filemtime($f)];
usort($backups, fn($a,$b)=>$b['time']-$a['time']);

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.bk-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:24px;box-shadow:var(--ds-shadow-sm);}
.bk-inp{width:100%;padding:10px 13px;border-radius:8px;border:1.5px solid var(--ds-line);background:var(--ds-surface-2);color:var(--ds-ink);font-size:13px;font-family:inherit;outline:none;transition:border-color .15s;box-sizing:border-box;}
.bk-inp:focus{border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 10%, transparent);}
.bk-btn{display:inline-flex;align-items:center;gap:6px;padding:10px 18px;border-radius:9px;border:none;font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;transition:all .15s;text-decoration:none;}
.bk-btn:hover{filter:brightness(.92);}
.bb-blue{background:var(--ds-brand);color:var(--ds-ink-inverse);}.bb-red{background:var(--ds-danger);color:var(--ds-ink-inverse);}.bb-green{background:var(--ds-success);color:var(--ds-ink-inverse);}
.bk-lbl{display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);margin-bottom:6px;}
.bk-t{width:100%;border-collapse:collapse;font-size:12.5px;}
.bk-t th{padding:9px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;}
.bk-t td{padding:9px 14px;border-bottom:1px solid var(--ds-line);vertical-align:middle;}
.bk-t tr:last-child td{border-bottom:none;}
.bk-t tbody tr:hover td{background:color-mix(in srgb, var(--ds-brand) 3%, transparent);}
</style>
<div class="main" role="main">
<h2 style="font-size:19px;margin:0 0 4px;display:flex;align-items:center;gap:10px;">
    <i class="fa fa-database" style="color:var(--ds-brand);"></i> Backup & Restore
</h2>
<p style="color:var(--text-muted);font-size:13px;margin:0 0 20px;">Create, download, and restore database backups</p>

<?php if ($msg): ?>
<div style="padding:12px 16px;border-radius:9px;margin-bottom:16px;font-size:13px;display:flex;align-items:center;gap:9px;border:1px solid;
    background:<?=$msg_type==='danger'?'color-mix(in srgb, var(--ds-danger) 8%, transparent)':'color-mix(in srgb, var(--ds-success) 8%, transparent)'?>;
    color:<?=$msg_type==='danger'?'var(--ds-danger)':'var(--ds-success)'?>;
    border-color:<?=$msg_type==='danger'?'color-mix(in srgb, var(--ds-danger) 25%, transparent)':'color-mix(in srgb, var(--ds-success) 25%, transparent)'?>;">
    <i class="fa fa-<?=$msg_type==='danger'?'circle-exclamation':'circle-check'?>"></i><?= $msg ?>
</div>
<?php endif; ?>

<div style="background:color-mix(in srgb, var(--ds-warning) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-warning) 30%, transparent);border-radius:9px;padding:12px 16px;font-size:13px;color:var(--ds-warning);margin-bottom:20px;display:flex;align-items:center;gap:8px;">
    <i class="fa fa-triangle-exclamation"></i>
    <span><strong>Warning:</strong> Restore will overwrite your entire database. Always create a backup before restoring. This action cannot be undone.</span>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:24px;">
<div class="bk-card">
    <h3 style="font-size:15px;font-weight:700;margin:0 0 16px;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-floppy-disk" style="color:var(--ds-success);"></i> Create New Backup
    </h3>
    <form method="post">
        <div style="margin-bottom:14px;">
            <label class="bk-lbl">Backup Label</label>
            <input type="text" name="label" class="bk-inp" value="manual" placeholder="e.g. before_migration">
            <div style="font-size:11.5px;color:var(--text-muted);margin-top:5px;">Used in filename: backup_radius_<em>label</em>_<?=date('Ymd')?>.sql</div>
        </div>
        <button type="submit" name="create_backup" class="bk-btn bb-blue" style="width:100%;justify-content:center;">
            <i class="fa fa-database"></i> Create Backup Now
        </button>
    <?php echo csrf_field(); ?>
</form>
</div>
<div class="bk-card">
    <h3 style="font-size:15px;font-weight:700;margin:0 0 16px;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-cloud-arrow-up" style="color:var(--ds-danger);"></i> Restore from SQL File
    </h3>
    <form method="post" enctype="multipart/form-data">
        <div style="margin-bottom:14px;">
            <label class="bk-lbl">Upload .sql File <span style="color:var(--ds-danger);">*</span></label>
            <input type="file" name="sql_file" class="bk-inp" accept=".sql" required>
        </div>
        <div style="margin-bottom:14px;">
            <label class="bk-lbl">Confirm Restore <span style="color:var(--ds-danger);">*</span></label>
            <input type="text" name="confirm_restore" class="bk-inp" placeholder="Type: RESTORE">
            <div style="font-size:11.5px;color:var(--ds-danger);margin-top:5px;">Type exactly <strong>RESTORE</strong> to confirm</div>
        </div>
        <button type="submit" name="restore_backup" class="bk-btn bb-red" style="width:100%;justify-content:center;">
            <i class="fa fa-cloud-arrow-up"></i> Upload & Restore
        </button>
    <?php echo csrf_field(); ?>
</form>
</div>
</div>

<div class="bk-card">
    <h3 style="font-size:15px;font-weight:700;margin:0 0 16px;display:flex;align-items:center;justify-content:space-between;">
        <span><i class="fa fa-list" style="color:var(--ds-brand);"></i> Saved Backups (<?=count($backups)?>)</span>
        <span style="font-size:12px;color:var(--text-muted);">Stored in: /isp-system/backups/</span>
    </h3>
    <?php if (empty($backups)): ?>
    <div style="text-align:center;padding:30px;color:var(--text-muted);">
        <i class="fa fa-database" style="font-size:28px;display:block;margin-bottom:8px;color:var(--ds-line-strong);"></i>
        No backups yet. Create your first backup above.
    </div>
    <?php else: ?>
    <div style="overflow-x:auto;">
    <table class="bk-t">
        <thead><tr><th>Filename</th><th>Size</th><th>Created</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($backups as $b): ?>
        <tr>
            <td style="font-family:monospace;font-size:12px;"><?=htmlspecialchars($b['name'])?></td>
            <td style="white-space:nowrap;"><?=$b['size']>1048576?round($b['size']/1048576,2).' MB':round($b['size']/1024,1).' KB'?></td>
            <td style="white-space:nowrap;font-size:12px;"><?=date('d M Y H:i',$b['time'])?></td>
            <td>
                <div style="display:flex;gap:6px;">
                    <a href="?download=<?=urlencode($b['name'])?>" class="bk-btn bb-green" style="padding:5px 12px;font-size:12px;">
                        <i class="fa fa-download"></i> Download
                    </a>
                    <form method="post" style="margin:0;" onsubmit="return confirm('Delete <?=htmlspecialchars(addslashes($b['name']))?> ?')">
                        <input type="hidden" name="filename" value="<?=htmlspecialchars($b['name'])?>">
                        <button type="submit" name="delete_backup" class="bk-btn bb-red" style="padding:5px 12px;font-size:12px;"><i class="fa fa-trash"></i></button>
                    <?php echo csrf_field(); ?>
</form>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>
</div>
<?php include 'includes/footer.php'; ?>