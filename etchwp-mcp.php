<?php

/**
 * Plugin Name: Etch WP MCP
 * Description: OAuth for native WordPress MCP with Etch-specific abilities.
 * Version: 1.5.0
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Requires Plugins: mcp-adapter
 * License: MIT
 * Text Domain: etchwp-mcp
 */

defined('ABSPATH') || exit;

if (PHP_VERSION_ID < 80100) {
    $etchwp_mcp_notice = static function (): void {
        if (current_user_can('activate_plugins') || current_user_can('manage_network_plugins')) {
            echo '<div class="notice notice-error"><p>' .
                esc_html__('Etch WP MCP requires PHP 8.1 or later.', 'etchwp-mcp') . '</p></div>';
        }
    };

    add_action('admin_notices', $etchwp_mcp_notice);
    add_action('network_admin_notices', $etchwp_mcp_notice);
    return;
}

require_once __DIR__ . '/includes/Dependencies.php';
require_once __DIR__ . '/includes/MutationGuard.php';
require_once __DIR__ . '/includes/EtchGateway.php';
require_once __DIR__ . '/includes/ReadAbilities.php';
require_once __DIR__ . '/includes/ConditionFormat.php';
require_once __DIR__ . '/includes/DynamicPolicy.php';
require_once __DIR__ . '/includes/DynamicAbilities.php';
require_once __DIR__ . '/includes/NativeRevisionConflict.php';
require_once __DIR__ . '/includes/NativeResource.php';
require_once __DIR__ . '/includes/SiteReferences.php';
require_once __DIR__ . '/includes/CmsAbilities.php';
require_once __DIR__ . '/includes/SettingsAbilities.php';
require_once __DIR__ . '/includes/CoreSettings.php';
require_once __DIR__ . '/includes/PublicFields.php';
require_once __DIR__ . '/includes/ContentAbilities.php';
require_once __DIR__ . '/includes/UserAbilities.php';
require_once __DIR__ . '/includes/NativeTerms.php';
require_once __DIR__ . '/includes/MediaPolicy.php';
require_once __DIR__ . '/includes/MediaAbilities.php';
require_once __DIR__ . '/includes/MediaImages.php';
require_once __DIR__ . '/includes/NavigationAbilities.php';
require_once __DIR__ . '/includes/ClassicNavigation.php';
require_once __DIR__ . '/includes/CoreBlocks.php';
require_once __DIR__ . '/includes/NativeBlocks.php';
require_once __DIR__ . '/includes/ScriptPolicy.php';
require_once __DIR__ . '/includes/BlockEditor.php';
require_once __DIR__ . '/includes/PageAbilities.php';
require_once __DIR__ . '/includes/CssValidator.php';
require_once __DIR__ . '/includes/StyleOwnership.php';
require_once __DIR__ . '/includes/StyleAbilities.php';
require_once __DIR__ . '/includes/LibraryAbilities.php';
require_once __DIR__ . '/includes/AcssAbilities.php';
require_once __DIR__ . '/includes/Plugin.php';

require_once __DIR__ . '/includes/OAuthStore.php';
require_once __DIR__ . '/includes/OAuth.php';
require_once __DIR__ . '/includes/OAuthAdmin.php';

EtchWpMcp\OAuth::boot();
EtchWpMcp\Plugin::boot();
EtchWpMcp\PublicFields::boot();
