<?php
/**
 * includes/customer_filter.php
 *
 * Single source of truth for the customer filter used by users.php (list +
 * counts) and bulk_update.php (resolving "everything matching the current
 * filter"). Duplicating this logic in two files would let the bulk action
 * silently target a different set of customers than the list shows.
 *
 * The WHERE fragment always assumes the joins
 *     FROM customers c
 *     LEFT JOIN plans p    ON c.plan_id   = p.id
 *     LEFT JOIN branches b ON c.branch_id = b.id
 * so p.name / b.name are available to the search.
 */

/**
 * Normalise filter input from either $_GET or $_POST.
 * Returns only the keys the filter understands.
 */
function customer_filter_params(array $src): array
{
    return [
        'q'             => trim((string)($src['q']             ?? '')),
        'filter_status' => (string)      ($src['filter_status'] ?? ''),
        'filter_online' => (string)      ($src['filter_online'] ?? ''),
        'filter_branch' => (int)         ($src['filter_branch'] ?? 0),
        'filter_plan'   => (int)         ($src['filter_plan']   ?? 0),
        'filter_type'   => (int)         ($src['filter_type']   ?? 0),
        'filter_expiry' => (string)      ($src['filter_expiry'] ?? ''),
    ];
}

/**
 * Build the WHERE clause for a normalised filter array.
 *
 * Status semantics (keep in sync with FreeRADIUS authorize_reply_query and
 * cron_block_expired.php):
 *   active   = status='active' AND expiry > today
 *   expired  = expiry <= CURDATE() (the expiry date is the first day of loss)
 *   inactive = status IN ('inactive','blocked','disabled','deactivated')
 * Expiry windows are strictly after today, because expiry == today is expired.
 */
function customer_filter_where(mysqli $conn, array $f, bool $has_ctype): string
{
    $conditions = ['(' . branchWhere('c') . ')'];

    if ($f['q'] !== '') {
        $qs = $conn->real_escape_string($f['q']);
        $conditions[] = "(
            c.username  LIKE '%$qs%' OR
            c.full_name LIKE '%$qs%' OR
            c.phone     LIKE '%$qs%' OR
            c.address   LIKE '%$qs%' OR
            c.user_code LIKE '%$qs%' OR
            p.name      LIKE '%$qs%' OR
            b.name      LIKE '%$qs%'
        )";
    }

    if ($f['filter_status'] === 'active') {
        $conditions[] = "(c.status = 'active' AND (c.expiry IS NULL OR c.expiry > CURDATE()))";
    } elseif ($f['filter_status'] === 'expired') {
        $conditions[] = "(c.expiry <= CURDATE() OR c.status = 'expired')";
    } elseif ($f['filter_status'] === 'inactive') {
        $conditions[] = "(c.status IN ('inactive','blocked','disabled','deactivated'))";
    }

    if ($f['filter_expiry'] === 'expiring7')
        $conditions[] = "c.expiry > CURDATE() AND c.expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)";
    if ($f['filter_expiry'] === 'expiring30')
        $conditions[] = "c.expiry > CURDATE() AND c.expiry <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)";

    if ($f['filter_online'] === 'online')
        $conditions[] = "c.username IN (SELECT DISTINCT username FROM radacct WHERE acctstoptime IS NULL)";
    if ($f['filter_online'] === 'offline')
        $conditions[] = "c.username NOT IN (SELECT DISTINCT username FROM radacct WHERE acctstoptime IS NULL)";

    if ($f['filter_branch'] > 0 && isSuperAdmin())
        $conditions[] = "c.branch_id = " . (int)$f['filter_branch'];

    if ($f['filter_plan'] > 0)
        $conditions[] = "c.plan_id = " . (int)$f['filter_plan'];

    if ($has_ctype && $f['filter_type'] > 0)
        $conditions[] = "c.customer_type_id = " . (int)$f['filter_type'];
    elseif ($has_ctype && $f['filter_type'] === -1)
        $conditions[] = "c.customer_type_id IS NULL";

    return 'WHERE ' . implode(' AND ', $conditions);
}
