<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;

/** Shared native REST validation and bounded recovery, never a public generic REST executor. */
final class NativeResource
{
    public static function register(string $domain, array $properties, string $description, callable $read, callable $write, callable $permission): void
    {
        foreach (['inspect', 'manage'] as $verb) {
            wp_register_ability('etchwp-mcp/' . $verb . '-' . $domain, [
                'label' => ucfirst($verb) . ' ' . $domain, 'category' => 'etchwp-mcp',
                'description' => $description . ' Inspect first; pin expected_revision. Manage validates dry_run without dispatch and uses the site MCP lease. See authoring guide for actions, fields and recovery.',
                'input_schema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false],
                'output_schema' => ['type' => 'object'], 'permission_callback' => $permission,
                'execute_callback' => $verb === 'inspect' ? $read : static fn($input) => MutationGuard::run($domain, static fn() => $write($input)),
                'meta' => ['public' => false, 'mcp' => ['public' => true, 'type' => 'tool'], 'annotations' => ['readonly' => $verb === 'inspect', 'destructive' => $verb === 'manage', 'idempotent' => $verb === 'inspect']],
            ]);
        }
    }

    public static function common(): array
    {
        return ['action' => ['type' => 'string', 'maxLength' => 40], 'mode' => ['type' => 'string', 'maxLength' => 40],
            'id' => ['type' => 'integer', 'minimum' => 1], 'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
            'search' => ['type' => 'string', 'maxLength' => 200], 'expected_revision' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
            'fields' => ['type' => 'object'], 'dry_run' => ['type' => 'boolean'], 'snapshot_id' => ['type' => 'string', 'maxLength' => 80],
            'acknowledge_global_effect' => ['type' => 'boolean']];
    }

    public static function revision(mixed $state): string
    {
        if (is_array($state) && isset($state['document'])) {
            $state['document'] = self::canonical($state['document']);
        } else {
            $state = self::canonical($state);
        }
        return hash('sha256', wp_json_encode($state));
    }

    private static function canonical(mixed $state): mixed
    {
        if (is_array($state) && isset($state['id'], $state['type'], $state['status'])) {
            // REST class_list is derived presentation state, not stored post content.
            unset($state['class_list']);
            foreach (['title', 'content', 'excerpt', 'caption', 'description'] as $field) {
                if (is_array($state[$field] ?? null) && array_key_exists('raw', $state[$field])) {
                    unset($state[$field]['rendered']);
                }
            }
        }
        return $state;
    }

    public static function document(array $state, array $input): array
    {
        $bytes = wp_json_encode($state);
        if (($input['mode'] ?? '') === 'raw' || strlen($bytes) > 131072) {
            $page = $input['page'] ?? 1;
            return ['revision' => self::revision($state), 'encoding' => 'base64', 'content' => base64_encode(substr($bytes, ($page - 1) * 32768, 32768)), 'has_more' => strlen($bytes) > $page * 32768, 'sha256' => hash('sha256', $bytes)];
        }
        return ['document' => $state, 'revision' => self::revision($state)];
    }

    public static function collection(string $route, array $input, array $parameters = []): array
    {
        $request = self::restRequest('GET', $route, $parameters + ['context' => 'edit', 'per_page' => 20, 'page' => $input['page'] ?? 1, 'search' => $input['search'] ?? '']);
        $response = rest_do_request($request);
        if ($response->is_error()) {
            throw new InvalidArgumentException('Native listing failed, was denied or its page is out of range.');
        }
        $items = $response->get_data();
        if (strlen(wp_json_encode($items)) > 131072) {
            throw new InvalidArgumentException('Listing exceeds 128 KiB; inspect an individual id/raw document. No data was truncated.');
        }
        $headers = $response->get_headers();
        return ['items' => $items, 'page' => $input['page'] ?? 1, 'per_page' => 20, 'total' => (int) ($headers['X-WP-Total'] ?? count($items)), 'has_more' => (int) ($headers['X-WP-TotalPages'] ?? 1) > ($input['page'] ?? 1)];
    }

    public static function expect(mixed $state, array $input): void
    {
        if (!hash_equals(self::revision($state), $input['expected_revision'] ?? '')) {
            throw new NativeRevisionConflict(self::revision($state)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Revision fingerprint is structured conflict data, not HTML output.
        }
    }

    private static function restRequest(string $method, string $route, array $payload): WP_REST_Request
    {
        $request = new WP_REST_Request($method, $route);
        if ($method === 'GET') {
            $request->set_query_params($payload);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode((object) $payload));
        }
        return $request;
    }

    public static function prepare(string $method, string $route, array $payload = []): WP_REST_Request
    {
        $request = self::restRequest($method, $route, $payload);
        foreach (rest_get_server()->get_routes() as $pattern => $handlers) {
            if (!preg_match('@^' . $pattern . '$@i', $route, $matches)) {
                continue;
            }
            foreach ($handlers as $handler) {
                if (empty($handler['methods'][$method])) {
                    continue;
                }
                $request->set_url_params(array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY));
                $request->set_attributes($handler);
                $defaults = [];
                foreach ($handler['args'] ?? [] as $key => $schema) {
                    if (isset($schema['default'])) {
                        $defaults[$key] = $schema['default'];
                    }
                }
                $request->set_default_params($defaults);
                $valid = $request->has_valid_params();
                $sanitized = $request->sanitize_params();
                if (is_wp_error($valid) || is_wp_error($sanitized)) {
                    throw new InvalidArgumentException('Native request validation failed: ' . (is_wp_error($valid) ? $valid : $sanitized)->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
                }
                $allowed = isset($handler['permission_callback']) ? call_user_func($handler['permission_callback'], $request) : false;
                if (is_wp_error($allowed) || $allowed === false || $allowed === null) {
                    throw new InvalidArgumentException('Native resource permissions denied.');
                }
                return $request;
            }
        }
        throw new InvalidArgumentException('Required native route/method is unavailable: ' . $method . ' ' . $route . '. Other resources remain available.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
    }

    public static function verifyController(string $route, string $method, object $controller, ?string $callbackMethod = null): void
    {
        foreach (rest_get_server()->get_routes() as $pattern => $handlers) {
            if (!preg_match('@^' . $pattern . '$@i', $route)) {
                continue;
            }
            foreach ($handlers as $handler) {
                if (empty($handler['methods'][$method])) {
                    continue;
                }
                if (!is_array($handler['callback'] ?? null) || $handler['callback'][0] !== $controller || $callbackMethod !== null && ($handler['callback'][1] ?? null) !== $callbackMethod) {
                    throw new InvalidArgumentException('Native REST resource ownership cannot be verified. Use its provider ability or resolve the route collision.');
                }
                return;
            }
        }
        throw new InvalidArgumentException('Required native controller route/method is unavailable.');
    }

    public static function request(string $method, string $route, array $payload = []): mixed
    {
        $request = self::restRequest($method, $route, $payload);
        if ($method !== 'GET') {
            MutationGuard::check();
        }
        $response = rest_do_request($request);
        if (is_wp_error($response) || $response->is_error()) {
            $data = is_wp_error($response) ? $response->get_error_message() : ($response->get_data()['message'] ?? 'Native operation failed.');
            throw new InvalidArgumentException($data); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
        }
        return $response->get_data();
    }

    public static function snapshot(string $domain, string $key, mixed $state): string
    {
        if (strlen(wp_json_encode($state)) > 1048576) {
            throw new InvalidArgumentException('Previous state exceeds the 1 MiB recovery bound. No save dispatched.');
        }
        $option = 'etchwp_mcp_' . $domain . '_recovery';
        $items = get_option($option, []);
        $id = $domain . '-' . bin2hex(random_bytes(8));
        $items[$id] = ['key' => $key, 'state' => $state, 'created_gmt' => gmdate('c'), 'author' => get_current_user_id()];
        if (!update_option($option, array_slice($items, -5, null, true), false)) {
            throw new InvalidArgumentException('Recovery snapshot could not be retained.');
        }
        return $id;
    }

    public static function restore(string $domain, string $id, string $key): mixed
    {
        $snapshot = get_option('etchwp_mcp_' . $domain . '_recovery', [])[$id] ?? null;
        if (!$snapshot || $snapshot['key'] !== $key) {
            throw new InvalidArgumentException('Snapshot does not match this native resource.');
        }
        return $snapshot['state'];
    }

    public static function page(array $items, array $input): array
    {
        $page = $input['page'] ?? 1;
        if (isset($input['search'])) {
            $items = array_values(array_filter($items, static fn($item) => stripos(wp_json_encode($item), $input['search']) !== false));
        }
        $slice = array_slice($items, ($page - 1) * 20, 20);
        if (strlen(wp_json_encode($slice)) > 131072) {
            throw new InvalidArgumentException('Response exceeds 128 KiB; select a smaller native resource. No data was truncated.');
        }
        return ['items' => $slice, 'page' => $page, 'per_page' => 20, 'total' => count($items), 'has_more' => count($items) > $page * 20];
    }

    public static function failure(\Throwable $error, ?string $snapshot, bool $dispatched): WP_Error
    {
        MutationGuard::repairHooks();
        if ($error instanceof NativeRevisionConflict) {
            return new WP_Error('etchwp_mcp_revision_conflict', 'Native resource changed; inspect and rebase.', ['status' => 409, 'current_revision' => $error->revision, 'snapshot_id' => $snapshot, 'save_dispatched' => $dispatched]);
        }
        return new WP_Error('etchwp_mcp_native_resource', $dispatched ? 'Native mutation failed or verification detected a transformation; changes may have persisted. Inspect and use the retained recovery snapshot.' : ($error instanceof InvalidArgumentException ? $error->getMessage() : 'Native resource operation failed before dispatch.'), ['snapshot_id' => $snapshot, 'save_dispatched' => $dispatched, 'reason' => $error instanceof InvalidArgumentException ? $error->getMessage() : get_class($error)]);
    }
}
