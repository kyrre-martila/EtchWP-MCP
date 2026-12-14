<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** Native core REST content/term CRUD and verified Etch field-value endpoints. */
final class ContentAbilities
{
    public static function register(): void
    {
        NativeResource::register(
            'content',
            array_replace(NativeResource::common(), ['post_type' => ['type' => 'string', 'maxLength' => 20], 'statuses' => ['type' => 'array', 'maxItems' => 6, 'items' => ['type' => 'string', 'enum' => ['publish', 'draft', 'pending', 'private', 'future', 'trash']]], 'taxonomy' => ['type' => 'string', 'maxLength' => 32],
            'keys' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => '^[a-zA-Z0-9_-]{1,64}$']], 'values' => ['type' => 'object'], 'operations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['type' => 'object']]]),
            'Native WordPress posts/CPTs and terms; modes document/list/values/block-types/native-meta/user-meta. Manage create/update/trash/restore/values/clear_values (explicit keys)/terms (non-REST fields.terms map) and term create/update; native-meta/clear-native-meta/restore-native-meta for single metadata accessible through native WordPress key permissions. Pages use existing page abilities. Non-REST taxonomy terms use authenticated native WordPress APIs without enabling REST. Terms have no native trash: deletion is intentionally refused. Etch field values preserve native field assignments/types.',
            [self::class, 'inspect'],
            [self::class, 'manage'],
            [self::class, 'canAccess']
        );
    }

    public static function canAccess(mixed $input): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }
        $input = (array) $input;
        if (($input['mode'] ?? '') === 'user-meta') {
            return !empty($input['id']) && current_user_can('edit_user', (int) $input['id']);
        }
        $taxonomy = isset($input['taxonomy']);
        $name = $input['taxonomy'] ?? $input['post_type'] ?? 'post';
        $object = $taxonomy ? get_taxonomy($name) : get_post_type_object($name);
        if (!$object) {
            return false;
        }
        if ($taxonomy) {
            if (($input['action'] ?? '') === 'create') {
                return $object->show_in_rest || current_user_can($object->cap->manage_terms) && current_user_can($object->cap->edit_terms);
            }
            return isset($input['id']) ? current_user_can('edit_term', $input['id']) : current_user_can($object->show_in_rest ? $object->cap->edit_terms : $object->cap->manage_terms);
        }
        if (($input['action'] ?? '') === 'create') {
            return current_user_can($object->cap->create_posts) && ($object->show_in_rest || current_user_can($object->cap->edit_posts));
        }
        if (isset($input['id'])) {
            return get_post_type($input['id']) === $name && current_user_can('edit_post', $input['id']);
        }
        return current_user_can($object->cap->edit_posts);
    }

    public static function supportsType(string $name, bool $taxonomy = false): bool
    {
        $object = $taxonomy ? get_taxonomy($name) : get_post_type_object($name);
        if (!$object) {
            return false;
        }
        if ($taxonomy) {
            return !in_array($name, ['nav_menu', 'link_category', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category'], true);
        }
        return !in_array($name, ['attachment', 'revision', 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'custom_css', 'customize_changeset', 'user_request', 'oembed_cache'], true) && (empty($object->_builtin) || in_array($name, ['post', 'page'], true));
    }

    private static function route(array $input): string
    {
        $name = $input['taxonomy'] ?? $input['post_type'] ?? 'post';
        $object = isset($input['taxonomy']) ? get_taxonomy($name) : get_post_type_object($name);
        if (!$object || !self::supportsType($name, isset($input['taxonomy']))) {
            throw new InvalidArgumentException('Choose an existing registered content type/taxonomy. Native layout/navigation/media/internal records require their dedicated abilities. Inspect CMS mode registered first.');
        }
        if (!isset($input['taxonomy']) && !$object->show_in_rest) {
            return '/native-posts/' . $name;
        }
        $route = '/' . ($object->rest_namespace ?: 'wp/v2') . '/' . ($object->rest_base ?: $name);
        $controller = $object->get_rest_controller();
        $owned = false;
        foreach (rest_get_server()->get_routes()[$route] ?? [] as $handler) {
            if (!empty($handler['methods']['GET'])) {
                $owned = is_array($handler['callback'] ?? null) && $handler['callback'][0] === $controller;
                break;
            }
        }
        if (!$owned) {
            throw new InvalidArgumentException('Native REST collection ownership cannot be verified for this registered type. Use its provider ability or resolve the route collision first.');
        }
        return $route;
    }

    private static function document(array $input): array
    {
        $route = self::route($input);
        if (!str_starts_with($route, '/native-posts/')) {
            return (array) NativeResource::request('GET', $route . '/' . ($input['id'] ?? 0), ['context' => 'edit']);
        }
        $post = get_post((int) ($input['id'] ?? 0));
        if (empty($input['id']) || !$post || $post->post_type !== ($input['post_type'] ?? 'post') || !current_user_can('edit_post', $post->ID)) {
            throw new InvalidArgumentException('WordPress denied edit-context access to the post.');
        }
        return ['id' => $post->ID, 'type' => $post->post_type, 'status' => $post->post_status, 'slug' => $post->post_name,
            'title' => ['raw' => $post->post_title], 'content' => ['raw' => $post->post_content], 'excerpt' => ['raw' => $post->post_excerpt],
            'date' => ($date = get_post_datetime($post, 'date')) ? $date->format('Y-m-d\TH:i:s') : null, 'parent' => $post->post_parent,
            'menu_order' => $post->menu_order, 'featured_media' => get_post_thumbnail_id($post) ?: 0];
    }

    private static function state(array $input): array
    {
        $id = (int) ($input['id'] ?? 0);
        if (!isset($input['taxonomy'])) {
            clean_post_cache($id);
            wp_cache_delete($id, 'post_meta');
        }
        $document = self::document($input);
        $meta = [];
        if (!isset($input['taxonomy']) && function_exists('wp_post_revision_meta_keys')) {
            foreach (wp_post_revision_meta_keys($input['post_type'] ?? 'post') as $key) {
                $meta[$key] = get_post_meta($id, $key, false);
            }
        }
        $values = isset($input['taxonomy']) ? null : self::values($id);
        $fieldOwnership = [];
        foreach ($values['groups'] ?? [] as $group) {
            foreach ($group['fields'] ?? [] as $field) {
                $fieldOwnership[$field['key']] = get_post_meta($id, '_' . $field['key'], false);
            }
        }
        $relationships = [];
        if (!isset($input['taxonomy'])) {
            foreach (get_object_taxonomies($input['post_type'] ?? 'post') as $taxonomy) {
                $terms = wp_get_object_terms($id, $taxonomy, ['fields' => 'ids', 'orderby' => 'term_id']);
                if (is_wp_error($terms)) {
                    throw new InvalidArgumentException('Native content term fingerprint could not be established.');
                }
                $relationships[$taxonomy] = $terms;
            }
        }
        // Hidden provider values affect conflicts without being disclosed to inspection clients.
        return ['document' => $document, 'values' => $values, 'revision_meta_fingerprint' => self::opaque($meta), 'field_ownership_fingerprint' => self::opaque($fieldOwnership), 'term_relationship_fingerprint' => self::opaque($relationships)];
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        try {
            $input = (array) $input;
            if (in_array($input['mode'] ?? '', ['revision', 'revisions'], true)) {
                throw new InvalidArgumentException('Use the native WordPress editor for historical revisions.');
            }
            if (in_array($input['mode'] ?? '', ['native-meta', 'user-meta'], true)) {
                return self::nativeMetaState($input);
            }
            if (isset($input['taxonomy']) && ($taxonomy = get_taxonomy($input['taxonomy'])) && !$taxonomy->show_in_rest) {
                return NativeTerms::inspect($input);
            }
            $route = self::route($input);
            if (($input['mode'] ?? '') === 'block-types') {
                return CoreBlocks::catalogue();
            }
            if (!isset($input['id'])) {
                if (str_starts_with($route, '/native-posts/')) {
                    $type = get_post_type_object($input['post_type']);
                    $page = $input['page'] ?? 1;
                    $args = ['post_type' => $type->name, 'post_status' => $input['statuses'] ?? ['publish'],
                        's' => $input['search'] ?? '', 'posts_per_page' => 20, 'paged' => $page, 'orderby' => 'ID', 'fields' => 'ids'];
                    if (!current_user_can($type->cap->edit_others_posts)) {
                        $args['author'] = get_current_user_id();
                    }
                    $query = new \WP_Query($args);
                    $items = [];
                    foreach ($query->posts as $id) {
                        if (get_post_type($id) === $type->name && current_user_can('edit_post', $id)) {
                            $post = get_post($id);
                            $items[] = ['id' => $id, 'type' => $post->post_type, 'status' => $post->post_status, 'title' => ['raw' => $post->post_title], 'slug' => $post->post_name];
                        }
                    }
                    return ['items' => $items, 'page' => $page, 'per_page' => 20, 'has_more' => $page < $query->max_num_pages];
                }
                return NativeResource::collection($route, $input, isset($input['taxonomy']) ? [] : ['status' => $input['statuses'] ?? ['publish']]);
            }
            $state = self::state($input);
            if (isset($input['expected_revision'])) {
                NativeResource::expect($state, $input);
            }
            if (strlen(wp_json_encode($state)) > 131072) {
                $bytes = wp_json_encode($state);
                return ['revision' => NativeResource::revision($state), 'encoding' => 'base64', 'content' => base64_encode(substr($bytes, (($input['page'] ?? 1) - 1) * 32768, 32768)), 'has_more' => strlen($bytes) > ($input['page'] ?? 1) * 32768, 'sha256' => hash('sha256', $bytes)];
            }
            return $state + ['revision' => NativeResource::revision($state)];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    /** Discover registered metadata only; never enumerate arbitrary internal database keys. */
    private static function nativeMetaState(array $input): array
    {
        $id = (int) ($input['id'] ?? 0);
        $kind = isset($input['taxonomy']) ? 'term' : (($input['mode'] ?? '') === 'user-meta' ? 'user' : 'post');
        $type = $input['taxonomy'] ?? ($kind === 'user' ? '' : ($input['post_type'] ?? 'post'));
        $valid = $id && match ($kind) {
            'term' => get_term($id, $type) instanceof \WP_Term && self::supportsType($type, true),
            'user' => (bool) get_userdata($id),
            'post' => get_post_type($id) === $type && self::supportsType($type),
        };
        if (!$valid || !current_user_can('edit_' . $kind, $id)) {
            throw new InvalidArgumentException('Native content object permission denied.');
        }
        $hasRestMeta = match ($kind) {
            'post' => get_post_type_object($type)->show_in_rest,
            'term' => get_taxonomy($type)->show_in_rest,
            'user' => true,
        };
        wp_cache_delete($id, $kind . '_meta');
        $definitions = array_replace(get_registered_meta_keys($kind), get_registered_meta_keys($kind, $type));
        $keys = $input['keys'] ?? [];
        if ($kind !== 'user' && $keys) {
            foreach ($keys as $key) {
                $definitions[$key] ??= ['type' => 'string', 'single' => true, 'description' => ''];
            }
            $definitions = array_intersect_key($definitions, array_flip($keys));
        }
        $items = [];
        foreach ($definitions as $key => $definition) {
            if (!current_user_can('edit_' . $kind . '_meta', $id, $key) || !empty($definition['show_in_rest']) && $hasRestMeta) {
                continue;
            }
            // Native edit_post_meta capability is the authorization boundary.
            if (str_starts_with($key, '_wp_') || str_starts_with($key, '_edit_') || $key === '_thumbnail_id' || ($kind === 'user' && (in_array($key, ['session_tokens', '_application_passwords', 'user_pass', 'user_activation_key', 'capabilities', 'user_level'], true) || preg_match('/(?:capabilities|user_level)$/', $key)))) {
                continue;
            }
            $items[$key] = [
                'type' => $definition['type'],
                'single' => $definition['single'],
                'description' => $definition['description'] ?? '',
                'values' => metadata_exists($kind, $id, $key) ? get_metadata($kind, $id, $key, false) : [],
            ];
        }
        ksort($items);
        $state = ['id' => $id, 'post_type' => $type, 'meta_type' => $kind, 'meta' => $items];
        if (strlen(wp_json_encode($state)) > 131072) {
            throw new InvalidArgumentException('Native metadata exceeds the inspection bound.');
        }
        return $state + ['revision' => self::opaque($state)];
    }

    private static function manageNativeMeta(array $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        try {
            $before = self::nativeMetaState($input);
            if (!hash_equals($before['revision'], $input['expected_revision'] ?? '')) {
                throw new NativeRevisionConflict($before['revision']);
            }
            $id = $before['id'];
            $type = $before['post_type'];
            $kind = $before['meta_type'];
            $clear = $input['action'] === 'clear-native-meta';
            if ($clear && (empty($input['keys']) || !is_array($input['keys']))) {
                throw new InvalidArgumentException('Select explicit metadata keys to clear.');
            }
            $values = $clear ? array_fill_keys($input['keys'] ?? [], null) : ($input['values'] ?? []);
            $restore = $input['action'] === 'restore-native-meta';
            if ($restore) {
                $backup = NativeResource::restore('native-' . $kind . '-meta', $input['snapshot_id'] ?? '', $type . '/' . $id);
                $values = [];
                foreach ($backup as $key => $definition) {
                    $values[$key] = $definition['values'][0] ?? null;
                }
            }
            if (!$values || count($values) > 100 || strlen(wp_json_encode($values)) > 65536) {
                throw new InvalidArgumentException('Select one to 100 registered metadata keys within 64 KiB.');
            }
            foreach ($values as $key => $value) {
                $definition = $before['meta'][$key] ?? null;
                if (!$definition || !$definition['single'] || count($definition['values']) > 1 || !current_user_can(($clear || $restore && $value === null) ? 'delete_' . $kind . '_meta' : 'edit_' . $kind . '_meta', $id, $key)) {
                    throw new InvalidArgumentException('Metadata key is not authorized or is not single-valued.');
                }
                if ($restore && $value !== null) {
                    $values[$key] = $value = match ($definition['type']) {
                        'integer' => (int) $value,
                        'number' => (float) $value,
                        'boolean' => (bool) $value,
                        default => $value,
                    };
                }
                if (!$clear && !($restore && $value === null)) {
                    $valid = match ($definition['type']) {
                        'string' => is_string($value),
                        'integer' => is_int($value),
                        'number' => is_int($value) || is_float($value),
                        'boolean' => is_bool($value),
                        'array' => is_array($value) && array_is_list($value),
                        'object' => is_array($value) && !array_is_list($value),
                        default => false,
                    };
                    if (!$valid) {
                        throw new InvalidArgumentException('Value does not match registered metadata type.');
                    }
                }
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'revision' => $before['revision']];
            }
            $snapshot = NativeResource::snapshot('native-' . $kind . '-meta', $type . '/' . $id, array_intersect_key($before['meta'], $values));
            if (self::nativeMetaState($input)['revision'] !== $before['revision']) {
                throw new InvalidArgumentException('Metadata changed before save; reinspect.');
            }
            foreach ($values as $key => $value) {
                if (!current_user_can('edit_' . $kind, $id) || !current_user_can(($clear || $restore && $value === null) ? 'delete_' . $kind . '_meta' : 'edit_' . $kind . '_meta', $id, $key)) {
                    throw new InvalidArgumentException('Metadata permissions changed before save.');
                }
                MutationGuard::check();
                $dispatched = true;
                if ($clear || $restore && $value === null) {
                    delete_metadata($kind, $id, $key);
                    if (metadata_exists($kind, $id, $key)) {
                        throw new InvalidArgumentException('Native metadata deletion failed.');
                    }
                } else {
                    $normalized = sanitize_meta($key, $value, $kind, $type);
                    $expected = is_scalar($normalized) ? (string) $normalized : $normalized;
                    if ($normalized === null || is_object($normalized)) {
                        throw new InvalidArgumentException('Unsupported normalized metadata representation.');
                    }
                    update_metadata($kind, $id, $key, wp_slash($value));
                    if (!metadata_exists($kind, $id, $key) || get_metadata($kind, $id, $key, true) !== $expected) {
                        throw new InvalidArgumentException('Native metadata save could not be verified.');
                    }
                }
            }
            return ['id' => $id, 'changed' => true, 'snapshot_id' => $snapshot, 'revision' => self::nativeMetaState($input)['revision']];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }

    private static function values(int $id): mixed
    {
        // This optional Etch feature does not disable core content CRUD.
        if (Dependencies::issues() || !class_exists(\Etch\CustomFields\CustomFieldService::class)) {
            return null;
        }
        $route = '/etch-api/cms/post/' . $id . '/field-values';
        if (EtchGateway::permission(new \WP_REST_Request('GET', $route))) {
            return null;
        }
        return NativeResource::request('GET', $route);
    }

    public static function manage(mixed $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        try {
            $input = (array) $input;
            if (strlen(wp_json_encode($input)) > 1048576) {
                throw new InvalidArgumentException('Content requests are bounded to 1 MiB.');
            }
            if (($input['mode'] ?? '') === 'user-meta' && (isset($input['taxonomy']) || !in_array($input['action'] ?? '', ['native-meta', 'clear-native-meta', 'restore-native-meta'], true))) {
                throw new InvalidArgumentException('User metadata mode supports only native metadata actions.');
            }
            $action = $input['action'] ?? '';
            if (in_array($action, ['native-meta', 'clear-native-meta', 'restore-native-meta'], true)) {
                return self::manageNativeMeta($input);
            }
            if (isset($input['taxonomy']) && ($taxonomy = get_taxonomy($input['taxonomy'])) && !$taxonomy->show_in_rest) {
                return NativeTerms::manage($input);
            }
            $term = isset($input['taxonomy']);
            if (!$term && ($input['post_type'] ?? 'post') === 'page' && $action !== 'terms') {
                throw new InvalidArgumentException('Use manage-page/edit-page for pages.');
            }
            if (!in_array($action, ['create', 'update', 'trash', 'restore', 'values', 'clear_values', 'terms'], true)) {
                throw new InvalidArgumentException('Use create/update/trash/restore/values/clear_values; irreversible term deletion is not exposed.');
            }
            if ($term && !in_array($action, ['create', 'update'], true)) {
                throw new InvalidArgumentException('Terms have no reversible native trash; only create/update are exposed.');
            }
            $route = self::route($input);
            $before = $action === 'create' ? null : self::state($input);
            if ($before !== null) {
                NativeResource::expect($before, $input);
            }
            if ($action === 'terms') {
                return self::assignTerms($input, $route, $before);
            }
            if ($action === 'clear_values') {
                return self::clearValues($input, $route, $before);
            }

            $fields = $input['fields'] ?? [];
            if (isset($input['snapshot_id'])) {
                $backup = NativeResource::restore('content', $input['snapshot_id'], $route . '/' . $input['id']);
                $fields = array_intersect_key($backup['document'], array_flip($term ? ['name', 'slug', 'description', 'parent'] : ['slug', 'status', 'title', 'content', 'excerpt', 'featured_media', 'meta', 'parent', 'menu_order']));
                foreach (['title', 'content', 'excerpt'] as $key) {
                    if (is_array($fields[$key] ?? null)) {
                        $fields[$key] = $fields[$key]['raw'] ?? '';
                    }
                }
                $input['values'] = $backup['values'] === null ? [] : self::flattenValues($backup['values']);
                $currentValues = $before['values'] === null ? [] : self::flattenValues($before['values']);
                $input['values'] = array_filter($input['values'], static fn($value, $key): bool => !array_key_exists($key, $currentValues) || $currentValues[$key] !== $value, ARRAY_FILTER_USE_BOTH);
            } else {
                if (array_diff(array_keys($fields), $term ? ['name', 'slug', 'description', 'parent'] : ['title', 'slug', 'status', 'excerpt', 'featured_media', 'meta', 'parent', 'menu_order', 'blocks', 'terms', 'date'])) {
                    throw new InvalidArgumentException('Unsupported content fields. Author content with native blocks or operations.');
                }
                foreach (['title', 'excerpt', 'name', 'slug', 'description'] as $key) {
                    if (isset($fields[$key]) && !is_string($fields[$key])) {
                        throw new InvalidArgumentException('Content text fields require strings.');
                    }
                }
            }
            if (isset($fields['terms'])) {
                foreach ($fields['terms'] as $taxonomy => $ids) {
                    $tax = get_taxonomy($taxonomy);
                    if (!$tax || !$tax->show_in_rest || !in_array($input['post_type'] ?? 'post', $tax->object_type, true)) {
                        throw new InvalidArgumentException('Taxonomy is not REST-exposed for this content type.');
                    }
                    $fields[$tax->rest_base ?: $taxonomy] = $ids;
                }
                unset($fields['terms']);
            }
            if (!$term) {
                $postType = $input['post_type'] ?? 'post';
                if (array_key_exists('featured_media', $fields)) {
                    $media = $fields['featured_media'];
                    if (!post_type_supports($postType, 'thumbnail') || !is_int($media) || $media < 0 || ($media > 0 && (get_post_type($media) !== 'attachment' || !wp_attachment_is_image($media) || !current_user_can('read_post', $media)))) {
                        throw new InvalidArgumentException('Featured media requires thumbnail support and a readable image attachment ID, or zero to remove.');
                    }
                }
                if (isset($fields['blocks']) || isset($input['operations'])) {
                    $editor = new BlockEditor($before['document']['content']['raw'] ?? '');
                    $editor->apply(isset($fields['blocks']) ? [['op' => 'replace', 'blocks' => $fields['blocks']]] : $input['operations']);
                    $fields['content'] = $editor->content();
                    unset($fields['blocks']);
                }
                $content = $fields['content'] ?? $before['document']['content']['raw'] ?? '';
                $contentBlocks = parse_blocks($content);
                ScriptPolicy::requireForChange(parse_blocks($before['document']['content']['raw'] ?? ''), $contentBlocks);
                if ($action === 'create') {
                    $fields['status'] ??= 'draft';
                }
                $status = $fields['status'] ?? $before['document']['status'] ?? 'draft';
                $publishing = in_array($status, ['publish', 'private', 'future'], true)
                    && $status !== ($before['document']['status'] ?? 'draft');
                if (($action === 'restore' || isset($input['snapshot_id']) || $publishing) && ScriptPolicy::effectiveInventory($contentBlocks)) {
                    ScriptPolicy::requirePermission();
                }
                if ($status === 'future' && (isset($fields['status']) || isset($fields['date']))) {
                    $date = rest_get_date_with_gmt($fields['date'] ?? $before['document']['date'] ?? '');
                    if (!$date || strtotime($date[1] . ' UTC') <= time()) {
                        throw new InvalidArgumentException('Scheduled content needs a valid future native date.');
                    }
                }
                if (!is_string($status) || !get_post_status_object($status)) {
                    throw new InvalidArgumentException('Choose a registered WordPress post status.');
                }
            }
            $method = $action === 'trash' ? 'DELETE' : 'POST';
            $target = $route . ($action === 'create' ? '' : '/' . $input['id']);
            if ($action === 'trash') {
                if (!EMPTY_TRASH_DAYS) {
                    throw new InvalidArgumentException('Native content trash is disabled; permanent deletion is refused.');
                }
                $fields = ['force' => false];
            } elseif ($action === 'restore') {
                $fields['status'] = $before['document']['status'] === 'trash' ? 'draft' : ($fields['status'] ?? 'draft');
            }
            if ($action === 'values') {
                if ($term) {
                    throw new InvalidArgumentException('Etch field-value routes support posts, not terms.');
                }
                $method = 'PUT';
                $target = '/etch-api/cms/post/' . $input['id'] . '/field-values';
                NativeBlocks::safeValue($input['values'] ?? []);
                $fields = ['values' => self::validateValues((int) $input['id'], $before['values'], $input['values'] ?? [])];
            }
            if (isset($input['snapshot_id']) && !empty($input['values']) && !$term) {
                NativeBlocks::safeValue($input['values']);
                $input['values'] = self::validateValues((int) $input['id'], $before['values'], $input['values']);
                NativeResource::prepare('PUT', '/etch-api/cms/post/' . $input['id'] . '/field-values', ['values' => $input['values']]);
            }
            $direct = str_starts_with($route, '/native-posts/') && $action !== 'values';
            if ($direct) {
                $postData = self::nativePostData($input, $before, $fields);
            } else {
                NativeResource::prepare($method, $target, $fields);
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'revision' => $before === null ? null : NativeResource::revision($before)];
            }
            if ($before !== null) {
                self::expectUnchanged($before, $input);
                $snapshot = NativeResource::snapshot('content', $route . '/' . $input['id'], $before);
                self::expectUnchanged($before, $input);
            }
            $dispatched = true;
            if ($direct) {
                $postData = self::nativePostData($input, $before, $fields);
                MutationGuard::check();
                if ($action === 'trash' || ($action === 'restore' && $before['document']['status'] === 'trash')) {
                    $saved = $action === 'trash' ? wp_trash_post($input['id']) : wp_untrash_post($input['id']);
                    $saved = $saved instanceof \WP_Post ? $saved->ID : $saved;
                    if ($action === 'restore') {
                        $fields['status'] = get_post_status($input['id']);
                    }
                } else {
                    $saved = wp_insert_post(wp_slash($postData), true);
                }
                if (!$saved || is_wp_error($saved)) {
                    throw new InvalidArgumentException('WordPress rejected the post save.');
                }
                $result = ['id' => (int) $saved];
                if (array_key_exists('featured_media', $fields)) {
                    if ($fields['featured_media']) {
                        set_post_thumbnail($saved, $fields['featured_media']);
                    } else {
                        delete_post_thumbnail($saved);
                    }
                }
            } else {
                $result = NativeResource::request($method, $target, $fields);
            }
            $id = $action === 'values' ? $input['id'] : ($result['id'] ?? $input['id'] ?? 0);
            if (isset($input['snapshot_id']) && !empty($input['values']) && !$term) {
                NativeResource::request('PUT', '/etch-api/cms/post/' . $id . '/field-values', ['values' => $input['values']]);
            }
            $after = self::state(array_replace($input, ['id' => $id]));
            if ($action === 'values') {
                $actualValues = self::flattenValues($after['values']);
                foreach ($fields['values'] as $key => $value) {
                    if (($actualValues[$key] ?? null) !== $value) {
                        throw new InvalidArgumentException('Native field save transformed its normalized value.');
                    }
                }
            } else {
                foreach ($fields as $key => $value) {
                    if ($key === 'force' || $key === 'date') {
                        continue;
                    }
                    $actual = $after['document'][$key] ?? null;
                    if (is_array($actual) && array_key_exists('raw', $actual)) {
                        $actual = $actual['raw'];
                    }
                    // REST returns the entire registered metadata map, not just the submitted patch.
                    if ($key === 'meta' && is_array($value) && is_array($actual)) {
                        $actual = array_intersect_key($actual, $value);
                        ksort($actual);
                        ksort($value);
                    }
                    if ($key === 'content' ? parse_blocks($actual ?? '') !== parse_blocks($value) : $actual !== $value) {
                        throw new InvalidArgumentException('Native content save transformed an authored field.');
                    }
                }
            }
            return ['id' => $id, 'changed' => true, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot, 'status' => $after['document']['status'] ?? null];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }

    private static function nativePostData(array $input, ?array $before, array $fields): array
    {
        $type = get_post_type_object($input['post_type']);
        $id = $before['document']['id'] ?? 0;
        $action = $input['action'];
        if (!$type || ($id ? get_post_type($id) !== $type->name || !current_user_can('edit_post', $id) : !current_user_can($type->cap->create_posts) || !current_user_can($type->cap->edit_posts))) {
            throw new InvalidArgumentException('WordPress denied this post operation.');
        }
        if (($action === 'trash' || ($action === 'restore' && $before['document']['status'] === 'trash')) && !current_user_can('delete_post', $id)) {
            throw new InvalidArgumentException('WordPress denied trash or untrash.');
        }
        if ($action === 'trash') {
            return [];
        }
        $fieldMap = ['title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt', 'slug' => 'post_name',
            'status' => 'post_status', 'date' => 'post_date', 'parent' => 'post_parent', 'menu_order' => 'menu_order'];
        if (array_diff_key($fields, $fieldMap, ['featured_media' => true])) {
            throw new InvalidArgumentException('Use the native metadata and taxonomy actions for this post type.');
        }
        $data = ['ID' => $id, 'post_type' => $type->name];
        foreach ($fieldMap as $field => $key) {
            if (array_key_exists($field, $fields)) {
                $data[$key] = $fields[$field];
            }
        }
        $status = $data['post_status'] ?? 'draft';
        if (in_array($status, ['publish', 'private', 'future'], true) && $status !== ($before['document']['status'] ?? 'draft') && !current_user_can($type->cap->publish_posts)) {
            throw new InvalidArgumentException('WordPress denied publication.');
        }
        if ($status === 'trash' && ($before['document']['status'] ?? '') !== 'trash') {
            throw new InvalidArgumentException('Use the native trash action.');
        }
        if (
            isset($data['post_parent']) && (!is_int($data['post_parent']) || $data['post_parent'] < 0 ||
            $data['post_parent'] && (get_post_type($data['post_parent']) !== $type->name || !current_user_can('edit_post', $data['post_parent']) || $id === $data['post_parent'] || in_array($id, get_post_ancestors($data['post_parent']), true)))
        ) {
            throw new InvalidArgumentException('WordPress parent must be an editable post of the same type outside the post’s descendants.');
        }
        return $data;
    }

    // Temporary diagnostic: report only fixed top-level/document field names, never values.
    private static function expectUnchanged(array $before, array $input): void
    {
        $after = self::state($input);
        try {
            NativeResource::expect($after, $input);
        } catch (NativeRevisionConflict $error) {
            $changed = [];
            foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
                if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                    if ($key === 'document') {
                        foreach (array_unique(array_merge(array_keys($before['document']), array_keys($after['document']))) as $field) {
                            if (($before['document'][$field] ?? null) !== ($after['document'][$field] ?? null)) {
                                $changed[] = 'document.' . sanitize_key($field);
                            }
                        }
                    } else {
                        $changed[] = sanitize_key($key);
                    }
                }
            }
            throw new InvalidArgumentException('Diagnostic revision conflict: ' . esc_html(implode(', ', $changed)));
        }
    }

    private static function assignTerms(array $input, string $route, array $before): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        $verified = [];
        try {
            $id = (int) $input['id'];
            $postType = $input['post_type'] ?? 'post';
            if (!current_user_can('edit_post', $id)) {
                throw new InvalidArgumentException('Native content object permission denied.');
            }
            if (array_diff(array_keys($input['fields'] ?? []), ['terms'])) {
                throw new InvalidArgumentException('Native term assignment fields contain only the explicit terms map.');
            }
            $terms = $input['fields']['terms'] ?? [];
            if (isset($input['snapshot_id'])) {
                $backup = NativeResource::restore('content-terms', $input['snapshot_id'], $route . '/' . $id);
                $terms = $backup['terms'] ?? [];
            }
            if (!is_array($terms) || !$terms || count($terms) > 20 || strlen(wp_json_encode($terms)) > 65536) {
                throw new InvalidArgumentException('Select one to 20 taxonomy term lists.');
            }
            $previous = [];
            foreach ($terms as $name => $ids) {
                $taxonomy = get_taxonomy($name);
                if (!$taxonomy || !self::supportsType($name, true) || !in_array($postType, $taxonomy->object_type, true) || !current_user_can($taxonomy->cap->assign_terms)) {
                    throw new InvalidArgumentException('Use an attached taxonomy with native assign_terms permission.');
                }
                if (!is_array($ids) || !array_is_list($ids) || count($ids) > 200) {
                    throw new InvalidArgumentException('Use at most 200 explicit existing term IDs per taxonomy.');
                }
                foreach ($ids as $termId) {
                    if (!is_int($termId) || $termId < 1 || !term_exists($termId, $name)) {
                        throw new InvalidArgumentException('Term IDs must exist in the selected taxonomy.');
                    }
                }
                $terms[$name] = array_values(array_unique($ids));
                sort($terms[$name]);
                $previous[$name] = wp_get_object_terms($id, $name, ['fields' => 'ids', 'orderby' => 'term_id']);
                if (is_wp_error($previous[$name])) {
                    throw new InvalidArgumentException('Previous native terms could not be inspected.');
                }
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'terms' => $terms, 'revision' => NativeResource::revision($before)];
            }
            $snapshot = NativeResource::snapshot('content-terms', $route . '/' . $id, ['terms' => $previous]);
            self::expectUnchanged($before, $input);
            foreach ($terms as $name => $ids) {
                $taxonomy = get_taxonomy($name);
                $current = wp_get_object_terms($id, $name, ['fields' => 'ids', 'orderby' => 'term_id']);
                if ($current !== $previous[$name] || !current_user_can('edit_post', $id) || !$taxonomy || !in_array($postType, $taxonomy->object_type, true) || !current_user_can($taxonomy->cap->assign_terms)) {
                    throw new InvalidArgumentException('Native term references or permissions changed before assignment.');
                }
                MutationGuard::check();
                $dispatched = true;
                $result = wp_set_object_terms($id, $ids, $name, false);
                if (is_wp_error($result)) {
                    throw new InvalidArgumentException($result->get_error_message());
                }
                $actual = wp_get_object_terms($id, $name, ['fields' => 'ids', 'orderby' => 'term_id']);
                if (is_wp_error($actual)) {
                    throw new InvalidArgumentException('Native term assignment verification failed.');
                }
                sort($actual);
                if ($actual !== $ids) {
                    throw new InvalidArgumentException('Native assignment transformed or lost selected term references.');
                }
                $verified[] = $name;
            }
            return ['id' => $id, 'changed' => true, 'verified_taxonomies' => $verified, 'snapshot_id' => $snapshot, 'revision' => NativeResource::revision(self::state($input))];
        } catch (\Throwable $error) {
            $failure = NativeResource::failure($error, $snapshot, $dispatched);
            $failure->add_data(array_replace((array) $failure->get_error_data(), ['verified_taxonomies' => $verified]));
            return $failure;
        }
    }

    private static function clearValues(array $input, string $route, array $before): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        $cleared = [];
        try {
            $keys = $input['keys'] ?? [];
            if (!is_array($keys) || !array_is_list($keys) || !$keys || count($keys) > 100 || count(array_unique($keys)) !== count($keys)) {
                throw new InvalidArgumentException('Select one to 100 unique assigned native field keys.');
            }
            foreach ($keys as $key) {
                if (!is_string($key) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $key)) {
                    throw new InvalidArgumentException('Invalid native field key.');
                }
            }
            self::validateValues((int) $input['id'], $before['values'], array_fill_keys($keys, null));
            $targets = [];
            $raw = [];
            foreach ($keys as $key) {
                $targets[$key] = '/etch-api/cms/post/' . $input['id'] . '/field-values/' . rawurlencode($key);
                NativeResource::prepare('DELETE', $targets[$key], []);
                $raw[$key] = [get_post_meta($input['id'], $key, false), get_post_meta($input['id'], '_' . $key, false)];
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'keys' => $keys, 'revision' => NativeResource::revision($before)];
            }
            $snapshot = NativeResource::snapshot('content', $route . '/' . $input['id'], $before);
            self::expectUnchanged($before, $input);
            foreach ($targets as $key => $target) {
                wp_cache_delete($input['id'], 'post_meta');
                if ($raw[$key] !== [get_post_meta($input['id'], $key, false), get_post_meta($input['id'], '_' . $key, false)]) {
                    throw new InvalidArgumentException('Field value or ownership changed before native deletion; reinspect.');
                }
                $dispatched = true;
                NativeResource::request('DELETE', $target, []);
                wp_cache_delete($input['id'], 'post_meta');
                if (metadata_exists('post', $input['id'], $key) || metadata_exists('post', $input['id'], '_' . $key)) {
                    throw new InvalidArgumentException('Native field deletion verification failed.');
                }
                $cleared[] = $key;
            }
            return ['id' => $input['id'], 'changed' => true, 'cleared_keys' => $cleared, 'snapshot_id' => $snapshot, 'revision' => NativeResource::revision(self::state($input)), 'recovery' => 'Restore the content snapshot to reapply previous values; native empty/unset representation is not an atomic rollback.'];
        } catch (\Throwable $error) {
            $failure = NativeResource::failure($error, $snapshot, $dispatched);
            $failure->add_data(array_replace((array) $failure->get_error_data(), ['verified_cleared_keys' => $cleared]));
            return $failure;
        }
    }

    /** Hidden provider metadata must not become an offline low-entropy value oracle. */
    private static function opaque(array $state): string
    {
        return hash_hmac('sha256', maybe_serialize($state), wp_salt('auth'));
    }

    private static function validateValues(int $postId, ?array $response, array $values): array
    {
        if ($response === null || !is_callable([\Etch\CustomFields\Fields\BaseField::class, 'create'])) {
            throw new InvalidArgumentException('Native Etch field validation capability is unavailable.');
        }
        $definitions = [];
        $groups = get_option('etch_cfs', []);
        foreach ($response['groups'] ?? [] as $id => $group) {
            foreach ($groups[$id]['fields'] ?? [] as $field) {
                if (!array_key_exists($field['key'], $values)) {
                    continue;
                }
                if (isset($definitions[$field['key']])) {
                    throw new InvalidArgumentException('Ambiguous field keys across assigned native groups.');
                }
                $definitions[$field['key']] = $field + ['_native_group_id' => (string) $id];
            }
        }
        $normalized = [];
        foreach ($values as $key => $value) {
            if (!current_user_can('edit_post_meta', $postId, $key)) {
                throw new InvalidArgumentException('Native metadata authorization denied field ' . $key . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
            $field = $definitions[$key] ?? null;
            if (!$field) {
                throw new InvalidArgumentException('Field is not assigned to this post.');
            }
            if ($field['type'] === 'boolean' && !in_array(is_string($value) ? strtolower(trim($value)) : $value, [null, '', true, false, 1, 0, '1', '0', 'true', 'false'], true)) {
                throw new InvalidArgumentException('Use a canonical native boolean field value.');
            }
            $marker = get_post_meta($postId, '_' . $key, true);
            if ($marker !== '' && $marker !== 'etch_field_group_' . $field['_native_group_id']) {
                throw new InvalidArgumentException('Existing field ownership belongs to another provider or group; reconcile before writing.');
            }
            $native = \Etch\CustomFields\Fields\BaseField::create($field, $value);
            if (!is_callable([$native, 'validate'])) {
                throw new InvalidArgumentException('Native field validation contract is unavailable.');
            }
            if (is_array($value)) {
                if ($field['type'] !== 'checkbox' || !array_is_list($value) || array_filter($value, static fn($item): bool => !is_string($item))) {
                    throw new InvalidArgumentException('Only native checkbox fields accept a list of string values.');
                }
                $raw = implode(',', $value);
            } elseif (is_scalar($value) || $value === null) {
                $raw = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            } else {
                throw new InvalidArgumentException('Use a native scalar field value.');
            }
            // Clearing remains possible for drafts and recovery; validate nonempty authored inputs.
            if ($raw !== '' && $native->validate($raw)) {
                throw new InvalidArgumentException('Native field validation rejected the authored value: ' . $key . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
            }
            $normalized[$key] = $native->sanitize_value($value);
            if ($value !== null && $value !== '' && $normalized[$key] === null) {
                throw new InvalidArgumentException('Native field sanitizer rejected the value.');
            }
        }
        return $normalized;
    }

    private static function flattenValues(array $response): array
    {
        $values = [];
        foreach ($response['groups'] ?? [] as $group) {
            foreach ($group['fields'] ?? [] as $field) {
                $values[$field['key']] = $field['value'];
            }
        }
        return $values;
    }
}
