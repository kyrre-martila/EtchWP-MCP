<?php

declare(strict_types=1);

namespace EtchWpMcp;

/** Database-backed secrets and atomic single-use claims; never use transient caches for replay control. */
final class OAuthStore
{
    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'etchwp_mcp_oauth';
    }

    public static function install(): void
    {
        global $wpdb;
        if (get_option('etchwp_mcp_oauth_schema') === '2') {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        dbDelta("CREATE TABLE $table (
            id varchar(64) NOT NULL,
            kind varchar(16) NOT NULL,
            data longtext NOT NULL,
            expires bigint unsigned NOT NULL,
            used bigint unsigned NOT NULL DEFAULT 0,
            updated bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY expiry (expires)
        ) " . $wpdb->get_charset_collate() . ';');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify actual schema migration before marking schema installed.
        if ($wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM %i WHERE Field = 'updated'", $table)) === 'updated') {
            update_option('etchwp_mcp_oauth_schema', '2', false);
        }
    }

    public static function secret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function put(string $key, string $kind, array $data, int $expires): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert credential record into dedicated OAuth table.
        return $wpdb->insert(self::table(), [
            'id' => hash('sha256', $key), 'kind' => $kind,
            'data' => wp_json_encode($data), 'expires' => $expires,
        ]) === 1;
    }

    public static function get(string $key, string $kind, bool $includeUsed = false): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh expiry and consumption state required for authentication.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT data, used FROM %i WHERE id = %s AND kind = %s AND expires > %d',
            self::table(),
            hash('sha256', $key),
            $kind,
            time()
        ), ARRAY_A);
        if (!$row || (!$includeUsed && (int) $row['used'] !== 0)) {
            return null;
        }
        $data = json_decode($row['data'], true);
        return is_array($data) ? $data : null;
    }

    public static function consume(string $key, string $kind): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic single-use credential consumption.
        return $wpdb->query($wpdb->prepare(
            'UPDATE %i SET used = 1 WHERE id = %s AND kind = %s AND used = 0 AND expires > %d',
            self::table(),
            hash('sha256', $key),
            $kind,
            time()
        )) === 1;
    }

    public static function remove(string $key): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Immediate credential removal from dedicated OAuth table.
        $wpdb->delete(self::table(), ['id' => hash('sha256', $key)]);
    }

    /** Atomic global budgets bound anonymous database growth; do not trust proxy IP headers. */
    public static function budget(string $name, int $limit, int $seconds): bool
    {
        global $wpdb;
        $table = self::table();
        $key = hash('sha256', 'budget:' . $name . ':' . intdiv(time(), $seconds));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic rate budget increment across requests.
        $changed = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (id,kind,data,expires,used) VALUES (%s,'budget','{}',%d,1)
             ON DUPLICATE KEY UPDATE used = used + 1",
            $table,
            $key,
            time() + $seconds * 2
        ));
        if ($changed === false) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current rate budget after atomic increment.
        $count = $wpdb->get_var($wpdb->prepare("SELECT used FROM %i WHERE id = %s", $table, $key));
        return $count !== null && (int) $count <= $limit;
    }

    public static function approveClient(string $id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional approval of current unexpired client.
        $result = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET expires = %d, updated = %d WHERE id = %s AND kind = %s AND expires > %d',
            self::table(),
            PHP_INT_MAX,
            time(),
            hash('sha256', $id),
            'client',
            time()
        ));
        // MySQL reports 0 when a second request touches the client within the same second.
        return $result !== false && self::get($id, 'client') !== null;
    }

    public static function cleanup(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded expiry cleanup in dedicated OAuth table.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires < %d LIMIT 100', self::table(), time()));
    }
}
