<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;

/** Native component/template documents, with explicit global effects and recovery. */
final class LibraryAbilities
{
    public static function register(): void
    {
        $properties = ['kind' => ['type' => 'string', 'enum' => ['components', 'templates', 'template-parts']],
            'id' => ['type' => 'integer', 'minimum' => 1], 'native_id' => ['type' => 'string', 'maxLength' => 400], 'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
            'search' => ['type' => 'string', 'maxLength' => 200],
            'mode' => ['type' => 'string', 'enum' => ['document', 'usage', 'raw']],
            'action' => ['type' => 'string', 'enum' => ['create', 'update', 'edit', 'duplicate', 'delete', 'purge', 'restore', 'assign', 'unassign']],
            'expected_revision' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
            'fields' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'maxLength' => 200], 'description' => ['type' => 'string', 'maxLength' => 2000],
                'area' => ['type' => 'string', 'maxLength' => 200], 'key' => ['type' => 'string', 'maxLength' => 100], 'slug' => ['type' => 'string', 'maxLength' => 200],
                'blocks' => ['type' => 'array', 'items' => ['type' => 'object'], 'maxItems' => 2000],
                'properties' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'object']]], 'additionalProperties' => false],
            'operations' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'object']],
            'acknowledge_permanent_deletion' => ['type' => 'boolean'], 'dry_run' => ['type' => 'boolean'], 'acknowledge_hierarchy_effect' => ['type' => 'boolean'], 'acknowledge_global_effect' => ['type' => 'boolean'],
            'snapshot_id' => ['type' => 'string', 'maxLength' => 64], 'page_id' => ['type' => 'integer', 'minimum' => 1],
            'expected_page_revision' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$']];
        foreach (['inspect-library', 'manage-library'] as $name) {
            $read = $name === 'inspect-library';
            $allowed = $read ? array_intersect_key($properties, array_flip(['kind', 'id', 'native_id', 'page', 'search', 'mode', 'expected_revision'])) : $properties;
            wp_register_ability('etchwp-mcp/' . $name, ['label' => ucwords(str_replace('-', ' ', $name)), 'category' => 'etchwp-mcp',
                'description' => $read ? 'Inspect authorized native component/template records, complete paginated raw JSON, revisions and usage without importing theme templates.' : 'Manage native components/templates and page assignments. Delete permanently removes native definitions with acknowledge_permanent_deletion:true; purge and untrash support legacy trashed records only. Snapshot recreation uses a new ID. Required revision/global acknowledgement; hierarchy deletion/slug changes also need acknowledge_hierarchy_effect after inspecting effects. Dry-run and bounded snapshots; see guide.',
                'input_schema' => ['type' => 'object', 'properties' => $allowed, 'required' => $read ? ['kind'] : ['kind', 'action'], 'additionalProperties' => false],
                'output_schema' => ['type' => 'object'], 'permission_callback' => 'is_user_logged_in',
                'execute_callback' => [self::class, $read ? 'inspect' : 'manage'],
                'meta' => ['public' => false, 'mcp' => ['public' => true, 'type' => 'tool'], 'annotations' => ['readonly' => $read, 'destructive' => !$read, 'idempotent' => $read]]]);
        }
    }

    private static function postType(string $kind): string
    {
        return match ($kind) {
            'components' => 'wp_block',
            'templates' => 'wp_template',
            'template-parts' => 'wp_template_part',
        };
    }

    private static function post(string $kind, int $id, bool $edit = true): \WP_Post
    {
        clean_post_cache($id);
        $post = get_post($id);
        if (
            !$post || $post->post_type !== self::postType($kind) || !current_user_can($edit ? 'edit_post' : 'read_post', $id) ||
            ($kind === 'components' && !get_post_meta($id, 'etch_component_html_key', true))
        ) {
            throw new InvalidArgumentException('Native library record is missing or unauthorized.');
        }
        if ($kind !== 'components' && !has_term(get_stylesheet(), 'wp_theme', $id)) {
            throw new InvalidArgumentException('Template belongs to another theme.');
        }
        return $post;
    }

    private static function data(string $kind, \WP_Post $post): array
    {
        return ['id' => $post->ID, 'name' => $post->post_title, 'slug' => $post->post_name, 'description' => $post->post_excerpt, 'status' => $post->post_status,
            'blocks' => parse_blocks($post->post_content), 'properties' => $kind === 'components' ? (get_post_meta($post->ID, 'etch_component_properties', true) ?: []) : [],
            'key' => $kind === 'components' ? get_post_meta($post->ID, 'etch_component_html_key', true) : '',
            'area' => $kind === 'template-parts' ? (wp_get_object_terms($post->ID, 'wp_template_part_area', ['fields' => 'names'])[0] ?? WP_TEMPLATE_PART_AREA_UNCATEGORIZED) : null,
            'theme' => $kind !== 'components' ? wp_get_object_terms($post->ID, 'wp_theme', ['fields' => 'names']) : []];
    }

    public static function revision(string $kind, int $id): string
    {
        return hash('sha256', wp_json_encode(self::data($kind, self::post($kind, $id))));
    }

    private static function partRoute(array $input): string
    {
        $prefix = get_stylesheet() . '//';
        $id = $input['native_id'];
        $slug = substr($id, strlen($prefix));
        if ($input['kind'] !== 'template-parts' || isset($input['id']) || !str_starts_with($id, $prefix) || $slug === '' || sanitize_title($slug) !== $slug) {
            throw new InvalidArgumentException('Use a native template-part ID from the current theme.');
        }
        return '/wp/v2/template-parts/' . $id;
    }

    private static function updatePart(array $input): array|WP_Error
    {
        $snapshot = null;
        $dispatched = false;
        try {
            $route = self::partRoute($input);
            $before = NativeResource::request('GET', $route, ['context' => 'edit']);
            NativeResource::expect($before, $input);
            $action = $input['action'];
            $fields = $input['fields'] ?? [];
            if ($action === 'restore') {
                $fields = NativeResource::restore('template-part', $input['snapshot_id'] ?? '', $route);
            } elseif (!in_array($action, ['update', 'edit'], true) || array_diff(array_keys($fields), ['name', 'description', 'area', 'blocks'])) {
                throw new InvalidArgumentException('Update, edit or restore this template part through its native identity.');
            }
            $old = $before['content']['raw'];
            $editor = new BlockEditor($action === 'restore' ? serialize_blocks($fields['blocks']) : $old);
            if ($action === 'edit') {
                $editor->apply($input['operations'] ?? []);
            } elseif ($action !== 'restore' && isset($fields['blocks'])) {
                $editor->apply([['op' => 'replace', 'blocks' => $fields['blocks']]]);
            }
            $content = $editor->content();
            if (($error = self::partContentError($content)) !== null) {
                return $error;
            }
            if (($before['source'] !== 'custom' || $action === 'restore') && (ScriptPolicy::effectiveInventory(parse_blocks($content)) || $old !== $content && wp_kses_post($content) !== $content)) {
                ScriptPolicy::requirePermission();
            }
            $payload = array_intersect_key($fields, array_flip(['area', 'description']));
            $payload['title'] = $fields['name'] ?? $before['title']['raw'];
            $payload['content'] = $content;
            NativeResource::prepare('PUT', $route, $payload);
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'revision' => NativeResource::revision($before)];
            }
            $snapshot = NativeResource::snapshot('template-part', $route, ['name' => $before['title']['raw'], 'blocks' => parse_blocks($old), 'area' => $before['area'], 'description' => $before['description']]);
            NativeResource::expect(NativeResource::request('GET', $route, ['context' => 'edit']), $input);
            $dispatched = true;
            $after = NativeResource::request('PUT', $route, $payload);
            if (empty($after['wp_id']) || parse_blocks($after['content']['raw']) !== parse_blocks($content) || $after['title']['raw'] !== $payload['title']) {
                throw new InvalidArgumentException('The native template-part save transformed the requested content.');
            }
            return ['id' => $after['wp_id'], 'native_id' => $after['id'], 'changed' => true, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }

    private static function partContentError(string $content): ?WP_Error
    {
        return !current_user_can('unfiltered_html') && wp_kses_post($content) !== $content
            ? new WP_Error('etchwp_mcp_html_denied', 'WordPress HTML filtering would change this template part.')
            : null;
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        try {
            if (!is_user_logged_in()) {
                throw new InvalidArgumentException('Library read denied.');
            }
            $kind = $input['kind'];
            if (isset($input['native_id'])) {
                $native = NativeResource::request('GET', self::partRoute($input), ['context' => 'edit']);
                if (isset($input['expected_revision'])) {
                    NativeResource::expect($native, $input);
                }
                return NativeResource::document($native, $input);
            }
            $route = $kind === 'template-parts' ? '/wp/v2/template-parts' : '/etch-api/' . $kind . (isset($input['id']) ? '/' . $input['id'] : '');
            if ($error = EtchGateway::permission(new WP_REST_Request('GET', $route))) {
                return $error;
            }
            $page = $input['page'] ?? 1;
            if (!isset($input['id'])) {
                $query = new \WP_Query(['post_type' => self::postType($kind), 'post_status' => ['publish', 'draft', 'private', 'trash'],
                    'posts_per_page' => 20, 'paged' => $page, 's' => $input['search'] ?? '', 'orderby' => 'ID', 'order' => 'ASC']);
                $items = [];
                foreach ($query->posts as $post) {
                    try {
                        $record = self::post($kind, $post->ID, false);
                        $items[] = ['id' => $record->ID, 'name' => $record->post_title, 'slug' => $record->post_name, 'status' => $record->post_status, 'revision' => hash('sha256', wp_json_encode(self::data($kind, $record)))];
                    } catch (InvalidArgumentException $error) {
                        continue;
                    }
                }
                if ($kind === 'template-parts') {
                    $themeParts = array_values(array_filter(get_block_templates([], 'wp_template_part'), static fn (\WP_Block_Template $part): bool => $part->source === 'theme' && $part->theme === get_stylesheet() && stripos($part->title, $input['search'] ?? '') !== false));
                    $themeParts = array_map(static fn (\WP_Block_Template $part): array => ['native_id' => $part->id, 'name' => $part->title, 'slug' => $part->slug, 'area' => $part->area], $themeParts);
                    return ['items' => $items, 'theme_parts' => array_slice($themeParts, ($page - 1) * 20, 20), 'page' => $page, 'has_more' => $query->max_num_pages > $page || count($themeParts) > $page * 20];
                }
                return ['items' => $items, 'page' => $page, 'has_more' => $query->max_num_pages > $page,
                    'selection' => 'Current-theme database templates follow WordPress slug hierarchy (single, single-{post_type}, archive, archive-{post_type}, page, index); no invented condition fields or theme import on read.'];
            }
            $post = self::post($kind, $input['id'], false);
            $data = self::data($kind, $post);
            $revision = hash('sha256', wp_json_encode($data));
            if (isset($input['expected_revision']) && !hash_equals($revision, $input['expected_revision'])) {
                return self::conflict($revision);
            }
            $snapshots = get_option('etchwp_mcp_library_recovery', []);
            $recovery = [];
            foreach ($snapshots as $id => $snapshot) {
                if ($snapshot['kind'] === $kind && $snapshot['id'] === $post->ID) {
                    $recovery[] = ['snapshot_id' => $id, 'created_gmt' => $snapshot['created_gmt']];
                }
            }
            if (($input['mode'] ?? '') === 'usage') {
                return ['id' => $post->ID, 'revision' => $revision, 'items' => self::visibleUses(self::usage($kind, $post->ID)), 'snapshots' => $recovery];
            }
            $bytes = wp_json_encode($data);
            if (($input['mode'] ?? '') === 'raw' || strlen($bytes) > 131072) {
                return ['id' => $post->ID, 'revision' => $revision, 'encoding' => 'base64', 'content' => base64_encode(substr($bytes, ($page - 1) * 32768, 32768)),
                    'has_more' => strlen($bytes) > $page * 32768, 'sha256' => hash('sha256', $bytes), 'snapshots' => $recovery];
            }
            $sources = [];
            $visit = static function (array $blocks, array $prefix = []) use (&$visit, &$sources): void {
                foreach ($blocks as $index => $block) {
                    $path = [...$prefix, $index];
                    if (is_array($block['attrs']['script'] ?? null)) {
                        $sources[] = ['path' => $path, 'source' => ScriptPolicy::source($block['attrs']['script'])];
                    }
                    $visit($block['innerBlocks'] ?? [], $path);
                }
            };
            $visit($data['blocks']);
            $result = ['document' => $data, 'revision' => $revision, 'snapshots' => $recovery];
            if ($sources && strlen(wp_json_encode($result + ['script_sources' => $sources])) <= 131072) {
                $result['script_sources'] = $sources;
            }
            return $result;
        } catch (InvalidArgumentException | \TypeError $error) {
            return new WP_Error('etchwp_mcp_library_read', $error->getMessage());
        }
    }

    private static function visibleUses(array $uses): array
    {
        return array_values(array_filter($uses, static fn (array $use): bool => !isset($use['post_id']) || current_user_can('read_post', $use['post_id'])));
    }

    public static function usage(string $kind, int $id): array
    {
        global $wpdb;
        $target = get_post($id);
        $found = [];
        if ($kind === 'templates') {
            $originalSlug = $target->post_status === 'trash' ? (string) get_post_meta($id, '_wp_desired_post_slug', true) : '';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact template slug and legacy trash slug reference lookup before deletion.
            $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON p.ID=m.post_id WHERE m.meta_key='_wp_page_template' AND (BINARY m.meta_value=BINARY %s OR BINARY m.meta_value=BINARY %s) AND p.post_type NOT IN ('revision','attachment') LIMIT 10001", $target->post_name, $originalSlug !== '' ? $originalSlug : $target->post_name));
            if ($wpdb->last_error || count($ids) > 10000) {
                throw new InvalidArgumentException('Template reference query failed or exceeds 10000 records.');
            }
            foreach ($ids as $postId) {
                $found[] = ['post_id' => (int) $postId, 'status' => get_post_status((int) $postId), 'certainty' => 'confirmed', 'reference' => 'explicit-template-assignment'];
            }
            $effect = self::hierarchyEffect($originalSlug !== '' ? $originalSlug : $target->post_name);
            if ($effect !== null) {
                $found[] = $effect;
            }
            return $found;
        }
        $offset = 0;
        $bytes = 0;
        $scanned = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded raw content scan includes unpublished consumers.
            $posts = $wpdb->get_results($wpdb->prepare("SELECT ID, post_content, post_status FROM {$wpdb->posts} WHERE ID > %d AND post_type NOT IN ('revision','attachment') ORDER BY ID LIMIT 100", $offset));
            if ($wpdb->last_error) {
                throw new InvalidArgumentException('Reference query failed.');
            }
            foreach ($posts as $post) {
                $offset = (int) $post->ID;
                $bytes += strlen($post->post_content);
                if ($bytes > 16777216 || ++$scanned > 10000) {
                    throw new InvalidArgumentException('Reference scan exceeds 16 MiB.');
                }
                if ((int) $post->ID === $id) {
                    continue;
                }
                $refs = [];
                $part = $kind === 'template-parts' ? (get_post_meta($id, '_wp_desired_post_slug', true) ?: $target->post_name) : null;
                self::references(parse_blocks($post->post_content), $refs, 0, $part);
                if (in_array($part ?? $id, $refs, true)) {
                    $found[] = ['post_id' => (int) $post->ID, 'status' => $post->post_status, 'certainty' => 'confirmed', 'reference' => $kind === 'components' ? 'component-instance' : 'template-part-block'];
                }
            }
        } while (count($posts) === 100);
        return $found;
    }

    private static function sourceType(string $slug): string
    {
        if ($slug === 'page' || str_starts_with($slug, 'page-')) {
            return 'page';
        }
        $types = get_post_types([], 'names');
        usort($types, static fn($a, $b): int => strlen($b) <=> strlen($a));
        foreach ($types as $type) {
            if ($slug === 'single-' . $type || str_starts_with($slug, 'single-' . $type . '-')) {
                return $type;
            }
        }
        return '';
    }

    private static function hierarchyEffect(string $slug): ?array
    {
        if (!preg_match('/\A(?:index|front-page|home|singular|single(?:-.+)?|page(?:-.+)?|archive(?:-.+)?|author(?:-.+)?|date|search|404|attachment(?:-.+)?|taxonomy(?:-.+)?|category(?:-.+)?|tag(?:-.+)?)\z/', $slug)) {
            return null;
        }
        $source = self::sourceType($slug);
        if (str_starts_with($slug, 'archive-') && post_type_exists(substr($slug, 8))) {
            $source = substr($slug, 8);
        }
        $query = new \WP_Query(['post_type' => $source ?: array_values(get_post_types(['public' => true])), 'post_status' => 'publish', 'posts_per_page' => 20, 'orderby' => 'ID', 'order' => 'ASC']);
        $sample = [];
        foreach ($query->posts as $post) {
            if (current_user_can('read_post', $post->ID)) {
                $sample[] = $post->ID;
            }
        }
        return ['certainty' => 'potential', 'reference' => 'wordpress-template-hierarchy', 'slug' => $slug,
            'source_post_type' => $source ?: null, 'potential_content_count' => (int) $query->found_posts, 'sample_post_ids' => $sample,
            'note' => 'Potential global selection, including future content. More-specific templates, theme files, query context and filters can take precedence; this is not a confirmed assignment.'];
    }

    private static function references(array $blocks, array &$refs, int $depth = 0, ?string $part = null): void
    {
        if ($depth > 32) {
            throw new InvalidArgumentException('Reference nesting exceeds budget.');
        }
        foreach ($blocks as $block) {
            if (in_array($block['blockName'] ?? '', ['etch/component', 'core/block'], true)) {
                $refs[] = $block['attrs']['ref'] ?? 0;
            }
            if ($part !== null && ($block['blockName'] ?? '') === 'core/template-part' && ($block['attrs']['theme'] ?? get_stylesheet()) === get_stylesheet() && ($block['attrs']['slug'] ?? '') === $part) {
                $refs[] = $part;
            }
            self::references($block['innerBlocks'] ?? [], $refs, $depth + 1, $part);
        }
    }

    public static function manage(mixed $input): array|WP_Error
    {
        return MutationGuard::run('LibraryAbilities:manage', static fn() => self::manageLocked($input));
    }

    private static function manageLocked(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        $dispatched = false;
        $snapshotId = null;
        try {
            if (!is_user_logged_in() || empty($input['acknowledge_global_effect'])) {
                throw new InvalidArgumentException('Library mutations require native global permissions and acknowledge_global_effect:true. Native definitions are published and can affect existing visitors.');
            }
            if (strlen(wp_json_encode($input)) > 1048576) {
                throw new InvalidArgumentException('Library request exceeds 1 MiB.');
            }
            if (isset($input['native_id'])) {
                return self::updatePart($input);
            }
            $kind = $input['kind'];
            $action = $input['action'];
            $part = $kind === 'template-parts';
            $allowedFields = match ($kind) {
                'components' => ['name', 'description', 'key', 'blocks', 'properties'],
                'templates' => ['name', 'slug', 'blocks'],
                'template-parts' => ['name', 'description', 'slug', 'area', 'blocks'],
            };
            $recreate = $action === 'restore' && !get_post($input['id'] ?? 0);
            $recreateFields = null;
            if ($recreate) {
                $backup = get_option('etchwp_mcp_library_recovery', [])[$input['snapshot_id'] ?? ''] ?? null;
                if (!$backup || $backup['kind'] !== $kind || $backup['id'] !== ($input['id'] ?? 0) || !hash_equals(hash('sha256', wp_json_encode($backup['data'])), $input['expected_revision'] ?? '')) {
                    throw new InvalidArgumentException('Deleted-record recovery requires its matching backup and original fingerprint.');
                }
                $recreateFields = array_intersect_key($backup['data'], array_flip($allowedFields));
                $action = 'create';
            }
            $post = $action === 'create' ? null : self::post($kind, $input['id'] ?? 0);
            if ($post && !hash_equals(self::revision($kind, $post->ID), $input['expected_revision'] ?? '')) {
                return self::conflict(self::revision($kind, $post->ID));
            }
            $before = $post ? self::data($kind, $post) : null;
            $purge = $action === 'purge';
            if ($purge && (!$post || $post->post_status !== 'trash' || empty($input['acknowledge_permanent_deletion']) && empty($input['dry_run']))) {
                throw new InvalidArgumentException('Purge requires a trashed record and acknowledge_permanent_deletion:true.');
            }
            $deleting = $action === 'delete' || $purge;
            $untrash = $post && $post->post_status === 'trash' && $action === 'restore';
            if ($post && $post->post_status === 'trash' && !$untrash && !$purge) {
                throw new InvalidArgumentException('Restore the trashed definition before editing or assigning it.');
            }
            if ($before && strlen(wp_json_encode($before)) > 1048576) {
                throw new InvalidArgumentException('Library recovery budget is 1 MiB per record; raw inspection remains available.');
            }
            if (in_array($action, ['assign', 'unassign'], true)) {
                return self::assign($input, $post);
            }
            $fields = $recreateFields ?? ($input['fields'] ?? []);
            if (($deleting || $untrash) && ($fields || !empty($input['operations']))) {
                throw new InvalidArgumentException('Trash/restore does not accept field edits; edit the restored definition separately.');
            }
            $restoreStatus = $untrash ? get_post_meta($post->ID, '_wp_trash_meta_status', true) : null;
            if ($untrash && !in_array($restoreStatus, ['publish', 'draft', 'private', 'pending', 'future'], true)) {
                throw new InvalidArgumentException('The native pre-trash status cannot be verified; restore refused.');
            }
            $restoreSlug = $untrash ? (metadata_exists('post', $post->ID, '_wp_desired_post_slug') ? (string) get_post_meta($post->ID, '_wp_desired_post_slug', true) : $post->post_name) : null;
            if ($action === 'restore' && !$untrash) {
                $snapshot = get_option('etchwp_mcp_library_recovery', [])[$input['snapshot_id'] ?? ''] ?? null;
                if (!$snapshot || $snapshot['kind'] !== $kind || $snapshot['id'] !== $post->ID) {
                    throw new InvalidArgumentException('Snapshot does not belong to this record.');
                }
                $fields = array_intersect_key($snapshot['data'], array_flip($allowedFields));
            }
            if ($action === 'duplicate') {
                $fields = array_replace(array_intersect_key($before, array_flip($kind === 'components' ? ['name', 'description', 'blocks', 'properties'] : ['name', 'slug', 'blocks'])), $fields);
                if ($kind === 'components' && !isset($fields['key'])) {
                    throw new InvalidArgumentException('A duplicate component requires a unique native key.');
                }
                if ($kind !== 'components' && ($fields['slug'] ?? '') === $post->post_name) {
                    throw new InvalidArgumentException('A duplicate template requires a distinct slug.');
                }
            }
            if ($part && $post && $action !== 'duplicate' && isset($fields['slug']) && $fields['slug'] !== $post->post_name) {
                throw new InvalidArgumentException('The native template-part update route keeps the existing slug.');
            }
            if (array_diff(array_keys($fields), $allowedFields)) {
                throw new InvalidArgumentException('Fields are not supported by this native record kind.');
            }
            foreach (['name', 'description', 'slug'] as $plain) {
                if (isset($fields[$plain]) && (!is_string($fields[$plain]) || sanitize_text_field($fields[$plain]) !== $fields[$plain])) {
                    throw new InvalidArgumentException('Native names/descriptions/slugs require plain text.');
                }
            }
            if (isset($fields['key']) || $untrash && $kind === 'components') {
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Preserve native metadata selection and exclude target record; performance tradeoff documented in README.
                $collisions = get_posts(['post_type' => 'wp_block', 'post_status' => ['publish', 'draft', 'private', 'pending', 'future', 'trash'], 'meta_key' => 'etch_component_html_key', 'meta_value' => $fields['key'] ?? $before['key'], 'post__not_in' => $action === 'duplicate' ? [] : [$post->ID ?? 0], 'numberposts' => 1]);
                if ($collisions) {
                    throw new InvalidArgumentException('Component key already exists.');
                }
            }
            if (isset($fields['slug']) && ($fields['slug'] === '' || sanitize_key($fields['slug']) !== $fields['slug'])) {
                throw new InvalidArgumentException('Template slugs must already match native sanitized slug syntax.');
            }
            if ($untrash && wp_unique_post_slug($restoreSlug, $post->ID, $restoreStatus, $post->post_type, $post->post_parent) !== $restoreSlug) {
                throw new InvalidArgumentException('The original native slug is now occupied; reconcile the collision before restoring.');
            }
            $blocks = $fields['blocks'] ?? ($before['blocks'] ?? []);
            if ($action === 'edit') {
                $editor = new BlockEditor($post->post_content);
                $editor->apply($input['operations'] ?? []);
                $blocks = parse_blocks($editor->content());
                $fields['blocks'] = $blocks;
            } elseif (isset($fields['blocks']) && !($action === 'duplicate' && !isset($input['fields']['blocks'])) && $action !== 'restore' && !$recreate) {
                $editor = new BlockEditor('');
                $editor->apply([['op' => 'replace', 'blocks' => $blocks]]);
            }
            new BlockEditor(serialize_blocks($blocks));
            ScriptPolicy::requireForChange($before['blocks'] ?? [], $blocks);
            if (in_array($action, ['duplicate', 'restore'], true) && ScriptPolicy::effectiveInventory($blocks)) {
                ScriptPolicy::requirePermission();
            }
            if (!current_user_can('unfiltered_html') && wp_kses_post(serialize_blocks($blocks)) !== serialize_blocks($blocks)) {
                throw new InvalidArgumentException('Native HTML filtering would change this library content; save refused.');
            }
            if (!$deleting) {
                NativeBlocks::graph($blocks, $action === 'duplicate' ? 0 : ($post->ID ?? 0));
            }
            if (isset($fields['properties'])) {
                NativeBlocks::properties($fields['properties']);
            }
            if (isset($fields['key']) && !preg_match('/\A[A-Z][a-zA-Z0-9]*\z/', $fields['key'])) {
                throw new InvalidArgumentException('Native component keys start with a capital letter and contain only letters/digits.');
            }
            if ($kind === 'components' && ($action === 'create' || $action === 'duplicate') && !isset($fields['key'])) {
                throw new InvalidArgumentException('Creating a component requires a key.');
            }
            if (($deleting || $untrash) && !current_user_can('delete_post', $post->ID)) {
                throw new InvalidArgumentException('Native object deletion denied.');
            }
            if ($deleting && empty($input['acknowledge_permanent_deletion']) && empty($input['dry_run'])) {
                throw new InvalidArgumentException('Permanent deletion requires acknowledge_permanent_deletion:true.');
            }
            $method = $deleting ? 'DELETE' : (($action === 'create' || $action === 'duplicate') ? 'POST' : 'PUT');
            $route = $part
                ? '/wp/v2/template-parts' . ($method === 'POST' || $purge || $untrash ? '' : '/' . get_stylesheet() . '//' . $post->post_name)
                : '/etch-api/' . $kind . ($method === 'POST' ? '' : '/' . $post->ID);
            if ($method === 'POST') {
                $type = get_post_type_object(self::postType($kind));
                if (!$type || !current_user_can($type->cap->create_posts) || !current_user_can($type->cap->publish_posts)) {
                    throw new InvalidArgumentException('WordPress denied creation of a published library record.');
                }
            }
            $request = new WP_REST_Request($method, $route);
            $request->set_url_params(['id' => (string) ($post->ID ?? 0)]);
            $payload = $kind === 'components' ? $fields : ['post_title' => $fields['name'] ?? ($post->post_title ?? 'New template')];
            if ($kind === 'templates') {
                if (isset($fields['blocks'])) {
                    $payload['post_content'] = wp_slash(serialize_blocks($blocks));
                }
                if (isset($fields['slug'])) {
                    $payload['post_name'] = $fields['slug'];
                }
            }
            if ($part) {
                $payload = $deleting ? ['force' => true] : array_intersect_key($fields, array_flip(['description', 'slug', 'area']));
                if (isset($fields['name'])) {
                    $payload['title'] = $fields['name'];
                }
                if (isset($fields['blocks'])) {
                    $payload['content'] = serialize_blocks($blocks);
                }
                if ($purge || $untrash) {
                    $request = new WP_REST_Request('GET', $route);
                }
            }
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode($payload));
            if ($part && !$purge && !$untrash) {
                $request = NativeResource::prepare($method, $route, $payload);
            } elseif ($error = EtchGateway::permission($request)) {
                return $error;
            }
            $effects = [];
            $protectReferences = $post && $action !== 'duplicate' && ((isset($fields['key']) && $fields['key'] !== $before['key']) || $deleting || isset($fields['properties']) && $fields['properties'] !== $before['properties'] || isset($fields['slug']) && $fields['slug'] !== $before['slug']);
            if ($protectReferences) {
                $effects = self::usage($kind, $post->ID);
                if ($kind === 'templates' && isset($fields['slug']) && $fields['slug'] !== $before['slug']) {
                    $newEffect = self::hierarchyEffect($fields['slug']);
                    if ($newEffect !== null) {
                        $effects[] = $newEffect;
                    }
                }
                $confirmed = array_values(array_filter($effects, static fn($use): bool => $use['certainty'] === 'confirmed'));
                if ($confirmed) {
                    return new WP_Error('etchwp_mcp_library_referenced', 'Confirmed consumers must be migrated before deletion/key/property/slug changes.', ['references' => self::visibleUses($confirmed), 'effects' => self::visibleUses($effects)]);
                }
                if ($effects && empty($input['acknowledge_hierarchy_effect']) && empty($input['dry_run'])) {
                    return new WP_Error('etchwp_mcp_template_hierarchy_effect', 'Inspect potential hierarchy consumers and set acknowledge_hierarchy_effect:true to proceed.', ['effects' => self::visibleUses($effects)]);
                }
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'summary' => $action, 'revision' => $post ? self::revision($kind, $post->ID) : null, 'effects' => self::visibleUses($effects), 'requires_permanent_deletion_acknowledgement' => $deleting && empty($input['acknowledge_permanent_deletion']), 'requires_hierarchy_acknowledgement' => (bool) $effects && empty($input['acknowledge_hierarchy_effect'])];
            }
            if ($post && !hash_equals(self::revision($kind, $post->ID), $input['expected_revision'])) {
                return self::conflict(self::revision($kind, $post->ID));
            }
            $snapshotId = null;
            if ($before) {
                $snapshots = get_option('etchwp_mcp_library_recovery', []);
                $snapshotId = 'library-' . bin2hex(random_bytes(8));
                $snapshots[$snapshotId] = ['kind' => $kind, 'id' => $post->ID, 'created_gmt' => gmdate('c'), 'data' => $before];
                if (!update_option('etchwp_mcp_library_recovery', array_slice($snapshots, -10, null, true), false)) {
                    throw new InvalidArgumentException('Recovery backup failed; native write was not dispatched.');
                }
            }
            if ($protectReferences) {
                $late = array_values(array_filter(self::usage($kind, $post->ID), static fn($use): bool => $use['certainty'] === 'confirmed'));
                if ($late) {
                    return new WP_Error('etchwp_mcp_library_referenced', 'Confirmed references appeared or remain before persistence; migrate consumers first.', ['references' => self::visibleUses($late), 'snapshot_id' => $snapshotId, 'save_dispatched' => false]);
                }
            }
            MutationGuard::check();
            $dispatched = true;
            if ($deleting) {
                $saved = $purge ? wp_delete_post($post->ID, true) : rest_do_request($request);
                if (!$saved || is_wp_error($saved) || ($saved instanceof \WP_REST_Response && $saved->is_error()) || get_post($post->ID)) {
                    return new WP_Error('etchwp_mcp_purge_failed', 'Permanent deletion could not be verified; inspect before retrying.', ['snapshot_id' => $snapshotId]);
                }
                return ['id' => $post->ID, 'changed' => true, 'summary' => $action, 'deletion' => 'permanent', 'revision' => null, 'previous_revision' => $input['expected_revision'], 'snapshot_id' => $snapshotId, 'effects' => self::visibleUses($effects), 'recovery' => 'Snapshot recreation uses a new ID; reconcile consumers.'];
            }
            if ($untrash) {
                // Restore the verified native status; never publish a previously draft definition.
                $publish = static fn($status, $id): string => $id === $post->ID ? $restoreStatus : $status;
                add_filter('wp_untrash_post_status', $publish, 10, 2);
                try {
                    $saved = wp_untrash_post($post->ID);
                } finally {
                    remove_filter('wp_untrash_post_status', $publish, 10);
                }
                $response = $saved && get_post_status($post->ID) === $restoreStatus ? new \WP_REST_Response(['id' => $post->ID]) : new WP_Error('etchwp_mcp_untrash_failed', 'Native WordPress restore failed.');
            } else {
                MutationGuard::check();
                $response = rest_do_request($request);
            }
            if (is_wp_error($response) || $response->is_error()) {
                return new WP_Error('etchwp_mcp_library_save', 'Native save failed; inspect before retrying. A partial write may have occurred.', ['snapshot_id' => $snapshotId]);
            }
            $data = $response->get_data();
            $id = $method === 'POST' ? ($data[$part ? 'wp_id' : 'id'] ?? 0) : $post->ID;
            if ($action !== 'delete') {
                if ($untrash && $restoreSlug !== '' && get_post_field('post_name', $id) !== $restoreSlug) {
                    return new WP_Error('etchwp_mcp_library_transformed', 'Native restore changed the original slug, possibly due to a collision. A restore occurred; inspect and reconcile hierarchy/assignments.', ['id' => $id, 'snapshot_id' => $snapshotId, 'current_revision' => self::revision($kind, $id)]);
                }
                $actual = self::data($kind, self::post($kind, $id));
                foreach ($fields as $field => $expected) {
                    if ($field === 'blocks') {
                        $expected = parse_blocks(serialize_blocks($expected));
                    }
                    if (($actual[$field] ?? null) !== $expected) {
                        return new WP_Error('etchwp_mcp_library_transformed', 'Native save transformed authored data; a write occurred. Inspect before retrying.', ['snapshot_id' => $snapshotId, 'id' => $id]);
                    }
                }
            }
            return ['id' => $id, 'changed' => true, 'summary' => $action, 'snapshot_id' => $snapshotId, 'revision' => self::revision($kind, $id), 'effects' => self::visibleUses($effects), 'deletion' => null, 'status' => get_post_status($id), 'slug' => get_post_field('post_name', $id),
                'native_slug_normalized' => $untrash && $restoreSlug === '' && get_post_field('post_name', $id) !== '',
                'concurrency' => 'Optimistic; no atomicity or cross-hook rollback. Trash/restore preserves IDs. After external permanent deletion, snapshot recreation uses a new ID and requires consumer reconciliation.'];
        } catch (\Throwable $error) {
            return new WP_Error('etchwp_mcp_invalid_library_change', $dispatched ? 'Native library save failed after dispatch; inspect before retrying. A partial write may have occurred.' : ($error instanceof InvalidArgumentException ? $error->getMessage() : 'Native library validation failed.'), ['snapshot_id' => $snapshotId, 'save_dispatched' => $dispatched]);
        } finally {
            if ($dispatched && class_exists(\Etch\Blocks\Global\CachedPattern::class)) {
                \Etch\Blocks\Global\CachedPattern::clear_cache();
            }
        }
    }

    private static function assign(array $input, \WP_Post $template): array|WP_Error
    {
        if ($input['kind'] !== 'templates' || !PageAbilities::canEdit(['id' => $input['page_id'] ?? 0])) {
            throw new InvalidArgumentException('Template assignment requires an authorized page and a native template.');
        }
        clean_post_cache($input['page_id']);
        $page = get_post($input['page_id']);
        if (!hash_equals(PageAbilities::fingerprint($page), $input['expected_page_revision'] ?? '')) {
            return self::conflict(PageAbilities::fingerprint($page));
        }
        if ($input['action'] === 'assign') {
            $templateBlocks = parse_blocks($template->post_content);
            if (ScriptPolicy::effectiveInventory($templateBlocks)) {
                ScriptPolicy::requirePermission();
            }
        }
        $previous = get_post_meta($page->ID, '_wp_page_template', true);
        $slug = $input['action'] === 'unassign' ? 'default' : $template->post_name;
        if (empty($input['dry_run'])) {
            MutationGuard::check();
            update_post_meta($page->ID, '_wp_page_template', $slug);
            clean_post_cache($page->ID);
            if (get_post_meta($page->ID, '_wp_page_template', true) !== $slug) {
                return new WP_Error('etchwp_mcp_assignment_failed', 'Native page template metadata did not persist; inspect before retrying.');
            }
        }
        return ['id' => $page->ID, 'changed' => empty($input['dry_run']), 'template' => $slug, 'previous_template' => $previous, 'revision' => PageAbilities::fingerprint(get_post($page->ID))];
    }

    private static function conflict(string $revision): WP_Error
    {
        return new WP_Error('etchwp_mcp_revision_conflict', 'Library/page changed; inspect and rebase.', ['status' => 409, 'current_revision' => $revision]);
    }
}
