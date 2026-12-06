<?php

// phpcs:disable PSR1.Files.SideEffects

/** Installed only by the opt-in disposable licensed test phase, never in the ZIP. */

add_filter('pre_http_request', static function ($preempt, $args, $url) {
    return in_array(wp_parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true) ? $preempt :
        new WP_Error('disposable_test_network', 'External plugin service requests are disabled in disposable licensed tests.');
}, 10, 3);
