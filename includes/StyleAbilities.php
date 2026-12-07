<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;

/** Native Etch collections. Recovery options are backups, never a rendering source. */
final class StyleAbilities
{
    private const RECOVERY = 'etchwp_mcp_style_recovery_';
    private const ID = ['type' => 'string', 'pattern' => '^[a-zA-Z0-9_-]{1,128}$'];
    private const HASH = ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'];

    public static function register(): void
    {
        $collection = ['type' => 'string', 'enum' => ['styles', 'stylesheets']];
        $properties = ['collection' => $collection,
            'mode' => ['type' => 'string', 'enum' => ['list', 'raw', 'usage', 'snapshots']],
            'id' => self::ID, 'search' => ['type' => 'string', 'maxLength' => 200],
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            'expected_revision' => self::HASH];
        $operation = self::object([
            'op' => ['type' => 'string', 'enum' => ['create', 'update', 'rename', 'duplicate', 'delete', 'reorder', 'restore']],
            'id' => self::ID, 'new_id' => self::ID,
            'fields' => self::object(['selector' => ['type' => 'string', 'maxLength' => 2048],
                'css' => ['type' => 'string', 'maxLength' => 262144],
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                'type' => ['type' => 'string', 'enum' => ['default', '@custom-media']]], []),
            'find' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 262144],
            'replace' => ['type' => 'string', 'maxLength' => 262144],
            'occurrences' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
            'order' => ['type' => 'array', 'maxItems' => 2000, 'items' => self::ID],
            'acknowledge_global_effect' => ['type' => 'boolean'],
            'acknowledge_uncertain_references' => ['type' => 'boolean'],
            'snapshot_id' => self::ID,
        ], ['op']);
        foreach (['inspect-styles', 'manage-styles'] as $name) {
            $read = $name === 'inspect-styles';
            wp_register_ability('etchwp-mcp/' . $name, [
                'label' => $read ? 'Inspect native Etch styles' : 'Manage native Etch styles',
                'category' => 'etchwp-mcp',
                'description' => $read ?
                    'List/search complete native style or stylesheet definitions, raw chunks, conservative content usage or recovery snapshot metadata. Pin expected_revision across pages. See authoring guide.' :
                    'Validate and apply an ordered batch to one native style/stylesheet collection. Required collection fingerprint; dry_run validates without saving. Preserves IDs/unknown fields. Referenced selector renames/deletions are refused. No atomicity or rollback guarantee. See authoring guide for operations.',
                'input_schema' => $read ? self::object($properties, ['collection']) : self::object([
                    'collection' => $collection, 'expected_revision' => self::HASH,
                    'dry_run' => ['type' => 'boolean'],
                    'operations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $operation],
                ], ['collection', 'expected_revision', 'operations']),
                'output_schema' => ['type' => 'object'],
                'permission_callback' => [self::class, $read ? 'canRead' : 'canWrite'],
                'execute_callback' => [self::class, $read ? 'inspect' : 'manage'],
                'meta' => ['public' => false, 'mcp' => ['public' => true, 'type' => 'tool'],
                    'annotations' => ['readonly' => $read, 'destructive' => !$read, 'idempotent' => $read]],
            ]);
        }
    }

    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }

    public static function canRead(): bool
    {
        return ReadAbilities::canRead();
    }

    public static function canWrite(): bool
    {
        return self::canRead() && current_user_can('manage_options');
    }

    public static function fingerprint(array $state): string
    {
        // Order matters to the CSS cascade. Do not sort native keys.
        return hash('sha256', wp_json_encode((object) $state));
    }

    private static function collection(string $kind): array|WP_Error
    {
        if (!in_array($kind, ['styles', 'stylesheets'], true)) {
            return new WP_Error('etchwp_mcp_invalid_collection', 'Choose styles or stylesheets.');
        }
        // Force the native option read to observe another worker's committed changes.
        wp_cache_delete($kind === 'styles' ? 'etch_styles' : 'etch_global_stylesheets', 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        $response = rest_do_request(new WP_REST_Request('GET', '/etch-api/' . $kind));
        if (is_wp_error($response) || $response->is_error()) {
            return new WP_Error('etchwp_mcp_etch_denied', 'Etch could not read this collection under the current permissions.');
        }
        $data = $response->get_data();
        if ((!is_array($data) && !$data instanceof \stdClass) || ($data && is_array($data) && array_is_list($data))) {
            return new WP_Error('etchwp_mcp_etch_response', 'Unexpected native collection. Verify the Etch version.');
        }
        // Preserve nested unknown objects and empty-object distinctions from native JSON.
        return (array) $data;
    }

    private static function conflict(array $state, mixed $expected): ?WP_Error
    {
        $revision = self::fingerprint($state);
        return is_string($expected) && hash_equals($revision, $expected) ? null :
            new WP_Error('etchwp_mcp_revision_conflict', 'The style collection changed. Inspect and rebase before retrying.', ['status' => 409, 'current_revision' => $revision]);
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        if (!self::canRead()) {
            return self::denied();
        }
        $kind = $input['collection'];
        $state = self::collection($kind);
        if (is_wp_error($state)) {
            return $state;
        }
        if (isset($input['expected_revision']) && ($error = self::conflict($state, $input['expected_revision']))) {
            return $error;
        }
        $result = ['collection' => $kind, 'revision' => self::fingerprint($state)];
        $page = $input['page'] ?? 1;
        $perPage = $input['per_page'] ?? 20;
        $mode = $input['mode'] ?? 'list';
        if ($mode === 'snapshots') {
            if (!self::canWrite()) {
                return self::denied();
            }
            $items = [];
            foreach (get_option(self::RECOVERY . $kind, []) as $id => $snapshot) {
                $items[] = ['id' => $id, 'revision' => self::fingerprint($snapshot['state']), 'created_gmt' => $snapshot['created_gmt'], 'author' => $snapshot['author']];
            }
            return $result + ['items' => $items, 'has_more' => false];
        }
        if (isset($input['id']) && !array_key_exists($input['id'], $state)) {
            return new WP_Error('etchwp_mcp_style_missing', 'The native identifier does not exist.');
        }
        if ($mode === 'usage') {
            if (!self::canWrite()) {
                return self::denied();
            }
            if (!isset($input['id'])) {
                return new WP_Error('etchwp_mcp_invalid_usage', 'Usage requires a native style or stylesheet id.');
            }
            try {
                $usage = self::usage($kind, $input['id'], (array) $state[$input['id']], $state);
            } catch (InvalidArgumentException $error) {
                return new WP_Error('etchwp_mcp_reference_limit', $error->getMessage());
            }
            return $result + ['items' => array_slice($usage, ($page - 1) * $perPage, $perPage),
                'has_more' => count($usage) > $page * $perPage,
                'scope' => 'Conservative literal matches and dynamic-content warnings in current saved post_content of all post types except attachments/revisions, plus native CSS collections. Not resolved runtime or external theme/plugin CSS.'];
        }
        $selected = isset($input['id']) ? [$input['id'] => $state[$input['id']]] : $state;
        if ($mode === 'raw') {
            $bytes = wp_json_encode((object) $selected);
            $offset = ($page - 1) * 32768;
            return $result + ['encoding' => 'base64', 'content' => base64_encode(substr($bytes, $offset, 32768)),
                'offset_bytes' => $offset, 'sha256' => hash('sha256', $bytes), 'has_more' => strlen($bytes) > $offset + 32768];
        }
        $items = [];
        foreach ($selected as $id => $definition) {
            if (isset($input['search']) && stripos($id . ' ' . wp_json_encode($definition), $input['search']) === false) {
                continue;
            }
            $items[] = ['id' => (string) $id, 'definition' => $definition];
        }
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);
        if (strlen(wp_json_encode($slice)) > 131072) {
            return new WP_Error('etchwp_mcp_response_size', 'Definitions exceed 128 KiB. Reduce per_page or use raw mode; nothing was truncated.');
        }
        return $result + ['items' => $slice, 'page' => $page, 'total' => count($items), 'has_more' => count($items) > $page * $perPage];
    }

    public static function manage(mixed $input): array|WP_Error
    {
        return MutationGuard::run('StyleAbilities:manage', static fn() => self::manageLocked($input));
    }

    private static function manageLocked(mixed $input): array|WP_Error
    {
        $input = (array) $input;
        if (!self::canWrite()) {
            return self::denied();
        }
        $kind = $input['collection'];
        $before = self::collection($kind);
        if (is_wp_error($before)) {
            return $before;
        }
        if ($error = self::conflict($before, $input['expected_revision'] ?? null)) {
            return $error;
        }
        try {
            if (strlen(wp_json_encode($input)) > 1048576) {
                throw new InvalidArgumentException('Batch input exceeds 1 MiB.');
            }
            if (strlen(wp_json_encode($before)) > 1048576) {
                throw new InvalidArgumentException('The existing native collection exceeds the 1 MiB edit/recovery budget. Raw inspection remains available.');
            }
            $after = $before;
            $summary = [];
            foreach ($input['operations'] as $operation) {
                $summary[] = self::operation($kind, $after, $operation);
            }
            self::validateChanges($kind, $before, $after, $input['operations']);
            if (count($after) > 2000 || strlen(wp_json_encode($after)) > 1048576) {
                throw new InvalidArgumentException('The resulting collection exceeds 2000 entries or 1 MiB; native state was not saved.');
            }
            $wire = wp_json_encode((object) $after);
            if (self::fingerprint((array) json_decode($wire, true)) !== self::fingerprint($after)) {
                throw new InvalidArgumentException('Native JSON decoding would alter unknown object/array data. The batch is refused to preserve it.');
            }
            $request = new WP_REST_Request('PUT', '/etch-api/' . $kind);
            $request->set_header('Content-Type', 'application/json');
            $request->set_body($wire);
            if ($error = EtchGateway::permission($request)) {
                return $error;
            }
        } catch (InvalidArgumentException | \TypeError $error) {
            return new WP_Error('etchwp_mcp_invalid_style_batch', $error->getMessage() . ' No batch was dispatched.');
        }
        $changed = self::fingerprint($before) !== self::fingerprint($after);
        $result = ['collection' => $kind, 'revision' => self::fingerprint($before), 'changed' => false,
            'would_change' => $changed, 'dry_run' => !empty($input['dry_run']), 'summary' => $summary,
            'concurrency' => 'optimistic; no atomicity with editor saves, other writers or hook side effects'];
        if (!$changed || !empty($input['dry_run'])) {
            return $result;
        }
        $fresh = self::collection($kind);
        if (is_wp_error($fresh)) {
            return $fresh;
        }
        if ($error = self::conflict($fresh, $input['expected_revision'])) {
            return $error;
        }
        $snapshotId = 'recovery-' . bin2hex(random_bytes(8));
        $snapshots = get_option(self::RECOVERY . $kind, []);
        $snapshots[$snapshotId] = ['state' => $before, 'created_gmt' => gmdate('c'), 'author' => get_current_user_id()];
        $snapshots = array_slice($snapshots, -5, null, true);
        if (!update_option(self::RECOVERY . $kind, $snapshots, false)) {
            return new WP_Error('etchwp_mcp_recovery_failed', 'Could not retain the previous state; no native write was dispatched.');
        }
        $last = self::collection($kind);
        if (is_wp_error($last)) {
            return $last;
        }
        if ($error = self::conflict($last, $input['expected_revision'])) {
            return $error;
        }
        try {
            self::validateChanges($kind, $before, $after, $input['operations']);
        } catch (InvalidArgumentException $error) {
            return new WP_Error('etchwp_mcp_references_changed', $error->getMessage(), ['snapshot_id' => $snapshotId, 'save_dispatched' => false]);
        }
        try {
            MutationGuard::check();
            $response = rest_do_request($request);
        } catch (\Throwable $error) {
            MutationGuard::repairHooks();
            $response = new WP_Error('save_failed');
        }
        $actual = self::collection($kind);
        if (is_wp_error($response) || $response->is_error() || is_wp_error($actual) || self::fingerprint($actual) !== self::fingerprint($after)) {
            return new WP_Error(
                'etchwp_mcp_style_save_failed',
                'Native save failed or was transformed. A write may have occurred. Inspect before retrying; no automatic rollback.',
                ['snapshot_id' => $snapshotId, 'current_revision' => is_wp_error($actual) ? null : self::fingerprint($actual)]
            );
        }
        return array_replace($result, ['revision' => self::fingerprint($actual), 'changed' => true, 'snapshot_id' => $snapshotId]);
    }

    private static function operation(string $kind, array &$state, array $op): array
    {
        $action = $op['op'];
        $allowed = match ($action) {
            'create' => ['op', 'id', 'fields'],
            'update' => ['op', 'id', 'fields', 'find', 'replace', 'occurrences'],
            'rename' => ['op', 'id', 'fields', 'acknowledge_uncertain_references'],
            'duplicate' => ['op', 'id', 'new_id', 'fields'],
            'delete' => ['op', 'id', 'acknowledge_global_effect', 'acknowledge_uncertain_references'],
            'reorder' => ['op', 'order'],
            'restore' => ['op', 'snapshot_id', 'acknowledge_global_effect', 'acknowledge_uncertain_references'],
            default => throw new InvalidArgumentException('Unknown style operation.'),
        };
        if (array_diff(array_keys($op), $allowed)) {
            throw new InvalidArgumentException('Unexpected fields for ' . $action . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
        }
        if ($action === 'restore') {
            if (empty($op['acknowledge_global_effect'])) {
                throw new InvalidArgumentException('Recovery requires acknowledge_global_effect:true.');
            }
            $snapshot = get_option(self::RECOVERY . $kind, [])[$op['snapshot_id'] ?? ''] ?? null;
            if (!$snapshot) {
                throw new InvalidArgumentException('Recovery snapshot is unavailable.');
            }
            $state = $snapshot['state'];
            return ['op' => $action, 'snapshot_id' => $op['snapshot_id']];
        }
        if ($action === 'reorder') {
            $order = $op['order'] ?? [];
            if ($kind !== 'stylesheets' || count($order) !== count($state) || count(array_unique($order)) !== count($order) || array_diff(array_keys($state), $order)) {
                throw new InvalidArgumentException('Stylesheet order must contain every current id exactly once.');
            }
            $state = array_replace(array_fill_keys($order, null), $state);
            return ['op' => $action, 'order' => $order];
        }
        $id = $op['id'] ?? '';
        self::identifier($id);
        $exists = array_key_exists($id, $state);
        if (($action === 'create') === $exists) {
            throw new InvalidArgumentException($exists ? 'Identifier already exists.' : 'Identifier does not exist.');
        }
        if ($action === 'delete') {
            if ($kind === 'stylesheets' && empty($op['acknowledge_global_effect'])) {
                throw new InvalidArgumentException('Deleting a stylesheet requires acknowledge_global_effect:true; CSS dependencies cannot be exhaustively resolved.');
            }
            $references = $kind === 'stylesheets' ? self::usage($kind, $id, (array) $state[$id], $state) : [];
            unset($state[$id]);
            return ['op' => $action, 'id' => $id, 'reference_matches' => count($references),
                'reference_scope' => 'Conservative saved-content/native-CSS scan; acknowledged stylesheet removal may still affect runtime consumers.'];
        }
        $fields = $op['fields'] ?? [];
        $allowedFields = $kind === 'styles' ? ['selector', 'css'] : ['name', 'css', 'type'];
        if (array_diff(array_keys($fields), $allowedFields) || ($action === 'rename' && array_keys($fields) !== [$kind === 'styles' ? 'selector' : 'name'])) {
            throw new InvalidArgumentException('Only verified native authoring fields are accepted. Rename accepts only selector or name.');
        }
        if ($action === 'duplicate') {
            self::identifier($op['new_id'] ?? '');
            if (array_key_exists($op['new_id'], $state)) {
                throw new InvalidArgumentException('Duplicate target already exists.');
            }
            self::editable((array) $state[$id]);
            StyleOwnership::assertEditable($kind, (array) $state[$id], null);
            if ($kind === 'styles' && isset($fields['selector'])) {
                $fields['type'] = CssValidator::selector($fields['selector']);
            }
            $state[$op['new_id']] = array_replace((array) $state[$id], $fields);
            return ['op' => $action, 'id' => $id, 'new_id' => $op['new_id']];
        }
        $base = $action === 'create' ? ($kind === 'styles' ? ['collection' => 'default', 'readonly' => false] : ['type' => 'default']) : (array) $state[$id];
        if (isset($op['find']) || isset($op['replace']) || isset($op['occurrences'])) {
            if (!isset($op['find'], $op['replace'], $op['occurrences']) || $op['find'] === '' || isset($fields['css']) || !isset($base['css'])) {
                throw new InvalidArgumentException('Targeted CSS replacement needs find, replace and exact occurrences; omit fields.css.');
            }
            if (substr_count($base['css'], $op['find']) !== $op['occurrences']) {
                throw new InvalidArgumentException('CSS replacement occurrence count changed.');
            }
            $fields['css'] = str_replace($op['find'], $op['replace'], $base['css']);
        }
        if ($kind === 'styles' && isset($fields['selector'])) {
            $fields['type'] = CssValidator::selector($fields['selector']);
        }
        $state[$id] = array_replace($base, $fields);
        return ['op' => $action, 'id' => $id];
    }

    private static function identifier(string $id): void
    {
        if (!preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $id)) {
            throw new InvalidArgumentException('Use a native identifier of 1–128 letters, digits, hyphens or underscores. Existing identifiers are never renamed.');
        }
    }

    private static function editable(array $entry): void
    {
        if (!empty($entry['readonly']) || (isset($entry['collection']) && $entry['collection'] !== 'default')) {
            throw new InvalidArgumentException('Readonly and externally managed collections cannot be modified or duplicated.');
        }
    }

    private static function validateChanges(string $kind, array $before, array $after, array $operations): void
    {
        foreach ($before as $id => $old) {
            if (!array_key_exists($id, $after) || $old !== $after[$id]) {
                self::editable((array) $old);
                if ($kind === 'styles' && !isset($after[$id]) && str_starts_with((string) $id, 'etch-')) {
                    throw new InvalidArgumentException('Native Etch system identifiers cannot be deleted; Etch may recreate them. Clear editable CSS instead.');
                }
                StyleOwnership::assertEditable($kind, (array) $old, isset($after[$id]) ? (array) $after[$id] : null);
                if ($kind === 'stylesheets' && !isset($after[$id])) {
                    // Restore also checks removed-sheet consumers. Acknowledgement covers global effects.
                    self::usage($kind, (string) $id, (array) $old, $after);
                }
                if ($kind === 'styles' && (!isset($after[$id]) || (((array) $old)['selector'] ?? null) !== (((array) $after[$id])['selector'] ?? null))) {
                    $usage = self::usage($kind, (string) $id, (array) $old, $after);
                    $acknowledged = false;
                    foreach ($operations as $operation) {
                        if (!empty($operation['acknowledge_uncertain_references']) && (($operation['id'] ?? null) === (string) $id || $operation['op'] === 'restore')) {
                            $acknowledged = true;
                        }
                    }
                    foreach ($usage as $reference) {
                        if (($reference['certainty'] ?? 'confirmed') === 'confirmed' || !$acknowledged) {
                            throw new InvalidArgumentException('Style ' . $id . ' has ' . ($reference['certainty'] ?? 'confirmed') . ' references. Confirmed references must be migrated; uncertain references require acknowledge_uncertain_references:true.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception is internal validation data, not HTML output; escape at the rendering boundary.
                        }
                    }
                }
            }
        }
        $selectors = [];
        foreach ($after as $entry) {
            $selector = ((array) $entry)['selector'] ?? null;
            if (is_string($selector)) {
                $selectors[$selector] = ($selectors[$selector] ?? 0) + 1;
            }
        }
        if ($kind === 'stylesheets' && (!$after || (array_filter($before, static fn($item): bool => (((array) $item)['type'] ?? '') === '@custom-media') && !array_filter($after, static fn($item): bool => (((array) $item)['type'] ?? '') === '@custom-media')))) {
            throw new InvalidArgumentException('Keep at least one stylesheet and an existing custom-media sheet; Etch would recreate defaults on its next initialization. Clear CSS instead.');
        }
        foreach ($after as $id => $entry) {
            if (array_key_exists($id, $before) && $entry === $before[$id]) {
                continue;
            }
            self::identifier((string) $id);
            $entry = (array) $entry;
            StyleOwnership::assertEditable($kind, isset($before[$id]) ? (array) $before[$id] : null, $entry);
            if (!isset($entry['css']) || !is_string($entry['css'])) {
                throw new InvalidArgumentException('Native definitions require css:string.');
            }
            CssValidator::validate($entry['css'], $kind === 'styles');
            if ($kind === 'styles') {
                if (!isset($entry['selector']) || !is_string($entry['selector'])) {
                    throw new InvalidArgumentException('Styles require selector:string.');
                }
                $type = CssValidator::selector($entry['selector']);
                if (($selectors[$entry['selector']] ?? 0) > 1) {
                    throw new InvalidArgumentException('Selector already exists. Reuse its native id.');
                }
                // Newly authored type is derived, never supplied independently from selector.
                if ((!isset($before[$id]) || (((array) $before[$id])['selector'] ?? null) !== $entry['selector']) && ($entry['type'] ?? null) !== $type) {
                    throw new InvalidArgumentException('Native style type must match its selector.');
                }
            } else {
                if (!isset($entry['name']) || !is_string($entry['name']) || trim($entry['name']) === '' || strlen($entry['name']) > 200 || sanitize_text_field($entry['name']) !== $entry['name']) {
                    throw new InvalidArgumentException('Stylesheets require a plain-text name of 1–200 bytes.');
                }
                if (!in_array($entry['type'] ?? 'default', ['default', '@custom-media'], true)) {
                    throw new InvalidArgumentException('Unsupported stylesheet type.');
                }
            }
        }
    }

    private static function usage(string $kind, string $id, array $entry, array $state): array
    {
        global $wpdb;
        $needle = $entry['selector'] ?? '';
        $tokens = [$id];
        if ($kind === 'styles') {
            if ($needle !== '') {
                $tokens[] = $needle;
                preg_match_all('/[.#]([a-zA-Z_][a-zA-Z0-9_-]*)/', $needle, $matches);
                $tokens = array_merge($tokens, $matches[1]);
            }
        } else {
            // Stylesheets are globally loaded, not attached by sheet ID. Give potential CSS consumers.
            preg_match_all('/(?:[.#][a-zA-Z_][a-zA-Z0-9_-]*|--[a-zA-Z0-9_-]+)/', $entry['css'] ?? '', $matches);
            $tokens = array_values(array_unique(array_merge($tokens, $matches[0])));
            foreach ($matches[0] as $token) {
                if ($token[0] === '.' || $token[0] === '#') {
                    $tokens[] = substr($token, 1);
                }
            }
        }
        if (count($tokens) > 2000) {
            throw new InvalidArgumentException('Reference scan exceeds 2000 CSS tokens; narrow the stylesheet before inspecting usage.');
        }
        $found = [];
        $offset = 0;
        $bytes = 0;
        $scanned = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded fresh raw content scan before destructive style changes.
            $posts = $wpdb->get_results($wpdb->prepare("SELECT ID, post_type, post_status, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type NOT IN ('revision','attachment') ORDER BY ID LIMIT 100", $offset));
            if ($wpdb->last_error) {
                throw new InvalidArgumentException('Reference scan failed; destructive changes are refused.');
            }
            foreach ($posts as $post) {
                $offset = (int) $post->ID;
                $bytes += strlen($post->post_content);
                if ($bytes > 16777216 || ++$scanned > 10000 || count($found) > 5000) {
                    throw new InvalidArgumentException('Reference scan exceeds 16 MiB or 5000 matches; destructive changes are refused.');
                }
                $certainty = 'uncertain';
                if ($kind === 'styles') {
                    [$confirmed, $dynamic] = self::blockReferences(parse_blocks($post->post_content), $id, $needle);
                    if ($post->post_type === 'nav_menu_item' && preg_match('/\A\.([a-zA-Z_][a-zA-Z0-9_-]*)(?=[:.#\[\s>+~]|$)/', $needle, $class)) {
                        $confirmed = $confirmed || in_array($class[1], (array) get_post_meta((int) $post->ID, '_menu_item_classes', true), true);
                    }
                    $reason = $confirmed ? 'native-style-or-selector-reference' : ($dynamic ? 'possible-dynamic-reference' : null);
                    $certainty = $confirmed ? 'confirmed' : 'uncertain';
                } else {
                    $reason = self::matches($post->post_content, $tokens) ? 'possible-css-consumer' : null;
                }
                if ($reason) {
                    $found[] = ['post_id' => (int) $post->ID, 'post_type' => $post->post_type, 'status' => $post->post_status, 'reason' => $reason, 'certainty' => $certainty];
                }
            }
        } while (count($posts) === 100);
        foreach (['styles', 'stylesheets'] as $otherKind) {
            $collection = $otherKind === $kind ? $state : self::collection($otherKind);
            if (is_wp_error($collection)) {
                throw new InvalidArgumentException('Could not inspect CSS dependencies; destructive changes are refused.');
            }
            foreach ($collection as $otherId => $definition) {
                if ($otherKind === $kind && (string) $otherId === $id) {
                    continue;
                }
                if (self::matches(CssValidator::inspectionText((((array) $definition)['selector'] ?? '') . ' ' . (((array) $definition)['css'] ?? '')), $tokens)) {
                    $found[] = ['collection' => $otherKind, 'id' => (string) $otherId, 'reason' => 'possible-css-reference', 'certainty' => 'confirmed'];
                }
            }
        }
        return $found;
    }

    private static function blockReferences(array $blocks, string $id, string $selector, int $depth = 0, ?int &$budget = null): array
    {
        $budget ??= 20000;
        if ($depth > 32 || ($budget -= count($blocks)) < 0) {
            throw new InvalidArgumentException('Reference tree budget exceeded.');
        }
        $confirmed = false;
        $dynamic = false;
        foreach ($blocks as $block) {
            $attrs = $block['attrs'] ?? [];
            $literalCore = CoreBlocks::supports($block['blockName'] ?? null);
            if ($literalCore) {
                try {
                    CoreBlocks::verifyRenderer($block['blockName']);
                } catch (InvalidArgumentException $error) {
                    $literalCore = false; // Unknown provider semantics remain uncertain.
                }
            }
            $dynamic = $dynamic || !empty($attrs['metadata']['bindings']);
            $confirmed = $confirmed || in_array($id, $attrs['styles'] ?? [], true);
            $attributes = $attrs['attributes'] ?? [];
            if (is_string($attrs['className'] ?? null)) {
                $attributes['class'] = trim((is_string($attributes['class'] ?? null) ? $attributes['class'] : '') . ' ' . $attrs['className']);
            }
            $attributes['id'] ??= $attrs['anchor'] ?? '';
            foreach (['class', 'id'] as $name) {
                $value = $attributes[$name] ?? '';
                if (!is_string($value)) {
                    continue;
                }
                $dynamic = $dynamic || !$literalCore && (bool) preg_match('/\{[^}]+\}/', $value);
                if (preg_match('/\A([.#])([a-zA-Z_][a-zA-Z0-9_-]*)(?=[:.#\[\s>+~]|$)/', $selector, $match)) {
                    $confirmed = $confirmed || ($name === ($match[1] === '.' ? 'class' : 'id') && in_array($match[2], $name === 'class' ? preg_split('/\s+/', trim($value)) : [$value], true));
                }
            }
            $html = ($block['innerHTML'] ?? '') . (($block['blockName'] ?? '') === 'etch/raw-html' ? ($attrs['content'] ?? '') : '');
            if ($html !== '') {
                $processor = new \WP_HTML_Tag_Processor($html);
                while ($processor->next_tag()) {
                    if (preg_match('/\A([.#])([a-zA-Z_][a-zA-Z0-9_-]*)(?=[:.#\[\s>+~]|$)/', $selector, $match)) {
                        $confirmed = $confirmed || ($match[1] === '.' ? $processor->has_class($match[2]) : $processor->get_attribute('id') === $match[2]);
                    }
                }
                $dynamic = $dynamic || !$literalCore && (bool) preg_match('/\{[^}]+\}/', $html);
            }
            [$childConfirmed, $childDynamic] = self::blockReferences($block['innerBlocks'] ?? [], $id, $selector, $depth + 1, $budget);
            $confirmed = $confirmed || $childConfirmed;
            $dynamic = $dynamic || $childDynamic;
        }
        return [$confirmed, $dynamic];
    }

    private static function matches(string $text, array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token !== '' && preg_match('/(?<![a-zA-Z0-9_-])' . preg_quote($token, '/') . '(?![a-zA-Z0-9_-])/', $text)) {
                return true;
            }
        }
        return false;
    }

    private static function denied(): WP_Error
    {
        return new WP_Error('etchwp_mcp_style_denied', 'Native global style changes and site-wide usage/recovery inspection require edit_posts and manage_options.');
    }
}
