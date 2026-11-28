<?php
$p = __DIR__ . '/../../app/lang/ne.php';
$s = file_get_contents($p);
$add = "    'Sign In to Your Account' => 'आफ्नो खातामा साइन इन गर्नुहोस्',\n    'Your username' => 'तपाईंको प्रयोगकर्ता नाम',\n    'Your password' => 'तपाईंको पासवर्ड',\n";
$s = str_replace("];", $add . "];", $s);
file_put_contents($p, $s);
echo "ne.php updated\n";

$p2 = __DIR__ . '/../../app/customer/login.php';
$s2 = file_get_contents($p2);
$s2 = str_replace('<label class="lbl">Username</label>', '<label class="lbl"><?= __("Username") ?></label>', $s2);
$s2 = str_replace('<label class="lbl">Password</label>', '<label class="lbl"><?= __("Password") ?></label>', $s2);
file_put_contents($p2, $s2);
echo "login.php labels updated\n";