<?php

declare(strict_types=1);

namespace EtchWpMcp;

use WP_Error;

/** One bounded site-authoring lease protects cross-resource MCP reference changes. */
final class MutationGuard
{
    private const NAME = 'etchwp_mcp_authoring_lease';
    private static ?string $value = null;
    private static int $depth = 0;
    private static ?array $hookStack = null;

    public static function run(string $resource, callable $operation): mixed
    {
        if (self::$depth > 0) {
            self::check();
            return $operation();
        }
        global $wpdb;
        $value = wp_json_encode(['token' => bin2hex(random_bytes(16)), 'expires' => time() + 300, 'resource' => $resource]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lease acquisition using unique option key.
        $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'off')", self::NAME, $value));
        if ($inserted !== 1) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current lease directly before conditional takeover.
            $old = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::NAME));
            $lease = is_string($old) ? json_decode($old, true) : null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap expired lease; cached state is unsafe.
            if (!$lease || ($lease['expires'] ?? PHP_INT_MAX) >= time() || $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", $value, self::NAME, $old)) !== 1) {
                return new WP_Error('etchwp_mcp_resource_busy', 'Another MCP authoring mutation holds the site reference lease. Retry after inspection; no mutation dispatched.', ['status' => 409, 'retry_after' => 2, 'resource' => $resource]);
            }
        }
        self::$value = $value;
        self::$depth = 1;
        self::$hookStack = $GLOBALS['wp_current_filter'] ?? [];
        register_shutdown_function([self::class, 'release']);
        try {
            return $operation();
        } catch (\Throwable $error) {
            return new WP_Error('etchwp_mcp_mutation_failed', 'Authoring failed; inspect resource state and recovery records before retrying. Native hooks may have persisted changes.', ['exception_type' => get_class($error)]);
        } finally {
            self::repairHooks();
            self::release();
        }
    }

    public static function check(): void
    {
        global $wpdb;
        $lease = self::$value !== null ? json_decode(self::$value, true) : null;
        if (!$lease || $lease['expires'] < time()) {
            throw new \RuntimeException('MCP authoring lease expired; no further persistence may be dispatched.');
        }
        $next = wp_json_encode(array_replace($lease, ['expires' => time() + 300]));
        // A changed token/expired replacement cannot be renewed by its former owner.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify current lease ownership before renewal.
        $current = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::NAME));
        if ($current !== self::$value) {
            throw new \RuntimeException('MCP authoring lease ownership was lost.');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional lease renewal preserves ownership.
        if ($next !== self::$value && $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", $next, self::NAME, self::$value)) !== 1) {
            throw new \RuntimeException('MCP authoring lease could not be renewed.');
        }
        self::$value = $next;
    }

    /** Repair abandoned hook execution after exceptions, using only WP_Hook's public API. */
    public static function repairHooks(): bool
    {
        if (self::$hookStack === null) {
            return true;
        }
        $after = $GLOBALS['wp_current_filter'] ?? [];
        $before = self::$hookStack;
        if ($after === $before) {
            return true;
        }
        $safe = array_slice($after, 0, count($before)) === $before;
        foreach (array_unique(array_slice($after, count($before))) as $name) {
            if (in_array($name, $before, true)) {
                $safe = false; // Never replace an object still executing in an outer caller.
                continue;
            }
            $old = $GLOBALS['wp_filter'][$name] ?? null;
            if ($old instanceof \WP_Hook) {
                $fresh = new \WP_Hook();
                foreach ($old->callbacks as $priority => $callbacks) {
                    foreach ($callbacks as $callback) {
                        $fresh->add_filter($name, $callback['function'], $priority, $callback['accepted_args']);
                    }
                }
                $GLOBALS['wp_filter'][$name] = $fresh;
            }
        }
        $GLOBALS['wp_current_filter'] = $before;
        return $safe;
    }

    public static function release(): void
    {
        if (self::$value !== null) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional release cannot delete another owner's lease.
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name=%s AND BINARY option_value=BINARY %s", self::NAME, self::$value));
        }
        self::$value = null;
        self::$depth = 0;
        self::$hookStack = null;
    }
}
