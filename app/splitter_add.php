<?php
/* Legacy URL — adding a splitter now happens in the popup on splitters.php. */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireAdd('splitters');
header('Location: splitters.php');
exit;
