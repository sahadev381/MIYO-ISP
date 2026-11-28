<?php
/* branch_add.php — legacy URL.
 *
 * Adding a branch now happens in a popup on branches.php, so this page only
 * forwards there (keeps old bookmarks and any stray link working).
 */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireAdd('branches');

header('Location: branches.php');
exit;
