<?php
/**
 * migrate_role_base.php — add admin_roles.base_role.
 *
 * A role template now carries the *system role* (superadmin/manager/support) as
 * well as the permission set, so applying a template can set both in one step.
 *
 * Idempotent: safe to run repeatedly. Existing templates are backfilled from the
 * strongest role among the admins already using them, defaulting to 'support'.
 *
 *   php migrate_role_base.php            # apply
 *   php migrate_role_base.php --dry-run  # report only
 */
require __DIR__ . '/../config.php';

$dry = in_array('--dry-run', $argv ?? [], true);

$has = $conn->query("SHOW COLUMNS FROM admin_roles LIKE 'base_role'")->num_rows > 0;

if ($has) {
    echo "base_role already present — nothing to do.\n";
} else {
    if ($dry) {
        echo "[dry-run] would add admin_roles.base_role VARCHAR(20) NOT NULL DEFAULT 'support'\n";
    } else {
        $ok = $conn->query("ALTER TABLE admin_roles ADD COLUMN base_role VARCHAR(20) NOT NULL DEFAULT 'support' AFTER icon");
        if (!$ok) {
            fwrite(STDERR, "ALTER failed: " . $conn->error . "\n");
            exit(1);
        }
        echo "added admin_roles.base_role\n";
    }
}

/* Backfill: give each template the strongest role among its current admins.
   On a dry run the column may not exist yet — treat the current value as the
   ALTER's default so the report is still accurate. */
$rank = ['support' => 1, 'manager' => 2, 'superadmin' => 3];

$br_col = $has ? 'ar.base_role' : "'support'";

$rows = $conn->query("
    SELECT ar.id, ar.name, ar.is_system, {$br_col} AS base_role,
           GROUP_CONCAT(DISTINCT a.role) AS used_roles,
           COUNT(a.id) AS used_by
      FROM admin_roles ar
      LEFT JOIN admins a ON a.role_id = ar.id
     GROUP BY ar.id, ar.name, ar.is_system, base_role
     ORDER BY ar.id
");
if (!$rows) {
    fwrite(STDERR, "backfill query failed: " . $conn->error . "\n");
    exit(1);
}

/* Seeded templates carry no admins yet, so fall back to their name. */
function guess_role_from_name(string $name): string
{
    $n = strtolower($name);
    if (str_contains($n, 'super'))                                   return 'superadmin';
    if (str_contains($n, 'manager') || str_contains($n, 'engineer')) return 'manager';
    return 'support';
}

$changed = 0;
while ($r = $rows->fetch_assoc()) {
    $best = 'support';
    foreach (explode(',', (string)$r['used_roles']) as $used) {
        $used = trim($used);
        if ($used !== '' && ($rank[$used] ?? 0) > ($rank[$best] ?? 0)) $best = $used;
    }
    /* No admin uses this template yet → seed the system ones by name */
    if ((int)$r['used_by'] === 0 && (int)$r['is_system'] === 1) {
        $best = guess_role_from_name($r['name']);
    }
    if ($r['base_role'] === $best) {
        printf("  id=%-3s %-24s base_role=%-10s (unchanged, used by %s)\n", $r['id'], $r['name'], $r['base_role'], $r['used_by']);
        continue;
    }
    if ($dry) {
        printf("  [dry-run] id=%-3s %-24s %s -> %s\n", $r['id'], $r['name'], $r['base_role'], $best);
    } else {
        $stmt = $conn->prepare("UPDATE admin_roles SET base_role=? WHERE id=?");
        $stmt->bind_param('si', $best, $r['id']);
        $stmt->execute();
        printf("  id=%-3s %-24s %s -> %s\n", $r['id'], $r['name'], $r['base_role'], $best);
    }
    $changed++;
}

echo ($dry ? "[dry-run] " : "") . "templates updated: $changed\n";
