<?php
/*
 * clicktocall.php — agent clicks a customer's number, Asterisk rings the
 * agent's SIP extension and then bridges to the customer.
 *
 * This used to log in to AMI with credentials hard-coded in the file
 * ("admin" / "Enter@123") on a hard-coded host:port with a hard-coded
 * dialplan context — the ami_* rows saved in Settings -> System
 * Configuration were never read. Now everything comes from the settings
 * loaded by config.php, with the same defaults the old file assumed.
 *
 * customer_number and agent_ext are filtered to SIP dial-string characters
 * before being written into the AMI packet: a raw \r\n inside them used to
 * be a command-injection path into the AMI socket.
 */
require '../config.php';
require '../includes/auth.php';

$customer_number = $_POST['customer_number'] ?? '';

$agent_ext = $_SESSION['sip_ext'] ?? '';
$enabled = $_SESSION['call_center_enabled'] ?? 0;

if(!$enabled){
    die("Call center not enabled");
}

if(!$agent_ext){
    die("No SIP extension assigned");
}

if(!$customer_number){
    die("Missing customer number");
}

/* Only dial-string characters survive; anything else (including CR/LF,
   which would forge extra AMI actions) is stripped. */
$customer_number = preg_replace('/[^0-9+*#]/', '', $customer_number);
$agent_ext       = preg_replace('/[^0-9+*#]/', '', $agent_ext);
if ($customer_number === '' || $agent_ext === '') die("Invalid number or extension");

$cfg    = $GLOBALS['__ISP_SETTINGS'] ?? [];
$host   = trim($cfg['ami_host']   ?? '') ?: '127.0.0.1';
$port   = (int)($cfg['ami_port']  ?? '') ?: 5038;
$user   = trim($cfg['ami_user']   ?? '') ?: 'admin';
$secret = trim($cfg['ami_secret'] ?? '');
$ctx    = trim($cfg['ami_context'] ?? '') ?: 'from-internal';

if ($secret === '') die("AMI not configured (Settings → System Configuration)");

/* AMI CONNECTION */
$fp = fsockopen($host, $port, $errno, $errstr, 5);
if(!$fp) die("AMI error: $errstr ($errno)");

fwrite($fp, "Action: Login\r\n");
fwrite($fp, "Username: {$user}\r\n");
fwrite($fp, "Secret: {$secret}\r\n\r\n");

/* the agent's own SIP extension rings first, then Asterisk dials the customer */
fwrite($fp, "Action: Originate\r\n");
fwrite($fp, "Channel: SIP/{$agent_ext}\r\n");
fwrite($fp, "Exten: {$customer_number}\r\n");
fwrite($fp, "Context: {$ctx}\r\n");
fwrite($fp, "Priority: 1\r\n\r\n");
fwrite($fp, "Async: true\r\n");
fwrite($fp, "ActionID: CALL123\r\n\r\n");

$response = '';
while(!feof($fp)){
    $response .= fgets($fp, 1024);
    if(strpos($response, "Message:") !== false) break;
}

fwrite($fp, "Action: Logoff\r\n\r\n");
fclose($fp);

echo $response;
?>
