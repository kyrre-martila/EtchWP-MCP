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
function nativePreview(string $route, array $params = []): WP_REST_Response
{
    $request = new WP_REST_Request('GET', $route);
    $request->set_query_params($params);
    return rest_do_request($request);
}

$preview = wp_get_ability('etchwp-mcp/inspect-dynamic');
$manage = wp_get_ability('etchwp-mcp/manage-dynamic');
$postType = 'mcp_preview_team';
register_post_type($postType, ['public' => true, 'show_in_rest' => false]);
$public = wp_insert_post(['post_type' => $postType, 'post_status' => 'publish', 'post_title' => 'Main preview public']);
$private = wp_insert_post(['post_type' => $postType, 'post_status' => 'private', 'post_title' => 'Main preview private']);
update_post_meta($public, '_mcp_preview_note', 'synthetic preview marker');
$args = ['post_type' => $postType, 'posts_per_page' => 20];
$slug = 'archive-' . $postType;
$state = $preview->execute(['mode' => 'presets']);
$loop = $manage->execute([
    'expected_revision' => $state['revision'], 'acknowledge_global_effect' => true,
    'operations' => [['op' => 'create', 'id' => 'mcp-preview-test', 'fields' => [
        'name' => 'Parity preview', 'key' => 'mcpPreviewTest',
        'config' => ['type' => 'wp-query', 'args' => $args],
    ]]],
]);
settingsCheck(!is_wp_error($loop), 'Native preset is saved before preview');
$ids = ['administrator' => 1, 'anonymous' => 0];
foreach (['editor', 'author', 'contributor', 'subscriber', 'custom'] as $role) {
    $ids[$role] = wp_insert_user(['user_login' => 'mcp-preview-' . $role, 'user_pass' => wp_generate_password(), 'role' => $role === 'custom' ? 'subscriber' : $role]);
    settingsCheck(is_int($ids[$role]), 'Created ' . $role . ' fixture');
}
(new WP_User($ids['custom']))->add_cap('edit_posts');
(new WP_User($ids['custom']))->add_cap('manage_options');
foreach ($ids as $role => $id) {
    wp_set_current_user($id);
    $cases = [
        ['main-preview', '/etch-api/queries/main-query-preview', ['slug' => $slug, 'query_args' => $args], 'document'],
        ['catalogue', '/etch-api/post-types', [], 'post_types'],
        ['preview', '/etch-api/queries/wp-query', ['id' => 'mcp-preview-test', 'query_args' => $args + ['post_status' => 'private']], 'document'],
        ['preview', '/etch-api/queries/wp-query', ['id' => 'mcp-preview-test'], 'document'],
    ];
    foreach ($cases as [$mode, $route, $input, $key]) {
        $params = $mode === 'catalogue' ? [] : ['query_args' => wp_json_encode($input['query_args'] ?? $args)];
        if ($mode === 'main-preview') {
            $params['slug'] = $slug;
        }
        $native = nativePreview($route, $params);
        $actual = $preview->execute(['mode' => $mode] + $input);
        settingsCheck($native->is_error() === is_wp_error($actual), "$role permission matches $route");
        if (!$native->is_error()) {
            settingsCheck(wp_json_encode($actual[$key]) === wp_json_encode($native->get_data()), "$role response matches $route");
        }
    }
    $nativeWrite = new WP_REST_Request('PUT', '/etch-api/loops');
    $nativeWrite->set_header('Content-Type', 'application/json');
    $nativeWrite->set_body(wp_json_encode(get_option('etch_loops')));
    // Test the actual registered permission callback without writing the shared collection.
    foreach (rest_get_server()->get_routes()['/etch-api/loops'] as $handler) {
        if (isset($handler['methods']['PUT'])) {
            $allowed = ($handler['permission_callback'])($nativeWrite);
            settingsCheck($allowed === \EtchWpMcp\DynamicAbilities::canWrite(), "$role native loop write permission matches");
        }
    }
}
wp_set_current_user(1);
$main = $preview->execute(['mode' => 'main-preview', 'slug' => $slug, 'query_args' => $args]);
settingsCheck(in_array($public, array_column($main['document']['data'], 'id'), true), 'Archive preview includes the synthetic published post');
$stale = $preview->execute(['mode' => 'main-preview', 'slug' => $slug, 'query_args' => $args, 'expected_revision' => str_repeat('0', 64)]);
settingsCheck(is_wp_error($stale) && $stale->get_error_data()['status'] === 409, 'Stale preview fingerprint reports a conflict');
wp_delete_post($public, true);
wp_delete_post($private, true);
