/* verify_fixture_helper.js — shared remote fixture plumbing for legacy verifiers.
 *
 * Several older verifiers assumed a fixture superadmin had been created by
 * hand with deploy/*_fixture_body.php. This module gives them the same
 * self-contained create / probe / cleanup pattern used by the newer suites.
 *
 *   const { remotePhp, state, baseline, cleanupOnExit } = require('./verify_fixture_helper');
 */
const { execFileSync } = require('child_process');
const path = require('path');

const RDIR = '/var/www/html/isp-system';
const HOST = 'ultranet@127.0.0.1';
const KEY  = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');

function remotePhp(code) {
  const php = 'require "' + RDIR + '/config.php"; ' + code;
  const b64 = Buffer.from(php).toString('base64');
  const cmd = "cd " + RDIR + " && echo 'Enter!@#$' | sudo -S php -r "
            + '\'eval(base64_decode("' + b64 + '"));\' 2>/dev/null';
  return execFileSync('ssh', [
    '-i', KEY, '-o', 'StrictHostKeyChecking=no', '-o', 'ConnectTimeout=25', HOST, cmd
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 8 * 1024 * 1024 });
}

function state(tables) {
  const list = JSON.stringify(tables);
  return JSON.parse(remotePhp(`
$o=[];
foreach (json_decode('${list}', true) as $t) {
  $o[$t]=(int)$conn->query("SELECT COUNT(*) c FROM \`$t\`")->fetch_assoc()['c'];
}
echo json_encode($o),PHP_EOL;
`).trim().split('\n').filter(Boolean).pop());
}

/* Register a purge function to run on every exit path (success, FAIL, FATAL). */
function cleanupOnExit(purge) {
  process.on('exit', () => { try { purge(); } catch (e) {} });
}

module.exports = { remotePhp, state, cleanupOnExit };
