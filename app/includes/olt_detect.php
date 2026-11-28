<?php
// Include config and DB connection first
include 'config.php';
include 'includes/auth.php';


function detectOnuPort($serial){

    $olt_ip = "100.126.255.11";   // your OLT IP
    $community = "smlp@ultranet";      // SNMP community

    $cmd = "snmpwalk -v2c -c $community $olt_ip 1.3.6.1.4.1.2011.5.100.1.1.1.1.10";

    $output = shell_exec($cmd);

    if(!$output) return null;

    foreach(explode("\n",$output) as $line){

        if(strpos($line,$serial) !== false){

            preg_match('/\.(\d+)\.(\d+)\.(\d+) =/', $line,$match);

            if($match){
                return [
                    "frame"=>$match[1],
                    "slot"=>$match[2],
                    "pon"=>$match[3]
                ];
            }
        }
    }

    return null;
}
