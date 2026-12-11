<?php

declare(strict_types=1);

namespace EtchWpMcp;

final class Dependencies
{
    public const ETCH_VERSION = '1.9.2';
    public const ADAPTER_VERSION = '0.7.3';
    public const SUPPORTED_ADAPTER_VERSIONS = ['0.7.2', '0.7.3'];

    public static function mcpIssues(): array
    {
        global $wp_version;

        $issues = [];
        if (version_compare($wp_version, '6.9', '<')) {
            $issues[] = __('WordPress 6.9 or later is required.', 'etchwp-mcp');
        }

        if (!function_exists('wp_register_ability') || !function_exists('wp_register_ability_category')) {
            $issues[] = __('The WordPress Abilities API is unavailable.', 'etchwp-mcp');
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $adapter = 'mcp-adapter/mcp-adapter.php';
        $plugins = get_plugins();

        if (!isset($plugins[$adapter])) {
            $issues[] = __('Install the official MCP Adapter plugin.', 'etchwp-mcp');
        } elseif (!is_plugin_active($adapter)) {
            $issues[] = __('Activate the official MCP Adapter plugin.', 'etchwp-mcp');
        } elseif (
            !in_array($plugins[$adapter]['Version'], self::SUPPORTED_ADAPTER_VERSIONS, true) ||
            !class_exists(\WP\MCP\Core\McpAdapter::class) ||
            !class_exists(\WP\MCP\Transport\HttpTransport::class)
        ) {
            $issues[] = __('Etch WP MCP requires a working MCP Adapter 0.7.2 or 0.7.3 installation.', 'etchwp-mcp');
        }

        return $issues;
    }
    public static function issues(): array
    {
        $issues = self::mcpIssues();
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $plugins = get_plugins();
        $etch = array_filter(
            $plugins,
            static fn(array $data, string $file): bool =>
                basename($file) === 'etch.php' && in_array($data['Name'], ['Etch', 'Etch WP'], true),
            ARRAY_FILTER_USE_BOTH
        );
        $activeEtch = array_filter($etch, static fn(string $file): bool => is_plugin_active($file), ARRAY_FILTER_USE_KEY);

        if (!$etch) {
            $issues[] = __('Install Etch WP 1.9.2.', 'etchwp-mcp');
        } elseif (!$activeEtch) {
            $issues[] = __('Activate Etch WP 1.9.2.', 'etchwp-mcp');
        } elseif (count($activeEtch) !== 1 || reset($activeEtch)['Version'] !== self::ETCH_VERSION) {
            $issues[] = __('Activate exactly one supported Etch installation (version 1.9.2).', 'etchwp-mcp');
        }

        return $issues;
    }
}
