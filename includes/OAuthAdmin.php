<?php

declare(strict_types=1);

namespace EtchWpMcp;

/** Account revocation and site-admin client lifecycle controls, separate from MCP permissions. */
final class OAuthAdmin
{
    public static function boot(): void
    {
        add_action('show_user_profile', [self::class, 'profile']);
        add_action('admin_footer-profile.php', [self::class, 'profileForm']);
        add_action('admin_post_etchwp_mcp_revoke', [self::class, 'revokeUser']);
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_etchwp_mcp_clients', [self::class, 'clients']);
    }

    public static function profile(): void
    {
        echo '<h2>MCP OAuth connections</h2><p>Revoke every MCP OAuth connection for your account. Application Passwords are managed separately.</p>';
        // This hook runs inside WordPress's profile form. Submit a separate footer form to avoid nested forms.
        echo '<button class="button" type="submit" form="etchwp-mcp-revoke-form">Revoke MCP connections</button>';
    }

    public static function profileForm(): void
    {
        echo '<form id="etchwp-mcp-revoke-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="etchwp_mcp_revoke">';
        wp_nonce_field('etchwp-revoke', '_wpnonce', false);
        echo '</form>';
    }

    private static function requirePost(): void
    {
        if ((wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact HTTP method comparison.
            header('Allow: POST');
            wp_die('Method not allowed.', '', ['response' => 405]);
        }
    }

    public static function revokeUser(): void
    {
        self::requirePost();
        check_admin_referer('etchwp-revoke');
        update_user_meta(get_current_user_id(), 'etchwp_mcp_oauth_epoch', OAuthStore::secret());
        wp_safe_redirect(admin_url('profile.php?etchwp-mcp-revoked=1'));
        exit;
    }

    public static function menu(): void
    {
        add_management_page('MCP OAuth clients', 'MCP OAuth clients', 'manage_options', 'etchwp-mcp-clients', [self::class, 'page']);
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.', '', ['response' => 403]);
        }
        global $wpdb;
        $page = max(1, min(10000, isset($_GET['paged']) && is_string($_GET['paged']) ? (int) wp_unslash($_GET['paged']) : 1)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only pagination, scalar checked, integer cast and bounded to 1..10000; capability checked above.
        $table = OAuthStore::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh paginated client registrations from dedicated OAuth table.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, data, expires, updated FROM %i WHERE kind = 'client' ORDER BY updated DESC, id LIMIT 50 OFFSET %d",
            $table,
            ($page - 1) * 50
        ), ARRAY_A);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current client count for administrative pagination.
        $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE kind = 'client'", $table));
        echo '<div class="wrap"><h1>MCP OAuth clients</h1>';
        echo '<p>Client names are unverified. Removing a registration immediately invalidates its OAuth connections for every user. Secrets are never displayed.</p>';
        echo '<p>Unapproved registrations expire after seven days. Approved clients persist until removed so existing connections can reconnect.</p>';
        self::form('cleanup-unused', '', 'Remove all unapproved registrations');
        echo '<table class="widefat striped"><thead><tr><th>Client</th><th>Fingerprint</th><th>Status</th><th>Action</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $data = json_decode($row['data'], true);
            echo '<tr><td>' . esc_html($data['client_name'] ?? 'MCP client') . '</td><td><code>' . esc_html(substr($row['id'], 0, 12)) . '</code></td><td>';
            echo (int) $row['updated'] > 0 ? 'Approved; last used ' . esc_html(wp_date('Y-m-d H:i', (int) $row['updated'])) : 'Unapproved; expires ' . esc_html(wp_date('Y-m-d H:i', (int) $row['expires']));
            echo '</td><td>';
            self::form('remove', $row['id'], 'Remove client and connections');
            echo '</td></tr>';
        }
        if (!$rows) {
            echo '<tr><td colspan="4">No client registrations.</td></tr>';
        }
        echo '</tbody></table>';
        echo wp_kses_post(paginate_links([
            'base' => add_query_arg('paged', '%#%', admin_url('tools.php?page=etchwp-mcp-clients')),
            'total' => max(1, (int) ceil($count / 50)), 'current' => $page,
        ]) ?? '');
        echo '</div>';
    }

    private static function form(string $operation, string $id, string $label): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="etchwp_mcp_clients">';
        echo '<input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        echo '<input type="hidden" name="client" value="' . esc_attr($id) . '">';
        wp_nonce_field('etchwp-clients:' . $operation . ':' . $id, '_wpnonce', false);
        echo '<p><button type="submit" class="button">' . esc_html($label) . '</button></p></form>';
    }

    public static function clients(): void
    {
        self::requirePost();
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.', '', ['response' => 403]);
        }
        $operation = isset($_POST['operation']) && is_string($_POST['operation']) ? wp_unslash($_POST['operation']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact operation allowlist checked below; nonce binds original value.
        $id = isset($_POST['client']) && is_string($_POST['client']) ? wp_unslash($_POST['client']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact hex ID validation before deletion; nonce binds original value.
        check_admin_referer('etchwp-clients:' . $operation . ':' . $id);
        global $wpdb;
        if ($operation === 'remove' && preg_match('/^[a-f0-9]{64}$/D', $id)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Immediate client revocation in dedicated OAuth table.
            $wpdb->delete(OAuthStore::table(), ['kind' => 'client', 'id' => $id]);
        } elseif ($operation === 'cleanup-unused') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional removal of unapproved registrations without stale reads.
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE kind = 'client' AND updated = 0", OAuthStore::table()));
        } else {
            wp_die('Invalid operation.', '', ['response' => 400]);
        }
        wp_safe_redirect(admin_url('tools.php?page=etchwp-mcp-clients'));
        exit;
    }
}
