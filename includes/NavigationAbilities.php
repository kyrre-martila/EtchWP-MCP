<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;

/** WordPress block navigation, rendered by core/navigation inside reusable Etch layouts. */
final class NavigationAbilities
{
    public static function register(): void
    {
        NativeResource::register('navigation', NativeResource::common() + ['acknowledge_permanent_deletion' => ['type' => 'boolean'], 'status' => ['type' => 'string', 'enum' => ['publish', 'draft', 'private', 'trash']], 'menu' => ['type' => 'integer', 'minimum' => 1], 'kind' => ['type' => 'string', 'enum' => ['blocks', 'classic-menus', 'classic-items', 'locations']]], 'Native WordPress block navigation records. Manage create/update/delete/restore/purge (delete is permanent; purge/restore support legacy trash; explicit permanent deletion acknowledgement) using fields.name and fields.blocks with core/navigation-link/submenu blocks. Insert core/navigation attrs.ref into an Etch header. Use kind classic-menus/classic-items for native classic menu lifecycle and kind locations for discovery. Assign theme locations through classic-menus fields.locations.', [self::class, 'inspect'], [self::class, 'manage'], [self::class, 'canUse']);
    }

    public static function canUse(mixed $input): bool
    {
        return is_user_logged_in() && current_user_can('edit_theme_options') &&
            ((((array) $input)['kind'] ?? 'blocks') !== 'blocks' || ReadAbilities::canRead());
    }

    public static function attributes(string $name, array $attrs): void
    {
        if ($name === 'core/navigation') {
            $post = isset($attrs['ref']) && is_int($attrs['ref']) ? get_post($attrs['ref']) : null;
            if (array_diff(array_keys($attrs), ['ref']) || !$post || $post->post_type !== 'wp_navigation' || $post->post_status !== 'publish' || !current_user_can('read_post', $post->ID)) {
                throw new InvalidArgumentException('Navigation requires an authorized published native wp_navigation ref.');
            }
            return;
        }
        if (array_diff(array_keys($attrs), ['label', 'url', 'kind', 'type', 'id', 'opensInNewTab', 'rel', 'title', 'className', 'description']) || !is_string($attrs['label'] ?? null) || wp_kses_post($attrs['label']) !== $attrs['label'] || strlen($attrs['label']) > 4000) {
            throw new InvalidArgumentException('Use bounded native navigation link/submenu attributes and native KSES-safe labels.');
        }
        if (isset($attrs['description']) && (!is_string($attrs['description']) || strlen($attrs['description']) > 4000 || wp_kses_post($attrs['description']) !== $attrs['description'])) {
            throw new InvalidArgumentException('Navigation descriptions require bounded native KSES-safe content.');
        }
        if (isset($attrs['className']) && (!is_string($attrs['className']) || strlen($attrs['className']) > 2000 || wp_check_invalid_utf8($attrs['className']) !== $attrs['className'] || preg_match('/[\x00-\x1f\x7f<>\x22\x27]/', $attrs['className']))) {
            throw new InvalidArgumentException('Navigation classes require bounded safe native class names.');
        }
        foreach (['url', 'title', 'rel'] as $key) {
            if (isset($attrs[$key]) && (!is_string($attrs[$key]) || strlen($attrs[$key]) > 2048 || $key !== 'url' && sanitize_text_field($attrs[$key]) !== $attrs[$key])) {
                throw new InvalidArgumentException('Navigation metadata must be bounded plain text.');
            }
        }
        $url = $attrs['url'] ?? '';
        if ($url !== html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8') || esc_url_raw($url, ['http', 'https', 'mailto', 'tel']) !== $url || preg_match('/[\x00-\x20<>"\x7f]/', $url)) {
            throw new InvalidArgumentException('Unsafe navigation URL.');
        }
        $parts = wp_parse_url($url);
        if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']))) {
            throw new InvalidArgumentException('Credential-bearing navigation URLs are refused.');
        }
        $kind = $attrs['kind'] ?? 'custom';
        if ($kind === 'post-type') {
            $post = get_post($attrs['id'] ?? 0);
            if (($attrs['type'] ?? '') !== ($post->post_type ?? '') || !$post || $post->post_status !== 'publish' || $post->post_password !== '' || !get_post_type_object($post->post_type)?->public || !current_user_can('read_post', $post->ID)) {
                throw new InvalidArgumentException('Navigation post links require readable public published content.');
            }
        } elseif ($kind === 'taxonomy') {
            $term = get_term($attrs['id'] ?? 0);
            if (!$term || is_wp_error($term) || !get_taxonomy($term->taxonomy)?->public) {
                throw new InvalidArgumentException('Navigation taxonomy links require public terms.');
            }
        } elseif ($kind === 'post-type-archive') {
            $type = get_post_type_object($attrs['type'] ?? '');
            if (!$type || !$type->public || !$type->has_archive) {
                throw new InvalidArgumentException('Navigation archive links require a public native archive.');
            }
        } elseif ($kind !== 'custom') {
            throw new InvalidArgumentException('Unsupported native navigation link kind.');
        }
        if (isset($attrs['opensInNewTab']) && !is_bool($attrs['opensInNewTab'])) {
            throw new InvalidArgumentException('opensInNewTab must be boolean.');
        }
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        try {
            $input = (array) $input;
            if (($input['kind'] ?? 'blocks') !== 'blocks') {
                return ClassicNavigation::inspect($input);
            }
            if (!in_array($input['mode'] ?? 'document', ['document', 'raw', 'usage'], true)) {
                throw new InvalidArgumentException('Block navigation inspection modes are document, raw and usage.');
            }
            if (!isset($input['id'])) {
                return NativeResource::collection('/wp/v2/navigation', $input, isset($input['status']) ? ['status' => $input['status']] : []);
            }
            $state = NativeResource::request('GET', '/wp/v2/navigation/' . $input['id'], ['context' => 'edit']);
            if (isset($input['expected_revision'])) {
                NativeResource::expect($state, $input);
            }
            if (($input['mode'] ?? '') === 'usage') {
                if (!current_user_can('edit_theme_options')) {
                    throw new InvalidArgumentException('Navigation usage requires global permissions.');
                }
                return ['id' => $input['id'], 'revision' => NativeResource::revision($state), 'items' => self::usage((int) $input['id'])];
            }
            return NativeResource::document($state, $input);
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
            if (($input['kind'] ?? 'blocks') !== 'blocks') {
                return ClassicNavigation::manage($input);
            }
            if (!current_user_can('edit_theme_options') || empty($input['acknowledge_global_effect']) || strlen(wp_json_encode($input)) > 1048576) {
                throw new InvalidArgumentException('Navigation mutations require native global permissions and acknowledgement.');
            }
            $action = $input['action'] ?? '';
            if (!in_array($action, ['create', 'update', 'delete', 'restore', 'purge'], true)) {
                throw new InvalidArgumentException('Navigation actions: create/update/delete/restore/purge.');
            }
            $route = '/wp/v2/navigation';
            $before = $action === 'create' ? null : NativeResource::request('GET', $route . '/' . ($input['id'] ?? 0), ['context' => 'edit']);
            if ($before !== null) {
                NativeResource::expect($before, $input);
            }
            $purge = $action === 'purge';
            $deleting = $action === 'delete' || $purge;
            if ($deleting && (($purge !== (($before['status'] ?? '') === 'trash')) || empty($input['acknowledge_permanent_deletion']) && empty($input['dry_run']) || !empty($input['fields']) || isset($input['snapshot_id']))) {
                throw new InvalidArgumentException('Delete requires an active navigation record; purge requires legacy trash. Both require no field edits and acknowledge_permanent_deletion:true.');
            }
            $fields = $input['fields'] ?? [];
            if (array_diff(array_keys($fields), ['name', 'blocks'])) {
                throw new InvalidArgumentException('Navigation fields: name, blocks.');
            }
            if (isset($input['snapshot_id'])) {
                $old = NativeResource::restore('navigation', $input['snapshot_id'], (string) $input['id']);
                $fields = ['name' => $old['title']['raw'], 'blocks' => parse_blocks($old['content']['raw'])];
            }
            $blocks = $fields['blocks'] ?? parse_blocks($before['content']['raw'] ?? '');
            if (($before['status'] ?? '') === 'trash' && !$purge && $action !== 'restore') {
                throw new InvalidArgumentException('Restore or purge legacy trashed navigation first.');
            }
            if (!$deleting) {
                self::tree($blocks);
            }
            $name = $fields['name'] ?? $before['title']['raw'] ?? 'Navigation';
            if (!is_string($name) || sanitize_text_field($name) !== $name || strlen($name) > 200) {
                throw new InvalidArgumentException('Navigation name must be plain text.');
            }
            $payload = ['title' => $name, 'content' => serialize_blocks($blocks), 'status' => 'publish'];
            $target = $route . ($action === 'create' ? '' : '/' . $input['id']);
            $method = $deleting ? 'DELETE' : 'POST';
            if ($deleting) {
                self::unused((int) $input['id']);
                $payload = ['force' => true];
            }
            if ($action === 'restore' && ($before['status'] ?? '') === 'trash') {
                $previous = get_post_meta($input['id'], '_wp_trash_meta_status', true);
                $payload['status'] = in_array($previous, ['publish', 'draft', 'private', 'pending'], true) ? $previous : 'draft';
            }
            NativeResource::prepare($method, $target, $payload);
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false, 'revision' => $before ? NativeResource::revision($before) : null];
            }
            if ($before) {
                NativeResource::expect(NativeResource::request('GET', $route . '/' . $input['id'], ['context' => 'edit']), $input);
                $snapshot = NativeResource::snapshot('navigation', (string) $input['id'], $before);
            }
            if ($before) {
                NativeResource::expect(NativeResource::request('GET', $target, ['context' => 'edit']), $input);
            }
            if ($deleting) {
                self::unused((int) $input['id']);
            }
            $dispatched = true;
            $after = NativeResource::request($method, $target, $payload);
            if ($deleting) {
                if (get_post((int) $input['id'])) {
                    throw new InvalidArgumentException('Permanent navigation deletion could not be verified.');
                }
                return ['id' => $input['id'], 'changed' => true, 'deletion' => 'permanent', 'revision' => null, 'previous_revision' => $input['expected_revision'], 'snapshot_id' => $snapshot, 'recovery' => 'Recreation requires a new ID; snapshot restore to the deleted ID is unavailable.'];
            }
            return ['id' => $after['id'] ?? $input['id'], 'changed' => true, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }

    private static function unused(int $id): void
    {
        if (self::usage($id)) {
            throw new InvalidArgumentException('Navigation has native block references; inspect mode:usage and migrate consumers before deletion.');
        }
    }

    private static function usage(int $id): array
    {
        global $wpdb;
        $found = [];
        $last = 0;
        $bytes = 0;
        $scanned = 0;
        $walk = static function (array $blocks, int $depth = 0) use (&$walk, $id): bool {
            if ($depth > 32) {
                throw new InvalidArgumentException('Navigation reference nesting exceeds budget.');
            }
            foreach ($blocks as $block) {
                if (($block['blockName'] ?? '') === 'core/navigation' && ($block['attrs']['ref'] ?? null) === $id) {
                    return true;
                }
                if ($walk($block['innerBlocks'] ?? [], $depth + 1)) {
                    return true;
                }
            }
            return false;
        };
        do {
            $posts = $wpdb->get_results($wpdb->prepare("SELECT ID,post_content,post_status FROM {$wpdb->posts} WHERE ID>%d AND post_type NOT IN ('revision','attachment') ORDER BY ID LIMIT 100", $last)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded fresh raw content scan includes unpublished navigation consumers.
            if ($wpdb->last_error) {
                throw new InvalidArgumentException('Navigation reference scan failed.');
            }
            foreach ($posts as $post) {
                $last = (int) $post->ID;
                if (($bytes += strlen($post->post_content)) > 16777216 || ++$scanned > 10000) {
                    throw new InvalidArgumentException('Navigation reference scan exceeds 16 MiB.');
                }
                if ($walk(parse_blocks($post->post_content))) {
                    $found[] = ['post_id' => (int) $post->ID, 'status' => $post->post_status, 'reference' => 'core/navigation'];
                }
            }
        } while (count($posts) === 100);
        return $found;
    }

    public static function tree(array $blocks, int $depth = 0, ?int &$count = null): void
    {
        $count ??= 0;
        if ($depth > 8 || ($count += count($blocks)) > 200) {
            throw new InvalidArgumentException('Navigation exceeds 200 links/eight levels.');
        }
        foreach ($blocks as $block) {
            if (!in_array($block['blockName'] ?? '', ['core/navigation-link', 'core/navigation-submenu'], true) || !empty($block['innerHTML']) || array_filter($block['innerContent'] ?? [], static fn($part): bool => $part !== null)) {
                throw new InvalidArgumentException('Navigation accepts only native link/submenu blocks without raw HTML.');
            }
            self::attributes($block['blockName'], $block['attrs'] ?? []);
            self::tree($block['innerBlocks'] ?? [], $depth + 1, $count);
        }
    }
}
