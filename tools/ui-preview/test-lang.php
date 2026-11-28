<?php
require __DIR__ . '/../../app/includes/lang.php';
$_GET['lang'] = 'ne';
echo __('Sign In to Your Account') . "\n";
echo __('Username') . "\n";
echo __('Password') . "\n";
echo "locale: " . lang_locale() . "\n";