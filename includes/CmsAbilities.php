<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Native Etch definition CRUD; externally registered definitions remain externally owned. */
final class CmsAbilities
{
    private const ROUTES = ['post-types' => '/etch-api/cms/post-type', 'taxonomies' => '/etch-api/cms/taxonomy', 'field-groups' => '/etch-api/cms/field-group'];

    private const POST_ARGS = ['label', 'labels', 'description', 'public', 'publicly_queryable', 'show_ui', 'show_in_rest', 'show_in_nav_menus', 'has_archive', 'hierarchical', 'rest_base', 'rest_namespace', 'menu_icon', 'supports', 'rewrite', 'exclude_from_search', 'show_in_menu', 'show_in_admin_bar', 'can_export', 'delete_with_user', 'menu_position', 'query_var', 'taxonomies'];
    private const TAX_ARGS = ['labels', 'description', 'public', 'hierarchical', 'showUi', 'showInMenu', 'showInNavMenus', 'showInRest', 'showInQuickEdit', 'showInAdminColumn'];
    private const TAX_LABELS = ['pluralName', 'menuName', 'singularName', 'allItems', 'editItem', 'viewItem', 'updateItem', 'addNewItem'];

    public static function register(): void
    {
        NativeResource::register(
            'cms',
            array_replace(NativeResource::common(), ['kind' => ['type' => 'string', 'enum' => array_keys(self::ROUTES)], 'key' => ['type' => 'string', 'maxLength' => 64]]),
            'Inspect native Etch CPT/taxonomy/field-group definitions, mode schema for supported configuration, or mode registered for post-type/taxonomy ownership. Non-public REST types are supported; private/draft record status controls confidentiality. Manage create/update/delete/restore with collection revisions and global acknowledgement. Definition registration becomes effective on a fresh WordPress request; no arbitrary callbacks/capability mappings.',
            [self::class, 'inspect'],
            [self::class, 'manage'],
            [StyleAbilities::class, 'canWrite']
        );
    }

    private static function state(string $kind): array
    {
        if (!isset(self::ROUTES[$kind])) {
            throw new InvalidArgumentException('Choose post-types, taxonomies or field-groups.');
        }
        wp_cache_delete('alloptions', 'options');
        foreach (['etch_cpts', 'etch_taxonomies', 'etch_cfs'] as $option) {
            wp_cache_delete($option, 'options');
        }
        return (array) NativeResource::request('GET', self::ROUTES[$kind]);
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        try {
            $input = (array) $input;
            $kind = $input['kind'] ?? 'post-types';
            $state = self::state($kind);
            if (isset($input['expected_revision'])) {
                NativeResource::expect($state, $input);
            }
            $items = [];
            if (($input['mode'] ?? '') === 'schema') {
                return ['kind' => $kind, 'revision' => NativeResource::revision($state), 'registration_args' => $kind === 'post-types' ? self::POST_ARGS : ($kind === 'taxonomies' ? self::TAX_ARGS : null), 'taxonomy_label_keys' => $kind === 'taxonomies' ? self::TAX_LABELS : null, 'field_types' => $kind === 'field-groups' ? ['text', 'textarea', 'number', 'boolean', 'image', 'date', 'time', 'select', 'checkbox', 'radio'] : null, 'field_properties' => $kind === 'field-groups' ? ['label', 'key', 'type', 'description', 'required', 'options'] : null, 'visibility' => 'Public/frontend flags do not replace native REST or post-status permissions. Etch forces CPT REST registration; confidential content requires private/draft status.', 'registration' => 'Changes apply through native init on a fresh request. Arbitrary callbacks/capability maps are not authored.'];
            }
            if (($input['mode'] ?? '') === 'registered') {
                if ($kind === 'field-groups') {
                    throw new InvalidArgumentException('Use normal/schema modes for native Etch field groups. Registered mode describes post types or taxonomies; external field-group providers require their own verified contracts.');
                }
                foreach ($kind === 'taxonomies' ? get_taxonomies([], 'objects') : get_post_types([], 'objects') as $key => $object) {
                    $items[] = ['key' => $key, 'label' => $object->label, 'public' => $object->public, 'show_in_rest' => $object->show_in_rest, 'rest_base' => $object->rest_base, 'ownership' => isset($state[$key]) ? 'Etch' : 'WordPress/theme/other plugin'];
                }
            } else {
                foreach ($state as $key => $definition) {
                    if (!isset($input['key']) || $input['key'] === (string) $key) {
                        $items[] = ['key' => (string) $key, 'definition' => $definition, 'ownership' => 'Etch'];
                    }
                }
            }
            if (($input['mode'] ?? '') === 'raw' || strlen(wp_json_encode(array_slice($items, (($input['page'] ?? 1) - 1) * 20, 20))) > 131072) {
                $bytes = wp_json_encode($items);
                $page = $input['page'] ?? 1;
                return ['revision' => NativeResource::revision($state), 'encoding' => 'base64', 'content' => base64_encode(substr($bytes, ($page - 1) * 32768, 32768)), 'has_more' => strlen($bytes) > $page * 32768, 'sha256' => hash('sha256', $bytes)];
            }
            return ['revision' => NativeResource::revision($state), 'kind' => $kind] + NativeResource::page($items, $input);
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    public static function manage(mixed $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        try {
            $input = (array) $input;
            if (!StyleAbilities::canWrite() || empty($input['acknowledge_global_effect']) || strlen(wp_json_encode($input)) > 1048576) {
                throw new InvalidArgumentException('CMS writes require global permissions, acknowledgement and at most 1 MiB.');
            }
            $kind = $input['kind'] ?? '';
            $before = self::state($kind);
            NativeResource::expect($before, $input);
            if (count($before) > 1000 || strlen(wp_json_encode($before)) > 1048576) {
                throw new InvalidArgumentException('Native CMS collection exceeds 1000 definitions/1 MiB edit bound.');
            }
            $key = $input['key'] ?? '';
            $action = $input['action'] ?? '';
            if (!in_array($action, ['create', 'update', 'delete', 'restore'], true)) {
                throw new InvalidArgumentException('CMS actions: create, update, delete, restore.');
            }
            if ($action === 'restore') {
                $backup = NativeResource::restore('cms', $input['snapshot_id'] ?? '', $kind . ':' . $key);
                $input['fields'] = $backup;
                $action = isset($before[$key]) ? 'update' : 'create';
            }
            if ($action !== 'create' && !isset($before[$key])) {
                throw new InvalidArgumentException('Native Etch definition not found; external definitions are not overwritten.');
            }
            $fields = array_replace($action === 'update' ? $before[$key] : [], $input['fields'] ?? []);
            if ($action === 'update') {
                $previous = $before[$key];
                $patch = $input['fields'] ?? [];
                if ($kind === 'taxonomies' && isset($patch['args']) && is_array($patch['args'])) {
                    $fields['args'] = array_replace($previous['args'] ?? [], $patch['args']);
                    if (isset($patch['args']['labels']) && is_array($patch['args']['labels'])) {
                        $fields['args']['labels'] = array_replace($previous['args']['labels'] ?? [], $patch['args']['labels']);
                    }
                } elseif ($kind === 'post-types') {
                    foreach (['labels', 'rewrite'] as $nested) {
                        if (is_array($patch[$nested] ?? null) && is_array($previous[$nested] ?? null)) {
                            $fields[$nested] = array_replace($previous[$nested], $patch[$nested]);
                        }
                    }
                }
            }
            if ($kind !== 'field-groups') {
                if (!preg_match('/\A[a-z0-9_-]{1,' . ($kind === 'post-types' ? '20' : '32') . '}\z/', $key) || $kind === 'post-types' && ctype_digit($key)) {
                    throw new InvalidArgumentException('Use native lower-case slug characters within WordPress length bounds. Digit-only CPT keys are skipped by the verified Etch registration service.');
                }
                if ($action === 'create' && (isset($before[$key]) || ($kind === 'post-types' ? post_type_exists($key) : taxonomy_exists($key)))) {
                    throw new InvalidArgumentException('Slug is already owned by a registered/native definition.');
                }
                $patchArgs = $kind === 'post-types' ? ($input['fields'] ?? []) : ($input['fields']['args'] ?? []);
                if (($input['action'] ?? '') === 'restore') {
                    if (array_intersect(array_keys($patchArgs), ['register_meta_box_cb', 'capabilities', 'capability_type', 'map_meta_cap', 'rest_controller_class', 'autosave_rest_controller_class', 'revisions_rest_controller_class', '_builtin', '_edit_link'])) {
                        throw new InvalidArgumentException('Snapshot contains an unverified execution/capability registration contract; recover it through its native owner.');
                    }
                    NativeBlocks::safeValue($patchArgs);
                    $patchArgs = array_intersect_key($patchArgs, array_flip($kind === 'taxonomies' ? self::TAX_ARGS : self::POST_ARGS));
                    if (is_array($patchArgs['rewrite'] ?? null)) {
                        $patchArgs['rewrite'] = array_intersect_key($patchArgs['rewrite'], array_flip(['slug', 'with_front', 'feeds', 'pages', 'ep_mask']));
                    }
                    if ($kind === 'taxonomies' && is_array($patchArgs['labels'] ?? null)) {
                        $patchArgs['labels'] = array_intersect_key($patchArgs['labels'], array_flip(self::TAX_LABELS));
                    }
                }
                self::args($patchArgs, $kind === 'taxonomies');
                if ($kind === 'post-types') {
                    PublicFields::validateType($key, $patchArgs);
                }
                if ($kind === 'post-types' && $action !== 'delete') {
                    self::restCollection($key, $fields, $before);
                }
                $args = $kind === 'post-types' ? $fields : ($fields['args'] ?? []);
                if ($action !== 'delete' && (!isset($args['public']) || !is_bool($args['public']) || $kind === 'post-types' && empty($args['show_in_rest']))) {
                    throw new InvalidArgumentException('Authored CMS types require explicit public true/false and REST enablement. Etch forces CPT REST registration; false would be misleading.');
                }
                $payload = ['id' => $key, 'args' => $args];
                if ($kind === 'taxonomies') {
                    if (array_diff(array_keys($fields), ['args', 'object_types'])) {
                        throw new InvalidArgumentException('Native taxonomy writer cannot preserve unknown outer definition fields; write refused.');
                    }
                    $payload['objectTypes'] = $fields['object_types'] ?? [];
                    if (count($payload['objectTypes']) > 20 || !$payload['objectTypes']) {
                        throw new InvalidArgumentException('Taxonomy needs 1–20 existing supported REST post types.');
                    }
                    $nativeValidator = new \Etch\Services\TaxonomiesService();
                    $nativeError = $nativeValidator->validate_taxonomy_input($key, $args, $payload['objectTypes']);
                    if (is_wp_error($nativeError)) {
                        throw new InvalidArgumentException($nativeError->get_error_message());
                    }
                    foreach ($payload['objectTypes'] as $type) {
                        if (!is_string($type) || !ContentAbilities::supportsType($type)) {
                            throw new InvalidArgumentException('Taxonomy assignment requires an existing supported REST post type.');
                        }
                    }
                }
            } else {
                if (array_diff(array_keys($input['fields'] ?? []), ['label', 'description', 'fields', 'assigned_to'])) {
                    throw new InvalidArgumentException('Unknown authored field-group fields. Existing unknown fields are preserved.');
                }
                if (isset($input['fields']['fields']) && is_array($input['fields']['fields'])) {
                    $oldFields = array_column($before[$key]['fields'] ?? [], null, 'key');
                    $merged = [];
                    foreach ($input['fields']['fields'] as $field) {
                        if (!is_array($field)) {
                            throw new InvalidArgumentException('Native field definitions must be objects.');
                        }
                        $old = $oldFields[$field['key'] ?? ''] ?? [];
                        foreach (array_diff(array_keys($field), ['label', 'key', 'type', 'description', 'required', 'options']) as $property) {
                            if (($input['action'] ?? '') !== 'restore' && (!array_key_exists($property, $old) || $old[$property] !== $field[$property])) {
                                throw new InvalidArgumentException('Unknown field properties may be preserved but not newly authored.');
                            }
                        }
                        $merged[] = array_replace($old, $field);
                    }
                    $fields['fields'] = $merged;
                }
                $payload = $fields;
                if ($action !== 'delete') {
                    self::group($fields);
                    if ($action === 'update') {
                        self::fieldChanges($before[$key], $fields);
                    }
                }
            }
            if ($kind === 'field-groups') {
                $prospective = $before;
                if ($action === 'delete') {
                    unset($prospective[$key]);
                } else {
                    $prospective[$key ?: '__proposed_group__'] = $payload;
                }
                PublicFields::validateGroups($before, $prospective);
            }
            if ($action === 'delete') {
                self::unused($kind, $key, $before[$key]);
            }
            $method = $action === 'create' ? 'POST' : ($action === 'delete' ? 'DELETE' : 'PUT');
            $route = self::ROUTES[$kind] . ($action === 'create' ? '' : '/' . rawurlencode($key));
            if (wp_json_encode(json_decode(wp_json_encode($payload), true)) !== wp_json_encode($payload)) {
                throw new InvalidArgumentException('Native decoding would alter unknown object data; write refused.');
            }
            $effects = self::effects($kind, $key, $fields);
            NativeResource::prepare($method, $route, $payload);
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'revision' => NativeResource::revision($before), 'effects' => $effects];
            }
            NativeResource::expect(self::state($kind), $input);
            $snapshot = NativeResource::snapshot('cms', $kind . ':' . $key, $before[$key] ?? []);
            NativeResource::expect(self::state($kind), $input);
            if ($kind === 'field-groups') {
                PublicFields::validateGroups($before, $prospective);
                if ($action === 'update') {
                    self::fieldChanges($before[$key], $fields);
                }
            } elseif ($kind === 'post-types') {
                PublicFields::validateType($key, $patchArgs);
            }
            if ($action === 'delete') {
                self::unused($kind, $key, $before[$key]);
            }
            $dispatched = true;
            $result = NativeResource::request($method, $route, $payload);
            $actualKey = $kind === 'field-groups' && $action === 'create' ? ($result['id'] ?? '') : $key;
            $after = self::state($kind);
            if ($action === 'delete' ? isset($after[$key]) : !isset($after[$actualKey])) {
                throw new InvalidArgumentException('Native definition persistence could not be verified.');
            }
            if ($action !== 'delete') {
                $expected = $kind === 'taxonomies' ? ['args' => $payload['args'], 'object_types' => $payload['objectTypes']] : ($kind === 'post-types' ? $payload['args'] : $payload);
                if ($kind === 'post-types' && $action === 'create') {
                    $expected['rest_base'] ??= $key;
                }
                if ($after[$actualKey] !== $expected) {
                    throw new InvalidArgumentException('Native definition save transformed authored or unknown data.');
                }
            }
            if ($kind === 'taxonomies' && class_exists(\Etch\Services\CustomPostTypeService::class)) {
                (new \Etch\Services\CustomPostTypeService())->set_etch_transient();
            }
            foreach ($before as $other => $definition) {
                if ((string) $other !== $key && ($after[$other] ?? null) !== $definition) {
                    throw new InvalidArgumentException('Native persistence transformed an unrelated definition.');
                }
            }
            return ['key' => $actualKey, 'changed' => true, 'effects' => $effects, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot,
                'registration' => 'Inspect on a fresh request; native init registers definitions and schedules rewrite flushing.', 'recovery' => 'Deleted field-group recreation receives a new native ID; reconcile native field markers/references. Existing record updates preserve IDs.'];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }

    private static function effects(string $kind, string $key, array $fields): array
    {
        $result = ['registration_changes' => 'Native registration and rewrite flushing take effect on a fresh request.'];
        if ($kind === 'post-types') {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count all affected records including nonpublished statuses.
            $counts = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS total, SUM(post_status='publish') AS published FROM {$wpdb->posts} WHERE post_type=%s", $key), ARRAY_A);
            if ($wpdb->last_error || !$counts) {
                throw new InvalidArgumentException('Affected content counts could not be verified.');
            }
            $result += ['existing_records' => (int) $counts['total'], 'publish_status_records' => (int) $counts['published'], 'public_flag' => $fields['public'] ?? null, 'rest_collection' => '/' . ($fields['rest_namespace'] ?? 'wp/v2') . '/' . ($fields['rest_base'] ?? $key), 'visibility' => 'WordPress REST can expose publish-status records independently of public:false. Use private/draft post statuses for confidential content.'];
        } elseif ($kind === 'taxonomies') {
            $result['visibility'] = 'Native REST-enabled taxonomy terms can be publicly readable independently of the frontend public flag.';
        }
        return $result;
    }

    private static function args(array $args, bool $taxonomy = false): void
    {
        if (array_diff(array_keys($args), $taxonomy ? self::TAX_ARGS : self::POST_ARGS)) {
            throw new InvalidArgumentException('Unsupported registration arguments; callbacks, capability mappings and executable handlers are not authored.');
        }
        foreach ($args as $key => $value) {
            if (in_array($key, ['label', 'description', 'rest_base', 'rest_namespace', 'menu_icon'], true) && (!is_string($value) || strlen($value) > 2000 || sanitize_text_field($value) !== $value)) {
                throw new InvalidArgumentException('Registration labels/strings must be bounded plain text.');
            }
            if ($key === 'has_archive' && !is_bool($value) && (!is_string($value) || strlen($value) > 200 || !preg_match('@\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z@', $value))) {
                throw new InvalidArgumentException('has_archive is a boolean or native slug.');
            }
            if ($key === 'labels' && (!is_array($value) || count($value) > 50 || array_filter($value, static fn($label): bool => !is_string($label) || sanitize_text_field($label) !== $label))) {
                throw new InvalidArgumentException('Labels must be a native map of plain strings.');
            }
            if (in_array($key, ['public', 'publicly_queryable', 'show_ui', 'show_in_rest', 'show_in_nav_menus', 'hierarchical', 'showUi', 'showInMenu', 'showInNavMenus', 'showInRest', 'showInQuickEdit', 'showInAdminColumn', 'exclude_from_search', 'show_in_admin_bar', 'can_export'], true) && !is_bool($value)) {
                throw new InvalidArgumentException('Native flags must be booleans.');
            }
        }
        if ($taxonomy && isset($args['labels']) && array_diff(array_keys($args['labels']), self::TAX_LABELS)) {
            throw new InvalidArgumentException('Use the native Etch taxonomy label mapping; other labels are not applied by the verified runtime.');
        }
        NativeBlocks::safeValue($args);
        if (isset($args['supports']) && (!is_array($args['supports']) || !array_is_list($args['supports']) || array_filter($args['supports'], static fn($feature): bool => !is_string($feature)) || array_diff($args['supports'], ['title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'custom-fields', 'page-attributes', 'author', 'comments', 'trackbacks', 'post-formats', 'autosave']))) {
            throw new InvalidArgumentException('Unsupported native post type feature.');
        }
        if (isset($args['menu_position']) && (!is_int($args['menu_position']) || $args['menu_position'] < 0 || $args['menu_position'] > 100000)) {
            throw new InvalidArgumentException('Native menu_position must be a bounded nonnegative integer.');
        }
        if (array_key_exists('delete_with_user', $args) && $args['delete_with_user'] !== null && !is_bool($args['delete_with_user'])) {
            throw new InvalidArgumentException('Native delete_with_user is a boolean or null.');
        }
        if (isset($args['show_in_menu']) && !is_bool($args['show_in_menu']) && (!is_string($args['show_in_menu']) || strlen($args['show_in_menu']) > 200 || preg_match('/[\x00-\x20<>]/', $args['show_in_menu']))) {
            throw new InvalidArgumentException('Native show_in_menu is a boolean or bounded parent menu slug.');
        }
        if (isset($args['query_var']) && !is_bool($args['query_var']) && (!is_string($args['query_var']) || strlen($args['query_var']) > 64 || sanitize_key($args['query_var']) !== $args['query_var'])) {
            throw new InvalidArgumentException('Native query_var is a boolean or canonical key.');
        }
        if (isset($args['taxonomies'])) {
            if (!is_array($args['taxonomies']) || !array_is_list($args['taxonomies']) || count($args['taxonomies']) > 20) {
                throw new InvalidArgumentException('Use at most 20 registered native taxonomy identifiers.');
            }
            foreach ($args['taxonomies'] as $name) {
                if (!is_string($name) || !ContentAbilities::supportsType($name, true)) {
                    throw new InvalidArgumentException('CPT taxonomy associations require existing supported native taxonomies.');
                }
            }
        }
        if (is_array($args['rewrite'] ?? null)) {
            foreach ($args['rewrite'] as $key => $value) {
                $valid = $key === 'slug' ? is_string($value) && strlen($value) <= 200 && preg_match('@\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z@', $value) : ($key === 'ep_mask' ? is_int($value) && $value >= 0 && ($value & ~EP_ALL) === 0 : is_bool($value));
                if (!$valid) {
                    throw new InvalidArgumentException('Use native safe rewrite slugs, boolean flags and supported endpoint masks.');
                }
            }
        }
        if (isset($args['rewrite']) && !is_bool($args['rewrite']) && (!is_array($args['rewrite']) || array_diff(array_keys($args['rewrite']), ['slug', 'with_front', 'feeds', 'pages', 'ep_mask']))) {
            throw new InvalidArgumentException('CPT rewrite supports native boolean or slug/with_front/feeds/pages/ep_mask fields; use the CPT hierarchical flag, not an invented rewrite hierarchy field.');
        }
    }

    private static function restCollection(string $key, array $args, array $definitions): void
    {
        $namespace = $args['rest_namespace'] ?? 'wp/v2';
        $base = $args['rest_base'] ?? $key;
        if (!is_string($namespace) || strlen($namespace) > 100 || !preg_match('@\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z@', $namespace) || !is_string($base) || strlen($base) > 64 || !preg_match('/\A[a-z0-9_-]+\z/', $base)) {
            throw new InvalidArgumentException('Use native safe REST namespace segments and a canonical REST base.');
        }
        $route = '/' . $namespace . '/' . $base;
        $protected = '/' . trim((string) get_option('etchwp_mcp_service_route', 'mcp/mcp-adapter-default-server'), '/');
        if ($route === $protected || $namespace === 'etch-api' || str_starts_with($namespace, 'etch-api/') || $namespace === 'mcp' || str_starts_with($namespace, 'mcp/') || $namespace === 'etchwp-mcp-oauth' || str_starts_with($namespace, 'etchwp-mcp-oauth/')) {
            throw new InvalidArgumentException('CMS registration cannot replace native Etch/MCP/OAuth service routes.');
        }
        foreach ($definitions as $other => $definition) {
            if ((string) $other !== $key && strcasecmp('/' . ($definition['rest_namespace'] ?? 'wp/v2') . '/' . ($definition['rest_base'] ?? $other), $route) === 0) {
                throw new InvalidArgumentException('Another saved Etch CPT owns this REST collection, including pending registrations.');
            }
        }
        if ($namespace === 'wp/v2' && isset(get_option('etch_taxonomies', [])[$base])) {
            throw new InvalidArgumentException('A saved native taxonomy owns this REST collection.');
        }
        $controller = get_post_type_object($key)?->get_rest_controller();
        foreach (rest_get_server()->get_routes() as $pattern => $handlers) {
            if (!preg_match('@^' . $pattern . '$@i', $route)) {
                continue;
            }
            foreach ($handlers as $handler) {
                if (isset($handler['methods']) && (!is_array($handler['callback'] ?? null) || $handler['callback'][0] !== $controller)) {
                    throw new InvalidArgumentException('The requested REST collection is already owned by WordPress or another provider.');
                }
            }
        }
    }

    private static function group(array $group): void
    {
        NativeBlocks::safeValue(array_intersect_key($group, array_flip(['label', 'description', 'assigned_to'])));
        if (!is_string($group['label'] ?? null) || !is_array($group['fields'] ?? null) || !array_is_list($group['fields']) || count($group['fields']) > 100) {
            throw new InvalidArgumentException('Groups require a label and at most 100 native fields.');
        }
        $assignment = $group['assigned_to'] ?? [];
        $scope = isset($assignment['post_types']) ? 'post_types' : 'post_ids';
        if (!in_array($assignment['op'] ?? '', ['isIn', 'isNotIn'], true) || !is_array($assignment[$scope] ?? null) || !$assignment[$scope] || count($assignment[$scope]) > 1000 || array_diff(array_keys($assignment), ['op', $scope])) {
            throw new InvalidArgumentException('Use one bounded native post_types or post_ids inclusion/exclusion assignment. Taxonomy assignments are not implemented by Etch 1.9.2 runtime.');
        }
        foreach ($assignment[$scope] as $value) {
            if ($scope === 'post_types') {
                if (!is_string($value) || !ContentAbilities::supportsType($value)) {
                    throw new InvalidArgumentException('Field assignments require existing supported REST post types.');
                }
            } else {
                $post = is_int($value) ? get_post($value) : null;
                if (!$post || !ContentAbilities::supportsType($post->post_type) || !current_user_can('edit_post', $value)) {
                    throw new InvalidArgumentException('Post-ID assignments require authorized supported content.');
                }
            }
        }
        $keys = [];
        foreach ($group['fields'] as $field) {
            NativeBlocks::safeValue(array_intersect_key($field, array_flip(['label', 'key', 'type', 'description', 'required', 'options'])));
            if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $field['key'] ?? '') || isset($keys[$field['key']]) || !is_string($field['label'] ?? null) || !in_array($field['type'] ?? '', ['text', 'textarea', 'number', 'boolean', 'image', 'date', 'time', 'select', 'checkbox', 'radio'], true)) {
                throw new InvalidArgumentException('Use unique native field keys, types and verified field definition properties.');
            }
            foreach (['label' => 2000, 'description' => 4000, 'options' => 32768] as $property => $limit) {
                if (isset($field[$property]) && (!is_string($field[$property]) || strlen($field[$property]) > $limit)) {
                    throw new InvalidArgumentException('Native field labels/descriptions/options require bounded strings.');
                }
            }
            if (isset($field['required']) && !is_bool($field['required'])) {
                throw new InvalidArgumentException('Native required is a boolean, not a truthy string.');
            }
            $keys[$field['key']] = true;
        }
    }

    private static function fieldChanges(array $before, array $after): void
    {
        global $wpdb;
        $new = array_column($after['fields'] ?? [], 'type', 'key');
        foreach ($before['fields'] ?? [] as $field) {
            if (($new[$field['key']] ?? null) === $field['type']) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check existing field values and ownership markers before schema mutation.
            $stored = $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s) LIMIT 1", $field['key'], '_' . $field['key']));
            if ($wpdb->last_error || $stored) {
                throw new InvalidArgumentException('Field has stored values or ownership markers; clear/migrate them before removing or changing its type.');
            }
            PublicFields::assertUnreferenced($field['key']);
        }
    }

    private static function unused(string $kind, string $key, array $definition): void
    {
        global $wpdb;
        if ($kind === 'post-types') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count current records before removing post type.
            $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=%s", $key));
            if ($wpdb->last_error || $count === null) {
                throw new InvalidArgumentException('Post type content count could not be verified.');
            }
            $references = wp_json_encode([get_option('etch_cfs', []), get_option('etch_loops', []), get_option('etch_taxonomies', [])]);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check native template naming references before post type deletion.
            $template = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type='wp_template' AND (post_name=%s OR post_name=%s OR post_name LIKE %s) LIMIT 1", 'single-' . $key, 'archive-' . $key, $wpdb->esc_like('single-' . $key . '-') . '%'));
            if ($wpdb->last_error || $references === false) {
                throw new InvalidArgumentException('Post type references could not be verified.');
            }
            if ($count || str_contains($references, '"' . $key . '"') || $template) {
                throw new InvalidArgumentException('Post type has content, field/query/template references. Migrate before deletion.');
            }
        } elseif ($kind === 'taxonomies') {
            $terms = get_terms(['taxonomy' => $key, 'hide_empty' => false, 'number' => 1]);
            if (is_wp_error($terms)) {
                throw new InvalidArgumentException('Taxonomy references could not be verified.');
            }
            if ($terms || str_contains(wp_json_encode(get_option('etch_loops', [])), '"' . $key . '"')) {
                throw new InvalidArgumentException('Taxonomy has terms/query references; migrate before deletion.');
            }
        } else {
            foreach ($definition['fields'] ?? [] as $field) {
                PublicFields::assertUnreferenced($field['key']);
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check field values and ownership markers before field group deletion.
                $stored = $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s,%s) OR meta_value=%s LIMIT 1", $field['key'], '_' . $field['key'], 'etch_field_group_' . $key));
                if ($wpdb->last_error || $stored) {
                    throw new InvalidArgumentException('Field group has saved values; migrate them before deletion.');
                }
            }
        }
    }
}
