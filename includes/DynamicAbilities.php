<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;

/** Native Etch query presets live in etch_loops; etch_queries is a legacy migration source. */
final class DynamicAbilities
{
    public static function register(): void
    {
        foreach (['inspect-dynamic', 'manage-dynamic'] as $name) {
            $read = $name === 'inspect-dynamic';
            wp_register_ability('etchwp-mcp/' . $name, ['label' => ucwords(str_replace('-', ' ', $name)), 'category' => 'etchwp-mcp',
                'description' => $read ? 'Discover public expression sources; mode condition emits a verified canonical condition/conditionString pair from condition plus optional source_post_type. Mode presets returns structured native query-loop definitions (20/page), optionally select id/search. Use raw for complete Base64 chunks, preview for bounded public queries, usage with id, or snapshots/legacy. Pin expected_revision between pages; see guide.' : 'Batch native loop/query preset lifecycle with collection fingerprints, dry run, reference checks and recovery. New public queries use native etch_loops, not legacy etch_queries. See guide for exact schemas.',
                'input_schema' => ['type' => 'object', 'properties' => [
                    'mode' => ['type' => 'string', 'enum' => ['catalogue', 'condition', 'presets', 'preview', 'main-preview', 'legacy', 'usage', 'snapshots', 'raw']],
                    'condition' => ['type' => 'object'], 'source_post_type' => ['type' => 'string', 'maxLength' => 20], 'slug' => ['type' => 'string', 'maxLength' => 200], 'query_args' => ['type' => 'object'],
                    'id' => ['type' => 'string', 'maxLength' => 128], 'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
                    'search' => ['type' => 'string', 'maxLength' => 200], 'expected_revision' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'dry_run' => ['type' => 'boolean'], 'acknowledge_global_effect' => ['type' => 'boolean'],
                    'operations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['type' => 'object', 'properties' => [
                        'op' => ['type' => 'string', 'enum' => ['create', 'update', 'duplicate', 'delete', 'restore']], 'id' => ['type' => 'string', 'maxLength' => 128],
                        'new_id' => ['type' => 'string', 'maxLength' => 128], 'fields' => ['type' => 'object'], 'snapshot_id' => ['type' => 'string', 'maxLength' => 64]], 'required' => ['op'], 'additionalProperties' => false]],
                ], 'required' => $read ? [] : ['expected_revision', 'operations', 'acknowledge_global_effect'], 'additionalProperties' => false],
                'output_schema' => ['type' => 'object'], 'permission_callback' => [self::class, $read ? 'canRead' : 'canWrite'],
                'execute_callback' => [self::class, $read ? 'inspect' : 'manage'],
                'meta' => ['public' => false, 'mcp' => ['public' => true, 'type' => 'tool'], 'annotations' => ['readonly' => $read, 'destructive' => !$read, 'idempotent' => $read]]]);
        }
    }

    private static function mainPreview(array $input): array
    {
        $slug = $input['slug'] ?? '';
        $types = ['post'];
        if (str_starts_with($slug, 'archive-')) {
            $type = substr($slug, 8);
            if (!get_post_type_object($type)?->public) {
                throw new InvalidArgumentException('Archive preview requires a registered public post type.');
            }
            $types = [$type];
        } elseif (str_starts_with($slug, 'taxonomy-')) {
            $taxonomy = get_taxonomy(substr($slug, 9));
            if (!$taxonomy || !$taxonomy->public) {
                throw new InvalidArgumentException('Taxonomy preview requires a registered public taxonomy.');
            }
            $types = array_values(array_filter($taxonomy->object_type, static fn($type): bool => (bool) get_post_type_object($type)?->public));
        } elseif (!in_array($slug, ['home', 'index', 'search'], true)) {
            throw new InvalidArgumentException('Choose native home/index/search, archive-TYPE or taxonomy-TAXONOMY preview.');
        }
        if (!$types) {
            throw new InvalidArgumentException('No public post types are associated with this preview.');
        }
        $args = $input['query_args'] ?? [];
        if (array_diff(array_keys($args), ['posts_per_page', 'paged', 'orderby', 'order', 's']) || isset($args['s']) && (!is_string($args['s']) || strlen($args['s']) > 200)) {
            throw new InvalidArgumentException('Main preview permits bounded paging/sorting and search only.');
        }
        $policyArgs = array_diff_key($args, ['s' => true]);
        DynamicPolicy::preset(['name' => 'Native main preview', 'key' => 'nativeMainPreview', 'config' => ['type' => 'main-query', 'args' => $policyArgs]]);
        $args += ['posts_per_page' => 10, 'paged' => 1];
        if ($args['posts_per_page'] > 20) {
            throw new InvalidArgumentException('Main query preview is limited to 20 records per page.');
        }
        $native = NativeResource::request('GET', '/etch-api/queries/main-query-preview', ['slug' => $slug, 'query_args' => wp_json_encode($args + ['post_type' => $types, 'post_status' => 'publish', 'has_password' => false])]);
        $items = [];
        foreach ($native['data'] ?? [] as $record) {
            $id = (int) ($record['main']['ID'] ?? $record['id'] ?? 0);
            $post = get_post($id);
            if (!$post || $post->post_status !== 'publish' || $post->post_password !== '' || !in_array($post->post_type, $types, true) || !current_user_can('read_post', $id)) {
                continue;
            }
            $items[] = ['id' => $id, 'title' => $post->post_title, 'type' => $post->post_type, 'slug' => $post->post_name, 'permalink' => get_permalink($id)];
        }
        $state = ['items' => $items, 'total' => $native['total'] ?? 0, 'pages' => $native['pages'] ?? 0, 'source' => 'Native Etch template-slug query preview; current public post projection.'];
        if (isset($input['expected_revision'])) {
            NativeResource::expect($state, $input);
        }
        return NativeResource::document($state, $input);
    }

    public static function canRead(): bool
    {
        return ReadAbilities::canRead();
    }

    public static function canWrite(): bool
    {
        return StyleAbilities::canWrite();
    }

    private static function state(): array
    {
        wp_cache_delete('etch_loops', 'options');
        wp_cache_delete('alloptions', 'options');
        $response = rest_do_request(new WP_REST_Request('GET', '/etch-api/loops'));
        if (is_wp_error($response) || $response->is_error()) {
            throw new InvalidArgumentException('Native loop collection is unavailable or denied.');
        }
        return (array) $response->get_data();
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        try {
            if (!self::canRead()) {
                throw new InvalidArgumentException('Native dynamic read denied.');
            }
            $mode = $input['mode'] ?? 'catalogue';
            if ($mode === 'condition') {
                return DynamicPolicy::conditionPair($input['condition'] ?? [], $input['source_post_type'] ?? '');
            }
            if ($mode === 'main-preview') {
                return self::mainPreview($input);
            }
            if ($mode === 'catalogue') {
                $types = [];
                foreach (get_post_types(['public' => true], 'objects') as $type) {
                    $fields = [];
                    foreach (get_registered_meta_keys('post', $type->name) as $key => $definition) {
                        if (!empty($definition['show_in_rest']) && !is_protected_meta($key, 'post')) {
                            $fields[$key] = $definition['type'] ?? 'string';
                        }
                    }
                    $types[] = ['name' => $type->name, 'fields' => $fields];
                }
                return ['post_types' => $types, 'taxonomies' => array_values(get_taxonomies(['public' => true])),
                    'loop_types' => array_merge(['wp-query', 'wp-terms', 'main-query', 'json'], current_user_can('manage_options') && current_user_can('edit_posts') ? ['wp-users'] : []), 'paths' => ['this.title', 'this.permalink.full', 'this.image.url', 'item.title', 'item.meta.PUBLIC_REGISTERED_FIELD', 'props.heading', 'site.name'],
                    'modifiers' => ['toUpperCase()', 'toLowerCase()', 'trim()', 'ltrim()', 'rtrim()', 'length()', 'toSlug()', 'toString()', 'toBool()', 'stripTags()', 'htmlEncode()', 'urlEncode()', 'toInt()', 'ceil()', 'floor()', 'round()', 'truncateChars(1..1000)', 'truncateWords(1..1000)', 'dateFormat(quoted literal)'],
                    'limits' => 'Only public published unprotected post queries; registered REST-exposed metadata; no user/account/option paths, arbitrary calls, PHP or SQL. Current templates/components share these policies.'];
            }
            $state = self::state();
            $revision = StyleAbilities::fingerprint($state);
            if (isset($input['expected_revision']) && !hash_equals($revision, $input['expected_revision'])) {
                return self::conflict($revision);
            }
            if ($mode === 'legacy') {
                $response = rest_do_request(new WP_REST_Request('GET', '/etch-api/queries'));
                return ['legacy' => is_wp_error($response) || $response->is_error() ? null : $response->get_data(), 'migration' => 'Etch migrates this legacy collection into etch_loops. Author new query presets in loops; do not create parallel legacy state.'];
            }
            if ($mode === 'snapshots') {
                $items = [];
                foreach (get_option('etchwp_mcp_loop_recovery', []) as $snapshotId => $snapshot) {
                    $items[] = ['snapshot_id' => $snapshotId, 'created_gmt' => $snapshot['created_gmt']];
                }
                return ['revision' => $revision, 'items' => $items];
            }
            $id = $input['id'] ?? null;
            if ($id !== null && !isset($state[$id])) {
                throw new InvalidArgumentException('Native loop preset not found.');
            }
            if ($mode === 'usage') {
                if (!self::canWrite()) {
                    throw new InvalidArgumentException('Cross-content loop usage requires native global permissions.');
                }
                if ($id === null) {
                    throw new InvalidArgumentException('Usage requires a preset id.');
                }
                return ['revision' => $revision, 'items' => self::usage($id, $state[$id]['key'])];
            }
            if ($mode === 'preview') {
                $preset = $state[$id] ?? null;
                if (!$preset) {
                    throw new InvalidArgumentException('Preview requires a preset id.');
                }
                DynamicPolicy::preset($preset);
                $type = $preset['config']['type'];
                if (!in_array($type, ['wp-query', 'wp-terms'], true)) {
                    throw new InvalidArgumentException('Preview supports bounded native post/term queries. Main-query requires actual frontend context; JSON is directly inspectable.');
                }
                $request = new WP_REST_Request('GET', '/etch-api/queries/' . $type);
                $request->set_query_params(['query_args' => wp_json_encode($preset['config']['args'])]);
                $response = rest_do_request($request);
                if (is_wp_error($response) || $response->is_error()) {
                    throw new InvalidArgumentException('Native query preview failed or was denied.');
                }
                $data = $response->get_data();
                $items = [];
                foreach (array_slice($data['data'] ?? $data['posts'] ?? $data['terms'] ?? [], 0, 50) as $record) {
                    if ($type === 'wp-query') {
                        $post = get_post($record['id'] ?? 0);
                        if (!$post || $post->post_status !== 'publish' || $post->post_password !== '' || !current_user_can('read_post', $post->ID)) {
                            continue;
                        }
                    }
                    $items[] = array_intersect_key($record, array_flip(['id', 'term_id', 'title', 'name', 'slug', 'permalink']));
                }
                return ['revision' => $revision, 'items' => $items, 'empty' => !$items, 'total' => $data['totalPosts'] ?? $data['total'] ?? count($items)];
            }
            $selected = $id === null ? $state : [$id => $state[$id]];
            if (isset($input['search'])) {
                $selected = array_filter($selected, static fn($record): bool => stripos(wp_json_encode($record), $input['search']) !== false);
            }
            $page = $input['page'] ?? 1;
            $items = [];
            foreach ($selected as $key => $record) {
                $items[] = ['id' => (string) $key, 'definition' => $record];
            }
            $slice = array_slice($items, ($page - 1) * 20, 20);
            if ($mode !== 'raw' && strlen(wp_json_encode($slice)) <= 131072) {
                return ['revision' => $revision, 'items' => $slice, 'page' => $page, 'per_page' => 20, 'total' => count($items), 'has_more' => count($items) > $page * 20];
            }
            $bytes = wp_json_encode((object) $selected);
            return ['revision' => $revision, 'mode' => 'raw', 'encoding' => 'base64', 'content' => base64_encode(substr($bytes, ($page - 1) * 32768, 32768)), 'page' => $page, 'offset_bytes' => ($page - 1) * 32768, 'has_more' => strlen($bytes) > $page * 32768, 'sha256' => hash('sha256', $bytes)];
        } catch (InvalidArgumentException | \TypeError $error) {
            return new WP_Error('etchwp_mcp_dynamic_read', $error->getMessage());
        }
    }

    public static function usage(string $id, string $key): array
    {
        global $wpdb;
        $found = [];
        $bytes = 0;
        $scanned = 0;
        $last = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded fresh raw content scan before loop removal.
            $posts = $wpdb->get_results($wpdb->prepare("SELECT ID,post_content FROM {$wpdb->posts} WHERE ID>%d AND post_type NOT IN ('revision','attachment') ORDER BY ID LIMIT 100", $last));
            if ($wpdb->last_error) {
                throw new InvalidArgumentException('Loop reference scan failed.');
            }
            foreach ($posts as $post) {
                $last = (int) $post->ID;
                $bytes += strlen($post->post_content);
                if ($bytes > 16777216 || ++$scanned > 10000) {
                    throw new InvalidArgumentException('Loop reference scan exceeds 16 MiB.');
                }
                wp_cache_delete($last, 'post_meta');
                if (self::references(parse_blocks($post->post_content), $id, $key) || self::propertyReference(get_post_meta($last, 'etch_component_properties', true) ?: [], $id, $key)) {
                    $found[] = ['post_id' => $last];
                }
            }
        } while (count($posts) === 100);
        return $found;
    }

    private static function references(array $blocks, string $id, string $key, int $depth = 0): bool
    {
        if ($depth > 32) {
            throw new InvalidArgumentException('Loop reference nesting exceeds budget.');
        }
        foreach ($blocks as $block) {
            $attrs = $block['attrs'] ?? [];
            if (($block['blockName'] ?? '') === 'etch/loop' && (in_array($attrs['loopId'] ?? null, [$id, $key], true) || self::namesPreset($attrs['target'] ?? null, $id, $key))) {
                return true;
            }
            if (($block['blockName'] ?? '') === 'etch/component' && self::propertyReference(get_post_meta($attrs['ref'] ?? 0, 'etch_component_properties', true) ?: [], $id, $key, $attrs['attributes'] ?? [])) {
                return true;
            }
            if (self::references($block['innerBlocks'] ?? [], $id, $key, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    private static function namesPreset(mixed $value, string $id, string $key): bool
    {
        return is_string($value) && (bool) preg_match('/(?<![a-zA-Z0-9_-])(?:' . preg_quote($id, '/') . '|' . preg_quote($key, '/') . ')(?![a-zA-Z0-9_-])/', $value);
    }

    private static function propertyReference(array $definitions, string $id, string $key, array $attributes = [], int $depth = 0): bool
    {
        if ($depth > 16) {
            throw new InvalidArgumentException('Loop property reference nesting exceeds budget.');
        }
        foreach ($definitions as $definition) {
            if (($definition['type']['specialized'] ?? '') === 'array' && (self::namesPreset($definition['default'] ?? null, $id, $key) || self::namesPreset($attributes[$definition['key']] ?? null, $id, $key))) {
                return true;
            }
            if (self::propertyReference($definition['properties'] ?? [], $id, $key, $attributes, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    public static function manage(mixed $input): array|WP_Error
    {
        return MutationGuard::run('DynamicAbilities:manage', static fn() => self::manageLocked($input));
    }

    private static function manageLocked(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        $dispatched = false;
        $snapshotId = null;
        try {
            if (!self::canWrite() || empty($input['acknowledge_global_effect']) || strlen(wp_json_encode($input)) > 1048576) {
                throw new InvalidArgumentException('Global loop writes need native permissions, acknowledgement and at most 1 MiB.');
            }
            $before = self::state();
            if (!hash_equals(StyleAbilities::fingerprint($before), $input['expected_revision'])) {
                return self::conflict(StyleAbilities::fingerprint($before));
            }
            $after = $before;
            foreach ($input['operations'] as $operation) {
                $op = $operation['op'];
                $id = $operation['id'] ?? '';
                if ($op === 'restore') {
                    $snapshot = get_option('etchwp_mcp_loop_recovery', [])[$operation['snapshot_id'] ?? ''] ?? null;
                    if (!$snapshot) {
                        throw new InvalidArgumentException('Loop recovery snapshot is unavailable.');
                    }
                    $after = $snapshot['state'];
                    continue;
                }
                if (!preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $id) || ($op === 'create') === isset($after[$id])) {
                    throw new InvalidArgumentException('Invalid, missing or duplicate native preset id.');
                }
                if ($op === 'delete') {
                    unset($after[$id]);
                } else {
                    $target = $op === 'duplicate' ? ($operation['new_id'] ?? '') : $id;
                    if ($op === 'duplicate' && (!preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $target) || isset($after[$target]))) {
                        throw new InvalidArgumentException('Duplicate preset needs an unused new_id.');
                    }
                    if (array_diff(array_keys($operation['fields'] ?? []), ['name', 'key', 'global', 'config'])) {
                        throw new InvalidArgumentException('Only native preset authoring fields are accepted.');
                    }
                    $after[$target] = array_replace($op === 'create' ? [] : $after[$id], $operation['fields'] ?? []);
                }
            }
            $keys = [];
            foreach ($after as $id => $record) {
                if (isset($keys[$record['key'] ?? ''])) {
                    throw new InvalidArgumentException('Native loop keys must be unique.');
                }
                $keys[$record['key'] ?? ''] = true;
                if (!isset($before[$id]) || $before[$id] !== $record) {
                    DynamicPolicy::preset($record);
                }
            }
            foreach ($before as $id => $record) {
                if ((!isset($after[$id]) || $after[$id]['key'] !== $record['key']) && self::usage((string) $id, $record['key'])) {
                    throw new InvalidArgumentException('Preset has saved references; migrate consumers before deletion/key change.');
                }
            }
            foreach ($before as $id => $record) {
                if (isset($after[$id]) && $after[$id] !== $record) {
                    foreach (self::usage((string) $id, $record['key']) as $use) {
                        $consumer = get_post($use['post_id']);
                        $source = in_array($consumer->post_type, ['wp_block', 'wp_template'], true) ? ($consumer->post_type === 'wp_template' ? DynamicPolicy::sourceType($consumer->post_name) : '') : $consumer->post_type;
                        if ($consumer->post_type === 'wp_block') {
                            DynamicPolicy::propertyValues(get_post_meta($consumer->ID, 'etch_component_properties', true) ?: [], [], '', [], $after);
                        }
                        $budget = null;
                        DynamicPolicy::document(parse_blocks($consumer->post_content), $source, '', [], 0, $budget, $after);
                    }
                }
            }
            if (count($after) > 1000 || strlen(wp_json_encode($after)) > 1048576) {
                throw new InvalidArgumentException('Loop collection exceeds its budget.');
            }
            $wire = wp_json_encode((object) $after);
            if (StyleAbilities::fingerprint((array) json_decode($wire, true)) !== StyleAbilities::fingerprint($after)) {
                throw new InvalidArgumentException('Native decoding would alter unknown data; write refused.');
            }
            $request = new WP_REST_Request('PUT', '/etch-api/loops');
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode((object) $after));
            if ($error = EtchGateway::permission($request)) {
                return $error;
            }
            if (!empty($input['dry_run'])) {
                return ['revision' => StyleAbilities::fingerprint($before), 'dry_run' => true, 'changed' => false];
            }
            if (!hash_equals(StyleAbilities::fingerprint(self::state()), $input['expected_revision'])) {
                return self::conflict(StyleAbilities::fingerprint(self::state()));
            }
            $snapshots = get_option('etchwp_mcp_loop_recovery', []);
            $snapshotId = 'loops-' . bin2hex(random_bytes(8));
            $snapshots[$snapshotId] = ['state' => $before, 'created_gmt' => gmdate('c')];
            if (!update_option('etchwp_mcp_loop_recovery', array_slice($snapshots, -5, null, true), false)) {
                throw new InvalidArgumentException('Loop backup failed; no native write dispatched.');
            }
            $dispatched = true;
            MutationGuard::check();
            $response = rest_do_request($request);
            if (is_wp_error($response) || $response->is_error() || StyleAbilities::fingerprint(self::state()) !== StyleAbilities::fingerprint($after)) {
                return new WP_Error('etchwp_mcp_loop_save', 'Native loop save failed/transformed; inspect before retrying. No rollback guarantee.', ['snapshot_id' => $snapshotId]);
            }
            return ['changed' => $before !== $after, 'revision' => StyleAbilities::fingerprint($after), 'snapshot_id' => $snapshotId, 'summary' => array_column($input['operations'], 'op')];
        } catch (\Throwable $error) {
            return new WP_Error('etchwp_mcp_dynamic_change', $dispatched ? 'Native query save failed after dispatch; inspect before retrying. A partial write may have occurred.' : ($error instanceof InvalidArgumentException ? $error->getMessage() : 'Native query validation failed.'), ['snapshot_id' => $snapshotId, 'save_dispatched' => $dispatched]);
        } finally {
            if ($dispatched && class_exists(\Etch\Blocks\Global\Utilities\LoopHandlerManager::class)) {
                \Etch\Blocks\Global\Utilities\LoopHandlerManager::reset();
                \Etch\Blocks\Global\CachedLoopPresets::clear_cache();
            }
        }
    }

    private static function conflict(string $revision): WP_Error
    {
        return new WP_Error('etchwp_mcp_revision_conflict', 'Native loops changed; inspect and rebase.', ['status' => 409, 'current_revision' => $revision]);
    }
}
