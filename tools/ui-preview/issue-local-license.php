<?php
/* Local-verify scratch: issue a license key for the local test instance.
   Mirrors what a vendor would ship: license.key encrypted with the
   LICENSE_SECRET_KEY defined in db_credentials.php. */
/* check_license() (called from config.php at include time) only spares
   index.php / system_info.php / logout.php when no valid license exists —
   pretend to be one of them so this CLI can run before the license exists.
   Must be set BEFORE config.php is required. */
$_SERVER['PHP_SELF'] = '/isp-system/index.php';

require __DIR__ . '/../../app/config.php';
require_once __DIR__ . '/../../app/license/license.php';

$key = generate_license('2099-12-31', ['customer' => 'Local Verify', 'max_users' => 9999]);
file_put_contents(__DIR__ . '/../../app/license/license.key', $key);
echo "license.key written (" . strlen($key) . " bytes)\n";

/* sanity: decode back */
$check = decode_license_key($key, false);
echo $check ? 'verify: OK (expire ' . $check['expire'] . ")\n" : "verify: FAILED\n";
