<?php
/*
 * user_activity_log.php — Per-customer activity log tab
 * Included inside user_view.php
 */

$u_safe  = $conn->real_escape_string($username);

/* Filters */
$f_action = trim($_GET['act_action'] ?? '');
$f_admin  = trim($_GET['act_admin']  ?? '');
$f_from   = $_GET['act_from'] ?? '';
$f_to     = $_GET['act_to']   ?? '';
$per_page = 25;
$page     = max(1, (int)($_GET['act_page'] ?? 1));
$offset   = ($page - 1) * $per_page;

/* Build WHERE
   activity_logs stores the customer username in record_id (varchar) OR description */
$where = "(record_id = '$u_safe' OR description LIKE '%$u_safe%' OR new_data LIKE '%$u_safe%')";

if ($f_action) $where .= " AND action='".$conn->real_escape_string($f_action)."'";
if ($f_admin)  $where .= " AND username='".$conn->real_escape_string($f_admin)."'";
if ($f_from)   $where .= " AND DATE(created_at)>='".$conn->real_escape_string($f_from)."'";
if ($f_to)     $where .= " AND DATE(created_at)<='".$conn->real_escape_string($f_to)."'";

$total = (int)$conn->query("SELECT COUNT(*) c FROM activity_logs WHERE $where")->fetch_assoc()['c'];
$pages = max(1, (int)ceil($total / $per_page));
$page  = min($page, $pages);

$logs = $conn->query("
    SELECT id, user_id, username AS admin, module, action, record_id,
           description, old_data, new_data, ip_address, created_at
    FROM activity_logs
    WHERE $where
    ORDER BY created_at DESC
    LIMIT $per_page OFFSET $offset
")->fetch_all(MYSQLI_ASSOC);

/* Distinct actions and admins for filter dropdowns */
$actions_list = $conn->query("SELECT DISTINCT action FROM activity_logs WHERE $where ORDER BY action")->fetch_all(MYSQLI_ASSOC);
$admins_list  = $conn->query("SELECT DISTINCT username FROM activity_logs WHERE $where AND username IS NOT NULL ORDER BY username")->fetch_all(MYSQLI_ASSOC);

/* Action → colour + icon */
function action_style($action) {
    return match(strtoupper($action ?? '')) {
        'CREATE','ADD','INSERT'   => ['#dcfce7','#16a34a','fa-plus-circle'],
        'UPDATE','EDIT','SAVE'    => ['#dbeafe','#2563eb','fa-pen-to-square'],
        'DELETE','REMOVE'         => ['#fee2e2','#dc2626','fa-trash'],
        'LOGIN','AUTH'            => ['#dcfce7','#16a34a','fa-right-to-bracket'],
        'LOGOUT'                  => ['#f1f5f9','#64748b','fa-right-from-bracket'],
        'RENEW','RENEWAL'         => ['#ede9fe','#7c3aed','fa-rotate-right'],
        'PLAN_CHANGE'             => ['#fef9c3','#92400e','fa-wifi'],
        'PASSWORD_CHANGE'         => ['#fef9c3','#92400e','fa-key'],
        'GRACE'                   => ['#ffedd5','#c2410c','fa-shield-halved'],
        'LOCATION'                => ['#cffafe','#0e7490','fa-map-pin'],
        'STATUS','SUSPEND','BLOCK'=> ['#fee2e2','#dc2626','fa-ban'],
        'ACTIVATE','ENABLE'       => ['#dcfce7','#16a34a','fa-circle-check'],
        'PAYMENT','INVOICE'       => ['#dcfce7','#16a34a','fa-money-bill'],
        'NOTE','NOTES'            => ['#f1f5f9','#64748b','fa-note-sticky'],
        default                    => ['#f1f5f9','#64748b','fa-clock'],
    };
}
?>
<style>
.al-bar{display:flex;align-items:flex-end;gap:8px;flex-wrap:wrap;margin-bottom:14px;}
.al-ff{display:flex;flex-direction:column;gap:4px;}
.al-ff label{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);}
.al-inp{padding:6px 10px;border-radius:8px;border:1.5px solid var(--border-color);background:var(--bg-input);color:var(--text-primary);font-size:12.5px;font-family:inherit;outline:none;transition:border-color .15s;}
.al-inp:focus{border-color:#3b82f6;box-shadow:0 0 0 3px rgba(59,130,246,.12);}
.al-btn{display:inline-flex;align-items:center;gap:5px;padding:7px 13px;border-radius:8px;font-size:12.5px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s;white-space:nowrap;}
.al-btn:hover{filter:brightness(.92);text-decoration:none;}
.alb-blue{background:#2563eb;color:#fff;}.alb-gray{background:var(--bg-card);color:var(--text-secondary);border:1.5px solid var(--border-color);}

.al-summary{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;}
.al-chip{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:20px;font-size:12px;font-weight:600;background:var(--bg-input);border:1px solid var(--border-color);color:var(--text-secondary);}

.al-tw{overflow-x:auto;border-radius:12px;border:1px solid var(--border-color);box-shadow:var(--shadow-sm);}
.al-t{width:100%;border-collapse:collapse;font-size:12.5px;}
.al-t th{padding:9px 13px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;}
.al-t td{padding:9px 13px;border-bottom:1px solid var(--border-color);vertical-align:top;}
.al-t tr:last-child td{border-bottom:none;}
.al-t tbody tr:hover td{background:rgba(37,99,235,.04);}

.al-action-badge{display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;}

.al-desc{font-size:12.5px;color:var(--text-primary);line-height:1.5;}
.al-diff{margin-top:6px;display:flex;flex-direction:column;gap:3px;}
.al-diff-row{display:flex;gap:6px;align-items:flex-start;font-size:11.5px;}
.al-diff-key{font-weight:700;color:var(--text-muted);min-width:90px;flex-shrink:0;}
.al-diff-old{color:#dc2626;background:#fff0f0;padding:1px 6px;border-radius:4px;font-family:monospace;font-size:11px;}
.al-diff-new{color:#16a34a;background:#f0fff4;padding:1px 6px;border-radius:4px;font-family:monospace;font-size:11px;}

.al-pg{display:flex;gap:4px;flex-wrap:wrap;padding:10px 0 2px;}
.al-pb{display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:30px;border-radius:7px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-primary);text-decoration:none;font-size:12px;transition:all .15s;}
.al-pb:hover{background:#2563eb;color:#fff;border-color:#2563eb;text-decoration:none;}
.al-pb.active{background:#2563eb;color:#fff;border-color:#2563eb;font-weight:700;}
.al-pb.disabled{opacity:.4;pointer-events:none;}

.al-empty{text-align:center;padding:50px;color:var(--text-muted);}
.al-empty i{font-size:36px;display:block;margin-bottom:10px;color:#cbd5e1;}

/* Data diff expand */
.al-raw{display:none;margin-top:5px;padding:7px 10px;background:var(--bg-input);border:1px solid var(--border-color);border-radius:7px;font-size:11px;font-family:monospace;color:var(--text-secondary);max-height:120px;overflow-y:auto;word-break:break-all;}
.al-toggle{font-size:10.5px;color:#3b82f6;cursor:pointer;user-select:none;margin-top:4px;display:inline-flex;align-items:center;gap:4px;}
.al-toggle:hover{text-decoration:underline;}
</style>

<!-- Header -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
    <div>
        <div style="font-size:15px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px;">
            <i class="fa fa-clock-rotate-left" style="color:#8b5cf6;"></i>
            Activity Log — <?= htmlspecialchars($username) ?>
        </div>
        <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">
            All admin actions on this customer account
        </div>
    </div>
    <div class="al-chip">
        <i class="fa fa-list" style="color:#8b5cf6;"></i>
        <?= number_format($total) ?> record<?= $total!=1?'s':'' ?>
    </div>
</div>

<!-- Filters -->
<form method="get" class="al-bar">
    <input type="hidden" name="user" value="<?= htmlspecialchars($username) ?>">
    <input type="hidden" name="tab"  value="activity">

    <div class="al-ff">
        <label>Action</label>
        <select name="act_action" class="al-inp" onchange="this.form.submit()">
            <option value="">All Actions</option>
            <?php foreach ($actions_list as $a): ?>
            <option value="<?= htmlspecialchars($a['action']) ?>" <?= $f_action===$a['action']?'selected':'' ?>>
                <?= htmlspecialchars($a['action']) ?>
            </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="al-ff">
        <label>Admin</label>
        <select name="act_admin" class="al-inp" onchange="this.form.submit()">
            <option value="">All Admins</option>
            <?php foreach ($admins_list as $a): ?>
            <option value="<?= htmlspecialchars($a['username']) ?>" <?= $f_admin===$a['username']?'selected':'' ?>>
                <?= htmlspecialchars($a['username']) ?>
            </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="al-ff">
        <label>From</label>
        <input type="date" name="act_from" value="<?= htmlspecialchars($f_from) ?>" class="al-inp" onchange="this.form.submit()">
    </div>

    <div class="al-ff">
        <label>To</label>
        <input type="date" name="act_to" value="<?= htmlspecialchars($f_to) ?>" class="al-inp" onchange="this.form.submit()">
    </div>

    <button type="submit" class="al-btn alb-blue"><i class="fa fa-filter"></i> Filter</button>

    <?php if ($f_action || $f_admin || $f_from || $f_to): ?>
    <a href="user_view.php?user=<?= urlencode($username) ?>&tab=activity" class="al-btn alb-gray">
        <i class="fa fa-xmark"></i> Clear
    </a>
    <?php endif; ?>
<?php echo csrf_field(); ?>
</form>

<!-- Table -->
<?php if (empty($logs)): ?>
<div class="al-empty">
    <i class="fa fa-clock-rotate-left"></i>
    <strong style="display:block;margin-bottom:5px;font-size:15px;color:var(--text-primary);">No activity logs found</strong>
    <p style="margin:0;font-size:13px;">No admin actions have been recorded for this customer yet.</p>
</div>
<?php else: ?>

<div class="al-tw">
<table class="al-t">
    <thead><tr>
        <th><i class="fa fa-calendar"></i> Date & Time</th>
        <th><i class="fa fa-user-shield"></i> Admin</th>
        <th><i class="fa fa-tag"></i> Action</th>
        <th><i class="fa fa-folder"></i> Module</th>
        <th><i class="fa fa-align-left"></i> Description / Changes</th>
        <th><i class="fa fa-globe"></i> IP</th>
    </tr></thead>
    <tbody>
    <?php foreach ($logs as $i => $log):
        [$bg, $col, $ico] = action_style($log['action']);

        /* Parse JSON diffs */
        $old_data = null; $new_data = null;
        if ($log['old_data']) $old_data = json_decode($log['old_data'], true);
        if ($log['new_data']) $new_data = json_decode($log['new_data'], true);

        /* Build diff rows */
        $diff_rows = [];
        if (is_array($new_data)) {
            foreach ($new_data as $k => $v) {
                if ($k === 'password' || $k === 'portal_password') continue; /* hide passwords */
                $old_val = is_array($old_data) ? ($old_data[$k] ?? null) : null;
                $new_val = $v;
                if ($old_val !== $new_val) {
                    $diff_rows[] = [$k, $old_val, $new_val];
                }
            }
        }
    ?>
    <tr>
        <!-- Date -->
        <td style="white-space:nowrap;">
            <div style="font-size:12.5px;font-weight:600;color:var(--text-primary);">
                <?= date('d M Y', strtotime($log['created_at'])) ?>
            </div>
            <div style="font-size:11px;color:var(--text-muted);">
                <?= date('H:i:s', strtotime($log['created_at'])) ?>
            </div>
        </td>

        <!-- Admin -->
        <td>
            <div style="font-weight:600;color:var(--text-primary);font-size:12.5px;">
                <i class="fa fa-user-shield" style="color:#94a3b8;font-size:10px;margin-right:3px;"></i>
                <?= htmlspecialchars($log['admin'] ?? '—') ?>
            </div>
        </td>

        <!-- Action badge -->
        <td>
            <span class="al-action-badge" style="background:<?= $bg ?>;color:<?= $col ?>;">
                <i class="fa <?= $ico ?>" style="font-size:9px;"></i>
                <?= htmlspecialchars($log['action'] ?? '—') ?>
            </span>
        </td>

        <!-- Module -->
        <td style="font-size:12px;color:var(--text-muted);">
            <?= htmlspecialchars($log['module'] ?? '—') ?>
        </td>

        <!-- Description + diff -->
        <td style="max-width:320px;">
            <?php if ($log['description']): ?>
            <div class="al-desc"><?= htmlspecialchars($log['description']) ?></div>
            <?php endif; ?>

            <?php if (!empty($diff_rows)): ?>
            <div class="al-diff">
                <?php foreach ($diff_rows as [$k, $old, $new]): ?>
                <div class="al-diff-row">
                    <span class="al-diff-key"><?= htmlspecialchars($k) ?></span>
                    <?php if ($old !== null): ?>
                    <span class="al-diff-old"><?= htmlspecialchars(is_array($old) ? json_encode($old) : $old) ?></span>
                    <i class="fa fa-arrow-right" style="font-size:9px;color:#94a3b8;flex-shrink:0;margin-top:2px;"></i>
                    <?php endif; ?>
                    <span class="al-diff-new"><?= htmlspecialchars(is_array($new) ? json_encode($new) : $new) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if (!$log['description'] && empty($diff_rows) && $log['new_data']): ?>
            <!-- Show raw JSON toggle if no parsed diff -->
            <span class="al-toggle" onclick="
                var el=document.getElementById('alraw<?= $i ?>');
                el.style.display=el.style.display==='none'?'block':'none';
                this.innerHTML=el.style.display==='none'?
                    '<i class=\'fa fa-eye\' style=\'font-size:9px;\'></i> Show data':
                    '<i class=\'fa fa-eye-slash\' style=\'font-size:9px;\'></i> Hide data';
            "><i class="fa fa-eye" style="font-size:9px;"></i> Show data</span>
            <div class="al-raw" id="alraw<?= $i ?>"><?= htmlspecialchars($log['new_data'] ?? '') ?></div>
            <?php elseif (!$log['description'] && empty($diff_rows)): ?>
            <span style="color:var(--text-muted);font-size:12px;">—</span>
            <?php endif; ?>
        </td>

        <!-- IP -->
        <td style="font-family:monospace;font-size:11.5px;color:var(--text-muted);white-space:nowrap;">
            <?= htmlspecialchars($log['ip_address'] ?? '—') ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<!-- Pagination -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;padding:10px 0;">
    <div style="font-size:12px;color:var(--text-muted);">
        Showing <?= $offset+1 ?>–<?= min($offset+$per_page,$total) ?> of <?= number_format($total) ?>
    </div>
    <div class="al-pg">
        <?php
        $base = 'user_view.php?user='.urlencode($username).'&tab=activity'
              . ($f_action ? '&act_action='.urlencode($f_action) : '')
              . ($f_admin  ? '&act_admin='.urlencode($f_admin)   : '')
              . ($f_from   ? '&act_from='.$f_from  : '')
              . ($f_to     ? '&act_to='.$f_to      : '')
              . '&act_page=';

        echo $page > 1
            ? '<a href="'.$base.($page-1).'" class="al-pb"><i class="fa fa-chevron-left" style="font-size:10px;"></i></a>'
            : '<span class="al-pb disabled"><i class="fa fa-chevron-left" style="font-size:10px;"></i></span>';

        $s = max(1,$page-2); $e = min($pages,$page+2);
        if ($s > 1) { echo '<a href="'.$base.'1" class="al-pb">1</a>'; if ($s>2) echo '<span class="al-pb disabled">…</span>'; }
        for ($i=$s;$i<=$e;$i++) echo '<a href="'.$base.$i.'" class="al-pb'.($i===$page?' active':'').'">'.$i.'</a>';
        if ($e < $pages) { if ($e<$pages-1) echo '<span class="al-pb disabled">…</span>'; echo '<a href="'.$base.$pages.'" class="al-pb">'.$pages.'</a>'; }

        echo $page < $pages
            ? '<a href="'.$base.($page+1).'" class="al-pb"><i class="fa fa-chevron-right" style="font-size:10px;"></i></a>'
            : '<span class="al-pb disabled"><i class="fa fa-chevron-right" style="font-size:10px;"></i></span>';
        ?>
    </div>
</div>

<?php endif; ?>
