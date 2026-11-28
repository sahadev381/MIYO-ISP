<?php
require('config.php');
require_once __DIR__ . '/includes/auth.php';

/* Was unauthenticated: anyone could kick a customer's PPPoE session. */
requireAction('disconnect');

require('api/routeros_api.class.php');

$API = new RouterosAPI();
$API->debug = false;

$username = $_GET['username'];

if ($API->connect('127.0.0.1', 'api_user', 'api_user')) {

$API->write('/ppp/active/print', false);
$API->write('?name='.$username);
$active = $API->read();

if(!empty($active)){

$API->write('/ppp/active/remove', false);
$API->write('=.id='.$active[0]['.id']);
$API->read();

}

$API->disconnect();
}

header("Location: fup_status.php");
?>
