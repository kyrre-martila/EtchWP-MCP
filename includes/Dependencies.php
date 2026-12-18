<?php

declare(strict_types=1);

namespace EtchWpMcp;

final class Dependencies
{
    public const ETCH_VERSION = '1.9.2';
    public const MIN_ADAPTER_VERSION = '0.7.2';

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
        } elseif (version_compare($plugins[$adapter]['Version'], self::MIN_ADAPTER_VERSION, '<')) {
            $issues[] = __('Etch WP MCP requires MCP Adapter 0.7.2 or later.', 'etchwp-mcp');
        } elseif (!self::hasAdapterTransport()) {
            $issues[] = __('The MCP Adapter HTTP transport API is incompatible with Etch WP MCP.', 'etchwp-mcp');
        }

        return $issues;
    }

    /** Verify the parent contract before loading the OAuth transport subclass. */
    private static function hasAdapterTransport(): bool
    {
        if (
            !class_exists(\WP\MCP\Core\McpAdapter::class) ||
            !class_exists(\WP\MCP\Transport\HttpTransport::class)
        ) {
            return false;
        }

        $transport = new \ReflectionClass(\WP\MCP\Transport\HttpTransport::class);
        if (!$transport->isInstantiable() || $transport->isFinal()) {
            return false;
        }

        foreach (['check_permission' => ['', 'bool'], 'handle_request' => [\WP_REST_Response::class]] as $name => $returns) {
            if (!$transport->hasMethod($name)) {
                return false;
            }
            $method = $transport->getMethod($name);
            $parameters = $method->getParameters();
            if (
                !$method->isPublic() || $method->isFinal() || $method->isStatic() ||
                $method->returnsReference() || count($parameters) !== 1 ||
                (string) $parameters[0]->getType() !== \WP_REST_Request::class ||
                $parameters[0]->isPassedByReference() || $parameters[0]->isOptional() ||
                !in_array((string) $method->getReturnType(), $returns, true)
            ) {
                return false;
            }
        }

        return true;
    }

    private static function etchPlugins(): array
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $plugins = get_plugins();
        return array_filter(
            $plugins,
            static fn(array $data, string $file): bool =>
                basename($file) === 'etch.php' && in_array($data['Name'], ['Etch', 'Etch WP'], true),
            ARRAY_FILTER_USE_BOTH
        );
    }

    private static function activeEtchPlugins(array $etch): array
    {
        return array_filter($etch, static fn(string $file): bool => is_plugin_active($file), ARRAY_FILTER_USE_KEY);
    }

    public static function etchVersion(): string
    {
        $active = self::activeEtchPlugins(self::etchPlugins());
        return count($active) === 1 ? reset($active)['Version'] : '';
    }

    public static function issues(): array
    {
        $issues = self::mcpIssues();
        $etch = self::etchPlugins();
        $activeEtch = self::activeEtchPlugins($etch);

        if (!$etch) {
            $issues[] = __('Install Etch WP 1.9.2.', 'etchwp-mcp');
        } elseif (!$activeEtch) {
            $issues[] = __('Activate Etch WP 1.9.2.', 'etchwp-mcp');
        } elseif (count($activeEtch) !== 1 || version_compare(reset($activeEtch)['Version'], self::ETCH_VERSION, '<') || version_compare(reset($activeEtch)['Version'], '2.0.0', '>=')) {
            $issues[] = __('Activate exactly one supported Etch installation (version 1.9.2 or later in the 1.x series).', 'etchwp-mcp');
        }

        return $issues;
    }
}
