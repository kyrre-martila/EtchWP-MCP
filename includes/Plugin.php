<?php

declare(strict_types=1);

namespace EtchWpMcp;

use WP\MCP\Transport\HttpTransport;

final class Plugin
{
    public static function boot(): void
    {
        add_action('automaticcss_settings_after_save', [StyleOwnership::class, 'invalidate']);
        add_action('automaticcss_after_generate_framework_css', [StyleOwnership::class, 'invalidate']);
        add_action('admin_notices', [self::class, 'notices']);
        add_action('network_admin_notices', [self::class, 'notices']);
        add_action('wp_abilities_api_categories_init', [self::class, 'category']);
        add_action('wp_abilities_api_init', [self::class, 'abilities']);
        add_filter('mcp_adapter_default_server_config', [self::class, 'transport'], PHP_INT_MAX);
    }

    public static function notices(): void
    {
        if (!current_user_can('activate_plugins') && !current_user_can('manage_network_plugins')) {
            return;
        }

        foreach (Dependencies::issues() as $issue) {
            echo '<div class="notice notice-warning"><p>' . esc_html('Etch WP MCP: ' . $issue) . '</p></div>';
        }
    }

    public static function category(): void
    {
        if (!Dependencies::mcpIssues()) {
            wp_register_ability_category('etchwp-mcp', [
                'label' => 'Etch WP MCP',
                'description' => __('Read site and Etch authoring data.', 'etchwp-mcp'),
            ]);
        }
    }

    public static function abilities(): void
    {
        if (!Dependencies::issues()) {
            ReadAbilities::register();
            PageAbilities::register();
            StyleAbilities::register();
            LibraryAbilities::register();
            DynamicAbilities::register();
            AcssAbilities::register();
            CmsAbilities::register();
            SettingsAbilities::register();
            PublicFields::register();
        }
        if (!Dependencies::mcpIssues()) {
            ContentAbilities::register();
            UserAbilities::register();
            MediaAbilities::register();
            NavigationAbilities::register();
        }
    }

    /** Keep the native factory, server configuration and discovery/execution implementation. */
    public static function transport(array $config): array
    {
        if (Dependencies::mcpIssues()) {
            return $config;
        }
        require_once __DIR__ . '/OAuthTransport.php';
        $config['mcp_transports'] = array_map(
            static fn(string $transport): string => $transport === HttpTransport::class ? OAuthTransport::class : $transport,
            $config['mcp_transports']
        );
        // Metadata/consent also run outside REST requests, where the native factory has not run.
        // Persist only the native factory's final service location; never a tool or permission list.
        update_option('etchwp_mcp_service_route', '/' . trim($config['server_route_namespace'], '/') . '/' . trim($config['server_route'], '/'), false);
        return $config;
    }
}
