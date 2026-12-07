<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);

function purgeCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS native purge ' . $message . PHP_EOL;
}

foreach (['components' => 'wp_block', 'templates' => 'wp_template'] as $kind => $type) {
    register_rest_route('etch-api', '/' . $kind . '/(?P<id>\d+)', [
        'methods' => 'DELETE',
        'permission_callback' => static fn(): bool => current_user_can('edit_theme_options'),
        'callback' => static fn(WP_REST_Request $request): WP_REST_Response => new WP_REST_Response(['deleted' => (bool) wp_delete_post((int) $request['id'], true)]),
    ]);
    $id = wp_insert_post(['post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Purge fixture', 'post_name' => 'purge-fixture']);
    if ($kind === 'components') {
        update_post_meta($id, 'etch_component_html_key', 'PurgeFixture');
    } else {
        wp_set_object_terms($id, get_stylesheet(), 'wp_theme');
    }
    $ability = wp_get_ability('etchwp-mcp/manage-library');
    $args = ['kind' => $kind, 'id' => $id, 'action' => 'purge', 'acknowledge_global_effect' => true, 'acknowledge_permanent_deletion' => true, 'expected_revision' => \EtchWpMcp\LibraryAbilities::revision($kind, $id)];
    purgeCheck(is_wp_error($ability->execute($args)) && get_post_status($id) === 'publish', "$kind active record protected");
    $active = array_replace($args, ['action' => 'delete']);
    purgeCheck(is_wp_error($ability->execute(array_replace($active, ['acknowledge_permanent_deletion' => false]))) && get_post_status($id) === 'publish', "$kind delete requires acknowledgement");
    $preview = $ability->execute($active + ['dry_run' => true]);
    purgeCheck(!is_wp_error($preview) && !$preview['changed'] && get_post_status($id) === 'publish', "$kind delete preview preserves record");
    $deleted = $ability->execute($active);
    purgeCheck(!is_wp_error($deleted) && !get_post($id) && isset($deleted['snapshot_id']), "$kind active deletion is permanent");
    $id = wp_insert_post(['post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Legacy purge fixture', 'post_name' => 'legacy-purge-fixture']);
    if ($kind === 'components') {
        update_post_meta($id, 'etch_component_html_key', 'LegacyPurgeFixture');
    } else {
        wp_set_object_terms($id, get_stylesheet(), 'wp_theme');
    }
    $args['id'] = $id;
    wp_trash_post($id);
    $args['expected_revision'] = \EtchWpMcp\LibraryAbilities::revision($kind, $id);
    purgeCheck(is_wp_error($ability->execute(array_replace($args, ['acknowledge_permanent_deletion' => false]))), "$kind explicit acknowledgement required");
    purgeCheck(is_wp_error($ability->execute(array_replace($args, ['expected_revision' => str_repeat('0', 64)]))), "$kind stale revision rejected");
    $preview = $ability->execute($args + ['dry_run' => true]);
    purgeCheck(!is_wp_error($preview) && !$preview['changed'] && get_post_status($id) === 'trash', "$kind dry run preserves record");
    $result = $ability->execute($args);
    purgeCheck(!is_wp_error($result) && !get_post($id) && isset($result['snapshot_id']), "$kind permanent deletion verified");
}

$id = wp_insert_post(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => 'Purge navigation fixture']);
wp_trash_post($id);
$inspect = wp_get_ability('etchwp-mcp/inspect-navigation');
$state = $inspect->execute(['id' => $id]);
purgeCheck(!is_wp_error($state), 'trashed navigation inspection');
$args = ['id' => $id, 'action' => 'purge', 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true];
$ability = wp_get_ability('etchwp-mcp/manage-navigation');
purgeCheck(is_wp_error($ability->execute($args)), 'navigation acknowledgement required');
$args['acknowledge_permanent_deletion'] = true;
$preview = $ability->execute($args + ['dry_run' => true]);
purgeCheck(!is_wp_error($preview) && !$preview['changed'] && get_post_status($id) === 'trash', 'navigation dry run preserves record');
$list = $inspect->execute(['status' => 'trash', 'search' => 'Purge navigation fixture']);
purgeCheck(!is_wp_error($list) && in_array($id, array_column($list['items'], 'id'), true), 'navigation trash discovery');
$consumer = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Purge reference fixture', 'post_content' => '<!-- wp:navigation {"ref":' . $id . '} /-->']);
wp_trash_post($consumer);
purgeCheck(is_wp_error($ability->execute($args)) && get_post_status($id) === 'trash', 'trashed navigation consumer protected');
wp_delete_post($consumer, true);
$result = $ability->execute($args);
purgeCheck(!is_wp_error($result) && !get_post($id) && isset($result['snapshot_id']), 'navigation permanent deletion verified');

$id = wp_insert_post(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => 'Active navigation deletion fixture']);
$state = $inspect->execute(['id' => $id]);
$args = ['id' => $id, 'action' => 'delete', 'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true];
purgeCheck(is_wp_error($ability->execute($args)), 'active navigation requires acknowledgement');
purgeCheck(is_wp_error($ability->execute(array_replace($args, ['action' => 'trash']))), 'new navigation trash is refused');
$preview = $ability->execute($args + ['dry_run' => true]);
purgeCheck(!is_wp_error($preview) && !$preview['changed'] && get_post_status($id) === 'publish', 'active navigation preview preserves record');
$args['acknowledge_permanent_deletion'] = true;
purgeCheck(is_wp_error($ability->execute(array_replace($args, ['expected_revision' => str_repeat('0', 64)]))), 'active navigation stale revision rejected');
$result = $ability->execute($args);
purgeCheck(!is_wp_error($result) && !get_post($id) && isset($result['snapshot_id']), 'active navigation permanently deleted');
