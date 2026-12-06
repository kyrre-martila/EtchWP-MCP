<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTPS'] = 'on';
require '/var/www/html/wp-load.php';
$base = $argv[1];
update_option('home', $base);
update_option('siteurl', $base);
$password = wp_generate_password(32);
$user = get_user_by('login', 'fixture-author');
wp_set_password($password, $user->ID);
echo wp_json_encode(['base' => $base, 'login' => $user->user_login, 'password' => $password]);
