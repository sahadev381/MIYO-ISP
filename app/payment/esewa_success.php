<?php
/**
 * payment/esewa_success.php — legacy alias kept for old merchant-dashboard
 * callback URLs. All verification lives in esewa_verify.php; never credit a
 * wallet from a bare "success" hit.
 */
$_GET['status'] = 'success';
require __DIR__ . '/esewa_verify.php';
