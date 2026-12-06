<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user(1);
// This script is copied only into the test runner's disposable WordPress container.
deactivate_plugins('etch-fixture/etch.php');
foreach (['etch/etch.php', 'automatic-css/automatic-css.php'] as $plugin) {
    $error = activate_plugin($plugin);
    if (is_wp_error($error)) {
        throw new RuntimeException($error->get_error_message());
    }
}
echo "Activated supplied licensed plugins on disposable WordPress\n";
