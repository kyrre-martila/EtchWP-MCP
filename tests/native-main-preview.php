<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function settingsCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "PASS native settings $message\n";
}
$preview = wp_get_ability('etchwp-mcp/inspect-dynamic');
$public = wp_insert_post(['post_type' => 'sport_team', 'post_status' => 'publish', 'post_title' => 'Main preview public']);
$private = wp_insert_post(['post_type' => 'sport_team', 'post_status' => 'private', 'post_title' => 'Main preview private']);
$password = wp_insert_post(['post_type' => 'sport_team', 'post_status' => 'publish', 'post_password' => 'fixture-password', 'post_title' => 'Main preview password']);
update_post_meta($public, '_secret_preview', 'private-metadata-marker');
$result = $preview->execute(['mode' => 'main-preview', 'slug' => 'archive-sport_team', 'query_args' => ['posts_per_page' => 20]]);
settingsCheck(!is_wp_error($result) && in_array($public, array_column($result['document']['items'], 'id'), true), 'Native archive slug preview returns public sports content');
$ids = array_column($result['document']['items'], 'id');
settingsCheck(!in_array($private, $ids, true) && !in_array($password, $ids, true) && !str_contains(wp_json_encode($result), 'private-metadata-marker'), 'Native main preview protects private/password content and raw metadata');
settingsCheck(is_wp_error($preview->execute(['mode' => 'main-preview', 'slug' => 'archive-sport_team', 'query_args' => ['post_status' => 'private']])), 'Main preview rejects visibility overrides');
settingsCheck(is_wp_error($preview->execute(['mode' => 'main-preview', 'slug' => 'archive-sport_team', 'query_args' => ['posts_per_page' => 100]])), 'Main preview enforces bounded pagination');
settingsCheck(is_wp_error($preview->execute(['mode' => 'main-preview', 'slug' => 'archive-wp_block'])), 'Main preview rejects private content-type contexts');
wp_set_current_user(0);
settingsCheck(is_wp_error($preview->execute(['mode' => 'main-preview', 'slug' => 'home'])), 'Anonymous native previews are denied');
