<?php
// Legacy endpoint — editing now happens in the popup modal on branches.php.
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireEdit('branches');

$id = (int)($_GET['id'] ?? $_GET['edit'] ?? 0);
if ($id > 0) {
    header('Location: branches.php?edit=' . $id);
} else {
    header('Location: branches.php');
}
exit;
