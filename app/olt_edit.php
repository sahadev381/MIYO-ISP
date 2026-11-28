<?php
/* Legacy URL — editing an OLT now happens in the popup on olt.php. */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireEdit('olt');

$id = (int)($_GET['id'] ?? $_GET['edit'] ?? 0);
header('Location: olt.php' . ($id > 0 ? '?edit=' . $id : ''));
exit;
