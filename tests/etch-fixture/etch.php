<?php

/**
 * Plugin Name: Etch
 * Version: 1.9.2
 * Description: Independent test double for documented Etch REST contracts; not proprietary Etch code.
 */

add_action('rest_api_init', static function (): void {
    register_rest_route('etch-api', '/post/(?P<post_id>\d+)', [
        'methods' => 'GET',
        'permission_callback' => static fn(): bool => current_user_can('edit_posts'),
        'callback' => static function (WP_REST_Request $request): array {
            return [
                'blocks' => parse_blocks(get_post((int) $request['post_id'])->post_content),
                'metadata' => ['secret' => 'fixture-secret'],
            ];
        },
    ]);

    register_rest_route('etch-api', '/post/(?P<post_id>\d+)/blocks', [
        'methods' => 'POST',
        'permission_callback' => static fn(): bool => current_user_can('edit_posts') && current_user_can('manage_options'),
        'callback' => static function (WP_REST_Request $request): array|WP_Error {
            $blocks = $request->get_json_params();
            if (!is_array($blocks) || !array_is_list($blocks)) {
                return new WP_Error('invalid_blocks', 'Expected an array.', ['status' => 400]);
            }
            $id = wp_update_post(wp_slash(['ID' => (int) $request['post_id'], 'post_content' => serialize_blocks($blocks)]), true);
            if (is_wp_error($id)) {
                return $id;
            }
            update_option('etch_fixture_save_count', (int) get_option('etch_fixture_save_count', 0) + 1);
            return ['message' => 'Saved', 'post_id' => $id];
        },
    ]);

    foreach (['styles' => 'etch_styles', 'stylesheets' => 'etch_global_stylesheets'] as $route => $option) {
        register_rest_route('etch-api', '/' . $route, [
            ['methods' => 'GET', 'permission_callback' => static fn(): bool => current_user_can('edit_posts'),
                'callback' => static fn(): object => (object) get_option($option, $route === 'styles' ? [
                    'style-one' => ['secret' => 'fixture-secret'], 'style-two' => [],
                ] : ['default' => ['name' => 'Main', 'css' => '', 'type' => 'default']])],
            ['methods' => 'PUT', 'permission_callback' => static fn(): bool => current_user_can('edit_posts') && current_user_can('manage_options'),
                'callback' => static function (WP_REST_Request $request) use ($option): array|WP_Error {
                    $state = json_decode($request->get_body(), true);
                    if (!is_array($state)) {
                        return new WP_Error('invalid_styles', 'Expected a collection.', ['status' => 400]);
                    }
                    update_option($option, $state);
                    update_option('etch_fixture_style_saves', (int) get_option('etch_fixture_style_saves', 0) + 1);
                    return ['message' => 'Saved'];
                }],
        ]);
    }
});
