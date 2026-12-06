<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

define('WP_HTTP_BLOCK_EXTERNAL', true);
$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
$result = wp_get_ability('etchwp-mcp/manage-media')->execute(['action' => 'import', 'url' => 'https://1.1.1.1/favicon.ico', 'dry_run' => true]);
if (!is_wp_error($result) || !str_contains($result->get_error_message(), 'WordPress external-request policy')) {
    throw new RuntimeException('Native WordPress external-request restrictions must precede pinned public image imports.');
}
echo 'PASS media network WordPress external-request policy blocks public destinations before transfer', PHP_EOL;
