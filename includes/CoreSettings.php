<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Curated public core settings through their verified native REST controller. */
final class CoreSettings
{
    private const ROUTE = '/wp/v2/settings';
    private const MAP = [
        'show_on_front' => 'show_on_front', 'page_on_front' => 'page_on_front', 'page_for_posts' => 'page_for_posts', 'posts_per_page' => 'posts_per_page', 'permalink_structure' => 'permalink_structure',
    ];

    private static function catalogue(): array
    {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            throw new InvalidArgumentException('Native core settings require manage_options.');
        }
        $controller = null;
        foreach (rest_get_server()->get_routes()[self::ROUTE] ?? [] as $handler) {
            if (!empty($handler['methods']['GET']) && is_array($handler['callback'] ?? null)) {
                $controller = $handler['callback'][0];
                break;
            }
        }
        if (!is_object($controller) || get_class($controller) !== \WP_REST_Settings_Controller::class || realpath((new \ReflectionClass($controller))->getFileName()) !== realpath(ABSPATH . 'wp-includes/rest-api/endpoints/class-wp-rest-settings-controller.php')) {
            throw new InvalidArgumentException('Core settings controller ownership cannot be verified; other scopes remain available.');
        }
        NativeResource::verifyController(self::ROUTE, 'GET', $controller, 'get_item');
        NativeResource::verifyController(self::ROUTE, 'POST', $controller, 'update_item');
        $owners = [];
        foreach (get_registered_settings() as $option => $definition) {
            $rest = $definition['show_in_rest'] ?? false;
            if ($rest) {
                $name = is_array($rest) ? ($rest['name'] ?? $option) : $option;
                $owners[$name][] = $option;
            }
        }
        $schema = $controller->get_item_schema()['properties'] ?? [];
        $available = [];
        $unavailable = [];
        foreach (self::MAP as $name => $option) {
            if ($name === 'permalink_structure') {
                $available[$name] = ['type' => 'string'];
                continue;
            }
            $type = in_array($name, ['page_on_front', 'page_for_posts', 'posts_per_page'], true) ? 'integer' : 'string';
            if (($owners[$name] ?? []) !== [$option] || !isset($schema[$name]) || !empty($schema[$name]['readonly']) || ($schema[$name]['type'] ?? '') !== $type) {
                $unavailable[$name] = 'Native field is unavailable, read-only or its setting ownership is ambiguous.';
            } else {
                $available[$name] = $schema[$name];
            }
        }
        return ['schema' => $available, 'unavailable' => $unavailable];
    }

    private static function request(string $method, array $fields): mixed
    {
        try {
            if ($method !== 'GET' && array_diff(array_keys($fields), array_keys(self::catalogue()['schema']))) {
                throw new InvalidArgumentException('Native setting ownership changed before dispatch.');
            }
            if ($method === 'GET') {
                $fields['_fields'] = array_values(array_diff($fields['_fields'], ['permalink_structure']));
                $data = (array) NativeResource::request($method, self::ROUTE, $fields);
                $data['permalink_structure'] = get_option('permalink_structure');
                return $data;
            }
            $permalink = $fields['permalink_structure'] ?? null;
            unset($fields['permalink_structure']);
            $result = $fields ? NativeResource::request($method, self::ROUTE, $fields) : [];
            if ($permalink !== null) {
                MutationGuard::check();
                global $wp_rewrite;
                $wp_rewrite->set_permalink_structure($permalink);
                // Soft flush only: never write server configuration from MCP.
                $wp_rewrite->flush_rules(false);
            }
            return $result;
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('Native core settings request failed; private provider diagnostics are omitted.');
        }
    }

    private static function state(): array
    {
        $catalogue = self::catalogue();
        wp_cache_delete('alloptions', 'options');
        foreach (self::MAP as $option) {
            wp_cache_delete($option, 'options');
        }
        $data = (array) self::request('GET', ['_fields' => array_keys($catalogue['schema'])]);
        $available = $catalogue['schema'];
        foreach ($available as $name => $definition) {
            if (!array_key_exists($name, $data) || $data[$name] !== null && is_wp_error(rest_validate_value_from_schema($data[$name], $definition))) {
                unset($available[$name]);
                $catalogue['unavailable'][$name] = 'Native public response omitted the field or violated its verified schema.';
            }
        }
        $opaque = [];
        foreach (array_keys($available) as $name) {
            $missing = new \stdClass();
            $value = get_option(self::MAP[$name], $missing);
            $opaque[$name] = $value === $missing ? ['exists' => false] : ['exists' => true, 'value' => $value];
        }
        return ['document' => array_intersect_key($data, $available), 'available_fields' => array_keys($available), 'unavailable' => $catalogue['unavailable'], 'native_state_fingerprint' => hash_hmac('sha256', maybe_serialize($opaque), wp_salt('auth'))];
    }

    private static function safeFailure(\Throwable $error, ?string $snapshot, bool $dispatched): WP_Error
    {
        if (!$error instanceof NativeRevisionConflict && realpath($error->getFile()) !== __FILE__) {
            $error = new InvalidArgumentException('Native core validation/permission contract failed; private provider diagnostics are omitted.');
        }
        return NativeResource::failure($error, $snapshot, $dispatched);
    }

    public static function inspect(array $input): array|WP_Error
    {
        try {
            $state = self::state();
            if (isset($input['expected_revision'])) {
                NativeResource::expect($state, $input);
            }
            if (($input['mode'] ?? '') === 'schema') {
                $fields = [];
                foreach (self::catalogue()['schema'] as $name => $definition) {
                    $fields[$name] = ['type' => $definition['type'], 'native_reset' => !in_array($name, ['permalink_structure', 'posts_per_page'], true)];
                }
                return ['revision' => NativeResource::revision($state), 'fields' => $fields, 'unavailable' => $state['unavailable'], 'reset' => 'Null requests native deletion/default fallback.'];
            }
            if (($input['mode'] ?? '') === 'snapshots') {
                wp_cache_delete('etchwp_mcp_wp-settings_recovery', 'options');
                $items = [];
                foreach (get_option('etchwp_mcp_wp-settings_recovery', []) as $id => $snapshot) {
                    if (($snapshot['key'] ?? '') === 'site') {
                        $items[] = ['id' => (string) $id, 'created_gmt' => $snapshot['created_gmt'] ?? null, 'author_id' => $snapshot['author'] ?? null, 'fields' => array_values(array_intersect(array_keys($snapshot['state']['fields'] ?? []), array_keys(self::MAP)))];
                    }
                }
                return ['revision' => NativeResource::revision($state), 'snapshot_catalog_revision' => NativeResource::revision($items)] + NativeResource::page($items, $input);
            }
            if (($input['mode'] ?? '') === 'raw' || strlen(wp_json_encode($state)) > 131072) {
                $bytes = wp_json_encode($state);
                $page = $input['page'] ?? 1;
                return ['revision' => NativeResource::revision($state), 'encoding' => 'base64', 'content' => base64_encode(substr($bytes, ($page - 1) * 32768, 32768)), 'has_more' => strlen($bytes) > $page * 32768, 'sha256' => hash('sha256', $bytes)];
            }
            return $state + ['revision' => NativeResource::revision($state), 'scope' => 'Native front/posts-page assignments, posts per page and permalink structure.'];
        } catch (\Throwable $error) {
            return self::safeFailure($error, null, false);
        }
    }

    private static function fields(array $fields, array $before): array
    {
        if (!$fields || strlen(wp_json_encode($fields)) > 65536 || array_diff(array_keys($fields), $before['available_fields'])) {
            throw new InvalidArgumentException('Use available verified core fields within 64 KiB; inspect scope wordpress first.');
        }
        $catalogue = self::catalogue();
        foreach ($fields as $key => $value) {
            if (!isset($catalogue['schema'][$key]) || $value !== null && is_wp_error(rest_validate_value_from_schema($value, $catalogue['schema'][$key]))) {
                throw new InvalidArgumentException('Native schema or ownership validation failed for setting: ' . $key . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
        }
        if (array_key_exists('permalink_structure', $fields)) {
            $structure = $fields['permalink_structure'];
            if (!is_string($structure) || strlen($structure) > 200 || ($structure !== '' && (!preg_match('~^/(?:[a-zA-Z0-9_-]+/|%(?:year|monthnum|day|hour|minute|second|post_id|postname|category|author)%/)* (?:[a-zA-Z0-9_-]+|%(?:year|monthnum|day|hour|minute|second|post_id|postname|category|author)%)?/?$~xD', $structure) || !preg_match('/%(postname|post_id)%/', $structure)))) {
                throw new InvalidArgumentException('Use an empty plain permalink or a bounded native post permalink structure containing postname or post_id.');
            }
        }
        $restFields = array_diff_key($fields, ['permalink_structure' => true]);
        $prepared = $restFields ? NativeResource::prepare('POST', self::ROUTE, $restFields) : null;
        foreach ($fields as $key => $value) {
            $value = $key === 'permalink_structure' ? $value : $prepared->get_param($key);
            if (is_string($value) && html_entity_decode(wp_kses_post($value), ENT_QUOTES | ENT_HTML5, 'UTF-8') !== html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) {
                throw new InvalidArgumentException('Core setting strings require safe native text/HTML without executable content.');
            }
            if ($value !== null && in_array($key, ['page_on_front', 'page_for_posts'], true) && $value < 0) {
                throw new InvalidArgumentException('Native page IDs must be nonnegative.');
            }
            if ($key === 'posts_per_page' && (!is_int($value) || $value < 1 || $value > 100)) {
                throw new InvalidArgumentException('Posts per page must be an integer from 1 to 100.');
            }
            if (($before['document'][$key] ?? null) === null) {
                $missing = new \stdClass();
                if (get_option(self::MAP[$key], $missing) !== $missing) {
                    throw new InvalidArgumentException('Selected setting contains invalid stored data; repair its native owner contract before a recoverable mutation.');
                }
            }
            $fields[$key] = $value === null ? null : sanitize_option(self::MAP[$key], $value);
        }
        if (isset($fields['show_on_front']) && !in_array($fields['show_on_front'], ['posts', 'page'], true)) {
            throw new InvalidArgumentException('Native show_on_front uses posts or page.');
        }
        foreach (['page_on_front', 'page_for_posts'] as $key) {
            if (!empty($fields[$key])) {
                $post = get_post((int) $fields[$key]);
                if (!$post || $post->post_type !== 'page' || $post->post_status !== 'publish' || !current_user_can('read_post', $post->ID)) {
                    throw new InvalidArgumentException('Select an existing published readable native page, or zero to clear its assignment.');
                }
            }
        }
        return $fields;
    }

    private static function effects(array $before, array $fields): array
    {
        $next = array_replace($before['document'], $fields);
        $effects = ['changed_fields' => array_keys(array_filter($fields, static fn($value, $key): bool => ($before['document'][$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH)), 'native_hooks' => 'Native option/theme/cache hooks run. External caches and editor writers are not transactional.'];
        if (array_key_exists('permalink_structure', $fields)) {
            $effects['permalink_structure'] = ['rewrite_flush' => 'soft', 'warning' => 'Existing URLs may change; server configuration and redirects require separate verification.'];
        }
        foreach (['page_on_front', 'page_for_posts'] as $key) {
            $id = (int) ($next[$key] ?? 0);
            $effects[$key] = ['id' => $id, 'active' => ($next['show_on_front'] ?? '') === 'page', 'status' => $id && current_user_can('read_post', $id) ? get_post_status($id) : null];
        }
        return $effects;
    }

    private static function verify(array $actual, array $expected, array $catalogue): void
    {
        foreach ($expected as $key => $value) {
            if ($value === null) {
                $value = $catalogue['schema'][$key]['default'] ?? null;
            }
            $value = $value === null ? null : rest_sanitize_value_from_schema($value, $catalogue['schema'][$key]);
            if (is_wp_error($value) || !array_key_exists($key, $actual['document']) || $actual['document'][$key] !== $value) {
                throw new InvalidArgumentException('Native setting persistence verification failed: ' . $key . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
        }
    }

    private static function unrelated(array $before, array $actual, array $fields): array
    {
        $changed = [];
        foreach (array_diff_key($before['document'], $fields) as $key => $value) {
            if (!array_key_exists($key, $actual['document']) || $actual['document'][$key] !== $value) {
                $changed[] = $key;
            }
        }
        return $changed;
    }

    public static function manage(array $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        $previous = [];
        $before = null;
        try {
            if (empty($input['acknowledge_global_effect']) || !in_array($input['action'] ?? '', ['update', 'restore'], true)) {
                throw new InvalidArgumentException('Choose update/restore and acknowledge native site-wide effects.');
            }
            $before = self::state();
            NativeResource::expect($before, $input);
            $fields = $input['fields'] ?? [];
            if (($input['action'] ?? '') === 'restore') {
                $backup = NativeResource::restore('wp-settings', $input['snapshot_id'] ?? '', 'site');
                $fields = $backup['fields'];
            }
            $fields = self::fields($fields, $before);
            $catalogue = self::catalogue();
            $effects = self::effects($before, $fields);
            if (!empty($input['dry_run']) || !$effects['changed_fields']) {
                return ['dry_run' => !empty($input['dry_run']), 'changed' => false, 'revision' => NativeResource::revision($before), 'normalized_fields' => $fields, 'effects' => $effects];
            }
            $previous = array_intersect_key($before['document'], $fields);
            $snapshot = NativeResource::snapshot('wp-settings', 'site', ['fields' => $previous]);
            NativeResource::expect(self::state(), $input);
            $dispatched = true;
            self::request('POST', $fields);
            $actual = self::state();
            self::verify($actual, $fields, $catalogue);
            if (self::unrelated($before, $actual, $fields)) {
                throw new InvalidArgumentException('Unrelated public core settings changed during native hooks; inspect before continuing.');
            }
            return ['changed' => true, 'revision' => NativeResource::revision($actual), 'snapshot_id' => $snapshot, 'effects' => $effects, 'recovery_scope' => 'Selected native public settings; no raw-option, file, cache, theme-mod or whole-site rollback guarantee.'];
        } catch (\Throwable $error) {
            $recovery = ['attempted' => false, 'verified' => false, 'scope' => 'Selected public settings'];
            if ($dispatched && $previous) {
                $recovery['attempted'] = true;
                try {
                    self::catalogue();
                    $current = self::state();
                    $working = [];
                    $recovery['conflicting_keys'] = [];
                    foreach ($previous as $key => $value) {
                        $actual = $current['document'][$key] ?? null;
                        if (!array_key_exists($key, $current['document'])) {
                            $recovery['conflicting_keys'][] = $key;
                            continue;
                        }
                        if ($actual === $value) {
                            continue;
                        }
                        $desired = $fields[$key] ?? ($catalogue['schema'][$key]['default'] ?? null);
                        if ($actual !== $desired) {
                            $recovery['conflicting_keys'][] = $key;
                            continue;
                        }
                        $working[$key] = $value;
                    }
                    if ($working) {
                        MutationGuard::repairHooks();
                        MutationGuard::check();
                        NativeResource::expect(self::state(), ['expected_revision' => NativeResource::revision($current)]);
                        self::request('POST', $working);
                    }
                    $recovered = self::state();
                    self::verify($recovered, $previous, self::catalogue());
                    $recovery['selected_fields_verified'] = true;
                    $recovery['native_storage_fingerprint_matches'] = $before['native_state_fingerprint'] === $recovered['native_state_fingerprint'];
                    $recovery['unrelated_changed'] = self::unrelated($before, $recovered, $previous);
                    $recovery['verified'] = !$recovery['unrelated_changed'] && !$recovery['conflicting_keys'];
                } catch (\Throwable $recoveryError) {
                    $recovery['reason'] = 'Native selected-setting recovery failed or could not be verified. Reinspect and use the snapshot after resolving native failures.';
                }
            }
            $failure = self::safeFailure($error, $snapshot, $dispatched);
            $failure->add_data(array_replace((array) $failure->get_error_data(), ['recovery' => $recovery]));
            return $failure;
        }
    }
}
