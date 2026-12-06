<?php

/**
 * Plugin Name: Independent MCP abilities fixture
 * Description: Test-only third-party registration; never distributed in the bridge ZIP.
 * Version: 1.0.0
 */

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

add_action('wp_abilities_api_categories_init', static function (): void {
    wp_register_ability_category('third-party', ['label' => 'Third party', 'description' => 'Independent test abilities']);
});
add_action('wp_abilities_api_init', static function (): void {
    $base = ['category' => 'third-party', 'label' => 'Fixture ability', 'description' => 'Independent MCP fixture',
        'permission_callback' => static fn(): bool => current_user_can('read'),
        'execute_callback' => static fn(): array => ['value' => 'fixture-read', 'user' => get_current_user_id()],
        'meta' => ['public' => false, 'mcp' => ['public' => true]]];
    wp_register_ability('third-party/read', $base);
    wp_register_ability('third-party/write', array_replace($base, [
        'input_schema' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer'], 'confirm' => ['type' => 'boolean']], 'required' => ['value', 'confirm'], 'additionalProperties' => false],
        'permission_callback' => static fn(array $input): bool => current_user_can('manage_options') && $input['confirm'] === true,
        'execute_callback' => static function (array $input): array {
            update_option('third_party_fixture_value', $input['value']);
            return ['value' => (int) get_option('third_party_fixture_value')];
        },
        // Test the adapter's inherited meta.public exposure rule, without mcp.public.
        'meta' => ['public' => true, 'annotations' => ['readonly' => false]],
    ]));
    foreach (
        [
        'private' => ['public' => false],
        'explicit-private' => ['public' => true, 'mcp' => ['public' => false]],
        'malformed' => ['public' => true, 'mcp' => 'invalid'],
        ] as $name => $meta
    ) {
        wp_register_ability('third-party/' . $name, array_replace($base, ['meta' => $meta]));
    }
    wp_register_ability('third-party/resource', array_replace($base, [
        'meta' => ['mcp' => ['public' => true, 'type' => 'resource', 'uri' => 'fixture://site/info']],
        'execute_callback' => static fn(): string => 'Fixture resource',
    ]));
    wp_register_ability('third-party/prompt', array_replace($base, [
        'meta' => ['mcp' => ['public' => true, 'type' => 'prompt']],
        'execute_callback' => static fn(): array => ['messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Fixture prompt']]]],
    ]));
    foreach (['resource', 'prompt'] as $type) {
        wp_register_ability('third-party/private-' . $type, array_replace($base, [
            'meta' => ['public' => true, 'mcp' => ['public' => false, 'type' => $type, 'uri' => 'fixture://private/' . $type]],
        ]));
    }
    if (get_option('third_party_fixture_future')) {
        wp_register_ability('third-party/future', $base);
    }
});
// Prove custom native factory configuration survives the bridge's transport substitution.
add_filter('mcp_adapter_default_server_config', static function (array $config): array {
    $config['server_name'] = 'Fixture native MCP service';
    $config['tools'][] = 'third-party/read';
    return $config;
});

add_filter('mcp_adapter_default_transport_permission_user_capability', static fn(string $capability): string =>
    get_option('third_party_fixture_restrict_transport') ? 'manage_options' : $capability);

add_action('mcp_adapter_init', static function ($adapter): void {
    $adapter->create_server(
        'third-party-service',
        'third-party-mcp/v1',
        'mcp',
        'Other MCP service',
        'Independent service',
        '1',
        [\WP\MCP\Transport\HttpTransport::class],
        null,
        null,
        ['third-party/read']
    );
});
add_action('rest_api_init', static function (): void {
    register_rest_route('third-party/v1', '/private', ['methods' => 'GET',
        'permission_callback' => static fn(): bool => current_user_can('read'),
        'callback' => static fn(): array => ['user' => get_current_user_id()]]);
});
