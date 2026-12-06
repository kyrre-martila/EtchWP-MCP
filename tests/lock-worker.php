<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
\EtchWpMcp\MutationGuard::run('concurrent-worker', static function (): array {
    file_put_contents('/tmp/etchwp-lock-ready', 'ready');
    usleep(3000000);
    \EtchWpMcp\MutationGuard::check();
    return [];
});
