<?php
/*
 * radius_post_auth.php — optional FreeRADIUS post-auth hook.
 *
 * NOTE: this script is currently NOT wired into /etc/freeradius/3.0/. The
 * authoritative auto-lock path is includes/mac_lock.php, driven by
 * cron_mac_lock.php (every minute) and auto_mac_lock.php (page polling).
 * This file is kept consistent with that engine so it can be enabled later
 * without reintroducing the "unlock never re-arms" bug.
 *
 * Legacy behaviour ("only save a MAC when customers.mac_address is empty")
 * is preserved, but it now:
 *   - uses prepared statements / normalised MACs via the shared helper,
 *   - refuses to write while a re-arm is pending. After an admin clicks
 *     "Unlock MAC" the account is waiting for the FIRST session whose
 *     radacctid is newer than the unlock marker; writing the MAC here from an
 *     Access-Accept would bypass that and re-lock to the old device.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/mac_lock.php';

if (php_sapi_name() === 'cli') {
    $username = trim((string)($argv[1] ?? ''));
    $mac      = trim((string)($argv[2] ?? ''));
} else {
    $username = trim((string)($_POST['username'] ?? $_GET['username'] ?? ''));
    $mac      = trim((string)($_POST['mac']      ?? $_GET['mac']      ?? ''));
}

if ($username === '' || $mac === '') exit(0);

$norm = mac_lock_normalize($mac);
if ($norm === null) exit(0);

if (!mac_lock_enabled($conn)) exit(0);

$state = mac_lock_state($conn, $username);
if (!$state['found'] || !$state['armed']) exit(0);   // unknown customer / deliberate opt-out
if ($state['radcheck'] !== null) exit(0);            // already enforced — never overwrite
if ($state['rearm_id'] > 0) exit(0);                 // waiting for a genuinely new session
if ($state['stored'] !== null) exit(0);              // legacy rule: only fill an empty value

mac_lock_apply($conn, $username, $norm);

exit(0);
