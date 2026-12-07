<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Administrator-selected public metadata contracts for native Etch scalar/checkbox fields. */
final class PublicFields
{
    private const OPTION = 'etchwp_mcp_public_fields';
    private static array $registered = [];

    public static function boot(): void
    {
        add_action('init', [self::class, 'registerMetadata'], 100);
    }

    public static function register(): void
    {
        NativeResource::register('public-fields', NativeResource::common(), 'Explicit public REST metadata declarations for eligible native Etch scalar/checkbox fields. Declare/revoke through fields.post_type and fields.key with collection revision and global acknowledgement. Existing providers retain ownership. Revocation protects saved dynamic references. Fresh requests apply registrations.', [self::class, 'inspect'], [self::class, 'manage'], [StyleAbilities::class, 'canWrite']);
    }

    private static function state(): array
    {
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        $state = get_option(self::OPTION, []);
        if (!is_array($state) || count($state) > 500 || strlen(wp_json_encode($state)) > 131072) {
            throw new InvalidArgumentException('Public-field declaration collection exceeds its safe bound.');
        }
        return $state;
    }

    private static function eligible(string $postType, string $key, ?array $groups = null): string
    {
        if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $key) || is_protected_meta($key, 'post') || preg_match('/password|secret|token|credential|api.?key|auth|licen[cs]e|private|nonce|session/i', $key)) {
            throw new InvalidArgumentException('Protected or sensitive metadata cannot be declared public.');
        }
        $object = get_post_type_object($postType);
        if (!$object || !$object->public || !$object->show_in_rest || !post_type_supports($postType, 'custom-fields')) {
            throw new InvalidArgumentException('Choose a public REST post type supporting custom-fields.');
        }
        $types = [];
        foreach ($groups ?? get_option('etch_cfs', []) as $group) {
            $assignment = $group['assigned_to'] ?? [];
            if (!isset($assignment['post_types']) || !is_array($assignment['post_types'])) {
                continue;
            }
            $applies = in_array($postType, $assignment['post_types'], true);
            if (($assignment['op'] ?? '') === 'isNotIn') {
                $applies = !$applies;
            }
            if (!$applies) {
                continue;
            }
            foreach ($group['fields'] ?? [] as $field) {
                if (($field['key'] ?? '') === $key) {
                    $types[] = $field['type'];
                }
            }
        }
        if (count($types) !== 1) {
            throw new InvalidArgumentException('Require exactly one applicable native Etch field definition. Post-ID-only and ambiguous definitions need an explicit provider contract.');
        }
        $type = ['text' => 'string', 'textarea' => 'string', 'number' => 'number', 'boolean' => 'boolean', 'date' => 'string', 'time' => 'string', 'select' => 'string', 'radio' => 'string', 'image' => 'integer', 'checkbox' => 'array'][$types[0]] ?? null;
        if (!$type) {
            throw new InvalidArgumentException('This native field requires a structured provider schema before public registration.');
        }
        $existing = get_registered_meta_keys('post', $postType)[$key] ?? get_registered_meta_keys('post', '')[$key] ?? null;
        if ($existing && $existing !== (self::$registered[$postType . ':' . $key] ?? null)) {
            throw new InvalidArgumentException('An existing metadata provider owns this field. Use its public contract.');
        }
        return $type;
    }

    /** CMS edits must not silently revoke or make an active public contract ambiguous. */
    public static function validateGroups(array $before, array $after): void
    {
        foreach (self::state() as $declaration) {
            if (!is_array($declaration) || !is_string($declaration['post_type'] ?? null) || !is_string($declaration['key'] ?? null) || !is_string($declaration['type'] ?? null)) {
                continue;
            }
            try {
                $validBefore = self::eligible($declaration['post_type'], $declaration['key'], $before) === $declaration['type'];
            } catch (\Throwable $error) {
                continue; // An unrelated already-inactive declaration must not disable CMS authoring.
            }
            if (!$validBefore) {
                continue;
            }
            try {
                $validAfter = self::eligible($declaration['post_type'], $declaration['key'], $after) === $declaration['type'];
            } catch (\Throwable $error) {
                $validAfter = false;
            }
            if (!$validAfter) {
                throw new InvalidArgumentException('CMS edit changes the public metadata contract for ' . $declaration['post_type'] . ':' . $declaration['key'] . '. Reconcile references and explicitly revoke its declaration first.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
        }
    }

    public static function validateType(string $postType, array $patch): void
    {
        $removesPublic = array_key_exists('public', $patch) && $patch['public'] === false;
        $removesFields = array_key_exists('supports', $patch) && (!is_array($patch['supports']) || !in_array('custom-fields', $patch['supports'], true));
        if (!$removesPublic && !$removesFields) {
            return;
        }
        foreach (self::state() as $declaration) {
            if (!is_array($declaration) || ($declaration['post_type'] ?? '') !== $postType || !is_string($declaration['key'] ?? null)) {
                continue;
            }
            try {
                $active = self::eligible($postType, $declaration['key']) === ($declaration['type'] ?? null);
            } catch (\Throwable $error) {
                continue;
            }
            if ($active) {
                throw new InvalidArgumentException('CPT edit invalidates an active public metadata declaration. Reconcile references and explicitly revoke the declaration first.');
            }
        }
    }

    public static function registerMetadata(): void
    {
        if (Dependencies::issues()) {
            return;
        }
        try {
            foreach (self::state() as $id => $declaration) {
                try {
                    $type = self::eligible($declaration['post_type'], $declaration['key']);
                    if ($type !== $declaration['type']) {
                        continue;
                    }
                    register_post_meta($declaration['post_type'], $declaration['key'], [
                        'type' => $type, 'single' => true, 'show_in_rest' => $type === 'array' ? ['schema' => ['type' => 'array', 'items' => ['type' => 'string']]] : true,
                        'auth_callback' => static fn($allowed, $key, $postId): bool => current_user_can('edit_post', $postId),
                    ]);
                    self::$registered[$id] = get_registered_meta_keys('post', $declaration['post_type'])[$declaration['key']];
                } catch (\Throwable $error) {
                    continue;
                }
            }
        } catch (\Throwable $error) {
            return;
        }
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        try {
            $state = self::state();
            $result = NativeResource::document($state, (array) $input);
            $diagnostics = [];
            foreach ($state as $id => $declaration) {
                $actual = get_registered_meta_keys('post', $declaration['post_type'])[$declaration['key']] ?? null;
                $diagnostics[$id] = ['active' => $actual !== null && $actual === (self::$registered[$id] ?? null),
                    'note' => 'Registration is request-local and fail-closed. After policy changes inspect from a fresh request. Native definition changes or another provider may prevent registration.'];
            }
            return $result + ['registration_status' => $diagnostics];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    public static function assertUnreferenced(string $key): void
    {
        global $wpdb;
        $last = 0;
        $count = 0;
        $bytes = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded fresh raw content scan before public field removal.
            $posts = $wpdb->get_results($wpdb->prepare("SELECT ID,post_content FROM {$wpdb->posts} WHERE ID>%d AND post_type NOT IN ('revision','attachment') ORDER BY ID LIMIT 100", $last));
            if ($wpdb->last_error) {
                throw new InvalidArgumentException('Public-field reference scan failed.');
            }
            foreach ($posts as $post) {
                $last = (int) $post->ID;
                $text = $post->post_content . wp_json_encode(get_post_meta($last, 'etch_component_properties', true));
                if (++$count > 10000 || ($bytes += strlen($text)) > 16777216) {
                    throw new InvalidArgumentException('Public-field reference scan exceeds its bounds.');
                }
                if (preg_match('/\.(?:meta|etch)\.' . preg_quote($key, '/') . '(?![a-zA-Z0-9_-])/', $text)) {
                    throw new InvalidArgumentException('Saved dynamic content references this metadata key on post ' . $last . '. Migrate references before revoking.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
                }
            }
        } while (count($posts) === 100);
        if (preg_match('/"' . preg_quote($key, '/') . '"/', wp_json_encode(get_option('etch_loops', [])))) {
            throw new InvalidArgumentException('Native query presets reference this metadata key. Migrate before revoking.');
        }
    }

    public static function manage(mixed $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        try {
            $input = (array) $input;
            if (empty($input['acknowledge_global_effect']) || !in_array($input['action'] ?? '', ['declare', 'revoke'], true)) {
                throw new InvalidArgumentException('Choose declare/revoke and acknowledge public-data effects.');
            }
            $before = self::state();
            NativeResource::expect($before, $input);
            $postType = $input['fields']['post_type'] ?? '';
            $key = $input['fields']['key'] ?? '';
            if (!is_string($postType) || !is_string($key) || array_diff(array_keys($input['fields'] ?? []), ['post_type', 'key'])) {
                throw new InvalidArgumentException('Provide only fields.post_type and fields.key.');
            }
            $id = $postType . ':' . $key;
            $after = $before;
            if ($input['action'] === 'declare') {
                $type = self::eligible($postType, $key);
                $after[$id] = ['post_type' => $postType, 'key' => $key, 'type' => $type];
            } else {
                if (!isset($before[$id])) {
                    throw new InvalidArgumentException('This bridge does not own the declaration.');
                }
                self::assertUnreferenced($key);
                unset($after[$id]);
            }
            if (count($after) > 500) {
                throw new InvalidArgumentException('At most 500 explicit public-field declarations are supported.');
            }
            if (!empty($input['dry_run']) || $before === $after) {
                return ['changed' => false, 'would_change' => $before !== $after, 'revision' => NativeResource::revision($before)];
            }
            $snapshot = NativeResource::snapshot('public_fields', 'declarations', $before);
            NativeResource::expect(self::state(), $input);
            if ($input['action'] === 'revoke') {
                self::assertUnreferenced($key);
            }
            MutationGuard::check();
            $dispatched = true;
            update_option(self::OPTION, $after, false);
            if (self::state() !== $after) {
                throw new InvalidArgumentException('Public-field policy persistence could not be verified.');
            }
            return ['changed' => true, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot, 'registration' => 'Effective on the next WordPress request. Reinspect provider ownership and content before authoring.'];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }
}
