<?php
/* Legacy URL — adding an OLT now happens in the popup on olt.php. */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireAdd('olt');
header('Location: olt.php');
exit;
