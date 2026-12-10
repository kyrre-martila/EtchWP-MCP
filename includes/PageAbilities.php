<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;
use WP_Post;
use WP_Query;

final class PageAbilities
{
    private static function siteReferenceGuard(?WP_Post $post, string $action, array $input, array $references): ?WP_Error
    {
        if (!$post || !$references) {
            return null;
        }
        if ($action === 'trash') {
            return new WP_Error('etchwp_mcp_site_referenced', 'Page has saved homepage/posts-page assignments. Reassign or clear them before trashing.', ['site_references' => $references]);
        }
        if ($action === 'update' && $post->post_status === 'publish' && isset($input['fields']['status']) && $input['fields']['status'] !== 'publish' && empty($input['acknowledge_global_effect'])) {
            return new WP_Error('etchwp_mcp_site_effect', 'Unpublishing a configured site page requires acknowledge_global_effect after reviewing its assignments.', ['site_references' => $references]);
        }
        return null;
    }

    private const ID = ['type' => 'integer', 'minimum' => 1];
    private const PAGE = ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000];
    private const PER_PAGE = ['type' => 'integer', 'minimum' => 1, 'maximum' => 50];
    private const HASH = ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'];

    public static function register(): void
    {
        $definitions = [
            'inspect-page' => [
                'description' => 'Read structured metadata (mode metadata), or explicit metadata-raw byte chunks. Read complete native blocks as paginated flat records with deterministic paths, page metadata, raw serialized bytes (base64 chunks), or WordPress revisions. Never truncates individual records; oversized records require raw mode. Fingerprint covers content and editable metadata. Read guide for reconstruction.',
                'input_schema' => self::object([
                    'id' => self::ID,
                    'mode' => ['type' => 'string', 'enum' => ['blocks', 'raw', 'metadata', 'metadata-raw', 'revisions']],
                    'path' => self::path(), 'page' => self::PAGE, 'per_page' => self::PER_PAGE,
                    'expected_revision' => self::HASH,
                ], ['id']),
                'execute_callback' => [self::class, 'inspect'],
                'permission_callback' => [self::class, 'canInspect'],
            ],
            'manage-page' => [
                'description' => 'Create a draft, update page metadata/status, duplicate to a draft, publish, trash, restore from trash, or restore a WordPress revision. Existing pages require expected_revision. dry_run validates without saving. No permanent deletion. Object, publish and Etch permissions apply.',
                'input_schema' => self::object([
                    'action' => ['type' => 'string', 'enum' => ['create', 'update', 'duplicate', 'publish', 'trash', 'restore', 'restore_revision']],
                    'id' => self::ID, 'expected_revision' => self::HASH,
                    'revision_id' => self::ID, 'dry_run' => ['type' => 'boolean'],
                    'acknowledge_global_effect' => ['type' => 'boolean'],
                    'fields' => self::object([
                        'title' => ['type' => 'string', 'maxLength' => 300],
                        'slug' => ['type' => 'string', 'maxLength' => 200],
                        'excerpt' => ['type' => 'string', 'maxLength' => 10000],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'pending', 'private', 'publish', 'future']],
                        'parent' => ['type' => 'integer', 'minimum' => 0],
                        'menu_order' => ['type' => 'integer'],
                        'date' => ['type' => 'string', 'format' => 'date-time'],
                    ], []),
                ], ['action']),
                'execute_callback' => [self::class, 'manage'],
                'permission_callback' => [self::class, 'canManage'],
            ],
            'edit-page' => [
                'description' => 'Apply 1–100 ordered native block operations in memory, then save once through Etch. Requires expected_revision. Supports insert/update/move/duplicate/remove/replace/replace-node and ephemeral named references. dry_run validates the entire batch without persistence. Read the authoring guide for operation schemas and native block examples. No atomic concurrency guarantee.',
                'input_schema' => self::object([
                    'id' => self::ID, 'expected_revision' => self::HASH,
                    'dry_run' => ['type' => 'boolean'],
                    'operations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'op' => ['type' => 'string', 'enum' => ['insert', 'update', 'move', 'duplicate', 'remove', 'replace', 'replace-node']],
                            'target' => ['oneOf' => [self::path(), ['type' => 'string', 'maxLength' => 64]]],
                            'parent' => ['oneOf' => [self::path(), ['type' => 'string', 'maxLength' => 64]]],
                            'index' => ['type' => 'integer', 'minimum' => 0],
                            'as' => ['type' => 'string', 'maxLength' => 64],
                            'block' => ['type' => 'object'], 'patch' => ['type' => 'object'],
                            'blocks' => ['type' => 'array', 'maxItems' => 2000, 'items' => ['type' => 'object']],
                        ],
                        'required' => ['op'], 'additionalProperties' => false,
                    ]],
                ], ['id', 'expected_revision', 'operations']),
                'execute_callback' => [self::class, 'edit'],
                'permission_callback' => [self::class, 'canEdit'],
            ],
        ];
        foreach ($definitions as $name => $definition) {
            $read = $name === 'inspect-page';
            wp_register_ability('etchwp-mcp/' . $name, $definition + [
                'label' => ucwords(str_replace('-', ' ', $name)), 'category' => 'etchwp-mcp',
                'output_schema' => ['type' => 'object'],
                'meta' => ['public' => false, 'mcp' => ['public' => true, 'type' => 'tool'],
                    'annotations' => ['readonly' => $read, 'destructive' => !$read, 'idempotent' => $read]],
            ]);
        }
    }

    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }

    private static function path(): array
    {
        return ['type' => 'array', 'maxItems' => 33, 'items' => ['type' => 'integer', 'minimum' => 0]];
    }

    public static function canInspect(mixed $input): bool
    {
        $id = ((array) $input)['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            return false;
        }
        $post = get_post($id);
        return $post && $post->post_type === 'page' && ReadAbilities::canRead() &&
            current_user_can('edit_post', $post->ID) && current_user_can('read_post', $post->ID);
    }

    public static function canManage(mixed $input): bool
    {
        $input = (array) $input;
        if (($input['action'] ?? '') === 'create') {
            return is_user_logged_in() && current_user_can('edit_pages');
        }
        return self::canInspect($input) && current_user_can('edit_pages') &&
            (!in_array($input['action'] ?? '', ['trash', 'restore'], true) || current_user_can('delete_post', $input['id'])) &&
            (($input['action'] ?? '') !== 'duplicate' || current_user_can('edit_pages'));
    }

    public static function canEdit(mixed $input): bool
    {
        return self::canInspect($input) && current_user_can('edit_pages');
    }

    public static function fingerprint(WP_Post $post): string
    {
        return hash('sha256', wp_json_encode([
            $post->ID, $post->post_content, $post->post_title, $post->post_name, $post->post_status,
            $post->post_excerpt, $post->post_parent, $post->menu_order, $post->post_date_gmt,
            $post->post_password, get_post_meta($post->ID, '_wp_page_template', true),
        ]));
    }

    private static function fresh(int $id): ?WP_Post
    {
        clean_post_cache($id);
        return get_post($id);
    }

    private static function conflict(?WP_Post $post, mixed $expected): ?WP_Error
    {
        if (!$post) {
            return new WP_Error('etchwp_mcp_page_unavailable', 'The page was removed. Inspect the page list again.');
        }
        $actual = self::fingerprint($post);
        return is_string($expected) && hash_equals($actual, $expected) ? null :
            new WP_Error('etchwp_mcp_revision_conflict', 'The page changed. Inspect again and rebase the operations.', ['status' => 409, 'current_revision' => $actual]);
    }

    private static function metadata(WP_Post $post): array
    {
        return [
            'id' => $post->ID, 'title' => $post->post_title, 'slug' => $post->post_name,
            'status' => $post->post_status, 'parent' => (int) $post->post_parent,
            'menu_order' => (int) $post->menu_order, 'author' => (int) $post->post_author,
            'date_gmt' => $post->post_date_gmt, 'modified_gmt' => $post->post_modified_gmt,
            'template' => get_post_meta($post->ID, '_wp_page_template', true),
            'excerpt' => $post->post_excerpt, 'revision' => self::fingerprint($post),
            'content_sha256' => hash('sha256', $post->post_content), 'content_bytes' => strlen($post->post_content),
        ];
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        if (!self::canInspect($input)) {
            return self::denied();
        }
        $post = self::fresh($input['id']);
        if (!$post) {
            return self::denied();
        }
        if (isset($input['expected_revision']) && ($error = self::conflict($post, $input['expected_revision']))) {
            return $error;
        }
        $mode = $input['mode'] ?? 'blocks';
        $page = $input['page'] ?? 1;
        $perPage = $input['per_page'] ?? 20;
        $metadata = self::metadata($post);
        $result = ['metadata' => $metadata, 'mode' => $mode, 'page' => $page];
        if (strlen(wp_json_encode($metadata)) > 65536 || $mode === 'metadata-raw') {
            $result['metadata'] = ['id' => $post->ID, 'revision' => self::fingerprint($post),
                'content_sha256' => hash('sha256', $post->post_content), 'content_bytes' => strlen($post->post_content)];
            $result['metadata_omitted'] = true;
            $result['metadata_retrieval'] = 'Use mode metadata-raw for complete JSON metadata in base64 byte chunks.';
        }
        if ($mode === 'metadata' && empty($result['metadata_omitted'])) {
            return $result + ['has_more' => false];
        }
        if ($mode === 'raw' || $mode === 'metadata-raw' || ($mode === 'metadata' && !empty($result['metadata_omitted']))) {
            $bytes = $mode === 'raw' ? $post->post_content : wp_json_encode($metadata);
            $offset = ($page - 1) * 32768;
            return $result + ['encoding' => 'base64', 'offset_bytes' => $offset, 'chunk_bytes' => 32768,
                'content' => base64_encode(substr($bytes, $offset, 32768)),
                'has_more' => strlen($bytes) > $offset + 32768];
        }
        if ($mode === 'revisions') {
            $query = new WP_Query([
                'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $post->ID,
                'posts_per_page' => $perPage + 1, 'offset' => ($page - 1) * $perPage,
                'orderby' => 'ID', 'order' => 'DESC', 'no_found_rows' => true,
            ]);
            $items = array_map(static fn(WP_Post $revision): array => [
                'id' => $revision->ID, 'date_gmt' => $revision->post_date_gmt,
                'author' => (int) $revision->post_author,
                'content_sha256' => hash('sha256', $revision->post_content),
                'autosave' => (bool) wp_is_post_autosave($revision),
            ], array_slice($query->posts, 0, $perPage));
            return $result + ['items' => $items, 'has_more' => count($query->posts) > $perPage];
        }
        try {
            // Bound parsing separately from raw retrieval, which can retrieve any size page.
            new BlockEditor($post->post_content);
            $blocks = parse_blocks($post->post_content);
            $path = $input['path'] ?? [];
            $prefix = [];
            foreach ($path as $index) {
                if (!isset($blocks[$index])) {
                    throw new InvalidArgumentException('Subtree path does not exist.');
                }
                $block = $blocks[$index];
                $prefix[] = $index;
                $blocks = $block['innerBlocks'];
            }
            $flat = [];
            if ($path) {
                self::flatten([$block], array_slice($path, 0, -1), $flat, end($path));
            } else {
                self::flatten($blocks, [], $flat);
            }
            $items = array_slice($flat, ($page - 1) * $perPage, $perPage);
            if (strlen(wp_json_encode($items)) > 131072) {
                return new WP_Error('etchwp_mcp_response_size', 'Selected records exceed 128 KiB. Reduce per_page or use raw mode. No content was truncated.');
            }
            return $result + ['items' => $items, 'total' => count($flat), 'has_more' => count($flat) > $page * $perPage];
        } catch (InvalidArgumentException $error) {
            return new WP_Error('etchwp_mcp_inspection_limit', $error->getMessage() . ' Use raw mode for complete serialized content.');
        }
    }

    private static function flatten(array $blocks, array $prefix, array &$flat, int $start = 0): void
    {
        foreach ($blocks as $i => $block) {
            $path = [...$prefix, $i + $start];
            $children = $block['innerBlocks'];
            unset($block['innerBlocks']);
            $record = ['path' => $path, 'child_count' => count($children), 'block' => $block];
            if (is_array($block['attrs']['script'] ?? null)) {
                $record['script_source'] = ScriptPolicy::source($block['attrs']['script']);
            }
            $flat[] = $record;
            self::flatten($children, $path, $flat);
        }
    }

    public static function edit(mixed $input): array|WP_Error
    {
        return MutationGuard::run('PageAbilities:edit', static fn() => self::editLocked($input));
    }

    private static function editLocked(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        if (!self::canEdit($input)) {
            return self::denied();
        }
        $post = self::fresh($input['id']);
        if ($error = self::conflict($post, $input['expected_revision'] ?? null)) {
            return $error;
        }
        if ($post->post_status === 'trash') {
            return new WP_Error('etchwp_mcp_trashed', 'Restore the page before editing.');
        }
        try {
            $editor = new BlockEditor($post->post_content);
            $summary = $editor->apply($input['operations']);
            $content = $editor->content();
            DynamicPolicy::document(parse_blocks($content), $post->post_type, $post->post_content);
            if ($error = self::sanitizeContent($content)) {
                return $error;
            }
            // Route permissions apply to dry runs too; no request is dispatched during dry run.
            if ($error = EtchGateway::canSave($post->ID)) {
                return $error;
            }
        } catch (InvalidArgumentException $error) {
            return new WP_Error('etchwp_mcp_invalid_batch', $error->getMessage() . ' No batch content was saved.');
        } catch (\TypeError $error) {
            return new WP_Error('etchwp_mcp_invalid_batch', 'Invalid native block or operation value. No batch content was saved.');
        }
        $changed = $content !== $post->post_content;
        if (!empty($input['dry_run']) || !$changed) {
            return self::result($post, false, $summary) + ['would_change' => $changed, 'dry_run' => !empty($input['dry_run'])];
        }
        if ($error = self::conflict(self::fresh($post->ID), $input['expected_revision'])) {
            return $error;
        }
        $previousRevision = self::retainRevision($post);
        if (is_wp_error($previousRevision)) {
            return $previousRevision;
        }
        if ($error = self::conflict(self::fresh($post->ID), $input['expected_revision'])) {
            return $error;
        }
        MutationGuard::check();
        $saved = EtchGateway::saveBlocks($post->ID, parse_blocks($content));
        if (is_wp_error($saved)) {
            $saved->add_data((array) $saved->get_error_data() + ['recovery_revision_id' => $previousRevision, 'save_dispatched' => true]);
            return $saved;
        }
        $actual = self::fresh($post->ID);
        if ($actual->post_content !== $content && parse_blocks($actual->post_content) !== parse_blocks($content)) {
            return new WP_Error('etchwp_mcp_save_transformed', 'A WordPress save filter transformed the content. Inspect before further edits; a save may have occurred.', ['current_revision' => self::fingerprint($actual)]);
        }
        return self::result($actual, true, $summary) + ['native_serialization_normalized' => $actual->post_content !== $content, 'recovery_revision_id' => $previousRevision];
    }

    private static function sanitizeContent(string $content): ?WP_Error
    {
        return !current_user_can('unfiltered_html') && wp_kses_post($content) !== $content ?
            new WP_Error('etchwp_mcp_html_denied', 'WordPress HTML filtering would change this content. The save was rejected to prevent content loss.') : null;
    }

    public static function manage(mixed $input): array|WP_Error
    {
        return MutationGuard::run('PageAbilities:manage', static fn() => self::manageLocked($input));
    }

    private static function manageLocked(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        if (!self::canManage($input)) {
            return self::denied();
        }
        $action = $input['action'];
        $post = $action === 'create' ? null : self::fresh($input['id']);
        if ($action !== 'create' && !$post) {
            return self::denied();
        }
        if ($post && ($error = self::conflict($post, $input['expected_revision'] ?? null))) {
            return $error;
        }
        $fields = $input['fields'] ?? [];
        if (!in_array($action, ['create', 'update', 'duplicate'], true) && $fields) {
            return new WP_Error('etchwp_mcp_invalid_fields', 'fields is supported only for create, update and duplicate.');
        }
        if ($action === 'publish') {
            $fields['status'] = 'publish';
        }
        $status = $fields['status'] ?? ($action === 'create' || $action === 'duplicate' ? 'draft' : $post->post_status);
        if (in_array($status, ['publish', 'private', 'future'], true) && !current_user_can('publish_pages')) {
            return self::denied();
        }
        $dates = isset($fields['date']) ? rest_get_date_with_gmt($fields['date']) : null;
        if (isset($fields['date']) && !$dates) {
            return new WP_Error('etchwp_mcp_invalid_date', 'Supply a valid ISO 8601 date.');
        }
        if ($status === 'future' && strtotime(($dates[1] ?? ($post->post_date_gmt ?? '')) . ' UTC') <= time()) {
            return new WP_Error('etchwp_mcp_invalid_date', 'Scheduled publication requires a future date.');
        }
        if (isset($fields['parent']) && $fields['parent'] !== 0) {
            $parent = get_post($fields['parent']);
            if (!$parent || $parent->post_type !== 'page' || !current_user_can('edit_post', $parent->ID) || ($post && ($parent->ID === $post->ID || in_array($post->ID, get_post_ancestors($parent), true)))) {
                return new WP_Error('etchwp_mcp_invalid_parent', 'Parent is unavailable or creates a hierarchy cycle.');
            }
        }
        if ($action === 'restore_revision') {
            $revisionId = $input['revision_id'] ?? 0;
            $revision = wp_get_post_revision($revisionId);
            if (!$revision || (int) $revision->post_parent !== $post->ID || wp_is_post_autosave($revision)) {
                return new WP_Error('etchwp_mcp_invalid_revision', 'Select a non-autosave revision belonging to this page.');
            }
            if ($error = self::sanitizeContent($revision->post_content)) {
                return $error;
            }
        }
        if ($action === 'duplicate' && ($error = self::sanitizeContent($post->post_content))) {
            return $error;
        }
        if ($post && ($action === 'duplicate' || $action === 'restore_revision' || $action === 'restore' || in_array($status, ['publish', 'private', 'future'], true))) {
            try {
                $lifecycleBlocks = parse_blocks($action === 'restore_revision' ? $revision->post_content : $post->post_content);
                if ((in_array($action, ['duplicate', 'restore_revision', 'restore'], true) || in_array($status, ['publish', 'private', 'future'], true)) && ScriptPolicy::effectiveInventory($lifecycleBlocks)) {
                    ScriptPolicy::requirePermission();
                }
                DynamicPolicy::document($lifecycleBlocks, 'page');
                $templateSlug = get_post_meta($post->ID, '_wp_page_template', true);
                if ($templateSlug && $templateSlug !== 'default') {
                    $template = get_block_template(get_stylesheet() . '//' . $templateSlug, 'wp_template');
                    if ($template) {
                        $templateBlocks = parse_blocks($template->content);
                        if (ScriptPolicy::effectiveInventory($templateBlocks)) {
                            ScriptPolicy::requirePermission();
                        }
                        DynamicPolicy::document($templateBlocks, 'page');
                    }
                }
            } catch (InvalidArgumentException | \TypeError $error) {
                return new WP_Error('etchwp_mcp_dynamic_context', 'Page lifecycle dynamic validation failed: ' . $error->getMessage());
            }
        }
        if ($action === 'restore' && $post->post_status !== 'trash') {
            return new WP_Error('etchwp_mcp_not_trashed', 'The page is not in the trash.');
        }
        if ($action === 'trash' && (!defined('EMPTY_TRASH_DAYS') || !EMPTY_TRASH_DAYS)) {
            return new WP_Error('etchwp_mcp_trash_disabled', 'WordPress trash is disabled; permanent deletion is not supported.');
        }
        if ($action === 'trash' && $post->post_status === 'trash') {
            return new WP_Error('etchwp_mcp_already_trashed', 'The page is already in the trash.');
        }
        if ($post && $post->post_status === 'trash' && $action !== 'restore') {
            return new WP_Error('etchwp_mcp_trashed', 'Restore the page first.');
        }
        $siteReferences = $post ? SiteReferences::page($post->ID) : [];
        if ($error = self::siteReferenceGuard($post, $action, $input, $siteReferences)) {
            return $error;
        }
        if (!empty($input['dry_run'])) {
            return ['id' => $post->ID ?? 0, 'changed' => false, 'dry_run' => true, 'summary' => [$action], 'revision' => $post ? self::fingerprint($post) : null, 'site_references' => $siteReferences];
        }
        // This is optimistic detection, not a database compare-and-swap.
        if ($post && ($error = self::conflict(self::fresh($post->ID), $input['expected_revision']))) {
            return $error;
        }
        $previousRevision = $post && in_array($action, ['update', 'publish', 'restore_revision'], true) ? self::retainRevision($post) : 0;
        if (is_wp_error($previousRevision)) {
            return $previousRevision;
        }
        if ($post && ($error = self::conflict(self::fresh($post->ID), $input['expected_revision']))) {
            return $error;
        }
        if ($error = self::siteReferenceGuard($post, $action, $input, $post ? SiteReferences::page($post->ID) : [])) {
            return $error;
        }
        MutationGuard::check();
        try {
            if ($action === 'trash') {
                $saved = wp_trash_post($post->ID);
            } elseif ($action === 'restore') {
                // Restore to draft, never implicitly republish a previously published page.
                $toDraft = static fn(): string => 'draft';
                add_filter('wp_untrash_post_status', $toDraft);
                try {
                    $saved = wp_untrash_post($post->ID);
                } finally {
                    remove_filter('wp_untrash_post_status', $toDraft);
                }
            } elseif ($action === 'restore_revision') {
                $saved = wp_restore_post_revision($revision->ID);
            } else {
                $map = ['title' => 'post_title', 'slug' => 'post_name', 'excerpt' => 'post_excerpt',
                'status' => 'post_status', 'parent' => 'post_parent', 'menu_order' => 'menu_order', 'date' => 'post_date'];
                $data = ['post_type' => 'page'];
                foreach ($fields as $key => $value) {
                    $data[$map[$key]] = $key === 'date' ? $dates[0] : $value;
                    if ($key === 'date') {
                        $data['post_date_gmt'] = $dates[1];
                    }
                }
                if ($action === 'create' || $action === 'duplicate') {
                    $data['post_status'] = $status;
                    $data['post_title'] ??= $post ? $post->post_title . ' (copy)' : 'Untitled';
                    if ($action === 'duplicate') {
                        $data += ['post_content' => $post->post_content, 'post_excerpt' => $post->post_excerpt,
                        'post_parent' => $post->post_parent, 'menu_order' => $post->menu_order];
                    }
                    $saved = wp_insert_post(wp_slash($data), true);
                    if (!is_wp_error($saved) && $saved && $post) {
                        $template = get_post_meta($post->ID, '_wp_page_template', true);
                        if ($template !== '') {
                            update_post_meta($saved, '_wp_page_template', $template);
                        }
                    }
                } else {
                    $data['ID'] = $post->ID;
                    $saved = wp_update_post(wp_slash($data), true);
                }
            }
        } catch (\Throwable $error) {
            return new WP_Error('etchwp_mcp_page_save_failed', 'Native page save failed after dispatch; inspect the page and retained native revision before retrying.', ['id' => $post->ID ?? 0, 'recovery_revision_id' => $previousRevision, 'save_dispatched' => true]);
        }
        if (is_wp_error($saved) || !$saved) {
            return is_wp_error($saved) ? $saved : new WP_Error('etchwp_mcp_save_failed', 'WordPress could not complete this page operation.');
        }
        $id = $saved instanceof WP_Post ? $saved->ID : (int) $saved;
        return self::result(self::fresh($id), true, [$action]) + ['recovery_revision_id' => $previousRevision];
    }

    private static function retainRevision(WP_Post $post): int|WP_Error
    {
        if (!wp_revisions_enabled($post)) {
            return 0;
        }
        MutationGuard::check();
        try {
            $id = wp_save_post_revision($post->ID);
            if (is_wp_error($id)) {
                return $id;
            }
            if (!$id) {
                $ids = wp_get_post_revisions($post->ID, ['posts_per_page' => 1, 'fields' => 'ids']);
                $id = $ids ? reset($ids) : 0;
            }
            return (int) $id;
        } catch (\Throwable $error) {
            return new WP_Error('etchwp_mcp_revision_backup_failed', 'Native revision capture failed; page mutation was not dispatched.');
        }
    }

    private static function result(WP_Post $post, bool $changed, array $summary): array
    {
        return ['id' => $post->ID, 'revision' => self::fingerprint($post), 'changed' => $changed,
            'status' => $post->post_status, 'summary' => $summary, 'url' => get_permalink($post->ID),
            'concurrency' => 'optimistic checks; not atomic with concurrent WordPress/editor saves'];
    }

    private static function denied(): WP_Error
    {
        return new WP_Error('etchwp_mcp_page_denied', 'WordPress page permissions denied this operation.');
    }
}
